#!/usr/bin/env python3
"""Synchronize only approved package-version references in bilingual documentation.

Release versions come from release/versions.json. This tool deliberately does
not edit package manifests, dependency pins, lockfiles, or SemVer examples.
"""
from __future__ import annotations

import argparse
import json
import re
import sys
from pathlib import Path

VERSION = re.compile(
    r"(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)"
    r"(?:-[0-9A-Za-z]+(?:[.-][0-9A-Za-z]+)*)?"
)

# Exact path + anchored row, not a global replacement of version numbers.
# Each expression must have three groups: before / existing version / after.
RULES: dict[str, list[tuple[str, str, str]]] = {
    "core": [
        ("README.md", "core", r"(?m)^(Version: v)([^\s]+?)(\. )"),
        ("README.es.md", "core", r"(?m)^(Versión: v)([^\s]+?)(\. )"),
        (
            "docs/en/reference/version-compatibility.md", "api",
            r"(?m)^(\| Standalone API \| API version \x60)([^\x60\n]+)(\x60;)"
        ),
        (
            "docs/en/reference/version-compatibility.md", "core",
            r"(?m)^(\| Standalone API \|[^\n]*?execkernel/execkernel: )"
            r"([^\x60\n]+)(\x60)"
        ),
        (
            "docs/en/reference/version-compatibility.md", "javascript_sdk",
            r"(?m)^(\| JavaScript SDK \| \x60@execkernel/sdk\x60, version \x60)"
            r"([^\x60\n]+)(\x60, CommonJS)"
        ),
        (
            "docs/es/reference/version-compatibility.md", "api",
            r"(?m)^(\| API independiente \| versión API \x60)([^\x60\n]+)(\x60;)"
        ),
        (
            "docs/es/reference/version-compatibility.md", "core",
            r"(?m)^(\| API independiente \|[^\n]*?execkernel/execkernel: )"
            r"([^\x60\n]+)(\x60)"
        ),
        (
            "docs/es/reference/version-compatibility.md", "javascript_sdk",
            r"(?m)^(\| SDK JavaScript \| \x60@execkernel/sdk\x60, versión \x60)"
            r"([^\x60\n]+)(\x60, CommonJS)"
        ),
    ],
    "api": [
        ("README.md", "api", r"(?m)^(Version: v)([^\s]+?)(\. )"),
        ("README.es.md", "api", r"(?m)^(Versión: v)([^\s]+?)(\. )"),
    ],
}


class SyncError(ValueError):
    """Invalid source, metadata or an unexpectedly changed document layout."""


def load_manifest(path: Path) -> dict[str, str]:
    data = json.loads(path.read_text(encoding="utf-8"))
    fields = {"core", "api", "javascript_sdk"}
    if not isinstance(data, dict) or set(data) != fields:
        raise SyncError("Version manifest must contain exactly: core, api, javascript_sdk")
    for key, value in data.items():
        if not isinstance(value, str) or not VERSION.fullmatch(value):
            raise SyncError(f"Invalid release version for {key}: {value!r}")
    return data


def assert_package_metadata(core: Path, api: Path | None, versions: dict[str, str]) -> None:
    sdk = json.loads((core / "Application/sdk/js/package.json").read_text())
    sdk_lock = json.loads((core / "Application/sdk/js/package-lock.json").read_text())
    if not (
        sdk.get("name") == "@execkernel/sdk"
        and sdk.get("version") == versions["javascript_sdk"]
        and sdk_lock.get("version") == versions["javascript_sdk"]
        and sdk_lock["packages"][""].get("version") == versions["javascript_sdk"]
    ):
        raise SyncError("SDK package.json or package-lock.json disagrees with release manifest")
    if api is not None:
        composer = json.loads((api / "composer.json").read_text())
        composer_lock = json.loads((api / "composer.lock").read_text())
        core_locked = next(
            (item for item in composer_lock["packages"]
             if item["name"] == "execkernel/execkernel"),
            None,
        )
        if (
            composer.get("name") != "execkernel/execkernel-api"
            or composer["require"].get("execkernel/execkernel") != versions["core"]
            or composer["repositories"][0]["package"]["version"] != versions["core"]
            or core_locked is None
            or core_locked["version"] != versions["core"]
        ):
            raise SyncError("API Composer dependency/lock disagrees with Core release version")


def synchronized_content(
    path: Path, rules: list[tuple[str, str]], versions: dict[str, str]
) -> tuple[str, str]:
    if not path.is_file() or path.is_symlink():
        raise SyncError(f"Expected regular documentation file: {path}")
    before = path.read_text(encoding="utf-8")
    content = before
    for field, regex in rules:
        pattern = re.compile(regex)

        def replace(match: re.Match[str]) -> str:
            original = match.group(2)
            if not VERSION.fullmatch(original):
                raise SyncError(f"Unexpected version in {path.name}: {original!r}")
            return match.group(1) + versions[field] + match.group(3)

        content, count = pattern.subn(replace, content)
        if count != 1:
            raise SyncError(
                f"Expected exactly one {field} reference in {path}; matched {count}"
            )
    return before, content


def synchronize(
    core: Path, api: Path | None, manifest: Path, check_only: bool
) -> tuple[bool, list[Path]]:
    versions = load_manifest(manifest)
    assert_package_metadata(core, api, versions)
    roots: dict[str, Path] = {"core": core}
    if api is not None:
        roots["api"] = api
    # Stage all results before changing anything: a missing/ambiguous section
    # must not leave the repositories half-updated.
    pending: list[tuple[Path, str]] = []
    for owner, root in roots.items():
        rules_by_file: dict[str, list[tuple[str, str]]] = {}
        for file, field, pattern in RULES[owner]:
            rules_by_file.setdefault(file, []).append((field, pattern))
        for filename, rules in rules_by_file.items():
            dest = root / filename
            old, new = synchronized_content(dest, rules, versions)
            if new != old:
                pending.append((dest, new))
    if not check_only:
        for path, content in pending:
            path.write_text(content, encoding="utf-8")
    return not pending, [path for path, _ in pending]


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument(
        "--core-root", type=Path,
        default=Path(__file__).resolve().parents[2],
        help="Core repository checkout (default: repository containing this tool)"
    )
    parser.add_argument(
        "--api-root", type=Path,
        help="Optional API checkout; required to synchronize API README EN/ES"
    )
    parser.add_argument("--manifest", type=Path, help="Override release/versions.json")
    parser.add_argument(
        "--check", action="store_true", help="Exit nonzero on stale docs; never write"
    )
    args = parser.parse_args()
    core = args.core_root.resolve()
    api = args.api_root.resolve() if args.api_root is not None else None
    manifest = args.manifest.resolve() if args.manifest else core / "release/versions.json"
    try:
        current, changed = synchronize(core, api, manifest, args.check)
    except (OSError, ValueError, KeyError) as error:
        print(f"Version synchronization ERROR: {error}", file=sys.stderr)
        return 2
    for path in changed:
        print(f"{'OUTDATED' if args.check else 'UPDATED'} {path}")
    if args.check and not current:
        return 1
    print(
        f"{'CHECK OK' if args.check else 'SYNC OK'}: "
        f"{len(changed)} file(s) {'outdated' if args.check else 'updated'}"
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
