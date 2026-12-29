<?php

declare(strict_types=1);

namespace App\Core\Commerce\Dashboard;

use App\Core\Commerce\CommerceCapabilities;
use App\Core\Commerce\Configuration\CommerceConfigLoader;
use App\Core\Commerce\Persistence\CommerceTableNames;
use App\Core\Modules\Commerce\CommerceHttpSchemaGate;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Dashboard\CallbackDashboardProvider;
use PDO;
use RuntimeException;

/** Independent, read-only contributions. A product viewer never needs inquiry access. */
final class PdoCommerceDashboard
{
    public const PRODUCTS = [
        'id' => 'products', 'label' => 'Productos', 'path' => '/commerce',
        'editor_dialog' => true, 'create_path' => '/commerce/products/new', 'create_label' => 'Añadir producto',
        'open_label' => 'Ver catálogo', 'empty_label' => 'Aún no hay productos.',
        'view' => CommerceCapabilities::PRODUCTS_VIEW, 'write' => [CommerceCapabilities::PRODUCTS_EDIT],
    ];

    public const INQUIRIES = [
        'id' => 'inquiries', 'label' => 'Solicitudes', 'path' => '/commerce/inquiries',
        'create_path' => null, 'open_label' => 'Ver solicitudes',
        'empty_label' => 'Aún no hay solicitudes.',
        'view' => CommerceCapabilities::INQUIRIES_VIEW, 'write' => [],
    ];

    public function __construct(
        private readonly PDO $pdo,
        private readonly CommerceTableNames $tables,
        private readonly string $locale
    ) {
    }

    /** @return list<CallbackDashboardProvider> */
    public static function providers(
        PDO $pdo,
        ModuleRegistry $registry,
        ModuleRuntimeContext $context,
        WebAdminConfig $admin
    ): array {
        if (!$registry->isEnabled('commerce')) {
            return [];
        }

        // Check the same schema as the admin routes once, only after the
        // dashboard service has approved at least one capability.
        $resolve = static function () use ($pdo, $registry, $context, $admin): self {
            static $reader;
            if ($reader instanceof self) {
                return $reader;
            }
            $config = (new CommerceConfigLoader())->load(
                $context->projectRoot(), $context->languages(), $context->environment()
            );
            $scopes = MigrationScopeCollection::fromTablePrefixes([
                'webadmin' => $admin->tablePrefix(),
                'commerce' => $config->tablePrefix(),
            ]);
            if ($config->databaseConnection() !== $admin->databaseConnection()
                || !(new CommerceHttpSchemaGate())->isAdministrationReady($pdo, $registry, $scopes)) {
                throw new RuntimeException('Commerce dashboard unavailable.');
            }
            return $reader = new self(
                $pdo, CommerceTableNames::fromPdo($pdo, $config->tablePrefix()), $config->defaultLocale()
            );
        };
        return [
            new CallbackDashboardProvider(self::PRODUCTS, static fn (): array => $resolve()->products()),
            new CallbackDashboardProvider(self::INQUIRIES, static fn (): array => $resolve()->inquiries()),
        ];
    }

    public function products(): array
    {
        $products = $this->tables->table('products');
        $labels = [
            'active' => ['Activos', 'Activo', 'blue'],
            'draft' => ['Borradores', 'Borrador', 'muted'],
            'inactive' => ['Inactivos', 'Inactivo', 'amber'],
            'archived' => ['Archivados', 'Archivado', 'slate'],
        ];
        $counts = $this->pdo->query(
            'SELECT editorial_status, COUNT(*) FROM ' . $products . ' GROUP BY editorial_status'
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        $states = [];
        foreach ($labels as $key => [$label, , $tone]) {
            $states[] = ['label' => $label, 'value' => (int) ($counts[$key] ?? 0), 'tone' => $tone];
        }
        $total = (int) array_sum($counts);
        $recent = [];
        if ($total > 0) {
            $query = $this->pdo->prepare(
                'SELECT p.public_id, p.editorial_status, l.title FROM ' . $products . ' p'
                . ' INNER JOIN ' . $this->tables->table('product_localizations') . ' l'
                . ' ON l.product_id = p.id AND l.locale = :locale'
                . ' ORDER BY p.updated_at DESC, p.id DESC LIMIT 4'
            );
            $query->execute(['locale' => $this->locale]);
            foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $recent[] = [
                    'title' => trim((string) $row['title']) === '' ? 'Sin título' : $row['title'],
                    'path' => '/commerce/products/edit?' . http_build_query([
                        'product' => $row['public_id'], 'locale' => $this->locale,
                    ]),
                    'meta' => $labels[$row['editorial_status']][1] ?? 'Producto',
                    'status' => $row['editorial_status'],
                ];
            }
        }
        return [
            'total' => $total, 'unit' => 'productos', 'states' => $states,
            'recent_label' => 'Últimos productos editados', 'recent' => $recent,
        ];
    }

    public function inquiries(): array
    {
        // Never fetch customer details, messages or line items for the overview.
        $count = $this->pdo->query('SELECT COUNT(*) FROM ' . $this->tables->table('inquiries'))->fetchColumn();
        return ['total' => (int) $count, 'unit' => 'solicitudes', 'states' => [], 'recent' => []];
    }
}
