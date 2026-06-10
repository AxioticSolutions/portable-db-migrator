=== Portable DB Migrator ===
Contributors: axioticsolutions
Tags: database, migration, backup, export, import
Requires at least: 5.6
Tested up to: 6.8
Requires PHP: 7.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Export and import your WordPress database between sites with automatic, serialization-safe URL, path and table-prefix rewriting.

== Description ==

Portable DB Migrator gives you a single Tools screen to:

* **Export** the current database to a portable, compressed `.zip` dump.
* **Import** a dump from another site and have it "just work" on the new domain.

Only one dump is kept at a time: each export replaces the previous dump, and an
imported file becomes the single stored backup. Imports accept either a `.zip`
created by this plugin or a plain `.sql` file from another tool.

When you import, the plugin automatically and **safely** rewrites:

* The site URL and home URL (both `http` and `https`).
* The absolute installation path (e.g. moving between servers/operating systems).
* The database table prefix (including user-role and capability keys).

All replacements are **serialization-aware**, so PHP-serialized data (widgets,
theme options, plugin settings) is never corrupted — the classic problem with a
plain SQL find & replace.

= Security =

Database dumps contain everything in your database, including password hashes
and secret keys. This plugin **never** places dumps in a publicly reachable
location. They live in `wp-content/uploads/pdm-backups/`, locked down with
`.htaccess` / `web.config` / `index.php`, with unguessable filenames, and are
only ever served back through an authenticated, nonce-protected download
handler available to administrators.

= What it does NOT do (v1) =

* It does not move media/uploads or theme/plugin files — database only.
* It does not run as a background job; very large databases may need a higher
  PHP `max_execution_time` / `memory_limit`.

== Installation ==

1. In your WordPress admin, go to **Plugins → Add New → Upload Plugin** and
   upload the `portable-db-migrator.zip` file (or copy the
   `portable-db-migrator` folder to `/wp-content/plugins/`).
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Go to **Tools → DB Migrator**.

== Upgrade Notice ==

= 1.0.0 =
Initial release.

== Screenshots ==

1. The DB Migrator screen under Tools: export, import and manage backups.

== Frequently Asked Questions ==

= Will this corrupt serialized data? =

No. Replacements unserialize, replace at the leaf, and re-serialize so string
length prefixes stay correct.

= My new site uses a different table prefix. Is that handled? =

Yes. Table identifiers are rewritten on import and prefix-dependent option /
usermeta keys (such as user roles and capabilities) are fixed automatically.

= Should I rewrite GUIDs? =

Generally no. Post GUIDs are permanent feed identifiers and changing them can
confuse feed readers. The option is available but off by default.

== Changelog ==

= 1.0.0 =
* Initial release: export, import, serialization-safe URL/path/prefix rewrite,
  protected backup storage, authenticated downloads, compressed (.zip) dumps
  and a single-dump policy (export/import replaces the previous backup).
