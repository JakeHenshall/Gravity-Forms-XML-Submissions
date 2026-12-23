<?php
/**
 * Standalone functional harness for GFXS_Plugin (no WordPress, no Gravity Forms).
 *
 * Stubs the WP/GF API surface, loads the plugin, and asserts the behaviours
 * fixed in 1.1.0. Run: php tests/run-tests.php
 */

// The folder may be deployed with the plugin: never run over HTTP.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}

error_reporting( E_ALL );

// --- WordPress stubs -------------------------------------------------------

define( 'GFXS_TEST_DIR', sys_get_temp_dir() . '/gfxs-test-' . bin2hex( random_bytes( 6 ) ) );
register_shutdown_function(
	static function () {
		foreach ( array( GFXS_TEST_DIR . '/uploads/sites/2/gfxs-attachments', GFXS_TEST_DIR . '/uploads/sites/2', GFXS_TEST_DIR . '/uploads/sites', GFXS_TEST_DIR . '/uploads/gfxs-attachments', GFXS_TEST_DIR . '/uploads', GFXS_TEST_DIR ) as $dir ) {
			foreach ( is_dir( $dir ) ? array_diff( scandir( $dir ), array( '.', '..' ) ) : array() as $file ) {
				@unlink( $dir . '/' . $file );
			}
			@rmdir( $dir );
		}
	}
);

define( 'ABSPATH', GFXS_TEST_DIR . '/' );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['wp_hooks']         = array();
$GLOBALS['gfxs_logs']        = array();
$GLOBALS['gfxs_forms']       = array();
$GLOBALS['gfxs_option']      = array( 'forms' => array() );
$GLOBALS['gfxs_capabilities'] = array( 'manage_options' => true, 'activate_plugins' => true );

function gfxs_hook_key( $cb ) {
	return md5( serialize( $cb ) );
}
function add_action( $hook, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['wp_hooks'][ $hook ][ gfxs_hook_key( $cb ) ] = $cb;
}
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['wp_hooks'][ $hook ][ gfxs_hook_key( $cb ) ] = $cb;
}
function do_hook( $hook, ...$args ) {
	$value = $args[0] ?? null;
	foreach ( $GLOBALS['wp_hooks'][ $hook ] ?? array() as $cb ) {
		$value = call_user_func( $cb, $value, ...array_slice( $args, 1 ) );
	}
	return $value;
}
function register_activation_hook( $file, $cb ) {
	$GLOBALS['wp_hooks']['__activation'] = $cb;
}
function register_deactivation_hook( $file, $cb ) {
	$GLOBALS['wp_hooks']['__deactivation'] = $cb;
}
function load_plugin_textdomain( $domain, $deprecated = false, $path = false ) {
}
function plugin_basename( $file ) {
	return basename( $file );
}
function current_user_can( $cap ) {
	return $GLOBALS['gfxs_capabilities'][ $cap ] ?? false;
}
function add_option( $name, $value, $deprecated = null, $autoload = null ) {
	$GLOBALS['gfxs_option'] = $value;
}
function get_option( $name, $default = false ) {
	$GLOBALS['gfxs_option_reads'] = ( $GLOBALS['gfxs_option_reads'] ?? 0 ) + 1;
	return $GLOBALS['gfxs_option'];
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['gfxs_option'] = $value;
	return true;
}
function wp_next_scheduled( $hook ) {
	return false;
}
function wp_schedule_event( $ts, $recurrence, $hook ) {
	return true;
}
function wp_clear_scheduled_hook( $hook ) {
}
function wp_upload_dir() {
	return array( 'basedir' => GFXS_TEST_DIR . '/uploads' . ( $GLOBALS['gfxs_upload_subdir'] ?? '' ) );
}
function wp_mkdir_p( $dir ) {
	return is_dir( $dir ) || mkdir( $dir, 0777, true );
}
function trailingslashit( $s ) {
	return rtrim( $s, '/\\' ) . '/';
}
function absint( $v ) {
	return abs( (int) $v );
}
function sanitize_key( $s ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) );
}
function sanitize_text_field( $s ) {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) );
}
function sanitize_file_name( $s ) {
	return preg_replace( '/[^A-Za-z0-9.\-_]/', '', (string) $s );
}
function wp_generate_password( $len, $special = false, $extra = false ) {
	$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
	$out   = '';
	for ( $i = 0; $i < $len; $i++ ) {
		$out .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
	}
	return $out;
}
function wp_unique_filename( $dir, $name ) {
	return $name;
}
function wp_delete_file( $f ) {
	@unlink( $f );
}
function wp_set_option_autoload( $option, $autoload ) {
	$GLOBALS['gfxs_autoload'] = array( $option, $autoload );
	return true;
}
function get_sites( $args = array() ) {
	return array( 1, 2 );
}
function switch_to_blog( $id ) {
	$GLOBALS['gfxs_blogs'][] = $id;
}
function restore_current_blog() {
	$GLOBALS['gfxs_blogs'][] = 'restored';
}
function is_serialized( $v ) {
	return is_string( $v ) && 1 === preg_match( '/^[aOsibdC]:\d+[:;].*[;}]$/s', $v );
}
function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . $path;
}
function plugins_url( $path, $file ) {
	return 'https://example.test/wp-content/plugins/gfxs/' . $path;
}
function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES );
}
function wp_enqueue_style( $handle, $src, $deps = array(), $version = false ) {
	$GLOBALS['gfxs_enqueued'][] = $src;
}
function wp_enqueue_script( $handle, $src, $deps = array(), $version = false, $args = array() ) {
	$GLOBALS['gfxs_enqueued'][] = $src;
}
function add_submenu_page( ...$args ) {
	return 'forms_page_gfxs-settings';
}
function wp_json_encode( $v, $flags = 0 ) {
	return json_encode( $v, $flags );
}
function wp_die( $msg = '' ) {
	throw new Exception( 'wp_die: ' . $msg );
}
function esc_html__( $s, $d = null ) {
	return htmlspecialchars( $s, ENT_QUOTES );
}
function esc_attr__( $s, $d = null ) {
	return htmlspecialchars( $s, ENT_QUOTES );
}
function esc_js( $s ) {
	return addslashes( (string) $s );
}
function esc_html( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES );
}
function esc_attr( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES );
}
function __( $s, $d = null ) {
	return $s;
}
function add_settings_error( $setting, $code, $message, $type = 'error' ) {
	$GLOBALS['gfxs_settings_errors'][] = array( $code, $message );
}
function settings_errors( $setting = '' ) {
}
function settings_fields( $g ) {
}
function submit_button( $text = '', $type = 'primary', $name = 'submit', $wrap = true, $attributes = array() ) {
	echo '<input type="submit" name="' . $name . '"' . ( isset( $attributes['disabled'] ) ? ' disabled="disabled"' : '' ) . '>';
}
function checked( $a, $b = true, $echo = true ) {
}
function selected( $a, $b = true, $echo = true ) {
	$result = (string) $a === (string) $b ? " selected='selected'" : '';
	if ( $echo ) {
		echo $result;
	}
	return $result;
}
function register_setting( $group, $name, $args = array() ) {
}
function wp_date( $fmt, $ts ) {
	return gmdate( $fmt, $ts );
}
function _n( $single, $plural, $n, $d = null ) {
	return 1 === (int) $n ? $single : $plural;
}
function number_format_i18n( $num ) {
	return number_format( (float) $num );
}

