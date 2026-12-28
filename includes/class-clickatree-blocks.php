<?php
/**
 * Cart-/Checkout-Block-Integration.
 *
 * Laedt das kompilierte Block-Widget-Bundle in den Warenkorb- und Checkout-Block und reicht die
 * noetigen Daten (Produkt-ID, formatierter Preis) an den Client durch. Die eigentliche Cart-Mutation
 * passiert clientseitig ueber die offiziellen cartStore-Actions (siehe src/index.js).
 *
 * Diese Datei wird nur geladen, wenn das WooCommerce-Blocks-Interface existiert (siehe Bootstrap in
 * click-a-tree.php), damit `implements IntegrationInterface` nie einen Fatal Error ausloest.
 *
 * @package ClickATree
 */

// Kein Direktzugriff.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;

/**
 * Block-Integration fuer das Baum-Widget.
 */
class Click_A_Tree_Blocks implements IntegrationInterface {

	/**
	 * Script-/Style-Handle.
	 */
	const HANDLE = 'clickatree-blocks';

	/**
	 * Eindeutiger Integrationsname. Bestimmt auch den Datenschluessel (`<name>_data`) im Client.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'click-a-tree-blocks';
	}

	/**
	 * Registriert Script + Style. Deps + Version kommen aus der beim Build erzeugten .asset.php.
	 *
	 * @return void
	 */
	public function initialize() {
		$asset_file = CLICK_A_TREE_PATH . 'build/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: array(
				'dependencies' => array(),
				'version'      => CLICK_A_TREE_VERSION,
			);

		wp_register_script(
			self::HANDLE,
			CLICK_A_TREE_URL . 'build/index.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		// Uebersetzungen fuer die Widget-Texte im Block-Cart/-Checkout. Ohne das bleibt das Bundle
		// unabhaengig von der Sprache der Website immer in der Quellsprache (Englisch). Die JSON-
		// Dateien liegen neben den .mo-Dateien in /languages (erzeugt mit `wp i18n make-json`).
		wp_set_script_translations(
			self::HANDLE,
			'click-a-tree',
			CLICK_A_TREE_PATH . 'languages'
		);

		$style_file = CLICK_A_TREE_PATH . 'build/style-index.css';
		if ( file_exists( $style_file ) ) {
			wp_enqueue_style(
				self::HANDLE,
				CLICK_A_TREE_URL . 'build/style-index.css',
				array(),
				$asset['version']
			);
		}
	}

	/**
	 * Frontend-Script-Handles.
	 *
	 * @return string[]
	 */
	public function get_script_handles() {
		return array( self::HANDLE );
	}

	/**
	 * Editor-Script-Handles.
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles() {
		return array( self::HANDLE );
	}

	/**
	 * Daten fuer den Client (im JS via getSetting( 'click-a-tree-blocks_data' )).
	 *
	 * Ohne gepruefte Verbindung ist die Produkt-ID 0, das Widget zeigt dann nichts an.
	 *
	 * @return array
	 */
	public function get_script_data() {
		$product = Click_A_Tree_Connection::is_ready() ? Click_A_Tree_Product::get_product() : null;

		return array(
			'productId' => $product ? $product->get_id() : 0,
			'priceHtml' => $product ? wp_kses_post( wc_price( (float) $product->get_price() ) ) : '',
		);
	}

	/**
	 * Registriert die Integration in einem Block-Registry (Cart oder Checkout).
	 *
	 * @param object $registry IntegrationRegistry.
	 * @return void
	 */
	public static function register( $registry ) {
		$registry->register( new self() );
	}
}
