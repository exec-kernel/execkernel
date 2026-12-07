#!/usr/bin/env python3
"""Verify Showcase release inputs and describe the exact local artifacts."""
from __future__ import annotations

import argparse
import base64
import hashlib
import json
import os
import re
import subprocess
import sys
import tarfile
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT / "tools/release"))
from sync_showcase import load_showcase, synchronize

PHP_APPS = ("graph-basics", "labels-metadata", "terminal-outputs", "context-conditions",
            "custom-rules", "chart-lab", "webhook-lab", "qr-pass",
            "returns-center", "product-configurator")
NODE_APPS = ("technical-support", "booking-assistant")
CORE_PACKAGE = "execkernel/execkernel"
SDK_PACKAGE = "@execkernel/sdk"

def require(condition, message):
    if not condition:
        raise ValueError(message)

def read(path):
    return json.loads(path.read_text())

def git(root, *args):
    return subprocess.check_output(["git", "-C", str(root), *args], text=True).strip()

def package(lock, name):
    return next((p for p in lock["packages"] if p["name"] == name), {})

def source_metadata(core, api):
    versions = load_showcase(core)
    require(not synchronize(core, versions["showcase"], True), "Stale Showcase metadata; run sync_showcase.py")
    sha = git(core, "rev-parse", "HEAD")
    inline = read(api / "composer.json")
    repo = inline["repositories"][0]["package"]
    locked = package(read(api / "composer.lock"), CORE_PACKAGE)
    require(inline["require"][CORE_PACKAGE] == repo["version"] == locked.get("version") == versions["core"],
            "API Core dependency version disagrees with release metadata")
    require(repo["name"] == CORE_PACKAGE and
            repo["source"]["reference"] == repo["dist"]["reference"] ==
            locked["source"]["reference"] == locked["dist"]["reference"] == sha,
            f"API must pin the actual Core HEAD {sha}")
    sdk = read(core / "Application/sdk/js/package.json")
    lock = read(core / "Application/sdk/js/package-lock.json")
    require(sdk["name"] == SDK_PACKAGE and sdk["version"] == lock["version"] ==
            lock["packages"][""]["version"] == versions["javascript_sdk"],
            "SDK package and lock must agree with release metadata")
    require(not git(core, "status", "--porcelain", "--untracked-files=normal"),
            "Core worktree must be clean; seal the commit before packaging")
    require(not git(api, "status", "--porcelain", "--untracked-files=normal"),
            "API worktree must be clean; seal its real Core pin before packaging")
    return versions, sha

def artifact_names(versions):
    return (f'execkernel-{versions["core"]}.zip',
            f'execkernel-sdk-{versions["javascript_sdk"]}.tgz')

def verify_dependencies(demo, versions, sdk_sri):
    core_name, sdk_name = artifact_names(versions)
    php_dirs = [demo / app / "backend" for app in PHP_APPS] + [demo / "infrastructure/smoke"]
    for folder in php_dirs:
        manifest = read(folder / "composer.json")
        inline = manifest["repositories"][0]["package"]
        locked = package(read(folder / "composer.lock"), CORE_PACKAGE)
        require(inline["name"] == CORE_PACKAGE and
                manifest["require"][CORE_PACKAGE] == inline["version"] == locked.get("version") == versions["core"],
                f"Stale Core dependency: {folder}")
        for p in (inline, locked):
            require(p["dist"]["url"] == f"file:///dist/{core_name}" and
                    p["dist"]["reference"] == f'v{versions["core"]}',
                    f"Stale Core artifact reference: {folder}")
    node_dirs = [demo / app / "backend" for app in NODE_APPS] + [demo / "infrastructure/smoke"]
    for folder in node_dirs:
        manifest = read(folder / "package.json")
        lock = read(folder / "package-lock.json")["packages"]
        dep = f"file:../../.artifacts/{sdk_name}"
        installed = lock["node_modules/" + SDK_PACKAGE]
        require(manifest["dependencies"][SDK_PACKAGE] == lock[""]["dependencies"][SDK_PACKAGE] ==
                installed["resolved"] == dep, f"Stale SDK artifact reference: {folder}")
        require(installed["version"] == versions["javascript_sdk"] and installed["integrity"] == sdk_sri,
                f"SDK lock version or SHA-512 does not match the archive: {folder}")

def sha256(path):
    return hashlib.sha256(path.read_bytes()).hexdigest()

