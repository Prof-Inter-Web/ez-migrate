<?php
/**
 * WP-CLI commands.
 *
 * @package EzMigrate
 */

namespace EzMigrate\Cli;

use EzMigrate\Migration\Migration;
use EzMigrate\Settings;
use EzMigrate\Storage;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Push, pull, export and import WordPress sites.
 */
class Command {

	/**
	 * Push this site to a remote site.
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : URL of the remote site, as shown in its connection info.
	 *
	 * <key>
	 * : Connection key of the remote site.
	 *
	 * [--find=<values>]
	 * : Extra comma-separated values to find (URLs and paths are replaced automatically).
	 *
	 * [--replace=<values>]
	 * : Comma-separated replacements, matching --find.
	 *
	 * [--tables=<tables>]
	 * : Comma-separated tables to migrate (default: all tables with the site prefix).
	 *
	 * [--skip-database]
	 * : Only transfer files.
	 *
	 * [--media]
	 * : Also transfer the uploads folder.
	 *
	 * [--themes=<themes>]
	 * : "all" or comma-separated theme folders.
	 *
	 * [--plugins=<plugins>]
	 * : "all" or comma-separated plugin folders. EZ Migrate itself is never transferred.
	 *
	 * [--mu-plugins]
	 * : Also transfer must-use plugins.
	 *
	 * [--other-files]
	 * : Also transfer other files and folders of wp-content.
	 *
	 * [--delete-extra]
	 * : Delete destination files that do not exist on the source.
	 *
	 * [--exclude-revisions]
	 * : Leave post revisions out.
	 *
	 * [--exclude-spam]
	 * : Leave spam comments out.
	 *
	 * [--include-transients]
	 * : Also migrate transients (left out by default).
	 *
	 * [--replace-guids]
	 * : Also replace URLs in post GUIDs.
	 *
	 * [--keep-active-plugins]
	 * : Keep the destination's list of active plugins.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp ez-migrate push https://staging.example.com 0123456789abcdef0123456789abcdef01234567 --media --themes=all --plugins=all
	 */
	public function push( $args, $assoc ) {
		$this->remote_migration( 'push', $args, $assoc );
	}

	/**
	 * Pull a remote site into this one.
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : URL of the remote site, as shown in its connection info.
	 *
	 * <key>
	 * : Connection key of the remote site.
	 *
	 * [--find=<values>]
	 * : Extra comma-separated values to find.
	 *
	 * [--replace=<values>]
	 * : Comma-separated replacements, matching --find.
	 *
	 * [--tables=<tables>]
	 * : Comma-separated tables to migrate.
	 *
	 * [--skip-database]
	 * : Only transfer files.
	 *
	 * [--media]
	 * : Also transfer the uploads folder.
	 *
	 * [--themes=<themes>]
	 * : "all" or comma-separated theme folders.
	 *
	 * [--plugins=<plugins>]
	 * : "all" or comma-separated plugin folders.
	 *
	 * [--mu-plugins]
	 * : Also transfer must-use plugins.
	 *
	 * [--other-files]
	 * : Also transfer other files and folders of wp-content.
	 *
	 * [--delete-extra]
	 * : Delete local files that do not exist on the remote site.
	 *
	 * [--backup]
	 * : Save the local tables to a SQL file first.
	 *
	 * [--exclude-revisions]
	 * : Leave post revisions out.
	 *
	 * [--exclude-spam]
	 * : Leave spam comments out.
	 *
	 * [--include-transients]
	 * : Also migrate transients.
	 *
	 * [--replace-guids]
	 * : Also replace URLs in post GUIDs.
	 *
	 * [--keep-active-plugins]
	 * : Keep this site's list of active plugins.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 */
	public function pull( $args, $assoc ) {
		$this->remote_migration( 'pull', $args, $assoc );
	}

