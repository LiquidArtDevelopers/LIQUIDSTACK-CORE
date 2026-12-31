<?php

declare(strict_types=1);

namespace Tests\Communications;

use App\Core\Communications\{CampaignQueue,Communications,PrivateReader,PrivatePublicationView};
use App\Core\Accounts\Domain\AccountPrincipal;
use App\Core\Http\{Request,Response};
use App\Core\WebAdmin\Mail\{WebAdminMailMessage,WebAdminMailTransportInterface,WebAdminMailConfigurationLoader,LocalCaptureSmtpWebAdminTransport};
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Tests\Communications\Fixtures\DeskRuntime;

require_once __DIR__.'/Fixtures/DeskRuntime.php';

final class CommunicationDeskTest extends TestCase
{
    private string $dir;
    private DeskRuntime $app;
    private Communications $service;
    private string $category;
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
    private const DRAFT = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/comm-desk-'.bin2hex(random_bytes(12));
        $this->app = new DeskRuntime($this->dir);
        $this->service = $this->app->service;
        $this->category = array_key_first($this->app->runtime->categories->memberships(DeskRuntime::MEMBER));
    }

    protected function tearDown(): void
    {
        unset($this->app,$this->service);
        gc_collect_cycles();
        (new Filesystem())->remove($this->dir);
    }

    private function request(array $form=[], array $query=[]): Response
    {
        $request = Request::fromInput(['REQUEST_METHOD'=>$form?'POST':'GET','REQUEST_URI'=>'/admin/communications',
            'HTTP_HOST'=>'portal.example.test','HTTPS'=>'on','REMOTE_ADDR'=>'127.0.0.1'], $query,$form,[],
            $form?['content-type'=>'application/x-www-form-urlencoded','origin'=>'https://portal.example.test']:[],
            $form?http_build_query($form):'');
        return $this->app->handle($request);
    }

    private function send(string $action, array $fields=[], int $status=200): array
    {
        $response = $this->request(['action'=>$action]+$fields+['csrf'=>DeskRuntime::TOKEN]);
        self::assertSame($status,$response->status(),substr($response->body(),0,200));
        return $status===403 || $status===400 ? [] : json_decode($response->body(),true,16,JSON_THROW_ON_ERROR);
    }

    private function upload(string $kind='image'): string
    {
        return $this->service->publications()->upload('operator',['kind'=>$kind,'name'=>'image.png',
            'mime'=>'image/png','data'=>self::PNG,'size'=>strlen(base64_decode(self::PNG))])['id'];
    }

    private function data(array $scope=['mode'=>0], string $suffix='', array $files=[]): array
    {
        return ['payload'=>json_encode(['step'=>2,'lang'=>'eu','origin'=>'','attachments'=>$files,'audience'=>$scope,
            'versions'=>['eu'=>['subject'=>'Berria','html'=>'<p>Kaixo!</p>'.$suffix],
                'es'=>['subject'=>'Novedad','html'=>'<p>¡Hola!</p>'.$suffix]]],JSON_THROW_ON_ERROR)];
    }

    private function enqueue(array $payload): int
    {
        $check = $this->send('check-mail',$payload);
        $queue = ['confirm'=>'1','id'=>$check['signature']]+$payload;
        $first = $this->send('queue-mail',$queue);
        self::assertSame($first,$this->send('queue-mail',$queue));
        return $first['queued'];
    }

    private function dispatch(): array
    {
        $transport = new class implements WebAdminMailTransportInterface {
            public array $messages=[];
            public function send(WebAdminMailMessage $message): void
            {
                $this->messages[$message->recipientEmail()]=$message;
            }
        };
        $this->service->queue()->dispatch($transport,$this->service->audience($this->app->runtime)->resolve(...),$this->service->message(...));
        return $transport->messages;
    }

    /** Build the reader after Accounts authorization, using the in-memory memberships (no production DB connector). */
    private function reader(string $id): PrivateReader
    {
        $class = new \ReflectionClass(PrivateReader::class);
        $reader = $class->newInstanceWithoutConstructor();
        $class->getConstructor()->invoke($reader,$this->service->publications(),
            array_keys($this->app->runtime->categories->memberships($id)),'/portal');
        return $reader;
    }

    public function testPrivateReaderAndViewDoNotExposeDifferentAudiencesOrInventTranslations(): void
    {
        $denied=new AccountPrincipal(DeskRuntime::OTHER,'other@example.test','',[]);
        self::assertNull(PrivateReader::forAccount($this->app->context,$denied));
        self::assertSame('',PrivatePublicationView::render('avisos',[],'es','/portal'));
        $cover=$this->upload();
        $inline=$this->upload();
        $post=['kind'=>'noticias','id'=>'','revision'=>0,'icon'=>'noticias','audience'=>$this->category,
            'cover'=>'?view=file&id='.$cover,'alt'=>['eu'=>'Irudia "1"'],'es'=>['',''],
            'eu'=>['Elkarrizketa','<p>Kaixo!</p><img data-id="'.$inline.'">']];
        $entry=$this->send('save-post',['payload'=>json_encode($post)]);
        $notice=['kind'=>'avisos','id'=>'','revision'=>0,'icon'=>'clock','audience'=>'',
            'eu'=>['Bihar','Ordutegia'],'es'=>['Mañana','Horario']];
        for ($i=0;$i<2;$i++) $this->send('save-post',['payload'=>json_encode($notice)]);
        $first=$this->reader(DeskRuntime::MEMBER);
        $second=$this->reader(DeskRuntime::OTHER);
        $summary=$first->sections('es',true);
        self::assertSame(1,substr_count($summary['avisos'],'<dialog'));
        self::assertSame(2,substr_count($second->sections('es')['avisos'],'<dialog'));
        self::assertStringContainsString('Mañana',$summary['avisos']);
        self::assertStringContainsString('Bihar',$second->sections('eu')['avisos']);
        self::assertStringContainsString('lang="eu"',$summary['noticias']);
        self::assertStringContainsString('Noticias internas',$summary['noticias']);
        self::assertStringContainsString('Irudia &quot;1&quot;',$summary['noticias']);
        self::assertStringContainsString('aria-haspopup="dialog"',$summary['noticias']);
        self::assertStringNotContainsString('cid:',$summary['noticias']);
        self::assertStringNotContainsString('?view=file',$summary['noticias']);
        self::assertSame('',$second->sections('eu')['noticias']);
        foreach ([$cover,$inline] as $file) {
            self::assertStringContainsString('/portal/publication-image?entry='.$entry['id'].'&amp;file='.$file,$summary['noticias']);
            self::assertNull($second->image($entry['id'],$file));
            $response=$first->image($entry['id'],$file);
            self::assertSame(base64_decode(self::PNG),$response->body());
            self::assertSame('image/png',$response->headers()['Content-Type']);
            self::assertStringContainsString('no-store',$response->headers()['Cache-Control']);
        }
        $this->app->runtime->categories->replace(DeskRuntime::MEMBER,[],'',1,static fn()=>null,'eu');
        self::assertNull($this->reader(DeskRuntime::MEMBER)->image($entry['id'],$cover));
        $post['id']=$entry['id'];
        $post['revision']=1;
        $post['audience']='';
        $this->send('save-post',['payload'=>json_encode($post)]);
        self::assertStringContainsString('Kaixo!',$second->sections('eu')['noticias']);
        $this->send('delete-post',['id'=>$entry['id'],'revision'=>'2','confirm'=>'1']);
        self::assertNull($second->image($entry['id'],$inline));
        self::assertSame('',$second->sections('eu')['noticias']);
    }

    public function testPrivatePostAndFileFollowTheCurrentAudienceAndWithdrawal(): void
    {
        $file = $this->upload();
        $post = ['kind'=>'noticias','id'=>'','revision'=>0,'icon'=>'noticias','audience'=>$this->category,
            'cover'=>'?view=file&id='.$file,'alt'=>['eu'=>'Irudia'],'es'=>['',''],
            'eu'=>['Testua','<p onclick="test()">Kaixo</p><img data-id="'.$file.'" src="https://example.test/x"><script>test()</script>']];
        $entry = $this->send('save-post',['payload'=>json_encode($post)]);
        $store = $this->service->publications();
        self::assertSame([],$store->visible([],'eu'));
        self::assertNull($store->image($entry['id'],$file,[]));
        self::assertNull($store->image($entry['id'],$this->upload(),[$this->category]));
        $row = $store->visible([$this->category],'es')[0];
        self::assertSame('eu',$row['lang']);
        self::assertSame('Irudia',$row['alt']);
        self::assertStringContainsString('src="cid:'.$file.'"',$row['html']);
        self::assertStringNotContainsString('test()',$row['html']);
        self::assertStringNotContainsString('example.test',$row['html']);
        self::assertSame(base64_decode(self::PNG),$store->image($entry['id'],$file,[$this->category])['bytes']);
        $post['id']=$entry['id'];
        $this->send('save-post',['payload'=>json_encode($post)],409);
        $this->send('delete-post',['id'=>$entry['id'],'revision'=>'1','confirm'=>'1']);
        self::assertSame([],$store->visible([$this->category],'eu'));
        self::assertNull($store->image($entry['id'],$file,[$this->category]));
        $this->send('save-post',['payload'=>json_encode($entry)],409);
    }

    public function testPrivateDraftFilesVersionAndAuthorIsolation(): void
    {
        $file=$this->upload('attachment');
        $draft=['id'=>self::DRAFT,'revision'=>'0']+$this->data(['mode'=>0],'',[$file]);
        $this->send('save',$draft,200);
        $this->send('save',$draft,409);
        $this->send('save',['csrf'=>'bad']+$draft,403);
        $this->app->operator='second';
        $this->send('save',$draft,422);
        self::assertSame(404,$this->request([],['view'=>'file','id'=>$file])->status());
        $this->send('signature',['revision'=>'0','payload'=>'Hi'],403);
        $this->send('check-mail',['test'=>'1']+$this->data(),403);
        self::assertSame([],$this->service->publications()->entries('draft','second'));
        $this->app->operator='operator';
        $this->app->enabled=false;
        $this->send('delete',['revision'=>'1']+$draft,403);
        $this->app->enabled=true;
        $this->send('delete',['revision'=>'1']+$draft);
        $this->send('save',$draft,409);
    }

    public function testNoSilentChangesBetweenReviewAndConfirmation(): void
    {
        $payload=$this->data();
        $check=$this->send('check-mail',$payload);
        $confirm=['id'=>$check['signature'],'confirm'=>'1'];
        $this->send('queue-mail',$confirm+$this->data(['mode'=>0],'<p>Edit</p>'),409);
        $this->send('queue-mail',['id'=>$check['signature']]+$payload,409);
        $this->send('signature',['revision'=>'0','enabled'=>'1','payload'=>'<p>Firma</p>']);
        $this->send('queue-mail',$confirm+$payload,409);
        self::assertSame([],$this->service->queue()->history());
        $this->send('check-mail',$this->data(['mode'=>3,'external'=>[['not-an-email','eu']]]),422);
        $this->send('check-mail',$this->data(['mode'=>3,'external'=>[['member0@example.test','es']]]),422);
        $this->send('check-mail',['test'=>'1']+$this->data(['mode'=>0,'external'=>[['extra@example.test','es']]]),422);
    }

    public function testExternalCannotBypassMissingPermissionsEvenAfterConfirmation(): void
    {
        $this->app->runtime->roles->setDirectPermissions(DeskRuntime::OTHER,[],1);
        $this->send('check-mail',$this->data(['mode'=>3,'external'=>[['member1@example.test','es']]]),422);
        $id=$this->enqueue($this->data(['mode'=>3,'external'=>[['later@example.test','eu']]]));
        $accounts=new \App\Core\Accounts\Persistence\AccountsRepository($this->app->pdo);
        $accounts->provision('33333333-3333-4333-8333-333333333333','later@example.test','Cuenta 3',null,[],time());
        self::assertSame([],$this->dispatch());
        self::assertSame(1,$this->service->queue()->detail($id)['skipped']);
    }

    public function testBilingualCampaignFrozenSignatureAndActualMimeWithoutSmtp(): void
    {
        $logo=$this->upload();
        $file=$this->upload('attachment');
        $this->send('signature',['revision'=>'0','enabled'=>'1','payload'=>'<p>Firma</p><img data-id="'.$logo.'">']);
        $id=$this->enqueue($this->data(['mode'=>0,'external'=>[['extra@example.test','es']]],'<img data-id="'.$logo.'">',[$file]));
        $this->send('signature',['revision'=>'1','enabled'=>'1','payload'=>'<p>Distinta</p>']);
        $messages=$this->dispatch();
        self::assertCount(3,$messages);
        self::assertSame('Berria',$messages['member0@example.test']->subject());
        self::assertSame('Novedad',$messages['member1@example.test']->subject());
        $message=$messages['extra@example.test'];
        self::assertStringContainsString('¡Hola!',$message->textBody());
        self::assertStringContainsString('Firma',$message->textBody());
        self::assertStringNotContainsString('Distinta',$message->textBody());
        self::assertCount(2,$message->attachments());
        self::assertStringContainsString('cid:'.$logo.'@inline',$message->htmlBody());
        $mail = new class(true) extends PHPMailer {
            public string $mime='';
            public function send(): bool
            {
                $this->preSend();
                $this->mime=$this->getSentMIMEMessage();
                return true;
            }
        };
        $config=(new WebAdminMailConfigurationLoader())->load($this->app->context->environment());
        (new LocalCaptureSmtpWebAdminTransport($config, static fn()=>$mail))->send($message);
        self::assertStringContainsString('Content-ID: <'.$logo.'@inline>',$mail->mime);
        self::assertStringContainsString('Content-Disposition: attachment',$mail->mime);
        self::assertSame('completed',$this->service->queue()->detail($id)['status']);
    }

    public function testCategoryRevocationBeforeWorkerPreventsDelivery(): void
    {
        $id=$this->enqueue($this->data(['mode'=>1,'match'=>'every','tags'=>[$this->category],
            'additions'=>[DeskRuntime::OTHER],'excluded'=>['member1@example.test']]));
        $this->app->runtime->categories->replace(DeskRuntime::MEMBER,[],'',1,static fn()=>null,'eu');
        self::assertSame([],$this->dispatch());
        self::assertSame(1,$this->service->queue()->detail($id)['skipped']);
    }
}
