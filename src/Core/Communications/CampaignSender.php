<?php

declare(strict_types=1);

namespace App\Core\Communications;

use App\Core\WebAdmin\Configuration\WebAdminConfig;
use App\Core\WebAdmin\Http\WebAdminUi;
use App\Core\WebAdmin\Mail\WebAdminMailConfiguration as Mail;
use App\Core\WebAdmin\Mail\WebAdminMailConfigurationLoader;
use App\Core\WebAdmin\Security\{EmailAddress, InvalidEmailAddress, InvalidSecurityKey, OpaqueSecret, SecurityKey};
use Closure;
use DomainException;
use LogicException;
use PHPMailer\PHPMailer\PHPMailer;
use SensitiveParameter;
use Throwable;

/**
 * One optional sender for Communications only. An identity-only override never
 * stores the project's SMTP password. Credentials have their own encryption
 * context, independent of the key used to sign identity-only changes.
 */
final class CampaignSender
{
    public const KEY_ENV = 'LIQUIDSTACK_COMMUNICATIONS_ENCRYPTION_KEY';
    public const HOSTS_ENV = 'LIQUIDSTACK_COMMUNICATIONS_SMTP_HOSTS';
    public const FILENAME = 'campaign-sender.v1';
    private const LIMIT = 16384;

    private readonly string $path;
    private readonly Mail $base;
    private readonly array $hosts;
    private readonly ?OpaqueSecret $key;
    private readonly ?OpaqueSecret $legacyKey;
    private readonly ?OpaqueSecret $identityKey;
    private readonly ?Closure $probe;

