/**
 * B.R.O.S. Webshop Connector for Octopus - order screen.
 *
 * 1. Recovery boxes: checkbox, then confirm(), then a separately built POST
 *    form to admin-post.php (never a form nested inside the order form).
 * 2. Live status panel: 20-second refresh until a terminal status is reached.
 *
 * Event delegation keeps the recovery buttons working after a panel refresh.
 */
( function () {
	'use strict';

	var config = window.brosOctopusFreeOrderStatusBox || {};

	document.addEventListener( 'click', function ( event ) {
		var button = event.target && event.target.closest ? event.target.closest( '[data-bros-octopus-free-recovery-action]' ) : null;
		if ( ! button || ! config.adminPostUrl ) {
			return;
		}

		var box      = button.getAttribute( 'data-bros-octopus-free-recovery-box' ) || '';
		var checkbox = document.getElementById( box + '-confirm' );
		var fields   = document.getElementById( box + '-fields' );
		if ( ! checkbox || ! fields ) {
			return;
		}

		if ( ! checkbox.checked ) {
			window.alert( button.getAttribute( 'data-bros-octopus-free-alert' ) || '' );
			return;
		}
		if ( ! window.confirm( button.getAttribute( 'data-bros-octopus-free-confirm' ) || '' ) ) {
			return;
		}

		var form = document.createElement( 'form' );
		form.method = 'post';
		form.action = config.adminPostUrl;
		form.style.display = 'none';

		var actionField = document.createElement( 'input' );
		actionField.type = 'hidden';
		actionField.name = 'action';
		actionField.value = button.getAttribute( 'data-bros-octopus-free-recovery-action' );
		form.appendChild( actionField );

		while ( fields.firstElementChild ) {
			form.appendChild( fields.firstElementChild );
		}
		document.body.appendChild( form );
		form.submit();
	} );

	function startPolling( container ) {
		var orderId = container.getAttribute( 'data-order-id' ) || '';
		var nonce   = container.getAttribute( 'data-nonce' ) || '';
		if ( ! orderId || ! nonce || ! config.ajaxUrl ) {
			return;
		}

		var timer = window.setInterval( poll, 20000 );

		function poll() {
			var xhr = new XMLHttpRequest();
			xhr.open( 'POST', config.ajaxUrl, true );
			xhr.setRequestHeader( 'Content-Type', 'application/x-www-form-urlencoded' );
			xhr.onload = function () {
				if ( xhr.status !== 200 ) {
					return;
				}
				var res;
				try {
					res = JSON.parse( xhr.responseText );
				} catch ( e ) {
					return;
				}
				if ( ! res || ! res.success || ! res.data || typeof res.data.html !== 'string' ) {
					return;
				}
				container.innerHTML = res.data.html;
				if ( res.data.terminal && timer ) {
					window.clearInterval( timer );
					timer = null;
				}
			};
			xhr.send( 'action=bros_octopus_free_refresh_status_panel&order_id=' + encodeURIComponent( orderId ) + '&nonce=' + encodeURIComponent( nonce ) );
		}
	}

	function init() {
		var panels = document.querySelectorAll( '[data-bros-octopus-free-poll="1"]' );
		for ( var i = 0; i < panels.length; i++ ) {
			startPolling( panels[ i ] );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
