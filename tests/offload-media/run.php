<?php
/**
 * WP Offload Media only gets a gallery photo's finished files.
 *
 * It sends a photo the moment WordPress saves its sizes. That was before Sunshine gave the sizes
 * their own random names and before the watermark. The bucket had pictures without a watermark,
 * and taking "-400x400" off a picture's address gave the original. Every way a photo gets its sizes
 * (upload, background processing, Regenerate Images) has to send it once, when it's done.
 *
 * Old copies leave the bucket when the new ones are there, and not before.
 *
 * WP Offload Media itself is played by the code below: it listens to the same filter, waits while
 * sizes are missing, asks the same "cancel?" question, takes the files as they are at that moment
 * and keeps the same kind of list. Nothing is uploaded, so try changes with a real bucket too.
 *
 * Run on a test site with WP Offload Media off, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/offload-media/run.php
 *
 * Makes a gallery with one small photo and deletes them at the end.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}
if ( isset( $GLOBALS['as3cf'] ) ) {
	WP_CLI::error( 'Turn WP Offload Media off first. This test plays its part.' );
}

function as3cf_get_attachment_url() {
	return false;
}

// Its list of the files a photo has in the bucket.
class SPC_OM_Item {
	public static $items = array();
	public $file;
	public $source_path;
	public $objects = array();

	public static function get_by_source_id( $attachment_id ) {
		return self::$items[ $attachment_id ] ?? false;
	}
	public static function primary_object_key() {
		return '__as3cf_primary';
	}
	public function objects() {
		return $this->objects;
	}
	public function set_objects( $objects ) {
		$this->objects = $objects;
	}
	public function source_path() {
		return $this->source_path;
	}
	public function offloaded_files() {
		return array_column( $this->objects, null, 'source_file' );
	}
}
class_alias( 'SPC_OM_Item', 'DeliciousBrains\WP_Offload_Media\Items\Media_Library_Item' );

class AS3CF_Utils {
	public static function get_attachment_file_paths( $attachment_id, $exists_locally, $metadata ) {
		return array( '__as3cf_primary' => get_attached_file( $attachment_id ) ) + array_column( array_map( null, array_keys( $metadata['sizes'] ), array_column( $metadata['sizes'], 'file' ) ), 1, 0 );
	}
}

// Its step that takes files out of the bucket.
class SPC_OM_Plugin {
	public $removed = array();
	public $removed_for;

	public function get_item_handler() {
		return $this;
	}
	public function handle( $item, $options ) {
		$this->removed     = array_keys( $options['offloaded_files'] );
		$this->removed_for = $item->file;
	}
}

$GLOBALS['as3cf']           = new SPC_OM_Plugin();
$GLOBALS['spc_om_down']     = false;
$GLOBALS['spc_om_sent']     = array();
$GLOBALS['spc_om_failures'] = 0;
add_filter(
	'wp_update_attachment_metadata',
	function ( $data, $attachment_id ) {
		if ( array_diff_key( wp_get_registered_image_subsizes(), $data['sizes'] ) ) {
			return $data;
		}
		if ( ! apply_filters( 'as3cf_pre_update_attachment_metadata', false, $data, $attachment_id, null ) ) {
			$item = SPC_OM_Item::get_by_source_id( $attachment_id );
			if ( ! $item ) {
				$item                                  = new SPC_OM_Item();
				SPC_OM_Item::$items[ $attachment_id ] = $item;
			}
			$was        = $item->offloaded_files();
			$item->file        = wp_basename( get_attached_file( $attachment_id ) );
			$item->source_path = get_post_meta( $attachment_id, '_wp_attached_file', true );
			foreach ( AS3CF_Utils::get_attachment_file_paths( $attachment_id, false, $data ) as $key => $file ) {
				$item->objects[ $key ] = array( 'source_file' => wp_basename( $file ) );
			}
			// A failed upload leaves only the files that were already in the bucket on the list.
			if ( $GLOBALS['spc_om_down'] ) {
				$item->objects = array_filter(
					$item->objects,
					function ( $object ) use ( $was ) {
						return isset( $was[ $object['source_file'] ] );
					}
				);
			}
			$files = array();
			foreach ( $data['sizes'] as $size ) {
				$path                   = dirname( get_attached_file( $attachment_id ) ) . '/' . $size['file'];
				$files[ $size['file'] ] = file_exists( $path ) ? file_get_contents( $path ) : '';
			}
			$GLOBALS['spc_om_sent'][] = $files;
		}
		return $data;
	},
	110,
	2
);

// The watermark, as something easy to find in a file.
add_filter( 'pre_option_sunshine_watermark_image', '__return_zero' );
add_action(
	'sunshine_after_image_process',
	function ( $attachment_id ) {
		foreach ( wp_get_attachment_metadata( $attachment_id )['sizes'] as $size ) {
			file_put_contents( dirname( get_attached_file( $attachment_id ) ) . '/' . $size['file'], 'WATERMARK', FILE_APPEND );
		}
	}
);

/**
 * Say if a check passed.
 *
 * @param bool   $ok   Passed or not.
 * @param string $what What was checked.
 */
