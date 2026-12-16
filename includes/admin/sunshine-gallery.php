<?php
class Sunshine_Admin_Meta_Boxes_Gallery extends Sunshine_Admin_Meta_Boxes {

	protected $post_type = 'sunshine-gallery';

	public function set_meta_boxes( $meta_boxes ) {
		$meta_boxes['sunshine-gallery'] = array(
			array(
				'id'       => 'sunshine-gallery-options', // Unique box id
				'name'     => __( 'Gallery Options', 'sunshine-photo-cart' ), // Label/name
				'context'  => 'advanced', // normal/side/advanced
				'priority' => 'high', // priority
			),
		);
		return $meta_boxes;
	}

	public function set_options( $options ) {

		$price_level_terms = get_terms(
			array(
				'taxonomy'   => 'sunshine-product-price-level',
				'hide_empty' => false,
			)
		);
		$price_levels      = array();
		foreach ( $price_level_terms as $price_level ) {
			$price_levels[ $price_level->term_id ] = $price_level->name;
		}

		$options['sunshine-gallery-options'] = array(
			'0'    => array(
				'id'     => 'images',
				'name'   => __( 'Images', 'sunshine-photo-cart' ) . ' (<span class="sunshine-gallery-image-count">0</span>)',
				'icon'   => SUNSHINE_PHOTO_CART_PATH . 'assets/images/icons/galleries.svg',
				'fields' => array(
					array(
						'id'   => 'gallery_images',
						'type' => 'gallery_images',
					),
				),
			),
			'1000' => array(
				'id'     => 'general',
				'name'   => __( 'General Options', 'sunshine-photo-cart' ),
				'icon'   => SUNSHINE_PHOTO_CART_PATH . 'assets/images/icons/settings.svg',
				'fields' => array(
					array(
						'id'            => 'status',
						'name'          => __( 'Gallery Type', 'sunshine-photo-cart' ),
						'type'          => 'radio',
						'default'       => 'default',
						'options'       => array(
							'default'  => __( 'Default', 'sunshine-photo-cart' ),
							'password' => __( 'Password Protected', 'sunshine-photo-cart' ),
							'private'  => __( 'Private (only specified users)', 'sunshine-photo-cart' ),
						),
						'documentation' => 'https://www.sunshinephotocart.com/docs/gallery-types/',
						'quick_edit'    => true,
						'bulk_edit'     => true,
					),
					array(
						'id'         => 'password',
						'name'       => __( 'Password/Access Code', 'sunshine-photo-cart' ),
						'type'       => 'text',
						'after'      => '<button type="button" id="sunshine-gallery-password-generate" class="button">' . __( 'Generate password', 'sunshine-photo-cart' ) . '</button>',
						'conditions' => array(
							array(
								'field'   => 'status',
								'compare' => '==',
								'value'   => 'password',
								'action'  => 'show',
							),
						),
						'quick_edit' => true,
					),
					array(
						'id'          => 'password_hint',
						'name'        => __( 'Password Hint', 'sunshine-photo-cart' ),
						'type'        => 'text',
						'quick_edit'  => true,
						'conditions'  => array(
							array(
								'field'   => 'status',
								'compare' => '==',
								'value'   => 'password',
								'action'  => 'show',
							),
						),
						'description' => __( 'Optionally include a hint for the password', 'sunshine-photo-cart' ),
					),
					array(
						'id'         => 'private_users',
						'name'       => __( 'Allowed Customers', 'sunshine-photo-cart' ),
						'type'       => 'users',
						'select2'    => true,
						'options'    => 'users',
						'quick_edit' => true,
						'bulk_edit'  => true,
						'conditions' => array(
							array(
								'field'   => 'status',
								'compare' => '==',
								'value'   => 'private',
								'action'  => 'show',
							),
						),
					),
					array(
						'id'            => 'access_type',
						'name'          => __( 'Access Type', 'sunshine-photo-cart' ),
						'type'          => 'radio',
						'options'       => array(
							''        => __( 'Default', 'sunshine-photo-cart' ),
							'account' => __( 'Registered and logged in', 'sunshine-photo-cart' ),
							'email'   => __( 'Provide email address', 'sunshine-photo-cart' ),
							'url'     => __( 'Direct URL', 'sunshine-photo-cart' ),
						),
						'documentation' => 'https://www.sunshinephotocart.com/docs/gallery-access-types/',
						'quick_edit'    => true,
						'bulk_edit'     => true,
						/*
						'conditions' => array(
							array(
								'field'         => 'access_type',
								'compare'       => '==',
								'value'         => 'email',
								'action'        => 'show',
								'action_target' => '#sunshine-admin-meta-box-tab-link-email',
							),
						),
						*/
					),
					array(
						'id'          => 'terms',
						'name'        => __( 'Terms', 'sunshine-photo-cart' ),
						'type'        => 'radio',
						'options'     => array(
							/* translators: %s is the site-wide setting for gallery terms, "Required" or "Not required" */
							''             => sprintf( __( 'Default (%s)', 'sunshine-photo-cart' ), SPC()->get_option( 'gallery_terms' ) ? __( 'Required', 'sunshine-photo-cart' ) : __( 'Not required', 'sunshine-photo-cart' ) ),
							'required'     => __( 'Required', 'sunshine-photo-cart' ),
							'not_required' => __( 'Not required', 'sunshine-photo-cart' ),
						),
						'description' => __( 'Ask visitors to agree to your gallery terms before they see the photos.', 'sunshine-photo-cart' ),
						'quick_edit'  => true,
						'bulk_edit'   => true,
					),
					array(
						'id'          => 'protection',
						'name'        => __( 'Image Protection', 'sunshine-photo-cart' ),
						'type'        => 'radio',
						'options'     => array(
							/* translators: %s is the site-wide setting for image protection, "On" or "Off" */
							''    => sprintf( __( 'Default (%s)', 'sunshine-photo-cart' ), SPC()->get_option( 'disable_right_click' ) ? __( 'On', 'sunshine-photo-cart' ) : __( 'Off', 'sunshine-photo-cart' ) ),
							'on'  => __( 'On', 'sunshine-photo-cart' ),
							'off' => __( 'Off', 'sunshine-photo-cart' ),
						),
						'description' => __( 'Show your notice when someone tries to take a screenshot, save or print, and use the other Image Protection settings.', 'sunshine-photo-cart' ),
						'quick_edit'  => true,
						'bulk_edit'   => true,
					),
					array(
						'id'            => 'end_date',
						'name'          => __( 'Expiration', 'sunshine-photo-cart' ),
						'type'          => 'date_time',
						'after'         => sunshine_gallery_reopen_field_html( isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0 ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
						'description'   => __( 'When will this gallery expire and no longer be accessible', 'sunshine-photo-cart' ),
						'documentation' => 'https://www.sunshinephotocart.com/docs/gallery-expiration/',
						'quick_edit'    => true,
						'bulk_edit'     => true,
					),
					array(
						'id'            => 'image_comments',
						'name'          => __( 'Comments', 'sunshine-photo-cart' ),
						'type'          => 'checkbox',
						'description'   => __( 'Allow comments on images in this gallery', 'sunshine-photo-cart' ),
						'documentation' => 'https://www.sunshinephotocart.com/docs/enable-comments-images-gallery/',
						'quick_edit'    => true,
						'bulk_edit'     => true,
					),
					array(
						'id'          => 'image_comments_approval',
						'name'        => __( 'Comments require approval', 'sunshine-photo-cart' ),
						'type'        => 'checkbox',
						'description' => __( 'Should comments require approval before being shown', 'sunshine-photo-cart' ),
						'quick_edit'  => true,
						'bulk_edit'   => true,
						'conditions'  => array(
							array(
								'field'   => 'image_comments',
								'compare' => '==',
								'value'   => '1',
								'action'  => 'show',
							),
						),
					),
					array(
						'id'          => 'disable_favorites',
						'name'        => __( 'Favorites', 'sunshine-photo-cart' ),
						'type'        => 'checkbox',
						'description' => __( 'Disable favorites for this gallery', 'sunshine-photo-cart' ),
						'quick_edit'  => true,
						'bulk_edit'   => true,
					),
					array(
						'id'          => 'allow_gallery_sharing',
						'name'        => __( 'Gallery Sharing', 'sunshine-photo-cart' ),
						'type'        => 'checkbox',
						'description' => __( 'Allow gallery sharing', 'sunshine-photo-cart' ),
						'quick_edit'  => true,
						'bulk_edit'   => true,
					),
					array(
						'id'          => 'allow_image_sharing',
						'name'        => __( 'Image Sharing', 'sunshine-photo-cart' ),
						'type'        => 'checkbox',
						'description' => __( 'Allow individual image sharing for this gallery', 'sunshine-photo-cart' ),
						'quick_edit'  => true,
						'bulk_edit'   => true,
					),
				),
			),
			'2000' => array(
				'id'     => 'products',
				'name'   => __( 'Products', 'sunshine-photo-cart' ),
				'icon'   => SUNSHINE_PHOTO_CART_PATH . 'assets/images/icons/product.svg',
				'fields' => array(
					1 => array(
						'id'          => 'disable_products',
						'name'        => __( 'Disable Products', 'sunshine-photo-cart' ),
						'type'        => 'checkbox',
						'description' => __( 'Users will not be able to purchase any products for this gallery', 'sunshine-photo-cart' ),
						'quick_edit'  => true,
						'bulk_edit'   => true,
						'conditions'  => array(
							array(
								'field'         => 'disable_products',
								'compare'       => '==',
								'value'         => '1',
								'action'        => 'hide',
								'action_target' => '#sunshine-admin-meta-box-tab-fields-products tr:not(#sunshine-meta-fields-disable_products)',
							),
						),
					),
					2 => array(
						'id'            => 'price_level',
						'name'          => __( 'Price Level', 'sunshine-photo-cart' ),
						'type'          => 'select',
						'options'       => $price_levels,
						// What a gallery with no level saved uses, see SPC_Gallery::get_price_level().
						'default'       => sunshine_get_default_price_level_id(),
						'documentation' => 'https://www.sunshinephotocart.com/docs/setting-up-price-levels/',
						'quick_edit'    => true,
						'bulk_edit'     => true,
						/*
						'upgrade'       => array(
							'addon' => 'price-levels',
							'label' => __( 'Upgrade to manage more price levels', 'sunshine-photo-cart' ),
							'url'   => '',
						),
						*/
					),
				),
			),
			'9000' => array(
				'id'     => 'email',
				'name'   => __( 'Emails', 'sunshine-photo-cart' ),
				'icon'   => SUNSHINE_PHOTO_CART_PATH . 'assets/images/icons/settings.svg',
				'fields' => array(
					array(
						'id'   => 'provided_emails',
						'name' => __( 'Provided Emails', 'sunshine-photo-cart' ),
						'type' => 'gallery_emails',
					),
				),
			),
			'9100' => array(
				'id'     => 'terms',
				'name'   => __( 'Terms Agreements', 'sunshine-photo-cart' ),
				'icon'   => SUNSHINE_PHOTO_CART_PATH . 'assets/images/icons/settings.svg',
				'fields' => array(
					array(
						'id'   => 'terms_agreements',
						'name' => __( 'Terms Agreements', 'sunshine-photo-cart' ),
						'type' => 'gallery_terms_agreements',
					),
				),
			),
			'9200' => array(
				'id'     => 'protection',
				'name'   => __( 'Protection Log', 'sunshine-photo-cart' ),
				'icon'   => SUNSHINE_PHOTO_CART_PATH . 'assets/images/icons/settings.svg',
				'fields' => array(
					array(
						'id'   => 'protection_log',
						'name' => __( 'Protection Log', 'sunshine-photo-cart' ),
						'type' => 'gallery_protection_log',
					),
				),
			),

		);

		return $options;
	}

	public function enqueue( $page ) {

		if ( get_post_type() != 'sunshine-gallery' ) {
			return;
		}

		wp_enqueue_script( 'plupload-all' );
		wp_enqueue_media();

	}

}

$GLOBALS['sunshine_admin_meta_boxes_gallery'] = new Sunshine_Admin_Meta_Boxes_Gallery();

// add_action( 'admin_head', 'sunshine_remove_add_media' );
function sunshine_remove_add_media() {
	if ( get_post_type() == 'sunshine-gallery' ) {
		remove_action( 'media_buttons', 'media_buttons' );
	}
}

add_filter( 'manage_edit-sunshine-gallery_columns', 'sunshine_galleries_columns', 10 );
function sunshine_galleries_columns( $columns ) {
	unset( $columns['date'] );
	unset( $columns['title'] );
	$columns['featured_image'] = '';
	$columns['title']          = __( 'Title', 'sunshine-photo-cart' );
	$columns['expires']        = __( 'Expires', 'sunshine-photo-cart' );
	$columns['images']         = __( 'Images', 'sunshine-photo-cart' );
	$columns['date']           = __( 'Date', 'sunshine-photo-cart' );
	return $columns;
}

add_action( 'manage_sunshine-gallery_posts_custom_column', 'sunshine_galleries_columns_content', 99, 2 );
function sunshine_galleries_columns_content( $column, $post_id ) {
	global $post;
	$gallery = sunshine_get_gallery( $post );
	switch ( $column ) {
		case 'featured_image':
			$gallery->featured_image();
			break;
		case 'images':
			echo esc_html( $gallery->get_image_count() );
			break;
		case 'expires':
			echo wp_kses_post( $gallery->get_expiration_date_formatted() );
			// is_expired() is always false for admins, so check the date itself.
			if ( $gallery->has_expiration_passed() ) {
				echo ' - <em>' . esc_html__( 'Expired', 'sunshine-photo-cart' ) . '</em>';
				if ( current_user_can( 'edit_post', $gallery->get_id() ) ) {
					echo '<br />' . sunshine_gallery_reopen_open_link( $gallery, __( 'Reopen', 'sunshine-photo-cart' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the function.
				}
			}
			break;
		case 'gallery_date':
			echo 'DATE';
			break;
		default:
			break;
	}
}

/* Custom Meta Box Field Display for gallery image upload */
add_action( 'sunshine_meta_gallery_images_display', 'sunshine_meta_gallery_images_display' );
function sunshine_meta_gallery_images_display() {
	global $post;
	$gallery      = sunshine_get_gallery( $post );
	$image_ids    = $gallery->get_image_ids();
	$total_images = $gallery->get_image_count();
	$images       = $gallery->get_images( array( 'posts_per_page' => apply_filters( 'sunshine_admin_gallery_images_load', 20 ) ) );
	$selected_dir = $gallery->get_image_directory();
	?>
<div id="sunshine-gallery-images-processing"><div class="status"></div></div>

<input type="hidden" name="selected_images" value="<?php echo esc_attr( join( ',', $image_ids ) ); ?>" />

<div id="sunshine-gallery-upload-container">

	<div id="plupload-upload-ui" class="hide-if-no-js">
		<div id="drag-drop-area">
			<div class="sunshine-drag-drop-inside">
			<p class="drag-drop-info">
				<span class="no-drag-drop"><?php esc_html_e( 'Drop files here', 'sunshine-photo-cart' ); ?> or </span><input id="plupload-browse-button" type="button" value="<?php esc_attr_e( 'Select Files from Computer', 'sunshine-photo-cart' ); ?>" class="button" />
				<br /><span class="recommend-size">
					<?php if ( SPC()->get_option( 'watermark_image' ) ) { ?>
						<br />
						<label class="sunshine-switch small">
						  <input type="checkbox" name="watermark" checked />
						  <span class="sunshine-switch-slider small"></span>
						</label>
						<?php esc_html_e( 'Watermark images', 'sunshine-photo-cart' ); ?>
					<?php } ?>
					</span>
				</p>
				<hr />
				<?php
				$import_label = esc_html__( 'Import', 'sunshine-photo-cart' );
				if ( $selected_dir ) {
					// Count number of items in this directory and compare to how many are in the folder now.
					$folder_count  = sunshine_image_folder_count( sunshine_get_import_directory() . '/' . $selected_dir );
					$current_count = $gallery->get_image_count();
					if ( $folder_count > $current_count ) {
						$import_label = esc_html__( 'Update from folder', 'sunshine-photo-cart' );
						echo '<p id="sunshine-ftp-new-images" style="background: orange; color: #FFF; padding: 5px 20px;"><strong>' . esc_html__( 'New images are available in your FTP folder', 'sunshine-photo-cart' ) . '</strong></p>';
					}
				}
				?>
				<p class="import-info">
					<?php esc_html_e( 'FTP Folders', 'sunshine-photo-cart' ); ?>
					<select name="images_directory">
						<option value=""><?php esc_html_e( 'Select folder', 'sunshine-photo-cart' ); ?></option>
						<?php
						sunshine_directory_to_options( sunshine_get_import_directory(), $selected_dir );
						?>
					</select>
					<button class="button" id="import"><?php echo esc_html( $import_label ); ?></button> <a href="https://www.sunshinephotocart.com/docs/how-to-create-a-new-gallery-via-ftp/" target="_blank" class="dashicons dashicons-editor-help"></a>
				</p>
				<?php
				if ( $selected_dir && sunshine_source_watch_frequency() ) {
					$watch_added = get_post_meta( $gallery->get_id(), 'sunshine_source_watch_added', true );
					echo '<p class="import-info">';
					if ( ! empty( $watch_added['count'] ) ) {
						echo esc_html(
							sprintf(
								/* translators: 1: number of photos, 2: date and time of the last one */
								_n( 'Sunshine checks this gallery\'s folder for new photos. It has added %1$d photo, last on %2$s.', 'Sunshine checks this gallery\'s folder for new photos. It has added %1$d photos, last on %2$s.', (int) $watch_added['count'], 'sunshine-photo-cart' ),
								(int) $watch_added['count'],
								wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $watch_added['last'] )
							)
						);
					} else {
						esc_html_e( 'Sunshine checks this gallery\'s folder for new photos.', 'sunshine-photo-cart' );
					}
					echo '</p>';
				}
				?>
				<!-- JUST SO MANY ISSUES:
				1) Cannot have multiple URLs for a single image thus cannot be in multiple galleries
				2) If pulled in from outside a Sunshine gallery, we need to regenerate image for various sizes but don't want to remove outside image sizes so they still work wherever else the image is being used
				Just MUCH better to simply re-upload to this gallery than trying to move it over and have it work in original spot
				<hr />
				<p>
					<button class="button" id="media-browse-button"><?php esc_html_e( 'Choose from Media Library', 'sunshine-photo-cart' ); ?></button></a>
				</p>
				-->
			</div>
		</div>
	</div>

