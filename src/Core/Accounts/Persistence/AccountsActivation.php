<?php
declare(strict_types=1);
namespace App\Core\Accounts\Persistence;

use App\Core\Accounts\AccountsSchemaInspector;
use App\Core\Accounts\Domain\AccountsStorageException;
use PDO;

/** @internal Write only under the caller's account lock and inside its transaction. */
final class AccountsActivation
{
    private bool $ready = false;
    public function __construct(private readonly PDO $pdo, private readonly AccountsTableNames $tables) {}

    /** A 0002 installation can still display the list. A damaged 0003 must fail closed. */
    public function available(): bool
    {
        if ($this->ready) return true;
        $sql = $this->tables->driver() === 'sqlite'
            ? 'SELECT COUNT(*) FROM (SELECT name FROM sqlite_master UNION ALL SELECT name FROM sqlite_temp_master) WHERE name=?'
            : 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$this->tables->prefix().'activation']);
        if ((int) $stmt->fetchColumn() === 0) return false;
        $this->requireSchema();
        return true;
    }

    public function requireSchema(): void
    {
        if ($this->ready) return;
        if (!(new AccountsSchemaInspector())->isActivationReady($this->pdo, $this->tables->prefix())) {
            throw new AccountsStorageException();
        }
        $this->ready = true;
    }

    private function ensureRow(string $id): string
    {
        $this->requireSchema();
        $table = $this->tables->table('activation');
        $conflict = $this->tables->driver() === 'mysql'
            ? ' ON DUPLICATE KEY UPDATE account_id=account_id'
            : ' ON CONFLICT(account_id) DO NOTHING';
        $this->pdo->prepare("INSERT INTO $table (account_id,admin_alias) VALUES (?,'')".$conflict)->execute([$id]);
        return $table;
    }

    public function setAlias(string $id, string $alias): void
    {
        $table = $this->ensureRow($id);
        $this->pdo->prepare("UPDATE $table SET admin_alias=? WHERE account_id=?")->execute([$alias, $id]);
    }

    public function recordAcceptance(string $id, int $now, string $version): void
    {
        $table = $this->ensureRow($id);
        $stmt = $this->pdo->prepare("UPDATE $table SET accepted_at=?,accepted_version=? WHERE account_id=? AND accepted_at IS NULL");
        $stmt->execute([$now, $version, $id]);
        if ($stmt->rowCount() !== 1) throw new AccountsStorageException();
    }

    public function recordLogin(string $id, int $now): void
    {
        $table = $this->ensureRow($id);
        $this->pdo->prepare("UPDATE $table SET last_login_at=? WHERE account_id=? AND (last_login_at IS NULL OR last_login_at<?)")
            ->execute([$now, $id, $now]);
    }
}
