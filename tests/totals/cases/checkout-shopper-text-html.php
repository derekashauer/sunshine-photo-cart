<?php
/**
 * Text a shopper types is shown as text, never turned into HTML.
 *
 * Order notes, the comment on each cart item, photo comments and the "share favorites" note are
 * cleaned with sanitize_textarea_field(), which leaves "< div id=... class=tagsdiv>" alone (a "<"
 * followed by a space is not a tag to strip_tags). These were then printed with wp_kses_post(),
 * which turns that text back into a real <div> with the shopper's id and class. On the order
 * edit screen WordPress's own tags-box.js builds HTML from such a div's id, so a guest's script
 * ran for the admin. Every place that prints this text must print it escaped.
 *
 * Orders are placed through the real checkout step (init_order) with the Test payment method,
 * which leaves them waiting for payment, so no receipt is sent.
 */

$t = 'SPC_Totals_Test';

$attack = "< div id=\"x\" class=\"tagsdiv\">boom\nline two";

/**
 * Whether printed HTML has the shopper's text as a live element.
 *
 * @param string $html Printed HTML.
 * @return bool
 */
$has_live_div = function ( $html ) {
	return false !== stripos( $html, '<div id="x"' ) || false !== strpos( $html, 'class="tagsdiv"' );
};

/**
 * Whether printed HTML shows the shopper's text, escaped.
 *
 * @param string $html Printed HTML.
 * @return bool
 */
$shows_text = function ( $html ) {
	return false !== strpos( $html, '&lt; div id=&quot;x&quot; class=&quot;tagsdiv&quot;&gt;boom' );
};

$t::test(
	'Order notes and item comments print as text on every screen and email',
	function () use ( $t, $attack, $has_live_div, $shows_text ) {
		$t::option( 'general_fields', array( 'notes' ) );
		$t::option( 'required_general_fields', array() );
		$item = SPC()->cart->add_item( $t::product( 10 ), 0, '', '', array(), 1, $attack );
		if ( empty( $item ) ) {
			throw new Exception( 'Could not add the product to the cart' );
		}
		$t::calculate();
		$_POST['customer_notes'] = $attack;
		try {
			$order = $t::place_order();
		} finally {
			unset( $_POST['customer_notes'] );
		}
		$t::same( $attack, $order->get_customer_notes(), 'note saved as typed' );

		if ( ! class_exists( 'SPC_Admin_Order' ) ) {
			include_once SUNSHINE_PHOTO_CART_PATH . 'includes/admin/sunshine-order.php';
		}
		$admin = new SPC_Admin_Order();

		$screens = array();

		$before          = isset( $GLOBALS['post'] ) ? $GLOBALS['post'] : null;
		$GLOBALS['post'] = get_post( $order->get_id() );
		ob_start();
		try {
			$admin->order_data();
		} finally {
			$screens['order screen: customer notes'] = ob_get_clean();
			$GLOBALS['post']                         = $before;
		}
		ob_start();
		$admin->items_tab( $order );
		$screens['order screen: items'] = ob_get_clean();

		// The bulk "print order items" page, which the order list loads with a list of order IDs.
		$screens['admin/order-items'] = sunshine_get_template_html( 'admin/order-items', array( 'ids' => array( $order->get_id() ) ) );
		foreach ( array( 'invoice/admin', 'email/customer-receipt', 'email/admin-receipt', 'email/order-status', 'order/details' ) as $template ) {
			$screens[ $template ] = sunshine_get_template_html( $template, array( 'order' => $order ) );
		}
		$order_items = $order->get_items();
		$screens['order/item'] = sunshine_get_template_html( 'order/item', array( 'item' => reset( $order_items ) ) );
		$cart_items            = SPC()->cart->get_cart_items();
		if ( ! empty( $cart_items ) ) {
			$screens['cart/item'] = sunshine_get_template_html(
				'cart/item',
				array(
					'cart_item' => reset( $cart_items ),
					'iterator'  => 0,
				)
			);
		}

		foreach ( $screens as $where => $html ) {
			$t::same( false, $has_live_div( $html ), $where . ': shopper text became a live element' );
			$t::same( true, $shows_text( $html ), $where . ': shopper text shown escaped' );
		}

		// Name, email, phone and VAT number are typed at checkout too.
		$fields = array(
			'first_name' => '< div id="fn" class="tagsdiv">name',
			'email'      => '< div id="em" class="tagsdiv">email',
			'phone'      => '< div id="ph" class="tagsdiv">phone',
			'vat'        => '< div id="vt" class="tagsdiv">vat',
		);
		foreach ( $fields as $key => $value ) {
			update_post_meta( $order->get_id(), $key, $value );
		}
		$order = sunshine_get_order( $order->get_id() );
		foreach ( array( 'invoice/admin', 'email/customer-receipt', 'email/admin-receipt', 'email/order-status' ) as $template ) {
			$html = sunshine_get_template_html( $template, array( 'order' => $order ) );
			$t::same( false, false !== strpos( $html, 'class="tagsdiv"' ), $template . ': name, email, phone or VAT became a live element' );
			if ( 'invoice/admin' === $template ) {
				foreach ( $fields as $key => $value ) {
					$t::same( true, false !== strpos( $html, esc_html( $value ) ), $template . ': ' . $key . ' shown escaped' );
				}
			}
		}
		$t::same( true, false !== strpos( sunshine_get_template_html( 'email/admin-receipt', array( 'order' => $order ) ), esc_html( $fields['vat'] ) ), 'admin receipt: VAT shown escaped' );
	}
);