	<div id="sunshine-gallery-images">
		<ul id="sunshine-gallery-image-errors"></ul>
		<ul id="sunshine-gallery-image-list">
			<?php
			if ( ! empty( $images ) ) {
				foreach ( $images as $image ) {
					sunshine_admin_gallery_image_thumbnail( $image );
				}
			}
			?>
		</ul>
		<div id="sunshine-gallery-image-actions">
			<div id="sunshine-gallery-select-all"><a class="button" data-action="all"><?php esc_html_e( 'Select all images', 'sunshine-photo-cart' ); ?></a></div>
			<div id="sunshine-gallery-regenerate-images"><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-tools&tool=regenerate-images&sunshine_gallery=' . $post->ID ), 'sunshine_tool_regenerate-images' ) ); ?>"><?php esc_html_e( 'Regenerate all gallery images', 'sunshine-photo-cart' ); ?></a></div>
			<div id="sunshine-gallery-refresh-photo-details"><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-tools&tool=refresh-photo-details&sunshine_gallery=' . $post->ID ), 'sunshine_tool_refresh-photo-details' ) ); ?>"><?php esc_html_e( 'Refresh photo details', 'sunshine-photo-cart' ); ?></a></div>
			<div id="sunshine-gallery-delete-images" style="display: none;"><a class="button delete"><?php esc_html_e( 'Delete selected images', 'sunshine-photo-cart' ); ?></a><span class="spinner"></span></div>
		<?php
		if ( $total_images > 20 ) {
			echo '<div id="sunshine-gallery-load-more">';
			/* translators: %1$s is the number of images currently loaded, %2$s is the total number of images */
			echo sprintf( esc_html__( 'Showing %1$s of %2$s images', 'sunshine-photo-cart' ), '<span id="sunshine-gallery-images-loaded">20</span>', '<span class="sunshine-gallery-image-count">' . esc_html( $total_images ) . '</span>' );
			echo ' &mdash; ';
			/* translators: %s is a select dropdown with options for number of images to load */
			echo sprintf( esc_html__( 'Load %s more images', 'sunshine-photo-cart' ), '<select name="count"><option value="20">20</option><option value="50">50</option><option value="100">100</option><option value="999999999">All</option></select>' );
			echo ' <input type="button" name="loadmorego" id="sunshine-load-more-go" value="' . esc_attr__( 'GO', 'sunshine-photo-cart' ) . '" class="button" /> &nbsp;&nbsp;&nbsp; ';
			echo '</div>';
		}
		?>
		</div>
	</div>
	<script>
	jQuery(document).ready(function($) {

		var total_images = <?php echo esc_js( $total_images ); ?>;
		var image_ids = $( 'input[name="selected_images"]' ).val().split(',');
		var offset = 20;
		var count = 20;

		$( '#sunshine-load-more-go' ).on('click', function(){
			$( this ).html( '<?php echo esc_js( __( 'Loading', 'sunshine-photo-cart' ) ); ?> ' );
			count = parseInt( $( 'select[name="count"]' ).val() );
			var data = {
				action: 'sunshine_gallery_load_more',
				gallery_id: '<?php echo esc_js( $post->ID ); ?>',
				offset: offset,
				count: count,
				security: '<?php echo esc_js( wp_create_nonce( 'sunshine_gallery_load_more' ) ); ?>'
			};
			$.post(ajaxurl, data, function( response ) {
				if ( response.success ) {
					//$( this ).data( 'offset', ( offset + 20 ) );
					$( '#sunshine-gallery-image-list' ).append( response.data.image_html );
					offset = offset + count;
					if ( offset > total_images ) {
						$( '#sunshine-gallery-load-more' ).remove();
					}
					$( '#sunshine-gallery-images-loaded' ).html( offset );
				}
			});
			return false;
		});

		<?php if ( SPC()->get_option( 'image_order' ) == 'menu_order' ) { ?>
			var itemList = $( '#sunshine-gallery-image-list' );
			itemList.sortable({
				update: function(event, ui) {
					$('#sunshine-gallery-images-processing div.status').html('<?php echo esc_js( __( 'Saving image order...', 'sunshine-photo-cart' ) ); ?>');
					$('#sunshine-gallery-images-processing').show();
					var images = itemList.sortable('toArray').toString();
					opts = {
						url: ajaxurl,
						type: 'POST',
						async: true,
						cache: false,
						dataType: 'json',
						data:{
							action: 'sunshine_gallery_image_sort',
							images: images,
							gallery_id: '<?php echo esc_js( $gallery->get_id() ); ?>',
							security: '<?php echo esc_js( wp_create_nonce( 'sunshine_gallery_image_sort' ) ); ?>'
						},
						success: function(response) {
							$('#sunshine-gallery-images-processing').hide();
							return;
						},
						error: function(xhr,textStatus,e) {
							$('#sunshine-gallery-images-processing').hide();
							return;
						}
					};
					$.ajax(opts);
				}
			});
		<?php } ?>

		$( document ).on( 'click', 'a.sunshine-image-delete', function(){
			var image_id = $( this ).data( 'image-id' );
			var data = {
				action: 'sunshine_gallery_image_delete',
				image_id: image_id,
				gallery_id: '<?php echo esc_js( $gallery->get_id() ); ?>',
				security: '<?php echo esc_js( wp_create_nonce( 'sunshine_gallery_image_delete' ) ); ?>'
			};
			$.postq( 'sunshinedeleteimage', ajaxurl, data, function(response) {
				if ( response.success ) {
					total_images--;
					$( '.sunshine-gallery-image-count' ).html( total_images );
					$( 'li#image-' + image_id ).fadeOut();
					jQuery( document ).trigger( 'refresh_images' );
				} else {
					alert('<?php echo esc_js( __( 'Sorry, the image could not be deleted for some reason', 'sunshine-photo-cart' ) ); ?>');
				}
			}).fail( function() {
				alert('<?php echo esc_js( __( 'Sorry, the image could not be deleted for some reason', 'sunshine-photo-cart' ) ); ?>');
			});
			return false;
		});

		<?php
		$post_thumbnail_id = get_post_thumbnail_id( $post );
		if ( $post_thumbnail_id ) {
			?>
			$( 'li#image-<?php echo intval( $post_thumbnail_id ); ?>' ).addClass( 'featured' );
		<?php } ?>

		$( document ).on( 'click', 'a.sunshine-image-featured', function(){
			var image_id = $( this ).data( 'image-id' );
			var data = {
				action: 'sunshine_gallery_image_featured',
				gallery_id: '<?php echo esc_js( $post->ID ); ?>',
				image_id: image_id,
				security: '<?php echo esc_js( wp_create_nonce( 'sunshine_gallery_image_featured' ) ); ?>'
			};
			$.post( ajaxurl, data, function(response) {
				if ( response.success ) {
					$( '#sunshine-gallery-image-list li' ).removeClass( 'featured' );
					// Replace existing Featured Image thumbnail with this new one if it exists
					if ( response.data.image_url ) {
						$( 'li#image-' + image_id ).addClass( 'featured' );
						$( '.editor-post-featured-image__container img' ).attr( 'src', response.data.image_url );
					} else {
						$( '.editor-post-featured-image__container img' ).attr( 'src', '' );
					}
				} else {
					alert('<?php echo esc_js( __( 'Sorry, the image could not be set as featured', 'sunshine-photo-cart' ) ); ?>');
				}
			});
			return false;
		});

		// TODO: This isn't working and don't know why. Should remove the highlighted image in the list that is featured
		$( document ).on( 'click', '.editor-post-featured-image .is-destructive', function(){
			$( '#sunshine-gallery-image-list li' ).removeClass( 'featured' );
		});

		$( document ).on( 'click', '#sunshine-gallery-image-list li', function(){
			$( this ).toggleClass( 'selected' );
			// If total image count is > 0, show button to delete
			if ( $( '#sunshine-gallery-image-list li.selected' ).length > 0 ) {
				$( '#sunshine-gallery-delete-images' ).show();
			} else {
				$( '#sunshine-gallery-delete-images' ).hide();
			}
		});

		$( document ).on( 'click', '#sunshine-gallery-select-all a', function(){
			var select_action = $( this ).data( 'action' );
			if ( select_action == 'all' ) {
				$( '#sunshine-gallery-image-list li' ).each( function(){
					$( this ).addClass( 'selected' );
					$( '#sunshine-gallery-delete-images' ).show();
				});
				$( this ).data( 'action', 'none' ).html( '<?php echo esc_js( __( 'Select no images', 'sunshine-photo-cart' ) ); ?>' );
			} else {
				$( '#sunshine-gallery-image-list li' ).each( function(){
					$( this ).removeClass( 'selected' );
					$( '#sunshine-gallery-delete-images' ).hide();
				});
				$( this ).data( 'action', 'all' ).html( '<?php echo esc_js( __( 'Select all images', 'sunshine-photo-cart' ) ); ?>' );
			}
		});

		$( document ).on( 'click', '#sunshine-gallery-delete-images a', function(){
			$( '#sunshine-gallery-delete-images .spinner' ).addClass( 'is-active' );
			var delete_count = $( '#sunshine-gallery-image-list li.selected' ).length;
			var processed_delete_count = 0;
			var failed_delete_count = 0;
			$( '#sunshine-gallery-image-errors li.sunshine-gallery-delete-error' ).remove();
			$( '#sunshine-gallery-image-list li.selected' ).each( function(){
				var image_id = $( this ).data( 'image-id' );
				if ( image_id ) {
					var data = {
						action: 'sunshine_gallery_image_delete',
						image_id: image_id,
						gallery_id: '<?php echo esc_js( $gallery->get_id() ); ?>',
						security: '<?php echo esc_js( wp_create_nonce( 'sunshine_gallery_image_delete' ) ); ?>'
					};
					$.postq( 'sunshinedeleteimages', ajaxurl, data ).always( function( response, status ) {
						processed_delete_count++;
						if ( status === 'success' && response.success ) {
							total_images--;
							$( 'li#image-' + image_id ).removeClass( 'selected' ).fadeOut();
							jQuery( document ).trigger( 'refresh_images' );
						} else {
							failed_delete_count++;
						}
						if ( processed_delete_count >= delete_count ) {
							$( '#sunshine-gallery-delete-images .spinner' ).removeClass( 'is-active' );
							if ( failed_delete_count > 0 ) {
								// They stay selected, with the delete button in view, to try again.
								$( '<li class="sunshine-gallery-delete-error"/>' ).text( '<?php /* translators: %s is the number of photos */ echo esc_js( __( 'Photos that could not be deleted: %s. They are still selected, so you can try again.', 'sunshine-photo-cart' ) ); ?>'.replace( '%s', failed_delete_count ) ).appendTo( '#sunshine-gallery-image-errors' );
							} else {
								$( '#sunshine-gallery-delete-images' ).hide();
							}
						}
					});
				}
			});
			return false;
		});


		/**********
		UPLOADER
		**********/

		<?php
		$plupload_init = array(
			'runtimes'         => 'html5,silverlight,flash,html4',
			'browse_button'    => 'plupload-browse-button',
			'container'        => 'plupload-upload-ui',
			'drop_element'     => 'drag-drop-area',
			'file_data_name'   => 'sunshine_gallery_image',
			'multiple_queues'  => true,
			'max_file_size'    => wp_max_upload_size() . 'b',
			'url'              => admin_url( 'admin-ajax.php' ),
			// 'flash_swf_url'       => includes_url( 'js/plupload/plupload.flash.swf' ),
			// 'silverlight_xap_url' => includes_url( 'js/plupload/plupload.silverlight.xap' ),
			'filters'          => array(
				array(
					'title'      => __( 'Allowed Files', 'sunshine-photo-cart' ),
					'extensions' => join( ',', sunshine_allowed_file_extensions() ),
				),
			),
			'multipart'        => true,
			'urlstream_upload' => true,

			// additional post data to send to our ajax hook
			'multipart_params' => array(
				'security'   => wp_create_nonce( 'sunshine_gallery_upload' ),
				'action'     => 'sunshine_gallery_upload',            // the ajax action name
				'gallery_id' => $post->ID,
				'watermark'  => ( SPC()->get_option( 'watermark_image' ) ) ? 1 : 0,
			),
		);

		/**
		 * How many photos the gallery uploader sends to the server at once.
		 *
		 * If the server answers that it is busy, the uploader drops to one at a
		 * time for the rest of that upload.
		 *
		 * @param int $concurrency Photos sent at once. Default 3.
		 * @param int $gallery_id  Gallery being uploaded to.
		 */
		$upload_concurrency = max( 1, (int) apply_filters( 'sunshine_upload_concurrency', 3, $post->ID ) );
		?>

		// create the uploader and pass the config from above
		var uploader = new plupload.Uploader(<?php echo json_encode( $plupload_init ); ?>);
		uploader.init();

		// Make uploader globally accessible for addon plugins
		window.sunshineGalleryUploader = uploader;

		// ON watermark setting change.
		//uploader.settings.multipart_params.watermark = false;
		$( 'input[name="watermark"]' ).on( 'change', function () {
			if (!$(this).prop('checked')) {
				uploader.settings.multipart_params.watermark = 0;
			} else {
				uploader.settings.multipart_params.watermark = 1;
			}
		});

		// checks if browser supports drag and drop upload, makes some css adjustments if necessary
		uploader.bind('Init', function(up){
			var uploaddiv = $('#plupload-upload-ui');
			if( $(document.body).hasClass("mobile") ){
				uploaddiv.removeClass('drag-drop');
				$('#drag-drop-area').off('.wp-uploader');
			} else{
				uploaddiv.addClass('drag-drop');
					$('#drag-drop-area')
						.on('dragover.wp-uploader', function(){ uploaddiv.addClass('drag-over'); })
						.on('dragleave.wp-uploader drop.wp-uploader', function(){ uploaddiv.removeClass('drag-over'); });
			}

		});

		/*
		 * Plupload still picks the files: the browse button, drag and drop, the file
		 * type filter, and the FilesAdded event Video Sales uses to take videos out.
		 * Sending happens here instead, because Plupload only ever sends one file at
		 * a time and the server sits mostly idle while it waits.
		 */
		var upload_limit_default = <?php echo (int) $upload_concurrency; ?>;
		var upload_limit = upload_limit_default; // how many files are sent at once
		var upload_waiting = [];  // files not sent yet, in the order they were added
		var upload_sending = {};  // file id => file name, for the status line
		var upload_active = 0;    // files sent and not finished, retries included
		var upload_position = 0;  // each file's place in this upload, across every batch added while it runs
		var upload_done = [];     // { position, image_id } for each photo that made it in
		var current_image_count = 0;
		var upload_video_exts = ['mp4', 'mov', 'avi', 'wmv', 'flv', 'webm', 'mkv'];
		var upload_busy_statuses = [429, 502, 503, 504];
		var upload_max_retries = 3;
		var upload_max_waits = 70; // checks 10 seconds apart, a little longer than a request may run

		var upload_still_working = function( body ) {
			try {
				var result = JSON.parse( body );
				return !! ( result && false === result.success && result.data && result.data.still_working );
			} catch ( e ) {
				return false;
			}
		};

		var upload_pending = 0;   // files added but not yet in upload_waiting (see FilesAdded)
		var upload_retrying = 0;  // files waiting out a pause before they are sent again
		var upload_running = function() {
			return upload_active > 0 || upload_waiting.length > 0 || upload_pending > 0 || upload_retrying > 0;
		};

		var upload_status_line = function() {
			var names = $.map( upload_sending, function( name ) { return name; } );
			<?php /* translators: %s: names of the files being sent right now */ ?>
			var line = names.length ? ' ' + '<?php echo esc_js( __( 'Sending %s', 'sunshine-photo-cart' ) ); ?>'.replace( '%s', names.join( ', ' ) ) : '';
			$( '#sunshine-gallery-images-processing div.status span.current-file' ).text( line );
		};

		var upload_refused = [];  // messages for files Plupload turned away in this pick
		var upload_error = function( text ) {
			return $( '<li/>' ).text( text ).appendTo( '#sunshine-gallery-image-errors' );
		};

		// Photos finish out of order when several are sent at once. Put them back in
		// the order they were added: in the list on this screen, and on the server,
		// which keeps both the custom order and the upload dates in line with it.
		var upload_finish = function() {
			var finished = upload_done;
			upload_done = [];
			upload_position = 0;
			upload_limit = upload_limit_default;

			var complete = function() {
				// More files were added while the order was saving: that upload
				// owns the status box now.
				if ( upload_running() ) {
					return;
				}
				$( '#sunshine-gallery-images-processing div.status' ).html( 'Upload complete!' );
				$( '#sunshine-gallery-images-processing' ).addClass( 'success' ).delay( 1000 ).fadeOut( 400 );
				var elem = document.getElementById( 'sunshine-gallery-images' );
				elem.scrollTop = elem.scrollHeight;
			};

			if ( finished.length < 2 ) {
				complete();
				return;
			}

			finished.sort( function( a, b ) { return a.position - b.position; } );
			var image_ids = $.map( finished, function( item ) { return item.image_id; } );

			// Each new photo takes the spot of the one that finished in that place.
			var $slots = $( '#sunshine-gallery-image-list li' ).filter( function() {
				return image_ids.indexOf( parseInt( $( this ).data( 'image-id' ), 10 ) ) !== -1;
			});
			if ( $slots.length === image_ids.length ) {
				var markers = $slots.map( function() {
					return $( '<li style="display:none"></li>' ).insertBefore( this ).get( 0 );
				});
				$.each( image_ids, function( i, image_id ) {
					$( markers[ i ] ).replaceWith( $( '#image-' + image_id ) );
				});
			}

			$( '#sunshine-gallery-images-processing div.status' ).html( '<?php echo esc_js( __( 'Saving image order...', 'sunshine-photo-cart' ) ); ?>' );
			$.post( ajaxurl, {
				action: 'sunshine_gallery_upload_order',
				security: uploader.settings.multipart_params.security,
				gallery_id: uploader.settings.multipart_params.gallery_id,
				image_ids: image_ids.join( ',' )
			}).done( function( response ) {
				if ( ! response || response.success !== true ) {
					upload_error( '<?php echo esc_js( __( 'The new images were added, but their order could not be saved.', 'sunshine-photo-cart' ) ); ?>' );
				}
			}).fail( function() {
				upload_error( '<?php echo esc_js( __( 'The new images were added, but their order could not be saved.', 'sunshine-photo-cart' ) ); ?>' );
			}).always( complete );
		};

		var upload_next = function() {
			while ( upload_active < upload_limit && upload_waiting.length ) {
				upload_send( upload_waiting.shift() );
			}
			if ( ! upload_running() ) {
				upload_finish();
			}
		};

		var upload_reply = function( file, body ) {
			var result = null;
			try {
				result = JSON.parse( body );
			} catch ( e ) {
				result = null;
			}
			console.log( 'SUNSHINE: Upload reply:', file.name, result );
			if ( result && result.success === true && result.data.extra_file ) {
				// A file an add-on keeps that isn't a photo: say where it went.
				current_image_count++;
				$( '#sunshine-gallery-images-processing span.processed' ).html( current_image_count );
				upload_error( result.data.message ).addClass( 'sunshine-gallery-upload-note' );
			} else if ( result && result.success === true ) {
				current_image_count++;
				$( '#sunshine-gallery-images-processing span.processed' ).html( current_image_count );
				upload_done.push( { position: file._sunshine_position, image_id: parseInt( result.data.image_id, 10 ) } );
				if ( result.data.image_html ) {
					var image_ids = $( 'input[name="selected_images"]' ).val();
					$( 'input[name="selected_images"]' ).val( image_ids + ',' + result.data.image_id );
					$( '#sunshine-gallery-image-list' ).append( result.data.image_html );
					total_images++;
					jQuery( document ).trigger( 'refresh_images' );
				} else {
					$( '#sunshine-gallery-images ul#files' ).append(
						$('<li/>', {
							'id': 'image-' + result.data.image_id,
							text: file.name
						})
					);
				}
			} else if ( result && result.data && result.data.error ) {
				upload_error( file.name + ' could not be uploaded: ' + result.data.error );
			} else {
				<?php /* translators: %s: file name */ ?>
				upload_error( '<?php echo esc_js( __( '%s could not be uploaded: the server sent back an answer that was not understood.', 'sunshine-photo-cart' ) ); ?>'.replace( '%s', file.name ) );
			}
		};

		var upload_send = function( file ) {
			var tries = file._sunshine_tries || 0;
			var waits = file._sunshine_waits || 0;
			upload_active++;
			upload_sending[ file.id ] = file.name;
			upload_status_line();
			file.status = plupload.UPLOADING;

			var finish = function( status ) {
				file.status = status;
				delete upload_sending[ file.id ];
				upload_active--;
				upload_status_line();
				upload_next();
			};

			// Give up the spot while waiting, then go back to the front of the line,
			// so a file sent again also waits its turn.
			var upload_again_later = function( delay ) {
				upload_retrying++;
				finish( plupload.QUEUED );
				$( '#sunshine-gallery-images-processing div.status span.current-file' ).text( ' Retrying ' + file.name + '...' );
				setTimeout( function() {
					upload_retrying--;
					upload_waiting.unshift( file );
					upload_next();
				}, delay );
			};

			var attempt = function() {
				var native_file = file.getNative();
				if ( ! native_file ) {
					upload_error( file.name + ' could not be uploaded: ' + '<?php echo esc_js( __( 'This browser cannot send the file.', 'sunshine-photo-cart' ) ); ?>' );
					finish( plupload.FAILED );
					return;
				}

				// Same fields Plupload sent, so the upload handler and any add-on
				// watching it see the same request as before.
				var data = new FormData();
				$.each( uploader.settings.multipart_params, function( key, value ) {
					if ( 'sunshine_is_video' !== key ) {
						data.append( key, value );
					}
				});
				if ( upload_video_exts.indexOf( file.name.split( '.' ).pop().toLowerCase() ) !== -1 ) {
					data.append( 'sunshine_is_video', true );
				}
				// Same on every try of this file, so the server can tell a try apart from a new photo.
				data.append( 'sunshine_upload_id', file.id );
				data.append( 'name', file.name );
				data.append( uploader.settings.file_data_name, native_file, file.name );

				$.ajax({
					url: uploader.settings.url,
					type: 'POST',
					data: data,
					processData: false,
					contentType: false,
					dataType: 'text'
				}).done( function( body ) {
					// An earlier try of this file is still being added on the server.
					// Check back instead of adding it again.
					if ( upload_still_working( body ) && waits < upload_max_waits ) {
						waits++;
						file._sunshine_waits = waits;
						console.log( 'SUNSHINE: ' + file.name + ' is still being added from an earlier try, checking again soon' );
						upload_again_later( 10000 );
						return;
					}
					upload_reply( file, body );
					finish( plupload.DONE );
				}).fail( function( xhr ) {
					console.error( 'SUNSHINE: Upload error:', file.name, xhr.status );
					if ( upload_busy_statuses.indexOf( xhr.status ) !== -1 ) {
						// The server is too busy for several at once. Send the rest of
						// this upload one at a time, the way it always worked.
						if ( upload_limit > 1 ) {
							console.log( 'SUNSHINE: Server busy, sending one file at a time' );
							upload_limit = 1;
						}
						tries++;
						if ( tries <= upload_max_retries ) {
							var delay = 1000 * Math.pow( 2, tries - 1 ); // 1s, 2s, 4s
							console.log( 'SUNSHINE: Retrying ' + file.name + ' (attempt ' + tries + '/' + upload_max_retries + ') in ' + delay + 'ms' );
							file._sunshine_tries = tries;
							upload_again_later( delay );
							return;
						}
						upload_error( file.name + ': HTTP Error. (Your server could not process the image, contact your web host)' );
					} else {
						upload_error( file.name + ': HTTP Error. (' + xhr.status + ')' );
					}
					finish( plupload.FAILED );
				});
			};

			attempt();
		};

		uploader.bind( 'FilesAdded', function(up, files){
			var hundredmb = 100 * 1024 * 1024, max = parseInt(up.settings.max_file_size, 10);
			plupload.each(files, function(file){
				if ( max > hundredmb && file.size > hundredmb && up.runtime != 'html5' ){
					alert( 'Your file was too large' );
				}
			});

			if ( upload_running() ) {
				// Added while an upload is running: these join the end of it.
				var $total = $( '#sunshine-gallery-images-processing span.total-files' );
				$total.html( ( parseInt( $total.html(), 10 ) || 0 ) + files.length );
			} else {
				current_image_count = 0;
				$( '#sunshine-gallery-image-errors li' ).not( upload_refused ).remove();
				$( '#sunshine-gallery-images-processing').removeClass( 'success' );
				$( '#sunshine-gallery-images-processing div.status' ).html( 'Uploading <span class="processed">0</span> of <span class="total-files">' + files.length + '</span> files...<span class="current-file"></span>' );
				$( '#sunshine-gallery-images-processing' ).show();
			}

			upload_refused = [];

			up.refresh();
			// Wait a moment so the Video Sales FilesAdded handler can take videos out
			// first. Files still in Plupload's list after that are sent here.
			upload_pending += files.length;
			setTimeout( function() {
				upload_pending -= files.length;
				plupload.each( files, function( file ) {
					if ( ! up.getFile( file.id ) || file.status !== plupload.QUEUED ) {
						return;
					}
					upload_position++;
					file._sunshine_position = upload_position;
					upload_waiting.push( file );
				});
				upload_next();
			}, 50 );
		});

		// Plupload's own errors, like a file type the filter turned away. Upload
		// errors are handled where the file is sent.
		uploader.bind('Error', function(up, err) {
			console.error( 'SUNSHINE: Upload error:', err );
			if ( err.file ) {
				// Plupload turns a file away before FilesAdded, which clears the
				// error list when a new upload starts. Kept apart so it survives that.
				upload_refused.push( upload_error( err.file.name + ': ' + err.message + ' (' + err.code + ')' ).get( 0 ) );
			}
		});

		/**********
		IMPORTING FOLDER
		**********/
		// Set once lean loading has asked for an import to be sent again with every
		// plugin. Every later request of the import then asks for every plugin too.
		var sunshine_import_retried_full = false;
		var sunshine_import_full_flags = function( data ) {
			if ( sunshine_import_retried_full ) {
				data.sunshine_full_load = 1;
				data.sunshine_full_retry = 1;
			}
			return data;
		};

		$( document ).on( 'click', '#import', function(){
			var $directoryOption = $( 'select[name="images_directory"] option:selected' );
			var selected_directory = $directoryOption.val();
			if ( ! selected_directory ) {
				return false;
			}
			var processed_images = 0;
			$( '#sunshine-gallery-images-processing').removeClass( 'success' );
			$( '#sunshine-gallery-image-errors' ).html( '' );
			$( '#sunshine-gallery-images-processing div.status' ).html( 'Uploading <span class="processed">0</span> of <span class="total-files">0</span> files...<span class="current-file"></span>' );
			$( '#sunshine-gallery-images-processing' ).show();

			var watermark = $( 'input[name="watermark"]' ).prop( 'checked' );

			var request_data = {
				'action': 'sunshine_gallery_import_list',
				'gallery_id': <?php echo esc_js( $post->ID ); ?>,
				'dir': selected_directory,
				'security': '<?php echo esc_js( wp_create_nonce( 'sunshine_gallery_import' ) ); ?>'
			};

			$.post( ajaxurl, sunshine_import_full_flags( request_data ) )
				.done( function( response ) {
					// Refused with plugins left out: lean loading has paused itself, so
					// sending it again loads every plugin.
					if ( response.success !== true && response.data && response.data.retry_full && ! sunshine_import_retried_full ) {
						sunshine_import_retried_full = true;
						$( '#import' ).trigger( 'click' );
						return;
					}
					if ( response.success !== true || ! response.data || ! response.data.files || ! response.data.files.length ) {
						$( '#sunshine-gallery-image-errors' ).append( '<li><?php echo esc_js( __( 'No importable images were found in the selected folder.', 'sunshine-photo-cart' ) ); ?></li>' );
						$( '#sunshine-gallery-images-processing div.status span.current-file' ).html( 'ERROR' );
						return;
					}

					var import_files = response.data.files;
					var images_to_upload = import_files.length;
					$( '#sunshine-gallery-images-processing div.status span.total-files' ).html( images_to_upload );

					// Each request brings in as many photos as it can, then says
					// where the next one should pick up.
					var one_at_a_time = false;
					var import_run = Date.now().toString( 36 ) + Math.random().toString( 36 ).slice( 2, 8 );
					var import_batch = function( item_number ) {
						var data = {
							'action': 'sunshine_gallery_import',
							'gallery_id': <?php echo esc_js( $post->ID ); ?>,
							'dir': selected_directory,
							'item_number': item_number,
							'single': one_at_a_time ? 1 : 0,
							'import_run': import_run,
							'watermark': ( watermark ) ? 1 : 0,
							'security': '<?php echo esc_js( wp_create_nonce( 'sunshine_gallery_import' ) ); ?>'
						};

						$.post( ajaxurl, sunshine_import_full_flags( data ), function( response ) {
							if ( response.success !== true && response.data && response.data.retry_full && ! sunshine_import_retried_full ) {
								sunshine_import_retried_full = true;
								import_batch( item_number );
								return;
							}
							if ( response.success !== true ) {
								$( '#sunshine-gallery-image-errors' ).append( $( '<li/>' ).text( response.data && response.data.message ? response.data.message : '<?php echo esc_js( __( 'The import stopped.', 'sunshine-photo-cart' ) ); ?>' ) );
								$( '#sunshine-gallery-images-processing div.status' ).text( '<?php echo esc_js( __( 'The import stopped before every photo was brought in.', 'sunshine-photo-cart' ) ); ?>' );
								$( document ).trigger( 'refresh_images' );
								return;
							}

							// An earlier request is still finishing. Give it a moment.
							if ( response.data.busy ) {
								setTimeout( function() {
									import_batch( response.data.next_item );
								}, 5000 );
								return;
							}

							$.each( response.data.results, function( i, result ) {
								if ( result.success === true ) {
									$( '#sunshine-gallery-images-processing div.status span.current-file' ).html( result.file_name + ' uploaded' );
									if ( result.image_html ) {
										$( '#sunshine-gallery-image-list' ).append( result.image_html );
									} else {
										$( '#sunshine-gallery-images ul#files' ).append(
											$('<li/>', {
												'id': 'image-' + result.image_id,
												html: result.file_name
											})
										);
									}
									total_images++;
								} else {
									$( '#sunshine-gallery-image-errors' ).append( '<li>' + result.file + ' could not be imported: ' + result.error + '</li>' );
									$( '#sunshine-gallery-images-processing div.status span.current-file' ).html( result.file + ' not imported: ' + result.error );
								}
								processed_images++;
							});

							$( '#sunshine-gallery-images-processing span.processed' ).html( processed_images );
							$( document ).trigger( 'refresh_images' );

							if ( response.data.done ) {
								import_finished();
							} else {
								import_batch( response.data.next_item );
							}
						}).fail( function( jqXHR ) {
							// A batch stopped part way, so it is not known which photo
							// caused it. Go back over it one photo at a time.
							if ( ! one_at_a_time ) {
								one_at_a_time = true;
								import_batch( item_number );
								return;
							}
							var file_name = import_files[ item_number - 1 ];
							var $error_item = $( '<li/>' );
							$error_item.append( $( '<strong/>' ).text( file_name ) );
							if ( jqXHR.status === 500 || jqXHR.status === 0 ) {
								$error_item.append( document.createTextNode( ': <?php echo esc_js( __( 'The image did not fully upload because it is too large for your server to handle. Thumbnails and watermarks may not have been applied.', 'sunshine-photo-cart' ) ); ?>' ) );
							} else {
								$error_item.append( document.createTextNode( ': ' + jqXHR.status + ' ' + jqXHR.statusText ) );
							}
							$( '#sunshine-gallery-image-errors' ).append( $error_item );
							$( '#sunshine-gallery-images-processing div.status span.current-file' ).html( file_name + ' failed' );
							processed_images++;
							$( '#sunshine-gallery-images-processing span.processed' ).html( processed_images );
							if ( item_number < import_files.length ) {
								import_batch( item_number + 1 );
							} else {
								import_finished();
							}
						});
					};

					var import_finished = function() {
						$( '#sunshine-ftp-new-images' ).hide();
						$( '#sunshine-gallery-images-processing div.status' ).html( 'Image import complete!' );
						$( '#sunshine-gallery-images-processing' ).addClass( 'success' ).delay( 2000 ).fadeOut( 400 );
						$( document ).trigger( 'refresh_images' );
					};

					import_batch( 1 );
				} )
				.fail( function() {
					$( '#sunshine-gallery-image-errors' ).append( '<li><?php echo esc_js( __( 'Unable to inspect the selected directory before import. Please try again.', 'sunshine-photo-cart' ) ); ?></li>' );
					$( '#sunshine-gallery-images-processing div.status span.current-file' ).html( 'ERROR' );
				} );

			return false;
		});


		/**********
		REFRESHING IMAGES ACTION
		**********/
		$( document ).on( 'refresh_images', function() {

			$( 'input[name="selected_images"]' ).val( image_ids.join( ',' ) );
			$( '.sunshine-gallery-image-count' ).html( total_images );
			if ( total_images > 0 ) {
				$( '#sunshine-gallery-select-all' ).show();
			} else {
				$( '#sunshine-gallery-select-all' ).hide();
			}

		});

		$( document ).trigger( 'refresh_images' );

   });
  </script>

