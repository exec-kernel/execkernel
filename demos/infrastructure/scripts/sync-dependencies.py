#!/usr/bin/env python3
"""Stage and regenerate only the Showcase's Core and SDK dependency locks."""
from __future__ import annotations

import argparse
import base64
import hashlib
import json
import os
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

from release_metadata import (
    ROOT, PHP_APPS, NODE_APPS, CORE_PACKAGE, SDK_PACKAGE, artifact_names,
    load_showcase, package, read, require, synchronize, verify_dependencies,
)

NODE_IMAGE = "node:22-bookworm-slim@sha256:be979e5523c76fa4d5ca4ebd3099078f220aa47ec39c48ad5b5df9314debd6eb"
# Runtime package metadata only; no root scripts, dev dependencies or archive settings.
RUNTIME_FIELDS = ("name", "description", "type", "autoload", "require", "conflict",
                  "replace", "provide", "bin", "license", "extra")

def dump(path, data):
    path.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n")

def consumer_dirs(demo):
    php = [demo / app / "backend" for app in PHP_APPS] + [demo / "infrastructure/smoke"]
    node = [demo / app / "backend" for app in NODE_APPS] + [demo / "infrastructure/smoke"]
    return php, node

def core_definition(core, version):
    source = read(core / "composer.json")
    require(source["name"] == CORE_PACKAGE, "Unexpected Core package name")
    result = {k: source[k] for k in RUNTIME_FIELDS if k in source}
    result["version"] = version
    result["dist"] = {"type": "zip", "url": f"file:///dist/execkernel-{version}.zip", "reference": f"v{version}"}
    return result

def composer_manifest(manifest, definition):
    require(manifest["require"].get(CORE_PACKAGE), "Expected an exact Core requirement")
    repos = [r for r in manifest["repositories"] if r.get("type") == "package"
             and r.get("package", {}).get("name") == CORE_PACKAGE]
    require(len(repos) == 1, "Expected exactly one inline Core repository")
    manifest["require"][CORE_PACKAGE] = definition["version"]
    repos[0]["package"] = definition
    return manifest

def composer_other_packages(lock):
    return {p["name"]: p for section in ("packages", "packages-dev")
            for p in lock.get(section, []) if p["name"] != CORE_PACKAGE}

def npm_other_packages(lock):
    return {k: v for k, v in lock["packages"].items() if k not in ("", "node_modules/" + SDK_PACKAGE)}

def docker_run(stage, cwd, image, entrypoint, args, mounts=()):
    command = ["docker", "run", "--rm", "--pull", "never",
               "--user", f"{os.getuid()}:{os.getgid()}",
               "-e", "HOME=/tmp", "-e", "COMPOSER_HOME=/tmp/composer-home",
               "-e", "COMPOSER_CACHE_DIR=/work/.composer-cache", "-e", "COMPOSER_AUTH={}",
               "-e", "npm_config_cache=/work/.npm-cache",
               "-e", "npm_config_userconfig=/tmp/user.npmrc",
               "-e", "npm_config_globalconfig=/tmp/global.npmrc",
               "-v", f"{stage}:/work", "-w", "/work/" + cwd.as_posix()]
    for mount in mounts:
        command += ["-v", mount]
    command += ["--entrypoint", entrypoint, image, *args]
    subprocess.run(command, check=True)

def sdk_pack(core, stage, versions, node_image):
    sdk = core / "Application/sdk/js"
    manifest, lock = read(sdk / "package.json"), read(sdk / "package-lock.json")
    require(manifest["name"] == SDK_PACKAGE and manifest["version"] == lock["version"] ==
            lock["packages"][""]["version"] == versions["javascript_sdk"],
            "Update SDK package version and npm lock before preparing consumers")
    artifacts = stage / "demos/.artifacts"
    artifacts.mkdir(parents=True)
    docker_run(stage, Path("."), node_image, "npm",
               ["pack", "/sdk", "--ignore-scripts", "--pack-destination", "/work/demos/.artifacts", "--silent"],
               [f"{sdk}:/sdk:ro"])
    tar = artifacts / artifact_names(versions)[1]
    require(tar.is_file(), "Expected the versioned SDK TGZ")
    return tar

def copy_inputs(core, stage):
    for folders, files in zip(consumer_dirs(core / "demos"),
                              (("composer.json", "composer.lock"), ("package.json", "package-lock.json"))):
        for folder in folders:
            relative = folder.relative_to(core)
            target = stage / relative
            target.mkdir(parents=True, exist_ok=True)
            for name in files:
                shutil.copy2(folder / name, target / name)

