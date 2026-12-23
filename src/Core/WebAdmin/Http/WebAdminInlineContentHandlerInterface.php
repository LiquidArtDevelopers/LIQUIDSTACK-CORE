<?php
declare(strict_types=1);

namespace App\Core\WebAdmin\Http;

use App\Core\Http\Request;
use App\Core\Http\Response;

/** A trusted project adapter, invoked only after the native Admin gate. */
interface WebAdminInlineContentHandlerInterface
{
    /** @param array<string,mixed> $environment */
    public function handleInline(
        Request $request,
        string $projectRoot,
        array $environment,
        WebAdminHttpRuntime $runtime
    ): Response;
}
