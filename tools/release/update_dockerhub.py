#!/usr/bin/env python3
"""Verify a published release and optionally update only Docker Hub text metadata."""
from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.request
from pathlib import Path

from render_dockerhub import NAMES, ROOT, render

BASE = "https://hub.docker.com"
NS = "execkernel"
FIELDS = ("description", "full_description")
PRESERVE = ("is_private", "is_automated", "categories", "immutable_tags_settings", "tags")

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        raise ValueError("Unexpected Docker Hub redirect; no credentials forwarded")

class Hub:
    def __init__(self):
        self.opener = urllib.request.build_opener(NoRedirect())
        self.token = None

    def request(self, method, path, body=None, authenticated=False):
        if not path.startswith("/v2/"):
            raise ValueError("Unexpected Docker Hub endpoint")
        headers = {"Accept": "application/json", "User-Agent": "ExecKernel release metadata"}
        if authenticated:
            if not self.token:
                raise ValueError("Missing authenticated session")
            headers["Authorization"] = "Bearer " + self.token
        data = None
        if body is not None:
            data = json.dumps(body).encode()
            headers["Content-Type"] = "application/json"
        request = urllib.request.Request(BASE + path, data=data, headers=headers, method=method)
        try:
            with self.opener.open(request, timeout=25) as response:
                raw = response.read()
                return json.loads(raw) if raw else {}
        except urllib.error.HTTPError as error:
            error.close()
            raise ValueError(f"{method} {path}: HTTP {error.code}") from None
        except urllib.error.URLError:
            raise ValueError(f"{method} {path}: network or TLS error") from None

    def authenticate(self, identifier, secret):
        if not identifier or not secret:
            raise ValueError("Docker Hub authorization is not configured")
        result = self.request("POST", "/v2/auth/token", {"identifier": identifier, "secret": secret})
        self.token = result.get("access_token")
        if not isinstance(self.token, str) or not self.token:
            raise ValueError("No Docker Hub access token returned")

    def snapshot(self, name, authenticated=False):
        if name not in NAMES:
            raise ValueError("Unexpected repository")
        path = f"/v2/repositories/{NS}/{name}"
        info = self.request("GET", path, authenticated=authenticated)
        if info.get("namespace") != NS or info.get("name") != name or info.get("is_private") is not False:
            raise ValueError(f"Unexpected repository identity or visibility: {name}")
        tags = {}
        for page in range(1, 201):
            result = self.request("GET", path + f"/tags/?page_size=100&page={page}", authenticated=authenticated)
            for tag in result["results"]:
                key = tag["name"]
                if key in tags:
                    raise ValueError(f"Duplicate tag during pagination: {name}:{key}")
                tags[key] = {"digest": tag.get("digest"), "platforms": sorted(
                    (i.get("os") or "", i.get("architecture") or "", i.get("variant") or "")
                    for i in tag.get("images", [])
                ), "status": tag.get("tag_status")}
            if not result.get("next"):
                break
        else:
            raise ValueError(f"Tag pagination limit exceeded: {name}")
        return {**{k: info.get(k) for k in FIELDS + PRESERVE if k != "tags"},
                "tags": tags, "admin": (info.get("permissions") or {}).get("admin") is True}

    def patch_text(self, name, desired):
        if name not in NAMES or set(desired) != set(FIELDS):
            raise ValueError("Only description and full_description are writable")
        self.request("PATCH", f"/v2/repositories/{NS}/{name}", desired, authenticated=True)


def expected_digests(data):
    if not isinstance(data, dict) or set(data) != set(NAMES):
        raise ValueError("Expected digests for exactly five repositories")
    if not all(isinstance(d, str) and re.fullmatch(r"sha256:[0-9a-f]{64}", d) for d in data.values()):
        raise ValueError("Invalid registry digest")
    return data

def verify_tags(snapshots, versions, digests):
    for name in NAMES:
        tag = versions["api" if name in ("api", "web") else "showcase"]
        state = snapshots[name]["tags"].get(tag)
        if not state or state["digest"] != digests[name]:
            raise ValueError(f"Missing or unexpected registry digest: {NS}/{name}:{tag}")
        if not any(tuple(p)[:2] == ("linux", "amd64") for p in state["platforms"]):
            raise ValueError(f"Missing linux/amd64 image: {name}:{tag}")
        if state["status"] not in (None, "active"):
            raise ValueError(f"Inactive image tag: {name}:{tag}")

def text_matches(snapshot, desired):
    return snapshot["description"] == desired["description"] and (
        snapshot["full_description"] or "").rstrip("\r\n") == desired["full_description"].rstrip("\r\n")

