<?php
use PayPalCheckoutSdk\Core\PayPalHttpClient;
use PayPalCheckoutSdk\Core\SandboxEnvironment;
use PayPalCheckoutSdk\Core\ProductionEnvironment;
use PayPalCheckoutSdk\Orders\OrdersCreateRequest;
use PayPalCheckoutSdk\Orders\OrdersCaptureRequest;
use PayPalCheckoutSdk\Payments\CapturesRefundRequest;

class SPC_Payment_Method_PayPal extends SPC_Payment_Method {

	private $extra_meta_data = array();
	private $api_url;
	private $token;

	public function init() {

		$this->id                    = 'paypal';
		$this->name                  = 'PayPal';
		$this->class                 = get_class( $this );
		$this->description           = __( 'Pay with credit card or your PayPal account', 'sunshine-photo-cart' );
		$this->can_be_enabled        = true;
		$this->needs_billing_address = false;

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		// add_filter( 'sunshine_checkout_payment_method_extra', array( $this, 'buttons' ), 10, 2 );

		add_action( 'wp_ajax_sunshine_checkout_paypal_create_order', array( $this, 'create_order' ) );
		add_action( 'wp_ajax_nopriv_sunshine_checkout_paypal_create_order', array( $this, 'create_order' ) );

		add_action( 'sunshine_checkout_before_payment', array( $this, 'check_amount' ) );
		add_action( 'sunshine_checkout_process_payment_paypal', array( $this, 'process_payment' ) );
		add_filter( 'sunshine_checkout_post_process_order', array( $this, 'checkout_post_process_order' ), 10, 2 );
		add_action( 'sunshine_paypal_check_waiting_payments', array( $this, 'check_waiting_payments' ) );

		add_filter( 'sunshine_order_transaction_url', array( $this, 'transaction_url' ) );

		add_filter( 'sunshine_admin_order_tabs', array( $this, 'admin_order_tab' ), 10, 2 );
		add_action( 'sunshine_admin_order_tab_paypal', array( $this, 'admin_order_tab_content_paypal' ) );

		add_action( 'sunshine_order_actions', array( $this, 'order_actions' ), 10, 2 );
		add_action( 'sunshine_order_actions_options', array( $this, 'order_actions_options' ) );
		add_action( 'sunshine_order_process_action_paypal_refund', array( $this, 'process_refund' ) );

		add_action( 'sunshine_checkout_validation', array( $this, 'checkout_validation' ) );

		add_action( 'admin_init', array( $this, 'schedule_webhook_setup' ) );
		add_action( 'sunshine_paypal_setup_webhook', array( $this, 'setup_webhook' ) );
		add_action( 'wp', array( $this, 'process_webhook' ) );

	}

	public function options( $options ) {

		$options[10]['description'] = sprintf(
			/* translators: 1: URL to the PayPal Developer Dashboard Apps & Credentials page, 2: URL to the Sunshine PayPal setup guide */
			__( 'Sunshine connects to PayPal using <strong>REST API</strong> credentials: a <strong>Client ID</strong> and <strong>Secret</strong>. Create an app in the <a href="%1$s" target="_blank">PayPal Developer Dashboard</a> under <strong>Apps &amp; Credentials</strong> (a PayPal Business account is required) and copy its Client ID and Secret into the fields below. These are long codes, not your PayPal login email, account username, or website address. Need help? Follow the <a href="%2$s" target="_blank">step-by-step setup guide</a>.', 'sunshine-photo-cart' ),
			'https://developer.paypal.com/dashboard/applications/live',
			'https://www.sunshinephotocart.com/docs/paypal'
		);

		$options[] = array(
			'name'    => __( 'Mode', 'sunshine-photo-cart' ),
			'id'      => $this->id . '_mode',
			'type'    => 'radio',
			'options' => array(
				'live'    => __( 'Live', 'sunshine-photo-cart' ),
				'sandbox' => __( 'Sandbox', 'sunshine-photo-cart' ),
			),
			'default' => 'live',
		);
		$options[] = array(
			'name'             => __( 'Live Client ID', 'sunshine-photo-cart' ),
			'id'               => $this->id . '_client_id',
			'type'             => 'text',
			/* translators: %s is the URL to the PayPal Developer Dashboard Apps & Credentials page */
			'description'      => sprintf( __( 'The Client ID from your <strong>Live</strong> app under <a href="%s" target="_blank">Apps &amp; Credentials</a>. It is a long code, not your PayPal email or website address.', 'sunshine-photo-cart' ), 'https://developer.paypal.com/dashboard/applications/live' ),
			'conditions'       => array(
				array(
					'field'   => $this->id . '_mode',
					'compare' => '==',
					'value'   => 'live',
					'action'  => 'show',
				),
			),
			'callback'         => array( $this, 'reset_token' ),
			'hide_system_info' => true,
		);
		$options[] = array(
			'name'             => __( 'Live Secret', 'sunshine-photo-cart' ),
			'id'               => $this->id . '_secret',
			'type'             => 'text',
			'description'      => __( 'The Secret from the same <strong>Live</strong> app. In the PayPal dashboard, click <strong>Show</strong> under Secret Key, then copy it here.', 'sunshine-photo-cart' ),
			'conditions'       => array(
				array(
					'field'   => $this->id . '_mode',
					'compare' => '==',
					'value'   => 'live',
					'action'  => 'show',
				),
			),
			'callback'         => array( $this, 'reset_token' ),
			'hide_system_info' => true,
		);
		$options[] = array(
			'name'             => __( 'Sandbox Client ID', 'sunshine-photo-cart' ),
			'id'               => $this->id . '_client_id_sandbox',
			'type'             => 'text',
			/* translators: %s is the URL to the PayPal Developer Dashboard Apps & Credentials page */
			'description'      => sprintf( __( 'The Client ID from your <strong>Sandbox</strong> app under <a href="%s" target="_blank">Apps &amp; Credentials</a>. Used only for test payments.', 'sunshine-photo-cart' ), 'https://developer.paypal.com/dashboard/applications/sandbox' ),
			'conditions'       => array(
				array(
					'field'   => $this->id . '_mode',
					'compare' => '==',
					'value'   => 'sandbox',
					'action'  => 'show',
				),
			),
			'callback'         => array( $this, 'reset_token' ),
			'hide_system_info' => true,
		);
		$options[] = array(
			'name'             => __( 'Sandbox Secret', 'sunshine-photo-cart' ),
			'id'               => $this->id . '_secret_sandbox',
			'type'             => 'text',
			'description'      => __( 'The Secret from the same <strong>Sandbox</strong> app. Used only for test payments.', 'sunshine-photo-cart' ),
			'conditions'       => array(
				array(
					'field'   => $this->id . '_mode',
					'compare' => '==',
					'value'   => 'sandbox',
					'action'  => 'show',
				),
			),
			'callback'         => array( $this, 'reset_token' ),
			'hide_system_info' => true,
		);
		$options[] = array(
			'name'        => __( 'Allow Venmo', 'sunshine-photo-cart' ),
			'id'          => $this->id . '_allow_venmo',
			'type'        => 'checkbox',
			'description' => __( 'Venmo button will appear when available to the customer', 'sunshine-photo-cart' ),
		);
		$options[] = array(
			'name'        => __( 'Button Layout', 'sunshine-photo-cart' ),
			'id'          => $this->id . '_style_layout',
			'type'        => 'select',
			'options'     => array(
				'vertical'   => __( 'Vertical', 'sunshine-photo-cart' ),
				'horizontal' => __( 'Horizontal', 'sunshine-photo-cart' ),
			),
			'default'     => 'horizontal',
			'description' => '<a href="https://developer.paypal.com/sdk/js/reference/#link-layout" target="_blank">' . __( 'See details', 'sunshine-photo-cart' ) . '</a>',
		);
		$options[] = array(
			'name'        => __( 'Color', 'sunshine-photo-cart' ),
			'id'          => $this->id . '_style_color',
			'type'        => 'select',
			'options'     => array(
				'gold'   => __( 'Gold', 'sunshine-photo-cart' ),
				'blue'   => __( 'Blue', 'sunshine-photo-cart' ),
				'silver' => __( 'Silver', 'sunshine-photo-cart' ),
				'white'  => __( 'White', 'sunshine-photo-cart' ),
				'black'  => __( 'Black', 'sunshine-photo-cart' ),
			),
			'default'     => 'gold',
			'description' => '<a href="https://developer.paypal.com/sdk/js/reference/#link-color" target="_blank">' . __( 'See details', 'sunshine-photo-cart' ) . '</a>',
		);
		$options[] = array(
			'name'        => __( 'Button Shape', 'sunshine-photo-cart' ),
			'id'          => $this->id . '_style_shape',
			'type'        => 'select',
			'options'     => array(
				'rect' => __( 'Rectangle', 'sunshine-photo-cart' ),
				'pill' => __( 'Pill', 'sunshine-photo-cart' ),
			),
			'default'     => 'rect',
			'description' => '<a href="https://developer.paypal.com/sdk/js/reference/#link-shape" target="_blank">' . __( 'See details', 'sunshine-photo-cart' ) . '</a>',
		);
		$options[] = array(
			'name'        => __( 'Label', 'sunshine-photo-cart' ),
			'id'          => $this->id . '_style_label',
			'type'        => 'select',
			'options'     => array(
				'paypal'      => __( 'PayPal', 'sunshine-photo-cart' ),
				'checkout'    => __( 'Checkout', 'sunshine-photo-cart' ),
				'buynow'      => __( 'Buy Now', 'sunshine-photo-cart' ),
				'pay'         => __( 'Pay', 'sunshine-photo-cart' ),
				'installment' => __( 'Installment', 'sunshine-photo-cart' ),
			),
			'default'     => 'paypal',
			'description' => '<a href="https://developer.paypal.com/sdk/js/reference/#link-label" target="_blank">' . __( 'See details', 'sunshine-photo-cart' ) . '</a>',
		);
		$options[] = array(
			'name'        => __( 'Tagline', 'sunshine-photo-cart' ),
			'id'          => $this->id . '_style_tagline',
			'type'        => 'select',
			'options'     => array(
				'true'  => __( 'Show', 'sunshine-photo-cart' ),
				'false' => __( 'Hide', 'sunshine-photo-cart' ),
			),
			'default'     => 'true',
			'conditions'  => array(
				array(
					'field'   => $this->id . '_style_layout',
					'compare' => '==',
					'value'   => 'horizontal',
					'action'  => 'show',
				),
			),
			'description' => '<a href="https://developer.paypal.com/sdk/js/reference/#link-tagline" target="_blank">' . __( 'See details', 'sunshine-photo-cart' ) . '</a>',
		);
		$options[] = array(
			'name'        => __( 'Hide funding sources', 'sunshine-photo-cart' ),
			'id'          => $this->id . '_disable_funding_sources',
			'type'        => 'select',
			'select2'     => true,
			'multiple'    => true,
			'options'     => array(
				'card'        => __( 'Credit or debit cards', 'sunshine-photo-cart' ),
				'credit'      => __( 'PayPal Credit (US, UK)', 'sunshine-photo-cart' ),
				'paylater'    => __( 'Pay Later (US, UK), Pay in 4 (AU), 4X PayPal (France), Später Bezahlen (Germany)', 'sunshine-photo-cart' ),
				'bancontact'  => 'Bancontact',
				'blik'        => 'BLIK',
				'eps'         => 'eps',
				'giropay'     => 'giropay',
				'ideal'       => 'iDEAL',
				'mercadopago' => 'Mercado Pago',
				'mybank'      => 'MyBank',
				'p24'         => 'Przelewy24',
				'sepa'        => 'SEPA-Lastschrift',
				'sofort'      => 'Sofort',
				'venmo'       => 'Venmo',
			),
			'default'     => 'true',
			/* translators: %s is the URL to PayPal documentation */
			'description' => sprintf( __( 'By default, all possible funding sources will be shown. This setting can disable funding sources such as Credit Cards, Pay Later, Venmo, or other <a href="%s" target="_blank">Alternative Payment Methods</a>', 'sunshine-photo-cart' ), 'https://developer.paypal.com/docs/checkout/apm/' ),
		);

		return $options;
	}

