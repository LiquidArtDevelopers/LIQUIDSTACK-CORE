<?php

declare(strict_types=1);

namespace App\Core\Blog\Configuration;

use App\Core\Database\DatabaseConnectionProfile;
use App\Core\Routing\PublicUrlPolicy;
use Throwable;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;

final class BlogConfigLoader
{
    private const ROOT_KEYS = [
        'public_paths',
        'external_article_paths',
        'sitemap_path',
        'public_article_view',
        'preview_asset_adapter',
        'latest_articles',
        'public_language_fallback',
        'public_index',
        'database',
        'sitemap_cache',
        'analytics',
    ];
    private const DATABASE_KEYS = ['connection', 'table_prefix'];
    private const SITEMAP_CACHE_KEYS = ['enabled', 'ttl_seconds'];
    private const ANALYTICS_KEYS = [
        'enabled',
        'retention_days',
        'session_timeout_seconds',
        'collect_in_dev',
    ];
    private const PUBLIC_INDEX_KEYS = ['page_size', 'pagination_paths', 'category_archives', 'tag_archives'];

    public function databaseConnection(string $projectRoot): string
    {
        $root = rtrim($projectRoot, '/\\');
        if ($root === '' || !is_dir($root)) {
            throw new BlogConfigException('project.root_missing');
        }

        $path = $root . '/' . BlogConfig::PROJECT_CONFIG_PATH;
        if (!file_exists($path) && !is_link($path)) {
            return DatabaseConnectionProfile::SHARED;
        }
        if (!is_file($path) || is_link($path) || !is_readable($path)) {
            throw new BlogConfigException(
                'config.project_file_not_regular',
                BlogConfig::PROJECT_CONFIG_PATH
            );
        }

        $raw = $this->requireArray($path);
        $this->assertOnlyKeys($raw, self::ROOT_KEYS, 'config');
        if (array_key_exists('public_article_view', $raw)) {
            BlogPublicArticleViewPath::fromProject(
                $root,
                $raw['public_article_view']
            );
        }
        if (array_key_exists('preview_asset_adapter', $raw)) {
            BlogPreviewAssetAdapterPath::fromProject(
                $root,
                $raw['preview_asset_adapter']
            );
        }
        $database = $raw['database'] ?? [];
        if (
            !is_array($database)
            || ($database !== [] && array_is_list($database))
        ) {
            throw new BlogConfigException(
                'config.expected_object',
                'database'
            );
        }
        $this->assertOnlyKeys($database, self::DATABASE_KEYS, 'database');
        $this->validateSitemapCache($raw['sitemap_cache'] ?? []);
        $this->validateAnalytics($raw['analytics'] ?? []);
        $this->validatePublicIndexShape($raw['public_index'] ?? []);
        $connection = $database['connection']
            ?? DatabaseConnectionProfile::SHARED;
        if (!DatabaseConnectionProfile::isSupported($connection)) {
            throw new BlogConfigException(
                'config.unsupported_database_connection',
                'database.connection'
            );
        }

        return $connection;
    }

