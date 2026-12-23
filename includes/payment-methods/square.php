<?php
// TODO
// Doing sandbox requires manually entering keys

// PRO - Orders API, digital wallets?

class SPC_Payment_Method_Square extends SPC_Payment_Method {

	private $total    = 0;
	private $currency = 'USD';
	private $environmentUrl; // 'https://connect.squareup.com' or 'https://connect.squareupsandbox.com' based on mode

	public function init() {

		$this->id                    = 'square';
		$this->name                  = __( 'Square', 'sunshine-photo-cart' );
		$this->class                 = get_class( $this );
		$this->description           = __( 'Pay with credit card', 'sunshine-photo-cart' );
		$this->can_be_enabled        = true;
		$this->needs_billing_address = true;
		$this->fee_addon_slug        = 'square';
		$this->fee_addon_plan        = 'plus';
		$this->fee_addon_name        = __( 'Square Pro', 'sunshine-photo-cart' );

		add_action( 'sunshine_square_connect_display', array( $this, 'square_connect_display' ) );
		add_action( 'admin_init', array( $this, 'square_connect_start' ) );
		add_action( 'admin_init', array( $this, 'square_connect_return' ) );
		add_action( 'admin_init', array( $this, 'maybe_refresh_token' ) );
		add_action( 'admin_init', array( $this, 'connection_notices' ) );
		add_action( 'admin_init', array( $this, 'square_disconnect' ) );
		add_action( 'admin_init', array( $this, 'square_refresh_locations' ) );
		add_action( 'admin_init', array( $this, 'square_refresh_token' ) );
		add_action( 'admin_init', array( $this, 'square_refresh_fee' ) );

		add_filter( 'sunshine_export_order_headers', array( $this, 'export_header' ) );
		add_filter( 'sunshine_export_order_row', array( $this, 'export_row' ), 10, 2 );

		if ( ! $this->is_active() || ! $this->is_allowed() ) {
			return;
		}

		add_action( 'sunshine_square_access_token_refresh', array( $this, 'refresh_token' ) );
		add_action( 'sunshine_square_refresh_fees', array( $this, 'refresh_processing_fees' ) );
		add_action( 'sunshine_square_reconcile_pending', array( $this, 'reconcile_pending_orders' ) );

		// Background reconcile is a safety net only - normal orders finalize
		// synchronously at checkout. Scheduled here (not just at connect time) so
		// already-connected sites pick it up on upgrade. Filterable off.
		add_filter( 'cron_schedules', array( $this, 'add_cron_schedule' ) );
		if ( apply_filters( 'sunshine_square_background_reconcile', true ) ) {
			if ( ! wp_next_scheduled( 'sunshine_square_reconcile_pending' ) ) {
				wp_schedule_event( time(), 'sunshine_square_quarter_hour', 'sunshine_square_reconcile_pending' );
			}
		} elseif ( wp_next_scheduled( 'sunshine_square_reconcile_pending' ) ) {
			wp_clear_scheduled_hook( 'sunshine_square_reconcile_pending' );
		}

		add_action( 'wp', array( $this, 'init_setup' ) );

		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		// add_filter( 'sunshine_checkout_field_payment_method_square', array( $this, 'buttons' ) );

		add_action( 'wp_ajax_nopriv_sunshine_square_init_order', array( $this, 'init_order' ) );
		add_action( 'wp_ajax_sunshine_square_init_order', array( $this, 'init_order' ) );

		add_action( 'sunshine_checkout_process_payment_square', array( $this, 'process_payment' ) );

		add_action( 'wp', array( $this, 'check_order_paid' ) );

		// add_action( 'template_redirect', array( $this, 'square_return_listener' ), 999 );

		// add_filter( 'sunshine_order_transaction_url', array( $this, 'transaction_url' ) );

		add_filter( 'sunshine_admin_order_tabs', array( $this, 'admin_order_tab' ), 10, 2 );
		add_action( 'sunshine_admin_order_tab_square', array( $this, 'admin_order_tab_content_square' ) );

		add_action( 'sunshine_order_actions', array( $this, 'order_actions' ), 10, 2 );
		add_action( 'sunshine_order_actions_options', array( $this, 'order_actions_options' ) );
		add_action( 'sunshine_order_process_action_square_refund', array( $this, 'process_refund' ) );
		add_action( 'sunshine_order_process_action_square_recheck', array( $this, 'process_recheck' ) );

		add_action( 'sunshine_checkout_validation', array( $this, 'checkout_validation' ) );

	}

	/* ADMIN */
	public function options( $options ) {

		foreach ( $options as &$option ) {
			if ( $option['id'] == 'square_header' && $this->get_effective_application_fee_percent() > 0 ) {
				/* translators: %s is the application fee percentage */
				$option['description'] = sprintf( __( 'Note: An additional %s%% fee is added to each Square order and goes to Sunshine Photo Cart, on top of Square\'s own processing fees.', 'sunshine-photo-cart' ), $this->get_effective_application_fee_percent() ) . ' ' . $this->get_fee_addon_message();
			}
		}

		// TODO: Better descriptions and help on how to get the keys in square

		$options[] = array(
			'name'    => __( 'Mode', 'sunshine-photo-cart' ),
			'id'      => $this->id . '_mode',
			'type'    => 'radio',
			'options' => array(
				'live' => __( 'Live', 'sunshine-photo-cart' ),
				'test' => __( 'Sandbox', 'sunshine-photo-cart' ),
			),
			'default' => 'live',
		);

		$options[] = array(
			'name'             => __( 'Connect (Production)', 'sunshine-photo-cart' ),
			'id'               => $this->id . '_connect_live',
			'type'             => 'square_connect',
			'conditions'       => array(
				array(
					'field'   => $this->id . '_mode',
					'compare' => '==',
					'value'   => 'live',
					'action'  => 'show',
				),
			),
			'hide_system_info' => true,
		);

		$options[] = array(
			'name'             => __( 'Sandbox Settings', 'sunshine-photo-cart' ),
			'id'               => $this->id . '_sandbox_settings',
			'type'             => 'header',
			/* translators: %s is the URL to Square developer apps */
			'description'      => sprintf( __( 'Sandbox details can be created at: %s', 'sunshine-photo-cart' ), '<a href="https://developer.squareup.com/apps" target="_blank">https://developer.squareup.com/apps</a>' ),
			'conditions'       => array(
				array(
					'field'   => $this->id . '_mode',
					'compare' => '==',
					'value'   => 'test',
					'action'  => 'show',
				),
			),
			'hide_system_info' => true,
		);

		$options[] = array(
			'name'             => __( 'Sandbox Application ID', 'sunshine-photo-cart' ),
			'id'               => $this->id . '_application_id_test',
			'type'             => 'text',
			'conditions'       => array(
				array(
					'field'   => $this->id . '_mode',
					'compare' => '==',
					'value'   => 'test',
					'action'  => 'show',
				),
			),
			'hide_system_info' => true,
		);
		$options[] = array(
			'name'             => __( 'Sandbox Access Token', 'sunshine-photo-cart' ),
			'id'               => $this->id . '_access_token_test',
			'type'             => 'text',
			'conditions'       => array(
				array(
					'field'   => $this->id . '_mode',
					'compare' => '==',
					'value'   => 'test',
					'action'  => 'show',
				),
			),
			'hide_system_info' => true,
		);

		if ( $this->get_access_token( 'live' ) ) {
			$locations        = array( '' => __( 'Use default location', 'sunshine-photo-cart' ) );
			$square_locations = $this->get_option( 'locations_live' );
			if ( ! empty( $square_locations ) && is_array( $square_locations ) ) {
				$locations = array_merge( $locations, $square_locations );
			}
			$options[] = array(
				'name'             => __( 'Location (Production)', 'sunshine-photo-cart' ),
				'id'               => $this->id . '_location_id_live',
				'type'             => 'select',
				'options'          => $locations,
				'description'      => '<a href="' . wp_nonce_url( admin_url( 'admin.php?sunshine_square_refresh_locations' ), 'sunshine_square_refresh_locations' ) . '">' . __( 'Refresh locations', 'sunshine-photo-cart' ) . '</a>',
				'conditions'       => array(
					array(
						'field'   => $this->id . '_mode',
						'compare' => '==',
						'value'   => 'live',
						'action'  => 'show',
					),
				),
				'hide_system_info' => true,
			);
		}

		if ( $this->get_access_token( 'test' ) ) {
			$locations        = array( '' => __( 'Use default location', 'sunshine-photo-cart' ) );
			$square_locations = $this->get_option( 'locations_test' );
			if ( ! empty( $square_locations ) && is_array( $square_locations ) ) {
				$locations = array_merge( $locations, $square_locations );
			}
			$options[] = array(
				'name'             => __( 'Sandbox Location', 'sunshine-photo-cart' ),
				'id'               => $this->id . '_location_id_test',
				'type'             => 'select',
				'options'          => $locations,
				'description'      => '<a href="' . wp_nonce_url( admin_url( 'admin.php?sunshine_square_refresh_locations' ), 'sunshine_square_refresh_locations' ) . '">' . __( 'Refresh locations', 'sunshine-photo-cart' ) . '</a>',
				'conditions'       => array(
					array(
						'field'   => $this->id . '_mode',
						'compare' => '==',
						'value'   => 'test',
						'action'  => 'show',
					),
				),
				'hide_system_info' => true,
			);
		}

		return $options;
	}

	function square_connect_display( $field ) {

		if ( $field['id'] == 'square_connect_live' ) {
			$mode = 'live';
		} else {
			$mode = 'test';
		}

		$access_token = $this->get_access_token( $mode );

		if ( $access_token ) {
			?>

			<p><a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?sunshine_square_disconnect' ), 'sunshine_square_disconnect' ) ); ?>" class="button"><?php esc_html_e( 'Disconnect from Square', 'sunshine-photo-cart' ); ?></a></p>
			<p><a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?sunshine_square_refresh_token' ), 'sunshine_square_refresh_token' ) ); ?>"><?php esc_html_e( 'Refresh connection', 'sunshine-photo-cart' ); ?></a></p>

	<?php } else { ?>

			<p><a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin.php?sunshine_square_connect_start=1&mode=' . $mode ), 'sunshine_square_connect_start' ) ); ?>" class="button"><?php esc_html_e( 'Connect to Square', 'sunshine-photo-cart' ); ?></a></p>

			<?php
	}

	}

