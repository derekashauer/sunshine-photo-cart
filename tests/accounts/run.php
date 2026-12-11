<?php
/**
 * Password tests: every Sunshine form that takes a password treats it the way WordPress does.
 *
 * WordPress checks and saves a typed password exactly as the browser sent it, backslashes
 * that WordPress adds in front of quotes included (wp-login.php passes $_POST['pwd'] straight
 * to wp_signon()). A Sunshine form that cleans or unslashes the password checks something
 * other than what WordPress saved, so the customer is told their password is wrong in one form
 * and not in another (HelpScout #11724, issue #27).
 *
 * Also: the password links in the Reset Password and Sign Up emails open for a username with a +,
 * & or # in it (issue #141). Browsers read a plain + in a link as a space.
 *
 * Every check here is a real request to this site, the same as a browser would send.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/accounts/run.php
 *
 * Makes four customer accounts named spc-pw-test-*@example.com and deletes them at the end.
 * Signup emails go out, so the site needs a mail guard.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_pw_t'] = array(
	'passes'   => 0,
	'failures' => 0,
);
/**
 * Record one check and print it.
 *
 * @param string $what   What is checked.
 * @param bool   $ok     Whether it passed.
 * @param string $detail What was found, shown on failure.
 */
function spc_pw_check( $what, $ok, $detail = '' ) {
	if ( $ok ) {
		++$GLOBALS['spc_pw_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_pw_t']['failures'];
		WP_CLI::log( "  FAIL  $what" . ( $detail ? " ($detail)" : '' ) );
	}
}

/**
 * Send a form to this site as a browser would. WordPress adds the backslashes itself.
 *
 * @param string $url     Address.
 * @param array  $body    Form fields, as typed.
 * @param array  $cookies Cookies to send, name => value.
 * @return array|WP_Error
 */
function spc_pw_post( $url, $body, $cookies = array() ) {
	$jar = array();
	foreach ( $cookies as $name => $value ) {
		$jar[] = new WP_Http_Cookie(
			array(
				'name'  => $name,
				'value' => $value,
			)
		);
	}
	return wp_remote_post(
		$url,
		array(
			'sslverify'   => false,
			'redirection' => 0,
			'timeout'     => 30,
			'body'        => $body,
			'cookies'     => $jar,
		)
	);
}

/**
 * Whether the reply logged someone in (WordPress set its logged in cookie).
 *
 * @param array|WP_Error $response Reply.
 * @return bool
 */