	public function get_option( $key ) {
		return SPC()->get_option( $this->id . '_' . $key );
	}

	public function create_order_status( $status, $order ) {
		if ( $order->get_payment_method() == $this->id ) {
			// Only an order PayPal actually has the money for counts as paid. A capture PayPal is
			// still holding (under review, an eCheck) is not paid yet.
			if ( ! $order->get_meta_value( 'paypal_capture_id' ) || 'COMPLETED' !== $order->get_meta_value( 'paypal_capture_status' ) ) {
				SPC()->log( 'Not setting order status to new for PayPal payment, order ' . $order->get_id() . ' has no completed PayPal capture' );
				return $status;
			}
			SPC()->log( 'Setting order status to new for PayPal payment' );
			return 'new'; // Straight to new.
		}
		return $status;
	}

	public function get_client_id() {
		$client_id = ( $this->get_mode_value() == 'live' ) ? SPC()->get_option( $this->id . '_client_id' ) : SPC()->get_option( $this->id . '_client_id_sandbox' );
		$client_id = str_replace( ' ', '', $client_id );
		return $client_id;
	}

	public function get_secret() {
		$secret = ( $this->get_mode_value() == 'live' ) ? SPC()->get_option( $this->id . '_secret' ) : SPC()->get_option( $this->id . '_secret_sandbox' );
		$secret = str_replace( ' ', '', $secret );
		return $secret;
	}

	public function is_active() {
		$active = SPC()->get_option( $this->id . '_active' );
		if ( ! empty( $active ) ) {
			return true;
		}
		return false;
	}

	public function setup() {

		if ( $this->get_mode_value() == 'live' ) {
			$this->api_url = 'https://api-m.paypal.com/';
		} else {
			$this->api_url = 'https://api-m.sandbox.paypal.com/';
		}

		$this->token = $this->generate_access_token();

	}

	public function enqueue_scripts() {
		if ( is_sunshine_page( 'checkout' ) && $this->get_client_id() && $this->get_secret() ) {
			$url = 'https://www.paypal.com/sdk/js';
			$url = add_query_arg( 'client-id', trim( $this->get_client_id() ), $url );
			$url = add_query_arg( 'currency', SPC()->get_option( 'currency' ), $url );
			$url = add_query_arg( 'intent', 'capture', $url ); // Force capture intent which may help with popup behavior
			$url = add_query_arg( 'components', 'buttons', $url ); // Exclude hosted-fields component

			// Handle enabled funding sources.
			if ( SPC()->get_option( 'paypal_allow_venmo' ) ) {
				$url = add_query_arg( 'enable-funding', 'venmo', $url );
			}

			// Handle disabled funding sources.
			$disabled_funding_sources = SPC()->get_option( 'paypal_disable_funding_sources' );
			if ( empty( $disabled_funding_sources ) ) {
				$disabled_funding_sources = array();
			}
			// Force disable card funding to prevent inline forms - only allow popup methods
			if ( ! in_array( 'card', $disabled_funding_sources ) ) {
				$disabled_funding_sources[] = 'card';
			}
			if ( ! empty( $disabled_funding_sources ) && is_array( $disabled_funding_sources ) ) {
				$url = add_query_arg( 'disable-funding', implode( ',', $disabled_funding_sources ), $url );
			}
			wp_enqueue_script( 'sunshine-paypal-checkout', $url, '', null );
		}
	}

