/**
 * Add from Print Lab: find a lab product, check its sizes, price them with one rule and add them
 * all. The lab's own code answers each request; see includes/admin/print-lab-products.php.
 */
jQuery( function( $ ) {

	var config = window.sunshine_print_lab_products;
	if ( ! config ) {
		return;
	}
	var strings = config.strings;

	var $search = $( '#sunshine-plp-search' );
	var $searchButton = $( '#sunshine-plp-search-button' );
	var $category = $( '#sunshine-plp-category' );
	var $status = $( '#sunshine-plp-status' );
	var $groups = $( '#sunshine-plp-groups' );
	var $group = $( '#sunshine-plp-group' );
	var $groupName = $( '#sunshine-plp-group-name' );
	var $choices = $( '#sunshine-plp-choices' );
	var $filter = $( '#sunshine-plp-filter' );
	var $rows = $( '#sunshine-plp-items tbody' );
	var $rule = $( '#sunshine-plp-rule' );
	var $amount = $( '#sunshine-plp-amount' );
	var $round = $( '#sunshine-plp-round' );
	var $productCategory = $( '#sunshine-plp-product-category' );
	var $newCategory = $( '#sunshine-plp-new-category' );
	var $taxable = $( '#sunshine-plp-taxable' );
	var $add = $( '#sunshine-plp-add' );
	var $addStatus = $( '#sunshine-plp-add-status' );

	var currentGroup = '';
	var choiceList = [];
	var costVersion = 0;
	var groupsVersion = 0;
	var itemsVersion = 0;
	var costQueue = [];
	var costBusy = false;
	var adding = false;
	var markup = 'markup' === config.pricing;

	function request( action, data ) {
		return $.post( ajaxurl, $.extend( {
			action: 'sunshine_print_lab_products_' + action,
			security: config.security,
			lab: config.lab
		}, data ) ).then( function( reply ) {
			if ( reply && reply.success ) {
				return reply.data;
			}
			return $.Deferred().reject( ( reply && reply.data && reply.data.message ) || strings.request_failed );
		}, function() {
			return $.Deferred().reject( strings.request_failed );
		} );
	}

	function showStatus( text ) {
		$status.text( text || '' );
	}

	/* Finding a product */

	if ( ! config.has_search ) {
		$search.hide();
		$searchButton.hide();
	}

	if ( config.has_category ) {
		request( 'categories', {} ).done( function( data ) {
			$.each( data.categories || [], function( i, category ) {
				var indent = new Array( ( parseInt( category.depth, 10 ) || 0 ) + 1 ).join( '— ' );
				$category.append( $( '<option>' ).val( category.id ).text( indent + category.name ) );
			} );
			$category.show();
		} ).fail( showStatus );
	}

	function findGroups( data ) {
		var version = ++groupsVersion;
		showStatus( strings.loading );
		$groups.empty();
		request( 'groups', data ).done( function( reply ) {
			// A newer search was sent while this one was on its way.
			if ( version !== groupsVersion ) {
				return;
			}
			showStatus( '' );
			$groups.empty();
			if ( ! reply.groups || ! reply.groups.length ) {
				showStatus( config.has_search || config.has_category ? strings.no_results : strings.nothing_listed );
				return;
			}
			$.each( reply.groups, function( i, group ) {
				var $button = $( '<button type="button">' ).text( group.name ).data( 'group', group );
				$groups.append( $( '<li>' ).append( $button ) );
			} );
		} ).fail( function( message ) {
			if ( version === groupsVersion ) {
				showStatus( message );
			}
		} );
	}

	function search() {
		if ( adding ) {
			return;
		}
		var text = $.trim( $search.val() );
		if ( ! text && config.has_groups ) {
			findGroups( {} );
			return;
		}
		if ( ! text ) {
			showStatus( strings.search_empty );
			return;
		}
		$category.val( '' );
		findGroups( { search: text } );
	}

	// A lab with a short catalog lists all of it from the start.
	if ( config.has_groups ) {
		findGroups( {} );
	}

	$searchButton.on( 'click', search );
	$search.on( 'keydown', function( event ) {
		if ( 13 === event.which ) {
			event.preventDefault();
			search();
		}
	} );

	$category.on( 'change', function() {
		if ( $category.val() ) {
			findGroups( { category: $category.val() } );
		}
	} );

	$groups.on( 'click', 'button', function() {
		if ( adding ) {
			return;
		}
		var group = $( this ).data( 'group' );
		$groups.find( 'li' ).removeClass( 'is-chosen' );
		$( this ).closest( 'li' ).addClass( 'is-chosen' );
		openGroup( group );
	} );

	/* One product's sizes */

	function openGroup( group ) {
		var version = ++itemsVersion;
		currentGroup = String( group.id );
		costVersion++;
		costQueue = [];
		$rows.empty();
		$choices.empty();
		$filter.val( '' );
		$group.hide();
		showStatus( strings.loading );

		request( 'items', { group: currentGroup, group_name: group.name } ).done( function( reply ) {
			// Another product was picked while this one loaded.
			if ( version !== itemsVersion ) {
				return;
			}
			showStatus( '' );
			$rows.empty();
			$choices.empty();
			if ( ! reply.items.length ) {
				showStatus( strings.no_items );
				return;
			}
			$groupName.text( reply.name || group.name );
			choiceList = reply.choices;
			$.each( choiceList, function( i, choice ) {
				var id = 'sunshine-plp-choice-' + i;
				var $select = $( '<select>' ).attr( 'id', id ).attr( 'data-choice', choice.id );
				$select.append( $( '<option value="">' ).text( strings.choose ) );
				$.each( choice.values, function( value, label ) {
					$select.append( $( '<option>' ).val( value ).text( label ) );
				} );
				$choices.append( $( '<div class="sunshine-plp-row">' ).append( $( '<label>' ).attr( 'for', id ).text( choice.label ), $select ) );
			} );
			$.each( reply.items, function( i, item ) {
				$rows.append( itemRow( item ) );
			} );
			$group.show();
			updateAddButton();
		} ).fail( function( message ) {
			if ( version === itemsVersion ) {
				showStatus( message );
			}
		} );
	}

	function itemRow( item ) {
		var $row = $( '<tr>' ).data( 'item', String( item.id ) );
		var $check = $( '<input type="checkbox">' ).attr( 'aria-label', item.name );
		var $size = $( '<td class="sunshine-plp-size">' ).append( $( '<strong>' ).text( item.name ) );
		if ( item.detail ) {
			$size.append( $( '<small>' ).text( item.detail ) );
		}
		if ( item.existing ) {
			$size.append( $( '<small>' ).text( item.existing ) );
		}
		$row.append(
			$( '<th scope="row" class="check-column">' ).append( $check ),
			$size,
			$( '<td>' ).append( $( '<input type="text" class="sunshine-plp-name">' ).val( item.title || item.name ).attr( 'aria-label', item.name ) ),
			markup ? $() : $( '<td class="sunshine-plp-cost">' ),
			$( '<td class="sunshine-plp-price">' ).append( $( '<input type="text" inputmode="decimal">' ).attr( 'aria-label', item.name ) )
		);
		return $row;
	}

	function sizeText( text ) {
		return String( text ).toLowerCase().replace( /×/g, 'x' ).replace( /[\s"”]/g, '' );
	}

	// A number in what was typed has to be a whole number in the size, so 16x20 doesn't find
	// 8x64 / 20x163cm.
	function sizePattern( typed ) {
		var escaped = typed.replace( /[.*+?^${}()|[\]\\]/g, '\\$&' );
		return new RegExp( '(^|[^0-9.])' + escaped + '($|[^0-9.])' );
	}

	$filter.on( 'input', function() {
		var typed = sizeText( $filter.val() );
		var parts = typed.match( /^(\d+)x(\d+)$/ );
		var patterns = typed ? [ sizePattern( typed ) ] : [];
		if ( parts ) {
			patterns.push( sizePattern( parts[ 2 ] + 'x' + parts[ 1 ] ) );
		}
		$rows.find( 'tr' ).each( function() {
			var text = sizeText( $( this ).find( '.sunshine-plp-size strong' ).text() );
			var shown = $( this ).find( 'input[type="checkbox"]' ).is( ':checked' ) || ! patterns.length || patterns.some( function( pattern ) {
				return pattern.test( text );
			} );
			$( this ).toggle( shown );
		} );
	} );
	$filter.on( 'keydown', function( event ) {
		if ( 13 === event.which ) {
			event.preventDefault();
		}
	} );

	/* Costs and prices */

	function chosen() {
		var values = {};
		$choices.find( 'select' ).each( function() {
			if ( $( this ).val() ) {
				values[ $( this ).data( 'choice' ) ] = $( this ).val();
			}
		} );
		return values;
	}

	function allChosen() {
		return $choices.find( 'select' ).filter( function() {
			return ! $( this ).val();
		} ).length === 0;
	}

	function checkedRows() {
		return $rows.find( 'tr' ).filter( function() {
			return $( this ).find( 'input[type="checkbox"]' ).is( ':checked:enabled' );
		} );
	}

	function readAmount( text ) {
		var value = String( text ).replace( /\s/g, '' );
		if ( config.decimal && '.' !== config.decimal ) {
			value = value.split( '.' ).join( '' ).replace( config.decimal, '.' );
		} else {
			value = value.replace( /,/g, '' );
		}
		value = parseFloat( value.replace( /[^0-9.\-]/g, '' ) );
		return isNaN( value ) ? null : value;
	}

	function writeAmount( value ) {
		var text = value.toFixed( config.decimals );
		return config.decimal ? text.replace( '.', config.decimal ) : text;
	}

	function priceFor( cost ) {
		var amount = readAmount( $amount.val() );
		if ( null === cost || null === amount ) {
			return null;
		}
		var price = 'add' === $rule.val() ? cost + amount : cost * amount;
		if ( $round.is( ':checked' ) ) {
			price = Math.ceil( price - 0.000001 );
		}
		return price;
	}

	function fillPrice( $row ) {
		var $input = $row.find( '.sunshine-plp-price input' );
		if ( $input.data( 'typed' ) ) {
			return;
		}
		// A markup is the same percent for every row, whatever the lab charges.
		if ( markup ) {
			$input.val( $.trim( $amount.val() ) );
			return;
		}
		var price = priceFor( $row.data( 'cost' ) === undefined ? null : $row.data( 'cost' ) );
		$input.val( null === price ? '' : writeAmount( price ) );
	}

	function askCost( $row ) {
		if ( markup ) {
			fillPrice( $row );
			return;
		}
		var $cell = $row.find( '.sunshine-plp-cost' );
		$row.removeData( 'cost' );
		// The old price was for the old options, so it can't be added until the new cost is in.
		var $price = $row.find( '.sunshine-plp-price input' );
		if ( ! $price.data( 'typed' ) ) {
			$price.val( '' );
		}
		if ( ! allChosen() ) {
			$cell.text( strings.choose_first );
			fillPrice( $row );
			return;
		}
		$cell.text( strings.loading );
		costQueue.push( $row );
		nextCosts();
	}

	function nextCosts() {
		if ( costBusy || ! costQueue.length ) {
			return;
		}
		var batch = costQueue.splice( 0, 10 );
		var version = costVersion;
		costBusy = true;
		request( 'costs', {
			group: currentGroup,
			items: batch.map( function( $row ) {
				return $row.data( 'item' );
			} ),
			choices: chosen()
		} ).done( function( reply ) {
			if ( version !== costVersion ) {
				return;
			}
			$.each( batch, function( i, $row ) {
				// Unticked while its cost was on the way.
				if ( ! $row.find( 'input[type="checkbox"]' ).is( ':checked' ) ) {
					return;
				}
				var answer = reply.costs[ $row.data( 'item' ) ] || {};
				var $cell = $row.find( '.sunshine-plp-cost' );
				if ( answer.error ) {
					$cell.empty().append( $( '<span class="sunshine-plp-error">' ).text( answer.error ) );
				} else {
					$row.data( 'cost', answer.cost );
					$cell.text( answer.formatted );
				}
				fillPrice( $row );
			} );
		} ).fail( function( message ) {
			if ( version !== costVersion ) {
				return;
			}
			$.each( batch, function( i, $row ) {
				$row.find( '.sunshine-plp-cost' ).empty().append( $( '<span class="sunshine-plp-error">' ).text( message ) );
			} );
		} ).always( function() {
			costBusy = false;
			nextCosts();
		} );
	}

	$rows.on( 'change', 'input[type="checkbox"]', function() {
		var $row = $( this ).closest( 'tr' );
		if ( $( this ).is( ':checked' ) ) {
			askCost( $row );
		} else {
			costQueue = costQueue.filter( function( $queued ) {
				return $queued[0] !== $row[0];
			} );
			$row.find( '.sunshine-plp-cost' ).empty();
			$row.find( '.sunshine-plp-price input' ).val( '' ).removeData( 'typed' );
		}
		updateAddButton();
	} );

	// Typing in a row checks it, and a typed price is the photographer's, so the rule leaves it.
	$rows.on( 'input', '.sunshine-plp-price input', function() {
		$( this ).data( 'typed', '' !== $.trim( $( this ).val() ) );
	} );
	$rows.on( 'input', 'input[type="text"]', function() {
		var $check = $( this ).closest( 'tr' ).find( 'input[type="checkbox"]' );
		if ( ! $check.is( ':checked' ) && ! $check.is( ':disabled' ) ) {
			$check.prop( 'checked', true ).trigger( 'change' );
		}
	} );

	$choices.on( 'change', 'select', function() {
		// A request still on its way finishes and is thrown away; only one runs at a time.
		costVersion++;
		costQueue = [];
		checkedRows().each( function() {
			askCost( $( this ) );
		} );
	} );

	$rule.add( $amount ).add( $round ).on( 'input change', function() {
		checkedRows().each( function() {
			fillPrice( $( this ) );
		} );
	} );

	$productCategory.on( 'change', function() {
		$newCategory.toggle( 'new' === $productCategory.val() );
		if ( 'new' === $productCategory.val() ) {
			$newCategory.trigger( 'focus' );
		}
	} );

	/* Adding */

	// While products are added, nothing that goes into them can change.
	function lockForm( locked ) {
		$choices.find( 'select' ).add( $search ).add( $rule ).add( $amount ).add( $round ).add( $productCategory ).add( $newCategory ).add( $taxable ).add( $groups.find( 'button' ) ).add( $searchButton ).add( $category ).prop( 'disabled', locked );
		$rows.find( 'tr' ).filter( function() {
			return ! $( this ).data( 'added' );
		} ).find( 'input' ).prop( 'disabled', locked );
	}

	function updateAddButton() {
		var count = checkedRows().length;
		$add.prop( 'disabled', adding || ! count );
		if ( ! adding ) {
			$addStatus.text( count ? strings.checked.replace( '%d', count ) : '' );
		}
	}

	$add.on( 'click', function() {
		var rows = checkedRows().toArray().map( function( row ) {
			return $( row );
		} );
		if ( ! rows.length ) {
			$addStatus.text( strings.none_checked );
			return;
		}
		if ( ! allChosen() ) {
			$addStatus.text( strings.choose_first );
			return;
		}
		var missing = rows.some( function( $row ) {
			return ! $.trim( $row.find( '.sunshine-plp-name' ).val() ) || null === readAmount( $row.find( '.sunshine-plp-price input' ).val() );
		} );
		if ( missing ) {
			$addStatus.text( markup ? strings.needs_markup : strings.needs_price );
			return;
		}
		if ( 'new' === $productCategory.val() && ! $.trim( $newCategory.val() ) ) {
			$addStatus.text( strings.needs_category );
			$newCategory.trigger( 'focus' );
			return;
		}

		adding = true;
		$add.prop( 'disabled', true );
		var total = rows.length;
		var done = 0;
		var failed = 0;
		var choices = chosen();
		var group = currentGroup;
		var category = $productCategory.val();
		var newCategory = $newCategory.val();
		var taxable = $taxable.is( ':checked' ) ? 1 : '';
		var jobs = rows.map( function( $row ) {
			return {
				$row: $row,
				item: $row.data( 'item' ),
				name: $row.find( '.sunshine-plp-name' ).val(),
				price: $row.find( '.sunshine-plp-price input' ).val()
			};
		} );
		lockForm( true );

		function next() {
			if ( ! jobs.length ) {
				adding = false;
				lockForm( false );
				updateAddButton();
				var $link = $( '<a>' ).attr( 'href', config.products_url ).text( strings.done );
				$addStatus.empty();
				if ( failed ) {
					$addStatus.append( $( '<span class="sunshine-plp-error">' ).text( strings.some_failed.replace( '%1$d', total - failed ).replace( '%2$d', failed ) ), ' ' );
				}
				$addStatus.append( $link );
				return;
			}
			var job = jobs.shift();
			var $row = job.$row;
			$row.find( '.sunshine-plp-price .sunshine-plp-error' ).remove();
			$addStatus.text( strings.progress.replace( '%1$d', done + 1 ).replace( '%2$d', total ) );
			request( 'create', {
				group: group,
				item: job.item,
				choices: choices,
				name: job.name,
				price: job.price,
				category: category,
				new_category: newCategory,
				taxable: taxable
			} ).done( function( reply ) {
				$row.data( 'added', true );
				$row.find( 'input' ).prop( 'disabled', true );
				$row.find( '.sunshine-plp-price' ).append(
					$( '<small class="sunshine-plp-added">' ).text( strings.added ),
					$( '<small>' ).append( $( '<a target="_blank">' ).attr( 'href', reply.edit_url ).text( strings.edit ) )
				);
				// A new category was made with the first product, so the rest go in it too.
				if ( 'new' === category && reply.category ) {
					category = String( reply.category );
					$productCategory.find( 'option[value="new"]' ).before( $( '<option>' ).val( category ).text( $.trim( newCategory ) ) );
					$productCategory.val( category );
					$newCategory.hide().val( '' );
				}
			} ).fail( function( message ) {
				failed++;
				$row.find( '.sunshine-plp-price' ).append( $( '<small class="sunshine-plp-error">' ).text( message ) );
			} ).always( function() {
				done++;
				next();
			} );
		}
		next();
	} );

} );
