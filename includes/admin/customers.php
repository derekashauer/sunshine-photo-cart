<?php
function sunshine_customers_page() {
	?>
	<div class="wrap">

		<?php
		// A single profile closes the wrap itself, so the Sunshine footer below lines up.
		if ( isset( $_GET['customer'] ) ) {
			sunshine_customer_page( sanitize_text_field( $_GET['customer'] ) );
			echo '</div>';
			return;
		}
		if ( isset( $_GET['guest'] ) ) {
			sunshine_guest_page( sanitize_text_field( wp_unslash( $_GET['guest'] ) ) );
			echo '</div>';
			return;
		}

		$views = array(
			'registered' => __( 'Registered', 'sunshine-photo-cart' ),
			'guests'     => __( 'Guests', 'sunshine-photo-cart' ),
		);
		$view  = ( isset( $_GET['view'] ) && 'guests' === $_GET['view'] ) ? 'guests' : 'registered';
		?>

		<h1></h1>

		<form id="sunshine-customer-list" method="get" action="<?php echo esc_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers' ) ); ?>">
			<input type="hidden" name="post_type" value="sunshine-gallery" />
			<input type="hidden" name="page" value="sunshine-customers" />
			<input type="hidden" name="view" value="<?php echo esc_attr( $view ); ?>" />
			<?php
			if ( 'guests' === $view ) {
				$customers_table = new SPC_Customers_Guests_Table();
				$search_label    = esc_html__( 'Search Guests', 'sunshine-photo-cart' );
			} else {
				$customers_table = new SPC_Customers_Table();
				$search_label    = esc_html__( 'Search Customers', 'sunshine-photo-cart' );
			}
			$customers_table->prepare_items();
			?>

			<div id="sunshine-reports-header">
				<div id="sunshine-reports-header--title">
					<h1><?php esc_html_e( 'Customers', 'sunshine-photo-cart' ); ?></h1>
				</div>
				<div id="sunshine-reports-header--filter">
					<?php $customers_table->search_box( $search_label, 'sunshine-customers' ); ?>
				</div>
			</div>

			<div id="sunshine-page--main">

				<?php sunshine_admin_page_nav( $views, $view, 'view', array( 's', 'paged', 'orderby', 'order' ) ); ?>

				<div id="sunshine-page--content">
					<?php
					$customers_table->views();
					$customers_table->display();
					?>
				</div>

			</div>
		</form>

	</div>
	<?php
}

/**
 * Address of a guest's page on the Customers screen.
 *
 * @param string $email Guest's email.
 * @return string
 */
function sunshine_admin_guest_url( $email ) {
	return add_query_arg( 'guest', rawurlencode( strtolower( $email ) ), admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers' ) );
}

/**
 * A guest's page: everything saved under their email, laid out like a customer's page.
 *
 * @param string $email Guest's email.
 */
function sunshine_guest_page( $email ) {
	$guest = sunshine_get_guest( $email );

	// They made an account since: show that instead.
	if ( ! $guest ) {
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			sunshine_customer_page( $user->ID );
			return;
		}
	}

	$list_url = admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers&view=guests' );
	?>
	<h1>
		<a href="<?php echo esc_url( $list_url ); ?>"><?php esc_html_e( 'Customers', 'sunshine-photo-cart' ); ?></a> > <?php echo esc_html( $guest ? $guest['email'] : $email ); ?>
		<?php if ( $guest ) { ?>
			<a href="mailto:<?php echo esc_attr( $guest['email'] ); ?>" class="button" style="float:right;"><?php esc_html_e( 'Send Email', 'sunshine-photo-cart' ); ?></a>
			<a href="<?php echo esc_url( admin_url( 'edit-comments.php?email=' . rawurlencode( $guest['email'] ) ) ); ?>" class="button" style="float:right; margin-right: 10px;"><?php esc_html_e( 'View Comments', 'sunshine-photo-cart' ); ?></a>
		<?php } ?>
	</h1>

	<?php
	if ( ! $guest ) {
		echo '<p>' . esc_html__( 'No guest found with this email.', 'sunshine-photo-cart' ) . '</p>';
		return;
	}
	?>

	<form method="post" action="<?php echo esc_url( sunshine_admin_guest_url( $guest['email'] ) ); ?>">
	<?php wp_nonce_field( 'sunshine_guest_save', 'sunshine_guest_save' ); ?>
	<div id="sunshine-customer-page">
		<?php
		$tabs = array(
			10 => 'galleries',
			20 => 'orders',
			30 => 'records',
		);
		$tabs = apply_filters( 'sunshine_guest_tabs', $tabs );
		ksort( $tabs );
		foreach ( $tabs as $tab ) {
			// A section with nothing to show leaves out its box.
			ob_start();
			do_action( 'sunshine_guest_tab_' . $tab, $guest );
			$content = trim( ob_get_clean() );
			if ( '' !== $content ) {
				echo '<div class="sunshine-customer-tab" id="sunshine-customer-tab-' . esc_attr( $tab ) . '">' . $content . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by each section.
			}
		}
		?>
	</div>
	</form>
	<?php
}

