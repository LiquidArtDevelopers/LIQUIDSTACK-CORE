<?php

declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Communications;

use App\Core\Accounts\Configuration\AccountsConfigLoader;
use App\Core\Accounts\Persistence\AccountsTableNames;
use PDO;

/** Resolve the current account in this installation, including its configured table prefix. */
final class Recipients
{
    private readonly string $accounts;

    public function __construct(private readonly PDO $db, string $prefix)
    {
        $this->accounts = (new AccountsTableNames($db, $prefix))->table('accounts');
    }

    public static function fromProject(PDO $db, string $root, #[\SensitiveParameter] array $env): self
    {
        return new self($db, (new AccountsConfigLoader())->load($root, $env)->tablePrefix());
    }

    /** The caller must not silently retarget an already approved campaign to a new address. */
    public function active(int $id, ?string $email = null): bool
    {
        $query = $this->db->prepare("SELECT a.email_canonical FROM sc_users u
            JOIN {$this->accounts} a ON a.id=u.account_id WHERE u.id=? AND a.status='active'");
        $query->execute([$id]);
        $current = $query->fetchColumn();
        return is_string($current) && ($email === null || $current === $email);
    }

    /** Fetch only contact fields, in one query even when many reservations change at once. */
    public function directory(): array
    {
        return $this->db->query("SELECT u.id,u.name,u.phone,a.email_canonical AS email
            FROM sc_users u JOIN {$this->accounts} a ON a.id=u.account_id
            WHERE a.status='active' ORDER BY u.id")->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Filter before inbox pagination and unread aggregation. No user-controlled identifiers. */
    public function activeIds(): string
    {
        return "SELECT u.id FROM sc_users u JOIN {$this->accounts} a ON a.id=u.account_id WHERE a.status='active'";
    }
}
