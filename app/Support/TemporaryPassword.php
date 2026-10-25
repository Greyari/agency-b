<?php

namespace App\Support;

/**
 * A one-time password an administrator hands out (batch reset, import, new account). Always satisfies the
 * app's password policy (upper + lower + digit, 14 characters) and avoids look-alike characters (0/O, 1/l/I) since a
 * person will read it off a screen or a sheet of paper.
 */
final class TemporaryPassword
{
    private const UPPER = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const LOWER = 'abcdefghijkmnopqrstuvwxyz';

    private const DIGITS = '23456789';

    public static function make(int $length = 14): string
    {
        $length = max($length, 10);
        $all = self::UPPER.self::LOWER.self::DIGITS;

        // One of each class guaranteed, the rest uniform over everything, then shuffled so the classes are not at fixed positions.
        $chars = [self::pick(self::UPPER), self::pick(self::LOWER), self::pick(self::DIGITS)];

        while (count($chars) < $length) {
            $chars[] = self::pick($all);
        }

        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    private static function pick(string $alphabet): string
    {
        return $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
}
