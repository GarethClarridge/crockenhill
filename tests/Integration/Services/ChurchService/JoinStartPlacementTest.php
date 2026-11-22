<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\Media\Audio\EdgeWindowWords;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Sermon\SermonExtractionPlanResolver;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RuledEndingsTestCase;

/**
 * J2 (audio-only plan §14.5b, causes C2 and C3): a spoken start begins at the first word of a sentence,
 * found from the words. Each case is a start the operator heard cut into speech at a join (11-21), on the
 * captured run that made it, with the lead-in decode the edge step now banks
 * ({@see OutputEdgeWordTimings::leadInWindow()}) captured from the staging media with the pipeline's own
 * edge-window request (host whisper.cpp, large-v3-turbo).
 */
class JoinStartPlacementTest extends RuledEndingsTestCase
{
    /** cada0690 (run 1245): the cue opens mid-sentence, so the start sat inside "particular text," at 2360.96. */
    #[Test]
    public function a_start_inside_a_sentence_moves_back_to_the_sentence_after_the_last_stop(): void
    {
        $start = $this->sermonStart('cada0690');

        $this->assertGreaterThanOrEqual(2356.5, $start['time'], json_encode($start, JSON_THROW_ON_ERROR));
        $this->assertLessThan(2357.1, $start['time'], 'before "It\'s customary", not on its onset');
        $this->assertSame(CueSafeExtractionPlan::SPOKEN_START_SENTENCE, $start['reason']);
        $this->assertSame('sentence_stop', $start['sentence_start']);
    }

    /**
     * af851a4b (run 1247): a start in a transcript gap, mid-sentence ("promised | and how God promised"). The sentence
     * begins 4.7 s earlier, over the end of the song before it, whose sound the start is held to
     * ({@see CueSafeExtractionPlan} after-song rule), so it is not carried back there: it asks.
     */
    #[Test]
    public function a_start_in_a_sentence_that_began_over_the_song_before_it_is_asked_about(): void
    {
        $plan = $this->planWithLeadIn('af851a4b');
        $entries = $this->startEntries($plan);

        $this->assertSame([CueSafeExtractionPlan::SPOKEN_START_UNRESOLVED], array_values(array_unique(array_column($entries, 'reason'))), json_encode($entries, JSON_THROW_ON_ERROR));
        $this->assertGreaterThanOrEqual(1995.7, $plan['segments'][1]['start_time']);
    }

    /** 4a35cf41 (run 1016): the start fell inside "was right." after "Maybe Tyndale". */
    #[Test]
    public function a_start_never_cuts_the_end_of_a_sentence_off_its_beginning(): void
    {
        $start = $this->sermonStart('4a35cf41');

        $this->assertGreaterThanOrEqual(2512.56, $start['time'], json_encode($start, JSON_THROW_ON_ERROR));
        $this->assertLessThanOrEqual(2521.9, $start['time'], 'before "Maybe", the sentence'."'".'s first word');
    }

    /** 69a30297 (run 1106): "recently, | but if you go for a job interview". */
    #[Test]
    public function a_start_at_a_comma_is_not_a_sentence_start(): void
    {
        $start = $this->sermonStart('69a30297');

        $this->assertLessThan(2288.0, $start['time'], json_encode($start, JSON_THROW_ON_ERROR));
        $this->assertGreaterThanOrEqual(2281.0, $start['time']);
    }

    /**
     * 928c74c8 (run 1293): the pause rule had carried the start 20.7 s on, to "every", in the decode's last
     * word. The sentence "I think we would all agree" begins 5.7 s before it, after the hymn's last word.
     */
    #[Test]
    public function a_start_carried_into_a_sentence_from_the_end_of_the_decode_returns_to_that_sentences_first_word(): void
    {
        $start = $this->sermonStart('928c74c8');

        $this->assertEqualsWithDelta(1515.18, $start['time'], 0.5, json_encode($start, JSON_THROW_ON_ERROR));
    }

    /**
     * 68c88f92 (run 948): the decode smears "Do" over 17 s, so no sentence start can be read from it. The start
     * stays where it was, and the plan asks where to start (the smear itself is J3's).
     */
    #[Test]
    public function a_start_with_no_sentence_start_to_move_to_is_asked_about(): void
    {
        $plan = $this->planWithLeadIn('68c88f92');
        $entries = $this->startEntries($plan);

        $this->assertSame([CueSafeExtractionPlan::SPOKEN_START_UNRESOLVED], array_values(array_unique(array_column($entries, 'reason'))), json_encode($entries, JSON_THROW_ON_ERROR));
        $this->assertSame(2190.63, $plan['segments'][1]['start_time']);
        $this->assertContains(['span_index' => 1, 'edge' => 'start', 'original_time' => 2190.63], CueSafeExtractionPlan::unresolvedEdges($plan['metadata']['cue_edge_widening']));
    }