	/**
	 * Start a connect. The store makes a one-time secret and keeps it, and sends only its
	 * scrambled form. Square's answer can then only be turned into keys here, so
	 * sunshinephotocart.com never sees this store's keys.
	 */
	function square_connect_start() {

		if ( ! isset( $_GET['sunshine_square_connect_start'] ) || ! current_user_can( 'sunshine_manage_options' ) || ! check_admin_referer( 'sunshine_square_connect_start' ) ) {
			return;
		}

		$mode     = ( isset( $_GET['mode'] ) && 'test' === $_GET['mode'] ) ? 'test' : 'live';
		$verifier = rtrim( strtr( base64_encode( random_bytes( 64 ) ), '+/', '-_' ), '=' );
		set_transient( 'sunshine_square_connect_' . get_current_user_id(), array( 'verifier' => $verifier, 'mode' => $mode ), 15 * MINUTE_IN_SECONDS );

		$url = add_query_arg(
			array(
				'square_connect' => 1,
				'mode'           => $mode,
				'nonce'          => wp_create_nonce( 'sunshine_square_connect' ),
				'return_url'     => rawurlencode( admin_url( 'admin.php' ) ),
				'v'              => 3,
				'code_challenge' => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ),
			),
			'https://www.sunshinephotocart.com/'
		);
		wp_redirect( $url );
		exit;

	}

	function square_connect_return() {

		if ( ! isset( $_GET['sunshine_square_connect_return'] ) || ! current_user_can( 'sunshine_manage_options' ) ) {
			return false;
		}

		// Only a return carrying this admin's security code may use up the pending connect.
		$data    = false;
		$started = false;
		if ( ! empty( $_GET['nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['nonce'] ) ), 'sunshine_square_connect' ) ) {
			$started = get_transient( 'sunshine_square_connect_' . get_current_user_id() );
			delete_transient( 'sunshine_square_connect_' . get_current_user_id() );
		}
		if ( ! isset( $_GET['error'] ) && ! empty( $_GET['code'] ) && ! empty( $started['verifier'] ) ) {
			$mode = $started['mode'];
			$data = $this->oauth_token_request(
				$mode,
				array(
					'grant_type'    => 'authorization_code',
					'code'          => sanitize_text_field( wp_unslash( $_GET['code'] ) ),
					'code_verifier' => $started['verifier'],
				)
			);
		}

		if ( empty( $data['access_token'] ) || empty( $data['refresh_token'] ) ) {
			SPC()->notices->add_admin( 'square_connect_fail', __( 'Square could not be connected', 'sunshine-photo-cart' ), 'error' );
			wp_redirect( admin_url( 'admin.php?page=sunshine&section=payment_methods&payment_method=square' ) );
			exit;
		}

		$this->save_tokens( $mode, $data );
		$this->update_option( 'mode', $mode );
		SPC()->notices->delete_admin( 'square_reconnect' );
		SPC()->log( 'Square connected' );

		$this->get_locations( $mode );

		if ( ! wp_next_scheduled( 'sunshine_square_access_token_refresh' ) ) {
			$result = wp_schedule_event( time(), 'weekly', 'sunshine_square_access_token_refresh' );
			if ( is_wp_error( $result ) ) {
				SPC()->log( 'Square access token refresh not scheduled' );
			} else {
				SPC()->log( 'Square access token refresh scheduled' );
			}
		}

		if ( ! wp_next_scheduled( 'sunshine_square_refresh_fees' ) ) {
			$result = wp_schedule_event( time(), 'daily', 'sunshine_square_refresh_fees' );
			if ( is_wp_error( $result ) ) {
				SPC()->log( 'Square processing fee refresh not scheduled' );
			} else {
				SPC()->log( 'Square processing fee refresh scheduled' );
			}
		}

		SPC()->notices->add_admin( 'square_connected', __( 'Square has successfully been connected', 'sunshine-photo-cart' ), 'success' );

		wp_redirect( admin_url( 'admin.php?page=sunshine&section=payment_methods&payment_method=square' ) );
		exit;

	}

	function square_disconnect() {

		if ( ! isset( $_GET['sunshine_square_disconnect'] ) || ! check_admin_referer( 'sunshine_square_disconnect' ) || ! current_user_can( 'sunshine_manage_options' ) ) {
			return;
		}

		$this->setup();

		$mode = $this->get_mode_value();

		// Disconnect on sunshinephotocart.com
		$request = array(
			'body'    => array(
				'merchant_id'  => $this->get_merchant_id(),
				// Proves this site holds the connection, so nobody else can remove it.
				'access_token' => $this->get_access_token(),
				'mode'         => $mode,
			),
			'timeout' => 45,
		);

		// make the request
		$response = wp_remote_post( 'https://www.sunshinephotocart.com/?square_disconnect=1', $request );
		if ( is_wp_error( $response ) ) {
			SPC()->notices->add_admin( 'square_failed_disconnect', $response->get_error_message(), 'error' );
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ) );

		if ( isset( $body->error ) || isset( $body->data->error ) ) {
			/* translators: %s is the error message */
			SPC()->log( sprintf( __( 'Failed to remove association from Sunshine Photo Cart: %s', 'sunshine-photo-cart' ), $body->data->error ) );
			/* translators: %s is the error message */
			SPC()->notices->add_admin( 'square_failed_disconnect', sprintf( __( 'Failed to remove association from Sunshine Photo Cart: %s', 'sunshine-photo-cart' ), $body->data->error ), 'error' );
		}

		$this->update_option( 'access_token_' . $mode, '' );
		$this->update_option( 'refresh_token_' . $mode, '' );
		$this->update_option( 'merchant_id_' . $mode, '' );
		$this->update_option( 'locations_' . $mode, '' );
		$this->update_option( 'location_id_' . $mode, '' );
		$this->update_option( 'token_date_' . $mode, '' );
		$this->update_option( 'oauth_flow_' . $mode, '' );
		$this->update_option( 'refresh_expires_' . $mode, '' );
		SPC()->log( 'Square disconnected' );

		wp_clear_scheduled_hook( 'sunshine_square_access_token_refresh' );
		wp_clear_scheduled_hook( 'sunshine_square_refresh_fees' );
		SPC()->log( 'Square cron unscheduled' );

		SPC()->notices->add_admin( 'square_disconnected_success', __( 'Square has successfully been disconnected', 'sunshine-photo-cart' ), 'success' );

		wp_redirect( admin_url( 'admin.php?page=sunshine&section=payment_methods&payment_method=square' ) );
		exit;

	}

	function square_refresh_locations() {

		if ( ! isset( $_GET['sunshine_square_refresh_locations'] ) || ! check_admin_referer( 'sunshine_square_refresh_locations' ) ) {
			return;
		}

		SPC()->log( 'Square locations manually refresh triggered' );
		$this->get_locations();

		wp_redirect( admin_url( 'admin.php?page=sunshine&section=payment_methods&payment_method=square' ) );
		exit;

	}

	private function get_locations() {

		$this->setup();

		$response = $this->api_request( 'v2/locations', '', 'GET' );

		if ( is_wp_error( $response ) ) {
			SPC()->log( 'Failed Square location: ' . print_r( $response, 1 ) );
			SPC()->notices->add_admin( 'square_locations', __( 'Cannot get locations', 'sunshine-photo-cart' ) );
			return;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! empty( $body['errors'] ) ) {
			SPC()->log( 'Failed Square location body: ' . print_r( $body, 1 ) );
			SPC()->notices->add_admin( 'square_locations', __( 'Cannot get locations', 'sunshine-photo-cart' ) );
			return;
		}

		if ( empty( $body['locations'] ) ) {
			SPC()->log( 'Failed Square location body: ' . print_r( $body, 1 ) );
			SPC()->notices->add_admin( 'square_locations', __( 'Cannot get locations', 'sunshine-photo-cart' ) );
			return;
		}

		$locations = array();
		foreach ( $body['locations'] as $location ) {
			$locations[ $location['id'] ] = $location['name'] . ' (' . $location['address']['address_line_1'] . ')';
		}
		$this->update_option( 'locations_' . $this->get_mode_value(), $locations );
		SPC()->notices->add_admin( 'square_location_refresh', __( 'Locations refreshed from Square', 'sunshine-photo-cart' ) );
		SPC()->log( 'Square locations updated' );

	}

	function square_refresh_token() {

		if ( ! isset( $_GET['sunshine_square_refresh_token'] ) || ! current_user_can( 'sunshine_manage_options' ) || ! check_admin_referer( 'sunshine_square_refresh_token' ) ) {
			return;
		}

		$result = $this->refresh_token();
		wp_redirect( admin_url( 'admin.php?page=sunshine&section=payment_methods&payment_method=square' ) );
		exit;

	}

	function square_refresh_fee() {

		if ( ! isset( $_GET['sunshine_square_refresh_fee'] ) || empty( $_GET['post'] ) ) {
			return;
		}

		$order_id = intval( $_GET['post'] );
		if ( ! check_admin_referer( 'sunshine_square_refresh_fee_' . $order_id ) ) {
			return;
		}

		$order = sunshine_get_order( $order_id );
		if ( ! $order || ! $order->exists() || $order->get_payment_method() !== $this->id ) {
			return;
		}

		$payment_id = $order->get_meta_value( 'square_payment_id' );
		if ( ! $payment_id ) {
			return;
		}

		$this->setup( $order->get_mode() );

		$response = $this->api_request( 'v2/payments/' . $payment_id, '', 'GET' );
		if ( is_wp_error( $response ) ) {
			/* translators: %s: error message from Square */
			SPC()->notices->add_admin( 'square_refresh_fee_fail_' . $payment_id, sprintf( __( 'Could not refresh Square processing fee: %s', 'sunshine-photo-cart' ), $response->get_error_message() ), 'error' );
			wp_redirect( admin_url( 'post.php?post=' . $order_id . '&action=edit' ) );
			exit;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! empty( $body['payment']['processing_fee'] ) ) {
			$processing_fee_total = 0;
			foreach ( $body['payment']['processing_fee'] as $fee_entry ) {
				if ( isset( $fee_entry['amount_money']['amount'] ) ) {
					$processing_fee_total += intval( $fee_entry['amount_money']['amount'] );
				}
			}
			if ( $processing_fee_total > 0 ) {
				$order->update_meta_value( 'square_processing_fee', $processing_fee_total / $this->get_amount_multiplier() );
				SPC()->notices->add_admin( 'square_refresh_fee_success_' . $payment_id, __( 'Square processing fee refreshed', 'sunshine-photo-cart' ) );
			} else {
				SPC()->notices->add_admin( 'square_refresh_fee_empty_' . $payment_id, __( 'Square has not yet calculated the processing fee for this payment. Try again after the payment has settled.', 'sunshine-photo-cart' ) );
			}
		} else {
			SPC()->notices->add_admin( 'square_refresh_fee_empty_' . $payment_id, __( 'Square has not yet calculated the processing fee for this payment. Try again after the payment has settled.', 'sunshine-photo-cart' ) );
		}

		wp_redirect( admin_url( 'post.php?post=' . $order_id . '&action=edit' ) );
		exit;

	}

	public function refresh_processing_fees() {

		SPC()->log( 'Square processing fee refresh cron running' );

		$query = new WP_Query(
			array(
				'post_type'      => 'sunshine-order',
				'post_status'    => 'any',
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'date_query'     => array(
					array(
						'after'     => '30 days ago',
						'before'    => '24 hours ago',
						'inclusive' => false,
					),
				),
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'   => 'payment_method',
						'value' => $this->id,
					),
					array(
						'key'     => 'square_payment_id',
						'value'   => '',
						'compare' => '!=',
					),
					array(
						'relation' => 'OR',
						array(
							'key'     => 'square_processing_fee',
							'compare' => 'NOT EXISTS',
						),
						array(
							'key'   => 'square_processing_fee',
							'value' => '',
						),
					),
				),
			)
		);

		if ( empty( $query->posts ) ) {
			SPC()->log( 'Square processing fee refresh: no orders to refresh' );
			return;
		}

		SPC()->log( 'Square processing fee refresh: checking ' . count( $query->posts ) . ' orders' );

		$updated = 0;
		foreach ( $query->posts as $order_id ) {
			$order = sunshine_get_order( $order_id );
			if ( ! $order || ! $order->exists() ) {
				continue;
			}
			$payment_id = $order->get_meta_value( 'square_payment_id' );
			if ( ! $payment_id ) {
				continue;
			}
			$mode = $order->get_mode();
			if ( ! $this->get_access_token( $mode ) ) {
				continue;
			}

			$this->environmentUrl = ( $mode === 'live' ) ? 'https://connect.squareup.com' : 'https://connect.squareupsandbox.com';

			$response = $this->api_request( 'v2/payments/' . $payment_id, '', 'GET', $mode );
			if ( is_wp_error( $response ) ) {
				continue;
			}

			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( empty( $body['payment']['processing_fee'] ) ) {
				continue;
			}

			$total = 0;
			foreach ( $body['payment']['processing_fee'] as $fee_entry ) {
				if ( isset( $fee_entry['amount_money']['amount'] ) ) {
					$total += intval( $fee_entry['amount_money']['amount'] );
				}
			}
			if ( $total > 0 ) {
				$order->update_meta_value( 'square_processing_fee', $total / $this->get_amount_multiplier() );
				++$updated;
			}
		}

		SPC()->log( 'Square processing fee refresh: updated ' . $updated . ' orders' );

	}

	public function export_header( $headers ) {
		$headers[] = __( 'Square Processing Fee', 'sunshine-photo-cart' );
		return $headers;
	}

	public function export_row( $row, $order ) {
		$fee = '';
		if ( $order->get_payment_method() === $this->id ) {
			$fee = $order->get_meta_value( 'square_processing_fee' );
		}
		$row[] = $fee ? $fee : '';
		return $row;
	}


	public function refresh_token() {

		if ( 'pkce' === $this->get_option( 'oauth_flow_' . $this->get_mode_value() ) ) {
			return $this->refresh_token_direct();
		}

		$request = array(
			'body'    => array(
				'refresh_token' => $this->get_refresh_token(),
				'mode'          => $this->get_mode_value(),
			),
			'timeout' => 45,
		);

		// make the request
		$response = wp_remote_post( 'https://www.sunshinephotocart.com/?square_connect_refresh=1', $request );
		if ( is_wp_error( $response ) ) {
			SPC()->notices->add_admin( 'square_failed_refresh_connect', $response->get_error_message(), 'error' );
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ) );

		if ( isset( $body->error ) || isset( $body->data->error ) ) {
			/* translators: %s is the error message */
			SPC()->log( sprintf( __( 'Failed to refresh Square token: %s', 'sunshine-photo-cart' ), $body->data->error ) );
			/* translators: %s is the error message */
			SPC()->notices->add_admin( 'square_failed_refresh', sprintf( __( 'Failed to refresh Square token: %s', 'sunshine-photo-cart' ), $body->data->error ), 'error' );
			return false;
		}

		if ( $body->success ) {
			$mode          = $this->get_mode_value();
			$access_token  = $this->secure_token( sanitize_text_field( $body->data->access_token ), 'e' );
			$refresh_token = $this->secure_token( sanitize_text_field( $body->data->refresh_token ), 'e' );
			$this->update_option( 'access_token_' . $mode, $access_token );
			$this->update_option( 'refresh_token_' . $mode, $refresh_token );
			$this->update_option( 'merchant_id_' . $mode, $body->data->merchant_id );
			$this->update_option( 'token_date_' . $mode, current_time( 'timestamp' ) );
			SPC()->notices->add_admin( 'square_token_refresh', __( 'Square token successfully refreshed', 'sunshine-photo-cart' ), 'success' );
		}

	}

	/**
	 * Renew a connection made the new way, straight with Square. Each renewal key works once,
	 * so only one renewal may run at a time: a second one would use up the key and break the
	 * connection.
	 */
	private function refresh_token_direct() {

		$mode  = $this->get_mode_value();
		$owner = $this->lock_refresh();
		if ( ! $owner ) {
			return false;
		}

		$data = $this->oauth_token_request(
			$mode,
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $this->get_refresh_token( $mode ),
			)
		);
		if ( ! empty( $data['access_token'] ) && ! empty( $data['refresh_token'] ) ) {
			$this->save_tokens( $mode, $data );
		}
		$this->unlock_refresh( $owner );

		if ( empty( $data['access_token'] ) ) {
			SPC()->log( 'Failed to refresh Square token: ' . ( isset( $data['error'] ) ? $data['error'] : 'no answer from Square' ) );
			if ( ! empty( $data['refused'] ) ) {
				// Square answered and won't take this renewal key again. The current access key
				// keeps working until it expires, so there is time to reconnect.
				SPC()->notices->add_admin( 'square_failed_refresh', __( 'Square: your connection can no longer renew and will stop taking payments when the current key expires. Disconnect and connect Square again now.', 'sunshine-photo-cart' ), 'error' );
			} else {
				SPC()->notices->add_admin( 'square_failed_refresh', __( 'Square: could not reach Square to renew the connection. It will try again. If this message keeps coming back, disconnect and connect Square again.', 'sunshine-photo-cart' ), 'error' );
			}
			return false;
		}

		SPC()->log( 'Square token refreshed' );
		return true;

	}

	/**
	 * Only one renewal may run at a time. The lock is a row written straight to the database,
	 * so two requests can never both take it: WordPress's add_option() overwrites a row that
	 * already exists instead of failing. A lock older than a minute was left by a request that
	 * crashed, and is taken over in a single step that only one request can win.
	 *
	 * @return string|false This request's lock value, or false when another renewal holds it.
	 */
	private function lock_refresh() {
		global $wpdb;
		$name  = 'sunshine_square_refresh_lock';
		$owner = time() . ':' . wp_generate_password( 12, false );
		if ( $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $name, $owner ) ) ) {
			return $owner;
		}
		$current = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( time() - (int) $current < MINUTE_IN_SECONDS ) {
			return false;
		}
		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $owner, $name, $current ) );
		return $taken ? $owner : false;
	}

	private function unlock_refresh( $owner ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", 'sunshine_square_refresh_lock', $owner ) );
	}

	/**
	 * Ask Square for keys: with Square's answer and the one-time secret after connecting, or
	 * with the renewal key. Neither needs the app secret, so it goes straight to Square.
	 *
	 * @param string $mode 'live' or 'test'.
	 * @param array  $body Grant type and its fields.
	 * @return array Square's answer, or array with 'error'.
	 */
	private function oauth_token_request( $mode, $body ) {

		$body = array_merge(
			array(
				'client_id'    => $this->get_oauth_client_id( $mode ),
				'redirect_uri' => 'https://www.sunshinephotocart.com/?square_connect_return=1',
			),
			$body
		);

		$response = wp_remote_post(
			( 'live' === $mode ? 'https://connect.squareup.com' : 'https://connect.squareupsandbox.com' ) . '/oauth2/token',
			array(
				'headers' => array(
					'Content-Type'   => 'application/json',
					'Square-Version' => '2024-10-17',
				),
				'body'    => wp_json_encode( $body ),
				'timeout' => 30,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array( 'error' => $response->get_error_message() );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $data['access_token'] ) ) {
			$code = (int) wp_remote_retrieve_response_code( $response );
			return array(
				'error'   => ! empty( $data['errors'][0]['detail'] ) ? $data['errors'][0]['detail'] : wp_remote_retrieve_body( $response ),
				// Square looked at the request and said no, rather than the request getting lost.
				'refused' => $code >= 400 && $code < 500,
			);
		}
		return $data;

	}

	/**
	 * The Sunshine Photo Cart app's public ID at Square.
	 */
	private function get_oauth_client_id( $mode ) {
		return apply_filters( 'sunshine_square_oauth_client_id', ( 'live' === $mode ) ? 'sq0idp-19QAyk7l68V7ymxc2Fl9EQ' : 'sandbox-sq0idb-aNDJReIdhctf2o3OZA0FTA', $mode );
	}

	/**
	 * Save keys from a new-style connect or renewal.
	 */
	private function save_tokens( $mode, $data ) {
		$this->update_option( 'access_token_' . $mode, $this->secure_token( sanitize_text_field( $data['access_token'] ), 'e' ) );
		$this->update_option( 'refresh_token_' . $mode, $this->secure_token( sanitize_text_field( $data['refresh_token'] ), 'e' ) );
		$this->update_option( 'merchant_id_' . $mode, sanitize_text_field( $data['merchant_id'] ) );
		$this->update_option( 'token_date_' . $mode, current_time( 'timestamp' ) );
		$this->update_option( 'oauth_flow_' . $mode, 'pkce' );
		$this->update_option( 'refresh_expires_' . $mode, ! empty( $data['refresh_token_expires_at'] ) ? strtotime( $data['refresh_token_expires_at'] ) : '' );
	}

	/**
	 * New-style connections stop working if they go 90 days without a renewal, for example
	 * when a site's scheduled tasks don't run. Renew on any admin page once a week as well.
	 */
	public function maybe_refresh_token() {
		if ( wp_doing_ajax() || ! current_user_can( 'sunshine_manage_options' ) ) {
			return;
		}
		$mode = $this->get_mode_value();
		if ( 'pkce' !== $this->get_option( 'oauth_flow_' . $mode ) ) {
			return;
		}
		if ( current_time( 'timestamp' ) - (int) $this->get_option( 'token_date_' . $mode ) > WEEK_IN_SECONDS ) {
			$this->refresh_token_direct();
		}
	}

	/**
	 * Warn when a connection is about to stop renewing, and ask stores connected the old way
	 * to connect again so their keys stop passing through sunshinephotocart.com.
	 */
	public function connection_notices() {
		if ( ! current_user_can( 'sunshine_manage_options' ) ) {
			return;
		}
		$mode = $this->get_mode_value();
		if ( 'live' !== $mode || ! $this->get_option( 'refresh_token_live' ) ) {
			return;
		}
		if ( 'pkce' !== $this->get_option( 'oauth_flow_live' ) ) {
			SPC()->notices->add_admin(
				'square_reconnect',
				sprintf(
					/* translators: %s: link to the Square settings */
					__( 'Square: <a href="%s">disconnect and connect Square again</a> to use the more secure connection, where only your site holds your Square keys.', 'sunshine-photo-cart' ),
					esc_url( admin_url( 'admin.php?page=sunshine&section=payment_methods&payment_method=square' ) )
				),
				'warning',
				true
			);
			return;
		}
		$expires = (int) $this->get_option( 'refresh_expires_live' );
		if ( $expires && $expires - time() < 14 * DAY_IN_SECONDS ) {
			SPC()->notices->add_admin( 'square_expiring', __( 'Square: your connection has not renewed lately and will stop working soon. Disconnect and connect Square again to keep taking payments.', 'sunshine-photo-cart' ), 'error' );
		}
	}

	private function secure_token( $string, $method = 'e' ) {

		// Set default output value
		$output = null;

		// Set secret keys
		$secret_key = wp_salt();
		$secret_iv  = wp_salt( 'secure_auth' );
		$key        = hash( 'sha256', $secret_key );
		$iv         = substr( hash( 'sha256', $secret_iv ), 0, 16 );

		// Check whether encryption or decryption
		if ( $method == 'e' ) {
			$output = base64_encode( openssl_encrypt( $string, 'AES-256-CBC', $key, 0, $iv ) );
		} elseif ( $method == 'd' ) {
			$output = openssl_decrypt( base64_decode( $string ), 'AES-256-CBC', $key, 0, $iv );
		}

		return $output;

	}

	/* PUBLIC */
	public function init_setup() {

		if ( ! is_sunshine_page( 'checkout' ) ) {
			return;
		}

		$this->setup();

	}

	private function setup( $mode = '' ) {

		if ( empty( $mode ) ) {
			$mode = $this->get_mode_value();
		}

		if ( empty( $this->get_access_token( $mode ) ) ) {
			return false;
		}

		$this->environmentUrl = ( $mode === 'live' ) ? 'https://connect.squareup.com' : 'https://connect.squareupsandbox.com';

		if ( empty( SPC()->cart ) ) {
			SPC()->cart->setup();
		}
		$this->total    = $this->to_square_amount( SPC()->cart->get_total() );
		$this->currency = SPC()->get_option( 'currency' );

	}

	private function get_merchant_id( $mode = '' ) {
		if ( empty( $mode ) ) {
			$mode = $this->get_mode_value();
		}
		$merchant_id = $this->get_option( 'merchant_id_' . $mode );
		return $merchant_id;
	}

	private function get_access_token( $mode = '' ) {
		if ( empty( $mode ) ) {
			$mode = $this->get_mode_value();
		}
		$access_token = $this->get_option( 'access_token_' . $mode );
		if ( $mode == 'live' || $this->get_option( 'oauth_flow_' . $mode ) ) {
			$access_token = $this->secure_token( $access_token, 'd' );
		}
		return $access_token;
	}

	private function get_refresh_token( $mode = '' ) {
		if ( empty( $mode ) ) {
			$mode = $this->get_mode_value();
		}
		$access_token = $this->get_option( 'refresh_token_' . $mode );
		$access_token = $this->secure_token( $access_token, 'd' );
		return $access_token;
	}

	private function get_location_id( $mode = '' ) {
		if ( empty( $mode ) ) {
			$mode = $this->get_mode_value();
		}
		$location_id = $this->get_option( 'location_id_' . $mode );
		if ( empty( $location_id ) ) {
			$locations = $this->get_option( 'locations_' . $mode );
			if ( ! empty( $locations ) && is_array( $locations ) ) {
				$location_id = array_key_first( $locations );
			}
		}
		return $location_id;
	}

	public function get_application_id() {
		if ( $this->get_mode_value() == 'live' ) {
			// return 'sandbox-sq0idb-aNDJReIdhctf2o3OZA0FTA';
			return 'sq0idp-19QAyk7l68V7ymxc2Fl9EQ';
		}
		return $this->get_option( 'application_id_test' );
	}

	public function is_allowed() {
		if ( ! empty( $this->get_access_token() ) && ! empty( $this->get_application_id() ) ) {
			return true;
		}
		return false;
	}

	public function enqueue_scripts() {

		if ( ! is_sunshine_page( 'checkout' ) ) {
			return false;
		}

		if ( $this->get_mode_value() == 'live' ) {
			wp_enqueue_script( 'sunshine-square', 'https://web.squarecdn.com/v1/square.js' );
		} else {
			wp_enqueue_script( 'sunshine-square', 'https://sandbox.web.squarecdn.com/v1/square.js' );
		}
		wp_enqueue_script( 'sunshine-square-processing', SUNSHINE_PHOTO_CART_URL . '/assets/js/square-processing.js', array( 'jquery' ), SUNSHINE_PHOTO_CART_VERSION, true );
		wp_localize_script(
			'sunshine-square-processing',
			'spc_square_vars',
			array(
				'application_id' => $this->get_application_id(),
				'location_id'    => $this->get_location_id(),
				'currency'       => $this->currency,
				'total'          => SPC()->cart->get_total(), // Base currency for JavaScript SDK
				'ajax_url'       => admin_url( 'admin-ajax.php' ),
				'security'       => wp_create_nonce( 'sunshine_square' ),
			)
		);

	}

	public function get_fields() {

		ob_start();

		if ( $this->get_mode_value() == 'test' ) {
			echo '<div class="sunshine--payment--test">' . esc_html__( 'This will be processed as a test payment and no real money will be exchanged', 'sunshine-photo-cart' ) . '</div>';
		}

		?>

		<div id="sunshine-square-payment">
			<div id="sunshine-square-payment-fields"></div>
			<div id="sunshine-square-payment-errors"></div>
		</div>

		<?php
		$output = ob_get_contents();
		ob_end_clean();
		return $output;

	}

	public function get_application_fee_percent() {
		return floatval( apply_filters( 'sunshine_square_application_fee_percent', 5 ) );
	}

	public function get_effective_application_fee_percent() {

		$percentage = $this->get_application_fee_percent();

		// Some countries do not allow us to use application fees. If we are in one of those
		// countries, we should set the percentage to 0. This is a temporary fix until we
		// have a better solution or until all countries allow us to use application fees.
		$country                             = SPC()->get_option( 'country' );
		$countries_to_allow_application_fees = array(
			'US',
		);
		if ( ! in_array( $country, $countries_to_allow_application_fees ) ) {
			$percentage = 0;
		}

		return $percentage;

	}

	public function get_order_application_fee( $order ) {
		return $this->get_app_fee( $order );
	}

	private function get_application_fee_amount() {

		$percentage = $this->get_effective_application_fee_percent();

		if ( $percentage <= 0 ) {
			return 0;
		}

		$percentage = floatval( $percentage );

		return intval( round( $this->total * ( $percentage / 100 ) ) );

	}

	public function get_idempotency_key( $key_input = '', $append_key_input = true ) {

		if ( '' === $key_input ) {
			$key_input = uniqid( '', false );
		}

		return substr( apply_filters( 'sunshine_square_idempotency_key', sha1( get_option( 'siteurl' ) . $key_input ) . ( $append_key_input ? ':' . $key_input : '' ) ), -40 );
	}

	private function api_request( $endpoint, $body = array(), $method = 'POST', $mode = '', $timeout = 45 ) {

		if ( empty( $mode ) ) {
			$mode = $this->get_mode_value();
		}

		$url  = trailingslashit( $this->environmentUrl ) . $endpoint;
		$args = array(
			'method'  => $method,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->get_access_token( $mode ),
				'Content-Type'  => 'application/json',
				'Accept'        => 'application/json',
			),
			'body'    => ( ! empty( $body ) ) ? json_encode( $body ) : '',
			'timeout' => $timeout,
		);

		return wp_remote_request( $url, $args );

	}

	private function build_square_order_args( $order ) {

		$price_has_tax = SPC()->get_option( 'price_has_tax' ) === 'yes';

		// Credits, gift cards (fees below zero) and, with discounts after tax, the discount come
		// off after tax. Square always takes a discount off before working out tax, so it would
		// charge less tax than the order has. When any are on the order (and tax is added on top
		// of prices), the order's own tax is sent as a line item instead of as a Square tax.
		$fees_below_zero = 0;
		foreach ( (array) $order->get_fees() as $fee ) {
			if ( floatval( $fee['amount'] ) < 0 ) {
				$fees_below_zero -= floatval( $fee['amount'] );
			}
		}
		$after_tax_reduction = floatval( $order->get_credits() ) + $fees_below_zero;
		if ( SPC()->get_option( 'discount_after_tax' ) ) {
			$after_tax_reduction += floatval( $order->get_discount() );
		}
		$tax_as_line  = ! $price_has_tax && $order->get_tax() > 0 && $after_tax_reduction > 0;
		$square_taxes = $order->get_tax() > 0 && ! $tax_as_line;

		// One Square tax per rate. Shipping uses the cart's rate; a product can have its own
		// rate through the sunshine_cart_item_tax_rate filter, the same way the cart taxes it.
		$cart_tax_rate = SPC()->cart->get_tax_rate();
		$tax_rates     = array();
		$tax_uid_for   = function ( $rate ) use ( &$tax_rates ) {
			$key = number_format( floatval( $rate ) * 100, 5, '.', '' );
			if ( ! isset( $tax_rates[ $key ] ) ) {
				$tax_rates[ $key ] = 'tax-' . ( count( $tax_rates ) + 1 );
			}
			return $tax_rates[ $key ];
		};
		if ( $square_taxes && ! empty( $cart_tax_rate['rate'] ) ) {
			$tax_uid_for( $cart_tax_rate['rate'] );
		}

		$line_items = array();
		$item_lines = array(); // Product lines by their index in $line_items: taxed by Square, and amount in cents.
		foreach ( $order->get_items() as $item ) {
			$qty           = max( 1, intval( $item->get_qty() ) );
			$discount      = floatval( $item->get_discount() );
			$item_tax_rate = $item->is_taxable() ? apply_filters( 'sunshine_cart_item_tax_rate', $cart_tax_rate, $item ) : array();

			if ( $price_has_tax && $item->is_taxable() ) {
				// Tax-inclusive mode: send the price the customer actually sees.
				// Square is told (via the taxes block below) that this tax is INCLUSIVE
				// so it does not add it again. Per-line discount is also in inclusive currency.
				$per_unit_inclusive = floatval( $item->get_price() ) + floatval( $item->get_tax() );
				$line_amount        = ( $per_unit_inclusive * $qty ) - $discount;
			} else {
				$line_amount = $item->get_total();
			}

			// Square multiplies the price of one by the quantity. When the line total does not
			// split evenly (7 for 20.98), send it as two lines one cent apart so they add up exactly.
			$line_cents = $this->to_square_amount( $line_amount );
			$unit_cents = intdiv( $line_cents, $qty );
			$extra      = $line_cents - ( $unit_cents * $qty );
			$parts      = array(
				array( $qty - $extra, $unit_cents ),
				array( $extra, $unit_cents + 1 ),
			);

			foreach ( $parts as list( $part_qty, $part_cents ) ) {
				if ( $part_qty <= 0 ) {
					continue;
				}
				$line_item = array(
					'name'             => substr( $item->get_name_raw(), 0, 512 ),
					'quantity'         => (string) $part_qty,
					'base_price_money' => array(
						'amount'   => $part_cents,
						'currency' => $this->currency,
					),
				);
				$line_taxed = $square_taxes && $item->is_taxable() && ! empty( $item_tax_rate['rate'] );
				if ( $line_taxed ) {
					$line_item['applied_taxes'] = array( array( 'tax_uid' => $tax_uid_for( $item_tax_rate['rate'] ) ) );
				}
				$item_lines[ count( $line_items ) ] = array(
					'taxed' => $line_taxed,
					'cents' => $part_cents * $part_qty,
				);
				$line_items[] = $line_item;
			}
		}

		foreach ( (array) $order->get_fees() as $fee ) {
			// Square can't take a line item below zero, so gift cards go in the discount below.
			if ( floatval( $fee['amount'] ) <= 0 ) {
				continue;
			}
			$line_items[] = array(
				'name'             => substr( $fee['name'], 0, 512 ),
				'quantity'         => '1',
				'base_price_money' => array(
					'amount'   => $this->to_square_amount( $fee['amount'] ),
					'currency' => $this->currency,
				),
			);
		}

		if ( $tax_as_line ) {
			$line_items[] = array(
				'name'             => substr( $order->get_tax_label(), 0, 512 ),
				'quantity'         => '1',
				'base_price_money' => array(
					'amount'   => $this->to_square_amount( $order->get_tax() ),
					'currency' => $this->currency,
				),
			);
		}

		$order_data = array(
			'location_id'  => $this->get_location_id(),
			'reference_id' => substr( (string) $order->get_order_number(), 0, 40 ),
			'line_items'   => $line_items,
		);

		if ( $order->get_shipping() > 0 ) {
			$shipping_name    = $order->get_shipping_method_name() ? $order->get_shipping_method_name() : __( 'Shipping', 'sunshine-photo-cart' );
			$shipping_taxable = ( $order->get_shipping_tax() > 0 );
			$shipping_amount  = floatval( $order->get_shipping() );
			if ( $price_has_tax && $shipping_taxable ) {
				// INCLUSIVE tax: send the inclusive shipping amount so it agrees
				// with the inclusive-priced line items above.
				$shipping_amount += floatval( $order->get_shipping_tax() );
			}
			$service_charge = array(
				'uid'                => 'shipping',
				'name'               => substr( $shipping_name, 0, 255 ),
				'amount_money'       => array(
					'amount'   => $this->to_square_amount( $shipping_amount ),
					'currency' => $this->currency,
				),
				'calculation_phase'  => 'SUBTOTAL_PHASE',
				'taxable'            => $shipping_taxable && $square_taxes && ! empty( $cart_tax_rate['rate'] ),
			);
			if ( $service_charge['taxable'] ) {
				$service_charge['applied_taxes'] = array( array( 'tax_uid' => $tax_uid_for( $cart_tax_rate['rate'] ) ) );
			}
			$order_data['service_charges'] = array( $service_charge );
		}

		foreach ( $tax_rates as $percentage => $tax_uid ) {
			$order_data['taxes'][] = array(
				'uid'        => $tax_uid,
				'name'       => $order->get_tax_label(),
				'percentage' => (string) $percentage,
				'scope'      => 'LINE_ITEM',
				'type'       => $price_has_tax ? 'INCLUSIVE' : 'ADDITIVE',
			);
		}

		$discount_total = floatval( $order->get_discount() ) + floatval( $order->get_credits() ) + $fees_below_zero;
		if ( $discount_total > 0 ) {
			$discount_names = $order->get_discount_names();
			$discount_label = ! empty( $discount_names )
				/* translators: %s is a comma-separated list of discount codes */
				? sprintf( __( 'Discount: %s', 'sunshine-photo-cart' ), implode( ', ', (array) $discount_names ) )
				: __( 'Discount', 'sunshine-photo-cart' );

			$order_data['discounts'] = array();
			$line_discounts          = $square_taxes ? $this->get_line_discounts( $order, $item_lines ) : array();
			foreach ( $line_discounts as $uid => $line_discount ) {
				$order_data['discounts'][] = array(
					'uid'          => $uid,
					'name'         => substr( $discount_label, 0, 255 ),
					'amount_money' => array(
						'amount'   => $line_discount['cents'],
						'currency' => $this->currency,
					),
					'scope'        => 'LINE_ITEM',
				);
				foreach ( $line_discount['lines'] as $index ) {
					$line_items[ $index ]['applied_discounts'][] = array( 'discount_uid' => $uid );
				}
			}
			if ( ! empty( $line_discounts ) ) {
				// The codes are on their lines. Credits and gift cards stay an order discount.
				$discount_total          -= floatval( $order->get_discount() );
				$order_data['line_items'] = $line_items;
			}

			if ( empty( $line_discounts ) || $discount_total > 0.005 ) {
				$order_data['discounts'][] = array(
					'uid'          => 'discount-1',
					'name'         => substr( $discount_label, 0, 255 ),
					'amount_money' => array(
						'amount'   => $this->to_square_amount( $discount_total ),
						'currency' => $this->currency,
					),
					'scope'        => 'ORDER',
				);
			}
		}

		return array( 'order' => $order_data );

	}

	/**
	 * Discount codes on the lines they came off, instead of one order discount that Square
	 * spreads over every line. Square works out tax after discounts, so a code for an untaxed
	 * product spread onto a taxed one gives less tax than the order has. The part of the codes
	 * that came off taxed things goes on the taxed lines and the rest on the untaxed ones, the way
	 * Sunshine worked out its tax. Square shares a line discount over its lines by price.
	 *
	 * Only used when the order has both taxed and untaxed product lines; otherwise an order
	 * discount comes out the same.
	 *
	 * @param SPC_Order $order      The order.
	 * @param array     $item_lines Product lines by index: taxed (bool) and cents.
	 * @return array Discount uid => cents and lines (indexes), or empty to use an order discount.
	 */
	private function get_line_discounts( $order, $item_lines ) {
		$order_discount = floatval( $order->get_discount() );
		if ( $order_discount <= 0 || empty( SPC()->cart ) ) {
			return array();
		}

		$groups = array(
			'discount-taxed'   => array( 'cents' => 0, 'room' => 0, 'lines' => array() ),
			'discount-untaxed' => array( 'cents' => 0, 'room' => 0, 'lines' => array() ),
		);
		foreach ( $item_lines as $index => $line ) {
			$key                         = $line['taxed'] ? 'discount-taxed' : 'discount-untaxed';
			$groups[ $key ]['room']     += $line['cents'];
			$groups[ $key ]['lines'][]   = $index;
		}
		if ( empty( $groups['discount-taxed']['lines'] ) || empty( $groups['discount-untaxed']['lines'] ) ) {
			return array();
		}

		// How much of the discount was on taxed things is only known from the discount codes.
		$total = 0;
		$taxed = 0;
		foreach ( (array) SPC()->cart->get_discounts() as $discount ) {
			if ( is_a( $discount, 'SPC_Discount' ) ) {
				$total += floatval( $discount->get_total() );
				$taxed += floatval( $discount->get_total( true ) );
			}
		}
		if ( $this->to_square_amount( $total ) !== $this->to_square_amount( $order_discount ) ) {
			return array();
		}

		$groups['discount-taxed']['cents']   = $this->to_square_amount( $taxed );
		$groups['discount-untaxed']['cents'] = $this->to_square_amount( $order_discount ) - $groups['discount-taxed']['cents'];

		$line_discounts = array();
		foreach ( $groups as $uid => $group ) {
			if ( $group['cents'] < 0 || $group['cents'] > $group['room'] ) {
				return array();
			}
			if ( $group['cents'] > 0 ) {
				$line_discounts[ $uid ] = array(
					'cents' => $group['cents'],
					'lines' => $group['lines'],
				);
			}
		}
		return $line_discounts;
	}

	private function cancel_square_order( $square_order_id, $version ) {
		if ( empty( $square_order_id ) ) {
			return;
		}
		$response = $this->api_request(
			'v2/orders/' . $square_order_id,
			array(
				'order'           => array(
					'version' => max( 1, intval( $version ) ),
					'state'   => 'CANCELED',
				),
				'idempotency_key' => substr( 'c_' . sha1( 'cancel:' . $square_order_id ), 0, 40 ),
			),
			'PUT'
		);
		if ( is_wp_error( $response ) ) {
			SPC()->log( 'Square Orders API: failed to cancel orphan order ' . $square_order_id . ': ' . $response->get_error_message() );
			return;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			SPC()->log( 'Square Orders API: cancelled orphan order ' . $square_order_id );
		} else {
			SPC()->log( 'Square Orders API: cancel returned HTTP ' . $code . ' for ' . $square_order_id . ' body: ' . wp_remote_retrieve_body( $response ) );
		}
	}

	/**
	 * Retrieve a Square Order and return the payment id of its first tender, if
	 * any. Used to recover a payment whose CreatePayment response was lost before
	 * we could store its id: the order holds a tender that references the payment.
	 * Returns '' when the order has no completed tender yet.
	 */
	private function get_payment_id_from_order( $square_order_id, $mode ) {
		if ( empty( $square_order_id ) || ! $this->get_access_token( $mode ) ) {
			return '';
		}
		$this->environmentUrl = ( $mode === 'live' ) ? 'https://connect.squareup.com' : 'https://connect.squareupsandbox.com';
		$response = $this->api_request( 'v2/orders/' . $square_order_id, '', 'GET', $mode );
		if ( is_wp_error( $response ) ) {
			SPC()->log( 'get_payment_id_from_order: WP_Error ' . $response->get_error_message() );
			return '';
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $body['order']['tenders'] ) || ! is_array( $body['order']['tenders'] ) ) {
			return '';
		}
		foreach ( $body['order']['tenders'] as $tender ) {
			if ( ! empty( $tender['payment_id'] ) ) {
				return $tender['payment_id'];
			}
			if ( ! empty( $tender['id'] ) ) {
				return $tender['id'];
			}
		}
		return '';
	}

	public function init_order() {

		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( $_POST['security'], 'sunshine_square' ) ) {
			wp_send_json_error( array( 'reasons' => __( 'Failed to pass security', 'sunshine-photo-cart' ) ) );
			return;
		}

		if ( empty( $_POST['source_id'] ) ) {
			wp_send_json_error( array( 'reasons' => __( 'No source ID', 'sunshine-photo-cart' ) ) );
			return;
		}

		$source_id = sanitize_text_field( $_POST['source_id'] );

		SPC()->log( 'Square init order source_id: ' . $source_id );

		$this->setup();

		$order_id = SPC()->session->get( 'checkout_order_id' );
		$order    = $order_id ? sunshine_get_order( $order_id ) : null;

		// If this order is already paid, do not charge again. This happens when a
		// prior attempt succeeded but the customer re-submitted (re-entered card,
		// double-click, refresh). Each card entry produces a new single-use Square
		// token, so charging again would either double-charge or trip Square's
		// idempotency-reuse error. Return success so the checkout flow continues to
		// the received page; process_order() bails on its own is_paid() guard.
		if ( $order && $order->exists() && $order->is_paid() ) {
			SPC()->log( 'Square init order: order ' . $order->get_id() . ' is already paid, skipping charge' );
			wp_send_json_success( array( 'payment_id' => $order->get_meta_value( 'square_payment_id' ) ) );
			return;
		}

		// Reuse the same idempotency key for every attempt on this order so
		// refreshes, network retries, and double-submits don't create duplicate
		// charges. Stored on the order itself (not the session) so the key is
		// tied to the order, not to the user's browser session. Cleared only
		// when Square reports a payment-method failure (declined card etc.)
		// so the customer can retry the same order with a different card.
		$idempotency_key = '';
		if ( $order && $order->exists() ) {
			$idempotency_key = $order->get_meta_value( 'square_idempotency_key' );
		}
		if ( empty( $idempotency_key ) ) {
			$idempotency_key = $this->get_idempotency_key( $source_id );
			if ( $order && $order->exists() ) {
				$order->update_meta_value( 'square_idempotency_key', $idempotency_key );
			}
		}

		$args = array(
			'source_id'       => $source_id,
			'idempotency_key' => $idempotency_key,
			'amount_money'    => array(
				'amount'   => $this->total,
				'currency' => $this->currency,
			),
			'autocomplete'    => true,
			'location_id'     => $this->get_location_id(),
		);

		if ( ! empty( $_POST['verification_token'] ) ) {
			$args['verification_token'] = sanitize_text_field( $_POST['verification_token'] );
		}

		if ( $order && $order->exists() ) {
			$args['reference_id'] = substr( (string) $order->get_order_number(), 0, 40 );
			$args['note']         = substr( $order->get_name(), 0, 500 );
		}

		$email = SPC()->cart->get_checkout_data_item( 'email' );
		if ( ! empty( $email ) ) {
			$args['buyer_email_address'] = $email;
		}

		$billing_address = array(
			'first_name'                      => SPC()->cart->get_checkout_data_item( 'first_name' ),
			'last_name'                       => SPC()->cart->get_checkout_data_item( 'last_name' ),
			'address_line_1'                  => SPC()->cart->get_checkout_data_item( 'billing_address1' ),
			'address_line_2'                  => SPC()->cart->get_checkout_data_item( 'billing_address2' ),
			'locality'                        => SPC()->cart->get_checkout_data_item( 'billing_city' ),
			'administrative_district_level_1' => SPC()->cart->get_checkout_data_item( 'billing_state' ),
			'postal_code'                     => SPC()->cart->get_checkout_data_item( 'billing_postcode' ),
			'country'                         => SPC()->cart->get_checkout_data_item( 'billing_country' ),
		);
		$billing_address = array_filter( $billing_address );
		if ( ! empty( $billing_address ) ) {
			$args['billing_address'] = $billing_address;
		}

		$app_fee = $this->get_application_fee_amount();
		if ( $app_fee ) {
			$args['app_fee_money'] = array(
				'amount'   => $app_fee,
				'currency' => $this->currency,
			);
		}

		$square_order_id = '';
		SPC()->log( 'Square Orders API: starting. order_id=' . ( $order_id ?: 'none' ) . ', $order exists=' . ( $order && $order->exists() ? 'yes' : 'no' ) );
		if ( $order && $order->exists() ) {
			$order_args = $this->build_square_order_args( $order );
			$order_args['idempotency_key'] = substr( 'o_' . sha1( 'order:' . $idempotency_key ), 0, 40 );

			SPC()->log( 'Square Orders API request payload: ' . wp_json_encode( $order_args ) );

			$order_response = $this->api_request( 'v2/orders', $order_args );
			if ( is_wp_error( $order_response ) ) {
				SPC()->log( 'Square Orders API: WP_Error - ' . $order_response->get_error_message() );
			} else {
				$response_code = wp_remote_retrieve_response_code( $order_response );
				$raw_body      = wp_remote_retrieve_body( $order_response );
				SPC()->log( 'Square Orders API: HTTP ' . $response_code . ' response body: ' . $raw_body );

				$order_body = json_decode( $raw_body, true );
				if ( ! empty( $order_body['errors'] ) ) {
					SPC()->log( 'Square Orders API: returned errors: ' . wp_json_encode( $order_body['errors'] ) );
				} elseif ( ! empty( $order_body['order']['id'] ) && isset( $order_body['order']['total_money']['amount'] ) ) {
					$square_total = intval( $order_body['order']['total_money']['amount'] );
					SPC()->log( sprintf( 'Square Orders API: created order %s, square_total=%d, sunshine_total=%d, match=%s', $order_body['order']['id'], $square_total, $this->total, ( $square_total === intval( $this->total ) ? 'yes' : 'NO' ) ) );
					if ( $square_total === intval( $this->total ) ) {
						$square_order_id  = $order_body['order']['id'];
						$args['order_id'] = $square_order_id;
					} else {
						// Cancel the orphan Square Order so the merchant does not see
						// an OPEN unpaid order with the wrong total sitting in their
						// dashboard. The fallback bare payment still goes through.
						$this->cancel_square_order( $order_body['order']['id'], intval( $order_body['order']['version'] ?? 1 ) );
					}
				} else {
					SPC()->log( 'Square Orders API: missing order.id or total_money in response' );
				}
			}
		}

		$response = $this->api_request( 'v2/payments', $args );

		if ( is_wp_error( $response ) ) {
			SPC()->log( 'Failed Square payment request: ' . print_r( $response, 1 ) );
			wp_send_json_error( array( 'reasons' => $response->get_error_message() ) );
			return;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! empty( $body['errors'] ) ) {
			SPC()->log( 'Failed Square payment body: ' . print_r( $body, 1 ) );

			$is_payment_method_error = false;
			$is_idempotency_reuse    = false;
			foreach ( $body['errors'] as $error ) {
				$category = isset( $error['category'] ) ? $error['category'] : '';
				$code     = isset( $error['code'] ) ? $error['code'] : '';
				if ( $category === 'PAYMENT_METHOD_ERROR' ) {
					$is_payment_method_error = true;
				}
				if ( $code === 'IDEMPOTENCY_KEY_REUSED' ) {
					$is_idempotency_reuse = true;
				}
			}

			// Declined card etc. - clear the stored key so the customer can retry
			// with another card on a fresh key.
			if ( $is_payment_method_error && $order && $order->exists() ) {
				$order->update_meta_value( 'square_idempotency_key', '' );
			}

			// Idempotency reuse: the customer re-entered their card (Square issues a
			// new single-use token each time), so this request carried the stored key
			// from a prior attempt but a different source_id, and Square rejected the
			// mismatch. A prior attempt already exists under that key - recover it
			// rather than charging again or showing the raw Square error.
			if ( $is_idempotency_reuse && $order && $order->exists() ) {
				SPC()->log( 'Square payment: IDEMPOTENCY_KEY_REUSED for order ' . $order->get_id() . ', attempting recovery' );

				$known_payment_id = $order->get_meta_value( 'square_payment_id' );

				// If we never recorded a payment id, the first attempt's payment may
				// have succeeded but its response was lost before we could store it.
				// The Square Order created earlier in THIS request is the same one the
				// first attempt created (the order idempotency key is deterministic),
				// so pull the payment id off its tender and recover from that.
				if ( empty( $known_payment_id ) && ! empty( $square_order_id ) ) {
					$recovered_payment_id = $this->get_payment_id_from_order( $square_order_id, $order->get_mode() );
					if ( $recovered_payment_id ) {
						$order->update_meta_value( 'square_payment_id', $recovered_payment_id );
						$known_payment_id = $recovered_payment_id;
						SPC()->log( 'Square payment: recovered payment id ' . $recovered_payment_id . ' from Square order ' . $square_order_id );
					}
				}

				if ( $known_payment_id ) {
					$result = $this->reconcile_order( $order, array( 'force' => true ) );
					if ( ! empty( $result['action'] ) && $result['action'] === 'finalized' ) {
						wp_send_json_success( array( 'payment_id' => $order->get_meta_value( 'square_payment_id' ) ) );
						return;
					}
				}
				wp_send_json_error(
					array(
						'reasons' => __( 'Your payment was already submitted and is being verified. Please refresh this page in a moment to continue - you do not need to re-enter your card.', 'sunshine-photo-cart' ),
					)
				);
				return;
			}

			wp_send_json_error( array( 'reasons' => $body['errors'][0]['detail'] ) );
			return;
		}

		if ( empty( $body['payment'] ) ) {
			SPC()->log( 'Failed Square payment request, no payment: ' . print_r( $body, 1 ) );
			wp_send_json_error( array( 'reasons' => 'No payment' ) );
			return;
		}

		$payment        = $body['payment'];
		$payment_status = isset( $payment['status'] ) ? strtoupper( $payment['status'] ) : '';

		// PENDING / APPROVED / FAILED / CANCELED handling. Square's autocomplete=true
		// typically yields COMPLETED, but the API can return non-final states. Without
		// this branch the gateway used to forward every status as success and the
		// order would mark itself paid based on a non-final payment.
		if ( $payment_status === 'FAILED' || $payment_status === 'CANCELED' ) {
			SPC()->log( 'Square payment ' . $payment['id'] . ' returned status ' . $payment_status );
			if ( $order && $order->exists() ) {
				$reason = '';
				if ( ! empty( $payment['failure_reason'] ) ) {
					$reason = $payment['failure_reason'];
				} elseif ( ! empty( $payment['delay_reason'] ) ) {
					$reason = $payment['delay_reason'];
				}
				$order->update_meta_value( 'square_idempotency_key', '' );
				/* translators: %1$s: Square payment ID, %2$s: payment status */
				$log_msg = sprintf( __( 'Square reports payment %1$s as %2$s', 'sunshine-photo-cart' ), $payment['id'], $payment_status );
				if ( $reason ) {
					$log_msg .= ': ' . $reason;
				}
				$order->set_status( 'failed', $log_msg );
			}
			$reason_text = ! empty( $payment['failure_reason'] ) ? $payment['failure_reason'] : __( 'Payment could not be completed', 'sunshine-photo-cart' );
			wp_send_json_error( array( 'reasons' => $reason_text ) );
			return;
		}

		if ( $payment_status !== 'COMPLETED' && $payment_status !== 'APPROVED' ) {
			// PENDING or unknown - store the payment id so the recovery paths can
			// finish the order when Square eventually resolves it, but do not let
			// the form post. Keep the idempotency key so retries land on the same
			// Square payment instead of creating a parallel one.
			SPC()->log( 'Square payment ' . $payment['id'] . ' returned non-final status: ' . $payment_status );
			if ( $order && $order->exists() ) {
				$this->store_payment_meta( $order, $payment, $square_order_id );
				/* translators: %1$s: Square payment ID, %2$s: payment status */
				$order->add_log( sprintf( __( 'Square payment %1$s returned status %2$s - waiting for completion', 'sunshine-photo-cart' ), $payment['id'], $payment_status ?: 'unknown' ) );
			}
			wp_send_json_error(
				array(
					'reasons' => __( 'Your payment is still being verified by Square. Please wait a moment and refresh the page to continue.', 'sunshine-photo-cart' ),
				)
			);
			return;
		}

		if ( $payment_status === 'APPROVED' ) {
			SPC()->log( 'Square payment ' . $payment['id'] . ' returned APPROVED instead of COMPLETED - forwarding as success since the customer was charged' );
		} else {
			SPC()->log( 'Square successful payment' );
		}

		if ( $order && $order->exists() ) {
			$this->store_payment_meta( $order, $payment, $square_order_id );
		}

		wp_send_json_success( array( 'payment_id' => $payment['id'] ) );

	}

	public function process_payment( $order ) {
		// Prefer the payment ID the server saved when it charged the card. The posted one
		// comes from the browser, so it is only trusted after Square confirms it below.
		$payment_id = $order->get_meta_value( 'square_payment_id' );
		if ( empty( $payment_id ) && isset( $_POST['square_payment_id'] ) ) {
			$payment_id = sanitize_text_field( $_POST['square_payment_id'] );
		}
		if ( empty( $payment_id ) ) {
			SPC()->cart->add_error( __( 'Invalid payment', 'sunshine-photo-cart' ) );
			return;
		}

		$mode = $order->get_mode();
		$this->setup( $mode );
		$response = $this->api_request( 'v2/payments/' . rawurlencode( $payment_id ), '', 'GET', $mode );
		$body     = is_wp_error( $response ) ? array() : json_decode( wp_remote_retrieve_body( $response ), true );
		$payment  = ! empty( $body['payment'] ) ? $body['payment'] : array();
		$status   = ! empty( $payment['status'] ) ? strtoupper( $payment['status'] ) : '';

		if ( ! in_array( $status, array( 'COMPLETED', 'APPROVED' ), true ) || ! $this->payment_matches_order( $payment, $order ) ) {
			$paid = isset( $payment['amount_money']['amount'] ) ? ( $payment['amount_money']['amount'] / $this->get_amount_multiplier() ) . ' ' . $payment['amount_money']['currency'] : 'unknown';
			SPC()->log( 'Square payment ' . $payment_id . ' (status ' . ( $status ? $status : 'not found' ) . ', ' . $paid . ') does not match order ' . $order->get_id() . ' (total ' . $order->get_total() . ')' );
			// Square saying the payment failed or was cancelled is a decline, not a mismatch.
			$declined = in_array( $status, array( 'FAILED', 'CANCELED' ), true );
			if ( $declined ) {
				/* translators: 1: Square payment ID, 2: payment status from Square, e.g. FAILED */
				$note = sprintf( __( 'Square payment %1$s was declined or cancelled (status %2$s), so the order was not marked paid', 'sunshine-photo-cart' ), $payment_id, $status );
			} else {
				/* translators: 1: Square payment ID, 2: amount paid in Square */
				$note = sprintf( __( 'Square payment %1$s for %2$s does not match the order total, order was not completed', 'sunshine-photo-cart' ), $payment_id, $paid );
			}
			$order->add_log( $note );
			sunshine_order_payment_problem( $order, $note, $this->id, $declined ? 'declined' : 'mismatch' );
			if ( $declined ) {
				SPC()->cart->add_error( __( 'Your payment was declined. Please try again or use another way to pay.', 'sunshine-photo-cart' ) );
			} else {
				SPC()->cart->add_error( __( 'Your payment did not match the order total, please contact the site owner', 'sunshine-photo-cart' ) );
			}
			return;
		}

		$order->update_meta_value( 'square_payment_id', $payment_id );
	}

	/**
	 * Square takes amounts in the currency's smallest unit: cents for most currencies, but whole
	 * units for currencies with no cents, like Japanese yen. Multiplying those by 100 would charge
	 * 100 times too much.
	 *
	 * @return int What to multiply an amount by to get Square's amount.
	 */
	private function get_amount_multiplier( $currency = '' ) {
		$zero_decimal_currencies = array( 'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' );
		return in_array( $currency ? $currency : SPC()->get_option( 'currency' ), $zero_decimal_currencies, true ) ? 1 : 100;
	}

	/**
	 * Turn an amount into Square's smallest unit, rounded to the nearest one. Chopping off the
	 * decimals instead loses a cent on many totals: 64.32 x 100 is 6431.999... in PHP.
	 *
	 * @param float $amount Amount in the store currency.
	 * @return int
	 */
	private function to_square_amount( $amount ) {
		return intval( round( floatval( $amount ) * $this->get_amount_multiplier() ) );
	}

	/**
	 * Check that a Square payment was made for this order, for its full total, in the store currency
	 *
	 * @param array     $payment Payment from the Square API.
	 * @param SPC_Order $order   The order.
	 * @return bool
	 */
	private function payment_matches_order( $payment, $order ) {
		// Same math as the charge in setup(), so an honest payment always matches.
		$expected = $this->to_square_amount( $order->get_total() );
		return isset( $payment['reference_id'] ) && $payment['reference_id'] === substr( (string) $order->get_order_number(), 0, 40 )
			&& isset( $payment['amount_money']['amount'], $payment['amount_money']['currency'] )
			&& intval( $payment['amount_money']['amount'] ) === $expected
			&& $payment['amount_money']['currency'] === SPC()->get_option( 'currency' );
	}

	public function create_order_status( $status, $order ) {
		if ( $order->get_payment_method() == $this->id ) {
			SPC()->log( 'Setting order status to new for Square payment' );
			return 'new'; // Straight to new.
		}
		return $status;
	}

	private function store_payment_meta( $order, $payment, $square_order_id = '' ) {
		if ( ! $order || ! $order->exists() || empty( $payment['id'] ) ) {
			return;
		}
		$order->update_meta_value( 'square_payment_id', $payment['id'] );
		if ( ! empty( $square_order_id ) ) {
			$order->update_meta_value( 'square_order_id', $square_order_id );
		}
		if ( ! empty( $payment['app_fee_money']['amount'] ) ) {
			$order->update_meta_value( 'square_app_fee', $payment['app_fee_money']['amount'] / $this->get_amount_multiplier() );
		}
		if ( ! empty( $payment['processing_fee'] ) ) {
			$processing_fee_total = 0;
			foreach ( $payment['processing_fee'] as $fee_entry ) {
				if ( isset( $fee_entry['amount_money']['amount'] ) ) {
					$processing_fee_total += intval( $fee_entry['amount_money']['amount'] );
				}
			}
			if ( $processing_fee_total > 0 ) {
				$order->update_meta_value( 'square_processing_fee', $processing_fee_total / $this->get_amount_multiplier() );
			}
		}
		if ( ! empty( $payment['card_details']['card'] ) ) {
			$card = $payment['card_details']['card'];
			if ( ! empty( $card['last_4'] ) ) {
				$order->update_meta_value( 'square_card_last_4', $card['last_4'] );
			}
			if ( ! empty( $card['card_brand'] ) ) {
				$order->update_meta_value( 'square_card_brand', $card['card_brand'] );
			}
			if ( ! empty( $card['exp_month'] ) && ! empty( $card['exp_year'] ) ) {
				$order->update_meta_value( 'square_card_expiry', $card['exp_month'] . '/' . $card['exp_year'] );
			}
		}
	}

	public function check_order_paid() {

		if ( ! is_sunshine_page( 'checkout' ) ) {
			return;
		}

		$order_id = SPC()->session->get( 'checkout_order_id' );
		if ( empty( $order_id ) ) {
			return;
		}

		$order = sunshine_get_order( $order_id );
		if ( ! $order || ! $order->exists() ) {
			return;
		}
		if ( $order->get_payment_method() !== $this->id ) {
			return;
		}
		if ( $order->is_paid() ) {
			return;
		}
		if ( empty( $order->get_meta_value( 'square_payment_id' ) ) ) {
			return;
		}

		// Burn the 3-attempt retry only inside the fresh-charge window where Square may
		// still be transitioning APPROVED -> COMPLETED. Outside that window a single
		// shot is enough; the throttle inside reconcile_order prevents reload-loop hammering.
		$post_time   = (int) get_post_time( 'U', true, $order->get_id() );
		$age_seconds = $post_time ? ( time() - $post_time ) : 0;
		$retry       = ( $age_seconds <= 60 ) ? 3 : 1;

		$result = $this->reconcile_order( $order, array( 'retry' => $retry ) );

		if ( ! empty( $result['action'] ) && $result['action'] === 'finalized' ) {
			wp_safe_redirect( $order->get_received_permalink() );
			exit;
		}
	}

	public function add_cron_schedule( $schedules ) {
		if ( ! isset( $schedules['sunshine_square_quarter_hour'] ) ) {
			$schedules['sunshine_square_quarter_hour'] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 15 minutes', 'sunshine-photo-cart' ),
			);
		}
		return $schedules;
	}

	/**
	 * Safety-net cron: re-check recent orders still stuck in pending against
	 * Square, in case the synchronous checkout flow never finalized them (e.g.
	 * the customer was charged then closed the browser before the page returned).
	 * This NEVER touches a healthy order - those are already paid and excluded
	 * from the query, and reconcile_order() bails on its is_paid() guard anyway.
	 */
	public function reconcile_pending_orders() {

		if ( ! apply_filters( 'sunshine_square_background_reconcile', true ) ) {
			return;
		}

		$query = new WP_Query(
			array(
				'post_type'      => 'sunshine-order',
				'post_status'    => 'any',
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'date_query'     => array(
					array(
						'after' => '3 days ago',
					),
				),
				'tax_query'      => array(
					array(
						'taxonomy' => 'sunshine-order-status',
						'field'    => 'slug',
						'terms'    => 'pending',
					),
				),
				'meta_query'     => array(
					'relation' => 'AND',
					array(
						'key'   => 'payment_method',
						'value' => $this->id,
					),
					array(
						'key'     => 'square_payment_id',
						'value'   => '',
						'compare' => '!=',
					),
				),
			)
		);

		if ( empty( $query->posts ) ) {
			return;
		}

		SPC()->log( 'Square background reconcile: checking ' . count( $query->posts ) . ' pending order(s)' );

		$finalized = 0;
		foreach ( $query->posts as $order_id ) {
			$order = sunshine_get_order( $order_id );
			if ( ! $order || ! $order->exists() ) {
				continue;
			}
			$result = $this->reconcile_order( $order );
			if ( ! empty( $result['action'] ) && $result['action'] === 'finalized' ) {
				++$finalized;
			}
		}

		SPC()->log( 'Square background reconcile: finalized ' . $finalized . ' order(s)' );
	}

	public function reconcile_order( $order, $args = array() ) {

		$defaults = array(
			'retry' => 1,
			'force' => false,
		);
		$args     = wp_parse_args( $args, $defaults );
		$retry    = max( 1, intval( $args['retry'] ) );
		$force    = ! empty( $args['force'] );

		if ( ! $order || ! $order->exists() ) {
			return array( 'ok' => false, 'action' => 'invalid', 'error' => 'Order missing' );
		}

		if ( $order->get_payment_method() !== $this->id ) {
			return array( 'ok' => false, 'action' => 'invalid', 'error' => 'Not a Square order' );
		}

		if ( $order->is_paid() ) {
			return array( 'ok' => true, 'action' => 'already_paid' );
		}

		$payment_id = $order->get_meta_value( 'square_payment_id' );
		if ( empty( $payment_id ) ) {
			return array( 'ok' => false, 'action' => 'invalid', 'error' => 'No square_payment_id on order' );
		}

		if ( ! $force ) {
			$last_check = (int) $order->get_meta_value( 'square_last_reconcile_check' );
			if ( $last_check && ( current_time( 'timestamp' ) - $last_check ) < 30 ) {
				return array( 'ok' => true, 'action' => 'throttled' );
			}
		}

		$mode = $order->get_mode();
		if ( ! $this->get_access_token( $mode ) ) {
			return array( 'ok' => false, 'action' => 'invalid', 'error' => 'No Square access token for mode ' . $mode );
		}
		$this->environmentUrl = ( $mode === 'live' ) ? 'https://connect.squareup.com' : 'https://connect.squareupsandbox.com';

		$payment = null;
		for ( $attempt = 1; $attempt <= $retry; $attempt++ ) {
			$response = $this->api_request( 'v2/payments/' . $payment_id, '', 'GET', $mode );
			if ( is_wp_error( $response ) ) {
				SPC()->log( 'reconcile_order: Square API WP_Error for ' . $payment_id . ': ' . $response->get_error_message() );
				return array( 'ok' => false, 'action' => 'error', 'error' => $response->get_error_message() );
			}
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( ! empty( $body['payment']['status'] ) ) {
				$payment = $body['payment'];
				if ( strtoupper( $payment['status'] ) === 'COMPLETED' ) {
					break;
				}
			}
			if ( $attempt < $retry ) {
				sleep( 1 );
			}
		}

		$order->update_meta_value( 'square_last_reconcile_check', current_time( 'timestamp' ) );

		if ( empty( $payment ) ) {
			SPC()->log( 'reconcile_order: empty payment response for ' . $payment_id );
			return array( 'ok' => false, 'action' => 'error', 'error' => 'Empty Square response' );
		}

		$status = strtoupper( $payment['status'] );

		if ( $status === 'COMPLETED' && ! $this->payment_matches_order( $payment, $order ) ) {
			// This runs on a schedule, so only note the mismatch on the order once.
			if ( ! $order->get_meta_value( 'square_payment_mismatch' ) ) {
				$paid = isset( $payment['amount_money']['amount'] ) ? ( $payment['amount_money']['amount'] / $this->get_amount_multiplier() ) . ' ' . $payment['amount_money']['currency'] : 'unknown';
				SPC()->log( 'reconcile_order: Square payment ' . $payment_id . ' (' . $paid . ') does not match order ' . $order->get_id() . ' (total ' . $order->get_total() . ')' );
				/* translators: 1: Square payment ID, 2: amount paid in Square */
				$note = sprintf( __( 'Square payment %1$s for %2$s does not match the order total, order was not completed', 'sunshine-photo-cart' ), $payment_id, $paid );
				$order->add_log( $note );
				$order->update_meta_value( 'square_payment_mismatch', 1 );
				sunshine_order_payment_problem( $order, $note, $this->id );
			}
			return array( 'ok' => false, 'action' => 'mismatch' );
		}

		if ( $status === 'COMPLETED' ) {
			$square_order_id = ! empty( $payment['order_id'] ) ? $payment['order_id'] : '';
			$this->store_payment_meta( $order, $payment, $square_order_id );
			/* translators: %s: Square payment ID */
			$order->add_log( sprintf( __( 'Square payment %s reconciled as COMPLETED', 'sunshine-photo-cart' ), $payment_id ) );
			SPC()->log( 'reconcile_order: finalizing order ' . $order->get_id() . ' for Square payment ' . $payment_id );
			SPC()->cart->post_process_order( $order );
			$order->update_meta_value( 'paid_date', current_time( 'timestamp' ) );
			return array( 'ok' => true, 'action' => 'finalized' );
		}

		if ( $status === 'FAILED' || $status === 'CANCELED' ) {
			$reason = '';
			if ( ! empty( $payment['failure_reason'] ) ) {
				$reason = $payment['failure_reason'];
			} elseif ( ! empty( $payment['delay_reason'] ) ) {
				$reason = $payment['delay_reason'];
			}
			/* translators: %1$s: Square payment ID, %2$s: payment status */
			$log_msg = sprintf( __( 'Square reports payment %1$s as %2$s', 'sunshine-photo-cart' ), $payment_id, $status );
			if ( $reason ) {
				$log_msg .= ': ' . $reason;
			}
			$order->set_status( 'failed', $log_msg );
			$order->update_meta_value( 'square_idempotency_key', '' );
			return array( 'ok' => true, 'action' => 'marked_failed', 'error' => $reason );
		}

		// APPROVED, PENDING, or anything else - leave alone, recovery will try again later.
		return array( 'ok' => true, 'action' => 'still_pending', 'error' => $status );
	}

	public function get_transaction_id( $order ) {
		return $order->get_meta_value( 'square_payment_id' );
	}

	public function get_transaction_url( $order ) {
		if ( $order->get_payment_method() == 'square' ) {
			$transaction_id = $this->get_transaction_id( $order );
			if ( $transaction_id ) {
				$mode             = $order->get_mode();
				$transaction_url  = ( $mode == 'test' ) ? 'https://squareupsandbox.com/dashboard/sales/transactions/' : 'https://squareup.com/dashboard/sales/transactions/';
				$transaction_url .= $transaction_id;
				return $transaction_url;
			}
		}
		return false;
	}

	public function get_app_fee( $order ) {
		return $order->get_meta_value( 'square_app_fee' );
	}

	public function admin_order_tab( $tabs, $order ) {
		if ( $order->get_payment_method() == $this->id ) {
			$tabs['square'] = __( 'Square', 'sunshine-photo-cart' );
		}
		return $tabs;
	}

	public function admin_order_tab_content_square( $order ) {

		echo '<table class="sunshine-data">';
		echo '<tr><th>' . esc_html__( 'Transaction ID', 'sunshine-photo-cart' ) . '</th>';
		echo '<td>' . esc_html( $this->get_transaction_id( $order ) ) . '</td></tr>';

		$square_order_id = $order->get_meta_value( 'square_order_id' );
		if ( $square_order_id ) {
			echo '<tr><th>' . esc_html__( 'Square Order ID', 'sunshine-photo-cart' ) . '</th>';
			echo '<td>' . esc_html( $square_order_id ) . '</td></tr>';
		}

		$processing_fee = $order->get_meta_value( 'square_processing_fee' );
		echo '<tr><th>' . esc_html__( 'Square Processing Fee', 'sunshine-photo-cart' ) . '</th>';
		echo '<td>';
		if ( $processing_fee ) {
			echo wp_kses_post( sunshine_price( $processing_fee ) );
		} else {
			echo '<em>' . esc_html__( 'Not yet available - Square calculates fees at settlement. ', 'sunshine-photo-cart' ) . '</em>';
			echo '<a href="' . esc_url( wp_nonce_url( admin_url( 'post.php?post=' . $order->get_id() . '&action=edit&sunshine_square_refresh_fee=1' ), 'sunshine_square_refresh_fee_' . $order->get_id() ) ) . '">' . esc_html__( 'Refresh from Square', 'sunshine-photo-cart' ) . '</a>';
		}
		echo '</td></tr>';

		$card_brand  = $order->get_meta_value( 'square_card_brand' );
		$card_last_4 = $order->get_meta_value( 'square_card_last_4' );
		if ( $card_brand || $card_last_4 ) {
			echo '<tr><th>' . esc_html__( 'Card', 'sunshine-photo-cart' ) . '</th>';
			echo '<td>';
			if ( $card_brand ) {
				echo esc_html( $card_brand );
			}
			if ( $card_last_4 ) {
				echo ' &bull;&bull;&bull;&bull; ' . esc_html( $card_last_4 );
			}
			$card_expiry = $order->get_meta_value( 'square_card_expiry' );
			if ( $card_expiry ) {
				echo ' (' . esc_html__( 'exp.', 'sunshine-photo-cart' ) . ' ' . esc_html( $card_expiry ) . ')';
			}
			echo '</td></tr>';
		}

		$application_fee_amount = $this->get_app_fee( $order );
		if ( $application_fee_amount ) {
			echo '<tr>';
			echo '<th>' . esc_html__( 'Application Fee Amount (To Sunshine)', 'sunshine-photo-cart' ) . '</th>';
			echo '<td>' . wp_kses_post( sunshine_price( $application_fee_amount ) ) . '<br /><span class="description">' . wp_kses_post( $this->get_fee_addon_message() ) . '</span></td>';
			echo '</tr>';
		}

		echo '</table>';

	}

	function order_actions( $actions, $post_id ) {
		$order = new SPC_Order( $post_id );
		if ( $order->get_payment_method() == $this->id ) {
			// Only offer recheck for orders still awaiting payment that have a
			// Square payment id to look up. Paid orders have nothing to recover.
			if ( ! $order->is_paid() && $order->get_meta_value( 'square_payment_id' ) ) {
				$actions['square_recheck'] = __( 'Recheck payment status in Square', 'sunshine-photo-cart' );
			}
			$actions['square_refund'] = __( 'Refund payment in Square', 'sunshine-photo-cart' );
		}
		return $actions;
	}

	function order_actions_options( $order ) {
		?>
		<div id="square-refund-order-actions" style="display: none;">
			<p><label><input type="checkbox" name="square_refund_notify" value="yes" checked="checked" /> <?php esc_html_e( 'Notify customer via email', 'sunshine-photo-cart' ); ?></label></p>
			<p><label><input type="checkbox" name="square_refund_full" value="yes" checked="checked" /> <?php esc_html_e( 'Full refund', 'sunshine-photo-cart' ); ?></label></p>
			<p id="square-refund-amount" style="display: none;"><label><input type="number" name="square_refund_amount" step=".01" size="6" style="width:100px" max="<?php echo esc_attr( $order->get_total_minus_refunds() ); ?>" value="<?php echo esc_attr( $order->get_total_minus_refunds() ); ?>" /> <?php esc_html_e( 'Amount to refund', 'sunshine-photo-cart' ); ?></label></p>
		</div>
		<script>
			jQuery( 'select[name="sunshine_order_action"]' ).on( 'change', function(){
				let selected_action = jQuery( 'option:selected', this ).val();
				if ( selected_action == 'square_refund' ) {
					jQuery( '#square-refund-order-actions' ).show();
				} else {
					jQuery( '#square-refund-order-actions' ).hide();
				}
			});
			jQuery( 'input[name="square_refund_full"]' ).on( 'change', function(){
				if ( !jQuery(this).prop( "checked" ) ) {
					jQuery( '#square-refund-amount' ).show();
				} else {
					jQuery( '#square-refund-amount' ).hide();
				}
			});
		</script>
		<?php
	}

	/**
	 * Refunds Square has given on this order's payment.
	 *
	 * @param SPC_Order $order The order.
	 * @return array[]|false
	 */
	protected function fetch_gateway_refunds( $order ) {
		$payment_id = $this->get_transaction_id( $order );
		if ( empty( $payment_id ) ) {
			return array();
		}
		$this->setup();
		$payment = $this->get_from_square( 'v2/payments/' . $payment_id );
		if ( empty( $payment['payment'] ) ) {
			return false;
		}
		$refunds = array();
		foreach ( $payment['payment']['refund_ids'] ?? array() as $refund_id ) {
			$refund = $this->get_from_square( 'v2/refunds/' . $refund_id );
			if ( empty( $refund['refund'] ) ) {
				return false;
			}
			$refund = $refund['refund'];
			if ( in_array( $refund['status'], array( 'COMPLETED', 'PENDING' ), true ) ) {
				$refunds[] = array(
					'id'      => $refund['id'],
					'amount'  => $refund['amount_money']['amount'] / $this->get_amount_multiplier( $refund['amount_money']['currency'] ),
					'date'    => strtotime( $refund['created_at'] ),
					'pending' => 'PENDING' === $refund['status'],
				);
			}
		}
		return $refunds;
	}

	private function get_from_square( $endpoint ) {
		$response = $this->api_request( $endpoint, array(), 'GET', '', 10 ); // The order screen waits for this.
		return is_wp_error( $response ) ? array() : json_decode( wp_remote_retrieve_body( $response ), true );
	}

	function process_refund( $order_id ) {

		if ( ! $this->lock_gateway_refunds( $order_id ) ) {
			$this->refund_busy_notice( $order_id );
			return;
		}
		$this->refund_locked_order( $order_id );
		$this->unlock_gateway_refunds( $order_id );

	}

	private function refund_locked_order( $order_id ) {

		$order = new SPC_Order( $order_id );

		$refund_amount = $order->get_total_minus_refunds();

		if ( ! empty( $_POST['square_refund_amount'] ) && $_POST['square_refund_amount'] < $refund_amount ) {
			$refund_amount = sanitize_text_field( $_POST['square_refund_amount'] );
		}

		$refund_amount_square = $this->to_square_amount( $refund_amount );

		$this->setup( $order->get_mode() );

		$payment_id = $this->get_transaction_id( $order );

		// Refunds run against the mode the order was placed in. If there are no
		// Square credentials for that mode (e.g. the order was placed in a different
		// mode than is currently connected), fail clearly instead of letting the
		// request go out with an empty environment URL.
		if ( ! $this->get_access_token( $order->get_mode() ) ) {
			/* translators: %s is the order's Square mode (live or test) */
			$msg = sprintf( __( 'Could not refund payment: no Square credentials are connected for this order\'s mode (%s). This order may have been placed under a different Square connection.', 'sunshine-photo-cart' ), $order->get_mode() );
			SPC()->log( 'Square refund aborted for order ' . $order_id . ': ' . $msg );
			SPC()->notices->delete_admin( 'square_refund_fail_' . $payment_id );
			SPC()->notices->add_admin( 'square_refund_fail_' . $payment_id, $msg, 'error' );
			return;
		}

		$args = array(
			'idempotency_key' => md5( time() . $payment_id ),
			'payment_id'      => $payment_id,
			'amount_money'    => array(
				'amount'   => $refund_amount_square,
				'currency' => $order->get_currency(),
			),
		);

		$app_fee = $this->get_app_fee( $order );
		if ( $app_fee ) {
			// This refund's share of the fee, out of everything that was charged. Worked out from all
			// refunds so far, so several part refunds never add up to more than the fee itself.
			$charged               = (float) $order->get_meta_value( 'total' );
			$refunded              = (float) $order->get_refund_total();
			$refund_app_fee        = $this->to_square_amount( $app_fee * ( $refunded + $refund_amount ) / $charged ) - $this->to_square_amount( $app_fee * $refunded / $charged );
			$args['app_fee_money'] = array(
				'amount'   => $refund_app_fee,
				'currency' => $order->get_currency(),
			);
		}

		$fail_key = 'square_refund_fail_' . $payment_id;
		// Clear any prior failure notice for this payment so a fresh attempt always
		// surfaces its result (admin notices dedupe by key and skip when dismissed).
		SPC()->notices->delete_admin( $fail_key );

		SPC()->log( 'Square refund request for payment ' . $payment_id . ': ' . wp_json_encode( $args ) );

		$response = $this->api_request( 'v2/refunds', $args );

		if ( is_wp_error( $response ) ) {
			$error_message = $response->get_error_message();
			SPC()->log( 'Square refund WP_Error for payment ' . $payment_id . ': ' . $error_message );
			/* translators: %s is the error message */
			SPC()->notices->add_admin( $fail_key, sprintf( __( 'Could not refund payment: %s', 'sunshine-photo-cart' ), $error_message ), 'error' );
			return;
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		$raw_body      = wp_remote_retrieve_body( $response );
		SPC()->log( 'Square refund response (HTTP ' . $response_code . ') for payment ' . $payment_id . ': ' . $raw_body );

		$body = json_decode( $raw_body, true );
		if ( ! empty( $body['errors'] ) ) {
			$detail = ! empty( $body['errors'][0]['detail'] ) ? $body['errors'][0]['detail'] : ( ! empty( $body['errors'][0]['code'] ) ? $body['errors'][0]['code'] : __( 'Unknown error', 'sunshine-photo-cart' ) );
			SPC()->log( 'Square refund errors for payment ' . $payment_id . ': ' . wp_json_encode( $body['errors'] ) );
			/* translators: %s is the error detail message */
			SPC()->notices->add_admin( $fail_key, sprintf( __( 'Could not refund payment: %s', 'sunshine-photo-cart' ), $detail ), 'error' );
			return;
		}

		if ( empty( $body['refund'] ) ) {
			SPC()->log( 'Square refund: no refund object in response for payment ' . $payment_id . ': ' . $raw_body );
			SPC()->notices->add_admin( $fail_key, __( 'Could not refund payment: Square did not return a refund', 'sunshine-photo-cart' ), 'error' );
			return;
		}

		// No $order->update() here: it would switch a fully refunded order's payment method to Free.
		$this->record_gateway_refund( $order, $refund_amount, $body['refund']['id'] );

		if ( ! empty( $refund_app_fee ) ) {
			/* translators: %s is the refund amount formatted as price */
			$order->add_log( sprintf( __( 'Sunshine contributed %s towards refund from processing fees', 'sunshine-photo-cart' ), sunshine_price( $refund_app_fee / $this->get_amount_multiplier(), false, $order->get_currency() ) ) );
		}

		/* translators: %s is the refund amount formatted as price */
		SPC()->notices->add_admin( 'square_refund_success_' . $payment_id, sprintf( __( 'Refund has been processed for %s', 'sunshine-photo-cart' ), sunshine_price( $refund_amount, false, $order->get_currency() ) ) );

		$this->maybe_notify_refund( $order );

	}

	public function process_recheck( $order_id ) {

		$order = new SPC_Order( $order_id );
		if ( ! $order || ! $order->exists() ) {
			return;
		}

		$payment_id = $order->get_meta_value( 'square_payment_id' );

		$result = $this->reconcile_order( $order, array( 'force' => true ) );
		$action = isset( $result['action'] ) ? $result['action'] : 'unknown';
		$key    = 'square_recheck_' . $payment_id;

		switch ( $action ) {
			case 'finalized':
				SPC()->notices->add_admin( $key, __( 'Square confirmed this payment was completed. The order has been finalized.', 'sunshine-photo-cart' ), 'success' );
				break;
			case 'already_paid':
				SPC()->notices->add_admin( $key, __( 'This order is already marked as paid.', 'sunshine-photo-cart' ) );
				break;
			case 'marked_failed':
				$reason = ! empty( $result['error'] ) ? ' (' . $result['error'] . ')' : '';
				/* translators: %s is the Square failure reason, if any */
				SPC()->notices->add_admin( $key, sprintf( __( 'Square reports this payment failed or was canceled%s. The order has been marked as failed.', 'sunshine-photo-cart' ), $reason ), 'error' );
				break;
			case 'still_pending':
				$status = ! empty( $result['error'] ) ? $result['error'] : 'PENDING';
				/* translators: %s is the Square payment status */
				SPC()->notices->add_admin( $key, sprintf( __( 'Square still reports this payment as %s. The order remains pending. Try again in a moment.', 'sunshine-photo-cart' ), $status ), 'warning' );
				break;
			default:
				$error = ! empty( $result['error'] ) ? $result['error'] : __( 'Could not reach Square', 'sunshine-photo-cart' );
				/* translators: %s is the error message */
				SPC()->notices->add_admin( $key, sprintf( __( 'Could not recheck this payment: %s', 'sunshine-photo-cart' ), $error ), 'error' );
				break;
		}

	}

	public function mode( $mode, $order ) {
		if ( $order->get_payment_method() == 'square' ) {
			return $this->get_mode_value();
		}
		return $mode;
	}

	public function checkout_validation( $section ) {
		if ( $section == 'payment' && SPC()->cart->get_total() > 0 && SPC()->cart->get_checkout_data_item( 'payment_method' ) == 'square' ) {
			if ( empty( $_POST['square_payment_id'] ) ) {
				SPC()->cart->add_error( __( 'Invalid payment', 'sunshine-photo-cart' ) );
			}
		}
	}

}
