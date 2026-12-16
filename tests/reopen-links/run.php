<?php
/**
 * Reopen link tests: a private link that opens an expired gallery for one person.
 *
 * - Whoever opens a working link can see the gallery and the galleries inside it. Everyone else,
 *   and the gallery next to it, stays expired.
 * - A link for a sub-gallery gets the visitor past an expired gallery above it, but that gallery's
 *   password still has to be entered.
 * - A cancelled, ended or wrong link opens nothing.
 * - Code with no visitor session (cron, emails) still sees the gallery as expired.
 * - Only someone who can edit the gallery can make or cancel links, and only for an expired gallery.
 * - A link sent by email saves who it was for, and the customer too when the address has an account.
 *   The Gallery Reopened email is turned off during that check, so no mail is sent.
 * - The Gallery Reopened email has a default message until one is saved, with the gallery name filled in.
 *   Mail is caught before it leaves, so nothing is sent.
 *
 * The gallery pages and admin requests are real requests to this site, as a logged-out visitor.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/reopen-links/run.php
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

$GLOBALS['spc_reopen_t'] = array(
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
function spc_reopen_check( $what, $ok, $detail = '' ) {
	if ( $ok ) {
		++$GLOBALS['spc_reopen_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_reopen_t']['failures'];
		WP_CLI::log( "  FAIL  $what" . ( $detail ? " ($detail)" : '' ) );
	}
}

/**
 * Make a published gallery with one photo record (no file).
 *
 * @param string $title  Gallery name.
 * @param int    $parent Gallery above it, or 0.
 * @param int    $end    Expiration date, in the site's timestamps.
 * @return int Gallery ID.
 */
function spc_reopen_make( $title, $parent, $end ) {
	$gallery_id = wp_insert_post(
		array(
			'post_type'   => 'sunshine-gallery',
			'post_title'  => $title,
			'post_status' => 'publish',
			'post_parent' => $parent,
		)
	);
	update_post_meta( $gallery_id, 'status', 'default' );
	update_post_meta( $gallery_id, 'end_date', $end );
	$image_id = wp_insert_attachment(
		array(
			'post_title'     => 'spc-reopen-test',
			'post_mime_type' => 'image/jpeg',
			'post_status'    => 'inherit',
		),
		'',
		$gallery_id
	);
	sunshine_get_gallery( $gallery_id )->set_image_ids( array( $image_id ) );
	$GLOBALS['spc_reopen_made'][] = $gallery_id;
	return $gallery_id;
}

/**
 * Load a page as a visitor, keeping their cookies between requests like a browser.
 *
 * @param string $url  Page.
 * @param array  $jar  The visitor's cookies, updated in place.
 * @param array  $post Form fields to post, or empty for a normal visit.
 * @return array Status code, Location header and page body.
 */
function spc_reopen_visit( $url, &$jar, $post = array() ) {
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
		'code'     => (int) wp_remote_retrieve_response_code( $response ),
		'location' => (string) wp_remote_retrieve_header( $response, 'location' ),
		'body'     => (string) wp_remote_retrieve_body( $response ),
	);
}

/**
 * Does the page show the expired screen.
 *
 * @param array $page From spc_reopen_visit().
 * @return bool
 */
function spc_reopen_shows_expired( $page ) {
	return false !== strpos( $page['body'], 'sunshine--gallery--expired' );
}

/**
 * A gallery's working links, read fresh, since the admin requests change them in another process.
 *
 * @param int $gallery_id Gallery.
 * @return array
 */
function spc_reopen_links( $gallery_id ) {
	wp_cache_delete( $gallery_id, 'post_meta' );
	return sunshine_get_gallery( $gallery_id )->get_reopen_links();
}

$GLOBALS['spc_reopen_made'] = array();
$past                       = current_time( 'timestamp' ) - 2 * DAY_IN_SECONDS; // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- Matches how gallery expiration dates are saved.
$future                     = current_time( 'timestamp' ) + 2 * DAY_IN_SECONDS; // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested

$wedding    = spc_reopen_make( 'SPC Reopen Test Wedding', 0, $past );
$reception  = spc_reopen_make( 'SPC Reopen Test Reception', $wedding, $past );
$ceremony   = spc_reopen_make( 'SPC Reopen Test Ceremony', $wedding, $past );
$portraits  = spc_reopen_make( 'SPC Reopen Test Portraits', $wedding, '' );
$locked     = spc_reopen_make( 'SPC Reopen Test Locked', 0, $past );
$locked_sub = spc_reopen_make( 'SPC Reopen Test Locked Sub', $locked, $past );
$open       = spc_reopen_make( 'SPC Reopen Test Open', 0, $future );
$terms      = spc_reopen_make( 'SPC Reopen Test Terms', 0, $past );
$terms_sub  = spc_reopen_make( 'SPC Reopen Test Terms Sub', $terms, $past );
update_post_meta( $terms, 'terms', 'required' );
update_post_meta( $terms_sub, 'terms', 'not_required' );
update_post_meta( $locked, 'status', 'password' );
update_post_meta( $locked, 'password', 'spc-reopen-secret' );

wp_set_current_user( 0 );
$wedding_url = get_permalink( $wedding );

WP_CLI::log( 'Which gallery keeps it closed (customer and guest pages reopen that one)' );
$closed_by = sunshine_get_gallery( $portraits )->get_expired_gallery();
spc_reopen_check( 'a sub-gallery with no date of its own is closed by the expired gallery above it', $closed_by && $wedding === $closed_by->get_id() );
$closed_by = sunshine_get_gallery( $reception )->get_expired_gallery();
spc_reopen_check( 'a sub-gallery whose own date passed is closed by itself, not the gallery above', $closed_by && $reception === $closed_by->get_id() );
spc_reopen_check( 'a gallery whose date has not come is not closed', false === sunshine_get_gallery( $open )->get_expired_gallery() );

WP_CLI::log( 'Visitors with and without a link' );
$link = sunshine_get_gallery( $wedding )->add_reopen_link( 7, 'client@example.com' );
spc_reopen_check( 'the link ends 7 days from now', abs( time() + 7 * DAY_IN_SECONDS - $link['end'] ) < 5, (string) $link['end'] );
spc_reopen_check( 'the token is 32 letters and numbers', 1 === preg_match( '/^[A-Za-z0-9]{32}$/', $link['token'] ) );

$stranger = array();
spc_reopen_check( 'a visitor without the link sees the gallery as expired', spc_reopen_shows_expired( spc_reopen_visit( $wedding_url, $stranger ) ) );

$client = array();
$page   = spc_reopen_visit( add_query_arg( 'sunshine_reopen', $link['token'], $wedding_url ), $client );
spc_reopen_check( 'opening the link sends the visitor to the plain gallery address', 302 === $page['code'] && $wedding_url === $page['location'], $page['code'] . ' ' . $page['location'] );
spc_reopen_check( 'opening the link starts a Sunshine session', isset( $client[ SUNSHINE_SESSION_COOKIE ] ) );
$page = spc_reopen_visit( $wedding_url, $client );
spc_reopen_check( 'with the link, the gallery is open', ! spc_reopen_shows_expired( $page ) );
spc_reopen_check( 'with the link, the photos show', false !== strpos( $page['body'], 'id="sunshine--image-items"' ) );
spc_reopen_check( 'with the link, the gallery says until when', false !== strpos( $page['body'], 'This gallery is open for you until ' . wp_date( get_option( 'date_format' ), $link['end'] ) ) );
spc_reopen_check( 'with the link, a gallery inside it is open too', ! spc_reopen_shows_expired( spc_reopen_visit( get_permalink( $reception ), $client ) ) );
spc_reopen_check( 'the visitor without the link still sees it expired', spc_reopen_shows_expired( spc_reopen_visit( $wedding_url, $stranger ) ) );

// Someone who already has a session gets a new session ID when the link is accepted.
$old_session = $client[ SUNSHINE_SESSION_COOKIE ];
spc_reopen_visit( add_query_arg( 'sunshine_reopen', $link['token'], $wedding_url ), $client );
spc_reopen_check( 'accepting the link gives the visitor a new session ID', $old_session->value !== $client[ SUNSHINE_SESSION_COOKIE ]->value, $old_session->value . ' / ' . $client[ SUNSHINE_SESSION_COOKIE ]->value );
spc_reopen_check( 'with the new session ID, the gallery still opens', ! spc_reopen_shows_expired( spc_reopen_visit( $wedding_url, $client ) ) );
$old_jar = array( SUNSHINE_SESSION_COOKIE => $old_session );
spc_reopen_check( 'the old session ID no longer opens the gallery', spc_reopen_shows_expired( spc_reopen_visit( $wedding_url, $old_jar ) ) );