	/**
	 * Export the database to a SQL file.
	 *
	 * ## OPTIONS
	 *
	 * [<file>]
	 * : Where to save the file (.sql or .sql.gz). Default: the plugin's exports folder.
	 *
	 * [--find=<values>]
	 * : Comma-separated values to find.
	 *
	 * [--replace=<values>]
	 * : Comma-separated replacements.
	 *
	 * [--tables=<tables>]
	 * : Comma-separated tables.
	 *
	 * [--exclude-revisions]
	 * : Leave post revisions out.
	 *
	 * [--exclude-spam]
	 * : Leave spam comments out.
	 *
	 * [--include-transients]
	 * : Also export transients.
	 *
	 * [--replace-guids]
	 * : Also replace URLs in post GUIDs.
	 */
	public function export( $args, $assoc ) {
		$target = isset( $args[0] ) ? $args[0] : null;
		$config = $this->common_config( 'export', $assoc );

		$config['gzip'] = null === $target || '.gz' === substr( $target, -3 );
		$migration      = $this->run( Migration::create( $config ) );
		$file           = Storage::file( 'exports', $migration['result']['export_file'] );
		if ( $target ) {
			if ( ! rename( $file, $target ) && ! ( copy( $file, $target ) && unlink( $file ) ) ) {
				WP_CLI::error( 'Could not write ' . $target );
			}
			$file = $target;
		}
		WP_CLI::success( 'Exported to ' . $file );
	}

	/**
	 * Import a SQL file, replacing this site's database.
	 *
	 * Files exported by EZ Migrate have their URLs and paths replaced automatically.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : The .sql or .sql.gz file.
	 *
	 * [--find=<values>]
	 * : Comma-separated values to find.
	 *
	 * [--replace=<values>]
	 * : Comma-separated replacements.
	 *
	 * [--backup]
	 * : Save the current tables to a SQL file first.
	 *
	 * [--replace-guids]
	 * : Also replace URLs in post GUIDs.
	 *
	 * [--keep-active-plugins]
	 * : Keep this site's list of active plugins.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 */
	public function import( $args, $assoc ) {
		$source = $args[0];
		if ( ! is_readable( $source ) || ! preg_match( '/\.sql(\.gz)?$/i', $source ) ) {
			WP_CLI::error( 'Give a readable .sql or .sql.gz file.' );
		}
		WP_CLI::confirm( 'This replaces the tables of this site with the content of the file. Continue?', $assoc );
		$name = Storage::random_name( 'import', preg_match( '/\.gz$/i', $source ) ? '.sql.gz' : '.sql' );
		copy( $source, Storage::file( 'imports', $name ) );

		$config                = $this->common_config( 'import', $assoc );
		$config['import_file'] = $name;
		$this->run( Migration::create( $config ) );
		WP_CLI::success( 'Import complete.' );
	}

	/**
	 * Find & replace in this site's database (serialization-safe).
	 *
	 * ## OPTIONS
	 *
	 * --find=<values>
	 * : Comma-separated values to find.
	 *
	 * --replace=<values>
	 * : Comma-separated replacements.
	 *
	 * [--tables=<tables>]
	 * : Comma-separated tables.
	 *
	 * [--replace-guids]
	 * : Also replace in post GUIDs.
	 *
	 * [--backup]
	 * : Save the tables to a SQL file first.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @subcommand find-replace
	 */
	public function find_replace( $args, $assoc ) {
		$config = $this->common_config( 'find_replace', $assoc );
		if ( empty( $config['pairs'] ) ) {
			WP_CLI::error( 'Nothing to replace.' );
		}
		$config['options']['exclude_transients'] = false;
		WP_CLI::confirm( 'Run find & replace on this site\'s database?', $assoc );
		$this->run( Migration::create( $config ) );
		WP_CLI::success( 'Find & replace complete.' );
	}

