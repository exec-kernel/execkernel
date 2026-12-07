"""Directed tests for independent overviews and fail-closed metadata publication."""
import copy
import json
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT / "tools/release"))
from render_dockerhub import NAMES, generate, render
from sync_showcase import synchronize
from update_dockerhub import expected_digests, update, Hub

VERSIONS = {"core": "1.2.3", "api": "2.3.4", "javascript_sdk": "3.4.5", "showcase": "4.5.6"}
DIGESTS = {n: "sha256:" + str(i+1)*64 for i, n in enumerate(NAMES)}

class FakeHub:
    def __init__(self):
        self.state = {name: {
            "description": "old", "full_description": "old overview",
            "tags": {
                (VERSIONS["api"] if name in ("api", "web") else VERSIONS["showcase"]):
                    {"digest": DIGESTS[name], "platforms": [("linux", "amd64", "")], "status": "active"},
                "0.2.0": {"digest": "sha256:" + "0"*64, "platforms": [("linux", "amd64", "")], "status": "active"},
            },
            "categories": ["Developer tools"], "is_private": False, "is_automated": False,
            "immutable_tags_settings": {"enabled": False}, "admin": True,
        } for name in NAMES}
        self.patches = []
        self.authed = False
        self.change_after_patch = False
        self.concurrent = False

    def snapshot(self, name, authenticated=False):
        result = copy.deepcopy(self.state[name])
        if authenticated and self.concurrent:
            result["description"] = "concurrent edit"
        return result

    def authenticate(self, identifier, secret):
        self.authed = True

    def patch_text(self, name, desired):
        self.patches.append((name, copy.deepcopy(desired)))
        self.state[name].update(desired)
        if self.change_after_patch:
            self.state[name]["categories"] = ["unexpected"]

