function sunshine_generate_string( length = 8 ) {
    const list = "ABCDEFGHIJKLMNPQRSTUVWXYZ123456789";
    var res = "";
    for(var i = 0; i < length; i++) {
        var rnd = Math.floor(Math.random() * list.length);
        res = res + list.charAt(rnd);
    }
    return res;
}

jQuery( '#sunshine-discount-code-generate, #sunshine-gallery-password-generate' ).on( 'click', function(){
	var code = sunshine_generate_string();
	jQuery( this ).siblings( 'input' ).val( code );
});

jQuery( document ).ready(function($) {

	// Prevent default price level from being deleted.
    $( 'div.sunshine--default-term' ).each(function() {
        $( this ).closest( 'tr' ).find( 'input[type="checkbox"]' ).remove();
    });

	// Filters: show only the boxes in the clicked group (Add-ons, Tools).
	$( '.sunshine--filters a[data-category]' ).on( 'click', function(){
		var filters = $( this ).closest( '.sunshine--filters' );
		var boxes = $( filters.data( 'boxes' ) ).children( '.sunshine--box' );
		var category = $( this ).data( 'category' );
		filters.find( 'a' ).removeClass( 'active' );
		$( this ).addClass( 'active' );
		if ( 'all' === category ) {
			boxes.show();
		} else {
			boxes.hide().filter( '[data-category="' + category + '"]' ).show();
		}
	});

	// Add-ons.
	$( '#sunshine--addons.free input[name="addon"], #sunshine--addons.plus input[name="addon"].pro' ).on( 'change', function( event ){

		$( '.sunshine--addon--upgrade-modal' ).hide();

		// Open sales popup.
		var slug = $( this ).val();
		$( '#sunshine--addon--upgrade-modal--' + slug ).show();

		event.preventDefault();
		$( this ).prop('checked', !$( this ).prop( 'checked' ) );

		return false;
	});

	// Add-ons.
	$( '.sunshine--addon--needs-upgrade' ).on( 'click', function( event ){
		// Open sales popup.
		var slug = $( this ).data( 'addon' );
		$( '#sunshine--addon--upgrade-modal--' + slug ).show();
		event.preventDefault();
		return false;
	});


	$( '.sunshine--addons--upgrade-modal--overlay, .sunshine--addons--upgrade-modal--close' ).on( 'click', function() {
		$( '.sunshine--addons--upgrade-modal' ).hide();
	});

    $( '#sunshine--addons.pro input[name="addon"].plus, #sunshine--addons.pro input[name="addon"].pro, #sunshine--addons.plus input[name="addon"].plus' ).on( 'change', function(){
        $( '.sunshine--addon--error' ).remove();
        var addon = $( this );
        $( this ).parent( '.sunshine-switch' ).addClass( 'sunshine-loading' );
        var data = {
            'action': 'sunshine_addon_toggle',
            'addon': $( this ).val(),
            'addon_security': sunshine_admin.addon_security
        };
        var showAddonError = function( message ) {
            addon.prop( 'checked', false );
            addon.closest( '.sunshine--addon--actions' ).append( '<div class="sunshine--addon--error">' + message + '</div>' );
        };
        $.post( ajaxurl, data, function( response ) {
            var result = ( response && response.data ) ? response.data : {};
            if ( result.status == 'active' ) {
                addon.prop( 'checked', true );
            } else if ( result.status == 'inactive' ) {
                addon.prop( 'checked', false );
            } else {
                showAddonError( result.reason || sunshine_admin.addon_error_generic );
            }
        }).fail( function() {
            showAddonError( sunshine_admin.addon_error_request );
        }).always( function() {
            addon.parent( '.sunshine-switch' ).removeClass( 'sunshine-loading' );
        });
    });

	if ( ! $( 'body' ).hasClass( 'block-editor-page' ) ) {
		$( '.sunshine-admin-meta-box-tabs input' ).removeAttr( 'required' );
	}

	$( '.sunshine-notice.is-dismissible .notice-dismiss, .sunshine-notice.is-dismissible .notice-dismiss-button, .sunshine-in-app-promo.is-dismissible .notice-dismiss, .sunshine-in-app-promo.is-dismissible .notice-dismiss-button' ).on( 'click', function(){
		var notice = $( this ).closest( '.sunshine-notice, .sunshine-in-app-promo' );
		var data = {
            'action': 'sunshine_notice_dismiss',
            'notice': notice.data( 'notice' ),
            'security': sunshine_admin.notice_security
        };
        $.post( ajaxurl, data, function( response ) {
			if ( response.success ) {
				notice.hide();
			}
        });
	});

	$( '.sunshine--tabs--menu a' ).on( 'click', function(){
		$( '.sunshine--tabs--menu a, .sunshine--tabs--content' ).removeClass( 'active' )
		$( this ).addClass( 'active' );
		var active_tab = $( this ).attr( 'href' );
		$( active_tab ).addClass( 'active' );
		return false;
	});

	// jQuery UI tooltip is only loaded on Sunshine screens, but this file loads on all admin pages.
	if ( typeof $.fn.tooltip === 'function' ) {
		$( '.sunshine-tooltip' ).tooltip( {
			position: {
				my: 'left top+5',
				at: 'left bottom'
			},
			show: {
				duration: 200
			},
			hide: {
				duration: 200
			},
			classes: {
				'ui-tooltip': 'sunshine-tooltip-ui'
			}
		} );
	}


	// Reopen links: a private link that opens an expired gallery for one person.
	function sunshine_reopen_copy( button, url ) {
		var done = function() {
			var icon = button.find( '.dashicons' );
			var text = button.find( '.sunshine-gallery-reopen-copy-text' );
			// The first click remembers how the button looked, so it can go back after 2 seconds.
			if ( undefined === button.data( 'label' ) ) {
				button.data( 'label', text.text() );
				button.data( 'icon-only', text.hasClass( 'screen-reader-text' ) );
			}
			clearTimeout( button.data( 'timer' ) );
			icon.removeClass( 'dashicons-admin-page' ).addClass( 'dashicons-yes' );
			text.text( $( '.sunshine-gallery-reopen' ).data( 'copied' ) ).removeClass( 'screen-reader-text' );
			button.addClass( 'is-copied' );
			button.data( 'timer', setTimeout( function() {
				icon.removeClass( 'dashicons-yes' ).addClass( 'dashicons-admin-page' );
				text.text( button.data( 'label' ) ).toggleClass( 'screen-reader-text', button.data( 'icon-only' ) );
				button.removeClass( 'is-copied' );
			}, 2000 ) );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( url ).then( done );
		} else {
			var field = $( '<input type="text">' ).val( url ).appendTo( 'body' ).select();
			document.execCommand( 'copy' );
			field.remove();
			done();
		}
	}

	// Fit the popup to what it shows now. Thickbox keeps the height it opened with, and screens with
	// WordPress's media scripts, like the gallery editor, stretch it to nearly the whole screen.
	function sunshine_reopen_fit() {
		var win = $( '#TB_window' ).has( '.sunshine-gallery-reopen' );
		if ( ! win.length ) {
			return;
		}
		if ( win.width() > 520 ) {
			win.css( { width: 510, marginLeft: -255 } );
		}
		win.find( '#TB_ajaxContent' ).css( 'height', 'auto' );
		win.css( { height: 'auto', top: '50%' } );
		win.css( 'margin-top', -Math.round( win.outerHeight() / 2 ) );
	}
	$( window ).on( 'resize', function() {
		setTimeout( sunshine_reopen_fit, 0 );
	});

	$( document ).on( 'click', '.sunshine-gallery-reopen-open', function( event ) {
		event.preventDefault();
		var opener = $( this );
		var modal = $( '.sunshine-gallery-reopen' );
		var form = modal.find( '.sunshine-gallery-reopen-form' );
		form[0].reset();
		form.show();
		form.find( 'input[name="gallery_id"]' ).val( opener.data( 'gallery' ) );
		form.find( '.sunshine-gallery-reopen-custom-days, .sunshine-gallery-reopen-email, .sunshine-gallery-reopen-error' ).hide();
		form.find( 'input[name="email"]' ).prop( 'required', false );
		modal.find( '.sunshine-gallery-reopen-result' ).hide();

		// A private gallery's allowed customers are suggested in the email box.
		var list = form.find( '#sunshine-gallery-reopen-customers' ).empty();
		$.each( opener.data( 'users' ) || [], function( i, user ) {
			list.append( $( '<option>' ).val( user.email ).attr( 'label', user.name ).text( user.name ) );
		});

		// Opened for one person, as from their customer page: email it to them.
		if ( opener.data( 'email' ) ) {
			form.find( 'input[name="send"][value="email"]' ).prop( 'checked', true );
			form.find( '.sunshine-gallery-reopen-email' ).show().find( 'input' ).val( opener.data( 'email' ) ).prop( 'required', true );
		}

		var title = $( '<div>' ).text( opener.data( 'name' ) ).html();
		tb_show( title, '#TB_inline?width=480&height=380&inlineId=sunshine-gallery-reopen-modal' );
		sunshine_reopen_fit();
	});

	$( document ).on( 'change', '.sunshine-gallery-reopen-form select[name="length"]', function() {
		$( this ).siblings( '.sunshine-gallery-reopen-custom-days' ).toggle( 'custom' === $( this ).val() );
		sunshine_reopen_fit();
	});

	$( document ).on( 'change', '.sunshine-gallery-reopen-form input[name="send"]', function() {
		var send_email = 'email' === $( this ).closest( 'form' ).find( 'input[name="send"]:checked' ).val();
		var email = $( this ).closest( 'form' ).find( '.sunshine-gallery-reopen-email' );
		email.toggle( send_email );
		email.find( 'input' ).prop( 'required', send_email );
		sunshine_reopen_fit();
		if ( send_email ) {
			email.find( 'input' ).trigger( 'focus' );
		}
	});

	$( document ).on( 'submit', '.sunshine-gallery-reopen-form', function( event ) {
		event.preventDefault();
		var form = $( this );
		var modal = form.closest( '.sunshine-gallery-reopen' );
		var error = form.find( '.sunshine-gallery-reopen-error' ).hide();
		var data = form.serializeArray();
		data.push( { name: 'action', value: 'sunshine_gallery_reopen_create' } );
		data.push( { name: 'security', value: modal.data( 'security' ) } );
		form.find( '.spinner' ).addClass( 'is-active' );
		form.find( 'button[type="submit"]' ).prop( 'disabled', true );
		$.post( ajaxurl, data ).done( function( response ) {
			if ( response.success ) {
				form.hide();
				var result = modal.find( '.sunshine-gallery-reopen-result' ).show();
				result.find( '.sunshine-gallery-reopen-message' ).text( response.data.message );
				result.find( '.sunshine-gallery-reopen-url' ).val( response.data.url );
				$( '#sunshine-gallery-reopen-links' ).html( response.data.list_html );
			} else {
				error.show().find( 'p' ).text( response.data && response.data.error ? response.data.error : modal.data( 'error' ) );
			}
		}).fail( function() {
			error.show().find( 'p' ).text( modal.data( 'error' ) );
		}).always( function() {
			form.find( '.spinner' ).removeClass( 'is-active' );
			form.find( 'button[type="submit"]' ).prop( 'disabled', false );
			sunshine_reopen_fit();
		});
	});

	$( document ).on( 'click', '.sunshine-gallery-reopen-copy', function() {
		var button = $( this );
		var url = button.data( 'url' ) || button.siblings( '.sunshine-gallery-reopen-url' ).val();
		sunshine_reopen_copy( button, url );
	});

	$( document ).on( 'focus', '.sunshine-gallery-reopen-url', function() {
		$( this ).select();
	});

	$( document ).on( 'click', '.sunshine-gallery-reopen-done', function() {
		tb_remove();
	});

	$( document ).on( 'click', '.sunshine-gallery-reopen-cancel', function() {
		var modal = $( '.sunshine-gallery-reopen' );
		if ( ! window.confirm( modal.data( 'confirm-cancel' ) ) ) {
			return;
		}
		var list = $( '#sunshine-gallery-reopen-links' );
		$.post( ajaxurl, {
			action: 'sunshine_gallery_reopen_cancel',
			security: modal.data( 'security' ),
			gallery_id: list.data( 'gallery' ),
			token: $( this ).data( 'token' )
		}).done( function( response ) {
			if ( response.success ) {
				list.html( response.data.list_html );
			} else {
				window.alert( response.data && response.data.error ? response.data.error : modal.data( 'error' ) );
			}
		}).fail( function() {
			window.alert( modal.data( 'error' ) );
		});
	});


});
