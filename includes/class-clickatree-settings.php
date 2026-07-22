<?php
/**
 * Onboarding- und Einstellungsseite.
 *
 * Legt unter dem WooCommerce-Menue eine Seite an, auf der der Haendler seinen CAT-API-Key
 * hinterlegt und den Preis pro Baum setzt. Nutzt die WordPress Settings API (Nonce +
 * Sanitization + Capability-Check inklusive).
 *
 * @package ClickATree
 */

// Kein Direktzugriff.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Einstellungsseite.
 */
class Click_A_Tree_Settings {

	/**
	 * Option, in der der CAT-API-Key liegt.
	 */
	const OPTION_API_KEY = 'clickatree_api_key';

	/**
	 * Slug der Einstellungsseite (auch der Menue-Slug).
	 */
	const PAGE_SLUG = 'click-a-tree';

	/**
	 * Settings-Gruppe (options.php option_group).
	 */
	const SETTINGS_GROUP = 'clickatree_settings';

	/**
	 * Faehigkeit, die zum Sehen und Speichern noetig ist (Shop-Manager).
	 */
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Haengt die Admin-Hooks ein.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
	}

	/**
	 * Fuegt die Seite als Untermenue von WooCommerce hinzu.
	 *
	 * @return void
	 */
	public static function add_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Click A Tree', 'click-a-tree' ),
			__( 'Click A Tree', 'click-a-tree' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Registriert die Settings, Sektion und Felder.
	 *
	 * @return void
	 */
	public static function register_settings() {
		register_setting(
			self::SETTINGS_GROUP,
			self::OPTION_API_KEY,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			)
		);

		register_setting(
			self::SETTINGS_GROUP,
			Click_A_Tree_Product::OPTION_TREE_PRICE,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_price' ),
				'default'           => Click_A_Tree_Product::DEFAULT_PRICE,
			)
		);

		add_settings_section(
			'clickatree_main',
			__( 'Verbindung und Preis', 'click-a-tree' ),
			array( __CLASS__, 'render_section_intro' ),
			self::PAGE_SLUG
		);

		add_settings_field(
			self::OPTION_API_KEY,
			__( 'CAT API-Key', 'click-a-tree' ),
			array( __CLASS__, 'render_field_api_key' ),
			self::PAGE_SLUG,
			'clickatree_main'
		);

		add_settings_field(
			Click_A_Tree_Product::OPTION_TREE_PRICE,
			__( 'Preis pro Baum', 'click-a-tree' ),
			array( __CLASS__, 'render_field_price' ),
			self::PAGE_SLUG,
			'clickatree_main'
		);
	}

	/**
	 * Bereinigt den Preis und aktualisiert das Baum-Produkt.
	 *
	 * Ungueltige oder nicht-positive Werte fallen auf den Standardpreis zurueck.
	 *
	 * @param string $value Roheingabe.
	 * @return string Bereinigter Preis.
	 */
	public static function sanitize_price( $value ) {
		$price = wc_format_decimal( $value, wc_get_price_decimals() );

		if ( '' === $price || floatval( $price ) <= 0 ) {
			$price = Click_A_Tree_Product::DEFAULT_PRICE;
			add_settings_error(
				Click_A_Tree_Product::OPTION_TREE_PRICE,
				'clickatree_price_invalid',
				__( 'Ungueltiger Preis. Es wurde der Standardpreis von 5,00 EUR gesetzt.', 'click-a-tree' ),
				'error'
			);
		}

		Click_A_Tree_Product::update_price( $price );

		return $price;
	}

	/**
	 * Kurzer Einleitungstext der Sektion.
	 *
	 * @return void
	 */
	public static function render_section_intro() {
		echo '<p>';
		echo esc_html__( 'Hinterlege deinen Click-A-Tree-API-Key und lege fest, was ein Baum im Checkout kostet.', 'click-a-tree' );
		echo '</p>';

		// Transparenz-/Consent-Hinweis fuer den phone-home an den CAT-Server (wordpress.org-Guideline 7).
		echo '<p class="description">';
		echo esc_html__( 'Datenuebertragung: Sobald ein API-Key hinterlegt ist, meldet dieses Plugin bezahlte Baum-Bestellungen an den Click-A-Tree-Dienst (api.clickatree.com), damit die Baeume gepflanzt werden. Uebertragen werden dabei die Shop-URL, ein Einweg-Hash der Bestell-ID, Anzahl und Betrag der Baeume sowie die Waehrung. Beim Oeffnen der Impact-Seite wird die Shop-URL gesendet, um deine Zahlen abzurufen. Es werden keine personenbezogenen Kundendaten uebertragen. Ohne API-Key wird nichts gesendet.', 'click-a-tree' );
		echo ' ';
		echo wp_kses_post(
			sprintf(
				/* translators: %s: Link zur Datenschutzerklaerung. */
				__( 'Mehr dazu in der %s.', 'click-a-tree' ),
				'<a href="https://clickatree.com/datenschutz/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Datenschutzerklaerung von Click A Tree', 'click-a-tree' ) . '</a>'
			)
		);
		echo '</p>';
	}

	/**
	 * Rendert das API-Key-Feld.
	 *
	 * @return void
	 */
	public static function render_field_api_key() {
		$value = get_option( self::OPTION_API_KEY, '' );
		printf(
			'<input type="text" class="regular-text" name="%1$s" id="%1$s" value="%2$s" autocomplete="off" />',
			esc_attr( self::OPTION_API_KEY ),
			esc_attr( $value )
		);
		echo '<p class="description">';
		echo esc_html__( 'Verbindet deinen Shop mit Click A Tree. Die aktive Verbindungspruefung folgt, sobald das CAT-Backend angebunden ist.', 'click-a-tree' );
		echo '</p>';
	}

	/**
	 * Rendert das Preis-Feld.
	 *
	 * @return void
	 */
	public static function render_field_price() {
		$value = Click_A_Tree_Product::get_price();
		printf(
			'<input type="number" step="0.01" min="0" class="small-text" name="%1$s" id="%1$s" value="%2$s" /> %3$s',
			esc_attr( Click_A_Tree_Product::OPTION_TREE_PRICE ),
			esc_attr( $value ),
			esc_html( get_woocommerce_currency_symbol() )
		);
		echo '<p class="description">';
		echo esc_html__( 'Was die Kundin im Checkout pro Baum zahlt. Standard: 5,00 EUR.', 'click-a-tree' );
		echo '</p>';
	}

	/**
	 * Rendert die Einstellungsseite.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Click A Tree', 'click-a-tree' ); ?></h1>
			<?php settings_errors(); ?>
			<form method="post" action="options.php">
				<?php
				settings_fields( self::SETTINGS_GROUP );
				do_settings_sections( self::PAGE_SLUG );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}
}
