<?php
add_action( 'sunshine_modal_display_store_product', 'sunshine_modal_display_store_product' );
function sunshine_modal_display_store_product() {

	if ( empty( $_POST['galleryId'] ) || empty( $_POST['productId'] ) ) {
		wp_send_json_error();
	}

	$gallery = sunshine_get_gallery( intval( $_POST['galleryId'] ) );
	if ( empty( $gallery->get_id() ) || ! $gallery->can_access() ) {
		wp_send_json_error( array( 'reason' => __( 'Access denied', 'sunshine-photo-cart' ) ) );
	}

	$product = sunshine_get_product( intval( $_POST['productId'] ), $gallery->get_price_level() );
	if ( ! $product->exists() || ! $product->is_published() ) {
		wp_send_json_error();
	}

	$image_count = '';
	if ( 'multi-image' == $product->get_type() ) {
		$image_count = $product->get_meta_value( 'image_count' );
	}

	$result = array(
		'html' => sunshine_get_template_html(
			'store/product-details',
			array(
				'gallery'     => $gallery,
				'product'     => $product,
				'image_count' => $image_count,
				'key'         => uniqid(),
			),
		),
	);
	wp_send_json_success( $result );

}

function sunshine_get_sources( $product, $gallery ) {

	// Gallery sources
	$sources          = array();
	$source_galleries = array();

	$allowed_sources = $product->get_meta_value( 'allowed_sources' );
	if ( ! empty( $allowed_sources ) && is_array( $allowed_sources ) && ! in_array( 'any', $allowed_sources ) ) {

		// Same gallery the current image is in.
		if ( in_array( 'current', $allowed_sources ) ) {
			$source_galleries[ $gallery->get_id() ] = $gallery;
		}

		// Same gallery the current image is in.
		if ( in_array( 'siblings', $allowed_sources ) ) {
			$galleries        = sunshine_get_galleries( array( 'post_parent' => $gallery->get_parent_gallery_id() ) );
			$source_galleries = array_merge( $source_galleries, $galleries );
		}

		// The "ancestors" key is historical — the option's UI label is
		// "Sub galleries of the current gallery" and returns the current
		// gallery's descendants. Key left unchanged to preserve saved meta.
		if ( in_array( 'ancestors', $allowed_sources ) ) {
			$descendant_ids   = sunshine_get_gallery_descendant_ids( $gallery->get_id() );
			if ( ! empty( $descendant_ids ) ) {
				$galleries        = sunshine_get_galleries( array( 'post__in' => $descendant_ids ) );
				$source_galleries = array_merge( $source_galleries, $galleries );
			}
		}

		if ( in_array( 'top_level', $allowed_sources ) ) {
			$ancestor_ids   = get_post_ancestors( $gallery->get_id() );
			$root_id        = ! empty( $ancestor_ids ) ? end( $ancestor_ids ) : $gallery->get_id();
			$descendant_ids = sunshine_get_gallery_descendant_ids( $root_id );
			$descendant_ids[] = $root_id;
			$galleries        = sunshine_get_galleries( array( 'post__in' => $descendant_ids ) );
			$source_galleries = array_merge( $source_galleries, $galleries );
		}
	} else {
		// Fallback to all accessible galleries if nothing is selected. Look up
		// visible IDs first so a site with many galleries doesn't load them all.
		$result           = sunshine_get_galleries_paginated( array( 'meta_query' => array() ) );
		$source_galleries = $result['galleries'];
	}

	if ( ! array_key_exists( $gallery->get_id(), $source_galleries ) ) {
		$source_galleries[] = $gallery;
	}

	$source_galleries = apply_filters( 'sunshine_product_sources', $source_galleries, $product, $gallery );

	return $source_galleries;

}

/**
 * The photos a customer picked that can go in the cart: for sale, and for a multi-image product or
 * package also from a gallery it allows or from their favorites, the same ones the picker offers.
 * A photo picked more than once stays in that many times.
 *
 * @param int[] $image_ids  Picked photos.
 * @param int   $product_id The multi-image product or package they are for.
 * @param int   $gallery_id The gallery that product was added from.
 * @return int[]
 */
