<?php
declare(strict_types=1);
namespace App\Core\Accounts\Configuration;

final class AccountsConfigException extends \RuntimeException
{
    public function __construct(private readonly string $issueCode, private readonly ?string $configKey = null)
    {
        parent::__construct($issueCode . ($configKey === null ? '' : ' (' . $configKey . ')'));
    }
    public function issueCode(): string { return $this->issueCode; }
    public function configKey(): ?string { return $this->configKey; }
}
