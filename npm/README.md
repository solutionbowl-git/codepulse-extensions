# Code Pulse for Node, React and Next.js

Analyse your project with Code Pulse without giving anyone a Git credential. You install this
package, paste a key from your Code Pulse portal, and it uploads your source for analysis.
No GitHub, Bitbucket or Azure token is ever involved, and Code Pulse never clones anything.

Requires **Node 20 or newer**. No runtime dependencies.

## Install

```bash
npm install --save-dev codepulse-scan
```

Or run it without installing:

```bash
npx codepulse scan
```

> **Not published yet.** Until the package name is registered, install it from a checkout:
> `npm install --save-dev /path/to/extensions/npm`, or run it directly with
> `node /path/to/extensions/npm/bin/codepulse.js scan`.

## The key

Create a key in your Code Pulse portal under **Extensions**. It looks like
`cp_ext_` followed by 43 characters, and **it is shown exactly once** — Code Pulse stores only
a hash of it, so if you lose it you create a new one and revoke the old.

Treat it like a password. Put it in your environment:

```bash
export CODEPULSE_KEY=cp_ext_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

or in `codepulse.json` beside your `package.json`:

```json
{
  "key": "cp_ext_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx",
  "project": "my-app",
  "exclude": ["docs/", "*.min.js"]
}
```

If you put the key in `codepulse.json`, **add that file to `.gitignore`**. The CLI checks and
warns you loudly if you have not.

There is deliberately **no `--key` flag**: a key typed on the command line ends up in your
shell history and in the process list, where other users on the machine can read it. The CLI
never prints the key, never writes it to a log, and scrubs anything key-shaped out of its own
error messages.

## Use

```bash
npx codepulse activate    # check the key, see which products the account has
npx codepulse preview     # list exactly what would be uploaded — sends nothing, needs no key
npx codepulse scan        # collect, upload, wait, print findings
npx codepulse status 42   # fetch the findings of an earlier scan
```

Useful options:

| Option | What it does |
|---|---|
| `--path <dir>` | scan another directory (default: the current one) |
| `--project <name>` | the project name reported to Code Pulse (default: your `package.json` name) |
| `--exclude <glob>` | one more gitignore-syntax pattern to skip; repeatable |
| `--truncate` | if the project is over the scan limits, upload as much as fits instead of stopping |
| `--no-wait` | upload and exit; fetch findings later with `codepulse status <id>` |
| `--json` | JSON on stdout, progress on stderr — for scripts |
| `--limit <n>` | show at most n findings (`0` for all; default 50) |
| `--fail-on <sev>` | exit 1 if any finding is `critical`/`high`/`medium`/`low` or worse |
| `--url <base>` | point at a different Code Pulse host (default `https://project-estimate.code-pulse.ai`) |

### In CI

```yaml
- run: npx codepulse scan --fail-on high
  env:
    CODEPULSE_KEY: ${{ secrets.CODEPULSE_KEY }}
```

Exit codes: `0` success, `1` an error you can fix (no key, project too big, bad option) or a
finding at/above `--fail-on`, `2` wrong command, `3` the server refused the key.

## What gets uploaded

Only text source files from your project directory. Run `npx codepulse preview` to see the
exact list before you ever send anything.

**Always excluded, and not overridable:**

- dependency directories — `node_modules`, `vendor`, `bower_components`, `Pods`, …
- version control — `.git`, `.hg`, `.svn`
- build output — `dist`, `build`, `out`, `.next`, `.nuxt`, `.svelte-kit`, `.output`, `coverage`, `target`, caches
- lockfiles — `package-lock.json`, `yarn.lock`, `pnpm-lock.yaml`, `composer.lock`, `Gemfile.lock`, `Cargo.lock`, …
- **anything that could hold a credential** — `.env` and every `.env.*` (including `.env.example`),
  `*.pem`, `*.key`, `*.p12`, `*.pfx`, `*.jks`, `id_rsa*`, `id_ed25519*`, `.npmrc`, `.netrc`,
  `*credentials*`, `service-account*.json`, `secrets.*`
- anything that is not text source — images, fonts, archives, binaries, and any file containing a NUL byte
- any file larger than ~200 KB
- **symlinks are never followed**, so a link pointing at `~/.ssh` cannot drag anything in
- everything your `.gitignore` excludes (plus `.codepulseignore`, same syntax, if you add one)
- anything matched by `exclude` in `codepulse.json` or `--exclude`

**Also redacted inside files that do go up.** Before upload, every file is scanned for
credential-shaped strings and they are replaced with `[REDACTED:<kind>]`, keeping the
surrounding code readable: private key blocks, AWS access key ids, GitHub / Slack / Stripe /
Razorpay / Google / OpenAI tokens, JWTs, `Bearer` tokens, `user:password@host` in connection
URLs, and assignments such as `password = "..."` or `api_key: "..."`. Obvious placeholders
(`changeme`, `your-api-key`, `${TOKEN}`) are left alone so the analysis still makes sense. The
run prints a count of what it redacted.

This is a safety net, not the main defence — the main defence is that credential files are
never read at all.

**What leaves your machine:** the file paths and contents listed above, your project name, and
the extension version. Nothing else — no environment variables, no Git history, no remote URLs.

## Limits

One scan carries at most **2000 files** and **20 MB** of source, and a key may make **30
requests a minute**. These are enforced here, before anything is uploaded, so an oversized
project gets a clear message naming your largest directories rather than a rejected upload.
Narrow it with `exclude`, or use `--truncate` to send what fits (the skipped files are listed).

## Reading the output

Findings are printed worst first:

```
CRITICAL src/db/users.js:42
  SQL injection in getUserByEmail
  The query concatenates the email parameter directly into the statement.
  -> Use a parameterised query
  [security]

3 findings in 184 files: 1 critical, 1 medium, 1 low
```

`--json` gives you the raw `{status, file_count, findings[]}` payload instead.

## Tests

```bash
cd extensions/npm && npm test
```

88 tests, no network and no server needed: file collection, ignore rules, `.gitignore`
semantics, limit enforcement, redaction, the API client against a stubbed `fetch`, and the CLI
end to end including every refusal path.
