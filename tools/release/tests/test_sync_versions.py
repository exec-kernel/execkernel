"""Regression tests for strictly scoped release version synchronization."""
import json
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path


CORE_SOURCE = Path(__file__).resolve().parents[3]
SCRIPT = CORE_SOURCE / "tools/release/sync_versions.py"

# Self-contained API fixture: Core CI checks out only the Core repository.
# The API workflow separately validates the actual sibling repository.
API_FIXTURE = {
    "README.md": "# ExecKernel API\nVersion: v0.2.0. Fixture for release tests.\n",
    "README.es.md": "# API ExecKernel\nVersión: v0.2.0. Ejemplo para pruebas de versión.\n",
    "composer.json": json.dumps({
        "name": "execkernel/execkernel-api",
        "require": {"execkernel/execkernel": "0.2.0"},
        "repositories": [{"package": {"version": "0.2.0"}}],
    }, indent=2) + "\n",
    "composer.lock": json.dumps({
        "packages": [{"name": "execkernel/execkernel", "version": "0.2.0"}],
    }, indent=2) + "\n",
}

CORE_FILES = (
    "README.md",
    "README.es.md",
    "docs/en/reference/version-compatibility.md",
    "docs/es/reference/version-compatibility.md",
    "release/versions.json",
    "Application/sdk/js/package.json",
    "Application/sdk/js/package-lock.json",
)
API_FILES = ("README.md", "README.es.md", "composer.json", "composer.lock")


def copied(source: Path, destination: Path, paths: tuple[str, ...]) -> None:
    for relative in paths:
        path = destination / relative
        path.parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(source / relative, path)


