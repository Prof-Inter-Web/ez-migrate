<?php
/**
 * Plugin Name:       Relay Migrate
 * Description:       Push and pull databases, media, themes and plugins between WordPress sites, with serialization-safe find & replace. Export, import and WP-CLI included.
 * Version:           0.1.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Relay Migrate contributors
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       relay-migrate
 *
 * Relay Migrate is free software: you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation, either version 2 of the License, or (at your option)
 * any later version. Parts are derived from WP Migrate Lite (GPL) by
 * Delicious Brains / WP Engine; see NOTICE.md. Relay Migrate is not affiliated
 * with or endorsed by WP Engine.
 *
 * @package RelayMigrate
 */

defined( 'ABSPATH' ) || exit;

define( 'RELAY_MIGRATE_VERSION', '0.1.0' );
define( 'RELAY_MIGRATE_FILE', __FILE__ );
define( 'RELAY_MIGRATE_DIR', __DIR__ );

spl_autoload_register(
	function ( $class ) {
		static $map = array(
			'RelayMigrate\\Replacer'                => 'src/Replacer.php',
			'RelayMigrate\\Settings'                => 'src/Settings.php',
			'RelayMigrate\\Storage'                 => 'src/Storage.php',
			'RelayMigrate\\Operations'              => 'src/Operations.php',
			'RelayMigrate\\Db\\Db'                  => 'src/Db/Db.php',
			'RelayMigrate\\Db\\Exporter'            => 'src/Db/Exporter.php',
			'RelayMigrate\\Db\\Importer'            => 'src/Db/Importer.php',
			'RelayMigrate\\Db\\Finalizer'           => 'src/Db/Finalizer.php',
			'RelayMigrate\\Db\\InPlaceReplacer'     => 'src/Db/InPlaceReplacer.php',
			'RelayMigrate\\Db\\SqlFile'             => 'src/Db/SqlFile.php',
			'RelayMigrate\\Files\\Files'            => 'src/Files/Files.php',
			'RelayMigrate\\Remote\\Codec'           => 'src/Remote/Codec.php',
			'RelayMigrate\\Remote\\Signer'          => 'src/Remote/Signer.php',
			'RelayMigrate\\Remote\\Server'          => 'src/Remote/Server.php',
			'RelayMigrate\\Remote\\Site'            => 'src/Remote/Sites.php',
			'RelayMigrate\\Remote\\LocalSite'       => 'src/Remote/Sites.php',
			'RelayMigrate\\Remote\\RemoteSite'      => 'src/Remote/Sites.php',
			'RelayMigrate\\Remote\\RemoteException' => 'src/Remote/Sites.php',
			'RelayMigrate\\Migration\\Migration'    => 'src/Migration/Migration.php',
			'RelayMigrate\\Admin\\AdminPage'        => 'src/Admin/AdminPage.php',
			'RelayMigrate\\Cli\\Command'            => 'src/Cli/Command.php',
		);
		if ( isset( $map[ $class ] ) ) {
			require_once __DIR__ . '/' . $map[ $class ];
		}
	}
);

RelayMigrate\Remote\Server::register();

if ( is_admin() ) {
	RelayMigrate\Admin\AdminPage::register();
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'relay', 'RelayMigrate\\Cli\\Command' );
}

register_activation_hook(
	__FILE__,
	function () {
		RelayMigrate\Settings::get(); // Generates the connection key.
		RelayMigrate\Storage::dir();
	}
);
