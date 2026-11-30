"""What we will and will not walk into, and what counts as a text source file.

Three layers, applied in this order:
  1. hard-coded deny rules  — dependencies, build output, lockfiles, credentials
  2. the project's .gitignore files (plus .codepulseignore, same syntax)
  3. extra ``exclude`` patterns from codepulse.json / --exclude

A hard-coded deny rule cannot be un-ignored by a ``!`` line: we would rather miss a file
than upload someone's private key because their .gitignore had a negation in it.
"""

import os
import re

# Directories we never descend into, matched on the directory's own name at any depth.
DENY_DIRS = {
    # python
    "__pycache__", ".pytest_cache", ".mypy_cache", ".ruff_cache", ".tox", ".nox",
    ".venv", "venv", ".eggs", "site-packages", ".hypothesis",
    # javascript (a Django/Flask app usually ships a front-end too)
    "node_modules", "bower_components", "jspm_packages",
    "dist", "build", "out", ".next", ".nuxt", ".svelte-kit", ".parcel-cache", ".turbo",
    # other ecosystems
    "vendor", "Pods", "target",
    # vcs + tooling
    ".git", ".hg", ".svn",
    ".cache", "coverage", "htmlcov",
    ".idea", ".vscode", ".vs", ".terraform", ".serverless", ".aws-sam",
    "tmp", "temp", "logs",
    # Deliberately NOT denied: `bin`, `env`, `migrations`, `static`. `migrations` are real
    # source worth reviewing, and the project's own .gitignore already covers the rest
    # where they are generated.
}

# Exact filenames we never upload.
DENY_FILES = {
    # lockfiles: large, generated, and tell the analysis nothing the manifest does not
    "poetry.lock", "Pipfile.lock", "pdm.lock", "uv.lock", "conda-lock.yml",
    "package-lock.json", "yarn.lock", "pnpm-lock.yaml", "npm-shrinkwrap.json",
    "composer.lock", "Gemfile.lock", "Cargo.lock", "go.sum",
    # credential files
    ".npmrc", ".netrc", "_netrc", ".pgpass", ".htpasswd",
    "credentials", "credentials.json", "secrets.json", "secrets.yml", "secrets.yaml",
    "id_rsa", "id_dsa", "id_ecdsa", "id_ed25519",
    ".dockercfg",
    # python conventions that hold real credentials
    "local_settings.py", "settings_local.py",
}

# Filename patterns we never upload — anything that is, or might hold, a credential.
DENY_FILE_PATTERNS = [
    re.compile(r"^\.env(\..*)?$", re.I),  # .env, .env.local, .env.production, .env.example
    re.compile(r"^id_(rsa|dsa|ecdsa|ed25519).*", re.I),
    re.compile(r"\.(pem|key|p12|pfx|jks|keystore|ppk|asc|gpg|kdbx)$", re.I),
    re.compile(r"\.(crt|cer|der)$", re.I),
    re.compile(r"(^|[._-])credentials?([._-]|$)", re.I),
    re.compile(r"service[-_]?account.*\.json$", re.I),
    re.compile(r"^\.?secrets?\b", re.I),
    re.compile(r"\.(pyc|pyo|pyd|so|dylib|whl|egg)$", re.I),
]

# Text extensions we are willing to upload. An allowlist, not a blocklist: a new binary
# format should be skipped by default, not uploaded because nobody added it to a list.
TEXT_EXTENSIONS = {
    # python and its neighbours
    "py", "pyi", "pyx", "pxd", "ipynb",
    # web / node (most Python apps ship templates and some JS)
    "js", "jsx", "mjs", "cjs", "ts", "tsx", "vue", "svelte",
    "html", "htm", "jinja", "jinja2", "j2", "twig", "mako",
    "css", "scss", "sass", "less",
    # other backend languages that turn up in the same repo
    "php", "rb", "go", "rs", "java", "kt", "scala", "cs", "sh", "bash", "zsh", "ps1",
    # data / config / docs
    "sql", "graphql", "gql", "proto", "toml", "ini", "cfg", "conf",
    "yml", "yaml", "json", "xml", "md", "rst", "txt", "csv",
    "tf", "tfvars", "dockerfile",
}

