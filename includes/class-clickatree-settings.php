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
	 * Wert des Kaestchens "API-Key entfernen".
	 */
	const REMOVE_KEY = '-';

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
		add_filter( 'option_page_capability_' . self::SETTINGS_GROUP, array( __CLASS__, 'capability' ) );
	}

	/**
	 * Wer die Seite sieht, darf sie auch speichern. WordPress verlangt sonst einen Administrator.
	 *
	 * @return string
	 */
	public static function capability() {
		return self::CAPABILITY;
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
				'sanitize_callback' => array( __CLASS__, 'sanitize_api_key' ),
				'default'           => '',
			)
		);

		register_setting(
			self::SETTINGS_GROUP,
			Click_A_Tree_Fulfillment::OPTION_PAID_STATUSES,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_paid_statuses' ),
				'default'           => array(),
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
			__( 'Connection and price', 'click-a-tree' ),
			array( __CLASS__, 'render_section_intro' ),
			self::PAGE_SLUG
		);

		add_settings_field(
			self::OPTION_API_KEY,
			__( 'Click A Tree API key', 'click-a-tree' ),
			array( __CLASS__, 'render_field_api_key' ),
			self::PAGE_SLUG,
			'clickatree_main'
		);

		add_settings_field(
			Click_A_Tree_Product::OPTION_TREE_PRICE,
			__( 'Net price per tree', 'click-a-tree' ),
			array( __CLASS__, 'render_field_price' ),
			self::PAGE_SLUG,
			'clickatree_main'
		);

		if ( Click_A_Tree_Fulfillment::custom_statuses() ) {
			add_settings_field(
				Click_A_Tree_Fulfillment::OPTION_PAID_STATUSES,
				__( 'Order statuses that count as paid', 'click-a-tree' ),
				array( __CLASS__, 'render_field_paid_statuses' ),
				self::PAGE_SLUG,
				'clickatree_main'
			);
		}
	}

	/**
	 * Bereinigt den API-Key. Das Feld zeigt den gespeicherten Key nicht an, leer heisst darum "nicht geaendert".
	 *
	 * @param mixed $value Roheingabe.
	 * @return string
	 */
	public static function sanitize_api_key( $value ) {
		$value = sanitize_text_field( is_string( $value ) ? $value : '' );

		if ( self::REMOVE_KEY === $value ) {
			return '';
		}

		return '' === $value ? Click_A_Tree_Connection::api_key() : $value;
	}

	/**
	 * Bereinigt die Auswahl der bezahlten Status. Gewaehlte Status, die gerade nicht zur Auswahl stehen
	 * (etwa weil das Versand-Plugin aus ist), bleiben erhalten.
	 *
	 * @param mixed $value Angekreuzte Status.
	 * @return string[]
	 */
	public static function sanitize_paid_statuses( $value ) {
		$offered = array_map( 'strval', array_keys( Click_A_Tree_Fulfillment::custom_statuses() ) );
		$old     = (array) get_option( Click_A_Tree_Fulfillment::OPTION_PAID_STATUSES, array() );

		return array_values( array_unique( array_merge( array_diff( $old, $offered ), array_intersect( $offered, array_filter( (array) $value, 'is_string' ) ) ) ) );
	}

	/**
	 * Bereinigt den Preis und aktualisiert das Baum-Produkt.
	 *
	 * Unter dem Haendlerpreis wird nicht gespeichert, dann bleibt der bisherige Preis.
	 *
	 * @param string $value Roheingabe.
	 * @return string Bereinigter Preis.
	 */
	public static function sanitize_price( $value ) {
		// Komma als Dezimalzeichen zulassen, WooCommerce macht aus "4,49" sonst je nach Shop 449.
		$price = wc_format_decimal( str_replace( ',', '.', (string) $value ), wc_get_price_decimals() );

		if ( '' === $price || (float) $price < (float) Click_A_Tree_Rules::min_price() ) {
			$price = Click_A_Tree_Product::get_price();
			add_settings_error(
				Click_A_Tree_Product::OPTION_TREE_PRICE,
				'clickatree_price_invalid',
				sprintf(
					/* translators: %s: minimum price. */
					__( 'The price was not saved. It must be at least %s net, because that is what Click A Tree charges you per tree.', 'click-a-tree' ),
					self::format_eur( Click_A_Tree_Rules::min_price() )
				),
				'error'
			);
		}

		Click_A_Tree_Product::update_price( $price );

		return $price;
	}

	/**
	 * Formatiert einen Euro-Betrag als reinen Text.
	 *
	 * @param string|float $amount Betrag.
	 * @return string
	 */
	protected static function format_eur( $amount ) {
		return html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount, array( 'currency' => Click_A_Tree_Rules::CURRENCY ) ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Kurzer Einleitungstext der Sektion.
	 *
	 * @return void
	 */
	public static function render_section_intro() {
		echo '<p>';
		echo esc_html__( 'Enter your Click A Tree API key and set what a tree costs at checkout.', 'click-a-tree' );
		echo '</p>';

		// Transparenz-/Consent-Hinweis fuer den phone-home an den CAT-Server (wordpress.org-Guideline 7).
		echo '<p class="description">';
		echo esc_html__( 'Data transfer: once an API key is stored, this plugin reports paid tree orders to the Click A Tree service (api.clickatree.com) so the trees get planted. It sends your shop URL, a one way hash of the order ID, the number and amount of trees, and the currency. To check the connection (when you save a new key, once an hour, when you open this page and on request) and to load the figures on the impact page, it sends your shop URL. No personal customer data is transmitted. Without an API key, nothing is sent.', 'click-a-tree' );
		echo ' ';
		echo wp_kses_post(
			sprintf(
				/* translators: %s: link to the privacy policy. */
				__( 'More about this in the %s.', 'click-a-tree' ),
				'<a href="https://clickatree.com/datenschutz/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Click A Tree privacy policy', 'click-a-tree' ) . '</a>'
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
		$key = Click_A_Tree_Connection::api_key();

		// Der gespeicherte Key steht nie in der Seite, nur seine letzten vier Zeichen.
		printf(
			'<input type="text" class="regular-text" name="%1$s" id="%1$s" value="" placeholder="%2$s" autocomplete="off" spellcheck="false" />',
			esc_attr( self::OPTION_API_KEY ),
			esc_attr( '' === $key ? '' : str_repeat( "\u{2022}", 12 ) . ( strlen( $key ) > 12 ? substr( $key, -4 ) : '' ) )
		);

		if ( '' !== $key ) {
			// Gleicher Feldname: Angekreuzt ersetzt das Kaestchen den Wert des Textfelds.
			printf(
				'<p><label><input type="checkbox" name="%1$s" value="%2$s" /> %3$s</label></p>',
				esc_attr( self::OPTION_API_KEY ),
				esc_attr( self::REMOVE_KEY ),
				esc_html__( 'Remove the stored API key', 'click-a-tree' )
			);
		}

		echo '<p class="description">';

		if ( '' !== $key ) {
			echo esc_html__( 'A key is stored. Leave the field empty to keep it.', 'click-a-tree' ) . ' ';
		}

		echo esc_html__( 'Connects your shop to Click A Tree. A new key is checked as soon as you save it.', 'click-a-tree' );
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
			'<input type="number" step="0.01" min="%4$s" class="small-text" name="%1$s" id="%1$s" value="%2$s" /> %3$s',
			esc_attr( Click_A_Tree_Product::OPTION_TREE_PRICE ),
			esc_attr( $value ),
			esc_html( get_woocommerce_currency_symbol( Click_A_Tree_Rules::CURRENCY ) ),
			esc_attr( Click_A_Tree_Rules::min_price() )
		);
		echo '<p class="description">';
		echo esc_html(
			sprintf(
				/* translators: 1: minimum price, 2: price including tax. */
				__( 'Without tax, the tax is added on top. At least %1$s, because that is what Click A Tree charges you per tree. Your customers currently pay %2$s per tree. Coupons do not apply to trees.', 'click-a-tree' ),
				self::format_eur( Click_A_Tree_Rules::min_price() ),
				self::format_eur( Click_A_Tree_Rules::customer_price() )
			)
		);

		if ( Click_A_Tree_Rules::is_untaxed() ) {
			echo ' ';
			echo esc_html(
				sprintf(
					/* translators: %d: tax rate in percent. */
					__( 'Your shop does not calculate any tax, so %d%% is added to the price. This covers the tax on your Click A Tree invoice.', 'click-a-tree' ),
					Click_A_Tree_Rules::INVOICE_TAX_PERCENT
				)
			);
		}

		echo '</p>';
	}

	/**
	 * Rendert die Auswahl der eigenen Bestellstatus, die als bezahlt gelten.
	 *
	 * @return void
	 */
	public static function render_field_paid_statuses() {
		$chosen = Click_A_Tree_Fulfillment::paid_statuses();
		$counts = Click_A_Tree_Fulfillment::undecided_counts();

		echo '<fieldset>';

		foreach ( Click_A_Tree_Fulfillment::custom_statuses() as $status => $label ) {
			printf(
				'<label><input type="checkbox" name="%1$s[]" value="%2$s" %3$s /> %4$s</label>',
				esc_attr( Click_A_Tree_Fulfillment::OPTION_PAID_STATUSES ),
				esc_attr( $status ),
				checked( in_array( (string) $status, $chosen, true ), true, false ),
				esc_html( $label )
			);

			if ( ! empty( $counts[ $status ] ) ) {
				echo ' <strong>';
				echo esc_html(
					sprintf(
						/* translators: %d: number of orders. */
						_n( '(%d order with trees that have not been reported)', '(%d orders with trees that have not been reported)', $counts[ $status ], 'click-a-tree' ),
						$counts[ $status ]
					)
				);
				echo '</strong>';
			}

			echo '<br />';
		}

		echo '</fieldset><p class="description">';
		echo esc_html__( 'Your shop has its own order statuses. Tick those that an order only gets after it has been paid. If an order goes straight from waiting for payment to such a status, its trees are reported. This also applies to orders that already have the status. Orders that were "Processing" or "Completed" before are always reported.', 'click-a-tree' );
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

		Click_A_Tree_Connection::maybe_check_on_page();
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Click A Tree', 'click-a-tree' ); ?></h1>
			<?php settings_errors(); ?>
			<?php Click_A_Tree_Connection::render_status(); ?>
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
