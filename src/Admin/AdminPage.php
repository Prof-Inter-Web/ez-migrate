<?php
/**
 * Tools → Relay Migrate admin screen and its AJAX handlers.
 *
 * @package RelayMigrate
 */

namespace RelayMigrate\Admin;

use RelayMigrate\Db\SqlFile;
use RelayMigrate\Files\Files;
use RelayMigrate\Migration\Migration;
use RelayMigrate\Operations;
use RelayMigrate\Remote\RemoteSite;
use RelayMigrate\Settings;
use RelayMigrate\Storage;

defined( 'ABSPATH' ) || exit;

class AdminPage {

	const SLUG  = 'relay-migrate';
	const NONCE = 'relay_migrate_admin';

	const AJAX = array( 'connect', 'start', 'step', 'cancel', 'upload', 'save_settings', 'regenerate_key', 'list_files', 'delete_file' );

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_relay_migrate_download', array( __CLASS__, 'download' ) );
		foreach ( self::AJAX as $action ) {
			add_action( 'wp_ajax_relay_migrate_' . $action, array( __CLASS__, 'ajax' ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( RELAY_MIGRATE_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Migrate', 'relay-migrate' ) . '</a>' );
		return $links;
	}

	public static function menu() {
		$hook = add_management_page( 'Relay Migrate', 'Relay Migrate', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
		add_action( 'admin_print_scripts-' . $hook, array( __CLASS__, 'assets' ) );
	}

	public static function assets() {
		$url = plugins_url( 'assets/', RELAY_MIGRATE_FILE );
		wp_enqueue_style( 'relay-migrate', $url . 'admin.css', array(), RELAY_MIGRATE_VERSION );
		wp_enqueue_script( 'relay-migrate', $url . 'admin.js', array(), RELAY_MIGRATE_VERSION, true );

		global $wpdb;
		$tables = array();
		foreach ( \RelayMigrate\Db\Db::list_tables() as $t ) {
			$tables[] = $t;
		}
		wp_localize_script(
			'relay-migrate',
			'RelayMigrate',
			array(
				'ajax'      => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( self::NONCE ),
				'download'  => admin_url( 'admin-post.php?action=relay_migrate_download&_wpnonce=' . wp_create_nonce( 'relay_migrate_download' ) ),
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
		<div class="wrap relay-wrap">
			<h1>Relay Migrate</h1>

			<?php if ( is_multisite() ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'Multisite networks are not supported yet.', 'relay-migrate' ); ?></p></div>
			<?php endif; ?>

			<nav class="nav-tab-wrapper relay-tabs">
				<a href="#migrate" class="nav-tab nav-tab-active" data-tab="migrate"><?php esc_html_e( 'Migrate', 'relay-migrate' ); ?></a>
				<a href="#settings" class="nav-tab" data-tab="settings"><?php esc_html_e( 'Settings', 'relay-migrate' ); ?></a>
				<a href="#files" class="nav-tab" data-tab="files"><?php esc_html_e( 'Exports & backups', 'relay-migrate' ); ?></a>
			</nav>

			<section class="relay-tab" id="relay-tab-migrate">
				<form id="relay-form" autocomplete="off">
					<div class="relay-card">
						<h2><?php esc_html_e( 'What do you want to do?', 'relay-migrate' ); ?></h2>
						<div class="relay-intents">
							<?php
							$intents = array(
								'push'         => array( __( 'Push', 'relay-migrate' ), __( 'Replace a remote site with this one', 'relay-migrate' ) ),
								'pull'         => array( __( 'Pull', 'relay-migrate' ), __( 'Replace this site with a remote one', 'relay-migrate' ) ),
								'export'       => array( __( 'Export', 'relay-migrate' ), __( 'Download the database as a SQL file', 'relay-migrate' ) ),
								'import'       => array( __( 'Import', 'relay-migrate' ), __( 'Load a SQL file into this site', 'relay-migrate' ) ),
								'find_replace' => array( __( 'Find & Replace', 'relay-migrate' ), __( 'Change values in this database', 'relay-migrate' ) ),
							);
							foreach ( $intents as $value => $label ) :
								?>
								<label class="relay-intent">
									<input type="radio" name="intent" value="<?php echo esc_attr( $value ); ?>" <?php checked( 'push', $value ); ?>>
									<strong><?php echo esc_html( $label[0] ); ?></strong>
									<span><?php echo esc_html( $label[1] ); ?></span>
								</label>
							<?php endforeach; ?>
						</div>

						<div class="relay-when" data-intents="push pull">
							<label for="relay-connection"><strong><?php esc_html_e( 'Connection info of the remote site', 'relay-migrate' ); ?></strong></label>
							<p class="description"><?php esc_html_e( 'Copy it from Tools → Relay Migrate → Settings on the other site.', 'relay-migrate' ); ?></p>
							<textarea id="relay-connection" rows="2" class="large-text code" spellcheck="false"></textarea>
							<p><button type="button" class="button" id="relay-connect"><?php esc_html_e( 'Connect', 'relay-migrate' ); ?></button> <span id="relay-connect-status" class="relay-status"></span></p>
						</div>

						<div class="relay-when" data-intents="import">
							<label for="relay-import-file"><strong><?php esc_html_e( 'SQL file (.sql or .sql.gz)', 'relay-migrate' ); ?></strong></label>
							<p><input type="file" id="relay-import-file" accept=".sql,.gz"> <span id="relay-upload-status" class="relay-status"></span></p>
						</div>
					</div>

					<div class="relay-card relay-needs-ready">
						<h2><?php esc_html_e( 'Find & replace', 'relay-migrate' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Applied to every value, including serialized and JSON data. URLs and paths of the two sites are filled in for you.', 'relay-migrate' ); ?></p>
						<table class="widefat relay-pairs">
							<thead><tr><th><?php esc_html_e( 'Find', 'relay-migrate' ); ?></th><th><?php esc_html_e( 'Replace with', 'relay-migrate' ); ?></th><th><?php esc_html_e( 'Regex', 'relay-migrate' ); ?></th><th></th></tr></thead>
							<tbody id="relay-pairs"></tbody>
						</table>
						<p><button type="button" class="button" id="relay-add-pair"><?php esc_html_e( 'Add a row', 'relay-migrate' ); ?></button></p>
					</div>

					<div class="relay-card relay-needs-ready relay-when" data-intents="push pull export find_replace">
						<h2><?php esc_html_e( 'Database', 'relay-migrate' ); ?></h2>
						<p class="relay-when" data-intents="push pull"><label><input type="checkbox" id="relay-database" checked> <?php esc_html_e( 'Migrate the database', 'relay-migrate' ); ?></label></p>
						<div id="relay-db-options">
							<p>
								<label><input type="radio" name="tables_mode" value="prefix" checked> <span id="relay-prefix-label"><?php esc_html_e( 'All tables with the site prefix', 'relay-migrate' ); ?></span></label><br>
								<label><input type="radio" name="tables_mode" value="pick"> <?php esc_html_e( 'Only these tables:', 'relay-migrate' ); ?></label>
							</p>
							<select id="relay-tables" multiple size="8" class="relay-multi" disabled></select>
							<fieldset class="relay-options">
								<label><input type="checkbox" name="exclude_transients" checked> <?php esc_html_e( 'Leave transients out', 'relay-migrate' ); ?></label>
								<label><input type="checkbox" name="exclude_revisions"> <?php esc_html_e( 'Leave post revisions out', 'relay-migrate' ); ?></label>
								<label><input type="checkbox" name="exclude_spam"> <?php esc_html_e( 'Leave spam comments out', 'relay-migrate' ); ?></label>
								<label><input type="checkbox" name="replace_guids"> <?php esc_html_e( 'Replace in post GUIDs', 'relay-migrate' ); ?></label>
								<label class="relay-when" data-intents="push pull"><input type="checkbox" name="keep_active_plugins"> <?php esc_html_e( 'Keep the destination\'s active plugins', 'relay-migrate' ); ?></label>
								<label class="relay-when" data-intents="push pull"><input type="checkbox" name="keep_blog_public"> <?php esc_html_e( 'Keep the destination\'s search engine visibility', 'relay-migrate' ); ?></label>
								<label class="relay-when" data-intents="export"><input type="checkbox" name="gzip" checked> <?php esc_html_e( 'Compress the file (gzip)', 'relay-migrate' ); ?></label>
							</fieldset>
						</div>
					</div>

					<div class="relay-card relay-needs-ready relay-when" data-intents="push pull">
						<h2><?php esc_html_e( 'Files', 'relay-migrate' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Only new or changed files are copied.', 'relay-migrate' ); ?></p>
						<fieldset class="relay-options">
							<label><input type="checkbox" name="files_uploads"> <?php esc_html_e( 'Media library (uploads)', 'relay-migrate' ); ?></label>
						</fieldset>
						<?php foreach ( array( 'themes' => __( 'Themes', 'relay-migrate' ), 'plugins' => __( 'Plugins', 'relay-migrate' ) ) as $root => $label ) : ?>
							<div class="relay-files-pick">
								<strong><?php echo esc_html( $label ); ?></strong>
								<label><input type="radio" name="files_<?php echo esc_attr( $root ); ?>" value="none" checked> <?php esc_html_e( 'None', 'relay-migrate' ); ?></label>
								<label><input type="radio" name="files_<?php echo esc_attr( $root ); ?>" value="all"> <?php esc_html_e( 'All', 'relay-migrate' ); ?></label>
								<label><input type="radio" name="files_<?php echo esc_attr( $root ); ?>" value="pick"> <?php esc_html_e( 'Choose:', 'relay-migrate' ); ?></label>
								<select id="relay-<?php echo esc_attr( $root ); ?>" multiple size="6" class="relay-multi" disabled></select>
							</div>
						<?php endforeach; ?>
						<fieldset class="relay-options">
							<label><input type="checkbox" name="files_muplugins"> <?php esc_html_e( 'Must-use plugins', 'relay-migrate' ); ?></label>
							<label><input type="checkbox" name="files_others"> <?php esc_html_e( 'Other files in wp-content', 'relay-migrate' ); ?></label>
							<label><input type="checkbox" name="delete_extra"> <?php esc_html_e( 'Delete destination files that the source does not have', 'relay-migrate' ); ?></label>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Relay Migrate never copies or deletes itself.', 'relay-migrate' ); ?></p>
					</div>

					<div class="relay-card relay-needs-ready">
						<p class="relay-when" data-intents="pull import find_replace"><label><input type="checkbox" name="backup" checked> <?php esc_html_e( 'Back up this site\'s tables before replacing them', 'relay-migrate' ); ?></label></p>
						<div id="relay-confirm" hidden>
							<p class="relay-warning" id="relay-confirm-text"></p>
							<button type="button" class="button button-primary" id="relay-confirm-yes"><?php esc_html_e( 'Yes, start', 'relay-migrate' ); ?></button>
							<button type="button" class="button" id="relay-confirm-no"><?php esc_html_e( 'Back', 'relay-migrate' ); ?></button>
						</div>
						<p id="relay-start-wrap"><button type="submit" class="button button-primary button-hero" id="relay-start"><?php esc_html_e( 'Start', 'relay-migrate' ); ?></button></p>
					</div>
				</form>

				<div class="relay-card" id="relay-progress" hidden>
					<h2 id="relay-progress-title"></h2>
					<div class="relay-bar"><div id="relay-bar-fill"></div></div>
					<p id="relay-progress-detail" class="relay-status"></p>
					<div id="relay-result"></div>
					<details open><summary><?php esc_html_e( 'Log', 'relay-migrate' ); ?></summary><pre id="relay-log"></pre></details>
					<p>
						<button type="button" class="button" id="relay-cancel"><?php esc_html_e( 'Cancel', 'relay-migrate' ); ?></button>
						<button type="button" class="button" id="relay-new" hidden><?php esc_html_e( 'New migration', 'relay-migrate' ); ?></button>
					</p>
				</div>
			</section>

			<section class="relay-tab" id="relay-tab-settings" hidden>
				<div class="relay-card">
					<h2><?php esc_html_e( 'Connection info', 'relay-migrate' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Paste this into the other site to connect. Anyone with this key can do what is allowed below, so keep it secret.', 'relay-migrate' ); ?></p>
					<textarea id="relay-own-connection" rows="2" class="large-text code" readonly><?php echo esc_textarea( Settings::connection_info() ); ?></textarea>
					<p>
						<button type="button" class="button" id="relay-copy"><?php esc_html_e( 'Copy', 'relay-migrate' ); ?></button>
						<button type="button" class="button" id="relay-regenerate"><?php esc_html_e( 'Generate a new key', 'relay-migrate' ); ?></button>
					</p>
				</div>
				<div class="relay-card">
					<h2><?php esc_html_e( 'Permissions', 'relay-migrate' ); ?></h2>
					<fieldset class="relay-options">
						<label><input type="checkbox" id="relay-allow-pull" <?php checked( $s['allow_pull'] ); ?>> <?php esc_html_e( 'Allow pull: let other sites download this site\'s database and files', 'relay-migrate' ); ?></label>
						<label><input type="checkbox" id="relay-allow-push" <?php checked( $s['allow_push'] ); ?>> <?php esc_html_e( 'Allow push: let other sites overwrite this site\'s database and files', 'relay-migrate' ); ?></label>
						<label><input type="checkbox" id="relay-verify-ssl" <?php checked( $s['verify_ssl'] ); ?>> <?php esc_html_e( 'Verify SSL certificates of remote sites', 'relay-migrate' ); ?></label>
					</fieldset>
					<p><button type="button" class="button button-primary" id="relay-save-settings"><?php esc_html_e( 'Save', 'relay-migrate' ); ?></button> <span id="relay-settings-status" class="relay-status"></span></p>
				</div>
			</section>

			<section class="relay-tab" id="relay-tab-files" hidden>
				<div class="relay-card">
					<h2><?php esc_html_e( 'Exports & backups', 'relay-migrate' ); ?></h2>
					<div id="relay-file-list"></div>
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
			wp_send_json_error( array( 'message' => __( 'Your session expired. Reload the page.', 'relay-migrate' ) ), 403 );
		}
		$action = substr( current_action(), strlen( 'wp_ajax_relay_migrate_' ) );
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
			throw new \InvalidArgumentException( __( 'Only .sql and .sql.gz files can be imported.', 'relay-migrate' ) );
		}
		if ( empty( $_FILES['chunk']['tmp_name'] ) || ! is_uploaded_file( $_FILES['chunk']['tmp_name'] ) ) { // phpcs:ignore
			throw new \RuntimeException( __( 'The upload failed.', 'relay-migrate' ) );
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
			throw new \RuntimeException( __( 'Cannot save the uploaded file.', 'relay-migrate' ) );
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
			throw new \RuntimeException( __( 'File not found.', 'relay-migrate' ) );
		}
		unlink( $path );
		return self::ajax_list_files();
	}

	public static function download() {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'relay_migrate_download' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'relay-migrate' ), 403 );
		}
		$type = isset( $_GET['type'] ) && 'backups' === $_GET['type'] ? 'backups' : 'exports';
		try {
			// Storage::file() only accepts plain file names.
			$path = Storage::file( $type, isset( $_GET['name'] ) ? (string) wp_unslash( $_GET['name'] ) : '' );
		} catch ( \Throwable $e ) {
			wp_die( esc_html( $e->getMessage() ), 400 );
		}
		if ( ! preg_match( '/\.sql(\.gz)?$/', $path ) || ! is_file( $path ) ) {
			wp_die( esc_html__( 'File not found.', 'relay-migrate' ), 404 );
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
