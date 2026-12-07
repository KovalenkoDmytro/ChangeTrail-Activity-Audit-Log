# ChangeTrail – Activity & Audit Log

ChangeTrail is a free WordPress plugin that keeps a private log of important changes on your site. It shows you who changed what and when, so you always know what happened on your site, even when several people work on it.

## Who it's for

- **Site owners** who want to know what changes are being made on their site.
- **Agencies and freelancers** who manage client sites and need a clear history of client and team activity.

## What it does

- Records logins, logouts and failed login attempts.
- Records new and deleted users, and role, email and password changes.
- Records when posts and pages are created, edited, trashed, restored or deleted, with a clear before-and-after view.
- Records plugin and theme installs, updates, activations and deletions, and WordPress updates.
- Records changes to key site settings, such as the site address or admin email.
- Shows which computer and browser did it on every entry (device cookie, login session, browser and an optional device fingerprint), so people sharing one account and one office IP can be told apart. Devices can be named in the **Devices** tab.
- Shows everything under **Tools > ChangeTrail** in a list that looks like the rest of WordPress, with search and filters.
- Only administrators can open the log (or, if you choose, only the log owner), and you can add an extra password.
- Lets you choose how long to keep entries, export them to CSV, or delete them.

## Privacy

ChangeTrail works fully inside your WordPress site. It doesn't need an account and doesn't send your data to any outside service. It works with the WordPress personal data export and erase tools. To tell devices apart it stores a device cookie, a short hash of the login session, the browser user agent and (unless turned off in Settings) a few device details such as screen size, graphics card and timezone; all of this is listed in the suggested privacy policy text.

## Where to get it

- **WordPress.org:** [wordpress.org/plugins/kovalenko-admin-change-audit](https://wordpress.org/plugins/kovalenko-admin-change-audit/). You can also install it right from your dashboard: go to **Plugins > Add New** and search for "ChangeTrail".
- **GitHub:** [github.com/KovalenkoDmytro/ChangeTrail-Activity-Audit-Log](https://github.com/KovalenkoDmytro/ChangeTrail-Activity-Audit-Log)

## Installation

Install and activate ChangeTrail from **Plugins > Add New**, then open **Tools > ChangeTrail** to see your activity log.

## Releasing

Releases to WordPress.org are made with `scripts/release-wordpress-org.sh` (needs `svn` and `rsync`; on macOS `brew install subversion`).

1. Bump `Version:` in `activity-logger-site-owners.php` and `Stable tag:` in `readme.txt` (they must match), update the changelog, commit on `main`.
2. Preview: `scripts/release-wordpress-org.sh --dry-run`. It builds the package, updates the SVN working copy, shows what would be committed and then undoes the local SVN changes.
3. Release: `scripts/release-wordpress-org.sh` (credentials from `.env`: `WPORG_USER`, `WPORG_PASSWORD` = the SVN password from wordpress.org Account & Security). After the summary it asks for confirmation; if `WPORG_PASSWORD` is not set, svn asks for the password.

The script stops if the versions differ or `tags/<version>` already exists, and asks before continuing on a dirty tree or a branch other than `main`. It syncs the built trunk with `rsync --delete`, copies the banner and icons from `wordpress-org-build/assets` to `/assets` (files that exist only in SVN, such as screenshots, are kept) with the right `svn:mime-type`, runs `svn add`/`svn rm`, and copies trunk to `tags/<version>`.

The SVN working copy is `~/svn/kovalenko-admin-change-audit` by default; set `SVN_DIR` to use another folder. `SVN_URL` can point to a test repository. To only build an installable zip without publishing, run `scripts/build-local-zip.sh` (output in `wordpress-org-build/`). The `scripts/` folder is not part of the plugin package.

## License

GPLv2 or later.
