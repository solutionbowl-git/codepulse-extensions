import unittest

from codepulse.redact import redact, scrub


class RedactTest(unittest.TestCase):
    def assert_gone(self, secret, text=None):
        out, counts = redact(text or secret)
        self.assertNotIn(secret, out, "secret survived redaction: %s" % secret)
        self.assertTrue(counts, "nothing was counted as redacted")

    def test_codepulse_key(self):
        self.assert_gone("cp_ext_" + "a" * 43)

    def test_aws_key(self):
        self.assert_gone("AKIAIOSFODNN7EXAMPLE", 'aws = "AKIAIOSFODNN7EXAMPLE"')

    def test_github_token(self):
        self.assert_gone("ghp_" + "b" * 36)

    def test_openai_key(self):
        self.assert_gone("sk-proj-" + "c" * 40)

    def test_django_secret_key(self):
        self.assert_gone("django-insecure-" + "d" * 40)

    def test_private_key_block(self):
        body = "-----BEGIN RSA PRIVATE KEY-----\nMIIEow\n-----END RSA PRIVATE KEY-----"
        out, _ = redact(body)
        self.assertNotIn("MIIEow", out)

    def test_jwt(self):
        token = "eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dBjftJeZ4CVPmB92K27uhbUJU1p1r_wW1gFWFOEjXk"
        self.assert_gone(token, "Authorization: %s" % token)

    def test_django_settings_assignment(self):
        src = "SECRET_KEY = 'super-long-real-secret-value'\n"
        out, counts = redact(src)
        self.assertNotIn("super-long-real-secret-value", out)
        self.assertIn("assigned-secret", counts)

    def test_django_database_dict_password(self):
        src = """DATABASES = {'default': {'PASSWORD': 'Tr0ub4dor-live-db-pass'}}"""
        out, counts = redact(src)
        self.assertNotIn("Tr0ub4dor-live-db-pass", out)

    def test_unquoted_compose_and_ini_values(self):
        for src, secret in [
            ("services:\n  db:\n    environment:\n      POSTGRES_PASSWORD: s3cret-real-value\n", "s3cret-real-value"),
            ("api_token = abcdef1234567890\n", "abcdef1234567890"),
        ]:
            out, _ = redact(src)
            self.assertNotIn(secret, out, src)

    def test_unquoted_rule_does_not_eat_code_or_prose(self):
        for src in [
            "password = get_password(user)\n",
            "SECRET_KEY = os.environ['SECRET_KEY']\n",
            "# the password is stored hashed with bcrypt\n",
            "      POSTGRES_PASSWORD: ${DB_PASS}\n",
        ]:
            out, _ = redact(src)
            self.assertEqual(src, out, src)

    def test_url_credentials(self):
        src = 'DATABASE_URL = "postgres://admin:hunter2pass@db.example.com/app"'
        out, _ = redact(src)
        self.assertNotIn("hunter2pass", out)
        self.assertIn("admin", out, "the username is context, not a secret")

    def test_bearer_header(self):
        out, _ = redact('headers={"Authorization": "Bearer abcdef0123456789abcdef"}')
        self.assertNotIn("abcdef0123456789abcdef", out)

    def test_placeholders_are_left_alone(self):
        for value in ["changeme", "your-api-key", "${TOKEN}", "os.environ['X']", "os.getenv('API_KEY')"]:
            src = "api_key = '%s'" % value
            out, _ = redact(src)
            self.assertEqual(src, out, "placeholder was redacted: %s" % value)

    def test_real_code_is_untouched(self):
        src = "def total(items):\n    return sum(i.price for i in items)\n"
        out, counts = redact(src)
        self.assertEqual(src, out)
        self.assertEqual({}, counts)

    def test_scrub_hides_key_in_output(self):
        self.assertEqual("key cp_ext_***", scrub("key cp_ext_" + "e" * 43))


if __name__ == "__main__":
    unittest.main()