add_action( 'admin_init', 'sunshine_guest_save' );
/**
 * Saves a guest's page. Sunshine has nothing to save for a guest itself; add-ons act on
 * sunshine_guest_save, like Automated Emails resubscribing them.
 */
function sunshine_guest_save() {
	if ( empty( $_POST['sunshine_guest_save'] ) || empty( $_GET['guest'] ) ) {
		return;
	}
	if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sunshine_guest_save'] ) ), 'sunshine_guest_save' ) || ! current_user_can( 'sunshine_customers' ) ) {
		return;
	}

	$email = strtolower( trim( sanitize_text_field( wp_unslash( $_GET['guest'] ) ) ) );
	do_action( 'sunshine_guest_save', wp_unslash( $_POST ), $email );

	SPC()->notices->add_admin( 'guest_update', __( 'Guest has been updated', 'sunshine-photo-cart' ) );
}

add_action( 'sunshine_guest_tab_galleries', 'sunshine_guest_tab_galleries' );
/**
 * Galleries the guest is tied to, and how.
 *
 * @param array $guest Guest from sunshine_get_guests().
 */
function sunshine_guest_tab_galleries( $guest ) {
	$sources   = array(
		'email'   => __( 'Gave email', 'sunshine-photo-cart' ),
		'terms'   => __( 'Agreed to terms', 'sunshine-photo-cart' ),
		'ordered' => __( 'Ordered', 'sunshine-photo-cart' ),
	);
	$galleries = $guest['galleries'];
	krsort( $galleries );
	?>
	<h2 id="galleries"><?php esc_html_e( 'Galleries', 'sunshine-photo-cart' ); ?> (<?php echo esc_html( count( $galleries ) ); ?>)</h2>
	<?php if ( $galleries ) { ?>
		<table>
			<?php
			foreach ( $galleries as $gallery_id => $gallery_sources ) {
				$gallery = sunshine_get_gallery( $gallery_id );
				if ( ! $gallery || ! $gallery->get_id() ) {
					continue;
				}
				$how = array();
				foreach ( $gallery_sources as $source ) {
					$how[] = $sources[ $source ];
				}
				?>
				<tr>
					<td><a href="<?php echo esc_url( admin_url( 'post.php?post=' . $gallery->get_id() . '&action=edit' ) ); ?>"><?php echo esc_html( $gallery->get_name() ); ?></a></td>
					<td><?php echo esc_html( implode( ', ', $how ) ); ?></td>
					<td><a href="<?php echo esc_url( $gallery->get_permalink() ); ?>" target="_blank"><?php esc_html_e( 'View', 'sunshine-photo-cart' ); ?></a></td>
				</tr>
			<?php } ?>
		</table>
	<?php } else { ?>
		<p><?php esc_html_e( 'No galleries', 'sunshine-photo-cart' ); ?></p>
	<?php } ?>
	<?php
}

add_action( 'sunshine_guest_tab_orders', 'sunshine_guest_tab_orders' );
/**
 * The guest's orders, with totals from the paid ones.
 *
 * @param array $guest Guest from sunshine_get_guests().
 */
function sunshine_guest_tab_orders( $guest ) {
	sunshine_admin_orders_box( array_filter( array_map( 'sunshine_get_order', $guest['order_ids'] ) ), $guest['orders'], $guest['spent'] );
}

add_action( 'sunshine_guest_tab_records', 'sunshine_guest_tab_records' );
/**
 * Gallery terms agreements and screenshot attempts saved under the guest's email.
 *
 * @param array $guest Guest from sunshine_get_guests().
 */
