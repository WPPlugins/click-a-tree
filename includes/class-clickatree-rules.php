<?php
/**
 * Preis- und Verkaufsregeln.
 *
 * Der eingestellte Baumpreis ist netto, die Steuer kommt oben drauf, auch in Shops mit Bruttopreisen.
 * Er liegt nie unter dem Preis, den Click A Tree dem Haendler berechnet. Baeume gibt es nur in Euro,
 * nur in ganzen Zahlen und ohne Gutschein-Rabatt.
 *
 * @package ClickATree
 */

// Kein Direktzugriff.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Preis- und Verkaufsregeln.
 */
class Click_A_Tree_Rules {

	/**
	 * Option mit dem Haendlerpreis pro Baum (netto, EUR), wie ihn der Server zuletzt genannt hat.
	 */
	const OPTION_TREE_COST = 'clickatree_tree_cost';

	/**
	 * Haendlerpreis, solange der Server keinen genannt hat.
	 */
	const DEFAULT_COST = 4.5;

	/**
	 * Einzige Waehrung, in der Baeume verkauft und gemeldet werden.
	 */
	const CURRENCY = 'EUR';

	/**
	 * Steuersatz auf der Rechnung von Click A Tree. Ein Shop, der keine Steuer berechnet, zahlt sie aus
	 * dem Verkaufspreis, darum kommt sie dort als fester Aufschlag dazu.
	 */
	const INVOICE_TAX_PERCENT = 19;

	/**
	 * Hoechstmenge pro Bestellung, wie in der Shopify-App.
	 */
	const MAX_TREES = 99;

	/**
	 * Ab dieser Version kann WooCommerce einzelne Positionen von Gutscheinen ausnehmen
	 * (woocommerce_coupon_get_items_to_apply).
	 */
	const MIN_WC_VERSION = '8.8.0';

	/**
	 * Markierung an der Bestellposition: Der Preis enthaelt den Aufschlag statt einer Steuer.
	 */
	const ITEM_META_UNTAXED = '_clickatree_untaxed';

	/**
	 * Haengt die Hooks ein.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'woocommerce_product_get_price', array( __CLASS__, 'filter_price' ), 999, 2 );
		add_filter( 'woocommerce_product_get_regular_price', array( __CLASS__, 'filter_price' ), 999, 2 );
		add_filter( 'woocommerce_product_get_sale_price', array( __CLASS__, 'filter_sale_price' ), 999, 2 );
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'force_taxable' ) );

		add_filter( 'woocommerce_coupon_get_items_to_apply', array( __CLASS__, 'exclude_from_coupon' ), 999 );
		add_filter( 'woocommerce_coupon_is_valid', array( __CLASS__, 'reject_useless_coupon' ), 10, 3 );

		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate_add' ), 10, 3 );
		add_filter( 'woocommerce_update_cart_validation', array( __CLASS__, 'validate_update' ), 10, 4 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'validate_cart' ) );
		add_filter( 'woocommerce_quantity_input_max', array( __CLASS__, 'filter_max' ), 999, 2 );
		add_filter( 'woocommerce_store_api_product_quantity_maximum', array( __CLASS__, 'filter_max' ), 999, 2 );
		add_filter( 'woocommerce_store_api_product_quantity_multiple_of', array( __CLASS__, 'filter_step' ), 999, 2 );
	}

	/**
	 * Warum in diesem Shop keine Baeume verkauft werden koennen, oder ein leerer Text.
	 *
	 * @return string
	 */
	public static function blocked_reason() {
		$currency = get_woocommerce_currency();

		if ( self::CURRENCY !== $currency ) {
			return sprintf(
				/* translators: %s: currency code, e.g. CHF. */
				__( 'Trees can only be sold in euros, but your shop uses %s. No trees are offered.', 'click-a-tree' ),
				$currency
			);
		}

		if ( version_compare( WC_VERSION, self::MIN_WC_VERSION, '<' ) ) {
			return sprintf(
				/* translators: %s: WooCommerce version number. */
				__( 'Trees need WooCommerce %s or newer. Please update WooCommerce. Until then, no trees are offered.', 'click-a-tree' ),
				self::MIN_WC_VERSION
			);
		}

		return '';
	}

	/**
	 * Duerfen gerade Baeume verkauft werden?
	 *
	 * @return bool
	 */
	public static function can_sell() {
		return Click_A_Tree_Connection::is_ready() && '' === self::blocked_reason();
	}

	/**
	 * Haendlerpreis pro Baum (netto, EUR).
	 *
	 * @return float
	 */
	public static function tree_cost() {
		return (float) get_option( self::OPTION_TREE_COST, self::DEFAULT_COST );
	}