	<?php
}

function sunshine_admin_gallery_image_thumbnail( $image, $echo = true ) {

	if ( is_numeric( $image ) ) {
		$image = sunshine_get_image( $image );
	}

	$processing = sunshine_image_is_awaiting_processing( $image->get_id() );
	$failed     = $processing && sunshine_image_processing_failed( $image->get_id() );

	$html  = '<li id="image-' . esc_attr( $image->get_id() ) . '" data-image-id="' . esc_attr( $image->get_id() ) . '"' . ( $processing ? ' class="sunshine-image-processing"' : '' ) . '>';
	$html .= '<div class="sunshine-image-container"><img src="' . $image->get_image_url() . '" data-image-id="' . esc_attr( $image->get_id() ) . '" alt="" />';
	if ( $processing ) {
		$label = $failed ? __( 'Processing failed', 'sunshine-photo-cart' ) : __( 'Processing', 'sunshine-photo-cart' );
		$html .= '<span class="sunshine-image-processing-label">' . esc_html( $label ) . '</span>';
	}
	$html .= '</div>';
	$html .= '<span class="sunshine-image-actions">';
	$html .= '<a href="post.php?post=' . esc_attr( $image->get_id() ) . '&action=edit" class="sunshine-image-edit dashicons dashicons-edit"  data-image-id="' . esc_attr( $image->get_id() ) . '" target="_blank"></a> ';
	$html .= '<a href="#" class="sunshine-image-delete dashicons dashicons-trash remove" data-image-id="' . esc_attr( $image->get_id() ) . '"></a> ';
	$html .= '<a href="#" class="sunshine-image-featured dashicons dashicons-star-filled" data-image-id="' . esc_attr( $image->get_id() ) . '"></a> ';
	$html .= '</span>';
	$html .= '<span class="sunshine-image-name">' . esc_html( $image->get_name( 'filename' ) ) . '</span>';
	$html  = apply_filters( 'sunshine_admin_gallery_image_item', $html, $image );
	$html .= '</li>';

	if ( $echo ) {
		echo wp_kses_post( $html );
		return;
	}
	return $html;

}

