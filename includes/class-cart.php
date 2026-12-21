<?php

class SPC_Cart {

	// Cart variables
	protected $cart                   = array();
	protected $cart_items             = array();
	protected $subtotal               = 0.00;
	protected $subtotal_tax           = 0.00;
	protected $shipping               = 0.00;
	protected $shipping_tax           = 0.00;
	protected $discounts              = array();
	protected $discount_names         = array();
	protected $discount               = 0.00;
	protected $discount_taxable_total = 0.00;
	protected $discount_tax           = 0.00;
	// protected $taxable     = 0.00;
	protected $tax_rate    = array();
	public $tax            = 0.00;
	protected $fees        = array();
	protected $use_credits = false;
	protected $credits     = 0;
	protected $total       = 0.00;

	// Works out the money; see SPC_Totals_Calculator.
	protected $calculator;

	// Whether this setup's totals are worked out. The Free payment method is only saved once
	// they are: the total read before that leaves out discounts, tax and fees.
	protected $totals_ready = false;

	// Checkout variables
	private $active_section;
	private $fields = array();
	private $delivery_method;
	private $shipping_method;
	private $payment_method;
	private $errors = array();
	private $data   = array();

	private $from_init = true;

	function __construct() {
		add_action( 'init', array( $this, 'setup' ), 5 );
		add_action( 'admin_init', array( $this, 'setup' ), 5 ); // So this fires during ajax requests
		add_action( 'sunshine_checkout_section_contact_process', array( $this, 'create_customer' ) );
		add_action( 'wp_ajax_nopriv_sunshine_checkout_init_order', array( $this, 'init_order' ), 1 );
		add_action( 'wp_ajax_sunshine_checkout_init_order', array( $this, 'init_order' ), 1 );
		add_action( 'wp', array( $this, 'process_payment' ), 5 );
		// add_action( 'wp', array( $this, 'order_retrieve' ), 5 );
	}

	public function add_error( $error ) {
		SPC()->notices->add( $error, 'error' );
		SPC()->log( 'Cart error: ' . $error );
		$this->errors[] = $error;
	}

	public function get_errors() {
		return $this->errors;
	}

	public function has_errors() {
		if ( ! empty( $this->get_errors() ) ) {
			return true;
		}
		return false;
	}

	public function setup( $force = false ) {

		if ( is_admin() && ! wp_doing_ajax() ) {
			return; // if in admin but not doing ajax, don't bother
		}

		$this->discount               = 0;
		$this->discount_taxable_total = 0;
		$this->totals_ready           = false;

		// Remember the tax context used by this item build. If resolving checkout state below
		// changes it, items need one corrective rebuild; repeated setup() calls in the same
		// request can otherwise keep the cached items.
		$item_delivery_method_id = $this->delivery_method ? $this->delivery_method->get_id() : false;
		$this->get_cart_items( $force );

		// Get any session saved data for the cart
		$this->setup_checkout_data();

		// With nothing in the cart and no checkout in progress there is nothing to price,
		// ship, tax or build a checkout form for. Everything below runs on every front end
		// request, so stopping here keeps ordinary pages off the shipping, payment and
		// checkout field code paths entirely.
		if ( ! $force && $this->is_empty() && empty( $this->data ) ) {
			return;
		}

		// Set delivery method
		$delivery_methods = sunshine_get_delivery_methods();
		if ( empty( $this->delivery_method ) ) {
			if ( array_key_exists( 'delivery_method', $this->data ) ) {

				$this->delivery_method = $this->resolve_delivery_method( $this->data['delivery_method'] );

				// Every pickup location is offered as its own choice at checkout, so completing
				// that step saves the pickup instance rather than the delivery method id. Put it
				// back into the shape the rest of the checkout expects, otherwise the delivery
				// method cannot be looked up at all and the order is treated as being shipped.
				if ( $this->delivery_method && $this->delivery_method->get_id() !== $this->data['delivery_method'] ) {
					$pickup_instance = $this->data['delivery_method'];
					$this->set_checkout_data_item( 'shipping_method', $pickup_instance );
					$this->data['shipping_method'] = $pickup_instance;
					$this->set_checkout_data_item( 'delivery_method', $this->delivery_method->get_id() );
					$this->data['delivery_method'] = $this->delivery_method->get_id();
				}
			} else {
				// Default to only option when there is 1
				if ( ! empty( $delivery_methods ) && count( $delivery_methods ) == 1 ) {
					$this->delivery_method = sunshine_get_delivery_method_by_id( array_key_first( $delivery_methods ) );
				}
			}
		}

		// Before the discounts: one with a minimum checks it against these prices and their tax.
		$resolved_delivery_method_id = $this->delivery_method ? $this->delivery_method->get_id() : false;
		if ( $item_delivery_method_id !== $resolved_delivery_method_id ) {
			$this->get_cart_items( true );
		}

		// Some shipping methods are only allowed when a discount is in the cart (free shipping
		// "Via Discount"), so the discounts have to be known before the allowed methods are.
		// Codes already in the cart are loaded first, so anything on the hook can see them.
		$this->load_discounts();
		if ( ! $this->is_empty() ) {
			do_action( 'sunshine_set_discounts' ); // Adds automatic discounts.
		}

		// Set shipping method. Pickup instances are stored as the shipping method too,
		// so re-hydrate from saved data regardless of needs_shipping().
		$allowed_shipping_methods = sunshine_get_allowed_shipping_methods();
		if ( ! empty( $allowed_shipping_methods ) && is_array( $allowed_shipping_methods ) ) {

			// If the cart no longer contains any product that requires shipping (e.g. the
			// customer removed the only print product, leaving digital-only items), remove any
			// previously selected shipping method so its fee is not carried into the totals.
			if ( ! empty( $this->data['shipping_method'] ) && ! $this->has_shippable_items() ) {
				SPC()->log( 'Cleared shipping method because the cart no longer contains any product requiring shipping: ' . $this->data['shipping_method'] );
				$this->set_checkout_data_item( 'shipping_method', '' );
				$this->data['shipping_method'] = '';
				$this->shipping_method         = '';
				$this->uncomplete_checkout_section( 'shipping_method' );
			}

			// If a shipping method was previously selected but is no longer among the
			// methods allowed for the current cart (e.g. the customer changed their cart
			// after selecting), clear the stale selection and re-open the shipping method
			// step so they must choose a valid one again.
			if ( ! empty( $this->data['shipping_method'] ) && ! array_key_exists( $this->data['shipping_method'], $allowed_shipping_methods ) ) {
				SPC()->log( 'Cleared stale shipping method no longer available for the current cart: ' . $this->data['shipping_method'] );
				$this->set_checkout_data_item( 'shipping_method', '' );
				$this->data['shipping_method'] = '';
				$this->shipping_method         = '';
				$this->uncomplete_checkout_section( 'shipping_method' );
			}

			if ( array_key_exists( 'shipping_method', $this->data ) && array_key_exists( $this->data['shipping_method'], $allowed_shipping_methods ) ) {
				$this->set_shipping_method( $this->data['shipping_method'] );
			} elseif ( $this->needs_shipping() && array_key_exists( 'shipping', $delivery_methods ) && $this->delivery_method && $this->delivery_method->get_id() === 'shipping' ) {
				// When the customer chose Ship and only one shipping rate is offered, pick it, as the
				// Shipping Method step does, so the order summary shows its price right away.
				// Pickup locations don't count: they are their own delivery method options.
				$ship_methods = sunshine_get_allowed_ship_to_address_methods( $allowed_shipping_methods );
				if ( 1 === count( $ship_methods ) ) {
					$this->set_shipping_method( reset( $ship_methods ) );
				}
			}
		}

		// Set payment method
		// Free is saved while there is nothing left to pay. Start from the method the customer
		// chose before that, so it and its fee come back if the total goes up again;
		// set_checkout_fields() saves Free again if there is still nothing to pay.
		if ( isset( $this->data['payment_method'] ) && 'free' === $this->data['payment_method'] && SPC()->session->get( 'checkout_payment_method_before_free' ) ) {
			$this->data['payment_method'] = SPC()->session->get( 'checkout_payment_method_before_free' );
		}
		if ( array_key_exists( 'payment_method', $this->data ) && SPC()->payment_methods->is_payment_method_allowed( $this->data['payment_method'] ) ) {
			$this->set_payment_method( $this->data['payment_method'] );
			$this->payment_method = sunshine_get_payment_method_by_id( $this->data['payment_method'] );
		} else {
			// Default to only option when there is 1.
			$payment_methods = sunshine_get_allowed_payment_methods();
			if ( ! empty( $payment_methods ) && count( $payment_methods ) == 1 ) {
				$this->set_payment_method( array_key_first( $payment_methods ) );
			}
		}

		$this->calculate_totals();

		// TODO: Do the rest on checkout page.
		$this->set_checkout_fields();

		// Drop completed flags for sections that no longer exist. Sections come and go as the
		// cart and the customer's choices change -- switching from Ship to Pickup removes the
		// shipping address step entirely -- and a leftover flag would let the checkout treat a
		// step the customer never actually filled in as done.
		$checkout_sections_completed = SPC()->session->get( 'checkout_sections_completed' );
		if ( ! empty( $checkout_sections_completed ) && is_array( $checkout_sections_completed ) ) {
			$still_exist = array_values( array_intersect( $checkout_sections_completed, array_keys( $this->fields ) ) );
			if ( count( $still_exist ) !== count( $checkout_sections_completed ) ) {
				SPC()->log( 'Cleared completed checkout sections that no longer apply: ' . json_encode( array_values( array_diff( $checkout_sections_completed, $still_exist ) ) ) );
				SPC()->session->set( 'checkout_sections_completed', $still_exist );
			}
		}

		// Set which section we are in
		if ( isset( $_GET['section'] ) ) {
			$this->active_section = $this->get_allowed_section( sanitize_key( $_GET['section'] ) );
		} elseif ( isset( $_POST['sunshine_checkout_section'] ) ) {
			// Check POST data for section (form submissions)
			$this->active_section = sanitize_key( $_POST['sunshine_checkout_section'] );
		}

		// If still no active section, start the customer at the first one they have not done.
		if ( empty( $this->active_section ) ) {
			$this->active_section = $this->get_first_incomplete_section();
		}

	}

	/**
	 * The first section the customer still needs to fill in, or an empty string once they are
	 * all done. A section with no fields can never be completed, so it is skipped rather than
	 * becoming a step the customer can never get past.
	 */
	private function get_first_incomplete_section() {
		foreach ( $this->fields as $section_id => $section ) {
			if ( sunshine_checkout_section_completed( $section_id ) ) {
				continue;
			}
			if ( empty( $section['fields'] ) ) {
				continue;
			}
			return $section_id;
		}
		return '';
	}

	/**
	 * The active section can be set from the URL, which otherwise lets a customer jump
	 * straight to a later step -- payment included -- without filling in the ones before it.
	 * Clamp the request back to the first step that still needs attention.
	 *
	 * @param string $requested_section Section id asked for in the request.
	 * @return string Section id to actually use, or an empty string if it is not a real section.
	 */
	private function get_allowed_section( $requested_section ) {

		$sections = array_keys( $this->fields );
		if ( ! in_array( $requested_section, $sections, true ) ) {
			return '';
		}

		$first_incomplete = $this->get_first_incomplete_section();

		// Nothing left outstanding, so they are free to go back and edit whatever they like.
		if ( empty( $first_incomplete ) ) {
			return $requested_section;
		}

		if ( array_search( $requested_section, $sections, true ) > array_search( $first_incomplete, $sections, true ) ) {
			return $first_incomplete;
		}

		return $requested_section;
	}

	/**
	 * Work out the cart's money, always in the same order of steps (see SPC_Totals_Calculator).
	 * Each step is where the add-on hooks for it run, the same as they always have.
	 *
	 * @return string The total.
	 */
	public function calculate_totals() {

		// 1. Lines (their line discounts and tax were worked out as each line was built), and
		// the chosen shipping, which codes covering shipping need to know.
		$this->start_calculator();

		// 2. Discount codes.
		$this->set_discounts();

		// 3. Tax on the items and shipping. Codes come off first unless discounts are after tax.
		$this->set_tax();

		// 4. Things that pay part of the order once discounts and tax are known, like gift cards.
		do_action( 'sunshine_cart_after_discounts_and_tax', $this );

		// 5. The payment method's fee, on what is still left to pay.
		$this->set_payment_method_fee();

		$this->totals_ready = true;

		// 6. Store credit and the total.
		return $this->get_total();

	}

	/**
	 * Start a new calculation from the cart's lines and chosen shipping.
	 */
	protected function start_calculator() {
		$this->calculator = new SPC_Totals_Calculator( $this->get_tax_rate() );
		$this->calculator->set_lines( $this->is_empty() ? array() : $this->get_cart_items(), $this->get_shipping_for_totals() );
	}

	/**
	 * The calculator holding this cart's numbers, started if nothing has worked them out yet.
	 *
	 * @return SPC_Totals_Calculator
	 */
	public function get_calculator() {
		if ( empty( $this->calculator ) ) {
			$this->start_calculator();
		}
		return $this->calculator;
	}

	/**
	 * The chosen shipping as the calculator needs it.
	 *
	 * @return array price, tax and taxable.
	 */
	public function get_shipping_for_totals() {
		return array(
			'price'   => (float) $this->get_shipping(),
			'tax'     => (float) $this->get_shipping_tax(),
			'taxable' => ( $this->shipping_method && $this->shipping_method->is_taxable() ),
		);
	}

	/**
	 * What one of the cart's discount codes took off, or null when it is not one of them.
	 *
	 * @param int $discount_id Discount id.
	 * @return array|null amount and taxed (the part off taxed items and shipping).
	 */
	public function get_discount_breakdown( $discount_id ) {
		return $this->get_calculator()->get_code( $discount_id );
	}

	/**
	 * The payment method's fee, added once discounts, gift cards and store credit are known.
	 * Nothing left to pay means no card payment, so no fee.
	 */
	protected function set_payment_method_fee() {
		$this->remove_fee( 'payment_method' );
		if ( ! $this->payment_method ) {
			return;
		}
		if ( (float) $this->get_total() <= 0 ) {
			return;
		}
		$fee = $this->payment_method->get_fee();
		if ( ! empty( $fee ) ) {
			$this->add_fee( 'payment_method', $fee['amount'], $fee['name'] );
		}
	}

	// An alternate name for this to make it easier to understand elsewhere
	public function update() {
		// SPC()->session->set( 'checkout_data', $this->data );
		$this->setup( true );
	}

	public function setup_checkout_data() {
		$this->data = $this->get_checkout_data();
		if ( empty( $this->data ) ) {
			$this->data = array();
		}
	}

	public function get_cart() {
		if ( ! empty( $this->cart ) ) {
			return $this->cart;
		}
		if ( is_user_logged_in() ) {
			$cart = SPC()->customer->get_cart();
		} else {
			$cart = SPC()->session->get( 'cart' );
		}
		if ( ! empty( $cart ) ) {
			$this->cart = $cart;

			// Carts saved before hashes were unique can have lines that share one. Lines are
			// found by hash, so give each repeat its own and save the cart.
			$hashes      = array();
			$made_unique = false;
			foreach ( $this->cart as $key => $item ) {
				if ( empty( $item['hash'] ) || isset( $hashes[ $item['hash'] ] ) ) {
					$this->cart[ $key ]['hash'] = md5( uniqid( '', true ) . $item['product_id'] . $item['qty'] );
					$made_unique                = true;
				}
				$hashes[ $this->cart[ $key ]['hash'] ] = true;
			}
			if ( $made_unique ) {
				$this->update_cart();
			}
		}
		return $this->cart;
	}

