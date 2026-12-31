<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

use App\Core\WebAdmin\Media\MediaService;
use Closure;
use PDO;
use Throwable;

/** References to approved Media assets. No original, file path or library label leaves WebAdmin. */
final class PhotoAlbum
{
    private ?MediaService $service = null;
    private const MAX_PHOTOS = 100;
    private const LEGACY = ['bridge', 'garden', 'river', 'book', 'school', 'kite'];

    /** @param null|Closure():MediaService $media */
    public function __construct(private readonly PDO $db, private readonly ?Closure $media)
    {
    }

    public function install(): void
    {
        $this->db->exec(<<<'SQL'
            ALTER TABLE settings ADD COLUMN photos_revision INTEGER NOT NULL DEFAULT 0;
            CREATE TABLE photos (
                photo TEXT PRIMARY KEY, title TEXT NOT NULL, alt TEXT NOT NULL, position INTEGER NOT NULL
            );
            CREATE TABLE story_photos (
                story_id TEXT PRIMARY KEY REFERENCES stories(id) ON DELETE CASCADE,
                photo TEXT NOT NULL REFERENCES photos(photo) ON DELETE CASCADE
            );
            CREATE INDEX story_photos_photo ON story_photos(photo);
            CREATE TABLE issue_photos (
                issue_id INTEGER NOT NULL REFERENCES issue(id) ON DELETE CASCADE,
                photo TEXT NOT NULL REFERENCES photos(photo) ON DELETE CASCADE,
                title TEXT NOT NULL, alt TEXT NOT NULL, PRIMARY KEY (issue_id, photo)
            );
            CREATE INDEX issue_photos_photo ON issue_photos(photo);
            SQL);
    }

