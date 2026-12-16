<?php
class SPC_Gallery extends Sunshine_Data {

	protected $post_type = 'sunshine-gallery';
	protected $name;
	private $parent_gallery_id;

	// Galleries read meta per-key on demand. Loading and unserializing every meta
	// row up front costs megabytes per gallery on large sites (the `images` array
	// and add-on meta), and listing pages construct many galleries at once.
	protected $lazy_meta = true;

	public function __construct( $object ) {

		if ( is_numeric( $object ) && $object > 0 ) {
			$object = get_post( $object );
			if ( empty( $object ) || $object->post_type != $this->post_type ) {
				return false;
			}
		} elseif ( is_object( $object ) ) {
			if ( empty( $object->post_type ) || $object->post_type != $this->post_type ) {
				return false;
			}
		}

		if ( ! empty( $object->ID ) ) {
			$this->id                = $object->ID;
			$this->data              = $object;
			$this->name              = $this->data->post_title;
			$this->parent_gallery_id = $this->data->post_parent;
		}

	}

	public function get_content() {
		return $this->data->post_content;
	}

	public function get_parent_gallery_id() {
		return $this->parent_gallery_id;
	}

	public function get_image_directory() {
		return $this->get_meta_value( 'images_directory' );
	}

	// $allow_children: a purchase of the whole gallery (not one photo) is fine when the photos are all in sub-galleries.
	// Only direct sub-galleries count, the same ones a whole-gallery download includes.
	public function can_purchase( $already_unlocked = false, $allow_children = false ) {
		$has_images = $this->has_images();
		if ( ! $has_images && $allow_children && $this->has_children_galleries() ) {
			foreach ( $this->get_children_galleries() as $child_gallery ) {
				if ( $child_gallery->has_images() ) {
					$has_images = true;
					break;
				}
			}
		}
		if ( $this->products_disabled() || $this->is_expired() || SPC()->get_option( 'proofing' ) || ! $has_images || ! $this->can_access( false, $already_unlocked ) ) {
			return false;
		}
		return true;
	}

	// Can the user even view or see that this gallery exists.
	public function can_view( $parent = false ) {

		if ( current_user_can( 'sunshine_manage_options' ) ) {
			return true;
		}

		if ( $this->get_status() == 'private' ) {
			if ( ! is_user_logged_in() ) {
				return false;
			}
			$allowed_users = $this->get_private_users( $parent );
			if ( empty( $allowed_users ) || ! is_array( $allowed_users ) || ! in_array( get_current_user_id(), $allowed_users ) ) {
				return false;
			}
		}

		return true;

	}

	// Just because they can view it does not mean they can access or see the images in it.
	public function can_access( $parent = false, $already_unlocked = false ) {

		if ( $this->get_data_value( 'post_status' ) != 'publish' ) {
			return false;
		}

		if ( ! $this->is_unlocked( $parent, $already_unlocked ) ) {
			return false;
		}

		// A sub-gallery is only as open as every gallery above it.
		if ( $this->get_locked_ancestor( $already_unlocked ) ) {
			return false;
		}

		return true;

	}

	// This gallery's own access settings, without looking at the galleries above it.
	// $ignore_expiration: leave out the expiration date, for a sub-gallery reopened with its own link.
	public function is_unlocked( $parent = false, $already_unlocked = false, $ignore_expiration = false ) {

		if ( ! $this->can_view( $parent ) ) {
			return false;
		}

		// $already_unlocked: the visitor got past this gallery's password or email prompt before, for example
		// to favorite a photo in it. Both are remembered only in the browser, so a new login would ask again.
		if ( ! $already_unlocked && $this->password_required( $parent ) ) {
			return false;
		}

		if ( ! $already_unlocked && $this->email_required() ) {
			return false;
		}

		if ( $this->terms_required() ) {
			return false;
		}

		if ( ! $ignore_expiration && $this->is_expired() ) {
			return false;
		}

		if ( $this->get_access_type() == 'account' && ! is_user_logged_in() ) {
			return false;
		}

		return true;

	}

	// The nearest gallery above this one that the current visitor has not unlocked, or false.
	public function get_locked_ancestor( $already_unlocked = false ) {
		$ancestors = get_ancestors( $this->get_id(), 'sunshine-gallery', 'post_type' );
		foreach ( $ancestors as $ancestor_id ) {
			$ancestor = sunshine_get_gallery( $ancestor_id );
			if ( $ancestor && $ancestor->get_id() && ! $ancestor->is_unlocked( false, $already_unlocked ) ) {
				// A reopen link for this gallery gets the visitor past galleries above it that expired.
				// Their other rules, like a password or private access, still apply.
				if ( $this->get_reopen_end_date() && $ancestor->is_unlocked( false, $already_unlocked, true ) ) {
					continue;
				}
				return $ancestor;
			}
		}
		return false;
	}