	public function get_cart_items( $refresh = false ) {

		$this->get_cart();

		if ( empty( $this->cart ) ) {
			return false;
		}

		// Return already set data so we don't run this more than necessary
		if ( ! empty( $this->cart_items ) && ! $refresh ) {
			return $this->cart_items;
		}

		$final_contents = array();
		foreach ( $this->cart as $key => $item ) {
			$cart_item = new SPC_Cart_Item( $item );
			if ( empty( $cart_item->get_product() ) || $cart_item->get_price() === '' ) {
				unset( $this->cart[ $key ] );
				$this->update_cart();
				SPC()->notices->add( __( 'An item has been removed from your cart because it no longer exists', 'sunshine-photo-cart' ) );
			} elseif ( ! $cart_item->options_are_offered() ) {
				unset( $this->cart[ $key ] );
				$this->update_cart();
				SPC()->notices->add( __( 'An item has been removed from your cart because one of its options is no longer available', 'sunshine-photo-cart' ) );
			} elseif ( $cart_item->get_gallery() && ( ! $cart_item->get_gallery()->get_id() || 'publish' !== $cart_item->get_gallery()->get_data_value( 'post_status' ) || $cart_item->get_gallery()->is_expired_with_parents() ) ) {
				// The gallery (or one above it) expired, or the gallery was deleted, trashed or
				// unpublished, after the photo was added. Admins and visitors with a reopen link
				// keep the item.
				unset( $this->cart[ $key ] );
				$this->update_cart();
				SPC()->notices->add( __( 'An item has been removed from your cart because its gallery is no longer available', 'sunshine-photo-cart' ) );
			} else {
				$final_contents[] = $cart_item;
			}
		}

		$final_contents   = (array) apply_filters( 'sunshine_cart_items', $final_contents, $this );
		$this->cart_items = $final_contents;

		return $final_contents;
	}

	public function add_item( $product_id, $image_id = 0, $gallery_id = '', $price_level = '', $options = array(), $qty = 1, $comments = '', $overwrite = false, $meta = array() ) {

		if ( empty( $price_level ) ) {
			$price_level = sunshine_get_default_price_level_id();
		}

		$product = sunshine_get_product( intval( $product_id ), $price_level );
		if ( ! $product->exists() ) {
			SPC()->log( 'Item not added to cart because product does not exist: ' . $product_id );
			return false;
		}

		if ( ! $product->is_published() ) {
			SPC()->log( 'Item not added to cart because product is not published: ' . $product_id );
			return false;
		}

		if ( $product->get_price( $price_level ) === '' ) {
			SPC()->log( 'Item not added to cart because product has no price: ' . $product_id );
			return false;
		}

		$image   = '';
		$gallery = '';

		if ( $image_id ) {
			$image = sunshine_get_image( intval( $image_id ) );
			if ( ! $image->exists() ) {
				SPC()->log( 'Item not added to cart because image does not exist: ' . $image_id );
				return false;
			}
			$gallery = $image->get_gallery();
		} elseif ( $gallery_id ) {
			$gallery = sunshine_get_gallery( intval( $gallery_id ) );
		}

		// Sanity check: Make sure we can purchase this product and access this gallery it is tied to
		// A favorited image stays purchasable even if the gallery's password or email prompt has not been answered this session
		// An item for the whole gallery (no image) is allowed on a gallery whose photos are all in sub-galleries
		if ( ! $product->can_purchase() || ( $gallery && ! $gallery->can_purchase( $image && $image->is_favorite(), ! $image ) ) ) {
			SPC()->log( 'Item not added to cart because invalid purchase permissions for product or gallery' );
			return false;
		}

		// The photo itself has to be for sale. A file that is in no gallery never is.
		if ( $image && ( ! $gallery || ! $image->can_purchase() ) ) {
			SPC()->log( 'Item not added to cart because image is not for sale: ' . $image_id );
			return false;
		}

		// Multi-image products carry more photos in their options: no more than fit, and only ones the picker offers.
		if ( is_array( $options ) && ! empty( $options['images'] ) ) {
			$option_image_ids = sunshine_modal_get_add_to_cart_image_ids_from_option( $options['images'] );
			$image_count      = intval( $product->get_meta_value( 'image_count' ) );
			if ( $image_count > 0 ) {
				$option_image_ids = array_slice( $option_image_ids, 0, $image_count );
			}
			if ( sunshine_get_selectable_image_ids( $option_image_ids, $product_id, $gallery ? $gallery->get_id() : 0 ) !== $option_image_ids ) {
				SPC()->log( 'Item not added to cart because a selected image can not be used for it: ' . join( ', ', $option_image_ids ) );
				return false;
			}
			$options['images'] = $option_image_ids;
		}

		// The product window sends every text field, typed in or not. An option left empty was not
		// chosen, so it is not saved on the line (and is not charged for).
		if ( is_array( $options ) ) {
			foreach ( $options as $option_id => $option_value ) {
				if ( '' === $option_value || null === $option_value || array() === $option_value ) {
					unset( $options[ $option_id ] );
				}
			}
		}

		// Every chosen option has to be sold at this price level. One with no price here is not
		// offered, and would otherwise be added for free.
		if ( is_array( $options ) ) {
			foreach ( $options as $option_id => $option_value ) {
				if ( ! $product->option_is_offered( $option_id, $option_value, $price_level ) ) {
					SPC()->log( 'Item not added to cart because option ' . $option_id . ' is not sold at price level ' . $price_level . ' for product ' . $product_id );
					return false;
				}
			}
		}

		// A photo's line always uses the photo's own gallery, never the one named in the request.
		if ( $image ) {
			$gallery_id = $gallery ? $gallery->get_id() : '';
		}

		$this->get_cart();

		$item = array(
			'image_id'    => $image_id,
			'gallery_id'  => $gallery_id,
			// 'gallery_name' => $gallery->get_name(),
			'product_id'  => $product_id,
			// 'type' => $product->get_type(),
			// 'product_name' => $product->get_name(),
			'options'     => $options,
			// 'filename' => ( !empty( $image ) ) ? $image->get_file_name() : '',
			// 'image_name' => ( !empty( $image ) ) ? $image->get_name() : '',
			'price_level' => $price_level,
			'qty'         => ( $qty <= 0 ) ? 1 : $qty,
			'price'       => $product->get_price( $price_level ),
			// 'needs_shipping' => $product->needs_shipping(),
			// 'shipping' => $product->get_shipping(),
			'discount'    => 0,
			'comments'    => $comments,
			'meta'        => $meta,
			// Unique per line: two of the same product added in the same second are still two lines.
			'hash'        => md5( uniqid( '', true ) . $product_id . $qty ),
		);

		// $item = wp_parse_args( $options, $options_default );

		// If object already in cart, increase quantity of existing and not add
		if ( ! empty( $this->cart ) ) {
			foreach ( $this->cart as $key => &$cart_item ) {
				if ( $item['product_id'] == $cart_item['product_id'] ) {
					// If no image ID, then this is a gallery download or a general product and we are not checking for uniqueness.
					if ( empty( $item['image_id'] ) || empty( $cart_item['image_id'] ) ) {
						continue;
					}
					// If the image IDs are different, then this is a unique cart item.
					if ( ! empty( $item['image_id'] ) && ! empty( $cart_item['image_id'] ) && $item['image_id'] != $cart_item['image_id'] ) {
						continue;
					}
					// Check options
					if ( empty( $cart_item['options'] ) ) {
						$cart_item['options'] = array();
					}
					if ( empty( $item['options'] ) ) {
						$item['options'] = array();
					}
					// If the options are different, then this is a unique cart item.
					if ( json_encode( $item['options'] ) != json_encode( $cart_item['options'] ) ) {
						continue;
					}
					// If the meta is different, then this is a unique cart item.
					if ( json_encode( $item['meta'] ) != json_encode( $cart_item['meta'] ) ) {
						continue;
					}
					// If the comments are different, then this is a unique cart item.
					if ( ! empty( $item['comments'] ) && ! empty( $cart_item['comments'] ) && $item['comments'] != $cart_item['comments'] ) {
						continue;
					}
					// If the price level is different, then this is a unique cart item.
					if ( ! empty( $item['price_level'] ) && ! empty( $cart_item['price_level'] ) && $item['price_level'] != $cart_item['price_level'] ) {
						continue;
					}
					$this->remove_item( $key ); // Remove the existing item with old quantity
					if ( ! $overwrite ) {
						$item['qty'] = $cart_item['qty'] + $item['qty'];
						$this->remove_item( $key ); // Remove the existing item with old quantity
					}
				}
			}
		}

		// Don't let qty go over max quantity
		if ( $product->get_max_qty() && $item['qty'] > $product->get_max_qty() ) {
			$item['qty'] = $product->get_max_qty();
		}

		if ( $product->get_min_qty() && $item['qty'] < $product->get_min_qty() ) {
			$item['qty'] = $product->get_min_qty();
		}

		$item = apply_filters( 'sunshine_add_to_cart_item', $item );

		// Add item data to cart contents
		if ( ! empty( $item ) && $item['qty'] > 0 ) {
			$this->cart[] = $item;
		}

		$this->update_cart();
		$this->update();

		// A guest's gallery views are not remembered until they have a session, so make
		// sure the cart can link back to the gallery this item came from.
		if ( $gallery && ! SPC()->session->get( 'last_gallery' ) ) {
			SPC()->session->set( 'last_gallery', $gallery->get_id() );
		}

		do_action( 'sunshine_add_cart_item', $item );

		SPC()->log( 'Item added to cart: ' . json_encode( $item ) );

		return $item;

	}

	public function update_item( $key, $item ) {
		if ( array_key_exists( $key, $this->cart ) ) {
			// Newly picked photos for a multi-image product follow the same rules as in add_item().
			$current_image_ids = $this->cart[ $key ]['options']['images'] ?? array();
			if ( ! empty( $item['options']['images'] ) && $current_image_ids !== $item['options']['images'] ) {
				$item['options']['images'] = sunshine_get_selectable_image_ids( $item['options']['images'], $item['product_id'], $item['gallery_id'] );
			}
			$this->cart[ $key ] = $item;
			SPC()->log( 'Item updated in cart: ' . json_encode( $item ) );
			$this->update_cart();
		}
	}

	public function remove_item( $key ) {
		if ( array_key_exists( $key, $this->cart ) ) {
			$item = $this->cart[ $key ];
			unset( $this->cart[ $key ] );
			SPC()->log( 'Item removed from cart: ' . json_encode( $item ) );
			$this->update_cart();
		}
	}

	public function get_item_by_hash( $hash ) {
		if ( ! empty( $this->cart ) ) {
			foreach ( $this->cart as $key => $item ) {
				if ( $item['hash'] == $hash ) {
					return $item;
				}
			}
		}
		return false;
	}

	public function update_item_by_hash( $hash, $item ) {
		if ( ! empty( $this->cart ) ) {
			foreach ( $this->cart as $key => $current_item ) {
				if ( $current_item['hash'] == $hash ) {
					$this->update_item( $key, $item );
				}
			}
		}
		return false;
	}

	public function update_cart() {
		// Set user cart meta
		if ( is_user_logged_in() ) {
			SPC()->customer->set_cart( $this->cart );
		} else {
			// Set cart session
			SPC()->session->set( 'cart', $this->cart );
		}
	}

	public function get_item_count() {
		if ( ! empty( $this->cart ) && is_array( $this->cart ) ) {
			$count = 0;
			foreach ( $this->cart as $item ) {
				if ( ! empty( $item['qty'] ) ) {
					$count += intval( $item['qty'] );
				}
			}
			return $count;
		}
		return 0;
	}

	public function get_product_count( $product_id ) {
		$count = 0;
		foreach ( $this->cart_items as $item ) {
			if ( $product_id == $item->get_product_id() ) {
				$count += $item->get_qty();
			}
		}
		return $count;
	}

	public function get_product_with_image_count( $product_id, $image_id ) {
		$count = 0;
		foreach ( $this->cart_items as $item ) {
			if ( $product_id == $item->get_product_id() && $image_id == $item->get_image_id() ) {
				$count += $item->get_qty();
			}
		}
		return $count;
	}

	public function is_empty() {
		return 0 == $this->get_item_count();
	}

	public function empty_cart() {

		SPC()->session->set( 'cart', null );

		// Remove any active discounts
		$this->remove_all_discounts();
		$this->cart       = array();
		$this->cart_items = array();
		sunshine_maybe_set_customer_cart( null );

		do_action( 'sunshine_empty_cart' );

	}

	public function set_discounts() {

		if ( $this->is_empty() ) {
			return;
		}

		// Again, now the shipping is chosen: add-ons on this hook may need it.
		do_action( 'sunshine_set_discounts' );
		$this->load_discounts();

		$this->calculate_discount();

	}

	/**
	 * Load the discounts saved in the session, without working out their amounts, and remove
	 * any that are no longer valid.
	 * Amounts wait for set_discounts(), because a discount can include the shipping cost,
	 * and the shipping method can't be chosen until it is known which discounts apply.
	 */
	private function load_discounts() {

		$this->discounts = array();

		if ( $this->is_empty() ) {
			return;
		}

		$discounts = SPC()->session->get( 'discounts' );
		if ( ! empty( $discounts ) && is_array( $discounts ) ) {
			foreach ( $discounts as $key => $discount_code ) {
				if ( empty( $discount_code ) ) {
					unset( $discounts[ $key ] );
					SPC()->session->set( 'discounts', $discounts );
					continue;
				}
				$discount = sunshine_get_discount_by_code( $discount_code );
				if ( $discount && $discount->exists() && $discount->is_valid() ) {
					if ( $discount->is_solo() ) {
						// If solo discount, unset all others, set this one, and then stop looping.
						$this->discounts      = array();
						$this->discounts[]    = $discount;
						$this->discount_names = array( $discount->get_name() );
						break;
					}
					$this->discounts[ $discount->get_id() ] = $discount;
					$this->add_discount_name( $discount->get_name() );
				} else {
					// Remove this discount because it is no longer valid.
					unset( $discounts[ $key ] );
					/* translators: %s is the discount code */
					$this->add_error( sprintf( __( 'Discount "%s" removed because it is no longer valid', 'sunshine-photo-cart' ), $discount_code ) );
					SPC()->log( 'Discount automatically removed because it is no longer valid: ' . $discount_code );
					SPC()->session->set( 'discounts', $discounts );
				}
			}
		}

	}

	public function add_discount_name( $name ) {
		if ( ! in_array( $name, $this->discount_names ) ) {
			$this->discount_names[] = $name;
		}
	}

	public function calculate_discount() {
		$items      = $this->get_cart_items();
		$calculator = $this->get_calculator();

		// Line discounts are already in each line's total; this is the discount codes.
		$this->discount               = $calculator->calculate_discounts( $this->discounts );
		$this->discount_taxable_total = $calculator->get( 'discount_taxable_total' );

		$this->discount = apply_filters( 'sunshine_cart_discount', $this->discount, $items );
		$calculator->set_discount( $this->discount );

		return $this->discount;
	}

	public function add_discount( $code ) {
		$discount = sunshine_get_discount_by_code( $code );
		if ( $discount && $discount->is_valid() && ! $this->has_discount_code( $code ) ) {
			$this->discounts[ $discount->get_id() ] = $discount;
			$discounts                              = SPC()->session->get( 'discounts' );
			if ( ! is_array( $discounts ) ) {
				$discounts = array();
			}
			$discounts[ $discount->get_id() ] = $discount->get_code();
			SPC()->session->set( 'discounts', $discounts );
			SPC()->log( 'Discount added: ' . $discount->get_code() );
			return $discount;
		}
		return false;
	}

	public function get_discounts() {
		return $this->discounts;
	}

	public function get_discount_names() {
		if ( $this->discount_names ) {
			return $this->discount_names;
		}
		return false;
	}

	public function has_discount() {
		if ( $this->get_discount() > 0 ) {
			return true;
		}
		return false;
	}

	public function has_discount_code( $code ) {
		if ( ! empty( $this->discounts ) ) {
			foreach ( $this->discounts as $discount ) {
				if ( $discount->get_code() === $code ) {
					return true;
				}
			}
		}
		return false;
	}

	public function has_discount_codes() {
		if ( ! empty( $this->discounts ) ) {
			return true;
		}
		return false;
	}

	public function remove_discount( $code ) {
		if ( empty( $code ) ) {
			return false;
		}
		$discounts = SPC()->session->get( 'discounts' );
		if ( ! empty( $discounts ) ) {
			foreach ( $discounts as $key => $discount_code ) {
				if ( $discount_code === $code ) {
					unset( $discounts[ $key ] );
					SPC()->session->set( 'discounts', $discounts );
					do_action( 'sunshine_cart_discount_removed', $discount_code );
					SPC()->log( 'Discount removed: ' . $discount_code );
					return true;
				}
			}
		}

		return false;
	}

