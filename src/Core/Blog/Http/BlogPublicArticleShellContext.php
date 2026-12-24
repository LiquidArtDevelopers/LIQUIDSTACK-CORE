<?php

declare(strict_types=1);

namespace App\Core\Blog\Http;

use App\Core\Blog\PublicShell\BlogPublicShellSecurityContext;

/** Typed public-shell state exposed to a project-owned article view. */
final class BlogPublicArticleShellContext
{
    public const PUBLIC_RUNTIME_URL = '/assets/modules/blog/blog-public.js';

    public function __construct(
        private readonly BlogPublicShellSecurityContext $security
    ) {
    }

    public function nonce(): string
    {
        return $this->security->nonce();
    }

    public function publicRuntimeUrl(): string
    {
        return self::PUBLIC_RUNTIME_URL;
    }

    /**
     * Resolve the project catalog after the article adapter has loaded it.
     * The view and adapter can be updated independently by Composer.
     *
     * @param array<array-key, mixed> $catalog
     * @return array{related: string, index: string} Unescaped text for the view.
     */
    public function navigationLabels(string $locale, array $catalog): array
    {
        $labels = match (strtolower(explode('-', $locale, 2)[0])) {
            'es' => [
                'related' => 'Noticias relacionadas',
                'index' => 'Ver todas las noticias',
            ],
            'eu' => [
                'related' => 'Lotutako albisteak',
                'index' => 'Albiste guztiak ikusi',
            ],
            default => [
                'related' => 'Related news',
                'index' => 'View all news',
            ],
        };
        foreach ([
            'related' => 'blog_article_related_heading',
            'index' => 'blog_article_all_news_label',
        ] as $name => $key) {
            $entry = $catalog[$key] ?? null;
            $value = is_object($entry)
                ? ($entry->text ?? null)
                : (is_array($entry) ? ($entry['text'] ?? null) : null);
            if (is_string($value) && trim($value) !== '') {
                $labels[$name] = trim($value);
            }
        }

        return $labels;
    }

    public function security(): BlogPublicShellSecurityContext
    {
        return $this->security;
    }

    /** @return array<string, bool|string> */
    public function __debugInfo(): array
    {
        return [
            'nonce' => '[redacted]',
            'public_runtime_url' => self::PUBLIC_RUNTIME_URL,
            'security_headers' => array_fill_keys(
                array_keys($this->security->headers()),
                true
            ),
        ];
    }
}
