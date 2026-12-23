<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
final class AccountsDownloadFile
{
    public function __construct(public readonly string $storageRoot, public readonly string $relativePath, public readonly string $downloadName, public readonly string $mimeType, public readonly string $permission = 'portal', public readonly bool $inline = false, public readonly ?int $expectedBytes = null, public readonly ?string $expectedSha256 = null) {}
}