/**
 * Stop a gallery admin request unless the current user may edit this gallery.
 *
 * @param int $gallery_id Gallery ID.
 * @return SPC_Gallery The gallery, when the user may edit it.
 */
function sunshine_admin_gallery_ajax_check( $gallery_id ) {
	$gallery_id = intval( $gallery_id );
	if ( ! $gallery_id || 'sunshine-gallery' !== get_post_type( $gallery_id ) || ! current_user_can( 'edit_post', $gallery_id ) ) {
		wp_send_json_error( array( 'error' => __( 'You do not have permission to edit this gallery', 'sunshine-photo-cart' ) ) );
	}
	return sunshine_get_gallery( $gallery_id );
}

add_action( 'wp_ajax_sunshine_gallery_upload', 'sunshine_gallery_admin_ajax_upload' );
function sunshine_gallery_admin_ajax_upload() {

	check_ajax_referer( 'sunshine_gallery_upload', 'security' );

	// Skip if this is a video (handled by video sales addon)
	if ( isset( $_POST['sunshine_is_video'] ) && $_POST['sunshine_is_video'] ) {
		SPC()->log( 'CORE: Skipping - video detected, handled by addon' );
		return;
	}

	// Log the start of upload process
	SPC()->log( 'CORE: Starting image upload process' );

	if ( ! isset( $_FILES['sunshine_gallery_image'] ) ) {
		SPC()->log( 'CORE: Error: No file uploaded' );
		wp_send_json_error(
			array(
				'error' => __( 'No file was uploaded', 'sunshine-photo-cart' ),
			)
		);
		return;
	}

	$file = $_FILES['sunshine_gallery_image'];

	// Log file details
	SPC()->log(
		sprintf(
			'CORE: Uploading file: %s, Size: %s, Type: %s',
			$file['name'],
			size_format( $file['size'] ),
			$file['type']
		)
	);

	// Check if it's a video file
	$file_type        = wp_check_filetype( basename( $file['name'] ) );
	$video_extensions = array( 'mp4', 'mov', 'avi', 'wmv', 'flv', 'webm', 'mkv' );
	if ( in_array( strtolower( $file_type['ext'] ), $video_extensions ) ) {
		SPC()->log( 'CORE: Video file detected but sunshine_is_video flag not set. File extension: ' . $file_type['ext'] );
	}

	$result         = array();
	$result['file'] = sanitize_file_name( $file['name'] );

	$file_info               = wp_check_filetype( basename( $_FILES['sunshine_gallery_image']['name'] ) );
	$allowed_file_extensions = sunshine_allowed_file_extensions();

	if ( empty( $file_info['ext'] ) || ! in_array( strtolower( $file_info['ext'] ), $allowed_file_extensions ) ) {
		SPC()->log( sprintf( 'Error: Invalid file type - %s', $file_info['ext'] ) );
		$result['error'] = __( 'Invalid file type', 'sunshine-photo-cart' );
		wp_send_json_error( $result );
		return;
	}

	$gallery_id = intval( $_POST['gallery_id'] );
	sunshine_admin_gallery_ajax_check( $gallery_id );
	if ( ! current_user_can( 'upload_files' ) ) {
		wp_send_json_error( array( 'error' => __( 'You do not have permission to upload files', 'sunshine-photo-cart' ) ) );
	}

	// The uploader sends a photo again when the server took too long to answer.
	// The web server stops waiting, but PHP usually keeps going and adds the photo,
	// so sending it again would add it twice. Every try of a file carries the same
	// upload ID: a try that comes while the first is still working is told to check
	// back, and a try that finds the photo already in the gallery answers with it.
	$upload_id = isset( $_POST['sunshine_upload_id'] ) ? sanitize_key( wp_unslash( $_POST['sunshine_upload_id'] ) ) : '';
	if ( $upload_id ) {
		// Held until this request ends. As long as an upload request may run.
		if ( ! sunshine_import_lock( 'upload_' . $gallery_id . '_' . $upload_id, 11 * MINUTE_IN_SECONDS ) ) {
			wp_send_json_error(
				array(
					'still_working' => true,
					'error'         => __( 'The server is still adding this photo from an earlier try. Check the gallery before sending it again.', 'sunshine-photo-cart' ),
				)
			);
		}
		// The photo is saved before its sizes are made and it joins the gallery, so
		// only a photo in the gallery is done. One that isn't is left from a try that
		// stopped partway: remove it and add the photo again.
		$existing = sunshine_gallery_find_uploaded_image( $gallery_id, $upload_id );
		if ( $existing && in_array( $existing, array_map( 'intval', sunshine_get_gallery( $gallery_id )->get_image_ids() ), true ) ) {
			wp_send_json_success(
				array(
					'image_id'      => $existing,
					'file_name'     => basename( get_attached_file( $existing ) ),
					'image_html'    => sunshine_admin_gallery_image_thumbnail( $existing, false ),
					'already_added' => true,
				)
			);
		}
		if ( $existing ) {
			SPC()->log( sprintf( 'CORE: Removing photo %d left from an earlier try that stopped partway', $existing ) );
			wp_delete_attachment( $existing, true );
		}
		$tag_upload = function ( $attachment_id ) use ( &$tag_upload, $upload_id, $gallery_id ) {
			if ( (int) wp_get_post_parent_id( $attachment_id ) === $gallery_id ) {
				add_post_meta( $attachment_id, '_sunshine_upload_id', $upload_id, true );
				remove_action( 'add_attachment', $tag_upload );
			}
		};
		add_action( 'add_attachment', $tag_upload );
	}

	sunshine_doing_upload( $gallery_id );

	// Several photos can arrive for the same gallery at once. Picking a file name
	// that isn't taken and moving the file in is one step per photo, or two photos
	// could pick the same name and one would replace the other. Two requests also
	// can't both make the gallery's folder. It only takes a moment; making the
	// image sizes after it still runs side by side.
	$file_lock = 'gallery_files_' . $gallery_id;
	$file_locked = sunshine_import_lock_wait( $file_lock );

	// Check upload directory permissions
	$upload_dir = wp_upload_dir();
	if ( ! wp_is_writable( $upload_dir['path'] ) ) {
		SPC()->log( sprintf( 'Error: Upload directory not writable - %s', $upload_dir['path'] ) );
		wp_send_json_error(
			array(
				'error' => __( 'Upload directory is not writable', 'sunshine-photo-cart' ),
				'file'  => $file['name'],
			)
		);
		return;
	}

	// Log memory usage
	SPC()->log( sprintf( 'Memory usage before upload: %s', size_format( memory_get_usage( true ) ) ) );

	try {
		$file_upload = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				'action'    => 'sunshine_gallery_upload',
			)
		);

		if ( $file_locked ) {
			sunshine_import_unlock( $file_lock );
		}

		if ( isset( $file_upload['error'] ) ) {
			SPC()->log( sprintf( 'Upload error: %s', $file_upload['error'] ) );
			wp_send_json_error( array( 'error' => $file_upload['error'] ) );
			return;
		}

		SPC()->log( 'File upload successful' );

		$post_parent_id = intval( $_POST['gallery_id'] );

		// Only add images to the gallery as attachment
		if ( strpos( $file_upload['type'], 'image' ) !== false ) {
			try {
				sunshine_insert_gallery_image( $file_upload['file'], $post_parent_id, 'json', intval( $_POST['watermark'] ) );
				SPC()->log( 'Image successfully added to gallery' );
			} catch ( Exception $e ) {
				SPC()->log( sprintf( 'Error adding image to gallery: %s', $e->getMessage() ) );
				wp_send_json_error( array( 'error' => $e->getMessage() ) );
				return;
			}
		} else {
			// Not a photo, but an add-on allows its file type (Digital Downloads sends a PDF along
			// with the photo of the same name), so the file stays with the gallery's files.
			$file_name = wp_basename( $file_upload['file'] );
			SPC()->log( 'CORE: Saved a file that is not an image: ' . $file_name );
			wp_send_json_success(
				array(
					'extra_file' => true,
					'file_name'  => $file_name,
					/* translators: %s is the file name */
					'message'    => sprintf( __( '%s was saved with this gallery\'s files. It is not a photo, so it is not shown with the photos.', 'sunshine-photo-cart' ), $file_name ),
				)
			);
		}

		// Log final memory usage
		SPC()->log( sprintf( 'Memory usage after upload: %s', size_format( memory_get_usage( true ) ) ) );

	} catch ( Exception $e ) {
		SPC()->log( sprintf( 'Unexpected error during upload: %s', $e->getMessage() ) );
		wp_send_json_error( array( 'error' => $e->getMessage() ) );
		return;
	}
}

