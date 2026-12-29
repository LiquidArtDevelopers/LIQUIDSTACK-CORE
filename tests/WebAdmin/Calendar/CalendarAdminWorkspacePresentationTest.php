<?php
declare(strict_types=1);

namespace LiquidStack\Core\Tests\WebAdmin\Calendar;

use App\Core\Http\{Request,Response};
use App\Core\WebAdmin\Calendar\CalendarDayPlan;
use App\Core\WebAdmin\Calendar\Http\CalendarDaysHtmlRenderer;
use App\Core\WebAdmin\Calendar\Http\CalendarHtmlRenderer;
use App\Core\WebAdmin\Http\WebAdminBrand;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminUi;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

final class CalendarAdminWorkspacePresentationTest extends TestCase
{
    private function event(array $event = [], array $errors = [], bool $manage = true, bool $publish = true): DOMXPath
    {
        $html = (new CalendarHtmlRenderer())->event('/admin', 'fixture-token', $event,
            ['categories'=>[], 'organizers'=>[], 'venues'=>[]], ['es','eu'], 'UTC', $manage, $publish, false, false,
            new WebAdminShellContext('/admin', 'fixture-token', '/calendar'), $errors,
            $errors === [] ? '' : 'Revisa los campos indicados.');
        return $this->xpath($html);
    }

    public function testCalendarPanelUsesSelectedLanguageWithoutChangingEventStatusValues(): void
    {
        $root = sys_get_temp_dir() . '/calendar-panel-' . bin2hex(random_bytes(6));
        $file = $root . '/App/config/webadmin-brand.php';
        self::assertTrue(mkdir(dirname($file), 0700, true));
        try {
            file_put_contents($file, "<?php return ['panel_languages' => ['es', 'eu']];");
            $middleware = WebAdminUi::forProject($root, '/admin', []);
        } finally {
            unlink($file);
            rmdir(dirname($file));
            rmdir($root . '/App');
            rmdir($root);
        }
        self::assertNotNull($middleware);
        $request = Request::fromInput(['REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/admin/calendar','HTTPS'=>'on'],
            cookies: ['ls_wa_lang'=>'eu']);
        $middleware($request, function (): Response {
            $event = [
                'public_id'=>'11111111-1111-4111-8111-111111111111', 'status'=>'published', 'lock_version'=>2,
                'starts_local'=>'2026-03-05T10:00', 'exceptions'=>[],
                'localizations'=>['es'=>['title'=>'Salida'], 'eu'=>['title'=>'Irteera']],
            ];
            $html = (new CalendarHtmlRenderer())->index('/admin', 'fixture-token', [$event], [], 'events', '', 1, false,
                true, new WebAdminShellContext('/admin', 'fixture-token', '/calendar'), daysReady: true);
            foreach (['Egutegia nola erabili', 'Ekitaldiak', 'Kategoriak', 'Antolatzaileak', 'Lekuak',
                'Jardunaldiak', 'Irteera', 'Argitaratuta'] as $label) {
                self::assertStringContainsString($label, $html);
            }
            $editor = $this->event($event, ['starts_local'=>'invalid']);
            self::assertSame('Argitaratuta', $editor->query('//select[@name="status"]/option[@value="published"]')->item(0)->textContent);
            self::assertStringContainsString('Gorde gabe · Argitaratuta', $editor->evaluate('string(//span[contains(@class,"calendarAdmin-badge")])'));
            $days = (new CalendarDaysHtmlRenderer())->render('/admin', 'fixture-token', [
                'scopes' => ['' => 'Agenda general', 'pista' => 'Pista'],
                'plan' => CalendarDayPlan::blank(''), 'can_edit' => true,
            ], ['es', 'eu']);
            self::assertStringContainsString('Jardunaldiak · Agenda orokorra', $days);
            self::assertStringNotContainsString('Agenda general', $days);
            self::assertStringContainsString('<option value="pista">Pista</option>', $days);
            return new Response(200, '');
        });
        self::assertSame('es', WebAdminUi::language());
    }

