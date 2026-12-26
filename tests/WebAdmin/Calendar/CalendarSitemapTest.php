<?php
declare(strict_types=1);

use App\Core\Routing\PublicUrlPolicy;
use App\Core\Http\Request;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminCalendarPublicRouteProvider;
use App\Core\Routing\ModulePublicRouteCollection;
use Symfony\Component\Filesystem\Filesystem;
use App\Core\WebAdmin\Calendar\PdoCalendarRepository;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicConfig;
use App\Core\WebAdmin\Calendar\Public\CalendarPublicPdoReader;
use App\Core\WebAdmin\Calendar\Public\CalendarSitemap;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use PHPUnit\Framework\TestCase;

final class CalendarSitemapTest extends TestCase
{
    private const PROD = ['RAIZ' => 'https://club.example', 'DEV_MODE' => '0'];
    private const PATHS = [
        'es' => ['index' => '/es/agenda/', 'event' => '/es/evento/{slug}/', 'category' => '/es/agenda/tipo/{slug}/'],
        'eu' => ['index' => '/eu/agenda/', 'event' => '/eu/ekitaldia/{slug}/', 'category' => '/eu/agenda/mota/{slug}/'],
    ];

    public function testPublishedSeriesArePagedWithoutCopyingFallbackOrHydratingDescriptions(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA foreign_keys=ON');
        $pdo->exec('CREATE TABLE wa_calendar_events(public_id TEXT PRIMARY KEY, status TEXT);
            CREATE TABLE wa_calendar_locales(event_public_id TEXT,locale TEXT,slug TEXT,title TEXT);
            CREATE TABLE wa_calendar_links(event_public_id TEXT,category_public_id TEXT);
            CREATE TABLE wa_calendar_cats(public_id TEXT,slug TEXT,name TEXT,payload_json TEXT,lock_version INT,created_at TEXT,updated_at TEXT)');
        $event = $pdo->prepare('INSERT INTO wa_calendar_events VALUES(?,?)');
        $copy = $pdo->prepare('INSERT INTO wa_calendar_locales VALUES(?,?,?,?)');
        for ($i = 1; $i <= 2003; $i++) {
            $id = sprintf('id-%04d', $i);
            $event->execute([$id, $i === 2003 ? 'draft' : ($i === 1 ? 'cancelled' : 'published')]);
            $copy->execute([$id, 'es', 'item-' . $i, 'Item ' . $i]);
        }
        $copy->execute(['id-2002', 'eu', 'azkena', 'Azkena']);
        $pdo->exec("INSERT INTO wa_calendar_cats VALUES
            ('cat','natacion','Natación','{\"slug\":\"natacion\"}',1,'',''),
            ('empty','otra','Otra','{\"slug\":\"otra\"}',1,'','');
            INSERT INTO wa_calendar_links VALUES ('id-2002','cat'), ('id-2003','empty')");
        $reader = new CalendarPublicPdoReader(new PdoCalendarRepository($pdo, WebAdminTableNames::fromPdo($pdo, 'wa_')), 'es');
        $config = new CalendarPublicConfig(true, self::PATHS, urlPolicy: new PublicUrlPolicy([
            'LANG_DEFAULT_PREFIX' => '0', 'URL_TRAILING_SLASH' => '1',
        ]), defaultLocale: 'es', contentFallbackLocale: 'es', sitemapPath: '/calendar-sitemap.xml');
        $map = new CalendarSitemap($config, self::PROD, static fn () => $reader);
        $xml = $map->render();
        self::assertSame(2007, substr_count($xml, '<loc>'));
        self::assertStringContainsString('/evento/item-1/</loc>', $xml);
        self::assertStringContainsString('/evento/item-2002/</loc>', $xml);
        self::assertSame(2, substr_count($xml, 'hreflang="eu" href="https://club.example/eu/ekitaldia/azkena/"'));
        self::assertStringNotContainsString('/es/', $xml);
        self::assertStringNotContainsString('item-2003', $xml);
        self::assertStringNotContainsString('/otra/', $xml);
        self::assertStringContainsString('/agenda/tipo/natacion/', $xml);
        self::assertStringContainsString('/eu/agenda/mota/natacion/', $xml);
        self::assertSame(2005, substr_count($map->render('events'), '<loc>'));
        self::assertSame(2, substr_count($map->render('categories'), '<loc>'));
    }

    public function testDisabledAndPreviewNeverOpenStorage(): void
    {
        $preview = ['DEV_MODE' => '1', 'RAIZ' => 'http://localhost:1309'];
        foreach ([false, true] as $enabled) {
            $config = new CalendarPublicConfig($enabled, self::PATHS, sitemapPath: '/agenda.xml');
            self::assertSame($enabled ? '/agenda.xml' : null, $config->sitemapPath());
            $xml = (new CalendarSitemap($config, $enabled ? $preview : self::PROD, static fn () => throw new LogicException()))->render();
            self::assertStringNotContainsString('<loc>', $xml);
        }
        self::assertNull((new CalendarPublicConfig(true, self::PATHS))->sitemapPath());
        $this->expectException(InvalidArgumentException::class);
        new CalendarPublicConfig(true, self::PATHS, sitemapPath: '/sitemap.xml');
    }

    public function testExactEndpointSupportsGetAndHeadBeforeTheProjectSession(): void
    {
        $root = sys_get_temp_dir() . '/ls-calendar-map-' . bin2hex(random_bytes(6));
        $fs = new Filesystem();
        try {
            $fs->dumpFile($root . '/App/config/langs.php', '<?php return ["es","eu"];');
            foreach (['index', 'event'] as $name) $fs->dumpFile($root . "/App/views/calendar-$name.php", "<?php\n");
            $fs->dumpFile($root . '/App/config/modules/calendar.php', '<?php return ' . var_export([
                'sitemap_path' => '/agenda.xml', 'public_enabled' => true, 'public_paths' => self::PATHS,
            ], true) . ';');
            $context = new ModuleRuntimeContext($root, ['RAIZ'=>'http://localhost:1309', 'DEV_MODE'=>'1']);
            $provider = new WebAdminCalendarPublicRouteProvider();
            self::assertSame(['/agenda.xml'], $provider::preBootstrapPublicRoutePaths($context));
            $routes = new ModulePublicRouteCollection('webadmin', $provider::publicRoutePrefixes($context));
            $provider->registerPublicRoutes($routes, $context);
            foreach (['GET'=>200, 'HEAD'=>200, 'POST'=>405] as $method => $code) {
                $response = $routes->dispatch(Request::fromServer(['REQUEST_METHOD'=>$method, 'REQUEST_URI'=>'/agenda.xml']));
                self::assertSame($code, $response?->status());
                if ($method === 'HEAD') self::assertSame('', $response->body());
                if ($method === 'GET') {
                    self::assertSame(['noindex, nofollow'], $response->headerValues('X-Robots-Tag'));
                    self::assertStringContainsString('<urlset', $response->body());
                }
            }
            self::assertNull($routes->dispatch(Request::fromServer(['REQUEST_METHOD'=>'GET', 'REQUEST_URI'=>'/agenda.xml/child'])));
        } finally {
            $fs->remove($root);
        }
    }
}
