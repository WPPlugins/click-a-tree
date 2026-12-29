<?php
/**
 * Baum-Meldung an den Click-A-Tree-Server.
 *
 * Sobald eine Bestellung bezahlt ist (Status processing/completed), stellt das Plugin eine Aufgabe in
 * den Action Scheduler von WooCommerce, die Kasse wartet also nie auf den Server. Die Aufgabe meldet
 * die Baeume per HMAC-signiertem POST. Klappt das nicht, bleibt die Position als offen markiert, und
 * jede erfolgreiche Verbindungspruefung (stuendlich) stellt alle offenen Bestellungen neu ein.
 * Doppelte Meldungen erkennt der Server am Hash der Bestellung. Der Ziel-Endpoint ist konfigurierbar
 * (Konstante + Filter), damit gegen einen Mock getestet werden kann.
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
	 * Order-Meta: Code des letzten Fehlers (HTTP-Status, 0 ohne Antwort, "offline" ohne Verbindung).
	 * Bewusst nicht der Text, der wechselt mit Sprache und Antwortzeit. Dieselbe Notiz entsteht so nur einmal.
	 */
	const META_ERROR = '_clickatree_report_error';

	/**
	 * Order-Meta: Klartext hinter dem Bestell-Hash ("Shop-Adresse|Bestellzeitpunkt|Bestell-ID"), festgehalten vor dem ersten
	 * Senden. Zieht der Shop danach um oder wechselt auf https, erkennt der Server die Bestellung wieder.
	 */
	const META_REF = '_clickatree_order_ref';

	/**
	 * Order-Meta: Zahl der Baeume, von denen Click A Tree oder der Haendler weiss. Werden es nach der Meldung
	 * mehr, bekommt der Haendler eine Notiz.
	 */
	const META_TREES = '_clickatree_known_trees';

	/**
	 * Option: eigene Bestellstatus, die der Haendler als bezahlt eingestuft hat (ohne "wc-").
	 */
	const OPTION_PAID_STATUSES = 'clickatree_paid_statuses';

	/**
	 * Meta an der Baum-Position: "new" (noch nicht bezahlt), "open" (bezahlt, Meldung steht aus) oder
	 * "reported" (erledigt). Entsteht mit der Position, darum bleibt der Baum auch erkennbar, wenn das
	 * Produkt spaeter geloescht oder das Plugin zeitweise aus ist.
	 */
	const ITEM_META     = '_clickatree_tree';
	const ITEM_NEW      = 'new';
	const ITEM_OPEN     = 'open';
	const ITEM_REPORTED = 'reported';

	/**
	 * In diesen Status wird nicht gemeldet, auch wenn die Bestellung schon einmal bezahlt war. Jeder
	 * andere zaehlt, denn Versand-Plugins setzen nach der Zahlung oft einen eigenen Status.
	 */
	const BLOCKED_STATUSES = array( 'pending', 'on-hold', 'cancelled', 'refunded', 'failed', 'checkout-draft', 'auto-draft', 'draft', 'trash' );

	/**
	 * Aufgabe im Action Scheduler (Argument: Bestell-ID).
	 */
	const JOB_HOOK = 'clickatree_report_order';

	/**
	 * Bestell-Aktion im Admin.
	 */
	const ORDER_ACTION = 'clickatree_report';

	/**
	 * Signatur-Header.
	 */
	const SIGNATURE_HEADER = 'X-Clickatree-Signature';

	/**
	 * Standard-Endpoint (Platzhalter; echte URL kommt vom CAT-Backend, per Konstante/Filter setzbar).
	 */
	const DEFAULT_ENDPOINT = 'https://api.clickatree.com/woo/trees';

	/**
	 * Bestellung, deren Zahlung WooCommerce gerade abschliesst.
	 *
	 * @var int
	 */
	protected static $paying = 0;

	/**
	 * Haengt die Hooks ein.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_before_order_item_object_save', array( __CLASS__, 'mark_item' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_paid' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_paid' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 10, 3 );
		add_action( 'add_option_' . self::OPTION_PAID_STATUSES, array( __CLASS__, 'enqueue_open_orders' ), 10, 0 );
		add_action( 'update_option_' . self::OPTION_PAID_STATUSES, array( __CLASS__, 'enqueue_open_orders' ), 10, 0 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_reversed' ) );
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'on_reversed' ) );
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'on_reversed' ) );
		add_action( 'woocommerce_order_status_pending', array( __CLASS__, 'on_reversed' ) );
		add_action( 'woocommerce_order_status_on-hold', array( __CLASS__, 'on_reversed' ) );
		add_action( 'woocommerce_refund_deleted', array( __CLASS__, 'on_refund_deleted' ), 10, 2 );
		// Ab WooCommerce 11.3, auch beim Loeschen ueber die REST-Schnittstelle. Hier kommt die Bestellung zuerst.
		add_action( 'woocommerce_order_refund_deleted', array( __CLASS__, 'reopen' ) );
		// Dasselbe fuer aeltere Versionen.
		add_action( 'woocommerce_rest_delete_shop_order_refund_object', array( __CLASS__, 'on_refund_deleted_rest' ) );
		// Ein Zahlungsanbieter meldet die Zahlung, auch wenn ein Plugin die Bestellung dabei in einen eigenen Status setzt.
		add_action( 'woocommerce_pre_payment_complete', array( __CLASS__, 'before_payment_complete' ) );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_paid' ) );
		add_action( self::JOB_HOOK, array( __CLASS__, 'report' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'add_order_action' ), 10, 2 );
		add_action( 'woocommerce_order_action_' . self::ORDER_ACTION, array( __CLASS__, 'report_now' ) );
		add_filter( 'woocommerce_hidden_order_itemmeta', array( __CLASS__, 'hide_item_meta' ) );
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
	 * Markiert eine neue Baum-Position.
	 *
	 * @param WC_Order_Item $item Position, die gleich gespeichert wird.
	 * @return void
	 */
	public static function mark_item( $item ) {
		if ( ! $item->get_id() && '' === (string) $item->get_meta( self::ITEM_META ) && self::is_tree_item( $item ) ) {
			$item->update_meta_data( self::ITEM_META, self::ITEM_NEW );

			if ( Click_A_Tree_Rules::is_untaxed() ) {
				$item->update_meta_data( Click_A_Tree_Rules::ITEM_META_UNTAXED, 'yes' );
			}
		}
	}

	/**
	 * Blendet die Markierung in der Bestellansicht aus.
	 *
	 * @param string[] $keys Ausgeblendete Meta-Schluessel.
	 * @return string[]
	 */
	public static function hide_item_meta( $keys ) {
		$keys[] = self::ITEM_META;
		$keys[] = Click_A_Tree_Rules::ITEM_META_UNTAXED;

		return $keys;
	}

	/**
	 * Ist die Position ein Baum? Erkannt am Produkt oder an der Markierung.
	 *
	 * @param WC_Order_Item $item Position.
	 * @return bool
	 */
	public static function is_tree_item( $item ) {
		if ( ! $item instanceof WC_Order_Item_Product ) {
			return false;
		}

		return Click_A_Tree_Product::is_tree_id( $item->get_product_id() ) || '' !== (string) $item->get_meta( self::ITEM_META );
	}

	/**
	 * Baum-Positionen einer Bestellung.
	 *
	 * @param WC_Order $order Bestellung.
	 * @return WC_Order_Item_Product[]
	 */
	protected static function tree_items( $order ) {
		return array_filter( $order->get_items(), array( __CLASS__, 'is_tree_item' ) );
	}

	/**
	 * Setzt die Markierung aller Baum-Positionen einer Bestellung.
	 *
	 * @param WC_Order $order Bestellung.
	 * @param string   $state Eine der ITEM_-Konstanten.
	 * @return void
	 */
	protected static function set_item_state( $order, $state ) {
		foreach ( self::tree_items( $order ) as $item ) {
			wc_update_order_item_meta( $item->get_id(), self::ITEM_META, $state );
		}
	}

	/**
	 * Ist diese Bestellung gemeldet? Eine kopierte Bestellung traegt die Vermerke der alten, erkennbar an
	 * deren Bestell-ID, und ist es nicht.
	 *
	 * @param WC_Order $order Bestellung.
	 * @return bool
	 */
	protected static function is_reported( $order ) {
		$ref = (string) $order->get_meta( self::META_REF );

		return $order->get_meta( self::META_REPORTED ) && ( '' === $ref || self::is_own_ref( $order, $ref ) );
	}

	/**
	 * Gehoert der gespeicherte Klartext zu dieser Bestellung?
	 *
	 * @param WC_Order $order Bestellung.
	 * @param string   $ref   Wert aus META_REF.
	 * @return bool
	 */
	protected static function is_own_ref( $order, $ref ) {
		$suffix = '|' . $order->get_id();

		return substr( $ref, -strlen( $suffix ) ) === $suffix;
	}

	/**
	 * Baeume der Bestellung ohne die erstatteten. WooCommerce liefert die erstattete Menge negativ, darum abs().
	 *
	 * @param WC_Order $order Bestellung.
	 * @return int
	 */
	protected static function count_trees( $order ) {
		$trees = 0;

		foreach ( self::tree_items( $order ) as $item ) {
			$trees += (int) $item->get_quantity() - (int) abs( $order->get_qty_refunded_for_item( $item->get_id() ) );
		}

		return $trees;
	}

	/**
	 * Enthaelt die Bestellung Baeume, die noch nicht gemeldet sind?
	 *
	 * @param mixed $order Bestellung.
	 * @return bool
	 */
	protected static function is_unreported( $order ) {
		return $order instanceof WC_Order && ! self::is_reported( $order ) && self::tree_items( $order );
	}

	/**
	 * Muessen Baeume dieser Bestellung jetzt gemeldet werden? Dieselbe Regel wie in open_order_ids().
	 *
	 * @param mixed $order Bestellung.
	 * @return bool
	 */
	protected static function is_open( $order ) {
		if ( ! self::is_unreported( $order ) ) {
			return false;
		}

		foreach ( self::tree_items( $order ) as $item ) {
			$state = $item->get_meta( self::ITEM_META );

			if ( self::ITEM_OPEN === $state ? ! $order->has_status( self::BLOCKED_STATUSES ) : self::ITEM_REPORTED !== $state && ( $order->is_paid() || $order->has_status( self::paid_statuses() ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Status, in denen eine Bestellung als bezahlt gilt: die von WooCommerce und die vom Haendler gewaehlten.
	 *
	 * @return string[]
	 */
	public static function paid_statuses() {
		$chosen = array_filter( (array) get_option( self::OPTION_PAID_STATUSES, array() ), 'is_string' );

		return array_values( array_unique( array_merge( wc_get_is_paid_statuses(), array_diff( $chosen, self::BLOCKED_STATUSES ) ) ) );
	}

	/**
	 * Eigene Bestellstatus des Shops, bei denen WooCommerce nicht weiss, ob bezahlt ist.
	 *
	 * @return array Status ohne "wc-" => Name.
	 */
	public static function custom_statuses() {
		$statuses = array();

		foreach ( wc_get_order_statuses() as $key => $label ) {
			$status = 0 === strpos( $key, 'wc-' ) ? substr( $key, 3 ) : $key;

			if ( ! in_array( $status, array_merge( self::BLOCKED_STATUSES, wc_get_is_paid_statuses() ), true ) ) {
				$statuses[ $status ] = $label;
			}
		}

		return $statuses;
	}

	/**
	 * Sprung in einen eigenen Status, ohne dass die Bestellung vorher "in Bearbeitung" war, etwa eine
	 * Ueberweisung von "wartend" direkt auf "versendet". Gilt der Status als bezahlt, wird gemeldet. Sonst
	 * bekommt der Haendler eine Notiz: Beim Kauf auf Rechnung geht die Ware vor der Zahlung raus, darum
	 * raet das Plugin nicht.
	 *
	 * @param int    $order_id Bestell-ID.
	 * @param string $from     Bisheriger Status.
	 * @param string $to       Neuer Status.
	 * @return void
	 */
	public static function on_status_changed( $order_id, $from, $to ) {
		if ( in_array( $to, array_merge( array( 'processing', 'completed' ), self::BLOCKED_STATUSES ), true ) ) {
			return;
		}

		if ( in_array( $to, self::paid_statuses(), true ) ) {
			self::on_paid( $order_id );
			return;
		}

		// Die Zahlung laeuft gerade durch, gleich danach folgt on_paid().
		if ( (int) $order_id === self::$paying ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( in_array( $from, array( 'pending', 'on-hold', 'failed', 'cancelled' ), true ) && self::is_unreported( $order ) ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: name of the order status. */
					__( 'Click A Tree: the trees have not been reported, because the plugin does not know whether an order with the status "%s" is paid. You can set this under WooCommerce > Click A Tree, or report this order with the order action.', 'click-a-tree' ),
					wc_get_order_status_name( $to )
				)
			);
		}
	}

	/**
	 * Bezahlte Bestellung: Meldung einreihen. Ein anderes Plugin kann den Status im selben Moment schon
	 * weitergesetzt haben, etwa auf "versendet" (melden) oder auf storniert (nicht melden).
	 *
	 * @param int $order_id Bestell-ID.
	 * @return void
	 */
	public static function on_paid( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( self::is_unreported( $order ) && ! $order->has_status( self::BLOCKED_STATUSES ) ) {
			self::set_item_state( $order, self::ITEM_OPEN );
			self::enqueue( $order->get_id() );
		} elseif ( $order instanceof WC_Order && self::is_reported( $order ) ) {
			self::note_added_trees( $order );
		}
	}

	/**
	 * Merkt sich, dass WooCommerce die Zahlung dieser Bestellung gerade abschliesst.
	 *
	 * @param int $order_id Bestell-ID.
	 * @return void
	 */
	public static function before_payment_complete( $order_id ) {
		self::$paying = (int) $order_id;
	}

	/**
	 * Baeume, die nach der Meldung dazukamen, meldet das Plugin nicht. Der Haendler erfaehrt es einmal.
	 *
	 * @param WC_Order $order Gemeldete Bestellung.
	 * @return void
	 */
	protected static function note_added_trees( $order ) {
		$known = $order->get_meta( self::META_TREES );
		$added = '' === (string) $known ? 0 : self::count_trees( $order ) - (int) $known;

		if ( $added < 1 ) {
			return;
		}

		$order->update_meta_data( self::META_TREES, (int) $known + $added );
		$order->save();
		$order->add_order_note(
			sprintf(
				/* translators: %d: number of trees. */
				_n(
					'Click A Tree: %d tree was added after this order had been reported and has not been reported. Please contact Click A Tree so that it gets planted.',
					'Click A Tree: %d trees were added after this order had been reported and have not been reported. Please contact Click A Tree so that they get planted.',
					$added,
					'click-a-tree'
				),
				$added
			)
		);
	}

	/**
	 * Storniert, erstattet, fehlgeschlagen oder wieder unbezahlt: gilt nicht mehr als bezahlt, bis die
	 * naechste Zahlung kommt. Sonst wuerde ein spaeterer eigener Status ("archiviert") sie doch melden.
	 *
	 * @param int $order_id Bestell-ID.
	 * @return void
	 */
	public static function on_reversed( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( self::is_unreported( $order ) ) {
			self::set_item_state( $order, self::ITEM_NEW );
		}
	}

	/**
	 * Erstattung geloescht: Baeume, die deshalb nicht gemeldet wurden, sind wieder offen.
	 *
	 * @param int $refund_id Erstattungs-ID.
	 * @param int $order_id  Bestell-ID.
	 * @return void
	 */
	public static function on_refund_deleted( $refund_id, $order_id ) {
		self::reopen( $order_id );
	}

	/**
	 * Erstattung ueber die REST-Schnittstelle geloescht.
	 *
	 * @param WC_Order_Refund $refund Geloeschte Erstattung.
	 * @return void
	 */
	public static function on_refund_deleted_rest( $refund ) {
		if ( $refund instanceof WC_Order_Refund ) {
			self::reopen( $refund->get_parent_id() );
		}
	}

	/**
	 * Reiht eine Bestellung wieder ein, die nur wegen ihrer Erstattung als erledigt galt. Eine unbezahlte
	 * Bestellung bleibt unbezahlt.
	 *
	 * @param int $order_id Bestell-ID.
	 * @return void
	 */
	public static function reopen( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! self::is_unreported( $order ) ) {
			return;
		}

		foreach ( self::tree_items( $order ) as $item ) {
			if ( self::ITEM_REPORTED === $item->get_meta( self::ITEM_META ) ) {
				self::on_paid( $order_id );
				return;
			}
		}
	}

	/**
	 * Stellt die Meldung einer Bestellung in den Action Scheduler, sofern sie dort nicht schon wartet.
	 *
	 * @param int $order_id Bestell-ID.
	 * @return void
	 */
	protected static function enqueue( $order_id ) {
		$args = array( (int) $order_id );

		if ( ! as_has_scheduled_action( self::JOB_HOOK, $args ) ) {
			as_enqueue_async_action( self::JOB_HOOK, $args );
		}
	}

	/**
	 * IDs aller bezahlten Bestellungen mit offenen Baeumen. "new" in einem Bezahlt-Status heisst: Das
	 * Plugin war aus, als bezahlt wurde.
	 *
	 * @return int[]
	 */
	public static function open_order_ids() {
		return array_map( 'intval', array_keys( self::find_orders( self::paid_statuses() ) ) );
	}

	/**
	 * Wie viele Bestellungen mit nicht gemeldeten Baeumen in welchem noch nicht eingestuften Status stehen.
	 *
	 * @return int[] Status ohne "wc-" => Anzahl.
	 */
	public static function undecided_counts() {
		$undecided = array_diff( array_keys( self::custom_statuses() ), self::paid_statuses() );

		if ( ! $undecided ) {
			return array();
		}

		$found = array_map(
			function ( $status ) {
				return 0 === strpos( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
			},
			self::find_orders( $undecided )
		);

		// Schon als bezahlt vermerkte Bestellungen werden ohnehin gemeldet.
		return array_count_values( array_diff_key( $found, array_flip( self::open_order_ids() ) ) );
	}

	/**
	 * Bestellungen, deren Baeume bezahlt ("open") sind oder die unbezahlt markiert ("new") in einem der
	 * genannten Status stehen.
	 *
	 * @param string[] $statuses Status ohne "wc-".
	 * @return string[] Bestell-ID => Status, wie er in der Datenbank steht.
	 */
	protected static function find_orders( $statuses ) {
		global $wpdb;

		$hpos     = \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$paid     = self::status_keys( $statuses );
		$blocked  = self::status_keys( self::BLOCKED_STATUSES );
		$status   = $hpos ? 'status' : 'post_status';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- keine WooCommerce-Funktion sucht nach Positions-Meta; die Platzhalterliste besteht nur aus %s.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT DISTINCT i.order_id, o.%i AS order_status FROM %i m
				INNER JOIN %i i ON i.order_item_id = m.order_item_id
				INNER JOIN %i o ON o.id = i.order_id
				WHERE m.meta_key = %s AND %i = %s AND (
					( m.meta_value = %s AND %i NOT IN (' . implode( ',', array_fill( 0, count( $blocked ), '%s' ) ) . ') )
					OR ( m.meta_value = %s AND %i IN (' . implode( ',', array_fill( 0, count( $paid ), '%s' ) ) . ') )
				)',
				array_merge(
					array(
						$status,
						$wpdb->prefix . 'woocommerce_order_itemmeta',
						$wpdb->prefix . 'woocommerce_order_items',
						$hpos ? $wpdb->prefix . 'wc_orders' : $wpdb->posts,
						self::ITEM_META,
						$hpos ? 'type' : 'post_type',
						'shop_order',
						self::ITEM_OPEN,
						$status,
					),
					$blocked,
					array( self::ITEM_NEW, $status ),
					$paid
				)
			)
		);
		// phpcs:enable

		return wp_list_pluck( $rows, 'order_status', 'order_id' );
	}

	/**
	 * Status so, wie sie in der Datenbank stehen: mit "wc-", Papierkorb und Entwuerfe ohne.
	 *
	 * @param string[] $statuses Status ohne Vorsatz.
	 * @return string[]
	 */
	protected static function status_keys( $statuses ) {
		$keys = array();

		foreach ( $statuses as $status ) {
			$keys[] = $status;
			$keys[] = 'wc-' . $status;
		}

		return $keys;
	}

	/**
	 * Reiht alle offenen Bestellungen ein. Laeuft nach jeder erfolgreichen Verbindungspruefung und wenn der
	 * Haendler einen Status neu einstuft.
	 *
	 * @return void
	 */
	public static function enqueue_open_orders() {
		array_map( array( __CLASS__, 'enqueue' ), self::open_order_ids() );
	}

	/**
	 * Entfernt wartende Meldungen (Deaktivierung). Die Bestellungen bleiben offen und werden nach der
	 * naechsten Aktivierung wieder eingereiht.
	 *
	 * @return void
	 */
	public static function unschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::JOB_HOOK );
		}
	}

	/**
	 * Bietet die Meldung in der Bestellung unter "Bestellaktionen" an.
	 *
	 * @param array         $actions Aktionen.
	 * @param WC_Order|null $order   Bestellung.
	 * @return array
	 */
	public static function add_order_action( $actions, $order = null ) {
		if ( self::can_report_now( $order ) ) {
			$actions[ self::ORDER_ACTION ] = __( 'Report trees to Click A Tree now', 'click-a-tree' );
		}

		return $actions;
	}

	/**
	 * Darf der Haendler die Meldung selbst ausloesen? Auch in einem Status, bei dem das Plugin nicht weiss,
	 * ob bezahlt ist: Dann entscheidet er es mit dem Klick.
	 *
	 * @param mixed $order Bestellung.
	 * @return bool
	 */
	protected static function can_report_now( $order ) {
		if ( ! self::is_unreported( $order ) || $order->has_status( self::BLOCKED_STATUSES ) ) {
			return false;
		}

		foreach ( self::tree_items( $order ) as $item ) {
			if ( self::ITEM_REPORTED !== $item->get_meta( self::ITEM_META ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Bestell-Aktion: Verbindung pruefen und sofort melden.
	 *
	 * @param WC_Order $order Bestellung.
	 * @return void
	 */
	public static function report_now( $order ) {
		if ( ! self::can_report_now( $order ) ) {
			return;
		}

		self::set_item_state( $order, self::ITEM_OPEN );
		Click_A_Tree_Connection::check();
		self::report( $order->get_id(), true );
	}

	/**
	 * Meldet die Baeume einer Bestellung an CAT, sofern noch nicht geschehen.
	 *
	 * @param int  $order_id Bestell-ID.
	 * @param bool $manual   Vom Haendler ausgeloest: Er bekommt in jedem Fall eine Notiz.
	 * @return void
	 */
	public static function report( $order_id, $manual = false ) {
		$order = wc_get_order( $order_id );

		if ( ! self::is_open( $order ) ) {
			// Lauf nach der Meldung abgebrochen: Markierung nachziehen.
			if ( $order instanceof WC_Order && self::is_reported( $order ) ) {
				self::set_item_state( $order, self::ITEM_REPORTED );
			}

			return;
		}

		// Ohne gepruefte Verbindung nicht senden. Die naechste erfolgreiche Pruefung reiht neu ein.
		if ( ! Click_A_Tree_Connection::is_ready() ) {
			self::note_failure( $order, 'offline', __( 'no working connection', 'click-a-tree' ), $manual );
			return;
		}

		// Der Server rechnet nur in Euro. Das aendert sich an der Bestellung nicht mehr, darum kein neuer Versuch.
		if ( Click_A_Tree_Rules::CURRENCY !== $order->get_currency() ) {
			if ( 'currency' !== $order->get_meta( self::META_ERROR ) ) {
				$order->update_meta_data( self::META_ERROR, 'currency' );
				$order->save();
				$order->add_order_note( __( 'Click A Tree: the trees could not be reported because the order is not in euros. Please contact Click A Tree so that they get planted.', 'click-a-tree' ) );
			}

			self::set_item_state( $order, self::ITEM_REPORTED );
			return;
		}

		$api_key = Click_A_Tree_Connection::api_key();
		$trees   = self::count_trees( $order );
		$amount  = 0.0;

		foreach ( self::tree_items( $order ) as $item ) {
			// Vor der Meldung Erstattetes abziehen.
			$total = (float) $item->get_total() - abs( (float) $order->get_total_refunded_for_item( $item->get_id() ) );

			// Der Betrag wird netto gemeldet, der Aufschlag in Shops ohne Steuer zaehlt nicht dazu.
			$amount += $item->get_meta( Click_A_Tree_Rules::ITEM_META_UNTAXED ) ? $total / ( 1 + Click_A_Tree_Rules::INVOICE_TAX_PERCENT / 100 ) : $total;
		}

		// Alle Baeume erstattet: nichts zu melden, die Bestellung wartet nicht mehr.
		if ( $trees < 1 ) {
			self::set_item_state( $order, self::ITEM_REPORTED );
			return;
		}

		$body = wp_json_encode(
			array(
				'shop'       => Click_A_Tree_Connection::shop_url(),
				'order_hash' => hash( 'sha256', self::order_ref( $order ) ),
				'trees'      => $trees,
				'amount'     => round( $amount, wc_get_price_decimals() ),
				'currency'   => $order->get_currency(),
			)
		);

		$response = wp_remote_post(
			self::get_endpoint(),
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type'         => 'application/json',
					self::SIGNATURE_HEADER => hash_hmac( 'sha256', $body, $api_key ),
				),
				'body'    => $body,
			)
		);

		$code  = (int) wp_remote_retrieve_response_code( $response );
		$reply = json_decode( wp_remote_retrieve_body( $response ), true );

		// Ein 200 allein beweist nichts (z. B. Hinweisseite eines Hosters), der Server bestaetigt mit "ok".
		if ( $code < 200 || $code >= 300 || empty( $reply['ok'] ) ) {
			$error = is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . $code;

			// Nicht weiter verkaufen, bis die naechste Pruefung klappt. 400 betrifft nur diese Bestellung,
			// und dieselbe Bestellung sperrt mit demselben Fehler nicht jede Stunde von Neuem.
			if ( self::note_failure( $order, (string) $code, $error, $manual ) && 400 !== $code ) {
				Click_A_Tree_Connection::record_failure( $api_key, $code, $error );
			}

			return;
		}

		$order->update_meta_data( self::META_REPORTED, current_time( 'mysql' ) );
		$order->update_meta_data( self::META_TREES, $trees );
		$order->delete_meta_data( self::META_ERROR );
		$order->save();
		self::set_item_state( $order, self::ITEM_REPORTED );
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
	}

	/**
	 * Klartext hinter dem Bestell-Hash. Beim ersten Mal gespeichert, danach immer derselbe. Eine kopierte
	 * Bestellung traegt den Wert der alten und bekommt einen eigenen. Der Bestellzeitpunkt unterscheidet
	 * Bestellungen mit derselben ID, etwa wenn der Shop unter seiner Adresse neu aufgesetzt wurde.
	 *
	 * @param WC_Order $order Bestellung.
	 * @return string
	 */
	protected static function order_ref( $order ) {
		$ref = (string) $order->get_meta( self::META_REF );

		if ( ! self::is_own_ref( $order, $ref ) ) {
			$created = $order->get_date_created( 'edit' );
			$ref     = Click_A_Tree_Connection::shop_url() . '|' . ( $created ? $created->getTimestamp() : 0 ) . '|' . $order->get_id();
			$order->update_meta_data( self::META_REF, $ref );
			$order->save();
		}

		return $ref;
	}

	/**
	 * Haelt fest, warum die Meldung noch aussteht. Eine Notiz entsteht nur, wenn sich der Grund aendert
	 * oder der Haendler die Meldung selbst ausgeloest hat.
	 *
	 * @param WC_Order $order  Bestellung.
	 * @param string   $code   Fehlercode, siehe META_ERROR.
	 * @param string   $error  Grund fuer die Notiz.
	 * @param bool     $manual Vom Haendler ausgeloest.
	 * @return bool True, wenn der Grund neu ist.
	 */
	protected static function note_failure( $order, $code, $error, $manual ) {
		$is_new = $code !== (string) $order->get_meta( self::META_ERROR );

		if ( $is_new ) {
			$order->update_meta_data( self::META_ERROR, $code );
			$order->save();
		}

		if ( $is_new || $manual ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: reason, e.g. an error message. */
					__( 'Click A Tree: the trees could not be reported yet (%s). The plugin keeps trying every hour.', 'click-a-tree' ),
					$error
				)
			);
		}

		return $is_new;
	}
}
