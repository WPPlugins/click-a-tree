<?php
/**
 * Baum-Meldung an den Click-A-Tree-Server (Paid-Hook).
 *
 * Sobald eine Bestellung bezahlt ist (Status processing/completed), meldet das Plugin die enthaltenen
 * Baeume per HMAC-signiertem POST an den CAT-Server. Idempotent (Order-Meta), damit dieselbe Bestellung
 * nicht doppelt gemeldet wird. Der Ziel-Endpoint ist konfigurierbar (Konstante + Filter), damit gegen
 * einen Mock getestet werden kann, bevor der echte CAT-Endpoint steht.
 *
 * @package ClickATree
 */

// Kein Direktzugriff.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Meldet bezahlte Baeume an den CAT-Server.
 */
class Click_A_Tree_Fulfillment {

	/**
	 * Order-Meta-Flag, das eine erfolgreiche Meldung markiert (Idempotenz).
	 */
	const META_REPORTED = '_clickatree_reported';

	/**
	 * Signatur-Header.
	 */
	const SIGNATURE_HEADER = 'X-Clickatree-Signature';

	/**
	 * Standard-Endpoint (Platzhalter; echte URL kommt vom CAT-Backend, per Konstante/Filter setzbar).
	 */
	const DEFAULT_ENDPOINT = 'https://api.clickatree.com/woo/trees';

	/**
	 * Haengt die Paid-Hooks ein.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'maybe_report' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'maybe_report' ) );
	}

	/**
	 * Ziel-Endpoint. Reihenfolge: Konstante CLICK_A_TREE_ENDPOINT > Default, dann Filter.
	 *
	 * @return string
	 */
	public static function get_endpoint() {
		$endpoint = defined( 'CLICK_A_TREE_ENDPOINT' ) ? CLICK_A_TREE_ENDPOINT : self::DEFAULT_ENDPOINT;

		return (string) apply_filters( 'clickatree_trees_endpoint', $endpoint );
	}

	/**
	 * Zaehlt die Baeume in einer Bestellung (Summe der Mengen des Baum-Produkts).
	 *
	 * @param WC_Order $order Bestellung.
	 * @return int
	 */
	protected static function count_trees( $order ) {
		$product_id = Click_A_Tree_Product::get_product_id();

		if ( ! $product_id ) {
			return 0;
		}

		$trees = 0;

		foreach ( $order->get_items() as $item ) {
			if ( (int) $item->get_product_id() === $product_id ) {
				$trees += (int) $item->get_quantity();
			}
		}

		return $trees;
	}

	/**
	 * Summe der Baum-Betraege in einer Bestellung.
	 *
	 * @param WC_Order $order Bestellung.
	 * @return float
	 */
	protected static function tree_amount( $order ) {
		$product_id = Click_A_Tree_Product::get_product_id();
		$amount     = 0.0;

		foreach ( $order->get_items() as $item ) {
			if ( (int) $item->get_product_id() === $product_id ) {
				$amount += (float) $item->get_total();
			}
		}

		return $amount;
	}

	/**
	 * Meldet die Baeume einer Bestellung an CAT, sofern noch nicht geschehen.
	 *
	 * @param int $order_id Bestell-ID.
	 * @return void
	 */
	public static function maybe_report( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		// Idempotenz: bereits erfolgreich gemeldet?
		if ( $order->get_meta( self::META_REPORTED ) ) {
			return;
		}

		$trees = self::count_trees( $order );

		if ( $trees < 1 ) {
			return;
		}

		$api_key = get_option( Click_A_Tree_Settings::OPTION_API_KEY, '' );

		if ( '' === $api_key ) {
			$order->add_order_note(
				__( 'Click A Tree: tree report skipped, no API key is stored.', 'click-a-tree' )
			);
			return;
		}

		// Kurzlebiger Lock gegen Doppel-Report, falls processing- und completed-Hook parallel feuern.
		$lock_key = 'clickatree_report_' . $order->get_id();

		if ( get_transient( $lock_key ) ) {
			return;
		}

		set_transient( $lock_key, 1, MINUTE_IN_SECONDS );

		$payload = array(
			'shop'       => Click_A_Tree_Connection::shop_url(),
			'order_hash' => hash( 'sha256', Click_A_Tree_Connection::shop_url() . '|' . $order->get_id() ),
			'trees'      => $trees,
			'amount'     => round( self::tree_amount( $order ), wc_get_price_decimals() ),
			'currency'   => $order->get_currency(),
		);

		$body = wp_json_encode( $payload );

		if ( false === $body ) {
			delete_transient( $lock_key );
			return;
		}

		$signature = hash_hmac( 'sha256', $body, $api_key );

		$response = wp_remote_post(
			self::get_endpoint(),
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type'         => 'application/json',
					self::SIGNATURE_HEADER => $signature,
				),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			delete_transient( $lock_key );
			Click_A_Tree_Connection::record_failure( $api_key, 0, $response->get_error_message() );
			$order->add_order_note(
				sprintf(
					/* translators: %s: Fehlermeldung. */
					__( 'Click A Tree: tree report failed (%s). It will be retried on the next status change.', 'click-a-tree' ),
					$response->get_error_message()
				)
			);
			return; // Kein Idempotenz-Flag -> Retry beim naechsten Paid-Hook.
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code < 200 || $code >= 300 ) {
			delete_transient( $lock_key );

			// Nicht weiter verkaufen, bis die naechste Pruefung klappt. Nur 400 betrifft allein diese Bestellung.
			if ( 400 !== $code ) {
				Click_A_Tree_Connection::record_failure( $api_key, $code, 'HTTP ' . $code );
			}

			$order->add_order_note(
				sprintf(
					/* translators: %d: HTTP-Statuscode. */
					__( 'Click A Tree: tree report rejected (HTTP %d). It will be retried.', 'click-a-tree' ),
					$code
				)
			);
			return;
		}

		// Erfolg: Idempotenz-Flag + Notiz.
		$order->update_meta_data( self::META_REPORTED, current_time( 'mysql' ) );
		$order->add_order_note(
			sprintf(
				/* translators: %d: number of trees. */
				_n(
					'Click A Tree: %d tree reported.',
					'Click A Tree: %d trees reported.',
					$trees,
					'click-a-tree'
				),
				$trees
			)
		);
		$order->save();

		delete_transient( $lock_key );
	}
}
