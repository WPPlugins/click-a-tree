<?php
/**
 * Cart-/Checkout-Widget (Classic).
 *
 * Zeigt auf der Warenkorb- und der Checkout-Seite ein Widget, mit dem die Kundin Baeume zu ihrer
 * Bestellung hinzufuegt. Legt das versteckte Baum-Produkt in den Warenkorb (Menge = Anzahl Baeume).
 * Aenderungen laufen per AJAX (auf dem Checkout ohne Reload, damit keine Eingaben verloren gehen).
 *
 * @package ClickATree
 */

// Kein Direktzugriff.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cart-/Checkout-Widget.
 */
class Click_A_Tree_Cart {

	/**
	 * AJAX-Action-Name.
	 */
	const AJAX_ACTION = 'clickatree_update_tree';

	/**
	 * Nonce-Action.
	 */
	const NONCE_ACTION = 'clickatree_cart';

	/**
	 * Haengt alle Hooks ein.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );

		// Widget auf Warenkorb- und Checkout-Seite (Classic-Templates).
		add_action( 'woocommerce_cart_collaterals', array( __CLASS__, 'render_widget' ) );
		add_action( 'woocommerce_review_order_before_payment', array( __CLASS__, 'render_widget' ) );

		// AJAX (auch fuer Gaeste: nopriv).
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'ajax_update_tree' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( __CLASS__, 'ajax_update_tree' ) );
	}

	/**
	 * Laedt JS + CSS nur auf Warenkorb/Checkout.
	 *
	 * @return void
	 */
	public static function enqueue_assets() {
		if ( ! function_exists( 'is_cart' ) || ( ! is_cart() && ! is_checkout() ) ) {
			return;
		}

		if ( ! self::get_product_id() || ! Click_A_Tree_Rules::can_sell() ) {
			return;
		}

		wp_enqueue_style(
			'clickatree-cart',
			CLICK_A_TREE_URL . 'public/css/cart-widget.css',
			array(),
			CLICK_A_TREE_VERSION
		);

		wp_enqueue_script(
			'clickatree-cart',
			CLICK_A_TREE_URL . 'public/js/cart-widget.js',
			array( 'jquery' ),
			CLICK_A_TREE_VERSION,
			true
		);

		wp_localize_script(
			'clickatree-cart',
			'clickatreeCart',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::AJAX_ACTION,
				'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
				'context' => is_checkout() ? 'checkout' : 'cart',
				'i18n'    => array(
					'error'        => __( 'Something went wrong.', 'click-a-tree' ),
					'networkError' => __( 'Network error. Please try again.', 'click-a-tree' ),
				),
			)
		);
	}

	/**
	 * Produkt-ID des Baum-Produkts.
	 *
	 * @return int
	 */
	protected static function get_product_id() {
		return class_exists( 'Click_A_Tree_Product' ) ? Click_A_Tree_Product::get_product_id() : 0;
	}

	/**
	 * Findet den Cart-Item-Key des Baum-Produkts (leerer String, wenn nicht im Warenkorb).
	 *
	 * @return string
	 */
	protected static function get_tree_cart_key() {
		if ( ! WC()->cart ) {
			return '';
		}

		foreach ( WC()->cart->get_cart() as $key => $item ) {
			if ( Click_A_Tree_Product::is_tree_id( $item['product_id'] ) ) {
				return $key;
			}
		}

		return '';
	}

	/**
	 * Aktuelle Anzahl Baeume im Warenkorb.
	 *
	 * @return int
	 */
	protected static function get_tree_count() {
		$key = self::get_tree_cart_key();

		if ( ! $key ) {
			return 0;
		}

		$cart = WC()->cart->get_cart();

		return isset( $cart[ $key ] ) ? (int) $cart[ $key ]['quantity'] : 0;
	}

	/**
	 * Rendert das Widget (auch als AJAX-Antwort wiederverwendet).
	 *
	 * @return void
	 */
	public static function render_widget() {
		$product_id = self::get_product_id();

		if ( ! $product_id || ! WC()->cart || ! Click_A_Tree_Rules::can_sell() ) {
			return;
		}

		$product = wc_get_product( $product_id );

		if ( ! $product ) {
			return;
		}

		$count       = self::get_tree_count();
		$price_html  = WC()->cart->get_product_price( $product );
		$total_html  = WC()->cart->get_product_subtotal( $product, max( 1, $count ) );
		?>
		<div class="clickatree-widget" id="clickatree-widget">
			<span class="clickatree-widget__icon" aria-hidden="true">&#127795;</span>
			<div class="clickatree-widget__body">
				<strong class="clickatree-widget__title">
					<?php echo esc_html__( 'Plant a tree with your order', 'click-a-tree' ); ?>
				</strong>
				<p class="clickatree-widget__desc">
					<?php
					/* translators: %s: placeholder for the price span. */
					printf( esc_html__( '%s per tree. We plant it for you.', 'click-a-tree' ), wp_kses_post( $price_html ) );
					?>
				</p>

				<?php if ( $count > 0 ) : ?>
					<p class="clickatree-widget__status">
						<?php
						printf(
							/* translators: 1: number of trees, 2: formatted total. */
							esc_html( _n( '%1$s tree in your order (%2$s)', '%1$s trees in your order (%2$s)', $count, 'click-a-tree' ) ),
							esc_html( number_format_i18n( $count ) ),
							wp_kses_post( $total_html )
						);
						?>
					</p>
				<?php endif; ?>

				<div class="clickatree-widget__controls">
					<label class="screen-reader-text" for="clickatree-widget-qty">
						<?php echo esc_html__( 'Number of trees', 'click-a-tree' ); ?>
					</label>
					<input type="number" min="0" max="<?php echo esc_attr( Click_A_Tree_Rules::MAX_TREES ); ?>" step="1" id="clickatree-widget-qty"
						class="clickatree-widget__qty" value="<?php echo esc_attr( max( 1, $count ) ); ?>" />
					<button type="button" class="clickatree-widget__btn button">
						<?php
						echo $count > 0
							? esc_html__( 'Update', 'click-a-tree' )
							: esc_html__( 'Add a tree', 'click-a-tree' );
						?>
					</button>
					<?php if ( $count > 0 ) : ?>
						<button type="button" class="clickatree-widget__remove">
							<?php echo esc_html__( 'Remove', 'click-a-tree' ); ?>
						</button>
					<?php endif; ?>
				</div>
				<span class="clickatree-widget__msg" role="status"></span>
			</div>
		</div>
		<?php
	}

	/**
	 * Rendert das Widget und gibt es als String zurueck (fuer die AJAX-Antwort).
	 *
	 * @return string
	 */
	protected static function get_widget_html() {
		ob_start();
		self::render_widget();

		return ob_get_clean();
	}

	/**
	 * AJAX-Handler: fuegt Baeume hinzu, setzt die Menge oder entfernt sie (Menge 0).
	 *
	 * @return void
	 */
	public static function ajax_update_tree() {
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );

		$product_id = self::get_product_id();

		if ( ! $product_id ) {
			wp_send_json_error( array( 'message' => __( 'Tree product not found.', 'click-a-tree' ) ) );
		}

		if ( ! Click_A_Tree_Rules::can_sell() ) {
			wp_send_json_error( array( 'message' => __( 'Trees are not available right now.', 'click-a-tree' ) ) );
		}

		if ( ! WC()->cart ) {
			wp_send_json_error( array( 'message' => __( 'Cart is not available.', 'click-a-tree' ) ) );
		}

		$quantity = isset( $_POST['quantity'] ) ? absint( wp_unslash( $_POST['quantity'] ) ) : 0;
		$key      = self::get_tree_cart_key();
		$error    = Click_A_Tree_Rules::quantity_error( $quantity );

		if ( '' !== $error ) {
			wp_send_json_error( array( 'message' => $error ) );
		}

		if ( 0 === $quantity ) {
			if ( $key ) {
				WC()->cart->remove_cart_item( $key );
			}
		} elseif ( $key ) {
			WC()->cart->set_quantity( $key, $quantity, true );
		} else {
			$added = WC()->cart->add_to_cart( $product_id, $quantity );

			if ( ! $added ) {
				wp_send_json_error( array( 'message' => __( 'The tree could not be added.', 'click-a-tree' ) ) );
			}
		}

		WC()->cart->calculate_totals();

		wp_send_json_success(
			array(
				'widget' => self::get_widget_html(),
				'count'  => self::get_tree_count(),
			)
		);
	}
}
