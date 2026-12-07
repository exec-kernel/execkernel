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
LANDING = "https://execkernel.org"
SHOWCASE = "https://showcase.execkernel.org"
GITHUB = "https://github.com/exec-kernel"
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
        self.crawler_robots: list[str] = []
        self.navigation: dict[str, dict[str, str | None]] = {}
        self.language_links: dict[str, str | None] = {}
        self.active_section: str | None = None
        self.github_links: list[str] = []
        self._masthead_depth = 0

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
        elif tag == "meta" and (values.get("name") or "").lower() in {"robots", "googlebot", "googlebot-news", "bingbot"}:
            directive = values.get("content") or ""
            self.crawler_robots.append(directive)
            if (values.get("name") or "").lower() == "robots":
                self.robots.append(directive)
        if tag == "div":
            if self._masthead_depth:
                self._masthead_depth += 1
            elif "ek-masthead" in (values.get("class") or "").split():
                self._masthead_depth = 1
        if tag == "a" and self._masthead_depth:
            href = values.get("href") or ""
            if "ek-brand" in (values.get("class") or "").split():
                self.navigation["landing"] = values
            if href.startswith(SHOWCASE + "/"):
                self.navigation["showcase"] = values
            if values.get("aria-current") == "location":
                self.active_section = href
            if values.get("hreflang"):
                self.language_links[values["hreflang"]] = href
            if href == GITHUB:
                self.github_links.append(href)

    def handle_endtag(self, tag: str) -> None:
        if tag == "div" and self._masthead_depth:
            self._masthead_depth -= 1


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
        blocked = lambda value: re.search(r"\b(?:noindex|none)\b", value, re.I) is not None
        if public and any(blocked(value) for value in head.crawler_robots):
            raise SiteError(f"Public page contains a crawler indexing block: {path}")
        if not public and not any(blocked(value) for value in head.robots):
            raise SiteError(f"Missing preview robots meta policy: {path}")
        home = "/es/" if lang == "es" else "/"
        if (
            head.navigation.get("landing", {}).get("href") != LANDING + home
            or head.navigation.get("showcase", {}).get("href") != SHOWCASE + "/?lang=" + lang
            or head.active_section != home
            or head.language_links != {"en": "/" + twin, "es": "/es/" + twin}
            or head.github_links != [GITHUB]
        ):
            raise SiteError(f"Incorrect shared navigation or locale links: {path}")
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
    # Restrict indexing-blocking response headers to the two intentional
    # Workers preview host scopes, never a path or the canonical host.
    preview_scopes = {
        "https://:script.:account.workers.dev/*",
        "https://:version.:script.:account.workers.dev/*",
    }
    blocked_scopes = set()
    scope = ""
    for line in headers.splitlines():
        stripped = line.strip()
        if not stripped or stripped.startswith("#"):
            continue
        if not line[0].isspace():
            scope = stripped
        elif stripped.lower().startswith("x-robots-tag:"):
            if re.search(r"\b(?:noindex|none)\b", stripped, re.I):
                if scope not in preview_scopes:
                    raise SiteError("An indexing-blocking header would also block the canonical domain: " + scope)
                blocked_scopes.add(scope)
    if blocked_scopes != preview_scopes:
        raise SiteError("Missing intended Workers preview noindex header")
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