	/**
	 * Back up this site's database to a SQL file.
	 *
	 * ## OPTIONS
	 *
	 * [--tables=<tables>]
	 * : Comma-separated tables (default: all tables with the site prefix).
	 */
	public function backup( $args, $assoc ) {
		$config         = $this->common_config( 'backup', $assoc );
		$config['pairs'] = array();
		$config['options']['exclude_transients'] = false;
		$p = $this->run( Migration::create( $config ) );
		WP_CLI::success( 'Backup saved: ' . Storage::file( 'backups', $p['result']['backup_file'] ) );
	}

	/**
	 * List saved migration profiles.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 */
	public function profiles( $args, $assoc ) {
		$rows = array();
		foreach ( \EzMigrate\Profiles::all() as $p ) {
			$conn   = isset( $p['config']['connection'] ) ? strtok( (string) $p['config']['connection'], "\n " ) : '';
			$rows[] = array(
				'id'       => $p['id'],
				'name'     => $p['name'],
				'action'   => $p['config']['intent'],
				'remote'   => $conn,
				'last_run' => $p['last_run'] ? gmdate( 'Y-m-d H:i', $p['last_run'] ) : '',
			);
		}
		\WP_CLI\Utils\format_items( $assoc['format'], $rows, array( 'id', 'name', 'action', 'remote', 'last_run' ) );
	}

