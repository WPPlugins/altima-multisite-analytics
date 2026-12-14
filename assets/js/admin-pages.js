/**
 * Small behaviours for the Settings and Sites screens.
 *
 * @package AltimaMultisiteAnalytics
 */
( function () {
	// Settings: show only the panel for the selected connection method.
	var radios = document.querySelectorAll( '.altmsa-modes input[name="auth_mode"]' );
	if ( radios.length ) {
		var syncModes = function () {
			var mode = ( document.querySelector( '.altmsa-modes input:checked' ) || {} ).value;
			document.querySelectorAll( '.altmsa-mode-panel' ).forEach( function ( p ) {
				p.hidden = p.getAttribute( 'data-mode' ) !== mode;
			} );
		};
		radios.forEach( function ( r ) { r.addEventListener( 'change', syncModes ); } );
		syncModes();
	}

	// Sites: filter the table and tick / untick visible rows.
	var input = document.getElementById( 'altmsa-site-filter' );
	var rows  = document.querySelectorAll( '.altmsa-sites-table tbody tr' );
	if ( input ) {
		input.addEventListener( 'input', function () {
			var q = input.value.trim().toLowerCase();
			rows.forEach( function ( r ) {
				r.hidden = !! q && ( r.getAttribute( 'data-search' ) || '' ).indexOf( q ) === -1;
			} );
		} );
	}
	document.querySelectorAll( '[data-altmsa-check]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			var on = b.getAttribute( 'data-altmsa-check' ) === '1';
			rows.forEach( function ( r ) {
				var c = r.querySelector( 'input[type=checkbox]' );
				if ( ! r.hidden && c && ! c.disabled ) { c.checked = on; }
			} );
		} );
	} );
} )();