    /** @param list<string> $languages */
    public function load(string $projectRoot, array $languages, array $environment = []): BlogConfig
    {
        $root = rtrim($projectRoot, '/\\');
        if ($root === '' || !is_dir($root)) {
            throw new BlogConfigException('project.root_missing');
        }

        $languages = $this->normalizeLanguages($languages);
        if ($languages === []) {
            throw new BlogConfigException(
                'config.languages_missing',
                'public_paths'
            );
        }

        $path = $root . '/' . BlogConfig::PROJECT_CONFIG_PATH;
        if (!file_exists($path) && !is_link($path)) {
            return BlogConfig::defaults($languages, new PublicUrlPolicy($environment));
        }
        if (!is_file($path) || is_link($path) || !is_readable($path)) {
            throw new BlogConfigException(
                'config.project_file_not_regular',
                BlogConfig::PROJECT_CONFIG_PATH
            );
        }

        $raw = $this->requireArray($path);
        $this->assertOnlyKeys($raw, self::ROOT_KEYS, 'config');

        $defaults = BlogConfig::defaults($languages);
        $publicPaths = $raw['public_paths'] ?? $defaults->publicPaths();
        $sitemapPath = $raw['sitemap_path'] ?? $defaults->sitemapPath();
        $database = $raw['database'] ?? [];
        $sitemapCache = $this->validateSitemapCache(
            $raw['sitemap_cache'] ?? []
        );
        $analytics = $this->validateAnalytics($raw['analytics'] ?? []);
        $publicArticleView = array_key_exists('public_article_view', $raw)
            ? BlogPublicArticleViewPath::fromProject(
                $root,
                $raw['public_article_view']
            )
            : null;
        $previewAssetAdapter = array_key_exists(
            'preview_asset_adapter',
            $raw
        )
            ? BlogPreviewAssetAdapterPath::fromProject(
                $root,
                $raw['preview_asset_adapter']
            )
            : null;

        if (
            !is_array($publicPaths)
            || $publicPaths === []
            || array_is_list($publicPaths)
        ) {
            throw new BlogConfigException(
                'config.expected_object',
                'public_paths'
            );
        }
        if (
            !is_array($database)
            || ($database !== [] && array_is_list($database))
        ) {
            throw new BlogConfigException(
                'config.expected_object',
                'database'
            );
        }
        $this->assertOnlyKeys($database, self::DATABASE_KEYS, 'database');

        $connection = $database['connection']
            ?? DatabaseConnectionProfile::SHARED;
        if (!DatabaseConnectionProfile::isSupported($connection)) {
            throw new BlogConfigException(
                'config.unsupported_database_connection',
                'database.connection'
            );
        }
        $tablePrefix = $database['table_prefix']
            ?? $defaults->tablePrefix();

        $normalizedPaths = $this->validatePublicPaths(
            $publicPaths,
            $languages
        );
        $policy = new PublicUrlPolicy($environment);
        // Validate the effective namespaces too; opt-in must not create root,
        // duplicate or overlapping public namespaces from distinct declarations.
        $this->validatePublicPaths(array_map(
            fn (string $path): string => $policy->moduleBasePath($path, $languages[0]),
            $normalizedPaths
        ), $languages);
        $publicIndex = $this->validatePublicIndex(
            $raw['public_index'] ?? [],
            $normalizedPaths
        );
        $this->validatePath($sitemapPath, 'sitemap_path');
        if (in_array($sitemapPath, $normalizedPaths, true)) {
            throw new BlogConfigException(
                'config.duplicate_route',
                'sitemap_path'
            );
        }
        foreach ($normalizedPaths as $locale => $publicPath) {
            if (str_starts_with($sitemapPath . '/', $publicPath . '/')) {
                throw new BlogConfigException(
                    'config.nested_sitemap_path',
                    'public_paths.' . $locale
                );
            }
        }
        $this->validateTablePrefix($tablePrefix);
        $external = new BlogExternalArticlePaths($raw['external_article_paths'] ?? [], $languages);
        if ($external->toArray() !== [] || $publicIndex->categoryArchives()->toArray() !== [] || $publicIndex->tagArchives()->toArray() !== []) {
            $privatePrefix = (new WebAdminConfigLoader())->load($root, $environment)->basePath();
            $claimedPaths = array_merge(array_column($external->routes(),'path'), array_column($publicIndex->categoryArchives()->toArray(),'path'), array_column($publicIndex->tagArchives()->toArray(),'path'));
            foreach ($claimedPaths as $claimed) if (rtrim($claimed,'/') === $privatePrefix || str_starts_with($claimed,rtrim($privatePrefix,'/').'/')) {
                throw new BlogConfigException('config.webadmin_route_collision','external_article_paths');
            }
        }
        $reserved = array_map(static fn(string $path): string => rtrim($path,'/'), array_merge(array_values($normalizedPaths), [$sitemapPath]));
        $allArchives = array_merge($publicIndex->categoryArchives()->toArray(), $publicIndex->tagArchives()->toArray());
        $seenArchives = [];
        foreach ($allArchives as $archive) {
            if (in_array(rtrim($archive['path'],'/'), $reserved, true)) throw new BlogConfigException('config.duplicate_route','public_index.category_archives');
            $archiveKey = rtrim($archive['path'],'/');
            if (isset($seenArchives[$archiveKey])) throw new BlogConfigException('config.duplicate_route','public_index');
            $seenArchives[$archiveKey] = true;
        }
        $archivePrefixes = array_map(static fn(array $archive): string => rtrim($archive['path'],'/'), $allArchives);
        foreach ($external->routes() as $article) {
            if (in_array(rtrim($article['path'],'/'), $reserved, true)) throw new BlogConfigException('config.duplicate_route','external_article_paths');
            foreach ($archivePrefixes as $prefix) if (rtrim($article['path'],'/') === $prefix || str_starts_with($article['path'], $prefix.'/')) throw new BlogConfigException('config.duplicate_route','external_article_paths');
        }

        if (array_key_exists('public_language_fallback', $raw) && !is_bool($raw['public_language_fallback'])) {
            throw new BlogConfigException('config.invalid_public_language_fallback', 'public_language_fallback');
        }
        if (array_key_exists('latest_articles', $raw) && !is_bool($raw['latest_articles'])) {
            throw new BlogConfigException('config.invalid_latest_articles', 'latest_articles');
        }
        return new BlogConfig(
            $normalizedPaths,
            $sitemapPath,
            $tablePrefix,
            'project',
            $connection,
            $languages[0],
            $publicArticleView,
            $sitemapCache,
            $analytics,
            $previewAssetAdapter,
            $publicIndex,
            new PublicUrlPolicy($environment),
            $external,
            $raw['latest_articles'] ?? false,
            $raw['public_language_fallback'] ?? false
        );
    }