def rewrite_json(path: Path, data: object) -> None:
    path.write_text(json.dumps(data, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")


class VersionSyncTests(unittest.TestCase):
    def setUp(self) -> None:
        self.workspace = tempfile.TemporaryDirectory()
        self.addCleanup(self.workspace.cleanup)
        base = Path(self.workspace.name)
        self.core = base / "core"
        self.api = base / "api"
        copied(CORE_SOURCE, self.core, CORE_FILES)
        for relative, content in API_FIXTURE.items():
            path = self.api / relative
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text(content, encoding="utf-8")

    def cli(self, *args: str, api: bool = True) -> subprocess.CompletedProcess[str]:
        command = [
            sys.executable,
            str(SCRIPT),
            "--core-root", str(self.core),
        ]
        if api:
            command.extend(("--api-root", str(self.api)))
        command.extend(args)
        return subprocess.run(command, capture_output=True, text=True, check=False)

    def set_versions(self, core: str, api: str, sdk: str) -> None:
        rewrite_json(
            self.core / "release/versions.json",
            {"core": core, "api": api, "javascript_sdk": sdk},
        )
        package = self.core / "Application/sdk/js/package.json"
        data = json.loads(package.read_text())
        data["version"] = sdk
        rewrite_json(package, data)
        lock = self.core / "Application/sdk/js/package-lock.json"
        data = json.loads(lock.read_text())
        data["version"] = sdk
        data["packages"][""]["version"] = sdk
        rewrite_json(lock, data)
        composer = self.api / "composer.json"
        data = json.loads(composer.read_text())
        data["require"]["execkernel/execkernel"] = core
        data["repositories"][0]["package"]["version"] = core
        rewrite_json(composer, data)
        composer_lock = self.api / "composer.lock"
        data = json.loads(composer_lock.read_text())
        next(x for x in data["packages"] if x["name"] == "execkernel/execkernel")["version"] = core
        rewrite_json(composer_lock, data)

    def snapshot(self) -> dict[str, bytes]:
        values: dict[str, bytes] = {}
        for file in CORE_FILES:
            values["core/" + file] = (self.core / file).read_bytes()
        for file in API_FILES:
            values["api/" + file] = (self.api / file).read_bytes()
        return values

    def test_three_versions_independent_check_idempotent_and_preserve_examples(self) -> None:
        self.set_versions("0.2.1", "1.3.0", "0.5.7")
        original = self.snapshot()
        result = self.cli("--check")
        self.assertEqual(result.returncode, 1, result.stderr)
        self.assertEqual(self.snapshot(), original, "check mode must never mutate")
        result = self.cli()
        self.assertEqual(result.returncode, 0, result.stderr)
        changed = {path for path, data in self.snapshot().items() if data != original[path]}
        self.assertEqual(
            changed,
            {
                "core/README.md", "core/README.es.md",
                "core/docs/en/reference/version-compatibility.md",
                "core/docs/es/reference/version-compatibility.md",
                "api/README.md", "api/README.es.md",
            },
        )
        en = (self.core / "docs/en/reference/version-compatibility.md").read_text()
        es = (self.core / "docs/es/reference/version-compatibility.md").read_text()
        self.assertIn("API version " + chr(96) + "1.3.0", en)
        self.assertIn("versión API " + chr(96) + "1.3.0", es)
        self.assertIn("execkernel/execkernel: 0.2.1", en)
        self.assertIn("execkernel/execkernel: 0.2.1", es)
        self.assertIn("version " + chr(96) + "0.5.7", en)
        self.assertIn("versión " + chr(96) + "0.5.7", es)
        self.assertEqual(en.count("0.2.0-rc.2"), 2, "SemVer explanations must stay unchanged")
        self.assertEqual(es.count("0.2.0-rc.2"), 2)
        self.assertIn("Version: v0.2.1.", (self.core / "README.md").read_text())
        self.assertIn("Versión: v1.3.0.", (self.api / "README.es.md").read_text())
        updated = self.snapshot()
        self.assertEqual(self.cli("--check").returncode, 0)
        self.assertEqual(self.cli().returncode, 0)
        self.assertEqual(self.snapshot(), updated, "second sync must be byte-idempotent")

    def test_fails_closed_for_drifted_package_metadata(self) -> None:
        self.set_versions("0.2.1", "1.3.0", "0.5.7")
        path = self.core / "Application/sdk/js/package-lock.json"
        lock = json.loads(path.read_text())
        lock["packages"][""]["version"] = "0.5.6"
        rewrite_json(path, lock)
        original = self.snapshot()
        result = self.cli()
        self.assertEqual(result.returncode, 2)
        self.assertIn("disagrees", result.stderr)
        self.assertEqual(self.snapshot(), original)

    def test_fails_atomically_when_documentation_layout_changes(self) -> None:
        self.set_versions("0.2.1", "1.3.0", "0.5.7")
        path = self.core / "docs/es/reference/version-compatibility.md"
        text = path.read_text()
        text = "\n".join(
            line for line in text.split("\n") if not line.startswith("| API independiente |")
        )
        path.write_text(text)
        original = self.snapshot()
        result = self.cli()
        self.assertEqual(result.returncode, 2)
        self.assertIn("matched 0", result.stderr)
        self.assertEqual(self.snapshot(), original, "no partial writes on error")

    def test_sync_core_only_does_not_change_api_checkout(self) -> None:
        self.set_versions("0.2.1", "1.3.0", "0.5.7")
        before = (self.api / "README.md").read_bytes()
        self.assertEqual(self.cli(api=False).returncode, 0)
        self.assertEqual((self.api / "README.md").read_bytes(), before)
        self.assertIn("Version: v0.2.1.", (self.core / "README.md").read_text())

    def test_invalid_manifest_rejected_before_writing(self) -> None:
        manifest = self.core / "release/versions.json"
        rewrite_json(manifest, {"core": "0.2.0", "api": "0.2.0", "javascript_sdk": "v0.2.0"})
        before = self.snapshot()
        result = self.cli()
        self.assertEqual(result.returncode, 2)
        self.assertIn("Invalid release version", result.stderr)
        self.assertEqual(self.snapshot(), before)


if __name__ == "__main__":
    unittest.main()
