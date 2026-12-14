<?php
/**
 * KillSwitch: the site-level MCP lock.
 *
 * Risk covered: a lock that fails open on an odd constant value (E399), a plugin filter that lifts a
 * host's constant (E400), a filter that locks on a value that is not `true` (E401), a filter on one
 * network site locking another (E402), a refusal that does not say where the lock comes from (E407),
 * and a lock that writes state (E405).
 *
 * @package ShapedKit
 */

use ShapedKit\Mcp\KillSwitch;

/**
 * A PHP constant cannot be removed once defined, so every case with the constant runs in a fresh PHP
 * process that loads only the class under test, with stand-ins for the three WordPress functions it uses.
 */
final class KillSwitchIntegrationTest extends WP_UnitTestCase {

	/**
	 * Remove the test filters.
	 */
	public function tear_down(): void {
		remove_all_filters( KillSwitch::FILTER );
		parent::tear_down();
	}

	/**
	 * Constant values and whether each locks (K-3: fail closed, only an explicit "no" unlocks).
	 *
	 * @return array
	 */
	public function constant_values(): array {
		return array(
			'true'                => array( true, true ),
			'int 1'               => array( 1, true ),
			'string 1'            => array( '1', true ),
			'yes'                 => array( 'yes', true ),
			'on'                  => array( 'on', true ),
			'any word'            => array( 'disabled', true ),
			'int 2'               => array( 2, true ),
			'float 0.5'           => array( 0.5, true ),
			'array'               => array( array(), true ),
			'false'               => array( false, false ),
			'null'                => array( null, false ),
			'int 0'               => array( 0, false ),
			'float 0'             => array( 0.0, false ),
			'empty string'        => array( '', false ),
			'string 0'            => array( '0', false ),
			'string false'        => array( 'false', false ),
			'string FALSE padded' => array( ' FALSE ', false ),
			'string no'           => array( 'No', false ),
			'string off'          => array( 'OFF', false ),
		);
	}

	/**
	 * E399: the value table.
	 *
	 * @dataProvider constant_values
	 *
	 * @param mixed $value  Constant value.
	 * @param bool  $locks  Expected answer.
	 */
	public function test_constant_value_table( $value, bool $locks ): void {
		$this->assertSame( $locks, KillSwitch::constant_locks( $value ) );
	}

	/**
	 * Nothing set: not locked, no refusal.
	 */
	public function test_nothing_set_is_unlocked(): void {
		$this->assertFalse( KillSwitch::active() );
		$this->assertSame( '', KillSwitch::source() );
		$this->assertNull( KillSwitch::refusal() );
	}

	/**
	 * E401: only an exact `true` from the filter locks.
	 */
	public function test_filter_locks_only_on_exact_true(): void {
		foreach ( array( 1, '1', 'yes', array( true ), new WP_Error( 'x' ), null ) as $value ) {
			add_filter(
				KillSwitch::FILTER,
				static function () use ( $value ) {
					return $value;
				}
			);
			$this->assertFalse( KillSwitch::active(), 'a filter value of ' . gettype( $value ) . ' must not lock' );
			remove_all_filters( KillSwitch::FILTER );
		}

		add_filter( KillSwitch::FILTER, '__return_true' );
		$this->assertTrue( KillSwitch::active() );
		$this->assertSame( 'filter', KillSwitch::source() );
	}

	/**
	 * E407, E405: the refusal names the filter, is a 403, and nothing was written.
	 */
	public function test_filter_refusal_names_its_source_and_writes_nothing(): void {
		global $wpdb;

		add_filter( KillSwitch::FILTER, '__return_true' );
		$queries = $wpdb->num_queries;
		$locked  = KillSwitch::active() && 'filter' === KillSwitch::source();

		$this->assertTrue( $locked );
		$this->assertSame( $queries, $wpdb->num_queries, 'the lock must not touch the database' );

		$error = KillSwitch::refusal();
		$this->assertInstanceOf( WP_Error::class, $error );
		$this->assertSame( 'shaped_kit_mcp_locked', $error->get_error_code() );
		$this->assertSame( 403, $error->get_error_data()['status'] );
		$this->assertSame( 'filter', $error->get_error_data()['source'] );
		$this->assertStringContainsString( KillSwitch::FILTER, $error->get_error_message() );
	}

