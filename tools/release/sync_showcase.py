#!/usr/bin/env python3
"""Generate Showcase distribution metadata from independent release versions."""
from __future__ import annotations

import argparse
import json
import re
import sys
from pathlib import Path
from sync_versions import VERSION, load_manifest

METADATA = "demos/shared/ui/release-versions.json"
# Match exact fields, not every occurrence of a semantic version.
IMAGE_RULES = {
    "demos/compose.yaml": ("api", "showcase-web", "showcase-php", "showcase-node"),
    "demos/compose.smoke.yaml": ("api", "web"),
}

def load_showcase(root: Path, explicit: str | None = None) -> dict[str, str]:
    versions = load_manifest(root / "release/versions.json")
    showcase = explicit
    if showcase is None:
        showcase = json.loads((root / METADATA).read_text())["showcase"]
    if not isinstance(showcase, str) or not VERSION.fullmatch(showcase):
        raise ValueError(f"Invalid Showcase distribution version: {showcase!r}")
    return {**versions, "showcase": showcase}


def synchronize(root: Path, showcase: str | None, check: bool) -> list[Path]:
    if not check and showcase is None:
        raise ValueError("Supply the agreed --showcase-version when generating metadata")
    versions = load_showcase(root, showcase)
    pending = []
    metadata = root / METADATA
    desired = json.dumps(versions, indent=2) + "\n"
    if not metadata.is_file() or metadata.read_text() != desired:
        pending.append((metadata, desired))
    for relative, images in IMAGE_RULES.items():
        path = root / relative
        before = path.read_text()
        after = before
        for image in images:
            env = {
                "api": "SHOWCASE_API_IMAGE", "web": "SHOWCASE_WEB_IMAGE",
                "showcase-web": "SHOWCASE_PORTAL_IMAGE", "showcase-php": "SHOWCASE_PHP_IMAGE",
                "showcase-node": "SHOWCASE_NODE_IMAGE",
            }[image]
            pattern = rf"(\$\{{{env}:-execkernel/{image}:)([^}}]+)(\}})"
            def replace(match):
                if not VERSION.fullmatch(match[2]):
                    raise ValueError(f"Invalid existing image tag in {path}: {match[2]}")
                return match[1] + versions["showcase" if image.startswith("showcase-") else "api"] + match[3]
            after, count = re.subn(pattern, replace, after)
            if count != 1:
                raise ValueError(f"Expected exactly one {env} default in {path}, got {count}")
        if before != after:
            pending.append((path, after))
    if not check:
        for path, content in pending:
            path.write_text(content)
    return [path for path, _ in pending]


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--core-root", type=Path, default=Path(__file__).resolve().parents[2])
    parser.add_argument("--showcase-version", help="Independent Showcase version agreed for this distribution")
    parser.add_argument("--check", action="store_true", help="Read-only check; optionally require an explicit Showcase version")
    args = parser.parse_args()
    try:
        changed = synchronize(args.core_root.resolve(), args.showcase_version, args.check)
    except (OSError, ValueError, KeyError) as error:
        print(f"Showcase version synchronization ERROR: {error}", file=sys.stderr)
        return 2
    for path in changed:
        print(f"{'OUTDATED' if args.check else 'UPDATED'} {path}")
    if args.check and changed:
        return 1
    print(f"Showcase version {'CHECK' if args.check else 'SYNC'} OK")
    return 0

if __name__ == "__main__":
    raise SystemExit(main())
