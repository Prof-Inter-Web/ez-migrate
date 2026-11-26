/* EZ Migrate admin screen. Plain JavaScript, no build step. */
( function () {
	'use strict';

	var E = window.EzMigrate;
	var $ = function ( sel, ctx ) { return ( ctx || document ).querySelector( sel ); };
	var $$ = function ( sel, ctx ) { return Array.prototype.slice.call( ( ctx || document ).querySelectorAll( sel ) ); };

	var I18N = E.i18n || {};
	/* Translate a string (translations come from PHP / gettext). */
	function __( text ) { return I18N[ text ] || text; }
	/* Replace %s, %d or %1$s placeholders. */
	function sprintf( format ) {
		var args = Array.prototype.slice.call( arguments, 1 ), i = 0;
		return String( format ).replace( /%(?:(\d+)\$)?[sd]/g, function ( m, n ) { return String( n ? args[ n - 1 ] : args[ i++ ] ); } );
	}

	var LABELS = { push: __( 'Push' ), pull: __( 'Pull' ), 'export': __( 'Export database' ), 'import': __( 'Import database' ), find_replace: __( 'Find & Replace' ), backup: __( 'Back up database' ) };
	var BUTTONS = { push: __( 'Push' ), pull: __( 'Pull' ), 'export': __( 'Export' ), 'import': __( 'Import' ), find_replace: __( 'Find & Replace' ), backup: __( 'Back up' ) };

	var state = {
		intent: null,
		connected: null,     // result of "connect" (push / pull)
		source: null,        // { prefix, tables, roots, post_types }
		upload: null,        // uploaded import file name
		uploadPairs: [],
		standard: [],        // automatic find & replace pairs
		profileId: '',
		profileName: '',
		pending: null,       // profile config waiting for the source lists
		autoStart: false,
		migration: null,
		paused: false,
		cancelled: false
	};

	/* Helpers ------------------------------------------------------------- */

	function post( action, data, file ) {
		var body = new FormData();
		body.append( 'action', 'ez_migrate_' + action );
		body.append( 'nonce', E.nonce );
		Object.keys( data || {} ).forEach( function ( k ) { body.append( k, data[ k ] ); } );
		if ( file ) { body.append( 'chunk', file, 'chunk' ); }
		return fetch( E.ajax, { method: 'POST', body: body, credentials: 'same-origin' } ).then( function ( res ) {
			return res.text().then( function ( text ) {
				var json;
				try { json = JSON.parse( text ); } catch ( e ) {
					throw new Error( sprintf( __( 'Unexpected server response (HTTP %s):' ), res.status ) + ' ' + text.replace( /<[^>]+>/g, ' ' ).slice( 0, 300 ) );
				}
				if ( ! json.success ) { throw new Error( json.data && json.data.message ? json.data.message : __( 'Request failed.' ) ); }
				return json.data;
			} );
		} );
	}
	function status( el, text, kind ) { el.textContent = text || ''; el.className = 'ezm-status' + ( kind ? ' is-' + kind : '' ); }
	function esc( s ) { var d = document.createElement( 'div' ); d.textContent = s == null ? '' : String( s ); return d.innerHTML; }
	var LOCALE = document.documentElement.lang || undefined;
	function num( n, decimals ) {
		try { return Number( n ).toLocaleString( LOCALE, { maximumFractionDigits: decimals || 0, minimumFractionDigits: decimals || 0 } ); } catch ( e ) { return String( n ); }
	}
	function size( bytes ) {
		var u = [ __( 'B' ), __( 'KB' ), __( 'MB' ), __( 'GB' ) ], i = 0;
		bytes = bytes || 0;
		while ( bytes >= 1024 && i < u.length - 1 ) { bytes /= 1024; i++; }
		return num( bytes, i ? 1 : 0 ) + '\u00a0' + u[ i ];
	}
	function host( url ) { try { return new URL( url ).host; } catch ( e ) { return url; } }
	function duration( s ) { return s < 60 ? sprintf( __( '%s s' ), s ) : sprintf( __( '%1$s min %2$s s' ), Math.floor( s / 60 ), s % 60 ); }
	function checkedValues( box ) { return $$( 'input[type=checkbox]:checked', box ).map( function ( i ) { return i.value; } ); }
	function radio( name ) { var el = $( 'input[name=' + name + ']:checked' ); return el ? el.value : null; }
	function setRadio( name, value ) { var el = $( 'input[name=' + name + '][value="' + value + '"]' ); if ( el ) { el.checked = true; } }
	function isOn( name ) { var el = $( '[name=' + name + ']' ); return !! ( el && el.checked ); }
	function setOn( name, on ) { var el = $( '[name=' + name + ']' ); if ( el ) { el.checked = !! on; } }
	function twoClick( btn, label, fn ) {
		if ( btn.dataset.armed !== '1' ) {
			btn.dataset.armed = '1';
			btn.dataset.text = btn.textContent;
			btn.textContent = label;
			setTimeout( function () { if ( btn.dataset.armed === '1' ) { btn.dataset.armed = ''; btn.textContent = btn.dataset.text; } }, 4000 );
			return;
		}
		btn.dataset.armed = '';
		fn();
	}

	/* Tabs ------------------------------------------------------------------ */

	function showTab( name ) {
		$$( '.ezm-tab' ).forEach( function ( a ) { a.classList.toggle( 'is-active', a.dataset.tab === name ); } );
		$$( '.ezm-page' ).forEach( function ( s ) { s.hidden = s.id !== 'ezm-page-' + name; } );
		if ( name === 'backups' ) { loadFiles(); }
		if ( name === 'profiles' ) { renderProfiles(); }
		if ( location.hash !== '#' + name ) { history.replaceState( null, '', '#' + name ); }
	}
	$$( '.ezm-tab' ).forEach( function ( a ) { a.addEventListener( 'click', function ( e ) { e.preventDefault(); showTab( a.dataset.tab ); } ); } );
	$$( '[data-goto]' ).forEach( function ( b ) { b.addEventListener( 'click', function () { resetForm(); showTab( b.dataset.goto ); } ); } );

	/* Panels ---------------------------------------------------------------- */

	function setOpen( panel, open ) { panel.classList.toggle( 'is-open', open ); }
	$$( '.ezm-panel:not(.ezm-static) > .ezm-panel-head' ).forEach( function ( head ) {
		var toggle = function () { setOpen( head.parentNode, ! head.parentNode.classList.contains( 'is-open' ) ); };
		head.addEventListener( 'click', toggle );
		head.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Enter' || e.key === ' ' ) { e.preventDefault(); toggle(); } } );
	} );
	$$( '.ezm-sub-head' ).forEach( function ( head ) {
		head.addEventListener( 'click', function () { head.parentNode.classList.toggle( 'is-open' ); } );
	} );
	function panel( name ) { return $( '.ezm-panel[data-panel="' + name + '"]' ); }

	/* Checklists ------------------------------------------------------------- */

	function fillChecklist( box, items, checked ) {
		box.innerHTML = '';
		items.forEach( function ( item ) {
			var label = document.createElement( 'label' );
			label.className = 'ezm-check';
			label.innerHTML = '<input type="checkbox"> <span></span>';
			$( 'input', label ).value = item.value;
			$( 'input', label ).checked = checked ? checked( item ) : false;
			$( 'span', label ).textContent = item.label;
			box.appendChild( label );
		} );
	}

	function fillSource( source ) {
		state.source = source;
		var prefix = source.prefix;
		$( '#ezm-prefix-label' ).textContent = sprintf( __( 'All tables with the prefix “%s”' ), prefix );
		fillChecklist( $( '#ezm-tables' ), source.tables.map( function ( t ) { return { value: t.name, label: t.name + ' (' + size( t.bytes ) + ')' }; } ), function ( i ) { return i.value.indexOf( prefix ) === 0; } );
		fillChecklist( $( '#ezm-post-types' ), ( source.post_types || [] ).map( function ( p ) { return { value: p.name, label: p.name + ' (' + p.count + ')' }; } ), function () { return true; } );
		[ 'themes', 'plugins' ].forEach( function ( root ) {
			fillChecklist( $( '#ezm-' + root ), ( ( source.roots || {} )[ root ] || [] ).map( function ( n ) { return { value: n, label: n }; } ) );
		} );
		if ( state.pending ) { applyConfig( state.pending ); state.pending = null; }
		update();
	}

	/* Find & replace ----------------------------------------------------------- */

	function addPair( p ) {
		p = p || {};
		var row = document.createElement( 'div' );
		row.className = 'ezm-pair';
		row.innerHTML = '<input type="text" class="ezm-input ezm-code" data-k="find" placeholder="//old-site.test">' +
			'<span class="ezm-arrow" aria-hidden="true">→</span>' +
			'<input type="text" class="ezm-input ezm-code" data-k="replace" placeholder="//new-site.test">' +
			'<button type="button" class="ezm-icon-btn ezm-remove" title="' + esc( __( 'Remove' ) ) + '" aria-label="' + esc( __( 'Remove' ) ) + '">×</button>' +
			'<button type="button" class="ezm-flag" data-k="regex" title="' + esc( __( 'Regular expression (e.g. #pattern#i)' ) ) + '">.*</button>' +
			'<button type="button" class="ezm-flag" data-k="case" title="' + esc( __( 'Match case' ) ) + '">Aa</button>';
		$( '[data-k=find]', row ).value = p.find || '';
		$( '[data-k=replace]', row ).value = p.replace || '';
		$( '[data-k=regex]', row ).classList.toggle( 'is-on', !! p.regex );
		$( '[data-k=case]', row ).classList.toggle( 'is-on', ! p.case_insensitive );
		$$( '.ezm-flag', row ).forEach( function ( b ) { b.addEventListener( 'click', function () { b.classList.toggle( 'is-on' ); update(); } ); } );
		$( '.ezm-remove', row ).addEventListener( 'click', function () { row.remove(); if ( ! $$( '#ezm-pairs .ezm-pair' ).length ) { addPair(); } update(); } );
		$$( 'input', row ).forEach( function ( i ) { i.addEventListener( 'input', update ); } );
		$( '#ezm-pairs' ).appendChild( row );
	}
	function setPairs( pairs ) {
		$( '#ezm-pairs' ).innerHTML = '';
		( pairs || [] ).forEach( addPair );
		addPair();
	}
	function getPairs() {
		return $$( '#ezm-pairs .ezm-pair' ).map( function ( row ) {
			return {
				find: $( '[data-k=find]', row ).value,
				replace: $( '[data-k=replace]', row ).value,
				regex: $( '[data-k=regex]', row ).classList.contains( 'is-on' ),
				case_insensitive: ! $( '[data-k=case]', row ).classList.contains( 'is-on' )
			};
		} ).filter( function ( p ) { return p.find !== ''; } );
	}
	$( '#ezm-add-pair' ).addEventListener( 'click', function () { addPair(); } );

	function pairsSummary( pairs ) {
		return pairs.map( function ( p ) { return '<span class="ezm-pair-sum">' + esc( p.find ) + ' <b>→</b> ' + esc( p.replace ) + '</span>'; } ).join( '<i>|</i>' );
	}
	function setStandard( pairs ) {
		state.standard = pairs || [];
		$( '#ezm-standard-list' ).innerHTML = state.standard.length ? state.standard.map( function ( p ) {
			return '<div class="ezm-pair ezm-pair-static"><code>' + esc( p.find ) + '</code><span class="ezm-arrow">→</span><code>' + esc( p.replace ) + '</code></div>';
		} ).join( '' ) : '<p class="ezm-help">' + esc( __( 'Nothing to replace automatically.' ) ) + '</p>';
	}

	/* Intent ------------------------------------------------------------------ */

	function chooseIntent( intent, keepOpen ) {
		if ( state.intent !== intent ) {
			if ( state.intent && ( state.intent === 'push' || state.intent === 'pull' ) && state.connected && state.connected.intent !== intent ) {
				state.connected = null;
				status( $( '#ezm-connect-status' ), '' );
			}
			state.intent = intent;
			if ( intent === 'push' || intent === 'pull' ) {
				if ( state.connected ) { fillSource( state.connected.source ); setStandard( state.connected.pairs ); } else { setStandard( [] ); }
			} else if ( intent === 'import' ) {
				setStandard( state.uploadPairs );
			} else {
				fillSource( E.local );
				setStandard( [] );
			}
		}
		$$( '.ezm-action' ).forEach( function ( b ) { b.classList.toggle( 'is-active', b.dataset.intent === intent ); } );
		if ( ! keepOpen ) { setOpen( panel( 'action' ), false ); }
		var next = intent === 'push' || intent === 'pull' ? ( state.connected ? 'database' : 'remote' ) : ( intent === 'import' ? 'file' : 'database' );
		setOpen( panel( next ), true );
		if ( next === 'remote' ) { setTimeout( function () { $( '#ezm-connection' ).focus(); }, 50 ); }
		update();
	}
	$$( '.ezm-action' ).forEach( function ( b ) { b.addEventListener( 'click', function () { chooseIntent( b.dataset.intent ); } ); } );

	function ready() {
		if ( ! state.intent ) { return false; }
		if ( state.intent === 'push' || state.intent === 'pull' ) { return !! state.connected; }
		if ( state.intent === 'import' ) { return !! state.upload; }
		return true;
	}

	/* Summaries and visibility -------------------------------------------------------- */

	function update() {
		var intent = state.intent;
		$$( '.ezm-when' ).forEach( function ( el ) {
			el.hidden = ! intent || el.dataset.intents.split( ' ' ).indexOf( intent ) === -1;
		} );
		var ok = ready();
		$$( '.ezm-needs-ready' ).forEach( function ( el ) {
			if ( ! ok ) { el.hidden = true; } else if ( ! el.classList.contains( 'ezm-when' ) ) { el.hidden = false; }
		} );
		$( '#ezm-start' ).textContent = intent ? BUTTONS[ intent ] : '';
		$( '#ezm-save-profile' ).hidden = ! intent || intent === 'import';

		var S = {};
		S.action = intent ? LABELS[ intent ] : __( 'Choose an action' );
		S.remote = state.connected ? host( state.connected.remote.home_url ) : __( 'Not connected' );
		S.file = state.upload ? $( '#ezm-upload-status' ).dataset.name || state.upload : __( 'No file yet' );

		var prefix = state.source ? state.source.prefix : E.local.prefix;
		var tables = radio( 'tables_mode' ) === 'pick' ? checkedValues( $( '#ezm-tables' ) ) : null;
		S.tables = tables ? sprintf( __( '%1$s of %2$s tables' ), tables.length, $$( '#ezm-tables input' ).length ) : sprintf( __( 'All tables with the prefix “%s”' ), prefix );
		$( '#ezm-tables' ).classList.toggle( 'is-disabled', ! tables );
		S.backup = radio( 'backup' ) === 'yes' ? __( 'Back up the tables that will be replaced' ) : __( 'No backup' );
		$( '#ezm-backup-title' ).textContent = intent === 'find_replace' ? __( 'Back up the database before the find & replace' ) : __( 'Back up this site’s database before replacing it' );
		var types = radio( 'post_types_mode' ) === 'pick' ? checkedValues( $( '#ezm-post-types' ) ) : null;
		S.post_types = types ? sprintf( __( '%1$s of %2$s:' ), types.length, $$( '#ezm-post-types input' ).length ) + ' ' + types.join( ', ' ) : __( 'All post types' );
		$( '#ezm-post-types' ).classList.toggle( 'is-disabled', ! types );
		var adv = $$( '[data-sub=advanced] .ezm-check' ).filter( function ( l ) { return ! l.hidden && $( 'input', l ).checked; } ).map( function ( l ) { return $( '[data-label]', l ).textContent; } );
		S.advanced = adv.length ? adv.join( ' | ' ) : __( 'None' );
		var useStandard = $( '#ezm-auto-pairs' ).checked;
		$( '#ezm-standard-count' ).textContent = '(' + ( useStandard ? state.standard.length : 0 ) + ')';
		var custom = getPairs();
		$( '#ezm-custom-count' ).textContent = custom.length ? '(' + custom.length + ')' : '';

		var dbOn = ! ( intent === 'push' || intent === 'pull' ) || $( '#ezm-database' ).checked;
		panel( 'database' ).classList.toggle( 'is-off', ! dbOn );
		S.database = dbOn ? [ S.tables ].concat( custom.length || ( useStandard && state.standard.length ) ? [ ( ( useStandard ? state.standard.length : 0 ) + custom.length ) + ' ' + __( 'replacements' ) ] : [] ).join( ' · ' ) : __( 'Not migrated' );

		[ 'uploads', 'themes', 'plugins', 'others' ].forEach( function ( root ) {
			var on = $( '.ezm-files-toggle[data-root=' + root + ']' ).checked;
			var p = panel( 'files-' + root );
			p.classList.toggle( 'is-off', ! on );
			var text = __( 'Not migrated' );
			if ( on ) {
				if ( root === 'uploads' ) {
					text = radio( 'uploads_mode' ) === 'remove' ? __( 'Compare & remove' ) : __( 'Compare & copy new or changed files' );
				} else if ( root === 'others' ) {
					var parts = [];
					if ( isOn( 'files_muplugins' ) ) { parts.push( __( 'Must-use plugins' ) ); }
					if ( isOn( 'files_others' ) ) { parts.push( __( 'Other wp-content files' ) ); }
					text = parts.join( ', ' ) || __( 'Nothing selected' );
				} else {
					var total = $$( '#ezm-' + root + ' input' ).length;
					var picked = checkedValues( $( '#ezm-' + root ) );
					$( '#ezm-' + root ).classList.toggle( 'is-disabled', radio( root + '_mode' ) === 'all' );
					text = radio( root + '_mode' ) === 'all' ? sprintf( __( 'All (%s)' ), total ) : sprintf( __( '(%1$s of %2$s)' ), picked.length, total ) + ' ' + picked.join( ', ' );
				}
			}
			S[ 'files-' + root ] = text;
		} );

		$$( '[data-summary]' ).forEach( function ( el ) {
			var key = el.dataset.summary;
			if ( key === 'standard' ) { el.innerHTML = useStandard ? pairsSummary( state.standard ) : esc( __( 'Off' ) ); return; }
			if ( key === 'custom' ) { el.innerHTML = custom.length ? pairsSummary( custom ) : esc( __( 'None' ) ); return; }
			el.textContent = S[ key ] != null ? S[ key ] : '';
		} );
		if ( ! $( '#ezm-confirm' ).hidden && ! state.confirming ) { $( '#ezm-confirm' ).hidden = true; $( '#ezm-buttons' ).hidden = false; }
	}
	$( '#ezm-form' ).addEventListener( 'change', update );
	$$( '.ezm-files-toggle' ).forEach( function ( t ) {
		t.addEventListener( 'change', function () { setOpen( panel( 'files-' + t.dataset.root ), t.checked ); } );
	} );

	/* Connect ------------------------------------------------------------------ */

	function connect() {
		var el = $( '#ezm-connect-status' );
		var text = $( '#ezm-connection' ).value.trim();
		if ( ! text ) { status( el, __( 'Paste the connection info first.' ), 'error' ); return Promise.resolve(); }
		status( el, __( 'Connecting…' ), 'busy' );
		state.connected = null;
		update();
		return post( 'connect', { connection: text, intent: state.intent } ).then( function ( data ) {
			var r = data.remote;
			if ( ! ( state.intent === 'push' ? r.allow_push : r.allow_pull ) ) {
				status( el, sprintf( state.intent === 'push' ? __( 'Connected to %s, but it does not accept pushes. Turn on “Push” in its EZ Migrate settings.' ) : __( 'Connected to %s, but it does not allow pulls. Turn on “Pull” in its EZ Migrate settings.' ), host( r.home_url ) ), 'error' );
				return;
			}
			if ( r.multisite ) { status( el, __( 'The remote site is a multisite network, which is not supported yet.' ), 'error' ); return; }
			data.intent = state.intent;
			state.connected = data;
			status( el, '✓ ' + sprintf( __( 'Connected to %1$s — WordPress %2$s' ), host( r.home_url ), r.wp_version ), 'ok' );
			setStandard( data.pairs );
			fillSource( data.source );
			setOpen( panel( 'remote' ), false );
			setOpen( panel( 'database' ), true );
			update();
			if ( state.autoStart ) { state.autoStart = false; submit(); }
		} ).catch( function ( e ) { status( el, e.message, 'error' ); state.autoStart = false; } );
	}
	$( '#ezm-connect' ).addEventListener( 'click', connect );
	$( '#ezm-connection' ).addEventListener( 'paste', function () { setTimeout( connect, 50 ); } );

	/* Upload ------------------------------------------------------------------ */

	$( '#ezm-import-file' ).addEventListener( 'change', function () {
		var file = this.files[ 0 ];
		var el = $( '#ezm-upload-status' );
		state.upload = null;
		update();
		if ( ! file ) { return; }
		if ( ! /\.sql(\.gz)?$/i.test( file.name ) ) { status( el, __( 'Choose a .sql or .sql.gz file.' ), 'error' ); return; }
		var chunk = E.uploadMax > 131072 ? Math.min( E.uploadMax - 65536, 1048576 ) : 65536;
		var offset = 0, upload = '';
		function next() {
			var last = offset + chunk >= file.size;
			status( el, __( 'Uploading…' ) + ' ' + Math.floor( 100 * offset / Math.max( 1, file.size ) ) + '%', 'busy' );
			return post( 'upload', { filename: file.name, upload: upload, last: last ? 1 : '' }, file.slice( offset, offset + chunk ) ).then( function ( data ) {
				upload = data.upload;
				offset += chunk;
				if ( ! last ) { return next(); }
				state.upload = upload;
				state.uploadPairs = data.pairs || [];
				el.dataset.name = file.name + ' (' + size( file.size ) + ')';
				status( el, '✓ ' + el.dataset.name + ( data.header && data.header.home_url ? ' — ' + sprintf( __( 'exported from %s' ), data.header.home_url ) : '' ), 'ok' );
				setStandard( state.uploadPairs );
				setOpen( panel( 'file' ), false );
				setOpen( panel( 'database' ), true );
				update();
			} );
		}
		next().catch( function ( e ) { status( el, e.message, 'error' ); } );
	} );

	/* Config ------------------------------------------------------------------ */

	function filesPick( root ) {
		if ( ! $( '.ezm-files-toggle[data-root=' + root + ']' ).checked ) { return false; }
		if ( radio( root + '_mode' ) === 'all' ) { return true; }
		var list = checkedValues( $( '#ezm-' + root ) );
		return list.length ? list : false;
	}

	function buildConfig() {
		var intent = state.intent;
		var config = {
			intent: intent,
			auto_pairs: $( '#ezm-auto-pairs' ).checked,
			pairs: getPairs(),
			options: {
				exclude_transients: isOn( 'exclude_transients' ),
				exclude_revisions: isOn( 'exclude_revisions' ),
				exclude_spam: isOn( 'exclude_spam' ),
				skip_guid: ! isOn( 'replace_guids' ),
				keep_active_plugins: isOn( 'keep_active_plugins' ),
				keep_blog_public: isOn( 'keep_blog_public' ),
				post_types: radio( 'post_types_mode' ) === 'pick' ? checkedValues( $( '#ezm-post-types' ) ) : null
			},
			backup: ( intent === 'pull' || intent === 'import' || intent === 'find_replace' ) && radio( 'backup' ) === 'yes',
			gzip: isOn( 'gzip' )
		};
		if ( intent === 'backup' ) { config.pairs = []; config.auto_pairs = false; config.options.exclude_transients = false; }
		if ( radio( 'tables_mode' ) === 'pick' ) { config.tables = checkedValues( $( '#ezm-tables' ) ); }
		if ( intent === 'push' || intent === 'pull' ) {
			config.connection = $( '#ezm-connection' ).value.trim();
			config.database = $( '#ezm-database' ).checked;
			var othersOn = $( '.ezm-files-toggle[data-root=others]' ).checked;
			config.files = {
				uploads: $( '.ezm-files-toggle[data-root=uploads]' ).checked,
				themes: filesPick( 'themes' ),
				plugins: filesPick( 'plugins' ),
				muplugins: othersOn && isOn( 'files_muplugins' ),
				others: othersOn && isOn( 'files_others' )
			};
			config.delete_extra = config.files.uploads && radio( 'uploads_mode' ) === 'remove';
		}
		if ( intent === 'import' ) { config.import_file = state.upload; }
		return config;
	}

	function applyConfig( c ) {
		var o = c.options || {};
		setOn( 'exclude_transients', o.exclude_transients !== false );
		setOn( 'exclude_revisions', o.exclude_revisions );
		setOn( 'exclude_spam', o.exclude_spam );
		setOn( 'replace_guids', o.skip_guid === false );
		setOn( 'keep_active_plugins', o.keep_active_plugins );
		setOn( 'keep_blog_public', o.keep_blog_public );
		setOn( 'gzip', c.gzip !== false );
		setRadio( 'backup', c.backup ? 'yes' : 'none' );
		$( '#ezm-auto-pairs' ).checked = c.auto_pairs !== false;
		setPairs( c.pairs || [] );
		setRadio( 'tables_mode', c.tables && c.tables.length ? 'pick' : 'prefix' );
		if ( c.tables && c.tables.length ) { $$( '#ezm-tables input' ).forEach( function ( i ) { i.checked = c.tables.indexOf( i.value ) !== -1; } ); }
		setRadio( 'post_types_mode', o.post_types ? 'pick' : 'all' );
		if ( o.post_types ) { $$( '#ezm-post-types input' ).forEach( function ( i ) { i.checked = o.post_types.indexOf( i.value ) !== -1; } ); }
		if ( c.intent === 'push' || c.intent === 'pull' ) {
			var f = c.files || {};
			$( '#ezm-database' ).checked = c.database !== false;
			$( '.ezm-files-toggle[data-root=uploads]' ).checked = !! f.uploads;
			setRadio( 'uploads_mode', c.delete_extra ? 'remove' : 'compare' );
			[ 'themes', 'plugins' ].forEach( function ( root ) {
				$( '.ezm-files-toggle[data-root=' + root + ']' ).checked = !! f[ root ];
				setRadio( root + '_mode', f[ root ] === true ? 'all' : 'pick' );
				if ( Array.isArray( f[ root ] ) ) { $$( '#ezm-' + root + ' input' ).forEach( function ( i ) { i.checked = f[ root ].indexOf( i.value ) !== -1; } ); }
			} );
			$( '.ezm-files-toggle[data-root=others]' ).checked = !! ( f.muplugins || f.others );
			setOn( 'files_muplugins', f.muplugins );
			setOn( 'files_others', f.others );
		}
	}

	function resetForm() {
		state.intent = null; state.connected = null; state.upload = null; state.profileId = ''; state.profileName = ''; state.pending = null;
		$( '#ezm-form' ).reset();
		$( '#ezm-connection' ).value = '';
		status( $( '#ezm-connect-status' ), '' );
		status( $( '#ezm-upload-status' ), '' );
		setPairs( [] );
		setStandard( [] );
		$( '#ezm-editing' ).hidden = true;
		$$( '.ezm-panel' ).forEach( function ( p ) { setOpen( p, false ); } );
		setOpen( panel( 'action' ), true );
		$$( '.ezm-action' ).forEach( function ( b ) { b.classList.remove( 'is-active' ); } );
		$( '#ezm-progress' ).hidden = true;
		$( '#ezm-form' ).hidden = false;
		hideBoxes();
		update();
	}

	function loadProfile( p, run ) {
		resetForm();
		state.profileId = p.id;
		state.profileName = p.name;
		$( '#ezm-editing' ).hidden = false;
		$( '#ezm-editing' ).innerHTML = esc( __( 'Profile:' ) ) + ' <strong>' + esc( p.name ) + '</strong> <button type="button" class="ezm-link" id="ezm-unload">' + esc( __( 'Start from scratch' ) ) + '</button>';
		$( '#ezm-unload' ).addEventListener( 'click', resetForm );
		showTab( 'migrate' );
		var c = p.config;
		if ( c.intent === 'push' || c.intent === 'pull' ) {
			state.pending = c;
			state.autoStart = !! run;
			chooseIntent( c.intent, false );
			$( '#ezm-connection' ).value = c.connection || '';
			connect();
		} else {
			chooseIntent( c.intent, false );
			applyConfig( c );
			update();
			if ( run ) { submit(); }
		}
	}

	/* Start ------------------------------------------------------------------ */

	function hideBoxes() {
		state.confirming = false;
		$( '#ezm-confirm' ).hidden = true;
		$( '#ezm-save-box' ).hidden = true;
		$( '#ezm-buttons' ).hidden = false;
	}

	function warning( config ) {
		var hasFiles = config.files && ( config.files.uploads || config.files.themes || config.files.plugins || config.files.muplugins || config.files.others );
		var what = config.database === false ? __( 'the files' ) : ( hasFiles ? __( 'the database and files' ) : __( 'the database' ) );
		switch ( config.intent ) {
			case 'push': return sprintf( __( 'This will overwrite %1$s of %2$s. There is no undo on the remote site.' ), what, state.connected.remote.home_url );
			case 'pull': return sprintf( __( 'This will overwrite %1$s of THIS site (%2$s) with %3$s.' ), what, E.local.home_url, state.connected.remote.home_url ) + ( config.database !== false ? ' ' + __( 'You may need to log in again afterwards.' ) : '' );
			case 'import': return __( 'This will replace the tables of THIS site with the content of the file.' );
			case 'find_replace': return __( 'This will change values in the database of THIS site.' );
		}
		return '';
	}

	function inlineError( text ) {
		state.confirming = true;
		$( '#ezm-confirm-text' ).textContent = text;
		$( '#ezm-confirm' ).hidden = false;
		$( '#ezm-confirm-yes' ).hidden = true;
		setTimeout( function () { hideBoxes(); $( '#ezm-confirm-yes' ).hidden = false; }, 4000 );
	}

	function submit() {
		if ( ! ready() ) { return; }
		var config = buildConfig();
		if ( config.files && config.database === false && ! config.files.uploads && ! config.files.themes && ! config.files.plugins && ! config.files.muplugins && ! config.files.others ) {
			inlineError( __( 'Choose something to migrate.' ) ); return;
		}
		if ( config.intent === 'find_replace' && ! config.pairs.length ) { inlineError( __( 'Add at least one custom find & replace.' ) ); return; }
		var text = warning( config );
		if ( ! text ) { start( config ); return; }
		state.confirming = true;
		$( '#ezm-confirm-text' ).textContent = text;
		$( '#ezm-confirm' ).hidden = false;
		$( '#ezm-buttons' ).hidden = true;
		$( '#ezm-confirm-yes' ).onclick = function () { start( config ); };
		$( '#ezm-confirm' ).scrollIntoView( { block: 'nearest' } );
	}
	$( '#ezm-form' ).addEventListener( 'submit', function ( e ) { e.preventDefault(); submit(); } );
	$( '#ezm-confirm-no' ).addEventListener( 'click', hideBoxes );

	/* Profiles ------------------------------------------------------------------ */

	$( '#ezm-save-profile' ).addEventListener( 'click', function () {
		$( '#ezm-save-box' ).hidden = false;
		$( '#ezm-buttons' ).hidden = true;
		state.confirming = true;
		$( '#ezm-profile-name' ).value = state.profileName || '';
		$( '#ezm-save-as' ).hidden = ! state.profileId;
		status( $( '#ezm-save-status' ), '' );
		$( '#ezm-profile-name' ).focus();
	} );
	$( '#ezm-save-no' ).addEventListener( 'click', hideBoxes );
	function saveProfile( asNew ) {
		var name = $( '#ezm-profile-name' ).value.trim();
		var el = $( '#ezm-save-status' );
		if ( ! name ) { status( el, __( 'Give it a name.' ), 'error' ); return; }
		status( el, __( 'Saving…' ), 'busy' );
		post( 'save_profile', { name: name, id: asNew ? '' : state.profileId, config: JSON.stringify( buildConfig() ) } ).then( function ( d ) {
			E.profiles = d.profiles;
			state.profileId = d.profile.id;
			state.profileName = d.profile.name;
			$( '#ezm-editing' ).hidden = false;
			$( '#ezm-editing' ).innerHTML = esc( __( 'Profile:' ) ) + ' <strong>' + esc( d.profile.name ) + '</strong> — ' + esc( __( 'saved' ) ) + ' ✓';
			hideBoxes();
		} ).catch( function ( e ) { status( el, e.message, 'error' ); } );
	}
	$( '#ezm-save-yes' ).addEventListener( 'click', function () { saveProfile( false ); } );
	$( '#ezm-save-as' ).addEventListener( 'click', function () { saveProfile( true ); } );
	$( '#ezm-profile-name' ).addEventListener( 'keydown', function ( e ) { if ( e.key === 'Enter' ) { e.preventDefault(); saveProfile( false ); } } );

	function renderProfiles() {
		var box = $( '#ezm-profile-list' );
		var list = E.profiles || [];
		if ( ! list.length ) {
			box.innerHTML = '<div class="ezm-empty"><strong>' + esc( __( 'No saved profiles yet.' ) ) + '</strong><br>' + esc( __( 'Set up a migration, then click “Save profile” to run it again in one click.' ) ) + '</div>';
			return;
		}
		box.innerHTML = '<div class="ezm-profiles">' + list.map( function ( p ) {
			var c = p.config;
			var where = c.connection ? host( c.connection.split( /\s+/ )[ 0 ] ) : __( 'This site' );
			return '<div class="ezm-profile" data-id="' + esc( p.id ) + '">' +
				'<div class="ezm-profile-main"><span class="ezm-badge ezm-badge-' + esc( c.intent ) + '">' + esc( BUTTONS[ c.intent ] || c.intent ) + '</span>' +
				'<div><div class="ezm-profile-name">' + esc( p.name ) + '</div><div class="ezm-help">' + esc( where ) + ' · ' + esc( p.last_run ? sprintf( __( 'last run %s' ), new Date( p.last_run * 1000 ).toLocaleString( LOCALE ) ) : __( 'never run' ) ) + '</div></div></div>' +
				'<div class="ezm-profile-actions"><button type="button" class="ezm-btn ezm-btn-primary" data-act="run">' + esc( __( 'Run' ) ) + '</button>' +
				'<button type="button" class="ezm-btn ezm-btn-outline" data-act="edit">' + esc( __( 'Edit' ) ) + '</button>' +
				'<button type="button" class="ezm-link ezm-danger" data-act="delete">' + esc( __( 'Delete' ) ) + '</button></div></div>';
		} ).join( '' ) + '</div>';
		$$( '.ezm-profile', box ).forEach( function ( row ) {
			var p = list.filter( function ( x ) { return x.id === row.dataset.id; } )[ 0 ];
			$( '[data-act=run]', row ).addEventListener( 'click', function () { loadProfile( p, true ); } );
			$( '[data-act=edit]', row ).addEventListener( 'click', function () { loadProfile( p, false ); } );
			$( '[data-act=delete]', row ).addEventListener( 'click', function () {
				var btn = this;
				twoClick( btn, __( 'Click again to delete' ), function () {
					post( 'delete_profile', { id: p.id } ).then( function ( d ) { E.profiles = d.profiles; renderProfiles(); } );
				} );
			} );
		} );
	}

	/* Progress ------------------------------------------------------------------ */

	var STAGE_NAMES = { prepare: __( 'Prepare destination' ), backup: __( 'Back up' ), tables: __( 'Tables' ), import_file: __( 'Import file' ), replace: __( 'Find & replace' ), finalize: __( 'Finish' ), uploads: __( 'Media files' ), themes: __( 'Theme files' ), plugins: __( 'Plugin files' ), muplugins: __( 'Must-use plugins' ), others: __( 'Other files' ) };

	function showProgress( p ) {
		$( '#ezm-progress' ).hidden = false;
		$( '#ezm-form' ).hidden = true;
		var running = p.status === 'running';
		var title = {
			done: '✓ ' + sprintf( __( '%s complete' ), LABELS[ p.intent ] ),
			error: sprintf( __( '%s failed' ), LABELS[ p.intent ] ),
			cancelled: sprintf( __( '%s cancelled' ), LABELS[ p.intent ] )
		}[ p.status ] || ( state.paused ? __( 'Paused' ) : sprintf( __( '%s in progress…' ), LABELS[ p.intent ] ) );
		$( '#ezm-progress-title' ).textContent = title;
		$( '#ezm-progress-sub' ).textContent = ( p.remote ? sprintf( p.intent === 'push' ? __( 'To %s' ) : __( 'From %s' ), host( p.remote ) ) + ' · ' : '' ) + duration( p.duration || 0 );
		$( '#ezm-progress-pct' ).textContent = p.percent + '%';
		$( '#ezm-bar-fill' ).style.width = p.percent + '%';
		$( '#ezm-bar-fill' ).className = 'is-' + ( state.paused && running ? 'paused' : p.status );

		$( '#ezm-stages' ).innerHTML = ( p.stages || [] ).map( function ( s ) {
			var pct = s.total ? Math.min( 100, Math.floor( 100 * s.done / s.total ) ) : ( s.status === 'done' ? 100 : 0 );
			var nums = s.unit === 'bytes' ? ( s.total ? size( Math.min( s.done, s.total ) ) + ' / ' + size( s.total ) : '' ) : ( s.unit === 'tables' && s.total ? sprintf( __( '%1$s / %2$s tables' ), s.done, s.total ) : '' );
			if ( s.files !== null && s.files !== undefined && s.total ) { nums = sprintf( s.files === 1 ? __( '%s file' ) : __( '%s files' ), s.files ) + ' · ' + nums; }
			if ( s.files === 0 && s.status === 'done' ) { nums = __( 'Already up to date' ); }
			if ( s.note === 'nothing' ) { nums = __( 'Nothing to replace' ); }
			var icon = s.status === 'done' ? '✓' : s.status === 'running' ? '<span class="ezm-spin"></span>' : s.status === 'error' ? '!' : '';
			return '<div class="ezm-stage is-' + s.status + '"><span class="ezm-stage-icon">' + icon + '</span><span class="ezm-stage-name">' + esc( STAGE_NAMES[ s.label ] || s.label ) + '</span>' +
				'<span class="ezm-stage-bar"><span style="width:' + pct + '%"></span></span><span class="ezm-stage-nums">' + esc( nums ) + '</span></div>';
		} ).join( '' );

		status( $( '#ezm-progress-detail' ), p.error || ( running ? p.detail : '' ) || '', p.error ? 'error' : '' );
		$( '#ezm-log' ).textContent = ( p.log || [] ).map( function ( l ) { return new Date( l[ 0 ] * 1000 ).toLocaleTimeString( LOCALE ) + '  ' + l[ 1 ]; } ).join( '\n' );

		$( '#ezm-pause' ).hidden = ! running;
		$( '#ezm-cancel' ).hidden = ! running;
		$( '#ezm-new' ).hidden = running;
		$( '#ezm-pause' ).textContent = state.paused ? __( 'Resume' ) : __( 'Pause' );

		var html = '';
		if ( p.status === 'done' ) {
			var st = p.stats || {};
			var parts = [];
			if ( st.tables ) { parts.push( sprintf( __( '%1$s tables (%2$s rows)' ), st.tables, num( st.rows || 0 ) ) ); }
			if ( st.files_copied ) { parts.push( sprintf( __( '%1$s files copied (%2$s)' ), st.files_copied, size( st.bytes_files ) ) ); }
			if ( st.files_deleted ) { parts.push( sprintf( __( '%s files removed' ), st.files_deleted ) ); }
			if ( parts.length ) { html += '<p class="ezm-summary">' + esc( sprintf( __( '%1$s in %2$s.' ), parts.join( ' · ' ), duration( p.duration || 0 ) ) ) + '</p>'; }
		}
		if ( p.result && p.result.export_file ) {
			html += '<p><a class="ezm-btn ezm-btn-primary" href="' + E.download + '&type=exports&name=' + encodeURIComponent( p.result.export_file ) + '">' + esc( sprintf( __( 'Download %s' ), p.result.export_file ) ) + '</a></p>';
		}
		if ( p.result && p.result.backup_file ) {
			html += '<p>' + esc( __( 'Backup:' ) ) + ' <a href="' + E.download + '&type=backups&name=' + encodeURIComponent( p.result.backup_file ) + '">' + esc( p.result.backup_file ) + '</a></p>';
		}
		if ( p.status === 'done' && ( p.intent === 'pull' || p.intent === 'import' || p.intent === 'find_replace' ) ) {
			html += '<p class="ezm-help">' + esc( __( 'This site’s database was replaced. If you get logged out, log in with the accounts of the source site.' ) ) + '</p>';
		}
		$( '#ezm-result' ).innerHTML = html;
	}

	function start( config ) {
		hideBoxes();
		state.cancelled = false;
		state.paused = false;
		if ( state.profileId ) { config.profile = state.profileId; }
		showProgress( { status: 'running', intent: config.intent, percent: 0, stages: [], log: [] } );
		post( 'start', { config: JSON.stringify( config ) } ).then( function ( p ) {
			state.migration = p.id;
			showProgress( p );
			loop();
		} ).catch( function ( e ) {
			showProgress( { status: 'error', intent: config.intent, error: e.message, percent: 0, stages: [], log: [] } );
		} );
	}

	var failures = 0;
	function loop() {
		if ( state.cancelled || state.paused ) { return; }
		post( 'step', { id: state.migration } ).then( function ( p ) {
			failures = 0;
			showProgress( p );
			if ( p.status === 'done' && p.intent !== 'import' ) { refreshProfiles(); }
			if ( p.status === 'running' ) { setTimeout( loop, p.busy ? 1500 : 50 ); }
		} ).catch( function ( e ) {
			failures++;
			if ( failures < 4 ) {
				status( $( '#ezm-progress-detail' ), __( 'Retrying…' ) + ' (' + e.message + ')', 'busy' );
				setTimeout( loop, 2000 * failures );
				return;
			}
			status( $( '#ezm-progress-detail' ), e.message, 'error' );
		} );
	}
	function refreshProfiles() {
		if ( ! state.profileId ) { return; }
		( E.profiles || [] ).forEach( function ( p ) { if ( p.id === state.profileId ) { p.last_run = Math.floor( Date.now() / 1000 ); } } );
	}

	$( '#ezm-pause' ).addEventListener( 'click', function () {
		state.paused = ! state.paused;
		this.textContent = state.paused ? __( 'Resume' ) : __( 'Pause' );
		$( '#ezm-progress-title' ).textContent = state.paused ? __( 'Paused' ) : __( 'Resuming…' );
		$( '#ezm-bar-fill' ).className = state.paused ? 'is-paused' : 'is-running';
		if ( ! state.paused ) { loop(); }
	} );
	$( '#ezm-cancel' ).addEventListener( 'click', function () {
		var btn = this;
		twoClick( btn, __( 'Click again to cancel' ), function () {
			state.cancelled = true;
			post( 'cancel', { id: state.migration } ).then( showProgress ).catch( function ( e ) { status( $( '#ezm-progress-detail' ), e.message, 'error' ); } );
		} );
	} );
	$( '#ezm-new' ).addEventListener( 'click', function () {
		$( '#ezm-progress' ).hidden = true;
		$( '#ezm-form' ).hidden = false;
		update();
	} );

	/* Settings ------------------------------------------------------------------ */

	[ '#ezm-allow-pull', '#ezm-allow-push', '#ezm-verify-ssl' ].forEach( function ( id ) {
		$( id ).addEventListener( 'change', function () {
			var el = $( '#ezm-settings-status' );
			status( el, __( 'Saving…' ), 'busy' );
			post( 'save_settings', {
				allow_pull: $( '#ezm-allow-pull' ).checked ? 1 : '',
				allow_push: $( '#ezm-allow-push' ).checked ? 1 : '',
				verify_ssl: $( '#ezm-verify-ssl' ).checked ? 1 : ''
			} ).then( function () { status( el, '✓ ' + __( 'Saved' ), 'ok' ); } ).catch( function ( e ) { status( el, e.message, 'error' ); } );
		} );
	} );
	$( '#ezm-copy' ).addEventListener( 'click', function () {
		var t = $( '#ezm-own-connection' );
		t.select();
		if ( navigator.clipboard ) { navigator.clipboard.writeText( t.value ); } else { document.execCommand( 'copy' ); }
		this.textContent = '✓ ' + __( 'Copied' );
	} );
	$( '#ezm-regenerate' ).addEventListener( 'click', function () {
		var btn = this;
		twoClick( btn, __( 'Click again: sites using the old key will be disconnected' ), function () {
			post( 'regenerate_key', {} ).then( function ( d ) { $( '#ezm-own-connection' ).value = d.connection; btn.textContent = '✓ ' + __( 'New key generated' ); } );
		} );
	} );

	/* Backups ------------------------------------------------------------------ */

	function loadFiles() {
		var box = $( '#ezm-file-list' );
		box.innerHTML = '<p class="ezm-help">' + esc( __( 'Loading…' ) ) + '</p>';
		post( 'list_files', {} ).then( renderFiles ).catch( function ( e ) { box.textContent = e.message; } );
	}
	function renderFiles( data ) {
		var box = $( '#ezm-file-list' );
		var rows = [];
		[ 'backups', 'exports' ].forEach( function ( type ) {
			data[ type ].forEach( function ( f ) {
				rows.push( '<tr><td><span class="ezm-badge ezm-badge-' + ( type === 'backups' ? 'backup' : 'export' ) + '">' + esc( type === 'backups' ? __( 'Backup' ) : __( 'Export file' ) ) + '</span></td>' +
					'<td><code>' + esc( f.name ) + '</code></td><td>' + size( f.size ) + '</td><td>' + new Date( f.mtime * 1000 ).toLocaleString( LOCALE ) + '</td>' +
					'<td class="ezm-file-actions"><a class="ezm-link" href="' + E.download + '&type=' + type + '&name=' + encodeURIComponent( f.name ) + '">' + esc( __( 'Download' ) ) + '</a>' +
					( type === 'backups' ? '<button type="button" class="ezm-link" data-restore="' + esc( f.name ) + '">' + esc( __( 'Restore' ) ) + '</button>' : '' ) +
					'<button type="button" class="ezm-link ezm-danger" data-type="' + type + '" data-del="' + esc( f.name ) + '">' + esc( __( 'Delete' ) ) + '</button></td></tr>' );
			} );
		} );
		box.innerHTML = rows.length ? '<table class="ezm-table"><thead><tr><th>' + esc( __( 'Type' ) ) + '</th><th>' + esc( __( 'File' ) ) + '</th><th>' + esc( __( 'Size' ) ) + '</th><th>' + esc( __( 'Date' ) ) + '</th><th></th></tr></thead><tbody>' + rows.join( '' ) + '</tbody></table>' : '<div class="ezm-empty"><strong>' + esc( __( 'No backups yet.' ) ) + '</strong><br>' + esc( __( 'Use the “Back up database” action, or tick “Back up” before a pull or an import.' ) ) + '</div>';
		$$( '[data-del]', box ).forEach( function ( b ) {
			b.addEventListener( 'click', function () {
				twoClick( b, __( 'Confirm delete' ), function () { post( 'delete_file', { type: b.dataset.type, name: b.dataset.del } ).then( renderFiles ); } );
			} );
		} );
		$$( '[data-restore]', box ).forEach( function ( b ) {
			b.addEventListener( 'click', function () {
				twoClick( b, __( 'Click again: this replaces the current database' ), function () {
					showTab( 'migrate' );
					state.cancelled = false;
					state.paused = false;
					showProgress( { status: 'running', intent: 'import', percent: 0, stages: [], log: [] } );
					post( 'restore', { name: b.dataset.restore } ).then( function ( p ) { state.migration = p.id; showProgress( p ); loop(); } )
						.catch( function ( e ) { showProgress( { status: 'error', intent: 'import', error: e.message, percent: 0, stages: [], log: [] } ); } );
				} );
			} );
		} );
	}

	/* Init ------------------------------------------------------------------ */

	setPairs( [] );
	setStandard( [] );
	setOpen( panel( 'action' ), true );
	update();
	var initial = ( location.hash || '' ).slice( 1 );
	showTab( [ 'profiles', 'migrate', 'backups', 'settings', 'help' ].indexOf( initial ) !== -1 ? initial : ( ( E.profiles || [] ).length ? 'profiles' : 'migrate' ) );
}() );
