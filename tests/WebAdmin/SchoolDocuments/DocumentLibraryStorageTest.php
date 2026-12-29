<?php

declare(strict_types=1);

use App\Core\Accounts\Domain\AccountPrincipal;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Http\UploadedFile;
use App\Core\Routing\ModulePublicRouteDispatcher;
use App\Core\WebAdmin\SchoolDocuments\FamilyDocumentStore;
use App\Core\WebAdmin\SchoolDocuments\FamilySchoolDocuments;
use App\Core\WebAdmin\SchoolDocuments\PublishedSchoolDocuments;
use App\Core\WebAdmin\SchoolDocuments\SchoolDocumentStore;
use PHPUnit\Framework\TestCase;

final class DocumentLibraryStorageTest extends TestCase
{
    private string $root;
    private array $env;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/library-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/App/config/modules', 0700, true);
        mkdir($this->root . '/App/config/routes', 0700, true);
        mkdir($this->root . '/public', 0700, true);
        file_put_contents($this->root . '/App/config/langs.php', "<?php return ['es','eu'];");
        file_put_contents($this->root . '/App/config/routes/get.php', "<?php return ['es'=>[], 'eu'=>[]];");
        $this->env = ['RAIZ' => 'https://example.test', 'DEV_MODE' => '0',
            'LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT' => $this->root . '/shared/media'];
        $this->configure();
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    private function configure(bool $private = false, bool $public = true): void
    {
        $modules = ['liquidstack/webadmin' => '*'];
        $options = ['enabled' => true, 'public_library' => $public];
        if ($private) {
            $modules['liquidstack/accounts'] = '*';
            $options['private'] = ['permission' => 'portal', 'audiences' => true, 'levels' => ['hh']];
            $options['kinds'] = ['calendar', 'hh'];
            file_put_contents($this->root . '/App/config/accounts-access.php', "<?php return ['permissions'=>['portal'=>['label'=>'Portal']]];");
        }
        file_put_contents($this->root . '/composer.json', json_encode(['require' => $modules], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/App/config/modules/documents.php', '<?php return ' . var_export($options, true) . ';');
    }

    private function upload(string $comment = 'Test'): UploadedFile
    {
        $data = "%PDF-1.4\n% $comment\n";
        $table = "xref\n0 4\n0000000000 65535 f \n";
        $objects = ['/Type /Catalog /Pages 2 0 R', '/Type /Pages /Kids [3 0 R] /Count 1',
            '/Type /Page /Parent 2 0 R /MediaBox [0 0 200 200]'];
        foreach ($objects as $i => $body) {
            $table .= sprintf("%010d 00000 n \n", strlen($data));
            $data .= ($i + 1) . " 0 obj\n<< $body >>\nendobj\n";
        }
        $bytes = $data . $table . "trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n" . strlen($data) . "\n%%EOF\n";
        $file = $this->root . '/test-upload';
        file_put_contents($file, $bytes);
        clearstatcache(true, $file);
        return UploadedFile::fromTestInput(['name' => 'example.pdf', 'type' => 'application/pdf', 'tmp_name' => $file,
            'size' => strlen($bytes), 'error' => UPLOAD_ERR_OK]);
    }

    private function fields(?array $old = null): array
    {
        return ['year' => '2026', 'level' => 'general', 'type' => 'document', 'title_es' => 'Acta',
            'id' => $old['id'] ?? 'new', 'version' => $old['version'] ?? 'initial'];
    }

    private function deliver(string $url, string $method = 'GET'): ?Response
    {
        return ModulePublicRouteDispatcher::forProject($this->root, $this->env)
            ->dispatchBeforeLegacy(Request::fromInput(['REQUEST_METHOD' => $method, 'REQUEST_URI' => $url]));
    }

    public function testIndependentOptInPublicLibraryAndRevocableUrls(): void
    {
        self::assertTrue(PublishedSchoolDocuments::enabled($this->root));
        self::assertSame([], PublishedSchoolDocuments::kinds($this->root));
        self::assertNull(FamilyDocumentStore::forProject($this->root, $this->env));
        $store = FamilyDocumentStore::forPublicProject($this->root, $this->env);
        self::assertNotNull($store);
        self::assertSame([], PublishedSchoolDocuments::library($this->root, $this->env));
        self::assertDirectoryDoesNotExist($this->root . '/shared');
        self::assertTrue($store->publish(['placement' => 'fixed'] + $this->fields(), 1, $this->upload()));
        $record = $store->records()[0];
        $public = PublishedSchoolDocuments::library($this->root, $this->env)[0];
        self::assertEqualsCanonicalizing(['year', 'level', 'type', 'title', 'bytes', 'open', 'download', 'placement', 'date'], array_keys($public));
        self::assertSame('fixed', $public['placement']);
        self::assertSame('', $public['date']);
        self::assertSame($store->publicLinks($record)['open'], $public['open']);
        self::assertSame([], PublishedSchoolDocuments::years($this->root, $this->env));
        $first = $this->deliver($public['open']);
        self::assertSame(200, $first->status());
        self::assertSame($record['sha256'], hash('sha256', $first->body()));
        self::assertStringStartsWith('inline;', $first->headers()['Content-Disposition']);
        self::assertSame('no-store', $first->headers()['Cache-Control']);
        $head = $this->deliver($public['download'], 'HEAD');
        self::assertSame('', $head->body());
        self::assertSame((string) $record['bytes'], $head->headers()['Content-Length']);
        self::assertStringStartsWith('attachment;', $head->headers()['Content-Disposition']);
        $edit = ['placement' => 'dated', 'date' => '2024-02-29', 'title_eu' => 'Akta'] + $this->fields($record);
        self::assertTrue($store->publish($edit, 2, null, metadataOnly: true));
        self::assertFalse($store->publish($edit, 2, null, metadataOnly: true));
        self::assertSame(404, $this->deliver($public['open'])->status());
        $next = $store->records()[0];
        self::assertSame('2024-02-29', $next['date']);
        self::assertSame('Akta', $next['title']['eu']);
        self::assertSame($first->body(), $this->deliver($store->publicLinks($next)['download'])->body());
        $replace = $this->fields($next);
        unset($replace['title_es']);
        self::assertTrue($store->publish($replace, 2, $this->upload('Replacement')));
        $current = $store->records()[0];
        self::assertSame($next['title'], $current['title']);
        self::assertSame('2024-02-29', $current['date']);
        $url = $store->publicLinks($current)['open'];
        self::assertNotSame($first->body(), $this->deliver($url)->body());
        self::assertTrue($store->publish($this->fields($current), 2, null));
        self::assertSame(404, $this->deliver($url)->status());
        self::assertSame([], PublishedSchoolDocuments::library($this->root, $this->env));
    }

    public function testInvalidScopeOrDateCannotPublish(): void
    {
        $store = FamilyDocumentStore::forPublicProject($this->root, $this->env);
        foreach ([
            ['scope' => 'all'], ['scope' => 'keep'], ['categories' => []], ['audience' => []],
            ['level' => 'hh'], ['type' => 'timetable'], ['placement' => 'hidden'],
            ['placement' => 'dated'], ['placement' => 'dated', 'date' => '2026-02-29'],
            ['placement' => 'dated', 'date' => '01/02/2026'],
        ] as $invalid) {
            try {
                $store->publish($invalid + $this->fields(), 1, $this->upload());
                self::fail('Unexpected public document');
            } catch (InvalidArgumentException) {
                self::assertSame([], $store->records());
            }
        }
    }

    public function testMixedCollectionsDoNotShareIdsFilesOrAudience(): void
    {
        $this->configure(true);
        self::assertSame(['calendar'], array_keys(PublishedSchoolDocuments::kinds($this->root)));
        $shared = new SchoolDocumentStore($this->root, $this->env);
        $private = FamilyDocumentStore::forProject($this->root, $this->env);
        $public = FamilyDocumentStore::forPublicProject($this->root, $this->env);
        self::assertTrue($private->publish(['scope' => 'all'] + $this->fields(), 1, $this->upload('Private')));
        self::assertTrue($public->publish(['placement' => 'fixed'] + $this->fields(), 1, $this->upload('Public')));
        $inside = $private->records()[0];
        $outside = $public->records()[0];
        $open = $public->publicLinks($outside)['open'];
        $swapped = str_replace([$outside['id'], $outside['version']], [$inside['id'], $inside['version']], $open);
        self::assertSame(404, $this->deliver($swapped)->status());
        self::assertNull($private->publicPdf(2026, $inside['id'], $inside['version']));
        self::assertNull($public->resolve('school-2026-' . $inside['id'] . '-' . $inside['version'] . '-open'));
        $path = '/2026-' . $inside['id'] . '.json';
        $privateRoot = $shared->familyRoot(false);
        $publicRoot = $shared->libraryRoot(false);
        self::assertNotSame($privateRoot, $publicRoot);
        copy($privateRoot . $path, $publicRoot . $path);
        copy($privateRoot . '/files/' . $inside['version'] . '.pdf', $publicRoot . '/files/' . $inside['version'] . '.pdf');
        self::assertSame(404, $this->deliver($swapped)->status());
        self::assertCount(1, PublishedSchoolDocuments::library($this->root, $this->env));
        file_put_contents($publicRoot . '/files/' . $outside['version'] . '.pdf', str_repeat('x', $outside['bytes']));
        self::assertSame(503, $this->deliver($open)->status());
        $this->configure(true, false);
        self::assertNull(FamilyDocumentStore::forPublicProject($this->root, $this->env));
        self::assertSame([], PublishedSchoolDocuments::library($this->root, $this->env));
        self::assertSame(404, $this->deliver($open)->status());
    }

    public function testLegacyRecordsAndMetadataOnlyPreserveRestrictions(): void
    {
        $this->configure(true);
        $private = FamilyDocumentStore::forProject($this->root, $this->env);
        $member = new AccountPrincipal('fake', 'family@example.test', 'Member', ['portal']);
        self::assertTrue($private->publish(['scope' => 'all'] + $this->fields(), 1, $this->upload()));
        $row = $private->records()[0];
        $folder = (new SchoolDocumentStore($this->root, $this->env))->familyRoot(false);
        $path = $folder . '/2026-' . $row['id'] . '.json';
        unset($row['placement'], $row['date']);
        $row['saved'] = strtotime('2025-12-31 23:30:00 UTC');
        file_put_contents($path, json_encode($row, JSON_THROW_ON_ERROR));
        $view = FamilySchoolDocuments::all($this->root, $member, $this->env)[0];
        self::assertSame('dated', $view['placement']);
        self::assertSame('2026-01-01', $view['date']);
        $row['audience'] = ['categories' => ['c' . str_repeat('a', 32)],
            'grants' => [hash('sha256', 'fixture') => true], 'count' => 1];
        file_put_contents($path, json_encode($row, JSON_THROW_ON_ERROR));
        $edit = ['placement' => 'dated', 'date' => '2020-03-19', 'title_es' => 'Acta revisada'] + $this->fields($row);
        self::assertTrue($private->publish($edit, 2, null, metadataOnly: true));
        $updated = $private->records()[0];
        self::assertSame($row['audience'], $updated['audience']);
        self::assertSame($row['sha256'], $updated['sha256']);
        self::assertNotSame($row['version'], $updated['version']);
        self::assertSame('Acta revisada', $updated['title']['es']);
        self::assertSame([], FamilySchoolDocuments::all($this->root, $member, $this->env));
        self::assertTrue($private->publish(['scope' => 'all', 'placement' => 'fixed'] + $this->fields($updated), 2, null, true));
        $publicToMembers = FamilySchoolDocuments::all($this->root, $member, $this->env)[0];
        self::assertSame('2020-03-19', $publicToMembers['date']);
        self::assertSame('dated', $publicToMembers['placement']);
        self::assertSame('Acta revisada', $publicToMembers['title']['es']);
        self::assertSame([], PublishedSchoolDocuments::library($this->root, $this->env));
    }
}
