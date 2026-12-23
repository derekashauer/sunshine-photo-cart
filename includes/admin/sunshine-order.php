<?php

// Single order display
class SPC_Admin_Order {

	function __construct() {

		// Sorting/filtering
		add_filter( 'views_edit-sunshine-order', array( $this, 'views_edit' ), 999 );
		add_action( 'restrict_manage_posts', array( $this, 'filter_by_customer' ) );
		add_action( 'wp_ajax_sunshine_customer_search', array( $this, 'customer_search' ) );
		add_action( 'wp_ajax_sunshine_gallery_search', array( $this, 'gallery_search' ) );
		add_filter( 'bulk_actions-edit-sunshine-order', array( $this, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-sunshine-order', array( $this, 'handle_bulk_actions' ), 10, 3 );
		add_filter( 'parse_query', array( $this, 'parse_query' ) );

		// Searching.
		add_filter( 'posts_join', array( $this, 'order_search_join' ), 10, 2 );
		add_filter( 'posts_search', array( $this, 'order_search_where' ), 10, 2 );
		add_filter( 'posts_distinct', array( $this, 'order_search_distinct' ), 10, 2 );

		// Gallery filtering
		add_filter( 'posts_join', array( $this, 'gallery_filter_join' ), 10, 2 );
		add_filter( 'posts_where', array( $this, 'gallery_filter_where' ), 10, 2 );
		add_filter( 'posts_distinct', array( $this, 'gallery_filter_distinct' ), 10, 2 );

		// Columns on main order page
		add_filter( 'manage_sunshine-order_posts_columns', array( $this, 'column_headers' ), 9999 );
		add_action( 'manage_sunshine-order_posts_custom_column', array( $this, 'column_data' ), 10, 2 );
		add_action( 'manage_edit-sunshine-order_sortable_columns', array( $this, 'sortable_columns' ) );
		add_action( 'pre_get_posts', array( $this, 'sortable_query' ) );

		// Invoice
		add_action( 'admin_init', array( $this, 'invoice' ) );

		// Order meta boxes
		add_action( 'add_meta_boxes', array( $this, 'meta_boxes' ), 9999 );

		/* Order edit tabs */
		add_action( 'sunshine_admin_order_tab_items', array( $this, 'items_tab' ) );
		add_action( 'sunshine_admin_order_tab_images', array( $this, 'images_tab' ) );
		add_action( 'sunshine_admin_order_tab_comments', array( $this, 'comments_tab' ) );
		add_action( 'sunshine_admin_order_tab_notes', array( $this, 'notes_tab' ) );
		add_action( 'sunshine_admin_order_tab_log', array( $this, 'log_tab' ) );
		add_action( 'sunshine_admin_order_tab_refunds', array( $this, 'refunds_tab' ) );
		add_action( 'load-post.php', array( $this, 'check_refunds' ) );

		// Save order
		add_action( 'save_post', array( $this, 'save_post' ) );
		add_action( 'wp_ajax_sunshine_order_save_notes', array( $this, 'save_notes' ) );
		add_action( 'wp_ajax_sunshine_order_add_comment', array( $this, 'add_comment' ) );

		// Order actions
		add_action( 'admin_init', array( $this, 'process_order_action' ) );
		add_action( 'sunshine_order_process_action_resend_order_email', array( $this, 'resend_order_email' ) );

		// Change customer stats when orders are trashed/changed
		add_action( 'trashed_post', array( $this, 'trash' ) );
		add_action( 'untrashed_post', array( $this, 'untrash' ) );

		// Fix order items
		add_action( 'admin_init', array( $this, 'fix_order_items' ) );

	}

	function order_search_join( $join, $query ) {
		global $pagenow, $wpdb;
		if ( is_admin() && $pagenow == 'edit.php' && ! empty( $_GET['post_type'] ) && $_GET['post_type'] == 'sunshine-order' && ! empty( $_GET['s'] ) && isset( $query->query_vars['post_type'] ) && $query->query_vars['post_type'] == 'sunshine-order' ) {
			$join .= ' LEFT JOIN ' . $wpdb->postmeta . ' AS sunshine_order_meta ON ' . $wpdb->posts . '.ID = sunshine_order_meta.post_id ';
			$join .= ' LEFT JOIN ' . $wpdb->prefix . 'sunshine_order_items AS sunshine_order_items ON ' . $wpdb->posts . '.ID = sunshine_order_items.order_id ';
			$join .= ' LEFT JOIN ' . $wpdb->prefix . 'sunshine_order_itemmeta AS sunshine_order_itemmeta ON sunshine_order_items.order_item_id = sunshine_order_itemmeta.order_item_id ';
		}
		return $join;
	}

	function order_search_where( $where, $query ) {
		global $pagenow, $wpdb;
		if ( is_admin() && $pagenow == 'edit.php' && ! empty( $_GET['post_type'] ) && $_GET['post_type'] == 'sunshine-order' && ! empty( $_GET['s'] ) && isset( $query->query_vars['post_type'] ) && $query->query_vars['post_type'] == 'sunshine-order' ) {
			$where = preg_replace(
				'/\(\s*' . $wpdb->posts . ".post_title\s+LIKE\s*(\'[^\']+\')\s*\)/",
				'(' . $wpdb->posts . '.post_title LIKE $1) OR (sunshine_order_meta.meta_value LIKE $1) OR (sunshine_order_itemmeta.meta_value LIKE $1)',
				$where
			);
		}
		return $where;
	}

	function order_search_distinct( $distinct, $query ) {
		global $pagenow;

		if ( is_admin() && 'edit.php' === $pagenow && $query->is_search() && isset( $query->query_vars['post_type'] ) && $query->query_vars['post_type'] === 'sunshine-order' ) {
			$distinct = 'DISTINCT';
		}

		return $distinct;
	}


	function views_edit( $views ) {

		$views = array(); // Reset to stop other plugins from adding here

		$counts = wp_count_posts( 'sunshine-order' );

		// Leave out what the All list leaves out, like the trash.
		$all_count = array_sum( (array) $counts );
		foreach ( get_post_stati( array( 'show_in_admin_all_list' => false ) ) as $post_status ) {
			$all_count -= $counts->$post_status;
		}

		$class        = ( ! isset( $_GET['sunshine-order-status'] ) ) ? 'current' : '';
		$views['all'] = '<a class="' . esc_attr( $class ) . '" href="?post_type=sunshine-order">' . __( 'All', 'sunshine-photo-cart' ) . ' <span class="count">(' . esc_html( $all_count ) . ')</span></a>';

		$statuses = sunshine_get_order_statuses( 'object' );
		foreach ( $statuses as $status ) {
			$class                       = ( isset( $_GET['sunshine-order-status'] ) && $_GET['sunshine-order-status'] == $status->get_key() ) ? 'current' : '';
			$views[ $status->get_key() ] = '<a class="' . esc_attr( $class ) . '" href="?post_type=sunshine-order&amp;sunshine-order-status=' . esc_attr( $status->get_key() ) . '">' . esc_html( $status->get_name() ) . ' <span class="count">(' . esc_html( $status->get_count() ) . ')</span></a>';
		}

		if ( $counts->trash > 0 ) {
			$views['trash'] = '<a class="' . esc_attr( $class ) . '" href="?post_type=sunshine-order&post_status=trash">' . __( 'Trash', 'sunshine-photo-cart' ) . ' <span class="count">(' . esc_html( $counts->trash ) . ')</span></a>';
		}

		return $views;

	}

	function filter_by_customer() {
		if ( isset( $_GET['post_type'] ) && post_type_exists( $_GET['post_type'] ) && in_array( strtolower( $_GET['post_type'] ), array( 'sunshine-order' ) ) ) {
			$mode                    = ( isset( $_GET['mode'] ) ) ? sanitize_text_field( $_GET['mode'] ) : '';
			$selected_payment_method = ( isset( $_GET['payment_method'] ) ) ? sanitize_text_field( $_GET['payment_method'] ) : '';
			?>
			<select name="mode">
				<option value="" <?php selected( $mode, '' ); ?>><?php esc_html_e( 'All modes', 'sunshine-photo-cart' ); ?></option>
				<option value="live" <?php selected( $mode, 'live' ); ?>><?php esc_html_e( 'Live', 'sunshine-photo-cart' ); ?></option>
				<option value="test" <?php selected( $mode, 'test' ); ?>><?php esc_html_e( 'Test', 'sunshine-photo-cart' ); ?></option>
			</select>
			<select name="payment_method">
				<option value="" <?php selected( $mode, '' ); ?>><?php esc_html_e( 'All payment methods', 'sunshine-photo-cart' ); ?></option>
				<?php
				$payment_methods = sunshine_get_payment_methods();
				if ( ! empty( $payment_methods ) ) {
					foreach ( $payment_methods as $payment_method ) {
						echo '<option value="' . esc_attr( $payment_method->get_id() ) . '" ' . selected( $selected_payment_method, $payment_method->get_id(), false ) . '>' . esc_html( $payment_method->get_name() ) . '</option>';
					}
				}
				?>
			</select>

			<select name="customer">
				<option value="" selected="selected"></option>
			</select>
			<script>
			jQuery( 'select[name="customer"]' ).select2({
				width: 200,
				minimumInputLength: 3,
				placeholder: '<?php echo esc_js( __( 'Filter by customer', 'sunshine-photo-cart' ) ); ?>',
				  ajax: {
					url: ajaxurl,
					delay: 1000,
					data: function( params ) {
						return {
							search: params.term,
							action: 'sunshine_customer_search',
							security: '<?php echo esc_js( wp_create_nonce( 'sunshine_admin_search' ) ); ?>'
						};
					},
					cache: true
				  }
			});
			</script>

			<select name="gallery">
				<option value="" selected="selected"></option>
			</select>
			<script>
			jQuery( 'select[name="gallery"]' ).select2({
				width: 200,
				minimumInputLength: 3,
				placeholder: '<?php echo esc_js( __( 'Filter by gallery', 'sunshine-photo-cart' ) ); ?>',
				  ajax: {
					url: ajaxurl,
					delay: 1000,
					data: function( params ) {
						return {
							search: params.term,
							action: 'sunshine_gallery_search',
							security: '<?php echo esc_js( wp_create_nonce( 'sunshine_admin_search' ) ); ?>'
						};
					},
					cache: true
				  }
			});
			</script>
			<?php
		}

	}

	function customer_search() {
		check_ajax_referer( 'sunshine_admin_search', 'security' );
		if ( ! current_user_can( 'edit_sunshine_orders' ) ) {
			wp_send_json_error();
		}
		$data = array();
		if ( isset( $_GET['search'] ) ) {
			$customers = get_users(
				array(
					'search'         => '*' . sanitize_text_field( $_GET['search'] ) . '*',
					'search_columns' => array( 'user_login', 'user_email', 'first_name', 'last_name' ),
				)
			);
			if ( ! empty( $customers ) ) {
				foreach ( $customers as $customer ) {
					$customer = new SPC_Customer( $customer );
					$data[]   = array(
						'id'   => $customer->get_id(),
						'text' => $customer->get_name(),
					);
				}
			}
		}
		return wp_send_json( array( 'results' => $data ) );
	}

	function gallery_search() {
		check_ajax_referer( 'sunshine_admin_search', 'security' );
		if ( ! current_user_can( 'edit_sunshine_galleries' ) ) {
			wp_send_json_error();
		}
		$data = array();
		if ( isset( $_GET['search'] ) ) {
			$galleries = get_posts(
				array(
					'post_type'      => 'sunshine-gallery',
					'post_status'    => 'publish',
					's'              => sanitize_text_field( $_GET['search'] ),
					'posts_per_page' => 50,
				)
			);
			if ( ! empty( $galleries ) ) {
				foreach ( $galleries as $gallery_post ) {
					$gallery = new SPC_Gallery( $gallery_post );
					$text    = $gallery->get_name();
					// Add parent gallery hierarchy if exists
					if ( $gallery->get_parent_gallery_id() > 0 ) {
						$text = $gallery->get_ancestors_formatted( false );
					}
					$data[] = array(
						'id'   => $gallery->get_id(),
						'text' => $text,
					);
				}
			}
		}
		return wp_send_json( array( 'results' => $data ) );
	}

	function parse_query( $query ) {
		global $pagenow;
		if ( is_admin() && $query->is_main_query() && $pagenow == 'edit.php' && isset( $query->query_vars['post_type'] ) && $query->query_vars['post_type'] == 'sunshine-order' ) {
			if ( ! empty( $_GET['customer'] ) ) {
				$meta_query[] = array(
					'key'   => 'customer_id',
					'value' => intval( $_GET['customer'] ),
					'type'  => 'NUMERIC',
				);
			}
			if ( ! empty( $_GET['mode'] ) ) {
				$meta_query[] = array(
					'key'   => 'mode',
					'value' => sanitize_text_field( $_GET['mode'] ),
				);
			}
			if ( ! empty( $_GET['payment_method'] ) ) {
				$meta_query[] = array(
					'key'   => 'payment_method',
					'value' => sanitize_text_field( $_GET['payment_method'] ),
				);
			}
			if ( ! empty( $meta_query ) ) {
				$meta_query['relation'] = 'AND';
				$query->set( 'meta_query', $meta_query );
			}
		}
		return $query;
	}

	function gallery_filter_join( $join, $query ) {
		global $pagenow, $wpdb;
		static $gallery_join_applied = false;

		// Prevent multiple executions per request.
		if ( $gallery_join_applied ) {
			return $join;
		}

		// Only apply to the main query for the list table.
		if ( ! isset( $query->query_vars['post_type'] ) || $query->query_vars['post_type'] != 'sunshine-order' ) {
			return $join;
		}

		if ( is_admin() && $pagenow == 'edit.php' && ! empty( $_GET['post_type'] ) && $_GET['post_type'] == 'sunshine-order' && ! empty( $_GET['gallery'] ) ) {
			$join                .= ' INNER JOIN ' . $wpdb->prefix . 'sunshine_order_items AS gallery_filter_items ON ' . $wpdb->posts . '.ID = gallery_filter_items.order_id ';
			$gallery_join_applied = true;
		}
		return $join;
	}

	function gallery_filter_where( $where, $query ) {
		global $pagenow, $wpdb;
		static $gallery_filter_applied = false;

		// Prevent multiple executions per request.
		if ( $gallery_filter_applied ) {
			return $where;
		}

		// Only apply to the main query for the list table.
		if ( ! isset( $query->query_vars['post_type'] ) || $query->query_vars['post_type'] != 'sunshine-order' ) {
			return $where;
		}

		if ( is_admin() && $pagenow == 'edit.php' && ! empty( $_GET['post_type'] ) && $_GET['post_type'] == 'sunshine-order' && ! empty( $_GET['gallery'] ) ) {
			$gallery_id = intval( $_GET['gallery'] );

			$gallery_ids   = (array) sunshine_get_gallery_descendant_ids( $gallery_id, 'any' );
			$gallery_ids[] = $gallery_id;

			// Use IN clause to match any of the gallery IDs.
			$gallery_ids            = array_unique( array_map( 'absint', $gallery_ids ) );
			$where                 .= ' AND gallery_filter_items.gallery_id IN (' . implode( ',', $gallery_ids ) . ')';
			$gallery_filter_applied = true;
		}
		return $where;
	}

	function gallery_filter_distinct( $distinct, $query ) {
		global $pagenow;

		// Only apply to the main query for the list table.
		if ( ! isset( $query->query_vars['post_type'] ) || $query->query_vars['post_type'] != 'sunshine-order' ) {
			return $distinct;
		}

		if ( is_admin() && 'edit.php' === $pagenow && ! empty( $_GET['post_type'] ) && $_GET['post_type'] === 'sunshine-order' && ! empty( $_GET['gallery'] ) ) {
			$distinct = 'DISTINCT';
		}

		return $distinct;
	}


	function bulk_actions( $actions ) {

		unset( $actions['edit'] );

		$actions['sunshine_order_view_items'] = __( 'View packing list', 'sunshine-photo-cart' );

		$statuses = sunshine_get_order_statuses( 'object' );
		foreach ( $statuses as $status ) {
			/* translators: %s is the status name */
			$actions[ 'sunshine_order_status_' . $status->get_key() ] = sprintf( __( 'Change status to: %s', 'sunshine-photo-cart' ), $status->get_name() );
		}

		if ( SPC()->get_option( 'privacy_allow_bulk_remove' ) ) {
			$actions['sunshine_order_remove_personal_data'] = __( 'Remove personal data', 'sunshine-photo-cart' );
		}

		return $actions;

	}

	function handle_bulk_actions( $redirect_to, $action, $ids ) {
		$changed = 0;
		if ( false !== strpos( $action, 'sunshine_order_status_' ) ) {
			$new_status = str_replace( 'sunshine_order_status_', '', $action );
			foreach ( $ids as $order_id ) {
				$order = new SPC_Order( $order_id );
				$old_status = $order->get_status();
				$order->set_status( $new_status, '', true );
				sunshine_order_finish_if_paid( $order, $old_status );
				do_action( 'sunshine_admin_order_status_update', $order );
				$changed++;
			}
		} elseif ( $action == 'sunshine_order_view_items' ) {

			// Get template
			// A copy in the theme comes first: the child theme's, then the parent's.
			$template_path = locate_template( 'sunshine/templates/admin/order-items.php' );
			if ( ! $template_path ) {
				$template_path = SUNSHINE_PHOTO_CART_PATH . 'templates/admin/order-items.php';
			}

			ob_start();
				include $template_path;
				$output = ob_get_contents();
			ob_end_clean();

			// Everything in the template file is escaped, so we can safely ignore the output not escaped warning.
			echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

			exit();
		} elseif ( $action == 'sunshine_order_remove_personal_data' ) {
			foreach ( $ids as $order_id ) {
				SPC_Privacy::anonymize_order( intval( $order_id ) );
				$changed++;
			}
		}

		$redirect_to = add_query_arg(
			array(
				'post_type'   => 'sunshine-order',
				'bulk_action' => $action,
				'changed'     => $changed,
				'ids'         => join( ',', $ids ),
			),
			$redirect_to
		);

		return esc_url_raw( $redirect_to );

	}


	function column_headers( $columns ) {
		$columns                   = array(); // Reset so we can defeat all the other plugins trying to add stuff here that we don't want
		$columns['cb']             = __( 'Select All', 'sunshine-photo-cart' );
		$columns['title']          = __( 'Order', 'sunshine-photo-cart' );
		$columns['order_date']     = __( 'Date', 'sunshine-photo-cart' );
		$columns['customer']       = __( 'Customer', 'sunshine-photo-cart' );
		$columns['status']         = __( 'Status', 'sunshine-photo-cart' );
		$columns['payment_method'] = __( 'Payment Method', 'sunshine-photo-cart' );
		$columns['total']          = __( 'Order Total', 'sunshine-photo-cart' );
		$columns['galleries']      = __( 'Galleries', 'sunshine-photo-cart' );
		$columns['invoice']        = __( 'Invoice', 'sunshine-photo-cart' );
		return $columns;
	}

	function column_data( $column, $post_id ) {
		$order = new SPC_Order( $post_id );
		switch ( $column ) {
			case 'order_date':
				echo esc_html( $order->get_date() );
				break;
			case 'customer':
				if ( get_post_meta( $post_id, '_sunshine_personal_data_removed', true ) ) {
					echo '<em>' . esc_html__( 'Personal data removed', 'sunshine-photo-cart' ) . '</em>';
				} elseif ( $order->get_customer_id() ) {
					echo '<a href="' . esc_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers&customer=' . esc_attr( $order->get_customer_id() ) ) ) . '">' . esc_html( $order->get_customer_name() ) . '</a>';
				} else {
					echo esc_html( $order->get_customer_name() );
				}
				break;
			case 'status':
				echo '<span class="sunshine-order-status-' . esc_attr( $order->get_status() ) . '">' . esc_html( $order->get_status_name() ) . '</span>';
				if ( $order->get_mode() == 'test' ) {
					echo '<span class="sunshine-order-status-test">' . esc_html__( 'Test', 'sunshine-photo-cart' ) . '</span>';
				}
				break;
			case 'payment_method':
				echo esc_html( $order->get_payment_method_name() );
				break;
			case 'total':
				echo wp_kses_post( $order->get_total_formatted() );
				break;
			case 'galleries':
				$galleries = array();
				foreach ( $order->get_cart() as $order_item ) {
					if ( ! empty( $order_item->get_gallery_id() ) ) {
						$gallery                         = $order_item->get_gallery();
						$galleries[ $gallery->get_id() ] = '<a href="' . esc_url( admin_url( 'post.php?action=edit&post=' . esc_attr( $gallery->get_id() ) ) ) . '" title="' . esc_attr( $gallery->get_ancestors_formatted( false ) ) . '" class="sunshine-tooltip">' . esc_html( $gallery->get_name() ) . '</a>';
					}
				}
				echo wp_kses_post( join( '<br />', $galleries ) );
				break;
			case 'invoice':
				echo '<a href="' . esc_url( admin_url( 'post.php?sunshine_invoice=1&post=' . esc_attr( $post_id ) ) ) . '" class="invoice">' . esc_html__( 'View invoice', 'sunshine-photo-cart' ) . '</a>';
				break;
		}
	}

	function sortable_columns( $columns ) {
		$columns['order_date']     = 'date';
		$columns['total']          = 'total';
		$columns['payment_method'] = 'payment_method';
		unset( $columns['title'] );
		return $columns;
	}

	function sortable_query( $query ) {
		if ( ! is_admin() ) {
			return;
		}

		$orderby = $query->get( 'orderby' );

		if ( 'order_date' == $orderby ) {
			$query->set( 'orderby', 'date' );
		} elseif ( 'total' == $orderby ) {
			$query->set( 'meta_key', 'total' );
			$query->set( 'orderby', 'meta_value_num' );
		} elseif ( 'payment_method' == $orderby ) {
			$query->set( 'meta_key', 'payment_method' );
		}

	}

	function meta_boxes() {
		global $wp_meta_boxes;

		// Remove any other meta box another plugin may have tried to add
		unset( $wp_meta_boxes['sunshine-order'] );

		add_meta_box(
			'sunshine-order-sidebar',
			__( 'Order Actions', 'sunshine-photo-cart' ),
			array( $this, 'order_sidebar' ),
			'sunshine-order',
			'side',
			'core',
		);

		add_meta_box(
			'sunshine-order-data',
			__( 'Order Data', 'sunshine-photo-cart' ),
			array( $this, 'order_data' ),
			'sunshine-order',
			'normal',
			'high',
		);

		do_action( 'sunshine_order_meta_boxes' );

	}

	function order_sidebar() {
		global $post;
		$order         = new SPC_Order( $post );
		$order_actions = $this->get_order_actions();
		?>

		<div id="sunshine-order-buttons">
			<button type="submit" class="button update button-primary" name="save"><?php echo esc_attr__( 'Update', 'sunshine-photo-cart' ); ?></button>
			<?php
			if ( current_user_can( 'delete_post', $post->ID ) ) {
				if ( ! EMPTY_TRASH_DAYS ) {
					$delete_text = __( 'Delete permanently', 'sunshine-photo-cart' );
				} else {
					$delete_text = __( 'Move to Trash', 'sunshine-photo-cart' );
				}
				?>
				<a class="delete" href="<?php echo esc_url( get_delete_post_link( $post->ID ) ); ?>"><?php echo esc_html( $delete_text ); ?></a>
				<?php
			}
			?>
			<a href="<?php echo esc_url( admin_url( 'post.php?sunshine_invoice=1&post=' . esc_attr( $post->ID ) ) ); ?>" class="invoice"><?php esc_html_e( 'View invoice', 'sunshine-photo-cart' ); ?></a>
			<a href="
			<?php
			echo esc_url(
				wp_nonce_url(
					add_query_arg(
						array(
							'post_type' => 'sunshine-order',
							'action'    => 'sunshine_order_view_items',
							'post'      => array( $post->ID ),
						),
						admin_url( 'edit.php' )
					),
					'bulk-posts'
				)
			);
			?>
			" class="view-products" target="_blank"><?php esc_html_e( 'View packing list', 'sunshine-photo-cart' ); ?></a>
			<?php do_action( 'sunshine_admin_order_buttons', $order ); ?>
		</div>

		<div id="sunshine-order-actions">

			<h3><?php esc_html_e( 'Order Actions', 'sunshine-photo-cart' ); ?></h3>

			<?php do_action( 'sunshine_order_actions_start', $order ); ?>

			<select name="sunshine_order_action">
				<option value=""><?php esc_html_e( 'Choose an action...', 'sunshine-photo-cart' ); ?></option>
				<?php foreach ( $order_actions as $action => $title ) { ?>
					<option value="<?php echo esc_attr( $action ); ?>"><?php echo esc_html( $title ); ?></option>
				<?php } ?>
			</select>
			<?php wp_nonce_field( 'sunshine_order_action_' . $post->ID, 'sunshine_order_action_nonce' ); ?>
			<?php do_action( 'sunshine_order_actions_options', $order ); ?>
			<button class="button"><span><?php esc_html_e( 'Apply', 'sunshine-photo-cart' ); ?></span></button>

			<?php do_action( 'sunshine_order_actions_end', $order ); ?>

		</div>

		<?php
	}

	/**
	 * Tracking fields for an order that ships, or one that already has tracking. Leaving every
	 * field of a package empty removes it.
	 *
	 * @param SPC_Order $order The order.
	 */
	public function tracking_fields( $order ) {
		$tracking = $order->get_tracking();
		if ( empty( $tracking ) && ( $order->is_pickup_order() || ! $order->has_shipping_address() ) ) {
			return;
		}
		$rows = empty( $tracking ) ? array( array() ) : $tracking; // An empty one to fill in at first.
		?>
		<div id="sunshine-order-tracking">
			<h3><?php esc_html_e( 'Tracking', 'sunshine-photo-cart' ); ?></h3>
			<div id="sunshine-order-tracking-view">
				<?php foreach ( $tracking as $package ) { ?>
					<p>
						<?php
						echo esc_html( isset( $package['carrier'] ) ? $package['carrier'] : '' ) . ' ';
						$number = isset( $package['tracking_number'] ) ? $package['tracking_number'] : '';
						$url    = sunshine_get_tracking_url( $package );
						if ( $url ) {
							echo '<a href="' . esc_url( $url ) . '" target="_blank">' . esc_html( '' !== $number ? $number : __( 'Track package', 'sunshine-photo-cart' ) ) . '</a>';
						} else {
							echo esc_html( $number );
						}
						?>
					</p>
				<?php } ?>
				<p><a href="#" id="sunshine-order-tracking-edit-link"><?php echo empty( $tracking ) ? esc_html__( 'Add tracking', 'sunshine-photo-cart' ) : esc_html__( 'Edit', 'sunshine-photo-cart' ); ?></a></p>
			</div>
			<div id="sunshine-order-tracking-edit" style="display:none;">
			<input type="hidden" name="sunshine_tracking_count" value="<?php echo esc_attr( count( $tracking ) ); ?>" />
			<?php
			foreach ( $rows as $index => $package ) {
				$carrier = isset( $package['carrier'] ) ? $package['carrier'] : '';
				$known   = sunshine_get_tracking_carrier( $carrier );
				$choice  = $known ? $known : ( '' === $carrier ? '' : 'other' );
				?>
				<div class="sunshine-order-tracking-package">
					<input type="hidden" name="sunshine_tracking[<?php echo esc_attr( $index ); ?>][key]" value="<?php echo esc_attr( isset( $tracking[ $index ] ) ? $index : '' ); ?>" />
					<label><?php esc_html_e( 'Carrier', 'sunshine-photo-cart' ); ?>
						<select name="sunshine_tracking[<?php echo esc_attr( $index ); ?>][carrier]" class="sunshine-order-tracking-carrier">
							<option value=""></option>
							<?php foreach ( array_keys( sunshine_get_tracking_carriers() ) as $name ) { ?>
								<option value="<?php echo esc_attr( $name ); ?>" <?php selected( $choice, $name ); ?>><?php echo esc_html( $name ); ?></option>
							<?php } ?>
							<option value="other" <?php selected( $choice, 'other' ); ?>><?php esc_html_e( 'Other', 'sunshine-photo-cart' ); ?></option>
						</select>
					</label>
					<label><?php esc_html_e( 'Tracking number', 'sunshine-photo-cart' ); ?>
						<input type="text" name="sunshine_tracking[<?php echo esc_attr( $index ); ?>][tracking_number]" value="<?php echo esc_attr( isset( $package['tracking_number'] ) ? $package['tracking_number'] : '' ); ?>" />
					</label>
					<div class="sunshine-order-tracking-other" <?php echo ( 'other' === $choice ) ? '' : 'style="display:none;"'; ?>>
						<label><?php esc_html_e( 'Carrier name', 'sunshine-photo-cart' ); ?>
							<input type="text" name="sunshine_tracking[<?php echo esc_attr( $index ); ?>][carrier_other]" value="<?php echo esc_attr( 'other' === $choice ? $carrier : '' ); ?>" />
						</label>
						<label><?php esc_html_e( 'Tracking link', 'sunshine-photo-cart' ); ?>
							<input type="url" name="sunshine_tracking[<?php echo esc_attr( $index ); ?>][tracking_url]" value="<?php echo esc_attr( isset( $package['tracking_url'] ) ? $package['tracking_url'] : '' ); ?>" />
						</label>
					</div>
				</div>
			<?php } ?>
			<p><a href="#" id="sunshine-order-tracking-add"><?php esc_html_e( 'Add another package', 'sunshine-photo-cart' ); ?></a></p>
			</div>
			<script>
				jQuery( '#sunshine-order-tracking-edit-link' ).on( 'click', function() {
					jQuery( '#sunshine-order-tracking-view' ).hide();
					jQuery( '#sunshine-order-tracking-edit' ).show();
					return false;
				});
				jQuery( '#sunshine-order-tracking' ).on( 'change', '.sunshine-order-tracking-carrier', function() {
					jQuery( this ).closest( '.sunshine-order-tracking-package' ).find( '.sunshine-order-tracking-other' ).toggle( 'other' === this.value );
				});
				jQuery( '#sunshine-order-tracking-add' ).on( 'click', function() {
					var packages = jQuery( '#sunshine-order-tracking .sunshine-order-tracking-package' );
					var row = packages.last().clone();
					var index = packages.length;
					row.find( 'input, select' ).each( function() {
						this.name = this.name.replace( /\[\d+\]/, '[' + index + ']' );
						jQuery( this ).val( '' );
					});
					row.find( '.sunshine-order-tracking-other' ).hide();
					packages.last().after( row );
					return false;
				});
			</script>
		</div>
		<?php
	}

	/**
	 * Save the tracking fields. A package a print lab added after the screen was opened is kept.
	 *
	 * @param SPC_Order $order The order.
	 */
	private function save_tracking( $order ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- save_post() checks the nonce first.
		if ( ! isset( $_POST['sunshine_tracking_count'] ) || empty( $_POST['sunshine_tracking'] ) || ! is_array( $_POST['sunshine_tracking'] ) ) {
			return;
		}

		$saved    = $order->get_tracking();
		$packages = array();
		foreach ( wp_unslash( $_POST['sunshine_tracking'] ) as $row ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each field is sanitized below.
			$carrier = isset( $row['carrier'] ) ? sanitize_text_field( $row['carrier'] ) : '';
			$other   = ( 'other' === $carrier );
			$package = array(
				'carrier'         => $other ? ( isset( $row['carrier_other'] ) ? sanitize_text_field( $row['carrier_other'] ) : '' ) : $carrier,
				'tracking_number' => isset( $row['tracking_number'] ) ? sanitize_text_field( $row['tracking_number'] ) : '',
				'tracking_url'    => ( $other && isset( $row['tracking_url'] ) ) ? esc_url_raw( trim( $row['tracking_url'] ) ) : '',
			);
			if ( '' === implode( '', $package ) ) {
				continue;
			}
			$key = ( isset( $row['key'] ) && '' !== $row['key'] ) ? intval( $row['key'] ) : -1;
			if ( isset( $saved[ $key ] ) ) {
				// A carrier from the list gets its link built from the number. A link a lab saved
				// stays only while the carrier and number are the ones it was saved with.
				if ( ! $other && isset( $saved[ $key ]['tracking_number'], $saved[ $key ]['carrier'] ) && $saved[ $key ]['tracking_number'] === $package['tracking_number'] && sunshine_get_tracking_carrier( $saved[ $key ]['carrier'] ) === $carrier ) {
					$package['carrier']      = $saved[ $key ]['carrier'];
					$package['tracking_url'] = isset( $saved[ $key ]['tracking_url'] ) ? $saved[ $key ]['tracking_url'] : '';
				}
				// Keep what a lab saved that isn't on the screen, like the ship date.
				$package = array_merge( $saved[ $key ], $package );
			}
			$packages[] = $package;
		}
		$packages = array_merge( $packages, array_slice( $saved, intval( $_POST['sunshine_tracking_count'] ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $packages !== $saved ) {
			$order->set_tracking( $packages );
			$order->add_log( __( 'Tracking updated', 'sunshine-photo-cart' ) );
		}
	}

	function get_order_actions() {
		global $post;
		$post_id = '';
		if ( ! empty( $_POST['post_ID'] ) ) {
			$post_id = intval( $_POST['post_ID'] );
		} elseif ( ! empty( $_GET['post'] ) ) {
			$post_id = intval( $_GET['post'] );
		} elseif ( ! empty( $post_id ) ) {
			$post_id = $post->ID;
		}
		$actions = array(
			'resend_order_email' => __( 'Resend order email to customer', 'sunshine-photo-cart' ),
		);
		return apply_filters( 'sunshine_order_actions', $actions, $post_id );
	}

	function order_data() {
		global $post;
		$order = new SPC_Order( $post );
		?>
		<?php
		if ( $order->get_mode() == 'test' ) {
			?>
		<div id="sunshine-order-test"><?php esc_html_e( 'Test Order', 'sunshine-photo-cart' ); ?></div>
	<?php } ?>
		<?php /* translators: %1$s is the order name, %2$s is the total amount formatted as price */ ?>
	<h2><?php echo sprintf( esc_html__( '%1$s &mdash; %2$s', 'sunshine-photo-cart' ), esc_html( $order->get_name() ), wp_kses_post( $order->get_total_formatted() ) ); ?></h2>
		<ul id="sunshine-order-basics">
			<li id="sunshine-order-date">
				<span><?php esc_html_e( 'Date', 'sunshine-photo-cart' ); ?></span>
				<?php echo esc_html( $order->get_date() ); ?>
			</li>
			<li id="sunshine-order-payment-method">
				<span><?php esc_html_e( 'Payment Method', 'sunshine-photo-cart' ); ?></span>
				<?php
					$payment_method = SPC()->payment_methods->get_payment_method_by_id( $order->get_payment_method() );
				if ( $payment_method ) {
					$transaction_url = $payment_method->get_transaction_url( $order );
					if ( $transaction_url ) {
						echo '<a href="' . esc_url( $transaction_url ) . '" target="_blank">' . esc_html( $payment_method->get_name() ) . '</a>';
					} else {
						echo esc_html( $payment_method->get_name() );
					}
				}
				?>
			</li>
			<li id="sunshine-order-shipping">
				<span><?php esc_html_e( 'Delivery/Shipping Method', 'sunshine-photo-cart' ); ?></span>
				<?php echo esc_html( $order->get_delivery_method_name() ); ?>
				<?php if ( $order->get_shipping_method_name() ) { ?>
					(<?php echo esc_html( $order->get_shipping_method_name() ); ?>)
				<?php } ?>
			</li>
		</ul>
		<div id="sunshine-order-addresses">
			<div id="sunshine-order-general">
				<h3><?php esc_html_e( 'Customer', 'sunshine-photo-cart' ); ?></h3>
				<?php if ( get_post_meta( $order->get_id(), '_sunshine_personal_data_removed', true ) ) { ?>
					<p><em><?php esc_html_e( 'Personal data removed', 'sunshine-photo-cart' ); ?></em></p>
				<?php } else { ?>
				<p>
					<?php if ( $order->get_customer_id() ) { ?>
						<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers&customer=' . esc_attr( $order->get_customer_id() ) ) ); ?>"><?php echo esc_html( $order->get_customer_name() ); ?></a>
						<?php
					} else {
						echo esc_html( $order->get_customer_name() );
					}
					?>
					<br />
					<a href="mailto:<?php echo esc_attr( $order->get_email() ); ?>"><?php echo esc_html( $order->get_email() ); ?></a>
					<?php
					if ( $order->get_phone() ) {
						echo '<br />' . esc_html( $order->get_phone() );
					}
					?>
				</p>
				<?php } ?>
				<h3><?php esc_html_e( 'Order Status', 'sunshine-photo-cart' ); ?></h3>
				<p>
					<select id="order-status" name="order_status">
						<?php
						$current_order_status = $order->get_status();
						$order_statuses       = sunshine_get_order_statuses( 'object' );
						foreach ( $order_statuses as $order_status ) {
							echo '<option value="' . esc_attr( $order_status->get_key() ) . '" ' . selected( $current_order_status, $order_status->get_key(), false ) . '>' . esc_html( $order_status->get_name() ) . '</option>';
						}
						?>
					</select>
				</p>
				<p id="order-status-change-notify" style="display: none;"><label><input type="checkbox" name="order_status_change_notify" value="yes" /> <?php esc_html_e( 'Notify customer of status change', 'sunshine-photo-cart' ); ?></label></p>
				<script>
					jQuery( 'select[name="order_status"]' ).on( 'change', function() {
						if ( jQuery('select[name="order_status"]').val() != '<?php echo esc_js( $current_order_status ); ?>' ) {
							jQuery( '#order-status-change-notify' ).show();
						} else {
							jQuery( '#order-status-change-notify' ).hide();
						}
					});
				</script>
				<?php do_action( 'sunshine_admin_after_order_general', $order ); ?>
			</div>
			<div id="sunshine-order-shipping">
				<h3><?php esc_html_e( 'Shipping', 'sunshine-photo-cart' ); ?></h3>
				<?php if ( get_post_meta( $order->get_id(), '_sunshine_personal_data_removed', true ) ) { ?>
					<p><em><?php esc_html_e( 'Personal data removed', 'sunshine-photo-cart' ); ?></em></p>
				<?php } elseif ( $order->has_shipping_address() ) { ?>
					<p><?php echo wp_kses_post( $order->get_shipping_address_formatted() ); ?></p>
				<?php } else { ?>
					<p><?php esc_html_e( 'No shipping address collected for this order', 'sunshine-photo-cart' ); ?>
				<?php } ?>
				<?php $this->tracking_fields( $order ); ?>
				<?php do_action( 'sunshine_admin_after_order_shipping', $order ); ?>
			</div>
			<div id="sunshine-order-billing">
				<h3><?php esc_html_e( 'Billing', 'sunshine-photo-cart' ); ?></h3>
				<?php if ( get_post_meta( $order->get_id(), '_sunshine_personal_data_removed', true ) ) { ?>
					<p><em><?php esc_html_e( 'Personal data removed', 'sunshine-photo-cart' ); ?></em></p>
				<?php } elseif ( $order->has_billing_address() ) { ?>
					<p><?php echo wp_kses_post( $order->get_billing_address_formatted() ); ?></p>
				<?php } else { ?>
					<p><?php esc_html_e( 'No billing address collected for this order', 'sunshine-photo-cart' ); ?>
				<?php } ?>

				<?php do_action( 'sunshine_admin_after_order_billing', $order ); ?>
			</div>

			<?php if ( $order->get_customer_notes() ) { ?>
				<div id="sunshine-order-notes">
					<h3><?php esc_html_e( 'Customer Notes', 'sunshine-photo-cart' ); ?></h3>
					<?php echo esc_html( $order->get_customer_notes() ); ?>
				</div>
			<?php } ?>

		</div>

		<?php
		$tabs = array(
			'items'    => esc_html__( 'Items', 'sunshine-photo-cart' ),
			'images'   => esc_html__( 'Images', 'sunshine-photo-cart' ),
			'comments' => esc_html__( 'Comments', 'sunshine-photo-cart' ),
			'notes'    => esc_html__( 'Notes', 'sunshine-photo-cart' ),
			'log'      => esc_html__( 'Log', 'sunshine-photo-cart' ),
		);
		if ( $order->has_refunds() ) {
			$tabs['refunds'] = esc_html__( 'Refunds', 'sunshine-photo-cart' );
		}
		$admin_order_tabs = apply_filters( 'sunshine_admin_order_tabs', $tabs, $order );

		echo '<nav class="nav-tab-wrapper" id="sunshine-admin-order-tabs">';
		$i = 1;
		foreach ( $admin_order_tabs as $key => $label ) {
			echo '<a class="nav-tab ' . ( ( $i == 1 ) ? 'nav-tab-active' : '' ) . '" id="sunshine-admin-order-tab-' . esc_attr( $key ) . '" data-tab="' . esc_attr( $key ) . '" title="' . esc_attr( $label ) . '" href="#' . esc_attr( $key ) . '">' . esc_html( $label ) . '</a>';
			$i++;
		}
		echo '</nav>';
		?>
		<script>
			jQuery( '#sunshine-admin-order-tabs a' ).on( 'click', function(){
				jQuery( '.sunshine-admin-order-tab-content' ).hide();
				jQuery( '#sunshine-admin-order-tab-content-' + jQuery( this ).data( 'tab' ) ).show();
				jQuery( '#sunshine-admin-order-tabs a' ).removeClass( 'nav-tab-active' );
				jQuery( this ).addClass( 'nav-tab-active' );
				return false;
			});
		</script>
		<?php

		echo '<div id="sunshine-admin-order-tab-content">';
		foreach ( $admin_order_tabs as $key => $label ) {
			echo '<div class="sunshine-admin-order-tab-content" id="sunshine-admin-order-tab-content-' . esc_attr( $key ) . '">';
			do_action( 'sunshine_admin_order_tab_' . $key, $order );
			echo '</div>';
		}
		echo '</div>';

	}

	function items_tab( $order ) {
		$items = $order->get_items();
		if ( empty( $items ) ) {
			return;
		}

		$meta_items = get_post_meta( $order->get_id(), 'cart', true );
		if ( is_array( $meta_items ) && count( $meta_items ) !== count( $items ) ) {
			echo wp_kses_post(
				'<div class="error"><p>' . sprintf(
				/* translators: 1: number of items in meta, 2: number of items in database, 3: URL to fix the order */
					__( 'This order has %1$d items in meta, but %2$d items in the database. <a href="%3$s">Attempt to fix it</a>', 'sunshine-photo-cart' ),
					count( $meta_items ),
					count( $items ),
					esc_url( admin_url( 'post.php?post=' . $order->get_id() . '&action=edit&fix_order_items=' . wp_create_nonce( 'sunshine_fix_order_items' ) ) )
				) . '</p></div>'
			);
		}
		?>

		<table id="sunshine-admin-cart-items">
		<thead>
			<tr>
				<th class="sunshine-cart-image"><?php esc_html_e( 'Image', 'sunshine-photo-cart' ); ?></th>
				<th class="sunshine-cart-image"><?php esc_html_e( 'Image Data', 'sunshine-photo-cart' ); ?></th>
				<th class="sunshine-cart-name"><?php esc_html_e( 'Product', 'sunshine-photo-cart' ); ?></th>
				<th class="sunshine-cart-qty"><?php esc_html_e( 'Qty', 'sunshine-photo-cart' ); ?></th>
				<th class="sunshine-cart-price"><?php esc_html_e( 'Item Price', 'sunshine-photo-cart' ); ?></th>
				<th class="sunshine-cart-total"><?php esc_html_e( 'Item Total', 'sunshine-photo-cart' ); ?></th>
			</tr>
		</thead>
		<tbody>
		<?php foreach ( $items as $item ) { ?>
			<tr class="sunshine-cart-item <?php echo esc_attr( $item->classes() ); ?>" id="sunshine-cart-item-<?php echo esc_attr( $item->get_id() ); ?>">
				<td class="sunshine-cart-item-image" data-label="<?php esc_attr_e( 'Image', 'sunshine-photo-cart' ); ?>">
					<?php
					if ( $item->get_image_id() ) {
						echo '<a href="' . esc_url( admin_url( 'post.php?action=edit&post=' . esc_attr( $item->get_image_id() ) ) ) . '" target="_blank">' . wp_kses_post( $item->get_image_html() ) . '</a>';
					} else {
						echo wp_kses_post( $item->get_image_html() );
					}
					?>
				</td>
				<td class="sunshine-cart-item-image-data" data-label="<?php esc_attr_e( 'Image Data', 'sunshine-photo-cart' ); ?>">
					<?php
					$gallery = $item->get_gallery();
					if ( $gallery ) {
						?>
					<div class="sunshine-cart-item-name-gallery">
						<?php
						if ( $gallery->get_parent_gallery_id() > 0 ) {
							echo wp_kses_post( $gallery->get_ancestors_formatted( true, 'admin' ) );
						} else {
							echo '<a href="' . esc_url( admin_url( 'post.php?action=edit&post=' . esc_attr( $gallery->get_id() ) ) ) . '">' . esc_html( $gallery->get_name() ) . '</a>';
						}
						?>
						<?php // echo $item->get_gallery_name(); ?>
					</div>
					<?php } ?>
					<div class="sunshine-cart-item-name-image"><?php echo wp_kses_post( $item->get_image_name() ); ?></div>
					<div class="sunshine-cart-item-filename"><?php echo wp_kses_post( join( '<br />', $item->get_file_names() ) ); ?></div>
				</td>
				<td class="sunshine-cart-item-name" data-label="<?php esc_attr_e( 'Product', 'sunshine-photo-cart' ); ?>">
					<div class="sunshine-cart-item-name-product"><?php echo wp_kses_post( $item->get_name() ); ?></div>
					<div class="sunshine-cart-item-product-options"><?php echo wp_kses_post( $item->get_options_formatted() ); ?></div>
					<div class="sunshine-cart-item-comments"><?php echo esc_html( $item->get_comments() ); ?></div>
					<div class="sunshine-cart-item-extra"><?php echo wp_kses_post( $item->get_extra() ); ?></div>
				</td>
				<td class="sunshine-cart-item-qty" data-label="<?php esc_attr_e( 'Qty', 'sunshine-photo-cart' ); ?>">
					<?php echo esc_html( $item->get_qty() ); ?>
				</td>
				<td class="sunshine-cart-item-price" data-label="<?php esc_attr_e( 'Price', 'sunshine-photo-cart' ); ?>">
					<?php echo wp_kses_post( $item->get_price_formatted() ); ?>
				</td>
				<td class="sunshine-cart-item-total" data-label="<?php esc_attr_e( 'Total', 'sunshine-photo-cart' ); ?>">
					<?php echo wp_kses_post( $item->get_subtotal_formatted() ); ?>
				</td>
			</tr>
		<?php } ?>
		</tbody>
		</table>

		<table id="sunshine-admin-order-totals">
			<tr class="sunshine-subtotal">
				<th><?php esc_html_e( 'Subtotal', 'sunshine-photo-cart' ); ?></th>
				<td><?php echo wp_kses_post( $order->get_subtotal_formatted() ); ?></td>
			</tr>
		<?php if ( ! empty( $order->get_shipping_method() ) ) { ?>
		<tr class="sunshine-shipping">
			<?php /* translators: %s is the shipping method name */ ?>
			<th><?php echo esc_html( sprintf( __( 'Shipping via %s', 'sunshine-photo-cart' ), $order->get_shipping_method_name() ) ); ?></th>
				<td><?php echo wp_kses_post( $order->get_shipping_formatted() ); ?></td>
			</tr>
			<?php } ?>
			<?php if ( ! empty( $order->get_discount() ) ) { ?>
			<tr class="sunshine-discount">
				<th>
					<?php esc_html_e( 'Discounts', 'sunshine-photo-cart' ); ?><br />
					<span><?php echo wp_kses( join( '<br />', $order->get_discount_names() ), array( 'br' => array() ) ); ?></span>
				</th>
				<td><?php echo wp_kses_post( $order->get_discount_formatted() ); ?></td>
			</tr>
			<?php } ?>
			<?php if ( $order->get_tax() ) { ?>
			<tr class="sunshine-tax">
				<th><?php echo esc_html( $order->get_tax_label() ); ?></th>
				<td><?php echo wp_kses_post( $order->get_tax_formatted() ); ?></td>
			</tr>
			<?php } ?>
			<?php if ( $order->get_fees() ) { ?>
				<?php foreach ( $order->get_fees() as $fee ) { ?>
					<tr class="sunshine--cart--fee">
						<th><?php echo esc_html( $fee['name'] ); ?></th>
						<td><?php echo wp_kses_post( sunshine_price( $fee['amount'] ) ); ?></td>
					</tr>
				<?php } ?>
			<?php } ?>
			<?php if ( $order->get_credits() > 0 ) { ?>
			<tr class="sunshine-credits">
				<th><?php esc_html_e( 'Credits Applied', 'sunshine-photo-cart' ); ?></th>
				<td><?php echo wp_kses_post( $order->get_credits_formatted() ); ?></td>
			</tr>
			<?php } ?>
			<?php if ( $order->get_refunds() ) { ?>
			<tr class="sunshine-refunds">
				<th><?php esc_html_e( 'Refunds', 'sunshine-photo-cart' ); ?></th>
				<td><?php echo wp_kses_post( $order->get_refund_total_formatted() ); ?></td>
			</tr>
			<?php } ?>
			<tr class="sunshine-total">
				<th><?php esc_html_e( 'Order Total', 'sunshine-photo-cart' ); ?></th>
				<td><?php echo wp_kses_post( $order->get_total_formatted() ); ?></td>
			</tr>
			<?php do_action( 'sunshine_admin_order_totals', $order ); ?>
		</table>

		<?php
	}

	public function fix_order_items() {

		if ( ! isset( $_GET['post'] ) || ! isset( $_GET['fix_order_items'] ) || ! wp_verify_nonce( $_GET['fix_order_items'], 'sunshine_fix_order_items' ) ) {
			return;
		}

		if ( 'sunshine-order' !== get_post_type( intval( $_GET['post'] ) ) || ! current_user_can( 'edit_post', intval( $_GET['post'] ) ) ) {
			return;
		}

		$order      = new SPC_Order( intval( $_GET['post'] ) );
		$items      = $order->get_items();
		$meta_items = get_post_meta( $order->get_id(), 'cart', true );
		if ( is_array( $meta_items ) && count( $meta_items ) !== count( $items ) ) {
			// Only put back the lines that are missing. The lines still there hold what was
			// charged, and so does a missing one when the order saved its line totals. Nothing
			// is worked out again from today's prices, tax or discount rules.
			$saved = array();
			foreach ( $items as $saved_item ) {
				$row     = $saved_item->get_item_data();
				$saved[] = array(
					isset( $row['product_id'] ) ? intval( $row['product_id'] ) : 0,
					isset( $row['image_id'] ) ? intval( $row['image_id'] ) : 0,
					isset( $row['qty'] ) ? intval( $row['qty'] ) : 0,
				);
			}
			foreach ( $meta_items as $item ) {
				$line  = array(
					isset( $item['product_id'] ) ? intval( $item['product_id'] ) : 0,
					isset( $item['image_id'] ) ? intval( $item['image_id'] ) : 0,
					isset( $item['qty'] ) ? intval( $item['qty'] ) : 0,
				);
				$found = array_search( $line, $saved, true );
				if ( false !== $found ) {
					unset( $saved[ $found ] );
					continue;
				}
				$order->add_item( $item );
			}
		}
	}

	function images_tab( $order ) {
		$items      = $order->get_items();
		$file_names = array();
		foreach ( $items as $item ) {
			$file_names = array_merge( $file_names, $item->get_file_names() );
		}
		if ( ! empty( $file_names ) ) {
			$file_names = array_unique( $file_names );
			asort( $file_names );
			echo '<input type="text" id="filenames" style="width:70%" value="' . esc_attr( join( ',', $file_names ) ) . '" />';
			echo ' <a id="copy-filenames" class="button">' . esc_html__( 'Copy to clipboard', 'sunshine-photo-cart' ) . '</a><br /><br />';
			esc_html_e( 'Copy and paste the file names above into Lightroom search feature (Library filter) to quickly find and create a new collection to make processing this order easier. Make sure you are using the "Contains" (and not "Contains All") search parameter.', 'sunshine-photo-cart' );
			echo '<script>
				jQuery("#copy-filenames").on( "click", function(){
	var text = jQuery("#filenames").val();
	navigator.clipboard.writeText(text).then(function() {
		jQuery("#copy-filenames").html("Copied!");
	}).catch(function(err) {
		console.error("Failed to copy:", err);
	});
	return false;
});
				</script>';
			echo '<p>';
			echo wp_kses_post( join( '<br />', $file_names ) );
			echo '</p>';
		}
	}

	function comments_tab( $order ) {

		echo '<div id="sunshine--order--comments">';
		$comments = $order->get_comments();
		if ( ! empty( $comments ) ) {
			foreach ( $comments as $comment ) {
				sunshine_get_template( 'order/comment', array( 'comment' => $comment ) );
			}
		}
		echo '</div>';

		?>
		<p><textarea name="comment"></textarea></p>
		<p><label><input type="checkbox" name="notify" value="1" checked="checked" /> <?php esc_html_e( 'Notify customer?', 'sunshine-photo-cart' ); ?></label></p>
		<p><button class="button"><?php esc_html_e( 'Add comment', 'sunshine-photo-cart' ); ?></button></p>
		<script>
		jQuery( document ).ready(function($){
			$( 'body' ).on( 'click', '#sunshine-admin-order-tab-content-comments button', function(e) {

				e.preventDefault();

				$( '#sunshine-admin-order-tab-content-comments' ).addClass( 'sunshine-loading' );

				let comment = $( 'textarea[name="comment"]' ).val();
				let notify = $( 'input[name="notify"]:checked' ).val();
				if ( comment ) {
					$.ajax({
						type: 'POST',
						url: ajaxurl,
						data: {
							action: 'sunshine_order_add_comment',
							comment: comment,
							notify: notify,
							order_id: '<?php echo esc_js( $order->get_id() ); ?>',
							security: '<?php echo esc_js( wp_create_nonce( 'sunshine_order_add_comment' ) ); ?>'
						},
						success: function( result, textStatus, XMLHttpRequest) {
							if ( result.success ) {
								$( 'textarea[name="comment"]' ).val( '' );
								$( '#sunshine--order--comments' ).append( result.data.comment );
							}
						},
						error: function( MLHttpRequest, textStatus, errorThrown ) {
							alert( 'Sorry, there was an error with your request: ' + errorThrown + MLHttpRequest + textStatus ); // TODO: Better error
						},
					}).always(function(){
						$( '#sunshine-admin-order-tab-content-comments' ).removeClass( 'sunshine-loading' );
					});
				}

				return false;

			});
		});
		</script>
		<?php

	}

	function add_comment() {
		global $current_user;

		if ( ! isset( $_POST['order_id'] ) || ! isset( $_POST['security'] ) || ! wp_verify_nonce( $_POST['security'], 'sunshine_order_add_comment' ) ) {
			wp_send_json_error();
			return;
		}

		if ( 'sunshine-order' !== get_post_type( intval( $_POST['order_id'] ) ) || ! current_user_can( 'edit_post', intval( $_POST['order_id'] ) ) ) {
			wp_send_json_error();
			return;
		}

		$args       = array(
			'comment_post_ID'  => intval( $_POST['order_id'] ),
			'comment_approved' => 1,
			'comment_content'  => sanitize_textarea_field( $_POST['comment'] ),
			'user_id'          => $current_user->ID,
		);
		$comment_id = wp_insert_comment( $args );
		$comment    = get_comment( $comment_id );

		// notify customer
		if ( ! empty( $_POST['notify'] ) ) {
			do_action( 'sunshine_order_add_comment', $comment, intval( $_POST['order_id'] ) );
		}

		$comment_html = sunshine_get_template_html( 'order/comment', array( 'comment' => $comment ) );
		wp_send_json_success( array( 'comment' => $comment_html ) );

	}


	function notes_tab( $order ) {
		?>
		<p><?php esc_html_e( 'This is for internal use only and is not visible to your customer', 'sunshine-photo-cart' ); ?></p>
		<p><textarea name="notes" rows="10"><?php echo esc_attr( $order->get_notes() ); ?></textarea></p>
		<p><button class="button"><?php esc_html_e( 'Save notes', 'sunshine-photo-cart' ); ?></button></p>
		<script>
		jQuery( document ).ready(function($){
			$( 'body' ).on( 'click', '#sunshine-admin-order-tab-content-notes button', function(e) {

				e.preventDefault();

				$( '#sunshine-admin-order-tab-content-notes' ).addClass( 'sunshine-loading' );

				$.ajax({
					type: 'POST',
					url: ajaxurl,
					data: {
						action: 'sunshine_order_save_notes',
						notes: $( 'textarea[name="notes"]' ).val(),
						order_id: '<?php echo esc_js( $order->get_id() ); ?>',
						security: '<?php echo esc_js( wp_create_nonce( 'sunshine_order_save_notes' ) ); ?>'
					},
					success: function( result, textStatus, XMLHttpRequest) {
						// TODO: Success message
					},
					error: function( MLHttpRequest, textStatus, errorThrown ) {
						alert( 'Sorry, there was an error with your request: ' + errorThrown + MLHttpRequest + textStatus ); // TODO: Better error
					},
				}).always(function(){
					$( '#sunshine-admin-order-tab-content-notes' ).removeClass( 'sunshine-loading' );
				});

				return false;

			});
		});
		</script>
		<?php
	}

	function save_notes() {

		if ( ! isset( $_POST['order_id'] ) || ! isset( $_POST['security'] ) || ! wp_verify_nonce( $_POST['security'], 'sunshine_order_save_notes' ) ) {
			wp_send_json_error();
			return;
		}

		if ( 'sunshine-order' !== get_post_type( intval( $_POST['order_id'] ) ) || ! current_user_can( 'edit_post', intval( $_POST['order_id'] ) ) ) {
			wp_send_json_error();
			return;
		}

		update_post_meta( intval( $_POST['order_id'] ), 'notes', sanitize_textarea_field( $_POST['notes'] ) );
		wp_send_json_success();

	}

	function log_tab( $order ) {

		$log = $order->get_log();
		if ( ! empty( $log ) ) {
			echo '<ol>';
			foreach ( $log as $entry ) {
				echo '<li><span class="log-date">' . esc_html( date( get_option( 'date_format' ) . ' @ ' . get_option( 'time_format' ), strtotime( $entry->comment_date ) ) ) . '</span> <span class="log-content">' . esc_html( wp_strip_all_tags( $entry->comment_content ) ) . '</span></li>';
			}
			echo '</ol>';
		} else {
			echo '<p>' . esc_html__( 'No log entries yet', 'sunshine-photo-cart' ) . '</p>';
		}

	}

	/**
	 * Opening an order asks the payment company for refunds made on its own site, so they show
	 * without any notice from it.
	 */
	public function check_refunds() {
		if ( empty( $_GET['post'] ) || ! is_scalar( $_GET['post'] ) || empty( $_GET['action'] ) || 'edit' !== $_GET['action'] ) {
			return;
		}
		$post_id = intval( $_GET['post'] );
		if ( 'sunshine-order' !== get_post_type( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$payment_method = SPC()->payment_methods->get_payment_method_by_id( (string) get_post_meta( $post_id, 'payment_method', true ) );
		if ( $payment_method ) {
			$payment_method->sync_gateway_refunds( $post_id, false );
		}
	}

	public function refunds_tab( $order ) {

		$refunds = $order->get_refunds();

		echo '<ol>';
		foreach ( $refunds as $refund ) {
			echo '<li><span class="log-date">' . esc_html( date( get_option( 'date_format' ) . ' @ ' . get_option( 'time_format' ), $refund['date'] ) ) . '</span> ' . wp_kses_post( sunshine_price( $refund['amount'] ) );
			if ( ! empty( $refund['reason'] ) ) {
				echo ': ' . wp_kses_post( $refund['reason'] );
			}
			echo '</li>';
		}
		echo '</ol>';

	}


	function save_post( $post_id ) {

		if ( get_post_type( $post_id ) != 'sunshine-order' || ! empty( $_POST['sunshine_order_action'] ) ) {
			return;
		}

		// save_post also runs when checkout creates or updates an order, with the customer's own
		// request data. Only an admin saving the order edit screen may change the status here.
		if ( ! current_user_can( 'edit_post', $post_id ) || empty( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'update-post_' . $post_id ) ) {
			return;
		}

		// Before the status, so a status email has the tracking.
		$this->save_tracking( new SPC_Order( $post_id ) );

		// Update order status
		if ( ! empty( $_POST['order_status'] ) ) {
			$order                = new SPC_Order( $post_id );
			$current_order_status = $order->get_status();
			$new_order_status     = sanitize_key( $_POST['order_status'] );
			if ( $current_order_status != $new_order_status ) {
				$order->add_log( 'Order status changed in admin' );
				$order->set_status( $new_order_status, '', true );
				sunshine_order_finish_if_paid( $order, $current_order_status );
				if ( ! empty( $_POST['order_status_change_notify'] ) && $_POST['order_status_change_notify'] == 'yes' ) {
					if ( $order->notify_status() ) {
						/* translators: %s is the customer email address */
						SPC()->notices->add_admin( 'order_status_change', sprintf( esc_html__( 'Order status notification email sent to %s', 'sunshine-photo-cart' ), $order->get_email() ), 'success' );
					} else {
						SPC()->notices->add_admin( 'order_status_change', esc_html__( 'Order status notification email was not sent', 'sunshine-photo-cart' ), 'error' );
					}
				}
			}
		}

	}

	function process_order_action() {

		if ( empty( $_POST['sunshine_order_action'] ) || empty( $_POST['post_ID'] ) ) {
			return;
		}

		$post_id = intval( $_POST['post_ID'] );

		if ( ! isset( $_POST['sunshine_order_action_nonce'] )
			|| ! wp_verify_nonce( $_POST['sunshine_order_action_nonce'], 'sunshine_order_action_' . $post_id ) ) {
			return;
		}

		if ( get_post_type( $post_id ) !== 'sunshine-order' ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$available_actions = $this->get_order_actions();
		if ( ! array_key_exists( $_POST['sunshine_order_action'], $available_actions ) ) {
			return false;
		}

		do_action( 'sunshine_order_process_action_' . sanitize_key( $_POST['sunshine_order_action'] ), $post_id );

	}

	function resend_order_email( $order_id ) {

		$order = new SPC_Order( $order_id );
		if ( ! $order->notify( false ) ) {
			SPC()->notices->add_admin( 'resend_order_email', esc_html__( 'Order email was not sent', 'sunshine-photo-cart' ), 'error' );
			return;
		}
		SPC()->notices->add_admin( 'resend_order_email', esc_html__( 'Order email successfully resent', 'sunshine-photo-cart' ), 'success' );
		/* translators: %s is the order name */
		$order->add_log( sprintf( esc_html__( 'Order email resent to customer for %s', 'sunshine-photo-cart' ), $order->get_name() ) );

	}

	function invoice() {

		if ( isset( $_GET['sunshine_invoice'] ) && isset( $_GET['post'] ) && current_user_can( 'sunshine_manage_options' ) ) {

			$order = new SPC_Order( intval( $_GET['post'] ) );
			if ( empty( $order ) ) {
				wp_die( esc_html__( 'Invalid order ID', 'sunshine-photo-cart' ) );
				exit;
			}

			// Everything in the template file is escaped, so we can safely ignore the output not escaped warning.
			echo sunshine_get_template( 'invoice/admin', array( 'order' => $order ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			exit;

		}

	}

	public function trash( $post_id ) {
		if ( get_post_type( $post_id ) == 'sunshine-order' ) {
			$order       = new SPC_Order( $post_id );
			$customer_id = $order->get_customer_id();
			$customer    = new SPC_Customer( $customer_id );
			$customer->recalculate_stats();
		}
	}

	function untrash( $post_id ) {
		if ( get_post_type( $post_id ) == 'sunshine-order' ) {
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'publish',
				)
			);
			$order       = new SPC_Order( $post_id );
			$customer_id = $order->get_customer_id();
			$customer    = new SPC_Customer( $customer_id );
			$customer->recalculate_stats();
		}
	}

}


$SPC_Admin_Order = new SPC_Admin_Order();


add_action( 'wp', 'sunshine_admin_order_check' );
function sunshine_admin_order_check() {
	global $pagenow;

	if ( empty( $_GET['s'] ) && ! empty( $_GET['customer'] ) && $pagenow == 'edit.php' && isset( $_GET['post_type'] ) && $_GET['post_type'] == 'sunshine-order' ) {
		$query = new WP_Query(
			array(
				'post_type'   => 'sunshine-order',
				'post_status' => array( 'any', 'trashx' ),
			)
		);
		if ( $query->found_posts == 0 ) {
			echo '<style>.wrap { display: none; }</style>';
			add_thickbox();
			add_action( 'admin_notices', 'sunshine_admin_no_orders' );
		}
	}
}

function sunshine_admin_no_orders() {
	sunshine_get_template( 'admin/no-orders' );
}

?>
