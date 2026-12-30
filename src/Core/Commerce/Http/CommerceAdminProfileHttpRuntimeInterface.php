<?php

declare(strict_types=1);

namespace App\Core\Commerce\Http;

use App\Core\WebAdmin\Profile\WebAdminPublicProfile;

/** Optional viewer preferences. Existing admin runtimes retain the UTC presentation. */
interface CommerceAdminProfileHttpRuntimeInterface
{
    public function profileForSession(#[\SensitiveParameter] string $sessionToken): ?WebAdminPublicProfile;
}
