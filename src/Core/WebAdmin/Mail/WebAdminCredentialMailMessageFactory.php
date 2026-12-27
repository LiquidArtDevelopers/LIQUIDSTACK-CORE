<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Mail;

use App\Core\Mail\AccountEmail;
use App\Core\WebAdmin\Outbox\WebAdminOutboxMessageFactoryInterface;
use App\Core\WebAdmin\Security\SecureTokenGenerator;
use App\Core\WebAdmin\Support\WebAdminLocale;
use SensitiveParameter;

/** Builds the two credential-bearing messages currently owned by WebAdmin. */
final class WebAdminCredentialMailMessageFactory implements
    WebAdminOutboxMessageFactoryInterface
{
    public const KIND_INVITE = 'invite';
    public const KIND_PASSWORD_RESET = 'password_reset';

    public function __construct(
        private readonly WebAdminMailConfiguration $configuration,
        private readonly string $basePath,
        private readonly SecureTokenGenerator $tokenGenerator = new SecureTokenGenerator()
    ) {
        if (!$this->validPublicOrigin($configuration)) {
            throw new WebAdminMailMessageFactoryException(
                'mail.public_origin_invalid'
            );
        }
        if (
            preg_match(
                '#\A/[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:/[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\z#',
                $basePath
            ) !== 1
        ) {
            throw new WebAdminMailMessageFactoryException(
                'mail.base_path_invalid'
            );
        }
    }

    public function create(
        string $kind,
        string $recipientEmail,
        string $locale,
        #[SensitiveParameter] string $rawToken
    ): WebAdminMailMessage {
        if (!$this->tokenGenerator->hasValidFormat($rawToken)) {
            throw new WebAdminMailMessageFactoryException(
                'mail.action_token_invalid'
            );
        }
        if (!WebAdminLocale::isCanonical($locale)) {
            throw new WebAdminMailMessageFactoryException(
                'mail.locale_invalid'
            );
        }

        $path = match ($kind) {
            self::KIND_INVITE => '/activate',
            self::KIND_PASSWORD_RESET => '/password/reset',
            default => throw new WebAdminMailMessageFactoryException(
                'mail.kind_unsupported'
            ),
        };

        return AccountEmail::webAdmin(
            $recipientEmail,
            $locale,
            $this->configuration->fromName(),
            $this->actionUrl($path, $rawToken),
            $kind === self::KIND_INVITE
        );
    }

    private function actionUrl(
        string $path,
        #[SensitiveParameter] string $rawToken
    ): string {
        return $this->configuration->publicOrigin()
            . $this->basePath
            . $path
            . '?token='
            . rawurlencode($rawToken);
    }

    private function validPublicOrigin(
        WebAdminMailConfiguration $configuration
    ): bool
    {
        $origin = $configuration->publicOrigin();
        if (
            $origin === ''
            || rtrim($origin, '/') !== $origin
            || preg_match('/[\x00-\x20\x7F]/', $origin) === 1
            || filter_var($origin, FILTER_VALIDATE_URL) === false
        ) {
            return false;
        }

        $parts = parse_url($origin);

        if (!is_array($parts) || !is_string($parts['host'] ?? null)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) $parts['host']);
        $comparisonHost = str_starts_with($host, '[')
            && str_ends_with($host, ']')
                ? substr($host, 1, -1)
                : $host;
        $loopbackHttp = $scheme === 'http'
            && in_array(
                $comparisonHost,
                ['localhost', '127.0.0.1', '::1'],
                true
            );
        $schemeAndHostAreValid = $configuration->isLocalCaptureSmtp()
            ? $loopbackHttp
                && !$configuration->usesSmtpAuthentication()
                && $configuration->smtpEncryption()
                    === WebAdminMailConfiguration::ENCRYPTION_NONE
                && in_array(
                    $configuration->smtpHost(),
                    ['127.0.0.1', '[::1]'],
                    true
                )
            : $configuration->isProductionSmtp()
                && (
                    $scheme === 'https'
                    || $configuration->source()
                        === WebAdminMailConfiguration::SOURCE_GENERAL_MAIL
                        && $loopbackHttp
                )
                && $configuration->usesSmtpAuthentication()
                && in_array($configuration->smtpEncryption(), [
                    WebAdminMailConfiguration::ENCRYPTION_STARTTLS,
                    WebAdminMailConfiguration::ENCRYPTION_SMTPS,
                ], true);

        return $schemeAndHostAreValid
            && $host !== ''
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['query'])
            && !isset($parts['fragment'])
            && in_array($parts['path'] ?? '', ['', '/'], true)
            && (!isset($parts['port'])
                || ((int) $parts['port'] >= 1
                    && (int) $parts['port'] <= 65535));
    }
}
