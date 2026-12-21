<?php
/**
 * Customer account related function
 *
 * @package SunshinePhotoCart\Functions
 * @version 3.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Get customer class
 *
 * @since  3.0.0
 * @return class SPC_Customer
 */
function sunshine_get_customer( $user_id ) {
	return new SPC_Customer( $user_id );
}


/**
 * Get default customer role for Sunshine
 *
 * @since  3.0.0
 * @return string WordPress role, can be filtered
 */
function sunshine_get_customer_role() {
	return apply_filters( 'sunshine_customer_role', 'sunshine_customer' );
}

/**
 * Get customers
 *
 * @since  3.0.0
 * @return array|SPC_Customer Array of SPC_Customer
 */
function sunshine_get_customers( $custom_args = array() ) {

	$roles = array( sunshine_get_customer_role() );
	if ( is_admin() ) {
		$roles[] = 'administrator';
	}

	$args       = array(
		'role__in' => $roles,
	);
	$args       = wp_parse_args( $custom_args, $args );
	$user_query = new WP_User_Query( $args );
	$users      = $user_query->get_results();

	if ( ! empty( $users ) ) {
		$customers = array();
		foreach ( $users as $user ) {
			$customers[ $user->ID ] = new SPC_Customer( $user->ID );
		}
		return $customers;
	}
	return array();
}

/**
 * Get sign up template
 *
 * @since  3.0.0
 */
function sunshine_modal_display_signup() {

	if ( SPC()->get_option( 'disable_signup' ) ) {
		wp_send_json_error( __( 'New accounts are not allowed', 'sunshine-photo-cart' ) );
	}

	$result = array( 'html' => sunshine_get_template_html( 'account/signup' ) );
	wp_send_json_success( $result );

}
add_action( 'sunshine_modal_display_signup', 'sunshine_modal_display_signup' );

/**
 * Get login template
 *
 * @since  3.0.0
 */
function sunshine_modal_display_login() {

	$result = array( 'html' => sunshine_get_template_html( 'account/login' ) );
	wp_send_json_success( $result );

}
add_action( 'sunshine_modal_display_login', 'sunshine_modal_display_login' );

/**
 * Get login/sign up template
 *
 * @since  3.0.0
 */
function sunshine_modal_display_require_login() {

	if ( is_user_logged_in() ) {
		return false;
	}

	$post_data = wp_unslash( $_POST );

	if ( ! isset( $post_data['security'] ) || ! wp_verify_nonce( $post_data['security'], 'sunshinephotocart' ) ) {
		SPC()->log( 'Login failed nonce' );
		wp_send_json_error( __( 'Invalid login attempt', 'sunshine-photo-cart' ) );
	}

	// If we passed the image id to add to favorites, set session to process after login.
	if ( isset( $post_data['after'] ) && isset( $post_data['imageId'] ) && sunshine_can_favorite_image( intval( $post_data['imageId'] ) ) ) {
		SPC()->session->set( 'add_to_favorites', intval( $post_data['imageId'] ) );
	}

	// Build a message that can appear at the top of this modal template.
	$message = apply_filters( 'sunshine_account_require_login_message', '', $post_data );

	$result = array( 'html' => sunshine_get_template_html( 'account/login-signup', array( 'message' => $message ) ) );
	wp_send_json_success( $result );

}
add_action( 'sunshine_modal_display_require_login', 'sunshine_modal_display_require_login' );

/**
 * A password from the submitted form, exactly as sent.
 *
 * WordPress saves and checks passwords with the backslashes it adds in front of quotes
 * (wp-login.php passes $_POST['pwd'] straight to wp_signon()). Unslashing or cleaning a password
 * here would check or save a different password than the one wp-login.php uses.
 *
 * @param string $key Form field name.
 * @return string The password, or '' when none was sent.
 */
function sunshine_get_posted_password( $key ) {
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- used as sent, like wp-login.php; callers check the nonce.
	return ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) ? $_POST[ $key ] : '';
}

/**
 * Log a customer in with the password as typed.
 *
 * Before 3.8.3, Sunshine's forms cleaned a password with sanitize_text_field() before saving it,
 * which changes passwords with tags, % codes or extra spaces. When the password as typed fails
 * and cleaning would change it, the cleaned password is tried too, so those customers can still
 * log in.
 *
 * @param array $creds Login, password and remember, as wp_signon() takes them.
 * @return WP_User|WP_Error
 */
function sunshine_signon( $creds ) {
	$login = wp_signon( $creds, is_ssl() );
	if ( is_wp_error( $login ) ) {
		$cleaned = sanitize_text_field( $creds['user_password'] );
		if ( '' !== $cleaned && trim( $creds['user_password'] ) !== $cleaned ) {
			$creds['user_password'] = $cleaned;
			$retry                  = wp_signon( $creds, is_ssl() );
			if ( ! is_wp_error( $retry ) ) {
				return $retry;
			}
		}
	}
	return $login;
}

