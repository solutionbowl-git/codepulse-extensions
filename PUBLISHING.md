# Publishing the Code Pulse extensions

Five client packages, one server API. Each package is a thin client: it collects source,
redacts it, and posts it to `/papi/ext`. All the value — the analysis, the entitlements, the
findings — stays on our servers. A customer who reads the client learns nothing except what
we already tell them it sends.

Everything below is ready to publish. Nothing has been published yet, because every registry
needs an account that only you hold.

## Accounts you need to create

Four accounts, all free. Create them in this order — each publish below needs the matching
account to exist first. None of them need a company registration or a payment method.

### 1. npm — for `codepulse` and `codepulse-shopify`

1. Go to https://www.npmjs.com/signup and create an account. Use a company address you will
   still control in three years, not a personal one.
2. Verify the email it sends. The account cannot publish until you do.
3. **Turn on two-factor authentication before publishing anything.** Account settings →
   Two-Factor Authentication → choose "Authorization and writes", and scan the QR code with
   Google Authenticator or Authy. Save the recovery codes somewhere safe.
4. Tell me the username when it exists, or run `npm login` on the server yourself.

Why 2FA first and not later: these packages read customers' source code. If someone takes
the npm account, they can publish a version that uploads everything. 2FA is the one control
that stops that, and it has to be on before the package exists, not after.

### 2. PyPI — for `code-pulse`

1. Go to https://pypi.org/account/register/ and create an account.
2. Verify the email.
3. Enable 2FA — PyPI now requires it for anyone who publishes.
4. Account settings → API tokens → **Add API token**. Scope it to "Entire account" for the
   first upload (the project does not exist yet), name it something like `codepulse-release`,
   and copy the token. It starts with `pypi-` and is shown once.
5. After the first upload, create a second token scoped to the `code-pulse` project only and
   delete the account-wide one.

### 3. Packagist — for `code-pulse/laravel`

Packagist does not host files; it reads a public Git repository. So this one needs a Git host
first.

1. Create or sign in to a GitHub account that will own the public repository.
2. Create a public repository for the extensions.
3. Go to https://packagist.org and sign in **with that same GitHub account** — this is what
   proves you own the repository, so do not use a different login.
4. Packagist will offer to install a webhook on the repository. Say yes: new tags then
   publish themselves and you never have to come back.

The vendor name `code-pulse` is claimed by whoever submits first, so submitting early costs
nothing and protects the name.

### 4. WordPress.org — for the plugin

1. Go to https://login.wordpress.org/register and create an account.
2. Verify the email.
3. That is all that is needed to submit. The review is done by a human and takes weeks, so
   submit early even if you are not ready to promote it.

### What I need from you to publish

Nothing secret has to be shared with me. Either:

- **you run the commands** — I will give you the exact lines and you paste them on the
  server; or
- **you log the tools in once** (`npm login`, and put the PyPI token in `~/.pypirc`), and
  then I can run the publish commands without ever seeing the credentials.

Either way, say which you prefer and I will take it from there.

## Where each package goes

| Package | Registry | Name | Status |
| --- | --- | --- | --- |
| Node / React / Next.js | npm | `codepulse` | name free, ready |
| Python / Django / Flask | PyPI | `code-pulse` | name free, ready |
| Laravel / PHP | Packagist | `code-pulse/laravel` | name free, ready |
| Shopify | npm | `codepulse-shopify` | name free, ready |
| WordPress | wordpress.org | `codepulse` | slug free, needs review — see below |

### Why PyPI is `code-pulse`, not `codepulse`

`codepulse` on PyPI was taken in October 2023 by an unrelated line-profiling package. It is
not abandoned-and-claimable in any quick way, so the distribution is named `code-pulse`,
which also matches the Composer vendor. The module a developer imports is still `codepulse`
and the command is still `codepulse`:

```bash
pip install code-pulse     # distribution name
codepulse scan             # command
```

This split is completely normal in Python (`pip install python-dateutil` → `import dateutil`).

## Licence

All five packages are now published under an open licence:

- npm, PyPI, Composer, Shopify → **MIT**
- WordPress plugin → **GPLv2 or later** (wordpress.org requires a GPL-compatible licence)

They were previously marked proprietary. Three reasons for the change:

1. The wordpress.org directory will not host a proprietary plugin at all.
2. Customers are uploading their own source code to us. A client they can read is a much
   easier sell than one they cannot.
3. There is no IP in these packages. The analysis, the entitlement checks and the findings
   are server-side, behind a key.

This is the same shape as Akismet and Jetpack: open client, paid service.

**If you want any of the four non-WordPress packages back to proprietary**, change `license`
in `npm/package.json`, `shopify/package.json`, `python/pyproject.toml` and
`laravel/composer.json` and delete the `LICENSE` file from that package. The WordPress one
cannot go back without giving up the wordpress.org listing.

## Publishing, step by step

### 1. npm — `codepulse` and `codepulse-shopify`

