<?php

namespace App\Support;

class PhoneNumber
{
    /** Last 9 digits only, so "0712345678", "+255712345678" and "+255 712 345 678" all match. */
    public static function last9(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return $digits === '' ? null : substr($digits, -9);
    }

    /** E.164 digits, no '+' (e.g. "255712345678"), for storing/matching WhatsApp wa_id-style numbers. */
    public static function e164Digits(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if ($digits === '') {
            return null;
        }
        // A local "0712345678" (10 digits, Tanzania) becomes "255712345678".
        if (strlen($digits) === 10 && $digits[0] === '0') {
            $digits = '255' . substr($digits, 1);
        } elseif (strlen($digits) === 9) {
            $digits = '255' . $digits;
        }

        return $digits;
    }
}