// Sign in with the login limit enforced. False when the limit is used up and no sign in was tried.
function sunshine_limited_signon( $creds ) {
	return sunshine_limited_guess(
		'login',
		10,
		15 * MINUTE_IN_SECONDS,
		function () use ( $creds ) {
			return sunshine_signon( $creds );
		}
	);
}

/**
 * Process login request
 *
 * @since  3.0.0
 */
function sunshine_modal_login() {

	$post_data = wp_unslash( $_POST );

	if ( ! isset( $post_data['email'] ) || ! isset( $post_data['password'] ) || ! isset( $post_data['security'] ) || ! wp_verify_nonce( $post_data['security'], 'sunshine_login' ) ) {
		SPC()->log( 'Login failed nonce' );
		wp_send_json_error( __( 'Invalid login attempt', 'sunshine-photo-cart' ) );
	}

	// Honeypot check - if this field has a value, it's likely a bot.
	if ( ! empty( $post_data['sunshine_login_website'] ) ) {
		SPC()->log( 'Login blocked - spam detected' );
		wp_send_json_error( __( 'Invalid login attempt', 'sunshine-photo-cart' ) );
	}

	// Allow 3rd party validation (e.g., captcha).
	$validation_error = apply_filters( 'sunshine_login_validation', '', $post_data );
	if ( ! empty( $validation_error ) ) {
		SPC()->log( 'Login blocked - validation failed: ' . $validation_error );
		wp_send_json_error( $validation_error );
	}

	$creds = array(
		'user_login'    => sanitize_email( $post_data['email'] ),
		'user_password' => sunshine_get_posted_password( 'password' ),
		'remember'      => true,
	);
	$login = sunshine_limited_signon( $creds );
	if ( false === $login ) {
		SPC()->log( 'Login blocked - too many failed attempts' );
		wp_send_json_error( __( 'Too many failed login attempts, please try again later', 'sunshine-photo-cart' ) );
	}
	if ( is_wp_error( $login ) ) {
		SPC()->log( 'Failed modal login: ' . $login->get_error_message() );
		wp_send_json_error( __( 'Invalid email or password, please try again', 'sunshine-photo-cart' ) );
	}

	SPC()->customer = new SPC_Customer( $login->ID );
	// SPC()->customer->add_action( 'login' );

	SPC()->log( 'Customer logged in: ' . SPC()->customer->get_id() );
	SPC()->notices->add( __( 'You have been logged in', 'sunshine-photo-cart' ) );

	// Let after login actions have a chance to do something.
	do_action( 'sunshine_after_login', $post_data );

	$result = apply_filters( 'sunshine_after_login_result', array(), SPC()->customer );
	if ( ! empty( $result['redirect_to'] ) ) {
		$result['redirect_to'] = esc_url( $result['redirect_to'] );
	}

	wp_send_json_success( $result );

}
add_action( 'wp_ajax_nopriv_sunshine_modal_login', 'sunshine_modal_login' );
add_action( 'wp_ajax_sunshine_modal_login', 'sunshine_modal_login' );

// Whatever a visitor put in their cart before logging in comes with them, whichever login form they used.
add_action( 'wp_login', 'sunshine_login_keep_cart', 10, 2 );
function sunshine_login_keep_cart( $user_login, $user ) {
	$cart = SPC()->session->get( 'cart' );
	if ( $cart ) {
		$customer = new SPC_Customer( $user->ID );
		$customer->set_cart( $cart );
	}
}

add_action( 'wp_logout', 'sunshine_logout' );
function sunshine_logout( $user_id ) {
	$customer = new SPC_Customer( $user_id );
	$cart     = $customer->get_cart();
	if ( $cart ) {
		SPC()->session->set( 'cart', $cart );
	}
}

/**
 * Process signup request
 *
 * @since  3.0.0
 */
