<?php
/**
 * Check if a Sunshine addon is active.
 *
 * @param string $addon The addon slug (e.g., 'volume-galleries', 'cloud-storage').
 * @return bool True if the addon plugin is active, false otherwise.
 */
function is_sunshine_addon_active( $addon ) {
	// Check if the plugin is actually installed and activated in WordPress.
	// Plugin path follows pattern: sunshine-{addon}/{addon}.php
	$plugin_path = 'sunshine-' . $addon . '/' . $addon . '.php';

	// Include plugin.php if not already loaded (needed for is_plugin_active).
	if ( ! function_exists( 'is_plugin_active' ) ) {
		include_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	return is_plugin_active( $plugin_path );

	// Original license-based check - commented out for later restoration.
	// if ( array_key_exists( $addon, SPC()->active_addons ) ) {
	// return true;
	// }
	// return false;
}

function sunshine_addon_activation( $file, $name, $item_id ) {

	$filename  = basename( $file, '.php' );
	$saved_key = SPC()->get_option( 'license_' . $filename );
	$plan_key  = sunshine_addon_get_license_key( $filename );

	// An add-on bought on its own keeps its own key. The plan key is used when there is none, or it no longer works.
	$keys = array();
	if ( $saved_key && ! SPC_License::is_plan_key( $saved_key ) ) {
		$keys[] = $saved_key;
	}
	if ( $plan_key ) {
		$keys[] = $plan_key;
	}

	if ( empty( $keys ) ) {
		/* translators: %s is the addon name */
		SPC()->notices->add_admin( 'sunshine_license_invalid_' . $filename, sprintf( __( 'Could not automatically retrieve the license key for %s', 'sunshine-photo-cart' ), $name ), 'error' );
		return;
	}

	foreach ( $keys as $i => $license_key ) {

		$license_data = SPC_License::api_request( 'activate_license', $license_key, $item_id );

		SPC_License::record_check( $filename, $license_data );

		if ( is_wp_error( $license_data ) ) {
			/* translators: %s is the error message */
			SPC()->notices->add_admin( 'sunshine_license_no_connection', sprintf( __( 'Your licenses could not be activated because your server failed to connect to SunshinePhotoCart.com: %s', 'sunshine-photo-cart' ), $license_data->get_error_message() ), 'error' );
			return;
		}

		// Save the first key's answer whatever it is. A later plan key only replaces it when the store accepts it.
		if ( 0 === $i || 'valid' === $license_data->license ) {
			SPC_License::save_activation( $filename, $license_key, $license_data );
		}

		if ( 'valid' === $license_data->license ) {
			break;
		}
	}

	// Tell WordPress to look for updates.
	set_site_transient( 'update_plugins', null );

}

function sunshine_addon_deactivation( $file, $name, $item_id ) {

	$filename    = basename( $file, '.php' );
	$license_key = SPC()->get_option( 'license_' . $filename );

	if ( empty( $license_key ) ) {
		return;
	}

	// A plan key is only cleared here. Deactivating it with the store would take the site off the whole plan.
	if ( ! SPC_License::is_plan_key( $license_key ) ) {
		$license_data = SPC_License::api_request( 'deactivate_license', $license_key, $item_id );
		if ( is_wp_error( $license_data ) ) {
			SPC()->notices->add_admin( $item_id . '_license_error', $license_data->get_error_message(), 'error' );
			return;
		}
	}

	SPC()->update_option( 'license_status_' . $filename, '' );
	SPC()->update_option( 'license_expiration_' . $filename, '' );

}

function sunshine_addon_get_license_key( $name ) {

	if ( empty( SPC()->plan ) || ! SPC()->plan->is_valid() ) {
		return false;
	}

	$pro_license_key = SPC()->plan->get_license_key();
	if ( empty( $pro_license_key ) ) {
		return false;
	}

	return $pro_license_key;

	// Get license data from sunshine website
	// No referrer: the server does not use it, and its firewall refuses any address containing "localhost".
	$url     = SUNSHINE_PHOTO_CART_STORE_URL . '/?sunshine_get_license&plugin=' . $name . '&license_key=' . $pro_license_key;
	$feed    = wp_remote_get( esc_url_raw( $url ) );
	$license = '';

	if ( ! is_wp_error( $feed ) ) {
		if ( isset( $feed['body'] ) && strlen( $feed['body'] ) > 0 ) {
			$license = wp_remote_retrieve_body( $feed );
		}
	}

	return $license;

}

function sunshine_addons_page() {

	$addons = sunshine_get_addon_data();
	add_thickbox();
	$current_plan = ( ! empty( SPC()->plan ) && SPC()->plan->is_valid() ) ? SPC()->plan->get_id() : 'free';
	?>
	<div class="wrap">
		<h1>Add-ons</h1>
		<?php
		$categories = array();
		foreach ( $addons as $addon ) {
			if ( ! empty( $addon['category'] ) ) {
				$categories[ $addon['category'] ] = $addon['category_name'];
			}
		}
		if ( ! empty( $categories ) ) {
			?>
		<p id="sunshine--addons--categories" class="sunshine--filters" data-boxes="#sunshine--addons">
			<a href="#all" data-category="all" class="active">All</a>
			<?php foreach ( $categories as $key => $name ) { ?>
				<a href="#<?php echo esc_attr( $key ); ?>" data-category="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $name ); ?></a>
			<?php } ?>
			<?php if ( $current_plan !== 'pro' ) { ?>
				<a href="#plus" data-plan="plus" class="sunshine--addons--plan-filter">Plus</a>
				<a href="#pro" data-plan="pro" class="sunshine--addons--plan-filter">Pro</a>
			<?php } ?>
		</p>
		<script>
		jQuery( '#sunshine--addons--categories a[data-plan]' ).on( 'click', function(){
			jQuery( '#sunshine--addons--categories a' ).removeClass( 'active' );
			jQuery( this ).addClass( 'active' );
			var plan = jQuery( this ).data( 'plan' );
			jQuery( '#sunshine--addons li' ).hide();
			if ( plan == 'pro' ) {
				jQuery( '#sunshine--addons li.plus, #sunshine--addons li.pro' ).show();
			} else {
				jQuery( '#sunshine--addons li.' + plan ).show();
			}
		});
		</script>
		<?php } ?>
		<ul id="sunshine--addons" class="sunshine--boxes <?php echo esc_attr( $current_plan ); ?>">
			<?php foreach ( $addons as $addon ) { ?>
				<li class="sunshine--box <?php echo esc_attr( $addon['plan'] ); ?>" data-category="<?php echo ( ! empty( $addon['category'] ) ) ? esc_attr( $addon['category'] ) : ''; ?>">
					<?php
					if (
						$current_plan == 'free'
						|| ( $current_plan == 'basic' && ( $addon['plan'] == 'plus' || $addon['plan'] == 'pro' ) )
						|| ( $current_plan == 'plus' && $addon['plan'] == 'pro' )
					) {
						/* translators: %s is the plan name */
						echo '<div class="sunshine--addon--needs-upgrade" data-addon="' . esc_attr( $addon['slug'] ) . '">' . esc_html( sprintf( __( 'Upgrade to %s', 'sunshine-photo-cart' ), $addon['plan'] ) ) . '</div>';
					}
					?>
					<div class="sunshine--box--content sunshine--addon--content">
						<h2>
							<img src="<?php echo esc_url( $addon['image'] ); ?>" alt="<?php echo esc_attr( $addon['title'] ); ?>" />
							<?php echo esc_html( $addon['title'] ); ?>
						 </h2>
						<p><?php echo esc_html( $addon['excerpt'] ); ?></p>
					</div>
					<div class="sunshine--box--actions sunshine--addon--actions">
						<?php
						// The Lightroom Plugin installs in Lightroom, not WordPress, so there is nothing here to switch on.
						if ( 'lightroom' === $addon['slug'] && sunshine_plan_covers_addon( $addon['plan'] ) ) {
							// No link for a user who isn't an administrator (their page has no license key), or when the store refuses the key.
							$download_url = ! empty( $addon['file'] ) ? $addon['file'] : 'https://www.sunshinephotocart.com/account/';
							?>
						<a href="<?php echo esc_url( $download_url ); ?>" target="_blank" class="button"><?php esc_html_e( 'Download', 'sunshine-photo-cart' ); ?></a>
						<a href="https://www.sunshinephotocart.com/docs/lightroom-plugin/?utm_source=plugin&utm_medium=link&utm_campaign=addons-list-setup" target="_blank"><?php esc_html_e( 'Setup guide', 'sunshine-photo-cart' ); ?></a>
						<?php } else { ?>
						<label class="sunshine-switch">
							  <input type="checkbox" name="addon" value="<?php echo esc_attr( $addon['slug'] ); ?>" class="<?php echo esc_attr( $addon['plan'] ); ?>" <?php checked( 1, is_sunshine_addon_active( $addon['slug'] ) ); ?> />
							  <span class="sunshine-switch-slider"></span>
						</label>
						<a href="<?php echo esc_url( $addon['url'] ); ?>?utm_source=plugin&utm_medium=link&utm_campaign=addons-list-more" target="_blank"><?php esc_html_e( 'Learn more', 'sunshine-photo-cart' ); ?></a>
						<?php } ?>
					</div>

					<div class="sunshine--addons--upgrade-modal" id="sunshine--addon--upgrade-modal--<?php echo esc_attr( $addon['slug'] ); ?>">
						<div class="sunshine--addons--upgrade-modal--overlay"></div>
						<div class="sunshine--addons--upgrade-modal--main">
							<div class="sunshine--addons--upgrade-modal--header">
								<div class="sunshine--addons--upgrade-modal--header--title">
									Upgrade to get <span><?php echo esc_html( $addon['title'] ); ?></span>
								</div>
							</div>
							<div class="sunshine--addons--upgrade-modal--content">
								<?php if ( $addon['plan'] == 'plus' ) { ?>
									<div class="sunshine--addons--upgrade-modal--plans">
										<div class="sunshine--addons--upgrade-modal--plan">
											<div class="sunshine--addons--upgrade-modal--content--title">
												<strong>GO PLUS</strong> for only <span>$149</span>
											</div>
											<div class="sunshine--addons--upgrade-modal--content--description">
												Get access to all Plus add-ons, including <?php echo esc_html( $addon['title'] ); ?>
											</div>
											<a href="https://www.sunshinephotocart.com/checkout?edd_action=add_to_cart&download_id=129771&utm_source=plugin&utm_medium=link&utm_campaign=addons-list-modal" target="_blank" class="button-primary large">Upgrade to PLUS</a><br /><br />
											<a href="https://www.sunshinephotocart.com/upgrade/?utm_source=plugin&utm_medium=link&utm_campaign=addons-list-modal" target="_blank">Learn more</a>
										</div>
										<div class="sunshine--addons--upgrade-modal--plan sunshine--addons--upgrade-modal--plan-pro">
											<div class="sunshine--addons--upgrade-modal--content--title">
												<strong>GO PRO</strong> for only <span>$249</span>
											</div>
											<div class="sunshine--addons--upgrade-modal--content--description">
												Get access to every add-on for huge savings
											</div>
											<a href="https://www.sunshinephotocart.com/checkout?edd_action=add_to_cart&download_id=44&utm_source=plugin&utm_medium=link&utm_campaign=addons-list-modal" target="_blank" class="button-primary large">Upgrade to PRO</a><br /><br />
											<a href="https://www.sunshinephotocart.com/upgrade/?utm_source=plugin&utm_medium=link&utm_campaign=addons-list-modal" target="_blank">Learn more</a>
										</div>
									</div>
									<!--<a href="<?php echo esc_url( admin_url( 'admin.php?page=sunshine&section=license&license_reminder' ) ); ?>">I already have a license</a>-->
								<?php } else { ?>
									<div class="sunshine--addons--upgrade-modal--content--title">
										<strong>GO PRO</strong> for only <span>$249</span>
									</div>
									<div class="sunshine--addons--upgrade-modal--content--description">
										Get access to every add-on, including <?php echo esc_html( $addon['title'] ); ?>, for huge savings compared to buying individually
									</div>
									<a href="https://www.sunshinephotocart.com/checkout?edd_action=add_to_cart&download_id=44&utm_source=plugin&utm_medium=link&utm_campaign=addons-list-modal" target="_blank" class="button-primary large">Upgrade to PRO</a><br /><br />
									<a href="https://www.sunshinephotocart.com/upgrade/?utm_source=plugin&utm_medium=link&utm_campaign=addons-list-modal" target="_blank">Learn more about Pro</a> |
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=sunshine&section=license&license_reminder' ) ); ?>">I already have a license</a>
								<?php } ?>
								<div class="sunshine--addons--upgrade-modal--content--divider">
									OR
								</div>
								<a href="https://www.sunshinephotocart.com/checkout?edd_action=add_to_cart&download_id=<?php echo esc_attr( $addon['id'] ); ?>&utm_source=plugin&utm_medium=link&utm_campaign=addons-list-modal" target="_blank" class="button-alt">Buy <?php echo esc_html( $addon['title'] ); ?> for $<?php echo esc_html( str_replace( '.00', '', $addon['price'] ) ); ?></a>
								<br /><br />
								<a href="#" class="sunshine--addons--upgrade-modal--close">Nevermind, I do not want to upgrade</a>
							</div>
						</div>
					</div>

				</li>
			<?php } ?>
		</ul>
	</div>

	<?php
}

if ( ! class_exists( 'Plugin_Upgrader', false ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
}

class Sunshine_Installer_Skin extends Plugin_Installer_Skin {
	public function header() {}

	public function footer() {}

	public function before() {}

	public function after() {}

	public function feedback( $string, ...$args ) {}
}

add_action( 'wp_ajax_sunshine_addon_toggle', 'sunshine_addon_toggle' );
function sunshine_addon_toggle() {

	if ( ! isset( $_REQUEST['addon_security'] ) || ! wp_verify_nonce( $_REQUEST['addon_security'], 'sunshine_addon_toggle' ) || ! current_user_can( 'sunshine_manage_options' ) ) {
		wp_send_json_error(
			array(
				'status' => 'failed',
				'reason' => __( 'Your session has expired. Please reload this page and try again.', 'sunshine-photo-cart' ),
			)
		);
	}

	$addon  = sanitize_text_field( $_REQUEST['addon'] );
	$plugin = 'sunshine-' . $addon . '/' . $addon . '.php';

	// Turning it off.
	if ( is_sunshine_addon_active( $addon ) ) {
		deactivate_plugins( $plugin );
		wp_send_json_success( array( 'status' => 'inactive' ) );
	}

	// Not on the site yet, so download and install it first.
	if ( is_wp_error( validate_plugin( $plugin ) ) ) {

		// Installing puts new code on the site, so it needs the same permission WordPress asks for.
		if ( ! current_user_can( 'install_plugins' ) ) {
			wp_send_json_error(
				array(
					'status' => 'failed',
					'reason' => __( 'You do not have permission to install plugins on this site. Ask an administrator to install this add-on.', 'sunshine-photo-cart' ),
				)
			);
		}

		$addon_item  = false;
		$addons_data = sunshine_get_addon_data( true );
		if ( ! empty( $addons_data ) ) {
			foreach ( $addons_data as $addons_data_item ) {
				if ( $addon === $addons_data_item['slug'] ) {
					$addon_item = $addons_data_item;
					break;
				}
			}
		}

		if ( empty( $addon_item ) || empty( $addon_item['file'] ) ) {
			SPC()->log( 'Addon install failed: no download available for slug=' . $addon );
			wp_send_json_error(
				array(
					'status' => 'failed',
					'reason' => __( 'No download is available for this add-on. Your license may not include it, or SunshinePhotoCart.com could not be reached.', 'sunshine-photo-cart' ),
				)
			);
		}

		$skin_args = array(
			'type'   => 'web',
			'title'  => $addon_item['title'],
			'plugin' => '',
			'api'    => null,
			'extra'  => null,
		);

		$skin     = new Sunshine_Installer_Skin( $skin_args );
		$upgrader = new Plugin_Upgrader( $skin );
		$install  = $upgrader->install( $addon_item['file'] );

		if ( true !== $install ) {

			if ( is_wp_error( $install ) ) {
				$reason = $install->get_error_message();
				$detail = sprintf( 'WP_Error code=%s message=%s', $install->get_error_code(), $install->get_error_message() );
			} elseif ( false === $install ) {
				$reason = __( 'WordPress could not write to your plugins folder, so this add-on could not be installed automatically. You can download it from your account and install it manually.', 'sunshine-photo-cart' );
				$detail = 'install returned false (likely filesystem not directly writable; FTP credentials would normally be requested)';
			} else {
				$reason = __( 'This add-on could not be installed.', 'sunshine-photo-cart' );
				$detail = 'install returned ' . var_export( $install, true );
			}

			SPC()->log( sprintf( 'Addon install failed: slug=%s, file=%s, %s', $addon, $addon_item['file'], $detail ) );

			wp_send_json_error(
				array(
					'status' => 'failed',
					'reason' => $reason,
				)
			);
		}
	}

	$activate = activate_plugins( $plugin );

	if ( is_wp_error( $activate ) ) {
		SPC()->log( sprintf( 'Addon activation failed: slug=%s, code=%s, message=%s', $addon, $activate->get_error_code(), $activate->get_error_message() ) );
		wp_send_json_error(
			array(
				'status' => 'failed',
				'reason' => $activate->get_error_message(),
			)
		);
	}

	wp_send_json_success( array( 'status' => 'active' ) );
}

/**
 * Check whether the current license plan includes an add-on of a given plan level.
 *
 * Mirrors the plan gating used to lock add-ons on the Add-ons screen.
 *
 * @param string $addon_plan The plan an add-on belongs to: basic, plus or pro.
 * @return bool
 */
function sunshine_plan_covers_addon( $addon_plan ) {
	$ranks   = array(
		'free'  => 0,
		'basic' => 1,
		'plus'  => 2,
		'pro'   => 3,
	);
	$current = ( ! empty( SPC()->plan ) && SPC()->plan->is_valid() ) ? SPC()->plan->get_id() : 'free';
	if ( ! isset( $ranks[ $current ] ) || ! isset( $ranks[ $addon_plan ] ) ) {
		return false;
	}
	return $ranks[ $current ] >= $ranks[ $addon_plan ];
}

add_action( 'sunshine_addon_check', 'sunshine_get_addon_data', 20 );
function sunshine_get_addon_data( $force = false ) {

	$license_key = ! empty( SPC()->plan ) ? SPC()->plan->get_license_key() : '';

	// The store's list depends on the license and the version asking, so a change to either gets a new list.
	$transient = 'sunshine_addons_data_' . md5( SUNSHINE_PHOTO_CART_VERSION . $license_key );
	$addons    = get_transient( $transient );

	if ( $force || empty( $addons ) ) {
		// No referrer: the server does not use it, and its firewall refuses any address containing "localhost".
		// lightroom_card: tells the store this version can show the Lightroom Plugin without an on/off switch.
		$url = SUNSHINE_PHOTO_CART_STORE_URL . '/?sunshine_addons_feed&lightroom_card=1&time=' . time();
		if ( ! empty( $license_key ) ) {
			$url = add_query_arg( 'license_key', $license_key, $url );
		}
		$feed = wp_remote_get( esc_url_raw( $url ) );

		if ( ! is_wp_error( $feed ) ) {
			if ( isset( $feed['body'] ) && strlen( $feed['body'] ) > 0 ) {
				$plugins           = array();
				$remote_data_items = json_decode( wp_remote_retrieve_body( $feed ) );
				if ( ! empty( $remote_data_items ) ) {
					$addons = array();
					foreach ( $remote_data_items as $remote_data_item ) {
						// if ( empty( $addon->file ) ) continue;
						$addons[] = array(
							'id'            => $remote_data_item->id,
							'title'         => $remote_data_item->title,
							'slug'          => $remote_data_item->slug,
							'file'          => $remote_data_item->file,
							'url'           => $remote_data_item->url,
							'plan'          => $remote_data_item->plan,
							'excerpt'       => $remote_data_item->excerpt,
							'price'         => $remote_data_item->price,
							'image'         => $remote_data_item->image,
							'category'      => $remote_data_item->category,
							'category_name' => $remote_data_item->category_name,
						);
					}
				}
				set_transient( $transient, $addons, DAY_IN_SECONDS * 3 );
			}
		}
	}

	return $addons;

}
