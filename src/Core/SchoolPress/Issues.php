<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

use PDO;

/**
 * Classroom comprueba el permiso de maquetación y mantiene la transacción de escritura
 * hasta devolver la nueva selección. El archivo público solo lee copias ratificadas.
 */
final class Issues
{
    public function __construct(private readonly PDO $db, private readonly PhotoAlbum $photos, private readonly Books $books)
    {
    }

    public function install(): void
    {
        $this->db->exec(<<<'SQL'
            CREATE TABLE issue (
                id INTEGER PRIMARY KEY,
                number INTEGER NOT NULL UNIQUE,
                title TEXT NOT NULL, date TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'draft' CHECK(status IN ('draft', 'review', 'published')),
                layout TEXT NOT NULL DEFAULT '[]', page_sizes TEXT,
                version INTEGER NOT NULL DEFAULT 1,
                snapshot TEXT,
                CHECK ((status = 'published') = (snapshot IS NOT NULL))
            );
            SQL);
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Madrid'));
        $this->db->prepare("INSERT INTO issue (number, title, date) VALUES (1, '', ?)")
            ->execute([$today->format('Y-m-d')]);
    }

    private static function summary(array $row): array
    {
        return [
            'id' => $row['id'], 'number' => $row['number'], 'title' => $row['title'],
            'date' => $row['date'], 'status' => $row['status'], 'version' => $row['version'],
            'pageCount' => $row['page_sizes'] === null ? 1 : count(json_decode($row['page_sizes'], true, 8, JSON_THROW_ON_ERROR)),
            'url' => '/egunkaria/' . $row['number'] . '/',
        ];
    }

    private function read(int $id): array
    {
        $stmt = $this->db->prepare('SELECT id, number, title, date, status, version, layout, page_sizes FROM issue WHERE id=?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RequestError('missing', 404);
        }
        $row['layout'] = json_decode($row['layout'], true, 8, JSON_THROW_ON_ERROR);
        $row['sizes'] = $row['page_sizes'] === null
            ? [count($row['layout'])]
            : json_decode($row['page_sizes'], true, 8, JSON_THROW_ON_ERROR);
        return $row;
    }

    public function selection(?int $id): array
    {
        $issues = [];
        foreach ($this->db->query('SELECT id, number, title, date, status, version, page_sizes FROM issue ORDER BY number DESC') as $row) {
            $issues[] = self::summary($row);
            if ($id === null && $row['status'] !== 'published') {
                $id = $row['id'];
            }
        }
        $current = $this->read($id ?? $issues[0]['id']);
        $issue = self::summary($current);
        $layout = $current['layout'];
        $pages = self::splitLayout($layout, $current['sizes']);
        $layoutVersion = $issue['version'];
        return compact('issue', 'issues', 'layout', 'pages', 'layoutVersion');
    }

    /** Solo para el profesorado. Cada pareja identifica la maqueta y su revisión en el diálogo de borrado. */
    public function storyPlacements(): array
    {
        $placements = [];
        $rows = $this->db->query(
            'SELECT s.id AS story, i.id, i.version FROM issue i, json_each(i.layout) piece
             JOIN stories s ON s.id=piece.value ORDER BY i.number'
        );
        foreach ($rows as $row) {
            $placements[$row['story']][] = [$row['id'], $row['version']];
        }
        return $placements;
    }

    /** Dentro de la transacción de Classroom. Nunca alterar una instantánea ni dejar referencias colgantes. */
    public function detachStory(string $id, array $confirmed): void
    {
        $placements = $this->storyPlacements()[$id] ?? [];
        if ($placements !== $confirmed) {
            throw new RequestError('conflict', 409);
        }
        $update = $this->db->prepare(
            "UPDATE issue SET layout=?, page_sizes=?, status='draft', version=version+1 WHERE id=?"
        );
        foreach ($placements as [$issueId]) {
            $issue = $this->read($issueId);
            if ($issue['status'] === 'published') {
                throw new RequestError('conflict', 409);
            }
            $pages = self::splitLayout($issue['layout'], $issue['sizes']);
            foreach ($pages as $index => $page) {
                // Mantener hasta las páginas vacías para que se revisen antes de volver a publicar.
                $pages[$index] = array_values(array_filter($page, static fn(string $piece): bool => $piece !== $id));
            }
            $update->execute([
                json_encode(array_merge(...$pages), JSON_THROW_ON_ERROR),
                json_encode(array_map('count', $pages), JSON_THROW_ON_ERROR),
                $issueId,
            ]);
        }
    }

