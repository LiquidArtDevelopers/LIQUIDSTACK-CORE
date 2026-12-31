<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Simulation;

use App\Core\Accounts\Configuration\AccountsConfigLoader;
use App\Core\Commerce\Configuration\CommerceConfigLoader;
use App\Core\Modules\Accounts\AccountsMigrationProvider;
use App\Core\Modules\Commerce\CommerceMigrationProvider;
use App\Core\Modules\Migrations\MigrationScope;
use App\Core\Modules\WebAdmin\WebAdminMigrationProvider;
use App\Core\WebAdmin\Configuration\WebAdminConfigLoader;
use PDO;
use RuntimeException;
use App\Core\Commerce\Scheduled\{Catalog, Kernel};

/** Separate, explicitly provisioned store. Never resolves the project's database or transports. */
final class Workspace
{
    private const FILE = 'workspace.sqlite';
    private const MARKER = 'scheduled-simulation-v1';
    private const TEST_FILE = 'stripe-test.sqlite';
    private const TEST_MARKER = 'scheduled-stripe-test-v1';

    public static function install(string $root, #[\SensitiveParameter] array $env, string $directory, bool $stripeTest = false): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('simulation.cli');
        }
        $mask = umask(0077);
        try {
            $file = self::path($root, $directory, true, $stripeTest);
            // Exclusive creation also guards against a second installer racing this one.
            $handle = @fopen($file, 'xb');
            if ($handle === false) {
                throw new RuntimeException('simulation.create');
            }
            fclose($handle);
            try {
                self::populate(self::connect($file), $root, $env, $stripeTest);
            } catch (\Throwable $failure) {
                // Only this invocation's new, incomplete file can reach this branch.
                @unlink($file);
                throw $failure;
            }
        } finally {
            umask($mask);
        }
    }

    /** Add optional course structures to an existing rehearsal, without reseeding or touching customer data. */
    public static function upgrade(string $root, #[\SensitiveParameter] array $env, string $directory): void
    {
        if (PHP_SAPI !== 'cli') throw new RuntimeException('simulation.cli');
        $db = self::open($root, $env, $directory);
        $db->beginTransaction();
        try {
            foreach ((new \App\Core\Commerce\Scheduled\Store($db))->schema() as $sql) {
                if (preg_match('/^CREATE TABLE IF NOT EXISTS sc_(taxonomy|group_types|cancellations) /', $sql)) {
                    $db->exec($sql);
                }
            }
            $db->commit();
        } catch (\Throwable $failure) {
            if ($db->inTransaction()) $db->rollBack();
            throw $failure;
        }
    }

    public static function open(string $root, #[\SensitiveParameter] array $env, string $directory, bool $stripeTest = false): PDO
    {
        $db = self::connect(self::path($root, $directory, false, $stripeTest));
        $settings = $db->query("SELECT name,value FROM sc_settings
            WHERE name IN ('simulation_workspace','stripe_test_workspace','inventory_mode')")->fetchAll(PDO::FETCH_KEY_PAIR);
        $key = $stripeTest ? 'stripe_test_workspace' : 'simulation_workspace';
        if (count($settings) !== 2 || ($settings['inventory_mode'] ?? null) !== 'test'
            || ($settings[$key] ?? null) !== ($stripeTest ? self::TEST_MARKER : self::MARKER)) {
            throw new RuntimeException('simulation.invalid');
        }
        return $db;
    }

    private static function path(string $root, string $directory, bool $create, bool $stripeTest): string
    {
        $project = realpath($root);
        $windows = DIRECTORY_SEPARATOR === '\\';
        $path = rtrim($windows ? str_replace('\\', '/', $directory) : $directory, '/');
        $absolute = $windows ? preg_match('~^[A-Za-z]:/[^/:][^:]*$~D', $path) : str_starts_with($path, '/');
        if ($project === false || !$absolute || preg_match('~[\x00-\x1f]|//|(?:^|/)\.{1,2}(?:/|$)~', $path)) {
            throw new RuntimeException('simulation.directory');
        }
        $normalize = static fn(string $p): string => $windows ? strtolower(str_replace('\\', '/', $p)) : $p;
        if (str_starts_with($normalize($path).'/', rtrim($normalize($project), '/').'/')) {
            throw new RuntimeException('simulation.directory');
        }
        clearstatcache(true);
        if ($create && !file_exists($path)) {
            $parent = dirname($path);
            $real = realpath($parent);
            if ($real === false || $normalize($real) !== $normalize($parent)
                || !@mkdir($path, 0700)) {
                throw new RuntimeException('simulation.directory');
            }
        }
        $resolved = realpath($path);
        if ($resolved === false || !is_dir($path) || is_link($path) || $normalize($resolved) !== $normalize($path)
            || (!$windows && (fileperms($resolved) & 0077) !== 0)) {
            throw new RuntimeException('simulation.directory');
        }
        return $resolved.DIRECTORY_SEPARATOR.($stripeTest ? self::TEST_FILE : self::FILE);
    }

    private static function connect(string $file): PDO
    {
        clearstatcache(true, $file);
        if (!is_file($file) || is_link($file)
            || (DIRECTORY_SEPARATOR !== '\\' && ((fileperms($file) & 0077) !== 0 || stat($file)['nlink'] !== 1))) {
            throw new RuntimeException('simulation.file');
        }
        // READWRITE without CREATE prevents a missing store from becoming a blank database on GET.
        $flags = PHP_VERSION_ID >= 80400 ? PDO\Sqlite::ATTR_OPEN_FLAGS : PDO::SQLITE_ATTR_OPEN_FLAGS;
        $db = new PDO('sqlite:'.$file, null, null, [
            $flags => PHP_VERSION_ID >= 80400 ? PDO\Sqlite::OPEN_READWRITE : PDO::SQLITE_OPEN_READWRITE,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $db->exec('PRAGMA foreign_keys=ON');
        return $db;
    }

    private static function populate(PDO $db, string $root, #[\SensitiveParameter] array $env, bool $stripeTest): void
    {
        // No real payment keys, mail, DB, push credentials or socket broadcasts during seeding.
        $env = array_intersect_key($env, array_flip(['RAIZ', 'DEV_MODE', 'LIQUIDSTACK_DEV_PROJECT_ID']));
        $languages = require $root.'/App/config/langs.php';
        $prefixes = [
            'webadmin' => (new WebAdminConfigLoader())->load($root, $env)->tablePrefix(),
            'commerce' => (new CommerceConfigLoader())->load($root, $languages, $env)->tablePrefix(),
            'accounts' => (new AccountsConfigLoader())->load($root, $env)->tablePrefix(),
        ];
        $providers = [
            'webadmin' => WebAdminMigrationProvider::class,
            'commerce' => CommerceMigrationProvider::class,
            'accounts' => AccountsMigrationProvider::class,
        ];
        foreach ($providers as $module => $provider) {
            foreach ($provider::migrations() as $migration) {
                $scope = $migration->targetScopeModuleId() ?? $module;
                $target = MigrationScope::forTablePrefix($scope, $prefixes[$scope]);
                foreach ($migration->statementsFor('sqlite', $target) as $sql) {
                    $db->exec($sql);
                }
            }
        }
        $kernel = new Kernel($db, $root, $env);
        $schema = $kernel->schema();
        if (!$stripeTest) {
            $schema = [...$schema, ...SimulatorGateway::schema()];
        }
        foreach ($schema as $sql) {
            $db->exec($sql);
        }
        $kernel->bindInventory('test');
        // Fixtures must be explicitly opted in for the selected workspace.
        $seed = $kernel->config[$stripeTest ? 'stripe_test' : 'simulation']['seed'] ?? null;
        if ($seed !== null) {
            if (!$seed instanceof \Closure) {
                throw new RuntimeException('simulation.seed');
            }
            $seed($kernel, new Catalog($db, $root, $env));
        }
        // Publish the marker last. A request can never open a partially installed workspace.
        $kernel->s->run('INSERT INTO sc_settings(name,value) VALUES (?,?)', $stripeTest
            ? ['stripe_test_workspace', self::TEST_MARKER] : ['simulation_workspace', self::MARKER]);
    }
}