/**
 * Find the photo a gallery upload already added, by the upload ID its file was sent with.
 *
 * @param int    $gallery_id Gallery the photo was sent to.
 * @param string $upload_id  The uploader's ID for that file, the same on every try.
 * @return int Attachment ID, or 0 when that file hasn't been added.
 */
function sunshine_gallery_find_uploaded_image( $gallery_id, $upload_id ) {
	$found = get_posts(
		array(
			'post_type'        => 'attachment',
			'post_status'      => 'any',
			'post_parent'      => $gallery_id,
			'meta_key'         => '_sunshine_upload_id',
			'meta_value'       => $upload_id,
			'fields'           => 'ids',
			'posts_per_page'   => 1,
			'suppress_filters' => true,
		)
	);
	return $found ? (int) $found[0] : 0;
}

add_action( 'wp_ajax_sunshine_gallery_upload_order', 'sunshine_gallery_admin_ajax_upload_order' );
/**
 * Put the photos of one upload back in the order they were added.
 *
 * The gallery uploader sends several photos at once, so they finish out of
 * order. When the upload is done it sends the new photos here in the order they
 * were added.
 */
function sunshine_gallery_admin_ajax_upload_order() {

	check_ajax_referer( 'sunshine_gallery_upload', 'security' );

	$gallery = sunshine_admin_gallery_ajax_check( isset( $_POST['gallery_id'] ) ? absint( $_POST['gallery_id'] ) : 0 );
	if ( ! current_user_can( 'upload_files' ) ) {
		wp_send_json_error( array( 'error' => __( 'You do not have permission to upload files', 'sunshine-photo-cart' ) ) );
	}

	$image_ids = isset( $_POST['image_ids'] ) ? explode( ',', sanitize_text_field( wp_unslash( $_POST['image_ids'] ) ) ) : array();
	$gallery->order_added_images( $image_ids );

	wp_send_json_success();
}

function sunshine_insert_gallery_image( $file_path, $gallery_id, $result = 'json', $watermark = true ) {

	// A customer's print crop must never become a gallery photo, however it got here.
	$refused = sunshine_print_crop_refusal( $file_path );
	if ( $refused ) {
		wp_delete_file( $file_path );
		if ( 'json' === $result ) {
			wp_send_json_error( array( 'error' => $refused->get_error_message() ) );
		}
		return $refused;
	}

	$file_type          = wp_check_filetype( $file_path );
	$file_name          = basename( $file_path );
	$original_file_name = $file_name; // Store original for title processing

	// Generate a single random string to append to the file name and all sizes
	if ( SPC()->get_option( 'use_secure_file_names' ) ) {
		$random_string = wp_generate_password( 24, false );
		$info          = pathinfo( $file_name );
		$new_file_name = $info['filename'] . '-' . $random_string . '.' . $info['extension'];
		$new_file_path = str_replace( $file_name, $new_file_name, $file_path );

		// Rename the original file on the server
		$rename_result = rename( $file_path, $new_file_path );
		if ( $rename_result ) {
			SPC()->log( 'Main file renamed with secure file name' );
			$file_path = $new_file_path;
			$file_name = basename( $new_file_path ); // Update file_name after rename
		}
	}

	// Use the original filename (without extension) for the post_title
	$post_title = preg_replace( '/\.[^.]+$/', '', $original_file_name );

	// Adds file as attachment to WordPress
	$attachment_id = wp_insert_attachment(
		array(
			'post_mime_type' => $file_type['type'],
			'post_title'     => $post_title,
			'post_content'   => '',
			'post_status'    => 'inherit',
			'comment_status' => 'inherit',
			'ping_status'    => 'inherit',
			// 'menu_order' => $menu_order
		),
		$file_path,
		$gallery_id
	);

	if ( ! is_wp_error( $attachment_id ) ) {

		// Use meta value to store all image IDs for gallery
		$gallery = sunshine_get_gallery( $gallery_id );

		// Set global path marker so EWWW background optimization bypass can detect sunshine images
		$GLOBALS['sunshine_current_upload_path'] = $file_path;

		$delay_processing = SPC()->get_option( 'delay_image_processing' );

		// If delay processing is enabled, skip full metadata generation and create minimal metadata only
		if ( $delay_processing ) {
			// Set global flag to prevent image size generation
			$GLOBALS['sunshine_delaying_image_processing'] = true;

			// Add filters to prevent intermediate image sizes from being generated
			add_filter( 'intermediate_image_sizes_advanced', '__return_empty_array', 999 );
			add_filter( 'fallback_intermediate_image_sizes', '__return_empty_array', 999 );
			add_filter( 'image_make_intermediate_size', '__return_false', 999 );

			// Prevent WP Offload Media from uploading during initial upload
			if ( function_exists( 'as3cf_get_attachment_url' ) ) {
				add_filter( 'as3cf_pre_update_attachment_metadata', 'sunshine_delay_s3_offload', 10, 4 );
			}

			// Generate minimal metadata (dimensions, file info) without intermediate sizes
			// This avoids the overhead of wp_generate_attachment_metadata() which still processes images even when sizes are prevented
			$attachment_image_meta = array();
			$image_size            = @getimagesize( $file_path );

			if ( $image_size ) {
				$attachment_image_meta['width']  = $image_size[0];
				$attachment_image_meta['height'] = $image_size[1];
				$upload_dir                      = wp_upload_dir();
				$attachment_image_meta['file']   = str_replace( $upload_dir['basedir'] . '/', '', $file_path );
			}

			$attachment_image_meta['image_meta'] = wp_read_image_metadata( $file_path );
			if ( ! is_array( $attachment_image_meta['image_meta'] ) ) {
				$attachment_image_meta['image_meta'] = array();
			}
			$attachment_image_meta['sizes'] = array(); // No sizes yet
		} else {
			// Normal processing - generate full metadata including intermediate sizes
			sunshine_offload_media_wait( $attachment_id );
			$attachment_image_meta = wp_generate_attachment_metadata( $attachment_id, $file_path );

			// Ensure intermediate sizes exist even when the image is smaller than the target size.
			$attachment_image_meta = sunshine_ensure_intermediate_sizes( $attachment_id, $attachment_image_meta, $file_path );
		}

		// Background processing names the sizes once it has made them.
		if ( ! $delay_processing ) {
			$attachment_image_meta = sunshine_secure_intermediate_file_names( $attachment_image_meta, $file_path );
		}

		$attachment_image_meta = sunshine_apply_image_meta( $attachment_id, $attachment_image_meta['image_meta'], $attachment_image_meta );
		add_post_meta( $attachment_id, 'sunshine_file_name', $original_file_name );
		$apply_watermark = ( ! empty( $watermark ) ) ? 1 : 0;
		add_post_meta( $attachment_id, 'sunshine_watermark', $apply_watermark );

		$attachment_meta_data = wp_update_attachment_metadata( $attachment_id, $attachment_image_meta );

		// If delay processing is enabled, queue for background processing
		if ( $delay_processing ) {
			// Get the background processing instance
			if ( isset( $GLOBALS['sunshine_background_processing'] ) ) {
				$background_processing = $GLOBALS['sunshine_background_processing'];
			} else {
				$background_processing                     = new SPC_Background_Processing();
				$GLOBALS['sunshine_background_processing'] = $background_processing;
				// Manually trigger init to ensure it's initialized (needed for AJAX requests)
				$background_processing->init();
			}

			$process_images = $background_processing->get_process_images();
			if ( $process_images ) {
				$process_images->push_to_queue(
					array(
						'attachment_id' => $attachment_id,
						'file_path'     => $file_path,
						'watermark'     => $apply_watermark,
					)
				);
				// Hide it until processing finishes, so nobody is served the
				// untouched original in the meantime. This marker is also what tells
				// the gallery it still has work outstanding.
				sunshine_image_mark_processing( $attachment_id );
				$process_images->save();
				$process_images->dispatch();
				SPC()->log( 'Delay Processing: Queued attachment ' . $attachment_id . ' for background processing' );
			}

			// Remove filters and global flag AFTER dispatch completes (dispatch may trigger image processing)
			remove_filter( 'intermediate_image_sizes_advanced', '__return_empty_array', 999 );
			remove_filter( 'fallback_intermediate_image_sizes', '__return_empty_array', 999 );
			remove_filter( 'image_make_intermediate_size', '__return_false', 999 );
			if ( function_exists( 'as3cf_get_attachment_url' ) ) {
				remove_filter( 'as3cf_pre_update_attachment_metadata', 'sunshine_delay_s3_offload', 10 );
			}
			unset( $GLOBALS['sunshine_delaying_image_processing'] );
		} else {
			// Process immediately as before
			do_action( 'sunshine_after_image_process', $attachment_id, $file_path, $apply_watermark );
		}

		unset( $GLOBALS['sunshine_current_upload_path'] );

		$image_ids = $gallery->add_image_id( $attachment_id );

		// Every route an image can take into a gallery -- admin upload, FTP import,
		// Bulk Galleries, the API -- comes through here, so this is the one place that
		// needs to know the gallery has changed.
		sunshine_gallery_image_added( $gallery_id );

		$return = array(
			'image_id'   => $attachment_id,
			'file_name'  => $file_name,
			'image_html' => sunshine_admin_gallery_image_thumbnail( $attachment_id, false ),
		);

		if ( 'data' === $result ) {
			return $return;
		} elseif ( 'json' === $result ) {
			wp_send_json_success( $return );
		} else {
			return $attachment_id;
		}
	}

	return false;

}

add_action( 'wp_ajax_sunshine_gallery_image_sort', 'sunshine_gallery_image_sort' );
function sunshine_gallery_image_sort() {

	check_ajax_referer( 'sunshine_gallery_image_sort', 'security' );

	$images           = sanitize_text_field( $_POST['images'] );
	$images           = str_replace( 'image-', '', $images );
	$sorted_image_ids = explode( ',', $images );

	$gallery = sunshine_admin_gallery_ajax_check( $_POST['gallery_id'] );

	// The image ids passed are only what is currently visible. There could be more in the gallery because of pagination.
	// So we are only going to rebuild the same amount of gallery image ids that are passsed.

	// Take a turn with uploads that may be adding to the list right now.
	$locked = $gallery->lock_image_ids();

	// Get image ids first.
	wp_cache_delete( $gallery->get_id(), 'post_meta' );
	$existing_image_ids = $gallery->get_image_ids();

	// Sorting can only reorder images already in this gallery, never add others to it.
	$sorted_image_ids = array_values( array_intersect( array_map( 'intval', $sorted_image_ids ), array_map( 'intval', (array) $existing_image_ids ) ) );

	// Count how many image ids we were sent.
	$sorted_image_count = count( $sorted_image_ids );

	// Chop off that number of image ids from the start of the existing list.
	$existing_image_ids = array_slice( $existing_image_ids, $sorted_image_count );

	// Add the new list to the start of the existing list.
	$final_image_ids = array_merge( $sorted_image_ids, $existing_image_ids );

	$gallery->set_image_ids( $final_image_ids );

	if ( $locked ) {
		sunshine_import_unlock( 'gallery_images_' . $gallery->get_id() );
	}

	wp_send_json_success();
}

add_action( 'wp_ajax_sunshine_gallery_load_more', 'sunshine_gallery_load_more' );
function sunshine_gallery_load_more() {

	check_ajax_referer( 'sunshine_gallery_load_more', 'security' );

	$gallery = sunshine_admin_gallery_ajax_check( $_POST['gallery_id'] );
	$images  = $gallery->get_images(
		array(
			'posts_per_page' => intval( $_POST['count'] ),
			'offset'         => intval( $_POST['offset'] ),
		)
	);
	if ( empty( $images ) ) {
		wp_send_json_error();
	}
	$image_html = '';
	foreach ( $images as $image ) {
		$image_html .= sunshine_admin_gallery_image_thumbnail( $image, false );
	}
	wp_send_json_success(
		array(
			'image_html' => $image_html,
		)
	);
}


add_action( 'wp_ajax_sunshine_gallery_image_delete', 'sunshine_gallery_image_delete' );
function sunshine_gallery_image_delete() {

	check_ajax_referer( 'sunshine_gallery_image_delete', 'security' );

	$image_id   = intval( $_POST['image_id'] );
	$gallery_id = intval( $_POST['gallery_id'] );
	if ( ! empty( $image_id ) && ! empty( $gallery_id ) ) {
		$gallery = sunshine_admin_gallery_ajax_check( $gallery_id );
		$result  = $gallery->delete_image( $image_id );
		// Trying again after a delete that was stopped partway: the photo may already be gone.
		if ( $result || ! get_post( $image_id ) ) {
			wp_send_json_success( array( 'image_id' => $image_id ) );
		}
	}
	wp_send_json_error();
}

