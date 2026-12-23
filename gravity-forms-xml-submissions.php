<?php
/**
 * Plugin Name: Gravity Forms XML Submissions
 * Description: Creates configurable XML attachments from Gravity Forms submissions.
 * Version: 1.2.0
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
	private const VERSION         = '1.2.0';
	private const OPTION_NAME     = 'gfxs_settings';
	private const CAPABILITY      = 'manage_options';
	private const MAX_MAPPINGS    = 100;
	private const MAX_XML_BYTES   = 8192000; // 8 MB — most mail servers reject attachments above ~10 MB.
	private const ATTACHMENT_DIR  = 'gfxs-attachments';
	private const CLEANUP_HOOK    = 'gfxs_cleanup_temp_attachments';

	/**
	 * Accepted element names, shared by the server check and the inputs'
	 * `pattern` attribute (hence the escaped hyphen, which browsers require).
	 */
	private const XML_NAME_PATTERN = '[A-Za-z_][A-Za-z0-9._\-]*';

	/**
	 * Temporary files created during the current request.
	 *
	 * @var string[]
	 */
	private array $temporary_files = array();

	/**
	 * Generated XML paths for the current request, keyed by entry ID and content, so
	 * matching notifications share one file but an entry that changes mid-request
	 * (one background worker can send many notifications) is never served stale XML.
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

	/**
	 * Hook suffix of the settings screen, once registered.
	 *
	 * @var string
	 */
	private string $page_hook = '';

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
		add_option( self::OPTION_NAME, array( 'forms' => array() ), '', false );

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

	/**
	 * Nothing sweeps the directory once the plugin is off, so remove every
	 * generated file now, however recent.
	 *
	 * @param bool $network_wide Whether a multisite network is deactivating the plugin.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( ! $network_wide ) {
			wp_clear_scheduled_hook( self::CLEANUP_HOOK );
			self::delete_attachment_files( 0 );
			return;
		}

		foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
			switch_to_blog( (int) $site_id );
			self::deactivate();
			restore_current_blog();
		}
	}

	public function initialise(): void {
		add_action( 'init', array( $this, 'load_textdomain' ) );

		// Registered before the dependency checks: leftover files hold
		// submission data and must be swept even while Gravity Forms is off.
		add_action( self::CLEANUP_HOOK, array( $this, 'cleanup_stale_files' ) );
		self::schedule_cleanup();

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
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'add_settings_link' ) );
		add_filter( 'gform_notification', array( $this, 'attach_xml' ), 10, 3 );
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
		$this->page_hook = (string) add_submenu_page(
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
		// and creating an autoloaded option. Create it up front instead, but
		// only when saving: admin_init also runs on every AJAX request.
		if ( 'options.php' === ( $GLOBALS['pagenow'] ?? '' ) ) {
			if ( false === get_option( self::OPTION_NAME, false ) ) {
				add_option( self::OPTION_NAME, array( 'forms' => array() ), '', false );
			}

			// Version 1.0.0 created the option with autoloading on.
			wp_set_option_autoload( self::OPTION_NAME, false );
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
	 * The settings screen submits only the forms that were edited, so large
	 * sites stay under PHP's max_input_vars. Every other form that still
	 * exists keeps its stored configuration.
	 *
	 * @param mixed $input Submitted option value.
	 * @return array{forms: array<int, array<string, mixed>>}
	 */
	public function sanitise_settings( $input ): array {
		if ( ! current_user_can( self::CAPABILITY ) || ! is_array( $input ) || ! isset( $input['forms'] ) || ! is_array( $input['forms'] ) ) {
			return $this->get_settings();
		}

		$form_ids = $this->get_form_ids();
		if ( empty( $form_ids ) ) {
			return $this->get_settings();
		}

		$previous_forms = $this->get_settings()['forms'];
		$clean          = array( 'forms' => array() );
		$has_counters   = false;

		foreach ( $form_ids as $form_id ) {
			$raw  = $input['forms'][ $form_id ] ?? null;
			$form = is_array( $raw ) ? GFAPI::get_form( $form_id ) : null;

			// Not submitted, or not loadable: keep what is stored.
			if ( ! is_array( $form ) ) {
				if ( isset( $previous_forms[ $form_id ] ) && is_array( $previous_forms[ $form_id ] ) ) {
					$clean['forms'][ $form_id ] = $previous_forms[ $form_id ];
				}
				continue;
			}

			// settings_errors() prints messages as raw HTML, and form titles
			// can be edited by non-administrators, so escape them here.
			$title = esc_html( (string) rgar( $form, 'title' ) );

			// Truncated POST: PHP's max_input_vars keeps only the first N
			// fields, in document order. Each form section starts with an
			// integrity counter and ends with a `complete` sentinel; if the
			// counter arrived but the sentinel or some rendered rows did not,
			// this form was cut off — keep the stored configuration.
			if ( isset( $raw['expected_mappings'] ) && is_numeric( (string) $raw['expected_mappings'] ) ) {
				$has_counters = true;
				$rendered     = absint( $raw['expected_mappings'] );
				$submitted    = count( (array) ( $raw['mappings'] ?? array() ) );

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

		// The settings screen closes with its own sentinel, so a cut that
		// falls between two forms is reported as well.
		if ( $has_counters && ! isset( $input['complete'] ) ) {
			add_settings_error(
				self::OPTION_NAME,
				'gfxs_truncated',
				sprintf(
					/* translators: %s: Maximum number of form values PHP accepts per request. */
					__( 'Some of your changes may not have been saved, because the end of this save did not arrive. Please check your forms below. If it happens again, edit fewer forms at a time, or ask your host to raise PHP’s max_input_vars limit (currently %s).', 'gravity-forms-xml-submissions' ),
					number_format_i18n( (int) ini_get( 'max_input_vars' ) )
				),
				'warning'
			);
		}

		return $clean;
	}

	/**
	 * IDs of every form in any state: active first, then inactive, then trashed.
	 *
	 * The arguments are equality filters, not toggles, so all four
	 * combinations are fetched.
	 *
	 * @return int[]
	 */
	private function get_form_ids(): array {
		$form_ids = array();

		foreach ( array( false, true ) as $trash ) {
			foreach ( array( true, false ) as $active ) {
				$form_ids = array_merge( $form_ids, (array) GFFormsModel::get_form_ids( $active, $trash ) );
			}
		}

		return array_values( array_unique( array_filter( array_map( 'absint', $form_ids ) ) ) );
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

	/**
	 * Load the settings screen's stylesheet and script, on that screen only.
	 */
	public function enqueue_assets( string $hook_suffix ): void {
		if ( '' === $this->page_hook || $hook_suffix !== $this->page_hook ) {
			return;
		}

		wp_enqueue_style( 'gfxs-settings', plugins_url( 'assets/settings.css', __FILE__ ), array(), self::VERSION );
		wp_enqueue_script(
			'gfxs-settings',
			plugins_url( 'assets/settings.js', __FILE__ ),
			array(),
			self::VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
	}

	/**
	 * @param string[] $links Action links shown on the Plugins screen.
	 * @return string[]
	 */
	public function add_settings_link( $links ): array {
		$link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=gfxs-settings' ) ),
			esc_html__( 'Settings', 'gravity-forms-xml-submissions' )
		);

		return array_merge( array( $link ), (array) $links );
	}

	public function render_settings_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to manage these settings.', 'gravity-forms-xml-submissions' ) );
		}

		$configs = $this->get_settings()['forms'];
		$forms   = array();
		foreach ( $this->get_form_ids() as $form_id ) {
			$form = GFAPI::get_form( $form_id );

			// A trashed form cannot be submitted, so it is only worth showing
			// when it has a configuration to review.
			if ( is_array( $form ) && ( ! rgar( $form, 'is_trash' ) || ! empty( $configs[ $form_id ] ) ) ) {
				$forms[ $form_id ] = $form;
			}
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Gravity Forms XML Submissions', 'gravity-forms-xml-submissions' ); ?></h1>
			<?php
			// Unfiltered: options.php stores its "Settings saved." notice
			// under the "general" setting, so filtering would hide it.
			settings_errors();
			?>

			<?php if ( empty( $forms ) ) : ?>
				<p><?php echo esc_html__( 'XML attachments are configured per form, and there are no forms yet.', 'gravity-forms-xml-submissions' ); ?></p>
				<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=gf_new_form' ) ); ?>"><?php echo esc_html__( 'Create a form', 'gravity-forms-xml-submissions' ); ?></a></p>
			<?php else : ?>
				<p><?php echo esc_html__( 'Open a form, choose the email notifications that should carry the XML, then map XML elements to submission values.', 'gravity-forms-xml-submissions' ); ?></p>
				<noscript><div class="notice notice-warning inline"><p><?php echo esc_html__( 'Turn on JavaScript to change these settings.', 'gravity-forms-xml-submissions' ); ?></p></div></noscript>

				<?php // autocomplete="off" stops Firefox restoring stale values, including the hidden row counters, on reload. ?>
				<form
					action="options.php"
					method="post"
					class="gfxs-settings-form"
					autocomplete="off"
					data-saving="<?php echo esc_attr__( 'Saving…', 'gravity-forms-xml-submissions' ); ?>"
					data-unavailable-field="<?php echo esc_attr__( 'Unavailable field', 'gravity-forms-xml-submissions' ); ?>"
					data-row-added="<?php echo esc_attr__( 'Mapping added.', 'gravity-forms-xml-submissions' ); ?>"
					data-row-removed="<?php echo esc_attr__( 'Mapping removed.', 'gravity-forms-xml-submissions' ); ?>"
				>
					<?php settings_fields( 'gfxs_settings_group' ); ?>
					<p class="screen-reader-text gfxs-live-region" aria-live="polite"></p>
					<?php foreach ( $forms as $form_id => $form ) : ?>
						<?php $this->render_form_settings( $form, (array) ( $configs[ $form_id ] ?? array() ), 1 === count( $forms ) ); ?>
					<?php endforeach; ?>
					<?php // Must stay the last field of the form: see sanitise_settings(). ?>
					<input type="hidden" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[complete]" value="1">
					<?php
					// Enabled by settings.js: the mapping rows do not exist without it.
					submit_button( '', 'primary', 'submit', true, array( 'disabled' => 'disabled' ) );
					?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * @param array<string, mixed> $form Gravity Forms form.
	 * @param array<string, mixed> $config Saved configuration.
	 */
	private function render_form_settings( array $form, array $config, bool $is_open ): void {
		$form_id       = absint( rgar( $form, 'id' ) );
		$name_prefix   = self::OPTION_NAME . '[forms][' . $form_id . ']';
		$id_prefix     = 'gfxs-' . $form_id;
		$enabled       = ! empty( $config['enabled'] );
		$root          = $config['root'] ?? 'submission';
		$notifications = array_map( 'strval', (array) ( $config['notifications'] ?? array() ) );
		$mappings      = array();
		foreach ( (array) ( $config['mappings'] ?? array() ) as $mapping ) {
			$mappings[] = array(
				'element' => (string) ( $mapping['element'] ?? '' ),
				'source'  => (string) ( $mapping['source'] ?? '' ),
				'value'   => (string) ( $mapping['value'] ?? '' ),
			);
		}
		$fields        = $this->get_field_choices( $form );
		?>
		<details class="gfxs-form" data-form-id="<?php echo esc_attr( $form_id ); ?>" aria-labelledby="<?php echo esc_attr( $id_prefix ); ?>-title" <?php echo $is_open ? 'open' : ''; ?>>
			<summary>
				<h2 id="<?php echo esc_attr( $id_prefix ); ?>-title"><?php echo esc_html( rgar( $form, 'title' ) ); ?></h2>
				<?php if ( $enabled ) : ?>
					<span class="gfxs-status gfxs-status-on">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: Number of mappings. */
								_n( 'On, %s mapping', 'On, %s mappings', count( $mappings ), 'gravity-forms-xml-submissions' ),
								number_format_i18n( count( $mappings ) )
							)
						);
						?>
					</span>
				<?php else : ?>
					<span class="gfxs-status"><?php echo esc_html__( 'Off', 'gravity-forms-xml-submissions' ); ?></span>
				<?php endif; ?>
				<?php if ( rgar( $form, 'is_trash' ) ) : ?>
					<span class="gfxs-status"><?php echo esc_html__( 'In trash', 'gravity-forms-xml-submissions' ); ?></span>
				<?php elseif ( ! rgar( $form, 'is_active' ) ) : ?>
					<span class="gfxs-status"><?php echo esc_html__( 'Inactive form', 'gravity-forms-xml-submissions' ); ?></span>
				<?php endif; ?>
				<span class="gfxs-status gfxs-status-changed" hidden><?php echo esc_html__( 'Unsaved changes', 'gravity-forms-xml-submissions' ); ?></span>
			</summary>

			<div class="gfxs-form-body">
				<input type="hidden" name="<?php echo esc_attr( $name_prefix ); ?>[expected_mappings]" value="<?php echo esc_attr( count( $mappings ) ); ?>">

				<label>
					<input name="<?php echo esc_attr( $name_prefix ); ?>[enabled]" type="checkbox" value="1" <?php checked( $enabled ); ?>>
					<?php echo esc_html__( 'Enable XML attachments for this form', 'gravity-forms-xml-submissions' ); ?>
				</label>

				<fieldset class="gfxs-notifications">
					<legend><?php echo esc_html__( 'Attach XML to notifications', 'gravity-forms-xml-submissions' ); ?></legend>
					<?php if ( empty( rgar( $form, 'notifications' ) ) ) : ?>
						<p>
							<?php echo esc_html__( 'This form has no notifications yet.', 'gravity-forms-xml-submissions' ); ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=gf_edit_forms&view=settings&subview=notification&id=' . $form_id ) ); ?>"><?php echo esc_html__( 'Add a notification', 'gravity-forms-xml-submissions' ); ?></a>
						</p>
					<?php endif; ?>
					<?php foreach ( (array) rgar( $form, 'notifications' ) as $notification_id => $notification ) : ?>
						<?php
						// Array keys that look numeric become integers in PHP;
						// compare as strings so saved selections stay ticked.
						$notification_id = sanitize_key( (string) $notification_id );
						?>
						<label>
							<input name="<?php echo esc_attr( $name_prefix ); ?>[notifications][]" type="checkbox" value="<?php echo esc_attr( $notification_id ); ?>" <?php checked( in_array( $notification_id, $notifications, true ) ); ?>>
							<?php echo esc_html( rgar( $notification, 'name' ) ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>

				<p>
					<label for="<?php echo esc_attr( $id_prefix ); ?>-root"><strong><?php echo esc_html__( 'XML root element', 'gravity-forms-xml-submissions' ); ?></strong></label><br>
					<input id="<?php echo esc_attr( $id_prefix ); ?>-root" class="regular-text" name="<?php echo esc_attr( $name_prefix ); ?>[root]" type="text" value="<?php echo esc_attr( $root ); ?>" required pattern="<?php echo esc_attr( self::XML_NAME_PATTERN ); ?>" title="<?php echo esc_attr( $this->get_xml_name_hint() ); ?>" aria-describedby="<?php echo esc_attr( $id_prefix ); ?>-root-hint" spellcheck="false" autocapitalize="none">
					<span id="<?php echo esc_attr( $id_prefix ); ?>-root-hint" class="description gfxs-hint"><?php echo esc_html( $this->get_xml_name_hint() ); ?></span>
				</p>

				<fieldset>
					<legend><?php echo esc_html__( 'XML mappings', 'gravity-forms-xml-submissions' ); ?></legend>
					<p class="description"><?php echo esc_html__( 'Each mapping adds one XML element. A generated reference is your prefix followed by the entry ID, such as APP-1042.', 'gravity-forms-xml-submissions' ); ?></p>
					<table class="gfxs-mappings">
						<thead hidden>
							<tr>
								<th scope="col"><span class="screen-reader-text"><?php echo esc_html__( 'Mapping', 'gravity-forms-xml-submissions' ); ?></span></th>
								<th scope="col" id="<?php echo esc_attr( $id_prefix ); ?>-col-element"><?php echo esc_html__( 'XML element', 'gravity-forms-xml-submissions' ); ?></th>
								<th scope="col" id="<?php echo esc_attr( $id_prefix ); ?>-col-source"><?php echo esc_html__( 'Value source', 'gravity-forms-xml-submissions' ); ?></th>
								<th scope="col" id="<?php echo esc_attr( $id_prefix ); ?>-col-value"><?php echo esc_html__( 'Value', 'gravity-forms-xml-submissions' ); ?></th>
								<th scope="col"><span class="screen-reader-text"><?php echo esc_html__( 'Actions', 'gravity-forms-xml-submissions' ); ?></span></th>
							</tr>
						</thead>
						<tbody data-max="<?php echo esc_attr( self::MAX_MAPPINGS ); ?>"></tbody>
					</table>

					<?php
					// settings.js builds the rows from this template when the form is
					// opened. Rendering every row with its own copy of the field list
					// made the page around 1 MB on sites with many forms. Saving
					// stays disabled until the script has run.
					?>
					<template><?php $this->render_mapping_row( $form_id, $fields ); ?></template>
					<script type="application/json" class="gfxs-saved-mappings"><?php echo wp_json_encode( $mappings, JSON_HEX_TAG | JSON_HEX_AMP ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Inert data block; "<" and "&" are hex-encoded. ?></script>

					<p>
						<button class="button gfxs-add" type="button"><?php echo esc_html__( 'Add mapping', 'gravity-forms-xml-submissions' ); ?></button>
						<span class="description gfxs-limit" hidden>
							<?php
							echo esc_html(
								sprintf(
									/* translators: %s: Maximum number of mappings. */
									__( 'This form has the maximum of %s mappings.', 'gravity-forms-xml-submissions' ),
									number_format_i18n( self::MAX_MAPPINGS )
								)
							);
							?>
						</span>
					</p>
				</fieldset>
				<?php // Must stay the last field of the section: see sanitise_settings(). ?>
				<input type="hidden" name="<?php echo esc_attr( $name_prefix ); ?>[complete]" value="1">
			</div>
		</details>
		<?php
	}

	/**
	 * Template for one mapping row. settings.js replaces `__INDEX__`.
	 *
	 * @param array<string, string> $fields Field choices for the form.
	 */
	private function render_mapping_row( int $form_id, array $fields ): void {
		$row_name  = self::OPTION_NAME . "[forms][{$form_id}][mappings][__INDEX__]";
		$row_id    = "gfxs-{$form_id}-row-__INDEX__";
		$column_id = "gfxs-{$form_id}-col-";
		?>
		<tr>
			<td id="<?php echo esc_attr( $row_id ); ?>" class="gfxs-row-label"><span class="gfxs-row-word"><?php echo esc_html__( 'Mapping', 'gravity-forms-xml-submissions' ); ?></span> <span class="gfxs-row-number"></span></td>
			<td data-label="<?php echo esc_attr__( 'XML element', 'gravity-forms-xml-submissions' ); ?>">
				<input class="gfxs-element" name="<?php echo esc_attr( $row_name ); ?>[element]" type="text" required pattern="<?php echo esc_attr( self::XML_NAME_PATTERN ); ?>" title="<?php echo esc_attr( $this->get_xml_name_hint() ); ?>" aria-labelledby="<?php echo esc_attr( "{$column_id}element {$row_id}" ); ?>" spellcheck="false" autocapitalize="none">
			</td>
			<td data-label="<?php echo esc_attr__( 'Value source', 'gravity-forms-xml-submissions' ); ?>">
				<select class="gfxs-source" name="<?php echo esc_attr( $row_name ); ?>[source]" aria-labelledby="<?php echo esc_attr( "{$column_id}source {$row_id}" ); ?>">
					<?php foreach ( $this->get_source_labels() as $source => $label ) : ?>
						<option value="<?php echo esc_attr( $source ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
			<td data-label="<?php echo esc_attr__( 'Value', 'gravity-forms-xml-submissions' ); ?>">
				<select class="gfxs-field-value" name="<?php echo esc_attr( $row_name ); ?>[field_value]" required aria-labelledby="<?php echo esc_attr( "{$column_id}value {$row_id}" ); ?>">
					<option value=""><?php echo esc_html__( 'Select a field', 'gravity-forms-xml-submissions' ); ?></option>
					<?php foreach ( $fields as $field_id => $label ) : ?>
						<option value="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $field_id . ' — ' . $label ); ?></option>
					<?php endforeach; ?>
				</select>
				<input class="gfxs-text-value" name="<?php echo esc_attr( $row_name ); ?>[text_value]" type="text" data-fixed-placeholder="<?php echo esc_attr__( 'Enter fixed text', 'gravity-forms-xml-submissions' ); ?>" data-reference-placeholder="<?php echo esc_attr__( 'Optional prefix', 'gravity-forms-xml-submissions' ); ?>" aria-labelledby="<?php echo esc_attr( "{$column_id}value {$row_id}" ); ?>">
			</td>
			<td>
				<button id="<?php echo esc_attr( $row_id ); ?>-remove" class="button gfxs-remove" type="button" aria-labelledby="<?php echo esc_attr( "{$row_id}-remove {$row_id}" ); ?>"><?php echo esc_html__( 'Remove', 'gravity-forms-xml-submissions' ); ?></button>
			</td>
		</tr>
		<?php
	}

	/**
	 * Add the generated XML file to a configured notification.
	 *
	 * Notifications that need the same document share one file. Files live in a protected uploads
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

		$xml     = $this->create_xml( $config, $form, $entry );
		$content = $xml ? $xml->saveXML() : false;
		if ( ! is_string( $content ) ) {
			$this->log_error( 'Unable to create the XML document.' );
			return $notification;
		}

		$path = $this->write_xml_file( $content, absint( rgar( $entry, 'id' ) ) );
		if ( '' === $path ) {
			return $notification;
		}

		// Gravity Forms also accepts a single path here, so keep a string
		// set by another plugin instead of discarding it.
		$notification['attachments']   = array_filter( (array) rgar( $notification, 'attachments' ) );
		$notification['attachments'][] = $path;

		return $notification;
	}

	/**
	 * Write the document to a protected temporary file, or reuse the file already
	 * holding this exact content. Returns an empty string on failure.
	 *
	 * @param string $content  Serialised XML.
	 * @param int    $entry_id Entry ID.
	 */
	private function write_xml_file( string $content, int $entry_id ): string {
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

		$cache_key = $dir . ':' . $entry_id . ':' . md5( $content );
		if ( isset( $this->generated_paths[ $cache_key ] ) && is_file( $this->generated_paths[ $cache_key ] ) ) {
			return $this->generated_paths[ $cache_key ];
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

		// Tracked from the moment it exists, so shutdown removes it even if
		// writing fails part-way.
		$this->temporary_files[] = $path;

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

		$this->generated_paths[ $cache_key ] = $path;

		return $path;
	}

	/**
	 * Protected (non-web-readable) directory for generated attachments.
	 */
	private function get_attachment_dir(): string {
		// Looked up every time, because on multisite the current site can change
		// mid-request. WordPress caches the lookup.
		$uploads = wp_upload_dir( null, false );
		$dir     = trailingslashit( $uploads['basedir'] ) . self::ATTACHMENT_DIR;

		if ( $dir === $this->attachment_dir && is_dir( $dir ) ) {
			return $dir;
		}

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
		self::delete_attachment_files( HOUR_IN_SECONDS );
	}

	/**
	 * @param int $min_age Only delete files at least this many seconds old.
	 */
	private static function delete_attachment_files( int $min_age ): void {
		$uploads = wp_upload_dir( null, false );
		$pattern = trailingslashit( $uploads['basedir'] ) . self::ATTACHMENT_DIR . '/gfxs-*.xml';
		$files   = glob( $pattern );

		if ( ! is_array( $files ) ) {
			return;
		}

		foreach ( $files as $file ) {
			if ( is_string( $file ) && is_file( $file ) && ( time() - (int) filemtime( $file ) ) >= $min_age ) {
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
				$has_value = array_key_exists( $value, $entry );
				if ( $has_value && ! is_serialized( $entry[ $value ] ) ) {
					return $this->normalise_value( $entry[ $value ] );
				}

				// Two cases need the field itself to produce a readable value:
				// list fields are stored as serialised PHP, and multi-input
				// fields (checkboxes, name, address…) store their values under
				// sub-input keys such as "3.1", leaving the parent ID unset.
				$field = ( false === strpos( $value, '.' ) && method_exists( 'GFAPI', 'get_field' ) )
					? GFAPI::get_field( $form, $value )
					: null;
				if ( is_object( $field ) && ( $has_value || is_array( $field->inputs ?? null ) ) && method_exists( $field, 'get_value_export' ) ) {
					$export = $this->normalise_value( $field->get_value_export( $entry, $value ) );

					// Product and Consent fields only export their sub-inputs.
					if ( '' === $export && is_array( $field->inputs ?? null ) ) {
						$parts = array();
						foreach ( $field->inputs as $input ) {
							$parts[] = $this->normalise_value( $field->get_value_export( $entry, (string) ( $input['id'] ?? '' ) ) );
						}
						$export = implode( ', ', array_filter( $parts, 'strlen' ) );
					}

					return $export;
				}
				if ( $has_value ) {
					return $this->normalise_value( $entry[ $value ] );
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

	private function get_xml_name_hint(): string {
		return __( 'Use letters, digits, “_”, “-” and “.”, starting with a letter or underscore.', 'gravity-forms-xml-submissions' );
	}

	/**
	 * Return a valid XML element name, or an empty string.
	 *
	 * @param mixed $name Candidate name.
	 */
	private function sanitise_xml_name( $name ): string {
		$name = is_string( $name ) ? trim( $name ) : '';
		return preg_match( '/^' . self::XML_NAME_PATTERN . '$/D', $name ) ? $name : '';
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
