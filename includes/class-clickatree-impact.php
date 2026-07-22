<?php
/**
 * Impact-Anzeige im WP-Admin (liest die CAT-API).
 *
 * Legt unter dem WooCommerce-Menue eine eigene Seite an, die dem Haendler seine Zahlen zeigt:
 * gepflanzte Baeume, gebundenes CO2, verdiente Marge und das Prepaid-Guthaben bei Click A Tree.
 * Die Werte kommen per signiertem GET vom CAT-Server. Wie bei der Baum-Meldung (M4) ist der Endpoint
 * konfigurierbar (Konstante + Filter), damit gegen einen Mock getestet werden kann, bevor das echte
 * CAT-Backend steht. Die Antwort wird kurz gecacht, damit nicht jeder Admin-Aufruf einen externen
 * Call ausloest.
 *
 * @package ClickATree
 */

// Kein Direktzugriff.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Impact-Dashboard fuer den Haendler.
 */
class Click_A_Tree_Impact {

	/**
	 * Slug der Impact-Seite (auch Menue-Slug).
	 */
	const PAGE_SLUG = 'click-a-tree-impact';

	/**
	 * Faehigkeit, die zum Sehen noetig ist (Shop-Manager).
	 */
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Transient, in dem der letzte erfolgreiche Abruf liegt.
	 */
	const CACHE_KEY = 'clickatree_stats_cache';

	/**
	 * Cache-Dauer der Impact-Zahlen (Sekunden).
	 */
	const CACHE_TTL = 900; // 15 Minuten.

	/**
	 * Signatur-Header (identisch zur Baum-Meldung).
	 */
	const SIGNATURE_HEADER = 'X-Clickatree-Signature';

	/**
	 * Zeitstempel-Header (schuetzt die signierte Anfrage gegen Wiedereinspielung).
	 */
	const TIMESTAMP_HEADER = 'X-Clickatree-Timestamp';

	/**
	 * Standard-Endpoint (Platzhalter; echte URL kommt vom CAT-Backend, per Konstante/Filter setzbar).
	 */
	const DEFAULT_ENDPOINT = 'https://api.clickatree.com/woo/impact';

	/**
	 * Nonce-Action fuer den Aktualisieren-Link.
	 */
	const REFRESH_NONCE = 'clickatree_refresh_stats';

	/**
	 * Hook-Suffix der eigenen Seite (fuer gezieltes Asset-Enqueue).
	 *
	 * @var string
	 */
	protected static $hook_suffix = '';

	/**
	 * Haengt die Admin-Hooks ein.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
	}

	/**
	 * Fuegt die Impact-Seite als Untermenue von WooCommerce hinzu.
	 *
	 * @return void
	 */
	public static function add_menu() {
		self::$hook_suffix = (string) add_submenu_page(
			'woocommerce',
			__( 'Click A Tree Impact', 'click-a-tree' ),
			__( 'Click A Tree Impact', 'click-a-tree' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Laedt das Seiten-CSS nur auf der eigenen Impact-Seite.
	 *
	 * @param string $hook Aktueller Admin-Hook-Suffix.
	 * @return void
	 */
	public static function enqueue_assets( $hook ) {
		if ( '' === self::$hook_suffix || $hook !== self::$hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'clickatree-impact',
			CLICK_A_TREE_URL . 'admin/css/impact.css',
			array(),
			CLICK_A_TREE_VERSION
		);
	}

	/**
	 * Ziel-Endpoint. Reihenfolge: Konstante CLICK_A_TREE_STATS_ENDPOINT > Default, dann Filter.
	 *
	 * @return string
	 */
	public static function get_endpoint() {
		$endpoint = defined( 'CLICK_A_TREE_STATS_ENDPOINT' ) ? CLICK_A_TREE_STATS_ENDPOINT : self::DEFAULT_ENDPOINT;

		return (string) apply_filters( 'clickatree_stats_endpoint', $endpoint );
	}

	/**
	 * Liefert die Impact-Zahlen: aus dem Cache, sonst frisch vom CAT-Server.
	 *
	 * Bei erzwungenem Refresh wird der Cache nur ueberschrieben, wenn der frische Abruf gelingt.
	 * So bleibt bei einem Fehler der letzte bekannte Stand als Fallback erhalten.
	 *
	 * @param bool $force True, um den Cache zu umgehen und frisch abzurufen.
	 * @return array|WP_Error Normalisierte Zahlen oder ein Fehler.
	 */
	public static function get_stats( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::CACHE_KEY );

			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$stats = self::fetch_remote();

		if ( is_wp_error( $stats ) ) {
			return $stats;
		}

		set_transient( self::CACHE_KEY, $stats, self::CACHE_TTL );

		return $stats;
	}

	/**
	 * Ruft die Impact-Zahlen signiert vom CAT-Server ab.
	 *
	 * Authentifizierung wie bei der Baum-Meldung: HMAC-SHA256 ueber "shop|zeitstempel" mit dem
	 * API-Key als Secret. Der Schluessel wird also nie im Klartext uebertragen; der Zeitstempel
	 * schuetzt gegen Wiedereinspielung.
	 *
	 * @return array|WP_Error
	 */
	protected static function fetch_remote() {
		$api_key = get_option( Click_A_Tree_Settings::OPTION_API_KEY, '' );

		if ( '' === $api_key ) {
			return new WP_Error( 'clickatree_no_key', __( 'Es ist kein API-Key hinterlegt.', 'click-a-tree' ) );
		}

		$shop      = home_url();
		$timestamp = (string) time();
		$signature = hash_hmac( 'sha256', $shop . '|' . $timestamp, $api_key );
		$url       = add_query_arg( 'shop', $shop, self::get_endpoint() );

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'                => 'application/json',
					self::SIGNATURE_HEADER  => $signature,
					self::TIMESTAMP_HEADER  => $timestamp,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error(
				'clickatree_http_error',
				sprintf(
					/* translators: %d: HTTP-Statuscode. */
					__( 'Der Click-A-Tree-Server hat mit HTTP %d geantwortet.', 'click-a-tree' ),
					$code
				)
			);
		}

		$raw = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $raw ) ) {
			return new WP_Error( 'clickatree_bad_response', __( 'Die Antwort des Servers war nicht lesbar.', 'click-a-tree' ) );
		}

