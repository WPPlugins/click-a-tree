/**
 * Click A Tree - Cart-/Checkout-Widget.
 *
 * Sendet Aenderungen an der Baum-Anzahl per AJAX. Auf dem Checkout wird das Widget in-place
 * ersetzt und die Bestelluebersicht aktualisiert (kein Reload, keine verlorenen Eingaben);
 * auf der Warenkorb-Seite wird neu geladen, damit die Summen sauber stimmen.
 */
( function ( $ ) {
	'use strict';

	function send( quantity ) {
		var $widget = $( '#clickatree-widget' );
		var $msg = $widget.find( '.clickatree-widget__msg' );

		$widget.addClass( 'is-loading' );
		$msg.text( '' );

		$.post(
			clickatreeCart.ajaxUrl,
			{
				action: clickatreeCart.action,
				nonce: clickatreeCart.nonce,
				quantity: quantity
			}
		)
			.done( function ( response ) {
				if ( ! response || ! response.success ) {
					$widget.removeClass( 'is-loading' );
					$msg.text(
						( response && response.data && response.data.message ) || clickatreeCart.i18n.error
					);
					return;
				}

				if ( 'checkout' === clickatreeCart.context ) {
					$widget.replaceWith( response.data.widget );
					$( document.body ).trigger( 'update_checkout' );
				} else {
					// Reload ohne query-string (z. B. ?add-to-cart), damit nichts erneut in den Warenkorb faellt.
					window.location.href = window.location.pathname + window.location.hash;
				}
			} )
			.fail( function () {
				$widget.removeClass( 'is-loading' );
				$msg.text( clickatreeCart.i18n.networkError );
			} );
	}

	$( document ).on( 'click', '.clickatree-widget__btn', function ( e ) {
		e.preventDefault();
		var qty = parseInt( $( '#clickatree-widget' ).find( '.clickatree-widget__qty' ).val(), 10 );
		if ( isNaN( qty ) || qty < 0 ) {
			qty = 0;
		}
		send( qty );
	} );

	$( document ).on( 'click', '.clickatree-widget__remove', function ( e ) {
		e.preventDefault();
		send( 0 );
	} );
} )( jQuery );