def same(before, after, keys):
    return all(before[k] == after[k] for k in keys)

def verify_release_source(root, versions, requested_core):
    if requested_core != versions["core"]:
        raise ValueError("Requested Core release differs from manifest")
    tag = "refs/tags/v" + requested_core
    head = subprocess.check_output(["git", "-C", str(root), "rev-parse", "HEAD"], text=True).strip()
    tagged = subprocess.check_output(["git", "-C", str(root), "rev-parse", tag + "^{commit}"], text=True).strip()
    if head != tagged:
        raise ValueError("Run from the exact published Core release commit")
    if subprocess.check_output(["git", "-C", str(root), "status", "--porcelain"], text=True).strip():
        raise ValueError("Published Core checkout is not clean")
    # Require the same Core tag on the public upstream and the selected API tag.
    for repo, version, expected in (("execkernel", versions["core"], head),
                                     ("execkernel-api", versions["api"], None)):
        ref = "refs/tags/v" + version
        result = subprocess.check_output(
            ["git", "ls-remote", "--exit-code", f"https://github.com/exec-kernel/{repo}.git", ref, ref + "^{}"],
            text=True, timeout=30)
        refs = {line.split()[1]: line.split()[0] for line in result.splitlines()}
        actual = refs.get(ref + "^{}", refs.get(ref))
        if not actual or (expected is not None and actual != expected):
            raise ValueError(f"Published source tag mismatch: {repo} {ref}")

def update(hub, versions, desired, digests, apply=False, identifier=None, secret=None, evidence=None):
    if evidence is not None:
        evidence.mkdir(parents=True, exist_ok=False)
    def save(name, value):
        if evidence is not None:
            (evidence / (name + ".json")).write_text(json.dumps(value, ensure_ascii=False, indent=2) + "\n")
    public = {name: hub.snapshot(name) for name in NAMES}
    verify_tags(public, versions, digests)
    save("public-before", public)
    pending = [n for n in NAMES if not text_matches(public[n], desired[n])]
    print("Registry digests and platforms verified; text updates pending:", ", ".join(pending) or "none")
    if not apply or not pending:
        return pending
    hub.authenticate(identifier, secret)
    before = {name: hub.snapshot(name, authenticated=True) for name in NAMES}
    verify_tags(before, versions, digests)
    save("authenticated-before", before)
    for name in NAMES:
        if not before[name]["admin"] or not same(public[name], before[name], FIELDS + PRESERVE):
            raise ValueError(f"Missing admin permission or concurrent change: {name}")
    for name in pending:
        now = hub.snapshot(name, authenticated=True)
        if not same(before[name], now, FIELDS + PRESERVE) or not now["admin"]:
            raise ValueError(f"Concurrent metadata or permission change: {name}")
        hub.patch_text(name, desired[name])
        got = hub.snapshot(name, authenticated=True)
        save(name + "-after", got)
        if not text_matches(got, desired[name]) or not same(before[name], got, PRESERVE):
            raise ValueError(f"Unexpected readback after updating {name}; stop and review")
        print(f"{NS}/{name}: text updated and tag/metadata invariants verified")
    after = {name: hub.snapshot(name) for name in NAMES}
    verify_tags(after, versions, digests)
    save("public-after", after)
    for name in NAMES:
        if not text_matches(after[name], desired[name]) or not same(before[name], after[name], PRESERVE):
            raise ValueError(f"Final public readback differs: {name}")
    return pending

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--core-root", type=Path, default=ROOT)
    parser.add_argument("--release-core", required=True)
    parser.add_argument("--expected-digests", type=Path, required=True)
    parser.add_argument("--evidence", type=Path, required=True)
    parser.add_argument("--apply", action="store_true", help="Explicitly authorize repository text updates")
    args = parser.parse_args()
    try:
        root = args.core_root.resolve()
        versions, desired = render(root)
        digests = expected_digests(json.loads(args.expected_digests.read_text()))
        verify_release_source(root, versions, args.release_core)
        update(Hub(), versions, desired, digests, apply=args.apply,
               identifier=os.environ.get("DOCKERHUB_IDENTIFIER") if args.apply else None,
               secret=os.environ.get("DOCKERHUB_PAT") if args.apply else None,
               evidence=args.evidence.resolve())
    except (ValueError, KeyError, TypeError, OSError, subprocess.SubprocessError) as error:
        print(f"Docker Hub metadata ERROR: {error}", file=sys.stderr)
        return 2
    print("Docker Hub metadata " + ("UPDATE" if args.apply else "READ-ONLY CHECK") + " PASS")
    return 0

if __name__ == "__main__":
    raise SystemExit(main())
