<?php
declare(strict_types=1);
namespace App\Core\Accounts\Http;
use App\Core\Accounts\Configuration\AccountsConfig;
final class AccountsProviderContext
{
    /** @var \WeakMap<self,array<string,mixed>>|null */
    private static ?\WeakMap $environments = null;
    /** @param array<string,mixed> $environment */
    public function __construct(private readonly string $projectRoot, #[\SensitiveParameter] array $environment, private readonly AccountsConfig $config)
    {
        self::$environments ??= new \WeakMap();
        self::$environments[$this] = $environment;
    }
    public function projectRoot(): string { return $this->projectRoot; }
    /** @return array<string,mixed> */
    public function environment(): array { return self::$environments[$this] ?? throw new \LogicException('Accounts provider environment unavailable.'); }
    public function config(): AccountsConfig { return $this->config; }
    public function __debugInfo(): array { return ['projectRoot' => $this->projectRoot, 'environment' => '[redacted]']; }
    public function __serialize(): array { throw new \LogicException('Accounts provider context cannot be serialized.'); }
    public function __unserialize(array $data): void { throw new \LogicException('Accounts provider context cannot be unserialized.'); }
    public function __clone(): void { throw new \LogicException('Accounts provider context cannot be cloned.'); }
}
