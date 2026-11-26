<?php
/**
 * Plugin Name:       EZ Migrate
 * Description:       Push and pull databases, media, themes and plugins between WordPress sites, with serialization-safe find & replace. Export, import and WP-CLI included.
 * Version:           0.2.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            EZ Migrate contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ez-migrate
 * Domain Path:       /languages
 *
 * EZ Migrate is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation, either version 2 of the License, or (at your option)
 * any later version. Parts are derived from WP Migrate Lite (GPL) by
 * Delicious Brains / WP Engine; see NOTICE.md. EZ Migrate is not affiliated
 * with or endorsed by WP Engine.
 *
 * @package EzMigrate
 */

defined( 'ABSPATH' ) || exit;

define( 'EZ_MIGRATE_VERSION', '0.2.0' );
define( 'EZ_MIGRATE_FILE', __FILE__ );
define( 'EZ_MIGRATE_DIR', __DIR__ );

spl_autoload_register(
	function ( $class ) {
		static $map = array(
			'EzMigrate\\Replacer'                => 'src/Replacer.php',
			'EzMigrate\\Settings'                => 'src/Settings.php',
			'EzMigrate\\Profiles'                => 'src/Profiles.php',
			'EzMigrate\\Storage'                 => 'src/Storage.php',
			'EzMigrate\\Operations'              => 'src/Operations.php',
			'EzMigrate\\Db\\Db'                  => 'src/Db/Db.php',
			'EzMigrate\\Db\\Exporter'            => 'src/Db/Exporter.php',
			'EzMigrate\\Db\\Importer'            => 'src/Db/Importer.php',
			'EzMigrate\\Db\\Finalizer'           => 'src/Db/Finalizer.php',
			'EzMigrate\\Db\\InPlaceReplacer'     => 'src/Db/InPlaceReplacer.php',
			'EzMigrate\\Db\\SqlFile'             => 'src/Db/SqlFile.php',
			'EzMigrate\\Files\\Files'            => 'src/Files/Files.php',
			'EzMigrate\\Remote\\Codec'           => 'src/Remote/Codec.php',
			'EzMigrate\\Remote\\Signer'          => 'src/Remote/Signer.php',
			'EzMigrate\\Remote\\Server'          => 'src/Remote/Server.php',
			'EzMigrate\\Remote\\Site'            => 'src/Remote/Sites.php',
			'EzMigrate\\Remote\\LocalSite'       => 'src/Remote/Sites.php',
			'EzMigrate\\Remote\\RemoteSite'      => 'src/Remote/Sites.php',
			'EzMigrate\\Remote\\RemoteException' => 'src/Remote/Sites.php',
			'EzMigrate\\Migration\\Migration'    => 'src/Migration/Migration.php',
			'EzMigrate\\Admin\\AdminPage'        => 'src/Admin/AdminPage.php',
			'EzMigrate\\Admin\\JsStrings'        => 'src/Admin/JsStrings.php',
			'EzMigrate\\Cli\\Command'            => 'src/Cli/Command.php',
		);
		if ( isset( $map[ $class ] ) ) {
			require_once __DIR__ . '/' . $map[ $class ];
		}
	}
);

EzMigrate\Remote\Server::register();

add_action(
	'init',
	function () {
		load_plugin_textdomain( 'ez-migrate', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

if ( is_admin() ) {
	EzMigrate\Admin\AdminPage::register();
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'ez-migrate', 'EzMigrate\\Cli\\Command' );
}

register_activation_hook(
	__FILE__,
	function () {
		EzMigrate\Settings::get(); // Generates the connection key.
		EzMigrate\Storage::dir();
	}
);