function spc_pw_logged_in( $response ) {
	foreach ( (array) wp_remote_retrieve_cookies( $response ) as $cookie ) {
		if ( LOGGED_IN_COOKIE === $cookie->name && '' !== $cookie->value && 'deleted' !== $cookie->value ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether wp-login.php, WordPress's own login screen, accepts this password.
 *
 * @param string $email    Login.
 * @param string $password Password as typed.
 * @return bool
 */
function spc_pw_wp_login_accepts( $email, $password ) {
	return spc_pw_logged_in(
		spc_pw_post(
			site_url( 'wp-login.php' ),
			array(
				'log'        => $email,
				'pwd'        => $password,
				'testcookie' => 1,
			),
			array( 'wordpress_test_cookie' => 'WP Cookie check' )
		)
	);
}

/**
 * Remove the test accounts and failed-login counts left by earlier runs.
 */
function spc_pw_cleanup() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( get_users( array( 'search' => 'spc-pw-test-*' ) ) as $user ) {
		wp_delete_user( $user->ID );
	}
	foreach ( array( 'login', 'signup_existing_email' ) as $action ) {
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		delete_transient( sunshine_rate_limit_key( $action ) );
		$_SERVER['REMOTE_ADDR'] = '::1';
		delete_transient( sunshine_rate_limit_key( $action ) );
	}
}

spc_pw_cleanup();
wp_set_current_user( 0 );

// Quote, double quote, backslash, a tag, a %xx code and two spaces in a row.
$password = 'it\'s "a" back\\slash <b>tag</b> 100%2F  two';
$email    = 'spc-pw-test-login@example.com';
$user_id  = wp_insert_user(
	array(
		'user_login' => 'spc-pw-test-login',
		'user_email' => $email,
		'user_pass'  => 'placeholder',
		'role'       => sunshine_get_customer_role(),
	)
);
// Saved the way WordPress saves a password typed into its own forms.
wp_set_password( wp_slash( $password ), $user_id );

$account_url = sunshine_get_page_permalink( 'account' );
$ajax_url    = admin_url( 'admin-ajax.php' );

WP_CLI::log( 'WordPress itself' );
spc_pw_check( 'wp-login.php accepts the password (the baseline every Sunshine form must match)', spc_pw_wp_login_accepts( $email, $password ) );

WP_CLI::log( 'Logging in' );
$response = spc_pw_post(
	$account_url,
	array(
		'sunshine_login'          => wp_create_nonce( 'sunshine_login' ),
		'sunshine_login_email'    => $email,
		'sunshine_login_password' => $password,
	)
);
spc_pw_check( 'the Account page login form accepts it', spc_pw_logged_in( $response ) );

$response = spc_pw_post(
	$ajax_url,
	array(
		'action'   => 'sunshine_modal_login',
		'security' => wp_create_nonce( 'sunshine_login' ),
		'email'    => $email,
		'password' => $password,
	)
);
$json     = json_decode( wp_remote_retrieve_body( $response ), true );
spc_pw_check( 'the login pop-up accepts it', ! empty( $json['success'] ) && spc_pw_logged_in( $response ), wp_remote_retrieve_body( $response ) );

$response = spc_pw_post(
	$ajax_url,
	array(
		'action'   => 'sunshine_modal_login',
		'security' => wp_create_nonce( 'sunshine_login' ),
		'email'    => $email,
		'password' => 'it\'s "a" back\\slash tag 100  two',
	)
);
$json     = json_decode( wp_remote_retrieve_body( $response ), true );
spc_pw_check( 'the login pop-up still turns away a wrong password', empty( $json['success'] ) && ! spc_pw_logged_in( $response ) );

WP_CLI::log( 'Passwords saved by Sunshine before 3.8.3' );
// The old forms cleaned the password with sanitize_text_field() before saving it.
$old_email    = 'spc-pw-test-old@example.com';
$old_password = 'pa<b>ss</b>  word %2F';
$old_user_id  = wp_insert_user(
	array(
		'user_login' => 'spc-pw-test-old',
		'user_email' => $old_email,
		'user_pass'  => 'placeholder',
		'role'       => sunshine_get_customer_role(),
	)
);
wp_set_password( sanitize_text_field( wp_slash( $old_password ) ), $old_user_id );
$response = spc_pw_post(
	$account_url,
	array(
		'sunshine_login'          => wp_create_nonce( 'sunshine_login' ),
		'sunshine_login_email'    => $old_email,
		'sunshine_login_password' => $old_password,
	)
);
spc_pw_check( 'the Account page login form still accepts it', spc_pw_logged_in( $response ) );
$response = spc_pw_post(
	$ajax_url,
	array(
		'action'   => 'sunshine_modal_login',
		'security' => wp_create_nonce( 'sunshine_login' ),
		'email'    => $old_email,
		'password' => $old_password,
	)
);
spc_pw_check( 'the login pop-up still accepts it', spc_pw_logged_in( $response ), wp_remote_retrieve_body( $response ) );
$response = spc_pw_post(
	$ajax_url,
	array(
		'action'   => 'sunshine_modal_login',
		'security' => wp_create_nonce( 'sunshine_login' ),
		'email'    => $old_email,
		'password' => 'pa<b>ss</b>  wxrd %2F',
	)
);
spc_pw_check( 'a different password is still turned away', ! spc_pw_logged_in( $response ) );

WP_CLI::log( 'Signing up' );
$signup_email = 'spc-pw-test-signup@example.com';
$response     = spc_pw_post(
	$ajax_url,
	array(
		'action'                   => 'sunshine_modal_signup',
		'security'                 => wp_create_nonce( 'sunshine_signup' ),
		'sunshine_signup_email'    => $signup_email,
		'sunshine_signup_password' => $password,
	)
);
$json         = json_decode( wp_remote_retrieve_body( $response ), true );
spc_pw_check( 'the signup pop-up makes the account', ! empty( $json['success'] ), wp_remote_retrieve_body( $response ) );
spc_pw_check( 'wp-login.php accepts the password chosen at signup', spc_pw_wp_login_accepts( $signup_email, $password ) );

WP_CLI::log( 'Resetting a password' );
$reset_password = 'new "one" with it\'s \\ and <i>';
$user           = get_userdata( $user_id );
$key            = get_password_reset_key( $user );
$response       = spc_pw_post(
	home_url( '/' ),
	array(
		'sunshine_password_reset'       => wp_create_nonce( 'sunshine_password_reset_' . $key ),
		'key'                           => $key,
		'login'                         => $user->user_login,
		'sunshine_new_password'         => $reset_password,
		'sunshine_new_password_confirm' => $reset_password,
	)
);
spc_pw_check( 'the reset form saves the new password', 302 === wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_response_code( $response ) );
spc_pw_check( 'wp-login.php accepts the password set on the reset form', spc_pw_wp_login_accepts( $email, $reset_password ) );

WP_CLI::log( 'Changing a password on the Account page' );
$profile_password = 'third "it\'s" \\ <u>';
// The login cookie carries part of the saved password, which the reset above changed.
clean_user_cache( $user_id );
$expiration = time() + HOUR_IN_SECONDS;
$token      = WP_Session_Tokens::get_instance( $user_id )->create( $expiration );
$cookies    = array(
	SECURE_AUTH_COOKIE => wp_generate_auth_cookie( $user_id, $expiration, 'secure_auth', $token ),
	AUTH_COOKIE        => wp_generate_auth_cookie( $user_id, $expiration, 'auth', $token ),
	LOGGED_IN_COOKIE   => wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token ),
);
// The form's nonce belongs to this login session.
$_COOKIE[ LOGGED_IN_COOKIE ] = $cookies[ LOGGED_IN_COOKIE ];
wp_set_current_user( $user_id );
$nonce = wp_create_nonce( 'save_profile' );
wp_set_current_user( 0 );
unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
$response = spc_pw_post(
	$account_url,
	array(
		'save_profile'         => $nonce,
		'email'                => $email,
		'current_password'     => $reset_password,
		'new_password'         => $profile_password,
		'new_password_confirm' => $profile_password,
	),
	$cookies
);
clean_user_cache( $user_id );
spc_pw_check( 'the current password is accepted and the new one saved', wp_check_password( wp_slash( $profile_password ), get_userdata( $user_id )->user_pass, $user_id ), 'HTTP ' . wp_remote_retrieve_response_code( $response ) );
spc_pw_check( 'wp-login.php accepts the password set on the Account page', spc_pw_wp_login_accepts( $email, $profile_password ) );

WP_CLI::log( 'Password links in emails' );
// WordPress takes these characters out of new usernames, but import and login plugins can keep them.
$keep_login = function ( $username, $raw_username ) {
	return $raw_username;
};
add_filter( 'sanitize_user', $keep_login, 10, 2 );
$plus_login = 'spc-pw-test-a+b&c#d@example.com';
$plus_email = 'spc-pw-test-plus@example.com';
$plus_id    = wp_insert_user(
	array(
		'user_login' => $plus_login,
		'user_email' => $plus_email,
		'user_pass'  => 'placeholder',
		'role'       => sunshine_get_customer_role(),
	)
);
remove_filter( 'sanitize_user', $keep_login, 10 );
spc_pw_check( 'the test username kept its special characters', get_userdata( $plus_id )->user_login === $plus_login );

$mail = '';
add_filter(
	'pre_wp_mail',
	function ( $sent, $atts ) use ( &$mail, $plus_email ) {
		if ( $plus_email === $atts['to'] ) {
			$mail = $atts['message'];
		}
		return $sent;
	},
	10,
	2
);
foreach ( array( 'reset-password', 'signup' ) as $email_id ) {
	add_filter( 'pre_option_sunshine_email_' . $email_id . '_active', '__return_true' );
}
$password_emails = array(
	'Reset Password' => function () use ( $plus_id ) {
		do_action( 'sunshine_reset_password', get_userdata( $plus_id ) );
	},
	'Sign Up'        => function () use ( $plus_id, $plus_email ) {
		do_action( 'sunshine_after_signup', new SPC_Customer( $plus_id ), $plus_email, true );
	},
);
foreach ( $password_emails as $name => $send ) {
	$mail = '';
	clean_user_cache( $plus_id ); // The requests below change the account outside this process.
	$send();
	preg_match( '/href="([^"]*[?&;]key=[^"]*)"/', $mail, $link );
	$page = wp_remote_retrieve_body(
		wp_remote_get(
			html_entity_decode( $link[1] ?? '' ),
			array(
				'sslverify' => false,
				'timeout'   => 30,
			)
		)
	);
	spc_pw_check( "the link in the $name email opens the new password form", false !== strpos( $page, 'name="sunshine_new_password"' ), $link[1] ?? 'no link' );

	// Send the form the page showed, the way a browser would.
	$fields = array(
		'sunshine_new_password'         => "chosen from $name",
		'sunshine_new_password_confirm' => "chosen from $name",
	);
	foreach ( array( 'sunshine_password_reset', 'key', 'login' ) as $field ) {
		preg_match( '/name="' . $field . '" value="([^"]*)"/', $page, $value );
		$fields[ $field ] = html_entity_decode( $value[1] ?? '' );
	}
	spc_pw_post( $account_url, $fields );
	spc_pw_check( "a password set from the $name email works", spc_pw_wp_login_accepts( $plus_email, "chosen from $name" ) );
}

spc_pw_cleanup();

$t = $GLOBALS['spc_pw_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