	public function get_fields() {

		ob_start();

		if ( $this->get_mode_value() == 'sandbox' ) {
			echo '<div class="sunshine--payment--test">' . esc_html__( 'This will be processed as a test payment and no real money will be exchanged', 'sunshine-photo-cart' ) . '</div>';
		}

		?>
		<div id="sunshine--checkout--paypal-buttons"></div>
		<script>
			// Speed plugins like Jetpack Boost can move jQuery below this script, so wait until the page has loaded it.
			function sunshine_paypal_checkout_start() {
				jQuery( document ).ready(function($){
					$( '#sunshine--checkout--paypal-buttons' ).hide(); // Hide it by default

					// Show PayPal buttons when selected as the option
					$( document ).on( 'change', 'input[name="payment_method"]', function(){
						var sunshine_paypal_selected_payment_method = $( 'input[name="payment_method"]:checked' ).val();
						if ( sunshine_paypal_selected_payment_method == 'paypal' ) {
							$( '#sunshine--form--field--sunshine--checkout--submit' ).hide();
							$( '#sunshine--checkout--paypal-buttons' ).show();
							sunshine_render_paypal_buttons();
						} else {
							$( '#sunshine--form--field--sunshine--checkout--submit' ).show();
							$( '#sunshine--checkout--paypal-buttons' ).hide();
						}
					});

					// Check if PayPal selected on load
					var sunshine_paypal_selected_payment_method = $( 'input[name="payment_method"]:checked' ).val();
					if ( sunshine_paypal_selected_payment_method == 'paypal' ) {
						$( '#sunshine--form--field--sunshine--checkout--submit' ).hide();
						$( '#sunshine--checkout--paypal-buttons' ).show();
						sunshine_render_paypal_buttons();
					} else {
						$( '#sunshine--form--field--sunshine--checkout--submit' ).show();
						$( '#sunshine--checkout--paypal-buttons' ).hide();
					}

				});
			}
			if ( document.readyState === 'loading' ) {
				document.addEventListener( 'DOMContentLoaded', sunshine_paypal_checkout_start );
			} else {
				sunshine_paypal_checkout_start();
			}

			function sunshine_render_paypal_buttons() {

				jQuery( '#sunshine--checkout--paypal-buttons' ).html( '' );

				// PayPal's script didn't load (blocked by a browser extension, for example).
				if ( typeof paypal === 'undefined' || ! paypal.Buttons ) {
					jQuery( '#sunshine--checkout--paypal-buttons' ).html( '<div id="sunshine--checkout--paypal-errors"><?php echo esc_js( __( 'Could not connect to PayPal', 'sunshine-photo-cart' ) ); ?></div>' );
					return;
				}

				paypal.Buttons({

					style: {
						layout: '<?php echo esc_js( $this->get_option( 'style_layout' ) ); ?>',
						color:  '<?php echo esc_js( $this->get_option( 'style_color' ) ); ?>',
						shape:  '<?php echo esc_js( $this->get_option( 'style_shape' ) ); ?>',
						label:  '<?php echo esc_js( $this->get_option( 'style_label' ) ); ?>',
					<?php if ( $this->get_option( 'style_layout' ) == 'horizontal' ) { ?>
							tagline:  <?php echo esc_js( $this->get_option( 'style_tagline' ) ); ?>
						<?php } ?>
					},
					// Call your server to set up the transaction
					createOrder: function(data, actions) {
						jQuery( '#sunshine--checkout--paypal-errors' ).remove();
						sunshine_checkout_updating();
						var data = new FormData();
						data.append( 'action', 'sunshine_checkout_paypal_create_order' );
						data.append( 'security', '<?php echo esc_js( wp_create_nonce( 'sunshine_checkout_paypal_create_order' ) ); ?>' );
						return fetch('<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', {
						  method: 'post',
						  body: data
					  }).then(function(result) {
						  return result.json();
					  }).then(function ( result ) {
							if ( ! result.success ) {
								var message = ( result.data && result.data.message ) ? result.data.message : '<?php echo esc_js( __( 'Could not connect to PayPal', 'sunshine-photo-cart' ) ); ?>';
								console.error( 'PayPal create order failed: ' + message );
								jQuery( '#sunshine--checkout--paypal-errors' ).remove();
								jQuery( '#sunshine--checkout--paypal-buttons' ).before( '<div id="sunshine--checkout--paypal-errors">' + message + '</div>' );
								sunshine_checkout_updating_done();
								throw new Error( message );
							}
							return result.data.order_id; // the data is the order object returned from the api call, its not the BrainTree.Response object
						 });
					},
					// Call your server to finalize the transaction
					onApprove: function(result, actions) {
						sunshine_checkout_updating();
						jQuery( '#sunshine--checkout form' ).append( '<input type="hidden" name="paypal_order_id" value="' + result.orderID + '" />' );
						jQuery( '#sunshine--checkout form' ).append( '<input type="hidden" name="paypal_payer_id" value="' + result.payerID + '" />' );
						jQuery( '#sunshine--checkout form' ).append( '<input type="hidden" name="paypal_payment_source" value="' + result.paymentSource + '" />' );
						jQuery( '#sunshine--form--field--sunshine--checkout--submit' ).show();
						jQuery( '#sunshine--form--field--sunshine--checkout--submit button' ).trigger( 'click' );
					},
					onCancel: function(data) {
						sunshine_checkout_updating_done();
					},
					onError: function( err ) {
						jQuery( '#sunshine--checkout--paypal-buttons' ).before( '<div id="sunshine--checkout--paypal-errors"><?php echo esc_js( __( 'Could not connect to PayPal', 'sunshine-photo-cart' ) ); ?></div>' );
						sunshine_checkout_updating_done();
					}

				}).render( '#sunshine--checkout--paypal-buttons' );

			}

		</script>

		<?php
		$output = ob_get_contents();
		ob_end_clean();
		return $output;
	}

	private function generate_access_token() {

		$token = get_transient( 'sunshine_paypal_token_' . $this->get_mode_value() );

		if ( empty( $token ) ) {

			if ( $this->get_mode_value() == 'live' ) {
				$api_url = 'https://api-m.paypal.com';
			} else {
				$api_url = 'https://api-m.sandbox.paypal.com';
			}

			if ( empty( $this->get_client_id() ) || empty( $this->get_secret() ) ) {
				SPC()->log( 'PayPal Client ID or Secret unavailable to get token' );
				return false;
			}

			$response = wp_remote_post(
				$api_url . '/v1/oauth2/token',
				array(
					'headers'    => array(
						'Content-Type'  => 'application/x-www-form-urlencoded',
						'Authorization' => sprintf( 'Basic %s', base64_encode( sprintf( '%s:%s', $this->get_client_id(), $this->get_secret() ) ) ),
					),
					'timeout'    => 15,
					'body'       => array(
						'grant_type' => 'client_credentials',
					),
					'user-agent' => 'Sunshine Photo Cart/' . SUNSHINE_PHOTO_CART_VERSION . '; ' . get_bloginfo( 'name' ),
				)
			);

			$body = json_decode( wp_remote_retrieve_body( $response ) );

			if ( empty( $body ) || empty( $body->access_token ) ) {
				SPC()->log( 'Could not get PayPal access token' );
				SPC()->log( $body );
				return false;
			}

			$token = $body->access_token;

			set_transient( 'sunshine_paypal_token_' . $this->get_mode_value(), $body->access_token, ( $body->expires_in - ( 30 * MINUTE_IN_SECONDS ) ) );

		}

		return $token;

	}

	public function reset_token( $value ) {
		delete_transient( 'sunshine_paypal_token_live' );
		delete_transient( 'sunshine_paypal_token_test' );
		return $value;
	}

	private function make_request( $endpoint, $body = array(), $headers = array(), $method = 'POST', $version = 'v2' ) {

		$this->setup();

		$api_url = $this->api_url . $version . '/' . $endpoint;

		$headers = wp_parse_args(
			$headers,
			array(
				'Content-Type'  => 'application/json',
				'Authorization' => sprintf( 'Bearer %s', $this->token ),
			)
		);

		$request_args = array(
			'method'     => $method,
			'timeout'    => 15,
			'headers'    => $headers,
			'user-agent' => 'Sunshine Photo Cart/' . SUNSHINE_PHOTO_CART_VERSION . '; ' . get_bloginfo( 'name' ),
		);

		if ( ! empty( $body ) ) {
			$request_args['body'] = json_encode( $body );
		}

		$response = wp_remote_request( $api_url, $request_args );
		if ( is_wp_error( $response ) ) {
			SPC()->log( 'PayPal error (' . $endpoint . '): ' . $response->get_error_message() );
			return false;
		}

		return json_decode( wp_remote_retrieve_body( $response ) );

	}

