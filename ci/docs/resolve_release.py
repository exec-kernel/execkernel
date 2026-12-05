#!/usr/bin/env python3
"""Resolve an approved Core/API pair for the documentation build.

The API's Composer lock is the authority for which Core revision may be
combined with API documentation. An API lagging Core is a *pending pair*,
never a mixed-documentation deployment.
"""
from __future__ import annotations

import argparse
import json
import re
import subprocess
import sys
from pathlib import Path

SHA = re.compile(r"[0-9a-f]{40}\Z")
CORE_REPO = "https://github.com/exec-kernel/execkernel.git"


class ReleaseError(ValueError):
    pass


def read_json(path: Path) -> dict:
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError) as error:
        raise ReleaseError(f"Unable to read valid JSON: {path}") from error
    if not isinstance(data, dict):
        raise ReleaseError(f"Expected JSON object: {path}")
    return data


def head(repo: Path) -> str:
    try:
        return subprocess.check_output(
            ["git", "-C", str(repo), "rev-parse", "HEAD"],
            text=True,
            stderr=subprocess.DEVNULL,
        ).strip()
    except subprocess.CalledProcessError as error:
        raise ReleaseError(f"Not a Git checkout: {repo}") from error


def resolve(core: Path, api: Path) -> dict:
    versions = read_json(core / "release/versions.json")
    if set(versions) != {"core", "api", "javascript_sdk"}:
        raise ReleaseError("Expected independent versions: core, api, javascript_sdk")
    core_head, api_head = head(core), head(api)
    if not SHA.fullmatch(core_head) or not SHA.fullmatch(api_head):
        raise ReleaseError("Invalid source revision")

    core_pkg = read_json(core / "composer.json")
    sdk_pkg = read_json(core / "Application/sdk/js/package.json")
    sdk_lock = read_json(core / "Application/sdk/js/package-lock.json")
    api_pkg = read_json(api / "composer.json")
    api_lock = read_json(api / "composer.lock")
    if core_pkg.get("name") != "execkernel/execkernel":
        raise ReleaseError("Unexpected Core Composer package")
    if api_pkg.get("name") != "execkernel/execkernel-api":
        raise ReleaseError("Unexpected API Composer package")
    if sdk_pkg.get("name") != "@execkernel/sdk":
        raise ReleaseError("Unexpected JS SDK package")
    if not (
        sdk_pkg.get("version")
        == sdk_lock.get("version")
        == sdk_lock.get("packages", {}).get("", {}).get("version")
        == versions["javascript_sdk"]
    ):
        raise ReleaseError("SDK/npm lock version mismatch")
    if api_pkg.get("require", {}).get("execkernel/execkernel") != versions["core"]:
        raise ReleaseError("API Composer requirement is not the Core release version")

    try:
        pkg = next(
            package for package in api_lock["packages"]
            if package["name"] == "execkernel/execkernel"
        )
        manifest = next(
            repository["package"] for repository in api_pkg["repositories"]
            if repository.get("type") == "package"
            and repository.get("package", {}).get("name") == "execkernel/execkernel"
        )
    except (KeyError, StopIteration, TypeError) as error:
        raise ReleaseError("Missing embedded pinned Core package") from error

    ref = pkg.get("source", {}).get("reference")
    source = pkg.get("source", {})
    dist = pkg.get("dist", {})
    embedded_src = manifest.get("source", {})
    embedded_dist = manifest.get("dist", {})
    if not (
        isinstance(ref, str)
        and SHA.fullmatch(ref)
        and source.get("type") == "git"
        and source.get("url") == CORE_REPO
        and dist.get("type") == "zip"
        and dist.get("reference") == ref
        and embedded_src.get("reference") == ref
        and embedded_dist.get("reference") == ref
        and embedded_src.get("url") == CORE_REPO
        and pkg.get("version") == manifest.get("version") == versions["core"]
    ):
        raise ReleaseError("API Core lock / source / dist do not identify one exact release")

    if not (core / "website/docs-navigation.json").is_file():
        raise ReleaseError("Missing canonical documentation navigation")
    if not (api / "docs/en").is_dir() or not (api / "docs/es").is_dir():
        raise ReleaseError("Missing API canonical bilingual docs")

    ready = ref == core_head
    return {
        "ready": ready,
        "core_sha": core_head,
        "api_sha": api_head,
        "api_locked_core_sha": ref,
        "core_version": versions["core"],
        "api_version": versions["api"],
        "javascript_sdk_version": versions["javascript_sdk"],
        "status": "ready" if ready else "pending-api-pin",
    }


def main() -> int:
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("--core-root", type=Path, required=True)
    p.add_argument("--api-root", type=Path, required=True)
    p.add_argument(
        "--github-output", type=Path,
        help="Append non-secret metadata to GitHub Actions GITHUB_OUTPUT",
    )
    p.add_argument(
        "--require-ready", action="store_true",
        help="Treat pending API pin as an error (local explicit builds)",
    )
    args = p.parse_args()
    try:
        result = resolve(args.core_root.resolve(), args.api_root.resolve())
    except (OSError, ReleaseError) as error:
        print(f"Documentation pair ERROR: {error}", file=sys.stderr)
        return 2
    print(json.dumps(result, indent=2))
    if args.github_output is not None:
        with args.github_output.open("a", encoding="utf-8") as file:
            for field in ("ready", "core_sha", "api_sha", "api_locked_core_sha", "status"):
                value = result[field]
                file.write(f"{field}={str(value).lower() if isinstance(value, bool) else value}\n")
    return 1 if args.require_ready and not result["ready"] else 0


if __name__ == "__main__":
    raise SystemExit(main())
