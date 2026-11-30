=== EZ Migrate ===
Contributors: profinterweb
Tags: migrate, push, pull, search replace, backup
Requires at least: 5.8
Tested up to: 6.8
Requires PHP: 7.4
Stable tag: 0.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Push and pull databases, media, themes and plugins between WordPress sites, with serialization-safe find & replace.

== Description ==

* Push / pull the database between two sites, swapped in atomically at the end.
* Serialization-safe and JSON-aware find & replace, URLs and paths filled in automatically.
* Media library, themes, plugins, must-use plugins and other wp-content files: only changed files are copied.
* Export to .sql / .sql.gz, import any SQL dump, optional backups.
* Saved profiles, backups with one-click restore, per-stage progress.
* Available in English and French.
* WP-CLI: wp ez-migrate push|pull|export|import|find-replace|backup|profile.

Not affiliated with WP Engine or Delicious Brains.

== Screenshots ==

1. Choose an action: export, push, import, pull, find & replace, backup.
2. Database options, with standard and custom find & replace.
3. Collapsed panels with summaries, ready to run.
4. Confirmation before overwriting.
5. Progress per stage, with pause and cancel.
6. Migration complete.
7. Custom find & replace with regular expressions.
8. Saved profiles.
9. Backups: download, restore, delete.
10. Settings and connection key.
