<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Social;

use App\Core\Environment\ProjectRuntimeProfile;
use App\Core\Social\Instagram\InstagramLogin;
use RuntimeException;
use SensitiveParameter;

/** Optional server-side connection, distinct from the visitor's consent. */
final class InstagramConnection
{
    private readonly string $key;
    private readonly string $context;
    public readonly InstagramLogin $client;

    public function __construct(
        #[SensitiveParameter] array $environment,
        string $username,
        string $callbackPath,
        ?callable $transport = null,
    ) {
        $key = base64_decode($environment['LIQUIDSTACK_SOCIAL_ENCRYPTION_KEY'] ?? '', true);
        if (!is_string($key) || strlen($key) !== 32 || !extension_loaded('openssl')
            || ($transport === null && !extension_loaded('curl'))) {
            throw new RuntimeException('social.configuration');
        }
        $this->key = $key;
        $origin = ProjectRuntimeProfile::fromEnvironment($environment)->origin();
        $appId = $environment['LIQUIDSTACK_INSTAGRAM_APP_ID'] ?? '';
        $this->context = "liquidstack/social/v1|{$origin}|{$appId}|{$username}";
        $this->client = new InstagramLogin(
            $appId,
            $environment['LIQUIDSTACK_INSTAGRAM_APP_SECRET'] ?? '',
            $origin . $callbackPath,
            $environment['LIQUIDSTACK_INSTAGRAM_API_VERSION'] ?? 'v27.0',
            $transport
        );
    }

    public function __debugInfo(): array
    {
        return [];
    }

    public function seal(#[SensitiveParameter] array $credentials): string
    {
        $nonce = random_bytes(12);
        $cipher = openssl_encrypt(json_encode($credentials, JSON_THROW_ON_ERROR), 'aes-256-gcm',
            $this->key, OPENSSL_RAW_DATA, $nonce, $tag, $this->context);
        if (!is_string($cipher) || strlen($tag) !== 16) {
            throw new RuntimeException('social.connection');
        }
        return base64_encode($nonce . $tag . $cipher);
    }

    public function open(#[SensitiveParameter] string $stored): array
    {
        $raw = base64_decode($stored, true);
        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('social.connection');
        }
        $json = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA,
            substr($raw, 0, 12), substr($raw, 12, 16), $this->context);
        $account = $json === false ? null : json_decode($json, true, 4);
        if (!is_array($account) || !is_string($account['access_token'] ?? null)
            || !is_string($account['user_id'] ?? null) || !is_int($account['expires_at'] ?? null)) {
            throw new RuntimeException('social.connection');
        }
        return $account;
    }
}