	/**
	 * Run a saved migration profile.
	 *
	 * ## OPTIONS
	 *
	 * <profile>
	 * : Profile id or name.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp ez-migrate profile "Pull de la prod" --yes
	 */
	public function profile( $args, $assoc ) {
		$profile = \EzMigrate\Profiles::find( $args[0] );
		if ( ! $profile ) {
			WP_CLI::error( 'No profile named ' . $args[0] . '. See: wp ez-migrate profiles' );
		}
		$config            = $profile['config'];
		$config['profile'] = $profile['id'];
		if ( in_array( $config['intent'], array( 'push', 'pull', 'find_replace' ), true ) ) {
			WP_CLI::confirm( sprintf( 'Run "%s" (%s)? This overwrites data.', $profile['name'], $config['intent'] ), $assoc );
		}
		try {
			$migration = Migration::create( $config );
		} catch ( \Throwable $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$p = $this->run( $migration );
		if ( ! empty( $p['result']['export_file'] ) ) {
			WP_CLI::log( 'Export: ' . Storage::file( 'exports', $p['result']['export_file'] ) );
		}
		WP_CLI::success( sprintf( 'Profile "%s" complete.', $profile['name'] ) );
	}

	/**
	 * Show or change settings.
	 *
	 * ## OPTIONS
	 *
	 * [--allow-pull=<on|off>]
	 * : Let other sites pull (download) this site.
	 *
	 * [--allow-push=<on|off>]
	 * : Let other sites push (overwrite) this site.
	 *
	 * [--verify-ssl=<on|off>]
	 * : Check SSL certificates of remote sites.
	 *
	 * [--regenerate-key]
	 * : Create a new connection key (other sites must be given the new one).
	 */
	public function settings( $args, $assoc ) {
		$changes = array();
		foreach ( array( 'allow-pull', 'allow-push', 'verify-ssl' ) as $flag ) {
			if ( isset( $assoc[ $flag ] ) ) {
				$changes[ str_replace( '-', '_', $flag ) ] = in_array( strtolower( $assoc[ $flag ] ), array( 'on', '1', 'yes', 'true' ), true );
			}
		}
		if ( $changes ) {
			Settings::update( $changes );
		}
		if ( ! empty( $assoc['regenerate-key'] ) ) {
			Settings::regenerate_key();
		}
		$s = Settings::get();
		WP_CLI::line( 'Allow pull:  ' . ( $s['allow_pull'] ? 'on' : 'off' ) );
		WP_CLI::line( 'Allow push:  ' . ( $s['allow_push'] ? 'on' : 'off' ) );
		WP_CLI::line( 'Verify SSL:  ' . ( $s['verify_ssl'] ? 'on' : 'off' ) );
		WP_CLI::line( '' );
		WP_CLI::line( 'Connection info:' );
		WP_CLI::line( Settings::connection_info() );
	}

	/* ------------------------------------------------------------------ */

	private function remote_migration( $intent, $args, $assoc ) {
		$config               = $this->common_config( $intent, $assoc );
		$config['connection'] = $args[0] . "\n" . $args[1];
		$config['database']   = empty( $assoc['skip-database'] );

		$files = array(
			'uploads'   => ! empty( $assoc['media'] ),
			'themes'    => $this->list_or_all( isset( $assoc['themes'] ) ? $assoc['themes'] : null ),
			'plugins'   => $this->list_or_all( isset( $assoc['plugins'] ) ? $assoc['plugins'] : null ),
			'muplugins' => ! empty( $assoc['mu-plugins'] ),
			'others'    => ! empty( $assoc['other-files'] ),
		);
		$config['files']        = $files;
		$config['delete_extra'] = ! empty( $assoc['delete-extra'] );

		$where = 'push' === $intent ? 'the REMOTE site ' . $args[0] : 'THIS site';
		WP_CLI::confirm( sprintf( 'This will overwrite %s. Continue?', $where ), $assoc );

		try {
			$migration = Migration::create( $config );
		} catch ( \Throwable $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$this->run( $migration );
		WP_CLI::success( ucfirst( $intent ) . ' complete.' );
	}

	private function list_or_all( $value ) {
		if ( null === $value || '' === $value || false === $value ) {
			return false;
		}
		if ( true === $value || 'all' === $value ) {
			return true;
		}
		return array_filter( array_map( 'trim', explode( ',', $value ) ) );
	}

	private function common_config( $intent, $assoc ) {
		$pairs = array();
		if ( isset( $assoc['find'] ) ) {
			$find    = str_getcsv( $assoc['find'] );
			$replace = isset( $assoc['replace'] ) ? str_getcsv( $assoc['replace'] ) : array();
			if ( count( $find ) !== count( $replace ) ) {
				WP_CLI::error( '--find and --replace must have the same number of values.' );
			}
			foreach ( $find as $i => $f ) {
				$pairs[] = array( 'find' => $f, 'replace' => $replace[ $i ] );
			}
		}
		return array(
			'intent'  => $intent,
			'pairs'   => $pairs,
			'tables'  => isset( $assoc['tables'] ) ? array_filter( array_map( 'trim', explode( ',', $assoc['tables'] ) ) ) : null,
			'backup'  => ! empty( $assoc['backup'] ),
			'options' => array(
				'skip_guid'           => empty( $assoc['replace-guids'] ),
				'exclude_transients'  => empty( $assoc['include-transients'] ),
				'exclude_revisions'   => ! empty( $assoc['exclude-revisions'] ),
				'exclude_spam'        => ! empty( $assoc['exclude-spam'] ),
				'keep_active_plugins' => ! empty( $assoc['keep-active-plugins'] ),
			),
		);
	}

	/**
	 * @param Migration|array $migration
	 */
	private function run( $migration ) {
		if ( ! $migration instanceof Migration ) {
			WP_CLI::error( 'Could not start the migration.' );
		}
		$bar  = \WP_CLI\Utils\make_progress_bar( 'Migrating', 100 );
		$seen = 0;
		$last = 0;
		do {
			$p = $migration->step( 30.0 );
			foreach ( array_slice( $p['log'], $seen ) as $line ) {
				WP_CLI::debug( $line[1], 'ezm' );
			}
			$seen = count( $p['log'] );
			$bar->tick( max( 0, $p['percent'] - $last ) );
			$last = max( $last, $p['percent'] );
		} while ( 'running' === $p['status'] );
		$bar->finish();

		if ( 'done' !== $p['status'] ) {
			WP_CLI::error( $p['error'] ? $p['error'] : 'Migration stopped.' );
		}
		if ( ! empty( $p['result']['backup_file'] ) ) {
			WP_CLI::log( 'Backup: ' . Storage::file( 'backups', $p['result']['backup_file'] ) );
		}
		return $p;
	}
}
