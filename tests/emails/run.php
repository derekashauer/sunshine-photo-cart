<?php
/**
 * Email tests: template tags, theme overrides and the View invoice button.
 *
 * - Every template tag an email's settings list is filled in when the email goes out, and every
 *   tag the email fills in is listed (issue #24). The Image Comment, Order Comment and
 *   Favorites emails listed tags that always came out blank; the receipt filled tags it didn't list.
 * - An email template copied into a child theme's sunshine/email/ folder is used. Only the parent
 *   theme's copy used to be found (issue #23).
 * - The Order Status email only shows View invoice when invoices are on, like the receipt (#25).
 *
 * - The order's log only says an email was sent when wp_mail() took it (#120).
 * - A second email sent by the same request has nothing left over from the first (#98).
 *
 * Each email is sent through its real trigger. The site's mail guard stops it going out; this test
 * reads the message just before that.
 *
 * Run on a test site with a mail guard, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/emails/run.php
 *
 * Makes a gallery, a photo (no file), a comment, an order and two folders (a stand-in child theme
 * and an email template), and deletes them all at the end. Uses the newest order on the site.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_mail_t'] = array(
	'passes'   => 0,
	'failures' => 0,
	'sent'     => array(),
);
/**
 * Record one check and print it.
 *
 * @param string $what   What is checked.
 * @param bool   $ok     Whether it passed.
 * @param string $detail What was found, shown on failure.
 */
function spc_mail_check( $what, $ok, $detail = '' ) {
	if ( $ok ) {
		++$GLOBALS['spc_mail_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_mail_t']['failures'];
		WP_CLI::log( "  FAIL  $what" . ( $detail ? " ($detail)" : '' ) );
	}
}

// Read each message as it is handed to wp_mail(), then let the mail guard stop it.
add_filter(
	'pre_wp_mail',
	function ( $short_circuit, $atts ) {
		$GLOBALS['spc_mail_t']['sent'][] = $atts;
		return $short_circuit;
	},
	10,
	2
);

/**
 * The last message sent, or an empty one.
 *
 * @return array Subject and message.
 */
function spc_mail_last() {
	$sent = $GLOBALS['spc_mail_t']['sent'];
	return $sent ? end( $sent ) : array(
		'subject' => '',
		'message' => '',
	);
}

/**
 * The last message whose subject has this text. One trigger can send more than one email (the
 * order receipt also goes to the admin), so the one to check is picked by its subject.
 *
 * @param string $marker Text in the subject.
 * @return array Subject and message.
 */
function spc_mail_last_with_subject( $marker ) {
	foreach ( array_reverse( $GLOBALS['spc_mail_t']['sent'] ) as $sent ) {
		if ( false !== strpos( $sent['subject'], $marker ) ) {
			return $sent;
		}
	}
	return array(
		'subject' => '',
		'message' => '',
	);
}

/**
 * Use this setting for the rest of the run.
 *
 * @param string $key   Option name without the sunshine_ prefix.
 * @param mixed  $value Value.
 */
function spc_mail_option( $key, $value ) {
	remove_all_filters( 'pre_option_sunshine_' . $key );
	add_filter(
		'pre_option_sunshine_' . $key,
		function () use ( $value ) {
			return $value;
		}
	);
}

/**
 * Text that shows every listed tag as name=value; so a blank one stands out.
 *
 * @param array $keys Tag names.
 * @return string
 */
function spc_mail_tag_text( $keys ) {
	$text = ';';
	foreach ( $keys as $key ) {
		$text .= $key . '=[' . $key . '];';
	}
	return $text;
}

/**
 * Check one sent email: every listed tag filled, every filled tag listed.
 *
 * @param string    $label  Email name for the output.
 * @param array     $listed Tags the settings screen lists.
 * @param SPC_Email $email  The email, after sending.
 * @param string    $text   Subject or message the tags were put in.
 */
function spc_mail_check_tags( $label, $listed, $email, $text ) {
	$blank = array();
	foreach ( $listed as $key ) {
		if ( false !== strpos( $text, ';' . $key . '=;' ) || false !== strpos( $text, ';' . $key . '=[' . $key . '];' ) ) {
			$blank[] = $key;
		}
	}
	spc_mail_check( "$label: every listed tag is filled in", empty( $blank ), 'blank: ' . implode( ', ', $blank ) );
	$filled = array();
	foreach ( $email->get_search_replace() as $key => $value ) {
		if ( is_scalar( $value ) && '' !== (string) $value ) {
			$filled[] = $key;
		}
	}
	$unlisted = array_diff( $filled, $listed );
	spc_mail_check( "$label: every tag it fills in is listed", empty( $unlisted ), 'not listed: ' . implode( ', ', $unlisted ) );
}