	public function create_order() {

		check_ajax_referer( 'sunshine_checkout_paypal_create_order', 'security' );

		$items      = array();
		$item_total = 0;
		foreach ( SPC()->cart->get_cart_items() as $cart_item ) {
			$unit_amount = sunshine_round_amount( $cart_item->get_price() );
			$item_total += $unit_amount * $cart_item->get_qty();
			$items[]     = array(
				'name'        => $cart_item->get_name_raw(),
				'unit_amount' => array(
					'value'         => $this->format_amount( $unit_amount ),
					'currency_code' => SPC()->get_option( 'currency' ),
				),
				'quantity'    => $cart_item->get_qty(),
			);
		}

		$fees = SPC()->cart->get_fees();
		if ( ! empty( $fees ) ) {
			foreach ( $fees as $fee ) {
				$unit_amount = sunshine_round_amount( $fee['amount'] );
				// PayPal does not allow items below zero. A fee that takes money off (a gift card)
				// is left out here and ends up in the discount below, which balances the breakdown.
				if ( $unit_amount <= 0 ) {
					continue;
				}
				$item_total += $unit_amount;
				$items[]     = array(
					'name'        => $fee['name'],
					'unit_amount' => array(
						'value'         => $this->format_amount( $unit_amount ),
						'currency_code' => SPC()->get_option( 'currency' ),
					),
					'quantity'    => 1,
				);
			}
		}

		// PayPal requires the breakdown to reconcile exactly or it returns 422:
		//   1. item_total == sum( unit_amount * quantity ) across items[] (guaranteed above).
		//   2. amount.value == item_total + tax_total + shipping - discount.
		// amount.value is the true charge (get_total()); tax and shipping are sent ex-tax-of-discount
		// already, so the discount line is whatever balances the equation. With the cart's discount
		// tax/base split now correct, this equals the real ex-tax discount (cart + line-item + credits).
		// Every amount is sent with the currency's own decimals (none for yen); PayPal refuses more.
		$item_total = sunshine_round_amount( $item_total );
		$tax_total  = (float) SPC()->cart->get_tax();

		// When prices include tax, each line's tax is taken out of the whole line, but PayPal
		// only takes a price for one item. One item's price before tax times the quantity can be
		// a cent or so off the line's own before-tax amount, so the tax sent moves by the same
		// cents and the breakdown still adds up without a made up discount.
		if ( 'yes' === SPC()->get_option( 'price_has_tax' ) ) {
			foreach ( SPC()->cart->get_cart_items() as $cart_item ) {
				if ( $cart_item->get_tax_rate() ) {
					$tax_total -= sunshine_round_amount( $cart_item->get_price() ) * $cart_item->get_qty() - (float) $cart_item->get_subtotal();
				}
			}
			$tax_total = max( 0, $tax_total );
		}

		$tax_total       = sunshine_round_amount( $tax_total );
		$shipping_amount = sunshine_round_amount( SPC()->cart->get_shipping() );
		$amount          = (float) SPC()->cart->get_total();
		$discount        = sunshine_round_amount( $item_total + $tax_total + $shipping_amount - $amount );
		if ( $discount < 0 ) {
			// Should never happen; would indicate an upstream total/breakdown bug.
			SPC()->log( 'PayPal breakdown produced a negative discount (' . $discount . '); clamping to 0. item_total=' . $item_total . ' tax=' . $tax_total . ' shipping=' . $shipping_amount . ' amount=' . $amount );
			$discount = 0;
		}

		$order_args = array(
			'intent'              => 'CAPTURE',
			'purchase_units'      => array(
				array(
					'amount' => array(
						'value'         => $this->format_amount( $amount ),
						'currency_code' => SPC()->get_option( 'currency' ),
						'breakdown'     => array(
							'item_total' => array(
								'value'         => $this->format_amount( $item_total ),
								'currency_code' => SPC()->get_option( 'currency' ),
							),
							'tax_total'  => array(
								'value'         => $this->format_amount( $tax_total ),
								'currency_code' => SPC()->get_option( 'currency' ),
							),
							'shipping'   => array(
								'value'         => $this->format_amount( $shipping_amount ),
								'currency_code' => SPC()->get_option( 'currency' ),
							),
							'discount'   => array(
								'value'         => $this->format_amount( $discount ),
								'currency_code' => SPC()->get_option( 'currency' ),
							),
						),
					),
					'items'  => $items,
				),
			),
			'application_context' => array(
				'brand_name' => get_bloginfo( 'name' ),
				// 'shipping_preference' => ( !empty( $shipping ) ) ? 'SET_PROVIDED_ADDRESS' : '',
			),
		);

		$shipping = array();
		if ( SPC()->cart->needs_shipping() ) {
			$order_args['purchase_units'][0]['shipping']              = array(
				'name'    => array(
					'full_name' => SPC()->cart->get_checkout_data_item( 'shipping_first_name' ) . ' ' . SPC()->cart->get_checkout_data_item( 'shipping_last_name' ),
				),
				// An empty field comes back as false, which PayPal shows as the word "false".
				'address' => array_filter(
					array(
						'address_line_1' => SPC()->cart->get_checkout_data_item( 'shipping_address1' ),
						'address_line_2' => SPC()->cart->get_checkout_data_item( 'shipping_address2' ),
						'admin_area_2'   => SPC()->cart->get_checkout_data_item( 'shipping_city' ),
						'admin_area_1'   => SPC()->cart->get_checkout_data_item( 'shipping_state' ),
						'postal_code'    => SPC()->cart->get_checkout_data_item( 'shipping_postcode' ),
						'country_code'   => SPC()->cart->get_checkout_data_item( 'shipping_country' ),
					)
				),
				'type'    => 'SHIPPING',
			);
			$order_args['application_context']['shipping_preference'] = 'SET_PROVIDED_ADDRESS';
		}

		$order_args = apply_filters( 'sunshine_paypal_order_args', $order_args );

		SPC()->log( $order_args );

		$order = $this->make_request( 'checkout/orders', $order_args );
		if ( ! empty( $order->id ) ) {
			// Remember which PayPal order this checkout created, so only that one can be captured.
			SPC()->session->set( 'paypal_order_id', $order->id );
			SPC()->session->set( 'paypal_order_amount', $order_args['purchase_units'][0]['amount']['value'] );
			wp_send_json_success( array( 'order_id' => $order->id ) );
		}

		// sunshine_log( $order );
		// SPC()->notices->add( __( 'Error connecting to PayPal', 'sunshine-photo-cart' ), 'error' );

		SPC()->log( 'Error creating order for PayPal: ' . print_r( $order, 1 ) );
		// DEBUG: Surface PayPal's specific rejection reason(s), which live in the details array.
		$reasons = array();
		if ( ! empty( $order->details ) ) {
			foreach ( $order->details as $detail ) {
				SPC()->log( 'PayPal error detail: ' . ( isset( $detail->issue ) ? $detail->issue : '' ) . ' - ' . ( isset( $detail->description ) ? $detail->description : '' ) );
				if ( ! empty( $detail->description ) ) {
					$reasons[] = $detail->description;
				}
			}
		}
		if ( ! empty( $reasons ) ) {
			$message = implode( ' ', $reasons );
		} elseif ( ! empty( $order->message ) ) {
			$message = $order->message;
		} else {
			$message = __( 'Could not connect to PayPal', 'sunshine-photo-cart' );
		}
		wp_send_json_error( array( 'message' => $message ) );

	}

	/**
	 * PayPal's window is for the cart as it was when the window opened. A cart that was changed in
	 * another tab just then, and changed back after, leaves PayPal at the other amount, so stop
	 * before the money is taken. The next try opens a new window with the right amount.
	 *
	 * @param SPC_Order $order The order about to be paid.
	 */
	public function check_amount( $order ) {
		$amount = SPC()->session->get( 'paypal_order_amount' );
		if ( $order->get_payment_method() === $this->id && $amount && round( (float) $amount, 2 ) !== round( (float) $order->get_total(), 2 ) ) {
			SPC()->log( 'Blocked payment: PayPal was opened for ' . $amount . ' but order ' . $order->get_id() . ' is ' . $order->get_total() );
			SPC()->cart->add_error( __( 'Your cart was changed in another tab, so you were not charged. Please review your order and try again.', 'sunshine-photo-cart' ) );
		}
	}

