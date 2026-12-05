"""Focused no-network tests for the documentation Worker domain binding gate."""
from __future__ import annotations

import importlib.util
import os
import subprocess
import sys
import unittest
from pathlib import Path
from unittest.mock import patch

SOURCE = Path(__file__).resolve().parents[1] / "ensure_domain.py"
spec = importlib.util.spec_from_file_location("docs_worker_domain", SOURCE)
assert spec and spec.loader
mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mod)


class DomainBindingTests(unittest.TestCase):
    def test_domain_parameters_are_fixed(self) -> None:
        self.assertEqual(mod.desired(), {
            "hostname": "docs.execkernel.org",
            "service": "execkernel-docs",
            "zone_id": "ee233cde9f92e09c9d370f4718cac5aa",
        })

    def test_dry_run_never_requires_credentials_or_network(self) -> None:
        env = dict(os.environ)
        for key in ("CLOUDFLARE_API_TOKEN", "CLOUDFLARE_ACCOUNT_ID", "DOCS_DEPLOY_AUTHORIZED"):
            env.pop(key, None)
        out = subprocess.run(
            [sys.executable, str(SOURCE)],
            env=env, capture_output=True, text=True, check=False,
        )
        self.assertEqual(out.returncode, 0)
        self.assertIn('"mode": "dry-run"', out.stdout)
        self.assertIn("docs.execkernel.org", out.stdout)

    def test_apply_requires_explicit_publication_gate(self) -> None:
        env = {**os.environ, "DOCS_DEPLOY_AUTHORIZED": "false"}
        out = subprocess.run(
            [sys.executable, str(SOURCE), "--apply"],
            env=env, capture_output=True, text=True, check=False,
        )
        self.assertEqual(out.returncode, 2)
        self.assertIn("publication switch", out.stderr)

    def test_attached_domain_is_idempotent(self) -> None:
        current = [{"hostname": mod.HOST, "service": mod.WORKER, "zone_id": mod.ZONE, "enabled": True}]
        with patch.object(mod, "request_json", return_value={"success": True, "result": current}) as call:
            self.assertEqual(mod.ensure("c" * 32, "dummy-token"), "already-attached")
            self.assertEqual(call.call_count, 1)
            self.assertEqual(call.call_args[0][0], "GET")

    def test_existing_unrelated_domain_not_overwritten(self) -> None:
        for record in (
            {"hostname": mod.HOST, "service": "another-worker", "enabled": True},
            {"hostname": mod.HOST, "service": mod.WORKER, "enabled": False},
        ):
            with self.subTest(record=record), patch.object(
                mod, "request_json", return_value={"success": True, "result": [record]}
            ) as call:
                with self.assertRaises(mod.DomainError):
                    mod.ensure("a" * 32, "dummy")
                self.assertEqual(call.call_count, 1)

    def test_attaches_once_when_available(self) -> None:
        with patch.object(
            mod, "request_json",
            side_effect=[{"success": True, "result": []}, {"success": True, "result": {"id": "test"}}],
        ) as call:
            self.assertEqual(mod.ensure("a" * 32, "dummy"), "attached")
            self.assertEqual(call.call_count, 2)
            self.assertEqual(call.call_args_list[-1].args[0], "PUT")
            self.assertEqual(call.call_args_list[-1].args[-1], mod.desired())


if __name__ == "__main__":
    unittest.main()