function sunshine_guest_tab_records( $guest ) {
	$terms_agreements = sunshine_get_gallery_terms_agreements( array( 'email' => $guest['email'] ) );
	if ( $terms_agreements ) {
		?>
		<h2><?php esc_html_e( 'Gallery Terms Agreements', 'sunshine-photo-cart' ); ?></h2>
		<?php echo wp_kses_post( sunshine_gallery_terms_agreements_table( $terms_agreements, true ) ); ?>
		<?php
	}

	$protection_attempts = sunshine_get_protection_attempts(
		array(
			'email' => $guest['email'],
			'limit' => 500,
		)
	);
	if ( $protection_attempts ) {
		?>
		<h2><?php esc_html_e( 'Screenshot, Save and Print Attempts', 'sunshine-photo-cart' ); ?></h2>
		<?php echo wp_kses_post( sunshine_protection_log_table( $protection_attempts, true ) ); ?>
		<?php
	}
}

/**
 * The Orders box on a customer's or guest's page: every order, with Total and Avg Order from
 * the paid ones only.
 *
 * @param SPC_Order[] $orders     Every order, newest first.
 * @param int         $paid_count How many are paid.
 * @param float       $spent      Paid orders' totals less refunds.
 */
function sunshine_admin_orders_box( $orders, $paid_count, $spent ) {
	?>
	<h2 id="orders"><?php esc_html_e( 'Orders', 'sunshine-photo-cart' ); ?> (<?php echo esc_html( count( $orders ) ); ?>)</h2>

	<?php if ( $paid_count ) { ?>
	<div id="sunshine-customer-order-stats">
		<div class="sunshine-customer-order-stat">
			<h3><?php esc_html_e( 'Total', 'sunshine-photo-cart' ); ?></h3>
			<p><?php echo wp_kses_post( sunshine_price( $spent ) ); ?></p>
		</div>
		<div class="sunshine-customer-order-stat">
			<h3><?php esc_html_e( 'Avg Order', 'sunshine-photo-cart' ); ?></h3>
			<p><?php echo wp_kses_post( sunshine_price( $spent / $paid_count ) ); ?></p>
		</div>
	</div>
	<?php } ?>

	<?php
	if ( empty( $orders ) ) {
		echo '<p>' . esc_html__( 'No orders', 'sunshine-photo-cart' ) . '</p>';
		return;
	}
	?>
	<table id="sunshine-orders-table">
		<?php foreach ( $orders as $order ) { ?>
		<tr>
			<td><a href="<?php echo esc_url( admin_url( 'post.php?action=edit&post=' . $order->get_id() ) ); ?>"><?php echo esc_html( $order->get_name() ); ?></a></td>
			<td><?php echo esc_html( $order->get_date() ); ?></td>
			<td><?php echo esc_html( $order->get_status_name() ); ?></td>
			<td><?php echo wp_kses_post( $order->get_total_formatted() ); ?></td>
		</tr>
		<?php } ?>
	</table>
	<?php
}

function sunshine_customer_page( $customer_id ) {
	$customer = new SPC_Customer( $customer_id );
	?>
	<h1>
		<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers' ) ); ?>"><?php esc_html_e( 'Customers', 'sunshine-photo-cart' ); ?></a> > <?php echo esc_html( $customer->get_name() ); ?>
		<a href="<?php echo esc_url( admin_url( 'user-edit.php?user_id=' . $customer_id ) ); ?>" class="button" style="float:right;"><?php esc_html_e( 'Edit user', 'sunshine-photo-cart' ); ?></a>
		<a href="mailto:<?php echo esc_html( $customer->get_email() ); ?>" class="button" style="float:right; margin-right: 10px;"><?php esc_html_e( 'Send Email', 'sunshine-photo-cart' ); ?></a>
		<a href="<?php echo esc_url( admin_url( 'edit-comments.php?email=' . $customer->get_email() ) ); ?>" class="button" style="float:right; margin-right: 10px;"><?php esc_html_e( 'View Comments', 'sunshine-photo-cart' ); ?></a>
	</h1>

	<form method="post" action="<?php echo esc_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers&customer=' . $customer_id ) ); ?>">

		<?php wp_nonce_field( 'sunshine_customer_save', 'sunshine_customer_save' ); ?>
		<div id="sunshine-customer-page">

			<?php
			$tabs = array(
				10 => 'profile',
				20 => 'orders',
				30 => 'favorites',
				40 => 'activity',
			);
			$tabs = apply_filters( 'sunshine_customer_tabs', $tabs );
			ksort( $tabs );
			foreach ( $tabs as $tab ) {
				echo '<div class="sunshine-customer-tab" id="sunshine-customer-tab-' . esc_attr( $tab ) . '">';
				do_action( 'sunshine_customer_tab_' . $tab, $customer );
				echo '</div>';
			}
			?>

		</div>
	</form>

	<?php
}