// Gravity Forms stubs. GFXS_TEST_NO_GF simulates Gravity Forms being inactive.
if ( ! getenv( 'GFXS_TEST_NO_GF' ) ) {
	class GFFormsModel {
		// Equality filters, as in Gravity Forms: is_active = %d AND is_trash = %d.
		public static function get_form_ids( $active = true, $trash = false ) {
			$ids = array();
			foreach ( $GLOBALS['gfxs_forms'] as $form ) {
				if ( (bool) $active === ! empty( $form['is_active'] ) && (bool) $trash === ! empty( $form['is_trash'] ) ) {
					$ids[] = (string) $form['id'];
				}
			}
			return $ids;
		}
	}

	class GFAPI {
		public static function get_field( $form, $id ) {
			foreach ( $form['fields'] as $field ) {
				if ( (string) $field->id === (string) $id ) {
					return $field;
				}
			}
			return false;
		}

		public static function get_form( $id ) {
			$GLOBALS['gfxs_forms_loaded'][] = (int) $id;
			foreach ( $GLOBALS['gfxs_forms'] as $form ) {
				if ( (int) $form['id'] === (int) $id ) {
					return $form;
				}
			}
			return false;
		}

		public static function get_forms( $active = true, $trash = false ) {
			return array_map( array( __CLASS__, 'get_form' ), GFFormsModel::get_form_ids( $active, $trash ) );
		}
	}
}
class GF_Field_Stub {
	public $id;
	public $label;
	public $inputs;
	public function __construct( $id, $label, $inputs ) {
		$this->id     = $id;
		$this->label  = $label;
		$this->inputs = $inputs;
	}
	public function get_value_export( $entry, $input_id = '' ) {
		$values = array();
		foreach ( $this->inputs as $input ) {
			if ( '' !== ( $entry[ $input['id'] ] ?? '' ) ) {
				$values[] = $entry[ $input['id'] ];
			}
		}
		return implode( ', ', $values );
	}
}
class GFCommon {
	public static function log_error( $m ) {
		$GLOBALS['gfxs_logs'][] = $m;
	}
}
// rgar() is defined by Gravity Forms; provide it here.
if ( ! function_exists( 'rgar' ) ) {
	function rgar( $array, $key ) {
		if ( is_object( $array ) ) {
			return $array->{$key} ?? '';
		}
		return $array[ $key ] ?? '';
	}
}

// --- Load plugin -----------------------------------------------------------

require __DIR__ . '/../gravity-forms-xml-submissions.php';

// --- Helpers ---------------------------------------------------------------

$failures = array();
$checks   = 0;

function expect( $cond, $label ) {
	global $failures, $checks;
	++$checks;
	if ( $cond ) {
		echo "  ok  {$label}\n";
	} else {
		$failures[] = $label;
		echo "FAIL  {$label}\n";
	}
}

function reset_state() {
	$GLOBALS['gfxs_option']         = array( 'forms' => array() );
	$GLOBALS['gfxs_forms']          = array();
	$GLOBALS['gfxs_logs']           = array();
	$GLOBALS['gfxs_settings_errors'] = array();
	$GLOBALS['gfxs_forms_loaded']   = array();
	$GLOBALS['gfxs_enqueued']       = array();
}

/** One enabled form config with the given mappings. */
function enabled_config( $mappings, $notifications = array( 'abc123' ) ) {
	return array( 'enabled' => true, 'root' => 'submission', 'notifications' => $notifications, 'mappings' => $mappings );
}

/** Contents of the first attachment on a filtered notification. */
function attached_xml( $notification ) {
	$path = $notification['attachments'][0] ?? '';
	return is_file( $path ) ? (string) file_get_contents( $path ) : '';
}

function error_codes() {
	return array_column( $GLOBALS['gfxs_settings_errors'], 0 );
}

/** Render the settings screen for the current state. */
function settings_page( $plugin ) {
	ob_start();
	$plugin->render_settings_page();
	$page = new DOMDocument();
	@$page->loadHTML( '<?xml encoding="UTF-8">' . ob_get_clean() );
	return new DOMXPath( $page );
}

function make_form( $id, $fields = array() ) {
	$f = array(
		'id'            => $id,
		'title'         => "Form {$id}",
		'is_active'     => true,
		'is_trash'      => false,
		'notifications' => array(
			'abc123' => array( 'name' => 'Admin', 'to' => 'admin@example.com' ),
			'def456' => array( 'name' => 'User', 'to' => '{Field:1}' ),
		),
		'fields'        => array(),
	);
	foreach ( $fields as $fid => $label ) {
		$f['fields'][] = (object) array( 'id' => $fid, 'label' => $label, 'inputs' => array() );
	}
	return $f;
}

// Instantiate plugin (constructor only registers hooks).
$plugin = new GFXS_Plugin();

