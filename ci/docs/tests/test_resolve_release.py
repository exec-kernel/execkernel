"""Focused tests for documentation Core/API pairing; no functional suites."""
from __future__ import annotations

import importlib.util
import json
import subprocess
import tempfile
import unittest
from pathlib import Path


SCRIPT = Path(__file__).resolve().parents[1] / "resolve_release.py"
SPEC = importlib.util.spec_from_file_location("docs_release_resolver", SCRIPT)
assert SPEC and SPEC.loader
module = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(module)


def put_json(root: Path, rel: str, data: object) -> None:
    p = root / rel
    p.parent.mkdir(parents=True, exist_ok=True)
    p.write_text(json.dumps(data, indent=2) + "\n")


def git(*args: str) -> str:
    return subprocess.check_output(["git", *args], text=True, stderr=subprocess.DEVNULL).strip()


class DocsReleasePairTests(unittest.TestCase):
    def setUp(self) -> None:
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        home = Path(directory.name)
        self.core = home / "core"
        self.api = home / "api"
        self.core.mkdir()
        self.api.mkdir()
        put_json(self.core, "release/versions.json",
                 {"core": "0.2.0", "api": "0.2.0", "javascript_sdk": "0.2.0"})
        put_json(self.core, "composer.json", {"name": "execkernel/execkernel"})
        put_json(self.core, "Application/sdk/js/package.json",
                 {"name": "@execkernel/sdk", "version": "0.2.0"})
        put_json(self.core, "Application/sdk/js/package-lock.json",
                 {"version": "0.2.0", "packages": {"": {"version": "0.2.0"}}})
        put_json(self.core, "website/docs-navigation.json", [])
        for repo in (self.core, self.api):
            git("-C", str(repo), "init", "-q")
            git("-C", str(repo), "config", "user.name", "Docs Fixtures")
            git("-C", str(repo), "config", "user.email", "docs-fixture@example.invalid")
        git("-C", str(self.core), "add", ".")
        git("-C", str(self.core), "commit", "-qm", "Core fixture")
        self.core_sha = git("-C", str(self.core), "rev-parse", "HEAD")
        (self.api / "docs/en").mkdir(parents=True)
        (self.api / "docs/es").mkdir(parents=True)
        self.update_api(self.core_sha)

    def update_api(self, sha: str) -> None:
        package = {
            "name": "execkernel/execkernel",
            "version": "0.2.0",
            "source": {"type": "git", "url": module.CORE_REPO, "reference": sha},
            "dist": {
                "type": "zip",
                "url": "https://api.github.com/repos/exec-kernel/execkernel/zipball/" + sha,
                "reference": sha,
            },
        }
        put_json(self.api, "composer.json", {
            "name": "execkernel/execkernel-api",
            "require": {"execkernel/execkernel": "0.2.0"},
            "repositories": [{"type": "package", "package": package}],
        })
        put_json(self.api, "composer.lock", {"packages": [package]})
        git("-C", str(self.api), "add", ".")
        git("-C", str(self.api), "commit", "-qm", "API fixture", "--allow-empty")

    def test_exact_paired_commits_ready(self) -> None:
        result = module.resolve(self.core, self.api)
        self.assertTrue(result["ready"])
        self.assertEqual(result["core_sha"], self.core_sha)
        self.assertEqual(result["status"], "ready")
        self.assertEqual(result["core_version"], "0.2.0")

    def test_pending_core_update_not_mixed(self) -> None:
        # A newer Core revision is not yet reflected in API composer.lock.
        (self.core / "README.md").write_text("New Core docs\n")
        git("-C", str(self.core), "add", ".")
        git("-C", str(self.core), "commit", "-qm", "New Core docs")
        result = module.resolve(self.core, self.api)
        self.assertFalse(result["ready"])
        self.assertEqual(result["status"], "pending-api-pin")
        self.assertNotEqual(result["core_sha"], result["api_locked_core_sha"])

    def test_fails_closed_when_dependency_pin_tampered(self) -> None:
        p = self.api / "composer.lock"
        lock = json.loads(p.read_text())
        lock["packages"][0]["dist"]["reference"] = "0" * 40
        put_json(self.api, "composer.lock", lock)
        with self.assertRaisesRegex(module.ReleaseError, "exact release"):
            module.resolve(self.core, self.api)

    def test_fails_closed_for_wrong_sdk_version(self) -> None:
        p = self.core / "Application/sdk/js/package.json"
        pkg = json.loads(p.read_text())
        pkg["version"] = "0.2.1"
        put_json(self.core, "Application/sdk/js/package.json", pkg)
        with self.assertRaisesRegex(module.ReleaseError, "SDK/npm"):
            module.resolve(self.core, self.api)

    def test_fails_closed_for_wrong_composer_constraint(self) -> None:
        p = self.api / "composer.json"
        pkg = json.loads(p.read_text())
        pkg["require"]["execkernel/execkernel"] = "^0.2"
        put_json(self.api, "composer.json", pkg)
        with self.assertRaisesRegex(module.ReleaseError, "requirement"):
            module.resolve(self.core, self.api)

    def test_requires_bilingual_api_source(self) -> None:
        (self.api / "docs/es").rmdir()
        with self.assertRaisesRegex(module.ReleaseError, "bilingual"):
            module.resolve(self.core, self.api)


if __name__ == "__main__":
    unittest.main()