	/**
	 * Uebernimmt den Haendlerpreis aus der Server-Antwort. Fehlt er, bleibt der bisherige.
	 *
	 * @param mixed $cost Wert aus der Antwort.
	 * @return void
	 */
	public static function store_cost( $cost ) {
		if ( is_numeric( $cost ) && $cost > 0 && (float) $cost !== self::tree_cost() ) {
			update_option( self::OPTION_TREE_COST, (float) $cost );
		}
	}

	/**
	 * Kleinster erlaubter Nettopreis: der Haendlerpreis, auf die Nachkommastellen des Shops aufgerundet.
	 *
	 * @return string
	 */
	public static function min_price() {
		$cost = self::tree_cost();
		$min  = wc_format_decimal( $cost, wc_get_price_decimals() );

		return (float) $min < $cost ? (string) ceil( $cost ) : $min;
	}

	/**
	 * Berechnet der Shop keine Steuer? Entweder ist sie abgeschaltet, oder es gibt weder fuer den Shop
	 * noch fuer die Kundin einen Satz ueber 0 %.
	 *
	 * @return bool
	 */
	public static function is_untaxed() {
		return ! wc_tax_enabled()
			|| ( ! array_sum( WC_Tax::calc_tax( 1, WC_Tax::get_base_tax_rates(), false ) ) && ! array_sum( WC_Tax::calc_tax( 1, WC_Tax::get_rates(), false ) ) );
	}

	/**
	 * Produktpreis so, wie WooCommerce ihn in diesem Shop erwartet: netto, bei Bruttopreisen mit Steuer.
	 * WooCommerce rechnet dieselbe Steuer wieder heraus, netto bleibt es also immer der eingestellte Preis.
	 *
	 * @return float
	 */
	public static function shop_price() {
		$net = (float) Click_A_Tree_Product::get_price();

		if ( self::is_untaxed() ) {
			return $net * ( 1 + self::INVOICE_TAX_PERCENT / 100 );
		}

		if ( ! wc_prices_include_tax() ) {
			return $net;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Filter von WooCommerce: gleicher Bruttopreis in jedem Land.
		$rates = apply_filters( 'woocommerce_adjust_non_base_location_prices', true ) ? WC_Tax::get_base_tax_rates() : WC_Tax::get_rates();

		return $net + array_sum( WC_Tax::calc_tax( $net, $rates, false ) );
	}

	/**
	 * Was eine Kundin am Standort des Shops pro Baum zahlt.
	 *
	 * @return float
	 */
	public static function customer_price() {
		if ( self::is_untaxed() ) {
			return self::shop_price();
		}

		$net = (float) Click_A_Tree_Product::get_price();

		return $net + array_sum( WC_Tax::calc_tax( $net, WC_Tax::get_base_tax_rates(), false ) );
	}

	/**
	 * Preis des Baum-Produkts. Gilt auch, wenn der Preis am Produkt selbst oder von einem
	 * Rabatt-Plugin geaendert wurde.
	 *
	 * @param mixed      $price   Bisheriger Preis.
	 * @param WC_Product $product Produkt.
	 * @return mixed
	 */
	public static function filter_price( $price, $product ) {
		return Click_A_Tree_Product::is_tree( $product ) ? wc_format_decimal( self::shop_price(), 6 ) : $price;
	}

	/**
	 * Fuer den Baum gibt es keinen Angebotspreis.
	 *
	 * @param mixed      $price   Bisheriger Angebotspreis.
	 * @param WC_Product $product Produkt.
	 * @return mixed
	 */
	public static function filter_sale_price( $price, $product ) {
		return Click_A_Tree_Product::is_tree( $product ) ? '' : $price;
	}

	/**
	 * Der Baum ist immer zum normalen Satz steuerpflichtig, auch wenn das Produkt anders gespeichert wird.
	 *
	 * @param WC_Product $product Produkt, das gleich gespeichert wird.
	 * @return void
	 */
	public static function force_taxable( $product ) {
		if ( Click_A_Tree_Product::is_tree( $product ) ) {
			$product->set_tax_status( 'taxable' );
			$product->set_tax_class( '' );
		}
	}

	/**
	 * Ist die Position aus der Rabattberechnung ein Baum?
	 *
	 * @param object $item Position aus WC_Discounts (Warenkorb oder Bestellung).
	 * @return bool
	 */
	protected static function is_tree_discount_item( $item ) {
		return Click_A_Tree_Product::is_tree( $item->product )
			|| ( $item->object instanceof WC_Order_Item && Click_A_Tree_Fulfillment::is_tree_item( $item->object ) );
	}

	/**
	 * Nimmt Baeume von jedem Gutschein aus. Ein fester Betrag verteilt sich auf die uebrigen Artikel.
	 *
	 * @param object[] $items Positionen, auf die der Gutschein wirkt.
	 * @return object[]
	 */
	public static function exclude_from_coupon( $items ) {
		return array_values(
			array_filter(
				$items,
				function ( $item ) {
					return ! self::is_tree_discount_item( $item );
				}
			)
		);
	}

	/**
	 * Gilt der Gutschein fuer keinen Artikel ausser dem Baum, wird er abgelehnt. Sonst waere er ohne Wirkung verbraucht.
	 *
	 * @param bool         $valid     Bisheriges Ergebnis.
	 * @param WC_Coupon    $coupon    Gutschein.
	 * @param WC_Discounts $discounts Rabattberechnung.
	 * @return bool
	 * @throws Exception Meldung fuer die Kundin, WooCommerce faengt sie ab.
	 */
	public static function reject_useless_coupon( $valid, $coupon, $discounts = null ) {
		$items  = $valid && $discounts instanceof WC_Discounts ? $discounts->get_items() : array();
		$others = self::exclude_from_coupon( $items );

		if ( count( $others ) === count( $items ) ) {
			return $valid;
		}

		if ( $coupon->is_type( wc_get_product_coupon_types() ) ) {
			$others = array_filter(
				$others,
				function ( $item ) use ( $coupon ) {
					return $coupon->is_valid_for_product( $item->product, $item->object );
				}
			);
		}

		if ( ! $others ) {
			throw new Exception( esc_html__( 'Coupons cannot be used for trees.', 'click-a-tree' ) );
		}

		return $valid;
	}

	/**
	 * Warum diese Menge nicht bestellt werden kann, oder ein leerer Text.
	 *
	 * @param int|float $quantity Baeume in der Bestellung.
	 * @return string
	 */
	public static function quantity_error( $quantity ) {
		if ( (float) $quantity !== floor( (float) $quantity ) ) {
			return __( 'Only whole trees can be ordered.', 'click-a-tree' );
		}

		if ( $quantity > self::MAX_TREES ) {
			return sprintf(
				/* translators: %d: maximum number of trees. */
				__( 'You can add up to %d trees per order.', 'click-a-tree' ),
				self::MAX_TREES
			);
		}

		return '';
	}

	/**
	 * Zeigt den Mengenfehler als Hinweis.
	 *
	 * @param bool      $passed   Bisheriges Ergebnis.
	 * @param int|float $quantity Baeume in der Bestellung.
	 * @return bool
	 */
	protected static function validate_quantity( $passed, $quantity ) {
		$error = $passed ? self::quantity_error( $quantity ) : '';

		if ( '' !== $error ) {
			wc_add_notice( $error, 'error' );

			return false;
		}

		return $passed;
	}

	/**
	 * Menge pruefen, wenn der Baum in den Warenkorb gelegt wird.
	 *
	 * @param bool      $passed     Bisheriges Ergebnis.
	 * @param int       $product_id Produkt-ID.
	 * @param int|float $quantity   Zusaetzliche Menge.
	 * @return bool
	 */
	public static function validate_add( $passed, $product_id, $quantity ) {
		if ( ! Click_A_Tree_Product::is_tree_id( $product_id ) ) {
			return $passed;
		}

		return self::validate_quantity( $passed, $quantity + self::cart_quantity() );
	}

	/**
	 * Baeume im Warenkorb.
	 *
	 * @return int|float
	 */
	protected static function cart_quantity() {
		$quantity = 0;

		foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $item ) {
			$quantity += Click_A_Tree_Product::is_tree( $item['data'] ) ? $item['quantity'] : 0;
		}

		return $quantity;
	}

