<?php
/**
 * The address part for the order received page, like "receipt" in /checkout/receipt/42.
 *
 * Every place that builds, registers or reads that address uses this, so they can't disagree
 * when the setting is empty.
 */
function sunshine_get_order_received_endpoint() {
	return SPC()->get_option( 'endpoint_order_received', SUNSHINE_PHOTO_CART_ORDER_RECEIVED_ENDPOINT );
}

function sunshine_get_orders( $args = array(), $mode = 'live' ) {

	$orders = get_posts( sunshine_get_order_query_args( $args, $mode ) );
	return array_map( 'sunshine_get_order', $orders );

}

/**
 * Order IDs only, without building an SPC_Order for each one.
 *
 * Every SPC_Order loads and unserializes all of its post meta on construction,
 * so anything that only needs to count orders or drive a secondary query should
 * use this instead of sunshine_get_orders(). Takes the same arguments.
 */
function sunshine_get_order_ids( $args = array(), $mode = 'live' ) {

	$args           = sunshine_get_order_query_args( $args, $mode );
	$args['fields'] = 'ids';

	return array_map( 'intval', get_posts( $args ) );

}

/**
 * Translate the friendly sunshine_get_orders() arguments into WP_Query arguments.
 */
function sunshine_get_order_query_args( $args = array(), $mode = 'live' ) {

	$defaults = array(
		'nopaging'   => ( empty( $args['posts_per_page'] ) ) ? true : false,
		'date_query' => array( 'inclusive' => true ),
		'meta_query' => array(
			'mode' => array(
				'key'   => 'mode',
				'value' => $mode,
			),
		),
	);

	if ( $mode == 'all' ) {
		// Remove meta query for mode as we don't care what type it is.
		unset( $defaults['meta_query'] );
	}

	$args = wp_parse_args( $args, $defaults );

	$args['post_type'] = 'sunshine-order'; // Make sure we always get this post type

	if ( ! empty( $args['status'] ) ) {
		$args['tax_query'] = array(
			array(
				'taxonomy' => 'sunshine-order-status',
				'field'    => 'slug',
				'terms'    => $args['status'],
				'operator' => 'IN',
			),
		);
		unset( $args['status'] );
	}

	if ( ! empty( $args['year'] ) ) {
		$args['date_query']['year'] = $args['year'];
		unset( $args['year'] );
	}
	if ( ! empty( $args['month'] ) ) {
		$args['date_query']['month'] = $args['month'];
		unset( $args['month'] );
	}

	if ( ! empty( $args['before'] ) ) {
		if ( is_array( $args['before'] ) ) {
			$args['date_query']['inclusive'] = true;
			$args['date_query']['before']    = array(
				'year'  => ( ! empty( $args['before']['year'] ) ? $args['before']['year'] : '' ),
				'month' => ( ! empty( $args['before']['month'] ) ? $args['before']['month'] : '' ),
				'day'   => ( ! empty( $args['before']['day'] ) ? $args['before']['day'] : '' ),
			);
		}
		unset( $args['before'] );
	}

	if ( ! empty( $args['after'] ) ) {
		if ( is_array( $args['after'] ) ) {
			$args['date_query']['inclusive'] = true;
			$args['date_query']['after']     = array(
				'year'  => ( ! empty( $args['after']['year'] ) ? $args['after']['year'] : '' ),
				'month' => ( ! empty( $args['after']['month'] ) ? $args['after']['month'] : '' ),
				'day'   => ( ! empty( $args['after']['day'] ) ? $args['after']['day'] : '' ),
			);
		}
		unset( $args['after'] );
	}

	$args = apply_filters( 'sunshine_get_order_args', $args );

	return $args;

}

function sunshine_get_order( $order_id = 0 ) {
	return new SPC_Order( $order_id );
}

/**
 * The order with a given order number, the one customers see as "Order #1234". A store using
 * Settings' next order number keeps that number in order_number; other orders use their ID.
 *
 * @param int|string $number The order number.
 * @return SPC_Order|false
 */
