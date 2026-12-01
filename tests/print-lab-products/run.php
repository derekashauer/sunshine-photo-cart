<?php
/**
 * Add from Print Lab tests: any lab that registers the 'products' callbacks gets the screen, and
 * the products it makes are the same as ones made by hand.
 *
 * A made-up lab is registered here, so this tests core's side of the contract and not any one
 * lab's catalog. Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/print-lab-products/run.php
 *
 * Every product, category and term it makes is deleted at the end.
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'These tests make products. Run them on a test site.' );
}

// wp eval-file isn't an admin request, so the screen's file is loaded by hand.
require_once SUNSHINE_PHOTO_CART_PATH . 'includes/admin/print-lab-products.php';

$GLOBALS['spc_plp'] = array(
	'passes'   => 0,
	'failures' => 0,
	'made'     => array(),
	'terms'    => array(),
	'calls'    => array(),
);
function spc_plp_check( $what, $ok ) {
	if ( $ok ) {
		++$GLOBALS['spc_plp']['passes'];
		WP_CLI::log( "  ok   $what" );
	} else {
		++$GLOBALS['spc_plp']['failures'];
		WP_CLI::log( WP_CLI::colorize( "  %rFAIL%n $what" ) );
	}
}

class SPC_PLP_Stopped extends Exception {}

/**
 * Run a screen request as an AJAX call and read the JSON it sends.
 *
 * @param string $step   The step, such as items.
 * @param array  $post   What the screen sends.
 * @param bool   $signed Whether to send a good nonce.
 * @return array|null
 */
function spc_plp_ajax( $step, $post, $signed = true ) {
	$_POST             = $post;
	$_POST['security'] = $signed ? wp_create_nonce( 'sunshine_print_lab_products' ) : 'nope';
	$_REQUEST          = $_POST;
	add_filter( 'wp_doing_ajax', '__return_true' );
	$stop = function () {
		return function () {
			throw new SPC_PLP_Stopped();
		};
	};
	add_filter( 'wp_die_ajax_handler', $stop );
	ob_start();
	try {
		do_action( 'wp_ajax_sunshine_print_lab_products_' . $step );
	} catch ( SPC_PLP_Stopped $stopped ) {
		unset( $stopped );
	}
	$output = ob_get_clean();
	remove_filter( 'wp_die_ajax_handler', $stop );
	remove_filter( 'wp_doing_ajax', '__return_true' );
	$_POST    = array();
	$_REQUEST = array();
	$reply    = json_decode( $output, true );
	if ( ! empty( $reply['data']['product_id'] ) ) {
		$GLOBALS['spc_plp']['made'][] = $reply['data']['product_id'];
	}
	return $reply;
}

