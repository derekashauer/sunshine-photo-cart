<?php
/**
 * Theme template tests: which of a block theme's templates gallery and photo pages use.
 *
 * Galleries and photos used the theme's single post template, so Twenty Twenty-Five put "Written
 * by", post navigation and "More posts" around them (issue #119). They use its page template now.
 * A template the store owner made for galleries, or picked for one gallery, still comes first, and
 * blog posts are not touched.
 *
 * Uses WordPress's own template lookup on the site's active theme. Needs a block theme with page
 * and single templates, like Twenty Twenty-Five.
 *
 * Run on a test site, never a live store:
 *   wp eval-file wp-content/plugins/sunshine-photo-cart/tests/theme-templates/run.php
 *
 * Makes a gallery, a photo record (no file), a blog post and three saved templates, and deletes them
 * at the end. Templates the site already saved are left alone and not looked at.
 *
 * @package SunshinePhotoCart
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}
if ( 'production' === wp_get_environment_type() ) {
	WP_CLI::error( 'Run these tests on a test site.' );
}
if ( ! wp_is_block_theme() || 'theme' !== SPC()->get_option( 'theme', 'theme' ) ) {
	WP_CLI::error( 'Turn on a block theme, like Twenty Twenty-Five, with Sunshine\'s Theme setting on the site\'s own theme.' );
}

$GLOBALS['spc_tpl_t'] = array(
	'passes'   => 0,
	'failures' => 0,
	'saved'    => array(),
);

// Only the templates this test saves count, not ones the site already had.
add_filter(
	'get_block_templates',
	function ( $templates ) {
		return array_values(
			array_filter(
				$templates,
				function ( $template ) {
					return 'custom' !== $template->source || in_array( (int) $template->wp_id, $GLOBALS['spc_tpl_t']['saved'], true );
				}
			)
		);
	}
);

/**
 * Check which template WordPress picks for a page.
 *
 * @param string $what     What is checked.
 * @param int    $post_id  The gallery, photo or post.
 * @param string $expected Template slug.
 */
function spc_tpl_check( $what, $post_id, $expected ) {
	global $wp_query, $wp_the_query, $_wp_current_template_id;
	$post                    = get_post( $post_id );
	$_wp_current_template_id = '';
	$wp_query                = new WP_Query( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		array(
			'p'         => $post_id,
			'post_type' => $post->post_type,
		)
	);
	$wp_the_query            = $wp_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$GLOBALS['post']         = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	$is_photo                = 'attachment' === $post->post_type;

	SPC()->frontend->current_image   = $is_photo ? sunshine_get_image( $post_id ) : null;
	SPC()->frontend->current_gallery = 'post' === $post->post_type ? null : sunshine_get_gallery( $is_photo ? $post->post_parent : $post_id );

	// The order WordPress's own template loader uses.
	if ( ! $is_photo || ! get_attachment_template() ) {
		get_single_template();
	}
	$found = (string) substr( (string) strstr( (string) $_wp_current_template_id, '//' ), 2 );
	if ( $found === $expected ) {
		++$GLOBALS['spc_tpl_t']['passes'];
		WP_CLI::log( "  ok    $what" );
	} else {
		++$GLOBALS['spc_tpl_t']['failures'];
		WP_CLI::log( "  FAIL  $what (expected $expected, got $found)" );
	}
}

/**
 * Save a template for the active theme, like the Site Editor does.
 *
 * @param string $slug Template slug.
 * @return int
 */
function spc_tpl_save( $slug ) {
	// Keep the name even when the site already saved a template with it.
	$keep_slug = function () use ( $slug ) {
		return $slug;
	};
	add_filter( 'pre_wp_unique_post_slug', $keep_slug );
	$template_id = wp_insert_post(
		array(
			'post_type'    => 'wp_template',
			'post_status'  => 'publish',
			'post_name'    => $slug,
			'post_title'   => 'SPC Template Test ' . $slug,
			'post_content' => '<!-- wp:post-content /-->',
		)
	);
	remove_filter( 'pre_wp_unique_post_slug', $keep_slug );
	wp_set_object_terms( $template_id, get_stylesheet(), 'wp_theme' );
	$GLOBALS['spc_tpl_t']['saved'][] = $template_id;
	return $template_id;
}

$gallery_id   = wp_insert_post(
	array(
		'post_type'   => 'sunshine-gallery',
		'post_title'  => 'SPC Template Test Gallery',
		'post_status' => 'publish',
	)
);
$photo_id     = wp_insert_attachment(
	array(
		'post_title'     => 'spc-template-test',
		'post_mime_type' => 'image/jpeg',
		'post_status'    => 'inherit',
	),
	'spc-template-test.jpg',
	$gallery_id
);
$blog_post_id = wp_insert_post(
	array(
		'post_title'  => 'SPC Template Test Post',
		'post_status' => 'publish',
	)
);

WP_CLI::log( 'Templates in ' . get_stylesheet() );
spc_tpl_check( 'a gallery uses the page template', $gallery_id, 'page' );
spc_tpl_check( 'a photo uses the page template', $photo_id, 'page' );
spc_tpl_check( 'a blog post still uses the single template', $blog_post_id, 'single' );

spc_tpl_save( 'attachment' );
spc_tpl_check( 'a photo skips the theme\'s Attachment template', $photo_id, 'page' );

spc_tpl_save( 'single-sunshine-gallery' );
spc_tpl_check( 'a template made for galleries is used for a gallery', $gallery_id, 'single-sunshine-gallery' );
spc_tpl_check( 'a photo does not use the one made for galleries', $photo_id, 'page' );

spc_tpl_save( 'spc-template-test-picked' );
update_post_meta( $gallery_id, '_wp_page_template', 'spc-template-test-picked' );
spc_tpl_check( 'a template picked for one gallery comes before both', $gallery_id, 'spc-template-test-picked' );

// Clean up.
foreach ( $GLOBALS['spc_tpl_t']['saved'] as $template_id ) {
	wp_delete_post( $template_id, true );
}
wp_delete_attachment( $photo_id, true );
wp_delete_post( $gallery_id, true );
wp_delete_post( $blog_post_id, true );

$t = $GLOBALS['spc_tpl_t'];
WP_CLI::log( '' );
if ( $t['failures'] ) {
	WP_CLI::error( sprintf( '%d passed, %d failed', $t['passes'], $t['failures'] ) );
}
WP_CLI::success( sprintf( 'All %d checks passed', $t['passes'] ) );
