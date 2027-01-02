"""Offline CLI coverage for a site whose only public URLs come from a module."""

import io
from email.message import Message
from pathlib import Path
import runpy
import sys
import unittest
from contextlib import redirect_stdout
from unittest.mock import patch


TOOL = Path(__file__).resolve().parents[2] / "tools" / "check-sitemaps.py"
ORIGIN = "https://example.test"
NS = "http://www.sitemaps.org/schemas/sitemap/0.9"
FIXTURE = {
    "/robots.txt": f"User-agent: *\nAllow: /\nSitemap: {ORIGIN}/sitemap_index.xml\n",
    "/sitemap_index.xml": f'<sitemapindex xmlns="{NS}"><sitemap><loc>{ORIGIN}/events.xml</loc></sitemap></sitemapindex>',
    "/events.xml": f'<urlset xmlns="{NS}"><url><loc>{ORIGIN}/event</loc></url></urlset>',
}


class SitemapVerifierTest(unittest.TestCase):
    def test_optional_html_audit_recognises_backlinks_and_rejects_bad_signals(self):
        test = runpy.run_path(str(TOOL))
        verify_pages = test["verify_pages"]
        pages = [ORIGIN + "/", ORIGIN + "/eu"]
        aliases = '<link rel="alternate" href="/" hreflang="es"><link rel="alternate" href="/eu" hreflang="eu">'
        good = lambda url: f'<link rel="canonical" href="{url}">{aliases}<h1>Title</h1><template><h1>Other</h1></template>'
        with patch.dict(verify_pages.__globals__, {"read": lambda u, page: (good(u), [])}):
            verify_pages(pages, 0)
        for html, headers, reason in [
                (good(pages[0]).replace('rel="canonical"', 'rel="other"'), [], "canonical"),
                (good(pages[0]) + '<meta name="robots" content="index, nofollow">', [], "restrictive"),
                (good(pages[0]), ["googlebot: NOINDEX, follow"], "restrictive"),
                (good(pages[0]).replace(aliases, ''), [], "return link"),
                (good(pages[0]) + "<h1>Again</h1>", [], "H1 x2")]:
            with self.subTest(reason=reason), patch.dict(verify_pages.__globals__, {
                "read": lambda u, page: (html if u == pages[0] else good(u), headers)
            }), self.assertRaisesRegex(ValueError, reason):
                verify_pages(pages, 0)

    def test_pages_option_fetches_only_listed_pages_with_an_identifiable_client(self):
        page = '<link rel="canonical" href="/event"><h1>Event</h1>'
        with patch.dict(FIXTURE, {"/event": page}):
            self.assertIn("HTML OK 1", self.run_cli("--pages"))

    def run_cli(self, *args):
        def fake_open(req, timeout):
            self.assertTrue(req.full_url.startswith(ORIGIN + "/"))
            self.assertIn("LiquidStack", req.get_header("User-agent"))
            body = FIXTURE[req.full_url[len(ORIGIN):]]
            response = io.BytesIO(b"" if req.get_method() == "HEAD" else body.encode())
            response.status = 200
            response.headers = Message()
            if req.full_url.endswith("/event"):
                response.headers["Content-Type"] = "text/html; charset=UTF-8"
                response.headers["Set-Cookie"] = "session=test"
            return response

        with patch("urllib.request.build_opener") as opener, patch.object(
            sys, "argv", [str(TOOL), ORIGIN, *args]
        ), redirect_stdout(io.StringIO()) as output:
            opener.return_value.open.side_effect = fake_open
            runpy.run_path(str(TOOL), run_name="__main__")
            return output.getvalue()

    def test_static_child_is_optional(self):
        self.assertIn("OK 1", self.run_cli())
        self.assertIn("OK 1", self.run_cli("--require", "/events.xml"))

    def test_each_explicitly_required_child_must_be_present(self):
        with self.assertRaisesRegex(ValueError, "Missing required sitemap"):
            self.run_cli("--require", "/events.xml", "--require", "/sitemap.xml")


if __name__ == "__main__":
    unittest.main()