# Files with no extension that are still worth reading.
TEXT_FILENAMES = {
    "Dockerfile", "Makefile", "Procfile", "Pipfile", "requirements.txt",
    "pyproject.toml", "setup.py", "setup.cfg", "manage.py", "wsgi.py", "asgi.py",
    ".gitignore", ".dockerignore", ".editorconfig",
}


def deny_reason(rel_path):
    """Why this path must never be uploaded, or None if the deny rules allow it."""
    parts = rel_path.replace("\\", "/").split("/")
    for directory in parts[:-1]:
        if directory in DENY_DIRS:
            return "dependency-or-build-directory"
    name = parts[-1]
    if name in DENY_DIRS:
        return "dependency-or-build-directory"
    if name in DENY_FILES:
        return "generated-or-credential-file"
    for pattern in DENY_FILE_PATTERNS:
        if pattern.search(name):
            return "generated-or-credential-file"
    return None


def is_denied_dir(name):
    return name in DENY_DIRS


def looks_like_text(rel_path):
    name = os.path.basename(rel_path)
    if name in TEXT_FILENAMES:
        return True
    if "." not in name:
        return False
    ext = name.rsplit(".", 1)[1].lower()
    return ext in TEXT_EXTENSIONS


# --------------------------------------------------------------------------------------
# .gitignore / .codepulseignore
# --------------------------------------------------------------------------------------

class IgnoreRules:
    """A small, honest subset of gitignore semantics.

    Supports comments, blank lines, negation (``!``), directory-only rules (trailing
    ``/``), anchoring (leading ``/``), ``*``, ``?`` and ``**``. It is deliberately not a
    complete implementation — where it is unsure it keeps the file out, because the cost
    of wrongly uploading beats the cost of wrongly skipping.
    """

    def __init__(self, patterns=(), base=""):
        self.rules = []
        self.base = base.strip("/")
        for raw in patterns:
            self.add(raw)

    def add(self, raw):
        line = raw.rstrip("\n").rstrip()
        if not line or line.startswith("#"):
            return
        negated = line.startswith("!")
        if negated:
            line = line[1:]
        dir_only = line.endswith("/")
        line = line.rstrip("/")
        anchored = line.startswith("/")
        if anchored:
            line = line[1:]
        if not line:
            return
        self.rules.append({
            "regex": self._compile(line, anchored),
            "negated": negated,
            "dir_only": dir_only,
        })

    @staticmethod
    def _compile(pattern, anchored):
        out = []
        i = 0
        while i < len(pattern):
            c = pattern[i]
            if c == "*":
                if pattern[i:i + 2] == "**":
                    out.append(".*")
                    i += 2
                    if pattern[i:i + 1] == "/":
                        i += 1
                    continue
                out.append("[^/]*")
            elif c == "?":
                out.append("[^/]")
            elif c in ".+^$(){}[]|\\":
                out.append("\\" + c)
            else:
                out.append(c)
            i += 1
        body = "".join(out)
        # An unanchored pattern matches at any depth, exactly like git.
        prefix = "^" if anchored else "^(?:.*/)?"
        return re.compile(prefix + body + "(?:/.*)?$")

    def ignores(self, rel_path, is_dir=False):
        path = rel_path.replace("\\", "/")
        if self.base:
            if not path.startswith(self.base + "/"):
                return False
            path = path[len(self.base) + 1:]
        decision = False
        for rule in self.rules:
            if rule["dir_only"] and not is_dir and not rule["regex"].match(path + "/"):
                # a `build/` rule still hides files inside build/
                if not rule["regex"].match(path):
                    continue
            if rule["regex"].match(path):
                decision = not rule["negated"]
        return decision


def load_ignore_file(path, base=""):
    try:
        with open(path, "r", encoding="utf-8", errors="replace") as fh:
            return IgnoreRules(fh.read().splitlines(), base=base)
    except OSError:
        return IgnoreRules([], base=base)
