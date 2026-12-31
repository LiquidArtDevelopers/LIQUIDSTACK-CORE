<?php

declare(strict_types=1);

namespace App\Core\Modules;

use RuntimeException;

final class ModuleDefinition
{
    private const SCHEMA = 1;
    // Optional Scheduled Commerce files form one managed set. Never allow
    // arbitrary includes, JS entrypoints or worker scripts under its name.
    private const SCHEDULED_TARGETS = [
        'App/controllers/moduleCourseCatalog01.php',
        'App/includes/_moduleCourseCatalog01.php',
        'App/templates/_moduleCourseCatalog01.html',
        'App/views/scheduled/portal.php',
        'public/assets/scheduled-push/sw.js',
        'src/js/resources/_moduleCourseCatalog01.js',
        'src/js/scheduled.js',
        'src/js/scheduled/account.js',
        'src/js/scheduled/availability.js',
        'src/js/scheduled/cart.js',
        'src/js/scheduled/chat.js',
        'src/js/scheduled/courseOptions.js',
        'src/js/scheduled/payment.js',
        'src/js/scheduled/planner.js',
        'src/js/scheduled/realtime.js',
        'src/js/scheduled/roster.js',
        'src/js/scheduled/storefront.js',
        'src/scss/resources/_moduleCourseCatalog01.scss',
        'src/scss/scheduled.scss',
        'src/scss/scheduled/_cart.scss',
        'src/scss/scheduled/_chat.scss',
        'src/scss/scheduled/_courseCatalog.scss',
        'src/scss/scheduled/_courseOptions.scss',
        'src/scss/scheduled/_payment.scss',
        'src/scss/scheduled/_planner.scss',
        'src/scss/scheduled/_practiceGuest.scss',
        'src/scss/scheduled/_roster.scss',
    ];

    private const PROVIDER_TYPES = [
        'routes',
        'middleware',
        'services',
        'navigation',
        'capabilities',
        'migrations',
        'sitemap',
    ];

    /**
     * @param list<string> $dependencies
     * @param array<string, list<string>> $providers
     * @param list<array{
     *     source: string,
     *     target: string,
     *     type: 'file'|'dir',
     *     policy: 'managed_hash'|'install_if_missing'|'merge_json_additive',
     *     group: string,
     *     track_state: bool
     * }> $projectFiles
     */
    private function __construct(
        private readonly string $id,
        private readonly string $packageName,
        private readonly array $dependencies,
        private readonly array $providers,
        private readonly array $resources,
        private readonly array $projectFiles,
        private readonly string $root
    ) {
    }

