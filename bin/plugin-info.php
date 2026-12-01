<?php
/**
 * Reads the metadata of a plugin maintained within the monorepo (plugins/{plugin}/composer.json -> extra.shiptastic-plugin).
 *
 * The plugins (e.g. Shiptastic integration for UPS) are standalone plugins: they are not shipped with Shiptastic but
 * released to their own repository (see .github/workflows/release-plugin.yml) and - in case a wporg-slug is set - to
 * the wordpress.org plugin directory (see .github/workflows/deploy-wporg.yml).
 *
 * Usage:
 *   php bin/plugin-info.php --list                 Lists all plugins (one per line)
 *   php bin/plugin-info.php --check                Checks the metadata of all plugins and makes sure that each plugin
 *                                                  is autoloaded (development) via autoload-dev within composer.json
 *   php bin/plugin-info.php <plugin>               Prints all metadata as JSON
 *   php bin/plugin-info.php <plugin> <key>         Prints a single value, e.g. package-file
 *
 * Available keys: name (composer package), package, package-file, main-file, text-domain, repository, branch,
 * wporg-slug, namespace, needs-vendor, needs-build
 *
 * Exit code 1 in case the plugin or key does not exist (or the check fails).
 */
$root    = dirname( __DIR__ );
$plugins = array();

foreach ( (array) glob( $root . '/plugins/*/composer.json' ) as $composer_file ) {
	$composer = json_decode( (string) file_get_contents( $composer_file ), true );

	if ( ! isset( $composer['extra']['shiptastic-plugin'] ) ) {
		continue;
	}

	$slug = basename( dirname( $composer_file ) );
	$meta = array_merge(
		array(
			'package'      => '',
			'package-file' => '',
			'main-file'    => '',
			'text-domain'  => '',
			'repository'   => '',
			'branch'       => 'main',
			// The wordpress.org plugin directory slug. Leave empty for plugins not available on wordpress.org.
			'wporg-slug'   => '',
		),
		$composer['extra']['shiptastic-plugin']
	);

	// Whether the plugin requires (non-platform) runtime packages which need to be shipped within /vendor, e.g. the jetpack autoloader.
	// Shiptastic core is provided by the host plugin.
	$requires             = array_filter(
		array_keys( isset( $composer['require'] ) ? $composer['require'] : array() ),
		function ( $package ) {
			return false !== strpos( $package, '/' ) && 0 !== strpos( $package, 'vendidero/shiptastic' );
		}
	);
	$meta['needs-vendor'] = empty( $requires ) ? 'no' : 'yes';
	// Whether the plugin contains assets to be built via webpack (plugins/{plugin}/webpack.config.js, see webpack.config.js).
	// The build is shipped within plugins/{plugin}/build.
	$meta['needs-build'] = file_exists( dirname( $composer_file ) . '/webpack.config.js' ) ? 'yes' : 'no';
	$meta['name']        = isset( $composer['name'] ) ? $composer['name'] : '';
	$psr4                = isset( $composer['autoload']['psr-4'] ) ? $composer['autoload']['psr-4'] : array();
	$meta['namespace']   = empty( $psr4 ) ? '' : (string) key( $psr4 );

	$plugins[ $slug ] = $meta;
}

ksort( $plugins );

$plugin = isset( $argv[1] ) ? $argv[1] : '--list';
$key    = isset( $argv[2] ) ? $argv[2] : '';

if ( '--list' === $plugin ) {
	echo implode( "\n", array_keys( $plugins ) ) . "\n";
	exit( 0 );
}

if ( '--check' === $plugin ) {
	$root_composer = json_decode( (string) file_get_contents( $root . '/composer.json' ), true );
	$autoload_dev  = isset( $root_composer['autoload-dev']['psr-4'] ) ? $root_composer['autoload-dev']['psr-4'] : array();
	$require_dev   = isset( $root_composer['require-dev'] ) ? $root_composer['require-dev'] : array();
	$errors        = array();

	foreach ( $plugins as $slug => $meta ) {
		foreach ( array( 'name', 'package', 'package-file', 'main-file', 'text-domain', 'repository', 'namespace' ) as $required ) {
			if ( empty( $meta[ $required ] ) ) {
				$errors[] = "{$slug}: missing extra.shiptastic-plugin.{$required} (or the package name/psr-4 autoload) within plugins/{$slug}/composer.json.";
			}
		}

		foreach ( array( 'package-file', 'main-file' ) as $file ) {
			if ( ! empty( $meta[ $file ] ) && ! file_exists( "{$root}/plugins/{$slug}/{$meta[ $file ]}" ) ) {
				$errors[] = "{$slug}: {$file} plugins/{$slug}/{$meta[ $file ]} does not exist.";
			}
		}

		if ( ! empty( $meta['wporg-slug'] ) && ! file_exists( "{$root}/plugins/{$slug}/readme.txt" ) ) {
			$errors[] = "{$slug}: plugins/{$slug}/readme.txt is required for wordpress.org plugins.";
		}

		if ( ! empty( $meta['namespace'] ) ) {
			$src = (array) current( json_decode( (string) file_get_contents( "{$root}/plugins/{$slug}/composer.json" ), true )['autoload']['psr-4'] );
			$dir = 'plugins/' . $slug . '/' . rtrim( (string) $src[0], '/' ) . '/';

			if ( ! isset( $autoload_dev[ $meta['namespace'] ] ) || rtrim( (string) $autoload_dev[ $meta['namespace'] ], '/' ) . '/' !== $dir ) {
				$errors[] = "{$slug}: add \"" . str_replace( '\\', '\\\\', $meta['namespace'] ) . "\": \"{$dir}\" to autoload-dev.psr-4 within composer.json.";
			}
		}

		// Runtime packages of the plugin need to be available while developing (loaded via Shiptastic core).
		$composer = json_decode( (string) file_get_contents( "{$root}/plugins/{$slug}/composer.json" ), true );

		foreach ( array_keys( isset( $composer['require'] ) ? $composer['require'] : array() ) as $package ) {
			if ( false === strpos( $package, '/' ) || in_array( $package, array( 'automattic/jetpack-autoloader', 'composer/installers' ), true ) || 0 === strpos( $package, 'vendidero/shiptastic' ) ) {
				continue;
			}

			if ( ! isset( $require_dev[ $package ] ) && ! isset( $root_composer['require'][ $package ] ) ) {
				$errors[] = "{$slug}: add \"{$package}\" to require-dev within composer.json (required by the plugin).";
			}
		}
	}

	if ( ! empty( $errors ) ) {
		fwrite( STDERR, implode( "\n", $errors ) . "\n" );
		exit( 1 );
	}

	echo 'All ' . count( $plugins ) . " plugin(s) are registered.\n";
	exit( 0 );
}

if ( ! isset( $plugins[ $plugin ] ) ) {
	fwrite( STDERR, "Unknown plugin: {$plugin}\n" );
	exit( 1 );
}

if ( '' === $key ) {
	echo json_encode( $plugins[ $plugin ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
	exit( 0 );
}

if ( ! array_key_exists( $key, $plugins[ $plugin ] ) ) {
	fwrite( STDERR, "Unknown key: {$key}\n" );
	exit( 1 );
}

echo $plugins[ $plugin ][ $key ] . "\n";
