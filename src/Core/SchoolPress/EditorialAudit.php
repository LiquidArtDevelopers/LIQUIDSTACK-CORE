<?php
declare(strict_types=1);

namespace App\Core\SchoolPress;

use PDO;

/** Cada decisión queda registrada en la misma transacción que el trabajo o la edición. */
final class EditorialAudit
{
    public function __construct(private readonly PDO $db) {}

    public function install(): void
    {
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS editorial_audit (
                id INTEGER PRIMARY KEY, at TEXT NOT NULL, actor_id TEXT NOT NULL, actor_name TEXT NOT NULL,
                action TEXT NOT NULL, story_id TEXT, issue_id INTEGER, number INTEGER,
                title TEXT NOT NULL, version INTEGER NOT NULL, approved INTEGER, note TEXT NOT NULL
            );
            CREATE INDEX IF NOT EXISTS editorial_audit_issue ON editorial_audit(issue_id,id);
            SQL);
    }

    public function record(array $post, ?int $issueId, ?array $teacher, string $actor): void
    {
        $type = $post['action'];
        if (!in_array($type, ['review','submitIssue','returnIssue','publishIssue','withdrawIssue'], true)) return;
        $story = $type === 'review';
        $id = $story ? $post['id'] : $issueId;
        $stmt = $this->db->prepare($story
            ? 'SELECT title,version,note FROM stories WHERE id=?'
            : 'SELECT title,version,number FROM issue WHERE id=?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        $note = $story ? $row['note'] : ($type === 'returnIssue' ? ($post['note'] ?? '') : '');
        if (!is_string($note) || str_contains($note, "\0") || mb_strlen($note, 'UTF-8') > 1000) {
            throw new RequestError('invalid');
        }
        $this->db->prepare('INSERT INTO editorial_audit
            (at,actor_id,actor_name,action,story_id,issue_id,number,title,version,approved,note)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)')->execute([
                gmdate('c'), $teacher['userId'] ?? $actor, $teacher['name'] ?? $actor,
                $type, $story ? $id : null, $story ? null : $id, $row['number'] ?? null,
                $row['title'], $row['version'], $story ? (int) $post['approve'] : null, trim($note),
            ]);
    }

    public function recent(): array
    {
        $rows = $this->db->query('SELECT at, actor_name AS "by", action AS type, number, title, version, approved, note
            FROM editorial_audit ORDER BY id DESC LIMIT 100')->fetchAll();
        foreach ($rows as &$row) {
            if ($row['approved'] !== null) $row['approved'] = (bool) $row['approved'];
        }
        return $rows;
    }

    /** El borrado también reserva el identificador frente a reintentos de guardado o importación. */
    public function storyChange(string $action, array $story, array $teacher): void
    {
        $this->db->prepare("INSERT INTO editorial_audit
            (at,actor_id,actor_name,action,story_id,title,version,note)
            VALUES (?,?,?,?,?,?,?,?)")->execute([
                gmdate('c'), $teacher['userId'] ?? 'teacher', $teacher['name'] ?? 'teacher',
                $action, $story['id'], $story['title'], $story['version'], $story['note'] ?? '',
            ]);
    }

    public function wasDeleted(string $id): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM editorial_audit WHERE action='deleteStory' AND story_id=? LIMIT 1");
        $stmt->execute([$id]);
        return (bool) $stmt->fetchColumn();
    }

    /** Alumnado con permiso para maquetar. Solo la indicación de la última devolución. */
    public function note(int $issueId): string
    {
        $q = $this->db->prepare('SELECT note FROM editorial_audit WHERE issue_id=? ORDER BY id DESC LIMIT 1');
        $q->execute([$issueId]);
        return (string) $q->fetchColumn();
    }
}
