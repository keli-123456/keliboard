import hashlib
import os
from pathlib import Path
import runpy
import shutil
import subprocess
import tempfile
import unittest


HERE = Path(__file__).resolve().parent
release_tool = runpy.run_path(str(HERE / "assemble-collector-release.py"))
assemble = release_tool["assemble"]


class CollectorReleaseTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name)
        self.source = self.root / "effective"
        self.releases = self.root / "releases"
        self.releases.mkdir()
        self.content = {name: name.encode() for name in release_tool["REQUIRED"]}
        self.content["scripts/start-failover-collector.sh"] = (HERE / "start-failover-collector.sh").read_bytes()
        for name, value in self.content.items():
            path = self.source / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(value)

    def manifest(self, extra=None):
        files = self.content | (extra or {})
        return "".join(f"{hashlib.sha256(value).hexdigest()}  {name}\n"
                       for name, value in sorted(files.items())).encode()

    def test_worker_updates_cannot_modify_sealed_files_or_replace_a_pin(self):
        (self.source / ".env").write_text("private fixture")
        (self.source / "config").mkdir()
        (self.source / "plugins").mkdir()
        manifest = self.manifest()
        code = assemble(self.source, manifest, self.releases)
        self.assertEqual(hashlib.sha256(manifest).hexdigest(), code.name)
        self.assertFalse((code / ".env").exists())
        self.assertTrue((code / "config").is_dir())
        self.assertTrue((code / "plugins").is_dir())
        self.assertEqual(manifest, (code / "collector.sha256").read_bytes())
        for name in ("app/Services/ServerMachine/Cloud/MachineFailoverPool.php", "vendor/autoload.php"):
            (self.source / name).write_bytes(b"worker update")
            self.assertEqual(self.content[name], (code / name).read_bytes())
        with self.assertRaises(FileExistsError):
            assemble(self.source, manifest, self.releases)

    def test_drift_missing_runtime_and_private_paths_publish_nothing(self):
        manifest = self.manifest()
        (self.source / "artisan").write_bytes(b"drift")
        with self.assertRaisesRegex(ValueError, "hash mismatch"):
            assemble(self.source, manifest, self.releases)
        with self.assertRaisesRegex(ValueError, "incomplete"):
            assemble(self.source, b"", self.releases)
        for name in ("../escape", "vendor/../outside", "storage/logs/app.log", "bootstrap/cache/config.php",
                     "config/v2board.php", "database/db.sqlite", ".env"):
            with self.subTest(name=name), self.assertRaisesRegex(ValueError, "non-code"):
                assemble(self.source, self.manifest({name: b""}), self.releases)
        self.assertEqual([], list(self.releases.iterdir()))

    def test_existing_runtime_overlay_must_be_materialized_and_pinned(self):
        overlay = "app/Services/ServerMachine/Cloud/MachineFailoverDomainState.php"
        (self.source / overlay).write_bytes(b"effective overlay")
        with self.assertRaisesRegex(ValueError, "effective PHP file missing"):
            assemble(self.source, self.manifest(), self.releases)
        code = assemble(self.source, self.manifest({overlay: b"effective overlay"}), self.releases)
        (self.source / overlay).write_bytes(b"new worker overlay")
        self.assertEqual(b"effective overlay", (code / overlay).read_bytes())

    def test_launcher_refuses_another_pin_tampering_and_missing_cache(self):
        shell = shutil.which("sh")
        if not shell and os.name == "nt" and shutil.which("git"):
            shell = Path(shutil.which("git")).resolve().parents[1] / "bin/sh.exe"
        if not shell or not Path(shell).exists():
            self.skipTest("POSIX shell required for launcher test")
        code = assemble(self.source, self.manifest(), self.releases)
        # Exercise the actual preflight; replace only the PHP binary after that boundary.
        tools = self.root / "bin"
        tools.mkdir()
        php = tools / "php"
        php.write_bytes(b'#!/bin/sh\nprintf "%s\\n" "$@"\n')
        php.chmod(0o755)
        cache = self.root / "private-cache"
        def launch(pin):
            env = dict(os.environ, COLLECTOR_RELEASE=pin, APP_CONFIG_CACHE="../../private-cache")
            return subprocess.run([str(shell), "-c", 'PATH=../../bin:$PATH; export PATH; sh scripts/start-failover-collector.sh'],
                                  env=env, cwd=code, capture_output=True, timeout=15)
        self.assertNotEqual(0, launch(code.name).returncode)
        cache.touch()
        ok = launch(code.name)
        self.assertEqual(0, ok.returncode, ok.stderr)
        self.assertIn(b"machines:collect-failover-sources", ok.stdout)
        self.assertNotEqual(0, launch("0" * 64).returncode)
        (code / "vendor/autoload.php").write_bytes(b"changed")
        refused = launch(code.name)
        self.assertNotEqual(0, refused.returncode)
        self.assertNotIn(b"machines:collect-failover-sources", refused.stdout)


if __name__ == "__main__":
    unittest.main()