// Child process started by the "Gravity Forms inactive" check below.
if ( getenv( 'GFXS_TEST_NO_GF' ) ) {
	$plugin->initialise();
	exit( isset( $GLOBALS['wp_hooks']['gfxs_cleanup_temp_attachments'] ) ? 0 : 1 );
}

// --- 1. Config preservation on save (was: silent wipe) ---------------------

reset_state();
$GLOBALS['gfxs_forms'] = array( make_form( 1 ) );
$plugin->initialise();

// Stored config exists for form 1 AND form 9 (form 9 is trashed, so get_forms(false, true) returns it too —
// but let's test the real scenario: POST only contains form 1; form 9's config must survive).
$GLOBALS['gfxs_option'] = array(
	'forms' => array(
		1 => array(
			'enabled'       => true,
			'root'          => 'submission',
			'notifications' => array( 'abc123' ),
			'mappings'      => array(
				array( 'element' => 'name', 'source' => 'field', 'value' => '1' ),
			),
		),
		9 => array(
			'enabled'       => true,
			'root'          => 'trashed_form_root',
			'notifications' => array( 'abc123' ),
			'mappings'      => array(
				array( 'element' => 'x', 'source' => 'entry_id', 'value' => '' ),
			),
		),
	),
);
// Form 9 is trashed: present in get_forms(false, true) but with no POST data.
$GLOBALS['gfxs_forms'][] = array_merge( make_form( 9 ), array( 'is_trash' => true ) );

$input = array(
	'forms' => array(
		1 => array(
			'enabled'       => '1',
			'root'          => 'order',
			'notifications' => array( 'abc123', 'def456' ),
			'mappings'      => array(
				array( 'element' => 'email', 'source' => 'field', 'value' => '2' ),
			),
		),
		// form 9 deliberately absent from POST (truncated payload / not rendered).
	),
);

$result = $plugin->sanitise_settings( $input );
expect(
	isset( $result['forms'][9] ) && 'trashed_form_root' === $result['forms'][9]['root'],
	'config for a form absent from the POST is preserved (no silent wipe)'
);
expect(
	isset( $result['forms'][1] ) && 'order' === $result['forms'][1]['root'] && 2 === count( $result['forms'][1]['notifications'] ),
	'submitted form config is updated normally'
);

// --- 1b. Partially truncated POST preserves the affected config --------------

reset_state();
$GLOBALS['gfxs_forms'] = array( make_form( 1 ) );
$GLOBALS['gfxs_option'] = array(
	'forms' => array(
		1 => array(
			'enabled'       => true,
			'root'          => 'submission',
			'notifications' => array( 'abc123' ),
			'mappings'      => array(
				array( 'element' => 'kept_a', 'source' => 'entry_id', 'value' => '' ),
				array( 'element' => 'kept_b', 'source' => 'entry_id', 'value' => '' ),
			),
		),
	),
);
$plugin->initialise();

// max_input_vars cut-off: rendered=2 rows but only 1 arrived; enabled/root survived.
$input_truncated = array(
	'forms' => array(
		1 => array(
			'enabled'            => '1',
			'root'               => 'submission',
			'expected_mappings'  => '2',
			'mappings'           => array(
				array( 'element' => 'email', 'source' => 'field', 'value' => '2' ),
			),
		),
	),
);
$result = $plugin->sanitise_settings( $input_truncated );
expect(
	isset( $result['forms'][1]['mappings'][0]['element'] ) && 'kept_a' === $result['forms'][1]['mappings'][0]['element'],
	'partially truncated POST preserves stored mappings (integrity counter)'
);
expect(
	! empty( $GLOBALS['gfxs_settings_errors'] ),
	'truncation raises an admin warning'
);

// Legitimate emptying: user removed all rows (expected_mappings reflects it).
reset_state();
$GLOBALS['gfxs_forms'] = array( make_form( 1 ) );
$GLOBALS['gfxs_option'] = array(
	'forms' => array(
		1 => array(
			'enabled'       => false,
			'root'          => 'submission',
			'notifications' => array(),
			'mappings'      => array(
				array( 'element' => 'old', 'source' => 'entry_id', 'value' => '' ),
			),
		),
	),
);
$plugin->initialise();
$input_emptied = array(
	'forms' => array(
		1 => array(
			'enabled'            => '1',
			'root'               => 'submission',
			'notifications'      => array( 'abc123' ),
			'expected_mappings'  => '0',
			'mappings'           => array(),
			'complete'           => '1',
		),
	),
);
$result = $plugin->sanitise_settings( $input_emptied );
expect(
	array() === $result['forms'][1]['mappings'] && empty( $result['forms'][1]['enabled'] ),
	'emptied mappings saved as empty; form auto-disabled (incomplete-config rule)'
);
expect(
	! empty( $GLOBALS['gfxs_settings_errors'] ),
	'emptied-enabled save raises the needs-a-mapping warning'
);

// --- 1b. Truncated POST: partial form data must not wipe stored config ------

reset_state();
$GLOBALS['gfxs_forms'] = array( make_form( 1, array( 1 => 'Message' ) ) );
$GLOBALS['gfxs_option'] = array(
	'forms' => array(
		1 => array(
			'enabled'       => true,
			'root'          => 'submission',
			'notifications' => array( 'abc123' ),
			'mappings'      => array(
				array( 'element' => 'kept_one', 'source' => 'field', 'value' => '1' ),
				array( 'element' => 'kept_two', 'source' => 'entry_id', 'value' => '' ),
			),
		),
	),
);
$plugin->initialise();

// Simulate max_input_vars truncation: 2 rows were rendered (counter says 2)
// but only the first row's data survived the cut.
$input = array(
	'forms' => array(
		1 => array(
			'enabled'           => '1',
			'root'              => 'submission',
			'expected_mappings' => '2',
			'notifications'     => array( 'abc123' ),
			'mappings'          => array(
				array( 'element' => 'kept_one', 'source' => 'field', 'field_value' => '1' ),
				// second row dropped by PHP before it reached $_POST
			),
		),
	),
);
$result = $plugin->sanitise_settings( $input );
expect(
	isset( $result['forms'][1]['mappings'] ) && 2 === count( $result['forms'][1]['mappings'] ),
	'truncated POST preserves the stored mappings (integrity counter)'
);
expect(
	true === $result['forms'][1]['enabled'],
	'truncated POST does not disable the stored config'
);