add_action( 'wp_ajax_sunshine_gallery_image_featured', 'sunshine_gallery_image_featured' );
function sunshine_gallery_image_featured() {

	check_ajax_referer( 'sunshine_gallery_image_featured', 'security' );

	$image_id   = intval( $_POST['image_id'] );
	$gallery_id = intval( $_POST['gallery_id'] );
	if ( ! empty( $image_id ) && ! empty( $gallery_id ) ) {
		sunshine_admin_gallery_ajax_check( $gallery_id );
		$current_post_thumbnail_id = get_post_thumbnail_id( $gallery_id );
		if ( $image_id == $current_post_thumbnail_id ) {
			delete_post_thumbnail( $gallery_id );
			// The gallery now uses its first image as the cover, which may not have the cover size yet.
			sunshine_make_cover_size_image( $gallery_id );
			wp_send_json_success(
				array(
					'image_id'  => $image_id,
					'image_url' => '',
				)
			);
		} elseif ( set_post_thumbnail( $gallery_id, $image_id ) ) {
			sunshine_make_cover_size_image( $gallery_id );
			wp_send_json_success(
				array(
					'image_id'  => $image_id,
					'image_url' => wp_get_attachment_image_url( $image_id, 'sunshine-thumbnail' ),
				)
			);
		}
	}
	wp_send_json_error();
}

add_filter( 'sunshine_meta_gallery_images_validate', 'sunshine_meta_gallery_images_unique' );
function sunshine_meta_gallery_images_unique( $image_ids ) {
	return $image_ids;
}

// Attempt to not have an image uploaded as Featured Image automatically be part of the gallery
add_filter( 'wp_insert_attachment_data', 'sunshine_featured_image_upload_situation', 10, 2 );
function sunshine_featured_image_upload_situation( $data, $postarr ) {
	// `get_current_screen()` is admin-only — bail when this filter fires
	// outside the admin (e.g. during REST or CLI uploads, where there is no
	// async-upload screen to detect anyway).
	if ( ! function_exists( 'get_current_screen' ) ) {
		return $data;
	}
	$screen = get_current_screen();
	if ( $screen && isset( $_POST['action'] ) && $_POST['action'] == 'upload-attachment' && $screen->id == 'async-upload' ) {
		if ( ! empty( $data['post_parent'] ) && get_post_type( $data['post_parent'] ) == 'sunshine-gallery' ) {
			$data['post_parent'] = 0;
		}
	}
	return $data;
}

/*************
IMPORTING FROM FTP FOLDER
 **************/

function sunshine_directory_to_options( $path = __DIR__, $selected_dir = '', $level = 0 ) {
	$items = scandir( $path );
	if ( ! empty( $items ) ) {
		foreach ( $items as $item ) {
			if ( is_numeric( $item ) || is_numeric( str_replace( '-download', '', $item ) ) ) {
				continue; // Skip number folders, those were created by Sunshine
			}
			if ( strpos( $item, '.' ) === 0 ) {
				continue;
			}
			$fullpath = $path . '/' . $item;
			if ( is_dir( $fullpath ) ) {
				$count = sunshine_image_folder_count( $fullpath );
				// if ( $count > 0 ) {
					$name                   = str_repeat( '&nbsp;', $level * 3 ) . $item;
					$path_array             = array_reverse( explode( '/', $fullpath ) );
					$this_folder_path_array = array_slice( $path_array, 0, $level + 1 );
					$value                  = join( '/', array_reverse( $this_folder_path_array ) );
					/* translators: %d: number of photos in the folder */
					$count_label = sprintf( _n( '%d image', '%d images', $count, 'sunshine-photo-cart' ), $count );
					/**
					 * Filters the count shown in brackets after a folder name in the FTP folder list.
					 *
					 * @since 3.8.3
					 * @param string $count_label Default label: photos directly in this folder.
					 * @param string $fullpath    Full path to the folder.
					 * @param int    $count       Number of photos directly in this folder.
					 */
					$count_label = apply_filters( 'sunshine_directory_option_count_label', $count_label, $fullpath, $count );
					echo '<option value="' . esc_attr( $value ) . '" data-count="' . intval( $count ) . '" ' . selected( $selected_dir, $value, 0 ) . '>' . esc_html( $name ) . ' (' . esc_html( $count_label ) . ')</option>';
				// }
				sunshine_directory_to_options( $fullpath, $selected_dir, $level + 1 );
			}
		}
	}
}

add_action( 'wp_ajax_sunshine_gallery_import_list', 'sunshine_ajax_gallery_import_list' );
/**
 * Return the list of files available for import within a directory.
 *
 * @since 3.0
 * @return void
 */
function sunshine_ajax_gallery_import_list() {
	check_ajax_referer( 'sunshine_gallery_import', 'security' );

	if ( ! current_user_can( 'edit_sunshine_galleries' ) ) {
		// A left-out plugin may be what grants this permission on this site.
		if ( ! empty( $GLOBALS['sunshine_fast_imports_lean'] ) && function_exists( 'sunshine_fast_imports_needs_full_load' ) ) {
			sunshine_fast_imports_needs_full_load( 'no permission to import' );
		}
		wp_send_json_error(
			array(
				'message' => __( 'You do not have permission to import images.', 'sunshine-photo-cart' ),
			)
		);
	}

	$dir = ! empty( $_POST['dir'] ) ? sanitize_text_field( wp_unslash( $_POST['dir'] ) ) : '';
	if ( '' === $dir ) {
		wp_send_json_error(
			array(
				'message' => __( 'A directory must be selected before importing.', 'sunshine-photo-cart' ),
			)
		);
	}

	$folder = sunshine_validate_import_subdirectory( $dir );
	if ( false === $folder ) {
		wp_send_json_error(
			array(
				'message' => __( 'The selected directory is not available.', 'sunshine-photo-cart' ),
			)
		);
	}

	$images = sunshine_get_images_in_folder( $folder );
	if ( empty( $images ) ) {
		wp_send_json_success(
			array(
				'files' => array(),
			)
		);
	}

	$files = array_map( 'basename', $images );

	wp_send_json_success(
		array(
			'files' => array_values( $files ),
		)
	);
}