$t::test(
	'A new customer\'s name prints as text in the signup email',
	function () use ( $t ) {
		$id = $t::customer();
		update_user_meta( $id, 'first_name', '< div id="x" class="tagsdiv">boom' );
		$html = sunshine_get_template_html( 'email/admin-signup', array( 'customer' => new SPC_Customer( $id ) ) );
		$t::same( true, false !== strpos( $html, '&lt; div id=&quot;x&quot; class=&quot;tagsdiv&quot;&gt;boom' ), 'name shown escaped' );
	}
);

$t::test(
	'Photo comments and the share favorites note print as text',
	function () use ( $t, $attack, $has_live_div, $shows_text ) {
		$comment = (object) array(
			'comment_ID'       => 0,
			'comment_author'   => 'Guest',
			'comment_date'     => current_time( 'mysql' ),
			'comment_content'  => $attack,
			'comment_approved' => 1,
			'comment_post_ID'  => 0,
		);
		$comment = new WP_Comment( $comment );

		$screens = array(
			'image/comment' => sunshine_get_template_html( 'image/comment', array( 'comment' => $comment ) ),
		);

		// The email only needs an image to show; any image attachment works.
		$image_ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_mime_type' => 'image',
				'posts_per_page' => 1,
				'fields'         => 'ids',
			)
		);
		if ( $image_ids ) {
			$screens['email/image-comment'] = sunshine_get_template_html(
				'email/image-comment',
				array(
					'comment' => $comment,
					'image'   => sunshine_get_image( $image_ids[0] ),
				)
			);
		}

		foreach ( array( 'email/custom-favorites', 'email/admin-favorites' ) as $template ) {
			$screens[ $template ] = sunshine_get_template_html(
				$template,
				array(
					'note'          => sanitize_textarea_field( $attack ),
					'message'       => '',
					'favorites'     => array(),
					'favorites_url' => home_url( '/' ),
					'file_names'    => array(),
				)
			);
		}

		foreach ( $screens as $where => $html ) {
			$t::same( false, $has_live_div( $html ), $where . ': shopper text became a live element' );
			$t::same( true, $shows_text( $html ), $where . ': shopper text shown escaped' );
		}
		$t::same( true, false !== strpos( $screens['email/custom-favorites'], "boom<br />\nline two" ), 'share note keeps its line break' );
		$t::same( 1, substr_count( $screens['email/custom-favorites'], '<p>&lt; div' ), 'share note is wrapped in one paragraph, not two' );

		// A reply the photographer writes in wp-admin keeps its link.
		$admins = get_users(
			array(
				'role'   => 'administrator',
				'number' => 1,
				'fields' => 'ID',
			)
		);
		$reply  = new WP_Comment(
			(object) array(
				'comment_ID'       => 0,
				'comment_author'   => 'Photographer',
				'comment_date'     => current_time( 'mysql' ),
				'comment_content'  => 'See <a href="https://example.com/">this</a>',
				'comment_approved' => 1,
				'comment_post_ID'  => 0,
				'user_id'          => (int) $admins[0],
			)
		);
		$t::same( true, false !== strpos( sunshine_get_template_html( 'image/comment', array( 'comment' => $reply ) ), '<a href="https://example.com/">this</a>' ), 'photographer reply keeps its link' );
	}
);
