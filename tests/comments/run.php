<?php
/**
 * Photo comment tests: comments only get in through the gallery's comment box, and the box turns
 * away spam, repeats and bad requests.
 *
 * - An old workaround gave any visitor permission to read private posts when the request had a
 *   comment field pointing at a photo in a private gallery. A logged-out POST to
 *   /wp-json/wp/v2/posts?status=private then returned every private post (CVE-2026-142461).
 * - WordPress's own comment form (wp-comments-post.php) and REST API (/wp/v2/comments) were open
 *   on gallery photos, so they skipped the comment box's gallery access check and approval
 *   setting. A logged-out visitor could comment on a photo in a private gallery.
 * - The comment box saved comments without WordPress's duplicate, "too quickly" and disallowed
 *   word checks or Akismet, had no limit on how many one visitor could post, let guests leave the
 *   name empty, and logged PHP warnings when fields were missing.
 *
 * The comment form, private posts and comment box checks are real requests to this site. The REST
 * comment check runs the REST API inside this process as a customer.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/comments/run.php
 * Set SPC_TEST_ERROR_LOG to the web server's PHP error log if it isn't wp-content/debug.log.
 *
 * Makes two galleries with one photo record each (no files), one private post and one customer,
 * and deletes them at the end. A comment saved through the box sends the usual new-comment
 * email, so block mail on the test site first.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_com_t'] = array(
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
function spc_com_check( $what, $ok, $detail = '' ) {
	if ( $ok ) {
		++$GLOBALS['spc_com_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_com_t']['failures'];
		WP_CLI::log( "  FAIL  $what" . ( $detail ? " ($detail)" : '' ) );
	}
}

/**
 * Make a gallery with one photo record in it (no file).
 *
 * @param string $title       Gallery name.
 * @param string $post_status WordPress post status of the gallery.
 * @return array Gallery ID and photo ID.
 */
function spc_com_make( $title, $post_status ) {
	$gallery_id = wp_insert_post(
		array(
			'post_type'   => 'sunshine-gallery',
			'post_title'  => $title,
			'post_status' => $post_status,
		)
	);
	$image_id   = wp_insert_attachment(
		array(
			'post_title'     => 'spc-comment-test',
			'post_mime_type' => 'image/jpeg',
			'post_status'    => 'inherit',
		),
		'',
		$gallery_id
	);
	sunshine_get_gallery( $gallery_id )->set_image_ids( array( $image_id ) );
	update_post_meta( $gallery_id, 'image_comments', 1 );
	return array( $gallery_id, $image_id );
}

/**
 * Comments saved on a photo.
 *
 * @param int $image_id Photo.
 * @return int
 */
function spc_com_count( $image_id ) {
	wp_cache_set_comments_last_changed(); // Comments added by a web request don't clear this process's cache.
	return (int) get_comments(
		array(
			'post_id' => $image_id,
			'count'   => true,
			'status'  => 'all',
		)
	);
}

wp_set_current_user( 0 );
$run = wp_generate_password( 8, false );

WP_CLI::log( 'Private posts stay private' );
list( $old_gallery_id, $old_image_id ) = spc_com_make( 'SPC Comment Test Old Private Gallery', 'private' );
$secret  = 'spc-secret-' . $run;
$post_id = wp_insert_post(
	array(
		'post_title'   => 'SPC Comment Test Private Post',
		'post_content' => $secret,
		'post_status'  => 'private',
	)
);
// The request from the report: a POST the REST API treats as GET, with comment fields in the body.
$response = wp_remote_post(
	rest_url( 'wp/v2/posts?status=private&_method=GET' ),
	array(
		'sslverify' => false,
		'timeout'   => 30,
		'body'      => array(
			'comment'         => 1,
			'comment_post_ID' => $old_image_id,
		),
	)
);
spc_com_check( 'a logged-out visitor cannot list private posts by adding comment fields', false === strpos( wp_remote_retrieve_body( $response ), $secret ), wp_remote_retrieve_response_code( $response ) );

WP_CLI::log( 'Comments on a private gallery\'s photos' );
list( $gallery_id, $image_id ) = spc_com_make( 'SPC Comment Test Private Gallery', 'publish' );
$customer_id = wp_insert_user(
	array(
		'user_login' => 'spc-comment-test-' . $run,
		'user_email' => 'spc-comment-test-' . $run . '@example.com',
		'user_pass'  => wp_generate_password(),
		'role'       => 'sunshine_customer',
	)
);
update_post_meta( $gallery_id, 'status', 'private' );
update_post_meta( $gallery_id, 'private_users', array( $customer_id + 1000000 ) ); // Someone else.

spc_com_check( 'WordPress treats comments on a gallery photo as closed', ! comments_open( $image_id ) );

$response = wp_remote_post(
	site_url( 'wp-comments-post.php' ),
	array(
		'sslverify'   => false,
		'timeout'     => 30,
		'redirection' => 0,
		'body'        => array(
			'comment_post_ID' => $image_id,
			'author'          => 'SPC Test',
			'email'           => 'spc-test@example.com',
			'comment'         => 'Through the WordPress form ' . $run,
		),
	)
);
spc_com_check( 'the WordPress comment form refuses a logged-out comment on a private gallery photo', 0 === spc_com_count( $image_id ), wp_remote_retrieve_response_code( $response ) );

