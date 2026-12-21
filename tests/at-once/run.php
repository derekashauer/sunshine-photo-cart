<?php
/**
 * Limits that have to hold when requests arrive at the same moment.
 *
 * A visitor gets 10 wrong gallery passwords, also when they are all sent together, and people who
 * share an internet address and type the right one at the same moment all get in.
 *
 * Every request is a real one to this site, sent together with the others.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/at-once/run.php
 *
 * Deletes what it makes at the end.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_once_t'] = array(
	'passes'   => 0,
	'failures' => 0,
	'made'     => array(),
	'sessions' => array(),
);

/**
 * Record one check and print it.
 *
 * @param string $what     What is checked.
 * @param mixed  $expected What it should be.
 * @param mixed  $found    What it is.
 */
function spc_once_same( $what, $expected, $found ) {
	if ( $expected === $found ) {
		++$GLOBALS['spc_once_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_once_t']['failures'];
		WP_CLI::log( "  FAIL  $what (expected " . wp_json_encode( $expected ) . ', got ' . wp_json_encode( $found ) . ')' );
	}
}

/**
 * Send forms as that many logged-out visitors at the same moment.
 *
 * @param string $url   Where to.
 * @param array  $forms Fields of each form.
 * @return array For each: where it sent the visitor, and the page body.
 */
function spc_once_send( $url, $forms ) {
	$requests = array();
	foreach ( $forms as $key => $form ) {
		$requests[ $key ] = array(
			'url'  => $url,
			'type' => 'POST',
			'data' => $form,
		);
	}
	$options = array(
		'verify'           => false,
		'verifyname'       => false,
		'timeout'          => 90,
		'follow_redirects' => false,
	);
	$replies = array();
	foreach ( WpOrg\Requests\Requests::request_multiple( $requests, $options ) as $key => $reply ) {
		if ( ! $reply instanceof WpOrg\Requests\Response ) {
			WP_CLI::error( 'A request failed: ' . $reply->getMessage() );
		}
		if ( isset( $reply->cookies[ SUNSHINE_SESSION_COOKIE ] ) ) {
			$GLOBALS['spc_once_t']['sessions'][] = strtok( urldecode( $reply->cookies[ SUNSHINE_SESSION_COOKIE ]->value ), '|' );
		}
		$replies[ $key ] = array(
			'to'   => (string) $reply->headers['location'],
			'body' => $reply->body,
		);
	}
	return $replies;
}

/**
 * How many pages say this.
 *
 * @param array  $replies From spc_once_send().
 * @param string $text    Text to look for.
 * @return int
 */
function spc_once_say( $replies, $text ) {
	return count(
		array_filter(
			$replies,
			function ( $reply ) use ( $text ) {
				return false !== strpos( $reply['body'], $text );
			}
		)
	);
}

/**
 * How many were sent to this page.
 *
 * @param array  $replies From spc_once_send().
 * @param string $url     Page.
 * @return int
 */
function spc_once_sent_to( $replies, $url ) {
	return count(
		array_filter(
			$replies,
			function ( $reply ) use ( $url ) {
				return 0 === strpos( $reply['to'], $url );
			}
		)
	);
}

/**
 * The wrong tries saved for this computer.
 *
 * @param string $action What was tried.
 * @param bool   $forget Also delete them.
 * @return int
 */
function spc_once_tries( $action, $forget = false ) {
	$tries = 0;
	foreach ( array( '127.0.0.1', '::1' ) as $address ) {
		$_SERVER['REMOTE_ADDR'] = $address;
		$key                    = sunshine_rate_limit_key( $action );
		wp_cache_delete( 'notoptions', 'options' ); // Set by the web requests.
		wp_cache_delete( '_transient_' . $key, 'options' );
		wp_cache_delete( '_transient_timeout_' . $key, 'options' );
		$tries += (int) get_transient( $key );
		if ( $forget ) {
			delete_transient( $key );
		}
	}
	return $tries;
}

