=== ChangeTrail – Activity & Audit Log ===
Contributors: dmytrokovalenko
Tags: activity log, audit log, security, user activity, changelog
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 3.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See who changed what and when on your site: logins, content, users, plugins, themes and key settings, in a private log only you can open.

== Description ==

ChangeTrail keeps a clear, private history of what happens in your WordPress admin. It is made for site owners and agencies who want to know who changed what and when, without a complicated security suite.

The log lives under **Tools > ChangeTrail** and looks like the rest of WordPress: a normal list with search, filters, sorting and pagination.

**What it records**

* Logins, logouts and failed login attempts
* New and deleted users, and role, email and password changes
* Posts, pages and other content: created, edited (with a before/after view), trashed, restored and deleted
* Custom field, featured image, category and tag changes
* Plugins and themes installed, updated (with versions), activated, deactivated and deleted
* WordPress core updates
* Who did it, even on a shared account: name each computer once ("Olena – office MacBook") right from the log, and every entry shows that person with a coloured avatar instead of a device code. Filter the log by person or device.
* What exactly changed: long text, HTML and CSS changes are shown as a compact, GitHub-style diff with line numbers and highlighted words, not as two full copies
* The real visitor IP behind Cloudflare (and other trusted proxies you list), with the proxy address kept as technical detail
* Key site settings: site title, site and WordPress address, admin email, membership, default role, language, timezone, permalinks, search engine visibility and homepage settings

**Built for privacy and control**

* Every administrator can open the log by default; under Settings > Access the log owner can limit it to themselves. Editors and other roles never have access.
* Optional extra password, with a lock after 5 wrong tries and an unlock that ends when you log out.
* Choose how long entries are kept, from 7 days to forever. Old entries are removed automatically.
* Turn activity types on or off, and ignore noisy post types and custom fields.
* Short values are kept up to 2 KB; long values are stored only as a small diff of what changed. Fields that look like passwords or keys are hidden.
* Export to CSV, or delete the whole log.
* Works with the WordPress personal data export and erase tools, and adds suggested text to the privacy policy guide.
* No account, no external service, no third-party tracking. Everything stays in your own database.

== Installation ==

1. Install ChangeTrail from **Plugins > Add New**, or upload the plugin folder to `/wp-content/plugins/`.
2. Activate it. Every administrator can open it under Tools > ChangeTrail; the administrator who activates it becomes the log owner, who manages the access settings.
3. Open **Tools > ChangeTrail**. Use the **Settings** tab to choose what to log, how long to keep it and your timezone.

== Frequently Asked Questions ==

= Who can see the log? =

