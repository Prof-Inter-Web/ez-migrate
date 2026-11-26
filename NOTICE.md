# Notice

Relay Migrate is licensed under the GNU General Public License, version 2 or later (see `LICENSE`).

The find & replace approach in `src/Replacer.php` (recursing into nested serialized data, replacing values but never array keys, and also matching JSON-escaped URLs) follows **WP Migrate Lite** by Delicious Brains / WP Engine (https://github.com/deliciousbrains/wp-migrate-db, GPL), which itself derives from interconnect/it's Search-Replace-DB. The rest of the code is original.

Relay Migrate is an independent project. It is not affiliated with, endorsed by or sponsored by WP Engine or Delicious Brains. "WP Migrate" is their trademark.
