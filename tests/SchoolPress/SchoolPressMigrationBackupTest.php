<?php

declare(strict_types=1);

use App\Core\SchoolPress\Classroom;
use App\Core\SchoolPress\RequestError;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SchoolPressMigrationBackupTest extends TestCase
{
    private const IDENTITY = [
        'name' => 'Froga', 'shortName' => 'F', 'school' => 'Eskola', 'tagline' => 'Egunkaria', 'theme' => 'baserri',
    ];
    private string $dir;
    private Classroom $room;
    private PDO $db;
    private array $session = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/schoolpress-backup-' . bin2hex(random_bytes(12));
        mkdir($this->dir, 0700);
        $this->room = new Classroom($this->dir, self::IDENTITY);
        $this->room->request($this->session);
        $this->db = new PDO('sqlite:' . $this->dir . '/schoolpress.sqlite');
    }

    protected function tearDown(): void
    {
        unset($this->db, $this->room);
        (new Filesystem())->remove($this->dir);
    }

    private function useV1(): void
    {
        $this->db->exec("DROP TABLE story_inline_photos; DROP TABLE layout_turns; DROP TABLE spelling_languages;
            DROP TABLE album_topics; DROP TABLE published_book_indexes; DROP INDEX chapters_by_book;
            ALTER TABLE stories DROP COLUMN bookId; ALTER TABLE stories DROP COLUMN inlineImages; DROP TABLE books;
            DROP TABLE issue_photos; DROP TABLE story_photos; DROP TABLE photos;
            CREATE TABLE settings_v1 (id INTEGER PRIMARY KEY, access_open INTEGER NOT NULL);
            INSERT INTO settings_v1 SELECT id,access_open FROM settings;
            DROP TABLE settings; ALTER TABLE settings_v1 RENAME TO settings;
            INSERT INTO stories (id,owner,kind,title,lead,body,image,fastener)
                VALUES ('old','fox','news','Atzo','Hasiera','Testua','garden','tape');
            UPDATE identity SET logo_hash='sample', logo_webp=X'010203';
            PRAGMA user_version=1");
        $this->room = new Classroom($this->dir, self::IDENTITY);
    }

    private function snapshots(): array
    {
        return glob($this->dir . '/backups/v1-*', GLOB_ONLYDIR) ?: [];
    }

    private function rejectUpgrade(): void
    {
        try {
            $this->room->request($this->session);
            self::fail('Migration succeeded without a valid recovery copy.');
        } catch (RuntimeException $error) {
            self::assertSame('SchoolPress backup unavailable', $error->getMessage());
        }
        self::assertSame(1, $this->db->query('PRAGMA user_version')->fetchColumn());
        self::assertSame(0, $this->db->query("SELECT count(*) FROM sqlite_master WHERE name='photos'")->fetchColumn());
        self::assertSame('Atzo', $this->db->query('SELECT title FROM stories')->fetchColumn());
        self::assertSame([], glob($this->dir . '/backups/.pending-*') ?: []);
    }

    public function testOnlyFirstUpgradeCapturesContentAndLogoButNeverSessionsOrUnrelatedFiles(): void
    {
        self::assertDirectoryDoesNotExist($this->dir . '/backups');
        $this->useV1();
        file_put_contents($this->dir . '/weather.json', '{"daily":[]}');
        file_put_contents($this->dir . '/sess_test', 'private');
        file_put_contents($this->dir . '/other.txt', 'private');
        $this->room->publication(null);
        Classroom::pendingReviews($this->dir);
        self::assertDirectoryDoesNotExist($this->dir . '/backups');

        $this->room->request($this->session);
        self::assertSame(3, $this->db->query('PRAGMA user_version')->fetchColumn());
        self::assertCount(1, $this->snapshots());
        $path = $this->snapshots()[0];
        self::assertSame(['schoolpress.sqlite', 'weather.json'], array_values(array_diff(scandir($path), ['.', '..'])));
        self::assertSame('{"daily":[]}', file_get_contents($path . '/weather.json'));
        $copy = new PDO('sqlite:' . $path . '/schoolpress.sqlite');
        self::assertSame(1, $copy->query('PRAGMA user_version')->fetchColumn());
        self::assertSame('ok', $copy->query('PRAGMA integrity_check')->fetchColumn());
        self::assertSame('Atzo', $copy->query('SELECT title FROM stories')->fetchColumn());
        self::assertSame('010203', $copy->query('SELECT hex(logo_webp) FROM identity')->fetchColumn());
        self::assertSame(0, $copy->query("SELECT count(*) FROM sqlite_master WHERE name='photos'")->fetchColumn());
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame(0700, fileperms($path) & 0777);
            self::assertSame(0600, fileperms($path . '/schoolpress.sqlite') & 0777);
            self::assertSame(0600, fileperms($path . '/weather.json') & 0777);
        }
        unset($copy);
        $this->db->exec("UPDATE stories SET title = 'Gaur'");
        $this->room->request($this->session);
        self::assertSame([$path], $this->snapshots());
        $copy = new PDO('sqlite:' . $path . '/schoolpress.sqlite');
        self::assertSame('Atzo', $copy->query('SELECT title FROM stories')->fetchColumn());
    }

    public function testFailedRequestCanRetryWithoutReplacingOrMultiplyingBackups(): void
    {
        $this->useV1();
        try {
            $this->room->request($this->session, ['action' => 'login'], $this->session['csrf']);
            self::fail('The classroom is closed.');
        } catch (RequestError $error) {
            self::assertSame(401, $error->getCode());
        }
        self::assertSame(1, $this->db->query('PRAGMA user_version')->fetchColumn());
        self::assertCount(1, $this->snapshots());
        $path = $this->snapshots()[0];
        self::assertFileDoesNotExist($path . '/weather.json');
        $this->room->request($this->session);
        self::assertSame(3, $this->db->query('PRAGMA user_version')->fetchColumn());
        self::assertSame([$path], $this->snapshots());
        self::assertSame([], glob($this->dir . '/backups/.pending-*') ?: []);
    }

    public function testUnusableBackupDestinationLeavesSchemaAndDataUntouched(): void
    {
        $this->useV1();
        file_put_contents($this->dir . '/backups', 'preserve');
        $this->rejectUpgrade();
        self::assertSame('preserve', file_get_contents($this->dir . '/backups'));
    }

    public function testBrokenReferencesStopMigrationBeforeAnySchemaChange(): void
    {
        $this->useV1();
        $this->db->exec("PRAGMA foreign_keys=OFF; UPDATE stories SET owner='missing'");
        $this->rejectUpgrade();
        self::assertSame([], $this->snapshots());
    }

    public function testEarlierCopyCannotBeOverwrittenByANewMigration(): void
    {
        $this->useV1();
        mkdir($this->dir . '/backups', 0700);
        mkdir($this->dir . '/backups/v1-existing', 0700);
        file_put_contents($this->dir . '/backups/v1-existing/schoolpress.sqlite', 'preserve');
        $this->room->request($this->session);
        self::assertCount(2, $this->snapshots());
        self::assertSame('preserve', file_get_contents($this->dir . '/backups/v1-existing/schoolpress.sqlite'));
    }
}
