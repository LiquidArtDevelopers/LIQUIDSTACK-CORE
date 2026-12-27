<?php

declare(strict_types=1);

namespace App\Core\Social\Instagram;

use Closure;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Instagram Login for professional accounts. The caller owns the authenticated
 * session, token storage, renewal schedule and public cache. Never expose the
 * returned credentials to the browser or a generic activity logger.
 */
final class InstagramLogin
{
    private const PERMISSION = 'instagram_business_basic';
    private const GRAPH = 'https://graph.instagram.com';
    private const CHALLENGE = 'instagram_oauth';
    private const LIFETIME = 600;

    private readonly Closure $request;

    /** @param null|callable(string,string,array,?string):array $transport Method, endpoint, fields, bearer => decoded JSON. */
    public function __construct(
        private readonly string $appId,
        #[SensitiveParameter] private readonly string $appSecret,
        private readonly string $redirectUri,
        private readonly string $version = 'v27.0',
        ?callable $transport = null,
    ) {
        $parts = parse_url($redirectUri);
        if (!self::id($appId) || !preg_match('/^[a-zA-Z0-9._-]{1,256}$/D', $appSecret)
            || !preg_match('/^v[1-9][0-9]\.0$/D', $version)
            || !filter_var($redirectUri, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || empty($parts['path'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\\\\]/', $redirectUri)) {
            throw new RuntimeException('Invalid Instagram application configuration.');
        }
        $this->request = $transport === null ? self::send(...) : Closure::fromCallable($transport);
    }

    public function __debugInfo(): array
    {
        return ['version' => $this->version];
    }

    /** The caller must persist this array in the initiating administrator's session. */
    public function begin(array &$session): string
    {
        $state = bin2hex(random_bytes(32));
        $session[self::CHALLENGE] = [
            'digest' => hash('sha256', $state),
            'issued' => time(),
            'app' => $this->appId,
            'redirect' => $this->redirectUri,
        ];
        return 'https://www.instagram.com/oauth/authorize?' . http_build_query([
            'client_id' => $this->appId,
            'redirect_uri' => $this->redirectUri,
            'scope' => self::PERMISSION,
            'response_type' => 'code',
            'enable_fb_login' => 'false',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Read-only preflight for a same-origin confirmation step after the external redirect. */
    public static function challengeMatches(array $session, #[SensitiveParameter] string $state): bool
    {
        $challenge = $session[self::CHALLENGE] ?? null;
        $now = time();
        return is_array($challenge) && is_string($challenge['digest'] ?? null)
            && is_int($challenge['issued'] ?? null) && $challenge['issued'] <= $now
            && $now - $challenge['issued'] < self::LIFETIME
            && preg_match('/^[a-f0-9]{64}$/D', $state)
            && hash_equals($challenge['digest'], hash('sha256', $state));
    }

    /**
     * A denied request has an empty code. Persist the consumed challenge even on failure.
     * @return array{user_id:string,username:string,access_token:string,expires_at:int}
     */
    public function connect(
        array &$session,
        #[SensitiveParameter] string $state,
        #[SensitiveParameter] string $code,
        string $expectedUsername,
    ): array {
        if (!self::challengeMatches($session, $state)) {
            throw new RuntimeException('Unknown Instagram authorization request.');
        }
        $challenge = $session[self::CHALLENGE];
        unset($session[self::CHALLENGE]);
        if (($challenge['app'] ?? null) !== $this->appId || ($challenge['redirect'] ?? null) !== $this->redirectUri
            || !preg_match('/^[a-zA-Z0-9._~+\/=-]{1,4096}$/D', $code)) {
            throw new RuntimeException('Instagram authorization expired or was declined.');
        }
        $expectedUsername = self::username($expectedUsername);
        $reply = $this->call('POST', 'https://api.instagram.com/oauth/access_token', [
            'client_id' => $this->appId,
            'client_secret' => $this->appSecret,
            'grant_type' => 'authorization_code',
            'redirect_uri' => $this->redirectUri,
            'code' => $code,
        ]);
        $grant = $reply['data'] ?? [$reply];
        if (!is_array($grant) || count($grant) !== 1 || !is_array($grant[0] ?? null)) {
            throw new RuntimeException('Invalid Instagram authorization response.');
        }
        $grant = $grant[0];
        $permissions = $grant['permissions'] ?? null;
        if ($permissions !== self::PERMISSION && $permissions !== [self::PERMISSION]) {
            throw new RuntimeException('Unexpected Instagram permissions.');
        }
        // The app-scoped ID returned with the code is not an authoritative media owner ID.
        $credentials = $this->credentials('/access_token', [
            'grant_type' => 'ig_exchange_token',
            'client_secret' => $this->appSecret,
            'access_token' => self::token($grant['access_token'] ?? null),
        ]);
        return $this->account($credentials['access_token'], $expectedUsername) + $credentials;
    }

    /**
     * The caller schedules renewal after day one and before expires_at.
     * @return array{access_token:string,expires_at:int}
     */
    public function refresh(#[SensitiveParameter] string $token): array
    {
        return $this->credentials('/refresh_access_token', [
            'grant_type' => 'ig_refresh_token',
            'access_token' => self::token($token),
        ]);
    }

    /** @return list<array{permalink:string,timestamp:string,username:string}> */
    public function posts(#[SensitiveParameter] string $token, string $userId, string $username): array
    {
        if (!self::id($userId)) {
            throw new RuntimeException('Invalid Instagram owner ID.');
        }
        $username = self::username($username);
        $account = $this->account(self::token($token), $username);
        if ($account['user_id'] !== $userId) {
            throw new RuntimeException('Instagram account mismatch.');
        }
        $media = $this->call('GET', self::GRAPH . "/{$this->version}/{$userId}/media", [
            'fields' => 'permalink,timestamp,username',
            'limit' => 12,
        ], $token);
        if (!is_array($media['data'] ?? null) || !array_is_list($media['data'])) {
            throw new RuntimeException('Invalid Instagram media response.');
        }
        return InstagramPosts::select($media['data'], $username);
    }

    private function account(#[SensitiveParameter] string $token, string $expected): array
    {
        $me = $this->call('GET', self::GRAPH . "/{$this->version}/me", [
            'fields' => 'user_id,username,account_type',
        ], $token);
        if (!self::id($me['user_id'] ?? null)
            || !is_string($me['username'] ?? null) || strtolower($me['username']) !== $expected
            || !is_string($me['account_type'] ?? null)
            || !in_array(strtoupper($me['account_type']), ['BUSINESS', 'MEDIA_CREATOR'], true)) {
            throw new RuntimeException('Expected an authorized Instagram professional account.');
        }
        return ['user_id' => (string) $me['user_id'], 'username' => $expected];
    }

    private static function id(mixed $value): bool
    {
        return (is_string($value) || is_int($value)) && preg_match('/^[1-9][0-9]{0,24}$/D', (string) $value);
    }

    private static function token(#[SensitiveParameter] mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-zA-Z0-9._~+\/=-]{1,4096}$/D', $value)) {
            throw new RuntimeException('Invalid Instagram token.');
        }
        return $value;
    }

    private static function username(string $value): string
    {
        if (!preg_match('/^(?!\.)(?!.*\.\.)[a-zA-Z0-9_.]{1,30}(?<!\.)$/D', $value)) {
            throw new RuntimeException('Invalid Instagram account name.');
        }
        return strtolower($value);
    }

    private function credentials(string $path, #[SensitiveParameter] array $fields): array
    {
        $now = time();
        $result = $this->call('GET', self::GRAPH . $path, $fields);
        $seconds = $result['expires_in'] ?? null;
        if (!is_int($seconds) || $seconds < 1 || $seconds > 60 * 86400
            || !is_string($result['token_type'] ?? null) || strtolower($result['token_type']) !== 'bearer') {
            throw new RuntimeException('Invalid Instagram authorization lifetime.');
        }
        return ['access_token' => self::token($result['access_token'] ?? null), 'expires_at' => $now + $seconds];
    }

    private function call(
        string $method,
        string $endpoint,
        #[SensitiveParameter] array $fields,
        #[SensitiveParameter] ?string $bearer = null,
    ): array {
        try {
            $result = ($this->request)($method, $endpoint, $fields, $bearer);
            if (is_array($result) && !isset($result['error']) && !isset($result['error_type'])) {
                return $result;
            }
        } catch (Throwable) {
            // Discard provider and transport errors. They may include the URL, secrets or response.
        }
        throw new RuntimeException('Instagram request failed.');
    }

    /** The endpoint is always a hard-coded Meta origin. Redirects are forbidden. */
    private static function send(
        string $method,
        string $endpoint,
        #[SensitiveParameter] array $fields,
        #[SensitiveParameter] ?string $bearer,
    ): array {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('Instagram requires cURL.');
        }
        if ($method === 'GET') {
            $endpoint .= '?' . http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = ['Accept: application/json'];
        if ($bearer !== null) {
            $headers[] = 'Authorization: Bearer ' . $bearer;
        }
        $body = '';
        $options = [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 9,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 65536) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $fields;
        }
        $handle = curl_init($endpoint);
        if (!$handle || !curl_setopt_array($handle, $options) || !curl_exec($handle)
            || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new RuntimeException('Instagram HTTP error.');
        }
        return json_decode($body, true, 12, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }
}
