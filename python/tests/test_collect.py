import os
import shutil
import tempfile
import unittest

from codepulse.collect import collect


def write(root, rel, content=""):
    path = os.path.join(root, rel)
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", encoding="utf-8") as fh:
        fh.write(content)
    return path


class CollectTest(unittest.TestCase):
    def setUp(self):
        self.root = tempfile.mkdtemp(prefix="codepulse-test-")

    def tearDown(self):
        shutil.rmtree(self.root, ignore_errors=True)

    def paths(self, collected):
        return [f["path"] for f in collected.files]

    def test_collects_source_and_refuses_secrets(self):
        write(self.root, "app/views.py", "def index(request):\n    return 1\n")
        write(self.root, ".env", "SECRET_KEY=real-production-secret\n")
        write(self.root, "app/local_settings.py", "PASSWORD='x'\n")
        write(self.root, ".venv/lib/site-packages/django/x.py", "junk\n")
        write(self.root, "logo.png", "\x89PNG")

        collected = collect(self.root)
        paths = self.paths(collected)

        self.assertIn("app/views.py", paths)
        self.assertNotIn(".env", paths)
        self.assertNotIn("app/local_settings.py", paths)
        self.assertNotIn("logo.png", paths)
        self.assertFalse(any(p.startswith(".venv/") for p in paths))

    def test_env_contents_never_appear_in_the_payload(self):
        write(self.root, ".env", "AWS_SECRET_ACCESS_KEY=abcdefghijklmnopqrstuvwxyz0123456789ABCD\n")
        write(self.root, "app.py", "print('hi')\n")
        collected = collect(self.root)
        blob = "".join(f["content"] for f in collected.files)
        self.assertNotIn("abcdefghijklmnopqrstuvwxyz0123456789ABCD", blob)

    def test_secrets_in_source_are_redacted_not_uploaded(self):
        write(self.root, "settings.py", "SECRET_KEY = 'django-insecure-%s'\n" % ("z" * 40))
        collected = collect(self.root)
        content = collected.files[0]["content"]
        self.assertNotIn("z" * 40, content)
        self.assertIn("[REDACTED:", content)
        self.assertTrue(collected.redactions)

    def test_gitignore_is_honoured(self):
        write(self.root, ".gitignore", "secrets_dir/\n*.bak\n")
        write(self.root, "secrets_dir/a.py", "x = 1\n")
        write(self.root, "old.bak", "x\n")
        write(self.root, "keep.py", "x = 1\n")
        paths = self.paths(collect(self.root))
        self.assertEqual(["keep.py"], [p for p in paths if p != ".gitignore"])

    def test_gitignore_negation_cannot_unignore_a_denied_file(self):
        write(self.root, ".gitignore", "!.env\n")
        write(self.root, ".env", "SECRET=1\n")
        write(self.root, "app.py", "x = 1\n")
        self.assertNotIn(".env", self.paths(collect(self.root)))

    def test_symlinks_are_never_followed(self):
        outside = tempfile.mkdtemp(prefix="codepulse-outside-")
        try:
            write(outside, "stolen.py", "SECRET = 'do-not-read-me-please'\n")
            write(self.root, "app.py", "x = 1\n")
            os.symlink(os.path.join(outside, "stolen.py"), os.path.join(self.root, "link.py"))
            os.symlink(outside, os.path.join(self.root, "linkdir"))
            collected = collect(self.root)
            blob = "".join(f["content"] for f in collected.files)
            self.assertNotIn("do-not-read-me-please", blob)
            self.assertNotIn("link.py", self.paths(collected))
        finally:
            shutil.rmtree(outside, ignore_errors=True)

    def test_over_sized_file_is_skipped(self):
        write(self.root, "big.py", "#" * (300 * 1024))
        write(self.root, "small.py", "x = 1\n")
        self.assertEqual(["small.py"], self.paths(collect(self.root)))

    def test_limit_raises_unless_truncating(self):
        for i in range(2100):
            write(self.root, "mod%04d.py" % i, "x = %d\n" % i)
        with self.assertRaises(ValueError):
            collect(self.root)
        collected = collect(self.root, truncate=True)
        self.assertTrue(collected.truncated)
        self.assertEqual(2000, len(collected.files))

    def test_order_is_stable(self):
        for name in ["b.py", "a.py", "c.py"]:
            write(self.root, name, "x = 1\n")
        self.assertEqual(["a.py", "b.py", "c.py"], self.paths(collect(self.root)))

    def test_extra_excludes(self):
        write(self.root, "app.py", "x = 1\n")
        write(self.root, "tests/test_app.py", "x = 1\n")
        paths = self.paths(collect(self.root, extra_excludes=["tests/"]))
        self.assertEqual(["app.py"], paths)


if __name__ == "__main__":
    unittest.main()
