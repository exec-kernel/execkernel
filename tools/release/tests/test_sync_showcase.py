"""Directed tests for independent Showcase versions and release input verification."""
import base64
import hashlib
import importlib.util
import io
import json
import subprocess
import sys
import tarfile
import tempfile
import unittest
import zipfile
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT / "tools/release"))
from sync_showcase import METADATA, load_showcase, synchronize

spec = importlib.util.spec_from_file_location(
    "release_metadata", ROOT / "demos/infrastructure/scripts/release_metadata.py"
)
release = importlib.util.module_from_spec(spec)
spec.loader.exec_module(release)

VERSIONS = {"core": "1.2.3", "api": "2.3.4", "javascript_sdk": "3.4.5", "showcase": "4.5.6"}


def write(root, relative, data):
    path = root / relative
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(data, indent=2) + "\n" if not isinstance(data, str) else data)
    return path


def commit(root):
    subprocess.run(["git", "-C", str(root), "add", "."], check=True, stdout=subprocess.DEVNULL)
    subprocess.run(["git", "-C", str(root), "-c", "user.name=Test", "-c", "user.email=test@example.invalid",
                    "commit", "-qm", "Fixture"], check=True)
    return release.git(root, "rev-parse", "HEAD")


class ShowcaseVersions(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.core = self.root / "core"
        self.api = self.root / "api"
        self.demo = self.core / "demos"
        for root in (self.core, self.api):
            root.mkdir()
            subprocess.run(["git", "init", "-q", str(root)], check=True)
        write(self.core, "release/versions.json", {k: v for k, v in VERSIONS.items() if k != "showcase"})
        write(self.core, "demos/compose.yaml",
              'image: ${SHOWCASE_API_IMAGE:-execkernel/api:0.2.0-c07}\n'
              'image: ${SHOWCASE_PORTAL_IMAGE:-execkernel/showcase-web:0.2.0}\n'
              'image: ${SHOWCASE_PHP_IMAGE:-execkernel/showcase-php:0.2.0}\n'
              'image: ${SHOWCASE_NODE_IMAGE:-execkernel/showcase-node:0.2.0}\n# graph schema 0.2.0\n')
        write(self.core, "demos/compose.smoke.yaml",
              'image: ${SHOWCASE_API_IMAGE:-execkernel/api:0.2.0-c07}\n'
              'image: ${SHOWCASE_WEB_IMAGE:-execkernel/web:0.2.0-c07}\n')
        (self.core / METADATA).parent.mkdir(parents=True, exist_ok=True)

    def sync(self):
        return synchronize(self.core, VERSIONS["showcase"], False)

    def seal(self, sdk_version=None, bad_pin=False):
        self.sync()
        sdk_version = sdk_version or VERSIONS["javascript_sdk"]
        write(self.core, "Application/sdk/js/package.json", {"name": release.SDK_PACKAGE, "version": sdk_version})
        write(self.core, "Application/sdk/js/package-lock.json",
              {"version": sdk_version, "packages": {"": {"version": sdk_version}}})
        sha = commit(self.core)
        ref = "0"*40 if bad_pin else sha
        package = {"name": release.CORE_PACKAGE, "version": VERSIONS["core"],
                   "source": {"reference": ref}, "dist": {"reference": ref}}
        write(self.api, "composer.json", {"require": {release.CORE_PACKAGE: VERSIONS["core"]},
                                        "repositories": [{"package": package}]})
        write(self.api, "composer.lock", {"packages": [package]})
        commit(self.api)
        return sha

    def artifacts(self):
        artifacts = self.root / "artifacts"
        artifacts.mkdir()
        core_name, sdk_name = release.artifact_names(VERSIONS)
        with zipfile.ZipFile(artifacts / core_name, "w") as archive:
            for name in ("LICENSE", "bin/execkernel", "Application/sdk/js/index.js"):
                archive.writestr(name, "fixture")
            archive.writestr("composer.json", json.dumps({"name": release.CORE_PACKAGE}))
        with tarfile.open(artifacts / sdk_name, "w:gz") as archive:
            payload = json.dumps({"name": release.SDK_PACKAGE, "version": VERSIONS["javascript_sdk"]}).encode()
            info = tarfile.TarInfo("package/package.json")
            info.size = len(payload)
            archive.addfile(info, io.BytesIO(payload))
        sri = "sha512-" + base64.b64encode(hashlib.sha512((artifacts / sdk_name).read_bytes()).digest()).decode()
        php = {"name": release.CORE_PACKAGE, "version": VERSIONS["core"],
               "dist": {"url": "file:///dist/" + core_name, "reference": "v" + VERSIONS["core"]}}
        for path in [app + "/backend" for app in release.PHP_APPS] + ["infrastructure/smoke"]:
            write(self.demo, path + "/composer.json",
                  {"require": {release.CORE_PACKAGE: VERSIONS["core"]}, "repositories": [{"package": php}]})
            write(self.demo, path + "/composer.lock", {"packages": [php]})
        dep = "file:../../.artifacts/" + sdk_name
        for path in [app + "/backend" for app in release.NODE_APPS] + ["infrastructure/smoke"]:
            write(self.demo, path + "/package.json", {"dependencies": {release.SDK_PACKAGE: dep}})
            write(self.demo, path + "/package-lock.json",
                  {"packages": {"": {"dependencies": {release.SDK_PACKAGE: dep}},
                                "node_modules/" + release.SDK_PACKAGE:
                                {"version": VERSIONS["javascript_sdk"], "resolved": dep, "integrity": sri}}})
        return artifacts

    def test_independent_generated_metadata(self):
        self.assertEqual(len(self.sync()), 3)
        self.assertEqual(load_showcase(self.core), VERSIONS)
        self.assertIn("execkernel/api:2.3.4", (self.demo / "compose.yaml").read_text())
        for image in ("showcase-web", "showcase-php", "showcase-node"):
            self.assertIn(f"execkernel/{image}:4.5.6", (self.demo / "compose.yaml").read_text())
        self.assertIn("execkernel/web:2.3.4", (self.demo / "compose.smoke.yaml").read_text())
        self.assertIn("graph schema 0.2.0", (self.demo / "compose.yaml").read_text())
        self.assertEqual(self.sync(), [])

    def test_check_does_not_write(self):
        self.sync()
        path = self.core / METADATA
        before = path.read_bytes()
        self.assertEqual(synchronize(self.core, "4.5.7", True), [path, self.demo / "compose.yaml"])
        self.assertEqual(path.read_bytes(), before)

    def test_invalid_showcase_version(self):
        with self.assertRaises(ValueError):
            synchronize(self.core, "4.5;invalid", False)

    def test_no_implicit_showcase_version_on_write(self):
        self.sync()
        with self.assertRaises(ValueError):
            synchronize(self.core, None, False)

    def test_ambiguous_compose_does_not_write(self):
        path = self.demo / "compose.yaml"
        path.write_text(path.read_text() * 2)
        with self.assertRaises(ValueError):
            self.sync()
        self.assertFalse((self.core / METADATA).exists())

    def test_real_git_pin(self):
        sha = self.seal()
        self.assertEqual(release.source_metadata(self.core, self.api), (VERSIONS, sha))

    def test_mismatched_pin_fails(self):
        self.seal(bad_pin=True)
        with self.assertRaisesRegex(ValueError, "actual Core HEAD"):
            release.source_metadata(self.core, self.api)

    def test_sdk_manifest_mismatch_fails(self):
        self.seal(sdk_version="3.4.6")
        with self.assertRaisesRegex(ValueError, "SDK package and lock"):
            release.source_metadata(self.core, self.api)

    def test_dirty_source_fails(self):
        self.seal()
        write(self.core, "dirty.txt", "not committed")
        with self.assertRaisesRegex(ValueError, "worktree must be clean"):
            release.source_metadata(self.core, self.api)

    def test_artifact_names_and_images(self):
        self.assertEqual(release.artifact_names(VERSIONS), ("execkernel-1.2.3.zip", "execkernel-sdk-3.4.5.tgz"))
        self.assertEqual(release.image_defaults(VERSIONS), {
            "SHOWCASE_API_IMAGE": "execkernel/api:2.3.4", "SHOWCASE_WEB_IMAGE": "execkernel/web:2.3.4",
            "SHOWCASE_PORTAL_IMAGE": "execkernel/showcase-web:4.5.6",
            "SHOWCASE_PHP_IMAGE": "execkernel/showcase-php:4.5.6",
            "SHOWCASE_NODE_IMAGE": "execkernel/showcase-node:4.5.6"})

    def test_artifact_hashes_and_env(self):
        artifacts = self.artifacts()
        data = release.artifact_metadata(self.demo, VERSIONS, "a"*40, artifacts)
        self.assertEqual(data["SHOWCASE_CORE_VERSION"], "1.2.3")
        self.assertEqual(data["SHOWCASE_API_VERSION"], "2.3.4")
        self.assertEqual(data["SHOWCASE_SDK_VERSION"], "3.4.5")
        self.assertEqual(data["SHOWCASE_VERSION"], "4.5.6")
        self.assertEqual(len(data["SHOWCASE_CORE_SHA256"]), 64)
        self.assertEqual(len(data["SHOWCASE_SDK_SHA256"]), 64)
        env = artifacts / "release.env"
        with patch.dict("os.environ", {}, clear=True):
            release.write_env(env, data, VERSIONS)
        release.check_env(env, data, VERSIONS)
        env.write_text(env.read_text().replace("SHOWCASE_CORE_VERSION=1.2.3", "SHOWCASE_CORE_VERSION=1.2.4"))
        with self.assertRaisesRegex(ValueError, "Stale release.env"):
            release.check_env(env, data, VERSIONS)

    def test_stale_dependency_rejected(self):
        artifacts = self.artifacts()
        path = self.demo / "graph-basics/backend/composer.json"
        value = release.read(path)
        value["repositories"][0]["package"]["dist"]["url"] = "file:///dist/execkernel-0.2.0.zip"
        path.write_text(json.dumps(value))
        with self.assertRaisesRegex(ValueError, "Stale Core artifact"):
            release.artifact_metadata(self.demo, VERSIONS, "a"*40, artifacts)

    def test_sdk_integrity_rejected(self):
        artifacts = self.artifacts()
        path = self.demo / "technical-support/backend/package-lock.json"
        value = release.read(path)
        value["packages"]["node_modules/" + release.SDK_PACKAGE]["integrity"] = "sha512-wrong"
        path.write_text(json.dumps(value))
        with self.assertRaisesRegex(ValueError, "SHA-512"):
            release.artifact_metadata(self.demo, VERSIONS, "a"*40, artifacts)

    def test_unsafe_shell_image_rejected(self):
        artifacts = self.artifacts()
        data = release.artifact_metadata(self.demo, VERSIONS, "a"*40, artifacts)
        with patch.dict("os.environ", {"SHOWCASE_API_IMAGE": "bad;false"}, clear=True):
            with self.assertRaisesRegex(ValueError, "Invalid image"):
                release.write_env(artifacts / "release.env", data, VERSIONS)


if __name__ == "__main__":
    unittest.main()