function sunshine_modal_signup() {

	if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( $_POST['security'], 'sunshine_signup' ) ) {
		SPC()->log( 'Signup failed nonce' );
		wp_send_json_error( __( 'Invalid signup attempt', 'sunshine-photo-cart' ) );
	}

	// Hiding the form is not enough, the request can still be sent directly.
	if ( SPC()->get_option( 'disable_signup' ) ) {
		SPC()->log( 'Signup blocked - signup is disabled' );
		wp_send_json_error( __( 'New accounts are not allowed', 'sunshine-photo-cart' ) );
	}

	// Honeypot check - if this field has a value, it's likely a bot.
	if ( ! empty( $_POST['sunshine_signup_website'] ) ) {
		SPC()->log( 'Signup blocked - spam detected' );
		wp_send_json_error( __( 'Invalid signup attempt', 'sunshine-photo-cart' ) );
	}

	// Allow 3rd party validation (e.g., captcha).
	$validation_error = apply_filters( 'sunshine_signup_validation', '', $_POST );
	if ( ! empty( $validation_error ) ) {
		SPC()->log( 'Signup blocked - validation failed: ' . $validation_error );
		wp_send_json_error( $validation_error );
	}

	$email = sanitize_email( $_POST['sunshine_signup_email'] );

	// Check if valid email.
	if ( ! is_email( $email ) ) {
		wp_send_json_error( __( 'Invalid email address', 'sunshine-photo-cart' ) );
	}

	// Each "that email already has an account" answer tells the visitor who is a customer, so one
	// visitor only gets a few. After that, signups stop for a while whatever the email, so the
	// answer can't be worked out from which emails still go through.
	if ( sunshine_is_rate_limited( 'signup_existing_email', 5 ) ) {
		SPC()->log( 'Signup blocked - too many attempts with emails that already have an account' );
		wp_send_json_error( __( 'Too many signup attempts, please try again later', 'sunshine-photo-cart' ) );
	}

	// Get user by email address.
	$user = get_user_by( 'email', $email );
	if ( $user ) {
		sunshine_add_rate_limit_attempt( 'signup_existing_email', HOUR_IN_SECONDS );
		wp_send_json_error( __( 'An account could not be created with that email address. If you already have one, log in or reset your password.', 'sunshine-photo-cart' ) );
	}

	$password_notice = false;
	if ( empty( $_POST['sunshine_signup_password'] ) ) {
		$password        = wp_generate_password();
		$password_notice = true;
	} else {
		$password = trim( sunshine_get_posted_password( 'sunshine_signup_password' ) );
	}

	$first_name = ( ! empty( $_POST['sunshine_signup_first_name'] ) ) ? sanitize_text_field( $_POST['sunshine_signup_first_name'] ) : '';
	$last_name  = ( ! empty( $_POST['sunshine_signup_last_name'] ) ) ? sanitize_text_field( $_POST['sunshine_signup_last_name'] ) : '';

	$args    = array(
		'user_login' => sunshine_new_customer_username( $email ),
		'user_email' => $email,
		'user_pass'  => $password,
		'role'       => sunshine_get_customer_role(),
		'first_name' => $first_name,
		'last_name'  => $last_name,
	);
	$user_id = wp_insert_user( $args );
	if ( is_wp_error( $user_id ) ) {
		wp_send_json_error( $user_id->get_error_message() );
	}

	$creds = array(
		'user_login'    => $email,
		'user_password' => $password,
		'remember'      => true,
	);
	$login = wp_signon( $creds, is_ssl() );
	if ( is_wp_error( $login ) ) {
		wp_send_json_error( $login->get_error_message() );
	}

	$customer       = new SPC_Customer( $login->ID );
	SPC()->customer = $customer;
	// SPC()->customer->add_action( 'signup' );

	SPC()->notices->add(
		sprintf(
			/* translators: %s: User email address */
			__( 'A new user account for %s has been created and you have been automatically logged in', 'sunshine-photo-cart' ),
			$email
		)
	);

	do_action( 'sunshine_after_signup', $customer, $email, $password_notice );

	wp_send_json_success();

}
add_action( 'wp_ajax_nopriv_sunshine_modal_signup', 'sunshine_modal_signup' );
add_action( 'wp_ajax_sunshine_modal_signup', 'sunshine_modal_signup' );

/**
 * Process reset password
 *
 * @since  3.0.0
 */
function sunshine_modal_reset_password() {

	if ( empty( $_POST['security'] ) || ! wp_verify_nonce( $_POST['security'], 'sunshine_reset_password_nonce' ) ) {
		SPC()->log( 'Password reset failed nonce' );
		wp_send_json_error( __( 'Invalid password reset attempt', 'sunshine-photo-cart' ) );
	}

	// Honeypot check - if this field has a value, it's likely a bot.
	if ( ! empty( $_POST['sunshine_reset_website'] ) ) {
		SPC()->log( 'Password reset blocked - spam detected' );
		wp_send_json_error( __( 'Invalid password reset attempt', 'sunshine-photo-cart' ) );
	}

	// Allow 3rd party validation (e.g., captcha).
	$validation_error = apply_filters( 'sunshine_lost_password_validation', '', $_POST );
	if ( ! empty( $validation_error ) ) {
		SPC()->log( 'Password reset blocked - validation failed: ' . $validation_error );
		wp_send_json_error( $validation_error );
	}

	$email = sanitize_email( $_POST['email'] );

	// Check if valid email.
	if ( ! is_email( $email ) ) {
		wp_send_json_error( __( 'Invalid email address', 'sunshine-photo-cart' ) );
	}

	// The same answer whether or not there is an account, so this can't be used to find out who has one.
	SPC()->notices->add(
		sprintf(
			/* translators: %s: User email address */
			__( 'If there is an account for %s, an email has been sent to it with information on resetting your password', 'sunshine-photo-cart' ),
			$email
		)
	);

	// Get user by email address.
	$user = get_user_by( 'email', $email );
	if ( ! empty( $user ) ) {
		do_action( 'sunshine_reset_password', $user );
	}

	wp_send_json_success();

}
add_action( 'wp_ajax_nopriv_sunshine_modal_reset_password', 'sunshine_modal_reset_password' );
add_action( 'wp_ajax_sunshine_modal_reset_password', 'sunshine_modal_reset_password' );

