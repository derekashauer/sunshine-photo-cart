<?php
/**
 * Regenerate tests: every rebuilt size gets a new address.
 *
 * Regenerate (after a watermark change, say) wrote the new files at the same addresses for photos
 * whose files have no random part in their names. Browsers and caches kept showing the old copy at
 * that address, so a few photos kept the old look (issue #85). Now each size gets a new name every
 * time, and the old file is removed.
 *
 * Runs the same code the Regenerate screen and Connect's tool route use (process_batch()).
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/regenerate/run.php
 *
 * Makes three galleries with a small photo it draws itself in each, and deletes them all at the end.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_regen_t'] = array(
	'passes'   => 0,
	'failures' => 0,
);
/**
 * Record one check and print it.
 *
 * @param string $what   What is checked.
 * @param bool   $ok     Whether it passed.
 * @param string $detail What was found, shown on failure.
 */
function spc_regen_check( $what, $ok, $detail = '' ) {
	if ( $ok ) {
		++$GLOBALS['spc_regen_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_regen_t']['failures'];
		WP_CLI::log( "  FAIL  $what" . ( $detail ? " ($detail)" : '' ) );
	}
}

/**
 * A photo's size files, by size name.
 *
 * @param int $image_id Photo.
 * @return string[]
 */
function spc_regen_sizes( $image_id ) {
	$metadata = wp_get_attachment_metadata( $image_id );
	return empty( $metadata['sizes'] ) ? array() : wp_list_pluck( $metadata['sizes'], 'file' );
}

$saved_secure = SPC()->get_option( 'use_secure_file_names' );
SPC()->update_option( 'use_secure_file_names', true );

// One photo named the plain way, one with the random part secure file names add, and one like
// that on a site that turned secure file names off. Each in its own gallery, so Regenerate does
// one photo at a time.
$photos = array(
	'plain name'            => 'spc-regen-plain.jpg',
	'random name'           => 'spc-regen-random-' . wp_generate_password( 24, false ) . '.jpg',
	'secure file names off' => 'spc-regen-off-' . wp_generate_password( 24, false ) . '.jpg',
);
$made   = array();
add_filter( 'big_image_size_threshold', '__return_false', 999 );
add_filter( 'intermediate_image_sizes', 'sunshine_upload_image_sizes', 99999 );
foreach ( $photos as $label => $name ) {
	$gallery_id = wp_insert_post(
		array(
			'post_type'   => 'sunshine-gallery',
			'post_title'  => "Regenerate test: $label",
			'post_status' => 'publish',
		)
	);
	$dir        = trailingslashit( wp_get_upload_dir()['basedir'] ) . 'sunshine/' . $gallery_id;
	wp_mkdir_p( $dir );
	$canvas = imagecreatetruecolor( 1200, 800 );
	imagefill( $canvas, 0, 0, imagecolorallocate( $canvas, 200, 180, 160 ) );
	imagejpeg( $canvas, "$dir/$name", 80 );
	imagedestroy( $canvas );
	$image_id = wp_insert_attachment(
		array(
			'post_title'     => $label,
			'post_mime_type' => 'image/jpeg',
			'post_status'    => 'inherit',
		),
		"$dir/$name",
		$gallery_id
	);
	wp_update_attachment_metadata( $image_id, wp_generate_attachment_metadata( $image_id, "$dir/$name" ) );
	sunshine_get_gallery( $gallery_id )->add_image_id( $image_id );
	$made[ $label ] = array( $gallery_id, $image_id, $dir );
}
remove_filter( 'big_image_size_threshold', '__return_false', 999 );
remove_filter( 'intermediate_image_sizes', 'sunshine_upload_image_sizes', 99999 );