    public function testNewWorkspaceKeepsOneNativeFormAndItsCompleteFieldContract(): void
    {
        $xpath = $this->event();
        self::assertSame(1, $xpath->query('//form[@id="calendar-event-form"]')->length);
        foreach (['csrf','public_id','lock_version','timezone','status','starts_local','ends_local','end_mode','all_day',
            'venue_id','organizer_id','category_ids[]','phone','website','featured_media_id','featured_alt',
            'recurrence[frequency]','recurrence[interval]','recurrence[until]','recurrence[count]',
            'localizations[es][title]','localizations[es][slug]','localizations[es][description]','localizations[es][description_format]',
            'localizations[eu][title]','localizations[eu][slug]','localizations[eu][description]','localizations[eu][description_format]'] as $name) {
            self::assertSame(1, $xpath->query('//form[@id="calendar-event-form"]//*[@name="'.$name.'"]')->length, $name);
        }
        self::assertSame(1, $xpath->query('//form[@id="calendar-event-form"]//button[@type="submit"]')->length);
        self::assertSame(1, $xpath->query('//details[@data-calendar-locale-panel="es"][@open]')->length);
        self::assertSame(0, $xpath->query('//details[@data-calendar-locale-panel="eu"][@open]')->length);
        self::assertSame(0, $xpath->query('//details[contains(@class,"calendarAdmin-recurrencePanel")][@open]')->length);
        self::assertSame(1, $xpath->query('//div[contains(@class,"calendarAdmin-editorSide")]//select[@name="status"]')->length);
        self::assertSame(1, $xpath->query('//p[@data-calendar-event-status][following-sibling::fieldset]')->length);
        self::assertStringContainsString('compartirás', $xpath->query('//p[@class="calendarAdmin-intro"]')->item(0)->textContent);
        $ids = [];
        foreach ($xpath->query('//*[@id]') as $node) {
            self::assertArrayNotHasKey($node->getAttribute('id'), $ids, 'Duplicate document id');
            $ids[$node->getAttribute('id')] = true;
        }
    }

    public function testServerErrorsKeepEveryAffectedCollapsiblePanelOpenAndAssociated(): void
    {
        $xpath = $this->event([], [
            'localizations.eu.slug'=>'published_slug_immutable',
            'localizations.eu.description_format'=>'invalid',
            'timezone'=>'invalid', 'phone'=>'invalid', 'recurrence.count'=>'invalid',
        ]);
        foreach (['localizations[eu][slug]', 'localizations[eu][description_format]', 'timezone', 'phone', 'recurrence[count]'] as $name) {
            self::assertSame(1, $xpath->query('//form[@id="calendar-event-form"]//*[@name="'.$name.'"][@aria-invalid="true"]')->length, $name);
            self::assertSame(0, $xpath->query('//form[@id="calendar-event-form"]//*[@name="'.$name.'"]/ancestor::details[not(@open)]')->length, $name.' hidden error');
        }
        self::assertSame(1, $xpath->query('//*[@class="calendarAdmin-errors"][@role="alert"]')->length);
    }

    public function testSavedPlainAndHtmlDescriptionsAreNotRewrittenByTheNewPresentation(): void
    {
        $html = '<p>Una descripción <strong>con HTML</strong>.</p>';
        $xpath = $this->event(['localizations'=>[
            'es'=>['title'=>'Evento de prueba', 'slug'=>'evento-de-prueba', 'description'=>$html],
            'eu'=>['title'=>'Proba', 'slug'=>'proba', 'description'=>'Texto sencillo'],
        ]]);
        self::assertSame($html, $xpath->query('//textarea[@name="localizations[es][description]"]')->item(0)->textContent);
        self::assertSame(1, $xpath->query('//select[@name="localizations[es][description_format]"]/option[@value="html"][@selected]')->length);
        self::assertSame('Texto sencillo', $xpath->query('//textarea[@name="localizations[eu][description]"]')->item(0)->textContent);
    }

