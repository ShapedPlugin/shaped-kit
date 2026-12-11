/**
 * Wizard step 3, "Confirm it works": a read-only test prompt per product and a card that turns green
 * when the product logs its first call from the app.
 *
 * The activity log is polled only while this step is on screen (`watchFirstCall` stops on unmount).
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { testPrompt, watchFirstCall } from './firstCall';
import { useToast } from './Toast';

export const HELP_AFTER_MS = 60 * 1000;

/**
 * One product: its prompt with Copy, and the first-call card.
 *
 * @param {Object}              props             Props.
 * @param {Object}              props.product     Product (`slug`, `name`).
 * @param {number|Promise|null} [props.baseline]  Optional pre-captured log id baseline.
 * @param {Function}            props.onConnected Called once with the product when its first call arrives.
 * @return {Element} The product's card.
 */
const ProductCheck = ( { product, baseline = null, onConnected } ) => {
	const [ state, setState ] = useState( 'waiting' );
	const [ row, setRow ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ copied, setCopied ] = useState( false );
	const [ round, setRound ] = useState( 0 );
	const name = product.name || product.slug;
	const prompt = testPrompt( product );

	useEffect( () => {
		setState( 'waiting' );
		setError( '' );
		return watchFirstCall(
			product.slug,
			( change ) => {
				if ( 'error' === change.state ) {
					setError( change.message );
					return;
				}
				if ( 'connected' === change.state ) {
					setRow( change.row );
					onConnected( product );
				}
				setState( change.state );
			},
			// "Wait again" after a timeout starts a fresh watch from now rather than reusing the Step-2 baseline.
			round > 0 ? null : baseline
		);
		// `onConnected` is read when the call arrives; a new function must not restart the watch.
		// `baseline` is the Step-2 mark, used for the first watch only.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ product.slug, round ] );

	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText( prompt );
			setCopied( true );
			setTimeout( () => setCopied( false ), 2000 );
		} catch ( failure ) {
			setCopied( false );
		}
	};

	let card;
	if ( 'connected' === state ) {
		card = (
			<p className="shaped-kit-first-call-card is-connected">
				{ row?.app_password_name
					? sprintf(
							/* translators: 1: product name, 2: tool name, 3: outcome, 4: app name. */
							__(
								'%1$s received its first call: %2$s (%3$s) from %4$s.',
								'shaped-kit'
							),
							name,
							row.ability,
							row.outcome,
							row.app_password_name
					  )
					: sprintf(
							/* translators: 1: product name, 2: tool name, 3: outcome. */
							__(
								'%1$s received its first call: %2$s (%3$s).',
								'shaped-kit'
							),
							name,
							row?.ability,
							row?.outcome
					  ) }
			</p>
		);
	} else if ( 'timeout' === state ) {
		card = (
			<p className="shaped-kit-first-call-card is-timeout">
				{ __(
					'No call arrived in 10 minutes. Check that the app shows the server as connected, then wait again.',
					'shaped-kit'
				) }{ ' ' }
				<button
					type="button"
					className="button-link"
					onClick={ () => setRound( round + 1 ) }
				>
					{ __( 'Wait again', 'shaped-kit' ) }
				</button>
			</p>
		);
	} else {
		card = (
			<p className="shaped-kit-first-call-card is-waiting">
				{ __( 'Waiting for the first call…', 'shaped-kit' ) }
			</p>
		);
	}

	return (
		<li className="shaped-kit-confirm-product">
			<h4>{ name }</h4>
			{ prompt && (
				<div className="shaped-kit-snippet">
					<pre>
						<code>{ prompt }</code>
					</pre>
					<button type="button" className="button" onClick={ copy }>
						{ copied
							? __( 'Copied', 'shaped-kit' )
							: __( 'Copy prompt', 'shaped-kit' ) }
					</button>
				</div>
			) }
			<div role="status">{ card }</div>
			{ error && (
				<p className="shaped-kit-connect-error" role="alert">
					{ error }
				</p>
			) }
		</li>
	);
};

/**
 * @param {Object}   props                 Props.
 * @param {Object[]} props.products        Products the app was set up for.
 * @param {Object}   [props.baselines]     Optional map of product slug to Step-2 baseline log id/promise.
 * @param {Function} props.onBack          Back to step 2, where Test connection is.
 * @param {Function} [props.onNavigateTab] Tab navigation callback.
 * @return {Element} The step.
 */
const ConfirmStep = ( {
	products,
	baselines = {},
	onBack,
	onNavigateTab,
} ) => {
	const { toast } = useToast();
	const [ connected, setConnected ] = useState( () => new Set() );
	const [ late, setLate ] = useState( false );
	const toastRef = useRef( toast );
	toastRef.current = toast;

	useEffect( () => {
		const timer = setTimeout( () => setLate( true ), HELP_AFTER_MS );
		return () => clearTimeout( timer );
	}, [] );

	const onConnected = ( product ) => {
		setConnected(
			( previous ) => new Set( [ ...previous, product.slug ] )
		);
		toastRef.current.success(
			sprintf(
				/* translators: %s: product name. */
				__( '%s is connected.', 'shaped-kit' ),
				product.name || product.slug
			)
		);
	};

	return (
		<div className="shaped-kit-confirm">
			<p className="shaped-kit-card-note">
				{ __(
					'Ask the app the prompt below. Each product turns green when its first call arrives.',
					'shaped-kit'
				) }
			</p>
			<ul className="shaped-kit-confirm-list">
				{ products.map( ( product ) => (
					<ProductCheck
						key={ product.slug }
						product={ product }
						baseline={ baselines?.[ product.slug ] ?? null }
						onConnected={ onConnected }
					/>
				) ) }
			</ul>
			{ late && connected.size < products.length && (
				<div className="shaped-kit-confirm-help">
					<strong>
						{ __( 'Nothing after a minute?', 'shaped-kit' ) }
					</strong>
					<button type="button" className="button" onClick={ onBack }>
						{ __( 'Back to Test connection', 'shaped-kit' ) }
					</button>
					{ onNavigateTab && (
						<button
							type="button"
							className="button"
							onClick={ () => onNavigateTab( 'settings' ) }
						>
							{ __( 'Open Diagnostics', 'shaped-kit' ) }
						</button>
					) }
				</div>
			) }
		</div>
	);
};

export default ConfirmStep;
