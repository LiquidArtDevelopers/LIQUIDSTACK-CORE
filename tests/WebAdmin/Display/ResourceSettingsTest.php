<?php

declare(strict_types=1);

use App\Core\WebAdmin\Display\ResourceSettings;
use PHPUnit\Framework\TestCase;

final class ResourceSettingsTest extends TestCase
{
    private string $root;
    private array $env;
    private array $files;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', sys_get_temp_dir()) . '/display-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/App/config', 0700, true);
        $this->env = ['LIQUIDSTACK_WEBADMIN_SCHOOL_DOCUMENTS_ROOT' => $this->root . '/data'];
        $manifest = [
            'categories' => ['minutes' => 'Minutes', 'annual' => 'Annual'],
            'documents' => [
                ['path' => '/en/', 'id' => 'news', 'source' => 'public', 'categories' => ['annual']],
                ['path' => '/en/', 'id' => 'list', 'source' => 'public', 'placement' => 'dated'],
                ['path' => '/members/', 'id' => 'news', 'source' => 'private', 'placement' => 'fixed'],
            ],
        ];
        file_put_contents($this->root . '/App/config/webadmin-resources.php', '<?php return ' . var_export($manifest, true) . ';');
        $this->files = [
            ['id' => 'a', 'source' => 'public', 'placement' => 'fixed', 'categories' => ['annual']],
            ['id' => 'b', 'source' => 'public', 'placement' => 'dated', 'categories' => ['minutes']],
            ['id' => 'c', 'source' => 'private', 'placement' => 'fixed', 'categories' => ['annual']],
            ['id' => 'd', 'placement' => 'fixed', 'categories' => ['annual']],
        ];
    }

    protected function tearDown(): void
    {
        unlink($this->root . '/App/config/webadmin-resources.php');
        rmdir($this->root . '/App/config');
        rmdir($this->root . '/App');
        if (is_dir($this->root . '/data')) {
            foreach (['.webadmin-display.json', '.webadmin-display.json.lock'] as $name) {
                if (is_file($this->root . '/data/' . $name)) unlink($this->root . '/data/' . $name);
            }
            rmdir($this->root . '/data');
        }
        rmdir($this->root);
    }

    private function ids(string $path = '/en', string $id = 'news', string $source = 'public'): array
    {
        return array_column(ResourceSettings::documents($this->root, $path, $id, $source, $this->files, $this->env), 'id');
    }

    public function testSourceCannotBeSwitchedOrSuppliedByEditor(): void
    {
        self::assertSame(['a'], $this->ids());
        self::assertSame(['b'], $this->ids('/en/', 'list'));
        self::assertSame([], $this->ids('/en/', 'news', 'private'));
        self::assertSame([], $this->ids('/members/'));
        self::assertSame(['c'], $this->ids('/members/', 'news', 'private'));
        self::assertSame([], $this->ids('/other/'));
        $settings = new ResourceSettings($this->root, $this->env);
        $key = array_key_first($settings->rows('documents'));
        $data = ['mode' => 'all', 'source' => 'private', 'placement' => 'all', 'visible' => true];
        $settings->save('documents', $key, $data, $settings->version(), []);
        self::assertSame(['a','b'], $this->ids());
        $settings->save('documents', $key, ['mode' => 'file', 'file' => 'a'] + $data, $settings->version(), [], ['a','b']);
        self::assertSame(['a'], $this->ids());
        $settings->save('documents', $key, ['visible' => false] + $data, $settings->version(), []);
        self::assertSame([], $this->ids());
        self::assertSame(['b'], $this->ids('/en', 'list'));
        $this->expectException(InvalidArgumentException::class);
        $settings->save('documents', $key, ['mode' => 'file', 'file' => 'c'] + $data, $settings->version(), [], ['a','b']);
    }

    public function testLabelsPersistAndConflictingWritersCannotUndoChanges(): void
    {
        $settings = new ResourceSettings($this->root, $this->env);
        $stale = new ResourceSettings($this->root, $this->env);
        $settings->category('annual', 'Anuales', $settings->version());
        $settings->category('rules', 'Normativa', $settings->version());
        self::assertSame(['minutes'=>'Minutes','annual'=>'Anuales','rules'=>'Normativa'],
            ResourceSettings::documentCategories($this->root, $this->env));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('display.conflict');
        $stale->category('rules', 'Old', $stale->version());
    }

    public function testEmptyFilterCannotAccidentallyDisplayEverything(): void
    {
        $settings = new ResourceSettings($this->root, $this->env);
        $key = array_key_first($settings->rows('documents'));
        $this->expectException(InvalidArgumentException::class);
        $settings->save('documents', $key, ['mode'=>'categories','categories'=>[], 'placement'=>'all', 'visible'=>true],
            $settings->version(), ['minutes', 'annual']);
    }

    public function testBrokenSettingsDoNotBroadenAccess(): void
    {
        mkdir($this->root . '/data', 0700);
        file_put_contents($this->root . '/data/.webadmin-display.json', '{');
        self::assertSame([], $this->ids());
        self::assertFalse(ResourceSettings::calendar($this->root, '/en/', 'news', $this->env)['visible']);
    }
}