    public function testSimpleDescriptionKeepsItsParagraphsAfterReopening(): void
    {
        $text = "A & B\nMás información\n\nÚltimo párrafo <3";
        $stored = "<p>A &amp; B<br>\nMás información</p><p>Último párrafo &lt;3</p>";
        $xpath = $this->event(['localizations'=>['es'=>['title'=>'Prueba','slug'=>'prueba','description'=>$stored]]]);
        self::assertSame($text, $xpath->query('//textarea[@name="localizations[es][description]"]')->item(0)->textContent);
        self::assertSame(1, $xpath->query('//select[@name="localizations[es][description_format]"]/option[@value="plain"][@selected]')->length);
    }

    public function testExceptionSummariesIdentifyTheDestinationAndAllowRestoreOnlyOnExistingEntries(): void
    {
        $xpath = $this->event(['lock_version'=>2, 'exceptions'=>[
            ['occurrence_key'=>'2030-01-27T18:00', 'action'=>'move','starts_local'=>'2030-01-30T16:30','lock_version'=>1],
            ['occurrence_key'=>'2030-01-28T18:00', 'action'=>'restore','lock_version'=>2],
            ['occurrence_key'=>'2030-01-29T18:00', 'action'=>'cancel','lock_version'=>1],
        ]]);
        $rows = $xpath->query('//section[contains(@class,"calendarAdmin-exception")]/details/summary');
        self::assertSame(3, $rows->length);
        self::assertStringContainsString('30/01/2030 · 16:30', $rows->item(0)->textContent);
        self::assertStringContainsString('restaurada', $rows->item(1)->textContent);
        self::assertStringContainsString('Cancelación', $rows->item(2)->textContent);
        self::assertSame(3, $xpath->query('//details//option[@value="restore"]')->length);
        self::assertSame(0, $xpath->query('//section[contains(@class,"calendarAdmin-exception")]/form//option[@value="restore"]')->length);
    }

    public function testPublishedEventWithoutPublicationPermissionRetainsItsReadOnlyGate(): void
    {
        $xpath = $this->event(['lock_version'=>4, 'status'=>'published', 'first_published_at'=>'2030-01-01T00:00:00Z',
            'localizations'=>['es'=>['title'=>'Publicado', 'slug'=>'publicado', 'description'=>'Contenido']]], [], true, false);
        self::assertSame(1, $xpath->query('//form[@id="calendar-event-form"]/fieldset[@disabled]')->length);
        self::assertSame(0, $xpath->query('//form[@id="calendar-event-form"]//button[@type="submit"]')->length);
        self::assertSame(1, $xpath->query('//input[@name="localizations[es][slug]"][@readonly]')->length);
        self::assertSame(0, $xpath->query('//dialog[@data-calendar-directory-dialog]')->length);
    }

    public function testIndexShowsRealPageCountActiveTabAndEscapedEventWithReadableDate(): void
    {
        $html = (new CalendarHtmlRenderer())->index('/admin', 'fixture-token', [[
            'public_id'=>'00000000-0000-4000-8000-000000000001', 'status'=>'published', 'starts_local'=>'2030-02-05T17:30',
            'timezone'=>'UTC', 'localizations'=>['es'=>['title'=>'<script>title</script>']],
        ]], [], 'events', '', 2, true, true, new WebAdminShellContext('/admin', 'fixture-token', '/calendar'));
        $xpath = $this->xpath($html);
        self::assertSame(1, $xpath->query('//nav[contains(@class,"calendarAdmin-tabs")]/a[@aria-current="page"]')->length);
        self::assertSame('1 en esta página', $xpath->query('//*[contains(@class,"calendarAdmin-count")]')->item(0)->textContent);
        self::assertSame('<script>title</script>', $xpath->query('//a[@class="calendarAdmin-eventTitle"]')->item(0)->textContent);
        self::assertSame(0, $xpath->query('//script[not(@src)]')->length);
        self::assertStringContainsString('05/02/2030 · 17:30', $html);
        self::assertSame(2, $xpath->query('//nav[@aria-label="Paginación de eventos"]/a')->length);
    }

