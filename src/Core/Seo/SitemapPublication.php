<?php
declare(strict_types=1);

namespace App\Core\Seo;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/** All sources are local. Never fetch a URL supplied by an XML document. */
final class SitemapPublication
{
    private const NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    private const XHTML = 'http://www.w3.org/1999/xhtml';

    /** @param array<string,callable():string> $sources */
    public static function index(string $origin, string $indexPath, array $sources): string
    {
        $children = $seen = [];
        foreach ($sources as $path => $source) {
            $entries = self::locations($origin, $source());
            if (!$entries) continue;
            foreach ($entries as $url) {
                if (isset($seen[$url])) throw new RuntimeException('sitemap.duplicate_url');
                $seen[$url] = true;
            }
            $children[] = $path;
        }
        if (!$children) throw new RuntimeException('sitemap.no_publishable_routes');
        return SitemapIndex::render($origin, $indexPath, $children);
    }

    private static function document(string $xml): DOMDocument
    {
        $doc = new DOMDocument();
        if ($xml === '' || strlen($xml) > 52428800 || stripos($xml, '<!DOCTYPE') !== false
            || !$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
            || $doc->doctype !== null || $doc->documentElement->localName !== 'urlset'
            || $doc->documentElement->namespaceURI !== self::NS) {
            throw new RuntimeException('sitemap.invalid_urlset');
        }
        return $doc;
    }

    private static function checkUrl(string $origin, string $url): void
    {
        if (!str_starts_with($url, $origin . '/') || strlen($url) > 2048
            || preg_match('~[\x00-\x20#\\\\]~', $url) || str_starts_with($url, $origin . '//')) {
            throw new RuntimeException('sitemap.invalid_url');
        }
    }

    /** @return list<string> */
    public static function locations(string $origin, string $xml): array
    {
        $doc = self::document($xml);
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('sm', self::NS);
        $xpath->registerNamespace('x', self::XHTML);
        $items = $xpath->query('/sm:urlset/sm:url/sm:loc');
        if ($items->length > 50000 || $xpath->query('/sm:urlset/*[not(self::sm:url) or count(sm:loc)!=1]')->length) {
            throw new RuntimeException('sitemap.invalid_entries');
        }
        $urls = [];
        foreach ($items as $item) {
            $url = $item->textContent;
            self::checkUrl($origin, $url);
            if (isset($urls[$url])) throw new RuntimeException('sitemap.duplicate_url');
            $urls[$url] = true;
        }
        foreach ($xpath->query('/sm:urlset/sm:url/x:link') as $link) {
            self::checkUrl($origin, $link->getAttribute('href'));
        }
        return array_keys($urls);
    }

    /** @param iterable<array{path:string,lastmod?:string,alternates?:array<string,string>}> $items */
    public static function collection(string $origin, iterable $items): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $root = $doc->appendChild($doc->createElementNS(self::NS, 'urlset'));
        $count = 0;
        foreach ($items as $item) {
            if (++$count > 50000 || !is_array($item) || !is_string($item['path'] ?? null)
                || !is_array($item['alternates'] ?? [])) throw new RuntimeException('sitemap.invalid_entry');
            $url = $root->appendChild($doc->createElementNS(self::NS, 'url'));
            self::checkUrl($origin, $origin . $item['path']);
            $url->appendChild($doc->createElementNS(self::NS, 'loc'))->appendChild($doc->createTextNode($origin . $item['path']));
            if (isset($item['lastmod'])) {
                $date = $item['lastmod'];
                if (!is_string($date) || !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $date, $parts)
                    || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
                    throw new RuntimeException('sitemap.invalid_date');
                }
                $url->appendChild($doc->createElementNS(self::NS, 'lastmod', $date));
            }
            foreach ($item['alternates'] ?? [] as $locale => $path) {
                if (!is_string($path) || !preg_match('/^[a-zA-Z0-9-]+$/D', $locale)) throw new RuntimeException('sitemap.invalid_locale');
                self::checkUrl($origin, $origin . $path);
                $link = $url->appendChild($doc->createElementNS(self::XHTML, 'xhtml:link'));
                $link->setAttribute('rel', 'alternate');
                $link->setAttribute('hreflang', $locale);
                $link->setAttribute('href', $origin . $path);
            }
        }
        return $doc->saveXML() ?: throw new RuntimeException('sitemap.invalid_xml');
    }

    /** Exclude canonical redirects, including their language alternates. */
    public static function filter(string $origin, string $xml, array $paths): string
    {
        if (!$paths) return $xml;
        $doc = self::document($xml);
        $skip = array_fill_keys(array_map(static fn ($path) => $origin . $path, $paths), true);
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('sm', self::NS);
        $xpath->registerNamespace('x', self::XHTML);
        foreach ($xpath->query('/sm:urlset/sm:url/sm:loc | /sm:urlset/sm:url/x:link') as $node) {
            $loc = $node->localName === 'loc';
            if (isset($skip[$loc ? $node->textContent : $node->getAttribute('href')])) {
                ($loc ? $node->parentNode : $node)->remove();
            }
        }
        return $doc->saveXML() ?: throw new RuntimeException('sitemap.invalid_xml');
    }
}
