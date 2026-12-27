<?php

declare(strict_types=1);

use App\Core\WebAdmin\Social\InstagramConnection;
use App\Core\WebAdmin\Social\SocialChallenge;
use App\Core\WebAdmin\Social\SocialStorage;
use App\Core\WebAdmin\Social\SocialStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/** Integration of the real module configuration, private store and OAuth client, entirely offline. */
final class InstagramConnectionTest extends TestCase
{
    private const ACTOR = 23;
    private const NAME = 'school.test';
    private const CALLBACK = '/panel/social/callback';
    private const PROFILE = 'https://www.instagram.com/school.test/';
    private const PIN = 'https://www.instagram.com/p/Pinned/';
    private const RECENT = [
        'https://www.instagram.com/reel/New-03/',
        'https://www.instagram.com/p/New-02/',
        'https://www.instagram.com/reel/New-01/',
    ];
    private const OWNER = ['username' => 'School.test', 'user_id' => '6123', 'account_type' => 'BUSINESS'];
    private const GRANT = ['data' => [[
        'access_token' => 'fictional-short',
        'permissions' => 'instagram_business_basic',
        'user_id' => '7891',
    ]]];
    private const TOKEN = ['access_token' => 'fictional-long', 'token_type' => 'bearer', 'expires_in' => 5183944];

    private string $root;
    private array $env;
    private SocialStorage $storage;
    private SocialStore $store;
    private array $replies = [];
    private array $calls = [];

