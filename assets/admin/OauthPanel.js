import { useCallback, useEffect, useId, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	disconnectAllOauthConnections,
	disconnectOauthConnection,
	describeError,
	fetchOauthConnections,
	fetchOauthPolicy,
	fetchOauthSettings,
	saveOauthPolicy,
	saveOauthSettings,
} from './api';
import {
	DISCOVERY_EVENT,
	clearDiscoveryPass,
	discoveryPass,
	guidance,
	runDiscovery,
} from './discoveryTest';
import { useToast } from './Toast';

const DEFAULT_CAPABILITY = 'manage_options';

const asArray = ( value ) => ( Array.isArray( value ) ? value : [] );

const lines = ( text ) =>
	text
		.split( /\r?\n/ )
		.map( ( value ) => value.trim() )
		.filter( Boolean );

// The keys OauthController::self_checks() answers with.
const checkLabel = ( key ) =>
	( {
		home_https: __(
			'The site address (home URL) uses HTTPS.',
			'shaped-kit'
		),
		siteurl_https: __( 'The WordPress address uses HTTPS.', 'shaped-kit' ),
		https_request: __(
			'WordPress sees this page as loaded over HTTPS. Behind a proxy that ends HTTPS, set HTTPS for WordPress in wp-config.php.',
			'shaped-kit'
		),
		pretty_urls: __( 'Pretty permalinks are on.', 'shaped-kit' ),
		host_root: __(
			'The site is installed at the root of its domain.',
			'shaped-kit'
		),
		loopback_as: __(
			'The site can reach its own sign-in discovery address.',
			'shaped-kit'
		),
		loopback_token: __(
			'The site can reach its own token endpoint.',
			'shaped-kit'
		),
		loopback_mcp: __(
			'A product’s MCP endpoint asks unsigned callers to sign in.',
			'shaped-kit'
		),
		loopback_prm: __(
			'The site names its real address when asked under another host name.',
			'shaped-kit'
		),
	} )[ key ] || key;

const formatTime = ( timestamp ) =>
	timestamp
		? new Date( timestamp * 1000 ).toLocaleString()
		: __( 'Never', 'shaped-kit' );

// Refusals older than this are no longer shown (review F5).
// Policy save refusals that are about the form's values, so they are said under the form.
const POLICY_REFUSALS = [
	'invalid_policy',
	'invalid_affected_apps',
	'affected_apps_changed',
];

const REFUSAL_SHOWN_FOR = 7 * 24 * 60 * 60;

const refusalReason = ( reason ) =>
	( {
		address_limit: __(
			'one address reached its limit of 10 registrations in 10 minutes.',
			'shaped-kit'
		),
		pool_full: __(
			'the site already holds 200 registered apps that were never used.',
			'shaped-kit'
		),
	} )[ reason ];

const recentRefusal = ( refused ) => {
	const now = Math.floor( Date.now() / 1000 );
	if (
		! refused ||
		! Number.isInteger( refused.at ) ||
		refused.at > now ||
		now - refused.at > REFUSAL_SHOWN_FOR ||
		! refusalReason( refused.reason )
	) {
		return null;
	}
	return refused;
};

const appName = ( app ) =>
	app.client_name || app.client_id || __( 'Unknown app', 'shaped-kit' );

