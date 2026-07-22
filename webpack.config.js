/**
 * Build-Konfiguration fuer die Cart-/Checkout-Block-Integration.
 *
 * Baut auf der Standard-@wordpress/scripts-Config auf und ersetzt die Standard-Dependency-Extraction
 * durch die WooCommerce-Variante, damit auch `@woocommerce/*`-Imports korrekt auf die globalen
 * `wc-*`-Script-Handles gemappt und in die generierte `build/index.asset.php` geschrieben werden.
 */
const defaultConfig = require( '@wordpress/scripts/config/webpack.config' );
const WooCommerceDependencyExtractionWebpackPlugin = require( '@woocommerce/dependency-extraction-webpack-plugin' );

module.exports = {
	...defaultConfig,
	plugins: [
		...defaultConfig.plugins.filter(
			( plugin ) =>
				plugin.constructor.name !== 'DependencyExtractionWebpackPlugin'
		),
		new WooCommerceDependencyExtractionWebpackPlugin(),
	],
};