	/**
	 * Letzte Pruefung vor der Bestellung: Ein anderes Plugin kann die Menge direkt gesetzt haben.
	 *
	 * @return void
	 */
	public static function validate_cart() {
		self::validate_quantity( true, self::cart_quantity() );
	}

	/**
	 * Menge pruefen, wenn sie im Warenkorb geaendert wird.
	 *
	 * @param bool      $passed   Bisheriges Ergebnis.
	 * @param string    $key      Schluessel der Position.
	 * @param array     $item     Position.
	 * @param int|float $quantity Neue Menge.
	 * @return bool
	 */
	public static function validate_update( $passed, $key, $item, $quantity ) {
		return Click_A_Tree_Product::is_tree( $item['data'] ) ? self::validate_quantity( $passed, $quantity ) : $passed;
	}

	/**
	 * Hoechstmenge fuer Mengenfelder und die Block-Schnittstelle.
	 *
	 * @param int|float  $max     Bisherige Grenze (-1: keine).
	 * @param WC_Product $product Produkt.
	 * @return int|float
	 */
	public static function filter_max( $max, $product ) {
		return Click_A_Tree_Product::is_tree( $product ) ? self::MAX_TREES : $max;
	}

	/**
	 * Nur ganze Baeume in der Block-Schnittstelle.
	 *
	 * @param int|float  $step    Bisherige Schrittweite.
	 * @param WC_Product $product Produkt.
	 * @return int|float
	 */
	public static function filter_step( $step, $product ) {
		return Click_A_Tree_Product::is_tree( $product ) ? 1 : $step;
	}
}
