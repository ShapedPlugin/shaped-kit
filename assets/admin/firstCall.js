/**
 * The "waiting for the first call" check after an owner connects an AI client.
 *
 * It reads the activity log (admin only, through the nonce-checked REST route) and reports states;
 * it renders nothing, so any panel can show them.
 */
import { __, sprintf } from '@wordpress/i18n';
import { describeError, fetchLogs } from './api';
import { productToolsCatalog } from './toolsCatalog';

export const POLL_MS = 3000;
export const LIMIT_MS = 10 * 60 * 1000;

/**
 * A read-only prompt that makes the client call the product's context tool.
 *
 * The tool is named as the client sees it: the adapter turns `/` in an ability name into `-`.
 *
 * @param {{slug: string, name: string}} product The product.
 * @return {string} The prompt, or an empty string when the product has no context tool.
 */
export const testPrompt = ( product ) => {
	const ability = `${ product?.slug }/get-context`;
	const tools = productToolsCatalog[ product?.slug ] || [];

	if ( ! tools.some( ( tool ) => tool.name === ability ) ) {
		return '';
	}

	return sprintf(
		/* translators: 1: an MCP tool name, 2: a product name. */
		__(
			'Use the %1$s tool to check my %2$s setup and tell me what it reports.',
			'shaped-kit'
		),
		ability.replace( '/', '-' ),
		product.name || product.slug
	);
};

/**
 * Read the newest audit-log id for a product so a watch started later still notices calls made after
 * this moment. Returns `null` when the log cannot be read so the watcher falls back to its own first poll.
 *
 * @param {string} slug Product slug.
 * @return {Promise<number|null>} Latest row id (0 when empty), or null on failure/missing slug.
 */
export const latestLogId = ( slug ) => {
	if ( ! slug ) {
		return Promise.resolve( null );
	}

	return fetchLogs( { product: slug, per_page: 1 } )
		.then( ( answer ) => Number( answer?.items?.[ 0 ]?.id ) || 0 )
		.catch( () => null );
};

const validBaseline = ( value ) =>
	Number.isInteger( value ) && value >= 0 ? value : null;

/**
 * Watch the activity log until the product records a call newer than the baseline.
 *
 * When no `initialBaseline` is given, the first answer sets the baseline so rows from before the watch
 * never count. One request at a time: the next poll is scheduled only after the previous answer. A failed
 * request is reported once per watch and polling goes on, so a passing network fault neither floods the
 * screen nor ends the watch. A missing log table answers like an empty one, so it ends in `timeout`.
 *
 * @param {string}                   slug              Product slug.
 * @param {Function}                 onChange          Called with `{state: 'connected', row}`, `{state: 'timeout'}` or `{state: 'error', message}`.
 * @param {number|Promise|null}      [initialBaseline] Optional log id (or promise resolving to one) captured earlier.
 * @return {Function} Stops the watch; call it on unmount.
 */
export const watchFirstCall = ( slug, onChange, initialBaseline = null ) => {
	let stopped = false;
	let timer = null;
	let baseline = validBaseline( initialBaseline );
	let reported = false;
	const started = Date.now();

	const stop = () => {
		stopped = true;
		clearTimeout( timer );
	};

	const next = () => {
		if ( stopped ) {
			return;
		}

		if ( Date.now() - started >= LIMIT_MS ) {
			onChange( { state: 'timeout' } );
			return;
		}

		timer = setTimeout( poll, POLL_MS );
	};

	const poll = () =>
		fetchLogs( { product: slug, per_page: 1 } )
			.then( ( answer ) => {
				if ( stopped ) {
					return;
				}

				const row = answer?.items?.[ 0 ];
				const id = Number( row?.id ) || 0;

				if ( null === baseline ) {
					baseline = id;
				} else if ( id > baseline && row.product === slug ) {
					onChange( { state: 'connected', row } );
					return;
				}

				next();
			} )
			.catch( ( failure ) => {
				if ( stopped ) {
					return;
				}

				if ( ! reported ) {
					reported = true;
					onChange( {
						state: 'error',
						message: describeError( failure ),
					} );
				}

				next();
			} );

	if ( slug ) {
		if ( null === baseline && 'function' === typeof initialBaseline?.then ) {
			Promise.resolve( initialBaseline )
				.then(
					( resolved ) => {
						baseline = validBaseline( resolved );
					},
					() => {
						baseline = null;
					}
				)
				.then( () => {
					if ( ! stopped ) {
						poll();
					}
				} );
		} else {
			poll();
		}
	}

	return stop;
};
