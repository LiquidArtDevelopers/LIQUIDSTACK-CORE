<?php

declare(strict_types=1);

namespace App\Core\Commerce\Scheduled;

use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Commerce\Scheduled\Communications\{MailWorker, PushWorker};
use Throwable;

/** CLI only. Operator input never contributes SQL, credentials or application endpoints. */
final class ScheduledCli
{
    private const LOCK = 'INSERT INTO sc_lock(id,version) SELECT 1,0 WHERE NOT EXISTS (SELECT 1 FROM sc_lock WHERE id=1)';
    private const GATES = "INSERT IGNORE INTO sc_comm_gate (gate,tick) VALUES ('chat',0),('mail',0),('campaign',0)";
    private const HELP = [
        'doctor', 'migrate [--plan|--dry-run]',
        'migrate --apply --plan-sha256=... --backup=/private/snapshot.sql --sha256=...',
        'bind-inventory --mode=test|live --plan-sha256=...',
        'reconcile', 'sockets-restore', 'mail [--seconds=50]', 'push [--pipe]',
        'simulation-install', 'simulation-upgrade', 'simulation-check', 'simulation-reconcile',
        ...Console::STRIPE_TEST_COMMANDS,
    ];

    private Store $store;

    public function __construct(
        private readonly Kernel $kernel,
        #[\SensitiveParameter] private readonly array $env,
    ) {
        $this->store = $kernel->s;
        if (!$this->store->mysql()) {
            throw new CliFailure('mysql_required');
        }
    }

    private function operational(): bool
    {
        return in_array($this->env['DEV_MODE'] ?? null, ['0','false','off',false], true)
            && !ProjectRuntimeProfile::fromEnvironment($this->env)->isDevelopmentLoopbackHttp();
    }

