<?php

declare(strict_types=1);

namespace Tests\Communications;

use App\Core\Communications\{CampaignDraft, Communications, CommunicationsView};
use App\Core\Http\Request;
use App\Core\Modules\ModuleRuntimeContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CommunicationsDeliveryTest extends TestCase
{
    public function testHealthRequiresARecentSuccessfulWorkerAndNoAlert(): void
    {
        $base = sys_get_temp_dir() . '/delivery-' . bin2hex(random_bytes(6));
        $fs = new Filesystem();
        $stamp = $base . '/private/mail.json';
        try {
            $fs->mkdir([$base . '/project/App/config', $base . '/private/media']);
            $fs->dumpFile($base . '/project/App/config/communications.php',
                "<?php return ['permission'=>'portal','worker_status'=>'mail.json','manage_sender'=>true];");
            $service = new Communications(new ModuleRuntimeContext($base . '/project',
                ['LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT'=>$base . '/private/media']));
            self::assertTrue($service->senderEnabled);
            self::assertSame('unknown', $service->worker()['state']);
            foreach ([
                [0, true, false, 'ready'], [0, false, false, 'error'], [0, true, true, 'error'],
                [-160, true, false, 'stale'], [500, true, false, 'unknown'],
            ] as [$offset,$ok,$alert,$expected]) {
                $utc = gmdate('Y-m-d\TH:i:s', time() + $offset) . '.000120+00:00';
                $fs->dumpFile($stamp, json_encode(compact('utc','ok','alert'), JSON_THROW_ON_ERROR));
                self::assertSame($expected, $service->worker()['state']);
            }
            $fs->dumpFile($stamp, '{"ok":true}');
            self::assertSame('unknown', $service->worker()['state']);
        } finally {
            $fs->remove($base);
        }
    }

    public function testHistoryRequiresExplicitPermissionForSettingsAndDoesNotAssumeHealth(): void
    {
        $vm = ['history'=>[], 'worker'=>['state'=>'unknown','utc'=>'']];
        $html = CommunicationsView::render('/gestion/communications', 'csrf', $vm);
        self::assertStringNotContainsString('view=sender', $html);
        self::assertStringContainsString('Estado del envío automático desconocido', $html);
        $vm['worker'] = ['state'=>'ready','utc'=>gmdate('c')];
        $html = CommunicationsView::render('/gestion/communications', 'csrf', ['canConfigure'=>true] + $vm);
        self::assertStringContainsString('Envío automático activo', $html);
        self::assertStringContainsString('/gestion/communications?view=sender', $html);
    }

    public function testSenderAndQueueFormsRespectTheRequestContract(): void
    {
        $post = static fn(array $fields): bool => CampaignDraft::accepts(Request::fromInput(
            ['REQUEST_METHOD'=>'POST', 'REQUEST_URI'=>'/gestion/communications'],
            form:$fields, headers:['content-type'=>'application/x-www-form-urlencoded']
        ));
        $sender = ['action'=>'saveSender','name'=>'Eskola','from'=>'eskola@example.test','reply'=>'',
            'signature'=>"A\nB",'csrf'=>'csrf','id'=>'base'];
        self::assertTrue($post($sender));
        self::assertFalse($post($sender + ['recipients'=>['a']]));
        self::assertFalse($post($sender + ['password'=>['not plain']]));
        foreach (['pause','resume','retry','cancel'] as $action) {
            $control = ['action'=>$action,'csrf'=>'csrf','id'=>'34','revision'=>str_repeat('c', 64)];
            self::assertTrue($post($control));
            self::assertFalse($post(['revision'=>''] + $control));
            self::assertFalse($post($control + ['password'=>'a']));
        }
    }
}
