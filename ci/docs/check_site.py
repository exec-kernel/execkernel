#!/usr/bin/env python3
"""Focused checks for the public and preview Starlight static-asset outputs.

No network calls, no deployment, no functional/Core/API tests.
"""
from __future__ import annotations

import argparse
import json
import re
import sys
import xml.etree.ElementTree as ET
from html.parser import HTMLParser
from pathlib import Path

SITE = "https://docs.execkernel.org"
SITEMAP = SITE + "/sitemap-index.xml"
NS = {"s": "http://www.sitemaps.org/schemas/sitemap/0.9"}


class SiteError(ValueError):
    pass


class HeadParser(HTMLParser):
    def __init__(self) -> None:
        super().__init__()
        self.lang: str | None = None
        self.canonical: list[str] = []
        self.alternates: dict[str, str] = {}
        self.og_urls: list[str] = []
        self.robots: list[str] = []

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        values = dict(attrs)
        if tag == "html":
            self.lang = values.get("lang")
        elif tag == "link" and values.get("rel") == "canonical":
            self.canonical.append(values.get("href") or "")
        elif tag == "link" and values.get("rel") == "alternate" and values.get("hreflang"):
            self.alternates[values["hreflang"]] = values.get("href") or ""
        elif tag == "meta" and values.get("property") == "og:url":
            self.og_urls.append(values.get("content") or "")
        elif tag == "meta" and values.get("name") == "robots":
            self.robots.append(values.get("content") or "")


def check_site(out: Path, expected_paths: set[str], *, public: bool) -> dict:
    if not expected_paths:
        raise SiteError("Empty navigation is not a valid sitemap")

    robot_path = out / "robots.txt"
    robots = robot_path.read_text(encoding="utf-8")
    page_results = []
    for path in sorted(expected_paths):
        page = out / path
        if not page.is_file():
            raise SiteError(f"Missing generated HTML: {path}")
        head = HeadParser()
        head.feed(page.read_text(encoding="utf-8"))
        relative = "/" + path.removesuffix("index.html")
        url = SITE + relative
        lang = "es" if relative.startswith("/es/") else "en"
        twin = relative.removeprefix("/es/") if lang == "es" else relative.removeprefix("/")
        english = SITE + "/" + twin
        spanish = SITE + "/es/" + twin
        if (
            head.lang != lang
            or head.canonical != [url]
            or head.og_urls != [url]
            or head.alternates.get("en") != english
            or head.alternates.get("es") != spanish
            or head.alternates.get("x-default") != english
        ):
            raise SiteError(f"Incorrect canonical/locale/OG metadata: {path}")
        indexed = not any("noindex" in value.lower() for value in head.robots)
        if indexed != public:
            raise SiteError(f"Incorrect robots meta policy: {path}")
        page_results.append(url)

    if public:
        if "Allow: /" not in robots or "Disallow: /" in robots or "Sitemap: " + SITEMAP not in robots:
            raise SiteError("Production robots.txt must allow crawling and announce the sitemap")
    else:
        if "Disallow: /" not in robots or "Allow: /" in robots:
            raise SiteError("Preview robots.txt must disallow crawlers")

    sitemap_index = out / "sitemap-index.xml"
    sitemap = out / "sitemap-0.xml"
    if not sitemap_index.is_file() or not sitemap.is_file():
        raise SiteError("Missing canonical sitemap XML")
    listed = [loc.text or "" for loc in ET.parse(sitemap).getroot().findall("s:url/s:loc", NS)]
    if len(listed) != len(expected_paths) or set(listed) != set(page_results):
        raise SiteError("Sitemap URLs do not match bilingual canonical pages")
    index_files = [loc.text for loc in ET.parse(sitemap_index).getroot().findall("s:sitemap/s:loc", NS)]
    if index_files != [SITE + "/sitemap-0.xml"]:
        raise SiteError("Unexpected sitemap index location")

    headers = (out / "_headers").read_text(encoding="utf-8")
    redirects = (out / "_redirects").read_text(encoding="utf-8")
    if not (
        "X-Content-Type-Options: nosniff" in headers
        and "X-Frame-Options: DENY" in headers
        and "https://:script.:account.workers.dev/*" in headers
        and "X-Robots-Tag: noindex, nofollow" in headers
    ):
        raise SiteError("Worker static headers missing security or workers.dev noindex")
    if "/*\n" not in headers:
        raise SiteError("Missing global security headers block")
    global_headers = headers.split("/*\n", 1)[1].split("\n\n", 1)[0]
    if "X-Robots-Tag" in global_headers:
        raise SiteError("Global noindex header would also block the canonical domain")
    if not all(
        line in redirects.splitlines()
        for line in (
            "/ /getting-started/overview/ 302",
            "/es/ /es/getting-started/overview/ 302",
        )
    ):
        raise SiteError("Missing canonical documentation home redirects")
    return {
        "mode": "production" if public else "preview",
        "pages": len(page_results),
        "english": sum(not p.startswith(SITE + "/es/") for p in page_results),
        "spanish": sum(p.startswith(SITE + "/es/") for p in page_results),
        "sitemap_urls": len(listed),
        "origin": SITE,
        "workers_dev_header": "noindex",
        "robots": "allow" if public else "disallow",
    }


def main() -> int:
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("--output", type=Path, required=True)
    p.add_argument("--navigation", type=Path, required=True)
    p.add_argument("--mode", choices=["production", "preview"], required=True)
    args = p.parse_args()
    try:
        sections = json.loads(args.navigation.read_text(encoding="utf-8"))
        paths = {
            (("es/" if lang == "es" else "") + page["slug"] + "/index.html")
            for section in sections
            for page in section["pages"]
            for lang in ("en", "es")
        }
        result = check_site(args.output, paths, public=args.mode == "production")
    except (OSError, KeyError, ValueError, ET.ParseError) as error:
        print(f"Documentation SEO ERROR: {error}", file=sys.stderr)
        return 2
    print(json.dumps(result, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