$tool = new SPC_Tool_Regenerate();
foreach ( $made as $label => list( $gallery_id, $image_id, $dir ) ) {
	WP_CLI::log( "$label photo" );
	SPC()->update_option( 'use_secure_file_names', 'secure file names off' !== $label );
	$original = get_attached_file( $image_id );
	$seen     = spc_regen_sizes( $image_id );
	$before   = $seen;
	spc_regen_check( 'has sizes to start with', count( $before ) > 0 );

	for ( $round = 1; $round <= 2; $round++ ) {
		$result = $tool->process_batch( 50, array( 'gallery_id' => $gallery_id ) );
		spc_regen_check( "round $round: Regenerate reports no errors", empty( $result['errors'] ), wp_json_encode( $result['errors'] ) );
		$after = spc_regen_sizes( $image_id );
		spc_regen_check( "round $round: same sizes as before", array_keys( $before ) === array_keys( $after ), implode( ',', array_keys( $after ) ) );
		foreach ( $after as $size => $file ) {
			spc_regen_check( "round $round: $size has a name it never had", ! in_array( $file, $seen, true ), $file );
			spc_regen_check( "round $round: $size file is there", file_exists( "$dir/$file" ), $file );
		}
		foreach ( array_diff( $before, $after ) as $old ) {
			spc_regen_check( "round $round: old file $old is removed", ! file_exists( "$dir/$old" ) );
		}
		spc_regen_check( "round $round: original keeps its name", get_attached_file( $image_id ) === $original && file_exists( $original ) );
		$seen   = array_merge( $seen, array_values( $after ) );
		$before = $after;
	}
}

// A photo that shares its file with another one, like a WPML translation, keeps its size names:
// the other photo's details point to them too.
list( $gallery_id, $image_id, $dir ) = $made['plain name'];
SPC()->update_option( 'use_secure_file_names', true );
$copy_id = wp_insert_attachment(
	array(
		'post_title'     => 'translation',
		'post_mime_type' => 'image/jpeg',
		'post_status'    => 'inherit',
	),
	get_attached_file( $image_id )
);
WP_CLI::log( 'photo sharing its file with another' );
$tool->process_batch( 50, array( 'gallery_id' => $gallery_id ) );
$before = spc_regen_sizes( $image_id );
wp_update_attachment_metadata( $copy_id, wp_get_attachment_metadata( $image_id ) );
$tool->process_batch( 50, array( 'gallery_id' => $gallery_id ) );
foreach ( spc_regen_sizes( $copy_id ) as $size => $file ) {
	spc_regen_check( "$size keeps its name", $before[ $size ] === spc_regen_sizes( $image_id )[ $size ], spc_regen_sizes( $image_id )[ $size ] );
	spc_regen_check( "$size file is there for the other photo", file_exists( "$dir/$file" ), $file );
}
wp_delete_post( $copy_id, true );

// The translation is made after Regenerate gave the sizes random names, so its details hold those
// names. Regenerating the photo again must not delete them. (The photo above lost its file when its
// copy was deleted, so this uses another one.)
WP_CLI::log( 'translation made after a Regenerate' );
list( $gallery_id, $image_id, $dir ) = $made['secure file names off'];
SPC()->update_option( 'use_secure_file_names', false );
$tool->process_batch( 50, array( 'gallery_id' => $gallery_id ) );
$copy_id = wp_insert_attachment(
	array(
		'post_title'     => 'later translation',
		'post_mime_type' => 'image/jpeg',
		'post_status'    => 'inherit',
	),
	get_attached_file( $image_id )
);
wp_update_attachment_metadata( $copy_id, wp_get_attachment_metadata( $image_id ) );
$tool->process_batch( 50, array( 'gallery_id' => $gallery_id ) );
foreach ( spc_regen_sizes( $copy_id ) as $size => $file ) {
	spc_regen_check( "$size file is still there for the translation", file_exists( "$dir/$file" ), $file );
}
// Without its files, so the photo's own file stays.
delete_post_meta( $copy_id, '_wp_attached_file' );
delete_post_meta( $copy_id, '_wp_attachment_metadata' );
wp_delete_post( $copy_id, true );

// Clean up.
foreach ( $made as list( $gallery_id, $image_id, $dir ) ) {
	wp_delete_attachment( $image_id, true );
	wp_delete_post( $gallery_id, true );
	@rmdir( $dir );
}
SPC()->update_option( 'use_secure_file_names', $saved_secure );

$t = $GLOBALS['spc_regen_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
