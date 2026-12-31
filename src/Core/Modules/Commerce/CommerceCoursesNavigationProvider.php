<?php

declare(strict_types=1);

namespace App\Core\Modules\Commerce;

use App\Core\Commerce\CommerceCapabilities;
use App\Core\Modules\ModuleProjectProviderInterface;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\ModuleSessionNavigationProviderInterface;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Routing\WebAdminRoutePolicy;
use LogicException;
use Throwable;

/** Optional course manager. Its private entry point selects the inventory, never the menu. */
final class CommerceCoursesNavigationProvider implements
    ModuleProjectProviderInterface,
    ModuleSessionNavigationProviderInterface
{
    private const CONFIG = '/App/config/scheduled.php';
    private const RESERVED = [
        'login', 'logout', 'password', 'activate', 'action-unavailable', 'inline', 'profile',
        'users', 'accounts', 'communications', 'calendar', 'blog', 'commerce', 'display', 'media',
        'editor-preferences', 'forms', 'rates', 'school-documents', 'schoolpress', 'social', 'settings',
    ];

    private ?WebAdminNavigationItem $item = null;
    private bool $restricted = true;

    public static function moduleId(): string
    {
        return 'commerce';
    }

    public static function availableIn(string $projectRoot): bool
    {
        foreach ([self::CONFIG, '/App/app/scheduled/entry.php', '/App/views/scheduled/portal.php'] as $file) {
            $path = rtrim($projectRoot, '/\\') . $file;
            if (!is_file($path) || is_link($path) || !is_readable($path)) {
                return false;
            }
        }
        return true;
    }

    public function prepareNavigation(ModuleRegistry $registry, ModuleRuntimeContext $context): bool
    {
        $this->item = null;
        $root = rtrim($context->projectRoot(), '/\\');
        if (!$context->environmentIsUsable() || !$registry->isEnabled('commerce')
            || !$registry->isEnabled('accounts') || !self::availableIn($root)) {
            return false;
        }
        $env = $context->environment();
        $live = ($env['SCHEDULED_ENABLED'] ?? '') === '1';
        if (!$live && (($env['SCHEDULED_ADMIN_ENABLED'] ?? '') !== '1'
            || !is_string($env['SCHEDULED_SIMULATION_DIR'] ?? null)
            || trim($env['SCHEDULED_SIMULATION_DIR']) === '')) {
            return false;
        }

        try {
            $config = self::configuration($root . self::CONFIG);
            $access = $config['admin_access'] ?? 'system_superadmin';
            $path = $config['admin'] ?? null;
            if (!is_string($path) || !in_array($access, ['system_superadmin', 'capabilities'], true)) {
                return false;
            }
            $admin = (new WebAdminConfigLoader())->load($root, $env);
            $base = (new WebAdminRoutePolicy())->resolve($root, $admin->basePath(), $context->languages())->registeredPath();
            if ($base === null || !str_starts_with($path, $base . '/')) {
                return false;
            }
            $suffix = substr($path, strlen($base));
            if (in_array(explode('/', $suffix)[1], self::RESERVED, true)) {
                return false;
            }
            if (!$live) {
                $simulation = $config['simulation']['admin'] ?? null;
                if (!is_string($simulation) || !str_starts_with($simulation, $path . '/')
                    || !preg_match('~\A/[a-z0-9][a-z0-9_-]*(?:/[a-z0-9][a-z0-9_-]*)*\z~D', $simulation)) {
                    return false;
                }
            }

            $this->item = new WebAdminNavigationItem(
                self::moduleId(),
                WebAdminUi::text('Cursos', 'Ikastaroak'),
                $suffix,
                CommerceCapabilities::PRODUCTS_EDIT
            );
            $this->restricted = $access === 'system_superadmin';
            return true;
        } catch (Throwable) {
            // Unusable project configuration must not break the rest of the administration panel.
            return false;
        }
    }

    public function webAdminNavigationItem(): WebAdminNavigationItem
    {
        return $this->item ?? throw new LogicException('Course navigation requires a configured project.');
    }

    public function isVisibleFor(
        WebAdminAuthorizationService $authorization,
        #[\SensitiveParameter] string $sessionToken
    ): bool {
        return $this->item !== null
            && $authorization->hasCapability($sessionToken, CommerceCapabilities::INQUIRIES_MANAGE)
            && (!$this->restricted || $authorization->isSystemSuperadmin($sessionToken));
    }

    /** @return array<string,mixed> */
    private static function configuration(string $file): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $config = (static fn(string $path): mixed => require $path)($file);
            return is_array($config) && ob_get_length() === 0 ? $config : [];
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
