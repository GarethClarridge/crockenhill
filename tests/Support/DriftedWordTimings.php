<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdgeDecodeWindow;
use App\Services\ChurchService\OutputEdgeWordTimings;
use InvalidArgumentException;

/**
 * The saved word timings, each decode moved by a small amount, so that a capture shows which cuts depend on a decode
 * timing its words exactly (#1546). The sound levels and the classifier's windows stay where they are.
 *
 * `early` and `late` move every decode the same way. `mixed` moves about half each way, always the same ones, as two
 * decodes of the same words disagree. A decode never times a word outside the audio it was given, so neither does this:
 * a last word moved past the end of its clip was left out as no decode's word is, and took its whole sentence with it.
 */
final class DriftedWordTimings extends OutputEdgeWordTimings
{
    public function __construct(OutputEdgeDecodeWindow $decodeWindows, private readonly string $direction, private readonly float $seconds)
    {
        if (! in_array($direction, ['early', 'late', 'mixed'], true) || $seconds <= 0) {
            throw new InvalidArgumentException('Drift is early, late or mixed, by a number of seconds above 0');
        }
        parent::__construct($decodeWindows);
    }

    public function read(MediaProcessingLog $log, array $window): array
    {
        $payload = parent::read($log, $window);
        $by = $this->direction === 'early' || ($this->direction === 'mixed' && crc32($log->processing_id.'|'.$window['start'].'|'.$window['end']) % 2 === 0)
            ? -$this->seconds : $this->seconds;

        foreach (['words', 'tokens', 'spoken_words'] as $list) {
            $payload[$list] = array_map(static function (array $word) use ($by, $window): array {
                foreach (array_intersect(['start', 'end', 'aligned_end'], array_keys($word)) as $time) {
                    $word[$time] = max(min((float) $window['start'], $word[$time]), min(max((float) $window['end'], $word[$time]), $word[$time] + $by));
                }

                return $word;
            }, $payload[$list] ?? []);
        }

        return $payload;
    }
}