WP_CLI::log( 'A link for one sub-gallery' );
$sub_link = sunshine_get_gallery( $reception )->add_reopen_link( 3 );
$guest    = array();
spc_reopen_visit( add_query_arg( 'sunshine_reopen', $sub_link['token'], get_permalink( $reception ) ), $guest );
spc_reopen_check( 'the sub-gallery is open', ! spc_reopen_shows_expired( spc_reopen_visit( get_permalink( $reception ), $guest ) ) );
spc_reopen_check( 'the sub-gallery next to it stays expired', spc_reopen_shows_expired( spc_reopen_visit( get_permalink( $ceremony ), $guest ) ) );
spc_reopen_check( 'the gallery above it stays expired', spc_reopen_shows_expired( spc_reopen_visit( $wedding_url, $guest ) ) );
$page = spc_reopen_visit( get_permalink( $portraits ), $guest );
spc_reopen_check( 'a sub-gallery next to it with no date of its own stays closed', spc_reopen_shows_expired( $page ) && false === strpos( $page['body'], 'id="sunshine--image-items"' ), substr( wp_strip_all_tags( $page['body'] ), 0, 200 ) );

$locked_link = sunshine_get_gallery( $locked_sub )->add_reopen_link( 3 );
$guest       = array();
spc_reopen_visit( add_query_arg( 'sunshine_reopen', $locked_link['token'], get_permalink( $locked_sub ) ), $guest );
$page = spc_reopen_visit( get_permalink( $locked_sub ), $guest );
spc_reopen_check( 'under an expired gallery with a password, the visitor is asked for the password', ! spc_reopen_shows_expired( $page ) && false !== strpos( $page['body'], 'sunshine_gallery_password' ) );
spc_reopen_check( 'the password gallery above shows no photos yet', false === strpos( $page['body'], 'id="sunshine--image-items"' ) );
preg_match( '/name="sunshine_gallery_access" value="([^"]+)"/', $page['body'], $nonce );
$page = spc_reopen_visit(
	get_permalink( $locked_sub ),
	$guest,
	array(
		'sunshine_gallery_access'   => isset( $nonce[1] ) ? $nonce[1] : '',
		'sunshine_gallery_id'       => $locked,
		'sunshine_gallery_password' => 'spc-reopen-secret',
		'redirect_to'               => get_permalink( $locked_sub ),
	)
);
$page = spc_reopen_visit( get_permalink( $locked_sub ), $guest );
spc_reopen_check( 'after the password, the reopened sub-gallery is open', ! spc_reopen_shows_expired( $page ) && false === strpos( $page['body'], 'sunshine_gallery_password' ) );

$terms_link = sunshine_get_gallery( $terms_sub )->add_reopen_link( 3 );
$guest      = array();
spc_reopen_visit( add_query_arg( 'sunshine_reopen', $terms_link['token'], get_permalink( $terms_sub ) ), $guest );
$page = spc_reopen_visit( get_permalink( $terms_sub ), $guest );
spc_reopen_check( 'under an expired gallery with terms, the visitor is asked to agree', ! spc_reopen_shows_expired( $page ) && false !== strpos( $page['body'], 'sunshine_gallery_terms_version' ) );
preg_match( '/name="sunshine_gallery_access" value="([^"]+)"/', $page['body'], $nonce );
spc_reopen_visit(
	get_permalink( $terms_sub ),
	$guest,
	array(
		'sunshine_gallery_access'        => isset( $nonce[1] ) ? $nonce[1] : '',
		'sunshine_gallery_id'            => $terms,
		'sunshine_gallery_terms'         => '1',
		'sunshine_gallery_terms_version' => sunshine_get_gallery_terms_version(),
		'sunshine_gallery_email'         => 'spc-reopen-terms@example.com',
		'redirect_to'                    => get_permalink( $terms_sub ),
	)
);
$page = spc_reopen_visit( get_permalink( $terms_sub ), $guest );
spc_reopen_check( 'after agreeing, the reopened sub-gallery is open', ! spc_reopen_shows_expired( $page ) && false === strpos( $page['body'], 'sunshine_gallery_terms_version' ) );

WP_CLI::log( 'Links that no longer work' );
sunshine_get_gallery( $wedding )->cancel_reopen_link( $link['token'] );
spc_reopen_check( 'a cancelled link stops working for someone already using it', spc_reopen_shows_expired( spc_reopen_visit( $wedding_url, $client ) ) );

