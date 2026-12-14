/* Altima Multisite Analytics — "Analytics for this page" in the front-end admin bar. */
( function () {
	'use strict';
	var cfg = window.ALTMSA_AB || {};
	var item = document.getElementById( 'wp-admin-bar-altmsa-page' );
	var panel = document.getElementById( 'altmsa-ab-panel' );
	if ( ! item || ! panel ) {
		return;
	}
	var loaded = false;
	var nf = new Intl.NumberFormat( cfg.locale || undefined );
	var pf = new Intl.NumberFormat( cfg.locale || undefined, { style: 'percent', maximumFractionDigits: 1 } );

	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}
	function change( now, then ) {
		if ( ! then ) {
			return '';
		}
		var p = Math.round( ( now - then ) / then * 100 );
		if ( ! p ) {
			return '<span class="altmsa-ab-flat">→ 0%</span>';
		}
		return '<span class="' + ( p > 0 ? 'altmsa-ab-up' : 'altmsa-ab-down' ) + '">' + ( p > 0 ? '▲ +' : '▼ −' ) + Math.abs( p ) + '%</span>';
	}
	function row( label, value, extra ) {
		return '<div class="altmsa-ab-row"><span>' + esc( label ) + '</span><strong>' + value + '</strong>' + ( extra || '' ) + '</div>';
	}
	function duration( s ) {
		s = Math.round( s || 0 );
		return Math.floor( s / 60 ) + 'm ' + ( s % 60 < 10 ? '0' : '' ) + ( s % 60 ) + 's';
	}

	function load() {
		if ( loaded ) {
			return;
		}
		loaded = true;
		var url = cfg.root + 'page/' + encodeURIComponent( panel.getAttribute( 'data-site' ) );
		url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + 'path=' + encodeURIComponent( location.pathname );
		fetch( url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } } )
			.then( function ( r ) {
				return r.json().then( function ( d ) {
					if ( ! r.ok ) {
						throw new Error( d && d.message ? d.message : 'Could not load' );
					}
					return d;
				} );
			} )
			.then( function ( d ) {
				var c = d.ga.current;
				var p = d.ga.previous;
				var html = '<div class="altmsa-ab-head">' + esc( d.path ) + '<span>Last 28 days' + ( d.demo ? ' · demo data' : '' ) + '</span></div>' +
					row( 'Page views', nf.format( c.views ), change( c.views, p.views ) ) +
					row( 'Visitors', nf.format( c.users ), change( c.users, p.users ) ) +
					row( 'Engaged', c.views ? pf.format( c.engagementRate ) : '—' ) +
					row( 'Avg. time', duration( c.avgDuration ) ) +
					row( 'Key events', nf.format( c.keyEvents ), change( c.keyEvents, p.keyEvents ) );
				if ( d.search && d.search.status === 'ok' && d.search.current ) {
					var s = d.search.current;
					html += '<div class="altmsa-ab-sub">Google search</div>' +
						row( 'Clicks', nf.format( s.clicks ) ) +
						row( 'Impressions', nf.format( s.impressions ) ) +
						row( 'Avg. position', s.position ? s.position.toFixed( 1 ) : '—' );
				}
				html += '<a class="altmsa-ab-link" href="' + esc( cfg.dashboard ) + '">Open full dashboard →</a>';
				panel.innerHTML = html;
			} )
			.catch( function ( e ) {
				panel.innerHTML = '<div class="altmsa-ab-err">' + esc( e.message ) + '</div>';
				loaded = false;
			} );
	}
	item.addEventListener( 'mouseenter', load );
	item.addEventListener( 'focusin', load );
}() );
