<?php
add_action( 'sunshine_modal_display_comments', 'sunshine_modal_display_comments' );
function sunshine_modal_display_comments() {

	if ( empty( $_POST['imageId'] ) ) {
		wp_send_json_error( __( 'No image ID provided', 'sunshine-photo-cart' ) );
	}

	$image = sunshine_get_image( intval( $_POST['imageId'] ) );
	if ( empty( $image->get_id() ) ) {
		wp_send_json_error( __( 'Not a valid image ID', 'sunshine-photo-cart' ) );
	}

	// Verify user has access to the image's gallery.
	if ( ! $image->can_access() ) {
		wp_send_json_error( array( 'reason' => __( 'Access denied', 'sunshine-photo-cart' ) ) );
	}

	$comments = $image->get_comments();
	$result   = array(
		'html' => sunshine_get_template_html(
			'image/comments',
			array(
				'image'    => $image,
				'comments' => $comments,
			)
		),
	);

	wp_send_json_success( $result );

}

add_action( 'wp_ajax_nopriv_sunshine_modal_add_comment', 'sunshine_modal_add_comment' );
add_action( 'wp_ajax_sunshine_modal_add_comment', 'sunshine_modal_add_comment' );
function sunshine_modal_add_comment() {

	if ( empty( $_POST['security'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['security'] ) ), 'sunshine_image_comment_nonce' ) ) {
		SPC()->log( 'Add comment failed nonce' );
		wp_send_json_error( __( 'Invalid comment submission - failed security check', 'sunshine-photo-cart' ) );
	}

	if ( empty( $_POST['image_id'] ) || empty( $_POST['content'] ) ) {
		SPC()->log( 'Add comment failed: No image ID or comment content' );
		wp_send_json_error( __( 'Invalid comment submission - no image ID or content', 'sunshine-photo-cart' ) );
	}

	$image_id = intval( $_POST['image_id'] );
	$image = sunshine_get_image( $image_id );
	if ( empty( $image ) || empty( $image->get_id() ) ) {
		SPC()->log( 'Add comment failed: No image found' );
		wp_send_json_error( __( 'Invalid comment submission - no image found', 'sunshine-photo-cart' ) );
	}

	if ( ! $image->allow_comments() ) {
		SPC()->log( 'Add comment failed: Attempt on image within gallery that does not allow comments' );
		wp_send_json_error( __( 'Invalid comment submission - comments not allowed', 'sunshine-photo-cart' ) );
	}

	// Verify user has access to the image's gallery, same as viewing comments.
	if ( ! $image->can_access() ) {
		SPC()->log( 'Add comment failed: No access to gallery' );
		wp_send_json_error( __( 'Access denied', 'sunshine-photo-cart' ) );
	}

	$content = sanitize_textarea_field( $_POST['content'] );

	$args = array(
		'comment_post_ID'    => intval( $image_id ),
		'comment_approved'   => ( $image->comments_require_approval() ) ? 0 : 1,
		'comment_content'    => $content,
		'comment_author_IP'  => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( $_SERVER['REMOTE_ADDR'] ) : '',
		'comment_agent'      => isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( $_SERVER['HTTP_USER_AGENT'] ), 0, 254 ) : '',
		'comment_author_url' => '',
		'comment_parent'     => 0,
		'comment_type'       => 'comment',
		'comment_date'       => current_time( 'mysql' ),
		'comment_date_gmt'   => current_time( 'mysql', 1 ),
		'user_id'            => 0,
	);

	if ( is_user_logged_in() ) {
		// Slashed like the rest of $args, which comes from the request.
		$args['comment_author']       = wp_slash( SPC()->customer->get_name() );
		$args['comment_author_email'] = wp_slash( SPC()->customer->get_email() );
		$args['user_id']              = SPC()->customer->get_id();
	} else {
		$name  = isset( $_POST['name'] ) ? sanitize_text_field( $_POST['name'] ) : '';
		$email = isset( $_POST['email'] ) ? sanitize_email( $_POST['email'] ) : '';
		if ( '' === $name ) {
			SPC()->log( 'Add comment failed: No name' );
			wp_send_json_error( __( 'Please enter your name', 'sunshine-photo-cart' ) );
		}
		if ( ! is_email( $email ) ) {
			SPC()->log( 'Add comment failed: Not valid email address' );
			wp_send_json_error( __( 'Invalid comment submission - invalid email address', 'sunshine-photo-cart' ) );
		}
		$args['comment_author']       = $name;
		$args['comment_author_email'] = $email;
		// Not tied to an account even when the email matches one: anyone can type any email here.
	}

	$too_long = wp_check_comment_data_max_lengths( wp_unslash( $args ) );
	if ( is_wp_error( $too_long ) ) {
		SPC()->log( 'Add comment failed: ' . $too_long->get_error_code() );
		wp_send_json_error( wp_strip_all_tags( $too_long->get_error_message() ) );
	}

	// A brake on one visitor sending comment after comment, without blocking quick notes on several photos.
	if ( sunshine_is_rate_limited( 'image_comment', 50 ) ) {
		SPC()->log( 'Add comment failed: Too many comments' );
		wp_send_json_error( __( 'You have posted a lot of comments, please try again later', 'sunshine-photo-cart' ) );
	}
	// Counted before the spam checks, so refused and spam comments count too.
	sunshine_add_rate_limit_attempt( 'image_comment', HOUR_IN_SECONDS );

	// Akismet checks the comment here, the same as it does for WordPress's comment form. Not every
	// preprocess_comment callback: captcha plugins there expect their own field and stop the request.
	if ( is_callable( array( 'Akismet', 'auto_check_comment' ) ) ) {
		$args = array_merge( (array) Akismet::auto_check_comment( $args ), array_intersect_key( $args, array_flip( array( 'comment_post_ID', 'comment_approved', 'user_id' ) ) ) );
	}

	// WordPress's own checks: the same comment twice, disallowed and moderation words, and
	// Akismet's answer. Not its "posting too quickly" check, which matches everyone behind one
	// network address. The gallery's "require approval" setting is used in place of WordPress's
	// site-wide approval rules.
	add_filter( 'pre_option_comment_moderation', '__return_zero' );
	add_filter( 'pre_option_comment_previously_approved', '__return_zero' );
	remove_action( 'check_comment_flood', 'check_comment_flood_db' );
	$allowed = wp_allow_comment( $args, true );
	add_action( 'check_comment_flood', 'check_comment_flood_db', 10, 4 );
	remove_filter( 'pre_option_comment_moderation', '__return_zero' );
	remove_filter( 'pre_option_comment_previously_approved', '__return_zero' );
	if ( is_wp_error( $allowed ) ) {
		SPC()->log( 'Add comment failed: ' . $allowed->get_error_code() );
		wp_send_json_error( wp_strip_all_tags( $allowed->get_error_message() ) );
	}
	if ( 'spam' === $allowed || 'trash' === $allowed ) {
		// Kept as spam or trash so it can be reviewed in Comments, but not shown or emailed.
		$args['comment_approved'] = $allowed;
		wp_insert_comment( $args );
		SPC()->log( 'Add comment held: marked ' . $allowed );
		wp_send_json_error( __( 'Your comment could not be posted', 'sunshine-photo-cart' ) );
	}
	if ( empty( $allowed ) ) {
		$args['comment_approved'] = 0; // Held by a moderation word.
	}

	$comment_id = wp_insert_comment( $args );
	if ( $comment_id ) {
		$comment = get_comment( $comment_id );
		$result  = array(
			'html'  => sunshine_get_template_html(
				'image/comment',
				array(
					'image'   => $image,
					'comment' => $comment,
				)
			),
			'count' => $image->get_comment_count(),
		);

		do_action( 'sunshine_add_comment', $comment, $image );

		wp_send_json_success( $result );
	}

	SPC()->log( 'Add comment failed: Not added to database' );
	wp_send_json_error( __( 'Invalid comment submission - unknown reason', 'sunshine-photo-cart' ) );

}
