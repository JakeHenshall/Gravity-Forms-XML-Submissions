<?php
/**
 * Plugin Name: Gravity Forms XML Submissions
 * Description: Creates configurable XML attachments from Gravity Forms submissions.
 * Version: 1.0.0
 * Author: nought.digital
 * Author URI: https://nought.digital/
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Text Domain: gravity-forms-xml-submissions
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class GFXS_Plugin {
	private const OPTION_NAME = 'gfxs_settings';
	private const CAPABILITY  = 'manage_options';

	/**
	 * Temporary files created during the current request.
	 *
	 * @var string[]
	 */
	private array $temporary_files = array();

	public function __construct() {
		add_action( 'plugins_loaded', array( $this, 'initialise' ) );
		add_action( 'shutdown', array( $this, 'remove_temporary_files' ) );
	}

	public function initialise(): void {
		if ( ! class_exists( 'GFAPI' ) ) {
			add_action( 'admin_notices', array( $this, 'render_dependency_notice' ) );
			return;
		}

		if ( ! class_exists( 'DOMDocument' ) ) {
			add_action( 'admin_notices', array( $this, 'render_xml_dependency_notice' ) );
			return;
		}

		add_action( 'admin_menu', array( $this, 'register_settings_page' ), 20 );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_filter( 'gform_notification', array( $this, 'attach_xml' ), 10, 3 );
	}

	public function render_dependency_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'Gravity Forms XML Submissions requires Gravity Forms to be installed and active.', 'gravity-forms-xml-submissions' );
		echo '</p></div>';
	}

	public function render_xml_dependency_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'Gravity Forms XML Submissions requires the PHP DOM extension.', 'gravity-forms-xml-submissions' );
		echo '</p></div>';
	}

	public function register_settings_page(): void {
		add_submenu_page(
			'gf_edit_forms',
			__( 'XML Submissions', 'gravity-forms-xml-submissions' ),
			__( 'XML Submissions', 'gravity-forms-xml-submissions' ),
			self::CAPABILITY,
			'gfxs-settings',
			array( $this, 'render_settings_page' )
		);
	}

	public function register_settings(): void {
		register_setting(
			'gfxs_settings_group',
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'default'           => array( 'forms' => array() ),
				'sanitize_callback' => array( $this, 'sanitise_settings' ),
			)
		);
	}

	/**
	 * Validate settings against the forms, notifications and fields that exist.
	 *
	 * @param mixed $input Submitted option value.
	 * @return array{forms: array<int, array<string, mixed>>}
	 */
	public function sanitise_settings( $input ): array {
		$clean = array( 'forms' => array() );

		if ( ! current_user_can( self::CAPABILITY ) || ! is_array( $input ) || ! isset( $input['forms'] ) || ! is_array( $input['forms'] ) ) {
			return $clean;
		}

		$available_forms = GFAPI::get_forms();
		if ( ! is_array( $available_forms ) ) {
			return $clean;
		}

		foreach ( $available_forms as $form ) {
			$form_id = absint( rgar( $form, 'id' ) );
			$raw     = $input['forms'][ $form_id ] ?? null;

			if ( ! $form_id || ! is_array( $raw ) ) {
				continue;
			}

			$enabled = ! empty( $raw['enabled'] );
			$root    = $this->sanitise_xml_name( $raw['root'] ?? '' );
			if ( '' === $root ) {
				$root = 'submission';
				add_settings_error(
					self::OPTION_NAME,
					"gfxs_invalid_root_{$form_id}",
					sprintf(
						/* translators: %s: Gravity Forms form title. */
						__( 'The XML root for “%s” was invalid and has been reset to “submission”.', 'gravity-forms-xml-submissions' ),
						rgar( $form, 'title' )
					),
					'warning'
				);
			}

			$allowed_notifications = array_map(
				'strval',
				array_keys( is_array( rgar( $form, 'notifications' ) ) ? rgar( $form, 'notifications' ) : array() )
			);
			$notifications         = array();
			foreach ( (array) ( $raw['notifications'] ?? array() ) as $notification_id ) {
				$notification_id = is_scalar( $notification_id ) ? sanitize_key( (string) $notification_id ) : '';
				if ( in_array( $notification_id, $allowed_notifications, true ) ) {
					$notifications[] = $notification_id;
				}
			}

			$mappings = array();

			foreach ( array_slice( (array) ( $raw['mappings'] ?? array() ), 0, 100 ) as $mapping ) {
				if ( ! is_array( $mapping ) ) {
					continue;
				}

				$element = $this->sanitise_xml_name( $mapping['element'] ?? '' );
				$source  = is_scalar( $mapping['source'] ?? null ) ? sanitize_key( (string) $mapping['source'] ) : '';

				if ( '' === $element || ! in_array( $source, $this->get_source_types(), true ) ) {
					continue;
				}

				if ( 'field' === $source ) {
					$raw_value = array_key_exists( 'field_value', $mapping ) ? $mapping['field_value'] : ( $mapping['value'] ?? '' );
					$value     = is_scalar( $raw_value ) ? sanitize_text_field( (string) $raw_value ) : '';

					if ( ! preg_match( '/^\d+(?:\.\d+)?$/', $value ) ) {
						continue;
					}
				} elseif ( in_array( $source, array( 'fixed', 'reference' ), true ) ) {
					$raw_value = array_key_exists( 'text_value', $mapping ) ? $mapping['text_value'] : ( $mapping['value'] ?? '' );
					$value     = is_scalar( $raw_value ) ? sanitize_text_field( (string) $raw_value ) : '';
				} else {
					$value = '';
				}

				$mappings[] = array(
					'element' => $element,
					'source'  => $source,
					'value'   => $value,
				);
			}

			if ( $enabled && ( empty( $notifications ) || empty( $mappings ) ) ) {
				add_settings_error(
					self::OPTION_NAME,
					"gfxs_incomplete_form_{$form_id}",
					sprintf(
						/* translators: %s: Gravity Forms form title. */
						__( '“%s” needs at least one notification and one valid mapping before XML can be attached.', 'gravity-forms-xml-submissions' ),
						rgar( $form, 'title' )
					),
					'warning'
				);
			}

			$clean['forms'][ $form_id ] = array(
				'enabled'       => $enabled,
				'root'          => $root,
				'notifications' => array_values( array_unique( $notifications ) ),
				'mappings'      => $mappings,
			);
		}

		return $clean;
	}

	public function render_settings_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage these settings.', 'gravity-forms-xml-submissions' ) );
		}

		$forms    = GFAPI::get_forms();
		$settings = $this->get_settings();
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Gravity Forms XML Submissions', 'gravity-forms-xml-submissions' ); ?></h1>
			<p><?php echo esc_html__( 'Enable a form, choose its email notifications, then map XML elements to submission values.', 'gravity-forms-xml-submissions' ); ?></p>
			<?php settings_errors( self::OPTION_NAME ); ?>

			<form action="options.php" method="post" class="gfxs-settings-form">
				<?php settings_fields( 'gfxs_settings_group' ); ?>

				<?php if ( empty( $forms ) ) : ?>
					<p><?php echo esc_html__( 'Create a Gravity Forms form before configuring XML submissions.', 'gravity-forms-xml-submissions' ); ?></p>
				<?php else : ?>
					<?php foreach ( $forms as $form ) : ?>
						<?php $this->render_form_settings( $form, $settings['forms'][ absint( rgar( $form, 'id' ) ) ] ?? array() ); ?>
					<?php endforeach; ?>
					<?php submit_button(); ?>
				<?php endif; ?>
			</form>
		</div>

		<style>
			.gfxs-form { background: #fff; border: 1px solid #c3c4c7; margin: 16px 0; padding: 16px; }
			.gfxs-form h2 { margin-top: 0; }
			.gfxs-form fieldset { margin: 16px 0; }
			.gfxs-form legend { font-weight: 600; margin-bottom: 8px; }
			.gfxs-notifications label { display: block; margin: 6px 0; }
			.gfxs-mappings { border-collapse: collapse; max-width: 1000px; width: 100%; }
			.gfxs-mappings th, .gfxs-mappings td { padding: 8px; text-align: left; vertical-align: middle; }
			.gfxs-mappings input, .gfxs-mappings select { width: 100%; }
			.gfxs-mappings th:nth-child(1) { width: 26%; }
			.gfxs-mappings th:nth-child(2) { width: 26%; }
			.gfxs-mappings th:nth-child(3) { width: 38%; }
			.gfxs-mappings th:last-child { width: 10%; }
			.gfxs-mappings .gfxs-remove { border-color: #d63638; color: #b32d2e; min-height: 30px; width: auto; }
			.gfxs-mappings .gfxs-remove:hover,
			.gfxs-mappings .gfxs-remove:focus { background: #d63638; border-color: #d63638; color: #fff; }
			.gfxs-help { border: 1px solid #646970; border-radius: 50%; cursor: help; display: inline-block; font-size: 11px; height: 16px; line-height: 14px; margin-left: 4px; position: relative; text-align: center; width: 16px; }
			.gfxs-help::after { background: #1d2327; border-radius: 3px; color: #fff; content: attr(data-tooltip); display: none; font-size: 12px; font-weight: 400; left: 50%; line-height: 1.4; padding: 8px 10px; position: absolute; text-align: left; top: calc(100% + 7px); transform: translateX(-50%); white-space: normal; width: 240px; z-index: 10; }
			.gfxs-help:hover::after,
			.gfxs-help:focus::after { display: block; }
		</style>

		<script>
			document.addEventListener('DOMContentLoaded', function () {
				function updateMappingHeader(tbody) {
					tbody.closest('table').querySelector('thead').hidden = tbody.children.length === 0;
				}

				function populateFieldSelect(row, formId) {
					var select = row.querySelector('.gfxs-field-value');
					var fields = document.getElementById('gfxs-fields-' + formId);
					var placeholder = document.createElement('option');

					placeholder.value = '';
					placeholder.textContent = '<?php echo esc_js( __( 'Select a field', 'gravity-forms-xml-submissions' ) ); ?>';
					select.appendChild(placeholder);

					fields.querySelectorAll('option').forEach(function (field) {
						var option = document.createElement('option');
						option.value = field.value;
						option.textContent = field.value + ' — ' + field.textContent;
						select.appendChild(option);
					});
				}

				function updateValueControl(row) {
					var source = row.querySelector('.gfxs-source').value;
					var fieldSelect = row.querySelector('.gfxs-field-value');
					var textInput = row.querySelector('.gfxs-text-value');
					var usesField = source === 'field';
					var usesText = source === 'fixed' || source === 'reference';

					fieldSelect.hidden = !usesField;
					fieldSelect.disabled = !usesField;
					textInput.hidden = !usesText;
					textInput.disabled = !usesText;

					if (usesText) {
						textInput.placeholder = source === 'reference'
							? '<?php echo esc_js( __( 'Optional reference prefix', 'gravity-forms-xml-submissions' ) ); ?>'
							: '<?php echo esc_js( __( 'Enter fixed text', 'gravity-forms-xml-submissions' ) ); ?>';
					}
				}

				document.querySelectorAll('.gfxs-add').forEach(function (button) {
					button.addEventListener('click', function () {
						var table = button.closest('.gfxs-form').querySelector('tbody');
						var formId = button.dataset.formId;
						var index = parseInt(table.dataset.nextIndex, 10);
						var row = document.createElement('tr');
						var prefix = '<?php echo esc_js( self::OPTION_NAME ); ?>[forms][' + formId + '][mappings][' + index + ']';

						table.dataset.nextIndex = index + 1;
						row.innerHTML =
							'<td><input name="' + prefix + '[element]" type="text" required></td>' +
							'<td><select class="gfxs-source" name="' + prefix + '[source]">' +
								'<option value="field"><?php echo esc_js( __( 'Form field', 'gravity-forms-xml-submissions' ) ); ?></option>' +
								'<option value="fixed"><?php echo esc_js( __( 'Fixed text', 'gravity-forms-xml-submissions' ) ); ?></option>' +
								'<option value="entry_id"><?php echo esc_js( __( 'Entry ID', 'gravity-forms-xml-submissions' ) ); ?></option>' +
								'<option value="reference"><?php echo esc_js( __( 'Generated reference', 'gravity-forms-xml-submissions' ) ); ?></option>' +
								'<option value="form_title"><?php echo esc_js( __( 'Form title', 'gravity-forms-xml-submissions' ) ); ?></option>' +
								'<option value="date_time"><?php echo esc_js( __( 'Submission date and time', 'gravity-forms-xml-submissions' ) ); ?></option>' +
							'</select></td>' +
							'<td class="gfxs-value-cell">' +
								'<select class="gfxs-field-value" name="' + prefix + '[field_value]"></select>' +
								'<input class="gfxs-text-value" name="' + prefix + '[text_value]" type="text" hidden disabled>' +
							'</td>' +
							'<td><button class="button button-secondary gfxs-remove" type="button"><?php echo esc_js( __( 'Remove', 'gravity-forms-xml-submissions' ) ); ?></button></td>';

						table.appendChild(row);
						populateFieldSelect(row, formId);
						updateValueControl(row);
						updateMappingHeader(table);
					});
				});

				document.querySelectorAll('.gfxs-mappings tbody tr').forEach(updateValueControl);

				var settingsForm = document.querySelector('.gfxs-settings-form');
				if (settingsForm) {
					settingsForm.addEventListener('submit', function (event) {
						if (settingsForm.dataset.submitting === '1') {
							event.preventDefault();
							return;
						}

						settingsForm.dataset.submitting = '1';
						settingsForm.querySelectorAll('input[type="submit"], button[type="submit"]').forEach(function (button) {
							button.disabled = true;
							if (button.tagName === 'INPUT') {
								button.value = '<?php echo esc_js( __( 'Saving…', 'gravity-forms-xml-submissions' ) ); ?>';
							}
						});
					});
				}

				document.addEventListener('change', function (event) {
					if (event.target.classList.contains('gfxs-source')) {
						updateValueControl(event.target.closest('tr'));
					}
				});

				document.addEventListener('click', function (event) {
					if (event.target.classList.contains('gfxs-remove')) {
						var tbody = event.target.closest('tbody');
						event.target.closest('tr').remove();
						updateMappingHeader(tbody);
					}
				});
			});
		</script>
		<?php
	}

	/**
	 * @param array<string, mixed> $form Gravity Forms form.
	 * @param array<string, mixed> $config Saved configuration.
	 */
	private function render_form_settings( array $form, array $config ): void {
		$form_id       = absint( rgar( $form, 'id' ) );
		$name_prefix   = self::OPTION_NAME . '[forms][' . $form_id . ']';
		$enabled       = ! empty( $config['enabled'] );
		$root          = $config['root'] ?? 'submission';
		$notifications = (array) ( $config['notifications'] ?? array() );
		$mappings      = (array) ( $config['mappings'] ?? array() );
		?>
		<section class="gfxs-form">
			<h2><?php echo esc_html( rgar( $form, 'title' ) ); ?></h2>

			<label>
				<input name="<?php echo esc_attr( $name_prefix ); ?>[enabled]" type="checkbox" value="1" <?php checked( $enabled ); ?>>
				<?php echo esc_html__( 'Enable XML attachments for this form', 'gravity-forms-xml-submissions' ); ?>
			</label>

			<p>
				<label>
					<strong><?php echo esc_html__( 'XML root element', 'gravity-forms-xml-submissions' ); ?></strong><br>
					<input class="regular-text" name="<?php echo esc_attr( $name_prefix ); ?>[root]" type="text" value="<?php echo esc_attr( $root ); ?>">
				</label>
			</p>

			<fieldset class="gfxs-notifications">
				<legend><?php echo esc_html__( 'Attach XML to notifications', 'gravity-forms-xml-submissions' ); ?></legend>
				<?php foreach ( (array) rgar( $form, 'notifications' ) as $notification_id => $notification ) : ?>
					<label>
						<input name="<?php echo esc_attr( $name_prefix ); ?>[notifications][]" type="checkbox" value="<?php echo esc_attr( $notification_id ); ?>" <?php checked( in_array( $notification_id, $notifications, true ) ); ?>>
						<?php echo esc_html( rgar( $notification, 'name' ) ); ?>
					</label>
				<?php endforeach; ?>
			</fieldset>

			<fieldset>
				<legend><?php echo esc_html__( 'XML mappings', 'gravity-forms-xml-submissions' ); ?></legend>
				<table class="gfxs-mappings">
					<thead <?php echo empty( $mappings ) ? 'hidden' : ''; ?>>
						<tr>
							<th><?php echo esc_html__( 'XML element', 'gravity-forms-xml-submissions' ); ?></th>
							<th><?php echo esc_html__( 'Value source', 'gravity-forms-xml-submissions' ); ?></th>
							<th>
								<?php echo esc_html__( 'Field ID, fixed text or reference prefix', 'gravity-forms-xml-submissions' ); ?>
								<span
									class="gfxs-help"
									data-tooltip="<?php echo esc_attr__( 'Select a field, enter fixed text or add an optional reference prefix. Entry ID, form title and submission date sources need no additional value.', 'gravity-forms-xml-submissions' ); ?>"
									aria-label="<?php echo esc_attr__( 'Help for mapping values', 'gravity-forms-xml-submissions' ); ?>"
									role="tooltip"
									tabindex="0"
								>?</span>
							</th>
							<th><span class="screen-reader-text"><?php echo esc_html__( 'Actions', 'gravity-forms-xml-submissions' ); ?></span></th>
						</tr>
					</thead>
					<tbody data-next-index="<?php echo esc_attr( count( $mappings ) ); ?>">
						<?php foreach ( $mappings as $index => $mapping ) : ?>
							<?php $this->render_mapping_row( $name_prefix, absint( $index ), $mapping, $form ); ?>
						<?php endforeach; ?>
					</tbody>
				</table>

				<datalist id="gfxs-fields-<?php echo esc_attr( $form_id ); ?>">
					<?php foreach ( $this->get_field_choices( $form ) as $field_id => $label ) : ?>
						<option value="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</datalist>

				<p>
					<button class="button gfxs-add" data-form-id="<?php echo esc_attr( $form_id ); ?>" type="button">
						<?php echo esc_html__( 'Add mapping', 'gravity-forms-xml-submissions' ); ?>
					</button>
				</p>
			</fieldset>
		</section>
		<?php
	}

	/**
	 * @param array<string, string> $mapping Mapping configuration.
	 */
	private function render_mapping_row( string $name_prefix, int $index, array $mapping, array $form ): void {
		$row_name  = $name_prefix . '[mappings][' . $index . ']';
		$form_id   = absint( rgar( $form, 'id' ) );
		$source    = $mapping['source'] ?? '';
		$value     = $mapping['value'] ?? '';
		$is_field  = 'field' === $source;
		$uses_text = in_array( $source, array( 'fixed', 'reference' ), true );
		$fields     = $this->get_field_choices( $form );
		?>
		<tr>
			<td>
				<input name="<?php echo esc_attr( $row_name ); ?>[element]" type="text" value="<?php echo esc_attr( $mapping['element'] ?? '' ); ?>" required>
			</td>
			<td>
				<select class="gfxs-source" name="<?php echo esc_attr( $row_name ); ?>[source]">
					<?php foreach ( $this->get_source_labels() as $source_value => $label ) : ?>
						<option value="<?php echo esc_attr( $source_value ); ?>" <?php selected( $mapping['source'] ?? '', $source_value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
			<td class="gfxs-value-cell">
				<select class="gfxs-field-value" name="<?php echo esc_attr( $row_name ); ?>[field_value]" <?php echo $is_field ? '' : 'hidden disabled'; ?>>
					<option value=""><?php echo esc_html__( 'Select a field', 'gravity-forms-xml-submissions' ); ?></option>
					<?php if ( $is_field && '' !== $value && ! array_key_exists( $value, $fields ) ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" selected><?php echo esc_html( $value . ' — ' . __( 'Unavailable field', 'gravity-forms-xml-submissions' ) ); ?></option>
					<?php endif; ?>
					<?php foreach ( $fields as $field_id => $label ) : ?>
						<option value="<?php echo esc_attr( $field_id ); ?>" <?php selected( $value, $field_id ); ?>><?php echo esc_html( $field_id . ' — ' . $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<input class="gfxs-text-value" name="<?php echo esc_attr( $row_name ); ?>[text_value]" type="text" value="<?php echo esc_attr( $value ); ?>" <?php echo $uses_text ? '' : 'hidden disabled'; ?>>
			</td>
			<td>
				<button class="button button-secondary gfxs-remove" type="button"><?php echo esc_html__( 'Remove', 'gravity-forms-xml-submissions' ); ?></button>
			</td>
		</tr>
		<?php
	}

	/**
	 * Add the generated XML file to a configured notification.
	 *
	 * @param array<string, mixed> $notification Gravity Forms notification.
	 * @param array<string, mixed> $form Gravity Forms form.
	 * @param array<string, mixed> $entry Gravity Forms entry.
	 * @return array<string, mixed>
	 */
	public function attach_xml( $notification, $form, $entry ): array {
		if ( ! is_array( $notification ) || ! is_array( $form ) || ! is_array( $entry ) ) {
			return is_array( $notification ) ? $notification : array();
		}

		$form_id = absint( rgar( $form, 'id' ) );
		$config  = $this->get_settings()['forms'][ $form_id ] ?? null;

		if ( ! is_array( $config ) || empty( $config['enabled'] ) ) {
			return $notification;
		}

		$notification_id = sanitize_key( rgar( $notification, 'id' ) );
		if ( ! in_array( $notification_id, (array) ( $config['notifications'] ?? array() ), true ) ) {
			return $notification;
		}

		$xml = $this->create_xml( $config, $form, $entry );
		if ( ! $xml ) {
			$this->log_error( 'Unable to create the XML document.' );
			return $notification;
		}

		$entry_id = absint( rgar( $entry, 'id' ) );
		$filename = sanitize_file_name( "submission-{$entry_id}.xml" );
		$path     = trailingslashit( get_temp_dir() ) . wp_unique_filename( get_temp_dir(), $filename );
		$bytes    = $xml->save( $path );

		if ( false === $bytes || ! is_file( $path ) ) {
			$this->log_error( 'Unable to save the temporary XML attachment.' );
			return $notification;
		}

		$this->temporary_files[]     = $path;
		$notification['attachments'] = is_array( rgar( $notification, 'attachments' ) ) ? rgar( $notification, 'attachments' ) : array();
		$notification['attachments'][] = $path;

		return $notification;
	}

	/**
	 * @param array<string, mixed> $config Form configuration.
	 * @param array<string, mixed> $form Gravity Forms form.
	 * @param array<string, mixed> $entry Gravity Forms entry.
	 */
	private function create_xml( array $config, array $form, array $entry ): ?DOMDocument {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return null;
		}

		$root_name = $this->sanitise_xml_name( $config['root'] ?? '' );
		if ( '' === $root_name ) {
			return null;
		}

		$xml               = new DOMDocument( '1.0', 'UTF-8' );
		$xml->formatOutput = true;
		$root              = $xml->createElement( $root_name );
		$xml->appendChild( $root );

		foreach ( (array) ( $config['mappings'] ?? array() ) as $mapping ) {
			if ( ! is_array( $mapping ) ) {
				continue;
			}

			$element_name = $this->sanitise_xml_name( $mapping['element'] ?? '' );
			if ( '' === $element_name ) {
				continue;
			}

			$value   = $this->resolve_mapping_value( $mapping, $form, $entry );
			$element = $xml->createElement( $element_name );
			$element->appendChild( $xml->createTextNode( $value ) );
			$root->appendChild( $element );
		}

		return $xml;
	}

	/**
	 * @param array<string, string> $mapping Mapping configuration.
	 * @param array<string, mixed>  $form Gravity Forms form.
	 * @param array<string, mixed>  $entry Gravity Forms entry.
	 */
	private function resolve_mapping_value( array $mapping, array $form, array $entry ): string {
		$source = $mapping['source'] ?? '';
		$value  = $mapping['value'] ?? '';

		switch ( $source ) {
			case 'field':
				return $this->normalise_value( rgar( $entry, $value ) );
			case 'fixed':
				return $this->normalise_value( $value );
			case 'entry_id':
				return (string) absint( rgar( $entry, 'id' ) );
			case 'reference':
				return (string) $value . absint( rgar( $entry, 'id' ) );
			case 'form_title':
				return (string) rgar( $form, 'title' );
			case 'date_time':
				$created_at = (string) rgar( $entry, 'date_created' );
				$timestamp  = $created_at ? strtotime( $created_at . ' UTC' ) : false;
				return $timestamp ? wp_date( DATE_ATOM, $timestamp ) : '';
			default:
				return '';
		}
	}

	/**
	 * Convert submission values to predictable XML text.
	 *
	 * @param mixed $value Submission value.
	 */
	private function normalise_value( $value ): string {
		if ( is_scalar( $value ) ) {
			return (string) $value;
		}

		if ( is_array( $value ) ) {
			$encoded = wp_json_encode( $value );
			return is_string( $encoded ) ? $encoded : '';
		}

		return '';
	}

	public function remove_temporary_files(): void {
		foreach ( array_unique( $this->temporary_files ) as $path ) {
			if ( is_string( $path ) && is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}

		$this->temporary_files = array();
	}

	/**
	 * @return array{forms: array<int, array<string, mixed>>}
	 */
	private function get_settings(): array {
		$settings = get_option( self::OPTION_NAME, array() );

		if ( ! is_array( $settings ) || ! isset( $settings['forms'] ) || ! is_array( $settings['forms'] ) ) {
			return array( 'forms' => array() );
		}

		return $settings;
	}

	/**
	 * @param array<string, mixed> $form Gravity Forms form.
	 * @return array<string, string>
	 */
	private function get_field_choices( array $form ): array {
		$choices = array();

		foreach ( (array) rgar( $form, 'fields' ) as $field ) {
			if ( ! is_object( $field ) || ! isset( $field->id ) ) {
				continue;
			}

			$field_id             = (string) $field->id;
			$label                = (string) ( $field->label ?: sprintf( __( 'Field %s', 'gravity-forms-xml-submissions' ), $field_id ) );
			$choices[ $field_id ] = $label;

			if ( is_array( $field->inputs ) ) {
				foreach ( $field->inputs as $input ) {
					$input_id = isset( $input['id'] ) ? (string) $input['id'] : '';
					if ( '' !== $input_id ) {
						$choices[ $input_id ] = $label . ' — ' . (string) ( $input['label'] ?? $input_id );
					}
				}
			}
		}

		return $choices;
	}

	/**
	 * @return string[]
	 */
	private function get_source_types(): array {
		return array_keys( $this->get_source_labels() );
	}

	/**
	 * @return array<string, string>
	 */
	private function get_source_labels(): array {
		return array(
			'field'      => __( 'Form field', 'gravity-forms-xml-submissions' ),
			'fixed'      => __( 'Fixed text', 'gravity-forms-xml-submissions' ),
			'entry_id'   => __( 'Entry ID', 'gravity-forms-xml-submissions' ),
			'reference'  => __( 'Generated reference', 'gravity-forms-xml-submissions' ),
			'form_title' => __( 'Form title', 'gravity-forms-xml-submissions' ),
			'date_time'  => __( 'Submission date and time', 'gravity-forms-xml-submissions' ),
		);
	}

	/**
	 * Return a valid XML element name, or an empty string.
	 *
	 * @param mixed $name Candidate name.
	 */
	private function sanitise_xml_name( $name ): string {
		$name = is_string( $name ) ? trim( $name ) : '';
		return preg_match( '/^[A-Za-z_][A-Za-z0-9._-]*$/', $name ) ? $name : '';
	}

	private function log_error( string $message ): void {
		if ( class_exists( 'GFCommon' ) && method_exists( 'GFCommon', 'log_error' ) ) {
			GFCommon::log_error( 'Gravity Forms XML Submissions: ' . $message );
		}
	}
}

new GFXS_Plugin();