$order_ids = get_posts(
	array(
		'post_type'      => 'sunshine-order',
		'post_status'    => 'any',
		'posts_per_page' => 1,
		'fields'         => 'ids',
	)
);
if ( ! $order_ids ) {
	WP_CLI::error( 'This site has no orders to test with.' );
}
$test_order = sunshine_get_order( $order_ids[0] );

$gallery_id = wp_insert_post(
	array(
		'post_type'   => 'sunshine-gallery',
		'post_title'  => 'SPC Email Test Gallery',
		'post_status' => 'publish',
	)
);
$image_id   = wp_insert_attachment(
	array(
		'post_title'     => 'spc-email-test-photo',
		'post_mime_type' => 'image/jpeg',
		'post_status'    => 'inherit',
	),
	'',
	$gallery_id
);
update_post_meta( $image_id, 'sunshine_file_name', 'spc-email-test-photo.jpg' );
sunshine_get_gallery( $gallery_id )->add_image_id( $image_id );

/*
 * Image Comment (Admin): the tags only go in the subject, this email has no custom message.
 */
WP_CLI::log( 'Image Comment (Admin)' );
$email  = SPC()->emails->get_email_by_id( 'image-comment' );
$listed = $email->get_search_replace_keys();
spc_mail_option( 'email_image-comment_subject', spc_mail_tag_text( $listed ) );
$comment_id = wp_insert_comment(
	array(
		'comment_post_ID'      => $image_id,
		'comment_author'       => 'Pat Tester',
		'comment_author_email' => 'pat@example.com',
		'comment_content'      => 'Love this one',
		'comment_approved'     => 1,
	)
);
do_action( 'sunshine_add_comment', get_comment( $comment_id ), sunshine_get_image( $image_id ) );
$sent = spc_mail_last();
spc_mail_check( 'the photo name is filled in', false !== strpos( $sent['subject'], ';image_name=spc-email-test-photo;' ), $sent['subject'] );
spc_mail_check( 'the gallery name is filled in', false !== strpos( $sent['subject'], ';gallery_name=SPC Email Test Gallery;' ), $sent['subject'] );
spc_mail_check_tags( 'Image Comment', $listed, $email, $sent['subject'] );

/*
 * Order Comment.
 */
WP_CLI::log( 'Order Comment' );
$email  = SPC()->emails->get_email_by_id( 'order-comment' );
$listed = $email->get_search_replace_keys();
spc_mail_option( 'email_order-comment_message', spc_mail_tag_text( $listed ) );
$order_comment = (object) array( 'comment_content' => 'Your prints shipped today' );
do_action( 'sunshine_order_add_comment', $order_comment, $test_order->get_id() );
$sent = spc_mail_last();
spc_mail_check( 'the comment is filled in', false !== strpos( $sent['message'], ';comment=Your prints shipped today;' ) );
spc_mail_check_tags( 'Order Comment', $listed, $email, $sent['message'] );
// The email adds the comment below the Message on its own. When the Message already has [comment], it
// used to show twice, the first copy run together as one paragraph (ticket #11944).
spc_mail_check( 'the comment shows once when the Message has [comment]', 1 === substr_count( $sent['message'], 'Your prints shipped today' ), substr_count( $sent['message'], 'Your prints shipped today' ) );
$two_paragraphs = (object) array( 'comment_content' => "First paragraph\n\nSecond paragraph" );
spc_mail_option( 'email_order-comment_message', "Hello,\n\n[comment]" );
do_action( 'sunshine_order_add_comment', $two_paragraphs, $test_order->get_id() );
$sent = spc_mail_last();
spc_mail_check( 'a [comment] in the Message keeps its paragraph breaks', 1 === preg_match( '#id="custom-message"[^>]*>\s*<p[^>]*>Hello,</p>\s*<p[^>]*>First paragraph</p>\s*<p[^>]*>Second paragraph</p>#', $sent['message'] ) );
spc_mail_option( 'email_order-comment_message', 'Hello,' );
do_action( 'sunshine_order_add_comment', $order_comment, $test_order->get_id() );
$sent = spc_mail_last();
spc_mail_check( 'the comment still shows once when the Message has no [comment]', 1 === substr_count( $sent['message'], 'Your prints shipped today' ), substr_count( $sent['message'], 'Your prints shipped today' ) );

