<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use App\Core\Accounts\AccountsCategories;
use App\Core\Accounts\AccountsRoleService;
use App\Core\Accounts\Configuration\AccountsConfig;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use Closure;
final class AccountsAdminRuntime
{
    /** @param null|Closure():\App\Core\Accounts\AccountsService $invitationService */
    public function __construct(public readonly WebAdminConfig $webadmin, public readonly AccountsConfig $accounts, public readonly AccountsRoleService $roles, public readonly AccountsAdminAccess $access, public readonly AccountsAccessCatalog $catalog, public readonly ?Closure $invitationService = null, public readonly ?AccountsCategories $categories = null, public readonly ?\App\Core\Communications\MailActivity $activity = null) {}
    /** @return list<string> */
    public function invitationLocales(): array
    {
        return $this->invitationService && $this->catalog->invitationPermissions() ? $this->accounts->locales() : [];
    }
    public function tracksActivation(): bool { return $this->accounts->tracksActivation(); }
    public function basePath(): string { return $this->webadmin->basePath() . '/accounts'; }
}
