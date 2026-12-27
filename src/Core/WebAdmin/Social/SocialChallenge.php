<?php

declare(strict_types=1);

namespace App\Core\WebAdmin\Social;

use App\Core\Social\Instagram\InstagramLogin;
use RuntimeException;

/**
 * WebAdmin uses private DB sessions and a Strict cookie, not PHP sessions.
 * Bind the OAuth challenge to the live session UUID on the server. No SID,
 * authorization code, CSRF token or Instagram access token is persisted here.
 */
final class SocialChallenge
{
    private readonly string $file;

    public function __construct(string $directory, string $sessionId)
    {
        $this->file = $directory . '/oauth-' . hash('sha256', $sessionId) . '.json';
    }

    public function remember(array $challenge): void
    {
        $this->access($challenge);
    }

    /** Passing consume=true atomically invalidates this state before any network call. */
    public function verify(#[\SensitiveParameter] string $state, bool $consume): array
    {
        return $this->access(null, $state, $consume);
    }

    private function access(?array $new, #[\SensitiveParameter] string $state = '', bool $consume = false): array
    {
        $handle = is_link($this->file) ? false : @fopen($this->file, $new ? 'c+b' : 'r+b');
        if (!$handle) {
            throw new RuntimeException('social.challenge');
        }
        try {
            if (!flock($handle, LOCK_EX) || !@chmod($this->file, 0600)) {
                throw new RuntimeException('social.challenge');
            }
            if ($new === null) {
                $saved = json_decode((string) fread($handle, 4096), true, 6);
                if (!is_array($saved) || !InstagramLogin::challengeMatches($saved, $state)) {
                    throw new RuntimeException('social.challenge');
                }
                if (!$consume) {
                    return $saved;
                }
            }
            $json = $new === null ? '' : json_encode($new, JSON_THROW_ON_ERROR);
            if (!rewind($handle) || !ftruncate($handle, 0) || fwrite($handle, $json) !== strlen($json) || !fflush($handle)) {
                throw new RuntimeException('social.challenge');
            }
            return $new ?? $saved;
        } finally {
            fclose($handle);
        }
    }
}
