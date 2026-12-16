<?php
function sunshine_customers_page() {
	?>
	<div class="wrap">

		<?php
		// Close the wrap before leaving, or the page footer ends up inside it and out of line.
		if ( isset( $_GET['customer'] ) ) {
			sunshine_customer_page( sanitize_text_field( $_GET['customer'] ) );
			echo '</div>';
			return;
		}
		if ( isset( $_GET['guest'] ) ) {
			sunshine_guest_page( sanitize_text_field( wp_unslash( $_GET['guest'] ) ) );
			echo '</div>';
			return;
		}

		$views = array(
			'registered' => __( 'Registered', 'sunshine-photo-cart' ),
			'guests'     => __( 'Guests', 'sunshine-photo-cart' ),
		);
		$view  = ( isset( $_GET['view'] ) && 'guests' === $_GET['view'] ) ? 'guests' : 'registered';
		?>

		<h1></h1>

		<form id="sunshine-customer-list" method="get" action="<?php echo esc_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers' ) ); ?>">
			<input type="hidden" name="post_type" value="sunshine-gallery" />
			<input type="hidden" name="page" value="sunshine-customers" />
			<input type="hidden" name="view" value="<?php echo esc_attr( $view ); ?>" />
			<?php
			if ( 'guests' === $view ) {
				$customers_table = new SPC_Customers_Guests_Table();
				$search_label    = esc_html__( 'Search Guests', 'sunshine-photo-cart' );
			} else {
				$customers_table = new SPC_Customers_Table();
				$search_label    = esc_html__( 'Search Customers', 'sunshine-photo-cart' );
			}
			$customers_table->prepare_items();
			?>

			<div id="sunshine-reports-header">
				<div id="sunshine-reports-header--title">
					<h1><?php esc_html_e( 'Customers', 'sunshine-photo-cart' ); ?></h1>
				</div>
				<div id="sunshine-reports-header--filter">
					<?php $customers_table->search_box( $search_label, 'sunshine-customers' ); ?>
				</div>
			</div>

			<div id="sunshine-page--main">

				<?php sunshine_admin_page_nav( $views, $view, 'view', array( 's', 'paged', 'orderby', 'order' ) ); ?>

				<div id="sunshine-page--content">
					<?php
					$customers_table->views();
					$customers_table->display();
					?>
				</div>

			</div>
		</form>

	</div>
	<?php
}

/**
 * Address of a guest's page on the Customers screen.
 *
 * @param string $email Guest's email.
 * @return string
 */