	public function process_payment( $order ) {

		if ( ! isset( $_POST['paypal_order_id'] ) ) {
			SPC()->log( 'PayPal payment failed: no PayPal Order ID submitted' );
			SPC()->cart->add_error( __( 'Failed to capture PayPal payment', 'sunshine-photo-cart' ) );
			return false;
		}

		$paypal_order_id = sanitize_text_field( $_POST['paypal_order_id'] );

		SPC()->log( 'Processing PayPal payment for PayPal Order ID ' . $paypal_order_id );

		if ( empty( $paypal_order_id ) || SPC()->session->get( 'paypal_order_id' ) !== $paypal_order_id ) {
			SPC()->log( 'PayPal Order ID ' . $paypal_order_id . ' was not created by this checkout session' );
			SPC()->cart->add_error( __( 'Failed to capture PayPal payment', 'sunshine-photo-cart' ) );
			return;
		}

		// A PayPal order belongs to the first order it was sent for, even when that capture's
		// outcome is still unknown (the hourly check may finish that order with it).
		$other_order_ids = get_posts(
			array(
				'post_type'      => 'sunshine-order',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 1,
				'post__not_in'   => array( $order->get_id() ),
				'meta_query'     => array(
					array(
						'key'   => 'paypal_order_id',
						'value' => $paypal_order_id,
					),
				),
			)
		);
		if ( ! empty( $other_order_ids ) ) {
			SPC()->log( 'PayPal Order ID ' . $paypal_order_id . ' already belongs to order ' . $other_order_ids[0] . ', not using it for order ' . $order->get_id() );
			SPC()->cart->add_error( __( 'This payment has already been processed for a different order. Please refresh the page and try again.', 'sunshine-photo-cart' ) );
			return;
		}

		// Link the PayPal order to this order before taking the money, so the two stay matched
		// even if PayPal's answer to the capture never arrives.
		$order->update_meta_value( 'paypal_order_id', $paypal_order_id );

		$capture      = $this->capture( $paypal_order_id );
		$paypal_order = $capture['order'];
		$result       = $this->read_paypal_order( $paypal_order, $order );
		$captured     = $result['capture'];

		if ( 'declined' === $result['result'] ) {
			/* translators: 1: PayPal capture ID, 2: status from PayPal, e.g. DECLINED */
			$note = sprintf( __( 'PayPal payment %1$s was declined (status %2$s), so the order was not marked paid', 'sunshine-photo-cart' ), $captured->id, $captured->status );
			$order->add_log( $note );
			sunshine_order_payment_problem( $order, $note, $this->id, 'declined' );
			SPC()->cart->add_error( __( 'Your payment was declined. Please try again or use another way to pay.', 'sunshine-photo-cart' ) );
			return;
		}

		if ( 'mismatch' === $result['result'] ) {
			$this->record_mismatch( $order, $captured );
			SPC()->cart->add_error( __( 'Your payment did not match the order total, please contact the site owner', 'sunshine-photo-cart' ) );
			return;
		}

		if ( 'not_paid' === $result['result'] ) {
			$reason = ( ! empty( $capture['error']->details[0]->description ) ) ? $capture['error']->details[0]->description : '';
			if ( $reason ) {
				// PayPal refused the capture and said why, so no money was taken.
				/* translators: %s: PayPal's reason, like "The instrument presented was declined." */
				$error = sprintf( __( 'Failed to capture PayPal payment: %s', 'sunshine-photo-cart' ), $reason );
			} elseif ( ! $capture['answered'] ) {
				// No answer or a server error: PayPal may still take the money, so keep asking it,
				// and warn the customer before they pay again.
				$this->check_later( $order );
				$error = __( 'PayPal did not confirm your payment. Please check your PayPal account before trying again, so you are not charged twice.', 'sunshine-photo-cart' );
			} else {
				$error = __( 'Failed to capture PayPal payment', 'sunshine-photo-cart' );
			}
			SPC()->cart->add_error( $error );
			SPC()->log( 'PayPal capture failed for order ' . $order->get_id() . ': ' . $error );
			return;
		}

		$this->save_capture( $order, $captured );
		// This PayPal order now belongs to this order. Forget it so it can't be sent again to pay
		// for another order.
		SPC()->session->set( 'paypal_order_id', '' );
		SPC()->session->set( 'paypal_order_amount', '' );
		$order->update_meta_value( 'paypal_payer_id', sanitize_text_field( $_POST['paypal_payer_id'] ) );
		$order->update_meta_value( 'paypal_payment_source', sanitize_text_field( $_POST['paypal_payment_source'] ) );

		if ( 'waiting' === $result['result'] ) {
			// PayPal has the payment but is holding it. The order stays Pending Payment, with no
			// receipt, store credit or discount use, until the hourly check sees the money arrive.
			$order->add_log( $this->waiting_note( $captured ) );
			$this->check_later( $order );
			SPC()->notices->add( __( 'PayPal is still processing your payment. Your order will be confirmed by email once the payment clears.', 'sunshine-photo-cart' ) );
			return;
		}

		/* translators: %s is the payment method name */
		$note = sprintf( __( 'Payment processed by %s', 'sunshine-photo-cart' ), $this->name );
		$order->add_log( $note );

	}

	/**
	 * Take the money for an approved PayPal order. If PayPal's answer gets lost, or PayPal says the
	 * order was already captured (a repeat after a lost answer), ask PayPal for the order instead,
	 * since the money may have been taken anyway.
	 *
	 * @param string $paypal_order_id PayPal order ID.
	 * @return array 'order' is PayPal's order, or null when PayPal never sent it. 'answered' is
	 *               false when the capture itself got no order back. 'error' is what the capture
	 *               got instead (PayPal's error, or empty).
	 */
	private function capture( $paypal_order_id ) {
		// The same request ID on a repeat makes PayPal send back the first capture instead of
		// taking the money twice.
		$response = $this->make_request( 'checkout/orders/' . $paypal_order_id . '/capture', '', array( 'PayPal-Request-Id' => 'sunshine-capture-' . $paypal_order_id ) );
		if ( $this->is_paypal_order( $response ) ) {
			return array(
				'order'    => $response,
				'answered' => true,
				'error'    => null,
			);
		}
		SPC()->log( 'PayPal capture of order ' . $paypal_order_id . ' got no order back (' . wp_json_encode( $response ) . '), asking PayPal for the order' );
		$paypal_order = $this->make_request( 'checkout/orders/' . $paypal_order_id, '', array(), 'GET' );
		return array(
			'order'    => $this->is_paypal_order( $paypal_order ) ? $paypal_order : null,
			'answered' => false,
			'error'    => $response,
		);
	}

	/**
	 * Whether a PayPal reply is one of its orders, not an error or nothing.
	 *
	 * @param mixed $response Decoded PayPal reply.
	 * @return bool
	 */
	private function is_paypal_order( $response ) {
		return ! empty( $response->id ) && ! empty( $response->status );
	}

	/**
	 * What PayPal's answer about one of its orders means for a Sunshine order. PayPal marks its
	 * order COMPLETED as soon as a capture exists, even one it is still holding, so the capture's
	 * own status is what counts.
	 *
	 * @param object|false|null $paypal_order PayPal's order, from a capture or a lookup.
	 * @param SPC_Order         $order        The Sunshine order.
	 * @return array 'result' is paid, waiting, declined, mismatch or not_paid; 'capture' is the
	 *               PayPal capture, or null when there is none.
	 */
	private function read_paypal_order( $paypal_order, $order ) {
		$capture = ( ! empty( $paypal_order->purchase_units[0]->payments->captures[0] ) ) ? $paypal_order->purchase_units[0]->payments->captures[0] : null;
		$status  = ( ! empty( $capture->status ) ) ? $capture->status : '';

		if ( in_array( $status, array( 'DECLINED', 'FAILED' ), true ) ) {
			return array(
				'result'  => 'declined',
				'capture' => $capture,
			);
		}

		if ( ! in_array( $status, array( 'COMPLETED', 'PENDING' ), true ) ) {
			return array(
				'result'  => 'not_paid',
				'capture' => $capture,
			);
		}

		// Make sure what PayPal captured is the full order total in the order's currency (the
		// store's currency can change while PayPal holds a payment).
		$currency = $order->get_currency() ? $order->get_currency() : SPC()->get_option( 'currency' );
		if ( empty( $capture->amount ) || $capture->amount->currency_code !== $currency || round( floatval( $capture->amount->value ), 2 ) !== round( $order->get_total(), 2 ) ) {
			return array(
				'result'  => 'mismatch',
				'capture' => $capture,
			);
		}

		return array(
			'result'  => ( 'COMPLETED' === $status ) ? 'paid' : 'waiting',
			'capture' => $capture,
		);
	}

