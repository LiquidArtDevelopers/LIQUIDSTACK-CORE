<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http\Admin;
use App\Core\Http\{Request,Response};
use App\Core\WebAdmin\Http\WebAdminShellContext;
interface AccountsAdminAccess
{
    public const MANAGE = 'webadmin.users.capabilities.manage';
    public const SUSPEND = 'webadmin.users.suspend';
    public function resolve(Request $request): AccountsAdminActor|Response;
    public function can(AccountsAdminActor $actor, string $capability): bool;
    /** Revalidate the operator, CSRF and capabilities inside the Accounts mutation's transaction. */
    public function authorizeMutation(AccountsAdminActor $actor, array $capabilities): void;
    public function shell(AccountsAdminActor $actor, string $activePath): WebAdminShellContext;
}