// The made-up lab. Its catalog has one group with two sizes; the second isn't made in black.
function spc_plp_lab( $labs ) {
	$labs['testlab'] = array(
		'name'     => 'Test Lab',
		'products' => array(
			'type'         => 'testlab',
			'search'       => function ( $search ) {
				return array(
					array(
						'id'   => 'frames',
						'name' => 'Frames for ' . $search,
					),
				);
			},
			'items'        => function ( $group, $group_name ) {
				$GLOBALS['spc_plp']['calls'][] = array( 'items', $group, $group_name );
				return array(
					'items'   => array(
						'a' => array(
							'id'       => 'f-8x10',
							'name'     => '8x10',
							'title'    => $group_name . ' 8x10',
							'existing' => 2,
						),
						'b' => array(
							'id'   => 'f-16x20',
							'name' => '16x20',
						),
					),
					'choices' => array(
						array(
							'id'     => 'color',
							'label'  => 'Color',
							'values' => array(
								'black' => 'Black',
								'white' => 'White',
							),
						),
					),
				);
			},
			'costs'        => function ( $group, $items, $choices ) {
				$GLOBALS['spc_plp']['calls'][] = array( 'costs', $group, $items, $choices );
				$costs = array();
				foreach ( $items as $item ) {
					$costs[ $item ] = ( 'f-16x20' === $item && 'black' === $choices['color'] ) ? new WP_Error( 'no', 'Not made in black' ) : 12.5;
				}
				return $costs;
			},
			'product_meta' => function ( $group, $item, $choices ) {
				if ( 'f-16x20' === $item && 'black' === $choices['color'] ) {
					return new WP_Error( 'no', 'Not made in black' );
				}
				return array(
					'testlab_item'  => $item,
					'testlab_color' => $choices['color'],
					'testlab_group' => $group,
				);
			},
		),
	);
	// A markup lab, like WHCC: every group listed from the start, no costs, a percent per product.
	$labs['markuplab'] = array(
		'name'     => 'Markup Lab',
		'products' => array(
			'type'         => 'markuplab',
			'pricing'      => 'markup',
			'groups'       => function () {
				return array(
					array(
						'id'   => 'wall',
						'name' => 'Wall Art',
					),
				);
			},
			'items'        => function () {
				return array(
					'items' => array(
						array(
							'id'   => 'metal',
							'name' => 'Metal Print',
						),
					),
				);
			},
			'product_meta' => function ( $group, $item, $choices, $amount ) {
				return array(
					'markuplab_item'   => $item,
					'markuplab_markup' => $amount,
				);
			},
		),
	);
	// A lab with no way to find anything doesn't get the screen.
	$labs['blindlab'] = array(
		'name'     => 'Blind Lab',
		'products' => array(
			'type'         => 'blindlab',
			'pricing'      => 'markup',
			'items'        => '__return_empty_array',
			'product_meta' => '__return_empty_array',
		),
	);
	// One category callback with no list of categories gives nothing to click.
	$labs['categorylab'] = array(
		'name'     => 'Category Lab',
		'products' => array(
			'type'         => 'categorylab',
			'pricing'      => 'markup',
			'category'     => '__return_empty_array',
			'items'        => '__return_empty_array',
			'product_meta' => '__return_empty_array',
		),
	);
	// A lab missing a needed callback doesn't get the screen.
	$labs['halflab'] = array(
		'name'     => 'Half Lab',
		'products' => array(
			'type'  => 'halflab',
			'items' => '__return_empty_array',
		),
	);
	return $labs;
}
add_filter( 'sunshine_print_labs', 'spc_plp_lab' );

$created_hook = array();
add_action(
	'sunshine_print_lab_product_created',
	function ( $product_id, $lab ) use ( &$created_hook ) {
		$created_hook[] = array( $product_id, $lab );
	},
	10,
	2
);

$admins = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
		'fields' => 'ID',
	)
);
wp_set_current_user( $admins[0] );

WP_CLI::log( 'Which labs get the screen' );
$labs = sunshine_get_print_labs_with_products();
spc_plp_check( 'a lab with every needed callback gets the screen', isset( $labs['testlab'] ) );
spc_plp_check( 'a lab missing costs and product_meta does not', ! isset( $labs['halflab'] ) );
spc_plp_check( 'a markup lab gets it without a costs callback', isset( $labs['markuplab'] ) );
spc_plp_check( 'a lab with no search, category or list does not', ! isset( $labs['blindlab'] ) );
spc_plp_check( 'nor one that can open a category but has no list of them', ! isset( $labs['categorylab'] ) );
spc_plp_check( 'the link opens the screen for that lab', false !== strpos( sunshine_get_print_lab_products_url( 'testlab' ), 'page=sunshine-print-lab-products&print_lab=testlab' ) );

WP_CLI::log( 'Who can use it' );
$reply = spc_plp_ajax( 'items', array( 'lab' => 'testlab' ), false );
spc_plp_check( 'a request without the screen nonce is refused', null === $reply || empty( $reply['success'] ) );
$reply = spc_plp_ajax( 'items', array( 'lab' => 'halflab' ) );
spc_plp_check( 'a lab that cannot add products is refused', false === $reply['success'] );
$subscriber = wp_insert_user(
	array(
		'user_login' => 'plp-test-' . wp_generate_password( 6, false ),
		'user_pass'  => wp_generate_password(),
		'role'       => 'subscriber',
	)
);
wp_set_current_user( $subscriber );
$reply = spc_plp_ajax( 'create', array( 'lab' => 'testlab' ) );
spc_plp_check( 'someone who cannot manage the store cannot make products', false === $reply['success'] && empty( $GLOBALS['spc_plp']['made'] ) );
wp_set_current_user( $admins[0] );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $subscriber );