function sunshine_admin_guest_url( $email ) {
	return add_query_arg( 'guest', rawurlencode( strtolower( $email ) ), admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers' ) );
}

/**
 * The top of a customer's or guest's page: back link and name, a line about them, and buttons.
 *
 * @param string $back_url Customers list to go back to.
 * @param string $title    Customer's name or guest's email.
 * @param string $meta     Line under the title, already escaped. Empty for none.
 * @param array  $buttons  Link => button label.
 */
function sunshine_admin_customer_header( $back_url, $title, $meta, $buttons ) {
	?>
	<div id="sunshine-customer-head">
		<div>
			<h1><a href="<?php echo esc_url( $back_url ); ?>"><?php esc_html_e( 'Customers', 'sunshine-photo-cart' ); ?></a> &gt; <?php echo esc_html( $title ); ?></h1>
			<?php if ( $meta ) { ?>
				<p id="sunshine-customer-meta"><?php echo wp_kses_post( $meta ); ?></p>
			<?php } ?>
		</div>
		<?php if ( $buttons ) { ?>
			<div id="sunshine-customer-buttons">
				<?php foreach ( $buttons as $url => $label ) { ?>
					<a href="<?php echo esc_url( $url ); ?>" class="button"><?php echo esc_html( $label ); ?></a>
				<?php } ?>
			</div>
		<?php } ?>
	</div>
	<?php // WordPress puts admin notices here, under the whole header, not inside it. ?>
	<hr class="wp-header-end">
	<?php
}

/**
 * The row of totals across the top of a customer's or guest's page.
 *
 * @param array $stats Label => value, already escaped.
 */
function sunshine_admin_customer_stats( $stats ) {
	if ( empty( $stats ) ) {
		return;
	}
	?>
	<div id="sunshine-customer-stats">
		<?php foreach ( $stats as $label => $value ) { ?>
			<div class="sunshine-customer-stat">
				<span class="sunshine-customer-stat-label"><?php echo esc_html( $label ); ?></span>
				<strong><?php echo wp_kses_post( $value ); ?></strong>
			</div>
		<?php } ?>
	</div>
	<?php
}

/**
 * The boxes of a customer's or guest's page, in two columns that each stack on their own: a narrow
 * one for short facts and a wide one for lists that grow. A box with nothing to show is left out.
 *
 * @param array  $tabs    Order => box key.
 * @param array  $side    Box keys that go in the narrow column. Any other box goes in the wide one.
 * @param string $hook    Action each box is printed by, before its key.
 * @param mixed  $subject Customer or guest, passed to each box.
 */
function sunshine_admin_customer_boxes( $tabs, $side, $hook, $subject ) {
	ksort( $tabs );
	$columns = array(
		'main' => '',
		'side' => '',
	);
	foreach ( $tabs as $tab ) {
		ob_start();
		do_action( $hook . $tab, $subject );
		$content = trim( ob_get_clean() );
		if ( '' === $content ) {
			continue;
		}
		$column              = in_array( $tab, $side, true ) ? 'side' : 'main';
		$columns[ $column ] .= '<div class="sunshine-customer-tab" id="sunshine-customer-tab-' . esc_attr( $tab ) . '">' . $content . '</div>';
	}
	// The wide column comes first, so on a phone the orders and activity show before the profile.
	?>
	<div id="sunshine-customer-page">
		<div id="sunshine-customer-main"><?php echo $columns['main']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by each box. ?></div>
		<?php if ( $columns['side'] ) { ?>
			<div id="sunshine-customer-side"><?php echo $columns['side']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by each box. ?></div>
		<?php } ?>
	</div>
	<?php
}

/**
 * A guest's page: everything saved under their email, laid out like a customer's page.
 *
 * @param string $email Guest's email.
 */
function sunshine_guest_page( $email ) {
	$guest = sunshine_get_guest( $email );

	// They made an account since: show that instead.
	if ( ! $guest ) {
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			sunshine_customer_page( $user->ID );
			return;
		}
	}

	$list_url = admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers&view=guests' );

	if ( ! $guest ) {
		sunshine_admin_customer_header( $list_url, $email, '', array() );
		echo '<p>' . esc_html__( 'No guest found with this email.', 'sunshine-photo-cart' ) . '</p>';
		return;
	}

	sunshine_admin_customer_header(
		$list_url,
		$guest['email'],
		'',
		array(
			admin_url( 'edit-comments.php?email=' . rawurlencode( $guest['email'] ) ) => __( 'View Comments', 'sunshine-photo-cart' ),
			'mailto:' . $guest['email'] => __( 'Send Email', 'sunshine-photo-cart' ),
		)
	);

	$stats = array(
		__( 'Orders', 'sunshine-photo-cart' ) => esc_html( $guest['orders'] ),
	);
	if ( $guest['orders'] ) {
		$stats[ __( 'Total', 'sunshine-photo-cart' ) ]     = sunshine_price( $guest['spent'] );
		$stats[ __( 'Avg Order', 'sunshine-photo-cart' ) ] = sunshine_price( $guest['spent'] / $guest['orders'] );
	}
	sunshine_admin_customer_stats( $stats );

	$tabs = array(
		10 => 'galleries',
		20 => 'orders',
		30 => 'terms',
		35 => 'protection',
	);
	$tabs = apply_filters( 'sunshine_guest_tabs', $tabs );
	$side = apply_filters( 'sunshine_guest_side_tabs', array( 'galleries' ) );
	?>
	<form method="post" action="<?php echo esc_url( sunshine_admin_guest_url( $guest['email'] ) ); ?>">
		<?php
		wp_nonce_field( 'sunshine_guest_save', 'sunshine_guest_save' );
		sunshine_admin_customer_boxes( $tabs, $side, 'sunshine_guest_tab_', $guest );
		?>
	</form>
	<?php
}

