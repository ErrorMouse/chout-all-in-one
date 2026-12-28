=== Chout - All in One ===
Contributors:       nmtnguyen56
Tags:               admin, effects, security, seo, style
Requires at least:  5.2
Tested up to:       7.2
Requires PHP:       7.4
Stable tag:         1.3.3
License:            GPLv2 or later
License URI:        https://www.gnu.org/licenses/gpl-2.0.html

A single control panel for enabling small website features.

== Description ==

Chout - All in One brings several small website enhancements into one plugin. Each feature can be turned on or off from a dedicated settings screen, so you can keep your site focused on only the features you want to use.

= Included Features =

* **Add Featured Image Column:** Display the featured image thumbnail in the post list.
* **Add Media File Size Column:** Display file size column in the Media Library list view.
* **Add Signature to RSS:** Adds source attribution to posts shared through RSS.
* **Admin Style:** Makes the editing and administration experience cleaner and easier to read.
* **Allow SVG Files Upload:** Allow administrator users to upload SVG files safely.
* **Block IPs:** Block specific IP addresses from accessing the website, with support for AIO community blocklist.
* **Block WP-Admin Area from Non-Administrators:** Keeps the administration area limited to users who manage the website.
* **Disable Comments:** Completely disable comments and remove the Comments menu from the dashboard.
* **Disable Emojis:** Remove WordPress core emoji scripts and styles to improve page loading speed.
* **Disable jQuery Migrate:** Deregister the jquery-migrate script from the frontend to save bandwidth.
* **Disable Search & Redirect to Home:** Turns off site search and sends search attempts back to the homepage.
* **Disable XML-RPC:** Completely disable XML-RPC to improve website security and prevent brute force attacks.
* **Display Dashicons:** Makes familiar WordPress icons available on the public-facing site.
* **Keywords Everywhere:** Adds relevant keyword signals to help content be better understood.
* **Redirect to Homepage Upon Logout:** Sends users back to the homepage after they log out.
* **Remove WP Logo From Admin Bar:** Remove the WordPress logo menu from the top admin bar.
* **Scroll Add action:** Adds a visible state change when visitors scroll to selected content.
* **Scroll Progress Bar:** Display a reading progress bar at the top or bottom of the screen as users scroll.
* **Slick Custom:** Adds support for carousel-style content displays.
* **Smooth Scrolling for Anchor Links**: Enable smooth animated scrolling when users click on anchor links. Prevent #id from being added to the URL address bar.
* **Smooth Scroll by Lenis:** Add buttery-smooth inertia scrolling to the entire page using the Lenis library.
* **Snow Effect:** Adds a light falling snow effect for seasonal decoration.

== Installation ==

1. Upload the `chout-all-in-one` folder to the `/wp-content/plugins/` directory.
2. Activate `Chout - All in One` from the Plugins screen.
3. Open `Chout AIO > Settings` and enable the features you want to use.
4. If an enabled feature has its own settings, use the Customize button next to it.

== Frequently Asked Questions ==

= Are features enabled automatically? =

No. All features are turned off by default so you can choose only what you need.

= Where can I configure a feature? =

Open the Chout AIO settings screen. When an enabled feature has its own settings, a Customize button appears next to it.

== Changelog ==

= 1.3.3 =

* Security: Hardened SVG upload sanitization by hooking `wp_handle_sideload_prefilter`, enforcing disk persistence inside `check_svg_filetype()`, and stripping non-SVG XML namespaces.
* Security: Moved compiled IP blocklist and whitelist storage into a protected `uploads/chout-aio-security/` directory with `.htaccess` rules and a site-secret hashed filename.
* Security: Added active-plugin and enabled-feature verification inside the Early Blocking MU-Plugin drop-in for Multisite and emergency deactivation safety.
* Security: Auto-whitelisted the current administrator IP if enabling or syncing the AIO Blocklist would otherwise block their connection.
* Security: Enhanced Disable XML-RPC to clear all XML-RPC methods (blocking `pingback.ping` and `system.multicall`), disable `pings_open`, and remove the `X-Pingback` header.
* Fix: Restored the 'Snow Effect' feature by adding its missing entry to `feature_files()`, removed a duplicate entry in `features()`, and sorted all 22 features alphabetically.
* Fix: Resolved CSV upload failures on Windows servers caused by `wp_unslash()` stripping backslashes from `tmp_name`, and removed `WP_Filesystem` dependency on temp uploads.
* Fix: Prevented 'Disable Search & Redirect to Home' from hijacking Gutenberg link search, REST API requests, and secondary `WP_Query` calls.
* Fix: Allowed frontend form submissions to `admin-post.php` when 'Block WP-Admin Area from Non-Administrators' is enabled.
* Fix: Prevented 'Admin Style' from enqueuing `admin-style.css` on the public frontend, respected `min`/`max` bounds on number steppers, fixed `NaN%` width on short pages in Scroll Progress Bar, and enabled file sizes for all media types.
* Tweak: Reduced SQL query overhead under heavy bot/DDoS traffic by reading history settings from compiled OPcache metadata and running table pruning probabilistically, and completed 100% Vietnamese translation coverage.

