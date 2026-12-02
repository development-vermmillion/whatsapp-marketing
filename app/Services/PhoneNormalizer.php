<?php

namespace App\Services;

use App\Models\Setting;

class PhoneNormalizer
{
    /** Returns digits-only international number (no +) or null when it cannot be a valid number. */
    public static function normalize(?string $raw, ?string $countryCode = null): ?string
    {
        $cc = preg_replace('/\D+/', '', (string) ($countryCode ?: Setting::get('default_country_code')));
        $d = preg_replace('/\D+/', '', (string) $raw);

        if ($d === '') {
            return null;
        }

        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        } elseif ($cc !== '' && strlen($d) === 11 && $d[0] === '0') {
            $d = $cc.substr($d, 1);
        } elseif ($cc !== '' && strlen($d) <= 10) {
            $d = $cc.ltrim($d, '0');
        }

        return (strlen($d) >= 8 && strlen($d) <= 15) ? $d : null;
    }
}
