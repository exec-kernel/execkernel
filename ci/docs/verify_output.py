#!/usr/bin/env python3
"""Verify Starlight output against both canonical sources and stamp release IDs.

Never uploads or deploys anything. _release.json is deterministic and is used
for detecting whether a compatible Core/API pair was already published.
"""
from __future__ import annotations

import argparse
import json
import re
import sys
from pathlib import Path

from resolve_release import ReleaseError, resolve
from check_site import check_site


VERSION_FIELDS = {
    b"CORE_VERSION": "core_version",
    b"API_VERSION": "api_version",
    b"JS_SDK_VERSION": "javascript_sdk_version",
}
VERSION_MARKER = re.compile(rb"\{\{[ \t]*([A-Z][A-Z0-9_]*)[ \t]*\}\}")
UNFINISHED_VERSION = re.compile(rb"\{\{[ \t]*[A-Z][A-Z0-9_]*_VERSION\b")


def expected_version_bytes(data: bytes, pair: dict, source: str) -> bytes:
    """Independently verify the explicit substitutions, not arbitrary numbers."""
    if not VERSION_MARKER.search(data) and not UNFINISHED_VERSION.search(data):
        return data
    try:
        data.decode("utf-8")
    except UnicodeDecodeError as error:
        raise ReleaseError(f"Version marker in non-UTF-8 resource: {source}") from error

    def replacement(match: re.Match[bytes]) -> bytes:
        field = VERSION_FIELDS.get(match[1])
        if field is None:
            raise ReleaseError(f"Unknown documentation version marker in {source}: {match[0]!r}")
        return pair[field].encode("ascii")

    rendered = VERSION_MARKER.sub(replacement, data)
    if UNFINISHED_VERSION.search(rendered):
        raise ReleaseError(f"Unresolved documentation version marker in {source}")
    return rendered


def canonical_files(root: Path, segment: str) -> dict[str, bytes]:
    directory = root / "docs" / segment
    if directory.is_symlink():
        raise ReleaseError(f"Canonical documentation symlink not supported: {directory}")
    # An empty resource directory is absent from a clean Git checkout.
    # All existing canonical resources and every navigation page remain required.
    if not directory.exists():
        return {}
    if not directory.is_dir():
        raise ReleaseError(f"Invalid canonical resource folder: {directory}")
    entries: dict[str, bytes] = {}
    for path in directory.rglob("*"):
        if path.is_symlink():
            raise ReleaseError(f"Canonical documentation symlink not supported: {path}")
        if path.is_file():
            key = path.relative_to(directory).as_posix()
            entries[key] = path.read_bytes()
    return entries


def verify(core: Path, api: Path, output: Path, *, stamp: bool, require_indexable: bool = False) -> dict:
    pair = resolve(core, api)
    if not pair["ready"]:
        raise ReleaseError("API has not yet pinned the current Core; refuse mixed-source docs")
    navigation = json.loads((core / "website/docs-navigation.json").read_text())
    pages: set[str] = set()
    for section in navigation:
        for page in section["pages"]:
            owner = {"core": core, "api": api}.get(page["owner"])
            if owner is None:
                raise ReleaseError("Unexpected documentation owner")
            slug = page["slug"]
            if not isinstance(slug, str) or not slug or ".." in slug.split("/"):
                raise ReleaseError("Invalid navigation slug")
            for lang in ("en", "es"):
                source = owner / "docs" / lang / f"{slug}.md"
                if not source.is_file():
                    raise ReleaseError(f"Canonical source missing: {source}")
                route = (f"es/{slug}" if lang == "es" else slug) + "/index.html"
                if route in pages:
                    raise ReleaseError(f"Duplicate documentation route: {route}")
                pages.add(route)
                if not (output / route).is_file():
                    raise ReleaseError(f"Missing generated HTML: {route}")
                source_bytes = source.read_bytes()
                expected_version_bytes(source_bytes, pair, str(source))
                html = (output / route).read_bytes()
                if VERSION_MARKER.search(html) or UNFINISHED_VERSION.search(html):
                    raise ReleaseError(f"Unresolved documentation marker in generated HTML: {route}")
                for marker in VERSION_MARKER.findall(source_bytes):
                    if pair[VERSION_FIELDS[marker]].encode("ascii") not in html:
                        raise ReleaseError(f"Missing release version in generated HTML: {route}")
    if not pages:
        raise ReleaseError("Empty documentation navigation")

    resources: dict[str, bytes] = {}
    for owner in (core, api):
        for canonical, published in (("assets", "docs-assets"), ("examples", "examples")):
            for rel, data in canonical_files(owner, canonical).items():
                public_rel = f"{published}/{rel}"
                if public_rel in resources and resources[public_rel] != data:
                    raise ReleaseError(f"Conflicting canonical asset: {public_rel}")
                resources[public_rel] = data
    for rel, contents in resources.items():
        dest = output / rel
        expected = expected_version_bytes(contents, pair, rel)
        if not dest.is_file() or dest.read_bytes() != expected:
            raise ReleaseError(f"Stale or missing generated resource: {rel}")

    if not (output / "index.html").is_file() or not (output / "es/index.html").is_file():
        raise ReleaseError("Missing redirect/landing entry pages")
    if require_indexable:
        # D03: all EN/ES canonical, alternate, sitemap and robots policies
        # must be correct before a public Workers deployment is allowed.
        check_site(output, pages, public=True)
    if len(list(output.rglob("index.html"))) < len(pages) + 1:
        raise ReleaseError("Incomplete rendered HTML inventory")

    release = {
        "core_sha": pair["core_sha"],
        "api_sha": pair["api_sha"],
        "versions": {
            "core": pair["core_version"],
            "api": pair["api_version"],
            "javascript_sdk": pair["javascript_sdk_version"],
        },
        "pages": len(pages),
        "resources": len(resources),
        "source": "Core and API canonical documentation",
    }
    if stamp:
        (output / "_release.json").write_text(
            json.dumps(release, sort_keys=True, indent=2, ensure_ascii=False) + "\n",
            encoding="utf-8",
        )
    return release


def main() -> int:
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("--core-root", type=Path, required=True)
    p.add_argument("--api-root", type=Path, required=True)
    p.add_argument("--output", type=Path, required=True)
    p.add_argument("--no-stamp", action="store_true")
    p.add_argument("--require-indexable", action="store_true", help="Fail before public deploy while the review site still contains noindex")
    args = p.parse_args()
    try:
        info = verify(
            args.core_root.resolve(), args.api_root.resolve(), args.output.resolve(),
            stamp=not args.no_stamp, require_indexable=args.require_indexable,
        )
    except (OSError, KeyError, ValueError, ReleaseError) as error:
        print(f"Documentation output ERROR: {error}", file=sys.stderr)
        return 2
    print(json.dumps(info, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
