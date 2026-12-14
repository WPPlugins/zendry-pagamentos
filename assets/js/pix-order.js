/**
 * The Pix box on the order page: draws the QR Code, copies the code and asks the store every 5 seconds whether the
 * payment was confirmed (the store reads it from Zendry). Stops when paid, expired or after the validity.
 */
( function () {
	'use strict';

	var cfg = window.zendryPix;
	var box = document.querySelector( '[data-zendry-pix]' );
	if ( ! cfg || ! box ) {
		return;
	}

	var codeEl = box.querySelector( '[data-zendry-code]' );
	var canvas = box.querySelector( '[data-zendry-qr]' );
	var copyBtn = box.querySelector( '[data-zendry-copy]' );
	var statusEl = box.querySelector( '[data-zendry-status]' );
	var timerEl = box.querySelector( '[data-zendry-timer]' );
	var code = codeEl ? codeEl.value.trim() : '';

	if ( canvas && code && window.ZendryQRCode ) {
		window.ZendryQRCode.toCanvas( canvas, code, { width: 240, margin: 1, errorCorrectionLevel: 'M' } );
	}

	if ( copyBtn && codeEl ) {
		copyBtn.addEventListener( 'click', function () {
			var done = function () {
				copyBtn.textContent = cfg.i18n.copied;
				setTimeout( function () {
					copyBtn.textContent = cfg.i18n.copy;
				}, 2000 );
			};
			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( code ).then( done, function () {
					codeEl.select();
					document.execCommand( 'copy' );
					done();
				} );
			} else {
				codeEl.select();
				document.execCommand( 'copy' );
				done();
			}
		} );
	}

	function finish( text, ok ) {
		box.classList.add( ok ? 'zendry-pix--paid' : 'zendry-pix--expired' );
		statusEl.textContent = text;
		if ( ok ) {
			setTimeout( function () {
				window.location.reload();
			}, 1500 );
		}
	}

	function tick() {
		if ( ! cfg.expiresAt || ! timerEl ) {
			return;
		}
		var left = cfg.expiresAt - Math.floor( Date.now() / 1000 );
		if ( left <= 0 ) {
			timerEl.textContent = '';
			return;
		}
		var m = Math.floor( left / 60 );
		var s = left % 60;
		timerEl.textContent = ' · ' + cfg.i18n.left + ' ' + m + ':' + ( s < 10 ? '0' : '' ) + s;
	}

	var stopped = false;
	function poll() {
		if ( stopped ) {
			return;
		}
		var url = cfg.statusUrl + ( cfg.statusUrl.indexOf( '?' ) === -1 ? '?' : '&' ) +
			'order_id=' + encodeURIComponent( cfg.orderId ) + '&key=' + encodeURIComponent( cfg.orderKey );
		fetch( url, { credentials: 'same-origin', headers: { Accept: 'application/json' } } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( d ) {
				if ( d && d.status === 'paid' ) {
					stopped = true;
					finish( cfg.i18n.paid, true );
				} else if ( d && d.status === 'expired' ) {
					stopped = true;
					finish( cfg.i18n.expired, false );
				}
			} )
			.catch( function () {} )
			.then( function () {
				var expired = cfg.expiresAt && Date.now() / 1000 > cfg.expiresAt + 300;
				if ( ! stopped && ! expired ) {
					setTimeout( poll, 5000 );
				}
			} );
	}

	tick();
	setInterval( tick, 1000 );
	setTimeout( poll, 3000 );
} )();
