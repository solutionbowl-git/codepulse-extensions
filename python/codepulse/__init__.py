"""Code Pulse — scan your project without handing over a Git token.

Install the package, paste the key from your Code Pulse portal, and the project is analysed
through your own subscription. No GitHub, Bitbucket or Azure credentials are ever needed.

    from codepulse import load_config, run_scan
    result = run_scan(load_config(), version=__version__)
"""

from .client import CodePulseClient
from .collect import collect
from .config import CONFIG_FILE, Config, load_config, require_key
from .errors import ActivationRefused, CodePulseError, LimitExceeded
from .redact import redact, scrub
from .report import exit_code_for, format_findings, summary_line
from .scan import run_scan

__version__ = "1.0.0"

__all__ = [
    "CodePulseClient", "CodePulseError", "ActivationRefused", "LimitExceeded",
    "Config", "load_config", "require_key", "CONFIG_FILE",
    "collect", "redact", "scrub",
    "run_scan", "format_findings", "summary_line", "exit_code_for",
    "__version__",
]
