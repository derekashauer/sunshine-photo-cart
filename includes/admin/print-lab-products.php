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
 * The screen's script and the words it shows.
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

	wp_enqueue_script( 'sunshine-print-lab-products', SUNSHINE_PHOTO_CART_URL . 'assets/js/admin-print-lab-products.js', array( 'jquery' ), SUNSHINE_PHOTO_CART_VERSION, true );
	wp_localize_script(
		'sunshine-print-lab-products',
		'sunshine_print_lab_products',
		array(
			'lab'          => $lab_id,
			'security'     => wp_create_nonce( 'sunshine_print_lab_products' ),
			'has_search'   => is_callable( isset( $labs[ $lab_id ]['products']['search'] ) ? $labs[ $lab_id ]['products']['search'] : null ),
			'has_category' => is_callable( isset( $labs[ $lab_id ]['products']['categories'] ) ? $labs[ $lab_id ]['products']['categories'] : null ) && is_callable( isset( $labs[ $lab_id ]['products']['category'] ) ? $labs[ $lab_id ]['products']['category'] : null ),
			'has_groups'   => is_callable( isset( $labs[ $lab_id ]['products']['groups'] ) ? $labs[ $lab_id ]['products']['groups'] : null ),
			'pricing'      => sunshine_get_print_lab_pricing( $labs[ $lab_id ] ),
			'decimals'     => (int) apply_filters( 'sunshine_format_amount_decimals', 2, 0 ),
			'decimal'      => (string) SPC()->get_option( 'currency_decimal_separator' ),
			'products_url' => admin_url( 'edit.php?post_type=sunshine-product' ),
			'strings'      => array(
				'loading'        => __( 'Loading...', 'sunshine-photo-cart' ),
				'request_failed' => __( 'That request failed. Please try again.', 'sunshine-photo-cart' ),
				'search_empty'   => __( 'Type what you are looking for first.', 'sunshine-photo-cart' ),
				'no_results'     => __( 'Nothing found. Try another word or pick a category.', 'sunshine-photo-cart' ),
				'no_items'       => __( 'This product has nothing that can be added here.', 'sunshine-photo-cart' ),
				'choose'         => __( 'Choose...', 'sunshine-photo-cart' ),
				'choose_first'   => __( 'Choose the options above', 'sunshine-photo-cart' ),
				'none_checked'   => __( 'Check what you want to sell first.', 'sunshine-photo-cart' ),
				'needs_price'    => __( 'Every checked row needs a name and a price.', 'sunshine-photo-cart' ),
				'needs_markup'   => __( 'Every checked row needs a name and a markup.', 'sunshine-photo-cart' ),
				'needs_category' => __( 'Type a name for the new category.', 'sunshine-photo-cart' ),
				/* translators: %d: number of rows checked */
				'checked'        => __( 'Checked: %d', 'sunshine-photo-cart' ),
				/* translators: %1$d: products made so far, %2$d: products to make */
				'progress'       => __( 'Adding %1$d of %2$d...', 'sunshine-photo-cart' ),
				'added'          => __( 'Added', 'sunshine-photo-cart' ),
				'edit'           => __( 'Edit', 'sunshine-photo-cart' ),
				/* translators: %1$d: products added, %2$d: products that could not be added */
				'some_failed'    => __( '%1$d added, %2$d could not be added. See the notes in red.', 'sunshine-photo-cart' ),
				'done'           => __( 'Done. See your products', 'sunshine-photo-cart' ),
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
	$lab_name = ! empty( $labs[ $lab_id ]['name'] ) ? $labs[ $lab_id ]['name'] : $lab_id;

	$categories   = sunshine_get_product_categories();
	$default      = sunshine_get_default_product_category();
	$price_levels = sunshine_get_price_levels();
	$pricing      = sunshine_get_print_lab_pricing( $labs[ $lab_id ] );
	$sizes        = empty( $labs[ $lab_id ]['products']['item_label'] );
	$item_label   = $sizes ? __( 'Size', 'sunshine-photo-cart' ) : $labs[ $lab_id ]['products']['item_label'];
	?>
	<style>
		#sunshine-print-lab-products .sunshine-plp-row { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 0 0 8px; }
		#sunshine-plp-search { width: 280px; max-width: 100%; }
		#sunshine-plp-groups { max-height: 240px; overflow-y: auto; margin: 0 0 16px; padding: 0; border: 1px solid #dcdcde; background: #fff; max-width: 640px; }
		#sunshine-plp-groups:empty { display: none; }
		#sunshine-plp-groups li { margin: 0; }
		#sunshine-plp-groups button { display: block; width: 100%; padding: 6px 10px; border: 0; background: none; text-align: left; cursor: pointer; }
		#sunshine-plp-groups button:hover, #sunshine-plp-groups button:focus, #sunshine-plp-groups li.is-chosen button { background: #f0f0f1; }
		#sunshine-plp-choices label { display: inline-block; min-width: 120px; font-weight: 600; }
		#sunshine-plp-items-wrap { max-height: 520px; overflow: auto; border: 1px solid #c3c4c7; margin: 8px 0 16px; }
		#sunshine-plp-items { border: 0; }
		#sunshine-plp-items thead th { position: sticky; top: 0; background: #fff; z-index: 1; }
		#sunshine-plp-items .check-column { width: 2.2em; }
		#sunshine-plp-items input[type="text"] { width: 100%; }
		#sunshine-plp-items .sunshine-plp-price input { width: 90px; }
		#sunshine-plp-items small { display: block; color: #646970; }
		#sunshine-plp-items .sunshine-plp-error { color: #b32d2e; }
		#sunshine-plp-items .sunshine-plp-added { color: #008a20; font-weight: 600; }
		#sunshine-plp-create { padding: 12px 16px; background: #fff; border: 1px solid #c3c4c7; max-width: 900px; }
		#sunshine-plp-create .sunshine-plp-row label { min-width: 90px; font-weight: 600; }
		#sunshine-plp-amount { width: 80px; }
	</style>
	<div class="wrap" id="sunshine-print-lab-products">
		<h1 class="wp-heading-inline">
			<?php
			/* translators: %s: print lab name, such as Prodigi */
			echo esc_html( sprintf( __( 'Add Products from %s', 'sunshine-photo-cart' ), $lab_name ) );
			?>
		</h1>
		<hr class="wp-header-end" />

		<?php if ( count( $labs ) > 1 ) { ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $labs as $id => $lab ) { ?>
					<a href="<?php echo esc_url( sunshine_get_print_lab_products_url( $id ) ); ?>" class="nav-tab <?php echo $id === $lab_id ? 'nav-tab-active' : ''; ?>"><?php echo esc_html( ! empty( $lab['name'] ) ? $lab['name'] : $id ); ?></a>
				<?php } ?>
			</nav>
		<?php } ?>

		<p><?php esc_html_e( 'Find a product, check what you want to sell, set the prices and add them all at once. Each one becomes a regular product you can still change later.', 'sunshine-photo-cart' ); ?></p>

		<div class="sunshine-plp-row">
			<label for="sunshine-plp-search" class="screen-reader-text"><?php esc_html_e( 'Search products', 'sunshine-photo-cart' ); ?></label>
			<input type="search" id="sunshine-plp-search" placeholder="<?php esc_attr_e( 'Search, like canvas or framed print', 'sunshine-photo-cart' ); ?>" />
			<button type="button" id="sunshine-plp-search-button" class="button"><?php esc_html_e( 'Search', 'sunshine-photo-cart' ); ?></button>
			<label for="sunshine-plp-category" class="screen-reader-text"><?php esc_html_e( 'Browse by category', 'sunshine-photo-cart' ); ?></label>
			<select id="sunshine-plp-category" style="display: none;">
				<option value=""><?php esc_html_e( 'Browse by category', 'sunshine-photo-cart' ); ?></option>
			</select>
			<span id="sunshine-plp-status" aria-live="polite"></span>
		</div>
		<ul id="sunshine-plp-groups" aria-label="<?php esc_attr_e( 'Products found', 'sunshine-photo-cart' ); ?>"></ul>

		<div id="sunshine-plp-group" style="display: none;">
			<h2 id="sunshine-plp-group-name"></h2>
			<div id="sunshine-plp-choices"></div>
			<div class="sunshine-plp-row">
				<label for="sunshine-plp-filter" class="screen-reader-text"><?php esc_html_e( 'Find a size', 'sunshine-photo-cart' ); ?></label>
				<input type="search" id="sunshine-plp-filter" placeholder="<?php echo esc_attr( $sizes ? __( 'Find a size, like 16x20', 'sunshine-photo-cart' ) : __( 'Find in this list', 'sunshine-photo-cart' ) ); ?>" />
			</div>
			<div id="sunshine-plp-items-wrap">
				<table id="sunshine-plp-items" class="wp-list-table widefat striped">
					<thead>
						<tr>
							<td class="check-column"><span class="screen-reader-text"><?php esc_html_e( 'Add', 'sunshine-photo-cart' ); ?></span></td>
							<th scope="col"><?php echo esc_html( $item_label ); ?></th>
							<th scope="col"><?php esc_html_e( 'Product name', 'sunshine-photo-cart' ); ?></th>
							<?php if ( 'markup' === $pricing ) { ?>
								<th scope="col"><?php esc_html_e( 'Markup (%)', 'sunshine-photo-cart' ); ?></th>
							<?php } else { ?>
								<th scope="col"><?php esc_html_e( 'Your cost', 'sunshine-photo-cart' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Price', 'sunshine-photo-cart' ); ?></th>
							<?php } ?>
						</tr>
					</thead>
					<tbody></tbody>
				</table>
			</div>

			<div id="sunshine-plp-create">
				<?php if ( 'markup' === $pricing ) { ?>
					<div class="sunshine-plp-row">
						<label for="sunshine-plp-amount"><?php esc_html_e( 'Markup', 'sunshine-photo-cart' ); ?></label>
						<input type="text" id="sunshine-plp-amount" value="100" inputmode="decimal" /> %
					</div>
					<p class="description">
						<?php
						/* translators: %s: print lab name, such as WHCC */
						echo esc_html( sprintf( __( "Customers pay %s's price for the size and options they pick, plus this percentage. Enter 100 to charge double.", 'sunshine-photo-cart' ), $lab_name ) );
						if ( is_array( $price_levels ) && count( $price_levels ) > 1 ) {
							echo ' ' . esc_html__( 'Every price level gets this markup. You can change it for each level on the product later.', 'sunshine-photo-cart' );
						}
						?>
					</p>
				<?php } else { ?>
					<div class="sunshine-plp-row">
						<label for="sunshine-plp-rule"><?php esc_html_e( 'Price', 'sunshine-photo-cart' ); ?></label>
						<select id="sunshine-plp-rule">
							<option value="multiply"><?php esc_html_e( 'Your cost times', 'sunshine-photo-cart' ); ?></option>
							<option value="add"><?php esc_html_e( 'Your cost plus', 'sunshine-photo-cart' ); ?></option>
						</select>
						<label for="sunshine-plp-amount" class="screen-reader-text"><?php esc_html_e( 'Amount', 'sunshine-photo-cart' ); ?></label>
						<input type="text" id="sunshine-plp-amount" value="3" inputmode="decimal" />
						<label style="min-width: 0; font-weight: normal;"><input type="checkbox" id="sunshine-plp-round" checked="checked" /> <?php esc_html_e( 'Round up to a whole amount', 'sunshine-photo-cart' ); ?></label>
					</div>
					<?php if ( is_array( $price_levels ) && count( $price_levels ) > 1 ) { ?>
						<p class="description"><?php esc_html_e( 'Every price level gets this price. You can change it for each level on the product later.', 'sunshine-photo-cart' ); ?></p>
					<?php } ?>
				<?php } ?>
				<div class="sunshine-plp-row">
					<label for="sunshine-plp-product-category"><?php esc_html_e( 'Category', 'sunshine-photo-cart' ); ?></label>
					<select id="sunshine-plp-product-category">
						<?php foreach ( (array) $categories as $category ) { ?>
							<option value="<?php echo esc_attr( $category->get_id() ); ?>" <?php selected( $default && $default->get_id() === $category->get_id() ); ?>><?php echo esc_html( $category->get_name() ); ?></option>
						<?php } ?>
						<option value="new"><?php esc_html_e( 'New category...', 'sunshine-photo-cart' ); ?></option>
					</select>
					<label for="sunshine-plp-new-category" class="screen-reader-text"><?php esc_html_e( 'New category name', 'sunshine-photo-cart' ); ?></label>
					<input type="text" id="sunshine-plp-new-category" placeholder="<?php esc_attr_e( 'Category name, like Canvas', 'sunshine-photo-cart' ); ?>" style="display: none;" />
				</div>
				<?php if ( SPC()->get_option( 'taxes_enabled' ) ) { ?>
					<div class="sunshine-plp-row">
						<label style="min-width: 0; font-weight: normal;"><input type="checkbox" id="sunshine-plp-taxable" checked="checked" /> <?php esc_html_e( 'Charge tax on these products', 'sunshine-photo-cart' ); ?></label>
					</div>
				<?php } ?>
				<div class="sunshine-plp-row">
					<button type="button" id="sunshine-plp-add" class="button button-primary" disabled="disabled"><?php esc_html_e( 'Add checked products', 'sunshine-photo-cart' ); ?></button>
					<span id="sunshine-plp-add-status" aria-live="polite"></span>
				</div>
			</div>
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

	$category = sunshine_print_lab_products_posted( 'category' );
	if ( 'new' === $category ) {
		$name = sunshine_print_lab_products_posted( 'new_category' );
		if ( '' === $name ) {
			wp_send_json_error( array( 'message' => __( 'Type a name for the new category.', 'sunshine-photo-cart' ) ) );
		}
		// Each product is its own request, so the first one makes the category and the rest find it.
		$term     = term_exists( $name, 'sunshine-product-category' );
		$new_term = ! $term;
		if ( $new_term ) {
			$term = wp_insert_term( $name, 'sunshine-product-category' );
		}
		if ( is_wp_error( $term ) ) {
			wp_send_json_error( array( 'message' => $term->get_error_message() ) );
		}
		$category = $term['term_id'];
	}

	$product_id = sunshine_create_print_lab_product(
		$products['id'],
		array(
			'group'    => sunshine_print_lab_products_posted( 'group' ),
			'item'     => sunshine_print_lab_products_posted( 'item' ),
			'choices'  => sunshine_print_lab_products_posted_choices(),
			'name'     => sunshine_print_lab_products_posted( 'name' ),
			'price'    => sunshine_print_lab_products_posted( 'price' ),
			'category' => absint( $category ),
			'taxable'  => ! empty( $_POST['taxable'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in sunshine_print_lab_products_ajax_lab().
		)
	);
	if ( is_wp_error( $product_id ) ) {
		// A category made for a product that couldn't be made would be left empty.
		// Another request may have put a product in it meanwhile, so only an empty one goes.
		if ( ! empty( $new_term ) && ! get_objects_in_term( $category, 'sunshine-product-category' ) ) {
			wp_delete_term( $category, 'sunshine-product-category' );
		}
		sunshine_print_lab_products_send( $product_id );
	}

	wp_send_json_success(
		array(
			'product_id' => $product_id,
			'edit_url'   => get_edit_post_link( $product_id, 'raw' ),
			'category'   => absint( $category ),
		)
	);
}