function spc_om_result( $ok, $what ) {
	WP_CLI::log( ( $ok ? '  ok    ' : '  FAIL  ' ) . $what );
	$GLOBALS['spc_om_failures'] += $ok ? 0 : 1;
}

/**
 * Check what was sent since the last check.
 *
 * @param string $how           How the photo got its sizes.
 * @param int    $attachment_id The photo.
 */
function spc_om_check( $how, $attachment_id ) {
	$sent                   = $GLOBALS['spc_om_sent'];
	$GLOBALS['spc_om_sent'] = array();
	$original               = pathinfo( get_attached_file( $attachment_id ), PATHINFO_FILENAME );
	$files                  = $sent ? end( $sent ) : array();
	$named_after_original   = array_filter(
		array_merge( ...array_map( 'array_keys', $sent ? $sent : array( array() ) ) ),
		function ( $file ) use ( $original ) {
			return 0 === strpos( $file, $original );
		}
	);
	$unmarked               = array_filter(
		$files,
		function ( $content ) {
			return 'WATERMARK' !== substr( $content, -9 );
		}
	);
	$checks                 = array(
		'sent once'                           => 1 === count( $sent ),
		'with its thumbnail and large size'   => 2 === count( $files ),
		'no file is named after the original' => ! $named_after_original,
		'every picture has its watermark'     => $files && ! $unmarked,
	);
	foreach ( $checks as $what => $ok ) {
		spc_om_result( $ok, $how . ': ' . $what );
	}
}

$options = array(
	'use_secure_file_names'  => 1,
	'delay_image_processing' => '',
);
foreach ( $options as $key => $value ) {
	add_filter(
		'pre_option_sunshine_' . $key,
		function () use ( $value ) {
			return $value;
		}
	);
}

require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once SUNSHINE_PHOTO_CART_PATH . 'includes/admin/sunshine-gallery.php';

$gallery_id = wp_insert_post(
	array(
		'post_type'   => 'sunshine-gallery',
		'post_status' => 'publish',
		'post_title'  => 'Offload Media test',
	)
);
sunshine_doing_upload( $gallery_id );
$folder = wp_upload_dir()['path'];
wp_mkdir_p( $folder );
$picture = imagecreatetruecolor( 2400, 1600 );
imagefilledellipse( $picture, 1200, 800, 900, 900, imagecolorallocate( $picture, 200, 120, 40 ) );
imagejpeg( $picture, $folder . '/offload-test.jpg', 80 );

$photo_id = sunshine_insert_gallery_image( $folder . '/offload-test.jpg', $gallery_id, 'data' )['image_id'];
spc_om_check( 'Upload', $photo_id );

$process = ( new SPC_Background_Processing() )->get_process_images();
$task    = new ReflectionMethod( $process, 'task' );
$task->setAccessible( true );
$task->invoke(
	$process,
	array(
		'attachment_id' => $photo_id,
		'file_path'     => get_attached_file( $photo_id ),
		'watermark'     => 1,
	)
);
spc_om_check( 'Background processing', $photo_id );

// A size from before, that the photo no longer has.
$item                    = SPC_OM_Item::get_by_source_id( $photo_id );
$item->objects['medium'] = array( 'source_file' => 'offload-test-300x200.jpg' );
$old_sizes               = array_diff( array_keys( $item->offloaded_files() ), array( $item->file ) );

