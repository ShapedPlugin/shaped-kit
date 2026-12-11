/**
 * Tests for the first-call watcher and its test prompt.
 *
 * Risks covered: a request storm (overlapping or endless polling, polling after unmount), a false
 * "connected" from a row older than the watch or from another product, one error toast per failed
 * poll, and a test prompt that names a tool the product does not have.
 */
import { fetchLogs } from './api';
import {
	latestLogId,
	LIMIT_MS,
	POLL_MS,
	testPrompt,
	watchFirstCall,
} from './firstCall';
import { productToolsCatalog } from './toolsCatalog';

jest.mock( './api', () => ( {
	...jest.requireActual( './api' ),
	fetchLogs: jest.fn(),
} ) );

const row = ( id, product = 'real-testimonials' ) => ( {
	id,
	product,
	ability: `${ product }/get-context`,
	outcome: 'success',
} );
const answer = ( ...rows ) => Promise.resolve( { items: rows } );

describe( 'testPrompt', () => {
	test( 'names the context tool as the client sees it, for every product that has one', () => {
		Object.keys( productToolsCatalog ).forEach( ( slug ) => {
			const text = testPrompt( { slug, name: 'My Product' } );

			expect( text ).toContain( `${ slug }-get-context` );
			expect( text ).toContain( 'My Product' );
		} );
	} );

	test( 'gives nothing for a product with no context tool in the catalog', () => {
		expect( testPrompt( { slug: 'unknown', name: 'X' } ) ).toBe( '' );
		expect( testPrompt( undefined ) ).toBe( '' );
	} );
} );

