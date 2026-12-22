<?php
/**
 * Admin tests: the system report, the setup screen after a fresh install, the Orders list counts,
 * the Hide promos setting, suggested tax names, and when the Weekly Summary email goes out.
 *
 * - The system report (Tools > Site Health > Info) says whether each hidden key is set, without
 *   showing it. Every key used to say "Hidden, but present", set or not (issue #79).
 * - After a fresh install, the first admin page opens the setup screen once. When the first admin
 *   request was an Ajax one (a photo upload, the Heartbeat), it got the redirect instead, so the
 *   upload failed and the setup screen was never shown (issue #92). Checked with real requests.
 * - "All" above the Orders list counts the orders in that list. It also counted the trash (issue #124).
 * - Hide promos hides every promo, and only with a plan. Several promos ignored it (issue #123).
 *   Both are checked with real requests.
 * - On the Add-ons screen, the Lightroom Plugin has a Download button and no switch when the plan
 *   includes it. It installs in Lightroom, so its switch could only fail. Other plans see the upgrade.
 * - The Weekly Summary is meant for 8am in the site's time zone, not 8am UTC (issue #25). Sites
 *   with the old time get it moved once.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/admin/run.php
 *
 * Run it with the paid add-ons off: an active add-on has no promo to look for.
 * Makes three orders and an order status, and deletes them. The promo and plan settings and the
 * summary schedule are put back as they were at the end. Needs an administrator account.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}

$GLOBALS['spc_adm_t'] = array(
	'passes'   => 0,
	'failures' => 0,
);
/**
 * Record one check and print it.
 *
 * @param string $what   What is checked.
 * @param bool   $ok     Whether it passed.
 * @param string $detail What was found, shown on failure.
 */
function spc_adm_check( $what, $ok, $detail = '' ) {
	if ( $ok ) {
		++$GLOBALS['spc_adm_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_adm_t']['failures'];
		WP_CLI::log( "  FAIL  $what" . ( $detail ? " ($detail)" : '' ) );
	}
}

/*
 * System report.
 */
WP_CLI::log( 'System report' );
require_once SUNSHINE_PHOTO_CART_PATH . 'includes/admin/settings-fields.php';
require_once SUNSHINE_PHOTO_CART_PATH . 'includes/admin/system-info.php';

/**
 * What the system report shows for the Google Maps key when it is saved as $value.
 *
 * @param mixed $value Saved value (false = never saved).
 * @return string
 */
function spc_adm_report_value( $value ) {
	$filter = function () use ( $value ) {
		return $value;
	};
	add_filter( 'pre_option_sunshine_google_maps_api_key', $filter );
	$info = sunshine_site_health_info( array() );
	remove_filter( 'pre_option_sunshine_google_maps_api_key', $filter );
	return isset( $info['sunshine-photo-cart']['fields']['google_maps_api_key']['value'] ) ? $info['sunshine-photo-cart']['fields']['google_maps_api_key']['value'] : '(not listed)';
}
$shown = spc_adm_report_value( 'AIzaSyTestKey123' );
spc_adm_check( 'a saved key says "Hidden, but present"', 'Hidden, but present' === $shown, $shown );
$shown = spc_adm_report_value( '' );
spc_adm_check( 'an empty key says NULL', 'NULL' === $shown, $shown );
$shown = spc_adm_report_value( false );
spc_adm_check( 'a key never saved says NULL', 'NULL' === $shown, $shown );

/*
 * Setup screen after a fresh install, with real requests.
 */
WP_CLI::log( 'Setup screen after a fresh install' );
$admins  = get_users(
	array(
		'role'   => 'administrator',
		'number' => 1,
	)
);
$admin   = $admins[0];
$expires = time() + HOUR_IN_SECONDS;
$token   = WP_Session_Tokens::get_instance( $admin->ID )->create( $expires );
$jar     = array();
foreach ( array(
	SECURE_AUTH_COOKIE => 'secure_auth',
	AUTH_COOKIE        => 'auth',
	LOGGED_IN_COOKIE   => 'logged_in',
) as $name => $scheme ) {
	$jar[] = new WP_Http_Cookie(
		array(
			'name'  => $name,
			'value' => wp_generate_auth_cookie( $admin->ID, $expires, $scheme, $token ),
		)
	);
}
$request = array(
	'sslverify'   => false,
	'redirection' => 0,
	'timeout'     => 60,
	'cookies'     => $jar,
);
$setup   = 'page=sunshine-install';

