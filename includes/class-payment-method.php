<?php
class SPC_Payment_Method {

	public $id;
	protected $active;
	protected $name;
	protected $description;
	protected $class;
	protected $can_be_enabled        = true;
	protected $needs_billing_address = false;

	// Gateways that collect an application fee name the add-on that removes it.
	protected $fee_addon_slug = '';
	protected $fee_addon_plan = 'plus';
	protected $fee_addon_name = '';

	public function __construct() {
		$this->init();
		// add_filter( 'sunshine_payment_methods', array( $this, 'register' ) );

		if ( is_admin() && ! ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
			add_filter( 'sunshine_options_payment_method_' . $this->id, array( $this, 'default_options' ), 1 );
			add_filter( 'sunshine_options_payment_method_' . $this->id, array( $this, 'options' ), 10 );
		}

		add_filter( 'sunshine_create_order_status', array( $this, 'create_order_status' ), 10, 2 );
		add_filter( 'sunshine_order_transaction_url', array( $this, 'get_transaction_url' ) );
		add_filter( 'sunshine_checkout_create_order_mode', array( $this, 'mode' ), 10, 2 );
		add_filter( 'sunshine_checkout_needs_billing_address', array( $this, 'checkout_needs_billing_address' ), 10, 2 );

		if ( is_admin() && $this->fee_addon_slug ) {
			add_action( 'sunshine_admin_order_totals', array( $this, 'admin_order_application_fee' ), 5 );
			add_action( 'admin_init', array( $this, 'maybe_add_application_fee_notice' ) );
		}
	}

	public function init() { }

	/*
	public function register( $payment_methods = array() ) {
		if ( !empty( $this->id ) && !empty( $this->class ) ) {
			$payment_methods[] = $this->class;
		}
		return $payment_methods;
	}
	*/

	// Every payment method will at least have these options
	public function default_options( $fields ) {
		$fields[10] = array(
			'id'          => $this->id . '_header',
			'name'        => $this->name,
			'type'        => 'header',
			'description' => '',
		);
		$fields[20] = array(
			'name'        => __( 'Name', 'sunshine-photo-cart' ),
			'id'          => $this->id . '_name',
			'type'        => 'text',
			'description' => __( 'Name displayed on the checkout page to the customer', 'sunshine-photo-cart' ),
			'placeholder' => $this->name,
		);
		$fields[30] = array(
			'name'        => __( 'Description', 'sunshine-photo-cart' ),
			'id'          => $this->id . '_description',
			'type'        => 'text',
			'description' => __( 'Description displayed on the checkout page to the customer', 'sunshine-photo-cart' ),
			'placeholder' => $this->description,
		);
		$fields[40] = array(
			'name'          => __( 'Fees', 'sunshine-photo-cart' ),
			'id'            => $this->id . '_fee',
			'type'          => 'radio',
			'description'   => __( 'Fees added to the order for using this payment method', 'sunshine-photo-cart' ),
			'options'       => array(
				'none'    => __( 'No added fees', 'sunshine-photo-cart' ),
				'percent' => __( 'Percentage of total order', 'sunshine-photo-cart' ),
				'amount'  => __( 'Fixed amount', 'sunshine-photo-cart' ),
			),
			'documentation' => 'https://www.sunshinephotocart.com/docs/payment-gateway-fees/',
		);
		$fields[41] = array(
			'name'        => __( 'Fee Name', 'sunshine-photo-cart' ),
			'id'          => $this->id . '_fee_name',
			'type'        => 'text',
			'description' => __( 'What description shown to customer at checkout', 'sunshine-photo-cart' ),
			'conditions'  => array(
				array(
					'compare' => '==',
					'value'   => 'none',
					'field'   => $this->id . '_fee',
					'action'  => 'hide',
				),
			),
		);
		$fields[42] = array(
			'name'       => __( 'Fee Amount', 'sunshine-photo-cart' ),
			'id'         => $this->id . '_fee_amount',
			'type'       => 'number',
			'step'       => '.01',
			'conditions' => array(
				array(
					'compare' => '==',
					'value'   => 'none',
					'field'   => $this->id . '_fee',
					'action'  => 'hide',
				),
			),
		);
		return $fields;
	}

	public function create_order_status( $status, $order ) {
		return $status;
	}

	public function options( $options ) {
		return $options;
	}

	public function get_option( $key ) {
		return SPC()->get_option( $this->id . '_' . $key );
	}

