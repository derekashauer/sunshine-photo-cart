<?php
add_action( 'sunshine_modal_display_share', 'sunshine_modal_display_share' );
function sunshine_modal_display_share() {

	// The whole gallery: the Share button in the gallery header.
	if ( ! empty( $_POST['galleryId'] ) ) {
		$gallery = sunshine_get_gallery( intval( $_POST['galleryId'] ) );
		if ( empty( $gallery ) || empty( $gallery->get_id() ) ) {
			wp_send_json_error( __( 'Not a valid gallery ID', 'sunshine-photo-cart' ) );
		}
		if ( ! $gallery->can_access() ) {
			wp_send_json_error( array( 'reason' => __( 'Access denied', 'sunshine-photo-cart' ) ) );
		}
		if ( ! SPC()->get_option( 'allow_gallery_sharing' ) || ! $gallery->allow_gallery_sharing() ) {
			wp_send_json_error( array( 'reason' => __( 'Sharing is not allowed for this gallery', 'sunshine-photo-cart' ) ) );
		}
		$args = array(
			'url'   => $gallery->get_permalink(),
			'name'  => $gallery->get_name(),
			'media' => $gallery->get_featured_image_url( 'sunshine-large' ),
		);
		wp_send_json_success( array( 'html' => sunshine_get_template_html( 'image/share', $args ) ) );
	}

	if ( empty( $_POST['imageId'] ) ) {
		wp_send_json_error( __( 'No image ID provided', 'sunshine-photo-cart' ) );
	}

	$image = sunshine_get_image( intval( $_POST['imageId'] ) );
	if ( empty( $image->get_id() ) ) {
		wp_send_json_error( __( 'Not a valid image ID', 'sunshine-photo-cart' ) );
	}

	// Verify user has access to the image's gallery.
	if ( ! $image->can_access() ) {
		wp_send_json_error( array( 'reason' => __( 'Access denied', 'sunshine-photo-cart' ) ) );
	}

	if ( ! $image->allow_image_sharing() ) {
		wp_send_json_error( array( 'reason' => __( 'Sharing is not allowed for this image', 'sunshine-photo-cart' ) ) );
	}

	do_action( 'sunshine_image_share', $image );

	$args   = array(
		'image' => $image,
		'url'   => $image->get_permalink(),
		'name'  => $image->get_name(),
		'media' => $image->get_image_url( 'sunshine-large' ),
	);
	$result = array( 'html' => sunshine_get_template_html( 'image/share', $args ) );
	wp_send_json_success( $result );

}
