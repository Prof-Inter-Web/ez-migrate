/* Relay Migrate admin screen. No build step, no dependencies. */
( function () {
	'use strict';

	var R = window.RelayMigrate;
	var $ = function ( sel, ctx ) { return ( ctx || document ).querySelector( sel ); };
	var $$ = function ( sel, ctx ) { return Array.prototype.slice.call( ( ctx || document ).querySelectorAll( sel ) ); };

	var state = {
		intent: 'push',
		connected: null,   // result of "connect"
		upload: null,      // name of the uploaded import file
		migration: null,
		cancelled: false
	};

	function post( action, data, file ) {
		var body = new FormData();
		body.append( 'action', 'relay_migrate_' + action );
		body.append( 'nonce', R.nonce );
		Object.keys( data || {} ).forEach( function ( k ) { body.append( k, data[ k ] ); } );
		if ( file ) {
			body.append( 'chunk', file, 'chunk' );
		}
		return fetch( R.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( res ) {
				return res.text().then( function ( text ) {
					var json;
					try { json = JSON.parse( text ); } catch ( e ) {
						throw new Error( 'Unexpected server response (HTTP ' + res.status + '): ' + text.replace( /<[^>]+>/g, ' ' ).slice( 0, 300 ) );
					}
					if ( ! json.success ) {
						throw new Error( json.data && json.data.message ? json.data.message : 'Request failed.' );
					}
					return json.data;
				} );
			} );
	}

	function status( el, text, kind ) {
		el.textContent = text || '';
		el.className = 'relay-status' + ( kind ? ' is-' + kind : '' );
	}

	function esc( s ) {
		var d = document.createElement( 'div' );
		d.textContent = s;
		return d.innerHTML;
	}

	function size( bytes ) {
		var u = [ 'B', 'KB', 'MB', 'GB' ], i = 0;
		while ( bytes >= 1024 && i < u.length - 1 ) { bytes /= 1024; i++; }
		return ( i ? bytes.toFixed( 1 ) : bytes ) + ' ' + u[ i ];
	}

	/* Tabs ---------------------------------------------------------------- */

	function showTab( name ) {
		$$( '.relay-tabs .nav-tab' ).forEach( function ( a ) { a.classList.toggle( 'nav-tab-active', a.dataset.tab === name ); } );
		$$( '.relay-tab' ).forEach( function ( s ) { s.hidden = s.id !== 'relay-tab-' + name; } );
		if ( 'files' === name ) { loadFiles(); }
	}
	$$( '.relay-tabs .nav-tab' ).forEach( function ( a ) {
		a.addEventListener( 'click', function ( e ) { e.preventDefault(); showTab( a.dataset.tab ); history.replaceState( null, '', '#' + a.dataset.tab ); } );
	} );
	if ( /^#(settings|files)$/.test( location.hash ) ) { showTab( location.hash.slice( 1 ) ); }

	/* Find & replace rows -------------------------------------------------- */

	function addPair( find, replace, regex ) {
		var tr = document.createElement( 'tr' );
		tr.innerHTML = '<td><input type="text" class="large-text code" data-k="find"></td>' +
			'<td><input type="text" class="large-text code" data-k="replace"></td>' +
			'<td><input type="checkbox" data-k="regex" title="Regular expression, e.g. #pattern#i"></td>' +
			'<td><button type="button" class="button-link relay-remove" aria-label="Remove">✕</button></td>';
		$( '[data-k=find]', tr ).value = find || '';
		$( '[data-k=replace]', tr ).value = replace || '';
		$( '[data-k=regex]', tr ).checked = !! regex;
		$( '.relay-remove', tr ).addEventListener( 'click', function () { tr.remove(); } );
		$( '#relay-pairs' ).appendChild( tr );
	}
	function setPairs( pairs ) {
		$( '#relay-pairs' ).innerHTML = '';
		( pairs || [] ).forEach( function ( p ) { addPair( p.find, p.replace, p.regex ); } );
		addPair( '', '' );
	}
	function getPairs() {
		return $$( '#relay-pairs tr' ).map( function ( tr ) {
			return { find: $( '[data-k=find]', tr ).value, replace: $( '[data-k=replace]', tr ).value, regex: $( '[data-k=regex]', tr ).checked };
		} ).filter( function ( p ) { return p.find !== ''; } );
	}
	$( '#relay-add-pair' ).addEventListener( 'click', function () { addPair( '', '' ); } );

	/* Tables and file pickers --------------------------------------------- */

	function fillSelect( select, items, label, preselect ) {
		select.innerHTML = '';
		items.forEach( function ( item ) {
			var o = document.createElement( 'option' );
			o.value = typeof item === 'string' ? item : item.name;
			o.textContent = label ? label( item ) : o.value;
			o.selected = preselect ? preselect( item ) : false;
			select.appendChild( o );
		} );
	}

	function fillSource( source ) {
		var prefix = source.prefix;
		$( '#relay-prefix-label' ).textContent = 'All tables with the prefix “' + prefix + '”';
		fillSelect( $( '#relay-tables' ), source.tables, function ( t ) { return t.name + '  (' + size( t.bytes ) + ')'; }, function ( t ) { return t.name.indexOf( prefix ) === 0; } );
		fillSelect( $( '#relay-themes' ), source.roots.themes || [] );
		fillSelect( $( '#relay-plugins' ), source.roots.plugins || [] );
	}

	$$( 'input[name=tables_mode]' ).forEach( function ( r ) {
		r.addEventListener( 'change', function () { $( '#relay-tables' ).disabled = $( 'input[name=tables_mode]:checked' ).value !== 'pick'; } );
	} );
	[ 'themes', 'plugins' ].forEach( function ( root ) {
		$$( 'input[name=files_' + root + ']' ).forEach( function ( r ) {
			r.addEventListener( 'change', function () { $( '#relay-' + root ).disabled = $( 'input[name=files_' + root + ']:checked' ).value !== 'pick'; } );
		} );
	} );
	$( '#relay-database' ).addEventListener( 'change', function () { $( '#relay-db-options' ).hidden = ! this.checked; } );

	/* Intent ---------------------------------------------------------------- */

	function isReady() {
		if ( state.intent === 'push' || state.intent === 'pull' ) { return !! state.connected; }
		if ( state.intent === 'import' ) { return !! state.upload; }
		return true;
	}

	function refresh() {
		$$( '.relay-when' ).forEach( function ( el ) {
			el.hidden = el.dataset.intents.split( ' ' ).indexOf( state.intent ) === -1;
		} );
		var ready = isReady();
		$$( '.relay-needs-ready' ).forEach( function ( el ) { el.classList.toggle( 'is-disabled', ! ready ); } );
		$( '#relay-start' ).disabled = ! ready;
		$( '#relay-confirm' ).hidden = true;
		$( '#relay-start-wrap' ).hidden = false;
		var labels = { push: 'Push', pull: 'Pull', 'export': 'Export', 'import': 'Import', find_replace: 'Find & Replace' };
		$( '#relay-start' ).textContent = labels[ state.intent ];
	}

	function onIntent() {
		state.intent = $( 'input[name=intent]:checked' ).value;
		if ( state.connected && state.connected.intent !== state.intent ) { state.connected = null; status( $( '#relay-connect-status' ), '' ); }
		if ( state.intent === 'export' || state.intent === 'find_replace' ) {
			fillSource( R.local );
			setPairs( [] );
		} else if ( state.intent === 'import' ) {
			setPairs( state.uploadPairs || [] );
		} else if ( ! state.connected ) {
			setPairs( [] );
		}
		refresh();
	}
	$$( 'input[name=intent]' ).forEach( function ( r ) { r.addEventListener( 'change', onIntent ); } );

	/* Connect ---------------------------------------------------------------- */

	function connect() {
		var el = $( '#relay-connect-status' );
		var text = $( '#relay-connection' ).value.trim();
		if ( ! text ) { status( el, 'Paste the connection info first.', 'error' ); return; }
		status( el, 'Connecting…', 'busy' );
		state.connected = null;
		refresh();
		post( 'connect', { connection: text, intent: state.intent } ).then( function ( data ) {
			var r = data.remote;
			var needed = state.intent === 'push' ? r.allow_push : r.allow_pull;
			if ( ! needed ) {
				status( el, 'Connected to ' + r.home_url + ', but it does not allow ' + state.intent + '. Turn on “Allow ' + state.intent + '” in its Relay Migrate settings.', 'error' );
				return;
			}
			if ( r.multisite ) {
				status( el, 'The remote site is a multisite network, which is not supported yet.', 'error' );
				return;
			}
			data.intent = state.intent;
			state.connected = data;
			status( el, '✓ Connected to ' + r.home_url + ' (WordPress ' + r.wp_version + ')', 'ok' );
			fillSource( data.source );
			setPairs( data.pairs );
			refresh();
		} ).catch( function ( e ) { status( el, e.message, 'error' ); } );
	}
	$( '#relay-connect' ).addEventListener( 'click', connect );
	$( '#relay-connection' ).addEventListener( 'paste', function () { setTimeout( connect, 50 ); } );

	/* Upload ---------------------------------------------------------------- */

	$( '#relay-import-file' ).addEventListener( 'change', function () {
		var file = this.files[ 0 ];
		var el = $( '#relay-upload-status' );
		state.upload = null;
		refresh();
		if ( ! file ) { return; }
		if ( ! /\.sql(\.gz)?$/i.test( file.name ) ) { status( el, 'Choose a .sql or .sql.gz file.', 'error' ); return; }
		var chunk = R.uploadMax > 0 ? Math.min( R.uploadMax - 65536, 1048576 ) : 1048576;
		var offset = 0, upload = '';
		function next() {
			var piece = file.slice( offset, offset + chunk );
			var last = offset + chunk >= file.size;
			status( el, 'Uploading… ' + Math.floor( 100 * offset / Math.max( 1, file.size ) ) + '%', 'busy' );
			return post( 'upload', { filename: file.name, upload: upload, last: last ? 1 : '' }, piece ).then( function ( data ) {
				upload = data.upload;
				offset += chunk;
				if ( ! last ) { return next(); }
				state.upload = upload;
				state.uploadPairs = data.pairs || [];
				status( el, '✓ ' + file.name + ' (' + size( file.size ) + ')' + ( data.header && data.header.home_url ? ' — exported from ' + data.header.home_url : '' ), 'ok' );
				setPairs( state.uploadPairs );
				refresh();
			} );
		}
		next().catch( function ( e ) { status( el, e.message, 'error' ); } );
	} );

	/* Start ----------------------------------------------------------------- */

	function checked( name ) { var el = $( '[name=' + name + ']' ); return !! ( el && el.checked ); }
	function picked( root ) {
		var mode = $( 'input[name=files_' + root + ']:checked' ).value;
		if ( mode === 'all' ) { return true; }
		if ( mode === 'pick' ) { return $$( '#relay-' + root + ' option:checked' ).map( function ( o ) { return o.value; } ); }
		return false;
	}

	function buildConfig() {
		var intent = state.intent;
		var config = {
			intent: intent,
			pairs: getPairs(),
			options: {
				exclude_transients: checked( 'exclude_transients' ),
				exclude_revisions: checked( 'exclude_revisions' ),
				exclude_spam: checked( 'exclude_spam' ),
				skip_guid: ! checked( 'replace_guids' ),
				keep_active_plugins: checked( 'keep_active_plugins' ),
				keep_blog_public: checked( 'keep_blog_public' )
			},
			backup: ( intent === 'pull' || intent === 'import' || intent === 'find_replace' ) && checked( 'backup' ),
			gzip: checked( 'gzip' )
		};
		if ( $( 'input[name=tables_mode]:checked' ).value === 'pick' ) {
			config.tables = $$( '#relay-tables option:checked' ).map( function ( o ) { return o.value; } );
		}
		if ( intent === 'push' || intent === 'pull' ) {
			config.connection = $( '#relay-connection' ).value.trim();
			config.database = $( '#relay-database' ).checked;
			config.files = {
				uploads: checked( 'files_uploads' ),
				themes: picked( 'themes' ),
				plugins: picked( 'plugins' ),
				muplugins: checked( 'files_muplugins' ),
				others: checked( 'files_others' )
			};
			config.delete_extra = checked( 'delete_extra' );
		}
		if ( intent === 'import' ) { config.import_file = state.upload; }
		return config;
	}

	function warning( config ) {
		switch ( config.intent ) {
			case 'push': return 'This will overwrite ' + ( config.database ? 'the database' : 'files' ) + ' of ' + state.connected.remote.home_url + '. There is no undo on the remote site.';
			case 'pull': return 'This will overwrite ' + ( config.database ? 'the database' : 'files' ) + ' of THIS site (' + R.local.home_url + ') with ' + state.connected.remote.home_url + '.' + ( config.database ? ' You may need to log in again afterwards.' : '' );
			case 'import': return 'This will replace the tables of THIS site with the content of the file.';
			case 'find_replace': return 'This will change values in the database of THIS site.';
		}
		return '';
	}

	$( '#relay-form' ).addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		if ( ! isReady() ) { return; }
		var config = buildConfig();
		var nothing = config.intent !== 'export' && config.database === false && config.files &&
			! config.files.uploads && ! config.files.themes && ! config.files.plugins && ! config.files.muplugins && ! config.files.others;
		if ( nothing ) { alertInline( 'Choose something to migrate.' ); return; }
		if ( config.intent === 'find_replace' && ! config.pairs.length ) { alertInline( 'Add at least one value to find.' ); return; }
		var text = warning( config );
		if ( ! text ) { start( config ); return; }
		$( '#relay-confirm-text' ).textContent = text;
		$( '#relay-confirm' ).hidden = false;
		$( '#relay-start-wrap' ).hidden = true;
		$( '#relay-confirm-yes' ).onclick = function () { start( config ); };
	} );
	$( '#relay-confirm-no' ).addEventListener( 'click', refresh );

	function alertInline( text ) {
		$( '#relay-confirm-text' ).textContent = text;
		$( '#relay-confirm' ).hidden = false;
		$( '#relay-confirm-yes' ).hidden = true;
		setTimeout( function () { $( '#relay-confirm' ).hidden = true; $( '#relay-confirm-yes' ).hidden = false; }, 4000 );
	}

	/* Progress -------------------------------------------------------------- */

	var stageNames = { prepare: 'Preparing', backup: 'Backing up', tables: 'Migrating tables', import_file: 'Importing', replace: 'Find & replace', files: 'Transferring files', finalize: 'Finishing', done: 'Done' };

	function showProgress( p ) {
		$( '#relay-progress' ).hidden = false;
		$( '#relay-form' ).hidden = true;
		var title = p.status === 'done' ? '✓ Done' : p.status === 'error' ? 'Failed' : p.status === 'cancelled' ? 'Cancelled' : ( stageNames[ p.stage ] || p.stage ) + '… ' + p.percent + '%';
		$( '#relay-progress-title' ).textContent = title;
		$( '#relay-bar-fill' ).style.width = p.percent + '%';
		$( '#relay-bar-fill' ).className = 'is-' + p.status;
		status( $( '#relay-progress-detail' ), p.error || p.detail || '', p.error ? 'error' : '' );
		$( '#relay-log' ).textContent = ( p.log || [] ).map( function ( l ) { return new Date( l[ 0 ] * 1000 ).toLocaleTimeString() + '  ' + l[ 1 ]; } ).join( '\n' );
		var finished = p.status !== 'running';
		$( '#relay-cancel' ).hidden = finished;
		$( '#relay-new' ).hidden = ! finished;
		var html = '';
		if ( p.result && p.result.export_file ) {
			html += '<p><a class="button button-primary" href="' + R.download + '&type=exports&name=' + encodeURIComponent( p.result.export_file ) + '">Download ' + esc( p.result.export_file ) + '</a></p>';
		}
		if ( p.result && p.result.backup_file ) {
			html += '<p>Backup: <a href="' + R.download + '&type=backups&name=' + encodeURIComponent( p.result.backup_file ) + '">' + esc( p.result.backup_file ) + '</a></p>';
		}
		if ( p.status === 'done' && ( p.intent === 'pull' || p.intent === 'import' || p.intent === 'find_replace' ) ) {
			html += '<p>This site’s database was replaced. If you are logged out, log in with the credentials of the source site.</p>';
		}
		$( '#relay-result' ).innerHTML = html;
	}

	function start( config ) {
		state.cancelled = false;
		$( '#relay-confirm' ).hidden = true;
		showProgress( { status: 'running', stage: 'prepare', percent: 0, log: [] } );
		post( 'start', { config: JSON.stringify( config ) } ).then( function ( p ) {
			state.migration = p.id;
			showProgress( p );
			loop();
		} ).catch( function ( e ) {
			showProgress( { status: 'error', error: e.message, percent: 0, log: [] } );
		} );
	}

	var failures = 0;
	function loop() {
		if ( state.cancelled ) { return; }
		post( 'step', { id: state.migration } ).then( function ( p ) {
			failures = 0;
			showProgress( p );
			if ( p.status === 'running' ) { setTimeout( loop, p.busy ? 1500 : 50 ); }
		} ).catch( function ( e ) {
			// After a pull the session may be gone; also tolerate brief network errors.
			failures++;
			if ( failures < 4 ) {
				status( $( '#relay-progress-detail' ), 'Retrying… (' + e.message + ')', 'busy' );
				setTimeout( loop, 2000 * failures );
				return;
			}
			showProgress( { status: 'error', error: e.message, percent: 0, log: [] } );
		} );
	}

	$( '#relay-cancel' ).addEventListener( 'click', function () {
		state.cancelled = true;
		post( 'cancel', { id: state.migration } ).then( showProgress ).catch( function ( e ) { status( $( '#relay-progress-detail' ), e.message, 'error' ); } );
	} );
	$( '#relay-new' ).addEventListener( 'click', function () {
		$( '#relay-progress' ).hidden = true;
		$( '#relay-form' ).hidden = false;
		refresh();
	} );

	/* Settings -------------------------------------------------------------- */

	$( '#relay-save-settings' ).addEventListener( 'click', function () {
		var el = $( '#relay-settings-status' );
		status( el, 'Saving…', 'busy' );
		post( 'save_settings', {
			allow_pull: $( '#relay-allow-pull' ).checked ? 1 : '',
			allow_push: $( '#relay-allow-push' ).checked ? 1 : '',
			verify_ssl: $( '#relay-verify-ssl' ).checked ? 1 : ''
		} ).then( function () { status( el, '✓ Saved', 'ok' ); } ).catch( function ( e ) { status( el, e.message, 'error' ); } );
	} );
	$( '#relay-copy' ).addEventListener( 'click', function () {
		var t = $( '#relay-own-connection' );
		t.select();
		if ( navigator.clipboard ) { navigator.clipboard.writeText( t.value ); } else { document.execCommand( 'copy' ); }
		this.textContent = '✓ Copied';
	} );
	$( '#relay-regenerate' ).addEventListener( 'click', function () {
		var btn = this;
		if ( btn.dataset.armed !== '1' ) { btn.dataset.armed = '1'; btn.textContent = 'Click again: sites using the old key will be disconnected'; return; }
		btn.dataset.armed = '';
		post( 'regenerate_key', {} ).then( function ( d ) { $( '#relay-own-connection' ).value = d.connection; btn.textContent = '✓ New key generated'; } );
	} );

	/* Files tab ------------------------------------------------------------- */

	function loadFiles() {
		var box = $( '#relay-file-list' );
		box.textContent = 'Loading…';
		post( 'list_files', {} ).then( renderFiles ).catch( function ( e ) { box.textContent = e.message; } );
	}
	function renderFiles( data ) {
		var box = $( '#relay-file-list' );
		var rows = [];
		[ 'exports', 'backups' ].forEach( function ( type ) {
			data[ type ].forEach( function ( f ) {
				rows.push( '<tr><td>' + ( type === 'exports' ? 'Export' : 'Backup' ) + '</td><td><a href="' + R.download + '&type=' + type + '&name=' + encodeURIComponent( f.name ) + '">' + esc( f.name ) + '</a></td><td>' + size( f.size ) + '</td><td>' + new Date( f.mtime * 1000 ).toLocaleString() + '</td><td><button type="button" class="button-link relay-del" data-type="' + type + '" data-name="' + esc( f.name ) + '">Delete</button></td></tr>' );
			} );
		} );
		box.innerHTML = rows.length ? '<table class="widefat striped"><thead><tr><th>Type</th><th>File</th><th>Size</th><th>Date</th><th></th></tr></thead><tbody>' + rows.join( '' ) + '</tbody></table>' : '<p>No files yet.</p>';
		$$( '.relay-del', box ).forEach( function ( b ) {
			b.addEventListener( 'click', function () {
				if ( b.dataset.armed !== '1' ) { b.dataset.armed = '1'; b.textContent = 'Confirm delete'; return; }
				post( 'delete_file', { type: b.dataset.type, name: b.dataset.name } ).then( renderFiles );
			} );
		} );
	}

	/* Init ------------------------------------------------------------------ */
	onIntent();
}() );
