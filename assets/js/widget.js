/* Altima Multisite Analytics — WP Dashboard widget: every site at a glance. */
( function () {
	'use strict';
	var cfg = window.ALTMSA_W || {};
	var box = document.getElementById( 'altmsa-widget' );
	if ( ! box ) {
		return;
	}
	var nf = new Intl.NumberFormat( cfg.locale || undefined );
	var MAX = 8;

	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}
	function api( path, params ) {
		var url = cfg.root + path;
		if ( params ) {
			url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + Object.keys( params ).map( function ( k ) {
				return k + '=' + encodeURIComponent( params[ k ] );
			} ).join( '&' );
		}
		return fetch( url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } } ).then( function ( r ) {
			return r.json().then( function ( d ) {
				if ( ! r.ok ) {
					throw new Error( d && d.message ? d.message : 'Request failed' );
				}
				return d;
			} );
		} );
	}
	function delta( now, then ) {
		if ( ! then ) {
			return '<span class="altmsa-delta is-flat">—</span>';
		}
		var p = Math.round( ( now - then ) / then * 100 );
		var cls = Math.abs( p ) < 1 ? 'is-flat' : p > 0 ? 'is-good' : 'is-bad';
		return '<span class="altmsa-delta ' + cls + '"><span aria-hidden="true">' + ( p > 0 ? '▲' : p < 0 ? '▼' : '→' ) + '</span> ' + ( p > 0 ? '+' : p < 0 ? '−' : '' ) + Math.abs( p ) + '%</span>';
	}

	api( 'sites' ).then( function ( data ) {
		var sites = ( data.sites || [] ).filter( function ( s ) {
			return ! s.hidden;
		} );
		var shown = sites.slice( 0, MAX );
		if ( ! shown.length ) {
			box.innerHTML = '<p>No sites on the dashboard yet. <a href="' + esc( cfg.dashboard ) + '">Open Altima Multisite Analytics</a></p>';
			return;
		}
		var rows = {};
		function render() {
			var attention = 0;
			var body = shown.map( function ( s ) {
				var r = rows[ s.id ];
				var name = '<a href="' + esc( cfg.dashboard + '#site=' + s.id ) + '">' + esc( s.name ) + '</a>';
				if ( ! r ) {
					return '<tr><td>' + name + '</td><td colspan="4"><span class="altmsa-skeleton"></span></td></tr>';
				}
				if ( r.error ) {
					return '<tr><td>' + name + '</td><td colspan="4" class="altmsa-row-error">' + esc( r.error ) + '</td></tr>';
				}
				var c = r.totals.current;
				var p = r.totals.previous;
				var sc = r.search && r.search.status === 'ok' ? nf.format( r.search.totals.current.clicks ) : '—';
				if ( r.health.level === 'critical' || r.health.level === 'warning' ) {
					attention++;
				}
				var pill = r.health.score === null ? '<span class="altmsa-pill is-none">' + esc( r.health.label ) + '</span>' : '<span class="altmsa-pill is-' + esc( r.health.level ) + '">' + esc( r.health.score ) + '</span>';
				return '<tr><td>' + name + '</td><td class="altmsa-num">' + nf.format( c.users ) + '</td><td>' + delta( c.users, p.users ) + '</td><td class="altmsa-num">' + sc + '</td><td>' + pill + '</td></tr>';
			} ).join( '' );
			box.innerHTML = ( cfg.demo ? '<p class="altmsa-muted">Demo data.</p>' : '' ) +
				'<table class="altmsa-table altmsa-compact"><thead><tr><th>Site</th><th class="altmsa-num">Visitors</th><th>28 days</th><th class="altmsa-num">Search clicks</th><th>Health</th></tr></thead><tbody>' + body + '</tbody></table>' +
				'<p class="altmsa-widget-foot">' + ( attention ? '<strong>' + attention + ' need attention.</strong> ' : '' ) +
				( sites.length > MAX ? ( sites.length - MAX ) + ' more sites. ' : '' ) +
				'<a href="' + esc( cfg.dashboard ) + '">Open Altima Multisite Analytics →</a></p>';
		}
		render();
		var queue = shown.slice();
		function next() {
			var s = queue.shift();
			if ( ! s ) {
				return Promise.resolve();
			}
			return api( 'report/' + s.id, { type: 'summary', days: 28, compare: 'previous' } ).then( function ( r ) {
				rows[ s.id ] = r;
			} ).catch( function ( e ) {
				rows[ s.id ] = { error: e.message };
			} ).then( function () {
				render();
				return next();
			} );
		}
		next();
		next();
		next();
	} ).catch( function ( e ) {
		box.innerHTML = '<p class="altmsa-row-error">' + esc( e.message ) + '</p>';
	} );
}() );
