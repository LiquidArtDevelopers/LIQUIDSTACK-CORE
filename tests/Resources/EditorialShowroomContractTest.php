<?php

declare(strict_types=1);

use App\Core\Composer\ManagedFileRegistry;
use App\Core\Support\Paths;
use PHPUnit\Framework\TestCase;
use function App\Core\Support\controller;

final class EditorialShowroomContractTest extends TestCase
{
    private const DEMOS = [
        'heroes' => ['heroSports01' => 'header'],
        'common' => ['footerClub01' => 'div'],
        'modules-sections' => [
            'sectionEditorial01' => 'section',
            'moduleEditorialBody01' => 'div',
            'moduleImageGrid01' => 'div',
            'moduleContacts01' => 'div',
            'moduleMap01' => 'div',
            'moduleSportsFixtures01' => 'div',
            'sectionEventAgenda01' => 'section',
            'moduleEditorialTable01' => 'div',
            'sectionDocumentLibrary01' => 'section',
        ],
        'forms-interactive' => ['moduleBirthCategory01' => 'div'],
    ];

    private string $previousRoot;
    private array $previousEnvironment;
    private array $previousGlobals = [];

    protected function setUp(): void
    {
        $this->previousRoot = Paths::projectRoot();
        Paths::setProjectRoot(dirname(__DIR__, 2) . '/stubs');
        $this->previousEnvironment = $_ENV;
        $_ENV['RAIZ'] = '/';
        $_ENV['DEV_MODE'] = 'false';
    }

    protected function tearDown(): void
    {
        foreach ($this->previousGlobals as $key => [$existed, $value]) {
            if ($existed) {
                $GLOBALS[$key] = $value;
            } else {
                unset($GLOBALS[$key]);
            }
        }
        Paths::setProjectRoot($this->previousRoot);
        $_ENV = $this->previousEnvironment;
    }

