<?php

/**
 * Session-based guest favorites helpers.
 */
function sunshine_get_session_favorite_ids() {
	$favorites = SPC()->session->get( 'favorites' );
	if ( ! empty( $favorites ) && is_array( $favorites ) ) {
		return array_map( 'intval', $favorites );
	}
	return array();
}

function sunshine_add_session_favorite( $image_id ) {
	$favorites = sunshine_get_session_favorite_ids();
	$image_id  = intval( $image_id );
	if ( ! in_array( $image_id, $favorites, true ) ) {
		$favorites[] = $image_id;
		SPC()->session->set( 'favorites', $favorites );
		do_action( 'sunshine_add_favorite', $image_id, null );
	}
	return count( $favorites );
}

/**
 * Whether the current visitor may keep this image as a favorite: it exists and they can access its gallery.
 *
 * @param int|SPC_Image $image Image ID or object.
 * @return bool
 */
function sunshine_can_favorite_image( $image ) {
	if ( ! is_object( $image ) ) {
		$image = sunshine_get_image( intval( $image ) );
	}
	return ! empty( $image ) && $image->exists() && $image->can_access();
}

/**
 * The current customer's favorites they can open right now, for sharing.
 * The favorites list itself shows every saved favorite, including ones from galleries that have
 * since expired or been made private.
 *
 * @return SPC_Image[]
 */
function sunshine_get_accessible_favorites() {
	return array_values( array_filter( (array) SPC()->customer->get_favorites(), 'sunshine_can_favorite_image' ) );
}

/**
 * The current customer's favorites they can buy right now, for adding to the cart.
 *
 * @return SPC_Image[]
 */
function sunshine_get_purchasable_favorites() {
	return array_values(
		array_filter(
			sunshine_get_accessible_favorites(),
			function ( $image ) {
				return $image->can_purchase();
			}
		)
	);
}

function sunshine_delete_session_favorite( $image_id ) {
	$favorites = sunshine_get_session_favorite_ids();
	$key       = array_search( intval( $image_id ), $favorites, true );
	if ( $key !== false ) {
		unset( $favorites[ $key ] );
		$favorites = array_values( $favorites );
		SPC()->session->set( 'favorites', $favorites );
		do_action( 'sunshine_delete_favorite', $image_id, null );
	}
	return count( $favorites );
}

function sunshine_has_session_favorite( $image_id ) {
	return in_array( intval( $image_id ), sunshine_get_session_favorite_ids(), true );
}

function sunshine_clear_session_favorites() {
	SPC()->session->delete( 'favorites' );
}

add_filter( 'sunshine_account_require_login_message', 'sunshine_account_require_login_message_favorites', 10, 2 );
function sunshine_account_require_login_message_favorites( $message, $vars ) {

	if ( ! empty( $vars['after'] ) && $vars['after'] == 'sunshine_add_favorite' ) {
		$message = __( 'You will need an account to remember your favorites the next time you visit', 'sunshine-photo-cart' );
	}

	return $message;

}

add_action( 'sunshine_after_login', 'sunshine_after_login_add_to_favorites' );
add_action( 'sunshine_after_signup', 'sunshine_after_login_add_to_favorites' );
function sunshine_after_login_add_to_favorites( $data = null ) {
	// Single pending favorite (from modal flow).
	$image_id = SPC()->session->get( 'add_to_favorites' );
	if ( $image_id && sunshine_can_favorite_image( $image_id ) ) {
		SPC()->customer->add_favorite( intval( $image_id ) );
		SPC()->session->delete( 'add_to_favorites' );
	}

	// Also check for pending favorite from guest choice flow.
	$pending = SPC()->session->get( 'pending_favorite' );
	if ( $pending && sunshine_can_favorite_image( $pending ) ) {
		SPC()->customer->add_favorite( intval( $pending ) );
		SPC()->session->delete( 'pending_favorite' );
	}

	// Merge all session-based guest favorites into account.
	$session_favorites = sunshine_get_session_favorite_ids();
	if ( ! empty( $session_favorites ) ) {
		foreach ( $session_favorites as $fav_id ) {
			if ( sunshine_can_favorite_image( $fav_id ) ) {
				SPC()->customer->add_favorite( $fav_id );
			}
		}
		sunshine_clear_session_favorites();
		SPC()->session->delete( 'guest_favorites_mode' );
		SPC()->notices->add( __( 'Your selections have been saved to your account', 'sunshine-photo-cart' ) );
		SPC()->log( 'Merged ' . count( $session_favorites ) . ' session favorites into account for user ' . SPC()->customer->get_id() );
	}
}

