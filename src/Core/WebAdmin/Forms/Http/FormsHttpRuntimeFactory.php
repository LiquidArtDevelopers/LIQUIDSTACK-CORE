<?php
declare(strict_types=1);
namespace App\Core\WebAdmin\Forms\Http;
use App\Core\Database\ConfiguredPdoConnectionFactoryResolver;
use App\Core\Database\PdoConnectionFactoryInterface;
use App\Core\Forms\FileFormDefinitionProvider;
use App\Core\Forms\FormActionRegistry;
use App\Core\Modules\ConfiguredModuleDatabaseConnectionResolver;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\ModuleRuntimeContext;
use App\Core\Modules\WebAdmin\WebAdminFormsSchemaGate;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationRepository;
use App\Core\WebAdmin\Authentication\WebAdminAuthenticationService;
use App\Core\WebAdmin\Authorization\WebAdminAuthorizationService;
use App\Core\WebAdmin\Authorization\WebAdminMutationActorGate;
use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Forms\FormsService;
use App\Core\WebAdmin\Forms\PdoFormsRepository;
use App\Core\WebAdmin\Navigation\WebAdminNavigationCatalogFactory;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Rates\PublishedRates;
use App\Core\WebAdmin\Rates\RateStore;
use App\Core\WebAdmin\Security\ExceptionTraceGuard;
use App\Core\WebAdmin\Security\PasswordHasher;
use App\Core\WebAdmin\Security\SecurityKey;
use App\Core\WebAdmin\Support\SystemClock;
use App\Core\WebAdmin\Support\RandomUuidV4Generator;
use Closure;
use RuntimeException;
use Throwable;
final class FormsHttpRuntimeFactory implements FormsHttpRuntimeFactoryInterface
{
    private readonly Closure $connections;
    public function __construct(private readonly ?string $coreRoot=null,?callable $connectionFactoryResolver=null)
    {
        $this->connections=$connectionFactoryResolver===null?static fn(array $env,string $connection):PdoConnectionFactoryInterface=>(new ConfiguredPdoConnectionFactoryResolver())->resolve($connection,$env):Closure::fromCallable($connectionFactoryResolver);
    }
    public function create(ModuleRuntimeContext $context,WebAdminConfig $config): FormsHttpRuntime
    {
        try {
            ExceptionTraceGuard::assertEnabled();if(!$context->environmentIsUsable()||!PasswordHasher::runtimeSupportsArgon2id())throw new RuntimeException();
            $registry=ModuleRegistry::forProject($context->projectRoot(),$this->coreRoot??dirname(__DIR__,5));if(!$registry->isEnabled('webadmin'))throw new RuntimeException();
            $connection=(new ConfiguredModuleDatabaseConnectionResolver())->resolve($registry,$context->projectRoot());if($connection!==$config->databaseConnection())throw new RuntimeException();
            $env=$context->environment();$key=SecurityKey::fromBase64Url((string)($env[WebAdminConfig::SECURITY_KEY_ENV]??''));$factory=($this->connections)($env,$connection);if(!$factory instanceof PdoConnectionFactoryInterface)throw new RuntimeException();
            $pdo=$factory->connect();$scopes=MigrationScopeCollection::fromTablePrefixes(['webadmin'=>$config->tablePrefix()]);if(!(new WebAdminFormsSchemaGate())->isReady($pdo,$registry,$scopes))throw new RuntimeException();
            $tables=WebAdminTableNames::fromPdo($pdo,$config->tablePrefix());$clock=new SystemClock();$hasher=PasswordHasher::productive();$uuids=new RandomUuidV4Generator();
            $authn=new WebAdminAuthenticationService(new WebAdminAuthenticationRepository($pdo,$tables),$config,$key,$clock,$uuids,$hasher);$authz=new WebAdminAuthorizationService($pdo,$tables,$clock,passwordHasher:$hasher);$repo=new PdoFormsRepository($pdo,$tables);
            $locales=$context->languages()?:['es'];$actions=self::actionIds($context->projectRoot());
            $rates = RateStore::enabled($context->projectRoot()) ? PublishedRates::forProject($context->projectRoot()) : null;
            $service=new FormsService($repo,new WebAdminMutationActorGate($pdo,$tables,$config,$key,$clock,passwordHasher:$hasher),$actions,$locales,$clock,$rates);
            return new FormsHttpRuntime($config,$authn,$authz,$repo,$service,WebAdminNavigationCatalogFactory::fromRegistry($registry, $context),$locales,$actions,new FileFormDefinitionProvider($context->projectRoot()),in_array($env['DEV_MODE']??null,['1',1,true],true));
        }catch(Throwable){throw new RuntimeException('webadmin.forms.runtime_unavailable');}
    }
    /** Read IDs only: handler objects, destinations and credentials never enter the response. */
    public static function actionIds(string $projectRoot): array
    {
        $path=$projectRoot.'/App/config/forms-actions.php';if(!is_file($path))return [];
        $registry=(static fn(string $file):mixed=>require $file)($path);if(!is_array($registry))throw new RuntimeException('Invalid form action registry.');
        return (new FormActionRegistry($registry))->keys();
    }
}
