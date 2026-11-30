"""The ``codepulse`` command.

Deliberately no ``--key`` flag: a key passed on the command line lands in shell history and
in the process list, where other users on the box can read it. It comes from the environment
or from codepulse.json, and nothing here ever prints it back.
"""

import json
import sys

from .client import CodePulseClient
from .config import CONFIG_FILE, load_config, require_key
from .errors import ActivationRefused, CodePulseError
from .redact import scrub
from .report import SEVERITY_ORDER, exit_code_for, format_findings
from .scan import run_scan

VERSION = "1.0.0"

USAGE = """
codepulse {version} — upload this project to Code Pulse for analysis, no Git credentials needed.

Usage
  codepulse scan [options]        collect, upload, wait for findings
  codepulse activate [options]    check the key and show what the account can do
  codepulse preview [options]     list what WOULD be uploaded; sends nothing
  codepulse status <scan-id>      fetch the findings of an earlier scan

Options
  --path <dir>        project directory (default: the current directory)
  --project <name>    project name reported to Code Pulse (default: pyproject.toml name)
  --url <base>        Code Pulse base URL (default: https://project-estimate.code-pulse.ai)
  --exclude <glob>    extra gitignore-syntax pattern to skip; repeatable
  --truncate          if the project exceeds the scan limits, upload as much as fits
  --no-wait           upload and exit without waiting for findings
  --json              print machine-readable JSON instead of text
  --limit <n>         show at most n findings (0 = all, default 50)
  --fail-on <sev>     exit 1 if any finding is this severity or worse
                      ({severities} | none; default none)
  --no-color          plain output
  -h, --help          this message
  -V, --version       print the version

The key
  Set CODEPULSE_KEY in the environment, or put {{"key": "cp_ext_..."}} in {config_file}
  and add that file to .gitignore. Create a key in your Code Pulse portal; it is shown once.
  There is no --key flag on purpose: it would be visible in your shell history.
""".format(version=VERSION, severities=" | ".join(SEVERITY_ORDER), config_file=CONFIG_FILE).strip()


def parse_args(argv):
    flags = {"exclude": []}
    positional = []
    i = 0
    while i < len(argv):
        arg = argv[i]

        def take():
            nonlocal i
            i += 1
            if i >= len(argv):
                raise CodePulseError("%s needs a value." % arg, code="bad_usage")
            return argv[i]

        if arg == "--path":
            flags["path"] = take()
        elif arg == "--project":
            flags["project"] = take()
        elif arg == "--url":
            flags["url"] = take()
        elif arg == "--exclude":
            flags["exclude"].append(take())
        elif arg == "--truncate":
            flags["truncate"] = True
        elif arg == "--no-wait":
            flags["no_wait"] = True
        elif arg == "--dry-run":
            flags["dry_run"] = True
        elif arg == "--json":
            flags["json"] = True
        elif arg == "--limit":
            value = take()
            try:
                flags["limit"] = int(value)
            except ValueError:
                raise CodePulseError("--limit needs a number, not %r." % value, code="bad_usage")
        elif arg == "--fail-on":
            flags["fail_on"] = take()
        elif arg == "--no-color":
            flags["no_color"] = True
        elif arg in ("-h", "--help"):
            flags["help"] = True
        elif arg in ("-V", "--version"):
            flags["version"] = True
        elif arg.startswith("-"):
            raise CodePulseError('Unknown option %s. Run "codepulse --help".' % arg, code="bad_usage")
        else:
            positional.append(arg)
        i += 1
    return flags, positional


