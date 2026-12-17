<?php

namespace App\Support\Assessment;

/**
 * The short code written on a student's card: 8 characters from an alphabet without the ones
 * that look alike on paper (0/O, 1/I/L), shown as XXXX-XXXX and typed however the student
 * likes (lower case, spaces, hyphen or not).
 */
final class SelfAssessmentAccessCode
{
    public const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public const LENGTH = 8;

    public static function generate(): string
    {
        $code = '';
        $max = strlen(self::ALPHABET) - 1;

        for ($position = 0; $position < self::LENGTH; $position++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        return $code;
    }

    /** What was typed, as the stored code — or null when it cannot be one. */
    public static function normalise(string $typed): ?string
    {
        $code = strtoupper((string) preg_replace('/[\s\-]+/u', '', $typed));

        return strlen($code) === self::LENGTH && strspn($code, self::ALPHABET) === self::LENGTH ? $code : null;
    }

    public static function format(string $code): string
    {
        return substr($code, 0, 4).'-'.substr($code, 4);
    }

    /** What is stored to find a code again: keyed, so the table alone cannot be searched. */
    public static function hash(string $code): string
    {
        return hash_hmac('sha256', 'self-assessment-access|'.$code, (string) config('app.key'));
    }
}
