<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\Sermon\SermonExtractionPlanResolver;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\RuledEndingsTestCase;

/**
 * J1 (audio-only plan §14.5b, cause C1): a spoken end beside a song is placed by sound, not by the
 * next cue's start. Each case is an end the operator heard cut into a word at a join (11-21), on
 * the captured run that made it.
 */
class JoinEndPlacementTest extends RuledEndingsTestCase
{
    /**
     * 3c21ce64 (run 1023): the cue starts "Let's" at 2279.00, but "word." is decoded to 2279.96 and the
     * next word begins there. The cut was at 2279.00, before "word."
     */
    #[Test]
    public function an_end_never_falls_before_the_kept_words_decoded_end_because_the_next_cue_starts_early(): void
    {
        [$end] = $this->endNear('run-1023-2026-10-23', 2279.0);

        $this->assertGreaterThanOrEqual(2279.96 - 0.001, $end['time'], json_encode($end, JSON_THROW_ON_ERROR));
        $this->assertLessThanOrEqual(2280.0, $end['time']);
    }

    /**
     * 249ce9a3 (run 1239): "Dave." is decoded 2170.63–2171.06 but the next cue "Dave" starts at 2170.76. The cut
     * at 2170.76 sliced it; it now falls after the word, in the quiet before the next sound (2171.6).
     */
    #[Test]
    public function an_end_inside_the_last_kept_word_moves_out_into_the_quiet_after_it(): void
    {
        [$end] = $this->endNear('run-1239-2026-10-28', 2170.76);

        $this->assertGreaterThanOrEqual(2171.06 - 0.001, $end['time'], json_encode($end, JSON_THROW_ON_ERROR));
        $this->assertLessThan(2171.6, $end['time'], json_encode($end, JSON_THROW_ON_ERROR));
    }

    /**
     * b801cb72 (run 1277): "you." ends 1763.36 and "Let's" begins about 1763.4, but the tail branch ran the
     * end on to 1763.66, 0.26 s into "Let's".
     */
    #[Test]
    public function an_end_never_runs_on_into_the_next_lines_first_word(): void
    {
        [$end] = $this->endNear('run-1277-2026-10-23', 1755.28);

        $this->assertGreaterThanOrEqual(1763.36 - 0.001, $end['time'], json_encode($end, JSON_THROW_ON_ERROR));
        $this->assertLessThanOrEqual(1763.46, $end['time']);
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function endNear(string $capture, float $original): array
    {
        $fixture = json_decode((string) gzdecode((string) file_get_contents(base_path("tests/Fixtures/RuledEndings/{$capture}.json.gz"))), true, flags: JSON_THROW_ON_ERROR);
        $plan = app(SermonExtractionPlanResolver::class)->resolve($this->rebuild($fixture));
        $ends = array_values(array_filter($plan['metadata']['cue_edge_widening'], static fn (array $entry): bool => $entry['edge'] === 'end' && abs($entry['original_time'] - $original) < 9));
        $this->assertNotSame([], $ends);

        return [$ends[0], $plan];
    }
}
