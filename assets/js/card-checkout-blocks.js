/**
 * Zendry credit card in the block-based checkout. Plain script (no build step): uses the globals WooCommerce and WordPress
 * already load on the checkout page.
 */
( function () {
	'use strict';

	var registry = window.wc && window.wc.wcBlocksRegistry;
	var wcSettings = window.wc && window.wc.wcSettings;
	if ( ! registry || ! wcSettings ) {
		return;
	}

	var el = window.wp.element.createElement;
	var decode = window.wp.htmlEntities.decodeEntities;
	var settings = wcSettings.getSetting( 'zendry_card_data', {} );
	var title = decode( settings.title || 'Credit card' );
	var description = decode( settings.description || '' );

	function Label( props ) {
		var PaymentMethodLabel = props.components && props.components.PaymentMethodLabel;
		var children = [];
		if ( settings.icon ) {
			children.push(
				el( 'img', {
					key: 'icon',
					src: settings.icon,
					alt: '',
					style: { width: 20, height: 20, marginRight: 8, verticalAlign: 'middle' },
				} )
			);
		}
		children.push(
			PaymentMethodLabel
				? el( PaymentMethodLabel, { key: 'text', text: title } )
				: el( 'span', { key: 'text' }, title )
		);
		return el( 'span', { style: { display: 'inline-flex', alignItems: 'center' } }, children );
	}

	function Content() {
		return description ? el( 'p', null, description ) : null;
	}

	registry.registerPaymentMethod( {
		name: 'zendry_card',
		label: el( Label ),
		content: el( Content ),
		edit: el( Content ),
		canMakePayment: function () {
			return true;
		},
		ariaLabel: title,
		supports: { features: settings.supports || [ 'products' ] },
	} );
} )();
