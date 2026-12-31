<?php
declare(strict_types=1);

namespace App\Core\Commerce\Scheduled\Payments;

use InvalidArgumentException;
use RuntimeException;

/** Server-to-server only. Each message direction has a distinct signature domain. */
final class PlatformProtocol
{
    public const TTL = 150;
    public const LIMIT = 65536;
    public const EVENT_PATH = '/_liquidstack/scheduled/stripe';

    public function __construct(
        public readonly string $origin,
        public readonly string $tenant,
        public readonly string $mode,
        #[\SensitiveParameter] private readonly string $key,
    ) {
        self::host($origin);
        if (!preg_match('/^[a-z][a-z0-9-]{1,39}$/D', $tenant)
            || !in_array($mode, ['live','test'], true)
            || !preg_match('/^[a-f0-9]{64}$/D', $key)) {
            throw new InvalidArgumentException('platform_profile');
        }
    }

    public function __debugInfo(): array
    {
        return ['origin'=>$this->origin,'tenant'=>$this->tenant,'mode'=>$this->mode];
    }

    public static function host(string $origin): string
    {
        if (!preg_match('/^https:\/\/([a-z0-9.-]{3,253})$/D', $origin, $match)
            || !filter_var($match[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !str_contains($match[1], '.') || str_ends_with($match[1], '.')
            || filter_var($match[1], FILTER_VALIDATE_IP)) {
            throw new InvalidArgumentException('platform_origin');
        }
        return $match[1];
    }

    public function path(): string
    {
        return '/v1/tenants/' . $this->tenant;
    }

    public static function decode(#[\SensitiveParameter] string $raw): array
    {
        if ($raw === '' || strlen($raw) > self::LIMIT) throw new InvalidArgumentException('platform_size');
        $data=json_decode($raw,true,12,JSON_THROW_ON_ERROR);
        if (!is_array($data) || array_is_list($data)) throw new InvalidArgumentException('platform_payload');
        return $data;
    }

    private function mac(string $purpose, #[\SensitiveParameter] string $raw, int $time, string $nonce): string
    {
        $scope = implode("\n", ['ls-scheduled-v1','POST',$this->origin,$this->tenant,$this->mode,$purpose,$time,$nonce]);
        return hash_hmac('sha256', $scope . "\n" . $raw, hex2bin($this->key));
    }

    public function sign(string $purpose, #[\SensitiveParameter] string $raw, string $nonce): string
    {
        $time=time();
        return 'v1:' . $time . ':' . $nonce . ':' . $this->mac($purpose, $raw, $time, $nonce);
    }

    public function verify(string $purpose, #[\SensitiveParameter] string $raw, #[\SensitiveParameter] string $header): string
    {
        if ($raw === '' || strlen($raw) > self::LIMIT
            || !preg_match('/^v1:([1-9][0-9]{9}):([a-f0-9]{32}):([a-f0-9]{64})$/D', $header, $m)
            || abs(time() - (int)$m[1]) > self::TTL
            || !hash_equals($this->mac($purpose, $raw, (int)$m[1], $m[2]), $m[3])) {
            throw new InvalidArgumentException('platform_signature');
        }
        return $m[2];
    }

    /** Trusted configured HTTPS origins only. No redirects, no secrets in URLs. */
    public static function post(string $url, #[\SensitiveParameter] string $raw, #[\SensitiveParameter] string $header): array
    {
        $body='';
        $signature='';
        $ch=curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>25, CURLOPT_POST=>true,
            CURLOPT_POSTFIELDS=>$raw,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json','X-Scheduled-Signature: '.$header],
            CURLOPT_WRITEFUNCTION=>static function ($ch,$data) use (&$body): int {
                if (strlen($body)+strlen($data)>self::LIMIT) return 0;
                $body.=$data;
                return strlen($data);
            },
            CURLOPT_HEADERFUNCTION=>static function ($ch,$line) use (&$signature): int {
                if (stripos($line,'X-Scheduled-Signature:')===0) $signature.=trim(substr($line,22));
                return strlen($line);
            },
        ]);
        if (curl_exec($ch)===false) throw new RuntimeException('platform_transport');
        return ['status'=>(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE),'body'=>$body,'signature'=>$signature];
    }
}
