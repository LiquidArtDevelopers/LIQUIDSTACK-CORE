<?php
declare(strict_types=1);
use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Forms\Runtime\FormsPublicBootstrap;
use App\Core\Forms\Runtime\FormsPublicHttpController;
use App\Core\Http\Request;
use App\Core\Support\Paths;

require_once __DIR__ . '/_moduleFormPublic.php';
if (session_status() === PHP_SESSION_NONE) session_start();
$formRequest = isset($request) && $request instanceof Request ? $request : Request::fromGlobals();
$formHttp = new FormsPublicHttpController(new FormsPublicBootstrap(Paths::projectRoot(), $_ENV), ProjectRuntimeProfile::fromEnvironment($_ENV),
    static fn (array $state): string => controller('moduleForm01', 0, ['state' => $state]));
$formHttp->submit($formRequest, $_SESSION)->emit();
