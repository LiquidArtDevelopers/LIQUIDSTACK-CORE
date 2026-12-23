<?php
declare(strict_types=1);

use App\Core\Forms\FormService;
use App\Core\Forms\Runtime\FormsPublicBootstrap;
use App\Core\Support\Paths;

/** Managed resource support; require before DOCTYPE, never from the renderer. */
function module_form_public_bootstrap(): FormsPublicBootstrap
{
    static $bootstrap = null;
    $bootstrap ??= new FormsPublicBootstrap(Paths::projectRoot(), $_ENV);
    return $bootstrap;
}

function module_form_public_service(): FormService { return module_form_public_bootstrap()->service(); }

function module_form_public_state(string $key, string $locale, bool $emitHeaders = true): array
{
    if (headers_sent()) throw new RuntimeException('forms.output_started');
    if (session_status() === PHP_SESSION_NONE && !session_start()) throw new RuntimeException('forms.session_unavailable');
    if (session_status() !== PHP_SESSION_ACTIVE) throw new RuntimeException('forms.session_unavailable');
    if ($emitHeaders) {
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: strict-origin-when-cross-origin');
    }
    try { return module_form_public_bootstrap()->decorateState(module_form_public_service()->state($_SESSION, $key, $locale)); }
    catch (Throwable) { return []; } // Never publish tokens or configuration errors.
}
