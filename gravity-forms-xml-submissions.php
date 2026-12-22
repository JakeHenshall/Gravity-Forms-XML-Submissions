<?php
/**
 * Plugin Name: Gravity Forms XML Submissions
 * Description: Creates configurable XML attachments from Gravity Forms submissions.
 * Version: 1.1.1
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
	private const OPTION_NAME     = 'gfxs_settings';
	private const CAPABILITY      = 'manage_options';
	private const MAX_MAPPINGS    = 100;
	private const MAX_XML_BYTES   = 8192000; // 8 MB — most mail servers reject attachments above ~10 MB.
	private const ATTACHMENT_DIR  = 'gfxs-attachments';
	private const CLEANUP_HOOK    = 'gfxs_cleanup_temp_attachments';

	/**
	 * Temporary files created during the current request.
	 *
	 * @var string[]
	 */
	private array $temporary_files = array();

	/**
	 * Generated XML paths for the current request, keyed by form and entry ID, so the
	 * document is written once even when several notifications match.
	 *
	 * @var array<string, string>
	 */
	private array $generated_paths = array();

	/**
	 * Cached attachment directory path for the current request.
	 *
	 * @var string|null
	 */
	private ?string $attachment_dir = null;

	public function __construct() {
		add_action( 'plugins_loaded', array( $this, 'initialise' ) );
		add_action( 'shutdown', array( $this, 'remove_temporary_files' ) );
	}

	public static function activate(): void {
		// No capability check: WordPress only fires activation hooks from
		// authorised contexts, and WP-CLI / network activation have no
		// current user, which previously skipped this setup entirely.

		// Store settings without autoloading: they are only needed on
		// submissions and admin screens, not on every frontend request.
		add_option( self::OPTION_NAME, array( 'forms' => array() ), '', 'no' );

		self::schedule_cleanup();
	}

	/**
	 * Ensure the hourly cleanup event exists. Also called on every load so
	 * sites where activation never ran (multisite sub-sites, file copies,
	 * migrations) still get the safety-net sweep. `wp_next_scheduled()`
	 * reads the autoloaded cron option, so this costs no query.
	 */
	private static function schedule_cleanup(): void {
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP_HOOK );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		self::delete_stale_attachment_files();
	}

	public function initialise(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );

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
		add_action( self::CLEANUP_HOOK, array( $this, 'cleanup_stale_files' ) );
		add_filter( 'gform_notification', array( $this, 'attach_xml' ), 10, 3 );

		self::schedule_cleanup();
	}

	/**
	 * Loaded on `init`: WordPress 6.7+ warns when translations load earlier.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain(
			'gravity-forms-xml-submissions',
			false,
			dirname( plugin_basename( __FILE__ ) ) . '/languages'
		);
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
		// If the option is missing (activation skipped), update_option() would
		// fall through to add_option(), running the sanitise callback twice
		// and creating an autoloaded option. Create it up front instead.
		if ( false === get_option( self::OPTION_NAME, false ) ) {
			add_option( self::OPTION_NAME, array( 'forms' => array() ), '', 'no' );
		}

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
	 * Configurations for forms that are not represented in the submitted data
	 * (inactive, trashed, or lost to a truncated POST) are preserved rather
	 * than wiped, so a save never destroys other forms' configurations.
	 *
	 * @param mixed $input Submitted option value.
	 * @return array{forms: array<int, array<string, mixed>>}
	 */
	public function sanitise_settings( $input ): array {
		if ( ! current_user_can( self::CAPABILITY ) || ! is_array( $input ) || ! isset( $input['forms'] ) || ! is_array( $input['forms'] ) ) {
			return $this->get_settings();
		}

		// Enumerate every form in any state (active, inactive, trashed) so
		// each configuration remains editable and is never dropped.
		$available_forms = $this->get_all_forms();
		if ( empty( $available_forms ) ) {
			return $this->get_settings();
		}

		$previous_forms = $this->get_settings()['forms'];
		$clean          = array( 'forms' => array() );

		foreach ( $available_forms as $form ) {
			$form_id = absint( rgar( $form, 'id' ) );
			$raw     = $input['forms'][ $form_id ] ?? null;
			// settings_errors() prints messages as raw HTML, and form titles
			// can be edited by non-administrators, so escape them here.
			$title   = esc_html( (string) rgar( $form, 'title' ) );

			if ( ! $form_id ) {
				continue;
			}

			// Form absent from this POST (truncated payload, race with form
			// creation): keep whatever configuration is already stored.
			if ( ! is_array( $raw ) ) {
				if ( isset( $previous_forms[ $form_id ] ) && is_array( $previous_forms[ $form_id ] ) ) {
					$clean['forms'][ $form_id ] = $previous_forms[ $form_id ];
				}
				continue;
			}

			// Truncated POST: PHP's max_input_vars keeps only the first N
			// fields, in document order. Each form section starts with an
			// integrity counter and ends with a `complete` sentinel; if the
			// counter arrived but the sentinel or some rendered rows did not,
			// this form was cut off — keep the stored configuration.
			if ( isset( $raw['expected_mappings'] ) && is_numeric( (string) $raw['expected_mappings'] ) ) {
				$rendered  = absint( $raw['expected_mappings'] );
				$submitted = count( (array) ( $raw['mappings'] ?? array() ) );

				if ( $submitted < $rendered || ! isset( $raw['complete'] ) ) {
					if ( isset( $previous_forms[ $form_id ] ) && is_array( $previous_forms[ $form_id ] ) ) {
						$clean['forms'][ $form_id ] = $previous_forms[ $form_id ];
					}

					add_settings_error(
						self::OPTION_NAME,
						"gfxs_truncated_form_{$form_id}",
						sprintf(
							/* translators: %s: Gravity Forms form title. */
							__( 'The settings submission was cut off before all mappings for “%s” arrived — its existing configuration was kept unchanged.', 'gravity-forms-xml-submissions' ),
							$title
						),
						'warning'
					);
					continue;
				}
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
						$title
					),
					'warning'
				);
			}

			$allowed_notifications = array_map(
				static function ( $id ): string {
					return sanitize_key( (string) $id );
				},
				array_keys( is_array( rgar( $form, 'notifications' ) ) ? rgar( $form, 'notifications' ) : array() )
			);
			$notifications         = array();
			foreach ( (array) ( $raw['notifications'] ?? array() ) as $notification_id ) {
				$notification_id = is_scalar( $notification_id ) ? sanitize_key( (string) $notification_id ) : '';
				if ( in_array( $notification_id, $allowed_notifications, true ) ) {
					$notifications[] = $notification_id;
				}
			}

			$mappings = $this->sanitise_mappings( $raw['mappings'] ?? array(), $title, $form_id );

			if ( $enabled && ( empty( $notifications ) || empty( $mappings ) ) ) {
				// Never store an enabled-but-incomplete configuration: it
				// would attach an empty XML skeleton to live submissions.
				$enabled = false;
				add_settings_error(
					self::OPTION_NAME,
					"gfxs_incomplete_form_{$form_id}",
					sprintf(
						/* translators: %s: Gravity Forms form title. */
						__( '“%s” needs at least one notification and one valid mapping before XML can be attached — it has been left disabled.', 'gravity-forms-xml-submissions' ),
						$title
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

	/**
	 * Every form in any state (active, inactive, trashed).
	 *
	 * GFAPI's arguments are equality filters, not toggles, so all four
	 * combinations are fetched and merged.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_all_forms(): array {
		$all = array();

		foreach ( array( true, false ) as $active ) {
			foreach ( array( true, false ) as $trash ) {
				$forms = GFAPI::get_forms( $active, $trash );
				if ( is_array( $forms ) ) {
					foreach ( $forms as $form ) {
						$form_id = absint( rgar( $form, 'id' ) );
						if ( $form_id && ! isset( $all[ $form_id ] ) ) {
							$all[ $form_id ] = $form;
						}
					}
				}
			}
		}

		return array_values( $all );
	}

	/**
	 * Sanitise the mapping rows submitted for one form.
	 *
	 * @param mixed $raw_mappings Raw mapping rows.
	 * @return array<int, array<string, string>>
	 */
	private function sanitise_mappings( $raw_mappings, string $form_title, int $form_id ): array {
		$mappings = array();
		$rows     = array_values( (array) $raw_mappings );
		$invalid  = 0;

		if ( count( $rows ) > self::MAX_MAPPINGS ) {
			add_settings_error(
				self::OPTION_NAME,
				"gfxs_mapping_limit_{$form_id}",
				sprintf(
					/* translators: 1: Gravity Forms form title, 2: Maximum number of mappings. */
					__( '“%1$s” has more than %2$s mappings — only the first %2$s were saved.', 'gravity-forms-xml-submissions' ),
					$form_title,
					number_format_i18n( self::MAX_MAPPINGS )
				),
				'warning'
			);
		}

		foreach ( array_slice( $rows, 0, self::MAX_MAPPINGS ) as $mapping ) {
			if ( ! is_array( $mapping ) ) {
				++$invalid;
				continue;
			}

			$element = $this->sanitise_xml_name( $mapping['element'] ?? '' );
			$source  = is_scalar( $mapping['source'] ?? null ) ? sanitize_key( (string) $mapping['source'] ) : '';

			if ( '' === $element || ! in_array( $source, $this->get_source_types(), true ) ) {
				++$invalid;
				continue;
			}

			if ( 'field' === $source ) {
				$raw_value = array_key_exists( 'field_value', $mapping ) ? $mapping['field_value'] : ( $mapping['value'] ?? '' );
				$value     = is_scalar( $raw_value ) ? sanitize_text_field( (string) $raw_value ) : '';

				if ( ! preg_match( '/^\d+(?:\.\d+)?$/', $value ) ) {
					++$invalid;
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

		if ( $invalid > 0 ) {
			add_settings_error(
				self::OPTION_NAME,
				"gfxs_invalid_mappings_{$form_id}",
				sprintf(
					/* translators: 1: Number of mapping rows, 2: Gravity Forms form title. */
					_n(
						'%1$s mapping for “%2$s” was not saved: element names must start with a letter or underscore and use only letters, digits, “_”, “-” or “.”, and form field mappings need a field selected.',
						'%1$s mappings for “%2$s” were not saved: element names must start with a letter or underscore and use only letters, digits, “_”, “-” or “.”, and form field mappings need a field selected.',
						$invalid,
						'gravity-forms-xml-submissions'
					),
					number_format_i18n( $invalid ),
					$form_title
				),
				'warning'
			);
		}

		return $mappings;
	}

	public function render_settings_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage these settings.', 'gravity-forms-xml-submissions' ) );
		}

		$forms    = $this->get_all_forms();
		$settings = $this->get_settings();
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Gravity Forms XML Submissions', 'gravity-forms-xml-submissions' ); ?></h1>
			<p><?php echo esc_html__( 'Enable a form, choose its email notifications, then map XML elements to submission values.', 'gravity-forms-xml-submissions' ); ?></p>
			<?php
			// Unfiltered: options.php stores its "Settings saved." notice
			// under the "general" setting, so filtering would hide it.
			settings_errors();
			?>

			<form action="options.php" method="post" class="gfxs-settings-form">
				<?php settings_fields( 'gfxs_settings_group' ); ?>

				<?php if ( empty( $forms ) ) : ?>
					<p><?php echo esc_html__( 'Create a Gravity Forms form before configuring XML submissions.', 'gravity-forms-xml-submissions' ); ?></p>
				<?php else : ?>
					<p id="gfxs-live-region" class="screen-reader-text" aria-live="polite"></p>
					<?php foreach ( $forms as $form ) : ?>
						<?php $this->render_form_settings( $form, (array) ( $settings['forms'][ absint( rgar( $form, 'id' ) ) ] ?? array() ) ); ?>
					<?php endforeach; ?>
					<?php submit_button(); ?>
				<?php endif; ?>
			</form>
		</div>

		<style>
			.gfxs-form { background: #fff; border: 1px solid #c3c4c7; margin: 16px 0; padding: 16px; }
			.gfxs-form h2 { margin-top: 0; }
			.gfxs-form fieldset { margin: 16px 0; }
			.gfxs-hint { display: block; margin-top: 4px; }
			.gfxs-form legend { font-weight: 600; margin-bottom: 8px; }
			.gfxs-notifications label { display: block; margin: 6px 0; }
			.gfxs-table-wrap { overflow-x: auto; max-width: 100%; }
			.gfxs-mappings { border-collapse: collapse; min-width: 720px; width: 100%; }
			.gfxs-mappings th, .gfxs-mappings td { padding: 8px; text-align: left; vertical-align: middle; }
			.gfxs-mappings input[type="text"], .gfxs-mappings select { width: 100%; min-width: 140px; }
			.gfxs-mappings th:nth-child(1) { width: 26%; }
			.gfxs-mappings th:nth-child(2) { width: 26%; }
			.gfxs-mappings th:nth-child(3) { width: 38%; }
			.gfxs-mappings th:last-child { width: 10%; }
			.gfxs-mappings .gfxs-remove { border-color: #d63638; color: #b32d2e; min-height: 30px; width: auto; }
			.gfxs-mappings .gfxs-remove:hover,
			.gfxs-mappings .gfxs-remove:focus { background: #d63638; border-color: #d63638; color: #fff; }
			.gfxs-help-wrap { display: inline-block; position: relative; vertical-align: middle; margin-left: 4px; }
			.gfxs-help { align-items: center; border: 1px solid #646970; border-radius: 50%; box-sizing: border-box; cursor: pointer; display: inline-flex; font-size: 11px; height: 24px; justify-content: center; line-height: 22px; padding: 0; width: 24px; }
			.gfxs-help:hover,
			.gfxs-help:focus { color: var(--wp-admin-theme-color, #2271b1); }
			.gfxs-tooltip { background: #1d2327; border-radius: 3px; color: #fff; display: none; font-size: 12px; font-weight: 400; left: 50%; line-height: 1.4; padding: 8px 10px; position: absolute; text-align: left; top: calc(100% + 7px); transform: translateX(-50%); white-space: normal; width: 240px; z-index: 10; }
			.gfxs-tooltip::before { content: ""; height: 8px; left: 0; position: absolute; right: 0; top: -8px; }
			.gfxs-tooltip.is-visible { display: block; }
		</style>
		<script>
			document.addEventListener('DOMContentLoaded', function () {
				var liveRegion = document.getElementById('gfxs-live-region');

				function announce(message) {
					if (!liveRegion) {
						return;
					}
					liveRegion.textContent = '';
					window.setTimeout(function () {
						liveRegion.textContent = message;
					}, 50);
				}

				function updateMappingHeader(tbody) {
					var table = tbody.closest('table');
					if (!table) {
						return;
					}
					var head = table.querySelector('thead');
					if (head) {
						head.hidden = tbody.children.length === 0;
					}
				}

				function syncExpectedMappings(section) {
					var counter = section.querySelector('input[name$="[expected_mappings]"]');
					if (!counter) {
						return;
					}
					counter.value = section.querySelectorAll('.gfxs-mappings tbody tr').length;
				}

				function renumberRemoveButtons(scope) {
					(scope || document).querySelectorAll('.gfxs-mappings tbody').forEach(function (tbody) {
						tbody.querySelectorAll('.gfxs-remove').forEach(function (button, index) {
							button.setAttribute('aria-label', '<?php echo esc_js( __( 'Remove mapping', 'gravity-forms-xml-submissions' ) ); ?> ' + (index + 1));
						});
					});
				}

				function populateFieldSelect(row, formId) {
					var select = row.querySelector('.gfxs-field-value');
					var fields = document.getElementById('gfxs-fields-' + formId);
					var placeholder = document.createElement('option');

					placeholder.value = '';
					placeholder.textContent = '<?php echo esc_js( __( 'Select a field', 'gravity-forms-xml-submissions' ) ); ?>';
					select.appendChild(placeholder);

					if (!fields) {
						return;
					}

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
						var section = button.closest('.gfxs-form');
						var table = section.querySelector('tbody');
						var formId = button.dataset.formId;
						var index = parseInt(table.dataset.nextIndex, 10);
						var row = document.createElement('tr');
						var prefix = '<?php echo esc_js( self::OPTION_NAME ); ?>[forms][' + formId + '][mappings][' + index + ']';

						table.dataset.nextIndex = index + 1;
						row.innerHTML =
							'<td><input name="' + prefix + '[element]" type="text" spellcheck="false" autocomplete="off" required aria-label="<?php echo esc_js( __( 'XML element name', 'gravity-forms-xml-submissions' ) ); ?>"></td>' +
							'<td><select class="gfxs-source" name="' + prefix + '[source]" aria-label="<?php echo esc_js( __( 'Value source', 'gravity-forms-xml-submissions' ) ); ?>">' +
								'<option value="field"><?php echo esc_js( __( 'Form field', 'gravity-forms-xml-submissions' ) ); ?></option>' +
								'<option value="fixed"><?php echo esc_js( __( 'Fixed text', 'gravity-forms-xml-submissions' ) ); ?></option>' +
								'<option value="entry_id"><?php echo esc_js( __( 'Entry ID', 'gravity-forms-xml-submissions' ) ); ?></option>' +
								'<option value="reference"><?php echo esc_js( __( 'Generated reference', 'gravity-forms-xml-submissions' ) ); ?></option>' +
								'<option value="form_title"><?php echo esc_js( __( 'Form title', 'gravity-forms-xml-submissions' ) ); ?></option>' +
								'<option value="date_time"><?php echo esc_js( __( 'Submission date and time', 'gravity-forms-xml-submissions' ) ); ?></option>' +
							'</select></td>' +
							'<td class="gfxs-value-cell">' +
								'<select class="gfxs-field-value" name="' + prefix + '[field_value]" required aria-label="<?php echo esc_js( __( 'Field ID', 'gravity-forms-xml-submissions' ) ); ?>"></select>' +
								'<input class="gfxs-text-value" name="' + prefix + '[text_value]" type="text" aria-label="<?php echo esc_js( __( 'Fixed text or reference prefix', 'gravity-forms-xml-submissions' ) ); ?>" hidden disabled>' +
							'</td>' +
							'<td><button class="button button-secondary gfxs-remove" type="button"><?php echo esc_js( __( 'Remove', 'gravity-forms-xml-submissions' ) ); ?></button></td>';

						table.appendChild(row);
						populateFieldSelect(row, formId);
						updateValueControl(row);
						updateMappingHeader(table);
						syncExpectedMappings(section);
						renumberRemoveButtons(section);
						announce('<?php echo esc_js( __( 'Mapping row added.', 'gravity-forms-xml-submissions' ) ); ?>');
					});
				});

				document.querySelectorAll('.gfxs-mappings tbody tr').forEach(updateValueControl);
				renumberRemoveButtons(document);

				var settingsForm = document.querySelector('.gfxs-settings-form');

				function restoreSubmitButtons(form) {
					form.querySelectorAll('input[type="submit"], button[type="submit"]').forEach(function (button) {
						button.disabled = false;
						if (button.tagName === 'INPUT' && button.dataset.originalValue) {
							button.value = button.dataset.originalValue;
						}
					});
				}

				if (settingsForm) {
					settingsForm.addEventListener('submit', function (submitEvent) {
						if (settingsForm.dataset.submitting === '1') {
							submitEvent.preventDefault();
							return;
						}

						settingsForm.dataset.submitting = '1';
						settingsForm.querySelectorAll('input[type="submit"], button[type="submit"]').forEach(function (button) {
							if (button.tagName === 'INPUT' && !button.dataset.originalValue) {
								button.dataset.originalValue = button.value;
							}
							button.disabled = true;
							if (button.tagName === 'INPUT') {
								button.value = '<?php echo esc_js( __( 'Saving…', 'gravity-forms-xml-submissions' ) ); ?>';
							}
						});
					});

					window.addEventListener('pageshow', function (eventData) {
						if (eventData.persisted && settingsForm.dataset.submitting === '1') {
							settingsForm.dataset.submitting = '';
							restoreSubmitButtons(settingsForm);
						}
					});
				}

				document.addEventListener('change', function (eventData) {
					if (eventData.target.classList.contains('gfxs-source')) {
						updateValueControl(eventData.target.closest('tr'));
					}
				});

				document.addEventListener('click', function (eventData) {
					var removeButton;

					if (eventData.target.classList.contains('gfxs-remove')) {
						removeButton = eventData.target;
						var row = removeButton.closest('tr');
						var section = removeButton.closest('.gfxs-form');
						var tbody = row.closest('tbody');
						var nextRow = row.nextElementSibling || row.previousElementSibling;

						row.remove();
						updateMappingHeader(tbody);
						syncExpectedMappings(section);
						renumberRemoveButtons(section);

						var focusTarget = nextRow
							? nextRow.querySelector('.gfxs-remove')
							: section.querySelector('.gfxs-add');
						if (focusTarget) {
							focusTarget.focus();
						}

						announce('<?php echo esc_js( __( 'Mapping row removed.', 'gravity-forms-xml-submissions' ) ); ?>');
						return;
					}
				});

				// Tooltips (WCAG 1.4.13): shown on hover or focus, stay open
				// while the pointer is over the tooltip itself, and dismiss
				// with Escape without moving focus.
				function setTooltip(wrap, isVisible) {
					var tooltip = wrap.querySelector('.gfxs-tooltip');
					if (tooltip) {
						tooltip.classList.toggle('is-visible', isVisible);
					}
				}

				document.querySelectorAll('.gfxs-help-wrap').forEach(function (wrap) {
					var button = wrap.querySelector('.gfxs-help');

					wrap.addEventListener('mouseenter', function () {
						setTooltip(wrap, true);
					});
					wrap.addEventListener('mouseleave', function () {
						if (document.activeElement !== button) {
							setTooltip(wrap, false);
						}
					});
					if (button) {
						button.addEventListener('focus', function () {
							setTooltip(wrap, true);
						});
						button.addEventListener('blur', function () {
							setTooltip(wrap, false);
						});
						button.addEventListener('click', function () {
							setTooltip(wrap, true);
						});
					}
				});

				document.addEventListener('keydown', function (keyEvent) {
					if (keyEvent.key === 'Escape') {
						document.querySelectorAll('.gfxs-tooltip.is-visible').forEach(function (tooltip) {
							tooltip.classList.remove('is-visible');
						});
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
		$fields        = $this->get_field_choices( $form );
		$options       = $this->get_field_options( $fields );
		$title_id      = 'gfxs-form-title-' . $form_id;
		$root_hint_id  = 'gfxs-root-hint-' . $form_id;
		?>
		<section class="gfxs-form" role="group" aria-labelledby="<?php echo esc_attr( $title_id ); ?>">
			<h2 id="<?php echo esc_attr( $title_id ); ?>"><?php echo esc_html( rgar( $form, 'title' ) ); ?></h2>
			<input type="hidden" name="<?php echo esc_attr( $name_prefix ); ?>[expected_mappings]" value="<?php echo esc_attr( count( $mappings ) ); ?>">

			<label>
				<input name="<?php echo esc_attr( $name_prefix ); ?>[enabled]" type="checkbox" value="1" <?php checked( $enabled ); ?>>
				<?php echo esc_html__( 'Enable XML attachments for this form', 'gravity-forms-xml-submissions' ); ?>
			</label>

			<p>
				<label>
					<strong><?php echo esc_html__( 'XML root element', 'gravity-forms-xml-submissions' ); ?></strong><br>
					<input class="regular-text" name="<?php echo esc_attr( $name_prefix ); ?>[root]" type="text" value="<?php echo esc_attr( $root ); ?>" aria-describedby="<?php echo esc_attr( $root_hint_id ); ?>" spellcheck="false" autocomplete="off">
				</label>
				<span id="<?php echo esc_attr( $root_hint_id ); ?>" class="description gfxs-hint">
					<?php echo esc_html__( 'Start with a letter or underscore; use only letters, digits, “_”, “-” or “.”. The same rule applies to element names.', 'gravity-forms-xml-submissions' ); ?>
				</span>
			</p>

			<fieldset class="gfxs-notifications">
				<legend><?php echo esc_html__( 'Attach XML to notifications', 'gravity-forms-xml-submissions' ); ?></legend>
				<?php if ( empty( rgar( $form, 'notifications' ) ) ) : ?>
					<p><?php echo esc_html__( 'This form has no notifications yet.', 'gravity-forms-xml-submissions' ); ?></p>
				<?php endif; ?>
				<?php foreach ( (array) rgar( $form, 'notifications' ) as $notification_id => $notification ) : ?>
					<?php
					// Array keys that look numeric become integers in PHP;
					// compare as strings so saved selections stay ticked.
					$notification_id = sanitize_key( (string) $notification_id );
					?>
					<label>
						<input name="<?php echo esc_attr( $name_prefix ); ?>[notifications][]" type="checkbox" value="<?php echo esc_attr( $notification_id ); ?>" <?php checked( in_array( $notification_id, array_map( 'strval', $notifications ), true ) ); ?>>
						<?php echo esc_html( rgar( $notification, 'name' ) ); ?>
					</label>
				<?php endforeach; ?>
			</fieldset>

			<fieldset>
				<legend><?php echo esc_html__( 'XML mappings', 'gravity-forms-xml-submissions' ); ?></legend>
				<div class="gfxs-table-wrap">
					<table class="gfxs-mappings">
						<thead <?php echo empty( $mappings ) ? 'hidden' : ''; ?>>
							<tr>
								<th><?php echo esc_html__( 'XML element', 'gravity-forms-xml-submissions' ); ?></th>
								<th><?php echo esc_html__( 'Value source', 'gravity-forms-xml-submissions' ); ?></th>
								<th>
									<?php echo esc_html__( 'Field ID, fixed text or reference prefix', 'gravity-forms-xml-submissions' ); ?>
									<span class="gfxs-help-wrap">
										<button
											type="button"
											class="button-link gfxs-help"
											aria-label="<?php echo esc_attr__( 'Help for the value column', 'gravity-forms-xml-submissions' ); ?>"
											aria-describedby="gfxs-help-tip-<?php echo esc_attr( $form_id ); ?>"
										>?</button>
										<span
											id="gfxs-help-tip-<?php echo esc_attr( $form_id ); ?>"
											class="gfxs-tooltip"
											role="tooltip"
										><?php echo esc_html__( 'Select a field, enter fixed text or add an optional reference prefix. Entry ID, form title and submission date sources need no additional value.', 'gravity-forms-xml-submissions' ); ?></span>
									</span>
								</th>
								<th><span class="screen-reader-text"><?php echo esc_html__( 'Actions', 'gravity-forms-xml-submissions' ); ?></span></th>
							</tr>
						</thead>
						<tbody data-next-index="<?php echo esc_attr( count( $mappings ) ); ?>">
							<?php foreach ( $mappings as $index => $mapping ) : ?>
								<?php $this->render_mapping_row( $name_prefix, absint( $index ), (array) $mapping, $fields, $options ); ?>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>

				<datalist id="gfxs-fields-<?php echo esc_attr( $form_id ); ?>">
					<?php foreach ( $fields as $field_id => $label ) : ?>
						<option value="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</datalist>

				<p>
					<button class="button gfxs-add" data-form-id="<?php echo esc_attr( $form_id ); ?>" type="button">
						<?php echo esc_html__( 'Add mapping', 'gravity-forms-xml-submissions' ); ?>
					</button>
				</p>
			</fieldset>
			<?php // Must stay the last input in the section: see sanitise_settings(). ?>
			<input type="hidden" name="<?php echo esc_attr( $name_prefix ); ?>[complete]" value="1">
		</section>
		<?php
	}

	/**
	 * @param array<string, string> $mapping Mapping configuration.
	 * @param array<string, string> $fields  Field choices for the form.
	 * @param array<string, string> $options Escaped option markup from get_field_options().
	 */
	private function render_mapping_row( string $name_prefix, int $index, array $mapping, array $fields, array $options ): void {
		$row_name  = $name_prefix . '[mappings][' . $index . ']';
		$source    = (string) ( $mapping['source'] ?? '' );
		$value     = (string) ( $mapping['value'] ?? '' );
		$is_field  = 'field' === $source;
		$uses_text = in_array( $source, array( 'fixed', 'reference' ), true );

		if ( isset( $fields[ $value ] ) ) {
			$options[ $value ] = $this->get_field_option( $value, $fields[ $value ], true );
		}
		?>
		<tr>
			<td>
				<input name="<?php echo esc_attr( $row_name ); ?>[element]" type="text" spellcheck="false" autocomplete="off" value="<?php echo esc_attr( $mapping['element'] ?? '' ); ?>" required aria-label="<?php echo esc_attr__( 'XML element name', 'gravity-forms-xml-submissions' ); ?>">
			</td>
			<td>
				<select class="gfxs-source" name="<?php echo esc_attr( $row_name ); ?>[source]" aria-label="<?php echo esc_attr__( 'Value source', 'gravity-forms-xml-submissions' ); ?>">
					<?php foreach ( $this->get_source_labels() as $source_value => $label ) : ?>
						<option value="<?php echo esc_attr( $source_value ); ?>" <?php selected( $mapping['source'] ?? '', $source_value ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
			<td class="gfxs-value-cell">
				<select class="gfxs-field-value" name="<?php echo esc_attr( $row_name ); ?>[field_value]" required aria-label="<?php echo esc_attr__( 'Field ID', 'gravity-forms-xml-submissions' ); ?>" <?php echo $is_field ? '' : 'hidden disabled'; ?>>
					<option value=""><?php echo esc_html__( 'Select a field', 'gravity-forms-xml-submissions' ); ?></option>
					<?php if ( $is_field && '' !== $value && ! array_key_exists( $value, $fields ) ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" selected><?php echo esc_html( $value . ' — ' . __( 'Unavailable field', 'gravity-forms-xml-submissions' ) ); ?></option>
					<?php endif; ?>
					<?php echo implode( "\n", $options ); // Escaped in get_field_option(). ?>
				</select>
				<input class="gfxs-text-value" name="<?php echo esc_attr( $row_name ); ?>[text_value]" type="text" value="<?php echo esc_attr( $value ); ?>" aria-label="<?php echo esc_attr__( 'Fixed text or reference prefix', 'gravity-forms-xml-submissions' ); ?>" <?php echo $uses_text ? '' : 'hidden disabled'; ?>>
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
	 * The document is generated once per entry per request and reused for
	 * every matching notification. Files live in a protected uploads
	 * sub-directory (denied to web clients, mode 0600) under unpredictable
	 * names, and are removed on shutdown; an hourly cron removes anything
	 * left behind by a crashed request.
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

		if ( ! is_array( $config ) || empty( $config['enabled'] ) || empty( $config['mappings'] ) ) {
			return $notification;
		}

		$notification_id = sanitize_key( rgar( $notification, 'id' ) );
		if ( ! in_array( $notification_id, (array) ( $config['notifications'] ?? array() ), true ) ) {
			return $notification;
		}

		$entry_id  = absint( rgar( $entry, 'id' ) );
		$cache_key = $form_id . ':' . $entry_id;

		if ( isset( $this->generated_paths[ $cache_key ] ) ) {
			$path = $this->generated_paths[ $cache_key ];
		} else {
			$xml = $this->create_xml( $config, $form, $entry );
			if ( ! $xml ) {
				$this->log_error( 'Unable to create the XML document.' );
				return $notification;
			}

			$path = $this->write_xml_file( $xml, $entry_id );
			if ( ! $path ) {
				return $notification;
			}

			$this->generated_paths[ $cache_key ] = $path;
			$this->temporary_files[]             = $path;
		}

		if ( ! is_file( $path ) ) {
			$this->log_error( 'The temporary XML attachment disappeared before sending.' );
			unset( $this->generated_paths[ $cache_key ] );
			return $notification;
		}

		$notification['attachments']   = is_array( rgar( $notification, 'attachments' ) ) ? rgar( $notification, 'attachments' ) : array();
		$notification['attachments'][] = $path;

		return $notification;
	}

	/**
	 * Serialise the document to disk safely, or return an empty string.
	 *
	 * @param DOMDocument $xml      Built document.
	 * @param int         $entry_id Entry ID.
	 */
	private function write_xml_file( DOMDocument $xml, int $entry_id ): string {
		$content = $xml->saveXML();

		if ( ! is_string( $content ) ) {
			$this->log_error( 'Unable to serialise the XML document.' );
			return '';
		}

		if ( strlen( $content ) > self::MAX_XML_BYTES ) {
			$this->log_error(
				sprintf(
					'Generated XML is %d bytes and exceeds the %d byte attachment limit. No attachment was created.',
					strlen( $content ),
					self::MAX_XML_BYTES
				)
			);
			return '';
		}

		$dir = $this->get_attachment_dir();
		if ( '' === $dir ) {
			return '';
		}

		// Exclusive create ("x") under a random name: never overwrites or
		// follows an existing file, and needs no directory scan.
		$path   = '';
		$handle = false;
		for ( $attempt = 0; $attempt < 3 && false === $handle; $attempt++ ) {
			$path   = trailingslashit( $dir ) . sprintf( 'gfxs-%d-%s.xml', $entry_id, wp_generate_password( 16, false, false ) );
			$handle = @fopen( $path, 'xb' );
		}

		if ( false === $handle ) {
			$this->log_error( 'Unable to create the temporary XML attachment.' );
			return '';
		}

		// Owner read/write only, applied before any submission data is
		// written, so other tenants on shared hosting cannot read it. If this
		// fails the directory-level protections (.htaccess / 0700 / random
		// name) remain, so the failure is logged rather than treated as fatal.
		if ( ! @chmod( $path, 0600 ) ) {
			$this->log_error( sprintf( 'Unable to set owner-only permissions on %s.', $path ) );
		}

		$written = fwrite( $handle, $content );
		fclose( $handle );

		if ( strlen( $content ) !== $written ) {
			wp_delete_file( $path );
			$this->log_error( 'Unable to save the temporary XML attachment.' );
			return '';
		}

		return $path;
	}

	/**
	 * Protected (non-web-readable) directory for generated attachments.
	 */
	private function get_attachment_dir(): string {
		if ( null !== $this->attachment_dir && is_dir( $this->attachment_dir ) ) {
			return $this->attachment_dir;
		}

		$uploads = wp_upload_dir( null, false );
		$dir     = trailingslashit( $uploads['basedir'] ) . self::ATTACHMENT_DIR;

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			$this->log_error( sprintf( 'Unable to create the protected attachment directory %s.', $dir ) );
			return '';
		}

		@chmod( $dir, 0700 );

		$htaccess = trailingslashit( $dir ) . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			if ( false === @file_put_contents(
				$htaccess,
				"<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n"
			) ) {
				$this->log_error( 'Unable to write the .htaccess protection file for generated attachments.' );
			}
		}

		$index = trailingslashit( $dir ) . 'index.html';
		if ( ! file_exists( $index ) && false === @file_put_contents( $index, '' ) ) {
			$this->log_error( 'Unable to write index.html for the attachment directory.' );
		}

		$this->attachment_dir = $dir;

		return $dir;
	}

	/**
	 * Delete leftover attachment files older than one hour.
	 *
	 * Covers requests that died before `shutdown` ran (OOM, kill -9).
	 */
	public function cleanup_stale_files(): void {
		self::delete_stale_attachment_files( HOUR_IN_SECONDS );
	}

	/**
	 * @param int $max_age Maximum file age in seconds.
	 */
	private static function delete_stale_attachment_files( int $max_age = HOUR_IN_SECONDS ): void {
		$uploads = wp_upload_dir( null, false );
		$pattern = trailingslashit( $uploads['basedir'] ) . self::ATTACHMENT_DIR . '/gfxs-*.xml';
		$files   = glob( $pattern );

		if ( ! is_array( $files ) ) {
			return;
		}

		foreach ( $files as $file ) {
			if ( is_string( $file ) && is_file( $file ) && ( time() - (int) filemtime( $file ) ) > $max_age ) {
				wp_delete_file( $file );
			}
		}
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
		$source = (string) ( $mapping['source'] ?? '' );
		$value  = (string) ( $mapping['value'] ?? '' );

		switch ( $source ) {
			case 'field':
				if ( array_key_exists( $value, $entry ) ) {
					return $this->normalise_value( $entry[ $value ] );
				}

				// Multi-input fields (checkboxes, name, address…) store their
				// values under sub-input keys such as "3.1"; the parent ID has
				// no entry key of its own, so let the field combine them.
				$field = ( false === strpos( $value, '.' ) && method_exists( 'GFAPI', 'get_field' ) )
					? GFAPI::get_field( $form, $value )
					: null;
				if ( is_object( $field ) && is_array( $field->inputs ?? null ) && method_exists( $field, 'get_value_export' ) ) {
					return $this->normalise_value( $field->get_value_export( $entry, $value ) );
				}

				$this->log_error( sprintf( 'Mapped field %s is missing from the entry — the form field may have been deleted.', $value ) );
				return '';
			case 'fixed':
				return $this->normalise_value( $value );
			case 'entry_id':
				return (string) absint( rgar( $entry, 'id' ) );
			case 'reference':
				return $this->normalise_value( $value ) . absint( rgar( $entry, 'id' ) );
			case 'form_title':
				return $this->normalise_value( rgar( $form, 'title' ) );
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
	 * Invalid UTF-8 is repaired and characters that are illegal in XML 1.0
	 * (C0 controls, U+FFFE, U+FFFF) are stripped, so pasted spreadsheet/PDF
	 * content cannot produce malformed documents.
	 *
	 * @param mixed $value Submission value.
	 */
	private function normalise_value( $value ): string {
		if ( is_scalar( $value ) ) {
			$string = (string) $value;
		} elseif ( is_array( $value ) ) {
			$encoded = wp_json_encode( $value );
			$string  = is_string( $encoded ) ? $encoded : '';
		} else {
			return '';
		}

		if ( '' === $string ) {
			return '';
		}

		if ( ! preg_match( '//u', $string ) ) {
			$string = function_exists( 'mb_convert_encoding' )
				? (string) mb_convert_encoding( $string, 'UTF-8', 'UTF-8' )
				: (string) @iconv( 'UTF-8', 'UTF-8//IGNORE', $string );
		}

		return (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', $string );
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
			if ( ! is_object( $field ) || ! isset( $field->id ) || ! empty( $field->displayOnly ) ) {
				continue;
			}

			$field_id             = (string) $field->id;
			/* translators: %s: Field ID. */
			$label                = (string) ( $field->label ?: sprintf( __( 'Field %s', 'gravity-forms-xml-submissions' ), $field_id ) );
			$choices[ $field_id ] = $label;

			if ( is_array( $field->inputs ?? null ) ) {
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
	 * Unselected option markup for every field, built once per form: escaping
	 * the whole list again for each mapping row dominated the settings screen.
	 *
	 * @param array<string, string> $fields Field choices for the form.
	 * @return array<string, string> Escaped markup keyed by field ID.
	 */
	private function get_field_options( array $fields ): array {
		$options = array();

		foreach ( $fields as $field_id => $label ) {
			$options[ $field_id ] = $this->get_field_option( (string) $field_id, $label, false );
		}

		return $options;
	}

	private function get_field_option( string $field_id, string $label, bool $is_selected ): string {
		return sprintf(
			'<option value="%1$s" %2$s>%3$s</option>',
			esc_attr( $field_id ),
			selected( $is_selected, true, false ),
			esc_html( $field_id . ' — ' . $label )
		);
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

register_activation_hook( __FILE__, array( 'GFXS_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'GFXS_Plugin', 'deactivate' ) );

new GFXS_Plugin();