add_action( 'admin_init', 'sunshine_guest_save' );
/**
 * Saves a guest's page. Sunshine has nothing to save for a guest itself; add-ons act on
 * sunshine_guest_save, like Automated Emails resubscribing them.
 */
function sunshine_guest_save() {
	if ( empty( $_POST['sunshine_guest_save'] ) || empty( $_GET['guest'] ) ) {
		return;
	}
	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sunshine_guest_save'] ) ), 'sunshine_guest_save' ) || ! current_user_can( 'sunshine_customers' ) ) {
		return;
	}

	$email = strtolower( trim( sanitize_text_field( wp_unslash( $_GET['guest'] ) ) ) );
	do_action( 'sunshine_guest_save', wp_unslash( $_POST ), $email );

	SPC()->notices->add_admin( 'guest_update', __( 'Guest has been updated', 'sunshine-photo-cart' ) );
}

add_action( 'sunshine_guest_tab_galleries', 'sunshine_guest_tab_galleries' );
/**
 * Galleries the guest is tied to.
 *
 * @param array $guest Guest from sunshine_get_guests().
 */
function sunshine_guest_tab_galleries( $guest ) {
	if ( ! $guest['galleries'] ) {
		return;
	}
	$gallery_ids = array_keys( $guest['galleries'] );
	rsort( $gallery_ids );
	$galleries = array();
	foreach ( $gallery_ids as $gallery_id ) {
		$gallery = sunshine_get_gallery( $gallery_id );
		if ( $gallery && $gallery->get_id() ) {
			$galleries[] = $gallery;
		}
	}
	?>
	<h2 id="galleries"><?php esc_html_e( 'Galleries', 'sunshine-photo-cart' ); ?> (<?php echo esc_html( count( $galleries ) ); ?>)</h2>
	<?php
	sunshine_admin_customer_galleries_table( $galleries, $guest['email'] );
}

/**
 * A customer's or guest's galleries, each with a link to view it. An expired one, or one closed
 * because a gallery above it expired, says when that happened and can be reopened for this
 * person, with their email filled in.
 *
 * @param SPC_Gallery[] $galleries Galleries.
 * @param string        $email     The person's email.
 */
function sunshine_admin_customer_galleries_table( $galleries, $email ) {
	?>
	<table>
		<?php
		foreach ( $galleries as $gallery ) {
			$expired = $gallery->get_expired_gallery();
			?>
			<tr>
				<td>
					<a href="<?php echo esc_url( admin_url( 'post.php?post=' . $gallery->get_id() . '&action=edit' ) ); ?>"><?php echo esc_html( $gallery->get_name() ); ?></a>
					<?php if ( $expired ) { ?>
						<br><span class="sunshine-customer-expired">
						<?php
						/* translators: %s is the date the gallery expired, like Dec 12, 2026 */
						echo esc_html( sprintf( __( 'Expired %s', 'sunshine-photo-cart' ), $expired->get_expiration_date_formatted( get_option( 'date_format' ) ) ) );
						?>
						</span>
					<?php } ?>
				</td>
				<td class="sunshine-customer-gallery-actions">
					<?php
					if ( $expired && current_user_can( 'edit_post', $expired->get_id() ) ) {
						echo sunshine_gallery_reopen_open_link( $expired, __( 'Reopen', 'sunshine-photo-cart' ), '', $email, 'dashicons-unlock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the function.
					}
					?>
					<a href="<?php echo esc_url( $gallery->get_permalink() ); ?>" target="_blank" title="<?php esc_attr_e( 'View', 'sunshine-photo-cart' ); ?>"><span class="dashicons dashicons-visibility" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'View', 'sunshine-photo-cart' ); ?></span></a>
				</td>
			</tr>
		<?php } ?>
	</table>
	<?php
}

