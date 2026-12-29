<?php

declare(strict_types=1);

namespace App\Core\Blog\Configuration;

use App\Core\Database\DatabaseConnectionProfile;
use App\Core\Routing\PublicUrlPolicy;

final class BlogConfig
{
    public const PROJECT_CONFIG_PATH = 'App/config/modules/blog.php';
    public const DEFAULT_PUBLIC_SEGMENT = 'blog';
    public const DEFAULT_SITEMAP_PATH = '/blog-sitemap.xml';
    public const DEFAULT_TABLE_PREFIX = 'ls_blog_';
    public const MYSQL_IDENTIFIER_MAX_LENGTH = 64;
    public const LONGEST_TABLE_SUFFIX =
        'category_assignment_workspace_items';
    public const LONGEST_TABLE_SUFFIX_LENGTH = 35;
    public const MAX_TABLE_PREFIX_LENGTH =
        self::MYSQL_IDENTIFIER_MAX_LENGTH
        - self::LONGEST_TABLE_SUFFIX_LENGTH;

    /**
     * @param array<string, string> $publicPaths
     */
    public function __construct(
        private readonly array $publicPaths,
        private readonly string $sitemapPath,
        private readonly string $tablePrefix,
        private readonly string $source,
        private readonly string $databaseConnection =
            DatabaseConnectionProfile::SHARED,
        ?string $defaultLocale = null,
        private readonly ?BlogPublicArticleViewPath $publicArticleView = null,
        private readonly BlogSitemapCacheConfig $sitemapCache =
            new BlogSitemapCacheConfig(),
        private readonly BlogAnalyticsConfig $analytics =
            new BlogAnalyticsConfig(),
        private readonly ?BlogPreviewAssetAdapterPath
            $previewAssetAdapter = null,
        ?BlogPublicIndexConfig $publicIndex = null,
        private readonly PublicUrlPolicy $publicUrlPolicy = new PublicUrlPolicy([]),
        private readonly BlogExternalArticlePaths $externalArticlePaths = new BlogExternalArticlePaths(),
        public readonly bool $latestArticles = false,
        public readonly bool $publicLanguageFallback = false
    ) {
        $defaultLocale ??= array_key_first($publicPaths);
        if (
            !is_string($defaultLocale)
            || !array_key_exists($defaultLocale, $publicPaths)
        ) {
            throw new BlogConfigException(
                'config.default_language_missing',
                'public_paths'
            );
        }
        $this->defaultLocale = $defaultLocale;
        $index = $publicIndex ?? BlogPublicIndexConfig::defaults($publicPaths);
        $this->publicIndex = $publicUrlPolicy->isExplicit()
            ? $index->withPublicUrlPolicy($publicUrlPolicy, $this->defaultLocale)
            : $index;
    }

    private readonly string $defaultLocale;
    private readonly BlogPublicIndexConfig $publicIndex;

    /** @param list<string> $languages */
    public static function defaults(array $languages, ?PublicUrlPolicy $urlPolicy = null): self
    {
        $paths = [];
        foreach (array_values($languages) as $index => $language) {
            $paths[$language] = $index === 0
                ? '/' . self::DEFAULT_PUBLIC_SEGMENT
                : '/' . $language . '/' . self::DEFAULT_PUBLIC_SEGMENT;
        }

        return new self(
            $paths,
            self::DEFAULT_SITEMAP_PATH,
            self::DEFAULT_TABLE_PREFIX,
            'defaults',
            DatabaseConnectionProfile::SHARED,
            array_key_first($paths),
            publicUrlPolicy: $urlPolicy ?? new PublicUrlPolicy([])
        );
    }

    /** @return array<string, string> */
    public function publicPaths(): array
    {
        return array_map(
            fn (string $path): string => $this->publicUrlPolicy->moduleBasePath($path, $this->defaultLocale),
            $this->publicPaths
        );
    }

    public function publicPath(string $locale): ?string
    {
        return $this->publicPaths()[strtolower($locale)] ?? null;
    }

    public function externalArticlePaths(): BlogExternalArticlePaths { return $this->externalArticlePaths; }

    public function publicIndexPath(string $locale): ?string
    {
        $base = $this->publicPath($locale);
        return $base === null ? null : $this->publicUrlPath($base);
    }

    /** Central article URL projection for publication, cards and SEO. */
    public function articlePath(string $locale, string $slug): ?string
    {
        $external = $this->externalArticlePaths->pathFor($locale, $slug);
        if ($external !== null) return $external;
        $base = $this->publicPath($locale);
        return $base === null ? null : $this->publicUrlPath($base . '/' . $slug);
    }

    public function publicUrlPath(string $path): string
    {
        return $this->publicUrlPolicy->publicPath($path, $this->defaultLocale);
    }

    public function publicLookupPath(string $path): string
    {
        return $this->publicUrlPolicy->lookupPath($path);
    }

    public function sitemapPath(): string
    {
        return $this->sitemapPath;
    }

    public function databaseConnection(): string
    {
        return $this->databaseConnection;
    }

    public function tablePrefix(): string
    {
        return $this->tablePrefix;
    }

    public function source(): string
    {
        return $this->source;
    }

    public function defaultLocale(): string
    {
        return $this->defaultLocale;
    }

    public function publicArticleView(): ?string
    {
        return $this->publicArticleView?->relativePath();
    }

    public function publicArticleViewPath(): ?string
    {
        return $this->publicArticleView?->absolutePath();
    }

    public function sitemapCache(): BlogSitemapCacheConfig
    {
        return $this->sitemapCache;
    }

    public function analytics(): BlogAnalyticsConfig
    {
        return $this->analytics;
    }

    public function previewAssetAdapter(): ?string
    {
        return $this->previewAssetAdapter?->relativePath();
    }

    public function previewAssetAdapterPath(): ?string
    {
        return $this->previewAssetAdapter?->absolutePath();
    }

    public function publicIndex(): BlogPublicIndexConfig
    {
        return $this->publicIndex;
    }

    /** @return array<string, mixed> */
    public function toSafeArray(): array
    {
        $safe = [
            'source' => $this->source,
            'public_paths' => $this->publicPaths(),
            'sitemap_path' => $this->sitemapPath,
            'database' => [
                'connection' => $this->databaseConnection(),
                'table_prefix' => $this->tablePrefix,
            ],
            'sitemap_cache' => $this->sitemapCache->toSafeArray(),
            'analytics' => $this->analytics->toSafeArray(),
            'public_index' => $this->publicIndex()->toSafeArray(),
        ];

        if ($this->externalArticlePaths->toArray() !== []) $safe['external_article_paths'] = $this->externalArticlePaths->toArray();
        if ($this->latestArticles) $safe['latest_articles'] = true;
        if ($this->publicLanguageFallback) {
            $safe['public_language_fallback'] = true;
        }
        if ($this->publicArticleView !== null) {
            $safe['public_article_view'] =
                $this->publicArticleView->relativePath();
        }
        if ($this->previewAssetAdapter !== null) {
            $safe['preview_asset_adapter'] =
                $this->previewAssetAdapter->relativePath();
        }

        return $safe;
    }
}
