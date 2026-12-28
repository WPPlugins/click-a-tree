/**
 * Click A Tree - Cart-/Checkout-Block-Widget.
 *
 * Fuegt per Slot-Fill (ExperimentalOrderMeta) ein "Baum hinzufuegen"-Widget in den Block-basierten
 * Warenkorb UND Checkout ein. Mutiert den Warenkorb ueber die offiziellen cartStore-Actions
 * (add/change/remove), sodass der Client-State automatisch synchron bleibt.
 *
 * Klassisches JSX ueber wp.element: Die automatische Variante baute react/jsx-runtime fest ins Bundle
 * ein (bricht mit React 19), als WordPress-Skript gibt es sie erst ab 6.6.
 *
 * @jsxRuntime classic
 * @jsx createElement
 */
import { registerPlugin } from '@wordpress/plugins';
import { ExperimentalOrderMeta } from '@woocommerce/blocks-checkout';
import { cartStore } from '@woocommerce/block-data';
import { useSelect, useDispatch } from '@wordpress/data';
import {
	createElement,
	useState,
	useEffect,
	createInterpolateElement,
} from '@wordpress/element';
import { getSetting } from '@woocommerce/settings';
import { __, sprintf, _n } from '@wordpress/i18n';
import './style.scss';

const data = getSetting( 'click-a-tree-blocks_data', {} );
const PRODUCT_ID = parseInt( data.productId, 10 ) || 0;
const PRICE_HTML = data.priceHtml || '';

/**
 * Das Widget selbst.
 */
const ClickATreeWidget = () => {
	const { addItemToCart, changeCartItemQuantity, removeItemFromCart } =
		useDispatch( cartStore );

	const treeItem = useSelect( ( select ) => {
		const items = select( cartStore ).getCartData().items || [];
		return items.find( ( item ) => item.id === PRODUCT_ID );
	}, [] );

	const count = treeItem ? treeItem.quantity : 0;
	const [ qty, setQty ] = useState( count > 0 ? count : 1 );
	const [ busy, setBusy ] = useState( false );

	// Menge-Feld mit dem Warenkorb synchron halten - auch wenn die Menge ueber die
	// Warenkorb-Zeile geaendert oder der Baum entfernt wird. Feuert nur bei Aenderung
	// von count, kollidiert also nicht mit dem Tippen im Feld.
	useEffect( () => {
		setQty( count > 0 ? count : 1 );
	}, [ count ] );

	if ( ! PRODUCT_ID ) {
		return null;
	}

	const run = async ( fn ) => {
		setBusy( true );
		try {
			await fn();
		} catch ( e ) {
			// WooCommerce zeigt eigene Fehler-Notices in der Block-Notice-Area;
			// hier nur die Rejection abfangen, damit keine unhandled promise rejection entsteht.
		} finally {
			setBusy( false );
		}
	};

	const onApply = () =>
		run( async () => {
			const q = parseInt( qty, 10 );
			const quantity = isNaN( q ) || q < 0 ? 0 : q;
			if ( treeItem ) {
				if ( quantity <= 0 ) {
					await removeItemFromCart( treeItem.key );
				} else {
					await changeCartItemQuantity( treeItem.key, quantity );
				}
			} else if ( quantity > 0 ) {
				await addItemToCart( PRODUCT_ID, quantity );
			}
		} );

	const onRemove = () =>
		run( async () => {
			if ( treeItem ) {
				await removeItemFromCart( treeItem.key );
			}
		} );

	return (
		<div
			className={ `wc-block-components-totals-wrapper clickatree-block${
				busy ? ' is-busy' : ''
			}` }
		>
			<div className="clickatree-block__inner">
				<span className="clickatree-block__icon" aria-hidden="true">
					🌳
				</span>
				<div className="clickatree-block__body">
					<strong className="clickatree-block__title">
						{ __(
							'Plant a tree with your order',
							'click-a-tree'
						) }
					</strong>
					<p className="clickatree-block__desc">
						{ createInterpolateElement(
							sprintf(
								/* translators: %s: placeholder for the price span. */
								__(
									'%s per tree. We plant it for you.',
									'click-a-tree'
								),
								'<price/>'
							),
							{
								// Nur der serverseitig erzeugte Preis (wc_price) wird als HTML
								// eingesetzt; der uebersetzbare Text ringsum ist normaler React-Text.
								price: (
									<span
										dangerouslySetInnerHTML={ {
											__html: PRICE_HTML,
										} }
									/>
								),
							}
						) }
					</p>
					{ count > 0 && (
						<p className="clickatree-block__status">
							{ sprintf(
								/* translators: %d: number of trees. */
								_n(
									'%d tree in your order.',
									'%d trees in your order.',
									count,
									'click-a-tree'
								),
								count
							) }
						</p>
					) }
					<div className="clickatree-block__controls">
						<input
							type="number"
							min="0"
							step="1"
							className="clickatree-block__qty"
							value={ qty }
							disabled={ busy }
							onChange={ ( e ) => setQty( e.target.value ) }
							aria-label={ __( 'Number of trees', 'click-a-tree' ) }
						/>
						<button
							type="button"
							className="wc-block-components-button wp-element-button clickatree-block__btn"
							disabled={ busy }
							onClick={ onApply }
						>
							{ count > 0
								? __( 'Update', 'click-a-tree' )
								: __( 'Add a tree', 'click-a-tree' ) }
						</button>
						{ count > 0 && (
							<button
								type="button"
								className="clickatree-block__remove"
								disabled={ busy }
								onClick={ onRemove }
							>
								{ __( 'Remove', 'click-a-tree' ) }
							</button>
						) }
					</div>
				</div>
			</div>
		</div>
	);
};

registerPlugin( 'clickatree-tree-widget', {
	render: () => (
		<ExperimentalOrderMeta>
			<ClickATreeWidget />
		</ExperimentalOrderMeta>
	),
	scope: 'woocommerce-checkout',
} );