function sunshine_get_order_by_number( $number ) {
	$number = absint( $number );
	if ( ! $number ) {
		return false;
	}
	$ids = get_posts(
		array(
			'post_type'      => 'sunshine-order',
			'post_status'    => 'any',
			'fields'         => 'ids',
			'posts_per_page' => 2,
			'meta_key'       => 'order_number', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_key
			'meta_value'     => $number, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_query_meta_value
		)
	);
	if ( 1 === count( $ids ) ) {
		return new SPC_Order( $ids[0] );
	}
	if ( 'sunshine-order' === get_post_type( $number ) && ! get_post_meta( $number, 'order_number', true ) ) {
		return new SPC_Order( $number );
	}
	return false;
}

function sunshine_get_order_statuses( $format = 'key' ) {
	$terms = get_terms(
		array(
			'taxonomy'   => 'sunshine-order-status',
			'hide_empty' => false,
		)
	);
	if ( ! empty( $terms ) ) {
		$statuses = array();
		foreach ( $terms as $term ) {
			if ( $format == 'key' ) {
				$statuses[ $term->slug ] = $term->slug;
			} elseif ( $format == 'object' ) {
				$statuses[ $term->slug ] = new SPC_Order_Status( $term );
			}
		}
		return $statuses;
	}
	return false;
}

function sunshine_order_status_is_valid( $status ) {
	$statuses = sunshine_get_order_statuses();
	if ( ! empty( $statuses ) && is_array( $statuses ) && array_key_exists( $status, $statuses ) ) {
		return true;
	}
	return false;
}


function sunshine_get_order_status_by_id( $id ) {
	$statuses = sunshine_get_order_statuses( 'object' );
	if ( array_key_exists( $id, $statuses ) ) {
		return $statuses[ $id ];
	}
	return false;
}

function sunshine_order_statuses_needs_payment() {
	return apply_filters( 'sunshine_order_statuses_needs_payment', array( 'pending' ) );
}


function sunshine_order_statuses_paid() {
	return apply_filters( 'sunshine_order_statuses_paid', array( 'new', 'processing', 'pickup', 'shipped' ) );
}

function sunshine_order_is_paid( $status ) {
	$paid_statuses = sunshine_order_statuses_paid();
	if ( in_array( $status, $paid_statuses ) ) {
		return true;
	}
	return false;
}

/**
 * An order marked paid by hand (a cheque, a charge approved after a review, a payment
 * notice that never arrived) is finished the same way checkout finishes a paid order, so
 * its gift card, store credit and code uses are taken and the receipt is sent. Orders
 * finished already are left alone. Call this right after set_status().
 *
 * @param SPC_Order $order      The order whose status was just changed.
 * @param string    $old_status The status it had before. An order that was already paid is
 *                              left alone, so moving from one paid status to another (Processing
 *                              to Shipped) never finishes an older order a second time.
 */
function sunshine_order_finish_if_paid( $order, $old_status = '' ) {
	if ( $old_status && sunshine_order_is_paid( $old_status ) ) {
		return;
	}
	if ( sunshine_order_is_paid( $order->get_status() ) && ! $order->get_meta_value( 'post_processed' ) ) {
		$order->add_log( __( 'Order finished after being marked paid by hand', 'sunshine-photo-cart' ) );
		SPC()->cart->post_process_order( $order, false );
	}
}

/**
 * Payment methods call this when they refuse a payment, payment notice or confirmation because
 * it doesn't pay the order: wrong amount, wrong currency, made for another order, paid to another
 * account, or it couldn't be confirmed. They add their own order note first; this only tells
 * anything listening, like the Admin Payment Problem email.
 *
 * @param SPC_Order $order             The order.
 * @param string    $reason            Why the payment was refused, in plain words.
 * @param string    $payment_method_id The payment method's ID.
 * @param string    $type              'mismatch' when a payment didn't match the order (the
 *                                     customer may have paid), or 'declined' when the payment
 *                                     service says it was declined, cancelled, failed or expired.
 */