    /**
     * @param array<string, string> $publicPaths
     */
    private function validatePublicIndex(
        mixed $value,
        array $publicPaths
    ): BlogPublicIndexConfig {
        $this->validatePublicIndexShape($value);
        /** @var array<string, mixed> $value */
        $pageSize = $value['page_size']
            ?? BlogPublicIndexConfig::DEFAULT_PAGE_SIZE;
        $paginationPaths = $value['pagination_paths']
            ?? BlogPublicIndexConfig::defaults($publicPaths)
                ->paginationPaths();
        if (!is_int($pageSize)) {
            throw new BlogConfigException(
                'config.public_index_page_size_invalid',
                'public_index.page_size'
            );
        }
        if (
            !is_array($paginationPaths)
            || $paginationPaths === []
            || array_is_list($paginationPaths)
        ) {
            throw new BlogConfigException(
                'config.expected_object',
                'public_index.pagination_paths'
            );
        }
        foreach ($publicPaths as $locale => $basePath) {
            $template = $paginationPaths[$locale] ?? null;
            if (
                !is_string($template)
                || !str_starts_with($template, $basePath . '/')
            ) {
                throw new BlogConfigException(
                    'config.public_index_pagination_path_invalid',
                    'public_index.pagination_paths.' . $locale
                );
            }
        }
        foreach (array_keys($paginationPaths) as $locale) {
            if (!is_string($locale) || !isset($publicPaths[$locale])) {
                throw new BlogConfigException(
                    'config.unknown_language',
                    'public_index.pagination_paths'
                );
            }
        }

        return new BlogPublicIndexConfig($paginationPaths, $pageSize,
            categoryArchives: new BlogCategoryArchiveRoutes($value['category_archives'] ?? [], array_keys($publicPaths)),
            tagArchives: new BlogTagArchiveRoutes($value['tag_archives'] ?? [], array_keys($publicPaths)));
    }