	/**
	 * Save a capture PayPal accepted (taken or still holding) on the order.
	 *
	 * @param SPC_Order $order   The order.
	 * @param object    $capture The PayPal capture.
	 */
	private function save_capture( $order, $capture ) {
		$order->update_meta_value( 'paypal_capture_id', $capture->id );
		$order->update_meta_value( 'paypal_capture_status', $capture->status );
		// PayPal only adds its fee once the money is taken.
		if ( ! empty( $capture->seller_receivable_breakdown ) ) {
			foreach ( $capture->seller_receivable_breakdown as $key => $data ) {
				$order->update_meta_value( $key, $data->value );
			}
		}
	}

	/**
	 * Note on the order that the capture didn't match it, and tell the store owner.
	 *
	 * @param SPC_Order $order   The order.
	 * @param object    $capture The PayPal capture.
	 */
	private function record_mismatch( $order, $capture ) {
		$captured_amount = ( ! empty( $capture->amount ) ) ? $capture->amount->value . ' ' . $capture->amount->currency_code : 'unknown';
		SPC()->log( 'PayPal capture ' . $capture->id . ' amount (' . $captured_amount . ') does not match order total (' . $order->get_total() . ' ' . ( $order->get_currency() ? $order->get_currency() : SPC()->get_option( 'currency' ) ) . ')' );
		/* translators: 1: PayPal capture ID, 2: amount captured by PayPal */
		$note = sprintf( __( 'PayPal capture %1$s for %2$s does not match the order total, order was not completed', 'sunshine-photo-cart' ), $capture->id, $captured_amount );
		$order->add_log( $note );
		sunshine_order_payment_problem( $order, $note, $this->id );
	}

	/**
	 * Order note for a capture PayPal is still holding, with PayPal's reason.
	 *
	 * @param object $capture The PayPal capture.
	 * @return string
	 */
	private function waiting_note( $capture ) {
		$reason = ( ! empty( $capture->status_details->reason ) ) ? $capture->status_details->reason : 'unknown';
		/* translators: 1: PayPal capture ID, 2: PayPal's reason for holding it, e.g. ECHECK or PENDING_REVIEW */
		return sprintf( __( 'PayPal is holding payment %1$s (reason: %2$s). The order stays Pending Payment until PayPal releases the money.', 'sunshine-photo-cart' ), $capture->id, $reason );
	}

	/**
	 * Have the hourly check ask PayPal about this order until its payment is settled.
	 *
	 * @param SPC_Order $order The order.
	 */
	private function check_later( $order ) {
		$order->update_meta_value( 'paypal_check_payment', 1 );
		if ( ! wp_next_scheduled( 'sunshine_paypal_check_waiting_payments' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'sunshine_paypal_check_waiting_payments' );
		}
	}

	/**
	 * A PayPal payment that isn't taken yet must not finish the order at checkout: no receipt,
	 * store credit or discount use until the money arrives.
	 *
	 * @param bool      $do_post_process Whether checkout finishes the order now.
	 * @param SPC_Order $order           The order.
	 * @return bool
	 */
	public function checkout_post_process_order( $do_post_process, $order ) {
		if ( $order->get_payment_method() === $this->id && 'COMPLETED' !== $order->get_meta_value( 'paypal_capture_status' ) ) {
			SPC()->log( 'PayPal payment for order ' . $order->get_id() . ' is not taken yet, not finishing the order' );
			return false;
		}
		return $do_post_process;
	}

	/**
	 * Hourly: ask PayPal about orders whose payment it was still holding or never answered for.
	 * Finishes the ones where the money arrived and fails the ones PayPal turned down. Stops
	 * itself once nothing is left to check.
	 */
	public function check_waiting_payments() {

		$order_ids = get_posts(
			array(
				'post_type'      => 'sunshine-order',
				'post_status'    => 'any',
				// Every waiting order each hour, so ones that stay held can't push newer ones out.
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'date',
				'order'          => 'ASC',
				'meta_query'     => array(
					array(
						'key'   => 'paypal_check_payment',
						'value' => '1',
					),
					// Paid through the PayPal account (live or sandbox) set now. Orders from the
					// other one wait until the setting matches again.
					array(
						'key'   => 'mode',
						'value' => $this->get_mode_value(),
					),
				),
			)
		);

		if ( empty( $order_ids ) ) {
			// Stop only once nothing waits in either PayPal account.
			$any_waiting = get_posts(
				array(
					'post_type'      => 'sunshine-order',
					'post_status'    => 'any',
					'posts_per_page' => 1,
					'fields'         => 'ids',
					'meta_key'       => 'paypal_check_payment',
					'meta_value'     => '1',
				)
			);
			if ( empty( $any_waiting ) ) {
				wp_clear_scheduled_hook( 'sunshine_paypal_check_waiting_payments' );
			}
			return;
		}

		SPC()->log( 'PayPal check: ' . count( $order_ids ) . ' order(s) waiting on a payment' );

		foreach ( $order_ids as $order_id ) {
			$order = sunshine_get_order( $order_id );
			if ( ! $order || ! $order->exists() ) {
				continue;
			}

			// Someone settled it another way, like an admin changing the status by hand.
			if ( 'pending' !== $order->get_status() ) {
				$order->update_meta_value( 'paypal_check_payment', '' );
				if ( ! $order->is_paid() ) {
					/* translators: 1: order status name, e.g. Cancelled, 2: PayPal order ID */
					$order->add_log( sprintf( __( 'Order is %1$s, so Sunshine stopped checking PayPal for payment. Check PayPal order %2$s in case the money still arrives.', 'sunshine-photo-cart' ), $order->get_status_name(), $order->get_meta_value( 'paypal_order_id' ) ) );
				}
				continue;
			}


			// PayPal settles held payments within days. Past a month, stop asking.
			if ( strtotime( $order->get_date( 'Y-m-d H:i:s' ) ) < current_time( 'timestamp' ) - MONTH_IN_SECONDS ) {
				$order->update_meta_value( 'paypal_check_payment', '' );
				$order->add_log( __( 'Stopped checking PayPal for this payment after a month. Check the payment in PayPal.', 'sunshine-photo-cart' ) );
				continue;
			}

			$paypal_order_id = $order->get_meta_value( 'paypal_order_id' );
			$paypal_order    = $this->make_request( 'checkout/orders/' . $paypal_order_id, '', array(), 'GET' );
			if ( ! $this->is_paypal_order( $paypal_order ) ) {
				// No answer, or an error like an expired login or PayPal being down. Try next hour.
				SPC()->log( 'PayPal check: no order back for ' . $paypal_order_id . ' (' . wp_json_encode( $paypal_order ) . ')' );
				continue;
			}

			$result  = $this->read_paypal_order( $paypal_order, $order );
			$capture = $result['capture'];

			if ( 'waiting' === $result['result'] ) {
				if ( $order->get_meta_value( 'paypal_capture_id' ) !== $capture->id ) {
					// Checkout never heard back from PayPal, this is the first word of the capture.
					$this->save_capture( $order, $capture );
					$order->add_log( $this->waiting_note( $capture ) );
				}
				continue;
			}

			$order->update_meta_value( 'paypal_check_payment', '' );

			if ( 'paid' === $result['result'] ) {
				$this->save_capture( $order, $capture );
				/* translators: %s: PayPal capture ID */
				$order->add_log( sprintf( __( 'PayPal released payment %s, order completed', 'sunshine-photo-cart' ), $capture->id ) );
				SPC()->log( 'PayPal check: finishing order ' . $order->get_id() . ' for capture ' . $capture->id );
				SPC()->cart->post_process_order( $order );
				$order->update_meta_value( 'paid_date', current_time( 'timestamp' ) );
			} elseif ( 'declined' === $result['result'] ) {
				$order->update_meta_value( 'paypal_capture_status', $capture->status );
				/* translators: 1: PayPal capture ID, 2: status from PayPal, e.g. DECLINED */
				$order->set_status( 'failed', sprintf( __( 'PayPal did not accept payment %1$s (status %2$s)', 'sunshine-photo-cart' ), $capture->id, $capture->status ) );
			} elseif ( 'mismatch' === $result['result'] ) {
				$this->record_mismatch( $order, $capture );
			} else {
				$paypal_status = ( ! empty( $paypal_order->status ) ) ? $paypal_order->status : 'unknown';
				/* translators: %s: PayPal's status for its order, e.g. APPROVED */
				$order->add_log( sprintf( __( 'PayPal has no taken payment for this order (PayPal order status: %s), stopped checking', 'sunshine-photo-cart' ), $paypal_status ) );
			}
		}

	}

