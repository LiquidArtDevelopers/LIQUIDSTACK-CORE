<?php

declare(strict_types=1);

use App\Core\Composer\ManagedFileSynchronizer;
use App\Core\Composer\ModuleProjectFileSynchronizer;
use App\Core\Modules\ModuleCatalog;
use App\Core\Modules\ModuleDefinition;
use App\Core\Modules\ModuleSelection;
use Composer\IO\BufferIO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CommerceScheduledDistributionTest extends TestCase
{
    private const PACKAGES = ['liquidstack/commerce', 'liquidstack/accounts'];
    private string $fixture;
    private string $project;
    private string $core;
    private Filesystem $fs;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->fixture = sys_get_temp_dir() . '/liquidstack-course-sync-' . bin2hex(random_bytes(8));
        $this->project = $this->fixture . '/project';
        $this->core = dirname(__DIR__, 2);
        $this->fs->mkdir($this->project);
        $this->fs->dumpFile($this->fixture . '/history.json', '{"schema":1,"files":[]}');
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->fixture);
    }

    private function sync(array $packages = self::PACKAGES, bool $standard = true): string
    {
        $io = new BufferIO();
        $catalog = ModuleCatalog::fromModulesRoot($this->core . '/modules');
        $selection = ModuleSelection::fromRequirementNames($catalog, $packages);
        $sync = new ManagedFileSynchronizer(
            $this->project,
            $this->core,
            $io,
            $this->fixture . '/history.json',
            $this->project . '/.liquidstack/core/managed-files.json'
        );
        (new ModuleProjectFileSynchronizer($this->project, $io))->queue($selection, $sync, $standard);
        self::assertSame([], $sync->blockers(), $io->getOutput());
        $sync->apply();
        return $io->getOutput();
    }

    private function courseEntries(): array
    {
        $module = ModuleDefinition::fromManifest($this->core . '/modules/commerce/module.json');
        return array_filter(
            $module->projectFiles(),
            static fn (array $file): bool => $file['group'] === 'module:commerce:commerce-scheduled'
        );
    }

    private function optIn(): void
    {
        // Composer must only check for a safe, regular file.
        $this->fs->dumpFile(
            $this->project . '/App/config/scheduled.php',
            '<?php throw new LogicException("Configuration was executed");'
        );
    }

    public function testTheWholeBundleRequiresAnExplicitOptInAccountsAndCommerce(): void
    {
        $files = $this->courseEntries();
        self::assertCount(27, $files);
        $this->sync();
        self::assertFileExists($this->project . '/App/controllers/sectionCommerceStock01.php');
        $this->optIn();
        $this->sync(['liquidstack/commerce']);
        $this->sync(['liquidstack/accounts']);
        $this->sync(self::PACKAGES, false);
        foreach ($files as $entry) {
            self::assertFileDoesNotExist($this->project . '/' . $entry['target']);
        }
        $this->sync();
        foreach ($files as $entry) {
            self::assertFileEquals(
                $this->core . '/modules/commerce/' . $entry['source'],
                $this->project . '/' . $entry['target']
            );
        }
    }

    public function testProjectSourcesSurviveActivationAndDeactivation(): void
    {
        $manual = $this->project . '/src/js/scheduled.js';
        $overlay = $this->project . '/src/scss/scheduled/_cart.scss';
        $this->fs->dumpFile($manual, '// local implementation');
        $this->optIn();
        $this->sync();
        self::assertStringEqualsFile($manual, '// local implementation');
        // A collision preserves the entire dependency group without mixing versions.
        self::assertFileDoesNotExist($overlay);
        $this->fs->remove($manual);
        $status = $this->sync();
        self::assertFileExists($overlay, $status);
        $this->fs->dumpFile($manual, '// local implementation');
        $this->fs->dumpFile($overlay, '.local { color: red; }');
        $this->sync();
        self::assertStringEqualsFile($overlay, '.local { color: red; }');
        $this->fs->remove($this->project . '/App/config/scheduled.php');
        $this->fs->remove($this->project . '/src/js/scheduled/payment.js');
        $this->sync();
        self::assertFileDoesNotExist($this->project . '/src/js/scheduled/payment.js');
        self::assertStringEqualsFile($manual, '// local implementation');
        self::assertStringEqualsFile($overlay, '.local { color: red; }');
    }

    public function testOptionalFileGroupCannotPublishOtherWorkersOrIncludes(): void
    {
        $manifest = json_decode(
            file_get_contents($this->core . '/modules/commerce/module.json'), true, 512, JSON_THROW_ON_ERROR
        );
        $key = array_key_first($this->courseEntries());
        foreach ([
            ['target' => 'App/includes/unrelated.php'],
            ['target' => 'public/assets/scheduled-push/another.js'],
            ['policy' => 'install_if_missing'],
            ['group' => 'commerce-resources'],
        ] as $override) {
            $invalid = $manifest;
            $invalid['project_files'][$key] = $override + $invalid['project_files'][$key];
            $path = $this->fixture . '/commerce/module.json';
            $this->fs->dumpFile($path, json_encode($invalid, JSON_THROW_ON_ERROR));
            try {
                ModuleDefinition::fromManifest($path);
                self::fail('Unsupported course entry was accepted');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('Cursos de Commerce', $error->getMessage());
            }
        }
    }
}
