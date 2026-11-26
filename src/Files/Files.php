<?php
/**
 * File scanning, reading and writing for media, themes, plugins and other wp-content files.
 *
 * @package RelayMigrate
 */

namespace RelayMigrate\Files;

use RelayMigrate\Storage;

defined( 'ABSPATH' ) || exit;

class Files {

	const ROOTS = array( 'uploads', 'themes', 'plugins', 'muplugins', 'others' );

	/** Names skipped everywhere. */
	const EXCLUDED_NAMES = array( '.git', '.svn', '.hg', 'node_modules', '.DS_Store', 'Thumbs.db', '.sass-cache' );

	/**
	 * Absolute path of a root.
	 */
	public static function root_path( $root ) {
		switch ( $root ) {
			case 'uploads':
				$dir = wp_upload_dir( null, false );
				return wp_normalize_path( $dir['basedir'] );
			case 'themes':
				return wp_normalize_path( get_theme_root() );
			case 'plugins':
				return wp_normalize_path( WP_PLUGIN_DIR );
			case 'muplugins':
				return wp_normalize_path( WPMU_PLUGIN_DIR );
			case 'others':
				return wp_normalize_path( WP_CONTENT_DIR );
		}
		throw new \InvalidArgumentException( 'Unknown file root: ' . $root );
	}

	/**
	 * Top-level items of the "others" root that belong to another root (or are caches) and must be skipped.
	 */
	private static function others_excluded() {
		$content = trailingslashit( self::root_path( 'others' ) );
		$skip    = array( 'cache', 'upgrade', 'upgrade-temp-backup', 'backups-dup-lite', 'updraft', 'ai1wm-backups', 'wflogs', 'debug.log' );
		foreach ( array( 'uploads', 'themes', 'plugins', 'muplugins' ) as $root ) {
			$path = trailingslashit( self::root_path( $root ) );
			if ( 0 === strpos( $path, $content ) ) {
				$skip[] = strtok( substr( $path, strlen( $content ) ), '/' );
			}
		}
		return array_unique( $skip );
	}

	/**
	 * Top-level entries of a root, so users can pick individual themes or plugins.
	 *
	 * @return string[]
	 */
	public static function top_level( $root ) {
		$base = self::root_path( $root );
		if ( ! is_dir( $base ) ) {
			return array();
		}
		$items = array();
		foreach ( scandir( $base ) as $name ) {
			if ( '.' === $name || '..' === $name || self::is_excluded_top( $root, $name ) ) {
				continue;
			}
			if ( 'index.php' === $name && in_array( $root, array( 'themes', 'plugins' ), true ) ) {
				continue; // "Silence is golden" placeholder, not something to pick.
			}
			$items[] = $name;
		}
		return $items;
	}

