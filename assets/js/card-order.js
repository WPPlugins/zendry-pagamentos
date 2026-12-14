/**
 * The card box on the order page: asks the store every 5 seconds whether Zendry confirmed the card payment (the store
 * reads it from Zendry). Stops when paid, when the payment page expired, or after 20 minutes.
 */
( function () {
	'use strict';

	var cfg = window.zendryCard;
	var box = document.querySelector( '[data-zendry-card]' );
	if ( ! cfg || ! box ) {
		return;
	}

	var statusEl = box.querySelector( '[data-zendry-status]' );
	var started = Date.now();
	var stopped = false;

	function finish( text, ok ) {
		stopped = true;
		box.classList.add( ok ? 'zendry-pix--paid' : 'zendry-pix--expired' );
		if ( statusEl ) {
			statusEl.textContent = text;
		}
		var pay = box.querySelector( '[data-zendry-pay]' );
		if ( pay && pay.parentNode ) {
			if ( pay.previousElementSibling && pay.previousElementSibling.tagName === 'P' ) {
				pay.parentNode.removeChild( pay.previousElementSibling );
			}
			pay.parentNode.removeChild( pay );
		}
		if ( ok ) {
			setTimeout( function () {
				window.location.reload();
			}, 1500 );
		}
	}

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
					finish( cfg.i18n.paid, true );
				} else if ( d && d.status === 'expired' ) {
					finish( cfg.i18n.expired, false );
				}
			} )
			.catch( function () {} )
			.then( function () {
				if ( ! stopped && Date.now() - started < 20 * 60 * 1000 ) {
					setTimeout( poll, 5000 );
				}
			} );
	}

	setTimeout( poll, 2000 );
} )();
