<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

use PDO;

/** Índices del aula y de la hemeroteca. Classroom mantiene la transacción y los permisos. */
final class Books
{
    public function __construct(private readonly PDO $db) {}

    public function install(): void
    {
        $this->db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS books (
                id TEXT PRIMARY KEY, title TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 1,
                chapter_ids TEXT NOT NULL DEFAULT '[]'
            );
            CREATE TABLE IF NOT EXISTS published_book_indexes (
                id INTEGER PRIMARY KEY, issue_id INTEGER NOT NULL REFERENCES issue(id) ON DELETE CASCADE,
                book_id TEXT NOT NULL REFERENCES books(id), chapter_ids TEXT NOT NULL,
                UNIQUE(issue_id, book_id)
            );
            SQL);
        $columns = $this->db->query('PRAGMA table_info(stories)')->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array('bookId', $columns, true)) {
            $this->db->exec('ALTER TABLE stories ADD COLUMN bookId TEXT REFERENCES books(id)');
        }
        $this->db->exec('CREATE INDEX IF NOT EXISTS chapters_by_book ON stories(bookId)');
    }

    private function book(string $id): array
    {
        $stmt = $this->db->prepare('SELECT * FROM books WHERE id=?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: throw new RequestError('forbidden', 403);
    }

    /** Un libro empieza con un único borrador privado. Tras la primera aprobación se comparte. */
    public function forChapter(array $input, ?array $previous, bool $retry = false): string
    {
        $id = $input['bookId'] ?? '';
        $title = $input['bookTitle'] ?? '';
        if (!is_string($id) || !is_string($title) || mb_strlen($title, 'UTF-8') > 140 || str_contains($title, "\0")) {
            throw new RequestError('invalid');
        }
        $title = trim($title);
        if ($previous !== null) {
            if ($id !== '' && $id !== $previous['bookId']) throw new RequestError('invalid');
            $id = $previous['bookId'];
        }
        if ($id === '') {
            if ($title === '') throw new RequestError('incomplete');
            $id = bin2hex(random_bytes(12));
            $this->db->prepare('INSERT INTO books (id,title) VALUES (?,?)')->execute([$id, $title]);
            return $id;
        }
        $book = $this->book($id);
        if ($previous === null && $book['chapter_ids'] === '[]') throw new RequestError('forbidden', 403);
        if ($title !== '' && $title !== $book['title']) {
            if ($retry) throw new RequestError('conflict', 409);
            // Classroom ya comprobó la autoría y versión del único capítulo editable en esta fase.
            if ($book['chapter_ids'] !== '[]') throw new RequestError('forbidden', 403);
            $this->db->prepare('UPDATE books SET title=? WHERE id=?')->execute([$title, $id]);
        }
        return $id;
    }

    public function approve(string $bookId, string $storyId): void
    {
        $this->db->prepare("UPDATE books SET chapter_ids=json_insert(chapter_ids,'$[#]',?), version=version+1 WHERE id=?")
            ->execute([$storyId, $bookId]);
    }

    public function detach(string $bookId, string $storyId): void
    {
        $book = $this->book($bookId);
        $ids = json_decode($book['chapter_ids'], true, 4, JSON_THROW_ON_ERROR);
        $ids = array_values(array_diff($ids, [$storyId]));
        $this->db->prepare('UPDATE books SET chapter_ids=?,version=version+1 WHERE id=?')
            ->execute([json_encode($ids, JSON_THROW_ON_ERROR), $bookId]);
        $this->db->prepare('DELETE FROM books WHERE id=?
            AND NOT EXISTS (SELECT 1 FROM stories WHERE bookId=books.id)
            AND NOT EXISTS (SELECT 1 FROM published_book_indexes WHERE book_id=books.id)')->execute([$bookId]);
    }

    public function order(array $input): void
    {
        $ids = $input['ids'] ?? null;
        if (!is_string($input['bookId'] ?? null) || !is_array($ids) || !array_is_list($ids)
            || !$ids || count(array_filter($ids, 'is_string')) !== count($ids)) {
            throw new RequestError('invalid');
        }
        $book = $this->book($input['bookId']);
        // Un libro sin capítulos aprobados sigue siendo privado, incluso para maquetadores.
        if ($book['chapter_ids'] === '[]') throw new RequestError('forbidden', 403);
        if (($input['version'] ?? null) !== $book['version']) throw new RequestError('conflict', 409);
        $expected = json_decode($book['chapter_ids'], true, 4, JSON_THROW_ON_ERROR);
        $sorted = $ids;
        sort($sorted, SORT_STRING);
        sort($expected, SORT_STRING);
        if ($sorted !== $expected) throw new RequestError('invalid');
        $review = $this->db->prepare(<<<'SQL'
            SELECT 1 FROM issue i, json_each(i.layout) item JOIN stories s ON s.id=item.value
            WHERE i.status='review' AND s.bookId=? LIMIT 1
            SQL);
        $review->execute([$book['id']]);
        if ($review->fetchColumn()) throw new RequestError('conflict', 409);
        $this->db->prepare('UPDATE books SET chapter_ids=?, version=version+1 WHERE id=?')
            ->execute([json_encode($ids, JSON_THROW_ON_ERROR), $book['id']]);
    }

    /** La biblioteca compartida nunca incluye borradores de otra persona, notas ni autorías. */
    public function classroom(string $actor): array
    {
        $rows = $this->db->prepare(<<<'SQL'
            SELECT b.id, b.title, b.version, s.owner, s.status, s.id AS chapter, s.title AS heading,
                   s.lead, s.body, s.image, s.fastener, s.inlineImages
            FROM books b JOIN stories s ON s.bookId=b.id
            LEFT JOIN json_each(b.chapter_ids) pos ON pos.value=s.id
            WHERE (s.status='approved' AND pos.key IS NOT NULL)
               OR (b.chapter_ids='[]' AND (s.owner=? OR ?='teacher'))
            ORDER BY b.rowid DESC, pos.key
            SQL);
        $rows->execute([$actor, $actor]);
        $books = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            $books[$id] ??= [
                'id' => $id, 'title' => $row['title'], 'version' => $row['version'],
                'canRename' => $actor === $row['owner'] && in_array($row['status'], ['draft','returned'], true),
                'chapters' => [],
            ];
            if ($row['status'] === 'approved') {
                $books[$id]['chapters'][] = [
                    'id'=>$row['chapter'], 'kind'=>'chapter', 'title'=>$row['heading'], 'lead'=>$row['lead'],
                    'body'=>$row['body'], 'image'=>$row['image'], 'fastener'=>$row['fastener'],
                    'inlineImages'=>json_decode($row['inlineImages'] ?? '[]', true, 4, JSON_THROW_ON_ERROR),
                    'bookId'=>$id, 'bookTitle'=>$row['title'],
                ];
            }
        }
        return array_values($books);
    }

    /** El índice de lectura solo cambia al ratificar un número que incluye el libro. */
    public function publish(int $issueId, array $stories): void
    {
        $insert = $this->db->prepare('INSERT INTO published_book_indexes (issue_id, book_id, chapter_ids)
            SELECT ?, id, chapter_ids FROM books WHERE id=?');
        foreach (array_unique(array_column($stories, 'bookId')) as $id) {
            $insert->execute([$issueId, $id]);
        }
    }

    public function withdraw(int $issueId): void
    {
        $this->db->prepare('DELETE FROM published_book_indexes WHERE issue_id=?')->execute([$issueId]);
    }

    /** Reconstruir cada libro solo desde copias públicas. Nunca leer contenido de la mesa de trabajo. */
    public function published(?array $stories, PhotoAlbum $album, array &$photos): array
    {
        $wanted = $stories === null ? null : array_fill_keys(array_column($stories, 'bookId'), true);
        if ($wanted === []) return [];
        $rows = $this->db->query(<<<'SQL'
            SELECT p.issue_id, p.book_id, p.chapter_ids, c.value AS chapter
            FROM published_book_indexes p JOIN issue i ON i.id=p.issue_id
            JOIN json_each(i.snapshot, '$.stories') c ON json_extract(c.value, '$.bookId')=p.book_id
            WHERE i.status='published' ORDER BY p.id DESC
            SQL);
        $orders = $chapters = $books = $batches = [];
        foreach ($rows as $row) {
            $id = $row['book_id'];
            if ($wanted !== null && !isset($wanted[$id])) continue;
            $chapter = json_decode($row['chapter'], true, 8, JSON_THROW_ON_ERROR);
            $orders[$id] ??= json_decode($row['chapter_ids'], true, 4, JSON_THROW_ON_ERROR);
            $batches[$row['issue_id']][] = $chapter;
        }
        // El índice cubre varios números. Cada capítulo conserva las autorizaciones de su propio número.
        $visible = array_column($photos, null, 'key');
        foreach ($batches as $issue => $batch) {
            $authorized = array_column($album->project($batch, issueId: $issue)['photos'], null, 'key');
            foreach ($batch as $chapter) {
                $chapters[$chapter['bookId']][$chapter['id']] ??= $chapter;
                foreach ([$chapter['image'], ...array_column($chapter['inlineImages'] ?? [], 'image')] as $key) {
                    if (isset($authorized[$key])) $visible[$key] ??= $authorized[$key];
                }
            }
        }
        $photos = array_values($visible);
        foreach ($orders as $id => $ids) {
            $items = [];
            foreach ($ids as $key) {
                if (isset($chapters[$id][$key])) $items[] = $chapters[$id][$key];
            }
            if ($items) $books[] = ['id'=>$id, 'title'=>$items[0]['bookTitle'], 'chapters'=>$items];
        }
        return $books;
    }
}
