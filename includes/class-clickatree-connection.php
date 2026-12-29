<?php
/**
 * Verbindung zum Click-A-Tree-Server.
 *
 * Baeume werden nur verkauft, wenn der hinterlegte API-Key beim Server geprueft ist. Sonst bezahlt
 * eine Kundin einen Baum, von dem Click A Tree nie erfaehrt. Geprueft wird mit dem signierten
 * Impact-Abruf: beim Speichern des Keys, stuendlich und auf Knopfdruck. Scheitert eine Pruefung oder
 * eine Baum-Meldung, verschwindet das Angebot bis zur naechsten erfolgreichen Pruefung.
 *
 * @package ClickATree
 */

// Kein Direktzugriff.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Verbindungsstatus und Verkaufssperre.
 */
class Click_A_Tree_Connection {

	/**
	 * Option mit dem Ergebnis der letzten Pruefung.
	 */
	const OPTION_STATE = 'clickatree_connection';

	/**
	 * Cron-Hook der stuendlichen Pruefung.
	 */
	const CRON_HOOK = 'clickatree_check_connection';

	/**
	 * Nonce-Action fuer den Pruefen-Link.
	 */
	const CHECK_NONCE = 'clickatree_check_now';

	/**
	 * Sitzungsfeld mit dem Wortlaut des Entfernt-Hinweises.
	 */
	const SESSION_NOTICE = 'clickatree_removed_notice';

	const STATUS_OK          = 'ok';
	const STATUS_REJECTED    = 'rejected';
	const STATUS_UNREACHABLE = 'unreachable';