    private static function emit(array $output, bool $error = false): int
    {
        fwrite($error ? STDERR : STDOUT, json_encode($output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        return (int)$error;
    }

    public static function help(): int
    {
        return self::emit(['commands' => self::HELP]);
    }

    public function run(array $args): int
    {
        $command = array_shift($args);
        $options = [];
        foreach ($args as $arg) {
            if (!preg_match('/^--([a-z0-9-]+)(?:=(.+))?$/D', $arg, $match) || isset($options[$match[1]])) {
                throw new CliFailure('invalid_arguments');
            }
            $options[$match[1]] = $match[2] ?? true;
        }
        ksort($options);
        if ($command === 'migrate') {
            if ($options === [] || $options === ['plan'=>true] || $options === ['dry-run'=>true]) {
                return self::emit($this->plan());
            }
            if (array_keys($options) !== ['apply','backup','plan-sha256','sha256']
                || $options['apply'] !== true || !is_string($options['backup'])
                || !is_string($options['sha256']) || !is_string($options['plan-sha256'])
                || !$this->operational()) {
                throw new CliFailure('apply_requires_operator_plan_backup');
            }
            return self::emit($this->apply($options));
        }
        if ($command === 'bind-inventory') {
            if (array_keys($options)!==['mode','plan-sha256'] || !$this->operational()
                || !in_array($options['mode'],['test','live'],true) || !is_string($options['plan-sha256'])
                || ($this->env['SCHEDULED_SALES_ENABLED']??'')==='1') {
                throw new CliFailure('inventory_requires_closed_operator');
            }
            $plan=$this->plan();
            if ($plan['pending'] || !hash_equals($plan['plan_sha256'],$options['plan-sha256'])) {
                throw new CliFailure('plan_changed');
            }
            try {
                $this->kernel->bindInventory($options['mode']);
            } catch (\DomainException) {
                throw new CliFailure('inventory_in_use');
            }
            return self::emit(['inventory_mode'=>$this->kernel->inventoryMode()]);
        }
        if ($command === 'doctor' && !$options) {
            return self::emit($this->doctor());
        }
        if (!$this->operational() || ($this->env['SCHEDULED_ENABLED'] ?? '') !== '1') {
            throw new CliFailure('worker_disabled');
        }
        if ($command === 'mail' && (!$options || array_keys($options) === ['seconds'])) {
            $seconds = $options['seconds'] ?? '0';
            if (!is_string($seconds) || !preg_match('/^\d{1,4}$/D', $seconds) || (int)$seconds > 3600) {
                throw new CliFailure('invalid_seconds');
            }
            return MailWorker::run($this->kernel->db, (int)$seconds, $this->env, $this->kernel->root);
        }
        if ($command === 'push' && (!$options || $options === ['pipe'=>true])) {
            return PushWorker::run($this->kernel->db, isset($options['pipe']), $this->env, $this->kernel->root);
        }
        if ($command === 'sockets-restore' && !$options) {
            $ok = $this->kernel->hub->enabled() && $this->kernel->restore();
            return self::emit(['restored' => $ok], !$ok);
        }
        if ($command === 'reconcile' && !$options) {
            if (!$this->kernel->acceptsPayments()) throw new CliFailure('inventory_or_gateway_unavailable');
            (new Transfers($this->store,$this->kernel->plan))->expire();
            // Complete existing payments even while new sales are suspended.
            try {
                $this->kernel->billing()->reconcile();
            } finally {
                if ($this->kernel->hub->enabled()) {
                    $this->kernel->outbox->flush($this->kernel->hub, $this->store->deadlines(...));
                }
            }
            return self::emit(['reconciled' => true]);
        }
        throw new CliFailure('invalid_arguments');
    }

    private function doctor(): array
    {
        $plan = $this->plan();
        $stripe = false;
        try {
            $this->kernel->stripe();
            $stripe = $this->kernel->accountId() !== ''
                && $this->kernel->configured() && extension_loaded('curl');
        } catch (Throwable) {
            // Missing schema or unconfigured Stripe. No API call or key output.
        }
        return [
            'schema_ready' => !$plan['pending'],
            'pending' => $plan['pending'],
            'operator_profile' => $this->operational(),
            'enabled' => ($this->env['SCHEDULED_ENABLED'] ?? '') === '1',
            'admin_enabled' => ($this->env['SCHEDULED_ADMIN_ENABLED'] ?? '') === '1' || ($this->env['SCHEDULED_ENABLED'] ?? '') === '1',
            'sales_enabled' => ($this->env['SCHEDULED_SALES_ENABLED'] ?? '') === '1',
            'stripe_configured' => $stripe,
            'inventory_mode' => $plan['pending'] ? null : ($this->kernel->inventoryMode() ?: null),
            'inventory_matches_gateway' => $stripe && !$plan['pending'] && $this->kernel->acceptsPayments(),
            'websocket_configured' => $this->kernel->hub->enabled(),
            'mail_enabled' => ($this->env['SCHEDULED_MAIL_ENABLED'] ?? '') === '1',
            'push_enabled' => ($this->env['SCHEDULED_PUSH_ENABLED'] ?? '') === '1',
        ];
    }

    private function target(): string
    {
        return hash('sha256', (string)$this->store->scalar("SELECT CONCAT(@@hostname, ':', @@port, '/', DATABASE())"));
    }

    private function plan(): array
    {
        $db = $this->store;
        $tables = [];
        foreach ($db->rows("SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.tables
                WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,3)='sc_'") as $table) {
            $tables[$table['TABLE_NAME']] = $table;
        }
        $pending = $known = [];
        $schema = $this->kernel->schema(true);
        foreach ($schema as $sql) {
            if (str_contains($sql, ';')) {
                throw new CliFailure('unexpected_schema_sql');
            }
            if (preg_match('/^CREATE TABLE IF NOT EXISTS (sc_[a-z0-9_]+) \((.*)\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin$/sD', $sql, $m)) {
                $known[$m[1]] = true;
                if (isset($tables[$m[1]])) {
                    $this->validateTable($tables[$m[1]], $m[2]);
                    continue;
                }
            } elseif (preg_match('/^CREATE INDEX (sc_[a-z0-9_]+) ON (sc_[a-z0-9_]+) \(([a-z0-9_, ]+)\)$/D', $sql, $m)
                && isset($known[$m[2]])) {
                if (isset($tables[$m[2]]) && $this->matchingIndex($m[2], $m[1], $m[3])) {
                    continue;
                }
            } elseif ($sql === self::LOCK) {
                if (isset($tables['sc_lock']) && $db->scalar('SELECT COUNT(*) FROM sc_lock WHERE id=1')) {
                    continue;
                }
            } elseif ($sql === self::GATES) {
                if (isset($tables['sc_comm_gate']) && (int)$db->scalar(
                    "SELECT COUNT(*) FROM sc_comm_gate WHERE gate IN ('chat','mail','campaign')") === 3) {
                    continue;
                }
            } else {
                throw new CliFailure('unexpected_schema_sql');
            }
            $pending[] = $sql;
        }
        return [
            'plan_sha256' => hash('sha256', json_encode([$this->target(), $schema, $pending], JSON_THROW_ON_ERROR)),
            'pending' => count($pending),
            'statements' => $pending,
        ];
    }

    private function matchingIndex(string $table, string $index, string $columns): bool
    {
        $found = $this->store->scalar("SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
            FROM information_schema.statistics WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?",
            [$table, $index]);
        if ($found !== null && $found !== str_replace(' ', '', $columns)) {
            throw new CliFailure('incompatible_index');
        }
        return $found !== null;
    }

    /** Existing table definitions must be compatible. Never alter, drop or rebuild a table. */
    private function validateTable(array $table, string $definition): void
    {
        if ($table['ENGINE'] !== 'InnoDB' || $table['TABLE_COLLATION'] !== 'utf8mb4_bin') {
            throw new CliFailure('incompatible_table');
        }
        $name = $table['TABLE_NAME'];
        $columns = array_column($this->store->rows("SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH,
                IS_NULLABLE, EXTRA FROM information_schema.columns WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?",
            [$name]), null, 'COLUMN_NAME');
        $keys = array_column($this->store->rows("SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
                FROM information_schema.statistics WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND NON_UNIQUE=0
                GROUP BY INDEX_NAME", [$name]), 'cols', 'INDEX_NAME');
        $refs = array_column($this->store->rows("SELECT COLUMN_NAME, CONCAT(REFERENCED_TABLE_NAME,'.',REFERENCED_COLUMN_NAME) AS ref
                FROM information_schema.key_column_usage WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?
                AND REFERENCED_TABLE_NAME IS NOT NULL", [$name]), 'ref', 'COLUMN_NAME');
        $primary = '';
        if (preg_match('/PRIMARY KEY\s*\(([^)]+)\)/i', $definition, $pk)) {
            $primary = str_replace(' ', '', $pk[1]);
        }
        foreach (preg_split('/,(?![^()]*\))/', $definition) as $part) {
            $part = trim($part);
            if (preg_match('/^INDEX (sc_\w+) \(([^)]+)\)$/iD', $part, $m)) {
                if (!$this->matchingIndex($name, $m[1], $m[2])) {
                    throw new CliFailure('missing_inline_index');
                }
            } elseif (preg_match('/^FOREIGN KEY\s*\((\w+)\) REFERENCES (sc_\w+)\((\w+)\)/i', $part, $m)) {
                if (($refs[$m[1]] ?? null) !== $m[2].'.'.$m[3]) {
                    throw new CliFailure('incompatible_foreign_key');
                }
            } elseif (preg_match('/^(PRIMARY KEY|UNIQUE)\s*\(([^)]+)\)$/iD', $part, $m)) {
                if (!in_array(str_replace(' ', '', $m[2]), $keys, true)) {
                    throw new CliFailure('incompatible_unique_key');
                }
            } elseif (preg_match('/^(\w+)\s+(BIGINT|INTEGER|INT|TEXT|VARCHAR|CHAR)(?:\((\d+)\))?/i', $part, $m)) {
                $col = $columns[$m[1]] ?? null;
                $type = strtolower($m[2]) === 'integer' ? 'int' : strtolower($m[2]);
                if (str_contains($part, 'PRIMARY KEY')) {
                    $primary = $m[1];
                }
                $required = str_contains($part, 'NOT NULL') || in_array($m[1], explode(',', $primary), true);
                if (!$col || $col['DATA_TYPE'] !== $type || ($col['IS_NULLABLE'] === 'NO') !== $required
                    || (isset($m[3]) && (int)$col['CHARACTER_MAXIMUM_LENGTH'] !== (int)$m[3])
                    || str_contains($part, 'AUTO_INCREMENT') !== str_contains($col['EXTRA'], 'auto_increment')
                    || (str_contains($part, 'UNIQUE') && !in_array($m[1], $keys, true))) {
                    throw new CliFailure('incompatible_column');
                }
                unset($columns[$m[1]]);
            } else {
                throw new CliFailure('unexpected_schema_definition');
            }
        }
        if ($columns || ($keys['PRIMARY'] ?? '') !== $primary) {
            throw new CliFailure('incompatible_table_shape');
        }
    }

    private function verifyBackup(string $path, string $expected): void
    {
        $resolved = realpath($path);
        if (!preg_match('/^[a-f0-9]{64}$/iD', $expected) || !$resolved || !is_file($resolved)
            || str_replace('\\','/',$resolved) !== str_replace('\\','/',$path)
            || preg_match('~/(?:public|htdocs|web|www|wwwroot|public_html|httpdocs|webroot|html)/~i', str_replace('\\','/',$resolved))
            || strtolower(pathinfo($resolved, PATHINFO_EXTENSION)) !== 'sql') {
            throw new CliFailure('private_backup_required');
        }
        for ($dir = dirname($resolved); $dir !== dirname($dir); $dir = dirname($dir)) {
            if ($dir === realpath($this->kernel->root) || file_exists($dir.'/.git')) {
                throw new CliFailure('private_backup_required');
            }
        }
        if (PHP_OS_FAMILY !== 'Windows' && ((fileperms($resolved) | fileperms(dirname($resolved))) & 0077) !== 0) {
            throw new CliFailure('private_backup_required');
        }
        $file = fopen($resolved, 'rb');
        if (!$file) {
            throw new CliFailure('backup_unreadable');
        }
        try {
            $stat = fstat($file);
            if (!$stat || $stat['nlink'] > 1 || $stat['mtime'] < time() - 86400 || $stat['mtime'] > time() + 60) {
                throw new CliFailure('recent_backup_required');
            }
            $database = (string)$this->store->scalar('SELECT DATABASE()');
            $tables = array_column($this->store->rows("SELECT TABLE_NAME FROM information_schema.tables
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE'"), 'TABLE_NAME');
            $hash = hash_init('sha256');
            $native = $use = $declared = $complete = $continuation = false;
            $created = $dataSections = [];
            while (($chunk = fgets($file, 65536)) !== false) {
                hash_update($hash, $chunk);
                $skip = $continuation;
                $continuation = !str_ends_with($chunk, "\n");
                if ($skip || $continuation && strlen($chunk) === 65535) {
                    continue;
                }
                $line = rtrim($chunk);
                if (preg_match('/^-- (?:MariaDB|MySQL) dump /', $line)) {
                    $native = true;
                } elseif (preg_match('/^-- Current Database: (.+)$/', $line, $m)) {
                    if ($declared || trim($m[1], chr(96)) !== $database) {
                        throw new CliFailure('backup_database_mismatch');
                    }
                    $declared = true;
                } elseif (preg_match('/^USE (.+);$/i', $line, $m)) {
                    if (!$declared || $use || trim($m[1], chr(96)) !== $database) {
                        throw new CliFailure('backup_database_mismatch');
                    }
                    $use = true;
                } elseif ($use && preg_match('/^CREATE TABLE \x60([^\x60]+)\x60 \(/', $line, $m)) {
                    $created[] = $m[1];
                } elseif ($use && preg_match('/^-- Dumping data for table \x60([^\x60]+)\x60/', $line, $m)) {
                    $dataSections[] = $m[1];
                }
                if ($line !== '') {
                    $complete = str_starts_with($line, '-- Dump completed on ');
                }
            }
            if (!feof($file) || !hash_equals(strtolower($expected), hash_final($hash))) {
                throw new CliFailure('backup_checksum_mismatch');
            }
            if (!$native || !$use || !$complete || array_diff($tables, $created) || array_diff($tables, $dataSections)) {
                throw new CliFailure('backup_structure_incomplete');
            }
        } finally {
            fclose($file);
        }
    }

    private function apply(array $options): array
    {
        $key = 'scheduled.'.substr($this->target(), 0, 40);
        if ((int)$this->store->scalar('SELECT GET_LOCK(?,5)', [$key]) !== 1) {
            throw new CliFailure('operator_lock_busy');
        }
        try {
            $plan = $this->plan();
            if (!hash_equals($plan['plan_sha256'], $options['plan-sha256'])) {
                throw new CliFailure('plan_changed');
            }
            $this->verifyBackup($options['backup'], $options['sha256']);
            foreach ($plan['statements'] as $sql) {
                $this->kernel->db->exec($sql);
            }
            if ($this->plan()['pending'] !== 0) {
                throw new CliFailure('postcondition_failed');
            }
            return ['applied' => $plan['pending'], 'pending' => 0];
        } finally {
            $this->store->scalar('SELECT RELEASE_LOCK(?)', [$key]);
        }
    }
}