add_action( 'sunshine_guest_tab_orders', 'sunshine_guest_tab_orders' );
/**
 * The guest's orders.
 *
 * @param array $guest Guest from sunshine_get_guests().
 */
function sunshine_guest_tab_orders( $guest ) {
	?>
	<h2 id="orders"><?php esc_html_e( 'Orders', 'sunshine-photo-cart' ); ?> (<?php echo esc_html( count( $guest['order_ids'] ) ); ?>)</h2>
	<?php
	sunshine_admin_orders_table( array_filter( array_map( 'sunshine_get_order', $guest['order_ids'] ) ) );
}

add_action( 'sunshine_guest_tab_terms', 'sunshine_guest_tab_terms' );
/**
 * Gallery terms the guest agreed to.
 *
 * @param array $guest Guest from sunshine_get_guests().
 */
function sunshine_guest_tab_terms( $guest ) {
	sunshine_admin_customer_terms_box( array( 'email' => $guest['email'] ) );
}

add_action( 'sunshine_guest_tab_protection', 'sunshine_guest_tab_protection' );
/**
 * The guest's tries to screenshot, save or print photos.
 *
 * @param array $guest Guest from sunshine_get_guests().
 */
function sunshine_guest_tab_protection( $guest ) {
	sunshine_admin_customer_protection_box( array( 'email' => $guest['email'] ) );
}

/**
 * The Gallery Terms Agreements box on a customer's or guest's page.
 *
 * @param array $records_for Who the records are for: 'email' or 'user_id'.
 */
function sunshine_admin_customer_terms_box( $records_for ) {
	$terms_agreements = sunshine_get_gallery_terms_agreements( $records_for );
	if ( ! $terms_agreements ) {
		return;
	}
	?>
	<h2><?php esc_html_e( 'Gallery Terms Agreements', 'sunshine-photo-cart' ); ?></h2>
	<?php
	echo wp_kses_post( sunshine_gallery_terms_agreements_table( $terms_agreements, true ) );
}

/**
 * The Screenshot, Save and Print Attempts box on a customer's or guest's page.
 *
 * @param array $records_for Who the records are for: 'email' or 'user_id'.
 */
function sunshine_admin_customer_protection_box( $records_for ) {
	$protection_attempts = sunshine_get_protection_attempts( array_merge( $records_for, array( 'limit' => 500 ) ) );
	if ( ! $protection_attempts ) {
		return;
	}
	?>
	<h2><?php esc_html_e( 'Screenshot, Save and Print Attempts', 'sunshine-photo-cart' ); ?></h2>
	<?php
	echo wp_kses_post( sunshine_protection_log_table( $protection_attempts, true ) );
}

/**
 * The list of orders on a customer's or guest's page.
 *
 * @param SPC_Order[] $orders  Orders, newest first.
 * @param int         $limit   Most orders to list. 0 for all.
 * @param string      $all_url Where the full list is, linked when there are more than $limit.
 */
