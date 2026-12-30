=== Backupino – Backup, Restore & Migration ===
Contributors: backupino
Tags: backup, restore, migration, clone, transfer
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Fast, resumable files & database backup, restore, cloning, and direct server-to-server migration with a standalone installer.

== Description ==

Backupino is a fast, reliable WordPress backup, restore, cloning, and migration plugin built for real shared hosting environments. Package your entire site — files and database — into a single resumable archive with a self-contained `installer.php` script, or move directly to a new server with one-click server-to-server transfer (`backupino-transfer.php`) without manual download and re-upload.

Designed to avoid timeouts and memory limits on constrained hosts, Backupino backs up and restores smoothly with zero external services, zero CDNs, and full offline-first privacy.

= Key Features =

* **Resumable Chunk-Based Engine**: Backups are processed in small, restartable slices (scan, files, database, finalize). If execution hits a timeout or server hiccup, it automatically resumes from the last successful checkpoint.
* **Pure SQL Database Dumper**: Dumps tables with keyset pagination directly through WordPress database APIs. No `mysqldump`, `exec()`, or shell access required.
* **Standalone Installer (`installer.php`)**: Ultra-lightweight (~72 KB) installer generated dynamically. Extracts archives, streams SQL dumps, replaces URLs, and builds a fresh `wp-config.php` with unique security salts.
* **Deep URL Search & Replace**: Smart migration engine that accurately deserializes PHP structures (including nested arrays and objects) and rewrites JSON-encoded strings without corruption.
* **Permanent Latest-Backup Link**: A secure, non-expiring URL that points directly to the newest backup. Protected by WordPress administrator authentication (`manage_options`) or a dedicated secret access key (`?backupino_key=...`).
* **Telegram & Bale Notifications**: Instant alerts sent to your personal bot upon backup completion. Includes backup scope, formatted size, completion date, and direct download link. Equipped with an automatic 3-attempt retry queue.
* **Automated Monthly Backup**: Built-in scheduling triggered on the first day of each month. Native Jalali calendar calculation for Persian sites (`fa_IR`) and Gregorian for other locales.
* **Automatic Retention Management**: Retains the latest backup packages (default: 3) and automatically prunes older archives to conserve disk space.
* **100% Offline-First Architecture**: Zero external scripts, zero CDNs, and zero third-party fonts. All assets are served locally from your server.
* **Latin Digit Normalization**: All numbers in timestamps, sizes, and interfaces use standard Latin digits (`0-9`) across all languages.
* **WP-CLI Support**: Full command-line interface for sysadmins (`wp backupino create`, `wp backupino jobs`, `wp backupino status`).

== External Services ==

This plugin can optionally connect to external third-party services to deliver backup notification alerts to the site administrator:

1. **Telegram Bot API**
* **Service**: Telegram Messenger (`https://api.telegram.org`)
* **Purpose**: Dispatches backup completion notifications and download links to your personal Telegram chat or channel.
* **Data Transmitted**: Site domain name, backup scope (files/database), formatted archive size, completion timestamp, and permanent download link. On migration restoration, sends new site URL and admin dashboard login URL.
* **When Sent**: Data is transmitted ONLY when the site administrator explicitly enables notifications in Backupino Settings, selects "Telegram", and inputs their personal bot token and chat ID (or when triggering a test alert or completing restoration in the standalone installer). If notification service is set to "None" (default), no requests are sent.
* **Terms of Service**: [Telegram Terms of Service](https://telegram.org/tos)
* **Privacy Policy**: [Telegram Privacy Policy](https://telegram.org/privacy)

2. **Bale Bot API**
* **Service**: Bale Messenger (`https://tapi.bale.ai`)
* **Purpose**: Dispatches backup completion notifications and download links to your personal Bale chat or channel.
* **Data Transmitted**: Site domain name, backup scope (files/database), formatted archive size, completion timestamp, and permanent download link. On migration restoration, sends new site URL and admin dashboard login URL.
* **When Sent**: Data is transmitted ONLY when the site administrator explicitly enables notifications in Backupino Settings, selects "Bale", and inputs their personal bot token and chat ID (or when triggering a test alert or completing restoration in the standalone installer). If notification service is set to "None" (default), no requests are sent.
* **Terms of Service**: [Bale Terms of Service](https://bale.ai/terms)
* **Privacy Policy**: [Bale Privacy Policy](https://bale.ai/terms)

== Installation ==

= From WordPress Admin =
1. Navigate to **Plugins** -> **Add New** in your WordPress dashboard.
2. Search for `Backupino`.
3. Click **Install Now**, then **Activate**.
4. Open the **Backupino** menu and click **Create Backup**.

= Manual Installation =
1. Download the plugin archive and extract it.
2. Upload the `backupino/` folder to your `/wp-content/plugins/` directory.
3. Activate Backupino from the **Plugins** screen in WordPress.

== Frequently Asked Questions ==

= Does the target server require WordPress to be installed for restore? =
No. Upload your backup archive along with `installer.php` into an empty web directory and open `installer.php` in your browser. The installer unpacks files, imports your database, and sets up WordPress cleanly.

= Where are backup packages stored? =
Packages are stored locally in `backupino/packages/` inside your site's configured WordPress uploads directory (`basedir` returned by `wp_upload_dir()`, which is typically under `wp-content/uploads/backupino/packages/` on default installations, though the full path may vary on sites with a custom uploads directory). If `wp_upload_dir()` does not return a `basedir`, Backupino falls back to `backupino/packages/` inside `WP_CONTENT_DIR`.

Backupino writes `.htaccess` (for Apache/LiteSpeed), `web.config` (for IIS), and `index.html` (which only prevents directory listing) inside its storage directories. **Important for Nginx:** Nginx ignores `.htaccess` and `web.config`, and `index.html` does not block direct requests to a known package URL. On Nginx (or Nginx reverse proxies serving static files), direct HTTP access to backup files is **not guaranteed to be blocked** until you add a server-level deny rule inside your Nginx `server { }` block (adjusting the path if your uploads directory is customized) and reload Nginx:

`location ^~ /wp-content/uploads/backupino/ { deny all; return 403; }`

Authorized downloads through Backupino's WordPress admin screen and permanent download link are streamed via PHP and continue working normally with this rule enabled.

= Does the permanent download link ever expire? =
No. The permanent link (`?backupino_download=latest`) never expires and always resolves to the most recent backup archive. For security, requests are protected by WordPress administrator authentication (`manage_options` capability) or by providing the secret download access key generated in settings (`?backupino_key=...`).

= Is there any file size or database limit in the free version? =
No. There are no artificial limits on package size or database rows. Backupino is designed to handle sites of any size through chunked, resumable processing.

= What happens if a backup process is interrupted? =
Backupino tracks its state per slice in the database. If a backup process is interrupted by a server timeout or network drop, opening the dashboard or triggering the next cron tick immediately resumes the process from the exact point of interruption.

= Does Backupino support the Persian / Jalali calendar? =
Yes. If your WordPress site language is set to Persian (`fa_IR`), Backupino automatically formats dates using the Jalali calendar and schedules monthly backups on the 1st day of the solar month. All numbers strictly use Latin digits (`0-9`).

= Can I run backups from the command line? =
Yes. Backupino includes built-in WP-CLI commands:
* `wp backupino create` — start a new backup job.
* `wp backupino jobs` — view active and historical jobs.
* `wp backupino status` — inspect the current running job.

= Are third-party notifications required? =
No. Notifications are completely optional and disabled by default. If you do not configure Telegram or Bale credentials, Backupino operates strictly locally without sending any outbound external requests.

== Upgrade Notice ==

= 1.1.3 =
Fixes automatic monthly scheduled backups staying queued at 0% by self-healing the background cron worker, kicking off the first slice immediately during WP-Cron, isolating notification retries, and improving plugin metadata and tags.

= 1.1.2 =
Fixes empty binary/BLOB SQL dumps (`0x` syntax error on Wordfence/AIOS tables) with legacy dump healing, and adds a secure one-click Server Transfer script (`backupino-transfer.php`) with chunked HTTP Range downloads.

= 1.1.1 =
Performance boost for large sites (smart CM_STORE for pre-compressed media, 64 MiB byte-budgeted ticks, adaptive execution time budget), clearer MySQL orphaned tablespace hints, and WordPress coding standards cleanup.

= 1.1.0 =
Feature and enhancement release. Adds optional WordPress administrator account creation during standalone restore, restores animated plugin icon, hands off translations to GlotPress, and updates translation catalog.

= 1.0.5 =
Bundled full Persian (fa_IR) localization, static PNG/SVG directory icons, and clean .distignore distribution packaging.

= 1.0.4 =
Security and compliance update. Eliminates unconsented public attributions, replaces error_reporting and raw cURL with WordPress-standard mechanisms, replaces mysqli with PDO prepared statements, quarantines web server configs, and heals table prefix casing.

= 1.0.3 =
Security, compliance, and bug-fix release addressing official WordPress.org review requirements, externalizing assets, redacting database credentials, and fixing installer form submission.

= 1.0.2 =
Feature and consistency update. Adds design token hooks for download page theming, unifies installer locale fallbacks, and standardizes file line endings.

= 1.0.1 =
Security and stability maintenance release. Adds wp-content execution protection for standalone installer, cryptographically random package name suffixes for Nginx safety, defensive directory handling in JobRunner, and proper job type option handling.

= 1.0.0 =
Initial production release of Backupino. Includes resumable backups, standalone installer, permanent login-gated download link, Telegram/Bale notifications, monthly scheduling with Jalali support, and 100% offline-first architecture.

== Changelog ==

= 1.1.3 =
* Fix: Added automatic self-healing for the recurring `backupino_run_jobs` background worker hook in `Scheduler::sync_schedule()` and `Scheduler::create_scheduled_job()` so scheduled monthly backups never stay stuck at `0%` (`Queued`).
* Fix: Scheduled backups now kick off their first execution slice immediately inside real WP-Cron runs (`DOING_CRON`) and prevent duplicate active scheduled jobs.
* Fix: Moved `notifier()->flush()` after the backup job loop inside a `try/catch` (and skipped it during `DOING_CRON` `init`) so unreachable messengers never stall or block scheduled backups.
* Fix: Added safe `set_time_limit( 60 )` in `Scheduler::run_jobs()`, aligned the cron deadline with `JobRunner`'s `30s` budget, logged lock-file open failures, and prevented late last-day-of-month triggers from skipping a month.
* Enhancement: Updated plugin title (`Backupino – Backup, Restore & Migration`), short description, intro description, and tags (`backup, restore, migration, clone, transfer`).

= 1.1.2 =
* Fix: Fixed invalid bare `0x` SQL literal generated by `MySqlDumper` when exporting empty `BLOB`/`BINARY` columns (such as Wordfence `wfconfig` / AIOS tables), and added automatic healing in `Importer` for restoring legacy backup archives containing bare `0x` values.
* Feature: Added a secure, password-protected **Direct Server-to-Server Transfer** action in Recent Backups that generates a one-time `backupino-transfer.php` script with a 24-hour package-scoped token to pull `.zip` archives in 4 MiB HTTP Range chunks and `installer.php` directly onto a new host, then deletes itself.
* Enhancement: Added full `HTTP 206 Partial Content` (`Accept-Ranges: bytes`) streaming support to `Fs::stream_download()`.

= 1.1.1 =
* Performance: Stored pre-compressed media and archive extensions (`jpg`, `png`, `webp`, `mp4`, `zip`, `woff2`, `pdf`, etc.) using `ZipArchive::CM_STORE` to avoid redundant CPU compression and dramatically accelerate large-site backups.
* Performance: Increased default `files_per_tick` to `3000` with a `64 MiB` per-tick byte cap and larger `500`-entry manifest reads to minimize `ZipArchive::close()` rewrites on large archives.
* Performance: Added adaptive time budgeting in `JobRunner` (up to `30s` on high-limit servers while strictly clamping to `max_execution_time - 8s` on constrained shared hosts).
* Installer: Added clear diagnostic guidance when MySQL/InnoDB reports an orphaned `.ibd` tablespace conflict during database import.
* Quality: Resolved PHPCS WordPress Coding Standards formatting issues and updated `phpcs.xml.dist`.

= 1.1.0 =
* Feature: Added optional new WordPress Administrator account creation during restoration in the standalone installer with secure password hashing and capability assignment.
* UI: Restored SMIL animated SVG plugin icon for enhanced branding while maintaining crisp high-resolution display.
* i18n: Removed bundled local Persian .po/.mo translation files in favor of official WordPress.org GlotPress language packs (translate.wordpress.org).
* i18n: Updated backupino.pot catalog with all newly introduced installer strings.

= 1.0.5 =
* Localization: Bundled 100% complete Persian (fa_IR) translations (.po and .mo) for instant out-of-the-box native experience.
* Assets: Added crisp static PNG fallbacks (icon-128x128.png and icon-256x256.png) and removed SVG animations per WordPress.org guidelines.
* Packaging: Added .distignore and updated .gitattributes to ensure clean, non-leaking distribution packages in WordPress.org SVN.
* Automation: Hardened GitHub Actions release deployment workflow with SVN asset synchronization and concurrency locking.

= 1.0.4 =
* Compliance: Removed unconsented public attribution text and credit links from public download landing page to comply with WordPress.org guidelines.
* Compliance: Removed error_reporting and ini_set production calls, replacing them with output buffering cleanup in standalone installer.
* Compliance: Eliminated raw cURL usage in standalone installer; post-restore notifications are safely enqueued and dispatched via native WordPress HTTP API (wp_remote_post).
* Security: Eliminated all procedural mysqli_* database calls; standalone installer now relies exclusively on PDO with parameterized prepared statements.
* Reliability: Quarantined server configuration files (.htaccess, .user.ini, php.ini) safely during extraction to prevent overwriting existing destination host configurations.
* Compatibility: Added case-insensitive table prefix healing to automatically resolve mixed-case table prefixes and user roles/capabilities when migrating between Windows and Linux environments.

= 1.0.3 =
* Security: Implemented `ConfigWriter::redact_secrets()` to strip credentials and salts from `wp-config.php` during package build, injecting clean `backupino-wp-config.tpl` template and generating fresh cryptographic salts on restore.
* Security: Replaced persistent physical installer PHP files in uploads storage with dynamic streaming download via `Fs::stream_string_download()`.
* Compliance: Streamlined default settings options and unified scheduling to standard monthly execution with extensible storage driver filters.
* Compliance: Externalized all inline CSS and JS assets into dedicated static cacheable files for both the public download landing page and the standalone installer.
* Compliance: Removed bundled `.po`/`.mo` translation files to rely exclusively on WordPress.org official language packs (`translate.wordpress.org`).
* Hardening: Added cryptographic `hash_equals()` download token comparison, strict table prefix regex validation (`/^[a-zA-Z0-9_]+$/`), URL validation, and eliminated internal path disclosures.
* Hardening: Standardized all text files to Unix line endings (`LF`) with `.gitattributes` to eliminate `Internal.LineEndings.Mixed` warnings.
* Fix: Fixed undefined variable `$backupino_settings` in `templates/settings.php` causing a fatal error on the options page.
* Fix: Prevented native form GET submission in Step 2 of the standalone installer and resolved button ID mismatch (`back-to-step1`) to ensure uninterrupted progression to extraction.

= 1.0.2 =
* Feature: Added `backupino_design_tokens` and `backupino_download_page_styles` extension hooks for public download landing page customization.
* Consistency: Unified standalone installer fallback locale to `en_US` across all extraction and notification stages.
* Hardening: Fully normalized line endings to LF across all plugin files to prevent mixed line ending warnings.

= 1.0.1 =
* Security: Standalone installer now rejects direct execution inside `wp-content/` with HTTP 403 Forbidden to protect Nginx servers against unauthorized calls.
* Security: Package filenames now include a 12-character random cryptographic suffix preventing URL enumeration or guessing on Nginx setups.
* Security: Removed static `installer.php` persistence from package storage; installer is safely served dynamically with clean download headers.
* Fix: Replaced invalid `Fs::mkdir()` call with `Fs::ensure_dir()` in JobRunner to eliminate fatal error on clean WordPress environments.
* Fix: Properly release and clean lock file on unexpected stage errors or job failures.
* Fix: Background cron scheduler now reliably identifies manual jobs via `$job->option('type')` avoiding concurrent runner collisions.
* Quality: 100% passed all 5 categories of the official WordPress Plugin Check (PCP).

= 1.0.0 =
* Initial public release.
* Resumable backup engine supporting files and pure SQL database dumps.
* Standalone installer (`installer.php`) with deep JSON & serialized search and replace.
* Permanent latest-backup download link with administrator authentication gate.
* Telegram Bot API and Bale Bot API notification channels with automated retry queue.
* Monthly automated backup scheduling (Jalali calendar for `fa_IR`, Gregorian for other locales).
* Retention management system with default 3-package threshold.
* Full internationalization (`backupino.pot` and Persian `fa_IR` catalog) with logical CSS for RTL/LTR.
* Latin digit normalization (`0-9`) across all interfaces and dates.
* Strict security hardening: zero dangerous functions, Zip-Slip prevention, and capability-checked REST API endpoints.
* 100% offline-first architecture with zero external CDN dependencies.
* WP-CLI command integration.