/**
 * The class name of a result, or false.
 *
 * @param mixed $result What a guess returned.
 * @return string|false
 */
function spc_once_kind( $result ) {
	return is_object( $result ) ? get_class( $result ) : $result;
}

/**
 * Delete what this run made.
 */
function spc_once_clean_up() {
	global $wpdb;
	foreach ( $GLOBALS['spc_once_t']['sessions'] as $session_id ) {
		$wpdb->delete( $wpdb->prefix . 'sunshine_sessions', array( 'session_id' => $session_id ) );
	}
	foreach ( $GLOBALS['spc_once_t']['made'] as $post_id ) {
		wp_delete_post( $post_id, true );
	}
	spc_once_tries( 'gallery_password', true );
	spc_once_tries( 'login', true );
}

wp_set_current_user( 0 );
spc_once_tries( 'gallery_password', true );
spc_once_tries( 'login', true );

$gallery_password = wp_generate_password( 16, false );
$gallery_id       = wp_insert_post(
	array(
		'post_type'   => 'sunshine-gallery',
		'post_title'  => 'SPC At Once',
		'post_status' => 'publish',
		'post_name'   => 'spc-at-once',
	)
);

$GLOBALS['spc_once_t']['made'][] = $gallery_id;
update_post_meta( $gallery_id, 'status', 'password' );
update_post_meta( $gallery_id, 'password', $gallery_password );
$gallery_url = get_permalink( $gallery_id );

/**
 * The gallery's own password form, filled in.
 *
 * @param string $password Password.
 * @return array
 */
function spc_once_gallery_form( $password ) {
	return array(
		'sunshine_gallery_access'   => wp_create_nonce( 'sunshine_gallery_access' ),
		'sunshine_gallery_id'       => $GLOBALS['spc_once_t']['made'][0],
		'sunshine_gallery_password' => $password,
	);
}

/**
 * The "find my gallery" password form, filled in.
 *
 * @param string $password Password.
 * @return array
 */
function spc_once_find_form( $password ) {
	return array(
		'sunshine_password_nonce' => wp_create_nonce( 'sunshine_password' ),
		'sunshine_password'       => $password,
		'_wp_http_referer'        => home_url( '/find/' ),
	);
}

$incorrect = 'Gallery access code is incorrect';
$too_many  = 'Too many incorrect attempts';

WP_CLI::log( 'Wrong gallery passwords' );
$replies = spc_once_send( $gallery_url, array_fill( 0, 30, spc_once_gallery_form( 'wrong' ) ) );
spc_once_same( '30 at once: 10 are checked, 20 are turned away', array( 10, 20 ), array( spc_once_say( $replies, $incorrect ), spc_once_say( $replies, $too_many ) ) );
$replies = spc_once_send( $gallery_url, array( spc_once_gallery_form( $gallery_password ) ) );
spc_once_same( 'after that the right one is turned away too', array( 1, 0 ), array( spc_once_say( $replies, $too_many ), spc_once_sent_to( $replies, $gallery_url ) ) );
$replies = spc_once_send( home_url( '/' ), array( spc_once_find_form( $gallery_password ) ) );
spc_once_same( 'also on a page that finds the gallery by its password', array( 0, 1 ), array( spc_once_sent_to( $replies, $gallery_url ), spc_once_sent_to( $replies, home_url( '/find/' ) ) ) );

spc_once_tries( 'gallery_password', true );
spc_once_send( home_url( '/' ), array_fill( 0, 30, spc_once_find_form( 'wrong' ) ) );
spc_once_same( '30 at once on that page count as 10', 10, spc_once_tries( 'gallery_password' ) );