    /** @param null|callable(Mail):bool $probe Test seam for TLS authentication, never an HTTP parameter. */
    public function __construct(string $privateDirectory, #[SensitiveParameter] array $environment, ?callable $probe = null)
    {
        $this->base = (new WebAdminMailConfigurationLoader())->load($environment);
        $this->probe = $probe === null ? null : Closure::fromCallable($probe);
        if ($privateDirectory === '' || is_link($privateDirectory)
            || (!is_dir($privateDirectory) && !@mkdir($privateDirectory, 0700, true) && !is_dir($privateDirectory))) {
            self::unavailable();
        }
        $dir = realpath($privateDirectory);
        $root = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
        $public = $root === '' ? false : realpath($root);
        if (!$dir || ($public && str_starts_with(strtolower($dir . DIRECTORY_SEPARATOR), strtolower($public . DIRECTORY_SEPARATOR)))) {
            self::unavailable();
        }
        $this->path = $dir . DIRECTORY_SEPARATOR . self::FILENAME;
        $extra = $environment[self::HOSTS_ENV] ?? [];
        if (is_string($extra)) $extra = explode(',', $extra);
        $hosts = [strtolower($this->base->smtpHost())];
        if (is_array($extra) && array_is_list($extra)) {
            foreach ($extra as $host) {
                if (is_string($host) && trim($host) !== '') $hosts[] = strtolower(trim($host));
            }
        }
        $this->hosts = array_unique($hosts);
        $security = $environment[WebAdminConfig::SECURITY_KEY_ENV] ?? '';
        try {
            $master = is_string($security) && $security !== '' ? SecurityKey::fromBase64Url($security) : null;
        } catch (InvalidSecurityKey) {
            self::unavailable();
        }
        $this->identityKey = $master
            ? OpaqueSecret::fromString($master->deriveToken('communications.sender', $this->context())) : null;

        // An explicitly configured but unusable key must never select a different key silently.
        $dedicated = array_key_exists(self::KEY_ENV, $environment);
        $encoded = $environment[self::KEY_ENV] ?? null;
        $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;
        $valid = is_string($bytes) && strlen($bytes) === 32
            && in_array($encoded, [base64_encode($bytes), rtrim(base64_encode($bytes), '=')], true);
        $this->legacyKey = $valid && $this->base->isProductionSmtp() ? OpaqueSecret::fromString($bytes) : null;
        $source = $dedicated ? ($valid ? SecurityKey::fromRawBytes($bytes) : null) : $master;
        $this->key = $source && $this->base->isProductionSmtp()
            ? OpaqueSecret::fromString(hex2bin($source->subjectHash(
                $dedicated ? 'communications.smtp.dedicated' : 'communications.smtp.webadmin', $this->smtpContext()
            ))) : null;
    }

    /** @return array<string,mixed> */
    public function current(): array
    {
        return $this->snapshot()['profile'];
    }

    public function configuration(): Mail
    {
        return $this->snapshot()['configuration'];
    }

    /** Read sender and Reply-To together so an edit cannot mix two revisions.
     * @return array{profile:array<string,mixed>,configuration:Mail}
     */
    public function snapshot(): array
    {
        $state = $this->read();
        $mail = $this->effective($state);
        return ['configuration' => $mail, 'profile' => [
            'id' => $state['id'] ?? 'default', 'name' => $mail->fromName(),
            'from' => $mail->fromAddress(), 'reply' => $state['reply'] ?? '',
            'signature' => $state['signature'] ?? '',
            'host' => $mail->smtpHost(), 'port' => $mail->smtpPort(),
            'encryption' => $mail->smtpEncryption(), 'username' => $mail->smtpUsername(),
            'local' => $mail->isLocalCaptureSmtp(),
        ]];
    }

    private function effective(#[SensitiveParameter] ?array $state): Mail
    {
        $mail = $this->base;
        if ($state !== null) {
            $smtp = $state['smtp'] ?? null;
            if ($smtp !== null) {
                if ($mail->isLocalCaptureSmtp() || !$this->key) self::unavailable();
                $this->validateSmtp($smtp);
            }
            $mail = new Mail(
                $mail->publicOrigin(), $smtp['host'] ?? $mail->smtpHost(),
                $smtp['port'] ?? $mail->smtpPort(), $smtp['encryption'] ?? $mail->smtpEncryption(),
                OpaqueSecret::fromString($smtp['username'] ?? $mail->smtpUsername()),
                OpaqueSecret::fromString($smtp['password'] ?? $mail->smtpPassword()),
                $state['from'], $state['name'], $mail->transport(), $mail->usesSmtpAuthentication(),
                $mail->source(), $mail->requiredEnvironmentNames()
            );
        }
        return $mail;
    }

    public function save(#[SensitiveParameter] array $input): void
    {
        $this->change($input['id'] ?? null, $input);
    }

    public function reset(string $id): void
    {
        $this->change($id, null);
    }

    private function change(mixed $id, #[SensitiveParameter] ?array $input): void
    {
        $lockPath = $this->path . '.lock';
        $lock = is_link($lockPath) ? false : @fopen($lockPath, 'cb');
        if (!$lock) self::unavailable();
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new DomainException(WebAdminUi::text(
                    'Ya se está comprobando el remitente. Vuelve a intentarlo en unos segundos.',
                    'Bidaltzailea egiaztatzen ari da. Saiatu berriro segundo batzuk barru.'
                ));
            }
            $old = $this->read();
            if ($id !== ($old['id'] ?? 'default')) {
                throw new DomainException(WebAdminUi::text(
                    'El remitente ha cambiado. Recarga la página y revisa los datos.',
                    'Bidaltzailea aldatu da. Kargatu berriro orria eta berrikusi datuak.'
                ));
            }
            if ($input === null) {
                if ($old !== null && !@unlink($this->path)) self::unavailable();
                return;
            }
            $state = [
                'id' => bin2hex(random_bytes(16)),
                'name' => self::field($input['name'] ?? null, 120),
                'from' => self::address($input['from'] ?? null),
                'reply' => ($input['reply'] ?? '') === '' ? '' : self::address($input['reply']),
                'signature' => self::signature(array_key_exists('signature', $input)
                    ? $input['signature'] : ($old['signature'] ?? '')),
            ];
            $smtp = $this->smtp($input, $old['smtp'] ?? null);
            if ($smtp !== null) {
                $state['smtp'] = $smtp;
                // Every explicit replacement must pass the same check, even if it matches the previous secret.
                if (($input['password'] ?? '') !== '') $this->confirm($this->effective($state));
            }
            $this->write($state);
        } finally {
            fclose($lock);
        }
    }

    /** A blank password cannot forward a previous credential to another endpoint. */
    private function smtp(#[SensitiveParameter] array $input, #[SensitiveParameter] ?array $previous): ?array
    {
        if ($this->base->isLocalCaptureSmtp()) {
            foreach (['host', 'port', 'encryption', 'username', 'password'] as $name) {
                if (($input[$name] ?? '') !== '') self::invalid();
            }
            return null;
        }
        $port = $input['port'] ?? null;
        if (!in_array($port, [465, 587, '465', '587'], true)) self::invalid();
        $smtp = [
            'host' => strtolower(self::field($input['host'] ?? null, 253)),
            'port' => (int) $port,
            'encryption' => self::field($input['encryption'] ?? null, 8),
            'username' => self::field($input['username'] ?? null, 254),
        ];
        $this->validateSmtp($smtp);
        $password = $input['password'] ?? '';
        $active = $previous ?? [
            'host' => strtolower($this->base->smtpHost()), 'port' => $this->base->smtpPort(),
            'encryption' => $this->base->smtpEncryption(), 'username' => $this->base->smtpUsername(),
        ];
        unset($active['password']);
        if ($active === $smtp && $password === '') return $previous;
        if ($password === '') {
            throw new DomainException(WebAdminUi::text(
                'Escribe la contraseña al cambiar de servidor o cuenta SMTP.',
                'SMTP zerbitzaria edo kontua aldatzean, idatzi pasahitza.'
            ));
        }
        if (!$this->key) {
            throw new DomainException(WebAdminUi::text(
                'No hay una clave válida para proteger esta cuenta. Consulta con mantenimiento.',
                'Ez dago kontu hau babesteko baliozko gakorik. Jarri harremanetan mantentze-taldearekin.'
            ));
        }
        $smtp['password'] = self::field($password, 4096, false);
        return $smtp;
    }

    /** Called under the sender lock. Count every attempt before the network call, even on timeout. */
    private function confirm(Mail $mail): void
    {
        $path = $this->path . '.attempts';
        if (is_link($path)) self::unavailable();
        $raw = file_exists($path) ? @file_get_contents($path, false, null, 0, 256) : '[]';
        $attempts = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($attempts) || !array_is_list($attempts) || count($attempts) > 5
            || array_filter($attempts, 'is_int') !== $attempts) self::unavailable();
        $now = time();
        $attempts = array_values(array_filter($attempts, static fn(int $at): bool => $at > $now - 600));
        if (count($attempts) >= 5) {
            throw new DomainException(WebAdminUi::text(
                'Ya se han hecho cinco comprobaciones en diez minutos. Espera antes de volver a probar.',
                'Hamar minutuan bost egiaztapen egin dira. Itxaron berriro saiatu aurretik.'
            ));
        }
        $attempts[] = $now;
        $this->replace($path, json_encode($attempts, JSON_THROW_ON_ERROR));
        try {
            $ok = $this->probe ? ($this->probe)($mail) : self::authenticate($mail);
            if ($ok === true) return;
        } catch (Throwable) {
            // Never disclose the exception, SMTP replies, account or credential.
        }
        throw new DomainException(WebAdminUi::text(
            'El servidor no ha confirmado el acceso seguro. Revisa la conexión y las credenciales SMTP.',
            'Zerbitzariak ez du sarbide segurua baieztatu. Berrikusi konexioa eta SMTPko datuak.'
        ));
    }

    /** Pin a public address while retaining the certificate name. AUTH and QUIT only, never MAIL FROM. */
    private static function authenticate(Mail $mail): bool
    {
        $host = $mail->smtpHost();
        if (!$mail->isProductionSmtp() || !preg_match('/\.[a-z]{2,63}\z/', $host)
            || preg_match('/\.(?:localhost|local|internal|test|invalid|example|home|lan|arpa|onion)\z/', $host)) return false;
        $addresses = @gethostbynamel($host . '.');
        if (!$addresses) return false;
        $flags = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        foreach ($addresses as $address) {
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | $flags) || (int) $address >= 224) return false;
        }
        $smtp = new PHPMailer(true);
        $smtp->isSMTP();
        $smtp->SMTPDebug = 0;
        $smtp->Helo = (string) parse_url($mail->publicOrigin(), PHP_URL_HOST);
        $smtp->Timeout = $smtp->getSMTPInstance()->Timelimit = 8;
        $smtp->SMTPAuth = true;
        $smtp->SMTPAutoTLS = false;
        $smtp->SMTPSecure = $mail->smtpEncryption() === 'smtps' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $smtp->Host = $addresses[0];
        $smtp->Port = $mail->smtpPort();
        $smtp->SMTPOptions = ['ssl' => [
            'peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true,
            'allow_self_signed' => false, 'SNI_enabled' => true,
        ]];
        $smtp->Username = $mail->smtpUsername();
        $smtp->Password = $mail->smtpPassword();
        try {
            return @$smtp->smtpConnect();
        } finally {
            $smtp->Password = '';
            @$smtp->smtpClose();
        }
    }

