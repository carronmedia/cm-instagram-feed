<?php
/**
 * Local cache of resized Instagram images.
 *
 * Images are stored in uploads/cm-instagram-feed/ rather than the Media Library,
 * and are kept in step with the feed cache: when the feed is refreshed, a
 * background (WP-Cron) job downloads and resizes images for new posts and
 * deletes the files of posts that are no longer in the feed.
 *
 * Until a post's images have been cached, the remote Instagram URL is used.
 *
 * @package CMInstagramFeed
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Widths (px) generated for each image. Never upscaled beyond the original. */
const CM_INSTAGRAM_FEED_IMAGE_WIDTHS = array( 480, 768, 1080 );

/** Only the newest posts are cached; matches the block's maximum post count. */
const CM_INSTAGRAM_FEED_MAX_CACHED_POSTS = 12;

/** Option holding the manifest: media ID => list of generated sizes (ascending width). */
const CM_INSTAGRAM_FEED_IMAGE_MANIFEST = 'cm_instagram_image_cache';

/** Cron hook for the image sync job. */
const CM_INSTAGRAM_FEED_IMAGE_SYNC_HOOK = 'cm_instagram_feed_sync_images';

/** Value for the img sizes attribute, matching the carousel breakpoints in view.js. */
const CM_INSTAGRAM_FEED_IMAGE_SIZES_ATTR = '(max-width: 767px) 90vw, (max-width: 991px) 50vw, 25vw';

/**
 * Location of the image cache directory.
 *
 * @return array{path: string, url: string}
 */
function cm_instagram_feed_image_dir() {
	$uploads = wp_upload_dir( null, false );

	return array(
		'path' => trailingslashit( $uploads['basedir'] ) . 'cm-instagram-feed',
		'url'  => trailingslashit( $uploads['baseurl'] ) . 'cm-instagram-feed',
	);
}

/**
 * Reduce an Instagram media ID to characters that are safe in a filename.
 *
 * @param mixed $id Media ID.
 * @return string
 */
function cm_instagram_feed_sanitize_media_id( $id ) {
	return preg_replace( '/[^0-9A-Za-z_]/', '', (string) $id );
}

/**
 * The remote image URL for a post: the cover frame for videos, otherwise the image.
 *
 * @param array $post Instagram post.
 * @return string
 */
function cm_instagram_feed_remote_image_url( $post ) {
	if ( 'VIDEO' === ( $post['media_type'] ?? '' ) && ! empty( $post['thumbnail_url'] ) ) {
		return $post['thumbnail_url'];
	}

	return $post['media_url'] ?? '';
}

/**
 * Image attributes for a post, using the local cache when it is available.
 *
 * @param array $post Instagram post.
 * @return array{src: string, srcset: string, sizes: string, width: int, height: int}
 */
function cm_instagram_feed_get_image( $post ) {
	static $manifest = null;

	if ( null === $manifest ) {
		$manifest = get_option( CM_INSTAGRAM_FEED_IMAGE_MANIFEST, array() );
	}

	$id    = cm_instagram_feed_sanitize_media_id( $post['id'] ?? '' );
	$sizes = $manifest[ $id ] ?? array();
	$dir   = cm_instagram_feed_image_dir();

	if ( ! empty( $sizes ) && file_exists( $dir['path'] . '/' . $sizes[0]['file'] ) ) {
		$srcset  = array();
		$default = end( $sizes );

		foreach ( $sizes as $size ) {
			$srcset[] = $dir['url'] . '/' . $size['file'] . ' ' . $size['width'] . 'w';

			// Default src: the smallest size at least 768px wide.
			if ( $size['width'] >= 768 && $default['width'] > $size['width'] ) {
				$default = $size;
			}
		}

		$largest = end( $sizes );

		return array(
			'src'    => $dir['url'] . '/' . $default['file'],
			'srcset' => implode( ', ', $srcset ),
			'sizes'  => CM_INSTAGRAM_FEED_IMAGE_SIZES_ATTR,
			'width'  => (int) $largest['width'],
			'height' => (int) $largest['height'],
		);
	}

	// Not cached (yet): fall back to Instagram's URL. The real dimensions are
	// unknown, so use the rendered box size from style.scss.
	return array(
		'src'    => cm_instagram_feed_remote_image_url( $post ),
		'srcset' => '',
		'sizes'  => '',
		'width'  => 375,
		'height' => 375,
	);
}

/**
 * Queue a background sync of the image cache.
 */
function cm_instagram_feed_schedule_image_sync() {
	if ( ! wp_next_scheduled( CM_INSTAGRAM_FEED_IMAGE_SYNC_HOOK ) ) {
		wp_schedule_single_event( time(), CM_INSTAGRAM_FEED_IMAGE_SYNC_HOOK );
	}
}

/**
 * Bring the image cache in line with the cached feed: download and resize
 * images for new posts, delete images for posts no longer in the feed.
 */