	public function update_option( $key, $value ) {
		return SPC()->update_option( $this->id . '_' . $key, $value );
	}

	public function set_id( $id ) {
		$this->id = sanitize_key( $id );
	}

	public function get_id() {
		return $this->id;
	}

	public function set_name( $name ) {
		$this->name = sanitize_text_field( $name );
	}

	public function get_name() {
		$custom_name = $this->get_option( 'name' );
		if ( ! empty( $custom_name ) ) {
			return $custom_name;
		}
		return $this->name;
	}

	public function set_description( $description ) {
		$this->description = esc_html( $description );
	}

	public function get_description() {
		$custom_description = $this->get_option( 'description' );
		if ( ! empty( $custom_description ) ) {
			return $custom_description;
		}
		return $this->description;
	}

	public function is_active() {
		$active = $this->get_option( 'active' );
		if ( ! empty( $active ) ) {
			return true;
		}
		return false;
	}

	private function get_mode() {
		return $this->get_option( 'mode' );
	}

	public function get_mode_value() {
		return ( $this->get_mode() == 'live' ) ? 'live' : 'test';
	}

	public function is_allowed() {
		return $this->is_active();
	}

	public function can_be_enabled() {
		return $this->can_be_enabled;
	}

	public function needs_billing_address() {
		return $this->needs_billing_address;
	}

	/**
	 * Tell the checkout to collect a billing address when this payment method needs one.
	 *
	 * A payment method only has to set $needs_billing_address to true -- the checkout never
	 * needs to know which ones those are, so an add-on gateway can declare it the same way
	 * the built in ones do.
	 *
	 * The customer does not choose a payment method until the last step, which is after the
	 * billing address would be asked for, so any available method needing one means it is
	 * collected for all of them.
	 *
	 * @param bool     $needs_billing_address Whether the checkout already needs one.
	 * @param SPC_Cart $cart                  The cart being checked out.
	 * @return bool
	 */
	public function checkout_needs_billing_address( $needs_billing_address, $cart = null ) {

		if ( $needs_billing_address || ! $this->needs_billing_address() ) {
			return $needs_billing_address;
		}

		// Checked against the allowed list rather than is_allowed() directly, so a method a
		// site has filtered out of checkout does not still ask for an address.
		if ( ! array_key_exists( $this->id, (array) sunshine_get_allowed_payment_methods() ) ) {
			return $needs_billing_address;
		}

		// Nothing to pay means no payment method is used, so none of them need an address.
		if ( $cart && $cart->get_total() <= 0 ) {
			return $needs_billing_address;
		}

		return true;
	}

	public function get_transaction_id( $order ) {
		return false;
	}

	public function get_transaction_url( $order ) {
		return false;
	}

	public function mode( $mode, $order ) {
		return $mode;
	}

	/**
	 * Email the customer their updated receipt after a refund, when "Notify customer via email"
	 * was ticked on this payment method's refund form on the order screen.
	 *
	 * @param SPC_Order $order The refunded order.
	 */
	public function maybe_notify_refund( $order ) {
		if ( empty( $_POST[ $this->id . '_refund_notify' ] ) ) {
			return;
		}
		$order->notify( false );
		SPC()->notices->add_admin( $this->id . '_refund_notify_' . $order->get_id(), __( 'Customer sent email about refund', 'sunshine-photo-cart' ) );
	}

	/**
	 * Refunds the payment company has given on this order's payment, wherever they were started.
	 * Failed and cancelled ones are left out. A payment method that can look them up overrides this.
	 *
	 * @param SPC_Order $order The order.
	 * @return array[]|false Each has id, amount and date (Unix time). False when the payment company
	 *                       could not be asked.
	 */
	protected function fetch_gateway_refunds( $order ) {
		return array();
	}