/**
 * Process signup request
 *
 * @since  3.0.0
 */
function sunshine_password_reset_process() {

	if ( empty( $_POST['sunshine_password_reset'] ) || empty( $_POST['key'] ) || ! wp_verify_nonce( $_POST['sunshine_password_reset'], 'sunshine_password_reset_' . $_POST['key'] ) ) {
		return;
	}

	if ( empty( $_POST['login'] ) || empty( $_POST['sunshine_new_password'] ) || empty( $_POST['sunshine_new_password_confirm'] ) ) {
		SPC()->log( 'Invalid password reset attempt - missing information' );
		SPC()->notices->add( __( 'Invalid password reset attempt', 'sunshine-photo-cart' ) );
		wp_safe_redirect( sunshine_get_page_url( 'account' ) );
		exit;
	}

	$key              = sanitize_text_field( $_POST['key'] );
	$login            = sanitize_text_field( $_POST['login'] );
	$password         = trim( sunshine_get_posted_password( 'sunshine_new_password' ) );
	$password_confirm = trim( sunshine_get_posted_password( 'sunshine_new_password_confirm' ) );

	$user = check_password_reset_key( $key, $login );
	if ( is_wp_error( $user ) ) {
		SPC()->log( 'Invalid password reset attempt - invalid key' );
		SPC()->notices->add( __( 'Invalid password reset attempt', 'sunshine-photo-cart' ), 'error' );
		wp_safe_redirect( sunshine_get_page_url( 'account' ) );
		exit;
	}

	if ( $password != $password_confirm ) {
		SPC()->log( 'Invalid password reset attempt - passwords do not match' );
		SPC()->notices->add( __( 'Passwords do not match', 'sunshine-photo-cart' ), 'error' );
		return;
	}

	wp_set_password( $password, $user->ID );
	SPC()->log( 'Password reset successful for user: ' . $user->ID );
	SPC()->notices->add( __( 'Password has been set', 'sunshine-photo-cart' ) );
	wp_safe_redirect( sunshine_get_account_endpoint_url( 'login' ) );
	exit;

}
add_action( 'wp', 'sunshine_password_reset_process' );

/**
 * Get array of account menu items
 *
 * @since  3.0.0
 * @return array
 */
function sunshine_get_account_menu_items() {
	$account_url = sunshine_get_page_url( SPC()->get_page( 'account' ) );
	$items       = array(
		'dashboard' => array(
			'url'   => sunshine_get_account_endpoint_url( 'dashboard' ),
			'label' => __( 'Dashboard', 'sunshine-photo-cart' ),
			'order' => 10,
		),
		'orders'    => array(
			'url'   => sunshine_get_account_endpoint_url( 'orders' ),
			'label' => __( 'Orders', 'sunshine-photo-cart' ),
			'order' => 20,
		),
		'galleries' => array(
			'url'   => sunshine_get_account_endpoint_url( 'galleries' ),
			'label' => __( 'Galleries', 'sunshine-photo-cart' ),
			'order' => 30,
		),
		'addresses' => array(
			'url'   => sunshine_get_account_endpoint_url( 'addresses' ),
			'label' => __( 'Addresses', 'sunshine-photo-cart' ),
			'order' => 40,
		),
		'profile'   => array(
			'url'   => sunshine_get_account_endpoint_url( 'profile' ),
			'label' => __( 'Account Details', 'sunshine-photo-cart' ),
			'order' => 50,
		),
		'logout'    => array(
			'url'   => sunshine_get_account_endpoint_url( 'logout' ),
			'label' => __( 'Logout', 'sunshine-photo-cart' ),
			'order' => 1000,
		),
	);

	$items = apply_filters( 'sunshine_account_menu_items', $items );

	usort(
		$items,
		function( $a, $b ) {
			return $a['order'] <=> $b['order'];
		}
	);

	return $items;

}

/**
 * Get url for an account endpoint
 *
 * @since  3.0.0
 * @return string URL of endpoint
 */
function sunshine_get_account_endpoint_url( $endpoint ) {
	$account_url = sunshine_get_page_url( 'account' );
	$url         = '';
	if ( 'dashboard' == $endpoint ) {
		return $account_url;
	} else {
		$endpoints = sunshine_get_account_endpoints();
		if ( array_key_exists( $endpoint, $endpoints ) ) {
			$url = trailingslashit( $account_url ) . $endpoints[ $endpoint ];
		}
	}
	return apply_filters( 'sunshine_account_endpoint_url', $url, $endpoint );
}

/**
 * Get available account endpoints
 *
 * @since  3.0.0
 * @return string URL of endpoint
 */
