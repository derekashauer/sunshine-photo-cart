<?php
/**
 * Image-regeneration tool.
 *
 * Heavy per-image work: read original (often 10+ MB), build resized
 * variants, apply watermarks, write back. Stays one-image-per-batch via
 * `$batch_size = 1` to avoid blowing PHP memory on shared hosts.
 *
 * Both the admin UI's per-image AJAX handler and the API's
 * `process_batch()` route their work through the same shared worker
 * (`regenerate_one()`).
 */
class SPC_Tool_Regenerate extends SPC_Tool {

	protected $category = 'images';

	private $remove_image_sizes = false;

	protected $is_chunked = true;
	protected $batch_size = 1;

	function __construct() {
		parent::__construct(
			__( 'Regenerate Images', 'sunshine-photo-cart' ),
			'regenerate-images',
			__( 'If you have changed thumbnail size, digital download size or watermark settings, you need to regenerate images.', 'sunshine-photo-cart' ),
			__( 'Regenerate Images', 'sunshine-photo-cart' )
		);

		add_action( 'wp_ajax_sunshine_regenerate_image', array( $this, 'regenerate_image' ) );

		add_filter( 'post_row_actions', array( $this, 'regenerate_gallery_images_link_row' ), 10, 2 );
		add_filter( 'page_row_actions', array( $this, 'regenerate_gallery_images_link_row' ), 10, 2 );

		add_filter( 'bulk_actions-edit-sunshine-gallery', array( $this, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-sunshine-gallery', array( $this, 'handle_bulk_actions' ), 10, 3 );

	}

	function bulk_actions( $actions ) {
		$actions['sunshine_regenerate_images'] = __( 'Regenerate Images', 'sunshine-photo-cart' );
		return $actions;
	}

	/**
	 * Send the picked galleries to the tool screen, which asks about
	 * sub-galleries and watermarks before it starts.
	 */
	function handle_bulk_actions( $redirect_to, $action, $ids ) {
		if ( 'sunshine_regenerate_images' !== $action || empty( $ids ) ) {
			return $redirect_to;
		}
		$url = admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-tools&tool=regenerate-images&sunshine_gallery=' . implode( ',', array_map( 'intval', $ids ) ) );
		// Not wp_nonce_url(): that encodes & as &amp;, which breaks a redirect.
		return add_query_arg( '_wpnonce', wp_create_nonce( 'sunshine_tool_' . $this->get_key() ), $url );
	}

	/**
	 * Turn a gallery ID, a comma list of IDs or an array of IDs into a clean
	 * array of IDs, adding every sub-gallery (all levels) when asked.
	 */
	private function parse_gallery_ids( $galleries, $include_children = false ) {
		if ( ! is_array( $galleries ) ) {
			$galleries = explode( ',', (string) $galleries );
		}
		$gallery_ids = array_values( array_unique( array_filter( array_map( 'intval', $galleries ) ) ) );
		if ( $include_children ) {
			foreach ( $gallery_ids as $gallery_id ) {
				$gallery_ids = array_merge( $gallery_ids, sunshine_get_gallery_descendant_ids( $gallery_id, 'any' ) );
			}
			$gallery_ids = array_values( array_unique( array_map( 'intval', $gallery_ids ) ) );
		}
		return $gallery_ids;
	}

	/**
	 * How many sub-galleries the picked galleries have that were not picked themselves.
	 */
	private function count_child_galleries( $gallery_ids ) {
		return count( array_diff( $this->parse_gallery_ids( $gallery_ids, true ), $gallery_ids ) );
	}

	function regenerate_gallery_images_link_row( $actions, $post ) {
		if ( $post->post_type == 'sunshine-gallery' ) {
			$actions['regenerate'] = '<a href="' . wp_nonce_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-tools&tool=regenerate-images&sunshine_gallery=' . $post->ID ), 'sunshine_tool_' . $this->get_key() ) . '">' . __( 'Regenerate Images', 'sunshine-photo-cart' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * REST-API path: total images that need regenerating.
	 *
	 * Optional $gallery_id (one ID or a list) narrows to those galleries;
	 * without it, every Sunshine-uploaded attachment is counted.
	 */
	public function count_remaining( $gallery_id = 0 ) {
		if ( ! empty( $gallery_id ) ) {
			return count( $this->get_gallery_image_ids( $this->parse_gallery_ids( $gallery_id ) ) );
		}
		$args  = array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_key'       => 'sunshine_file_name',
			'no_found_rows'  => false,
		);
		$query = new WP_Query( $args );
		return (int) $query->found_posts;
	}

	/**
	 * REST-API path: regenerate one image (or up to $size — capped at
	 * $batch_size). Caller passes an `offset` cursor that points at the
	 * Nth image in the queue. Per-image work is delegated to
	 * `regenerate_one()` so this method and the admin AJAX handler call
	 * the same code.
	 *
	 * Optional $params:
	 *   gallery_id       int    Restrict to a single gallery.
	 *   gallery_ids      array  Restrict to several galleries.
	 *   include_children '0|1'  Also do every sub-gallery of those galleries.
	 *   apply_watermark  '0|1'  Force-on watermark for previously skipped images.
	 *   offset           int    Index into the work queue to start from.
	 */
	public function process_batch( $size = null, $params = array() ) {
		$size            = min( $this->get_batch_size(), max( 1, (int) ( $size ?: $this->get_batch_size() ) ) );
		$offset          = isset( $params['offset'] ) ? max( 0, (int) $params['offset'] ) : 0;
		$gallery_id      = isset( $params['gallery_ids'] ) ? $params['gallery_ids'] : ( isset( $params['gallery_id'] ) ? $params['gallery_id'] : 0 );
		$gallery_id      = $this->parse_gallery_ids( $gallery_id, ! empty( $params['include_children'] ) );
		$apply_watermark = isset( $params['apply_watermark'] ) ? sanitize_text_field( $params['apply_watermark'] ) : '';

		$image_ids = $this->collect_image_ids( $gallery_id, $offset, $size );

		$processed = 0;
		$log       = array();
		$errors    = array();

		foreach ( $image_ids as $image_id ) {
			set_time_limit( 600 );
			$result = $this->regenerate_one( $image_id, $apply_watermark );
			if ( $result['ok'] ) {
				$processed++;
				$log[] = array(
					'image_id' => $image_id,
					'file'     => $result['file'],
				);
			} else {
				$errors[] = array(
					'image_id' => $image_id,
					'file'     => $result['file'],
					'error'    => $result['error'],
				);
			}
		}

		$total = $this->count_remaining( $gallery_id );

		return array(
			'processed'   => $processed,
			'remaining'   => max( 0, $total - ( $offset + count( $image_ids ) ) ),
			'next_offset' => $offset + count( $image_ids ),
			'log'         => $log,
			'errors'      => $errors,
		);
	}

	/**
	 * Every image in the given galleries, in gallery order, each image once.
	 */
	private function get_gallery_image_ids( $gallery_ids ) {
		$all = array();
		foreach ( $gallery_ids as $gallery_id ) {
			$gallery = sunshine_get_gallery( $gallery_id );
			if ( ! $gallery ) {
				continue;
			}
			$image_ids = $gallery->get_image_ids();
			if ( is_array( $image_ids ) ) {
				$all = array_merge( $all, $image_ids );
			}
		}
		return array_values( array_unique( array_map( 'intval', $all ) ) );
	}

	/**
	 * Resolve the slice of image IDs at [offset, offset+size) — either from
	 * the given galleries' image lists or from the global Sunshine attachment
	 * query.
	 */
	private function collect_image_ids( $gallery_ids, $offset, $size ) {
		$gallery_ids = $this->parse_gallery_ids( $gallery_ids );
		if ( ! empty( $gallery_ids ) ) {
			return array_slice( $this->get_gallery_image_ids( $gallery_ids ), $offset, $size );
		}
		// Order explicitly by ID. The queue is walked one offset at a time over
		// what can be hours, and the default ordering (post_date, no tiebreaker)
		// is not stable when a bulk import gives thousands of attachments the
		// same date, so images were being regenerated twice while others were
		// never reached.
		$query = new WP_Query( array(
			'post_type'      => 'attachment',
			'post_status'    => 'any',
			'offset'         => $offset,
			'posts_per_page' => $size,
			'fields'         => 'ids',
			'meta_key'       => 'sunshine_file_name',
			'orderby'        => 'ID',
			'order'          => 'ASC',
		) );
		return (array) $query->posts;
	}

	/**
	 * Per-image worker. Called by both the admin AJAX handler and the API
	 * batch path so behavior stays identical between the two transports.
	 *
	 * Visibility note: this is `protected` so external code can't call it
	 * without going through one of the cap-checked wrappers
	 * (`regenerate_image()` for the admin AJAX path, `process_batch()`
	 * for the REST path). Subclasses can still override.
	 *
	 * Returns ['ok' => bool, 'file' => string, 'image_id' => int, 'error' => string|null].
	 */
	protected function regenerate_one( $image_id, $apply_watermark = '' ) {
		global $intermediate_image_sizes;

		// wp_generate_attachment_metadata, wp_handle_upload, etc. live in
		// wp-admin/includes/ — autoloaded for admin requests but absent when
		// the API or CLI drives this worker. Load them on demand.
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		if ( ! function_exists( 'wp_read_image_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$image = sunshine_get_image( $image_id );
		if ( empty( $image ) ) {
			return array( 'ok' => false, 'image_id' => (int) $image_id, 'file' => '', 'error' => 'image_not_found' );
		}

		if ( function_exists( 'wp_get_original_image_path' ) ) {
			$file_path = wp_get_original_image_path( $image_id );
		} else {
			$file_path = get_attached_file( $image_id );
		}
		if ( is_wp_error( $file_path ) ) {
			SPC()->log( 'Could not find original file to regenerate from, image ID: ' . $image_id );
			return array(
				'ok'       => false,
				'image_id' => (int) $image_id,
				'file'     => $image->get_name( 'filename' ),
				'error'    => __( 'Could not find original file to regenerate from', 'sunshine-photo-cart' ),
			);
		}

		SPC()->log( 'Regenerating image: ' . $image_id );

		$upload_info              = wp_upload_dir();
		$upload_dir               = $upload_info['basedir'];
		$downloaded_from_cloud    = false;
		$sunshine_cloud_offloaded = false;

		// Sunshine Cloud Storage offload: pull the file local for processing.
		$cloud_storage_key = get_post_meta( $image_id, 'sunshine_cloud_storage_key', true );
		if ( ! empty( $cloud_storage_key ) && ( ! file_exists( $file_path ) || substr( $file_path, 0, 2 ) == 's3' ) ) {
			$sunshine_cloud_offloaded = true;

			if ( class_exists( 'Sunshine_Cloud_Storage_Client' ) ) {
				$client = Sunshine_Cloud_Storage_Client::instance();

				$local_path = $upload_dir . '/sunshine/' . $image->get_gallery_id() . '/' . basename( $cloud_storage_key );

				$local_dir = dirname( $local_path );
				if ( ! file_exists( $local_dir ) ) {
					wp_mkdir_p( $local_dir );
				}

				SPC()->log( 'Cloud Storage: Downloading original file for regeneration: ' . $cloud_storage_key );

				if ( $client->download_file( $cloud_storage_key, $local_path ) ) {
					$file_path             = $local_path;
					$downloaded_from_cloud = true;
					SPC()->log( 'Cloud Storage: Successfully downloaded file for regeneration: ' . $local_path );
				} else {
					SPC()->log( 'Cloud Storage: Failed to download file for regeneration: ' . $cloud_storage_key );
					return array(
						'ok'       => false,
						'image_id' => (int) $image_id,
						'file'     => $image->get_name( 'filename' ),
						'error'    => __( 'Could not download file from cloud storage for regeneration', 'sunshine-photo-cart' ),
					);
				}
			} else {
				SPC()->log( 'Cloud Storage: Client class not available for regeneration' );
				return array(
					'ok'       => false,
					'image_id' => (int) $image_id,
					'file'     => $image->get_name( 'filename' ),
					'error'    => __( 'Cloud Storage addon is required to regenerate this offloaded image', 'sunshine-photo-cart' ),
				);
			}
		} elseif ( substr( $file_path, 0, 2 ) == 's3' && function_exists( 'as3cf_get_attachment_url' ) ) {
			// WP Offload Media: fetch the original locally for processing.
			$remote_url = as3cf_get_attachment_url( $image_id );
			$orig_image = file_get_contents( $remote_url );

			$file_path = $upload_dir . '/sunshine/' . $image->get_gallery_id() . '/' . basename( $file_path );

			$local_dir = dirname( $file_path );
			if ( ! file_exists( $local_dir ) ) {
				wp_mkdir_p( $local_dir );
			}

			file_put_contents( $file_path, $orig_image );
			$downloaded_from_cloud = true;
		} elseif ( ! empty( $cloud_storage_key ) && ! $this->restore_changed_original( $image_id, $file_path, $cloud_storage_key ) ) {
			return array(
				'ok'       => false,
				'image_id' => (int) $image_id,
				'file'     => $image->get_name( 'filename' ),
				'error'    => __( 'Could not restore the original file from cloud storage', 'sunshine-photo-cart' ),
			);
		}

		// After the cloud-pull branch above we should have a usable local file.
		// If we still don't, the attachment is in a half-broken state (no cloud
		// key but local file deleted) — report it as an error rather than
		// silently producing bad output further down the pipeline.
		if ( ! file_exists( $file_path ) ) {
			SPC()->log( 'Regenerate: original file missing for image ' . $image_id . ' (' . $file_path . ')' );
			return array(
				'ok'       => false,
				'image_id' => (int) $image_id,
				'file'     => $image->get_name( 'filename' ),
				'error'    => __( 'Original file is missing locally and no cloud-storage key is set.', 'sunshine-photo-cart' ),
			);
		}

		// Another photo can use the same file (a WPML translation). Its details point to the
		// current sizes, so those stay on disk and keep their names.
		$shared = sunshine_file_is_shared( $image_id, get_post_meta( $image_id, '_wp_attached_file', true ) );

		// Wipe existing intermediate sizes so they get rebuilt.
		if ( ! $downloaded_from_cloud && ! $shared && file_exists( $file_path ) ) {
			$directory = dirname( $file_path );
			$file_info = pathinfo( $file_path );
			$filename  = $file_info['filename'];
			$extension = isset( $file_info['extension'] ) ? $file_info['extension'] : '';

			// Remove the sizes this photo's metadata points to. The ones with secure file names
			// have their own random part, so the pattern below misses them.
			$old_metadata = wp_get_attachment_metadata( $image_id );
			if ( ! empty( $old_metadata['sizes'] ) && is_array( $old_metadata['sizes'] ) ) {
				foreach ( $old_metadata['sizes'] as $old_size ) {
					if ( empty( $old_size['file'] ) || wp_basename( $old_size['file'] ) === wp_basename( $file_path ) ) {
						continue;
					}
					$old_size_path = $directory . '/' . wp_basename( $old_size['file'] );
					if ( file_exists( $old_size_path ) ) {
						wp_delete_file( $old_size_path );
					}
				}
			}

			// Then sizes left from older settings. They go second because is_original() is slow on a
			// site with many photos, and most photos have none.
			if ( ! empty( $extension ) ) {
				$pattern      = $directory . '/' . $filename . '-*x*.' . $extension;
				$extra_images = glob( $pattern );
				foreach ( $extra_images as $extra_image ) {
					// The pattern for smith.jpg also finds smith-alex.jpg, another photo. A size of this
					// photo has only its width and height after the name, and is nobody's original.
					if ( preg_match( '/^-\d+x\d+\.[^.]+$/', substr( wp_basename( $extra_image ), strlen( $filename ) ) ) && ! $this->is_original( $extra_image ) ) {
						wp_delete_file( $extra_image );
					}
				}
			}
		}

		if ( $downloaded_from_cloud ) {
			update_attached_file( $image_id, $file_path );
		}

		// Use the Image Quality setting, the same as an upload does. Covers the sizes
		// made here and the watermarked thumbnail saved during the hooks below.
		$image_quality = (int) SPC()->get_option( 'image_quality' );
		$set_quality   = function( $quality ) use ( $image_quality ) {
			return $image_quality;
		};
		if ( $image_quality ) {
			add_filter( 'jpeg_quality', $set_quality, 999 );
		}

		// The admin class sets both of these, but the API and CLI don't load it. Without them
		// large photos get scaled and WordPress's own sizes are made with no watermark.
		add_filter( 'big_image_size_threshold', '__return_false', 999 );
		add_filter( 'intermediate_image_sizes', 'sunshine_upload_image_sizes', 99999 );

		sunshine_offload_media_wait( $image_id );
		$new_metadata = wp_generate_attachment_metadata( $image_id, $file_path );

		remove_filter( 'big_image_size_threshold', '__return_false', 999 );

		$new_metadata = sunshine_ensure_intermediate_sizes( $image_id, $new_metadata, $file_path );

		// New random names, the same as an upload gets. This also gives every rebuilt
		// size a new address, so browsers and caches can't keep showing the old copy.
		$made_by_wordpress = $new_metadata;
		$new_metadata      = sunshine_secure_intermediate_file_names( $new_metadata, $file_path );
		if ( ! $shared ) {
			$new_metadata = $this->rename_unchanged_sizes( $new_metadata, $made_by_wordpress, $file_path );
		}

		$image_meta   = isset( $new_metadata['image_meta'] ) ? $new_metadata['image_meta'] : array();
		if ( ! empty( $image_meta['created_timestamp'] ) ) {
			update_post_meta( $image_id, 'created_timestamp', $image_meta['created_timestamp'] );
		}

		// Apply the watermark policy.
		if ( '1' === $apply_watermark ) {
			$watermark = 1;
			update_post_meta( $image_id, 'sunshine_watermark', 1 );
		} else {
			$watermark = get_post_meta( $image_id, 'sunshine_watermark', true );
			if ( $watermark === '' ) {
				$watermark = 1;
			}
		}

		// Save the new metadata BEFORE the hooks below, not after. Both of them
		// read it back: the watermark reads $metadata['sizes'][ $size ]['file']
		// to find the file to stamp, and Cloud Storage reads the same array to
		// decide which sizes to upload. With the save happening afterwards they
		// both saw the pre-regeneration sizes, so whenever the rebuilt files were
		// named differently the watermark bailed out with "File does not exist
		// during watermarking" and the upload silently skipped every size it
		// could not find on disk.
		wp_update_attachment_metadata( $image_id, $new_metadata );

		$watermark_failed = false;
		$note_failed      = function () use ( &$watermark_failed ) {
			$watermark_failed = true;
		};
		add_action( 'sunshine_watermark_failed', $note_failed );

		do_action( 'sunshine_regenerate_image', $image_id );
		do_action( 'sunshine_after_image_process', $image_id, $file_path, $watermark );

		remove_action( 'sunshine_watermark_failed', $note_failed );
		// Not sooner: WP Offload Media doesn't send a photo while it thinks sizes are missing.
		remove_filter( 'intermediate_image_sizes', 'sunshine_upload_image_sizes', 99999 );
		remove_filter( 'jpeg_quality', $set_quality, 999 );

		if ( $watermark_failed ) {
			return array(
				'ok'       => false,
				'image_id' => (int) $image_id,
				'file'     => $image->get_name( 'filename' ),
				'error'    => __( 'The sizes were remade, but the watermark could not be added', 'sunshine-photo-cart' ),
			);
		}

		return array(
			'ok'       => true,
			'image_id' => (int) $image_id,
			'file'     => $image->get_name( 'filename' ),
			'error'    => null,
		);
	}

	/**
	 * Give a new file name to each size that still has the name WordPress made for it.
	 *
	 * WordPress names sizes after the original plus "-WxH", the same name every time. Secure
	 * file names change that, but not for photos without a random part in their name or with
	 * the setting off. Those sizes get a random ending here, so each Regenerate gives them a
	 * new address too.
	 *
	 * @param array  $metadata          The metadata after secure file names ran.
	 * @param array  $made_by_wordpress The metadata as WordPress made it.
	 * @param string $file_path         The full path to the original.
	 * @return array The metadata with the new file names.
	 */
	protected function rename_unchanged_sizes( $metadata, $made_by_wordpress, $file_path ) {
		if ( empty( $metadata['sizes'] ) ) {
			return $metadata;
		}
		$base_dir = trailingslashit( dirname( $file_path ) );

		// Two sizes can share one file, so a file is only renamed once.
		$renamed = array();
		foreach ( $metadata['sizes'] as $size => &$size_data ) {
			$old_file = empty( $size_data['file'] ) ? '' : $size_data['file'];
			if ( '' === $old_file || wp_basename( $file_path ) === $old_file || empty( $made_by_wordpress['sizes'][ $size ]['file'] ) || $made_by_wordpress['sizes'][ $size ]['file'] !== $old_file ) {
				continue;
			}
			if ( ! isset( $renamed[ $old_file ] ) ) {
				$info     = pathinfo( $old_file );
				$new_file = $info['filename'] . '-' . wp_generate_password( 8, false ) . ( isset( $info['extension'] ) ? '.' . $info['extension'] : '' );
				if ( file_exists( $base_dir . $old_file ) && ! file_exists( $base_dir . $new_file ) && rename( $base_dir . $old_file, $base_dir . $new_file ) ) {
					$renamed[ $old_file ] = $new_file;
				} else {
					SPC()->log( 'Could not give ' . $old_file . ' a new file name, keeping the old one' );
					$renamed[ $old_file ] = $old_file;
				}
			}
			$size_data['file'] = $renamed[ $old_file ];
		}
		unset( $size_data );

		return $metadata;
	}

	/**
	 * Whether a file is the original of some photo, not a size made from one.
	 *
	 * @param string $path File to check.
	 * @return bool
	 */
	private function is_original( $path ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read fresh: the file is about to be deleted.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", _wp_relative_upload_path( $path ) ) );
	}

	/**
	 * Put the true original back when the local file no longer matches the cloud copy.
	 *
	 * An older Regenerate Images could watermark the local original in place. Building
	 * from that file stamps every size twice and hides the problem from Cloud Storage and
	 * Digital Downloads. Running it twice also recorded the changed file's size as the
	 * original's, so the cloud copy is what the local file is compared to.
	 *
	 * @param int    $image_id          Attachment ID.
	 * @param string $file_path         Local original.
	 * @param string $cloud_storage_key Object key of the cloud original.
	 * @return bool False when a known change could not be put right.
	 */
	protected function restore_changed_original( $image_id, $file_path, $cloud_storage_key ) {
		if ( ! class_exists( 'Sunshine_Cloud_Storage_Client' ) ) {
			return true;
		}

		$client     = Sunshine_Cloud_Storage_Client::instance();
		$local_size = (int) filesize( $file_path );

		// Most providers report a size, which saves downloading photos that match.
		$remote_size = $client->get_remote_size( $cloud_storage_key );
		if ( (int) $remote_size === $local_size ) {
			return true;
		}

		// A scaled photo records the scaled file's size, which says nothing about the original.
		$metadata      = wp_get_attachment_metadata( $image_id );
		$recorded_size = ( empty( $metadata['original_image'] ) && ! empty( $metadata['filesize'] ) ) ? (int) $metadata['filesize'] : 0;

		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		// Beside the local file, so a failed download leaves it alone and the swap is one rename.
		$temp_file = wp_tempnam( basename( $cloud_storage_key ), trailingslashit( dirname( $file_path ) ) );

		if ( ! $client->download_file( $cloud_storage_key, $temp_file ) ) {
			wp_delete_file( $temp_file );
			SPC()->log( 'Cloud Storage: Failed to download original to check local file: ' . $cloud_storage_key );

			// With no size from the cloud, nothing shows this photo changed. It can still be
			// put right on a later run.
			return ! is_int( $remote_size ) && $local_size === $recorded_size;
		}

		clearstatcache( true, $temp_file );
		$cloud_size = (int) filesize( $temp_file );

		if ( $cloud_size === $local_size ) {
			wp_delete_file( $temp_file );
			return true;
		}

		// A recorded size that differs from the local file is still the original's. Without
		// one, the cloud copy has to prove it is whole: image tools accept a cut-off JPEG.
		$recorded_size_is_good = $recorded_size && $recorded_size !== $local_size;
		$is_original           = $recorded_size_is_good ? $cloud_size === $recorded_size : $this->is_complete_copy( $temp_file, $file_path );

		if ( ! $is_original ) {
			wp_delete_file( $temp_file );
			SPC()->log( 'Cloud Storage: Cloud copy is not confirmed as the original, keeping the local file: ' . $cloud_storage_key );
			return true;
		}

		if ( ! rename( $temp_file, $file_path ) ) {
			wp_delete_file( $temp_file );
			SPC()->log( 'Cloud Storage: Could not replace changed local file: ' . $file_path );
			return false;
		}

		clearstatcache( true, $file_path );
		SPC()->log( 'Cloud Storage: Restored changed original for regeneration: ' . $cloud_storage_key );

		return true;
	}

	/**
	 * Whether a downloaded file is a whole JPEG with the same dimensions as the local photo.
	 *
	 * @param string $copy_path  Downloaded file.
	 * @param string $local_path Local photo.
	 * @return bool
	 */
	protected function is_complete_copy( $copy_path, $local_path ) {
		$copy  = @getimagesize( $copy_path );
		$local = @getimagesize( $local_path );
		if ( ! $copy || ! $local || 'image/jpeg' !== $copy['mime'] || $copy[0] !== $local[0] || $copy[1] !== $local[1] ) {
			return false;
		}

		// A whole JPEG ends with this marker.
		return "\xFF\xD9" === file_get_contents( $copy_path, false, null, filesize( $copy_path ) - 2 );
	}

	protected function do_process() {
		global $wpdb;

		$picked_gallery_ids       = isset( $_GET['sunshine_gallery'] ) ? $this->parse_gallery_ids( sanitize_text_field( wp_unslash( $_GET['sunshine_gallery'] ) ) ) : array();
		$include_children         = isset( $_GET['include_children'] ) ? sanitize_text_field( wp_unslash( $_GET['include_children'] ) ) : null;
		$watermark_image          = SPC()->get_option( 'watermark_image' );
		$apply_watermark          = isset( $_GET['apply_watermark'] ) ? sanitize_text_field( wp_unslash( $_GET['apply_watermark'] ) ) : null;
		$images_without_watermark = 0;

		// Sub-gallery prompt: ask once when any picked gallery has sub-galleries.
		if ( ! empty( $picked_gallery_ids ) && null === $include_children ) {
			$child_count = $this->count_child_galleries( $picked_gallery_ids );
			if ( $child_count > 0 ) {
				$this->show_children_options( $child_count, $picked_gallery_ids );
				return;
			}
		}

		$gallery_ids = $this->parse_gallery_ids( $picked_gallery_ids, '1' === $include_children );

		// Watermark prompt: count images that have watermark explicitly disabled.
		if ( ! empty( $watermark_image ) && null === $apply_watermark ) {
			if ( ! empty( $gallery_ids ) ) {
				$image_ids = $this->get_gallery_image_ids( $gallery_ids );
				if ( ! empty( $image_ids ) ) {
					foreach ( $image_ids as $image_id ) {
						$watermark_meta = get_post_meta( $image_id, 'sunshine_watermark', true );
						if ( 0 === $watermark_meta || '0' === $watermark_meta || false === $watermark_meta ) {
							$images_without_watermark++;
						}
					}
				}
			} else {
				$args_no_watermark        = array(
					'post_type'   => 'attachment',
					'post_status' => 'any',
					'nopaging'    => true,
					'meta_query'  => array(
						'relation' => 'AND',
						array(
							'key'     => 'sunshine_file_name',
							'compare' => 'EXISTS',
						),
						array(
							'key'     => 'sunshine_watermark',
							'value'   => array( '0', 0 ),
							'compare' => 'IN',
						),
					),
				);
				$query_no_watermark       = new WP_Query( $args_no_watermark );
				$images_without_watermark = $query_no_watermark->found_posts;
			}
		}

		if ( ! empty( $watermark_image ) && null === $apply_watermark && $images_without_watermark > 0 ) {
			$this->show_watermark_options( $images_without_watermark, $picked_gallery_ids, $include_children );
			return;
		}

		$gallery_id = implode( ',', $gallery_ids );

		if ( 1 === count( $gallery_ids ) && sunshine_get_gallery( $gallery_ids[0] ) ) {
			$gallery = sunshine_get_gallery( $gallery_ids[0] );
			/* translators: %s is the gallery title */
			$title = sprintf( __( 'Regenerating images for "%s"', 'sunshine-photo-cart' ), $gallery->get_name() );
			$count = count( $this->get_gallery_image_ids( $gallery_ids ) );
		} elseif ( ! empty( $gallery_ids ) ) {
			/* translators: %d is the number of galleries */
			$title = sprintf( _n( 'Regenerating images for %d gallery', 'Regenerating images for %d galleries', count( $gallery_ids ), 'sunshine-photo-cart' ), count( $gallery_ids ) );
			$count = count( $this->get_gallery_image_ids( $gallery_ids ) );
		} else {
			$title = __( 'Regenerating images', 'sunshine-photo-cart' );
			$count = $this->count_remaining();
		}

		?>
		<h3><?php echo esc_html( $title ); ?>...</h3>
		<div id="sunshine-progress-bar" style="">
			<div id="sunshine-percentage" style=""></div>
			<div id="sunshine-processed" style="">
				<span id="sunshine-processed-count">0</span> / <span id="processed-total"><?php echo esc_html( $count ); ?></span>
			</div>
		</div>
		<p align="center" id="abort"><a href="<?php echo esc_url( admin_url( 'admin.php?page=sunshine-tools' ) ); ?>"><?php esc_html_e( 'Abort', 'sunshine-photo-cart' ); ?></a></p>
		<div id="sunshine-regenerate-failed" style="display: none;">
			<h4 style="color: red;"><?php esc_html_e( 'Photos with a problem', 'sunshine-photo-cart' ); ?></h4>
			<ul></ul>
		</div>
		<ul id="results"></ul>
		<script type="text/javascript">
		jQuery(document).ready(function($) {
			var processed = 0;
			var total = <?php echo esc_js( $count ); ?>;
			var percent = 0;
			var not_done = '<?php echo esc_js( __( 'The server did not finish this photo, so it may still have its old look. Regenerate again to redo it. If it keeps happening, ask your host to raise the memory and time limits.', 'sunshine-photo-cart' ) ); ?>';
			// Failed photos have their own list above the others, so they can't get lost in a long run.
			function sunshine_regenerate_result( image_id, file, error ) {
				var $link = $( '<a>' ).attr( 'href', 'post.php?action=edit&post=' + image_id ).text( file );
				var $li = $( '<li>' ).append( image_id ? $link : '' );
				if ( error ) {
					$li.append( document.createTextNode( ( image_id ? ': ' : '' ) + error ) );
					$( '#sunshine-regenerate-failed' ).show().find( 'ul' ).append( $li );
				} else {
					$( '#results' ).prepend( $li );
				}
			}
			function sunshine_regenerate_image( item_number ) {
				var data = {
					'action': 'sunshine_regenerate_image',
					'gallery': '<?php echo esc_js( $gallery_id ); ?>',
					'item_number': item_number,
					'security': "<?php echo esc_js( wp_create_nonce( 'sunshine_regenerate_image' ) ); ?>",
					'apply_watermark': "<?php echo esc_js( $apply_watermark ); ?>"
				};
				$.postq( 'sunshineimageregenerate', ajaxurl, data, function(response) {
					sunshine_regenerate_result( response.image_id, response.file, response.status === 'success' ? '' : ( response.error || not_done ) );
				}).fail( function() {
					// The server never answered for this photo, so ask which one it was.
					$.post( ajaxurl, $.extend( { 'name_only': 1 }, data ) ).done( function( response ) {
						sunshine_regenerate_result( response.image_id, response.file, not_done );
					}).fail( function() {
						sunshine_regenerate_result( 0, '', '#' + ( item_number + 1 ) + ': ' + not_done );
					});
				}).always(function(){
					processed++;
					if ( processed >= total ) {
						$( '#abort' ).hide();
						$( '#sunshine-progress-bar' ).addClass( 'done' )
						$( '#sunshine-processed' ).html( '<?php echo esc_js( __( 'Done!', 'sunshine-photo-cart' ) ); ?>' );

					}
					$( '#sunshine-processed-count' ).html( processed );
					percent = Math.round( ( processed / total ) * 100 );
					$( '#sunshine-percentage' ).css( 'width', percent + '%' );
				});
			}
			// Nothing to do (a parent gallery holds no photos of its own): finish now.
			if ( total < 1 ) {
				$( '#abort' ).hide();
				$( '#sunshine-progress-bar' ).addClass( 'done' );
				$( '#sunshine-percentage' ).css( 'width', '100%' );
				$( '#sunshine-processed' ).html( '<?php echo esc_js( __( 'Done!', 'sunshine-photo-cart' ) ); ?>' );
			}
			for (i = 0; i < total; i++) {
				sunshine_regenerate_image( i );
			}
		});
		</script>

		<?php

	}

	/**
	 * Tool URL that keeps the picked galleries and the answers given so far.
	 */
	private function get_step_url( $gallery_ids, $args = array() ) {
		$base_url = admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-tools&tool=regenerate-images' );
		$base_url = wp_nonce_url( $base_url, 'sunshine_tool_' . $this->get_key() );
		if ( ! empty( $gallery_ids ) ) {
			$args['sunshine_gallery'] = implode( ',', $gallery_ids );
		}
		return add_query_arg( $args, $base_url );
	}

	/**
	 * Ask whether to also regenerate the sub-galleries of the picked galleries.
	 */
	private function show_children_options( $child_count, $gallery_ids ) {
		?>
		<div class="sunshine-watermark-notice" style="background: #fff; border: 1px solid #c3c4c7; border-left: 4px solid #dba617; padding: 12px; margin: 20px 0;">
			<h3 style="margin-top: 0;"><?php esc_html_e( 'Sub-galleries Found', 'sunshine-photo-cart' ); ?></h3>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d is the number of sub-galleries */
						_n(
							'There is %d sub-gallery inside the galleries you picked. Do you want to regenerate its images too?',
							'There are %d sub-galleries inside the galleries you picked. Do you want to regenerate their images too?',
							$child_count,
							'sunshine-photo-cart'
						),
						$child_count
					)
				);
				?>
			</p>
			<p>
				<a href="<?php echo esc_url( $this->get_step_url( $gallery_ids, array( 'include_children' => '1' ) ) ); ?>" class="button button-primary">
					<?php esc_html_e( 'Yes, include sub-galleries', 'sunshine-photo-cart' ); ?>
				</a>
				<a href="<?php echo esc_url( $this->get_step_url( $gallery_ids, array( 'include_children' => '0' ) ) ); ?>" class="button">
					<?php esc_html_e( 'No, only the galleries I picked', 'sunshine-photo-cart' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Show watermark options before regeneration.
	 */
	private function show_watermark_options( $images_without_watermark, $gallery_ids = array(), $include_children = null ) {
		$args = array();
		if ( null !== $include_children ) {
			$args['include_children'] = $include_children;
		}
		$base_url = $this->get_step_url( $gallery_ids, $args );

		$apply_watermark_url = add_query_arg( 'apply_watermark', '1', $base_url );
		$keep_settings_url   = add_query_arg( 'apply_watermark', '0', $base_url );

		?>
		<div class="sunshine-watermark-notice" style="background: #fff; border: 1px solid #c3c4c7; border-left: 4px solid #dba617; padding: 12px; margin: 20px 0;">
			<h3 style="margin-top: 0;"><?php esc_html_e( 'Watermark Settings Detected', 'sunshine-photo-cart' ); ?></h3>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d is the number of images without watermark */
						_n(
							'You have %d image that does not have watermark enabled, but you have a watermark set in your general settings.',
							'You have %d images that do not have watermark enabled, but you have a watermark set in your general settings.',
							$images_without_watermark,
							'sunshine-photo-cart'
						),
						$images_without_watermark
					)
				);
				?>
			</p>
			<p><?php esc_html_e( 'How would you like to proceed?', 'sunshine-photo-cart' ); ?></p>
			<p>
				<a href="<?php echo esc_url( $apply_watermark_url ); ?>" class="button button-primary">
					<?php esc_html_e( 'Apply watermark to all images', 'sunshine-photo-cart' ); ?>
				</a>
				<a href="<?php echo esc_url( $keep_settings_url ); ?>" class="button">
					<?php esc_html_e( 'Keep current image watermark settings', 'sunshine-photo-cart' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Admin AJAX endpoint — preserved 1:1 with the existing JS contract.
	 * Routes per-image work through `regenerate_one()` (shared with the
	 * REST batch path).
	 */
	function regenerate_image() {
		if ( ! wp_verify_nonce( $_REQUEST['security'], 'sunshine_regenerate_image' ) || ! current_user_can( 'sunshine_manage_options' ) ) {
			wp_send_json_error();
		}

		set_time_limit( 600 );

		$item_number     = intval( $_POST['item_number'] );
		$apply_watermark = isset( $_POST['apply_watermark'] ) ? sanitize_text_field( wp_unslash( $_POST['apply_watermark'] ) ) : '';

		// One gallery ID or a comma list. Sub-galleries were already added on the tool screen.
		$gallery_id = ( ! empty( $_POST['gallery'] ) ) ? $this->parse_gallery_ids( sanitize_text_field( wp_unslash( $_POST['gallery'] ) ) ) : 0;

		// Resolve through the shared collector rather than a second query of its
		// own. This path used to ask for post_status 'inherit' while the total
		// shown on screen counted 'any', so the two could disagree and the tail
		// of the run read ->ID off an empty result and fataled.
		$image_ids = $this->collect_image_ids( $gallery_id, $item_number, 1 );

		if ( empty( $image_ids ) ) {
			SPC()->log( 'Regenerate: no image found at position ' . $item_number );
			wp_send_json(
				array(
					'status'   => 'error',
					'file'     => '',
					'image_id' => 0,
					'error'    => __( 'No image found at this position. It may have been deleted since this run started.', 'sunshine-photo-cart' ),
				)
			);
			return;
		}

		$image_id = (int) reset( $image_ids );

		// The screen asks for this when a photo's own request died, to say which photo it was.
		if ( ! empty( $_POST['name_only'] ) ) {
			wp_send_json(
				array(
					'file'     => sunshine_get_image( $image_id )->get_name( 'filename' ),
					'image_id' => $image_id,
				)
			);
		}

		$result = $this->regenerate_one( $image_id, $apply_watermark );

		if ( $result['ok'] ) {
			wp_send_json(
				array(
					'status'   => 'success',
					'file'     => $result['file'],
					'image_id' => $result['image_id'],
				)
			);
			return;
		}

		wp_send_json(
			array(
				'status'   => 'error',
				'file'     => $result['file'],
				'image_id' => $result['image_id'],
				'error'    => $result['error'],
			)
		);
	}

	public function remove_image_sizes( $sizes ) {
		if ( $this->remove_image_sizes ) {
			foreach ( $sizes as $key => $size ) {
				if ( strpos( $size, 'sunshine-' ) === false ) {
					unset( $sizes[ $key ] );
				}
			}
		}
		return $sizes;
	}

}

$spc_tool_regenerate = new SPC_Tool_Regenerate();