function sunshine_admin_orders_table( $orders, $limit = 0, $all_url = '' ) {
	if ( empty( $orders ) ) {
		echo '<p>' . esc_html__( 'No orders', 'sunshine-photo-cart' ) . '</p>';
		return;
	}
	$total = count( $orders );
	if ( $limit ) {
		$orders = array_slice( $orders, 0, $limit );
	}
	?>
	<table id="sunshine-orders-table">
		<?php foreach ( $orders as $order ) { ?>
		<tr>
			<td><a href="<?php echo esc_url( admin_url( 'post.php?action=edit&post=' . $order->get_id() ) ); ?>"><?php echo esc_html( $order->get_name() ); ?></a></td>
			<td><?php echo esc_html( $order->get_date() ); ?></td>
			<td><?php echo esc_html( $order->get_status_name() ); ?></td>
			<td><?php echo wp_kses_post( $order->get_total_formatted() ); ?></td>
		</tr>
		<?php } ?>
	</table>
	<?php if ( $all_url && $total > count( $orders ) ) { ?>
		<p class="sunshine-customer-more">
			<a href="<?php echo esc_url( $all_url ); ?>">
				<?php
				/* translators: %d: number of orders */
				echo esc_html( sprintf( _n( 'View all %d order', 'View all %d orders', $total, 'sunshine-photo-cart' ), $total ) );
				?>
			</a>
		</p>
		<?php
	}
}

/**
 * When the customer was last seen: their last login or newest order, whichever is later. The
 * Analytics add-on adds their newest recorded activity.
 *
 * @param SPC_Customer $customer Customer.
 * @return int Unix time, 0 when never.
 */
function sunshine_get_customer_last_active( $customer ) {
	$last_active = 0;

	// Saved in site time (current_time( 'timestamp' )), so take off the site's offset.
	$last_login = (int) $customer->get_last_login();
	if ( $last_login ) {
		$last_active = $last_login - (int) ( (float) get_option( 'gmt_offset' ) * HOUR_IN_SECONDS );
	}

	$newest_order = get_posts(
		array(
			'post_type'      => 'sunshine-order',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_key'       => 'customer_id',
			'meta_value'     => $customer->get_id(),
		)
	);
	if ( $newest_order ) {
		$last_active = max( $last_active, (int) get_post_time( 'U', true, $newest_order[0] ) );
	}

	return (int) apply_filters( 'sunshine_customer_last_active', $last_active, $customer );
}

function sunshine_customer_page( $customer_id ) {
	$customer = new SPC_Customer( $customer_id );

	$user = get_userdata( $customer->get_id() );
	$meta = esc_html( $customer->get_email() );
	if ( $user && $user->user_registered ) {
		/* translators: %s: date the customer's account was made */
		$meta .= ' &middot; ' . esc_html( sprintf( __( 'Customer since %s', 'sunshine-photo-cart' ), wp_date( get_option( 'date_format' ), strtotime( $user->user_registered . ' +0000' ) ) ) );
	}

	sunshine_admin_customer_header(
		admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers' ),
		$customer->get_name(),
		$meta,
		array(
			admin_url( 'edit-comments.php?email=' . rawurlencode( $customer->get_email() ) ) => __( 'View Comments', 'sunshine-photo-cart' ),
			'mailto:' . $customer->get_email() => __( 'Send Email', 'sunshine-photo-cart' ),
			admin_url( 'user-edit.php?user_id=' . $customer->get_id() ) => __( 'Edit user', 'sunshine-photo-cart' ),
		)
	);

	$order_count = (int) $customer->get_order_count();
	$stats       = array(
		__( 'Orders', 'sunshine-photo-cart' ) => esc_html( $order_count ),
	);
	if ( $order_count ) {
		$stats[ __( 'Total', 'sunshine-photo-cart' ) ]     = sunshine_price( $customer->get_order_totals() );
		$stats[ __( 'Avg Order', 'sunshine-photo-cart' ) ] = sunshine_price( $customer->get_order_totals() / $order_count );
	}
	$stats[ __( 'Favorites', 'sunshine-photo-cart' ) ] = esc_html( $customer->get_favorites_count() );
	$last_active                                       = sunshine_get_customer_last_active( $customer );
	$stats[ __( 'Last active', 'sunshine-photo-cart' ) ] = $last_active ? esc_html( wp_date( get_option( 'date_format' ), $last_active ) ) : '&ndash;';
	sunshine_admin_customer_stats( $stats );
	?>

	<form method="post" action="<?php echo esc_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers&customer=' . $customer->get_id() ) ); ?>">

		<?php // Pressing Enter in a field clicks the form's first button: make that Save, not a button in a box above Credits (Resubscribe). ?>
		<button type="submit" class="sunshine-customer-default-submit" tabindex="-1" aria-hidden="true"></button>
		<?php
		wp_nonce_field( 'sunshine_customer_save', 'sunshine_customer_save' );

		$tabs = array(
			10 => 'profile',
			12 => 'credits',
			14 => 'galleries',
			20 => 'orders',
			30 => 'favorites',
			34 => 'terms',
			36 => 'protection',
			40 => 'activity',
		);
		$tabs = apply_filters( 'sunshine_customer_tabs', $tabs );
		$side = apply_filters( 'sunshine_customer_side_tabs', array( 'profile', 'credits', 'galleries', 'sessions' ) );
		sunshine_admin_customer_boxes( $tabs, $side, 'sunshine_customer_tab_', $customer );
		?>

	</form>

	<?php
}

