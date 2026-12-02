/* BlockLens admin: runs the scan in batches via admin-ajax. No external requests. */
( function () {
	'use strict';

	var __ = window.wp && window.wp.i18n ? window.wp.i18n.__ : function ( s ) { return s; };
	var sprintf = window.wp && window.wp.i18n ? window.wp.i18n.sprintf : null;
	var data = window.blocklensData || {};
	var scanBtn = document.getElementById( 'blocklens-scan' );
	var cancelBtn = document.getElementById( 'blocklens-cancel' );
	var box = document.querySelector( '.blocklens-progress' );
	var bar = document.getElementById( 'blocklens-progress-bar' );
	var text = document.getElementById( 'blocklens-progress-text' );
	var stopped = false;

	if ( ! scanBtn ) {
		return;
	}

	function post( action ) {
		var body = new URLSearchParams();
		body.append( 'action', action );
		body.append( 'nonce', data.nonce );
		return fetch( data.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} ).then( function ( r ) {
			return r.json();
		} ).then( function ( json ) {
			if ( ! json || ! json.success ) {
				throw new Error( json && json.data && json.data.message ? json.data.message : 'error' );
			}
			return json.data;
		} );
	}

	function show( state ) {
		var total = Math.max( 0, parseInt( state.total, 10 ) || 0 );
		var done = Math.min( total, parseInt( state.done, 10 ) || 0 );
		var pct = total ? Math.round( ( done / total ) * 100 ) : 100;
		bar.value = pct;
		text.textContent = sprintf
			? sprintf( __( '%1$d of %2$d items scanned (%3$d%%)', 'blocklens-block-usage-finder' ), done, total, pct )
			: done + ' / ' + total;
	}

	function finish( ok, message ) {
		cancelBtn.hidden = true;
		scanBtn.disabled = false;
		if ( ok ) {
			text.textContent = __( 'Scan complete. Reloading…', 'blocklens-block-usage-finder' );
			window.location.reload();
		} else {
			text.textContent = message || __( 'Scan paused. You can resume it later.', 'blocklens-block-usage-finder' );
			scanBtn.textContent = __( 'Resume scan', 'blocklens-block-usage-finder' );
			scanBtn.setAttribute( 'data-resume', '1' );
		}
	}

	function loop() {
		if ( stopped ) {
			finish( false );
			return;
		}
		post( 'blocklens_batch' ).then( function ( state ) {
			show( state );
			if ( state.running ) {
				loop();
			} else {
				finish( true );
			}
		} ).catch( function () {
			finish( false, __( 'The scan stopped because of an error. You can resume it.', 'blocklens-block-usage-finder' ) );
		} );
	}

	scanBtn.addEventListener( 'click', function () {
		stopped = false;
		scanBtn.disabled = true;
		cancelBtn.hidden = false;
		box.hidden = false;
		text.textContent = __( 'Preparing scan…', 'blocklens-block-usage-finder' );
		if ( scanBtn.getAttribute( 'data-resume' ) === '1' ) {
			loop();
			return;
		}
		post( 'blocklens_start' ).then( function ( state ) {
			show( state );
			loop();
		} ).catch( function () {
			finish( false, __( 'The scan could not start.', 'blocklens-block-usage-finder' ) );
		} );
	} );

	cancelBtn.addEventListener( 'click', function () {
		stopped = true;
	} );
}() );
