<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Social;

use App\Core\Social\Instagram\InstagramPosts;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * WebAdmin's optional Instagram selection. Public reads never contact Meta.
 * A site can run in manual mode without an app, a token, a cron or a DB change.
 */
final class SocialStore
{
    private const CONFIG = '/App/config/modules/social.php';
    private const TTL = 86400;
    private const INTERVAL = 900;
    private readonly string $username;
    private readonly array $initial;
    private readonly SocialStorage $storage;
    private readonly ?InstagramConnection $connection;

    public static function enabled(string $projectRoot): bool
    {
        try {
            self::configuration($projectRoot);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private static function configuration(string $root): array
    {
        $file = rtrim($root, '/\\') . self::CONFIG;
        $config = is_file($file) && !is_link($file) ? (static fn() => require $file)() : [];
        $profile = $config['instagram'] ?? [];
        $username = $profile['username'] ?? null;
        if (($config['enabled'] ?? false) !== true || !is_string($username)
            || !preg_match('/\A(?!\.)(?!.*\.\.)[a-z0-9_.]{1,30}(?<!\.)\z/D', $username)
            || in_array($username, ['p', 'reel', 'reels', 'explore', 'accounts', 'stories', 'direct'], true)) {
            throw new RuntimeException('social.disabled');
        }
        return [$username, InstagramSelection::normalize($profile + ['mode' => 'manual', 'profile' => true], $username)];
    }

    public function __construct(
        string $projectRoot,
        #[SensitiveParameter] array $environment = [],
        string $callbackPath = '/admin/social/callback',
        ?callable $transport = null,
    ) {
        [$this->username, $this->initial] = self::configuration($projectRoot);
        $this->storage = new SocialStorage($projectRoot, $this->username, $environment['LIQUIDSTACK_SOCIAL_STORAGE'] ?? '');
        try {
            $connection = new InstagramConnection($environment, $this->username, $callbackPath, $transport);
        } catch (Throwable) {
            $connection = null; // Missing optional credentials must not disable manual editing.
        }
        $this->connection = $connection;
    }

    public function sessionDirectory(): string
    {
        return $this->storage->sessions();
    }

    private function snapshot(?array $current): array
    {
        if ($current === null) {
            return [
                'schema' => 1,
                'username' => $this->username,
                'selection' => $this->initial,
                'draft' => [],
                'version' => hash('sha256', $this->username . json_encode($this->initial, JSON_THROW_ON_ERROR)),
                'credential' => '',
                'updated_by' => 0,
                'synced_at' => 0,
                'attempted_at' => 0,
                'recent' => [],
            ];
        }
        if (($current['username'] ?? null) !== $this->username
            || !is_string($current['version'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $current['version'])
            || !is_array($current['recent'] ?? null) || !is_array($current['selection'] ?? null)
            || !is_int($current['attempted_at'] ?? null) || !is_int($current['synced_at'] ?? null)
            || !is_string($current['credential'] ?? null)) {
            throw new RuntimeException('social.snapshot');
        }
        $current['selection'] = InstagramSelection::normalize($current['selection'], $this->username);
        return $current;
    }

    /** @return list<array{permalink:string}> */
    public function items(): array
    {
        $current = $this->snapshot($this->storage->read());
        $fresh = $current['synced_at'] > time() - self::TTL && $current['synced_at'] <= time()
            && $current['credential'] !== '';
        $recent = $fresh ? InstagramPosts::select($current['recent'], $this->username) : [];
        return InstagramSelection::items($this->username, $current['selection'], array_column($recent, 'permalink'));
    }

    private function expires(array $current): int
    {
        if ($this->connection === null || $current['credential'] === '') {
            return 0;
        }
        try {
            return $this->connection->open($current['credential'])['expires_at'];
        } catch (Throwable) {
            return 0;
        }
    }

    public function read(): array
    {
        $current = $this->snapshot($this->storage->read());
        $expiry = $this->expires($current);
        $editing = $current['selection'];
        if (!empty($current['draft'])) {
            $editing['posts'] = InstagramSelection::normalize(['mode' => 'manual', 'posts' => $current['draft']], $this->username)['posts'];
        }
        return $editing + [
            'version' => $current['version'],
            'username' => $this->username,
            'configured' => $this->connection !== null,
            'connected' => $expiry > time(),
            'expires_at' => $expiry,
            'synced_at' => $current['synced_at'],
            'has_authorization' => $current['credential'] !== '',
            'draft' => !empty($current['draft']),
        ];
    }

    private function edit(int $actorId, ?string $version, callable $change): void
    {
        if ($actorId < 1) {
            throw new InvalidArgumentException('social.actor');
        }
        $this->storage->write(function (?array $raw) use ($actorId, $version, $change): array {
            $current = $this->snapshot($raw);
            if ($version !== null && !hash_equals($current['version'], $version)) {
                throw new RuntimeException('social.conflict');
            }
            $current = $change($current);
            $current['updated_by'] = $actorId;
            $current['version'] = bin2hex(random_bytes(32));
            return $current;
        });
    }

    public function save(array $submission, string $version, int $actorId): void
    {
        $selection = InstagramSelection::normalize($submission, $this->username);
        $this->edit($actorId, $version, function (array $current) use ($selection): array {
            if ($selection['mode'] !== 'manual' && $this->expires($current) <= time()) {
                throw new InvalidArgumentException('social.connect_first');
            }
            $current['selection'] = $selection;
            $current['draft'] = [];
            return $current;
        });
    }

    private function requireConnection(): InstagramConnection
    {
        return $this->connection ?? throw new RuntimeException('social.not_configured');
    }

    public function begin(array &$session, int $actorId): string
    {
        if ($actorId < 1) {
            throw new InvalidArgumentException('social.actor');
        }
        $url = $this->requireConnection()->client->begin($session);
        $session['actor'] = $actorId;
        $session['version'] = $this->read()['version'];
        return $url;
    }

    public function connect(array &$session, #[SensitiveParameter] string $state, #[SensitiveParameter] string $code, int $actorId): void
    {
        $pending = $session;
        $session = [];
        if ($actorId <= 0 || ($pending['actor'] ?? null) !== $actorId || !is_string($pending['version'] ?? null)) {
            throw new RuntimeException('social.authorization');
        }
        if (!hash_equals($this->read()['version'], $pending['version'])) {
            throw new RuntimeException('social.conflict');
        }
        $provider = $this->requireConnection();
        $account = $provider->client->connect($pending, $state, $code, $this->username);
        $sealed = $provider->seal($account);
        $this->edit($actorId, $pending['version'], static function (array $current) use ($sealed): array {
            return array_replace($current, ['credential' => $sealed, 'synced_at' => 0, 'attempted_at' => 0, 'recent' => []]);
        });
    }

    public function disconnect(int $actorId): void
    {
        $this->edit($actorId, null, static function (array $current): array {
            if ($current['selection']['mode'] === 'automatic') {
                $current['draft'] = $current['selection']['posts'];
                $current['selection']['posts'] = [];
            }
            $current['selection']['mode'] = 'manual';
            return array_replace($current, ['credential' => '', 'synced_at' => 0, 'attempted_at' => 0, 'recent' => []]);
        });
    }

    /** Run via scheduler, or on an authenticated POST. No token reaches the admin view. */
    public function sync(): void
    {
        $provider = $this->requireConnection();
        $failed = false;
        $this->storage->write(function (?array $raw) use ($provider, &$failed): array {
            $current = $this->snapshot($raw);
            $now = time();
            if ($current['attempted_at'] > $now - self::INTERVAL) {
                throw new RuntimeException('social.wait');
            }
            $account = $provider->open($current['credential']);
            if ($account['expires_at'] <= $now) {
                throw new RuntimeException('social.expired');
            }
            $current['attempted_at'] = $now;
            try {
                if ($account['expires_at'] < $now + 10 * 86400) {
                    $account = array_replace($account, $provider->client->refresh($account['access_token']));
                    $current['credential'] = $provider->seal($account);
                }
                $current['recent'] = $provider->client->posts($account['access_token'], $account['user_id'], $this->username);
                $current['synced_at'] = $now;
            } catch (Throwable) {
                // Commit a successful renewal and the rate limit even if the second call failed.
                $failed = true;
            }
            return $current;
        });
        if ($failed) {
            throw new RuntimeException('social.sync_failed');
        }
    }
}
