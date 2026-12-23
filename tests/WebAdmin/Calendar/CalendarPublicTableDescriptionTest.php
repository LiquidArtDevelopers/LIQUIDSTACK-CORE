<?php
declare(strict_types=1);

use App\Core\WebAdmin\Calendar\Public\CalendarPublicText;
use PHPUnit\Framework\TestCase;

final class CalendarPublicTableDescriptionTest extends TestCase
{
    public function testPublishedTableKeepsCellsAndSpansInItsOwnKeyboardScrollRegion(): void
    {
        $html=CalendarPublicText::description('<h2>Resultados</h2><table><caption>Jornada</caption><thead><tr><th scope="col" colspan="3">Encuentro</th></tr></thead><tbody><tr><td rowspan="2">TEAM</td><td>16:30</td><td>B.BERRI</td></tr><tr><td>18:30</td><td>AIETE</td></tr></tbody></table>',2,'Tabla de datos del evento');
        $dom=new DOMDocument();@$dom->loadHTML($html);
        $xpath=new DOMXPath($dom);
        self::assertSame(1,$xpath->query('//div[@role="region"][@tabindex="0"][@aria-label="Tabla de datos del evento"]/table')->length);
        self::assertSame(1,$xpath->query('//h3[text()="Resultados"]')->length);
        self::assertSame(1,$xpath->query('//th[@colspan="3"][@scope="col"]')->length);
        self::assertSame(1,$xpath->query('//td[@rowspan="2"][text()="TEAM"]')->length);
        self::assertSame(5,$xpath->query('//tbody//td')->length);
        self::assertStringContainsString('B.BERRI',$dom->textContent);
    }

    public function testRenderingDropsUnsafeTableAttributesAndExecutableElements(): void
    {
        $html=CalendarPublicText::description('<table style="width:9999px" onclick="evil()"><tr><td colspan="999" rowspan="0" style="color:red">Datos<script>evil()</script></td><th scope="invalid">Cabecera</th></tr></table><iframe src="https://evil.invalid"></iframe>',2,'Tabla "segura"');
        self::assertStringNotContainsString('style=',$html);
        self::assertStringNotContainsString('onclick',$html);
        self::assertStringNotContainsString('script',$html);
        self::assertStringNotContainsString('iframe',$html);
        self::assertStringNotContainsString('colspan=',$html);
        self::assertStringNotContainsString('rowspan=',$html);
        self::assertStringNotContainsString('scope=',$html);
        self::assertStringContainsString('aria-label="Tabla &quot;segura&quot;"',$html);
        self::assertStringContainsString('<td>Datos</td>',$html);
    }

    public function testPlainTextAndMultipleTablesRemainIndependentAndLocalized(): void
    {
        self::assertSame('<p>Texto &quot;seguro&quot;</p>',CalendarPublicText::description('Texto "seguro"'));
        foreach(['es','eu','en'] as $locale){
            $label=CalendarPublicText::labels($locale)['event_table'];
            $html=CalendarPublicText::description('<table><tr><td>Uno</td></tr></table><p>Separación</p><table><tr><td>Dos</td></tr></table>',3,$label);
            self::assertSame(2,substr_count($html,'class="sectionCalendarEvent01-table"'));
            self::assertSame(2,substr_count($html,'aria-label="'.$label.'"'));
            self::assertStringContainsString('<p>Separación</p>',$html);
        }
    }
}
