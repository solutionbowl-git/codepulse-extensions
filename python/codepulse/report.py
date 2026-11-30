"""Turning a scan result into something readable in a terminal or a CI log."""

import os
import sys

from .redact import scrub

SEVERITY_ORDER = ["critical", "high", "medium", "low"]
COLOURS = {"critical": "\033[31;1m", "high": "\033[31m", "medium": "\033[33m", "low": "\033[36m"}
RESET = "\033[0m"


def use_colour(stream=None):
    if os.environ.get("NO_COLOR"):
        return False
    if os.environ.get("FORCE_COLOR"):
        return True
    stream = stream or sys.stdout
    return bool(getattr(stream, "isatty", lambda: False)())


def _plural(n, one, many):
    return "%d %s" % (n, one if n == 1 else many)


def severity_counts(findings):
    counts = {}
    for f in findings:
        sev = f.get("severity")
        counts[sev] = counts.get(sev, 0) + 1
    return counts


def summary_line(findings):
    counts = severity_counts(findings)
    parts = ["%d %s" % (counts[s], s) for s in SEVERITY_ORDER if counts.get(s)]
    return ", ".join(parts) if parts else "no findings"


def format_findings(scan, colour=None, limit=50):
    findings = scan.get("findings") or []
    colour = use_colour() if colour is None else colour
    lines = []

    def paint(sev, text):
        return "%s%s%s" % (COLOURS[sev], text, RESET) if colour and sev in COLOURS else text

    if scan.get("status") == "failed":
        lines.append("The analysis failed on the server. Nothing was reported for this scan.")
        if scan.get("error"):
            lines.append("  %s" % scrub(scan["error"]))
        return "\n".join(lines)

    if not findings:
        return "No findings in %s." % _plural(scan.get("file_count") or 0, "file", "files")

    def sort_key(f):
        sev = f.get("severity")
        idx = SEVERITY_ORDER.index(sev) if sev in SEVERITY_ORDER else len(SEVERITY_ORDER)
        return (idx, str(f.get("file_path") or ""))

    ordered = sorted(findings, key=sort_key)
    shown = ordered[:limit] if limit else ordered

    for f in shown:
        where = "%s:%s" % (f.get("file_path"), f["line_start"]) if f.get("line_start") else f.get("file_path")
        lines.append("")
        lines.append("%s %s" % (paint(f.get("severity"), str(f.get("severity") or "?").upper().ljust(8)), where))
        lines.append("  %s" % scrub(f.get("title")))
        if f.get("detail"):
            lines.append("  %s" % scrub(f["detail"]))
        if f.get("suggestion"):
            lines.append("  -> %s" % scrub(f["suggestion"]))
        if f.get("kind"):
            lines.append("  [%s]" % f["kind"])

    if len(shown) < len(ordered):
        lines.append("")
        lines.append("... and %d more. Run with --limit 0 to see them all." % (len(ordered) - len(shown)))

    lines.append("")
    lines.append("%s in %s: %s" % (
        _plural(len(ordered), "finding", "findings"),
        _plural(scan.get("file_count") or 0, "file", "files"),
        summary_line(ordered),
    ))
    return "\n".join(lines)


def exit_code_for(scan, fail_on):
    """Exit code for CI. ``fail_on`` is a severity: anything at or above it fails the run."""
    if not fail_on or fail_on == "none":
        return 0
    if fail_on not in SEVERITY_ORDER:
        return 0
    threshold = SEVERITY_ORDER.index(fail_on)
    for f in scan.get("findings") or []:
        sev = f.get("severity")
        if sev in SEVERITY_ORDER and SEVERITY_ORDER.index(sev) <= threshold:
            return 1
    return 0
