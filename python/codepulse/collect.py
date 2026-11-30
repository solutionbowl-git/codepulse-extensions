"""Walk a project and decide, file by file, what may be uploaded.

Nothing leaves this module un-redacted, and nothing the deny policy refuses is ever read
into the payload. Symlinks are never followed: a link pointing at ``/etc`` or at a parent
directory must not be able to pull files out of the project tree.
"""

import os

from . import ignore as ignore_mod
from . import redact as redact_mod
from .limits import MAX_FILE_BYTES, MAX_FILES, MAX_TOTAL_BYTES

IGNORE_FILES = (".gitignore", ".codepulseignore")


class Collected:
    def __init__(self):
        self.files = []            # [{"path": str, "content": str}]
        self.total_bytes = 0
        self.skipped = {}          # reason -> count
        self.redactions = {}       # kind -> count
        self.truncated = False

    def skip(self, reason):
        self.skipped[reason] = self.skipped.get(reason, 0) + 1


def _is_probably_binary(data):
    # A NUL byte in the first chunk is the oldest and most reliable binary signal there is.
    return b"\0" in data[:8000]


def collect(root, extra_excludes=(), truncate=False):
    """Collect uploadable files from ``root``.

    Returns a Collected. Raises ValueError when the project is over the server's limits
    and ``truncate`` is False, so the caller can tell the developer rather than silently
    sending half a project.
    """
    root = os.path.abspath(root)
    result = Collected()

    extra = ignore_mod.IgnoreRules(extra_excludes)
    # .gitignore files are collected per directory, each scoped to its own subtree.
    ignore_stack = []
    for name in IGNORE_FILES:
        path = os.path.join(root, name)
        if os.path.isfile(path):
            ignore_stack.append(ignore_mod.load_ignore_file(path))

    candidates = []

    for dirpath, dirnames, filenames in os.walk(root, followlinks=False):
        rel_dir = os.path.relpath(dirpath, root)
        rel_dir = "" if rel_dir == "." else rel_dir.replace("\\", "/")

        # Prune denied and ignored directories in place so we never descend into them.
        keep = []
        for d in dirnames:
            rel = "%s/%s" % (rel_dir, d) if rel_dir else d
            if ignore_mod.is_denied_dir(d):
                result.skip("excluded by policy")
                continue
            if os.path.islink(os.path.join(dirpath, d)):
                result.skip("symlink")
                continue
            if any(rules.ignores(rel, is_dir=True) for rules in ignore_stack) or extra.ignores(rel, is_dir=True):
                result.skip("ignored")
                continue
            keep.append(d)
        dirnames[:] = keep

        # A nested .gitignore applies to its own subtree.
        for name in IGNORE_FILES:
            if name in filenames and rel_dir:
                ignore_stack.append(ignore_mod.load_ignore_file(os.path.join(dirpath, name), base=rel_dir))

        for f in filenames:
            rel = "%s/%s" % (rel_dir, f) if rel_dir else f
            full = os.path.join(dirpath, f)

            if os.path.islink(full):
                result.skip("symlink")
                continue
            if ignore_mod.deny_reason(rel):
                result.skip("excluded by policy")
                continue
            if not ignore_mod.looks_like_text(rel):
                result.skip("not a text source file")
                continue
            if any(rules.ignores(rel) for rules in ignore_stack) or extra.ignores(rel):
                result.skip("ignored")
                continue
            try:
                size = os.path.getsize(full)
            except OSError:
                result.skip("unreadable")
                continue
            if size > MAX_FILE_BYTES:
                result.skip("larger than 200 KB")
                continue
            candidates.append((rel, full, size))

    # Stable order so a truncated run is reproducible, and so diffs between runs are small.
    candidates.sort(key=lambda c: c[0])

    for rel, full, _size in candidates:
        if len(result.files) >= MAX_FILES:
            result.truncated = True
            break
        try:
            with open(full, "rb") as fh:
                raw = fh.read()
        except OSError:
            result.skip("unreadable")
            continue
        if _is_probably_binary(raw):
            result.skip("not a text source file")
            continue
        text = raw.decode("utf-8", errors="replace")
        text, counts = redact_mod.redact(text)
        for kind, n in counts.items():
            result.redactions[kind] = result.redactions.get(kind, 0) + n
        size = len(text.encode("utf-8"))
        if result.total_bytes + size > MAX_TOTAL_BYTES:
            result.truncated = True
            break
        result.files.append({"path": rel, "content": text})
        result.total_bytes += size

    if result.truncated and not truncate:
        raise ValueError(
            "This project is over the upload limit (%d files / %d MB). "
            "Narrow it with --exclude, or pass --truncate to send the first %d files."
            % (MAX_FILES, MAX_TOTAL_BYTES // 1024 // 1024, len(result.files))
        )

    return result