/*
 * Favorites (Custom Recipient).
 */
WP_CLI::log( 'Favorites (Custom Recipient)' );
$email  = SPC()->emails->get_email_by_id( 'custom-favorites' );
$listed = $email->get_search_replace_keys();
spc_mail_option( 'email_custom-favorites_message', spc_mail_tag_text( $listed ) );
do_action(
	'sunshine_favorites_share',
	array(
		'recipients' => array( 'custom' ),
		'email'      => 'friend@example.com',
		'note'       => 'Which do you like?',
		'guest_name' => 'Pat Tester',
	)
);
$sent           = spc_mail_last();
$favorites_page = sunshine_get_page_permalink( 'favorites' );
spc_mail_check( 'the favorites link is filled in', $favorites_page && false !== strpos( $sent['message'], ';favorites_url=' . $favorites_page ), $favorites_page );
spc_mail_check_tags( 'Favorites (Custom Recipient)', $listed, $email, $sent['message'] );

/*
 * Customer Order Receipt.
 */
WP_CLI::log( 'Customer Order Receipt' );
$email  = SPC()->emails->get_email_by_id( 'customer-receipt' );
$listed = $email->get_search_replace_keys();
foreach ( array( 'receipt_link', 'invoice_url', 'invoice_link' ) as $receipt_tag ) {
	spc_mail_check( "[$receipt_tag] is listed", in_array( $receipt_tag, $listed, true ) );
}
spc_mail_option( 'email_customer-receipt_message', spc_mail_tag_text( $listed ) );
spc_mail_option( 'email_customer-receipt_subject', 'SPC-CUSTOMER-RECEIPT [order_name]' );
do_action( 'sunshine_order_notify', $test_order );
$sent = spc_mail_last_with_subject( 'SPC-CUSTOMER-RECEIPT' );
spc_mail_check( 'the receipt sent to the customer has the tag text', false !== strpos( $sent['message'], ';order_id=' ) );
spc_mail_check_tags( 'Customer Order Receipt', $listed, $email, $sent['message'] );

spc_mail_option( 'disable_invoice', 1 );
spc_mail_option( 'email_customer-receipt_message', ';invoice_url=[invoice_url];invoice_link=[invoice_link];' );
do_action( 'sunshine_order_notify', $test_order );
$sent = spc_mail_last_with_subject( 'SPC-CUSTOMER-RECEIPT' );
spc_mail_check( 'with invoices off, the invoice tags are empty', false !== strpos( $sent['message'], ';invoice_url=;invoice_link=;' ) );
remove_all_filters( 'pre_option_sunshine_disable_invoice' );

/*
 * View invoice button on the Order Status email.
 */
WP_CLI::log( 'Order Status: View invoice' );
spc_mail_option( 'disable_invoice', '' );
do_action( 'sunshine_admin_order_status_update', $test_order );
$sent = spc_mail_last();
spc_mail_check( 'with invoices on, the email has View invoice', false !== strpos( $sent['message'], 'View invoice' ) );
spc_mail_option( 'disable_invoice', 1 );
do_action( 'sunshine_admin_order_status_update', $test_order );
$sent = spc_mail_last();
spc_mail_check( 'with invoices off, the email has no View invoice', false === strpos( $sent['message'], 'View invoice' ) );
spc_mail_check( 'with invoices off, View order is still there', false !== strpos( $sent['message'], 'View order' ) );
remove_all_filters( 'pre_option_sunshine_disable_invoice' );

/*
 * Templates in a child theme.
 */
