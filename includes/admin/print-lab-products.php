<?php
/**
 * Add from Print Lab: pick many products from a print lab's catalog on one screen, check the ones
 * to sell, set their prices with one rule, and make them all at once. Each lab supplies its catalog
 * through its registration (see includes/functions/print-labs.php); this screen is the same for
 * every lab.
 *
 * @package SunshinePhotoCart
 */

add_action( 'admin_menu', 'sunshine_print_lab_products_menu' );
/**
 * Add the screen under Products when a lab can use it.
 */
function sunshine_print_lab_products_menu() {
	if ( empty( sunshine_get_print_labs_with_products() ) ) {
		return;
	}
	add_submenu_page(
		'edit.php?post_type=sunshine-product',
		__( 'Add from Print Lab', 'sunshine-photo-cart' ),
		__( 'Add from Print Lab', 'sunshine-photo-cart' ),
		'sunshine_manage_options',
		'sunshine-print-lab-products',
		'sunshine_print_lab_products_page'
	);
}

add_action( 'admin_head-edit.php', 'sunshine_print_lab_products_list_link' );
/**
 * A button next to Add New on the product list, the way Add New is shown.
 */
function sunshine_print_lab_products_list_link() {
	$screen = get_current_screen();
	if ( ! $screen || 'edit-sunshine-product' !== $screen->id || empty( sunshine_get_print_labs_with_products() ) || ! current_user_can( 'sunshine_manage_options' ) ) {
		return;
	}
	$link = '<a href="' . esc_url( sunshine_get_print_lab_products_url() ) . '" class="page-title-action">' . esc_html__( 'Add from Print Lab', 'sunshine-photo-cart' ) . '</a>';
	?>
	<script>
	jQuery( function( $ ) {
		$( '.wrap .wp-header-end' ).first().before( <?php echo wp_json_encode( $link ); ?> );
	} );
	</script>
	<?php
}

/**
 * The lab the screen is showing: the one asked for, or the first.
 *
 * @return string Lab id, or empty when no lab can add products.
 */