WP_CLI::log( 'Finding and listing' );
$reply = spc_plp_ajax(
	'groups',
	array(
		'lab'    => 'testlab',
		'search' => 'walls',
	)
);
spc_plp_check( 'search answers with the lab\'s groups', 'Frames for walls' === $reply['data']['groups'][0]['name'] );
$reply = spc_plp_ajax(
	'groups',
	array(
		'lab'      => 'testlab',
		'category' => 'x',
	)
);
spc_plp_check( 'browsing a category the lab has no callback for asks for a search instead', false === $reply['success'] );

$reply = spc_plp_ajax(
	'items',
	array(
		'lab'        => 'testlab',
		'group'      => 'frames',
		'group_name' => 'Wood frame',
	)
);
$items = $reply['data']['items'];
spc_plp_check( 'items come back as a list even when the lab keys them', array( 0, 1 ) === array_keys( $items ) );
spc_plp_check( 'the lab is told the group name the screen showed', 'Wood frame 8x10' === $items[0]['title'] );
spc_plp_check( 'products already using an item are counted in words', 'You have 2 products for this' === $items[0]['existing'] );
spc_plp_check( 'an item nobody uses yet says nothing', '' === $items[1]['existing'] );
spc_plp_check( 'the shared choices come through', 'color' === $reply['data']['choices'][0]['id'] );

WP_CLI::log( 'Costs' );
$reply = spc_plp_ajax(
	'costs',
	array(
		'lab'     => 'testlab',
		'group'   => 'frames',
		'items'   => array( 'f-8x10', 'f-16x20' ),
		'choices' => array( 'color' => 'black' ),
	)
);
spc_plp_check( 'a cost comes back as a number and as money', 12.5 === $reply['data']['costs']['f-8x10']['cost'] && false !== strpos( $reply['data']['costs']['f-8x10']['formatted'], '12' ) );
spc_plp_check( 'one item\'s problem is shown on that item only', 'Not made in black' === $reply['data']['costs']['f-16x20']['error'] );
spc_plp_ajax(
	'costs',
	array(
		'lab'   => 'testlab',
		'group' => 'frames',
		'items' => array_map(
			function ( $n ) {
				return 'i' . $n;
			},
			range( 1, 25 )
		),
	)
);
$last = end( $GLOBALS['spc_plp']['calls'] );
spc_plp_check( 'one request asks the lab for at most 10 costs, so a slow lab can\'t time out', 10 === count( $last[2] ) );

WP_CLI::log( 'Making products' );
$base         = array(
	'lab'      => 'testlab',
	'group'    => 'frames',
	'item'     => 'f-8x10',
	'choices'  => array( 'color' => 'white' ),
	'name'     => 'Wood frame 8x10',
	'price'    => '45',
	'category' => '',
	'taxable'  => 1,
);
$count_before = (int) wp_count_posts( 'sunshine-product' )->publish;

$reply = spc_plp_ajax( 'create', array_merge( $base, array( 'name' => '  ' ) ) );
spc_plp_check( 'a product needs a name', false === $reply['success'] );
$reply = spc_plp_ajax( 'create', array_merge( $base, array( 'price' => '' ) ) );
spc_plp_check( 'a product needs a price, or it could not be bought', false === $reply['success'] );
$reply = spc_plp_ajax( 'create', array_merge( $base, array( 'price' => '0' ) ) );
spc_plp_check( 'a price of 0 is refused, so a print is never given away by mistake', false === $reply['success'] );
$reply = spc_plp_ajax(
	'create',
	array_merge(
		$base,
		array(
			'item'    => 'f-16x20',
			'choices' => array( 'color' => 'black' ),
		)
	)
);
spc_plp_check( 'the lab\'s refusal is shown as it wrote it', false === $reply['success'] && 'Not made in black' === $reply['data']['message'] );
spc_plp_check( 'nothing refused leaves a product behind', (int) wp_count_posts( 'sunshine-product' )->publish === $count_before );

