<?php

declare(strict_types=1);

namespace App\Core\Communications;

use DomainException;
use PDO;
use SensitiveParameter;

/** Private workspace bound to the same database and transactions as the outbox. */
final class CommunicationStore
{
    public function __construct(private readonly PDO $db)
    {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS comm_entries (
              type TEXT NOT NULL, owner TEXT NOT NULL, id TEXT NOT NULL, revision INTEGER NOT NULL,
              edited_by TEXT NOT NULL, updated TEXT NOT NULL, payload TEXT,
              PRIMARY KEY(type, owner, id)
            );
            CREATE TABLE IF NOT EXISTS comm_uploads (
              id TEXT PRIMARY KEY, actor TEXT NOT NULL, created INTEGER NOT NULL,
              name TEXT NOT NULL, kind TEXT NOT NULL, mime TEXT NOT NULL, width INTEGER NOT NULL,
              size INTEGER NOT NULL, checksum TEXT NOT NULL, content BLOB NOT NULL
            );
            CREATE TABLE IF NOT EXISTS comm_links (
              type TEXT NOT NULL, entry TEXT NOT NULL, file TEXT NOT NULL REFERENCES comm_uploads(id),
              PRIMARY KEY(type, entry, file)
            );
            CREATE INDEX IF NOT EXISTS comm_linked ON comm_links(file, type);
            SQL);
    }

    private function write(callable $change): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $change();
            $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private function get(string $sql, array $params): array
    {
        $query = $this->db->prepare($sql);
        $query->execute($params);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Drafts belong to one administrator. Published posts and signatures are shared. */
    public function find(string $type, string $actor, string $id): ?array
    {
        $data = $this->get('SELECT payload FROM comm_entries WHERE type=? AND owner=? AND id=?',
            [$type, $type === 'draft' ? $actor : '', $id]);
        return isset($data[0]['payload']) ? json_decode($data[0]['payload'], true, 16, JSON_THROW_ON_ERROR) : null;
    }

    public function entries(string $type, string $actor = ''): array
    {
        $rows = $this->get('SELECT payload FROM comm_entries WHERE type=? AND owner=? AND payload IS NOT NULL ORDER BY updated DESC, rowid DESC',
            [$type, $type === 'draft' ? $actor : '']);
        return array_map(static fn(array $row): array => json_decode($row['payload'], true, 16, JSON_THROW_ON_ERROR), $rows);
    }

    /** Deletions keep a revision tombstone against stale tabs, but discard all editable content. */
    public function save(string $type, string $actor, #[SensitiveParameter] array $entry, array $fileIds, bool $delete = false): array
    {
        return $this->write(function () use ($type, $actor, $entry, $fileIds, $delete): array {
            $owner = $type === 'draft' ? $actor : '';
            $id = $entry['id'];
            $current = $this->get('SELECT revision, payload IS NULL AS removed FROM comm_entries WHERE type=? AND owner=? AND id=?',
                [$type, $owner, $id])[0] ?? null;
            if (($current['revision'] ?? 0) !== $entry['revision'] - 1 || ($current['removed'] ?? false) || ($delete && !$current)) {
                throw new DomainException('El contenido ha cambiado. Recarga antes de continuar.', 409);
            }
            if (!$current && $type === 'draft' && count($this->entries('draft', $actor)) >= 20) {
                throw new DomainException('Hay 20 borradores. Elimina uno antes de guardar otro.', 409);
            }
            if (!$delete) $this->verifyFiles($actor,$fileIds);
            $entry['updated'] = gmdate(DATE_ATOM);
            $payload = $delete ? null : json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->db->prepare('INSERT OR REPLACE INTO comm_entries(type,owner,id,revision,edited_by,updated,payload) VALUES(?,?,?,?,?,?,?)')
                ->execute([$type, $owner, $id, $entry['revision'], $actor, $entry['updated'], $payload]);
            $this->link($type, $owner . '/' . $id, $delete ? [] : $fileIds);
            return $entry;
        });
    }

    /** Only called inside save or the enqueue transaction. Each campaign retains its original files. */
    public function link(string $type, string $entry, array $ids): void
    {
        $this->db->prepare('DELETE FROM comm_links WHERE type=? AND entry=?')->execute([$type,$entry]);
        $insert = $this->db->prepare('INSERT INTO comm_links(type,entry,file) VALUES(?,?,?)');
        foreach (array_unique($ids) as $id) $insert->execute([$type,$entry,$id]);
    }

    public function upload(string $actor, #[SensitiveParameter] array $file): array
    {
        $bytes = MailFiles::decode($file);
        $id = bin2hex(random_bytes(16));
        return $this->write(function () use ($id, $actor, $file, $bytes): array {
            $unused = 'NOT EXISTS(SELECT 1 FROM comm_links WHERE file=comm_uploads.id)';
            $this->db->prepare("DELETE FROM comm_uploads WHERE created<? AND $unused")->execute([time()-86400]);
            $used = $this->get("SELECT count(*) n, sum(size) bytes FROM comm_uploads WHERE actor=? AND $unused", [$actor])[0];
            if ($used['n'] >= 64 || $used['bytes'] + $file['size'] > 64*1024*1024) {
                throw new DomainException('Has alcanzado el límite temporal de archivos sin utilizar.');
            }
            $query = $this->db->prepare('INSERT INTO comm_uploads(id,actor,created,name,kind,mime,width,size,checksum,content)
                VALUES(?,?,?,?,?,?,?,?,?,?)');
            $width = $file['kind'] === 'image' ? (int)getimagesizefromstring($bytes)[0] : 0;
            foreach ([$id,$actor,time(),$file['name'],$file['kind'],$file['mime'],$width,$file['size'],hash('sha256',$bytes)] as $i=>$value) {
                $query->bindValue($i+1, $value);
            }
            $query->bindValue(10, $bytes, PDO::PARAM_LOB);
            $query->execute();
            return ['id'=>$id,'width'=>$width] + array_diff_key($file, ['data'=>true]);
        });
    }

    private const ACCESS = "(actor=? OR EXISTS(SELECT 1 FROM comm_links WHERE file=comm_uploads.id AND type IN ('post','signature','campaign')))";
    public function catalog(string $actor): array
    {
        return array_column($this->get('SELECT id,name,kind,mime,width,size,checksum FROM comm_uploads WHERE '.self::ACCESS, [$actor]), null, 'id');
    }

    public function verifyFiles(string $actor, array $ids): void
    {
        foreach (array_unique($ids) as $id) {
            if (!$this->file($actor,$id)) throw new DomainException('Un archivo ha dejado de estar disponible. Vuelve a seleccionarlo.');
        }
    }

    public function file(string $actor, string $id): ?array
    {
        return $this->load($id, ' AND '.self::ACCESS, [$actor]);
    }

    private function load(string $id, string $clause, array $params): ?array
    {
        $row = $this->get('SELECT id,name,kind,mime,width,size,checksum,content FROM comm_uploads WHERE id=?'.$clause, [$id,...$params])[0] ?? null;
        if (!$row || !hash_equals($row['checksum'], hash('sha256', $row['content']))) return null;
        $row['bytes'] = $row['content'];
        unset($row['content']);
        return $row;
    }

    /** Only for already authorized private-area accounts. Categories are resolved afresh by the caller. */
    public function visible(array $categoryIds, string $locale): array
    {
        $items = [];
        foreach ($this->entries('post') as $entry) {
            if ($entry['audience'] !== '' && !in_array($entry['audience'], $categoryIds, true)) continue;
            $lang = $locale === 'es' ? 'es' : 'eu';
            if ($entry[$lang][0] === '') $lang = $lang === 'es' ? 'eu' : 'es';
            [$title,$body] = $entry[$lang];
            $cover = $entry['cover'] !== '' ? substr($entry['cover'], -32) : '';
            $html = $entry['kind'] === 'avisos'
                ? nl2br(htmlspecialchars($body, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'), false)
                : preg_replace('/<img data-id="([a-f0-9]{32})"/', '<img src="cid:$1"', $body);
            $items[] = compact('lang','title','html','cover') + ['alt'=>$entry['alt'][$lang]]
                + array_intersect_key($entry, array_flip(['id','kind','icon','updated']));
        }
        return $items;
    }

    public function image(string $entry, string $file, array $categoryIds): ?array
    {
        $row = $this->load($file, " AND kind='image' AND EXISTS(
            SELECT 1 FROM comm_entries e JOIN comm_links l ON l.entry='/'||e.id AND l.type=e.type
            WHERE e.type='post' AND e.id=? AND e.payload IS NOT NULL AND l.file=comm_uploads.id
              AND json_extract(e.payload,'$.audience') IN (" . implode(',',array_fill(0,count($categoryIds)+1,'?')).'))',
            [$entry,'',...$categoryIds]);
        return $row ? ['mime'=>$row['mime'],'bytes'=>$row['bytes']] : null;
    }

    /** Used by the worker with immutable checksums from the reviewed campaign. */
    public function archived(string $id, string $checksum): array
    {
        $file = $this->load($id, '', []);
        if (!$file || !hash_equals($checksum, $file['checksum'])) throw new DomainException('Archivo del envío no disponible.');
        return $file;
    }
}
