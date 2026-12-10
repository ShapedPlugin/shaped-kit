/**
 * Toast notifications: the result of an action the owner just took (UI plan §6a).
 *
 * Persistent state, field errors and a secret shown once stay inline; only action results come here.
 * Success and info are polite and close by themselves; warning and error are assertive, and an error stays
 * until closed so a failure is never missed. Hover or keyboard focus pauses the timer (WCAG 2.2.1).
 */
import {
	createContext,
	useCallback,
	useContext,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/** How long each type stays, in ms; 0 stays until closed. */
export const DURATIONS = { success: 4000, info: 4000, warning: 4500, error: 0 };

/** Most toasts on screen; the oldest goes first. */
export const MAX_TOASTS = 4;

/** The same type and text again within this many ms refreshes the toast instead of adding a copy. */
export const DEDUPE_MS = 2000;

const ICONS = {
	success:
		'M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z',
	error: 'M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z',
	warning:
		'M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z',
	info: 'M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z',
};

const NOOP = {
	success: () => '',
	error: () => '',
	info: () => '',
	warning: () => '',
	dismiss: () => {},
};

const ToastContext = createContext( null );

let counter = 0;

/**
 * One toast: icon, text, close button and, for one that closes by itself, a progress bar.
 *
 * @param {Object}   props           Props.
 * @param {Object}   props.item      The toast (`type`, `text`, `rev`).
 * @param {Function} props.onDismiss Closes it.
 * @param {Function} props.onHold    Called with true when hover or focus should pause it, false to resume.
 * @return {Element} The toast.
 */
const ToastItem = ( { item, onDismiss, onHold } ) => {
	const [ hover, setHover ] = useState( false );
	const [ focus, setFocus ] = useState( false );
	const held = hover || focus;

	useEffect( () => {
		onHold( held );
	}, [ held ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const urgent = 'error' === item.type || 'warning' === item.type;

	return (
		<div
			className={ `shaped-kit-toast shaped-kit-toast-${ item.type }${
				held ? ' is-paused' : ''
			}` }
			role={ urgent ? 'alert' : 'status' }
			onMouseEnter={ () => setHover( true ) }
			onMouseLeave={ () => setHover( false ) }
			onFocus={ () => setFocus( true ) }
			onBlur={ ( event ) => {
				// Focus moving inside the toast is not leaving it.
				if ( ! event.currentTarget.contains( event.relatedTarget ) ) {
					setFocus( false );
				}
			} }
		>
			<svg
				className="shaped-kit-toast-icon"
				width="18"
				height="18"
				viewBox="0 0 20 20"
				fill="currentColor"
				aria-hidden="true"
			>
				<path
					fillRule="evenodd"
					d={ ICONS[ item.type ] }
					clipRule="evenodd"
				/>
			</svg>
			<div className="shaped-kit-toast-text">{ item.text }</div>
			<button
				type="button"
				className="shaped-kit-toast-close"
				onClick={ onDismiss }
				aria-label={ __( 'Dismiss', 'shaped-kit' ) }
			>
				&times;
			</button>
			{ DURATIONS[ item.type ] > 0 && (
				<div
					key={ item.rev }
					className="shaped-kit-toast-progress"
					style={ {
						animationDuration: `${ DURATIONS[ item.type ] }ms`,
					} }
				/>
			) }
		</div>
	);
};

/**
 * Holds the toasts and their timers, and renders them after its children.
 *
 * @param {Object}  props          Props.
 * @param {Element} props.children The app.
 * @return {Element} The provider.
 */
export const ToastProvider = ( { children } ) => {
	// The list lives in a ref so a call can see what an earlier call in the same tick added.
	const list = useRef( [] );
	const timers = useRef( {} );
	const [ toasts, setToasts ] = useState( [] );

	const publish = () => setToasts( [ ...list.current ] );

	const clearTimer = ( id ) => {
		clearTimeout( timers.current[ id ]?.handle );
		delete timers.current[ id ];
	};

	const dismiss = useCallback( ( id ) => {
		clearTimer( id );
		list.current = list.current.filter( ( item ) => item.id !== id );
		publish();
	}, [] );

	const schedule = useCallback(
		( id, ms ) => {
			clearTimeout( timers.current[ id ]?.handle );
			timers.current[ id ] = {
				handle: setTimeout( () => dismiss( id ), ms ),
				end: Date.now() + ms,
				remaining: ms,
			};
		},
		[ dismiss ]
	);

	const hold = useCallback(
		( id, held ) => {
			const timer = timers.current[ id ];
			if ( ! timer ) {
				return;
			}
			if ( held && timer.handle ) {
				clearTimeout( timer.handle );
				timer.handle = null;
				timer.remaining = Math.max( 0, timer.end - Date.now() );
			} else if ( ! held && ! timer.handle ) {
				schedule( id, timer.remaining );
			}
		},
		[ schedule ]
	);

	const add = useCallback(
		( type, text ) => {
			// Text only: a REST error object or markup is never rendered as HTML.
			if ( 'string' !== typeof text || '' === text.trim() ) {
				return '';
			}

			const now = Date.now();
			const twin = list.current.find(
				( item ) =>
					item.type === type &&
					item.text === text &&
					now - item.at < DEDUPE_MS
			);
			if ( twin ) {
				twin.at = now;
				twin.rev += 1;
				const timer = timers.current[ twin.id ];
				if ( timer && ! timer.handle ) {
					// Paused under the pointer or focus: refresh the time left, start it on resume.
					timer.remaining = DURATIONS[ type ];
				} else if ( DURATIONS[ type ] > 0 ) {
					schedule( twin.id, DURATIONS[ type ] );
				}
				publish();
				return twin.id;
			}

			const id = `shaped-kit-toast-${ ++counter }`;
			const next = [
				...list.current,
				{ id, type, text, at: now, rev: 0 },
			];
			next.slice( 0, -MAX_TOASTS ).forEach( ( item ) =>
				clearTimer( item.id )
			);
			list.current = next.slice( -MAX_TOASTS );
			if ( DURATIONS[ type ] > 0 ) {
				schedule( id, DURATIONS[ type ] );
			}
			publish();
			return id;
		},
		[ schedule ]
	);

	useEffect(
		() => () =>
			Object.values( timers.current ).forEach( ( timer ) =>
				clearTimeout( timer.handle )
			),
		[]
	);

	const toast = useMemo(
		() => ( {
			success: ( text ) => add( 'success', text ),
			info: ( text ) => add( 'info', text ),
			warning: ( text ) => add( 'warning', text ),
			error: ( text ) => add( 'error', text ),
			dismiss,
		} ),
		[ add, dismiss ]
	);

	return (
		<ToastContext.Provider value={ toast }>
			{ children }
			<div
				className="shaped-kit-toasts"
				role="region"
				aria-label={ __( 'Notifications', 'shaped-kit' ) }
			>
				{ toasts.map( ( item ) => (
					<ToastItem
						key={ item.id }
						item={ item }
						onDismiss={ () => dismiss( item.id ) }
						onHold={ ( held ) => hold( item.id, held ) }
					/>
				) ) }
			</div>
		</ToastContext.Provider>
	);
};

/**
 * The toast methods. Outside a provider they do nothing, so a panel can be tested or mounted alone.
 *
 * @return {{toast: {success: Function, info: Function, warning: Function, error: Function, dismiss: Function}}} Methods.
 */
export const useToast = () => ( { toast: useContext( ToastContext ) || NOOP } );
