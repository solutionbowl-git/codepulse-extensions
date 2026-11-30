import io
import json
import unittest
import urllib.error

from codepulse.client import CodePulseClient
from codepulse.errors import ActivationRefused, CodePulseError

KEY = "cp_ext_" + "a" * 43


class FakeResponse(io.BytesIO):
    def __init__(self, status, payload):
        super().__init__(json.dumps(payload).encode())
        self.status = status

    def getcode(self):
        return self.status

    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False


class FakeOpener:
    def __init__(self, responses):
        self.responses = list(responses)
        self.requests = []

    def open(self, req, timeout=None):
        self.requests.append(req)
        status, payload = self.responses.pop(0)
        if status >= 400:
            raise urllib.error.HTTPError(
                req.full_url, status, "err", {}, io.BytesIO(json.dumps(payload).encode())
            )
        return FakeResponse(status, payload)


def client(responses):
    opener = FakeOpener(responses)
    c = CodePulseClient(key=KEY, base_url="https://cp.test", version="1.0.0",
                        project="demo", opener=opener)
    return c, opener


class ClientTest(unittest.TestCase):
    def test_key_travels_only_in_the_authorization_header(self):
        c, opener = client([(200, {"status": True, "data": {"can_scan": True}})])
        c.activate()
        req = opener.requests[0]
        self.assertEqual("Bearer %s" % KEY, req.get_header("Authorization"))
        self.assertNotIn(KEY, req.full_url)
        self.assertNotIn(KEY, req.data.decode())

    def test_plain_http_is_refused_except_locally(self):
        for url, allowed in [
            ("https://cp.test", True),
            ("http://localhost:3011", True),
            ("http://127.0.0.1:3011", True),
            ("http://dev.localhost:3011", True),
            ("http://cp.test", False),
            ("http://project-estimate.code-pulse.ai", False),
        ]:
            try:
                CodePulseClient(key=KEY, base_url=url, version="1", project="p")
                got = True
            except CodePulseError as err:
                got = False
                self.assertEqual("insecure_url", err.code)
            self.assertEqual(allowed, got, url)

    def test_activate_posts_the_documented_body(self):
        c, opener = client([(200, {"status": True, "data": {"can_scan": True}})])
        c.activate()
        body = json.loads(opener.requests[0].data.decode())
        self.assertEqual({"project_name": "demo", "extension_version": "1.0.0"}, body)
        self.assertTrue(opener.requests[0].full_url.endswith("/papi/ext/activate"))

    def test_202_is_accepted(self):
        c, _ = client([(202, {"status": True, "data": {"scan_id": 7, "files": 3}})])
        self.assertEqual(7, c.scan([{"path": "a.py", "content": "x"}])["scan_id"])

    def test_each_documented_refusal_surfaces_the_server_message(self):
        for code in ["invalid_key", "revoked", "account_suspended", "no_active_subscription"]:
            c, _ = client([(401, {"status": False, "code": code, "message": "server says %s" % code})])
            with self.assertRaises(ActivationRefused) as ctx:
                c.activate()
            self.assertEqual(code, ctx.exception.code)
            self.assertIn(code, ctx.exception.message)

    def test_rate_limit_and_too_large_have_their_own_advice(self):
        c, _ = client([(429, {"status": False})])
        with self.assertRaises(CodePulseError) as ctx:
            c.activate()
        self.assertEqual("rate_limited", ctx.exception.code)

        c, _ = client([(413, {"status": False, "message": "too big"})])
        with self.assertRaises(CodePulseError) as ctx:
            c.scan([])
        self.assertEqual("too_large", ctx.exception.code)
        self.assertIn("--truncate", ctx.exception.hint)

    def test_network_failure_is_explained_not_traced(self):
        class Dead:
            def open(self, req, timeout=None):
                raise urllib.error.URLError("connection refused")

        c = CodePulseClient(key=KEY, base_url="https://cp.test", version="1", project="d", opener=Dead())
        with self.assertRaises(CodePulseError) as ctx:
            c.activate()
        self.assertEqual("network", ctx.exception.code)

    def test_malformed_success_is_rejected(self):
        c, _ = client([(200, {"nonsense": 1})])
        with self.assertRaises(CodePulseError) as ctx:
            c.activate()
        self.assertEqual("bad_response", ctx.exception.code)

    def test_wait_polls_until_done(self):
        c, _ = client([
            (200, {"status": True, "data": {"status": "queued"}}),
            (200, {"status": True, "data": {"status": "running"}}),
            (200, {"status": True, "data": {"status": "done", "findings": []}}),
        ])
        seen = []
        scan = c.wait_for_scan(1, on_tick=seen.append, sleep=lambda s: None)
        self.assertEqual("done", scan["status"])
        self.assertEqual(["queued", "running", "done"], seen)

    def test_wait_gives_up_with_a_way_to_resume(self):
        c, _ = client([(200, {"status": True, "data": {"status": "running"}})] * 3)
        with self.assertRaises(CodePulseError) as ctx:
            c.wait_for_scan(42, timeout=-1, sleep=lambda s: None)
        self.assertEqual("poll_timeout", ctx.exception.code)
        self.assertIn("codepulse status 42", ctx.exception.hint)

    def test_error_messages_never_leak_the_key(self):
        c, _ = client([(500, {"status": False, "message": "failed for %s" % KEY})])
        with self.assertRaises(CodePulseError) as ctx:
            c.activate()
        self.assertNotIn(KEY, ctx.exception.message)
        self.assertIn("cp_ext_***", ctx.exception.message)


if __name__ == "__main__":
    unittest.main()
