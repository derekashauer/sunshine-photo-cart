<?php
/**
 * Print labs: add-ons that send orders to a print lab (WHCC, Prodigi) share one Print Labs
 * settings tab, with a page for each lab, the way payment methods do.
 *
 * A lab add-on registers itself with the sunshine_print_labs filter:
 *     $labs['whcc'] = array( 'name' => 'WHCC', 'description' => '...' );
 * and supplies its settings fields with the sunshine_options_print_lab_{id} filter.
 *
 * A lab can also let photographers add many products at once from its catalog, on the Add from
 * Print Lab screen (Products > Add from Print Lab). It adds a 'products' key to its registration
 * with the product type the new products get and the callbacks the screen calls:
 *
 *     'products' => array(
 *         'type'         => 'prodigi',
 *         'categories'   => callable(): array of array( 'id', 'name', 'depth' ), or WP_Error.
 *         'search'       => callable( $search ): array of array( 'id', 'name' ) groups, or WP_Error.
 *         'category'     => callable( $category_id ): the same, for one category.
 *         'items'        => callable( $group_id, $group_name ): array(
 *             'name'    => the group's name,
 *             'items'   => array of array( 'id', 'name', 'detail', 'title', 'existing' ),
 *             'choices' => array of array( 'id', 'label', 'values' => array( value => label ) ),
 *         ), or WP_Error.
 *         'costs'        => callable( $group_id, $item_ids, $choices ): array item id => cost
 *                           as a float, or WP_Error for that item. Or WP_Error for all of them.
 *         'product_meta' => callable( $group_id, $item_id, $choices ): the lab's meta for the new
 *                           product (its catalog item, the cost), or WP_Error when it can't be made.
 *     )
 *
 * A group is one catalog product, like Stretched Canvas, and its items are what becomes a Sunshine
 * product each, like each size. Choices are the options every item in the group shares, like the
 * edge wrap, picked once for all of them. 'title' is the product name to suggest, and 'existing' how
 * many products already use the item. 'categories' and 'search' are optional; 'items', 'costs' and
 * 'product_meta' are needed. Error messages are shown to the photographer as they are.
 *
 * @package SunshinePhotoCart
 */

/**
 * The print lab add-ons that are active.
 *
 * @return array Lab id => array( 'name', 'description' ).
 */
function sunshine_get_print_labs() {
	$labs = apply_filters( 'sunshine_print_labs', array() );
	return is_array( $labs ) ? $labs : array();
}

/**
 * Link to the Print Labs settings tab, or to one lab's settings page.
 *
 * @param string $id Lab id, or empty for the list of labs.
 * @return string
 */
function sunshine_get_print_lab_settings_url( $id = '' ) {
	$args = array(
		'page'    => 'sunshine',
		'section' => 'print_labs',
	);
	if ( $id ) {
		$args['print_lab'] = sanitize_key( $id );
	}
	return add_query_arg( $args, admin_url( 'admin.php' ) );
}

/**
 * The print labs that can add products from their catalog.
 *
 * @return array Lab id => the lab's registration.
 */
function sunshine_get_print_labs_with_products() {
	$labs = array();
	foreach ( sunshine_get_print_labs() as $id => $lab ) {
		$products = isset( $lab['products'] ) ? $lab['products'] : array();
		if ( ! is_array( $products ) || empty( $products['type'] ) ) {
			continue;
		}
		$needed = array_intersect_key( $products, array_flip( array( 'items', 'costs', 'product_meta' ) ) );
		if ( 3 === count( array_filter( $needed, 'is_callable' ) ) ) {
			$labs[ $id ] = $lab;
		}
	}
	return $labs;
}

/**
 * Link to the Add from Print Lab screen.
 *
 * @param string $id Lab id, or empty for the first lab.
 * @return string
 */
function sunshine_get_print_lab_products_url( $id = '' ) {
	$args = array(
		'post_type' => 'sunshine-product',
		'page'      => 'sunshine-print-lab-products',
	);
	if ( $id ) {
		$args['print_lab'] = sanitize_key( $id );
	}
	return add_query_arg( $args, admin_url( 'edit.php' ) );
}

/**
 * Make one product from a lab's catalog item, the same as one made on the product screen. Every
 * price level gets the price, so the product can be bought in every gallery.
 *
 * @param string $lab_id The lab.
 * @param array  $args {
 *     @type string $group    The catalog group the item is in.
 *     @type string $item     The catalog item.
 *     @type array  $choices  The group's choices, as id => value.
 *     @type string $name     The product name.
 *     @type string $price    The price, as typed.
 *     @type int    $category Product category ID, or 0 for the default category.
 *     @type bool   $taxable  Whether tax is charged on it.
 * }
 * @return int|WP_Error The new product's ID.
 */
function sunshine_create_print_lab_product( $lab_id, $args ) {

	$labs = sunshine_get_print_labs_with_products();
	if ( ! isset( $labs[ $lab_id ] ) ) {
		return new WP_Error( 'sunshine_print_lab_unknown', __( 'That print lab is not turned on.', 'sunshine-photo-cart' ) );
	}

	$args = wp_parse_args(
		$args,
		array(
			'group'    => '',
			'item'     => '',
			'choices'  => array(),
			'name'     => '',
			'price'    => '',
			'category' => 0,
			'taxable'  => false,
		)
	);

	$name = trim( (string) $args['name'] );
	if ( '' === $name ) {
		return new WP_Error( 'sunshine_print_lab_no_name', __( 'Give this product a name.', 'sunshine-photo-cart' ) );
	}

	$price = '' === trim( (string) $args['price'] ) ? '' : sunshine_sanitize_amount( (string) $args['price'] );
	if ( '' === $price || (float) $price <= 0 ) {
		return new WP_Error( 'sunshine_print_lab_no_price', __( 'Give this product a price.', 'sunshine-photo-cart' ) );
	}

	$products = $labs[ $lab_id ]['products'];
	$meta     = call_user_func( $products['product_meta'], (string) $args['group'], (string) $args['item'], (array) $args['choices'] );
	if ( is_wp_error( $meta ) ) {
		return $meta;
	}

	$prices = array();
	foreach ( (array) sunshine_get_price_levels() as $price_level ) {
		$prices[ $price_level->get_id() ] = $price;
	}

	$meta['type']  = $products['type'];
	$meta['price'] = $prices;
	if ( $args['taxable'] ) {
		$meta['taxable'] = 1;
	}

	$product_id = wp_insert_post(
		array(
			'post_title'     => $name,
			'post_status'    => 'publish',
			'post_type'      => 'sunshine-product',
			'comment_status' => 'closed',
			'meta_input'     => wp_slash( (array) $meta ),
		),
		true
	);
	if ( is_wp_error( $product_id ) ) {
		return $product_id;
	}

	$category = absint( $args['category'] );
	if ( $category && term_exists( $category, 'sunshine-product-category' ) ) {
		wp_set_object_terms( $product_id, $category, 'sunshine-product-category' );
	} else {
		sunshine_product_set_default_category( $product_id );
	}

	SPC()->log( 'Product created from print lab ' . $lab_id . ': ' . $name );

	/**
	 * A product was made from a print lab's catalog.
	 *
	 * @param int    $product_id The new product.
	 * @param string $lab_id     The lab.
	 * @param array  $args       What it was made from.
	 */
	do_action( 'sunshine_print_lab_product_created', $product_id, $lab_id, $args );

	return $product_id;
}