function sunshine_get_selectable_image_ids( $image_ids, $product_id = 0, $gallery_id = 0 ) {

	$product         = sunshine_get_product( $product_id );
	$allowed_sources = $product->get_meta_value( 'allowed_sources' );
	$any_source      = empty( $allowed_sources ) || ! is_array( $allowed_sources ) || in_array( 'any', $allowed_sources, true );
	$source_ids      = array();
	if ( ! $any_source && $gallery_id ) {
		foreach ( sunshine_get_sources( $product, sunshine_get_gallery( $gallery_id ) ) as $source ) {
			$source_ids[] = intval( $source->get_id() );
		}
	}

	$selectable = array();
	foreach ( array_unique( $image_ids ) as $image_id ) {
		$image = sunshine_get_image( $image_id );
		if ( $image->can_access() && $image->can_purchase() && ( $any_source || in_array( intval( $image->get_gallery_id() ), $source_ids, true ) || $image->is_favorite() ) ) {
			$selectable[] = $image_id;
		}
	}

	return array_values( array_intersect( $image_ids, $selectable ) );
}

function sunshine_source_dropdown_options( $galleries, $selected = '', $parent_id = 0, $level = 0 ) {
	$indent = str_repeat( '--', $level );
	foreach ( $galleries as $gallery ) {
		if ( $parent_id == $gallery->get_parent_gallery_id() && ( $gallery->has_images() || $gallery->has_children_galleries() ) ) {
			echo '<option value="' . esc_attr( $gallery->get_id() ) . '" ' . selected( $selected, $gallery->get_id(), false ) . '>' . esc_html( $indent . $gallery->get_name() . ' (' . $gallery->get_image_count() . ')' ) . '</option>';
			sunshine_source_dropdown_options( $galleries, $selected, $gallery->get_id(), $level + 1 );
		}
	}
}


/*
Show image select
*/
add_action( 'wp_ajax_nopriv_sunshine_multi_image_select_images', 'sunshine_multi_image_select_images' );
add_action( 'wp_ajax_sunshine_multi_image_select_images', 'sunshine_multi_image_select_images' );
function sunshine_multi_image_select_images() {

	check_ajax_referer( 'sunshinephotocart', 'security' );

	if ( empty( $_POST['gallery_id'] ) || empty( $_POST['product_id'] ) ) {
		wp_send_json_error();
	}

	$product = sunshine_get_product( intval( $_POST['product_id'] ) );
	if ( empty( $product ) ) {
		wp_send_json_error();
	}

	if ( ! empty( $_POST['source_product_id'] ) ) {
		$source_product = sunshine_get_product( intval( $_POST['source_product_id'] ) );
	}

	if ( empty( $_POST['image_count'] ) ) {
		$image_count = $product->get_meta_value( 'image_count' );
	} else {
		$image_count = intval( $_POST['image_count'] );
	}

	$gallery = sunshine_get_gallery( intval( $_POST['gallery_id'] ) );
	if ( empty( $gallery ) ) {
		wp_send_json_error();
	}

	if ( ! $gallery->can_access() ) {
		wp_send_json_error( array( 'reason' => __( 'Access denied', 'sunshine-photo-cart' ) ) );
	}

	$value_target    = ( ! empty( $_POST['value_target'] ) ) ? sanitize_text_field( $_POST['value_target'] ) : '';
	$selected_target = ( ! empty( $_POST['selected_target'] ) ) ? sanitize_text_field( $_POST['selected_target'] ) : '';
	$id              = ( ! empty( $_POST['id'] ) ) ? sanitize_text_field( $_POST['id'] ) : '';
	$ref             = ( ! empty( $_POST['ref'] ) ) ? sanitize_text_field( $_POST['ref'] ) : 'store-images';
	$key             = ( isset( $_POST['key'] ) ) ? sanitize_text_field( $_POST['key'] ) : '0';
	$selected        = ( isset( $_POST['selected'] ) ) ? sanitize_text_field( $_POST['selected'] ) : '';
	$default_source  = ( ! empty( $_POST['default_source'] ) ) ? sanitize_key( $_POST['default_source'] ) : '';

	$sources = sunshine_get_sources( ( ! empty( $source_product ) ) ? $source_product : $product, $gallery );

	$args = array(
		'sources'         => $sources,
		'image_count'     => $image_count,
		'value_target'    => $value_target,
		'selected_target' => $selected_target,
		'product'         => $product,
		'gallery'         => $gallery,
		'id'              => $id,
		'ref'             => $ref,
		'key'             => $key,
		'selected'        => ( ! empty( $selected ) ) ? explode( ',', $selected ) : array(),
		'default_source'  => $default_source,
	);

	do_action( 'sunshine_before_multi_image_select_images', $product, $gallery );

	$result = array(
		'html' => sunshine_get_template_html(
			'multi-image-select/select-images',
			$args,
		),
	);
	wp_send_json_success( $result );

}