add_action( 'wp_login', 'sunshine_merge_favorites_on_wp_login', 10, 2 );
function sunshine_merge_favorites_on_wp_login( $user_login, $user ) {
	$session_favorites = sunshine_get_session_favorite_ids();
	if ( empty( $session_favorites ) ) {
		return;
	}

	// Ensure the customer object is set to the logging-in user.
	if ( empty( SPC()->customer ) || SPC()->customer->get_id() !== $user->ID ) {
		SPC()->customer = new SPC_Customer( $user->ID );
	}

	foreach ( $session_favorites as $fav_id ) {
		if ( sunshine_can_favorite_image( $fav_id ) ) {
			SPC()->customer->add_favorite( $fav_id );
		}
	}
	sunshine_clear_session_favorites();
	SPC()->session->delete( 'guest_favorites_mode' );
	SPC()->log( 'Merged ' . count( $session_favorites ) . ' session favorites on wp_login for user ' . $user->ID );
}

add_action( 'sunshine_modal_display_guest_favorites', 'sunshine_modal_display_guest_favorites' );
function sunshine_modal_display_guest_favorites() {
	if ( ! empty( $_POST['image_id'] ) && sunshine_can_favorite_image( intval( $_POST['image_id'] ) ) ) {
		SPC()->session->set( 'pending_favorite', intval( $_POST['image_id'] ) );
	}
	$result = array( 'html' => sunshine_get_template_html( 'favorites/guest-choice' ) );
	wp_send_json_success( $result );
}

add_action( 'wp_ajax_sunshine_add_to_favorites', 'sunshine_add_to_favorites' );
add_action( 'wp_ajax_nopriv_sunshine_add_to_favorites', 'sunshine_add_to_favorites' );
function sunshine_add_to_favorites() {
	sunshine_modal_check_security();

	$image_id = isset( $_POST['image_id'] ) ? intval( $_POST['image_id'] ) : 0;
	if ( ! $image_id ) {
		wp_send_json_error( __( 'Invalid image', 'sunshine-photo-cart' ) );
	}

	$image = sunshine_get_image( $image_id );
	// Taking a saved favorite off the list always works, even once its gallery has expired or gone private.
	// Adding one needs can_access() rather than can_view(), so a favorite can't be used to skip the gallery's email prompt.
	$is_saved = is_user_logged_in() ? SPC()->customer->has_favorite( $image_id ) : sunshine_has_session_favorite( $image_id );
	if ( ! $image->exists() || ( ! $is_saved && ! $image->can_access() ) ) {
		wp_send_json_error( __( 'Could not add image to favorites', 'sunshine-photo-cart' ) );
	}

	$src = wp_get_attachment_image_url( $image_id, 'sunshine-thumbnail' );

	if ( is_user_logged_in() ) {
		if ( SPC()->customer->has_favorite( $image_id ) ) {
			SPC()->customer->delete_favorite( $image_id );
			$action = 'DELETE';
			SPC()->log( $image->get_name() . ' in ' . $image->get_gallery()->get_name() . ' removed from favorites by ' . SPC()->customer->get_id() );
		} else {
			SPC()->customer->add_favorite( $image_id );
			$action = 'ADD';
			SPC()->log( $image->get_name() . ' in ' . $image->get_gallery()->get_name() . ' added to favorites by ' . SPC()->customer->get_id() );
		}
		wp_send_json_success(
			array(
				'action'   => $action,
				'count'    => SPC()->customer->get_favorite_count(),
				'image_id' => $image_id,
				'src'      => $src,
			)
		);
	}

	// Guest user.
	if ( ! SPC()->get_option( 'enable_guest_favorites' ) || ! SPC()->session->get( 'guest_favorites_mode' ) ) {
		SPC()->session->set( 'pending_favorite', $image_id );
		wp_send_json_success(
			array(
				'action'   => 'REQUIRE_GUEST_CHOICE',
				'image_id' => $image_id,
			)
		);
	}

	// Guest mode active — toggle via session.
	if ( sunshine_has_session_favorite( $image_id ) ) {
		$count  = sunshine_delete_session_favorite( $image_id );
		$action = 'DELETE';
	} else {
		$count  = sunshine_add_session_favorite( $image_id );
		$action = 'ADD';
	}
	wp_send_json_success(
		array(
			'action'   => $action,
			'count'    => $count,
			'image_id' => $image_id,
			'src'      => $src,
		)
	);
}

