/* Altima Multisite Analytics — dashboard. No dependencies. */
( function () {
	'use strict';

	var cfg = window.ALTMSA || {};
	var app = document.getElementById( 'altmsa-app' );
	if ( ! app ) {
		return;
	}

	var el = {
		site: document.getElementById( 'altmsa-site' ),
		group: document.getElementById( 'altmsa-group' ),
		groupWrap: document.getElementById( 'altmsa-group-wrap' ),
		days: document.getElementById( 'altmsa-days' ),
		compare: document.getElementById( 'altmsa-compare' ),
		refresh: document.getElementById( 'altmsa-refresh' ),
		exportBtn: document.getElementById( 'altmsa-export' ),
		period: document.getElementById( 'altmsa-period' )
	};

	var state = {
		sites: [],
		groups: [],
		site: '',
		group: '',
		days: cfg.range || 28,
		compare: 'previous',
		showHidden: false,
		metric: 'users',
		searchMetric: 'clicks',
		strategy: 'mobile',
		tab: 'overview',
		geo: 'world',
		geoMetric: 'users',
		start: '',
		end: '',
		sort: { key: 'health', dir: 1 },
		summaries: {},
		errors: {},
		token: 0
	};

	/* ------------------------------------------------------------------
	 * Formatting
	 * ---------------------------------------------------------------- */
	var locale = cfg.locale || undefined;
	var nf = new Intl.NumberFormat( locale );
	var nfShort = new Intl.NumberFormat( locale, { notation: 'compact', maximumFractionDigits: 1 } );
	var nfPct = new Intl.NumberFormat( locale, { style: 'percent', maximumFractionDigits: 1 } );
	var nfMoney;
	try {
		nfMoney = new Intl.NumberFormat( locale, { style: 'currency', currency: cfg.currency || 'USD', maximumFractionDigits: 0 } );
	} catch ( e ) {
		nfMoney = nf;
	}

	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}
	function num( n ) {
		return Math.abs( n ) >= 100000 ? nfShort.format( n ) : nf.format( Math.round( n ) );
	}
	function duration( sec ) {
		sec = Math.round( sec || 0 );
		var m = Math.floor( sec / 60 );
		var s = sec % 60;
		return m + 'm ' + ( s < 10 ? '0' : '' ) + s + 's';
	}
	function pct( now, then ) {
		if ( ! then || then <= 0 ) {
			return null;
		}
		return ( now - then ) / then * 100;
	}
	function fmtDate( iso, opts ) {
		var p = iso.split( '-' );
		var d = new Date( Date.UTC( +p[ 0 ], +p[ 1 ] - 1, +p[ 2 ] ) );
		return d.toLocaleDateString( locale, Object.assign( { timeZone: 'UTC' }, opts || { month: 'short', day: 'numeric' } ) );
	}

	/**
	 * Delta badge. Colour is never the only signal: an arrow and a sign go with it.
	 * `points` = show as percentage-point difference (for rates).
	 */
	function delta( now, then, opts ) {
		opts = opts || {};
		var value;
		var text;
		if ( opts.points ) {
			if ( ! then && ! now ) {
				return '<span class="altmsa-delta is-flat">—</span>';
			}
			value = ( now - then ) * 100;
			text = ( value > 0 ? '+' : value < 0 ? '−' : '' ) + Math.abs( value ).toFixed( 1 ) + ' pts';
		} else {
			value = pct( now, then );
			if ( value === null ) {
				return '<span class="altmsa-delta is-flat" title="No data in the comparison period">new</span>';
			}
			text = ( value > 0 ? '+' : value < 0 ? '−' : '' ) + Math.abs( Math.round( value ) ) + '%';
		}
		var flat = Math.abs( value ) < ( opts.points ? 0.5 : 1 );
		var good = opts.invert ? value < 0 : value > 0;
		var cls = flat ? 'is-flat' : good ? 'is-good' : 'is-bad';
		var arrow = flat ? '→' : value > 0 ? '▲' : '▼';
		return '<span class="altmsa-delta ' + cls + '"><span aria-hidden="true">' + arrow + '</span> ' + esc( text ) + '</span>';
	}

	/* ------------------------------------------------------------------
	 * API
	 * ---------------------------------------------------------------- */
	function api( path, params, opts ) {
		var url = cfg.root + path;
		if ( params ) {
			var q = Object.keys( params ).map( function ( k ) {
				return encodeURIComponent( k ) + '=' + encodeURIComponent( params[ k ] );
			} ).join( '&' );
			url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + q;
		}
		opts = opts || {};
		return fetch( url, {
			method: opts.method || 'GET',
			credentials: 'same-origin',
			headers: Object.assign( { 'X-WP-Nonce': cfg.nonce }, opts.body ? { 'Content-Type': 'application/json' } : {} ),
			body: opts.body ? JSON.stringify( opts.body ) : undefined
		} ).then( function ( r ) {
			return r.json().catch( function () {
				return {};
			} ).then( function ( data ) {
				if ( ! r.ok ) {
					throw new Error( data && data.message ? data.message : 'Request failed (' + r.status + ')' );
				}
				return data;
			} );
		} );
	}

	function reportParams( type, force ) {
		var p = { type: type, days: state.days === 'custom' ? 28 : state.days, compare: state.compare };
		if ( state.days === 'custom' && state.start && state.end ) {
			p.start = state.start;
			p.end = state.end;
		}
		if ( force ) {
			p.force = 1;
		}
		return p;
	}

	/** Run promise factories with limited concurrency. */
	function pool( tasks, limit ) {
		var i = 0;
		function next() {
			if ( i >= tasks.length ) {
				return Promise.resolve();
			}
			var t = tasks[ i++ ];
			return t().catch( function () {} ).then( next );
		}
		var runners = [];
		for ( var k = 0; k < Math.min( limit, tasks.length ); k++ ) {
			runners.push( next() );
		}
		return Promise.all( runners );
	}

	/* ------------------------------------------------------------------
	 * URL state (so a view can be bookmarked or shared with a colleague)
	 * ---------------------------------------------------------------- */
	function readHash() {
		var h = new URLSearchParams( location.hash.slice( 1 ) );
		if ( h.get( 'site' ) ) {
			state.site = h.get( 'site' );
		}
		if ( h.get( 'days' ) && [ '7', '28', '90', '365' ].indexOf( h.get( 'days' ) ) !== -1 ) {
			state.days = +h.get( 'days' );
		}
		if ( h.get( 'days' ) === 'custom' && /^\d{4}-\d{2}-\d{2}$/.test( h.get( 'start' ) || '' ) && /^\d{4}-\d{2}-\d{2}$/.test( h.get( 'end' ) || '' ) ) {
			state.days = 'custom';
			state.start = h.get( 'start' );
			state.end = h.get( 'end' );
		}
		if ( h.get( 'tab' ) ) {
			state.tab = h.get( 'tab' );
		}
		if ( h.get( 'compare' ) === 'yoy' ) {
			state.compare = 'yoy';
		}
		if ( h.get( 'group' ) ) {
			state.group = h.get( 'group' );
		}
	}
	function writeHash() {
		var h = new URLSearchParams();
		if ( state.site ) {
			h.set( 'site', state.site );
		}
		h.set( 'days', state.days );
		if ( state.days === 'custom' ) {
			h.set( 'start', state.start );
			h.set( 'end', state.end );
		}
		if ( state.site && state.tab && state.tab !== 'overview' ) {
			h.set( 'tab', state.tab );
		}
		if ( state.compare !== 'previous' ) {
			h.set( 'compare', state.compare );
		}
		if ( state.group ) {
			h.set( 'group', state.group );
		}
		history.replaceState( null, '', '#' + h.toString() );
	}

	/* ------------------------------------------------------------------
	 * Boot
	 * ---------------------------------------------------------------- */
	function boot() {
		readHash();
		el.days.value = String( state.days );
		el.compare.value = state.compare;

		api( 'sites' ).then( function ( data ) {
			state.sites = data.sites || [];
			state.groups = data.groups || [];
			fillSelectors();
			if ( ! state.sites.length ) {
				app.innerHTML = '<div class="altmsa-card altmsa-empty"><h2>No sites on the dashboard yet</h2><p>' +
					( cfg.canManage ? 'Choose which Google Analytics properties to show on the <a href="' + esc( cfg.sitesUrl ) + '">Sites</a> screen.' : 'Ask an administrator to add sites.' ) +
					'</p></div>';
				return;
			}
			route();
		} ).catch( function ( err ) {
			app.innerHTML = errorCard( err.message );
		} );

		el.site.addEventListener( 'change', function () {
			state.site = el.site.value;
			route();
		} );
		el.group.addEventListener( 'change', function () {
			state.group = el.group.value;
			route();
		} );
		var custom = document.getElementById( 'altmsa-custom' );
		var startIn = document.getElementById( 'altmsa-start' );
		var endIn = document.getElementById( 'altmsa-end' );
		var iso = function ( d ) {
			return d.getFullYear() + '-' + String( d.getMonth() + 1 ).padStart( 2, '0' ) + '-' + String( d.getDate() ).padStart( 2, '0' );
		};
		var yest = new Date( Date.now() - 864e5 );
		if ( startIn ) {
			startIn.max = endIn.max = iso( yest );
			startIn.value = state.start || iso( new Date( yest.getTime() - 27 * 864e5 ) );
			endIn.value = state.end || iso( yest );
			custom.hidden = state.days !== 'custom';
		}
		el.days.addEventListener( 'change', function () {
			if ( el.days.value === 'custom' ) {
				custom.hidden = false;
				startIn.focus();
				return;
			}
			custom.hidden = true;
			state.days = +el.days.value;
			state.summaries = {};
			state.errors = {};
			route();
		} );
		document.getElementById( 'altmsa-apply-range' ).addEventListener( 'click', function () {
			if ( ! startIn.value || ! endIn.value || startIn.value > endIn.value ) {
				startIn.focus();
				return;
			}
			state.days = 'custom';
			state.start = startIn.value;
			state.end = endIn.value;
			state.summaries = {};
			state.errors = {};
			speedCache = {};
			route();
		} );
		el.compare.addEventListener( 'change', function () {
			state.compare = el.compare.value;
			state.summaries = {};
			state.errors = {};
			route();
		} );
		if ( el.refresh ) {
			el.refresh.addEventListener( 'click', function () {
				el.refresh.disabled = true;
				api( 'flush', null, { method: 'POST', body: {} } ).finally( function () {
					el.refresh.disabled = false;
					state.summaries = {};
					state.errors = {};
					route( true );
				} );
			} );
		}
		el.exportBtn.addEventListener( 'click', exportCsv );
		window.addEventListener( 'hashchange', function () {
			var before = state.days + state.compare;
			state.site = '';
			state.group = '';
			state.days = cfg.range || 28;
			state.compare = 'previous';
			readHash();
			if ( before !== state.days + state.compare ) {
				state.summaries = {};
				state.errors = {};
			}
			el.days.value = String( state.days );
			el.compare.value = state.compare;
			el.group.value = state.group;
			current = null;
			route();
		} );
		window.addEventListener( 'resize', debounce( redrawCharts, 150 ) );
	}

	function fillSelectors() {
		var html = '<option value="">All sites (overview)</option>';
		state.sites.forEach( function ( s ) {
			html += '<option value="' + esc( s.id ) + '">' + ( s.pinned ? '★ ' : '' ) + esc( s.name ) + ( s.hidden ? ' (hidden)' : '' ) + '</option>';
		} );
		el.site.innerHTML = html;
		if ( state.site && ! findSite( state.site ) ) {
			state.site = '';
		}
		el.site.value = state.site;

		el.groupWrap.hidden = ! state.groups.length;
		var g = '<option value="">All groups</option>';
		state.groups.forEach( function ( name ) {
			g += '<option value="' + esc( name ) + '">' + esc( name ) + '</option>';
		} );
		el.group.innerHTML = g;
		el.group.value = state.groups.indexOf( state.group ) !== -1 ? state.group : '';
		state.group = el.group.value;
	}

	function findSite( id ) {
		for ( var i = 0; i < state.sites.length; i++ ) {
			if ( state.sites[ i ].id === String( id ) ) {
				return state.sites[ i ];
			}
		}
		return null;
	}

	function route( force ) {
		hideTip();
		writeHash();
		el.site.value = state.site;
		el.groupWrap.hidden = ! state.groups.length || !! state.site;
		state.token++;
		charts = [];
		if ( state.site ) {
			renderSite( state.site, force );
		} else {
			renderOverview( force );
		}
	}

	function errorCard( msg ) {
		return '<div class="altmsa-card altmsa-error" role="alert"><span class="dashicons dashicons-warning" aria-hidden="true"></span> ' + esc( msg ) +
			( cfg.canManage ? ' <a href="' + esc( cfg.settings ) + '">Check settings</a>' : '' ) + '</div>';
	}

	function setPeriod( range ) {
		if ( ! range ) {
			return;
		}
		var cmp = range.compare === 'yoy' ? 'same period last year' : 'previous ' + range.days + ' days';
		el.period.textContent = fmtDate( range.current.start, { month: 'short', day: 'numeric', year: 'numeric' } ) + ' – ' +
			fmtDate( range.current.end, { month: 'short', day: 'numeric', year: 'numeric' } ) + ', compared with the ' + cmp +
			' (' + fmtDate( range.previous.start ) + ' – ' + fmtDate( range.previous.end, { month: 'short', day: 'numeric', year: 'numeric' } ) + ').';
	}

	/* ------------------------------------------------------------------
	 * Overview: every site at once
	 * ---------------------------------------------------------------- */
	function visibleSites() {
		return state.sites.filter( function ( s ) {
			if ( state.group && s.group !== state.group ) {
				return false;
			}
			return state.showHidden || ! s.hidden;
		} );
	}

	function renderOverview( force ) {
		var token = state.token;
		var sites = visibleSites();
		var hiddenCount = state.sites.filter( function ( s ) {
			return s.hidden && ( ! state.group || s.group === state.group );
		} ).length;

		app.innerHTML =
			'<div class="altmsa-tiles" id="altmsa-portfolio"></div>' +
			'<section class="altmsa-card altmsa-chart-card" aria-labelledby="altmsa-all-h"><div class="altmsa-card-head"><h2 id="altmsa-all-h">Visitors across all sites</h2><div class="altmsa-legend"><span class="altmsa-key altmsa-key-cur"></span>This period <span class="altmsa-key altmsa-key-prev"></span>Comparison period</div></div><div class="altmsa-chart" id="altmsa-all-line"><span class="altmsa-skeleton"></span></div></section>' +
			'<div class="altmsa-grid-2">' +
				'<section class="altmsa-card altmsa-attention" aria-labelledby="altmsa-att-h"><h2 id="altmsa-att-h">Needs attention</h2><div id="altmsa-attention"><p class="altmsa-muted">Checking every site…</p></div></section>' +
				'<section class="altmsa-card altmsa-wins" aria-labelledby="altmsa-win-h"><h2 id="altmsa-win-h">Wins</h2><div id="altmsa-wins"><p class="altmsa-muted">Checking every site…</p></div></section>' +
			'</div>' +
			'<section class="altmsa-card altmsa-sites-card" aria-labelledby="altmsa-sites-h">' +
				'<div class="altmsa-card-head"><h2 id="altmsa-sites-h">All sites <span class="altmsa-count">' + sites.length + '</span></h2>' +
				( hiddenCount ? '<label class="altmsa-inline"><input type="checkbox" id="altmsa-show-hidden"' + ( state.showHidden ? ' checked' : '' ) + '> Show ' + hiddenCount + ' hidden</label>' : '' ) +
				'</div>' +
				'<div class="altmsa-table-wrap"><table class="altmsa-table altmsa-overview" id="altmsa-overview"></table></div>' +
			'</section>';

		var sh = document.getElementById( 'altmsa-show-hidden' );
		if ( sh ) {
			sh.addEventListener( 'change', function () {
				state.showHidden = sh.checked;
				route();
			} );
		}

		drawOverviewTable();

		var tasks = sites.filter( function ( s ) {
			return force || ( ! state.summaries[ s.id ] && ! state.errors[ s.id ] );
		} ).map( function ( s ) {
			return function () {
				return api( 'report/' + s.id, reportParams( 'summary', force ) ).then( function ( r ) {
					state.summaries[ s.id ] = r;
					delete state.errors[ s.id ];
				} ).catch( function ( err ) {
					state.errors[ s.id ] = err.message;
				} ).then( function () {
					if ( token === state.token ) {
						drawOverviewTable();
						drawPortfolio();
					}
				} );
			};
		} );

		drawPortfolio();
		pool( tasks, 4 );
	}

	function overviewRows() {
		var rows = visibleSites().map( function ( s ) {
			var r = state.summaries[ s.id ];
			var c = r ? r.totals.current : null;
			var p = r ? r.totals.previous : null;
			return {
				site: s,
				report: r,
				error: state.errors[ s.id ],
				users: c ? c.users : null,
				usersPct: c ? pct( c.users, p.users ) : null,
				sessions: c ? c.sessions : null,
				engagement: c ? c.engagementRate : null,
				keyEvents: c ? c.keyEvents : null,
				clicks: r && r.search && r.search.status === 'ok' ? r.search.totals.current.clicks : null,
				health: r && r.health.score !== null ? r.health.score : ( r ? -1 : null )
			};
		} );

		var k = state.sort.key;
		var dir = state.sort.dir;
		rows.sort( function ( a, b ) {
			if ( a.site.pinned !== b.site.pinned ) {
				return a.site.pinned ? -1 : 1;
			}
			if ( k === 'name' ) {
				return dir * a.site.name.localeCompare( b.site.name );
			}
			var av = a[ k ];
			var bv = b[ k ];
			if ( av === null && bv === null ) {
				return 0;
			}
			if ( av === null ) {
				return 1;
			}
			if ( bv === null ) {
				return -1;
			}
			return dir * ( av - bv );
		} );
		return rows;
	}

	function drawOverviewTable() {
		var table = document.getElementById( 'altmsa-overview' );
		if ( ! table ) {
			return;
		}
		var cols = [
			[ 'name', 'Site' ],
			[ 'users', 'Visitors' ],
			[ 'usersPct', 'Change' ],
			[ 'sessions', 'Sessions' ],
			[ 'engagement', 'Engaged' ],
			[ 'keyEvents', 'Key events' ],
			[ 'clicks', 'Search clicks' ],
			[ null, 'Trend' ],
			[ 'health', 'Health' ],
			[ null, 'Top insight' ],
			[ null, '<span class="screen-reader-text">Actions</span>' ]
		];
		var head = '<thead><tr>' + cols.map( function ( c ) {
			if ( ! c[ 0 ] ) {
				return '<th scope="col">' + c[ 1 ] + '</th>';
			}
			var active = state.sort.key === c[ 0 ];
			var aria = active ? ( state.sort.dir > 0 ? 'ascending' : 'descending' ) : 'none';
			return '<th scope="col" aria-sort="' + aria + '"><button type="button" class="altmsa-sort" data-sort="' + c[ 0 ] + '">' + c[ 1 ] +
				'<span class="altmsa-sort-ind" aria-hidden="true">' + ( active ? ( state.sort.dir > 0 ? '↑' : '↓' ) : '' ) + '</span></button></th>';
		} ).join( '' ) + '</tr></thead>';

		var body = overviewRows().map( function ( row ) {
			var s = row.site;
			var r = row.report;
			var name = '<td class="altmsa-col-site">' + favicon( s.url, 16 ) + '<button type="button" class="altmsa-site-link" data-open="' + esc( s.id ) + '">' + esc( s.name ) + '</button>' +
				'<span class="altmsa-muted altmsa-site-meta">' + esc( s.url ? s.url.replace( /^https?:\/\//, '' ).replace( /\/$/, '' ) : s.gaName ) + ( s.group ? ' · ' + esc( s.group ) : '' ) + '</span></td>';
			var actions = '<td class="altmsa-col-actions">' +
				'<button type="button" class="altmsa-icon-btn' + ( s.pinned ? ' is-on' : '' ) + '" data-pin="' + esc( s.id ) + '" aria-pressed="' + s.pinned + '" title="' + ( s.pinned ? 'Unpin' : 'Pin to top' ) + '"><span class="dashicons dashicons-star-' + ( s.pinned ? 'filled' : 'empty' ) + '" aria-hidden="true"></span><span class="screen-reader-text">Pin ' + esc( s.name ) + '</span></button>' +
				'<button type="button" class="altmsa-icon-btn' + ( s.hidden ? ' is-on' : '' ) + '" data-hide="' + esc( s.id ) + '" aria-pressed="' + s.hidden + '" title="' + ( s.hidden ? 'Show in my overview' : 'Hide from my overview' ) + '"><span class="dashicons dashicons-' + ( s.hidden ? 'hidden' : 'visibility' ) + '" aria-hidden="true"></span><span class="screen-reader-text">Hide ' + esc( s.name ) + '</span></button>' +
				'</td>';

			if ( row.error ) {
				return '<tr class="is-error">' + name + '<td colspan="9" class="altmsa-row-error"><span class="dashicons dashicons-warning" aria-hidden="true"></span> ' + esc( row.error ) + '</td>' + actions + '</tr>';
			}
			if ( ! r ) {
				return '<tr class="is-loading">' + name + '<td colspan="9"><span class="altmsa-skeleton"></span></td>' + actions + '</tr>';
			}
			var c = r.totals.current;
			var p = r.totals.previous;
			var top = r.insights && r.insights.length ? r.insights[ 0 ] : null;
			return '<tr>' + name +
				'<td class="altmsa-num">' + num( c.users ) + '</td>' +
				'<td>' + delta( c.users, p.users ) + '</td>' +
				'<td class="altmsa-num">' + num( c.sessions ) + '</td>' +
				'<td class="altmsa-num">' + ( c.sessions ? nfPct.format( c.engagementRate ) : '—' ) + '</td>' +
				'<td class="altmsa-num">' + num( c.keyEvents ) + ' ' + ( p.keyEvents >= 5 ? delta( c.keyEvents, p.keyEvents ) : '' ) + '</td>' +
				'<td class="altmsa-num">' + ( row.clicks === null ? '<span class="altmsa-muted" title="' + esc( r.search && r.search.status === 'not-mapped' ? 'No matching Search Console property' : r.search && r.search.status === 'no-scope' ? 'Search Console not connected' : ( r.search && r.search.message ) || '' ) + '">—</span>' : num( row.clicks ) + ' ' + ( r.search.totals.previous.clicks >= 10 ? delta( row.clicks, r.search.totals.previous.clicks ) : '' ) ) + '</td>' +
				'<td class="altmsa-col-spark">' + sparkline( r.daily.current.users, r.daily.dates ) + '</td>' +
				'<td>' + healthPill( r.health ) + '</td>' +
				'<td class="altmsa-col-insight">' + ( top ? insightChip( top ) : '<span class="altmsa-muted">Nothing unusual</span>' ) + '</td>' +
				actions + '</tr>';
		} ).join( '' );

		table.innerHTML = head + '<tbody>' + ( body || '<tr><td colspan="11" class="altmsa-muted">No sites match this filter.</td></tr>' ) + '</tbody>';
	}

	function drawPortfolio() {
		var box = document.getElementById( 'altmsa-portfolio' );
		if ( ! box ) {
			return;
		}
		var sites = visibleSites();
		var loaded = sites.filter( function ( s ) {
			return state.summaries[ s.id ];
		} );
		var tot = { users: 0, pUsers: 0, sessions: 0, pSessions: 0, ke: 0, pKe: 0, rev: 0, pRev: 0, clicks: 0, pClicks: 0, hasSearch: false };
		var attention = [];
		var wins = [];
		var atRisk = 0;
		var range = null;

		loaded.forEach( function ( s ) {
			var r = state.summaries[ s.id ];
			range = r.range;
			tot.users += r.totals.current.users;
			tot.pUsers += r.totals.previous.users;
			tot.sessions += r.totals.current.sessions;
			tot.pSessions += r.totals.previous.sessions;
			tot.ke += r.totals.current.keyEvents;
			tot.pKe += r.totals.previous.keyEvents;
			tot.rev += r.totals.current.revenue;
			tot.pRev += r.totals.previous.revenue;
			if ( r.search && r.search.status === 'ok' ) {
				tot.hasSearch = true;
				tot.clicks += r.search.totals.current.clicks;
				tot.pClicks += r.search.totals.previous.clicks;
			}
			if ( r.health.level === 'critical' || r.health.level === 'warning' ) {
				atRisk++;
			}
			( r.insights || [] ).forEach( function ( ins ) {
				var item = { site: s, insight: ins };
				if ( ins.level === 'critical' || ins.level === 'warning' ) {
					attention.push( item );
				} else if ( ins.level === 'good' ) {
					wins.push( item );
				}
			} );
		} );
		setPeriod( range );

		// One line for the whole portfolio: every loaded site's daily visitors added up.
		var aDates = null;
		var aCur = [];
		var aPrev = [];
		loaded.forEach( function ( s ) {
			var d = state.summaries[ s.id ].daily;
			if ( ! d || ! d.dates ) {
				return;
			}
			aDates = aDates || d.dates;
			d.current.users.forEach( function ( v, i ) {
				aCur[ i ] = ( aCur[ i ] || 0 ) + v;
			} );
			d.previous.users.forEach( function ( v, i ) {
				aPrev[ i ] = ( aPrev[ i ] || 0 ) + v;
			} );
		} );
		charts = aDates ? [ function () {
			lineChart( 'altmsa-all-line', aDates, aCur, aPrev, 'Visitors, all sites' );
		} ] : [];
		redrawCharts();

		var progress = loaded.length < sites.length ? '<span class="altmsa-muted"> · ' + loaded.length + ' of ' + sites.length + ' sites loaded</span>' : '';
		if ( ! loaded.length ) {
			box.innerHTML = tile( 'Visitors, all sites', '…', '', '<span class="altmsa-muted">Loading ' + sites.length + ' sites</span>' );
			return;
		}
		box.innerHTML =
			tile( 'Visitors, all sites', num( tot.users ), delta( tot.users, tot.pUsers ), progress ) +
			tile( 'Sessions', num( tot.sessions ), delta( tot.sessions, tot.pSessions ) ) +
			tile( 'Key events', num( tot.ke ), tot.pKe ? delta( tot.ke, tot.pKe ) : '' ) +
			( tot.hasSearch ? tile( 'Google search clicks', num( tot.clicks ), delta( tot.clicks, tot.pClicks ) ) : '' ) +
			( tot.rev || tot.pRev ? tile( 'Revenue', nfMoney.format( tot.rev ), delta( tot.rev, tot.pRev ) ) : '' ) +
			tile( 'Sites needing attention', String( atRisk ), '<span class="altmsa-muted">of ' + loaded.length + ' checked</span>' );

		var rank = { critical: 0, warning: 1 };
		attention.sort( function ( a, b ) {
			return rank[ a.insight.level ] - rank[ b.insight.level ];
		} );
		var done = loaded.length >= sites.length;
		document.getElementById( 'altmsa-attention' ).innerHTML = attention.length ? insightList( attention.slice( 0, 8 ), true ) :
			'<p class="altmsa-muted">' + ( done ? 'Nothing needs attention across your sites. ' : 'Checking every site…' ) + '</p>';
		document.getElementById( 'altmsa-wins' ).innerHTML = wins.length ? insightList( wins.slice( 0, 8 ), true ) :
			'<p class="altmsa-muted">' + ( done ? 'No notable improvements this period.' : 'Checking every site…' ) + '</p>';
	}

	function tile( label, value, sub, extra ) {
		return '<div class="altmsa-tile"><div class="altmsa-tile-label">' + esc( label ) + '</div><div class="altmsa-tile-value">' + value + '</div><div class="altmsa-tile-sub">' + ( sub || '' ) + ( extra || '' ) + '</div></div>';
	}

	function healthPill( h ) {
		if ( ! h || h.score === null ) {
			return '<span class="altmsa-pill is-none" title="Fewer than 50 sessions in either period: too little traffic for a meaningful score">' + esc( h && h.label ? h.label : 'No data' ) + '</span>';
		}
		var icon = { good: 'yes-alt', warning: 'flag', critical: 'warning' }[ h.level ] || 'marker';
		return '<span class="altmsa-pill is-' + esc( h.level ) + '" title="Health score: visitor trend, engagement, key events and data recording"><span class="dashicons dashicons-' + icon + '" aria-hidden="true"></span>' + esc( h.score ) + ' · ' + esc( h.label ) + '</span>';
	}

	var levelIcon = { critical: 'warning', warning: 'flag', good: 'chart-line', info: 'lightbulb' };
	var levelLabel = { critical: 'Urgent', warning: 'Watch', good: 'Win', info: 'Tip' };

	function insightChip( ins ) {
		return '<span class="altmsa-chip is-' + esc( ins.level ) + '"><span class="dashicons dashicons-' + levelIcon[ ins.level ] + '" aria-hidden="true"></span><span class="screen-reader-text">' + levelLabel[ ins.level ] + ': </span>' + esc( ins.title ) + '</span>';
	}

	function insightList( items, withSite ) {
		return '<ul class="altmsa-insights">' + items.map( function ( it ) {
			var ins = it.insight || it;
			return '<li class="altmsa-insight is-' + esc( ins.level ) + '">' +
				'<span class="altmsa-insight-icon dashicons dashicons-' + levelIcon[ ins.level ] + '" aria-hidden="true"></span>' +
				'<div><div class="altmsa-insight-title"><span class="altmsa-insight-level">' + levelLabel[ ins.level ] + '</span>' +
				( withSite ? '<button type="button" class="altmsa-site-link" data-open="' + esc( it.site.id ) + '">' + esc( it.site.name ) + '</button> — ' : '' ) +
				esc( ins.title ) + '</div>' +
				( withSite ? '' : '<p>' + esc( ins.detail ) + '</p>' + ( ins.action ? '<p class="altmsa-insight-action"><strong>What to do:</strong> ' + esc( ins.action ) + '</p>' : '' ) ) +
				'</div></li>';
		} ).join( '' ) + '</ul>';
	}

	/* ------------------------------------------------------------------
	 * Single site
	 * ---------------------------------------------------------------- */
	var current = null;
	var speedCache = {};
	var TABS = [
		[ 'overview', 'Overview', 'dashboard' ],
		[ 'traffic', 'Traffic sources', 'randomize' ],
		[ 'content', 'Pages & events', 'media-document' ],
		[ 'geo', 'Locations', 'location-alt' ],
		[ 'tech', 'Devices & tech', 'smartphone' ],
		[ 'timing', 'When they visit', 'clock' ],
		[ 'search', 'Google search', 'search' ],
		[ 'speed', 'Speed', 'performance' ],
		[ 'insights', 'Insights', 'lightbulb' ]
	];

	function favicon( url, size ) {
		if ( ! url ) {
			return '<span class="altmsa-fav altmsa-fav-blank" aria-hidden="true"></span>';
		}
		// A letter badge drawn locally: no request leaves the site.
		var host = url.replace( /^https?:\/\//, '' ).replace( /^www\./, '' ).replace( /\/.*$/, '' );
		var hash = 0;
		for ( var i = 0; i < host.length; i++ ) {
			hash = ( hash * 31 + host.charCodeAt( i ) ) % 360;
		}
		var px = size || 16;
		return '<span class="altmsa-fav altmsa-fav-letter" aria-hidden="true" style="width:' + px + 'px;height:' + px + 'px;font-size:' + Math.round( px * 0.62 ) + 'px;background:hsl(' + hash + ',55%,42%)">' + esc( ( host.charAt( 0 ) || '?' ).toUpperCase() ) + '</span>';
	}

	function searchOk( r ) {
		return r && r.search && r.search.status === 'ok';
	}

	function gscLink( r ) {
		var prop = r && r.search && r.search.property;
		return prop ? 'https://search.google.com/search-console/performance/search-analytics?resource_id=' + encodeURIComponent( prop ) : 'https://search.google.com/search-console';
	}

	function renderSite( id, force ) {
		var token = state.token;
		var s = findSite( id );
		if ( ! s ) {
			state.site = '';
			route();
			return;
		}
		var idx = state.sites.indexOf( s );
		var prev = state.sites[ ( idx - 1 + state.sites.length ) % state.sites.length ];
		var next = state.sites[ ( idx + 1 ) % state.sites.length ];
		if ( state.tab === 'audience' ) {
			state.tab = 'traffic'; // Old bookmarks.
		}

		app.innerHTML =
			'<header class="altmsa-hero">' +
				'<button type="button" class="altmsa-hero-back" data-open="" title="All sites"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span><span class="screen-reader-text">All sites</span></button>' +
				'<span class="altmsa-site-icon">' + favicon( s.url, 44 ) + '</span>' +
				'<div class="altmsa-hero-title"><h2>' + esc( s.name ) + '</h2>' +
					'<span class="altmsa-hero-meta">' + ( s.url ? '<a href="' + esc( s.url ) + '" target="_blank" rel="noopener">' + esc( s.url.replace( /^https?:\/\//, '' ).replace( /\/$/, '' ) ) + ' <span class="dashicons dashicons-external" aria-hidden="true"></span></a><span aria-hidden="true"> · </span>' : '' ) +
					( s.group ? esc( s.group ) + '<span aria-hidden="true"> · </span>' : '' ) + 'GA4 ' + esc( s.id ) + '</span></div>' +
				'<span class="altmsa-live" id="altmsa-live" hidden></span>' +
				'<span class="altmsa-toolbar-spacer"></span>' +
				'<div class="altmsa-hero-actions">' +
					'<button type="button" class="altmsa-hero-btn" id="altmsa-print-btn"><span class="dashicons dashicons-printer" aria-hidden="true"></span> Client report</button>' +
					'<a class="altmsa-hero-btn" href="https://analytics.google.com/analytics/web/#/p' + esc( s.id ) + '/reports/intelligenthome" target="_blank" rel="noopener"><span class="dashicons dashicons-chart-area" aria-hidden="true"></span> Google Analytics</a>' +
					'<button type="button" class="altmsa-hero-btn is-icon" data-open="' + esc( prev.id ) + '" title="Previous site: ' + esc( prev.name ) + '"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span><span class="screen-reader-text">Previous site</span></button>' +
					'<button type="button" class="altmsa-hero-btn is-icon" data-open="' + esc( next.id ) + '" title="Next site: ' + esc( next.name ) + '"><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span><span class="screen-reader-text">Next site</span></button>' +
				'</div>' +
			'</header>' +
			'<div class="altmsa-portal">' +
				'<nav class="altmsa-side" id="altmsa-side" aria-label="Report sections"></nav>' +
				'<div class="altmsa-main" id="altmsa-site-body"><div class="altmsa-card altmsa-loading"><span class="altmsa-skeleton"></span><p>Loading ' + esc( s.name ) + '…</p></div></div>' +
			'</div>';
		drawSideNav( null );

		api( 'report/' + id, reportParams( 'detail', force ) ).then( function ( r ) {
			if ( token !== state.token ) {
				return;
			}
			current = r;
			state.summaries[ id ] = r;
			drawSite( r );
		} ).catch( function ( err ) {
			if ( token === state.token ) {
				document.getElementById( 'altmsa-site-body' ).innerHTML = errorCard( err.message );
			}
		} );

		api( 'realtime/' + id ).then( function ( d ) {
			var live = document.getElementById( 'altmsa-live' );
			if ( live && token === state.token ) {
				live.hidden = false;
				live.innerHTML = '<span class="altmsa-live-dot" aria-hidden="true"></span><strong>' + num( d.users ) + '</strong> active now <span class="altmsa-live-sub">last 30 min</span>';
			}
		} ).catch( function () {} );
	}

	function drawSideNav( r ) {
		var nav = document.getElementById( 'altmsa-side' );
		if ( ! nav ) {
			return;
		}
		nav.innerHTML = '<div role="tablist" aria-orientation="vertical">' + TABS.map( function ( t ) {
			var count = t[ 0 ] === 'insights' && r && r.insights.length ? ' <span class="altmsa-count">' + r.insights.length + '</span>' : '';
			return '<button type="button" role="tab" id="altmsa-tab-' + t[ 0 ] + '" aria-selected="' + ( state.tab === t[ 0 ] ) + '" aria-controls="altmsa-tab-body" data-tab="' + t[ 0 ] + '"' + ( r ? '' : ' disabled' ) + '><span class="dashicons dashicons-' + t[ 2 ] + '" aria-hidden="true"></span><span class="altmsa-side-label">' + t[ 1 ] + '</span>' + count + '</button>';
		} ).join( '' ) + '</div>';
	}

	function siteTiles( r ) {
		var c = r.totals.current;
		var p = r.totals.previous;
		var html =
			tile( 'Visitors', num( c.users ), delta( c.users, p.users ) ) +
			tile( 'Sessions', num( c.sessions ), delta( c.sessions, p.sessions ) ) +
			tile( 'Engagement rate', c.sessions ? nfPct.format( c.engagementRate ) : '—', delta( c.engagementRate, p.engagementRate, { points: true } ) ) +
			tile( 'Key events', num( c.keyEvents ), delta( c.keyEvents, p.keyEvents ) );
		if ( searchOk( r ) ) {
			var sc = r.search.totals.current;
			var sp = r.search.totals.previous;
			html += tile( 'Google search clicks', num( sc.clicks ), delta( sc.clicks, sp.clicks ) ) +
				tile( 'Search impressions', num( sc.impressions ), delta( sc.impressions, sp.impressions ) );
		} else {
			html += tile( 'Page views', num( c.views ), delta( c.views, p.views ) ) +
				tile( 'Avg. session time', duration( c.avgDuration ), delta( c.avgDuration, p.avgDuration ) );
		}
		if ( c.revenue || p.revenue ) {
			html += tile( 'Revenue', nfMoney.format( c.revenue ), delta( c.revenue, p.revenue ) );
		}
		return html;
	}

	function drawSite( r ) {
		setPeriod( r.range );
		if ( ! TABS.some( function ( t ) {
			return t[ 0 ] === state.tab;
		} ) ) {
			state.tab = 'overview';
		}
		drawSideNav( r );
		var notes = '';
		if ( r.warning ) {
			notes += '<div class="altmsa-card altmsa-warn" role="status"><span class="dashicons dashicons-clock" aria-hidden="true"></span> Showing the last saved numbers. Google said: ' + esc( r.warning ) + '</div>';
		}
		if ( r.refreshing ) {
			notes += '<div class="altmsa-note" role="status"><span class="dashicons dashicons-update" aria-hidden="true"></span> Fresh numbers are being fetched from Google in the background. Refresh the page in a minute to see them.</div>';
		}
		document.getElementById( 'altmsa-site-body' ).innerHTML = notes + '<div id="altmsa-tab-body" role="tabpanel" aria-labelledby="altmsa-tab-' + esc( state.tab ) + '"></div>';
		drawTab( r );
	}

	function drawTab( r ) {
		hideTip();
		charts = [];
		var body = document.getElementById( 'altmsa-tab-body' );
		if ( ! body ) {
			return;
		}
		body.setAttribute( 'aria-labelledby', 'altmsa-tab-' + state.tab );
		var fn = { overview: tabOverview, traffic: tabTraffic, content: tabContent, geo: tabGeo, tech: tabTech, timing: tabTiming, search: tabSearch, speed: tabSpeed, insights: tabInsights }[ state.tab ];
		body.innerHTML = fn( r );
		afterTab( r );
	}

	/* ---- Shared pieces ------------------------------------------------ */
	function sectionHead( title, sub, right ) {
		return '<div class="altmsa-section-head"><div><h2 class="altmsa-section-title">' + esc( title ) + '</h2>' + ( sub ? '<p class="altmsa-muted altmsa-small">' + sub + '</p>' : '' ) + '</div>' + ( right || '' ) + '</div>';
	}

	function sum( arr ) {
		return ( arr || [] ).reduce( function ( a, b ) {
			return a + ( +b || 0 );
		}, 0 );
	}

	function cap( s ) {
		s = String( s || '' );
		return s.charAt( 0 ).toUpperCase() + s.slice( 1 );
	}

	/** Small area sparkline that fills its tile; colour from the stylesheet. */
	function sparkArea( values ) {
		values = ( values || [] ).filter( function ( v ) {
			return v !== null && v !== undefined;
		} );
		if ( values.length < 2 ) {
			return '';
		}
		if ( values.length > 92 ) {
			values = bucket( values.map( function () {
				return '';
			} ), values, values ).cur;
		}
		var n = values.length;
		var max = Math.max.apply( null, values.concat( [ 0.0001 ] ) );
		var pts = values.map( function ( v, i ) {
			return ( i / ( n - 1 ) * 100 ).toFixed( 2 ) + ',' + ( 30 - v / max * 26 - 2 ).toFixed( 2 );
		} );
		return '<svg class="altmsa-kpi-spark" viewBox="0 0 100 30" preserveAspectRatio="none" aria-hidden="true" focusable="false">' +
			'<path class="altmsa-kpi-area" d="M0,30L' + pts.join( 'L' ) + 'L100,30Z"/>' +
			'<polyline class="altmsa-kpi-line" points="' + pts.join( ' ' ) + '"/></svg>';
	}

	/* Chart metrics: [ label, daily series getter, value format ]. */
	var METRICS = {
		users: [ 'Visitors', function ( r, w ) {
			return r.daily[ w ].users;
		}, 'num' ],
		sessions: [ 'Sessions', function ( r, w ) {
			return r.daily[ w ].sessions;
		}, 'num' ],
		views: [ 'Page views', function ( r, w ) {
			return r.daily[ w ].views;
		}, 'num' ],
		engagementRate: [ 'Engagement rate', function ( r, w ) {
			return r.daily[ w ].engagementRate;
		}, 'pct' ],
		keyEvents: [ 'Key events', function ( r, w ) {
			return r.daily[ w ].keyEvents;
		}, 'num' ],
		clicks: [ 'Google search clicks', function ( r, w ) {
			return searchOk( r ) && r.search.daily ? r.search.daily[ w ].clicks : [];
		}, 'num' ]
	};

	function kpiTiles( r ) {
		var c = r.totals.current;
		var p = r.totals.previous;
		var vps = c.sessions ? c.views / c.sessions : 0;
		var pvps = p.sessions ? p.views / p.sessions : 0;
		var list = [
			[ 'users', 'Visitors', num( c.users ), delta( c.users, p.users ) ],
			[ 'sessions', 'Sessions', num( c.sessions ), delta( c.sessions, p.sessions ) ],
			[ 'views', 'Page views', num( c.views ), delta( c.views, p.views ) ],
			[ null, 'Views per session', vps ? vps.toFixed( 2 ) : '—', pvps ? delta( vps, pvps ) : '' ],
			[ 'engagementRate', 'Engagement rate', c.sessions ? nfPct.format( c.engagementRate ) : '—', delta( c.engagementRate, p.engagementRate, { points: true } ) ],
			[ null, 'Avg. session time', duration( c.avgDuration ), delta( c.avgDuration, p.avgDuration ) ],
			[ null, 'Bounce rate', c.sessions ? nfPct.format( c.bounceRate ) : '—', delta( c.bounceRate, p.bounceRate, { points: true, invert: true } ) ],
			[ 'keyEvents', 'Key events', num( c.keyEvents ), delta( c.keyEvents, p.keyEvents ) ]
		];
		if ( c.revenue || p.revenue ) {
			list.push( [ null, 'Revenue', nfMoney.format( c.revenue ), delta( c.revenue, p.revenue ) ] );
		}
		if ( searchOk( r ) ) {
			list.push( [ 'clicks', 'Google search clicks', num( r.search.totals.current.clicks ), delta( r.search.totals.current.clicks, r.search.totals.previous.clicks ) ] );
		}
		return '<div class="altmsa-kpis">' + list.map( function ( k ) {
			var spark = k[ 0 ] ? sparkArea( METRICS[ k[ 0 ] ][ 1 ]( r, 'current' ) ) : '';
			var inner = '<span class="altmsa-kpi-label">' + esc( k[ 1 ] ) + '</span><span class="altmsa-kpi-value">' + k[ 2 ] + '</span><span class="altmsa-kpi-delta">' + ( k[ 3 ] || '&nbsp;' ) + '</span>' + spark;
			if ( ! k[ 0 ] ) {
				return '<div class="altmsa-kpi">' + inner + '</div>';
			}
			var on = state.metric === k[ 0 ];
			return '<button type="button" class="altmsa-kpi is-clickable' + ( on ? ' is-active' : '' ) + '" data-kpi="' + k[ 0 ] + '" aria-pressed="' + on + '" title="Show ' + esc( k[ 1 ].toLowerCase() ) + ' on the chart">' + inner + '</button>';
		} ).join( '' ) + '</div>';
	}

	/* Categorical colours, in fixed order (c1..c6); the rest fold into "Other". */
	function foldOther( items, max ) {
		items = items.filter( function ( d ) {
			return d.value > 0;
		} );
		if ( items.length <= max ) {
			return items;
		}
		var head = items.slice( 0, max - 1 );
		head.push( { name: 'Other', value: sum( items.slice( max - 1 ).map( function ( d ) {
			return d.value;
		} ) ), other: true } );
		return head;
	}

	/** Donut with a legend table (the legend doubles as the table view). */
	function donut( items, unit, opts ) {
		opts = opts || {};
		items = foldOther( items, 6 );
		var total = sum( items.map( function ( d ) {
			return d.value;
		} ) );
		if ( ! total ) {
			return '<p class="altmsa-muted">No data for this period.</p>';
		}
		var R = 64;
		var r0 = 44;
		var a = -Math.PI / 2;
		var arcs = items.map( function ( d, i ) {
			var cls = d.other ? 'c0' : 'c' + ( i + 1 );
			var share = d.value / total;
			var tip = esc( d.name ) + '|' + nf.format( Math.round( d.value ) ) + ' ' + esc( unit ) + ' · ' + nfPct.format( share );
			if ( items.length === 1 ) {
				return '<circle class="altmsa-arc ' + cls + '" cx="70" cy="70" r="' + ( ( R + r0 ) / 2 ) + '" stroke-width="' + ( R - r0 ) + '" fill="none" data-tip="' + tip + '"/>';
			}
			var a0 = a;
			var a1 = a + share * Math.PI * 2;
			a = a1;
			var large = a1 - a0 > Math.PI ? 1 : 0;
			var p = function ( rad, ang ) {
				return ( 70 + rad * Math.cos( ang ) ).toFixed( 2 ) + ',' + ( 70 + rad * Math.sin( ang ) ).toFixed( 2 );
			};
			return '<path class="altmsa-arc ' + cls + '" data-tip="' + tip + '" d="M' + p( R, a0 ) + 'A' + R + ',' + R + ' 0 ' + large + ' 1 ' + p( R, a1 ) + 'L' + p( r0, a1 ) + 'A' + r0 + ',' + r0 + ' 0 ' + large + ' 0 ' + p( r0, a0 ) + 'Z"/>';
		} ).join( '' );
		var svg = '<svg class="altmsa-donut" viewBox="0 0 140 140" width="140" height="140" role="img" aria-label="' + esc( opts.label || unit ) + ' share: ' + esc( items.map( function ( d ) {
			return d.name + ' ' + Math.round( d.value / total * 100 ) + '%';
		} ).join( ', ' ) ) + '">' + arcs +
			'<text x="70" y="68" text-anchor="middle" class="altmsa-donut-total">' + esc( nfShort.format( total ) ) + '</text>' +
			'<text x="70" y="86" text-anchor="middle" class="altmsa-donut-unit">' + esc( unit ) + '</text></svg>';
		var legend = '<table class="altmsa-legend-table"><tbody>' + items.map( function ( d, i ) {
			return '<tr><td><span class="altmsa-key ' + ( d.other ? 'c0' : 'c' + ( i + 1 ) ) + '"></span>' + esc( d.name ) + '</td><td class="altmsa-num altmsa-strong">' + Math.round( d.value / total * 100 ) + '%</td><td class="altmsa-num altmsa-muted">' + num( d.value ) + '</td>' +
				( d.extra !== undefined ? '<td class="altmsa-num altmsa-muted">' + d.extra + '</td>' : '' ) + '</tr>';
		} ).join( '' ) + '</tbody></table>';
		return '<div class="altmsa-donut-wrap">' + svg + legend + '</div>';
	}

	/**
	 * Table whose first column carries a bar for each row's share of the total.
	 * o: { head, name(row), key, label, cols: [ [ heading, fn(row) ] ], limit, total }
	 */
	function shareTable( rows, o ) {
		rows = ( rows || [] ).filter( function ( x ) {
			return x && x.cur && x.cur[ o.key ] > 0;
		} );
		if ( ! rows.length ) {
			return '<p class="altmsa-muted">' + esc( o.empty || 'No data for this period.' ) + '</p>';
		}
		var total = o.total || sum( rows.map( function ( x ) {
			return x.cur[ o.key ];
		} ) );
		var max = Math.max.apply( null, rows.map( function ( x ) {
			return x.cur[ o.key ];
		} ) );
		rows = rows.slice( 0, o.limit || 10 );
		return '<div class="altmsa-table-wrap"><table class="altmsa-table altmsa-share-table"><thead><tr><th scope="col">' + esc( o.head ) + '</th><th scope="col" class="altmsa-num">' + esc( o.label ) + '</th><th scope="col" class="altmsa-num">Share</th>' +
			( o.cols || [] ).map( function ( c ) {
				return '<th scope="col"' + ( c[ 2 ] === false ? '' : ' class="altmsa-num"' ) + '>' + esc( c[ 0 ] ) + '</th>';
			} ).join( '' ) + '</tr></thead><tbody>' +
			rows.map( function ( x ) {
				var v = x.cur[ o.key ];
				return '<tr><td class="altmsa-share-cell"><span class="altmsa-share-bar" style="width:' + Math.max( 1, v / max * 100 ).toFixed( 1 ) + '%" aria-hidden="true"></span><span class="altmsa-share-name">' + o.name( x ) + '</span></td>' +
					'<td class="altmsa-num altmsa-strong">' + num( v ) + '</td><td class="altmsa-num altmsa-muted">' + nfPct.format( total ? v / total : 0 ) + '</td>' +
					( o.cols || [] ).map( function ( c ) {
						return '<td' + ( c[ 2 ] === false ? '' : ' class="altmsa-num"' ) + '>' + c[ 1 ]( x ) + '</td>';
					} ).join( '' ) + '</tr>';
			} ).join( '' ) + '</tbody></table></div>';
	}

	function changeCell( x, key, min ) {
		return x.prev && x.prev[ key ] >= ( min || 10 ) ? delta( x.cur[ key ], x.prev[ key ] ) : '<span class="altmsa-delta is-flat">new</span>';
	}

	/* ---- Maps --------------------------------------------------------- */
	var MAPS = window.ALTMSA_MAPS || null;
	var nameToCode = null;

	function countryCode( row ) {
		if ( row.label && /^[A-Z]{2}$/.test( row.label ) ) {
			return row.label;
		}
		if ( ! nameToCode && MAPS ) {
			nameToCode = {};
			Object.keys( MAPS.world.c ).forEach( function ( code ) {
				nameToCode[ MAPS.world.c[ code ][ 0 ].toLowerCase() ] = code;
			} );
		}
		return nameToCode ? nameToCode[ String( row.name ).toLowerCase() ] || '' : '';
	}

	/** Sequential step 1..7 from a value (square root, so small countries still show). */
	function seqStep( v, max ) {
		if ( ! v || ! max ) {
			return 0;
		}
		return Math.max( 1, Math.min( 7, Math.ceil( Math.sqrt( v / max ) * 7 ) ) );
	}

	function usRows( r ) {
		return ( r.regions || [] ).filter( function ( x ) {
			return x.label === 'US' && MAPS && MAPS.us.c[ x.name ];
		} );
	}

	/** Choropleth: kind 'world' (rows keyed by country) or 'us' (rows keyed by state). */
	function mapSvg( kind, rows, key, unit ) {
		if ( ! MAPS ) {
			return '<p class="altmsa-muted">The map could not be loaded.</p>';
		}
		var m = MAPS[ kind ];
		var vals = {};
		var total = 0;
		( rows || [] ).forEach( function ( x ) {
			var code = kind === 'world' ? countryCode( x ) : x.name;
			var v = x.cur[ key ] || 0;
			if ( code && m.c[ code ] ) {
				vals[ code ] = ( vals[ code ] || 0 ) + v;
			}
			total += v;
		} );
		var max = Math.max.apply( null, Object.keys( vals ).map( function ( k ) {
			return vals[ k ];
		} ).concat( [ 0 ] ) );
		var paths = Object.keys( m.c ).map( function ( code ) {
			var name = kind === 'world' ? m.c[ code ][ 0 ] : code;
			var d = kind === 'world' ? m.c[ code ][ 1 ] : m.c[ code ];
			var v = vals[ code ] || 0;
			var tip = esc( name ) + '|' + ( v ? nf.format( Math.round( v ) ) + ' ' + esc( unit ) + ' · ' + nfPct.format( total ? v / total : 0 ) : 'No ' + esc( unit ) );
			return '<path class="altmsa-region q' + seqStep( v, max ) + '" d="' + d + '" data-tip="' + tip + '"/>';
		} ).join( '' );
		var legend = '<div class="altmsa-map-legend" aria-hidden="true"><span>Fewer</span>' + [ 1, 2, 3, 4, 5, 6, 7 ].map( function ( i ) {
			return '<i class="q' + i + '"></i>';
		} ).join( '' ) + '<span>More ' + esc( unit ) + '</span>' + ( max ? '<span class="altmsa-muted"> · top: ' + num( max ) + '</span>' : '' ) + '</div>';
		return '<div class="altmsa-map"><svg viewBox="0 0 ' + m.w + ' ' + m.h + '" role="img" aria-label="Map of ' + esc( unit ) + ' by ' + ( kind === 'world' ? 'country' : 'US state' ) + '. The table lists the numbers.">' + paths + '</svg></div>' + legend;
	}

	/* ---- When visitors come ------------------------------------------ */
	var DAYS = [ 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' ];
	var DAY_ORDER = [ 1, 2, 3, 4, 5, 6, 0 ];

	function hourLabel( h, long ) {
		var ap = h < 12 ? ( long ? ' am' : 'a' ) : ( long ? ' pm' : 'p' );
		var hh = h % 12 === 0 ? 12 : h % 12;
		return hh + ap;
	}

	function hasHours( r ) {
		return r.hours && r.hours.length === 7 && sum( r.hours.map( sum ) ) > 0;
	}

	function heatmap( grid, compact ) {
		var max = Math.max.apply( null, grid.map( function ( row ) {
			return Math.max.apply( null, row );
		} ) );
		var head = '<div class="altmsa-hm-row altmsa-hm-head"><span></span>' + grid[ 0 ].map( function ( v, h ) {
			return '<span>' + ( h % 3 === 0 ? hourLabel( h ) : '' ) + '</span>';
		} ).join( '' ) + '</div>';
		var rows = DAY_ORDER.map( function ( d ) {
			return '<div class="altmsa-hm-row"><span class="altmsa-hm-day">' + DAYS[ d ].slice( 0, compact ? 1 : 3 ) + '</span>' + grid[ d ].map( function ( v, h ) {
				return '<span class="altmsa-hm-cell q' + seqStep( v, max ) + '" data-tip="' + DAYS[ d ] + ' ' + hourLabel( h, true ) + '–' + hourLabel( ( h + 1 ) % 24, true ) + '|' + nf.format( Math.round( v ) ) + ' sessions"></span>';
			} ).join( '' ) + '</div>';
		} ).join( '' );
		return '<div class="altmsa-heatmap' + ( compact ? ' is-compact' : '' ) + '" role="img" aria-label="Sessions by day of week and hour of day">' + head + rows + '</div>' +
			'<div class="altmsa-map-legend" aria-hidden="true"><span>Quiet</span>' + [ 1, 2, 3, 4, 5, 6, 7 ].map( function ( i ) {
				return '<i class="q' + i + '"></i>';
			} ).join( '' ) + '<span>Busy</span></div>';
	}

	function timingFacts( grid ) {
		var byDay = DAY_ORDER.map( function ( d ) {
			return { d: d, v: sum( grid[ d ] ) };
		} );
		var byHour = grid[ 0 ].map( function ( x, h ) {
			return { h: h, v: sum( grid.map( function ( row ) {
				return row[ h ];
			} ) ) };
		} );
		var total = sum( byDay.map( function ( x ) {
			return x.v;
		} ) );
		var bestDay = byDay.slice().sort( function ( a, b ) {
			return b.v - a.v;
		} )[ 0 ];
		var quietDay = byDay.slice().sort( function ( a, b ) {
			return a.v - b.v;
		} )[ 0 ];
		// Busiest 3-hour window across the week.
		var best = { h: 0, v: -1 };
		for ( var h = 0; h < 24; h++ ) {
			var w = byHour[ h ].v + byHour[ ( h + 1 ) % 24 ].v + byHour[ ( h + 2 ) % 24 ].v;
			if ( w > best.v ) {
				best = { h: h, v: w };
			}
		}
		var weekend = ( byDay[ 5 ].v + byDay[ 6 ].v ) / ( total || 1 );
		return { byDay: byDay, byHour: byHour, total: total, bestDay: bestDay, quietDay: quietDay, best: best, weekend: weekend };
	}

	function timingCards( f ) {
		return '<div class="altmsa-facts">' +
			'<div class="altmsa-fact"><span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span><div><span class="altmsa-fact-label">Busiest day</span><strong>' + DAYS[ f.bestDay.d ] + '</strong><span class="altmsa-muted">' + nfPct.format( f.bestDay.v / ( f.total || 1 ) ) + ' of sessions</span></div></div>' +
			'<div class="altmsa-fact"><span class="dashicons dashicons-clock" aria-hidden="true"></span><div><span class="altmsa-fact-label">Busiest time</span><strong>' + hourLabel( f.best.h, true ) + '–' + hourLabel( ( f.best.h + 3 ) % 24, true ) + '</strong><span class="altmsa-muted">' + nfPct.format( f.best.v / ( f.total || 1 ) ) + ' of sessions</span></div></div>' +
			'<div class="altmsa-fact"><span class="dashicons dashicons-coffee" aria-hidden="true"></span><div><span class="altmsa-fact-label">Quietest day</span><strong>' + DAYS[ f.quietDay.d ] + '</strong><span class="altmsa-muted">' + nfPct.format( f.quietDay.v / ( f.total || 1 ) ) + ' of sessions</span></div></div>' +
			'<div class="altmsa-fact"><span class="dashicons dashicons-palmtree" aria-hidden="true"></span><div><span class="altmsa-fact-label">Weekends</span><strong>' + nfPct.format( f.weekend ) + '</strong><span class="altmsa-muted">of all sessions</span></div></div>' +
		'</div>';
	}

	function columnBars( items, unit ) {
		var max = Math.max.apply( null, items.map( function ( d ) {
			return d.value;
		} ).concat( [ 1 ] ) );
		return '<div class="altmsa-cols" role="img" aria-label="' + esc( items.map( function ( d ) {
			return d.name + ' ' + nf.format( Math.round( d.value ) );
		} ).join( ', ' ) ) + '">' + items.map( function ( d ) {
			return '<span class="altmsa-col" data-tip="' + esc( d.full || d.name ) + '|' + nf.format( Math.round( d.value ) ) + ' ' + esc( unit ) + '"><span class="altmsa-col-bar" style="height:' + Math.max( 2, d.value / max * 100 ).toFixed( 1 ) + '%"></span><span class="altmsa-col-label">' + esc( d.name ) + '</span></span>';
		} ).join( '' ) + '</div>';
	}

	/* ---- Overview ---------------------------------------------------- */
	function metricSwitch( group, items, active ) {
		return '<div class="altmsa-seg" role="radiogroup" aria-label="Chart metric">' + items.map( function ( m ) {
			return '<button type="button" role="radio" aria-checked="' + ( active === m[ 0 ] ) + '" data-metric="' + m[ 0 ] + '" data-group="' + group + '">' + m[ 1 ] + '</button>';
		} ).join( '' ) + '</div>';
	}

	function legendFor( r ) {
		return '<div class="altmsa-legend"><span class="altmsa-key altmsa-key-cur"></span>This period <span class="altmsa-key altmsa-key-prev"></span>' + ( r.range.compare === 'yoy' ? 'Last year' : 'Previous period' ) + '</div>';
	}

	function channelItems( r ) {
		return ( r.channels || [] ).map( function ( ch ) {
			return { name: ch.name, value: ch.cur.sessions };
		} );
	}

	function deviceItems( r ) {
		return ( r.devices || [] ).map( function ( d ) {
			return { name: cap( d.name ), value: d.cur.sessions, extra: nfPct.format( d.cur.engagementRate || 0 ) + ' engaged' };
		} );
	}

	function pageName( r ) {
		var base = r.site.url ? r.site.url.replace( /\/$/, '' ) : '';
		return function ( pg ) {
			var title = pg.label ? '<span class="altmsa-page-title">' + esc( pg.label ) + '</span>' : '';
			var link = base && pg.name.charAt( 0 ) === '/' ? '<a href="' + esc( base + pg.name ) + '" target="_blank" rel="noopener">' + esc( pg.name ) + '</a>' : esc( pg.name );
			return title + '<span class="altmsa-page-path">' + link + '</span>';
		};
	}

	function tabOverview( r ) {
		if ( ! METRICS[ state.metric ] || ( state.metric === 'clicks' && ! searchOk( r ) ) ) {
			state.metric = 'users';
		}
		var top = r.insights.slice( 0, 3 );
		var countries = r.countries || [];
		var geoTotal = sum( countries.map( function ( x ) {
			return x.cur.users;
		} ) );
		return kpiTiles( r ) +
			'<div class="altmsa-grid-main">' +
				'<section class="altmsa-card altmsa-chart-card" aria-labelledby="altmsa-trend-h"><div class="altmsa-card-head"><h2 id="altmsa-trend-h">' + esc( METRICS[ state.metric ][ 0 ] ) + ' over time</h2>' + legendFor( r ) + '</div>' +
					'<div class="altmsa-chart" id="altmsa-line"></div><p class="altmsa-muted altmsa-small altmsa-hint">Click a number above to chart it.</p></section>' +
				'<section class="altmsa-card altmsa-insights-card is-compact" aria-labelledby="altmsa-ins-h"><div class="altmsa-card-head"><h2 id="altmsa-ins-h">Top insights</h2>' + healthPill( r.health ) + '</div>' +
					( top.length ? insightList( top, false ) : '<p class="altmsa-muted">Nothing unusual this period. Traffic, engagement and key events are steady.</p>' ) +
					( r.insights.length ? '<button type="button" class="button-link" data-tab="insights">See all ' + r.insights.length + ' insights with what to do →</button>' : '' ) +
				'</section>' +
			'</div>' +
			'<div class="altmsa-grid-main">' +
				'<section class="altmsa-card"><div class="altmsa-card-head"><h2>Where visitors are</h2><button type="button" class="button-link" data-tab="geo">All locations →</button></div>' +
					'<div class="altmsa-geo-mini"><div>' + mapSvg( 'world', countries, 'users', 'visitors' ) + '</div>' +
					'<ol class="altmsa-rank">' + countries.slice( 0, 6 ).map( function ( x ) {
						return '<li><span class="altmsa-rank-name">' + esc( x.name ) + '</span><span class="altmsa-rank-val">' + num( x.cur.users ) + '</span><span class="altmsa-rank-share">' + nfPct.format( geoTotal ? x.cur.users / geoTotal : 0 ) + '</span></li>';
					} ).join( '' ) + '</ol></div></section>' +
				'<section class="altmsa-card"><div class="altmsa-card-head"><h2>Traffic sources</h2><button type="button" class="button-link" data-tab="traffic">Details →</button></div>' + donut( channelItems( r ), 'sessions', { label: 'Sessions by channel' } ) + '</section>' +
			'</div>' +
			'<div class="altmsa-grid-2">' +
				'<section class="altmsa-card"><div class="altmsa-card-head"><h2>Top pages</h2><button type="button" class="button-link" data-tab="content">All pages →</button></div>' +
					shareTable( r.pages, { head: 'Page', key: 'views', label: 'Views', name: pageName( r ), limit: 6, cols: [ [ 'Change', function ( x ) {
						return changeCell( x, 'views' );
					}, false ] ] } ) + '</section>' +
				'<section class="altmsa-card"><div class="altmsa-card-head"><h2>Top referrers</h2><button type="button" class="button-link" data-tab="traffic">All sources →</button></div>' +
					shareTable( r.sources, { head: 'Source / medium', key: 'sessions', label: 'Sessions', name: function ( x ) {
						return esc( x.name );
					}, limit: 6, cols: [ [ 'Change', function ( x ) {
						return changeCell( x, 'sessions' );
					}, false ] ] } ) + '</section>' +
			'</div>' +
			'<div class="altmsa-grid-3">' +
				'<section class="altmsa-card"><div class="altmsa-card-head"><h2>Devices</h2><button type="button" class="button-link" data-tab="tech">Devices &amp; tech →</button></div>' + donut( deviceItems( r ), 'sessions', { label: 'Sessions by device' } ) + '</section>' +
				'<section class="altmsa-card"><div class="altmsa-card-head"><h2>New vs returning</h2></div>' + donut( visitorItems( r ), 'visitors', { label: 'New and returning visitors' } ) + '</section>' +
				'<section class="altmsa-card"><div class="altmsa-card-head"><h2>When visitors come</h2><button type="button" class="button-link" data-tab="timing">Details →</button></div>' +
					( hasHours( r ) ? heatmap( r.hours, true ) : '<p class="altmsa-muted">Shown after the next refresh from Google.</p>' ) + '</section>' +
			'</div>' +
			( searchOk( r ) ? '<section class="altmsa-card"><div class="altmsa-card-head"><h2>Top Google searches</h2><button type="button" class="button-link" data-tab="search">All search data →</button></div>' + queriesHtml( r, 6 ) + '</section>' : '' );
	}

	function visitorItems( r ) {
		return ( r.visitors || [] ).filter( function ( v ) {
			return v.name === 'new' || v.name === 'returning';
		} ).map( function ( v ) {
			return { name: cap( v.name ), value: v.cur.users, extra: nfPct.format( v.cur.engagementRate || 0 ) + ' engaged' };
		} );
	}

	/* ---- Traffic sources -------------------------------------------- */
	function tabTraffic( r ) {
		var channels = r.channels || [];
		var referrals = ( r.sources || [] ).filter( function ( x ) {
			return / \/ referral$/.test( x.name );
		} );
		return sectionHead( 'Traffic sources', 'How visitors found the site: channels, search engines, social networks and referring websites.' ) +
			'<div class="altmsa-grid-main altmsa-grid-flip">' +
				'<section class="altmsa-card"><h2>Channels</h2>' + donut( channelItems( r ), 'sessions', { label: 'Sessions by channel' } ) + '</section>' +
				'<section class="altmsa-card"><h2>Channel performance</h2>' + shareTable( channels, { head: 'Channel', key: 'sessions', label: 'Sessions', name: function ( x ) {
					return esc( x.name );
				}, limit: 12, cols: [
					[ 'Change', function ( x ) {
						return changeCell( x, 'sessions' );
					}, false ],
					[ 'Engaged', function ( x ) {
						return nfPct.format( x.cur.engagementRate || 0 );
					} ],
					[ 'Key events', function ( x ) {
						return num( x.cur.keyEvents || 0 );
					} ]
				] } ) + '</section>' +
			'</div>' +
			'<section class="altmsa-card"><h2>Sources</h2>' + sourcesHtml( r ) + '</section>' +
			( referrals.length ? '<section class="altmsa-card"><h2>Referring websites</h2>' + shareTable( referrals, { head: 'Website', key: 'sessions', label: 'Sessions', name: function ( x ) {
				return esc( x.name.replace( / \/ referral$/, '' ) );
			}, limit: 12, cols: [ [ 'Engaged', function ( x ) {
				return nfPct.format( x.cur.engagementRate || 0 );
			} ] ] } ) + '</section>' : '' );
	}

	/* ---- Locations ---------------------------------------------------- */
	function tabGeo( r ) {
		var us = usRows( r );
		var view = state.geo === 'us' && us.length ? 'us' : 'world';
		var key = state.geoMetric === 'sessions' ? 'sessions' : 'users';
		var unit = key === 'users' ? 'visitors' : 'sessions';
		var rows = view === 'us' ? us : ( r.countries || [] );
		var countryCols = [
			[ 'Sessions', function ( x ) {
				return num( x.cur.sessions || 0 );
			} ],
			[ 'Engaged', function ( x ) {
				return x.cur.engagementRate ? nfPct.format( x.cur.engagementRate ) : '—';
			} ],
			[ 'Key events', function ( x ) {
				return num( x.cur.keyEvents || 0 );
			} ],
			[ 'Change', function ( x ) {
				return changeCell( x, 'users' );
			}, false ]
		];
		return sectionHead( 'Locations', 'Where your visitors are, by country, US state and city. Hover the map for numbers.',
				'<div class="altmsa-head-tools">' +
					( us.length ? metricSwitch( 'geo', [ [ 'world', 'World' ], [ 'us', 'United States' ] ], view ) : '' ) +
					metricSwitch( 'geom', [ [ 'users', 'Visitors' ], [ 'sessions', 'Sessions' ] ], key ) +
				'</div>' ) +
			'<section class="altmsa-card altmsa-map-card">' + mapSvg( view, rows, key, unit ) + '</section>' +
			'<div class="altmsa-grid-2">' +
				'<section class="altmsa-card"><h2>Countries</h2>' + shareTable( r.countries, { head: 'Country', key: 'users', label: 'Visitors', name: function ( x ) {
					var code = countryCode( x );
					return ( code ? '<span class="altmsa-cc">' + esc( code ) + '</span>' : '' ) + esc( x.name );
				}, limit: 15, cols: countryCols.slice( 0, 2 ).concat( [ countryCols[ 3 ] ] ) } ) + '</section>' +
				'<section class="altmsa-card"><h2>' + ( us.length ? 'US states' : 'Regions' ) + '</h2>' + shareTable( us.length ? us : r.regions, { head: us.length ? 'State' : 'Region', key: 'users', label: 'Visitors', name: function ( x ) {
					return esc( x.name );
				}, limit: 15, empty: 'Shown after the next refresh from Google.', cols: [ [ 'Sessions', function ( x ) {
					return num( x.cur.sessions || 0 );
				} ] ] } ) + '</section>' +
			'</div>' +
			'<section class="altmsa-card"><h2>Cities</h2>' + shareTable( ( r.cities || [] ).filter( function ( c ) {
				return c.name !== '(not set)';
			} ), { head: 'City', key: 'users', label: 'Visitors', name: function ( x ) {
				return esc( x.name ) + ( x.label ? ' <span class="altmsa-cc">' + esc( x.label ) + '</span>' : '' );
			}, limit: 20, cols: [ [ 'Sessions', function ( x ) {
				return num( x.cur.sessions || 0 );
			} ], [ 'Change', function ( x ) {
				return changeCell( x, 'users' );
			}, false ] ] } ) + '</section>';
	}

	/* ---- Devices & tech ---------------------------------------------- */
	function techRows( rows ) {
		return function ( x ) {
			return esc( x.name );
		};
	}

	function tabTech( r ) {
		var techCols = [ [ 'Visitors', function ( x ) {
			return num( x.cur.users || 0 );
		} ], [ 'Engaged', function ( x ) {
			return nfPct.format( x.cur.engagementRate || 0 );
		} ] ];
		return sectionHead( 'Devices & technology', 'Phones, tablets and computers, the browsers and systems visitors use, and how many come back.' ) +
			'<div class="altmsa-grid-2">' +
				'<section class="altmsa-card"><h2>Devices</h2>' + donut( deviceItems( r ), 'sessions', { label: 'Sessions by device' } ) + '</section>' +
				'<section class="altmsa-card"><h2>New vs returning</h2>' + donut( visitorItems( r ), 'visitors', { label: 'New and returning visitors' } ) + '</section>' +
			'</div>' +
			'<div class="altmsa-grid-2">' +
				'<section class="altmsa-card"><h2>Browsers</h2>' + shareTable( r.browsers, { head: 'Browser', key: 'sessions', label: 'Sessions', name: techRows(), limit: 10, empty: 'Shown after the next refresh from Google.', cols: techCols } ) + '</section>' +
				'<section class="altmsa-card"><h2>Operating systems</h2>' + shareTable( r.os, { head: 'System', key: 'sessions', label: 'Sessions', name: techRows(), limit: 10, empty: 'Shown after the next refresh from Google.', cols: techCols } ) + '</section>' +
			'</div>';
	}

	/* ---- When visitors come ------------------------------------------ */
	function tabTiming( r ) {
		if ( ! hasHours( r ) ) {
			return sectionHead( 'When visitors come', '' ) + '<div class="altmsa-card altmsa-empty"><h2>No timing data yet</h2><p>This view appears after the next refresh from Google.</p></div>';
		}
		var f = timingFacts( r.hours );
		return sectionHead( 'When visitors come', 'Sessions by day of the week and hour of the day, in the property’s time zone. Plan posts, emails and ads around the busy times.' ) +
			timingCards( f ) +
			'<section class="altmsa-card"><h2>Week at a glance</h2>' + heatmap( r.hours, false ) + '</section>' +
			'<div class="altmsa-grid-2">' +
				'<section class="altmsa-card"><h2>By day of week</h2>' + columnBars( f.byDay.map( function ( x ) {
					return { name: DAYS[ x.d ].slice( 0, 3 ), full: DAYS[ x.d ], value: x.v };
				} ), 'sessions' ) + '</section>' +
				'<section class="altmsa-card"><h2>By hour of day</h2>' + columnBars( f.byHour.map( function ( x ) {
					return { name: x.h % 3 === 0 ? hourLabel( x.h ) : '', full: hourLabel( x.h, true ) + '–' + hourLabel( ( x.h + 1 ) % 24, true ), value: x.v };
				} ), 'sessions' ) + '</section>' +
			'</div>';
	}

	/* ---- Search ------------------------------------------------------ */
	function searchUnavailable( r ) {
		var st = r.search ? r.search.status : 'no-scope';
		if ( st === 'no-scope' ) {
			return '<div class="altmsa-card altmsa-empty"><h2>Add Google Search Console</h2><p>See the searches people use to find this site, clicks, impressions and Google ranking, the same data Site Kit shows, for every site.</p>' +
				( cfg.canManage && cfg.connectUrl ? '<a class="altmsa-google-btn" href="' + esc( cfg.connectUrl ) + '">Sign in with Google again to add Search Console</a><p class="altmsa-muted">Tick “View Search Console data” on Google’s screen.</p>' : '<p class="altmsa-muted">Ask an administrator to reconnect Google with Search Console.</p>' ) + '</div>';
		}
		if ( st === 'not-mapped' ) {
			return '<div class="altmsa-card altmsa-empty"><h2>No Search Console property found for this site</h2><p>The connected Google account has no Search Console property matching ' + esc( current && current.site.url || 'this website' ) + '.</p>' +
				( cfg.canManage ? '<a class="button button-primary" href="' + esc( cfg.sitesUrl ) + '">Choose one on the Sites screen</a> ' : '' ) +
				'<a class="button" href="https://search.google.com/search-console/welcome" target="_blank" rel="noopener">Add the site to Search Console</a></div>';
		}
		return errorCard( r.search.message || 'Search Console data could not be loaded.' );
	}

	function tabSearch( r ) {
		if ( ! searchOk( r ) ) {
			return searchUnavailable( r );
		}
		var c = r.search.totals.current;
		var p = r.search.totals.previous;
		var posDelta = '';
		if ( c.position && p.position ) {
			var d = p.position - c.position; // Positive = moved up (better).
			posDelta = '<span class="altmsa-delta ' + ( Math.abs( d ) < 0.1 ? 'is-flat' : d > 0 ? 'is-good' : 'is-bad' ) + '"><span aria-hidden="true">' + ( d > 0 ? '▲' : d < 0 ? '▼' : '→' ) + '</span> ' + Math.abs( d ).toFixed( 1 ) + ( d >= 0 ? ' higher' : ' lower' ) + '</span>';
		}
		return '<div class="altmsa-tiles">' +
				tile( 'Clicks', num( c.clicks ), delta( c.clicks, p.clicks ) ) +
				tile( 'Impressions', num( c.impressions ), delta( c.impressions, p.impressions ) ) +
				tile( 'Click-through rate', nfPct.format( c.ctr ), delta( c.ctr, p.ctr, { points: true } ) ) +
				tile( 'Average position', c.position ? c.position.toFixed( 1 ) : '—', posDelta ) +
			'</div>' +
			'<section class="altmsa-card"><div class="altmsa-card-head"><h2>Google search over time</h2>' +
				metricSwitch( 'gsc', [ [ 'clicks', 'Clicks' ], [ 'impressions', 'Impressions' ] ], state.searchMetric ) + '</div>' +
				legendFor( r ) + '<div class="altmsa-chart" id="altmsa-search-line"></div>' +
				'<p class="altmsa-muted altmsa-small">Search Console data is usually 2–3 days behind. Source: <a href="' + esc( gscLink( r ) ) + '" target="_blank" rel="noopener">' + esc( r.search.property ) + '</a></p></section>' +
			'<section class="altmsa-card"><h2>Search queries</h2>' + queriesHtml( r, 25 ) + '</section>' +
			'<div class="altmsa-grid-2">' +
				'<section class="altmsa-card"><h2>Pages in Google search</h2>' + searchPagesHtml( r ) + '</section>' +
				'<section class="altmsa-card"><h2>Search clicks by device</h2>' + searchDevicesHtml( r ) + '</section>' +
			'</div>';
	}

	function posChange( cur, prev ) {
		if ( ! cur || ! prev ) {
			return '<span class="altmsa-delta is-flat">new</span>';
		}
		var d = prev - cur;
		if ( Math.abs( d ) < 0.5 ) {
			return '<span class="altmsa-delta is-flat">→</span>';
		}
		return '<span class="altmsa-delta ' + ( d > 0 ? 'is-good' : 'is-bad' ) + '"><span aria-hidden="true">' + ( d > 0 ? '▲' : '▼' ) + '</span> ' + Math.abs( d ).toFixed( 1 ) + '</span>';
	}

	function queriesHtml( r, limit ) {
		var rows = ( r.search.queries || [] ).slice( 0, limit );
		if ( ! rows.length ) {
			return '<p class="altmsa-muted">No search queries yet for this period.</p>';
		}
		return '<div class="altmsa-table-wrap"><table class="altmsa-table"><thead><tr><th scope="col">Query</th><th scope="col" class="altmsa-num">Clicks</th><th scope="col">Change</th><th scope="col" class="altmsa-num">Impressions</th><th scope="col" class="altmsa-num">CTR</th><th scope="col" class="altmsa-num">Position</th><th scope="col">Moved</th></tr></thead><tbody>' +
			rows.map( function ( q ) {
				var near = q.cur.position >= 8 && q.cur.position <= 20 && q.cur.impressions >= 50;
				return '<tr><td class="altmsa-col-path">' + esc( q.name ) + ( near ? ' <span class="altmsa-pill is-info" title="Ranks just below page 1: a small improvement could bring many more clicks">Near page 1</span>' : '' ) + '</td>' +
					'<td class="altmsa-num">' + num( q.cur.clicks ) + '</td><td>' + ( q.prev.clicks >= 5 ? delta( q.cur.clicks, q.prev.clicks ) : '' ) + '</td>' +
					'<td class="altmsa-num">' + num( q.cur.impressions ) + '</td><td class="altmsa-num">' + nfPct.format( q.cur.ctr ) + '</td>' +
					'<td class="altmsa-num">' + ( q.cur.position ? q.cur.position.toFixed( 1 ) : '—' ) + '</td><td>' + posChange( q.cur.position, q.prev.position ) + '</td></tr>';
			} ).join( '' ) + '</tbody></table></div>';
	}

	function searchPagesHtml( r ) {
		var rows = ( r.search.pages || [] ).slice( 0, 15 );
		if ( ! rows.length ) {
			return '<p class="altmsa-muted">No pages with search traffic yet.</p>';
		}
		return '<div class="altmsa-table-wrap"><table class="altmsa-table"><thead><tr><th scope="col">Page</th><th scope="col" class="altmsa-num">Clicks</th><th scope="col" class="altmsa-num">Impr.</th><th scope="col" class="altmsa-num">CTR</th><th scope="col" class="altmsa-num">Pos.</th></tr></thead><tbody>' +
			rows.map( function ( pg ) {
				var path = pg.name.replace( /^https?:\/\/[^/]+/, '' ) || '/';
				var low = pg.cur.impressions >= 200 && pg.cur.position && pg.cur.position <= 10 && pg.cur.ctr < 0.02;
				return '<tr><td class="altmsa-col-path"><a href="' + esc( pg.name ) + '" target="_blank" rel="noopener">' + esc( path ) + '</a>' + ( low ? ' <span class="altmsa-pill is-warning" title="Seen often in Google but rarely clicked: improve the title and description">Low CTR</span>' : '' ) + '</td>' +
					'<td class="altmsa-num">' + num( pg.cur.clicks ) + '</td><td class="altmsa-num">' + num( pg.cur.impressions ) + '</td><td class="altmsa-num">' + nfPct.format( pg.cur.ctr ) + '</td><td class="altmsa-num">' + ( pg.cur.position ? pg.cur.position.toFixed( 1 ) : '—' ) + '</td></tr>';
			} ).join( '' ) + '</tbody></table></div>';
	}

	function searchDevicesHtml( r ) {
		var rows = ( r.search.devices || [] ).filter( function ( d ) {
			return d.cur.clicks > 0;
		} );
		var total = rows.reduce( function ( a, d ) {
			return a + d.cur.clicks;
		}, 0 );
		if ( ! total ) {
			return '<p class="altmsa-muted">No device data.</p>';
		}
		return segBar( rows.map( function ( d ) {
			return { name: d.name.charAt( 0 ) + d.name.slice( 1 ).toLowerCase(), value: d.cur.clicks };
		} ), 'clicks' );
	}

	/* ---- Content ----------------------------------------------------- */
	function pagesHtml( r, limit ) {
		var rows = ( r.pages || [] ).slice( 0, limit );
		var base = r.site.url ? r.site.url.replace( /\/$/, '' ) : '';
		if ( ! rows.length ) {
			return '<p class="altmsa-muted">No page data.</p>';
		}
		return '<div class="altmsa-table-wrap"><table class="altmsa-table"><thead><tr><th scope="col">Page</th><th scope="col" class="altmsa-num">Views</th><th scope="col">Change</th><th scope="col" class="altmsa-num">Visitors</th>' + ( limit > 6 ? '<th scope="col" class="altmsa-num">Engaged</th><th scope="col" class="altmsa-num">Avg. time</th>' : '' ) + '</tr></thead><tbody>' +
			rows.map( function ( pg ) {
				var title = pg.label ? '<span class="altmsa-page-title">' + esc( pg.label ) + '</span>' : '';
				var link = base && pg.name.charAt( 0 ) === '/' ? '<a href="' + esc( base + pg.name ) + '" target="_blank" rel="noopener">' + esc( pg.name ) + '</a>' : esc( pg.name );
				return '<tr><td class="altmsa-col-path">' + title + link + '</td><td class="altmsa-num">' + num( pg.cur.views ) + '</td><td>' + ( pg.prev.views >= 10 ? delta( pg.cur.views, pg.prev.views ) : '<span class="altmsa-delta is-flat">new</span>' ) + '</td><td class="altmsa-num">' + num( pg.cur.users ) + '</td>' +
					( limit > 6 ? '<td class="altmsa-num">' + nfPct.format( pg.cur.engagementRate || 0 ) + '</td><td class="altmsa-num">' + duration( pg.cur.averageSessionDuration ) + '</td>' : '' ) + '</tr>';
			} ).join( '' ) + '</tbody></table></div>';
	}

	function tabContent( r ) {
		var landing = r.landing || [];
		var events = r.events || [];
		return sectionHead( 'Pages & events', 'What visitors read, where their visits start, and what they do.' ) +
			'<section class="altmsa-card"><h2>Top content</h2>' + shareTable( r.pages, { head: 'Page', key: 'views', label: 'Views', name: pageName( r ), limit: 20, cols: [
				[ 'Change', function ( x ) {
					return changeCell( x, 'views' );
				}, false ],
				[ 'Visitors', function ( x ) {
					return num( x.cur.users || 0 );
				} ],
				[ 'Engaged', function ( x ) {
					return nfPct.format( x.cur.engagementRate || 0 );
				} ],
				[ 'Avg. time', function ( x ) {
					return duration( x.cur.averageSessionDuration );
				} ]
			] } ) + '</section>' +
			'<div class="altmsa-grid-2">' +
				'<section class="altmsa-card"><h2>Landing pages</h2><p class="altmsa-muted altmsa-small">Where visits start: the pages that bring people in.</p>' +
					( landing.length ? '<div class="altmsa-table-wrap"><table class="altmsa-table"><thead><tr><th scope="col">Landing page</th><th scope="col" class="altmsa-num">Sessions</th><th scope="col">Change</th><th scope="col" class="altmsa-num">Engaged</th><th scope="col" class="altmsa-num">Key events</th></tr></thead><tbody>' +
						landing.slice( 0, 12 ).map( function ( x ) {
							return '<tr><td class="altmsa-col-path">' + esc( x.name ) + '</td><td class="altmsa-num">' + num( x.cur.sessions ) + '</td><td>' + ( x.prev.sessions >= 10 ? delta( x.cur.sessions, x.prev.sessions ) : '' ) + '</td><td class="altmsa-num">' + nfPct.format( x.cur.engagementRate || 0 ) + '</td><td class="altmsa-num">' + num( x.cur.keyEvents || 0 ) + '</td></tr>';
						} ).join( '' ) + '</tbody></table></div>' : '<p class="altmsa-muted">No landing page data.</p>' ) +
				'</section>' +
				'<section class="altmsa-card"><h2>Events</h2><p class="altmsa-muted altmsa-small">Actions visitors take. <span class="altmsa-pill is-good">Key event</span> marks the ones counted as conversions.</p>' +
					( events.length ? '<div class="altmsa-table-wrap"><table class="altmsa-table"><thead><tr><th scope="col">Event</th><th scope="col" class="altmsa-num">Count</th><th scope="col">Change</th></tr></thead><tbody>' +
						events.slice( 0, 15 ).map( function ( x ) {
							return '<tr><td class="altmsa-col-path"><code>' + esc( x.name ) + '</code>' + ( x.cur.keyEvents > 0 ? ' <span class="altmsa-pill is-good">Key event</span>' : '' ) + '</td><td class="altmsa-num">' + num( x.cur.eventCount ) + '</td><td>' + ( x.prev.eventCount >= 10 ? delta( x.cur.eventCount, x.prev.eventCount ) : '' ) + '</td></tr>';
						} ).join( '' ) + '</tbody></table></div>' +
						( events.every( function ( x ) {
							return ! x.cur.keyEvents;
						} ) ? '<p class="altmsa-warn-inline"><span class="dashicons dashicons-flag" aria-hidden="true"></span> No key events: mark your form submission, call or purchase event as a key event in Google Analytics (Admin → Events) to measure conversions.</p>' : '' ) : '<p class="altmsa-muted">No event data.</p>' ) +
				'</section>' +
			'</div>';
	}

	/* ---- Audience ---------------------------------------------------- */
	function segBar( items, unit ) {
		var total = items.reduce( function ( a, d ) {
			return a + d.value;
		}, 0 );
		if ( ! total ) {
			return '<p class="altmsa-muted">No data.</p>';
		}
		var bar = '<div class="altmsa-segbar" role="img" aria-label="' + esc( items.map( function ( d ) {
			return d.name + ' ' + Math.round( d.value / total * 100 ) + '%';
		} ).join( ', ' ) ) + '">' + items.map( function ( d, i ) {
			return '<span class="altmsa-seg-part s' + ( i + 1 ) + '" style="flex-grow:' + d.value + '" title="' + esc( d.name ) + ': ' + nf.format( d.value ) + ' ' + unit + '"></span>';
		} ).join( '' ) + '</div>';
		return bar + '<table class="altmsa-table altmsa-compact"><tbody>' + items.map( function ( d, i ) {
			return '<tr><td><span class="altmsa-key s' + ( i + 1 ) + '"></span>' + esc( d.name ) + '</td><td class="altmsa-num">' + Math.round( d.value / total * 100 ) + '%</td><td class="altmsa-num">' + num( d.value ) + ' ' + esc( unit ) + '</td>' + ( d.extra ? '<td class="altmsa-num">' + d.extra + '</td>' : '' ) + '</tr>';
		} ).join( '' ) + '</tbody></table>';
	}

	function barsHtml( rows, key, unit, limit ) {
		rows = ( rows || [] ).slice( 0, limit || 8 );
		var max = Math.max.apply( null, rows.map( function ( x ) {
			return x.cur[ key ];
		} ).concat( [ 1 ] ) );
		return rows.length ? '<ul class="altmsa-bars altmsa-bars-thin">' + rows.map( function ( x ) {
			return '<li title="' + esc( x.name ) + ': ' + nf.format( x.cur[ key ] ) + ' ' + unit + '"><span class="altmsa-bar-label">' + esc( x.name ) + '</span>' +
				'<span class="altmsa-bar-track"><span class="altmsa-bar" style="width:' + Math.max( 0.5, x.cur[ key ] / max * 100 ).toFixed( 1 ) + '%"></span></span>' +
				'<span class="altmsa-bar-value">' + num( x.cur[ key ] ) + '</span></li>';
		} ).join( '' ) + '</ul>' : '<p class="altmsa-muted">No data.</p>';
	}

	function channelsHtml( r ) {
		var rows = r.channels || [];
		var max = Math.max.apply( null, rows.map( function ( x ) {
			return x.cur.sessions;
		} ).concat( [ 1 ] ) );
		return rows.length ? '<ul class="altmsa-bars">' + rows.map( function ( ch ) {
			var w = Math.max( 0.5, ch.cur.sessions / max * 100 );
			return '<li title="' + esc( ch.name ) + ': ' + nf.format( ch.cur.sessions ) + ' sessions (was ' + nf.format( ch.prev.sessions ) + '), ' + nfPct.format( ch.cur.engagementRate || 0 ) + ' engaged">' +
				'<span class="altmsa-bar-label">' + esc( ch.name ) + '</span>' +
				'<span class="altmsa-bar-track"><span class="altmsa-bar" style="width:' + w.toFixed( 1 ) + '%"></span></span>' +
				'<span class="altmsa-bar-value">' + num( ch.cur.sessions ) + '</span>' +
				'<span class="altmsa-bar-delta">' + ( ch.prev.sessions >= 10 ? delta( ch.cur.sessions, ch.prev.sessions ) : '' ) + '</span></li>';
		} ).join( '' ) + '</ul>' : '<p class="altmsa-muted">No channel data.</p>';
	}

	function sourcesHtml( r ) {
		var rows = r.sources || [];
		return rows.length ? '<div class="altmsa-table-wrap"><table class="altmsa-table"><thead><tr><th scope="col">Source / medium</th><th scope="col" class="altmsa-num">Sessions</th><th scope="col">Change</th><th scope="col" class="altmsa-num">Engaged</th><th scope="col" class="altmsa-num">Key events</th></tr></thead><tbody>' +
			rows.slice( 0, 12 ).map( function ( x ) {
				var low = x.cur.sessions >= 30 && ( x.cur.engagementRate || 0 ) < 0.1;
				return '<tr' + ( low ? ' class="is-flagged"' : '' ) + '><td class="altmsa-col-path">' + esc( x.name ) + ( low ? ' <span class="altmsa-pill is-warning"><span class="dashicons dashicons-flag" aria-hidden="true"></span>Likely bots</span>' : '' ) + '</td><td class="altmsa-num">' + num( x.cur.sessions ) + '</td><td>' +
					( x.prev.sessions >= 10 ? delta( x.cur.sessions, x.prev.sessions ) : '<span class="altmsa-delta is-flat">new</span>' ) + '</td><td class="altmsa-num">' + nfPct.format( x.cur.engagementRate || 0 ) + '</td><td class="altmsa-num">' + num( x.cur.keyEvents || 0 ) + '</td></tr>';
			} ).join( '' ) + '</tbody></table></div>' : '<p class="altmsa-muted">No source data.</p>';
	}

	/* ---- Speed ------------------------------------------------------- */
	var CWV = {
		LCP: [ 'Largest Contentful Paint', 'How long until the main content shows', function ( v ) {
			return ( v / 1000 ).toFixed( 1 ) + ' s';
		} ],
		INP: [ 'Interaction to Next Paint', 'How fast the page reacts to taps and clicks', function ( v ) {
			return Math.round( v ) + ' ms';
		} ],
		CLS: [ 'Cumulative Layout Shift', 'How much the layout jumps while loading', function ( v ) {
			return v.toFixed( 2 );
		} ],
		FCP: [ 'First Contentful Paint', 'How long until anything appears', function ( v ) {
			return ( v / 1000 ).toFixed( 1 ) + ' s';
		} ],
		TTFB: [ 'Time to First Byte', 'How fast the server starts answering', function ( v ) {
			return ( v / 1000 ).toFixed( 2 ) + ' s';
		} ]
	};

	function tabSpeed( r ) {
		var strategy = state.strategy || 'mobile';
		return '<div class="altmsa-card-head altmsa-speed-head">' +
				metricSwitch( 'psi', [ [ 'mobile', 'Mobile' ], [ 'desktop', 'Desktop' ] ], strategy ) +
				'<span class="altmsa-muted altmsa-small" id="altmsa-speed-meta"></span>' +
				( cfg.canManage ? '<button type="button" class="button" id="altmsa-speed-retest"><span class="dashicons dashicons-update" aria-hidden="true"></span> Test again</button>' : '' ) +
			'</div><div id="altmsa-speed"><div class="altmsa-card altmsa-loading">Testing ' + esc( r.site.url || 'the home page' ) + ' with Google PageSpeed Insights… this can take up to a minute.</div></div>';
	}

	function scoreRing( score ) {
		if ( score === null || score === undefined ) {
			return '<div class="altmsa-ring is-none">—</div>';
		}
		var level = score >= 90 ? 'good' : score >= 50 ? 'warning' : 'critical';
		var C = 2 * Math.PI * 42;
		return '<svg class="altmsa-ring is-' + level + '" width="120" height="120" viewBox="0 0 100 100" role="img" aria-label="Performance score ' + score + ' out of 100">' +
			'<circle cx="50" cy="50" r="42" class="altmsa-ring-track"/>' +
			'<circle cx="50" cy="50" r="42" class="altmsa-ring-fill" stroke-dasharray="' + ( C * score / 100 ).toFixed( 1 ) + ' ' + C.toFixed( 1 ) + '" transform="rotate(-90 50 50)"/>' +
			'<text x="50" y="57" text-anchor="middle" class="altmsa-ring-text">' + score + '</text></svg>';
	}

	function loadSpeed( r, force ) {
		var id = r.site.id;
		var strategy = state.strategy || 'mobile';
		var key = id + '|' + strategy;
		var box = document.getElementById( 'altmsa-speed' );
		if ( ! box ) {
			return;
		}
		if ( speedCache[ key ] && ! force ) {
			box.innerHTML = speedHtml( speedCache[ key ] );
			speedMeta( speedCache[ key ] );
			return;
		}
		var token = state.token;
		var p = { strategy: strategy };
		if ( force ) {
			p.force = 1;
		}
		api( 'speed/' + id, p ).then( function ( d ) {
			speedCache[ key ] = d;
			if ( token === state.token && state.tab === 'speed' && ( state.strategy || 'mobile' ) === strategy ) {
				document.getElementById( 'altmsa-speed' ).innerHTML = speedHtml( d );
				speedMeta( d );
			}
		} ).catch( function ( e ) {
			var b = document.getElementById( 'altmsa-speed' );
			if ( b && token === state.token ) {
				b.innerHTML = errorCard( e.message );
			}
		} );
	}

	function speedMeta( d ) {
		var m = document.getElementById( 'altmsa-speed-meta' );
		if ( m && d.tested ) {
			m.textContent = 'Tested ' + new Date( d.tested * 1000 ).toLocaleString( locale ) + ' · ' + d.url;
		}
	}

	function speedHtml( d ) {
		var field = d.field || {};
		var fieldKeys = [ 'LCP', 'INP', 'CLS', 'FCP', 'TTFB' ].filter( function ( k ) {
			return field[ k ];
		} );
		var core = [ 'LCP', 'INP', 'CLS' ].filter( function ( k ) {
			return field[ k ];
		} );
		var passed = core.length === 3 && core.every( function ( k ) {
			return field[ k ].category === 'FAST';
		} );
		var catLabel = { FAST: [ 'good', 'Good' ], AVERAGE: [ 'warning', 'Needs improvement' ], SLOW: [ 'critical', 'Poor' ] };
		var fieldHtml = fieldKeys.length ? '<div class="altmsa-cwv">' + fieldKeys.map( function ( k ) {
			var c = catLabel[ field[ k ].category ] || [ 'none', '—' ];
			return '<div class="altmsa-cwv-item is-' + c[ 0 ] + '"><div class="altmsa-cwv-name">' + k + ( [ 'LCP', 'INP', 'CLS' ].indexOf( k ) !== -1 ? ' <span class="altmsa-cwv-core">Core Web Vital</span>' : '' ) + '</div>' +
				'<div class="altmsa-cwv-value">' + esc( CWV[ k ][ 2 ]( field[ k ].value ) ) + '</div>' +
				'<div class="altmsa-cwv-cat"><span class="altmsa-pill is-' + c[ 0 ] + '">' + c[ 1 ] + '</span></div>' +
				'<div class="altmsa-muted altmsa-small">' + esc( CWV[ k ][ 1 ] ) + '</div></div>';
		} ).join( '' ) + '</div>' : '<p class="altmsa-muted">Not enough real-visitor data yet. Google needs a few hundred Chrome visits a month to report Core Web Vitals; the lab test below still applies.</p>';
		var lab = d.lab || {};
		var labHtml = '<table class="altmsa-table altmsa-compact"><tbody>' + [ [ 'FCP', 'First Contentful Paint' ], [ 'LCP', 'Largest Contentful Paint' ], [ 'TBT', 'Total Blocking Time' ], [ 'CLS', 'Cumulative Layout Shift' ], [ 'SI', 'Speed Index' ] ].filter( function ( m ) {
			return lab[ m[ 0 ] ];
		} ).map( function ( m ) {
			var s = lab[ m[ 0 ] ].score;
			var lvl = s === null ? 'none' : s >= 0.9 ? 'good' : s >= 0.5 ? 'warning' : 'critical';
			return '<tr><td><span class="altmsa-dot-status is-' + lvl + '" aria-hidden="true"></span>' + m[ 1 ] + '</td><td class="altmsa-num"><strong>' + esc( lab[ m[ 0 ] ].display ) + '</strong></td></tr>';
		} ).join( '' ) + '</tbody></table>';
		var fixes = ( d.fixes || [] ).length ? '<ol class="altmsa-fixes">' + d.fixes.map( function ( f ) {
			return '<li><span>' + esc( f.title ) + '</span><span class="altmsa-muted">saves ~' + ( f.savings / 1000 ).toFixed( 1 ) + ' s</span></li>';
		} ).join( '' ) + '</ol>' : '<p class="altmsa-muted">No big fixes suggested. Nice.</p>';
		return '<div class="altmsa-grid-main">' +
				'<section class="altmsa-card altmsa-speed-score"><h2>Performance score</h2>' + scoreRing( d.score ) +
					'<p class="altmsa-muted altmsa-small">Google Lighthouse lab test of the home page (' + esc( d.strategy ) + '). 90+ is good, under 50 is poor.</p>' + labHtml + '</section>' +
				'<section class="altmsa-card"><div class="altmsa-card-head"><h2>Real visitors: Core Web Vitals</h2>' +
					( core.length === 3 ? '<span class="altmsa-pill is-' + ( passed ? 'good' : 'critical' ) + '">' + ( passed ? 'Passed' : 'Failed' ) + '</span>' : '' ) + '</div>' +
					'<p class="altmsa-muted altmsa-small">Chrome data from real visits over the last 28 days' + ( d.fieldScope === 'origin' ? ' (whole site)' : ' (this page)' ) + '. Google uses these in search rankings.</p>' + fieldHtml + '</section>' +
			'</div>' +
			'<div class="altmsa-grid-2">' +
				'<section class="altmsa-card"><h2>Biggest fixes</h2>' + fixes + '</section>' +
				'<section class="altmsa-card"><h2>Speed insights</h2>' + ( ( d.insights || [] ).length ? insightList( d.insights, false ) : '<p class="altmsa-muted">No speed problems found.</p>' ) + '</section>' +
			'</div>';
	}

	/* ---- Insights ---------------------------------------------------- */
	function tabInsights( r ) {
		var speed = [];
		[ 'mobile', 'desktop' ].forEach( function ( s ) {
			var d = speedCache[ r.site.id + '|' + s ];
			if ( d && d.insights ) {
				speed = speed.concat( d.insights );
			}
		} );
		var all = r.insights.concat( speed );
		return '<section class="altmsa-card altmsa-insights-card"><div class="altmsa-card-head"><h2>All insights</h2>' + healthPill( r.health ) + '</div>' +
			( all.length ? insightList( all, false ) : '<p class="altmsa-muted">Nothing unusual this period.</p>' ) +
			( speed.length ? '' : '<p class="altmsa-muted altmsa-small">Open the Speed tab to add speed insights.</p>' ) + '</section>';
	}

	function afterTab( r ) {
		if ( state.tab === 'overview' ) {
			charts.push( function () {
				drawLine( r );
			} );
		} else if ( state.tab === 'search' && searchOk( r ) ) {
			charts.push( function () {
				var m = state.searchMetric;
				lineChart( 'altmsa-search-line', r.daily.dates, r.search.daily.current[ m ], r.search.daily.previous[ m ], m === 'clicks' ? 'Clicks' : 'Impressions' );
			} );
		} else if ( state.tab === 'speed' ) {
			loadSpeed( r, false );
		}
		redrawCharts();
	}

	/* ---- Client report (print) --------------------------------------- */
	function printReport() {
		var r = current;
		if ( ! r ) {
			return;
		}
		var holder = document.getElementById( 'altmsa-print' );
		if ( ! holder ) {
			holder = document.createElement( 'div' );
			holder.id = 'altmsa-print';
			document.body.appendChild( holder );
		}
		var speedM = speedCache[ r.site.id + '|mobile' ];
		holder.innerHTML = '<div class="altmsa-wrap altmsa-print-doc">' +
			'<header class="altmsa-print-head"><div><h1>' + esc( r.site.name ) + '</h1><p>' + esc( r.site.url || '' ) + '</p></div>' +
				'<div class="altmsa-print-meta"><strong>Website performance report</strong><br>' + esc( document.getElementById( 'altmsa-period' ).textContent ) + '<br>Prepared ' + new Date().toLocaleDateString( locale, { year: 'numeric', month: 'long', day: 'numeric' } ) + '</div></header>' +
			'<div class="altmsa-tiles">' + siteTiles( r ) + '</div>' +
			'<section class="altmsa-card"><h2>Visitors over time</h2>' + legendFor( r ) + '<div class="altmsa-chart" id="altmsa-print-line"></div></section>' +
			'<section class="altmsa-card"><h2>Insights and recommendations</h2>' + ( r.insights.length ? insightList( r.insights, false ) : '<p>Nothing unusual this period.</p>' ) + '</section>' +
			( searchOk( r ) ? '<section class="altmsa-card"><h2>Top Google searches</h2>' + queriesHtml( r, 10 ) + '</section>' : '' ) +
			'<section class="altmsa-card"><h2>Top pages</h2>' + pagesHtml( r, 10 ) + '</section>' +
			'<section class="altmsa-card"><h2>Traffic channels</h2>' + channelsHtml( r ) + '</section>' +
			( speedM ? '<section class="altmsa-card"><h2>Mobile speed</h2>' + speedHtml( speedM ) + '</section>' : '' ) +
			'</div>';
		lineChart( 'altmsa-print-line', r.daily.dates, r.daily.current.users, r.daily.previous.users, 'Visitors', 680 );
		document.body.classList.add( 'altmsa-printing' );
		var done = function () {
			document.body.classList.remove( 'altmsa-printing' );
			window.removeEventListener( 'afterprint', done );
		};
		window.addEventListener( 'afterprint', done );
		window.print();
	}

	/* ------------------------------------------------------------------
	 * Charts (inline SVG)
	 * ---------------------------------------------------------------- */
	var charts = [];
	var SVGNS = 'http://www.w3.org/2000/svg';

	function redrawCharts() {
		charts.forEach( function ( fn ) {
			fn();
		} );
	}

	function niceMax( v ) {
		if ( v <= 0 ) {
			return 10;
		}
		var p = Math.pow( 10, Math.floor( Math.log10( v ) ) );
		var steps = [ 1, 1.2, 1.5, 2, 2.5, 3, 4, 5, 6, 8, 10 ];
		for ( var i = 0; i < steps.length; i++ ) {
			if ( steps[ i ] * p >= v ) {
				return steps[ i ] * p;
			}
		}
		return 10 * p;
	}

	/** Bucket long ranges into weeks so 365 points do not become noise. */
	function bucket( dates, cur, prev, average ) {
		if ( dates.length <= 92 ) {
			return { dates: dates, cur: cur, prev: prev, unit: 'day' };
		}
		var div = average ? 7 : 1;
		var d = [];
		var c = [];
		var p = [];
		// Whole weeks counted back from the latest day; a leftover partial
		// week at the start is dropped so no bucket looks like a collapse.
		for ( var i = dates.length % 7; i < dates.length; i += 7 ) {
			d.push( dates[ i ] );
			c.push( cur.slice( i, i + 7 ).reduce( function ( a, b ) {
				return a + b;
			}, 0 ) / div );
			p.push( prev.slice( i, i + 7 ).reduce( function ( a, b ) {
				return a + b;
			}, 0 ) / div );
		}
		return { dates: d, cur: c, prev: p, unit: 'week' };
	}

	function drawLine( r ) {
		var m = METRICS[ state.metric ] || METRICS.users;
		lineChart( 'altmsa-line', r.daily.dates, m[ 1 ]( r, 'current' ), m[ 1 ]( r, 'previous' ), m[ 0 ], null, m[ 2 ] );
	}

	/** Line chart: this period (solid) over the comparison period (dashed). */
	function lineChart( boxId, dates, curSeries, prevSeries, metricName, fixedWidth, fmt ) {
		var box = document.getElementById( boxId );
		if ( ! box ) {
			return;
		}
		var isPct = fmt === 'pct';
		var fv = function ( v ) {
			return isPct ? nfPct.format( v || 0 ) : nf.format( Math.round( v || 0 ) );
		};
		var b = bucket( dates, curSeries || [], prevSeries || [], isPct );
		var n = b.dates.length;
		var W = fixedWidth || Math.max( 280, box.clientWidth );
		var H = 260;
		var m = { t: 12, r: 12, b: 28, l: 44 };
		var iw = W - m.l - m.r;
		var ih = H - m.t - m.b;
		var max = isPct ? Math.min( 1, Math.ceil( Math.max.apply( null, b.cur.concat( b.prev ).concat( [ 0.1 ] ) ) * 10 ) / 10 ) : niceMax( Math.max.apply( null, b.cur.concat( b.prev ).concat( [ 1 ] ) ) );
		var x = function ( i ) {
			return m.l + ( n <= 1 ? iw / 2 : i / ( n - 1 ) * iw );
		};
		var y = function ( v ) {
			return m.t + ih - v / max * ih;
		};

		var svg = '<svg width="' + W + '" height="' + H + '" viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="' + esc( metricName ) + ' per ' + b.unit + ', this period compared with the comparison period">';
		for ( var g = 0; g <= 4; g++ ) {
			var gv = max / 4 * g;
			var gy = y( gv );
			svg += '<line class="altmsa-grid" x1="' + m.l + '" x2="' + ( W - m.r ) + '" y1="' + gy + '" y2="' + gy + '"/>';
			svg += '<text class="altmsa-axis" x="' + ( m.l - 8 ) + '" y="' + ( gy + 4 ) + '" text-anchor="end">' + ( isPct ? Math.round( gv * 100 ) + '%' : nfShort.format( gv ) ) + '</text>';
		}
		var ticks = Math.min( n, Math.max( 2, Math.floor( iw / 90 ) ) );
		for ( var t = 0; t < ticks; t++ ) {
			var ti = Math.round( t / Math.max( 1, ticks - 1 ) * ( n - 1 ) );
			svg += '<text class="altmsa-axis" x="' + x( ti ) + '" y="' + ( H - 8 ) + '" text-anchor="' + ( t === 0 ? 'start' : t === ticks - 1 ? 'end' : 'middle' ) + '">' + esc( fmtDate( b.dates[ ti ] ) ) + '</text>';
		}
		var path = function ( arr ) {
			return arr.map( function ( v, i ) {
				return ( i ? 'L' : 'M' ) + x( i ).toFixed( 1 ) + ',' + y( v ).toFixed( 1 );
			} ).join( '' );
		};
		var area = path( b.cur ) + 'L' + x( n - 1 ).toFixed( 1 ) + ',' + y( 0 ) + 'L' + x( 0 ).toFixed( 1 ) + ',' + y( 0 ) + 'Z';
		svg += '<path class="altmsa-area" d="' + area + '"/>';
		svg += '<path class="altmsa-line-prev" d="' + path( b.prev ) + '"/>';
		svg += '<path class="altmsa-line-cur" d="' + path( b.cur ) + '"/>';
		svg += '<line class="altmsa-cross altmsa-cross-el" y1="' + m.t + '" y2="' + ( m.t + ih ) + '" x1="0" x2="0" visibility="hidden"/>';
		svg += '<circle class="altmsa-dot altmsa-dot-el" r="4.5" cx="0" cy="0" visibility="hidden"/>';
		svg += '<rect class="altmsa-hit" x="' + m.l + '" y="' + m.t + '" width="' + iw + '" height="' + ih + '"/>';
		svg += '</svg><div class="altmsa-tip" hidden></div>';
		box.innerHTML = svg;

		var hit = box.querySelector( '.altmsa-hit' );
		var cross = box.querySelector( '.altmsa-cross-el' );
		var dot = box.querySelector( '.altmsa-dot-el' );
		var tip = box.querySelector( '.altmsa-tip' );
		function move( ev ) {
			var rect = box.querySelector( 'svg' ).getBoundingClientRect();
			var px = ( ev.touches ? ev.touches[ 0 ].clientX : ev.clientX ) - rect.left;
			var i = Math.round( ( px - m.l ) / iw * ( n - 1 ) );
			i = Math.max( 0, Math.min( n - 1, i ) );
			var cx = x( i );
			cross.setAttribute( 'x1', cx );
			cross.setAttribute( 'x2', cx );
			cross.setAttribute( 'visibility', 'visible' );
			dot.setAttribute( 'cx', cx );
			dot.setAttribute( 'cy', y( b.cur[ i ] ) );
			dot.setAttribute( 'visibility', 'visible' );
			tip.hidden = false;
			tip.innerHTML = '<strong>' + esc( ( b.unit === 'week' ? 'Week of ' : '' ) + fmtDate( b.dates[ i ], { weekday: 'short', month: 'short', day: 'numeric' } ) ) + '</strong>' +
				'<span><span class="altmsa-key altmsa-key-cur"></span>' + esc( metricName ) + ': ' + fv( b.cur[ i ] ) + '</span>' +
				'<span><span class="altmsa-key altmsa-key-prev"></span>Comparison: ' + fv( b.prev[ i ] ) + '</span>';
			var left = cx + 12;
			if ( left + tip.offsetWidth > W ) {
				left = cx - tip.offsetWidth - 12;
			}
			tip.style.left = left + 'px';
			tip.style.top = m.t + 'px';
		}
		function leave() {
			cross.setAttribute( 'visibility', 'hidden' );
			dot.setAttribute( 'visibility', 'hidden' );
			tip.hidden = true;
		}
		hit.addEventListener( 'mousemove', move );
		hit.addEventListener( 'touchmove', move, { passive: true } );
		hit.addEventListener( 'mouseleave', leave );
	}

	function sparkline( values, dates ) {
		values = values || [];
		var W = 96;
		var H = 28;
		var n = values.length;
		if ( n < 2 ) {
			return '';
		}
		var vals = n > 92 ? bucket( dates, values, values ).cur : values;
		n = vals.length;
		var max = Math.max.apply( null, vals.concat( [ 1 ] ) );
		var pts = vals.map( function ( v, i ) {
			return ( i / ( n - 1 ) * ( W - 4 ) + 2 ).toFixed( 1 ) + ',' + ( H - 3 - v / max * ( H - 6 ) ).toFixed( 1 );
		} );
		var last = pts[ pts.length - 1 ].split( ',' );
		return '<svg class="altmsa-spark" width="' + W + '" height="' + H + '" viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="Daily visitors trend"><polyline points="' + pts.join( ' ' ) + '"/><circle cx="' + last[ 0 ] + '" cy="' + last[ 1 ] + '" r="2.5"/></svg>';
	}

	/* ------------------------------------------------------------------
	 * Interactions
	 * ---------------------------------------------------------------- */
	app.addEventListener( 'click', function ( ev ) {
		var t = ev.target.closest( 'button, a' );
		if ( ! t || ! app.contains( t ) ) {
			return;
		}
		if ( t.hasAttribute( 'data-open' ) ) {
			state.site = t.getAttribute( 'data-open' );
			current = null;
			route();
			window.scrollTo( { top: 0, behavior: 'smooth' } );
			return;
		}
		if ( t.hasAttribute( 'data-sort' ) ) {
			var key = t.getAttribute( 'data-sort' );
			state.sort = { key: key, dir: state.sort.key === key ? -state.sort.dir : ( key === 'name' || key === 'health' ? 1 : -1 ) };
			drawOverviewTable();
			return;
		}
		if ( t.hasAttribute( 'data-kpi' ) && current ) {
			state.metric = t.getAttribute( 'data-kpi' );
			app.querySelectorAll( '[data-kpi]' ).forEach( function ( b ) {
				var on = b === t;
				b.classList.toggle( 'is-active', on );
				b.setAttribute( 'aria-pressed', String( on ) );
			} );
			var th = document.getElementById( 'altmsa-trend-h' );
			if ( th ) {
				th.textContent = METRICS[ state.metric ][ 0 ] + ' over time';
			}
			redrawCharts();
			return;
		}
		if ( t.hasAttribute( 'data-metric' ) ) {
			var group = t.getAttribute( 'data-group' ) || 'ga';
			var value = t.getAttribute( 'data-metric' );
			if ( ( group === 'geo' || group === 'geom' ) && current ) {
				if ( group === 'geo' ) {
					state.geo = value;
				} else {
					state.geoMetric = value;
				}
				drawTab( current );
				return;
			}
			app.querySelectorAll( '[data-group="' + group + '"]' ).forEach( function ( b ) {
				b.setAttribute( 'aria-checked', String( b === t ) );
			} );
			if ( group === 'psi' ) {
				state.strategy = value;
				var sb = document.getElementById( 'altmsa-speed' );
				if ( sb && ! speedCache[ current.site.id + '|' + value ] ) {
					sb.innerHTML = '<div class="altmsa-card altmsa-loading">Testing with Google PageSpeed Insights… this can take up to a minute.</div>';
				}
				loadSpeed( current, false );
			} else {
				if ( group === 'gsc' ) {
					state.searchMetric = value;
				} else {
					state.metric = value;
				}
				redrawCharts();
			}
			return;
		}
		if ( t.hasAttribute( 'data-tab' ) && current ) {
			state.tab = t.getAttribute( 'data-tab' );
			var body = document.getElementById( 'altmsa-site-body' );
			if ( body && body.getBoundingClientRect().top < 0 ) {
				body.scrollIntoView( { behavior: 'smooth' } );
			}
			writeHash();
			app.querySelectorAll( '[role=tab]' ).forEach( function ( b ) {
				b.setAttribute( 'aria-selected', String( b.getAttribute( 'data-tab' ) === state.tab ) );
			} );
			drawTab( current );
			return;
		}
		if ( t.id === 'altmsa-print-btn' ) {
			printReport();
			return;
		}
		if ( t.id === 'altmsa-speed-retest' && current ) {
			document.getElementById( 'altmsa-speed' ).innerHTML = '<div class="altmsa-card altmsa-loading">Testing again… this can take up to a minute.</div>';
			loadSpeed( current, true );
			return;
		}
		if ( t.hasAttribute( 'data-pin' ) || t.hasAttribute( 'data-hide' ) ) {
			var isPin = t.hasAttribute( 'data-pin' );
			var s = findSite( t.getAttribute( isPin ? 'data-pin' : 'data-hide' ) );
			if ( isPin ) {
				s.pinned = ! s.pinned;
			} else {
				s.hidden = ! s.hidden;
			}
			savePrefs();
			fillSelectors();
			if ( ! isPin && ! state.showHidden ) {
				route();
			} else {
				drawOverviewTable();
			}
		}
	} );

	function hideTip() {
		if ( ftip ) {
			ftip.hidden = true;
		}
		tipFor = null;
	}
	var ftip = document.createElement( 'div' );
	ftip.className = 'altmsa-ftip';
	ftip.hidden = true;
	document.body.appendChild( ftip );
	var tipFor = null;
	app.addEventListener( 'mousemove', function ( ev ) {
		var t = ev.target.closest ? ev.target.closest( '[data-tip]' ) : null;
		if ( ! t || ! app.contains( t ) ) {
			if ( tipFor ) {
				tipFor.classList.remove( 'is-hover' );
				tipFor = null;
			}
			ftip.hidden = true;
			return;
		}
		if ( t !== tipFor ) {
			if ( tipFor ) {
				tipFor.classList.remove( 'is-hover' );
			}
			tipFor = t;
			t.classList.add( 'is-hover' );
			var parts = t.getAttribute( 'data-tip' ).split( '|' );
			ftip.innerHTML = '<strong>' + esc( parts[ 0 ] ) + '</strong>' + parts.slice( 1 ).map( function ( x ) {
				return '<span>' + esc( x ) + '</span>';
			} ).join( '' );
			ftip.hidden = false;
		}
		var x = ev.clientX + 14;
		var y = ev.clientY + 14;
		if ( x + ftip.offsetWidth > window.innerWidth - 8 ) {
			x = ev.clientX - ftip.offsetWidth - 14;
		}
		if ( y + ftip.offsetHeight > window.innerHeight - 8 ) {
			y = ev.clientY - ftip.offsetHeight - 14;
		}
		ftip.style.left = x + 'px';
		ftip.style.top = y + 'px';
	} );
	app.addEventListener( 'mouseleave', function () {
		ftip.hidden = true;
		if ( tipFor ) {
			tipFor.classList.remove( 'is-hover' );
			tipFor = null;
		}
	} );

	function savePrefs() {
		api( 'prefs', null, {
			method: 'POST',
			body: {
				pinned: state.sites.filter( function ( s ) {
					return s.pinned;
				} ).map( function ( s ) {
					return s.id;
				} ),
				hidden: state.sites.filter( function ( s ) {
					return s.hidden;
				} ).map( function ( s ) {
					return s.id;
				} )
			}
		} ).catch( function () {} );
	}

	/* ------------------------------------------------------------------
	 * CSV export of whatever is on screen
	 * ---------------------------------------------------------------- */
	function csvCell( v ) {
		v = v == null ? '' : String( v );
		if ( /^[=+\-@]/.test( v ) ) {
			v = "'" + v; // Neutralise spreadsheet formulas.
		}
		return /[",\n]/.test( v ) ? '"' + v.replace( /"/g, '""' ) + '"' : v;
	}

	function exportCsv() {
		var lines = [];
		var name;
		if ( state.site && current ) {
			var c = current.totals.current;
			var p = current.totals.previous;
			name = current.site.name;
			lines.push( [ 'Metric', 'This period', 'Comparison', 'Change %' ] );
			[ [ 'Visitors', 'users' ], [ 'New visitors', 'newUsers' ], [ 'Sessions', 'sessions' ], [ 'Page views', 'views' ], [ 'Engagement rate', 'engagementRate' ], [ 'Avg session seconds', 'avgDuration' ], [ 'Key events', 'keyEvents' ], [ 'Revenue', 'revenue' ] ].forEach( function ( m ) {
				var ch = pct( c[ m[ 1 ] ], p[ m[ 1 ] ] );
				lines.push( [ m[ 0 ], c[ m[ 1 ] ], p[ m[ 1 ] ], ch === null ? '' : ch.toFixed( 1 ) ] );
			} );
			lines.push( [] );
			lines.push( [ 'Date', 'Visitors', 'Sessions', 'Page views', 'Key events' ] );
			current.daily.dates.forEach( function ( d, i ) {
				var s = current.daily.current;
				lines.push( [ d, s.users[ i ], s.sessions[ i ], s.views[ i ], s.keyEvents[ i ] ] );
			} );
			lines.push( [] );
			lines.push( [ 'Insight level', 'Insight', 'Detail', 'What to do' ] );
			current.insights.forEach( function ( ins ) {
				lines.push( [ ins.level, ins.title, ins.detail, ins.action ] );
			} );
		} else {
			name = 'all-sites';
			lines.push( [ 'Site', 'URL', 'Group', 'Visitors', 'Visitors change %', 'Sessions', 'Engagement rate', 'Key events', 'Revenue', 'Health', 'Top insight' ] );
			overviewRows().forEach( function ( row ) {
				var r = row.report;
				if ( ! r ) {
					lines.push( [ row.site.name, row.site.url, row.site.group, row.error || 'not loaded' ] );
					return;
				}
				var c2 = r.totals.current;
				lines.push( [ row.site.name, row.site.url, row.site.group, c2.users, row.usersPct === null ? '' : row.usersPct.toFixed( 1 ), c2.sessions, ( c2.engagementRate * 100 ).toFixed( 1 ) + '%', c2.keyEvents, c2.revenue, r.health.score === null ? '' : r.health.score, r.insights[ 0 ] ? r.insights[ 0 ].title : '' ] );
			} );
		}
		var csv = lines.map( function ( l ) {
			return l.map( csvCell ).join( ',' );
		} ).join( '\n' );
		var blob = new Blob( [ '﻿' + csv ], { type: 'text/csv;charset=utf-8' } );
		var a = document.createElement( 'a' );
		a.href = URL.createObjectURL( blob );
		a.download = 'analytics-' + name.toLowerCase().replace( /[^a-z0-9]+/g, '-' ) + '-' + state.days + 'd.csv';
		document.body.appendChild( a );
		a.click();
		setTimeout( function () {
			URL.revokeObjectURL( a.href );
			a.remove();
		}, 500 );
	}

	function debounce( fn, ms ) {
		var t;
		return function () {
			clearTimeout( t );
			t = setTimeout( fn, ms );
		};
	}

	boot();
}() );
