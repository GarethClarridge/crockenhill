<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use InvalidArgumentException;

/**
 * The span lists of a video run whose MP3 is split by J4 (audio-only plan §14.5b, J4b).
 *
 * The video keeps parts that meet whole; its MP3 may take a long no-voice gap out between them. The MP3 has been
 * split from the video's own treated sound since a second cut lost 12 historic sermons' closing words, so the pair
 * is held to one rule: the MP3's list is the video's with gaps removed between two parts that meet. Every other edge,
 * the outer two included, is identical, and a split edge stays inside its own part.
 */
final class AudioSpanPair
{
    private const float TOLERANCE = 0.001;

    /**
     * @param  list<array{start_time: float, end_time: float}>  $video
     * @param  list<array{start_time: float, end_time: float}>  $audio
     */
    public static function differs(array $video, array $audio): bool
    {
        foreach ($video as $index => $span) {
            if (abs((float) $span['start_time'] - (float) ($audio[$index]['start_time'] ?? -1.0)) > self::TOLERANCE
                || abs((float) $span['end_time'] - (float) ($audio[$index]['end_time'] ?? -1.0)) > self::TOLERANCE) {
                return true;
            }
        }

        return count($video) !== count($audio);
    }

    /**
     * @param  list<array{start_time: float, end_time: float}>  $video
     * @param  list<array{start_time: float, end_time: float}>  $audio
     * @return list<array{start_time: float, end_time: float}> The MP3's spans, when they keep to the rule
     *
     * @throws InvalidArgumentException
     */
    public static function guarded(array $video, array $audio): array
    {
        if (count($video) !== count($audio)) {
            throw new InvalidArgumentException(sprintf('The MP3 has %d spans where the video has %d: only a gap between parts that meet may differ.', count($audio), count($video)));
        }
        foreach ($video as $index => $span) {
            $meetsBefore = $index > 0 && abs((float) $video[$index - 1]['end_time'] - (float) $span['start_time']) <= self::TOLERANCE;
            $meetsAfter = $index < count($video) - 1 && abs((float) $video[$index + 1]['start_time'] - (float) $span['end_time']) <= self::TOLERANCE;
            $start = (float) $audio[$index]['start_time'];
            $end = (float) $audio[$index]['end_time'];
            if ($meetsBefore ? $start < (float) $span['start_time'] - self::TOLERANCE || $start > (float) $span['end_time'] : abs($start - (float) $span['start_time']) > self::TOLERANCE) {
                throw new InvalidArgumentException(sprintf('MP3 span %d starts at %.3f where the video starts at %.3f, and no join before it allows the difference.', $index, $start, $span['start_time']));
            }
            if ($meetsAfter ? $end > (float) $span['end_time'] + self::TOLERANCE || $end < (float) $span['start_time'] : abs($end - (float) $span['end_time']) > self::TOLERANCE) {
                throw new InvalidArgumentException(sprintf('MP3 span %d ends at %.3f where the video ends at %.3f, and no join after it allows the difference.', $index, $end, $span['end_time']));
            }
            if ($end <= $start) {
                throw new InvalidArgumentException(sprintf('MP3 span %d is empty after the split.', $index));
            }
        }

        return $audio;
    }
}
