<?php
class SPC_Frontend {

	public $current_gallery;
	public $current_image;
	public $current_order;
	private $output;
	public $pages = array();
	private $page_title;
	public $search_results = array();
	public $search_term;
	public $gallery_search_results = array();

	function __construct() {

		add_action( 'wp', array( $this, 'set_view_values' ), 1 );
		// add_action( 'wp', array( $this, 'require_login' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'wp', array( $this, 'admin_bar' ) );
		add_action( 'wp', array( $this, 'remove_canonical' ), 99 );
		add_filter( 'body_class', array( $this, 'body_class' ) );
		// add_filter( 'the_title', array( $this, 'the_title' ), 10, 2 );
		add_filter( 'protected_title_format', array( $this, 'protected_title_format' ), 10, 2 );
		add_filter( 'private_title_format', array( $this, 'private_title_format' ), 10, 2 );
		add_filter( 'sunshine_main_menu', array( $this, 'build_main_menu' ), 10 );
		add_filter( 'sunshine_image_menu', array( $this, 'build_image_menu' ), 10, 2 );
		add_filter( 'sunshine_action_menu', array( $this, 'build_action_menu' ), 10 );
		add_action( 'wp_head', array( $this, 'meta' ), 1 );
		add_action( 'wp_head', array( $this, 'head' ), 2 );
		add_action( 'wp_head', array( $this, 'custom_css' ), 999 );
		add_action( 'wp_footer', array( $this, 'selection_tray_widget' ), 10 );
		add_action( 'wp_footer', array( $this, 'version_output' ), 9999 );
		// add_action( 'template_redirect', array( $this, 'can_view_gallery' ) );
		add_action( 'template_redirect', array( $this, 'can_view_image' ) );
		add_action( 'template_redirect', array( $this, 'can_view_order' ) );
		add_action( 'template_redirect', array( $this, 'can_use_cart' ) );
		add_filter( 'comments_open', array( $this, 'disable_comments' ), 10, 2 );
		add_filter( 'previous_post_link', array( $this, 'disable_prev_next' ), 99, 5 );
		add_filter( 'next_post_link', array( $this, 'disable_prev_next' ), 99, 5 );
		add_action( 'template_redirect', array( $this, 'order_invoice_pdf' ), 1 );
		add_action( 'wp', array( $this, 'process_reopen_link' ), 2 );
		add_action( 'wp', array( $this, 'process_password' ) );
		add_action( 'wp', array( $this, 'process_access' ) );
		add_action( 'wp', array( $this, 'check_account_endpoints' ) );
		add_action( 'wp', array( $this, 'theme_functions' ) );
		add_action( 'template_redirect', array( $this, 'no_cache' ) );
		add_action( 'post_thumbnail_size', array( $this, 'post_thumbnail_size' ), 10, 2 );

		// Each of these checks shows_in_page_content() itself, since galleries can have their own layout.
		add_filter( 'the_content', array( $this, 'the_content' ) );
		add_filter( 'attachment_template_hierarchy', array( $this, 'skip_theme_photo_templates' ) );
		add_filter( 'single_template_hierarchy', array( $this, 'use_page_template' ) );
		add_filter( 'attachment_template_hierarchy', array( $this, 'use_page_template' ), 11 );
		add_filter( 'render_block_core/post-title', array( $this, 'hide_theme_header_block' ), 10, 3 );
		add_filter( 'render_block_core/post-featured-image', array( $this, 'hide_theme_header_block' ), 10, 3 );
		add_filter( 'template_include', array( $this, 'template_include' ), 999 );

	}

	/**
	 * Whether Sunshine's pages go inside the page content of the site's own theme. That is how it
	 * works in block themes, where a full template fails with get_header(), and with Alternate
	 * integration on. Classic and Cover are whole layouts, so they always take over the page.
	 *
	 * @return bool
	 */
	private function shows_in_page_content() {
		return 'theme' === sunshine_get_current_theme() && ( $this->is_block_theme() || SPC()->get_option( 'page_builder' ) );
	}

	private function is_block_theme() {
		return function_exists( 'wp_is_block_theme' ) && wp_is_block_theme();
	}

	function theme_functions() {
		// Get selected theme's functions
		$theme_functions_file = SUNSHINE_PHOTO_CART_PATH . 'themes/' . sunshine_get_current_theme() . '/functions.php';
		if ( file_exists( $theme_functions_file ) ) {
			include_once $theme_functions_file;
		}
	}

	function template_include( $template ) {

		if ( $this->shows_in_page_content() ) {
			return $template;
		}

		$theme = SPC()->get_option( 'theme' );
		if ( 'theme' != $theme ) {
			if ( is_sunshine_page( 'home' ) ) {
				$template = sunshine_locate_template( 'home' );
			} elseif ( is_sunshine_page( 'cart' ) ) {
				$template = sunshine_locate_template( 'cart' );
			} elseif ( is_sunshine_page( 'checkout' ) ) {
				$template = sunshine_locate_template( 'checkout' );
			} elseif ( is_sunshine_page( 'favorites' ) ) {
				$template = sunshine_locate_template( 'favorites' );
			} elseif ( is_sunshine_page( 'account' ) && ! SPC()->frontend->is_order() ) {
				$template = sunshine_locate_template( 'account' );
			}
		}

		if ( $this->is_search() ) {
			// Overall search results.
			$template = sunshine_locate_template( 'search' );
		} elseif ( $this->is_image() ) {
			$this->page_title = $this->current_image->get_name();
			$template         = sunshine_locate_template( 'image' );
		} elseif ( $this->is_gallery() ) {
			$this->page_title = $this->current_gallery->get_name();
			$template         = sunshine_locate_template( 'gallery' );
		} elseif ( $this->is_order() ) {
			$this->page_title = $this->current_order->get_name();
			$template         = sunshine_locate_template( 'order' );
		}

		if ( is_sunshine_page( 'checkout' ) && SPC()->get_option( 'checkout_standalone' ) && ! $this->is_order() ) {
			$template = sunshine_locate_template( 'checkout-standalone' );
		}

		return $template;

	}

	/**
	 * Gallery photos skip the theme's own photo templates (image.php, attachment.php, or a block
	 * theme's Attachment template). Those can print the photo themselves, before the page content
	 * where Sunshine shows the photo page and its password, email and login screens. The theme's
	 * single post template is used instead, or its page template in block themes (use_page_template()).
	 *
	 * @param array $templates Template file names, most specific first.
	 * @return array
	 */
	public function skip_theme_photo_templates( $templates ) {
		if ( $this->is_image() && $this->shows_in_page_content() ) {
			// Not an empty list: block themes would then look for an "attachment" template.
			return array( 'single.php', 'singular.php' );
		}
		return $templates;
	}

	/**
	 * In block themes, gallery and photo pages use the theme's page template instead of its single
	 * post one, which adds blog parts like the author, date, post navigation and "More posts".
	 * A template made for galleries, or picked for one gallery, is still used first.
	 *
	 * @param array $templates Template file names, most specific first.
	 * @return array
	 */
	public function use_page_template( $templates ) {
		$single = array_search( 'single.php', $templates, true );
		if ( false !== $single && ( $this->is_gallery() || $this->is_image() ) && $this->is_block_theme() && $this->shows_in_page_content() ) {
			array_splice( $templates, $single, 0, array( 'page.php', 'singular.php' ) );
			$templates = array_values( array_unique( $templates ) );
		}
		return $templates;
	}

