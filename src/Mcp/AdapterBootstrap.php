<?php
/**
 * Loads the bundled WordPress MCP Adapter only when no other copy is present.
 *
 * @package ShapedKit
 */

namespace ShapedKit\Mcp;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether Shaped Kit's bundled MCP Adapter loads, and reports which adapter is active.
 */
final class AdapterBootstrap {

	const ADAPTER_CLASS = 'WP\MCP\Core\McpAdapter';

	/**
	 * Relative to a plugin folder: present only in a plugin that is itself an MCP Adapter.
	 */
	const ADAPTER_MARKER = 'includes/Core/McpAdapter.php';

	/**
	 * Adapter 0.6+ supports only the Abilities API in core, which arrived in WordPress 6.9.
	 */
	const MIN_WP_VERSION = '6.9';

	/**
	 * Oldest adapter version ShapedPlugin products accept: 0.1.0, the lowest any copy reports.
	 *
	 * This is measured, and matches `Server::MIN_ADAPTER_VERSION` in Location Weather. Its real-adapter
	 * suite passes on every adapter release that has a plugin layout and reports a version: 0.3.0
	 * (whose code still says "0.1.0", and is what an e-commerce plugin bundles), 0.4.0, 0.4.1, 0.5.0, 0.6.0,
	 * 0.6.1 and 0.7.0. A copy that reports no version is never compatible. Keep the two constants equal.
	 */
	const MIN_COMPATIBLE_VERSION = '0.1.0';

	/**
	 * Define as true in wp-config.php to stop the Kit from ever loading its bundled copy.
	 */
	const DISABLE_CONSTANT = 'SHAPED_KIT_DISABLE_BUNDLED_MCP_ADAPTER';

	const SOURCE_KIT     = 'shaped-kit';
	const SOURCE_NONE    = 'none';
	const SOURCE_UNKNOWN = 'unknown';

	/**
	 * Load the bundled adapter if WordPress can run it and no other copy is present or coming.
	 *
	 * Runs at plugin include time, not plugins_loaded: by plugins_loaded, a plugin that bundles an
	 * unstarted adapter library (an e-commerce plugin does) has registered its autoloader, and the adapter's own
	 * duplicate check would then step aside for that library while nothing runs.
	 *
	 * @return bool Whether this call loaded the bundled copy.
	 */
	public static function maybe_load() {
		if ( defined( self::DISABLE_CONSTANT ) && constant( self::DISABLE_CONSTANT ) ) {
			return false;
		}

		if ( ! self::wordpress_supported( isset( $GLOBALS['wp_version'] ) ? $GLOBALS['wp_version'] : '' ) ) {
			return false;
		}

		// Autoloads too, so a copy another plugin has registered but not yet used still counts.
		if ( class_exists( self::ADAPTER_CLASS ) ) {
			// A plugin that loads before the Kit (a must-use or network-active one) may only have
			// registered an autoloader, and starts its copy only when its own feature is on. Nothing
			// would then fire mcp_adapter_init, and no product endpoint would exist.
			self::watch_for_unstarted_adapter();

			// That autoloader can resolve to the Kit's own files when they are the newest copy. Then
			// the Kit is the supplier, and its copy loads the usual way below.
			if ( ! self::loaded_from_bundled_copy() ) {
				return false;
			}
		}

		$file_exists = 'file_exists';

		// An adapter plugin that loads after us would redeclare the adapter's classes: fatal.
		if ( '' !== self::find_adapter_plugin( self::active_plugin_files(), SHAPED_KIT_DIR, WP_PLUGIN_DIR, $file_exists ) ) {
			return false;
		}

		// WordPress includes the plugin being activated after us, with the same fatal.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check, never acted on.
		if ( self::is_adapter_activation_request( $_REQUEST, WP_PLUGIN_DIR, $file_exists ) ) {
			return false;
		}

		// The same, from WP-CLI, which has no $_REQUEST.
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			list( $args, $assoc_args ) = self::cli_arguments();

			if ( self::is_cli_adapter_activation( $args, $assoc_args, WP_PLUGIN_DIR, $file_exists, self::adapter_plugin_installed() ) ) {
				return false;
			}
		}

		$entry = self::bundled_dir() . 'mcp-adapter.php';

		if ( ! is_readable( $entry ) ) {
			return false;
		}