describe( 'watchFirstCall', () => {
	let onChange;
	let stop;

	beforeEach( () => {
		jest.useFakeTimers();
		fetchLogs.mockReset();
		onChange = jest.fn();
		stop = null;
	} );

	afterEach( () => {
		stop?.();
		jest.useRealTimers();
	} );

	test( 'asks only for the newest row of this product', async () => {
		fetchLogs.mockReturnValue( answer() );
		stop = watchFirstCall( 'real-testimonials', onChange );
		await jest.advanceTimersByTimeAsync( 0 );

		expect( fetchLogs ).toHaveBeenCalledWith( {
			product: 'real-testimonials',
			per_page: 1,
		} );
	} );

	test( 'a row from before the watch never counts; a newer one connects and stops polling', async () => {
		fetchLogs
			.mockReturnValueOnce( answer( row( 41 ) ) )
			.mockReturnValueOnce( answer( row( 41 ) ) )
			.mockReturnValueOnce( answer( row( 42 ) ) );
		stop = watchFirstCall( 'real-testimonials', onChange );

		await jest.advanceTimersByTimeAsync( POLL_MS );
		expect( onChange ).not.toHaveBeenCalled();

		await jest.advanceTimersByTimeAsync( POLL_MS );
		expect( onChange ).toHaveBeenCalledWith( {
			state: 'connected',
			row: row( 42 ),
		} );

		await jest.advanceTimersByTimeAsync( POLL_MS * 5 );
		expect( fetchLogs ).toHaveBeenCalledTimes( 3 );
		expect( onChange ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'an empty log is a baseline of zero, so the very first call connects', async () => {
		fetchLogs
			.mockReturnValueOnce( answer() )
			.mockReturnValueOnce( answer( row( 1 ) ) );
		stop = watchFirstCall( 'real-testimonials', onChange );

		await jest.advanceTimersByTimeAsync( POLL_MS );
		expect( onChange ).toHaveBeenCalledWith( {
			state: 'connected',
			row: row( 1 ),
		} );
	} );

	test( 'a newer row for another product does not connect', async () => {
		fetchLogs
			.mockReturnValueOnce( answer( row( 5 ) ) )
			.mockReturnValue( answer( row( 6, 'location-weather' ) ) );
		stop = watchFirstCall( 'real-testimonials', onChange );

		await jest.advanceTimersByTimeAsync( POLL_MS * 3 );
		expect( onChange ).not.toHaveBeenCalled();
	} );

	test( 'one poll every interval, never two at once while an answer is slow', async () => {
		let release;
		fetchLogs
			.mockReturnValueOnce( answer() )
			.mockReturnValueOnce(
				new Promise( ( resolve ) => {
					release = () => resolve( { items: [] } );
				} )
			)
			.mockReturnValue( answer() );
		stop = watchFirstCall( 'real-testimonials', onChange );

		await jest.advanceTimersByTimeAsync( POLL_MS );
		expect( fetchLogs ).toHaveBeenCalledTimes( 2 );

		// The second answer has not come back: no new request however long it takes.
		await jest.advanceTimersByTimeAsync( POLL_MS * 4 );
		expect( fetchLogs ).toHaveBeenCalledTimes( 2 );

		release();
		await jest.advanceTimersByTimeAsync( POLL_MS );
		expect( fetchLogs ).toHaveBeenCalledTimes( 3 );
	} );

	test( 'stopping (unmount) ends polling, and a late answer is ignored', async () => {
		let release;
		fetchLogs.mockReturnValueOnce( answer() ).mockReturnValueOnce(
			new Promise( ( resolve ) => {
				release = () => resolve( { items: [ row( 9 ) ] } );
			} )
		);
		stop = watchFirstCall( 'real-testimonials', onChange );
		await jest.advanceTimersByTimeAsync( POLL_MS );

		stop();
		release();
		await jest.advanceTimersByTimeAsync( POLL_MS * 5 );

		expect( fetchLogs ).toHaveBeenCalledTimes( 2 );
		expect( onChange ).not.toHaveBeenCalled();
	} );

	test( 'stopping between polls cancels the next request', async () => {
		fetchLogs.mockReturnValue( answer() );
		stop = watchFirstCall( 'real-testimonials', onChange );
		await jest.advanceTimersByTimeAsync( 0 );

		stop();
		await jest.advanceTimersByTimeAsync( POLL_MS * 5 );

		expect( fetchLogs ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'gives up after the time limit with one timeout, then stops', async () => {
		fetchLogs.mockReturnValue( answer() );
		stop = watchFirstCall( 'real-testimonials', onChange );

		await jest.advanceTimersByTimeAsync( LIMIT_MS - POLL_MS );
		expect( onChange ).not.toHaveBeenCalled();

		await jest.advanceTimersByTimeAsync( POLL_MS * 2 );
		expect( onChange ).toHaveBeenCalledTimes( 1 );
		expect( onChange ).toHaveBeenCalledWith( { state: 'timeout' } );

		const calls = fetchLogs.mock.calls.length;
		expect( calls ).toBeLessThanOrEqual( LIMIT_MS / POLL_MS + 1 );
		await jest.advanceTimersByTimeAsync( POLL_MS * 5 );
		expect( fetchLogs ).toHaveBeenCalledTimes( calls );
	} );

	test( 'failures are reported once per watch, and a later call still connects', async () => {
		const failure = { code: 'fetch_error', message: 'x' };
		fetchLogs
			.mockReturnValueOnce( answer( row( 3 ) ) )
			.mockImplementationOnce( () => Promise.reject( failure ) )
			.mockImplementationOnce( () => Promise.reject( failure ) )
			.mockImplementationOnce( () => Promise.reject( failure ) )
			.mockReturnValueOnce( answer( row( 4 ) ) );
		stop = watchFirstCall( 'real-testimonials', onChange );

		await jest.advanceTimersByTimeAsync( POLL_MS * 4 );

		expect( onChange.mock.calls ).toEqual( [
			[
				{
					state: 'error',
					message:
						'Could not reach the server. Check your connection and try again.',
				},
			],
			[ { state: 'connected', row: row( 4 ) } ],
		] );
	} );

	test( 'no product, no request', async () => {
		stop = watchFirstCall( '', onChange );
		await jest.advanceTimersByTimeAsync( POLL_MS * 3 );

		expect( fetchLogs ).not.toHaveBeenCalled();
	} );

	test( 'a pre-captured baseline id connects immediately when a call already arrived', async () => {
		fetchLogs.mockReturnValueOnce( answer( row( 42 ) ) );
		stop = watchFirstCall( 'real-testimonials', onChange, 41 );
		await jest.advanceTimersByTimeAsync( 0 );

		expect( fetchLogs ).toHaveBeenCalledTimes( 1 );
		expect( onChange ).toHaveBeenCalledWith( {
			state: 'connected',
			row: row( 42 ),
		} );
	} );

	test( 'a pre-captured baseline promise waits once, handles rejection, and stops cleanly on unmount', async () => {
		let resolveBaseline;
		const pending = new Promise( ( resolve ) => {
			resolveBaseline = resolve;
		} );
		fetchLogs.mockReturnValueOnce( answer( row( 10 ) ) );
		stop = watchFirstCall( 'real-testimonials', onChange, pending );
		await jest.advanceTimersByTimeAsync( 0 );
		expect( fetchLogs ).not.toHaveBeenCalled();

		resolveBaseline( 9 );
		await jest.advanceTimersByTimeAsync( 0 );
		expect( onChange ).toHaveBeenCalledWith( {
			state: 'connected',
			row: row( 10 ),
		} );

		// Stopping before a pending baseline resolves skips polling altogether.
		fetchLogs.mockReset();
		onChange.mockReset();
		let resolveSecond;
		const second = new Promise( ( resolve ) => {
			resolveSecond = resolve;
		} );
		stop = watchFirstCall( 'real-testimonials', onChange, second );
		stop();
		resolveSecond( 5 );
		await jest.advanceTimersByTimeAsync( POLL_MS );
		expect( fetchLogs ).not.toHaveBeenCalled();
		expect( onChange ).not.toHaveBeenCalled();

		// A rejected baseline falls back safely to taking the baseline on the first poll.
		fetchLogs.mockReturnValueOnce( answer( row( 20 ) ) );
		stop = watchFirstCall(
			'real-testimonials',
			onChange,
			Promise.reject( new Error( 'failed' ) )
		);
		await jest.advanceTimersByTimeAsync( 0 );
		expect( fetchLogs ).toHaveBeenCalledTimes( 1 );
		expect( onChange ).not.toHaveBeenCalled();
	} );
} );

describe( 'latestLogId', () => {
	beforeEach( () => {
		fetchLogs.mockReset();
	} );

	test( 'returns the newest id, 0 when empty, and null on failure or missing slug', async () => {
		expect( await latestLogId( '' ) ).toBeNull();
		expect( fetchLogs ).not.toHaveBeenCalled();

		fetchLogs.mockResolvedValueOnce( { items: [ row( 15 ) ] } );
		expect( await latestLogId( 'real-testimonials' ) ).toBe( 15 );

		fetchLogs.mockResolvedValueOnce( { items: [] } );
		expect( await latestLogId( 'real-testimonials' ) ).toBe( 0 );

		fetchLogs.mockRejectedValueOnce( new Error( 'offline' ) );
		expect( await latestLogId( 'real-testimonials' ) ).toBeNull();
	} );
} );