add_action( 'wp_ajax_sunshine_gallery_import', 'sunshine_ajax_gallery_import' );
function sunshine_ajax_gallery_import() {

	check_ajax_referer( 'sunshine_gallery_import', 'security' );

	if ( ! current_user_can( 'edit_sunshine_galleries' ) ) {
		// A left-out plugin may be what grants this permission on this site.
		if ( ! empty( $GLOBALS['sunshine_fast_imports_lean'] ) && function_exists( 'sunshine_fast_imports_needs_full_load' ) ) {
			sunshine_fast_imports_needs_full_load( 'no permission to import' );
		}
		wp_send_json_error(
			array(
				'message' => __( 'You do not have permission to import images.', 'sunshine-photo-cart' ),
			)
		);
	}

	$gallery_id  = intval( $_POST['gallery_id'] );
	$gallery     = sunshine_get_gallery( $gallery_id );
	$item_number = intval( $_POST['item_number'] );
	$dir         = isset( $_POST['dir'] ) ? sanitize_text_field( wp_unslash( $_POST['dir'] ) ) : '';
	$watermark   = ! empty( $_POST['watermark'] ) ? 1 : 0;

	// Photos brought in later from this folder follow the same choice.
	update_post_meta( $gallery_id, 'sunshine_import_watermark', $watermark );
	$single      = ! empty( $_POST['single'] );
	$import_run  = isset( $_POST['import_run'] ) ? sanitize_key( wp_unslash( $_POST['import_run'] ) ) : '';

	// A request the browser gave up on can still be running. Wait for it rather
	// than working on the same photos at the same time. Claimed before anything
	// else is read, so what follows is never from before that request finished.
	if ( ! sunshine_import_lock( 'ftp_' . $gallery_id ) ) {
		wp_send_json_success(
			array(
				'results'   => array(),
				'busy'      => true,
				'next_item' => $item_number,
				'done'      => false,
			)
		);
	}

	// Photos this import brought in that the browser may not have heard about.
	// Each one is kept until the browser asks for a later photo, which shows the
	// reply listing it arrived. A reply lost on the way (a dropped connection, a
	// proxy giving up) is then answered again, instead of the photos being
	// reported as already in the gallery.
	$unreported_key = 'sunshine_ftp_import_' . $gallery_id . '_' . $import_run;
	$unreported     = $import_run ? get_transient( $unreported_key ) : array();
	if ( ! is_array( $unreported ) ) {
		$unreported = array();
	}
	foreach ( $unreported as $name => $entry ) {
		if ( $entry['index'] < $item_number - 1 ) {
			unset( $unreported[ $name ] );
		}
	}

	$folder = sunshine_validate_import_subdirectory( $dir );

	// The last batch can clear the folder away ("delete images after import") and
	// still lose its reply. What it brought in is known, so answer with that.
	if ( false === $folder && ! empty( $unreported ) ) {
		$results = array();
		foreach ( $unreported as $name => $entry ) {
			$results[] = array(
				'success'    => true,
				'image_id'   => $entry['id'],
				'file_name'  => $name,
				'image_html' => sunshine_admin_gallery_image_thumbnail( $entry['id'], false ),
			);
		}
		wp_send_json_success(
			array(
				'results'   => $results,
				'next_item' => $item_number + count( $results ),
				'done'      => true,
			)
		);
	}

	if ( false === $folder ) {
		wp_send_json_error(
			array(
				'message' => __( 'The selected directory is not available.', 'sunshine-photo-cart' ),
			)
		);
	}

	$dir = ltrim( substr( $folder, strlen( wp_normalize_path( sunshine_get_import_directory() ) ) ), '/' );

	// File names already in the gallery, so a photo is not brought in twice. Read
	// in one query: looking each one up separately made every photo in a big
	// gallery slower than the one before it.
	// Only the names are read, a thousand photos at a time, so a gallery of tens
	// of thousands doesn't load every photo's saved details into memory.
	global $wpdb;
	$existing_file_names = array();
	$existing_image_ids  = array_filter( array_map( 'intval', (array) $gallery->get_image_ids() ) );
	foreach ( array_chunk( $existing_image_ids, 1000 ) as $chunk ) {
		$names = $wpdb->get_col( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = 'sunshine_file_name' AND post_id IN (" . implode( ',', $chunk ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- integers only.
		foreach ( $names as $name ) {
			$existing_file_names[ strtolower( (string) $name ) ] = true;
		}
	}

	// Same order and numbering as the list the browser was given.
	$images = array_values( (array) sunshine_get_images_in_folder( $folder ) );

	sunshine_doing_upload( $gallery_id );

	update_post_meta( $gallery_id, 'images_directory', $dir );

	// Bring in as many photos as fit in this request, starting at item_number.
	// After a request has failed, the browser asks for one at a time instead.
	$results = array();
	$batch   = sunshine_import_batch_start();
	$index   = max( 0, $item_number - 1 );
	$total   = count( $images );

	while ( $index < $total ) {

		$file_name = basename( $images[ $index ] );
		if ( isset( $unreported[ $file_name ] ) ) {
			$image_id  = $unreported[ $file_name ]['id'];
			$results[] = array(
				'success'    => true,
				'image_id'   => $image_id,
				'file_name'  => $file_name,
				'image_html' => sunshine_admin_gallery_image_thumbnail( $image_id, false ),
			);
		} else {
			$result    = sunshine_gallery_import_file( $images[ $index ], $gallery_id, $watermark, $existing_file_names );
			$results[] = $result;
			if ( $import_run && ! empty( $result['success'] ) ) {
				$unreported[ $file_name ] = array(
					'id'    => $result['image_id'],
					'index' => $index,
				);
				set_transient( $unreported_key, $unreported, HOUR_IN_SECONDS );
			}
		}
		++$index;

		if ( $single || ! sunshine_import_batch_has_time( $batch ) ) {
			break;
		}
	}

	// Save the list, now without what the browser has already received.
	if ( $import_run ) {
		if ( empty( $unreported ) ) {
			delete_transient( $unreported_key );
		} else {
			set_transient( $unreported_key, $unreported, HOUR_IN_SECONDS );
		}
	}

	$done = ( $index >= $total );
	$last = end( $results );

	// Only clear the folder once the last photo made it in, as it always has. A print
	// crop is never let in, so one that happens to come last doesn't keep the folder.
	$last_ok = ! empty( $last['success'] ) || ( isset( $last['code'] ) && 'sunshine_print_crop' === $last['code'] );
	if ( $done && $last_ok && SPC()->get_option( 'delete_images_folder' ) ) {

		foreach ( $images as $image_file_path ) {
			@unlink( $image_file_path ); // Delete the file
			SPC()->log( 'Deleting image after successful import from FTP folder: ' . $image_file_path );
		}

		if ( count( scandir( $folder ) ) == 2 ) { // scandir returns . and ..
			// Delete the folder.
			rmdir( $folder );
			SPC()->log( 'Deleting folder after successful import from FTP folder: ' . $folder );
		}
	}

	wp_send_json_success(
		array(
			'results'   => $results,
			'next_item' => $index + 1,
			'done'      => $done,
		)
	);

}

/**
 * Copy one photo from the FTP folder into a gallery.
 *
 * @param string $file_path           Photo in the FTP folder.
 * @param int    $gallery_id          Gallery to add it to.
 * @param int    $watermark           Whether to watermark it.
 * @param array  $existing_file_names Lowercased names already in the gallery, as keys. Updated in place.
 * @return array Result for the browser: success, then the image details or file and error.
 */
function sunshine_gallery_import_file( $file_path, $gallery_id, $watermark, &$existing_file_names ) {

	$file_name = basename( $file_path );

	if ( isset( $existing_file_names[ strtolower( $file_name ) ] ) ) {
		return array(
			'success' => false,
			'file'    => $file_name,
			'error'   => __( 'Already uploaded to gallery', 'sunshine-photo-cart' ),
		);
	}

	// Make sure we have a unique file name in the directory we are moving it to
	$upload_dir    = wp_upload_dir();
	$new_file_name = wp_unique_filename( $upload_dir['path'], $file_name );

	// copy the file to the uploads dir
	$new_file_path = $upload_dir['path'] . '/' . $new_file_name;
	if ( false === @copy( $file_path, $new_file_path ) ) {
		return array(
			'success' => false,
			'file'    => $file_name,
			/* translators: %s is the upload directory */
			'error'   => sprintf( __( 'The selected file could not be copied to %s.', 'sunshine-photo-cart' ), $upload_dir['path'] ),
		);
	}

	// Set correct file permissions
	$stat  = stat( dirname( $new_file_path ) );
	$perms = $stat['mode'] & 0000666;
	@ chmod( $new_file_path, $perms );

	$data = sunshine_insert_gallery_image( $new_file_path, $gallery_id, 'data', $watermark );

	if ( is_wp_error( $data ) ) {
		return array(
			'success' => false,
			'file'    => $file_name,
			'error'   => $data->get_error_message(),
			'code'    => $data->get_error_code(),
		);
	}

	if ( empty( $data ) ) {
		return array(
			'success' => false,
			'file'    => $file_name,
			'error'   => __( 'Could not be added to the gallery', 'sunshine-photo-cart' ),
		);
	}

	$existing_file_names[ strtolower( $file_name ) ] = true;

	return array_merge( array( 'success' => true ), $data );
}

add_action( 'sunshine_meta_gallery_emails_display', 'sunshine_meta_gallery_emails_display' );
function sunshine_meta_gallery_emails_display() {
	global $post;
	$gallery = sunshine_get_gallery( $post->ID );
	$emails  = $gallery->get_emails();
	if ( ! empty( $emails ) && is_array( $emails ) ) {
		echo wp_kses_post( join( '<br />', $emails ) );
	} else {
		esc_html_e( 'No emails collected yet', 'sunshine-photo-cart' );
	}
}

add_action( 'sunshine_meta_gallery_terms_agreements_display', 'sunshine_meta_gallery_terms_agreements_display' );
/**
 * Show who agreed to the gallery terms on the gallery edit screen.
 */
function sunshine_meta_gallery_terms_agreements_display() {
	global $post;
	$gallery    = sunshine_get_gallery( $post->ID );
	$agreements = $gallery->get_terms_agreements();
	echo '<p class="description">' . esc_html__( 'People who agreed while entering this gallery. Visitors agree once for all galleries, so someone who already agreed on another gallery is not asked again and is listed there instead.', 'sunshine-photo-cart' ) . '</p>';
	if ( empty( $agreements ) ) {
		esc_html_e( 'Nobody has agreed to the terms while entering this gallery yet', 'sunshine-photo-cart' );
		return;
	}
	echo wp_kses_post( sunshine_gallery_terms_agreements_table( $agreements ) );
}

/**
 * A table of gallery terms agreements, newest first, for the gallery and customer admin screens.
 *
 * @param array $agreements Agreement records.
 * @param bool  $show_gallery Add a column for the gallery (used on the customer screen).
 * @return string HTML.
 */
function sunshine_gallery_terms_agreements_table( $agreements, $show_gallery = false ) {
	$versions        = get_option( 'sunshine_gallery_terms_versions', array() );
	$current_version = sunshine_get_gallery_terms_version();
	usort(
		$agreements,
		function ( $a, $b ) {
			return $b['time'] <=> $a['time'];
		}
	);
	$html  = '<table class="widefat striped"><thead><tr>';
	$html .= '<th>' . esc_html__( 'Date', 'sunshine-photo-cart' ) . '</th>';
	$html .= '<th>' . esc_html__( 'Who', 'sunshine-photo-cart' ) . '</th>';
	if ( $show_gallery ) {
		$html .= '<th>' . esc_html__( 'Gallery', 'sunshine-photo-cart' ) . '</th>';
	}
	$html .= '<th>' . esc_html__( 'Terms', 'sunshine-photo-cart' ) . '</th>';
	$html .= '</tr></thead><tbody>';
	foreach ( $agreements as $agreement ) {
		$html .= '<tr><td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $agreement['time'] ) ) . '</td>';
		$who   = esc_html( $agreement['email'] );
		if ( ! empty( $agreement['user_id'] ) ) {
			$who = '<a href="' . esc_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers&customer=' . $agreement['user_id'] ) ) . '">' . $who . '</a>';
		}
		$html .= '<td>' . $who . '</td>';
		if ( $show_gallery ) {
			$gallery_name = get_the_title( $agreement['gallery_id'] );
			$html        .= '<td><a href="' . esc_url( admin_url( 'post.php?post=' . $agreement['gallery_id'] . '&action=edit' ) ) . '">' . esc_html( $gallery_name ) . '</a></td>';
		}
		$label = ( $agreement['version'] === $current_version ) ? __( 'Current terms', 'sunshine-photo-cart' ) : __( 'Earlier terms', 'sunshine-photo-cart' );
		$html .= '<td>';
		if ( ! empty( $versions[ $agreement['version'] ]['text'] ) ) {
			$html .= '<details><summary>' . esc_html( $label ) . '</summary>' . wp_kses_post( wpautop( $versions[ $agreement['version'] ]['text'] ) ) . '</details>';
		} else {
			$html .= esc_html( $label );
		}
		$html .= '</td></tr>';
	}
	$html .= '</tbody></table>';
	return $html;
}

add_action( 'sunshine_meta_gallery_protection_log_display', 'sunshine_meta_gallery_protection_log_display' );
/**
 * Show recorded screenshot, save and print attempts on the gallery edit screen.
 */
function sunshine_meta_gallery_protection_log_display() {
	global $post;
	$attempts = sunshine_get_protection_attempts(
		array(
			'gallery_id' => $post->ID,
			'limit'      => 500,
		)
	);
	if ( empty( $attempts ) ) {
		if ( SPC()->get_option( 'protection_log' ) ) {
			esc_html_e( 'Nobody has tried to take a screenshot, save or print photos in this gallery yet', 'sunshine-photo-cart' );
		} else {
			esc_html_e( 'Recording attempts is off. Turn on "Record attempts" in Settings > Galleries > Image Protection.', 'sunshine-photo-cart' );
		}
		return;
	}
	$total = sunshine_count_protection_attempts( array( 'gallery_id' => $post->ID ) );
	echo '<p>';
	if ( $total > count( $attempts ) ) {
		/* translators: %1$s is the total number of attempts, %2$s is how many are shown */
		echo esc_html( sprintf( __( '%1$s attempts in all. The newest %2$s are shown.', 'sunshine-photo-cart' ), number_format_i18n( $total ), number_format_i18n( count( $attempts ) ) ) );
	} else {
		/* translators: %s is the number of attempts */
		echo esc_html( sprintf( _n( '%s attempt', '%s attempts', $total, 'sunshine-photo-cart' ), number_format_i18n( $total ) ) );
	}
	echo ' <a href="' . esc_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-protection-log' ) ) . '">' . esc_html__( 'See all galleries', 'sunshine-photo-cart' ) . '</a>';
	echo '</p>';
	echo wp_kses_post( sunshine_protection_log_table( $attempts ) );
}

/**
 * The Protection Log page under the Sunshine menu: every recorded attempt, newest first.
 */
function sunshine_protection_log_page() {
	$per_page = 50;
	$paged    = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the page.
	$total    = sunshine_count_protection_attempts( array( 'all' => true ) );
	$attempts = sunshine_get_protection_attempts(
		array(
			'all'    => true,
			'limit'  => $per_page,
			'offset' => ( $paged - 1 ) * $per_page,
		)
	);
	$pages    = paginate_links(
		array(
			'base'    => add_query_arg( 'paged', '%#%' ),
			'format'  => '',
			'current' => $paged,
			'total'   => (int) ceil( $total / $per_page ),
		)
	);
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Protection Log', 'sunshine-photo-cart' ); ?></h1>
		<p>
			<?php
			echo esc_html__( 'Screenshot, save and print attempts in protected galleries, newest first.', 'sunshine-photo-cart' ) . ' ';
			/* translators: %s is a link to the help doc */
			printf( esc_html__( 'A record means a key or click was noticed, not that a screenshot was taken. %s', 'sunshine-photo-cart' ), '<a href="https://www.sunshinephotocart.com/docs/image-protection/" target="_blank">' . esc_html__( 'Learn more', 'sunshine-photo-cart' ) . '</a>' );
			?>
		</p>
		<?php if ( empty( $attempts ) ) { ?>
			<p><?php esc_html_e( 'Nobody has tried to take a screenshot, save or print photos yet', 'sunshine-photo-cart' ); ?></p>
		<?php } else { ?>
			<div class="tablenav top">
				<div class="tablenav-pages">
					<span class="displaying-num">
						<?php
						/* translators: %s is the number of attempts */
						echo esc_html( sprintf( _n( '%s attempt', '%s attempts', $total, 'sunshine-photo-cart' ), number_format_i18n( $total ) ) );
						?>
					</span>
					<?php echo wp_kses_post( (string) $pages ); ?>
				</div>
			</div>
			<?php echo wp_kses_post( sunshine_protection_log_table( $attempts, true ) ); ?>
			<div class="tablenav bottom">
				<div class="tablenav-pages"><?php echo wp_kses_post( (string) $pages ); ?></div>
			</div>
		<?php } ?>
	</div>
	<?php
}

/**
 * A table of recorded screenshot, save and print attempts, for the gallery and customer admin screens.
 *
 * @param array $attempts     Attempt records, newest first.
 * @param bool  $show_gallery Add a column for the gallery (used on the customer screen).
 * @return string HTML.
 */
function sunshine_protection_log_table( $attempts, $show_gallery = false ) {
	$types = sunshine_get_protection_attempt_types();
	$html  = '<table class="widefat striped"><thead><tr>';
	$html .= '<th>' . esc_html__( 'Date', 'sunshine-photo-cart' ) . '</th>';
	$html .= '<th>' . esc_html__( 'Who', 'sunshine-photo-cart' ) . '</th>';
	if ( $show_gallery ) {
		$html .= '<th>' . esc_html__( 'Gallery', 'sunshine-photo-cart' ) . '</th>';
	}
	$html .= '<th>' . esc_html__( 'Photo', 'sunshine-photo-cart' ) . '</th>';
	$html .= '<th>' . esc_html__( 'What', 'sunshine-photo-cart' ) . '</th>';
	$html .= '</tr></thead><tbody>';
	foreach ( $attempts as $attempt ) {
		$html .= '<tr><td>' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $attempt['time'] ) ) . '</td>';

		$who = $attempt['email'] ? esc_html( $attempt['email'] ) : esc_html__( 'Guest', 'sunshine-photo-cart' );
		if ( ! empty( $attempt['user_id'] ) ) {
			$who = '<a href="' . esc_url( admin_url( 'edit.php?post_type=sunshine-gallery&page=sunshine-customers&customer=' . $attempt['user_id'] ) ) . '">' . $who . '</a>';
		}
		if ( ! empty( $attempt['ip'] ) ) {
			$who .= '<br /><span class="description">' . esc_html( $attempt['ip'] ) . '</span>';
		}
		$html .= '<td>' . $who . '</td>';

		if ( $show_gallery ) {
			$html .= '<td>';
			if ( $attempt['gallery_id'] && get_post( $attempt['gallery_id'] ) ) {
				$html .= '<a href="' . esc_url( admin_url( 'post.php?post=' . $attempt['gallery_id'] . '&action=edit' ) ) . '">' . esc_html( get_the_title( $attempt['gallery_id'] ) ) . '</a>';
			} else {
				$html .= '&mdash;';
			}
			$html .= '</td>';
		}

		$html .= '<td>';
		if ( $attempt['image_id'] && get_post( $attempt['image_id'] ) ) {
			$html .= '<a href="' . esc_url( get_permalink( $attempt['image_id'] ) ) . '" target="_blank">' . esc_html( get_the_title( $attempt['image_id'] ) ) . '</a>';
		} else {
			$html .= '&mdash;';
		}
		$html .= '</td>';

		$html .= '<td>' . esc_html( isset( $types[ $attempt['type'] ] ) ? $types[ $attempt['type'] ] : $attempt['type'] ) . '</td></tr>';
	}
	$html .= '</tbody></table>';
	return $html;
}

