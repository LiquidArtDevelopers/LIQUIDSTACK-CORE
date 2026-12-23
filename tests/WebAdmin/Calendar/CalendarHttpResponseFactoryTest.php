<?php
declare(strict_types=1);

use App\Core\WebAdmin\Calendar\Http\CalendarHttpResponseFactory;
use PHPUnit\Framework\TestCase;

final class CalendarHttpResponseFactoryTest extends TestCase
{
    public function testOnlyHtmlAllowsSameOriginReferrersForNativeFormSubmissions():void
    {
        $factory=new CalendarHttpResponseFactory();
        foreach ([$factory->html(200,'<form></form>'),$factory->html(422,'Invalid input'),$factory->html(200,'')] as $response) {
            self::assertSame('same-origin',$response->headers()['Referrer-Policy']);
            self::assertStringContainsString('no-store',$response->headers()['Cache-Control']);
            self::assertStringContainsString("form-action 'self'",$response->headers()['Content-Security-Policy']);
        }
        foreach ([$factory->plain(400,'Bad request'),$factory->json(200,['ok'=>true]),$factory->redirect('/admin/calendar')] as $response) {
            self::assertSame('no-referrer',$response->headers()['Referrer-Policy']);
        }
    }
}