add_action( 'wp_ajax_nopriv_sunshine_guest_favorites_mode', 'sunshine_guest_favorites_mode' );
function sunshine_guest_favorites_mode() {
	sunshine_modal_check_security();

	if ( ! SPC()->get_option( 'enable_guest_favorites' ) ) {
		wp_send_json_error( __( 'Guest favorites are not enabled', 'sunshine-photo-cart' ) );
	}

	SPC()->session->set( 'guest_favorites_mode', 1 );

	$pending  = SPC()->session->get( 'pending_favorite' );
	$count    = 0;
	$src      = '';
	$image_id = 0;

	if ( $pending ) {
		if ( sunshine_can_favorite_image( $pending ) ) {
			$image_id = intval( $pending );
			$count    = sunshine_add_session_favorite( $image_id );
			$src      = wp_get_attachment_image_url( $image_id, 'sunshine-thumbnail' );
		}
		SPC()->session->delete( 'pending_favorite' );
	}

	wp_send_json_success(
		array(
			'action'   => 'ADD',
			'count'    => $count,
			'image_id' => $image_id,
			'src'      => $src,
		)
	);
}

// add_action( 'before_delete_post', 'sunshine_cleanup_favorites' );
function sunshine_cleanup_favorites( $post_id ) {
	global $wpdb, $post_type;
	if ( $post_type != 'sunshine-gallery' ) {
		return;
	}
	$image_ids = array();
	$args   = array(
		'post_type'   => 'attachment',
		'post_parent' => $post_id,
		'nopaging'    => true,
	);
	$images = get_posts( $args );
	foreach ( $images as $image ) {
		$image_ids[] = $image->ID;
	}
	if ( ! empty( $image_ids ) ) {
		$image_ids     = array_map( 'intval', $image_ids );
		$placeholders  = implode( ', ', array_fill( 0, count( $image_ids ), '%d' ) );
		$prepared_args = array_merge( array( 'sunshine_favorite' ), $image_ids );
		$query         = $wpdb->prepare(
			"DELETE FROM $wpdb->usermeta
			WHERE meta_key = %s
			AND meta_value IN ($placeholders)",
			$prepared_args
		);
		$wpdb->query( $query );
	}
}

add_action( 'init', 'sunshine_clear_favorites', 100 );
function sunshine_clear_favorites() {
	global $sunshine;
	if ( isset( $_GET['clear_favorites'] ) && wp_verify_nonce( $_GET['clear_favorites'], 'sunshine_clear_favorites' ) ) {
		SPC()->customer->clear_favorites();
		SPC()->notices->add( __( 'Favorites cleared', 'sunshine-photo-cart' ) );
		SPC()->log( 'Favorites cleared' );
		wp_safe_redirect( sunshine_get_page_permalink( 'favorites' ) );
		exit;
	}
}

add_filter( 'user_row_actions', 'sunshine_user_favorites_link_row', 5, 2 );
function sunshine_user_favorites_link_row( $actions, $user ) {
	if ( current_user_can( 'sunshine_manage_options', $user->ID ) && in_array( 'sunshine_customer', $user->roles ) ) {
		$actions['sunshine_customer'] = '<a href="' . admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers&customer=' . $user->ID ) . '">' . __( 'Customer Profile', 'sunshine-photo-cart' ) . '</a>';
	}
	return $actions;
}

