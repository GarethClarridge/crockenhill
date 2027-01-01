<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Data\ChurchServiceTranscript;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\DependentSongOpening;
use App\Services\ChurchService\JoinSpeechEvidence;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EvidenceNeeds;
use App\Services\ChurchService\OutputEdges\EvidenceStage;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\OutputPasses\SpokenOpening;
use App\Services\ChurchService\OutputEdges\SongEnds\SpeechAfterSong;
use App\Services\ChurchService\OutputEdges\WordEdges\WordPlacedEdge;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\PrepareOutputEdgeEvidence;
use App\Services\ChurchService\PrepareOutputEdgeWordTimings;
use App\Services\ChurchService\SongEndSpeechOnset;
use App\Services\ChurchService\SpokenEdgeSentenceCheck;
use App\Services\ChurchService\Structure\DeadFeedInsideSection;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\Structure\UntranscribedSpeechBeforeSection;
use App\Services\Media\Audio\LocalWhisperServiceTranscriptionService;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Media\Audio\ServiceAudioWindowExtractor;
use App\Services\Media\Audio\UntranscribedSpeechRecovery;
use App\Services\Processing\StorageAdapterHelper;
use App\Support\MediaProcessingVersion;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Audio\TranscriptionResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\AudioTimelineFixture;
use Tests\Support\OpeningTrace;
use Tests\TestCase;

class WordTimedOutputEdgesTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function a_missing_aligned_window_retains_the_identity_needed_to_decode_it(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->completed()->create();
        $window = ['start' => 20.0, 'end' => 24.0, 'window_rule' => 'test', 'word_timing' => 'dtw'];
        $evidence = app(OutputEdgeWordTimings::class);
        try {
            $evidence->read($run, [...$window, 'cues' => []]);
            $this->fail('No words have been recorded.');
        } catch (OutputEdgeTimingsMissing $missing) {
            $this->assertSame($window, $missing->window);
            $this->assertSame($evidence->identity($run, $window), $evidence->identity($run, $missing->window));
        }
    }

    #[Test]
    #[TestWith(['983'])]
    #[TestWith(['1206'])]
    #[TestWith(['1294'])]
    public function an_early_spoken_cue_keeps_its_audible_opening(string $run): void
    {
        $captured = json_decode((string) file_get_contents(base_path('tests/Fixtures/JoinStarts/protected-openings.json')), true, flags: JSON_THROW_ON_ERROR)[$run];
        [$start, $end, $text] = $captured['cue'];
        $cue = ['start' => (float) $start, 'end' => (float) $end, 'text' => $text];
        $original = (float) $captured['original'];
        $log = $this->log($cue);
        config(['media-processing.segmentation.adaptive_thresholds.enabled' => false, 'media-processing.segmentation.rms_threshold' => $captured['threshold']]);
        $log->forceFill(['rms_log_path' => 'service-transcripts/opening.rms.log', 'audio_timeline_path' => 'service-transcripts/opening.classes.json'])->save();
        Storage::disk('local')->put($log->rms_log_path, implode("\n", array_map(
            static fn (array $sample, int $index): string => sprintf("frame:%d pts:%d pts_time:%.6f\nlavfi.astats.Overall.RMS_level=%s", $index, $index, $sample[0], $sample[1] ?? '-inf'),
            $captured['rms'], array_keys($captured['rms'])
        ))."\n");
        Storage::disk('local')->put($log->audio_timeline_path, AudioTimelineFixture::json($captured['timeline'], 5000));
        $words = static fn (array $tokens): array => array_map(static fn (array $token): array => ['start' => (float) $token[0], 'end' => (float) $token[1], 'word' => $token[2]], $tokens);
        $this->bank($log, $cue, $words($captured['timing']));
        $evidence = app(OutputEdgeWordTimings::class);
        $identity = $evidence->identity($log, $evidence->leadInWindow([$cue], $original, 5000));
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'words' => $words($captured['lead']), 'compute_seconds' => 1.0]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => $original, 'end_time' => (float) ceil($cue['end'] + 1)]]);

        $this->assertGreaterThanOrEqual($captured['expected'][0], $plan['segments'][0]['start_time']);
        $this->assertLessThanOrEqual($captured['expected'][1], $plan['segments'][0]['start_time']);
    }

    /**
     * Operator, 2026-12-04 (Opening Repair Starts page): six readings whose recording opens mid-sentence
     * ("to Hosea and chapter 3.", "on page 567.") were heard better at their old start, the first whole
     * sentence, than at 0 s. The fragment the recording opens on is not a skipped opening.
     */
    #[Test]
    #[TestWith(['1094'])]
    #[TestWith(['1110'])]
    #[TestWith(['1147'])]
    public function a_fragment_the_recording_opens_on_is_not_recovered(string $run): void
    {
        $captured = json_decode((string) file_get_contents(base_path('tests/Fixtures/JoinStarts/recording-start-fragments.json')), true, flags: JSON_THROW_ON_ERROR)[$run];
        $cues = array_map(static fn (array $cue): array => ['start' => (float) $cue[0], 'end' => (float) $cue[1], 'text' => $cue[2]], $captured['cues']);
        $log = $this->logWithCues($cues);
        config(['media-processing.segmentation.adaptive_thresholds.enabled' => false, 'media-processing.segmentation.rms_threshold' => $captured['threshold']]);
        $log->forceFill(['rms_log_path' => 'service-transcripts/opening.rms.log', 'audio_timeline_path' => 'service-transcripts/opening.classes.json'])->save();
        Storage::disk('local')->put($log->rms_log_path, implode("\n", array_map(
            static fn (array $sample, int $index): string => sprintf("frame:%d pts:%d pts_time:%.6f\nlavfi.astats.Overall.RMS_level=%s", $index, $index, $sample[0], $sample[1] ?? '-inf'),
            $captured['rms'], array_keys($captured['rms'])
        ))."\n");
        Storage::disk('local')->put($log->audio_timeline_path, AudioTimelineFixture::json($captured['timeline'], 5000));
        $evidence = app(OutputEdgeWordTimings::class);
        foreach ($captured['windows'] as $banked) {
            $identity = $evidence->identity($log, $banked['window']);
            app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity,
                'words' => array_map(static fn (array $word): array => ['start' => (float) $word[0], 'end' => (float) $word[1], 'word' => $word[2]], $banked['words']),
                'compute_seconds' => 1.0]);
        }

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => (float) $captured['section'][0], 'end_time' => (float) $captured['section'][1]]]);

        $this->assertGreaterThanOrEqual($captured['expected'][0], $plan['segments'][0]['start_time']);
        $this->assertLessThanOrEqual($captured['expected'][1], $plan['segments'][0]['start_time']);
    }

    #[Test]
    #[DataProvider('edgeCases')]
    public function output_edges_use_the_largest_adjacent_pause(string $edge, float $original, array $cue, array $words, float $expected): void
    {
        $log = $this->log($cue);
        $this->bank($log, $cue, $words);
        $span = ['start_time' => $edge === 'start' ? $original : 10.0, 'end_time' => $edge === 'end' ? $original : 5000.0];
        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [$span]);
        $this->assertEqualsWithDelta($expected, $plan['segments'][0][$edge.'_time'], 0.001);
        $this->assertSame($original, $plan['cue_edge_widening'][0]['original_time']);
    }

    /**
     * Canary 163 (operator 11-30, "only in cut B"): the decoder wrote its "*sad music*" over the closing
     * Amen. Read as the words "sad" and "music*", it left no pause after the Amen and the end was cut
     * before it. A decoder's own sound description is not speech, so it is no edge word.
     */
    #[Test]
    public function a_decoders_sound_description_is_not_an_edge_word(): void
    {
        $cue = ['start' => 3456.83, 'end' => 3456.95, 'text' => 'Amen.'];
        $log = $this->log($cue);
        $this->bank($log, $cue, [
            ['start' => 3455.98, 'end' => 3456.04, 'word' => ' *'],
            ['start' => 3456.04, 'end' => 3456.24, 'word' => 's'],
            ['start' => 3456.24, 'end' => 3456.67, 'word' => 'ad'],
            ['start' => 3456.67, 'end' => 3457.73, 'word' => ' music'],
            ['start' => 3457.73, 'end' => 3457.94, 'word' => '*'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 10.0, 'end_time' => $cue['end']]]);

        $this->assertGreaterThanOrEqual($cue['end'], $plan['segments'][0]['end_time']);
        $this->assertSame([], app(OutputEdgeWordTimings::class)->read($log->fresh(), $plan['cue_edge_widening'][0]['window'])['spoken_words']);
    }

    #[Test]
    public function a_sound_description_cannot_shorten_the_tail_of_the_final_spoken_word(): void
    {
        $cue = ['start' => 100.0, 'end' => 101.0, 'text' => 'Amen.'];
        $log = $this->log($cue);
        $this->bank($log, $cue, [
            ['start' => 100.0, 'end' => 101.0, 'word' => 'Amen.'],
            ['start' => 101.08, 'end' => 101.19, 'word' => '*music*'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 10.0, 'end_time' => 101.0]]);

        $this->assertEqualsWithDelta(101.3, $plan['segments'][0]['end_time'], 0.001);
    }

    public static function edgeCases(): array
    {
        return [
            '936 prayer name then amen then sermon' => ['start', 2594.18, ['start' => 2593.98, 'end' => 2594.38, 'text' => 'name.'], [
                ['start' => 2593.0, 'end' => 2593.98, 'word' => 'Jesus'],
                ['start' => 2593.98, 'end' => 2594.38, 'word' => 'name.'],
                ['start' => 2594.4, 'end' => 2594.55, 'word' => 'Amen.'],
                ['start' => 2595.3, 'end' => 2595.38, 'word' => 'Well'],
            ], 2594.55],
            '1346 prayer and talk share cue' => ['start', 366.001, ['start' => 362.08, 'end' => 366.41, 'text' => 'things in Jesus name and for his sake. Amen. Well, I'], [
                ['start' => 361.1, 'end' => 362.08, 'word' => 'these'],
                ['start' => 362.08, 'end' => 364.8, 'word' => 'prayer'],
                ['start' => 364.9, 'end' => 365.1, 'word' => 'Amen.'],
                ['start' => 366.0, 'end' => 366.2, 'word' => 'Well,'],
                ['start' => 366.25, 'end' => 366.5, 'word' => 'I'],
                ['start' => 366.55, 'end' => 367.0, 'word' => 'wonder'],
            ], 366.0],
            '949 exclude prayer include thank you Mark' => ['start', 2744.99, ['start' => 2738.96, 'end' => 2744.99, 'text' => 'him in jesus name we ask amen thank you mark it is such a'], [
                ['start' => 2738.0, 'end' => 2738.9, 'word' => 'through'],
                ['start' => 2739.0, 'end' => 2740.1, 'word' => 'prayer'],
                ['start' => 2740.2, 'end' => 2740.4, 'word' => 'amen'],
                ['start' => 2741.5, 'end' => 2741.7, 'word' => 'thank'],
                ['start' => 2741.75, 'end' => 2744.99, 'word' => 'you Mark it is such a'],
                ['start' => 2745.0, 'end' => 2745.5, 'word' => 'privilege'],
            ], 2741.5],
            '1342 music cue must not swallow song' => ['end', 1581.8, ['start' => 1581.7, 'end' => 1621.0, 'text' => 'sung words'], [
                ['start' => 1580.8, 'end' => 1581.5, 'word' => 'Amen'],
                ['start' => 1584.0, 'end' => 1621.5, 'word' => 'singing'],
            ], 1581.8],
            '1148 thank you stretched over music tail' => ['end', 100.3, ['start' => 100.0, 'end' => 130.0, 'text' => 'Thank you.'], [
                ['start' => 100.0, 'end' => 100.2, 'word' => 'Thank'],
                ['start' => 100.2, 'end' => 100.5, 'word' => 'you.'],
            ], 100.8],
            // whisper.cpp marks a new word with a leading space; "ibles" continues " B".
            '1208 sub-word gap inside Bibles is not a pause' => ['start', 1400.2, ['start' => 1399.0, 'end' => 1401.0, 'text' => 'turn your Bibles, to'], [
                ['start' => 1398.0, 'end' => 1398.9, 'word' => ' Well'],
                ['start' => 1399.0, 'end' => 1399.33, 'word' => ' turn'],
                ['start' => 1399.33, 'end' => 1399.83, 'word' => ' your'],
                ['start' => 1399.83, 'end' => 1399.95, 'word' => ' B'],
                ['start' => 1400.42, 'end' => 1400.58, 'word' => 'ibles'],
                ['start' => 1400.58, 'end' => 1400.7, 'word' => ','],
                ['start' => 1400.75, 'end' => 1401.0, 'word' => ' to'],
                ['start' => 1401.05, 'end' => 1401.95, 'word' => ' Genesis'],
            ], 1399.0],
            // An edge on a cue boundary keeps the whole cue: the window margin before "And" is the
            // largest gap, but cutting there drops the reading's last verse.
            '949 reading end keeps its last verse' => ['end', 2447.26, ['start' => 2444.9, 'end' => 2447.26, 'text' => 'And he bowed his head and gave up his spirit.'], [
                ['start' => 2444.94, 'end' => 2445.1, 'word' => ' And'],
                ['start' => 2445.12, 'end' => 2445.3, 'word' => ' he'],
                ['start' => 2445.32, 'end' => 2445.6, 'word' => ' bowed'],
                ['start' => 2445.62, 'end' => 2445.75, 'word' => ' his'],
                ['start' => 2445.78, 'end' => 2446.0, 'word' => ' head'],
                ['start' => 2446.05, 'end' => 2446.15, 'word' => ' and'],
                ['start' => 2446.18, 'end' => 2446.4, 'word' => ' gave'],
                ['start' => 2446.42, 'end' => 2446.5, 'word' => ' up'],
                ['start' => 2446.52, 'end' => 2446.6, 'word' => ' his'],
                ['start' => 2446.62, 'end' => 2447.3, 'word' => ' spirit.'],
            ], 2447.6],
            // Whisper times "During" before the cue starts; the cue still opens with it.
            '964 sermon start keeps its first word' => ['start', 2069.1, ['start' => 2069.1, 'end' => 2075.23, 'text' => 'During the feast of tabernacles, one of the Jewish feasts,'], [
                ['start' => 2068.25, 'end' => 2068.98, 'word' => ' During'],
                ['start' => 2069.34, 'end' => 2069.42, 'word' => ' the'],
                ['start' => 2069.42, 'end' => 2070.01, 'word' => ' Feast'],
                ['start' => 2070.28, 'end' => 2070.44, 'word' => ' of'],
                ['start' => 2070.44, 'end' => 2072.16, 'word' => ' Tabernacles,'],
                ['start' => 2072.17, 'end' => 2072.3, 'word' => ' one'],
                ['start' => 2072.3, 'end' => 2072.5, 'word' => ' of'],
                ['start' => 2072.5, 'end' => 2072.86, 'word' => ' the'],
                ['start' => 2072.86, 'end' => 2074.21, 'word' => ' Jewish'],
                ['start' => 2074.21, 'end' => 2076.22, 'word' => ' feasts,'],
            ], 2068.25],
            // The later "the" is nearer the boundary; only the cue's opening run of words finds its start.
            'repeated opening word anchors on the opening phrase' => ['start', 10.0, ['start' => 10.0, 'end' => 12.0, 'text' => 'the word of the Lord'], [
                ['start' => 9.2, 'end' => 9.35, 'word' => ' the'],
                ['start' => 9.4, 'end' => 9.7, 'word' => ' word'],
                ['start' => 9.75, 'end' => 9.95, 'word' => ' of'],
                ['start' => 10.1, 'end' => 10.2, 'word' => ' the'],
                ['start' => 10.25, 'end' => 10.8, 'word' => ' Lord'],
            ], 9.2],
            'repeated closing word anchors on the closing phrase' => ['end', 102.0, ['start' => 100.0, 'end' => 102.0, 'text' => 'glory unto him'], [
                ['start' => 100.5, 'end' => 100.95, 'word' => ' glory'],
                ['start' => 101.0, 'end' => 101.3, 'word' => ' unto'],
                ['start' => 101.35, 'end' => 101.6, 'word' => ' him'],
                ['start' => 101.7, 'end' => 101.95, 'word' => ' praise'],
                ['start' => 102.0, 'end' => 102.2, 'word' => ' him'],
            ], 101.7],
            // "amen" is still sounding when the cue's first word starts: no gap there to cut in.
            'start anchor overlapped by a sounding word cuts before it' => ['start', 10.0, ['start' => 10.0, 'end' => 12.0, 'text' => 'the Lord'], [
                ['start' => 9.8, 'end' => 10.5, 'word' => ' amen'],
                ['start' => 10.0, 'end' => 10.3, 'word' => ' the'],
                ['start' => 10.35, 'end' => 10.8, 'word' => ' Lord'],
            ], 9.8],
            'end anchor overlapped by a sounding word cuts after it' => ['end', 20.0, ['start' => 18.5, 'end' => 20.0, 'text' => 'his spirit'], [
                ['start' => 19.0, 'end' => 19.3, 'word' => ' his'],
                ['start' => 19.35, 'end' => 19.9, 'word' => ' spirit'],
                ['start' => 19.7, 'end' => 20.4, 'word' => ' and'],
                ['start' => 20.5, 'end' => 20.8, 'word' => ' then'],
            ], 20.45],
            '1267 sorry stretched over music tail' => ['start', 129.9, ['start' => 100.0, 'end' => 130.0, 'text' => "I'm sorry."], [
                ['start' => 100.0, 'end' => 100.2, 'word' => "I'm"],
                ['start' => 100.2, 'end' => 100.5, 'word' => 'sorry.'],
            ], 129.9],
        ];
    }

    /**
     * The cue's opening phrase is heard twice within reach, so the words cannot say which one the
     * cue opens with (F03). The largest pause cut after both, dropping the cue's own words; the
     * edge must instead stay unresolved for review, and the cut must keep every occurrence it
     * might be.
     */
    #[Test]
    public function an_ambiguous_opening_phrase_is_unresolved_and_the_cut_keeps_every_occurrence(): void
    {
        $cue = ['start' => 10.0, 'end' => 11.0, 'text' => 'thank you'];
        $log = $this->log($cue);
        $this->bank($log, $cue, [
            ['start' => 9.5, 'end' => 9.7, 'word' => ' thank'],
            ['start' => 9.7, 'end' => 9.9, 'word' => ' you'],
            ['start' => 10.1, 'end' => 10.3, 'word' => ' thank'],
            ['start' => 10.3, 'end' => 10.5, 'word' => ' you'],
            ['start' => 11.6, 'end' => 11.9, 'word' => ' so'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 10.0, 'end_time' => 5000.0]]);

        $this->assertLessThanOrEqual(9.5, $plan['segments'][0]['start_time']);
        $this->assertSame(EdgeReason::AmbiguousCueAnchor->value, $plan['cue_edge_widening'][0]['reason']);
        $this->assertSame([['span_index' => 0, 'edge' => 'start', 'original_time' => 10.0]], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    #[Test]
    #[TestWith([true, false])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    public function rejected_word_times_are_not_evidence_of_silence(bool $unusable, bool $song): void
    {
        $log = $this->log(['start' => 18.0, 'end' => 20.0, 'text' => 'Thank you.']);
        $words = app(OutputEdgeWordTimings::class);
        $identity = $words->identity($log, ['start' => 17.0, 'end' => 21.0]);
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $words->kind($identity), [
            'identity' => $identity, 'unusable' => $unusable, 'words' => [],
        ]);
        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 5.0, 'end_time' => 20.0]], songEnds: $song);
        self::assertSame($unusable ? [['span_index' => 0, 'edge' => 'end', 'original_time' => 20.0]] : [],
            CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    /**
     * One bad time does not spoil a whole decode: a cut is reviewed only where it could rest on that time (#1561). The words
     * stay as the decoder gave them, so the cut is where it would have been either way.
     *
     * @param  array<int, array{0: float, 1: float}>  $broken  Times that replace a word's own, by its position in the line
     */
    #[Test]
    #[TestWith([[2 => [102.0, 105.6]], false], 'a word drawn out long before the end')]
    #[TestWith([[1 => [101.0, 101.4], 2 => [101.0, 101.4], 3 => [101.0, 101.4]], false], 'words piled on one instant long before the end')]
    #[TestWith([[2 => [102.0, 105.6]], false, true], 'a held note long before a song ends')]
    #[TestWith([[9 => [109.0, 112.9]], true], 'the last word is drawn out')]
    #[TestWith([[8 => [108.0, 111.6], 9 => [111.6, 112.0]], false], 'the last word is timed properly')]
    #[TestWith([[7 => [109.0, 109.4], 8 => [109.0, 109.4], 9 => [109.0, 109.4]], true], 'the last words are piled on one instant')]
    public function an_end_is_reviewed_only_where_a_bad_time_could_have_placed_it(array $broken, bool $reviewed, bool $song = false): void
    {
        $line = ['start' => 100.0, 'end' => 111.5, 'text' => 'one two three four five six seven eight nine ten.'];
        $log = $this->log($line);
        $words = [];
        foreach (explode(' ', $line['text']) as $i => $word) {
            [$from, $to] = $broken[$i] ?? [100.0 + $i, 100.4 + $i];
            $words[] = ['start' => $from, 'end' => $to, 'word' => ' '.$word];
        }
        $evidence = app(OutputEdgeWordTimings::class);
        $identity = $evidence->identity($log, ['start' => 99.0, 'end' => 112.5]);
        $plan = function (bool $unusable) use ($log, $evidence, $identity, $words, $song): array {
            app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'unusable' => $unusable, 'words' => $words]);

            return app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 50.0, 'end_time' => 111.5]], songEnds: $song);
        };
        [$before, $after] = [$plan(false), $plan(true)];

        self::assertSame($before['segments'], $after['segments']);
        self::assertSame($reviewed ? [['span_index' => 0, 'edge' => 'end', 'original_time' => 111.5]] : [], CueSafeExtractionPlan::unresolvedEdges($after['cue_edge_widening']));
        if (! $reviewed) {
            self::assertSame($before['cue_edge_widening'], $after['cue_edge_widening']);
        }
    }

    /**
     * The last word is drawn out from 109.0 to 112.4. It was said where there is sound, so what counts is whether the end
     * would cross any sound if the word were somewhere else in that stretch (#1561).
     *
     * @param  list<array{0: float, 1: float, 2: float}>  $quiet
     */
    #[Test]
    #[TestWith([[[107.4, 109.0, -70.0], [109.5, 114.0, -70.0]], false], 'one short sound, so the word can only be there')]
    #[TestWith([[[107.4, 109.0, -70.0], [109.5, 111.5, -70.0]], true], 'two sounds, and it could be either')]
    #[TestWith([[[90.0, 91.0, -70.0]], true], 'sound throughout')]
    #[TestWith([[], true], 'levels that do not cover it')]
    public function a_bad_time_is_reviewed_only_where_the_word_could_be_somewhere_else_that_sounds(array $quiet, bool $reviewed): void
    {
        $line = ['start' => 100.0, 'end' => 112.4, 'text' => 'one two three four five six seven eight ten.'];
        $log = $this->log($line);
        $this->withLevels($log, $quiet);
        $words = [];
        foreach (explode(' ', $line['text']) as $i => $word) {
            $words[] = $word === 'ten.' ? ['start' => 109.0, 'end' => 112.4, 'word' => ' ten.'] : ['start' => 100.0 + $i, 'end' => 100.4 + $i, 'word' => ' '.$word];
        }
        $evidence = app(OutputEdgeWordTimings::class);
        foreach ([$evidence->timingWindow([$line], 112.4, 5000.0), $evidence->window([$line], 112.4, 5000.0, $log)] as $window) {
            $identity = $evidence->identity($log, $window);
            app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'unusable' => true, 'words' => $words]);
        }

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 50.0, 'end_time' => 112.4]]);

        self::assertSame($reviewed ? [['span_index' => 0, 'edge' => 'end', 'original_time' => 112.4]] : [],
            CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']), json_encode($plan, JSON_THROW_ON_ERROR));
    }

    /** The lead-in reaches fifteen seconds back, so most of it has no say in where a start goes. */
    #[Test]
    #[TestWith([[[190.0, 194.0, ' then.'], [194.5, 195.0, ' Amen.'], [200.0, 200.4, ' Good']], false], 'a word drawn out in the item before')]
    #[TestWith([[[196.0, 200.0, ' then.'], [200.0, 200.4, ' Good']], false], 'the word before drawn out up to a start timed properly')]
    #[TestWith([[[194.5, 195.0, ' then.'], [196.0, 200.4, ' Good']], true], 'the first word drawn out')]
    public function a_start_is_reviewed_only_where_a_bad_time_in_its_lead_in_could_have_placed_it(array $leadIn, bool $reviewed): void
    {
        $line = ['start' => 200.0, 'end' => 204.0, 'text' => 'Good morning everyone.'];
        $log = $this->log($line);
        $said = [['start' => 200.0, 'end' => 200.4, 'word' => ' Good'], ['start' => 200.5, 'end' => 200.9, 'word' => ' morning'], ['start' => 201.0, 'end' => 201.6, 'word' => ' everyone.']];
        $heard = [['start' => 188.0, 'end' => 188.5, 'word' => ' So'], ...array_map(static fn (array $word): array => ['start' => $word[0], 'end' => $word[1], 'word' => $word[2]], $leadIn), ...array_slice($said, 1)];
        $this->bankStart($log, 200.0, $said, $heard);
        $evidence = app(OutputEdgeWordTimings::class);
        $identity = $evidence->identity($log, $evidence->leadInWindow([$line], 200.0, 5000));
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'unusable' => true, 'words' => $heard]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 200.0, 'end_time' => 300.0]]);

        self::assertSame($reviewed ? [['span_index' => 0, 'edge' => 'start', 'original_time' => 200.0]] : [], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    #[Test]
    public function rejected_word_times_in_the_lead_in_leave_the_sentence_start_for_review(): void
    {
        $cue = ['start' => 18.0, 'end' => 20.0, 'text' => 'Thank you.'];
        $log = $this->log($cue);
        $this->bank($log, $cue, [['start' => 18.0, 'end' => 18.3, 'word' => 'Thank'], ['start' => 18.4, 'end' => 18.9, 'word' => 'you.']]);
        $words = app(OutputEdgeWordTimings::class);
        $identity = $words->identity($log, $words->leadInWindow([$cue], 18.0, 5000));
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $words->kind($identity), [
            'identity' => $identity, 'unusable' => true, 'words' => [],
        ]);
        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 18.0, 'end_time' => 30.0]]);
        self::assertSame([['span_index' => 0, 'edge' => 'start', 'original_time' => 18.0]],
            CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    #[Test]
    public function a_review_answer_depends_on_which_window_lost_its_timings(): void
    {
        $cue = ['start' => 18.0, 'end' => 20.0, 'text' => 'Thank you.'];
        $log = $this->log($cue);
        $words = app(OutputEdgeWordTimings::class);
        $keys = [];
        foreach ([['start' => 17.0, 'end' => 21.0], $words->leadInWindow([$cue], 18.0, 5000)] as $window) {
            $identity = $words->identity($log, $window);
            app(ServiceArtifactStorage::class)->putJson($log->processing_id, $words->kind($identity), [
                'identity' => $identity, 'unusable' => true, 'words' => [],
            ]);
            $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 18.0, 'end_time' => 30.0]]);
            $keys[] = CueSafeExtractionPlan::edgeAnswerKey($plan['cue_edge_widening'][0]);
        }
        self::assertNotSame($keys[0], $keys[1]);
    }

    #[Test]
    public function an_ambiguous_closing_phrase_is_unresolved_and_the_cut_keeps_every_occurrence(): void
    {
        $cue = ['start' => 18.0, 'end' => 20.0, 'text' => 'thank you'];
        $log = $this->log($cue);
        $this->bank($log, $cue, [
            ['start' => 18.0, 'end' => 18.3, 'word' => ' thank'],
            ['start' => 18.3, 'end' => 18.6, 'word' => ' you'],
            ['start' => 19.6, 'end' => 19.8, 'word' => ' thank'],
            ['start' => 19.8, 'end' => 20.4, 'word' => ' you'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 5.0, 'end_time' => 20.0]]);

        $this->assertGreaterThanOrEqual(20.4, $plan['segments'][0]['end_time']);
        $this->assertSame([['span_index' => 0, 'edge' => 'end', 'original_time' => 20.0]], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    #[Test]
    public function a_resolved_edge_is_not_reported_unresolved(): void
    {
        $cue = ['start' => 10.0, 'end' => 12.0, 'text' => 'the word of the Lord'];
        $log = $this->log($cue);
        $this->bank($log, $cue, [
            ['start' => 9.2, 'end' => 9.35, 'word' => ' the'],
            ['start' => 9.4, 'end' => 9.7, 'word' => ' word'],
            ['start' => 9.75, 'end' => 9.95, 'word' => ' of'],
            ['start' => 10.1, 'end' => 10.2, 'word' => ' the'],
            ['start' => 10.25, 'end' => 10.8, 'word' => ' Lord'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 10.0, 'end_time' => 5000.0]]);

        $this->assertSame([], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    /** Run 949: the prayer's cue runs on into the sermon, so the boundary between cues is shared. */
    #[Test]
    public function a_start_shared_with_the_previous_cue_keeps_the_largest_pause(): void
    {
        $prayer = ['start' => 2738.96, 'end' => 2744.99, 'text' => 'him in jesus name we ask amen thank you mark it is such a'];
        $sermon = ['start' => 2744.99, 'end' => 2749.0, 'text' => 'joy to be with you'];
        $log = $this->log($prayer);
        Storage::disk('local')->put('temp/edge-test.json', json_encode(ChurchServiceTranscript::fromCues([$prayer, $sermon], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        $evidence = app(OutputEdgeWordTimings::class);
        $window = $evidence->window($evidence->cues($log), 2744.99, 5000.0);
        $this->assertCount(2, $window['cues']);
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($evidence->identity($log, $window)), ['identity' => $evidence->identity($log, $window), 'words' => [
            ['start' => 2739.0, 'end' => 2740.1, 'word' => ' prayer'],
            ['start' => 2740.2, 'end' => 2740.4, 'word' => ' amen'],
            ['start' => 2741.5, 'end' => 2741.7, 'word' => ' thank'],
            ['start' => 2741.75, 'end' => 2744.99, 'word' => ' you Mark it is such a'],
            ['start' => 2745.0, 'end' => 2745.5, 'word' => ' joy'],
            ['start' => 2745.55, 'end' => 2748.9, 'word' => ' to be with you'],
        ], 'compute_seconds' => 1.0]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2744.99, 'end_time' => 4000.0]]);

        $this->assertEqualsWithDelta(2741.5, $plan['segments'][0]['start_time'], 0.001);
    }

    /**
     * Canary 13 listening: the largest pause was a mid-sentence gap before an end on a line that
     * closes its sentence (1286 "and | preach"), or the window margin before a smeared word, 17 s
     * into the item before (1273's 5.7 s "Let's"; 30 s for 1311's 15 s "The" under a hallucinated
     * "Thank you."). 949's shared start still takes the largest pause (its own test).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     */
    #[Test]
    #[DataProvider('canary13MisplacedEdges')]
    public function an_edge_keeps_a_closing_sentence_and_ignores_gaps_beside_smeared_words(string $edge, float $original, array $cues, array $words, float $expected): void
    {
        $log = $this->logWithCues($cues);
        $this->bankWindow($log, $original, $words);
        $span = ['start_time' => $edge === 'start' ? $original : 10.0, 'end_time' => $edge === 'end' ? $original : 4900.0];

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [$span]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0][$edge.'_time'], 0.001);
        $this->assertEqualsWithDelta($expected, app(WordPlacedEdge::class)
            ->read($log->fresh(), app(OutputEdgeWordTimings::class)->cues($log), $original, $edge)['time'], 0.001);
    }

    public static function canary13MisplacedEdges(): array
    {
        return [
            '1286 reading end before the next announcement' => ['end', 1485.86, [
                ['start' => 1481.36, 'end' => 1485.86, 'text' => 'and Mark will come and preach on those verses soon.'],
                ['start' => 1485.86, 'end' => 1487.76, 'text' => "We're going to sing two songs now,"],
            ], [
                ['start' => 1481.48, 'end' => 1481.66, 'word' => ' and'],
                ['start' => 1481.76, 'end' => 1481.96, 'word' => ' Mark'],
                ['start' => 1481.97, 'end' => 1482.25, 'word' => ' will'],
                ['start' => 1482.25, 'end' => 1482.53, 'word' => ' come'],
                ['start' => 1482.53, 'end' => 1482.65, 'word' => ' and'],
                ['start' => 1482.87, 'end' => 1483.54, 'word' => ' preach'],
                ['start' => 1483.54, 'end' => 1483.67, 'word' => ' on'],
                ['start' => 1483.76, 'end' => 1484.01, 'word' => ' those'],
                ['start' => 1484.01, 'end' => 1484.44, 'word' => ' verses'],
                ['start' => 1484.44, 'end' => 1485.88, 'word' => ' soon.'],
                ['start' => 1485.88, 'end' => 1488.75, 'word' => " We're"],
                ['start' => 1488.75, 'end' => 1488.75, 'word' => ' going'],
                ['start' => 1488.75, 'end' => 1488.75, 'word' => ' to'],
            ], 1485.88],
            '1273 song start after its announcement' => ['start', 563.64, [
                ['start' => 547.26, 'end' => 563.64, 'text' => "Let's remain standing as we sing quietly through together."],
                ['start' => 563.64, 'end' => 564.74, 'text' => 'verse 477,'],
            ], [
                ['start' => 546.4, 'end' => 552.09, 'word' => " Let's"],
                ['start' => 552.09, 'end' => 559.13, 'word' => ' remain'],
                ['start' => 559.13, 'end' => 559.7, 'word' => ' standing'],
                ['start' => 559.7, 'end' => 560.22, 'word' => ' as'],
                ['start' => 560.22, 'end' => 560.74, 'word' => ' we'],
                ['start' => 560.74, 'end' => 561.78, 'word' => ' sing'],
                ['start' => 561.78, 'end' => 562.37, 'word' => ' quietly'],
                ['start' => 562.37, 'end' => 562.96, 'word' => ' through'],
                ['start' => 562.96, 'end' => 563.64, 'word' => ' together'],
                ['start' => 563.64, 'end' => 564.74, 'word' => ' 477'],
                ['start' => 564.74, 'end' => 564.87, 'word' => ' or'],
                ['start' => 564.87, 'end' => 565.4, 'word' => ' heavenly'],
                ['start' => 565.4, 'end' => 565.73, 'word' => ' clear.'],
            ], 563.64],
            '1311 song start after a hallucinated line' => ['start', 1656.08, [
                ['start' => 1626.1, 'end' => 1656.08, 'text' => 'Thank you.'],
            ], [
                ['start' => 1625.5, 'end' => 1640.09, 'word' => ' The'],
                ['start' => 1640.09, 'end' => 1655.08, 'word' => ' End'],
                ['start' => 1655.27, 'end' => 1657.08, 'word' => ' Oh,'],
                ['start' => 1657.08, 'end' => 1657.08, 'word' => ' God.'],
            ], 1655.27],
            // Canary 14: with its section start back at 1626.1 the cut jumped 29 s later, past the
            // smeared "The" and "End" to the gap before "Oh,". Words of unknown timing are not a
            // gap to skip: with no placeable pause the edge stays where detection put it.
            '1311 song start on a hallucinated line keeps its detected start' => ['start', 1626.1, [
                ['start' => 1626.1, 'end' => 1656.08, 'text' => 'Thank you.'],
            ], [
                ['start' => 1625.5, 'end' => 1640.09, 'word' => ' The'],
                ['start' => 1640.09, 'end' => 1655.08, 'word' => ' End'],
                ['start' => 1655.27, 'end' => 1657.08, 'word' => ' Oh,'],
                ['start' => 1657.08, 'end' => 1657.08, 'word' => ' God.'],
            ], 1626.1],
            // 10-26 listening: the window opens a second before "426", while "just been" is still
            // being said. Its margin before the first decoded word is clipped speech, not a pause:
            // taking it started the song on the sermon's "talking about".
            '1216 song start after the sermon’s closing words' => ['start', 4185.0, [
                ['start' => 4183.46, 'end' => 4184.08, 'text' => 'just been'],
                ['start' => 4184.08, 'end' => 4184.84, 'text' => 'talking about'],
                ['start' => 4184.84, 'end' => 4186.52, 'text' => '426'],
            ], [
                ['start' => 4183.98, 'end' => 4183.98, 'word' => ' in'],
                ['start' => 4183.98, 'end' => 4184.43, 'word' => ' talking'],
                ['start' => 4184.48, 'end' => 4184.82, 'word' => ' about'],
                ['start' => 4184.82, 'end' => 4186.50, 'word' => ' 426,'],
                ['start' => 4186.55, 'end' => 4186.96, 'word' => ' how'],
                ['start' => 4186.96, 'end' => 4187.51, 'word' => ' deep...'],
            ], 4184.82],
        ];
    }

    /**
     * 1050's reading ends where its sermon starts. Placing both edges ended the reading after
     * "do good." and started the sermon after "…the apostle Peter.", dropping the sermon's first
     * sentence once the parts no longer overlapped: parts that meet are one stretch, not a cut.
     */
    #[Test]
    public function parts_that_meet_are_not_cut_between(): void
    {
        $cues = [
            ['start' => 76.94, 'end' => 79.0, 'text' => 'do good.'],
            ['start' => 79.0, 'end' => 85.15, 'text' => 'This letter, this epistle was written by the apostle Peter'],
        ];
        $log = $this->logWithCues($cues);
        $this->bankWindow($log, 79.0, [
            ['start' => 76.09, 'end' => 76.3, 'word' => ' to'],
            ['start' => 76.96, 'end' => 77.38, 'word' => ' do'],
            ['start' => 77.38, 'end' => 78.54, 'word' => ' good.'],
            ['start' => 79.42, 'end' => 79.42, 'word' => ' This'],
            ['start' => 79.57, 'end' => 80.4, 'word' => ' letter,'],
            ['start' => 80.44, 'end' => 80.77, 'word' => ' this'],
            ['start' => 80.77, 'end' => 81.16, 'word' => ' epistle'],
            ['start' => 81.7, 'end' => 81.84, 'word' => ' was'],
            ['start' => 81.84, 'end' => 82.07, 'word' => ' written'],
            ['start' => 83.16, 'end' => 83.16, 'word' => ' by'],
            ['start' => 83.27, 'end' => 83.76, 'word' => ' the'],
            ['start' => 83.9, 'end' => 84.45, 'word' => ' Apostle'],
            ['start' => 84.45, 'end' => 85.02, 'word' => ' Peter.'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [
            ['start_time' => 10.0, 'end_time' => 79.0], ['start_time' => 79.0, 'end_time' => 4900.0],
        ]);

        // Still met at 79.0, not moved: each part keeps its own sound treatment (Codex review, 2026-10-13).
        $this->assertEqualsWithDelta([['start_time' => 10.0, 'end_time' => 79.0], ['start_time' => 79.0, 'end_time' => 4900.0]], $plan['segments'], 0.001);
    }

    /**
     * 1105's sermon ends on "Amen." heard twice within reach of the edge: a closing sentence that
     * cannot be placed once keeps the largest pause it had (ruled right), not an unresolved edge.
     */
    #[Test]
    public function a_closing_sentence_heard_twice_keeps_the_largest_pause(): void
    {
        $cues = [
            ['start' => 1398.0, 'end' => 1399.0, 'text' => 'Amen.'],
            ['start' => 1399.0, 'end' => 1400.0, 'text' => 'Shall we sing again?'],
        ];
        $log = $this->logWithCues($cues);
        $this->bankWindow($log, 1399.0, [
            ['start' => 1397.14, 'end' => 1397.47, 'word' => ' Amen.'],
            ['start' => 1398.92, 'end' => 1399.32, 'word' => ' Amen.'],
            ['start' => 1399.55, 'end' => 1399.55, 'word' => ' Shall'],
            ['start' => 1399.58, 'end' => 1399.64, 'word' => ' we'],
            ['start' => 1399.64, 'end' => 1399.82, 'word' => ' sing'],
            ['start' => 1399.82, 'end' => 1400.21, 'word' => ' again?'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 1300.0, 'end_time' => 1399.0]]);

        $this->assertEqualsWithDelta(1398.92, $plan['segments'][0]['end_time'], 0.001);
        $this->assertSame([], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    /**
     * 941's sermon ends on its own line "Amen." (K16), and "Amen." is heard twice within reach: once
     * just before the line and once inside it. At an end, the cut after the later one keeps both,
     * so a closing sentence heard twice is placed, as 1105's was, not left as a question; it held
     * 941, 1025, 1066 and 1236 at manual review in the re-cut round.
     */
    #[Test]
    public function a_closing_sentence_heard_twice_on_its_own_line_ends_after_the_later_one(): void
    {
        $cue = ['start' => 4178.82, 'end' => 4179.82, 'text' => 'Amen.'];
        $log = $this->log($cue);
        $this->bank($log, $cue, [
            ['start' => 4177.94, 'end' => 4178.22, 'word' => ' Amen.'],
            ['start' => 4179.32, 'end' => 4179.74, 'word' => ' Amen.'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 4000.0, 'end_time' => 4179.82]]);

        $this->assertGreaterThanOrEqual(4179.74, $plan['segments'][0]['end_time']);
        $this->assertSame([], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    /**
     * 1300's sermon opens on its own line "Politicians.", which the edge decoding heard twice; the
     * operator heard it once (2026-10-18). At a start, the cut before the earlier one keeps both, so
     * an opening sentence heard twice is placed, as a closing one is at an end, not left as a question.
     */
    #[Test]
    public function an_opening_sentence_heard_twice_on_its_own_line_starts_before_the_earlier_one(): void
    {
        $cue = ['start' => 2105.24, 'end' => 2106.2, 'text' => 'Politicians.'];
        $log = $this->log($cue);
        $this->bank($log, $cue, [
            ['start' => 2104.38, 'end' => 2106.09, 'word' => ' Politicians.'],
            ['start' => 2106.32, 'end' => 2107.2, 'word' => ' Politicians.'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2105.24, 'end_time' => 3862.2]]);

        $this->assertLessThanOrEqual(2104.38, $plan['segments'][0]['start_time']);
        $this->assertSame([], CueSafeExtractionPlan::unresolvedEdges($plan['cue_edge_widening']));
    }

    /**
     * 1292's reading ends on "old." decoded to 1506.0000000000002 in a window ending at 1506: no
     * gap after its last word, so the cut fell back to the window margin before "The man who…",
     * dropping the reading's last verse.
     */
    #[Test]
    public function a_decode_ending_on_the_closing_word_keeps_it(): void
    {
        $cue = ['start' => 1501.12, 'end' => 1505.0, 'text' => 'The man who was miraculously healed was over 40 years old.'];
        $log = $this->logWithCues([$cue]);
        $this->bankWindow($log, 1505.0, [
            ['start' => 1500.44, 'end' => 1500.44, 'word' => ' The'],
            ['start' => 1500.59, 'end' => 1500.76, 'word' => ' man'],
            ['start' => 1500.76, 'end' => 1501.08, 'word' => ' who'],
            ['start' => 1501.09, 'end' => 1501.38, 'word' => ' was'],
            ['start' => 1501.48, 'end' => 1502.69, 'word' => ' miraculously'],
            ['start' => 1502.69, 'end' => 1503.33, 'word' => ' healed'],
            ['start' => 1503.34, 'end' => 1503.67, 'word' => ' was'],
            ['start' => 1503.67, 'end' => 1504.09, 'word' => ' over'],
            ['start' => 1504.18, 'end' => 1504.75, 'word' => ' 40'],
            ['start' => 1504.75, 'end' => 1505.27, 'word' => ' years'],
            ['start' => 1505.27, 'end' => 1506.0000000000002, 'word' => ' old.'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 1290.0, 'end_time' => 1505.0]]);

        $this->assertGreaterThanOrEqual(1505.99, $plan['segments'][0]['end_time']);
    }

    #[Test]
    #[DataProvider('dependentAnnouncements')]
    public function a_song_drops_only_a_matching_non_looping_linking_announcement(string $text, string $decoded, int $droppedWords, bool $bankFollowOn = true, float $end = 4900.0, array $serviceSongs = []): void
    {
        $cue = ['start' => 100.0, 'end' => 110.0, 'text' => $text];
        $log = $this->log($cue);
        $this->serviceSongs($log, $serviceSongs);
        $timing = [['start' => 100.0, 'end' => 100.2, 'word' => 'And']];
        $this->bank($log, $cue, $timing);
        $words = [];
        foreach (explode(' ', $decoded) as $i => $word) {
            $words[] = ['start' => 100.0 + $i * 0.2, 'end' => 100.2 + $i * 0.2, 'word' => $word];
        }
        $window = app(DependentSongOpening::class)->window(OutputEdgeEvidence::of($log), [$cue], 100.2);
        if ($bankFollowOn && $window !== null) {
            $evidence = app(OutputEdgeWordTimings::class);
            $identity = $evidence->identity($log, $window);
            app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'words' => $words]);
        }

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 100.0, 'end_time' => $end]], songEnds: true);

        $this->assertEqualsWithDelta(($droppedWords === 0 ? 100.2 : 100.0 + $droppedWords * 0.2), $plan['segments'][0]['start_time'], 0.001);
    }

    public static function dependentAnnouncements(): array
    {
        return [
            '1023 announcement followed by standalone instruction' => ["And we're going to sing. Let's stand and sing.", "And we're going to sing. Let's stand and sing.", 5],
            'a chain ends at the first standalone sentence' => ['AND sing. Then stand. Praise the Lord.', 'and sing. then stand. Praise the Lord.', 4],
            '1226 sung line' => ['And then he is exalted. The king is exalted on high.', 'And then he is exalted. The king is exalted on high.', 0],
            '1042 transcript loop' => ["And then we'll sing. And then we'll sing.", "And then we'll sing. And then we'll sing.", 0],
            'decoder does not match' => ['And then sing.', 'Thank you.', 0],
            'missing decode is a soft miss' => ['And then sing.', 'And then sing.', 0, false],
            'announcement words are whole words' => ['And a songbird sings.', 'And a songbird sings.', 0],
            '1096 title without announcement word' => ['And secondly I know my Redeemer lives.', 'And secondly I know my Redeemer lives.', 0],
            '1096 names the next song of the service' => ['And secondly, I know that my Redeemer lives.', 'And secondly, I know that my Redeemer lives.', 8, true, 4900.0,
                ['Christ is risen, He is risen indeed', 'I Know That My Redeemer Lives #462']],
            '1226 sings its own title, catalogued twice' => ['And then he is exalted. The king is exalted on high.', 'And then he is exalted. The king is exalted on high.', 0, true, 4900.0,
                ['He is exalted', 'He Is Exalted #485']],
            'cannot consume the whole span' => ['And then sing.', 'And then sing.', 0, true, 100.6],
            '1073 play-through fragment keeps under 30 s' => ['And then sing.', 'And then sing.', 0, true, 125.0],
            'unfinished sentence' => ['And then sing', 'And then sing', 0],
        ];
    }

    /**
     * Decoded word ends run early: 21 of the full pass's 22 endings ruled "word clipped" cut
     * within 0.1 s of the last word's decoded end ("Amen." in 975, 1160, 1298…), while every
     * ending left 0.2–0.5 s of tail was ruled right (operator, 2026-10-12).
     */
    #[Test]
    #[DataProvider('spokenEndTails')]
    public function a_spoken_end_leaves_tail_room_after_its_last_word(array $cue, array $words, float $expected): void
    {
        $log = $this->logWithCues([$cue]);
        $this->bankWindow($log, $cue['end'], $words);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 10.0, 'end_time' => $cue['end']]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['end_time'], 0.001);
        $this->assertEqualsWithDelta($expected, $plan['cue_edge_widening'][0]['time'], 0.001);
    }

    public static function spokenEndTails(): array
    {
        return [
            '975 Amen decoded just past its cue' => [['start' => 3193.9, 'end' => 3194.64, 'text' => 'Amen.'], [
                ['start' => 3193.94, 'end' => 3194.66, 'word' => ' Amen.'],
            ], 3194.96],
            '1298 Amen decoded just inside its cue' => [['start' => 3539.9, 'end' => 3541.98, 'text' => "In Jesus' name. Amen."], [
                ['start' => 3538.9, 'end' => 3540.2, 'word' => ' In'],
                ['start' => 3540.2, 'end' => 3540.8, 'word' => " Jesus'"],
                ['start' => 3540.8, 'end' => 3541.3, 'word' => ' name.'],
                ['start' => 3541.5, 'end' => 3541.96, 'word' => ' Amen.'],
            ], 3542.26],
            '1124 the next word halves the tail' => [['start' => 608.5, 'end' => 611.04, 'text' => 'you step down into darkness.'], [
                ['start' => 607.5, 'end' => 608.5, 'word' => ' you'],
                ['start' => 608.5, 'end' => 609.0, 'word' => ' step'],
                ['start' => 609.0, 'end' => 609.5, 'word' => ' down'],
                ['start' => 609.5, 'end' => 610.2, 'word' => ' into'],
                ['start' => 610.2, 'end' => 611.06, 'word' => ' darkness.'],
                ['start' => 611.24, 'end' => 611.6, 'word' => " Let's"],
            ], 611.15],
        ];
    }

    /**
     * The largest pause sat mid-sentence, inward of a closing "did?" or "shall we?": both cuts were
     * ruled "sentence cut off" (full pass, 2026-10-12). The end stops at the sentence end passed.
     */
    #[Test]
    #[DataProvider('midSentenceEnds')]
    public function an_end_moved_into_a_sentence_stops_at_the_sentence_end_it_passed(array $cue, array $words, float $expected): void
    {
        $log = $this->logWithCues([$cue]);
        $this->bankWindow($log, $cue['end'], $words);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 10.0, 'end_time' => $cue['end']]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['end_time'], 0.001);
    }

    public static function midSentenceEnds(): array
    {
        return [
            '1335 did? decoded past the detected end' => [['start' => 841.64, 'end' => 844.36, 'text' => 'in the way that Adoniram Judson did?'], [
                ['start' => 840.5, 'end' => 841.3, 'word' => ' whatever'],
                ['start' => 841.3, 'end' => 841.6, 'word' => ' consequences,'],
                ['start' => 841.64, 'end' => 841.8, 'word' => ' in'],
                ['start' => 841.8, 'end' => 841.9, 'word' => ' the'],
                ['start' => 841.9, 'end' => 842.1, 'word' => ' way'],
                ['start' => 842.1, 'end' => 842.26, 'word' => ' that'],
                ['start' => 842.78, 'end' => 843.4, 'word' => ' Adonai'],
                ['start' => 843.4, 'end' => 843.6, 'word' => ' and'],
                ['start' => 843.6, 'end' => 844.1, 'word' => ' Judson'],
                ['start' => 844.1, 'end' => 845.06, 'word' => ' did?'],
            ], 845.21],
            '948 shall we? before the next line' => [['start' => 848.72, 'end' => 853.85, 'text' => "together as God's people. So let's stand, shall we? And we"], [
                ['start' => 847.7, 'end' => 848.7, 'word' => ' about'],
                ['start' => 848.72, 'end' => 849.3, 'word' => ' together'],
                ['start' => 849.3, 'end' => 849.6, 'word' => ' as'],
                ['start' => 849.96, 'end' => 850.3, 'word' => " God's"],
                ['start' => 850.3, 'end' => 850.8, 'word' => ' people.'],
                ['start' => 850.85, 'end' => 851.0, 'word' => ' So'],
                ['start' => 851.0, 'end' => 851.3, 'word' => " let's"],
                ['start' => 851.3, 'end' => 851.7, 'word' => ' stand,'],
                ['start' => 851.75, 'end' => 852.0, 'word' => ' shall'],
                ['start' => 852.0, 'end' => 852.3, 'word' => ' we?'],
                ['start' => 852.6, 'end' => 854.1, 'word' => " We'll"],
                ['start' => 854.1, 'end' => 854.8, 'word' => ' sing'],
            ], 852.45],
        ];
    }

    /**
     * Finishing a sentence has no time limit, so a part's end can run past where the next part of
     * the same output starts. The two then merge into one span, so those words are heard once
     * (operator's question, 12-05).
     */
    #[Test]
    public function a_sentence_finished_into_the_next_part_is_heard_once(): void
    {
        $cues = [
            ['start' => 20.0, 'end' => 28.0, 'text' => 'may be in you and that your joy may be complete.'],
            ['start' => 30.0, 'end' => 34.0, 'text' => 'Let us turn to it.'],
        ];
        $words = [];
        foreach ([['may', 20.0], ['be', 20.6], ['in', 21.4], ['you', 22.2], ['and', 23.0], ['that', 24.4], ['your', 25.0], ['joy', 25.6], ['may', 26.2], ['be', 26.8], ['complete.', 27.4]] as [$word, $start]) {
            $words[] = ['start' => $start, 'end' => $start + 0.5, 'word' => ' '.$word];
        }
        $log = $this->logWithCues($cues);
        $this->bankWindow($log, 24.0, $words);
        $this->bankStart($log, 26.0, $words);
        $this->bankWindow($log, 34.0, [['start' => 33.0, 'end' => 33.8, 'word' => ' it.']]);
        $planner = app(CueSafeExtractionPlan::class);

        $alone = $planner->forSpans($log->fresh(), [['start_time' => 10.0, 'end_time' => 24.0]]);
        $joined = $planner->forSpans($log->fresh(), [['start_time' => 10.0, 'end_time' => 24.0], ['start_time' => 26.0, 'end_time' => 34.0]]);

        $this->assertGreaterThan(27.8, $alone['segments'][0]['end_time']);
        $this->assertCount(1, $joined['segments']);
        $this->assertEqualsWithDelta(10.0, $joined['segments'][0]['start_time'], 0.001);
        $this->assertGreaterThan(32.0, $joined['segments'][0]['end_time']);
    }

    /**
     * The largest pause in 1137's window was the closing margin after "Luke chapter 13.", 0.08 s longer
     * than the pause detection's start sat in, so the sermon opened after its first sentence
     * (pre-round discovery, 11-05: 87 starts in 84 runs moved inward past decoded words). An opening
     * invitation is better kept and a start never opens inside a sentence, but another speaker's
     * sentence stays out (K19 and the operator's 1105/1292 answers, 2026-11-06).
     */
    #[Test]
    #[DataProvider('startsMovedPastASentence')]
    public function a_start_moved_inward_keeps_an_opening_invitation_and_never_opens_inside_a_sentence(array $cues, array $words, float $original, float $expected): void
    {
        $log = $this->logWithCues($cues);
        $this->bankWindow($log, $original, $words);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => $original, 'end_time' => 5000.0]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.001);
    }

    public static function startsMovedPastASentence(): array
    {
        return [
            '1137 sermon keeps "Well, do have your Bibles open"' => [[
                ['start' => 43.16, 'end' => 45.0, 'text' => 'as soon as possible.'],
                ['start' => 45.0, 'end' => 50.0, 'text' => 'Well, do have your Bibles open at Luke chapter 13.'],
            ], [
                ['start' => 42.30, 'end' => 42.44, 'word' => ' as'],
                ['start' => 42.48, 'end' => 43.00, 'word' => ' soon'],
                ['start' => 43.00, 'end' => 43.28, 'word' => ' as'],
                ['start' => 43.28, 'end' => 44.34, 'word' => ' possible'],
                ['start' => 44.38, 'end' => 44.82, 'word' => '.'],
                ['start' => 45.68, 'end' => 45.68, 'word' => ' Well'],
                ['start' => 45.68, 'end' => 45.68, 'word' => ','],
                ['start' => 45.68, 'end' => 45.68, 'word' => ' do'],
                ['start' => 45.80, 'end' => 45.80, 'word' => ' have'],
                ['start' => 45.83, 'end' => 46.13, 'word' => ' your'],
                ['start' => 46.13, 'end' => 46.21, 'word' => ' B'],
                ['start' => 46.21, 'end' => 46.61, 'word' => 'ibles'],
                ['start' => 46.61, 'end' => 46.98, 'word' => ' open'],
                ['start' => 46.98, 'end' => 47.36, 'word' => ' at'],
                ['start' => 47.36, 'end' => 48.12, 'word' => ' Luke'],
                ['start' => 48.12, 'end' => 48.91, 'word' => ' chapter'],
                ['start' => 48.91, 'end' => 49.60, 'word' => ' 13'],
                ['start' => 49.60, 'end' => 49.62, 'word' => '.'],
            ], 45.0, 45.0],
            '1105 sermon opens on its whole sentence, not inside "We are taking"' => [[
                ['start' => 0.0, 'end' => 7.15, 'text' => "Let your Bibles open at Hosea and chapter 5. We're taking"],
            ], [
                ['start' => 0.00, 'end' => 0.33, 'word' => ' your'],
                ['start' => 0.33, 'end' => 0.38, 'word' => ' B'],
                ['start' => 0.41, 'end' => 0.83, 'word' => 'ibles'],
                ['start' => 0.83, 'end' => 1.18, 'word' => ' open'],
                ['start' => 1.18, 'end' => 1.41, 'word' => ' at'],
                ['start' => 2.08, 'end' => 2.08, 'word' => ' H'],
                ['start' => 2.19, 'end' => 2.98, 'word' => 'ose'],
                ['start' => 2.98, 'end' => 3.29, 'word' => 'a'],
                ['start' => 3.29, 'end' => 4.22, 'word' => ' and'],
                ['start' => 4.22, 'end' => 4.82, 'word' => ' chapter'],
                ['start' => 5.18, 'end' => 5.26, 'word' => ' 5'],
                ['start' => 5.26, 'end' => 5.55, 'word' => '.'],
                ['start' => 5.55, 'end' => 5.78, 'word' => ' We'],
                ['start' => 6.15, 'end' => 6.46, 'word' => "'re"],
                ['start' => 6.46, 'end' => 6.66, 'word' => ' taking'],
                ['start' => 7.66, 'end' => 8.06, 'word' => ' our'],
                ['start' => 8.06, 'end' => 8.10, 'word' => ' way'],
                ['start' => 8.10, 'end' => 8.14, 'word' => '.'],
            ], 0.0, 5.55],
            '1292 reading leaves out the leader\'s "Thank you, Lisa."' => [[
                ['start' => 1286.56, 'end' => 1290.64, 'text' => "I'll ask Lisa, if she will please, to come up and bring the"],
                ['start' => 1290.64, 'end' => 1291.44, 'text' => 'Bible reading to us.'],
            ], [
                ['start' => 1285.70, 'end' => 1285.82, 'word' => ' I'],
                ['start' => 1285.82, 'end' => 1286.61, 'word' => "'ll"],
                ['start' => 1286.62, 'end' => 1287.42, 'word' => ' ask'],
                ['start' => 1287.45, 'end' => 1287.76, 'word' => ' Lisa'],
                ['start' => 1287.76, 'end' => 1287.84, 'word' => ','],
                ['start' => 1287.91, 'end' => 1287.96, 'word' => ' if'],
                ['start' => 1287.96, 'end' => 1288.11, 'word' => ' she'],
                ['start' => 1288.11, 'end' => 1288.31, 'word' => ' will'],
                ['start' => 1288.41, 'end' => 1288.59, 'word' => ' please'],
                ['start' => 1288.76, 'end' => 1288.76, 'word' => ','],
                ['start' => 1288.79, 'end' => 1288.91, 'word' => ' to'],
                ['start' => 1288.96, 'end' => 1289.21, 'word' => ' come'],
                ['start' => 1289.21, 'end' => 1289.37, 'word' => ' up'],
                ['start' => 1289.38, 'end' => 1289.66, 'word' => ' and'],
                ['start' => 1289.66, 'end' => 1289.89, 'word' => ' bring'],
                ['start' => 1289.89, 'end' => 1290.25, 'word' => ' the'],
                ['start' => 1290.25, 'end' => 1290.60, 'word' => ' Bible'],
                ['start' => 1290.64, 'end' => 1291.10, 'word' => ' reading'],
                ['start' => 1291.18, 'end' => 1291.27, 'word' => ' to'],
                ['start' => 1291.27, 'end' => 1291.43, 'word' => ' us'],
                ['start' => 1291.44, 'end' => 1291.44, 'word' => '.'],
                ['start' => 1291.60, 'end' => 1291.60, 'word' => ' Thank'],
                ['start' => 1291.62, 'end' => 1291.69, 'word' => ' you'],
                ['start' => 1291.69, 'end' => 1291.75, 'word' => ','],
                ['start' => 1291.75, 'end' => 1291.88, 'word' => ' Lisa'],
                ['start' => 1291.88, 'end' => 1292.00, 'word' => '.'],
            ], 1290.64, 1292.0],
            '1101 reading skips the leader\'s sentence the recording opens inside' => [[
                ['start' => 0.0, 'end' => 21.3, 'text' => "here, Hosea and chapter 8. Hosea chapter 8, and we're going"],
            ], [
                ['start' => 0.00, 'end' => 0.10, 'word' => ' here'],
                ['start' => 0.10, 'end' => 0.12, 'word' => '.'],
                ['start' => 4.10, 'end' => 4.12, 'word' => ' H'],
                ['start' => 4.12, 'end' => 4.30, 'word' => 'ose'],
                ['start' => 4.30, 'end' => 4.60, 'word' => 'a'],
                ['start' => 5.30, 'end' => 5.50, 'word' => ' and'],
                ['start' => 5.80, 'end' => 6.20, 'word' => ' chapter'],
                ['start' => 6.30, 'end' => 6.55, 'word' => ' 8'],
                ['start' => 6.60, 'end' => 6.62, 'word' => '.'],
                ['start' => 20.50, 'end' => 20.52, 'word' => ' H'],
                ['start' => 20.52, 'end' => 20.80, 'word' => 'ose'],
                ['start' => 20.80, 'end' => 21.10, 'word' => 'a'],
                ['start' => 21.70, 'end' => 22.10, 'word' => ' chapter'],
            ], 0.0, 20.0],
            '999 keeps the only announcement of its reading, though the recording opens inside it' => [[
                ['start' => 0.0, 'end' => 7.1, 'text' => 'to 1 Timothy chapter 1. Last week we looked at verses 3 to'],
                ['start' => 7.1, 'end' => 8.0, 'text' => '11.'],
            ], [
                ['start' => 0.00, 'end' => 0.20, 'word' => ' to'],
                ['start' => 0.30, 'end' => 0.50, 'word' => ' 1'],
                ['start' => 0.50, 'end' => 0.90, 'word' => ' Timothy'],
                ['start' => 0.90, 'end' => 1.30, 'word' => ' chapter'],
                ['start' => 1.30, 'end' => 1.60, 'word' => ' 1.'],
                ['start' => 2.60, 'end' => 2.90, 'word' => ' Last'],
                ['start' => 2.90, 'end' => 3.20, 'word' => ' week'],
                ['start' => 3.20, 'end' => 3.40, 'word' => ' we'],
                ['start' => 3.40, 'end' => 3.80, 'word' => ' looked'],
            ], 0.0, 0.0],
            '1105 skips the opening announcement the next sentence names again' => [[
                ['start' => 0.0, 'end' => 7.15, 'text' => "your Bibles open at Hosea and chapter 5. We're taking our"],
                ['start' => 7.7, 'end' => 9.0, 'text' => 'way through the book of Hosea.'],
            ], [
                ['start' => 0.00, 'end' => 0.33, 'word' => ' your'],
                ['start' => 0.41, 'end' => 0.83, 'word' => ' Bibles'],
                ['start' => 0.83, 'end' => 1.18, 'word' => ' open'],
                ['start' => 1.18, 'end' => 1.41, 'word' => ' at'],
                ['start' => 2.08, 'end' => 3.29, 'word' => ' Hosea'],
                ['start' => 3.29, 'end' => 4.22, 'word' => ' and'],
                ['start' => 4.22, 'end' => 4.82, 'word' => ' chapter'],
                ['start' => 5.18, 'end' => 5.26, 'word' => ' 5'],
                ['start' => 5.26, 'end' => 5.55, 'word' => '.'],
                ['start' => 6.15, 'end' => 6.46, 'word' => " We're"],
                ['start' => 6.46, 'end' => 6.66, 'word' => ' taking'],
            ], 0.0, 5.65],
            '1166 skips the whole opening sentence that says its closing words twice' => [[
                ['start' => 0.0, 'end' => 4.1, 'text' => 'to Psalm 85, Psalm 85.'],
                ['start' => 21.8, 'end' => 26.3, 'text' => 'Psalm 85, you, Lord, showed favour to your land,'],
            ], [
                ['start' => 0.00, 'end' => 0.20, 'word' => ' to'],
                ['start' => 0.30, 'end' => 0.80, 'word' => ' Psalm'],
                ['start' => 1.03, 'end' => 1.82, 'word' => ' 85,'],
                ['start' => 2.88, 'end' => 3.30, 'word' => ' Psalm'],
                ['start' => 3.40, 'end' => 3.90, 'word' => ' 85.'],
            ], 0.0, 21.3],
            '1157 opens its only, clipped announcement on the reference it closes with' => [[
                ['start' => 0.0, 'end' => 6.5, 'text' => "to 2 Chronicles, 2 Chronicles chapter 30. I'm not going to"],
                ['start' => 6.5, 'end' => 9.0, 'text' => "read at this point. We're going to"],
            ], [
                ['start' => 0.00, 'end' => 0.20, 'word' => ' to'],
                ['start' => 0.30, 'end' => 0.50, 'word' => ' 2'],
                ['start' => 0.50, 'end' => 1.10, 'word' => ' Chronicles,'],
                ['start' => 1.60, 'end' => 1.80, 'word' => ' 2'],
                ['start' => 1.80, 'end' => 2.40, 'word' => ' Chronicles'],
                ['start' => 2.50, 'end' => 2.90, 'word' => ' chapter'],
                ['start' => 3.00, 'end' => 3.40, 'word' => ' 30.'],
                ['start' => 4.00, 'end' => 4.20, 'word' => " I'm"],
                ['start' => 4.20, 'end' => 4.40, 'word' => ' not'],
            ], 0.0, 1.1],
        ];
    }

    /**
     * Detection cut inside 1308's "Colossians chapter 4, starting to read at verse 2." and 1339's "Genesis chapter 37
     * verses 1 to 11.", and the start went past them; 1250's join opened inside the preacher's handover. Each was heard
     * better from the sentence's start (operator, "Opening Invitations", 2026-11-06). Across music it stays: 1154's hard
     * cut from a song into its reading's introduction was heard worse (K18 page, 2026-11-06), and 1354's window opens
     * on the song's last cue, so no pause there shows where its invitation began.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  list<array{0: float|int, 1: float|int, 2: float, 3: float}>  $timeline
     */
    #[Test]
    #[DataProvider('startsDetectedInsideAnInvitation')]
    public function a_start_detection_cut_inside_an_invitation_opens_on_that_sentence(array $cues, array $words, array $timeline, float $original, float $expected): void
    {
        $log = $this->logWithCues($cues);
        $log->update(['audio_timeline_path' => 'service-transcripts/edge-test.classes.json']);
        Storage::disk('local')->put('service-transcripts/edge-test.classes.json', AudioTimelineFixture::json($timeline, 5000.0));
        $this->bankWindow($log, $original, $words);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => $original, 'end_time' => 4000.0]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.001);
    }

    public static function startsDetectedInsideAnInvitation(): array
    {
        $handoverCues = [
            ['start' => 2179.52, 'end' => 2182.44, 'text' => "We're going to have one more chapter read to us."],
            ['start' => 2182.58, 'end' => 2185.96, 'text' => 'And Lisa is going to do that.'],
        ];
        $handoverWords = [
            ['start' => 2178.65, 'end' => 2178.67, 'word' => ' to'],
            ['start' => 2178.67, 'end' => 2179.13, 'word' => ' change'],
            ['start' => 2179.13, 'end' => 2179.5, 'word' => ' lives.'],
            ['start' => 2179.72, 'end' => 2179.86, 'word' => " We're"],
            ['start' => 2179.86, 'end' => 2180.2, 'word' => ' going'],
            ['start' => 2180.2, 'end' => 2180.36, 'word' => ' to'],
            ['start' => 2180.36, 'end' => 2181.04, 'word' => ' have'],
            ['start' => 2181.04, 'end' => 2181.17, 'word' => ' one'],
            ['start' => 2181.17, 'end' => 2181.35, 'word' => ' more'],
            ['start' => 2181.35, 'end' => 2181.62, 'word' => ' chapter'],
            ['start' => 2181.62, 'end' => 2182.02, 'word' => ' read'],
            ['start' => 2182.02, 'end' => 2182.22, 'word' => ' to'],
            ['start' => 2182.22, 'end' => 2182.5, 'word' => ' us'],
            ['start' => 2182.58, 'end' => 2182.85, 'word' => ' and'],
            ['start' => 2182.85, 'end' => 2183.4, 'word' => ' Lisa'],
            ['start' => 2183.4, 'end' => 2183.74, 'word' => ' is'],
            ['start' => 2183.74, 'end' => 2184.64, 'word' => ' going'],
            ['start' => 2184.64, 'end' => 2184.98, 'word' => ' to'],
            ['start' => 2184.98, 'end' => 2185.19, 'word' => ' do'],
            ['start' => 2185.19, 'end' => 2185.9, 'word' => ' that.'],
        ];
        $speech = [[2100, 2300, 0.05, 0.9]];

        return [
            '1308 announcement after the window\'s quiet opening' => [[
                ['start' => 1483.38, 'end' => 1485.38, 'text' => 'And we have our prayer to the Lord.'],
                ['start' => 1509.38, 'end' => 1511.38, 'text' => 'God is prayer to the Lord.'],
                ['start' => 1511.38, 'end' => 1513.52, 'text' => "I'm starting to read at verse 2."],
            ], [
                ['start' => 1509.34, 'end' => 1509.48, 'word' => ' Colossians'],
                ['start' => 1509.48, 'end' => 1510.15, 'word' => ' chapter'],
                ['start' => 1510.15, 'end' => 1510.67, 'word' => ' 4,'],
                ['start' => 1510.67, 'end' => 1511.51, 'word' => ' starting'],
                ['start' => 1511.51, 'end' => 1511.72, 'word' => ' to'],
                ['start' => 1511.72, 'end' => 1512.14, 'word' => ' read'],
                ['start' => 1512.14, 'end' => 1512.35, 'word' => ' at'],
                ['start' => 1512.35, 'end' => 1512.87, 'word' => ' verse'],
                ['start' => 1512.87, 'end' => 1513.3, 'word' => ' 2.'],
            ], [[1400, 1600, 0.05, 0.8]], 1511.38, 1509.34],
            '1250 join opens on the preacher\'s whole handover' => [$handoverCues, $handoverWords, $speech, 2182.57, 2179.72],
            'across music it stays where detection put it' => [$handoverCues, $handoverWords, [[2100, 2300, 0.9, 0.1]], 2182.57, 2182.57],
            '1354 window opening on the song\'s last cue' => [[
                ['start' => 1177.52, 'end' => 1189.65, 'text' => 'O Lord and my Redeemer, I am the Son of the Son of the Lord'],
                ['start' => 1189.65, 'end' => 1190.52, 'text' => '.'],
                ['start' => 1190.52, 'end' => 1194.64, 'text' => "Let's turn in our Bibles now to Philippians chapter 3."],
                ['start' => 1195.40, 'end' => 1197.12, 'text' => 'Philippians chapter 3.'],
            ], [
                ['start' => 1188.78, 'end' => 1189.48, 'word' => " Let's"],
                ['start' => 1189.48, 'end' => 1190.14, 'word' => ' turn'],
                ['start' => 1190.14, 'end' => 1190.47, 'word' => ' in'],
                ['start' => 1190.47, 'end' => 1190.97, 'word' => ' our'],
                ['start' => 1190.97, 'end' => 1191.99, 'word' => ' Bibles'],
                ['start' => 1191.99, 'end' => 1192.75, 'word' => ' now'],
                ['start' => 1192.75, 'end' => 1193.13, 'word' => ' to'],
                ['start' => 1193.13, 'end' => 1193.69, 'word' => ' Philippians'],
                ['start' => 1193.69, 'end' => 1194.38, 'word' => ' chapter'],
                ['start' => 1194.38, 'end' => 1194.5, 'word' => ' 3.'],
                ['start' => 1195.4, 'end' => 1196.0, 'word' => ' Philippians'],
                ['start' => 1196.0, 'end' => 1196.6, 'word' => ' chapter'],
                ['start' => 1196.6, 'end' => 1197.1, 'word' => ' 3.'],
            ], [[1100, 1190, 0.8, 0.1], [1190, 1300, 0.05, 0.8]], 1190.52, 1194.5],
        ];
    }

    /**
     * A decode smeared over the edge says nothing about where the words were said: 932's "We" ran
     * 20 s across the sermon's start and its later words collapsed to one instant, and 1237's
     * "busy" ran 6 s across it. The start moved inward to the pause after them and dropped the
     * sermon's first sentence (operator listening, 2026-10-11).
     */
    #[Test]
    #[DataProvider('smearedStarts')]
    public function a_start_smeared_over_stays_where_the_classifier_hears_speech(array $timeline, float $expected): void
    {
        $cues = [
            ['start' => 414.68, 'end' => 415.68, 'text' => 'Amen.'],
            ['start' => 415.68, 'end' => 433.82, 'text' => 'We live on the outskirts of a very large city.'],
        ];
        $log = $this->logWithCues($cues);
        $log->update(['audio_timeline_path' => 'service-transcripts/edge-test.classes.json']);
        Storage::disk('local')->put('service-transcripts/edge-test.classes.json', AudioTimelineFixture::json($timeline, 5000.0));
        $this->bankWindow($log, 415.68, [
            ['start' => 414.35, 'end' => 434.81, 'word' => ' We'],
            ['start' => 434.81, 'end' => 434.81, 'word' => ' live'],
            ['start' => 434.81, 'end' => 434.81, 'word' => ' on'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 415.68, 'end_time' => 2000.0]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.001);
    }

    /**
     * 1275: a 30 s "Thank you." whisper heard over the next song widened the sermon end's window;
     * the largest pause after a sung "Amen." took the sermon 19 s into the song.
     */
    #[Test]
    #[DataProvider('endsIntoTheNextSong')]
    public function a_spoken_end_is_not_carried_into_music(array $timeline, float $expected): void
    {
        $cues = [
            ['start' => 4166.86, 'end' => 4169.44, 'text' => "Let's stand and sing and then Michael draws to a close."],
            ['start' => 4171.0, 'end' => 4200.98, 'text' => 'Thank you.'],
        ];
        $log = $this->logWithCues($cues);
        $log->update(['audio_timeline_path' => 'service-transcripts/edge-test.classes.json']);
        Storage::disk('local')->put('service-transcripts/edge-test.classes.json', AudioTimelineFixture::json($timeline, 5000.0));
        $this->bankWindow($log, 4180.0, [
            ['start' => 4176.0, 'end' => 4180.0, 'word' => ' Glory'],
            ['start' => 4180.2, 'end' => 4198.0, 'word' => ' to the Lamb'],
            ['start' => 4198.11, 'end' => 4199.0, 'word' => ' Amen.'],
        ]);

        $plans = app(CueSafeExtractionPlan::class);
        $plan = $plans->forSpans($log->fresh(), [['start_time' => 2146.34, 'end_time' => 4180.0]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['end_time'], 0.001);
        // The sentence check is asked about the cut the plan makes, or its answer is never found
        // (Codex review, 2026-10-13); the plan's tail comes after the check.
        $asked = app(WordPlacedEdge::class)->read($log->fresh(), app(OutputEdgeWordTimings::class)->cues($log->fresh()), 4180.0, 'end');
        $this->assertEqualsWithDelta($plan['cue_edge_widening'][0]['time'] - ($expected === 4180.0 ? 0.0 : 0.3), $asked['time'], 0.001);
    }

    public static function endsIntoTheNextSong(): array
    {
        return [
            'the song is music: the end stays' => [[[4160, 4170, 0.05, 0.8], [4170, 4210, 0.8, 0.02]], 4180.0],
            'speech goes on: the pause still places it' => [[[4160, 4210, 0.05, 0.8]], 4199.3],
        ];
    }

    /**
     * A detected musical opening is always in (D6): the pause after a decode stretched over a
     * song's start moved it later and dropped the introduction (corpus measurement, 2026-10-25).
     * Across a spoken introduction, the move stands.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  list<array{0: float, 1: float, 2: float, 3: float}>  $timeline
     */
    #[Test]
    #[DataProvider('songStartsAfterStretchedWords')]
    public function a_song_start_is_not_moved_later_across_its_musical_opening(array $cues, array $words, array $timeline, float $original, float $expected): void
    {
        $log = $this->logWithCues($cues);
        $log->update(['audio_timeline_path' => 'service-transcripts/edge-test.classes.json']);
        Storage::disk('local')->put('service-transcripts/edge-test.classes.json', AudioTimelineFixture::json($timeline, 5000.0));
        $this->bankWindow($log, $original, $words);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => $original, 'end_time' => 4900.0]], songEnds: true);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.001);
    }

    public static function songStartsAfterStretchedWords(): array
    {
        return [
            '1267 §3352: a 10.7 s "Your" over the introduction' => [
                [['start' => 1991.2, 'end' => 1992.2, 'text' => 'Of the Christ who died for me'], ['start' => 1992.2, 'end' => 2005.2, 'text' => 'Your word is good']],
                [['start' => 1991.5, 'end' => 2002.19, 'word' => ' Your'], ['start' => 2002.2, 'end' => 2003.2, 'word' => ' word'], ['start' => 2003.2, 'end' => 2004.2, 'word' => ' is'], ['start' => 2004.2, 'end' => 2005.39, 'word' => ' good,']],
                [[1980, 1990, 0.5, 0.01], [1990, 2010, 0.8, 0.01]], 1992.2, 1992.2,
            ],
            '1267 §3353: a ruled-right start kept from moving 1 s' => [
                [['start' => 2233.3, 'end' => 2241.9, 'text' => 'For more.'], ['start' => 2241.9, 'end' => 2250.0, 'text' => 'Thank you.']],
                [['start' => 2232.45, 'end' => 2238.32, 'word' => ' Thank'], ['start' => 2240.51, 'end' => 2242.89, 'word' => ' you.']],
                [[2230, 2235, 0.58, 0.01], [2235, 2240, 0.22, 0.02], [2240, 2260, 0.85, 0.01]], 2241.9, 2241.9,
            ],
            '1275 §3451: a music marker over the introduction' => [
                [['start' => 4171.0, 'end' => 4200.98, 'text' => 'Thank you.']],
                [['start' => 4172.01, 'end' => 4184.0, 'word' => 'music*'], ['start' => 4184.1, 'end' => 4188.98, 'word' => ' Thank']],
                [[4170, 4175, 0.55, 0.07], [4175, 4180, 0.02, 0.01], [4180, 4195, 0.72, 0.0]], 4180.0, 4180.0,
            ],
            '1252 §3156: a spoken introduction is still left out' => [
                [['start' => 1055.48, 'end' => 1058.94, 'text' => "Let's stand and sing from the breaking of the dawn."], ['start' => 1058.94, 'end' => 1079.91, 'text' => 'From the breaking of the dawn to the setting of the sun, I']],
                [['start' => 1057.02, 'end' => 1057.56, 'word' => ' breaking'], ['start' => 1057.56, 'end' => 1057.79, 'word' => ' of'], ['start' => 1057.84, 'end' => 1058.58, 'word' => ' the'], ['start' => 1058.58, 'end' => 1060.4, 'word' => ' dawn'], ['start' => 1071.03, 'end' => 1080.9, 'word' => ' oh']],
                [[1045, 1060, 0.01, 0.78], [1060, 1075, 0.72, 0.01]], 1058.94, 1060.4,
            ],
            '1180 §165012: a spoken introduction over the band playing in is still left out' => [
                [['start' => 1808.5, 'end' => 1810.0, 'text' => "Let's stand and sing."], ['start' => 1810.0, 'end' => 1820.0, 'text' => 'O worship the King']],
                [['start' => 1808.6, 'end' => 1808.9, 'word' => " Let's"], ['start' => 1808.9, 'end' => 1809.3, 'word' => ' stand'], ['start' => 1809.3, 'end' => 1809.85, 'word' => ' and'], ['start' => 1809.85, 'end' => 1810.32, 'word' => ' sing.']],
                [[1805, 1810, 0.01, 0.86], [1810, 1815, 0.57, 0.63], [1815, 1830, 0.58, 0.02]], 1810.0, 1810.32,
            ],
            '1200 §2509: a start detected in the spoken title moves to the cut heard as right' => [
                [['start' => 308.7, 'end' => 310.46, 'text' => 'I will give thanks to you.'], ['start' => 310.46, 'end' => 320.0, 'text' => 'I will give thanks to you, my God']],
                [['start' => 307.84, 'end' => 307.97, 'word' => " Let's"], ['start' => 307.97, 'end' => 308.24, 'word' => ' stand'], ['start' => 308.24, 'end' => 308.4, 'word' => ' and'], ['start' => 308.4, 'end' => 308.79, 'word' => ' sing.'], ['start' => 308.79, 'end' => 308.84, 'word' => ' I'], ['start' => 308.84, 'end' => 309.03, 'word' => ' will'], ['start' => 309.03, 'end' => 309.26, 'word' => ' give'], ['start' => 309.26, 'end' => 309.75, 'word' => ' thanks'], ['start' => 309.75, 'end' => 309.94, 'word' => ' to'], ['start' => 309.94, 'end' => 310.48, 'word' => ' you.']],
                [[300, 310, 0.05, 0.7], [310, 315, 0.63, 0.47], [315, 330, 0.59, 0.02]], 309.58, 310.48,
            ],
        ];
    }

    /**
     * The Amen that closes the item before is never where the next one opens, whoever says it: the round opened
     * 982's reading on a 5 s smear of the prayer's "amen", and 991's talk and 1321's reading on the prayer's "Amen."
     * (defect-fix plan F4, 10-30; 982's executed start after it was heard right).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     */
    #[Test]
    #[DataProvider('startsAfterAClosingAmen')]
    public function a_spoken_start_does_not_open_on_the_closing_amen_before_it(array $cues, array $words, float $original, float $expected): void
    {
        $log = $this->logWithCues($cues);
        $this->bankWindow($log, $original, $words);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => $original, 'end_time' => 4900.0]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.001);
    }

    /**
     * Opening sentences that only thank or invite a reader are left out where a pause follows them (K22). Keep a passage
     * introduction unless the reader repeats the complete reference after a long pause.
     *
     * @param  list<array{float, float, string}>  $lines
     */
    #[Test]
    #[DataProvider('readingHandovers')]
    public function a_reading_can_leave_the_handover_with_the_previous_item(array $lines, bool $moves, float $quietUntil = 3015.0): void
    {
        $log = $this->logWithCues(array_map(static fn (array $line): array => ['start' => $line[0], 'end' => $line[1], 'text' => $line[2]], $lines));
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::BibleReading, 'start_time' => 3000.0, 'end_time' => 3100.0]);
        $this->withLevels($log, [[3014.0, $quietUntil, -65.0]]);
        $this->bankStart($log, 3000.0, [['start' => 3000.0, 'end' => 3000.4, 'word' => ' Well,'], ['start' => 3000.4, 'end' => 3000.9, 'word' => ' so']]);
        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 3000.0, 'end_time' => 3100.0]]);

        $trail = json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR);
        self::assertSame($moves, in_array('after_handover', array_column($plan['cue_edge_widening'], 'reason'), true), $trail);
        $moves
            ? self::assertEqualsWithDelta(3014.5, $plan['segments'][0]['start_time'], 0.11, $trail)
            : self::assertLessThanOrEqual(3000.0, $plan['segments'][0]['start_time'], $trail);
    }

    /** @return array<string, array{0: list<array{float, float, string}>, 1: bool, 2?: float}> */
    public static function readingHandovers(): array
    {
        $reading = [3015.0, 3020.0, 'This is how the birth of Jesus the Messiah came about.'];
        $opening = static fn (string ...$lines): array => [...array_map(
            static fn (int $i, string $line): array => [3000.0 + 2 * $i, 3002.0 + 2 * $i, $line], array_keys($lines), $lines,
        ), $reading];

        return [
            '1329 reader repeats the whole range across cues' => [[
                [3000.0, 3002.0, 'Joanne is going to come and do our Bible reading.'],
                [3002.0, 3005.0, "It's from Luke chapter 24, verses 1 to 12. Luke chapter 24, verses 1 to 12."],
                [3015.0, 3017.0, 'Okay, so Luke chapter 24,'],
                [3017.0, 3020.0, 'verses 1 to 12.'],
            ], true],
            'chapter repeated without chapter label' => [[
                [3000.0, 3003.0, 'Lisa is going to read Job chapter 31.'],
                [3015.0, 3020.0, 'Job 31.'],
            ], true],
            '1250 first reading names the same book twice' => [[
                [3000.0, 3004.0, "And we're going to have the first of three readings from the book of Job. Naomi Fernando is going to come and do the first reading, is that right? Job chapter 29."],
                [3015.0, 3020.0, 'Job chapter 29.'],
            ], true],
            '1272 book and chapter in separate clauses' => [[
                [3000.0, 3004.0, "Lisa is going to continue reading for the book of Job, and she's going to read chapter 5 to us."],
                [3015.0, 3020.0, 'Job chapter 5.'],
            ], true],
            'another book in a separate clause' => [[
                [3000.0, 3004.0, 'Lisa is going to read from the book of Job. John chapter 5.'],
                [3015.0, 3020.0, 'John chapter 5.'],
            ], false],
            '1250 reference after the handover' => [[
                [3000.0, 3004.0, "We're going to have one more chapter read to us. And Lisa is going to do that. Job chapter 31."],
                [3015.0, 3020.0, 'Job 31.'],
            ], true],
            'reader gives the first verse as well' => [[
                [3000.0, 3003.0, "I've asked Dennis to do the Bible reading, which is from John chapter 15."],
                [3015.0, 3020.0, 'This is John chapter 15, verse 1.'],
            ], true],
            'reader does not repeat a second reference' => [[
                [3000.0, 3003.0, 'Lisa is going to read Job chapter 31 and Psalm 2.'],
                [3015.0, 3020.0, 'Job chapter 31.'],
            ], false],
            'reader mentions the passage only in passing' => [[
                [3000.0, 3003.0, 'Lisa is going to read Job chapter 31.'],
                [3015.0, 3020.0, 'Before we turn to Job chapter 31, let us pray.'],
            ], false],
            'reader omits the last verse' => [[
                [3000.0, 3003.0, 'Lisa is going to read Luke chapter 24, verses 1 to 12.'],
                [3015.0, 3020.0, 'Luke 24 verse 1.'],
            ], false],
            'different numbered book' => [[
                [3000.0, 3003.0, 'Lisa is going to read 1 Peter chapter 2.'],
                [3015.0, 3020.0, '2 Peter chapter 2.'],
            ], false],
            'reader omits a chapter' => [[
                [3000.0, 3003.0, 'Sue is going to read Genesis chapter 1 and 2.'],
                [3015.0, 3020.0, 'Genesis 1, verse 26.'],
            ], false],
            'explanation stays even with a repeat' => [[
                [3000.0, 3003.0, 'Lisa is going to read Job chapter 31 about justice.'],
                [3015.0, 3020.0, 'Job chapter 31.'],
            ], false],
            'a short pause before a repeat' => [[
                [3000.0, 3013.0, 'Lisa is going to read Job chapter 31.'],
                [3015.0, 3020.0, 'Job chapter 31.'],
            ], false],
            '1295 missing stop before the reader names Matthew' => [[
                [3000.0, 3004.0, "I've asked Owen if he will please to come and bring the Bible reading to us thank you"],
                [3015.0, 3020.0, 'The Bible reading today is from Matthew chapter 6.'],
            ], true],
            '1306 Peter invited without a stop' => [[
                [2995.0, 3000.74, 'Which never has happened in me'],
                [3000.13, 3001.5, 'Good Please be seated'],
                [3002.0, 3009.3, "And I've asked Peter this morning if he will please So Peter Claridge to come and do the Bible reading for us Thank you Peter"],
                [3015.0, 3020.0, 'We have two readings, both on the same page.'],
            ], true],
            'no stop before a continuation naming the passage' => [$opening("I've asked Owen to do the reading", 'from Matthew chapter 6.'), false],
            'an invitation and thanks' => [$opening("I've asked John to come and do the Bible reading this morning.", 'Thank you, John.'), true],
            'an aside in the invitation' => [$opening("Well, I didn't want to let Dennis off the hook,", "so I've asked him to come and do the Bible reading.", 'Thank you, Dennis.'), true],
            'thanks to the last person first' => [$opening('Thank you Laurie.', 'Jade is going to come up to the front now and read', "from God's word to us.", 'Thank you Jade.'), true],
            'the reading announced, then handed over' => [$opening("Well, let's have our Bible reading now.", "And I'm going to ask Ruth to come up and read that for us. Thank you."), true],
            'a reader named like a book' => [$opening("Well, we're going to have our Bible reading now, and Peter is going to come and do that for us.", 'Thank you, Peter.'), true],
            'the last word before it touching the start' => [[[2998.0, 3000.04, 'Amen.'], ...$opening("I've asked John to come and do the Bible reading.", 'Thank you, John.')], true],
            'thanks alone' => [$opening('Thank you, Andrew.'), true],
            'a pronoun for the reader' => [$opening("I've asked Sue to come and do the Bible reading.", "And she's going to do that. Thank you, Sue."), true],
            'an unnamed thank you alone' => [$opening('Thank you.'), false],
            'an announcement alone' => [$opening("Well, let's have our Bible reading now."), false],
            'the passage in the invitation' => [$opening("I've asked John to come and do the Bible reading, which is from Matthew chapter 1.", 'Thank you, John.'), false],
            'a book named with no chapter' => [$opening("I've asked John to come and read Galatians for us.", 'Thank you, John.'), false],
            'the passage in a second invitation' => [$opening('Dave is going to come and bring our Bible reading to us.', "And he's going to read from Job chapter 23.", 'Thank you, Dave.'), false],
            'a remark about the passage' => [$opening('This is about grace.', "I've asked John to do the Bible reading.", 'Thank you, John.'), false],
            'the preacher, not a reader' => [$opening("Mark's going to come and preach in a minute."), false],
            'the preacher, then the speaker reading' => [$opening("While Mark is going to come and preach in a minute, I'm going to do a reading beforehand."), false],
            "Let's, not a reader called Let" => [$opening("Let's start with a short Bible reading."), false],
            'God, not a reader' => [$opening('God is going to do that for us.'), false],
            'no pause in the sound' => [$opening("I've asked John to come and do the Bible reading.", 'Thank you, John.'), false, 3014.1],
        ];
    }

    #[Test]
    public function a_handover_running_straight_into_the_reading_is_kept(): void
    {
        $log = $this->logWithCues([
            ['start' => 3000.0, 'end' => 3001.0, 'text' => 'Thank you, Peter.'],
            ['start' => 3001.1, 'end' => 3007.0, 'text' => "Let's turn in our Bibles to Luke"],
        ]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::BibleReading, 'start_time' => 3000.0, 'end_time' => 3100.0]);
        $this->withLevels($log, [[3000.7, 3001.1, -65.0]]);
        $this->bankStart($log, 3000.0, [['start' => 3000.0, 'end' => 3000.4, 'word' => ' Thank'], ['start' => 3000.4, 'end' => 3000.6, 'word' => ' you,']]);
        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 3000.0, 'end_time' => 3100.0]]);

        self::assertNotContains('after_handover', array_column($plan['cue_edge_widening'], 'reason'));
    }

    #[Test]
    #[DataProvider('thanksBeforeReading')]
    public function thanks_before_a_reading_in_one_cue_require_a_break_before_the_passage_announcement(float $level, bool $moves): void
    {
        $log = $this->logWithCues([['start' => 3000.0, 'end' => 3005.0, 'text' => "Thank you, John. I'm going to read Psalm 1."]]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::BibleReading, 'start_time' => 3000.0, 'end_time' => 3100.0]);
        $this->withLevels($log, [[3001.0, 3001.4, $level]]);
        $this->bankStart($log, 3000.0, [
            ['start' => 3000.0, 'end' => 3000.3, 'word' => ' Thank'],
            ['start' => 3000.3, 'end' => 3000.5, 'word' => ' you'],
            ['start' => 3000.5, 'end' => 3001.0, 'word' => ' John.'],
            ['start' => 3001.4, 'end' => 3002.0, 'word' => " I'm"],
            ['start' => 3002.0, 'end' => 3002.3, 'word' => ' going'],
            ['start' => 3002.3, 'end' => 3002.6, 'word' => ' to'],
            ['start' => 3002.6, 'end' => 3003.0, 'word' => ' read'],
            ['start' => 3003.0, 'end' => 3003.5, 'word' => ' Psalm'],
        ]);
        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 3000.0, 'end_time' => 3100.0]]);

        if ($moves) {
            self::assertGreaterThanOrEqual(3001.0, $plan['segments'][0]['start_time']);
            self::assertLessThan(3001.4, $plan['segments'][0]['start_time']);
        } else {
            self::assertLessThanOrEqual(3000.0, $plan['segments'][0]['start_time']);
        }
    }

    /** @return array<string, array{float, bool}> */
    public static function thanksBeforeReading(): array
    {
        return ['a clear break' => [-60.0, true], 'continuous speech' => [-30.0, false]];
    }

    /**
     * The second Amen is taken out where it is still heard after the start (948). A start already in the quiet after it
     * keeps the reader's breath (1221).
     *
     * @param  array{float, float, float}  $quiet
     */
    #[Test]
    #[DataProvider('secondAmens')]
    public function a_second_amen_is_not_pulled_back_into_the_reading_by_the_lead_in(array $quiet, bool $moves): void
    {
        $log = $this->logWithCues([
            ['start' => 2994.08, 'end' => 2999.92, 'text' => "And we ask these things in Jesus' name. Amen. Amen. Let's"],
            ['start' => 2999.92, 'end' => 3002.22, 'text' => 'turn in our Bibles once again to Matthew'],
        ]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::BibleReading, 'start_time' => 2999.92, 'end_time' => 4200.0]);
        $this->withLevels($log, [$quiet]);
        $tail = [
            ['start' => 2999.4, 'end' => 2999.51, 'word' => ' in'],
            ['start' => 2999.51, 'end' => 2999.97, 'word' => ' our'],
            ['start' => 2999.97, 'end' => 3000.92, 'word' => ' Bibles'],
        ];
        $this->bankStart($log, 2999.92, [
            ['start' => 2997.35, 'end' => 2997.84, 'word' => ' Amen.'],
            ['start' => 2999.26, 'end' => 2999.26, 'word' => " Let's"],
            ['start' => 2999.26, 'end' => 2999.26, 'word' => ' turn'],
            ...$tail,
        ], [
            ['start' => 2996.93, 'end' => 2997.98, 'word' => ' Amen'],
            ['start' => 2998.14, 'end' => 2998.7, 'word' => " Let's"],
            ['start' => 2999.03, 'end' => 2999.36, 'word' => ' turn'],
            ...$tail,
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2999.92, 'end_time' => 4200.0]]);

        $trail = json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR);
        $start = $plan['segments'][0]['start_time'];
        $this->assertSame($moves, in_array('after_handover', array_column($plan['cue_edge_widening'], 'reason'), true), $trail);
        $moves ? $this->assertEqualsWithDelta(2999.6, $start, 0.01, $trail) : $this->assertLessThan(2998.2, $start, $trail);
    }

    /** @return array<string, array{array{float, float, float}, bool}> */
    public static function secondAmens(): array
    {
        return [
            'still heard after the start' => [[2998.8, 2999.6, -60.0], true],
            'already over at the start' => [[2997.5, 2999.6, -60.0], false],
        ];
    }

    #[Test]
    #[DataProvider('splitOpeningEvidence')]
    public function a_sentence_split_across_two_cues_can_start_in_the_quiet_between_stretched_words(float $level, string $opening, float $expected): void
    {
        $log = $this->logWithCues([
            ['start' => 2983.0, 'end' => 3000.0, 'text' => 'Over the last few weeks I wanted'],
            ['start' => 3000.0, 'end' => 3003.0, 'text' => 'to come up and share a little testimony.'],
        ]);
        $this->withLevels($log, [[2989.0, 2994.0, $level]]);
        $words = [
            ['start' => 2982.5, 'end' => 2987.0, 'word' => $opening],
            ['start' => 2987.0, 'end' => 2989.5, 'word' => ' the'],
            ['start' => 2992.0, 'end' => 2996.0, 'word' => ' last'],
        ];
        foreach (explode(' ', 'few weeks I wanted to come up and share a little testimony.') as $i => $word) {
            $words[] = ['start' => 2996.0 + $i * 0.65, 'end' => 2996.6 + $i * 0.65, 'word' => ' '.$word];
        }
        $this->bankStart($log, 3000.0, $words, [
            ['start' => 2985.0, 'end' => 2997.0, 'word' => ' Thank'],
            ['start' => 2997.0, 'end' => 3004.0, 'word' => ' you.'],
        ]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 3000.0, 'end_time' => 4200.0]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.01, json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{float, string, float}> */
    public static function splitOpeningEvidence(): array
    {
        return [
            '1314: the whole sentence agrees and the gap is quiet' => [-60.0, ' Over', 2992.0],
            'another sound fills the gap' => [-25.0, ' Over', 3003.75],
            'the first words disagree' => [-60.0, ' Before', 3003.75],
            'the existing dead feed trim still applies' => [-150.0, ' Over', 2993.7],
        ];
    }

    /**
     * A decode that draws its first word over an empty room and stacks the rest at one instant has no times to go by: four
     * sermons opened on up to 19 s of nothing (1202, 18421, 18431 and 1165). The sound says where the speaker begins.
     */
    #[Test]
    #[TestWith([[[2985.0, 3014.6, -60.0]], 3014.1], 'an empty room, then the speaker')]
    #[TestWith([[[2985.0, 3040.0, -60.0]], 3000.0], 'nothing loud enough to be the speaker')]
    public function a_start_whose_words_are_all_stacked_after_an_empty_room_opens_where_the_speaker_is_heard(array $levels, float $expected): void
    {
        $log = $this->logWithCues([['start' => 3000.0, 'end' => 3022.9, 'text' => 'A friend of mine in ministry told me a little while ago']]);
        $this->withLevels($log, $levels);
        $words = [['start' => 3000.01, 'end' => 3023.85, 'word' => ' A'],
            ...array_map(static fn (string $word): array => ['start' => 3023.85, 'end' => 3023.85, 'word' => $word], [' friend', ' of', ' mine', ' in', ' ministry', ' told'])];
        $this->bankStart($log, 3000.0, $words);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 3000.0, 'end_time' => 4200.0]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.11, json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    /**
     * One word decoded across the start says nothing of where the speech begins, so the sound does (operator, 25
     * December). 15 November's sermon opened on "some very familiar verses", its first 5 s all timed as " This"; that
     * morning's family talk opened on the end of a name called from across the room.
     *
     * @param  list<array{start: float, end: float, word: string}>  $atTheCue
     * @param  list<array{start: float, end: float, word: string}>  $leadIn
     * @param  list<array{0: float, 1: float, 2: float|null}>  $stretches
     */
    #[Test]
    #[DataProvider('startsUnderOneStretchedWord')]
    public function a_start_under_one_stretched_word_opens_where_the_speech_begins(array $atTheCue, array $leadIn, array $stretches, float $expected): void
    {
        $log = $this->logWithCues([['start' => 2970.0, 'end' => 2999.98, 'text' => 'Thank you.'], ['start' => 3000.0, 'end' => 3004.0, 'text' => 'familiar verses from the letter to the']]);
        $this->withLevels($log, $stretches);
        $this->bankStart($log, 3000.0, $atTheCue, $leadIn);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 3000.0, 'end_time' => 4200.0]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.11, json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<array{0: float, 1: float, 2: float|null}>, 3: float}> */
    public static function startsUnderOneStretchedWord(): array
    {
        $calledOut = [['start' => 2996.55, 'end' => 2997.06, 'word' => ' Amen'], ['start' => 2997.2, 'end' => 3000.5, 'word' => ' Gareth'],
            ['start' => 3000.7, 'end' => 3001.35, 'word' => ' well'], ['start' => 3001.35, 'end' => 3001.8, 'word' => ' we'], ['start' => 3001.8, 'end' => 3002.6, 'word' => ' come']];
        $quietAround = static fn (float $level): array => [[2997.0, 2999.9, null], [2999.9, 3000.4, $level], [3000.4, 3002.0, null], [3002.0, 3010.0, -20.0]];

        $atCue = [['start' => 2999.34, 'end' => 2999.52, 'word' => ' very'], ['start' => 2999.69, 'end' => 3000.38, 'word' => ' familiar'], ['start' => 3000.38, 'end' => 3000.9, 'word' => ' verses'],
            ['start' => 3000.9, 'end' => 3001.4, 'word' => ' from'], ['start' => 3001.4, 'end' => 3002.2, 'word' => ' the'], ['start' => 3002.2, 'end' => 3003.1, 'word' => ' letter'], ['start' => 3003.1, 'end' => 3003.5, 'word' => ' to'], ['start' => 3003.5, 'end' => 3004.0, 'word' => ' the']];

        return [
            'the first timestamp starts 1.01 seconds before the only sound' => [
                $atCue,
                [['start' => 2993.99, 'end' => 3004.9, 'word' => ' This'], ...array_map(static fn (string $word): array => ['start' => 3004.9, 'end' => 3004.9, 'word' => $word], [' morning,', ' we', ' will', ' be', ' looking', ' at'])], [[2985.0, 2995.0, null]], 2994.5,
            ],
            '32790 §504727: the speech was already running' => [
                $atCue,
                [['start' => 2994.86, 'end' => 3004.9, 'word' => ' This'], ...array_map(static fn (string $word): array => ['start' => 3004.9, 'end' => 3004.9, 'word' => $word], [' morning,', ' we', ' will', ' be', ' looking', ' at'])], [[2985.0, 2995.0, null]], 2994.5,
            ],
            '32790 §504723: a name called from across the room, a pause, then the talk' => [[], $calledOut, $quietAround(-40.0), 3001.5],
            'the talk after a wait longer than five seconds' => [
                [], [...array_slice($calledOut, 0, 2), ['start' => 3007.7, 'end' => 3008.3, 'word' => ' well'], ['start' => 3008.3, 'end' => 3008.8, 'word' => ' we'], ['start' => 3008.8, 'end' => 3009.6, 'word' => ' come']],
                [[2997.0, 2999.9, null], [2999.9, 3000.4, -40.0], [3000.4, 3009.0, null], [3009.0, 3020.0, -20.0]], 3008.5,
            ],
            '1254: a faint sound of more than a second, all inside the one stretched word' => [
                [], [['start' => 2996.55, 'end' => 2997.06, 'word' => ' Amen'], ['start' => 2997.2, 'end' => 3003.9, 'word' => ' One'], ['start' => 3003.9, 'end' => 3004.2, 'word' => ' of'], ['start' => 3004.2, 'end' => 3004.6, 'word' => ' the'], ['start' => 3004.6, 'end' => 3005.2, 'word' => ' things']],
                [[2997.0, 2999.9, null], [2999.9, 3001.4, -40.0], [3001.4, 3003.2, null], [3003.2, 3012.0, -20.0]], 3002.7,
            ],
            '1218: a whole quiet sentence decoded as one word is speech, however much louder the next' => [
                [], [['start' => 2996.55, 'end' => 2997.06, 'word' => ' you.'], ['start' => 2997.2, 'end' => 3005.9, 'word' => ' What'], ['start' => 3005.9, 'end' => 3006.2, 'word' => ' is'], ['start' => 3006.2, 'end' => 3006.6, 'word' => ' a'], ['start' => 3006.6, 'end' => 3007.2, 'word' => ' Christian']],
                [[2997.0, 3000.8, null], [3000.8, 3003.2, -33.0], [3003.2, 3004.5, null], [3004.5, 3012.0, -15.0]], 3000.3,
            ],
            '1341: a faint sound that runs on past the stretched word has other words in it' => [
                [], [['start' => 2996.55, 'end' => 2997.06, 'word' => ' Amen'], ['start' => 2999.0, 'end' => 3000.4, 'word' => ' have'], ['start' => 3000.4, 'end' => 3000.8, 'word' => ' a'], ['start' => 3000.8, 'end' => 3001.2, 'word' => ' reading'], ['start' => 3003.2, 'end' => 3003.7, 'word' => ' Good']],
                [[2997.0, 2999.6, null], [2999.6, 3000.9, -40.0], [3000.9, 3003.0, null], [3003.0, 3012.0, -20.0]], 3000.0,
            ],
            "a pause after a word as loud as the rest is the speaker's own" => [[], $calledOut, $quietAround(-25.0), 3000.0],
        ];
    }

    /**
     * F4 where the words are badly timed: the decoder places the next item's first words in the quiet after the Amen,
     * so the start by words still opens on it. The sound shows the quiet, and the part begins as it ends (operator
     * listening, "Talk Edges Check", 11-26: all three ruled as opening with the prayer's end).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  list<array{0: float, 1: float, 2: float|null}>  $quiet
     */
    #[Test]
    #[DataProvider('startsAfterAnAmenAndQuiet')]
    public function a_spoken_start_waits_for_the_sound_to_resume_after_a_closing_amen(array $cues, array $words, array $quiet, float $original, float $expected): void
    {
        $log = $this->logWithCues($cues);
        $this->withLevels($log, $quiet);
        $this->bankStart($log, $original, $words);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => $original, 'end_time' => 4200.0]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.11);
    }

    public static function startsAfterAnAmenAndQuiet(): array
    {
        return [
            '1362 §4704: the talk\'s words decoded into 3.5 s of quiet after the Amen' => [
                [['start' => 2467.0, 'end' => 2469.48, 'text' => 'And we pray these things in Jesus\' name and for his sake'], ['start' => 2469.48, 'end' => 2471.44, 'text' => 'and glory. Amen.'], ['start' => 2471.44, 'end' => 2471.66, 'text' => 'Amen.'], ['start' => 2476.24, 'end' => 2481.5, 'text' => 'Well, as a family, we\'ve been on holiday recently,']],
                [['start' => 2469.93, 'end' => 2470.1, 'word' => ' and'], ['start' => 2470.1, 'end' => 2470.89, 'word' => ' glory.'], ['start' => 2470.89, 'end' => 2471.6, 'word' => ' Amen.'], ['start' => 2471.6, 'end' => 2472.32, 'word' => ' Well'], ['start' => 2472.88, 'end' => 2472.98, 'word' => ' as'], ['start' => 2472.98, 'end' => 2473.21, 'word' => ' a'], ['start' => 2473.21, 'end' => 2474.51, 'word' => ' family'], ['start' => 2474.55, 'end' => 2475.75, 'word' => ' we\'ve'], ['start' => 2475.75, 'end' => 2476.67, 'word' => ' been']],
                [[2470.4, 2471.1, null], [2471.8, 2475.3, null]], 2476.239, 2474.8,
            ],
            '1366 §4569: a start already before "Well" carried back into the Amen' => [
                [['start' => 2539.86, 'end' => 2543.0, 'text' => 'And we ask these things in Jesus\' name and for his sake.'], ['start' => 2543.7, 'end' => 2544.12, 'text' => 'Amen.'], ['start' => 2546.98, 'end' => 2551.66, 'text' => 'Well, what is the church likened to in the Bible?']],
                [['start' => 2542.97, 'end' => 2543.05, 'word' => ' his'], ['start' => 2543.05, 'end' => 2543.6, 'word' => ' sake.'], ['start' => 2543.6, 'end' => 2544.26, 'word' => ' Amen.'], ['start' => 2544.26, 'end' => 2544.98, 'word' => ' Well'], ['start' => 2545.24, 'end' => 2545.7, 'word' => ' what'], ['start' => 2545.7, 'end' => 2546.06, 'word' => ' is'], ['start' => 2546.06, 'end' => 2546.6, 'word' => ' the'], ['start' => 2546.6, 'end' => 2547.62, 'word' => ' church']],
                [[2544.4, 2546.2, null]], 2546.98, 2545.7,
            ],
            '18424 §335949: the prayer\'s "amen" read as the talk\'s first word' => [
                [['start' => 2883.66, 'end' => 2885.64, 'text' => 'We ask these things in his name.'], ['start' => 2886.54, 'end' => 2886.96, 'text' => 'Amen.'], ['start' => 2887.98, 'end' => 2888.46, 'text' => 'Amen.'], ['start' => 2889.14, 'end' => 2892.4, 'text' => 'Can we have the first slide, please, up on the screen?']],
                [['start' => 2884.89, 'end' => 2885.19, 'word' => ' his'], ['start' => 2885.19, 'end' => 2885.27, 'word' => ' name'], ['start' => 2885.78, 'end' => 2887.01, 'word' => ' amen'], ['start' => 2887.01, 'end' => 2888.52, 'word' => ' amen'], ['start' => 2888.52, 'end' => 2888.78, 'word' => ' can'], ['start' => 2888.78, 'end' => 2888.95, 'word' => ' we'], ['start' => 2888.95, 'end' => 2889.3, 'word' => ' have'], ['start' => 2889.3, 'end' => 2889.56, 'word' => ' the']],
                [[2886.9, 2889.2, null]], 2889.14, 2888.7,
            ],
        ];
    }

    /**
     * Decoded word ends run early: 1244's sermon opened on the "-ing" of "this morning.", decoded to 997.04 and
     * sounding to 997.12 (operator, 2026-12-22: "Fix this kind before publishing"). A spoken start placed on the
     * end of the word it drops waits for that word's first quiet, as a song start does.
     *
     * @param  list<array{start: float, end: float, word: string}>  $next  What the decode heard after "morning."
     * @param  list<array{0: float, 1: float, 2: float|null}>  $stretches
     */
    #[Test]
    #[DataProvider('droppedWordTailsBeforeASpokenStart')]
    public function a_spoken_start_waits_for_the_dropped_word_before_it_to_stop_sounding(array $next, array $stretches, float $expected, float $original = 2996.1): void
    {
        $evidence = app(OutputEdgeWordTimings::class);
        $log = $this->logWithCues([['start' => 2992.4, 'end' => 2996.1, 'text' => "Well, we're going to turn to our Bible reading for this"], ['start' => 2996.1, 'end' => 2997.0, 'text' => 'morning.']]);
        $this->withLevels($log, $stretches);
        $words = [['start' => 2991.4, 'end' => 2992.4, 'word' => ' Amen.'], ['start' => 2992.4, 'end' => 2993.4, 'word' => " Well, we're"], ['start' => 2993.4, 'end' => 2994.6, 'word' => ' going to turn'],
            ['start' => 2994.6, 'end' => 2996.1, 'word' => ' to our Bible reading for this'], ['start' => 2996.1, 'end' => 2997.0, 'word' => ' morning.'], ...$next];
        $identity = $evidence->identity($log, $evidence->timingWindow($evidence->cues($log), $original, 5000.0));
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'words' => $words, 'compute_seconds' => 1.0]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => $original, 'end_time' => 4200.0]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.001, json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    public static function droppedWordTailsBeforeASpokenStart(): array
    {
        // "morning." is decoded to 2997.0 and its window to 2998.0; outside the stretches the level is −30 dB.
        return [
            'the word sounds on past its decoded end (1244)' => [[], [[2997.2, 2997.9, -60.0]], 2997.2],
            'a short pause the decode also heard (1302)' => [[['start' => 2997.5, 'end' => 2997.8, 'word' => " that's"]], [[2997.2, 2997.5, -60.0]], 2997.2],
            'the word is quiet at its decoded end' => [[], [[2997.0, 2997.9, -60.0]], 2997.0],
            'a dip between syllables is not its end' => [[], [[2997.2, 2997.3, -60.0], [2997.5, 2997.9, -60.0]], 2997.5],
            'the sound runs on' => [[], [], 2997.0],
            'no pause decoded: the sound may be the next word\'s (18433\'s "Will | you")' => [[['start' => 2997.0, 'end' => 2997.2, 'word' => ' and'], ['start' => 2997.2, 'end' => 2998.0, 'word' => ' I']], [[2997.2, 2997.5, -60.0]], 2997.0, 2997.0],
        ];
    }

    /**
     * 1233's handover (operator, 11-06): the timing decode stopped at "that.", inside a cue that goes on with "Thank you,
     * Tobias.", so the reading opened on the thanks. The wide decode heard them, and the reading starts after them.
     */
    #[Test]
    #[TestWith([true, 2999.0])]
    #[TestWith([false, 2994.0])]
    public function a_spoken_start_goes_past_a_sentence_only_the_wide_decode_heard(bool $wideHeardIt, float $expected): void
    {
        $log = $this->logWithCues([['start' => 2990.0, 'end' => 2996.5, 'text' => 'I would love that. Thank you, Tobias.'], ['start' => 2999.0, 'end' => 3004.0, 'text' => 'So our scripture reading this morning is from Luke.']]);
        $this->withLevels($log, [[2993.0, 2994.0, -60.0], [2996.5, 2999.0, -60.0]]);
        $heard = [['start' => 2990.0, 'end' => 2991.0, 'word' => ' I'], ['start' => 2991.0, 'end' => 2992.0, 'word' => ' would love'], ['start' => 2992.0, 'end' => 2993.0, 'word' => ' that.']];
        $this->bankWindow($log, 2994.0, $wideHeardIt ? [...$heard, ['start' => 2994.0, 'end' => 2995.0, 'word' => ' Thank you,'], ['start' => 2995.0, 'end' => 2996.5, 'word' => ' Tobias.'], ['start' => 2999.0, 'end' => 2999.4, 'word' => ' So'], ['start' => 2999.4, 'end' => 3000.0, 'word' => ' our']] : $heard);
        $this->bankStart($log, 2994.0, $heard);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2994.0, 'end_time' => 4200.0]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.001, json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    /**
     * Waiting for the dropped word to stop must not look like a cue the cut skipped: 1005's talk starts after "Please be
     * seated." (its cue ends 0.08 s after the decoded word), and waiting past the cue's end had the whole line put back.
     */
    #[Test]
    public function a_spoken_start_that_waits_for_the_dropped_word_does_not_recover_its_cue(): void
    {
        $evidence = app(OutputEdgeWordTimings::class);
        $log = $this->logWithCues([['start' => 2986.3, 'end' => 2987.3, 'text' => 'Please be seated.'], ['start' => 2995.0, 'end' => 2999.0, 'text' => "Right, I think we'll go."]]);
        $this->withLevels($log, [[2980.0, 2986.3, -60.0], [2987.4, 2994.9, -60.0]]);
        $words = [['start' => 2986.3, 'end' => 2986.5, 'word' => ' Please'], ['start' => 2986.5, 'end' => 2986.6, 'word' => ' be'], ['start' => 2986.6, 'end' => 2987.2, 'word' => ' seated.']];
        $identity = $evidence->identity($log, $evidence->timingWindow($evidence->cues($log), 2986.6, 5000.0));
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'words' => $words, 'compute_seconds' => 1.0]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2986.6, 'end_time' => 4200.0]]);

        $this->assertEqualsWithDelta(2987.4, $plan['segments'][0]['start_time'], 0.001, json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    /**
     * Openings the 22 December listening audit heard start on the item before them, each from its run's own cues and
     * decodes (shifted by whole seconds where levels are needed).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words  The timing decode
     * @param  list<array{start: float, end: float, word: string}>  $leadIn
     * @param  list<array{0: float, 1: float, 2: float|null}>  $stretches
     */
    #[Test]
    #[DataProvider('startsOnTheItemBefore')]
    public function a_spoken_start_does_not_open_on_the_item_before_it(array $cues, array $words, array $leadIn, array $stretches, float $original, float $from, float $to): void
    {
        $evidence = app(OutputEdgeWordTimings::class);
        $log = $this->logWithCues($cues);
        if ($stretches !== []) {
            $this->withLevels($log, $stretches);
        }
        $lead = $evidence->leadInWindow($evidence->cues($log), $original, 5000.0);
        foreach ([[$evidence->timingWindow($evidence->cues($log), $original, 5000.0) ?? $lead, $words], [$lead, $leadIn]] as [$window, $heard]) {
            $identity = $evidence->identity($log, $window);
            app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'words' => $heard, 'compute_seconds' => 1.0]);
        }

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => $original, 'end_time' => 4900.0]]);

        $start = $plan['segments'][0]['start_time'];
        $this->assertTrue($start >= $from - 0.001 && $start <= $to + 0.001, "{$start} is not in {$from}–{$to}: ".json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    public static function startsOnTheItemBefore(): array
    {
        return [
            // The decoder times a window's first word about 0.14 s into it, wherever it was said: a second before the cue, over the song.
            '951: the first word of the window timed over the end of the song' => [
                [['start' => 2984.64, 'end' => 2990.7, 'text' => 'of glory to Christ.'], ['start' => 2992.46, 'end' => 2993.36, 'text' => 'Hello there.'], ['start' => 2993.54, 'end' => 2995.6, 'text' => "We're going to have our missionary slot now"]],
                [['start' => 2991.61, 'end' => 2992.91, 'word' => ' Hello'], ['start' => 2992.91, 'end' => 2994.35, 'word' => ' there.']],
                [['start' => 2992.67, 'end' => 2993.0, 'word' => ' Hello'], ['start' => 2993.0, 'end' => 2993.4, 'word' => ' there,'], ['start' => 2993.46, 'end' => 2993.74, 'word' => " we're"], ['start' => 2993.74, 'end' => 2994.01, 'word' => ' going']],
                [[2980.0, 2992.4, -20.0], [2992.5, 2992.7, -77.0], [2992.7, 3100.0, -18.0]], 2992.46, 2992.4, 2992.7,
            ],
            'the same first word over a quiet second loses nothing, and stays' => [
                [['start' => 2984.64, 'end' => 2990.7, 'text' => 'of glory to Christ.'], ['start' => 2992.46, 'end' => 2993.36, 'text' => 'Hello there.'], ['start' => 2993.54, 'end' => 2995.6, 'text' => "We're going to have our missionary slot now"]],
                [['start' => 2991.61, 'end' => 2992.91, 'word' => ' Hello'], ['start' => 2992.91, 'end' => 2994.35, 'word' => ' there.']],
                [['start' => 2992.67, 'end' => 2993.0, 'word' => ' Hello'], ['start' => 2993.0, 'end' => 2993.4, 'word' => ' there,'], ['start' => 2993.46, 'end' => 2993.74, 'word' => " we're"], ['start' => 2993.74, 'end' => 2994.01, 'word' => ' going']],
                [[2990.7, 2992.7, -77.0], [2992.7, 3100.0, -18.0]], 2992.46, 2991.61, 2992.2,
            ],
            '1376: a prayer whose "amen" the decode gives no full stop' => [
                [['start' => 190.2, 'end' => 193.62, 'text' => 'cleanse us afresh and renew a right spirit'], ['start' => 193.62, 'end' => 200.03, 'text' => 'within us all we commit these things and ourselves to you'], ['start' => 200.03, 'end' => 202.12, 'text' => 'in jesus name amen'], ['start' => 202.12, 'end' => 211.28, 'text' => "oh now i'm hoping that there are going to be some young"]],
                [['start' => 199.11, 'end' => 199.68, 'word' => ' ourselves'], ['start' => 199.77, 'end' => 199.93, 'word' => ' to'], ['start' => 199.93, 'end' => 200.17, 'word' => ' you'], ['start' => 200.17, 'end' => 200.32, 'word' => ' in'], ['start' => 200.33, 'end' => 200.74, 'word' => ' jesus'], ['start' => 200.74, 'end' => 201.06, 'word' => ' name'], ['start' => 201.48, 'end' => 202.05, 'word' => ' amen']],
                [['start' => 194.08, 'end' => 194.38, 'word' => ' us'], ['start' => 194.38, 'end' => 194.8, 'word' => ' all'], ['start' => 194.93, 'end' => 194.99, 'word' => ' we'], ['start' => 195.86, 'end' => 195.86, 'word' => ' commit'], ['start' => 196.19, 'end' => 196.52, 'word' => ' these'], ['start' => 196.52, 'end' => 197.31, 'word' => ' things'], ['start' => 197.39, 'end' => 197.71, 'word' => ' and'], ['start' => 197.71, 'end' => 198.92, 'word' => ' ourselves'], ['start' => 198.92, 'end' => 199.18, 'word' => ' to'], ['start' => 199.18, 'end' => 199.28, 'word' => ' you'], ['start' => 199.57, 'end' => 199.58, 'word' => ' in'], ['start' => 199.9, 'end' => 200.5, 'word' => ' jesus'], ['start' => 200.5, 'end' => 201.08, 'word' => ' name'], ['start' => 201.08, 'end' => 202.06, 'word' => ' amen'], ['start' => 203.51, 'end' => 212.12, 'word' => ' you']],
                [], 202.12, 202.0, 203.51,
            ],
            '1137: a start between two sentences, pulled back into the one before' => [
                [['start' => 34.4, 'end' => 35.68, 'text' => "but it's not. It's church"], ['start' => 35.68, 'end' => 38.03, 'text' => "on a Sunday morning, so I'm not going to do that, but I'm"], ['start' => 38.03, 'end' => 39.22, 'text' => 'going to leave it over here'], ['start' => 39.22, 'end' => 42.76, 'text' => "and I'm going to encourage you to sign up so you can do"], ['start' => 42.76, 'end' => 44.8, 'text' => 'this as soon as possible.'], ['start' => 45.48, 'end' => 50.52, 'text' => 'Well, do have your Bibles open at Luke chapter 13. Luke']],
                [['start' => 41.9, 'end' => 42.14, 'word' => ' as'], ['start' => 42.14, 'end' => 42.9, 'word' => ' soon'], ['start' => 42.9, 'end' => 43.28, 'word' => ' as'], ['start' => 43.28, 'end' => 44.84, 'word' => ' possible.']],
                [['start' => 37.23, 'end' => 37.32, 'word' => ' to'], ['start' => 37.32, 'end' => 37.42, 'word' => ' do'], ['start' => 37.42, 'end' => 37.77, 'word' => ' that.'], ['start' => 37.77, 'end' => 37.91, 'word' => ' But'], ['start' => 37.91, 'end' => 38.07, 'word' => " I'm"], ['start' => 38.07, 'end' => 38.31, 'word' => ' going'], ['start' => 38.32, 'end' => 38.41, 'word' => ' to'], ['start' => 38.43, 'end' => 38.66, 'word' => ' leave'], ['start' => 38.67, 'end' => 38.76, 'word' => ' it'], ['start' => 38.97, 'end' => 39.21, 'word' => ' here'], ['start' => 39.34, 'end' => 39.46, 'word' => ' and'], ['start' => 41.47, 'end' => 41.8, 'word' => ' sign'], ['start' => 41.8, 'end' => 41.96, 'word' => ' up'], ['start' => 42.81, 'end' => 43.14, 'word' => ' this'], ['start' => 43.14, 'end' => 43.31, 'word' => ' as'], ['start' => 43.31, 'end' => 43.63, 'word' => ' soon'], ['start' => 43.64, 'end' => 43.81, 'word' => ' as'], ['start' => 43.81, 'end' => 44.8, 'word' => ' possible.'], ['start' => 45.5, 'end' => 45.9, 'word' => ' Well,'], ['start' => 45.9, 'end' => 46.1, 'word' => ' do']],
                [], 45.246, 44.8, 45.5,
            ],
            '1061: nothing decoded for four seconds before the start, or after it' => [
                [['start' => 12.46, 'end' => 13.64, 'text' => "You're going to stand there, are you? Okay."], ['start' => 13.72, 'end' => 13.72, 'text' => 'Okay'], ['start' => 17.78, 'end' => 18.83, 'text' => 'Genesis 29'], ['start' => 23.52, 'end' => 24.67, 'text' => 'Top of the verse 31']],
                [['start' => 17.9, 'end' => 18.3, 'word' => ' Genesis'], ['start' => 18.3, 'end' => 18.8, 'word' => ' 29']],
                [['start' => 12.5, 'end' => 12.64, 'word' => " you're"], ['start' => 12.64, 'end' => 12.76, 'word' => ' going'], ['start' => 12.76, 'end' => 12.8, 'word' => ' to'], ['start' => 12.8, 'end' => 12.92, 'word' => ' stand'], ['start' => 12.92, 'end' => 13.06, 'word' => ' there'], ['start' => 13.06, 'end' => 13.18, 'word' => ' are'], ['start' => 13.18, 'end' => 13.3, 'word' => ' you?'], ['start' => 13.57, 'end' => 13.66, 'word' => ' okay']],
                [[13.7, 17.7, -70.0]], 17.78, 16.7, 17.9,
            ],
            '1379: inside the drawn-out last word of the sentence before' => [
                [['start' => 2646.0, 'end' => 2653.72, 'text' => "and the focus is on how they point us to Jesus. Because Jesus said, didn't he, that"], ['start' => 2653.72, 'end' => 2658.14, 'text' => 'The whole of the Old Testament was about him.']],
                [['start' => 2652.8, 'end' => 2653.6, 'word' => ' that'], ['start' => 2653.75, 'end' => 2653.85, 'word' => ' the'], ['start' => 2653.85, 'end' => 2654.3, 'word' => ' whole']],
                [['start' => 2648.35, 'end' => 2648.68, 'word' => ' they'], ['start' => 2649.3, 'end' => 2649.9, 'word' => ' point'], ['start' => 2649.9, 'end' => 2650.24, 'word' => ' us'], ['start' => 2650.24, 'end' => 2650.54, 'word' => ' to'], ['start' => 2650.58, 'end' => 2651.85, 'word' => ' Jesus.'], ['start' => 2652.12, 'end' => 2652.61, 'word' => ' Because'], ['start' => 2652.61, 'end' => 2653.04, 'word' => ' Jesus'], ['start' => 2653.04, 'end' => 2653.55, 'word' => ' said,'], ['start' => 2653.55, 'end' => 2654.06, 'word' => " didn't"], ['start' => 2654.06, 'end' => 2654.29, 'word' => ' he,'], ['start' => 2654.39, 'end' => 2654.69, 'word' => ' that'], ['start' => 2654.9, 'end' => 2654.99, 'word' => ' the'], ['start' => 2654.99, 'end' => 2655.42, 'word' => ' whole']],
                [[2640.0, 2700.0, -35.0]], 2653.673, 2651.85, 2652.12,
            ],
            '1379: the same, in a quieter moment of that word' => [
                [['start' => 2646.0, 'end' => 2653.72, 'text' => "and the focus is on how they point us to Jesus. Because Jesus said, didn't he, that"], ['start' => 2653.72, 'end' => 2658.14, 'text' => 'The whole of the Old Testament was about him.']],
                [['start' => 2652.8, 'end' => 2653.6, 'word' => ' that'], ['start' => 2653.75, 'end' => 2653.85, 'word' => ' the'], ['start' => 2653.85, 'end' => 2654.3, 'word' => ' whole']],
                [['start' => 2648.35, 'end' => 2648.68, 'word' => ' they'], ['start' => 2649.3, 'end' => 2649.9, 'word' => ' point'], ['start' => 2649.9, 'end' => 2650.24, 'word' => ' us'], ['start' => 2650.24, 'end' => 2650.54, 'word' => ' to'], ['start' => 2650.58, 'end' => 2651.85, 'word' => ' Jesus.'], ['start' => 2652.12, 'end' => 2652.61, 'word' => ' Because'], ['start' => 2652.61, 'end' => 2653.04, 'word' => ' Jesus'], ['start' => 2653.04, 'end' => 2653.55, 'word' => ' said,'], ['start' => 2653.55, 'end' => 2654.06, 'word' => " didn't"], ['start' => 2654.06, 'end' => 2654.29, 'word' => ' he,'], ['start' => 2654.39, 'end' => 2654.69, 'word' => ' that'], ['start' => 2654.9, 'end' => 2654.99, 'word' => ' the'], ['start' => 2654.99, 'end' => 2655.42, 'word' => ' whole']],
                [[2640.0, 2652.0, -40.0], [2652.0, 2652.1, -55.0], [2652.1, 2700.0, -40.0]], 2653.673, 2652.0, 2652.12,
            ],
            '1336: between the two syllables of the prayer\'s "Amen"' => [
                [['start' => 2313.8, 'end' => 2318.08, 'text' => "So hear our prayer. We ask these things in Jesus' name. Amen."], ['start' => 2319.76, 'end' => 2321.6, 'text' => "Well, we're going to have our Bible reading now."]],
                [['start' => 2318.9, 'end' => 2319.8, 'word' => ' Well,'], ['start' => 2319.8, 'end' => 2320.4, 'word' => " we're"]],
                [['start' => 2316.0, 'end' => 2316.4, 'word' => " Jesus'"], ['start' => 2316.4, 'end' => 2317.0, 'word' => ' name.'], ['start' => 2317.01, 'end' => 2318.07, 'word' => ' Amen.'], ['start' => 2318.07, 'end' => 2319.8, 'word' => ' Well,'], ['start' => 2319.8, 'end' => 2320.1, 'word' => " we're"], ['start' => 2320.1, 'end' => 2320.4, 'word' => ' going']],
                [[2317.4, 2317.7, -50.0], [2318.5, 2319.6, -60.0]], 2319.76, 2318.5, 2319.7,
            ],
            "1259: a talk's own first line, said after a long pause and before the detected start, is kept" => [
                [['start' => 2690.0, 'end' => 2692.2, 'text' => 'Please do sit down.'], ['start' => 2701.02, 'end' => 2703.7, 'text' => "It's great going on holiday, isn't it?"], ['start' => 2705.76, 'end' => 2710.91, 'text' => "When we were on holiday this year, I think it's fair to say"]],
                [['start' => 2704.92, 'end' => 2705.55, 'word' => ' When'], ['start' => 2705.55, 'end' => 2706.6, 'word' => ' we were'], ['start' => 2706.6, 'end' => 2709.2, 'word' => ' on holiday this year,'], ['start' => 2709.2, 'end' => 2711.9, 'word' => " I think it's fair to say"]],
                [['start' => 2692.21, 'end' => 2697.58, 'word' => ' down.'], ['start' => 2697.9, 'end' => 2698.62, 'word' => " It's"], ['start' => 2698.62, 'end' => 2699.4, 'word' => ' great'], ['start' => 2699.4, 'end' => 2700.4, 'word' => ' going'], ['start' => 2700.4, 'end' => 2701.21, 'word' => ' on'], ['start' => 2701.21, 'end' => 2703.25, 'word' => ' holiday,'], ['start' => 2703.25, 'end' => 2704.49, 'word' => " isn't"], ['start' => 2704.49, 'end' => 2705.76, 'word' => ' it?'], ['start' => 2705.9, 'end' => 2706.35, 'word' => ' When'], ['start' => 2706.35, 'end' => 2706.64, 'word' => ' we']],
                [], 2705.76, 2696.0, 2701.1,
            ],
        ];
    }

    /**
     * A talk's cut starts a second ahead of the voice, as a sermon's does: 20 openings the 22 December audit heard began on
     * four to ten seconds of silence, nearly all talks, which the sermon's trim never reached (operator: "Fix this kind").
     *
     * @param  list<array{0: float, 1: float, 2: float|null}>  $quiet
     */
    #[Test]
    #[TestWith([[[2595.0, 2601.0, -70.0]], null, 2600.0], 'six seconds of silence')]
    #[TestWith([[[2595.0, 2598.5, -70.0]], null, 2596.34], 'two seconds are fine')]
    #[TestWith([[[2595.0, 2601.0, -70.0]], 2597.0, 2597.0], 'a start the operator set stays')]
    #[TestWith([[[2595.0, 2601.0, -70.0]], null, 2600.0, true], 'a retry cannot add quiet to a talk (1118)')]
    #[TestWith([[[2595.0, 2601.0, -70.0]], 2597.0, 2597.0, true], 'nor move a start the operator set')]
    #[TestWith([[], null, 2599.5, true], 'a retry places the start where the levels show no quiet')]
    public function a_talk_that_opens_on_a_long_silence_starts_just_ahead_of_the_voice(array $quiet, ?float $operatorStart, float $expected, bool $retry = false): void
    {
        $log = $this->logWithCues([['start' => 2580.0, 'end' => 2584.0, 'text' => 'Praise the Lord.'], ['start' => 2596.34, 'end' => 2604.01, 'text' => "Well, I'm sure that lots of you have enjoyed opening"]]);
        $this->withLevels($log, $quiet);
        $this->bankStart($log, 2596.34, $retry ? [['start' => 2596.34, 'end' => 2601.4, 'word' => 'Well']] : []);
        if ($retry) {
            $log->update(['audio_timeline_path' => 'service-transcripts/edge-test.classes.json']);
            Storage::disk('local')->put('service-transcripts/edge-test.classes.json', AudioTimelineFixture::json([[2595, 2600, 0.1, 0.05], [2600, 2610, 0.1, 0.9]], 5000.0));
            $words = app(OutputEdgeWordTimings::class);
            $identity = $words->identity($log, ['start' => 2595.34, 'end' => 2605.01, 'window_rule' => OutputEdgeWordTimings::SPOKEN_RETRY]);
            app(ServiceArtifactStorage::class)->putJson($log->processing_id, $words->kind($identity), [
                'identity' => $identity, 'unusable' => true, 'words' => [],
            ]);
        }
        $answer = $operatorStart === null ? [] : [OutputEdgeAnswers::METADATA_KEY => ['start' => ['time' => $operatorStart, 'answered_by' => 1, 'answered_at' => '2026-12-22T10:00:00Z']]];
        $talk = ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::ShortTalk, 'song_match_type' => null,
            'start_time' => 2596.34, 'end_time' => 3000.0, 'metadata' => $answer]);

        $plan = app(CueSafeExtractionPlan::class)->forSection($talk->fresh());

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.001, json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
        $trimmed = array_values(array_filter($plan['cue_edge_widening'], static fn (array $entry): bool => $entry['reason'] === EdgeReason::TalkLeadingQuiet->value));
        $this->assertCount($expected === 2600.0 ? 1 : 0, $trimmed);
    }

    #[Test]
    #[TestWith([0.05, 2602.0], 'a noise the classifier hears no speech in')]
    #[TestWith([0.9, 2596.34], 'a word before a pause')]
    public function a_talk_does_not_open_on_a_noise_before_a_long_silence(float $speech, float $expected): void
    {
        $log = $this->logWithCues([['start' => 2580.0, 'end' => 2584.0, 'text' => 'Praise the Lord.'], ['start' => 2596.34, 'end' => 2604.01, 'text' => "Well, I'm sure that lots of you have enjoyed opening"]]);
        $this->withLevels($log, [[2597.5, 2603.0, -70.0]]);
        $this->bankStart($log, 2596.34, []);
        $log->update(['audio_timeline_path' => 'service-transcripts/edge-test.classes.json']);
        Storage::disk('local')->put('service-transcripts/edge-test.classes.json', AudioTimelineFixture::json([[2595, 2600, 0.1, $speech], [2600, 2610, 0.1, 0.9]], 5000.0));
        $talk = ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::ShortTalk, 'song_match_type' => null,
            'start_time' => 2596.34, 'end_time' => 3000.0]);

        $plan = app(CueSafeExtractionPlan::class)->forSection($talk->fresh());

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.15, json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    /**
     * The retry leaves a quiet opening to the talk's trim. Where the quiet holds speech nobody could transcribe, the trim
     * does not happen, so the retry must place the start itself or the talk opens on the quiet neither rule took out (#1548).
     */
    #[Test]
    #[TestWith([2600, 2600.0, 2601.5, 2599.5], 'the speech is after the retry')]
    #[TestWith([2605, 2598.0, 2599.5, 2598.0], 'the retry never goes past the speech')]
    public function a_retry_does_not_wait_for_a_trim_that_untranscribed_speech_prevents(int $voice, float $from, float $to, float $expected): void
    {
        $log = $this->logWithCues([['start' => 2580.0, 'end' => 2584.0, 'text' => 'Praise the Lord.'], ['start' => 2596.34, 'end' => 2604.01, 'text' => "Well, I'm sure that lots of you have enjoyed opening"]]);
        $this->withLevels($log, [[2595.0, 2603.0, -70.0]]);
        $this->bankStart($log, 2596.34, [['start' => 2596.34, 'end' => 2601.4, 'word' => 'Well']]);
        $log->update(['audio_timeline_path' => 'service-transcripts/edge-test.classes.json']);
        Storage::disk('local')->put('service-transcripts/edge-test.classes.json', AudioTimelineFixture::json([[2595, $voice, 0.1, 0.05], [$voice, 2610, 0.1, 0.9]], 5000.0));
        $words = app(OutputEdgeWordTimings::class);
        $identity = $words->identity($log, ['start' => 2595.34, 'end' => 2605.01, 'window_rule' => OutputEdgeWordTimings::SPOKEN_RETRY]);
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $words->kind($identity), ['identity' => $identity, 'unusable' => true, 'words' => []]);
        $log->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata,
            UntranscribedSpeechRecovery::METADATA_KEY => [['start' => $from, 'end' => $to, 'words' => 0, 'cues' => 0]]]);
        $talk = ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::ShortTalk, 'song_match_type' => null,
            'start_time' => 2596.34, 'end_time' => 3000.0, 'metadata' => [
                'review_flags' => [ServiceStructureValidator::FLAG_UNTRANSCRIBED_SPEECH_BEFORE_SECTION],
                'ai_notes' => [UntranscribedSpeechBeforeSection::note($from, $to)]]]);

        $plan = app(CueSafeExtractionPlan::class)->forSection($talk->fresh());

        $this->assertSame([[$from, $to]], array_column($plan['unresolved_intervals'] ?? [], 'interval'));
        $this->assertNull(collect($plan['cue_edge_widening'])->firstWhere('reason', EdgeReason::TalkLeadingQuiet->value));
        $this->assertSame($expected, $plan['segments'][0]['start_time'], json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));

        // No recording in the archive has such speech, so tracing one is shown on this plan.
        $trace = OpeningTrace::of(['type' => 'short_talk', 'plan' => $plan]);
        $this->assertSame([$expected, [sprintf('speech nobody could transcribe, %.2f to %.2f', $from, $to)]], [$trace['start'] ?? null, $trace['protections'] ?? null]);
        $this->assertNotNull($trace['placed_by'] ?? null);
    }

    /** Preparation asks for the words at the end the planner then places: after a closing thought, or before the announcement. */
    #[Test]
    #[TestWith(['Joy to the World.', 3004.0])]
    #[TestWith(['But remember, Jesus is always with you.', 3015.0])]
    public function a_talks_end_is_prepared_where_the_planner_puts_it(string $after, float $lastWordEnds): void
    {
        $log = $this->logWithCues([['start' => 2580.0, 'end' => 2584.0, 'text' => 'Well, good morning.'], ['start' => 3000.0, 'end' => 3004.0, 'text' => 'God loves you.'],
            ['start' => 3006.0, 'end' => 3010.0, 'text' => 'Let us sing again.'], ['start' => 3011.0, 'end' => 3015.0, 'text' => $after]]);
        $this->withLevels($log, [[3004.0, 3006.0, -70.0], [3010.0, 3011.0, -70.0], [3015.0, 3025.0, -70.0]]);
        $talk = ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::ShortTalk, 'song_match_type' => null,
            'start_time' => 2580.0, 'end_time' => 3015.0]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Song, 'start_time' => 3030.0, 'end_time' => 3200.0,
            'metadata' => ['transcript_song_match' => ['song_id' => Song::factory()->create(['title' => 'Joy To The World #363'])->id]]]);

        $evidence = app(OutputEdgeWordTimings::class);
        $asked = array_keys(app(PrepareOutputEdgeEvidence::class)->outstanding($log->fresh())->of(EvidenceStage::Words));
        $atTheEnd = $evidence->identity($log, $evidence->timingWindow($evidence->cues($log), $lastWordEnds, 5000.0));
        $this->assertContains($evidence->kind($atTheEnd), $asked);

        $this->bankStart($log, 2580.0, []);
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($atTheEnd), ['identity' => $atTheEnd, 'words' => [], 'compute_seconds' => 1.0]);
        $end = app(CueSafeExtractionPlan::class)->forSection($talk->fresh())['segments'][0]['end_time'];
        $this->assertGreaterThanOrEqual($lastWordEnds, $end);
        $this->assertLessThanOrEqual($lastWordEnds + 2.0, $end);
    }

    /**
     * A talk ends before a bare announcement of the next song (operator, 25 December), as 1064's closes. Only a talk's own
     * end does: the same words end a reading or a sermon part where they did, and an end the operator set stays.
     */
    #[Test]
    #[TestWith([ServiceSectionType::ShortTalk, null, 3004.0, 3006.0])]
    #[TestWith([ServiceSectionType::BibleReading, null, 3010.0, 3012.0])]
    #[TestWith([ServiceSectionType::ShortTalk, 3009.0, 3009.0, 3009.0])]
    public function a_talk_ends_before_a_bare_song_announcement(ServiceSectionType $type, ?float $operatorEnd, float $from, float $to): void
    {
        $log = $this->logWithCues([['start' => 2580.0, 'end' => 2584.0, 'text' => 'Well, good morning.'], ['start' => 3000.0, 'end' => 3004.0, 'text' => 'As he is compassionate.'],
            ['start' => 3006.0, 'end' => 3010.0, 'text' => "Well, let's sing another song."]]);
        $this->withLevels($log, [[3004.0, 3006.0, -70.0], [3010.0, 3020.0, -70.0]]);
        $this->bankStart($log, 2580.0, []);
        foreach ([['start' => 3000.0, 'end' => 3004.0], ['start' => 3006.0, 'end' => 3010.0]] as $cue) {
            $this->bank($log, $cue, []);
        }
        $answer = $operatorEnd === null ? [] : [OutputEdgeAnswers::METADATA_KEY => ['end' => ['time' => $operatorEnd, 'answered_by' => 1, 'answered_at' => '2026-12-25T10:00:00Z']]];
        $section = ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => $type, 'song_match_type' => null,
            'start_time' => 2580.0, 'end_time' => 3010.0, 'metadata' => $answer]);

        $plan = app(CueSafeExtractionPlan::class)->forSection($section->fresh());

        $end = $plan['segments'][0]['end_time'];
        $this->assertGreaterThanOrEqual($from, $end, json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
        $this->assertLessThanOrEqual($to, $end, json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    /**
     * A song's last note dying away before anyone speaks is the song's: 1034 opened on it and then ten seconds of silence,
     * 1055's talk on six seconds of singing (22 December audit). A pause after speech is the speaker's.
     *
     * @param  list<array{0: float|int, 1: float|int, 2: float, 3: float}>  $timeline
     * @param  list<array{0: float, 1: float, 2: float|null}>  $stretches
     */
    #[Test]
    #[TestWith([[[2980, 2995, 0.95, 0.05]], [[2993.0, 2996.0, -60.0]], 2993.0], 'a song\'s last note')]
    #[TestWith([[[2980, 2995, 0.05, 0.95]], [[2993.0, 2996.0, -60.0]], 2990.2], 'speech, then a pause')]
    #[TestWith([[[2980, 2995, 0.95, 0.05]], [[2993.0, 2993.6, -60.0]], 2990.2], 'music that runs on under the speaker')]
    public function a_spoken_start_waits_for_the_songs_last_note_to_die_away(array $timeline, array $stretches, float $expected): void
    {
        $log = $this->logWithCues([['start' => 2970.0, 'end' => 2985.0, 'text' => 'of glory to Christ.'], ['start' => 2990.2, 'end' => 2999.0, 'text' => 'As you look back over 2024, I do not know how you view it']]);
        $this->withLevels($log, $stretches);
        $log->forceFill(['audio_timeline_path' => 'service-transcripts/edge-test.classes.json'])->save();
        Storage::disk('local')->put('service-transcripts/edge-test.classes.json', AudioTimelineFixture::json($timeline, 5000.0));
        $this->bankStart($log, 2990.2, []);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2990.2, 'end_time' => 4900.0]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.11, json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    /**
     * The classifier hears in five-second windows, so words said on the heels of a song count as music, and a talk's own first
     * line must not go with it. Telling people to sit is no part of what follows (operator, 12-22, on 1073).
     */
    #[Test]
    #[TestWith(['Good morning, everyone.', 2990.2])]
    #[TestWith(['Do please sit down.', 2991.5])]
    #[TestWith(['Good. Please be seated.', 2991.5])]
    #[TestWith(['Do sit down and turn to Luke.', 2990.2])]
    public function a_line_spoken_over_a_songs_last_note_is_kept_unless_it_only_seats_people(string $line, float $expected): void
    {
        $log = $this->logWithCues([['start' => 2970.0, 'end' => 2985.0, 'text' => 'of glory to Christ.'], ['start' => 2990.2, 'end' => 2991.4, 'text' => $line], ['start' => 2993.4, 'end' => 2999.0, 'text' => "And I've asked David if he will come up the front"]]);
        $this->withLevels($log, [[2991.5, 2993.3, -60.0]]);
        $log->forceFill(['audio_timeline_path' => 'service-transcripts/edge-test.classes.json'])->save();
        Storage::disk('local')->put('service-transcripts/edge-test.classes.json', AudioTimelineFixture::json([[2980, 2995, 0.95, 0.05]], 5000.0));
        $this->bankStart($log, 2990.2, []);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2990.2, 'end_time' => 4900.0]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.11, json_encode($plan['cue_edge_widening'], JSON_THROW_ON_ERROR));
    }

    /**
     * Endings the 22 December listening audit heard cut inside a word, or before a line, each from its run's own words
     * (shifted to where the test's levels run).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  list<array{0: float, 1: float, 2: float|null}>  $stretches
     */
    #[Test]
    #[DataProvider('endsInsideTheLastWord')]
    public function a_spoken_end_keeps_its_last_word_whole(array $cues, array $words, array $stretches, float $original, float $from, float $to): void
    {
        $evidence = app(OutputEdgeWordTimings::class);
        $log = $this->logWithCues($cues);
        $this->withLevels($log, $stretches);
        $identity = $evidence->identity($log, $evidence->timingWindow($evidence->cues($log), $original, 5000.0));
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'words' => $words, 'compute_seconds' => 1.0]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2100.0, 'end_time' => $original]]);

        $end = $plan['segments'][0]['end_time'];
        $this->assertTrue($end >= $from - 0.001 && $end <= $to + 0.001, "{$end} is not in {$from}–{$to}: ".json_encode(array_values(array_filter($plan['cue_edge_widening'], static fn (array $entry): bool => $entry['edge'] === 'end')), JSON_THROW_ON_ERROR));
    }

    public static function endsInsideTheLastWord(): array
    {
        return [
            '1105: the closing Amen still sounding, decoded a second before it was said' => [
                [['start' => 2990.0, 'end' => 2996.0, 'text' => "Hear our prayer, and we ask it in Jesus' name."], ['start' => 2996.9, 'end' => 2997.38, 'text' => 'Amen.']],
                [['start' => 2995.9, 'end' => 2996.2, 'word' => " Jesus' name."], ['start' => 2996.21, 'end' => 2996.44, 'word' => ' Amen.']],
                [[2996.4, 2997.0, -60.0], [2997.6, 2999.0, -60.0]], 2997.38, 2997.6, 2997.8,
            ],
            '1028: the last word still sounding where the decode starts the next' => [
                [['start' => 2990.0, 'end' => 2996.0, 'text' => "Hear our prayer, and we ask it in Jesus' name."], ['start' => 2996.9, 'end' => 2997.38, 'text' => 'Amen.']],
                [['start' => 2995.9, 'end' => 2996.2, 'word' => " Jesus' name."], ['start' => 2996.9, 'end' => 2997.38, 'word' => ' Amen.'], ['start' => 2997.38, 'end' => 2997.7, 'word' => ' Well'], ['start' => 2997.7, 'end' => 2998.38, 'word' => ' with']],
                [[2997.6, 2998.1, -60.0]], 2997.38, 2997.6, 2997.8,
            ],
            '1093: speech running straight on gives nowhere better, and it stays' => [
                [['start' => 2990.0, 'end' => 2996.0, 'text' => "Hear our prayer, and we ask it in Jesus' name."], ['start' => 2996.9, 'end' => 2997.38, 'text' => 'Amen.']],
                [['start' => 2995.9, 'end' => 2996.2, 'word' => " Jesus' name."], ['start' => 2996.9, 'end' => 2997.38, 'word' => ' Amen.'], ['start' => 2997.38, 'end' => 2997.6, 'word' => ' The'], ['start' => 2997.6, 'end' => 2998.38, 'word' => ' last']],
                [], 2997.38, 2997.38, 2997.38,
            ],
            "948: the congregation's Amen comes in before the preacher's has stopped" => [
                [['start' => 2990.0, 'end' => 2996.0, 'text' => "Hear our prayer, and we ask it in Jesus' name."], ['start' => 2996.9, 'end' => 2997.38, 'text' => 'Amen.']],
                [['start' => 2995.9, 'end' => 2996.2, 'word' => " Jesus' name."], ['start' => 2996.6, 'end' => 2997.0, 'word' => ' Amen.']],
                [[2996.6, 2997.4, -30.0], [2997.4, 2997.5, -36.0], [2997.5, 2997.6, -42.0], [2997.6, 2997.9, -30.0], [2997.9, 2999.0, -60.0]], 2997.38, 2997.4, 2997.6,
            ],
            '1287: the next word starting at the cut is not the last one still sounding' => [
                [['start' => 2990.0, 'end' => 2996.0, 'text' => "We've had Psalm 23 read to us and we're now"], ['start' => 2996.0, 'end' => 2997.38, 'text' => 'going to sing Psalm 23.']],
                [['start' => 2996.0, 'end' => 2996.6, 'word' => ' Psalm'], ['start' => 2996.6, 'end' => 2997.1, 'word' => ' 23.']],
                [[2996.8, 2997.35, -42.0], [2997.35, 2997.6, -28.0], [2997.6, 2999.0, -60.0]], 2997.38, 2997.4, 2997.4,
            ],
            '1287: nor is one that has just begun, out of the dip after the last' => [
                [['start' => 2990.0, 'end' => 2996.0, 'text' => "We've had Psalm 23 read to us and we're now"], ['start' => 2996.0, 'end' => 2997.38, 'text' => 'going to sing Psalm 23.']],
                [['start' => 2996.0, 'end' => 2996.6, 'word' => ' Psalm'], ['start' => 2996.6, 'end' => 2997.13, 'word' => ' 23.']],
                [[2997.25, 2997.35, -44.0], [2997.45, 2997.55, -44.9], [2998.0, 2999.0, -60.0]], 2997.38, 2997.43, 2997.43,
            ],
            'a word already faded into the room stays' => [
                [['start' => 2990.0, 'end' => 2996.0, 'text' => "Hear our prayer, and we ask it in Jesus' name."], ['start' => 2996.9, 'end' => 2997.38, 'text' => 'Amen.']],
                [['start' => 2995.9, 'end' => 2996.2, 'word' => " Jesus' name."], ['start' => 2996.6, 'end' => 2997.0, 'word' => ' Amen.']],
                [[2996.6, 2997.0, -25.0], [2997.0, 2997.6, -40.0], [2997.6, 2999.0, -60.0]], 2997.38, 2997.38, 2997.38,
            ],
            'an end already in the quiet stays' => [
                [['start' => 2990.0, 'end' => 2996.0, 'text' => "Hear our prayer, and we ask it in Jesus' name."], ['start' => 2996.9, 'end' => 2997.38, 'text' => 'Amen.']],
                [['start' => 2995.9, 'end' => 2996.2, 'word' => " Jesus' name."], ['start' => 2996.6, 'end' => 2997.0, 'word' => ' Amen.']],
                [[2997.0, 2999.0, -60.0]], 2997.38, 2997.3, 2997.4,
            ],
            '951: the next word sounding inside a drawn-out last word' => [
                [['start' => 2988.19, 'end' => 2990.7, 'text' => 'very prevalent at this time.'], ['start' => 2991.26, 'end' => 2994.0, 'text' => 'So I thought it would be good']],
                [['start' => 2987.33, 'end' => 2989.03, 'word' => ' need that is very'], ['start' => 2989.03, 'end' => 2990.19, 'word' => ' prevalent at'], ['start' => 2990.19, 'end' => 2990.35, 'word' => ' this'], ['start' => 2990.35, 'end' => 2991.69, 'word' => ' time.'], ['start' => 2991.69, 'end' => 2991.69, 'word' => ' So']],
                [[2990.9, 2991.3, -60.0]], 2990.7, 2990.9, 2991.3,
            ],
            '1286: a drawn-out last word that opens on the end of the word before it is not dropped for the pause before it is said' => [
                [['start' => 2981.36, 'end' => 2985.86, 'text' => 'and Mark will come and preach on those verses soon.'], ['start' => 2985.86, 'end' => 2987.76, 'text' => "We're going to sing two songs now,"]],
                [['start' => 2983.54, 'end' => 2984.01, 'word' => ' on those'], ['start' => 2984.01, 'end' => 2984.44, 'word' => ' verses'], ['start' => 2984.44, 'end' => 2985.88, 'word' => ' soon.'], ['start' => 2985.88, 'end' => 2988.75, 'word' => " We're"]],
                [[2984.5, 2985.3, -60.0]], 2985.86, 2985.88, 2985.88,
            ],
            "1195: a reading's last line is not dropped for the pause before its first word" => [
                [['start' => 2360.0, 'end' => 2367.4, 'text' => 'Having been warned in a dream not to go back to Herod,'], ['start' => 2368.5, 'end' => 2371.44, 'text' => 'they returned to their country by another route.']],
                [['start' => 2367.63, 'end' => 2368.01, 'word' => ' They'], ['start' => 2368.01, 'end' => 2369.0, 'word' => ' returned to'], ['start' => 2369.0, 'end' => 2370.0, 'word' => ' their country'], ['start' => 2370.0, 'end' => 2370.9, 'word' => ' by another'], ['start' => 2370.9, 'end' => 2372.4, 'word' => ' route.']],
                [[2371.7, 2373.0, -60.0]], 2371.44, 2371.4, 2372.45,
            ],
            '1311: a decode that starts its words after the line has ended does not place the end' => [
                [['start' => 2994.08, 'end' => 2994.78, 'text' => 'to all my sin.'], ['start' => 2995.9, 'end' => 2996.52, 'text' => 'Thank you.'], ['start' => 2998.5, 'end' => 2999.52, 'text' => 'Right where are you?']],
                [['start' => 2995.02, 'end' => 2997.51, 'word' => ' I'], ['start' => 2997.51, 'end' => 2997.51, 'word' => "'m getting shot at"], ['start' => 2997.51, 'end' => 2997.51, 'word' => ' it.']],
                [], 2996.52, 2995.02, 2995.02,
            ],
            '1288: a second Amen beginning on the line\'s end is kept' => [
                [['start' => 2990.0, 'end' => 2996.14, 'text' => "And we ask these things in your Son's name."], ['start' => 2996.14, 'end' => 2997.14, 'text' => 'Amen.'], ['start' => 2997.14, 'end' => 2999.14, 'text' => 'Amen.']],
                [['start' => 2995.28, 'end' => 2997.07, 'word' => ' Amen.'], ['start' => 2997.08, 'end' => 2999.04, 'word' => ' Amen.']],
                [[2999.1, 3001.0, -60.0]], 2997.14, 2999.04, 2999.34,
            ],
        ];
    }

    /**
     * An end with no line near enough after it to be decoded keeps the same tail room as one placed by words (register E8):
     * 1199's reading ended on the transcript's own end for "conceived", losing its last sound.
     */
    #[Test]
    #[TestWith([2997.0, 2997.3], 'on the line\'s end')]
    #[TestWith([2997.2, 2997.3], 'inside the tail room')]
    #[TestWith([2997.8, 2997.8], 'past it')]
    public function a_spoken_end_no_decode_places_leaves_tail_room_after_its_line(float $original, float $expected): void
    {
        $log = $this->logWithCues([['start' => 2990.0, 'end' => 2997.0, 'text' => 'the name the angel had given him before he was conceived.'], ['start' => 3004.0, 'end' => 3006.0, 'text' => "Let's stand and sing."]]);
        $this->bankWindow($log, 2997.0, []);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2100.0, 'end_time' => $original]]);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['end_time'], 0.001);
    }

    /** 1049's reading ended inside "reconciliation": its line's end came 0.2 s before the word stopped sounding, and nothing was decoded there. */
    #[Test]
    #[TestWith([[[2997.2, 2999.0, -60.0]], 2997.2, 2997.35], 'to where the sound stops')]
    #[TestWith([[], 2997.0, 2997.0], 'speech running straight on gives nowhere better')]
    public function a_spoken_end_no_decode_places_follows_its_last_words_sound(array $stretches, float $from, float $to): void
    {
        $log = $this->logWithCues([['start' => 2990.0, 'end' => 2997.0, 'text' => 'through whom we have now received reconciliation.'], ['start' => 2997.0, 'end' => 3001.0, 'text' => 'We thank God for the reading of his word.']]);
        $this->withLevels($log, $stretches);
        $evidence = app(OutputEdgeWordTimings::class);
        $identity = $evidence->identity($log, $evidence->timingWindow($evidence->cues($log), 2997.0, 5000.0));
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'words' => [], 'compute_seconds' => 1.0]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2100.0, 'end_time' => 2997.0]]);

        $end = $plan['segments'][0]['end_time'];
        $this->assertTrue($end >= $from - 0.001 && $end <= $to + 0.001, "{$end} is not in {$from}–{$to}");
    }

    /** The quiet is waited out only after an Amen: after any other sentence a speaker's pause may be inside their opening. */
    #[Test]
    public function a_spoken_start_keeps_its_sentence_across_a_pause_that_follows_no_amen(): void
    {
        $log = $this->logWithCues([['start' => 2540.0, 'end' => 2543.6, 'text' => 'Right, okay.'], ['start' => 2546.98, 'end' => 2551.66, 'text' => 'Matthew 9, verse 35.']]);
        $this->withLevels($log, [[2544.4, 2546.2, null]]);
        $this->bankStart($log, 2546.98, [['start' => 2543.05, 'end' => 2543.6, 'word' => ' Right,'], ['start' => 2543.6, 'end' => 2544.26, 'word' => ' okay.'],
            ['start' => 2544.26, 'end' => 2544.98, 'word' => ' Matthew'], ['start' => 2546.6, 'end' => 2547.62, 'word' => ' nine']]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2546.98, 'end_time' => 4200.0]]);

        $this->assertLessThan(2544.4, $plan['segments'][0]['start_time']);
    }

    /** A song's introduction can play in under the congregation's Amen: 1282 §3533's start was heard right before it. */
    #[Test]
    public function a_song_start_may_open_on_the_amen_its_introduction_plays_under(): void
    {
        $log = $this->logWithCues([['start' => 1898.0, 'end' => 1901.5, 'text' => 'before we look into some of these verses together.'],
            ['start' => 1902.5, 'end' => 1903.2, 'text' => 'Amen.'], ['start' => 1905.0, 'end' => 1912.0, 'text' => 'Praise to the Lord, the Almighty']]);
        $this->bankWindow($log, 1902.16, [['start' => 1900.2, 'end' => 1901.4, 'word' => ' together.'], ['start' => 1902.55, 'end' => 1903.12, 'word' => ' Amen.']]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 1902.16, 'end_time' => 4900.0]], songEnds: true);

        $this->assertEqualsWithDelta(1902.16, $plan['segments'][0]['start_time'], 0.001);
    }

    public static function startsAfterAClosingAmen(): array
    {
        return [
            '982: a smeared "amen" before the reading' => [
                [['start' => 978.68, 'end' => 982.68, 'text' => "We ask these things in your son's name"], ['start' => 982.68, 'end' => 983.68, 'text' => 'Amen'],
                    ['start' => 984.68, 'end' => 989.68, 'text' => 'Now I want you to know brothers']],
                [['start' => 981.82, 'end' => 982.17, 'word' => " son's"], ['start' => 982.17, 'end' => 982.52, 'word' => ' name'], ['start' => 983.39, 'end' => 988.68, 'word' => ' amen'],
                    ['start' => 988.68, 'end' => 988.91, 'word' => ' now'], ['start' => 988.91, 'end' => 989.0, 'word' => ' i'], ['start' => 989.0, 'end' => 989.31, 'word' => ' want']],
                984.67, 988.68,
            ],
            '991 §1168: a start already past the prayer\'s "Amen." stays' => [
                [['start' => 562.0, 'end' => 566.0, 'text' => 'In the great name of Jesus Christ our Saviour, we pray.'], ['start' => 566.0, 'end' => 567.0, 'text' => 'Amen.'],
                    ['start' => 568.0, 'end' => 573.0, 'text' => 'We have the slide on screen please.']],
                [['start' => 565.48, 'end' => 565.95, 'word' => ' Saviour,'], ['start' => 565.95, 'end' => 566.05, 'word' => ' we'], ['start' => 566.05, 'end' => 566.46, 'word' => ' pray.'],
                    ['start' => 566.46, 'end' => 567.36, 'word' => ' Amen.']],
                568.0, 568.0,
            ],
            '1321: the prayer\'s "Amen." before the reading' => [
                [['start' => 802.64, 'end' => 807.29, 'text' => 'We pray that they will know the arms of your love around'], ['start' => 807.29, 'end' => 808.76, 'text' => 'them, Lord.'],
                    ['start' => 809.5, 'end' => 809.88, 'text' => 'Amen.'], ['start' => 809.88, 'end' => 820.88, 'text' => "Well, we're going to read, before we sing again, we're"]],
                [['start' => 807.91, 'end' => 808.35, 'word' => ' them,'], ['start' => 808.35, 'end' => 808.77, 'word' => ' Lord.'], ['start' => 809.55, 'end' => 809.89, 'word' => ' Amen.'],
                    ['start' => 810.2, 'end' => 810.5, 'word' => ' Well,']],
                809.0, 809.89,
            ],
        ];
    }

    /** @param list<array{start: float, end: float, word: string}> $words */
    #[Test]
    #[DataProvider('songSentenceStarts')]
    public function a_song_start_drops_the_rest_of_a_split_sentence(array $words, float $cut, float $expected, float $end = 4900.0): void
    {
        $log = $this->log(['start' => 100.0, 'end' => 110.0, 'text' => "Let's stand and sing. Praise the Lord."]);
        $log->update(['audio_timeline_path' => 'service-transcripts/edge-test.classes.json']);
        // Announcements can be classified as music; the sentence rule must still work.
        Storage::disk('local')->put('service-transcripts/edge-test.classes.json', AudioTimelineFixture::json([[90, 120, 0.8, 0.1]], 5000.0));
        $this->bankWindow($log, $cut, $words);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => $cut, 'end_time' => $end]], songEnds: true);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.001);
        if ($expected > $cut) {
            $this->assertSame('song_start_sentence', $plan['cue_edge_widening'][0]['reason']);
        }
    }

    /**
     * Decoded word ends run early: 1023 §1361's "again." ended at 1488.42 but sounded to 1489.15, and the
     * song opened on its tail (operator, 10-27). A start the sentence rule moves waits for the first quiet.
     *
     * @param  list<array{0: float, 1: float, 2: float|null}>  $stretches
     */
    #[Test]
    #[DataProvider('droppedSentenceTails')]
    public function a_song_start_waits_for_the_dropped_sentences_last_word_to_stop_sounding(array $stretches, float $expected): void
    {
        $words = array_map(static fn (array $word): array => [...$word, 'start' => $word['start'] + 3000.0, 'end' => $word['end'] + 3000.0],
            self::songSentenceStarts()['between words of the announcement'][0]);
        $cue = ['start' => 3100.0, 'end' => 3110.0, 'text' => "Let's stand and sing. Praise the Lord."];
        $log = $this->log($cue);
        // As a_song_start_drops_the_rest_of_a_split_sentence: the trim stops at "sing.".
        $log->update(['audio_timeline_path' => 'service-transcripts/edge-test.classes.json']);
        Storage::disk('local')->put('service-transcripts/edge-test.classes.json', AudioTimelineFixture::json([[3090, 3120, 0.8, 0.1]], 5000.0));
        $this->withLevels($log, $stretches);
        // With levels, the wide sentence window differs from the cue's own; both decoded the same words.
        $this->bank($log, $cue, $words);
        $this->bankWindow($log, 3100.8, $words);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 3100.8, 'end_time' => 4200.0]], songEnds: true);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.001);
        $this->assertSame('song_start_sentence', $plan['cue_edge_widening'][0]['reason']);
    }

    public static function droppedSentenceTails(): array
    {
        // "sing." is decoded 3101.1–3101.5 and "Praise" starts at 3103.0; outside the stretches the level is −30 dB.
        return [
            'the word sounds on past its decoded end, through a dip between syllables' => [[[3101.6, 3101.7, -60.0], [3102.2, 3103.0, -60.0]], 3102.2],
            'the word is quiet at its decoded end' => [[[3101.5, 3103.0, -60.0]], 3101.5],
            'sound runs on past a second: the band has started' => [[[3102.7, 3103.0, -60.0]], 3101.5],
        ];
    }

    /**
     * 1005 §1240 (11-26): "I'm going to listen.", 30 s invented over the introduction, ran past the
     * decode and made the stop after "…the message to us." look like a cut-off sentence, so the song
     * opened mid-sentence. A line that could not have been said where it is timed casts no doubt; an
     * ordinary line running past the decode still does.
     */
    #[Test]
    #[TestWith([30.0, true])]
    #[TestWith([3.0, false])]
    public function only_a_believable_line_past_the_decode_makes_a_song_openings_stop_uncertain(float $lineSeconds, bool $trimmed): void
    {
        $words = [['start' => 3099.0, 'end' => 3100.0, 'word' => ' Right']];
        foreach (['So', 'we', 'sing', 'this', 'hymn', 'and', 'then', 'Peter', 'will', 'bring', 'the', 'message', 'to', 'us.'] as $index => $text) {
            $words[] = ['start' => 3100.1 + $index * 0.7, 'end' => 3100.7 + $index * 0.7, 'word' => " {$text}"];
        }
        $cue = ['start' => 3100.0, 'end' => 3109.2, 'text' => 'So we sing this hymn and then Peter will bring'];
        $log = $this->logWithCues([$cue, ['start' => 3109.2, 'end' => 3109.2 + $lineSeconds, 'text' => "I'm going to listen."]]);
        $log->update(['audio_timeline_path' => 'service-transcripts/edge-test.classes.json']);
        Storage::disk('local')->put('service-transcripts/edge-test.classes.json', AudioTimelineFixture::json([[3090, 3150, 0.8, 0.1]], 5000.0));
        $this->withLevels($log, [[3109.8, 3112.0, -60.0]]);
        $this->bank($log, $cue, $words);
        $this->bankWindow($log, 3101.0, $words);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 3101.0, 'end_time' => 4200.0]], songEnds: true);

        $start = $plan['segments'][0]['start_time'];
        $trimmed ? $this->assertGreaterThan(3109.7, $start) : $this->assertLessThan(3102.0, $start);
    }

    #[Test]
    #[DataProvider('sentenceSoundClasses')]
    public function the_classifier_cannot_veto_a_song_opening_sentence_trim(float $music, float $speech, float $expected): void
    {
        $words = self::songSentenceStarts()['between words of the announcement'][0];
        $log = $this->log(['start' => 100.0, 'end' => 110.0, 'text' => "Let's stand and sing. Praise the Lord."]);
        $log->update(['audio_timeline_path' => 'service-transcripts/sentence.classes.json']);
        Storage::disk('local')->put($log->audio_timeline_path, AudioTimelineFixture::json([[90, 120, $music, $speech]], 5000.0));
        $this->bankWindow($log, 100.8, $words);
        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 100.8, 'end_time' => 4900.0]], songEnds: true);
        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.001);
    }

    public static function sentenceSoundClasses(): array
    {
        return [
            // It cannot tell an announcement over the band from singing (4735); refusing would leave the split.
            'leader speaking' => [0.05, 0.85, 105.0],
            'leader over an intro' => [0.75, 0.75, 105.0],
            // The end of "Let's stand and sing.", as a_song_start_drops_the_rest_of_a_split_sentence asserts.
            'announcement classified as music' => [0.8, 0.05, 101.5],
            'unknown' => [0.05, 0.05, 105.0],
        ];
    }

    public static function songSentenceStarts(): array
    {
        $words = [
            ['start' => 100.0, 'end' => 100.3, 'word' => " Let's"],
            ['start' => 100.3, 'end' => 100.7, 'word' => ' stand'],
            ['start' => 100.9, 'end' => 101.1, 'word' => ' and'],
            ['start' => 101.1, 'end' => 101.5, 'word' => ' sing.'],
            ['start' => 103.0, 'end' => 103.6, 'word' => ' Praise'],
            ['start' => 103.6, 'end' => 104.0, 'word' => ' the'],
            ['start' => 104.0, 'end' => 105.0, 'word' => ' Lord.'],
        ];
        $unpunctuated = $words;
        $unpunctuated[3]['word'] = ' sing';
        $unfinished = array_slice($unpunctuated, 0, 3);
        $smeared = $words;
        $smeared[1]['end'] = 103.0;
        $zeroLength = $words;
        array_splice($zeroLength, 4, 0, [['start' => 102.0, 'end' => 102.0, 'word' => ' phantom']]);

        return [
            'inside a word in a music window' => [$words, 100.5, 101.5],
            'between words of the announcement' => [$words, 100.8, 101.5],
            'pause ends an unpunctuated sentence' => [$unpunctuated, 100.8, 101.5],
            'complete sentence already excluded' => [$words, 102.0, 102.0],
            'no evidenced sentence end keeps the existing cut' => [$unfinished, 100.8, 100.8],
            'a smeared word cannot authorise a trim' => [$smeared, 100.5, 100.5],
            'zero-length words do not extend the announcement' => [$zeroLength, 100.8, 101.5],
            'a sentence trim cannot consume the whole song' => [$words, 100.8, 100.8, 101.5],
        ];
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     */
    #[Test]
    #[DataProvider('sentenceEndsAtTheDecodeEdge')]
    public function a_song_start_ignores_a_sentence_end_the_decode_heard_only_in_part(array $cues, array $words, float $original, float $expected): void
    {
        $log = $this->logWithCues($cues);
        $this->bankWindow($log, $original, $words);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => $original, 'end_time' => 4900.0]], songEnds: true);

        $this->assertEqualsWithDelta($expected, $plan['segments'][0]['start_time'], 0.001);
    }

    /** Heard 10-26 (Sentence Starts): B cut mid-sentence where the decode ended inside a cue that ran on. */
    public static function sentenceEndsAtTheDecodeEdge(): array
    {
        return [
            '948 §711: "the song that we play." is 1 s of "played through before the service began."' => [
                [['start' => 1898.44, 'end' => 1901.62, 'text' => "We're going to be looking into that passage of Scripture in"], ['start' => 1901.62, 'end' => 1903.32, 'text' => 'just a few moments.'], ['start' => 1903.54, 'end' => 1906.53, 'text' => "But first we're going to stand and sing the song that we"], ['start' => 1906.53, 'end' => 1910.16, 'text' => 'played through before the service began.']],
                [['start' => 1902.61, 'end' => 1902.61, 'word' => ' A'], ['start' => 1902.69, 'end' => 1902.82, 'word' => ' few'], ['start' => 1902.82, 'end' => 1903.37, 'word' => ' moments,'], ['start' => 1903.48, 'end' => 1903.57, 'word' => ' but'], ['start' => 1903.64, 'end' => 1903.96, 'word' => ' first'], ['start' => 1904.01, 'end' => 1904.08, 'word' => " we're"], ['start' => 1904.12, 'end' => 1904.25, 'word' => ' going'], ['start' => 1904.26, 'end' => 1904.34, 'word' => ' to'], ['start' => 1904.34, 'end' => 1904.62, 'word' => ' stand'], ['start' => 1904.62, 'end' => 1904.79, 'word' => ' and'], ['start' => 1904.8, 'end' => 1905.04, 'word' => ' sing'], ['start' => 1905.04, 'end' => 1905.35, 'word' => ' the'], ['start' => 1905.35, 'end' => 1905.77, 'word' => ' song'], ['start' => 1905.77, 'end' => 1906.25, 'word' => ' that'], ['start' => 1906.25, 'end' => 1906.55, 'word' => ' we'], ['start' => 1906.61, 'end' => 1907.52, 'word' => ' play.']],
                1903.54, 1903.48,
            ],
            '1235 §2916: "Great Is Thy Faith." is 1 s of "Great is Thy Faithfulness."' => [
                [['start' => 662.16, 'end' => 667.92, 'text' => "And it's good for us to sing about the faithfulness of God."], ['start' => 668.04, 'end' => 669.98, 'text' => "And so that's what we're going to do now."], ['start' => 670.06, 'end' => 674.66, 'text' => "We're going to stand and sing a well-known hymn entitled,"], ['start' => 674.66, 'end' => 676.02, 'text' => 'Great is Thy Faithfulness.'], ['start' => 676.18, 'end' => 679.36, 'text' => "And after we've sung it through, we'll sing a little chorus"]],
                [['start' => 669.21, 'end' => 669.28, 'word' => ' Now'], ['start' => 669.38, 'end' => 669.64, 'word' => " we're"], ['start' => 669.64, 'end' => 670.01, 'word' => ' going'], ['start' => 670.01, 'end' => 670.15, 'word' => ' to'], ['start' => 670.15, 'end' => 670.52, 'word' => ' stand'], ['start' => 670.52, 'end' => 670.74, 'word' => ' and'], ['start' => 670.74, 'end' => 671.08, 'word' => ' sing'], ['start' => 671.08, 'end' => 671.16, 'word' => ' a'], ['start' => 671.22, 'end' => 672.68, 'word' => ' well-known'], ['start' => 672.9, 'end' => 673.38, 'word' => ' hymn'], ['start' => 673.38, 'end' => 674.66, 'word' => ' entitled'], ['start' => 674.66, 'end' => 674.98, 'word' => ' Great'], ['start' => 674.98, 'end' => 675.08, 'word' => ' Is'], ['start' => 675.11, 'end' => 675.23, 'word' => ' Thy'], ['start' => 675.3, 'end' => 675.64, 'word' => ' Faith.']],
                670.06, 669.38,
            ],
            '1312 §3962: "the mercy." is 1 s of "the mercy of God."' => [
                [['start' => 322.66, 'end' => 323.8, 'text' => 'Lord.'], ['start' => 325.9, 'end' => 330.04, 'text' => "Our theme for this morning's service is mercy."], ['start' => 330.8, 'end' => 335.73, 'text' => 'And I want us to begin by singing a hymn that picks up on'], ['start' => 335.73, 'end' => 338.16, 'text' => 'the mercy of God.'], ['start' => 338.16, 'end' => 341.76, 'text' => 'Your mercy, my God, is the theme of my song.']],
                [['start' => 325.7, 'end' => 325.7, 'word' => ' Our'], ['start' => 325.85, 'end' => 325.92, 'word' => ' theme'], ['start' => 325.92, 'end' => 326.3, 'word' => ' for'], ['start' => 326.3, 'end' => 326.81, 'word' => ' this'], ['start' => 327.21, 'end' => 327.95, 'word' => " morning's"], ['start' => 327.95, 'end' => 328.84, 'word' => ' service'], ['start' => 328.84, 'end' => 329.04, 'word' => ' is'], ['start' => 329.2, 'end' => 329.98, 'word' => ' mercy,'], ['start' => 330.25, 'end' => 330.4, 'word' => ' and'], ['start' => 330.43, 'end' => 330.52, 'word' => ' I'], ['start' => 330.52, 'end' => 330.9, 'word' => ' want'], ['start' => 330.9, 'end' => 331.22, 'word' => ' us'], ['start' => 331.22, 'end' => 331.48, 'word' => ' to'], ['start' => 331.71, 'end' => 332.08, 'word' => ' begin'], ['start' => 332.08, 'end' => 332.32, 'word' => ' by'], ['start' => 332.32, 'end' => 333.17, 'word' => ' singing'], ['start' => 333.17, 'end' => 333.29, 'word' => ' a'], ['start' => 333.29, 'end' => 333.82, 'word' => ' hymn'], ['start' => 333.82, 'end' => 334.59, 'word' => ' that'], ['start' => 334.59, 'end' => 335.1, 'word' => ' picks'], ['start' => 335.29, 'end' => 335.37, 'word' => ' up'], ['start' => 335.37, 'end' => 335.57, 'word' => ' on'], ['start' => 335.57, 'end' => 335.83, 'word' => ' the'], ['start' => 335.86, 'end' => 336.72, 'word' => ' mercy.']],
                330.793, 330.9,
            ],
            '1222 §2734: "worthy to be..." is 1 s of a longer line' => [
                [['start' => 342.26, 'end' => 345.74, 'text' => 'Let us remain standing as we sing,'], ['start' => 345.86, 'end' => 348.52, 'text' => 'Worthy, oh worthy are you Lord.'], ['start' => 348.62, 'end' => 352.42, 'text' => 'Worthy to be thanked and praised and worshipped and adored.']],
                [['start' => 345.01, 'end' => 345.15, 'word' => ' We'], ['start' => 345.15, 'end' => 345.83, 'word' => ' sing,'], ['start' => 345.83, 'end' => 346.2, 'word' => ' worthy,'], ['start' => 346.2, 'end' => 346.41, 'word' => ' oh'], ['start' => 346.48, 'end' => 347.3, 'word' => ' worthy'], ['start' => 347.3, 'end' => 347.64, 'word' => ' are'], ['start' => 347.78, 'end' => 348.02, 'word' => ' you'], ['start' => 348.02, 'end' => 348.66, 'word' => ' Lord,'], ['start' => 348.66, 'end' => 349.09, 'word' => ' worthy'], ['start' => 349.09, 'end' => 349.25, 'word' => ' to'], ['start' => 349.25, 'end' => 349.48, 'word' => ' be...']],
                345.86, 345.83,
            ],
            '986 §1125: a title the decode heard to the end of its cue still moves' => [
                [['start' => 247.5, 'end' => 250.8, 'text' => "Let's stand and sing together number 103B"], ['start' => 251.56, 'end' => 256.58, 'text' => 'in the praise hymn, but praise my soul, the King of heaven.']],
                [['start' => 250.69, 'end' => 251.56, 'word' => ' 103b'], ['start' => 251.56, 'end' => 251.68, 'word' => ' in'], ['start' => 251.68, 'end' => 251.83, 'word' => ' the'], ['start' => 251.96, 'end' => 252.23, 'word' => ' praise'], ['start' => 252.23, 'end' => 252.5, 'word' => ' hymn'], ['start' => 252.5, 'end' => 252.84, 'word' => ' book,'], ['start' => 252.93, 'end' => 253.47, 'word' => ' Praise'], ['start' => 253.47, 'end' => 253.68, 'word' => ' my'], ['start' => 253.68, 'end' => 254.4, 'word' => ' soul,'], ['start' => 254.53, 'end' => 254.62, 'word' => ' the'], ['start' => 254.94, 'end' => 255.32, 'word' => ' King'], ['start' => 255.32, 'end' => 255.52, 'word' => ' of'], ['start' => 255.54, 'end' => 256.58, 'word' => ' heaven.']],
                251.56, 256.58,
            ],
            '1223 §2751: a title ending with its cue still moves' => [
                [['start' => 811.92, 'end' => 815.78, 'text' => 'our next song, number 462 in the praise hymn books.'], ['start' => 815.84, 'end' => 820.48, 'text' => 'I know that my Redeemer lives.'], ['start' => 821.18, 'end' => 822.26, 'text' => "Let's stand and sing."]],
                [['start' => 814.98, 'end' => 815.31, 'word' => ' Praise'], ['start' => 815.31, 'end' => 815.55, 'word' => ' him'], ['start' => 815.55, 'end' => 816.1, 'word' => ' because'], ['start' => 816.1, 'end' => 816.18, 'word' => ' I'], ['start' => 816.18, 'end' => 816.51, 'word' => ' know'], ['start' => 816.51, 'end' => 817.37, 'word' => ' that'], ['start' => 817.42, 'end' => 817.9, 'word' => ' my'], ['start' => 817.9, 'end' => 819.1, 'word' => ' Redeemer'], ['start' => 819.1, 'end' => 820.48, 'word' => ' lives.']],
                815.84, 820.48,
            ],
        ];
    }

    public static function smearedStarts(): array
    {
        return [
            '932 speech at the start keeps it' => [[[400, 410, 0.7, 0.1], [410, 440, 0.2, 0.45]], 415.68],
            'a song outro at the start lets the move stand' => [[[400, 430, 0.8, 0.1], [430, 440, 0.1, 0.8]], 434.81],
        ];
    }

    #[Test]
    public function absent_cache_blocks_instead_of_using_whole_cues(): void
    {
        $log = $this->log(['start' => 99.0, 'end' => 101.0, 'text' => 'Amen']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('edge_word_timings_missing');
        app(CueSafeExtractionPlan::class)->forSpans($log, [['start_time' => 100.0, 'end_time' => 200.0]]);
    }

    #[Test]
    public function no_words_preserves_whole_cue_and_records_the_reason(): void
    {
        $cue = ['start' => 99.0, 'end' => 101.0, 'text' => 'Amen'];
        $log = $this->log($cue);
        $this->bank($log, $cue, []);
        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 100.0, 'end_time' => 200.0]]);
        $this->assertSame(99.0, $plan['segments'][0]['start_time']);
        $this->assertSame('no_words_whole_cue', $plan['cue_edge_widening'][0]['reason']);
    }

    #[Test]
    public function cache_identity_binds_the_model_and_media_processing_version(): void
    {
        config(['media-processing.service_structure.transcription_service' => 'local']);
        $cue = ['start' => 99.0, 'end' => 101.0, 'text' => 'Amen'];
        $log = $this->log($cue);
        $this->bank($log, $cue, []);
        config(['media-processing.transcription.local_whisper_model' => 'different']);
        $this->expectExceptionMessage('edge_word_timings_missing');
        app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 100.0, 'end_time' => 200.0]]);
    }

    #[Test]
    public function changed_processing_version_cannot_reuse_edge_evidence(): void
    {
        $cue = ['start' => 99.0, 'end' => 101.0, 'text' => 'Amen'];
        $log = $this->log($cue);
        $this->bank($log, $cue, []);
        config(['media-processing.media_processing_version' => 999]);
        $this->expectExceptionMessage('edge_word_timings_missing');
        app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 100.0, 'end_time' => 200.0]]);
    }

    #[Test]
    public function sub_millisecond_cue_noise_does_not_widen_a_no_words_edge(): void
    {
        $cue = ['start' => 99.0, 'end' => 101.000000000001, 'text' => 'Amen'];
        $log = $this->log($cue);
        $this->bank($log, $cue, []);
        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 10.0, 'end_time' => 101.0]]);
        // The line's end and its tail room (register E8), not the cue's noise.
        $this->assertEqualsWithDelta(101.3, $plan['segments'][0]['end_time'], 0.0001);
    }

    #[Test]
    public function disagreeing_words_still_supply_the_pause_and_are_audited(): void
    {
        $cue = ['start' => 99.0, 'end' => 101.0, 'text' => 'Amen'];
        $log = $this->log($cue);
        $this->bank($log, $cue, [['start' => 99.0, 'end' => 99.5, 'word' => 'Thanks']]);
        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 100.0, 'end_time' => 200.0]]);
        $this->assertSame(100.0, $plan['segments'][0]['start_time']);
        $this->assertTrue($plan['cue_edge_widening'][0]['text_disagreement']);
        $this->assertSame('Thanks', $plan['cue_edge_widening'][0]['word_before']['word']);
    }

    #[Test]
    public function candidate_preparation_banks_new_prayer_window_without_installing_text(): void
    {
        $log = $this->log(['start' => 403.1, 'end' => 408.0, 'text' => 'The service continues.']);
        $log->writeProcessingMetadata(fn (array $metadata): array => [...$metadata,
            'service_artifacts' => [['kind' => 'audio', 'disk' => 'local', 'path' => 'service-audio/test.mp3']]]);
        $candidate = ChurchServiceTranscript::fromCues([
            ['start' => 351.62, 'end' => 353.26, 'text' => "Let's join together in prayer."],
        ], 500, 'local_whisper');
        $extractor = \Mockery::mock(ServiceAudioWindowExtractor::class);
        $extractor->shouldReceive('extract')->once()->with('/audio.mp3', 350.62, 354.26, $log->processing_id)->andReturn('/window.mp3');
        $extractor->shouldReceive('delete')->once()->with('/window.mp3');
        $storage = \Mockery::mock(StorageAdapterHelper::class);
        $storage->shouldReceive('downloadToTemp')->once()->andReturn('/audio.mp3');
        $storage->shouldReceive('isS3CompatibleDisk')->once()->andReturn(false);
        $whisper = \Mockery::mock(LocalWhisperServiceTranscriptionService::class);
        $whisper->shouldReceive('transcribeEdgeWindow')->once()->andReturn([['start' => 1.0, 'end' => 1.4, 'word' => "Let's"]]);
        $service = new PrepareOutputEdgeWordTimings(app(OutputEdgeWordTimings::class), $whisper, $extractor, app(ServiceArtifactStorage::class), $storage);
        $song = [['start_time' => 300.0, 'end_time' => 350.0]];
        $planner = app(CueSafeExtractionPlan::class);
        $speechAfter = static function (?ChurchServiceTranscript $transcript) use ($log): ?float {
            $evidence = OutputEdgeEvidence::of($log->fresh(), $transcript);

            return app(SpeechAfterSong::class)->after($evidence, $evidence->cues(), 350.0, $evidence->levels(), $evidence->timeline())['start'] ?? null;
        };
        self::assertNull($speechAfter(null));
        self::assertSame(351.62, $speechAfter($candidate));
        try {
            $planner->forSpans($log->fresh(), $song, songEnds: true, transcript: $candidate);
            self::fail('A new prayer edge must require its exact word evidence.');
        } catch (OutputEdgeTimingsMissing $exception) {
            self::assertStringContainsString('350.620000', $exception->getMessage());
        }
        $spans = [['start_time' => 351.62, 'end_time' => 351.62]];
        self::assertSame(1, $service->prepare($log->fresh(), $spans, $candidate)['decoded']);
        self::assertSame(0, $service->prepare($log->fresh(), $spans, $candidate)['decoded']);
        self::assertSame("Let's", app(OutputEdgeWordTimings::class)->read($log->fresh(), ['start' => 350.62, 'end' => 354.26])['words'][0]['word']);
        $plan = $planner->forSpans($log->fresh(), $song, songEnds: true, transcript: $candidate);
        self::assertSame('song_end_speech', $plan['cue_edge_widening'][0]['reason']);
        self::assertLessThanOrEqual(351.62, $plan['segments'][0]['end_time']);
        self::assertSame('temp/edge-test.json', $log->fresh()->serviceTranscriptPath());
    }

    #[Test]
    public function preparation_maps_window_words_back_to_service_time_and_reuses_its_cache(): void
    {
        $cue = ['start' => 99.0, 'end' => 101.0, 'text' => 'Amen'];
        $log = $this->log($cue);
        $log->writeProcessingMetadata(fn (array $metadata): array => [...$metadata,
            'service_artifacts' => [['kind' => 'audio', 'disk' => 'local', 'path' => 'service-audio/test.mp3']]]);
        $extractor = \Mockery::mock(ServiceAudioWindowExtractor::class);
        $extractor->shouldReceive('extract')->once()->with('/audio.mp3', 98.0, 102.0, $log->processing_id)->andReturn('/window.mp3');
        $extractor->shouldReceive('delete')->once()->with('/window.mp3');
        $storage = \Mockery::mock(StorageAdapterHelper::class);
        $storage->shouldReceive('downloadToTemp')->once()->andReturn('/audio.mp3');
        $storage->shouldReceive('isS3CompatibleDisk')->once()->andReturn(false);
        $whisper = \Mockery::mock(LocalWhisperServiceTranscriptionService::class);
        $whisper->shouldReceive('transcribeEdgeWindow')->once()->with('/window.mp3')->andReturn([['start' => 1.0, 'end' => 1.5, 'word' => 'Amen']]);
        $service = new PrepareOutputEdgeWordTimings(app(OutputEdgeWordTimings::class), $whisper, $extractor, app(ServiceArtifactStorage::class), $storage);
        $spans = [['start_time' => 100.0, 'end_time' => 200.0]];
        $this->assertSame(1, $service->prepare($log->fresh(), $spans)['decoded']);
        $this->assertSame(0, $service->prepare($log->fresh(), $spans)['decoded']);
        $payload = app(OutputEdgeWordTimings::class)->read($log->fresh(), ['start' => 98.0, 'end' => 102.0]);
        $this->assertEquals([['start' => 99.0, 'end' => 99.5, 'word' => 'Amen']], $payload['words']);
        $this->assertSame('temp/edge-test.json', $log->fresh()->serviceTranscriptPath());
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    #[TestWith([false, true])]
    #[TestWith([true, false, true])]
    public function impossible_windows_retry_on_shifted_audio_and_cache_the_outcome(bool $recover, bool $long = false, bool $straddled = false): void
    {
        $end = $long ? 112.0 : 102.0;
        $cue = ['start' => 99.0, 'end' => $end - 1, 'text' => 'Amen'];
        $log = $this->log($cue);
        $log->writeProcessingMetadata(fn (array $metadata): array => [...$metadata,
            'service_artifacts' => [['kind' => 'audio', 'disk' => 'local', 'path' => 'service-audio/test.mp3']]]);
        $this->bank($log, $cue, [['start' => 98.0, 'end' => 101.2, 'word' => 'Amen']]);
        $needs = new EvidenceNeeds;
        $evidence = new OutputEdgeEvidence($log->fresh(), needs: $needs);
        $spans = [['start_time' => 99.0, 'end_time' => 200.0]];
        app(CueSafeExtractionPlan::class)->askAtEdges($evidence, $spans);
        $windows = array_filter($needs->windowsAt(EvidenceStage::Words),
            static fn (array $window): bool => $window['start'] === 98.0 && $window['end'] === $end);
        self::assertCount(1, $windows);
        $extractor = \Mockery::mock(ServiceAudioWindowExtractor::class);
        $starts = $recover ? [95.0, 92.0] : [95.0, 92.0, 89.0];
        foreach ($starts as $from) {
            $extractor->shouldReceive('extract')->once()->with('/audio.mp3', $from, $end, $log->processing_id)->ordered()->andReturn('/window.mp3');
        }
        $extractor->shouldReceive('delete')->times(count($starts))->with('/window.mp3');
        $storage = \Mockery::mock(StorageAdapterHelper::class);
        $storage->shouldReceive('downloadToTemp')->once()->andReturn('/audio.mp3');
        $storage->shouldReceive('isS3CompatibleDisk')->once()->andReturn(false);
        $whisper = \Mockery::mock(LocalWhisperServiceTranscriptionService::class);
        $stack = array_fill(0, 3, ['start' => 1.0, 'end' => 1.0, 'word' => 'word']);
        $whisper->shouldReceive('transcribeEdgeWindow')->andReturn(
            $straddled ? [['start' => 2.9, 'end' => 3.1, 'word' => 'Amen'], ['start' => 3.2, 'end' => 3.6, 'word' => 'friends']]
                : [['start' => 3.0, 'end' => 6.2, 'word' => 'Amen']],
            $recover ? [['start' => 7.0, 'end' => 7.5, 'word' => 'Amen']] : $stack,
        );
        $service = new PrepareOutputEdgeWordTimings(app(OutputEdgeWordTimings::class), $whisper, $extractor, app(ServiceArtifactStorage::class), $storage);
        $this->assertSame(1, $service->prepareWindows($log->fresh(), $windows)['decoded']);
        $this->assertSame(0, $service->prepareWindows($log->fresh(), $windows)['decoded']);
        $replay = new OutputEdgeEvidence($log->fresh());
        $opening = $replay->timingWindow($replay->cues(), 99.0, spokenStart: true);
        self::assertSame(array_values($windows)[0], $opening);
        $payload = $replay->decode($opening);
        if (! $recover) {
            self::assertTrue($payload['unusable']);
            self::assertSame([], $payload['words']);
            self::assertSame([], $payload['tokens']);

            return;
        }
        $this->assertEquals([['start' => 99.0, 'end' => 99.5, 'word' => 'Amen']], $payload['words']);
        $this->assertSame('temp/edge-test.json', $log->fresh()->serviceTranscriptPath());
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_spoken_opening_with_impossible_words_is_marked_and_tried_again(bool $recover): void
    {
        $cue = ['start' => 99.0, 'end' => 110.0, 'text' => 'Welcome friends.'];
        $log = $this->log($cue);
        $log->writeProcessingMetadata(fn (array $m): array => [...$m,
            'service_artifacts' => [['kind' => 'audio', 'disk' => 'local', 'path' => 'service-audio/test.mp3']]]);
        $extractor = \Mockery::mock(ServiceAudioWindowExtractor::class);
        $starts = $recover ? [98.0, 95.0] : [98.0, 95.0, 92.0, 89.0];
        foreach ($starts as $from) {
            $extractor->shouldReceive('extract')->once()->with('/audio.mp3', $from, 111.0, $log->processing_id)->ordered()->andReturn('/window.mp3');
        }
        $extractor->shouldReceive('delete')->times(count($starts));
        $storage = \Mockery::mock(StorageAdapterHelper::class);
        $storage->shouldReceive('downloadToTemp')->andReturn('/audio.mp3');
        $storage->shouldReceive('isS3CompatibleDisk')->andReturn(false);
        $whisper = \Mockery::mock(LocalWhisperServiceTranscriptionService::class);
        $broken = [['start' => 1.0, 'end' => 1.6, 'word' => 'Welcome'], ['start' => 1.6, 'end' => 10.0, 'word' => 'friends']];
        $whisper->shouldReceive('transcribeEdgeWindow')->andReturn($broken, $recover ? [
            ['start' => 4.0, 'end' => 4.5, 'word' => 'Welcome'], ['start' => 4.5, 'end' => 5.0, 'word' => 'friends'],
        ] : array_fill(0, 3, ['start' => 10.0, 'end' => 10.0, 'word' => 'word']));
        $service = new PrepareOutputEdgeWordTimings(app(OutputEdgeWordTimings::class), $whisper, $extractor, app(ServiceArtifactStorage::class), $storage);
        foreach ([false, true] as $retry) {
            $needs = new EvidenceNeeds;
            $evidence = new OutputEdgeEvidence($log->fresh(), needs: $needs);
            $evidence->askAround([$cue], 99.0, spokenStart: true);
            $windows = array_filter($needs->windowsAt(EvidenceStage::Words),
                static fn (array $window): bool => $window['start'] === 98.0 && $window['end'] === 111.0);
            self::assertCount(1, $windows);
            $window = array_values($windows)[0];
            self::assertSame($retry, isset($window['window_rule']));
            $service->prepareWindows($log->fresh(), $windows);
            $result = (new OutputEdgeEvidence($log->fresh()))->decode($window);
            self::assertSame(! $retry || ! $recover, $result['unusable']);
            // The first decode is kept with its bad stretch marked. A retry that never passes keeps nothing.
            self::assertSame($retry && ! $recover ? [] : ['Welcome', 'friends'], array_column($result['spoken_words'], 'word'));
            if (! $retry) {
                self::assertEqualsWithDelta([[99.6, 111.0]], $result['unusable_stretches'], 0.001);
            }
        }
    }

    #[Test]
    public function long_singing_and_sound_labels_do_not_request_spoken_retries(): void
    {
        $cue = ['start' => 99.0, 'end' => 110.0, 'text' => 'Amen'];
        $log = $this->log($cue);
        $this->bank($log, $cue, [['start' => 99.0, 'end' => 107.0, 'word' => 'Amen']]);
        $needs = new EvidenceNeeds;
        $evidence = new OutputEdgeEvidence($log->fresh(), needs: $needs);
        app(CueSafeExtractionPlan::class)->askAtEdges($evidence, [['start_time' => 99.0, 'end_time' => 200.0]], songEnds: true);
        self::assertNotContains(OutputEdgeWordTimings::SPOKEN_RETRY, array_column($needs->windowsAt(EvidenceStage::Words), 'window_rule'));
        self::assertFalse(OutputEdgeWordTimings::impossibleOpening([
            ['start' => 98.0, 'end' => 106.0, 'word' => '*music*'],
            ['start' => 106.0, 'end' => 106.5, 'word' => 'Amen'],
        ]));
        self::assertTrue(OutputEdgeWordTimings::impossibleOpening(array_fill(0, 3, ['start' => 106.0, 'end' => 106.0, 'word' => 'word'])));
    }

    #[Test]
    #[TestWith([false, true])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([false, true, true])]
    #[TestWith([false, false, true])]
    public function a_retry_preserves_the_existing_reason_and_never_adds_quiet(bool $later, bool $failed, bool $clear = false): void
    {
        $cue = ['start' => 3000.0, 'end' => 3012.0, 'text' => 'Welcome friends.'];
        $log = $this->log($cue);
        $log->update(['audio_timeline_path' => 'service-transcripts/edge-test.classes.json']);
        $voice = $clear ? 3010 : ($later ? 3005 : 3000);
        Storage::disk('local')->put('service-transcripts/edge-test.classes.json', AudioTimelineFixture::json([[2995, $voice, 0.8, 0.05], [$voice, 3015, 0.1, 0.9]], 5000.0));
        $this->bank($log, $cue, [['start' => 3000.0, 'end' => 3012.0, 'word' => 'Welcome']]);
        $spans = [['start_time' => 3000.0, 'end_time' => 4000.0]];
        if ($later) {
            $this->withLevels($log, []);
            array_unshift($spans, ['start_time' => 2100.0, 'end_time' => 2500.0]);
            $check = app(JoinSpeechEvidence::class);
            $join = ['end' => 2500.0, 'start' => 3000.0, 'touching' => false, 'dead_start' => 10.0, 'dead_end' => 0.0, 'dead_speech' => 10.0, 'evidence' => 'complete', 'start_cuts_in' => false, 'evidence_identity' => $check->evidenceIdentity($log, 2500.0, 3000.0)];
            $log->writeProcessingMetadata(static fn (array $m): array => [...$m, 'join_check' => ['rule' => $check::RULE, 'joins' => [$join]]]);
        }
        $planner = app(CueSafeExtractionPlan::class);
        $before = $planner->forSpans($log->fresh(), $spans);
        $words = app(OutputEdgeWordTimings::class);
        $identity = $words->identity($log, ['start' => 2999.0, 'end' => 3013.0, 'window_rule' => OutputEdgeWordTimings::SPOKEN_RETRY]);
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $words->kind($identity), [
            'identity' => $identity, 'unusable' => $failed, 'clip_start' => 2996.0,
            'words' => $failed ? [] : [['start' => 3009.0, 'end' => 3009.5, 'word' => 'Welcome'], ['start' => 3009.6, 'end' => 3010.0, 'word' => 'friends']],
        ]);
        $after = $planner->forSpans($log->fresh(), $spans);
        if ($later) {
            self::assertGreaterThan(3004.5, $before['segments'][1]['start_time']);
        }
        self::assertSame([], CueSafeExtractionPlan::unresolvedEdges($after['cue_edge_widening']));
        if ($clear) {
            self::assertSame($failed ? 3009.5 : 3008.5, $after['segments'][0]['start_time']);

            return;
        }
        self::assertSame($before['segments'], $after['segments']);
        self::assertSame($before['cue_edge_widening'], $after['cue_edge_widening']);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function other_windows_retry_impossible_times_without_losing_words(bool $aligned): void
    {
        $log = $this->log(['start' => 99.0, 'end' => 101.0, 'text' => 'Amen']);
        $log->writeProcessingMetadata(fn (array $metadata): array => [...$metadata,
            'service_artifacts' => [['kind' => 'audio', 'disk' => 'local', 'path' => 'service-audio/test.mp3']]]);
        $extractor = \Mockery::mock(ServiceAudioWindowExtractor::class);
        foreach ($aligned ? [98, 95, 92] : [98, 95, 92, 89] as $from) {
            $extractor->shouldReceive('extract')->once()->with('/audio.mp3', (float) $from, 110.0, $log->processing_id)->ordered()->andReturn('/window.mp3');
        }
        $extractor->shouldReceive('delete')->times($aligned ? 3 : 4);
        $storage = \Mockery::mock(StorageAdapterHelper::class);
        $storage->shouldReceive('downloadToTemp')->once()->andReturn('/audio.mp3');
        $storage->shouldReceive('isS3CompatibleDisk')->once()->andReturn(false);
        $whisper = \Mockery::mock(LocalWhisperServiceTranscriptionService::class);
        $whisper->shouldReceive('transcribeEdgeWindow')->andReturn(
            [['start' => 1.0, 'end' => 5.0, 'word' => 'Amen', ...($aligned ? ['aligned_end' => 1.6] : [])]],
            [['start' => 4.0, 'end' => 4.5, 'word' => 'Other', 'aligned_end' => 4.4]],
            $aligned ? [['start' => 7.0, 'end' => 7.5, 'word' => 'Amen', 'aligned_end' => 7.4]]
                : array_fill(0, 3, ['start' => 10.0, 'end' => 10.0, 'word' => 'Amen']),
        );
        $evidence = app(OutputEdgeWordTimings::class);
        $service = new PrepareOutputEdgeWordTimings($evidence, $whisper, $extractor, app(ServiceArtifactStorage::class), $storage);
        $window = ['start' => 98.0, 'end' => 110.0];
        if ($aligned) {
            $window += ['window_rule' => SongEndSpeechOnset::RULE, 'word_timing' => SongEndSpeechOnset::WORD_TIMING];
        }
        $windows = [$evidence->kind($evidence->identity($log, $window)) => $window];
        $service->prepareWindows($log->fresh(), $windows);
        $result = $evidence->read($log->fresh(), $window);
        self::assertSame(! $aligned, $result['unusable']);
        self::assertEquals($aligned ? [['start' => 99.0, 'end' => 99.5, 'word' => 'Amen', 'aligned_end' => 99.4]]
            : [['start' => 99.0, 'end' => 103.0, 'word' => 'Amen']], $result['tokens']);
        self::assertSame($aligned ? null : [[98.0, 110.0]], $result['unusable_stretches'] ?? null);
        self::assertSame(0, $service->prepareWindows($log->fresh(), $windows)['decoded']);
    }

    /**
     * RA3, 11-08: a window that asks for aligned word timing is decoded on the aligned server, its
     * aligned ends map to service time, and a plain decode of the same span never stands in for it.
     */
    #[Test]
    public function an_aligned_window_is_decoded_aligned_and_read_only_as_aligned(): void
    {
        $cue = ['start' => 99.0, 'end' => 101.0, 'text' => 'Amen'];
        $log = $this->log($cue);
        $log->writeProcessingMetadata(fn (array $metadata): array => [...$metadata,
            'service_artifacts' => [['kind' => 'audio', 'disk' => 'local', 'path' => 'service-audio/test.mp3']]]);
        $extractor = \Mockery::mock(ServiceAudioWindowExtractor::class);
        $extractor->shouldReceive('extract')->once()->with('/audio.mp3', 98.0, 110.0, $log->processing_id)->andReturn('/window.mp3');
        $extractor->shouldReceive('delete')->once()->with('/window.mp3');
        $storage = \Mockery::mock(StorageAdapterHelper::class);
        $storage->shouldReceive('downloadToTemp')->once()->andReturn('/audio.mp3');
        $storage->shouldReceive('isS3CompatibleDisk')->once()->andReturn(false);
        $whisper = \Mockery::mock(LocalWhisperServiceTranscriptionService::class);
        $whisper->shouldReceive('transcribeEdgeWindow')->once()->with('/window.mp3', true)
            ->andReturn([['start' => 1.0, 'end' => 2.9, 'word' => ' Amen', 'aligned_end' => 1.6]]);
        $service = new PrepareOutputEdgeWordTimings(app(OutputEdgeWordTimings::class), $whisper, $extractor, app(ServiceArtifactStorage::class), $storage);
        $aligned = ['start' => 98.0, 'end' => 110.0, 'window_rule' => SongEndSpeechOnset::RULE, 'word_timing' => SongEndSpeechOnset::WORD_TIMING];

        $evidence = app(OutputEdgeWordTimings::class);
        $kind = $evidence->kind($evidence->identity($log, $aligned));

        $this->assertSame(1, $service->prepareWindows($log->fresh(), [$kind => $aligned])['decoded']);

        $this->assertEquals([['start' => 99.0, 'end' => 100.9, 'word' => ' Amen', 'aligned_end' => 99.6]], $evidence->read($log->fresh(), $aligned)['tokens']);
        $this->expectException(OutputEdgeTimingsMissing::class);
        $evidence->read($log->fresh(), array_diff_key($aligned, ['word_timing' => true]));
    }

    /**
     * R20: the two kinds of aligned word timing never stand in for each other.
     */
    #[Test]
    public function words_banked_as_dtw_are_not_read_for_the_openai_word_timing_and_vice_versa(): void
    {
        $cue = ['start' => 99.0, 'end' => 101.0, 'text' => 'Amen'];
        $log = $this->log($cue);
        $evidence = app(OutputEdgeWordTimings::class);
        $dtw = ['start' => 98.0, 'end' => 110.0, 'window_rule' => SongEndSpeechOnset::RULE, 'word_timing' => 'dtw'];
        $openai = [...$dtw, 'word_timing' => 'whisper-1-word-end'];
        $words = [['start' => 99.0, 'end' => 99.5, 'word' => ' Amen', 'aligned_end' => 99.5]];

        $bank = function (array $window) use ($evidence, $log, $words): void {
            $identity = $evidence->identity($log, $window);
            app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'words' => $words,
                'compute_seconds' => 0.1, 'recorded_at' => now()->toIso8601String()], ['model' => $identity['model']]);
        };
        $missing = function (array $window) use ($evidence, $log): bool {
            try {
                $evidence->read($log->fresh(), $window);

                return false;
            } catch (OutputEdgeTimingsMissing) {
                return true;
            }
        };

        $bank($dtw);
        $this->assertFalse($missing($dtw));
        $this->assertTrue($missing($openai), 'A dtw bank must not satisfy a whisper-1 read.');

        $bank($openai);
        $this->assertFalse($missing($openai));
        $this->assertFalse($missing($dtw));
    }

    #[Test]
    public function preparation_uses_the_configured_openai_provider_without_local_whisper(): void
    {
        config(['media-processing.service_structure.transcription_service' => 'openai',
            'media-processing.service_structure.transcription_model' => 'whisper-1',
            'media-processing.transcription.openai_api_key' => 'test-key']);
        Http::preventStrayRequests();
        $cue = ['start' => 99.0, 'end' => 101.0, 'text' => 'Amen'];
        $log = $this->log($cue);
        $log->writeProcessingMetadata(fn (array $metadata): array => [...$metadata,
            'service_artifacts' => [['kind' => 'audio', 'disk' => 'local', 'path' => 'service-audio/test.mp3']]]);
        $audio = tempnam(sys_get_temp_dir(), 'edge-provider-');
        file_put_contents($audio, 'edge audio');
        $extractor = \Mockery::mock(ServiceAudioWindowExtractor::class);
        $extractor->shouldReceive('extract')->once()->andReturn($audio);
        $extractor->shouldReceive('delete')->once()->with($audio);
        $this->app->instance(ServiceAudioWindowExtractor::class, $extractor);
        $storage = \Mockery::mock(StorageAdapterHelper::class);
        $storage->shouldReceive('downloadToTemp')->once()->andReturn('/audio.mp3');
        $storage->shouldReceive('isS3CompatibleDisk')->once()->andReturn(false);
        $this->app->instance(StorageAdapterHelper::class, $storage);
        OpenAI::fake([
            TranscriptionResponse::fake(['words' => [['start' => 1.0, 'end' => 1.5, 'word' => 'Amen']]]),
        ]);
        try {
            app(PrepareOutputEdgeWordTimings::class)->prepare($log->fresh(), [['start_time' => 100.0, 'end_time' => 200.0]]);
            $payload = app(OutputEdgeWordTimings::class)->read($log->fresh(), ['start' => 98.0, 'end' => 102.0]);
            $this->assertSame([['start' => 99.0, 'end' => 99.5, 'word' => 'Amen']], $payload['words']);
            $this->assertSame('openai', $payload['identity']['provider']);
            $this->assertSame('whisper-1', $payload['identity']['model']);
            $this->assertSame('temp/edge-test.json', $log->fresh()->serviceTranscriptPath());
            $this->assertNotContains('raw', array_column(ServiceArtifactStorage::recordedFor($log->fresh()), 'kind'));
            Http::assertNothingSent();
        } finally {
            unlink($audio);
        }
    }

    #[Test]
    public function changing_provider_with_the_same_model_name_cannot_reuse_cached_words(): void
    {
        config(['media-processing.service_structure.transcription_service' => 'local',
            'media-processing.transcription.local_whisper_model' => 'same-model',
            'media-processing.service_structure.transcription_model' => 'same-model']);
        $cue = ['start' => 99.0, 'end' => 101.0, 'text' => 'Amen'];
        $log = $this->log($cue);
        $this->bank($log, $cue, []);
        config(['media-processing.service_structure.transcription_service' => 'openai']);
        $this->expectExceptionMessage('edge_word_timings_missing');
        app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 100.0, 'end_time' => 200.0]]);
    }

    #[Test]
    public function legacy_local_edge_receipts_keep_their_original_cache_identity(): void
    {
        config(['media-processing.service_structure.transcription_service' => 'local']);
        $cue = ['start' => 99.0, 'end' => 101.0, 'text' => 'Amen'];
        $log = $this->log($cue);
        $identity = ['processing_id' => $log->processing_id, 'start' => 98.0, 'end' => 102.0,
            'model' => (string) config('media-processing.transcription.local_whisper_model', 'small'), 'media_processing' => MediaProcessingVersion::signature()];
        $evidence = app(OutputEdgeWordTimings::class);
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'words' => []]);
        $this->assertSame($identity, $evidence->identity($log, ['start' => 98.0, 'end' => 102.0]));
        $this->assertSame([], $evidence->read($log->fresh(), ['start' => 98.0, 'end' => 102.0])['words']);
    }

    /**
     * 1023's sermon opened on 16 s of a muted feed while the children went out: the first cue and
     * its decoded "Well," were stretched back over the silence, and the cut began there (operator
     * listening, 2026-10-15: "there's no speech in the first two clips"). Single-frame noises in the
     * dead feed are not sound.
     */
    #[Test]
    public function a_start_in_a_dead_feed_moves_to_where_the_speech_is_heard(): void
    {
        $log = $this->deadFeedStart();
        $this->withLevels($log, [[2121.0, 2149.4, null], [2143.5, 2143.6, -40.0], [2149.4, 2200.0, -30.0]]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2133.5, 'end_time' => 3735.0]]);

        $this->assertEqualsWithDelta(2149.1, $plan['segments'][0]['start_time'], 0.001);
        $this->assertSame(2149.1, round($plan['cue_edge_widening'][0]['dead_feed']['time'], 3));
    }

    /** #1523: the check on an opening a dead feed exposed says so on the edge when it had no words to read. */
    #[Test]
    public function an_opening_after_a_dead_feed_records_that_its_words_were_missing(): void
    {
        $log = $this->laterLineStretchedOverADeadFeed();
        $log->forceFill(['audio_timeline_path' => 'temp/timeline.json'])->save();
        Storage::disk('local')->put('temp/timeline.json', AudioTimelineFixture::json([[0, 5000, 0.01, 0.9]], 5000.0));
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::ShortTalk, 'start_time' => 2133.5, 'end_time' => 2200.0]);
        $this->withLevels($log, [[2121.0, 2149.4, null], [2149.4, 2200.0, -30.0]]);
        $opening = static fn (): array => app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2133.5, 'end_time' => 3735.0]])['cue_edge_widening'][0]['dead_feed'];

        $this->assertSame('words_missing', $opening()['unchecked'] ?? null);

        $evidence = app(OutputEdgeWordTimings::class);
        $identity = $evidence->identity($log, $evidence->timingWindow($evidence->cues($log), 2149.1, 5000.0));
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'compute_seconds' => 1.0, 'words' => [
            ['start' => 2149.6, 'end' => 2150.0, 'word' => ' Well,'], ['start' => 2150.1, 'end' => 2150.5, 'word' => ' salt'], ['start' => 2150.5, 'end' => 2150.7, 'word' => ' in'],
        ]]);

        $this->assertArrayNotHasKey('unchecked', $opening());
    }

    /** #1523: a talk's opening after a dead feed is asked about, as a sermon's is. */
    #[Test]
    public function a_talks_opening_after_a_dead_feed_is_asked_about(): void
    {
        $log = $this->laterLineStretchedOverADeadFeed();
        $talk = ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::ShortTalk, 'start_time' => 2133.5, 'end_time' => 2200.0]);
        $openings = static fn (): array => array_values(array_filter(app(SpokenEdgeSentenceCheck::class)->outputEdges($log->fresh(), [$talk->fresh()], []),
            static fn (array $edge): bool => ($edge[2] ?? null) === 'dead_feed_opening'));
        $this->bankWindow($log, 2200.0, []);
        $this->withLevels($log, [[2121.0, 2149.4, -62.0], [2149.4, 2210.0, -30.0]]);
        $this->assertSame([], $openings());

        $this->withLevels($log, [[2121.0, 2149.4, null], [2149.4, 2210.0, -30.0]]);

        $this->assertCount(1, $openings());
        $this->assertEqualsWithDelta(2149.1, $openings()[0][1], 0.001);
    }

    /** The line heard when the sound returns is stretched back into the silence, and is not the one the section opens on. */
    private function laterLineStretchedOverADeadFeed(): MediaProcessingLog
    {
        $log = $this->logWithCues([
            ['start' => 2133.5, 'end' => 2135.5, 'text' => 'Thank you.'],
            ['start' => 2148.0, 'end' => 2153.4, 'text' => 'Well, salt in the Bible.'],
            ['start' => 2190.0, 'end' => 2200.0, 'text' => 'And that is why it matters.'],
        ]);
        $this->bankWindow($log, 2133.5, [['start' => 2133.6, 'end' => 2134.0, 'word' => ' Thank'], ['start' => 2134.0, 'end' => 2135.0, 'word' => ' you.']]);

        return $log;
    }

    /** A short word inside the dead stretch is sound: the start stops before it, so no word is lost. */
    #[Test]
    public function a_start_in_a_dead_feed_keeps_a_short_word_heard_inside_it(): void
    {
        $log = $this->deadFeedStart();
        $this->withLevels($log, [[2121.0, 2149.4, null], [2140.0, 2140.3, -30.0], [2149.4, 2200.0, -30.0]]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2133.5, 'end_time' => 3735.0]]);

        $this->assertEqualsWithDelta(2139.7, $plan['segments'][0]['start_time'], 0.001);
    }

    /**
     * A quiet room is not a dead feed: a speaker's pause sits tens of decibels above the dropout
     * floor ({@see DeadFeedInsideSection}), so where the stretch is quiet but live, the edge stays.
     */
    #[Test]
    public function a_start_in_a_quiet_but_live_room_stays_where_the_words_put_it(): void
    {
        $log = $this->deadFeedStart();
        $placed = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2133.5, 'end_time' => 3735.0]]);
        $this->withLevels($log, [[2121.0, 2149.4, -62.0], [2149.4, 2200.0, -30.0]]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2133.5, 'end_time' => 3735.0]]);

        $this->assertEqualsWithDelta($placed['segments'][0]['start_time'], $plan['segments'][0]['start_time'], 0.001);
        $this->assertArrayNotHasKey('dead_feed', $plan['cue_edge_widening'][0]);
    }

    /**
     * 1308's reading was spoken into a feed hovering on the dropout floor: about half its frames fall
     * below −80 dB and none reaches the threshold, so the stretch read as 35 s of dead feed and the
     * sermon started mid-verse (ruled late, 10-18). The transcript heard every verse in it, and the
     * audio under those cues is live: a stretch whose transcribed words sound is not dead feed.
     */
    #[Test]
    public function a_start_stays_where_the_words_put_it_when_transcribed_speech_sounds_in_the_quiet_stretch(): void
    {
        $log = $this->quietReadingStart();
        $placed = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2133.5, 'end_time' => 3735.0]]);
        $this->withLevels($log, [...$this->flickeringOnTheDropoutFloor(2121.0, 2149.4), [2149.4, 2200.0, -30.0]]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2133.5, 'end_time' => 3735.0]]);

        $this->assertEqualsWithDelta($placed['segments'][0]['start_time'], $plan['segments'][0]['start_time'], 0.001);
        $this->assertLessThan(2138.0, $plan['segments'][0]['start_time']);
        $this->assertArrayNotHasKey('dead_feed', $plan['cue_edge_widening'][0]);
    }

    /**
     * 1347's and 1020's skipped stretches hold transcript cues over digital zero: words no feed
     * carried (evenly spaced one-second cues, or cues of no length). Those are not heard, so the
     * start still moves to the sound.
     */
    #[Test]
    public function a_start_still_moves_out_of_a_dead_feed_holding_cues_that_do_not_sound(): void
    {
        $log = $this->quietReadingStart();
        $this->withLevels($log, [[2121.0, 2149.4, null], [2149.4, 2200.0, -30.0]]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2133.5, 'end_time' => 3735.0]]);

        $this->assertEqualsWithDelta(2149.1, $plan['segments'][0]['start_time'], 0.001);
    }

    /**
     * 1275's sermon ended 39 s into a muted feed, after an "Amen." the decode smeared across it.
     * The end moves back to where the feed goes dead, keeping the word's decay in the room tone
     * before it; a single dropped frame in that decay is not where the feed goes dead.
     */
    #[Test]
    public function an_end_in_a_dead_feed_moves_back_to_where_the_feed_goes_dead(): void
    {
        $log = $this->deadFeedEnd();
        $this->withLevels($log, [[4100.0, 4161.4, -30.0], [4161.4, 4161.8, -62.0], [4161.5, 4161.6, null], [4161.8, 4200.0, null]]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2146.34, 'end_time' => 4198.0]]);

        $this->assertEqualsWithDelta(4161.8, $plan['segments'][0]['end_time'], 0.001);
    }

    /**
     * 1025's last word sounds after 1.5 s of dead feed and only touches the threshold: 0.5 s of live
     * audio peaking at −46 dB against −51 dB, ruled "word clipped" (operator, 2026-10-12). Its level
     * matches the noises in 1023's dead stretch, so anything live that reaches the threshold is kept.
     */
    #[Test]
    public function an_end_in_a_dead_feed_keeps_a_quiet_last_word_heard_after_a_gap(): void
    {
        $log = $this->deadFeedEnd();
        $this->withLevels($log, [[4100.0, 4161.4, -30.0], [4161.4, 4163.0, null], [4163.0, 4163.5, -62.0], [4163.2, 4163.3, -44.0], [4163.5, 4200.0, null]]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2146.34, 'end_time' => 4198.0]]);

        $this->assertEqualsWithDelta(4163.5, $plan['segments'][0]['end_time'], 0.001);
    }

    /** Song starts now remove digital zero; finite room sound and the song's end stay intact. */
    #[Test]
    public function a_song_output_is_left_to_its_own_dead_feed_rule(): void
    {
        $log = $this->deadFeedStart();
        $this->withLevels($log, [[2121.0, 2149.4, -62.0], [2149.4, 2200.0, -30.0]]);
        $live = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2133.5, 'end_time' => 3735.0]], songEnds: true);
        $this->withLevels($log, [[2121.0, 2149.4, null], [2149.4, 2200.0, -30.0]]);

        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2133.5, 'end_time' => 3735.0]], songEnds: true);

        $this->assertLessThan($plan['segments'][0]['start_time'], $live['segments'][0]['start_time']);
        $this->assertEqualsWithDelta(2149.1, $plan['segments'][0]['start_time'], 0.001);
        $this->assertSame($live['segments'][0]['end_time'], $plan['segments'][0]['end_time']);
        $this->assertSame($live['audio_fade_out'], $plan['audio_fade_out']);
    }

    private function deadFeedStart(): MediaProcessingLog
    {
        $log = $this->logWithCues([
            ['start' => 2120.5, 'end' => 2123.4, 'text' => 'in the back hall.'],
            ['start' => 2133.5, 'end' => 2153.4, 'text' => "Well, I'm not following a particular passage in the Bible."],
        ]);
        $this->bankWindow($log, 2133.5, [
            ['start' => 2132.64, 'end' => 2135.46, 'word' => ' Well,'],
            ['start' => 2149.6, 'end' => 2150.0, 'word' => " I'm"],
            ['start' => 2150.0, 'end' => 2150.4, 'word' => ' not'],
        ]);

        return $log;
    }

    private function quietReadingStart(): MediaProcessingLog
    {
        $log = $this->logWithCues([
            ['start' => 2120.5, 'end' => 2123.4, 'text' => 'in the back hall.'],
            ['start' => 2133.5, 'end' => 2135.5, 'text' => "I'm starting to read at verse 2."],
            ['start' => 2138.0, 'end' => 2140.3, 'text' => 'Devote yourselves to prayer.'],
            ['start' => 2141.0, 'end' => 2143.0, 'text' => 'Be watchful and thankful.'],
            ['start' => 2149.6, 'end' => 2153.4, 'text' => 'Well, salt in the Bible.'],
        ]);
        $this->bankWindow($log, 2133.5, [
            ['start' => 2133.5, 'end' => 2133.8, 'word' => " I'm"],
            ['start' => 2133.8, 'end' => 2134.4, 'word' => ' starting'],
            ['start' => 2134.4, 'end' => 2135.5, 'word' => ' to read at verse 2.'],
        ]);

        return $log;
    }

    /**
     * Alternating tenths at −82 and −72 dB: live for half its frames, never near the threshold.
     *
     * @return list<array{0: float, 1: float, 2: float}>
     */
    private function flickeringOnTheDropoutFloor(float $from, float $to): array
    {
        $stretches = [[$from, $to, -72.0]];
        for ($tenth = (int) round($from * 10); $tenth < (int) round($to * 10); $tenth += 2) {
            $stretches[] = [$tenth / 10, ($tenth + 1) / 10, -82.0];
        }

        return $stretches;
    }

    private function deadFeedEnd(): MediaProcessingLog
    {
        $log = $this->logWithCues([
            ['start' => 4150.0, 'end' => 4160.6, 'text' => 'and we give thanks to God.'],
            ['start' => 4160.8, 'end' => 4198.0, 'text' => 'Amen.'],
        ]);
        $this->bankWindow($log, 4198.0, [
            ['start' => 4159.0, 'end' => 4160.6, 'word' => ' to God.'],
            ['start' => 4160.8, 'end' => 4198.0, 'word' => ' Amen.'],
        ]);

        return $log;
    }

    /**
     * The run's level log: live audio at −30 dB sampled every 0.1 s from 2000 s to 4300 s, with each
     * stretch at its level (null for `-inf`), later stretches over earlier ones. The threshold is
     * pinned at −45 dB, as a run's adaptive one is computed from its whole file.
     *
     * @param  list<array{0: float, 1: float, 2: float|null}>  $stretches
     */
    private function withLevels(MediaProcessingLog $log, array $stretches): void
    {
        config(['media-processing.segmentation.adaptive_thresholds.enabled' => false, 'media-processing.segmentation.rms_threshold' => -45.0]);
        $lines = [];

        for ($tenth = (int) floor(10 * min([2000.0, ...array_column($stretches, 0)])); $tenth < 43000; $tenth++) {
            $time = $tenth / 10;
            $level = '-30.0';

            foreach ($stretches as [$from, $to, $stretchLevel]) {
                if ($time >= $from - 0.0001 && $time < $to - 0.0001) {
                    $level = $stretchLevel === null ? '-inf' : sprintf('%.1f', $stretchLevel);
                }
            }

            $lines[] = sprintf('frame:%d pts:%d pts_time:%.1f', $tenth, $tenth * 800, $time);
            $lines[] = 'lavfi.astats.Overall.RMS_level='.$level;
        }

        $log->forceFill(['rms_log_path' => 'service-transcripts/edge-test.rms.log'])->save();
        Storage::disk('local')->put('service-transcripts/edge-test.rms.log', implode("\n", $lines)."\n");

        // These tests supply synthetic words. Bank them against the finalized RMS window.
        $evidence = app(OutputEdgeWordTimings::class);
        $cues = $evidence->cues($log);
        $receipts = ServiceArtifactStorage::recordedFor($log->fresh());
        foreach ($receipts as $receipt) {
            if (! str_starts_with($receipt['kind'], 'edge-words-')) {
                continue;
            }
            $payload = json_decode(Storage::disk($receipt['disk'])->get($receipt['path']), true, flags: JSON_THROW_ON_ERROR);
            foreach ($cues as $cue) {
                foreach ([$cue['start'], $cue['end']] as $edge) {
                    $legacy = $evidence->window($cues, $edge, $log->duration);
                    if ($legacy !== null && abs($legacy['start'] - $payload['identity']['start']) < 0.000001
                        && abs($legacy['end'] - $payload['identity']['end']) < 0.000001) {
                        $this->bankWindow($log, $edge, $payload['words']);
                    }
                }
            }
        }
    }

    private function log(array $cue): MediaProcessingLog
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->create(['duration' => 5000]);
        $log->putServiceTranscriptPath('temp/edge-test.json');
        Storage::disk('local')->put('temp/edge-test.json', json_encode(ChurchServiceTranscript::fromCues([$cue], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));

        return $log;
    }

    /**
     * The service's songs as sections, one after another from the song under test, which starts at 100 s.
     *
     * @param  list<string>  $titles
     */
    private function serviceSongs(MediaProcessingLog $log, array $titles): void
    {
        if ($titles === []) {
            return;
        }
        $service = ChurchService::factory()->create();
        $log->forceFill(['church_service_id' => $service->id])->save();
        foreach ($titles as $index => $title) {
            $item = ChurchServiceItem::factory()->create(['church_service_id' => $service->id, 'song_id' => Song::factory()->create(['title' => $title])->id]);
            ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'church_service_item_id' => $item->id,
                'section_type' => ServiceSectionType::Song, 'song_match_type' => ServiceSectionSongMatchType::Confirmed,
                'start_time' => 100.0 + $index * 300.0, 'end_time' => 390.0 + $index * 300.0]);
        }
    }

    /** @param list<array{start: float, end: float, text: string}> $cues */
    private function logWithCues(array $cues): MediaProcessingLog
    {
        $log = $this->log($cues[0]);
        Storage::disk('local')->put('temp/edge-test.json', json_encode(ChurchServiceTranscript::fromCues($cues, 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));

        return $log;
    }

    /**
     * The two decodes a spoken start reads: the words around its cue edge and the lead-in before it.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  list<array{start: float, end: float, word: string}>|null  $leadIn  What the lead-in decode heard, where it differs
     */
    private function bankStart(MediaProcessingLog $log, float $start, array $words, ?array $leadIn = null): void
    {
        $evidence = app(OutputEdgeWordTimings::class);
        foreach ([[$evidence->timingWindow($evidence->cues($log), $start, 5000.0), $words], [$evidence->leadInWindow($evidence->cues($log), $start, 5000.0), $leadIn ?? $words]] as [$window, $heard]) {
            $identity = $evidence->identity($log, $window);
            app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'words' => $heard, 'compute_seconds' => 1.0]);
        }
    }

    /**
     * #1546: the closing Amen sounds for a little longer than it is timed, the next speaker waits for longer or shorter, and
     * the decode is a tenth of a second out. The whole word stays in and the next speaker stays out.
     */
    #[Test]
    public function a_spoken_end_keeps_its_last_word_as_its_sound_the_pause_and_the_timing_vary(): void
    {
        foreach ([2997.4, 2997.6, 2997.7] as $sounds) {
            foreach ([0.5, 1.0, 2.5] as $pause) {
                foreach ([-0.1, 0.0, 0.1] as $drift) {
                    $end = $this->closingAmen($sounds, $sounds + $pause, $drift);
                    $this->assertTrue($end >= $sounds - 0.001 && $end <= $sounds + $pause, "sounds to {$sounds}, pause {$pause} s, timed {$drift} s out: {$end}");
                }
            }
        }

        // The same unbroken sound, but the next speaker's word from 2997.4.
        $this->assertEqualsWithDelta(2997.4, $this->closingAmen(2997.4, 2997.4, 0.0), 0.05);
    }

    private function closingAmen(float $sounds, float $next, float $drift): float
    {
        $log = $this->logWithCues([['start' => 2990.0, 'end' => 2996.2, 'text' => "Hear our prayer, and we ask it in Jesus' name."],
            ['start' => 2996.9, 'end' => 2997.4, 'text' => 'Amen.'], ['start' => $next, 'end' => $next + 1.1, 'text' => 'Well, good morning.']]);
        $this->withLevels($log, [[2996.2, 2996.9, -60.0], [$sounds, $next, -60.0], [$next + 1.1, $next + 4.0, -60.0]]);
        $this->bankDrifted($log, 2997.4, $drift, [[2995.95, 2996.2, ' name.'], [2996.9, 2997.4, ' Amen.'], [$next, $next + 0.3, ' Well,'], [$next + 0.35, $next + 0.6, ' good'], [$next + 0.65, $next + 1.1, ' morning.']]);

        return app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2100.0, 'end_time' => 2997.4]])['segments'][0]['end_time'];
    }

    /** #1546: as above, for the first word after another item's last sentence. */
    #[Test]
    public function a_spoken_start_keeps_its_first_word_as_the_pause_and_the_timing_vary(): void
    {
        foreach ([0.2, 0.4, 0.5, 0.6, 1.0, 2.5] as $pause) {
            foreach ([-0.1, 0.0, 0.1] as $drift) {
                $start = $this->goodMorning($pause, $drift, ['in', 'his', 'name.']);
                $this->assertTrue($start >= 3000.0 - $pause - 0.001 && $start <= 3000.001, "pause {$pause} s, timed {$drift} s out: {$start}");
            }
        }

        // The same sound and times, but the words before run on into it: the start goes back for the whole sentence.
        $this->assertLessThanOrEqual(2998.6, $this->goodMorning(0.2, 0.0, ['and', 'so', 'we']));
    }

    /** @param array{0: string, 1: string, 2: string} $before The last words of the line before */
    private function goodMorning(float $pause, float $drift, array $before): float
    {
        $previous = 3000.0 - $pause;
        $log = $this->logWithCues([['start' => $previous - 6.0, 'end' => $previous, 'text' => 'We ask all this '.implode(' ', $before)],
            ['start' => 3000.0, 'end' => 3001.4, 'text' => 'Good morning, everyone.'], ['start' => 3001.9, 'end' => 3009.0, 'text' => 'Please turn to the first chapter.']]);
        $this->withLevels($log, [[$previous, 3000.0, -60.0]]);
        $this->bankDrifted($log, 3000.0, $drift, [[$previous - 1.2, $previous - 0.9, ' '.$before[0]], [$previous - 0.85, $previous - 0.5, ' '.$before[1]], [$previous - 0.45, $previous, ' '.$before[2]],
            [3000.0, 3000.3, ' Good'], [3000.35, 3000.8, ' morning,'], [3000.85, 3001.4, ' everyone.'], [3001.9, 3002.1, ' Please'], [3002.15, 3002.4, ' turn']]);

        return app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 3000.0, 'end_time' => 4200.0]])['segments'][0]['start_time'];
    }

    /**
     * Words every decode around an edge times by the same amount out, each decode hearing only what its own window holds.
     *
     * @param  list<array{0: float, 1: float, 2: string}>  $words
     */
    private function bankDrifted(MediaProcessingLog $log, float $edge, float $drift, array $words): void
    {
        $evidence = app(OutputEdgeWordTimings::class);
        foreach (array_filter([$evidence->timingWindow($evidence->cues($log), $edge, 5000.0), $evidence->leadInWindow($evidence->cues($log), $edge, 5000.0)]) as $window) {
            $heard = array_values(array_filter(array_map(static fn (array $word): array => ['start' => round($word[0] + $drift, 3), 'end' => round($word[1] + $drift, 3), 'word' => $word[2]], $words),
                static fn (array $word): bool => $word['start'] >= $window['start'] - 0.05 && $word['end'] <= $window['end'] + 0.05));
            $identity = $evidence->identity($log, $window);
            app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'words' => $heard, 'compute_seconds' => 1.0]);
        }
    }

    /** @param list<array{start: float, end: float, word: string}> $words */
    private function bankWindow(MediaProcessingLog $log, float $edge, array $words): void
    {
        $evidence = app(OutputEdgeWordTimings::class);
        $identity = $evidence->identity($log, $evidence->window($evidence->cues($log), $edge, 5000.0, $log));
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, $evidence->kind($identity), ['identity' => $identity, 'words' => $words, 'compute_seconds' => 1.0]);
    }

    private function bank(MediaProcessingLog $log, array $cue, array $words): void
    {
        $identity = app(OutputEdgeWordTimings::class)->identity($log, ['start' => max(0.0, $cue['start'] - 1), 'end' => $cue['end'] + 1]);
        $key = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        app(ServiceArtifactStorage::class)->putJson($log->processing_id, 'edge-words-'.$key, ['identity' => $identity, 'words' => $words, 'compute_seconds' => 1.0]);
    }

    #[Test]
    public function a_detached_opening_uses_verified_denoised_speech_when_the_first_line_is_stretched(): void
    {
        $log = $this->logWithCues([['start' => 3000.0, 'end' => 3016.0, 'text' => 'Please open your Bibles.']]);
        $this->withLevels($log, []);
        $this->bankStart($log, 3000.0, []);
        $check = app(JoinSpeechEvidence::class);
        $join = ['end' => 2500.0, 'start' => 3000.0, 'touching' => false, 'dead_start' => 14.0, 'dead_end' => 0.0, 'dead_speech' => 14.0, 'evidence' => 'complete', 'start_cuts_in' => false, 'evidence_identity' => $check->evidenceIdentity($log, 2500.0, 3000.0)];
        $log->writeProcessingMetadata(static fn (array $m): array => [...$m, 'join_check' => ['rule' => $check::RULE, 'joins' => [$join]]]);
        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2100.0, 'end_time' => 2500.0], ['start_time' => 3000.0, 'end_time' => 4200.0]]);
        self::assertSame(3013.0, $plan['segments'][1]['start_time']);
        foreach ([['dead_speech' => 1.0], ['start_cuts_in' => true], ['evidence_identity' => 'stale'], ['end' => 2499.0]] as $change) {
            $log->writeProcessingMetadata(static fn (array $m): array => [...$m, 'join_check' => ['rule' => $check::RULE, 'joins' => [[...$join, ...$change]]]]);
            $kept = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2100.0, 'end_time' => 2500.0], ['start_time' => 3000.0, 'end_time' => 4200.0]]);
            self::assertSame(3000.0, $kept['segments'][1]['start_time']);
        }
    }

    #[Test]
    public function a_reading_that_returns_mid_verse_after_signal_loss_keeps_the_next_reading(): void
    {
        $log = $this->logWithCues([['start' => 3000.0, 'end' => 3028.0, 'text' => '...and peace.'], ['start' => 3029.0, 'end' => 3033.0, 'text' => 'And then Luke chapter 6 and verse 1.']]);
        $this->withLevels($log, [[3000, 3025, -70], [3028, 3029, -65]]);
        $this->bankStart($log, 3000.0, []);
        $unconfirmed = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 3000.0, 'end_time' => 3100.0], ['start_time' => 3100.0, 'end_time' => 4200.0]]);
        self::assertSame(3000.0, $unconfirmed['segments'][0]['start_time']);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::BibleReading, 'start_time' => 3000.0, 'end_time' => 3100.0]);
        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 3000.0, 'end_time' => 3100.0], ['start_time' => 3100.0, 'end_time' => 4200.0]]);
        self::assertEqualsWithDelta(3028.5, $plan['segments'][0]['start_time'], 0.11);
    }

    #[Test]
    public function a_standalone_seating_request_goes_even_when_the_music_has_already_stopped(): void
    {
        $log = $this->logWithCues([['start' => 3000.0, 'end' => 3002.0, 'text' => 'Will you please sit down?'], ['start' => 3005.0, 'end' => 3010.0, 'text' => 'Can I invite you to turn to Romans?']]);
        $this->withLevels($log, [[3002, 3005, -65]]);
        $this->bankStart($log, 3000.0, []);
        $plan = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 2100.0, 'end_time' => 2500.0], ['start_time' => 3000.0, 'end_time' => 4200.0]]);
        self::assertEqualsWithDelta(3004.5, $plan['segments'][1]['start_time'], 0.11);
        $single = app(CueSafeExtractionPlan::class)->forSpans($log->fresh(), [['start_time' => 3000.0, 'end_time' => 4200.0]]);
        self::assertEqualsWithDelta(3004.5, $single['segments'][0]['start_time'], 0.11);
    }

    #[Test]
    public function a_start_the_operator_answered_is_not_moved_past_a_seating_request(): void
    {
        $log = $this->logWithCues([['start' => 3000.0, 'end' => 3002.0, 'text' => 'Will you please sit down?'], ['start' => 3005.0, 'end' => 3010.0, 'text' => 'Can I invite you to turn to Romans?']]);
        $this->withLevels($log, [[3002, 3005, -65]]);
        $evidence = new OutputEdgeEvidence($log->fresh());
        $spans = [['start_time' => 3000.0, 'end_time' => 4200.0]];
        $unanswered = [];
        self::assertEqualsWithDelta(3004.5, app(SpokenOpening::class)->apply($evidence, $evidence->cues(), $spans, $unanswered)[0]['start_time'], 0.11);

        $answered = [EdgeDecision::placed(0, 'start', 2998.0, 3000.0, EdgeReason::OperatorAnsweredEdge)->toArray()];
        self::assertSame($spans, app(SpokenOpening::class)->apply($evidence, $evidence->cues(), $spans, $answered));
        self::assertCount(1, $answered);
    }

    #[Test]
    #[TestWith(['That you know us better.', null, true])]
    #[TestWith(['That you know us better.', -65, false])]
    #[TestWith(['Our reading is Genesis 42.', null, false])]
    #[TestWith(['Good morning everyone.', null, false])]
    #[TestWith(['that you know us better.', null, true])]
    #[TestWith(['In order that we might serve you well.', null, true])]
    #[TestWith(['so that your people may be glad.', null, true])]
    #[TestWith(['Whom we have come to worship this morning.', null, true])]
    #[TestWith(['In order that we might serve you, we ask for your help.', null, false])]
    #[TestWith(['That is our prayer this morning.', null, false])]
    #[TestWith(['So that brings us to the sermon.', null, false])]
    #[TestWith(['Whom shall we serve?', null, false])]
    public function only_a_fragment_after_a_dead_feed_is_skipped(string $text, ?int $level, bool $skip): void
    {
        $log = $this->logWithCues([['start' => 3000.0, 'end' => 3002.0, 'text' => $text], ['start' => 3005.0, 'end' => 3010.0, 'text' => 'You know our needs.']]);
        $this->withLevels($log, [[2997, 3000, $level], [3002, 3005, -65]]);
        $evidence = new OutputEdgeEvidence($log->fresh());
        $audit = [];
        $spans = [['start_time' => 2999.5, 'end_time' => 4200.0]];
        $result = app(SpokenOpening::class)->apply($evidence, $evidence->cues(), $spans, $audit);
        self::assertEqualsWithDelta($skip ? 3004.5 : 2999.5, $result[0]['start_time'], 0.11);
    }

    #[Test]
    #[TestWith(['Come and bring our Bible reading to us this morning.', 'Our reading is Genesis 42.', 3004.5])]
    #[TestWith(['Come and bring our Bible reading to us this morning.', 'Good morning.', 2999.5])]
    #[TestWith(['going to read for us now.', 'Our reading is Genesis 42.', 3004.5])]
    #[TestWith(['To come up and bring it to us.', 'Our reading is Genesis 42.', 3004.5])]
    #[TestWith(['Good morning everyone.', 'Our reading is Genesis 42.', 2999.5])]
    #[TestWith(["Well, let's have our morning reading.", 'Our reading is Genesis 42.', 2999.5])]
    #[TestWith(["Let me read to us from God's Word.", 'Our reading is Genesis 42.', 2999.5])]
    #[TestWith(['Laurie will bring that to us.', 'Our reading is Genesis 42.', 2999.5])]
    #[TestWith(['Reading about the brothers who sold Joseph.', 'Our reading is Genesis 42.', 2999.5])]
    #[TestWith(['Reading from Genesis this morning.', 'Our reading is Genesis 42.', 2999.5])]
    public function a_muted_handover_needs_a_second_announcement(string $handover, string $reading, float $expected): void
    {
        $log = $this->logWithCues([['start' => 3000.0, 'end' => 3002.0, 'text' => $handover],
            ['start' => 3002.08, 'end' => 3003.0, 'text' => 'Thank you, Laurie.'],
            ['start' => 3005.0, 'end' => 3010.0, 'text' => $reading]]);
        $this->withLevels($log, [[2997, 3000, null], [3003, 3005, -65]]);
        $evidence = new OutputEdgeEvidence($log->fresh());
        $audit = [];
        $result = app(SpokenOpening::class)->apply($evidence, $evidence->cues(), [['start_time' => 2999.5, 'end_time' => 4200.0]], $audit);
        self::assertEqualsWithDelta($expected, $result[0]['start_time'], 0.11);
    }
}