update_option( 'sunshine_install_redirect', 1, false );
$response = wp_remote_post( admin_url( 'admin-ajax.php' ), $request + array( 'body' => array( 'action' => 'heartbeat' ) ) );
$location = (string) wp_remote_retrieve_header( $response, 'location' );
spc_adm_check( 'an Ajax request is answered, not sent to the setup screen', false === strpos( $location, $setup ) && 302 !== wp_remote_retrieve_response_code( $response ), wp_remote_retrieve_response_code( $response ) . ' ' . $location );
wp_cache_delete( 'sunshine_install_redirect', 'options' );
wp_cache_delete( 'alloptions', 'options' );
spc_adm_check( 'the setup screen is still waiting after the Ajax request', (bool) get_option( 'sunshine_install_redirect' ) );

update_option( 'sunshine_install_redirect', 1, false );
$response = wp_remote_get( rest_url( 'wp/v2/types' ), $request );
wp_cache_delete( 'sunshine_install_redirect', 'options' );
wp_cache_delete( 'alloptions', 'options' );
spc_adm_check( 'a REST request leaves the setup screen waiting', (bool) get_option( 'sunshine_install_redirect' ) );

$response = wp_remote_get( admin_url( 'index.php' ), $request );
$location = (string) wp_remote_retrieve_header( $response, 'location' );
spc_adm_check( 'the next admin page opens the setup screen', false !== strpos( $location, $setup ), wp_remote_retrieve_response_code( $response ) . ' ' . $location );
wp_cache_delete( 'sunshine_install_redirect', 'options' );
wp_cache_delete( 'alloptions', 'options' );
spc_adm_check( 'the setup screen is only opened once', ! get_option( 'sunshine_install_redirect' ) );
delete_option( 'sunshine_install_redirect' );

/*
 * Counts above the Orders list.
 */
WP_CLI::log( 'Orders list counts' );

/**
 * The numbers on the Orders screen: "All" and "Trash" in the links, and how many the list has.
 *
 * @param array $request Request settings with the admin's cookies.
 * @return array
 */
function spc_adm_order_counts( $request ) {
	$html   = wp_remote_retrieve_body( wp_remote_get( admin_url( 'edit.php?post_type=sunshine-order' ), $request ) );
	$counts = array();
	foreach ( array(
		'all'   => '#<li class=.all.>.*?\((\d+)\)</span>#s',
		'trash' => '#<li class=.trash.>.*?\((\d+)\)</span>#s',
		'list'  => '#class="displaying-num">([\d,]+)#',
	) as $key => $pattern ) {
		$counts[ $key ] = preg_match( $pattern, $html, $match ) ? (int) str_replace( ',', '', $match[1] ) : 0;
	}
	return $counts;
}
$before        = spc_adm_order_counts( $request );
$custom_status = wp_insert_term( 'SPC Admin Test Status', 'sunshine-order-status' );
$order_ids     = array();
for ( $i = 1; $i <= 3; $i++ ) {
	$order_ids[] = wp_insert_post(
		array(
			'post_type'   => 'sunshine-order',
			'post_title'  => "SPC Admin Test Order $i",
			'post_status' => 'publish',
		)
	);
}
wp_set_object_terms( $order_ids[0], 'new', 'sunshine-order-status' );
wp_set_object_terms( $order_ids[1], (int) $custom_status['term_id'], 'sunshine-order-status' );
wp_set_object_terms( $order_ids[2], 'new', 'sunshine-order-status' );
wp_trash_post( $order_ids[2] );
$after = spc_adm_order_counts( $request );
spc_adm_check( 'the list gains the two orders that are not in the trash', $before['list'] + 2 === $after['list'], wp_json_encode( array( $before, $after ) ) );
spc_adm_check( '"All" matches the list, with a custom status counted and the trash left out', $after['list'] > 0 && $after['all'] === $after['list'], wp_json_encode( $after ) );
spc_adm_check( 'the trashed order is counted under Trash', $before['trash'] + 1 === $after['trash'], wp_json_encode( array( $before, $after ) ) );
foreach ( $order_ids as $order_id ) {
	wp_delete_post( $order_id, true );
}
wp_delete_term( $custom_status['term_id'], 'sunshine-order-status' );

