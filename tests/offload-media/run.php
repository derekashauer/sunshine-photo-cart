<?php
/**
 * WP Offload Media only gets a gallery photo's finished files.
 *
 * It sends a photo the moment WordPress saves its sizes. That was before Sunshine gave the sizes
 * their own random names and before the watermark. The bucket had pictures without a watermark,
 * and taking "-400x400" off a picture's address gave the original. Every way a photo gets its sizes
 * (upload, background processing, Regenerate Images) has to send it once, when it's done.
 *
 * WP Offload Media itself is played by a few lines below: it listens to the same filter, asks the
 * same "cancel?" question, and takes the files as they are at that moment. Nothing is uploaded, and
 * taking old copies out of the bucket is not covered here.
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

$GLOBALS['spc_om_sent']     = array();
$GLOBALS['spc_om_failures'] = 0;
add_filter(
	'wp_update_attachment_metadata',
	function ( $data, $attachment_id ) {
		if ( ! apply_filters( 'as3cf_pre_update_attachment_metadata', false, $data, $attachment_id, null ) ) {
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
		WP_CLI::log( ( $ok ? '  ok    ' : '  FAIL  ' ) . $how . ': ' . $what );
		$GLOBALS['spc_om_failures'] += $ok ? 0 : 1;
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

require_once SUNSHINE_PHOTO_CART_PATH . 'includes/admin/tools/regenerate.php';
$regenerate = new ReflectionMethod( 'SPC_Tool_Regenerate', 'regenerate_one' );
$regenerate->setAccessible( true );
$regenerate->invoke( new SPC_Tool_Regenerate(), $photo_id );
spc_om_check( 'Regenerate Images', $photo_id );

// A photo Sunshine isn't working on is none of its business.
wp_update_attachment_metadata( $photo_id, wp_get_attachment_metadata( $photo_id ) );
$ok = 1 === count( $GLOBALS['spc_om_sent'] );
WP_CLI::log( ( $ok ? '  ok    ' : '  FAIL  ' ) . 'A photo saved later by something else is sent as usual' );
$GLOBALS['spc_om_failures'] += $ok ? 0 : 1;

wp_delete_attachment( $photo_id, true );
wp_delete_post( $gallery_id, true );
array_map( 'unlink', glob( $folder . '/offload-test*' ) );
@rmdir( $folder );

if ( $GLOBALS['spc_om_failures'] ) {
	WP_CLI::error( $GLOBALS['spc_om_failures'] . ' failed' );
}
WP_CLI::success( 'All passed' );
