"""The run itself: activate, collect, upload, wait, report.

Activation comes first and always. If the subscription has lapsed or the key was revoked we
stop there, having read nothing from disk and sent nothing anywhere.
"""

from .client import CodePulseClient
from .collect import collect
from .config import require_key
from .errors import CodePulseError, LimitExceeded


class ScanResult:
    def __init__(self, activation=None, collected=None, scan=None, submitted=None, dry_run=False):
        self.activation = activation
        self.collected = collected
        self.scan = scan
        self.submitted = submitted
        self.dry_run = dry_run


def run_scan(config, version, log=None, wait=True, dry_run=False, client=None):
    log = log or (lambda line: None)

    if getattr(config, "key_is_exposed", False):
        log("! Your key is in codepulse.json and that file is not in .gitignore.")
        log('  Add "codepulse.json" to .gitignore, or move the key to the CODEPULSE_KEY environment variable.')

    # `preview` uploads nothing, so it needs neither a key nor a network: a developer can
    # see exactly what we would send before they ever have an account.
    activation = None
    if not dry_run:
        if client is None:
            key = require_key(config)
            client = CodePulseClient(key=key, base_url=config.base_url, version=version, project=config.project)

        log("Activating %s against %s ..." % (config.project, config.base_url))
        activation = client.activate()
        log("  account: %s  platform: %s" % (activation.get("project") or config.project, activation.get("platform")))
        log("  products: %s" % (", ".join(activation.get("products") or []) or "none"))
        if not activation.get("can_scan"):
            raise CodePulseError(
                "This key is valid but the account has no product that can run a scan.",
                code="cannot_scan",
                hint="Subscribe to a product in your Code Pulse portal, then run the scan again.",
            )

    log("Collecting source from %s ..." % config.root)
    try:
        collected = collect(config.root, extra_excludes=config.exclude, truncate=config.truncate)
    except ValueError as err:
        raise LimitExceeded(
            str(err),
            hint='Narrow what is collected with "exclude" in codepulse.json, or run with --truncate.',
        )

    mb = collected.total_bytes / 1024.0 / 1024.0
    log("  %d files, %.2f MB to upload" % (len(collected.files), mb))
    for reason, count in sorted(collected.skipped.items(), key=lambda kv: -kv[1]):
        log("  skipped %d: %s" % (count, reason))
    if collected.redactions:
        detail = ", ".join("%s x%d" % (k, v) for k, v in sorted(collected.redactions.items()))
        log("  redacted before upload: %s" % detail)
    if collected.truncated:
        log("  ! truncated to fit the scan limits — some files were not uploaded")
    if not collected.files:
        raise CodePulseError(
            "No source files to scan in this directory.",
            code="nothing_to_scan",
            hint="Run it from your project root, or point at the project with --path. "
                 "Check your .gitignore is not excluding everything.",
        )

    if dry_run:
        return ScanResult(activation=activation, collected=collected, dry_run=True)

    log("Uploading ...")
    submitted = client.scan(collected.files)
    log("  scan %s accepted (%s files)" % (submitted.get("scan_id"), submitted.get("files")))

    if not wait:
        return ScanResult(activation=activation, collected=collected, submitted=submitted,
                          scan=dict(submitted, findings=[]))

    state = {"last": None}

    def on_tick(status):
        if status != state["last"]:
            state["last"] = status
            log("  %s ..." % status)

    scan = client.wait_for_scan(submitted.get("scan_id"), on_tick=on_tick)
    scan = dict(scan, scan_id=submitted.get("scan_id"))
    return ScanResult(activation=activation, collected=collected, scan=scan, submitted=submitted)