By default every administrator of the site (on multisite, the site's administrators). Editors, authors and other roles never have access, because the log contains IP addresses and device details.

Under Settings > Access the log owner (the administrator who activated the plugin, or whoever it was handed over to) can choose "Only the owner". Then other administrators do not see the menu item, and on the Plugins screen they see which account can open the log. Only the owner can change the access settings and the extra password. Everyone with access gets a "View logs" link on the Plugins screen, next to "View details".

Keep in mind that any administrator can still deactivate or delete plugins. ChangeTrail logs it when it is deactivated, but it cannot stop another administrator who has full control of the site.

= Can I add an extra password? =

Yes, under Settings > Access. You can also define `KOVALENKO_ADMIN_CHANGE_AUDIT_ACCESS_PASSWORD` in `wp-config.php`. After 5 wrong tries the screen locks for 15 minutes, and every wrong try is logged.

= I lost access to the log. How do I get it back? =

If the owner account is deleted or loses administrator rights, the next administrator who opens the dashboard becomes the owner. The current owner can hand the log over to you under Settings > Access. With WP-CLI you can make a user the owner with `wp option update kovalenko_admin_change_audit_owner_user_id $(wp user get USERNAME --field=ID)`, reset it with `wp option delete kovalenko_admin_change_audit_owner_user_id`, or remove the extra password with `wp option delete kovalenko_admin_change_audit_access_password_hash`.

= Which timezone is used? =

By default the site timezone from Settings > General. You can choose a different one in ChangeTrail's settings. It is used for log times, date filters, exports and the nightly cleanup.

= How does it tell devices apart when everyone shares one account? =

Each browser that opens the login page or the dashboard gets a random device cookie (`kovalenko_admin_change_audit_device`, HttpOnly, kept for two years). Every log entry stores that device ID, a short one-way hash of the WordPress login session (never the session token itself) and the browser's user agent, shown as browser and operating system.

By default a small script in wp-admin also reads, once per login session, a few device details: screen size and pixel ratio, colour depth, device timezone, language, CPU cores, memory, graphics card (WebGL renderer), touch support and platform. These are stored with a hash in the device list, so a computer is recognized as "probably the same as" a known one even after its cookies are cleared. You can turn this off under Settings > What to log > Device fingerprint.

The first time a user is seen on a device, a "New device" entry is logged. Click **Name this device** next to any entry (or use the **People & devices** tab) to say who uses it, for example person "Olena" and device "office MacBook", and pick a colour. One person can have several devices. The log can be filtered by person or by device, and the names are used in the CSV export.

= Why did the IP address show a Cloudflare server? =

Behind Cloudflare, the connection to your server comes from a Cloudflare address, not from the visitor. Since 3.1, when a request really comes from one of Cloudflare's published IP ranges (bundled in the plugin, nothing is downloaded), ChangeTrail logs the visitor address from the `CF-Connecting-IP` header and keeps the Cloudflare address as technical detail. Requests from anywhere else keep using the connection address, so the header cannot be faked. For your own load balancer or proxy, choose "Automatic plus my own trusted proxies" under Settings > Network and list its addresses; `X-Forwarded-For` is then read only from those. Entries written before 3.1 keep the address they had and are marked "Cloudflare server, not the visitor".

= How are long changes stored? =

Values longer than 256 characters or with several lines (post content, custom CSS, JSON settings) are not stored in full. ChangeTrail compares the old and new value when the change happens and stores only the changed lines with three lines of context, capped at about 12 KB per field. Very long single lines, such as minified CSS or HTML, are split at `;`, `{`, `}`, `,` and tags first, so a one-line stylesheet still shows the one rule that changed. Older entries that still hold the full before and after text are shown as a diff too.

= Is the device data personal data? =

It can be, so ChangeTrail discloses it in the suggested privacy policy text, includes it in the personal data export, and removes it with the personal data eraser (log entries lose their device link, and devices used only by that person are deleted). Deleting the plugin removes the device list too, unless you chose to keep the data.

= Does it slow down my site? =

ChangeTrail writes one small database row per action and does nothing on normal front-end page views. Custom fields changed by anonymous visitors, such as view counters, are ignored.

= Does it send data anywhere? =

No. Everything stays in your WordPress database.

= What happens when I delete the plugin? =

By default the log table, the device list and the settings are removed. Turn on "Keep the log and settings" under Settings > Uninstall to keep them.

== Screenshots ==

1. The activity log with views, filters, search, person/device column and before/after details.
2. The People & devices tab: say who uses each computer, pick a colour, or forget a device.
3. Settings: retention, timezone, what to log, who can open the log, owner and extra password.

== Changelog ==

= 3.2.1 =

* Fixed a fatal error during the database index upgrade on hosts that disable the PHP function `ignore_user_abort()`.

= 3.2.0 =

* New: "Who uses this device?" is now required. When ChangeTrail is opened on a computer that has no person or name yet, the page shows only this dialog (person, device name, colour) – no tabs, log entries, filters or device data are sent to the browser, so hiding the dialog with CSS or developer tools shows nothing. The dialog has no Cancel or close button; both the person and the device name are required. After saving, the log opens as usual. Devices that already have a person or a name open the log directly.
* New: until the device is registered, the CSV export, the "Name this device" request, saving devices and settings, forgetting a device and deleting the log are refused as well.
* New: code snippet plugins are logged – Code Snippets, WPCode (Insert Headers and Footers by WPCode, including its site-wide header, body and footer boxes), the older Insert Headers and Footers, Header Footer Code Manager and Simple Custom CSS and JS. Snippets created, changed, activated, deactivated, trashed, restored and deleted each get an entry with the snippet title and ID, its type (PHP, JS, CSS, HTML), location, active state and a before/after diff of the code; changes to these plugins' settings are logged too. The entries are under "Plugins & themes", can be filtered by type ("Code snippet created", "Code snippet changed", …) and are in the CSV export. Each integration loads only while its plugin is active. Snippet post types are no longer also logged as ordinary posts.
* New: Settings > "New devices" – "Ask who uses a new device" (on by default) turns this off. Sites can also turn it off with `define( 'KOVALENKO_ADMIN_CHANGE_AUDIT_DEVICE_GATE', false );` in wp-config.php or the `kovalenko_admin_change_audit_device_gate` filter, for example when a browser cannot keep the device cookie.

= 3.1.1 =

* New: every administrator can open the log by default (log, sessions, people & devices, CSV export and settings). Settings > Access has a new "Who can open the log" choice: "All administrators" (default, also after updating) or "Only the owner" (the previous behaviour). Only the owner can change access settings, the owner and the extra password; changes of the access mode are logged. Editors and other roles still have no access.
* New: a "View logs" link next to "View details" on the Plugins screen opens the log directly, also when the toolbar link is turned off. It is shown to everyone who can open the log; with "Only the owner", other administrators see which account can open it. The toolbar link follows the same rules.
* Changed: the "Settings" link under the plugin name was replaced by the "View logs" link.
* Fixed: on large logs (hundreds of thousands of entries) the log screen, and especially "Full history" and the Sessions view, could take 10–20 seconds and tie up the server. The Sessions view now finds sessions page by page through an index and links pages with "Newest" / "Older sessions" instead of page numbers, so it never groups or counts the whole log; the activity type counts are cached and only new entries are counted; "Used a new device is shown once" no longer runs a subquery for every entry.
* Database: three indexes are replaced by wider ones – (object type, object ID, date), (session, date) and (user, username) – in a single one-time update. Entries are not changed.

= 3.1.0 =

* New: name devices right from the log. A "Name this device" button opens a small form for the person, the device name and a colour; the name then replaces the device code everywhere (log, filters, CSV export, "probably the same as" notes).
* New: people. Assign several devices to one person; the log gets a person filter and a coloured initials avatar per person.
* New: a notice on the log lists how many recently used devices still have no name.
* New: compact diffs. Long or multi-line values are stored as a unified diff of the changed lines (3 lines of context, line numbers, at most about 12 KB) instead of two full copies, and shown GitHub-style with red removals, green additions, highlighted words and a "+N −M" summary. Minified CSS/HTML is split at ; { } , and tags. Older entries with full before/after text are diffed when displayed.
* New: post content changes are compared as raw HTML, so edits inside <style> blocks and markup are visible.
* New: the real visitor IP behind Cloudflare. CF-Connecting-IP is used only when the request comes from Cloudflare's published ranges; X-Forwarded-For only from proxies you list under Settings > Network. The proxy address is stored as technical detail and included in the CSV and personal data exports.
* New: "Sessions" view. A List / Sessions switch next to the filters (remembered per user) groups the log by login session: one collapsible row per session with the person or device, browser, account, time range (for example 10:33–10:42), number of changes and IP address. Pagination counts sessions; filters and search work inside sessions. The CSV export is unchanged.
* New: repeated logins from the same device within 5 minutes are shown as one "logged in ×4" row in both views.
* New: "Used a new device" is shown once per device, and a "Hide device events" option hides device entries entirely.
* New: entries without a logged-in user are labelled "Customer (guest)", "System" with a WP-CLI or WP-Cron tag, or "Unknown visitor" for failed logins.
* Changed: each row is simpler. The session, device ID, fingerprint, proxy and raw user agent are behind one "Technical details" toggle; the row shows only the browser and operating system.
* Changed: the Devices tab is now People & devices.
* Changed: long JSON values are pretty-printed before diffing.
* Database: new columns `proxy_ip` (log) and `person`, `color` (devices), and an index on the session hash. Existing data is kept.

= 3.0.0 =

* New: redesigned log screen built from standard WordPress parts: list table with views, search, user/type/date filters, sortable columns, pagination, Screen Options and before/after details (long text uses the WordPress revisions diff).
* New: Settings tab with retention period (7 days to forever), timezone, activity types, ignored post types and custom fields, owner transfer, extra password, unlock duration, owner-only toolbar link and uninstall behaviour.
* New: logs failed logins, new and deleted users, and role, email and password changes.
* New: logs plugin and theme installs and updates (with versions), theme switches and deletions, and WordPress core updates.
* New: logs changes to key site settings.
* New: device identification on every entry: a device cookie, a short hash of the login session, the browser and operating system, and an optional device fingerprint. Includes a Devices tab (rename, forget), a device filter, "New device" entries, "probably the same as" matching and device columns in the CSV export.
* New: each user and device gets its own soft colour in the log and the Devices tab, so the same person or computer is easy to spot.
* New: CSV export of the whole log or the current filter, and a "Delete all log entries" button.
* New: personal data exporter and eraser, privacy policy text and an uninstall routine.
* New: structured log entries (type, object and username are stored separately). Existing entries are converted in the background.
* Security: the extra password locks after 5 wrong tries for 15 minutes, every wrong try is logged, and an unlock now lasts only for the current login session.
* Security: values are cut to 2 KB and fields that look like passwords or keys are hidden. Changes made by anonymous visitors to custom fields are ignored.
* Fix: deleting a plugin is now logged (the previous hook never fired).
* Fix: permanently deleting an item from the trash is now logged.
* Changed: the log address is now `tools.php?page=changetrail`. Old private addresses redirect to it.
* Changed: when no timezone was chosen before, existing sites keep America/Edmonton. New sites use the site timezone.
* Changed: an "Activity logs" toolbar link is shown only to the log owner (on by default, can be turned off in Settings). The activation notice was removed, so nothing points other users to the log.
* Removed: header banner, statistics cards, auto-refresh and the AJAX endpoint.
* Removed: the one-time import from the earlier "WP Activity Logger" plugin.

= 2.8.1 =

* Import settings from the earlier WP Activity Logger plugin once: access URL slug, owner account, extra password, notice preference, and timezone. Existing values in this plugin are never overwritten.
* Honor the WP_ACTIVITY_LOGGER_ACCESS_PASSWORD constant as a read-only fallback when KOVALENKO_ADMIN_CHANGE_AUDIT_ACCESS_PASSWORD is not defined.
* Show an owner-only notice when the earlier plugin is still active, because both would log every event twice.
* Remove scheduled cleanup events and unlock sessions left behind by the earlier plugin.
* Keep the existing owner account when the plugin is re-activated, but only while that account still exists and has access; otherwise ownership moves to the user who activates it (or the next administrator).

= 2.8.0 =

* Log custom field, SEO field, ACF field, and featured image changes with readable before-and-after details instead of the generic fallback message.
* Log category and tag changes on posts with human-readable term names.
* Aggregate all custom field changes from a single save into one log entry instead of one row per field.

= 2.7.0 =

* Add expandable before-and-after change details for post and page updates in the activity log viewer.
* Store structured log details in the database for newly recorded content updates.
* Add a schema upgrade path for the new log details column.

= 2.6.3 =

* Rename the public plugin to a more distinctive WordPress.org-ready brand and slug.
* Replace the old wp_* technical prefix with a unique plugin-specific prefix across declarations, hooks, and stored keys.
* Limit activation guidance notices to the plugin list and the dedicated log screen.

= 2.6.2 =

* Harden the activity log queries so every dynamic value uses a $wpdb->prepare() placeholder.
* Require WordPress 6.2+ for identifier (%i) placeholder support.

= 2.6.1 =

* Prepare the plugin for WordPress.org distribution.
* Remove the private auto-update flow from the public release build.
* Add WordPress.org-compatible readme and deployment packaging workflow.
* Add configurable timezone support with America/Edmonton as the default.

= 2.6 =

* Improve actor labels and log viewer clarity.
* Preserve Edmonton-based timestamps and filtering behavior.

== Upgrade Notice ==

= 3.2.1 =

Fixes a fatal error during the database index upgrade on some PHP hosts.

= 3.2.0 =

Each new computer must say who uses it before the log opens (named devices are not asked). Code snippets in Code Snippets, WPCode, Header Footer Code Manager and Simple Custom CSS and JS are now logged with a code diff.

= 3.1.1 =

All administrators can now open the log (the owner can limit it under Settings > Access). Adds a "View logs" link on the Plugins screen and makes the log fast on large sites. Updates three database indexes once.

= 3.1.0 =

Name devices and people right from the log, review activity grouped by session, see compact diffs of long changes, and log the real visitor IP behind Cloudflare. Existing entries are kept.

= 3.0.0 =

New native WordPress log screen and settings, more activity types, CSV export, retention setting and stronger access protection. The log address changes to Tools > ChangeTrail (old links redirect). If you use an extra password, you will be asked for it once after updating.

= 2.6.3 =

This release renames the plugin for WordPress.org review and replaces the old technical prefixes with a unique plugin-specific prefix.

= 2.6.2 =

This release hardens the database queries and now requires WordPress 6.2 or newer.

= 2.6.1 =

This release removes the private updater and aligns the public package with WordPress.org distribution requirements.
