<?php
declare(strict_types=1);

namespace App\Core\Podcast;

use DomainException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * El adaptador de la aplicación autentica y proporciona role, id, covers y languages.
 * Los metadatos de acceso nunca proceden del formulario del episodio.
 */
final class EpisodeStore
{
    private const RATE = 24000;
    private const BYTES_PER_SECOND = self::RATE * 2;
    private const MAX_TAKES = 100;
    private const LIMIT = ['student'=>180, 'teacher'=>900, 'admin'=>900, 'public'=>0];
    private PDO $db;

    public function __construct(string $privateDir)
    {
        $base = realpath($privateDir);
        if (!$base || !is_dir($base) || is_link($base.'/podcast.sqlite')) {
            throw new RuntimeException('Podcast requires a private directory.');
        }
        $this->db = new PDO('sqlite:'.$base.'/podcast.sqlite', null, null, [
            PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=4000; PRAGMA secure_delete=ON');
        $version = (int)$this->db->query('PRAGMA user_version')->fetchColumn();
        if ($version > 1) throw new RuntimeException('Unsupported podcast database version.');
        if (!$version) $this->install();
    }

    private function install(): void
    {
        $this->transaction(true, function (): void {
            if ($this->db->query('PRAGMA user_version')->fetchColumn()) return;
            $this->db->exec(<<<'SQL'
                CREATE TABLE settings (
                    id INTEGER PRIMARY KEY CHECK(id=1), enabled INTEGER NOT NULL CHECK(enabled IN (0,1))
                );
                INSERT INTO settings VALUES (1,0);
                CREATE TABLE episodes (
                    id TEXT PRIMARY KEY, version INTEGER NOT NULL,
                    owner TEXT NOT NULL, role TEXT NOT NULL CHECK(role IN ('student','teacher','admin')),
                    title TEXT NOT NULL, cover TEXT NOT NULL, lang TEXT NOT NULL,
                    note TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'draft'
                        CHECK(status IN ('draft','review','returned','published','withdrawn')),
                    updated TEXT NOT NULL
                );
                CREATE TABLE takes (
                    id TEXT PRIMARY KEY, episode TEXT NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
                    position INTEGER NOT NULL, bytes INTEGER NOT NULL CHECK(bytes>0 AND bytes%2=0)
                );
                CREATE TABLE chunks (
                    take TEXT NOT NULL REFERENCES takes(id) ON DELETE CASCADE,
                    part INTEGER NOT NULL, pcm BLOB NOT NULL,
                    PRIMARY KEY(take,part)
                ) WITHOUT ROWID;
                CREATE TABLE uploads (
                    owner TEXT NOT NULL, token TEXT NOT NULL, offset INTEGER NOT NULL,
                    received INTEGER NOT NULL, pcm BLOB NOT NULL,
                    PRIMARY KEY(owner,offset)
                ) WITHOUT ROWID;
                CREATE INDEX take_order ON takes(episode,position);
                PRAGMA user_version=1;
                SQL);
        });
    }

    /** Una lectura comparte instantánea con su comprobación de visibilidad. */
    private function transaction(bool $write, callable $operation): mixed
    {
        $this->db->exec($write ? 'BEGIN IMMEDIATE' : 'BEGIN');
        try {
            $result = $operation();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    public function enabled(): bool
    {
        return (bool)$this->db->query('SELECT enabled FROM settings WHERE id=1')->fetchColumn();
    }

    private function authorize(array $actor, bool $write): void
    {
        $role = $actor['role'] ?? null;
        if (!is_string($role) || !isset(self::LIMIT[$role])) throw new DomainException('forbidden',403);
        if ($role === 'public') {
            if ($write) throw new DomainException('forbidden',403);
            return;
        }
        if (!is_string($actor['id'] ?? null) || trim($actor['id']) === '') throw new DomainException('forbidden',403);
        if (in_array($role,['student','teacher'],true) && !($actor['school'] ?? false)) throw new DomainException('forbidden',403);
        if ($role === 'student' && !$this->enabled()) throw new DomainException('disabled',403);
    }

    private static function owns(array $actor, array $episode): bool
    {
        // El perfil de alumno y el de WebAdmin pertenecen a espacios de identidad distintos.
        return $actor['role'] !== 'public' && $actor['id'] === $episode['owner']
            && ($actor['role'] === 'student') === ($episode['role'] === 'student');
    }

    private static function canView(array $actor, array $episode): bool
    {
        if ($episode['role'] === 'student' && !($actor['school'] ?? false)) return false;
        if ($actor['role'] === 'public') {
            return $episode['status'] === 'published' && self::hasCoverAccess($actor,$episode['cover']);
        }
        if (self::owns($actor,$episode)) return true;
        return $actor['role'] !== 'student' && $episode['role'] === 'student' && $episode['status'] !== 'draft';
    }

    private static function hasCoverAccess(array $actor, string $cover): bool
    {
        return $cover === '' || in_array($cover,$actor['covers'] ?? [],true);
    }

    private function episode(array $actor, string $id): array
    {
        $query = $this->db->prepare('SELECT * FROM episodes WHERE id=?');
        $query->execute([$id]);
        $episode = $query->fetch();
        if (!$episode || !self::canView($actor,$episode)) throw new DomainException('missing',404);
        return $episode;
    }

    public function request(array $actor, array $post, ?string $wav = null): array
    {
        $op = $post['op'] ?? null;
        if (!in_array($op,['list','enable','save','append','submit','return','publish','withdraw','delete'],true)) {
            throw new DomainException('invalid',400);
        }
        if ($wav !== null && $op !== 'append') throw new DomainException('invalid',400);
        return $this->transaction($op !== 'list', function () use ($actor,$post,$op,$wav): array {
            $this->authorize($actor,$op !== 'list');
            $selected = '';
            if ($op === 'append' && isset($post['upload'])) {
                $next = $this->part($actor,$post,$wav);
                if ($next !== null) return ['next'=>$next];
                $post['completed'] = self::ownerKey($actor);
            } else {
                unset($post['completed']);
            }
            if ($op === 'enable') {
                if ($actor['role'] !== 'teacher') throw new DomainException('forbidden',403);
                if (!is_bool($post['enabled'] ?? null)) throw new DomainException('invalid',400);
                $this->db->prepare('UPDATE settings SET enabled=? WHERE id=1')->execute([(int)$post['enabled']]);
            } elseif ($op !== 'list') {
                $selected = $this->change($actor,$post,$wav);
            }
            return $this->state($actor,$selected);
        });
    }

    private function change(array $actor, array $post, ?string $wav): string
    {
        $op = $post['op'];
        $id = $post['id'] ?? null;
        $version = $post['version'] ?? null;
        $edit = $op === 'save' || $op === 'append';
        if (!is_string($id) || !is_int($version) || ($id === '' && (!$edit || $version !== 0))) {
            throw new DomainException('invalid',400);
        }
        $row = $id !== '' ? $this->episode($actor,$id) : null;
        if ($row && $row['version'] !== $version) throw new DomainException('conflict',409);
        $updated = (new \DateTimeImmutable('now',new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
        if ($edit) return $this->edit($actor,$row,$post,$wav,$updated);

        $adult = $actor['role'] !== 'student';
        $pupilWork = $row['role'] === 'student';
        $status = $row['status'];
        if ($op === 'submit') {
            if ($adult) throw new DomainException('forbidden',403);
        } elseif (!$adult) {
            throw new DomainException('forbidden',403);
        }
        // El acceso docente abarca trabajos entregados y sus propias grabaciones de WebAdmin.
        if ($op === 'delete') {
            $this->db->prepare('DELETE FROM episodes WHERE id=?')->execute([$id]);
            return '';
        }
        $next = match ($op) {
            'submit'=>in_array($status,['draft','returned'],true) ? 'review' : null,
            'return'=>$pupilWork && in_array($status,['review','withdrawn'],true) ? 'returned' : null,
            'publish'=>$status === 'withdrawn' || $status === ($pupilWork ? 'review' : 'draft') ? 'published' : null,
            'withdraw'=>$status === 'published' ? 'withdrawn' : null,
        };
        if ($next === null) throw new DomainException('state',409);
        if ($op === 'submit' || $op === 'publish') {
            if ($row['title'] === '') throw new DomainException('title',422);
            if (!self::hasCoverAccess($actor,$row['cover'])) throw new DomainException('cover',422);
            if (!$this->takes($id)) throw new DomainException('empty',422);
        }
        $note = $op === 'return' ? self::text($post['note'] ?? null,1000,'note') : '';
        if ($op === 'return' && $note === '') throw new DomainException('note',422);
        $this->db->prepare('UPDATE episodes SET status=?, note=?, version=version+1, updated=? WHERE id=?')
            ->execute([$next,$note,$updated,$id]);
        return $id;
    }

    private static function text(mixed $value, int $max, string $field): string
    {
        if (!is_string($value) || !mb_check_encoding($value,'UTF-8') || mb_strlen($value,'UTF-8') > $max
            || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u',$field==='note' ? str_replace(["\r","\n"],'',$value) : $value)) {
            throw new DomainException($field,422);
        }
        return preg_replace('/\A[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+\z/u','',$value);
    }

    private function edit(array $actor, ?array $row, array $post, ?string $wav, string $updated): string
    {
        if ($row) {
            if (!self::owns($actor,$row)) throw new DomainException('forbidden',403);
            $editable = $actor['role'] === 'student' ? ['draft','returned'] : ['draft','withdrawn'];
            if (!in_array($row['status'],$editable,true)) throw new DomainException('state',409);
        }
        $title = self::text($post['title'] ?? null,150,'title');
        $cover = $post['cover'] ?? null;
        $lang = $post['lang'] ?? null;
        if (!is_string($cover) || !self::hasCoverAccess($actor,$cover)) throw new DomainException('cover',422);
        if (!is_string($lang) || !in_array($lang,$actor['languages'] ?? ['eu','es'],true)) {
            throw new DomainException('language',422);
        }
        if (!$row) {
            if ($actor['role'] === 'student') {
                $drafts = $this->db->prepare("SELECT COUNT(*) FROM episodes WHERE owner=? AND role='student' AND status='draft'");
                $drafts->execute([$actor['id']]);
                if ($drafts->fetchColumn() >= 20) throw new DomainException('limit',422);
            }
            $id = bin2hex(random_bytes(16));
            $this->db->prepare('INSERT INTO episodes(id,version,owner,role,title,cover,lang,updated) VALUES (?,1,?,?,?,?,?,?)')
                ->execute([$id,$actor['id'],$actor['role'],$title,$cover,$lang,$updated]);
        } else {
            // Al corregir un devuelto desaparece de la bandeja del docente hasta la nueva entrega.
            $id = $row['id'];
            $this->db->prepare("UPDATE episodes SET title=?, cover=?, lang=?, updated=?, status='draft', version=version+1 WHERE id=?")
                ->execute([$title,$cover,$lang,$updated,$id]);
        }
        if ($post['op'] === 'append') {
            $this->append($id,$wav,self::LIMIT[$actor['role']],$post['completed'] ?? null);
        } else {
            $this->order($id,$post['takes'] ?? null);
        }
        return $id;
    }

    /** @return array<string,int> Clave de toma y longitud en bytes de PCM. */
    private function takes(string $id): array
    {
        $query = $this->db->prepare('SELECT id,bytes FROM takes WHERE episode=? ORDER BY position');
        $query->execute([$id]);
        return $query->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private function order(string $id, mixed $order): void
    {
        $takes = $this->takes($id);
        if (!is_array($order) || !array_is_list($order) || count($order)>count($takes)) {
            throw new DomainException('takes',422);
        }
        $update = $this->db->prepare('UPDATE takes SET position=? WHERE id=? AND episode=?');
        foreach ($order as $position=>$take) {
            if (!is_string($take) || !isset($takes[$take])) throw new DomainException('takes',422);
            unset($takes[$take]);
            $update->execute([$position,$take,$id]);
        }
        $delete = $this->db->prepare('DELETE FROM takes WHERE id=? AND episode=?');
        foreach ($takes as $take=>$length) $delete->execute([$take,$id]);
    }

    /** PCM mono de 16 bits. Encabezado RIFF canónico, sin etiquetas ni datos adicionales. */
    private static function header(int $length): string
    {
        return 'RIFF'.pack('V',$length+36).'WAVEfmt '.pack('VvvVVvv',16,1,1,self::RATE,self::BYTES_PER_SECOND,2,16)
            .'data'.pack('V',$length);
    }

    private static function ownerKey(array $actor): string
    {
        return $actor['role'].':'.$actor['id'];
    }

    /** One pending take per identity. Nothing is playable until the full WAV is committed. */
    private function part(array $actor, array $post, ?string $chunk): ?int
    {
        $size = $post['size'] ?? null;
        $offset = $post['offset'] ?? null;
        $length = strlen($chunk ?? '');
        if (!is_string($post['upload']) || !preg_match('/\A[a-f0-9]{32}\z/', $post['upload'])
            || !is_int($offset) || $offset < 0 || !is_int($size) || $size < 46 || $size%2
            || $size > 44 + self::LIMIT[$actor['role']]*self::BYTES_PER_SECOND
            || !$length || $length > 1048576 || $offset%1048576 || $offset+$length > $size
            || ($offset+$length !== $size && $length !== 1048576)) {
            throw new DomainException('audio',422);
        }
        $owner = self::ownerKey($actor);
        $token = $post['upload'].':'.$size;
        $this->db->prepare('DELETE FROM uploads WHERE received<?')->execute([time()-1800]);
        if ($offset === 0) {
            if (substr($chunk,0,44) !== self::header($size-44)) throw new DomainException('audio',422);
            $this->db->prepare('DELETE FROM uploads WHERE owner=?')->execute([$owner]);
            $chunk = substr($chunk,44);
        } else {
            $count = $this->db->prepare('SELECT SUM(length(pcm)) FROM uploads WHERE owner=? AND token=?');
            $count->execute([$owner,$token]);
            if ((int)$count->fetchColumn() !== $offset-44) throw new DomainException('conflict',409);
        }
        $add = $this->db->prepare('INSERT INTO uploads (owner,token,offset,received,pcm) VALUES (?,?,?,?,?)');
        $add->bindValue(1,$owner);
        $add->bindValue(2,$token);
        $add->bindValue(3,$offset,PDO::PARAM_INT);
        $add->bindValue(4,time(),PDO::PARAM_INT);
        $add->bindValue(5,$chunk,PDO::PARAM_LOB);
        $add->execute();
        return ($offset+$length === $size) ? null : $offset+$length;
    }

    private function append(string $id, ?string $wav, int $seconds, ?string $owner): void
    {
        if ($owner !== null) {
            $count = $this->db->prepare('SELECT SUM(length(pcm)) FROM uploads WHERE owner=?');
            $count->execute([$owner]);
            $size = (int)$count->fetchColumn();
        } else {
            $size = strlen($wav ?? '') - 44;
            if ($size <= 0 || $size%2 || substr($wav,0,44) !== self::header($size)) throw new DomainException('audio',422);
        }
        $takes = $this->takes($id);
        if (count($takes)>=self::MAX_TAKES) throw new DomainException('takes',422);
        if ($size + array_sum($takes) > $seconds*self::BYTES_PER_SECOND) throw new DomainException('limit',422);
        $take = bin2hex(random_bytes(16));
        $this->db->prepare('INSERT INTO takes(id,episode,position,bytes) VALUES (?,?,?,?)')
            ->execute([$take,$id,count($takes),$size]);
        if ($owner !== null) {
            $this->db->prepare('INSERT INTO chunks(take,part,pcm) SELECT ?,offset,pcm FROM uploads WHERE owner=?')
                ->execute([$take,$owner]);
            $this->db->prepare('DELETE FROM uploads WHERE owner=?')->execute([$owner]);
        } else {
            $query = $this->db->prepare('INSERT INTO chunks(take,part,pcm) VALUES (?,0,?)');
            $query->bindValue(1,$take);
            $query->bindValue(2,substr($wav,44),PDO::PARAM_LOB);
            $query->execute();
        }
    }

    private function state(array $actor, string $selected): array
    {
        $public = $actor['role'] === 'public';
        $episodes = [];
        $entries = $this->db->query('SELECT * FROM episodes ORDER BY updated DESC,id');
        foreach ($entries as $row) {
            if (!self::canView($actor,$row)) continue;
            $takes = $this->takes($row['id']);
            $row['seconds'] = array_sum($takes)/self::BYTES_PER_SECOND;
            if ($public) {
                unset($row['owner'],$row['role'],$row['note'],$row['version'],$row['status']);
            } else {
                if (!self::hasCoverAccess($actor,$row['cover'])) {
                    $row['cover'] = '';
                    $row['coverMissing'] = true;
                }
                $row['takes'] = [];
                foreach ($takes as $id=>$bytes) $row['takes'][] = ['id'=>$id,'seconds'=>$bytes/self::BYTES_PER_SECOND];
            }
            $episodes[] = $row;
        }
        if ($public) return ['episodes'=>$episodes];
        return [
            'enabled'=>$this->enabled(),'limit'=>self::LIMIT[$actor['role']],
            'episodes'=>$episodes,'selected'=>$selected,
        ];
    }

    public function reviewCount(): int
    {
        return (int)$this->db->query("SELECT COUNT(*) FROM episodes WHERE status='review'")->fetchColumn();
    }

    /** @return list<string> */
    public function referencedCovers(bool $publishedOnly = false): array
    {
        return $this->db->query("SELECT DISTINCT cover FROM episodes WHERE (cover LIKE 'media:%' OR cover LIKE 'school:%')"
            .($publishedOnly ? " AND status='published'" : ''))->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * The range is requested inside the same read transaction as authorization.
     * A HEAD or a two-byte audio probe never materializes the entire episode.
     * @template T
     * @param callable(int,callable(int,int):string):T $deliver
     * @return T
     */
    public function audio(array $actor, string $episode, ?string $take, callable $deliver): mixed
    {
        return $this->transaction(false, function () use ($actor,$episode,$take,$deliver): mixed {
            $this->authorize($actor,false);
            $this->episode($actor,$episode);
            if ($take !== null && $actor['role'] === 'public') throw new DomainException('missing',404);
            $takes = $this->takes($episode);
            $size = $take === null ? array_sum($takes) : ($takes[$take] ?? 0);
            if (!$size) throw new DomainException('missing',404);
            if ($take !== null) $takes = [$take=>$size];
            return $deliver(44+$size, fn(int $start, int $length): string =>
                $this->slice($takes, $size, $start, $length));
        });
    }

    /** @param array<string,int> $takes Ordered take IDs and their PCM byte counts. */
    private function slice(array $takes, int $size, int $start, int $length): string
    {
        $wav = substr(self::header($size), $start, $length);
        $end = $start + $length;
        $position = 44;
        $query = $this->db->prepare('SELECT part,pcm FROM chunks WHERE take=?
            AND part BETWEEN (SELECT MAX(part) FROM chunks WHERE take=? AND part<=?) AND ? ORDER BY part');
        foreach ($takes as $id=>$bytes) {
            if ($position >= $end) break;
            $from = max(0, $start - $position);
            $until = min($bytes, $end - $position);
            $position += $bytes;
            if ($from >= $until) continue;
            // Part offsets refer to the original input envelope, whose 44-byte header was discarded.
            $query->execute([$id, $id, $from+44, $until+43]);
            while ($part = $query->fetch()) {
                $offset = max(0, $part['part'] - 44);
                $wav .= substr($part['pcm'], max(0, $from-$offset), $until-max($from, $offset));
            }
        }
        if (strlen($wav) !== $length) throw new RuntimeException('Invalid take.');
        return $wav;
    }
}