// A legitimate save with fewer rows than rendered would be impossible via the
// UI because JS keeps the counter in sync — but verify a matching count passes:
$input_ok = array(
	'forms' => array(
		1 => array(
			'enabled'           => '1',
			'root'              => 'submission',
			'expected_mappings' => '1',
			'notifications'     => array( 'abc123' ),
			'mappings'          => array(
				array( 'element' => 'only_row', 'source' => 'entry_id', 'value' => '' ),
			),
			'complete'          => '1',
		),
	),
);
$result = $plugin->sanitise_settings( $input_ok );
expect(
	isset( $result['forms'][1]['mappings'] ) && 1 === count( $result['forms'][1]['mappings'] )
	&& 'only_row' === $result['forms'][1]['mappings'][0]['element'],
	'legitimate edit with synced counter saves normally'
);

// --- 2. Enabled-but-incomplete config is refused ----------------------------

reset_state();
$GLOBALS['gfxs_forms'] = array( make_form( 1 ) );
$plugin->initialise();
$input = array(
	'forms' => array(
		1 => array(
			'enabled'       => '1',
			'root'          => 'submission',
			'notifications' => array(), // no notifications selected.
			'mappings'      => array(
				array( 'element' => 'email', 'source' => 'field', 'value' => '2' ),
			),
		),
	),
);
$result = $plugin->sanitise_settings( $input );
expect(
	false === $result['forms'][1]['enabled'],
	'enabled-but-incomplete config is stored as disabled'
);
expect(
	! empty( $GLOBALS['gfxs_settings_errors'] ),
	'admin warning raised for incomplete config'
);

// --- 3. XML control characters stripped --------------------------------------

reset_state();
$GLOBALS['gfxs_forms'] = array( make_form( 1, array( 1 => 'Message' ) ) );
$GLOBALS['gfxs_option'] = array(
	'forms' => array(
		1 => array(
			'enabled'       => true,
			'root'          => 'submission',
			'notifications' => array( 'abc123', 'def456' ),
			'mappings'      => array(
				array( 'element' => 'message', 'source' => 'field', 'value' => '1' ),
			),
		),
	),
);
$plugin->initialise();

$entry   = array( 'id' => 77, '1' => "line1\x08\x0B\x1Fline2", 'date_created' => '2026-08-22 10:00:00' );
$notifs  = $GLOBALS['wp_hooks'];
$path    = null;

// Invoke the gform_notification filter chain.
$value = do_hook( 'gform_notification', array( 'id' => 'abc123', 'name' => 'Admin' ), $GLOBALS['gfxs_forms'][0], $entry );
$attachments = $value['attachments'] ?? array();
expect( 1 === count( $attachments ), 'XML attached to configured notification' );

$path = $attachments[0];
expect( is_file( $path ), 'attachment file exists' );
expect( 1 === preg_match( '/gfxs-77-[a-zA-Z0-9]{16}\.xml$/', basename( $path ) ), 'filename is unpredictable (gfxs-{entry}-{random}.xml)' );

$perms = fileperms( $path ) & 0777;
expect( 0600 === $perms, 'attachment file mode is 0600 (owner-only)' );

$expected_dir = GFXS_TEST_DIR . '/uploads/gfxs-attachments';
expect( 0 === strpos( $path, $expected_dir ), 'attachment written to protected uploads sub-directory' );
expect( is_file( $expected_dir . '/.htaccess' ), '.htaccess deny file created' );
expect( is_file( $expected_dir . '/index.html' ), 'index.html created' );

$xml = file_get_contents( $path );
expect( false === strpos( $xml, "\x08" ) && false === strpos( $xml, "\x0B" ) && false === strpos( $xml, "\x1F" ), 'illegal XML control characters stripped from output' );
expect( false !== strpos( $xml, '<message>line1line2</message>' ), 'legitimate content preserved in XML' );

$doc = new DOMDocument();
expect( @$doc->loadXML( $xml ) === true, 'output parses as well-formed XML' );

// --- 4. Per-request cache: one file across two notifications -----------------

$value2 = do_hook( 'gform_notification', array( 'id' => 'def456', 'name' => 'User' ), $GLOBALS['gfxs_forms'][0], $entry );
$attachments2 = $value2['attachments'] ?? array();
expect( 1 === count( $attachments2 ), 'XML attached to second configured notification' );
expect( $attachments2[0] === $path, 'second notification reuses the same file (no duplicate generation)' );

// --- 5. Non-configured notification untouched --------------------------------

reset_state();
$GLOBALS['gfxs_forms'] = array( make_form( 1, array( 1 => 'Message' ) ) );
$GLOBALS['gfxs_option'] = array(
	'forms' => array(
		1 => array(
			'enabled'       => true,
			'root'          => 'submission',
			'notifications' => array( 'abc123' ),
			'mappings'      => array( array( 'element' => 'message', 'source' => 'field', 'value' => '1' ) ),
		),
	),
);
$plugin->initialise();
$before = do_hook( 'gform_notification', array( 'id' => 'def456', 'name' => 'User' ), $GLOBALS['gfxs_forms'][0], $entry );
expect( empty( $before['attachments'] ), 'non-configured notification receives no attachment' );

// --- 6. Size guard -------------------------------------------------------------

reset_state();
$GLOBALS['gfxs_forms'] = array( make_form( 1, array( 1 => 'Message' ) ) );
$GLOBALS['gfxs_option'] = array(
	'forms' => array(
		1 => array(
			'enabled'       => true,
			'root'          => 'submission',
			'notifications' => array( 'abc123' ),
			'mappings'      => array( array( 'element' => 'message', 'source' => 'field', 'value' => '1' ) ),
		),
	),
);
$plugin->initialise();
$huge_entry = array( 'id' => 88, '1' => str_repeat( 'A', 9 * 1024 * 1024 ), 'date_created' => '2026-08-22 10:00:00' );
$value      = do_hook( 'gform_notification', array( 'id' => 'abc123', 'name' => 'Admin' ), $GLOBALS['gfxs_forms'][0], $huge_entry );
expect( empty( $value['attachments'] ), 'oversized XML (9 MB > 8 MB cap) not attached' );
expect( ! empty( $GLOBALS['gfxs_logs'] ), 'oversized XML failure logged' );

