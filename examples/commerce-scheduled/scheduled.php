<?php
declare(strict_types=1);

use App\Core\WebAdmin\Mail\WebAdminMailConfigurationLoader;

// Copy to App/config/scheduled.php only for a project that needs scheduled offerings.
// Add EU labels, paths, home and privacy together. Supply actual public routes and identity rules.
return [
    'paths' => ['es' => '/cursos/'],
    'home' => ['es' => '/'],
    'privacy' => ['es' => '/privacidad/'],
    'admin' => '/admin/cursos',
    'admin_access' => 'system_superadmin',
    'admin_home' => '/admin',
    'admin_login' => '/admin/login',
    'catalog_view' => 'week',
    'embedded_views' => [],
    // Optional. Requires an isolated Stripe test workspace. Never list these paths in navigation or sitemaps.
    'stripe_test' => [
        'admin' => '/admin/cursos/stripe-test',
        'paths' => ['es' => '/pruebas/cursos-stripe/'],
        'public_open_by_default' => false,
    ],
    'simulation' => [
        'admin' => '/admin/cursos/pruebas',
        'paths' => ['es' => '/admin/cursos/pruebas/alumno/'],
        'public_paths' => ['es' => '/pruebas/inscripciones/'],
        'public_open_by_default' => false,
    ],
    'timezone' => 'Europe/Madrid',
    'country_code' => '34',
    'member_role' => 'member',
    'channels' => ['workshops' => 'Talleres'],
    'labels' => [],
    'brand' => 'Centro de formación',
    'logo' => '',
    'favicon' => '',
    'mail' => static function (array $environment, bool $local) {
        if ($local) {
            throw new RuntimeException('Configure a local capture transport before enabling mail.');
        }
        return (new WebAdminMailConfigurationLoader())->load($environment);
    },
];