require_once SUNSHINE_PHOTO_CART_PATH . 'includes/admin/tools/regenerate.php';
$regenerate = new ReflectionMethod( 'SPC_Tool_Regenerate', 'regenerate_one' );
$regenerate->setAccessible( true );
$regenerate->invoke( new SPC_Tool_Regenerate(), $photo_id );
spc_om_check( 'Regenerate Images', $photo_id );
$removed = $GLOBALS['as3cf']->removed;
spc_om_result( 3 === count( $removed ) && ! array_diff( $old_sizes, $removed ), 'Regenerate Images: the old sizes leave the bucket, the original stays' );
spc_om_result( ! isset( $item->objects['medium'] ), 'Regenerate Images: a size the photo no longer has is off the list' );

$GLOBALS['as3cf']->removed = array();
$GLOBALS['spc_om_down']    = true;
$regenerate->invoke( new SPC_Tool_Regenerate(), $photo_id );
spc_om_result( ! $GLOBALS['as3cf']->removed, 'Regenerate Images while the bucket is down: the old sizes stay' );
$GLOBALS['spc_om_down'] = false;
$GLOBALS['spc_om_sent'] = array();
$regenerate->invoke( new SPC_Tool_Regenerate(), $photo_id );
$GLOBALS['spc_om_sent'] = array();

/**
 * Give the photo another file, the way Connect does.
 *
 * @param int $photo_id The photo.
 */
function spc_om_replace( $photo_id ) {
	$GLOBALS['as3cf']->removed     = array();
	$GLOBALS['as3cf']->removed_for = null;
	$old                           = get_attached_file( $photo_id );
	$new                           = dirname( $old ) . '/offload-test-' . wp_generate_password( 24, false ) . '.jpg';
	copy( $old, $new );
	update_attached_file( $photo_id, $new );
	sunshine_doing_upload( wp_get_post_parent_id( $photo_id ) );
	sunshine_offload_media_wait( $photo_id );
	$metadata = sunshine_secure_intermediate_file_names( wp_generate_attachment_metadata( $photo_id, $new ), $new );
	wp_update_attachment_metadata( $photo_id, $metadata );
	do_action( 'sunshine_after_image_process', $photo_id, $new, 1 );
}

$old_file  = $item->file;
$old_files = array_keys( $item->offloaded_files() );
spc_om_replace( $photo_id );
spc_om_check( 'Replace', $photo_id );
spc_om_result( 3 === count( $old_files ) && $old_files === $GLOBALS['as3cf']->removed, 'Replace: the old original and sizes leave the bucket' );
// WP Offload Media leaves files alone that another photo uses. It looks for them with this name.
spc_om_result( $old_file === $GLOBALS['as3cf']->removed_for, 'Replace: they are looked up under the old name' );

// A WPML translation: another photo with the same file.
$copy_id = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg' ), get_attached_file( $photo_id ) );
spc_om_replace( $photo_id );
spc_om_result( ! $GLOBALS['as3cf']->removed, 'Replace: files another photo uses stay in the bucket' );
wp_delete_post( $copy_id, true );

$GLOBALS['spc_om_down'] = true;
spc_om_replace( $photo_id );
spc_om_result( ! $GLOBALS['as3cf']->removed, 'Replace while the bucket is down: the old files stay' );
$GLOBALS['spc_om_down'] = false;
$GLOBALS['spc_om_sent'] = array();

// A photo Sunshine isn't working on is none of its business.
wp_update_attachment_metadata( $photo_id, wp_get_attachment_metadata( $photo_id ) );
spc_om_result( 1 === count( $GLOBALS['spc_om_sent'] ), 'A photo saved later by something else is sent as usual' );

wp_delete_attachment( $photo_id, true );
wp_delete_post( $gallery_id, true );
array_map( 'unlink', glob( $folder . '/offload-test*' ) );
@rmdir( $folder );

if ( $GLOBALS['spc_om_failures'] ) {
	WP_CLI::error( $GLOBALS['spc_om_failures'] . ' failed' );
}
WP_CLI::success( 'All passed' );
