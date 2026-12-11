/**
 * The application password path of a connection: create or paste a password, the text to paste for the
 * chosen app, and the connection test, as the connect wizard shows it. `AppPasswordsCard` is the same
 * create and revoke on their own, for the Connections tab.
 *
 * The password lives in page memory and, for a while, in this browser (`passwordStore`); it goes nowhere
 * except into the text the owner copies and the test request to this site.
 */
import { useEffect, useId, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { createAppPassword, describeError, revokeAppPasswords } from './api';
import { resultTone, summariseHeader, testConnection } from './connectionTest';
import { isLocalSite } from './hostCheck';
import {
	PASSWORD_TTL_MS,
	clearPassword,
	loadPassword,
	savePassword,
	storageKeyFor,
} from './passwordStore';
import { buildSnippet, clientConfigFile, clients } from './snippets';
import { useToast } from './Toast';

/**
 * Why WordPress will not make an application password, in a sentence.
 *
 * @param {string} reason Reason code from the overview.
 * @return {string} The sentence.
 */
const unavailableText = ( reason ) => {
	switch ( reason ) {
		case 'site_disabled':
			return __(
				'Application passwords are off on this site. WordPress needs HTTPS for them, or on a dev machine set WP_ENVIRONMENT_TYPE=local in wp-config.php or environment variables. If behind a reverse proxy terminating SSL, forward X-Forwarded-Proto and configure wp-config.php.',
				'shaped-kit'
			);
		case 'user_disabled':
			return __(
				'Application passwords are off for your user account.',
				'shaped-kit'
			);
		case 'unsupported':
			return __(
				'This WordPress version does not support application passwords.',
				'shaped-kit'
			);
		default:
			return __(
				'Application passwords are not available right now.',
				'shaped-kit'
			);
	}
};

/** Page event that carries a password change to every `useCredentials()` on the page. */
const PASSWORD_EVENT = 'shaped-kit-password';

/**
 * The username and password the owner set up, with the copy kept in this browser until it expires.
 * Every copy on the page follows a change made in any one of them, so a password revoked on one tab is
 * not still offered by the connect steps on another.
 *
 * @param {Object} support The overview's `app_password` part (`user_login`).
 * @return {{username: string, setUsername: Function, password: string, updatePassword: Function, expiresAt: number}} Credentials.
 */
export const useCredentials = ( support ) => {
	const storageKey = storageKeyFor( support?.user_login );
	const [ username, setUsername ] = useState( support?.user_login || '' );
	// The password a refresh would lose, kept for a while by `passwordStore`.
	const [ kept ] = useState( () => loadPassword( storageKey ) );
	const [ password, setPassword ] = useState( kept.password );
	const [ expiresAt, setExpiresAt ] = useState( kept.expiresAt );

	const updatePassword = ( val ) => {
		const expires = savePassword( storageKey, val );
		setPassword( val );
		setExpiresAt( expires );
		// The value travels in the event: where storage is blocked, the others have nothing to re-read.
		window.dispatchEvent(
			new window.CustomEvent( PASSWORD_EVENT, {
				detail: { key: storageKey, password: val, expiresAt: expires },
			} )
		);
	};

	useEffect( () => {
		const receive = ( event ) => {
			if ( event.detail?.key !== storageKey ) {
				return;
			}
			setPassword( event.detail.password );
			setExpiresAt( event.detail.expiresAt );
		};
		window.addEventListener( PASSWORD_EVENT, receive );
		return () => window.removeEventListener( PASSWORD_EVENT, receive );
	}, [ storageKey ] );

	// When the time is up the password goes from the page as well as from storage.
	useEffect( () => {
		if ( ! expiresAt ) {
			return undefined;
		}

		const timer = setTimeout(
			() => {
				clearPassword( storageKey );
				setPassword( '' );
				setExpiresAt( 0 );
			},
			Math.max( expiresAt - Date.now(), 0 )
		);

		return () => clearTimeout( timer );
	}, [ expiresAt, storageKey ] );

	return { username, setUsername, password, updatePassword, expiresAt };
};

/**
 * Password setup for one app and the products in scope.
 *
 * @param {Object}   props             Props.
 * @param {string}   props.client      Client key.
 * @param {Object[]} props.products    Products that are on, with their endpoint.
 * @param {Object}   props.support     The overview's `app_password` part.
 * @param {Object}   props.environment The overview's `environment` part.
 * @param {Object}   props.credentials From `useCredentials()`.
 * @return {Element} The setup.
 */
const PasswordSetup = ( {
	client,
	products,
	support = {},
	environment = {},
	credentials,
} ) => {
	const { username, password, updatePassword, expiresAt } = credentials;
	// Explicit label links (`htmlFor`), which voice-control software needs even on a wrapping label.
	const fieldId = useId();
	const current = clients().find( ( item ) => item.key === client );
	const [ showPassword, setShowPassword ] = useState( false );
	const [ localDev, setLocalDev ] = useState( () =>
		products.some( ( product ) => isLocalSite( product.endpoint_url ) )
	);
	const [ isCreating, setIsCreating ] = useState( false );
	const [ isRevoking, setIsRevoking ] = useState( false );
	const [ created, setCreated ] = useState( null );
	const [ revokedNotice, setRevokedNotice ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ copied, setCopied ] = useState( false );
	const [ results, setResults ] = useState( null );
	const [ pendingTests, setPendingTests ] = useState( 0 );
	const latestTest = useRef( 0 );
	const isTesting = pendingTests > 0;

	const snippet = buildSnippet( client, {
		products,
		username,
		password,
		localDev,
	} );

	const create = () => {
		setIsCreating( true );
		setError( '' );
		setCreated( null );
		setRevokedNotice( '' );

		// One password per client, and making another never revokes the ones already in use: a client that
		// is set up keeps working. Revoking is its own button.
		createAppPassword(
			sprintf(
				/* translators: %s: the name of the AI client the password is for. */
				__( 'Shaped Kit MCP - %s', 'shaped-kit' ),
				current?.label || ''
			)
		)
			.then( ( made ) => {
				credentials.setUsername( made.username );
				credentials.updatePassword( made.password );
				setCreated( made );
			} )
			.catch( ( failure ) => setError( describeError( failure ) ) )
			.finally( () => setIsCreating( false ) );
	};

	const handleRevoke = () => {
		setIsRevoking( true );
		setError( '' );
		setRevokedNotice( '' );

		revokeAppPasswords()
			.then( ( result ) => {
				credentials.updatePassword( '' );
				setCreated( null );
				setRevokedNotice(
					result?.message ||
						__(
							'Shaped Kit application passwords revoked.',
							'shaped-kit'
						)
				);
			} )
			.catch( ( failure ) => setError( describeError( failure ) ) )
			.finally( () => setIsRevoking( false ) );
	};

	// What was typed or switched on is what a result was about. When either changes, the result is
	// no longer true of the screen, so it goes, and an answer still on its way is dropped.
	useEffect( () => {
		latestTest.current += 1;
		setResults( null );
	}, [ credentials.username, credentials.password, products ] );

	const runTest = () => {
		const run = ++latestTest.current;

		setPendingTests( ( count ) => count + 1 );
		setResults( null );

		Promise.all(
			products.map( ( product ) =>
				testConnection( product, {
					username: credentials.username,
					password: credentials.password,
				} )
			)
		)
			.then( ( answers ) => {
				if ( run === latestTest.current ) {
					setResults( answers );
				}
			} )
			.finally( () => setPendingTests( ( count ) => count - 1 ) );
	};

	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText( snippet );
			setCopied( true );
			setTimeout( () => setCopied( false ), 2000 );
		} catch ( failure ) {
			setCopied( false );
		}
	};

	const configFile = clientConfigFile( client );

	const downloadConfig = () => {
		if ( ! snippet || ! configFile ) {
			return;
		}
		try {
			if (
				typeof window.Blob !== 'function' ||
				! window.URL ||
				typeof window.URL.createObjectURL !== 'function'
			) {
				return;
			}
			const blob = new window.Blob( [ snippet ], {
				type: 'application/json',
			} );
			const url = window.URL.createObjectURL( blob );
			const anchor = document.createElement( 'a' );
			anchor.href = url;
			anchor.download = configFile.download;
			document.body.appendChild( anchor );
			anchor.click();
			document.body.removeChild( anchor );
			// Revoked a moment later: revoking during the click can cancel the download in some browsers.
			setTimeout( () => window.URL.revokeObjectURL( url ), 1000 );
		} catch ( failure ) {
			// Environment without download support.
		}
	};

	return (
		<div className="shaped-kit-password-setup">
			<div className="shaped-kit-create">
				<button
					type="button"
					className="button button-primary"
					onClick={ create }
					disabled={ ! support.available || isCreating }
				>
					{ isCreating
						? __( 'Creating…', 'shaped-kit' )
						: __( 'Create application password', 'shaped-kit' ) }
				</button>
				<button
					type="button"
					className="button"
					onClick={ handleRevoke }
					disabled={ ! support.available || isRevoking }
					title={ __(
						'Delete every password Shaped Kit made for your user, including the one saved in this browser. Passwords you made yourself are not touched.',
						'shaped-kit'
					) }
				>
					{ isRevoking
						? __( 'Revoking…', 'shaped-kit' )
						: __(
								'Revoke all Shaped Kit passwords',
								'shaped-kit'
						  ) }
				</button>
				{ support.manage_url && (
					<a
						href={ support.manage_url }
						className="button"
						target="_blank"
						rel="noopener noreferrer"
					>
						{ __( 'Manage passwords', 'shaped-kit' ) }
					</a>
				) }
			</div>

			{ ! support.available && (
				<p className="shaped-kit-card-note">
					{ unavailableText( support.reason ) }
				</p>
			) }

			{ created && (
				<p className="shaped-kit-created" role="status">
					{ sprintf(
						/* translators: %s: the name the password was given. */
						__(
							'Created "%s". WordPress shows this password only once, so copy the text below now.',
							'shaped-kit'
						),
						created.name
					) }
				</p>
			) }

			{ revokedNotice && (
				<p className="shaped-kit-created" role="status">
					{ revokedNotice }
				</p>
			) }

			{ error && (
				<p className="shaped-kit-connect-error" role="alert">
					{ error }
				</p>
			) }

			{
				<div className="shaped-kit-credentials">
					<label htmlFor={ `${ fieldId }-username` }>
						<span>{ __( 'Username', 'shaped-kit' ) }</span>
						<input
							id={ `${ fieldId }-username` }
							type="text"
							value={ username }
							autoComplete="off"
							onChange={ ( event ) =>
								credentials.setUsername( event.target.value )
							}
						/>
					</label>
					<label htmlFor={ `${ fieldId }-password` }>
						<span>
							{ __( 'Application password', 'shaped-kit' ) }
						</span>
						<span className="shaped-kit-password">
							<input
								id={ `${ fieldId }-password` }
								type={ showPassword ? 'text' : 'password' }
								value={ password }
								// "off" is ignored by password managers. "new-password" is not: it stops
								// a saved login being dropped into the field without React hearing of it,
								// which left the field and the text below it disagreeing.
								autoComplete="new-password"
								onChange={ ( event ) =>
									updatePassword( event.target.value )
								}
							/>
							<button
								type="button"
								className="button"
								aria-pressed={ showPassword }
								onClick={ () =>
									setShowPassword( ! showPassword )
								}
							>
								{ showPassword
									? __( 'Hide', 'shaped-kit' )
									: __( 'Show', 'shaped-kit' ) }
							</button>
							{ password && (
								<button
									type="button"
									className="button"
									title={ __(
										'Remove the password from this page and this browser',
										'shaped-kit'
									) }
									onClick={ () => updatePassword( '' ) }
								>
									{ __( 'Clear', 'shaped-kit' ) }
								</button>
							) }
						</span>
					</label>
				</div>
			}

			{ expiresAt > 0 && (
				<p className="shaped-kit-card-note shaped-kit-password-note">
					{ sprintf(
						/* translators: %d: hours the password stays in this browser. */
						_n(
							'Saved in this browser for up to %d hour, so a refresh keeps it. Clear removes it now.',
							'Saved in this browser for up to %d hours, so a refresh keeps it. Clear removes it now.',
							PASSWORD_TTL_MS / 3600000,
							'shaped-kit'
						),
						PASSWORD_TTL_MS / 3600000
					) }
				</p>
			) }

			{ ( client === 'claude-desktop' || client === 'gemini-cli' ) && (
				<label
					className="shaped-kit-check"
					htmlFor={ `${ fieldId }-local-dev` }
				>
					<input
						id={ `${ fieldId }-local-dev` }
						type="checkbox"
						checked={ localDev }
						onChange={ ( event ) =>
							setLocalDev( event.target.checked )
						}
					/>
					<span>
						{ __(
							'Local site with a self-signed certificate (turns off TLS checks for this client)',
							'shaped-kit'
						) }
					</span>
				</label>
			) }

			{ current.tip && (
				<div className="shaped-kit-client-tip" role="note">
					<span
						className="dashicons dashicons-info"
						aria-hidden="true"
					/>
					<span>{ current.tip }</span>
				</div>
			) }

			{ snippet ? (
				<div className="shaped-kit-snippet">
					<pre>
						<code>{ snippet }</code>
					</pre>
					<div className="shaped-kit-snippet-actions">
						<button
							type="button"
							className="button"
							onClick={ copy }
						>
							{ copied
								? __( 'Copied', 'shaped-kit' )
								: __( 'Copy snippet', 'shaped-kit' ) }
						</button>
						{ configFile && (
							<button
								type="button"
								className="button"
								onClick={ downloadConfig }
							>
								{ __( 'Download as file', 'shaped-kit' ) }
							</button>
						) }
						<button
							type="button"
							className="button"
							onClick={ runTest }
							disabled={ isTesting }
						>
							{ isTesting
								? __( 'Testing…', 'shaped-kit' )
								: __( 'Test connection', 'shaped-kit' ) }
						</button>
					</div>
					{ configFile && (
						<p className="description shaped-kit-download-note">
							{ sprintf(
								/* translators: 1: downloaded file name, 2: the client's own configuration file */
								__(
									'The file %1$s holds only these servers. Merge them into %2$s; do not replace that file, or its other servers and settings are lost. It contains your application password: delete it once merged.',
									'shaped-kit'
								),
								configFile.download,
								configFile.target
							) }
						</p>
					) }

					{ results && (
						<ul className="shaped-kit-results" role="status">
							{ results.map( ( result ) => (
								<li
									key={ result.slug }
									className={ `shaped-kit-result shaped-kit-result-${ resultTone(
										result.state
									) }` }
								>
									<div className="shaped-kit-result-header">
										<strong>{ result.name }</strong>
										{ result.title && (
											<span className="shaped-kit-result-badge">
												{ result.title }
											</span>
										) }
									</div>
									<span className="shaped-kit-result-message">
										{ result.message }
									</span>
									{ result.actionHint && (
										<div className="shaped-kit-result-action">
											<strong>
												{ __( 'Fix:', 'shaped-kit' ) }
											</strong>{ ' ' }
											<span>{ result.actionHint }</span>
										</div>
									) }
								</li>
							) ) }
						</ul>
					) }
				</div>
			) : (
				<p className="shaped-kit-card-note">
					{ __(
						'Turn on a product above to get something to paste.',
						'shaped-kit'
					) }
				</p>
			) }

			<div className="shaped-kit-environment-check">
				<div className="shaped-kit-environment-header">
					<h4>
						<span
							className="dashicons dashicons-admin-generic"
							aria-hidden="true"
						/>
						<span>
							{ __(
								'Environment & Server Diagnostics',
								'shaped-kit'
							) }
						</span>
					</h4>
					<span className="shaped-kit-environment-subtitle">
						{ __(
							'Checks whether your host environment meets core MCP requirements',
							'shaped-kit'
						) }
					</span>
				</div>

				<EnvironmentGrid
					environment={ environment }
					support={ support }
					results={ results }
					probeHint={ __(
						'Click "Test connection" to probe live header transmission.',
						'shaped-kit'
					) }
				/>
			</div>
		</div>
	);
};

