<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Realtime;

/**
 * Push invalidations after the booking/chat transaction commits. No PII,
 * permissions, counts, message body or account credentials travel over WS.
 */
final class Hub
{
    private const MAX_ID = 9007199254740991;
    private const PUBLISH_PATH = '/scheduled/publish';

    private function __construct(
        private readonly string $url,
        #[\SensitiveParameter] private readonly string $secret,
        private readonly string $endpoint,
        private readonly ?string $unixSocket,
        private readonly bool $simulation = false
    ) {
    }

    /** Passing an array explicitly isolates diagnostics and tests from the runtime. */
    public static function fromEnvironment(#[\SensitiveParameter] ?array $env = null): self
    {
        $read = static function (string $key) use ($env): string {
            $value = $env === null ? ($_ENV[$key] ?? $_SERVER[$key] ?? getenv($key)) : ($env[$key] ?? null);
            return is_string($value) ? trim($value) : '';
        };
        $disabled = new self('', '', '', null);
        $mode = $read('SCHEDULED_SIMULATION');
        if (!in_array($mode, ['', '0', '1'], true)
            || ($env !== null && array_key_exists('SCHEDULED_SIMULATION', $env) && !is_string($env['SCHEDULED_SIMULATION']))) {
            return $disabled;
        }
        $url = $read('SCHEDULED_WS_URL');
        $secret = $read('SCHEDULED_WS_SECRET');
        $publisher = $read('SCHEDULED_WS_PUBLISH');
        if (strlen($secret) < 32 || !extension_loaded('curl')
            || !preg_match('~\A(wss?)://([a-z0-9][a-z0-9.-]*)(?::([1-9]\d{0,4}))?/scheduled/ws\z~D', $url, $parts)
            || (int)($parts[3] ?? 0) > 65535
            || ($parts[1] !== 'wss' && !in_array($parts[2], ['localhost', '127.0.0.1'], true))) {
            return $disabled;
        }
        // Never follow a caller-controlled URL or disclose a signed POST to another host.
        $pinned = 'https://' . $parts[2] . (isset($parts[3]) ? ':' . $parts[3] : '');
        if (($parts[1] === 'wss' && $publisher === $pinned)
            || (preg_match('~\Ahttp://127\.0\.0\.1:([1-9]\d{0,4})\z~D', $publisher, $port) && (int)$port[1] <= 65535)) {
            return new self($url, $secret, $publisher . self::PUBLISH_PATH, null, $mode === '1');
        }
        if (defined('CURLOPT_UNIX_SOCKET_PATH') && preg_match('~\Aunix://(/[a-zA-Z0-9_./-]+\.sock)\z~D', $publisher, $socket)
            && !str_contains($socket[1], '..')) {
            return new self($url, $secret, 'http://localhost' . self::PUBLISH_PATH, $socket[1], $mode === '1');
        }
        return $disabled;
    }

    public function __debugInfo(): array
    {
        return ['enabled' => $this->enabled()];
    }

    public function enabled(): bool
    {
        return $this->url !== '';
    }

    /** Issue per connection over a private/no-store response. Resolve identity and capabilities server-side. */
    public function client(?int $userId = null, bool $admin = false): array
    {
        if (!$this->enabled() || ($userId !== null && !self::id($userId))) {
            return [];
        }
        $message = $this->envelope(['userId' => $userId, 'admin' => $admin]);
        $ticket = rtrim(strtr(base64_encode($message), '+/', '-_'), '=');
        return ['url' => $this->url, 'token' => $ticket . '.' . $this->sign('client', $ticket)];
    }

    /** One-shot check, e.g. before initiating a hold. Never poll for availability. */
    public function healthy(): bool
    {
        return $this->send(['type' => 'health']);
    }

    /** @param int|list<int>|null $expiries Active deadlines in Unix seconds, never milliseconds. */
    public function publish(int $groupId, array|int|null $expiries = null): bool
    {
        $times = self::times((array)$expiries);
        return self::id($groupId) && $times !== null
            && $this->send(['type' => 'availability', 'groupId' => $groupId, 'expiries' => $times]);
    }

    /** Target the selected account and authenticated course administrators only. */
    public function notify(int $userId): bool
    {
        return self::id($userId) && $this->send(['type' => 'account', 'userId' => $userId]);
    }

    /** @param array<int,list<int>> $groupExpiries Recover timers from the DB without emitting another change. */
    public function restore(array $groupExpiries): bool
    {
        if (!$this->enabled()) {
            return false;
        }
        $deadlines = [];
        foreach ($groupExpiries as $groupId => $expiries) {
            if (!self::id($groupId) || !is_array($expiries) || ($times = self::times($expiries)) === null) {
                return false;
            }
            foreach ($times as $time) {
                $deadlines[] = [$groupId, $time];
                if (count($deadlines) === 512) {
                    if (!$this->send(['type' => 'restore', 'deadlines' => $deadlines])) {
                        return false;
                    }
                    $deadlines = [];
                }
            }
        }
        return $deadlines === [] || $this->send(['type' => 'restore', 'deadlines' => $deadlines]);
    }

    private static function id(mixed $value): bool
    {
        return is_int($value) && $value > 0 && $value <= self::MAX_ID;
    }

    private static function times(array $input): ?array
    {
        $times = [];
        foreach ($input as $time) {
            if (!is_int($time) || $time < 1 || $time > 9999999999) {
                return null;
            }
            $times[$time] = $time;
        }
        return count($times) > 2048 ? null : array_values($times);
    }

    private function envelope(array $body): string
    {
        if ($this->simulation) $body['scope'] = 'simulation';
        return json_encode(['issuedAt' => time(), 'nonce' => bin2hex(random_bytes(16))] + $body, JSON_THROW_ON_ERROR);
    }

    private function sign(string $purpose, string $value): string
    {
        // A pre-scope hub must reject simulated grants and publications even
        // though it ignores extra JSON fields and uses the same server secret.
        $prefix = $this->simulation ? 'scheduled-v1:simulation:' : 'scheduled-v1:';
        return hash_hmac('sha256', $prefix . $purpose . ':' . $value, $this->secret);
    }

    private function send(array $payload): bool
    {
        if (!$this->enabled()) {
            return false;
        }
        $body = $this->envelope($payload);
        $handle = curl_init($this->endpoint);
        if ($handle === false) {
            return false;
        }
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Scheduled-Signature: ' . $this->sign('publish', $body),
                'Expect:',
            ],
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 650,
            CURLOPT_TIMEOUT_MS => 1600,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
        ];
        if ($this->unixSocket !== null) {
            $options[CURLOPT_UNIX_SOCKET_PATH] = $this->unixSocket;
        }
        $acknowledged = !$this->simulation;
        if ($this->simulation) {
            // A generic HTTP 204 (e.g. a legacy proxy) is not proof of isolation.
            $options[CURLOPT_HEADERFUNCTION] = static function ($handle, string $header) use (&$acknowledged): int {
                if (str_starts_with($header, 'HTTP/')) $acknowledged = false;
                if (preg_match('/^X-Scheduled-Scope:\s*simulation\s*$/iD', $header)) $acknowledged = true;
                return strlen($header);
            };
        }
        return curl_setopt_array($handle, $options) && curl_exec($handle) !== false
            && curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 204 && $acknowledged;
    }
}