	private static function is_excluded_top( $root, $name ) {
		if ( in_array( $name, self::EXCLUDED_NAMES, true ) ) {
			return true;
		}
		if ( 'plugins' === $root && basename( dirname( RELAY_MIGRATE_FILE ) ) === $name ) {
			return true; // Never overwrite or delete ourselves.
		}
		if ( 'uploads' === $root && Storage::DIR === $name ) {
			return true;
		}
		if ( 'others' === $root && in_array( $name, self::others_excluded(), true ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Build the list of files under a root.
	 *
	 * @param string        $root
	 * @param string[]|null $only Limit to these top-level entries (null: everything).
	 *
	 * @return array<int,array{0:string,1:int,2:int}> [relative path, size, mtime]
	 */
	public static function scan( $root, $only = null ) {
		$base  = self::root_path( $root );
		$files = array();
		if ( ! is_dir( $base ) ) {
			return $files;
		}
		foreach ( self::top_level( $root ) as $name ) {
			if ( is_array( $only ) && ! in_array( $name, $only, true ) ) {
				continue;
			}
			self::walk( $base, $name, $files );
		}
		return $files;
	}

	private static function walk( $base, $rel, array &$files ) {
		$abs = $base . '/' . $rel;
		if ( is_link( $abs ) ) {
			return; // Symlinks are skipped to avoid loops and writing outside the root.
		}
		if ( is_file( $abs ) ) {
			if ( '.relaypart' !== substr( $rel, -10 ) ) {
				$files[] = array( $rel, (int) filesize( $abs ), (int) filemtime( $abs ) );
			}
			return;
		}
		if ( ! is_dir( $abs ) ) {
			return;
		}
		$entries = @scandir( $abs ); // phpcs:ignore
		if ( false === $entries ) {
			return;
		}
		foreach ( $entries as $name ) {
			if ( '.' === $name || '..' === $name || in_array( $name, self::EXCLUDED_NAMES, true ) ) {
				continue;
			}
			self::walk( $base, $rel . '/' . $name, $files );
		}
	}

	/**
	 * Resolve a relative path inside a root, refusing anything that could escape it.
	 */
	public static function safe_path( $root, $rel ) {
		$rel = str_replace( '\\', '/', (string) $rel );
		if ( '' === $rel || false !== strpos( $rel, "\0" ) || '/' === $rel[0] || preg_match( '#(^|/)\.\.?(/|$)#', $rel ) || preg_match( '#^[a-zA-Z]:#', $rel ) ) {
			throw new \InvalidArgumentException( 'Unsafe path: ' . $rel );
		}
		$top = strtok( $rel, '/' );
		if ( self::is_excluded_top( $root, $top ) ) {
			throw new \InvalidArgumentException( 'Protected path: ' . $rel );
		}
		foreach ( explode( '/', $rel ) as $segment ) {
			if ( in_array( $segment, self::EXCLUDED_NAMES, true ) ) {
				throw new \InvalidArgumentException( 'Excluded path: ' . $rel );
			}
		}
		$base = self::root_path( $root );
		$abs  = $base . '/' . $rel;

		// The closest existing parent must resolve inside the root (catches symlinked directories).
		$parent = dirname( $abs );
		while ( ! file_exists( $parent ) && strlen( $parent ) > strlen( $base ) ) {
			$parent = dirname( $parent );
		}
		$real_parent = realpath( $parent );
		$real_base   = realpath( $base );
		if ( false === $real_base || false === $real_parent || 0 !== strpos( wp_normalize_path( $real_parent ) . '/', wp_normalize_path( $real_base ) . '/' ) ) {
			throw new \InvalidArgumentException( 'Path escapes its root: ' . $rel );
		}
		if ( is_link( $abs ) ) {
			throw new \InvalidArgumentException( 'Refusing to write through a symlink: ' . $rel );
		}
		return $abs;
	}

	/**
	 * Read file pieces.
	 *
	 * @param array $items list of {path, offset, length}
	 *
	 * @return array list of {path, offset, total, mtime, data(base64)}
	 */
	public static function read( $root, array $items ) {
		$out = array();
		foreach ( $items as $item ) {
			$abs = self::safe_path( $root, $item['path'] );
			if ( ! is_file( $abs ) || ! is_readable( $abs ) ) {
				$out[] = array( 'path' => $item['path'], 'missing' => true );
				continue;
			}
			$fh = fopen( $abs, 'rb' );
			fseek( $fh, (int) $item['offset'] );
			$length = (int) $item['length'];
			$data   = $length > 0 ? (string) fread( $fh, $length ) : '';
			fclose( $fh );
			clearstatcache( true, $abs );
			$out[] = array(
				'path'   => $item['path'],
				'offset' => (int) $item['offset'],
				'total'  => (int) filesize( $abs ),
				'mtime'  => (int) filemtime( $abs ),
				'data'   => base64_encode( $data ),
			);
		}
		return $out;
	}

	/**
	 * Write file pieces. A file is moved into place when its last piece arrives.
	 *
	 * @param array $items list of {path, offset, total, mtime, data(base64)}
	 *
	 * @return array{written:int,completed:int}
	 */
	public static function write( $root, array $items ) {
		$written   = 0;
		$completed = 0;
		foreach ( $items as $item ) {
			if ( ! empty( $item['missing'] ) ) {
				continue;
			}
			$abs  = self::safe_path( $root, $item['path'] );
			$data = base64_decode( (string) $item['data'], true );
			if ( false === $data ) {
				throw new \RuntimeException( 'Corrupt file data for ' . $item['path'] );
			}
			$dir = dirname( $abs );
			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				throw new \RuntimeException( 'Cannot create folder for ' . $item['path'] );
			}
			$part   = $abs . '.relaypart';
			$offset = (int) $item['offset'];
			if ( 0 === $offset && file_exists( $part ) ) {
				unlink( $part );
			}
			$fh = fopen( $part, 'c' );
			if ( ! $fh ) {
				throw new \RuntimeException( 'Cannot write ' . $item['path'] );
			}
			fseek( $fh, $offset );
			fwrite( $fh, $data );
			fclose( $fh );
			$written += strlen( $data );

			if ( $offset + strlen( $data ) >= (int) $item['total'] ) {
				clearstatcache( true, $part );
				if ( filesize( $part ) !== (int) $item['total'] ) {
					unlink( $part );
					throw new \RuntimeException( 'Size mismatch for ' . $item['path'] . ', the source file probably changed during the transfer.' );
				}
				if ( is_dir( $abs ) ) {
					throw new \RuntimeException( 'A folder is in the way of ' . $item['path'] );
				}
				if ( ! rename( $part, $abs ) ) {
					throw new \RuntimeException( 'Cannot move ' . $item['path'] . ' into place.' );
				}
				@chmod( $abs, 0644 ); // phpcs:ignore
				touch( $abs, (int) $item['mtime'] );
				$completed++;
			}
		}
		return array( 'written' => $written, 'completed' => $completed );
	}

	/**
	 * Delete files (and folders left empty).
	 *
	 * @return int Number of deleted files.
	 */
	public static function delete( $root, array $paths ) {
		$deleted = 0;
		$base    = self::root_path( $root );
		foreach ( $paths as $rel ) {
			$abs = self::safe_path( $root, $rel );
			if ( is_file( $abs ) && unlink( $abs ) ) {
				$deleted++;
				$dir = dirname( $abs );
				while ( strlen( $dir ) > strlen( $base ) && is_dir( $dir ) && 2 === count( (array) @scandir( $dir ) ) ) { // phpcs:ignore
					@rmdir( $dir ); // phpcs:ignore
					$dir = dirname( $dir );
				}
			}
		}
		return $deleted;
	}
}