	public function get_transaction_id( $order ) {
		if ( $order->get_payment_method() == 'paypal' ) {
			return $order->get_meta_value( 'paypal_order_id' );
		}
		return false;
	}

	public function get_capture_id( $order ) {
		return $order->get_meta_value( 'paypal_capture_id' );
	}

	public function get_transaction_url( $order ) {
		if ( $order->get_payment_method() == 'paypal' ) {
			$capture_id = $order->get_meta_value( 'paypal_capture_id' );
			if ( $capture_id ) {
				$mode             = $order->get_meta_value( 'mode' );
				$transaction_url  = ( $mode == 'test' || $mode == 'sandbox' ) ? 'https://www.sandbox.paypal.com/activity/payment/' : 'https://www.paypal.com/activity/payment/';
				$transaction_url .= $capture_id;
				return $transaction_url;
			}
		}
		return false;
	}

	public function admin_order_tab( $tabs, $order ) {
		if ( $order->get_payment_method() == $this->id ) {
			$tabs['paypal'] = __( 'PayPal', 'sunshine-photo-cart' );
		}
		return $tabs;
	}

	public function admin_order_tab_content_paypal( $order ) {
		echo '<table class="sunshine-data">';
		if ( $order->get_meta_value( 'paypal_order_id' ) ) {
			echo '<tr><th>' . esc_html__( 'Transaction ID', 'sunshine-photo-cart' ) . '</th><td>' . esc_html( $order->get_meta_value( 'paypal_order_id' ) ) . '</td></tr>';
		}
		if ( $order->get_meta_value( 'paypal_fee' ) ) {
			echo '<tr><th>' . esc_html__( 'Transaction fees', 'sunshine-photo-cart' ) . '</th><td>' . wp_kses_post( sunshine_price( $order->get_meta_value( 'paypal_fee' ), true ) ) . '</td></tr>';
		}
		if ( $order->get_meta_value( 'net_amount' ) ) {
			echo '<tr><th>' . esc_html__( 'Net amount', 'sunshine-photo-cart' ) . '</th><td>' . wp_kses_post( sunshine_price( $order->get_meta_value( 'net_amount' ), true ) ) . '</td></tr>';
		}
		if ( $order->get_meta_value( 'paypal_payment_source' ) ) {
			echo '<tr><th>' . esc_html__( 'Payment Source', 'sunshine-photo-cart' ) . '</th><td>' . esc_html( $order->get_meta_value( 'paypal_payment_source' ) ) . '</td></tr>';
		}
		if ( $this->get_capture_id( $order ) ) {
			echo '<tr><th>' . esc_html__( 'Capture ID', 'sunshine-photo-cart' ) . '</th><td>' . esc_html( $this->get_capture_id( $order ) ) . '</td></tr>';
		}
		echo '</table>';
	}

	function order_actions( $actions, $post_id ) {
		$order = new SPC_Order( $post_id );
		if ( $order->get_payment_method() == $this->id ) {
			$actions['paypal_refund'] = __( 'Refund payment in PayPal', 'sunshine-photo-cart' );
		}
		return $actions;
	}

	function order_actions_options( $order ) {
		?>
		<div id="paypal-refund-order-actions" style="display: none;">
			<p><label><input type="checkbox" name="paypal_refund_notify" value="yes" checked="checked" /> <?php esc_html_e( 'Notify customer via email', 'sunshine-photo-cart' ); ?></label></p>
			<p><label><input type="checkbox" name="paypal_refund_full" value="yes" checked="checked" /> <?php esc_html_e( 'Full refund', 'sunshine-photo-cart' ); ?></label></p>
			<p id="paypal-refund-amount" style="display: none;"><label><input type="number" name="paypal_refund_amount" step=".01" size="6" style="width:100px" max="<?php echo esc_attr( $order->get_total() ); ?>" value="<?php echo esc_attr( $order->get_total() ); ?>" /> <?php esc_html_e( 'Amount to refund', 'sunshine-photo-cart' ); ?></label></p>
		</div>
		<script>
			jQuery( 'select[name="sunshine_order_action"]' ).on( 'change', function(){
				let selected_action = jQuery( 'option:selected', this ).val();
				if ( selected_action == 'paypal_refund' ) {
					jQuery( '#paypal-refund-order-actions' ).show();
				} else {
					jQuery( '#paypal-refund-order-actions' ).hide();
				}
			});
			jQuery( 'input[name="paypal_refund_full"]' ).on( 'change', function(){
				if ( !jQuery(this).prop( "checked" ) ) {
					jQuery( '#paypal-refund-amount' ).show();
				} else {
					jQuery( '#paypal-refund-amount' ).hide();
				}
			});
		</script>
		<?php
	}

	/**
	 * Refunds PayPal has given on this order's payment.
	 *
	 * @param SPC_Order $order The order.
	 * @return array[]|false
	 */
	protected function fetch_gateway_refunds( $order ) {
		$paypal_order_id = $order->get_meta_value( 'paypal_order_id' );
		if ( empty( $paypal_order_id ) ) {
			return array();
		}
		$paypal_order = $this->make_request( 'checkout/orders/' . $paypal_order_id, '', array(), 'GET' );
		if ( ! $this->is_paypal_order( $paypal_order ) ) {
			return false;
		}
		$refunds = array();
		foreach ( $paypal_order->purchase_units[0]->payments->refunds ?? array() as $refund ) {
			if ( in_array( $refund->status, array( 'COMPLETED', 'PENDING' ), true ) ) {
				$refunds[] = array(
					'id'      => $refund->id,
					'amount'  => (float) $refund->amount->value,
					'date'    => strtotime( $refund->create_time ),
					'pending' => 'PENDING' === $refund->status,
				);
			}
		}
		return $refunds;
	}

	/**
	 * Have PayPal tell this site about refunds, so ones made on PayPal's site show without opening
	 * the order. Signs up in the background, once for each PayPal app and site address. If it
	 * doesn't work, it is tried again a day later.
	 */
	public function schedule_webhook_setup() {
		// PayPal only sends notices to https addresses.
		if ( ! $this->is_active() || ! $this->get_client_id() || ! $this->get_secret() || 'https' !== wp_parse_url( $this->get_webhook_url(), PHP_URL_SCHEME ) ) {
			return;
		}
		// A staging copy of a live store must not get the live store's notices.
		if ( 'live' === $this->get_mode_value() && 'production' !== wp_get_environment_type() ) {
			return;
		}
		$key = $this->get_webhook_key();
		if ( get_option( 'sunshine_paypal_webhook_' . $this->get_mode_value() ) === $key || get_transient( 'sunshine_paypal_webhook_tried' ) === $key ) {
			return;
		}
		set_transient( 'sunshine_paypal_webhook_tried', $key, DAY_IN_SECONDS );
		wp_schedule_single_event( time(), 'sunshine_paypal_setup_webhook' );
	}

