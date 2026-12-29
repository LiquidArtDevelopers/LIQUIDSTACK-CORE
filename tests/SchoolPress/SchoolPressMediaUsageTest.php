<?php

declare(strict_types=1);

use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\SchoolPress\SchoolPressMediaUsage;
use App\Core\WebAdmin\Media\MediaException;
use App\Core\WebAdmin\Media\Usage\MediaDeletionReferenceGate;
use App\Core\WebAdmin\Media\Usage\MediaUsageProviderRegistry;
use App\Core\WebAdmin\Media\Usage\MediaUsageProviderRegistryFactory;
use App\Core\WebAdmin\Media\Usage\MediaUsageStatus;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class SchoolPressMediaUsageTest extends TestCase
{
    private const ONE = 'dee5cd65-48fe-4198-98cb-40de1ffe08aa';
    private const TWO = 'dee5cd65-48fe-4198-98cb-40de1ffe08bb';
    private string $root;
    private string $file;
    private ModuleRuntimeContext $ctx;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/schoolpress-usage-' . bin2hex(random_bytes(10));
        $project = $this->root . '/project';
        mkdir($project . '/App/config', 0700, true);
        file_put_contents($project . '/composer.json', '{"require":{"liquidstack/webadmin":"*"}}');
        $this->ctx = new ModuleRuntimeContext($project, ['LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'=>$this->root . '/media']);
        $this->file = $this->root . '/schoolpress/schoolpress.sqlite';
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    private function registry(): MediaUsageProviderRegistry
    {
        return (new MediaUsageProviderRegistryFactory())->create(
            new PDO('sqlite::memory:'), ModuleRegistry::forProject($this->ctx->projectRoot()),
            MigrationScopeCollection::fromTablePrefixes(['webadmin'=>'ls_webadmin_']), $this->ctx
        );
    }

    public function testAnAlbumSelectionAloneBlocksQuarantineAndRemovalReleasesIt(): void
    {
        mkdir(dirname($this->file));
        $db = new PDO('sqlite:' . $this->file);
        $db->exec('CREATE TABLE photos (photo TEXT PRIMARY KEY); PRAGMA user_version=2');
        $db->prepare('INSERT INTO photos VALUES (?)')->execute(['media:' . self::ONE]);
        $before = hash_file('sha256', $this->file);
        self::assertNotSame(MediaUsageStatus::Used, $this->registry()->statuses([self::ONE])[self::ONE]);
        file_put_contents($this->ctx->projectRoot() . '/App/config/schoolpress.php', '<?php throw new LogicException("do not load the studio");');
        self::assertSame(MediaUsageStatus::Used, $this->registry()->statuses([self::ONE])[self::ONE]);
        $registry = new MediaUsageProviderRegistry([new SchoolPressMediaUsage($this->ctx)]);
        $gate = new MediaDeletionReferenceGate($registry);
        self::assertSame([self::ONE=>MediaUsageStatus::Used, self::TWO=>MediaUsageStatus::Unused],
            $registry->statuses([self::ONE,self::TWO]));
        try {
            $gate->assertUnreferenced(self::ONE);
            self::fail('SchoolPress album must prevent quarantine');
        } catch (MediaException $e) {
            self::assertSame('webadmin.media.delete_asset_in_use', $e->issueCode());
        }
        self::assertSame($before, hash_file('sha256', $this->file));
        $db->exec('DELETE FROM photos');
        $gate->assertUnreferenced(self::ONE);
        self::assertSame(MediaUsageStatus::Unused, $registry->statuses([self::ONE])[self::ONE]);
    }

    public function testNoInstallationOrMigrationAndUnreadableUsageIsNotPermissionToDelete(): void
    {
        $registry = new MediaUsageProviderRegistry([new SchoolPressMediaUsage($this->ctx)]);
        self::assertSame(MediaUsageStatus::Unused, $registry->statuses([self::ONE])[self::ONE]);
        self::assertDirectoryDoesNotExist(dirname($this->file));
        mkdir(dirname($this->file));
        $db = new PDO('sqlite:' . $this->file);
        $db->exec('PRAGMA user_version=1');
        self::assertSame(MediaUsageStatus::Unused, $registry->statuses([self::ONE])[self::ONE]);
        self::assertSame(1, $db->query('PRAGMA user_version')->fetchColumn());
        $db->exec('PRAGMA user_version=9');
        self::assertSame(MediaUsageStatus::Unknown, $registry->statuses([self::ONE])[self::ONE]);
        try {
            (new MediaDeletionReferenceGate($registry))->assertUnreferenced(self::ONE);
            self::fail('Unknown schema must block deletion');
        } catch (MediaException $e) {
            self::assertSame('webadmin.media.delete_usage_unavailable', $e->issueCode());
        }
        $db->exec('PRAGMA user_version=1');
        self::assertSame(MediaUsageStatus::Unused, $registry->statuses([self::ONE])[self::ONE]);
    }
}