// Can't get this to work with regeneration, so hold off for now.
// add_filter( 'wp_generate_attachment_metadata', 'sunshine_unique_image_filenames', 10, 2 );
function sunshine_unique_image_filenames( $metadata, $attachment_id ) {

	if ( SPC()->get_option( 'unique_filenames' ) && ( ! isset( $_POST['action'] ) || $_POST['action'] != 'sunshine_regenerate_image' ) ) {

		$file      = get_attached_file( $attachment_id );
		$pathinfo  = pathinfo( $file );
		$dirname   = $pathinfo['dirname'];
		$ext       = $pathinfo['extension'];
		$uploads   = wp_upload_dir();
		$base_name = basename( $file, '.' . $ext );

		// Append unique string to the original file name
		$original_new_filename = $base_name . '-' . uniqid( time() . '_', true ) . '.' . $ext;
		$original_new_filename = wp_unique_filename( $dirname, $original_new_filename );
		$original_new_path     = $dirname . '/' . $original_new_filename;
		if ( @rename( $file, $original_new_path ) ) {
			update_attached_file( $attachment_id, $original_new_path );
			$metadata['file'] = trailingslashit( $uploads['subdir'] ) . $original_new_filename;
		} else {
			SPC()->log( "Error: Unable to rename original file from {$file} to {$original_new_path}" );
		}

		// Append unique string to the resized image file names
		if ( ! empty( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ) {
			foreach ( $metadata['sizes'] as $size => $size_data ) {
				$resized_base_name = basename( $size_data['file'], '.' . $ext );
				$new_filename      = $resized_base_name . '-' . uniqid( time() . '_', true ) . '.' . $ext;
				$new_filename      = wp_unique_filename( $dirname, $new_filename );

				// Rename the resized image
				$old_path = $dirname . '/' . $size_data['file'];
				$new_path = $dirname . '/' . $new_filename;

				if ( @rename( $old_path, $new_path ) ) {
					// Update the metadata with the new file name
					$metadata['sizes'][ $size ]['file'] = $new_filename;
				} else {
					SPC()->log( "Error: Unable to rename file from {$old_path} to {$new_path}" );
				}
			}
		}
	}

	return $metadata;
}

add_action( 'wp', 'sunshine_admin_gallery_check' );
function sunshine_admin_gallery_check() {
	global $pagenow;

	if ( empty( $_GET['s'] ) && $pagenow == 'edit.php' && isset( $_GET['post_type'] ) && $_GET['post_type'] == 'sunshine-gallery' ) {
		$query = new WP_Query(
			array(
				'post_type'   => 'sunshine-gallery',
				'post_status' => array( 'any', 'trash' ),
			)
		);
		if ( $query->found_posts == 0 ) {
			echo '<style>.wrap { display: none; }</style>';
			add_thickbox();
			add_action( 'admin_notices', 'sunshine_admin_no_galleries' );
		}
	}
}

add_filter( 'enter_title_here', 'sunshine_gallery_enter_title_here', 10, 2 );
function sunshine_gallery_enter_title_here( $title, $post ) {
	if ( 'sunshine-gallery' === $post->post_type ) {
		return __( 'Add gallery name', 'sunshine-photo-cart' );
	}
	return $title;
}

function sunshine_admin_no_galleries() {
	sunshine_get_template( 'admin/no-galleries' );
}

add_filter( 'display_post_states', 'sunshine_gallery_post_states', 10, 2 );
function sunshine_gallery_post_states( $post_states, $post ) {

	$gallery = sunshine_get_gallery( $post );
	$status  = $gallery->get_status();

	if ( 'password' == $status ) {
		$post_states['sunshine_gallery_password'] = __( 'Password Protected', 'sunshine-photo-cart' );
	} elseif ( 'private' == $status ) {
		$post_states['sunshine_gallery_private'] = __( 'Private', 'sunshine-photo-cart' );
	}

	return $post_states;

}

/**
 * Delay S3 offloading when delay_image_processing is enabled
 * This prevents the file from being uploaded to S3 until after intermediate sizes are generated
 */
function sunshine_delay_s3_offload( $cancel, $data, $post_id, $as3cf_item ) {
	if ( isset( $GLOBALS['sunshine_delaying_image_processing'] ) && $GLOBALS['sunshine_delaying_image_processing'] ) {
		return true; // Cancel the upload
	}
	return $cancel;
}

// add_filter( 'as3cf_pre_upload_attachment', 'sunshine_s3_offload_pre_upload_attachment', 10, 3 );
function sunshine_s3_offload_pre_upload_attachment( $abort, $post_id, $metadata ) {

	// Get the post object for the attachment
	$post = get_post( $post_id );

	// Check if the post object is retrieved successfully
	if ( ! $post ) {
		return $abort;
	}

	// Get the current time and post time as DateTime objects
	$currentTime = new DateTime( 'now', new DateTimeZone( 'UTC' ) );
	$postTime    = new DateTime( $post->post_date_gmt );

	// Calculate the difference in time
	$interval = $currentTime->diff( $postTime );

	// Check if the difference is less than 6 hours
	if ( $interval->h < 6 && $interval->days == 0 ) {
		return true; // The upload date is less than 6 hours old
	}

	// If not, return the original value of $abort
	return $abort;
}

/*
 * Reopen links: a private link that lets one person back into an expired gallery for a while.
 */

/**
 * The "Reopen" link or button that opens the reopen popup for a gallery.
 *
 * @param SPC_Gallery $gallery The gallery.
 * @param string      $label   Link text.
 * @param string      $classes Extra classes, like "button".
 * @param string      $email   Optional. Who it's for: the popup opens set to email them.
 * @param string      $icon    Optional. A dashicon class to show in place of the text, like "dashicons-unlock".
 * @return string Escaped HTML.
 */
function sunshine_gallery_reopen_open_link( $gallery, $label, $classes = '', $email = '', $icon = '' ) {
	// Allowed customers of a private gallery are suggested in the popup's email box.
	$users = array();
	if ( 'private' === $gallery->get_status() ) {
		$user_ids = $gallery->get_private_users();
		if ( ! empty( $user_ids ) && is_array( $user_ids ) ) {
			cache_users( array_map( 'absint', $user_ids ) );
			foreach ( $user_ids as $user_id ) {
				$user = get_userdata( $user_id );
				if ( $user && is_email( $user->user_email ) ) {
					$users[] = array(
						'name'  => $user->display_name,
						'email' => $user->user_email,
					);
				}
			}
		}
	}
	return '<a href="#" class="sunshine-gallery-reopen-open ' . esc_attr( $classes ) . '" data-gallery="' . esc_attr( $gallery->get_id() ) . '" data-name="' . esc_attr( $gallery->get_name() ) . '" data-users="' . esc_attr( wp_json_encode( $users ) ) . '" data-email="' . esc_attr( $email ) . '"' . ( $icon ? ' title="' . esc_attr( $label ) . '"' : '' ) . '>' . ( $icon ? '<span class="dashicons ' . esc_attr( $icon ) . '" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html( $label ) . '</span>' : esc_html( $label ) ) . '</a>';
}

/**
 * What shows next to the expiration date on the gallery edit screen: the button when the gallery
 * has expired, and the reopen links still working.
 *
 * @param int $gallery_id Gallery ID.
 * @return string Escaped HTML.
 */
function sunshine_gallery_reopen_field_html( $gallery_id ) {
	if ( ! $gallery_id || 'sunshine-gallery' !== get_post_type( $gallery_id ) ) {
		return '';
	}
	$gallery = sunshine_get_gallery( $gallery_id );
	$html    = '';
	if ( $gallery->has_expiration_passed() ) {
		$html .= ' ' . sunshine_gallery_reopen_open_link( $gallery, __( 'Reopen for someone', 'sunshine-photo-cart' ), 'button' );
	}
	$html .= '<div id="sunshine-gallery-reopen-links" data-gallery="' . esc_attr( $gallery_id ) . '">' . sunshine_gallery_reopen_links_list( $gallery ) . '</div>';
	return $html;
}

/**
 * A copy button: an icon and a label that change to a check mark and "Copied" for a moment
 * after a click.
 *
 * @param string $label     Button text, or the screen reader text when $icon_only.
 * @param string $url       What it copies. Empty to copy the link field next to it.
 * @param bool   $icon_only Show only the icon until it's clicked.
 * @return string Escaped HTML.
 */
function sunshine_gallery_reopen_copy_button( $label, $url = '', $icon_only = false ) {
	return '<button type="button" class="' . ( $icon_only ? 'button-link' : 'button' ) . ' sunshine-gallery-reopen-copy"' . ( $url ? ' data-url="' . esc_attr( $url ) . '"' : '' ) . '>'
		. '<span class="dashicons dashicons-admin-page" aria-hidden="true"></span>'
		. '<span class="sunshine-gallery-reopen-copy-text' . ( $icon_only ? ' screen-reader-text' : '' ) . '">' . esc_html( $label ) . '</span>'
		. '</button>';
}

/**
 * Table of a gallery's reopen links that still work, with a way to copy or cancel each.
 *
 * @param SPC_Gallery $gallery The gallery.
 * @return string Escaped HTML, empty when there are none.
 */
function sunshine_gallery_reopen_links_list( $gallery ) {
	$links = $gallery->get_reopen_links();
	if ( empty( $links ) ) {
		return '';
	}
	$html  = '<table class="sunshine-gallery-reopen-links">';
	$html .= '<thead><tr><th>' . esc_html__( 'For', 'sunshine-photo-cart' ) . '</th><th>' . esc_html__( 'Open until', 'sunshine-photo-cart' ) . '</th><th><span class="screen-reader-text">' . esc_html__( 'Actions', 'sunshine-photo-cart' ) . '</span></th></tr></thead><tbody>';
	foreach ( $links as $link ) {
		$name  = '';
		$email = $link['email'];
		if ( ! empty( $link['user_id'] ) ) {
			$user = get_userdata( $link['user_id'] );
			if ( $user ) {
				$name = $user->display_name;
			}
		}
		if ( $name ) {
			$for = esc_html( $name ) . '<span class="description">' . esc_html( $email ) . '</span>';
		} elseif ( $email ) {
			$for = esc_html( $email );
		} else {
			$for = '<span class="description">' . esc_html__( 'Anyone with the link', 'sunshine-photo-cart' ) . '</span>';
		}
		$html .= '<tr>';
		$html .= '<td class="sunshine-gallery-reopen-links-for">' . $for . '</td>';
		$html .= '<td class="sunshine-gallery-reopen-links-until">' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $link['end'] ) ) . '</td>';
		$html .= '<td class="sunshine-gallery-reopen-links-actions">';
		$html .= sunshine_gallery_reopen_copy_button( __( 'Copy link', 'sunshine-photo-cart' ), $gallery->get_reopen_url( $link ), true );
		$html .= '<button type="button" class="button-link button-link-delete sunshine-gallery-reopen-cancel" data-token="' . esc_attr( $link['token'] ) . '">' . esc_html__( 'Cancel', 'sunshine-photo-cart' ) . '</button>';
		$html .= '</td>';
		$html .= '</tr>';
	}
	$html .= '</tbody></table>';
	return $html;
}

add_action( 'admin_enqueue_scripts', 'sunshine_gallery_reopen_enqueue' );
function sunshine_gallery_reopen_enqueue() {
	$screen = get_current_screen();
	// The gallery list, the gallery edit screen, and the Customers screen's customer and guest pages.
	if ( $screen && 'sunshine-gallery' === $screen->post_type && in_array( $screen->base, array( 'edit', 'post', 'sunshine-gallery_page_sunshine-customers' ), true ) ) {
		add_thickbox();
		add_action( 'admin_footer', 'sunshine_gallery_reopen_modal' );
	}
}

/**
 * The reopen popup, shown with Thickbox from the gallery list and the gallery edit screen.
 */
function sunshine_gallery_reopen_modal() {
	$lengths = array(
		1  => __( '1 day', 'sunshine-photo-cart' ),
		3  => __( '3 days', 'sunshine-photo-cart' ),
		7  => __( '1 week', 'sunshine-photo-cart' ),
		14 => __( '2 weeks', 'sunshine-photo-cart' ),
		30 => __( '1 month', 'sunshine-photo-cart' ),
	);
	?>
	<div id="sunshine-gallery-reopen-modal" style="display: none;">
		<div class="sunshine-gallery-reopen" data-security="<?php echo esc_attr( wp_create_nonce( 'sunshine_gallery_reopen' ) ); ?>" data-copied="<?php esc_attr_e( 'Copied', 'sunshine-photo-cart' ); ?>" data-confirm-cancel="<?php esc_attr_e( 'Cancel this link? It stops working right away, even for anyone already using it.', 'sunshine-photo-cart' ); ?>" data-error="<?php esc_attr_e( 'Something went wrong. Please reload the page and try again.', 'sunshine-photo-cart' ); ?>">
			<form class="sunshine-gallery-reopen-form">
				<input type="hidden" name="gallery_id" value="" />
				<p><?php esc_html_e( 'Make a private link that opens this expired gallery again for one person. It stays closed for everyone else.', 'sunshine-photo-cart' ); ?></p>
				<p>
					<label for="sunshine-gallery-reopen-length"><strong><?php esc_html_e( 'Open for', 'sunshine-photo-cart' ); ?></strong></label><br />
					<select id="sunshine-gallery-reopen-length" name="length">
						<?php foreach ( $lengths as $days => $label ) { ?>
							<option value="<?php echo esc_attr( $days ); ?>" <?php selected( $days, 7 ); ?>><?php echo esc_html( $label ); ?></option>
						<?php } ?>
						<option value="custom"><?php esc_html_e( 'Custom', 'sunshine-photo-cart' ); ?></option>
					</select>
					<span class="sunshine-gallery-reopen-custom-days" style="display: none;">
						<?php
						/* translators: %s is a box to type the number of days in */
						printf( esc_html__( '%s days', 'sunshine-photo-cart' ), '<input type="number" name="custom_days" min="1" max="365" value="7" class="small-text" aria-label="' . esc_attr__( 'Number of days', 'sunshine-photo-cart' ) . '" />' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The input is built here from escaped parts.
						?>
					</span>
				</p>
				<fieldset class="sunshine-gallery-reopen-send">
					<legend><strong><?php esc_html_e( 'Share it by', 'sunshine-photo-cart' ); ?></strong></legend>
					<label><input type="radio" name="send" value="copy" checked="checked" /> <?php esc_html_e( 'Copy link', 'sunshine-photo-cart' ); ?></label>
					<label><input type="radio" name="send" value="email" /> <?php esc_html_e( 'Send email', 'sunshine-photo-cart' ); ?></label>
				</fieldset>
				<p class="sunshine-gallery-reopen-email" style="display: none;">
					<label for="sunshine-gallery-reopen-email-input"><strong><?php esc_html_e( 'Email', 'sunshine-photo-cart' ); ?></strong></label><br />
					<input type="email" id="sunshine-gallery-reopen-email-input" name="email" class="regular-text" list="sunshine-gallery-reopen-customers" autocomplete="off" />
					<datalist id="sunshine-gallery-reopen-customers"></datalist>
				</p>
				<div class="notice notice-error inline sunshine-gallery-reopen-error" style="display: none;"><p></p></div>
				<p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Create link', 'sunshine-photo-cart' ); ?></button>
					<span class="spinner"></span>
				</p>
			</form>
			<div class="sunshine-gallery-reopen-result" style="display: none;">
				<div class="notice notice-success inline"><p class="sunshine-gallery-reopen-message"></p></div>
				<div class="sunshine-gallery-reopen-copy-field">
					<input type="text" readonly="readonly" class="code sunshine-gallery-reopen-url" aria-label="<?php esc_attr_e( 'Reopen link', 'sunshine-photo-cart' ); ?>" />
					<?php echo sunshine_gallery_reopen_copy_button( __( 'Copy', 'sunshine-photo-cart' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the function. ?>
				</div>
				<p>
					<button type="button" class="button sunshine-gallery-reopen-done"><?php esc_html_e( 'Done', 'sunshine-photo-cart' ); ?></button>
				</p>
			</div>
		</div>
	</div>
	<?php
}

add_action( 'wp_ajax_sunshine_gallery_reopen_create', 'sunshine_gallery_reopen_create' );
function sunshine_gallery_reopen_create() {

	check_ajax_referer( 'sunshine_gallery_reopen', 'security' );

	$gallery = sunshine_admin_gallery_ajax_check( isset( $_POST['gallery_id'] ) ? absint( $_POST['gallery_id'] ) : 0 );

	$length = isset( $_POST['length'] ) ? sanitize_text_field( wp_unslash( $_POST['length'] ) ) : '';
	$days   = ( 'custom' === $length && isset( $_POST['custom_days'] ) ) ? absint( $_POST['custom_days'] ) : absint( $length );

	// Email the link, or only make it to copy.
	$email = null;
	if ( isset( $_POST['send'] ) && 'email' === $_POST['send'] ) {
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
	}

	$result = $gallery->reopen( $days, $email );
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'error' => $result->get_error_message() ) );
	}

	$end_date = wp_date( get_option( 'date_format' ) . ' @ ' . get_option( 'time_format' ), $result['link']['end'] );
	/* translators: %s is the date and time the link stops working */
	$message = sprintf( __( 'Link made. It works until %s.', 'sunshine-photo-cart' ), $end_date );

	if ( 'off' === $result['emailed'] ) {
		$message .= ' ' . __( 'The Gallery Reopened email is turned off in Settings > Email, so nothing was sent. Copy the link to send it yourself.', 'sunshine-photo-cart' );
	} elseif ( 'sent' === $result['emailed'] ) {
		/* translators: %s is an email address */
		$message .= ' ' . sprintf( __( 'Emailed to %s.', 'sunshine-photo-cart' ), $result['link']['email'] );
	} elseif ( 'failed' === $result['emailed'] ) {
		$message .= ' ' . __( 'The email could not be sent. Copy the link to send it yourself.', 'sunshine-photo-cart' );
	}

	wp_send_json_success(
		array(
			'url'       => $result['url'],
			'message'   => $message,
			'list_html' => sunshine_gallery_reopen_links_list( $gallery ),
		)
	);

}

add_action( 'wp_ajax_sunshine_gallery_reopen_cancel', 'sunshine_gallery_reopen_cancel' );
function sunshine_gallery_reopen_cancel() {

	check_ajax_referer( 'sunshine_gallery_reopen', 'security' );

	$gallery = sunshine_admin_gallery_ajax_check( isset( $_POST['gallery_id'] ) ? absint( $_POST['gallery_id'] ) : 0 );
	$token   = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';

	if ( ! $gallery->cancel_reopen_link( $token ) ) {
		wp_send_json_error( array( 'error' => __( 'That link was already cancelled or has ended.', 'sunshine-photo-cart' ) ) );
	}

	wp_send_json_success( array( 'list_html' => sunshine_gallery_reopen_links_list( $gallery ) ) );

}