	public function setup_webhook() {
		$response = $this->make_request(
			'notifications/webhooks',
			array(
				'url'         => $this->get_webhook_url(),
				'event_types' => array( array( 'name' => 'PAYMENT.CAPTURE.REFUNDED' ) ),
			),
			array(),
			'POST',
			'v1'
		);
		if ( empty( $response->id ) && 'WEBHOOK_URL_ALREADY_EXISTS' !== ( $response->name ?? '' ) ) {
			SPC()->log( 'PayPal refund notices could not be set up: ' . wp_json_encode( $response ) );
			return;
		}
		update_option( 'sunshine_paypal_webhook_' . $this->get_mode_value(), $this->get_webhook_key(), false );
		SPC()->log( 'PayPal refund notices are set up' );
	}

	private function get_webhook_url() {
		// Not home_url(): translation plugins change that one per language.
		return add_query_arg( 'sunshine_paypal_webhook', 1, trailingslashit( get_option( 'home' ) ) );
	}

	private function get_webhook_key() {
		return wp_hash( $this->get_client_id() . '|' . $this->get_secret() . '|' . $this->get_webhook_url() );
	}

	/**
	 * A refund notice from PayPal. Anyone can send one, so nothing in it is trusted: it only says
	 * which order to look at, and PayPal is asked for that order's refunds.
	 */
	public function process_webhook() {
		if ( ! isset( $_GET['sunshine_paypal_webhook'] ) ) {
			return;
		}

		$event      = json_decode( file_get_contents( 'php://input' ) );
		$capture_id = '';
		if ( 'PAYMENT.CAPTURE.REFUNDED' === ( $event->event_type ?? '' ) && is_array( $event->resource->links ?? '' ) ) {
			foreach ( $event->resource->links as $link ) {
				// "up" is the payment the refund was given on: .../v2/payments/captures/ID.
				if ( 'up' === ( $link->rel ?? '' ) && is_string( $link->href ?? null ) ) {
					$capture_id = sanitize_text_field( basename( $link->href ) );
				}
			}
		}

		$order_ids = array();
		if ( $capture_id ) {
			$order_ids = get_posts(
				array(
					'post_type'      => 'sunshine-order',
					'post_status'    => 'any',
					'fields'         => 'ids',
					'posts_per_page' => 1,
					'meta_key'       => 'paypal_capture_id',
					'meta_value'     => $capture_id,
				)
			);
		}

		if ( empty( $order_ids ) ) {
			// Other software can take payments through the same PayPal app.
			SPC()->log( 'PayPal notice ignored, not a refund on a Sunshine order: ' . $capture_id );
		} else {
			$synced = $this->sync_gateway_refunds( $order_ids[0], false );
			$order  = new SPC_Order( $order_ids[0] );
			// Done only once this refund is on the order. PayPal may not list it yet, it may still be
			// pending, or the store may be in the other mode (live or sandbox) right now.
			if ( ! $synced || ( $order->get_total_minus_refunds() >= 0.005 && ! in_array( $event->resource->id ?? '', (array) $order->get_meta_value( 'gateway_refund_ids' ), true ) ) ) {
				status_header( 503 ); // PayPal sends it again later, for up to 3 days.
				exit;
			}
		}
		status_header( 200 );
		exit;
	}

	function process_refund( $order_id ) {

		$order      = new SPC_Order( $order_id );
		$capture_id = $this->get_capture_id( $order );
		if ( ! empty( $capture_id ) ) {

			$this->setup();

			if ( ! $this->lock_gateway_refunds( $order_id ) ) {
				$this->refund_busy_notice( $order_id );
				return;
			}
			$order         = new SPC_Order( $order_id );
			$refund_amount = $order->get_total();

			if ( ! empty( $_POST['paypal_refund_amount'] ) && $_POST['paypal_refund_amount'] < $refund_amount ) {
				$refund_amount = sanitize_text_field( $_POST['paypal_refund_amount'] );
			}

			$body    = array(
				'amount' =>
					array(
						'value'         => $this->format_amount( $refund_amount, $order->get_currency() ),
						'currency_code' => $order->get_currency(),
					),
			);
			$request = $this->make_request( 'payments/captures/' . $capture_id . '/refund', $body );

			if ( ! empty( $request->status ) && $request->status == 'PENDING' ) {
				/* translators: %s is the order ID */
				$order->add_log( sprintf( __( 'Order %s refund is pending in PayPal', 'sunshine-photo-cart' ), $order_id ) );
				SPC()->notices->add_admin( 'paypal_refund_' . $capture_id, __( 'PayPal refund is pending', 'sunshine-photo-cart' ), 'error' );
				$this->record_gateway_refund( $order, $refund_amount, $request->id );
				$this->unlock_gateway_refunds( $order_id );
				$this->maybe_notify_refund( $order );
			} elseif ( ! empty( $request->status ) && $request->status == 'COMPLETED' ) {
				/* translators: %s is the refund amount formatted as price */
				SPC()->notices->add_admin( 'paypal_refund_' . $capture_id, sprintf( __( 'Refund has been processed for %s', 'sunshine-photo-cart' ), sunshine_price( $refund_amount, false, $order->get_currency() ) ) );
				$this->record_gateway_refund( $order, $refund_amount, $request->id );
				$this->unlock_gateway_refunds( $order_id );
				$this->maybe_notify_refund( $order );
			} else {
				$this->unlock_gateway_refunds( $order_id );
				// PayPal's own reason, like "You cannot do a refund less than the original capture amount."
				$reason = '';
				if ( ! empty( $request->details[0]->description ) ) {
					$reason = $request->details[0]->description;
				} elseif ( ! empty( $request->message ) ) {
					$reason = $request->message;
				}
				$reason = sanitize_text_field( $reason );
				/* translators: %s: PayPal's reason, may be empty */
				SPC()->notices->add_admin( 'paypal_refund_' . $capture_id, trim( sprintf( __( 'PayPal failed to refund. %s', 'sunshine-photo-cart' ), $reason ) ), 'error' );
				/* translators: 1: order ID, 2: PayPal's reason, may be empty */
				$order->add_log( trim( sprintf( __( 'Order %1$s failed refund in PayPal. %2$s', 'sunshine-photo-cart' ), $order_id, $reason ) ) );
				SPC()->log( 'PayPal refund failed for order ' . $order_id . ' (sent ' . wp_json_encode( $body ) . ', full refund box: ' . ( empty( $_POST['paypal_refund_full'] ) ? 'off' : 'on' ) . '): ' . wp_json_encode( $request ) );
			}
		}
	}

	/**
	 * An amount as the text PayPal wants: the currency's decimals and nothing more, so 54.22
	 * never goes as 54.21999999999999 and yen never goes with a fraction.
	 *
	 * @param float  $amount   The amount.
	 * @param string $currency Currency code, or '' for the store currency.
	 * @return string
	 */
	private function format_amount( $amount, $currency = '' ) {
		$decimals = (int) sunshine_currency_decimals( $currency );
		return number_format( round( (float) $amount, $decimals ), $decimals, '.', '' );
	}

	public function mode( $mode, $order ) {
		if ( $order->get_payment_method() == 'paypal' ) {
			return $this->get_mode_value();
		}
		return $mode;
	}

	public function checkout_validation( $section ) {
		if ( $section == 'payment' && SPC()->cart->get_total() > 0 && SPC()->cart->get_checkout_data_item( 'payment_method' ) == $this->id ) {
			if ( empty( $_POST['paypal_order_id'] ) ) {
				// Log which PayPal fields the buyer's browser did/didn't submit so we can tell
				// "onApprove never ran" (none present) from a partial/odd submit path.
				SPC()->log( 'PayPal validation failed: paypal_order_id missing. Submitted PayPal fields - paypal_order_id: ' . ( empty( $_POST['paypal_order_id'] ) ? 'empty' : 'present' ) . ', paypal_payer_id: ' . ( empty( $_POST['paypal_payer_id'] ) ? 'empty' : 'present' ) . ', paypal_payment_source: ' . ( empty( $_POST['paypal_payment_source'] ) ? 'empty' : 'present' ) );
				SPC()->cart->add_error( __( 'Invalid payment', 'sunshine-photo-cart' ) );
			}
		}
	}

}
