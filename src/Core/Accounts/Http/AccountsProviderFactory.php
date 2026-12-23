<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
interface AccountsProviderFactory
{
    public function create(AccountsProviderContext $context): AccountsProviderSet;
}
