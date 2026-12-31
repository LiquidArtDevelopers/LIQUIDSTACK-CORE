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
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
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
    private ?string $acceptance;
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
        $this->acceptance = $config->acceptanceVersion();
        if ($this->activation) $this->roles->requireActivationSchema();
        $settings = null;
        if ($registry->isEnabled('webadmin')) {
            $admin = (new WebAdminConfigLoader())->load($this->root, $this->environment);
            if ($admin->databaseConnection() !== $connection) throw new RuntimeException('documents.accounts_unavailable');
            $settings = WebAdminTableNames::fromPdo($pdo, $admin->tablePrefix());
        }
        return $this->categories = new AccountsCategories(
            new AccountsProfileRepository($pdo, $config->tablePrefix(), $this->roles, $settings),
            (new AccountsAccessCatalogLoader())->load($this->root)->categories()
        );
    }

    /** @return array<string,string> */
    public function currentCategories(AccountPrincipal $account): array
    {
        if (!$account->hasPermission($this->permission) || ($this->role && !$account->hasRole($this->role))) return [];
        return array_keys($this->categories()->memberships($account->id()));
    }

    public function labels(): array
    {
        return $this->categories()->directory([])['labels'];
    }

    /** The caller must be an authorized Accounts manager. Never expose membership tokens. */
    public function people(array $denied = []): array
    {
        $categories = $this->categories();
        $this->memberships = [];
        $page = 1;
        $result = [];
        do {
            $rows = $this->roles->listAccounts('', 'active', $page, 100);
            foreach ($rows->items() as $row) {
                if ($row['status'] !== 'active' || ($this->activation && $row['password_set_at'] === null)
                    || ($this->acceptance && ($row['accepted_at'] === null || ($row['accepted_version'] ?? null) !== $this->acceptance))) continue;
                $id = $row['id'];
                if (isset($denied[self::person($id)])) continue;
                $state = $this->roles->accountRoles($id);
                if (!in_array($this->permission, $state->effectivePermissions(), true)
                    || ($this->role && !in_array($this->role, $state->roles(), true))) continue;
                $this->memberships[$id] = $categories->memberships($id);
                $result[$id] = ['name' => ($row['admin_alias'] ?? '') ?: ($row['display_name'] ?: $row['email']),
                    'categories' => array_keys($this->memberships[$id])];
            }
        } while ($page++ * 100 < $rows->total());
        return $result;
    }

    public static function person(string $id): string { return hash('sha256', 'document:account:' . $id); }

    /** Pin the eligible set, including membership instances. Direct grants are independent. */
    public function snapshot(array $keys, array $direct = [], string $match = 'any', ?string $reviewed = null, array $denied = []): array
    {
        if ((!$keys && !$direct) || !array_is_list($keys) || count($keys) > AccountsCategories::LIMIT
            || count(array_filter($keys, AccountsCategories::validKey(...))) !== count($keys)
            || count(array_unique($keys)) !== count($keys) || !in_array($match, ['any','all'], true)
            || !array_is_list($direct) || count($direct) > 400 || count(array_filter($direct, 'is_string')) !== count($direct)
            || ($keys && array_diff($keys, array_keys($this->labels())))) {
            throw new InvalidArgumentException(Ui::text('Revisa las cuentas y categorías elegidas.', 'Berrikusi hautatutako kontuak eta kategoriak.'));
        }
        $people = $this->people($denied);
        if (array_diff($direct, array_keys($people))) throw self::changed();
        $grants = $individual = $recipients = $available = [];
        foreach ($this->memberships as $id => $entries) {
            if (!isset($people[$id])) continue;
            $matched = array_intersect($keys, array_keys($entries));
            foreach ($matched as $key) $available[$key] = true;
            if ($matched && ($match === 'any' || count($matched) === count($keys))) {
                foreach ($matched as $key) $grants[self::grant($id, $key, $entries[$key])] = true;
                $recipients[$id] = true;
            }
            if (in_array($id, $direct, true)) {
                $individual[self::person($id)] = true;
                $recipients[$id] = true;
            }
        }
        if (!$recipients || array_diff($keys, array_keys($available)) || count($grants) + count($individual) > 18000) throw self::changed();
        self::checkReview($reviewed, array_keys($recipients));
        $data = ['categories' => $keys, 'grants' => $grants, 'count' => count($recipients)];
        if ($individual) $data['individual'] = $individual;
        if ($match === 'all') $data['match'] = 'all';
        return $data;
    }

    private static function changed(): InvalidArgumentException
    {
        return new InvalidArgumentException(Ui::text('Revisa los destinatarios. Alguna cuenta o categoría ya no está disponible o la selección no tiene cuentas con acceso.',
            'Berrikusi hartzaileak. Kontu edo kategoria bat ez dago erabilgarri edo hautaketan ez dago sarbidea duen konturik.'));
    }

    public static function checkReview(?string $reviewed, array $ids): void
    {
        if ($reviewed === null) return; // Compatible with old clients.
        sort($ids, SORT_STRING);
        if ($reviewed !== implode(',', $ids)) throw self::changed();
    }

    /** An explicit revocation wins over all direct and category grants, including future membership. */
    public function reasons(string $id, array $row, bool $refresh = false): array
    {
        if (isset($row['denied'][self::person($id)])) return [];
        if (!isset($row['audience'])) return ['general'];
        $audience = $row['audience'];
        if ($refresh) unset($this->memberships[$id]);
        $entries = $this->memberships[$id] ??= $this->categories()->memberships($id);
        $matches = [];
        foreach ($audience['categories'] as $key) {
            if (isset($entries[$key]) && ($audience['grants'][self::grant($id, $key, $entries[$key])] ?? null) === true) $matches[] = $key;
        }
        if (($audience['match'] ?? 'any') === 'all' && count($matches) !== count($audience['categories'])) $matches = [];
        if (isset($audience['individual'][self::person($id)])) $matches[] = 'individual';
        return $matches;
    }

    private static function grant(string $id, string $key, string $membership): string
    {
        return hash('sha256', $id . ':' . $key . ':' . $membership);
    }

    public function permits(AccountPrincipal $user, array $audience): bool
    {
        if (!$user->hasPermission($this->permission) || ($this->role && !$user->hasRole($this->role))) return false;
        return (bool) $this->reasons($user->id(), ['audience' => $audience], true);
    }
}