	public function get_private_users( $parent = false ) {
		return $this->get_meta_value( 'private_users', $parent );
	}

	public function get_price_level( $parent = false ) {
		$price_level = $this->get_meta_value( 'price_level', $parent );
		if ( empty( $price_level ) ) {
			$price_level = sunshine_get_default_price_level_id();
		}
		return $price_level;
	}

	public function products_disabled( $parent = false ) {
		return $this->get_meta_value( 'disable_products', $parent );
	}

	/**
	 * @param bool $ignore_password True to skip the placeholder shown to visitors who
	 *                              haven't entered this gallery's password yet. Never
	 *                              applies to sub-galleries.
	 */
	public function get_featured_image_id( $ignore_password = false ) {

		if ( ! $ignore_password && $this->password_required() && SPC()->get_option( 'password_featured_image' ) ) {
			return SPC()->get_option( 'password_featured_image' );
		} elseif ( has_post_thumbnail( $this->get_id() ) ) {
			return get_post_thumbnail_id( $this->get_id() );
		} elseif ( SPC()->get_option( 'fallback_featured_image' ) ) {
			return SPC()->get_option( 'fallback_featured_image' );
		} else {
			$image_ids = $this->get_image_ids();
			if ( ! empty( $image_ids ) ) {
				return reset( $image_ids );
			}

			// Check sub galleries for featured image now.
			$child_galleries = $this->get_child_galleries();
			if ( ! empty( $child_galleries ) ) {
				foreach ( $child_galleries as $child_gallery ) {
					// Each sub-gallery keeps its own password placeholder: being able to open this
					// gallery says nothing about its sub-galleries.
					$child_featured_image_id = $child_gallery->get_featured_image_id();
					if ( $child_featured_image_id ) {
						return $child_featured_image_id;
					}
				}
			}
		}

		return false;

	}

	public function get_featured_image_url( $size = 'sunshine-thumbnail' ) {
		$featured_image_id = $this->get_featured_image_id();
		SPC()->log( 'Featured image ID: ' . $featured_image_id );
		if ( $featured_image_id ) {
			return wp_get_attachment_image_url( $featured_image_id, $size );
		}
		return false;
	}

	public function featured_image( $size = 'sunshine-thumbnail', $echo = 1 ) {

		$featured_image_id = $this->get_featured_image_id();
		if ( $featured_image_id ) {
			$image = sunshine_get_image( $featured_image_id );
		}

		if ( ! empty( $image ) ) {
			if ( $echo ) {
				$image->output( $size, true );
			} else {
				return $image->output( $size, false );
			}
		}

		return false;

	}

	public function featured_image_size_info( $size = 'sunshine-thumbnail' ) {
		// A size can be recorded with no width or height (0), which would give the
		// gallery tile no shape at all, so treat that the same as no size.
		$size_info = image_get_intermediate_size( $this->get_featured_image_id(), $size );
		if ( empty( $size_info['width'] ) || empty( $size_info['height'] ) ) {
			$size_info = image_get_intermediate_size( $this->get_featured_image_id(), 'full' );
		}
		if ( empty( $size_info['width'] ) || empty( $size_info['height'] ) ) {
			$size_info = array(
				'width'  => sunshine_get_thumbnail_dimension( 'w' ),
				'height' => sunshine_get_thumbnail_dimension( 'h' ),
			);
		}
		return $size_info;
	}

	public function get_child_galleries( $conditional_method = 'view' ) {

		if ( $this->get_id() == 0 ) {
			return false;
		}

		$child_galleries = sunshine_get_galleries(
			array(
				'post_parent' => $this->get_id(),
			),
			$conditional_method,
		);

		return $child_galleries;

	}

	/*
	public function get_image_ids() {
		global $wpdb;
		// TODO: Somehow get these in orders
		$image_ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = {$this->get_id()}" );
		if ( empty( $image_ids ) ) {
			return array();
		}
		return $image_ids;
	}
	*/
	public function get_image_ids() {
		// Re-read the images meta fresh on each call so newly added images appear
		// immediately during uploads. We clear only this object's cached copy and re-read
		// through the WordPress meta cache; writes (set_image_ids()) already invalidate
		// that cache, so we stay current without deleting the entire post_meta cache on
		// every read. The old wp_cache_delete() here forced a fresh DB query for the
		// gallery meta on every call, which is very costly when iterating images (e.g.
		// can_purchase() runs per image in the lightbox).
		if ( isset( $this->meta['images'] ) ) {
			unset( $this->meta['images'] );
		}
		$image_ids = $this->get_meta_value( 'images' );
		if ( empty( $image_ids ) ) {
			$image_ids = array();
		}
		$image_ids = apply_filters( 'sunshine_gallery_image_ids', $image_ids, $this );
		if ( ! empty( $image_ids ) ) {
			$image_ids = array_unique( $image_ids );
			$image_ids = array_values( $image_ids );
		}
		return $image_ids;
	}