wp_set_current_user( $customer_id );
$request = new WP_REST_Request( 'POST', '/wp/v2/comments' );
$request->set_body_params(
	array(
		'post'    => $image_id,
		'content' => 'Through the REST API ' . $run,
	)
);
try {
	$rest = wp_json_encode( rest_do_request( $request )->get_data() );
} catch ( Throwable $e ) {
	$rest = $e->getMessage(); // Building the reply can fail outside a web request, after the comment is saved.
}
wp_set_current_user( 0 );
spc_com_check( 'the REST API refuses a comment from a customer not on the gallery\'s list', 0 === spc_com_count( $image_id ), $rest );

/**
 * Post through the gallery's comment box as a logged-out visitor.
 *
 * @param int    $image_id Photo.
 * @param string $content  Comment.
 * @param array  $change   Fields to change; a null value leaves the field out.
 * @return array|null The reply.
 */
function spc_com_box( $image_id, $content, $change = array() ) {
	$body = array_merge(
		array(
			'action'   => 'sunshine_modal_add_comment',
			'security' => wp_create_nonce( 'sunshine_image_comment_nonce' ),
			'image_id' => $image_id,
			'content'  => $content,
			'name'     => 'SPC Test',
			'email'    => 'spc-test@example.com',
		),
		$change
	);
	$response = wp_remote_post(
		admin_url( 'admin-ajax.php' ),
		array(
			'sslverify' => false,
			'timeout'   => 30,
			'body'      => array_filter(
				$body,
				function ( $value ) {
					return null !== $value;
				}
			),
		)
	);
	return json_decode( wp_remote_retrieve_body( $response ), true );
}

/**
 * The newest comment on a photo, read fresh.
 *
 * @param int $image_id Photo.
 * @return WP_Comment[] Empty, or the one comment.
 */
function spc_com_newest( $image_id ) {
	wp_cache_set_comments_last_changed();
	return get_comments(
		array(
			'post_id' => $image_id,
			'status'  => 'all',
			'number'  => 1,
			'orderby' => 'comment_ID',
		)
	);
}

/**
 * The web server's PHP error log: SPC_TEST_ERROR_LOG when set (on Cove, ~/Cove/Logs/errors.log),
 * otherwise wp-content/debug.log.
 *
 * @return string
 */
function spc_com_log() {
	return getenv( 'SPC_TEST_ERROR_LOG' ) ? getenv( 'SPC_TEST_ERROR_LOG' ) : WP_CONTENT_DIR . '/debug.log';
}

/**
 * PHP warnings from the comment code added to the debug log since $since bytes.
 *
 * @param int $since Log size before.
 * @return string
 */
