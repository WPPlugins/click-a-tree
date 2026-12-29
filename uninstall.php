<?php
/**
 * Aufraeumen bei der Deinstallation.
 *
 * Wird von WordPress ausgefuehrt, wenn das Plugin ueber die Plugin-Verwaltung geloescht wird
 * (nicht bei blossem Deaktivieren). Entfernt die vom Plugin angelegten Optionen und den
 * Statistik-Cache. Das versteckte Baum-Produkt bleibt bewusst erhalten, weil es von bereits
 * bestehenden Bestellungen referenziert werden kann (Order-Historie) und bei einer Neuinstallation
 * ueber seine Flag-Meta wiedergefunden wird.
 *
 * @package ClickATree
 */

// Nur im echten Deinstallations-Kontext ausfuehren.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Entfernt die Plugin-Daten fuer einen einzelnen Blog/Shop.
 *
 * @return void
 */
function clickatree_uninstall_cleanup() {
	// Vom Plugin angelegte Optionen.
	delete_option( 'clickatree_api_key' );
	delete_option( 'clickatree_product_id' );
	delete_option( 'clickatree_tree_price' );
	delete_option( 'clickatree_tree_cost' );
	delete_option( 'clickatree_connection' );
	delete_option( 'clickatree_product_paused' );
	delete_option( 'clickatree_paid_statuses' );
	wp_clear_scheduled_hook( 'clickatree_check_connection' );

	// Statistik-Cache (Impact-Anzeige).
	delete_transient( 'clickatree_stats_cache' );
}

// Multisite-sicher: in jedem Blog des Netzwerks aufraeumen, sonst nur im aktuellen.
if ( is_multisite() ) {
	$clickatree_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $clickatree_site_ids as $clickatree_site_id ) {
		switch_to_blog( $clickatree_site_id );
		clickatree_uninstall_cleanup();
		restore_current_blog();
	}
} else {
	clickatree_uninstall_cleanup();
}