/*
 * Hide promos, with the site on a Basic plan and then on none.
 */
WP_CLI::log( 'Hide promos' );
$promo_options = array(
	'sunshine_promos_hide'                              => '1',
	'sunshine_license_status_sunshine-photo-cart-pro'   => '',
	'sunshine_license_status_sunshine-photo-cart-plus'  => '',
	'sunshine_license_status_sunshine-photo-cart-basic' => 'valid',
);
$saved_options = array();
foreach ( $promo_options as $name => $value ) {
	$saved_options[ $name ] = get_option( $name );
	update_option( $name, $value );
}
$galleries_screen = 'edit.php?post_type=sunshine-gallery';
$promo_screens    = array(
	'plugins.php'                             => array( 'Go Pro link' => '>Go Pro<' ),
	$galleries_screen                         => array(
		'Upgrade menu item'   => 'sunshine-menu-upgrade-link',
		'Upgrade header link' => 'sunshine-header--link--upgrade',
		'add-ons footer'      => 'Increase sales with',
	),
	$galleries_screen . '&page=sunshine-reports&report=products' => array( 'Products report ad' => 'Get the Advanced Reports' ),
	$galleries_screen . '&page=sunshine-install&step=guide' => array( 'Setup Guide upgrade step' => 'Upgrade for more features' ),
	'post-new.php?post_type=sunshine-product' => array( 'line under the product price' => 'sunshine-meta-field-upgrade"' ),
	'admin.php?page=sunshine'                 => array( 'Integrations settings tab' => 'section=integrations' ),
);
foreach ( array(
	'valid' => false,
	''      => true,
) as $plan_status => $shows ) {
	update_option( 'sunshine_license_status_sunshine-photo-cart-basic', $plan_status );
	foreach ( $promo_screens as $screen => $promos ) {
		$html = wp_remote_retrieve_body( wp_remote_get( admin_url( $screen ), $request ) );
		foreach ( $promos as $promo => $text ) {
			$found = false !== strpos( $html, $text );
			spc_adm_check( $promo . ( $shows ? ' still shows without a plan' : ' is hidden with a plan' ), false !== strpos( $html, 'id="wpadminbar"' ) && $found === $shows, strlen( $html ) . ' characters' );
		}
	}
}
/*
 * The Lightroom Plugin on the Add-ons screen, next to an add-on that is a WordPress plugin.
 */
WP_CLI::log( 'Lightroom Plugin card' );
require_once SUNSHINE_PHOTO_CART_PATH . 'includes/admin/addons.php';
$make_addon = function ( $id, $slug, $file ) {
	return array(
		'id'            => $id,
		'title'         => $slug,
		'slug'          => $slug,
		'file'          => $file,
		'url'           => 'https://www.sunshinephotocart.com/addon/' . $slug . '/',
		'plan'          => 'pro',
		'excerpt'       => '',
		'price'         => '99.00',
		'image'         => '',
		'category'      => '',
		'category_name' => '',
	);
};
foreach ( array( 'pro', 'plus' ) as $plan ) {
	$name                   = 'sunshine_license_sunshine-photo-cart-' . $plan;
	$saved_options[ $name ] = get_option( $name );
	update_option( $name, 'test-key-' . $plan );
}
update_option( 'sunshine_license_status_sunshine-photo-cart-basic', '' );
foreach ( array(
	// Plan, download link in the saved list, then what shows: switch, address of the Download button.
	array( 'pro', 'https://example.com/lightroom.zip', false, 'https://example.com/lightroom.zip' ),
	array( 'pro', '', false, 'https://www.sunshinephotocart.com/account/' ),
	array( 'plus', '', true, '' ),
	array( '', '', true, '' ),
) as $case ) {
	list( $plan, $file, $has_switch, $download ) = $case;
	update_option( 'sunshine_license_status_sunshine-photo-cart-pro', 'pro' === $plan ? 'valid' : '' );
	update_option( 'sunshine_license_status_sunshine-photo-cart-plus', 'plus' === $plan ? 'valid' : '' );
	$saved_list = 'sunshine_addons_data_' . md5( SUNSHINE_PHOTO_CART_VERSION . ( $plan ? 'test-key-' . $plan : '' ) );
	set_transient( $saved_list, array( $make_addon( 1, 'lightroom', $file ), $make_addon( 2, 'packages', '' ) ), HOUR_IN_SECONDS );
	$html  = wp_remote_retrieve_body( wp_remote_get( admin_url( 'admin.php?page=sunshine-addons' ), $request ) );
	$label = 'Plan ' . ( $plan ? $plan : 'none' ) . ( $file ? '' : ', no download link in the list' );
	spc_adm_check( $label . ': other add-ons keep their switch', false !== strpos( $html, 'name="addon" value="packages"' ) );
	spc_adm_check( $label . ( $has_switch ? ': Lightroom opens the upgrade popup' : ': Lightroom has no switch' ), $has_switch === ( false !== strpos( $html, 'name="addon" value="lightroom"' ) ) );
	spc_adm_check( $label . ( $download ? ': Download goes to ' . $download : ': no Download button' ), $download ? false !== strpos( $html, '<a href="' . $download . '" target="_blank" class="button-primary">Download</a>' ) : false === strpos( $html, '>Download</a>' ) );
	delete_transient( $saved_list );
}