function sunshine_order_payment_problem( $order, $reason, $payment_method_id = '', $type = 'mismatch' ) {
	do_action( 'sunshine_order_payment_problem', $order, $reason, $payment_method_id, $type );
}

function sunshine_order_statuses_completed() {
	return apply_filters( 'sunshine_order_statuses_completed', array( 'pickup', 'shipped' ) );
}

/**
 * Sums refund amounts across a set of orders.
 *
 * Refunds are stored on each order as the `refunds` postmeta — a serialized
 * array of refund records (amount, reason, date, tx_id). Pulls all refund
 * records for the given orders in one query and sums their amounts.
 *
 * Returns 0 for orders that have never been refunded. Used by the admin
 * dashboard, tracking telemetry, and any other revenue calculation that
 * needs to report NET revenue (gross paid minus refunds returned).
 *
 * @param int[] $order_ids
 *
 * @return float Total refunded amount across the given orders.
 */
function sunshine_get_orders_refund_total( array $order_ids ) {
	$order_ids = array_values( array_filter( array_map( 'intval', $order_ids ) ) );
	if ( empty( $order_ids ) ) {
		return 0.0;
	}

	global $wpdb;
	$placeholders = implode( ',', array_fill( 0, count( $order_ids ), '%d' ) );
	$rows         = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT meta_value FROM {$wpdb->postmeta}
			 WHERE meta_key = 'refunds' AND post_id IN ({$placeholders})",
			$order_ids
		)
	);

	$total = 0.0;
	foreach ( (array) $rows as $row ) {
		$refunds = maybe_unserialize( $row->meta_value );
		if ( ! is_array( $refunds ) ) {
			continue;
		}
		foreach ( $refunds as $refund ) {
			if ( is_array( $refund ) && isset( $refund['amount'] ) ) {
				$total += (float) $refund['amount'];
			}
		}
	}
	return $total;
}

function sunshine_order_is_completed( $status ) {
	$completed_statuses = sunshine_order_statuses_completed();
	if ( in_array( $status, $completed_statuses ) ) {
		return true;
	}
	return false;
}

function sunshine_generate_order_key( $key = '' ) {
	if ( '' === $key ) {
		$key = wp_generate_password( 13, false );
	}

	return 'spc_' . apply_filters( 'sunshine_generate_order_key', 'order_' . $key );
}

/**
 * Give back the store credit an order used when the order is refunded or cancelled.
 *
 * Credit is taken when an order is finished (post_processed), so only finished orders give
 * any back, and only once, even when the status changes between Refunded and Cancelled.
 *
 * @param string    $status The new order status.
 * @param SPC_Order $order  The order.
 */
function sunshine_order_return_credits( $status, $order ) {
	if ( ! in_array( $status, array( 'refunded', 'cancelled' ), true ) ) {
		return;
	}
	$credits = (float) $order->get_credits();
	if ( $credits <= 0 || ! $order->get_meta_value( 'post_processed' ) ) {
		return;
	}
	$customer = $order->get_customer();
	if ( empty( $customer ) ) {
		return;
	}
	// Unique meta: if two requests change the status at once, only one can add it.
	if ( ! add_post_meta( $order->get_id(), 'credits_returned', current_time( 'timestamp' ), true ) ) {
		return;
	}
	$customer->increase_credits( $credits );
	/* translators: %s is the store credit amount given back to the customer */
	$order->add_log( sprintf( __( '%s of store credit given back to the customer', 'sunshine-photo-cart' ), sunshine_price( $credits ) ) );
}
add_action( 'sunshine_order_status_change', 'sunshine_order_return_credits', 10, 2 );

/**
 * Whether an order counts toward sales totals (dashboard, weekly Summary email).
 *
 * Paid orders always count. A Refunded order counts too while money is left on it
 * after its refunds, because some payment methods mark an order Refunded even when
 * only part of it was given back.
 *
 * @param string $status               Order status slug.
 * @param float  $total_after_refunds  Order total less its refunds.
 *
 * @return bool
 */
