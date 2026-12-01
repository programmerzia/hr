<?php

namespace App\Support;

/**
 * One-time passwords for new accounts and HR resets, e.g. "hX7k-Pq3m-Zt9w". There are 12 random characters (about 68 bits),
 * drawn from an alphabet without look-alikes (0/O, 1/l/I) so they can be read out or typed from a screenshot. Each one
 * has a capital, a small letter and a digit. The owner must change it at first sign-in (must_change_password).
 */
final class TempPassword
{
    private const UPPER = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const LOWER = 'abcdefghijkmnopqrstuvwxyz';

    private const DIGITS = '23456789';

    public static function make(): string
    {
        $all = self::UPPER.self::LOWER.self::DIGITS;
        // One from each class, the rest from the whole alphabet, then shuffled with a CSPRNG (str_shuffle is not one).
        $chars = [self::pick(self::UPPER), self::pick(self::LOWER), self::pick(self::DIGITS)];
        while (count($chars) < 12) {
            $chars[] = self::pick($all);
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('-', str_split(implode('', $chars), 4));
    }

    private static function pick(string $set): string
    {
        return $set[random_int(0, strlen($set) - 1)];
    }
}