// Buying Pro gets a new list right away, not the one saved without download links. The store's answer is faked.
$asked      = array();
$fake_store = function ( $answer, $args, $url ) use ( &$asked, $make_addon ) {
	if ( false === strpos( $url, 'sunshine_addons_feed' ) ) {
		return $answer;
	}
	$asked[] = $url;
	$file    = false !== strpos( $url, 'license_key=test-key-pro' ) ? 'https://example.com/pro.zip' : '';
	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( $make_addon( 1, 'lightroom', $file ) ) ),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_http_request', $fake_store, 10, 3 );
$saved_plan = SPC()->plan;
SPC()->plan = null;
sunshine_get_addon_data();
sunshine_get_addon_data();
spc_adm_check( 'the list is saved, so looking twice asks the store once', 1 === count( $asked ), count( $asked ) . ' requests' );
spc_adm_check( 'the store is told this version can show the Lightroom card', false !== strpos( $asked[0], 'lightroom_card=1' ), $asked[0] );
wp_set_current_user( $admin->ID ); // Only an administrator's page has the license key.
SPC()->plan = new SPC_License( 44, 'Sunshine Photo Cart Pro', SUNSHINE_PHOTO_CART_VERSION, '', 'pro' );
$list       = sunshine_get_addon_data();
spc_adm_check( 'a new license gets a new list with the download link', 'https://example.com/pro.zip' === $list[0]['file'], $list[0]['file'] );
SPC()->plan = $saved_plan;
wp_set_current_user( 0 );
remove_filter( 'pre_http_request', $fake_store, 10 );
delete_transient( 'sunshine_addons_data_' . md5( SUNSHINE_PHOTO_CART_VERSION ) );
delete_transient( 'sunshine_addons_data_' . md5( SUNSHINE_PHOTO_CART_VERSION . 'test-key-pro' ) );

foreach ( $saved_options as $name => $value ) {
	if ( false === $value ) {
		delete_option( $name );
	} else {
		update_option( $name, $value );
	}
}
WP_Session_Tokens::get_instance( $admin->ID )->destroy( $token );

/*
 * Suggested tax names. Canada's was GST for every province (issue #15).
 */
WP_CLI::log( 'Suggested tax names' );
$tax_names = sunshine_get_tax_name_suggestions();
foreach ( array(
	'AU'    => 'GST',
	'FR'    => 'VAT',
	'CA'    => 'GST',
	'CA|ON' => 'HST',
	'CA|NS' => 'HST',
	'CA|NB' => 'HST',
	'CA|NL' => 'HST',
	'CA|PE' => 'HST',
	'CA|QC' => 'GST/QST',
) as $place => $expected ) {
	$found = isset( $tax_names[ $place ] ) ? $tax_names[ $place ] : 'none';
	spc_adm_check( "$place suggests $expected", $expected === $found, $found );
}
spc_adm_check( 'Alberta has none of its own, so it keeps Canada\'s GST', ! isset( $tax_names['CA|AB'] ) );

/*
 * Weekly Summary time.
 */
WP_CLI::log( 'Weekly Summary time' );
$saved_time = wp_next_scheduled( 'sunshine_send_summary' );
$saved_flag = get_option( 'sunshine_summary_site_time' );
$timezone   = wp_timezone_string();

