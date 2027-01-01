<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Data\ChurchServiceTranscript;
use App\Enums\ServiceSectionType;
use App\Jobs\TranscribeOutputEdges;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\DeadFeedExcision;
use App\Services\ChurchService\DependentSongOpening;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EvidenceStage;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SongEnds\PlannedSongEvidence;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\PrepareOutputEdgeEvidence;
use App\Services\ChurchService\PrepareOutputEdgeWordTimings;
use App\Services\ChurchService\SermonSongIntroductionCheck;
use App\Services\ChurchService\SongEndSpeechOnset;
use App\Services\ChurchService\SongEndStems;
use App\Services\ChurchService\SongTailSpeechOnset;
use App\Services\ChurchService\SpokenEdgeSentenceCheck;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Media\Audio\SustainedNotes;
use App\Services\Media\Audio\SustainedNotesTrack;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TranscribeOutputEdgesTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // These runs have no real recording to measure; SustainedNotesTest covers the measurement.
        $this->mock(SustainedNotes::class, function (MockInterface $mock): void {
            $mock->shouldReceive('prepare')->andReturn(['measured' => true, 'compute_seconds' => 0.0]);
            $mock->shouldReceive('read')->andReturn(null);
        });
        $this->partialMock(SongEndStems::class, function (MockInterface $mock): void {
            $mock->shouldReceive('prepare')->andReturn(['cuts' => 1, 'separated' => 1, 'compute_seconds' => 0.0]);
        });
    }

    /**
     * A song ends where the next speech starts ({@see CueSafeExtractionPlan::forSection()}),
     * and the cut there needs that speech's word timings, though it is no section's edge.
     */
    #[Test]
    public function it_decodes_the_speech_that_ends_each_song(): void
    {
        Config::set('media-processing.segmentation.adaptive_thresholds.enabled', false);
        Config::set('media-processing.segmentation.rms_threshold', -45.0);
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->processing()->create(['duration' => 5000, 'rms_log_path' => 'service-transcripts/edges.rms.log']);
        $log->putServiceTranscriptPath('temp/edges.json');
        Storage::disk('local')->put('temp/edges.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 1317.84, 'end' => 1322.40, 'text' => 'Do you please sit down?'],
            ['start' => 1324.58, 'end' => 1326.48, 'text' => "Well, it wasn't that long ago"],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        Storage::disk('local')->put('service-transcripts/edges.rms.log', implode("\n", array_map(
            static fn (int $tenth): string => sprintf("frame:%d pts:%d pts_time:%.1f\nlavfi.astats.Overall.RMS_level=-20.0", $tenth, $tenth * 800, $tenth / 10),
            range(11900, 13400),
        ))."\n");
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Song, 'start_time' => 1200.0, 'end_time' => 1322.40]);

        $gathered = [];
        $this->bankWhatIsAsked($gathered);

        app()->call([new TranscribeOutputEdges($log), 'handle']);

        $evidence = OutputEdgeEvidence::of($log->fresh());
        $speech = $evidence->timingWindow($evidence->cues(), 1324.58);
        $this->assertContainsEquals([$speech['start'], $speech['end']], array_map(static fn (array $window): array => [$window['start'], $window['end']], array_merge(...$gathered)));
    }

    /**
     * J2: a spoken output's start is judged against the sentence it opens in, so the edge step decodes the
     * lead-in before the start ({@see OutputEdgeWordTimings::leadInWindow()}) with the section's own edge windows.
     */
    #[Test]
    public function it_decodes_the_lead_in_of_each_spoken_start_with_the_edge_windows(): void
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->processing()->create(['duration' => 5000]);
        $log->putServiceTranscriptPath('temp/edges.json');
        Storage::disk('local')->put('temp/edges.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 300.0, 'end' => 312.0, 'text' => 'Let us read together.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::BibleReading, 'start_time' => 300.0, 'end_time' => 360.0]);
        $gathered = [];
        $this->bankWhatIsAsked($gathered);

        app()->call([new TranscribeOutputEdges($log), 'handle']);

        $this->assertCount(1, $gathered);
        $this->assertContainsEquals(['start' => 285.0, 'end' => 313.0, 'window_rule' => OutputEdgeWordTimings::LEAD_IN_RULE], $gathered[0]);
        $this->assertTrue(array_any($gathered[0], static fn (array $window): bool => ! isset($window['window_rule'])), 'The section\'s own edge is decoded with it.');
    }

    /**
     * #1523: a talk or reading that opens in a dead feed is cut where the sound returns, and the check on that opening
     * reads the words there. They are decoded as a sermon's are; a feed that never died asks for nothing more.
     */
    #[Test]
    #[TestWith(['short_talk', '-inf', true])]
    #[TestWith(['bible_reading', '-inf', true])]
    #[TestWith(['short_talk', '-62.0', false])]
    public function it_decodes_the_words_where_a_talk_or_reading_opens_after_a_dead_feed(string $type, string $level, bool $asked): void
    {
        Config::set('media-processing.segmentation.adaptive_thresholds.enabled', false);
        Config::set('media-processing.segmentation.rms_threshold', -45.0);
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->processing()->create(['duration' => 5000, 'rms_log_path' => 'service-transcripts/edges.rms.log']);
        $log->putServiceTranscriptPath('temp/edges.json');
        Storage::disk('local')->put('temp/edges.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 2133.5, 'end' => 2135.5, 'text' => 'Thank you.'],
            ['start' => 2148.0, 'end' => 2153.4, 'text' => 'Well, salt in the Bible.'],
            ['start' => 2290.0, 'end' => 2300.0, 'text' => 'And that is why it matters.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        Storage::disk('local')->put('service-transcripts/edges.rms.log', implode("\n", array_map(
            static fn (int $tenth): string => sprintf("frame:%d pts:%d pts_time:%.1f\nlavfi.astats.Overall.RMS_level=%s", $tenth, $tenth * 800, $tenth / 10, $tenth < 21494 ? $level : '-30.0'),
            range(21210, 23100),
        ))."\n");
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => $type, 'start_time' => 2133.5, 'end_time' => 2300.0]);
        $gathered = [];
        $this->bankWhatIsAsked($gathered);

        app()->call([new TranscribeOutputEdges($log), 'handle']);

        $evidence = OutputEdgeEvidence::of($log->fresh());
        $opening = $evidence->timingWindow($evidence->cues(), 2149.1);
        $this->assertSame($asked, in_array([$opening['start'], $opening['end']], array_map(static fn (array $window): array => [$window['start'], $window['end']], array_merge(...$gathered)), true));
    }

    /**
     * RA3 fix (b): speech inside a song's tail is placed from overlapping decodes of the tail
     * ({@see SongTailSpeechOnset}), banked for every song before its cut is planned.
     */
    #[Test]
    public function it_decodes_each_songs_tail_in_overlapping_windows_before_planning_its_cut(): void
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->processing()->create(['duration' => 5000]);
        $log->putServiceTranscriptPath('temp/edges.json');
        Storage::disk('local')->put('temp/edges.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 100.0, 'end' => 110.0, 'text' => 'Words.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Song, 'start_time' => 90.0, 'end_time' => 200.0]);
        $order = [];
        $this->mock(SustainedNotes::class, function (MockInterface $mock) use (&$order): void {
            $mock->shouldReceive('read')->andReturn(null);
            $mock->shouldReceive('prepare')->once()->andReturnUsing(function () use (&$order): array {
                $order[] = 'notes';

                return ['measured' => true, 'compute_seconds' => 0.0];
            });
        });
        $gathered = [];
        $this->bankWhatIsAsked($gathered, $order);

        app()->call([new TranscribeOutputEdges($log), 'handle']);

        // Held notes and the cut's own evidence wait for the tail, which can move the cut.
        $this->assertSame([SongTailSpeechOnset::RULE, 'notes'], $order);
        $this->assertEqualsCanonicalizing(array_values(app(SongTailSpeechOnset::class)->windows(200.0, 5000.0)), $gathered[0]);
    }

    /**
     * RA3, heard 11-07: a song faded into speech is decoded again on its cut
     * ({@see SongEndSpeechOnset}), banked after the plan places the cut and before the sentence check.
     */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function it_decodes_a_song_faded_into_speech_on_its_cut(bool $tail): void
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->processing()->create(['duration' => 5000]);
        $log->putServiceTranscriptPath('temp/edges.json');
        Storage::disk('local')->put('temp/edges.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 100.0, 'end' => 110.0, 'text' => 'Words.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        $lyrics = 'Glory to God in the highest';
        $song = Song::factory()->create(['lyrics_plain' => $lyrics]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Song, 'start_time' => 90.0, 'end_time' => 200.0,
            'metadata' => ['transcript_song_match' => ['song_id' => $song->id]]]);
        $this->partialMock(CueSafeExtractionPlan::class, function (MockInterface $mock) use ($tail, $lyrics): void {
            $mock->shouldReceive('forSpans')->withArgs(static fn (...$arguments): bool => in_array($lyrics, $arguments, true))->andReturnUsing(static function (OutputEdgeEvidence $evidence) use ($tail): array {
                $plan = ['segments' => [['start_time' => 90.0, 'end_time' => 203.4]],
                    'cue_edge_widening' => [['span_index' => 0, 'edge' => 'end', 'time' => 203.4, 'reason' => $tail ? EdgeReason::SongEndTailSpeechOnset->value : 'song_end_speech',
                        'original_time' => 200.0, 'replaced' => ['time' => 203.4, 'reason' => 'song_end_silence']]]];
                app(PlannedSongEvidence::class)->ask($evidence, $plan);

                return $plan;
            });
        });
        $gathered = [];
        $this->bankWhatIsAsked($gathered);

        $this->partialMock(SongEndStems::class, function (MockInterface $mock) use ($log, $tail): void {
            $mock->shouldReceive('prepare')->once()->withArgs(static fn (MediaProcessingLog $run, array $cuts, ?float $tailEnd): bool => $run->is($log) && $cuts === [203.4] && $tailEnd === ($tail ? 200.0 : null))
                ->andReturn(['cuts' => 1, 'separated' => 1, 'compute_seconds' => 0.0]);
        });

        app()->call([new TranscribeOutputEdges($log), 'handle']);

        $this->assertEquals([array_values(app(SongEndSpeechOnset::class)->windows(203.4, 5000.0))], $gathered);
    }

    #[Test]
    public function it_banks_follow_on_words_at_the_current_song_cut_before_sentence_checks(): void
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->processing()->create(['duration' => 5000]);
        $log->putServiceTranscriptPath('temp/edges.json');
        Storage::disk('local')->put('temp/edges.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 100.0, 'end' => 110.0, 'text' => "And now sing. Let's stand."],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Song, 'start_time' => 100.0, 'end_time' => 200.0]);
        $order = [];
        $gathered = [];
        $this->bankWhatIsAsked($gathered, $order);
        $this->mock(SpokenEdgeSentenceCheck::class, function (MockInterface $mock) use (&$order): void {
            $mock->shouldReceive('prepare')->once()->andReturnUsing(function () use (&$order): array {
                $order[] = 'sentences';

                return ['edges' => 0, 'asked' => 0, 'agreed_moves' => 0];
            });
        });

        app()->call([new TranscribeOutputEdges($log), 'handle']);

        $this->assertSame(['words', SongTailSpeechOnset::RULE, DependentSongOpening::RULE, 'sentences'], $order);
        $this->assertSame([['start' => 100.0, 'end' => 111.0, 'window_rule' => DependentSongOpening::RULE]], $gathered[2]);
    }

    /** The sentence check reads the word timings, so it is asked once they are decoded. */
    #[Test]
    public function it_asks_the_sentence_check_after_decoding_the_words(): void
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->processing()->create(['duration' => 5000]);
        $log->putServiceTranscriptPath('temp/edges.json');
        Storage::disk('local')->put('temp/edges.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 10.0, 'end' => 20.0, 'text' => 'Words.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::BibleReading, 'start_time' => 10.0, 'end_time' => 20.0]);
        $order = [];
        $gathered = [];
        $this->bankWhatIsAsked($gathered, $order);
        $this->mock(DeadFeedExcision::class, function (MockInterface $mock) use (&$order): void {
            $mock->shouldReceive('prepare')->once()->andReturnUsing(function () use (&$order): void {
                $order[] = 'dead_picture';
            });
            $mock->shouldReceive('identity')->andReturnNull();
        });
        $this->mock(SpokenEdgeSentenceCheck::class, function (MockInterface $mock) use (&$order): void {
            $mock->shouldReceive('prepare')->once()->andReturnUsing(function () use (&$order): array {
                $order[] = 'sentences';

                return ['edges' => 0, 'asked' => 0, 'agreed_moves' => 0];
            });
        });

        app()->call([new TranscribeOutputEdges($log), 'handle']);

        $this->assertSame(['dead_picture', 'words', 'sentences'], $order);
    }

    /**
     * K16: where a sermon ends beside a song is answered before the words are decoded, and the
     * words are decoded at the end the answer names.
     */
    #[Test]
    public function it_decodes_the_words_where_the_introduction_answer_ends_the_sermon(): void
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->processing()->create(['duration' => 5000]);
        $log->putServiceTranscriptPath('temp/edges.json');
        Storage::disk('local')->put('temp/edges.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 10.0, 'end' => 20.0, 'text' => 'Words.'],
            ['start' => 2027.0, 'end' => 2031.5, 'text' => 'A verse.'],
            ['start' => 2031.9, 'end' => 2034.0, 'text' => 'Let us sing.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        $sermon = ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Sermon, 'start_time' => 100.0, 'end_time' => 2000.0]);
        $log->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata, 'sermon_composition' => ['sermon_section_id' => $sermon->id, 'selected_section_ids' => [$sermon->id]]]);
        $order = [];
        $gathered = [];
        $this->bankWhatIsAsked($gathered, $order);
        $this->mock(SermonSongIntroductionCheck::class, function (MockInterface $mock) use (&$order): void {
            $mock->shouldReceive('prepare')->once()->andReturnUsing(function () use (&$order): array {
                $order[] = 'introduction';

                return ['asked' => true, 'end' => 2031.5, 'ties_to_sermon' => true];
            });
            $mock->shouldReceive('read')->andReturnUsing(static function () use (&$order): ?array {
                return $order === [] ? null : ['end' => 2031.5, 'ties_to_sermon' => true, 'line' => 'A verse.'];
            });
            $mock->shouldReceive('join')->andReturn(['song' => null, 'end' => 2100.0]);
            $mock->shouldReceive('innerParts')->andReturn([]);
        });
        $this->mock(SpokenEdgeSentenceCheck::class, function (MockInterface $mock): void {
            $mock->shouldReceive('prepare')->andReturn(['edges' => 0, 'asked' => 0, 'agreed_moves' => 0]);
        });

        app()->call([new TranscribeOutputEdges($log), 'handle']);

        $this->assertSame(['introduction', 'words'], array_slice($order, 0, 2));
        $evidence = OutputEdgeEvidence::of($log->fresh());
        $window = $evidence->timingWindow($evidence->cues(), 2031.5);
        $this->assertContainsEquals([$window['start'], $window['end']], array_map(static fn (array $asked): array => [$asked['start'], $asked['end']], array_merge(...$gathered)));
    }

    /** The rules can ask for the same evidence in every pass: what is banked is found by the next, so nothing is gathered twice. */
    #[Test]
    public function a_second_run_on_a_prepared_recording_gathers_nothing(): void
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->processing()->create(['duration' => 5000]);
        $log->putServiceTranscriptPath('temp/edges.json');
        Storage::disk('local')->put('temp/edges.json', json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 100.0, 'end' => 110.0, 'text' => "And now sing. Let's stand."],
            ['start' => 300.0, 'end' => 312.0, 'text' => 'Let us read together.'],
        ], 5000, ChurchServiceTranscript::SOURCE_MOCK)->toArray(), JSON_THROW_ON_ERROR));
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Song, 'start_time' => 100.0, 'end_time' => 200.0]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::BibleReading, 'start_time' => 300.0, 'end_time' => 360.0]);
        $separated = 0;
        $this->partialMock(SongEndStems::class, function (MockInterface $mock) use (&$separated): void {
            $mock->shouldReceive('read')->andReturnUsing(static function () use (&$separated): ?array {
                return $separated === 0 ? null : ['start' => 170.0, 'frame_seconds' => 0.1, 'voice_db' => array_fill(0, 600, -90.0), 'instruments_db' => array_fill(0, 600, -20.0), 'instruments' => ['disk' => 'local', 'path' => 'x']];
            });
            $mock->shouldReceive('prepare')->andReturnUsing(static function () use (&$separated): array {
                $separated++;

                return ['cuts' => 1, 'separated' => 1, 'compute_seconds' => 0.0];
            });
        });
        $this->mock(SustainedNotes::class, function (MockInterface $mock): void {
            $track = null;
            $mock->shouldReceive('read')->andReturnUsing(static function () use (&$track): ?SustainedNotesTrack {
                return $track;
            });
            $mock->shouldReceive('prepare')->once()->andReturnUsing(static function () use (&$track): array {
                $track = new SustainedNotesTrack(0.1, 5000.0, array_fill(0, 50000, 0.0));

                return ['measured' => true, 'compute_seconds' => 0.0];
            });
        });
        $gathered = [];
        $this->bankWhatIsAsked($gathered);
        $step = app(PrepareOutputEdgeEvidence::class);

        $step->prepare($log);
        $this->assertNotSame([], $gathered);
        [$windows, $songs] = [count($gathered), $separated];
        $summary = $step->prepare($log->fresh());

        $this->assertSame(1, $summary['passes']);
        $this->assertSame([$windows, $songs], [count($gathered), $separated]);
    }

    /** Rules that move a cut with every answer would decode for ever: the step stops and names what was still asked. */
    #[Test]
    public function rules_that_keep_asking_are_stopped_with_what_they_still_ask_for(): void
    {
        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        $log = MediaProcessingLog::factory()->livestream()->processing()->create(['duration' => 5000]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Song, 'start_time' => 100.0, 'end_time' => 200.0]);
        $at = 0.0;
        $this->partialMock(CueSafeExtractionPlan::class, function (MockInterface $mock) use (&$at): void {
            $mock->shouldReceive('forSpans')->andReturnUsing(static function (OutputEdgeEvidence $evidence) use (&$at): array {
                $evidence->ask([['start' => $at++, 'end' => $at + 5.0]]);

                return ['segments' => [], 'cue_edge_widening' => []];
            });
        });
        $gathered = [];
        $this->bankWhatIsAsked($gathered);

        $this->expectExceptionMessageMatches('/^Output edges still ask for evidence after \d+ passes: edge-words-/');
        app(PrepareOutputEdgeEvidence::class)->prepare($log);
    }

    /**
     * Stands in for the decoder: every window asked for is banked with no words heard, as a decode of silence is, so the
     * next pass finds it.
     *
     * @param  list<list<array<string, mixed>>>  $gathered  The windows of each gathering
     * @param  list<string>  $order  What each gathering was of
     */
    private function bankWhatIsAsked(array &$gathered, array &$order = []): void
    {
        $this->mock(PrepareOutputEdgeWordTimings::class, function (MockInterface $mock) use (&$gathered, &$order): void {
            $mock->shouldReceive('prepareWindows')->andReturnUsing(function (MediaProcessingLog $run, array $windows) use (&$gathered, &$order): array {
                $order[] = EvidenceStage::ofWindow(array_first($windows)) === EvidenceStage::Words ? 'words' : array_first($windows)['window_rule'];
                $gathered[] = array_values($windows);
                foreach ($windows as $kind => $window) {
                    app(ServiceArtifactStorage::class)->putJson($run->processing_id, $kind, ['identity' => app(OutputEdgeWordTimings::class)->identity($run, $window), 'words' => []]);
                }

                return ['windows' => count($windows), 'decoded' => count($windows), 'compute_seconds' => 0.0];
            });
        });
    }
}