= 1.3.2 =

* Fix: Resolved two IPv6 bugs in Block IPs where valid IPv6 addresses ending in `::` (e.g. `2001:41d0:2:8aa0::`) were mistakenly turned into `/64` prefixes and uncompressed/uppercase IPv6 entries failed to match incoming visitors.
* Fix: Made compiled blocklist file writes atomic (temp file + rename) with `opcache_invalidate()` to prevent 500 parse errors under concurrent requests and stale OPcache reads.
* Feature: Added full IPv4 and IPv6 CIDR range blocking support (e.g. `/18`, `/24`, `/48`, `/64`) alongside O(1) exact/prefix matching.
* Feature: Added self-lockout protection and a Whitelist IPs card (auto-protecting localhost, `SERVER_ADDR`, and blocking accidental self-banning, with 1-click "Add My Current IP").
* Feature: Added optional Early Blocking to reject blocked IPs before regular plugins and themes load, and moved default blocking earlier from `init` to `plugins_loaded` (`-9998`).
* Feature: Added "Sync Now" button with last-sync timestamp/counter for AIO Blocklist and a "Bulk Add" textarea for pasting multiple IPs/CIDRs at once.
* UI: Organized the Block IPs settings screen into a 3-tab horizontal navigation bar (AIO Blocklist, Custom Lists, and Block History).
* Tweak: Migrated Block History from `wp_options` to a dedicated MySQL table with configurable per-IP write throttling (defaults to 3 seconds) to prevent database lock contention and option bloat.
* Tweak: Automatically rebuild missing compiled blocklist files, and clean up cron events, MU-Plugin drop-ins, and custom history tables on disable/uninstall.

= 1.3.0 =

* Feature: Added customizable maximum record limit for Block History (defaults to 1,000; set 0 for unlimited).
* Feature: Added column sorting (by Blocked IP, Date & Time, and Accessed) to the Block History table in Block IPs.
* Feature: Added Advanced Filter (by IP, URL, and User Agent) to the Block History table in Block IPs.
* Feature: Added Export option to export currently filtered Block History records to CSV (all columns) or TXT (IPs only).
* Tweak: Restored real visitor IP addresses behind Cloudflare reverse proxy in Block IPs by validating trusted Cloudflare CIDR ranges before reading CF-Connecting-IP.

= 1.2.0 =

* Fix: Prevented fatal error during WP-Cron execution by using direct file writing with LOCK_EX instead of WP_Filesystem in Block IPs.
* Tweak: Optimized Block IPs cron scheduling to only register when the AIO Block IPs option is enabled, and automatically clear scheduled cron events when disabled.

= 1.1.9 =

* Tested up to: 7.1.

= 1.1.8 =

* Feature: Added 'Smooth Scrolling for Anchor Links'.
* Feature: Added 'Smooth Scroll by Lenis'.

= 1.1.7 =

* Feature: Added real-time 'Block History' table tracking blocked IPs, timestamps, URLs and User Agents.

= 1.1.6 =

* Tweak: Reduced the AIO Block IPs auto-update interval from 24 hours to every 6 hours for more up-to-date protection.

= 1.1.5 =

* Change the SVG file upload mechanism.
* Fix: Resolved a fatal error when adding IP addresses manually or toggling the AIO list.
* Fix: Corrected the partial matching logic for IPv6 addresses to ensure accurate blocking.
* Fix: Addressed a WordPress core hook priority issue that caused the block function to be completely skipped on page load.

= 1.1.2 =

* Tweak: Refactored Block IPs feature to use a highly optimized PHP Hash array instead of .htaccess, improving performance for massive IP lists and preventing server slowdowns.

= 1.1.1 =

* UI: Redesigned the main settings page with a modern Card Grid layout and Toggle Switches.
* UI: Replaced standard save notices with a smooth bottom-up Toast Notification across all settings pages.
* Tweak: Enabled instant background saving via AJAX on the main settings page.
* Feature: Added 'Add Featured Image Column'.
* Feature: Added 'Add Media File Size Column'.
* Feature: Added 'Allow SVG Files Upload'.
* Feature: Added 'Disable Comments'.
* Feature: Added 'Disable Emojis'.
* Feature: Added 'Disable jQuery Migrate'.
* Feature: Added 'Disable XML-RPC'.
* Feature: Added 'Remove WP Logo From Admin Bar'.
* Feature: Added 'Scroll Add action' (with Custom CSS support).
* Feature: Added 'Scroll Progress Bar'.

= 1.1.0 =

* Feature: Added Block IPs with manual entry, CSV bulk upload, and AIO community blocklist synchronization.

= 1.0.1 =

Add display styles for the admin interface.

= 1.0.0 =

* Initial release.