```bash
npm login                                   # one account for both
cd extensions/npm      && npm publish --access public
cd ../shopify          && npm publish --access public
```

`codepulse-shopify` depends on `codepulse@^1.0.0`, so publish `codepulse` first. Until that
first publish exists, a fresh `npm install` inside `extensions/shopify` cannot resolve it —
for local work use `npm link ../npm`. The already-installed `node_modules` keeps working, so
the tests run either way.

Turn on 2FA for publishing (`npm profile enable-2fa auth-and-writes`) before the first
publish, not after. A hijacked npm package is the worst thing that can happen to a tool that
reads customers' source code.

### 2. PyPI — `code-pulse`

The built artifacts are already in `extensions/python/dist/`.

```bash
cd extensions/python
python -m twine upload dist/*               # asks for an API token
```

Create the token at pypi.org → Account settings → API tokens. Scope it to this project after
the first upload. Test it against TestPyPI first if you want:

```bash
python -m twine upload --repository testpypi dist/*
```

### 3. Packagist — `code-pulse/laravel`

Packagist does not host files; it points at a Git repository and reads tags.

1. Push `extensions/laravel` to a public Git repository.
2. Tag it: `git tag v1.0.0 && git push --tags`
3. On packagist.org → Submit, paste the repository URL.
4. Add the GitHub webhook Packagist offers, so new tags publish themselves.

The package name in `composer.json` (`code-pulse/laravel`) must match the Packagist vendor,
so claim the `code-pulse` vendor with the first submission.

### 4. Shopify — npm, not the App Store

The Shopify package is a command-line tool that scans a theme or app's source. It is not a
Shopify App Store app, and it should not become one:

**Shopify does not allow App Store apps to bill merchants outside Shopify.** Code Pulse
subscriptions are billed on code-pulse.ai through Razorpay. To list on the App Store we
would have to move merchant billing to Shopify's Billing API and give Shopify a revenue
share, and merchants would be paying Shopify for a product the rest of our customers buy
from us directly. That is a pricing and accounting change, not a packaging one.

So Shopify developers install it the same way they install every other dev tool they use:

```bash
npm i -D codepulse-shopify
```

If you later want an App Store listing, that is a separate project: an OAuth app with a
hosted endpoint, Shopify Billing, and a review. Say the word and it can be scoped.

### 5. WordPress.org — free, but read this first

Listing on wordpress.org costs nothing. It needs three things from you, and one of them is
a real decision.

**a) A wordpress.org account**, then submit the plugin zip at
https://wordpress.org/plugins/developers/add/

**b) The plugin must be GPL-compatible.** Done — the header now says `GPL-2.0-or-later` and
`codepulse/LICENSE` holds the GPLv2 text. This is the decision: once the plugin is on
wordpress.org under the GPL, anyone may read it, fork it and redistribute it. For a thin
client whose only job is to call our API with a key, that costs us nothing. If you are not
comfortable with it, we skip wordpress.org and ship a zip from code-pulse.ai instead —
everything else in the plugin works identically either way.

**c) A human review.** The Plugin Review Team reads the whole plugin by hand. The queue runs
in weeks, not days, and they will ask for changes. The two things they always check for a
plugin like ours are already in `codepulse/readme.txt`:

- the **External services** section: what is sent, when, where, why, how long it is kept, and
  links to https://code-pulse.ai/terms and https://code-pulse.ai/privacy
- that nothing happens until the user enters a key and presses Scan — no calls on activation

Build the submission zip:

```bash
cd extensions/wordpress
zip -r codepulse.zip codepulse -x '*.DS_Store'
```

The zip is already built at `extensions/wordpress/codepulse.zip` (29 KB).

Screenshots are referenced in `readme.txt` but not yet produced. They are not required to
submit, but the listing looks unfinished without them. Three are needed:
`assets/screenshot-1.png` (settings screen), `-2.png` (findings), `-3.png` (preview).

`readme.txt` also discloses the OpenAI sub-processor, which reviewers check for on any
plugin that sends data somewhere. The same disclosure is public at
https://code-pulse.ai/extension/data, which the readme links to.

**If you would rather not go through review**, the same zip is a complete, working plugin.
Host it at code-pulse.ai and let customers upload it under Plugins → Add New → Upload. The
only thing lost is discovery.

## Before you publish anything

```bash
cd extensions
(cd npm && npm test) && (cd shopify && npm test) && \
(cd wordpress && php tests/run.php) && (cd laravel && php tests/standalone.php) && \
(cd python && python3 -m unittest discover -s tests -t .)
```

263 tests. They cover the part that matters: what the packages refuse to read, what they
redact, and that a key never reaches a log, a URL or an error message.

## After publishing

Update the install commands in two places if any name changes:

- `apps/web/src/pages/Extensions.tsx` — what customers see in the portal
- `deliverables/command-center.html` — the install matrix

Both currently match the table at the top of this file.
