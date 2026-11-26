<?php
/**
 * Tools → EZ Migrate admin screen and its AJAX handlers.
 *
 * @package EzMigrate
 */

namespace EzMigrate\Admin;

use EzMigrate\Db\SqlFile;
use EzMigrate\Files\Files;
use EzMigrate\Migration\Migration;
use EzMigrate\Operations;
use EzMigrate\Remote\RemoteSite;
use EzMigrate\Settings;
use EzMigrate\Storage;

defined( 'ABSPATH' ) || exit;

class AdminPage {

	const SLUG  = 'ez-migrate';
	const NONCE = 'ez_migrate_admin';

	const AJAX = array( 'connect', 'start', 'step', 'cancel', 'upload', 'save_settings', 'regenerate_key', 'list_files', 'delete_file' );

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_ez_migrate_download', array( __CLASS__, 'download' ) );
		foreach ( self::AJAX as $action ) {
			add_action( 'wp_ajax_ez_migrate_' . $action, array( __CLASS__, 'ajax' ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( EZ_MIGRATE_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Migrate', 'ez-migrate' ) . '</a>' );
		return $links;
	}

	public static function menu() {
		$hook = add_management_page( 'EZ Migrate', 'EZ Migrate', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
		add_action( 'admin_print_scripts-' . $hook, array( __CLASS__, 'assets' ) );
	}

	public static function assets() {
		$url = plugins_url( 'assets/', EZ_MIGRATE_FILE );
		wp_enqueue_style( 'ez-migrate', $url . 'admin.css', array(), EZ_MIGRATE_VERSION );
		wp_enqueue_script( 'ez-migrate', $url . 'admin.js', array(), EZ_MIGRATE_VERSION, true );

		global $wpdb;
		$tables = array();
		foreach ( \EzMigrate\Db\Db::list_tables() as $t ) {
			$tables[] = $t;
		}
		wp_localize_script(
			'ez-migrate',
			'EzMigrate',
			array(
				'ajax'      => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( self::NONCE ),
				'download'  => admin_url( 'admin-post.php?action=ez_migrate_download&_wpnonce=' . wp_create_nonce( 'ez_migrate_download' ) ),
				'multisite' => is_multisite(),
				'local'     => array(
					'home_url' => untrailingslashit( home_url() ),
					'site_url' => untrailingslashit( site_url() ),
					'path'     => untrailingslashit( wp_normalize_path( ABSPATH ) ),
					'prefix'   => $wpdb->prefix,
					'tables'   => $tables,
					'roots'    => array(
						'themes'    => Files::top_level( 'themes' ),
						'plugins'   => Files::top_level( 'plugins' ),
						'muplugins' => Files::top_level( 'muplugins' ),
					),
				),
				'uploadMax' => (int) min( wp_max_upload_size(), 2 * MB_IN_BYTES ),
			)
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = Settings::get();
		?>
		<div class="wrap ezm-wrap">
			<h1>EZ Migrate</h1>

			<?php if ( is_multisite() ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'Multisite networks are not supported yet.', 'ez-migrate' ); ?></p></div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper ezm-tabs">
				<a href="#migrate" class="nav-tab nav-tab-active" data-tab="migrate"><?php esc_html_e( 'Migrate', 'ez-migrate' ); ?></a>
				<a href="#settings" class="nav-tab" data-tab="settings"><?php esc_html_e( 'Settings', 'ez-migrate' ); ?></a>
				<a href="#files" class="nav-tab" data-tab="files"><?php esc_html_e( 'Exports & backups', 'ez-migrate' ); ?></a>
			</nav>

			<section class="ezm-tab" id="ezm-tab-migrate">
				<form id="ezm-form" autocomplete="off">
					<div class="ezm-card">
						<h2><?php esc_html_e( 'What do you want to do?', 'ez-migrate' ); ?></h2>
						<div class="ezm-intents">
							<?php
							$intents = array(
								'push'         => array( __( 'Push', 'ez-migrate' ), __( 'Replace a remote site with this one', 'ez-migrate' ) ),
								'pull'         => array( __( 'Pull', 'ez-migrate' ), __( 'Replace this site with a remote one', 'ez-migrate' ) ),
								'export'       => array( __( 'Export', 'ez-migrate' ), __( 'Download the database as a SQL file', 'ez-migrate' ) ),
								'import'       => array( __( 'Import', 'ez-migrate' ), __( 'Load a SQL file into this site', 'ez-migrate' ) ),
								'find_replace' => array( __( 'Find & Replace', 'ez-migrate' ), __( 'Change values in this database', 'ez-migrate' ) ),
							);
							foreach ( $intents as $value => $label ) :
								?>
								<label class="ezm-intent">
									<input type="radio" name="intent" value="<?php echo esc_attr( $value ); ?>" <?php checked( 'push', $value ); ?>>
									<strong><?php echo esc_html( $label[0] ); ?></strong>
									<span><?php echo esc_html( $label[1] ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>

						<div class="ezm-when" data-intents="push pull">
							<label for="ezm-connection"><strong><?php esc_html_e( 'Connection info of the remote site', 'ez-migrate' ); ?></strong></label>
							<p class="description"><?php esc_html_e( 'Copy it from Tools → EZ Migrate → Settings on the other site.', 'ez-migrate' ); ?></p>
							<textarea id="ezm-connection" rows="2" class="large-text code" spellcheck="false"></textarea>
							<p><button type="button" class="button" id="ezm-connect"><?php esc_html_e( 'Connect', 'ez-migrate' ); ?></button> <span id="ezm-connect-status" class="ezm-status"></span></p>
						</div>

						<div class="ezm-when" data-intents="import">
							<label for="ezm-import-file"><strong><?php esc_html_e( 'SQL file (.sql or .sql.gz)', 'ez-migrate' ); ?></strong></label>
							<p><input type="file" id="ezm-import-file" accept=".sql,.gz"> <span id="ezm-upload-status" class="ezm-status"></span></p>
						</div>
					</div>

					<div class="ezm-card ezm-needs-ready">
						<h2><?php esc_html_e( 'Find & replace', 'ez-migrate' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Applied to every value, including serialized and JSON data. URLs and paths of the two sites are filled in for you.', 'ez-migrate' ); ?></p>
						<table class="widefat ezm-pairs">
							<thead><tr><th><?php esc_html_e( 'Find', 'ez-migrate' ); ?></th><th><?php esc_html_e( 'Replace with', 'ez-migrate' ); ?></th><th><?php esc_html_e( 'Regex', 'ez-migrate' ); ?></th><th></th></tr></thead>
							<tbody id="ezm-pairs"></tbody>
						</table>
						<p><button type="button" class="button" id="ezm-add-pair"><?php esc_html_e( 'Add a row', 'ez-migrate' ); ?></button></p>
					</div>

					<div class="ezm-card ezm-needs-ready ezm-when" data-intents="push pull export find_replace">
						<h2><?php esc_html_e( 'Database', 'ez-migrate' ); ?></h2>
						<p class="ezm-when" data-intents="push pull"><label><input type="checkbox" id="ezm-database" checked> <?php esc_html_e( 'Migrate the database', 'ez-migrate' ); ?></label></p>
						<div id="ezm-db-options">
							<p>
								<label><input type="radio" name="tables_mode" value="prefix" checked> <span id="ezm-prefix-label"><?php esc_html_e( 'All tables with the site prefix', 'ez-migrate' ); ?></span></label><br>
								<label><input type="radio" name="tables_mode" value="pick"> <?php esc_html_e( 'Only these tables:', 'ez-migrate' ); ?></label>
							</p>
							<select id="ezm-tables" multiple size="8" class="ezm-multi" disabled></select>
							<fieldset class="ezm-options">
								<label><input type="checkbox" name="exclude_transients" checked> <?php esc_html_e( 'Leave transients out', 'ez-migrate' ); ?></label>
								<label><input type="checkbox" name="exclude_revisions"> <?php esc_html_e( 'Leave post revisions out', 'ez-migrate' ); ?></label>
								<label><input type="checkbox" name="exclude_spam"> <?php esc_html_e( 'Leave spam comments out', 'ez-migrate' ); ?></label>
								<label><input type="checkbox" name="replace_guids"> <?php esc_html_e( 'Replace in post GUIDs', 'ez-migrate' ); ?></label>
								<label class="ezm-when" data-intents="push pull"><input type="checkbox" name="keep_active_plugins"> <?php esc_html_e( 'Keep the destination\'s active plugins', 'ez-migrate' ); ?></label>
								<label class="ezm-when" data-intents="push pull"><input type="checkbox" name="keep_blog_public"> <?php esc_html_e( 'Keep the destination\'s search engine visibility', 'ez-migrate' ); ?></label>
								<label class="ezm-when" data-intents="export"><input type="checkbox" name="gzip" checked> <?php esc_html_e( 'Compress the file (gzip)', 'ez-migrate' ); ?></label>
							</fieldset>
						</div>
					</div>

					<div class="ezm-card ezm-needs-ready ezm-when" data-intents="push pull">
						<h2><?php esc_html_e( 'Files', 'ez-migrate' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Only new or changed files are copied.', 'ez-migrate' ); ?></p>
						<fieldset class="ezm-options">
							<label><input type="checkbox" name="files_uploads"> <?php esc_html_e( 'Media library (uploads)', 'ez-migrate' ); ?></label>
						</fieldset>
						<?php foreach ( array( 'themes' => __( 'Themes', 'ez-migrate' ), 'plugins' => __( 'Plugins', 'ez-migrate' ) ) as $root => $label ) : ?>
							<div class="ezm-files-pick">
								<strong><?php echo esc_html( $label ); ?></strong>
								<label><input type="radio" name="files_<?php echo esc_attr( $root ); ?>" value="none" checked> <?php esc_html_e( 'None', 'ez-migrate' ); ?></label>
								<label><input type="radio" name="files_<?php echo esc_attr( $root ); ?>" value="all"> <?php esc_html_e( 'All', 'ez-migrate' ); ?></label>
								<label><input type="radio" name="files_<?php echo esc_attr( $root ); ?>" value="pick"> <?php esc_html_e( 'Choose:', 'ez-migrate' ); ?></label>
								<select id="ezm-<?php echo esc_attr( $root ); ?>" multiple size="6" class="ezm-multi" disabled></select>
							</div>
						<?php endforeach; ?>
						<fieldset class="ezm-options">
							<label><input type="checkbox" name="files_muplugins"> <?php esc_html_e( 'Must-use plugins', 'ez-migrate' ); ?></label>
							<label><input type="checkbox" name="files_others"> <?php esc_html_e( 'Other files in wp-content', 'ez-migrate' ); ?></label>
							<label><input type="checkbox" name="delete_extra"> <?php esc_html_e( 'Delete destination files that the source does not have', 'ez-migrate' ); ?></label>
						</fieldset>
						<p class="description"><?php esc_html_e( 'EZ Migrate never copies or deletes itself.', 'ez-migrate' ); ?></p>
					</div>

					<div class="ezm-card ezm-needs-ready">
						<p class="ezm-when" data-intents="pull import find_replace"><label><input type="checkbox" name="backup" checked> <?php esc_html_e( 'Back up this site\'s tables before replacing them', 'ez-migrate' ); ?></label></p>
						<div id="ezm-confirm" hidden>
							<p class="ezm-warning" id="ezm-confirm-text"></p>
							<button type="button" class="button button-primary" id="ezm-confirm-yes"><?php esc_html_e( 'Yes, start', 'ez-migrate' ); ?></button>
							<button type="button" class="button" id="ezm-confirm-no"><?php esc_html_e( 'Back', 'ez-migrate' ); ?></button>
						</div>
						<p id="ezm-start-wrap"><button type="submit" class="button button-primary button-hero" id="ezm-start"><?php esc_html_e( 'Start', 'ez-migrate' ); ?></button></p>
					</div>
				</form>

				<div class="ezm-card" id="ezm-progress" hidden>
					<h2 id="ezm-progress-title"></h2>
					<div class="ezm-bar"><div id="ezm-bar-fill"></div></div>
					<p id="ezm-progress-detail" class="ezm-status"></p>
					<div id="ezm-result"></div>
					<details open><summary><?php esc_html_e( 'Log', 'ez-migrate' ); ?></summary><pre id="ezm-log"></pre></details>
					<p>
						<button type="button" class="button" id="ezm-cancel"><?php esc_html_e( 'Cancel', 'ez-migrate' ); ?></button>
						<button type="button" class="button" id="ezm-new" hidden><?php esc_html_e( 'New migration', 'ez-migrate' ); ?></button>
					</p>
				</div>
			</section>

			<section class="ezm-tab" id="ezm-tab-settings" hidden>
				<div class="ezm-card">
					<h2><?php esc_html_e( 'Connection info', 'ez-migrate' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Paste this into the other site to connect. Anyone with this key can do what is allowed below, so keep it secret.', 'ez-migrate' ); ?></p>
					<textarea id="ezm-own-connection" rows="2" class="large-text code" readonly><?php echo esc_textarea( Settings::connection_info() ); ?></textarea>
					<p>
						<button type="button" class="button" id="ezm-copy"><?php esc_html_e( 'Copy', 'ez-migrate' ); ?></button>
						<button type="button" class="button" id="ezm-regenerate"><?php esc_html_e( 'Generate a new key', 'ez-migrate' ); ?></button>
					</p>
				</div>
				<div class="ezm-card">
					<h2><?php esc_html_e( 'Permissions', 'ez-migrate' ); ?></h2>
					<fieldset class="ezm-options">
						<label><input type="checkbox" id="ezm-allow-pull" <?php checked( $s['allow_pull'] ); ?>> <?php esc_html_e( 'Allow pull: let other sites download this site\'s database and files', 'ez-migrate' ); ?></label>
						<label><input type="checkbox" id="ezm-allow-push" <?php checked( $s['allow_push'] ); ?>> <?php esc_html_e( 'Allow push: let other sites overwrite this site\'s database and files', 'ez-migrate' ); ?></label>
						<label><input type="checkbox" id="ezm-verify-ssl" <?php checked( $s['verify_ssl'] ); ?>> <?php esc_html_e( 'Verify SSL certificates of remote sites', 'ez-migrate' ); ?></label>
					</fieldset>
					<p><button type="button" class="button button-primary" id="ezm-save-settings"><?php esc_html_e( 'Save', 'ez-migrate' ); ?></button> <span id="ezm-settings-status" class="ezm-status"></span></p>
				</div>
			</section>

			<section class="ezm-tab" id="ezm-tab-files" hidden>
				<div class="ezm-card">
					<h2><?php esc_html_e( 'Exports & backups', 'ez-migrate' ); ?></h2>
					<div id="ezm-file-list"></div>
				</div>
			</section>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	public static function ajax() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session expired. Reload the page.', 'ez-migrate' ) ), 403 );
		}
		$action = substr( current_action(), strlen( 'wp_ajax_ez_migrate_' ) );
		@set_time_limit( 120 ); // phpcs:ignore
		try {
			$method = 'ajax_' . $action;
			wp_send_json_success( self::$method( wp_unslash( $_POST ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		} catch ( \Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	private static function ajax_connect( array $post ) {
		$conn   = Settings::parse_connection_info( isset( $post['connection'] ) ? $post['connection'] : '' );
		$remote = new RemoteSite( $conn['url'], $conn['key'], Settings::get()['verify_ssl'] );
		$info   = $remote->call( 'info' );
		$local  = Operations::dispatch( 'info', array(), false );
		$intent = isset( $post['intent'] ) && 'pull' === $post['intent'] ? 'pull' : 'push';
		$source = 'pull' === $intent ? $info : $local;
		$dest   = 'pull' === $intent ? $local : $info;

		return array(
			'remote' => array(
				'home_url'   => $info['home_url'],
				'wp_version' => $info['wp_version'],
				'prefix'     => $info['prefix'],
				'allow_pull' => $info['allow_pull'],
				'allow_push' => $info['allow_push'],
				'multisite'  => $info['multisite'],
			),
			'source' => array(
				'prefix' => $source['prefix'],
				'tables' => $source['tables'],
				'roots'  => $source['roots'],
			),
			'pairs'  => Migration::auto_pairs( $source, $dest ),
		);
	}

	private static function ajax_start( array $post ) {
		$config = json_decode( isset( $post['config'] ) ? (string) $post['config'] : '', true );
		if ( ! is_array( $config ) ) {
			throw new \InvalidArgumentException( 'Invalid request.' );
		}
		$config['auto_pairs'] = false; // The screen already shows (and lets users edit) the automatic pairs.
		return Migration::create( $config )->progress();
	}

	private static function ajax_step( array $post ) {
		return Migration::load( isset( $post['id'] ) ? $post['id'] : '' )->step( 8.0 );
	}

	private static function ajax_cancel( array $post ) {
		return Migration::load( isset( $post['id'] ) ? $post['id'] : '' )->cancel();
	}

	/**
	 * Chunked upload of an import file.
	 */
	private static function ajax_upload( array $post ) {
		$original = isset( $post['filename'] ) ? (string) $post['filename'] : '';
		if ( ! preg_match( '/\.sql(\.gz)?$/i', $original ) ) {
			throw new \InvalidArgumentException( __( 'Only .sql and .sql.gz files can be imported.', 'ez-migrate' ) );
		}
		if ( empty( $_FILES['chunk']['tmp_name'] ) || ! is_uploaded_file( $_FILES['chunk']['tmp_name'] ) ) { // phpcs:ignore
			throw new \RuntimeException( __( 'The upload failed.', 'ez-migrate' ) );
		}
		$name = isset( $post['upload'] ) ? basename( (string) $post['upload'] ) : '';
		if ( '' === $name ) {
			$name = Storage::random_name( 'import', preg_match( '/\.gz$/i', $original ) ? '.sql.gz' : '.sql' );
		} elseif ( ! preg_match( '/^import-[\w-]+\.sql(\.gz)?$/', $name ) ) {
			throw new \InvalidArgumentException( 'Invalid upload.' );
		}
		$path = Storage::file( 'imports', $name );
		$data = file_get_contents( $_FILES['chunk']['tmp_name'] ); // phpcs:ignore
		if ( false === $data || false === file_put_contents( $path, $data, FILE_APPEND ) ) {
			throw new \RuntimeException( __( 'Cannot save the uploaded file.', 'ez-migrate' ) );
		}

		$result = array( 'upload' => $name );
		if ( ! empty( $post['last'] ) ) {
			$header          = SqlFile::read_header( $path );
			$result['pairs'] = array();
			if ( isset( $header['home_url'], $header['site_url'], $header['path'] ) ) {
				$local           = Operations::dispatch( 'info', array(), false );
				$result['pairs'] = Migration::auto_pairs( $header, $local );
			}
			$result['header'] = $header;
		}
		return $result;
	}

	private static function ajax_save_settings( array $post ) {
		Settings::update(
			array(
				'allow_pull' => ! empty( $post['allow_pull'] ) && 'false' !== $post['allow_pull'],
				'allow_push' => ! empty( $post['allow_push'] ) && 'false' !== $post['allow_push'],
				'verify_ssl' => ! empty( $post['verify_ssl'] ) && 'false' !== $post['verify_ssl'],
			)
		);
		return array( 'saved' => true );
	}

	private static function ajax_regenerate_key() {
		Settings::regenerate_key();
		return array( 'connection' => Settings::connection_info() );
	}

	private static function ajax_list_files() {
		return array(
			'exports' => Storage::list_files( 'exports' ),
			'backups' => Storage::list_files( 'backups' ),
		);
	}

	private static function ajax_delete_file( array $post ) {
		$type = isset( $post['type'] ) && 'backups' === $post['type'] ? 'backups' : 'exports';
		$path = Storage::file( $type, isset( $post['name'] ) ? $post['name'] : '' );
		if ( ! preg_match( '/\.sql(\.gz)?$/', $path ) || ! is_file( $path ) ) {
			throw new \RuntimeException( __( 'File not found.', 'ez-migrate' ) );
		}
		unlink( $path );
		return self::ajax_list_files();
	}

	public static function download() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'ez_migrate_download' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'ez-migrate' ), 403 );
		}
		$type = isset( $_GET['type'] ) && 'backups' === $_GET['type'] ? 'backups' : 'exports';
		try {
			// Storage::file() only accepts plain file names.
			$path = Storage::file( $type, isset( $_GET['name'] ) ? (string) wp_unslash( $_GET['name'] ) : '' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ), 400 );
		}
		if ( ! preg_match( '/\.sql(\.gz)?$/', $path ) || ! is_file( $path ) ) {
			wp_die( esc_html__( 'File not found.', 'ez-migrate' ), 404 );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . basename( $path ) . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore
		exit;
	}
}
