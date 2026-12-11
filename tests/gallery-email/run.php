<?php
/**
 * Gallery email tests: someone gives their email once and isn't asked again.
 *
 * - A visitor who typed their email at one gallery gets into every other gallery that asks for an
 *   email, a gallery inside one, and a photo in one, without being asked again. Each of those
 *   galleries gets their email on its list, once, as if they had typed it there.
 * - A gallery that also has a password still asks for the password, and only adds the email once
 *   the password is right.
 * - The email given to agree to gallery terms counts too.
 * - Logged-in customers are never asked: their account email goes on the list. Administrators are
 *   never asked and are never added.
 * - Another visitor is still asked.
 *
 * The gallery pages are real requests to this site.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/gallery-email/run.php
 *
 * Makes some galleries and a customer, and deletes them at the end. Needs an administrator account.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_gem_t']    = array(
	'passes'   => 0,
	'failures' => 0,
);
$GLOBALS['spc_gem_made'] = array();

/**
 * Record one check and print it.
 *
 * @param string $what   What is checked.
 * @param bool   $ok     Whether it passed.
 * @param string $detail What was found, shown on failure.
 */
function spc_gem_check( $what, $ok, $detail = '' ) {
	if ( $ok ) {
		++$GLOBALS['spc_gem_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_gem_t']['failures'];
		WP_CLI::log( "  FAIL  $what" . ( $detail ? " ($detail)" : '' ) );
	}
}

/**
 * Make a published gallery with one photo record (no file).
 *
 * @param string $title  Gallery name.
 * @param string $access Access type: 'email' or ''.
 * @param int    $parent Gallery above it, or 0.
 * @return int Gallery ID.
 */
function spc_gem_make( $title, $access, $parent = 0 ) {
	$gallery_id = wp_insert_post(
		array(
			'post_type'   => 'sunshine-gallery',
			'post_title'  => $title,
			'post_status' => 'publish',
			'post_parent' => $parent,
		)
	);
	update_post_meta( $gallery_id, 'status', 'default' );
	update_post_meta( $gallery_id, 'access_type', $access );
	$image_id = wp_insert_attachment(
		array(
			'post_title'     => 'spc-gallery-email-test',
			'post_mime_type' => 'image/jpeg',
			'post_status'    => 'inherit',
		),
		'',
		$gallery_id
	);
	sunshine_get_gallery( $gallery_id )->set_image_ids( array( $image_id ) );
	$GLOBALS['spc_gem_made'][] = $gallery_id;
	return $gallery_id;
}

/**
 * Load a page as a visitor, keeping their cookies between requests like a browser.
 *
 * @param string $url  Page.
 * @param array  $jar  The visitor's cookies, updated in place.
 * @param array  $post Form fields to post, or empty for a normal visit.
 * @return array Status code and page body.
 */
function spc_gem_visit( $url, &$jar, $post = array() ) {
	$args     = array(
		'sslverify'   => false,
		'timeout'     => 60,
		'redirection' => 0,
		'cookies'     => array_values( $jar ),
	);
	$response = $post ? wp_remote_post( $url, $args + array( 'body' => $post ) ) : wp_remote_get( $url, $args );
	foreach ( wp_remote_retrieve_cookies( $response ) as $cookie ) {
		$jar[ $cookie->name ] = $cookie;
	}
	return array(
		'code' => (int) wp_remote_retrieve_response_code( $response ),
		'body' => (string) wp_remote_retrieve_body( $response ),
	);
}

/**
 * Does the page ask for an email.
 *
 * @param array $page From spc_gem_visit().
 * @return bool
 */
function spc_gem_asks_email( $page ) {
	return false !== strpos( $page['body'], 'name="sunshine_gallery_email"' );
}

/**
 * Does the page ask for a password.
 *
 * @param array $page From spc_gem_visit().
 * @return bool
 */
function spc_gem_asks_password( $page ) {
	return false !== strpos( $page['body'], 'name="sunshine_gallery_password"' );
}

/**
 * Send a gallery's access form, the way the browser does, with the nonce from the page.
 *
 * @param int   $gallery_id Gallery.
 * @param array $jar        The visitor's cookies.
 * @param array $fields     Fields typed in.
 */