// --- 7. Missing mapped field logs a warning -----------------------------------

reset_state();
$GLOBALS['gfxs_forms'] = array( make_form( 1, array( 1 => 'Message' ) ) );
$GLOBALS['gfxs_option'] = array(
	'forms' => array(
		1 => array(
			'enabled'       => true,
			'root'          => 'submission',
			'notifications' => array( 'abc123' ),
			'mappings'      => array( array( 'element' => 'gone', 'source' => 'field', 'value' => '99' ) ),
		),
	),
);
$plugin->initialise();
$entry_missing = array( 'id' => 99, 'date_created' => '2026-08-22 10:00:00' );
do_hook( 'gform_notification', array( 'id' => 'abc123', 'name' => 'Admin' ), $GLOBALS['gfxs_forms'][0], $entry_missing );
expect( ! empty( $GLOBALS['gfxs_logs'] ), 'missing mapped field produces a log entry' );

// --- 8. Cleanup of stale files -------------------------------------------------

reset_state();
$old_file = GFXS_TEST_DIR . '/uploads/gfxs-attachments/gfxs-1-stale000000000000.xml';
file_put_contents( $old_file, '<x/>' );
touch( $old_file, time() - 2 * HOUR_IN_SECONDS );
$plugin->cleanup_stale_files();
expect( ! is_file( $old_file ), 'hourly cleanup removes files older than 1 hour' );
// Recreate a fresh file to verify it survives cleanup.
$fresh = GFXS_TEST_DIR . '/uploads/gfxs-attachments/gfxs-1-fresh00000000000.xml';
file_put_contents( $fresh, '<x/>' );
$plugin->cleanup_stale_files();
expect( is_file( $fresh ), 'fresh files survive cleanup' );

// --- 9. Shutdown cleanup ---------------------------------------------------------

expect( is_file( $path ), 'request attachment still present before shutdown' );
$plugin->remove_temporary_files();
expect( ! is_file( $path ), 'shutdown removes tracked files' );

// --- 10. Settings-error messages escape form titles (raw HTML output) ----------

reset_state();
$xss_form          = make_form( 1 );
$xss_form['title'] = '<img src=x onerror=alert(1)>';
$GLOBALS['gfxs_forms'] = array( $xss_form );
$plugin->sanitise_settings(
	array(
		'forms' => array(
			1 => array( 'enabled' => '1', 'root' => 'bad name', 'expected_mappings' => '0', 'complete' => '1' ),
		),
	)
);
$messages = implode( ' ', array_column( $GLOBALS['gfxs_settings_errors'], 1 ) );
expect( '' !== $messages && false === strpos( $messages, '<img' ), 'form titles are escaped in settings-error messages' );

// --- 11. Missing end-of-section sentinel is treated as truncation -------------

reset_state();
$GLOBALS['gfxs_forms']  = array( make_form( 1 ) );
$GLOBALS['gfxs_option'] = array(
	'forms' => array(
		1 => array(
			'enabled'       => true,
			'root'          => 'submission',
			'notifications' => array( 'abc123' ),
			'mappings'      => array( array( 'element' => 'kept', 'source' => 'entry_id', 'value' => '' ) ),
		),
	),
);
$result = $plugin->sanitise_settings(
	array(
		'forms' => array(
			// Counter and the single row arrived, but the cut came before
			// the row's remaining inputs and the sentinel.
			1 => array(
				'expected_mappings' => '1',
				'mappings'          => array( array( 'element' => 'kept' ) ),
			),
		),
	)
);
expect( 'kept' === ( $result['forms'][1]['mappings'][0]['element'] ?? '' ) && true === $result['forms'][1]['enabled'], 'missing sentinel preserves stored config' );

// --- 12. Invalid mapping rows produce a warning instead of vanishing ----------

reset_state();
$GLOBALS['gfxs_forms'] = array( make_form( 1 ) );
$result                = $plugin->sanitise_settings(
	array(
		'forms' => array(
			1 => array(
				'root'              => 'submission',
				'expected_mappings' => '2',
				'complete'          => '1',
				'mappings'          => array(
					array( 'element' => 'first name', 'source' => 'entry_id' ),
					array( 'element' => 'ok', 'source' => 'field', 'field_value' => '' ),
				),
			),
		),
	)
);
$codes = array_column( $GLOBALS['gfxs_settings_errors'], 0 );
expect( array() === $result['forms'][1]['mappings'] && in_array( 'gfxs_invalid_mappings_1', $codes, true ), 'dropped invalid mapping rows raise a warning' );

// --- 13. Numeric-looking notification IDs are accepted ------------------------

reset_state();
$numeric_form                  = make_form( 1 );
$numeric_form['notifications'] = array( 1234567890123 => array( 'name' => 'Numeric' ) );
$GLOBALS['gfxs_forms']         = array( $numeric_form );
$result                        = $plugin->sanitise_settings(
	array( 'forms' => array( 1 => array( 'notifications' => array( '1234567890123' ), 'expected_mappings' => '0', 'complete' => '1' ) ) )
);
expect( array( '1234567890123' ) === $result['forms'][1]['notifications'], 'numeric-looking notification IDs are saved' );

// --- 14. Invalid UTF-8 and U+FFFE produce well-formed XML ---------------------

reset_state();
$GLOBALS['gfxs_forms']  = array( make_form( 1, array( 1 => 'Message' ) ) );
$GLOBALS['gfxs_option'] = array(
	'forms' => array(
		1 => array(
			'enabled'       => true,
			'root'          => 'submission',
			'notifications' => array( 'abc123' ),
			'mappings'      => array( array( 'element' => 'message', 'source' => 'field', 'value' => '1' ) ),
		),
	),
);
$bad_entry = array( 'id' => 101, '1' => "ok\xC3\x28bad\xEF\xBF\xBEend", 'date_created' => '2026-08-22 10:00:00' );
$value     = do_hook( 'gform_notification', array( 'id' => 'abc123' ), $GLOBALS['gfxs_forms'][0], $bad_entry );
$doc       = new DOMDocument();
expect( ! empty( $value['attachments'][0] ) && true === @$doc->loadXML( file_get_contents( $value['attachments'][0] ) ), 'invalid UTF-8 / U+FFFE input still yields well-formed XML' );