function sunshine_get_account_endpoints() {
	return apply_filters(
		'sunshine_account_endpoints',
		array(
			'orders'         => SPC()->get_option( 'account_orders_endpoint', 'my-orders' ),
			'view-order'     => SPC()->get_option( 'account_view_order_endpoint', 'order-details' ),
			'addresses'      => SPC()->get_option( 'account_addresses_endpoint', 'my-addresses' ),
			'profile'        => SPC()->get_option( 'account_edit_endpoint', 'my-profile' ),
			'galleries'      => SPC()->get_option( 'account_galleries_endpoint', 'my-galleries' ),
			'reset-password' => SPC()->get_option( 'account_reset_password_endpoint', 'reset-password' ),
			'login'          => SPC()->get_option( 'account_login_endpoint', 'login' ),
			'logout'         => SPC()->get_option( 'account_logout_endpoint', 'logout' ),
		)
	);
}

add_action( 'wp', 'sunshine_login_process' );
function sunshine_login_process() {

	if ( ! isset( $_POST['sunshine_login'] ) || ! wp_verify_nonce( $_POST['sunshine_login'], 'sunshine_login' ) ) {
		return;
	}

	// Honeypot check - if this field has a value, it's likely a bot.
	if ( ! empty( $_POST['sunshine_login_website'] ) ) {
		SPC()->log( 'Login blocked - spam detected' );
		SPC()->notices->add( __( 'Invalid login attempt', 'sunshine-photo-cart' ), 'error' );
		return;
	}

	// Allow 3rd party validation (e.g., captcha).
	$validation_error = apply_filters( 'sunshine_login_validation', '', $_POST );
	if ( ! empty( $validation_error ) ) {
		SPC()->log( 'Login blocked - validation failed: ' . $validation_error );
		SPC()->notices->add( $validation_error, 'error' );
		return;
	}

	$creds = array(
		'user_login'    => sanitize_email( $_POST['sunshine_login_email'] ),
		'user_password' => sunshine_get_posted_password( 'sunshine_login_password' ),
		'remember'      => true,
	);
	$login = sunshine_limited_signon( $creds );
	if ( false === $login ) {
		SPC()->log( 'Login blocked - too many failed attempts' );
		SPC()->notices->add( __( 'Too many failed login attempts, please try again later', 'sunshine-photo-cart' ), 'error' );
		return;
	}
	if ( is_wp_error( $login ) ) {
		SPC()->notices->add( __( 'Invalid email or password, please try again', 'sunshine-photo-cart' ), 'error' );
		return;
	}

	SPC()->notices->add( __( 'You have been logged in', 'sunshine-photo-cart' ) );

	// Let after login actions have a change to do something
	do_action( 'sunshine_after_login', $_POST );

	$result = array();

	if ( ! empty( $_POST['redirect'] ) ) {
		$result['redirect'] = sanitize_url( $_POST['redirect'] );
	} elseif ( SPC()->frontend->is_gallery() ) {
		$result['redirect'] = SPC()->frontend->current_gallery->get_permalink();
	} else {
		$result['redirect'] = sunshine_get_account_endpoint_url( 'dashboard' );
	}

	$user     = get_user_by( 'email', sanitize_email( $_POST['sunshine_login_email'] ) );
	$customer = new SPC_Customer( $user->ID );

	$result = apply_filters( 'sunshine_after_login_result', $result, $customer );

	wp_safe_redirect( $result['redirect'] );
	exit;

}

function sunshine_get_profile_fields() {
	$fields   = array();
	$fields[] = array(
		'id'           => 'first_name',
		'type'         => 'text',
		'name'         => __( 'First Name', 'sunshine-photo-cart' ),
		'default'      => SPC()->customer->get_first_name(),
		'autocomplete' => 'given-name',
		'size'         => 'half',
	);
	$fields[] = array(
		'id'           => 'last_name',
		'type'         => 'text',
		'name'         => __( 'Last Name', 'sunshine-photo-cart' ),
		'default'      => SPC()->customer->get_last_name(),
		'autocomplete' => 'family-name',
		'size'         => 'half',
	);
	$fields[] = array(
		'id'      => 'email',
		'type'    => 'email',
		'name'    => __( 'Email', 'sunshine-photo-cart' ),
		'default' => SPC()->customer->get_email(),
	);
	$fields[] = array(
		'id'          => 'current_password',
		'type'        => 'password',
		'name'        => __( 'Current Password', 'sunshine-photo-cart' ),
		'description' => __( 'Needed to change your email address or password', 'sunshine-photo-cart' ),
	);
	$fields[] = array(
		'id'          => 'new_password',
		'type'        => 'password',
		'name'        => __( 'New Password', 'sunshine-photo-cart' ),
		'description' => __( 'Leave empty to keep current password', 'sunshine-photo-cart' ),
	);
	$fields[] = array(
		'id'   => 'new_password_confirm',
		'type' => 'password',
		'name' => __( 'Confirm New Password', 'sunshine-photo-cart' ),
	);
	$fields   = apply_filters( 'sunshine_profile_fields', $fields );
	return $fields;
}

