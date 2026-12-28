<?php
/**
 * Verwaltung des versteckten Baum-Produkts.
 *
 * Legt ein einzelnes, im Katalog verstecktes WooCommerce-Produkt an, das als Order-Line
 * fuer gepflanzte Baeume dient (Menge = Anzahl Baeume). Idempotent: es entsteht nie mehr
 * als ein Baum-Produkt.
 *
 * @package ClickATree
 */

// Kein Direktzugriff.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Baum-Produkt-Verwaltung.
 */
class Click_A_Tree_Product {

	/**
	 * Option, in der die Produkt-ID des Baum-Produkts liegt.
	 */
	const OPTION_PRODUCT_ID = 'clickatree_product_id';

	/**
	 * Option, in der der konfigurierte Preis pro Baum liegt.
	 */
	const OPTION_TREE_PRICE = 'clickatree_tree_price';

	/**
	 * Option: Das Plugin hat das Produkt bei der Deaktivierung auf Entwurf gesetzt.
	 */
	const OPTION_PAUSED = 'clickatree_product_paused';

	/**
	 * Standardpreis pro Baum (EUR), falls der Haendler nichts anderes setzt.
	 */
	const DEFAULT_PRICE = '5.00';

	/**
	 * Produkt-Meta-Flag, um das Baum-Produkt eindeutig zu markieren.
	 */
	const PRODUCT_FLAG = '_clickatree_tree_product';

	/**
	 * Liefert den konfigurierten Preis pro Baum (formatiert nach WC-Dezimalstellen).
	 *
	 * @return string
	 */
	public static function get_price() {
		$price = get_option( self::OPTION_TREE_PRICE, self::DEFAULT_PRICE );

		return wc_format_decimal( $price, wc_get_price_decimals() );
	}

	/**
	 * Liefert die gespeicherte Produkt-ID (0, wenn keine).
	 *
	 * @return int
	 */
	public static function get_product_id() {
		return absint( get_option( self::OPTION_PRODUCT_ID, 0 ) );
	}

	/**
	 * Liefert das Baum-Produkt-Objekt oder null, wenn es nicht (mehr) existiert.
	 *
	 * @return WC_Product|null
	 */
	public static function get_product() {
		$id = self::get_product_id();

		if ( ! $id || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}

		$product = wc_get_product( $id );

		return $product instanceof WC_Product ? $product : null;
	}

	/**
	 * Stellt sicher, dass genau ein verstecktes Baum-Produkt existiert.
	 *
	 * Idempotent: legt nur an, wenn noch keins existiert (oder das alte geloescht wurde).
	 * Wird bei Aktivierung und selbstheilend bei admin_init aufgerufen.
	 *
	 * @return int Produkt-ID (0, wenn WooCommerce fehlt).
	 */
	public static function ensure_product() {
		if ( self::get_product() ) {
			return self::get_product_id();
		}

		if ( ! class_exists( 'WC_Product_Simple' ) ) {
			return 0;
		}

		// Falls die Option verloren ging, aber bereits ein Baum-Produkt existiert (z. B. parallele
		// Requests oder geloeschte Option): wiederverwenden statt ein zweites anzulegen. Seltener
		// Wiederherstellungs-Pfad (nur ohne gueltige Produkt-ID-Option), auf einen Treffer begrenzt
		// und ohne Count-Query; das Ergebnis wird sofort wieder als Option gecacht.
		$existing = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- seltener Recovery-Pfad, 1 Treffer, danach als Option gecacht.
				'meta_key'       => self::PRODUCT_FLAG,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- s. o.
				'meta_value'     => 'yes',
			)
		);

		if ( ! empty( $existing ) ) {
			update_option( self::OPTION_PRODUCT_ID, (int) $existing[0] );

			return (int) $existing[0];
		}

		$product = new WC_Product_Simple();
		$product->set_name( __( 'Plant a tree', 'click-a-tree' ) );
		$product->set_status( 'publish' );
		$product->set_catalog_visibility( 'hidden' );
		$product->set_regular_price( self::get_price() );
		$product->set_virtual( true );
		$product->set_sold_individually( false );
		$product->set_description(
			__( 'With Click A Tree, a real tree gets planted along with your order.', 'click-a-tree' )
		);
		$product->update_meta_data( self::PRODUCT_FLAG, 'yes' );

		$product_id = $product->save();

		if ( $product_id ) {
			update_option( self::OPTION_PRODUCT_ID, $product_id );
		}

		return (int) $product_id;
	}

	/**
	 * Nimmt das Baum-Produkt aus dem Verkauf (Deaktivierung). Sonst waere der Baum weiter kaufbar,
	 * ohne dass ihn jemand meldet.
	 *
	 * @return void
	 */
	public static function pause() {
		$product = self::get_product();

		if ( $product && 'publish' === $product->get_status() ) {
			$product->set_status( 'draft' );
			$product->save();
			update_option( self::OPTION_PAUSED, 'yes' );
		}
	}

	/**
	 * Macht pause() rueckgaengig. Laeuft bei admin_init, weil WooCommerce bei der Aktivierung noch
	 * fehlen kann. Einen Entwurf, den der Haendler selbst gesetzt hat, laesst es in Ruhe.
	 *
	 * @return void
	 */
	public static function resume() {
		$product = 'yes' === get_option( self::OPTION_PAUSED ) ? self::get_product() : null;

		if ( $product ) {
			$product->set_status( 'publish' );
			$product->save();
			delete_option( self::OPTION_PAUSED );
		}
	}

	/**
	 * Aktualisiert den Preis des bestehenden Baum-Produkts.
	 *
	 * Wird aufgerufen, wenn der Haendler den Preis in den Einstellungen aendert.
	 *
	 * @param string $price Neuer Preis.
	 * @return void
	 */
	public static function update_price( $price ) {
		$product = self::get_product();

		if ( ! $product ) {
			return;
		}

		$product->set_regular_price( wc_format_decimal( $price, wc_get_price_decimals() ) );
		$product->save();
	}
}
