# Code Pulse for WordPress

A WordPress plugin that sends your theme and plugin source to Code Pulse for analysis. No
GitHub, Bitbucket or Azure credential is involved — an administrator pastes a key from the
Code Pulse portal and presses **Scan now**.

Requires WordPress 5.8+ and PHP 7.4+.

## Install

The plugin lives in the `codepulse/` directory here.

**By upload:**

```bash
cd extensions/wordpress
zip -r codepulse.zip codepulse
```

Then in wp-admin: **Plugins → Add New → Upload Plugin**, choose `codepulse.zip`, install,
activate.

**By copy**, if you have shell access to the site:

```bash
cp -r extensions/wordpress/codepulse /path/to/wp-content/plugins/codepulse
wp plugin activate codepulse     # or activate it in wp-admin
```

## Where the key goes

**Tools → Code Pulse** → paste the key in **Extension key** → **Save settings**.

Create the key in your Code Pulse portal under **Extensions**. It is shown exactly once;
Code Pulse stores only a hash of it. If you lose it, create a new one and revoke the old.

The key is stored in the `codepulse_key` WordPress option. It is:

- never rendered back into the page — the field is always blank, and the screen says only
  "A key is saved"
- never exposed through the REST API (`show_in_rest` is false)
- never written to a log, and scrubbed out of any error message before it is displayed
- removed by **Remove key from this site**, and by uninstalling the plugin

Anyone who can read your database or your `wp-config.php` can read the option, as with any
WordPress secret. **Removing the key here does not revoke it** — revoke it in the portal too
if it may have been seen.

Only users with `manage_options` can see the screen or run anything on it, and every action
is nonce-checked.

## Use

**Tools → Code Pulse**:

| Button | What it does |
|---|---|
| **Check key** | calls `activate`; shows the account, its products, and whether it can scan |
| **Scan now** | activates, collects, uploads, and records the scan |
| **Refresh results** | fetches the current status and findings of the last scan |
| **Remove key from this site** | deletes the stored key |

Findings appear on the same screen in a table: severity, file and line, title, detail and
suggestion. A scan does not finish instantly — the screen shows `Received` or `Analysing`
until it is done, and refreshes itself when you open the page (at most once every 10 seconds,
to stay inside the server's rate limit).

**Choose what to scan** on the same screen: the active theme and its parent, the active
plugins, and the must-use plugins. Narrow it further with gitignore-style patterns in
**Also exclude**.

## What gets uploaded

Text source files from the scopes you ticked, with paths such as
`themes/my-theme/functions.php` and `plugins/acme/acme.php`.

**Never uploaded, and not overridable from the settings screen:**

- **`wp-config.php` and `wp-config-sample.php`** — your database credentials and auth salts
- **WordPress core** — `wp-admin`, `wp-includes`: not your code, and not what you are paying to have analysed
- **`wp-content/uploads`** — your media library
- caches and upgrade/backup directories — `cache`, `upgrade`, `backup`, `wflogs`, `w3tc-config`
- dependency directories — `node_modules`, `vendor`, `bower_components`
- version control — `.git`, `.hg`, `.svn`
- build output — `dist`, `build`, `out`, `.next`, `coverage`, `target`
- lockfiles — `composer.lock`, `package-lock.json`, `yarn.lock`, …
- **anything that could hold a credential** — `.env` and every `.env.*`, `*.pem`, `*.key`,
  `*.p12`, `*.pfx`, `*.jks`, `id_rsa*`, `.npmrc`, `.netrc`, `*credentials*`,
  `service-account*.json`, `secrets.*`
- anything that is not text source — images, fonts, `.mo` files, archives, binaries, any file
  containing a NUL byte
- any file larger than ~200 KB
- **symlinks are never followed**
- anything a `.gitignore` in a scanned directory excludes, or that your **Also exclude**
  patterns match

**Also redacted inside the files that do go up.** Before upload, every file is scanned for
credential-shaped strings, which are replaced with `[REDACTED:<kind>]`: `define('DB_PASSWORD',
'...')` and friends, private key blocks, AWS access key ids, GitHub / Slack / Stripe /
Razorpay / Google / OpenAI tokens, JWTs, `Bearer` tokens, `user:password@host` in connection
URLs, and `$api_key = '...'`-style assignments. Placeholders such as
`put your unique phrase here` and `your-api-key` are left alone. The screen shows a count of
what was redacted on the last scan.

**What leaves your site:** those file paths and contents, your project name (the site title
unless you change it), and the plugin version. Nothing else — no database rows, no user data,
no media, no options.

## Limits

One scan carries at most **2000 files** and **20 MB**, and a key may make **30 requests a
minute**. These are enforced before anything is uploaded. If your site has more source than
that, the scan uploads as much as fits, in a stable alphabetical order, and the screen says it
was truncated — narrow the scope or add exclude patterns to get a complete scan.

A scan of a large site runs inside one admin request. The plugin raises the memory limit and
asks for up to 300 seconds; if your host caps PHP execution time below what the upload needs,
narrow the scope.

## Tests

```bash
php extensions/wordpress/tests/run.php
```

33 tests, no WordPress and no network needed: file collection, ignore rules, `.gitignore`
semantics, the deny policy (including `wp-config.php`), the per-file size limit, symlink
refusal and redaction. A small stub file provides the handful of WordPress functions the
collector touches.

## Known limitations

- Results are fetched when you open the screen or press **Refresh results** — there is no
  background polling via WP-Cron. A scan that takes a few minutes needs one refresh.
- Only one scan is remembered at a time. The history lives in your Code Pulse portal.
- Block themes that ship a compiled `build/` directory will have it skipped, because `build`
  is a build-output directory everywhere else. Add the source directory to the scan instead.