def artifact_metadata(demo, versions, core_ref, artifacts):
    core_name, sdk_name = artifact_names(versions)
    core_zip, sdk_tar = artifacts / core_name, artifacts / sdk_name
    require(core_zip.is_file() and sdk_tar.is_file(), "Expected versioned Core ZIP and SDK TGZ")
    with zipfile.ZipFile(core_zip) as archive:
        names = set(archive.namelist())
        require({"LICENSE", "bin/execkernel", "Application/sdk/js/index.js", "composer.json"} <= names,
                "Core archive is incomplete")
        require(not any(x.startswith(("vendor/", "demos/", ".git/", "node_modules/", "release/", "tools/release/")) for x in names),
                "Core archive contains excluded distribution files")
        require(json.loads(archive.read("composer.json"))["name"] == CORE_PACKAGE, "Unexpected Core package")
    with tarfile.open(sdk_tar, "r:gz") as archive:
        sdk = json.load(archive.extractfile("package/package.json"))
        require(sdk["name"] == SDK_PACKAGE and sdk["version"] == versions["javascript_sdk"],
                "SDK tarball package metadata disagrees with release metadata")
    sri = "sha512-" + base64.b64encode(hashlib.sha512(sdk_tar.read_bytes()).digest()).decode()
    verify_dependencies(demo, versions, sri)
    return {
        "SHOWCASE_CORE_VERSION": versions["core"],
        "SHOWCASE_API_VERSION": versions["api"],
        "SHOWCASE_SDK_VERSION": versions["javascript_sdk"],
        "SHOWCASE_VERSION": versions["showcase"],
        "SHOWCASE_CORE_REF": core_ref,
        "SHOWCASE_CORE_SHA256": sha256(core_zip),
        "SHOWCASE_SDK_SHA256": sha256(sdk_tar),
    }

def image_defaults(versions):
    return {
        "SHOWCASE_API_IMAGE": f'execkernel/api:{versions["api"]}',
        "SHOWCASE_WEB_IMAGE": f'execkernel/web:{versions["api"]}',
        "SHOWCASE_PORTAL_IMAGE": f'execkernel/showcase-web:{versions["showcase"]}',
        "SHOWCASE_PHP_IMAGE": f'execkernel/showcase-php:{versions["showcase"]}',
        "SHOWCASE_NODE_IMAGE": f'execkernel/showcase-node:{versions["showcase"]}',
    }

def safe_image(value):
    # Compose env files are consumed by shell too; never allow executable syntax.
    return bool(re.fullmatch(r"[a-zA-Z0-9][a-zA-Z0-9_.:/@-]*", value))

def build_images(versions, core_ref):
    images = image_defaults(versions)
    # Build outputs must never replace a local copy of a published stable image.
    for key in ("SHOWCASE_PORTAL_IMAGE", "SHOWCASE_PHP_IMAGE", "SHOWCASE_NODE_IMAGE"):
        images[key] += "-candidate-" + core_ref[:12]
    return images

def verify_build_images(images):
    require(all(safe_image(x) for x in images.values()), "Invalid image reference")
    for key in ("SHOWCASE_PORTAL_IMAGE", "SHOWCASE_PHP_IMAGE", "SHOWCASE_NODE_IMAGE"):
        name = images[key]
        require(not name.startswith(("execkernel/api:", "execkernel/web:")),
                "A Showcase build cannot replace an API image")
        require(bool(re.search(r":(?:[A-Za-z0-9_.-]*-)?candidate-[A-Za-z0-9_.-]+$", name)),
                f"Expected an explicit local candidate tag for {key}")
    require(len(set(images.values())) == len(images), "Build image references must be distinct")

def write_env(path, metadata, versions):
    images = {key: os.environ.get(key) or value for key, value in build_images(versions, metadata["SHOWCASE_CORE_REF"]).items()}
    verify_build_images(images)
    path.write_text("".join(f"{key}={value}\n" for key, value in {**metadata, **images}.items()))
    path.chmod(0o600)

def check_env(path, metadata, versions):
    values = {}
    for line in path.read_text().splitlines():
        key, value = line.split("=", 1)
        require(key not in values, f"Duplicate release.env key: {key}")
        values[key] = value
    require(set(values) == set(metadata) | set(image_defaults(versions)), "Unexpected or missing release.env fields")
    require(all(values[k] == v for k, v in metadata.items()), "Stale release.env versions, Core ref or archive hashes")
    verify_build_images({k: values[k] for k in image_defaults(versions)})

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=("preflight", "write-env", "check-env"))
    parser.add_argument("api", type=Path)
    parser.add_argument("--core-root", type=Path, default=ROOT)
    parser.add_argument("--artifacts", type=Path)
    args = parser.parse_args()
    core = args.core_root.resolve()
    try:
        versions, sha = source_metadata(core, args.api.resolve())
        if args.action == "preflight":
            print(versions["core"], versions["api"], versions["javascript_sdk"], versions["showcase"], sha)
            return 0
        artifacts = args.artifacts or core / "demos/.artifacts"
        metadata = artifact_metadata(core / "demos", versions, sha, artifacts)
        if args.action == "write-env":
            write_env(artifacts / "release.env", metadata, versions)
        else:
            check_env(artifacts / "release.env", metadata, versions)
        print(f"Showcase artifact metadata {args.action} OK")
        return 0
    except (OSError, ValueError, KeyError, TypeError, subprocess.CalledProcessError, zipfile.BadZipFile, tarfile.TarError) as error:
        print(f"Showcase release ERROR: {error}", file=sys.stderr)
        return 2

if __name__ == "__main__":
    raise SystemExit(main())