$ended = sunshine_get_gallery( $wedding )->add_reopen_link( 1 );
$guest = array();
spc_reopen_visit( add_query_arg( 'sunshine_reopen', $ended['token'], $wedding_url ), $guest );
$links             = get_post_meta( $wedding, 'reopen_links', true );
$links[0]['end']   = time() - 60;
update_post_meta( $wedding, 'reopen_links', $links );
spc_reopen_check( 'a link that ended stops working', spc_reopen_shows_expired( spc_reopen_visit( $wedding_url, $guest ) ) );
spc_reopen_check( 'an ended link is not listed', array() === sunshine_get_gallery( $wedding )->get_reopen_links() );

$guest = array();
$page  = spc_reopen_visit( add_query_arg( 'sunshine_reopen', str_repeat( 'x', 32 ), $wedding_url ), $guest );
spc_reopen_check( 'a wrong token lands on the plain address without a session', 302 === $page['code'] && ! isset( $guest[ SUNSHINE_SESSION_COOKIE ] ) );
spc_reopen_check( 'a wrong token opens nothing', spc_reopen_shows_expired( spc_reopen_visit( $wedding_url, $guest ) ) );

WP_CLI::log( 'No visitor session' );
$working = sunshine_get_gallery( $wedding )->add_reopen_link( 7 );
spc_reopen_check( 'with no session (cron, emails) the gallery is still expired', sunshine_get_gallery( $wedding )->is_expired() );
spc_reopen_check( 'and its sub-gallery too', sunshine_get_gallery( $reception )->is_expired() );

WP_CLI::log( 'Making and cancelling links in the admin' );
$admins  = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
	)
);
$admin   = $admins[0];
$expires = time() + HOUR_IN_SECONDS;
$token   = WP_Session_Tokens::get_instance( $admin->ID )->create( $expires );
$jar     = array();
foreach ( array(
	SECURE_AUTH_COOKIE => 'secure_auth',
	AUTH_COOKIE        => 'auth',
	LOGGED_IN_COOKIE   => 'logged_in',
) as $name => $scheme ) {
	$jar[ $name ] = new WP_Http_Cookie(
		array(
			'name'  => $name,
			'value' => wp_generate_auth_cookie( $admin->ID, $expires, $scheme, $token ),
		)
	);
}
$_COOKIE[ LOGGED_IN_COOKIE ] = $jar[ LOGGED_IN_COOKIE ]->value;
wp_set_current_user( $admin->ID );
$nonce = wp_create_nonce( 'sunshine_gallery_reopen' );
$ajax  = admin_url( 'admin-ajax.php' );

$page = spc_reopen_visit(
	$ajax,
	$jar,
	array(
		'action'     => 'sunshine_gallery_reopen_create',
		'security'   => 'wrong',
		'gallery_id' => $wedding,
		'length'     => '7',
	)
);
spc_reopen_check( 'a request without the right nonce is refused', 403 === $page['code'] || '-1' === $page['body'], $page['code'] . ' ' . $page['body'] );

$page = spc_reopen_visit(
	$ajax,
	$jar,
	array(
		'action'     => 'sunshine_gallery_reopen_create',
		'security'   => $nonce,
		'gallery_id' => $open,
		'length'     => '7',
	)
);
spc_reopen_check( 'a gallery that has not expired cannot get a link', false !== strpos( $page['body'], '"success":false' ) && array() === spc_reopen_links( $open ), $page['body'] );

$before = count( spc_reopen_links( $ceremony ) );
$page   = spc_reopen_visit(
	$ajax,
	$jar,
	array(
		'action'      => 'sunshine_gallery_reopen_create',
		'security'    => $nonce,
		'gallery_id'  => $ceremony,
		'length'      => 'custom',
		'custom_days' => '2',
	)
);
$made   = spc_reopen_links( $ceremony );
spc_reopen_check( 'the admin makes a 2 day link', 1 === count( $made ) - $before && abs( time() + 2 * DAY_IN_SECONDS - $made[0]['end'] ) < 30, $page['body'] );
spc_reopen_check( 'the link sent back is the gallery address with the token', ! empty( $made[0] ) && false !== strpos( $page['body'], wp_json_encode( get_permalink( $ceremony ) . '?sunshine_reopen=' . $made[0]['token'] ) ), $page['body'] );

