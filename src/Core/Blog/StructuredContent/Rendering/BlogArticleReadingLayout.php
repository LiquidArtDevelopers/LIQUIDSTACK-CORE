<?php

declare(strict_types=1);

namespace App\Core\Blog\StructuredContent\Rendering;

use App\Core\Blog\StructuredContent\Presentation\BlogH1ModuleCatalog;
use App\Core\Blog\StructuredContent\Presentation\BlogHeaderSelection;
use App\Core\Blog\StructuredContent\Presentation\BlogHeroCatalog;
use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use DOMXPath;
use IntlDateFormatter;

/**
 * Shared by the article and the private preview. Only inspect the renderer's
 * sanitized projection. Never reserialize the author's HTML, IDs or links.
 */
final class BlogArticleReadingLayout
{
    /** @var array<string, array{label: string, step: string, nested: bool}> */
    private array $headings = [];
    /** @var array{string,string,string,string} */
    private readonly array $labels;
    private int $minutes = 0;
    private string $lead = '';
    private bool $enabled = false;
    private string $redactionId = '';

    public function __construct(
        private readonly string $main,
        private readonly string $locale,
        string $scopedCss = '',
        bool $showIndex = true
    ) {
        $this->labels = match (strtolower(substr($locale, 0, 2))) {
            'es' => ['En este artículo', 'Ampliar imagen', 'Cerrar imagen', 'min de lectura'],
            'eu' => ['Artikulu honetan', 'Handitu irudia', 'Itxi irudia', 'min irakurtzeko'],
            'fr' => ['Dans cet article', 'Agrandir l’image', 'Fermer l’image', 'min de lecture'],
            'ca' => ['En aquest article', 'Amplia la imatge', 'Tanca la imatge', 'min de lectura'],
            'de' => ['In diesem Artikel', 'Bild vergrößern', 'Bild schließen', 'Min. Lesezeit'],
            default => ['In this article', 'Enlarge image', 'Close image', 'min read'],
        };
        // Generated photo dimensions also use scoped CSS. Only a text or
        // embed stylesheet indicates a custom composition.
        if (str_contains($scopedCss, '[data-ls-blog-custom=') || !str_starts_with($main, '<div class="blogDocument ')
            || !class_exists(DOMDocument::class)) {
            return;
        }

        $tree = new DOMDocument('1.0', 'UTF-8');
        $loaded = $tree->loadHTML(
            '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>'
                . $main . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );
        if (!$loaded) {
            return;
        }
        $query = new DOMXPath($tree);
        $this->redactionId = $tree->getElementsByTagName('div')->item(0)?->getAttribute('data-blog-redaction') ?? '';
        // Text width and alignment are relative to the reading column. A single
        // narrower paragraph must not expand the rest of the article to the viewport.
        // Keep custom containers, media and multi-track compositions on their native canvas.
        // Redaction tracks are validated explicitly, including three-column rows.
        foreach ($this->redactionId === '' ? $tree->getElementsByTagName('*') : [] as $node) {
            $class = $node->getAttribute('class');
            if (preg_match(
                '/\bblogDocument__(?:layout--(?![12](?:-|\b))|image--(?:wide|cover)\b'
                . '|container--(?:background|text-|padding-(?!none))'
                . '|container--(?:width-(?:40|60|80)|align-(?:center|end))\b)/',
                $class
            ) || (preg_match('/\bblogDocument__module--(?:width-(?:40|60|80)|align-(?:center|end))\b/', $class)
                && !preg_match('/(?:^|\s)blogDocument__(?:text|heading|paragraph|list)(?:\s|$)/', $class))) {
                return;
            }
        }
        $this->enabled = true;
        $first = $tree->getElementsByTagName('p')->item(0);
        $this->lead = self::normalize($first?->textContent ?? '');
        $text = $query->evaluate('normalize-space(//body)');
        $words = preg_match_all('/\S+/u', (string) $text);
        $this->minutes = (int) ceil($words / 225);

        if (!$showIndex) {
            return;
        }
        $links = [];
        $major = 0;
        $minor = 0;
        foreach ($query->query('//h2[@id] | //h3[@id]') as $node) {
            if (!$node instanceof DOMElement) {
                continue;
            }
            $id = $node->getAttribute('id');
            $title = self::normalize($node->textContent);
            if ($title !== '' && preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/D', $id)) {
                $nested = $this->redactionId !== '' && $node->tagName === 'h3' && $major > 0;
                if ($nested) {
                    $step = $major . '.' . ++$minor;
                } else {
                    $step = sprintf('%02d', ++$major);
                    $minor = 0;
                }
                $links[$id] = ['label' => $title, 'step' => $step, 'nested' => $nested];
            }
        }
        if (count($links) >= ($this->redactionId === '' ? 2 : 1)) {
            $this->headings = $links;
        }
    }

