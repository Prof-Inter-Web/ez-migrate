<?php
/**
 * A resumable migration: push, pull, export, import or find & replace.
 *
 * Work is split into small steps so it can be driven by the browser (one AJAX
 * request per step) or by WP-CLI (a loop). State is kept in a JSON file.
 *
 * @package EzMigrate
 */

namespace EzMigrate\Migration;

use EzMigrate\Db\Db;
use EzMigrate\Db\InPlaceReplacer;
use EzMigrate\Db\SqlFile;
use EzMigrate\Remote\LocalSite;
use EzMigrate\Remote\RemoteSite;
use EzMigrate\Remote\Site;
use EzMigrate\Settings;
use EzMigrate\Storage;

defined( 'ABSPATH' ) || exit;

class Migration {

	const INTENTS = array( 'push', 'pull', 'export', 'import', 'find_replace', 'backup' );

	/** @var array */
	private $s;

	/** @var Site|null */
	private $remote;

	private function __construct( array $state ) {
		$this->s = $state;
	}

	/* ------------------------------------------------------------------ */
	/* Creation                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * @param array $config See README for keys.
	 */
	public static function create( array $config ) {
		$intent = isset( $config['intent'] ) ? $config['intent'] : '';
		if ( ! in_array( $intent, self::INTENTS, true ) ) {
			throw new \InvalidArgumentException( 'Unknown migration type.' );
		}
		if ( is_multisite() ) {
			throw new \RuntimeException( __( 'Multisite networks are not supported yet.', 'ez-migrate' ) );
		}

		$options = wp_parse_args(
			isset( $config['options'] ) ? (array) $config['options'] : array(),
			array(
				'skip_guid'           => true,
				'exclude_transients'  => true,
				'exclude_revisions'   => false,
				'exclude_spam'        => false,
				'keep_active_plugins' => false,
				'keep_blog_public'    => false,
				'post_types'          => null,
			)
		);

		$local      = new LocalSite();
		$local_info = $local->call( 'info' );

		$state = array(
			'id'         => wp_generate_password( 20, false, false ),
			'intent'     => $intent,
			'created'    => time(),
			'status'     => 'running',
			'error'      => null,
			'log'        => array(),
			'options'    => $options,
			'database'   => ! isset( $config['database'] ) || (bool) $config['database'],
			'backup'     => ! empty( $config['backup'] ),
			'gzip'       => ! isset( $config['gzip'] ) || (bool) $config['gzip'],
			'local'      => self::slim_info( $local_info ),
			'remote'     => null,
			'connection' => null,
			'files'      => array(),
			'stages'     => array(),
			'stage'      => 0,
			'pos'        => array(),
			'profile'    => isset( $config['profile'] ) ? (string) $config['profile'] : null,
			'stats'      => array( 'tables' => 0, 'rows' => 0, 'files_copied' => 0, 'files_deleted' => 0, 'bytes_files' => 0 ),
			'finished'   => null,
			'bytes_done' => 0,
			'bytes_all'  => 0,
			'result'     => array(),
		);

		$source_info = $local_info;
		$dest_info   = $local_info;

		if ( 'push' === $intent || 'pull' === $intent ) {
			$conn   = Settings::parse_connection_info( isset( $config['connection'] ) ? $config['connection'] : '' );
			$remote = new RemoteSite( $conn['url'], $conn['key'], Settings::get()['verify_ssl'] );
			$info   = $remote->call( 'info' );
			if ( ! empty( $info['multisite'] ) ) {
				throw new \RuntimeException( __( 'The remote site is a multisite network, which is not supported yet.', 'ez-migrate' ) );
			}
			if ( 'push' === $intent && empty( $info['allow_push'] ) ) {
				throw new \RuntimeException( __( 'The remote site does not accept pushes. Turn on "Allow push" in its EZ Migrate settings.', 'ez-migrate' ) );
			}
			if ( 'pull' === $intent && empty( $info['allow_pull'] ) ) {
				throw new \RuntimeException( __( 'The remote site does not allow pulls. Turn on "Allow pull" in its EZ Migrate settings.', 'ez-migrate' ) );
			}
			if ( untrailingslashit( $info['site_url'] ) === untrailingslashit( $local_info['site_url'] ) && $info['path'] === $local_info['path'] ) {
				throw new \RuntimeException( __( 'That connection info belongs to this very site.', 'ez-migrate' ) );
			}
			$state['connection'] = $conn;
			$state['remote']     = self::slim_info( $info );
			if ( 'push' === $intent ) {
				$dest_info = $info;
			} else {
				$source_info = $info;
			}
		}

		$state['source'] = 'pull' === $intent ? 'remote' : 'local';
		$state['dest']   = 'push' === $intent ? 'remote' : ( in_array( $intent, array( 'export', 'backup' ), true ) ? 'file' : 'local' );

		// Find & replace pairs: automatic URL/path pairs first, then the user's.
		$pairs = array();
		if ( ! isset( $config['auto_pairs'] ) || $config['auto_pairs'] ) {
			if ( in_array( $intent, array( 'push', 'pull' ), true ) ) {
				$pairs = self::auto_pairs( $source_info, $dest_info );
			}
		}
		foreach ( isset( $config['pairs'] ) ? (array) $config['pairs'] : array() as $pair ) {
			if ( isset( $pair['find'] ) && '' !== (string) $pair['find'] ) {
				$pairs[] = array(
					'find'             => (string) $pair['find'],
					'replace'          => isset( $pair['replace'] ) ? (string) $pair['replace'] : '',
					'regex'            => ! empty( $pair['regex'] ),
					'case_insensitive' => ! empty( $pair['case_insensitive'] ),
				);
			}
		}
		new \EzMigrate\Replacer( $pairs ); // Validates regular expressions early.
		$state['pairs'] = $pairs;

		// Tables.
		$state['source_prefix'] = $source_info['prefix'];
		$state['dest_prefix']   = $dest_info['prefix'];
		$state['tables']        = array();
		if ( 'import' !== $intent && $state['database'] ) {
			$state['tables'] = self::pick_tables( $source_info, isset( $config['tables'] ) ? $config['tables'] : null );
			if ( empty( $state['tables'] ) ) {
				throw new \RuntimeException( __( 'No tables to migrate.', 'ez-migrate' ) );
			}
			foreach ( $state['tables'] as $t ) {
				$state['bytes_all'] += $t['bytes'];
			}
		}

		// Files.
		if ( in_array( $intent, array( 'push', 'pull' ), true ) && ! empty( $config['files'] ) ) {
			$state['files']        = self::pick_files( (array) $config['files'], $source_info );
			$state['delete_extra'] = ! empty( $config['delete_extra'] );
		}

		// Import file.
		if ( 'import' === $intent ) {
			$name = isset( $config['import_file'] ) ? basename( (string) $config['import_file'] ) : '';
			if ( '' === $name || ! is_file( Storage::file( 'imports', $name ) ) ) {
				throw new \RuntimeException( __( 'Upload a .sql or .sql.gz file to import.', 'ez-migrate' ) );
			}
			$state['import_file'] = $name;
			$state['bytes_all']   = (int) filesize( Storage::file( 'imports', $name ) );

			// Files made by EZ Migrate say where they came from: replace those URLs and paths automatically.
			$header = SqlFile::read_header( Storage::file( 'imports', $name ) );
			if ( ( ! isset( $config['auto_pairs'] ) || $config['auto_pairs'] ) && isset( $header['home_url'], $header['site_url'], $header['path'] ) ) {
				$state['pairs'] = array_merge( self::auto_pairs( $header, $local_info ), $state['pairs'] );
			}
		}

		$state['stages'] = array_map(
			function ( $stage ) use ( $state ) {
				$stage['done']  = 0;
				$stage['total'] = 'tables' === $stage['type'] ? $state['bytes_all'] : ( 'import_file' === $stage['type'] ? $state['bytes_all'] : 0 );
				return $stage;
			},
			self::plan( $state )
		);

		$migration = new self( $state );
		$migration->log( sprintf( 'Migration created (%s).', $intent ) );
		$migration->save();
		Storage::cleanup_old();
		return $migration;
	}