const OauthPanel = () => {
	const fieldId = useId();
	const [ settings, setSettings ] = useState( null );
	const [ policy, setPolicy ] = useState( null );
	const [ connections, setConnections ] = useState( [] );
	const [ mode, setMode ] = useState( 'any' );
	const [ origins, setOrigins ] = useState( '' );
	const [ cimdUrls, setCimdUrls ] = useState( '' );
	const [ capability, setCapability ] = useState( '' );
	const { toast } = useToast();
	// Only a failed first load stays in the panel; later results are toasts (UI plan section 6a).
	const [ error, setError ] = useState( '' );
	// Refusals of a field's value stay next to that field.
	const [ capabilityError, setCapabilityError ] = useState( '' );
	const [ policyError, setPolicyError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ disconnecting, setDisconnecting ] = useState( {} );
	const [ disableCount, setDisableCount ] = useState( null );
	const [ failedChecks, setFailedChecks ] = useState( [] );
	const [ confirmAll, setConfirmAll ] = useState( false );
	const [ affected, setAffected ] = useState( [] );
	// A pass from this panel or from the connect drawer; it lapses a little before the server's credential.
	const [ browserDiscoveryCredential, setBrowserDiscoveryCredential ] =
		useState( discoveryPass );
	const [ discovering, setDiscovering ] = useState( false );
	const [ discoveryNote, setDiscoveryNote ] = useState( null );

	useEffect( () => {
		const receive = () => setBrowserDiscoveryCredential( discoveryPass() );
		window.addEventListener( DISCOVERY_EVENT, receive );
		// Re-read every few seconds so the button goes when the pass expires.
		const timer = setInterval( receive, 5000 );
		return () => {
			window.removeEventListener( DISCOVERY_EVENT, receive );
			clearInterval( timer );
		};
	}, [] );

	const testDiscoveryHere = () => {
		setDiscovering( true );
		setDiscoveryNote( null );
		runDiscovery()
			.then( ( outcome ) => {
				setBrowserDiscoveryCredential( discoveryPass() );
				if ( outcome.guidanceKey ) {
					setDiscoveryNote( {
						ok: false,
						text: guidance[ outcome.guidanceKey ],
					} );
					return;
				}
				const failed = outcome.results
					.flatMap( ( result ) => result.steps )
					.find( ( item ) => ! item.ok );
				setDiscoveryNote(
					failed
						? { ok: false, text: failed.message }
						: {
								ok: true,
								text: __(
									'The browser discovery test passed.',
									'shaped-kit'
								),
						  }
				);
			} )
			.catch( ( failure ) =>
				setDiscoveryNote( { ok: false, text: describeError( failure ) } )
			)
			.finally( () => setDiscovering( false ) );
	};

	const showPolicy = ( nextPolicy ) => {
		setMode( nextPolicy?.policy?.mode || 'any' );
		setOrigins( asArray( nextPolicy?.policy?.origins ).join( '\n' ) );
		setCimdUrls( asArray( nextPolicy?.policy?.cimd_urls ).join( '\n' ) );
	};

	// Every action that can end connections reloads all three, so no list or count is left stale.
	// The form fields are reset only on the first load, so a refresh never drops the owner's edits.
	const refresh = useCallback(
		( resetForm ) =>
			Promise.all( [
				fetchOauthSettings(),
				fetchOauthPolicy(),
				fetchOauthConnections(),
			] )
				.then( ( [ nextSettings, nextPolicy, nextConnections ] ) => {
					setSettings( nextSettings );
					setPolicy( nextPolicy );
					setConnections( asArray( nextConnections ) );
					if ( resetForm ) {
						setCapability(
							nextSettings?.connect_capability ||
								DEFAULT_CAPABILITY
						);
						showPolicy( nextPolicy );
					}
				} )
				.catch( ( failure ) =>
					resetForm
						? setError( describeError( failure ) )
						: toast.error( describeError( failure ) )
				),
		[ toast ]
	);

	useEffect( () => {
		refresh( true );
	}, [ refresh ] );

	const start = () => {
		setBusy( true );
	};

	// Only the switch fields are sent: an unsaved capability edit must neither ride along nor block it.
	const saveSwitch = ( enabled, confirmed = false, turnOnAnyway = false ) => {
		start();
		setFailedChecks( [] );
		const data = { enabled };
		if ( ! enabled && confirmed ) {
			data.confirm_disable = true;
		}
		if ( enabled && turnOnAnyway && browserDiscoveryCredential ) {
			data.turn_on_anyway = true;
			data.browser_discovery_credential = browserDiscoveryCredential;
		}
		return saveOauthSettings( data )
			.then( ( next ) => {
				if ( enabled && turnOnAnyway ) {
					// The server ends the credential once it has turned OAuth on.
					clearDiscoveryPass();
					setBrowserDiscoveryCredential( '' );
				}
				setSettings( next );
				setDisableCount( null );
				toast.success(
					enabled
						? __( 'OAuth is on.', 'shaped-kit' )
						: __( 'OAuth is off.', 'shaped-kit' )
				);
				return refresh( false );
			} )
			.catch( ( failure ) => {
				if ( failure?.code === 'confirmation_required' ) {
					setDisableCount(
						Number( failure?.data?.connections ) || 0
					);
					return;
				}
				if ( failure?.code === 'self_check_failed' ) {
					// The checks box says OAuth stays off and lists why; a toast would repeat it.
					setFailedChecks(
						Object.entries( failure?.data?.checks || {} )
							.filter( ( [ , check ] ) => ! check?.ok )
							.map( ( [ key ] ) => key )
					);
					return;
				}
				toast.error( describeError( failure ) );
			} )
			.finally( () => setBusy( false ) );
	};

	const saveCapability = ( event ) => {
		event.preventDefault();
		start();
		setCapabilityError( '' );
		saveOauthSettings( { connect_capability: capability.trim() } )
			.then( ( next ) => {
				setSettings( next );
				setCapability( next?.connect_capability || capability.trim() );
				toast.success(
					__( 'Connection capability saved.', 'shaped-kit' )
				);
				return refresh( false );
			} )
			.catch( ( failure ) =>
				failure?.code === 'invalid_capability'
					? setCapabilityError( describeError( failure ) )
					: toast.error( describeError( failure ) )
			)
			.finally( () => setBusy( false ) );
	};

	// Saved on its own, like the capability: it never ends a connection, so nothing else is reloaded.
	const saveOpenRegistration = ( open ) => {
		start();
		saveOauthSettings( { open_registration: open } )
			.then( ( next ) => {
				setSettings( next );
				toast.success(
					next?.open_registration
						? __( 'Open registration is on.', 'shaped-kit' )
						: __( 'Open registration is off.', 'shaped-kit' )
				);
			} )
			.catch( ( failure ) => toast.error( describeError( failure ) ) )
			.finally( () => setBusy( false ) );
	};

	// A confirmation stands for the list the owner saw; any edit to the policy withdraws it.
	const editPolicy = ( setter ) => ( value ) => {
		setter( value );
		setAffected( [] );
	};

	const savePolicy = ( event ) => {
		event?.preventDefault();
		start();
		setPolicyError( '' );
		const data = {
			mode,
			origins: lines( origins ),
			cimd_urls: lines( cimdUrls ),
		};
		if ( affected.length > 0 ) {
			data.confirm_tighten = true;
			data.affected_client_ids = affected.map( ( app ) => app.client_id );
		}
		saveOauthPolicy( data )
			.then( ( next ) => {
				setPolicy( next );
				showPolicy( next );
				setAffected( [] );
				toast.success( __( 'Trust policy saved.', 'shaped-kit' ) );
				return refresh( false );
			} )
			.catch( ( failure ) => {
				if (
					failure?.code === 'confirmation_required' ||
					failure?.code === 'affected_apps_changed'
				) {
					setAffected( asArray( failure?.data?.affected_apps ) );
				}
				// The confirmation box explains a first refusal; a refused policy is said under the form.
				if ( failure?.code === 'confirmation_required' ) {
					return;
				}
				if ( POLICY_REFUSALS.includes( failure?.code ) ) {
					setPolicyError( describeError( failure ) );
					return;
				}
				toast.error( describeError( failure ) );
			} )
			.finally( () => setBusy( false ) );
	};

	const disconnect = ( id ) => {
		setDisconnecting( ( current ) => ( { ...current, [ id ]: true } ) );
		disconnectOauthConnection( id )
			.catch( ( failure ) => {
				// Already gone (another admin, an account change): the row goes either way.
				if ( failure?.code !== 'connection_not_found' ) {
					throw failure;
				}
			} )
			.then( () => {
				setConnections( ( current ) =>
					current.filter( ( app ) => app.id !== id )
				);
				toast.success( __( 'Connection disconnected.', 'shaped-kit' ) );
				return refresh( false );
			} )
			.catch( ( failure ) => toast.error( describeError( failure ) ) )
			.finally( () =>
				setDisconnecting( ( current ) => ( {
					...current,
					[ id ]: false,
				} ) )
			);
	};

	const disconnectAll = () => {
		start();
		disconnectAllOauthConnections( true )
			.then( () => {
				setConnections( [] );
				setConfirmAll( false );
				toast.success(
					__(
						'All OAuth connections were disconnected.',
						'shaped-kit'
					)
				);
				return refresh( false );
			} )
			.catch( ( failure ) => toast.error( describeError( failure ) ) )
			.finally( () => setBusy( false ) );
	};

	if ( ! settings || ! policy ) {
		if ( error ) {
			return (
				<div className="shaped-kit-error" role="alert">
					<span>{ error }</span>
					<button
						type="button"
						className="button"
						onClick={ () => {
							setError( '' );
							refresh( true );
						} }
					>
						{ __( 'Retry', 'shaped-kit' ) }
					</button>
				</div>
			);
		}
		return (
			<section
				className="shaped-kit-oauth-panel"
				aria-label={ __( 'OAuth settings', 'shaped-kit' ) }
				aria-busy="true"
			>
				<div className="shaped-kit-oauth-card">
					<span className="screen-reader-text">
						{ __( 'Loading OAuth settings…', 'shaped-kit' ) }
					</span>
					<div className="shaped-kit-oauth-skeleton" aria-hidden="true">
						<span className="shaped-kit-skeleton-line is-title" />
						<span className="shaped-kit-skeleton-line is-wide" />
						<span className="shaped-kit-oauth-skeleton-toggle" />
						<span className="shaped-kit-skeleton-line is-medium" />
						<span className="shaped-kit-skeleton-line is-short" />
						<div className="shaped-kit-oauth-skeleton-fields">
							<span />
							<span />
						</div>
						<span className="shaped-kit-skeleton-line is-title" />
						<div className="shaped-kit-oauth-skeleton-table">
							<span />
							<span />
							<span />
						</div>
					</div>
				</div>
			</section>
		);
	}

	const loopbackFailed = failedChecks.some( ( key ) =>
		key.startsWith( 'loopback_' )
	);
	const loopbackOnly =
		failedChecks.length > 0 &&
		failedChecks.every( ( key ) => key.startsWith( 'loopback_' ) );
	const isEnabled = Boolean( settings.enabled );

	return (
		<section
			className="shaped-kit-oauth-panel"
			aria-label={ __( 'OAuth settings', 'shaped-kit' ) }
		>
			<div className="shaped-kit-card shaped-kit-oauth-card">
				<header className="shaped-kit-card-head">
					<div className="shaped-kit-oauth-head-intro">
						<div className="shaped-kit-card-title">
							<h2>{ __( 'OAuth connections', 'shaped-kit' ) }</h2>
							<span className="shaped-kit-badge">
								{ __( 'Beta', 'shaped-kit' ) }
							</span>
							<span
								className={ `shaped-kit-pill ${
									isEnabled
										? 'shaped-kit-pill-good'
										: 'shaped-kit-pill-off'
								}` }
							>
								{ isEnabled
									? __( 'Enabled', 'shaped-kit' )
									: __( 'Disabled', 'shaped-kit' ) }
							</span>
						</div>
						<p className="shaped-kit-card-note">
							{ __(
								'Allow approved AI apps to connect to this site through OAuth sign-in.',
								'shaped-kit'
							) }
						</p>
					</div>

					<label
						className="shaped-kit-switch"
						htmlFor="shaped-kit-oauth-enabled"
					>
						<span className="screen-reader-text">
							{ __( 'Enable OAuth', 'shaped-kit' ) }
						</span>
						<input
							id="shaped-kit-oauth-enabled"
							type="checkbox"
							role="switch"
							checked={ isEnabled }
							disabled={ busy }
							onChange={ ( event ) =>
								saveSwitch( event.target.checked )
							}
						/>
						<span
							className="shaped-kit-switch-track"
							aria-hidden="true"
						/>
					</label>
				</header>

				<div className="shaped-kit-oauth-card-body">
					{ settings.paused_insecure_address && (
						<div
							className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-oauth-paused"
							role="note"
						>
							<p>
								{ __(
									'OAuth is switched on but paused: the WordPress Address or Site Address in Settings → General is not https. Sign-ins and connected apps stop until both use https, then resume on their own.',
									'shaped-kit'
								) }
							</p>
							<button
								type="button"
								className="button"
								disabled={ busy }
								onClick={ () => saveSwitch( false ) }
							>
								{ __( 'Turn off completely', 'shaped-kit' ) }
							</button>
						</div>
					) }
					{ settings.paused_insecure_request && (
						<div
							className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-oauth-paused"
							role="note"
						>
							<p>
								{ __(
									'OAuth is switched on, but this page reached WordPress over plain HTTP, so OAuth answers nothing over this connection. If the site sits behind a proxy that ends HTTPS, set HTTPS for WordPress in wp-config.php.',
									'shaped-kit'
								) }
							</p>
						</div>
					) }
					{ failedChecks.length > 0 && (
						<div className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-oauth-checks">
							<p>
								<strong>
									{ __(
										'OAuth stays off until these checks pass:',
										'shaped-kit'
									) }
								</strong>
							</p>
							<ul>
								{ failedChecks.map( ( key ) => (
									<li key={ key }>{ checkLabel( key ) }</li>
								) ) }
							</ul>
							{ loopbackOnly && (
								<div className="shaped-kit-oauth-loopback-help">
									<p>
										{ __(
											'Only the checks the site runs against itself failed, and some hosts block those. Run the discovery test from this browser instead; if it passes, you can turn OAuth on anyway.',
											'shaped-kit'
										) }
									</p>
									<div className="shaped-kit-oauth-actions">
										<button
											type="button"
											className="button"
											disabled={ discovering || busy }
											onClick={ testDiscoveryHere }
										>
											{ discovering
												? __(
														'Testing discovery…',
														'shaped-kit'
												  )
												: __(
														'Test discovery',
														'shaped-kit'
												  ) }
										</button>
									</div>
									{ discoveryNote && (
										<p
											className={ `shaped-kit-notice ${
												discoveryNote.ok
													? 'shaped-kit-notice-good'
													: 'shaped-kit-notice-bad'
											} shaped-kit-oauth-inline-notice` }
											role="status"
										>
											{ discoveryNote.text }
										</p>
									) }
								</div>
							) }
							{ loopbackFailed && ! loopbackOnly && (
								<p>
									{ __(
										'Fix the other checks first: only the self-calling checks can be skipped.',
										'shaped-kit'
									) }
								</p>
							) }
						</div>
					) }

					{ loopbackOnly && browserDiscoveryCredential && (
						<div className="shaped-kit-notice shaped-kit-notice-good shaped-kit-oauth-confirmation">
							<p>
								{ __(
									'The browser discovery test passed. You can turn OAuth on even though the site cannot run its loopback checks.',
									'shaped-kit'
								) }
							</p>
							<div className="shaped-kit-oauth-actions">
								<button
									type="button"
									className="button button-primary"
									disabled={ busy }
									onClick={ () =>
										saveSwitch( true, false, true )
									}
								>
									{ __( 'Turn on anyway', 'shaped-kit' ) }
								</button>
							</div>
						</div>
					) }

					{ settings.checks_skipped && (
						<div
							className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-oauth-inline-notice"
							role="note"
						>
							{ __(
								'Self-checks skipped: loopback blocked.',
								'shaped-kit'
							) }
						</div>
					) }

					{ disableCount !== null && (
						<div
							role="alert"
							className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-oauth-confirmation"
						>
							<p>
								{ sprintf(
									/* translators: %d: number of active connections. */
									_n(
										'Turning OAuth off disconnects %d active connection. Turning it on again does not bring it back.',
										'Turning OAuth off disconnects %d active connections. Turning it on again does not bring them back.',
										disableCount,
										'shaped-kit'
									),
									disableCount
								) }
							</p>
							<div className="shaped-kit-oauth-actions">
								<button
									type="button"
									className="button button-primary"
									disabled={ busy }
									onClick={ () => saveSwitch( false, true ) }
								>
									{ __( 'Confirm and turn off', 'shaped-kit' ) }
								</button>
								<button
									type="button"
									className="button"
									disabled={ busy }
									onClick={ () => setDisableCount( null ) }
								>
									{ __( 'Cancel', 'shaped-kit' ) }
								</button>
							</div>
						</div>
					) }

					<form
						className="shaped-kit-oauth-subsection"
						onSubmit={ saveCapability }
					>
						<div className="shaped-kit-oauth-field">
							<label htmlFor="shaped-kit-oauth-capability">
								{ __( 'Who can connect AI apps', 'shaped-kit' ) }
							</label>
							<div className="shaped-kit-oauth-input-group">
								<input
									id="shaped-kit-oauth-capability"
									type="text"
									className="regular-text"
									value={ capability }
									aria-describedby="shaped-kit-oauth-capability-help"
									onChange={ ( event ) =>
										setCapability( event.target.value )
									}
								/>
								<button
									type="submit"
									className="button"
									disabled={ busy }
								>
									{ __( 'Save capability', 'shaped-kit' ) }
								</button>
							</div>
							<p
								id="shaped-kit-oauth-capability-help"
								className="description"
							>
								{ __(
									'A WordPress capability. The default, manage_options, means administrators only.',
									'shaped-kit'
								) }
							</p>
							{ capabilityError && (
								<p
									className="shaped-kit-connect-error"
									role="alert"
								>
									{ capabilityError }
								</p>
							) }
						</div>
						{ capability.trim() !== DEFAULT_CAPABILITY && (
							<div
								className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-oauth-inline-notice"
								role="note"
							>
								{ __(
									'Every user who has this capability can connect an AI app that acts as them, with all of their permissions. A broad capability such as “read” lets every subscriber connect.',
									'shaped-kit'
								) }
							</div>
						) }
					</form>

					<div className="shaped-kit-oauth-subsection shaped-kit-oauth-field">
						<label htmlFor="shaped-kit-oauth-open-registration">
							<input
								id="shaped-kit-oauth-open-registration"
								type="checkbox"
								checked={ !! settings.open_registration }
								disabled={ busy }
								aria-describedby="shaped-kit-oauth-open-registration-help"
								onChange={ ( event ) =>
									saveOpenRegistration( event.target.checked )
								}
							/>{ ' ' }
							{ __(
								'Allow open registration (older apps)',
								'shaped-kit'
							) }
						</label>
						<p
							id="shaped-kit-oauth-open-registration-help"
							className="description"
						>
							{ __(
								'Claude and ChatGPT identify themselves with a published app document and do not need this. Turn it on only for an app that asks to register first. Apps that already registered keep working while it is off.',
								'shaped-kit'
							) }
						</p>
						{ settings.open_registration && (
							<div
								className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-oauth-inline-notice"
								role="note"
							>
								{ __(
									'While this is on, anyone can register an app, up to 10 every 10 minutes from one address. Each sign-in still needs a user’s approval on the consent screen.',
									'shaped-kit'
								) }
							</div>
						) }
						{ recentRefusal( settings.registration_refused ) && (
							<div
								className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-oauth-inline-notice"
								role="note"
							>
								{ sprintf(
									/* translators: 1: date and time, 2: reason for the refusal. */
									__(
										'Registrations were refused on %1$s: %2$s',
										'shaped-kit'
									),
									formatTime(
										settings.registration_refused.at
									),
									refusalReason(
										settings.registration_refused.reason
									)
								) }
							</div>
						) }
					</div>
				</div>
			</div>

			<div className="shaped-kit-card shaped-kit-oauth-card">
				<header className="shaped-kit-card-head">
					<div className="shaped-kit-oauth-head-intro">
						<h2>{ __( 'Trust policy', 'shaped-kit' ) }</h2>
						<p className="shaped-kit-card-note">
							{ __(
								'Choose whether any client may request sign-in or restrict connections to specific callback origins and metadata URLs.',
								'shaped-kit'
							) }
						</p>
					</div>
				</header>

				<div className="shaped-kit-oauth-card-body">
					<form onSubmit={ savePolicy }>
						<fieldset className="shaped-kit-oauth-fieldset">
							<legend>
								{ __( 'Which apps may connect', 'shaped-kit' ) }
							</legend>
							<div className="shaped-kit-oauth-radio-grid">
								{ /* The label's text is in its <strong>, deeper than the rule looks. */ }
								{ /* eslint-disable-next-line jsx-a11y/label-has-associated-control */ }
								<label
									className={ `shaped-kit-oauth-radio-card ${
										mode === 'any' ? 'is-selected' : ''
									}` }
									htmlFor={ `${ fieldId }-mode-any` }
								>
									<input
										id={ `${ fieldId }-mode-any` }
										type="radio"
										name="shaped-kit-oauth-mode"
										checked={ mode === 'any' }
										onChange={ () =>
											editPolicy( setMode )( 'any' )
										}
									/>
									<span className="shaped-kit-oauth-radio-copy">
										<strong>
											{ __(
												'Any registered app',
												'shaped-kit'
											) }
										</strong>
										<span className="description">
											{ __(
												'Allowed users still review and approve each app on the consent screen.',
												'shaped-kit'
											) }
										</span>
									</span>
								</label>
								{ /* eslint-disable-next-line jsx-a11y/label-has-associated-control */ }
								<label
									className={ `shaped-kit-oauth-radio-card ${
										mode === 'only' ? 'is-selected' : ''
									}` }
									htmlFor={ `${ fieldId }-mode-only` }
								>
									<input
										id={ `${ fieldId }-mode-only` }
										type="radio"
										name="shaped-kit-oauth-mode"
										checked={ mode === 'only' }
										onChange={ () =>
											editPolicy( setMode )( 'only' )
										}
									/>
									<span className="shaped-kit-oauth-radio-copy">
										<strong>
											{ __(
												'Only these apps',
												'shaped-kit'
											) }
										</strong>
										<span className="description">
											{ __(
												'Allow only redirect origins and metadata URLs listed below.',
												'shaped-kit'
											) }
										</span>
									</span>
								</label>
							</div>
						</fieldset>

						{ mode === 'only' && (
							<div className="shaped-kit-oauth-policy-grid">
								<div className="shaped-kit-oauth-field">
									<label htmlFor="shaped-kit-oauth-origins">
										{ __(
											'Allowed app origins, one per line',
											'shaped-kit'
										) }
									</label>
									<textarea
										id="shaped-kit-oauth-origins"
										rows="4"
										placeholder={
											'https://claude.ai\nhttps://chatgpt.com'
										}
										value={ origins }
										onChange={ ( event ) =>
											editPolicy( setOrigins )(
												event.target.value
											)
										}
									/>
								</div>
								<div className="shaped-kit-oauth-field">
									<label htmlFor="shaped-kit-oauth-cimd">
										{ __(
											'Allowed metadata URLs, one per line',
											'shaped-kit'
										) }
									</label>
									<textarea
										id="shaped-kit-oauth-cimd"
										rows="4"
										placeholder="https://claude.ai/oauth/claude-code-client-metadata"
										value={ cimdUrls }
										onChange={ ( event ) =>
											editPolicy( setCimdUrls )(
												event.target.value
											)
										}
									/>
								</div>
							</div>
						) }

						<div className="shaped-kit-oauth-form-actions">
							<button
								type="submit"
								className="button button-primary"
								disabled={ busy }
							>
								{ __( 'Save trust policy', 'shaped-kit' ) }
							</button>
						</div>
						{ policyError && (
							<p
								className="shaped-kit-connect-error"
								role="alert"
							>
								{ policyError }
							</p>
						) }
					</form>

					{ affected.length > 0 && (
						<div
							role="alert"
							className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-oauth-confirmation"
						>
							<p>
								<strong>
									{ __(
										'Saving this policy disconnects these apps:',
										'shaped-kit'
									) }
								</strong>
							</p>
							<ul>
								{ affected.map( ( app ) => (
									<li key={ app.client_id }>
										<strong>{ appName( app ) }</strong>{ ' ' }
										{ sprintf(
											/* translators: %d: number of connections. */
											_n(
												'(%d connection)',
												'(%d connections)',
												Number( app.connections ) || 0,
												'shaped-kit'
											),
											Number( app.connections ) || 0
										) }
										{ app.reason ? ` — ${ app.reason }` : '' }
									</li>
								) ) }
							</ul>
							<div className="shaped-kit-oauth-actions">
								<button
									type="button"
									className="button button-primary"
									disabled={ busy }
									onClick={ () => savePolicy() }
								>
									{ __(
										'Confirm and save policy',
										'shaped-kit'
									) }
								</button>
							</div>
						</div>
					) }
				</div>
			</div>

			<div className="shaped-kit-card shaped-kit-oauth-card">
				<header className="shaped-kit-card-head">
					<div className="shaped-kit-oauth-head-intro">
						<div className="shaped-kit-card-title">
							<h2>{ __( 'Connected apps', 'shaped-kit' ) }</h2>
							<span className="shaped-kit-badge">
								{ connections.length }
							</span>
						</div>
						<p className="shaped-kit-card-note">
							{ __(
								'Active OAuth connections granted on this site. Disconnecting revokes tokens immediately.',
								'shaped-kit'
							) }
						</p>
					</div>

					{ connections.length > 0 && ! confirmAll && (
						<button
							type="button"
							className="button"
							onClick={ () => setConfirmAll( true ) }
						>
							{ __( 'Disconnect all', 'shaped-kit' ) }
						</button>
					) }
				</header>

				<div className="shaped-kit-oauth-card-body">
					{ confirmAll && (
						<div
							role="alert"
							className="shaped-kit-notice shaped-kit-notice-warn shaped-kit-oauth-confirmation"
						>
							<p>
								{ __(
									'Disconnect every connected app, for every user?',
									'shaped-kit'
								) }
							</p>
							<div className="shaped-kit-oauth-actions">
								<button
									type="button"
									className="button button-primary"
									disabled={ busy }
									onClick={ disconnectAll }
								>
									{ __(
										'Confirm disconnect all',
										'shaped-kit'
									) }
								</button>
								<button
									type="button"
									className="button"
									disabled={ busy }
									onClick={ () => setConfirmAll( false ) }
								>
									{ __( 'Cancel', 'shaped-kit' ) }
								</button>
							</div>
						</div>
					) }

					{ connections.length === 0 ? (
						<div className="shaped-kit-oauth-empty">
							<p>{ __( 'No connected apps.', 'shaped-kit' ) }</p>
						</div>
					) : (
						<div className="shaped-kit-table-wrapper">
							<table className="widefat striped shaped-kit-oauth-table">
								<thead>
									<tr>
										<th>{ __( 'App', 'shaped-kit' ) }</th>
										<th>
											{ __( 'Identity', 'shaped-kit' ) }
										</th>
										<th>{ __( 'User', 'shaped-kit' ) }</th>
										<th>
											{ __( 'Product', 'shaped-kit' ) }
										</th>
										<th>
											{ __( 'Connected', 'shaped-kit' ) }
										</th>
										<th>
											{ __( 'Last used', 'shaped-kit' ) }
										</th>
										<th className="shaped-kit-oauth-actions-col">
											<span className="screen-reader-text">
												{ __( 'Actions', 'shaped-kit' ) }
											</span>
										</th>
									</tr>
								</thead>
								<tbody>
									{ connections.map( ( app ) => (
										<ConnectionRow
											key={ app.id }
											app={ app }
											busy={ Boolean(
												disconnecting[ app.id ]
											) }
											onDisconnect={ () =>
												disconnect( app.id )
											}
										/>
									) ) }
								</tbody>
							</table>
						</div>
					) }
				</div>
			</div>
		</section>
	);
};