add_action( 'admin_init', 'sunshine_customer_save' );
function sunshine_customer_save() {

	if ( ! isset( $_POST ) ) {
		return;
	}

	$post_data = wp_unslash( $_POST );

	if ( empty( $post_data['sunshine_customer_save'] ) || ! wp_verify_nonce( $post_data['sunshine_customer_save'], 'sunshine_customer_save' ) || ! current_user_can( 'sunshine_customers' ) ) {
		return;
	}

	$customer_id = sanitize_text_field( $_GET['customer'] );
	$customer    = new SPC_Customer( $customer_id );

	if ( isset( $_POST['credits'] ) ) {
		$customer->set_credits( sanitize_text_field( $post_data['credits'] ) );
	}

	do_action( 'sunshine_customer_save', $post_data, $customer );

	SPC()->notices->add_admin( 'customer_update', __( 'Customer has been updated', 'sunshine-photo-cart' ) );

}

add_action( 'sunshine_customer_tab_profile', 'sunshine_customer_tab_profile' );
function sunshine_customer_tab_profile( $customer ) {
	?>

	<h2 id="profile"><?php esc_html_e( 'Profile', 'sunshine-photo-cart' ); ?></h2>

	<h3><?php esc_html_e( 'Shipping Address', 'sunshine-photo-cart' ); ?></h3>
	<?php if ( $customer->has_shipping_address() ) { ?>
		<p><?php echo wp_kses_post( $customer->get_shipping_address_formatted() ); ?></p>
	<?php } else { ?>
		<p class="sunshine-customer-note"><?php esc_html_e( 'No shipping address collected for this customer', 'sunshine-photo-cart' ); ?></p>
	<?php } ?>

	<h3><?php esc_html_e( 'Billing Address', 'sunshine-photo-cart' ); ?></h3>
	<?php if ( $customer->has_billing_address() ) { ?>
		<p><?php echo wp_kses_post( $customer->get_billing_address_formatted() ); ?></p>
	<?php } else { ?>
		<p class="sunshine-customer-note"><?php esc_html_e( 'No billing address collected for this customer', 'sunshine-photo-cart' ); ?></p>
	<?php } ?>

	<?php
}

add_action( 'sunshine_customer_tab_credits', 'sunshine_customer_tab_credits' );
/**
 * The Credits box. Add-ons add their own credit fields to it (Digital Downloads adds download
 * credits); the one Save button comes last.
 *
 * @param SPC_Customer $customer Customer.
 */
function sunshine_customer_tab_credits( $customer ) {
	?>
	<h2 id="credits"><?php esc_html_e( 'Credits', 'sunshine-photo-cart' ); ?></h2>
	<p class="sunshine-customer-field">
		<label for="sunshine-customer-credits"><?php esc_html_e( 'Credits', 'sunshine-photo-cart' ); ?></label>
		<input type="number" name="credits" id="sunshine-customer-credits" value="<?php echo esc_attr( $customer->get_credits() ); ?>" min="0" step=".01" />
	</p>
	<?php
}

