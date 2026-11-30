# Code Pulse for Shopify

Analyse a Shopify theme or app with Code Pulse. No GitHub, Bitbucket or Azure credential is
involved — you give it a key from your Code Pulse portal and point it at your source.

Requires **Node 20 or newer**.

## What this is, and what it is not

**This is a command-line scanner.** It reads a Shopify theme or app directory on your machine
or in CI, applies the Shopify-specific exclusions below, and runs the same activate → scan →
findings flow as the other Code Pulse extensions.

**This is not an embedded Shopify app.** There is no OAuth here, no app installed on a
merchant's store, no Admin API call, no webhooks and no App Bridge — and none of it is
stubbed out or faked. What an embedded app would add is spelled out at the end of this file,
so the decision to build one can be made on the facts.

The honest consequence: you scan source you can already reach. `shopify theme pull` gets you
a live theme's source in one command, which covers the common case. A merchant installing
something from the App Store and having their live theme scanned without touching a terminal
is what the embedded app would add.

## Install

```bash
cd extensions/shopify
npm install        # links the shared scanner from ../npm
npm link           # optional: puts `codepulse-shopify` on your PATH
```

> Published on npm as [`codepulse-shopify`](https://www.npmjs.com/package/codepulse-shopify).
> It depends on [`codepulse-scan`](https://www.npmjs.com/package/codepulse-scan) for the
> scanning core, so that the two never drift apart.

## Where the key goes

```bash
export CODEPULSE_KEY=cp_ext_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

or in `codepulse.json` in the project directory:

```json
{ "key": "cp_ext_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx" }
```

Create the key in your Code Pulse portal under **Extensions**. It is shown exactly once. If
you put it in `codepulse.json`, add that file to `.gitignore` — the tool checks and warns you
if you have not. There is deliberately no `--key` flag: it would land in your shell history.

## Use

```bash
# a theme
shopify theme pull --path ./my-theme
codepulse-shopify scan --path ./my-theme

# an app repository
codepulse-shopify scan --path ./my-app

codepulse-shopify activate              # check the key
codepulse-shopify preview --path ./x    # list what would be uploaded; sends nothing
codepulse-shopify status 42             # findings from an earlier scan
```

Options are the same as the Node CLI: `--path`, `--project`, `--url`, `--exclude`,
`--truncate`, `--no-wait`, `--json`, `--limit`, `--fail-on`, `--no-color`.

Exit codes: `0` success, `1` an error you can fix, `2` wrong command, `3` the server refused
the key.

## What gets uploaded

The tool works out what it is looking at:

| It finds | It calls it | Name taken from |
|---|---|---|
| `layout/theme.liquid` or `config/settings_schema.json` | **theme** | `theme_name` in the settings schema |
| `shopify.app.toml` or `shopify.web.toml` | **app** | `name =` in that file |
| neither | **unknown** | the directory name |

For a **theme**, that means `.liquid` layouts, templates, sections and snippets, the JSON
templates and locales, `config/settings_schema.json`, and the theme's own JS and CSS in
`assets/`.

**Never uploaded from a theme:**

- **`config/settings_data.json`** — the merchant's saved theme settings. It is not theme
  code, and in the wild it holds third-party API keys, tracking ids and pasted script tags.
- `.shopify/` — the Shopify CLI's local state
- `assets/*.min.js`, `*.min.css`, `*.bundle.js`, `*.map` — generated from source we already send
- images, fonts and other binaries in `assets/`

**Never uploaded from an app:**

- `shopify.app.*.toml` other than `shopify.app.toml` — the CLI's machine-local config, which
  carries a dev store's client id
- `extensions/*/dist/` — built extension bundles
- `.shopify/`

**Never uploaded from either**, by the shared rules:

- dependency directories — `node_modules`, `vendor`
- version control — `.git`
- build output — `dist`, `build`, `.next`, `coverage`
- lockfiles — `package-lock.json`, `yarn.lock`, `pnpm-lock.yaml`, …
- **anything that could hold a credential** — `.env` and every `.env.*`, `*.pem`, `*.key`,
  `id_rsa*`, `.npmrc`, `.netrc`, `*credentials*`, `service-account*.json`, `secrets.*`
- anything that is not text source, and any file over ~200 KB
- **symlinks are never followed**
- anything your `.gitignore` excludes, or your `--exclude` patterns match

**Also redacted inside the files that do go up:** credential-shaped strings are replaced with
`[REDACTED:<kind>]` before upload — private key blocks, AWS access key ids, GitHub / Slack /
Stripe / Google / OpenAI tokens, JWTs, `Bearer` tokens, `user:password@host` in URLs, and
`apiKey = "..."`-style assignments. Placeholders are left alone.

**What leaves your machine:** those file paths and contents, your project name, and the
version. No Shopify credential, no Admin API token, no customer or order data — this tool
never talks to Shopify at all.

Run `codepulse-shopify preview --path ./my-theme` to see the exact list before sending
anything.

## Limits

One scan carries at most **2000 files** and **20 MB**, and a key may make **30 requests a
minute**. Enforced before anything is uploaded. A theme is comfortably inside this; a large
app monorepo may not be — narrow it with `--exclude` or use `--truncate`.

## Tests

```bash
cd extensions/shopify && npm test
```

12 tests, no network needed: theme and app detection, naming, the Shopify-specific
exclusions (including `settings_data.json` never leaving), and the CLI end to end against a
stubbed `fetch`, including the refusal path. The shared collection, ignore, limit and
redaction logic is tested in `extensions/npm` — this package reuses it rather than
reimplementing it.

---

## What an embedded Shopify app would add

Not built, and not faked. If the owner wants a merchant-installable app, this is the actual
difference:

1. **OAuth and installation.** A public app registered in the Partner Dashboard, the
   `/auth` and `/auth/callback` routes, HMAC verification of every request from Shopify, the
   offline access token stored per shop, and the mandatory GDPR webhooks
   (`customers/data_request`, `customers/redact`, `shop/redact`).
2. **Reading the theme over the Admin API** instead of from disk: `read_themes` scope, then
   `GET /admin/api/<version>/themes/<id>/assets.json` per file. That is one request per asset
   and is rate limited, so it needs a job queue — it is substantially slower than
   `shopify theme pull`, which is why the CLI route exists first.
3. **An embedded UI** — App Bridge and Polaris inside the Shopify admin, showing activation
   state and the last scan's findings, which is roughly what the WordPress plugin's screen
   does.
4. **A hosted service.** An embedded app has to be a running web service with a public HTTPS
   URL and a per-shop datastore. This CLI has neither, and adding them is a hosting and
   on-call commitment, not just code.
5. **App Store review**, if it is to be publicly listed: privacy policy, data handling
   declarations covering the source we upload, and Shopify's review cycle.

Decisions the owner has to make before any of that starts: public app or custom app for named
merchants; which scopes to request (`read_themes` at minimum); where it is hosted; and how a
Code Pulse key is bound to a shop — either the merchant pastes one, as everywhere else, or
installation provisions one automatically, which means a new server endpoint.
