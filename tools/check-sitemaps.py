"""Read-only post-deployment check. Run from CI with a trusted literal HTTPS origin."""
import argparse
from html.parser import HTMLParser
import re
import time
from pathlib import Path
from urllib import request
from urllib.parse import urljoin, urlsplit
from xml.etree import ElementTree as ET

NS = "{http://www.sitemaps.org/schemas/sitemap/0.9}"
MAX_BYTES = 52428800


class Direct(request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def read(url, method="GET", *, page=False):
    req = request.Request(url, method=method, headers={"User-Agent": "LiquidStack-Sitemaps/1.0", "Cache-Control": "no-cache"})
    with request.build_opener(Direct).open(req, timeout=30) as resp:
        data = resp.read(MAX_BYTES + 1)
        if resp.status != 200 or len(data) > MAX_BYTES or (not page and resp.headers.get("Set-Cookie")):
            raise ValueError(f"Unexpected {method} response on {url}")
        if page:
            if resp.headers.get_content_type() != "text/html":
                raise ValueError(f"Expected HTML on {url}")
            return data.decode(resp.headers.get_content_charset() or "utf-8"), resp.headers.get_all("X-Robots-Tag", [])
        return data


class PageSignals(HTMLParser):
    """Read the initial public document without executing scripts or loading linked resources."""

    def __init__(self):
        super().__init__()
        self.canonicals = []
        self.robots = []
        self.alternates = {}
        self.h1 = 0
        self.ignored = 0

    def handle_starttag(self, tag, attrs):
        if tag in ("template", "noscript"):
            self.ignored += 1
        if self.ignored:
            return
        a = {k: (v or "").strip() for k, v in attrs}
        if tag == "h1":
            self.h1 += 1
        if tag == "meta" and a.get("name", "").lower() in ("robots", "googlebot"):
            self.robots.append(a.get("content", ""))
        if tag == "link":
            rel = a.get("rel", "").lower().split()
            if "canonical" in rel:
                self.canonicals.append(a.get("href", ""))
            if "alternate" in rel and "hreflang" in a:
                lang = a["hreflang"].lower()
                self.alternates.setdefault(lang, []).append(a.get("href", ""))

    def handle_endtag(self, tag):
        if tag in ("template", "noscript") and self.ignored:
            self.ignored -= 1


def verify_pages(urls, delay=0.3):
    """Audit only URLs already admitted by verify(). External alternates are never fetched."""
    alternate_sets = {}
    errors = []
    for i, url in enumerate(sorted(urls)):
        if i:
            time.sleep(delay)
        document, headers = read(url, page=True)
        page = PageSignals()
        page.feed(document)
        page.close()
        if len(page.canonicals) != 1 or not page.canonicals[0] or urljoin(url, page.canonicals[0]) != url:
            errors.append(f"{url} canonical")
        if page.h1 != 1:
            errors.append(f"{url} H1 x{page.h1}")
        for directive in headers + page.robots:
            if re.search(r"(?:^|[:,\s])(?:none|noindex|nofollow)(?=$|[\s,])", directive, re.I):
                errors.append(f"{url} restrictive robots")
                break
        links = {}
        for lang, targets in page.alternates.items():
            if not lang or len(targets) != 1 or not targets[0]:
                errors.append(f"{url} invalid hreflang {lang}")
                continue
            links[lang] = urljoin(url, targets[0])
        alternate_sets[url] = links
    for url, links in alternate_sets.items():
        if links and not any(dest == url for lang, dest in links.items() if lang != "x-default"):
            errors.append(f"{url} missing self hreflang")
        for lang, dest in links.items():
            if urlsplit(dest).netloc != urlsplit(url).netloc:
                continue
            if dest not in alternate_sets or url not in alternate_sets[dest].values():
                errors.append(f"{url} hreflang {lang} missing destination or return link")
    if errors:
        raise ValueError(f"{len(errors)} page issue(s):\n" + "\n".join(errors[:30]))
    print("HTML OK", len(urls))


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
    cli.add_argument("--pages", action="store_true", help="Also check the initial HTML of every listed public page")
    cli.add_argument("--delay", type=float, default=0.3, help="Seconds between page requests (default 0.3)")
    args = cli.parse_args()
    if not 0 <= args.delay <= 3600:
        cli.error("--delay must be between 0 and 3600")
    urls = verify(args.origin, args.index, args.require, args.baseline)
    if args.pages:
        verify_pages(urls, args.delay)
