"""The server's limits, mirrored here so we never send a request that will be refused.

These must stay in step with apps/api/src/routes/extensionApi.js and with the other
extension packages.
"""

MAX_FILES = 2000  # server answers 413 above this
MAX_TOTAL_BYTES = 20 * 1024 * 1024  # server answers 413 above this
# Our own rule: a single source file over ~200 KB is generated, not written by hand.
MAX_FILE_BYTES = 200 * 1024

# The server rate limits to 30 requests/minute per key. One run costs 1 activate + 1 scan
# plus one poll per interval, so the interval has to stay well inside that budget.
RATE_LIMIT_PER_MINUTE = 30
POLL_INTERVAL_SECONDS = 4
POLL_TIMEOUT_SECONDS = 10 * 60

DEFAULT_BASE_URL = "https://project-estimate.code-pulse.ai"