    private static function metadata(array $post): array
    {
        $title = array_key_exists('title', $post) ? $post['title'] : '';
        $date = $post['date'] ?? null;
        if (!is_string($title) || str_contains($title, "\0") || mb_strlen($title, 'UTF-8') > 140
            || !is_string($date) || !preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new RequestError('invalid');
        }
        return [trim($title), $date];
    }

    /** El destino de cada escritura procede del formulario, nunca de la selección de otra pestaña. */
    public function change(array $post, bool $teacher, array $studentLanguages): int
    {
        $action = $post['action'] ?? null;
        if (!$teacher && !in_array($action, ['openIssue', 'layout', 'submitIssue'], true)) {
            throw new RequestError('forbidden', 403);
        }
        if ($action === 'createIssue') {
            $this->db->prepare('INSERT INTO issue (number, title, date) SELECT MAX(number)+1, ?, ? FROM issue')
                ->execute(self::metadata($post));
            return (int) $this->db->lastInsertId();
        }
        $required = match ($action) {
            'openIssue' => null,
            'layout', 'editIssue', 'submitIssue' => 'draft',
            'returnIssue', 'publishIssue' => 'review',
            'withdrawIssue' => 'published',
            default => throw new RequestError('forbidden', 403),
        };
        $id = $post['issueId'] ?? null;
        // Solo una instalación con el ejemplar inicial admite clientes que aún no envían issueId.
        // Las versiones son locales a cada ejemplar y pueden coincidir entre números distintos.
        if ($action === 'layout' && !array_key_exists('issueId', $post)
            && !$this->db->query('SELECT 1 FROM issue WHERE id <> 1 LIMIT 1')->fetchColumn()) {
            $id = 1;
        }
        if (!is_int($id) || $id < 1) {
            throw new RequestError('invalid');
        }
        $issue = $this->read($id);
        if ($action === 'openIssue') {
            return $id;
        }
        if (($post['layoutVersion'] ?? null) !== $issue['version']) {
            throw new RequestError('conflict', 409);
        }
        if ($issue['status'] !== $required) {
            throw new RequestError('forbidden', 403);
        }
        if ($action === 'layout') {
            $this->changeLayout($issue, $post, $teacher);
        } elseif ($action === 'editIssue') {
            $this->db->prepare('UPDATE issue SET title=?, date=?, version=version+1 WHERE id=?')
                ->execute([...self::metadata($post), $id]);
        } else {
            $status = match ($action) {
                'submitIssue' => 'review',
                'publishIssue' => 'published',
                'returnIssue', 'withdrawIssue' => 'draft',
            };
            $snapshot = null;
            if ($action === 'withdrawIssue') $this->photos->withdraw($id);
            if ($status !== 'draft') {
                $pages = self::splitLayout($issue['layout'], $issue['sizes']);
                if (!$pages || in_array([], $pages, true)) {
                    throw new RequestError('emptyIssue');
                }
                $stories = $this->approvedStories($issue['layout']);
                if ($status === 'published') {
                    $this->photos->publish($id, $stories);
                    $this->books->publish($id, $stories);
                    // La cabecera del colegio se consulta al leer, fuera de la instantánea del número.
                    $issue = self::summary($issue);
                    $issue['status'] = $status;
                    $issue['version']++;
                    $snapshot = json_encode(compact('issue', 'pages', 'stories', 'studentLanguages'),
                        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }
            }
            if ($action === 'withdrawIssue') $this->books->withdraw($id);
            $this->db->prepare('UPDATE issue SET status=?, snapshot=?, version=version+1 WHERE id=?')
                ->execute([$status, $snapshot, $id]);
        }
        return $id;
    }

    /** Lista positiva de campos públicos. Los juegos quedan representados por sus semillas en pages. */
    private function approvedStories(array $layout): array
    {
        $stories = [];
        $stmt = $this->db->prepare(
            "SELECT s.id, s.kind, s.title, lead, body, image, fastener, pairs, guest, farewell, owner AS reporter,
                    s.inlineImages, s.bookId, b.title AS bookTitle
             FROM stories s LEFT JOIN books b ON b.id=s.bookId WHERE s.id=? AND status='approved'"
        );
        foreach ($layout as $id) {
            if ($id === 'widget-weather' || self::game($id) || in_array($id, ['widget-sudoku', 'widget-maze'], true)) {
                continue;
            }
            $stmt->execute([$id]);
            $story = $stmt->fetch();
            if (!$story) {
                throw new RequestError('layout');
            }
            $stories[] = StoryContent::read($story);
        }
        return $stories;
    }

    public function publication(?int $number): array
    {
        if ($number === null) {
            $summaries = $this->db->query(
                "SELECT json_extract(snapshot, '$.issue') FROM issue WHERE status='published' ORDER BY number DESC"
            );
            $issues = [];
            foreach ($summaries->fetchAll(PDO::FETCH_COLUMN) as $summary) {
                $issues[] = json_decode($summary, true, 8, JSON_THROW_ON_ERROR);
            }
            return compact('issues');
        }
        $stmt = $this->db->prepare("SELECT snapshot FROM issue WHERE number=? AND status='published'");
        $stmt->execute([$number]);
        $snapshot = $stmt->fetchColumn();
        if ($snapshot === false) {
            throw new RequestError('missing', 404);
        }
        return json_decode($snapshot, true, 16, JSON_THROW_ON_ERROR);
    }

    /** Los clientes antiguos reordenan en plano. Se mantienen los saltos y las altas van al final. */
    private static function splitLayout(array $layout, array $sizes): array
    {
        $pages = [];
        $start = 0;
        foreach ($sizes as $index => $size) {
            $pages[] = array_slice($layout, $start, $index === array_key_last($sizes) ? null : $size);
            $start += $size;
        }
        return $pages;
    }

    private static function game(string $id): bool
    {
        // El sudoku de 6 × 6 conserva su identificador sin sufijo.
        return preg_match('/\Awidget-(maze|sudoku|wordsearch|maths|writing|differences):(0|[1-9][0-9]{0,9})(?::(4|9|10))?\z/', $id, $match) === 1
            && (int) $match[2] <= 4294967295
            && (!isset($match[3]) || $match[1] === 'sudoku');
    }

    private function changeLayout(array $issue, array $post, bool $teacher): void
    {
        if (array_key_exists('pages', $post)) {
            $pages = $post['pages'];
            if (!is_array($pages) || !array_is_list($pages) || !$pages || count($pages) > 24) {
                throw new RequestError('layout');
            }
            foreach ($pages as $page) {
                if (!is_array($page) || !array_is_list($page)) {
                    throw new RequestError('layout');
                }
            }
            $layout = array_merge(...$pages);
        } elseif (is_array($post['layout'] ?? null) && array_is_list($post['layout'])) {
            $layout = $post['layout'];
            $pages = self::splitLayout($layout, $issue['sizes']);
        } else {
            throw new RequestError('layout');
        }
        // El editor por páginas permite elegir y retirar textos aprobados. Los clientes infantiles
        // anteriores solo reordenan en plano, para evitar que descarten piezas al sincronizar.
        $canSelect = $teacher || array_key_exists('pages', $post);
        $allowedStories = $canSelect
            ? $this->db->query("SELECT id FROM stories WHERE status='approved'")->fetchAll(PDO::FETCH_COLUMN)
            : array_filter($issue['layout'], static fn (string $id): bool => !str_starts_with($id, 'widget-'));
        $remaining = array_fill_keys($allowedStories, true);
        $seen = [];
        $games = 0;
        // Conservar los dos juegos sin semilla solo si figuraban en una composición anterior.
        $legacy = array_intersect(['widget-maze', 'widget-sudoku'], $issue['layout']);
        foreach ($layout as $id) {
            if (!is_string($id) || isset($seen[$id])) {
                throw new RequestError('layout');
            }
            $seen[$id] = true;
            if ($id === 'widget-weather') {
                continue;
            }
            if (self::game($id) || in_array($id, $legacy, true)) {
                if (++$games > 12) {
                    throw new RequestError('layout');
                }
            } elseif (isset($remaining[$id])) {
                unset($remaining[$id]);
            } else {
                throw new RequestError('layout');
            }
        }
        if (!$canSelect && $remaining) {
            throw new RequestError('layout');
        }
        $this->db->prepare('UPDATE issue SET layout=?, page_sizes=?, version=version+1 WHERE id=?')
            ->execute([
                json_encode($layout, JSON_THROW_ON_ERROR),
                json_encode(array_map('count', $pages), JSON_THROW_ON_ERROR),
                $issue['id'],
            ]);
    }
}
