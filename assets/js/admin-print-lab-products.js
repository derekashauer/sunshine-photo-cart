/**
 * Add from Print Lab: pick a lab product, pick its options, check its sizes, and add them all with
 * one price rule. The lab's own code answers each request; see includes/admin/print-lab-products.php.
 */
jQuery( function( $ ) {

	var config = window.sunshine_print_lab_products;
	if ( ! config ) {
		return;
	}
	var strings = config.strings;
	var markup = 'markup' === config.pricing;

	var $findStep = $( '#sunshine-plp-step-find' );
	var $optionsStep = $( '#sunshine-plp-step-options' );
	var $itemsStep = $( '#sunshine-plp-step-items' );
	var $chosen = $( '#sunshine-plp-chosen' );
	var $change = $( '#sunshine-plp-change' );
	var $search = $( '#sunshine-plp-search' );
	var $searchButton = $( '#sunshine-plp-search-button' );
	var $category = $( '#sunshine-plp-category' );
	var $status = $( '#sunshine-plp-status' );
	var $groups = $( '#sunshine-plp-groups' );
	var $groupName = $( '#sunshine-plp-group-name' );
	var $choices = $( '#sunshine-plp-choices' );
	var $filter = $( '#sunshine-plp-filter' );
	var $count = $( '#sunshine-plp-count' );
	var $rows = $( '#sunshine-plp-items tbody' );
	var $rules = $( 'input[name="sunshine-plp-rule"]' );
	var $unit = $( '#sunshine-plp-unit' );
	var $amount = $( '#sunshine-plp-amount' );
	var $round = $( '#sunshine-plp-round' );
	var $example = $( '#sunshine-plp-example' );
	var $productCategory = $( '#sunshine-plp-product-category' );
	var $newCategory = $( '#sunshine-plp-new-category' );
	var $taxable = $( '#sunshine-plp-taxable' );
	var $total = $( '#sunshine-plp-total' );
	var $add = $( '#sunshine-plp-add' );
	var $addStatus = $( '#sunshine-plp-add-status' );
	var columns = $( '#sunshine-plp-items thead th' ).length;

	var currentGroup = '';
	var costVersion = 0;
	var groupsVersion = 0;
	var itemsVersion = 0;
	var costQueue = [];
	var costBusy = false;
	var adding = false;
	var finished = '';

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

	function money( value ) {
		return config.money.replace( '%s', writeAmount( value ).replace( new RegExp( '\\' + ( config.decimal || '.' ) + '0+$' ), '' ) );
	}

	/* Step numbers follow the steps shown, so a product with no options goes 1, 2. */
	function numberSteps() {
		var number = 0;
		$( '.sunshine-plp-step' ).not( '[hidden]' ).each( function() {
			$( this ).find( '.sunshine-plp-step-number' ).text( ++number );
		} );
	}

	/* Step 1: choose a product */

	if ( config.has_category ) {
		request( 'categories', {} ).done( function( data ) {
			$.each( data.categories || [], function( i, category ) {
				var indent = new Array( ( parseInt( category.depth, 10 ) || 0 ) + 1 ).join( '— ' );
				$category.append( $( '<option>' ).val( category.id ).text( indent + category.name ) );
			} );
			$category.prop( 'disabled', false );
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
			$search.trigger( 'focus' );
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
			$search.val( '' );
			findGroups( { category: $category.val() } );
		}
	} );

	$groups.on( 'click', 'button', function() {
		if ( adding ) {
			return;
		}
		openGroup( $( this ).data( 'group' ) );
	} );

	// Back to the list of products. What was checked for the last one is dropped.
	$change.on( 'click', function() {
		if ( adding ) {
			return;
		}
		$findStep.addClass( 'is-open' ).removeClass( 'is-done' );
		$change.prop( 'hidden', true );
		$chosen.text( '' );
		( $search.length ? $search : $groups.find( 'button' ).first() ).trigger( 'focus' );
	} );

	/* Steps 2 and 3: options and the list */

	function openGroup( group ) {
		var version = ++itemsVersion;
		currentGroup = String( group.id );
		costVersion++;
		costQueue = [];
		finished = '';
		$filter.val( '' );
		$findStep.removeClass( 'is-open' ).addClass( 'is-done' );
		$chosen.text( group.name );
		$change.prop( 'hidden', false );
		$optionsStep.prop( 'hidden', true );
		$itemsStep.prop( 'hidden', false ).addClass( 'is-open' );
		$groupName.text( '' );
		$rows.empty().append( messageRow( strings.loading ) );
		$choices.empty();
		numberSteps();
		update();

		request( 'items', { group: currentGroup, group_name: group.name } ).done( function( reply ) {
			// Another product was picked while this one loaded.
			if ( version !== itemsVersion ) {
				return;
			}
			$rows.empty();
			$choices.empty();
			if ( ! reply.items.length ) {
				$rows.append( messageRow( strings.no_items ) );
				return;
			}
			$.each( reply.choices, function( i, choice ) {
				var id = 'sunshine-plp-choice-' + i;
				var $select = $( '<select>' ).attr( 'id', id ).attr( 'data-choice', choice.id ).addClass( 'is-missing' );
				$select.append( $( '<option value="">' ).text( strings.choose ) );
				$.each( choice.values, function( value, label ) {
					$select.append( $( '<option>' ).val( value ).text( label ) );
				} );
				$choices.append( $( '<div>' ).append( $( '<label>' ).attr( 'for', id ).text( choice.label ), $select ) );
			} );
			$optionsStep.prop( 'hidden', ! reply.choices.length ).toggleClass( 'is-open', !! reply.choices.length );
			$.each( reply.items, function( i, item ) {
				$rows.append( itemRow( item ) );
			} );
			numberSteps();
			countShown();
			update();
		} ).fail( function( message ) {
			if ( version === itemsVersion ) {
				$rows.empty().append( messageRow( message ) );
			}
		} );
	}

	function messageRow( text ) {
		return $( '<tr class="sunshine-plp-empty">' ).append( $( '<td>' ).attr( 'colspan', columns ).text( text ) );
	}

	function itemRow( item ) {
		var $row = $( '<tr>' ).data( 'item', String( item.id ) );
		var $check = $( '<input type="checkbox">' ).attr( 'aria-label', item.name );
		var $size = $( '<td class="sunshine-plp-size">' ).append( $( '<strong>' ).text( item.name ) );
		if ( item.detail ) {
			$size.append( $( '<small>' ).text( item.detail ) );
		}
		if ( item.existing ) {
			$size.append( $( '<span class="sunshine-plp-have">' ).text( item.existing ) );
		}
		$row.append(
			$( '<td class="sunshine-plp-check">' ).append( $check ),
			$size,
			$( '<td>' ).append(
				$( '<input type="text" class="sunshine-plp-name sunshine-plp-edit">' ).val( item.title || item.name ).attr( 'aria-label', item.name ),
				$( '<span class="sunshine-plp-muted">' ).text( '—' )
			),
			markup ? $() : $( '<td class="sunshine-plp-cost sunshine-plp-num">' ),
			$( '<td class="sunshine-plp-price sunshine-plp-num">' ).append(
				$( '<input type="text" inputmode="decimal" class="sunshine-plp-edit">' ).attr( 'aria-label', item.name ),
				$( '<span class="sunshine-plp-muted">' ).text( '—' )
			)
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

	function countShown() {
		var all = $rows.find( 'tr' ).not( '.sunshine-plp-empty' );
		var shown = all.filter( ':visible' ).length;
		$count.text( shown === all.length ? '' : shown + ' / ' + all.length );
		$rows.find( '.sunshine-plp-nomatch' ).remove();
		if ( all.length && ! shown ) {
			$rows.append( messageRow( strings.no_match ).addClass( 'sunshine-plp-nomatch' ) );
		}
	}

	// Checked rows stay in view while filtering, so nothing checked goes missing.
	$filter.on( 'input', function() {
		var typed = sizeText( $filter.val() );
		var parts = typed.match( /^(\d+)x(\d+)$/ );
		var patterns = typed ? [ sizePattern( typed ) ] : [];
		if ( parts ) {
			patterns.push( sizePattern( parts[ 2 ] + 'x' + parts[ 1 ] ) );
		}
		$rows.find( 'tr' ).not( '.sunshine-plp-empty' ).each( function() {
			var $row = $( this );
			var text = sizeText( $row.find( '.sunshine-plp-size strong' ).text() + ' ' + $row.find( '.sunshine-plp-size small' ).text() );
			var shown = $row.hasClass( 'is-checked' ) || ! patterns.length || patterns.some( function( pattern ) {
				return pattern.test( text );
			} );
			$row.toggle( shown );
		} );
		countShown();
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
		return $rows.find( 'tr.is-checked' ).not( '.is-added' );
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

	function rule() {
		return $rules.filter( ':checked' ).val();
	}

	function priceFor( cost ) {
		var amount = readAmount( $amount.val() );
		if ( null === cost || null === amount ) {
			return null;
		}
		var price = 'add' === rule() ? cost + amount : cost * amount;
		if ( $round.is( ':checked' ) ) {
			price = Math.ceil( price - 0.000001 );
		}
		return price;
	}

	// A worked example under the rule, from the first cost on screen, so the numbers make sense.
	function showExample() {
		if ( markup || ! $example.length ) {
			return;
		}
		$unit.text( 'add' === rule() ? '+' : '×' );
		var cost = null;
		checkedRows().each( function() {
			if ( null === cost && undefined !== $( this ).data( 'cost' ) ) {
				cost = $( this ).data( 'cost' );
			}
		} );
		var sample = null === cost ? 10 : cost;
		var price = priceFor( sample );
		$example.text( null === price ? '' : strings.example.replace( '%1$s', money( sample ) ).replace( '%2$s', money( price ) ) );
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
			$cell.text( '—' );
			return;
		}
		$cell.text( strings.loading );
		costQueue.push( $row );
		nextCosts();
	}

	function nextCosts() {
		if ( costBusy || ! costQueue.length ) {
			update();
			return;
		}
		var batch = costQueue.splice( 0, 10 );
		var version = costVersion;
		costBusy = true;
		update();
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
				if ( ! $row.hasClass( 'is-checked' ) ) {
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
			showExample();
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

	function setChecked( $row, checked ) {
		$row.toggleClass( 'is-checked', checked ).find( 'input[type="checkbox"]' ).prop( 'checked', checked );
		if ( checked ) {
			askCost( $row );
		} else {
			costQueue = costQueue.filter( function( $queued ) {
				return $queued[0] !== $row[0];
			} );
			$row.find( '.sunshine-plp-cost' ).empty();
			$row.find( '.sunshine-plp-price input' ).val( '' ).removeData( 'typed' );
			$row.find( '.sunshine-plp-error' ).remove();
		}
		finished = '';
		update();
	}

	$rows.on( 'change', 'input[type="checkbox"]', function() {
		setChecked( $( this ).closest( 'tr' ), $( this ).is( ':checked' ) );
	} );

	// The whole row checks it, not only the small box.
	$rows.on( 'click', 'tr', function( event ) {
		var $row = $( this );
		if ( adding || $row.hasClass( 'is-added' ) || $row.hasClass( 'sunshine-plp-empty' ) || $( event.target ).is( 'input, a, label, button' ) ) {
			return;
		}
		setChecked( $row, ! $row.hasClass( 'is-checked' ) );
	} );

	// A typed price is the photographer's, so the rule leaves it alone.
	$rows.on( 'input', '.sunshine-plp-price input', function() {
		$( this ).data( 'typed', '' !== $.trim( $( this ).val() ) );
		update();
	} );
	$rows.on( 'input', '.sunshine-plp-name', update );

	$choices.on( 'change', 'select', function() {
		$( this ).toggleClass( 'is-missing', ! $( this ).val() );
		// A request still on its way finishes and is thrown away; only one runs at a time.
		costVersion++;
		costQueue = [];
		checkedRows().each( function() {
			askCost( $( this ) );
		} );
		update();
	} );

	$rules.add( $amount ).add( $round ).on( 'input change', function() {
		checkedRows().each( function() {
			fillPrice( $( this ) );
		} );
		showExample();
		update();
	} );

	$productCategory.on( 'change', function() {
		var isNew = 'new' === $productCategory.val();
		$newCategory.prop( 'hidden', ! isNew );
		if ( isNew ) {
			$newCategory.trigger( 'focus' );
		}
		update();
	} );
	$newCategory.on( 'input', update );

	/* The button, and what's still needed before it works */

	function problem() {
		var rows = checkedRows();
		if ( ! rows.length ) {
			return strings.none_checked;
		}
		if ( ! allChosen() ) {
			return strings.pick_options;
		}
		if ( costBusy || costQueue.length ) {
			return strings.waiting_cost;
		}
		var missing = rows.toArray().some( function( row ) {
			return ! $.trim( $( row ).find( '.sunshine-plp-name' ).val() ) || null === readAmount( $( row ).find( '.sunshine-plp-price input' ).val() );
		} );
		if ( missing ) {
			return markup ? strings.needs_markup : strings.needs_price;
		}
		if ( 'new' === $productCategory.val() && ! $.trim( $newCategory.val() ) ) {
			return strings.needs_category;
		}
		return '';
	}

	function update() {
		var count = checkedRows().length;
		$total.text( count );
		if ( adding ) {
			return;
		}
		var why = problem();
		$add.prop( 'disabled', '' !== why );
		$addStatus.removeClass( 'is-problem is-done' );
		if ( finished && ! count ) {
			$addStatus.html( finished );
			return;
		}
		$addStatus.text( why );
	}

	// While products are added, nothing that goes into them can change.
	function lockForm( locked ) {
		$choices.find( 'select' ).add( $search ).add( $rules ).add( $amount ).add( $round ).add( $productCategory ).add( $newCategory ).add( $taxable ).add( $searchButton ).add( $category ).add( $change ).prop( 'disabled', locked );
		$rows.find( 'tr' ).not( '.is-added' ).find( 'input' ).prop( 'disabled', locked );
	}

	$add.on( 'click', function() {
		if ( problem() ) {
			update();
			return;
		}
		var jobs = checkedRows().toArray().map( function( row ) {
			var $row = $( row );
			return {
				$row: $row,
				item: $row.data( 'item' ),
				name: $row.find( '.sunshine-plp-name' ).val(),
				price: $row.find( '.sunshine-plp-price input' ).val()
			};
		} );
		var total = jobs.length;
		var done = 0;
		var failed = 0;
		var choices = chosen();
		var group = currentGroup;
		var category = $productCategory.val();
		var newCategory = $newCategory.val();
		var taxable = $taxable.is( ':checked' ) ? 1 : '';

		adding = true;
		$add.prop( 'disabled', true );
		lockForm( true );

		function next() {
			if ( ! jobs.length ) {
				adding = false;
				lockForm( false );
				var $link = $( '<a>' ).attr( 'href', config.products_url ).text( strings.done );
				var $message = $( '<span>' ).text( failed ? strings.some_failed.replace( '%1$d', total - failed ).replace( '%2$d', failed ) : strings.all_added.replace( '%d', total - failed ) );
				finished = $( '<div>' ).append( $message, $link ).html();
				update();
				$addStatus.addClass( failed ? 'is-problem' : 'is-done' );
				if ( failed ) {
					$addStatus.html( finished );
				}
				return;
			}
			var job = jobs.shift();
			var $row = job.$row;
			$row.find( '.sunshine-plp-error' ).remove();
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
				$row.removeClass( 'is-checked' ).addClass( 'is-added' ).find( 'input' ).prop( 'disabled', true );
				$row.find( '.sunshine-plp-price' ).append(
					$( '<span class="sunshine-plp-added">' ).text( strings.added ),
					$( '<a class="sunshine-plp-added" target="_blank">' ).attr( 'href', reply.edit_url ).text( strings.edit )
				);
				// A new category was made with the first product, so the rest go in it too.
				if ( 'new' === category && reply.category ) {
					category = String( reply.category );
					$productCategory.find( 'option[value="new"]' ).before( $( '<option>' ).val( category ).text( $.trim( newCategory ) ) );
					$productCategory.val( category );
					$newCategory.prop( 'hidden', true ).val( '' );
				}
			} ).fail( function( message ) {
				failed++;
				$row.find( '.sunshine-plp-price' ).append( $( '<span class="sunshine-plp-error">' ).text( message ) );
			} ).always( function() {
				done++;
				next();
			} );
		}
		next();
	} );

	numberSteps();
	showExample();
	update();

} );
