"""Where the key, the server and the project settings come from.

Order of preference: environment, then codepulse.json. The key is a credential, so the
environment is the recommended home for it; if it is in codepulse.json we check that the
file is gitignored and say so loudly if it is not.

There is deliberately no ``--key`` flag: a key passed on the command line lands in shell
history and in the process list, where other users on the box can read it.
"""

import json
import os
import re

from .errors import CodePulseError
from .limits import DEFAULT_BASE_URL

CONFIG_FILE = "codepulse.json"
KEY_SHAPE = re.compile(r"^cp_ext_[A-Za-z0-9_-]{43}$")


def _read_json(path):
    try:
        with open(path, "r", encoding="utf-8") as fh:
            return json.load(fh)
    except FileNotFoundError:
        return None
    except (ValueError, OSError) as err:
        raise CodePulseError(
            "%s is not valid JSON: %s" % (os.path.basename(path), err), code="bad_config"
        )


def config_is_gitignored(root):
    """True when codepulse.json is covered by a .gitignore line, so a key in it cannot be committed."""
    for directory in (root, os.path.dirname(root)):
        try:
            with open(os.path.join(directory, ".gitignore"), "r", encoding="utf-8", errors="replace") as fh:
                for line in fh.read().splitlines():
                    if line.strip().lstrip("/") == CONFIG_FILE:
                        return True
        except OSError:
            continue
    return False


def _project_name_from(root, file_config):
    if file_config and file_config.get("project"):
        return str(file_config["project"])
    # pyproject.toml [project] name, read without a TOML parser dependency on old Pythons.
    pyproject = os.path.join(root, "pyproject.toml")
    if os.path.isfile(pyproject):
        try:
            with open(pyproject, "r", encoding="utf-8", errors="replace") as fh:
                text = fh.read()
            match = re.search(r"^\s*name\s*=\s*['\"]([^'\"]+)['\"]", text, re.M)
            if match:
                return match.group(1)
        except OSError:
            pass
    for candidate in ("setup.cfg",):
        path = os.path.join(root, candidate)
        if os.path.isfile(path):
            try:
                with open(path, "r", encoding="utf-8", errors="replace") as fh:
                    match = re.search(r"^\s*name\s*=\s*(.+)$", fh.read(), re.M)
                if match:
                    return match.group(1).strip()
            except OSError:
                pass
    return os.path.basename(os.path.abspath(root))


class Config:
    def __init__(self, **kw):
        self.__dict__.update(kw)


def load_config(flags=None, cwd=None, env=None):
    flags = flags or {}
    env = os.environ if env is None else env
    cwd = cwd or os.getcwd()

    root = os.path.abspath(flags.get("path") or cwd)
    file_config = _read_json(os.path.join(root, CONFIG_FILE))

    env_key = env.get("CODEPULSE_KEY")
    file_key = (file_config or {}).get("key")
    key = env_key or file_key or ""
    key_from_file = not env_key and bool(file_key)

    base_url = str(
        flags.get("url") or env.get("CODEPULSE_URL") or (file_config or {}).get("baseUrl") or DEFAULT_BASE_URL
    ).rstrip("/")

    exclude = list((file_config or {}).get("exclude") or []) + list(flags.get("exclude") or [])

    return Config(
        root=root,
        key=key,
        key_from_file=key_from_file,
        key_is_exposed=key_from_file and not config_is_gitignored(root),
        base_url=base_url,
        project=flags.get("project") or env.get("CODEPULSE_PROJECT") or _project_name_from(root, file_config),
        exclude=exclude,
        truncate=bool(flags.get("truncate")),
        config_path=os.path.join(root, CONFIG_FILE) if file_config else None,
    )


def require_key(config):
    """Fail early and clearly rather than sending a key that cannot possibly work."""
    if not config.key:
        raise CodePulseError(
            "No Code Pulse key found.",
            code="no_key",
            hint="\n".join([
                "Set it in your environment:",
                "  export CODEPULSE_KEY=cp_ext_...",
                "",
                'or put it in %s (and add that file to .gitignore):' % CONFIG_FILE,
                '  { "key": "cp_ext_..." }',
                "",
                "Create a key in your Code Pulse portal under Extensions. It is shown once.",
            ]),
        )
    if not KEY_SHAPE.match(config.key):
        raise CodePulseError(
            "That does not look like a Code Pulse extension key.",
            code="bad_key_shape",
            hint=(
                'A key is "cp_ext_" followed by 43 characters. Copy it again from your portal — '
                "a key is shown only once, so create a new one if you no longer have it."
            ),
        )
    return config.key