$customer_id = wp_insert_user(
	array(
		'user_login' => 'spc-reopen-test-customer',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'spc-reopen-test-customer@example.com',
		'role'       => 'subscriber',
	)
);
$page        = spc_reopen_visit(
	$ajax,
	$jar,
	array(
		'action'     => 'sunshine_gallery_reopen_cancel',
		'security'   => $nonce,
		'gallery_id' => $ceremony,
		'token'      => $made[0]['token'],
	)
);
spc_reopen_check( 'the admin cancels the link', array() === spc_reopen_links( $ceremony ), $page['body'] );

$page = spc_reopen_visit(
	$ajax,
	$jar,
	array(
		'action'     => 'sunshine_gallery_reopen_create',
		'security'   => $nonce,
		'gallery_id' => $ceremony,
		'length'     => '7',
		'send'       => 'email',
		'email'      => 'not-an-email',
	)
);
spc_reopen_check( 'a bad email address is refused and makes no link', false !== strpos( $page['body'], '"success":false' ) && array() === spc_reopen_links( $ceremony ), $page['body'] );

// Turn the email off so these requests don't send mail. The link is still made and saved.
$email_was_on = get_option( 'sunshine_email_gallery-reopened_active' );
update_option( 'sunshine_email_gallery-reopened_active', '' );
$page = spc_reopen_visit(
	$ajax,
	$jar,
	array(
		'action'     => 'sunshine_gallery_reopen_create',
		'security'   => $nonce,
		'gallery_id' => $ceremony,
		'length'     => '7',
		'send'       => 'email',
		'email'      => 'spc-reopen-test-customer@example.com',
	)
);
$made = spc_reopen_links( $ceremony );
spc_reopen_check( 'a link sent to a customer\'s email saves the email and the customer', 1 === count( $made ) && 'spc-reopen-test-customer@example.com' === $made[0]['email'] && $customer_id === (int) $made[0]['user_id'], wp_json_encode( $made ) );
spc_reopen_check( 'the admin is told the email is turned off', false !== strpos( $page['body'], 'turned off' ), $page['body'] );

$page = spc_reopen_visit(
	$ajax,
	$jar,
	array(
		'action'     => 'sunshine_gallery_reopen_create',
		'security'   => $nonce,
		'gallery_id' => $ceremony,
		'length'     => '7',
		'send'       => 'email',
		'email'      => 'someone-else@example.com',
	)
);
$made = spc_reopen_links( $ceremony );
spc_reopen_check( 'a link sent to an address with no account saves only the email', 2 === count( $made ) && 'someone-else@example.com' === $made[1]['email'] && 0 === (int) $made[1]['user_id'], wp_json_encode( $made ) );
update_option( 'sunshine_email_gallery-reopened_active', $email_was_on );

foreach ( $made as $reopen_link ) {
	spc_reopen_visit(
		$ajax,
		$jar,
		array(
			'action'     => 'sunshine_gallery_reopen_cancel',
			'security'   => $nonce,
			'gallery_id' => $ceremony,
			'token'      => $reopen_link['token'],
		)
	);
}

// A customer who can't edit galleries.
$c_token = WP_Session_Tokens::get_instance( $customer_id )->create( $expires );
$c_jar   = array();
foreach ( array(
	SECURE_AUTH_COOKIE => 'secure_auth',
	AUTH_COOKIE        => 'auth',
	LOGGED_IN_COOKIE   => 'logged_in',
) as $name => $scheme ) {
	$c_jar[ $name ] = new WP_Http_Cookie(
		array(
			'name'  => $name,
			'value' => wp_generate_auth_cookie( $customer_id, $expires, $scheme, $c_token ),
		)
	);
}
$_COOKIE[ LOGGED_IN_COOKIE ] = $c_jar[ LOGGED_IN_COOKIE ]->value;
wp_set_current_user( $customer_id );
$page = spc_reopen_visit(
	$ajax,
	$c_jar,
	array(
		'action'     => 'sunshine_gallery_reopen_create',
		'security'   => wp_create_nonce( 'sunshine_gallery_reopen' ),
		'gallery_id' => $ceremony,
		'length'     => '7',
	)
);
spc_reopen_check( 'a customer cannot make a link', array() === spc_reopen_links( $ceremony ) && false !== strpos( $page['body'], '"success":false' ), $page['body'] );

