<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Documents;

use App\Core\Accounts\AccountsCategories;
use App\Core\Accounts\Configuration\AccountsConfigLoader;
use App\Core\Accounts\Domain\AccountPrincipal;
use App\Core\Accounts\Http\Admin\AccountsAccessCatalogLoader;
use App\Core\Accounts\Persistence\AccountsProfileRepository;
use App\Core\Accounts\Persistence\AccountsRoleRepository;
use App\Core\Database\ConfiguredPdoConnectionFactoryResolver;
use App\Core\Modules\ConfiguredModuleDatabaseConnectionResolver;
use App\Core\Modules\ModuleRegistry;
use App\Core\WebAdmin\Http\WebAdminUi as Ui;
use InvalidArgumentException;
use RuntimeException;

/**
 * The portal permission (and optional role) is always necessary. A targeted
 * publication also pins current memberships. No names, email addresses or
 * membership secrets are stored with the PDF or emitted in its public links.
 */
final class DocumentAudience
{
    private ?AccountsCategories $categories = null;
    private AccountsRoleRepository $roles;
    private bool $activation;
    private bool $acceptance;
    private array $memberships = [];

    public function __construct(
        private readonly string $root,
        #[\SensitiveParameter] private readonly array $environment,
        private readonly string $permission,
        private readonly ?string $role = null,
    ) {}

    private function categories(): AccountsCategories
    {
        if ($this->categories) return $this->categories;
        $config = (new AccountsConfigLoader())->load($this->root, $this->environment);
        $registry = ModuleRegistry::forProject($this->root);
        $connection = (new ConfiguredModuleDatabaseConnectionResolver())->resolve($registry, $this->root);
        if (!$registry->isEnabled('accounts') || $config->databaseConnection() !== $connection) {
            throw new RuntimeException('documents.accounts_unavailable');
        }
        $pdo = (new ConfiguredPdoConnectionFactoryResolver())->resolve($connection, $this->environment)->connect();
        $this->roles = new AccountsRoleRepository($pdo, $config->tablePrefix());
        $this->activation = $config->tracksActivation();
        $this->acceptance = $config->acceptanceVersion() !== null;
        if ($this->activation) $this->roles->requireActivationSchema();
        return $this->categories = new AccountsCategories(
            new AccountsProfileRepository($pdo, $config->tablePrefix(), $this->roles),
            (new AccountsAccessCatalogLoader())->load($this->root)->categories()
        );
    }

    /** @return array<string,string> */
    public function labels(): array
    {
        return $this->categories()->directory([])['labels'];
    }

    /** Only the union of active, eligible memberships at publication time. */
    public function snapshot(array $keys): array
    {
        if (!$keys || !array_is_list($keys) || count($keys) > AccountsCategories::LIMIT
            || count(array_filter($keys, AccountsCategories::validKey(...))) !== count($keys)
            || count(array_unique($keys)) !== count($keys) || array_diff($keys, array_keys($this->labels()))) {
            throw new InvalidArgumentException(Ui::text('Elige al menos una categoría válida.', 'Hautatu baliozko kategoria bat gutxienez.'));
        }
        $grants = [];
        $recipients = [];
        foreach ($keys as $key) {
            $found = false;
            $page = 1;
            do {
                $rows = $this->roles->listAccounts('', 'active', $page, 100, $key);
                foreach ($rows->items() as $row) {
                    if ($row['status'] !== 'active' || ($this->activation && $row['password_set_at'] === null)
                        || ($this->acceptance && ($row['accepted_at'] === null || ($row['accepted_version'] ?? '') === ''))) continue;
                    $state = $this->roles->accountRoles($row['id']);
                    if (!in_array($this->permission, $state->effectivePermissions(), true)
                        || ($this->role && !in_array($this->role, $state->roles(), true))) continue;
                    $membership = $this->categories()->memberships($row['id'])[$key] ?? null;
                    if (!$membership) continue;
                    $grants[self::grant($row['id'], $key, $membership)] = true;
                    $recipients[$row['id']] = true;
                    $found = true;
                    if (count($grants) > 20000) throw new InvalidArgumentException(Ui::text('La selección es demasiado amplia.', 'Hautaketa handiegia da.'));
                }
            } while ($page++ * 100 < $rows->total());
            if (!$found) throw new InvalidArgumentException(Ui::text(
                'Hay una categoría sin cuentas activas con acceso. Revisa la selección o asigna la categoría en Usuarios web.',
                'Kategoria batean ez dago sarbidea duen kontu aktiborik. Berrikusi hautaketa edo esleitu kategoria webguneko erabiltzaileei.'
            ));
        }
        return ['categories' => $keys, 'grants' => $grants, 'count' => count($recipients)];
    }

    private static function grant(string $id, string $key, string $membership): string
    {
        return hash('sha256', $id . ':' . $key . ':' . $membership);
    }

    public function permits(AccountPrincipal $user, array $audience): bool
    {
        if (!$user->hasPermission($this->permission) || ($this->role && !$user->hasRole($this->role))) return false;
        $entries = $this->memberships[$user->id()] ??= $this->categories()->memberships($user->id());
        foreach ($audience['categories'] as $key) {
            if (isset($entries[$key]) && ($audience['grants'][self::grant($user->id(), $key, $entries[$key])] ?? null) === true) return true;
        }
        return false;
    }
}
