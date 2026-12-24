<?php
declare(strict_types=1);
namespace App\Core\Forms\Runtime;

use App\Core\Database\ConfiguredPdoConnectionFactoryResolver;
use App\Core\Forms\FileFormDefinitionProvider;
use App\Core\Forms\FormActionRegistry;
use App\Core\Forms\FormDefinitionProviderInterface;
use App\Core\Forms\FormService;
use App\Core\Forms\OwnedFormDefinitionProvider;
use App\Core\Modules\ConfiguredModuleDatabaseConnectionResolver;
use App\Core\Modules\Migrations\MigrationScopeCollection;
use App\Core\Modules\ModuleRegistry;
use App\Core\Modules\WebAdmin\WebAdminFormsSchemaGate;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use App\Core\WebAdmin\Forms\PdoFormsRepository;
use App\Core\WebAdmin\Persistence\WebAdminTableNames;
use App\Core\WebAdmin\Routing\WebAdminRoutePolicy;
use App\Core\WebAdmin\Rates\PricedForms;
use App\Core\WebAdmin\Rates\RateStore;
use RuntimeException;

/** A file-only project does not load Admin, open SQL or require another module. */
final class FormsPublicBootstrap
{
    private ?FormService $service = null;
    public function __construct(private readonly string $projectRoot, #[\SensitiveParameter] private readonly array $environment) {}

    public function service(): FormService
    {
        if ($this->service !== null) return $this->service;
        $provider = $this->provider();
        $actions = $this->configuration('forms-actions.php');
        $options = array_intersect_key($this->configuration('forms-public.php'), array_flip(['endpoint', 'return_paths']));
        return $this->service = new FormService($provider, new FormActionRegistry($actions), $options);
    }

    /** Public routing metadata follows the native Admin path and collision policy. */
    public function decorateState(array $state): array
    {
        if ($state === []) return $state;
        if (($state['owner'] ?? null) !== 'admin') {
            $state['inline'] = ['context' => '', 'save' => '/_liquidstack/forms/inline'];
            return $state;
        }
        $config = (new WebAdminConfigLoader())->load($this->projectRoot, $this->environment);
        $languageFile = $this->projectRoot . '/App/config/langs.php';
        $languages = is_file($languageFile) ? (static fn (string $file): mixed => require $file)($languageFile) : [];
        $base = (new WebAdminRoutePolicy())->resolve($this->projectRoot, $config->basePath(), is_array($languages) ? $languages : [])->registeredPath();
        $state['inline'] = $base === null ? ['context' => '', 'save' => ''] : [
            'context' => $base . '/forms/inline/context', 'save' => $base . '/forms/inline',
        ];
        return $state;
    }

    public function provider(): FormDefinitionProviderInterface
    {
        $files = new FileFormDefinitionProvider($this->projectRoot);
        $registry = ModuleRegistry::forProject($this->projectRoot);
        if (!$registry->isEnabled('webadmin')) return $files;
        $config = (new WebAdminConfigLoader())->load($this->projectRoot, $this->environment);
        $connection = (new ConfiguredModuleDatabaseConnectionResolver())->resolve($registry, $this->projectRoot);
        $pdo = (new ConfiguredPdoConnectionFactoryResolver())->resolve($connection, $this->environment)->connect();
        $scopes = MigrationScopeCollection::fromTablePrefixes(['webadmin' => $config->tablePrefix()]);
        // Fail closed on SQL/schema failure. An adopted managed definition must
        // never revert silently to an obsolete copy on disk.
        if (!(new WebAdminFormsSchemaGate())->isReady($pdo, $registry, $scopes)) throw new RuntimeException('forms.schema_unavailable');
        $source = new OwnedFormDefinitionProvider($files, new PdoFormsRepository($pdo, WebAdminTableNames::fromPdo($pdo, $config->tablePrefix())));
        return RateStore::enabled($this->projectRoot) ? new PricedForms($source, $this->projectRoot) : $source;
    }

    private function configuration(string $name): array
    {
        $file = $this->projectRoot . '/App/config/' . $name;
        if (!is_file($file) || is_link($file)) return [];
        $value = (static fn (string $path): mixed => require $path)($file);
        if (!is_array($value)) throw new RuntimeException('forms.configuration_invalid');
        return $value;
    }
}
