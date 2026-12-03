<?php
/**
 * Guests table on the Customers screen: people with no account, known by their email.
 *
 * @package SunshinePhotoCart/classes
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lists guests from sunshine_get_guests(), with search, sorting and pages done here.
 */
class SPC_Customers_Guests_Table extends WP_List_Table {

	/**
	 * Set up the table.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'guest',
				'plural'   => 'guests',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Column keys and labels.
	 *
	 * @return array
	 */
	public function get_columns() {
		return apply_filters(
			'sunshine_customers_guests_table_columns',
			array(
				'email'        => __( 'Email', 'sunshine-photo-cart' ),
				'name'         => __( 'Name', 'sunshine-photo-cart' ),
				'galleries'    => __( 'Galleries', 'sunshine-photo-cart' ),
				'orders'       => __( 'Orders', 'sunshine-photo-cart' ),
				'order_totals' => __( 'Order Totals', 'sunshine-photo-cart' ),
				'last_order'   => __( 'Latest Order', 'sunshine-photo-cart' ),
			)
		);
	}

	/**
	 * Columns that can be sorted.
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return apply_filters(
			'sunshine_customers_guests_table_sortable_columns',
			array(
				'email'        => array( 'email', false ),
				'name'         => array( 'name', false ),
				'galleries'    => array( 'galleries', true ),
				'orders'       => array( 'orders', true ),
				'order_totals' => array( 'order_totals', true ),
				'last_order'   => array( 'last_order', true ),
			)
		);
	}

	/**
	 * Message when no guest matches.
	 */
	public function no_items() {
		esc_html_e( 'No guests found', 'sunshine-photo-cart' );
	}

	/**
	 * Load, search, sort and cut the guests into pages.
	 */
	public function prepare_items() {

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

		$guests = sunshine_get_guests();

		$search = isset( $_GET['s'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_GET['s'] ) ) ) ) : '';
		if ( '' !== $search ) {
			$guests = array_filter(
				$guests,
				function ( $guest ) use ( $search ) {
					$haystack = strtolower( $guest['email'] . ' ' . $guest['first_name'] . ' ' . $guest['last_name'] );
					return false !== strpos( $haystack, $search );
				}
			);
		}

		// Newest buyers first by default; guests who never paid sort by email after them.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'last_order';
		$asc     = isset( $_GET['order'] ) ? 'asc' === sanitize_key( wp_unslash( $_GET['order'] ) ) : false;
		$value   = function ( $guest ) use ( $orderby ) {
			switch ( $orderby ) {
				case 'name':
					return strtolower( trim( $guest['first_name'] . ' ' . $guest['last_name'] ) );
				case 'galleries':
					return count( $guest['galleries'] );
				case 'orders':
					return $guest['orders'];
				case 'order_totals':
					return $guest['spent'];
				case 'email':
					return $guest['email'];
				default:
					return $guest['last_order'];
			}
		};
		uasort(
			$guests,
			function ( $a, $b ) use ( $value, $asc, $orderby ) {
				// Guests with no name (they only gave an email) go after named ones either way.
				if ( 'name' === $orderby && ( '' === $value( $a ) ) !== ( '' === $value( $b ) ) ) {
					return '' === $value( $a ) ? 1 : -1;
				}
				$result = $value( $a ) <=> $value( $b );
				if ( 0 === $result ) {
					return strcmp( $a['email'], $b['email'] );
				}
				return $asc ? $result : -$result;
			}
		);

		$per_page    = 20;
		$total_items = count( $guests );
		$this->items = array_slice( $guests, ( $this->get_pagenum() - 1 ) * $per_page, $per_page );
		$this->set_pagination_args(
			array(
				'total_items' => $total_items,
				'per_page'    => $per_page,
				'total_pages' => ceil( $total_items / $per_page ),
			)
		);
	}

	/**
	 * One cell.
	 *
	 * @param array  $guest       Guest from sunshine_get_guests().
	 * @param string $column_name Column key.
	 * @return string
	 */
	public function column_default( $guest, $column_name ) {
		$url = sunshine_admin_guest_url( $guest['email'] );
		switch ( $column_name ) {
			case 'email':
				return '<a href="' . esc_url( $url ) . '"><strong>' . esc_html( $guest['email'] ) . '</strong></a>';
			case 'name':
				$name = trim( $guest['first_name'] . ' ' . $guest['last_name'] );
				return esc_html( '' !== $name ? $name : '—' );
			case 'galleries':
				return count( $guest['galleries'] ) ? '<a href="' . esc_url( $url ) . '#galleries">' . esc_html( count( $guest['galleries'] ) ) . '</a>' : '0';
			case 'orders':
				return $guest['orders'] ? '<a href="' . esc_url( $url ) . '#orders">' . esc_html( $guest['orders'] ) . '</a>' : '0';
			case 'order_totals':
				return $guest['spent'] > 0 ? wp_kses_post( sunshine_price( $guest['spent'] ) ) : '0';
			case 'last_order':
				return $guest['last_order'] ? esc_html( mysql2date( get_option( 'date_format' ), $guest['last_order'] ) ) : '-';
			default:
				ob_start();
				do_action( 'sunshine_customers_guests_table_column_' . $column_name, $guest );
				return ob_get_clean();
		}
	}
}