def main(argv, out=None, err=None, cwd=None, client=None, env=None):
    out = out or (lambda s: sys.stdout.write("%s\n" % s))
    err = err or (lambda s: sys.stderr.write("%s\n" % s))
    flags, positional = parse_args(argv)

    if flags.get("help") or (not positional and not flags.get("version")):
        out(USAGE)
        return 0
    if flags.get("version"):
        out(VERSION)
        return 0

    command = positional[0]
    config = load_config(flags=flags, cwd=cwd, env=env)
    # Progress goes to stderr so `--json` on stdout stays pipeable.
    log = (lambda line: None) if flags.get("json") else err
    colour = False if flags.get("no_color") else None
    limit = flags["limit"] if "limit" in flags else 50

    def make_client():
        if client is not None:
            return client
        key = require_key(config)
        return CodePulseClient(key=key, base_url=config.base_url, version=VERSION, project=config.project)

    if command == "activate":
        data = make_client().activate()
        if flags.get("json"):
            out(json.dumps(data, indent=2))
        else:
            out("Key accepted for %s." % (data.get("project") or config.project))
            out("  platform:     %s" % data.get("platform"))
            out("  products:     %s" % (", ".join(data.get("products") or []) or "none"))
            out("  capabilities: %s" % (", ".join(data.get("capabilities") or []) or "none"))
            out("  can scan:     %s" % ("yes" if data.get("can_scan") else "no"))
        return 0 if data.get("can_scan") else 1

    if command in ("scan", "preview"):
        result = run_scan(
            config,
            version=VERSION,
            log=log,
            wait=not flags.get("no_wait"),
            dry_run=command == "preview" or flags.get("dry_run", False),
            client=None if command == "preview" else make_client(),
        )

        if result.dry_run:
            if flags.get("json"):
                out(json.dumps({
                    "file_count": len(result.collected.files),
                    "total_bytes": result.collected.total_bytes,
                    "truncated": result.collected.truncated,
                    "files": [f["path"] for f in result.collected.files],
                    "skipped": result.collected.skipped,
                    "redactions": result.collected.redactions,
                }, indent=2))
            else:
                out("Would upload:")
                for f in result.collected.files:
                    out("  %s" % f["path"])
                out("")
                out("%d files, %.2f MB. Nothing was sent." % (
                    len(result.collected.files), result.collected.total_bytes / 1024.0 / 1024.0))
            return 0

        if flags.get("no_wait"):
            if flags.get("json"):
                out(json.dumps(result.submitted, indent=2))
            else:
                out("Scan %s queued. Fetch it later with: codepulse status %s" % (
                    result.submitted.get("scan_id"), result.submitted.get("scan_id")))
            return 0

        if flags.get("json"):
            out(json.dumps(result.scan, indent=2))
        else:
            out(format_findings(result.scan, colour=colour, limit=limit))
        return exit_code_for(result.scan, flags.get("fail_on"))

    if command == "status":
        if len(positional) < 2:
            raise CodePulseError("Which scan? Usage: codepulse status <scan-id>", code="bad_usage")
        scan = make_client().get_scan(positional[1])
        if flags.get("json"):
            out(json.dumps(scan, indent=2))
        else:
            out("Scan %s: %s" % (positional[1], scan.get("status")))
            out(format_findings(scan, colour=colour, limit=limit))
        return exit_code_for(scan, flags.get("fail_on"))

    err('Unknown command "%s".' % scrub(command))
    err("")
    err(USAGE)
    return 2


def run(argv=None, **io):
    """Entry point: turns expected failures into a clean message."""
    argv = sys.argv[1:] if argv is None else argv
    err = io.get("err") or (lambda s: sys.stderr.write("%s\n" % s))
    try:
        return main(argv, **io)
    except ActivationRefused as error:
        # The server's own words, which say what to do about it.
        err("")
        err("Code Pulse refused this key: %s" % scrub(error.message))
        err("")
        return 3
    except CodePulseError as error:
        err("")
        err(scrub(error.message))
        if error.hint:
            err("")
            err(scrub(error.hint))
        err("")
        return 1
    except KeyboardInterrupt:
        err("")
        err("Stopped.")
        return 130


def console_main():
    sys.exit(run())


if __name__ == "__main__":
    console_main()
