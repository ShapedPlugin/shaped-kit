/**
 * The Dashboard sidebar: product endpoints with Copy, the last calls from AI apps, and help links.
 *
 * The activity is read once when the sidebar opens; the Activity tab is where it is followed.
 */
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { describeError, fetchLogs } from './api';

export const SHOWN = 5;

/**
 * One endpoint with its Copy button.
 *
 * @param {Object} props         Props.
 * @param {Object} props.product Product (`name`, `endpoint_url`).
 * @return {Element} The row.
 */
const Endpoint = ( { product } ) => {
	const [ copied, setCopied ] = useState( false );

	const copy = async () => {
		try {
			await navigator.clipboard.writeText( product.endpoint_url );
			setCopied( true );
			setTimeout( () => setCopied( false ), 2000 );
		} catch ( failure ) {
			setCopied( false );
		}
	};

	return (
		<li className="shaped-kit-sidebar-endpoint">
			<span className="shaped-kit-sidebar-name">{ product.name }</span>
			<code className="shaped-kit-sidebar-url">
				{ product.endpoint_url }
			</code>
			<button
				type="button"
				className="button button-small"
				onClick={ copy }
				aria-label={ sprintf(
					/* translators: %s: product name. */
					__( 'Copy the %s endpoint', 'shaped-kit' ),
					product.name
				) }
			>
				{ copied
					? __( 'Copied', 'shaped-kit' )
					: __( 'Copy', 'shaped-kit' ) }
			</button>
		</li>
	);
};

/**
 * @param {Object}   props                 Props.
 * @param {Object[]} props.products        Products from the overview.
 * @param {Function} [props.onNavigateTab] Tab navigation callback.
 * @return {Element} The sidebar.
 */
const DashboardSidebar = ( { products = [], onNavigateTab } ) => {
	const [ showAll, setShowAll ] = useState( false );
	const [ rows, setRows ] = useState( null );
	const [ error, setError ] = useState( '' );

	const enabled = products.filter(
		( product ) => product.enabled && product.endpoint_url
	);
	const shown = showAll ? enabled : enabled.slice( 0, SHOWN );
	const names = Object.fromEntries(
		products.map( ( product ) => [ product.slug, product.name ] )
	);

	// Read once: the Activity tab is where calls are followed.
	useEffect( () => {
		fetchLogs( { per_page: SHOWN } )
			.then( ( answer ) =>
				setRows( ( answer?.items || [] ).slice( 0, SHOWN ) )
			)
			.catch( ( failure ) => setError( describeError( failure ) ) );
	}, [] );

	const link = ( tab, label ) =>
		onNavigateTab && (
			<li>
				<button
					type="button"
					className="button-link"
					onClick={ () => onNavigateTab( tab ) }
				>
					{ label }
				</button>
			</li>
		);

	let activity;
	if ( error ) {
		activity = (
			<p className="shaped-kit-card-note" role="alert">
				{ error }
			</p>
		);
	} else if ( null === rows ) {
		activity = (
			<p className="shaped-kit-card-note">
				{ __( 'Loading…', 'shaped-kit' ) }
			</p>
		);
	} else if ( ! rows.length ) {
		activity = (
			<p className="shaped-kit-card-note">
				{ __( 'No calls from AI apps yet.', 'shaped-kit' ) }
			</p>
		);
	} else {
		activity = (
			<ul className="shaped-kit-sidebar-activity">
				{ rows.map( ( row ) => (
					<li key={ row.id } className="shaped-kit-sidebar-row">
						<span className="shaped-kit-sidebar-name">
							{ row.ability }
						</span>
						<span className="shaped-kit-sidebar-meta">
							{ sprintf(
								/* translators: 1: product name, 2: outcome, 3: date and time. */
								__( '%1$s · %2$s · %3$s', 'shaped-kit' ),
								names[ row.product ] || row.product,
								row.outcome,
								row.created_at
							) }
						</span>
					</li>
				) ) }
			</ul>
		);
	}

	return (
		<aside className="shaped-kit-sidebar">
			<section className="shaped-kit-card shaped-kit-sidebar-card">
				<h2 className="shaped-kit-sidebar-title">
					{ __( 'Product endpoints', 'shaped-kit' ) }
				</h2>
				{ enabled.length ? (
					<ul className="shaped-kit-sidebar-endpoints">
						{ shown.map( ( product ) => (
							<Endpoint
								key={ product.slug }
								product={ product }
							/>
						) ) }
					</ul>
				) : (
					<p className="shaped-kit-card-note">
						{ __( 'No product is on yet.', 'shaped-kit' ) }
					</p>
				) }
				{ ! showAll && enabled.length > SHOWN && (
					<button
						type="button"
						className="button-link"
						onClick={ () => setShowAll( true ) }
					>
						{ sprintf(
							/* translators: %d: number of products. */
							_n(
								'Show all %d product',
								'Show all %d products',
								enabled.length,
								'shaped-kit'
							),
							enabled.length
						) }
					</button>
				) }
			</section>

			<section className="shaped-kit-card shaped-kit-sidebar-card">
				<h2 className="shaped-kit-sidebar-title">
					{ __( 'Recent activity', 'shaped-kit' ) }
				</h2>
				{ activity }
				{ onNavigateTab && (
					<button
						type="button"
						className="button-link"
						onClick={ () => onNavigateTab( 'activity' ) }
					>
						{ __( 'Open Activity', 'shaped-kit' ) }
					</button>
				) }
			</section>

			<section className="shaped-kit-card shaped-kit-sidebar-card">
				<h2 className="shaped-kit-sidebar-title">
					{ __( 'Help', 'shaped-kit' ) }
				</h2>
				<ul className="shaped-kit-sidebar-help">
					{ link(
						'settings',
						__( 'Diagnostics and troubleshooting', 'shaped-kit' )
					) }
					{ link(
						'connections',
						__( 'Sign-in and connected apps', 'shaped-kit' )
					) }
					{ link(
						'tools',
						__( 'Tools and sample prompts', 'shaped-kit' )
					) }
				</ul>
			</section>
		</aside>
	);
};

export default DashboardSidebar;