function cm_instagram_feed_sync_images() {
	$cache_key = cm_instagram_feed_cache_key();
	$posts     = $cache_key ? get_transient( $cache_key ) : false;

	if ( ! is_array( $posts ) ) {
		return;
	}

	$lock = 'cm_instagram_image_sync_lock';
	if ( get_transient( $lock ) ) {
		return;
	}
	set_transient( $lock, 1, 5 * MINUTE_IN_SECONDS );

	$dir = cm_instagram_feed_image_dir();

	if ( ! wp_mkdir_p( $dir['path'] ) ) {
		delete_transient( $lock );
		return;
	}

	// Prevent directory listing on servers that allow it.
	if ( ! file_exists( $dir['path'] . '/index.php' ) ) {
		file_put_contents( $dir['path'] . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';

	$manifest   = get_option( CM_INSTAGRAM_FEED_IMAGE_MANIFEST, array() );
	$keep       = array();
	$started    = time();
	$incomplete = false;

	foreach ( array_slice( $posts, 0, CM_INSTAGRAM_FEED_MAX_CACHED_POSTS ) as $post ) {
		$id = cm_instagram_feed_sanitize_media_id( $post['id'] ?? '' );

		if ( '' === $id ) {
			continue;
		}

		$keep[ $id ] = true;

		if ( isset( $manifest[ $id ] ) ) {
			continue;
		}

		// Leave the rest for a follow-up run rather than risk a PHP timeout.
		if ( time() - $started > 20 ) {
			$incomplete = true;
			continue;
		}

		$sizes = cm_instagram_feed_cache_image( $id, cm_instagram_feed_remote_image_url( $post ), $dir['path'] );

		if ( $sizes ) {
			$manifest[ $id ] = $sizes;
		}
	}

	$manifest = array_intersect_key( $manifest, $keep );
	update_option( CM_INSTAGRAM_FEED_IMAGE_MANIFEST, $manifest, false );

	cm_instagram_feed_delete_unlisted_images( $dir['path'], $manifest );

	delete_transient( $lock );

	if ( $incomplete ) {
		wp_schedule_single_event( time() + 10, CM_INSTAGRAM_FEED_IMAGE_SYNC_HOOK );
	}
}
add_action( CM_INSTAGRAM_FEED_IMAGE_SYNC_HOOK, 'cm_instagram_feed_sync_images' );

/**
 * Download one image and save it at each configured width.
 *
 * @param string $id   Sanitized media ID, used in the filenames.
 * @param string $url  Remote image URL.
 * @param string $path Cache directory.
 * @return array|null Sizes saved (ascending width), or null on failure.
 */
function cm_instagram_feed_cache_image( $id, $url, $path ) {
	if ( empty( $url ) ) {
		return null;
	}

	$tmp = download_url( $url, 30 );

	if ( is_wp_error( $tmp ) ) {
		return null;
	}

	// The temp file has no image extension, so detect the type from its contents.
	$mime = wp_get_image_mime( $tmp );

	if ( ! $mime ) {
		wp_delete_file( $tmp );
		return null;
	}

	$editor = wp_get_image_editor( $tmp, array( 'mime_type' => $mime ) );

	if ( is_wp_error( $editor ) ) {
		wp_delete_file( $tmp );
		return null;
	}

	$editor->set_quality( 82 );

	$original_width = $editor->get_size()['width'];
	$widths         = array_unique(
		array_map(
			function ( $width ) use ( $original_width ) {
				return min( $width, $original_width );
			},
			CM_INSTAGRAM_FEED_IMAGE_WIDTHS
		)
	);
	rsort( $widths );

	// Resize largest to smallest, reusing the same editor.
	$sizes = array();

	foreach ( $widths as $width ) {
		if ( $editor->get_size()['width'] > $width && is_wp_error( $editor->resize( $width, null, false ) ) ) {
			break;
		}

		$saved = $editor->save( "{$path}/{$id}-{$width}.jpg", 'image/jpeg' );

		if ( is_wp_error( $saved ) ) {
			break;
		}

		$sizes[] = array(
			'file'   => $saved['file'],
			'width'  => (int) $saved['width'],
			'height' => (int) $saved['height'],
		);
	}

	wp_delete_file( $tmp );

	return $sizes ? array_reverse( $sizes ) : null;
}

/**
 * Delete files in the cache directory that the manifest does not list.
 *
 * @param string $path     Cache directory.
 * @param array  $manifest Image manifest.
 */
function cm_instagram_feed_delete_unlisted_images( $path, $manifest ) {
	$wanted = array( 'index.php' => true );

	foreach ( $manifest as $sizes ) {
		foreach ( $sizes as $size ) {
			$wanted[ $size['file'] ] = true;
		}
	}

	foreach ( glob( $path . '/*' ) ?: array() as $file ) {
		if ( is_file( $file ) && ! isset( $wanted[ basename( $file ) ] ) ) {
			wp_delete_file( $file );
		}
	}
}

/**
 * Remove every cached image.
 */
function cm_instagram_feed_clear_image_cache() {
	delete_option( CM_INSTAGRAM_FEED_IMAGE_MANIFEST );
	cm_instagram_feed_delete_unlisted_images( cm_instagram_feed_image_dir()['path'], array() );
}
