# Code Pulse Extensions

Client-side packages that let a customer have their code analysed **without giving Code Pulse
a Git credential**. Instead of handing over a GitHub, Bitbucket or Azure token so we can clone
their repository, the customer installs a small package in their own project, pastes a key
from their Code Pulse portal, and the package uploads the project's source for analysis.

| Package | For | Install | Run |
|---|---|---|---|
| [`npm/`](npm/) | Node, React, Next.js | `npm i -D codepulse-scan` | `npx codepulse scan` |
| [`python/`](python/) | Python, Django, Flask, FastAPI | `pip install codepulse-scan` | `codepulse scan` |
| [`wordpress/`](wordpress/) | WordPress sites | upload the plugin zip | **Tools → Code Pulse → Scan now** |
| [`laravel/`](laravel/) | Laravel applications | `composer require code-pulse/laravel` | `php artisan codepulse:scan` |
| [`shopify/`](shopify/) | Shopify themes and apps | `npm i -D codepulse-shopify` | `npx codepulse-shopify scan` |

Each has its own README with the install steps, where the key goes, exactly what is and is
not uploaded, and how to read the output.

## The shared contract

All four talk to the same server API, which is already live and is **not changed by any of
this code**. It is implemented in `apps/api/src/routes/extensionApi.js`.

Base URL: `https://project-estimate.code-pulse.ai` (configurable in every package).
Auth on every call: `Authorization: Bearer cp_ext_<43 url-safe characters>`.

| Call | Body | Success |
|---|---|---|
| `POST /papi/ext/activate` | `{project_name, extension_version}` | `200 {status, data:{project, platform, products[], capabilities[], can_scan}}` |
| `POST /papi/ext/scan` | `{project_name, extension_version, files:[{path, content}]}` | `202 {status, data:{scan_id, status:"received", files}}` |
| `GET /papi/ext/scan/:id` | — | `200 {status, data:{status, file_count, findings[]}}` |

`findings[]` entries are `{kind, severity, file_path, line_start, title, detail, suggestion}`,
severity being `critical`, `high`, `medium` or `low`.

**Refusals.** The server answers these four with a message written for whoever is reading the
output, and every package shows that message **verbatim** — never a stack trace:

| Status | `code` | Means |
|---|---|---|
| `401` | `invalid_key` | the key is not one of ours, or was mistyped |
| `401` | `revoked` | the key was revoked in the portal |
| `403` | `account_suspended` | the customer's account is suspended |
| `402` | `no_active_subscription` | no active plan — the extension is disabled until there is one |

Because the key is re-checked against live entitlements on **every** call, cancelling a
subscription stops every extension immediately. Nothing is cached on the customer's side that
can outlive their plan.

**Limits**, enforced by the server and mirrored client-side so no package ever sends a request
that is going to be refused:

- max **2000 files** per scan
- max **20 MB** of file content per scan (JSON body limit 24 MB)
- **30 requests per minute** per key — which is why polling for findings is every 4 seconds,
  not every 200 ms

## The flow every package follows

1. **Read the key** from the environment or local config. Never from a command-line flag — it
   would land in shell history and the process list.
2. **Activate first, always.** If the key is refused, stop and print the server's message. No
   file is read from disk before this succeeds.
3. **Collect** text source, applying the ignore rules below.
4. **Redact** credential-shaped strings inside the files that are going up.
5. **Enforce the limits locally** — stop with a message naming the largest directories, or
   truncate on request.
6. **Upload**, then **poll** `GET /scan/:id` until `done` or `failed`.
7. **Present** the findings, worst first.

## What is never uploaded

Identical in all four packages:

- dependency directories — `node_modules`, `vendor`, `bower_components`, `Pods`
- version control — `.git`, `.hg`, `.svn`
- build output and caches — `dist`, `build`, `out`, `.next`, `.nuxt`, `coverage`, `target`, `.cache`
- lockfiles — `package-lock.json`, `yarn.lock`, `pnpm-lock.yaml`, `composer.lock`, `Gemfile.lock`, `Cargo.lock`, …
- **anything that could hold a credential** — `.env` and every `.env.*` (including
  `.env.example`), `*.pem`, `*.key`, `*.p12`, `*.pfx`, `*.jks`, `id_rsa*`, `id_ed25519*`,
  `.npmrc`, `.netrc`, `*credentials*`, `service-account*.json`, `secrets.*`
