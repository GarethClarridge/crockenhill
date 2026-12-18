<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Loudness envelopes (one byte per 100 ms) that behave like speech: bursts of different strength
 * with pauses between them, from a seed so a test can make the same recording twice.
 */
final class SyntheticLoudness
{
    /**
     * @return string one byte per 100 ms
     */
    public static function recording(int $seed, int $seconds): string
    {
        mt_srand($seed);
        $bytes = '';
        $level = 120;

        while (strlen($bytes) < $seconds * 10) {
            $length = mt_rand(3, 25);
            $target = mt_rand(0, 4) === 0 ? mt_rand(20, 60) : mt_rand(110, 230);

            for ($i = 0; $i < $length && strlen($bytes) < $seconds * 10; $i++) {
                $level = (int) round($level * 0.6 + $target * 0.4 + mt_rand(-12, 12));
                $bytes .= chr(max(0, min(252, $level)));
            }
        }

        return $bytes;
    }

    /**
     * The same recording starting $seconds later: the lead is other sound, as a copy with another
     * introduction has.
     */
    public static function startingLater(string $envelope, int $seconds, int $leadSeed): string
    {
        return self::recording($leadSeed, $seconds).$envelope;
    }

    /**
     * Each byte nudged a little, as a second encode of the same recording would.
     */
    public static function reencoded(string $envelope, int $seed): string
    {
        mt_srand($seed);
        $out = '';

        foreach (str_split($envelope) as $byte) {
            $out .= chr(max(0, min(252, ord($byte) + mt_rand(-4, 4))));
        }

        return $out;
    }
}
