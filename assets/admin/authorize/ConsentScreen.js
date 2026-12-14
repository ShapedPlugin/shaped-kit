/**
 * The OAuth consent screen. `AuthorizePage::prepare()` has already checked the request and stored the
 * pending authorization; this shows what will be granted and sends Allow or Deny to the decision route.
 *
 * - Every value from the app (its name, its host) is rendered as text, never as HTML, and no image is
 *   loaded: an app-supplied logo could track the user or dress up a phishing page.
 * - The redirect host arrives in its ASCII form (`xn--` for an internationalised name), so a look-alike
 *   domain is visible.
 * - The request goes through apiFetch: core gives it the REST root and the `wp_rest` nonce
 *   (wp-includes/script-loader.php:353-376), and apiFetch fetches a fresh nonce once if it has expired.
 * - Layout uses the dashboard's own classes (`.shaped-kit-app`, card, details list, notices from
 *   assets/admin/style.scss), so the page looks like the rest of the Kit without a second stylesheet.
 */
import apiFetch from '@wordpress/api-fetch';
import { useId, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Errors after which no new decision can succeed: the request is gone, answered or out of time.
 */
const FINAL = [ 'not_found', 'expired', 'already_decided' ];

/**
 * The private-use scheme callbacks the server accepts, exactly as `Params::PRIVATE_USE_REDIRECTS` lists them
 * (a test keeps the two lists equal).
 */
export const PRIVATE_USE_REDIRECTS = [
	'cursor://anysphere.cursor-mcp/oauth/callback',
];

/**
 * Only an http(s) address, or a listed private-use callback followed by its query, is followed. The server
 * sends the client's verified redirect URI; this keeps a `javascript:` value out of the address bar whatever
 * happens on the way. A listed callback is matched as a string prefix, not parsed: URL parsers differ on
 * non-special schemes.
 *
 * @param {*} url Value from the answer.
 * @return {boolean} Whether the browser may go there.
 */
export const isNavigable = ( url ) => {
	if ( typeof url !== 'string' ) {
		return false;
	}

	if (
		PRIVATE_USE_REDIRECTS.some(
			( callback ) =>
				url === callback || url.startsWith( `${ callback }?` )
		)
	) {
		return true;
	}

	try {
		return [ 'https:', 'http:' ].includes( new URL( url ).protocol );
	} catch ( failure ) {
		return false;
	}
};

/**
 * What to tell the user about a failed decision.
 *
 * @param {Object} error Rejection from apiFetch.
 * @return {string} Message.
 */
const errorMessage = ( error ) => {
	// A signed-out request is answered 401; reloading sends the user through the login page and back.
	if ( error?.data?.status === 401 ) {
		return __(
			'You are no longer signed in. Reload this page to sign in again.',
			'shaped-kit'
		);
	}

	return typeof error?.message === 'string' && error.message !== ''
		? error.message
		: __(
				'The site could not record your answer. Try again.',
				'shaped-kit'
		  );
};

/**
 * A failure message, in the dashboard's notice style.
 *
 * @param {Object} props
 * @param {string} props.message Message from the server.
 * @return {Element} Notice.
 */
const ErrorNotice = ( { message } ) => (
	<div
		className="shaped-kit-notice shaped-kit-notice-bad shaped-kit-oauth-inline-notice"
		role="alert"
	>
		{ message }
	</div>
);

/**
 * The page frame: the dashboard's canvas and header, narrowed to one card.
 *
 * @param {Object}  props
 * @param {Element} props.children Content.
 * @return {Element} Frame.
 */
const Frame = ( { children } ) => (
	<div className="shaped-kit-app" style={ { maxWidth: '760px' } }>
		<div className="shaped-kit-header">
			<h1>{ __( 'Connect an app', 'shaped-kit' ) }</h1>
		</div>
		{ children }
	</div>
);

/**
 * The consent screen.
 *
 * @param {Object} props
 * @param {Object} props.view The view `AuthorizePage::prepare()` built.
 * @return {Element} Screen.
 */
const ConsentScreen = ( { view } ) => {
	const [ picked, setPicked ] = useState( view?.resource || '' );
	const [ busy, setBusy ] = useState( false );
	const [ done, setDone ] = useState( false );
	const [ error, setError ] = useState( '' );
	const fieldId = useId();

	if ( ! view || view.type !== 'consent' ) {
		return (
			<Frame>
				<ErrorNotice
					message={
						typeof view?.message === 'string' && view.message !== ''
							? view.message
							: __(
									'This connection request cannot be shown. Start the connection again from the app.',
									'shaped-kit'
							  )
					}
				/>
			</Frame>
		);
	}

	const products = Array.isArray( view.products ) ? view.products : [];
	const fixed = view.resource !== '';
	const product = products.find( ( item ) => item.resource === picked );
	const productName = product ? product.name : picked;
	const appName = view.clientName;

	const decide = async ( allow ) => {
		setBusy( true );
		setError( '' );

		try {
			const answer = await apiFetch( {
				path: view.decisionPath,
				method: 'POST',
				data: {
					pending_id: view.pendingId,
					allow,
					resource: fixed ? '' : picked,
				},
			} );

			if ( ! isNavigable( answer?.redirect ) ) {
				throw new Error( '' );
			}

			setDone( true );
			window.location.assign( answer.redirect );
		} catch ( failure ) {
			setError( errorMessage( failure ) );
			setDone( FINAL.includes( failure?.code ) );
			setBusy( false );
		}
	};

	const locked = busy || done;

	return (
		<Frame>
			<div className="shaped-kit-card shaped-kit-authorize">
				<div className="shaped-kit-card-head">
					<div className="shaped-kit-card-title">
						<h2>
							{ sprintf(
								/* translators: %s: name the app gave itself. */
								__(
									'%s wants to connect to this site',
									'shaped-kit'
								),
								appName
							) }
						</h2>
					</div>
				</div>
				<p className="shaped-kit-card-note">
					{ __(
						'The app chose this name itself. The address below is where you will be sent after you answer.',
						'shaped-kit'
					) }
				</p>

				<dl className="shaped-kit-card-details">
					<div className="shaped-kit-detail">
						<dt>{ __( 'Returns to', 'shaped-kit' ) }</dt>
						<dd className="shaped-kit-authorize__host">
							<strong>{ view.redirectHost }</strong>
						</dd>
					</div>

					{ view.clientType === 'cimd' && (
						<div className="shaped-kit-detail">
							<dt>{ __( 'Publisher', 'shaped-kit' ) }</dt>
							<dd className="shaped-kit-authorize__publisher">
								{ view.publisherHost }
							</dd>
						</div>
					) }

					<div
						className="shaped-kit-detail"
						style={ { alignItems: 'flex-start' } }
					>
						<dt>{ __( 'Access', 'shaped-kit' ) }</dt>
						<dd>
							{ fixed ? (
								sprintf(
									/* translators: %s: product name. */
									__(
										"This app can use %s's AI tools with your permissions until you disconnect it.",
										'shaped-kit'
									),
									productName
								)
							) : (
								<fieldset>
									<legend>
										{ __(
											'Choose the product this app may use. It can use that product’s AI tools with your permissions until you disconnect it.',
											'shaped-kit'
										) }
									</legend>
									{ products.map( ( item, index ) => (
										<p key={ item.resource }>
											<label
												htmlFor={ `${ fieldId }-${ index }` }
											>
												<input
													id={ `${ fieldId }-${ index }` }
													type="radio"
													name="shaped-kit-product"
													value={ item.resource }
													checked={
														picked === item.resource
													}
													disabled={ locked }
													onChange={ () =>
														setPicked(
															item.resource
														)
													}
												/>{ ' ' }
												{ item.name }
											</label>
										</p>
									) ) }
								</fieldset>
							) }
						</dd>
					</div>
				</dl>

				{ view.loopback && (
					<div className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-oauth-inline-notice">
						{ __(
							'This app runs on your own computer. Allow it only if you are setting it up yourself, right now.',
							'shaped-kit'
						) }
					</div>
				) }

				<div className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-oauth-inline-notice">
					<strong>
						{ sprintf(
							/* translators: %s: name the app gave itself. */
							__(
								'Only allow this if you started the connection yourself in %s. If someone sent you this link, click Deny.',
								'shaped-kit'
							),
							appName
						) }
					</strong>
				</div>

				{ error !== '' && <ErrorNotice message={ error } /> }

				<div
					style={ {
						display: 'flex',
						flexWrap: 'wrap',
						alignItems: 'center',
						justifyContent: 'space-between',
						gap: '12px',
						marginTop: '20px',
						paddingTop: '20px',
						borderTop: '1px solid var(--sk-border)',
					} }
				>
					<p className="shaped-kit-card-note" style={ { margin: 0 } }>
						{ sprintf(
							/* translators: 1: user's display name, 2: user's roles. */
							__( 'Signed in as %1$s (%2$s).', 'shaped-kit' ),
							view.userName,
							( view.userRoles || [] ).join( ', ' )
						) }{ ' ' }
						<a href={ view.switchAccountUrl }>
							{ __( 'Not you? Switch account', 'shaped-kit' ) }
						</a>
					</p>
					<div style={ { display: 'flex', gap: '8px' } }>
						<button
							type="button"
							className="button"
							disabled={ locked }
							onClick={ () => decide( false ) }
						>
							{ __( 'Deny', 'shaped-kit' ) }
						</button>
						<button
							type="button"
							className="button button-primary"
							disabled={ locked || picked === '' }
							onClick={ () => decide( true ) }
						>
							{ __( 'Allow', 'shaped-kit' ) }
						</button>
					</div>
				</div>
			</div>
		</Frame>
	);
};

export default ConsentScreen;