// A registered (DCR) app only declares where it returns to, so that is all the row may claim; only a
// metadata-document app has a publisher host no one else can use (PRD E331).
const ConnectionRow = ( { app, busy, onDisconnect } ) => {
	const returnsTo = asArray( app.redirect_hosts ).join( ', ' ) || '-';
	let userNote = '';
	if ( ! app.user_exists ) {
		userNote = __(
			'This user no longer exists. Disconnect the app.',
			'shaped-kit'
		);
	} else if ( ! app.user_can_connect ) {
		userNote = __(
			'This user may no longer connect apps, so the app is refused. Disconnect it.',
			'shaped-kit'
		);
	}

	return (
		<tr>
			<td>
				<strong className="shaped-kit-oauth-app-name">
					{ appName( app ) }
				</strong>
			</td>
			<td className="shaped-kit-oauth-identity">
				{ app.client_type === 'cimd' && (
					<div>
						{ sprintf(
							/* translators: %s: host of the app's client ID URL. */
							__( 'Published by: %s', 'shaped-kit' ),
							app.publisher_host || '-'
						) }
					</div>
				) }
				<div>
					{ sprintf(
						/* translators: %s: hosts the app returns to after sign-in. */
						__( 'Returns to: %s', 'shaped-kit' ),
						returnsTo
					) }
				</div>
				{ app.client_type !== 'cimd' && (
					<div className="description">
						{ __(
							'Self-registered; the publisher is not verified.',
							'shaped-kit'
						) }
					</div>
				) }
			</td>
			<td>
				<span>
					{ app.user_exists
						? app.user_name
						: __( 'Deleted user', 'shaped-kit' ) }
				</span>
				{ userNote && (
					<div className="shaped-kit-oauth-row-warn">{ userNote }</div>
				) }
			</td>
			<td>{ app.product_name || app.resource }</td>
			<td className="shaped-kit-oauth-time">
				{ formatTime( app.connected_at ) }
			</td>
			<td className="shaped-kit-oauth-time">
				{ formatTime( app.last_used_at ) }
			</td>
			<td className="shaped-kit-oauth-actions-col">
				<button
					type="button"
					className="button"
					disabled={ busy }
					aria-label={ sprintf(
						/* translators: %s: app name. */
						__( 'Disconnect %s', 'shaped-kit' ),
						appName( app )
					) }
					onClick={ onDisconnect }
				>
					{ __( 'Disconnect', 'shaped-kit' ) }
				</button>
			</td>
		</tr>
	);
};

export default OauthPanel;
