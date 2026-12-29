<?php
/**
 * Plugin Name:       Click A Tree
 * Description:       Tree planting upsell for WooCommerce: customers add a real tree at checkout, you keep the margin. Click A Tree plants the tree and handles the rest.
 * Version:           0.3.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.8
 * WC tested up to:   11.4
 * Author:            Click A Tree
 * Author URI:        https://clickatree.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       click-a-tree
 * Domain Path:       /languages
 *
 * @package ClickATree
 */

// Kein Direktzugriff.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Plugin-Konstanten.
define( 'CLICK_A_TREE_VERSION', '0.3.0' );
define( 'CLICK_A_TREE_FILE', __FILE__ );
define( 'CLICK_A_TREE_PATH', plugin_dir_path( __FILE__ ) );
define( 'CLICK_A_TREE_URL', plugin_dir_url( __FILE__ ) );

/**
 * HPOS-Kompatibilitaet deklarieren.
 *
 * Der Order-Zugriff laeuft durchgaengig ueber die WooCommerce-CRUD-API (kein direktes Postmeta),
 * ist also mit den High-Performance Order Storage kompatibel. Ohne diese Deklaration wuerde
 * WooCommerce das Plugin auf HPOS-Shops als inkompatibel markieren.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CLICK_A_TREE_FILE, true );
		}
	}
);

/**
 * Prueft, ob WooCommerce aktiv ist.
 *
 * Ohne WooCommerce hat das Plugin keine Funktion und zeigt nur einen Admin-Hinweis.
 *
 * @return bool
 */
function clickatree_is_woocommerce_active() {
	return class_exists( 'WooCommerce' );
}

/**
 * Bootstrapping.
 *
 * Wird ausgefuehrt, sobald alle Plugins geladen sind. Haengt die Feature-Module ein,
 * sofern WooCommerce aktiv ist. Die eigentlichen Features (verstecktes Baum-Produkt,
 * Onboarding, Cart-Widget, Paid-Hook, Impact-Anzeige) kommen in den Milestones M1-M5.
 *
 * @return void
 */
function clickatree_bootstrap() {
	if ( ! clickatree_is_woocommerce_active() ) {
		add_action( 'admin_notices', 'clickatree_woocommerce_missing_notice' );
		return;
	}

	require_once CLICK_A_TREE_PATH . 'includes/class-clickatree-product.php';
	require_once CLICK_A_TREE_PATH . 'includes/class-clickatree-rules.php';
	require_once CLICK_A_TREE_PATH . 'includes/class-clickatree-settings.php';
	require_once CLICK_A_TREE_PATH . 'includes/class-clickatree-connection.php';
	require_once CLICK_A_TREE_PATH . 'includes/class-clickatree-cart.php';
	require_once CLICK_A_TREE_PATH . 'includes/class-clickatree-fulfillment.php';
	require_once CLICK_A_TREE_PATH . 'includes/class-clickatree-impact.php';

	// M1: Onboarding/Einstellungen (API-Key + Preis).
	Click_A_Tree_Settings::init();

	// Verbindungspruefung: ohne gepruefte Verbindung wird kein Baum verkauft.
	Click_A_Tree_Connection::init();

	// Preis, Waehrung, Gutscheine, Hoechstmenge.
	Click_A_Tree_Rules::init();

	// M1: Baum-Produkt selbstheilend sicherstellen (auch falls es geloescht wurde).
	add_action( 'admin_init', array( 'Click_A_Tree_Product', 'ensure_product' ) );
	add_action( 'admin_init', array( 'Click_A_Tree_Product', 'resume' ) );

	// M2: Cart-/Checkout-Widget (Baum hinzufuegen, Classic).
	Click_A_Tree_Cart::init();

	// M3: Cart-/Checkout-BLOCK-Widget (Slot-Fill-Integration), sobald WC Blocks geladen sind.
	// Laedt WooCommerce vor diesem Plugin (netzwerkweit aktiv), ist das schon passiert.
	if ( did_action( 'woocommerce_blocks_loaded' ) ) {
		clickatree_register_blocks();
	} else {
		add_action( 'woocommerce_blocks_loaded', 'clickatree_register_blocks' );
	}

	// M4: Baum-Meldung an CAT bei bezahlter Bestellung (Warteschlange, HMAC).
	Click_A_Tree_Fulfillment::init();

	// M5: Impact-Anzeige im WP-Admin (liest die CAT-API).
	Click_A_Tree_Impact::init();
}
add_action( 'plugins_loaded', 'clickatree_bootstrap' );

/**
 * Registriert die Cart-/Checkout-Block-Integration, sobald WooCommerce Blocks geladen sind.
 *
 * Die Klassendatei implementiert IntegrationInterface und darf erst geladen werden, wenn dieses
 * Interface existiert, sonst gaebe es einen Fatal Error auf aelteren Setups.
 *
 * @return void
 */
function clickatree_register_blocks() {
	if ( ! interface_exists( '\Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface' ) ) {
		return;
	}

	require_once CLICK_A_TREE_PATH . 'includes/class-clickatree-blocks.php';

	Click_A_Tree_Blocks::register_cart_data();

	add_action( 'woocommerce_blocks_cart_block_registration', array( 'Click_A_Tree_Blocks', 'register' ) );
	add_action( 'woocommerce_blocks_checkout_block_registration', array( 'Click_A_Tree_Blocks', 'register' ) );
}

/**
 * Aktivierung: legt das versteckte Baum-Produkt an.
 *
 * WooCommerce ist bei Aktivierung aktiv (Requires Plugins), daher steht die Produkt-API bereit.
 * Sollte das ausnahmsweise nicht klappen, holt der admin_init-Hook es selbstheilend nach.
 *
 * @return void
 */
function clickatree_activate() {
	require_once CLICK_A_TREE_PATH . 'includes/class-clickatree-product.php';
	require_once CLICK_A_TREE_PATH . 'includes/class-clickatree-rules.php';

	if ( class_exists( 'WC_Product_Simple' ) ) {
		Click_A_Tree_Product::ensure_product();
		Click_A_Tree_Product::resume();
	}
}
register_activation_hook( __FILE__, 'clickatree_activate' );

/**
 * Deaktivierung: entfernt die stuendliche Verbindungspruefung und wartende Meldungen und nimmt das Baum-Produkt aus dem Verkauf.
 *
 * @param bool $network_wide Netzwerkweit (Multisite): dann in jedem Shop.
 * @return void
 */
function clickatree_deactivate( $network_wide = false ) {
	require_once CLICK_A_TREE_PATH . 'includes/class-clickatree-product.php';
	require_once CLICK_A_TREE_PATH . 'includes/class-clickatree-fulfillment.php';

	$site_ids = is_multisite() && $network_wide
		? get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		)
		: array( get_current_blog_id() );

	foreach ( $site_ids as $site_id ) {
		if ( is_multisite() ) {
			switch_to_blog( $site_id );
		}

		wp_clear_scheduled_hook( 'clickatree_check_connection' );
		Click_A_Tree_Fulfillment::unschedule();
		Click_A_Tree_Product::pause();

		if ( is_multisite() ) {
			restore_current_blog();
		}
	}
}
register_deactivation_hook( __FILE__, 'clickatree_deactivate' );

/**
 * Admin-Hinweis, wenn WooCommerce fehlt.
 *
 * @return void
 */
function clickatree_woocommerce_missing_notice() {
	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'Click A Tree requires WooCommerce. Please install and activate WooCommerce.', 'click-a-tree' );
	echo '</p></div>';
}