function spc_gem_send_form( $gallery_id, &$jar, $fields ) {
	$url  = get_permalink( $gallery_id );
	$page = spc_gem_visit( $url, $jar );
	preg_match( '/name="sunshine_gallery_access" value="([^"]+)"/', $page['body'], $nonce );
	spc_gem_visit(
		$url,
		$jar,
		$fields + array(
			'sunshine_gallery_access' => isset( $nonce[1] ) ? $nonce[1] : '',
			'sunshine_gallery_id'     => $gallery_id,
			'redirect_to'             => $url,
		)
	);
}

/**
 * How many times a gallery's email list has the address, read fresh, since the pages change it in
 * another process.
 *
 * @param int    $gallery_id Gallery.
 * @param string $email      Address.
 * @return int
 */
function spc_gem_on_list( $gallery_id, $email ) {
	wp_cache_delete( $gallery_id, 'post_meta' );
	$emails = (array) sunshine_get_gallery( $gallery_id )->get_emails();
	return count( array_keys( array_map( 'strtolower', $emails ), strtolower( $email ), true ) );
}

/**
 * Cookies for a logged-in user.
 *
 * @param int $user_id User.
 * @return array
 */
function spc_gem_login( $user_id ) {
	$expires = time() + HOUR_IN_SECONDS;
	$token   = WP_Session_Tokens::get_instance( $user_id )->create( $expires );
	$jar     = array();
	foreach ( array(
		SECURE_AUTH_COOKIE => 'secure_auth',
		AUTH_COOKIE        => 'auth',
		LOGGED_IN_COOKIE   => 'logged_in',
	) as $name => $scheme ) {
		$jar[ $name ] = new WP_Http_Cookie(
			array(
				'name'  => $name,
				'value' => wp_generate_auth_cookie( $user_id, $expires, $scheme, $token ),
			)
		);
	}
	return $jar;
}

$first    = spc_gem_make( 'SPC Email Test First', 'email' );
$second   = spc_gem_make( 'SPC Email Test Second', 'email' );
$outer    = spc_gem_make( 'SPC Email Test Outer', 'email' );
$inner    = spc_gem_make( 'SPC Email Test Inner', '', $outer );
$photos   = spc_gem_make( 'SPC Email Test Photos', 'email' );
$locked   = spc_gem_make( 'SPC Email Test Locked', 'email' );
$terms    = spc_gem_make( 'SPC Email Test Terms', '' );
$third    = spc_gem_make( 'SPC Email Test Third', 'email' );
$photo_id = sunshine_get_gallery( $photos )->get_image_ids()[0];
update_post_meta( $locked, 'status', 'password' );
update_post_meta( $locked, 'password', 'spc-email-secret' );
update_post_meta( $terms, 'terms', 'required' );

$visitor = 'spc-gallery-email-visitor@example.com';

WP_CLI::log( 'A visitor types their email once' );
$jar = array();
spc_gem_check( 'the first gallery asks for an email', spc_gem_asks_email( spc_gem_visit( get_permalink( $first ), $jar ) ) );
spc_gem_send_form( $first, $jar, array( 'sunshine_gallery_email' => $visitor ) );
$page = spc_gem_visit( get_permalink( $first ), $jar );
spc_gem_check( 'once it is typed, the first gallery is open', 200 === $page['code'] && ! spc_gem_asks_email( $page ) );
spc_gem_check( 'and has the email on its list', 1 === spc_gem_on_list( $first, $visitor ) );

$page = spc_gem_visit( get_permalink( $second ), $jar );
spc_gem_check( 'another gallery that asks for an email lets them straight in', 200 === $page['code'] && ! spc_gem_asks_email( $page ) );
spc_gem_check( 'and puts the email on its list', 1 === spc_gem_on_list( $second, $visitor ) );
spc_gem_visit( get_permalink( $second ), $jar );
spc_gem_check( 'only once, however often they come back', 1 === spc_gem_on_list( $second, $visitor ) );

$page = spc_gem_visit( get_permalink( $inner ), $jar );
spc_gem_check( 'a gallery inside one that asks is open too', 200 === $page['code'] && ! spc_gem_asks_email( $page ) );
spc_gem_check( 'and the gallery that asks gets the email', 1 === spc_gem_on_list( $outer, $visitor ) );

$page = spc_gem_visit( get_permalink( $photo_id ), $jar );
spc_gem_check( 'a photo page in a gallery that asks is open', 200 === $page['code'] && ! spc_gem_asks_email( $page ) );
spc_gem_check( 'and that gallery gets the email', 1 === spc_gem_on_list( $photos, $visitor ) );