add_action( 'show_user_profile', 'sunshine_admin_user_show_favorites' );
add_action( 'edit_user_profile', 'sunshine_admin_user_show_favorites' );
function sunshine_admin_user_show_favorites( $user ) {
	if ( current_user_can( 'manage_options' ) ) {
		$favorites = get_user_meta( $user->ID, 'sunshine_favorite' );
		if ( $favorites ) {
			echo '<h3 id="sunshine--favorites">' . esc_html__( 'Sunshine Favorites', 'sunshine-photo-cart' ) . ' (' . count( $favorites ) . ')</h3>';
			?>
				<p><a href="#sunshine--favorites-file-list" id="sunshine--favorites-file-list-link"><?php esc_html_e( 'Image File List', 'sunshine-photo-cart' ); ?></a></p>
				<div id="sunshine--favorites-file-list" style="display: none;">
				<?php
				foreach ( $favorites as $image_id ) {
					$image_file_list[ $image_id ] = get_post_meta( $image_id, 'sunshine_file_name', true );
				}
				foreach ( $image_file_list as &$file ) {
					$file = str_replace( array( '.jpg', '.JPG' ), '', $file );
				}
				?>
					<textarea rows="4" cols="50" onclick="this.focus();this.select()" readonly="readonly"><?php echo esc_textarea( join( ', ', $image_file_list ) ); ?></textarea>
					<p><?php esc_html_e( 'Copy and paste the file names above into Lightroom\'s search feature (Library filter) to quickly find and create a new collection to make processing this order easier. Make sure you are using the "Contains" (and not "Contains All") search parameter.', 'sunshine-photo-cart' ); ?></p>
				</div>
				<script>
				jQuery(document).ready(function($){
					$('#sunshine--favorites-file-list-link').on( 'click', function(){
						$('#sunshine--favorites-file-list').slideToggle();
						return false;
					});
				});
				</script>

			<?php
			echo '<ul>';
			foreach ( $favorites as $favorite ) {
				$attachment = get_post( $favorite );
				$image      = wp_get_attachment_image_src( $attachment->ID, 'sunshine-thumbnail' );
				$url        = get_permalink( $attachment->ID );
				?>
			<li style="list-style: none; float: left; margin: 0 20px 20px 0;">
				<a href="<?php echo esc_url( $url ); ?>"><img src="<?php echo esc_url( $image[0] ); ?>" height="100" alt="" /></a><br />
				<?php echo esc_html( get_the_title( $attachment->ID ) ); ?>
			</li>
				<?php
			}
			echo '</ul><br clear="all" />';
		}
	}

}


add_action( 'wp', 'sunshine_favorites_check_availability' );
function sunshine_favorites_check_availability() {
	if ( empty( SPC()->customer ) || empty( SPC()->customer->get_favorite_ids() ) || ! is_sunshine_page( 'favorites' ) ) {
		return;
	}
	$removed_items = false;
	foreach ( SPC()->customer->get_favorite_ids() as $favorite_id ) {
		$image = get_post( $favorite_id );
		if ( ! $image ) {
			SPC()->customer->delete_favorite( $favorite_id );
			$removed_items = true;
		}
	}
	if ( $removed_items ) {
		SPC()->notices->add( __( 'Images in your favorites have been removed because they are no longer available', 'sunshine-photo-cart' ) );
		wp_safe_redirect( sunshine_get_page_permalink( 'favorites' ) );
		exit;
	}
}

add_action( 'sunshine_modal_display_share_favorites', 'sunshine_modal_share_favorites' );
function sunshine_modal_share_favorites() {

	$images = sunshine_get_accessible_favorites();
	$result = array( 'html' => sunshine_get_template_html( 'favorites/share', array( 'images' => $images ) ) );
	wp_send_json_success( $result );

}

