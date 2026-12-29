<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\SchoolDocuments;

use App\Core\Accounts\Configuration\AccountsConfigLoader;
use App\Core\Accounts\Domain\AccountPrincipal;
use App\Core\Accounts\Http\AccountsDownloadFile;
use App\Core\Accounts\Http\AccountsFileLocator;

/** Project-owned accounts-files.php can return this locator or delegate school IDs to it. */
final class FamilySchoolDocuments implements AccountsFileLocator
{
    public function __construct(
        private readonly string $projectRoot,
        #[\SensitiveParameter] private readonly ?array $environment = null
    ) {
    }

    /**
     * Only for a server-rendered, guarded Accounts page with a live session.
     * @return list<array{year:int,level:string,type:string,title:array{eu:string,es:string},bytes:int,open:string,download:string}>
     */
    public static function all(string $projectRoot, AccountPrincipal $principal, #[\SensitiveParameter] ?array $environment = null): array
    {
        $environment ??= $_ENV;
        $store = FamilyDocumentStore::forProject($projectRoot, $environment);
        if (!$store || !$principal->hasPermission($store->permission)) {
            return [];
        }
        $prefix = (new AccountsConfigLoader())->load($projectRoot, $environment)->backendPath() . '/file?id=school-';
        $list = [];
        foreach ($store->records() as $row) {
            if (!$store->visibleTo($principal, $row)) continue;
            $url = $prefix . $row['year'] . '-' . $row['id'] . '-' . $row['version'] . '-';
            $list[] = [
                'year' => $row['year'], 'level' => $row['level'], 'type' => $row['type'],
                'title' => $row['title'], 'bytes' => $row['bytes'], 'open' => $url . 'open', 'download' => $url . 'download',
            ];
        }
        return $list;
    }

    public function locate(AccountPrincipal $principal, string $id): ?AccountsDownloadFile
    {
        $store = FamilyDocumentStore::forProject($this->projectRoot, $this->environment ?? $_ENV);
        if (!$store || !$principal->hasPermission($store->permission)) {
            return null;
        }
        $row = $store->resolve($id);
        if (!$row || !$store->visibleTo($principal, $row)) {
            return null;
        }
        $filename = strtoupper($row['level']) . '-' . $row['year'] . ($store->levels ? '-' . ($row['year'] + 1) : '')
            . ($row['type'] === 'document' ? '-' . substr($row['id'], 0, 8) : '') . '.pdf';
        return new AccountsDownloadFile(
            $row['root'], 'files/' . $row['version'] . '.pdf', $filename, 'application/pdf',
            $store->permission, $row['inline'], $row['bytes'], $row['sha256']
        );
    }

    public function __debugInfo(): array
    {
        return ['configuration' => '[redacted]'];
    }
}