    private function validatePublicIndexShape(mixed $value): void
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new BlogConfigException(
                'config.expected_object',
                'public_index'
            );
        }
        $this->assertOnlyKeys(
            $value,
            self::PUBLIC_INDEX_KEYS,
            'public_index'
        );
        if (
            array_key_exists('page_size', $value)
            && (
                !is_int($value['page_size'])
                || $value['page_size'] < 1
                || $value['page_size']
                    > BlogPublicIndexConfig::MAX_PAGE_SIZE
            )
        ) {
            throw new BlogConfigException(
                'config.public_index_page_size_invalid',
                'public_index.page_size'
            );
        }
        if (
            array_key_exists('pagination_paths', $value)
            && (
                !is_array($value['pagination_paths'])
                || $value['pagination_paths'] === []
                || array_is_list($value['pagination_paths'])
            )
        ) {
            throw new BlogConfigException(
                'config.expected_object',
                'public_index.pagination_paths'
            );
        }
        if (array_key_exists('pagination_paths', $value)) {
            new BlogPublicIndexConfig(
                $value['pagination_paths'],
                $value['page_size']
                    ?? BlogPublicIndexConfig::DEFAULT_PAGE_SIZE
            );
        }
    }

    private function validateAnalytics(mixed $value): BlogAnalyticsConfig
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new BlogConfigException(
                'config.expected_object',
                'analytics'
            );
        }
        $this->assertOnlyKeys($value, self::ANALYTICS_KEYS, 'analytics');
        $enabled = $value['enabled'] ?? false;
        $retention = $value['retention_days']
            ?? BlogAnalyticsConfig::DEFAULT_RETENTION_DAYS;
        $sessionTimeout = $value['session_timeout_seconds']
            ?? BlogAnalyticsConfig::DEFAULT_SESSION_TIMEOUT_SECONDS;
        $collectInDevelopment = $value['collect_in_dev'] ?? false;
        if (!is_bool($enabled)) {
            throw new BlogConfigException(
                'config.analytics_enabled_invalid',
                'analytics.enabled'
            );
        }
        if (!is_int($retention)) {
            throw new BlogConfigException(
                'config.analytics_retention_invalid',
                'analytics.retention_days'
            );
        }
        if (!is_int($sessionTimeout)) {
            throw new BlogConfigException(
                'config.analytics_session_timeout_invalid',
                'analytics.session_timeout_seconds'
            );
        }
        if (!is_bool($collectInDevelopment)) {
            throw new BlogConfigException(
                'config.analytics_collect_in_dev_invalid',
                'analytics.collect_in_dev'
            );
        }

        return new BlogAnalyticsConfig(
            $enabled,
            $retention,
            $sessionTimeout,
            $collectInDevelopment
        );
    }

    private function validateSitemapCache(mixed $value): BlogSitemapCacheConfig
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new BlogConfigException(
                'config.expected_object',
                'sitemap_cache'
            );
        }
        $this->assertOnlyKeys(
            $value,
            self::SITEMAP_CACHE_KEYS,
            'sitemap_cache'
        );
        $enabled = $value['enabled'] ?? false;
        $ttl = $value['ttl_seconds']
            ?? BlogSitemapCacheConfig::DEFAULT_TTL_SECONDS;
        if (!is_bool($enabled)) {
            throw new BlogConfigException(
                'config.sitemap_cache_enabled_invalid',
                'sitemap_cache.enabled'
            );
        }
        if (!is_int($ttl)) {
            throw new BlogConfigException(
                'config.sitemap_cache_ttl_invalid',
                'sitemap_cache.ttl_seconds'
            );
        }

        return new BlogSitemapCacheConfig($enabled, $ttl);
    }

    /** @param list<string> $languages @return list<string> */
    private function normalizeLanguages(array $languages): array
    {
        $normalized = [];
        foreach ($languages as $language) {
            if (
                !is_string($language)
                || preg_match(
                    '/\A[a-z]{2}(?:-[a-z0-9]{2,8})?\z/i',
                    $language
                ) !== 1
            ) {
                throw new BlogConfigException(
                    'config.invalid_language',
                    'public_paths'
                );
            }
            $language = strtolower($language);
            if (isset($normalized[$language])) {
                throw new BlogConfigException(
                    'config.duplicate_language',
                    'public_paths.' . $language
                );
            }
            $normalized[$language] = true;
        }

        return array_keys($normalized);
    }

    /**
     * @param array<mixed> $paths
     * @param list<string> $languages
     * @return array<string, string>
     */
    private function validatePublicPaths(
        array $paths,
        array $languages
    ): array {
        $normalized = [];
        foreach ($paths as $locale => $path) {
            if (!is_string($locale) || !in_array($locale, $languages, true)) {
                throw new BlogConfigException(
                    'config.unknown_language',
                    'public_paths'
                );
            }
            $this->validatePath($path, 'public_paths.' . $locale);
            if (in_array($path, $normalized, true)) {
                throw new BlogConfigException(
                    'config.duplicate_route',
                    'public_paths.' . $locale
                );
            }
            $normalized[$locale] = $path;
        }

        foreach ($languages as $language) {
            if (!array_key_exists($language, $normalized)) {
                throw new BlogConfigException(
                    'config.language_route_missing',
                    'public_paths.' . $language
                );
            }
        }

        foreach ($normalized as $locale => $path) {
            foreach ($normalized as $otherLocale => $otherPath) {
                if (
                    $locale !== $otherLocale
                    && str_starts_with($otherPath . '/', $path . '/')
                ) {
                    throw new BlogConfigException(
                        'config.nested_public_path',
                        'public_paths.' . $otherLocale
                    );
                }
            }
        }

        return $normalized;
    }

    private function validatePath(mixed $value, string $key): void
    {
        if (
            !is_string($value)
            || strlen($value) > 512
            || preg_match(
                '#\A/[a-z0-9](?:[a-z0-9.-]{0,126}[a-z0-9])?(?:/[a-z0-9](?:[a-z0-9.-]{0,126}[a-z0-9])?)*\z#',
                $value
            ) !== 1
        ) {
            throw new BlogConfigException('config.invalid_path', $key);
        }
    }

    private function validateTablePrefix(mixed $value): void
    {
        if (
            !is_string($value)
            || preg_match('/\A[a-z][a-z0-9_]+_\z/', $value) !== 1
            || strlen($value) > BlogConfig::MAX_TABLE_PREFIX_LENGTH
        ) {
            throw new BlogConfigException(
                'config.invalid_table_prefix',
                'database.table_prefix'
            );
        }
    }

    /** @return array<string, mixed> */
    private function requireArray(string $path): array
    {
        $bufferLevel = ob_get_level();
        ob_start();

        try {
            $value = (static function (string $configPath): mixed {
                return require $configPath;
            })($path);
            $output = ob_get_clean();
        } catch (Throwable) {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
            throw new BlogConfigException(
                'config.project_file_load_failed',
                BlogConfig::PROJECT_CONFIG_PATH
            );
        }

        if ($output !== '') {
            throw new BlogConfigException(
                'config.project_file_emitted_output',
                BlogConfig::PROJECT_CONFIG_PATH
            );
        }
        if (
            !is_array($value)
            || ($value !== [] && array_is_list($value))
        ) {
            throw new BlogConfigException(
                'config.expected_object',
                BlogConfig::PROJECT_CONFIG_PATH
            );
        }

        return $value;
    }

    /**
     * @param array<mixed> $values
     * @param list<string> $allowed
     */
    private function assertOnlyKeys(
        array $values,
        array $allowed,
        string $prefix
    ): void {
        foreach (array_keys($values) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                $safeKey = is_string($key)
                    && preg_match('/\A[a-zA-Z0-9_.-]+\z/', $key) === 1
                    ? $prefix . '.' . $key
                    : $prefix;
                throw new BlogConfigException(
                    'config.unknown_key',
                    $safeKey
                );
            }
        }
    }
}