	public function add_image_id( $image_id ) {
		// Uploads can finish at the same moment. Each one reads the list, adds its
		// photo and saves the list, so two at once would both read the old list and
		// one photo would drop off. They take turns here instead.
		$locked = $this->lock_image_ids();

		// Read the list as saved now, not a copy loaded earlier in this request.
		wp_cache_delete( $this->get_id(), 'post_meta' );
		$image_ids   = $this->get_image_ids();
		$image_ids[] = $image_id;
		$this->set_image_ids( $image_ids );

		if ( $locked ) {
			sunshine_import_unlock( 'gallery_images_' . $this->get_id() );
		}
		return $image_ids;
	}

	/**
	 * Take a photo off this gallery's photo list.
	 *
	 * @param int $image_id Attachment ID.
	 * @return bool Whether it was on the list.
	 */
	public function remove_image_id( $image_id ) {
		if ( ! in_array( (int) $image_id, array_map( 'intval', $this->get_image_ids() ), true ) ) {
			return false;
		}
		// Take a turn with uploads that may be adding to the list right now.
		$locked = $this->lock_image_ids();
		wp_cache_delete( $this->get_id(), 'post_meta' );
		$image_ids = array_values(
			array_filter(
				$this->get_image_ids(),
				function ( $item_image_id ) use ( $image_id ) {
					return (int) $item_image_id !== (int) $image_id;
				}
			)
		);
		$this->set_image_ids( $image_ids );
		if ( $locked ) {
			sunshine_import_unlock( 'gallery_images_' . $this->get_id() );
		}
		return true;
	}

	/**
	 * Wait for a turn to change this gallery's photo list.
	 *
	 * @return bool Whether this request has the turn. False only if it never came,
	 *              and then the change goes ahead without it, as it always did.
	 */
	public function lock_image_ids() {
		return sunshine_import_lock_wait( 'gallery_images_' . $this->get_id() );
	}