add_action( 'sunshine_customer_tab_credits', 'sunshine_customer_tab_credits_save', 100 );
/**
 * Save button for every field in the Credits box.
 */
function sunshine_customer_tab_credits_save() {
	?>
	<p><button type="submit" id="sunshine-customer-save-credits" class="button"><?php esc_html_e( 'Save credits', 'sunshine-photo-cart' ); ?></button></p>
	<?php
}

add_action( 'sunshine_customer_tab_galleries', 'sunshine_customer_tab_galleries' );
/**
 * Private galleries the customer is assigned to.
 *
 * @param SPC_Customer $customer Customer.
 */
function sunshine_customer_tab_galleries( $customer ) {
	$galleries = $customer->get_galleries();
	if ( ! $galleries ) {
		return;
	}
	?>
	<h2 id="galleries"><?php esc_html_e( 'Assigned Private Galleries', 'sunshine-photo-cart' ); ?> (<?php echo esc_html( count( $galleries ) ); ?>)</h2>
	<?php
	sunshine_admin_customer_galleries_table( $galleries, $customer->get_email() );
}

/**
 * Who a customer's records are saved under. By email, so records made as a guest before the
 * account existed show too. An email also finds every record saved under this account.
 *
 * @param SPC_Customer $customer Customer.
 * @return array
 */
function sunshine_admin_customer_records_for( $customer ) {
	return $customer->get_email() ? array( 'email' => $customer->get_email() ) : array( 'user_id' => $customer->get_id() );
}

add_action( 'sunshine_customer_tab_terms', 'sunshine_customer_tab_terms' );
/**
 * Gallery terms the customer agreed to.
 *
 * @param SPC_Customer $customer Customer.
 */
function sunshine_customer_tab_terms( $customer ) {
	sunshine_admin_customer_terms_box( sunshine_admin_customer_records_for( $customer ) );
}

add_action( 'sunshine_customer_tab_protection', 'sunshine_customer_tab_protection' );
/**
 * The customer's tries to screenshot, save or print photos.
 *
 * @param SPC_Customer $customer Customer.
 */
function sunshine_customer_tab_protection( $customer ) {
	sunshine_admin_customer_protection_box( sunshine_admin_customer_records_for( $customer ) );
}

add_action( 'sunshine_customer_tab_orders', 'sunshine_customer_tab_orders' );
function sunshine_customer_tab_orders( $customer ) {
	$orders = $customer->get_orders();
	?>

	<h2 id="orders"><?php esc_html_e( 'Orders', 'sunshine-photo-cart' ); ?> (<?php echo esc_html( count( $orders ) ); ?>)</h2>

	<?php
	sunshine_admin_orders_table( $orders, 5, admin_url( 'edit.php?post_type=sunshine-order&customer=' . $customer->get_id() ) );
}