$page = spc_gem_visit( get_permalink( $locked ), $jar );
spc_gem_check( 'a gallery with a password still asks for it, but not the email', spc_gem_asks_password( $page ) && ! spc_gem_asks_email( $page ) );
spc_gem_check( 'and the email is not on its list before the password is right', 0 === spc_gem_on_list( $locked, $visitor ) );
spc_gem_send_form( $locked, $jar, array( 'sunshine_gallery_password' => 'spc-email-secret' ) );
$page = spc_gem_visit( get_permalink( $locked ), $jar );
spc_gem_check( 'with the right password it is open', 200 === $page['code'] && ! spc_gem_asks_password( $page ) && ! spc_gem_asks_email( $page ) );
spc_gem_check( 'and the email is on its list', 1 === spc_gem_on_list( $locked, $visitor ) );

WP_CLI::log( 'Other people' );
$other = array();
spc_gem_check( 'another visitor is still asked', spc_gem_asks_email( spc_gem_visit( get_permalink( $second ), $other ) ) );

$agreed = 'spc-gallery-email-terms@example.com';
$guest  = array();
$page   = spc_gem_visit( get_permalink( $terms ), $guest );
spc_gem_check( 'the terms gallery asks to agree, with an email', false !== strpos( $page['body'], 'sunshine_gallery_terms_version' ) && spc_gem_asks_email( $page ) );
spc_gem_send_form(
	$terms,
	$guest,
	array(
		'sunshine_gallery_terms'         => '1',
		'sunshine_gallery_terms_version' => sunshine_get_gallery_terms_version(),
		'sunshine_gallery_email'         => $agreed,
	)
);
spc_gem_check( 'the email given for the terms is not put on that gallery\'s list', 0 === spc_gem_on_list( $terms, $agreed ) );
$page = spc_gem_visit( get_permalink( $third ), $guest );
spc_gem_check( 'after agreeing to terms with an email, a gallery that asks for one lets them in', 200 === $page['code'] && ! spc_gem_asks_email( $page ) );
spc_gem_check( 'and puts that email on its list', 1 === spc_gem_on_list( $third, $agreed ) );

$customer_id = wp_insert_user(
	array(
		'user_login' => 'spc-gallery-email-customer',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'spc-gallery-email-customer@example.com',
		'role'       => 'subscriber',
	)
);
$c_jar       = spc_gem_login( $customer_id );
$page        = spc_gem_visit( get_permalink( $third ), $c_jar );
spc_gem_check( 'a logged-in customer is not asked', 200 === $page['code'] && ! spc_gem_asks_email( $page ) );
spc_gem_check( 'and their account email goes on the list', 1 === spc_gem_on_list( $third, 'spc-gallery-email-customer@example.com' ) );

// The first visitor's browser keeps its session when someone logs in there.
$same_browser = $jar + spc_gem_login( $customer_id );
$page         = spc_gem_visit( get_permalink( $first ), $same_browser );
spc_gem_check( 'after logging in on a browser that gave another email, a gallery it already opened adds the account email', 200 === $page['code'] && 1 === spc_gem_on_list( $first, 'spc-gallery-email-customer@example.com' ) );
spc_gem_check( 'and keeps the first email once', 1 === spc_gem_on_list( $first, $visitor ) );

$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
	)
);
$admin  = $admins[0];
$a_jar  = spc_gem_login( $admin->ID );
$page   = spc_gem_visit( get_permalink( $third ), $a_jar );
spc_gem_check( 'an administrator is not asked', 200 === $page['code'] && ! spc_gem_asks_email( $page ) );
spc_gem_check( 'and is not added to the list', 0 === spc_gem_on_list( $third, $admin->user_email ) );

// Clean up.
global $wpdb;
$wpdb->delete( $wpdb->prefix . 'sunshine_terms_agreements', array( 'gallery_id' => $terms ) );
foreach ( array_reverse( $GLOBALS['spc_gem_made'] ) as $gallery_id ) {
	foreach ( sunshine_get_gallery( $gallery_id )->get_image_ids() as $image_id ) {
		wp_delete_attachment( $image_id, true );
	}
	wp_delete_post( $gallery_id, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $customer_id );

WP_CLI::log( sprintf( '%d passed, %d failed', $GLOBALS['spc_gem_t']['passes'], $GLOBALS['spc_gem_t']['failures'] ) );
if ( $GLOBALS['spc_gem_t']['failures'] ) {
	WP_CLI::halt( 1 );
}