		// Installing the Kit must enable nothing by itself, including the adapter's shared default server.
		add_filter( 'mcp_adapter_create_default_server', array( __CLASS__, 'filter_default_server' ), 5 );

		// The plugin entry file, not the library: it defines WP_MCP_VERSION, which keeps the adapter
		// from flagging itself as a deprecated bundled dependency.
		require_once $entry;

		if ( class_exists( self::ADAPTER_CLASS, false ) ) {
			return true;
		}

		remove_filter( 'mcp_adapter_create_default_server', array( __CLASS__, 'filter_default_server' ), 5 );

		return false;
	}

	/**
	 * Check, just before the adapter would initialise, that some plugin started the loaded copy.
	 *
	 * Every adapter copy's instance() adds init() on rest_api_init at 15, or on init at 20 under
	 * WP-CLI. The check runs one priority earlier, after any plugin that starts its copy on an
	 * earlier rest_api_init priority, so a copy someone else starts stays theirs.
	 *
	 * @return void
	 */
	private static function watch_for_unstarted_adapter() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			add_action( 'init', array( __CLASS__, 'start_unstarted_adapter' ), 19 );
			return;
		}

		add_action( 'rest_api_init', array( __CLASS__, 'start_unstarted_adapter' ), 14 );
	}

	/**
	 * Start a loaded adapter copy that no plugin started, with its shared default server off.
	 *
	 * Starting a copy is what turns the adapter on, so the Kit does it with the default server off,
	 * as when it supplies the adapter itself (FR-S1). A copy that is already started, reports no
	 * compatible version, or has an unknown shape is left alone.
	 *
	 * @return bool Whether this call started the copy.
	 */
	public static function start_unstarted_adapter() {
		if ( ! class_exists( self::ADAPTER_CLASS, false ) || ! method_exists( self::ADAPTER_CLASS, 'instance' ) ) {
			return false;
		}

		if ( self::adapter_started() ) {
			return false;
		}

		$version_constant = self::ADAPTER_CLASS . '::VERSION';
		$version          = defined( $version_constant ) ? (string) constant( $version_constant ) : null;

		if ( ! self::version_compatible( $version ) ) {
			return false;
		}

		add_filter( 'mcp_adapter_create_default_server', array( __CLASS__, 'filter_default_server' ), 5 );

		call_user_func( array( self::ADAPTER_CLASS, 'instance' ) );

		return true;
	}

	/**
	 * Whether the loaded adapter copy already has its singleton, read without starting it.
	 *
	 * Every released copy holds it in a private static `$instance`, unset until instance() runs.
	 * A copy without that property is treated as started, so the Kit never starts a shape it
	 * cannot read.
	 *
	 * @return bool
	 */
	private static function adapter_started() {
		try {
			$property = new \ReflectionProperty( self::ADAPTER_CLASS, 'instance' );
		} catch ( \ReflectionException $e ) {
			return true;
		}

		if ( ! $property->isStatic() ) {
			return true;
		}

		// Before PHP 8.1 getValue() on a private property throws unless it is made accessible; from 8.1 every
		// property is readable and setAccessible() does nothing (deprecated in 8.5), so it runs only on older PHP.
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}

		return $property->isInitialized() && null !== $property->getValue();
	}

	/**
	 * Whether the loaded adapter class is the Kit's own bundled file.
	 *
	 * @return bool
	 */
	private static function loaded_from_bundled_copy() {
		$file = ( new \ReflectionClass( self::ADAPTER_CLASS ) )->getFileName();

		return self::SOURCE_KIT === self::classify_source(
			self::real_path( (string) $file ),
			self::real_path( self::bundled_dir() ),
			self::real_path( WP_PLUGIN_DIR )
		);
	}

	/**
	 * Keeps the adapter's shared default server off while the Kit supplies the adapter.
	 *
	 * @param bool $enabled Whether the adapter would create its default server.
	 * @return bool
	 */
	public static function filter_default_server( $enabled ) {
		/**
		 * Whether the Kit's bundled adapter may create its shared default MCP server.
		 *
		 * @param bool $allow Default false.
		 */
		return $enabled && (bool) apply_filters( 'shaped_kit/allow_default_mcp_server', false );
	}

	/**
	 * What the dashboard shows about the active adapter.
	 *
	 * @return array{abilities_api: bool, loaded: bool, version: ?string, compatible: bool, source: string}
	 */
	public static function status() {
		$status = array(
			'abilities_api' => function_exists( 'wp_register_ability' ),
			'loaded'        => false,
			'version'       => null,
			'compatible'    => false,
			'source'        => self::SOURCE_NONE,
		);

		if ( ! class_exists( self::ADAPTER_CLASS ) ) {
			return $status;
		}

		$version_constant = self::ADAPTER_CLASS . '::VERSION';
		$version          = defined( $version_constant ) ? (string) constant( $version_constant ) : null;
		$reflection       = new \ReflectionClass( self::ADAPTER_CLASS );

		$status['loaded']     = true;
		$status['version']    = $version;
		$status['compatible'] = self::version_compatible( $version );
		$status['source']     = self::classify_source(
			self::real_path( (string) $reflection->getFileName() ),
			self::real_path( self::bundled_dir() ),
			self::real_path( WP_PLUGIN_DIR )
		);

		return $status;
	}

	/**
	 * The version of the adapter copy the Kit bundles, read from its source so it stays right after the
	 * folder is replaced, and without loading the class (another copy may be the one that runs).
	 *
	 * @return string Empty when the file is missing or reports no version.
	 */
	public static function bundled_version() {
		$file = self::bundled_dir() . self::ADAPTER_MARKER;

		if ( ! is_readable( $file ) ) {
			return '';
		}

		$source = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in the Kit's own folder.

		return 1 === preg_match( "/const\s+VERSION\s*=\s*'([^']+)'/", $source, $matches ) ? $matches[1] : '';
	}

	/**
	 * Whether the dashboard should say that another plugin's adapter copy is older than the bundled one.
	 *
	 * WordPress can run only one copy, so an older copy loaded by another plugin is the one every product
	 * uses. A plugin that is itself an adapter (the official standalone plugin, in any folder) is never
	 * reported: it updates on its own. The Kit's own copy is never older than itself.
	 *
	 * @param string      $source_type   'shaped-kit', 'plugin', 'unknown' or 'none'.
	 * @param string      $source_folder Plugin folder for 'plugin', else ''.
	 * @param string|null $version       Version of the copy that runs.
	 * @param string      $bundled       Version of the bundled copy.
	 * @param callable    $file_exists   Filesystem check, injectable for tests.
	 * @return bool
	 */
	public static function is_outdated( $source_type, $source_folder, $version, $bundled, $file_exists = 'file_exists' ) {
		if ( ! in_array( $source_type, array( 'plugin', 'unknown' ), true ) ) {
			return false;
		}

		// An empty bundled version needs no check of its own: no version compares below ''.
		if ( ! is_string( $version ) || '' === $version ) {
			return false;
		}

		if ( 'plugin' === $source_type && '' !== (string) $source_folder && call_user_func( $file_exists, rtrim( WP_PLUGIN_DIR, '/\\' ) . '/' . $source_folder . '/' . self::ADAPTER_MARKER ) ) {
			return false;
		}

		return version_compare( $version, (string) $bundled, '<' );
	}

	/**
	 * Whether an adapter version is one ShapedPlugin products accept. A copy that reports no version
	 * is never compatible: nobody can say how old it is.
	 *
	 * @param string|null $version The version the adapter reports.
	 * @return bool
	 */
	public static function version_compatible( $version ) {
		return is_string( $version ) && '' !== $version && version_compare( $version, self::MIN_COMPATIBLE_VERSION, '>=' );
	}

	/**
	 * Whether this WordPress version can run the bundled adapter. Read from $wp_version rather than
	 * get_bloginfo(), whose filter another plugin could use to switch MCP off.
	 *
	 * @param string $version A WordPress version string, e.g. "7.1.3" or "6.9-beta1".
	 * @return bool
	 */
	public static function wordpress_supported( $version ) {
		$version = trim( (string) preg_replace( '/[^0-9.].*$/', '', (string) $version ), '.' );

		return '' !== $version && version_compare( $version, self::MIN_WP_VERSION, '>=' );
	}

	/**
	 * The first active plugin, other than the Kit, that is itself an MCP Adapter.
	 *
	 * @param string[] $plugin_files Absolute paths of active plugin main files.
	 * @param string   $kit_dir      The Kit's own directory.
	 * @param string   $plugins_dir  The plugins directory.
	 * @param callable $file_exists  file_exists, or a stand-in in tests.
	 * @return string The plugin's directory, or '' if there is none.
	 */
	public static function find_adapter_plugin( $plugin_files, $kit_dir, $plugins_dir, $file_exists ) {
		$kit_dir     = self::normalize( $kit_dir, true );
		$plugins_dir = self::normalize( $plugins_dir, true );

		foreach ( (array) $plugin_files as $plugin_file ) {
			$dir = self::normalize( dirname( self::normalize( $plugin_file ) ), true );

			if ( $dir === $kit_dir || $dir === $plugins_dir ) {
				continue;
			}

			if ( call_user_func( $file_exists, $dir . self::ADAPTER_MARKER ) ) {
				return $dir;
			}
		}

		return '';
	}

	/**
	 * Whether this request activates a plugin that is itself an MCP Adapter (single or bulk activation).
	 *
	 * @param array    $request     The request parameters ($_REQUEST).
	 * @param string   $plugins_dir The plugins directory.
	 * @param callable $file_exists file_exists, or a stand-in in tests.
	 * @return bool
	 */
	public static function is_adapter_activation_request( $request, $plugins_dir, $file_exists ) {
		$actions = array(
			isset( $request['action'] ) ? $request['action'] : '',
			isset( $request['action2'] ) ? $request['action2'] : '',
		);

		if ( ! array_intersect( $actions, array( 'activate', 'activate-selected' ) ) ) {
			return false;
		}

		$plugins   = isset( $request['checked'] ) && is_array( $request['checked'] ) ? $request['checked'] : array();
		$plugins[] = isset( $request['plugin'] ) ? $request['plugin'] : '';

		$plugins_dir = self::normalize( $plugins_dir, true );

		foreach ( $plugins as $plugin ) {
			if ( ! is_string( $plugin ) ) {
				continue;
			}

			$plugin = function_exists( 'wp_unslash' ) ? wp_unslash( $plugin ) : $plugin;
			$plugin = ltrim( self::normalize( trim( $plugin ) ), '/' );
			$folder = dirname( $plugin );

			if ( '' === $plugin || '.' === $folder || false !== strpos( $folder, '..' ) ) {
				continue;
			}

			if ( call_user_func( $file_exists, $plugins_dir . $folder . '/' . self::ADAPTER_MARKER ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a WP-CLI command will activate a plugin that is itself an MCP Adapter.
	 *
	 * Covers `plugin activate <name|path>…`, `plugin activate --all`, `plugin toggle`, and
	 * `plugin install … --activate[-network]`. An install's plugin is not on disk yet, so it is
	 * matched by name instead.
	 *
	 * @param string[] $args                  Positional arguments, e.g. [ 'plugin', 'activate', 'mcp-adapter' ].
	 * @param array    $assoc_args            Flags, e.g. [ 'all' => true ].
	 * @param string   $plugins_dir           The plugins directory.
	 * @param callable $file_exists           file_exists, or a stand-in in tests.
	 * @param bool     $any_adapter_installed Whether any installed plugin, other than the Kit, is an adapter.
	 * @return bool
	 */
	public static function is_cli_adapter_activation( $args, $assoc_args, $plugins_dir, $file_exists, $any_adapter_installed ) {
		$args       = array_values( (array) $args );
		$assoc_args = (array) $assoc_args;

		if ( ! isset( $args[0], $args[1] ) || 'plugin' !== $args[0] ) {
			return false;
		}

		$names = array_slice( $args, 2 );

		if ( 'install' === $args[1] ) {
			if ( empty( $assoc_args['activate'] ) && empty( $assoc_args['activate-network'] ) ) {
				return false;
			}

			foreach ( $names as $name ) {
				if ( is_string( $name ) && false !== stripos( $name, 'mcp-adapter' ) ) {
					return true;
				}
			}

			return false;
		}

		if ( ! in_array( $args[1], array( 'activate', 'toggle' ), true ) ) {
			return false;
		}

		if ( ! empty( $assoc_args['all'] ) ) {
			return (bool) $any_adapter_installed;
		}

		$plugins_dir = self::normalize( $plugins_dir, true );

		foreach ( $names as $name ) {
			if ( ! is_string( $name ) ) {
				continue;
			}

			$folder = strtok( ltrim( self::normalize( trim( $name ) ), '/' ), '/' );

			if ( false === $folder || '' === $folder || false !== strpos( $folder, '..' ) ) {
				continue;
			}

			if ( call_user_func( $file_exists, $plugins_dir . $folder . '/' . self::ADAPTER_MARKER ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Which plugin supplied the adapter, judged from the file its class was loaded from.
	 *
	 * @param string $class_file  Absolute path of the loaded adapter class.
	 * @param string $bundled_dir Shaped Kit's bundled adapter directory.
	 * @param string $plugins_dir The plugins directory.
	 * @return string 'shaped-kit', another plugin's folder name (e.g. 'seo-by-rank-math', 'mcp-adapter'), or 'unknown'.
	 */
	public static function classify_source( $class_file, $bundled_dir, $plugins_dir ) {
		$class_file = self::normalize( $class_file );

		if ( '' === $class_file ) {
			return self::SOURCE_UNKNOWN;
		}

		if ( 0 === strpos( $class_file, self::normalize( $bundled_dir, true ) ) ) {
			return self::SOURCE_KIT;
		}

		$plugins_dir = self::normalize( $plugins_dir, true );

		if ( 0 !== strpos( $class_file, $plugins_dir ) ) {
			return self::SOURCE_UNKNOWN;
		}

		$folder = strtok( substr( $class_file, strlen( $plugins_dir ) ), '/' );

		return false === $folder ? self::SOURCE_UNKNOWN : $folder;
	}

	/**
	 * Absolute paths of every active plugin main file, network-wide ones included.
	 *
	 * @return string[]
	 */
	private static function active_plugin_files() {
		$files = function_exists( 'wp_get_active_and_valid_plugins' ) ? wp_get_active_and_valid_plugins() : array();

		if ( is_multisite() && function_exists( 'wp_get_active_network_plugins' ) ) {
			$files = array_merge( $files, wp_get_active_network_plugins() );
		}

		return $files;
	}

	/**
	 * The command WP-CLI is running, already parsed before WordPress loads.
	 *
	 * @return array{0: string[], 1: array} Positional arguments and flags.
	 */
	private static function cli_arguments() {
		if ( class_exists( 'WP_CLI' ) && method_exists( 'WP_CLI', 'get_runner' ) ) {
			$runner = \WP_CLI::get_runner();

			return array( (array) $runner->arguments, (array) $runner->assoc_args );
		}

		// Fallback: the raw command line, minus the script name.
		$args  = array();
		$assoc = array();

		foreach ( array_slice( isset( $GLOBALS['argv'] ) ? (array) $GLOBALS['argv'] : array(), 1 ) as $arg ) {
			if ( 0 === strpos( $arg, '--' ) ) {
				$parts              = explode( '=', substr( $arg, 2 ), 2 );
				$assoc[ $parts[0] ] = isset( $parts[1] ) ? $parts[1] : true;
				continue;
			}

			$args[] = $arg;
		}

		return array( $args, $assoc );
	}

	/**
	 * Whether any installed plugin, other than the Kit, is itself an MCP Adapter (for `activate --all`).
	 *
	 * @return bool
	 */
	private static function adapter_plugin_installed() {
		$kit_dir = self::normalize( SHAPED_KIT_DIR, true );
		$markers = glob( self::normalize( WP_PLUGIN_DIR, true ) . '*/' . self::ADAPTER_MARKER );

		if ( ! is_array( $markers ) ) {
			return false;
		}

		foreach ( $markers as $marker ) {
			if ( 0 !== strpos( self::normalize( $marker ), $kit_dir ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Resolves symlinks so a symlinked plugins directory still matches the class file's real path.
	 *
	 * @param string $path A filesystem path.
	 * @return string
	 */
	private static function real_path( $path ) {
		$real = '' === $path ? false : realpath( $path );

		return false === $real ? $path : $real;
	}

	/**
	 * Forward slashes, and an optional single trailing slash so a prefix match stops at a folder boundary.
	 *
	 * @param string $path   A filesystem path.
	 * @param bool   $is_dir Whether to end it with a slash.
	 * @return string
	 */
	private static function normalize( $path, $is_dir = false ) {
		$path = str_replace( '\\', '/', (string) $path );

		return $is_dir ? rtrim( $path, '/' ) . '/' : $path;
	}

	/**
	 * Where the unmodified upstream adapter lives inside Shaped Kit.
	 *
	 * @return string
	 */
	private static function bundled_dir() {
		return SHAPED_KIT_DIR . 'libs/mcp-adapter/';
	}
}
