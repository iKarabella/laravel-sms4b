<?php

declare(strict_types=1);

namespace Karabella\Sms4b;

use Karabella\Sms4b\Exceptions\Sms4bException;

final class Phone
{
    /**
     * Приводит номер к виду +7XXXXXXXXXX (для РФ) или +<digits> для остальных.
     *
     * @throws Sms4bException
     */
    public static function normalize(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '') {
            throw new Sms4bException('Пустой номер телефона');
        }

        if (strlen($digits) === 11 && $digits[0] === '8') {
            $digits = '7' . substr($digits, 1);
        } elseif (strlen($digits) === 10) {
            $digits = '7' . $digits;
        }

        return '+' . $digits;
    }

    public static function tryNormalize(string $phone): ?string
    {
        try {
            return self::normalize($phone);
        } catch (Sms4bException) {
            return null;
        }
    }

    /** Маска для логов: +79991112233 → *******2233 (без PII). */
    public static function mask(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $length = strlen($digits);

        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        return str_repeat('*', $length - 4) . substr($digits, -4);
    }
}