    private function loadCatalog(string $language): object
    {
        $file = Paths::appPath() . "/config/languages/templates/{$language}.json";
        $catalog = json_decode((string) file_get_contents($file), false, 512, JSON_THROW_ON_ERROR);
        foreach ($catalog as $key => $value) {
            $this->previousGlobals[$key] ??= [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
            $GLOBALS[$key] = $value;
        }
        return $catalog;
    }

    private function showroom(string $category, string $showroomLanguage): DOMXPath
    {
        ob_start();
        try {
            require Paths::appPath() . "/views/showroom/_{$category}.php";
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body>' . $html . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        return new DOMXPath($document);
    }

    public function testViewerPreservesNativeLinksAndHandlesOneOrManyPhotos(): void
    {
        $this->loadCatalog('es');
        $single = controller('moduleImageGrid01', 1, ['items' => 1]);
        self::assertStringContainsString('data-grid-image-link', $single);
        self::assertStringContainsString('data-grid-next hidden', $single);
        self::assertStringNotContainsString('data-inline-group', $single);
        $plain = controller('moduleImageGrid01', 1, ['items' => 1, 'viewer' => false]);
        self::assertStringContainsString('data-grid-image-link', $plain);
        self::assertStringNotContainsString('<dialog', $plain);
        $destination = controller('moduleImageGrid01', 0, ['items' => 1, 'link_mode' => 'destination']);
        self::assertStringContainsString('moduleImageGrid01_00_a_link', $destination);
        self::assertStringNotContainsString('<dialog', $destination);
        foreach (range('d', 'z') as $letter) {
            $key = "moduleImageGrid01_01_{$letter}_img";
            $this->previousGlobals[$key] ??= [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
            $GLOBALS[$key] = clone $GLOBALS['moduleImageGrid01_01_a_img'];
        }
        $many = controller('moduleImageGrid01', 1, ['items' => 26]);
        self::assertSame(26, substr_count($many, 'data-grid-image-link'));
        self::assertSame(1, substr_count($many, '<dialog'));
        self::assertStringNotContainsString('data-grid-next hidden', $many);
    }

    public function testOnlyAnExplicitDownloadPreservesTheUnprefixedFilePath(): void
    {
        $this->loadCatalog('eu');
        $_ENV['RAIZ'] = 'https://example.test';
        $this->previousGlobals['lang'] ??= [array_key_exists('lang', $GLOBALS), $GLOBALS['lang'] ?? null];
        $GLOBALS['lang'] = 'eu';
        $GLOBALS['moduleButtonType02_00_cta_link']->href = '/media/plan.png';
        $download = controller('moduleButtonType02', 0, ['download' => true]);
        self::assertStringContainsString('href="https://example.test/media/plan.png"', $download);
        self::assertStringContainsString(' download', $download);
        $regular = controller('moduleButtonType02', 0, ['{download}' => ' download onclick="bad"']);
        self::assertStringNotContainsString(' download', $regular);
        self::assertStringNotContainsString('onclick', $regular);
    }

    public function testTheActualDemosRenderEditableLocalizedResourcesInEachCatalog(): void
    {
        $_ENV['DEV_MODE'] = 'true';
        foreach (['es', 'eu', 'en'] as $language) {
            $catalog = $this->loadCatalog($language);
            foreach (self::DEMOS as $category => $resources) {
                $xpath = $this->showroom($category, $language);
                foreach ($resources as $name => $tag) {
                    $roots = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' {$name} ')]");
                    self::assertGreaterThan(0, $roots->length, "{$language} {$name}");
                    foreach ($roots as $root) {
                        self::assertSame($tag, $root->nodeName, $name);
                        $bindings = $xpath->query('descendant-or-self::*[@data-lang]', $root);
                        self::assertGreaterThan(0, $bindings->length, $name);
                        foreach ($bindings as $binding) {
                            $key = $binding->getAttribute('data-lang');
                            self::assertObjectHasProperty($key, $catalog, "{$language} {$name} {$key}");
                        }
                    }
                }
            }
        }
    }

    public function testMediaDocumentsAndStructuredFieldsAreBoundToTheirRealOwners(): void
    {
        $_ENV['DEV_MODE'] = 'true';
        $this->loadCatalog('es');
        $requirements = [
            'heroes' => [
                '//header[@data-inline-background-image-key="heroSports01_00_img"]//img[@data-lang="heroSports01_00_img"]',
                '//video[@poster]//source[@data-lang="heroSports01_01_video_mp4"]',
                '//video/source[@data-lang="heroSports01_01_video_webm"]',
                '//video[@data-hero-curtain and @data-hero-curtain-mobile and @data-hero-curtain-stagger]',
                '//*[@data-lang="heroSports01_01_video_pause"]',
            ],
            'common' => [
                '//img[@data-lang="footerClub01_10_sponsor_a_img"]',
                '//img[@data-lang="footerClub01_10_nav_a_a_img"]',
            ],
            'modules-sections' => [
                '//a[@data-lang="moduleImageGrid01_00_a_link"]//img[@data-lang="moduleImageGrid01_00_a_img"]',
                '//a[@data-grid-image-link]/img[@data-lang="moduleImageGrid01_01_a_img"]',
                '//dialog[@class="moduleImageGrid01-viewer"]//button[@data-grid-close]/span[@data-lang="moduleImageGrid01_viewer_close"]',
                '//iframe[@data-lang="moduleMap01_10_map"][@title]',
                '//*[@data-lang="moduleEditorialBody01_00_body"][@data-inline-field-meta]',
                '//*[@data-lang="moduleEditorialTable01_00_table"][@data-inline-field-meta][@tabindex="0"]//table/caption',
                '//*[@data-lang="moduleSportsFixtures01_00_caption"]',
                '//a[@data-lang="sectionEventAgenda01_00_a_link"][@href="#showroom-fixtures"]',
                '//a[@data-lang="sectionDocumentLibrary01_00_demo_doc_a"][@href]',
            ],
            'forms-interactive' => [
                '//*[@data-birth-config]//input[@type="date"]',
                '//*[@data-birth-rule="neo"]//*[@data-lang="moduleBirthCategory01_00_a_body"]',
            ],
        ];
        foreach ($requirements as $category => $rules) {
            $xpath = $this->showroom($category, 'es');
            foreach ($rules as $rule) {
                self::assertSame(1, $xpath->query($rule)->length, $rule);
            }
        }
    }

    public function testPublicRenderingHasNoEditingHandlesAndInvalidInputFailsClosed(): void
    {
        $this->loadCatalog('en');
        foreach (array_keys(self::DEMOS) as $category) {
            $xpath = $this->showroom($category, 'en');
            self::assertSame(0, $xpath->query('//*[@data-inline-background-image-key or @data-hero-video-label or contains(@class, "editor-handle")]')->length, $category);
        }
        $GLOBALS['moduleMap01_10_map']->src = 'https://example.test/untrusted';
        self::assertSame('', controller('moduleMap01', 10));
        $GLOBALS['moduleEditorialTable01_00_table']->text = '<table><tr><td>Missing heading</td></tr></table>';
        self::assertSame('', controller('moduleEditorialTable01', 0));
        self::assertSame('', controller('sectionEventAgenda01', 0, ['items_data' => []]));
        self::assertSame('', controller('moduleSportsFixtures01', 0, ['items' => 0]));
        self::assertSame('', controller('moduleBirthCategory01', 0, ['model' => []]));
        self::assertSame('', controller('sectionDocumentLibrary01', 0, ['groups' => []]));
    }

    public function testHeroVideoCurtainIsPreservedWithItsResource(): void
    {
        self::assertSame('resource:heroSports01', ManagedFileRegistry::groupForSource('resources/js/_heroVideoCurtain.mjs'));
    }

    public function testHeroVideoCurtainRequiresExplicitOptInAndAPlayableSource(): void
    {
        $this->loadCatalog('es');
        $render = static fn (array $params): string => controller('heroSports01', 1, $params + [
            'media' => 'video',
            '{content}' => '<h2>Club deportivo</h2>',
        ]);
        $legacy = $render([]);
        self::assertStringContainsString('<video ', $legacy);
        self::assertStringNotContainsString('data-hero-curtain', $legacy);
        foreach ([false, 'true', 1] as $disabled) {
            self::assertSame($legacy, $render(['video_curtain' => $disabled, 'curtain_columns' => 11]));
        }
        $enabled = ['video_curtain' => true];
        self::assertSame($render(['media' => 'image']), $render(['media' => 'image'] + $enabled));
        $default = $render($enabled);
        self::assertSame(1, substr_count($default, '<video '));
        self::assertSame(1, substr_count($default, 'data-hero-video-toggle'));
        self::assertStringContainsString('data-hero-curtain="7"', $default);
        self::assertStringContainsString('data-hero-curtain-mobile="5"', $default);
        self::assertStringContainsString('data-hero-curtain-stagger="0.31"', $default);
        foreach ([[2, 16, 0.32], [16, 2, 0.0], [[], 4.5, NAN], ['8', '4', '0.2']] as [$cols, $mobile, $stagger]) {
            self::assertSame($default, $render($enabled + [
                'curtain_columns' => $cols,
                'curtain_columns_mobile' => $mobile,
                'curtain_stagger' => $stagger,
            ]));
        }
        $GLOBALS['heroSports01_01_video_webm'] = (object) ['src' => ''];
        $custom = $render($enabled + [
            'curtain_columns' => 15,
            'curtain_columns_mobile' => 3,
            'curtain_stagger' => 0.01,
        ]);
        self::assertStringContainsString('data-hero-curtain="15"', $custom);
        self::assertStringContainsString('data-hero-curtain-mobile="3"', $custom);
        self::assertStringContainsString('data-hero-curtain-stagger="0.01"', $custom);
        $GLOBALS['heroSports01_01_video_mp4'] = (object) ['src' => '../invalid.mp4'];
        self::assertStringNotContainsString('data-hero-curtain', $render($enabled));
        $_ENV['DEV_MODE'] = 'true';
        $editable = $render($enabled);
        self::assertStringContainsString('data-lang="heroSports01_01_video_mp4"', $editable);
        self::assertStringNotContainsString('data-hero-curtain', $editable);
    }

    public function testConditionalExampleIsIndependentOfMailAndWebAdmin(): void
    {
        $json = (string) file_get_contents(dirname(__DIR__, 2) . '/examples/forms/conditional-example.json');
        $definition = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $service = new \App\Core\Forms\FormService(
            new \App\Core\Forms\ArrayFormDefinitionProvider([$definition]),
            new \App\Core\Forms\FormActionRegistry(['showroom_preview' => static function (): void {}])
        );
        foreach (['es', 'eu', 'en'] as $language) {
            $session = [];
            $state = $service->state($session, 'conditional_example', $language);
            $html = controller('moduleForm01', 88, ['state' => $state]);
            self::assertStringContainsString('data-form-locale="' . $language . '"', $html);
            self::assertStringContainsString('data-universal-form', $html);
            self::assertStringContainsString($definition['copy'][$language]['title'], $html);
        }
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testShowroomWithAndWithoutCalendarAssets(): void
    {
        $core = dirname(__DIR__, 2);
        $module = $core . '/modules/webadmin/resources/project/App';
        $project = sys_get_temp_dir() . '/showroom-calendar-' . bin2hex(random_bytes(6));
        $files = new \Symfony\Component\Filesystem\Filesystem();
        try {
            $files->dumpFile($project . '/composer.json', '{"require":{"liquidstack/core":"*"}}');
            foreach (['_globalHead', '_globalBody', '_nav', '_footer'] as $name) {
                $files->dumpFile($project . "/App/includes/{$name}.php", '');
            }
            foreach (['views/_showroom.php', 'views/showroom/_modules-sections.php'] as $file) {
                $files->copy($core . '/stubs/App/' . $file, $project . '/App/' . $file);
            }
            $files->mirror($core . '/stubs/App/templates', $project . '/App/templates');
            $render = static function (string $lang) use ($project): string {
                $rutaConfig = ['showroom_category' => 'modules-sections', 'showroom_base_path' => "/{$lang}/showroom"];
                ob_start();
                try {
                    require $project . '/App/views/_showroom.php';
                    return (string) ob_get_contents();
                } finally {
                    ob_end_clean();
                }
            };
            $this->loadCatalog('es');
            Paths::setProjectRoot($project);
            self::assertStringNotContainsString('heroCalendar01-', $render('es'));
            $files->copy($module . '/app/showroom/calendarDemo.php', $project . '/App/app/showroom/calendarDemo.php');
            $files->copy($module . '/controllers/_calendarResources.php', $project . '/App/controllers/_calendarResources.php');
            $names = ['heroCalendar01', 'moduleCalendarGrid01', 'sectionCalendar01', 'sectionCalendarEvent01', 'sectionCalendarSlider01'];
            foreach ($names as $name) {
                foreach (["controllers/{$name}.php", "templates/_{$name}.html"] as $file) {
                    $files->copy($module . '/' . $file, $project . '/App/' . $file);
                }
            }
            foreach (['es', 'eu', 'en'] as $language) {
                Paths::setProjectRoot($core . '/stubs');
                $catalog = $this->loadCatalog($language);
                Paths::setProjectRoot($project);
                $html = $render($language);
                foreach ($names as $name) {
                    self::assertStringContainsString('class="' . $name, $html, $name);
                }
                self::assertStringContainsString($catalog->sectionCalendarEvent01_86_a_title->text, $html);
                foreach (['a_title', 'a_body', 'workshop', 'walk', 'organizer', 'hall', 'park'] as $field) {
                    self::assertStringContainsString('data-lang="sectionCalendarEvent01_86_' . $field . '"', $html);
                }
                self::assertStringNotContainsString('data-calendar-inline=', $html);
                self::assertStringNotContainsString('data-inline-provider="calendar"', $html);
                self::assertStringNotContainsString('data-lang="sectionCalendarEvent01_86_schedule"', $html);
            }
        } finally {
            $files->remove($project);
        }
    }

    public function testBrowserModulesHandleUpdatesAndCleanup(): void
    {
        $files = [
            'birth-category', 'contacts-inline', 'image-grid-inline', 'hero-sports', 'hero-video-curtain',
            'accounts-language-privacy', 'art-slider01', 'photo-frame', 'language-media',
            'nav-context', 'reactive-language', 'form-birth-policy', 'scroll-motion',
        ];
        $paths = array_map(static fn (string $file): string =>
            escapeshellarg(__DIR__ . '/fixtures/' . $file . '.test.mjs'), $files);
        exec('node --test ' . implode(' ', $paths) . ' 2>&1', $lines, $exit);
        self::assertSame(0, $exit, implode("\n", $lines));
    }
}
