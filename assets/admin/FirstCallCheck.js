/**
 * "Did it work?" check shown after a sign-in setup.
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { testPrompt, watchFirstCall } from './firstCall';

/**
 * "Did it work?" after a sign-in setup: on request, waits for the product's first tool call in the activity
 * log and offers a read-only prompt that makes one. Nothing is polled until the owner asks, and the watch
 * stops when this unmounts or the product changes.
 *
 * @param {Object} props         Props.
 * @param {Object} props.product The product to watch (`slug`, `name`).
 * @return {Element} The check.
 */
export const FirstCallCheck = ( { product } ) => {
	const [ state, setState ] = useState( 'idle' );
	const [ error, setError ] = useState( '' );
	const stop = useRef( null );

	useEffect( () => {
		setState( 'idle' );
		setError( '' );

		return () => {
			stop.current?.();
			stop.current = null;
		};
	}, [ product.slug ] );

	const start = () => {
		stop.current?.();
		setError( '' );
		setState( 'waiting' );
		stop.current = watchFirstCall( product.slug, ( change ) => {
			if ( 'error' === change.state ) {
				setError( change.message );
				return;
			}
			setState( change.state );
		} );
	};

	const prompt = testPrompt( product );

	return (
		<div className="shaped-kit-first-call">
			{ 'connected' === state ? (
				<div
					className="shaped-kit-notice shaped-kit-notice-good"
					role="status"
				>
					{ sprintf(
						/* translators: %s: product name. */
						__(
							'Connected: %s received its first call from the app.',
							'shaped-kit'
						),
						product.name || product.slug
					) }
				</div>
			) : (
				<button
					type="button"
					className="button"
					onClick={ start }
					disabled={ 'waiting' === state }
				>
					{ 'waiting' === state
						? __( 'Waiting for the first call…', 'shaped-kit' )
						: __(
								'I’ve added it: wait for the first call',
								'shaped-kit'
						  ) }
				</button>
			) }
			{ 'waiting' === state && prompt && (
				<div className="shaped-kit-snippet">
					<strong>
						{ __(
							'Ask the app this to make its first call:',
							'shaped-kit'
						) }
					</strong>
					<pre>
						<code>{ prompt }</code>
					</pre>
				</div>
			) }
			{ 'timeout' === state && (
				<div
					className="shaped-kit-notice shaped-kit-notice-warn"
					role="status"
				>
					{ __(
						'No call arrived in 10 minutes. Check that the app shows the server as connected, then wait again.',
						'shaped-kit'
					) }
				</div>
			) }
			{ error && (
				<div
					className="shaped-kit-notice shaped-kit-notice-bad"
					role="alert"
				>
					{ error }
				</div>
			) }
		</div>
	);
};