/**
 * Application passwords on their own: create one, revoke every one the Kit made, or manage them on the
 * profile page. A new password is shown here once (WordPress cannot show it again) and kept in this browser
 * for the connect steps and Try a tool, as `useCredentials()` keeps it.
 *
 * @param {Object} props             Props.
 * @param {Object} props.support     The overview's `app_password` part.
 * @param {Object} props.credentials From `useCredentials()`.
 * @return {Element} The card.
 */
export const AppPasswordsCard = ( { support = {}, credentials } ) => {
	const { toast } = useToast();
	const [ busy, setBusy ] = useState( false );
	const [ created, setCreated ] = useState( null );
	const [ confirming, setConfirming ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ copied, setCopied ] = useState( false );

	const create = () => {
		setBusy( true );
		setError( '' );
		setCreated( null );
		setConfirming( false );

		// No name: the server gives the Kit's default one, numbered when taken.
		createAppPassword()
			.then( ( made ) => {
				credentials.setUsername( made.username );
				credentials.updatePassword( made.password );
				setCreated( made );
			} )
			.catch( ( failure ) => setError( describeError( failure ) ) )
			.finally( () => setBusy( false ) );
	};

	const revokeAll = () => {
		setBusy( true );
		setError( '' );

		revokeAppPasswords()
			.then( ( result ) => {
				// The kept copy is one of those just revoked, so it goes too.
				credentials.updatePassword( '' );
				setCreated( null );
				setConfirming( false );
				toast.success(
					result?.message ||
						__(
							'Shaped Kit application passwords revoked.',
							'shaped-kit'
						)
				);
			} )
			.catch( ( failure ) => setError( describeError( failure ) ) )
			.finally( () => setBusy( false ) );
	};

	const copy = async () => {
		try {
			await window.navigator.clipboard.writeText( created.password );
			setCopied( true );
			setTimeout( () => setCopied( false ), 2000 );
		} catch ( failure ) {
			setCopied( false );
		}
	};

	return (
		<section className="shaped-kit-card shaped-kit-app-passwords">
			<header className="shaped-kit-card-head">
				<div>
					<h2>{ __( 'Application passwords', 'shaped-kit' ) }</h2>
					<p className="shaped-kit-card-note">
						{ __(
							'Apps that cannot sign in connect with an application password. Each one stays valid until you revoke it, so make one per app.',
							'shaped-kit'
						) }
					</p>
				</div>
			</header>

			<div className="shaped-kit-create">
				<button
					type="button"
					className="button button-primary"
					onClick={ create }
					disabled={ ! support.available || busy }
				>
					{ __( 'Create application password', 'shaped-kit' ) }
				</button>
				{ ! confirming && (
					<button
						type="button"
						className="button"
						onClick={ () => setConfirming( true ) }
						disabled={ ! support.available || busy }
					>
						{ __(
							'Revoke all Shaped Kit passwords',
							'shaped-kit'
						) }
					</button>
				) }
				{ support.manage_url && (
					<a
						href={ support.manage_url }
						className="button"
						target="_blank"
						rel="noopener noreferrer"
					>
						{ __( 'Manage passwords', 'shaped-kit' ) }
					</a>
				) }
			</div>

			{ ! support.available && (
				<p className="shaped-kit-card-note">
					{ unavailableText( support.reason ) }
				</p>
			) }

			{ confirming && (
				<div
					role="alert"
					className="shaped-kit-notice shaped-kit-notice-warn"
				>
					<p>
						{ __(
							'Revoke every password Shaped Kit made for your user? Apps using them stop working until they get a new one. Passwords you made yourself are not touched.',
							'shaped-kit'
						) }
					</p>
					<button
						type="button"
						className="button button-primary"
						onClick={ revokeAll }
						disabled={ busy }
					>
						{ __( 'Confirm revoke all', 'shaped-kit' ) }
					</button>{ ' ' }
					<button
						type="button"
						className="button"
						onClick={ () => setConfirming( false ) }
						disabled={ busy }
					>
						{ __( 'Cancel', 'shaped-kit' ) }
					</button>
				</div>
			) }

			{ created && (
				<div className="shaped-kit-created" role="status">
					<p>
						{ sprintf(
							/* translators: 1: the name the password was given, 2: the user it belongs to. */
							__(
								'Created "%1$s" for %2$s. WordPress shows this password only once, so copy it now. This browser keeps it for a few hours for the connect steps and Try a tool.',
								'shaped-kit'
							),
							created.name,
							created.username
						) }
					</p>
					<input
						type="text"
						readOnly
						className="code"
						aria-label={ __(
							'New application password',
							'shaped-kit'
						) }
						value={ created.password }
					/>{ ' ' }
					<button type="button" className="button" onClick={ copy }>
						{ copied
							? __( 'Copied', 'shaped-kit' )
							: __( 'Copy', 'shaped-kit' ) }
					</button>
				</div>
			) }

			{ error && (
				<p className="shaped-kit-connect-error" role="alert">
					{ error }
				</p>
			) }
		</section>
	);
};

