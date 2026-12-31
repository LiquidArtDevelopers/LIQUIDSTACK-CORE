<?php
declare(strict_types=1);

namespace App\Core\SchoolPress;

use PDO;

/** Clasificación local sobre el catálogo autorizado. Nunca da de alta ficheros ni cambia permisos. */
final class AlbumTopics
{
    private const DEFAULTS = [
        ['id'=>'books', 'eu'=>'Liburuak', 'es'=>'Libros', 'art'=>'storybook'],
        ['id'=>'school', 'eu'=>'Eskola', 'es'=>'Colegio', 'art'=>'notebook'],
        ['id'=>'art', 'eu'=>'Sormena', 'es'=>'Creación', 'art'=>'pencil'],
        ['id'=>'nature', 'eu'=>'Natura', 'es'=>'Naturaleza', 'art'=>'butterfly'],
    ];

    public function __construct(private readonly PDO $db) {}

    public function install(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS album_topics (
            id INTEGER PRIMARY KEY CHECK(id=1), revision INTEGER NOT NULL,
            topics TEXT NOT NULL, assignments TEXT NOT NULL)');
        $this->db->prepare('INSERT OR IGNORE INTO album_topics VALUES (1,1,?,?)')->execute([
            json_encode(self::DEFAULTS, JSON_THROW_ON_ERROR),
            '[]',
        ]);
    }

    public function selectionChanged(): void
    {
        $map = $this->db->query('SELECT assignments FROM album_topics WHERE id=1')->fetchColumn();
        $map = json_decode($map, true, 4, JSON_THROW_ON_ERROR);
        $map = array_intersect_key($map, $this->selection());
        $this->db->prepare('UPDATE album_topics SET assignments=?,revision=revision+1 WHERE id=1')
            ->execute([json_encode($map, JSON_THROW_ON_ERROR)]);
    }

    private function selection(): array
    {
        return array_fill_keys($this->db->query('SELECT photo FROM photos')->fetchAll(PDO::FETCH_COLUMN), true);
    }

    public function current(array $photos): array
    {
        $row = $this->db->query('SELECT * FROM album_topics WHERE id=1')->fetch();
        $topics = json_decode($row['topics'], true, 4, JSON_THROW_ON_ERROR);
        $map = json_decode($row['assignments'], true, 4, JSON_THROW_ON_ERROR);
        $images = [];
        foreach ($photos as $photo) {
            $key = $photo['key'];
            $images[$key] = $map[$key] ?? [];
        }
        return ['revision'=>$row['revision'], 'topics'=>$topics, 'images'=>$images];
    }

    public function save(array $post): void
    {
        $topics = $post['topics'] ?? null;
        $map = $post['assignments'] ?? null;
        $revision = $post['revision'] ?? null;
        $selection = $this->selection();
        if (!is_int($revision) || !is_array($topics) || !array_is_list($topics) || count($topics)>24
            || !is_array($map) || count($map) !== count($selection)) {
            throw new RequestError('invalid');
        }
        $labels = ['eu'=>['guztiak'], 'es'=>['todas']];
        $clean = [];
        foreach ($topics as $topic) {
            $id = $topic['id'] ?? null;
            $art = $topic['art'] ?? null;
            if (!is_string($id) || !preg_match('/\A(?:books|school|art|nature|topic-[a-f0-9]{8})\z/', $id)
                || isset($clean[$id]) || !in_array($art, ['camera','storybook','notebook','pencil','butterfly'], true)) {
                throw new RequestError('invalid');
            }
            $clean[$id] = ['id'=>$id, 'art'=>$art];
            foreach (['eu','es'] as $lang) {
                $text = $topic[$lang] ?? '';
                if (!is_string($text) || preg_match('/[\p{C}<>]/u', $text) !== 0 || !preg_match('/\S/u', $text)
                    || mb_strlen(trim($text))>40 || in_array(mb_strtolower(trim($text)), $labels[$lang], true)) {
                    throw new RequestError('invalid');
                }
                $labels[$lang][] = mb_strtolower(trim($text));
                $clean[$id][$lang] = trim($text);
            }
        }
        foreach ($map as $key => $ids) {
            if (!isset($selection[$key]) || !is_array($ids) || !array_is_list($ids)
                || count($ids)>count($clean)) throw new RequestError('invalid');
            $seen = [];
            foreach ($ids as $id) {
                if (!is_string($id) || !isset($clean[$id]) || isset($seen[$id])) throw new RequestError('invalid');
                $seen[$id] = true;
            }
        }
        $update = $this->db->prepare('UPDATE album_topics SET topics=?,assignments=?,revision=revision+1 WHERE id=1 AND revision=?');
        $update->execute([json_encode(array_values($clean), JSON_THROW_ON_ERROR),json_encode($map, JSON_THROW_ON_ERROR),$revision]);
        if (!$update->rowCount()) throw new RequestError('conflict',409);
    }
}
