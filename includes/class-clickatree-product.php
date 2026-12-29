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
	 * Option: IDs der Produkte, die das Plugin bei der Deaktivierung auf Entwurf gesetzt hat (bis 0.2.0 "yes").
	 */
	const OPTION_PAUSED = 'clickatree_product_paused';

	/**
	 * Standardpreis pro Baum (EUR, netto), falls der Haendler nichts anderes setzt.
	 */
	const DEFAULT_PRICE = '5.00';

	/**
	 * Produkt-Meta-Flag, um das Baum-Produkt eindeutig zu markieren.
	 */
	const PRODUCT_FLAG = '_clickatree_tree_product';

	/**
	 * Liefert den Nettopreis pro Baum (formatiert nach WC-Dezimalstellen), nie unter dem Haendlerpreis.
	 *
	 * @return string
	 */
	public static function get_price() {
		$price = wc_format_decimal( get_option( self::OPTION_TREE_PRICE, self::DEFAULT_PRICE ), wc_get_price_decimals() );
		$min   = Click_A_Tree_Rules::min_price();

		return (float) $price < (float) $min ? $min : $price;
	}

	/**
	 * Ist das Produkt der Baum?
	 *
	 * @param mixed $product Produkt.
	 * @return bool
	 */
	public static function is_tree( $product ) {
		return $product instanceof WC_Product && self::is_tree_id( $product->get_id() );
	}

	/**
	 * Gehoert die Produkt-ID zum Baum?
	 *
	 * @param mixed $product_id Produkt-ID.
	 * @return bool
	 */
	public static function is_tree_id( $product_id ) {
		return $product_id && in_array( (int) $product_id, self::get_product_ids(), true );
	}

	/**
	 * IDs des Baum-Produkts und seiner Uebersetzungen. WPML und Polylang legen je Sprache ein eigenes
	 * Produkt an, und WooCommerce Multilingual tauscht es im Warenkorb gegen das der Shop-Sprache aus.
	 * Bewusst nicht an der Produkt-Markierung erkannt: Die traegt auch eine Kopie, die ein Haendler
	 * ueber "Duplizieren" fuer etwas anderes angelegt hat.
	 *
	 * @return int[]
	 */
	public static function get_product_ids() {
		static $cache = array();

		$id = self::get_product_id();

		if ( ! $id ) {
			return array();
		}

		$key = get_current_blog_id() . '|' . $id;

		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}

		$ids = array( $id );

		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Schnittstelle von WPML.
		$trid         = apply_filters( 'wpml_element_trid', null, $id, 'post_product' );
		$translations = $trid ? apply_filters( 'wpml_get_element_translations', array(), $trid, 'post_product' ) : array();
		// phpcs:enable

		foreach ( is_array( $translations ) ? $translations : array() as $translation ) {
			if ( ! empty( $translation->element_id ) ) {
				$ids[] = (int) $translation->element_id;
			}
		}

		// Polylang bildet die WPML-Schnittstelle nach, liefert darueber aber keine Produkte.
		if ( function_exists( 'pll_get_post_translations' ) ) {
			$ids = array_merge( $ids, array_map( 'intval', array_values( (array) pll_get_post_translations( $id ) ) ) );
		}

		$ids = array_values( array_unique( array_filter( $ids ) ) );

		// Vorher sind die Sprach-Plugins noch nicht bereit.
		if ( did_action( 'wp_loaded' ) ) {
			$cache[ $key ] = $ids;
		}

		return $ids;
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
		$product = self::get_product();

		if ( $product ) {
			// Aeltere Versionen liessen eine andere Steuereinstellung am Produkt zu, das Speichern stellt sie richtig.
			foreach ( self::get_product_ids() as $id ) {
				$tree = wc_get_product( $id );

				if ( $tree && ( 'taxable' !== $tree->get_tax_status( 'edit' ) || '' !== $tree->get_tax_class( 'edit' ) ) ) {
					$tree->save();
				}
			}

			return $product->get_id();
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
		// WooCommerce kann schon aus sein. Dann ist nichts kaufbar, und das Deaktivieren darf nicht scheitern.
		if ( ! function_exists( 'wc_get_product' ) ) {
			return;
		}

		$paused = array();

		foreach ( self::get_product_ids() as $id ) {
			$product = wc_get_product( $id );

			if ( $product && 'publish' === $product->get_status() ) {
				$product->set_status( 'draft' );
				$product->save();
				$paused[] = $id;
			}
		}

		if ( $paused ) {
			update_option( self::OPTION_PAUSED, $paused );
		}
	}

	/**
	 * Macht pause() rueckgaengig. Laeuft bei admin_init, weil WooCommerce bei der Aktivierung noch
	 * fehlen kann. Einen Entwurf, den der Haendler selbst gesetzt hat, laesst es in Ruhe.
	 *
	 * @return void
	 */
	public static function resume() {
		$paused = get_option( self::OPTION_PAUSED );

		if ( ! $paused || ! self::get_product() ) {
			return;
		}

		foreach ( is_array( $paused ) ? $paused : array( self::get_product_id() ) as $id ) {
			$product = wc_get_product( $id );

			// Nur Entwuerfe: Was inzwischen im Papierkorb liegt, bleibt dort.
			if ( $product && 'draft' === $product->get_status() ) {
				$product->set_status( 'publish' );
				$product->save();
			}
		}

		delete_option( self::OPTION_PAUSED );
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