// --- 15. Parent ID of a multi-input field combines its sub-inputs -------------

reset_state();
$multi_form             = make_form( 1 );
$multi_form['fields'][] = new GF_Field_Stub( 3, 'Interests', array( array( 'id' => '3.1', 'label' => 'A' ), array( 'id' => '3.2', 'label' => 'B' ) ) );
$GLOBALS['gfxs_forms']  = array( $multi_form );
$GLOBALS['gfxs_option'] = array(
	'forms' => array(
		1 => array(
			'enabled'       => true,
			'root'          => 'submission',
			'notifications' => array( 'abc123' ),
			'mappings'      => array( array( 'element' => 'interests', 'source' => 'field', 'value' => '3' ) ),
		),
	),
);
$value = do_hook( 'gform_notification', array( 'id' => 'abc123' ), $multi_form, array( 'id' => 102, '3.1' => 'Cats', '3.2' => 'Dogs' ) );
$xml   = file_get_contents( $value['attachments'][0] ?? '' );
expect( false !== strpos( (string) $xml, '<interests>Cats, Dogs</interests>' ) && empty( $GLOBALS['gfxs_logs'] ), 'multi-input parent field resolves to combined value' );

// --- 16. Same entry ID on two forms does not share a cached file -------------

$GLOBALS['gfxs_option']['forms'][2] = $GLOBALS['gfxs_option']['forms'][1];
$GLOBALS['gfxs_option']['forms'][2]['mappings'] = array( array( 'element' => 'title', 'source' => 'form_title', 'value' => '' ) );
$form_two = make_form( 2 );
$value_a  = do_hook( 'gform_notification', array( 'id' => 'abc123' ), $multi_form, array( 'id' => 0 ) );
$value_b  = do_hook( 'gform_notification', array( 'id' => 'abc123' ), $form_two, array( 'id' => 0 ) );
expect( ( $value_a['attachments'][0] ?? 'a' ) !== ( $value_b['attachments'][0] ?? 'a' ), 'cache is keyed per form, not just entry ID' );

// --- 17. Saved mappings and field lists are sent once per form ------------------

reset_state();
$select_form             = make_form( 1, array( 1 => 'First & <b>last</b>', 2 => 'Email', 12 => 'Phone' ) );
$select_form['fields'][] = new GF_Field_Stub( 3, 'Interests', array( array( 'id' => '3.1', 'label' => 'A' ), array( 'id' => '3.2', 'label' => 'B' ) ) );
$select_maps             = array();
foreach ( array( '1', '2', '12', '3', '3.2', '99' ) as $index => $field_id ) {
	$select_maps[] = array( 'element' => "el_{$index}", 'source' => 'field', 'value' => $field_id );
}
$select_maps[]          = array( 'element' => 'ref', 'source' => 'reference', 'value' => 'APP-</script><b>&' );
$GLOBALS['gfxs_forms']  = array( $select_form );
$GLOBALS['gfxs_option'] = array(
	'forms' => array(
		1 => array( 'enabled' => true, 'root' => 'submission', 'notifications' => array( 'abc123' ), 'mappings' => $select_maps ),
	),
);

$page = settings_page( $plugin );

expect( $select_maps === json_decode( $page->evaluate( 'string(//script[@class="gfxs-saved-mappings"])' ), true ), 'saved mappings are passed to the screen as data, unaltered' );
expect( 0 === $page->query( '//tbody/tr' )->length && 1 === $page->query( '//template//tr' )->length, 'row markup is rendered once per form, not once per mapping' );
$template_options = array();
foreach ( $page->query( '//template//select[@class="gfxs-field-value"]/option' ) as $option ) {
	$template_options[ $option->getAttribute( 'value' ) ] = $option->textContent;
}
expect(
	array(
		''    => 'Select a field',
		'1'   => '1 — First & <b>last</b>',
		'2'   => '2 — Email',
		'12'  => '12 — Phone',
		'3'   => '3 — Interests',
		'3.1' => '3.1 — Interests — A',
		'3.2' => '3.2 — Interests — B',
	) === $template_options,
	'the full field list is rendered once per form, in order, with labels escaped'
);
// --- 18. Settings screen markup: accessible names, client-side validation -----

$unnamed = array();
foreach ( $page->query( '//details//*[self::input[not(@type="hidden")] or self::select or self::button]' ) as $control ) {
	$names = array();
	foreach ( array_filter( explode( ' ', $control->getAttribute( 'aria-labelledby' ) ) ) as $id ) {
		$names[] = trim( (string) $page->evaluate( "string(//*[@id='{$id}'])" ) );
	}
	$name = $names ? ( in_array( '', $names, true ) ? '' : implode( ' ', $names ) ) : trim( $page->evaluate( 'string(ancestor::label)', $control ) . $page->evaluate( 'string(//label[@for="' . $control->getAttribute( 'id' ) . '"])' ) . ( 'button' === $control->nodeName ? $control->textContent : '' ) );
	if ( '' === $name ) {
		$unnamed[] = $control->getAttribute( 'name' );
	}
}
expect( array() === $unnamed, 'every control has an accessible name whose references exist' );
expect(
	'gfxs-1-col-element gfxs-1-row-__INDEX__' === $page->evaluate( 'string(//template//input[contains(@name,"[element]")]/@aria-labelledby)' ),
	'row controls are named by column and row number'
);
foreach ( array( 'element', 'source', 'value' ) as $column ) {
	expect(
		$page->evaluate( "string(//th[@id='gfxs-1-col-{$column}'])" ) === $page->evaluate( "string(//template//*[contains(@aria-labelledby,'-col-{$column} ')]/parent::td/@data-label)" ),
		"the {$column} label shown on small screens matches its accessible name"
	);
}
expect( 0 === $page->query( '//thead//th[not(@scope="col")]' )->length, 'column headers declare their scope' );

