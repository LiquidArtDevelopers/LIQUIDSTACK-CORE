<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\Accounts\Http\Admin\{AccountsAdminAccess,AccountsAdminActor};
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use PDO;
use Throwable;

/** Read-only projection. Neither credential values nor message bodies are queried. */
final class MailActivity
{
    public function __construct(private readonly PDO $db, private readonly WebAdminTableNames $tables) {}

    public function managesSender(AccountsAdminActor $actor): bool
    {
        if (!$actor->publicId) return false;
        $users = $this->tables->table('users');
        $assignments = $this->tables->table('user_roles');
        $roles = $this->tables->table('roles');
        $stmt = $this->db->prepare("SELECT 1 FROM $users u JOIN $assignments a ON a.user_id=u.id
            JOIN $roles r ON r.id=a.role_id WHERE u.public_id=? AND u.status='active'
            AND r.code IN ('system_superadmin','site_admin') AND r.is_protected=1 LIMIT 1");
        $stmt->execute([$actor->publicId]);
        return (bool) $stmt->fetchColumn();
    }

    public function recent(): array
    {
        $tokens = $this->tables->table('action_tokens');
        $outbox = $this->tables->table('outbox');
        $users = $this->tables->table('users');
        $rows = $this->db->query(
            "SELECT o.kind, o.status, o.created_at, u.email_canonical
             FROM $outbox o JOIN $users u ON u.id = o.user_id
             ORDER BY o.id DESC LIMIT 100"
        )->fetchAll(PDO::FETCH_ASSOC);
        // Password resets usually go directly to the transport. A revoked, unsent
        // token alone does not establish a delivery failure.
        $direct = $this->db->query(
            "SELECT t.purpose AS kind, 'sent' AS status, t.created_at, u.email_canonical
             FROM $tokens t JOIN $users u ON u.id=t.user_id
             WHERE t.delivered_at IS NOT NULL AND t.purpose IN ('invite','password_reset')
               AND NOT EXISTS (SELECT 1 FROM $outbox o WHERE o.action_token_id=t.id)
             ORDER BY t.id DESC LIMIT 100"
        )->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach ([...$rows, ...$direct] as $row) {
            $items[] = [
                'kind' => $row['kind'] === 'invite' ? 'invitation' : 'recovery',
                'status' => $row['status'] === 'processing' ? 'pending' : $row['status'],
                'createdAt' => (new \DateTimeImmutable($row['created_at'], new \DateTimeZone('UTC')))->format(DATE_ATOM),
                'email' => $row['email_canonical'],
            ];
        }
        return $items;
    }

    /** Hold WebAdmin's mutation gate during the single idempotent enqueue. No SMTP here. */
    public function confirm(AccountsAdminAccess $access, AccountsAdminActor $actor, callable $enqueue): int
    {
        $this->db->beginTransaction();
        try {
            $access->authorizeMutation($actor, [AccountsAdminAccess::MANAGE]);
            $id = $enqueue();
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
