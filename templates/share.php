<div id="sunshine--image--share--url">
	<input type="text" id="image_url" name="image_url" value="<?php echo esc_attr( $url ); ?>" />
	<button><?php esc_html_e( 'Copy', 'sunshine-photo-cart' ); ?></button>
</div>
<script>
jQuery( 'body' ).on( 'click', '#sunshine--image--share--url button', function(){
	var copyText = jQuery( this ).siblings( 'input' )[0]; // Not by id: a post can hold another #image_url.
	copyText.select();
	document.execCommand( "copy" );
	jQuery( this ).html( '<?php echo esc_js( __( 'Copied!', 'sunshine-photo-cart' ) ); ?>' );
});
</script>

<div id="sunshine--image--share--services">
	<a href="http://www.facebook.com/sharer.php?u=<?php echo urlencode( $url ); ?>" target="_blank" id="sunshine--facebook">Facebook</a>
	<a href="https://twitter.com/intent/tweet?url=<?php echo urlencode( $url ); ?>" target="_blank" id="sunshine--twitter">Twitter</a>
	<a href="http://pinterest.com/pin/create/button/?url=<?php echo urlencode( $url ); ?>&media=<?php echo urlencode( $media ); ?>&description=<?php echo urlencode( $name ); ?>" target="_blank" id="sunshine--pinterest">Pinterest</a>
	<a href="https://wa.me/?text=<?php echo urlencode( $url ); ?>" target="_blank" id="sunshine--whatsapp">WhatsApp</a>
</div>