function sunshine_order_counts_in_sales( $status, $total_after_refunds ) {
	if ( sunshine_order_is_paid( $status ) ) {
		return true;
	}
	// Refunds made in parts can leave a tiny float left over; payment methods call anything under
	// half a cent fully refunded, so this does too.
	return ( 'refunded' === $status && $total_after_refunds >= 0.005 );
}

/**
 * The statuses an order can have and still count toward sales totals. Use with
 * sunshine_order_counts_in_sales() to leave out Refunded orders with nothing left.
 *
 * @return string[]
 */
function sunshine_order_statuses_sales() {
	return array_unique( array_merge( sunshine_order_statuses_paid(), array( 'refunded' ) ) );
}

/**
 * Forget the dashboard's saved sales numbers, so the next look at the dashboard
 * works them out again. Runs whenever an order is made, changes status or gets
 * a refund, wherever that happens (checkout, payment webhooks, admin).
 */
function sunshine_clear_dashboard_stats() {
	delete_transient( 'sunshine-dashboard-sales' );
}
add_action( 'sunshine_order_create', 'sunshine_clear_dashboard_stats' );
/**
 * A customer's order count and totals include only orders that count as sales, so they change
 * when an order becomes paid (an offline payment marked paid by hand), stops being paid, or is
 * refunded (a refunded order still counts while some money was kept).
 *
 * @param string    $new_status New status.
 * @param SPC_Order $order      The order.
 * @param string    $old_status Status before.
 */
function sunshine_order_status_recalculate_customer( $new_status, $order, $old_status = '' ) {
	if ( sunshine_order_is_paid( $new_status ) === sunshine_order_is_paid( $old_status ) && 'refunded' !== $new_status && 'refunded' !== $old_status ) {
		return;
	}
	$customer = $order->get_customer();
	if ( $customer ) {
		$customer->recalculate_stats();
	}
}
add_action( 'sunshine_order_status_change', 'sunshine_order_status_recalculate_customer', 10, 3 );

add_action( 'sunshine_order_status_change', 'sunshine_clear_dashboard_stats' );
add_action( 'sunshine_order_refund', 'sunshine_clear_dashboard_stats' );

/**
 * Remove an order's lines and their meta when the order itself is deleted.
 *
 * Runs wherever the order is deleted (admin, payment cancel links, emptying the
 * trash on a schedule, the REST API), not only in the admin. The line tables have no
 * foreign keys, so the meta rows have to be removed here too.
 *
 * @param int $post_id Post being deleted.
 */
