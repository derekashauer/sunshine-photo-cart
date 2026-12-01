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
 *         'pricing'      => 'price' (the default) or 'markup'.
 *         'item_label'   => what an item is, for the list's heading, when it isn't a size (the
 *                           default), like 'Product'.
 *         'groups'       => callable(): every group, listed when the screen opens, or WP_Error.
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
 *         'product_meta' => callable( $group_id, $item_id, $choices, $amount ): the lab's meta for
 *                           the new product (its catalog item, the cost), or WP_Error when it
 *                           can't be made. $amount is the price, or the markup percent.
 *     )
 *
 * A group is one catalog product, like Stretched Canvas, and its items are what becomes a Sunshine
 * product each, like each size. Choices are the options every item in the group shares, like the
 * edge wrap, picked once for all of them. 'title' is the product name to suggest, and 'existing' how
 * many products already use the item. 'items' and 'product_meta' are needed, and 'costs' too for
 * 'price' pricing. 'groups', 'search' and 'categories' with 'category' are optional, but a lab needs
 * at least one of them to reach a group. Error messages are shown to the photographer as they are.
 *
 * Pricing: with 'price', each product gets a price, worked out from the lab's cost. With 'markup',
 * the customer pays the lab's price for what they pick plus a percent (WHCC, where the size is
 * picked in WHCC's editor): the screen asks for the percent instead, there's no cost column, and
 * the lab saves the markup itself from $amount. The product's price is 0 on every level then.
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
		$needed = array( 'items', 'product_meta' );
		if ( 'markup' !== sunshine_get_print_lab_pricing( $lab ) ) {
			$needed[] = 'costs';
		}
		// A way to reach a group: the full list, a search, or categories to browse.
		$can_find = ( isset( $products['groups'] ) && is_callable( $products['groups'] ) )
			|| ( isset( $products['search'] ) && is_callable( $products['search'] ) )
			|| ( isset( $products['categories'], $products['category'] ) && is_callable( $products['categories'] ) && is_callable( $products['category'] ) );
		if ( $can_find && count( array_filter( array_intersect_key( $products, array_flip( $needed ) ), 'is_callable' ) ) === count( $needed ) ) {
			$labs[ $id ] = $lab;
		}
	}
	return $labs;
}

/**
 * How a lab's products are priced on the Add from Print Lab screen.
 *
 * @param array $lab The lab's registration.
 * @return string price or markup.
 */
function sunshine_get_print_lab_pricing( $lab ) {
	return ( isset( $lab['products']['pricing'] ) && 'markup' === $lab['products']['pricing'] ) ? 'markup' : 'price';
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
 *     @type string $price    The price, or the markup percent, as typed.
 *     @type int    $category     Product category ID, or 0 for the default category.
 *     @type string $new_category Name of a category to put it in, made when it doesn't exist yet.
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
			'group'        => '',
			'item'         => '',
			'choices'      => array(),
			'name'         => '',
			'price'        => '',
			'category'     => 0,
			'new_category' => '',
			'taxable'      => false,
		)
	);

	$name = trim( (string) $args['name'] );
	if ( '' === $name ) {
		return new WP_Error( 'sunshine_print_lab_no_name', __( 'Give this product a name.', 'sunshine-photo-cart' ) );
	}

	$markup = 'markup' === sunshine_get_print_lab_pricing( $labs[ $lab_id ] );
	$amount = '' === trim( (string) $args['price'] ) ? '' : sunshine_sanitize_amount( (string) $args['price'] );
	if ( $markup && ( '' === $amount || (float) $amount < 0 ) ) {
		return new WP_Error( 'sunshine_print_lab_no_markup', __( 'Give this product a markup.', 'sunshine-photo-cart' ) );
	}
	if ( ! $markup && ( '' === $amount || (float) $amount <= 0 ) ) {
		return new WP_Error( 'sunshine_print_lab_no_price', __( 'Give this product a price.', 'sunshine-photo-cart' ) );
	}

	$products = $labs[ $lab_id ]['products'];
	$meta     = call_user_func( $products['product_meta'], (string) $args['group'], (string) $args['item'], (array) $args['choices'], $amount );
	if ( is_wp_error( $meta ) ) {
		return $meta;
	}

	// A markup product's price comes from the lab, so its own price is 0, which still lets it be
	// bought on every level.
	$prices = array();
	foreach ( (array) sunshine_get_price_levels() as $price_level ) {
		$prices[ $price_level->get_id() ] = $markup ? '0' : $amount;
	}

	$meta['type']  = $products['type'];
	$meta['price'] = $prices;
	if ( $args['taxable'] ) {
		$meta['taxable'] = 1;
	}

	// A new category is made only now, once the lab has said the product can be made, so a refused
	// product never leaves an empty one. Two requests for the same new name share one category.
	$category = absint( $args['category'] );
	$new_name = trim( (string) $args['new_category'] );
	if ( '' !== $new_name ) {
		// By name only: term_exists() also matches a slug, which would put "Wall Art" into an
		// existing "Canvas & Wall Art" whose slug is wall-art.
		$term = get_term_by( 'name', $new_name, 'sunshine-product-category' );
		$term = $term ? array( 'term_id' => $term->term_id ) : false;
		if ( ! $term ) {
			$term = wp_insert_term( $new_name, 'sunshine-product-category' );
			if ( is_wp_error( $term ) && 'term_exists' === $term->get_error_code() ) {
				$term = array( 'term_id' => $term->get_error_data() );
			}
		}
		// Filed somewhere the photographer didn't ask for would go unnoticed, so stop instead.
		if ( is_wp_error( $term ) ) {
			/* translators: %s: why WordPress could not make the category */
			return new WP_Error( 'sunshine_print_lab_no_category', sprintf( __( 'The new category could not be made: %s', 'sunshine-photo-cart' ), $term->get_error_message() ) );
		}
		$category = absint( $term['term_id'] );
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