	/**
	 * Put photos that were just added back in the order they were added.
	 *
	 * Photos sent to the server at the same time finish out of order. This puts
	 * them in the given order in the spots they already hold in the gallery's photo
	 * list, which the custom order follows. Their upload dates are handed out again
	 * in that order too, earliest first, so both upload date orders match. The dates
	 * themselves stay the ones the photos got. Photos that end up with the same
	 * second follow the list (see get_images()).
	 *
	 * @param int[] $image_ids Photos in this gallery, in the order they were added.
	 */
	public function order_added_images( $image_ids ) {
		global $wpdb;

		$locked = $this->lock_image_ids();

		wp_cache_delete( $this->get_id(), 'post_meta' );
		$list      = array_map( 'intval', $this->get_image_ids() );
		$image_ids = array_values( array_intersect( array_unique( array_map( 'intval', (array) $image_ids ) ), $list ) );

		if ( count( $image_ids ) > 1 ) {
			$slots = array_keys( array_intersect( $list, $image_ids ) );
			foreach ( $slots as $i => $slot ) {
				$list[ $slot ] = $image_ids[ $i ];
			}
			$this->set_image_ids( $list );
		}

		if ( $locked ) {
			sunshine_import_unlock( 'gallery_images_' . $this->get_id() );
		}

		if ( count( $image_ids ) < 2 ) {
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $image_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- $placeholders is a list of %d; the dates must be read fresh.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_date, post_date_gmt FROM {$wpdb->posts} WHERE ID IN ( $placeholders )", $image_ids ), OBJECT_K );
		if ( count( $rows ) !== count( $image_ids ) ) {
			return;
		}

		$dates = array_values( $rows );
		usort(
			$dates,
			function ( $a, $b ) {
				return strcmp( $a->post_date_gmt, $b->post_date_gmt );
			}
		);

		foreach ( $image_ids as $i => $image_id ) {
			if ( $rows[ $image_id ]->post_date_gmt === $dates[ $i ]->post_date_gmt ) {
				continue;
			}
			$wpdb->update(
				$wpdb->posts,
				array(
					'post_date'     => $dates[ $i ]->post_date,
					'post_date_gmt' => $dates[ $i ]->post_date_gmt,
				),
				array( 'ID' => $image_id )
			);
			clean_post_cache( $image_id );
		}
	}

	public function set_image_ids( $image_ids ) {
		if ( is_array( $image_ids ) ) {
			$image_ids = array_unique( $image_ids );
		}
		$this->update_meta_value( 'images', $image_ids );
		// Clear WordPress meta cache to ensure fresh reads for new gallery instances
		wp_cache_delete( $this->id, 'post_meta' );
	}

	public function get_image_count() {
		$image_ids = $this->get_image_ids();
		if ( ! empty( $image_ids ) && is_array( $image_ids ) ) {
			return count( $image_ids );
		}
		return 0;
	}

	public function has_images() {
		return ( $this->get_image_count() > 0 ) ? true : false;
	}

	public function get_images( $custom_args = array(), $get_ids = false ) {

		$image_ids = $this->get_image_ids();
		if ( empty( $image_ids ) ) {
			return false;
		}

		$posts_per_page = sunshine_gallery_images_per_page();

		$args = array(
			'post_type'      => 'attachment',
			'posts_per_page' => sunshine_gallery_images_per_page(),
			// 'post_mime_type' => 'image',
			'post__in'       => $image_ids,
			'no_found_rows'  => true,
		// 'post_parent' => $this->get_id()
		);

		$order = SPC()->get_option( 'image_order' );

		// Photos that tie, like several uploaded in the same second or shot in the
		// same second, follow the gallery's own list, which keeps the order they
		// were added in. Without it the database may return ties in any order.
		if ( $order == 'shoot_order' ) {
			$args['meta_key'] = 'created_timestamp';
			$args['orderby']  = 'meta_value_num menu_order post__in';
			$args['order']    = 'ASC';
		} elseif ( $order == 'shoot_order_reverse' ) {
			$args['meta_key'] = 'created_timestamp';
			$args['orderby']  = 'meta_value_num menu_order post__in';
			$args['order']    = 'DESC';
		} elseif ( $order == 'date_new_old' ) {
			$args['orderby'] = 'date post__in';
			$args['order']   = 'DESC';
		} elseif ( $order == 'date_old_new' ) {
			$args['orderby'] = 'date post__in';
			$args['order']   = 'ASC';
		} elseif ( $order == 'title' ) {
			$args['orderby'] = 'title menu_order post__in';
			$args['order']   = 'ASC';
		} else {
			$args['orderby'] = 'post__in';
			// $args['order'] = 'ASC';
		}

		$args = wp_parse_args( $custom_args, $args );

		if ( isset( $_GET['pagination'] ) ) {
			$args['offset'] = $args['posts_per_page'] * ( intval( $_GET['pagination'] ) - 1 );
		}

		$args = apply_filters( 'sunshine_gallery_get_images_args', $args, $this->get_id() );

		$images = get_posts( $args );
		if ( ! empty( $images ) ) {
			$final_images = array();
			foreach ( $images as $image ) {
				if ( $get_ids ) {
					$final_images[] = $image->ID;
				} else {
					$final_images[] = sunshine_get_image( $image );
				}
			}
			return $final_images;
		}
		return false;
	}

	public function delete_image( $image_id ) {
		$image_ids = $this->get_image_ids();
		// A delete the host stopped partway can leave the photo's record behind, already off the list.
		if ( ! in_array( $image_id, $image_ids ) && (int) wp_get_post_parent_id( $image_id ) !== (int) $this->get_id() ) {
			return false;
		}
		// Deleting the photo takes it off its own gallery's list (sunshine_remove_deleted_image_from_gallery()).
		// This gallery's list is checked as well, in case the photo belongs to another gallery.
		if ( wp_delete_attachment( $image_id, true ) ) {
			$this->remove_image_id( $image_id );
			return true;
		}
		return false;
	}

	public function classes( $echo = true ) {
		$classes = array();
		if ( $this->password_required() ) {
			$classes[] = 'sunshine--password-required';
		}
		$classes = apply_filters( 'sunshine_gallery_classes', $classes, $this );
		if ( $echo ) {
			echo esc_html( join( ' ', $classes ) );
			return;
		}
		return $classes;
	}

	public function get_permalink() {
		return get_permalink( $this->get_id() );
	}

	public function get_ancestors() {
		$ancestors = get_ancestors( $this->get_id(), $this->post_type );
		if ( empty( $ancestors ) ) {
			return array();
		}
		return $ancestors;
	}

	public function get_ancestors_formatted( $link = true, $context = 'public' ) {
		if ( $this->get_parent_gallery_id() > 0 ) {
			$ancestors      = $this->get_ancestors();
			$url            = ( $context === 'admin' ) ? admin_url( 'post.php?action=edit&post=' . $this->get_id() ) : $this->get_permalink( $this->get_id() );
			// When not linking, return plain text so the caller can escape it once for its own context.
			$ancestor_links = array( $link ? '<a href="' . $url . '">' . esc_html( $this->get_name() ) . '</a>' : $this->get_name() );
			foreach ( $ancestors as $ancestor_id ) {
				$ancestor_url     = ( $context === 'admin' ) ? admin_url( 'post.php?action=edit&post=' . $ancestor_id ) : $this->get_permalink( $ancestor_id );
				$ancestor_title   = sunshine_decode_text( get_the_title( $ancestor_id ) );
				$ancestor_links[] = $link ? '<a href="' . $ancestor_url . '">' . esc_html( $ancestor_title ) . '</a>' : $ancestor_title;
			}
			$ancestor_links = array_reverse( $ancestor_links );
			return join( ' > ', $ancestor_links );
		}
		return false;
	}

	public function get_parent_gallery() {
		if ( $this->data->post_parent ) {
			return sunshine_get_gallery( $this->data->post_parent );
		}
		return false;
	}

	public function get_children_galleries() {
		return $this->get_child_galleries();
	}

	public function has_children_galleries() {
		return ( $this->get_children_galleries() ) ? true : false;
	}

	public function get_expiration_date() {
		$exp_date = $this->get_meta_value( 'end_date' );
		if ( is_numeric( $exp_date ) ) {
			return $exp_date;
		}
		return false;
	}

	public function get_expiration_date_formatted( $format = '' ) {
		if ( empty( $format ) ) {
			$format = get_option( 'date_format' ) . ' @ ' . get_option( 'time_format' );
		}
		$end_date = $this->get_expiration_date();
		if ( $end_date ) {
			return date_i18n( $format, $end_date );
		}
		return false;
	}

	public function is_expired() {

		if ( current_user_can( 'sunshine_manage_options' ) ) {
			// Never expired for admin users
			return false;
		}

		if ( ! $this->has_expiration_passed() ) {
			return false;
		}

		// A reopen link the visitor opened lets them back in until the link ends.
		if ( $this->get_reopen_end_date() ) {
			return false;
		}

		return true;

	}

	/**
	 * Is this gallery closed to the current visitor because it, or a gallery above it, expired.
	 * A sub-gallery usually has no date of its own and closes with the gallery above it. A reopen
	 * link for this gallery or one above it lets the visitor in.
	 *
	 * @return bool
	 */
	public function is_expired_with_parents() {
		if ( $this->is_expired() ) {
			return true;
		}
		if ( $this->get_reopen_end_date() ) {
			return false;
		}
		foreach ( get_ancestors( $this->get_id(), 'sunshine-gallery', 'post_type' ) as $ancestor_id ) {
			$ancestor = sunshine_get_gallery( $ancestor_id );
			if ( $ancestor && $ancestor->get_id() && $ancestor->is_expired() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Has the expiration date gone by, for everyone. Unlike is_expired(), this ignores who is
	 * looking, so admin screens can tell a closed gallery from an open one.
	 *
	 * @return bool
	 */
	public function has_expiration_passed() {
		$end_date = $this->get_expiration_date();
		return ( $end_date && $end_date < current_time( 'timestamp' ) );
	}

	/**
	 * The gallery whose expiration date has gone by and keeps this one closed: this gallery, or
	 * the nearest gallery above it. Reopening that one opens this one. Like has_expiration_passed(),
	 * this ignores who is looking.
	 *
	 * @return SPC_Gallery|false
	 */
	public function get_expired_gallery() {
		if ( $this->has_expiration_passed() ) {
			return $this;
		}
		foreach ( get_ancestors( $this->get_id(), 'sunshine-gallery', 'post_type' ) as $ancestor_id ) {
			$ancestor = sunshine_get_gallery( $ancestor_id );
			if ( $ancestor && $ancestor->has_expiration_passed() ) {
				return $ancestor;
			}
		}
		return false;
	}

	/**
	 * Reopen links that haven't ended yet. Each one lets whoever opens it back into this
	 * expired gallery, and the galleries inside it, until its end time.
	 *
	 * @return array List of links, each with 'token', 'email', 'user_id', 'end' (Unix time),
	 *               'created' (Unix time) and 'created_by' (user ID).
	 */
	public function get_reopen_links() {
		$links = get_post_meta( $this->get_id(), 'reopen_links', true );
		if ( empty( $links ) || ! is_array( $links ) ) {
			return array();
		}
		$now = time();
		return array_values(
			array_filter(
				$links,
				function ( $link ) use ( $now ) {
					return is_array( $link ) && ! empty( $link['token'] ) && ! empty( $link['end'] ) && (int) $link['end'] > $now;
				}
			)
		);
	}

	/**
	 * The reopen link with this token, if it hasn't ended or been cancelled.
	 *
	 * @param string $token Token from the link.
	 * @return array|false
	 */
	public function get_reopen_link( $token ) {
		if ( ! is_string( $token ) || '' === $token ) {
			return false;
		}
		foreach ( $this->get_reopen_links() as $link ) {
			if ( hash_equals( (string) $link['token'], $token ) ) {
				return $link;
			}
		}
		return false;
	}

	/**
	 * Make a new reopen link. Links that already ended are cleared out at the same time.
	 *
	 * @param int    $days    How many days the link works.
	 * @param string $email   Who it's for, when known.
	 * @param int    $user_id The customer it's for, when known.
	 * @return array The new link.
	 */
	public function add_reopen_link( $days, $email = '', $user_id = 0 ) {
		$now  = time();
		$link = array(
			'token'      => wp_generate_password( 32, false ),
			'email'      => is_email( $email ) ? $email : '',
			'user_id'    => absint( $user_id ),
			'end'        => $now + absint( $days ) * DAY_IN_SECONDS,
			'created'    => $now,
			'created_by' => get_current_user_id(),
		);
		$links   = $this->get_reopen_links();
		$links[] = $link;
		update_post_meta( $this->get_id(), 'reopen_links', $links );
		return $link;
	}

	/**
	 * Cancel a reopen link, so it stops working right away, even for people who already opened it.
	 *
	 * @param string $token Token of the link to cancel.
	 * @return bool True when a link was cancelled.
	 */
	public function cancel_reopen_link( $token ) {
		$links = $this->get_reopen_links();
		foreach ( $links as $key => $link ) {
			if ( hash_equals( (string) $link['token'], (string) $token ) ) {
				unset( $links[ $key ] );
				update_post_meta( $this->get_id(), 'reopen_links', array_values( $links ) );
				return true;
			}
		}
		return false;
	}

	/**
	 * Reopen this expired gallery for someone: make a reopen link and, when an email address is
	 * given, email it with the Gallery Reopened email. The gallery screen and Connect both use this.
	 *
	 * @param int         $days  How many days the link works, 1 to 365.
	 * @param string|null $email Email the link here. Null makes the link without emailing it.
	 * @return array|WP_Error 'link' (from add_reopen_link()), 'url', and 'emailed': 'sent',
	 *                        'off' (the email is turned off), 'failed', or '' when not emailed.
	 */
	public function reopen( $days, $email = null ) {
		if ( ! $this->has_expiration_passed() ) {
			if ( $this->get_expired_gallery() ) {
				return new WP_Error( 'sunshine_gallery_parent_expired', __( 'This gallery is closed because a gallery above it expired. Reopen that gallery instead.', 'sunshine-photo-cart' ) );
			}
			return new WP_Error( 'sunshine_gallery_not_expired', __( 'This gallery has not expired, so everyone can already see it.', 'sunshine-photo-cart' ) );
		}
		$days = absint( $days );
		if ( $days < 1 || $days > 365 ) {
			return new WP_Error( 'sunshine_reopen_invalid_days', __( 'Pick how long the link works, from 1 to 365 days.', 'sunshine-photo-cart' ) );
		}

		// Who it's for is saved when it's emailed, and the customer too when the address belongs to one.
		$user_id = 0;
		if ( null !== $email ) {
			$email = sanitize_email( $email );
			if ( ! is_email( $email ) ) {
				return new WP_Error( 'sunshine_reopen_invalid_email', __( 'Please enter a valid email address.', 'sunshine-photo-cart' ) );
			}
			$user = get_user_by( 'email', $email );
			if ( $user ) {
				$user_id = $user->ID;
			}
		}

		$link    = $this->add_reopen_link( $days, (string) $email, $user_id );
		$emailed = '';
		if ( null !== $email ) {
			$email_class = SPC()->emails->get_email_by_id( 'gallery-reopened' );
			if ( ! $email_class || ! $email_class->is_active() ) {
				$emailed = 'off';
			} else {
				$emailed = $email_class->trigger( $this, $link, $email ) ? 'sent' : 'failed';
			}
		}

		return array(
			'link'    => $link,
			'url'     => $this->get_reopen_url( $link ),
			'emailed' => $emailed,
		);
	}

	/**
	 * The address that opens this gallery with a reopen link.
	 *
	 * @param array $link A link from get_reopen_links().
	 * @return string
	 */
	public function get_reopen_url( $link ) {
		return add_query_arg( 'sunshine_reopen', rawurlencode( $link['token'] ), $this->get_permalink() );
	}

	/**
	 * When the current visitor's reopen link for this gallery, or a gallery above it, ends.
	 * Only visitors who opened a reopen link have one; cron, emails and admin screens never do.
	 *
	 * @return int|false Unix time the link ends, or false.
	 */
	public function get_reopen_end_date() {
		$reopened    = $this->get_visitor_reopened_galleries();
		$gallery_ids = $reopened ? array_merge( array( $this->get_id() ), get_ancestors( $this->get_id(), 'sunshine-gallery', 'post_type' ) ) : array();
		foreach ( $gallery_ids as $gallery_id ) {
			if ( empty( $reopened[ $gallery_id ] ) ) {
				continue;
			}
			$gallery = ( (int) $gallery_id === (int) $this->get_id() ) ? $this : sunshine_get_gallery( $gallery_id );
			$link    = $gallery ? $gallery->get_reopen_link( (string) $reopened[ $gallery_id ] ) : false;
			if ( $link ) {
				return (int) $link['end'];
			}
		}
		return false;
	}

	/**
	 * Did the current visitor open a working reopen link for a gallery inside this one. Then this
	 * gallery's expiration doesn't stand in their way on the way to it, though its own page stays
	 * expired and its other rules, like a password or terms, still apply.
	 *
	 * @return bool
	 */
	public function has_reopened_sub_gallery() {
		foreach ( $this->get_visitor_reopened_galleries() as $gallery_id => $token ) {
			if ( (int) $gallery_id === (int) $this->get_id() || ! in_array( (int) $this->get_id(), array_map( 'intval', get_ancestors( $gallery_id, 'sunshine-gallery', 'post_type' ) ), true ) ) {
				continue;
			}
			$gallery = sunshine_get_gallery( $gallery_id );
			if ( $gallery && $gallery->get_reopen_link( (string) $token ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The galleries the current visitor opened reopen links for, from their session.
	 *
	 * @return array Token keyed by gallery ID. Empty with no session, like in cron and emails.
	 */
	protected function get_visitor_reopened_galleries() {
		if ( empty( SPC()->session ) ) {
			return array();
		}
		$reopened = SPC()->session->get( 'reopened_galleries' );
		return is_array( $reopened ) ? $reopened : array();
	}

	public function allow_comments() {
		return $this->image_comments;
	}

	public function comments_require_approval() {
		return $this->image_comments_approval;
	}

	public function password_required( $parent = false ) {
		if ( current_user_can( 'sunshine_manage_options' ) ) {
			return false;
		}
		if ( $this->get_status() == 'password' ) {
			// Is password in our session data?
			$passwords = SPC()->session->get( 'gallery_passwords' );
			if ( empty( $passwords ) || ! is_array( $passwords ) || ! in_array( $this->get_id(), $passwords ) ) {
				return true;
			}
		}
			return false;
	}

	public function get_status( $parent = false ) {
		return $this->get_meta_value( 'status' );
	}

	public function get_access_type( $parent = false ) {
		return $this->get_meta_value( 'access_type', $parent );
	}

	public function get_password() {
		return $this->get_meta_value( 'password' );
	}

	public function get_password_hint() {
		return $this->get_meta_value( 'password_hint' );
	}

	public function email_required() {
		if ( current_user_can( 'sunshine_manage_options' ) ) {
			return false;
		}
		if ( $this->get_access_type() == 'email' ) {
			// Someone who gave their email at another gallery, or is logged in, isn't asked again.
			if ( sunshine_get_known_visitor_email() ) {
				return false;
			}
			$gallery_emails = SPC()->session->get( 'gallery_emails' );
			if ( ! is_array( $gallery_emails ) ) {
				return true;
			}
			if ( in_array( $this->get_id(), $gallery_emails ) ) {
				return false;
			}
			return true;
		}
		return false;
	}

	/**
	 * Does this gallery ask visitors to agree to the gallery terms before they see the photos.
	 *
	 * @return bool
	 */
	public function requires_terms() {
		$setting = $this->get_meta_value( 'terms' );
		// Ancestors are looked up from the post itself, since galleries built for a list can
		// arrive without their parent filled in.
		if ( empty( $setting ) ) {
			// A sub-gallery on Default follows the nearest gallery above it that has its own setting.
			foreach ( get_post_ancestors( $this->get_id() ) as $ancestor_id ) {
				$setting = get_post_meta( $ancestor_id, 'terms', true );
				if ( $setting ) {
					break;
				}
			}
		}
		if ( 'required' === $setting ) {
			return true;
		}
		if ( 'not_required' === $setting ) {
			return false;
		}
		return (bool) SPC()->get_option( 'gallery_terms' );
	}

	/**
	 * Is photo protection on for this gallery: the notice on screenshot, save and print
	 * tries, the blur on touch screens, and the record of attempts.
	 *
	 * @return bool
	 */
	public function is_protected() {
		// A sub-gallery on Default follows the nearest gallery above it that has its own setting.
		$setting = $this->get_meta_value( 'protection', true );
		if ( 'on' === $setting ) {
			return true;
		}
		if ( 'off' === $setting ) {
			return false;
		}
		return (bool) SPC()->get_option( 'disable_right_click' );
	}

	/**
	 * Does the current visitor still have to agree to the gallery terms.
	 *
	 * @return bool
	 */
	public function terms_required() {
		if ( current_user_can( 'sunshine_manage_options' ) ) {
			return false;
		}
		if ( ! $this->requires_terms() ) {
			return false;
		}
		return ! sunshine_has_agreed_to_gallery_terms();
	}

	/**
	 * Every terms agreement made on this gallery.
	 *
	 * @return array
	 */
	public function get_terms_agreements() {
		if ( ! $this->get_id() ) {
			return array();
		}
		return sunshine_get_gallery_terms_agreements( array( 'gallery_id' => $this->get_id() ) );
	}

	public function get_emails() {
		return $this->get_meta_value( 'emails' );
	}

	/**
	 * Add an email to the gallery's list, lowercase, once per person.
	 *
	 * @param string $email Email address.
	 * @return bool True when it was added, false when it's not an email or is already on the list.
	 */
	public function add_email( $email ) {
		$email = sunshine_normalize_email( $email );
		if ( ! $email ) {
			return false;
		}
		$emails = $this->get_emails();
		if ( empty( $emails ) || ! is_array( $emails ) ) {
			$emails = array();
		}
		if ( in_array( $email, array_map( 'sunshine_normalize_email', $emails ), true ) ) {
			return false;
		}
		$emails[] = $email;
		$this->update_meta_value( 'emails', $emails );
		return true;
	}

	/**
	 * Everyone tied to this gallery: customers assigned to it (or to the gallery above it that
	 * sets who can see it), people who gave their email to get in, and signed-in customers who
	 * viewed it. Views are recorded by the Automated Emails add-on, so they're only there for the
	 * time it was active.
	 *
	 * @return array Keyed by lowercase email address. Each has 'user_id' (0 when the person
	 *               only gave an email) and 'sources': any of 'assigned', 'email' and 'viewed'.
	 */
	public function get_people() {
		$people = array();
		$add    = function ( $email_address, $user_id, $source ) use ( &$people ) {
			$email_address = strtolower( trim( (string) $email_address ) );
			if ( '' === $email_address ) {
				return;
			}
			if ( ! isset( $people[ $email_address ] ) ) {
				$people[ $email_address ] = array(
					'user_id' => 0,
					'sources' => array(),
				);
			}
			if ( $user_id ) {
				$people[ $email_address ]['user_id'] = (int) $user_id;
			}
			if ( ! in_array( $source, $people[ $email_address ]['sources'], true ) ) {
				$people[ $email_address ]['sources'][] = $source;
			}
		};

		$sources = array(
			'assigned' => $this->get_private_users( true ),
			'viewed'   => $this->get_meta_value( 'user_views' ),
		);
		foreach ( $sources as $source => $user_ids ) {
			foreach ( array_unique( array_filter( array_map( 'absint', (array) $user_ids ) ) ) as $user_id ) {
				$user = get_user_by( 'id', $user_id );
				if ( $user ) {
					$add( $user->user_email, $user->ID, $source );
				}
			}
		}

		foreach ( (array) $this->get_emails() as $email_address ) {
			$add( $email_address, 0, 'email' );
		}

		return $people;
	}

	public function allow_favorites() {
		return ! $this->disable_favorites;
	}

	public function allow_gallery_sharing() {
		return $this->allow_gallery_sharing;
	}

	public function allow_image_sharing() {
		return $this->allow_image_sharing;
	}

	public function get_store_url() {
		return trailingslashit( $this->get_permalink() ) . SPC()->get_option( 'endpoint_store', 'store' );
	}

}
