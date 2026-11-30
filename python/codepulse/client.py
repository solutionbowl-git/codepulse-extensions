"""The Code Pulse extension API, and nothing else.

Three calls, exactly as the server defines them:
    POST /papi/ext/activate   -> who this key is, and whether it may scan
    POST /papi/ext/scan       -> upload a snapshot, get a scan id back
    GET  /papi/ext/scan/:id   -> status and findings

The key only ever appears in an Authorization header. It is never put in a URL, never
included in an error message, and every message that leaves this module is scrubbed.

Only the standard library is used: a package you install into someone else's project should
not drag dependencies in with it.
"""

import json
import socket
import time
import urllib.error
import urllib.parse
import urllib.request

from .errors import ActivationRefused, CodePulseError
from .limits import POLL_INTERVAL_SECONDS, POLL_TIMEOUT_SECONDS
from .redact import scrub

# Hosts where plain http is a developer running the platform on their own machine, not a
# mistake that would put the key on the wire in cleartext.
_LOCAL_HOSTS = ("localhost", "127.0.0.1", "[::1]", "0.0.0.0", "host.docker.internal")


def _require_tls(base_url):
    """Refuse to send the key over plain http to anything but a local machine."""
    parts = urllib.parse.urlsplit(base_url)
    if parts.scheme == "https" or not parts.scheme:
        return base_url
    host = (parts.hostname or "").lower()
    if parts.scheme == "http" and (host in _LOCAL_HOSTS or host.endswith(".localhost")):
        return base_url
    raise CodePulseError(
        "Refusing to send your Code Pulse key over %s:// to %s." % (parts.scheme or "?", parts.netloc or base_url),
        code="insecure_url",
        hint="Use an https:// URL. Plain http would put the key on the wire in cleartext, "
             "where anything between you and the server can read it.",
    )


REFUSAL_CODES = {"invalid_key", "revoked", "account_suspended", "no_active_subscription"}


class CodePulseClient:
    def __init__(self, key, base_url, version, project, timeout=120, opener=None):
        self.key = key
        self.base_url = _require_tls(str(base_url or "").rstrip("/"))
        self.version = version
        self.project = project
        self.timeout = timeout
        # Injected in tests; by default a plain opener that does NOT follow redirects
        # blindly onto another host, which would hand the key to whoever answers.
        self.opener = opener or urllib.request.build_opener(_SameHostRedirects())

    def request(self, method, pathname, body=None):
        url = "%s/papi/ext%s" % (self.base_url, pathname)
        data = None if body is None else json.dumps(body).encode("utf-8")
        req = urllib.request.Request(url, data=data, method=method)
        # The only place the key ever appears.
        req.add_header("Authorization", "Bearer %s" % self.key)
        req.add_header("Content-Type", "application/json")
        req.add_header("Accept", "application/json")
        req.add_header("User-Agent", "codepulse-extension/%s (python)" % self.version)

        try:
            with self.opener.open(req, timeout=self.timeout) as res:
                status = res.getcode()
                text = res.read().decode("utf-8", errors="replace")
        except urllib.error.HTTPError as err:
            status = err.code
            try:
                text = err.read().decode("utf-8", errors="replace")
            except Exception:
                text = ""
        except (urllib.error.URLError, socket.timeout, OSError) as err:
            reason = "timed out" if isinstance(err, socket.timeout) else scrub(getattr(err, "reason", err))
            raise CodePulseError(
                "Could not reach Code Pulse at %s (%s)." % (self.base_url, reason),
                code="network",
                hint="Check the machine can reach the Code Pulse host, and that CODEPULSE_URL is right if you set it.",
            )

        try:
            payload = json.loads(text) if text else None
        except ValueError:
            payload = None

        if status in (200, 201, 202):
            if not isinstance(payload, dict) or payload.get("status") is not True:
                raise CodePulseError(
                    "Code Pulse returned an unexpected response (HTTP %s)." % status, code="bad_response"
                )
            return payload.get("data")

        message = scrub(
            (payload or {}).get("message") or "Code Pulse refused the request (HTTP %s)." % status
        )
        code = (payload or {}).get("code")

        # The four refusals the server documents: show the server's own wording, it is
        # written for whoever is reading the build log.
        if code in REFUSAL_CODES:
            raise ActivationRefused(message, code=code, status=status)
        if status == 429:
            raise CodePulseError(
                "Too many requests for this key (the limit is 30 a minute). Wait a minute and try again.",
                code="rate_limited",
            )
        if status == 413:
            raise CodePulseError(
                message,
                code="too_large",
                hint='Narrow what is collected with "exclude" in codepulse.json, or run with --truncate.',
            )
        raise CodePulseError(message, code=code or "http_%s" % status)

    def activate(self):
        """Call before doing any work. Raises ActivationRefused with the server's message."""
        return self.request("POST", "/activate", {
            "project_name": self.project,
            "extension_version": self.version,
        })

    def scan(self, files):
        return self.request("POST", "/scan", {
            "project_name": self.project,
            "extension_version": self.version,
            "files": files,
        })

    def get_scan(self, scan_id):
        return self.request("GET", "/scan/%s" % urllib.parse.quote(str(scan_id), safe=""))

    def wait_for_scan(self, scan_id, on_tick=None, interval=None, timeout=None, sleep=None):
        """Poll until the scan finishes. Stays well inside the 30-requests-a-minute budget."""
        interval = POLL_INTERVAL_SECONDS if interval is None else interval
        timeout = POLL_TIMEOUT_SECONDS if timeout is None else timeout
        sleep = sleep or time.sleep
        started = time.time()

        while True:
            scan = self.get_scan(scan_id)
            if on_tick:
                on_tick(scan.get("status"))
            if scan.get("status") in ("done", "failed"):
                return scan
            if time.time() - started > timeout:
                err = CodePulseError(
                    "Scan %s is still %s after %ds." % (scan_id, scan.get("status"), round(timeout)),
                    code="poll_timeout",
                    hint="It is still running on the server. Check it later with: codepulse status %s" % scan_id,
                )
                err.scan = scan
                raise err
            sleep(interval)


class _SameHostRedirects(urllib.request.HTTPRedirectHandler):
    """Refuse a redirect to another host: following it would send the key there."""

    def redirect_request(self, req, fp, code, msg, headers, newurl):
        if urllib.parse.urlsplit(newurl).netloc != urllib.parse.urlsplit(req.full_url).netloc:
            raise CodePulseError(
                "Code Pulse redirected to a different host; refusing to send the key there.",
                code="bad_redirect",
                hint="Check CODEPULSE_URL points at your Code Pulse host.",
            )
        return super().redirect_request(req, fp, code, msg, headers, newurl)