$pattern = $page->evaluate( 'string(//template//input[contains(@name,"[element]")]/@pattern)' );
expect(
	'' !== $pattern && $pattern === $page->evaluate( 'string(//input[contains(@name,"[root]")]/@pattern)' )
	&& 1 === preg_match( "/^(?:{$pattern})$/", 'a_b-c.1' ) && 0 === preg_match( "/^(?:{$pattern})$/", 'first name' ) && 0 === preg_match( "/^(?:{$pattern})$/", '1st' ),
	'element names are validated in the browser with the rule the server applies'
);
expect(
	'gfxs_settings[complete]' === $page->evaluate( 'string((//form//input[@type="hidden"])[last()]/@name)' ),
	'a sentinel closes the whole form so any truncation is detectable'
);

expect( 1 === $page->query( '//input[@type="submit"][@disabled]' )->length, 'saving is unavailable until the script that builds the rows has run' );

// --- 19. Settings screen: order, state and empty-state links -------------------

reset_state();
$live                  = make_form( 5, array( 1 => 'A' ) );
$live['notifications'] = array();
$GLOBALS['gfxs_forms'] = array(
	array_merge( make_form( 1 ), array( 'is_trash' => true ) ),
	array_merge( make_form( 2 ), array( 'is_trash' => true ) ),
	array_merge( make_form( 3 ), array( 'is_active' => false ) ),
	$live,
);
$GLOBALS['gfxs_option'] = array( 'forms' => array( 1 => enabled_config( array( array( 'element' => 'x', 'source' => 'entry_id', 'value' => '' ) ) ) ) );
$page                   = settings_page( $plugin );
$titles                 = array();
foreach ( $page->query( '//details//h2' ) as $heading ) {
	$titles[] = $heading->textContent;
}
expect( array( 'Form 5', 'Form 3', 'Form 1' ) === $titles, 'live forms come first, trashed last; trashed forms without a configuration are hidden' );
expect(
	false !== strpos( $page->evaluate( 'string(//details[3]/summary)' ), 'In trash' )
	&& false !== strpos( $page->evaluate( 'string(//details[3]/summary)' ), 'On, 1 mapping' )
	&& false !== strpos( $page->evaluate( 'string(//details[2]/summary)' ), 'Inactive form' )
	&& false !== strpos( $page->evaluate( 'string(//details[1]/summary)' ), 'Off' ),
	'each form summary shows its state'
);
expect(
	1 === $page->query( '//details[1]//a[contains(@href,"subview=notification&id=5")]' )->length,
	'a form without notifications links to where they are created'
);
$GLOBALS['gfxs_forms'] = array();
expect( 1 === settings_page( $plugin )->query( '//a[contains(@href,"page=gf_new_form")]' )->length, 'with no forms, the screen links to form creation' );

$GLOBALS['gfxs_forms']  = array( make_form( 1 ) );
$GLOBALS['gfxs_option'] = array( 'forms' => array( 1 => enabled_config( array( 4 => array( 'element' => 'x', 'source' => 'field', 'value' => 7 ), 9 => array( 'element' => 'y', 'source' => 'entry_id' ) ) ) ) );
expect(
	'[{"element":"x","source":"field","value":"7"},{"element":"y","source":"entry_id","value":""}]' === settings_page( $plugin )->evaluate( 'string(//script[@class="gfxs-saved-mappings"])' ),
	'incomplete or loosely typed stored mappings are normalised for the script'
);

// --- 20. Saves load only the submitted forms, and prune deleted ones -----------

reset_state();
$GLOBALS['gfxs_forms'] = array( make_form( 1 ), make_form( 2 ), make_form( 3 ) );
$stored                = enabled_config( array( array( 'element' => 'kept', 'source' => 'entry_id', 'value' => '' ) ) );
$GLOBALS['gfxs_option'] = array( 'forms' => array( 1 => $stored, 2 => $stored, 3 => $stored, 44 => $stored ) );
$result = $plugin->sanitise_settings(
	array(
		'complete' => '1',
		'forms'    => array( 2 => array( 'root' => 'changed', 'expected_mappings' => '0', 'complete' => '1' ) ),
	)
);
expect( array( 2 ) === $GLOBALS['gfxs_forms_loaded'], 'only the submitted form is loaded when saving' );
expect(
	$stored === $result['forms'][1] && $stored === $result['forms'][3] && 'changed' === $result['forms'][2]['root'] && ! isset( $result['forms'][44] ),
	'unsubmitted forms keep their configuration; permanently deleted forms are pruned'
);
expect( array() === error_codes(), 'a complete partial save raises no warning' );

// --- 21. Truncation that falls between two forms is still reported -------------

$plugin->sanitise_settings( array( 'forms' => array( 2 => array( 'root' => 'changed', 'expected_mappings' => '0', 'complete' => '1' ) ) ) );
expect( in_array( 'gfxs_truncated', error_codes(), true ), 'a save cut off between forms raises a warning' );

// --- 22. Settings are not read on unrelated admin and AJAX requests ------------

$GLOBALS['gfxs_option_reads'] = 0;
$GLOBALS['pagenow']           = 'admin-ajax.php';
$plugin->register_settings();
expect( 0 === $GLOBALS['gfxs_option_reads'], 'unrelated admin requests do not query the option' );

$GLOBALS['pagenow'] = 'options.php';
$plugin->register_settings();
expect( array( 'gfxs_settings', false ) === ( $GLOBALS['gfxs_autoload'] ?? null ), 'saving turns autoloading off for sites that first saved on 1.0.0' );
unset( $GLOBALS['pagenow'] );

// --- 23. Assets load on this plugin's screen only -------------------------------

$plugin->register_settings_page();
$GLOBALS['gfxs_enqueued'] = array();
$plugin->enqueue_assets( 'index.php' );
expect( array() === $GLOBALS['gfxs_enqueued'], 'no assets are loaded on other admin screens' );
$plugin->enqueue_assets( 'forms_page_gfxs-settings' );
$missing = array_filter(
	$GLOBALS['gfxs_enqueued'],
	static function ( $src ) {
		return ! is_file( dirname( __DIR__ ) . '/assets/' . basename( $src ) );
	}
);
expect( 2 === count( $GLOBALS['gfxs_enqueued'] ) && array() === $missing, 'the settings screen loads its stylesheet and script' );
expect( false !== strpos( $plugin->add_settings_link( array( 'x' ) )[0], 'admin.php?page=gfxs-settings' ), 'the plugins list links to the settings screen' );