$reply = spc_plp_ajax( 'create', $base );
$id    = $reply['data']['product_id'];
spc_plp_check( 'a product is made', ! empty( $id ) && 'publish' === get_post_status( $id ) );
$product = sunshine_get_product( $id );
spc_plp_check( 'it has the lab\'s product type', 'testlab' === $product->get_type() );
spc_plp_check( 'it keeps the lab\'s own meta', 'white' === get_post_meta( $id, 'testlab_color', true ) && 'f-8x10' === get_post_meta( $id, 'testlab_item', true ) );
$levels = sunshine_get_price_levels();
$prices = get_post_meta( $id, 'price', true );
spc_plp_check( 'every price level gets the price, so it can be bought in every gallery', count( $levels ) === count( array_filter( (array) $prices ) ) );
foreach ( $levels as $level ) {
	spc_plp_check( 'price level ' . $level->get_name() . ' sells it at 45', 45.0 === (float) $product->get_price( $level->get_id() ) );
}
spc_plp_check( 'tax is charged when asked', $product->is_taxable() );
$default = sunshine_get_default_product_category();
spc_plp_check( 'with no category picked it goes in the default one', $default && $default->get_id() === $product->get_category_id() );
spc_plp_check( 'other add-ons are told a product was made', array( $id, 'testlab' ) === end( $created_hook ) );

$reply = spc_plp_ajax( 'create', array_merge( $base, array( 'taxable' => '' ) ) );
spc_plp_check( 'tax is left off when not asked', ! sunshine_get_product( $reply['data']['product_id'] )->is_taxable() );

$name  = 'PLP test category ' . wp_generate_password( 4, false );
$first = spc_plp_ajax(
	'create',
	array_merge(
		$base,
		array(
			'category'     => 'new',
			'new_category' => $name,
		)
	)
);
$again = spc_plp_ajax(
	'create',
	array_merge(
		$base,
		array(
			'category'     => 'new',
			'new_category' => $name,
		)
	)
);
$term  = get_term_by( 'name', $name, 'sunshine-product-category' );
if ( $term ) {
	$GLOBALS['spc_plp']['terms'][] = $term->term_id;
}
spc_plp_check( 'a new category is made with the first product', $term && (int) $term->term_id === (int) $first['data']['category'] );
spc_plp_check(
	'the next product goes in the same new category, not a second copy',
	$term && (int) $again['data']['category'] === (int) $term->term_id && 1 === count(
		get_terms(
			array(
				'taxonomy'   => 'sunshine-product-category',
				'name'       => $name,
				'hide_empty' => false,
			)
		)
	)
);
spc_plp_check( 'the product is in it', $term && has_term( $term->term_id, 'sunshine-product-category', $first['data']['product_id'] ) );
$reply = spc_plp_ajax( 'create', array_merge( $base, array( 'category' => 'new' ) ) );
spc_plp_check( 'a new category needs a name', false === $reply['success'] );
$refuse = function () {
	return new WP_Error( 'nope', 'Not today' );
};
add_filter( 'pre_insert_term', $refuse );
$count_before = (int) wp_count_posts( 'sunshine-product' )->publish;
$reply        = spc_plp_ajax(
	'create',
	array_merge(
		$base,
		array(
			'category'     => 'new',
			'new_category' => 'PLP refused ' . wp_generate_password( 4, false ),
		)
	)
);
remove_filter( 'pre_insert_term', $refuse );
wp_cache_delete( _count_posts_cache_key( 'sunshine-product' ), 'counts' );
spc_plp_check( 'when the new category can\'t be made, the product isn\'t made in another one', false === $reply['success'] && (int) wp_count_posts( 'sunshine-product' )->publish === $count_before );
$slug_name                     = 'PLP Slug ' . wp_generate_password( 4, false );
$similar                       = wp_insert_term( 'PLP Something & ' . $slug_name, 'sunshine-product-category', array( 'slug' => sanitize_title( $slug_name ) ) );
$GLOBALS['spc_plp']['terms'][] = $similar['term_id'];
$reply                         = spc_plp_ajax(
	'create',
	array_merge(
		$base,
		array(
			'category'     => 'new',
			'new_category' => $slug_name,
		)
	)
);
$made_term                     = get_term_by( 'name', $slug_name, 'sunshine-product-category' );
if ( $made_term ) {
	$GLOBALS['spc_plp']['terms'][] = $made_term->term_id;
}
spc_plp_check( 'a new category whose name is another one\'s slug gets its own category', $made_term && (int) $made_term->term_id !== (int) $similar['term_id'] && (int) $reply['data']['category'] === (int) $made_term->term_id );
$orphan = 'PLP orphan ' . wp_generate_password( 4, false );
spc_plp_ajax(
	'create',
	array_merge(
		$base,
		array(
			'item'         => 'f-16x20',
			'choices'      => array( 'color' => 'black' ),
			'category'     => 'new',
			'new_category' => $orphan,
		)
	)
);
spc_plp_check( 'a new category is not left empty when its product is refused', ! get_term_by( 'name', $orphan, 'sunshine-product-category' ) );
$after       = spc_plp_ajax(
	'create',
	array_merge(
		$base,
		array(
			'category'     => 'new',
			'new_category' => $orphan,
		)
	)
);
$orphan_term = get_term_by( 'name', $orphan, 'sunshine-product-category' );
if ( $orphan_term ) {
	$GLOBALS['spc_plp']['terms'][] = $orphan_term->term_id;
}
spc_plp_check( 'the next product that can be made makes it, and goes in it', $orphan_term && (int) $after['data']['category'] === (int) $orphan_term->term_id && has_term( $orphan_term->term_id, 'sunshine-product-category', $after['data']['product_id'] ) );