	/**
	 * Record refunds made on the payment company's own site on the order. Each one is recorded once,
	 * by its ID there. A refund on the order that has no ID (made before IDs were kept, or recorded
	 * by hand) stands for one of the same amount, so that one isn't recorded again.
	 *
	 * @param int $order_id The order.
	 * @return bool False when it could not be checked and should be tried again.
	 */
	public function sync_gateway_refunds( $order_id ) {
		if ( ! $this->lock_gateway_refunds( $order_id ) ) {
			return false;
		}
		$order = new SPC_Order( $order_id );
		$mode  = $order->get_meta_value( 'mode' );
		if ( $order->get_payment_method() !== $this->id
			|| in_array( $order->get_status(), array( 'pending', 'failed' ), true ) // Never paid.
			|| ( $mode && $mode !== $this->get_mode_value() ) // Paid in the other account, live or test.
			|| $order->get_total_minus_refunds() < 0.005
		) {
			$this->unlock_gateway_refunds( $order_id );
			return true;
		}

		$refunds = $this->fetch_gateway_refunds( $order );
		if ( false === $refunds ) {
			$this->unlock_gateway_refunds( $order_id );
			SPC()->log( $this->id . ': could not look up refunds for order ' . $order_id );
			return false;
		}

		$recorded  = $this->get_recorded_refund_ids( $order );
		$untracked = array(); // Amounts on the order that no recorded ID stands for.
		$rows      = $order->get_refunds();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$untracked[] = number_format( (float) $row['amount'], 3, '.', '' );
		}
		$new = array();
		foreach ( $refunds as $refund ) {
			if ( ! in_array( $refund['id'], $recorded, true ) ) {
				$new[] = $refund;
				continue;
			}
			$match = array_search( number_format( $refund['amount'], 3, '.', '' ), $untracked, true );
			if ( false !== $match ) {
				unset( $untracked[ $match ] );
			}
		}

		foreach ( $new as $refund ) {
			$match = array_search( number_format( $refund['amount'], 3, '.', '' ), $untracked, true );
			if ( false !== $match ) {
				unset( $untracked[ $match ] );
				$this->remember_refund_id( $order, $refund['id'] );
				continue;
			}
			// Never more than what is left, when refunds typed in by hand already cover part of it.
			$amount = min( $refund['amount'], $order->get_total_minus_refunds() );
			if ( $amount < 0.005 ) {
				break;
			}
			/* translators: %s is the payment method name */
			$this->record_gateway_refund( $order, $amount, $refund['id'], sprintf( __( 'Refunded in %s', 'sunshine-photo-cart' ), $this->name ), $refund['date'] );
		}

