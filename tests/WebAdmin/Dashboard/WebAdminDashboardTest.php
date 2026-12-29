<?php
declare(strict_types=1);

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\WebAdmin\Dashboard\CallbackDashboardProvider;
use App\Core\WebAdmin\Dashboard\DashboardPeriod;
use App\Core\WebAdmin\Dashboard\WebAdminDashboardService;
use App\Core\WebAdmin\Calendar\PdoCalendarDashboardProvider;
use App\Core\Blog\Dashboard\PdoBlogDashboardProvider;
use App\Core\WebAdmin\Http\WebAdminDashboardHtmlRenderer;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Media\PdoMediaRepository;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class WebAdminDashboardTest extends TestCase
{
    private function now(): DateTimeImmutable { return new DateTimeImmutable('2026-11-20T12:00:00Z'); }
    private function zone(): DateTimeZone { return new DateTimeZone('Europe/Madrid'); }
    private function pdo(): PDO { return new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]); }

    public function testUnauthorizedSourcesAreNotReadAndNoUnavailableValuesAreInvented(): void
    {
        $reads=0;
        $p=new CallbackDashboardProvider(PdoBlogDashboardProvider::DEFINITION,function() use (&$reads):array{$reads++;throw new RuntimeException('secret storage error');});
        $service=new WebAdminDashboardService([$p]);
        self::assertSame([], $service->summary(static fn()=>false,$this->now(),$this->zone()));
        self::assertSame(0,$reads);
        $rows=$service->summary(static fn($cap)=>$cap==='blog.articles.view',$this->now(),$this->zone());
        self::assertSame(1,$reads);self::assertFalse($rows[0]['available']);self::assertNull($rows[0]['data']);self::assertFalse($rows[0]['editable']);
        $html=(new WebAdminDashboardHtmlRenderer())->render('/admin',$rows,false,null,'UTC');
        self::assertStringContainsString('Resumen no disponible',$html);self::assertStringNotContainsString('secret storage error',$html);self::assertStringNotContainsString('Crear artículo',$html);
    }

    public function testBlogCountsArticlesOnceAcrossLanguagesAndKeepsSixRealMonths(): void
    {
        $pdo=$this->pdo();
        $pdo->exec('CREATE TABLE bl_posts(id INTEGER PRIMARY KEY,public_id TEXT); CREATE TABLE bl_post_localizations(post_id INTEGER,locale TEXT,h1 TEXT,status TEXT,published_at TEXT,updated_at TEXT)');
        $pdo->exec("INSERT INTO bl_posts VALUES(1,'first'),(2,'second'),(3,'third'); INSERT INTO bl_post_localizations VALUES(1,'es','Noticia','published','2026-10-15 00:00:00.000000','2026-11-01'),(1,'eu','Albistea','published','2026-10-16 00:00:00.000000','2026-11-02'),(2,'es','Borrador','draft',NULL,'2026-11-03'),(3,'es','Otra','published','2026-11-15 00:00:00.000000','2026-11-16')");
        $data=(new PdoBlogDashboardProvider($pdo,MigrationScope::forTablePrefix('blog','bl_')))->snapshot($this->now(),$this->zone());
        self::assertSame(3,$data['total']);self::assertSame([2,1],array_column($data['states'],'value'));
        self::assertSame([0,0,0,0,1,1],array_column($data['chart']['values'],'value'));self::assertCount(3,$data['recent']);
        self::assertStringContainsString('post=first',implode(' ',array_column($data['recent'],'path')));
    }

    public function testCalendarSeriesAndTranslationsAreNotCountedAsExtraEvents(): void
    {
        $pdo=$this->pdo();$pdo->exec('CREATE TABLE wa_calendar_events(public_id TEXT,status TEXT,updated_at TEXT); CREATE TABLE wa_calendar_locales(event_public_id TEXT,locale TEXT,title TEXT)');
        $pdo->exec("INSERT INTO wa_calendar_events VALUES('one','published','2026-11-20'),('two','draft','2026-11-19'); INSERT INTO wa_calendar_locales VALUES('one','es','Evento'),('one','eu','Ekitaldia'),('two','es','Borrador')");
        $provider=new PdoCalendarDashboardProvider($pdo,WebAdminTableNames::fromPdo($pdo,'wa_'));
        self::assertSame('/calendar/events/new', $provider->definition()['create_path']);
        $data=$provider->snapshot($this->now(),$this->zone());self::assertSame(2,$data['total']);self::assertSame([1,1,0,0],array_column($data['states'],'value'));self::assertCount(2,$data['recent']);
        self::assertSame(['/calendar/events/edit?id=one', '/calendar/events/edit?id=two'], array_column($data['recent'],'path'));
    }

    public function testTrashedTranslationsAndEmptyAggregatesDoNotReappearInTheOverview(): void
    {
        $pdo=$this->pdo();
        $pdo->exec('CREATE TABLE bl_posts(id INTEGER PRIMARY KEY,public_id TEXT); CREATE TABLE bl_post_localizations(id INTEGER,post_id INTEGER,locale TEXT,h1 TEXT,status TEXT,published_at TEXT,updated_at TEXT); CREATE TABLE bl_post_tombstones(post_localization_id INTEGER)');
        $pdo->exec("INSERT INTO bl_posts VALUES(1,'trashed'),(2,'visible'),(3,'empty'); INSERT INTO bl_post_localizations VALUES(10,1,'es','Borrada','published','2026-11-01','2026-11-20'),(11,2,'es','Visible','draft',NULL,'2026-11-19'); INSERT INTO bl_post_tombstones VALUES(10)");
        $data=(new PdoBlogDashboardProvider($pdo,MigrationScope::forTablePrefix('blog','bl_'),true))->snapshot($this->now(),$this->zone());
        self::assertSame(1,$data['total']);self::assertCount(1,$data['recent']);self::assertSame('Visible',$data['recent'][0]['title']);self::assertSame(0,array_sum(array_column($data['chart']['values'],'value')));
    }

    public function testMonthsUseTheConfirmedTimeZoneWithPortableUtcBounds(): void
    {
        $months=DashboardPeriod::months(new DateTimeImmutable('2026-10-31T23:30:00Z'),$this->zone());
        self::assertSame('nov',$months[5]['label']);self::assertSame('2026-10-31 23:00:00.000000',$months[5]['from']);self::assertCount(6,$months);
    }

    public function testDashboardEscapesEditorialTitlesAndProvidesAccessibleChartValues(): void
    {
        $provider=new CallbackDashboardProvider(PdoBlogDashboardProvider::DEFINITION,static fn()=>[
            'total'=>1,'unit'=>'artículos','states'=>[['label'=>'Publicados','value'=>1,'tone'=>'blue']],
            'chart'=>['kind'=>'bars','label'=>'Actividad','values'=>[['label'=>'oct','full'=>'oct 2026','value'=>1],['label'=>'nov','full'=>'nov 2026','value'=>0]]],
            'recent_label'=>'Recientes','recent'=>[['title'=>'<img src=x onerror=alert(1)>','path'=>'/blog/editor?post=abc&locale=es','meta'=>'Borrador']], 'hint'=>'Prueba']);
        $data=(new WebAdminDashboardService([$provider]))->summary(static fn()=>true,$this->now(),$this->zone());
        $html=(new WebAdminDashboardHtmlRenderer())->render('/gestor',$data,true,'<script>','UTC');
        self::assertStringContainsString('href="/gestor/blog/posts/new"', $html);
        self::assertStringContainsString('webadminAction--secondary webadminAction--compact" href="/gestor/profile"', $html);
        self::assertSame(substr_count($html, '<a '), substr_count($html, '<a class="webadminAction '));
        self::assertSame(2, substr_count($html, '<summary class="webadminAction webadminAction--secondary webadminAction--compact">'));
        self::assertStringNotContainsString('<script>',$html);self::assertStringNotContainsString('<img src=x',$html);self::assertStringContainsString('&lt;img',$html);
        self::assertStringContainsString('/gestor/blog/editor',$html);self::assertStringContainsString('role="img"',$html);self::assertStringContainsString('nov 2026: 0',$html);self::assertStringContainsString('Ver los datos del gráfico',$html);self::assertStringNotContainsString('NaN',$html);
    }

    public function testAnEmptyDashboardKeepsOnlyTheAuthorizedDestinationsAndNoEmptyCharts(): void
    {
        $pdo = $this->pdo();
        $pdo->exec('CREATE TABLE wa_calendar_events(public_id TEXT,status TEXT,updated_at TEXT);
            CREATE TABLE wa_calendar_locales(event_public_id TEXT,locale TEXT,title TEXT);
            CREATE TABLE bl_posts(id INTEGER PRIMARY KEY,public_id TEXT);
            CREATE TABLE bl_post_localizations(post_id INTEGER,locale TEXT,h1 TEXT,status TEXT,published_at TEXT,updated_at TEXT)');
        $service = new WebAdminDashboardService([
            new PdoBlogDashboardProvider($pdo, MigrationScope::forTablePrefix('blog','bl_')),
            new PdoCalendarDashboardProvider($pdo, WebAdminTableNames::fromPdo($pdo, 'wa_')),
        ]);
        $renderer = new WebAdminDashboardHtmlRenderer();
        $view = static fn (string $cap): bool => str_ends_with($cap, '.view') && $cap !== 'webadmin.media.view';
        $html = $renderer->render('/gestor', $service->summary($view, $this->now(), $this->zone()), false, null, 'UTC');
        self::assertSame(1, substr_count($html, '<h1 '));
        self::assertSame(2, substr_count($html, '<h2 '));
        self::assertStringContainsString('href="/gestor/blog"', $html);
        self::assertStringContainsString('href="/gestor/calendar"', $html);
        self::assertSame(2, substr_count($html, '<details class="webadminHelp" data-webadmin-dialog>'));
        foreach (['/new', '/profile', '/commerce', '<figure', 'webadminDashboard-breakdown', 'webadminDashboard-panels', 'webadminDashboard-count'] as $absent) {
            self::assertStringNotContainsString($absent, $html);
        }
        $missingMedia = $service->summary(static fn ($cap) => $cap !== 'webadmin.media.view', $this->now(), $this->zone());
        $html = $renderer->render('/gestor', $missingMedia, false, null, 'UTC');
        self::assertStringContainsString('Crear evento', $html);
        self::assertStringNotContainsString('Crear artículo', $html);
        $pdo->exec("INSERT INTO bl_posts VALUES(1,'draft');
            INSERT INTO bl_post_localizations VALUES(1,'es','Primer borrador','draft',NULL,'2026-11-03')");
        $all = $service->summary(static fn () => true, $this->now(), $this->zone());
        $html = $renderer->render('/gestor', $all, false, null, 'UTC');
        self::assertStringContainsString('Crear artículo', $html);
        self::assertSame(1, substr_count($html, 'webadminAction--primary'));
        self::assertSame(4, substr_count($html, 'webadminAction--secondary'));
        self::assertStringContainsString('webadminAction--compact" href="/gestor/blog"', $html);
        self::assertStringContainsString('webadminAction--compact" href="/gestor/calendar"', $html);
        self::assertStringContainsString('Primer borrador', $html);
        self::assertStringNotContainsString('<figure', $html);
    }

    private function withImages(): PDO
    {
        $pdo = $this->pdo();
        $pdo->exec(<<<'SQL'
            PRAGMA foreign_keys = ON;
            CREATE TABLE wa_media_assets(id INTEGER PRIMARY KEY, public_id TEXT, label TEXT);
            CREATE TABLE wa_media_variants(asset_id INTEGER, width INTEGER, mime TEXT);
            CREATE TABLE wa_media_quarantines(asset_id INTEGER);
            INSERT INTO wa_media_assets VALUES
                (1,'10000000-0000-4000-8000-000000000001','Body image'),
                (2,'10000000-0000-4000-8000-000000000002','Private cover'),
                (3,'10000000-0000-4000-8000-000000000003','Event image'),
                (4,'10000000-0000-4000-8000-000000000004','Quarantined');
            INSERT INTO wa_media_variants VALUES
                (1,320,'image/avif'),(2,960,'image/avif'),(2,320,'image/avif'),
                (3,480,'image/avif'),(4,240,'image/avif');
            INSERT INTO wa_media_quarantines VALUES(4);
            CREATE TABLE wa_calendar_events(public_id TEXT,status TEXT,updated_at TEXT,featured_media_id TEXT);
            CREATE TABLE wa_calendar_locales(event_public_id TEXT,locale TEXT,title TEXT);
            INSERT INTO wa_calendar_events VALUES
                ('one','published','2026-11-20','10000000-0000-4000-8000-000000000003'),
                ('two','cancelled','2026-11-19','10000000-0000-4000-8000-000000000004'),
                ('three','archived','2026-11-18',NULL);
            INSERT INTO wa_calendar_locales VALUES('one','eu','Jaiak'),('two','eu','Txangoa'),('three','eu','Batzarra');
            CREATE TABLE bl_posts(id INTEGER PRIMARY KEY,public_id TEXT);
            CREATE TABLE bl_post_localizations(id INTEGER,public_id TEXT,post_id INTEGER,locale TEXT,h1 TEXT,status TEXT,published_at TEXT,updated_at TEXT);
            CREATE TABLE bl_content_docs(id INTEGER,localization_id INTEGER);
            CREATE TABLE bl_content_media(document_id INTEGER,role TEXT,media_asset_public_id TEXT,created_at TEXT,block_public_id TEXT);
            INSERT INTO bl_posts VALUES(1,'first'),(2,'second');
            INSERT INTO bl_post_localizations VALUES
                (1,'20000000-0000-4000-8000-000000000001',1,'eu','Egun berria','published','2026-11-14','2026-11-20'),
                (2,'20000000-0000-4000-8000-000000000002',1,'es','Otro título','published','2026-11-15','2026-11-15'),
                (3,'20000000-0000-4000-8000-000000000003',2,'es','Calendario','draft',NULL,'2026-11-16');
            INSERT INTO bl_content_docs VALUES(1,1),(2,2);
            INSERT INTO bl_content_media VALUES
                (1,'image','10000000-0000-4000-8000-000000000001','2026-11-01','a'),
                (1,'cover','10000000-0000-4000-8000-000000000002','2026-11-02','b'),
                (2,'cover','10000000-0000-4000-8000-000000000001','2026-11-03','c');
            SQL);
        return $pdo;
    }

    public function testRecentRowsUseTheRightPrivateVariantOnlyWhenAuthorized(): void
    {
        $pdo = $this->withImages();
        $tables = WebAdminTableNames::fromPdo($pdo, 'wa_');
        $blog = new PdoBlogDashboardProvider($pdo, MigrationScope::forTablePrefix('blog', 'bl_'));
        $reads = 0;
        $service = new WebAdminDashboardService([
            new CallbackDashboardProvider($blog->definition(), $blog->snapshot(...)),
            new PdoCalendarDashboardProvider($pdo, $tables),
        ], static function () use ($pdo, $tables, &$reads): PdoMediaRepository {
            $reads++;
            return new PdoMediaRepository($pdo, $tables, true);
        });
        $render = fn (callable $can): string => (new WebAdminDashboardHtmlRenderer())->render(
            '/gestor', $service->summary($can, $this->now(), $this->zone()), false, null, 'UTC'
        );
        $without = $render(static fn ($cap) => $cap !== 'webadmin.media.view');
        self::assertSame(0, $reads);
        self::assertStringNotContainsString('/media/file', $without);
        self::assertStringContainsString('Jaiak', $without);
        self::assertStringContainsString('Egun berria', $without);
        self::assertStringNotContainsString('Otro título', $without);
        $html = $render(static fn () => true);
        self::assertSame(1, $reads);
        self::assertSame(2, substr_count($html, '<img src="/gestor/media/file?asset='));
        self::assertStringContainsString('10000000-0000-4000-8000-000000000002&amp;width=320', $html);
        self::assertStringContainsString('10000000-0000-4000-8000-000000000003&amp;width=480', $html);
        self::assertStringNotContainsString('10000000-0000-4000-8000-000000000004', $html);
        self::assertStringNotContainsString('Private cover', $html);
        self::assertSame(5, substr_count($html, 'class="webadminDashboard-thumb"'));
        self::assertSame(2, substr_count($html, 'webadminDashboard-status--live'));
        self::assertSame(3, substr_count($html, 'webadminDashboard-status--attention'));
        self::assertSame(4, substr_count($html, 'data-webadmin-dialog-body'));
        $pdo->exec('DROP TABLE wa_media_quarantines');
        $offline = $render(static fn () => true);
        self::assertStringNotContainsString('/media/file', $offline);
        self::assertStringNotContainsString('Resumen no disponible', $offline);
        self::assertStringContainsString('Jaiak', $offline);
        self::assertStringContainsString('Egun berria', $offline);
    }

    public function testBasqueDashboardLocalizesLabelsMonthlyChartsAndHelpButPreservesTitles(): void
    {
        $project = sys_get_temp_dir() . '/dashboard-ui-' . bin2hex(random_bytes(6));
        $fs = new Filesystem();
        try {
            $fs->dumpFile($project . '/App/config/webadmin-brand.php', "<?php return ['panel_languages'=>['eu','es']];");
            $ui = WebAdminUi::forProject($project, '/panel', []);
            $pdo = $this->withImages();
            $request = Request::fromInput(['REQUEST_METHOD'=>'GET', 'REQUEST_URI'=>'/panel']);
            $response = $ui($request, function () use ($pdo): Response {
                $service = new WebAdminDashboardService([
                    new PdoBlogDashboardProvider($pdo, MigrationScope::forTablePrefix('blog', 'bl_')),
                    new PdoCalendarDashboardProvider($pdo, WebAdminTableNames::fromPdo($pdo, 'wa_')),
                ]);
                $summary = $service->summary(static fn () => true, $this->now(), $this->zone());
                return new Response(200, (new WebAdminDashboardHtmlRenderer())->render('/panel', $summary, true, 'Ane', 'UTC'));
            });
            $html = $response->body();
            foreach (['Laburpena', 'Nire profila', 'Editatutako azken artikuluak', 'Sortu ekitaldia', '2026 aza',
                'Zirriborroa', 'Bertan behera', 'Nola zenbatzen dira artikuluak?', '>Calendario</span>'] as $label) {
                self::assertStringContainsString($label, $html);
            }
            foreach (['>Borrador<', 'Gráfico', 'Crear artículo', 'Estado de los eventos', 'Zona horaria'] as $label) {
                self::assertStringNotContainsString($label, $html);
            }
        } finally {
            $fs->remove($project);
        }
    }
}