/**
 * The four environment checks (environment type, HTTPS, application passwords, Authorization header),
 * shared by the connect steps and the Diagnostics panel.
 *
 * @param {Object}      props             Props.
 * @param {Object}      props.environment The overview's `environment`.
 * @param {Object}      props.support     The overview's `app_password`.
 * @param {Object|null} props.results     Connection test results, or null before a test.
 * @param {string}      props.probeHint   What to click to run the header test.
 * @return {Element} The grid.
 */
export const EnvironmentGrid = ( {
	environment,
	support,
	results,
	probeHint,
} ) => {
	const envType = environment?.type || 'production';
	const isSsl = Boolean( environment?.is_ssl );
	const appPasswordsAvailable = Boolean(
		environment?.app_passwords_available ?? support?.available
	);
	const headerState = summariseHeader( results );
	const authHeaderPassed = headerState === 'passed';
	const authHeaderBlocked = headerState === 'blocked';
	const authHeaderIntercepted = headerState === 'intercepted';

	return (
		<div className="shaped-kit-environment-grid">
			<div className="shaped-kit-env-item">
				<span className="shaped-kit-env-label">
					{ __( 'Environment Type', 'shaped-kit' ) }
				</span>
				<span
					className={ `shaped-kit-env-badge ${
						envType === 'local'
							? 'shaped-kit-env-badge-local'
							: 'shaped-kit-env-badge-neutral'
					}` }
				>
					{ envType }
				</span>
				<span className="shaped-kit-env-desc">
					{ envType === 'local'
						? __(
								'Local environment active (WP_ENVIRONMENT_TYPE=local).',
								'shaped-kit'
						  )
						: isSsl
						? __(
								'Non-local environment, served over HTTPS.',
								'shaped-kit'
						  )
						: __(
								'Non-local environment. Plain HTTP disables app passwords.',
								'shaped-kit'
						  ) }
				</span>
			</div>

			<div className="shaped-kit-env-item">
				<span className="shaped-kit-env-label">
					{ __( 'SSL / HTTPS', 'shaped-kit' ) }
				</span>
				<span
					className={ `shaped-kit-env-badge ${
						isSsl
							? 'shaped-kit-env-badge-good'
							: 'shaped-kit-env-badge-warn'
					}` }
				>
					{ isSsl
						? __( 'Active (HTTPS)', 'shaped-kit' )
						: __( 'Inactive (HTTP)', 'shaped-kit' ) }
				</span>
				<span className="shaped-kit-env-desc">
					{ isSsl
						? __(
								'HTTPS is enabled for secure communication.',
								'shaped-kit'
						  )
						: __(
								'Plain HTTP. If behind an SSL proxy, forward X-Forwarded-Proto and configure wp-config.php.',
								'shaped-kit'
						  ) }
				</span>
			</div>

			<div className="shaped-kit-env-item">
				<span className="shaped-kit-env-label">
					{ __( 'Application Passwords', 'shaped-kit' ) }
				</span>
				<span
					className={ `shaped-kit-env-badge ${
						appPasswordsAvailable
							? 'shaped-kit-env-badge-good'
							: 'shaped-kit-env-badge-bad'
					}` }
				>
					{ appPasswordsAvailable
						? __( 'Available', 'shaped-kit' )
						: __( 'Disabled', 'shaped-kit' ) }
				</span>
				<span className="shaped-kit-env-desc">
					{ appPasswordsAvailable
						? __(
								'Core application passwords are ready.',
								'shaped-kit'
						  )
						: __(
								'Disabled by WordPress. Requires HTTPS or WP_ENVIRONMENT_TYPE=local.',
								'shaped-kit'
						  ) }
				</span>
			</div>

			<div className="shaped-kit-env-item">
				<span className="shaped-kit-env-label">
					{ __( 'Authorization Header', 'shaped-kit' ) }
				</span>
				<span
					className={ `shaped-kit-env-badge ${
						authHeaderPassed
							? 'shaped-kit-env-badge-good'
							: authHeaderBlocked
							? 'shaped-kit-env-badge-bad'
							: authHeaderIntercepted
							? 'shaped-kit-env-badge-warn'
							: 'shaped-kit-env-badge-neutral'
					}` }
				>
					{ authHeaderPassed
						? __( 'Passed to PHP', 'shaped-kit' )
						: authHeaderBlocked
						? __( 'Blocked by Host', 'shaped-kit' )
						: authHeaderIntercepted
						? __( 'Blocked Upstream', 'shaped-kit' )
						: __( 'Probe via Doctor', 'shaped-kit' ) }
				</span>
				<span className="shaped-kit-env-desc">
					{ authHeaderPassed
						? __(
								'Web server forwarded credentials to PHP successfully.',
								'shaped-kit'
						  )
						: authHeaderBlocked
						? __(
								'Host stripped the header. Fix via .htaccess or nginx config.',
								'shaped-kit'
						  )
						: authHeaderIntercepted
						? __(
								'Blocked before reaching WordPress (e.g. firewall or site-wide basic auth).',
								'shaped-kit'
						  )
						: probeHint }
				</span>
			</div>
		</div>
	);
};

export default PasswordSetup;