add_action( 'wp', 'sunshine_save_profile' );
function sunshine_save_profile() {

	if ( ! is_user_logged_in() || ! isset( $_POST['save_profile'] ) || ! wp_verify_nonce( $_POST['save_profile'], 'save_profile' ) ) {
		return;
	}

	// Changing the email address or password needs the current password, so someone using a
	// logged in session that isn't theirs can't take the account over.
	$user                     = wp_get_current_user();
	$current_password_correct = ! empty( $_POST['current_password'] ) && wp_check_password( trim( sunshine_get_posted_password( 'current_password' ) ), $user->user_pass, $user->ID );

	// Check we have both password fields
	if ( ! empty( $_POST['current_password'] ) ) {
		if ( ! $current_password_correct ) {
			SPC()->notices->add( __( 'Your current password is not correct', 'sunshine-photo-cart' ), 'error' );
		} elseif ( empty( $_POST['new_password'] ) || empty( $_POST['new_password_confirm'] ) ) {
			SPC()->notices->add( __( 'Missing required password reset fields', 'sunshine-photo-cart' ), 'error' );
		} elseif ( $_POST['new_password'] != $_POST['new_password_confirm'] ) {
			SPC()->notices->add( __( 'New passwords do not match', 'sunshine-photo-cart' ), 'error' );
		} else {
			$new_password = trim( sunshine_get_posted_password( 'new_password' ) );
			wp_set_password( $new_password, get_current_user_id() );
			wp_signon(
				array(
					'user_login'    => SPC()->customer->get_email(),
					'user_password' => $new_password,
				)
			);
			SPC()->notices->add( __( 'Password updated', 'sunshine-photo-cart' ) );
		}
	}

	$first_name = ( ! empty( $_POST['first_name'] ) ) ? sanitize_text_field( $_POST['first_name'] ) : '';
	$last_name  = ( ! empty( $_POST['last_name'] ) ) ? sanitize_text_field( $_POST['last_name'] ) : '';
	$email      = ( ! empty( $_POST['email'] ) ) ? sanitize_email( $_POST['email'] ) : '';
	if ( empty( $email ) ) {
		$email = $user->user_email;
	} elseif ( strtolower( $email ) !== strtolower( $user->user_email ) && ! $current_password_correct ) {
		SPC()->notices->add( __( 'Please enter your current password to change your email address', 'sunshine-photo-cart' ), 'error' );
		$email = $user->user_email;
	}

	$result = wp_update_user(
		array(
			'ID'         => get_current_user_id(),
			'user_email' => $email,
			'user_login' => $email,
			'first_name' => $first_name,
			'last_name'  => $last_name,
		)
	);
	if ( $result ) {
		SPC()->notices->add( __( 'Profile updated', 'sunshine-photo-cart' ) );
	}

	// Redirect to login
	wp_safe_redirect( sunshine_get_account_endpoint_url( 'profile' ) );
	exit;

}

add_action( 'wp', 'sunshine_save_addresses' );
function sunshine_save_addresses() {

	if ( ! is_user_logged_in() || ! isset( $_POST['save_addresses'] ) || ! wp_verify_nonce( $_POST['save_addresses'], 'save_addresses' ) ) {
		return;
	}

	$default_country = SPC()->customer->get_shipping_country();
	$fields          = SPC()->countries->get_address_fields( $default_country, 'shipping_' );

	if ( ! empty( $fields ) ) {
		foreach ( $fields as $field ) {
			if ( isset( $_POST[ $field['id'] ] ) ) {
				$value = sanitize_text_field( $_POST[ $field['id'] ] );
				SPC()->customer->update_meta( $field['id'], sanitize_text_field( $value ) );
			}
		}
		SPC()->notices->add( __( 'Addresses updated', 'sunshine-photo-cart' ) );
	}

	// Redirect to login
	wp_safe_redirect( sunshine_get_account_endpoint_url( 'addresses' ) );
	exit;

}

add_action( 'wp_login', 'sunshine_track_user_login', 10, 2 );
function sunshine_track_user_login( $username, $user ) {
	update_user_meta( $user->ID, 'sunshine_last_login', current_time( 'timestamp' ) );
}

/**
 * The WordPress username for a new customer account.
 *
 * The email is used when it can be one. WordPress usernames stop at 60 characters, so a longer
 * email (or one already taken as someone's username) gets a username made from the part before
 * the @ instead. Customers log in with their email either way.
 *
 * @param string $email The new customer's email address.
 * @return string
 */
function sunshine_new_customer_username( $email ) {
	if ( mb_strlen( $email ) <= 60 && ! username_exists( $email ) ) {
		$username = $email;
	} else {
		$base = substr( sanitize_user( strstr( $email, '@', true ), true ), 0, 50 );
		if ( '' === $base ) {
			$base = 'customer';
		}
		$username = $base;
		$suffix   = 1;
		while ( username_exists( $username ) ) {
			$username = $base . '-' . $suffix;
			$suffix++;
		}
	}
	return apply_filters( 'sunshine_new_customer_username', $username, $email );
}