    public function testBrandIsAVisualFallbackAndNeverAnEventAttachment(): void
    {
        $root = sys_get_temp_dir() . '/calendar-logo-' . bin2hex(random_bytes(6));
        $fs = new \Symfony\Component\Filesystem\Filesystem();
        try {
            $fs->mkdir([$root.'/App/config', $root.'/public/assets']);
            file_put_contents($root.'/App/config/webadmin-brand.php', "<?php return ['name'=>'Demo', 'logo'=>'/assets/project.svg'];");
            file_put_contents($root.'/public/assets/project.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
            $shell = new WebAdminShellContext('/admin', 'token', '/calendar', brand: WebAdminBrand::forProject($root));
            $renderer = new CalendarHtmlRenderer();
            $index = $renderer->index('/admin', 'token', [['public_id'=>'event']], [], 'events', '', 1, false, true, $shell);
            self::assertSame(1, $this->xpath($index)->query('//tbody//img[@src="/assets/project.svg" and @alt=""]')->length);
            $editor = $this->xpath($renderer->event('/admin', 'token', [], [], ['es'], 'UTC', true, true, true, true, $shell));
            self::assertSame(1, $editor->query('//*[@data-calendar-media-empty and not(@hidden)]//img[@src="/assets/project.svg"]')->length);
            self::assertSame(1, $editor->query('//input[@name="featured_media_id" and @value=""]')->length);
            self::assertSame(1, $editor->query('//*[@data-calendar-media-preview and @hidden]')->length);
        } finally {
            $fs->remove($root);
        }
    }

    public function testEmptyCalendarAndSearchDoNotRenderAnEmptyTableOrPager(): void
    {
        $context = new WebAdminShellContext('/admin','fixture-token','/calendar');
        foreach (['','Ausente'] as $search) {
            $html = (new CalendarHtmlRenderer())->index('/admin','fixture-token',[],[],'events',$search,1,false,true,$context);
            $xpath = $this->xpath($html);
            self::assertSame(0,$xpath->query('//table | //nav[@aria-label="Paginación de eventos"]')->length);
            self::assertSame($search === '' ? 0 : 1,$xpath->query('//a[contains(@class,"webadminAction") and text()="Limpiar búsqueda"]')->length);
            self::assertSame(1,$xpath->query('//a[contains(@class,"webadminAction--primary") and @href="/admin/calendar/events/new"]')->length);
        }
    }

    public function testDirectoryCreationIsAStandaloneDialogAndErrorsStayVisible(): void
    {
        $renderer = new CalendarHtmlRenderer();
        $context = new WebAdminShellContext('/admin','fixture-token','/calendar');
        $item = ['public_id'=>'00000000-0000-4000-8000-000000000001','name'=>'Uno <dos>','lock_version'=>1];
        foreach (['categories','organizers','venues'] as $kind) {
            $rows = [$kind=>[$item]];
            $xpath = $this->xpath($renderer->index('/admin','fixture-token',[],$rows,$kind,'',1,false,true,$context));
            $form = '//details[@data-webadmin-dialog]/div[@data-webadmin-dialog-body]/form[@data-calendar-directory-mode="create"]';
            self::assertSame(1,$xpath->query($form.'[@action="/admin/calendar/directories/save"]/input[@name="csrf" and @value="fixture-token"]')->length);
            self::assertSame(1,$xpath->query($form.'/input[@name="kind" and @value="'.$kind.'"]')->length);
            self::assertSame(0,$xpath->query('//form//form | //dialog//details[@data-webadmin-dialog]')->length);
            self::assertSame(1,$xpath->query('//li/a[contains(@class,"webadminAction") and @aria-label="Editar Uno <dos>"]')->length);
            $readonly = $this->xpath($renderer->index('/admin','fixture-token',[],$rows,$kind,'',1,false,false,$context));
            self::assertSame(0,$readonly->query('//form[@data-calendar-directory-form] | //ul[@class="calendarAdmin-directoryList"]//a')->length);
            $edit = $this->xpath($renderer->index('/admin','fixture-token',[],$rows,$kind,'',1,false,true,$context,$item));
            self::assertSame(1,$edit->query('//*[@id="calendar-directory-editor"]/form[@data-calendar-directory-mode="edit"]')->length);
            $errors = $this->xpath($renderer->index('/admin','fixture-token',[],$rows,$kind,'',1,false,true,$context,null,['name'=>'invalid']));
            self::assertSame(1,$errors->query('//*[@id="calendar-directory-editor"]/form[@data-calendar-directory-mode="create"]')->length);
            self::assertSame(0,$errors->query('//details[@data-webadmin-dialog]//form[@data-calendar-directory-form]')->length);
        }
    }

    public function testDayTabRequiresMigrationInBothListAndEventEditor(): void
    {
        $renderer = new CalendarHtmlRenderer();
        $shell = new WebAdminShellContext('/panel', 'test', '/calendar');
        foreach ([false, true] as $ready) {
            $screens = [
                $renderer->index('/panel', 'test', [], [], 'events', '', 1, false, false, $shell, daysReady: $ready),
                $renderer->event('/panel', 'test', [], [], ['en'], 'UTC', false, false, false, false, $shell, daysReady: $ready),
            ];
            foreach ($screens as $screen) {
                self::assertSame((int)$ready, $this->xpath($screen)->query('//nav/a[@href="/panel/calendar/days"]')->length);
            }
        }
    }

    public function testDayWorkspaceShowsTheLegendAndRulesWithNoJavascriptOrEditPermission(): void
    {
        $renderer = new CalendarHtmlRenderer();
        $shell = new WebAdminShellContext('/panel', 'test', '/calendar');
        $plan = ['scope'=>'first', 'lock_version'=>8, 'types'=>[[
            'id'=>'open', 'labels'=>['en'=>'Open <script>', 'fr'=>'Ouvert'], 'color'=>'#21803B', 'symbol'=>'bridge',
            'hours'=>[['08:30', '12:00']], 'notes'=>['en'=>'<img src=x>'],
        ]], 'ranges'=>[
            ['start'=>'2027-01-11', 'end'=>'2027-01-15', 'type'=>'open', 'weekdays'=>[1, 3]],
            ['start'=>'2027-01-13', 'end'=>'2027-01-13', 'type'=>'', 'weekdays'=>[3]],
        ]];
        foreach ([false, true] as $edit) {
            $screen = $renderer->days('/panel', 'secret', [
                'scopes'=>[''=>'All', 'first'=>'First & second'], 'plan'=>$plan, 'can_edit'=>$edit,
            ], ['en','fr'], $shell);
            $xp = $this->xpath($screen);
            self::assertSame(1, $xp->query('//nav/a[@href="/panel/calendar/days" and @aria-current="page"]')->length);
            self::assertSame(1, $xp->query('//form[@data-days-scope and @method="get"]/label/select/option[@value="first" and @selected]')->length);
            self::assertSame(1, $xp->query('//ol[@data-days-list="types"]//svg[@data-calendar-day-symbol="bridge"]/rect[@fill="#21803B"]')->length);
            self::assertSame(2, $xp->query('//ol[@data-days-list="ranges"]/li')->length);
            self::assertStringContainsString('08:30–12:00', $screen);
            self::assertStringContainsString('11/01/2027 – 15/01/2027', $screen);
            self::assertStringContainsString('13/01/2027 · Sin color', $screen);
            self::assertSame(0, $xp->query('//script[not(@src)] | //ol//img | //form//form | //*[@style]')->length);
            self::assertSame((int)$edit, $xp->query('//form[@data-days-save and @hidden and @action="/panel/calendar/days"]/input[@name="csrf" and @value="secret"]')->length);
            self::assertSame(2 * (int)$edit, $xp->query('//dialog[@data-days-editor and @aria-labelledby]')->length);
            self::assertSame(2 * (int)$edit, $xp->query('//input[@data-days-label]')->length);
            self::assertSame(0, $xp->query('//input[@data-days-label="es"]')->length);
            self::assertSame(2 * (int)$edit, $xp->query('//button[@data-days-add and @hidden]')->length);
            if ($edit) {
                $json = $xp->query('//form[@data-days-save]/input[@name="plan"]')->item(0)->getAttribute('value');
                self::assertSame($plan, json_decode($json, true, 12, JSON_THROW_ON_ERROR));
            }
        }
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try { $document->loadHTML($html); } finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
        return new DOMXPath($document);
    }
}