- anything that is not text source — images, fonts, archives, binaries, anything with a NUL byte
- any file larger than ~200 KB
- **symlinks, which are never followed** — a link pointing at `~/.ssh` cannot drag anything in
- everything the project's `.gitignore` excludes, plus `.codepulseignore` (same syntax) and
  the package's own `exclude` setting

Plus, per platform: `wp-config.php`, WordPress core and `wp-content/uploads` (WordPress);
Passport's `oauth-*.key`, `storage/framework` and by default `storage`/`public`/`vendor`
(Laravel); the merchant's `config/settings_data.json` and `.shopify/` (Shopify).

**Redaction** then runs over every file that does go up, replacing credential-shaped strings
with `[REDACTED:<kind>]` while keeping the line readable: private key blocks, AWS access key
ids, GitHub / Slack / Stripe / Razorpay / Google / OpenAI tokens, JWTs, Laravel `base64:` app
keys, `Bearer` tokens, `user:password@host` in connection URLs, `define('DB_PASSWORD', '...')`
and `password = "..."`-style assignments. Obvious placeholders (`changeme`, `your-api-key`,
`${TOKEN}`, `put your unique phrase here`) are left alone so the analysis still makes sense.
Each run reports a count of what it redacted.

This is a safety net. The main defence is that credential files are never read at all.

## The key is a credential

- It is generated with a CSPRNG, and the server stores **only a SHA-256 hash**. The plaintext
  exists exactly once, in the response that creates it.
- **It is shown once.** Lost means create a new one and revoke the old.
- No package ever logs it, prints it, writes it to a file it did not already live in, or puts
  it in a URL. It travels only in an `Authorization` header.
- Every string a package prints — including error messages and findings — is passed through a
  scrubber that turns anything `cp_ext_…`-shaped into `cp_ext_***`.
- No package accepts the key as a command-line flag.

Keys are created and revoked in the customer portal (`POST /papi/extensions`,
`POST /papi/extensions/:id/revoke`), by the account owner only.

## Code layout

`extensions/npm` holds the reference implementation of the shared logic — collection, ignore
rules, limit enforcement, redaction, the API client — and `extensions/shopify` depends on it
rather than copying it. The WordPress and Laravel packages reimplement the same rules in PHP,
because they cannot depend on a Node package; their tests assert the same behaviour so the
three implementations do not drift.

## Tests

None of these need a network, a server or a database:

```bash
cd extensions/npm      && npm test                               #  94 tests
cd extensions/shopify  && npm test                               #  12 tests
cd extensions/python   && python3 -m unittest discover -s tests -t .  #  81 tests
php extensions/laravel/tests/standalone.php                      #  40 tests  (or `composer test` under PHPUnit)
php extensions/wordpress/tests/run.php                           #  37 tests
```

They cover file collection, `.gitignore` semantics, the deny policy, limit enforcement and
truncation, redaction, and — in the two Node packages — the API client and the CLI end to end
against a stubbed `fetch`, including every refusal path.

## Where each package is published

| Directory | Registry | Install |
| --- | --- | --- |
| `npm/` | npm | `npm i -D codepulse-scan` |
| `python/` | PyPI | `pip install codepulse-scan` |
| `laravel/` | Packagist | `composer require code-pulse/laravel` |
| `shopify/` | npm | `npm i -D codepulse-shopify` |
| `wordpress/` | wordpress.org | `code-pulse` &mdash; plugin zip, or the directory listing |

Both the npm and PyPI distributions are called `codepulse-scan` rather than `codepulse`.
On PyPI the plain name was taken in 2023 by an unrelated line-profiling package; on npm it
is blocked by `code-pulse`, an abandoned Angular scaffold published in 2024. Both registries
also refuse names that collapse to an existing one once separators are removed, which rules
out `code-pulse` as well. The module you import and the command you run are unchanged:

```bash
npm i -D codepulse-scan        # distribution name
pip install codepulse-scan     # same name on PyPI

npx codepulse scan             # command, either way
```

The Laravel package is distributed from a read-only split repository,
[solutionbowl-git/codepulse-laravel](https://github.com/solutionbowl-git/codepulse-laravel),
because Packagist cannot read a `composer.json` from a subdirectory. Issues and pull
requests belong here, on the main repository.

The npm, PyPI, Composer and Shopify packages are MIT licensed. The WordPress plugin is
GPLv2-or-later, as wordpress.org requires.
