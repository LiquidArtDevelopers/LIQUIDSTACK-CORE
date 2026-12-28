"""Read-only post-deployment check. Run from CI with a trusted literal HTTPS origin."""
import argparse
import re
from pathlib import Path
from urllib import request
from xml.etree import ElementTree as ET

NS = "{http://www.sitemaps.org/schemas/sitemap/0.9}"
MAX_BYTES = 52428800


class Direct(request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def read(url, method="GET"):
    req = request.Request(url, method=method, headers={"User-Agent": "LiquidStack-Sitemaps/1.0", "Cache-Control": "no-cache"})
    with request.build_opener(Direct).open(req, timeout=30) as resp:
        data = resp.read(MAX_BYTES + 1)
        if resp.status != 200 or len(data) > MAX_BYTES or resp.headers.get("Set-Cookie"):
            raise ValueError(f"Unexpected {method} response on {url}")
        return data


def locations(url, kind, entry, origin):
    data = read(url)
    if b"<!DOCTYPE" in data.upper() or read(url, "HEAD"):
        raise ValueError(f"Invalid XML or HEAD on {url}")
    root = ET.fromstring(data)
    if root.tag != NS + kind or not 1 <= len(root) <= 50000:
        raise ValueError(f"Empty or invalid {kind} on {url}")
    result = set()
    for item in root:
        loc = item.findtext(NS + "loc") or ""
        if (item.tag != NS + entry or len(item.findall(NS + "loc")) != 1
                or not loc.startswith(origin + "/") or loc in result or "#" in loc or loc.strip() != loc):
            raise ValueError(f"Invalid or duplicate loc on {url}")
        result.add(loc)
    return result


def verify(origin, index, required, baseline=None):
    if not re.fullmatch(r"https://[a-z0-9][a-z0-9.-]*(?::[0-9]+)?", origin):
        raise ValueError("Provide the literal production HTTPS origin")
    if not re.fullmatch(r"/[A-Za-z0-9_-]+\.xml", index):
        raise ValueError("Invalid index path")
    declared = re.findall(r"^\s*sitemap\s*:\s*(\S+)", read(origin + "/robots.txt").decode("utf-8-sig"), re.M | re.I)
    if declared != [origin + index]:
        raise ValueError("Expected exactly the configured index in robots.txt")
    children = locations(origin + index, "sitemapindex", "sitemap", origin)
    if not {origin + p for p in required} <= children or origin + index in children:
        raise ValueError("Missing required sitemap or nested index")
    urls = set()
    for child in sorted(children):
        if not re.fullmatch(r"(?:/[a-zA-Z0-9][a-zA-Z0-9_.-]*)+\.xml", child[len(origin):]):
            raise ValueError("Unsafe child path")
        batch = locations(child, "urlset", "url", origin)
        if urls & batch:
            raise ValueError("Duplicate URL across sitemaps")
        urls.update(batch)
        print(child[len(origin):], len(batch))
    if baseline:
        lost = set(Path(baseline).read_text(encoding="utf-8-sig").splitlines()) - urls
        if lost:
            raise ValueError(f"{len(lost)} expected URL(s) missing, check editorial changes before promotion")
    print("OK", len(urls))
    return urls


if __name__ == "__main__":
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("origin")
    cli.add_argument("--index", default="/sitemap_index.xml")
    cli.add_argument("--require", action="append", default=[],
                     help="Require a specific child, e.g. --require /sitemap.xml. Repeat as needed.")
    cli.add_argument("--baseline", help="UTF-8 file, one expected public URL per line")
    args = cli.parse_args()
    verify(args.origin, args.index, args.require, args.baseline)
