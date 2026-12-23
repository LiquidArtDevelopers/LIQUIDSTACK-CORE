<?php
declare(strict_types=1);
namespace Tests\Accounts;
use App\Core\Accounts\Persistence\AccountsRepository;
use App\Core\Accounts\Security\LocalCredentialVerifier;
use App\Core\Modules\Accounts\AccountsMigrationProvider;
use App\Core\Modules\Migrations\MigrationScope;
use PDO;
use PHPUnit\Framework\TestCase;

/** Real simultaneous transactions on an isolated temporary SQLite database. */
final class AccountsConcurrencyTest extends TestCase
{
    public function testTwoResetConsumersCanCommitOnlyOneCredentialChange():void
    {
        if(!function_exists('proc_open')){$this->markTestSkipped('Process creation is unavailable.');}
        $database=tempnam(sys_get_temp_dir(),'lsacc_db_');$barrier=tempnam(sys_get_temp_dir(),'lsacc_go_');$worker=tempnam(sys_get_temp_dir(),'lsacc_worker_');$fixture=tempnam(sys_get_temp_dir(),'lsacc_fixture_');
        self::assertIsString($database);self::assertIsString($barrier);self::assertIsString($worker);self::assertIsString($fixture);
        unlink($barrier);$processes=[];$pdo=null;
        try{
            $pdo=new PDO('sqlite:'.$database,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$pdo->exec('PRAGMA foreign_keys=ON');$pdo->exec('PRAGMA busy_timeout=5000');
            foreach(AccountsMigrationProvider::migrations()as$m){foreach($m->statementsFor('sqlite',MigrationScope::forTablePrefix('accounts','ls_accounts_'))as$sql){$pdo->exec($sql);}}
            $repo=new AccountsRepository($pdo);$id='11111111-1111-4111-8111-111111111111';$now=1800000000;
            $repo->provision($id,'concurrency@example.invalid','Matrix',(new LocalCredentialVerifier())->hash('OldPassword!42'),['portal'],$now);
            $repo->issueReset($id,str_repeat('a',64),$now,$now+120);
            $core=dirname((new \ReflectionClass(AccountsRepository::class))->getFileName(),3);
            file_put_contents($fixture,json_encode(['core'=>$core,'database'=>$database,'barrier'=>$barrier,'hash'=>str_repeat('a',64),'now'=>$now],JSON_THROW_ON_ERROR));
            file_put_contents($worker, <<<'PHP'
<?php
declare(strict_types=1);
$data=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
spl_autoload_register(static function(string $class)use($data):void{
    $prefix='App\\Core\\';if(!str_starts_with($class,$prefix)){return;}
    $path=$data['core'].'/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
    if(is_file($path)){require $path;}
});
try{
    $pdo=new PDO('sqlite:'.$data['database'],null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$pdo->exec('PRAGMA foreign_keys=ON');$pdo->exec('PRAGMA busy_timeout=5000');
    $repo=new \App\Core\Accounts\Persistence\AccountsRepository($pdo);
    $hash=(new \App\Core\Accounts\Security\LocalCredentialVerifier())->hash('NewPassword!42');
    $deadline=microtime(true)+5;while(!is_file($data['barrier'])){if(microtime(true)>$deadline){exit(30);}usleep(1000);}
    $repo->completeReset($data['hash'],$hash,$data['now']);exit(0);
}catch(\App\Core\Accounts\Domain\InvalidActionToken){exit(10);}
catch(Throwable $e){fwrite(STDERR,get_class($e));exit(20);}
PHP);
            for($i=0;$i<2;$i++){
                $pipes=[];$process=proc_open([PHP_BINARY,'-d','zend.exception_ignore_args=1',$worker,$fixture],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
                self::assertIsResource($process);fclose($pipes[0]);$processes[]=[$process,$pipes];
            }
            file_put_contents($barrier,'go');$codes=[];
            foreach($processes as[$process,$pipes]){
                $output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
                $codes[]=proc_close($process);self::assertSame('',$output);self::assertSame('',$errors);
            }
            $processes=[];sort($codes);self::assertSame([0,10],$codes);
            self::assertSame(2,(int)$pdo->query('SELECT auth_version FROM ls_accounts_accounts')->fetchColumn());
            self::assertSame(1,(int)$pdo->query('SELECT COUNT(*) FROM ls_accounts_action_tokens WHERE consumed_at IS NOT NULL')->fetchColumn());
            self::assertTrue(password_verify('NewPassword!42',$repo->credentialByEmail('concurrency@example.invalid')['password_hash']));
        }finally{
            foreach($processes as[$process,$pipes]){if(is_resource($process)){proc_terminate($process);proc_close($process);}foreach($pipes as$pipe){if(is_resource($pipe)){fclose($pipe);}}}
            $pdo=null;
            foreach([$database,$database.'-journal',$barrier,$worker,$fixture]as$path){if(is_string($path)&&is_file($path)){@unlink($path);}}
        }
    }
}