	/**
	 * E402: on a network a filter answers per site; one site's lock does not lock another.
	 */
	public function test_filter_lock_stays_on_its_own_site(): void {
		if ( ! is_multisite() ) {
			$this->assertFalse( is_multisite(), 'single site: nothing per site to check' );
			return;
		}

		$other = self::factory()->blog->create();
		add_filter(
			KillSwitch::FILTER,
			static function () use ( $other ) {
				return get_current_blog_id() === $other;
			}
		);

		$this->assertFalse( KillSwitch::active(), 'main site stays unlocked' );
		switch_to_blog( $other );
		$locked = KillSwitch::active();
		restore_current_blog();
		$this->assertTrue( $locked, 'the filtered site is locked' );
	}

	/**
	 * E400, E407: with the constant locking, the filter is never asked and cannot lift it; the refusal
	 * names the constant.
	 */
	public function test_constant_wins_over_any_filter(): void {
		$result = $this->run_with_constant( 'true', 'false' );

		$this->assertSame( 'constant', $result['source'] );
		$this->assertTrue( $result['active'] );
		$this->assertSame( 0, $result['filter_calls'], 'the filter must not be asked while the constant locks' );
		$this->assertSame( 'shaped_kit_mcp_locked', $result['code'] );
		$this->assertStringContainsString( KillSwitch::CONSTANT, $result['message'] );
	}

	/**
	 * K-3: a constant set to an explicit "no" leaves the filter in charge.
	 */
	public function test_unlocking_constant_still_lets_the_filter_lock(): void {
		$unlocked = $this->run_with_constant( "'off'", 'false' );
		$this->assertSame( '', $unlocked['source'] );
		$this->assertSame( 1, $unlocked['filter_calls'] );

		$filtered = $this->run_with_constant( 'false', 'true' );
		$this->assertSame( 'filter', $filtered['source'] );
	}

	/**
	 * Run KillSwitch in a fresh PHP process with the constant defined.
	 *
	 * @param string $constant PHP source of the constant's value.
	 * @param string $filter   PHP source of the filter's answer.
	 * @return array
	 */
	private function run_with_constant( string $constant, string $filter ): array {
		$class  = var_export( SHAPED_KIT_DIR . 'src/Mcp/KillSwitch.php', true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Builds the child script.
		$script = <<<PHP
<?php
namespace {
	define( 'ABSPATH', '/' );
	class WP_Error {
		public \$code; public \$message;
		public function __construct( \$code, \$message ) { \$this->code = \$code; \$this->message = \$message; }
	}
}
namespace ShapedKit\Mcp {
	\$GLOBALS['filter_calls'] = 0;
	function apply_filters( \$name, \$value ) { \$GLOBALS['filter_calls']++; return {$filter}; }
	function __( \$text ) { return \$text; }
	define( 'SHAPED_MCP_DISABLED', {$constant} );
	require {$class};
	\$source = KillSwitch::source();
	\$asked  = \$GLOBALS['filter_calls'];
	\$error  = KillSwitch::refusal();
	echo json_encode( array(
		'active'       => KillSwitch::active(),
		'source'       => \$source,
		'filter_calls' => \$asked,
		'code'         => \$error ? \$error->code : null,
		'message'      => \$error ? \$error->message : null,
	) );
}
PHP;
		$file   = tempnam( get_temp_dir(), 'kill-switch' );
		file_put_contents( $file, $script ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test scratch file.
		$output = shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ) . ' 2>&1' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- Fresh process for a constant.
		wp_delete_file( $file );

		$result = json_decode( (string) $output, true );
		$this->assertIsArray( $result, 'child process output: ' . $output );

		return $result;
	}
}