// A store using a comma for cents types 12,50.
$comma = function () {
	return ',';
};
$dot   = function () {
	return '.';
};
add_filter( 'pre_option_sunshine_currency_decimal_separator', $comma );
add_filter( 'pre_option_sunshine_currency_thousands_separator', $dot );
$reply = spc_plp_ajax( 'create', array_merge( $base, array( 'price' => '1.234,50' ) ) );
remove_filter( 'pre_option_sunshine_currency_decimal_separator', $comma );
remove_filter( 'pre_option_sunshine_currency_thousands_separator', $dot );
$prices = get_post_meta( $reply['data']['product_id'], 'price', true );
spc_plp_check( 'a price typed the store\'s way (1.234,50) is saved as 1234.50', '1234.50' === reset( $prices ) );

WP_CLI::log( 'Markup pricing' );
$reply = spc_plp_ajax( 'groups', array( 'lab' => 'markuplab' ) );
spc_plp_check( 'a lab that lists every group answers with no search', 'Wall Art' === $reply['data']['groups'][0]['name'] );
$reply = spc_plp_ajax(
	'costs',
	array(
		'lab'   => 'markuplab',
		'group' => 'wall',
		'items' => array( 'metal' ),
	)
);
spc_plp_check( 'asking a markup lab for costs gets none, not an error', true === $reply['success'] && array() === $reply['data']['costs'] );
$markup_base = array(
	'lab'   => 'markuplab',
	'group' => 'wall',
	'item'  => 'metal',
	'name'  => 'Metal Print',
);
$reply       = spc_plp_ajax( 'create', array_merge( $markup_base, array( 'price' => '' ) ) );
spc_plp_check( 'a markup product needs a markup', false === $reply['success'] );
$reply = spc_plp_ajax( 'create', array_merge( $markup_base, array( 'price' => '-5' ) ) );
spc_plp_check( 'a markup below 0 is refused', false === $reply['success'] );
$reply = spc_plp_ajax( 'create', array_merge( $markup_base, array( 'price' => '80' ) ) );
$id    = $reply['data']['product_id'];
spc_plp_check( 'a markup product is made', ! empty( $id ) );
spc_plp_check( 'the lab gets the markup to save its own way', '80.00' === get_post_meta( $id, 'markuplab_markup', true ) );
$prices = (array) get_post_meta( $id, 'price', true );
spc_plp_check( 'its own price is 0 on every level, so it can be bought in every gallery', count( $levels ) === count( $prices ) && array( '0' ) === array_values( array_unique( $prices ) ) );
$reply = spc_plp_ajax( 'create', array_merge( $markup_base, array( 'price' => '0' ) ) );
spc_plp_check( 'a markup of 0 is allowed: the customer pays what the lab charges', ! empty( $reply['data']['product_id'] ) );

// Clean up.
foreach ( $GLOBALS['spc_plp']['made'] as $made ) {
	wp_delete_post( $made, true );
}
foreach ( $GLOBALS['spc_plp']['terms'] as $term_id ) {
	wp_delete_term( $term_id, 'sunshine-product-category' );
}

$passes   = $GLOBALS['spc_plp']['passes'];
$failures = $GLOBALS['spc_plp']['failures'];
WP_CLI::log( '' );
if ( $failures ) {
	WP_CLI::error( "$failures failed, $passes passed." );
}
WP_CLI::success( "All $passes passed." );
