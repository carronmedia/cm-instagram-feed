<?php
/**
 * Uninstall CM Instagram Feed.
 *
 * Removes the plugin's settings, caches, scheduled events and the
 * uploads/cm-instagram-feed/ image cache. WordPress runs this file on its
 * own, without loading the plugin, so nothing here may depend on it.
 *
 * @package CMInstagramFeed
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove the plugin's data from the current site.
 */
function cm_instagram_feed_uninstall_site() {
	$access_token = get_option( 'cm_instagram_access_token' );

	if ( $access_token ) {
		delete_transient( 'cm_instagram_posts_' . md5( $access_token ) );
	}

	delete_option( 'cm_instagram_access_token' );
	delete_option( 'cm_instagram_username' );
	delete_option( 'cm_instagram_user_id' );
	delete_option( 'cm_instagram_image_cache' );
	delete_option( 'cm_instagram_image_sync_status' );

	delete_transient( 'cm_instagram_message' );
	delete_transient( 'cm_instagram_image_sync_lock' );
	delete_transient( 'cm_instagram_image_sync_throttle' );

	wp_clear_scheduled_hook( 'cm_instagram_refresh_token' );
	wp_clear_scheduled_hook( 'cm_instagram_feed_sync_images' );

	// Image cache directory. It only ever holds flat files.
	$uploads = wp_upload_dir( null, false );
	$dir     = trailingslashit( $uploads['basedir'] ) . 'cm-instagram-feed';

	if ( is_dir( $dir ) ) {
		foreach ( glob( $dir . '/*' ) ?: array() as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
		switch_to_blog( $site_id );
		cm_instagram_feed_uninstall_site();
		restore_current_blog();
	}
} else {
	cm_instagram_feed_uninstall_site();
}
