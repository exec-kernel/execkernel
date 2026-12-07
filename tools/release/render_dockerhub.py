#!/usr/bin/env python3
"""Render the five Docker Hub overviews from independent release metadata."""
from __future__ import annotations

import argparse
import hashlib
import json
import re
import sys
from pathlib import Path
from sync_showcase import load_showcase, synchronize

ROOT = Path(__file__).resolve().parents[2]
NAMES = ("api", "web", "showcase-web", "showcase-php", "showcase-node")
TOKENS = {"CORE_VERSION": "core", "API_VERSION": "api",
          "JS_SDK_VERSION": "javascript_sdk", "SHOWCASE_VERSION": "showcase"}

def render(root):
    versions = load_showcase(root)
    if synchronize(root, versions["showcase"], True):
        raise ValueError("Stale Showcase metadata")
    templates = root / "tools/release/dockerhub"
    descriptions = json.loads((templates / "descriptions.json").read_text())
    if set(descriptions) != set(NAMES):
        raise ValueError("Expected five repository descriptions")
    outputs = {}
    for name in NAMES:
        body = (templates / (name + ".md")).read_text()
        markers = set(re.findall(r"\{\{([A-Z_]+)\}\}", body))
        if not markers or not markers <= TOKENS.keys():
            raise ValueError(f"Unknown or missing version markers in {name}")
        content = re.sub(r"\{\{([A-Z_]+)\}\}", lambda m: versions[TOKENS[m[1]]], body)
        if re.search(r"\{\{[^{}\n]+\}\}", content) or "{{" in content:
            raise ValueError(f"Unresolved template marker in {name}")
        if len(descriptions[name]) > 100 or not descriptions[name] or len(content) > 25000:
            raise ValueError(f"Unexpected description length in {name}")
        outputs[name] = {"description": descriptions[name], "full_description": content}
    return versions, outputs

def generate(root, output):
    versions, outputs = render(root)
    output.mkdir(parents=True, exist_ok=False)
    entries = {}
    for name, value in outputs.items():
        p = output / (name + ".md")
        p.write_text(value["full_description"])
        entries[name] = {
            "description": value["description"],
            "tag": versions["api" if name in ("api", "web") else "showcase"],
            "overview": p.name,
            "sha256": hashlib.sha256(p.read_bytes()).hexdigest(),
        }
    manifest = {"namespace": "execkernel", "platform": "linux/amd64",
                "versions": versions, "repositories": entries}
    (output / "manifest.json").write_text(json.dumps(manifest, indent=2) + "\n")
    return manifest

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--core-root", type=Path, default=ROOT)
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()
    try:
        manifest = generate(args.core_root.resolve(), args.output.resolve())
    except (OSError, ValueError, KeyError) as error:
        print(f"Docker Hub render ERROR: {error}", file=sys.stderr)
        return 2
    print(json.dumps(manifest["versions"], sort_keys=True))
    print("Rendered 5 Docker Hub overviews")
    return 0

if __name__ == "__main__":
    raise SystemExit(main())