add_action( 'wp_ajax_nopriv_sunshine_multi_image_select_gallery_images', 'sunshine_multi_image_select_gallery_images' );
add_action( 'wp_ajax_sunshine_multi_image_select_gallery_images', 'sunshine_multi_image_select_gallery_images' );
function sunshine_multi_image_select_gallery_images() {

	check_ajax_referer( 'sunshinephotocart', 'security' );

	if ( empty( $_POST['gallery_id'] ) ) {
		wp_send_json_error();
	}

	$args = array();

	$gallery_id      = intval( $_POST['gallery_id'] );
	$args['gallery'] = sunshine_get_gallery( $gallery_id );

	if ( empty( $args['gallery'] ) || ! $args['gallery']->can_access() ) {
		wp_send_json_error( array( 'reason' => __( 'Access denied', 'sunshine-photo-cart' ) ) );
	}

	$args['selected'] = SPC()->session->get( 'selected' );
	if ( ! empty( $_POST['selected'] ) ) {
		$args['selected'] = array_map( 'intval', $_POST['selected'] );
	}
	if ( empty( $args['selected'] ) ) {
		$args['selected'] = array();
	}

	$args['product'] = '';
	if ( ! empty( $_POST['product_id'] ) ) {
		$product_id      = intval( $_POST['product_id'] );
		$args['product'] = sunshine_get_product( $product_id );
	}

	$args['image_count'] = 25;
	if ( ! empty( $_POST['image_count'] ) ) {
		$args['image_count'] = intval( $_POST['image_count'] );
	}

	$args['id'] = ( ! empty( $_POST['id'] ) ) ? sanitize_text_field( $_POST['id'] ) : '';

	do_action( 'sunshine_before_multi_image_select_images', $args['product'], $args['gallery'] );

	$html = sunshine_get_template_html( 'multi-image-select/gallery-list', $args );
	wp_send_json_success( array( 'html' => $html ) );

}

add_action( 'wp_ajax_sunshine_multi_image_select_images_item', 'sunshine_multi_image_select_images_item' );
add_action( 'wp_ajax_nopriv_sunshine_multi_image_select_images_item', 'sunshine_multi_image_select_images_item' );
function sunshine_multi_image_select_images_item() {

	check_ajax_referer( 'sunshinephotocart', 'security' );

	$hash      = ( ! empty( $_POST['ref'] ) ) ? sanitize_text_field( $_POST['ref'] ) : '';
	$key       = ( isset( $_POST['key'] ) ) ? sanitize_text_field( $_POST['key'] ) : '';
	$image_ids = ( ! empty( $_POST['selected_image_ids'] ) ) ? array_map( 'intval', (array) $_POST['selected_image_ids'] ) : array();

	// Only photos the picker offers may be saved to a cart item. In the store there is no cart item yet,
	// and SPC_Cart::add_item() checks which galleries the photos are from.
	$item        = SPC()->cart->get_item_by_hash( $hash );
	$allowed_ids = sunshine_get_selectable_image_ids( $image_ids, $item['product_id'] ?? 0, $item['gallery_id'] ?? 0 );
	$image_data  = array();
	foreach ( $allowed_ids as $image_id ) {
		$image        = sunshine_get_image( $image_id );
		$image_data[] = array(
			'id'  => $image->get_id(),
			'url' => $image->get_image_url(),
		);
	}

	do_action( 'sunshine_multi_image_select_images_item', $allowed_ids, $hash, $key );
	wp_send_json_success( $image_data );

}
