<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use App\Core\Accounts\Domain\AccountPrincipal;
interface AccountsFileLocator
{
    /** Only return project-approved files for this principal; paths never come from request input. */
    public function locate(AccountPrincipal $principal, string $id): ?AccountsDownloadFile;
}
