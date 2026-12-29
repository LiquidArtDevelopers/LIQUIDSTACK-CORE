<?php

declare(strict_types=1);

use App\Core\Support\Paths;
use App\Core\WebAdmin\Documents\DocumentLibrary;
use PHPUnit\Framework\TestCase;
use function App\Core\Support\controller;

final class DocumentLibraryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = Paths::projectRoot();
        Paths::setProjectRoot(dirname(__DIR__, 3) . '/stubs');
    }

    protected function tearDown(): void
    {
        Paths::setProjectRoot($this->root);
    }

    private function file(string $name, ?string $date = null): array
    {
        $id = rawurlencode($name);
        return [
            'type' => 'document', 'placement' => $date === null ? 'fixed' : 'dated', 'date' => $date,
            'title' => ['es' => 'Acta ' . $name, 'eu' => 'Akta ' . $name], 'bytes' => 1025,
            'open' => '/files?id=' . $id . '&mode=open', 'download' => '/files?id=' . $id . '&mode=download',
        ];
    }

    private function xpath(string $html): DOMXPath
    {
        $dom = new DOMDocument();
        $dom->loadHTML('<!doctype html><meta charset="UTF-8"><body>' . $html . '</body>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        return new DOMXPath($dom);
    }

    public function testFixedAndDatedDocumentsUseTheSameNativeLibraryAndOpenCurrentYear(): void
    {
        $year = (int) (new DateTimeImmutable('now', new DateTimeZone('Europe/Madrid')))->format('Y');
        $files = [
            $this->file('A', "$year-01-02"), $this->file('B', "$year-02-01"),
            $this->file('C', "$year-01-03"), $this->file('D', "$year-01-03"),
            $this->file('E', ($year + 1) . '-01-01'), $this->file('F'),
            ['type' => 'timetable'] + $this->file('Privado'),
        ];
        $html = DocumentLibrary::render($files, 'eu', 'member-files', true);
        $x = $this->xpath($html);
        self::assertSame(2, $x->query('//*[@id="member-files" and @lang="eu"]/div/section')->length);
        self::assertSame(1, $x->query('//*[@id="member-files-fixed"]//details[@open]//li')->length);
        self::assertSame((string) $year, $x->evaluate('string(//*[@id="member-files-archive"]//details[@open]/summary/h3)'));
        self::assertSame((string) ($year + 1), $x->evaluate('string(//*[@id="member-files-archive"]//article[1]//h3)'));
        $active = '//*[@id="member-files-archive"]//details[@open]';
        self::assertSame('Otsaila', $x->evaluate("string(($active//h4)[1])"));
        self::assertSame('Urtarrila', $x->evaluate("string(($active//h4)[2])"));
        self::assertSame("$year/01/03", $x->evaluate("string(($active//time)[2])"));
        self::assertSame(2, $x->query("//time[@datetime='$year-01-03']/../../ul/li")->length);
        self::assertSame(6, $x->query('//li/a[@target="_blank" and @rel="noopener noreferrer" and @data-family-pdf]')->length);
        self::assertSame(6, $x->query('//li/a[@download and not(@target) and not(@data-family-pdf)]')->length);
        self::assertSame('Ireki · Akta F', $x->evaluate('string(//a[@data-family-pdf="Akta F"]/@aria-label)'));
        self::assertSame('Deskargatu', $x->evaluate('string(//a[@download])'));
        self::assertStringContainsString("PDF · 2\u{00a0}KiB", $html);
        self::assertStringNotContainsString('Privado', $html);
        self::assertStringNotContainsString('data-lang=', $html);
        self::assertSame('Hilabetea', json_decode($x->evaluate('string(//@data-pager)'), true, 16, JSON_THROW_ON_ERROR)['month']);
    }

    public function testPlacementCanDriveIndependentResourcesWithoutEmptyTabsOrColumns(): void
    {
        $a = $this->file('A');
        $b = $this->file('B');
        $old = $this->file('Old', '2025-11-30');
        $new = $this->file('New', '2026-01-03');
        $groups = DocumentLibrary::split([$a, $old, ['type' => 'timetable'] + $a, $b, $new,
            ['placement' => 'other'] + $b, $this->file('Bad', '2026-02-29')]);
        self::assertSame(['fixed' => [$a, $b], 'dated' => [$new, $old]], $groups);
        $fixed = DocumentLibrary::render($groups['fixed'], 'es', 'reference');
        $archive = DocumentLibrary::render($groups['dated'], 'es', 'history');
        self::assertStringNotContainsString('documentLibrary-archive', $fixed);
        self::assertStringNotContainsString('documentLibrary-fixed', $archive);
        $x = $this->xpath($fixed . $archive);
        self::assertSame(2, $x->query('//*[@id="reference-fixed"]//li')->length);
        self::assertSame(2, $x->query('//*[@id="history-archive"]//li')->length);
        self::assertSame('', DocumentLibrary::render(DocumentLibrary::split([$a])['dated'], 'eu'));
    }

    public function testArchiveOnlyDefaultsToNewestAvailableYearWithNoViewer(): void
    {
        $x = $this->xpath(DocumentLibrary::render([
            $this->file('Uno', '2000-02-29'), $this->file('Dos', '2001-11-18'),
        ], 'es'));
        self::assertSame(0, $x->query('//*[@class="documentLibrary-fixed"] | //*[@data-family-pdf]')->length);
        self::assertSame('2001', $x->evaluate('string(//details[@open]/summary/h3)'));
        self::assertSame('18/11/2001', $x->evaluate('string(//time)'));
        self::assertSame('Noviembre', $x->evaluate('string(//h4)'));
        self::assertSame('/files?id=Dos&mode=open', $x->evaluate('string(//a[@target]/@href)'));
        self::assertSame('/files?id=Dos&mode=download', $x->evaluate('string(//a[@download]/@href)'));
    }

    public function testOnlyValidRowsBecomeLinksAndLabelsAreEscaped(): void
    {
        $file = $this->file('A');
        $invalid = [
            ['type' => 'timetable'], ['placement' => 'other'], ['title' => ['es' => ' ']],
            ['open' => 'https://example.test/a'], ['download' => '//example.test/a'], ['open' => '/%2fother'],
            ['open' => '/%2e%2e/a'], ['open' => '/x%0d%0aevil'], ['download' => '/\\example.test'],
            ['open' => 'javascript:alert(1)'], ['download' => '/" onload=alert(1)'], ['bytes' => 0],
            ['placement' => 'dated', 'date' => '2025-02-29'], ['placement' => 'dated'],
        ];
        self::assertSame('', DocumentLibrary::render(array_map(fn ($bad) => $bad + $file, $invalid), 'es'));
        $title = '«Informe» <b>"x" & y</b>';
        $x = $this->xpath(DocumentLibrary::render([
            ['date' => '', 'title' => ['es' => $title], 'audience' => ['internal' => 'Hidden']] + $file,
        ], 'es', '" onload="bad', true));
        self::assertSame($title, $x->evaluate('string(//a/@data-family-pdf)'));
        self::assertSame(0, $x->query('//b | //*[@onload] | //*[@class="documentLibrary-archive"]')->length);
        self::assertSame(1, $x->query('//*[@id="documents"]//li')->length);
        self::assertStringNotContainsString('Hidden', $x->evaluate('string(//body)'));
    }

    public function testNoTruncationAtTheResourceLimitsOrDuplicateSectionIds(): void
    {
        $files = [];
        for ($i = 0; $i < 110; $i++) {
            $files[] = $this->file((string) $i);
            $files[] = $this->file('Same' . $i, '2099-12-01');
        }
        for ($year = 2000; $year < 2050; $year++) $files[] = $this->file((string) $year, "$year-02-01");
        $x = $this->xpath(DocumentLibrary::render($files, 'es', 'library') . DocumentLibrary::render([$files[0]], 'eu', 'other'));
        self::assertSame(270, $x->query('//*[@id="library"]//li/a[@download]')->length);
        $ids = [];
        foreach ($x->query('//*[@id]') as $node) $ids[] = $node->getAttribute('id');
        self::assertSame($ids, array_unique($ids));
    }

    public function testExistingSingleLinksRetainTheirInlineBindingAndHeading(): void
    {
        $entry = ['documents' => [[
            'title' => 'Norma', 'href' => '/docs/1', 'inline' => ['provider' => 'atss-content', 'key' => 'document_1'],
        ]]];
        $groups = [['title' => 'Normas', 'periods' => [['entries' => [$entry]]]]];
        $key = 'sectionDocumentLibrary01_00_heading';
        $previous = $GLOBALS[$key] ?? null;
        try {
            $GLOBALS[$key] = (object) ['text' => 'Documentos originales'];
            $custom = DocumentLibrary::render([$this->file('Uno')], 'es');
            self::assertStringNotContainsString('Documentos originales', $custom);
            $x = $this->xpath(controller('sectionDocumentLibrary01', 0, ['groups' => $groups]));
            self::assertSame('Documentos originales', $x->evaluate('string(//*[@id="document-library-00"]/h2)'));
            self::assertSame('Norma', $x->evaluate('string(//a[@data-lang="document_1" and @data-inline-provider="atss-content"])'));
            self::assertSame(0, $x->query('//a[@target or @download]')->length);
        } finally {
            if ($previous === null) unset($GLOBALS[$key]);
            else $GLOBALS[$key] = $previous;
        }
    }
}
