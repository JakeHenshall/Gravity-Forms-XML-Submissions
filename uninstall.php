<?php
/**
 * Removes all plugin data when uninstalled via WordPress' uninstall routine.
 *
 * On multisite every site has its own option, cron event and uploads
 * directory, so each site is cleaned in turn.
 *
 * @package gravity-forms-xml-submissions
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove this plugin's data from the current site.
 */
function gfxs_uninstall_site(): void {
	$uploads = wp_upload_dir( null, false );
	$dir     = trailingslashit( $uploads['basedir'] ) . 'gfxs-attachments';
	$files   = glob( trailingslashit( $dir ) . 'gfxs-*.xml' );

	if ( is_array( $files ) ) {
		foreach ( $files as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	// Remove protection stubs, then the directory itself if now empty.
	foreach ( array( '.htaccess', 'index.html' ) as $stub ) {
		$stub_path = trailingslashit( $dir ) . $stub;
		if ( is_file( $stub_path ) ) {
			wp_delete_file( $stub_path );
		}
	}

	if ( is_dir( $dir ) ) {
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Non-empty directories are intentionally left.
	}

	wp_clear_scheduled_hook( 'gfxs_cleanup_temp_attachments' );
	delete_option( 'gfxs_settings' );
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
		switch_to_blog( (int) $site_id );
		gfxs_uninstall_site();
		restore_current_blog();
	}
} else {
	gfxs_uninstall_site();
}