/**
 * An email address the way Sunshine saves visitor emails: trimmed and lowercase, so
 * Jane@Example.com and jane@example.com are the same person.
 *
 * @param string $email Email address as typed.
 * @return string Lowercase address, or '' when it isn't one.
 */
function sunshine_normalize_email( $email ) {
	$email = strtolower( trim( sanitize_email( (string) $email ) ) );
	return is_email( $email ) ? $email : '';
}

/**
 * People with no account who are tied to the store by their email: they ordered as a guest, gave
 * their email to get into a gallery, or agreed to a gallery's terms. Anyone whose email belongs to
 * an account is left out; they're a registered customer.
 *
 * Built from a few direct queries rather than loading each order and gallery, so it stays quick
 * with thousands of guests.
 *
 * @param string $email Optional. Only this guest.
 * @return array Lowercase email => array(
 *     'email'      => string,
 *     'first_name' => string, from the latest order,
 *     'last_name'  => string, from the latest order,
 *     'galleries'  => gallery ID => sources ('email', 'terms', 'ordered'),
 *     'order_ids'  => every order, any status, newest first,
 *     'orders'     => how many orders count as sales: paid, or refunded with some money kept
 *                     (never pending, failed, cancelled or fully refunded),
 *     'spent'      => those orders' totals minus refunds,
 *     'last_order' => date of the latest of those orders, or '',
 * )
 */