	public function remove_all_discounts() {
		SPC()->session->set( 'discounts', null );
		do_action( 'sunshine_cart_discounts_removed' );
		SPC()->log( 'All discounts removed' );
	}

	public function get_subtotal() {

		$this->subtotal     = 0;
		$this->subtotal_tax = 0;
		if ( ! $this->is_empty() ) {

			$cart_items = $this->get_cart_items();

			foreach ( $cart_items as $item ) {
				// When item has line-item discount, use discounted total instead of original subtotal.
				if ( $item->get_discount() > 0 ) {
					// Use the discounted base total for items with line-item discounts.
					$this->subtotal     += $item->get_total();
					$this->subtotal_tax += $item->get_tax_total();
				} else {
					// Use regular subtotal for items without line-item discounts.
					$this->subtotal     += $item->get_subtotal();
					$this->subtotal_tax += $item->get_tax_total();
				}
			}
			if ( $this->subtotal < 0 ) {
				$this->subtotal = 0.00;
			}
		}

		return round( $this->subtotal, 2 );

	}

	public function get_subtotal_tax() {
		return number_format( $this->subtotal_tax, 2, '.', '' );
	}

	public function get_subtotal_formatted() {
		$price           = $this->get_subtotal();
		$price_formatted = sunshine_get_price_to_display( $price, $this->subtotal_tax );
		return $price_formatted;
	}

	public function get_discount() {
		return number_format( $this->discount, 2, '.', '' );
	}
	public function get_discount_tax() {
		return number_format( round( $this->discount_tax, 2 ), 2, '.', '' );
	}
	public function get_discount_formatted() {
		// Mirror get_subtotal_formatted()/get_shipping_formatted(): shown with tax, the discount
		// includes the tax it took off; shown without tax, it doesn't. When prices include tax the
		// discount already holds its tax, otherwise the tax comes on top.
		$discount_tax = (float) $this->get_discount_tax();
		$discount     = (float) $this->get_discount();
		if ( SPC_Totals_Calculator::prices_include_tax() ) {
			$discount -= $discount_tax;
		}
		return '-' . sunshine_get_price_to_display( $discount, $discount_tax );
	}

	public function get_tax_rate() {

		/*
		// We could have changed something about the cart and need to find tax rate again, this is not a good idea.
		// We have already determined that there are no matching tax rates, so just return without recalculating again.
		if ( $this->tax_rate === false ) {
			return false;
		}

		// We have already determined tax rate so let's return it immediately.
		if ( ! empty( $this->tax_rate ) ) {
			return $this->tax_rate;
		}
		*/

		// An empty cart still gets a rate: product prices shown with tax use it, and an empty cart
		// has nothing to tax anyway.
		$taxes_enabled = SPC()->get_option( 'taxes_enabled' );
		if ( ! $taxes_enabled ) {
			$this->tax_rate = false;
			return false;
		}

		$tax_rates = sunshine_get_tax_rates();
		if ( empty( $tax_rates ) || ! is_array( $tax_rates ) ) {
			$this->tax_rate = false;
			return false;
		}

		/*
		// Which address is used for taxes
		$tax_basis = SPC()->get_option( 'tax_basis' );
		if ( $tax_basis == 'billing' ) {
			$prefix = 'billing_';
		} else {
			$prefix = 'shipping_';
		}
		*/
		// Goods are taxed where they end up, so the shipping address wins whenever the order is
		// actually being shipped. Otherwise use the billing address, which is the only address
		// a pickup or download order has. Where neither exists the store address may be used
		// further down, depending on the tax_default_location setting.
		//
		// Deliberately reads the delivery method rather than calling needs_shipping(): shipping
		// methods work out their price by asking for the tax rate, so calling anything here
		// that loads shipping methods would call straight back into this method. For the same
		// reason the products are read from the raw cart, not the cart items. When nothing left
		// in the cart is shipped (the print was removed, a download remains), the shipping
		// address still in the checkout session no longer counts. An empty cart keeps using the
		// shipping address for the prices it shows.
		$checkout_data    = $this->get_checkout_data();
		$is_being_shipped = ( empty( $this->delivery_method ) || $this->delivery_method->needs_shipping() ) && ( $this->is_empty() || $this->has_shipped_products() );

		if ( ! empty( $this->delivery_method ) && $this->delivery_method->is_taxed_at_store() ) {

			// Collected in person: the goods never move, so the sale happens at the store and
			// the store's own rate applies wherever the customer happens to live.
			$customer_country  = SPC()->get_option( 'country' );
			$customer_state    = $this->get_store_state_code();
			$customer_postcode = SPC()->get_option( 'postcode' );

		} else {

			if ( $is_being_shipped && ! empty( $checkout_data['shipping_country'] ) ) {
				$prefix = 'shipping_';
			} elseif ( ! empty( $checkout_data['billing_country'] ) ) {
				$prefix = 'billing_';
			} else {
				$prefix = 'shipping_';
			}

			// Match address to tax rate
			$customer_country  = $this->get_checkout_data_item( $prefix . 'country' );
			$customer_state    = $this->get_checkout_data_item( $prefix . 'state' );
			$customer_postcode = $this->get_checkout_data_item( $prefix . 'postcode' );
		}

		if ( empty( $customer_country ) && empty( $customer_state ) && empty( $customer_postcode ) && 'store' == SPC()->get_option( 'tax_default_location' ) ) {
			$customer_country  = SPC()->get_option( 'country' );
			$customer_state    = $this->get_store_state_code();
			$customer_postcode = SPC()->get_option( 'postcode' );
		}

		/*
		if ( empty( $customer_country ) && empty( $customer_state ) && empty( $customer_postcode ) ) {
			$this->tax_rate = false;
			return false;
		}
		*/

		// Start from nothing on every look-up. Without this, a rate matched earlier in the same
		// request survives when the customer's address stops matching any rate -- the check
		// below cannot catch it because a matched rate is a non-empty array -- so they carry on
		// being charged a rate that does not apply to where they are. The conversion at the end
		// then divides that same stored value by 100 again on each call, shrinking it each time.
		$this->tax_rate = false;

		foreach ( $tax_rates as $tax_rate ) {

			// Only a rate box left blank is skipped. A 0% row is a real rate that exempts a place.
			if ( ! isset( $tax_rate['rate'] ) || '' === trim( (string) $tax_rate['rate'] ) ) {
				continue;
			}

			/*
			if ( $this->get_delivery_method_id() == 'pickup' || $this->get_delivery_method_id() == 'download' ) {
				// Always get first tax rate when we do pickup or download delivery method.
				$this->tax_rate = $tax_rate;
				break;
			} else
			*/
			if ( ! empty( $tax_rate['postcode'] ) ) {
				// A blank state is "Any state", which is also how countries without states
				// (the UK and others) save their postcode rates.
				if ( sunshine_postcode_matches( $customer_postcode, $tax_rate['postcode'] ) ) {
					if ( empty( $tax_rate['state'] ) || $customer_state == $tax_rate['state'] ) {
						if ( ! empty( $tax_rate['country'] ) && $customer_country == $tax_rate['country'] ) {
							$this->tax_rate = $tax_rate;
							break;
						}
					}
				}
			} elseif ( ! empty( $tax_rate['state'] ) ) {
				if ( ! empty( $tax_rate['country'] ) && $customer_country == $tax_rate['country'] && ! empty( $tax_rate['state'] ) && $customer_state == $tax_rate['state'] ) {
					$this->tax_rate = $tax_rate;
					break;
				}
			} elseif ( ! empty( $tax_rate['country'] ) ) {
				if ( $customer_country == $tax_rate['country'] || $tax_rate['country'] == 'all' ) {
					$this->tax_rate = $tax_rate;
					break;
				}
			}
		}

		if ( ! $this->tax_rate ) {
			$this->tax_rate = false;
			return false;
		}

		// Convert to percentage.
		$this->tax_rate['rate'] = floatval( $this->tax_rate['rate'] ) / 100;

		return $this->tax_rate;

	}

