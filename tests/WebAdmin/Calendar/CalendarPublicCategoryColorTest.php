<?php
declare(strict_types=1);
use App\Core\WebAdmin\Calendar\Public\CalendarPublicPage;
use PHPUnit\Framework\TestCase;

final class CalendarPublicCategoryColorTest extends TestCase
{
    public function testCategoryBackgroundBeatsTheLateBaseClassAndPublishesItsComputedInk():void
    {
        $page=new CalendarPublicPage('index','es','/eventos/','Title','Description',['categories'=>[['color'=>'#246a93'],['color'=>'#dddddd']]],[]);
        $css=$page->categoryCss();
        self::assertStringContainsString('.calendarCategory.calendarCategory--bbb0d3927527{background-color:#246a93;color:#ffffff;--calendar-category-ink:#ffffff;}',$css);
        self::assertStringContainsString('background-color:#dddddd;color:#000000;--calendar-category-ink:#000000;',$css);
        self::assertSame(2,substr_count($css,'.calendarCategory.calendarCategory--'));
    }
    public function testOnlyValidatedHexadecimalValuesCanProduceDynamicCssRules():void
    {
        $page=new CalendarPublicPage('index','es','/eventos/','Title','Description',['categories'=>[['color'=>'url(https://outside.invalid)'],['color'=>'#fff;}</style><script>bad()</script>'],['color'=>'#abc'],['color'=>['nested']]]],[]);
        self::assertSame('',$page->categoryCss());
    }
}
