<?php

/**
 * Whether a photo file is a print crop made for an order, not a gallery photo.
 *
 * Sunshine's Lightroom plugin puts "sunshine-print-crop" in the Job Identifier of
 * the cropped copies it makes for orders. Lightroom writes that into the files it
 * exports (IPTC and XMP), so the mark arrives with the file however it reaches the
 * site: a synced or FTP folder, a cloud folder, an upload or the API. Only that
 * field counts: the same words in a caption or keyword don't.
 *
 * @param string $file_path Full path to the photo.
 * @return bool
 */
function sunshine_is_print_crop_file( $file_path ) {
	$mark = 'sunshine-print-crop';

	// IPTC, which PHP reads from JPEG files.
	$info = array();
	if ( @getimagesize( $file_path, $info ) && ! empty( $info['APP13'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$iptc = iptcparse( $info['APP13'] );
		if ( ! empty( $iptc['2#103'] ) && in_array( $mark, array_map( 'trim', (array) $iptc['2#103'] ), true ) ) {
			return true;
		}
	}

	foreach ( sunshine_file_xmp_packets( $file_path ) as $xmp ) {
		if ( in_array( $mark, sunshine_xmp_job_identifiers( $xmp ), true ) ) {
			return true;
		}
	}
	return false;
}

/**
 * The XMP packets in a photo file.
 *
 * A JPEG keeps them in its own sections before the picture, so those sections are
 * stepped through, however much other information (like a large color profile)
 * comes first. Other kinds of file are read to the end, a part at a time.
 *
 * @param string $file_path Full path to the photo.
 * @return array XMP packets as text.
 */
function sunshine_file_xmp_packets( $file_path ) {
	$handle = @fopen( $file_path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	if ( ! $handle ) {
		return array();
	}

	$packets = array();
	$xmp_id  = "http://ns.adobe.com/xap/1.0/\0";

	if ( "\xFF\xD8" === fread( $handle, 2 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		while ( ! feof( $handle ) ) {
			if ( "\xFF" !== fread( $handle, 1 ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				break;
			}
			// Any number of extra 0xFF fill bytes may come before a section's marker.
			do {
				$byte = fread( $handle, 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			} while ( "\xFF" === $byte );
			if ( 1 !== strlen( $byte ) ) {
				break;
			}
			$marker = ord( $byte );
			// The picture itself starts here; nothing after it is read.
			if ( 0xDA === $marker || 0xD9 === $marker ) {
				break;
			}
			// These markers have no length after them.
			if ( 0x01 === $marker || ( $marker >= 0xD0 && $marker <= 0xD7 ) ) {
				continue;
			}
			$size = fread( $handle, 2 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( 2 !== strlen( $size ) ) {
				break;
			}
			$length = unpack( 'n', $size )[1] - 2;
			if ( $length < 0 ) {
				break;
			}
			if ( 0xE1 === $marker && $length > strlen( $xmp_id ) ) {
				$data = fread( $handle, $length ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				if ( 0 === strpos( $data, $xmp_id ) ) {
					$packets[] = substr( $data, strlen( $xmp_id ) );
				}
			} else {
				fseek( $handle, $length, SEEK_CUR );
			}
		}
	} else {
		// A packet can cross from one part into the next, so an open one is carried over.
		$buffer = '';
		while ( ! feof( $handle ) ) {
			$buffer .= fread( $handle, MB_IN_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			$open    = strpos( $buffer, '<x:xmpmeta' );
			while ( false !== $open ) {
				$close = strpos( $buffer, '</x:xmpmeta>', $open );
				if ( false === $close ) {
					break;
				}
				$packets[] = substr( $buffer, $open, $close + 12 - $open );
				$buffer    = substr( $buffer, $close + 12 );
				$open      = strpos( $buffer, '<x:xmpmeta' );
			}
			$open   = strpos( $buffer, '<x:xmpmeta' );
			$buffer = false === $open ? substr( $buffer, -20 ) : substr( $buffer, $open, 4 * MB_IN_BYTES );
		}
	}

	fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	return $packets;
}

/**
 * The Job Identifier values (photoshop:TransmissionReference) in an XMP packet.
 *
 * Read as XML, so text in another field that looks like the property doesn't count.
 *
 * @param string $xmp XMP packet.
 * @return array Values, trimmed.
 */
function sunshine_xmp_job_identifiers( $xmp ) {
	$start = strpos( $xmp, '<x:xmpmeta' );
	$end   = strrpos( $xmp, '</x:xmpmeta>' );
	if ( false === $start || false === $end || ! class_exists( 'DOMDocument' ) ) {
		return array();
	}

	$dom      = new DOMDocument();
	$previous = libxml_use_internal_errors( true );
	$loaded   = $dom->loadXML( substr( $xmp, $start, $end + 12 - $start ), LIBXML_NONET );
	libxml_clear_errors();
	libxml_use_internal_errors( $previous );
	if ( ! $loaded ) {
		return array();
	}

	$xpath = new DOMXPath( $dom );
	$xpath->registerNamespace( 'photoshop', 'http://ns.adobe.com/photoshop/1.0/' );
	$values = array();
	foreach ( $xpath->query( '//@photoshop:TransmissionReference | //photoshop:TransmissionReference' ) as $node ) {
		$values[] = trim( $node->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}
	return $values;
}

/**
 * The refusal for a print crop, or null when the file may become a gallery photo.
 *
 * Every way a photo is added to a gallery asks this first, and passes the refusal on.
 *
 * @param string $file_path Full path to the photo.
 * @param string $name      Name to show, when the file checked is a downloaded copy.
 * @return WP_Error|null
 */
function sunshine_print_crop_refusal( $file_path, $name = '' ) {
	if ( ! sunshine_is_print_crop_file( $file_path ) ) {
		return null;
	}
	/* translators: %s: file name */
	$message = sprintf( __( '%s is a print crop made for an order, so it was not added to the gallery.', 'sunshine-photo-cart' ), $name ? $name : basename( $file_path ) );
	SPC()->log( $message );
	return new WP_Error( 'sunshine_print_crop', $message );
}

/**
 * Fix EXIF orientation on an image file by physically rotating the pixels.
 *
 * WordPress relies on PHP's exif extension for orientation detection during
 * sub-size generation. When the exif extension is unavailable, sub-sizes are
 * generated with incorrect pixel orientation. This function uses Imagick's
 * native EXIF reading (which does not require PHP's exif extension) as the
 * primary method, falling back to WordPress's image editor.
 *
 * Should be called on the original file BEFORE wp_generate_attachment_metadata()
 * so all intermediate sizes are generated from correctly-oriented pixels.
 *
 * @param string $file_path Full path to the image file.
 * @return bool True if orientation was fixed, false if no fix was needed or possible.
 */
function sunshine_fix_image_orientation( $file_path ) {
	$file_type = wp_check_filetype( $file_path );
	if ( ! in_array( $file_type['ext'], array( 'jpg', 'jpeg' ), true ) ) {
		return false;
	}

	// Quick check: read EXIF orientation from the file header without
	// loading/decoding the full image. This is fast and adds negligible
	// overhead for the 99% of images that don't need rotation.
	$orientation = 0;
	if ( function_exists( 'exif_read_data' ) ) {
		$exif = @exif_read_data( $file_path, 'IFD0' );
		if ( ! empty( $exif['Orientation'] ) ) {
			$orientation = (int) $exif['Orientation'];
		}
	} elseif ( class_exists( 'Imagick' ) ) {
		// No PHP exif extension — use Imagick to read orientation only.
		try {
			$probe       = new Imagick( $file_path );
			$orientation = $probe->getImageOrientation();
			$probe->destroy();
		} catch ( Exception $e ) {
			return false;
		}
	}

	// No rotation needed.
	if ( $orientation <= 1 ) {
		return false;
	}

	// Orientation needs fixing — now load and rotate.
	if ( class_exists( 'Imagick' ) ) {
		try {
			$image = new Imagick( $file_path );
			$image->autoOrient();
			$image->setImageOrientation( Imagick::ORIENTATION_TOPLEFT );
			$quality = $image->getImageCompressionQuality();
			$image->setImageCompressionQuality( $quality ?: 100 );
			$image->writeImage( $file_path );
			$image->destroy();
			return true;
		} catch ( Exception $e ) {
			// Fall through to WordPress editor.
		}
	}

	// Fall back to WordPress image editor.
	$editor = wp_get_image_editor( $file_path );
	if ( is_wp_error( $editor ) ) {
		return false;
	}

	$rotated = $editor->maybe_exif_rotate();
	if ( true === $rotated ) {
		$saved = $editor->save( $file_path );
		return ! is_wp_error( $saved );
	}

	return false;
}

/**
 * Ensure all Sunshine intermediate sizes exist in attachment metadata.
 *
 * When an uploaded image is smaller than a registered Sunshine size (e.g., sunshine-large),
 * WordPress won't create an intermediate file for that size. This function creates a copy
 * of the original file to serve as the intermediate, so watermarks are applied to the copy
 * instead of the original. If a size is missing even though the original is bigger than it,
 * the size is made at its real dimensions instead, so it never ends up as a full-size copy.
 *
 * @param int    $attachment_id The attachment ID.
 * @param array  $metadata      The attachment metadata array (modified in place).
 * @param string $file_path     The full path to the original image file.
 * @return array The modified metadata array.
 */
function sunshine_ensure_intermediate_sizes( $attachment_id, $metadata, $file_path ) {
	if ( empty( $metadata['width'] ) || empty( $metadata['height'] ) ) {
		return $metadata;
	}

	if ( ! file_exists( $file_path ) ) {
		return $metadata;
	}

	$sizes_to_check = apply_filters( 'sunshine_image_sizes', array( 'sunshine-thumbnail', 'sunshine-large' ) );

	if ( ! is_array( $metadata['sizes'] ) ) {
		$metadata['sizes'] = array();
	}

	$file_info = pathinfo( $file_path );
	$file_type = wp_check_filetype( $file_path );
	$dir       = trailingslashit( $file_info['dirname'] );

	// Added sizes are read as registered too, because the intermediate_image_sizes filter
	// hides every size during requests that delay image processing.
	$registered_sizes = array_merge( wp_get_registered_image_subsizes(), wp_get_additional_image_sizes() );

	foreach ( $sizes_to_check as $size_name ) {
		if ( ! empty( $metadata['sizes'][ $size_name ] ) ) {
			continue;
		}

		// Returns false when the original is already within the size, which falls through to the copy below.
		if ( ! empty( $registered_sizes[ $size_name ] ) ) {
			$size    = $registered_sizes[ $size_name ];
			$resized = image_make_intermediate_size( $file_path, $size['width'], $size['height'], $size['crop'] );
			if ( $resized ) {
				SPC()->log( 'Created missing size ' . $size_name . ': ' . $resized['file'] );
				$metadata['sizes'][ $size_name ] = $resized;
				continue;
			}
		}

		$image_width  = $metadata['width'];
		$image_height = $metadata['height'];

		// Generate a filename following WordPress intermediate naming conventions
		$copy_name = $file_info['filename'] . '-' . $image_width . 'x' . $image_height . '.' . $file_info['extension'];
		$copy_name = wp_unique_filename( $dir, $copy_name );
		$copy_path = $dir . $copy_name;

		if ( ! copy( $file_path, $copy_path ) ) {
			SPC()->log( 'Failed to create intermediate copy for ' . $size_name . ': ' . $copy_path );
			continue;
		}

		SPC()->log( 'Created intermediate copy for ' . $size_name . ': ' . $copy_name );

		$metadata['sizes'][ $size_name ] = array(
			'file'      => $copy_name,
			'width'     => $image_width,
			'height'    => $image_height,
			'mime-type' => $file_type['type'],
		);
	}

	return $metadata;
}

/**
 * Sizes only Sunshine shows. Add-ons that register their own sizes for gallery photos add them here.
 *
 * @return array Image size names.
 */
function sunshine_gallery_only_image_sizes() {
	return apply_filters( 'sunshine_gallery_only_image_sizes', array( 'sunshine-thumbnail', 'sunshine-large' ) );
}

/**
 * Whether an image belongs to something other than Sunshine, such as a shop product, page or post.
 * Unattached images don't: they can still be picked for a gallery or a Sunshine setting later.
 *
 * @param int $attachment_id The attachment ID.
 * @return bool
 */
function sunshine_image_belongs_elsewhere( $attachment_id ) {
	$parent_id = $attachment_id ? wp_get_post_parent_id( $attachment_id ) : 0;
	return $parent_id && 0 !== strpos( (string) get_post_type( $parent_id ), 'sunshine-' );
}

/**
 * Whether an image is the featured image of any gallery.
 *
 * @param int $attachment_id The attachment ID.
 * @return bool
 */
function sunshine_is_gallery_featured_image( $attachment_id ) {
	global $wpdb;
	return (bool) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT 1 FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_thumbnail_id' AND pm.meta_value = %s AND p.post_type = 'sunshine-gallery' LIMIT 1",
			(string) $attachment_id
		)
	);
}

/**
 * Skip Sunshine's sizes for images that belong to something else. WordPress makes every
 * registered size for every image, so each of those would otherwise get extra copies that
 * nothing ever shows. Runs both when an image is uploaded and when WordPress makes sizes it
 * missed, such as after an upload that timed out.
 *
 * @param array $sizes         Sizes WordPress is about to make.
 * @param array $image_meta    The image's metadata.
 * @param int   $attachment_id The attachment ID.
 * @return array The sizes to make.
 */
add_filter( 'intermediate_image_sizes_advanced', 'sunshine_skip_gallery_sizes_for_other_images', 10, 3 );
add_filter( 'wp_get_missing_image_subsizes', 'sunshine_skip_gallery_sizes_for_other_images', 10, 3 );
function sunshine_skip_gallery_sizes_for_other_images( $sizes, $image_meta = array(), $attachment_id = 0 ) {
	if ( ! sunshine_image_belongs_elsewhere( $attachment_id ) || sunshine_is_gallery_featured_image( $attachment_id ) ) {
		return $sizes;
	}

	// WordPress's own sizes are never skipped, even if an add-on's size shares a name with one.
	$skip = array_diff( sunshine_gallery_only_image_sizes(), array( 'thumbnail', 'medium', 'medium_large', 'large', '1536x1536', '2048x2048' ) );
	foreach ( $skip as $size_name ) {
		unset( $sizes[ $size_name ] );
	}

	return $sizes;
}

/**
 * A gallery's featured image can be any image in the Media Library, including one that skipped
 * Sunshine's sizes above. Make them when it is picked, so it shows like the gallery's own photos.
 *
 * @param int    $meta_id    Meta ID.
 * @param int    $post_id    Post ID.
 * @param string $meta_key   Meta key.
 * @param mixed  $meta_value Meta value.
 */
add_action( 'added_post_meta', 'sunshine_featured_image_gallery_sizes', 10, 4 );
add_action( 'updated_post_meta', 'sunshine_featured_image_gallery_sizes', 10, 4 );
function sunshine_featured_image_gallery_sizes( $meta_id, $post_id, $meta_key, $meta_value ) {
	if ( '_thumbnail_id' !== $meta_key || 'sunshine-gallery' !== get_post_type( $post_id ) ) {
		return;
	}

	// Only images that skipped the sizes. A gallery's own photos get theirs, watermark included,
	// when Sunshine processes them.
	$attachment_id = absint( $meta_value );
	if ( ! sunshine_image_belongs_elsewhere( $attachment_id ) ) {
		return;
	}

	$metadata = wp_get_attachment_metadata( $attachment_id );
	if ( empty( $metadata ) || ! is_array( $metadata ) ) {
		return;
	}

	// Sizes the image already has are left alone.
	$updated = sunshine_ensure_intermediate_sizes( $attachment_id, $metadata, get_attached_file( $attachment_id ) );
	if ( $updated !== $metadata ) {
		wp_update_attachment_metadata( $attachment_id, $updated );
	}
}

/**
 * Whether another photo uses this same file, like a WPML translation does.
 *
 * Check before deleting a photo's old files, or the other photo loses its picture.
 *
 * @param int    $attachment_id The photo.
 * @param string $file          Its file as WordPress saves it (_wp_attached_file).
 * @return bool
 */
function sunshine_file_is_shared( $attachment_id, $file ) {
	global $wpdb;
	return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM $wpdb->postmeta WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d LIMIT 1", $file, $attachment_id ) );
}

/**
 * Give each resized copy of a photo its own random file name when secure file names are on.
 *
 * WordPress names resized copies after the original plus "-WxH". With secure file names the
 * original's name holds a random string, so a copy named after it would let anyone work out the
 * original's URL by removing the size from a copy's URL.
 *
 * @param array  $metadata  The attachment metadata, with the sizes made so far.
 * @param string $file_path The full path to the original image file.
 * @param array  $sizes     Only rename these sizes. Every size when empty.
 * @return array The metadata with the new file names.
 */
function sunshine_secure_intermediate_file_names( $metadata, $file_path, $sizes = array() ) {
	if ( ! SPC()->get_option( 'use_secure_file_names' ) || empty( $metadata['sizes'] ) ) {
		return $metadata;
	}

	// Get the random string from the main file name if it exists.
	if ( ! preg_match( '/-([a-zA-Z0-9]{24})\./', basename( $file_path ), $matches ) ) {
		return $metadata;
	}
	$random_string = $matches[1];
	$base_dir      = trailingslashit( dirname( $file_path ) );

	// Two sizes can share one file, so a file is only renamed once and both point to the new name.
	$renamed = array();
	foreach ( $metadata['sizes'] as $size => &$size_data ) {
		if ( ( ! empty( $sizes ) && ! in_array( $size, $sizes, true ) ) || empty( $size_data['file'] ) || false === strpos( $size_data['file'], $random_string ) ) {
			continue;
		}
		$old_file = $size_data['file'];
		if ( ! isset( $renamed[ $old_file ] ) ) {
			$new_file = str_replace( $random_string, wp_generate_password( 24, false ), $old_file );
			// Keep the old name unless the file really moved, so the metadata never points at a
			// file that isn't there.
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

add_filter( 'wp_read_image_metadata', 'sunshine_enhance_image_metadata', 10, 5 );
/**
 * Use the time on the camera's clock when a gallery photo was taken as its date, for "shoot order".
 *
 * WordPress takes the IPTC date first, moved to UTC when it has a time zone, then the EXIF
 * digitized date, which has none. Two photos taken minutes apart could end up hours apart, and
 * a file with only the capture time (EXIF DateTimeOriginal) got no date at all. The capture time
 * wins here, and an IPTC date is read without its time zone, so they all follow the same clock.
 *
 * @param array  $meta       Details WordPress read from the file.
 * @param string $file       Path to the file.
 * @param int    $image_type Image type.
 * @param array  $iptc       IPTC data.
 * @param array  $exif       EXIF data.
 * @return array
 */
function sunshine_enhance_image_metadata( $meta, $file, $image_type, $iptc, $exif ) {
	// Other images in the Media Library keep the date WordPress gives them. A photo kept in cloud
	// storage is read from a temporary file, outside the uploads folder.
	$uploads = wp_get_upload_dir()['basedir'] . '/';
	if ( 0 === strpos( $file, $uploads ) && 0 !== strpos( $file, $uploads . 'sunshine/' ) ) {
		return $meta;
	}
	$timestamp = false;
	// A camera whose clock was never set can save zeros, blanks or a day that doesn't exist.
	if ( ! empty( $exif['DateTimeOriginal'] ) && is_string( $exif['DateTimeOriginal'] ) && preg_match( '/^(\d{4})\D(\d\d)\D(\d\d)\D/', $exif['DateTimeOriginal'], $date ) && checkdate( $date[2], $date[3], $date[1] ) ) {
		$photo_time = substr( $exif['DateTimeOriginal'], 0, 19 );
		$timestamp  = strtotime( str_replace( ':', '-', substr( $photo_time, 0, 10 ) ) . substr( $photo_time, 10 ) );
	}
	if ( ! $timestamp && ! empty( $iptc['2#055'][0] ) && ! empty( $iptc['2#060'][0] ) ) {
		$timestamp = strtotime( $iptc['2#055'][0] . ' ' . substr( $iptc['2#060'][0], 0, 6 ) );
	}
	if ( $timestamp ) {
		$meta['created_timestamp'] = $timestamp;
	}
	return $meta;
}

/**
 * Save the parts of a photo's embedded metadata that Sunshine uses.
 *
 * The title and caption become the attachment title and excerpt, the capture
 * date drives "shoot order" sorting, and the keywords are what gallery search
 * matches against. Every import path runs its metadata through here so a photo
 * behaves the same no matter how it got into the gallery, and Refresh Photo
 * Details runs existing photos through it again.
 *
 * Call it before saving the attachment metadata, and save what it returns: the
 * image_meta goes into the attachment metadata too, which is where the admin
 * Keywords field reads it from.
 *
 * @param int         $attachment_id The attachment ID.
 * @param array|false $image_meta    The image_meta array from wp_read_image_metadata().
 * @param array       $metadata      The attachment metadata about to be saved.
 * @return array The attachment metadata with image_meta added.
 */
function sunshine_apply_image_meta( $attachment_id, $image_meta, $metadata = array() ) {
	if ( ! is_array( $image_meta ) ) {
		$image_meta = array();
	}
	$metadata['image_meta'] = $image_meta;

	$update_args = array();
	$image_title = isset( $image_meta['title'] ) ? trim( (string) $image_meta['title'] ) : '';
	if ( '' !== $image_title ) {
		$update_args['post_title'] = $image_title;
	}
	$image_caption = isset( $image_meta['caption'] ) ? trim( (string) $image_meta['caption'] ) : '';
	if ( '' !== $image_caption ) {
		$update_args['post_excerpt'] = $image_caption;
	}
	if ( ! empty( $update_args ) ) {
		$update_args['ID'] = $attachment_id;
		wp_update_post( $update_args );
	}

	// Update rather than add, so running a photo through here again (Refresh
	// Photo Details) replaces the old values instead of stacking up copies.
	// A file with no date only gets "now" if the photo has no date yet.
	if ( ! empty( $image_meta['created_timestamp'] ) ) {
		update_post_meta( $attachment_id, 'created_timestamp', $image_meta['created_timestamp'] );
	} else {
		add_post_meta( $attachment_id, 'created_timestamp', current_time( 'timestamp' ), true );
	}
	if ( ! empty( $image_meta['keywords'] ) && is_array( $image_meta['keywords'] ) ) {
		update_post_meta( $attachment_id, 'sunshine_keywords', implode( ', ', $image_meta['keywords'] ) );
	}

	return $metadata;
}

function sunshine_get_image_file_name( $image_id ) {
	return get_post_meta( $image_id, 'sunshine_file_name', true );
}

function sunshine_get_image( $image ) {
	return new SPC_Image( $image );
}

function sunshine_get_images( $args = array() ) {
	global $wpdb;

	$final_images = array();
	$args         = wp_parse_args(
		$args,
		array(
			'post_type' => 'attachment',
			// 'post_status' => 'any',
			'meta_key'  => 'sunshine_file_name',
			'nopaging'  => 1,
		)
	);
	$images       = get_posts( $args );
	// $query = new WP_Query( $args );
	// sunshine_log( $query->request );
	if ( ! empty( $images ) ) {
		foreach ( $images as $image ) {
			$final_images[ $image->ID ] = sunshine_get_image( $image->ID );
		}
	}

	// Searching for images if we have a search term.
	if ( ! empty( $args['s'] ) ) {

		$post_parent = '';
		if ( ! empty( $args['post_parent__in'] ) ) {
			$parent_ids  = implode( ',', array_map( 'intval', $args['post_parent__in'] ) );
			$post_parent = "AND p.post_parent IN ({$parent_ids})";
		}

		$query = "
			SELECT p.*
			FROM {$wpdb->prefix}posts AS p
			INNER JOIN {$wpdb->prefix}postmeta AS sunshine_meta
				ON ( p.ID = sunshine_meta.post_id AND sunshine_meta.meta_key = 'sunshine_file_name' )
			WHERE p.post_type = 'attachment'
			AND ( p.post_status = 'inherit' OR p.post_status = 'publish' OR p.post_status = 'private' )
			{$post_parent}
			AND (
				p.post_title LIKE %s
				OR p.post_excerpt LIKE %s
				OR p.post_content LIKE %s
				OR sunshine_meta.meta_value LIKE %s
				OR EXISTS (
					SELECT 1 FROM {$wpdb->prefix}postmeta
					WHERE post_id = p.ID
					AND meta_key = 'sunshine_keywords'
					AND meta_value LIKE %s
				)
				OR EXISTS (
					SELECT 1 FROM {$wpdb->prefix}postmeta
					WHERE post_id = p.ID
					AND meta_key = '_wp_attachment_metadata'
					AND meta_value LIKE %s
				)
			)
			GROUP BY p.ID
			ORDER BY p.post_title LIKE %s DESC, p.post_date DESC
		";

		// Preparing the SQL statement
		$query = $wpdb->prepare(
			$query,
			"%{$args['s']}%",
			"%{$args['s']}%",
			"%{$args['s']}%",
			"%{$args['s']}%",
			"%{$args['s']}%",
			"%{$args['s']}%",
			"%{$args['s']}%"
		);

		// Running the query
		$results = $wpdb->get_results( $query );
		if ( ! empty( $results ) ) {
			foreach ( $results as $result ) {
				$final_images[ $result->ID ] = sunshine_get_image( $result->ID );
			}
		}
	}

	if ( ! empty( $final_images ) ) {
		foreach ( $final_images as $key => $image ) {
			if ( empty( $image->gallery ) || ! $image->gallery->can_access() || ! empty( $image->gallery->get_access_type( true ) ) ) {
				unset( $final_images[ $key ] );
			}
		}
		return $final_images;
	}

	return false;

}

add_filter( 'posts_where', 'sunshine_search_where', 10, 2 );
function sunshine_search_where( $where, $wp_query_obj ) {
	global $pagenow, $wpdb;

	if ( ! empty( $wp_query_obj->query_vars['sunshine_search'] ) ) {
		$where = preg_replace(
			'/\(\s*' . $wpdb->posts . ".post_title\s+LIKE\s*(\'[^\']+\')\s*\)/",
			'(' . $wpdb->posts . '.post_title LIKE $1) OR (' . $wpdb->postmeta . '.meta_value LIKE $1)',
			$where
		);
	}

	return $where;
}

add_action( 'wp_ajax_nopriv_sunshine_get_image_data', 'sunshine_get_image_data' );
add_action( 'wp_ajax_sunshine_get_image_data', 'sunshine_get_image_data' );
function sunshine_get_image_data() {

	check_ajax_referer( 'sunshinephotocart', 'security' );

	if ( empty( $_POST['image_id'] ) ) {
		wp_send_json_error();
	}

	$image = sunshine_get_image( intval( $_POST['image_id'] ) );
	if ( empty( $image ) ) {
		wp_send_json_error();
	}

	// Verify user has access to the image's gallery.
	if ( ! $image->can_access() ) {
		wp_send_json_error( array( 'reason' => __( 'Access denied', 'sunshine-photo-cart' ) ) );
	}

	wp_send_json_success(
		array(
			'id'  => $image->get_id(),
			'url' => $image->get_image_url(),
		)
	);
	exit;

}

/**
 * Display caption under single image view when enabled.
 */
add_action( 'sunshine_after_image', 'sunshine_show_caption_single_image' );
function sunshine_show_caption_single_image( $image ) {
	if ( ! SPC()->get_option( 'show_caption_single' ) ) {
		return;
	}

	$caption = $image->get_caption();
	if ( ! empty( $caption ) ) {
		echo '<div class="sunshine--image--caption">' . esc_html( $caption ) . '</div>';
	}
}

/**
 * Get the server-side secret used to sign lab-file URLs.
 *
 * Generated once and stored (autoloaded). Never sent anywhere — only the
 * server can mint or verify a signed lab-file URL.
 *
 * @return string
 */
function sunshine_get_file_signing_secret() {
	$secret = SPC()->get_option( 'file_signing_secret' );
	if ( empty( $secret ) ) {
		$secret = bin2hex( random_bytes( 32 ) );
		SPC()->update_option( 'file_signing_secret', $secret, true );
	}
	return $secret;
}

/**
 * Build a signed, time-limited URL that lets an external service (e.g. a print
 * lab) fetch the full-resolution original of an attachment.
 *
 * The URL is served through PHP, so it bypasses the referer-based hotlink
 * .htaccess without weakening it. The signature covers the attachment ID and
 * expiry, so it can't be altered to reach a different file or extend its life.
 *
 * @param int      $attachment_id The attachment ID.
 * @param int|null $ttl           Seconds the URL stays valid (default 30 days).
 * @return string The signed URL, or '' if the attachment ID is invalid.
 */
function sunshine_get_lab_file_url( $attachment_id, $ttl = null ) {
	$attachment_id = intval( $attachment_id );
	if ( ! $attachment_id ) {
		return '';
	}

	if ( is_null( $ttl ) ) {
		$ttl = 30 * DAY_IN_SECONDS;
	}
	$ttl     = intval( apply_filters( 'sunshine_lab_file_url_ttl', $ttl, $attachment_id ) );
	$expires = time() + $ttl;

	$sig = hash_hmac( 'sha256', $attachment_id . '|' . $expires, sunshine_get_file_signing_secret() );

	return add_query_arg(
		array(
			'sunshine_lab_file' => $attachment_id,
			'expires'           => $expires,
			'sig'               => $sig,
		),
		home_url( '/' )
	);
}

/**
 * Serve a full-resolution original in response to a valid signed lab-file URL.
 */
add_action( 'wp', 'sunshine_handle_lab_file' );
function sunshine_handle_lab_file() {

	if ( empty( $_GET['sunshine_lab_file'] ) ) {
		return;
	}

	$attachment_id = intval( $_GET['sunshine_lab_file'] );
	$expires       = isset( $_GET['expires'] ) ? intval( $_GET['expires'] ) : 0;
	$sig           = isset( $_GET['sig'] ) ? (string) $_GET['sig'] : '';

	// Expired links are Gone.
	if ( ! $expires || time() > $expires ) {
		status_header( 410 );
		exit;
	}

	// Verify the signature in constant time.
	$expected = hash_hmac( 'sha256', $attachment_id . '|' . $expires, sunshine_get_file_signing_secret() );
	if ( empty( $sig ) || ! hash_equals( $expected, $sig ) ) {
		status_header( 403 );
		exit;
	}

	if ( 'attachment' !== get_post_type( $attachment_id ) ) {
		status_header( 404 );
		exit;
	}

	// If the original has been offloaded to cloud storage, redirect to the
	// provider's freshly-signed URL (the cloud-storage addon filters this).
	$local_path = get_attached_file( $attachment_id );
	if ( empty( $local_path ) || ! file_exists( $local_path ) ) {
		$remote_url = wp_get_attachment_url( $attachment_id );
		if ( $remote_url ) {
			wp_redirect( esc_url_raw( $remote_url ) );
			exit;
		}
		status_header( 404 );
		exit;
	}

	$mime = get_post_mime_type( $attachment_id );
	if ( ! $mime ) {
		$filetype = wp_check_filetype( $local_path );
		$mime     = ! empty( $filetype['type'] ) ? $filetype['type'] : 'application/octet-stream';
	}

	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}

	nocache_headers();
	header( 'Content-Type: ' . $mime );
	header( 'Content-Disposition: inline; filename="' . basename( $local_path ) . '"' );
	header( 'Content-Length: ' . filesize( $local_path ) );
	readfile( $local_path );
	exit;
}

/**
 * Roughly how many images are waiting in the background processing queue.
 *
 * Counts queue rows rather than the items inside them. Uploads push one item per
 * row, so the two match in practice, and this only has to be good enough to decide
 * whether to warn someone. Reading every row's value to be exact costs an order of
 * magnitude more and allocates the whole queue in memory, which is not something to
 * do on every admin page load.
 *
 * Cached briefly because the notice that uses it runs on every admin screen.
 *
 * @return int
 */
function sunshine_get_image_queue_size() {
	$cached = get_transient( 'sunshine_image_queue_size' );
	if ( false !== $cached ) {
		return (int) $cached;
	}

	global $wpdb;

	$table  = is_multisite() ? $wpdb->sitemeta : $wpdb->options;
	$column = is_multisite() ? 'meta_key' : 'option_name';

	$count = (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE {$column} LIKE %s",
			$wpdb->esc_like( 'spc_process_images_batch_' ) . '%'
		)
	);

	set_transient( 'sunshine_image_queue_size', $count, MINUTE_IN_SECONDS );

	return $count;
}

/**
 * Exact number of images waiting in the background processing queue.
 *
 * Reads every queue row, so only for the system report. Use
 * sunshine_get_image_queue_size() anywhere that runs regularly.
 *
 * @return int
 */
function sunshine_get_image_queue_count() {
	global $wpdb;

	$table  = is_multisite() ? $wpdb->sitemeta : $wpdb->options;
	$column = is_multisite() ? 'meta_key' : 'option_name';
	$value  = is_multisite() ? 'meta_value' : 'option_value';

	$rows = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT {$value} FROM {$table} WHERE {$column} LIKE %s",
			$wpdb->esc_like( 'spc_process_images_batch_' ) . '%'
		)
	);

	$count = 0;
	foreach ( (array) $rows as $row ) {
		$batch  = maybe_unserialize( $row );
		$count += is_array( $batch ) ? count( $batch ) : 1;
	}

	return $count;
}

/**
 * Human-readable description of when the image queue is next due to run.
 *
 * @return string
 */
function sunshine_get_image_queue_next_run() {
	$next = wp_next_scheduled( 'spc_process_images_cron' );

	if ( ! $next ) {
		return sunshine_get_image_queue_size() ? 'NOT SCHEDULED (queue is stalled)' : 'Not scheduled (queue empty)';
	}

	$seconds = $next - time();

	if ( $seconds <= 0 ) {
		return 'Overdue by ' . human_time_diff( $next ) . ' (cron may not be running)';
	}

	return 'in ' . human_time_diff( time(), $next );
}

/**********************
UNPROCESSED IMAGE HANDLING
 ***********************/

/**
 * Meta key tracking whether an image has been processed yet.
 *
 * Two states, and the difference matters:
 *
 * - '1'      queued, still expected to be processed
 * - 'failed' processing ran and did not finish; it will not be retried
 *
 * Either way the image stays hidden, but only a queued one holds its gallery
 * back from being reported ready. Otherwise a single unreadable file would
 * keep a whole gallery "still uploading" forever.
 */
const SUNSHINE_IMAGE_PROCESSING_META = '_sunshine_processing';

/**
 * Mark an image as awaiting processing.
 *
 * Until it clears, the image is never served to anyone. With delayed processing
 * an image has no intermediate sizes yet, and WordPress's own fallback for a
 * missing size is the full-resolution original — so without this a customer
 * loading a gallery mid-upload is handed the untouched, unwatermarked files.
 *
 * @param int $attachment_id Attachment ID.
 */
function sunshine_image_mark_processing( $attachment_id ) {
	update_post_meta( (int) $attachment_id, SUNSHINE_IMAGE_PROCESSING_META, '1' );
}

/**
 * Record that processing ran but did not finish.
 *
 * The image stays hidden, but stops counting as work in progress.
 *
 * @param int $attachment_id Attachment ID.
 */
function sunshine_image_mark_failed( $attachment_id ) {
	update_post_meta( (int) $attachment_id, SUNSHINE_IMAGE_PROCESSING_META, 'failed' );
}

/**
 * Whether an image is still queued and expected to be processed.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool
 */
function sunshine_image_is_queued_for_processing( $attachment_id ) {
	return '1' === (string) get_post_meta( (int) $attachment_id, SUNSHINE_IMAGE_PROCESSING_META, true );
}

/**
 * Whether any of these images is still waiting to be processed, so it shows the
 * processing placeholder. Photos that failed show as missing instead and don't count.
 *
 * Reads only the marker already loaded with each image, so it adds no database queries.
 *
 * @param Sunshine_Image[] $images Images to check.
 * @return bool
 */
function sunshine_images_still_processing( $images ) {
	foreach ( (array) $images as $image ) {
		if ( $image && sunshine_image_is_queued_for_processing( $image->get_id() ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether an image is still waiting to be processed.
 *
 * Deliberately keyed off an explicit marker rather than "has no intermediate
 * sizes". Plenty of legitimate attachments have no intermediates — an image
 * smaller than every registered size, for one — and those must keep working.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool
 */
function sunshine_image_is_awaiting_processing( $attachment_id ) {
	return (bool) get_post_meta( (int) $attachment_id, SUNSHINE_IMAGE_PROCESSING_META, true );
}

/**
 * Whether processing ran on an image and gave up.
 *
 * The image stays hidden either way, but the gallery admin can say so instead of
 * showing it as still working on something that will never finish.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool
 */
function sunshine_image_processing_failed( $attachment_id ) {
	return 'failed' === (string) get_post_meta( (int) $attachment_id, SUNSHINE_IMAGE_PROCESSING_META, true );
}

/**
 * Clear the marker once processing has finished.
 *
 * Runs late so watermarking (priority 10) and cloud offloading (priority 20) are
 * done before the image becomes visible.
 */
add_action( 'sunshine_after_image_process', 'sunshine_image_mark_processed', 999 );
function sunshine_image_mark_processed( $attachment_id ) {
	delete_post_meta( (int) $attachment_id, SUNSHINE_IMAGE_PROCESSING_META );
}

/**
 * Dimensions a placeholder should claim, so the layout does not jump when the
 * real image appears.
 *
 * @param int          $attachment_id Attachment ID.
 * @param string|array $size          Requested size.
 * @return array{0:int,1:int}
 */
function sunshine_unprocessed_image_dimensions( $attachment_id, $size ) {
	$metadata = wp_get_attachment_metadata( $attachment_id );
	$width    = ! empty( $metadata['width'] ) ? (int) $metadata['width'] : 0;
	$height   = ! empty( $metadata['height'] ) ? (int) $metadata['height'] : 0;

	if ( ! $width || ! $height || 'full' === $size ) {
		return array( $width, $height );
	}

	if ( is_array( $size ) ) {
		$max_width  = (int) $size[0];
		$max_height = (int) $size[1];
		$crop       = false;
	} else {
		$registered = wp_get_registered_image_subsizes();
		if ( ! isset( $registered[ $size ] ) ) {
			return array( $width, $height );
		}
		$max_width  = (int) $registered[ $size ]['width'];
		$max_height = (int) $registered[ $size ]['height'];
		$crop       = ! empty( $registered[ $size ]['crop'] );
	}

	if ( $crop ) {
		return array( $max_width, $max_height );
	}

	return wp_constrain_dimensions( $width, $height, $max_width, $max_height );
}

/**
 * Serve a placeholder for an image that has not finished processing.
 *
 * Hooked to image_downsize, which every size request funnels through --
 * wp_get_attachment_image_url(), wp_get_attachment_image_src() and
 * wp_get_attachment_image() all call it, and it runs for `full` as well as the
 * named sizes. That makes it the one place that can guarantee an unprocessed
 * original is never handed out.
 */
add_filter( 'image_downsize', 'sunshine_downsize_unprocessed_image', 5, 3 );
function sunshine_downsize_unprocessed_image( $out, $attachment_id, $size ) {
	// Someone else already resolved this.
	if ( false !== $out ) {
		return $out;
	}

	if ( ! sunshine_image_is_awaiting_processing( $attachment_id ) ) {
		return $out;
	}

	list( $width, $height ) = sunshine_unprocessed_image_dimensions( $attachment_id, $size );

	// One that failed will never arrive, so it shows as missing rather than on its way.
	$url = sunshine_image_processing_failed( $attachment_id ) ? sunshine_image_placeholder_url() : sunshine_image_processing_placeholder_url();

	return array( $url, $width, $height, true );
}

/**
 * Whether the current visitor should only ever get resized copies of this image, never the
 * original file: a gallery photo, seen by someone who can't edit that gallery.
 *
 * @param int $attachment_id Attachment ID.
 * @return bool
 */
function sunshine_hide_original_image( $attachment_id ) {
	$parent_id = wp_get_post_parent_id( $attachment_id );
	return $parent_id && 'sunshine-gallery' === get_post_type( $parent_id ) && ! current_user_can( 'edit_post', $parent_id );
}

/**
 * Never hand a visitor a gallery photo's original file, whatever size a theme or plugin asks for.
 *
 * Sunshine only makes its own sizes, and WordPress falls back to the original for any size that
 * was never made (thumbnail, medium, woocommerce_single...) and for 'full'. Those requests get the
 * large size instead, which is the one Sunshine watermarks. With no large size, the thumbnail
 * or a placeholder is shown, because the original has no watermark. People who can edit the
 * gallery still get the real thing.
 */
add_filter( 'image_downsize', 'sunshine_downsize_hide_original', 6, 3 );
function sunshine_downsize_hide_original( $out, $attachment_id, $size ) {
	if ( false !== $out || ! sunshine_hide_original_image( $attachment_id ) ) {
		return $out;
	}

	// A resized copy of the size asked for exists, so WordPress will use that, not the original.
	$metadata = wp_get_attachment_metadata( $attachment_id );
	if ( is_string( $size ) && 'full' !== $size && ! empty( $metadata['sizes'][ $size ]['file'] ) ) {
		return $out;
	}
	if ( is_array( $size ) && image_get_intermediate_size( $attachment_id, $size ) ) {
		return $out;
	}

	if ( ! empty( $metadata['sizes']['sunshine-large']['file'] ) ) {
		return image_downsize( $attachment_id, 'sunshine-large' );
	}

	// Nothing to protect: not a photo, or one meant to show without a watermark.
	if ( ! wp_attachment_is_image( $attachment_id ) || ! SPC()->get_option( 'watermark_image' ) || '0' === (string) get_post_meta( $attachment_id, 'sunshine_watermark', true ) ) {
		return $out;
	}

	if ( ! empty( $metadata['sizes']['sunshine-thumbnail']['file'] ) ) {
		return image_downsize( $attachment_id, 'sunshine-thumbnail' );
	}

	list( $width, $height ) = sunshine_unprocessed_image_dimensions( $attachment_id, $size );

	return array( sunshine_image_placeholder_url(), $width, $height, true );
}

/**
 * Leave the original file out of the choices WordPress gives browsers (srcset), for the same visitors.
 */
add_filter( 'wp_calculate_image_srcset', 'sunshine_srcset_hide_original', 10, 5 );
function sunshine_srcset_hide_original( $sources, $size_array, $image_src, $image_meta, $attachment_id ) {
	if ( empty( $sources ) || empty( $image_meta['file'] ) || ! sunshine_hide_original_image( $attachment_id ) ) {
		return $sources;
	}
	$original = wp_basename( $image_meta['file'] );
	foreach ( $sources as $width => $source ) {
		if ( wp_basename( $source['url'] ) === $original ) {
			unset( $sources[ $width ] );
		}
	}
	return $sources;
}
