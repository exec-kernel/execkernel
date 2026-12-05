#!/usr/bin/env python3
"""Bind docs.execkernel.org to the published docs Worker when release is authorized.

Dry run by default: no Cloudflare calls. --apply is restricted to the
publication-enabled workflow AFTER its Worker Static Assets deployment.
Cloudflare creates/manages the DNS record and edge TLS certificate.
"""
from __future__ import annotations

import argparse
import json
import os
import sys
import urllib.error
import urllib.request

HOST = "docs.execkernel.org"
WORKER = "execkernel-docs"
ZONE = "ee233cde9f92e09c9d370f4718cac5aa"
API = "https://api.cloudflare.com/client/v4"


class DomainError(ValueError):
    pass


def desired() -> dict:
    return {"hostname": HOST, "service": WORKER, "zone_id": ZONE}


def decide(current: list[dict]) -> str:
    matched = [x for x in current if x.get("hostname") == HOST]
    if len(matched) > 1:
        raise DomainError("Multiple Docs Worker domain bindings found")
    if not matched:
        return "attach"
    current_binding = matched[0]
    if (
        current_binding.get("service") != WORKER
        or current_binding.get("zone_id") not in (ZONE, None)
        or current_binding.get("enabled") is False
    ):
        raise DomainError("Docs domain is bound to an unexpected or disabled Worker")
    return "already-attached"


def request_json(method: str, path: str, token: str, body: dict | None = None) -> dict:
    data = json.dumps(body).encode("utf-8") if body is not None else None
    request = urllib.request.Request(
        API + path,
        data=data,
        method=method,
        headers={
            "Authorization": "Bearer " + token,
            "Content-Type": "application/json",
            "Accept": "application/json",
        },
    )
    try:
        with urllib.request.urlopen(request, timeout=20) as response:
            result = json.load(response)
    except urllib.error.HTTPError as error:
        # Never log Authorization headers or token values.
        raise DomainError(f"Cloudflare {method} {path} returned HTTP {error.code}") from error
    except (TimeoutError, urllib.error.URLError) as error:
        raise DomainError("Cloudflare API unreachable") from error
    if not isinstance(result, dict) or result.get("success") is not True:
        errors = result.get("errors", []) if isinstance(result, dict) else []
        codes = [item.get("code") for item in errors if isinstance(item, dict)]
        raise DomainError(f"Cloudflare {method} failed (error codes {codes})")
    return result


def ensure(account: str, token: str) -> str:
    if len(account) != 32 or any(ch not in "0123456789abcdef" for ch in account):
        raise DomainError("Expected 32-character Cloudflare account ID")
    path = f"/accounts/{account}/workers/domains"
    result = request_json("GET", path, token)
    current = result.get("result")
    if not isinstance(current, list):
        raise DomainError("Invalid Worker domains API response")
    decision = decide(current)
    if decision == "already-attached":
        return decision
    # PUT only after the Worker has been deployed; if it is missing, Cloudflare
    # rejects the operation. DNS/CNAME conflicts also fail without overwriting.
    request_json("PUT", path, token, desired())
    return "attached"


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--apply", action="store_true", help="Attach domain in Cloudflare; otherwise dry run with zero network calls")
    args = parser.parse_args()
    if not args.apply:
        print(json.dumps({"mode": "dry-run", "operation": "ensure-worker-custom-domain", "target": desired()}, indent=2))
        return 0
    if os.environ.get("DOCS_DEPLOY_AUTHORIZED") != "true":
        print("Docs domain ERROR: publication switch is not enabled", file=sys.stderr)
        return 2
    account = os.environ.get("CLOUDFLARE_ACCOUNT_ID", "")
    token = os.environ.get("CLOUDFLARE_API_TOKEN", "")
    if not account or not token:
        print("Docs domain ERROR: missing Cloudflare account ID or API token", file=sys.stderr)
        return 2
    try:
        decision = ensure(account, token)
    except (DomainError, OSError, json.JSONDecodeError) as error:
        print(f"Docs domain ERROR: {error}", file=sys.stderr)
        return 2
    print(json.dumps({"hostname": HOST, "worker": WORKER, "status": decision}))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