    public static function valid(mixed $key): bool
    {
        return is_string($key) && preg_match('/\Amedia:[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $key) === 1;
    }

    private function media(): MediaService
    {
        if ($this->media === null) throw new RequestError('photos', 503);
        return $this->service ??= ($this->media)();
    }

    /** @return array<string,\App\Core\WebAdmin\Media\MediaCatalogAsset> */
    private function active(array $keys): array
    {
        if (!$keys) return [];
        try {
            return $this->media()->catalogAssets(array_map(static fn(string $key): string => substr($key, 6), $keys));
        } catch (Throwable) {
            throw new RequestError('photos', 503);
        }
    }

    private function revision(): int
    {
        return (int) $this->db->query('SELECT photos_revision FROM settings WHERE id=1')->fetchColumn();
    }

    private static function label(mixed $value, int $max): string
    {
        if (!is_string($value) || preg_match('/[\x00-\x1F\x7F<>]/u', $value) !== 0
            || trim($value) === '' || mb_strlen($value) > $max) {
            throw new RequestError('photos');
        }
        return trim($value);
    }

    /** Classroom holds the same transaction as the author and version checks. */
    public function change(array $post): void
    {
        if (($post['photosRevision'] ?? null) !== $this->revision()) throw new RequestError('conflict', 409);
        $list = $post['photos'] ?? null;
        if (!is_array($list) || !array_is_list($list) || count($list) > self::MAX_PHOTOS) throw new RequestError('photos');
        $chosen = [];
        foreach ($list as $position => $item) {
            $key = $item['key'] ?? null;
            if (!self::valid($key) || isset($chosen[$key])) throw new RequestError('photos');
            $chosen[$key] = [$key, self::label($item['title'] ?? null, 500), self::label($item['alt'] ?? null, 500), $position];
        }
        $previous = $this->db->query('SELECT photo FROM photos')->fetchAll(PDO::FETCH_COLUMN);
        // Check the library even on clearing a previously populated album. An outage is not an empty album.
        $keys = array_values(array_unique([...$previous, ...array_keys($chosen)]));
        $active = $this->active($keys);
        foreach ($chosen as [$key]) {
            if (!isset($active[substr($key, 6)])) throw new RequestError('photos');
        }
        // Revoke only the links. A later selection cannot silently restore old authorizations.
        $remove = $this->db->prepare('DELETE FROM photos WHERE photo=?');
        foreach (array_diff($previous, array_keys($chosen)) as $key) $remove->execute([$key]);
        $save = $this->db->prepare('INSERT INTO photos (photo,title,alt,position,grantId) VALUES (?,?,?,?,lower(hex(randomblob(16))))
            ON CONFLICT(photo) DO UPDATE SET title=excluded.title, alt=excluded.alt, position=excluded.position');
        foreach ($chosen as $row) $save->execute($row);
        $this->db->exec('UPDATE settings SET photos_revision=photos_revision+1 WHERE id=1');
    }

    /** Filter both the album and the references in a response. Never modify the stored texts or snapshots. */
    public function project(array &$stories, bool $manager = false, ?int $issueId = null, ?array &$books = null): array
    {
        $inline = $links = [];
        if ($issueId === null) {
            foreach ($this->db->query('SELECT story_id,photo FROM story_inline_photos') as $row) {
                $inline[$row['story_id']][$row['photo']] = true;
            }
            $rows = $this->db->query('SELECT photo AS key, title, alt, grantId FROM photos ORDER BY position')->fetchAll();
            $links = $this->db->query('SELECT story_id,photo FROM story_photos')->fetchAll(PDO::FETCH_KEY_PAIR);
        } else {
            $select = $this->db->prepare('SELECT photo AS key, title, alt FROM issue_photos WHERE issue_id=?');
            $select->execute([$issueId]);
            $rows = $select->fetchAll();
        }
        $unavailable = false;
        try {
            $assets = $this->active(array_column($rows, 'key'));
        } catch (RequestError) {
            $assets = [];
            $unavailable = true;
        }
        $photos = [];
        foreach ($rows as $item) {
            if (isset($assets[substr($item['key'], 6)])) $photos[$item['key']] = $item;
        }
        $filter = static function (array &$story) use ($photos, $issueId, $links, $inline): void {
            if (isset($story['inlineImages'])) {
                $story['inlineImages'] = array_values(array_filter($story['inlineImages'],
                    static fn(array $item): bool => isset($photos[$item['image']])
                        && ($issueId !== null || isset($inline[$story['id']][$item['image']]))
                ));
            }
            $key = $story['image'];
            if (str_starts_with($key, 'media:') && (!isset($photos[$key])
                || ($issueId === null && ($links[$story['id']] ?? null) !== $key))) {
                $story['image'] = '';
            }
        };
        array_walk($stories, $filter);
        if ($books !== null) {
            foreach ($books as &$book) array_walk($book['chapters'], $filter);
            unset($book);
        }
        $data = ['photos' => array_values($photos)];
        if ($issueId === null) {
            $data['photosRevision'] = $this->revision();
            $data['photosUnavailable'] = $unavailable;
            $data['canManagePhotos'] = $manager && !$unavailable;
            if ($data['canManagePhotos']) {
                $published = $this->db->query('SELECT DISTINCT photo FROM issue_photos')->fetchAll(PDO::FETCH_COLUMN);
                $data['photosUsed'] = array_values(array_intersect(array_keys($photos), [...$links, ...$published, ...$this->db->query('SELECT DISTINCT photo FROM story_inline_photos')->fetchAll(PDO::FETCH_COLUMN)]));
            }
        }
        return $data;
    }

    public static function isIllustration(mixed $key): bool
    {
        return in_array($key, self::LEGACY, true);
    }

    public function validate(mixed $key, ?array $previous): void
    {
        if ($key === '') return;
        if (self::isIllustration($key) && ($previous['image'] ?? '') === $key) return;
        if (!self::valid($key)) throw new RequestError('photos');
        $allowed = $this->db->prepare('SELECT 1 FROM photos WHERE photo=?');
        $allowed->execute([$key]);
        if (!$allowed->fetchColumn() || !$this->active([$key])) throw new RequestError('photos');
    }

    public function attach(string $storyId, string $key): void
    {
        $this->db->prepare('DELETE FROM story_photos WHERE story_id=?')->execute([$storyId]);
        if (self::valid($key)) {
            $this->db->prepare('INSERT INTO story_photos (story_id,photo) VALUES (?,?)')->execute([$storyId, $key]);
        }
    }

    public function attachInline(string $storyId, ?string $images): void
    {
        $this->db->prepare('DELETE FROM story_inline_photos WHERE story_id=?')->execute([$storyId]);
        if ($images === null) return;
        $insert = $this->db->prepare('INSERT INTO story_inline_photos (story_id, photo) VALUES (?, ?)');
        $items = json_decode($images, true, 4, JSON_THROW_ON_ERROR);
        foreach (array_unique(array_column($items, 'image')) as $key) {
            $this->validate($key, null);
            $insert->execute([$storyId, $key]);
        }
    }

    /** Freeze only the approved descriptions. The foreign key keeps withdrawal effective on old issues. */
    public function publish(int $issueId, array &$stories): void
    {
        $data = $this->project($stories);
        if ($data['photosUnavailable']) throw new RequestError('photos', 503);
        $used = array_fill_keys(array_column($stories, 'image'), true);
        foreach ($stories as $story) {
            foreach ($story['inlineImages'] ?? [] as $item) $used[$item['image']] = true;
        }
        $save = $this->db->prepare('INSERT INTO issue_photos (issue_id,photo,title,alt) VALUES (?,?,?,?)');
        foreach ($data['photos'] as $item) {
            if (isset($used[$item['key']])) $save->execute([$issueId, $item['key'], $item['title'], $item['alt']]);
        }
    }

    public function withdraw(int $issueId): void
    {
        $this->db->prepare('DELETE FROM issue_photos WHERE issue_id=?')->execute([$issueId]);
    }

    public function file(string $key, string $size, bool $public): ?string
    {
        if (!self::valid($key) || !in_array($size, ['thumb','large'], true)) return null;
        $allowed = $this->db->prepare($public
            ? "SELECT 1 FROM issue_photos p JOIN issue i ON i.id=p.issue_id JOIN photos a ON a.photo=p.photo
               WHERE p.photo=? AND i.status='published' LIMIT 1"
            : 'SELECT 1 FROM photos WHERE photo=?');
        $allowed->execute([$key]);
        if (!$allowed->fetchColumn()) return null;
        $uuid = substr($key, 6);
        try {
            $asset = $this->media()->catalogAsset($uuid);
            if (!$asset) return null;
            $width = $size === 'thumb' ? $asset->thumbnailWidth() : $asset->largeWidth();
            return $this->media()->file($uuid, $width)?->contents();
        } catch (Throwable) {
            return null;
        }
    }
}