add_action( 'admin_init', 'sunshine_customer_save' );
function sunshine_customer_save() {

	if ( ! isset( $_POST ) ) {
		return;
	}

	$post_data = wp_unslash( $_POST );

	if ( empty( $post_data['sunshine_customer_save'] ) || ! wp_verify_nonce( $post_data['sunshine_customer_save'], 'sunshine_customer_save' ) ) {
		return;
	}

	$customer_id = sanitize_text_field( $_GET['customer'] );
	$customer    = new SPC_Customer( $customer_id );

	if ( isset( $_POST['credits'] ) ) {
		$customer->set_credits( sanitize_text_field( $post_data['credits'] ) );
	}

	do_action( 'sunshine_customer_save', $post_data, $customer );

	SPC()->notices->add_admin( 'customer_update', __( 'Customer has been updated', 'sunshine-photo-cart' ) );

}

add_action( 'sunshine_customer_tab_profile', 'sunshine_customer_tab_profile' );
function sunshine_customer_tab_profile( $customer ) {
	?>

	<h2 id="profile"><?php esc_html_e( 'Profile', 'sunshine-photo-cart' ); ?></h2>

	<h3><?php esc_html_e( 'Shipping Address', 'sunshine-photo-cart' ); ?></h3>
	<?php if ( $customer->has_shipping_address() ) { ?>
		<p><?php echo wp_kses_post( $customer->get_shipping_address_formatted() ); ?></p>
	<?php } else { ?>
		<p><?php esc_html_e( 'No shipping address collected for this customer', 'sunshine-photo-cart' ); ?>
	<?php } ?>

	<h3><?php esc_html_e( 'Billing Address', 'sunshine-photo-cart' ); ?></h3>
	<?php if ( $customer->has_billing_address() ) { ?>
		<p><?php echo wp_kses_post( $customer->get_billing_address_formatted() ); ?></p>
	<?php } else { ?>
		<p><?php esc_html_e( 'No billing address collected for this customer', 'sunshine-photo-cart' ); ?>
	<?php } ?>

	<h3><?php esc_html_e( 'Credits', 'sunshine-photo-cart' ); ?></h3>
	<p>
		<input type="number" name="credits" value="<?php echo esc_attr( $customer->get_credits() ); ?>" min="0" step=".01" /> <button type="submit" id="sunshine-customer-save-credits" class="button" size="10"><?php esc_html_e( 'Save credits', 'sunshine-photo-cart' ); ?></button>
	</p>

	<?php
	$galleries = $customer->get_galleries();
	if ( $galleries ) {
		?>
		<h3><?php esc_html_e( 'Assigned Private Galleries', 'sunshine-photo-cart' ); ?></h3>
		<ul>
			<?php foreach ( $galleries as $gallery ) { ?>
				<li><a href="<?php echo esc_url( admin_url( 'post.php?post=' . $gallery->get_id() . '&action=edit' ) ); ?>"><?php echo esc_html( $gallery->get_name() ); ?></a></li>
			<?php } ?>
		</ul>
	<?php } ?>

	<?php
	// By email, so records made as a guest before the account existed show too. An email also
	// finds every record saved under this account.
	$records_for      = $customer->get_email() ? array( 'email' => $customer->get_email() ) : array( 'user_id' => $customer->get_id() );
	$terms_agreements = sunshine_get_gallery_terms_agreements( $records_for );
	if ( $terms_agreements ) {
		?>
		<h3><?php esc_html_e( 'Gallery Terms Agreements', 'sunshine-photo-cart' ); ?></h3>
		<?php echo wp_kses_post( sunshine_gallery_terms_agreements_table( $terms_agreements, true ) ); ?>
	<?php } ?>

	<?php
	$protection_attempts = sunshine_get_protection_attempts( array_merge( $records_for, array( 'limit' => 500 ) ) );
	if ( $protection_attempts ) {
		?>
		<h3><?php esc_html_e( 'Screenshot, Save and Print Attempts', 'sunshine-photo-cart' ); ?></h3>
		<?php echo wp_kses_post( sunshine_protection_log_table( $protection_attempts, true ) ); ?>
	<?php } ?>

	<?php
}

add_action( 'sunshine_customer_tab_orders', 'sunshine_customer_tab_orders' );
function sunshine_customer_tab_orders( $customer ) {
	sunshine_admin_orders_box( $customer->get_orders(), (int) $customer->get_order_count(), (float) $customer->get_order_totals() );
}

