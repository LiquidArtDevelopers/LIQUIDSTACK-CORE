<?php

declare(strict_types=1);

namespace App\Core\Blog\Sitemap\Cache;

use App\Core\Blog\Configuration\BlogConfig;
use App\Core\Blog\Configuration\BlogPublicOrigin;
use App\Core\Blog\Http\BlogSitemapRenderer;
use JsonException;

final class BlogSitemapCacheIdentity
{
    public const CONTRACT_VERSION = 4;
    private const ENTRY_POLICY = 'published-indexable-v1';

    private function __construct(private readonly string $hash)
    {
    }

    public static function fromContract(
        BlogConfig $config,
        BlogPublicOrigin $origin,
        string $databaseIdentity = ''
    ): self {
        try {
            $payload = json_encode([
                'schema' => self::CONTRACT_VERSION,
                'renderer' => BlogSitemapRenderer::CONTRACT_VERSION,
                'entry_policy' => self::ENTRY_POLICY,
                'origin' => $origin->value(),
                'public_paths' => array_map($config->publicUrlPath(...), $config->publicPaths()),
                'external_article_paths' => $config->externalArticlePaths()->toArray(),
                'default_locale' => $config->defaultLocale(),
                'sitemap_path' => $config->sitemapPath(),
                'table_prefix' => $config->tablePrefix(),
                'ttl_seconds' => $config->sitemapCache()->ttlSeconds(),
                'database_identity' => $databaseIdentity,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BlogSitemapCacheException(
                'blog.sitemap_cache.identity_invalid'
            );
        }

        return new self(hash('sha256', $payload));
    }

    public function hash(): string
    {
        return $this->hash;
    }
}