	private static function slim_info( array $info ) {
		unset( $info['tables'] );
		return $info;
	}

	/**
	 * Default replacements: the source URLs and path become the destination's.
	 */
	public static function auto_pairs( array $source, array $dest ) {
		$pairs = array();
		$add   = function ( $find, $replace ) use ( &$pairs ) {
			if ( '' !== $find && $find !== $replace ) {
				foreach ( $pairs as $p ) {
					if ( $p['find'] === $find ) {
						return;
					}
				}
				$pairs[] = array( 'find' => $find, 'replace' => $replace );
			}
		};
		foreach ( array( 'home_url', 'site_url' ) as $key ) {
			$from = untrailingslashit( $source[ $key ] );
			$to   = untrailingslashit( $dest[ $key ] );
			$add( $from, $to );
			$add( preg_replace( '#^https?:#i', '', $from ), preg_replace( '#^https?:#i', '', $to ) );
		}
		$add( untrailingslashit( $source['path'] ), untrailingslashit( $dest['path'] ) );
		if ( isset( $source['uploads_path'], $dest['uploads_path'] ) && 0 !== strpos( $source['uploads_path'], $source['path'] ) ) {
			$add( $source['uploads_path'], $dest['uploads_path'] );
		}
		return $pairs;
	}

	private static function pick_tables( array $info, $wanted ) {
		$all = array();
		foreach ( $info['tables'] as $t ) {
			$all[ $t['name'] ] = $t;
		}
		$out = array();
		if ( is_array( $wanted ) && $wanted ) {
			foreach ( $wanted as $name ) {
				if ( ! isset( $all[ $name ] ) ) {
					/* translators: %s: table name */
					throw new \RuntimeException( sprintf( __( 'Table %s does not exist on the source site.', 'ez-migrate' ), $name ) );
				}
				$out[] = $all[ $name ];
			}
			return $out;
		}
		foreach ( $all as $name => $t ) {
			if ( 0 === strpos( $name, $info['prefix'] ) ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	private static function pick_files( array $files, array $source_info ) {
		$out = array();
		if ( ! empty( $files['uploads'] ) ) {
			$out[] = array( 'root' => 'uploads', 'only' => null );
		}
		foreach ( array( 'themes', 'plugins', 'muplugins' ) as $root ) {
			if ( empty( $files[ $root ] ) ) {
				continue;
			}
			$only = null;
			if ( is_array( $files[ $root ] ) ) {
				$available = isset( $source_info['roots'][ $root ] ) ? $source_info['roots'][ $root ] : array();
				$only      = array_values( array_intersect( array_map( 'strval', $files[ $root ] ), $available ) );
				if ( empty( $only ) ) {
					continue;
				}
			}
			$out[] = array( 'root' => $root, 'only' => $only );
		}
		if ( ! empty( $files['others'] ) ) {
			$out[] = array( 'root' => 'others', 'only' => null );
		}
		return $out;
	}

	private static function plan( array $s ) {
		$stages = array();
		$db     = $s['database'];
		switch ( $s['intent'] ) {
			case 'export':
				$stages[] = array( 'type' => 'tables', 'sink' => 'file' );
				break;
			case 'backup':
				$stages[] = array( 'type' => 'tables', 'sink' => 'file', 'folder' => 'backups' );
				break;
			case 'import':
				if ( $s['backup'] ) {
					$stages[] = array( 'type' => 'backup' );
				}
				$stages[] = array( 'type' => 'prepare' );
				$stages[] = array( 'type' => 'import_file' );
				$stages[] = array( 'type' => 'replace' );
				$stages[] = array( 'type' => 'finalize' );
				break;
			default: // push, pull, find_replace
				if ( $s['backup'] && 'local' === $s['dest'] && $db ) {
					$stages[] = array( 'type' => 'backup' );
				}
				if ( $db ) {
					$stages[] = array( 'type' => 'prepare' );
					$stages[] = array( 'type' => 'tables', 'sink' => 'dest' );
				}
				foreach ( $s['files'] as $i => $f ) {
					$stages[] = array( 'type' => 'files', 'index' => $i );
				}
				if ( $db ) {
					$stages[] = array( 'type' => 'finalize' );
				}
		}
		return $stages;
	}

	/* ------------------------------------------------------------------ */
	/* Persistence                                                         */
	/* ------------------------------------------------------------------ */

	public static function load( $id ) {
		if ( ! preg_match( '/^[A-Za-z0-9]{20}$/', (string) $id ) ) {
			throw new \InvalidArgumentException( 'Invalid migration id.' );
		}
		$state = Storage::load_json( 'state', $id . '.json' );
		if ( ! $state ) {
			throw new \RuntimeException( __( 'This migration no longer exists.', 'ez-migrate' ) );
		}
		return new self( $state );
	}

	public function save() {
		Storage::save_json( 'state', $this->s['id'] . '.json', $this->s );
	}

	public function id() {
		return $this->s['id'];
	}

	public function state() {
		return $this->s;
	}

	private function log( $message ) {
		$this->s['log'][] = array( time(), $message );
		if ( count( $this->s['log'] ) > 300 ) {
			$this->s['log'] = array_slice( $this->s['log'], -300 );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Running                                                             */
	/* ------------------------------------------------------------------ */

	private function site( $which ) {
		if ( 'remote' === $which ) {
			if ( ! $this->remote ) {
				$c            = $this->s['connection'];
				$this->remote = new RemoteSite( $c['url'], $c['key'], Settings::get()['verify_ssl'] );
			}
			return $this->remote;
		}
		return new LocalSite();
	}

	/**
	 * Do as much work as fits in $budget seconds.
	 */
	public function step( $budget = 8.0 ) {
		if ( 'running' !== $this->s['status'] ) {
			return $this->progress();
		}

		$lock = fopen( Storage::file( 'state', $this->s['id'] . '.lock' ), 'c' );
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			$p         = $this->progress();
			$p['busy'] = true;
			return $p;
		}

		$started = microtime( true );
		try {
			while ( 'running' === $this->s['status'] && microtime( true ) - $started < $budget ) {
				if ( $this->s['stage'] >= count( $this->s['stages'] ) ) {
					$this->complete();
					break;
				}
				$remaining = max( 1.0, $budget - ( microtime( true ) - $started ) );
				$this->run_stage( $this->s['stages'][ $this->s['stage'] ], $remaining );
				$this->save();
			}
		} catch ( \Throwable $e ) {
			$this->s['status'] = 'error';
			$this->s['error']  = $e->getMessage();
			$this->log( 'Error: ' . $e->getMessage() );
			$this->safe_cleanup();
		}
		$this->save();
		flock( $lock, LOCK_UN );
		fclose( $lock );
		return $this->progress();
	}

	/**
	 * Record progress on the current stage.
	 */
	private function stat( $done, $total = null ) {
		$i = $this->s['stage'];
		if ( ! isset( $this->s['stages'][ $i ] ) ) {
			return;
		}
		if ( null !== $total ) {
			$this->s['stages'][ $i ]['total'] = (int) $total;
		}
		$this->s['stages'][ $i ]['done'] += (int) $done;
	}

	private function next_stage() {
		$i = $this->s['stage'];
		if ( isset( $this->s['stages'][ $i ] ) ) {
			$this->s['stages'][ $i ]['total'] = max( 1, (int) $this->s['stages'][ $i ]['total'] );
			$this->s['stages'][ $i ]['done']  = $this->s['stages'][ $i ]['total'];
		}
		$this->s['stage']++;
		$this->s['pos'] = array();
	}

	private function run_stage( array $stage, $budget ) {
		switch ( $stage['type'] ) {
			case 'prepare':
				$this->site( $this->s['dest'] )->call( 'prepare' );
				$this->log( 'Destination ready.' );
				$this->next_stage();
				return;
			case 'backup':
				$this->stage_backup( $budget );
				return;
			case 'tables':
				$this->stage_tables( $stage['sink'], $budget );
				return;
			case 'import_file':
				$this->stage_import_file( $budget );
				return;
			case 'replace':
				$this->stage_replace( $budget );
				return;
			case 'files':
				$this->stage_files( $this->s['files'][ $stage['index'] ], $budget );
				return;
			case 'finalize':
				$this->stage_finalize();
				return;
		}
		throw new \RuntimeException( 'Unknown stage ' . $stage['type'] );
	}

	private function dest_table_name( $table ) {
		$src = $this->s['source_prefix'];
		if ( '' !== $src && 0 === strpos( $table, $src ) ) {
			return $this->s['dest_prefix'] . substr( $table, strlen( $src ) );
		}
		return $table;
	}

	private function chunk_limits() {
		$max = 4 * MB_IN_BYTES;
		if ( 'remote' === $this->s['dest'] && ! empty( $this->s['remote']['max_request_bytes'] ) ) {
			$max = min( $max, (int) $this->s['remote']['max_request_bytes'] );
		}
		$packet = 'remote' === $this->s['dest'] ? (int) $this->s['remote']['max_allowed_packet'] : (int) $this->s['local']['max_allowed_packet'];
		$stmt   = $packet > 0 ? min( 1 * MB_IN_BYTES, (int) ( $packet / 2 ) ) : 512 * KB_IN_BYTES;
		return array( max( 256 * KB_IN_BYTES, $max ), max( 64 * KB_IN_BYTES, $stmt ) );
	}

	/**
	 * Copy tables from the source to the destination (or to a file for exports).
	 */
	private function stage_tables( $sink, $budget ) {
		$pos     = $this->s['pos'] + array( 'table' => 0, 'cursor' => null, 'file' => null );
		$started = microtime( true );
		list( $max_bytes, $stmt_bytes ) = $this->chunk_limits();

		$folder = isset( $this->s['stages'][ $this->s['stage'] ]['folder'] ) ? $this->s['stages'][ $this->s['stage'] ]['folder'] : 'exports';
		if ( 'file' === $sink && null === $pos['file'] ) {
			$pos['file'] = 'backups' === $folder ? Storage::random_name( 'backup', '.sql.gz' ) : Storage::random_name( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) wp_parse_url( $this->s['local']['home_url'], PHP_URL_HOST ) ) ) ?: 'site', $this->s['gzip'] ? '.sql.gz' : '.sql' );
			SqlFile::append( Storage::file( $folder, $pos['file'] ), SqlFile::header( $this->s['local'] ) );
		}

		$source = $this->site( $this->s['source'] );
		$dest   = 'file' === $sink ? null : $this->site( $this->s['dest'] );

		while ( $pos['table'] < count( $this->s['tables'] ) && microtime( true ) - $started < $budget ) {
			$table = $this->s['tables'][ $pos['table'] ];
			$final = 'file' === $sink ? $table['name'] : $this->dest_table_name( $table['name'] );
			$chunk = $source->call(
				'export_chunk',
				array(
					'table'           => $table['name'],
					'dest_table'      => 'file' === $sink ? $final : Db::TEMP_PREFIX . $final,
					'cursor'          => $pos['cursor'],
					'pairs'           => $this->s['pairs'],
					'options'         => $this->s['options'],
					'source_prefix'   => $this->s['source_prefix'],
					'max_bytes'       => $max_bytes,
					'statement_bytes' => $stmt_bytes,
					'time_limit'      => min( 5.0, max( 1.0, $budget / 2 ) ),
				)
			);
			if ( 'file' === $sink ) {
				SqlFile::append_statements( Storage::file( $folder, $pos['file'] ), $chunk['statements'] );
			} elseif ( $chunk['statements'] ) {
				$dest->call( 'import_chunk', array( 'statements' => $chunk['statements'] ) );
			}
			$this->s['bytes_done'] += (int) $chunk['bytes'];
			$this->s['stats']['rows'] += (int) $chunk['rows'];
			$this->stat( (int) $chunk['bytes'] );
			$pos['cursor']          = $chunk['cursor'];
			$pos['label']           = $table['name'];
			if ( $chunk['done'] ) {
				$this->log( sprintf( 'Table %s migrated.', $table['name'] ) );
				$this->s['stats']['tables']++;
				$pos['table']++;
				$pos['cursor'] = null;
			}
			$this->s['pos'] = $pos;
		}

		if ( $pos['table'] >= count( $this->s['tables'] ) ) {
			if ( 'file' === $sink ) {
				$this->s['result'][ 'backups' === $folder ? 'backup_file' : 'export_file' ] = $pos['file'];
				$this->log( 'Export written to ' . $pos['file'] );
			}
			$this->next_stage();
		}
	}

	/**
	 * Before replacing local tables, save them to a SQL file.
	 */
	private function stage_backup( $budget ) {
		$pos     = $this->s['pos'] + array( 'table' => 0, 'cursor' => null, 'file' => null, 'tables' => null );
		$started = microtime( true );

		if ( null === $pos['tables'] ) {
			$pos['tables'] = array();
			$wanted        = array();
			foreach ( $this->s['tables'] as $t ) {
				$wanted[] = $this->dest_table_name( $t['name'] );
			}
			foreach ( Db::list_tables() as $t ) {
				if ( 'import' === $this->s['intent'] ? 0 === strpos( $t['name'], $this->s['local']['prefix'] ) : in_array( $t['name'], $wanted, true ) ) {
					$pos['tables'][] = $t['name'];
					$this->stat( 0, $this->s['stages'][ $this->s['stage'] ]['total'] + $t['bytes'] );
				}
			}
			$pos['file'] = Storage::random_name( 'backup', '.sql.gz' );
			SqlFile::append( Storage::file( 'backups', $pos['file'] ), SqlFile::header( $this->s['local'] ) );
		}

		$local = new LocalSite();
		while ( $pos['table'] < count( $pos['tables'] ) && microtime( true ) - $started < $budget ) {
			$name  = $pos['tables'][ $pos['table'] ];
			$chunk = $local->call( 'export_chunk', array( 'table' => $name, 'dest_table' => $name, 'cursor' => $pos['cursor'], 'time_limit' => 3.0 ) );
			SqlFile::append_statements( Storage::file( 'backups', $pos['file'] ), $chunk['statements'] );
			$this->stat( (int) $chunk['bytes'] );
			$pos['cursor'] = $chunk['cursor'];
			$pos['label']  = $name;
			if ( $chunk['done'] ) {
				$pos['table']++;
				$pos['cursor'] = null;
			}
			$this->s['pos'] = $pos;
		}
		$this->s['pos'] = $pos;
		if ( $pos['table'] >= count( $pos['tables'] ) ) {
			$this->s['result']['backup_file'] = $pos['file'];
			$this->log( 'Backup saved as ' . $pos['file'] );
			$this->next_stage();
		}
	}

	private function stage_import_file( $budget ) {
		$pos     = $this->s['pos'] + array( 'offset' => 0, 'path' => null, 'created' => array() );
		$started = microtime( true );

		if ( null === $pos['path'] ) {
			$path = Storage::file( 'imports', $this->s['import_file'] );
			if ( '.gz' === substr( $path, -3 ) ) {
				@set_time_limit( 0 ); // phpcs:ignore
				$path                = SqlFile::gunzip( $path );
				$this->s['bytes_all'] = (int) filesize( $path );
				$this->s['stages'][ $this->s['stage'] ]['total'] = $this->s['bytes_all'];
				$this->log( 'File decompressed.' );
			}
			$header = SqlFile::read_header( $path );
			$prefix = isset( $header['prefix'] ) ? $header['prefix'] : SqlFile::detect_prefix( $path );
			$this->s['source_prefix'] = null === $prefix ? $this->s['local']['prefix'] : $prefix;
			$this->s['import_header'] = $header;
			$pos['path']              = basename( $path );
			$this->log( sprintf( 'Importing with source table prefix "%s".', $this->s['source_prefix'] ) );
		}

		$path = Storage::file( 'imports', $pos['path'] );
		$map  = function ( $name ) {
			return Db::TEMP_PREFIX . $this->dest_table_name( $name );
		};

		$done = false;
		while ( microtime( true ) - $started < $budget ) {
			$read       = SqlFile::read_statements( $path, $pos['offset'] );
			$statements = array();
			foreach ( $read['statements'] as $sql ) {
				$table     = null;
				$rewritten = SqlFile::rewrite_statement( $sql, $map, $table );
				if ( null === $rewritten ) {
					continue;
				}
				if ( preg_match( '/^CREATE TABLE/i', $rewritten ) ) {
					$final = $this->dest_table_name( $table );
					if ( ! in_array( $final, $pos['created'], true ) ) {
						$pos['created'][] = $final;
					}
					$statements[] = 'DROP TABLE IF EXISTS ' . Db::ident( Db::TEMP_PREFIX . $final );
				}
				$statements[] = $rewritten;
			}
			if ( $statements ) {
				( new LocalSite() )->call( 'import_chunk', array( 'statements' => $statements ) );
			}
			$this->stat( $read['offset'] - $pos['offset'] );
			$this->s['bytes_done'] = $read['offset'];
			$pos['offset']         = $read['offset'];
			$this->s['pos']        = $pos;
			if ( $read['done'] ) {
				$done = true;
				break;
			}
		}

		if ( $done ) {
			if ( empty( $pos['created'] ) ) {
				throw new \RuntimeException( __( 'No CREATE TABLE statement was found in the file.', 'ez-migrate' ) );
			}
			$this->s['imported_tables'] = $pos['created'];
			$this->log( sprintf( '%d tables imported.', count( $pos['created'] ) ) );
			$this->next_stage();
		}
	}

	private function stage_replace( $budget ) {
		$tables = isset( $this->s['imported_tables'] ) ? $this->s['imported_tables'] : array();
		$pos    = $this->s['pos'] + array( 'table' => 0, 'offset' => 0 );
		if ( empty( $this->s['pairs'] ) ) {
			$this->s['stages'][ $this->s['stage'] ]['note'] = 'nothing';
			$this->next_stage();
			return;
		}
		$started = microtime( true );
		$this->s['stages'][ $this->s['stage'] ]['total'] = count( $tables );
		while ( $pos['table'] < count( $tables ) && microtime( true ) - $started < $budget ) {
			$final = $tables[ $pos['table'] ];
			$skip  = ! empty( $this->s['options']['skip_guid'] ) && $final === $this->s['local']['prefix'] . 'posts' ? array( 'guid' ) : array();
			$res   = InPlaceReplacer::run( Db::TEMP_PREFIX . $final, $this->s['pairs'], $pos['offset'], min( 5.0, $budget ), $skip );
			if ( $res['skipped'] ) {
				$this->log( sprintf( 'Find & replace skipped for %s (no primary key).', $final ) );
			}
			$pos['offset'] = $res['offset'];
			$pos['label']  = $final;
			if ( $res['done'] ) {
				$pos['table']++;
				$pos['offset'] = 0;
				$this->stat( 1 );
			}
			$this->s['pos'] = $pos;
		}
		if ( $pos['table'] >= count( $tables ) ) {
			$this->log( 'Find & replace done.' );
			$this->next_stage();
		}
	}

	/**
	 * Synchronise one file root: compare both sides, copy what differs, optionally delete extras.
	 */
	private function stage_files( array $f, $budget ) {
		$root    = $f['root'];
		$pos     = $this->s['pos'] + array( 'phase' => 'scan', 'i' => 0, 'offset' => 0 );
		$queue_n = $this->s['id'] . '-' . $root . '.queue.json';
		$source  = $this->site( $this->s['source'] );
		$dest    = $this->site( $this->s['dest'] );
		$started = microtime( true );

		if ( 'scan' === $pos['phase'] ) {
			$src_files  = $source->call( 'files_scan', array( 'root' => $root, 'only' => $f['only'] ) )['files'];
			$dest_files = $dest->call( 'files_scan', array( 'root' => $root, 'only' => $f['only'] ) )['files'];
			$existing   = array();
			foreach ( $dest_files as $file ) {
				$existing[ $file[0] ] = $file;
			}
			$copy  = array();
			$bytes = 0;
			foreach ( $src_files as $file ) {
				$have = isset( $existing[ $file[0] ] ) ? $existing[ $file[0] ] : null;
				if ( ! $have || $have[1] !== $file[1] || $have[2] !== $file[2] ) {
					$copy[] = array( $file[0], $file[1] );
					$bytes += $file[1];
				}
				unset( $existing[ $file[0] ] );
			}
			$delete = ! empty( $this->s['delete_extra'] ) ? array_keys( $existing ) : array();
			Storage::save_json( 'state', $queue_n, array( 'copy' => $copy, 'delete' => $delete ) );
			$this->s['bytes_all'] += $bytes;
			$this->stat( 0, $bytes );
			$this->s['stages'][ $this->s['stage'] ]['files'] = count( $copy );
			$this->log( sprintf( '%s: %d of %d files to copy, %d to delete.', $root, count( $copy ), count( $src_files ), count( $delete ) ) );
			$pos['phase']   = 'copy';
			$pos['label']   = $root;
			$this->s['pos'] = $pos;
			return;
		}

		$queue = Storage::load_json( 'state', $queue_n );
		if ( ! $queue ) {
			throw new \RuntimeException( 'Lost the file transfer queue.' );
		}

		if ( 'copy' === $pos['phase'] ) {
			$limit = 'remote' === $this->s['dest'] && ! empty( $this->s['remote']['max_request_bytes'] ) ? (int) $this->s['remote']['max_request_bytes'] : 8 * MB_IN_BYTES;
			$limit = (int) max( 256 * KB_IN_BYTES, min( 6 * MB_IN_BYTES, $limit / 1.45 ) );

			while ( $pos['i'] < count( $queue['copy'] ) && microtime( true ) - $started < $budget ) {
				// Build a batch of file pieces up to $limit bytes.
				$items  = array();
				$size   = 0;
				$i      = $pos['i'];
				$offset = $pos['offset'];
				while ( $i < count( $queue['copy'] ) && $size < $limit && count( $items ) < 500 ) {
					list( $path, $total ) = $queue['copy'][ $i ];
					$length               = min( $total - $offset, $limit - $size );
					$items[]              = array( 'path' => $path, 'offset' => $offset, 'length' => max( 0, $length ) );
					$size                += max( 0, $length );
					if ( $offset + $length >= $total ) {
						$i++;
						$offset = 0;
					} else {
						$offset += $length;
					}
				}

				$read  = $source->call( 'files_read', array( 'root' => $root, 'items' => $items ) )['items'];
				$write = array();
				foreach ( $read as $piece ) {
					if ( ! empty( $piece['missing'] ) ) {
						$this->log( 'Skipped (no longer exists): ' . $piece['path'] );
						continue;
					}
					$write[] = $piece;
				}
				if ( $write ) {
					$res                     = $dest->call( 'files_write', array( 'root' => $root, 'items' => $write ) );
					$this->s['bytes_done'] += (int) $res['written'];
					$this->s['stats']['files_copied'] += (int) $res['completed'];
					$this->s['stats']['bytes_files']  += (int) $res['written'];
					$this->stat( (int) $res['written'] );
				}

				$pos['i']       = $i;
				$pos['offset']  = $offset;
				$pos['label']   = $root . ': ' . ( isset( $items[0]['path'] ) ? $items[0]['path'] : '' );
				$this->s['pos'] = $pos;
			}
			if ( $pos['i'] >= count( $queue['copy'] ) ) {
				$pos['phase']   = 'delete';
				$pos['i']       = 0;
				$this->s['pos'] = $pos;
			}
			return;
		}

		if ( 'delete' === $pos['phase'] ) {
			while ( $pos['i'] < count( $queue['delete'] ) && microtime( true ) - $started < $budget ) {
				$batch     = array_slice( $queue['delete'], $pos['i'], 200 );
				$del                               = $dest->call( 'files_delete', array( 'root' => $root, 'paths' => $batch ) );
				$this->s['stats']['files_deleted'] += (int) $del['deleted'];
				$pos['i'] += count( $batch );
			}
			$this->s['pos'] = $pos;
			if ( $pos['i'] >= count( $queue['delete'] ) ) {
				@unlink( Storage::file( 'state', $queue_n ) ); // phpcs:ignore
				$this->log( sprintf( '%s: files synchronised.', $root ) );
				$this->next_stage();
			}
		}
	}

	private function stage_finalize() {
		$tables = array();
		if ( 'import' === $this->s['intent'] ) {
			$tables = $this->s['imported_tables'];
		} else {
			foreach ( $this->s['tables'] as $t ) {
				$tables[] = $this->dest_table_name( $t['name'] );
			}
		}
		$this->site( $this->s['dest'] )->call(
			'finalize',
			array(
				'tables'              => $tables,
				'source_prefix'       => $this->s['source_prefix'],
				'keep_active_plugins' => ! empty( $this->s['options']['keep_active_plugins'] ),
				'keep_blog_public'    => ! empty( $this->s['options']['keep_blog_public'] ),
			)
		);
		$this->log( 'Database swapped in.' );
		$this->next_stage();
	}

	private function complete() {
		$this->s['status']   = 'done';
		$this->s['finished'] = time();
		if ( ! empty( $this->s['profile'] ) ) {
			try {
				\EzMigrate\Profiles::touch( $this->s['profile'] );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
				// The options table may have just been replaced; nothing to do.
			}
		}
		$this->s['pos']    = array();
		$this->log( 'Migration complete.' );
		if ( 'export' !== $this->s['intent'] && 'local' === $this->s['dest'] && 'import' === $this->s['intent'] && ! empty( $this->s['import_file'] ) ) {
			foreach ( array( $this->s['import_file'], preg_replace( '/\.gz$/', '', $this->s['import_file'] ) ) as $name ) {
				$path = Storage::file( 'imports', $name );
				if ( is_file( $path ) ) {
					@unlink( $path ); // phpcs:ignore
				}
			}
		}
	}

	private function safe_cleanup() {
		try {
			if ( in_array( $this->s['dest'], array( 'local', 'remote' ), true ) ) {
				$this->site( $this->s['dest'] )->call( 'cleanup' );
			}
		} catch ( \Throwable $e ) {
			$this->log( 'Cleanup failed: ' . $e->getMessage() );
		}
	}

	public function cancel() {
		if ( 'running' === $this->s['status'] ) {
			$this->s['status'] = 'cancelled';
			$this->log( 'Cancelled.' );
			$this->safe_cleanup();
			$this->save();
		}
		return $this->progress();
	}

	/**
	 * Snapshot for the UI / CLI.
	 */
	public function progress() {
		$current = isset( $this->s['stages'][ $this->s['stage'] ] ) ? $this->s['stages'][ $this->s['stage'] ]['type'] : 'done';
		$stages  = array();
		$bytes   = 0;
		foreach ( $this->s['stages'] as $i => $st ) {
			if ( in_array( $st['type'], array( 'tables', 'backup', 'import_file', 'files' ), true ) ) {
				$bytes += (int) $st['total'];
			}
		}
		$weight_sum = 0;
		$weighted   = 0;
		foreach ( $this->s['stages'] as $i => $st ) {
			$is_bytes = in_array( $st['type'], array( 'tables', 'backup', 'import_file', 'files' ), true );
			$frac     = $i < $this->s['stage'] ? 1.0 : ( $st['total'] > 0 ? min( 1.0, $st['done'] / $st['total'] ) : 0.0 );
			if ( $i > $this->s['stage'] ) {
				$frac = 0.0;
			}
			$weight      = $is_bytes ? max( 1, (int) $st['total'] ) : max( 1, (int) ( $bytes * 0.03 ) );
			$weight_sum += $weight;
			$weighted   += $weight * $frac;
			$label       = 'files' === $st['type'] ? $this->s['files'][ $st['index'] ]['root'] : $st['type'];
			$stages[]    = array(
				'type'   => $st['type'],
				'label'  => $label,
				'done'   => (int) min( $st['done'], max( $st['total'], $st['done'] ) ),
				'total'  => (int) $st['total'],
				'unit'   => $is_bytes ? 'bytes' : ( 'replace' === $st['type'] ? 'tables' : 'step' ),
				'files'  => isset( $st['files'] ) ? (int) $st['files'] : null,
				'note'   => isset( $st['note'] ) ? $st['note'] : null,
				'status' => $i < $this->s['stage'] || 'done' === $this->s['status'] ? 'done' : ( $i === $this->s['stage'] ? ( 'running' === $this->s['status'] ? 'running' : $this->s['status'] ) : 'pending' ),
			);
		}
		$pct = 'done' === $this->s['status'] ? 100 : min( 99, (int) floor( 100 * $weighted / max( 1, $weight_sum ) ) );

		$remote = null;
		if ( ! empty( $this->s['remote']['home_url'] ) ) {
			$remote = $this->s['remote']['home_url'];
		}
		return array(
			'id'       => $this->s['id'],
			'intent'   => $this->s['intent'],
			'status'   => $this->s['status'],
			'error'    => $this->s['error'],
			'stage'    => $current,
			'stages'   => $stages,
			'detail'   => isset( $this->s['pos']['label'] ) ? $this->s['pos']['label'] : '',
			'percent'  => $pct,
			'log'      => array_slice( $this->s['log'], -50 ),
			'result'   => $this->s['result'],
			'stats'    => $this->s['stats'],
			'remote'   => $remote,
			'duration' => ( $this->s['finished'] ? $this->s['finished'] : time() ) - $this->s['created'],
		);
	}
}