add_action( 'sunshine_customer_tab_favorites', 'sunshine_customer_tab_favorites' );
function sunshine_customer_tab_favorites( $customer ) {
	$images    = $customer->get_favorites();
	$galleries = array();
	if ( ! empty( $images ) ) {
		foreach ( $images as $image ) {
			$gallery_id = $image->get_gallery_id();
			if ( ! empty( $gallery_id ) ) {
				$galleries[ $gallery_id ] = $image->get_gallery_name();
			}
		}
	}
	?>

	<h2 id="favorites"><?php esc_html_e( 'Favorites', 'sunshine-photo-cart' ); ?> (<?php echo esc_html( $customer->get_favorites_count() ); ?>)</h2>
	<?php
	if ( count( $galleries ) > 1 ) {
		echo '<p><select name="gallery"><option value="">' . esc_html__( 'Filter by gallery', 'sunshine-photo-cart' ) . '</option>';
		foreach ( $galleries as $id => $name ) {
			echo '<option value="' . esc_attr( $id ) . '">' . esc_html( $name ) . '</option>';
		}
		echo '</select></p>';
	}

	if ( ! empty( $images ) ) {
		$file_names = array();
		foreach ( $images as $image ) {
			$file_names[] = $image->get_file_name();
		}
		echo '<input type="text" id="filenames" style="width:70%" value="' . esc_attr( join( ',', $file_names ) ) . '" />';
		echo ' <a id="copy-filenames" class="button">' . esc_html__( 'Copy to clipboard', 'sunshine-photo-cart' ) . '</a><br /><br />';
		echo '<script>
			jQuery("#copy-filenames").on( "click", function(){
				jQuery("#filenames").trigger( "select" );
				document.execCommand( "copy" );
				jQuery( this ).html( "Copied!" );
				return false;
			});
			</script>';
	}
	?>

	<div id="sunshine-customer-favorites">
	<?php
	if ( ! empty( $images ) ) {
		foreach ( $images as $image ) {
			echo '<div class="sunshine-customer-favorite-image" data-gallery="' . esc_attr( $image->get_gallery_id() ) . '">';
			$image->output();
			echo esc_html( $image->get_file_name() );
			if ( $image->get_gallery_id() ) {
				echo '<br /><em><a href="' . esc_url( admin_url( 'edit.php?post_id=' . $image->get_gallery_id() ) ) . '">' . esc_html( $image->get_gallery_name() ) . '</a></em>';
			}
			echo '</div>';
		}
	} else {
		echo '<p>' . esc_html__( 'No favorites', 'sunshine-photo-cart' ) . '</p>';
	}
	?>
	</div>
	<script>
	jQuery( document ).ready(function($){
		$( 'select[name="gallery"]' ).on( 'change', function(){
			$( '.sunshine-customer-favorite-image' ).hide();
			var gallery = $( 'option:selected', this ).val();
			$( '.sunshine-customer-favorite-image[data-gallery=' + gallery + ']' ).show();
		});
	});
	</script>
	<?php
}

add_action( 'sunshine_customer_tab_activity', 'sunshine_customer_tab_activity' );
function sunshine_customer_tab_activity( $customer ) {
	?>

	<?php if ( ! is_sunshine_addon_active( 'analytics' ) ) { ?>

		<h2 id="activity">Get the Advanced Reports & Customer Activity Add-on!</h2>

		<p style="font-size: 18px;">Upgrade to see exactly what and when this customer interacts with your galleries including:</p>
		<ul style="font-size: 18px;" class="sunshine-check-list">
			<li>Viewing galleries and images</li>
			<li>Adding to favorites</li>
			<li>Sharing an image</li>
			<li>Adding to cart</li>
			<li>Making a purchase</li>
		</ul>
		<p style="font-size: 18px;"><strong>ALSO!</strong> Get additional advanced reports to see your most popular products, images, galleries, and more!</p>
		<?php if ( SPC()->is_pro() ) { ?>
			<p align="center"><a href="<?php echo esc_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-addons' ) ); ?>" class="button-primary">See your add-ons</a></p>
		<?php } else { ?>
			<p align="center"><a href="https://www.sunshinephotocart.com/addon/analytics/" target="_blank" class="button-primary">View details</a></p>
		<?php } ?>

	<?php } ?>


	<?php
}

add_filter( 'comments_clauses', 'sunshine_filter_comments_by_email', 10, 2 );
function sunshine_filter_comments_by_email( $clauses, $query ) {
	if ( ! is_admin() || ! isset( $_GET['email'] ) ) {
		return $clauses;
	}
	global $wpdb;
	$email             = sanitize_email( $_GET['email'] );
	$clauses['where'] .= $wpdb->prepare( ' AND comment_author_email = %s', $email );
	return $clauses;
}