    /** A start the lead-in decode puts at a sentence's first word is left where the earlier rules placed it. */
    #[Test]
    public function a_start_after_a_stop_is_kept(): void
    {
        $words = [['start' => 10.0, 'end' => 10.4, 'word' => 'Amen.'], ['start' => 11.0, 'end' => 11.3, 'word' => 'Now'], ['start' => 11.3, 'end' => 11.6, 'word' => 'then']];

        $result = CueSafeExtractionPlan::sentenceStartFor($words, 10.7, 0.0);

        $this->assertSame('kept', $result['kind']);
        $this->assertSame(10.7, $result['time']);
    }

    /** A pause alone does not make a start a sentence start ("was | right."): only a stop does. */
    #[Test]
    public function a_pause_inside_a_sentence_is_not_a_start_where_a_stop_is_in_reach(): void
    {
        $words = [['start' => 1.0, 'end' => 1.3, 'word' => 'Maybe'], ['start' => 1.3, 'end' => 1.6, 'word' => 'it'], ['start' => 1.6, 'end' => 1.9, 'word' => 'was'],
            ['start' => 3.0, 'end' => 3.3, 'word' => 'right.'], ['start' => 4.0, 'end' => 4.3, 'word' => 'Next']];
        $before = [['start' => 0.0, 'end' => 0.4, 'word' => 'Earlier.'], ...$words];

        $result = CueSafeExtractionPlan::sentenceStartFor($before, 3.0, 0.0);

        $this->assertSame('moved', $result['kind']);
        $this->assertSame('sentence_stop', $result['rule']);
        $this->assertLessThan(1.0, $result['time']);
    }

    /** The search never goes before the floor, the previous part's end. */
    #[Test]
    public function a_start_is_never_moved_before_the_previous_parts_end(): void
    {
        $words = [['start' => 1.0, 'end' => 1.3, 'word' => 'Earlier.'], ['start' => 2.0, 'end' => 2.3, 'word' => 'and'], ['start' => 2.3, 'end' => 2.6, 'word' => 'so']];

        $result = CueSafeExtractionPlan::sentenceStartFor($words, 2.3, 1.9);

        $this->assertSame('moved', $result['kind']);
        $this->assertGreaterThanOrEqual(1.9, $result['time']);
        $this->assertLessThanOrEqual(2.0, $result['time']);
    }

    /** @return array<string, mixed> */
    private function sermonStart(string $case): array
    {
        $entries = $this->startEntries($this->planWithLeadIn($case));
        $this->assertNotSame([], $entries, $case.': no start entry');

        return $entries[array_key_last($entries)];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<array<string, mixed>>
     */
    private function startEntries(array $plan): array
    {
        return array_values(array_filter($plan['metadata']['cue_edge_widening'],
            static fn (array $entry): bool => $entry['edge'] === 'start' && in_array($entry['reason'] ?? null, [CueSafeExtractionPlan::SPOKEN_START_SENTENCE, CueSafeExtractionPlan::SPOKEN_START_UNRESOLVED], true)));
    }

    /** @return array<string, mixed> */
    private function planWithLeadIn(string $case): array
    {
        $captured = json_decode((string) file_get_contents(base_path('tests/Fixtures/JoinStarts/lead-ins.json')), true, flags: JSON_THROW_ON_ERROR)[$case];
        $fixture = json_decode((string) gzdecode((string) file_get_contents(base_path("tests/Fixtures/RuledEndings/{$captured['run']}.json.gz"))), true, flags: JSON_THROW_ON_ERROR);
        $log = $this->rebuild($fixture);
        $evidence = app(OutputEdgeWordTimings::class);
        $window = $evidence->leadInWindow($evidence->cues($log), $captured['section_start'], $log->duration);
        $words = array_map(static fn (array $word): array => [...$word, 'start' => $word['start'] + $captured['clip_start'], 'end' => $word['end'] + $captured['clip_start']],
            EdgeWindowWords::refitted($captured['words']));
        $identity = $evidence->identity($log, $window);
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity),
            ['identity' => $identity, 'words' => $words, 'compute_seconds' => 0.0, 'recorded_at' => now()->toIso8601String()], ['model' => $identity['model']]);

        return app(SermonExtractionPlanResolver::class)->resolve($log->fresh());
    }
}
