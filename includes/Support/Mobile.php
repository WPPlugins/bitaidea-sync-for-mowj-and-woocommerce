<?php

declare(strict_types=1);

namespace MowjWoo\Support;

/**
 * Normalises the mobile numbers shop owners type into the connect form.
 *
 * Mowj expects digits only and adds the leading zero itself, so anything that
 * already carries a country code has to be reduced to the local form first.
 */
final class Mobile
{
    private const DIGIT_MAP = [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ];

    /**
     * @return string Digits only, or an empty string when the input is not a usable number.
     */
    public static function normalize(string $input): string
    {
        $digits = preg_replace('/\D+/', '', strtr(trim($input), self::DIGIT_MAP)) ?? '';

        if (str_starts_with($digits, '0098')) {
            $digits = '0' . substr($digits, 4);
        } elseif (str_starts_with($digits, '98') && strlen($digits) === 12) {
            $digits = '0' . substr($digits, 2);
        } elseif (strlen($digits) === 10 && str_starts_with($digits, '9')) {
            $digits = '0' . $digits;
        }

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? $digits : '';
    }
}