WP_CLI::log( 'The Gallery Reopened email' );
// Mail is caught here before it leaves, so nothing is sent.
$GLOBALS['spc_reopen_mail'] = array();
add_filter(
	'pre_wp_mail',
	function ( $mail_return, $atts ) {
		$GLOBALS['spc_reopen_mail'][] = $atts;
		return true;
	},
	PHP_INT_MAX,
	2
);
$message_option = 'sunshine_email_gallery-reopened_message';
$message_was    = get_option( $message_option, null );
$reopen_email   = SPC()->emails->get_email_by_id( 'gallery-reopened' );
$test_link      = array(
	'token' => 'spcreopentesttoken',
	'end'   => time() + DAY_IN_SECONDS,
);

delete_option( $message_option );
$fields = $reopen_email->default_options( array() );
spc_reopen_check( 'never saved: the settings box shows the default message', 'Good news! [gallery_name] has been reopened just for you, so you can take another look and order any photos you\'d like.' === $fields['1300']['default'] );
$reopen_email->trigger( sunshine_get_gallery( $ceremony ), $test_link, 'spc-reopen-test@example.com' );
$sent = end( $GLOBALS['spc_reopen_mail'] );
spc_reopen_check( 'never saved: the email has the default message with the real gallery name', false !== strpos( $sent['message'], 'Good news! SPC Reopen Test Ceremony has been reopened just for you' ) );
spc_reopen_check( 'the email still has the end date line and the link', false !== strpos( $sent['message'], 'Use this link each time you visit.' ) && false !== strpos( $sent['message'], '?sunshine_reopen=spcreopentesttoken' ) );

update_option( $message_option, 'Your photos from [gallery_name] are back for a short time.' );
$reopen_email->trigger( sunshine_get_gallery( $ceremony ), $test_link, 'spc-reopen-test@example.com' );
$sent = end( $GLOBALS['spc_reopen_mail'] );
spc_reopen_check( 'a saved message is used in place of the default', false !== strpos( $sent['message'], 'Your photos from SPC Reopen Test Ceremony are back for a short time.' ) && false === strpos( $sent['message'], 'Good news!' ) );
spc_reopen_check( 'with a saved message, the end date line and the link are still there', false !== strpos( $sent['message'], 'Use this link each time you visit.' ) && false !== strpos( $sent['message'], '?sunshine_reopen=spcreopentesttoken' ) );

update_option( $message_option, 'Open it here: [gallery_url] until [end_date].' );
$reopen_email->trigger( sunshine_get_gallery( $ceremony ), $test_link, 'spc-reopen-test@example.com' );
$sent = end( $GLOBALS['spc_reopen_mail'] );
spc_reopen_check( 'the [gallery_url] and [end_date] tags are filled in', false !== strpos( $sent['message'], 'Open it here: ' . get_permalink( $ceremony ) . '?sunshine_reopen=spcreopentesttoken until ' . wp_date( get_option( 'date_format' ), $test_link['end'] ) ), $sent['message'] );
$fields = $reopen_email->default_options( array() );
spc_reopen_check( 'the settings screen lists [gallery_url] as a template tag', false !== strpos( $fields['1000']['description'], '[gallery_url]' ) );

if ( null === $message_was ) {
	delete_option( $message_option );
} else {
	update_option( $message_option, $message_was );
}

$with_default = array();
foreach ( SPC()->emails->get_emails() as $email_id => $other_email ) {
	$other_fields = $other_email->default_options( array() );
	if ( '' !== $other_fields['1300']['default'] ) {
		$with_default[] = $email_id;
	}
}
spc_reopen_check( 'no other email has a default message', array( 'gallery-reopened' ) === $with_default, implode( ', ', $with_default ) );

// Clean up.
wp_set_current_user( $admin->ID );
foreach ( array_reverse( $GLOBALS['spc_reopen_made'] ) as $gallery_id ) {
	foreach ( sunshine_get_gallery( $gallery_id )->get_image_ids() as $image_id ) {
		wp_delete_attachment( $image_id, true );
	}
	wp_delete_post( $gallery_id, true );
}
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $customer_id );

WP_CLI::log( sprintf( '%d passed, %d failed', $GLOBALS['spc_reopen_t']['passes'], $GLOBALS['spc_reopen_t']['failures'] ) );
if ( $GLOBALS['spc_reopen_t']['failures'] ) {
	WP_CLI::halt( 1 );
}
