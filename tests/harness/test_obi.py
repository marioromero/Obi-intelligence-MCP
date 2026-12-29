import json
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path
from tools import obi


class HarnessTests(unittest.TestCase):
    def test_bootstrap(self):
        s = obi.validate()
        self.assertIn(s["phase"], obi.STAGES)
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            shutil.copytree(obi.ROOT / ".obi", root / ".obi")
            p = root / ".obi/state.json"
            state = json.loads(p.read_text())
            state.update(phase="ONBOARDING", status="DIAGNOSTIC_PENDING", active_task=None, completed=[])
            p.write_text(json.dumps(state))
            with self.assertRaises(obi.Block):
                obi.scope(root)

    def test_paths(self):
        for path in ("app/query.php", "tests/fixtures/seed.sql", ".env.example"):
            self.assertTrue(obi.allowed(path, [path]))
        for path in ("app/../.env", ".env", "app/.env.prod", "app/private.key", "tools/obi.py", ".obi/state.json", "/app/abc", "app\\file", "app/db.sql"):
            self.assertFalse(obi.allowed(path, ["app/", "tools/", ".obi/", path]))
        self.assertFalse(obi.allowed("app-other/x", ["app/"]))

    def test_origin(self):
        self.assertTrue(obi.origin_ok("https://github.com/marioromero/Obi-intelligence-MCP.git"))
        self.assertTrue(obi.origin_ok("git@github.com:marioromero/Obi-intelligence-MCP.git"))
        self.assertFalse(obi.origin_ok("https://user:secret@github.com/marioromero/Obi-intelligence-MCP.git"))
        self.assertFalse(obi.origin_ok("https://github.com/marioromero/logsalud.git"))

    def test_inconsistent_state_rejected(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            shutil.copytree(obi.ROOT / ".obi", root / ".obi")
            p = root / ".obi/state.json"
            s = json.loads(p.read_text())
            s["completed"] = ["OBI-070"]
            p.write_text(json.dumps(s))
            with self.assertRaises(obi.Block):
                obi.validate(root)

    def test_scope_with_real_git(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            shutil.copytree(obi.ROOT / ".obi", root / ".obi")
            def git(*args):
                return subprocess.check_output(["git", *args], cwd=root, stderr=subprocess.STDOUT, text=True).strip()
            git("init", "-b", "main")
            git("config", "user.email", "fixture@example.invalid")
            git("config", "user.name", "Fixture")
            git("remote", "add", "origin", "https://github.com/" + obi.REPO + ".git")
            git("add", ".obi")
            git("commit", "-m", "initial")
            base = git("rev-parse", "HEAD")
            state = root / ".obi/state.json"
            s = json.loads(state.read_text())
            s.update(phase="SETUP", status="ACTIVE", active_task="OBI-010", completed=["OBI-000"], next_actor="OC")
            state.write_text(json.dumps(s))
            task = root / ".obi/tasks/OBI-010.json"
            task.parent.mkdir(exist_ok=True)
            task.write_text(json.dumps(dict(id="OBI-010",status="APPROVED",base=base,branch="obi/OBI-010",allowed_paths=["app/"],acceptance=["fixture"],gates=["harness"])))
            git("add", ".obi")
            git("commit", "-m", "dispatch")
            git("update-ref", "refs/remotes/origin/main", "HEAD")
            git("checkout", "-b", "obi/OBI-010")
            (root / "app").mkdir()
            (root / "app/ok.php").write_text("fixture")
            self.assertEqual(obi.scope(root)["paths"], ["app/ok.php"])
            (root / "bad").write_text("fixture")
            with self.assertRaises(obi.Block):
                obi.scope(root)
            (root / "bad").unlink()
            git("add", "app")
            git("commit", "-m", "candidate")
            self.assertEqual(obi.scope(root)["paths"], ["app/ok.php"])
            (root / ".obi/state.json").write_text(json.dumps({**s, "next_actor":"OWNER"}))
            with self.assertRaises(obi.Block):
                obi.scope(root)


if __name__ == "__main__":
    unittest.main()
