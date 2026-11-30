# Code Pulse for Python

Scan your project with Code Pulse without creating a GitHub, Bitbucket or Azure token.

You install this package, paste one key from your Code Pulse portal, and your code is
analysed through your own subscription. Code Pulse never asks for access to your Git
provider, because the code comes from your machine, not from your repository host.

Works with Django, Flask, FastAPI, scripts, data pipelines — any Python project. Projects
that also ship a front end (templates, JS, CSS) are picked up in the same scan.

## Install

```bash
pip install codepulse-scan
```

The distribution is `codepulse-scan`; the module you import is `codepulse`.
No dependencies. Python 3.8 and newer.

## Use it

```bash
export CODEPULSE_KEY=cp_ext_...     # from your portal, Extensions → Create key
codepulse scan
```

That is the whole setup. Before you ever create an account you can see exactly what would
be sent, which reads nothing from the network:

```bash
codepulse preview
```

### Commands

| Command | What it does |
| --- | --- |
| `codepulse scan` | Collect, upload, wait for findings |
| `codepulse preview` | List what *would* be uploaded. Sends nothing, needs no key |
| `codepulse activate` | Check the key and show what the account can do |
| `codepulse status <id>` | Fetch the findings of an earlier scan |

### Options

```
--path <dir>        project directory (default: the current directory)
--project <name>    project name reported to Code Pulse (default: pyproject.toml name)
--url <base>        Code Pulse base URL
--exclude <glob>    extra gitignore-syntax pattern to skip; repeatable
--truncate          if the project exceeds the scan limits, upload as much as fits
--no-wait           upload and exit without waiting for findings
--json              machine-readable JSON on stdout (progress stays on stderr)
--limit <n>         show at most n findings (0 = all, default 50)
--fail-on <sev>     exit 1 if any finding is this severity or worse
--no-color          plain output
```

## In CI

`--fail-on` turns findings into a build result. Progress goes to stderr, so `--json` on
stdout stays pipeable.

```yaml
# .github/workflows/codepulse.yml
- run: pip install codepulse-scan
- run: codepulse scan --fail-on high
  env:
    CODEPULSE_KEY: ${{ secrets.CODEPULSE_KEY }}
```

Exit codes: `0` clean · `1` findings at or above `--fail-on`, or a usage problem ·
`2` unknown command · `3` the key was refused (revoked, suspended, or no active
subscription).

## What leaves your machine

Only text source files, and only after redaction. Specifically:

**Never read at all**
- `.env` and every `.env.*` variant, including `.env.example`
- private keys and certificates: `*.pem`, `*.key`, `*.p12`, `*.pfx`, `id_rsa`, …
- `local_settings.py`, `settings_local.py`, `credentials*`, `secrets*`, service-account JSON
- dependency and build directories: `.venv`, `venv`, `site-packages`, `__pycache__`,
  `node_modules`, `dist`, `build`, `.git`, …
- lockfiles (`poetry.lock`, `Pipfile.lock`, `uv.lock`, `package-lock.json`, …)
- anything your `.gitignore` excludes
- **symlinks, which are never followed** — a link pointing outside the project cannot pull
  files in

A `!` negation in your `.gitignore` cannot re-enable any of the hard-coded rules above. We
would rather miss a file than upload your private key.

**Redacted before upload**
Anything credential-shaped that is still inside a source file is replaced with
`[REDACTED:…]` before it enters the payload: AWS keys, GitHub/Slack/Stripe/Razorpay/Google/
OpenAI keys, `django-insecure-…` secret keys, JWTs, `Bearer` headers, passwords inside
database URLs, and `SECRET_KEY = "…"`-style assignments. Placeholders such as `changeme`,
`os.environ["X"]` or `${TOKEN}` are left alone, because hiding them would tell you nothing.

Every run prints what it skipped and what it redacted, so you never have to guess.

**Limits** — 2000 files, 20 MB, 200 KB per file. Over any of these the run stops and tells
you, unless you pass `--truncate`.

## Your key

A key is shown once, when you create it. It works only while your subscription is active,
and you can revoke it from the portal at any time — a revoked key stops working on its next
call.

Keep it in the environment (`CODEPULSE_KEY`) or in `codepulse.json`:

```json
{ "project": "acme-store", "exclude": ["docs/", "fixtures/"] }
```

If you put the key in that file, add `codepulse.json` to `.gitignore`. The CLI checks and
warns you loudly if you have not.

There is deliberately **no `--key` flag**: a key on the command line ends up in your shell
history and in the process list, where other users on the machine can read it. The key is
sent only as an `Authorization: Bearer` header, never in a URL, and it is scrubbed out of
every message this tool prints — including tracebacks.

## Use it from Python

```python
from codepulse import load_config, run_scan, format_findings, __version__

config = load_config()
result = run_scan(config, version=__version__, log=print)
print(format_findings(result.scan))
```

## Licence

MIT. See [LICENSE](LICENSE).
