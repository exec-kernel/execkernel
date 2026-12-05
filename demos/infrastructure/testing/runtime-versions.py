"""Check shared Fastify plugin compatibility without merging app lockfiles."""
import json
from pathlib import Path

apps = ["technical-support", "booking-assistant"]
versions = {}
for app in apps:
    packages = json.loads(Path(app, "backend/package-lock.json").read_text())["packages"]
    versions[app] = tuple(packages["node_modules/" + name]["version"]
                          for name in ("fastify", "@fastify/cookie", "@execkernel/sdk"))
assert len(set(versions.values())) == 1, versions
print("SHARED_RUNTIME_VERSIONS_PASS", next(iter(versions.values())))