	/**
	 * Haengt die Hooks ein.
	 *
	 * @return void
	 */
	public static function init() {
		$option = Click_A_Tree_Settings::OPTION_API_KEY;

		add_action( 'add_option_' . $option, array( __CLASS__, 'on_key_changed' ) );
		add_action( 'update_option_' . $option, array( __CLASS__, 'on_key_changed' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'check' ) );
		add_filter( 'woocommerce_is_purchasable', array( __CLASS__, 'filter_purchasable' ), 10, 2 );
		add_filter( 'woocommerce_cart_item_removed_message', array( __CLASS__, 'filter_removed_message' ), 10, 2 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'forget_shown_notice' ), 10, 3 );
	}

	/**
	 * Shop-Adresse, unter der dieser Shop beim Server gefuehrt wird.
	 *
	 * Bewusst die gespeicherte Adresse statt home_url(): die haengt von Aufruf-Schema und
	 * Sprach-Plugins ab, der Server wuerde den Shop dann je nach Seitenaufruf nicht erkennen.
	 *
	 * @return string
	 */
	public static function shop_url() {
		return untrailingslashit( (string) get_option( 'home' ) );
	}

	/**
	 * Hinterlegter API-Key.
	 *
	 * @return string
	 */
	public static function api_key() {
		return (string) get_option( Click_A_Tree_Settings::OPTION_API_KEY, '' );
	}

	/**
	 * Fingerabdruck aus Key und Shop-Adresse. Aendert sich eins davon (z. B. Shop-Kopie auf einer
	 * Testadresse), gilt die alte Pruefung nicht mehr.
	 *
	 * @param string $api_key API-Key.
	 * @return string
	 */
	protected static function fingerprint( $api_key ) {
		return hash( 'sha256', $api_key . '|' . self::shop_url() );
	}

	/**
	 * Ergebnis der letzten Pruefung fuer den aktuellen Key, oder null. Ein "ok" gilt eine Woche: Laeuft
	 * WP-Cron im Shop nicht, bliebe es sonst unbegrenzt stehen.
	 *
	 * @return array|null
	 */
	public static function get_state() {
		$api_key = self::api_key();
		$state   = get_option( self::OPTION_STATE );

		if ( '' === $api_key || ! is_array( $state ) || ! isset( $state['fingerprint'], $state['status'] ) ) {
			return null;
		}

		if ( ! hash_equals( self::fingerprint( $api_key ), (string) $state['fingerprint'] ) ) {
			return null;
		}

		if ( self::STATUS_OK === $state['status'] && time() - (int) $state['checked_at'] > WEEK_IN_SECONDS ) {
			return null;
		}

		return $state;
	}

	/**
	 * Steht die Verbindung? Ob verkauft werden darf, entscheidet Click_A_Tree_Rules::can_sell().
	 *
	 * @return bool
	 */
	public static function is_ready() {
		$state = self::get_state();

		return null !== $state && self::STATUS_OK === $state['status'];
	}

	/**
	 * Haelt das Ergebnis eines Server-Kontakts fest.
	 *
	 * @param string $api_key Key, mit dem der Aufruf signiert war.
	 * @param string $status  Eine der STATUS_-Konstanten.
	 * @param string $message Fehlermeldung fuer den Haendler.
	 * @return void
	 */
	public static function record( $api_key, $status, $message = '' ) {
		update_option(
			self::OPTION_STATE,
			array(
				'fingerprint' => self::fingerprint( $api_key ),
				'status'      => $status,
				'message'     => $message,
				'checked_at'  => time(),
			)
		);
	}

	/**
	 * Haelt einen gescheiterten Server-Kontakt fest.
	 *
	 * @param string $api_key   Key, mit dem der Aufruf signiert war.
	 * @param int    $http_code HTTP-Status, 0 ohne Antwort.
	 * @param string $message   Fehlermeldung.
	 * @return void
	 */
	public static function record_failure( $api_key, $http_code, $message ) {
		$rejected = in_array( (int) $http_code, array( 401, 403 ), true );

		self::record( $api_key, $rejected ? self::STATUS_REJECTED : self::STATUS_UNREACHABLE, $message );
	}

	/**
	 * Prueft die Verbindung jetzt. Das Ergebnis haelt der Abruf selbst fest. Steht sie, werden offene
	 * Baum-Meldungen nachgeholt.
	 *
	 * @return void
	 */
	public static function check() {
		if ( '' !== self::api_key() ) {
			Click_A_Tree_Impact::get_stats( true );

			if ( self::is_ready() ) {
				Click_A_Tree_Fulfillment::enqueue_open_orders();
			}
		}
	}

	/**
	 * Neuer oder geloeschter Key: Altes verwerfen und sofort pruefen.
	 *
	 * @return void
	 */
	public static function on_key_changed() {
		delete_option( self::OPTION_STATE );
		delete_transient( Click_A_Tree_Impact::CACHE_KEY );
		self::check();
	}

	/**
	 * Stuendliche Pruefung einplanen, solange ein Key hinterlegt ist. Der erste Lauf ist sofort
	 * faellig, damit auch Shops geprueft werden, die ihren Key vor diesem Update gespeichert haben.
	 *
	 * @return void
	 */
	public static function schedule() {
		$scheduled = wp_next_scheduled( self::CRON_HOOK );
		$has_key   = '' !== self::api_key();

		if ( $has_key && ! $scheduled ) {
			wp_schedule_event( time(), 'hourly', self::CRON_HOOK );
		} elseif ( ! $has_key && $scheduled ) {
			self::unschedule();
		}
	}

	/**
	 * Entfernt die geplante Pruefung (auch bei Deaktivierung).
	 *
	 * @return void
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Verkaufssperre an zentraler Stelle: ohne Verbindung oder in einer anderen Waehrung als Euro ist das Baum-Produkt nicht kaufbar.
	 *
	 * Das greift fuer Widget, Block, Store-API und direkte Links. Liegt schon ein Baum im Warenkorb,
	 * nimmt WooCommerce ihn mit einem Hinweis an die Kundin wieder heraus.
	 *
	 * @param bool       $purchasable Bisheriges Ergebnis.
	 * @param WC_Product $product     Produkt.
	 * @return bool
	 */
	public static function filter_purchasable( $purchasable, $product ) {
		if ( $purchasable && Click_A_Tree_Product::is_tree( $product ) ) {
			return Click_A_Tree_Rules::can_sell();
		}

		return $purchasable;
	}

	/**
	 * Hinweis an die Kundin, wenn der Baum aus dem Warenkorb genommen wurde.
	 *
	 * @return string
	 */
	protected static function removed_message() {
		return __( 'The tree has been removed from your order because tree planting is not available right now.', 'click-a-tree' );
	}

	/**
	 * Ersetzt den allgemeinen WooCommerce-Hinweis fuer das Baum-Produkt.
	 *
	 * @param string     $message Bisheriger Hinweis.
	 * @param WC_Product $product Entferntes Produkt.
	 * @return string
	 */
	public static function filter_removed_message( $message, $product ) {
		if ( ! Click_A_Tree_Product::is_tree( $product ) ) {
			return $message;
		}

		// Wortlaut merken: Die naechste Anfrage kann in einer anderen Sprache laufen (Profilsprache).
		$message = self::removed_message();

		if ( WC()->session ) {
			WC()->session->set( self::SESSION_NOTICE, $message );
		}

		return $message;
	}

	/**
	 * Block-Kasse: Den Hinweis verwerfen, sobald ihn ein Klick auf "Bestellen" als Fehler ausgeliefert hat.
	 *
	 * WooCommerce laesst ihn sonst bis zum Neuladen der Seite in der Sitzung und lehnt so lange jede
	 * weitere Bestellung ab, obwohl der Baum schon aus dem Warenkorb ist.
	 *
	 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Antwort.
	 * @param array                                            $handler  Route-Handler.
	 * @param WP_REST_Request                                  $request  Anfrage.
	 * @return mixed Unveraenderte Antwort.
	 */
	public static function forget_shown_notice( $response, $handler, $request ) {
		if (
			! $response instanceof WP_REST_Response || 409 !== $response->get_status() || 'POST' !== $request->get_method()
			|| ! preg_match( '#^/wc/store(/v\d+)?/checkout$#', $request->get_route() ) || ! WC()->session
		) {
			return $response;
		}

		$shown = (string) WC()->session->get( self::SESSION_NOTICE, '' );
		$data  = $response->get_data();

		// Nur wenn die Kundin genau diesen Hinweis jetzt sieht.
		if ( '' === $shown || ! isset( $data['message'] ) || false === strpos( $data['message'], $shown ) ) {
			return $response;
		}

		$notices = wc_get_notices();

		foreach ( $notices['error'] ?? array() as $key => $notice ) {
			if ( isset( $notice['notice'] ) && $shown === $notice['notice'] ) {
				unset( $notices['error'][ $key ] );
			}
		}

		if ( empty( $notices['error'] ) ) {
			unset( $notices['error'] );
		}

		wc_set_notices( $notices );

		return $response;
	}

	/**
	 * Prueft beim Oeffnen der Einstellungen, wenn die letzte Pruefung aelter als eine Stunde ist
	 * (WP-Cron kann im Shop abgeschaltet sein) oder der Pruefen-Link geklickt wurde.
	 *
	 * @return void
	 */
	public static function maybe_check_on_page() {
		$state = self::get_state();

		if ( null === $state || time() - (int) $state['checked_at'] > HOUR_IN_SECONDS ) {
			self::check();
			return;
		}

		if ( ! isset( $_GET['clickatree_check'], $_GET['_wpnonce'] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) );

		if ( wp_verify_nonce( $nonce, self::CHECK_NONCE ) && current_user_can( Click_A_Tree_Settings::CAPABILITY ) ) {
			self::check();
		}
	}

	/**
	 * Rendert den Verbindungsstatus fuer die Einstellungsseite.
	 *
	 * @return void
	 */
	public static function render_status() {
		$state = self::get_state();
		$type  = 'warning';
		$block = Click_A_Tree_Rules::blocked_reason();

		if ( '' !== $block ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( $block ) . '</p></div>';
		}

		if ( '' === self::api_key() ) {
			$text = __( 'Not connected. Trees appear in your cart and checkout once you have stored a valid API key.', 'click-a-tree' );
		} elseif ( null === $state ) {
			$text = __( 'The connection has not been checked yet. Trees appear in your cart and checkout once the check succeeds.', 'click-a-tree' );
		} elseif ( self::STATUS_OK === $state['status'] ) {
			$type = 'success';
			$text = '' === $block
				? __( 'Connected. Trees are offered in your cart and checkout.', 'click-a-tree' )
				: __( 'Connected.', 'click-a-tree' );
		} elseif ( self::STATUS_REJECTED === $state['status'] ) {
			$type = 'error';
			$text = sprintf(
				/* translators: %s: shop URL. */
				__( 'Not connected: Click A Tree did not accept this API key for %s. Please check the key and that your server clock is correct. If the address of your shop has changed, please tell Click A Tree the new one. No trees are offered until the connection works.', 'click-a-tree' ),
				self::shop_url()
			);
		} else {
			$type = 'error';
			$text = sprintf(
				/* translators: %s: error message. */
				__( 'Not connected: Click A Tree could not be reached (%s). No trees are offered until the connection works. The plugin checks again every hour.', 'click-a-tree' ),
				$state['message']
			);
		}

		echo '<div class="notice notice-' . esc_attr( $type ) . ' inline"><p>' . esc_html( $text );

		if ( null !== $state ) {
			echo ' ';
			printf(
				/* translators: %s: date and time of the last connection check. */
				esc_html__( 'Last checked: %s', 'click-a-tree' ),
				esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $state['checked_at'] ) )
			);
		}

		if ( '' !== self::api_key() ) {
			$url = wp_nonce_url(
				admin_url( 'admin.php?page=' . Click_A_Tree_Settings::PAGE_SLUG . '&clickatree_check=1' ),
				self::CHECK_NONCE
			);
			echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Check connection now', 'click-a-tree' ) . '</a>';
		}

		echo '</p></div>';

		$open = count( Click_A_Tree_Fulfillment::open_order_ids() );

		if ( $open ) {
			echo '<div class="notice notice-warning inline"><p>';
			echo esc_html(
				sprintf(
					/* translators: %d: number of orders. */
					_n(
						'%d paid order with trees is waiting to be reported to Click A Tree. The plugin does this automatically, at the latest one hour after the connection works again. The reason is in the order notes.',
						'%d paid orders with trees are waiting to be reported to Click A Tree. The plugin does this automatically, at the latest one hour after the connection works again. The reason is in the order notes.',
						$open,
						'click-a-tree'
					),
					$open
				)
			);
			echo '</p></div>';
		}
	}
}
