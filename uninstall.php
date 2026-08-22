<?php
/**
 * Removes all plugin data when uninstalled via WordPress' uninstall routine.
 *
 * @package gravity-forms-xml-submissions
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Remove any leftover generated XML attachments.
$uploads = wp_upload_dir();
$pattern = trailingslashit( $uploads['basedir'] ) . 'gfxs-attachments';
$files   = glob( trailingslashit( $pattern ) . 'gfxs-*.xml' );

if ( is_array( $files ) ) {
	foreach ( $files as $file ) {
		if ( is_string( $file ) && is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}
}

// Remove protection stubs, then the directory itself if now empty.
foreach ( array( '.htaccess', 'index.html' ) as $stub ) {
	$stub_path = trailingslashit( $pattern ) . $stub;
	if ( is_file( $stub_path ) ) {
		wp_delete_file( $stub_path );
	}
}

if ( is_dir( $pattern ) ) {
	@rmdir( $pattern );
}

// Clear scheduled cleanup events.
wp_clear_scheduled_hook( 'gfxs_cleanup_temp_attachments' );

// Remove stored settings.
delete_option( 'gfxs_settings' );
