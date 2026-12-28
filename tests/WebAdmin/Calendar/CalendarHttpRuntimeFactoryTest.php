<?php
declare(strict_types=1);
use App\Core\Database\PdoConnectionFactoryInterface;
use App\Core\Modules\ConfiguredModuleDatabaseConnectionResolver;
use App\Core\Modules\Migrations\ConfiguredMigrationScopeFactory;
use App\Core\Modules\Migrations\MigrationApplyOptions;
use App\Core\Modules\Migrations\MigrationCatalog;
use App\Core\Modules\Migrations\MigrationRunner;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\WebAdmin\Calendar\Http\CalendarHttpRuntimeFactory;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CalendarHttpRuntimeFactoryTest extends TestCase
{
    public function testAdminOnlyInstallBuildsCalendarWithNativeAuthAndSharedPdo():void
    {
        $fs=new Filesystem();$root=sys_get_temp_dir().'/calendar-runtime-'.bin2hex(random_bytes(8));$fs->mkdir($root.'/App/config/modules');
        $fs->dumpFile($root.'/composer.json',json_encode(['require'=>['liquidstack/webadmin'=>'*']],JSON_THROW_ON_ERROR));
        $fs->dumpFile($root.'/App/config/langs.php',"<?php return ['es','eu'];");
        $fs->dumpFile($root.'/App/config/modules/webadmin.php',"<?php return ['database'=>['table_prefix'=>'wa_']];");
        $previous=(string)ini_get('zend.exception_ignore_args');ini_set('zend.exception_ignore_args','1');
        try {
            $core=dirname(__DIR__,3);$registry=ModuleRegistry::forProject($root,$core);self::assertFalse($registry->isEnabled('blog'));self::assertFalse($registry->isEnabled('commerce'));
            $pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);$pdo->exec('PRAGMA foreign_keys=ON');
            $scopes=(new ConfiguredMigrationScopeFactory())->create($registry,$root);
            (new MigrationRunner())->apply($pdo,MigrationCatalog::fromRegistry($registry),$scopes,new MigrationApplyOptions(allowDestructive:true,backupConfirmed:true));
            $connection=new class($pdo) implements PdoConnectionFactoryInterface {public int $calls=0;public function __construct(private PDO $pdo){}public function connect():PDO{++$this->calls;return $this->pdo;}};
            $factory=new CalendarHttpRuntimeFactory($core,static fn(array $environment,string $profile):PdoConnectionFactoryInterface=>$connection);
            $environment=['RAIZ'=>'https://example.test','DEV_MODE'=>'0',WebAdminConfig::SECURITY_KEY_ENV=>rtrim(strtr(base64_encode(str_repeat('K',32)),'+/','-_'),'=')];
            $runtime=$factory->create(new ModuleRuntimeContext($root,$environment,true),(new WebAdminConfigLoader())->load($root,$environment));
            self::assertTrue($runtime->daysReady);
            self::assertSame(['' => 'Agenda general'], $runtime->service()->dayScopes());
            self::assertSame(1,$connection->calls);self::assertSame('wa_',$runtime->config()->tablePrefix());self::assertSame(['es','eu'],$runtime->languages());self::assertSame('UTC',$runtime->timezone());self::assertSame([],$runtime->repository()->listEvents());self::assertNull($runtime->previewUrl(['status'=>'published','localizations'=>['es'=>['slug'=>'evento']]],'es'));
            self::assertContains('/calendar',array_map(static fn($item):string=>$item->suffix(),$runtime->navigation()->items()));
            self::assertContains('/media',array_map(static fn($item):string=>$item->suffix(),$runtime->navigation()->items()));
            $fs->dumpFile($root.'/App/config/calendar-collections.php', '<?php return ["unknown"=>[]];');
            $unavailable = $factory->create(new ModuleRuntimeContext($root,$environment,true), $runtime->config());
            self::assertFalse($unavailable->daysReady);
            self::assertSame([], $unavailable->repository()->listEvents());
        } finally {ini_set('zend.exception_ignore_args',$previous);$fs->remove($root);}
    }
}