function sunshine_print_lab_products_current_lab() {
	$labs = sunshine_get_print_labs_with_products();
	$lab  = isset( $_GET['print_lab'] ) ? sanitize_key( $_GET['print_lab'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks which lab to show.
	if ( isset( $labs[ $lab ] ) ) {
		return $lab;
	}
	return (string) key( $labs );
}

add_action( 'admin_enqueue_scripts', 'sunshine_print_lab_products_scripts' );
/**
 * The screen's style, script and the words it shows.
 *
 * @param string $hook The admin page.
 */
function sunshine_print_lab_products_scripts( $hook ) {
	if ( 'sunshine-product_page_sunshine-print-lab-products' !== $hook ) {
		return;
	}

	$lab_id = sunshine_print_lab_products_current_lab();
	$labs   = sunshine_get_print_labs_with_products();
	if ( '' === $lab_id ) {
		return;
	}
	$products = $labs[ $lab_id ]['products'];
	$sizes    = empty( $products['item_label'] );

	wp_enqueue_style( 'sunshine-print-lab-products', SUNSHINE_PHOTO_CART_URL . 'assets/css/admin-print-lab-products.css', array( 'sunshine-admin' ), SUNSHINE_PHOTO_CART_VERSION );
	wp_enqueue_script( 'sunshine-print-lab-products', SUNSHINE_PHOTO_CART_URL . 'assets/js/admin-print-lab-products.js', array( 'jquery' ), SUNSHINE_PHOTO_CART_VERSION, true );
	wp_localize_script(
		'sunshine-print-lab-products',
		'sunshine_print_lab_products',
		array(
			'lab'          => $lab_id,
			'security'     => wp_create_nonce( 'sunshine_print_lab_products' ),
			'has_search'   => isset( $products['search'] ) && is_callable( $products['search'] ),
			'has_category' => isset( $products['categories'], $products['category'] ) && is_callable( $products['categories'] ) && is_callable( $products['category'] ),
			'has_groups'   => isset( $products['groups'] ) && is_callable( $products['groups'] ),
			'pricing'      => sunshine_get_print_lab_pricing( $labs[ $lab_id ] ),
			'decimals'     => (int) apply_filters( 'sunshine_format_amount_decimals', 2, 0 ),
			'decimal'      => (string) SPC()->get_option( 'currency_decimal_separator' ),
			'money'        => html_entity_decode( wp_strip_all_tags( sunshine_currency_filter( '%s' ) ), ENT_QUOTES, 'UTF-8' ),
			'products_url' => admin_url( 'edit.php?post_type=sunshine-product' ),
			'strings'      => array(
				'loading'            => __( 'Loading...', 'sunshine-photo-cart' ),
				'request_failed'     => __( 'That request failed. Please try again.', 'sunshine-photo-cart' ),
				'search_empty'       => __( 'Type what you are looking for first.', 'sunshine-photo-cart' ),
				'no_results'         => __( 'Nothing found. Try another word or pick a category.', 'sunshine-photo-cart' ),
				'nothing_listed'     => __( 'This lab has nothing that can be added here yet.', 'sunshine-photo-cart' ),
				'no_items'           => __( 'This product has nothing that can be added here.', 'sunshine-photo-cart' ),
				'no_match'           => __( 'Nothing matches that.', 'sunshine-photo-cart' ),
				'choose'             => __( 'Choose...', 'sunshine-photo-cart' ),
				/* translators: %s: a product's name, such as Stretched canvas */
				'pick_options'       => __( 'Choose the options for %s', 'sunshine-photo-cart' ),
				/* translators: %d: number of rows checked in one product */
				'group_checked'      => __( '%d checked', 'sunshine-photo-cart' ),
				'check_all'          => __( 'Check all', 'sunshine-photo-cart' ),
				'check_shown'        => __( 'Check all shown', 'sunshine-photo-cart' ),
				'uncheck_all'        => __( 'Uncheck all', 'sunshine-photo-cart' ),
				'uncheck_shown'      => __( 'Uncheck all shown', 'sunshine-photo-cart' ),
				/* translators: %d: number of products that can be checked */
				'check_everything'   => __( 'Check all %d', 'sunshine-photo-cart' ),
				'uncheck_everything' => __( 'Uncheck all', 'sunshine-photo-cart' ),
				'filter_first'       => __( 'Too many to check at once. Find the sizes first.', 'sunshine-photo-cart' ),
				'options_note'       => $sizes ? __( 'These go on every size you check here.', 'sunshine-photo-cart' ) : __( 'These go on every product you check here.', 'sunshine-photo-cart' ),
				'waiting_cost'       => __( 'Getting costs...', 'sunshine-photo-cart' ),
				'none_checked'       => $sizes ? __( 'Check the sizes you want to sell.', 'sunshine-photo-cart' ) : __( 'Check the products you want to sell.', 'sunshine-photo-cart' ),
				'needs_price'        => __( 'Every checked row needs a name and a price.', 'sunshine-photo-cart' ),
				'needs_markup'       => __( 'Every checked row needs a name and a markup.', 'sunshine-photo-cart' ),
				'needs_category'     => __( 'Type a name for the new category.', 'sunshine-photo-cart' ),
				/* translators: %1$s: an example cost, %2$s: the price it would sell for */
				'example'            => __( 'Example: a %1$s cost sells for %2$s.', 'sunshine-photo-cart' ),
				/* translators: %1$d: products made so far, %2$d: products to make */
				'progress'           => __( 'Adding %1$d of %2$d...', 'sunshine-photo-cart' ),
				'added'              => __( 'Added', 'sunshine-photo-cart' ),
				'edit'               => __( 'Edit product', 'sunshine-photo-cart' ),
				/* translators: %d: products added */
				'all_added'          => __( 'Products added: %d', 'sunshine-photo-cart' ),
				'done'               => __( 'See your products', 'sunshine-photo-cart' ),
				/* translators: %1$d: products added, %2$d: products that could not be added */
				'some_failed'        => __( '%1$d added, %2$d could not be added. Their rows say why.', 'sunshine-photo-cart' ),
			),
		)
	);
}

/**
 * The screen.
 */
function sunshine_print_lab_products_page() {

	if ( ! current_user_can( 'sunshine_manage_options' ) ) {
		return;
	}

	$labs   = sunshine_get_print_labs_with_products();
	$lab_id = sunshine_print_lab_products_current_lab();
	if ( '' === $lab_id ) {
		return;
	}
	$lab          = $labs[ $lab_id ];
	$products     = $lab['products'];
	$lab_name     = ! empty( $lab['name'] ) ? $lab['name'] : $lab_id;
	$categories   = sunshine_get_product_categories();
	$default      = sunshine_get_default_product_category();
	$price_levels = sunshine_get_price_levels();
	$pricing      = sunshine_get_print_lab_pricing( $lab );
	$sizes        = empty( $products['item_label'] );
	$item_label   = $sizes ? __( 'Size', 'sunshine-photo-cart' ) : $products['item_label'];
	$has_search   = isset( $products['search'] ) && is_callable( $products['search'] );
	$has_category = isset( $products['categories'], $products['category'] ) && is_callable( $products['categories'] ) && is_callable( $products['category'] );
	?>
	<div class="wrap" id="sunshine-plp">
		<h1 class="wp-heading-inline">
			<?php
			/* translators: %s: print lab name, such as Prodigi */
			echo esc_html( sprintf( __( 'Add Products from %s', 'sunshine-photo-cart' ), $lab_name ) );
			?>
		</h1>
		<hr class="wp-header-end" />
		<p class="sunshine-plp-intro">
			<?php
			/* translators: %s: print lab name, such as Prodigi */
			echo esc_html( sprintf( __( 'Open any of %s\'s products, check what you want to sell, and add everything you checked at once. Each one becomes a regular product you can change later.', 'sunshine-photo-cart' ), $lab_name ) );
			?>
		</p>

		<?php if ( count( $labs ) > 1 ) { ?>
			<nav class="sunshine-plp-labs" aria-label="<?php esc_attr_e( 'Print labs', 'sunshine-photo-cart' ); ?>">
				<?php foreach ( $labs as $id => $other ) { ?>
					<a href="<?php echo esc_url( sunshine_get_print_lab_products_url( $id ) ); ?>" class="<?php echo $id === $lab_id ? 'is-current' : ''; ?>" <?php echo $id === $lab_id ? 'aria-current="page"' : ''; ?>><?php echo esc_html( ! empty( $other['name'] ) ? $other['name'] : $id ); ?></a>
				<?php } ?>
			</nav>
		<?php } ?>

		<div class="sunshine-plp-layout">
			<div class="sunshine-plp-main">
				<?php if ( $has_search || $has_category ) { ?>
					<div class="sunshine-plp-findbar">
						<?php if ( $has_search ) { ?>
							<div class="sunshine-plp-search">
								<label for="sunshine-plp-search" class="screen-reader-text"><?php esc_html_e( 'Search products', 'sunshine-photo-cart' ); ?></label>
								<span class="dashicons dashicons-search" aria-hidden="true"></span>
								<input type="search" id="sunshine-plp-search" placeholder="<?php esc_attr_e( 'Search, like canvas or framed print', 'sunshine-photo-cart' ); ?>" />
								<button type="button" id="sunshine-plp-search-button" class="button"><?php esc_html_e( 'Search', 'sunshine-photo-cart' ); ?></button>
							</div>
						<?php } ?>
						<?php if ( $has_search && $has_category ) { ?>
							<span class="sunshine-plp-or"><?php esc_html_e( 'or', 'sunshine-photo-cart' ); ?></span>
						<?php } ?>
						<?php if ( $has_category ) { ?>
							<label for="sunshine-plp-category" class="screen-reader-text"><?php esc_html_e( 'Browse a category', 'sunshine-photo-cart' ); ?></label>
							<select id="sunshine-plp-category" disabled>
								<option value=""><?php esc_html_e( 'Browse a category', 'sunshine-photo-cart' ); ?></option>
							</select>
						<?php } ?>
					</div>
				<?php } ?>

				<div class="sunshine-plp-list-head">
					<p class="sunshine-plp-status" id="sunshine-plp-status" aria-live="polite"></p>
					<button type="button" class="button" id="sunshine-plp-check-everything" hidden><?php esc_html_e( 'Check everything', 'sunshine-photo-cart' ); ?></button>
				</div>
				<div class="sunshine-plp-groups" id="sunshine-plp-groups"></div>

				<template id="sunshine-plp-group-template">
					<section class="sunshine-plp-group">
						<h2 class="sunshine-plp-group-heading">
							<button type="button" class="sunshine-plp-group-head" aria-expanded="false">
								<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
								<span class="sunshine-plp-group-name"></span>
								<span class="sunshine-plp-group-badge"></span>
							</button>
						</h2>
						<div class="sunshine-plp-group-body" hidden>
							<div class="sunshine-plp-options"></div>
							<div class="sunshine-plp-toolbar">
								<div class="sunshine-plp-search sunshine-plp-filter">
									<span class="dashicons dashicons-filter" aria-hidden="true"></span>
									<input type="search" class="sunshine-plp-filter-input" aria-label="<?php echo esc_attr( $sizes ? __( 'Find a size', 'sunshine-photo-cart' ) : __( 'Find in this list', 'sunshine-photo-cart' ) ); ?>" placeholder="<?php echo esc_attr( $sizes ? __( 'Find a size, like 16x20', 'sunshine-photo-cart' ) : __( 'Find in this list', 'sunshine-photo-cart' ) ); ?>" />
								</div>
								<span class="sunshine-plp-count"></span>
								<button type="button" class="button sunshine-plp-check-all"><?php esc_html_e( 'Check all shown', 'sunshine-photo-cart' ); ?></button>
							</div>
							<div class="sunshine-plp-table-wrap">
								<table class="sunshine-plp-table">
									<thead>
										<tr>
											<th scope="col" class="sunshine-plp-check"><span class="screen-reader-text"><?php esc_html_e( 'Add', 'sunshine-photo-cart' ); ?></span></th>
											<th scope="col"><?php echo esc_html( $item_label ); ?></th>
											<th scope="col"><?php esc_html_e( 'Product name', 'sunshine-photo-cart' ); ?></th>
											<?php if ( 'markup' === $pricing ) { ?>
												<th scope="col" class="sunshine-plp-num"><?php esc_html_e( 'Markup', 'sunshine-photo-cart' ); ?></th>
											<?php } else { ?>
												<th scope="col" class="sunshine-plp-num"><?php esc_html_e( 'Your cost', 'sunshine-photo-cart' ); ?></th>
												<th scope="col" class="sunshine-plp-num"><?php esc_html_e( 'Price', 'sunshine-photo-cart' ); ?></th>
											<?php } ?>
										</tr>
									</thead>
									<tbody></tbody>
								</table>
							</div>
						</div>
					</section>
				</template>
			</div>

			<aside class="sunshine-plp-side" aria-labelledby="sunshine-plp-side-title">
				<div class="sunshine-plp-card">
					<h2 id="sunshine-plp-side-title"><?php esc_html_e( 'Your new products', 'sunshine-photo-cart' ); ?></h2>
					<p class="sunshine-plp-total"><strong id="sunshine-plp-total">0</strong> <span><?php esc_html_e( 'checked', 'sunshine-photo-cart' ); ?></span></p>
					<ul class="sunshine-plp-picked" id="sunshine-plp-picked"></ul>

					<?php if ( 'markup' === $pricing ) { ?>
						<div class="sunshine-plp-field">
							<label for="sunshine-plp-amount"><?php esc_html_e( 'Markup', 'sunshine-photo-cart' ); ?></label>
							<div class="sunshine-plp-amount">
								<input type="text" id="sunshine-plp-amount" value="100" inputmode="decimal" aria-describedby="sunshine-plp-amount-help" />
								<span class="sunshine-plp-unit">%</span>
							</div>
							<p class="description" id="sunshine-plp-amount-help">
								<?php
								/* translators: %s: print lab name, such as WHCC */
								echo esc_html( sprintf( __( "Customers pay %s's price for the size they pick, plus this. 100%% charges double.", 'sunshine-photo-cart' ), $lab_name ) );
								?>
							</p>
						</div>
					<?php } else { ?>
						<fieldset class="sunshine-plp-field">
							<legend><?php esc_html_e( 'Price', 'sunshine-photo-cart' ); ?></legend>
							<div class="sunshine-plp-segments" role="radiogroup">
								<label><input type="radio" name="sunshine-plp-rule" value="multiply" checked="checked" /> <span><?php esc_html_e( 'Cost times', 'sunshine-photo-cart' ); ?></span></label>
								<label><input type="radio" name="sunshine-plp-rule" value="add" /> <span><?php esc_html_e( 'Cost plus', 'sunshine-photo-cart' ); ?></span></label>
							</div>
							<div class="sunshine-plp-amount">
								<label for="sunshine-plp-amount" class="screen-reader-text"><?php esc_html_e( 'Amount', 'sunshine-photo-cart' ); ?></label>
								<span class="sunshine-plp-unit" id="sunshine-plp-unit">&times;</span>
								<input type="text" id="sunshine-plp-amount" value="3" inputmode="decimal" />
							</div>
							<label class="sunshine-plp-check-label"><input type="checkbox" id="sunshine-plp-round" checked="checked" /> <?php esc_html_e( 'Round up to a whole amount', 'sunshine-photo-cart' ); ?></label>
							<p class="description" id="sunshine-plp-example"></p>
							<p class="description"><?php esc_html_e( 'You can change any price in the list.', 'sunshine-photo-cart' ); ?></p>
						</fieldset>
					<?php } ?>
					<?php if ( is_array( $price_levels ) && count( $price_levels ) > 1 ) { ?>
						<p class="description"><?php esc_html_e( 'Every price level gets the same amount. Change it for each level on the product later.', 'sunshine-photo-cart' ); ?></p>
					<?php } ?>

					<div class="sunshine-plp-field">
						<label for="sunshine-plp-product-category"><?php esc_html_e( 'Category', 'sunshine-photo-cart' ); ?></label>
						<select id="sunshine-plp-product-category">
							<?php foreach ( (array) $categories as $category ) { ?>
								<option value="<?php echo esc_attr( $category->get_id() ); ?>" <?php selected( $default && $default->get_id() === $category->get_id() ); ?>><?php echo esc_html( $category->get_name() ); ?></option>
							<?php } ?>
							<option value="new"><?php esc_html_e( '+ New category', 'sunshine-photo-cart' ); ?></option>
							<option value="group"><?php echo esc_html( $sizes ? __( '+ One new category per product, named after it', 'sunshine-photo-cart' ) : __( '+ One new category per group, named after it', 'sunshine-photo-cart' ) ); ?></option>
						</select>
						<label for="sunshine-plp-new-category" class="screen-reader-text"><?php esc_html_e( 'New category name', 'sunshine-photo-cart' ); ?></label>
						<input type="text" id="sunshine-plp-new-category" placeholder="<?php esc_attr_e( 'Category name, like Canvas', 'sunshine-photo-cart' ); ?>" hidden />
					</div>

					<?php if ( SPC()->get_option( 'taxes_enabled' ) ) { ?>
						<label class="sunshine-plp-check-label"><input type="checkbox" id="sunshine-plp-taxable" checked="checked" /> <?php esc_html_e( 'Charge tax on these products', 'sunshine-photo-cart' ); ?></label>
					<?php } ?>

					<button type="button" id="sunshine-plp-add" class="button button-primary sunshine-plp-add" disabled="disabled"><?php esc_html_e( 'Add products', 'sunshine-photo-cart' ); ?></button>
					<p class="sunshine-plp-hint" id="sunshine-plp-add-status" aria-live="polite"></p>
				</div>
			</aside>
		</div>
	</div>
	<?php
}

/**
 * Check the request and find the lab's callbacks.
 *
 * @return array The lab's 'products' registration.
 */
function sunshine_print_lab_products_ajax_lab() {
	check_ajax_referer( 'sunshine_print_lab_products', 'security' );
	if ( ! current_user_can( 'sunshine_manage_options' ) ) {
		wp_send_json_error( array( 'message' => __( 'Permission denied', 'sunshine-photo-cart' ) ) );
	}
	$labs = sunshine_get_print_labs_with_products();
	$lab  = isset( $_POST['lab'] ) ? sanitize_key( wp_unslash( $_POST['lab'] ) ) : '';
	if ( ! isset( $labs[ $lab ] ) ) {
		wp_send_json_error( array( 'message' => __( 'That print lab is not turned on.', 'sunshine-photo-cart' ) ) );
	}
	$products       = $labs[ $lab ]['products'];
	$products['id'] = $lab;
	return $products;
}

/**
 * The text field a request sent.
 *
 * @param string $key The field.
 * @return string
 */
function sunshine_print_lab_products_posted( $key ) {
	return isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in sunshine_print_lab_products_ajax_lab().
}

/**
 * The choices a request sent, as id => value.
 *
 * @return array
 */
function sunshine_print_lab_products_posted_choices() {
	$choices = array();
	$sent    = isset( $_POST['choices'] ) && is_array( $_POST['choices'] ) ? wp_unslash( $_POST['choices'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked in sunshine_print_lab_products_ajax_lab(); each value is cleaned below.
	foreach ( $sent as $id => $value ) {
		if ( is_scalar( $value ) && '' !== (string) $value ) {
			$choices[ sanitize_text_field( $id ) ] = sanitize_text_field( $value );
		}
	}
	return $choices;
}

/**
 * Send a lab's answer, or its error.
 *
 * @param mixed $reply What the lab returned.
 */
function sunshine_print_lab_products_send( $reply ) {
	if ( is_wp_error( $reply ) ) {
		wp_send_json_error( array( 'message' => $reply->get_error_message() ) );
	}
	wp_send_json_success( $reply );
}

add_action( 'wp_ajax_sunshine_print_lab_products_categories', 'sunshine_print_lab_products_ajax_categories' );
/**
 * The lab's categories, for the Browse by category list.
 */
function sunshine_print_lab_products_ajax_categories() {
	$products = sunshine_print_lab_products_ajax_lab();
	if ( empty( $products['categories'] ) || ! is_callable( $products['categories'] ) ) {
		wp_send_json_success( array( 'categories' => array() ) );
	}
	$categories = call_user_func( $products['categories'] );
	sunshine_print_lab_products_send( is_wp_error( $categories ) ? $categories : array( 'categories' => array_values( (array) $categories ) ) );
}

add_action( 'wp_ajax_sunshine_print_lab_products_groups', 'sunshine_print_lab_products_ajax_groups' );
/**
 * The lab's products a search or a category finds.
 */
function sunshine_print_lab_products_ajax_groups() {
	$products = sunshine_print_lab_products_ajax_lab();
	$search   = sunshine_print_lab_products_posted( 'search' );
	$category = sunshine_print_lab_products_posted( 'category' );

	if ( '' !== $search && ! empty( $products['search'] ) && is_callable( $products['search'] ) ) {
		$groups = call_user_func( $products['search'], $search );
	} elseif ( '' !== $category && ! empty( $products['category'] ) && is_callable( $products['category'] ) ) {
		$groups = call_user_func( $products['category'], $category );
	} elseif ( '' === $search && '' === $category && ! empty( $products['groups'] ) && is_callable( $products['groups'] ) ) {
		$groups = call_user_func( $products['groups'] );
	} else {
		wp_send_json_error( array( 'message' => __( 'Type what you are looking for first.', 'sunshine-photo-cart' ) ) );
	}

	sunshine_print_lab_products_send( is_wp_error( $groups ) ? $groups : array( 'groups' => array_values( (array) $groups ) ) );
}

add_action( 'wp_ajax_sunshine_print_lab_products_items', 'sunshine_print_lab_products_ajax_items' );
/**
 * One lab product's sizes and the options they share.
 */
function sunshine_print_lab_products_ajax_items() {
	$products = sunshine_print_lab_products_ajax_lab();
	$group    = sunshine_print_lab_products_posted( 'group' );
	$reply    = call_user_func( $products['items'], $group, sunshine_print_lab_products_posted( 'group_name' ) );
	if ( ! is_wp_error( $reply ) ) {
		$reply            = wp_parse_args(
			(array) $reply,
			array(
				'name'    => '',
				'items'   => array(),
				'choices' => array(),
			)
		);
		$reply['items']   = array_values( (array) $reply['items'] );
		$reply['choices'] = array_values( (array) $reply['choices'] );
		foreach ( $reply['items'] as $index => $item ) {
			$existing = isset( $item['existing'] ) ? absint( $item['existing'] ) : 0;
			/* translators: %d: number of products the photographer already has for this item */
			$reply['items'][ $index ]['existing'] = $existing ? sprintf( _n( 'You have %d product for this', 'You have %d products for this', $existing, 'sunshine-photo-cart' ), $existing ) : '';
		}
	}
	sunshine_print_lab_products_send( $reply );
}

add_action( 'wp_ajax_sunshine_print_lab_products_costs', 'sunshine_print_lab_products_ajax_costs' );
/**
 * What the lab charges for the checked sizes, up to 10 at a time.
 */
function sunshine_print_lab_products_ajax_costs() {
	$products = sunshine_print_lab_products_ajax_lab();
	$group    = sunshine_print_lab_products_posted( 'group' );
	$items    = isset( $_POST['items'] ) && is_array( $_POST['items'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['items'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in sunshine_print_lab_products_ajax_lab().
	$items    = array_slice( array_filter( $items, 'strlen' ), 0, 10 );
	if ( empty( $products['costs'] ) || ! is_callable( $products['costs'] ) ) {
		wp_send_json_success( array( 'costs' => array() ) );
	}

	$costs = call_user_func( $products['costs'], $group, $items, sunshine_print_lab_products_posted_choices() );
	if ( is_wp_error( $costs ) ) {
		sunshine_print_lab_products_send( $costs );
	}

	$reply = array();
	foreach ( $items as $item ) {
		$cost = isset( $costs[ $item ] ) ? $costs[ $item ] : new WP_Error( 'sunshine_print_lab_no_cost', __( 'No cost found', 'sunshine-photo-cart' ) );
		if ( is_wp_error( $cost ) ) {
			$reply[ $item ] = array( 'error' => $cost->get_error_message() );
			continue;
		}
		$reply[ $item ] = array(
			'cost'      => (float) $cost,
			'formatted' => html_entity_decode( wp_strip_all_tags( sunshine_price( $cost ) ), ENT_QUOTES, 'UTF-8' ),
		);
	}
	wp_send_json_success( array( 'costs' => $reply ) );
}

add_action( 'wp_ajax_sunshine_print_lab_products_create', 'sunshine_print_lab_products_ajax_create' );
/**
 * Make one product. The screen sends one request per product, so none can time out.
 */
function sunshine_print_lab_products_ajax_create() {
	$products = sunshine_print_lab_products_ajax_lab();

	$category     = sunshine_print_lab_products_posted( 'category' );
	$new_category = 'new' === $category ? sunshine_print_lab_products_posted( 'new_category' ) : '';
	if ( 'new' === $category && '' === $new_category ) {
		wp_send_json_error( array( 'message' => __( 'Type a name for the new category.', 'sunshine-photo-cart' ) ) );
	}

	$product_id = sunshine_create_print_lab_product(
		$products['id'],
		array(
			'group'        => sunshine_print_lab_products_posted( 'group' ),
			'item'         => sunshine_print_lab_products_posted( 'item' ),
			'choices'      => sunshine_print_lab_products_posted_choices(),
			'name'         => sunshine_print_lab_products_posted( 'name' ),
			'price'        => sunshine_print_lab_products_posted( 'price' ),
			'category'     => absint( $category ),
			'new_category' => $new_category,
			'taxable'      => ! empty( $_POST['taxable'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in sunshine_print_lab_products_ajax_lab().
		)
	);
	if ( is_wp_error( $product_id ) ) {
		sunshine_print_lab_products_send( $product_id );
	}

	$terms = wp_get_object_terms( $product_id, 'sunshine-product-category' );
	$term  = ( ! is_wp_error( $terms ) && $terms ) ? $terms[0] : null;
	wp_send_json_success(
		array(
			'product_id'    => $product_id,
			'edit_url'      => get_edit_post_link( $product_id, 'raw' ),
			'category'      => $term ? (int) $term->term_id : 0,
			'category_name' => $term ? html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) : '',
		)
	);
}