    public static function fromManifest(string $manifestPath): self
    {
        if (!is_file($manifestPath) || is_link($manifestPath)) {
            throw new RuntimeException(sprintf(
                'No existe un manifiesto de módulo regular en %s.',
                $manifestPath
            ));
        }

        $raw = file_get_contents($manifestPath);
        if (!is_string($raw)) {
            throw new RuntimeException(sprintf(
                'No se pudo leer el manifiesto de módulo %s.',
                $manifestPath
            ));
        }

        try {
            $manifest = json_decode(
                self::stripUtf8Bom($raw),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $exception) {
            throw new RuntimeException(sprintf(
                'JSON inválido en %s: %s',
                $manifestPath,
                $exception->getMessage()
            ), 0, $exception);
        }

        if (!is_array($manifest) || ($manifest['schema'] ?? null) !== self::SCHEMA) {
            throw new RuntimeException(sprintf(
                'El manifiesto %s no usa el schema de módulo %d.',
                $manifestPath,
                self::SCHEMA
            ));
        }

        $id = self::requiredIdentifier($manifest, 'id', $manifestPath);
        $directoryId = basename(dirname($manifestPath));
        if ($directoryId !== $id) {
            throw new RuntimeException(sprintf(
                'El módulo %s debe vivir en un directorio con el mismo nombre.',
                $id
            ));
        }

        $packageName = self::requiredPackageName($manifest, $manifestPath);
        $dependencies = self::parseDependencies($manifest, $manifestPath);
        $providers = self::parseProviders($manifest, $manifestPath);
        $resources = self::parseResources($manifest, $manifestPath);
        $projectFiles = self::parseProjectFiles(
            $manifest,
            $manifestPath,
            $id,
            $resources
        );

        return new self(
            $id,
            $packageName,
            $dependencies,
            $providers,
            $resources,
            $projectFiles,
            dirname($manifestPath)
        );
    }

    public function id(): string
    {
        return $this->id;
    }

    public function packageName(): string
    {
        return $this->packageName;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return $this->dependencies;
    }

    /**
     * @return list<string>
     */
    public function providers(string $type): array
    {
        return $this->providers[$type] ?? [];
    }

    /**
     * @return list<array{
     *     source: string,
     *     target: string,
     *     type: 'file'|'dir',
     *     policy: 'managed_hash'|'install_if_missing'|'merge_json_additive',
     *     group: string,
     *     track_state: bool
     * }>
     */
    public function projectFiles(): array
    {
        return $this->projectFiles;
    }

    /** @return list<string> */
    public function resources(): array
    {
        return $this->resources;
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * @return list<string>
     */
    public static function providerTypes(): array
    {
        return self::PROVIDER_TYPES;
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private static function requiredIdentifier(
        array $manifest,
        string $key,
        string $manifestPath
    ): string {
        $value = $manifest[$key] ?? null;
        if (
            !is_string($value)
            || preg_match('/\A[a-z][a-z0-9-]*\z/', $value) !== 1
        ) {
            throw new RuntimeException(sprintf(
                'El campo %s de %s no es un identificador de módulo válido.',
                $key,
                $manifestPath
            ));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private static function requiredPackageName(
        array $manifest,
        string $manifestPath
    ): string {
        $value = $manifest['package'] ?? null;
        if (
            !is_string($value)
            || preg_match(
                '/\A[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]?|-{0,2})[a-z0-9]+)*\z/',
                $value
            ) !== 1
        ) {
            throw new RuntimeException(sprintf(
                'El campo package de %s no es un nombre Composer válido.',
                $manifestPath
            ));
        }

        return strtolower($value);
    }

    /**
     * @param array<string, mixed> $manifest
     * @return list<string>
     */
    private static function parseDependencies(
        array $manifest,
        string $manifestPath
    ): array {
        $values = $manifest['requires'] ?? [];
        if (!is_array($values) || !array_is_list($values)) {
            throw new RuntimeException(sprintf(
                'El campo requires de %s debe ser una lista.',
                $manifestPath
            ));
        }

        $dependencies = [];
        foreach ($values as $value) {
            if (
                !is_string($value)
                || preg_match('/\A[a-z][a-z0-9-]*\z/', $value) !== 1
            ) {
                throw new RuntimeException(sprintf(
                    'Dependencia de módulo inválida en %s.',
                    $manifestPath
                ));
            }

            $dependencies[] = $value;
        }

        return array_values(array_unique($dependencies));
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, list<string>>
     */
    private static function parseProviders(
        array $manifest,
        string $manifestPath
    ): array {
        $values = $manifest['providers'] ?? [];
        if (!is_array($values) || ($values !== [] && array_is_list($values))) {
            throw new RuntimeException(sprintf(
                'El campo providers de %s debe ser un objeto.',
                $manifestPath
            ));
        }

        $providers = [];
        foreach ($values as $type => $classes) {
            if (
                !is_string($type)
                || preg_match('/\A[a-z][a-z0-9_-]*\z/', $type) !== 1
                || !in_array($type, self::PROVIDER_TYPES, true)
                || !is_array($classes)
                || !array_is_list($classes)
            ) {
                throw new RuntimeException(sprintf(
                    'Proveedor de módulo inválido en %s.',
                    $manifestPath
                ));
            }

            $providers[$type] = [];
            foreach ($classes as $className) {
                if (
                    !is_string($className)
                    || preg_match(
                        '/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/',
                        $className
                    ) !== 1
                ) {
                    throw new RuntimeException(sprintf(
                        'Clase de provider inválida en %s.',
                        $manifestPath
                    ));
                }

                $providers[$type][] = $className;
            }
        }

        return $providers;
    }

    /**
     * @param array<string, mixed> $manifest
     * @return list<array{
     *     source: string,
     *     target: string,
     *     type: 'file'|'dir',
     *     policy: 'managed_hash'|'install_if_missing'|'merge_json_additive',
     *     group: string,
     *     track_state: bool
     * }>
     */
    private static function parseProjectFiles(
        array $manifest,
        string $manifestPath,
        string $id,
        array $resources
    ): array {
        $values = $manifest['project_files'] ?? [];
        if (!is_array($values) || !array_is_list($values)) {
            throw new RuntimeException(sprintf(
                'El campo project_files de %s debe ser una lista.',
                $manifestPath
            ));
        }

        $supportedPolicies = [
            'managed_hash',
            'install_if_missing',
            'merge_json_additive',
        ];
        $files = [];
        $targets = [];

        foreach ($values as $entry) {
            if (!is_array($entry) || array_is_list($entry)) {
                throw new RuntimeException(sprintf(
                    'Entrada project_files inválida en %s.',
                    $manifestPath
                ));
            }

            $source = self::relativePath($entry['source'] ?? null, 'source', $manifestPath);
            $target = self::relativePath($entry['target'] ?? null, 'target', $manifestPath);
            $type = $entry['type'] ?? 'file';
            $policy = $entry['policy'] ?? 'managed_hash';
            $trackState = $entry['track_state'] ?? true;
            $groupName = $entry['group'] ?? $target;

            if (!in_array($type, ['file', 'dir'], true)) {
                throw new RuntimeException(sprintf(
                    'Tipo project_files inválido en %s.',
                    $manifestPath
                ));
            }
            if (!is_string($policy) || !in_array($policy, $supportedPolicies, true)) {
                throw new RuntimeException(sprintf(
                    'Política project_files inválida en %s.',
                    $manifestPath
                ));
            }
            if ($target === 'public/.php.ini' && $policy !== 'install_if_missing') {
                throw new RuntimeException(sprintf(
                    'public/.php.ini solo admite install_if_missing en %s.',
                    $manifestPath
                ));
            }
            if (
                $policy === 'merge_json_additive'
                && (
                    $type !== 'file'
                    || strtolower(pathinfo($source, PATHINFO_EXTENSION)) !== 'json'
                    || strtolower(pathinfo($target, PATHINFO_EXTENSION)) !== 'json'
                )
            ) {
                throw new RuntimeException(sprintf(
                    'merge_json_additive solo admite ficheros JSON explícitos en %s.',
                    $manifestPath
                ));
            }
            if (!is_bool($trackState)) {
                throw new RuntimeException(sprintf(
                    'track_state debe ser booleano en %s.',
                    $manifestPath
                ));
            }
            if (
                !is_string($groupName)
                || $groupName === ''
                || preg_match('/[\x00-\x1F\x7F:]/', $groupName) === 1
            ) {
                throw new RuntimeException(sprintf(
                    'group debe ser un identificador no vacío y sin dos puntos en %s.',
                    $manifestPath
                ));
            }

            if ($id === 'commerce' && ($groupName === 'commerce-scheduled' || in_array($target, self::SCHEDULED_TARGETS, true))) {
                if ($groupName !== 'commerce-scheduled' || $type !== 'file' || $policy !== 'managed_hash'
                    || !$trackState || !in_array('moduleCourseCatalog01', $resources, true)
                    || !in_array($target, self::SCHEDULED_TARGETS, true) || $source !== 'resources/project/' . $target) {
                    throw new RuntimeException(sprintf(
                        'Destino no admitido para Cursos de Commerce en %s: %s.',
                        $manifestPath, $target
                    ));
                }
            } else {
                self::assertNamespacedProjectTarget(
                    $target,
                    $id,
                    $manifestPath,
                    $type,
                    $resources
                );
            }
            self::assertUniqueProjectTarget(
                $target,
                $type,
                $targets,
                $manifestPath
            );
            $targets[] = ['target' => $target, 'type' => $type];

            $files[] = [
                'source' => $source,
                'target' => $target,
                'type' => $type,
                'policy' => $policy,
                'group' => 'module:' . $id . ':' . $groupName,
                'track_state' => $trackState,
            ];
        }

        return $files;
    }

    /**
     * @param array<string, mixed> $manifest
     * @return list<string>
     */
    private static function parseResources(
        array $manifest,
        string $manifestPath
    ): array {
        $values = $manifest['resources'] ?? [];
        if (!is_array($values) || !array_is_list($values)) {
            throw new RuntimeException(sprintf(
                'El campo resources de %s debe ser una lista.',
                $manifestPath
            ));
        }

        $resources = [];
        foreach ($values as $value) {
            if (
                !is_string($value)
                || preg_match(
                    '/\A(?:art|hero|module|nav|sect|section)[A-Za-z0-9]+\z/',
                    $value
                ) !== 1
            ) {
                throw new RuntimeException(sprintf(
                    'Recurso de mÃ³dulo invÃ¡lido en %s.',
                    $manifestPath
                ));
            }
            $resources[] = $value;
        }

        return array_values(array_unique($resources));
    }

    private static function relativePath(
        mixed $value,
        string $key,
        string $manifestPath
    ): string {
        if (!is_string($value) || $value === '') {
            throw new RuntimeException(sprintf(
                'La ruta %s de %s no es válida.',
                $key,
                $manifestPath
            ));
        }

        $normalized = str_replace('\\', '/', $value);
        $segments = explode('/', $normalized);
        if (
            str_starts_with($normalized, '/')
            || preg_match('/\A[A-Za-z]:\//', $normalized) === 1
            || preg_match('/[\x00-\x1F\x7F:]/', $normalized) === 1
            || in_array('..', $segments, true)
            || in_array('.', $segments, true)
            || in_array('', $segments, true)
        ) {
            throw new RuntimeException(sprintf(
                'La ruta %s de %s debe ser relativa y no puede escapar del módulo.',
                $key,
                $manifestPath
            ));
        }

        return $normalized;
    }

    /**
     * @param 'file'|'dir' $type
     * @param list<array{target: string, type: 'file'|'dir'}> $targets
     */
    private static function assertUniqueProjectTarget(
        string $target,
        string $type,
        array $targets,
        string $manifestPath
    ): void {
        foreach ($targets as $existing) {
            $same = $target === $existing['target'];
            $insideExistingDirectory = $existing['type'] === 'dir'
                && str_starts_with($target, $existing['target'] . '/');
            $containsExistingTarget = $type === 'dir'
                && str_starts_with(
                    $existing['target'],
                    $target . '/'
                );

            if ($same || $insideExistingDirectory || $containsExistingTarget) {
                throw new RuntimeException(sprintf(
                    'El destino %s colisiona con otra entrada project_files de %s.',
                    $target,
                    $manifestPath
                ));
            }
        }
    }

    private static function assertNamespacedProjectTarget(
        string $target,
        string $id,
        string $manifestPath,
        string $type,
        array $resources
    ): void {
        if ($id === 'webadmin' && $type === 'file' && $target === 'public/.php.ini') {
            return;
        }

        $roots = [
            'public/assets/modules/' . $id,
            'src/js/modules/' . $id,
            'src/scss/modules/' . $id,
        ];

        foreach ($roots as $root) {
            if ($target === $root || str_starts_with($target, $root . '/')) {
                return;
            }
        }

        if ($type === 'file') {
            // Optional Accounts publishes only neutral configuration/hooks.
            // Project factories, secrets, routes and private content stay owned
            // by the consumer and are deliberately outside this allowlist.
            if ($id === 'accounts' && in_array($target, [
                'App/config/modules/accounts.php',
                'App/config/accounts-access.php',
                'App/app/_moduleAccountsPage.php',
                'App/app/_moduleAccountsLogin.php',
                'App/app/_moduleAccountsRecover.php',
                'App/app/_moduleAccountsReset.php',
                'App/app/_moduleAccountsPrivate.php',
            ], true)) {
                return;
            }
            // Calendar ships intrinsically with WebAdmin. Authorize its exact
            // public composition, without opening arbitrary project/config paths.
            if (
                $id === 'webadmin'
                && in_array($target, [
                    'App/app/_moduleCalendarPublicIndex.php',
                    'App/app/_moduleCalendarPublicEvent.php',
                    'App/app/_moduleCalendarPublicCollections.php',
                    'App/app/_moduleCalendarPublicShell.php',
                    'App/app/showroom/calendarDemo.php',
                    'App/controllers/_calendarResources.php',
                    'App/config/languages/calendar/es.json',
                    'App/config/languages/calendar/eu.json',
                    'App/config/languages/calendar/en.json',
                    'App/views/calendar-index.php',
                    'App/views/calendar-event.php',
                    'src/js/calendar.js',
                    'src/scss/calendar.scss',
                ], true)
            ) {
                return;
            }

            if (
                $id === 'blog'
                && in_array($target, [
                    'App/views/blog-article.php',
                    'src/js/blogArticle.js',
                    'src/scss/blogArticle.scss',
                    'src/scss/_blogEditorialPalette.scss',
                ], true)
            ) {
                return;
            }

            if (
                $id === 'commerce'
                && in_array($target, [
                    'App/config/modules/commerce.php',
                    'App/config/languages/commerce/es.json',
                    'App/config/languages/commerce/eu.json',
                    'App/config/languages/commerce/en.json',
                    'App/app/_moduleCommercePublic.php',
                    'App/app/commerce/CommercePresentationAdapter.php',
                    'App/app/commerce/CommerceSelection.php',
                    'App/views/commerce.php',
                    'App/views/commerce-item.php',
                    'App/views/commerce-inquiry.php',
                    'src/js/commerce.js',
                    'src/js/commerceItem.js',
                    'src/js/commerceInquiry.js',
                    'src/scss/commerce.scss',
                    'src/scss/commerceItem.scss',
                    'src/scss/commerceInquiry.scss',
                    'src/js/resources/_commerce.js',
                    'src/js/resources/_commerceBasket.js',
                ], true)
            ) {
                return;
            }

            // Only the optional Commerce stock resource owns these companions.
            if (
                $id === 'commerce'
                && in_array('sectionCommerceStock01', $resources, true)
                && in_array($target, [
                    'App/app/commerce/CommerceStockCard.php',
                    'App/templates/_sectionCommerceStock01Button.html',
                    'App/templates/_sectionCommerceStock01Card.html',
                    'App/templates/_sectionCommerceStock01Empty.html',
                    'App/templates/_sectionCommerceStock01Form.html',
                    'App/templates/_sectionCommerceStock01Image.html',
                ], true)
            ) {
                return;
            }

            $moduleClassId = implode('', array_map(
                static fn (string $part): string => ucfirst($part),
                explode('-', $id)
            ));
            $moduleHooks = [
                'App/app/_module'
                    . $moduleClassId
                    . 'PublicArticle.php',
                'App/app/_module'
                    . $moduleClassId
                    . 'PublicCollections.php',
                'App/app/_module'
                    . $moduleClassId
                    . 'PublicIndex.php',
                'App/controllers/_module'
                    . $moduleClassId
                    . 'Resources.php',
                'App/views/showroom/_' . $id . '.php',
                'src/js/showroom/' . $id . '.js',
                'src/scss/showroom/' . $id . '.scss',
            ];
            if (in_array($target, $moduleHooks, true)) {
                return;
            }

            foreach ($resources as $resource) {
                if (in_array($target, [
                    'App/controllers/' . $resource . '.php',
                    'App/templates/_' . $resource . '.html',
                    'src/scss/resources/_' . $resource . '.scss',
                    'src/js/resources/_' . $resource . '.js',
                ], true)) {
                    return;
                }
            }
        }

        throw new RuntimeException(sprintf(
            'El destino %s de %s no pertenece al espacio público del módulo %s.',
            $target,
            $manifestPath,
            $id
        ));
    }

    private static function stripUtf8Bom(string $contents): string
    {
        return str_starts_with($contents, "\xEF\xBB\xBF")
            ? substr($contents, 3)
            : $contents;
    }
}
