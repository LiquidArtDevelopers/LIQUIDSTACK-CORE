<?php

declare(strict_types=1);

use App\Core\Social\Instagram\InstagramLogin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InstagramLoginTest extends TestCase
{
    private const CALLBACK = 'https://school.example/admin/social/callback';
    private const TOKEN = ['access_token' => 'long.test', 'token_type' => 'bearer', 'expires_in' => 5183944];
    private const ACCOUNT = ['account_type' => 'BUSINESS', 'username' => 'School.test', 'user_id' => '17345'];
    private const GRANT = [
        'access_token' => 'short.test',
        'user_id' => '1023',
        'permissions' => 'instagram_business_basic',
    ];

    private array $calls = [];
    private array $replies = [];

    private function provider(string $redirect = self::CALLBACK, string $appId = '12345'): InstagramLogin
    {
        return new InstagramLogin(
            $appId,
            'fictional-secret',
            $redirect,
            'v27.0',
            function (string $verb, string $endpoint, array $fields, ?string $bearer): array {
                $this->calls[] = [$verb, $endpoint, $fields, $bearer];
                $reply = array_shift($this->replies);
                if ($reply instanceof Throwable) {
                    throw $reply;
                }
                return $reply;
            }
        );
    }

    private function start(InstagramLogin $provider, array &$session): string
    {
        parse_str(parse_url($provider->begin($session), PHP_URL_QUERY), $query);
        return $query['state'];
    }

    public function testAuthorizationUrlIsMinimalAndExcludesSecrets(): void
    {
        $session = ['existing' => 1];
        $provider = $this->provider();
        $url = $provider->begin($session);
        self::assertStringStartsWith('https://www.instagram.com/oauth/authorize?', $url);
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $query['state']);
        self::assertSame([
            'client_id' => '12345',
            'redirect_uri' => self::CALLBACK,
            'scope' => 'instagram_business_basic',
            'response_type' => 'code',
            'enable_fb_login' => 'false',
            'state' => $query['state'],
        ], $query);
        self::assertStringNotContainsString('fictional-secret', print_r($provider, true));
        self::assertStringNotContainsString($query['state'], json_encode($session, JSON_THROW_ON_ERROR));
        self::assertSame(1, $session['existing']);
        self::assertNotSame($query['state'], $this->start($provider, $session));
        self::assertSame([], $this->calls);
    }

    #[DataProvider('invalidConfigs')]
    public function testRejectsInvalidConfiguration(string $app, string $secret, string $uri, string $version): void
    {
        $this->expectException(RuntimeException::class);
        new InstagramLogin($app, $secret, $uri, $version);
    }

    public function testPreflightChecksStateAndLifetimeWithoutConsumingTheChallenge(): void
    {
        $provider = $this->provider();
        $session = [];
        $state = $this->start($provider, $session);
        $original = $session;
        self::assertTrue(InstagramLogin::challengeMatches($session, $state));
        self::assertFalse(InstagramLogin::challengeMatches($session, $state . 'x'));
        self::assertFalse(InstagramLogin::challengeMatches([], $state));
        self::assertSame($original, $session);
        $session['instagram_oauth']['issued'] -= 600;
        self::assertFalse(InstagramLogin::challengeMatches($session, $state));
        self::assertSame([], $this->calls);
    }

    public static function invalidConfigs(): iterable
    {
        foreach ([
            'https://user@example.com/callback',
            'http://example.com/callback',
            'https://example.com/callback?token=private',
            'https://example.com/callback#fragment',
            '//example.com/callback',
            "https://example.com/a\nb",
        ] as $uri) {
            yield ['12', 'secret', $uri, 'v27.0'];
        }
        yield ['12', 'secret', self::CALLBACK, 'v27.0/../me'];
        yield ['1/2', 'secret', self::CALLBACK, 'v27.0'];
        yield ['12', '', self::CALLBACK, 'v27.0'];
    }

    #[DataProvider('challengeCases')]
    public function testChallengeRejectedBeforeContactingInstagram(string $case): void
    {
        $provider = $this->provider();
        $session = [];
        $state = $this->start($provider, $session);
        $code = 'auth.code';
        switch ($case) {
            case 'other session': $session = []; break;
            case 'altered': $state = str_repeat('g', 64); break;
            case 'old state': $this->start($provider, $session); break;
            case 'other app': $provider = $this->provider(self::CALLBACK, '321'); break;
            case 'other callback': $provider = $this->provider(self::CALLBACK . '/'); break;
            case 'expired': $session['instagram_oauth']['issued'] -= 600; break;
            case 'future': $session['instagram_oauth']['issued'] += 1000; break;
            case 'declined': $code = ''; break;
            case 'malformed': $code = "code\n"; break;
        }
        try {
            $provider->connect($session, $state, $code, 'school.test');
            self::fail('Rejected challenge accepted.');
        } catch (RuntimeException) {
            self::assertSame([], $this->calls);
            if ($case === 'declined') {
                self::assertSame([], $session);
            }
        }
    }

    public static function challengeCases(): iterable
    {
        foreach (['other session', 'altered', 'old state', 'other app', 'other callback', 'expired', 'future', 'declined', 'malformed'] as $case) {
            yield $case => [$case];
        }
    }

    public function testConnectionReturnsVerifiedAccountAndCannotBeReplayed(): void
    {
        $session = ['existing' => 1];
        $provider = $this->provider();
        $this->replies = [['data' => [self::GRANT]], self::TOKEN, self::ACCOUNT];
        $state = $this->start($provider, $session);
        $before = time();
        $result = $provider->connect($session, $state, 'code.test', 'School.Test');
        self::assertSame(['existing' => 1], $session);
        self::assertSame('17345', $result['user_id']);
        self::assertSame('school.test', $result['username']);
        self::assertSame('long.test', $result['access_token']);
        self::assertGreaterThanOrEqual($before + 5183944, $result['expires_at']);
        self::assertLessThanOrEqual(time() + 5183944, $result['expires_at']);
        self::assertSame([
            ['POST', 'https://api.instagram.com/oauth/access_token', [
                'client_id' => '12345', 'client_secret' => 'fictional-secret',
                'grant_type' => 'authorization_code', 'redirect_uri' => self::CALLBACK, 'code' => 'code.test',
            ], null],
            ['GET', 'https://graph.instagram.com/access_token', [
                'grant_type' => 'ig_exchange_token', 'client_secret' => 'fictional-secret', 'access_token' => 'short.test',
            ], null],
            ['GET', 'https://graph.instagram.com/v27.0/me', ['fields' => 'user_id,username,account_type'], 'long.test'],
        ], $this->calls);
        try {
            $provider->connect($session, $state, 'code.test', 'school.test');
            self::fail('Replayed code accepted.');
        } catch (RuntimeException) {
            self::assertCount(3, $this->calls);
        }
    }

    #[DataProvider('invalidReplies')]
    public function testRemoteErrorsNeverLeaveSensitiveContextOrReusableChallenge(array $replies): void
    {
        $provider = $this->provider();
        $session = [];
        $state = $this->start($provider, $session);
        $this->replies = $replies;
        try {
            $provider->connect($session, $state, 'code.test', 'school.test');
            self::fail('Invalid reply accepted.');
        } catch (RuntimeException $error) {
            self::assertSame([], $session);
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString('fictional-secret', $error->getMessage());
            self::assertEmpty($this->replies);
        }
    }

    public static function invalidReplies(): iterable
    {
        yield 'service unavailable' => [[new RuntimeException('fictional-secret')]];
        yield 'API error' => [[['error' => 'fictional-secret']]];
        yield 'bad type' => [['fictional-secret']];
        yield 'empty grant' => [[['data' => []]]];
        yield 'extra grant' => [[['data' => [self::GRANT, self::GRANT]]]];
        yield 'wrong scope' => [[['permissions' => 'other'] + self::GRANT]];
        yield 'extra scope' => [[['permissions' => ['instagram_business_basic', 'other']] + self::GRANT]];
        yield 'bad token' => [[['access_token' => "token\r\n"] + self::GRANT]];
        yield 'expired' => [[self::GRANT, ['expires_in' => 0] + self::TOKEN]];
        yield 'incorrect token type' => [[self::GRANT, ['token_type' => false] + self::TOKEN]];
        yield 'personal' => [[self::GRANT, self::TOKEN, ['account_type' => 'PERSONAL'] + self::ACCOUNT]];
        yield 'different account' => [[self::GRANT, self::TOKEN, ['username' => 'other'] + self::ACCOUNT]];
        yield 'account missing ID' => [[self::GRANT, self::TOKEN, ['user_id' => null] + self::ACCOUNT]];
    }

    public function testRefreshUsesOfficialEndpointAndLeavesStorageToCaller(): void
    {
        $this->replies = [self::TOKEN];
        $before = time();
        $result = $this->provider()->refresh('current.test');
        self::assertSame('long.test', $result['access_token']);
        self::assertGreaterThanOrEqual($before + 5183944, $result['expires_at']);
        self::assertSame([['GET', 'https://graph.instagram.com/refresh_access_token',
            ['grant_type' => 'ig_refresh_token', 'access_token' => 'current.test'], null]], $this->calls);
    }

    public function testPostsAreVerifiedFilteredDeduplicatedAndLimitedToThree(): void
    {
        $post = [
            'username' => 'school.test',
            'timestamp' => '2025-03-01T10:00:00Z',
            'permalink' => 'https://instagram.com/p/Post_1/',
            'media_url' => 'private',
        ];
        $rows = [$post];
        for ($i = 2; $i <= 5; $i++) {
            $rows[] = [
                'permalink' => "https://www.instagram.com/School.test/reel/Post_{$i}/",
                'timestamp' => "2025-03-0{$i}T10:00:00+0000",
            ] + $post;
        }
        $rows[] = ['permalink' => 'https://www.instagram.com/p/Post_5/'] + $post;
        $newer = ['timestamp' => '2025-04-04T10:00:00Z'] + $post;
        $rows[] = ['username' => 'other'] + $newer;
        $rows[] = ['permalink' => 'https://instagram.com/other/p/Post_8/'] + $newer;
        $rows[] = ['permalink' => 'https://instagram.com.example/p/Post_6/'] + $newer;
        $rows[] = ['permalink' => 'https://instagram.com/p/Post_6/?key=private'] + $newer;
        $rows[] = ['timestamp' => '2025-02-31T10:00:00Z'] + $newer;
        $rows[] = ['timestamp' => '2099-02-01T10:00:00Z'] + $newer;

        $this->replies = [
            ['account_type' => 'Media_Creator'] + self::ACCOUNT,
            ['data' => $rows, 'paging' => ['next' => 'https://example.test/never-follow']],
        ];
        $posts = $this->provider()->posts('long.test', '17345', 'school.test');
        self::assertSame([5, 4, 3], array_map(static fn(array $p): int => (int) substr($p['permalink'], -2, 1), $posts));
        self::assertSame([
            'permalink' => 'https://www.instagram.com/reel/Post_5/',
            'timestamp' => '2025-03-05T10:00:00+00:00',
            'username' => 'school.test',
        ], $posts[0]);
        self::assertStringNotContainsString('private', json_encode($posts, JSON_THROW_ON_ERROR));
        self::assertSame(['GET', 'https://graph.instagram.com/v27.0/17345/media',
            ['fields' => 'permalink,timestamp,username', 'limit' => 12], 'long.test'], $this->calls[1]);
        self::assertCount(2, $this->calls);
    }

    public function testChangedAccountCannotQueryOriginalFeed(): void
    {
        $this->replies = [self::ACCOUNT];
        try {
            $this->provider()->posts('long.test', '987', 'school.test');
            self::fail('Wrong owner accepted.');
        } catch (RuntimeException) {
            self::assertCount(1, $this->calls);
        }
    }

    public function testEmptyAccountHasNoPosts(): void
    {
        $this->replies = [self::ACCOUNT, ['data' => []]];
        self::assertSame([], $this->provider()->posts('long.test', '17345', 'school.test'));
    }

    public function testInvalidMediaReplyIsNotMistakenForEmptyAccount(): void
    {
        $this->replies = [self::ACCOUNT, ['data' => ['error' => 'failure']]];
        $this->expectException(RuntimeException::class);
        $this->provider()->posts('long.test', '17345', 'school.test');
    }
}
