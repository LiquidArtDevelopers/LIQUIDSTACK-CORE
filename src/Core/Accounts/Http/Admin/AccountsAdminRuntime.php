<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use App\Core\Accounts\AccountsRoleService;
use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
final class AccountsAdminRuntime
{
    public function __construct(public readonly WebAdminConfig $webadmin, public readonly AccountsConfig $accounts, public readonly AccountsRoleService $roles, public readonly AccountsAdminAccess $access, public readonly AccountsAccessCatalog $catalog) {}
    public function basePath(): string { return $this->webadmin->basePath() . '/accounts'; }
}
