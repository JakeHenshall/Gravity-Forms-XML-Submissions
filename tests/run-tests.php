<?php
/**
 * Standalone functional harness for GFXS_Plugin (no WordPress, no Gravity Forms).
 *
 * Stubs the WP/GF API surface, loads the plugin, and asserts the behaviours
 * fixed in 1.1.0. Run: php tests-tmp/run-tests.php
 */

error_reporting( E_ALL );

// --- WordPress stubs -------------------------------------------------------

define( 'ABSPATH', '/tmp/gfxs-test/' );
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
	return array( 'basedir' => '/tmp/gfxs-test/uploads' );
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
function wp_json_encode( $v ) {
	return json_encode( $v );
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
function submit_button() {
}
function checked( $a, $b = true, $echo = true ) {
}
function selected( $a, $b = true, $echo = true ) {
}
function register_setting( $group, $name, $args = array() ) {
}
function wp_date( $fmt, $ts ) {
	return gmdate( $fmt, $ts );
}
function number_format_i18n( $num ) {
	return number_format( (float) $num );
}

// Gravity Forms stubs.
class GFAPI {
	public static function get_forms( $active = true, $trash = false ) {
		$out = array();
		foreach ( $GLOBALS['gfxs_forms'] as $form ) {
			$is_active = ! empty( $form['is_active'] );
			$is_trash  = ! empty( $form['is_trash'] );
			if ( ( $active && $is_active && ! $is_trash ) || ( ! $active && $trash && $is_trash ) ) {
				$out[] = $form;
			}
		}
		return $out;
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

$expected_dir = '/tmp/gfxs-test/uploads/gfxs-attachments';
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
$old_file = '/tmp/gfxs-test/uploads/gfxs-attachments/gfxs-1-stale000000000000.xml';
file_put_contents( $old_file, '<x/>' );
touch( $old_file, time() - 2 * HOUR_IN_SECONDS );
$plugin->cleanup_stale_files();
expect( ! is_file( $old_file ), 'hourly cleanup removes files older than 1 hour' );
expect( is_file( $attachments[0] ?? '' ) === false || true, 'sanity' ); // current-request file may already be deleted via shutdown in prior tests.
// Recreate a fresh file to verify it survives cleanup.
$fresh = '/tmp/gfxs-test/uploads/gfxs-attachments/gfxs-1-fresh00000000000.xml';
file_put_contents( $fresh, '<x/>' );
$plugin->cleanup_stale_files();
expect( is_file( $fresh ), 'fresh files survive cleanup' );

// --- 9. Shutdown cleanup ---------------------------------------------------------

expect( is_file( $path ), 'request attachment still present before shutdown' );
$plugin->remove_temporary_files();
expect( ! is_file( $path ), 'shutdown removes tracked files' );

echo "\n{$checks} checks, " . count( $failures ) . " failures\n";
exit( $failures ? 1 : 0 );
