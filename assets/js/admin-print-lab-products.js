/**
 * Add from Print Lab: one list of the lab's products. Open any of them, check what to sell, and
 * add everything checked, across products, with one price rule and one click. The lab's own code
 * answers each request; see includes/admin/print-lab-products.php.
 */
jQuery( function( $ ) {

	var config = window.sunshine_print_lab_products;
	if ( ! config ) {
		return;
	}
	var strings = config.strings;
	var markup = 'markup' === config.pricing;

	// The most rows "Check all shown" checks when each needs a cost from the lab, which limits requests.
	var CHECK_ALL_LIMIT = 60;

	var $search = $( '#sunshine-plp-search' );
	var $searchButton = $( '#sunshine-plp-search-button' );
	var $category = $( '#sunshine-plp-category' );
	var $status = $( '#sunshine-plp-status' );
	var $groups = $( '#sunshine-plp-groups' );
	var $everything = $( '#sunshine-plp-check-everything' );
	var template = document.getElementById( 'sunshine-plp-group-template' );
	var $rules = $( 'input[name="sunshine-plp-rule"]' );
	var $unit = $( '#sunshine-plp-unit' );
	var $amount = $( '#sunshine-plp-amount' );
	var $round = $( '#sunshine-plp-round' );
	var $example = $( '#sunshine-plp-example' );
	var $taxable = $( '#sunshine-plp-taxable' );
	var $total = $( '#sunshine-plp-total' );
	var $picked = $( '#sunshine-plp-picked' );
	var $add = $( '#sunshine-plp-add' );
	var $addStatus = $( '#sunshine-plp-add-status' );

	// One entry per product shown, by the lab's ID for it.
	var sections = {};
	var order = [];
	var groupsVersion = 0;
	var costQueue = [];
	var costBusy = false;
	var adding = false;
	var finished = '';
	var sectionCount = 0;
	var categoriesLoaded = false;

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

	function allSections() {
		return order.map( function( id ) {
			return sections[ id ];
		} );
	}

	/* Finding products */

	if ( config.has_category ) {
		request( 'categories', {} ).done( function( data ) {
			$.each( data.categories || [], function( i, category ) {
				var indent = new Array( ( parseInt( category.depth, 10 ) || 0 ) + 1 ).join( '— ' );
				$category.append( $( '<option>' ).val( category.id ).text( indent + category.name ) );
			} );
			categoriesLoaded = true;
			$category.prop( 'disabled', false );
		} ).fail( showStatus );
	}

	// New results replace the list, but a product with something checked stays, so nothing
	// checked is lost by searching for the next thing.
	function showGroups( groups ) {
		var keep = allSections().filter( function( section ) {
			return section.$rows.find( 'tr.is-checked' ).length;
		} );
		allSections().forEach( function( section ) {
			if ( keep.indexOf( section ) < 0 ) {
				section.$el.remove();
				delete sections[ section.id ];
			}
		} );
		order = keep.map( function( section ) {
			return section.id;
		} );
		// Kept products fold up, so the new results are in view; the panel still lists them.
		keep.forEach( closeSection );
		groups.forEach( function( group ) {
			if ( ! sections[ String( group.id ) ] ) {
				addSection( group );
			}
		} );
		// A short list opens all at once, so everything is on one screen.
		if ( config.has_groups && groups.length <= 8 ) {
			allSections().forEach( openSection );
		}
		updateEverything();
	}

	function findGroups( data ) {
		var version = ++groupsVersion;
		showStatus( strings.loading );
		request( 'groups', data ).done( function( reply ) {
			// A newer search was sent while this one was on its way.
			if ( version !== groupsVersion ) {
				return;
			}
			showStatus( '' );
			if ( ! reply.groups || ! reply.groups.length ) {
				showStatus( config.has_search || config.has_category ? strings.no_results : strings.nothing_listed );
			}
			showGroups( reply.groups || [] );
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
		if ( $category.val() && ! adding ) {
			$search.val( '' );
			findGroups( { category: $category.val() } );
		}
	} );

	/* One product's section */

	function addSection( group ) {
		var $el = $( template.content.cloneNode( true ) ).children().first();
		var section = {
			id: String( group.id ),
			name: group.name,
			$el: $el,
			$head: $el.find( '.sunshine-plp-group-head' ),
			$body: $el.find( '.sunshine-plp-group-body' ),
			$choices: $el.find( '.sunshine-plp-options' ),
			$rows: $el.find( 'tbody' ),
			$filter: $el.find( '.sunshine-plp-filter-input' ),
			$count: $el.find( '.sunshine-plp-count' ),
			$checkAll: $el.find( '.sunshine-plp-check-all' ),
			$catSelect: $el.find( '.sunshine-plp-cat-select' ),
			$catName: $el.find( '.sunshine-plp-cat-name' ),
			number: ++sectionCount,
			columns: $el.find( 'thead th' ).length,
			state: '',
			costVersion: 0
		};
		$el.data( 'section', section );
		$el.find( '.sunshine-plp-group-name' ).text( group.name );
		// A store category with the same name is picked; otherwise a new one named after the lab's
		// product, which the photographer can rename.
		var $match = section.$catSelect.find( 'option' ).filter( function() {
			return 'new' !== this.value && sameName( $( this ).text(), group.name );
		} ).first();
		section.$catSelect.val( $match.length ? $match.val() : 'new' );
		section.$catName.val( group.name );
		showCategoryName( section );
		sections[ section.id ] = section;
		order.push( section.id );
		$groups.append( $el );
		return section;
	}

	function sameName( a, b ) {
		return $.trim( a ).toLowerCase() === $.trim( b ).toLowerCase();
	}

	function showCategoryName( section ) {
		section.$catName.closest( 'label' ).prop( 'hidden', 'new' !== section.$catSelect.val() );
	}

	$groups.on( 'change', '.sunshine-plp-cat-select', function() {
		var section = $( this ).closest( '.sunshine-plp-group' ).data( 'section' );
		showCategoryName( section );
		if ( 'new' === section.$catSelect.val() ) {
			section.$catName.trigger( 'focus' ).trigger( 'select' );
		}
		update();
	} );
	$groups.on( 'input', '.sunshine-plp-cat-name', update );

	// A category made while adding is offered in every product's list from then on.
	function addCategoryOption( id, name ) {
		var $selects = $groups.find( '.sunshine-plp-cat-select' ).add( $( template.content ).find( '.sunshine-plp-cat-select' ) );
		$selects.each( function() {
			var $select = $( this );
			if ( ! $select.find( 'option' ).filter( function() {
				return this.value === id;
			} ).length ) {
				$select.find( 'option[value="new"]' ).before( $( '<option>' ).val( id ).text( name ) );
			}
		} );
		// Any other product waiting to make a category by this name uses this one instead.
		allSections().forEach( function( section ) {
			if ( 'new' === section.$catSelect.val() && sameName( section.$catName.val(), name ) ) {
				section.$catSelect.val( id );
				showCategoryName( section );
			}
		} );
	}

	function openSection( section ) {
		section.$head.attr( 'aria-expanded', 'true' );
		section.$el.addClass( 'is-open' );
		section.$body.prop( 'hidden', false );
		if ( ! section.state ) {
			loadSection( section );
		}
	}

	function closeSection( section ) {
		section.$head.attr( 'aria-expanded', 'false' );
		section.$el.removeClass( 'is-open' );
		section.$body.prop( 'hidden', true );
	}

	$groups.on( 'click', '.sunshine-plp-group-head', function() {
		if ( adding ) {
			return;
		}
		var section = $( this ).closest( '.sunshine-plp-group' ).data( 'section' );
		if ( 'true' === section.$head.attr( 'aria-expanded' ) ) {
			closeSection( section );
		} else {
			openSection( section );
		}
	} );

	function loadSection( section ) {
		section.state = 'loading';
		section.$rows.empty().append( messageRow( section, strings.loading ) );
		section.$checkAll.prop( 'disabled', true );
		request( 'items', { group: section.id, group_name: section.name } ).done( function( reply ) {
			section.state = 'loaded';
			section.$rows.empty();
			section.$choices.empty();
			// With nothing to add, only the reason shows: no category, search or "Check all".
			section.$el.toggleClass( 'is-empty', ! reply.items.length );
			if ( ! reply.items.length ) {
				section.$rows.append( messageRow( section, strings.no_items ) );
				updateEverything();
				return;
			}
			if ( reply.choices.length ) {
				section.$choices.append( $( '<p class="sunshine-plp-options-note">' ).text( strings.options_note ) );
			}
			$.each( reply.choices, function( i, choice ) {
				var id = 'sunshine-plp-choice-' + section.number + '-' + i;
				var $select = $( '<select>' ).attr( 'id', id ).attr( 'data-choice', choice.id ).addClass( 'is-missing' );
				$select.append( $( '<option value="">' ).text( strings.choose ) );
				$.each( choice.values, function( value, label ) {
					$select.append( $( '<option>' ).val( value ).text( label ) );
				} );
				section.$choices.append( $( '<div class="sunshine-plp-option">' ).append( $( '<label>' ).attr( 'for', id ).text( choice.label ), $select ) );
			} );
			section.hasChoices = reply.choices.length > 0;
			$.each( reply.items, function( i, item ) {
				section.$rows.append( itemRow( section, item ) );
			} );
			filterRows( section );
			updateEverything();
		} ).fail( function( message ) {
			section.state = '';
			section.$el.addClass( 'is-empty' );
			section.$rows.empty().append( messageRow( section, message ) );
		} );
	}

	function messageRow( section, text ) {
		return $( '<tr class="sunshine-plp-empty">' ).append( $( '<td>' ).attr( 'colspan', section.columns ).text( text ) );
	}

	function itemRow( section, item ) {
		var $row = $( '<tr>' ).data( { item: String( item.id ), section: section } );
		var $check = $( '<input type="checkbox">' ).attr( 'aria-label', section.name + ' ' + item.name );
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

	// Checked rows stay in view while filtering, so nothing checked goes missing.
	function filterRows( section ) {
		var typed = sizeText( section.$filter.val() );
		var parts = typed.match( /^(\d+)x(\d+)$/ );
		var patterns = typed ? [ sizePattern( typed ) ] : [];
		if ( parts ) {
			patterns.push( sizePattern( parts[ 2 ] + 'x' + parts[ 1 ] ) );
		}
		var $all = section.$rows.find( 'tr' ).not( '.sunshine-plp-empty' );
		$all.each( function() {
			var $row = $( this );
			var text = sizeText( $row.find( '.sunshine-plp-size strong' ).text() + ' ' + $row.find( '.sunshine-plp-size small' ).text() );
			var shown = $row.hasClass( 'is-checked' ) || ! patterns.length || patterns.some( function( pattern ) {
				return pattern.test( text );
			} );
			$row.toggle( shown );
		} );
		var shown = $all.filter( function() {
			return 'none' !== this.style.display;
		} ).length;
		section.$count.text( shown === $all.length ? '' : shown + ' / ' + $all.length );
		section.$rows.find( '.sunshine-plp-nomatch' ).remove();
		if ( $all.length && ! shown ) {
			section.$rows.append( messageRow( section, strings.no_match ).addClass( 'sunshine-plp-nomatch' ) );
		}
		// A short list needs no find box. "Check all" stays in place and turns off when it has
		// nothing to do, so the row doesn't jump around.
		section.$filter.closest( '.sunshine-plp-filter' ).prop( 'hidden', $all.length <= 8 );
		checkAllButton( section );
	}

	// "Check all" turns into "Uncheck all" once every row shown is checked.
	function checkAllButton( section ) {
		var filtered = '' !== $.trim( section.$filter.val() );
		var uncheck = ! shownUnchecked( section ).length && shownChecked( section ).length > 0;
		section.$checkAll.data( 'uncheck', uncheck ).prop( 'disabled', adding || ( ! uncheck && ! shownUnchecked( section ).length ) ).text(
			uncheck ? ( filtered ? strings.uncheck_shown : strings.uncheck_all ) : ( filtered ? strings.check_shown : strings.check_all )
		);
	}

	$groups.on( 'input', '.sunshine-plp-filter-input', function() {
		filterRows( $( this ).closest( '.sunshine-plp-group' ).data( 'section' ) );
	} );
	$groups.on( 'keydown', '.sunshine-plp-filter-input', function( event ) {
		if ( 13 === event.which ) {
			event.preventDefault();
		}
	} );

	function shownUnchecked( section ) {
		return section.$rows.find( 'tr' ).not( '.sunshine-plp-empty, .is-checked, .is-added' ).filter( function() {
			return 'none' !== this.style.display;
		} );
	}

	function shownChecked( section ) {
		return section.$rows.find( 'tr.is-checked' ).not( '.is-added' ).filter( function() {
			return 'none' !== this.style.display;
		} );
	}

	$groups.on( 'click', '.sunshine-plp-check-all', function() {
		var section = $( this ).closest( '.sunshine-plp-group' ).data( 'section' );
		if ( $( this ).data( 'uncheck' ) ) {
			shownChecked( section ).each( function() {
				setChecked( $( this ), false );
			} );
			return;
		}
		var $rows = shownUnchecked( section );
		if ( ! markup && $rows.length > CHECK_ALL_LIMIT ) {
			section.$count.text( strings.filter_first );
			section.$filter.trigger( 'focus' );
			return;
		}
		$rows.each( function() {
			setChecked( $( this ), true );
		} );
	} );

	// Every product in a short catalog, opened and checked in one click.
	function updateEverything() {
		var list = allSections();
		var ready = config.has_groups && list.length && list.every( function( section ) {
			return 'loaded' === section.state && ! section.hasChoices;
		} );
		var rows = ready ? list.reduce( function( count, section ) {
			return count + section.$rows.find( 'tr' ).not( '.sunshine-plp-empty, .is-added' ).length;
		}, 0 ) : 0;
		var left = ready ? list.reduce( function( count, section ) {
			return count + section.$rows.find( 'tr' ).not( '.sunshine-plp-empty, .is-added, .is-checked' ).length;
		}, 0 ) : 0;
		// Shown once the catalog allows it, then it turns into "Uncheck all" when everything is checked.
		$everything.prop( 'hidden', ! ready || ! rows || ( ! markup && rows > CHECK_ALL_LIMIT ) ).prop( 'disabled', adding ).data( 'uncheck', ! left ).text( ( left ? strings.check_everything : strings.uncheck_everything ).replace( '%d', rows ) );
	}

	$everything.on( 'click', function() {
		if ( $everything.data( 'uncheck' ) ) {
			checkedRows().each( function() {
				setChecked( $( this ), false );
			} );
			return;
		}
		allSections().forEach( function( section ) {
			section.$filter.val( '' );
			filterRows( section );
			shownUnchecked( section ).each( function() {
				setChecked( $( this ), true );
			} );
		} );
	} );

	/* Costs and prices */

	function chosen( section ) {
		var values = {};
		section.$choices.find( 'select' ).each( function() {
			if ( $( this ).val() ) {
				values[ $( this ).data( 'choice' ) ] = $( this ).val();
			}
		} );
		return values;
	}

	function allChosen( section ) {
		return section.$choices.find( 'select' ).filter( function() {
			return ! $( this ).val();
		} ).length === 0;
	}

	function checkedRows() {
		return $groups.find( 'tr.is-checked' ).not( '.is-added' );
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

	// An amount field takes only numbers and the store's decimal mark; anything else typed or
	// pasted is dropped where it lands.
	function onlyAmount( input ) {
		var keep = new RegExp( '[^0-9\\' + ( config.decimal || '.' ) + ']', 'g' );
		var before = input.value;
		var after = before.replace( keep, '' );
		if ( after !== before ) {
			var caret = before.slice( 0, input.selectionStart ).replace( keep, '' ).length;
			input.value = after;
			input.setSelectionRange( caret, caret );
		}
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

	// A worked example under the rule, from a real cost on screen when there is one.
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
		var section = $row.data( 'section' );
		var $cell = $row.find( '.sunshine-plp-cost' );
		$row.removeData( 'cost' );
		// The old price was for the old options, so it can't be added until the new cost is in.
		var $price = $row.find( '.sunshine-plp-price input' );
		if ( ! $price.data( 'typed' ) ) {
			$price.val( '' );
		}
		if ( ! allChosen( section ) ) {
			$cell.text( '—' );
			return;
		}
		$cell.text( strings.loading );
		costQueue.push( $row );
		nextCosts();
	}

	// Costs are asked for 10 at a time, one product at a time, one request after another.
	function nextCosts() {
		if ( costBusy || ! costQueue.length ) {
			update();
			return;
		}
		var section = costQueue[0].data( 'section' );
		var batch = costQueue.filter( function( $row ) {
			return $row.data( 'section' ) === section;
		} ).slice( 0, 10 );
		costQueue = costQueue.filter( function( $row ) {
			return batch.indexOf( $row ) < 0;
		} );
		var version = section.costVersion;
		costBusy = true;
		update();
		request( 'costs', {
			group: section.id,
			items: batch.map( function( $row ) {
				return $row.data( 'item' );
			} ),
			choices: chosen( section )
		} ).done( function( reply ) {
			if ( version !== section.costVersion ) {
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
			if ( version !== section.costVersion ) {
				return;
			}
			$.each( batch, function( i, $row ) {
				if ( $row.hasClass( 'is-checked' ) ) {
					$row.find( '.sunshine-plp-cost' ).empty().append( $( '<span class="sunshine-plp-error">' ).text( message ) );
				}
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

	$groups.on( 'change', 'tbody input[type="checkbox"]', function() {
		if ( adding ) {
			$( this ).prop( 'checked', ! $( this ).is( ':checked' ) );
			return;
		}
		setChecked( $( this ).closest( 'tr' ), $( this ).is( ':checked' ) );
	} );

	// The whole row checks it, not only the small box.
	$groups.on( 'click', 'tbody tr', function( event ) {
		var $row = $( this );
		if ( adding || $row.hasClass( 'is-added' ) || $row.hasClass( 'sunshine-plp-empty' ) || $( event.target ).is( 'input, a, label, button' ) ) {
			return;
		}
		setChecked( $row, ! $row.hasClass( 'is-checked' ) );
	} );

	// A typed price is the photographer's, so the rule leaves it alone.
	$groups.on( 'input', '.sunshine-plp-price input', function() {
		onlyAmount( this );
		$( this ).data( 'typed', '' !== $.trim( $( this ).val() ) );
		update();
	} );
	$groups.on( 'input', '.sunshine-plp-name', update );

	$groups.on( 'change', '.sunshine-plp-options select', function() {
		var section = $( this ).closest( '.sunshine-plp-group' ).data( 'section' );
		$( this ).toggleClass( 'is-missing', ! $( this ).val() );
		// A request still on its way finishes and is thrown away; only one runs at a time.
		section.costVersion++;
		costQueue = costQueue.filter( function( $row ) {
			return $row.data( 'section' ) !== section;
		} );
		section.$rows.find( 'tr.is-checked' ).not( '.is-added' ).each( function() {
			askCost( $( this ) );
		} );
		update();
	} );

	$amount.on( 'input', function() {
		onlyAmount( this );
	} );
	$rules.add( $amount ).add( $round ).on( 'input change', function() {
		checkedRows().each( function() {
			fillPrice( $( this ) );
		} );
		showExample();
		update();
	} );


	/* The side panel, and what's still needed before Add works */

	// What's checked, product by product, with a link back to each.
	function showPicked() {
		$picked.empty();
		allSections().forEach( function( section ) {
			var count = section.$rows.find( 'tr.is-checked' ).not( '.is-added' ).length;
			if ( 'loaded' === section.state ) {
				checkAllButton( section );
			}
			section.$el.find( '.sunshine-plp-group-badge' ).text( count ? strings.group_checked.replace( '%d', count ) : '' );
			if ( count ) {
				var $link = $( '<button type="button" class="button-link">' ).text( section.name ).on( 'click', function() {
					if ( adding ) {
						return;
					}
					openSection( section );
					section.$el[0].scrollIntoView( { behavior: 'smooth', block: 'start' } );
				} );
				$picked.append( $( '<li>' ).append( $link, $( '<span>' ).text( count ) ) );
			}
		} );
	}

	function problem() {
		var rows = checkedRows();
		if ( ! rows.length ) {
			return strings.none_checked;
		}
		var needsOptions = allSections().filter( function( section ) {
			return section.$rows.find( 'tr.is-checked' ).not( '.is-added' ).length && ! allChosen( section );
		} );
		if ( needsOptions.length ) {
			return strings.pick_options.replace( '%s', needsOptions[0].name );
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
		var unnamed = allSections().filter( function( section ) {
			return section.$rows.find( 'tr.is-checked' ).not( '.is-added' ).length && 'new' === section.$catSelect.val() && ! $.trim( section.$catName.val() );
		} );
		if ( unnamed.length ) {
			return strings.needs_category.replace( '%s', unnamed[0].name );
		}
		return '';
	}

	function update() {
		$total.text( checkedRows().length );
		showPicked();
		updateEverything();
		if ( adding ) {
			return;
		}
		var why = problem();
		$add.prop( 'disabled', '' !== why );
		$addStatus.removeClass( 'is-problem is-done' );
		if ( finished && ! checkedRows().length ) {
			$addStatus.html( finished ).addClass( 'is-done' );
			return;
		}
		$addStatus.text( why );
	}

	// While products are added, nothing that goes into them can change.
	function lockForm( locked ) {
		$groups.find( 'select, .sunshine-plp-check-all, .sunshine-plp-filter-input, .sunshine-plp-cat-name' ).add( $search ).add( $rules ).add( $amount ).add( $round ).add( $taxable ).add( $searchButton ).add( $everything ).prop( 'disabled', locked );
		// The category list stays off when it never loaded.
		$category.prop( 'disabled', locked || ! categoriesLoaded );
		$groups.find( 'tbody tr' ).not( '.is-added' ).find( 'input' ).prop( 'disabled', locked );
	}

	$add.on( 'click', function() {
		if ( problem() ) {
			update();
			return;
		}
		var taxable = $taxable.is( ':checked' ) ? 1 : '';
		var choices = {};
		var jobs = checkedRows().toArray().map( function( row ) {
			var $row = $( row );
			var section = $row.data( 'section' );
			if ( ! choices[ section.id ] ) {
				choices[ section.id ] = chosen( section );
			}
			return {
				$row: $row,
				section: section,
				item: $row.data( 'item' ),
				name: $row.find( '.sunshine-plp-name' ).val(),
				price: $row.find( '.sunshine-plp-price input' ).val()
			};
		} );
		var total = jobs.length;
		var done = 0;
		var failed = 0;

		adding = true;
		$add.prop( 'disabled', true );
		lockForm( true );

		function next() {
			if ( ! jobs.length ) {
				adding = false;
				lockForm( false );
				var $message = $( '<span>' ).text( failed ? strings.some_failed.replace( '%1$d', total - failed ).replace( '%2$d', failed ) : strings.all_added.replace( '%d', total ) );
				finished = $( '<div>' ).append( $message, $( '<a>' ).attr( 'href', config.products_url ).text( strings.done ) ).html();
				update();
				if ( failed ) {
					$addStatus.html( finished ).removeClass( 'is-done' ).addClass( 'is-problem' );
					// Open every product with a row that failed, and show the first one.
					var $failed = $groups.find( 'tbody .sunshine-plp-error' ).closest( '.sunshine-plp-group' );
					$failed.each( function() {
						openSection( $( this ).data( 'section' ) );
					} );
					if ( $failed.length ) {
						$failed.first().find( '.sunshine-plp-error' ).first().closest( 'tr' )[0].scrollIntoView( { behavior: 'smooth', block: 'center' } );
					}
				}
				return;
			}
			var job = jobs.shift();
			var $row = job.$row;
			$row.find( '.sunshine-plp-error' ).remove();
			$addStatus.text( strings.progress.replace( '%1$d', done + 1 ).replace( '%2$d', total ) );
			var category = job.section.$catSelect.val();
			request( 'create', {
				group: job.section.id,
				item: job.item,
				choices: choices[ job.section.id ],
				name: job.name,
				price: job.price,
				category: category,
				new_category: 'new' === category ? $.trim( job.section.$catName.val() ) : '',
				taxable: taxable
			} ).done( function( reply ) {
				$row.removeClass( 'is-checked' ).addClass( 'is-added' ).find( 'input' ).prop( 'disabled', true );
				$row.find( '.sunshine-plp-price' ).append(
					$( '<span class="sunshine-plp-added">' ).text( strings.added ),
					$( '<a class="sunshine-plp-added" target="_blank">' ).attr( 'href', reply.edit_url ).text( strings.edit )
				);
				// A new category was made with the product's first size, so the rest go in it too.
				if ( 'new' === category && reply.category ) {
					addCategoryOption( String( reply.category ), reply.category_name || $.trim( job.section.$catName.val() ) );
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

	showExample();
	update();

} );