WP_CLI::log( 'Email templates in a child theme' );
$child = WP_CONTENT_DIR . '/spc-email-test-child';
wp_mkdir_p( $child . '/sunshine/email' );
file_put_contents( $child . '/sunshine/email/order-comment.php', '<p>CHILD-ORDER-COMMENT-TEMPLATE</p>' );
file_put_contents( $child . '/sunshine/email/header.php', '<div>CHILD-HEADER-TEMPLATE</div>' );
$use_child = function () use ( $child ) {
	return $child;
};
add_filter( 'stylesheet_directory', $use_child );
wp_set_template_globals();
do_action( 'sunshine_order_add_comment', $order_comment, $test_order->get_id() );
$sent = spc_mail_last();
spc_mail_check( 'the child theme\'s copy of an email is used', false !== strpos( $sent['message'], 'CHILD-ORDER-COMMENT-TEMPLATE' ) );
spc_mail_check( 'the child theme\'s copy of the header is used', false !== strpos( $sent['message'], 'CHILD-HEADER-TEMPLATE' ) );
remove_filter( 'stylesheet_directory', $use_child );
wp_set_template_globals();
do_action( 'sunshine_order_add_comment', $order_comment, $test_order->get_id() );
$sent = spc_mail_last();
spc_mail_check( 'without the child theme, Sunshine\'s own template is used again', false === strpos( $sent['message'], 'CHILD-' ) && false !== strpos( $sent['message'], 'Your prints shipped today' ) );

/*
 * The order's log when wp_mail() fails.
 */
WP_CLI::log( 'Order log when an email fails' );
$log_order_id = wp_insert_post(
	array(
		'post_type'   => 'sunshine-order',
		'post_status' => 'publish',
		'post_title'  => 'SPC Email Test Order',
	)
);
wp_set_object_terms( $log_order_id, 'new', 'sunshine-order-status' );
update_post_meta( $log_order_id, 'email', 'spc-email-test@example.com' );
$log_order = sunshine_get_order( $log_order_id );
foreach ( array( 'customer-receipt', 'admin-receipt', 'admin-payment-problem', 'order-status' ) as $email_id ) {
	spc_mail_option( 'email_' . $email_id . '_active', 1 );
	spc_mail_option( 'email_' . $email_id . '_recipients', 'spc-email-test-admin@example.com' );
}
$mail_answer = false;
$answer_mail = function () use ( &$mail_answer ) {
	return $mail_answer;
};
add_filter( 'pre_wp_mail', $answer_mail, PHP_INT_MAX );
// What one step adds to the log, oldest first.
$new_log = function ( $step ) use ( $log_order ) {
	$old = wp_list_pluck( $log_order->get_log(), 'comment_ID' );
	$step();
	$new = array();
	foreach ( $log_order->get_log() as $entry ) {
		if ( ! in_array( $entry->comment_ID, $old, true ) ) {
			$new[ (int) $entry->comment_ID ] = $entry->comment_content;
		}
	}
	ksort( $new );
	return array_values( $new );
};
$send_receipts = function () use ( $log_order ) {
	$log_order->notify( true );
};
$send_problem  = function () use ( $log_order ) {
	sunshine_order_payment_problem( $log_order, 'The amount did not match' );
};
$send_status   = function () use ( $log_order ) {
	$log_order->notify_status();
};

$log = $new_log( $send_receipts );
spc_mail_check( 'receipts that failed are logged as failed', array( 'Email failed to send: Customer Order Receipt', 'Email failed to send: Admin Order Receipt' ) === $log, wp_json_encode( $log ) );
$log = $new_log( $send_problem );
spc_mail_check( 'a payment problem email that failed is logged as failed', array( 'Email failed to send: Admin Payment Problem' ) === $log, wp_json_encode( $log ) );
$log = $new_log( $send_status );
spc_mail_check( 'a status email that failed is logged as not sent', array( 'Order status notification email was not sent' ) === $log, wp_json_encode( $log ) );

// One of two admin addresses is bad. The other one got the email, so it counts as sent.
$mail_answer = true;
$bad_address = function ( $sent, $atts ) {
	return 'spc-email-test-bad@example.com' === $atts['to'] ? false : $sent;
};
add_filter( 'pre_wp_mail', $bad_address, PHP_INT_MAX, 2 );
spc_mail_option( 'email_admin-payment-problem_recipients', 'spc-email-test-admin@example.com, spc-email-test-bad@example.com' );
$send_other_problem = function () use ( $log_order ) {
	sunshine_order_payment_problem( $log_order, 'The currency did not match' );
};
$log                = $new_log( $send_other_problem );
spc_mail_check( 'one bad address does not make it a failed email', array( 'Email sent to admin: Admin Payment Problem' ) === $log, wp_json_encode( $log ) );
$log = $new_log( $send_other_problem );
spc_mail_check( 'and the good address does not get it again', array() === $log, wp_json_encode( $log ) );
remove_filter( 'pre_wp_mail', $bad_address, PHP_INT_MAX );
spc_mail_option( 'email_admin-payment-problem_recipients', 'spc-email-test-admin@example.com' );