	/**
	 * Whether anything in the cart is a product that gets shipped (not a download, a gift card...).
	 *
	 * Reads the saved cart lines rather than the cart items, because building cart items asks
	 * for the tax rate.
	 *
	 * @return bool
	 */
	protected function has_shipped_products() {
		foreach ( (array) $this->cart as $item ) {
			if ( empty( $item['product_id'] ) || empty( $item['qty'] ) ) {
				continue;
			}
			$product = sunshine_get_product( $item['product_id'], ! empty( $item['price_level'] ) ? $item['price_level'] : '' );
			if ( $product && $product->exists() && $product->needs_shipping() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The store's state from Sunshine > Settings > General as a state code.
	 *
	 * That setting is a free text box, so owners often type the name ("Colorado") while tax
	 * rates save the code ("CO"). A name found in the country's state list becomes its code;
	 * anything else is used as typed.
	 *
	 * @return string
	 */
	protected function get_store_state_code() {
		$state  = trim( (string) SPC()->get_option( 'state' ) );
		$states = SPC()->countries->get_states( SPC()->get_option( 'country' ) );
		if ( '' === $state || empty( $states ) || isset( $states[ $state ] ) ) {
			return $state;
		}
		foreach ( $states as $code => $name ) {
			if ( 0 === strcasecmp( $state, $name ) || 0 === strcasecmp( $state, (string) $code ) ) {
				return $code;
			}
		}
		return $state;
	}

	public function set_tax() {

		$this->tax          = 0;
		$this->discount_tax = 0;
		$this->tax_rate     = $this->get_tax_rate();

		if ( ! $this->tax_rate ) {
			$this->get_calculator()->set_tax( 0 );
			return;
		}

		$calculator         = $this->get_calculator();
		$this->tax          = $calculator->calculate_tax();
		$this->discount_tax = $calculator->get( 'discount_tax' );

		$this->tax = apply_filters( 'sunshine_cart_tax', $this->tax, $this->tax_rate );
		if ( empty( $this->tax ) ) {
			$this->tax = 0;
		}
		$calculator->set_tax( $this->tax );

		return $this->tax;

	}

	public function get_tax() {
		if ( sunshine_round_amount( $this->tax ) > 0 ) {
			return number_format( sunshine_round_amount( $this->tax ), 2, '.', '' );
		}
		return 0;
	}

	public function get_tax_formatted() {
		return sunshine_price( $this->get_tax() );
	}

	/**
	 * Name of the tax rate that applied to this cart, or an empty string when it has none.
	 *
	 * @return string
	 */
	public function get_tax_name() {
		if ( empty( $this->tax_rate['name'] ) ) {
			return '';
		}
		return trim( $this->tax_rate['name'] );
	}

	public function get_tax_label() {
		return sunshine_get_tax_label( $this->get_tax_name() );
	}

	public function get_tax_included_text() {
		return sunshine_get_tax_included_text( $this->get_tax_formatted(), $this->get_tax_name() );
	}

	public function get_credits() {
		if ( ! $this->use_credits() ) {
			return 0;
		}
		return SPC()->customer->get_credits();
	}

	public function get_credits_applied() {
		if ( ! $this->use_credits() ) {
			return 0;
		}
		// As much credit as there is, never more than is left to pay.
		$this->credits = SPC_Totals_Calculator::credits_applied( SPC()->customer->get_credits(), $this->get_total( array( 'credits' ) ) );
		return $this->credits;
	}
	public function get_credits_applied_formatted() {
		return sunshine_price( $this->get_credits_applied() );
	}

	public function use_credits() {
		return $this->get_checkout_data_item( 'use_credits' );
	}

	public function set_use_credits( $value ) {
		$this->use_credits = false;
		if ( ! empty( $value ) ) {
			$this->use_credits = true;
		}
		$this->set_checkout_data_item( 'use_credits', $this->use_credits );
		$this->update();
	}

	public function get_delivery_method() {
		return $this->delivery_method;
	}

	/**
	 * Work out which delivery method a stored value refers to.
	 *
	 * Delivery methods that do not need a shipping address, such as pickup, are offered at
	 * checkout as one option per configured location, keyed by the shipping method instance.
	 * So the value saved against delivery_method may be an instance rather than a delivery
	 * method id, and looking it up by id alone finds nothing.
	 *
	 * @param string $value Stored delivery method id or shipping method instance id.
	 * @return object|false The delivery method, or false when it cannot be worked out.
	 */
	private function resolve_delivery_method( $value ) {

		if ( empty( $value ) || ! is_string( $value ) ) {
			return false;
		}

		$delivery_method = sunshine_get_delivery_method_by_id( $value );
		if ( $delivery_method ) {
			return $delivery_method;
		}

		$shipping_method = sunshine_get_shipping_method_by_instance( $value );
		if ( $shipping_method && ! $shipping_method->needs_shipping_address() ) {
			return sunshine_get_delivery_method_by_id( $shipping_method->get_id() );
		}

		return false;
	}

	public function set_delivery_method( $method ) {
		if ( ! is_string( $method ) ) {
			$this->delivery_method = $method;
			$this->set_checkout_data_item( 'delivery_method', $this->delivery_method->get_id() );
			$this->set_checkout_data_item( 'shipping_method', '' );
			$this->shipping_method = '';
			return;
		}

		if ( array_key_exists( $method, sunshine_get_delivery_methods() ) ) {
			$this->delivery_method = sunshine_get_delivery_method_by_id( $method );
			$this->set_checkout_data_item( 'delivery_method', $method );
			$this->set_checkout_data_item( 'shipping_method', '' );
			$this->shipping_method = '';
			return;
		}

		// Each pickup shipping method instance is exposed as its own delivery method
		// option at checkout. When the value posted matches a pickup instance hash,
		// resolve it to the pickup delivery method and store the instance as the
		// shipping method in one step.
		$shipping_method = sunshine_get_shipping_method_by_instance( $method );
		if ( $shipping_method && $shipping_method->get_id() === 'pickup' ) {
			$this->delivery_method = sunshine_get_delivery_method_by_id( 'pickup' );
			$this->set_checkout_data_item( 'delivery_method', 'pickup' );
			$this->set_shipping_method( $method );
		}
	}

	public function get_delivery_method_id() {
		if ( $this->delivery_method ) {
			return $this->delivery_method->get_id();
		}
		return false;
	}

	// Must pass instance string or full object of shipping class
	public function set_shipping_method( $method ) {
		if ( is_string( $method ) ) {
			// Let's see if this string is in the available instances.
			$allowed_methods = sunshine_get_allowed_shipping_methods();
			if ( array_key_exists( $method, $allowed_methods ) ) {
				$this->shipping_method = sunshine_get_shipping_method_by_instance( $method );
			} else {
				$this->shipping_method = array_shift( $allowed_methods );
			}
		} else {
			$this->shipping_method = $method;
		}
		$this->set_checkout_data_item( 'shipping_method', $this->shipping_method->get_instance_id() );
	}

	// Whether a shipping method is selected AND still allowed for the current cart.
	// Used as the authoritative final gate before an order is created/paid, since the
	// allowed methods can change if the cart changes after a method was selected.
	public function has_valid_shipping_method() {
		if ( empty( $this->shipping_method ) ) {
			return false;
		}
		$allowed = sunshine_get_allowed_shipping_methods();
		return is_array( $allowed ) && array_key_exists( $this->shipping_method->get_instance_id(), $allowed );
	}

	public function get_payment_method() {
		return $this->payment_method;
	}

	/**
	 * The message for the customer when an amount is under a payment method's minimum, or ''.
	 *
	 * @param string $payment_method_id Payment method ID.
	 * @param float  $amount            The amount to pay.
	 * @return string
	 */
	public function get_payment_minimum_error( $payment_method_id, $amount ) {
		$payment_method = $payment_method_id ? sunshine_get_payment_method_by_id( $payment_method_id ) : false;
		if ( ! $payment_method ) {
			return '';
		}
		return $payment_method->get_minimum_amount_error( $amount );
	}

	public function set_payment_method( $method ) {
		if ( is_string( $method ) ) {
			// Let's see if this string is in the available instances
			$allowed_methods = sunshine_get_allowed_payment_methods();
			if ( array_key_exists( $method, $allowed_methods ) ) {
				$this->payment_method = sunshine_get_payment_method_by_id( $method );
			}
		} else {
			$this->payment_method = $method;
		}
		$this->set_checkout_data_item( 'payment_method', $this->payment_method->get_id() );
		$this->set_checkout_fields();
		$fee = $this->payment_method->get_fee();
		if ( ! empty( $fee ) ) {
			$this->add_fee( 'payment_method', $fee['amount'], $fee['name'] );
		} else {
			$this->remove_fee( 'payment_method' );
		}
		do_action( 'sunshine_set_payment_method', $this->payment_method );
	}

	public function needs_account() {

		$needs_account = false;

		if ( is_user_logged_in() ) {
			// Already logged in, don't need to create an account.
			$needs_account = true;
		} elseif ( ! SPC()->get_option( 'allow_guest_checkout' ) && ! SPC()->get_option( 'disable_signup' ) ) {
			$needs_account = true;
		} elseif ( ! SPC()->cart->is_empty() ) {
			foreach ( SPC()->cart->get_cart_items() as $item ) {
				if ( $item->product->needs_account() ) {
					$needs_account = true;
					break;
				}
			}
		}

		return apply_filters( 'sunshine_cart_needs_account', $needs_account );

	}

	public function needs_delivery() {

		$needs_delivery = false;

		if ( ! SPC()->cart->is_empty() ) {
			foreach ( SPC()->cart->get_cart_items() as $item ) {
				if ( $item->product->needs_delivery() ) {
					$needs_delivery = true;
					break;
				}
			}
		}

		return apply_filters( 'sunshine_cart_needs_delivery', $needs_delivery );
	}

	// Whether any product currently in the cart requires shipping. Unlike needs_shipping(),
	// this is purely product-level and ignores the selected delivery method (pickup, etc.),
	// so it can be used to decide when a stale shipping selection should be dropped.
	public function has_shippable_items() {
		if ( SPC()->cart->is_empty() ) {
			return false;
		}
		foreach ( SPC()->cart->get_cart_items() as $item ) {
			if ( $item->product->needs_shipping() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What the customer is told when no shipping method can be offered. A method that prices
	 * shipping live, such as a print lab's, can say when the lab couldn't be reached, so the
	 * customer isn't told to fix an address that is fine.
	 *
	 * @return string
	 */
	public function get_shipping_unavailable_message() {
		return apply_filters( 'sunshine_checkout_shipping_unavailable_message', __( 'Sorry, shipping is not available to the address you entered. Please double check the address or try a different shipping address.', 'sunshine-photo-cart' ) );
	}

	public function needs_shipping() {

		if ( empty( $this->cart ) ) {
			// $this->setup();
		}

		$needs_shipping = false;

		// If there are no shipping methods setup at all, then we absolutely don't need it.
		// Note: this must check active methods, not allowed-for-this-address methods --
		// otherwise a store with shipping methods but none matching the customer's
		// address incorrectly looks like a store with no shipping at all.
		$active_shipping_methods = sunshine_get_active_shipping_methods();
		if ( empty( $active_shipping_methods ) ) {
			return false;
		}

		if ( ! SPC()->cart->is_empty() ) {
			foreach ( SPC()->cart->get_cart_items() as $item ) {
				if ( $item->product->needs_shipping() ) {
					$needs_shipping = true;
					break;
				}
			}
		}

		if ( $needs_shipping && ! empty( $this->delivery_method ) ) {
			$needs_shipping = $this->delivery_method->needs_shipping();
		}

		return apply_filters( 'sunshine_cart_needs_shipping', $needs_shipping );
	}

	public function get_shipping_method() {
		return $this->shipping_method;
	}

	public function get_shipping() {
		if ( ! $this->shipping_method ) {
			return 0;
		}
		return number_format( round( $this->shipping_method->get_price(), 2 ), 2, '.', '' );
	}

	public function get_shipping_tax() {
		if ( ! $this->shipping_method ) {
			return 0;
		}
		return number_format( round( $this->shipping_method->get_tax(), 2 ), 2, '.', '' );
	}

	public function get_shipping_formatted() {
		if ( empty( $this->shipping_method ) ) {
			return;
		}
		$price           = $this->get_shipping();
		$price_formatted = sunshine_get_price_to_display( $price, $this->get_shipping_tax() );
		return $price_formatted;
	}

	public function add_fee( $id, $amount, $name ) {
		$this->fees[ $id ] = array(
			'amount' => number_format( round( $amount, 2 ), 2, '.', '' ),
			'name'   => $name,
		);
	}

	public function remove_fee( $id ) {
		unset( $this->fees[ $id ] );
	}

	public function get_fees() {
		return $this->fees;
	}

	public function get_fees_total() {
		if ( ! empty( $this->fees ) ) {
			$total_fees = 0;
			foreach ( $this->fees as $fee ) {
				$total_fees += $fee['amount'];
			}
			return number_format( round( $total_fees, 2 ), 2, '.', '' );
		}
		return 0;
	}

	public function get_total( $exclude = array() ) {

		// Subtotal, discount codes, shipping and tax, as SPC_Totals_Calculator worked them out.
		$totals = $this->get_calculator()->get_parts( (array) $exclude );

		if ( ! in_array( 'fees', $exclude ) ) {
			$totals['fees'] = (float) $this->get_fees_total();
		}

		if ( ! in_array( 'credits', $exclude ) ) {
			$credits = (float) $this->get_credits_applied();
			if ( $credits > 0 ) {
				$totals['credits'] = -$credits;
			}
		}

		$total = SPC_Totals_Calculator::add_up( $totals );

		$this->total = apply_filters( 'sunshine_get_cart_total', $total, $this );
		$this->total = number_format( sunshine_round_amount( $this->total ), 2, '.', '' );

		return $this->total;
	}

	public function get_total_formatted() {
		/*
		$total = $this->get_total( array( 'tax' ) );
		if ( $total > 0 ) {
			$total += $this->get_tax();
		}
		*/
		$total_formatted = sunshine_get_price_to_display( $this->get_total() );
		return $total_formatted;
	}

	public function update_item_quantity( $key, $qty ) {
		if ( array_key_exists( $key, $this->cart ) ) {
			if ( ! empty( $this->cart[ $key ]['product_id'] ) ) {
				$product = sunshine_get_product( $this->cart[ $key ]['product_id'] );
				if ( $product->exists() ) {
					$max_qty = $product->get_max_qty();
					if ( $max_qty && $qty > $max_qty ) {
						$qty = $max_qty;
					}
					$min_qty = $product->get_min_qty();
					if ( $min_qty && $qty < $min_qty ) {
						$qty = $min_qty;
					}
				}
			}
			$this->cart[ $key ]['qty'] = intval( $qty );
			$this->cart[ $key ]        = apply_filters( 'sunshine_add_to_cart_item', $this->cart[ $key ] );
			$this->update_cart();
		}
	}

	public function update_item_quantity_by_hash( $hash, $qty ) {
		if ( ! empty( $this->cart ) ) {
			foreach ( $this->cart as $key => $current_item ) {
				if ( $current_item['hash'] == $hash ) {
					$this->update_item_quantity( $key, $qty );
				}
			}
		}
		return false;
	}

	public function update_item_price( $key, $price ) {
		if ( array_key_exists( $key, $this->cart ) ) {
			$this->cart[ $key ]['price'] = floatval( $price );
			$this->update_cart();
		}
	}

	public function update_item_price_by_hash( $hash, $price ) {
		if ( ! empty( $this->cart ) ) {
			foreach ( $this->cart as $key => $current_item ) {
				if ( $current_item['hash'] == $hash ) {
					$this->update_item_price( $key, $price );
				}
			}
		}
		return false;
	}

	public function update_item_meta( $key, $meta_key, $value ) {
		if ( array_key_exists( $key, $this->cart ) ) {
			$this->cart[ $key ]['meta'][ $meta_key ] = $value;
			$this->update_cart();
		}
	}

	public function update_item_meta_by_hash( $hash, $meta_key, $value ) {
		if ( ! empty( $this->cart ) ) {
			foreach ( $this->cart as $key => $current_item ) {
				if ( $current_item['hash'] == $hash ) {
					$this->update_item_meta( $key, $meta_key, $value );
				}
			}
		}
		return false;
	}

	public function has_image( $image_id ) {
		if ( ! $this->is_empty() ) {
			foreach ( $this->cart as $item ) {
				if ( isset( $item['image_id'] ) && $item['image_id'] == $image_id ) {
					return true;
				}
			}
		}
		return false;
	}

	public function has_product( $product_id ) {
		if ( ! $this->is_empty() ) {
			foreach ( $this->cart as $item ) {
				if ( isset( $item['product_id'] ) && $item['product_id'] == $product_id ) {
					return true;
				}
			}
		}
		return false;
	}


	/*
	*
	* CHECKOUT
	*
	*/

	public function set_checkout_fields() {

		$general_fields          = SPC()->get_option( 'general_fields' );
		$required_general_fields = SPC()->get_option( 'required_general_fields' );
		if ( empty( $required_general_fields ) ) {
			$required_general_fields = array();
		}

		// Get allowed shipping methods from the start so delivery method section works.
		// Partition into ship (needs a shipping address) and pickup (does not).
		//
		// Which shipping rates are allowed depends on the address the customer has entered
		// so far, so this list changes as they work through the checkout. It is therefore
		// only safe to use for the Shipping Method step, which comes after the address.
		// The Delivery Method step asks a question the address cannot answer -- ship or
		// pick up -- and is built from $has_active_ship_method below instead, so the list
		// of sections stays stable from the first render to the last.
		$allowed_shipping_methods = sunshine_get_allowed_shipping_methods();
		$ship_methods             = array();
		$pickup_methods           = array();
		if ( $allowed_shipping_methods ) {
			foreach ( $allowed_shipping_methods as $instance_id => $allowed_shipping_method ) {
				$this_shipping_method = sunshine_get_shipping_method_by_instance( $instance_id );
				$price                = $this_shipping_method->get_price();
				$price_html           = '<span class="sunshine--checkout--shipping-method--price" data-price="' . esc_attr( $price ) . '">' . sunshine_get_price_to_display( $price, $this_shipping_method->get_tax() ) . '</span>';
				$description_html     = '';
				$description          = $this_shipping_method->get_description();
				if ( $description ) {
					$description_html = '<span class="sunshine--checkout--shipping-method--description">' . $description . '</span>';
				}
				$option_html = $this_shipping_method->get_name() . $price_html . $description_html;
				if ( ! $this_shipping_method->needs_shipping_address() ) {
					$pickup_methods[ $instance_id ] = $option_html;
				} else {
					$ship_methods[ $instance_id ] = $option_html;
				}
			}
		}

		// Can this order be shipped at all? Answered from the active methods rather than the
		// allowed ones, because whether shipping is an option must not change once the
		// customer enters an address. If they pick Ship and no rate ends up matching their
		// address, the Shipping Method step says so -- see the notice built further below.
		$has_active_ship_method  = false;
		$active_shipping_methods = sunshine_get_active_shipping_methods();
		if ( ! empty( $active_shipping_methods ) && is_array( $active_shipping_methods ) ) {
			foreach ( $active_shipping_methods as $active_instance_id => $active_shipping_method ) {
				$this_active_method = sunshine_get_shipping_method_by_instance( $active_instance_id );
				if ( $this_active_method && $this_active_method->needs_shipping_address() ) {
					$has_active_ship_method = true;
					break;
				}
			}
		}

		$needs_account = $this->needs_account();

		$fields['contact'] = array(
			'name'   => __( 'Contact Information', 'sunshine-photo-cart' ),
			'fields' => array(
				array(
					'id'           => 'first_name',
					'type'         => 'text',
					'name'         => __( 'First Name', 'sunshine-photo-cart' ),
					'required'     => true,
					'default'      => ( $this->get_checkout_data_item( 'first_name' ) ) ? $this->get_checkout_data_item( 'first_name' ) : SPC()->customer->get_first_name(),
					'autocomplete' => 'given-name',
					'size'         => 'half',
				),
				array(
					'id'           => 'last_name',
					'type'         => 'text',
					'name'         => __( 'Last Name', 'sunshine-photo-cart' ),
					'required'     => true,
					'default'      => ( $this->get_checkout_data_item( 'last_name' ) ) ? $this->get_checkout_data_item( 'last_name' ) : SPC()->customer->get_last_name(),
					'autocomplete' => 'family-name',
					'size'         => 'half',
				),
				array(
					'id'           => 'email',
					'type'         => 'email',
					'name'         => __( 'Email', 'sunshine-photo-cart' ),
					'required'     => true,
					'default'      => ( $this->get_checkout_data_item( 'email' ) ) ? $this->get_checkout_data_item( 'email' ) : SPC()->customer->get_email(),
					'autocomplete' => 'email',
				),
				/*
				array(
					'id'          => 'create_account',
					'type'        => 'checkbox',
					'name'        => __( 'Create an account', 'sunshine-photo-cart' ),
					'description' => __( 'Create an account for easier access', 'sunshine-photo-cart' ),
					'visible'     => ! is_user_logged_in() && SPC()->get_option( 'allow_guest_checkout' ),
				),
				*/
				array(
					'id'           => 'password',
					'type'         => 'password',
					'name'         => __( 'Password', 'sunshine-photo-cart' ),
					'required'     => ( ! is_user_logged_in() && $needs_account && ! SPC()->get_option( 'disable_signup' ) ) ? true : false,
					'description'  => ( ! $needs_account ) ? __( 'Optionally set a password', 'sunshine-photo-cart' ) : '',
					'visible'      => ( ! is_user_logged_in() && ! SPC()->get_option( 'disable_signup' ) ) ? true : false,
					'autocomplete' => 'new-password',
					'default'      => null,
				),
				array(
					'id'           => 'phone',
					'type'         => 'tel',
					'name'         => __( 'Phone', 'sunshine-photo-cart' ),
					'required'     => ( in_array( 'phone', $required_general_fields ) ),
					'default'      => ( $this->get_checkout_data_item( 'phone' ) ) ? $this->get_checkout_data_item( 'phone' ) : SPC()->customer->get_phone(),
					'autocomplete' => 'tel',
					'visible'      => ( ( is_array( $general_fields ) && in_array( 'phone', $general_fields ) ) || ( is_array( $required_general_fields ) && in_array( 'phone', $required_general_fields ) ) ),
				),
				array(
					'id'       => 'vat',
					'type'     => 'text',
					'name'     => ( SPC()->get_option( 'vat_label' ) ) ? SPC()->get_option( 'vat_label' ) : __( 'EU VAT Number', 'sunshine-photo-cart' ),
					'required' => ( in_array( 'vat', $required_general_fields ) ),
					'default'  => $this->get_checkout_data_item( 'vat' ),
					'visible'  => ( ( is_array( $general_fields ) && in_array( 'vat', $general_fields ) ) || ( is_array( $required_general_fields ) && in_array( 'vat', $required_general_fields ) ) ),
				),
			),
		);

		if ( sunshine_checkout_section_completed( 'contact' ) ) {
			$fields['contact']['summary'] = $this->get_checkout_data_item( 'first_name' ) . ' ' . $this->get_checkout_data_item( 'last_name' ) . ', ' . $this->get_checkout_data_item( 'email' );
		}

		$fields['contact'] = apply_filters( 'sunshine_checkout_section_contact', $fields['contact'] );

		if ( $this->needs_delivery() ) {
			$delivery_methods = sunshine_get_delivery_methods();
			if ( ! empty( $delivery_methods['shipping'] ) && ! SPC()->cart->is_empty() ) {
				$cart_needs_shipping = false;
				foreach ( SPC()->cart->get_cart_items() as $item ) {
					if ( $item->product->needs_shipping() ) {
						$cart_needs_shipping = true;
						break;
					}
				}
				if ( ! $cart_needs_shipping ) {
					unset( $delivery_methods['shipping'] );
				}
			}

			// If there are no ship-type shipping methods active, drop the Ship delivery method
			// entirely. Deliberately checks the active methods, not the allowed ones: a rate
			// being ruled out by the customer's address must not remove Ship as a choice.
			if ( ! empty( $delivery_methods['shipping'] ) && ! $has_active_ship_method ) {
				unset( $delivery_methods['shipping'] );
			}

			// Build delivery method options. The pickup delivery method expands into one
			// option per active pickup shipping method instance — each pickup location is
			// its own top-level choice (rather than a sub-step under a single "Pickup").
			$delivery_methods_options = array();
			if ( ! empty( $delivery_methods ) && is_array( $delivery_methods ) ) {
				foreach ( $delivery_methods as $delivery_method ) {
					if ( $delivery_method['id'] === 'pickup' ) {
						foreach ( $pickup_methods as $pickup_instance_id => $pickup_option_html ) {
							$delivery_methods_options[ $pickup_instance_id ] = $pickup_option_html;
						}
						continue;
					}
					$delivery_method_obj = sunshine_get_delivery_method_by_id( $delivery_method['id'] );
					$label               = $delivery_method_obj->get_display_name();
					$description         = $delivery_method_obj->get_description();
					if ( ! empty( $description ) ) {
						$label .= '<div class="sunshine--checkout--delivery-method--description">' . $description . '</div>';
					}
					$delivery_methods_options[ $delivery_method_obj->get_id() ] = $label;
				}
			}

			$delivery_fields = array();
			if ( ! empty( $delivery_methods_options ) ) {
				if ( count( $delivery_methods_options ) === 1 ) {
					// Only one way to receive this order, so there is nothing to ask. Apply it to
					// the cart rather than rendering a step with a single choice in it.
					$only_delivery_option    = array_key_first( $delivery_methods_options );
					$current_delivery_option = '';
					if ( ! empty( $this->delivery_method ) ) {
						$current_delivery_option = $this->delivery_method->get_id();
						// Pickup locations are offered as individual options, so compare against
						// the selected instance rather than the generic pickup id.
						if ( $current_delivery_option === 'pickup' && ! empty( $this->shipping_method ) ) {
							$current_delivery_option = $this->shipping_method->get_instance_id();
						}
					}
					// Only apply when it would actually change something: set_delivery_method()
					// clears the selected shipping method, which would wipe the customer's choice
					// on every render if called unconditionally.
					if ( $current_delivery_option !== $only_delivery_option ) {
						$this->set_delivery_method( $only_delivery_option );
					}
				} else {
					$current_selection = '';
					if ( ! empty( $this->delivery_method ) ) {
						$current_selection = $this->delivery_method->get_id();
						if ( $current_selection === 'pickup' && ! empty( $this->shipping_method ) && array_key_exists( $this->shipping_method->get_instance_id(), $pickup_methods ) ) {
							$current_selection = $this->shipping_method->get_instance_id();
						}
					}
					$delivery_fields = array(
						array(
							'id'       => 'delivery_method',
							'type'     => 'radio',
							'required' => true,
							'options'  => $delivery_methods_options,
							'default'  => $current_selection ? $current_selection : array_key_first( $delivery_methods_options ),
						),
					);
				}
			}

			if ( ! empty( $delivery_fields ) ) {
				$fields['delivery'] = array(
					'active' => true,
					'name'   => __( 'Delivery Method', 'sunshine-photo-cart' ),
					'fields' => $delivery_fields,
				);

				if ( sunshine_checkout_section_completed( 'delivery' ) && ! empty( $this->delivery_method ) ) {
					$summary = $this->delivery_method->get_name();
					if ( $this->delivery_method->get_id() === 'pickup' && ! empty( $this->shipping_method ) ) {
						$summary = $this->shipping_method->get_name();
					}
					$fields['delivery']['summary'] = $summary;
				}

				$fields['delivery'] = apply_filters( 'sunshine_checkout_section_delivery', $fields['delivery'] );
			}
		}

		if ( $this->needs_shipping() ) {

			$default_country = SPC()->customer->get_shipping_country();
			if ( $this->get_checkout_data_item( 'shipping_country' ) ) {
				$default_country = $this->get_checkout_data_item( 'shipping_country' );
			}

			$shipping_fields               = SPC()->countries->get_address_fields( $default_country, 'shipping_' );
			$shipping_fields[0]['default'] = ( is_user_logged_in() ) ? SPC()->customer->get_first_name() : $this->get_checkout_data_item( 'first_name' );
			$shipping_fields[1]['default'] = ( is_user_logged_in() ) ? SPC()->customer->get_last_name() : $this->get_checkout_data_item( 'last_name' );

			$fields['shipping'] = array(
				'active' => false,
				'name'   => __( 'Shipping Address', 'sunshine-photo-cart' ),
				'fields' => $shipping_fields,
			);

			if ( sunshine_checkout_section_completed( 'shipping' ) ) {
				$fields['shipping']['summary'] = SPC()->countries->get_formatted_address(
					array(
						'address1' => $this->get_checkout_data_item( 'shipping_address1' ),
						'address2' => $this->get_checkout_data_item( 'shipping_address2' ),
						'city'     => $this->get_checkout_data_item( 'shipping_city' ),
						'state'    => $this->get_checkout_data_item( 'shipping_state' ),
						'postcode' => $this->get_checkout_data_item( 'shipping_postcode' ),
						'country'  => $this->get_checkout_data_item( 'shipping_country' ),
					),
					', '
				);
			}

			$fields['shipping'] = apply_filters( 'sunshine_checkout_section_shipping', $fields['shipping'] );

			if ( ! empty( $ship_methods ) ) {

				$default_shipping = '';
				if ( count( $ship_methods ) == 1 ) {
					$default_shipping = array_key_first( $ship_methods );
				} elseif ( ! empty( $this->shipping_method ) && array_key_exists( $this->shipping_method->get_instance_id(), $ship_methods ) ) {
					$default_shipping = $this->shipping_method->get_instance_id();
				}

				$fields['shipping_method'] = array(
					'active' => false,
					'name'   => __( 'Shipping Method', 'sunshine-photo-cart' ),
					'fields' => array(
						array(
							'id'       => 'shipping_method',
							'type'     => 'radio',
							'options'  => $ship_methods,
							'default'  => $default_shipping,
							'required' => true,
						),
					),
				);
				if ( sunshine_checkout_section_completed( 'shipping_method' ) && ! empty( $this->shipping_method ) ) {
					$fields['shipping_method']['summary'] = $this->shipping_method->get_name();
				}
			} else {
				$fields['shipping_method'] = array(
					'active' => false,
					'name'   => __( 'Shipping Method', 'sunshine-photo-cart' ),
					'fields' => array(
						array(
							'id'   => 'shipping_method_unavailable_notice',
							'type' => 'html',
							'html' => '<p class="sunshine--checkout--shipping-method-unavailable">' . esc_html( $this->get_shipping_unavailable_message() ) . '</p>',
						),
					),
				);
			}
		}

		$order_total = $this->get_total();

		$payment_methods             = sunshine_get_allowed_payment_methods();
		$payment_methods_options     = array();
		$payment_methods_field_extra = '';
		if ( ! empty( $payment_methods ) && is_array( $payment_methods ) ) {
			foreach ( $payment_methods as $id => $payment_method_class ) {
				$payment_methods_options[ $id ] = array(
					'label'       => $payment_method_class->get_name(),
					'description' => $payment_method_class->get_description(),
				);
				$this_payment_method_fields     = $payment_method_class->get_fields();
				if ( $this_payment_method_fields ) {
					// $payment_methods_field_extra .= '<div class="sunshine--checkout--payment-method--extra" id="sunshine--checkout--payment-method--extra--' . esc_attr( $id ) . '">' . $this_payment_method_fields . '</div>';
					$payment_methods_options[ $id ]['description'] .= '<div class="sunshine--checkout--payment-method--extra" id="sunshine--checkout--payment-method--extra--' . esc_attr( $id ) . '">' . $this_payment_method_fields . '</div>';
				}
			}
		}

		// The billing address is the address of the person paying, which is not always where
		// the order is going -- gifts, grandparents, school deliveries. It is collected when
		// the store always wants one (invoices need the buyer's address on them), or when tax
		// has to be worked out and there is no shipping address to work it out from.
		//
		// Payment methods that need one say so for themselves through this filter, so nothing
		// here has to know which gateways those are. See
		// SPC_Payment_Method::checkout_needs_billing_address().
		$needs_billing_address = false;
		if ( SPC()->get_option( 'require_address' ) ) {
			$needs_billing_address = true;
		} elseif ( ! $this->needs_shipping() && sunshine_tax_rates_need_address() ) {
			$needs_billing_address = true;
		}
		$needs_billing_address = apply_filters( 'sunshine_checkout_needs_billing_address', $needs_billing_address, $this );

		if ( $needs_billing_address ) {

			$billing_fields = array();

			// When the order is also being shipped, offer to reuse that address. Ticked by
			// default so the usual buyer does nothing at all, and the fields only appear for
			// the customer who says the two are different. A returning customer whose last
			// order used its own billing address starts unticked with that address filled in,
			// so they do not have to type it again -- their profile keeps both the answer and
			// the address from init_order().
			$shipping_as_billing_condition = array();
			if ( $this->needs_shipping() ) {
				$shipping_as_billing_default = 'yes';
				if ( 'yes' !== SPC()->customer->get_meta( 'shipping_as_billing' ) && SPC()->customer->get_billing_country() ) {
					$shipping_as_billing_default = '';
				}
				$billing_fields[] = array(
					'id'      => 'shipping_as_billing',
					'type'    => 'checkbox',
					'name'    => __( 'Use shipping address as billing address', 'sunshine-photo-cart' ),
					'default' => $shipping_as_billing_default,
				);
				$shipping_as_billing_condition = array(
					'field'   => 'shipping_as_billing',
					'compare' => '!=',
					'value'   => 'yes',
					'action'  => 'show',
				);
			}

			// This order matters: the address being typed in this checkout wins, then the
			// billing country saved on the customer's profile from their last order -- a
			// person's own address is more stable than wherever this order happens to ship.
			$default_country = SPC()->customer->get_shipping_country();
			if ( $this->get_checkout_data_item( 'billing_country' ) ) {
				$default_country = $this->get_checkout_data_item( 'billing_country' );
			} elseif ( SPC()->customer->get_billing_country() ) {
				$default_country = SPC()->customer->get_billing_country();
			} elseif ( $this->get_checkout_data_item( 'shipping_country' ) ) {
				$default_country = $this->get_checkout_data_item( 'shipping_country' );
			}

			foreach ( SPC()->countries->get_address_fields( $default_country, 'billing_' ) as $billing_address_field ) {
				if ( ! empty( $shipping_as_billing_condition ) ) {
					$billing_address_field['conditions'] = array( $shipping_as_billing_condition );
				}
				$billing_fields[] = $billing_address_field;
			}

			$fields['billing'] = array(
				'active' => false,
				'name'   => __( 'Billing Address', 'sunshine-photo-cart' ),
				'fields' => $billing_fields,
			);

			if ( sunshine_checkout_section_completed( 'billing' ) ) {
				if ( $this->needs_shipping() && 'yes' === $this->get_checkout_data_item( 'shipping_as_billing' ) ) {
					$fields['billing']['summary'] = __( 'Same as shipping address', 'sunshine-photo-cart' );
				} else {
					$fields['billing']['summary'] = SPC()->countries->get_formatted_address(
						array(
							'address1' => $this->get_checkout_data_item( 'billing_address1' ),
							'address2' => $this->get_checkout_data_item( 'billing_address2' ),
							'city'     => $this->get_checkout_data_item( 'billing_city' ),
							'state'    => $this->get_checkout_data_item( 'billing_state' ),
							'postcode' => $this->get_checkout_data_item( 'billing_postcode' ),
							'country'  => $this->get_checkout_data_item( 'billing_country' ),
						),
						', '
					);
				}
			}

			$fields['billing'] = apply_filters( 'sunshine_checkout_section_billing', $fields['billing'] );

		}

		$payment_methods_fields = array();

		$payment_methods_fields[] = array(
			'id'       => 'customer_notes',
			'type'     => 'textarea',
			'name'     => __( 'Notes', 'sunshine-photo-cart' ),
			'default'  => $this->get_checkout_data_item( 'customer_notes' ),
			'visible'  => ( ( is_array( $general_fields ) && in_array( 'notes', $general_fields ) ) || ( is_array( $required_general_fields ) && in_array( 'notes', $required_general_fields ) ) ),
			'required' => ( in_array( 'notes', $required_general_fields ) ),
		);

		$payment_methods_fields[] = array(
			'id'       => 'payment_method',
			'type'     => 'radio',
			'required' => ( $order_total > 0 ) ? true : false,
			// 'name' => __( 'Select Payment Method', 'sunshine-photo-cart' ),
			'options'  => $payment_methods_options,
			'visible'  => ( $order_total > 0 ) ? true : false,
			'default'  => 0,
			// 'default' => ( count( $payment_methods_options ) == 1 ) ? key( $payment_methods_options ) : ''
		);

		if ( ! empty( $payment_methods_field_extra ) ) {
			$payment_methods_fields[] = array(
				'id'   => 'payment_method_extra',
				'type' => 'html',
				'html' => $payment_methods_field_extra,
			);
		}

		$fields['payment'] = array(
			'active' => false,
			'name'   => __( 'Payment', 'sunshine-photo-cart' ),
			'fields' => $payment_methods_fields,
		);

		$credits = SPC()->customer->get_credits();
		if ( $credits && $this->get_total( array( 'credits' ) ) ) {
			$credits_field = array(
				'id'      => 'use_credits',
				'type'    => 'checkbox',
				/* translators: %s is the available credit amount formatted as price */
				'name'    => sprintf( __( 'Use my credits (%s available)', 'sunshine-photo-cart' ), sunshine_price( $credits ) ),
				'default' => $this->get_checkout_data_item( 'use_credits' ),
			);
			array_unshift( $fields['payment']['fields'], $credits_field );
		}

		if ( $order_total > 0 ) {
			/* translators: %s is the order total amount formatted as price */
			$submit_label = sprintf( __( 'Submit Order & Pay %s', 'sunshine-photo-cart' ), '<span class="sunshine-total">' . SPC()->cart->get_total_formatted() . '</span>' );
		} else {
			$submit_label = __( 'Submit Order for Free', 'sunshine-photo-cart' );
			// Only once the totals are worked out: before that the total can read 0 when it isn't.
			if ( $this->totals_ready ) {
				// Remember the customer's own choice so setup() can bring it back.
				$chosen = (string) $this->get_checkout_data_item( 'payment_method' );
				if ( 'free' !== $chosen ) {
					SPC()->session->set( 'checkout_payment_method_before_free', $chosen );
				}
				$this->set_checkout_data_item( 'payment_method', 'free' );
			}
			if ( $this->credits == 0 ) {
				$fields['payment']['name'] = '';
			}
		}
		$submit_label                  = apply_filters( 'sunshine_checkout_submit_label', $submit_label );
		$fields['payment']['fields'][] = array(
			'id'   => 'sunshine--checkout--submit',
			'type' => 'submit',
			'name' => $submit_label,
		);
		if ( SPC()->get_option( 'page_terms' ) ) {
			$fields['payment']['fields'][] = array(
				'id'   => 'terms',
				'type' => 'html',
				/* translators: %1$s is the URL to the terms page, %2$s is the title of the terms page */
				'html' => sprintf( __( 'By submitting this order, you agree to our <a href="%1$s" target="_blank">%2$s</a>', 'sunshine-photo-cart' ), get_permalink( SPC()->get_option( 'page_terms' ) ), get_the_title( SPC()->get_option( 'page_terms' ) ) ),
			);
		}

		$fields['payment'] = apply_filters( 'sunshine_checkout_section_payment', $fields['payment'] );

		$this->fields = apply_filters( 'sunshine_checkout_fields', $fields );

	}

	public function show_checkout_fields() {

		if ( empty( $this->fields ) ) {
			return;
		}

		// If no specific section set in URL, get the first one
		if ( empty( $this->active_section ) ) {
			$this->active_section = key( $this->fields );
		}

		$i = 1;
		foreach ( $this->fields as $section_id => $section ) {

			if ( empty( $section['fields'] ) ) {
				continue;
			}

			$classes = array();
			if ( $section_id == $this->active_section ) {
				$classes[] = 'sunshine--checkout--section-active';
			}
			$summary = '';
			if ( sunshine_checkout_section_completed( $section_id ) && $section_id != $this->active_section ) {
				$classes[] = 'sunshine--checkout--section-completed';
				if ( ! empty( $section['summary'] ) ) {
					$summary = '<div class="sunshine--checkout--section-summary">' . $section['summary'] . '</div>';
				}
			}
			echo '<fieldset id="sunshine--checkout--' . esc_attr( $section_id ) . '" class="' . esc_attr( join( ' ', $classes ) ) . '">';
			/* translators: %s is the section name */
			echo '<legend>' . esc_html( $section['name'] ) . '<button href="' . esc_url( add_query_arg( 'section', $section_id, sunshine_get_page_permalink( 'checkout' ) ) ) . '" class="sunshine--checkout--section-edit" data-section="' . esc_attr( $section_id ) . '" aria-label="' . esc_attr( sprintf( __( 'Edit %s', 'sunshine-photo-cart' ), $section['name'] ) ) . '">' . esc_html__( 'Edit', 'sunshine-photo-cart' ) . '</button></legend>';
			echo wp_kses_post( $summary );
			if ( $section_id == $this->active_section ) {
				echo '<input type="hidden" name="sunshine_checkout_section" value="' . esc_attr( $section_id ) . '" />';
				echo '<div class="sunshine--form--fields">';
				foreach ( $section['fields'] as $id => $field ) {
					if ( empty( $field['id'] ) ) {
						continue;
					}
					// Allow 3rd party content before submit button (e.g., captcha).
					if ( $field['id'] === 'sunshine--checkout--submit' ) {
						do_action( 'sunshine_checkout_before_submit' );
					}
					$this->show_checkout_field( $field['id'], $field );
				}
				echo '</div>';
				if ( $section_id != array_key_last( $this->fields ) ) {
					echo '<div id="sunshine--checkout--' . esc_attr( $section_id ) . '-button-step" class="sunshine--checkout--section-button">';
					echo '<button type="submit" class="sunshine--button button" data-section="' . esc_attr( $section_id ) . '">' . esc_html__( 'Next Step', 'sunshine-photo-cart' ) . '</button>';
					echo '</div>';
				}
			}
			echo '</fieldset>';
			$i++;

		}

		do_action( 'sunshine_checkout_after_' . $section_id );

		wp_nonce_field( 'sunshine_checkout', 'sunshine_checkout' );

	}


	public function get_checkout_field_html( $id, $field ) {

		if ( isset( $field['visible'] ) && ! $field['visible'] ) {
			return;
		}

		$value = '';

		if ( ! empty( $field['default'] ) ) {
			$value = $field['default'];
		}

		$checkout_data       = $this->get_checkout_data();
		$checkout_data_value = $this->get_checkout_data_item( $id );
		if ( ! empty( $checkout_data_value ) && $id != 'payment_method' ) {
			$value = $checkout_data_value;
		}

		// An unticked checkbox is saved to the session as an empty value, and that is a real
		// answer from the customer, so it has to beat the field's default and the stored
		// customer data below. Otherwise reopening the step re-ticks the box on its own --
		// for shipping_as_billing that would throw away the billing address they typed.
		$saved_unticked = ! empty( $field['type'] ) && 'checkbox' === $field['type']
			&& is_array( $checkout_data ) && array_key_exists( $id, $checkout_data )
			&& empty( $checkout_data[ $id ] );
		if ( $saved_unticked ) {
			$value = '';
			// sunshine_form_field() replaces the value it is given with the field's default
			// whenever one exists, so the default has to be cleared too for the unticked
			// answer to survive rendering.
			$field['default'] = '';
		}

		// Fallback to user's stored data
		if ( empty( $value ) && ! $saved_unticked && ( $id != 'payment_method' && $id != 'shipping_method' && $id != 'use_credits' && $id != 'customer_notes' ) ) {
			$value = SPC()->customer->get_meta( $id );
		}

		return sunshine_form_field( $id, $field, $value, false );

	}

	public function show_checkout_field( $id, $field ) {
		// Everything has been fully escaped by the previous functions used to build this massive HTML string.
		echo $this->get_checkout_field_html( $id, $field ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Whether a field's conditions mean it is actually on screen for the customer. A field that
	 * is hidden is not subject to its own required rule -- the browser strips hidden inputs out
	 * of the submission, so enforcing them would block a checkout that was filled in correctly.
	 *
	 * @param array $field Field definition.
	 * @param array $data  Values the conditions are compared against.
	 * @return bool
	 */
	private function is_checkout_field_visible( $field, $data ) {

		if ( isset( $field['visible'] ) && ! $field['visible'] ) {
			return false;
		}

		if ( empty( $field['conditions'] ) ) {
			return true;
		}

		foreach ( $field['conditions'] as $condition ) {

			if ( empty( $condition['field'] ) || empty( $condition['value'] ) || empty( $condition['compare'] ) || empty( $condition['action'] ) ) {
				continue;
			}

			$comparison_field_value = ! empty( $data[ $condition['field'] ] ) ? $data[ $condition['field'] ] : '';
			$comparison_state       = sunshine_value_comparison( $comparison_field_value, $condition['value'], $condition['compare'] );

			if ( ( $comparison_state && $condition['action'] == 'show' ) || ( ! $comparison_state && $condition['action'] == 'hide' ) ) {
				continue;
			}

			return false;
		}

		return true;
	}

	/**
	 * Sections that still have a required field the customer can see but has not filled in.
	 *
	 * Sections are validated one at a time as the customer moves through them, and the result
	 * is remembered in the session. That record can end up out of step with what was actually
	 * entered -- a section can appear after it was passed, two overlapping requests can
	 * overwrite each other's saved values, or the session can be cleared by a finished order.
	 * This re-checks the whole form against what is stored right now, so an order is never
	 * built from a checkout that was not really completed.
	 *
	 * @param array $extra_data Values not yet saved to the session, e.g. the payment method
	 *                          posted with the submit request.
	 * @return array Section name keyed by section id. Empty when the checkout is complete.
	 */
	public function get_incomplete_checkout_sections( $extra_data = array() ) {

		$incomplete = array();
		$data       = array_merge( $this->get_checkout_data(), $extra_data );

		foreach ( $this->fields as $section_id => $section ) {

			if ( empty( $section['fields'] ) ) {
				continue;
			}

			foreach ( $section['fields'] as $field ) {

				if ( empty( $field['type'] ) || $field['type'] == 'submit' || $field['type'] == 'legend' ) {
					continue;
				}

				if ( empty( $field['required'] ) ) {
					continue;
				}

				// Passwords are deliberately never written to the session, so there is nothing
				// here to check them against. Account creation handles its own validation.
				if ( $field['type'] == 'password' ) {
					continue;
				}

				// The payment section is the one section whose values are not saved to the
				// session before this runs -- the submit request only carries the payment
				// method, which arrives through $extra_data. Any other field there, such as
				// one an add-on requires, would always read as empty here and wrongly block
				// the order, so it is left to the form submission that follows.
				if ( 'payment' === $section_id && 'payment_method' !== $field['id'] ) {
					continue;
				}

				if ( ! $this->is_checkout_field_visible( $field, $data ) ) {
					continue;
				}

				if ( ! empty( $data[ $field['id'] ] ) ) {
					continue;
				}

				$incomplete[ $section_id ] = ! empty( $section['name'] ) ? $section['name'] : $section_id;
				continue 2;
			}
		}

		return $incomplete;
	}

	// This only happens on ajax call.
	public function process_section( $section, $data ) {

		SPC()->log( 'Processing checkout section: ' . $section );

		$this->active_section = sanitize_key( $section );

		// Validate all fields in this section
		if ( empty( $this->fields[ $this->active_section ] ) || empty( $this->fields[ $this->active_section ]['fields'] ) ) {
			SPC()->log( 'Invalid checkout section' );
			SPC()->notices->add( __( 'Invalid checkout section', 'sunshine-photo-cart' ) );
			return;
		}

		$errors = array();

		foreach ( $this->fields[ $this->active_section ]['fields'] as $field ) {

			if ( empty( $field['type'] ) || $field['type'] == 'submit' || $field['type'] == 'legend' ) {
				continue;
			}

			$value = ! empty( $data[ $field['id'] ] ) ? $data[ $field['id'] ] : '';

			if ( is_serialized( $value ) ) {
				// Do now allow serialized data to be entered at checkout.
				$this->add_error( __( 'Field contains invalid data', 'sunshine-photo-cart' ) );
				$value = '';
			}

			// Only keep a payment method this cart is offered; a request can name any method.
			if ( 'payment_method' === $field['id'] && '' !== $value && ! array_key_exists( $value, (array) sunshine_get_allowed_payment_methods() ) ) {
				SPC()->log( 'Checkout ignored a payment method that is not allowed: ' . sanitize_key( $value ) );
				$value = '';
			}

			// Save this value to checkout session data (even if invalid, so when we reload form it can prepopulate still)
			if ( $field['type'] != 'password' ) {
				$this->set_checkout_data_item( $field['id'], $value );
			}

			// Check conditional state, is this even showing to the user to truly make it required?
			if ( ! $this->is_checkout_field_visible( $field, $data ) ) {
				continue;
			}

			if ( isset( $field['required'] ) && $field['required'] && empty( $value ) ) {
				SPC()->log( 'Required field is empty: ' . $field['name'] );
				/* translators: %s is the field name */
				$this->add_error( sprintf( __( '%s is required', 'sunshine-photo-cart' ), $field['name'] ) );
				continue;
			}

			if ( empty( $value ) ) { // No need to try and validate any further if nothing passed
				continue;
			}

			switch ( $field['type'] ) {
				case 'email':
					if ( ! is_email( $value ) ) {
						SPC()->log( 'Invalid email' );
						$this->add_error( __( 'Invalid email', 'sunshine-photo-cart' ) );
					}
					break;
			}

			// Let hooks take a stab at validation if we still have no errors yet.
			if ( empty( $this->errors[ $field['id'] ] ) ) {
				$error = apply_filters( 'sunshine_validate_' . $field['type'], false, $value, $field );
				if ( $error ) {
					SPC()->log( 'Validation error: ' . $error );
					$this->errors[ $field['id'] ] = $error;
				}
			}
		}

		// When no shipping method covers the address the customer gave, the Shipping Method
		// step renders as a notice with nothing to pick. It has no required field of its own,
		// so without this the customer could carry on to payment and only be stopped there,
		// away from the message telling them what to do about it.
		if ( 'shipping_method' === $this->active_section && $this->needs_shipping() ) {
			if ( ! sunshine_get_allowed_ship_to_address_methods() ) {
				$this->add_error( $this->get_shipping_unavailable_message() );
			}
		}

		// A payment method with a minimum can't take an order under it, so say so here rather
		// than leaving the customer with a payment form that never loads.
		if ( 'payment' === $this->active_section ) {
			$minimum_error = $this->get_payment_minimum_error( $this->get_checkout_data_item( 'payment_method' ), $this->get_total() );
			if ( $minimum_error ) {
				$this->add_error( $minimum_error );
			}
		}

		// This is where other add-ons can hook in to check stuff.
		do_action( 'sunshine_checkout_validation', $this->active_section, $data );

		/*
		if ( $section == 'payment' ) {
			$this->process_payment();
		}
		*/

		if ( $this->has_errors() ) {
			SPC()->log( 'Checkout has errors and cannot process section: ' . json_encode( $this->get_errors() ) );
			return false;
		}

		// Set section to completed via session.
		end( $this->fields );
		$checkout_sections_completed = SPC()->session->get( 'checkout_sections_completed' );
		if ( ! $checkout_sections_completed ) {
			$checkout_sections_completed = array();
		}

		if ( $this->active_section != key( $this->fields ) && ! sunshine_checkout_section_completed( $this->active_section ) ) {
			$checkout_sections_completed[] = $this->active_section;
			SPC()->session->set( 'checkout_sections_completed', $checkout_sections_completed );
			SPC()->log( 'Checkout section completed: ' . $this->active_section );
			SPC()->log( 'All checkout sections completed: ' . json_encode( $checkout_sections_completed ) );
		}

		// Rebuild the cart and the section list before choosing where to send the customer.
		// What they just entered can change which sections exist -- an address can rule
		// shipping rates in or out -- so picking from the pre-update list can send them to a
		// section that no longer applies, or walk them past one that has just appeared.
		$this->update();

		$next_section = $this->get_first_incomplete_section();

		do_action( 'sunshine_checkout_section_' . $this->active_section . '_process', $data );

		return $next_section;

	}

	public function process_payment() {

		if ( ! isset( $_POST['sunshine_checkout'] ) || $this->active_section != 'payment' ) {
			return false;
		}

		if ( ! wp_verify_nonce( $_POST['sunshine_checkout'], 'sunshine_checkout' ) ) {
			SPC()->log( 'Invalid checkout nonce' );
			return false;
		}

		SPC()->log( 'Processing payment' );

		if ( ! empty( $_POST['payment_method'] ) ) {
			SPC()->log( 'Processing payment for ' . sanitize_key( $_POST['payment_method'] ) );
			$this->process_section( 'payment', $_POST );
		} elseif ( $this->get_total() > 0 ) {
			// The payment step's checks (each gateway's own validation included) only run when
			// the form names a payment method. Without one there is nothing to check the payment
			// against, so an order that costs money must not go any further.
			SPC()->log( 'Blocked payment: no payment method submitted for an order with a total' );
			$this->add_error( __( 'Please select a payment method before completing your order.', 'sunshine-photo-cart' ) );
			return false;
		}

		// If we have any errors then we do not process payment.
		if ( $this->has_errors() ) {
			SPC()->log( 'Checkout has errors and cannot process payment: ' . json_encode( $this->get_errors() ) );
			return false;
		}

		if ( $this->needs_shipping() && ! $this->has_valid_shipping_method() ) {
			SPC()->log( 'Blocked payment: cart needs shipping but no valid shipping method selected' );
			$this->add_error( __( 'Please select a shipping method before completing your order.', 'sunshine-photo-cart' ) );
			return false;
		}

		$order = $this->process_order();
		if ( $order ) {
			$url = apply_filters( 'sunshine_checkout_redirect', $order->get_received_permalink(), $order );
			SPC()->log( 'Checkout created new order and is redirecting' );
			wp_safe_redirect( $url );
			exit;
		}

	}

	public function get_checkout_field( $field_id ) {
		foreach ( $this->fields as $section_id => $section ) {
			foreach ( $section['fields'] as $field ) {
				if ( $field['id'] == $field_id ) {
					return $field;
				}
			}
		}
		return false;
	}

	public function set_checkout_data_item( $key, $value = '' ) {
		$data                         = $this->get_checkout_data();
		$data[ sanitize_key( $key ) ] = sanitize_text_field( $value );
		SPC()->session->set( 'checkout_data', $data );
	}

	// Mark a previously completed checkout section as incomplete so the customer is
	// routed back through it (e.g. when a prior selection is no longer valid).
	private function uncomplete_checkout_section( $section ) {
		$completed = SPC()->session->get( 'checkout_sections_completed' );
		if ( is_array( $completed ) && in_array( $section, $completed, true ) ) {
			$completed = array_values( array_diff( $completed, array( $section ) ) );
			SPC()->session->set( 'checkout_sections_completed', $completed );
		}
	}

	public function get_checkout_data() {
		$data = SPC()->session->get( 'checkout_data' );
		if ( empty( $data ) ) {
			$data = array();
		}
		return $data;
	}

	public function get_checkout_data_item( $key ) {
		$data = $this->get_checkout_data();
		if ( ! empty( $data[ $key ] ) ) {
			return $data[ $key ];
		}
		// If user is logged in, let's look for their customer info as a fallback.
		if ( is_user_logged_in() ) {

			// The profile is only a stand-in until the customer gives an address in this
			// checkout. Once the session holds a shipping country, the session is the whole
			// address -- filling single gaps from the profile can pair an old order's state
			// with a new country that does not even have states.
			if ( 0 === strpos( $key, 'shipping_' ) && array_key_exists( 'shipping_country', $data ) ) {
				return false;
			}

			$value = false;
			switch ( $key ) {
				case 'first_name':
					$value = SPC()->customer->get_first_name();
					break;
				case 'last_name':
					$value = SPC()->customer->get_last_name();
					break;
				case 'email':
					$value = SPC()->customer->get_email();
					break;
				case 'phone':
					$value = SPC()->customer->get_phone();
					break;
				case 'shipping_address1':
					$value = SPC()->customer->get_shipping_address1();
					break;
				case 'shipping_address2':
					$value = SPC()->customer->get_shipping_address2();
					break;
				case 'shipping_state':
					$value = SPC()->customer->get_shipping_state();
					break;
				case 'shipping_postcode':
					$value = SPC()->customer->get_shipping_postcode();
					break;
				case 'shipping_country':
					$value = SPC()->customer->get_shipping_country();
					break;
			}
			return $value;
		}
		return false;
	}

	public function get_checkout_fields() {
		return $this->fields;
	}

	public function init_order() {

		if ( ! isset( $_POST['security'] ) || ! wp_verify_nonce( $_POST['security'], 'sunshine-checkout-init-order' ) ) {
			wp_send_json_error();
		}

		$payment_method = ! empty( $_POST['payment_method'] ) ? sanitize_text_field( $_POST['payment_method'] ) : '';

		// Confirm the checkout was genuinely completed before building anything. Sections are
		// validated one at a time and the result is kept in the session, which can drift from
		// what was actually entered, and nothing else here re-checks it -- the submit request
		// carries no form fields. Without this an order can be saved with no address on it.
		$this->setup( true );
		$incomplete_sections = $this->get_incomplete_checkout_sections( array( 'payment_method' => $payment_method ) );
		if ( ! empty( $incomplete_sections ) ) {
			SPC()->log( 'Blocked order init: checkout is not complete. Still needed: ' . wp_json_encode( array_keys( $incomplete_sections ) ) );
			/* translators: %s is a comma separated list of checkout section names, e.g. "Shipping Address, Payment" */
			$this->add_error( sprintf( __( 'Please complete the following before submitting your order: %s', 'sunshine-photo-cart' ), join( ', ', $incomplete_sections ) ) );
			wp_send_json_error();
		}

		// A cart that needs an account (a session fee's credit and free prints are kept on one)
		// can't be paid for by a guest, or what was paid for goes to nobody. Send the customer
		// back to the Contact step to make an account or log in.
		if ( ! is_user_logged_in() && $this->needs_account() ) {
			SPC()->log( 'Blocked order init: cart needs an account and nobody is logged in' );
			$this->uncomplete_checkout_section( 'contact' );
			$this->add_error( __( 'Please log in or create an account to complete this order', 'sunshine-photo-cart' ) );
			wp_send_json_error();
		}

		// Store credit, a gift card or a code can be used up while the customer is paying, or the cart
		// changed in another tab. The open payment is still for the total on this page, so stop here,
		// before they are charged. The page reloads with the new total. Not when this order was paid
		// already, which spends its credit and codes too: that customer gets a link to it further down.
		$order_id    = SPC()->session->get( 'checkout_order_id' );
		$total       = $this->get_total();
		$total_shown = isset( $_POST['total_shown'] ) ? sanitize_text_field( wp_unslash( $_POST['total_shown'] ) ) : '';
		if ( is_numeric( $total_shown ) && round( (float) $total_shown, 2 ) !== round( (float) $total, 2 ) && ! ( $order_id && sunshine_get_order( $order_id )->is_paid() ) ) {
			SPC()->log( 'Blocked order init: total is ' . $total . ' but the customer was shown ' . $total_shown );
			/* translators: 1: the total the customer saw, 2: the total now */
			$this->add_error( sprintf( __( 'Your order total changed from %1$s to %2$s, so you were not charged. Please review your order and try again.', 'sunshine-photo-cart' ), sunshine_price( $total_shown ), sunshine_price( $total ) ) );
			wp_send_json_error();
		}

		// Checked before the order is saved or any payment form takes the customer's money.
		$minimum_error = $this->get_payment_minimum_error( $payment_method, $total );
		if ( $minimum_error ) {
			SPC()->log( 'Blocked order init: total is under the minimum for ' . sanitize_key( $payment_method ) );
			$this->add_error( $minimum_error );
			wp_send_json_error();
		}

		if ( $order_id ) {
			// A pending order whose payment was already started can still have that payment open
			// on another site (the customer left Mollie's page without coming back, or PayPal's
			// notice hasn't arrived yet). Placing an order again starts a new one, so that open
			// payment can never pay this order a second time. A cancelled or failed payment is
			// reused, and so is a pending order no payment was started for.
			$saved   = sunshine_get_order( $order_id );
			$started = ( $saved && $saved->exists() ) ? (string) $saved->get_meta_value( 'payment_started' ) : '';
			if ( $started && 'pending' === $saved->get_status() ) {
				SPC()->log( 'Order ' . $order_id . ' is waiting on a ' . $started . ' payment, starting a new order' );
				$order_id = '';
			}
		}
		if ( $order_id ) {
			$order = sunshine_get_order( $order_id );
			if ( $order && $order->exists() && ! $order->is_paid() ) {
				SPC()->log( 'Order already exists during init order so using existing order to update: ' . $order_id );
				// A second try after a declined or cancelled payment starts the order over: waiting
				// for payment again, and dated now rather than when the first try was made.
				if ( in_array( $order->get_status(), array( 'failed', 'cancelled' ), true ) ) {
					$order->set_status( 'pending', __( 'Customer is trying to pay again', 'sunshine-photo-cart' ) );
				}
				wp_update_post(
					array(
						'ID'            => $order->get_id(),
						'post_date'     => current_time( 'mysql' ),
						'post_date_gmt' => current_time( 'mysql', 1 ),
					)
				);
			} elseif ( $order && $order->exists() && $order->get_status() != 'pending' ) {
				SPC()->log( 'Order is not the expected status of pending so something went wrong during checkout process: ' . $order->get_status() );
				$url = $order->get_received_permalink();
				$url = add_query_arg( 'sunshine_order_retrieve', 1, $url );
				$this->add_error( __( 'Error encountered during checkout process and your order has already been marked as paid.', 'sunshine-photo-cart' ) . ' <a href="' . $url . '">' . __( 'View the order', 'sunshine-photo-cart' ) . '</a>' );
				SPC()->session->set( 'checkout_order_id', '' );
				wp_send_json_error();
			}
		} else {
			SPC()->log( 'Initializing new order...' );
			$order = new SPC_Order();
			SPC()->session->set( 'checkout_order_id', '' );
		}

		if ( SPC()->cart->get_total() > 0 && empty( $payment_method ) ) {
			SPC()->log( 'No payment method selected and order has a subtotal so adding error' );
			$this->add_error( __( 'No payment method selected', 'sunshine-photo-cart' ) );
			wp_send_json_error();
		}

		if ( is_user_logged_in() ) {
			$order->update_meta_value( 'customer_id', get_current_user_id() );
		}

		// Setting all various meta data including delivery method, shipping method, payment method.
		$data = $this->get_checkout_data();

		// A note only counts when the store shows the Notes field. The checkout steps keep every
		// field's value in the session, shown or not, so a hidden note is blanked here too. That
		// also clears a note left from an earlier try at this same order. When it is shown, the
		// note sent with the order is the newest, and keeps its line breaks, so it wins over the
		// session's copy. The loop below saves whichever is in $data.
		$notes_field = $this->get_checkout_field( 'customer_notes' );
		if ( ! $notes_field || ! $this->is_checkout_field_visible( $notes_field, $data ) ) {
			$data['customer_notes'] = '';
		} elseif ( isset( $_POST['customer_notes'] ) ) {
			$data['customer_notes'] = sanitize_textarea_field( wp_unslash( $_POST['customer_notes'] ) );
		}

		// The customer said their billing address is the same as where the order is going, so
		// copy it across. Only the address fields are copied -- matching on the shipping_
		// prefix alone would also catch shipping_method and write a meaningless billing_method.
		if ( ! empty( $data['shipping_as_billing'] ) && 'yes' == $data['shipping_as_billing'] ) {
			foreach ( SPC()->countries->get_default_address_fields() as $address_field ) {
				$shipping_key = 'shipping_' . $address_field['id'];
				$billing_key  = 'billing_' . $address_field['id'];
				// Fields the shipping address does not have (a country without states, for
				// example) are cleared rather than skipped, so a leftover value from an
				// earlier billing answer cannot end up paired with the copied address.
				$billing_value        = isset( $data[ $shipping_key ] ) ? $data[ $shipping_key ] : '';
				$data[ $billing_key ] = $billing_value;
				// Also put it back into the checkout session. Payment methods that want a
				// billing address read it from there when they take the payment, which
				// happens after this, and the copy above only reaches the saved order.
				$this->set_checkout_data_item( $billing_key, $billing_value );
			}
		}

		$order->set_cart( $this->get_cart_with_line_totals() );
		$order->set_subtotal( $this->get_subtotal() );
		$order->set_subtotal_tax( $this->get_subtotal_tax() );
		$order->set_shipping( $this->get_shipping() );
		$order->set_shipping_tax( $this->get_shipping_tax() );
		$order->set_tax( $this->get_tax() );
		$order->set_discount( $this->get_discount() );
		$order->set_discount_tax( $this->get_discount_tax() );
		$order->set_discount_names( $this->get_discount_names() );
		$order->set_discounts( $this->get_discounts() );
		$order->set_credits( $this->get_credits_applied() );
		$order->set_total( $this->get_total() );
		$order->set_price_has_tax( SPC()->get_option( 'price_has_tax' ) );
		$order->update_meta_value( 'tax_name', $this->get_tax_name() );

		$fees = $this->get_fees();
		$order->update_fees( $fees );

		if ( $this->needs_shipping() && ! $this->has_valid_shipping_method() ) {
			// Diagnostic: this has been an unreproducible failure for this site for years.
			// Log the session's shape so a real occurrence finally leaves a trace, but only
			// which keys exist and the method selections -- no addresses or emails, since
			// the debug log is not the place for customer data.
			SPC()->log(
				'Blocked order init: cart needs shipping but no valid shipping method selected. delivery_method: '
				. ( $this->delivery_method ? $this->delivery_method->get_id() : '(none)' )
				. ' | shipping_method: ' . ( ! empty( $data['shipping_method'] ) ? $data['shipping_method'] : '(none)' )
				. ' | checkout_data keys: ' . wp_json_encode( array_keys( $this->get_checkout_data() ) )
			);
			$this->add_error( __( 'Please select a shipping method before completing your order.', 'sunshine-photo-cart' ) );
			wp_send_json_error();
		}

		if ( ! empty( $this->delivery_method ) ) {
			$order->set_delivery_method( $this->delivery_method->get_id() );
		}
		if ( ! empty( $this->shipping_method ) ) {
			$order->set_shipping_method( $this->shipping_method->get_instance_id() );
		} else {
			// Saving the order again with nothing left to ship drops the first try's method.
			$order->update_meta_value( 'shipping_method', '' );
			$order->update_meta_value( 'shipping_method_name', '' );
		}
		if ( ! empty( $this->payment_method ) ) {
			$order->set_payment_method( $this->payment_method->get_id() );
		}

		$order->set_mode( apply_filters( 'sunshine_checkout_create_order_mode', 'live', $order ) );

		foreach ( $data as $key => $value ) {
			$order->update_meta_value( $key, $value );
			if ( $key !== 'customer_notes' ) {
				SPC()->customer->update_meta( $key, $value );
			}
		}

		// The loop above only overwrites profile fields this order has, so an address field
		// the new address lacks -- a state, when the new country has none -- would keep its
		// old value on the profile and stay paired with the new country forever. When this
		// order collected an address, the whole address is authoritative: clear the profile
		// fields it does not include. Orders that never collected one (pickup with no billing
		// step, for example) leave the stored address alone.
		foreach ( array( 'shipping_', 'billing_' ) as $address_prefix ) {
			if ( empty( $data[ $address_prefix . 'country' ] ) ) {
				continue;
			}
			foreach ( SPC()->countries->get_default_address_fields() as $address_field ) {
				if ( ! isset( $data[ $address_prefix . $address_field['id'] ] ) ) {
					SPC()->customer->update_meta( $address_prefix . $address_field['id'], '' );
				}
			}
		}

		$order_result = $order->save();

		SPC()->log( 'Saving order: ' . $order->get_id() );

		if ( $order_result && $order->get_id() > 0 ) {

			SPC()->log( 'Order initialized and saved: ' . $order->get_id() );

			// Set first: a payment method or add-on can stop the order in the action below, and the
			// customer's next try has to use this order again, not leave it behind.
			SPC()->session->set( 'checkout_order_id', $order->get_id() );

			do_action( 'sunshine_checkout_init_order_success', $order );

			$order_data = array(
				'checkout_data' => SPC()->cart->get_checkout_data(),
				'order_id'      => $order->get_id(),
			);

			SPC()->log( 'Successfully initialized order and returning order data' );

			wp_send_json_success( $order_data );
		}

		$this->add_error( __( 'Failed to initialize order', 'sunshine-photo-cart' ) );
		SPC()->log( 'Failed to initialize order and returning error' );

		wp_send_json_error();
	}

	/**
	 * The saved cart with what each line costs, so the order keeps what was charged for each
	 * line (SPC_Order::add_item()) and a lost line can be put back the same way later.
	 *
	 * @return array
	 */
	public function get_cart_with_line_totals() {
		$cart  = $this->get_cart();
		$lines = array();
		foreach ( (array) $this->get_cart_items() as $cart_item ) {
			if ( $cart_item->get_hash() ) {
				$lines[ $cart_item->get_hash() ] = $cart_item;
			}
		}
		foreach ( (array) $cart as $key => $item ) {
			if ( empty( $item['hash'] ) || empty( $lines[ $item['hash'] ] ) ) {
				continue;
			}
			$line                        = $lines[ $item['hash'] ];
			$cart[ $key ]['line_totals'] = array(
				'price'     => $line->get_price(),
				'tax'       => $line->get_tax(),
				'discount'  => $line->get_discount(),
				'subtotal'  => $line->get_subtotal(),
				// A line without a line discount costs its subtotal (see SPC_Totals_Calculator::set_lines()).
				'total'     => ( $line->get_discount() > 0 ) ? $line->get_total() : $line->get_subtotal(),
				'tax_total' => $line->get_tax_total(),
			);
		}
		return $cart;
	}

	public function process_order() {

		$order_id = SPC()->session->get( 'checkout_order_id' );
		if ( ! $order_id ) {
			SPC()->log( 'Could not process order - no order ID' );
			$this->add_error( __( 'Something happened while trying to process your order. Please contact the site owner for more details.', 'sunshine-photo-cart' ) );
			return false;
		}

		SPC()->log( 'Processing order: ' . $order_id );

		$order = sunshine_get_order( $order_id );

		// CRITICAL: Check if order is already paid to prevent double processing
		// This can happen if form is submitted multiple times or user refreshes during processing.
		if ( $order->is_paid() ) {
			SPC()->log( 'Order ' . $order_id . ' is already paid, skipping processing and returning existing order' );
			return $order;
		}

		$data = $this->get_checkout_data();

		/*
		foreach ( $data as $key => $value ) {
			$order->update_meta_value( $key, $value );
			SPC()->customer->update_meta( $key, $value );
		}
		*/

		// The order's own payment method decides its status once it is processed, so the payment
		// step that runs here has to be that same method. "Free" skips payment, so it is only
		// allowed when there is nothing to pay.
		$checkout_payment_method = $this->get_checkout_data_item( 'payment_method' );
		$free_but_owes           = ( 'free' === $checkout_payment_method && $order->get_total() > 0 );
		$wrong_method            = ( 'free' !== $checkout_payment_method && $checkout_payment_method && $checkout_payment_method !== $order->get_payment_method() );
		if ( $free_but_owes || $wrong_method ) {
			SPC()->log( 'Blocked payment: checkout payment method ' . $checkout_payment_method . ' does not fit order ' . $order->get_id() . ' (payment method ' . $order->get_payment_method() . ', total ' . $order->get_total() . ')' );
			$this->add_error( __( 'Please select a payment method before completing your order.', 'sunshine-photo-cart' ) );
			return false;
		}

		// A method this cart isn't offered (one turned off, limited to admins, or only for free
		// orders) can still be named in a crafted request, so check the order's method here.
		if ( $order->get_total() > 0 && ! array_key_exists( $order->get_payment_method(), (array) sunshine_get_allowed_payment_methods() ) ) {
			SPC()->log( 'Blocked payment: payment method ' . $order->get_payment_method() . ' is not allowed for order ' . $order->get_id() );
			$this->add_error( __( 'Please select a payment method before completing your order.', 'sunshine-photo-cart' ) );
			return false;
		}

		// Store credit, gift cards and limited discount codes can be used up by another order
		// between saving this order and paying for it. Check before any payment is taken.
		// With nothing to charge (they cover the total, or it is paid later), other orders wait
		// until this one has taken its own below. They never wait for a payment.
		$takes_now = ! has_action( 'sunshine_checkout_process_payment_' . $checkout_payment_method ) && $this->lock_credits_and_codes( $order );
		// These charge the customer on the checkout page, before the order gets here. It is too
		// late to say no then, so post_process_order() notes any store credit that ran out.
		$already_charged = in_array( $checkout_payment_method, array( 'square', 'mercadopago' ), true ) || ( 'stripe' === $checkout_payment_method && 'hosted' !== SPC()->get_option( 'stripe_checkout_mode' ) );
		if ( ! $already_charged ) {
			$this->check_order_still_covered( $order );
			$minimum_error = $this->get_payment_minimum_error( $order->get_payment_method(), $order->get_total() );
			if ( $minimum_error ) {
				SPC()->log( 'Blocked payment: order ' . $order->get_id() . ' total is under the minimum for ' . $order->get_payment_method() );
				$this->add_error( $minimum_error );
			}
			do_action( 'sunshine_checkout_before_payment', $order );
		}
		if ( $this->has_errors() ) {
			SPC()->log( 'Blocked payment: ' . json_encode( $this->get_errors() ) );
			sunshine_import_unlock( 'credits_and_codes' );
			return false;
		}

		// do_action( 'sunshine_checkout_process_payment', $this );
		if ( $this->get_checkout_data_item( 'payment_method' ) ) {
			SPC()->log( 'Processing payment action: ' . $this->get_checkout_data_item( 'payment_method' ) );
			// Remember which service was asked to take this order's payment (see init_order()).
			$order->update_meta_value( 'payment_started', $this->get_checkout_data_item( 'payment_method' ) );
			do_action( 'sunshine_checkout_process_payment_' . $this->get_checkout_data_item( 'payment_method' ), $order );
		} elseif ( $order->get_total() > 0 ) {
			$this->add_error( __( 'No payment method', 'sunshine-photo-cart' ) );
		}

		// Recheck for errors after attempting to process payment.
		if ( $this->has_errors() ) {
			SPC()->log( 'Payment processing errors: ' . json_encode( $this->get_errors() ) );
			sunshine_import_unlock( 'credits_and_codes' );
			return false;
		}

		if ( $takes_now ) {
			$this->take_credits_and_codes( $order );
		}

		$do_post_process = apply_filters( 'sunshine_checkout_post_process_order', true, $order, $data );
		if ( $do_post_process ) {
			SPC()->log( 'Doing post process in process_order' );
			$this->post_process_order( $order );
		} else {
			SPC()->log( 'Not doing post process in process_order' );
		}

		if ( apply_filters( 'sunshine_order_clear_cart', true, $order ) ) {
			// Clear checkout data from session data.
			SPC()->session->set( 'checkout_data', '' );
			SPC()->session->set( 'checkout_sections_completed', '' );
			SPC()->cart->empty_cart();
			SPC()->log( 'Cleared cart' );
		}

		SPC()->log( 'Setting checkout order id to empty' );
		SPC()->session->set( 'checkout_order_id', '' );

		return $order;

	}

	/**
	 * Finish an order once it is paid: status, store credit, code counts, the order created
	 * step (gift cards, bookings, stock) and the receipt. Runs once per order.
	 *
	 * @param SPC_Order $order      The order.
	 * @param bool      $set_status False when the status was already chosen, like an admin
	 *                              marking an order paid by hand.
	 * @return bool True when this call finished the order, false when it had already been
	 *              finished (by a payment notice running at the same time, for example).
	 */
	public function post_process_order( $order, $set_status = true ) {
		global $wpdb;

		// Checkout and a payment webhook can both try to finish the same order, sometimes at the
		// same moment. Hold a database lock while finishing it so the second one waits, then sees
		// the marker and stops, instead of sending the receipts and counting discounts twice.
		$lock_name = 'sunshine_post_process_' . $order->get_id();
		$locked    = ( '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 15)', $lock_name ) ) );

		// Read straight from the database, the order object may hold meta loaded before the lock.
		$already_processed = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = 'post_processed' LIMIT 1", $order->get_id() ) );
		if ( $already_processed ) {
			SPC()->log( 'Order ' . $order->get_id() . ' already post processed, skipping' );
			if ( $locked ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			}
			return false;
		}

		SPC()->log( 'Post processing order: ' . $order->get_id() );

		// Set order status.
		$order_status = '';
		if ( $set_status ) {
			$order_status = apply_filters( 'sunshine_create_order_status', $order_status, $order );
		}
		if ( ! empty( $order_status ) ) {
			$order->set_status( $order_status, 'Checkout is setting status to ' . $order_status );
		}

		if ( $this->lock_credits_and_codes( $order ) ) {
			$this->take_credits_and_codes( $order );
		}

		// The order's own customer, not whoever is making this request: a payment service's
		// notice finishes orders with nobody logged in, and an admin can finish one too.
		$customer = $order->get_customer();
		if ( $customer ) {
			SPC()->log( 'Recalculating customer stats' );
			$customer->recalculate_stats();
		}

		$this->order_created( $order );

		if ( apply_filters( 'sunshine_checkout_allow_order_notify', true, $order ) ) {
			SPC()->log( 'Notifying order: ' . $order->get_id() );
			do_action( 'sunshine_order_notify', $order );
		}

		SPC()->session->set( 'checkout_order_id', '' );

		$order->update_meta_value( 'post_processed', current_time( 'timestamp' ) );
		if ( $locked ) {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}

		return true;
	}

	/**
	 * Run sunshine_checkout_create_order for an order, once.
	 *
	 * Add-ons use it to take gift card balances, make bought gift cards, book sessions and lower
	 * stock. It runs when the order is finished, which for payments made on another site is a
	 * later request with no checkout session, so the order's saved checkout data is passed then.
	 */
	public function order_created( $order ) {
		if ( $order->get_meta_value( 'order_created_done' ) ) {
			return;
		}
		$order->update_meta_value( 'order_created_done', current_time( 'timestamp' ) );
		$data = ( (int) SPC()->session->get( 'checkout_order_id' ) === (int) $order->get_id() ) ? $this->get_checkout_data() : array();
		if ( empty( $data ) ) {
			$data = (array) $order->get_meta_data();
		}
		SPC()->log( 'Doing sunshine_checkout_create_order for order ' . $order->get_id() );
		do_action( 'sunshine_checkout_create_order', $order, $data );
	}

	/**
	 * Wait until no other order is taking store credit or using a discount code, so this one sees
	 * what the others left. take_credits_and_codes() lets the next one go.
	 *
	 * @param SPC_Order $order The order.
	 * @return bool False when the order uses neither, so there is nothing to wait for.
	 */
	private function lock_credits_and_codes( $order ) {
		if ( (float) $order->get_credits() <= 0 && ! array_filter( (array) $order->get_discounts() ) ) {
			return false;
		}
		sunshine_import_lock_wait( 'credits_and_codes' );
		// Loaded before the wait.
		wp_cache_delete( $order->get_id(), 'post_meta' );
		wp_cache_delete( (int) $order->get_customer_id(), 'user_meta' );
		return true;
	}

	/**
	 * Take the store credit an order uses off the customer's account and count its discount codes.
	 * Runs once per order, after lock_credits_and_codes().
	 *
	 * @param SPC_Order $order The order.
	 */
	private function take_credits_and_codes( $order ) {
		// Already done by process_order(), or by the same order sent twice at once (a double click).
		if ( get_post_meta( $order->get_id(), 'credits_and_codes_taken', true ) ) {
			sunshine_import_unlock( 'credits_and_codes' );
			return;
		}
		$order->update_meta_value( 'credits_and_codes_taken', current_time( 'mysql' ) );

		// The order's own customer, not whoever is making this request.
		$customer = $order->get_customer();
		if ( $order->get_credits() > 0 && $customer ) {
			// Spent elsewhere while this order was being paid on another site: the payment is
			// already taken, so say plainly on the order how much store credit was missing.
			$credits_taken = min( (float) $order->get_credits(), $customer->get_credits() );
			if ( $credits_taken < (float) $order->get_credits() ) {
				/* translators: 1: store credit the order used, 2: store credit the customer had left */
				$order->add_log( sprintf( __( 'This order used %1$s of store credit, but the customer only had %2$s left when it was paid. The difference was not collected.', 'sunshine-photo-cart' ), sunshine_price( $order->get_credits() ), sunshine_price( $credits_taken ) ) );
				// The order says what really came off the account, so a refund or cancel gives
				// back only that.
				$order->set_credits( $credits_taken );
			}
			$customer->decrease_credits( $credits_taken );
			SPC()->log( 'Decreasing customer ' . $customer->get_id() . ' credits by ' . $credits_taken );
		}

		// Do discount use counts.
		if ( $order->get_discounts() ) {
			SPC()->log( 'Processing discount usage from order: ' . $order->get_id() );
			foreach ( $order->get_discounts() as $discount_code ) {
				$discount = $this->get_fresh_discount( $discount_code );
				// The code can be deleted while the customer pays. The order is still paid, so
				// finish it and skip counting a code that no longer exists.
				if ( ! $discount ) {
					SPC()->log( 'Discount ' . $discount_code . ' on order ' . $order->get_id() . ' no longer exists, use not counted' );
					continue;
				}
				// Used up while this order was being paid on another site: the payment is already
				// taken, so say so on the order.
				if ( $discount->is_used_up( $order->get_customer_id(), $order->get_email() ) ) {
					/* translators: %s is the discount code */
					$order->add_log( sprintf( __( 'Discount code %s had no uses left when this order was paid. The payment was already taken, so the discount stayed on the order.', 'sunshine-photo-cart' ), $discount_code ) );
				}
				$discount->increment_use_count();
				$discount->increment_use_count_by( $order->get_email() );
				if ( $order->get_customer_id() ) {
					$discount->increment_use_count_by( $order->get_customer_id() );
				}
			}
		}

		sunshine_import_unlock( 'credits_and_codes' );
	}

	/**
	 * A discount with its use counts read from the database, since another order may have used it
	 * after this request loaded it.
	 *
	 * @param string $code Discount code.
	 * @return SPC_Discount|false
	 */
	private function get_fresh_discount( $code ) {
		$discount = sunshine_get_discount_by_code( $code );
		if ( ! $discount || ! $discount->exists() ) {
			return false;
		}
		wp_cache_delete( $discount->get_id(), 'post_meta' );
		return new SPC_Discount( $discount->get_id() );
	}

	/**
	 * Add an error when store credit or a discount code on the order has been used up since
	 * the order was saved, for example by an order placed in another browser tab.
	 */
	private function check_order_still_covered( $order ) {
		if ( get_post_meta( $order->get_id(), 'credits_and_codes_taken', true ) ) {
			return; // Used by this order itself, sent twice at once (a double click).
		}
		$credits = (float) $order->get_credits();
		if ( $credits > 0 ) {
			$customer = $order->get_customer();
			if ( ! $customer || $customer->get_credits() < $credits ) {
				SPC()->log( 'Blocked payment: order ' . $order->get_id() . ' uses ' . $credits . ' credits the customer no longer has' );
				$this->add_error( __( 'Your store credit has changed. Please review your order and try again.', 'sunshine-photo-cart' ) );
			}
		}
		foreach ( array_filter( (array) $order->get_discounts() ) as $discount_code ) {
			$discount = $this->get_fresh_discount( $discount_code );
			if ( $discount && $discount->is_used_up( $order->get_customer_id(), $order->get_email() ) ) {
				SPC()->log( 'Blocked payment: discount ' . $discount_code . ' has no uses left for order ' . $order->get_id() );
				/* translators: %s is the discount code */
				$this->add_error( sprintf( __( 'Discount "%s" can no longer be used. Please review your order and try again.', 'sunshine-photo-cart' ), $discount_code ) );
			}
		}
	}

	public function get_active_section() {
		return $this->active_section;
	}

	public function create_customer( $data ) {
		if ( ! is_user_logged_in() && ! empty( $data['email'] ) ) {

			// Same limit as the signup popup on "that email already has an account" answers. Once a
			// visitor reaches it, stop answering: they carry on as a guest, so the answer can't be
			// read from what happens and a real sale isn't lost. Stores that require an account
			// can't take a guest order, so they ask the visitor to try again later.
			if ( sunshine_is_rate_limited( 'signup_existing_email', 5 ) ) {
				SPC()->log( 'Checkout account check skipped - too many attempts with emails that already have an account' );
				if ( ! SPC()->get_option( 'allow_guest_checkout' ) ) {
					$this->add_error( __( 'Too many signup attempts, please try again later', 'sunshine-photo-cart' ) );
					$this->uncomplete_checkout_section( 'contact' );
					wp_send_json_error();
				}
				return;
			}

			// Get user by email address.
			$user = get_user_by( 'email', $data['email'] );
			if ( $user ) {
				sunshine_add_rate_limit_attempt( 'signup_existing_email', HOUR_IN_SECONDS );
				SPC()->log( 'User account already exists with that email address' );
				$this->add_error( __( 'User account already exists with that email address - please login to continue', 'sunshine-photo-cart' ) );
				$this->uncomplete_checkout_section( 'contact' );
				wp_send_json_error();
			}

			// The password field is hidden when signup is disabled, but a password can still be sent.
			if ( ! empty( $data['password'] ) && ! SPC()->get_option( 'disable_signup' ) ) {

				SPC()->log( 'Creating customer at checkout' );

				$args    = array(
					'user_login' => sunshine_new_customer_username( $data['email'] ),
					'user_email' => $data['email'],
					'user_pass'  => $data['password'],
					'first_name' => $data['first_name'],
					'last_name'  => $data['last_name'],
					'role'       => sunshine_get_customer_role(),
				);
				$user_id = wp_insert_user( $args );
				if ( is_wp_error( $user_id ) ) {
					SPC()->log( 'Error creating user: ' . $user_id->get_error_message() );
					$this->add_error( $user_id->get_error_message() );
					$this->uncomplete_checkout_section( 'contact' );
					wp_send_json_error();
				}

				$creds = array(
					'user_login'    => $data['email'],
					'user_password' => $data['password'],
					'remember'      => true,
				);
				$login = wp_signon( $creds, is_ssl() );
				if ( is_wp_error( $login ) ) {
					SPC()->log( 'Error logging in user: ' . $login->get_error_message() );
					$this->add_error( $login->get_error_message() );
					$this->uncomplete_checkout_section( 'contact' );
					wp_send_json_error();
				}

				$customer       = new SPC_Customer( $user_id );
				SPC()->customer = $customer;

				do_action( 'sunshine_after_signup', $customer, $data['email'] );

				SPC()->session->set( 'checkout_refresh', true );

			}
		}
	}

	public function order_retrieve() {

		// If doing ajax, don't bother.
		if ( wp_doing_ajax() ) {
			return;
		}

		// If we are getting the order let's clear the checkout order id so we don't keep showing this issue.
		if ( isset( $_GET['sunshine_order_retrieve'] ) ) {
			SPC()->session->set( 'checkout_order_id', '' );
			return;
		}

		$checkout_order_id = SPC()->session->get( 'checkout_order_id' );
		if ( ! empty( $checkout_order_id ) ) {
			SPC()->log( 'We found a checkout order id on a page load...' );
			$order = sunshine_get_order( $checkout_order_id );
			if ( $order->exists() && $order->is_paid() ) {
				// We have an issue here. An order is paid but still in the session.
				$url = $order->get_received_permalink();
				$url = add_query_arg( 'sunshine_order_retrieve', 1, $url );
				$this->add_error( __( 'It appears your previous checkout has already been processed.', 'sunshine-photo-cart' ) . ' <a href="' . $url . '">' . __( 'View the order', 'sunshine-photo-cart' ) . '</a>' );
			} else {
				SPC()->log( 'but order is not yet marked as paid' );
			}
		}

	}
}
