/**
 * The connect wizard: choose an app, add this site, confirm it works.
 *
 * Step 2 is sign-in first when the app and the site allow it, with the application password behind a
 * disclosure; an app that only signs in through its own servers never gets a password path.
 */
import { useEffect, useId, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { describeError, fetchOauthSettings } from './api';
import ClientPicker, { signInReady } from './ClientPicker';
import ConfirmStep from './ConfirmStep';
import { latestLogId } from './firstCall';
import { HostedSetup } from './HostedSetup';
import PasswordSetup, { useCredentials } from './PasswordSetup';
import { clients } from './snippets';

const steps = () => [
	__( 'Choose an app', 'shaped-kit' ),
	__( 'Add this site', 'shaped-kit' ),
	__( 'Confirm it works', 'shaped-kit' ),
];

/**
 * @param {Object}   props                 Props.
 * @param {Object}   props.overview        The overview from the server.
 * @param {string}   [props.productSlug]   Product to connect alone (`?connect=<slug>`).
 * @param {Function} [props.onNavigateTab] Tab navigation callback.
 * @return {Element} The wizard.
 */
const ConnectWizard = ( { overview, productSlug, onNavigateTab } ) => {
	const fieldId = useId();
	const support = overview?.app_password || {};
	const enabled = useMemo(
		() =>
			( overview?.products || [] ).filter(
				( product ) => product.enabled && product.endpoint_url
			),
		[ overview ]
	);

	const [ step, setStep ] = useState( 1 );
	const [ client, setClient ] = useState( null );
	// Unticked, not ticked: a product switched on later starts ticked.
	const [ unticked, setUnticked ] = useState( () =>
		enabled.some( ( product ) => product.slug === productSlug )
			? new Set(
					enabled
						.filter( ( product ) => product.slug !== productSlug )
						.map( ( product ) => product.slug )
			  )
			: new Set()
	);
	const [ showPassword, setShowPassword ] = useState( false );
	const [ baselines, setBaselines ] = useState( {} );
	const [ oauth, setOauth ] = useState( null );
	const [ oauthError, setOauthError ] = useState( '' );
	const credentials = useCredentials( support );

	// If this read fails, password setups still work.
	const loadOauth = () =>
		fetchOauthSettings()
			.then( ( settings ) => {
				setOauth( settings );
				setOauthError( '' );
			} )
			.catch( ( failure ) => setOauthError( describeError( failure ) ) );

	useEffect( () => {
		loadOauth();
	}, [] );

	const products = enabled.filter(
		( product ) => ! unticked.has( product.slug )
	);
	const current = clients().find( ( item ) => item.key === client );
	// An app with no password variant (no `signInNote`) signs in through its own servers only.
	const hosted = 'signin' === current?.kind && ! current?.signInNote;
	const ready = current ? signInReady( current, oauth ) : false;

	const choose = ( key ) => {
		setClient( key );
		setShowPassword( false );
		// Capture each enabled product's newest log id when setup starts, so step 3 still sees calls made during step 2.
		setBaselines(
			Object.fromEntries(
				enabled.map( ( product ) => [
					product.slug,
					latestLogId( product.slug ),
				] )
			)
		);
		setStep( 2 );
	};

	const toggle = ( slug ) =>
		setUnticked( ( previous ) => {
			const next = new Set( previous );
			if ( next.has( slug ) ) {
				next.delete( slug );
			} else {
				next.add( slug );
			}
			return next;
		} );

	const passwordSetup = (
		<PasswordSetup
			client={ client }
			products={ products }
			support={ support }
			environment={ overview?.environment }
			credentials={ credentials }
		/>
	);

	const setup = () => {
		if ( ! enabled.length ) {
			return (
				<p className="shaped-kit-card-note">
					{ __(
						'Turn on a product above to get something to paste.',
						'shaped-kit'
					) }
				</p>
			);
		}

		if ( ! products.length ) {
			return (
				<p className="shaped-kit-card-note" role="status">
					{ __( 'Tick at least one product.', 'shaped-kit' ) }
				</p>
			);
		}

		const signIn = (
			<HostedSetup
				client={ client }
				products={ products }
				oauth={ oauth }
				loadError={ oauthError }
				onCheckAgain={ loadOauth }
				onNavigateTab={ onNavigateTab }
				// A host that blocks the hosted app's servers blocks its desktop sign-in too.
				onPickClient={ ( key ) => {
					setClient( key );
					setShowPassword( true );
				} }
			/>
		);

		if ( hosted ) {
			return signIn;
		}

		if ( ! ready ) {
			return (
				<>
					{ true === oauth?.enabled &&
						'open-registration' === current.signIn && (
							<div
								className="shaped-kit-notice shaped-kit-hosted-notice"
								role="note"
							>
								<span>
									{ sprintf(
										/* translators: %s: AI client name. */
										__(
											'%s needs one more setting before it can connect in one click. Click Turn it on, then tick “Allow open registration (older apps)”. Or connect with an application password below.',
											'shaped-kit'
										),
										current.label
									) }
								</span>
								{ onNavigateTab && (
									<button
										type="button"
										className="button"
										onClick={ () =>
											onNavigateTab( 'oauth' )
										}
									>
										{ __( 'Turn it on', 'shaped-kit' ) }
									</button>
								) }
							</div>
						) }
					{ passwordSetup }
				</>
			);
		}

		return (
			<>
				{ ! showPassword && signIn }
				<button
					type="button"
					className="button-link shaped-kit-mode-switch"
					aria-expanded={ showPassword }
					onClick={ () => setShowPassword( ! showPassword ) }
				>
					{ showPassword
						? __( 'Use sign-in instead', 'shaped-kit' )
						: __(
								'Use an application password instead',
								'shaped-kit'
						  ) }
				</button>
				{ showPassword && passwordSetup }
			</>
		);
	};

	return (
		<section className="shaped-kit-card shaped-kit-wizard">
			<h2>{ __( 'Connect your AI app', 'shaped-kit' ) }</h2>
			<ol className="shaped-kit-stepper">
				{ steps().map( ( label, index ) => {
					const number = index + 1;
					let state = 'is-next';
					if ( number < step ) {
						state = 'is-done';
					} else if ( number === step ) {
						state = 'is-current';
					}
					return (
						<li
							key={ label }
							className={ `shaped-kit-step ${ state }` }
							aria-current={
								number === step ? 'step' : undefined
							}
						>
							{ label }
						</li>
					);
				} ) }
			</ol>

			{ 1 === step && (
				<ClientPicker
					oauth={ oauth }
					selected={ client }
					onSelect={ choose }
				/>
			) }

			{ 2 === step && current && (
				<div className="shaped-kit-wizard-step">
					<h3>
						{ sprintf(
							/* translators: %s: AI client name. */
							__( 'Add this site to %s', 'shaped-kit' ),
							current.label
						) }
					</h3>

					{ enabled.length > 1 && (
						<fieldset className="shaped-kit-wizard-products">
							<legend>{ __( 'Products', 'shaped-kit' ) }</legend>
							{ enabled.map( ( product ) => (
								<label
									key={ product.slug }
									className="shaped-kit-check"
									htmlFor={ `${ fieldId }-${ product.slug }` }
								>
									<input
										id={ `${ fieldId }-${ product.slug }` }
										type="checkbox"
										checked={
											! unticked.has( product.slug )
										}
										onChange={ () =>
											toggle( product.slug )
										}
									/>
									<span>{ product.name }</span>
								</label>
							) ) }
						</fieldset>
					) }

					{ /* The sign-in view carries its own steps; only the password view needs the note. */ }
					{ ! hosted && ! ( ready && ! showPassword ) && (
						<p className="shaped-kit-card-note">{ current.note }</p>
					) }

					{ setup() }

					<div className="shaped-kit-wizard-actions">
						<button
							type="button"
							className="button"
							onClick={ () => setStep( 1 ) }
						>
							{ __( 'Back', 'shaped-kit' ) }
						</button>
						{ products.length > 0 && (
							<button
								type="button"
								className="button button-primary shaped-kit-wizard-next"
								onClick={ () => setStep( 3 ) }
							>
								{ __(
									'I’ve done this — check the connection',
									'shaped-kit'
								) }
							</button>
						) }
					</div>
				</div>
			) }

			{ 3 === step && current && (
				<div className="shaped-kit-wizard-step">
					<button
						type="button"
						className="button-link shaped-kit-wizard-back"
						onClick={ () => setStep( 2 ) }
					>
						{ __( '← Back', 'shaped-kit' ) }
					</button>
					<h3>{ current.label }</h3>
					<ConfirmStep
						products={ products }
						baselines={ baselines }
						onBack={ () => setStep( 2 ) }
						onNavigateTab={ onNavigateTab }
					/>
				</div>
			) }
		</section>
	);
};

export default ConnectWizard;