function sunshine_delete_order_lines( $post_id ) {
	global $wpdb;
	if ( 'sunshine-order' !== get_post_type( $post_id ) ) {
		return;
	}
	$item_ids = $wpdb->get_col( $wpdb->prepare( "SELECT order_item_id FROM {$wpdb->prefix}sunshine_order_items WHERE order_id = %d", $post_id ) );
	if ( empty( $item_ids ) ) {
		return;
	}
	$placeholders = implode( ',', array_fill( 0, count( $item_ids ), '%d' ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}sunshine_order_itemmeta WHERE order_item_id IN ({$placeholders})", $item_ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	$wpdb->delete( $wpdb->prefix . 'sunshine_order_items', array( 'order_id' => $post_id ), array( '%d' ) );
}
add_action( 'before_delete_post', 'sunshine_delete_order_lines' );

/**
 * Carriers whose tracking page can be linked from the tracking number alone, as name => link,
 * with %s where the number goes.
 *
 * @return array
 */
function sunshine_get_tracking_carriers() {
	$carriers = array(
		'UPS'   => 'https://www.ups.com/track?tracknum=%s',
		'USPS'  => 'https://tools.usps.com/go/TrackConfirmAction?tLabels=%s',
		'FedEx' => 'https://www.fedex.com/fedextrack/?trknbr=%s',
		'DHL'   => 'https://www.dhl.com/global-en/home/tracking.html?tracking-id=%s',
	);
	return apply_filters( 'sunshine_tracking_carriers', $carriers );
}

/**
 * The name in sunshine_get_tracking_carriers() that matches a carrier, ignoring case.
 *
 * @param string $carrier Carrier name.
 * @return string The matching name, or '' when there's no link for it.
 */
function sunshine_get_tracking_carrier( $carrier ) {
	foreach ( array_keys( sunshine_get_tracking_carriers() ) as $name ) {
		if ( 0 === strcasecmp( $name, trim( (string) $carrier ) ) ) {
			return $name;
		}
	}
	return '';
}

/**
 * The link to track a package: the one saved with it, or one built from its carrier and number.
 *
 * @param array $package A package from SPC_Order::get_tracking().
 * @return string
 */
function sunshine_get_tracking_url( $package ) {
	if ( ! empty( $package['tracking_url'] ) ) {
		return $package['tracking_url'];
	}
	if ( empty( $package['carrier'] ) || empty( $package['tracking_number'] ) ) {
		return '';
	}
	$carriers = sunshine_get_tracking_carriers();
	$name     = sunshine_get_tracking_carrier( $package['carrier'] );
	return $name ? sprintf( $carriers[ $name ], rawurlencode( trim( $package['tracking_number'] ) ) ) : '';
}

/**
 * The carrier a tracking number or a carrier's name points to, for text from a shipping app such
 * as "USPS Priority Mail", "fedex_ground" or "stamps_com". When the text names none of
 * sunshine_get_tracking_carriers(), the number's pattern is tried.
 *
 * @param string $text   Carrier or service name, can be empty.
 * @param string $number Tracking number, can be empty.
 * @return string A name from sunshine_get_tracking_carriers(), or ''.
 */
function sunshine_guess_tracking_carrier( $text, $number = '' ) {
	$name = sunshine_get_tracking_carrier( $text );
	if ( $name ) {
		return $name;
	}
	$words = array(
		'USPS'  => array( 'usps', 'stampscom', 'postalservice' ),
		'FedEx' => array( 'fedex' ),
		'DHL'   => array( 'dhl' ),
		'UPS'   => array( 'ups' ),
	);
	$plain = preg_replace( '/[^a-z]/', '', strtolower( (string) $text ) );
	foreach ( $words as $carrier => $list ) {
		foreach ( $list as $word ) {
			if ( '' !== $plain && 0 === strpos( $plain, $word ) ) {
				return sunshine_get_tracking_carrier( $carrier );
			}
		}
	}
	if ( '' !== trim( (string) $text ) ) {
		return '';
	}
	$number   = strtoupper( preg_replace( '/\s+/', '', (string) $number ) );
	$patterns = array(
		'UPS'   => '/^1Z[0-9A-Z]{16}$/',
		'USPS'  => '/^(420\d{5})?9[1-5]\d{18,24}$/',
		'FedEx' => '/^(\d{12}|\d{15})$/',
		'DHL'   => '/^\d{10}$/',
	);
	foreach ( $patterns as $carrier => $pattern ) {
		if ( preg_match( $pattern, $number ) ) {
			return sunshine_get_tracking_carrier( $carrier );
		}
	}
	return '';
}

/**
 * Whether an order is at a point where tracking means something: not waiting for payment, and
 * not failed, cancelled or refunded.
 *
 * @param SPC_Order $order The order.
 * @return bool
 */
function sunshine_order_can_show_tracking( $order ) {
	return ! in_array( $order->get_status(), array( 'pending', 'failed', 'cancelled', 'refunded' ), true );
}

/**
 * Tracking in the Order Status Update email and a resent receipt, when the order has some. Left
 * out while an order is waiting for payment, or once it failed, was cancelled or refunded.
 *
 * @param SPC_Order $order The order.
 */
function sunshine_email_order_tracking( $order ) {
	$tracking = $order->get_tracking();
	if ( empty( $tracking ) || ! sunshine_order_can_show_tracking( $order ) ) {
		return;
	}
	sunshine_get_template( 'email/order-tracking', array( 'tracking' => $tracking ) );
}
add_action( 'sunshine_email_order_status', 'sunshine_email_order_tracking' );
add_action( 'sunshine_email_order_receipt', 'sunshine_email_order_tracking' );