    private function validateSmtp(#[SensitiveParameter] array $smtp): void
    {
        if (!in_array($smtp['host'], $this->hosts, true)
            || !filter_var($smtp['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || !in_array([$smtp['port'], $smtp['encryption']], [[465, 'smtps'], [587, 'starttls']], true)) {
            throw new DomainException(WebAdminUi::text(
                'Usa un servidor autorizado y el puerto 465 con SMTPS o 587 con STARTTLS.',
                'Erabili baimendutako zerbitzari bat eta 465 ataka SMTPSrekin edo 587 STARTTLSrekin.'
            ));
        }
    }

    private static function field(#[SensitiveParameter] mixed $value, int $size, bool $trim = true): string
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > $size
            || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $value) !== 0) self::invalid();
        return $trim ? trim($value) : $value;
    }

    private static function signature(mixed $value): string
    {
        if (is_string($value) && strlen($value) <= 4000) {
            $value = str_replace(["\r\n", "\r"], "\n", $value);
            if (preg_match('/\A.{0,1000}\z/us', $value) === 1
                && preg_match('/\p{Cc}/u', str_replace("\n", '', $value)) === 0) return $value;
        }
        throw new DomainException(WebAdminUi::text(
            'Usa hasta 1000 caracteres de texto y saltos de línea en la firma.',
            'Sinaduran, erabili gehienez 1000 karaktere, lerro-jauziak barne.'
        ));
    }

    private static function address(mixed $value): string
    {
        try {
            return EmailAddress::fromString(self::field($value, EmailAddress::MAX_BYTES))->value();
        } catch (InvalidEmailAddress) {
            self::invalid();
        }
    }

    private function context(): string
    {
        return 'liquidstack/communications/sender/v1|' . $this->base->publicOrigin() . '|' . $this->base->transport();
    }

    /** A project SMTP rotation must not silently revive a previously authorized account. */
    private function smtpContext(): string
    {
        $mail = $this->base;
        return $this->context() . "\0" . hash('sha256', implode("\0", [
            strtolower($mail->smtpHost()), $mail->smtpPort(), $mail->smtpEncryption(),
            $mail->smtpUsername(), $mail->smtpPassword(),
        ]));
    }

    /** Identity-only profiles use the WebAdmin key. Standalone capture labs may lack WebAdmin. */
    private function integrityKey(bool $create): string
    {
        if ($this->identityKey) return $this->identityKey->reveal();
        $path = $this->path . '.integrity';
        if (is_link($path)) self::unavailable();
        if ($create && !file_exists($path)) $this->replace($path, random_bytes(32));
        $key = is_file($path) ? @file_get_contents($path, false, null, 0, 33) : false;
        if (!is_string($key) || strlen($key) !== 32) self::unavailable();
        return $key;
    }

    private function write(#[SensitiveParameter] array $state): void
    {
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (isset($state['smtp'])) {
            if (!$this->key || !function_exists('openssl_encrypt')) self::unavailable();
            $nonce = random_bytes(12);
            $cipher = openssl_encrypt($json, 'aes-256-gcm', $this->key->reveal(), OPENSSL_RAW_DATA,
                $nonce, $tag, $this->context());
            if (!is_string($cipher) || strlen($tag) !== 16) self::unavailable();
            $raw = 'C' . $nonce . $tag . $cipher;
        } else {
            $raw = 'I' . hash_hmac('sha256', $this->context() . $json, $this->integrityKey(true), true) . $json;
        }
        $this->replace($this->path, $raw);
    }

    private function read(): ?array
    {
        clearstatcache(true, $this->path);
        if (is_link($this->path)) self::unavailable();
        if (!file_exists($this->path)) return null;
        $raw = is_file($this->path) ? @file_get_contents($this->path, false, null, 0, self::LIMIT + 1) : false;
        if (!is_string($raw) || strlen($raw) < 34 || strlen($raw) > self::LIMIT) self::unavailable();
        if ($raw[0] === 'C' || $raw[0] === 'S') {
            // Existing S records used the explicit key directly. Upgrade on the next verified write.
            $key = $raw[0] === 'S' ? $this->legacyKey : $this->key;
            if (!$key || !function_exists('openssl_decrypt')) self::unavailable();
            $json = openssl_decrypt(substr($raw, 29), 'aes-256-gcm', $key->reveal(), OPENSSL_RAW_DATA,
                substr($raw, 1, 12), substr($raw, 13, 16), $this->context());
        } elseif ($raw[0] === 'I') {
            $json = substr($raw, 33);
            $mac = hash_hmac('sha256', $this->context() . $json, $this->integrityKey(false), true);
            if (!hash_equals($mac, substr($raw, 1, 32))) self::unavailable();
        } else {
            self::unavailable();
        }
        $state = is_string($json) ? json_decode($json, true, 4) : null;
        if (!is_array($state) || !isset($state['id'], $state['name'], $state['from'], $state['reply'])
            || isset($state['smtp']) !== ($raw[0] !== 'I')) self::unavailable();
        return $state;
    }

    private function replace(string $path, #[SensitiveParameter] string $raw): void
    {
        $tmp = $path . '.' . bin2hex(random_bytes(12)) . '.tmp';
        $file = @fopen($tmp, 'xb');
        if (!$file) self::unavailable();
        try {
            try {
                if (!@chmod($tmp, 0600) || @fwrite($file, $raw) !== strlen($raw) || !@fflush($file)) self::unavailable();
            } finally {
                fclose($file);
            }
            if (!@rename($tmp, $path)) self::unavailable();
        } finally {
            if (is_file($tmp)) @unlink($tmp);
        }
    }

    private static function invalid(): never
    {
        throw new DomainException(WebAdminUi::text(
            'Revisa el nombre, las direcciones de correo y los datos del remitente.',
            'Berrikusi izena, helbide elektronikoak eta bidaltzailearen datuak.'
        ));
    }

    private static function unavailable(): never
    {
        throw new DomainException(WebAdminUi::text(
            'No se puede verificar la configuración del remitente. Consulta con mantenimiento.',
            'Ezin da bidaltzailearen konfigurazioa egiaztatu. Jarri harremanetan mantentze-taldearekin.'
        ));
    }

    public function __debugInfo(): array
    {
        return ['sender' => '[redacted]'];
    }

    public function __serialize(): array
    {
        throw new LogicException('A communications sender cannot be serialized.');
    }
}
