<?php
declare(strict_types=1);

namespace App\Core\SchoolPress;

use PDO;

/** Un lápiz por borrador. Todas las escrituras corren dentro de BEGIN IMMEDIATE de Classroom. */
final class LayoutTurns
{
    private const SECONDS = 30;

    public function __construct(private readonly PDO $db) {}

    private function current(int $issue): ?array
    {
        $read = $this->db->prepare('SELECT * FROM layout_turns WHERE issue=? AND expires>?');
        $read->execute([$issue,time()]);
        return $read->fetch() ?: null;
    }

    private static function owner(array $post, string $csrf, string $actor): string
    {
        $tab = $post['tab'] ?? null;
        if (!is_string($tab) || !preg_match('/\A[a-f0-9]{32}\z/', $tab)) throw new RequestError('invalid');
        return hash('sha256', $actor . ':' . $csrf . ':' . $tab);
    }

    public function forget(string $actor): void
    {
        $this->db->prepare('DELETE FROM layout_turns WHERE actor=?')->execute([$actor]);
    }

    public function clear(int $issue): void
    {
        $this->db->prepare('DELETE FROM layout_turns WHERE issue=?')->execute([$issue]);
    }

    public function ensure(array $post, string $csrf, string $actor): void
    {
        $issue = $post['issueId'] ?? 1;
        if (!is_int($issue)) throw new RequestError('invalid');
        $row = $this->current($issue);
        // Las escrituras puntuales del importador y del editor anterior siguen comprobando la
        // versión y solo pueden operar cuando no hay un turno reservado.
        if (!$row && !array_key_exists('tab', $post)) return;
        if (!$row || !isset($post['tab']) || $row['owner'] !== self::owner($post,$csrf,$actor)) {
            throw new RequestError('turn',409);
        }
        $this->db->prepare('UPDATE layout_turns SET expires=? WHERE issue=?')->execute([time()+self::SECONDS,$issue]);
    }

    public function change(array $post, string $csrf, string $actor): array
    {
        $id = $post['issueId'] ?? null;
        $mode = $post['mode'] ?? null;
        if (!is_int($id) || $id<1 || !in_array($mode, ['take','renew','release'],true)) throw new RequestError('invalid');
        $owner = self::owner($post,$csrf,$actor);
        $status = $this->db->prepare('SELECT status FROM issue WHERE id=?');
        $status->execute([$id]);
        $phase = $status->fetchColumn();
        if (!$phase) throw new RequestError('invalid');
        $row = $this->current($id);
        $mine = $row && $row['owner'] === $owner;
        if ($mode==='release' && $mine) {
            $this->clear($id);
        } elseif ($phase==='draft' && $mode!=='release' && ($mine || (!$row && $mode==='take'))) {
            $q = $this->db->prepare('INSERT OR REPLACE INTO layout_turns(issue,actor,owner,ticket,expires) VALUES(?,?,?,?,?)');
            $q->execute([$id,$actor,$owner,$row['ticket'] ?? bin2hex(random_bytes(8)),time()+self::SECONDS]);
        }
        $result = $this->current($id);
        return self::describe($result) + ['mine'=>$result && $result['owner']===$owner];
    }

    private static function describe(?array $row): array
    {
        return ['actor'=>$row['actor'] ?? null, 'ticket'=>$row['ticket'] ?? null];
    }

    public function watch(int $issue): array
    {
        return self::describe($this->current($issue));
    }

    public function approvedStamp(): string
    {
        $ids = $this->db->query("SELECT id,version FROM stories WHERE status='approved' ORDER BY rowid")->fetchAll();
        $albums = $this->db->query('SELECT photos_revision FROM settings WHERE id=1')->fetchColumn();
        $books = $this->db->query("SELECT id,version FROM books WHERE chapter_ids<>'[]' ORDER BY id")->fetchAll();
        return hash('sha256',json_encode([$ids, $albums, $books], JSON_THROW_ON_ERROR));
    }
}
