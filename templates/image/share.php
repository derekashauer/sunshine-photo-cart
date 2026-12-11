<?php
// Kept so a theme's own copy of this template still gets $image. The window itself is share.php.
sunshine_get_template(
	'share',
	array(
		'url'   => $image->get_permalink(),
		'name'  => $image->get_name(),
		'media' => $image->get_image_url( 'sunshine-large' ),
	)
);