		return self::normalize( $raw );
	}

	/**
	 * Bringt die Rohantwort in eine feste, typisierte Form.
	 *
	 * Fehlende Felder fallen defensiv auf sinnvolle Standardwerte zurueck, damit ein
	 * unvollstaendiger Server nicht die Anzeige bricht.
	 *
	 * @param array $raw Dekodierte Server-Antwort.
	 * @return array
	 */
	protected static function normalize( $raw ) {
		$currency = isset( $raw['currency'] ) ? strtoupper( sanitize_text_field( (string) $raw['currency'] ) ) : '';

		if ( '' === $currency ) {
			$currency = get_woocommerce_currency();
		}

		$balance = isset( $raw['balance'] ) ? (float) $raw['balance'] : 0.0;

		// Niedrig-Guthaben: entweder vom Server geflaggt oder Guthaben aufgebraucht.
		$low_balance = ! empty( $raw['low_balance'] ) || $balance <= 0;

		return array(
			'trees'       => isset( $raw['trees'] ) ? absint( $raw['trees'] ) : 0,
			'co2_kg'      => isset( $raw['co2_kg'] ) ? (float) $raw['co2_kg'] : null,
			'earnings'    => isset( $raw['earnings'] ) ? (float) $raw['earnings'] : 0.0,
			'currency'    => $currency,
			'balance'     => $balance,
			'low_balance' => (bool) $low_balance,
			'updated_at'  => isset( $raw['updated_at'] ) ? sanitize_text_field( (string) $raw['updated_at'] ) : '',
		);
	}

	/**
	 * Formatiert einen Geldbetrag mit dem passenden Waehrungssymbol.
	 *
	 * @param float  $amount   Betrag.
	 * @param string $currency ISO-Waehrungscode.
	 * @return string
	 */
	protected static function format_money( $amount, $currency ) {
		$symbol = get_woocommerce_currency_symbol( $currency );

		return $symbol . number_format_i18n( (float) $amount, 2 );
	}

	/**
	 * Prueft den Aktualisieren-Link und liefert zurueck, ob frisch geladen werden soll.
	 *
	 * @return bool
	 */
	protected static function wants_refresh() {
		if ( ! isset( $_GET['clickatree_refresh'], $_GET['_wpnonce'] ) ) {
			return false;
		}

		$nonce = sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) );

		return (bool) wp_verify_nonce( $nonce, self::REFRESH_NONCE ) && current_user_can( self::CAPABILITY );
	}

	/**
	 * Rendert die Impact-Seite.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		$stats = self::get_stats( self::wants_refresh() );

		echo '<div class="wrap clickatree-impact">';
		echo '<h1>' . esc_html__( 'Click A Tree Impact', 'click-a-tree' ) . '</h1>';

		if ( is_wp_error( $stats ) ) {
			self::render_error( $stats );
		} else {
			self::render_stats( $stats );
		}

		echo '</div>';
	}

	/**
	 * Rendert die Fehler-/Leerzustaende.
	 *
	 * Ohne API-Key wird zur Einstellungsseite verwiesen. Bei einem Abruf-Fehler wird, wenn vorhanden,
	 * der letzte bekannte Stand aus dem Cache mit Hinweis gezeigt.
	 *
	 * @param WP_Error $error Der aufgetretene Fehler.
	 * @return void
	 */
	protected static function render_error( $error ) {
		if ( 'clickatree_no_key' === $error->get_error_code() ) {
			$settings_url = admin_url( 'admin.php?page=' . Click_A_Tree_Settings::PAGE_SLUG );

			echo '<div class="notice notice-info inline"><p>';
			echo wp_kses_post(
				sprintf(
					/* translators: %s: Link zur Einstellungsseite. */
					esc_html__( 'Verbinde zuerst deinen Shop mit Click A Tree, dann erscheinen hier deine Zahlen. %s', 'click-a-tree' ),
					'<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Zu den Einstellungen', 'click-a-tree' ) . '</a>'
				)
			);
			echo '</p></div>';

			return;
		}

		// Abruf-Fehler: letzten bekannten Stand als Fallback zeigen, wenn vorhanden.
		$cached = get_transient( self::CACHE_KEY );

		echo '<div class="notice notice-warning inline"><p>';
		echo esc_html__( 'Die aktuellen Zahlen konnten nicht geladen werden.', 'click-a-tree' );
		echo ' ' . esc_html( $error->get_error_message() );
		echo '</p></div>';

		if ( is_array( $cached ) ) {
			echo '<p class="description">' . esc_html__( 'Angezeigt wird der zuletzt bekannte Stand.', 'click-a-tree' ) . '</p>';
			self::render_stats( $cached );
		}
	}

	/**
	 * Rendert die Impact-Zahlen als Karten.
	 *
	 * @param array $stats Normalisierte Zahlen.
	 * @return void
	 */
	protected static function render_stats( $stats ) {
		if ( $stats['low_balance'] ) {
			echo '<div class="notice notice-warning inline"><p>';
			echo esc_html__( 'Dein Prepaid-Guthaben ist niedrig. Lade es auf, damit weiter Baeume gepflanzt werden.', 'click-a-tree' );
			echo '</p></div>';
		}

		echo '<div class="clickatree-impact-cards">';

		self::render_card(
			__( 'Gepflanzte Baeume', 'click-a-tree' ),
			number_format_i18n( $stats['trees'] ),
			$stats['trees'] > 0 ? '' : __( 'Noch keine Baeume gepflanzt.', 'click-a-tree' )
		);

		if ( null !== $stats['co2_kg'] ) {
			self::render_card(
				__( 'Gebundenes CO2', 'click-a-tree' ),
				number_format_i18n( $stats['co2_kg'] ) . ' kg'
			);
		}

		self::render_card(
			__( 'Deine Marge', 'click-a-tree' ),
			self::format_money( $stats['earnings'], $stats['currency'] )
		);

		self::render_card(
			__( 'Prepaid-Guthaben', 'click-a-tree' ),
			self::format_money( $stats['balance'], $stats['currency'] ),
			'',
			$stats['low_balance'] ? 'clickatree-card--warn' : ''
		);

		echo '</div>';

		self::render_footer( $stats );
	}

	/**
	 * Rendert eine einzelne Zahlen-Karte.
	 *
	 * @param string $label      Beschriftung.
	 * @param string $value      Wert (bereits formatiert).
	 * @param string $hint       Optionaler Zusatztext.
	 * @param string $extra_class Optionale zusaetzliche CSS-Klasse.
	 * @return void
	 */
	protected static function render_card( $label, $value, $hint = '', $extra_class = '' ) {
		$class = 'clickatree-card' . ( '' !== $extra_class ? ' ' . $extra_class : '' );

		echo '<div class="' . esc_attr( $class ) . '">';
		echo '<div class="clickatree-card__label">' . esc_html( $label ) . '</div>';
		echo '<div class="clickatree-card__value">' . esc_html( $value ) . '</div>';

		if ( '' !== $hint ) {
			echo '<div class="clickatree-card__hint">' . esc_html( $hint ) . '</div>';
		}

		echo '</div>';
	}

	/**
	 * Rendert die Fusszeile mit Aktualisierungs-Zeit und -Button.
	 *
	 * @param array $stats Normalisierte Zahlen.
	 * @return void
	 */
	protected static function render_footer( $stats ) {
		$refresh_url = wp_nonce_url(
			add_query_arg(
				array(
					'page'                => self::PAGE_SLUG,
					'clickatree_refresh'  => '1',
				),
				admin_url( 'admin.php' )
			),
			self::REFRESH_NONCE
		);

		echo '<p class="clickatree-impact-footer">';

		if ( '' !== $stats['updated_at'] ) {
			$timestamp = strtotime( $stats['updated_at'] );

			if ( $timestamp ) {
				printf(
					/* translators: %s: Datum/Uhrzeit der letzten Aktualisierung. */
					esc_html__( 'Stand: %s', 'click-a-tree' ),
					esc_html(
						sprintf(
							/* translators: 1: Datum, 2: Uhrzeit. */
							_x( '%1$s um %2$s', 'Datum um Uhrzeit', 'click-a-tree' ),
							date_i18n( get_option( 'date_format' ), $timestamp ),
							date_i18n( get_option( 'time_format' ), $timestamp )
						)
					)
				);
				echo ' &middot; ';
			}
		}

		echo '<a href="' . esc_url( $refresh_url ) . '">' . esc_html__( 'Jetzt aktualisieren', 'click-a-tree' ) . '</a>';
		echo '</p>';
	}
}
