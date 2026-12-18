<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

/**
 * How much of what was said survives a speech treatment, judged by a
 * transcriber (audio-only plan §12.3 step 3).
 *
 * For one window, the share of the untreated transcript's content words that
 * the treated transcript keeps in the same order (their longest common
 * subsequence). Function words are left out because they match whatever the
 * meaning ("to", "the", "of"); words only the treated version has are not
 * counted against it, since the untreated reference loses words of its own on
 * noisy audio. A window with too few content words says nothing and is left
 * out; the part's score is the mean of its windows, because a single window is
 * too noisy to judge on.
 *
 * Fitted 11-19 on rounds 3–4 (whisper-1): versions heard as inaudible score
 * 0.00–0.60, versions heard as fine 0.80 and above, and none falls between 0.73
 * and 0.80 (`storage/scratch/audio-only-20261118/b20/rescore_kept.py`).
 */
final class ContentWordsKept
{
    /** @var list<string> */
    private const STOP_WORDS = [
        'a', 'an', 'the', 'and', 'or', 'but', 'if', 'of', 'to', 'in', 'on', 'at', 'by', 'for', 'with', 'from', 'as',
        'into', 'onto', 'up', 'out', 'off', 'over',
        'is', 'are', 'was', 'were', 'be', 'been', 'being', 'am', 'do', 'does', 'did', 'done', 'have', 'has', 'had', 'having',
        'i', 'you', 'he', 'she', 'it', 'we', 'they', 'me', 'him', 'her', 'us', 'them', 'my', 'your', 'his', 'its', 'our',
        'their', 'mine', 'yours', 'ours', 'theirs',
        'myself', 'yourself', 'himself', 'herself', 'itself', 'ourselves', 'themselves',
        'this', 'that', 'these', 'those', 'there', 'here', 'then', 'than', 'so', 'too', 'very', 'just', 'also',
        'what', 'which', 'who', 'whom', 'whose', 'when', 'where', 'why', 'how',
        'not', 'no', 'nor', 'can', 'will', 'would', 'should', 'could', 'shall', 'may', 'might', 'must',
        's', 't', 'll', 'd', 're', 've', 'm', "don't", "it's", "i'm", "you're", "we're", "they're", "that's", "there's",
        "let's", "isn't", "wasn't",
        'oh', 'um', 'uh', 'er', 'yeah', 'ok', 'okay',
    ];

    /**
     * @return float|null null when the untreated window has fewer content words than the minimum
     */
    public static function forWindow(string $untreated, string $treated, int $minimumContentWords): ?float
    {
        $reference = self::contentWords($untreated);

        if (count($reference) < max(1, $minimumContentWords)) {
            return null;
        }

        return self::commonSubsequence($reference, self::contentWords($treated)) / count($reference);
    }

    /**
     * The mean over the windows that say something, or null when none does.
     *
     * @param  list<float|null>  $windowScores
     */
    public static function mean(array $windowScores): ?float
    {
        $scores = array_values(array_filter($windowScores, static fn (?float $score): bool => $score !== null));

        return $scores === [] ? null : array_sum($scores) / count($scores);
    }

    /**
     * @return list<string>
     */
    public static function contentWords(string $text): array
    {
        preg_match_all("/[a-z0-9']+/", str_replace("\u{2019}", "'", mb_strtolower($text)), $matches);

        return array_values(array_filter($matches[0], static fn (string $word): bool => ! in_array($word, self::STOP_WORDS, true)));
    }

    /**
     * @param  list<string>  $left
     * @param  list<string>  $right
     */
    private static function commonSubsequence(array $left, array $right): int
    {
        $previous = array_fill(0, count($right) + 1, 0);

        foreach ($left as $word) {
            $current = [0];

            foreach ($right as $index => $other) {
                $current[] = $word === $other ? $previous[$index] + 1 : max($previous[$index + 1], $current[$index]);
            }

            $previous = $current;
        }

        return $previous[count($right)];
    }
}
