<?php

declare(strict_types=1);

namespace App\Core\Commerce;

/** Free text only. Neither the addressee nor a transport is part of the editor input. */
final class CommerceInquiryReply
{
    public readonly string $subject;
    public readonly string $message;

    public function __construct(
        #[\SensitiveParameter] string $subject,
        #[\SensitiveParameter] string $message
    ) {
        $message = str_replace(["\r\n", "\r"], "\n", $message);
        if (preg_match('/[\x00-\x1f\x7f]/', $subject)
            || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $message)
        ) {
            throw new CommerceValidationException('Invalid reply text.');
        }
        $this->subject = CommerceInput::text($subject, 255);
        $this->message = CommerceInput::text($message, 40000);
        if (mb_strlen($this->subject, 'UTF-8') > 180 || mb_strlen($this->message, 'UTF-8') > 10000) {
            throw new CommerceValidationException('Reply text too long.');
        }
    }

    public function payload(string $locale): string
    {
        return json_encode([
            'locale' => self::locale($locale),
            'subject' => $this->subject,
            'message' => $this->message,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Runtime languages can be lowercase while catalog rows use e.g. eu-ES. */
    public static function locale(string $locale): string
    {
        $parts = explode('-', $locale);
        foreach ($parts as $index => $part) {
            if ($index !== 0) {
                $parts[$index] = strlen($part) === 4 ? ucfirst(strtolower($part)) : strtoupper($part);
            }
        }

        return CommerceInput::locale(implode('-', $parts));
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['subject' => '[redacted]', 'message' => '[redacted]'];
    }
}
