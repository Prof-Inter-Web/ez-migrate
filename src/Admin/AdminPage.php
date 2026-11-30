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

	/** @var string|null Error met while preparing the screen, shown instead of a fatal error. */
	private static $boot_error = null;

	const AJAX = array( 'connect', 'start', 'step', 'cancel', 'upload', 'save_settings', 'regenerate_key', 'list_files', 'delete_file', 'save_profile', 'delete_profile', 'restore' );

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
		try {
			$local_info = Operations::dispatch( 'info', array(), false );
			$tables     = $local_info['tables'];
		} catch ( \Throwable $e ) {
			self::$boot_error = $e->getMessage();
			$local_info       = array( 'post_types' => array() );
			$tables           = array();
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
					'post_types' => $local_info['post_types'],
					'roots'    => array(
						'themes'    => Files::top_level( 'themes' ),
						'plugins'   => Files::top_level( 'plugins' ),
						'muplugins' => Files::top_level( 'muplugins' ),
					),
				),
				'uploadMax' => (int) min( wp_max_upload_size(), 2 * MB_IN_BYTES ),
				'profiles'  => \EzMigrate\Profiles::all(),
				'version'   => EZ_MIGRATE_VERSION,
				'i18n'      => JsStrings::get(),
			)
		);
	}

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = Settings::get();
		?>
		<div class="wrap ezm">
			<h1 class="screen-reader-text">EZ Migrate</h1>
			<header class="ezm-header">
				<svg class="ezm-mark" viewBox="0 0 40 40" aria-hidden="true"><rect width="40" height="40" rx="10"/><path d="M11 15h15l-4-4M29 25H14l4 4" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg>
				<div>
					<div class="ezm-title">EZ Migrate <span class="ezm-version"><?php echo esc_html( EZ_MIGRATE_VERSION ); ?></span></div>
					<div class="ezm-subtitle"><?php echo esc_html( untrailingslashit( home_url() ) ); ?></div>
				</div>
			</header>

			<?php if ( self::$boot_error ) : ?>
				<div class="notice notice-error"><p><strong><?php esc_html_e( 'EZ Migrate cannot read this site’s database.', 'ez-migrate' ); ?></strong> <?php echo esc_html( self::$boot_error ); ?></p></div>
			<?php endif; ?>

			<?php if ( is_multisite() ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'Multisite networks are not supported yet.', 'ez-migrate' ); ?></p></div>
			<?php endif; ?>

			<nav class="ezm-tabs" role="tablist">
				<?php
				foreach ( array(
					'profiles' => __( 'Profiles', 'ez-migrate' ),
					'migrate'  => __( 'Migrate', 'ez-migrate' ),
					'backups'  => __( 'Backups', 'ez-migrate' ),
					'settings' => __( 'Settings', 'ez-migrate' ),
					'help'     => __( 'Help', 'ez-migrate' ),
				) as $tab => $label ) :
					?>
					<a href="#<?php echo esc_attr( $tab ); ?>" class="ezm-tab" data-tab="<?php echo esc_attr( $tab ); ?>" role="tab"><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>

			<!-- Profiles -->
			<section class="ezm-page" id="ezm-page-profiles" hidden>
				<div class="ezm-panel ezm-static">
					<div class="ezm-panel-body">
						<div id="ezm-profile-list"></div>
						<p><button type="button" class="ezm-btn ezm-btn-primary" data-goto="migrate"><?php esc_html_e( 'New migration', 'ez-migrate' ); ?></button></p>
					</div>
				</div>
			</section>

			<!-- Migrate -->
			<section class="ezm-page" id="ezm-page-migrate" hidden>
				<form id="ezm-form" autocomplete="off">
					<div id="ezm-editing" class="ezm-editing" hidden></div>

					<div class="ezm-panel" data-panel="action">
						<button type="button" class="ezm-panel-head">
							<span class="ezm-panel-title"><?php esc_html_e( 'Action', 'ez-migrate' ); ?></span>
							<span class="ezm-panel-summary" data-summary="action"></span>
							<span class="ezm-chevron" aria-hidden="true"></span>
						</button>
						<div class="ezm-panel-body">
							<div class="ezm-actions">
								<?php
								$groups = array(
									__( 'Send this site elsewhere', 'ez-migrate' ) => array(
										'export' => array( __( 'Export database', 'ez-migrate' ), 'export' ),
										'push'   => array( __( 'Push', 'ez-migrate' ), 'push' ),
									),
									__( 'Bring another site here', 'ez-migrate' ) => array(
										'import' => array( __( 'Import database', 'ez-migrate' ), 'import' ),
										'pull'   => array( __( 'Pull', 'ez-migrate' ), 'pull' ),
									),
									__( 'This site only', 'ez-migrate' ) => array(
										'find_replace' => array( __( 'Find & Replace', 'ez-migrate' ), 'search' ),
										'backup'       => array( __( 'Back up database', 'ez-migrate' ), 'backup' ),
									),
								);
								foreach ( $groups as $group => $items ) :
									?>
									<div class="ezm-action-group">
										<div class="ezm-action-group-title"><?php echo esc_html( $group ); ?></div>
										<div class="ezm-action-cards">
											<?php foreach ( $items as $intent => $item ) : ?>
												<button type="button" class="ezm-action" data-intent="<?php echo esc_attr( $intent ); ?>">
													<span><?php echo esc_html( $item[0] ); ?></span>
													<?php self::icon( $item[1] ); ?>
												</button>
											<?php endforeach; ?>
										</div>
									</div>
								<?php endforeach; ?>
							</div>
						</div>
					</div>

					<div class="ezm-panel ezm-when" data-intents="push pull" data-panel="remote">
						<button type="button" class="ezm-panel-head">
							<span class="ezm-panel-title"><?php esc_html_e( 'Remote site', 'ez-migrate' ); ?></span>
							<span class="ezm-panel-summary" data-summary="remote"></span>
							<span class="ezm-chevron" aria-hidden="true"></span>
						</button>
						<div class="ezm-panel-body">
							<label for="ezm-connection" class="ezm-label"><?php esc_html_e( 'Connection info', 'ez-migrate' ); ?></label>
							<p class="ezm-help"><?php esc_html_e( 'On the other site: Tools → EZ Migrate → Settings. Paste the URL and key here.', 'ez-migrate' ); ?></p>
							<textarea id="ezm-connection" rows="2" class="ezm-input ezm-code" spellcheck="false" placeholder="https://example.com&#10;AbCdEf…"></textarea>
							<p><button type="button" class="ezm-btn" id="ezm-connect"><?php esc_html_e( 'Connect', 'ez-migrate' ); ?></button> <span id="ezm-connect-status" class="ezm-status"></span></p>
						</div>
					</div>

					<div class="ezm-panel ezm-when" data-intents="import" data-panel="file">
						<button type="button" class="ezm-panel-head">
							<span class="ezm-panel-title"><?php esc_html_e( 'SQL file', 'ez-migrate' ); ?></span>
							<span class="ezm-panel-summary" data-summary="file"></span>
							<span class="ezm-chevron" aria-hidden="true"></span>
						</button>
						<div class="ezm-panel-body">
							<p class="ezm-help"><?php esc_html_e( '.sql or .sql.gz, from EZ Migrate, mysqldump or phpMyAdmin.', 'ez-migrate' ); ?></p>
							<p><input type="file" id="ezm-import-file" accept=".sql,.gz"> <span id="ezm-upload-status" class="ezm-status"></span></p>
						</div>
					</div>

					<div class="ezm-panel ezm-when ezm-needs-ready" data-intents="push pull export import find_replace backup" data-panel="database">
						<div class="ezm-panel-head" role="button" tabindex="0">
							<label class="ezm-toggle ezm-when" data-intents="push pull" onclick="event.stopPropagation()"><input type="checkbox" id="ezm-database" checked><span></span></label>
							<span class="ezm-panel-title"><?php esc_html_e( 'Database', 'ez-migrate' ); ?></span>
							<span class="ezm-panel-summary" data-summary="database"></span>
							<span class="ezm-chevron" aria-hidden="true"></span>
						</div>
						<div class="ezm-panel-body">
							<div class="ezm-subgrid">
								<div class="ezm-sub ezm-when" data-intents="push pull export find_replace backup" data-sub="tables">
									<button type="button" class="ezm-sub-head"><span class="ezm-chevron" aria-hidden="true"></span><span><strong><?php esc_html_e( 'Tables', 'ez-migrate' ); ?></strong><em data-summary="tables"></em></span></button>
									<div class="ezm-sub-body">
										<label class="ezm-radio"><input type="radio" name="tables_mode" value="prefix" checked> <span id="ezm-prefix-label"></span></label>
										<label class="ezm-radio"><input type="radio" name="tables_mode" value="pick"> <?php esc_html_e( 'Only the selected tables', 'ez-migrate' ); ?></label>
										<div class="ezm-checklist" id="ezm-tables"></div>
									</div>
								</div>
								<div class="ezm-sub ezm-when" data-intents="pull import find_replace" data-sub="backup">
									<button type="button" class="ezm-sub-head"><span class="ezm-chevron" aria-hidden="true"></span><span><strong id="ezm-backup-title"><?php esc_html_e( 'Back up this site\'s database first', 'ez-migrate' ); ?></strong><em data-summary="backup"></em></span></button>
									<div class="ezm-sub-body">
										<label class="ezm-radio"><input type="radio" name="backup" value="none"> <?php esc_html_e( 'No backup', 'ez-migrate' ); ?></label>
										<label class="ezm-radio"><input type="radio" name="backup" value="yes" checked> <?php esc_html_e( 'Back up the tables that will be replaced', 'ez-migrate' ); ?></label>
									</div>
								</div>
								<div class="ezm-sub ezm-when" data-intents="push pull export find_replace" data-sub="post_types">
									<button type="button" class="ezm-sub-head"><span class="ezm-chevron" aria-hidden="true"></span><span><strong><?php esc_html_e( 'Post types', 'ez-migrate' ); ?></strong><em data-summary="post_types"></em></span></button>
									<div class="ezm-sub-body">
										<label class="ezm-radio"><input type="radio" name="post_types_mode" value="all" checked> <?php esc_html_e( 'All post types', 'ez-migrate' ); ?></label>
										<label class="ezm-radio"><input type="radio" name="post_types_mode" value="pick"> <?php esc_html_e( 'Only the selected post types', 'ez-migrate' ); ?></label>
										<div class="ezm-checklist" id="ezm-post-types"></div>
									</div>
								</div>
								<div class="ezm-sub ezm-when" data-intents="push pull export import find_replace backup" data-sub="advanced">
									<button type="button" class="ezm-sub-head"><span class="ezm-chevron" aria-hidden="true"></span><span><strong><?php esc_html_e( 'Advanced options', 'ez-migrate' ); ?></strong><em data-summary="advanced"></em></span></button>
									<div class="ezm-sub-body">
										<label class="ezm-check ezm-when" data-intents="push pull export find_replace"><input type="checkbox" name="replace_guids"> <span data-label><?php esc_html_e( 'Replace GUIDs', 'ez-migrate' ); ?></span></label>
										<label class="ezm-check ezm-when" data-intents="push pull export"><input type="checkbox" name="exclude_transients" checked> <span data-label><?php esc_html_e( 'Exclude transients', 'ez-migrate' ); ?></span></label>
										<label class="ezm-check ezm-when" data-intents="push pull export"><input type="checkbox" name="exclude_revisions"> <span data-label><?php esc_html_e( 'Exclude post revisions', 'ez-migrate' ); ?></span></label>
										<label class="ezm-check ezm-when" data-intents="push pull export"><input type="checkbox" name="exclude_spam"> <span data-label><?php esc_html_e( 'Exclude spam comments', 'ez-migrate' ); ?></span></label>
										<label class="ezm-check ezm-when" data-intents="push pull import"><input type="checkbox" name="keep_active_plugins"> <span data-label><?php esc_html_e( 'Keep active plugins', 'ez-migrate' ); ?></span></label>
										<label class="ezm-check ezm-when" data-intents="push pull import"><input type="checkbox" name="keep_blog_public"> <span data-label><?php esc_html_e( 'Keep search engine visibility', 'ez-migrate' ); ?></span></label>
										<label class="ezm-check ezm-when" data-intents="export"><input type="checkbox" name="gzip" checked> <span data-label><?php esc_html_e( 'Compress the file (gzip)', 'ez-migrate' ); ?></span></label>
									</div>
								</div>
								<div class="ezm-sub ezm-wide ezm-when" data-intents="push pull import" data-sub="standard">
									<button type="button" class="ezm-sub-head"><span class="ezm-chevron" aria-hidden="true"></span><span><strong><?php esc_html_e( 'Standard find & replace', 'ez-migrate' ); ?> <span id="ezm-standard-count"></span></strong><em data-summary="standard" class="ezm-pairs-summary"></em></span></button>
									<div class="ezm-sub-body">
										<p class="ezm-help"><?php esc_html_e( 'The URLs and paths of the source site are changed to those of the destination, including inside serialized and JSON data.', 'ez-migrate' ); ?></p>
										<div id="ezm-standard-list"></div>
										<label class="ezm-check"><input type="checkbox" id="ezm-auto-pairs" checked> <?php esc_html_e( 'Apply these replacements', 'ez-migrate' ); ?></label>
									</div>
								</div>
								<div class="ezm-sub ezm-wide" data-sub="custom">
									<button type="button" class="ezm-sub-head"><span class="ezm-chevron" aria-hidden="true"></span><span><strong><?php esc_html_e( 'Custom find & replace', 'ez-migrate' ); ?> <span id="ezm-custom-count"></span></strong><em data-summary="custom" class="ezm-pairs-summary"></em></span></button>
									<div class="ezm-sub-body">
										<div class="ezm-pairs-head"><span><?php esc_html_e( 'Find', 'ez-migrate' ); ?></span><span></span><span><?php esc_html_e( 'Replace', 'ez-migrate' ); ?></span></div>
										<div id="ezm-pairs"></div>
										<button type="button" class="ezm-btn ezm-btn-outline" id="ezm-add-pair">+ <?php esc_html_e( 'Add row', 'ez-migrate' ); ?></button>
									</div>
								</div>
							</div>
						</div>
					</div>

					<?php
					$file_panels = array(
						'uploads' => __( 'Media files', 'ez-migrate' ),
						'themes'  => __( 'Theme files', 'ez-migrate' ),
						'plugins' => __( 'Plugin files', 'ez-migrate' ),
						'others'  => __( 'Other files', 'ez-migrate' ),
					);
					foreach ( $file_panels as $root => $title ) :
						?>
						<div class="ezm-panel ezm-when ezm-needs-ready" data-intents="push pull" data-panel="files-<?php echo esc_attr( $root ); ?>">
							<div class="ezm-panel-head" role="button" tabindex="0">
								<label class="ezm-toggle" onclick="event.stopPropagation()"><input type="checkbox" class="ezm-files-toggle" data-root="<?php echo esc_attr( $root ); ?>"><span></span></label>
								<span class="ezm-panel-title"><?php echo esc_html( $title ); ?></span>
								<span class="ezm-panel-summary" data-summary="files-<?php echo esc_attr( $root ); ?>"></span>
								<span class="ezm-chevron" aria-hidden="true"></span>
							</div>
							<div class="ezm-panel-body">
								<?php if ( 'uploads' === $root ) : ?>
									<label class="ezm-radio"><input type="radio" name="uploads_mode" value="compare" checked> <?php esc_html_e( 'Compare, then copy new and changed files', 'ez-migrate' ); ?></label>
									<label class="ezm-radio"><input type="radio" name="uploads_mode" value="remove"> <?php esc_html_e( 'Compare, copy, and remove files the source does not have', 'ez-migrate' ); ?></label>
								<?php elseif ( 'others' === $root ) : ?>
									<label class="ezm-check"><input type="checkbox" name="files_muplugins"> <?php esc_html_e( 'Must-use plugins (mu-plugins)', 'ez-migrate' ); ?></label>
									<label class="ezm-check"><input type="checkbox" name="files_others" checked> <?php esc_html_e( 'Other files and folders in wp-content (languages, fonts…)', 'ez-migrate' ); ?></label>
									<p class="ezm-help"><?php esc_html_e( 'Caches, backups and upgrade folders are always skipped.', 'ez-migrate' ); ?></p>
								<?php else : ?>
									<label class="ezm-radio"><input type="radio" name="<?php echo esc_attr( $root ); ?>_mode" value="all"> <?php esc_html_e( 'All', 'ez-migrate' ); ?></label>
									<label class="ezm-radio"><input type="radio" name="<?php echo esc_attr( $root ); ?>_mode" value="pick" checked> <?php esc_html_e( 'Only the selected ones', 'ez-migrate' ); ?></label>
									<div class="ezm-checklist ezm-checklist-cols" id="ezm-<?php echo esc_attr( $root ); ?>"></div>
									<?php if ( 'plugins' === $root ) : ?>
										<p class="ezm-help"><?php esc_html_e( 'EZ Migrate never copies or deletes itself.', 'ez-migrate' ); ?></p>
									<?php endif; ?>
								<?php endif; ?>
							</div>
						</div>
					<?php endforeach; ?>

					<div class="ezm-footer ezm-needs-ready">
						<div id="ezm-confirm" class="ezm-confirm" hidden>
							<p id="ezm-confirm-text"></p>
							<button type="button" class="ezm-btn ezm-btn-danger" id="ezm-confirm-yes"><?php esc_html_e( 'Yes, start', 'ez-migrate' ); ?></button>
							<button type="button" class="ezm-btn ezm-btn-outline" id="ezm-confirm-no"><?php esc_html_e( 'Back', 'ez-migrate' ); ?></button>
						</div>
						<div id="ezm-save-box" class="ezm-confirm ezm-save-box" hidden>
							<label for="ezm-profile-name" class="ezm-label"><?php esc_html_e( 'Profile name', 'ez-migrate' ); ?></label>
							<input type="text" id="ezm-profile-name" class="ezm-input" placeholder="<?php esc_attr_e( 'e.g. Pull production to local', 'ez-migrate' ); ?>">
							<button type="button" class="ezm-btn ezm-btn-primary" id="ezm-save-yes"><?php esc_html_e( 'Save', 'ez-migrate' ); ?></button>
							<button type="button" class="ezm-btn ezm-btn-outline" id="ezm-save-as" hidden><?php esc_html_e( 'Save as new', 'ez-migrate' ); ?></button>
							<button type="button" class="ezm-btn ezm-btn-outline" id="ezm-save-no"><?php esc_html_e( 'Cancel', 'ez-migrate' ); ?></button>
							<span id="ezm-save-status" class="ezm-status"></span>
						</div>
						<div id="ezm-buttons">
							<button type="submit" class="ezm-btn ezm-btn-primary ezm-btn-big" id="ezm-start"></button>
							<button type="button" class="ezm-btn ezm-btn-outline ezm-btn-big" id="ezm-save-profile"><?php esc_html_e( 'Save profile', 'ez-migrate' ); ?></button>
						</div>
					</div>
				</form>

				<div class="ezm-panel ezm-static" id="ezm-progress" hidden>
					<div class="ezm-progress-head">
						<div>
							<div class="ezm-progress-title" id="ezm-progress-title"></div>
							<div class="ezm-help" id="ezm-progress-sub"></div>
						</div>
						<div class="ezm-progress-pct" id="ezm-progress-pct"></div>
					</div>
					<div class="ezm-bar"><div id="ezm-bar-fill"></div></div>
					<div id="ezm-stages" class="ezm-stages"></div>
					<p id="ezm-progress-detail" class="ezm-status"></p>
					<div id="ezm-result"></div>
					<details class="ezm-log"><summary><?php esc_html_e( 'Log', 'ez-migrate' ); ?></summary><pre id="ezm-log"></pre></details>
					<p class="ezm-progress-buttons">
						<button type="button" class="ezm-btn ezm-btn-outline" id="ezm-pause"><?php esc_html_e( 'Pause', 'ez-migrate' ); ?></button>
						<button type="button" class="ezm-btn ezm-btn-outline" id="ezm-cancel"><?php esc_html_e( 'Cancel', 'ez-migrate' ); ?></button>
						<button type="button" class="ezm-btn ezm-btn-primary" id="ezm-new" hidden><?php esc_html_e( 'Done', 'ez-migrate' ); ?></button>
					</p>
				</div>
			</section>

			<!-- Backups -->
			<section class="ezm-page" id="ezm-page-backups" hidden>
				<div class="ezm-panel ezm-static">
					<div class="ezm-panel-body">
						<p class="ezm-help"><?php esc_html_e( 'Backups are made before a pull, an import or a find & replace, or with the "Back up database" action. Exports are listed here too.', 'ez-migrate' ); ?></p>
						<div id="ezm-file-list"></div>
					</div>
				</div>
			</section>

			<!-- Settings -->
			<section class="ezm-page" id="ezm-page-settings" hidden>
				<div class="ezm-panel ezm-static">
					<div class="ezm-panel-body">
						<h2 class="ezm-h2"><?php esc_html_e( 'Connection info', 'ez-migrate' ); ?></h2>
						<p class="ezm-help"><?php esc_html_e( 'Paste this into the other site to connect. Anyone with this key can do what is allowed below, so keep it secret.', 'ez-migrate' ); ?></p>
						<textarea id="ezm-own-connection" rows="2" class="ezm-input ezm-code" readonly><?php echo esc_textarea( Settings::connection_info() ); ?></textarea>
						<p>
							<button type="button" class="ezm-btn" id="ezm-copy"><?php esc_html_e( 'Copy', 'ez-migrate' ); ?></button>
							<button type="button" class="ezm-btn ezm-btn-outline" id="ezm-regenerate"><?php esc_html_e( 'Generate a new key', 'ez-migrate' ); ?></button>
						</p>
					</div>
				</div>
				<div class="ezm-panel ezm-static">
					<div class="ezm-panel-body">
						<h2 class="ezm-h2"><?php esc_html_e( 'Permissions', 'ez-migrate' ); ?></h2>
						<label class="ezm-switch-row"><span class="ezm-toggle"><input type="checkbox" id="ezm-allow-pull" <?php checked( $s['allow_pull'] ); ?>><span></span></span> <span><strong><?php esc_html_e( 'Pull', 'ez-migrate' ); ?></strong> — <?php esc_html_e( 'other sites can download this site\'s database and files', 'ez-migrate' ); ?></span></label>
						<label class="ezm-switch-row"><span class="ezm-toggle"><input type="checkbox" id="ezm-allow-push" <?php checked( $s['allow_push'] ); ?>><span></span></span> <span><strong><?php esc_html_e( 'Push', 'ez-migrate' ); ?></strong> — <?php esc_html_e( 'other sites can overwrite this site\'s database and files', 'ez-migrate' ); ?></span></label>
						<label class="ezm-switch-row"><span class="ezm-toggle"><input type="checkbox" id="ezm-verify-ssl" <?php checked( $s['verify_ssl'] ); ?>><span></span></span> <span><strong><?php esc_html_e( 'SSL', 'ez-migrate' ); ?></strong> — <?php esc_html_e( 'verify certificates of remote sites', 'ez-migrate' ); ?></span></label>
						<p><span id="ezm-settings-status" class="ezm-status"></span></p>
					</div>
				</div>
			</section>

			<!-- Help -->
			<section class="ezm-page" id="ezm-page-help" hidden>
				<div class="ezm-panel ezm-static">
					<div class="ezm-panel-body ezm-prose">
						<h2 class="ezm-h2"><?php esc_html_e( 'Quick start', 'ez-migrate' ); ?></h2>
						<ol>
							<li><?php esc_html_e( 'Install and activate EZ Migrate on both sites.', 'ez-migrate' ); ?></li>
							<li><?php esc_html_e( 'On the site that will be contacted, open Settings and turn on Push and/or Pull, then copy the connection info.', 'ez-migrate' ); ?></li>
							<li><?php esc_html_e( 'On the other site, choose Push or Pull, paste the connection info, pick what to migrate and start.', 'ez-migrate' ); ?></li>
						</ol>
						<h2 class="ezm-h2"><?php esc_html_e( 'Push or pull?', 'ez-migrate' ); ?></h2>
						<p><?php esc_html_e( 'Push replaces the remote site with this one. Pull replaces this site with the remote one. The destination keeps working until the very end: tables are swapped in at once when everything has arrived.', 'ez-migrate' ); ?></p>
						<h2 class="ezm-h2">WP-CLI</h2>
						<pre>wp ez-migrate push https://staging.example.com &lt;key&gt; --media --themes=all