function spc_com_warnings( $since ) {
	$log = spc_com_log();
	clearstatcache();
	if ( ! file_exists( $log ) || filesize( $log ) <= $since ) {
		return '';
	}
	$new = file_get_contents( $log, false, null, $since ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	preg_match_all( '/^.*PHP (Warning|Notice|Deprecated).*comments?\.php.*$/m', $new, $found );
	return implode( "\n", $found[0] );
}

$before = spc_com_count( $image_id );
$reply  = spc_com_box( $image_id, 'Box on private ' . $run );
spc_com_check( 'the comment box refuses a logged-out visitor on a private gallery', empty( $reply['success'] ) && $before === spc_com_count( $image_id ), wp_json_encode( $reply ) );

WP_CLI::log( 'The comment box still works' );
delete_post_meta( $gallery_id, 'status' );
$before = spc_com_count( $image_id );
$reply  = spc_com_box( $image_id, 'Box on public ' . $run );
spc_com_check( 'a logged-out visitor can comment through the box on a public gallery', ! empty( $reply['success'] ) && $before + 1 === spc_com_count( $image_id ), wp_json_encode( $reply ) );

WP_CLI::log( 'The comment box turns away spam, repeats and bad requests' );
$before = spc_com_count( $image_id );
$reply  = spc_com_box( $image_id, 'Box on public ' . $run );
spc_com_check( 'the same comment twice is refused', empty( $reply['success'] ) && $before === spc_com_count( $image_id ), wp_json_encode( $reply ) );

$reply = spc_com_box( $image_id, 'Second comment right away ' . $run );
spc_com_check( 'a different comment seconds later goes through (quick notes on several photos)', ! empty( $reply['success'] ) && $before + 1 === spc_com_count( $image_id ), wp_json_encode( $reply ) );

// Same visitor key the site uses: the address the comment was saved with.
$newest                 = spc_com_newest( $image_id );
$_SERVER['REMOTE_ADDR'] = $newest ? $newest[0]->comment_author_IP : '';
set_transient( sunshine_rate_limit_key( 'image_comment' ), 50, HOUR_IN_SECONDS );
$before = spc_com_count( $image_id );
$reply  = spc_com_box( $image_id, 'Over the limit ' . $run );
delete_transient( sunshine_rate_limit_key( 'image_comment' ) );
spc_com_check( 'a visitor who has posted 50 comments in the hour is refused', empty( $reply['success'] ) && $before === spc_com_count( $image_id ), wp_json_encode( $reply ) );

$disallowed = get_option( 'disallowed_keys' );
update_option( 'disallowed_keys', 'spc-blocked-word-' . $run );
$approved = get_comments(
	array(
		'post_id' => $image_id,
		'count'   => true,
		'status'  => 'approve',
	)
);
$attempts = (int) get_transient( sunshine_rate_limit_key( 'image_comment' ) );
$reply    = spc_com_box( $image_id, 'Has spc-blocked-word-' . $run );
wp_cache_delete( '_transient_' . sunshine_rate_limit_key( 'image_comment' ), 'options' ); // Set by the web request.
wp_cache_delete( '_transient_timeout_' . sunshine_rate_limit_key( 'image_comment' ), 'options' );
wp_cache_delete( 'notoptions', 'options' );
$counted  = (int) get_transient( sunshine_rate_limit_key( 'image_comment' ) ) === $attempts + 1;
update_option( 'disallowed_keys', $disallowed );
wp_cache_set_comments_last_changed();
spc_com_check(
	'a comment with a word from Settings > Discussion > Disallowed Comment Keys is not shown',
	empty( $reply['success'] ) && $approved === get_comments(
		array(
			'post_id' => $image_id,
			'count'   => true,
			'status'  => 'approve',
		)
	),
	wp_json_encode( $reply )
);
spc_com_check( 'a refused comment still counts toward the hourly limit', $counted );

$moderation = get_option( 'moderation_keys' );
update_option( 'moderation_keys', 'spc-hold-word-' . $run );
$reply  = spc_com_box( $image_id, 'Has spc-hold-word-' . $run );
$newest = spc_com_newest( $image_id );
update_option( 'moderation_keys', $moderation );
spc_com_check( 'a comment with a word from Settings > Discussion > Comment Moderation waits for approval', ! empty( $reply['success'] ) && $newest && '0' === $newest[0]->comment_approved, wp_json_encode( $reply ) );

clearstatcache();
$log_size = file_exists( spc_com_log() ) ? filesize( spc_com_log() ) : 0;
$before   = spc_com_count( $image_id );
$reply    = spc_com_box( $image_id, 'No name ' . $run, array( 'name' => '' ) );
spc_com_check( 'a guest comment with no name is refused', empty( $reply['success'] ) && $before === spc_com_count( $image_id ), wp_json_encode( $reply ) );
$reply = spc_com_box( $image_id, 'Name left out ' . $run, array( 'name' => null, 'email' => null ) );
spc_com_check( 'a guest comment without name and email fields is refused', empty( $reply['success'] ) && $before === spc_com_count( $image_id ), wp_json_encode( $reply ) );
$reply = spc_com_box( $image_id, 'No nonce ' . $run, array( 'security' => null ) );
spc_com_check( 'a request without the security field is refused', empty( $reply['success'] ) && $before === spc_com_count( $image_id ), wp_json_encode( $reply ) );
$reply = spc_com_box( 999999999, 'Bad photo ' . $run );
spc_com_check( 'a photo that does not exist is refused', empty( $reply['success'] ) && ! get_comments( array( 'post_id' => 999999999, 'count' => true, 'status' => 'all' ) ), wp_json_encode( $reply ) );
$warnings = spc_com_warnings( $log_size );
spc_com_check( 'bad requests leave no PHP warnings in the debug log', '' === $warnings, $warnings );

$reply = spc_com_box( $image_id, 'After an hour ' . $run );
spc_com_check( 'a new comment later still goes through', ! empty( $reply['success'] ) && $before + 1 === spc_com_count( $image_id ), wp_json_encode( $reply ) );
$newest = spc_com_newest( $image_id );
// WordPress's own approval rules (like "comment author must have a previously approved comment") don't apply.
spc_com_check( 'with approval off in the gallery, it is shown right away', $newest && '1' === $newest[0]->comment_approved, $newest ? $newest[0]->comment_approved : 'none' );

update_post_meta( $gallery_id, 'image_comments_approval', 1 );
$reply  = spc_com_box( $image_id, 'Needs approval ' . $run );
$newest = spc_com_newest( $image_id );
spc_com_check( 'with approval on in the gallery, it waits for approval', ! empty( $reply['success'] ) && $newest && '0' === $newest[0]->comment_approved, wp_json_encode( $reply ) );

// Clean up.
delete_transient( sunshine_rate_limit_key( 'image_comment' ) ); // This run's attempts, so later runs start under the limit.
foreach ( get_comments(
	array(
		'post_id' => $image_id,
		'status'  => 'all',
		'fields'  => 'ids',
	)
) as $comment_id ) {
	wp_delete_comment( $comment_id, true );
}
wp_delete_attachment( $image_id, true );
wp_delete_attachment( $old_image_id, true );
wp_delete_post( $gallery_id, true );
wp_delete_post( $old_gallery_id, true );
wp_delete_post( $post_id, true );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $customer_id );

$t = $GLOBALS['spc_com_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
