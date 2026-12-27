<?php
declare(strict_types=1);
namespace App\Core\Accounts\Persistence;
use InvalidArgumentException;
use PDO;
final class AccountsTableNames
{
    // All migration identifier suffixes fit within 19 bytes (45 + 19 <= 64).
    public const MAX_PREFIX_LENGTH = 45;
    public const TABLES = ['accounts','credentials','external_links','permissions','action_tokens','sessions','rate_limits'];
    public const OPTIONAL_TABLES = ['roles','role_permissions','account_roles','profiles'];
    public const ACTIVATION_TABLES = ['activation'];
    private string $driver;
    public function __construct(PDO $pdo, private readonly string $prefix = 'ls_accounts_')
    {
        $this->driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (!in_array($this->driver, ['mysql','sqlite'], true)
            || preg_match('/\A[a-z][a-z0-9_]+_\z/', $prefix) !== 1 || strlen($prefix) > self::MAX_PREFIX_LENGTH) {
            throw new InvalidArgumentException('Invalid Accounts database namespace.');
        }
    }
    public function driver(): string { return $this->driver; }
    public function prefix(): string { return $this->prefix; }
    public function table(string $suffix): string
    {
        if (!in_array($suffix, array_merge(self::TABLES,self::OPTIONAL_TABLES,self::ACTIVATION_TABLES), true)) { throw new InvalidArgumentException('Unknown Accounts table.'); }
        return $this->driver === 'mysql' ? '`'.$this->prefix.$suffix.'`' : '"'.$this->prefix.$suffix.'"';
    }
}