	/**
	 * Sunshine prints its own gallery and photo header, so the title and cover photo in a block
	 * theme's general templates are left out. A template made for galleries keeps what's in it.
	 *
	 * @param string   $html     The block's HTML.
	 * @param array    $block    The parsed block.
	 * @param WP_Block $instance The block.
	 * @return string
	 */
	public function hide_theme_header_block( $html, $block, $instance ) {
		global $_wp_current_template_id;
		$template = substr( (string) strstr( (string) $_wp_current_template_id, '//' ), 2 );
		if ( ( $this->is_gallery() || $this->is_image() )
			&& $this->shows_in_page_content()
			&& in_array( $template, array( 'page', 'singular', 'single', 'index' ), true )
			&& isset( $instance->context['postId'] ) && (int) get_queried_object_id() === (int) $instance->context['postId'] ) {
			return '';
		}
		return $html;
	}

	public function the_content( $content ) {

		if ( ! $this->shows_in_page_content() ) {
			return $content;
		}

		if ( $this->is_search() ) {
			$content = sunshine_get_template_html( 'search/search' );
		} elseif ( $this->is_image() ) {
			$content = sunshine_get_template_html( 'image/single' );
		} elseif ( $this->is_gallery() ) {
			$content = sunshine_get_template_html( 'gallery/single' );
		} elseif ( $this->is_order() ) {
			$content = sunshine_get_template_html( 'order/single' );
		} else {
			return $content;
		}

		return $this->hide_brackets_from_shortcodes( $content );
	}

	/**
	 * A swapped-in Sunshine page prints text visitors typed (search words, order notes,
	 * addresses), and the_content runs shortcodes after this filter. So every [ and ] is turned
	 * into &#91; and &#93;, which browsers show as the same brackets but shortcodes can't see.
	 * The gallery description's own shortcodes have already run by now. Script and style
	 * blocks are left as they are, since the codes would break them, so visitor text must never
	 * be printed inside an inline script on these pages.
	 *
	 * @param string $html The rendered Sunshine page.
	 * @return string
	 */
	private function hide_brackets_from_shortcodes( $html ) {
		$brackets = array( '[', ']' );
		$codes    = array( '&#91;', '&#93;' );
		$parts    = preg_split( '#(<script\b.*?</script>|<style\b.*?</style>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( false === $parts ) {
			// Too big to split: hiding every bracket may break a script, but never runs one.
			return str_replace( $brackets, $codes, $html );
		}
		// The split puts the script and style blocks at the odd positions.
		foreach ( $parts as $i => $part ) {
			if ( 0 === $i % 2 ) {
				$parts[ $i ] = str_replace( $brackets, $codes, $part );
			}
		}
		return implode( '', $parts );
	}

	function get_page_title() {

		if ( $this->is_search() ) {
			$template = __( 'Search results', 'sunshine-photo-cart' );
		} elseif ( $this->is_image() ) {
			$this->page_title = $this->current_image->get_name();
		} elseif ( $this->is_gallery() ) {
			$this->page_title = $this->current_gallery->get_name();
		} elseif ( $this->is_order() ) {
			$this->page_title = $this->current_order->get_name();
		}

		return $this->page_title;
	}

	public function set_view_values( $wp ) {
		global $post, $wp_query, $wpdb;

		// Check by post type
		if ( is_attachment() ) {
			// Add-on files like download zips and paid videos have no page of their own.
			if ( sunshine_is_private_attachment( $post->ID ) && ! current_user_can( 'edit_post', $post->ID ) ) {
				$this->die();
			}
			if ( $post->post_parent ) {
				$parent = get_post( $post->post_parent );
				if ( get_post_type( $parent ) == 'sunshine-gallery' ) {
					$this->current_gallery = sunshine_get_gallery( $parent );
					$this->current_image   = sunshine_get_image( $post );
					if ( ! $this->current_image->can_view() ) {
						$this->die();
					}
					// Photos in a trashed or unpublished gallery stay hidden, like the gallery itself.
					if ( 'publish' !== $parent->post_status && ! current_user_can( 'edit_post', $parent->ID ) ) {
						$this->die();
					}
					// The embed view can't show the password, email or login screens that the photo page does.
					if ( is_embed() && ! sunshine_can_show_outside_sunshine( $post ) ) {
						$this->die();
					}
					sunshine_add_known_email_to_gallery( $this->current_gallery );
					do_action( 'sunshine_view_image', $this->current_image );
				}
			}
		} elseif ( is_singular( 'sunshine-gallery' ) ) {
			$this->current_gallery = sunshine_get_gallery( $post->ID );
			if ( is_embed() && ! sunshine_can_show_outside_sunshine( $post ) ) {
				$this->die();
			}
			/*
			if ( ! $this->current_gallery->can_view() ) {
				$this->die();
			}
			*/
			if ( $this->current_gallery->can_access() ) {
				sunshine_add_known_email_to_gallery( $this->current_gallery );
				do_action( 'sunshine_view_gallery', $this->current_gallery );
				$last_viewed_gallery = SPC()->session->get( 'last_gallery' );
				if ( $last_viewed_gallery != $this->current_gallery->get_id() ) {
					$this->set_last_viewed_gallery( $this->current_gallery->get_id() );
				}
			}
		} elseif ( get_query_var( SPC()->get_option( 'account_view_order_endpoint', 'order-details' ) ) ) {
			$order_id = get_query_var( SPC()->get_option( 'account_view_order_endpoint', 'order-details' ) );
			$order    = new SPC_Order( $order_id );
			if ( $order->can_access() || $this->can_view_invoice( $order ) ) { // Permission check to make sure access to this sensitive data is allowed
				$this->current_order = $order;
			} else {
				// The account page's login form brings the customer back to this same address.
				$url = add_query_arg( 'redirect', rawurlencode( sunshine_current_url( false ) ), sunshine_get_page_url( 'account' ) );
				wp_safe_redirect( $url );
				exit;
			}
		} elseif ( get_query_var( sunshine_get_order_received_endpoint() ) ) {
			$order_id = get_query_var( sunshine_get_order_received_endpoint() );
			$order    = new SPC_Order( $order_id );
			if ( $order->can_access() ) { // Permission check to make sure access to this sensitive data is allowed
				$this->current_order = $order;
				// The customer is back from paying on another site (PayPal, PayFast...) and the
				// payment notice already finished this order on its own, without this customer's
				// session. Their next checkout is a new order. Whether an unpaid order is reused is
				// decided when they place an order again (see SPC_Cart::init_order()), since a
				// cancel notice can arrive at the same moment as this page.
				$is_checkout_order = (int) SPC()->session->get( 'checkout_order_id' ) === (int) $order->get_id();
				// Back from a payment that was cancelled or failed: a receipt for an unpaid order
				// only confuses, so go back to checkout to try again (paying again reuses this order).
				if ( $is_checkout_order && in_array( $order->get_status(), array( 'cancelled', 'failed' ), true ) ) {
					SPC()->notices->add( __( 'Your payment was not completed. You can try again below.', 'sunshine-photo-cart' ), 'error' );
					wp_safe_redirect( sunshine_get_page_url( 'checkout' ) );
					exit;
				}
				if ( $is_checkout_order && $order->is_paid() ) {
					SPC()->session->set( 'checkout_order_id', '' );
				}
			} else {
				$this->die();
			}
		}

		// A shared favorites link lets this visitor open those photos until the link expires.
		if ( is_sunshine_page( 'favorites' ) && isset( $_GET['favorites_key'] ) && sunshine_is_favorites_key( $_GET['favorites_key'] ) ) {
			SPC()->session->set( 'favorite_key', sanitize_text_field( $_GET['favorites_key'] ) );
		}

		if ( isset( $_GET['sunshine_search'] ) ) {
			$this->search_term = sanitize_text_field( wp_unslash( $_GET['sunshine_search'] ) );
			$args              = array(
				's' => $this->search_term,
			);
			$descendant_ids = array();
			if ( $this->is_gallery() ) {
				$args['post_parent__in'] = array( $this->current_gallery->get_id() );
				// Work with descendant IDs and the lightweight visibility filter;
				// loading every descendant as a full object exhausts memory on
				// sites with thousands of sub-galleries.
				$descendant_ids = sunshine_get_gallery_descendant_ids( $this->current_gallery->get_id() );
				if ( ! empty( $descendant_ids ) ) {
					$visibility_args = sunshine_get_galleries_query_args(
						array(
							'post__in' => $descendant_ids,
						),
						'access'
					);
					$use_optimized_query = sunshine_galleries_use_optimized_query( $visibility_args, 'access' );
					// URL-only descendants were included by the previous can_access()
					// implementation, so do not apply listing-page URL exclusion here.
					$accessible_ids = sunshine_filter_gallery_ids_by_visibility(
						$descendant_ids,
						'access',
						false,
						$use_optimized_query
					);
					$args['post_parent__in'] = array_merge( $args['post_parent__in'], $accessible_ids );
				}
			}
			$args                 = apply_filters( 'sunshine_search_args', $args );
			$this->search_results = sunshine_get_images( $args );

			// Search for matching sub-galleries when searching within a gallery.
			if ( $this->is_gallery() ) {
				// Search within the current gallery and all of its descendants,
				// reusing the descendant IDs fetched above.
				$gallery_args                 = array(
					's'               => $this->search_term,
					'post_parent__in' => array_merge( array( $this->current_gallery->get_id() ), $descendant_ids ),
				);
				$gallery_args                 = apply_filters( 'sunshine_search_gallery_args', $gallery_args );
				$this->gallery_search_results = sunshine_get_galleries( $gallery_args, 'access' );
			}

			do_action( 'sunshine_search', $this->search_term, $this->search_results );
		}

	}

