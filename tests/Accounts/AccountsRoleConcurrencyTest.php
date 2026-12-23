<?php
declare(strict_types=1);
namespace Tests\Accounts;
use App\Core\Accounts\{AccountsRoleService,AccountsProfileStore};
use App\Core\Accounts\Persistence\{AccountsRepository,AccountsRoleRepository,AccountsProfileRepository};
use App\Core\Modules\Accounts\AccountsMigrationProvider;
use App\Core\Modules\Migrations\MigrationScope;
use PDO;
use PHPUnit\Framework\TestCase;

final class AccountsRoleConcurrencyTest extends TestCase
{
    public static function operations():array{return ['role revision'=>['role'],'profile revision'=>['profile']];}
    /** @dataProvider operations */
    public function testSimultaneousCasWritersHaveExactlyOneWinner(string $operation):void
    {
        if(!function_exists('proc_open')){$this->markTestSkipped('Process creation unavailable.');}
        $database=tempnam(sys_get_temp_dir(),'lsacc_roles_db_');$barrier=tempnam(sys_get_temp_dir(),'lsacc_roles_go_');$worker=tempnam(sys_get_temp_dir(),'lsacc_roles_worker_');$fixture=tempnam(sys_get_temp_dir(),'lsacc_roles_fixture_');
        self::assertIsString($database);self::assertIsString($barrier);self::assertIsString($worker);self::assertIsString($fixture);unlink($barrier);$processes=[];$pdo=null;
        try{
            $pdo=new PDO('sqlite:'.$database,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$pdo->exec('PRAGMA foreign_keys=ON');$pdo->exec('PRAGMA busy_timeout=5000');
            foreach(AccountsMigrationProvider::migrations()as$m){foreach($m->statementsFor('sqlite',MigrationScope::forTablePrefix('accounts','ls_accounts_'))as$sql){$pdo->exec($sql);}}
            $id='11111111-1111-4111-8111-111111111111';$repo=new AccountsRepository($pdo);$repo->provision($id,'fixture@example.invalid','Matrix',null,[],1800000000);
            $roles=new AccountsRoleService(new AccountsRoleRepository($pdo),['portal','documents']);$roles->createRole('member','Member',['portal']);$roles->assignRoles($id,['member'],1);
            $profiles=new AccountsProfileStore(new AccountsProfileRepository($pdo));$profiles->put($id,'project.counter',['value'=>0],0);
            $core=dirname((new \ReflectionClass(AccountsRepository::class))->getFileName(),3);
            file_put_contents($fixture,json_encode(['core'=>$core,'database'=>$database,'barrier'=>$barrier,'operation'=>$operation,'id'=>$id],JSON_THROW_ON_ERROR));
            file_put_contents($worker, <<<'PHP'
<?php
declare(strict_types=1);
$data=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR);
spl_autoload_register(static function(string $class)use($data):void{
    $prefix='App\\Core\\';if(!str_starts_with($class,$prefix)){return;}
    $path=$data['core'].'/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';if(is_file($path)){require $path;}
});
try{
    $pdo=new PDO('sqlite:'.$data['database'],null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$pdo->exec('PRAGMA foreign_keys=ON');$pdo->exec('PRAGMA busy_timeout=5000');
    $roles=new \App\Core\Accounts\AccountsRoleService(new \App\Core\Accounts\Persistence\AccountsRoleRepository($pdo),['portal','documents']);
    $profiles=new \App\Core\Accounts\AccountsProfileStore(new \App\Core\Accounts\Persistence\AccountsProfileRepository($pdo));
    $deadline=microtime(true)+5;while(!is_file($data['barrier'])){if(microtime(true)>$deadline){exit(30);}usleep(1000);}
    if($data['operation']==='role'){$roles->updateRole('member',1,'Changed',['documents']);}
    else{$profiles->put($data['id'],'project.counter',['value'=>1],1);}
    exit(0);
}catch(\App\Core\Accounts\Domain\RoleConflict|\App\Core\Accounts\Domain\ProfileConflict){exit(10);}
catch(Throwable $e){fwrite(STDERR,get_class($e));exit(20);}
PHP);
            for($i=0;$i<2;$i++){
                $pipes=[];$process=proc_open([PHP_BINARY,'-d','zend.exception_ignore_args=1',$worker,$fixture],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
                self::assertIsResource($process);fclose($pipes[0]);$processes[]=[$process,$pipes];
            }
            file_put_contents($barrier,'go');$codes=[];
            foreach($processes as[$process,$pipes]){$output=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$codes[]=proc_close($process);self::assertSame('',$output);self::assertSame('',$errors);}
            $processes=[];sort($codes);self::assertSame([0,10],$codes);
            if($operation==='role'){self::assertSame(2,$roles->role('member')->revision());self::assertSame(['documents'],$roles->role('member')->permissions());self::assertSame(3,$roles->accountRoles($id)->authVersion());}
            else{self::assertSame(2,$profiles->get($id,'project.counter')->revision());self::assertSame(['value'=>1],$profiles->get($id,'project.counter')->data());self::assertSame(2,$roles->accountRoles($id)->authVersion());}
        }finally{
            foreach($processes as[$process,$pipes]){if(is_resource($process)){proc_terminate($process);proc_close($process);}foreach($pipes as$pipe){if(is_resource($pipe)){fclose($pipe);}}}
            $pdo=null;
            foreach([$database,$database.'-journal',$barrier,$worker,$fixture]as$path){if(is_string($path)&&is_file($path)){@unlink($path);}}
        }
    }
}