foreach ( array( 'America/Denver', 'Asia/Tokyo' ) as $zone ) {
	$use_zone = function () use ( $zone ) {
		return $zone;
	};
	add_filter( 'pre_option_timezone_string', $use_zone );
	wp_clear_scheduled_hook( 'sunshine_send_summary' );
	sunshine_schedule_events();
	$next = wp_next_scheduled( 'sunshine_send_summary' );
	spc_adm_check( "in $zone it is set for 8:00 site time", $next && '08:00' === wp_date( 'H:i', $next ), $next ? wp_date( 'D H:i T', $next ) : 'not scheduled' );
	spc_adm_check( "in $zone it is set for the first day of the week", $next && (int) get_option( 'start_of_week' ) === (int) wp_date( 'w', $next ), $next ? wp_date( 'l', $next ) : 'not scheduled' );
	remove_filter( 'pre_option_timezone_string', $use_zone );
}

// The first send, worked out from set times in Denver (UTC-7 in December).
$use_denver = function () {
	return 'America/Denver';
};
add_filter( 'pre_option_timezone_string', $use_denver );
$cases = array(
	// Start of week, now, expected first send (all UTC).
	array( 0, '2026-12-06 17:00:00', '2026-12-13 15:00:00', 'Sunday 10am, weeks start Sunday: next Sunday 8am, not earlier today' ),
	array( 0, '2026-12-06 14:00:00', '2026-12-06 15:00:00', 'Sunday 7am, weeks start Sunday: today 8am' ),
	array( 1, '2026-12-01 19:00:00', '2026-12-07 15:00:00', 'Tuesday noon, weeks start Monday: next Monday 8am' ),
	array( 1, '2026-12-07 16:00:00', '2026-12-14 15:00:00', 'Monday 9am, weeks start Monday: the Monday after' ),
);
foreach ( $cases as $case ) {
	$week_start = $case[0];
	$use_start  = function () use ( $week_start ) {
		return $week_start;
	};
	add_filter( 'pre_option_start_of_week', $use_start );
	$first = sunshine_summary_first_send( strtotime( $case[1] . ' UTC' ) );
	spc_adm_check( $case[3], strtotime( $case[2] . ' UTC' ) === $first, gmdate( 'D Y-m-d H:i', $first ) . ' UTC' );
	remove_filter( 'pre_option_start_of_week', $use_start );
}
remove_filter( 'pre_option_timezone_string', $use_denver );

// A site that still has the old 8am UTC time gets it moved once, the next time Sunshine updates.
$use_denver = function () {
	return 'America/Denver';
};
add_filter( 'pre_option_timezone_string', $use_denver );
wp_clear_scheduled_hook( 'sunshine_send_summary' );
$old_time = strtotime( 'next sunday 8am UTC' );
wp_schedule_event( $old_time, 'weekly', 'sunshine_send_summary' );
delete_option( 'sunshine_summary_site_time' );
sunshine_schedule_events();
$next = wp_next_scheduled( 'sunshine_send_summary' );
spc_adm_check( 'an existing 8am UTC summary is moved to 8:00 site time', $next && '08:00' === wp_date( 'H:i', $next ), $next ? wp_date( 'D H:i T', $next ) : 'not scheduled' );

// Only once: a time changed after that (by hand or by a plugin) is left alone.
wp_clear_scheduled_hook( 'sunshine_send_summary' );
wp_schedule_event( $old_time, 'weekly', 'sunshine_send_summary' );
sunshine_schedule_events();
spc_adm_check( 'the move only happens once', wp_next_scheduled( 'sunshine_send_summary' ) === $old_time, wp_date( 'D H:i T', wp_next_scheduled( 'sunshine_send_summary' ) ) );
remove_filter( 'pre_option_timezone_string', $use_denver );

// Put it back as it was.
wp_clear_scheduled_hook( 'sunshine_send_summary' );
if ( $saved_time ) {
	wp_schedule_event( $saved_time, 'weekly', 'sunshine_send_summary' );
}
if ( false === $saved_flag ) {
	delete_option( 'sunshine_summary_site_time' );
} else {
	update_option( 'sunshine_summary_site_time', $saved_flag, false );
}

$t = $GLOBALS['spc_adm_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