// --- 24. An entry changed mid-request produces fresh XML ------------------------
// Gravity Forms' background worker sends many notifications in one request.

reset_state();
$GLOBALS['gfxs_forms']  = array( make_form( 1, array( 1 => 'Email' ) ) );
$GLOBALS['gfxs_option'] = array( 'forms' => array( 1 => enabled_config( array( array( 'element' => 'email', 'source' => 'field', 'value' => '1' ) ) ) ) );
$form                   = $GLOBALS['gfxs_forms'][0];
$plugin->attach_xml( array( 'id' => 'abc123' ), $form, array( 'id' => 500, '1' => 'old@example.test' ) );
$value = $plugin->attach_xml( array( 'id' => 'abc123' ), $form, array( 'id' => 500, '1' => 'new@example.test' ) );
expect( false !== strpos( attached_xml( $value ), 'new@example.test' ), 'an entry updated between notifications is not served stale XML' );

// --- 25. A cached file that has vanished is rebuilt for the same notification ---

unlink( $value['attachments'][0] );
$value = $plugin->attach_xml( array( 'id' => 'abc123' ), $form, array( 'id' => 500, '1' => 'new@example.test' ) );
expect( false !== strpos( attached_xml( $value ), 'new@example.test' ), 'a vanished temporary file is regenerated rather than skipped' );

// On multisite one request can send mail for several sites, whose form and entry
// IDs can match. Neither the submission nor its file may cross between them.
$site_one                      = $plugin->attach_xml( array( 'id' => 'abc123' ), $form, array( 'id' => 500, '1' => 'site-one@example.test' ) );
$GLOBALS['gfxs_upload_subdir'] = '/sites/2';
$site_two                      = $plugin->attach_xml( array( 'id' => 'abc123' ), $form, array( 'id' => 500, '1' => 'site-two@example.test' ) );
$site_two_xml                  = attached_xml( $site_two );
expect(
	false !== strpos( $site_two_xml, 'site-two@example.test' ) && false === strpos( $site_two_xml, 'site-one@example.test' ) && $site_one['attachments'] !== $site_two['attachments'],
	'matching form and entry IDs on two sites do not share a submission'
);
expect( 0 === strpos( $site_two['attachments'][0] ?? '', GFXS_TEST_DIR . '/uploads/sites/2/' ), 'each site writes to its own attachment folder' );
unset( $GLOBALS['gfxs_upload_subdir'] );

// --- 26. Attachments added by other plugins as a single path survive ------------

$value = $plugin->attach_xml( array( 'id' => 'abc123', 'attachments' => '/srv/terms.pdf' ), $form, array( 'id' => 500, '1' => 'x' ) );
expect( '/srv/terms.pdf' === ( $value['attachments'][0] ?? '' ) && 2 === count( $value['attachments'] ), 'a string attachment from another plugin is kept' );

// --- 27. List fields are exported as text, not serialised PHP -------------------

$list_form             = make_form( 1 );
$list_form['fields'][] = new class( 4, 'Attendees', null ) extends GF_Field_Stub {
	public function get_value_export( $entry, $input_id = '' ) {
		return implode( ', ', unserialize( $entry[ $input_id ], array( 'allowed_classes' => false ) ) );
	}
};
$GLOBALS['gfxs_option'] = array( 'forms' => array( 1 => enabled_config( array( array( 'element' => 'attendees', 'source' => 'field', 'value' => '4' ) ) ) ) );
$value                  = $plugin->attach_xml( array( 'id' => 'abc123' ), $list_form, array( 'id' => 501, '4' => serialize( array( 'One', 'Two' ) ) ) );
expect( false !== strpos( attached_xml( $value ), '<attendees>One, Two</attendees>' ), 'list fields are exported as readable text' );

// Product and Consent fields have no combined value of their own.
$product_form             = make_form( 1 );
$product_form['fields'][] = new class( 5, 'Widget', array( array( 'id' => '5.1' ), array( 'id' => '5.2' ), array( 'id' => '5.3' ) ) ) extends GF_Field_Stub {
	public function get_value_export( $entry, $input_id = '' ) {
		return $entry[ $input_id ] ?? '';
	}
};
$GLOBALS['gfxs_option'] = array( 'forms' => array( 1 => enabled_config( array( array( 'element' => 'product', 'source' => 'field', 'value' => '5' ) ) ) ) );
$value                  = $plugin->attach_xml( array( 'id' => 'abc123' ), $product_form, array( 'id' => 502, '5.1' => 'Widget', '5.2' => '', '5.3' => '2' ) );
expect( false !== strpos( attached_xml( $value ), '<product>Widget, 2</product>' ), 'a parent field without a combined value lists its sub-values' );

// --- 28. Deactivation leaves no submission data behind --------------------------

file_put_contents( GFXS_TEST_DIR . '/uploads/gfxs-attachments/gfxs-1-crashed000000000.xml', '<x/>' );
GFXS_Plugin::deactivate();
expect( array() === glob( GFXS_TEST_DIR . '/uploads/gfxs-attachments/gfxs-*.xml' ), 'deactivation removes every generated file, however recent' );

$GLOBALS['gfxs_blogs'] = array();
GFXS_Plugin::deactivate( true );
expect( array( 1, 'restored', 2, 'restored' ) === $GLOBALS['gfxs_blogs'], 'network deactivation cleans every site' );

// --- 29. Leftover files are still swept while Gravity Forms is inactive ---------

exec( 'GFXS_TEST_NO_GF=1 ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ), $output, $status );
expect( 0 === $status, 'the cleanup task stays registered while Gravity Forms is inactive' );

$plugin->remove_temporary_files();

echo "\n{$checks} checks, " . count( $failures ) . " failures\n";
exit( $failures ? 1 : 0 );