add_action( 'wp_ajax_sunshine_modal_favorites_share_process', 'sunshine_modal_favorites_share_process' );
add_action( 'wp_ajax_nopriv_sunshine_modal_favorites_share_process', 'sunshine_modal_favorites_share_process' );
function sunshine_modal_favorites_share_process() {

	sunshine_modal_check_security( 'sunshine_favorites_share' );

	$post_data = wp_unslash( $_POST );

	// There has to be something to share.
	$favorites = sunshine_get_accessible_favorites();
	if ( empty( $favorites ) ) {
		wp_send_json_error( __( 'You do not have any favorites to share', 'sunshine-photo-cart' ) );
	}

	// Custom recipients: valid email addresses only, and only a few, so this can't be used to send mail in bulk.
	if ( ! empty( $post_data['recipients'] ) && in_array( 'custom', (array) $post_data['recipients'], true ) ) {
		$emails = array_filter( array_map( 'trim', explode( ',', isset( $post_data['email'] ) ? $post_data['email'] : '' ) ) );
		$max    = apply_filters( 'sunshine_favorites_share_max_recipients', 3 );
		if ( empty( $emails ) ) {
			wp_send_json_error( __( 'Please enter at least one email address', 'sunshine-photo-cart' ) );
		}
		if ( count( $emails ) > $max ) {
			/* translators: %d is the maximum number of email addresses */
			wp_send_json_error( sprintf( _n( 'You can share your favorites with up to %d email address at a time', 'You can share your favorites with up to %d email addresses at a time', $max, 'sunshine-photo-cart' ), $max ) );
		}
		foreach ( $emails as $email ) {
			if ( ! is_email( $email ) ) {
				/* translators: %s is the email address that was entered */
				wp_send_json_error( sprintf( __( '%s is not a valid email address', 'sunshine-photo-cart' ), esc_html( $email ) ) );
			}
		}
		$post_data['email'] = implode( ',', $emails );
	}

	// Allow 3rd party validation (e.g., captcha).
	$validation_error = apply_filters( 'sunshine_favorites_share_validation', '', $post_data );
	if ( ! empty( $validation_error ) ) {
		SPC()->log( 'Favorites share blocked - validation failed: ' . $validation_error );
		wp_send_json_error( $validation_error );
	}

	// Limit how often one visitor can share.
	if ( sunshine_is_rate_limited( 'favorites_share', 5 ) ) {
		SPC()->log( 'Favorites share blocked - too many shares' );
		wp_send_json_error( __( 'You have shared your favorites too many times, please try again later', 'sunshine-photo-cart' ) );
	}
	sunshine_add_rate_limit_attempt( 'favorites_share', HOUR_IN_SECONDS );

	// Sender info only ever comes from the cleaned share form fields, never straight from the request.
	unset( $post_data['guest_name'], $post_data['guest_email'] );
	if ( ! is_user_logged_in() ) {
		$post_data['guest_name']  = ! empty( $post_data['sender_name'] ) ? sanitize_text_field( $post_data['sender_name'] ) : '';
		$post_data['guest_email'] = ! empty( $post_data['sender_email'] ) ? sanitize_email( $post_data['sender_email'] ) : '';
	}

	do_action( 'sunshine_favorites_share', $post_data );

	SPC()->log( 'Favorites shared' );

	wp_send_json_success();

}

add_action( 'sunshine_add_favorite', 'sunshine_add_favorite' );
function sunshine_add_favorite( $image_id ) {
	$favorite_count = get_post_meta( $image_id, 'favorite_count', true );
	$favorite_count++;
	update_post_meta( $image_id, 'favorite_count', $favorite_count );
}

add_action( 'sunshine_delete_favorite', 'sunshine_delete_favorite' );
function sunshine_delete_favorite( $image_id ) {
	$favorite_count = get_post_meta( $image_id, 'favorite_count', true );
	$favorite_count--;
	update_post_meta( $image_id, 'favorite_count', $favorite_count );
}

/**
 * Make a share link key for the current customer's favorites, guest or logged in.
 * The key holds the favorites as they are now and stops working after 30 days.
 *
 * @return string|false The key, or false when there is nothing to share.
 */
function sunshine_create_favorites_share_key() {
	$favorite_ids = array();
	foreach ( sunshine_get_accessible_favorites() as $image ) {
		$favorite_ids[] = $image->get_id();
	}
	if ( empty( $favorite_ids ) ) {
		return false;
	}
	$key = wp_generate_password( 20, false );
	set_transient( 'sunshine_shared_favorites_' . $key, $favorite_ids, 30 * DAY_IN_SECONDS );
	return $key;
}

/**
 * @deprecated 3.8.3 Use sunshine_create_favorites_share_key(), which works for guests and logged-in customers.
 */
function sunshine_create_guest_favorites_share_key() {
	return sunshine_create_favorites_share_key();
}

/**
 * Whether a value looks like a favorites share key: letters and numbers, never empty.
 * Keys come from wp_generate_password( 20, false ).
 *
 * @param mixed $key The value to check.
 * @return bool
 */
function sunshine_is_favorites_key( $key ) {
	return is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9]+$/', $key );
}

function sunshine_get_favorites_by_key( $key, $ids = true ) {

	// An empty key must never reach get_users(): it drops an empty meta_value and
	// would return the first customer who has any share key.
	if ( ! sunshine_is_favorites_key( $key ) ) {
		return false;
	}

	$transient_ids = get_transient( 'sunshine_shared_favorites_' . $key );
	if ( ! empty( $transient_ids ) && is_array( $transient_ids ) ) {
		if ( $ids ) {
			return array_map( 'intval', $transient_ids );
		}
		$images = array();
		foreach ( $transient_ids as $image_id ) {
			$image = sunshine_get_image( intval( $image_id ) );
			if ( $image && $image->exists() ) {
				$images[] = $image;
			}
		}
		return ! empty( $images ) ? $images : false;
	}

}
