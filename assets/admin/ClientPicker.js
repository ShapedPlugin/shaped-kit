/**
 * Step 1 of the connect wizard: pick the AI app, each tile saying how much work it takes (UI plan §5).
 */
import { useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { clients } from './snippets';

/** Tiles shown before "Show all". */
export const FEATURED = 8;

/**
 * Whether a client can sign in on this site now: the same rule the connect panel applies.
 *
 * @param {Object}      client A client from `clients()`.
 * @param {Object|null} oauth  OAuth settings, null while loading.
 * @return {boolean} True when sign-in works for it.
 */
export const signInReady = ( client, oauth ) =>
	true === oauth?.enabled &&
	( 'yes' === client.signIn ||
		( 'open-registration' === client.signIn &&
			true === oauth.open_registration ) );

/**
 * The tile's badge. An app whose own servers sign in, and that has no password setup (a `signin` client
 * without `signInNote`), cannot connect at all until sign-in is ready.
 *
 * @param {Object}      client A client from `clients()`.
 * @param {Object|null} oauth  OAuth settings, null while loading.
 * @return {{label: string, tone: string}} Badge text and tone (`info`, `warn` or `plain`).
 */
export const badgeFor = ( client, oauth ) => {
	const ready = signInReady( client, oauth );
	if ( 'signin' === client.kind ) {
		if ( ready ) {
			return { label: __( 'Sign in', 'shaped-kit' ), tone: 'info' };
		}
		if ( ! client.signInNote ) {
			return {
				label: __( 'Needs sign-in turned on', 'shaped-kit' ),
				tone: 'warn',
			};
		}
	}
	if ( 'command' === client.kind ) {
		return ready
			? {
					label: __( 'Paste a command, then sign in', 'shaped-kit' ),
					tone: 'info',
			  }
			: {
					label: __( 'Paste a command + password', 'shaped-kit' ),
					tone: 'plain',
			  };
	}
	if ( ready ) {
		// No password: the app opens this site's sign-in page by itself.
		return {
			label: __( 'Paste a config, then sign in', 'shaped-kit' ),
			tone: 'info',
		};
	}
	return {
		label: __( 'Paste a config + password', 'shaped-kit' ),
		tone: 'plain',
	};
};

/**
 * The app tiles with search and "Show all".
 *
 * @param {Object}      props          Props.
 * @param {Object|null} props.oauth    OAuth settings from the server, null while loading.
 * @param {string}      props.selected Key of the chosen app, or ''.
 * @param {Function}    props.onSelect Called with the key of the app picked.
 * @return {Element} The picker.
 */
const ClientPicker = ( { oauth, selected, onSelect } ) => {
	const [ query, setQuery ] = useState( '' );
	const [ showAll, setShowAll ] = useState( false );
	const grid = useRef( null );

	const all = clients();
	const needle = query.trim().toLowerCase();
	const matches = needle
		? all.filter( ( client ) =>
				client.label.toLowerCase().includes( needle )
		  )
		: all;
	const shown = needle || showAll ? matches : matches.slice( 0, FEATURED );

	// Arrow keys move along the tiles in reading order; Tab still leaves the group.
	const onKeyDown = ( event ) => {
		const keys = [
			'ArrowRight',
			'ArrowDown',
			'ArrowLeft',
			'ArrowUp',
			'Home',
			'End',
		];
		if ( ! keys.includes( event.key ) ) {
			return;
		}
		const tiles = [ ...grid.current.querySelectorAll( 'button' ) ];
		const index = tiles.indexOf( event.target );
		if ( -1 === index ) {
			return;
		}
		event.preventDefault();
		let next = index;
		if ( 'Home' === event.key ) {
			next = 0;
		} else if ( 'End' === event.key ) {
			next = tiles.length - 1;
		} else if ( 'ArrowRight' === event.key || 'ArrowDown' === event.key ) {
			next = Math.min( index + 1, tiles.length - 1 );
		} else {
			next = Math.max( index - 1, 0 );
		}
		tiles[ next ].focus();
	};

	return (
		<div className="shaped-kit-client-picker">
			<div className="shaped-kit-client-picker-bar">
				<p className="shaped-kit-client-picker-hint">
					{ __(
						'Pick the app you use. The badge says how much work it takes.',
						'shaped-kit'
					) }
				</p>
				<label className="shaped-kit-client-search">
					<span>{ __( 'Find an app', 'shaped-kit' ) }</span>
					<input
						type="search"
						value={ query }
						onChange={ ( event ) => setQuery( event.target.value ) }
					/>
				</label>
			</div>

			<div
				ref={ grid }
				className="shaped-kit-client-tiles"
				role="group"
				aria-label={ __( 'AI apps', 'shaped-kit' ) }
				onKeyDown={ onKeyDown }
			>
				{ shown.map( ( client ) => {
					const badge = badgeFor( client, oauth );
					return (
						<button
							key={ client.key }
							type="button"
							className={ `shaped-kit-client-tile${
								client.key === selected ? ' is-selected' : ''
							}` }
							aria-pressed={ client.key === selected }
							onClick={ () => onSelect( client.key ) }
						>
							<span className="shaped-kit-client-name">
								{ client.label }
							</span>
							<span
								className={ `shaped-kit-client-badge is-${ badge.tone }` }
							>
								{ badge.label }
							</span>
						</button>
					);
				} ) }
			</div>

			{ 0 === shown.length && (
				<p className="shaped-kit-client-empty" role="status">
					{ __(
						'No app matches. Clear the search and pick Other for any app that takes a URL and a header.',
						'shaped-kit'
					) }
				</p>
			) }

			{ ! needle && ! showAll && all.length > FEATURED && (
				<button
					type="button"
					className="button-link"
					onClick={ () => setShowAll( true ) }
				>
					{ sprintf(
						/* translators: %d: number of AI apps. */
						_n(
							'Show all %d app',
							'Show all %d apps',
							all.length,
							'shaped-kit'
						),
						all.length
					) }
				</button>
			) }
		</div>
	);
};

export default ClientPicker;