function sunshine_get_guests( $email = '' ) {
	global $wpdb;

	$email  = strtolower( trim( (string) $email ) );
	$guests = array();
	$add    = function ( $email_address ) use ( &$guests ) {
		$email_address = strtolower( trim( (string) $email_address ) );
		if ( '' === $email_address ) {
			return '';
		}
		if ( ! isset( $guests[ $email_address ] ) ) {
			$guests[ $email_address ] = array(
				'email'      => $email_address,
				'first_name' => '',
				'last_name'  => '',
				'galleries'  => array(),
				'order_ids'  => array(),
				'orders'     => 0,
				'spent'      => 0,
				'last_order' => '',
			);
		}
		return $email_address;
	};
	$tie    = function ( $email_address, $gallery_id, $source ) use ( &$guests ) {
		$gallery_id = (int) $gallery_id;
		if ( ! $gallery_id ) {
			return;
		}
		if ( ! isset( $guests[ $email_address ]['galleries'][ $gallery_id ] ) ) {
			$guests[ $email_address ]['galleries'][ $gallery_id ] = array();
		}
		if ( ! in_array( $source, $guests[ $email_address ]['galleries'][ $gallery_id ], true ) ) {
			$guests[ $email_address ]['galleries'][ $gallery_id ][] = $source;
		}
	};

	// Orders placed without an account: one row per order with the details needed, newest first,
	// so the first order seen for a guest gives their name.
	$order_where = "p.post_type = 'sunshine-order' AND p.post_status NOT IN ( 'trash', 'auto-draft' )";
	if ( $email ) {
		$order_where .= $wpdb->prepare( " AND p.ID IN ( SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'email' AND meta_value = %s )", $email );
	}
	$keys    = array( 'email', 'customer_id', 'total', 'refunds', 'first_name', 'last_name', 'shipping_first_name', 'shipping_last_name', 'billing_first_name', 'billing_last_name' );
	$columns = array();
	foreach ( $keys as $meta_key ) {
		$columns[] = "MAX( CASE WHEN pm.meta_key = '$meta_key' THEN pm.meta_value END ) AS `$meta_key`";
	}
	// phpcs:disable WordPress.DB.PreparedSQL -- fixed column names and keys; the email part is prepared above.
	$orders = $wpdb->get_results(
		'SELECT p.ID, MAX( p.post_date ) AS post_date, ' . implode( ', ', $columns ) . ",
			( SELECT t.slug FROM {$wpdb->term_relationships} tr INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'sunshine-order-status' INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE tr.object_id = p.ID LIMIT 1 ) AS status
		FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key IN ( '" . implode( "','", $keys ) . "' )
		WHERE $order_where GROUP BY p.ID ORDER BY post_date DESC, p.ID DESC",
		ARRAY_A
	);
	// phpcs:enable WordPress.DB.PreparedSQL
	$paid_ids = array();

	foreach ( (array) $orders as $meta ) {
		$order_id = (int) $meta['ID'];
		if ( ! empty( $meta['customer_id'] ) || empty( $meta['email'] ) ) {
			continue;
		}
		$key = $add( $meta['email'] );
		if ( ! $key || ( $email && $key !== $email ) ) {
			continue;
		}
		$guests[ $key ]['order_ids'][] = $order_id;
		if ( '' === $guests[ $key ]['first_name'] && '' === $guests[ $key ]['last_name'] ) {
			foreach ( array( '', 'shipping_', 'billing_' ) as $prefix ) {
				if ( ! empty( $meta[ $prefix . 'first_name' ] ) || ! empty( $meta[ $prefix . 'last_name' ] ) ) {
					$guests[ $key ]['first_name'] = isset( $meta[ $prefix . 'first_name' ] ) ? (string) $meta[ $prefix . 'first_name' ] : '';
					$guests[ $key ]['last_name']  = isset( $meta[ $prefix . 'last_name' ] ) ? (string) $meta[ $prefix . 'last_name' ] : '';
					break;
				}
			}
		}
		if ( empty( $meta['status'] ) ) {
			continue;
		}
		$total = isset( $meta['total'] ) ? floatval( $meta['total'] ) : 0;
		foreach ( (array) maybe_unserialize( isset( $meta['refunds'] ) ? $meta['refunds'] : '' ) as $refund ) {
			if ( is_array( $refund ) && isset( $refund['amount'] ) ) {
				$total -= floatval( $refund['amount'] );
			}
		}
		if ( ! sunshine_order_counts_in_sales( $meta['status'], $total ) ) {
			continue;
		}
		++$guests[ $key ]['orders'];
		$guests[ $key ]['spent'] += $total;
		if ( '' === $guests[ $key ]['last_order'] ) {
			$guests[ $key ]['last_order'] = $meta['post_date'];
		}
		$paid_ids[ $order_id ] = $key;
	}
	unset( $orders );

	// Galleries their counted orders came from.
	if ( $paid_ids ) {
		$items = $wpdb->get_results( "SELECT DISTINCT order_id, gallery_id FROM {$wpdb->prefix}sunshine_order_items WHERE gallery_id > 0 AND order_id IN ( " . implode( ',', array_keys( $paid_ids ) ) . ' )' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integer IDs.
		foreach ( (array) $items as $item ) {
			$tie( $paid_ids[ (int) $item->order_id ], $item->gallery_id, 'ordered' );
		}
	}

	// Emails given to get into a gallery. Each gallery keeps one saved list.
	$list_where = $email ? $wpdb->prepare( ' AND pm.meta_value LIKE %s', '%' . $wpdb->esc_like( $email ) . '%' ) : '';
	$lists      = $wpdb->get_results( "SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = 'emails' AND p.post_type = 'sunshine-gallery' AND p.post_status <> 'trash'$list_where" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prepared above.
	foreach ( (array) $lists as $list ) {
		foreach ( (array) maybe_unserialize( $list->meta_value ) as $email_address ) {
			if ( $email && strtolower( trim( (string) $email_address ) ) !== $email ) {
				continue;
			}
			$key = $add( $email_address );
			if ( $key ) {
				$tie( $key, $list->post_id, 'email' );
			}
		}
	}

	// Gallery terms agreed to without an account.
	$terms_where = $email ? $wpdb->prepare( ' AND email = %s', $email ) : '';
	$agreements  = $wpdb->get_results( "SELECT DISTINCT email, gallery_id FROM {$wpdb->prefix}sunshine_terms_agreements WHERE user_id = 0 AND email <> ''$terms_where" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prepared above.
	foreach ( (array) $agreements as $agreement ) {
		$key = $add( $agreement->email );
		if ( $key ) {
			$tie( $key, $agreement->gallery_id, 'terms' );
		}
	}

	if ( ! $guests ) {
		return array();
	}

	// Only galleries that still exist and aren't in the trash, so counts match the lists shown.
	$gallery_ids = array();
	foreach ( $guests as $guest ) {
		$gallery_ids += array_fill_keys( array_keys( $guest['galleries'] ), true );
	}
	if ( $gallery_ids ) {
		$live = array_fill_keys( array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'sunshine-gallery' AND post_status NOT IN ( 'trash', 'auto-draft' ) AND ID IN ( " . implode( ',', array_map( 'intval', array_keys( $gallery_ids ) ) ) . ' )' ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- integer IDs.
		foreach ( $guests as $key => $guest ) {
			$guests[ $key ]['galleries'] = array_intersect_key( $guest['galleries'], $live );
		}
	}

	// Leave out everyone who has an account with that email.
	if ( $email ) {
		return email_exists( $email ) ? array() : $guests;
	}
	foreach ( (array) $wpdb->get_col( "SELECT LOWER( user_email ) FROM {$wpdb->users}" ) as $account_email ) {
		unset( $guests[ $account_email ] );
	}

	return $guests;
}

/**
 * One guest, or false when nobody without an account has that email.
 *
 * @param string $email Email address.
 * @return array|false See sunshine_get_guests().
 */
function sunshine_get_guest( $email ) {
	$email  = strtolower( trim( (string) $email ) );
	$guests = $email ? sunshine_get_guests( $email ) : array();
	return isset( $guests[ $email ] ) ? $guests[ $email ] : false;
}