	public function die( $message = '' ) {
		if ( empty( $message ) ) {
			$message = __( 'Sorry, you do not have permission to view this page', 'sunshine-photo-cart' );
		}
		wp_die( esc_html( $message ) );
	}

	/*
	public function set_gallery( $gallery ) {
		$gallery = sunshine_get_gallery( $gallery );
		if ( empty( $gallery ) ) {
			return;
		}
		$this->current_gallery = $gallery;
	}
	*/

	public function set_last_viewed_gallery( $gallery_id ) {
		SPC()->session->set( 'last_gallery', $gallery_id );
	}

	public function is_image() {
		if ( ! empty( $this->current_image ) ) {
			return true;
		}
		return false;
	}

	public function is_gallery() {
		if ( empty( $this->current_image ) && ! empty( $this->current_gallery ) ) {
			return true;
		}
		return false;
	}

	public function is_order() {
		if ( ! empty( $this->current_order ) ) {
			return true;
		}
		return false;
	}

	public function is_store() {
		global $wp_query;
		if ( ! empty( $wp_query->query ) && array_key_exists( SPC()->get_option( 'endpoint_store', 'store' ), $wp_query->query ) ) {
			return true;
		}
		return false;
	}

	public function is_search() {
		if ( isset( $_GET['sunshine_search'], $_GET['sunshine_search_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['sunshine_search_nonce'] ) ), 'sunshine_search' ) ) {
			return true;
		}
		return false;
	}

	public function image_permalink( $url, $post_id ) {

		// See if we are in a current gallery
		if ( $this->is_gallery() ) {

		}

		// Get current gallery image IDs

		// If in the list of gallery IDs, then build off this gallery URL base

		$post_obj = get_post( $post_id );

		if ( empty( $post_obj ) ) {
			return $url;
		}

		$parent = get_post( $post_obj->post_parent );
		if ( 2 == 1 ) {
			$url = trailingslashit( get_permalink( $parent ) . '/' . $post_obj->post_name );
		}

		return $url;

	}

	function admin_bar() {
		if ( ! current_user_can( 'sunshine_manage_options' ) ) {
			show_admin_bar( apply_filters( 'sunshine_admin_bar', false ) );
		}
	}

	function require_login() {

		if ( is_sunshine_page( 'account' ) && ! is_user_logged_in() && ! isset( $_GET['key'] ) ) {
			wp_safe_redirect( apply_filters( 'sunshine_login_url', wp_login_url( sunshine_current_url( false ) ) ) );
			exit;
		}

	}

	function the_title( $title, $id = '' ) {
		global $post;

		/*
		if ( ! in_the_loop() && $id == SPC()->get_option( 'page_cart' ) && SPC()->get_option( 'theme' ) == 'theme' ) {
			$count = SPC()->cart->get_item_count();
			$title .= ' <span class="sunshine-count sunshine-cart-count">' . $count . '</span>';
		}
		*/

		/*
		if ( isset( $_GET['sunshine_search'] ) && in_the_loop() && $id == SPC()->get_option( 'page' ) ) {
			$title = __( 'Search for','sunshine-photo-cart' ).' "'.sanitize_text_field( $_GET['sunshine_search'] ).'"';
		}
		*/

		return $title;
	}

	function protected_title_format( $format, $post ) {
		if ( $post->post_type == 'sunshine-gallery' ) {
			$format = '%s';
		}
		return $format;
	}

	function private_title_format( $format, $post ) {
		if ( $post->post_type == 'sunshine-gallery' ) {
			$format = '%s';
		}
		return $format;
	}

	function disable_comments( $open, $post_id ) {
		$post = get_post( $post_id );
		if ( empty( $post ) ) {
			return $open;
		}
		if ( $post->post_type == 'attachment' && $post->post_parent && get_post_type( $post->post_parent ) == 'sunshine-gallery' ) {
			// Photo comments only go through sunshine_modal_add_comment, which checks gallery access.
			// Closed here so WordPress's own comment form and REST API can't skip those checks.
			return false;
		} elseif ( $post->post_type == 'sunshine-order' ) {
			return false; // No comments on any order
		}
		return $open;
	}

	public function enqueue_scripts() {

		wp_register_style( 'sunshine-photo-cart', SUNSHINE_PHOTO_CART_URL . 'assets/css/sunshine.css', '', SUNSHINE_PHOTO_CART_VERSION );
		wp_register_style( 'sunshine-photo-cart-icons', SUNSHINE_PHOTO_CART_URL . 'assets/css/icons.css', '', SUNSHINE_PHOTO_CART_VERSION );
		wp_add_inline_style( 'sunshine-photo-cart-icons', sunshine_icons_font_css() );

		if ( is_sunshine() ) {

			if ( empty( SPC()->get_option( 'disable_sunshine_css' ) ) || ! SPC()->get_option( 'disable_sunshine_css' ) ) {
				wp_enqueue_style( 'sunshine-photo-cart' );
				wp_enqueue_style( 'sunshine-photo-cart-icons' );
				$theme = sunshine_get_current_theme();
				if ( $theme != 'theme' ) {
					$css_file = SUNSHINE_PHOTO_CART_URL . 'themes/' . $theme . '/style.css';
					wp_enqueue_style( 'sunshine-photo-cart-' . $theme, $css_file );
				}
			}

			wp_enqueue_script( 'sunshine-photo-cart', SUNSHINE_PHOTO_CART_URL . 'assets/js/sunshine.js', array( 'jquery' ), SUNSHINE_PHOTO_CART_VERSION, true );
			// Build favorites data for the tray widget.
			$favorites_data = array();
			foreach ( SPC()->customer->get_favorite_ids() as $fav_id ) {
				$src = wp_get_attachment_image_url( $fav_id, 'sunshine-thumbnail' );
				if ( $src ) {
					$favorites_data[] = array(
						'id'  => $fav_id,
						'src' => $src,
					);
				}
			}

			wp_localize_script(
				'sunshine-photo-cart',
				'sunshine_photo_cart',
				array(
					'ajax_url'             => admin_url( 'admin-ajax.php' ),
					'security'             => wp_create_nonce( 'sunshinephotocart' ),
					'cart_url'             => sunshine_get_page_permalink( 'cart' ),
					'checkout_url'         => sunshine_get_page_permalink( 'checkout' ),
					'favorites_url'        => sunshine_get_page_permalink( 'favorites' ),
					'favorites'            => $favorites_data,
					'is_logged_in'         => is_user_logged_in() ? 1 : 0,
					'guest_favorites_mode' => ( ! is_user_logged_in() && SPC()->get_option( 'enable_guest_favorites' ) && SPC()->session->get( 'guest_favorites_mode' ) ) ? 1 : 0,
					'lang'                 => array(
						'error'                   => __( 'Sorry, there was an error with your request', 'sunshine-photo-cart' ),
						'max_images'              => __( 'You have already selected the maximum number of photos allowed', 'sunshine-photo-cart' ),
						'view_cart'               => __( 'View Cart', 'sunshine-photo-cart' ),
						'guest_favorites_message' => __( 'Create an account to save your favorites permanently', 'sunshine-photo-cart' ),
						'guest_favorites_notice'  => __( 'Your selections will only be saved for this browser session. To save them permanently, <a href="#" id="sunshine--guest-to-signup">create an account</a>.', 'sunshine-photo-cart' ),
						'continue_as_guest'       => __( 'Continue as guest', 'sunshine-photo-cart' ),
						'already_have_account'    => __( 'I already have an account', 'sunshine-photo-cart' ),
						'back_to_signup'          => __( 'Back to sign up', 'sunshine-photo-cart' ),
						'continue'                => __( 'I understand, continue', 'sunshine-photo-cart' ),
					),
				)
			);

			/*
			if ( is_sunshine_page( 'checkout' ) ) {
				wp_enqueue_script( 'sunshine-photo-cart-checkout', SUNSHINE_PHOTO_CART_URL . 'assets/js/checkout.js', array( 'jquery' ), SUNSHINE_PHOTO_CART_VERSION, true );
				wp_localize_script(
					'sunshine-photo-cart-checkout',
					'sunshine_photo_cart_checkout',
					array(
						'ajax_url' => admin_url( 'admin-ajax.php' ),
						'security' => wp_create_nonce( 'sunshinephotocartcheckout' ),
					)
				);
			}
			*/

			// Load masonry if needed
			if ( is_sunshine() && ( SPC()->get_option( 'gallery_layout' ) == 'masonry' || SPC()->get_option( 'image_layout' ) == 'masonry' ) ) {
				wp_enqueue_script( 'sunshine-photo-cart-masonry', SUNSHINE_PHOTO_CART_URL . 'assets/js/masonry.js', '', SUNSHINE_PHOTO_CART_VERSION, true );
				wp_localize_script(
					'sunshine-photo-cart-masonry',
					'sunshine_photo_cart_masonry',
					array(
						'gallery' => ( SPC()->get_option( 'gallery_layout' ) == 'masonry' ) ? 1 : 0,
						'image'   => ( SPC()->get_option( 'image_layout' ) == 'masonry' ) ? 1 : 0,
					)
				);
			}

			do_action( 'sunshine_enqueue_scripts' );

		}

	}

	// Add to body_class
	function body_class( $classes ) {
		if ( is_sunshine() ) {
			$classes[] = 'sunshine-photo-cart';
		}
		if ( SPC()->get_option( 'dark_mode' ) ) {
			$classes[] = 'sunshine--dark';
		}
		if ( SPC()->get_option( 'checkout_standalone' ) && is_sunshine_page( 'checkout' ) ) {
			$classes[] = 'sunshine--checkout--standalone';
		}
		return $classes;
	}

	function build_main_menu( $menu ) {

		if ( is_sunshine_page( 'checkout' ) && SPC()->get_option( 'checkout_standalone' ) && ! $this->is_order() ) {
			return false;
		}

		if ( is_user_logged_in() ) {
			$menu[110] = array(
				'name'  => __( 'Logout', 'sunshine-photo-cart' ),
				'url'   => sunshine_get_account_endpoint_url( 'logout' ),
				'class' => 'sunshine--logout',
			);

			$selected = '';
			if ( is_sunshine_page( 'account' ) ) {
				$selected = ' sunshine--selected';
			}
			$menu[100] = array(
				'name'  => get_the_title( SPC()->get_option( 'page_account' ) ),
				'url'   => sunshine_get_page_permalink( 'account' ),
				'class' => 'sunshine--account' . $selected,
			);

		} else {
			$menu[100] = array(
				'name'    => __( 'Login', 'sunshine-photo-cart' ),
				'url'     => sunshine_get_account_endpoint_url( 'login' ),
				'class'   => 'sunshine--login',
				'a_class' => 'sunshine--open-modal',
				'attr'    => array(
					'data-hook'     => 'login',
					'aria-haspopup' => 'dialog',
				),
			);
			if ( ! SPC()->get_option( 'disable_signup', false ) ) {
				$menu[110] = array(
					'name'    => __( 'Sign Up', 'sunshine-photo-cart' ),
					'url'     => '#signup',
					'class'   => 'sunshine--signup',
					'a_class' => 'sunshine--open-modal',
					'attr'    => array(
						'data-hook'     => 'signup',
						'aria-haspopup' => 'dialog',
					),
				);
			}
		}

		if ( SPC()->get_option( 'page_favorites' ) && SPC()->get_option( 'enable_favorites' ) ) {
			$favorites_count = SPC()->customer->get_favorite_count();
			$count           = $favorites_count > 0 ? '<span class="sunshine--count sunshine--favorites--count">' . $favorites_count . '</span>' : '';

			$selected = '';
			if ( is_sunshine_page( 'favorites' ) ) {
				$selected = ' sunshine--selected';
			}
			$menu[25] = array(
				'name'    => get_the_title( SPC()->get_option( 'page_favorites' ) ),
				'after_a' => $count,
				'url'     => sunshine_get_page_permalink( 'favorites' ),
				'class'   => 'sunshine--favorites' . $selected,
			);
		}

		if ( empty( SPC()->get_option( 'hide_galleries_link' ) ) || SPC()->get_option( 'hide_galleries_link' ) != 1 ) {

			$selected = '';
			if ( is_sunshine_page( 'home' ) ) {
				$selected = ' sunshine--selected';
			}
			$menu[10] = array(
				'name'  => get_the_title( sunshine_get_page( 'home' ) ),
				'url'   => sunshine_get_page_permalink( 'home' ),
				'class' => 'sunshine--galleries' . $selected,
			);

			if ( ( $this->is_gallery() || $this->is_image() ) && SPC()->store_enabled() && $this->current_gallery->can_purchase() ) {
				$selected = '';
				if ( $this->is_store() ) {
					$selected = ' sunshine--selected';
				}
				$menu[15] = array(
					'name'  => __( 'Store', 'sunshine-photo-cart' ),
					'url'   => $this->current_gallery->get_store_url(),
					'class' => 'sunshine--store' . $selected,
				);
			}
		}

		if ( ! SPC()->get_option( 'proofing', false ) ) {

			$cart_count = '';
			$cart_count = '<span class="sunshine--count sunshine--cart--count">' . SPC()->cart->get_item_count() . '</span>';

			$selected = '';
			$menu[40] = array(
				'name'    => get_the_title( sunshine_get_page( 'cart' ) ),
				'url'     => sunshine_get_page_permalink( 'cart' ),
				'class'   => 'sunshine--cart',
				'after_a' => $cart_count,
			);

			$selected = '';
			if ( is_sunshine_page( 'checkout' ) ) {
				$selected = ' sunshine--selected';
			}
			$menu[50] = array(
				'name'  => get_the_title( sunshine_get_page( 'checkout' ) ),
				'url'   => sunshine_get_page_permalink( 'checkout' ),
				'class' => 'sunshine--checkout' . $selected,
			);

		}

		return $menu;
	}

	function build_image_menu( $menu, $image ) {

		if ( $this->is_image() ) {
			$menu[0] = array(
				'name'  => __( 'Return to gallery', 'sunshine-photo-cart' ),
				'class' => 'sunshine--return',
				'url'   => $image->get_gallery()->get_permalink(),
			);
		}

		if ( SPC()->get_option( 'enable_favorites' ) && $image->allow_favorites() ) {
			// Always use sunshine--add-to-favorites; JS handles guest flow.
			$menu[10] = array(
				/* translators: %s: image name */
				'name'    => sprintf( __( 'Favorite: %s', 'sunshine-photo-cart' ), $image->get_name() ),
				'class'   => 'sunshine--favorite',
				'a_class' => 'sunshine--add-to-favorites',
				'attr'    => array(
					'data-image-id' => $image->get_id(),
				),
			);
		}

		if ( $image->can_purchase() && ! SPC()->get_option( 'proofing', false ) ) {
			if ( SPC()->get_option( 'products_require_account' ) && ! is_user_logged_in() ) {
				$menu[20] = array(
					/* translators: %s: image name */
					'name'    => sprintf( __( 'Purchase options: %s', 'sunshine-photo-cart' ), $image->get_name() ),
					'class'   => 'sunshine--purchase',
					'a_class' => 'sunshine--open-modal',
					'attr'    => array(
						'data-image-id' => $image->get_id(),
						'data-hook'     => 'require_login',
						'data-reason'   => 'products_require_account',
						'aria-haspopup' => 'dialog',
					),
				);
			} else {
				$menu[20] = array(
					/* translators: %s: image name */
					'name'    => sprintf( __( 'Purchase options: %s', 'sunshine-photo-cart' ), $image->get_name() ),
					'class'   => 'sunshine--purchase',
					'a_class' => 'sunshine--open-modal',
					'attr'    => array(
						'data-image-id' => $image->get_id(),
						'data-hook'     => 'add_to_cart',
						'aria-haspopup' => 'dialog',
					),
				);
			}
		}

		if ( $image->allow_comments() ) {
			$after_a       = '';
			$comment_count = $image->get_comment_count();
			if ( $comment_count > 0 ) {
				$after_a = '<span class="sunshine--count sunshine--comment-count">' . esc_html( $comment_count ) . '</span>';
			}
			$menu[30] = array(
				/* translators: %s: image name */
				'name'    => sprintf( __( 'Comments: %s', 'sunshine-photo-cart' ), $image->get_name() ),
				// 'url'     => $image->get_permalink() . '#comments',
				'class'   => 'sunshine--comments',
				'after_a' => $after_a,
				'a_class' => 'sunshine--open-modal',
				'attr'    => array(
					'data-image-id' => $image->get_id(),
					'data-hook'     => 'comments',
					'aria-haspopup' => 'dialog',
				),
			);
		}

		if ( SPC()->get_option( 'allow_image_sharing' ) && $image->allow_image_sharing() ) {
			$menu[50] = array(
				'name'    => __( 'Share', 'sunshine-photo-cart' ) . ': ' . $image->get_name(),
				// 'url'     => $image->get_permalink() . '#share',
				'class'   => 'sunshine--share',
				'a_class' => 'sunshine--open-modal',
				'attr'    => array(
					'data-image-id' => $image->get_id(),
					'data-hook'     => 'share',
					'aria-haspopup' => 'dialog',
				),
			);
		}

		// Kill image menu when viewing shared favorites with an access key (not the user's own favorites page)
		if ( ! $image->can_access() && ! empty( SPC()->session->get( 'favorite_key' ) ) && isset( $_GET['favorites_key'] ) ) {
			$menu = array();
		}

		return $menu;
	}

	function build_action_menu( $menu ) {

		if ( ( $this->is_image() || $this->is_gallery() ) && SPC()->store_enabled() && $this->current_gallery->can_purchase() ) {
			if ( ! SPC()->frontend->is_store() ) {
				$menu[10] = array(
					'name'  => __( 'Visit store', 'sunshine-photo-cart' ),
					'url'   => $this->current_gallery->get_store_url(),
					'class' => 'sunshine--gallery-store',
				);
			}
		}

		if ( ( $this->is_image() && $this->current_image->can_access() ) || $this->is_store() ) {

			$menu[1] = array(
				'name'  => __( 'Return to gallery', 'sunshine-photo-cart' ),
				'url'   => $this->current_gallery->get_permalink(),
				'class' => 'sunshine--gallery-return',
			);

		}

		if ( $this->is_gallery() && ! $this->is_search() && SPC()->get_option( 'allow_gallery_sharing' ) && $this->current_gallery->allow_gallery_sharing() && $this->current_gallery->can_access() ) {
			$menu[15] = array(
				'name'    => __( 'Share', 'sunshine-photo-cart' ),
				'class'   => 'sunshine--gallery-share',
				'a_class' => 'sunshine--open-modal',
				'attr'    => array(
					'data-gallery-id' => $this->current_gallery->get_id(),
					'data-hook'       => 'share',
					'aria-haspopup'   => 'dialog',
				),
			);
		}

		if ( $this->is_gallery() && $this->current_gallery->get_parent_gallery_id() && ! SPC()->get_option( 'hide_galleries_link' ) ) {
			$parent_gallery = $this->current_gallery->get_parent_gallery();
			if ( $parent_gallery->can_access() ) {
				$menu[2] = array(
					/* translators: %s is the parent gallery name */
					'name'  => sprintf( __( 'Return to %s', 'sunshine-photo-cart' ), $parent_gallery->get_name() ),
					'class' => 'sunshine--gallery-return',
					'url'   => $parent_gallery->get_permalink(),
				);
			}
		}

		if ( $this->is_search() && $this->is_gallery() ) {
			$menu[2] = array(
				/* translators: %s is the gallery name */
				'name'  => sprintf( __( 'Return to %s', 'sunshine-photo-cart' ), $this->current_gallery->get_name() ),
				'class' => 'sunshine--gallery-return',
				'url'   => $this->current_gallery->get_permalink(),
			);
		}

		if ( is_sunshine_page( 'favorites' ) ) {

			if ( SPC()->customer->has_favorites() ) {

				if ( ! SPC()->get_option( 'proofing', false ) ) {
					$menu[9] = array(
						'name'    => __( 'Add all to cart', 'sunshine-photo-cart' ),
						'class'   => 'sunshine--favorites-all',
						'a_class' => 'sunshine--open-modal',
						'attr'    => array(
							'data-hook'     => 'add_favorites_to_cart',
							'aria-haspopup' => 'dialog',
						),
					);
				}

				if ( SPC()->get_option( 'allow_image_sharing' ) && ( is_user_logged_in() || ! empty( sunshine_get_session_favorite_ids() ) ) ) {
					$menu[10] = array(
						'name'    => __( 'Share your favorites', 'sunshine-photo-cart' ),
						'class'   => 'sunshine--favorites-share',
						'a_class' => 'sunshine--open-modal',
						'attr'    => array(
							'data-hook' => 'share_favorites',
						),
					);
				}

				$url      = sunshine_get_page_url( 'favorites' );
				$url      = wp_nonce_url( $url, 'sunshine_clear_favorites', 'clear_favorites' );
				$menu[11] = array(
					'name'  => __( 'Clear all favorites', 'sunshine-photo-cart' ),
					'url'   => $url,
					'class' => 'sunshine--favorites-clear',
				);

			}

			$last_gallery = SPC()->session->get( 'last_gallery' );
			if ( ! empty( $last_gallery ) ) {
				$gallery = sunshine_get_gallery( $last_gallery );
				if ( empty( $gallery ) ) {
					return;
				}
				$url                  = $gallery->get_permalink();
				$current_gallery_page = SPC()->session->get( 'current_gallery_page' );
				if ( ! empty( $current_gallery_page ) ) {
					$url = add_query_arg( 'pagination', $current_gallery_page[1], $url );
				}
				$menu[12] = array(
					/* translators: %s is the gallery name */
					'name'  => sprintf( __( 'Return to gallery "%s"', 'sunshine-photo-cart' ), esc_html( $gallery->get_name() ) ),
					'class' => 'sunshine--gallery-return',
					'url'   => $url,
				);

			}
		}

		if ( $this->is_order() && ! SPC()->get_option( 'disable_invoice' ) ) {
			$menu[20] = array(
				'name'  => __( 'View invoice', 'sunshine-photo-cart' ),
				'class' => 'sunshine--icon--purchase-order',
				'url'   => $this->current_order->get_invoice_permalink(),
			);
		}

		return $menu;
	}

	function meta() {

		if ( ! SPC()->get_option( 'open_graph', false ) ) {
			return;
		}

		// TODO: Is this required now that we are using default attachment URL by WordPress? Can SEO plugins handle this?
		// Image page
		// Only for photos the visitor can open, and never the full-size original.
		if ( $this->is_image() && $this->current_image->can_access() ) {

			$image           = wp_get_attachment_image_src( $this->current_image->get_id(), apply_filters( 'sunshine_image_size', 'sunshine-large' ) );
			$image_mime_type = get_post_mime_type( $this->current_image->get_id() );

				/* translators: %1$s is the image name, %2$s is the site name */
			echo '<meta property="og:title" content="' . esc_attr( apply_filters( 'sunshine_open_graph_image_title', $this->current_image->get_name() . ' by ' . get_bloginfo( 'name' ) ) ) . '"/>';
			echo '<meta property="og:type" content="website"/>';
			echo '<meta property="og:url" content="' . esc_url( trailingslashit( get_permalink( $this->current_image->ID ) ) ) . '"/>';
			echo '<meta property="og:site_name" content="' . esc_attr( get_bloginfo( 'name' ) ) . '"/>';
			/* translators: %1$s is the gallery name, %2$s is the site name */
			echo '<meta property="og:description" content="' . esc_attr( sprintf( __( 'A photo from the gallery %1$s by %2$s', 'sunshine-photo-cart' ), wp_strip_all_tags( $this->current_image->gallery->get_name() ), get_bloginfo( 'name' ) ) ) . '"/>';
			if ( is_ssl() ) {
				$http_url = str_replace( 'https', 'http', $image[0] );
				echo '<meta property="og:image" content="' . esc_attr( $http_url ) . '"/>';
				echo '<meta property="og:image:url" content="' . esc_attr( $http_url ) . '"/>';
				echo '<meta property="og:image:secure_url" content="' . esc_attr( $image[0] ) . '"/>';
			} else {
				echo '<meta property="og:image" content="' . esc_attr( $image[0] ) . '"/>';
				echo '<meta property="og:image:url" content="' . esc_attr( $image[0] ) . '"/>';
			}
			echo '<meta property="og:image:type" content="' . esc_attr( $image_mime_type ) . '" />';
			echo '<meta property="og:image:height" content="' . esc_attr( $image[2] ) . '"/>';
			echo '<meta property="og:image:width" content="' . esc_attr( $image[1] ) . '"/>';

		} elseif ( $this->is_gallery() && $this->current_gallery->can_access() ) {

			$image_id = $this->current_gallery->get_featured_image_id();
			if ( $image_id ) {
				$image = wp_get_attachment_image_src( $image_id, apply_filters( 'sunshine_image_size', 'sunshine-large' ) );
				if ( $image ) {
					$image_mime_type = get_post_mime_type( $image_id );
					echo '<meta property="og:title" content="' . esc_attr( apply_filters( 'sunshine_open_graph_gallery_title', $this->current_gallery->get_name() . ' by ' . get_bloginfo( 'name' ) ) ) . '"/>';
					echo '<meta property="og:type" content="website"/>';
					echo '<meta property="og:url" content="' . esc_attr( trailingslashit( $this->current_gallery->get_permalink() ) ) . '"/>';
					echo '<meta property="og:image" content="' . esc_attr( $image[0] ) . '"/>';
					echo '<meta property="og:image:height" content="' . esc_attr( $image[2] ) . '"/>';
					echo '<meta property="og:image:width" content="' . esc_attr( $image[1] ) . '"/>';
					echo '<meta property="og:image:type" content="' . esc_attr( $image_mime_type ) . '" />';
					echo '<meta property="og:site_name" content="' . esc_attr( get_bloginfo( 'name' ) ) . '"/>';
					/* translators: %1$s is the gallery name, %2$s is the site name */
					echo '<meta property="og:description" content="' . esc_attr( sprintf( __( 'Photo gallery %1$s by %2$s', 'sunshine-photo-cart' ), get_the_title( $this->current_gallery->post_parent ), get_bloginfo( 'name' ) ) ) . '"/>';
				}
			}
		}

	}

	function head() {

		// Block search engines from all orders.
		if ( $this->is_order() ) {
			echo '<meta name="robots" content="noindex" />';
		}
		// Block search engines going to galleries if selected.
		if ( ! empty( SPC()->get_option( 'hide_galleries' ) ) && $this->is_gallery() ) {
			echo '<meta name="robots" content="noindex" />';
		}

	}

	function custom_css() {
		$css = SPC()->get_option( 'css' );
		if ( $css && is_sunshine() ) {
			echo '<style id="sunshine--custom-css">';
			$css = wp_strip_all_tags( $css );
			echo esc_attr( $css );
			echo '</style>';
		}
	}

	/**
	 * The selection tray is for picking photos. On cart, checkout, account, order and terms pages
	 * there are none to pick, and it covers the totals. Favorites already shows the same photos.
	 *
	 * @return bool
	 */
	private function show_selection_tray() {
		if ( ! SPC()->get_option( 'enable_selection_tray' ) || ! is_sunshine() || $this->is_order() ) {
			return false;
		}
		foreach ( array( 'favorites', 'cart', 'checkout', 'account', 'terms' ) as $page ) {
			if ( is_sunshine_page( $page ) ) {
				return false;
			}
		}
		return true;
	}

	public function selection_tray_widget() {
		if ( $this->show_selection_tray() ) {
			$position = SPC()->get_option( 'selection_tray_position', 'bottom_right' );
			if ( $position === 'before_content' ) {
				$position = 'bottom_right';
			}
			$favorites_url = sunshine_get_page_permalink( 'favorites' );
			?>
			<div id="sunshine--selection-tray-widget" class="sunshine--selection-tray-<?php echo esc_attr( $position ); ?>">
				<button id="sunshine--selection-tray-widget--minimize" title="<?php esc_attr_e( 'Minimize', 'sunshine-photo-cart' ); ?>"></button>
				<div id="sunshine--selection-tray-widget--header">
					<a href="<?php echo esc_url( $favorites_url ); ?>" id="sunshine--selection-tray-widget--title"><?php esc_html_e( 'Favorites', 'sunshine-photo-cart' ); ?> (<span id="sunshine--selection-tray-widget--count">0</span>)</a>
				</div>
				<div id="sunshine--selection-tray-widget--images"></div>
			</div>
			<button id="sunshine--selection-tray-minimized" title="<?php esc_attr_e( 'Show favorites', 'sunshine-photo-cart' ); ?>">
				<span id="sunshine--selection-tray-minimized--count">0</span>
			</button>
			<?php
		}
	}

	public function version_output() {
		if ( is_sunshine() ) {
			echo '<!-- Powered by Sunshine Photo Cart ' . esc_attr( SUNSHINE_PHOTO_CART_VERSION ) . ' -->';
		}
	}

	function can_view_gallery() {
		if ( $this->current_gallery && $this->current_gallery->post_status == 'private' && ! current_user_can( 'sunshine_manage_options' ) ) {
			$allowed_users = get_post_meta( $this->current_gallery->ID, 'sunshine_gallery_private_user' );
			if ( ! in_array( $current_user->ID, $allowed_users ) ) {
				wp_safe_redirect( add_query_arg( 'sunshine_login_notice', 'private_gallery', wp_login_url( sunshine_current_url( false ) ) ) );
				exit;
			}
		}
		if ( $this->current_gallery && $this->current_gallery->get_access_type() == 'account' && ! is_user_logged_in() ) {
			wp_safe_redirect( add_query_arg( 'sunshine_login_notice', 'gallery_requires_login', sunshine_get_page_url( 'account' ) ) );
			exit;
		}
	}

	function can_view_image() {
		if ( $this->is_image() && ! $this->current_image->can_view() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to view this image', 'sunshine-photo-cart' ), esc_html__( 'Access denied', 'sunshine-photo-cart' ), array( 'back_link' => true ) );
			exit;
		}
	}

	function can_view_order( $order_id = '' ) {
		if ( ! empty( $this->current_order ) ) {
			return $this->current_order->can_access();
		}
		return false;
	}

	function can_use_cart() {

		if ( ( ! empty( SPC()->get_option( 'proofing', false ) ) && SPC()->get_option( 'proofing', false ) ) && ( is_page( SPC()->get_option( 'page_cart' ) ) || is_page( SPC()->get_option( 'page_checkout' ) ) ) ) {
			wp_safe_redirect( get_permalink( SPC()->get_option( 'page' ) ) );
			exit;
		}

	}

	function hide_order_comments( $template ) {
		global $post;
		if ( $post->post_type == 'sunshine-order' ) {
			return;
		}
		return $template;
	}

	function remove_image_commenting( $open, $post_id ) {
		global $post;
		if ( $post->post_type == 'attachment' ) {
			return false;
		}
		return $open;
	}

	function remove_parent_classes( $class ) {
		return ( $class == 'current_page_item' || $class == 'current_page_parent' || $class == 'current_page_ancestor' || $class == 'current-menu-item' ) ? false : true;
	}

	function add_class_to_wp_nav_menu( $classes, $item ) {

		switch ( get_post_type() ) {
			case 'sunshine-gallery':
				$classes = array_filter( $classes, array( $this, 'remove_parent_classes' ) );
				if ( $item->object_id == SPC()->get_option( 'page' ) ) {
					$classes[] = 'current_page_parent';
				}
				break;
			case 'sunshine-order':
				$classes = array_filter( $classes, array( $this, 'remove_parent_classes' ) );
				if ( $item->object_id == SPC()->get_option( 'page' ) ) {
					$classes[] = 'current_page_parent';
				}
				break;
		}
		return $classes;
	}

	function remove_canonical() {
		if ( $this->is_gallery() ) {
			remove_action( 'wp_head', 'rel_canonical' );
		}
	}

	function disable_prev_next( $output, $format, $link, $post, $adjacent ) {
		if ( ! empty( $post ) && $post->post_type == 'sunshine-order' ) {
			return false;
		}
		return $output;
	}

	/**
	 * Is this a request for an order's invoice, from someone who may see it.
	 *
	 * @param SPC_Order $order The order.
	 * @return bool
	 */
	private function can_view_invoice( $order ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- A link from an email can't have a nonce, the invoice key takes its place.
		return isset( $_GET['order_invoice'] ) && is_string( $_GET['order_invoice'] ) && ! SPC()->get_option( 'disable_invoice' ) && $order->can_access_invoice( sanitize_text_field( wp_unslash( $_GET['order_invoice'] ) ) );
		// phpcs:enable
	}

	function order_invoice_pdf() {

		if ( $this->is_order() && $this->can_view_invoice( $this->current_order ) ) {

			$this->no_cache();

			// Template has been fully escaped by the previous functions used to build this massive HTML string.
			echo sunshine_get_template( 'invoice/order', array( 'order' => $this->current_order ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			exit;

		}

	}

	/**
	 * A visitor opened a reopen link: remember it for this gallery in their session, then send
	 * them to the plain gallery address so the link isn't left in the address bar.
	 * A link that ended, was cancelled or doesn't match just lands on the plain address.
	 */
	public function process_reopen_link() {
		// A link from an email, so there is no nonce: the token itself is the secret.
		if ( ! isset( $_GET['sunshine_reopen'] ) || ! $this->is_gallery() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$gallery = $this->current_gallery;
		$token   = sanitize_text_field( wp_unslash( $_GET['sunshine_reopen'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $gallery->get_reopen_link( $token ) ) {
			$reopened = SPC()->session->get( 'reopened_galleries' );
			if ( ! is_array( $reopened ) ) {
				$reopened = array();
			}
			$reopened[ $gallery->get_id() ] = $token;
			// New session ID once a link opens something, so an ID known beforehand is worth nothing.
			SPC()->session->regenerate_id( true );
			SPC()->session->set( 'reopened_galleries', $reopened );
		}
		wp_safe_redirect( $gallery->get_permalink() );
		exit;
	}

	/*
	Password shortcode: Find a gallery with this password and redirect
	*/
	public function process_password() {

		if ( ! isset( $_POST['sunshine_password'] ) || ! wp_verify_nonce( $_POST['sunshine_password_nonce'], 'sunshine_password' ) ) {
			return false;
		}

		$password = sanitize_text_field( $_POST['sunshine_password'] );

		$galleries = ( '' === $password ) ? array() : sunshine_get_galleries(
			array(
				'meta_query' => array(
					array(
						'key'   => 'password',
						'value' => $password,
					),
				),
			),
			'all'
		);
		// The database match ignores letter case, so confirm the password exactly.
		$gallery = ! empty( $galleries ) ? array_shift( $galleries ) : false;
		$matches = $gallery && hash_equals( (string) $gallery->get_password(), $password );

		if ( ! sunshine_allow_guess( 'gallery_password', 10, 15 * MINUTE_IN_SECONDS, $matches ) ) {
			SPC()->notices->add( __( 'Too many incorrect attempts, please try again later', 'sunshine-photo-cart' ), 'error' );
			wp_safe_redirect( add_query_arg( 'access', time(), sanitize_url( $_POST['_wp_http_referer'] ) ) );
			exit;
		}

		if ( $matches ) {
			$password_galleries = SPC()->session->get( 'gallery_passwords' );
			if ( is_array( $password_galleries ) ) {
				$password_galleries[] = $gallery->get_id();
			} else {
				$password_galleries = array( $gallery->get_id() );
			}
			// New session ID once a password unlocks something, so an ID known beforehand is worth nothing.
			SPC()->session->regenerate_id( true );
			SPC()->session->set( 'gallery_passwords', $password_galleries );
			SPC()->log( 'Password access granted for ' . $gallery->get_name() );
			$redirect_url = $gallery->get_permalink();
			$redirect_url = add_query_arg( 'access', time(), $redirect_url );
			wp_safe_redirect( $redirect_url );
			exit;
		} else {
			SPC()->notices->add( __( 'No gallery found with that password', 'sunshine-photo-cart' ), 'error' );
			$redirect_url = sanitize_url( $_POST['_wp_http_referer'] );
			$redirect_url = add_query_arg( 'access', time(), $redirect_url );
			wp_safe_redirect( $redirect_url );
			exit;
		}

	}

	function process_access() {

		if ( ! isset( $_POST['sunshine_gallery_access'] ) || ! isset( $_POST['sunshine_gallery_id'] ) ) {
			return false;
		}

		// Verify nonce
		if ( ! wp_verify_nonce( $_POST['sunshine_gallery_access'], 'sunshine_gallery_access' ) ) {
			SPC()->notices->add( __( 'Invalid submission', 'sunshine-photo-cart' ), 'error' );
			SPC()->log( 'Invalid gallery password submission' );
			return;
		}

		$redirect   = false;
		$gallery_id = intval( $_POST['sunshine_gallery_id'] );
		$gallery    = sunshine_get_gallery( $gallery_id );

		// Terms, and the email that goes with them, are checked before anything is saved, so a right password alone opens nothing.
		$terms_required = ! empty( $gallery ) && $gallery->terms_required();
		$terms_email    = '';
		if ( $terms_required ) {
			if ( 'publish' !== $gallery->get_data_value( 'post_status' ) || ! $gallery->can_view() || ( $gallery->is_expired() && ! $gallery->has_reopened_sub_gallery() ) || ( 'account' === $gallery->get_access_type() && ! is_user_logged_in() ) ) {
				SPC()->notices->add( __( 'Invalid gallery', 'sunshine-photo-cart' ), 'error' );
				return;
			}
			if ( sunshine_is_rate_limited( 'gallery_terms', 200 ) ) {
				SPC()->notices->add( __( 'Too many attempts, please try again later', 'sunshine-photo-cart' ), 'error' );
				return;
			}
			if ( empty( $_POST['sunshine_gallery_terms'] ) ) {
				SPC()->notices->add( __( 'Please agree to the terms to view this gallery', 'sunshine-photo-cart' ), 'error' );
				return;
			}
			// The wording changed after the form was shown, so they never saw what they would be agreeing to.
			if ( ! isset( $_POST['sunshine_gallery_terms_version'] ) || sanitize_text_field( wp_unslash( $_POST['sunshine_gallery_terms_version'] ) ) !== sunshine_get_gallery_terms_version() ) {
				SPC()->notices->add( __( 'The terms changed since this page loaded. Please read them again.', 'sunshine-photo-cart' ), 'error' );
				return;
			}
			if ( sunshine_gallery_terms_ask_email() && ! sunshine_get_known_visitor_email() ) {
				$terms_email = isset( $_POST['sunshine_gallery_email'] ) ? sunshine_normalize_email( wp_unslash( $_POST['sunshine_gallery_email'] ) ) : '';
				if ( ! is_email( $terms_email ) ) {
					SPC()->notices->add( __( 'Not a valid email address', 'sunshine-photo-cart' ), 'error' );
					return;
				}
			}
		}

		if ( isset( $_POST['sunshine_gallery_password'] ) ) {

			// Check password against gallery
			if ( empty( $gallery ) ) {
				SPC()->notices->add( __( 'Invalid gallery', 'sunshine-photo-cart' ), 'error' );
				SPC()->log( 'Invalid gallery password submission: gallery not found' );
				return;
			}

			// An empty password never matches.
			$gallery_password   = (string) $gallery->get_password();
			$submitted_password = (string) wp_unslash( $_POST['sunshine_gallery_password'] );
			$matches            = '' !== $gallery_password && '' !== $submitted_password && hash_equals( $gallery_password, $submitted_password );

			if ( ! sunshine_allow_guess( 'gallery_password', 10, 15 * MINUTE_IN_SECONDS, $matches ) ) {
				SPC()->notices->add( __( 'Too many incorrect attempts, please try again later', 'sunshine-photo-cart' ), 'error' );
				SPC()->log( 'Gallery password submission blocked for ' . $gallery->get_name() . ': too many attempts' );
				return;
			}

			if ( ! $matches ) {
				SPC()->notices->add( __( 'Gallery access code is incorrect, please try again', 'sunshine-photo-cart' ), 'error' );
				SPC()->log( 'Invalid gallery password submission for ' . $gallery->get_name() . ': wrong password' );
				return;
			}

			// Add gallery id to list of allowed password galleries
			$password_galleries = SPC()->session->get( 'gallery_passwords' );
			if ( is_array( $password_galleries ) ) {
				$password_galleries[] = $gallery_id;
			} else {
				$password_galleries = array( $gallery_id );
			}
			// New session ID once a password unlocks something, so an ID known beforehand is worth nothing.
			SPC()->session->regenerate_id( true );
			SPC()->session->set( 'gallery_passwords', $password_galleries );
			SPC()->log( 'Password access granted for ' . $gallery->get_name() );
			$redirect = true;

		}

		if ( $terms_email && ! empty( $gallery ) && 'email' !== $gallery->get_access_type() ) {
			// The email was only asked for the terms record, so it isn't added to this gallery's
			// email list or passed to email marketing add-ons. It is remembered, so a gallery that
			// asks for an email lets them in and adds it there, as if they had typed it.
			SPC()->session->set( 'email', $terms_email );
		} elseif ( isset( $_POST['sunshine_gallery_email'] ) ) {

			$email = sunshine_normalize_email( wp_unslash( $_POST['sunshine_gallery_email'] ) );
			if ( $email ) {
				SPC()->session->set( 'email', $email );
				if ( sunshine_add_gallery_email( $gallery, $email ) ) {
					$redirect = true;
				}
			} else {
				SPC()->notices->add( __( 'Not a valid email address', 'sunshine-photo-cart' ), 'error' );
				SPC()->log( 'Invalid email address provided for ' . $gallery->get_name() . ': ' . sanitize_text_field( wp_unslash( $_POST['sunshine_gallery_email'] ) ) );
			}
		}

		if ( $terms_required ) {
			sunshine_add_rate_limit_attempt( 'gallery_terms', HOUR_IN_SECONDS );
			sunshine_record_gallery_terms_agreement( $gallery, $terms_email );
			$redirect = true;
		}

		if ( $redirect ) {
			if ( isset( $_POST['redirect_to'] ) ) {
				$redirect_url = sanitize_url( $_POST['redirect_to'] );
			} else {
				$redirect_url = $gallery->get_permalink();
			}
			$redirect_url = add_query_arg( 'access', time(), $redirect_url );
			wp_safe_redirect( $redirect_url );
			exit;
		}

	}

	public function check_account_endpoints() {
		global $wp_query;

		$logout_endpoint = SPC()->get_option( 'account_logout_endpoint', 'logout' );
		if ( isset( $wp_query->query_vars[ $logout_endpoint ] ) ) {
			SPC()->notices->add( __( 'You have been logged out', 'sunshine-photo-cart' ) );
			do_action( 'sunshine_logout' );
			wp_logout();
			wp_safe_redirect( apply_filters( 'sunshine_logout_redirect', sunshine_get_page_url( 'home' ) ) );
			exit;
		}
	}

	public function no_cache() {
		if ( ! is_sunshine() ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		// DONOTCACHEPAGE is only visible to caching plugins running inside PHP. Server
		// level caches sit in front of PHP and need response headers to skip a page.
		if ( $this->is_personal_page() ) {
			nocache_headers();
		}
	}

	/**
	 * Whether the current page shows content that belongs to one visitor only and must
	 * never be handed to the next visitor from a cache.
	 *
	 * @return bool
	 */
	public function is_personal_page() {
		global $post;

		// Any Sunshine page becomes personal once this visitor has something to remember,
		// such as a cart item, a favorite, or a gallery password they entered.
		if ( defined( 'SUNSHINE_SESSION_COOKIE' ) && isset( $_COOKIE[ SUNSHINE_SESSION_COOKIE ] ) ) {
			return true;
		}

		$personal_pages = apply_filters( 'sunshine_personal_pages', array( 'account', 'cart', 'checkout', 'favorites' ) );

		if ( ! empty( $post ) ) {
			foreach ( $personal_pages as $page ) {
				// Compared against the page ID rather than is_sunshine_page() so the order
				// received view of the checkout page is covered too.
				if ( SPC()->get_page( $page ) == $post->ID ) {
					return true;
				}
			}
		}

		return false;
	}

	public function post_thumbnail_size( $size, $post_id ) {
		// Check if the post type is the one you want to target.
		if ( get_post_type( $post_id ) === 'sunshine-gallery' ) {
			$size = 'sunshine-large'; // Replace with your desired image size.
		}

		return $size;
	}


}
?>
