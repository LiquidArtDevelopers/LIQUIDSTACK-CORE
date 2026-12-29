<?php

declare(strict_types=1);

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicBootstrap;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicCategoryScope;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicCollectionRegistry;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicMediaDelivery;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicPageBuilder;
use App\Core\WebAdmin\Display\CalendarCategoryOptions;
use App\Core\WebAdmin\Display\ResourceSettings;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CalendarPublicCollectionFixtures.php';

/** Test real resolution and the native HTTP boundary without a tenant database. */
final class CalendarPublicResourceSettingsTest extends TestCase
{
    private string $root;
    private CalendarPublicCollectionFixtureReader $reader;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/calendar-display-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/App/config', 0777, true);
        file_put_contents($this->root . '/index.php',
            '<?php echo json_encode([$calendarPage->data, $calendarPage->upcoming], JSON_THROW_ON_ERROR);');
        $this->reader = new CalendarPublicCollectionFixtureReader([
            calendarCollectionFixtureEvent(1, [0]),
            calendarCollectionFixtureEvent(2, [1]),
            calendarCollectionFixtureEvent(3, [0, 2]),
            calendarCollectionFixtureEvent(4, [2]),
        ], calendarCollectionFixtureCategories());
    }

    protected function tearDown(): void
    {
        unlink($this->root . '/index.php');
        if (is_dir($this->root . '/private')) {
            foreach (['.webadmin-display.json', '.webadmin-display.json.lock'] as $name) {
                if (is_file($this->root . '/private/' . $name)) unlink($this->root . '/private/' . $name);
            }
            rmdir($this->root . '/private');
        }
        $file = $this->root . '/App/config/webadmin-resources.php';
        if (file_exists($file)) unlink($file);
        rmdir($this->root . '/App/config');
        rmdir($this->root . '/App');
        rmdir($this->root);
    }

    private function runtime(array $locations, array $environment = []): CalendarPublicBootstrap
    {
        $calendar = [];
        foreach ($locations as $path => $slugs) {
            $calendar[] = [
                'path' => $path,
                'id' => $path === '/' ? 'home' : 'agenda',
                'label' => 'Calendario ' . count($calendar),
                'visible' => $slugs !== false,
                'categories' => $slugs === false ? [] : $slugs,
            ];
        }
        file_put_contents($this->root . '/App/config/webadmin-resources.php',
            '<?php return ' . var_export(['calendar' => $calendar], true) . ';');
        $config = new CalendarPublicConfig(true, [
            'es' => ['index' => '/eventos/', 'event' => '/evento/{slug}/', 'category' => '/eventos/categoria/{slug}/', 'collection' => '/eventos/coleccion/{slug}/'],
            'eu' => ['index' => '/eu/ekitaldiak/', 'event' => '/eu/ekitaldia/{slug}/', 'collection' => '/eu/ekitaldiak/bilduma/{slug}/'],
        ], 'Europe/Madrid', views: ['index' => $this->root . '/index.php'],
            urlPolicy: new \App\Core\Routing\PublicUrlPolicy(['URL_TRAILING_SLASH' => '1', 'LANG_DEFAULT_PREFIX' => '0']),
            defaultLocale: 'es');
        $definition = calendarCollectionFixtureDefinition(['first', 'second']);
        $registry = new CalendarPublicCollectionRegistry(['registered' => [
            'paths' => $definition->paths, 'content' => $definition->content, 'category_slugs' => $definition->categorySlugs,
            'copy_keys' => $definition->copyKeys,
        ]]);
        return new CalendarPublicBootstrap(
            $config,
            new CalendarPublicPageBuilder($this->reader, $config, new CalendarPublicNativeFixtureClock()),
            (new ReflectionClass(CalendarPublicMediaDelivery::class))->newInstanceWithoutConstructor(),
            new ModuleRuntimeContext($this->root, $environment + ['RAIZ' => 'https://calendar.example', 'DEV_MODE' => false]),
            $registry,
        );
    }

    private function get(CalendarPublicBootstrap $runtime, string $path, array $query = []): Response
    {
        return $runtime->handle(Request::fromInput([
            'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, 'HTTP_HOST' => 'calendar.example',
            'HTTP_ACCEPT' => 'text/html',
        ], $query));
    }

    public function testAgendaAppliesItsOwnCategoriesToGridNavigationSliderAndCategoryRoutes(): void
    {
        $runtime = $this->runtime(['/eventos/' => ['first'], '/' => ['second'], '/eu/ekitaldiak/' => ['second']]);
        $response = $this->get($runtime, '/eventos/');
        self::assertSame(200, $response->status());
        [$data, $upcoming] = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['first'], array_column($data['categories'], 'slug'));
        self::assertSame(['evento-1','evento-3'], array_column($upcoming, 'slug'));
        self::assertSame(['first'], array_column($upcoming[1]['categories'], 'slug'));
        self::assertSame(['evento-1','evento-3'], array_column(array_merge(...array_column($data['periods'][0]['days'], 'events')), 'slug'));
        self::assertStringNotContainsString('"slug":"outside"', $response->body());

        $next = parse_url($data['navigation']['next']);
        parse_str($next['query'], $query);
        $nextPage = $this->get($runtime, $next['path'], $query);
        self::assertSame(200, $nextPage->status());
        self::assertStringNotContainsString('evento-2', $nextPage->body());
        self::assertSame(200, $this->get($runtime, '/eventos/categoria/first/')->status());
        self::assertSame(404, $this->get($runtime, '/eventos/categoria/second/')->status());
        self::assertSame(404, $this->get($runtime, '/eventos/', ['category' => 'second'])->status());
        foreach ($this->reader->reads as $ids) self::assertSame([$this->reader->categories[0]['public_id']], $ids);

        self::assertSame(['evento-2'], array_column($runtime->builder()->upcomingFor('/', 'home', 'es'), 'slug'));
        self::assertSame(['evento-1','evento-3'], array_column($runtime->builder()->upcoming('es'), 'slug'));
        $fixed = CalendarPublicCategoryScope::resolve(['second'], $this->reader->categories, 'es');
        self::assertSame([], $runtime->builder()->upcoming('es', scope: $fixed));
        $eu = $runtime->builder()->index('eu', ['category' => 'eu-second']);
        self::assertSame(['ekitaldia-2'], array_column($eu->upcoming, 'slug'));
        self::assertSame('EU second', $eu->data['categories'][0]['name']);
    }

    public function testSavedChangesAreReadOnTheNextMonthWithoutChangingTheHostOrReloadingTheRuntime(): void
    {
        $environment = ['LIQUIDSTACK_WEBADMIN_SCHOOL_DOCUMENTS_ROOT' => realpath($this->root) . '/private'];
        $runtime = $this->runtime(['/eventos' => ['first']], $environment);
        $settings = new ResourceSettings($this->root, $environment);
        $key = array_key_first($settings->rows('calendar'));
        $before = $this->get($runtime, '/eventos/');
        self::assertSame(200, $before->status());
        self::assertStringContainsString('evento-1', $before->body());
        self::assertStringNotContainsString('evento-2', $before->body());
        $settings->save('calendar', $key, [
            'mode' => 'categories', 'categories' => ['second'], 'visible' => true,
        ], $settings->version(), ['first','second']);
        $after = $this->get($runtime, '/eventos/', ['date' => '2026-12-01']);
        self::assertSame(200, $after->status());
        self::assertStringContainsString('evento-2', $after->body());
        self::assertStringNotContainsString('evento-1', $after->body());
        $settings->save('calendar', $key, [
            'mode' => 'all', 'visible' => false,
        ], $settings->version(), ['first','second']);
        $hidden = $this->get($runtime, '/eventos/', ['date' => '2027-01-01']);
        self::assertSame(['0'], $hidden->headerValues('X-Calendar-Visible'));
        self::assertStringNotContainsString('evento-2', $hidden->body());
    }

    public function testCollectionIntersectsCodeAndPanelEvenThroughItsAsyncEndpointAndEventLinks(): void
    {
        $runtime = $this->runtime(['/seccion/' => ['second','outside'], '/eventos/' => ['first']]);
        $page = $runtime->collection('registered', 'es');
        self::assertSame(['second'], array_column($page->data['categories'], 'slug'));
        self::assertSame(['evento-2'], array_column($page->upcoming, 'slug'));
        $endpoint = $page->data['collection']['endpoint'];
        $response = $this->get($runtime, $endpoint, ['date' => '2026-12-01', 'view' => 'year', 'category' => '']);
        self::assertSame(200, $response->status());
        self::assertStringContainsString('evento-2', $response->body());
        foreach (['evento-1','evento-3','evento-4'] as $slug) self::assertStringNotContainsString($slug, $response->body());
        self::assertSame(400, $this->get($runtime, $endpoint, ['category' => 'first'])->status());
        self::assertSame(400, $this->get($runtime, $endpoint, ['category' => 'outside'])->status());
        self::assertSame(404, $this->get($runtime, '/evento/evento-1/', ['return_collection' => 'registered'])->status());
        foreach ($this->reader->reads as $ids) self::assertSame([$this->reader->categories[1]['public_id']], $ids);
    }

    public function testHiddenAndEmptyIntersectionsDoNotReadEventsOrFallBackToAll(): void
    {
        $runtime = $this->runtime([
            '/eventos/' => false, '/' => false, '/seccion/' => ['outside'], '/eu/ekitaldiak/' => ['removed'],
        ]);
        foreach (['/eventos/', '/eventos/categoria/first/', '/eventos/coleccion/registered/', '/eu/ekitaldiak/'] as $path) {
            $response = $this->get($runtime, $path);
            self::assertSame(200, $response->status());
            self::assertSame(['0'], $response->headerValues('X-Calendar-Visible'));
            [$data, $upcoming] = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
            self::assertFalse($data['visible']);
            self::assertSame([], $data['periods']);
            self::assertSame([], $data['day_plan']);
            self::assertSame([], $upcoming);
        }
        self::assertNull($runtime->builder()->upcomingFor('/', 'home', 'es'));
        self::assertSame([], $runtime->builder()->upcoming('es'));
        self::assertSame([], $this->reader->reads);
    }

    public function testAllCategoriesRespectsTheOriginalCollectionAndDisabledModuleNeedsNoConnection(): void
    {
        self::assertSame([], CalendarCategoryOptions::forProject($this->root, []));
        $runtime = $this->runtime(['/seccion/' => []]);
        self::assertSame(['evento-1','evento-2','evento-3'], array_column($runtime->collection('registered','es')->upcoming, 'slug'));
    }
}