add_action( 'sunshine_customer_tab_favorites', 'sunshine_customer_tab_favorites' );
function sunshine_customer_tab_favorites( $customer ) {
	$images = $customer->get_favorites();
	if ( empty( $images ) ) {
		return;
	}
	$galleries  = array();
	$file_names = array();
	foreach ( $images as $image ) {
		$gallery_id = $image->get_gallery_id();
		if ( ! empty( $gallery_id ) ) {
			$galleries[ $gallery_id ] = $image->get_gallery_name();
		}
		$file_names[] = $image->get_file_name();
	}
	?>

	<h2 id="favorites">
		<span><?php esc_html_e( 'Favorites', 'sunshine-photo-cart' ); ?> (<?php echo esc_html( count( $images ) ); ?>)</span>
		<span class="sunshine-customer-tools">
			<?php
			if ( count( $galleries ) > 1 ) {
				echo '<select id="sunshine-customer-favorites-gallery"><option value="">' . esc_html__( 'Filter by gallery', 'sunshine-photo-cart' ) . '</option>';
				foreach ( $galleries as $id => $name ) {
					echo '<option value="' . esc_attr( $id ) . '">' . esc_html( $name ) . '</option>';
				}
				echo '</select>';
			}
			?>
			<button type="button" id="copy-filenames" class="button" data-filenames="<?php echo esc_attr( join( ',', $file_names ) ); ?>" data-copied="<?php esc_attr_e( 'Copied!', 'sunshine-photo-cart' ); ?>"><?php esc_html_e( 'Copy file names', 'sunshine-photo-cart' ); ?></button>
		</span>
	</h2>

	<div id="sunshine-customer-favorites">
	<?php
	foreach ( $images as $image ) {
		echo '<div class="sunshine-customer-favorite-image" data-gallery="' . esc_attr( $image->get_gallery_id() ) . '">';
		$image->output();
		echo '<span>' . esc_html( $image->get_file_name() ) . '</span>';
		if ( $image->get_gallery_id() ) {
			echo '<em><a href="' . esc_url( admin_url( 'post.php?post=' . $image->get_gallery_id() . '&action=edit' ) ) . '">' . esc_html( $image->get_gallery_name() ) . '</a></em>';
		}
		echo '</div>';
	}
	?>
	</div>
	<script>
	jQuery( function( $ ) {
		$( '#sunshine-customer-favorites-gallery' ).on( 'change', function() {
			var gallery = $( this ).val();
			$( '.sunshine-customer-favorite-image' ).toggle( ! gallery );
			if ( gallery ) {
				$( '.sunshine-customer-favorite-image[data-gallery="' + gallery + '"]' ).show();
			}
		} );
		$( '#copy-filenames' ).on( 'click', function() {
			var button = $( this ), text = String( button.data( 'filenames' ) );
			var done = function() { button.text( button.data( 'copied' ) ); };
			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( text ).then( done );
				return;
			}
			// Sites without https have no clipboard access: copy from a field instead.
			var field = $( '<textarea>' ).val( text ).css( { position: 'fixed', top: 0, left: '-9999px' } ).appendTo( 'body' );
			field.trigger( 'select' );
			document.execCommand( 'copy' );
			field.remove();
			done();
		} );
	} );
	</script>
	<?php
}

add_action( 'sunshine_customer_tab_activity', 'sunshine_customer_tab_activity' );
function sunshine_customer_tab_activity( $customer ) {
	?>

	<?php if ( ! is_sunshine_addon_active( 'analytics' ) && ! SPC()->promos_hidden() ) { ?>

		<h2 id="activity">Get the Advanced Reports & Customer Activity Add-on!</h2>

		<p style="font-size: 18px;">Upgrade to see exactly what and when this customer interacts with your galleries including:</p>
		<ul style="font-size: 18px;" class="sunshine-check-list">
			<li>Viewing galleries and images</li>
			<li>Adding to favorites</li>
			<li>Sharing an image</li>
			<li>Adding to cart</li>
			<li>Making a purchase</li>
		</ul>
		<p style="font-size: 18px;"><strong>ALSO!</strong> Get additional advanced reports to see your most popular products, images, galleries, and more!</p>
		<?php if ( SPC()->is_pro() ) { ?>
			<p align="center"><a href="<?php echo esc_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-addons' ) ); ?>" class="button-primary">See your add-ons</a></p>
		<?php } else { ?>
			<p align="center"><a href="https://www.sunshinephotocart.com/addon/analytics/" target="_blank" class="button-primary">View details</a></p>
		<?php } ?>

	<?php } ?>


	<?php
}

add_filter( 'comments_clauses', 'sunshine_filter_comments_by_email', 10, 2 );
function sunshine_filter_comments_by_email( $clauses, $query ) {
	if ( ! is_admin() || ! isset( $_GET['email'] ) ) {
		return $clauses;
	}
	global $wpdb;
	$email             = sanitize_email( $_GET['email'] );
	$clauses['where'] .= $wpdb->prepare( ' AND comment_author_email = %s', $email );
	return $clauses;
}