WP_CLI::log( 'Right gallery passwords' );
spc_once_tries( 'gallery_password', true );
spc_once_send( $gallery_url, array_fill( 0, 9, spc_once_gallery_form( 'wrong' ) ) );
$replies = spc_once_send( $gallery_url, array( spc_once_gallery_form( $gallery_password ) ) );
spc_once_same( 'after 9 wrong ones the right one opens the gallery', 1, spc_once_sent_to( $replies, $gallery_url ) );
$replies = spc_once_send( home_url( '/' ), array( spc_once_find_form( $gallery_password ) ) );
spc_once_same( 'also on the page that finds it', 1, spc_once_sent_to( $replies, $gallery_url ) );
$replies = spc_once_send( $gallery_url, array_fill( 0, 20, spc_once_gallery_form( $gallery_password ) ) );
spc_once_same( '20 people at one address with the right one all get in', 20, spc_once_sent_to( $replies, $gallery_url ) );
spc_once_same( 'and are not counted', 9, spc_once_tries( 'gallery_password' ) );

WP_CLI::log( 'Wrong logins' );
$replies = spc_once_send(
	admin_url( 'admin-ajax.php' ),
	array_fill(
		0,
		20,
		array(
			'action'   => 'sunshine_modal_login',
			'email'    => get_userdata( 1 )->user_email, // A real account, so each try takes the time a password check does.
			'password' => 'wrong',
			'security' => wp_create_nonce( 'sunshine_login' ),
		)
	)
);
spc_once_same( '20 at once: 10 are checked, 10 are turned away', array( 10, 10 ), array( spc_once_say( $replies, 'Invalid email or password' ), spc_once_say( $replies, 'Too many failed login attempts' ) ) );
spc_once_same( 'and the 10 that were checked are counted', 10, spc_once_tries( 'login' ) );

spc_once_clean_up();

WP_CLI::log( 'With a persistent object cache, where the count is kept there' );
$had_cache = wp_using_ext_object_cache( true );
$guesses   = array();
for ( $i = 1; $i <= 4; $i++ ) {
	$guesses[] = sunshine_allow_guess( 'spc_at_once', 3, MINUTE_IN_SECONDS, false );
}
spc_once_same( '3 wrong ones are allowed, the 4th is not', array( true, true, true, false ), $guesses );
spc_once_same( 'nor is a right one after that', false, sunshine_allow_guess( 'spc_at_once', 3, MINUTE_IN_SECONDS, true ) );
delete_transient( sunshine_rate_limit_key( 'spc_at_once' ) );

WP_CLI::log( 'One guess at a time (sunshine_limited_guess)' );
$ran   = 0;
$wrong = function () use ( &$ran ) {
	++$ran;
	return new WP_Error( 'wrong' );
};
$right = function () use ( &$ran ) {
	++$ran;
	return 'in';
};
$results = array();
for ( $i = 1; $i <= 4; $i++ ) {
	$results[] = sunshine_limited_guess( 'spc_at_once', 3, MINUTE_IN_SECONDS, $wrong );
}
spc_once_same( '3 wrong ones run and are counted, the 4th is turned away without running', array( 'WP_Error', 'WP_Error', 'WP_Error', false ), array_map( 'spc_once_kind', $results ) );
spc_once_same( 'only 3 ran', 3, $ran );
spc_once_same( 'a right one is turned away after that too', false, sunshine_limited_guess( 'spc_at_once', 3, MINUTE_IN_SECONDS, $right ) );
delete_transient( sunshine_rate_limit_key( 'spc_at_once' ) );
sunshine_limited_guess( 'spc_at_once', 3, MINUTE_IN_SECONDS, $wrong );
sunshine_limited_guess( 'spc_at_once', 3, MINUTE_IN_SECONDS, $right );
spc_once_same( 'a right one is not counted', 1, sunshine_get_rate_limit_attempts( 'spc_at_once' ) );
delete_transient( sunshine_rate_limit_key( 'spc_at_once' ) );
wp_using_ext_object_cache( $had_cache );

$t = $GLOBALS['spc_once_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