    protected function setUp(): void
    {
        if (!extension_loaded('openssl')) {
            self::markTestSkipped('Instagram credentials require OpenSSL.');
        }
        $temp = realpath(sys_get_temp_dir());
        self::assertIsString($temp);
        $this->root = $temp . '/liquidstack-instagram-' . bin2hex(random_bytes(10));
        $files = new Filesystem();
        $files->mkdir($this->root . '/App/config/modules', 0700);
        $files->dumpFile($this->root . '/App/config/modules/social.php', <<<'PHP'
            <?php
            return [
                'enabled' => true,
                'instagram' => [
                    'username' => 'school.test',
                    'mode' => 'manual',
                    'profile' => true,
                    'posts' => ['https://www.instagram.com/p/Pinned/'],
                ],
            ];
            PHP);
        $this->env = [
            'RAIZ' => 'https://school.example/',
            'DEV_MODE' => '0',
            'LIQUIDSTACK_SOCIAL_STORAGE' => $this->root . '/private/social',
            'LIQUIDSTACK_SOCIAL_ENCRYPTION_KEY' => base64_encode(random_bytes(32)),
            'LIQUIDSTACK_INSTAGRAM_APP_ID' => '12345',
            'LIQUIDSTACK_INSTAGRAM_APP_SECRET' => 'fictional-secret',
            'LIQUIDSTACK_INSTAGRAM_API_VERSION' => 'v27.0',
        ];
        $this->storage = new SocialStorage($this->root, self::NAME, $this->env['LIQUIDSTACK_SOCIAL_STORAGE']);
        $this->store = new SocialStore($this->root, $this->env, self::CALLBACK, $this->transport(...));
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            (new Filesystem())->remove($this->root);
        }
    }

    private function transport(string $verb, string $url, array $fields, ?string $bearer): array
    {
        $this->calls[] = [$verb, $url, $bearer];
        $reply = array_shift($this->replies);
        if (!is_array($reply)) {
            throw new RuntimeException('Unexpected transport call.');
        }
        return $reply;
    }

    private function connection(array $overrides = []): InstagramConnection
    {
        return new InstagramConnection($overrides + $this->env, self::NAME, self::CALLBACK, $this->transport(...));
    }

    private function begin(array &$pending): string
    {
        $url = $this->store->begin($pending, self::ACTOR);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('https://school.example' . self::CALLBACK, $query['redirect_uri']);
        self::assertSame('instagram_business_basic', $query['scope']);
        self::assertSame([], $this->calls);
        return $query['state'];
    }

    private function connect(): void
    {
        $pending = [];
        $state = $this->begin($pending);
        $this->replies = [self::GRANT, self::TOKEN, self::OWNER];
        $this->store->connect($pending, $state, 'fictional-code', self::ACTOR);
        self::assertSame([], $pending);
        self::assertSame([], $this->replies);
    }

    private function save(string $mode, bool $profile, array $posts = []): void
    {
        $this->store->save(compact('mode', 'profile', 'posts'), $this->store->read()['version'], self::ACTOR);
    }

    private function sync(): void
    {
        $rows = [];
        foreach (self::RECENT as $i => $url) {
            $rows[] = [
                'username' => self::NAME, 'permalink' => $url,
                'timestamp' => '2025-01-0' . (3 - $i) . 'T12:00:00Z', 'ignored' => 'private-cdn-url',
            ];
        }
        $this->replies = [self::OWNER, ['data' => array_reverse($rows)]];
        $this->store->sync();
        self::assertSame([], $this->replies);
    }

    private function urls(): array
    {
        // Public SSR can read links without loading the login credentials or contacting Meta.
        $public = new SocialStore($this->root, ['LIQUIDSTACK_SOCIAL_STORAGE' => $this->env['LIQUIDSTACK_SOCIAL_STORAGE']]);
        return array_column($public->items(), 'permalink');
    }

    private function reject(string $reason, callable $action): void
    {
        try {
            $action();
            self::fail('Operation unexpectedly succeeded.');
        } catch (RuntimeException | InvalidArgumentException $exception) {
            self::assertSame($reason, $exception->getMessage());
        }
    }

    public function testSessionBoundChallengeIsSingleUseAndCredentialsStayPrivate(): void
    {
        self::assertTrue(SocialStore::enabled($this->root));
        self::assertTrue($this->store->read()['configured']);
        self::assertFalse($this->store->read()['connected']);
        $pending = [];
        $state = $this->begin($pending);
        $directory = $this->store->sessionDirectory();
        $challenge = new SocialChallenge($directory, 'first-session');
        $challenge->remember($pending);
        $other = new SocialChallenge($directory, 'other-session');
        $this->reject('social.challenge', fn() => $other->verify($state, true));
        $this->reject('social.challenge', fn() => $challenge->verify($state . 'x', true));
        self::assertSame($pending, $challenge->verify($state, false));
        $confirmed = $challenge->verify($state, true);
        $this->reject('social.challenge', fn() => $challenge->verify($state, true));
        $this->replies = [self::GRANT, self::TOKEN, self::OWNER];
        $this->store->connect($confirmed, $state, 'fictional-code', self::ACTOR);
        self::assertSame([], $confirmed);
        $this->reject('social.authorization', fn() => $this->store->connect($confirmed, $state, 'fictional-code', self::ACTOR));
        self::assertCount(3, $this->calls);
        $admin = $this->store->read();
        $stored = $this->storage->read();
        self::assertTrue($admin['connected']);
        self::assertTrue($admin['has_authorization']);
        self::assertSame(self::ACTOR, $stored['updated_by']);
        self::assertArrayNotHasKey('credential', $admin);
        self::assertSame([self::PROFILE, self::PIN], $this->urls());
        $private = $this->connection()->open($stored['credential']);
        self::assertSame('fictional-long', $private['access_token']);
        self::assertSame('6123', $private['user_id']);
        self::assertSame($admin['expires_at'], $private['expires_at']);
        $snapshot = json_encode([$stored, $admin, $this->urls()], JSON_THROW_ON_ERROR);
        foreach (['fictional-secret', 'fictional-code', 'fictional-short', 'fictional-long', $state] as $privateValue) {
            self::assertStringNotContainsString($privateValue, $snapshot);
        }
        $otherSite = $this->connection(['RAIZ' => 'https://other.example/']);
        $this->reject('social.connection', fn() => $otherSite->open($stored['credential']));
    }

    #[DataProvider('invalidAttempts')]
    public function testNoPersistedAuthorizationOnMismatch(string $case): void
    {
        $pending = [];
        $state = $this->begin($pending);
        $actor = self::ACTOR;
        $expectedCalls = 0;
        if ($case === 'actor') {
            ++$actor;
        } elseif ($case === 'state') {
            $state .= 'x';
        } else {
            $expectedCalls = 3;
            $wrong = $case === 'personal' ? ['account_type' => 'PERSONAL'] : ['username' => 'different'];
            $this->replies = [self::GRANT, self::TOKEN, $wrong + self::OWNER];
        }
        try {
            $this->store->connect($pending, $state, 'fictional-code', $actor);
            self::fail('Wrong actor, challenge or account was accepted.');
        } catch (RuntimeException) {
            self::assertSame([], $pending);
            self::assertCount($expectedCalls, $this->calls);
            self::assertNull($this->storage->read());
            self::assertFalse($this->store->read()['connected']);
            self::assertSame([self::PROFILE, self::PIN], $this->urls());
        }
    }

    public static function invalidAttempts(): iterable
    {
        foreach (['actor', 'state', 'personal', 'different account'] as $case) {
            yield $case => [$case];
        }
    }

    public function testConcurrentEditInvalidatesPendingLinkBeforeRemoteCall(): void
    {
        $pending = [];
        $state = $this->begin($pending);
        $this->save('manual', false, [self::PIN]);
        $this->reject('social.conflict', fn() => $this->store->connect($pending, $state, 'fictional-code', self::ACTOR));
        self::assertSame([], $this->calls);
        self::assertSame([self::PIN], $this->urls());
        self::assertFalse($this->store->read()['connected']);
    }

    public function testMixedAndAutomaticReuseTheSameCacheAndDisconnectPreservesEditorialPosts(): void
    {
        $this->connect();
        $this->sync();
        self::assertSame([self::PROFILE, self::PIN], $this->urls());
        $this->save('automatic', false, [self::PIN]);
        self::assertSame(self::RECENT, $this->urls());
        $this->save('automatic', true);
        self::assertSame([self::PROFILE, self::RECENT[0], self::RECENT[1]], $this->urls());
        $this->save('mixed', false, [self::PIN, self::RECENT[0]]);
        self::assertSame([self::PIN, self::RECENT[0], self::RECENT[1]], $this->urls());
        $this->save('mixed', true, [self::PIN]);
        self::assertSame([self::PROFILE, self::PIN, self::RECENT[0]], $this->urls());
        self::assertStringNotContainsString('private-cdn-url', json_encode($this->storage->read(), JSON_THROW_ON_ERROR));
        $this->store->disconnect(self::ACTOR);
        $snapshot = $this->storage->read();
        self::assertSame([], $snapshot['recent']);
        self::assertSame('', $snapshot['credential']);
        self::assertSame(0, $snapshot['synced_at']);
        self::assertSame(0, $snapshot['attempted_at']);
        self::assertFalse($this->store->read()['has_authorization']);
        self::assertSame('manual', $this->store->read()['mode']);
        self::assertSame([self::PROFILE, self::PIN], $this->urls());
        self::assertCount(5, $this->calls);
    }

    public function testAutomaticDisconnectDoesNotRepublishHiddenManualPosts(): void
    {
        $this->connect();
        $this->sync();
        $this->save('automatic', true, [self::PIN]);
        $this->store->disconnect(self::ACTOR);
        $editing = $this->store->read();
        self::assertFalse($editing['connected']);
        self::assertTrue($editing['draft']);
        self::assertSame([self::PIN], $editing['posts']);
        self::assertSame([self::PROFILE], $this->urls());
        $this->save('manual', true, $editing['posts']);
        self::assertFalse($this->store->read()['draft']);
        self::assertSame([self::PROFILE, self::PIN], $this->urls());
    }

    public function testSuccessfulEmptyResultRemovesOldReferencesImmediately(): void
    {
        $this->connect();
        $this->save('automatic', false);
        $this->sync();
        self::assertSame(self::RECENT, $this->urls());
        $this->storage->write(static fn(array $s): array => ['attempted_at' => time() - 901] + $s);
        $this->replies = [self::OWNER, ['data' => []]];
        $this->store->sync();
        self::assertSame([], $this->urls());
        self::assertSame([], $this->storage->read()['recent']);
        self::assertTrue($this->store->read()['connected']);
    }

    public function testFailuresKeepTheLastSnapshotForOneDayAndRespectBackoff(): void
    {
        $this->connect();
        $this->save('mixed', true, [self::PIN]);
        $this->sync();
        $this->reject('social.wait', fn() => $this->store->sync());
        self::assertCount(5, $this->calls);
        $this->storage->write(static fn(array $s): array => ['attempted_at' => time() - 901] + $s);
        $this->replies = [self::OWNER, ['error' => 'private-service-error']];
        $this->reject('social.sync_failed', fn() => $this->store->sync());
        $this->reject('social.wait', fn() => $this->store->sync());
        self::assertCount(7, $this->calls);
        self::assertSame([self::PROFILE, self::PIN, self::RECENT[0]], $this->urls());
        $this->storage->write(static fn(array $s): array => ['synced_at' => time() - 86400] + $s);
        self::assertSame([self::PROFILE, self::PIN], $this->urls());
        self::assertStringNotContainsString('private-service-error', json_encode($this->storage->read(), JSON_THROW_ON_ERROR));
    }

    public function testSuccessfulRefreshSurvivesFailedMediaFetchAndExpiryRequiresReconnection(): void
    {
        $this->connect();
        $connection = $this->connection();
        $changeExpiry = function (int $expiration) use ($connection): void {
            $this->storage->write(static function (array $s) use ($connection, $expiration): array {
                $credentials = $connection->open($s['credential']);
                $s['credential'] = $connection->seal(['expires_at' => $expiration] + $credentials);
                $s['attempted_at'] = 0;
                return $s;
            });
        };
        $changeExpiry(time() + 3 * 86400);
        $this->replies = [['access_token' => 'renewed-token'] + self::TOKEN, self::OWNER, ['error' => 'unavailable']];
        $this->reject('social.sync_failed', fn() => $this->store->sync());
        self::assertSame('https://graph.instagram.com/refresh_access_token', $this->calls[3][1]);
        self::assertSame('renewed-token', $this->calls[4][2]);
        $renewed = $connection->open($this->storage->read()['credential']);
        self::assertSame('renewed-token', $renewed['access_token']);
        self::assertGreaterThan(time() + 30 * 86400, $renewed['expires_at']);
        $changeExpiry(time() - 1);
        $this->reject('social.expired', fn() => $this->store->sync());
        self::assertFalse($this->store->read()['connected']);
        self::assertCount(6, $this->calls);
    }
}
