// Presses Enter in the checkout script given as the first argument. See run.php.
const fs = require( 'fs' );
const vm = require( 'vm' );

// The page each case starts from, and what the script did to it.
let page;
let did;
const handlers = {};

const element = ( selector ) => {
	const el = {
		length: 1,
		0: { click: () => {} },
		on: ( events, target, handler ) => {
			events.split( ' ' ).forEach( ( name ) => { handlers[ name + ' ' + target ] = handler; } );
			return el;
		},
		ready: ( callback ) => { callback( jQuery ); return el; },
		each: () => el,
		hasClass: ( name ) => 'body' === selector && 'sunshine--loading' === name && page.loading,
		val: () => ( 'input[name="sunshine_checkout_section"]' === selector ? page.section : '' ),
		is: ( state ) => ':checked' === state && page.picked,
		trigger: ( name ) => { did.push( name + ' ' + selector ); return el; },
	};
	if ( 'input[name="payment_method"]' === selector ) {
		el.length = page.methods;
	}
	if ( /sunshine--checkout--submit.*:visible/.test( selector ) && ! page.button ) {
		el.trigger = () => el;
	}
	[ 'closest', 'find', 'first' ].forEach( ( name ) => { el[ name ] = ( target ) => element( target || selector ); } );
	[ 'show', 'hide', 'remove', 'prepend', 'append', 'addClass', 'removeClass', 'prop', 'html', 'data', 'after', 'toggle' ].forEach( ( name ) => { el[ name ] = () => el; } );
	return el;
};
const jQuery = ( selector ) => element( selector );
jQuery.each  = () => {};
jQuery.ajax  = () => {};

page = { section: 'contact', methods: 0, picked: false, button: false, loading: false };
did  = [];
const sandbox = { jQuery, $: jQuery, document: {}, console: { log: () => {} }, setTimeout, setInterval, clearInterval };
sandbox.window = sandbox;
vm.createContext( sandbox );
vm.runInContext( fs.readFileSync( process.argv[ 2 ], 'utf8' ), sandbox );

const press = handlers[ 'keydown #sunshine--checkout--steps input' ];
let failed  = 0;
const check = ( what, start, expected ) => {
	page = Object.assign( { section: 'payment', methods: 1, picked: true, button: true, loading: false }, start );
	did  = [];
	let native = true;
	press.call( {}, { keyCode: 13, preventDefault: () => { native = false; } } );
	const found = did.join( ', ' ) || 'nothing';
	const ok    = ! native && expected === found;
	failed     += ok ? 0 : 1;
	console.log( ( ok ? '  ok    ' : '  FAIL  ' ) + what + ( ok ? '' : ' (found: ' + found + ')' ) );
};

const button = 'click button#sunshine--checkout--submit:visible';
check( 'Payment step: Enter presses the submit button', {}, button );
check( 'Payment step, nothing to pay: Enter presses the submit button', { methods: 0, picked: false }, button );
check( 'Payment step, PayPal picked: Enter does nothing, its own buttons take the payment', { button: false }, 'nothing' );
check( 'Payment step, no payment method picked yet: Enter does nothing', { picked: false }, 'nothing' );
check( 'Payment step, checkout still updating: Enter does nothing', { loading: true }, 'nothing' );
check( 'Contact step: Enter sends the step', { section: 'contact' }, 'submit form' );
check( 'Contact step, already sending: Enter does nothing', { section: 'contact', loading: true }, 'nothing' );
process.exit( failed ? 1 : 0 );
