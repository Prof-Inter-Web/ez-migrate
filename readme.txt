=== EZ Migrate ===
Contributors: profinterweb
Tags: migrate, push, pull, search replace, backup
Requires at least: 5.8
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Push and pull databases, media, themes and plugins between WordPress sites, with serialization-safe find & replace.

== Description ==

* Push / pull the database between two sites, swapped in atomically at the end.
* Serialization-safe and JSON-aware find & replace, URLs and paths filled in automatically.
* Media library, themes, plugins, must-use plugins and other wp-content files: only changed files are copied.
* Export to .sql / .sql.gz, import any SQL dump, optional backups.
* WP-CLI: wp ez-migrate push|pull|export|import|find-replace|settings.

Not affiliated with WP Engine or Delicious Brains.

== Screenshots ==

1. Push to a remote site, with find & replace filled in automatically.
2. Confirmation before overwriting.
3. Migration complete.
4. Downloadable SQL export.
5. Settings and connection key.
6. Exports and backups.
