<?php

declare(strict_types=1);

namespace App\Core\Commerce;

/** Derive link targets without changing the original, free-form contact number. */
final class CommerceInquiryPhone
{
    /** @return array{tel:?string,whatsapp:?string} */
    public static function links(?string $phone, ?string $region = null): array
    {
        $none = ['tel' => null, 'whatsapp' => null];
        if ($phone === null || strlen($phone) > 64) {
            return $none;
        }
        // Only accept familiar digit groups. Never remove arbitrary characters
        // from extensions, multiple numbers, links, or dial commands.
        $phone = trim(str_replace(["\u{00a0}", "\u{202f}"], ' ', $phone), ' ');
        if (preg_match('/\A(?:\+?[0-9]+|\(\+?[0-9]+\))(?:[ .-]+(?:[0-9]+|\([0-9]+\)))*\z/', $phone) !== 1) {
            return $none;
        }
        $number = str_replace([' ', '.', '-', '(', ')'], '', $phone);
        if (str_starts_with($number, '+')) {
            $digits = substr($number, 1);
        } elseif (str_starts_with($number, '00')) {
            $digits = substr($number, 2);
        } elseif ($region === 'ES') {
            $digits = '34' . $number;
        } else {
            return $none;
        }

        if (str_starts_with($digits, '34')) {
            if (preg_match('/\A34[6789][0-9]{8}\z/', $digits) !== 1) {
                return $none;
            }
        } elseif (preg_match('/\A[1-9][0-9]{7,14}\z/', $digits) !== 1) {
            return $none;
        }

        return [
            'tel' => '+' . $digits,
            'whatsapp' => preg_match('/\A34(?:6[0-9]|7[1-4])[0-9]{7}\z/', $digits) === 1 ? $digits : null,
        ];
    }
}
