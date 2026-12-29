<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

use App\Core\Support\Paths;
use App\Core\WebAdmin\Display\ResourceSettings;
use App\Core\WebAdmin\Navigation\WebAdminNavigationItem;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalog;

/**
 * Builds a shell context only from navigation the authenticated actor may see.
 *
 * Authentication and the broad `webadmin.access` gate remain the caller's
 * responsibility. This factory deliberately performs only capability-based
 * presentation filtering and never replaces endpoint authorization.
 */
final class WebAdminShellContextFactory
{
    private const USERS_VIEW = 'webadmin.users.view';

    public function __construct(
        private readonly string $basePath,
        private readonly WebAdminAuthorizationService $authorization,
        private readonly WebAdminNavigationCatalog $navigation
    ) {
    }

    public function create(
        #[\SensitiveParameter]
        string $sessionToken,
        #[\SensitiveParameter]
        string $csrfToken,
        string $activePath,
        ?string $trustedInspectorHtml = null,
        ?WebAdminPageAssets $assets = null
    ): WebAdminShellContext {
        $visible = [];
        $slots = ResourceSettings::manifest(Paths::projectRoot());
        foreach ($this->navigation->items() as $item) {
            if ($this->authorization->hasCapability(
                $sessionToken,
                $item->requiredCapability()
            )) {
                $visible[] = $this->navigation->forAuthorizedViewer($item);
                if ($item->suffix() === '/calendar' && !empty($slots['calendar'])) {
                    $visible[] = new WebAdminNavigationItem('webadmin', 'Calendarios en la web', '/display/calendar', 'webadmin.calendar.view');
                }
                if ($item->suffix() === '/school-documents' && !empty($slots['documents'])) {
                    $visible[] = new WebAdminNavigationItem('webadmin', 'Categorías de documentos', '/display/categories', 'webadmin.calendar.view');
                    $visible[] = new WebAdminNavigationItem('webadmin', 'Documentos en la web', '/display/documents', 'webadmin.calendar.view');
                }
            }
        }

        // Modules can supply either a registered URL path or a navigation suffix.
        // Strip a complete admin prefix only, keeping similarly named routes intact.
        if (str_starts_with($activePath, $this->basePath . '/')) {
            $activePath = substr($activePath, strlen($this->basePath));
        }

        return new WebAdminShellContext(
            basePath: $this->basePath,
            logoutCsrf: $csrfToken,
            activePath: $activePath,
            showUsersLink: $this->authorization->hasCapability(
                $sessionToken,
                self::USERS_VIEW
            ),
            moduleNavigation: $visible,
            trustedInspectorHtml: $trustedInspectorHtml,
            assets: $assets,
            brand: WebAdminBrand::forProject(Paths::projectRoot())
        );
    }
}
