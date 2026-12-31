<?php

declare(strict_types=1);

namespace App\Core\SchoolPress;

use PDO;
use RuntimeException;
use Throwable;

final class Classroom
{
    private const SCHEMA_VERSION = 3;
    private const PUPIL_IDLE_SECONDS = 900;

    // El primer idioma es el principal y siempre está disponible.
    private const AVAILABLE_LANGUAGES = ['eu', 'es'];
    // Las ilustraciones de las entrevistas son independientes de las cuentas y sus permisos.
    private const INTERVIEW_GUESTS = [
        'donkey', 'goat', 'hedgehog', 'pony', 'dog', 'duck',
        'pony-blue', // Compatibilidad con los borradores del primer selector.
        'fox', 'owl', 'badger', 'hare', 'bear', 'cat', 'eagle', 'sheep', 'cow', 'hen',
    ];

    private PDO $db;
    private Books $books;
    private AlbumTopics $album;
    private LayoutTurns $turns;
    private Issues $issues;
    private Identity $identity;
    private PupilAttempts $attempts;
    private EditorialAudit $audit;
    private PhotoAlbum $photos;

    public function __construct(
        private readonly string $dir,
        array $identity,
        private readonly ?array $teacher = null,
        ?\Closure $media = null
    ) {
        $this->db = new PDO('sqlite:' . $dir . '/schoolpress.sqlite', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->db->exec('PRAGMA busy_timeout = 3000');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->photos = new PhotoAlbum($this->db, $media);
        $this->books = new Books($this->db);
        $this->album = new AlbumTopics($this->db);
        $this->turns = new LayoutTurns($this->db);
        $this->issues = new Issues($this->db, $this->photos, $this->books);
        $this->identity = new Identity($this->db, $identity);
        $this->attempts = new PupilAttempts($this->db);
        $this->audit = new EditorialAudit($this->db);
    }

    /**
     * The panel must not install a classroom, take a write lock or read pupil content.
     * @return array{stories:int,issues:int}|null
     */
    public static function pendingReviews(string $dir): ?array
    {
        $db = self::readOnly($dir);
        if (!$db || !in_array((int) $db->query('PRAGMA user_version')->fetchColumn(), [1, 2, self::SCHEMA_VERSION], true)) return null;
        [$stories, $issues] = $db->query(
            "SELECT (SELECT COUNT(*) FROM stories WHERE status='sent'),
                    (SELECT COUNT(*) FROM issue WHERE status='review')"
        )->fetch(PDO::FETCH_NUM);
        return ['stories' => (int) $stories, 'issues' => (int) $issues];
    }

    /** @param list<string> $ids @return list<string> */
    public static function photosInUse(string $dir, array $ids): array
    {
        if (!$ids || !file_exists($dir . '/schoolpress.sqlite')) return [];
        $db = self::readOnly($dir);
        if (!$db) throw new RuntimeException('Photo usage unavailable');
        $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
        if ($version === 1) return []; // No album before v2. Never migrate on a media lookup.
        if (!in_array($version, [2, self::SCHEMA_VERSION], true)) throw new RuntimeException('Unexpected SchoolPress schema');
        $query = $db->prepare('SELECT substr(photo,7) FROM photos WHERE photo IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $query->execute(array_map(static fn(string $id): string => 'media:' . $id, $ids));
        return $query->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Catalog for optional modules. No installation or migration through a read-only request. */
    public static function selectedPhotos(string $dir, \Closure $media): array
    {
        $db = self::readOnly($dir);
        if (!$db || (int) $db->query('PRAGMA user_version')->fetchColumn() !== self::SCHEMA_VERSION) return [];
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $stories = [];
        return array_column((new PhotoAlbum($db, $media))->project($stories)['photos'], null, 'key');
    }

    private static function readOnly(string $dir): ?PDO
    {
        $file = $dir . '/schoolpress.sqlite';
        if (!is_file($file) || is_link($file)) return null;
        // SchoolPress uses SQLite's rollback journal (file header bytes 18–19).
        // Opening an externally converted WAL database may create -shm and -wal even in read-only mode.
        if (@file_get_contents($file, false, null, 18, 2) !== "\x01\x01") return null;

        return self::openReader($file);
    }

    private static function openReader(string $file): PDO
    {
        $flags = PHP_VERSION_ID >= 80400
            ? [\Pdo\Sqlite::ATTR_OPEN_FLAGS => \Pdo\Sqlite::OPEN_READONLY]
            : [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY];
        $db = new PDO('sqlite:' . $file, null, null, $flags + [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout = 100');
        return $db;
    }

    private function migrate(): void
    {
        $version = (int) $this->db->query('PRAGMA user_version')->fetchColumn();
        if ($version === self::SCHEMA_VERSION) return;
        if ($version === 0) {
            $this->install();
        } elseif ($version === 1 || $version === 2) {
            // BEGIN IMMEDIATE already excludes competing writers. Keep that lock
            // from the first read through the verified copy and the schema change.
            ClassroomMigrationBackup::beforeMigration($this->dir, self::openReader($this->dir . '/schoolpress.sqlite'), $version);
        } else {
            throw new RuntimeException('Unexpected SchoolPress schema');
        }
        if ($version < 2) $this->photos->install();
        $this->books->install();
        $this->album->install();
        $this->db->exec(<<<'SQL'
            ALTER TABLE photos ADD COLUMN grantId TEXT;
            UPDATE photos SET grantId=lower(hex(randomblob(16)));
            ALTER TABLE stories ADD COLUMN inlineImages TEXT;
            CREATE TABLE story_inline_photos (
                story_id TEXT NOT NULL REFERENCES stories(id) ON DELETE CASCADE,
                photo TEXT NOT NULL REFERENCES photos(photo) ON DELETE CASCADE, PRIMARY KEY(story_id, photo)
            );
            CREATE INDEX story_inline_photos_photo ON story_inline_photos(photo);
            CREATE TABLE layout_turns (
                issue INTEGER PRIMARY KEY REFERENCES issue(id) ON DELETE CASCADE,
                actor TEXT NOT NULL, owner TEXT NOT NULL, ticket TEXT NOT NULL, expires INTEGER NOT NULL
            );
            CREATE TABLE spelling_languages(code TEXT PRIMARY KEY);
            SQL);
        $this->db->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
    }

    private function install(): void
    {
        $this->db->exec(<<<'SQL'
            CREATE TABLE settings (
                id INTEGER PRIMARY KEY CHECK(id=1), access_open INTEGER NOT NULL CHECK(access_open IN (0,1))
            );
            INSERT INTO settings VALUES (1, 0);
            CREATE TABLE profiles (
                id TEXT PRIMARY KEY, password TEXT, enabled INTEGER NOT NULL DEFAULT 0,
                layoutAllowed INTEGER NOT NULL DEFAULT 0, epoch INTEGER NOT NULL DEFAULT 1,
                CHECK(enabled = 0 OR password IS NOT NULL)
            );
            CREATE TABLE stories (
                id TEXT PRIMARY KEY, owner TEXT NOT NULL REFERENCES profiles(id),
                kind TEXT NOT NULL, title TEXT NOT NULL, lead TEXT NOT NULL, body TEXT NOT NULL,
                image TEXT NOT NULL, fastener TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'draft',
                note TEXT NOT NULL DEFAULT '', version INTEGER NOT NULL DEFAULT 1,
                pairs TEXT, guest TEXT, farewell TEXT NOT NULL DEFAULT ''
            );
            CREATE TABLE extra_student_languages (code TEXT NOT NULL PRIMARY KEY);
            SQL);
        $insert = $this->db->prepare('INSERT INTO profiles (id) VALUES (?)');
        foreach (['fox','owl','badger','hare','bear','cat','eagle','sheep','cow','hen'] as $animal) {
            $insert->execute([$animal]);
        }
        $this->issues->install();
        $this->identity->install();
        $this->attempts->install();
        $this->audit->install();
    }

    private function accessOpen(): bool
    {
        return (bool) $this->db->query('SELECT access_open FROM settings WHERE id=1')->fetchColumn();
    }

    private function transaction(callable $work): array|RequestError
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $this->migrate();
            $result = $work();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /** Archivo y número público. No iniciar sesión ni bloquear escrituras si la base ya está actualizada. */
    public function publication(?int $number): array
    {
        $version = (int) $this->db->query('PRAGMA user_version')->fetchColumn();
        if (!in_array($version, [1, 2, self::SCHEMA_VERSION], true)) {
            $this->transaction(static fn (): array => []);
        }
        $this->db->beginTransaction();
        try {
            $publication = $this->issues->publication($number);
            $photos = [];
            if ($number !== null && $version >= 2) {
                $photos = $this->photos->project($publication['stories'], issueId: $publication['issue']['id'])['photos'];
            }
            if ($version === self::SCHEMA_VERSION) {
                $books = $this->books->published($publication['stories'] ?? null, $this->photos, $photos);
                if ($books) $publication['books'] = $books;
            }
            if ($number !== null || $photos) $publication['photos'] = $photos;
            $publication['identity'] = $this->identity->current();
            return $publication;
        } finally {
            $this->db->commit();
        }
    }

    /** El router sirve los bytes de la cabecera sin instalar el aula ni abrir sesión. */
    public function identityLogo(string $hash): ?string
    {
        return in_array((int) $this->db->query('PRAGMA user_version')->fetchColumn(), [1, 2, self::SCHEMA_VERSION], true)
            ? $this->identity->logo($hash)
            : null;
    }

    /** A public image requires an active publication. A private image requires a live classroom session. */
    public function photo(string $key, string $size, ?array $session): ?string
    {
        if (!in_array((int) $this->db->query('PRAGMA user_version')->fetchColumn(), [2, self::SCHEMA_VERSION], true)) return null;
        if ($session !== null && !$this->currentUser($session)) return null;
        return $this->photos->file($key, $size, $session === null);
    }

    private function currentUser(array $session): ?array
    {
        if ($this->teacher !== null) return ['id'=>'teacher','enabled'=>true,'epoch'=>1];
        $user = $this->profile($session['actor'] ?? '');
        return $user && $user['enabled'] && $user['epoch'] === ($session['epoch'] ?? null)
            && ($session['activeAt'] ?? 0) > time() - self::PUPIL_IDLE_SECONDS && $this->accessOpen() ? $user : null;
    }

    /** Lectura pasiva de una pestaña. Nunca renueva el acceso, cambia el número activo ni toma el turno. */
    public function watch(array $session, int $id, string $known): array
    {
        if ($id < 1) throw new RequestError('invalid');
        $this->db->beginTransaction();
        try {
            $user = $this->currentUser($session);
            if (!$user) throw new RequestError('expired', 401);
            if (!$this->teacher && !$user['layoutAllowed']) throw new RequestError('forbidden', 403);
            $sql = $this->db->prepare('SELECT version,status FROM issue WHERE id=?');
            $sql->execute([$id]);
            $issue = $sql->fetch();
            if (!$issue) throw new RequestError('invalid');
            $stamp = $issue['version'] . '-' . $this->turns->approvedStamp();
            $result = ['actor'=>$user['id'], 'turn'=>$this->turns->watch($id),'stamp'=>$stamp,'phase'=>$issue['status']];
            if ($stamp !== $known) {
                $state = $this->state($user,$id);
                $result['issue'] = $state['issue'];
                $result['pages'] = $state['pages'];
                $result['stories'] = [];
                foreach ($state['photos'] as &$photo) unset($photo['grantId']);
                unset($photo);
                foreach (['books','album','photos','photosRevision','photosUnavailable'] as $key) {
                    $result[$key] = $state[$key];
                }
                foreach ($state['stories'] as $story) {
                    if ($story['status'] !== 'approved') continue;
                    $story['note'] = '';
                    $result['stories'][] = $story;
                }
            }
            return $result;
        } finally {
            $this->db->commit();
        }
    }

    /** GET sin datos. Un POST comprueba permisos y versiones y aplica la acción en una sola transacción. */
    public function request(array &$session, ?array $post = null, string $csrf = '', bool $forPodcast = false): array
    {
        if ($post !== null && (!isset($session['csrf']) || !hash_equals($session['csrf'], $csrf))) {
            throw new RequestError('csrf', 403);
        }
        if (($post['action'] ?? null) === 'importStory') {
            $authorize = $this->teacher['canImportStory'] ?? null;
            if (!$authorize instanceof \Closure || $authorize() !== true) {
                throw new RequestError('forbidden', 403);
            }
        }
        $result = $this->transaction(function () use ($session, $post): array|RequestError {
            // El cierre se verifica dentro de la misma transacción que cada escritura.
            if ($post !== null && ($post['action'] ?? '') !== 'logout' && $this->teacher === null && !$this->accessOpen()) {
                throw new RequestError('expired', 401);
            }
            $user = $this->currentUser($session);
            $extra = [];
            $issueId = $session['issueId'] ?? null;
            if ($post !== null) {
                $action = $post['action'] ?? '';
                if ($this->teacher !== null && in_array($action, ['login','logout'], true)) {
                    throw new RequestError('forbidden', 403);
                } elseif ($action === 'login') {
                    $user = $this->profile($post['id'] ?? '');
                    $pin = $post['password'] ?? null;
                    if (!$user || !$user['enabled']) {
                        throw new RequestError('credentials', 401);
                    }
                    $wait = $this->attempts->retryAfter($user['id']);
                    if ($wait) return new RequestError('locked', 429, $wait);
                    if (!self::validPin($pin) || !password_verify($pin, $user['password'])) {
                        // Persistir el intento fallido antes de propagar el error.
                        $wait = $this->attempts->fail($user['id']);
                        return $wait ? new RequestError('locked', 429, $wait) : new RequestError('credentials', 401);
                    }
                    $this->attempts->reset($user['id']);
                } elseif ($action === 'logout') {
                    $user = null;
                } elseif ($user === null) {
                    if (!empty($session['actor'])) throw new RequestError('expired', 401);
                    throw new RequestError('forbidden', 403);
                } else {
                    if ($action === 'layoutTurn') {
                        if (!$this->teacher && !$user['layoutAllowed']) throw new RequestError('forbidden',403);
                        $extra['turn'] = $this->turns->change($post, $session['csrf'], $user['id']);
                        $issueId = $post['issueId'];
                    } else {
                        if (in_array($action, ['layout','submitIssue','editIssue'], true) && ($this->teacher || $user['layoutAllowed'])) {
                            $this->turns->ensure($post,$session['csrf'],$user['id']);
                        }
                        $extra = $this->change($user, $action, $post, $issueId);
                        if ($action === 'submitIssue') $this->turns->clear($issueId);
                    }
                    $this->audit->record($post, $issueId, $this->teacher, $user['id']);
                }
            }
            $rotate = $this->teacher === null && (($session['actor'] ?? null) !== ($user['id'] ?? null)
                || in_array($post['action'] ?? null, ['login', 'logout'], true));
            $token = $rotate ? bin2hex(random_bytes(24)) : ($session['csrf'] ?? bin2hex(random_bytes(24)));
            $response = $this->state($user, $rotate ? null : $issueId) + $extra + ['csrf' => $token];
            if (($post['action'] ?? '') === 'layoutTurn' && ($post['mode'] ?? '')==='release') return [$response,$session];
            return [$response, [
                'actor' => $user['id'] ?? null, 'epoch' => $user['epoch'] ?? null,
                'csrf' => $token, 'issueId' => $response['issue']['id'] ?? null, 'activeAt' => time(),
            ]];
        });
        if ($result instanceof RequestError) throw $result;
        [$response, $session] = $result;
        if (!$forPodcast && isset($response['photos'])) {
            foreach ($response['photos'] as &$photo) unset($photo['grantId']);
            unset($photo);
        }
        return $response;
    }

    private function profile(mixed $id): ?array
    {
        if (!is_string($id) || $id === '' || $id === 'teacher') {
            return null;
        }
        $stmt = $this->db->prepare('SELECT * FROM profiles WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    private function state(?array $user, ?int $issueId): array
    {
        $actor = $user['id'] ?? null;
        $role = match ($actor) {
            null => 'guest', 'teacher' => 'teacher', default => 'student',
        };
        $profiles = $this->db->query(
            "SELECT id, enabled, layoutAllowed FROM profiles WHERE id <> 'teacher' ORDER BY rowid"
        )->fetchAll();
        $locks = $this->teacher ? $this->attempts->locks() : [];
        foreach ($profiles as &$p) {
            $p['enabled'] = (bool) $p['enabled'];
            $p['layoutAllowed'] = (bool) $p['layoutAllowed'];
            if (isset($locks[$p['id']])) {
                $p['lockedUntil'] = gmdate('c', time() + $locks[$p['id']]);
            }
        }
        unset($p);
        $canLayout = $role === 'teacher' || !empty($user['layoutAllowed']);
        $edition = $canLayout
            ? $this->issues->selection($issueId)
            : ['layout' => [], 'pages' => [[]], 'layoutVersion' => 0];
        $stories = [];
        if ($canLayout) $edition['approvedStamp'] = $this->turns->approvedStamp();
        if ($user !== null) {
            $edition['books'] = $this->books->classroom($actor);
            // Nire lanak usa los propios. Para maquetar se suman los aprobados del equipo,
            // incluso sin colocar en una página, sin recuperar las correcciones privadas.
            $visible = $this->db->prepare(<<<'SQL'
                SELECT s.id, s.owner, s.kind, s.title, s.lead, s.body, s.image, s.fastener, s.status,
                       CASE WHEN :teacher OR s.owner=:actor THEN s.note ELSE '' END AS note,
                       s.version, s.pairs, s.guest, s.farewell, s.bookId, s.inlineImages, b.title AS bookTitle
                FROM stories s LEFT JOIN books b ON b.id=s.bookId
                WHERE :teacher OR s.owner=:actor OR (:layout AND s.status='approved')
                ORDER BY s.rowid DESC
                SQL);
            $visible->execute(['teacher'=>(int) ($role === 'teacher'), 'actor'=>$actor, 'layout'=>(int) $canLayout]);
            foreach ($visible as $story) {
                $stories[] = StoryContent::read($story);
            }
            $edition += $this->photos->project($stories, ($this->teacher['canManagePhotos'] ?? false) === true, books: $edition['books']);
            $edition['album'] = $this->album->current($edition['photos']);
        }
        $availableLanguages = self::AVAILABLE_LANGUAGES;
        $studentLanguages = $this->studentLanguages();
        if ($user) {
            $spelling = $this->db->query('SELECT code FROM spelling_languages')->fetchAll(PDO::FETCH_COLUMN);
            $edition['spellingLanguages'] = array_values(array_intersect($studentLanguages,$spelling));
        }
        $identity = $this->identity->current();
        if ($this->teacher) {
            $edition['audit'] = $this->audit->recent();
            $edition['storyPlacements'] = $this->issues->storyPlacements();
            $edition['failedAccess'] = $this->attempts->history();
        } elseif ($user) {
            $edition['idleSeconds'] = self::PUPIL_IDLE_SECONDS;
        }
        if (isset($edition['issue']) && $edition['issue']['status'] === 'draft') {
            $note = $this->audit->note($edition['issue']['id']);
            if ($note !== '') $edition['issue']['note'] = $note;
        }
        $accessOpen = $this->accessOpen();
        if ($role !== 'teacher') {
            $profiles = $accessOpen ? array_values(array_filter($profiles, static fn(array $p): bool => $p['enabled'])) : [];
        }
        return compact('accessOpen', 'role', 'actor', 'profiles', 'stories', 'availableLanguages', 'studentLanguages', 'identity') + $edition;
    }

    private function studentLanguages(): array
    {
        $extras = $this->db->query('SELECT code FROM extra_student_languages')->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_intersect(self::AVAILABLE_LANGUAGES, [self::AVAILABLE_LANGUAGES[0], ...$extras]));
    }

    private function change(array $user, mixed $action, array $post, ?int &$issueId): array
    {
        $teacher = $user['id'] === 'teacher';
        if ($teacher && $action === 'access') {
            if (!is_bool($post['open'] ?? null)) throw new RequestError('invalid');
            if ($post['open'] !== $this->accessOpen()) {
                $this->db->prepare('UPDATE settings SET access_open=? WHERE id=1')->execute([(int) $post['open']]);
                // Ninguna sesión anterior vuelve a servir al abrir de nuevo el aula.
                $this->db->exec('UPDATE profiles SET epoch=epoch+1');
                $this->db->exec("DELETE FROM layout_turns WHERE actor<>'teacher'");
            }
        } elseif ($teacher && $action === 'profile') {
            $this->changeProfile($post);
        } elseif ($teacher && $action === 'unlock') {
            $profile = $this->profile($post['id'] ?? '');
            if (!$profile) throw new RequestError('invalid');
            $this->attempts->reset($profile['id']);
        } elseif ($teacher && $action === 'identity') {
            $this->identity->change($post['identity'] ?? null);
        } elseif ($teacher && $action === 'photos') {
            if (($this->teacher['canManagePhotos'] ?? false) !== true) throw new RequestError('forbidden', 403);
            $this->photos->change($post);
            $this->album->selectionChanged();
        } elseif ($teacher && $action === 'album') {
            if (($this->teacher['canManagePhotos'] ?? false) !== true) throw new RequestError('forbidden', 403);
            $this->album->save($post);
        } elseif ($teacher && $action === 'languages') {
            $this->changeLanguages($post['studentLanguages'] ?? null);
            if (array_key_exists('spellingLanguages', $post)) {
                $codes = $post['spellingLanguages'];
                if (!is_array($codes) || !array_is_list($codes) || count($codes)>count($post['studentLanguages'])) {
                    throw new RequestError('invalid');
                }
                $this->db->exec('DELETE FROM spelling_languages');
                $store = $this->db->prepare('INSERT INTO spelling_languages VALUES (?)');
                $seen = [];
                foreach ($codes as $code) {
                    if (!in_array($code, $post['studentLanguages'], true) || isset($seen[$code])) {
                        throw new RequestError('invalid');
                    }
                    $store->execute([$code]);
                    $seen[$code] = true;
                }
            }
        } elseif ($teacher && $action === 'review') {
            $this->review($post);
        } elseif ($teacher && $action === 'deleteStory') {
            $this->deleteStory($post);
        } elseif ($teacher && $action === 'importStory') {
            return $this->importStory($post);
        } elseif (!$teacher && $action === 'save' && is_array($post['story'] ?? null)) {
            return $this->save($user['id'], $post['story']);
        } elseif (!$teacher && $action === 'submit') {
            $story = $this->story($post, $user['id'], 'sent');
            if ($story['status'] === 'sent') {
                return []; // La respuesta del envío anterior no llegó al navegador.
            }
            if (trim($story['title']) === '' || trim($story['body']) === '') {
                throw new RequestError('incomplete');
            }
            if ($story['kind'] === 'interview' && $story['pairs'] !== null) {
                $pairs = Interview::forReview(Interview::read($story));
                $story['body'] = Interview::body($pairs, $story['farewell']);
                $story['pairs'] = json_encode($pairs, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
            $this->db->prepare("UPDATE stories SET status='sent', body=?, pairs=?, version=version+1 WHERE id=?")
                ->execute([$story['body'], $story['pairs'], $story['id']]);
        } elseif (($teacher || $user['layoutAllowed']) && $action === 'orderChapters') {
            $this->books->order($post);
        } elseif ($teacher || $user['layoutAllowed']) {
            $issueId = $this->issues->change($post, $teacher, $this->studentLanguages());
        } else {
            throw new RequestError('forbidden', 403);
        }
        return [];
    }

    private function changeLanguages(mixed $languages): void
    {
        if (!is_array($languages) || !array_is_list($languages)
            || ($languages[0] ?? null) !== self::AVAILABLE_LANGUAGES[0]) {
            throw new RequestError('invalid');
        }
        $seen = [];
        foreach ($languages as $code) {
            if (!in_array($code, self::AVAILABLE_LANGUAGES, true) || isset($seen[$code])) {
                throw new RequestError('invalid');
            }
            $seen[$code] = true;
        }
        $this->db->exec('DELETE FROM extra_student_languages');
        $insert = $this->db->prepare('INSERT INTO extra_student_languages (code) VALUES (?)');
        foreach (array_slice($languages, 1) as $code) {
            $insert->execute([$code]);
        }
    }

    private static function validPin(mixed $pin): bool
    {
        return is_string($pin) && preg_match('/\A[0-9]{4}\z/', $pin) === 1;
    }

    private function changeProfile(array $post): void
    {
        $profile = $this->profile($post['id'] ?? null);
        if (!$profile || $profile['id'] === 'teacher' || !is_bool($post['enabled'] ?? null)) {
            throw new RequestError('invalid');
        }
        $layout = $post['layoutAllowed'] ?? (bool) $profile['layoutAllowed'];
        if (!is_bool($layout)) {
            throw new RequestError('invalid');
        }
        $pin = $post['password'] ?? '';
        $hash = $profile['password'];
        if ($pin !== '') {
            if (!self::validPin($pin)) {
                throw new RequestError('password');
            }
            $hash = password_hash($pin, PASSWORD_DEFAULT);
        }
        if ($post['enabled'] && $hash === null) {
            throw new RequestError('password');
        }
        // Desactivar o cambiar el PIN revoca también las sesiones abiertas en otras pestañas o equipos.
        if (!$post['enabled'] || $pin !== '') $this->attempts->reset($profile['id']);
        $this->db->prepare('UPDATE profiles SET enabled=?, layoutAllowed=?, password=?, epoch=epoch+? WHERE id=?')
            ->execute([(int) $post['enabled'], (int) $layout, $hash, (int) (!$post['enabled'] || $pin !== ''), $profile['id']]);
        if (!$post['enabled'] || !$layout || $pin !== '') $this->turns->forget($profile['id']);
    }

    private function deleteStory(array $post): void
    {
        if (($post['confirmed'] ?? null) !== true || !is_array($post['placements'] ?? null)) {
            throw new RequestError('invalid');
        }
        $id = self::text($post, 'id', 48);
        $stmt = $this->db->prepare('SELECT id,title,version,bookId FROM stories WHERE id=?');
        $stmt->execute([$id]);
        $story = $stmt->fetch();
        if (!$story || $story['version'] !== ($post['version'] ?? null)) {
            throw new RequestError('conflict', 409);
        }
        $this->issues->detachStory($id, $post['placements']);
        $this->audit->storyChange('deleteStory', $story, $this->teacher);
        // La FK elimina el vínculo de la foto, nunca el archivo ni su autorización en el álbum.
        $this->db->prepare('DELETE FROM stories WHERE id=?')->execute([$id]);
        if ($story['bookId'] !== null) $this->books->detach($story['bookId'], $id);
    }

    private function story(array $input, ?string $owner, ?string $retryStatus = null): array
    {
        $stmt = $this->db->prepare('SELECT * FROM stories WHERE id = ?');
        $stmt->execute([self::text($input, 'id', 48)]);
        $story = $stmt->fetch();
        if (!$story || ($owner !== null && $story['owner'] !== $owner)) {
            throw new RequestError('forbidden', 403);
        }
        $version = $input['version'] ?? null;
        if ($owner !== null && $story['status'] === $retryStatus && $version === $story['version'] - 1) {
            // Solo la versión inmediatamente posterior. save() coteja además todo el contenido.
            return $story;
        }
        if ($story['version'] !== $version) {
            throw new RequestError('conflict', 409);
        }
        $editable = $owner === null ? ['sent'] : ['draft', 'returned'];
        if (!in_array($story['status'], $editable, true)) {
            throw new RequestError('forbidden', 403);
        }
        return $story;
    }

    private static function text(array $data, string $key, int $limit): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || str_contains($value, "\0") || mb_strlen($value, 'UTF-8') > $limit) {
            throw new RequestError('invalid');
        }
        return $value;
    }

    /** Recuperar un trabajo anterior sin abrir el aula, usar una cuenta infantil ni aprobar el texto. */
    private function importStory(array $post): array
    {
        $owner = $post['owner'] ?? null;
        $data = $post['story'] ?? null;
        if (array_diff(array_keys($post), ['action', 'owner', 'story', 'note']) || !$this->profile($owner)
            || !is_array($data) || !in_array($data['kind'] ?? null, ['news', 'interview'], true)) {
            throw new RequestError('invalid');
        }
        $interview = $data['kind'] === 'interview';
        $fields = ['createId', 'kind', 'title', 'lead', 'fastener', 'image', 'body'];
        if ($interview) {
            array_push($fields, 'pairs', 'guest', 'farewell');
        }
        if (array_diff(array_keys($data), $fields) || !is_string($data['image'] ?? null)) {
            throw new RequestError('invalid');
        }
        if ($data['image'] !== '' && !PhotoAlbum::isIllustration($data['image'])) {
            throw new RequestError('photos');
        }
        $note = array_key_exists('note', $post) ? trim(self::text($post, 'note', 1000)) : '';
        if (array_key_exists('note', $post) && !preg_match('/\S/u', $note)) {
            throw new RequestError('note');
        }
        $status = $note === '' ? 'sent' : 'returned';
        if ($interview) {
            $pairs = Interview::draft($data['pairs'] ?? null);
            if (count(Interview::forReview($pairs)) !== count($pairs)) {
                throw new RequestError('incomplete');
            }
            // El orden de las claves de cada pareja no cambia la identidad de un reintento.
            $data['pairs'] = array_map(static fn(array $p): array =>
                ['question'=>$p['question'], 'answer'=>$p['answer']], $pairs);
        }
        $values = $this->storyValues($data, null);
        if (!preg_match('/\S/u', $data['title']) || !preg_match('/\S/u', $values[3])) {
            throw new RequestError('incomplete');
        }
        if ($interview && array_key_exists('body', $data) && $data['body'] !== $values[3]) {
            throw new RequestError('invalid');
        }
        $id = $this->creationId('import', $owner, $data['createId'] ?? null);
        $lookup = $this->db->prepare('SELECT * FROM stories WHERE id=?');
        $lookup->execute([$id]);
        $existing = $lookup->fetch();
        if ($existing) {
            if ($existing['owner'] !== $owner || $existing['version'] !== 1
                || $existing['status'] !== $status || $existing['note'] !== $note) {
                throw new RequestError('conflict', 409);
            }
            self::confirmRetry($existing, $values);
            return ['savedId'=>$id, 'imported'=>false];
        }
        $this->insertStory($id, $owner, $values, $status, $note);
        $this->audit->storyChange('importStory', [
            'id'=>$id, 'title'=>$data['title'], 'version'=>1, 'note'=>$note,
        ], $this->teacher);
        return ['savedId'=>$id, 'imported'=>true];
    }

    private function creationId(string $source, string $owner, mixed $createId): string
    {
        if (!is_string($createId) || !preg_match('/\A[0-9a-f]{32}\z/', $createId)) {
            throw new RequestError('invalid');
        }
        $id = substr(hash('sha256', 'schoolpress:' . $source . ':' . $owner . ':' . $createId), 0, 24);
        if ($this->audit->wasDeleted($id)) {
            throw new RequestError('conflict', 409);
        }
        return $id;
    }

    private function insertStory(string $id, string $owner, array $values, string $status = 'draft', string $note = ''): void
    {
        $this->db->prepare(
            'INSERT INTO stories (kind, title, lead, body, pairs, guest, farewell, image, fastener, bookId, inlineImages, id, owner, status, note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([...$values, $id, $owner, $status, $note]);
    }

    private function storyValues(array $data, ?array $previous, bool $retry = false): array
    {
        if (!in_array($data['kind'] ?? null, ['news', 'interview', 'culture', 'chapter'], true)
            || ($previous && $data['kind'] !== $previous['kind'])
            || !is_string($data['image'] ?? null)
            || !in_array($data['fastener'] ?? null, ['tape', 'peg', 'pin', 'stitch'], true)) {
            throw new RequestError('invalid');
        }
        $guest = null;
        $farewell = '';
        if ($data['kind'] === 'interview') {
            $guest = array_key_exists('guest', $data) ? $data['guest'] : ($previous['guest'] ?? 'donkey');
            if (!in_array($guest, self::INTERVIEW_GUESTS, true)) {
                throw new RequestError('invalid');
            }
            $previousFarewell = $previous['farewell'] ?? '';
            $farewell = array_key_exists('farewell', $data) ? self::text($data, 'farewell', 6000) : $previousFarewell;
            if (!array_key_exists('pairs', $data)) {
                if (isset($previous['pairs']) && ($data['body'] ?? null) === $previous['body']) {
                    // Clientes anteriores que solo han cambiado el título o la imagen.
                    $data['pairs'] = Interview::read($previous);
                } elseif ($previousFarewell !== '' || $farewell !== '') {
                    $data['pairs'] = Interview::legacyPairs($data['body'] ?? null, $previousFarewell, $farewell);
                }
            }
        }
        $pairsJson = null;
        if ($data['kind'] === 'interview' && array_key_exists('pairs', $data)) {
            // Si el texto heredado tenía más de 50 parejas, permitir conservarlas sin añadir otras.
            $limit = Interview::MAX_PAIRS;
            if (($previous['kind'] ?? '') === 'interview') {
                $limit = max($limit, count(Interview::read($previous)));
            }
            $pairs = Interview::draft($data['pairs'], $limit, $farewell);
            $body = Interview::body($pairs, $farewell);
            $pairsJson = json_encode($pairs, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } else {
            $body = self::text($data, 'body', 6000);
        }
        $bookId = $data['kind'] === 'chapter' ? $this->books->forChapter($data, $previous, $retry) : null;
        $images = null;
        if (in_array($data['kind'], ['culture','chapter'], true)) {
            if ($previous && (!array_key_exists('inlineImages', $data) || ($data['keepInline'] ?? false) === true)) {
                $images = $previous['inlineImages'];
            } else {
                $images = StoryContent::images($data['inlineImages'] ?? [], $body);
            }
        }
        return [
            $data['kind'], self::text($data, 'title', 140), self::text($data, 'lead', 500),
            $body, $pairsJson, $guest, $farewell, $data['image'], $data['fastener'], $bookId, $images,
        ];
    }

    private function save(string $owner, array $data): array
    {
        $id = self::text($data, 'id', 48);
        $previous = $id === '' ? null : $this->story($data, $owner, 'draft');
        $keepPhoto = $previous && ($data['image'] ?? null) === '' && ($data['keepPhoto'] ?? false) === true
            && PhotoAlbum::valid($previous['image']);
        if ($keepPhoto) {
            // Media was unavailable in the editor. Save only the text, without granting a new link.
            $data['image'] = $previous['image'];
        }
        if (!$keepPhoto) $this->photos->validate($data['image'], $previous);
        if ($previous !== null && $previous['version'] !== $data['version']) {
            self::confirmRetry($previous, $this->storyValues($data, $previous, true));
            return ['savedId'=>$id, 'bookId'=>$previous['bookId']];
        }
        if ($id === '') {
            if (($data['version'] ?? null) !== 0) {
                throw new RequestError('invalid');
            }
            if (array_key_exists('createId', $data)) {
                // Una clave aleatoria por borrador y perfil. La transacción ya serializa los INSERT.
                $id = $this->creationId('story', $owner, $data['createId']);
                $lookup = $this->db->prepare('SELECT * FROM stories WHERE id=?');
                $lookup->execute([$id]);
                $existing = $lookup->fetch();
                if ($existing !== false) {
                    if ($existing['owner'] !== $owner || $existing['status'] !== 'draft' || $existing['version'] !== 1) {
                        throw new RequestError('conflict', 409);
                    }
                    self::confirmRetry($existing, $this->storyValues($data, $existing, true));
                    return ['savedId'=>$id, 'bookId'=>$existing['bookId']];
                }
            } else {
                $id = bin2hex(random_bytes(12));
            }
            $values = $this->storyValues($data, $previous);
            $this->insertStory($id, $owner, $values);
        } else {
            $values = $this->storyValues($data, $previous);
            $this->db->prepare(
                "UPDATE stories SET kind=?, title=?, lead=?, body=?, pairs=?, guest=?, farewell=?, image=?, fastener=?, bookId=?, inlineImages=?, status='draft',
                 version=version+1 WHERE id=?"
            )->execute([...$values, $id]);
        }
        if (!$keepPhoto) $this->photos->attach($id, $data['image']);
        if (!$previous || (array_key_exists('inlineImages', $data) && ($data['keepInline'] ?? false) !== true)) {
            $this->photos->attachInline($id, $values[10]);
        }
        return ['savedId'=>$id, 'bookId'=>$values[9]];
    }

    private static function confirmRetry(array $row, array $values): void
    {
        if ([$row['kind'], $row['title'], $row['lead'], $row['body'], $row['pairs'], $row['guest'],
            $row['farewell'], $row['image'], $row['fastener'], $row['bookId'], $row['inlineImages']] !== $values) {
            throw new RequestError('conflict', 409);
        }
    }

    private function review(array $post): void
    {
        $story = $this->story($post, null);
        if (!is_bool($post['approve'] ?? null)) {
            throw new RequestError('invalid');
        }
        $note = trim(self::text($post, 'note', 1000));
        if (!$post['approve'] && $note === '') {
            throw new RequestError('note');
        }
        $this->db->prepare('UPDATE stories SET status=?, note=?, version=version+1 WHERE id=?')
            ->execute([$post['approve'] ? 'approved' : 'returned', $note, $story['id']]);
        if ($post['approve'] && $story['kind'] === 'chapter') {
            $this->books->approve($story['bookId'], $story['id']);
        }
    }
}