wp ez-migrate pull https://example.com &lt;key&gt; --backup
wp ez-migrate profiles
wp ez-migrate profile "Pull production" --yes
wp ez-migrate export site.sql.gz
wp ez-migrate import site.sql.gz
wp ez-migrate backup</pre>
						<p><a href="https://github.com/Prof-Inter-Web/ez-migrate" target="_blank" rel="noopener"><?php esc_html_e( 'Documentation on GitHub', 'ez-migrate' ); ?></a></p>
					</div>
				</div>
			</section>
		</div>
		<?php
	}

	private static function icon( $name ) {
		$paths = array(
			'export' => '<path d="M12 15V4m0 0L8 8m4-4 4 4M5 14v4a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-4"/>',
			'push'   => '<path d="M5 12h14m0 0-5-5m5 5-5 5"/>',
			'import' => '<path d="M12 4v11m0 0-4-4m4 4 4-4M5 14v4a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-4"/>',
			'pull'   => '<path d="M19 12H5m0 0 5-5m-5 5 5 5"/>',
			'search' => '<circle cx="11" cy="11" r="6"/><path d="m20 20-4.5-4.5"/>',
			'backup' => '<ellipse cx="12" cy="6" rx="7" ry="3"/><path d="M5 6v6c0 1.7 3.1 3 7 3s7-1.3 7-3V6M5 12v6c0 1.7 3.1 3 7 3s7-1.3 7-3v-6"/>',
		);
		echo '<svg class="ezm-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[ $name ] . '</svg>'; // phpcs:ignore WordPress.Security.EscapeOutput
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
				'prefix'     => $source['prefix'],
				'tables'     => $source['tables'],
				'roots'      => $source['roots'],
				'post_types' => $source['post_types'],
			),
			'pairs'  => Migration::auto_pairs( $source, $dest ),
		);
	}

	private static function ajax_start( array $post ) {
		$config = json_decode( isset( $post['config'] ) ? (string) $post['config'] : '', true );
		if ( ! is_array( $config ) ) {
			throw new \InvalidArgumentException( 'Invalid request.' );
		}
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

	private static function ajax_save_profile( array $post ) {
		$config = json_decode( isset( $post['config'] ) ? (string) $post['config'] : '', true );
		if ( ! is_array( $config ) ) {
			throw new \InvalidArgumentException( 'Invalid request.' );
		}
		$profile = \EzMigrate\Profiles::save( isset( $post['name'] ) ? $post['name'] : '', $config, isset( $post['id'] ) ? (string) $post['id'] : '' );
		return array( 'profile' => $profile, 'profiles' => \EzMigrate\Profiles::all() );
	}

	private static function ajax_delete_profile( array $post ) {
		return array( 'profiles' => \EzMigrate\Profiles::delete( isset( $post['id'] ) ? (string) $post['id'] : '' ) );
	}

	/**
	 * Restore a backup: copy it to the imports folder and start an import.
	 */
	private static function ajax_restore( array $post ) {
		$src = Storage::file( 'backups', isset( $post['name'] ) ? $post['name'] : '' );
		if ( ! preg_match( '/\.sql(\.gz)?$/', $src ) || ! is_file( $src ) ) {
			throw new \RuntimeException( __( 'File not found.', 'ez-migrate' ) );
		}
		$name = Storage::random_name( 'import', '.gz' === substr( $src, -3 ) ? '.sql.gz' : '.sql' );
		if ( ! copy( $src, Storage::file( 'imports', $name ) ) ) {
			throw new \RuntimeException( __( 'Cannot copy the backup.', 'ez-migrate' ) );
		}
		return Migration::create( array( 'intent' => 'import', 'import_file' => $name ) )->progress();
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