class DockerHubRelease(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        for relative in ("release/versions.json", "demos/shared/ui/release-versions.json",
                         "demos/compose.yaml", "demos/compose.smoke.yaml"):
            dest = self.root / relative
            dest.parent.mkdir(parents=True, exist_ok=True)
            dest.write_bytes((ROOT / relative).read_bytes())
        import shutil
        shutil.copytree(ROOT / "tools/release/dockerhub", self.root / "tools/release/dockerhub")
        (self.root / "release/versions.json").write_text(json.dumps({k:v for k,v in VERSIONS.items() if k != "showcase"}))
        synchronize(self.root, VERSIONS["showcase"], False)
        _, self.desired = render(self.root)

    def test_correct_markers_and_prebuilt(self):
        api = self.desired["api"]["full_description"]
        web = self.desired["web"]["full_description"]
        portal = self.desired["showcase-web"]["full_description"]
        php = self.desired["showcase-php"]["full_description"]
        node = self.desired["showcase-node"]["full_description"]
        for s in (api, web):
            self.assertIn("execkernel/api:2.3.4", s)
            self.assertIn("execkernel/web:2.3.4", s)
            self.assertIn("execkernel-api/blob/v2.3.4/", s)
        self.assertIn("git clone --depth 1 --branch v1.2.3", portal)
        for name in ("web", "php", "node"):
            self.assertIn(f"execkernel/showcase-{name}:4.5.6", portal)
        self.assertIn("execkernel/api:2.3.4", portal)
        self.assertIn("docker compose pull\ndocker compose up -d --wait", portal)
        self.assertIn("Core / PHP SDK: `1.2.3`", php)
        self.assertIn("JavaScript SDK: `3.4.5`", node)
        for text in (api, web, portal, php, node):
            for old in ("0.2.0", "SHOWCASE_CORE_SHA256", "SHOWCASE_SDK_SHA256", "compose.images.yaml",
                        "composer-auth.json", "/examples/basic-demos/", "/production/docker-deployment/", "{{"):
                self.assertNotIn(old, text)
        self.assertIn("https://showcase.execkernel.org/webhook-lab/", node)

    def test_render_deterministic(self):
        a = generate(self.root, self.root / "a")
        b = generate(self.root, self.root / "b")
        self.assertEqual(a, b)
        self.assertEqual(set(a["repositories"]), set(NAMES))
        self.assertEqual(a["repositories"]["api"]["tag"], "2.3.4")
        self.assertEqual(a["repositories"]["showcase-node"]["tag"], "4.5.6")

    def test_unknown_marker(self):
        path = self.root / "tools/release/dockerhub/api.md"
        path.write_text(path.read_text() + "\n{{UNKNOWN}}\n")
        with self.assertRaises(ValueError):
            render(self.root)

    def test_digest_input_exact(self):
        self.assertEqual(expected_digests(DIGESTS), DIGESTS)
        for data in ({}, {**DIGESTS, "unexpected":"x"}, {**DIGESTS, "api":"bad"}):
            with self.assertRaises(ValueError):
                expected_digests(data)

    def test_read_only_never_authenticates(self):
        hub = FakeHub()
        self.assertEqual(update(hub, VERSIONS, self.desired, DIGESTS), list(NAMES))
        self.assertFalse(hub.authed)
        self.assertEqual(hub.patches, [])

    def test_wrong_digest_prevents_all_writes(self):
        hub = FakeHub()
        bad = {**DIGESTS, "showcase-node": "sha256:" + "9"*64}
        with self.assertRaisesRegex(ValueError, "registry digest"):
            update(hub, VERSIONS, self.desired, bad, apply=True)
        self.assertFalse(hub.authed)
        self.assertEqual(hub.patches, [])

    def test_missing_platform_prevents_all_writes(self):
        hub = FakeHub()
        hub.state["showcase-node"]["tags"][VERSIONS["showcase"]]["platforms"] = [("linux","arm64","")]
        with self.assertRaisesRegex(ValueError, "linux/amd64"):
            update(hub, VERSIONS, self.desired, DIGESTS, apply=True)
        self.assertFalse(hub.authed)
        self.assertEqual(hub.patches, [])

    def test_only_text_updates_and_idempotent(self):
        hub = FakeHub()
        before = copy.deepcopy(hub.state)
        self.assertEqual(update(hub, VERSIONS, self.desired, DIGESTS, apply=True), list(NAMES))
        self.assertEqual(len(hub.patches), 5)
        for name, patch in hub.patches:
            self.assertEqual(set(patch), {"description", "full_description"})
            for field in ("tags","categories","is_private","immutable_tags_settings","is_automated"):
                self.assertEqual(before[name][field], hub.state[name][field])
        hub.authed = False
        self.assertEqual(update(hub, VERSIONS, self.desired, DIGESTS, apply=True), [])
        self.assertFalse(hub.authed)
        self.assertEqual(len(hub.patches), 5)

    def test_missing_permission_stops_before_writes(self):
        hub = FakeHub()
        hub.state["showcase-node"]["admin"] = False
        with self.assertRaisesRegex(ValueError, "admin permission"):
            update(hub, VERSIONS, self.desired, DIGESTS, apply=True)
        self.assertEqual(hub.patches, [])

    def test_concurrent_change_stops_before_writes(self):
        hub = FakeHub()
        hub.concurrent = True
        with self.assertRaisesRegex(ValueError, "concurrent change"):
            update(hub, VERSIONS, self.desired, DIGESTS, apply=True)
        self.assertEqual(hub.patches, [])

    def test_unexpected_post_patch_readback_stops(self):
        hub = FakeHub()
        hub.change_after_patch = True
        with self.assertRaisesRegex(ValueError, "Unexpected readback"):
            update(hub, VERSIONS, self.desired, DIGESTS, apply=True)
        self.assertEqual(len(hub.patches), 1)

    def test_real_client_rejects_nontext_fields_before_request(self):
        hub = Hub()
        with patch.object(hub, "request") as req:
            with self.assertRaisesRegex(ValueError, "Only description"):
                hub.patch_text("api", {"description":"x", "full_description":"y", "categories":[]})
            req.assert_not_called()

if __name__ == "__main__":
    unittest.main()