    public function html(): string
    {
        if (!$this->enabled) {
            return $this->main;
        }
        [$title, $enlarge, $close] = $this->labels;
        $html = '<div class="artBlogArticle01-reading"'
            . ($this->redactionId === '' ? '' : ' data-blog-redaction="' . self::escape($this->redactionId) . '"')
            . ' data-blog-enlarge="'
            . self::escape($enlarge) . '" data-blog-close="' . self::escape($close) . '">';
        if ($this->headings !== []) {
            $html .= '<aside class="artBlogArticle01-side">'
                . '<details class="artBlogArticle01-contents" open><summary>'
                . self::escape($title) . '</summary><ol>';
            foreach ($this->headings as $id => $heading) {
                $html .= ($heading['nested'] ? '<li class="artBlogArticle01-subheading">' : '<li>')
                    . '<a href="#' . self::escape($id) . '" data-step="'
                    . $heading['step'] . '">' . self::escape($heading['label']) . '</a></li>';
            }
            $html .= '</ol></details></aside>';
        }
        return $html . $this->main . '</div>';
    }

    /** Keep a distinct introduction. A verbatim lead stays in the body. */
    public function intro(BlogHeaderSelection $selection, ?string $excerpt): ?string
    {
        if (!$this->splitCover($selection) || $excerpt === null) {
            return $excerpt;
        }
        $text = self::normalize($excerpt);
        if ($text === $this->lead) {
            return null;
        }
        $prefix = preg_replace('/(?:…|\.{3})$/u', '', $text);
        return is_string($prefix) && $prefix !== $text && $prefix !== ''
            && str_starts_with($this->lead, $prefix) ? null : $excerpt;
    }

    /** Plain text, escaped by the existing moduleH1 renderer. */
    public function eyebrow(
        BlogHeaderSelection $selection,
        ?DateTimeImmutable $publishedAt,
        ?string $category = null
    ): ?string {
        if (!$this->splitCover($selection)) {
            return null;
        }
        $parts = [];
        if ($category !== null && trim($category) !== '') {
            $parts[] = trim($category);
        }
        if ($publishedAt !== null) {
            // A date-only label avoids server times and ICU's literal Basque suffix placeholders.
            $date = class_exists(IntlDateFormatter::class) && strtolower(substr($this->locale, 0, 2)) !== 'eu'
                ? IntlDateFormatter::formatObject($publishedAt, [IntlDateFormatter::LONG, IntlDateFormatter::NONE], $this->locale)
                : false;
            $parts[] = is_string($date) ? $date : $publishedAt->format(
                strtolower(substr($this->locale, 0, 2)) === 'eu' ? 'Y/m/d' : 'd/m/Y'
            );
        }
        if ($this->minutes > 0) {
            $parts[] = $this->minutes . ' ' . $this->labels[3];
        }
        return $parts === [] ? null : implode(' · ', $parts);
    }

    private function splitCover(BlogHeaderSelection $selection): bool
    {
        return $this->enabled && $selection->hero() === BlogHeroCatalog::HERO07
            && $selection->h1Module() === BlogH1ModuleCatalog::TYPE04;
    }

    private static function normalize(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
