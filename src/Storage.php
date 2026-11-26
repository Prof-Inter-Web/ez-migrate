<?php
/**
 * Private working folder: migration state, exports, uploaded imports, backups.
 *
 * State lives in files rather than in the options table because a migration
 * replaces the options table of the destination.
 *
 * @package RelayMigrate
 */

namespace RelayMigrate;

defined( 'ABSPATH' ) || exit;

class Storage {

	const DIR = 'relay-migrate-data';

	public static function dir( $sub = '' ) {
		$uploads = wp_upload_dir( null, false );
		$base    = trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) . self::DIR;
		if ( ! is_dir( $base ) ) {
			wp_mkdir_p( $base );
		}
		if ( ! file_exists( $base . '/.htaccess' ) ) {
			file_put_contents( $base . '/.htaccess', "Require all denied\nDeny from all\n" );
			file_put_contents( $base . '/index.php', "<?php // Silence is golden.\n" );
			file_put_contents( $base . '/web.config', '<?xml version="1.0"?><configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>' );
		}
		$dir = $sub ? $base . '/' . $sub : $base;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" );
		}
		return $dir;
	}

	public static function random_name( $prefix, $ext ) {
		return $prefix . '-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 12, false, false ) . $ext;
	}

	/**
	 * Only plain file names are accepted, so paths cannot be injected.
	 */
	public static function file( $sub, $name ) {
		if ( ! preg_match( '/^[A-Za-z0-9._-]+$/', (string) $name ) || false !== strpos( $name, '..' ) ) {
			throw new \InvalidArgumentException( 'Invalid file name.' );
		}
		return self::dir( $sub ) . '/' . $name;
	}

	public static function save_json( $sub, $name, $data ) {
		$path = self::file( $sub, $name );
		$tmp  = $path . '.tmp';
		if ( false === file_put_contents( $tmp, wp_json_encode( $data ) ) || ! rename( $tmp, $path ) ) {
			throw new \RuntimeException( 'Cannot save ' . $name );
		}
	}

	public static function load_json( $sub, $name ) {
		$path = self::file( $sub, $name );
		if ( ! is_file( $path ) ) {
			return null;
		}
		$data = json_decode( (string) file_get_contents( $path ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Files of a folder, newest first.
	 *
	 * @return array<int,array{name:string,size:int,mtime:int}>
	 */
	public static function list_files( $sub, $pattern = '/\.sql(\.gz)?$/' ) {
		$out = array();
		foreach ( (array) glob( self::dir( $sub ) . '/*' ) as $path ) {
			$name = basename( $path );
			if ( is_file( $path ) && preg_match( $pattern, $name ) ) {
				$out[] = array( 'name' => $name, 'size' => (int) filesize( $path ), 'mtime' => (int) filemtime( $path ) );
			}
		}
		usort( $out, function ( $a, $b ) {
			return $b['mtime'] - $a['mtime'];
		} );
		return $out;
	}

	/**
	 * Remove state files older than a day and abandoned uploads.
	 */
	public static function cleanup_old() {
		foreach ( array( 'state', 'imports' ) as $sub ) {
			foreach ( (array) glob( self::dir( $sub ) . '/*' ) as $path ) {
				if ( is_file( $path ) && 'index.php' !== basename( $path ) && filemtime( $path ) < time() - DAY_IN_SECONDS ) {
					@unlink( $path ); // phpcs:ignore
				}
			}
		}
	}
}
