/* Kapatagan Image Optimizer — Media Library buttons. No dependencies. */
( function () {
	'use strict';
	var data = window.kimoMedia || {};
	var i18n = data.i18n || {};

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest ? e.target.closest( '[data-kimo-act]' ) : null;
		if ( ! btn ) {
			return;
		}
		var box = btn.closest( '.kimo-m' );
		if ( ! box ) {
			return;
		}
		e.preventDefault();
		var act = btn.getAttribute( 'data-kimo-act' );
		if ( 'restore' === act && '1' !== btn.getAttribute( 'data-kimo-force' ) && ! window.confirm( '1' === btn.getAttribute( 'data-kimo-nobackup' ) ? i18n.confirmNoBackup : i18n.confirmRestore ) ) {
			return;
		}
		var force = '1' === btn.getAttribute( 'data-kimo-force' );
		if ( force && ! window.confirm( btn.getAttribute( 'data-kimo-confirm' ) || '' ) ) {
			return;
		}
		var body = new URLSearchParams();
		body.append( 'action', 'restore' === act ? 'kimo_media_restore' : 'kimo_media_optimize' );
		body.append( 'nonce', data.nonce );
		body.append( 'id', box.getAttribute( 'data-kimo-id' ) );
		if ( force ) {
			body.append( 'force', '1' );
		}
		btn.disabled = true;
		btn.textContent = i18n.working;

		fetch( data.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		} ).then( function ( res ) {
			return res.json();
		} ).then( function ( json ) {
			if ( ! json || ! json.success ) {
				throw new Error( 'failed' );
			}
			// The server builds this HTML with every value escaped.
			var wrap = document.createElement( 'div' );
			wrap.innerHTML = json.data.html;
			if ( wrap.firstElementChild ) {
				box.replaceWith( wrap.firstElementChild );
			}
		} ).catch( function () {
			btn.disabled = false;
			btn.textContent = i18n.failed;
		} );
	} );
}() );