def regenerate(core, versions, stage, composer_image, node_image, allow_dependency_changes):
    docker_run(stage, Path("."), composer_image, "php",
               ["-r", 'exit(PHP_MAJOR_VERSION === 8 && PHP_MINOR_VERSION === 3 ? 0 : 1);'])
    copy_inputs(core, stage)
    tar = sdk_pack(core, stage, versions, node_image)
    sri = "sha512-" + base64.b64encode(hashlib.sha512(tar.read_bytes()).digest()).decode()
    definition = core_definition(core, versions["core"])
    php_dirs, node_dirs = consumer_dirs(stage / "demos")
    for folder in php_dirs:
        print("Composer:", folder.relative_to(stage), flush=True)
        manifest, lock = folder / "composer.json", folder / "composer.lock"
        before = read(lock)
        data = composer_manifest(read(manifest), definition)
        dump(manifest, data)
        docker_run(stage, folder.relative_to(stage), composer_image, "composer",
                   ["update", CORE_PACKAGE, "--no-install", "--minimal-changes",
                    "--no-interaction", "--no-progress", "--no-plugins", "--no-scripts", "--no-audit"])
        after = read(lock)
        require(allow_dependency_changes or composer_other_packages(before) == composer_other_packages(after),
                f"Unrelated Composer lock changes in {folder.relative_to(stage)}; review before accepting")
    dependency = "file:../../.artifacts/" + tar.name
    for folder in node_dirs:
        print("npm:", folder.relative_to(stage), flush=True)
        manifest, lock = folder / "package.json", folder / "package-lock.json"
        before = read(lock)
        data = read(manifest)
        require(SDK_PACKAGE in data["dependencies"], "Expected SDK dependency")
        # npm owns the entire lock. Remove then reinstall the one local dependency
        # through npm so even a changed TGZ at the same path gets a fresh SRI.
        docker_run(stage, folder.relative_to(stage), node_image, "npm",
                   ["uninstall", SDK_PACKAGE, "--package-lock-only", "--ignore-scripts", "--no-audit", "--no-fund"])
        docker_run(stage, folder.relative_to(stage), node_image, "npm",
                   ["install", SDK_PACKAGE + "@" + dependency, "--save-exact", "--package-lock-only",
                    "--ignore-scripts", "--no-audit", "--no-fund"])
        after = read(lock)
        require(allow_dependency_changes or npm_other_packages(before) == npm_other_packages(after),
                f"Unrelated npm lock changes in {folder.relative_to(stage)}; review before accepting")
    verify_dependencies(stage / "demos", versions, sri)
    return tar

def synchronize_dependencies(core, composer_image, node_image, check, allow_dependency_changes):
    versions = load_showcase(core)
    require(not synchronize(core, versions["showcase"], True), "Stale Showcase metadata; run sync_showcase.py first")
    with tempfile.TemporaryDirectory(prefix="execkernel-showcase-deps-") as directory:
        stage = Path(directory)
        tar = regenerate(core, versions, stage, composer_image, node_image, allow_dependency_changes)
        changes = []
        for folders, files in zip(consumer_dirs(stage / "demos"),
                                  (("composer.json", "composer.lock"), ("package.json", "package-lock.json"))):
            for folder in folders:
                for name in files:
                    source = folder / name
                    target = core / source.relative_to(stage)
                    if source.read_bytes() != target.read_bytes():
                        changes.append((source, target))
        for _, target in changes:
            print(f"{'OUTDATED' if check else 'UPDATED'} {target.relative_to(core)}")
        if not check:
            # No source changes until all 14 consumer manifests/locks passed.
            for source, target in changes:
                shutil.copyfile(source, target)
            destination = core / "demos/.artifacts"
            destination.mkdir(exist_ok=True)
            shutil.copyfile(tar, destination / tar.name)
            # A draft TGZ is not a prepared release. Never leave a stale env valid.
            (destination / "release.env").unlink(missing_ok=True)
        return len(changes)

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--core-root", type=Path, default=ROOT)
    parser.add_argument("--composer-image", required=True,
                        help="Pinned Composer tooling container with PHP 8.3 and runtime extensions")
    parser.add_argument("--node-image", default=NODE_IMAGE)
    parser.add_argument("--check", action="store_true", help="Regenerate in scratch and compare without changing the checkout")
    parser.add_argument("--allow-dependency-changes", action="store_true",
                        help="Explicitly allow solver changes beyond Core/SDK; review the resulting diff")
    args = parser.parse_args()
    try:
        count = synchronize_dependencies(args.core_root.resolve(), args.composer_image,
                                         args.node_image, args.check, args.allow_dependency_changes)
        print(f"Showcase dependency {'CHECK' if args.check else 'SYNC'}: {count} changed files")
        return int(args.check and count != 0)
    except (OSError, ValueError, KeyError, TypeError, subprocess.CalledProcessError) as error:
        print(f"Showcase dependency ERROR: {error}", file=sys.stderr)
        return 2

if __name__ == "__main__":
    raise SystemExit(main())
