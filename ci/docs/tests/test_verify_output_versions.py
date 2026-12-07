import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch
import json

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from verify_output import canonical_files, expected_version_bytes, verify
from resolve_release import ReleaseError


class VersionOutputTest(unittest.TestCase):
    def setUp(self):
        self.pair = {
            "ready": True, "core_sha": "a"*40, "api_sha": "b"*40,
            "core_version": "0.3.1", "api_version": "0.4.2",
            "javascript_sdk_version": "0.5.3-rc.1",
        }

    def test_explicit_markers_and_binary(self):
        source = b"{{CORE_VERSION}}/{{API_VERSION}}/{{ JS_SDK_VERSION }}; DSL 1.0; 0.2.0"
        self.assertEqual(expected_version_bytes(source, self.pair, "page"),
                         b"0.3.1/0.4.2/0.5.3-rc.1; DSL 1.0; 0.2.0")
        opaque = b"\xff\x00{{user}}"
        self.assertEqual(expected_version_bytes(opaque, self.pair, "opaque"), opaque)
        for token in (b"{{UNKNOWN_VERSION}}", b"{{API_VERSOIN}}", b"{{API_VERSION", b"\xff{{API_VERSION}}"):
            with self.assertRaises(ReleaseError):
                expected_version_bytes(token, self.pair, "bad")

    def test_optional_resource_root_rejects_non_directory_and_symlink(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            self.assertEqual(canonical_files(root, "assets"), {})
            resource = root / "docs/assets"
            resource.parent.mkdir()
            resource.write_text("not a directory")
            with self.assertRaisesRegex(ReleaseError, "Invalid"):
                canonical_files(root, "assets")
            resource.unlink()
            resource.symlink_to(root / "absent")
            with self.assertRaisesRegex(ReleaseError, "symlink"):
                canonical_files(root, "assets")

    def test_output_gate_rejects_stale_download_and_unresolved_page(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            core, api, out = (root / s for s in ("core", "api", "output"))
            def put(path, data):
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(data)
            # Do not create empty resource roots: Git cannot preserve them.
            slug = "getting-started/http-api-quickstart"
            put(core / "website/docs-navigation.json",
                json.dumps([{"pages": [{"owner":"api", "slug":slug}]}]).encode())
            for lang in ("en", "es"):
                put(api / f"docs/{lang}/{slug}.md", b"API {{API_VERSION}}")
                put(out / (("es/" if lang=="es" else "") + slug + "/index.html"), b"<html>API 0.4.2</html>")
            for prefix in ("", "es/"):
                put(out / (prefix+"index.html"), b"redirect")
            put(api / "docs/examples/compose.yaml", b"image: execkernel/api:{{API_VERSION}}\n")
            download = out / "examples/compose.yaml"
            put(download, b"image: execkernel/api:0.4.2\n")
            with patch("verify_output.resolve", return_value=self.pair):
                self.assertEqual(verify(core, api, out, stamp=False)["resources"], 1)
                put(download, b"image: execkernel/api:0.2.0\n")
                with self.assertRaisesRegex(ReleaseError, "Stale"):
                    verify(core, api, out, stamp=False)
                put(download, b"image: execkernel/api:0.4.2\n")
                page = out / (slug+"/index.html")
                put(page, b"<html>API {{API_VERSION}}</html>")
                with self.assertRaisesRegex(ReleaseError, "Unresolved"):
                    verify(core, api, out, stamp=False)
                put(page, b"<html>API 0.2.0</html>")
                with self.assertRaisesRegex(ReleaseError, "Missing release version"):
                    verify(core, api, out, stamp=False)