		$this->unlock_gateway_refunds( $order_id );
		return true;
	}

	/**
	 * Put a refund the payment company gave on the order.
	 *
	 * @param SPC_Order $order     The order.
	 * @param float     $amount    The amount.
	 * @param string    $refund_id The payment company's ID for the refund.
	 * @param string    $reason    Shown next to the refund on the order screen.
	 * @param int       $date      When it was made (Unix time), or 0 for now.
	 */
	protected function record_gateway_refund( $order, $amount, $refund_id, $reason = '', $date = 0 ) {
		$order->add_refund( $amount, $reason, $date );
		$this->remember_refund_id( $order, $refund_id );
		// Only a refund of everything that was left makes the order Refunded. A part refund
		// keeps the order's status; the refund is recorded on it and comes off its total.
		if ( $order->get_total_minus_refunds() < 0.005 && ! $order->has_status( 'refunded' ) ) {
			$order->set_status( 'refunded' );
		}
	}

	private function get_recorded_refund_ids( $order ) {
		$ids = $order->get_meta_value( 'gateway_refund_ids' );
		return is_array( $ids ) ? $ids : array();
	}

	private function remember_refund_id( $order, $refund_id ) {
		if ( $refund_id ) {
			$order->update_meta_value( 'gateway_refund_ids', array_merge( $this->get_recorded_refund_ids( $order ), array( (string) $refund_id ) ) );
		}
	}

	/**
	 * One refund is recorded at a time. The payment company's notice about a refund can arrive before
	 * the order screen that started it has saved it, so one waits for the other. Get the order again
	 * after this: another request may have recorded a refund while this one waited.
	 *
	 * @param int $order_id The order.
	 * @return bool Whether this request may go on.
	 */
	protected function lock_gateway_refunds( $order_id ) {
		$locked = sunshine_import_lock_wait( 'gateway_refund_' . $order_id, 60 );
		clean_post_cache( $order_id );
		return $locked;
	}

	protected function unlock_gateway_refunds( $order_id ) {
		sunshine_import_unlock( 'gateway_refund_' . $order_id );
	}

	/**
	 * Stop a refund from the order screen while another one on the same order is still running.
	 *
	 * @param int $order_id The order.
	 */
	protected function refund_busy_notice( $order_id ) {
		SPC()->notices->add_admin( $this->id . '_refund_busy_' . $order_id, __( 'Another refund for this order is still being processed. Try again in a minute.', 'sunshine-photo-cart' ), 'error' );
	}

	public function get_fields() {
		return false;
	}

	public function get_submit_label() {
		/* translators: %s is the order total amount formatted as price */
		return sprintf( __( 'Submit Order & Pay %s', 'sunshine-photo-cart' ), '<span class="sunshine-total">' . SPC()->cart->get_total_formatted() . '</span>' );
	}

	public function get_fee() {
		$fee      = array();
		$fee_type = $this->get_option( 'fee' );
		if ( $fee_type && $fee_type != 'none' ) {
			$fee_amount = $this->get_option( 'fee_amount' );
			if ( ! empty( $fee_amount ) ) {
				if ( $fee_type == 'percent' ) {
					// A percent of what is left to pay. Other fees count, like a gift card (a fee
					// below zero), but not this fee itself.
					$cart_total = (float) SPC()->cart->get_total( array( 'fees' ) );
					foreach ( (array) SPC()->cart->get_fees() as $other_fee_id => $other_fee ) {
						if ( 'payment_method' !== $other_fee_id ) {
							$cart_total += (float) $other_fee['amount'];
						}
					}
					$amount = ( $fee_amount / 100 ) * max( 0, $cart_total );
				} elseif ( $fee_type == 'amount' ) {
					$amount = $fee_amount;
				}
				$name = $this->get_option( 'fee_name' );
				if ( empty( $name ) ) {
					/* translators: %s is the payment method name */
					$name = sprintf( __( '%s fee', 'sunshine-photo-cart' ), $this->get_name() );
				}
				$fee = array(
					'amount' => $amount,
					'name'   => $name,
				);
			}
		}
		return $fee;
	}

	/**
	 * The smallest payment this method can take, in the store currency. 0 means no minimum.
	 *
	 * Gateways with a minimum override get_gateway_minimum_amount(); this adds the filter
	 * so a site can change any gateway's minimum.
	 *
	 * @param string $currency Currency code. Defaults to the store currency.
	 * @return float
	 */
	public function get_minimum_amount( $currency = '' ) {
		if ( empty( $currency ) ) {
			$currency = SPC()->get_option( 'currency' );
		}
		$currency = strtoupper( (string) $currency );
		return (float) apply_filters( 'sunshine_payment_method_minimum_amount', $this->get_gateway_minimum_amount( $currency ), $currency, $this );
	}

	/**
	 * The gateway's own minimum payment for a currency. Gateways with one override this.
	 *
	 * @param string $currency Uppercase currency code.
	 * @return float
	 */
	protected function get_gateway_minimum_amount( $currency ) {
		return 0;
	}

	/**
	 * The message for the customer when an amount is under this method's minimum, or ''
	 * when it can be paid. Free orders are never blocked: nothing is charged.
	 *
	 * @param float  $amount   The amount to pay.
	 * @param string $currency Currency code. Defaults to the store currency.
	 * @return string
	 */
	public function get_minimum_amount_error( $amount, $currency = '' ) {
		$amount = (float) $amount;
		if ( $amount <= 0 ) {
			return '';
		}
		$minimum = $this->get_minimum_amount( $currency );
		if ( $minimum <= 0 || round( $amount, 2 ) >= round( $minimum, 2 ) ) {
			return '';
		}
		/* translators: %1$s is the payment method name, such as "Stripe", %2$s is the smallest amount it can take, formatted as a price */
		return sprintf( __( '%1$s can\'t take payments under %2$s. Add more to your order or choose another way to pay.', 'sunshine-photo-cart' ), esc_html( $this->get_name() ), sunshine_price( $minimum ) );
	}

	/**
	 * The application fee percentage this gateway is configured to collect.
	 *
	 * @return float
	 */
	public function get_application_fee_percent() {
		return 0;
	}

	/**
	 * The application fee percentage actually being collected, after any
	 * country restrictions are applied. Gateways override this.
	 *
	 * @return float
	 */
	public function get_effective_application_fee_percent() {
		return $this->get_application_fee_percent();
	}

	/**
	 * The application fee recorded against a single order.
	 *
	 * @param SPC_Order $order The order.
	 * @return float
	 */
	public function get_order_application_fee( $order ) {
		return 0;
	}

	/**
	 * Whether the customer's license already includes the add-on that removes the fee.
	 *
	 * @return bool
	 */
	public function fee_addon_included_in_plan() {
		if ( ! $this->fee_addon_slug || ! function_exists( 'sunshine_plan_covers_addon' ) ) {
			return false;
		}
		return sunshine_plan_covers_addon( $this->fee_addon_plan );
	}

	/**
	 * Whether the fee-removing add-on is installed and turned on.
	 *
	 * @return bool
	 */
	public function fee_addon_is_active() {
		if ( ! $this->fee_addon_slug || ! function_exists( 'is_sunshine_addon_active' ) ) {
			return false;
		}
		return is_sunshine_addon_active( $this->fee_addon_slug );
	}

	/**
	 * Where to send someone to stop the fee. People whose license already covers
	 * the add-on go to the Add-ons screen; everyone else goes to the sales page.
	 *
	 * @return string
	 */
	public function get_fee_addon_url() {
		if ( $this->fee_addon_included_in_plan() ) {
			return admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-addons' );
		}
		return 'https://www.sunshinephotocart.com/addon/' . $this->fee_addon_slug . '/?utm_source=plugin&utm_medium=link&utm_campaign=' . $this->fee_addon_slug;
	}

	/**
	 * Short sentence telling someone how to stop the fee, worded for whether
	 * their license already covers the add-on.
	 *
	 * @return string
	 */
	public function get_fee_addon_message() {
		$name = $this->fee_addon_name ? $this->fee_addon_name : $this->get_name();
		if ( $this->fee_addon_included_in_plan() ) {
			/* translators: %s is the add-on name, such as "Stripe Pro" */
			$text = sprintf( __( 'Your license already includes the %s add-on, which removes this fee. It just needs to be turned on.', 'sunshine-photo-cart' ), esc_html( $name ) );
			$link = __( 'Turn it on', 'sunshine-photo-cart' );
		} else {
			/* translators: %s is the add-on name, such as "Stripe Pro" */
			$text = sprintf( __( 'The %s add-on removes this fee.', 'sunshine-photo-cart' ), esc_html( $name ) );
			$link = __( 'Learn more', 'sunshine-photo-cart' );
		}
		$target = $this->fee_addon_included_in_plan() ? '' : ' target="_blank"';
		return $text . ' <a href="' . esc_url( $this->get_fee_addon_url() ) . '"' . $target . '>' . esc_html( $link ) . '</a>';
	}

	/**
	 * Show the application fee on the main order screen, not only inside the
	 * gateway's own tab, so it is visible alongside the other order totals.
	 *
	 * @param SPC_Order $order The order.
	 * @return void
	 */
	public function admin_order_application_fee( $order ) {

		if ( $order->get_payment_method() !== $this->id ) {
			return;
		}

		$amount = $this->get_order_application_fee( $order );
		if ( ! $amount ) {
			return;
		}

		echo '<tr class="sunshine--order--application-fee">';
		echo '<th>' . esc_html__( 'Sunshine Photo Cart fee', 'sunshine-photo-cart' ) . '</th>';
		echo '<td>' . wp_kses_post( sunshine_price( $amount ) ) . '<br /><span class="description">' . wp_kses_post( $this->get_fee_addon_message() ) . '</span></td>';
		echo '</tr>';

	}

	/**
	 * Warn when a fee is being collected on every order but the customer's
	 * license already covers the add-on that removes it. Without this the fee
	 * is only visible inside an individual order.
	 *
	 * Registered through SPC_Notices so it can be dismissed like any other
	 * Sunshine admin notice. Stored as permanent so the dismissal sticks.
	 *
	 * @return void
	 */
	public function maybe_add_application_fee_notice() {

		if ( empty( SPC()->notices ) || ! current_user_can( 'sunshine_manage_options' ) ) {
			return;
		}

		$key = 'application_fee_' . $this->id;

		if ( ! $this->is_active() || $this->fee_addon_is_active() || $this->get_effective_application_fee_percent() <= 0 || ! $this->fee_addon_included_in_plan() ) {
			// No longer applies. Removing it means the warning comes back if the
			// add-on is ever turned off again, rather than staying dismissed.
			SPC()->notices->delete_admin( $key );
			return;
		}

		$text = '<strong>' . sprintf(
			/* translators: 1: fee percentage, 2: payment method name, such as "Stripe" */
			esc_html__( 'Sunshine Photo Cart is taking a %1$s%% fee on every %2$s order.', 'sunshine-photo-cart' ),
			esc_html( $this->get_effective_application_fee_percent() ),
			esc_html( $this->get_name() )
		) . '</strong> ';

		// The rest of the notice is the same sentence and link shown wherever else
		// the fee appears, so it is worded and translated in one place.
		$text .= $this->get_fee_addon_message();

		SPC()->notices->add_admin( $key, $text, 'warning', true );

	}

}