$log = $new_log( $send_receipts );
spc_mail_check( 'receipts that went out are logged as sent', array( 'Email sent to customer: Customer Order Receipt', 'Email sent to admin: Admin Order Receipt' ) === $log, wp_json_encode( $log ) );
$log = $new_log( $send_problem );
spc_mail_check( 'the failed payment problem email goes out on the next try', array( 'Email sent to admin: Admin Payment Problem' ) === $log, wp_json_encode( $log ) );
$log = $new_log( $send_problem );
spc_mail_check( 'and then not again', array() === $log, wp_json_encode( $log ) );
$log = $new_log( $send_status );
spc_mail_check( 'a status email that went out is logged as sent', array( 'Order status notification email sent to spc-email-test@example.com' ) === $log, wp_json_encode( $log ) );

spc_mail_option( 'email_customer-receipt_active', '' );
spc_mail_option( 'email_admin-receipt_active', '' );
$log = $new_log( $send_receipts );
spc_mail_check( 'receipts that are turned off log nothing', array() === $log, wp_json_encode( $log ) );
remove_filter( 'pre_wp_mail', $answer_mail, PHP_INT_MAX );

/*
 * Two emails in one request.
 */
WP_CLI::log( 'Two emails in one request' );
// Order Comment adds its recipient to whoever is there already. The first one is turned off.
spc_mail_option( 'email_order-comment_active', '' );
do_action( 'sunshine_order_add_comment', $order_comment, $log_order_id );
spc_mail_option( 'email_order-comment_active', 1 );
update_post_meta( $log_order_id, 'email', 'spc-email-test-second@example.com' );
$before = count( $GLOBALS['spc_mail_t']['sent'] );
do_action( 'sunshine_order_add_comment', $order_comment, $log_order_id );
$to = wp_list_pluck( array_slice( $GLOBALS['spc_mail_t']['sent'], $before ), 'to' );
spc_mail_check( 'an email that was not sent leaves no recipient for the next one', array( 'spc-email-test-second@example.com' ) === $to, wp_json_encode( $to ) );

$template_dir = WP_CONTENT_DIR . '/spc-email-test-template';
wp_mkdir_p( $template_dir );
file_put_contents( $template_dir . '/spc-two.php', '<p>ORDER-<?php echo isset( $order_text ) ? esc_html( $order_text ) : "none"; ?>-END</p>' );
$two = new class() extends SPC_Email {
	/**
	 * Set up the email.
	 */
	public function init() {
		$this->id      = 'spc-two';
		$this->subject = 'SPC-TWO default subject';
	}
	/**
	 * Always on.
	 */
	public function is_active() {
		return true;
	}
};
$two->set_template( 'spc-two', $template_dir );
$two->add_recipient( 'spc-email-test@example.com' );
$two->add_args( array( 'order_text' => 'first' ) );
$two->set_reply_to( 'spc-email-test-first@example.com' );
$two->send();
$sent = spc_mail_last();
spc_mail_check( 'the first email has its own data', false !== strpos( $sent['message'], 'ORDER-first-END' ) );
$two->add_recipient( 'spc-email-test-second@example.com' );
$two->send();
$sent = spc_mail_last();
spc_mail_check( 'the second email has none of the first one\'s data', false !== strpos( $sent['message'], 'ORDER-none-END' ), wp_strip_all_tags( $sent['message'] ) );
spc_mail_check( 'replies to the second email do not go to the first customer', false === strpos( implode( "\n", $sent['headers'] ), 'Reply-To' ), wp_json_encode( $sent['headers'] ) );
spc_mail_check( 'the second email still has the default subject and its own recipient', 'SPC-TWO default subject' === $sent['subject'] && 'spc-email-test-second@example.com' === $sent['to'] );

// Clean up.
unlink( $template_dir . '/spc-two.php' );
rmdir( $template_dir );
wp_delete_post( $log_order_id, true );
unlink( $child . '/sunshine/email/order-comment.php' );
unlink( $child . '/sunshine/email/header.php' );
rmdir( $child . '/sunshine/email' );
rmdir( $child . '/sunshine' );
rmdir( $child );
wp_delete_comment( $comment_id, true );
wp_delete_post( $image_id, true );
wp_delete_post( $gallery_id, true );

$t = $GLOBALS['spc_mail_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
