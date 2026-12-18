<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Actions\HoldSectionForContentReview;
use App\Enums\ContentHoldCheck;
use App\Enums\ServiceSectionType;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\ContentHoldRechecker;
use App\Services\ChurchService\SectionPublication\SongLyricsOutsideSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Operator ruling 2026-09-23: after a repair, a hold whose check exists in code is
 * re-run, and clears — with the reason recorded — if that check now passes.
 */
class ContentHoldRecheckerTest extends TestCase
{
    use RefreshDatabase;

    private const TRANSCRIPT_PATH = 'service-transcripts/run.json';

    private const LOOP = 'and he said unto them go ye into all the world and preach';

    private const PRAISE_LYRICS = 'Praise the Lord ye heavens adore him praise him angels in the height sun and moon rejoice before him praise him all ye stars of light';

    private const THRONE_LYRICS = 'There is a higher throne than all this world has known where faithful ones from every tongue will one day come before the Son we will stand and He will say be free indeed come join the angels in their song';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config()->set('media-processing.storage.transcript_disk', 'local');
    }

    #[Test]
    public function a_loop_hold_clears_when_the_rewritten_transcript_no_longer_loops(): void
    {
        $run = $this->runWithTranscript($this->loopingCues());
        $sermon = $this->section($run, ServiceSectionType::Sermon, 0.0, 200.0);
        $this->hold($sermon, ContentHoldCheck::LoopScreen);

        $this->rewriteTranscript($run, $this->cleanCues());

        $outcome = app(ContentHoldRechecker::class)->recheck($run->refresh());

        self::assertSame(['cleared' => 1, 'kept' => 0], $outcome);
        $sermon->refresh();
        self::assertFalse($sermon->needs_manual_review);
        self::assertNotContains(HoldSectionForContentReview::FLAG, $sermon->metadata?->toArray()['review_flags'] ?? []);

        $record = $this->records($sermon)[0];
        self::assertSame('loop_screen', $record['cleared_by'] ?? null);
        self::assertNotEmpty($record['cleared_at'] ?? null);
        self::assertIsString($record['cleared_reason'] ?? null);
    }

    #[Test]
    public function a_cleared_loop_hold_leaves_a_songs_publication_review_hold(): void
    {
        $run = $this->runWithTranscript($this->loopingCues());
        $song = $this->section($run, ServiceSectionType::Song, 0.0, 200.0);
        $this->hold($song, ContentHoldCheck::LoopScreen);
        $metadata = $song->refresh()->metadata?->toArray() ?? [];
        $metadata['song_publication_review'] = [
            'reasons' => [['kind' => 'song_boundary_end_unsupported', 'detail' => 'The clip ends mid-verse.']],
            'decided_at' => now()->toISOString(),
        ];
        $song->forceFill(['metadata' => $metadata])->save();

        $this->rewriteTranscript($run, $this->cleanCues());

        $outcome = app(ContentHoldRechecker::class)->recheck($run->refresh());

        self::assertSame(['cleared' => 1, 'kept' => 0], $outcome);
        $song->refresh();
        self::assertNotContains(HoldSectionForContentReview::FLAG, $song->metadata?->toArray()['review_flags'] ?? []);
        self::assertTrue($song->needs_manual_review);
    }

    #[Test]
    public function a_loop_hold_stays_when_the_rewritten_transcript_still_loops(): void
    {
        $run = $this->runWithTranscript($this->loopingCues());
        $sermon = $this->section($run, ServiceSectionType::Sermon, 0.0, 200.0);
        $this->hold($sermon, ContentHoldCheck::LoopScreen);

        $this->rewriteTranscript($run, [...$this->loopingCues(), ['start' => 190.0, 'end' => 195.0, 'text' => 'amen']]);

        $outcome = app(ContentHoldRechecker::class)->recheck($run->refresh());

        self::assertSame(['cleared' => 0, 'kept' => 1], $outcome);
        self::assertTrue($sermon->refresh()->needs_manual_review);

        $record = $this->records($sermon)[0];
        self::assertArrayNotHasKey('cleared_at', $record);
        self::assertNotEmpty($record['rechecked_at'] ?? null);
        self::assertSame($run->refresh()->serviceTranscriptSha256(), $record['transcript_sha256'] ?? null, 'A failed re-check is not repeated until the next repair.');
    }

    #[Test]
    public function nothing_is_rechecked_until_a_repair_rewrites_the_transcript(): void
    {
        $run = $this->runWithTranscript($this->cleanCues());
        $sermon = $this->section($run, ServiceSectionType::Sermon, 0.0, 200.0);
        // Held by a census that saw what the code screen cannot: no repair has happened since.
        $this->hold($sermon, ContentHoldCheck::LoopScreen);

        $outcome = app(ContentHoldRechecker::class)->recheck($run->refresh());

        self::assertSame(['cleared' => 0, 'kept' => 0], $outcome);
        self::assertTrue($sermon->refresh()->needs_manual_review);
        self::assertArrayNotHasKey('rechecked_at', $this->records($sermon)[0]);
    }

    /**
     * No fingerprint means the transcript the hold was found on could not be read,
     * so whether a repair has happened since is unknown — not that one has.
     */
    #[Test]
    public function a_hold_with_no_fingerprint_is_not_rechecked(): void
    {
        $run = $this->runWithTranscript($this->cleanCues());
        $sermon = $this->section($run, ServiceSectionType::Sermon, 0.0, 200.0);
        $this->hold($sermon, ContentHoldCheck::LoopScreen);

        $metadata = $sermon->refresh()->metadata?->toArray() ?? [];
        $metadata[HoldSectionForContentReview::METADATA_KEY][0]['transcript_sha256'] = null;
        $sermon->forceFill(['metadata' => $metadata])->save();

        self::assertSame(['cleared' => 0, 'kept' => 0], app(ContentHoldRechecker::class)->recheck($run->refresh()));
        self::assertTrue($sermon->refresh()->needs_manual_review);
    }

    #[Test]
    public function decisions_and_judgements_are_never_cleared_by_a_recheck(): void
    {
        $run = $this->runWithTranscript($this->loopingCues());
        $sermon = $this->section($run, ServiceSectionType::Sermon, 0.0, 200.0);
        $this->hold($sermon, ContentHoldCheck::LoopScreen);
        app(HoldSectionForContentReview::class)($sermon->refresh(), 'Duplicate-performance identity unresolved', 'plan §4.4', ContentHoldCheck::Decision);

        $this->rewriteTranscript($run, $this->cleanCues());

        $outcome = app(ContentHoldRechecker::class)->recheck($run->refresh());

        self::assertSame(['cleared' => 1, 'kept' => 0], $outcome, 'A decision is not re-checked, so it is neither cleared nor counted.');
        $sermon->refresh();
        self::assertTrue($sermon->needs_manual_review, 'The decision still holds the sermon.');
        self::assertContains(HoldSectionForContentReview::FLAG, $sermon->metadata?->toArray()['review_flags'] ?? []);

        [$loop, $decision] = $this->records($sermon);
        self::assertSame('loop_screen', $loop['cleared_by'] ?? null);
        self::assertArrayNotHasKey('cleared_at', $decision);
    }

    #[Test]
    public function a_lyric_hold_clears_when_the_section_now_sings_its_bound_song(): void
    {
        $bound = $this->song('There Is A Higher Throne', self::THRONE_LYRICS);
        $this->song('Praise The Lord Ye Heavens', self::PRAISE_LYRICS);

        $run = $this->runWithTranscript([['start' => 10.0, 'end' => 60.0, 'text' => self::PRAISE_LYRICS]]);
        $song = $this->section($run, ServiceSectionType::Song, 0.0, 100.0, $bound);
        $this->hold($song, ContentHoldCheck::LyricComparison);

        $this->rewriteTranscript($run, [['start' => 10.0, 'end' => 60.0, 'text' => self::THRONE_LYRICS]]);

        $outcome = app(ContentHoldRechecker::class)->recheck($run->refresh());

        self::assertSame(['cleared' => 1, 'kept' => 0], $outcome);
        self::assertFalse($song->refresh()->needs_manual_review);
        self::assertSame('lyric_comparison', $this->records($song)[0]['cleared_by'] ?? null);
    }

    #[Test]
    public function a_lyric_hold_stays_when_the_section_still_sings_another_song(): void
    {
        $bound = $this->song('There Is A Higher Throne', self::THRONE_LYRICS);
        $this->song('Praise The Lord Ye Heavens', self::PRAISE_LYRICS);

        $run = $this->runWithTranscript([['start' => 10.0, 'end' => 60.0, 'text' => self::PRAISE_LYRICS]]);
        $song = $this->section($run, ServiceSectionType::Song, 0.0, 100.0, $bound);
        $this->hold($song, ContentHoldCheck::LyricComparison);

        $this->rewriteTranscript($run, [['start' => 12.0, 'end' => 62.0, 'text' => self::PRAISE_LYRICS]]);

        $outcome = app(ContentHoldRechecker::class)->recheck($run->refresh());

        self::assertSame(['cleared' => 0, 'kept' => 1], $outcome);
        self::assertTrue($song->refresh()->needs_manual_review);
    }

    /**
     * A lyric comparison reads the binding as well as the transcript, so a binding
     * decision is a change of evidence even when no repair has touched the text
     * (1287 §3596: the sung words name #797, but its item bound no song).
     */
    #[Test]
    public function a_lyric_hold_is_rechecked_when_the_binding_changes_though_the_transcript_has_not(): void
    {
        $throne = $this->song('There Is A Higher Throne', self::THRONE_LYRICS);
        $praise = $this->song('Praise The Lord Ye Heavens', self::PRAISE_LYRICS);

        $run = $this->runWithTranscript([['start' => 10.0, 'end' => 60.0, 'text' => self::THRONE_LYRICS]]);
        $song = $this->section($run, ServiceSectionType::Song, 0.0, 100.0, $praise);
        $this->hold($song, ContentHoldCheck::LyricComparison);

        self::assertSame(['cleared' => 0, 'kept' => 0], app(ContentHoldRechecker::class)->recheck($run->refresh()), 'Nothing has changed since the hold.');

        $song->refresh()->churchServiceItem->forceFill(['song_id' => $throne->id])->save();

        self::assertSame(['cleared' => 1, 'kept' => 0], app(ContentHoldRechecker::class)->recheck($run->refresh()));
        self::assertFalse($song->refresh()->needs_manual_review);
    }

    #[Test]
    public function a_failed_lyric_recheck_records_the_binding_it_read(): void
    {
        $throne = $this->song('There Is A Higher Throne', self::THRONE_LYRICS);
        $this->song('Praise The Lord Ye Heavens', self::PRAISE_LYRICS);

        $run = $this->runWithTranscript([['start' => 10.0, 'end' => 60.0, 'text' => self::THRONE_LYRICS]]);
        $song = $this->section($run, ServiceSectionType::Song, 0.0, 100.0);
        $this->hold($song, ContentHoldCheck::LyricComparison);
        $this->forgetBinding($song);

        self::assertSame(['cleared' => 0, 'kept' => 1], app(ContentHoldRechecker::class)->recheck($run->refresh()), 'A record from before bindings were recorded is checked once.');
        self::assertArrayHasKey('song_id', $this->records($song->refresh())[0]);
        self::assertNull($this->records($song)[0]['song_id']);
        self::assertSame(['cleared' => 0, 'kept' => 0], app(ContentHoldRechecker::class)->recheck($run->refresh()), 'Then not again until something changes.');

        $song->forceFill(['church_service_item_id' => ChurchServiceItem::factory()->create(['song_id' => $throne->id])->id])->save();

        self::assertSame(['cleared' => 1, 'kept' => 0], app(ContentHoldRechecker::class)->recheck($run->refresh()));
    }

    /**
     * The hold was raised by the census lyric scorer, so it clears only on that
     * scorer's positive reading of the bound song — not on a reading it cannot decide.
     */
    #[Test]
    public function a_lyric_hold_does_not_clear_on_an_undecided_reading(): void
    {
        $throne = $this->song('There Is A Higher Throne', self::THRONE_LYRICS);
        $this->song('Praise The Lord Ye Heavens', self::PRAISE_LYRICS);

        $run = $this->runWithTranscript([['start' => 10.0, 'end' => 60.0, 'text' => self::PRAISE_LYRICS]]);
        $song = $this->section($run, ServiceSectionType::Song, 0.0, 100.0, $throne);
        $this->hold($song, ContentHoldCheck::LyricComparison);

        $this->rewriteTranscript($run, [['start' => 10.0, 'end' => 60.0, 'text' => 'There is a higher throne and we lift our hands and we give thanks this morning for the good news of the gospel']]);

        self::assertSame(['cleared' => 0, 'kept' => 1], app(ContentHoldRechecker::class)->recheck($run->refresh()));
        self::assertTrue($song->refresh()->needs_manual_review);
    }

    /**
     * 2026-12-17: the §4.1b song-edge census held 909, 1462, 2459 and 461695 because each clip
     * left out verses of its own song. A later re-detection moved each span over those verses,
     * but a boundary hold had no check in code, so all four still waited for a person.
     * {@see SongLyricsOutsideSection} was
     * built from that census, so where it sees the defect at the hold's own span it can re-test it.
     */
    #[Test]
    public function a_boundary_hold_clears_when_the_moved_span_takes_in_the_verses_it_left_out(): void
    {
        $song = $this->section($this->runWithSungEdge(), ServiceSectionType::Song, 100.0, 200.0, $this->song('Praise the Lord', self::PRAISE_LYRICS));
        $this->hold($song, ContentHoldCheck::Boundary);
        $this->moveSpan($song, 100.0, 300.0);

        $outcome = app(ContentHoldRechecker::class)->recheck($song->processingLog->refresh());

        self::assertSame(['cleared' => 1, 'kept' => 0], $outcome);
        $song->refresh();
        self::assertNotContains(HoldSectionForContentReview::FLAG, $song->metadata?->toArray()['review_flags'] ?? []);

        $record = $this->records($song)[0];
        self::assertSame('boundary', $record['cleared_by'] ?? null);
        self::assertStringContainsString('100.0', (string) ($record['cleared_reason'] ?? ''));
    }

    #[Test]
    public function a_boundary_hold_stays_when_the_moved_span_still_leaves_verses_out(): void
    {
        $song = $this->section($this->runWithSungEdge(), ServiceSectionType::Song, 100.0, 200.0, $this->song('Praise the Lord', self::PRAISE_LYRICS));
        $this->hold($song, ContentHoldCheck::Boundary);
        $this->moveSpan($song, 100.0, 230.0);

        $outcome = app(ContentHoldRechecker::class)->recheck($song->processingLog->refresh());

        self::assertSame(['cleared' => 0, 'kept' => 1], $outcome);
        self::assertTrue($song->refresh()->needs_manual_review);

        $record = $this->records($song)[0];
        self::assertArrayNotHasKey('cleared_at', $record);
        self::assertEquals(['start' => 100.0, 'end' => 230.0], $record['rechecked_span'] ?? null, 'A failed re-check is not repeated until the span moves again.');
        self::assertSame(['cleared' => 0, 'kept' => 0], app(ContentHoldRechecker::class)->recheck($song->processingLog->refresh()));
    }

    /**
     * 3640: the census heard the first verse missing, but the lyric-edge check finds nothing
     * outside the held span, so it cannot vouch that a new span repaired it.
     */
    #[Test]
    public function a_boundary_hold_the_lyric_edge_check_cannot_see_stays(): void
    {
        $song = $this->section($this->runWithSungEdge(), ServiceSectionType::Song, 100.0, 300.0, $this->song('Praise the Lord', self::PRAISE_LYRICS));
        $this->hold($song, ContentHoldCheck::Boundary);
        $this->moveSpan($song, 90.0, 300.0);

        $outcome = app(ContentHoldRechecker::class)->recheck($song->processingLog->refresh());

        self::assertSame(['cleared' => 0, 'kept' => 1], $outcome);
        self::assertTrue($song->refresh()->needs_manual_review);
        self::assertStringContainsString('does not see', (string) ($this->records($song)[0]['recheck_result'] ?? ''));
    }

    /**
     * 989: a hold raised on an old joined span (another song plus speech) was carried to the
     * next song. The check sees that song's lyrics after the old span, but the hold was never
     * about them: the clip no longer contains the content it was found on.
     */
    #[Test]
    public function a_boundary_hold_carried_to_a_clip_that_no_longer_holds_its_content_stays(): void
    {
        $song = $this->section($this->runWithSungEdge(), ServiceSectionType::Song, 20.0, 105.0, $this->song('Praise the Lord', self::PRAISE_LYRICS));
        $this->hold($song, ContentHoldCheck::Boundary);
        $this->moveSpan($song, 100.0, 300.0);

        self::assertSame(['cleared' => 0, 'kept' => 1], app(ContentHoldRechecker::class)->recheck($song->processingLog->refresh()));
        self::assertStringContainsString('no longer holds', (string) ($this->records($song->refresh())[0]['recheck_result'] ?? ''));
    }

    #[Test]
    public function a_boundary_hold_is_not_rechecked_until_its_span_moves(): void
    {
        $song = $this->section($this->runWithSungEdge(), ServiceSectionType::Song, 100.0, 200.0, $this->song('Praise the Lord', self::PRAISE_LYRICS));
        $this->hold($song, ContentHoldCheck::Boundary);

        self::assertSame(['cleared' => 0, 'kept' => 0], app(ContentHoldRechecker::class)->recheck($song->processingLog->refresh()));
        self::assertArrayNotHasKey('rechecked_at', $this->records($song->refresh())[0]);
    }

    /** Only songs have a lyric edge to re-test; a talk's boundary hold is a judgement. */
    #[Test]
    public function a_boundary_hold_on_a_talk_is_never_rechecked(): void
    {
        $talk = $this->section($this->runWithSungEdge(), ServiceSectionType::ShortTalk, 100.0, 200.0);
        $this->hold($talk, ContentHoldCheck::Boundary);
        $this->moveSpan($talk, 100.0, 300.0);

        self::assertSame(['cleared' => 0, 'kept' => 0], app(ContentHoldRechecker::class)->recheck($talk->processingLog->refresh()));
        self::assertTrue($talk->refresh()->needs_manual_review);
    }

    #[Test]
    public function an_unreadable_transcript_keeps_every_hold(): void
    {
        $run = $this->runWithTranscript($this->loopingCues());
        $sermon = $this->section($run, ServiceSectionType::Sermon, 0.0, 200.0);
        $this->hold($sermon, ContentHoldCheck::LoopScreen);

        Storage::disk('local')->delete(self::TRANSCRIPT_PATH);

        $outcome = app(ContentHoldRechecker::class)->recheck($run->refresh());

        self::assertSame(['cleared' => 0, 'kept' => 0], $outcome);
        self::assertTrue($sermon->refresh()->needs_manual_review);
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function runWithTranscript(array $cues): MediaProcessingLog
    {
        $this->writeTranscript($cues);

        return MediaProcessingLog::factory()->livestream()->completed()->create([
            'processing_metadata' => ['service_transcript_path' => self::TRANSCRIPT_PATH],
        ]);
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function rewriteTranscript(MediaProcessingLog $run, array $cues): void
    {
        $this->writeTranscript($cues);
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function writeTranscript(array $cues): void
    {
        Storage::disk('local')->put(self::TRANSCRIPT_PATH, json_encode([
            'cues' => $cues,
            'duration' => 3600.0,
            'source' => 'whisper',
            'unobservable_windows' => [],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array{start: float, end: float, text: string}>
     */
    private function loopingCues(): array
    {
        $cues = [['start' => 0.0, 'end' => 10.0, 'text' => 'Let us turn to the gospel of Mark this morning.']];

        for ($i = 0; $i < 8; $i++) {
            $cues[] = ['start' => 10.0 + $i * 5, 'end' => 15.0 + $i * 5, 'text' => self::LOOP];
        }

        return $cues;
    }

    /**
     * @return list<array{start: float, end: float, text: string}>
     */
    private function cleanCues(): array
    {
        return [
            ['start' => 0.0, 'end' => 10.0, 'text' => 'Let us turn to the gospel of Mark this morning.'],
            ['start' => 10.0, 'end' => 20.0, 'text' => 'And he said unto them, go ye into all the world and preach the gospel.'],
            ['start' => 20.0, 'end' => 30.0, 'text' => 'That commission was given to a handful of frightened disciples.'],
            ['start' => 30.0, 'end' => 40.0, 'text' => 'They had no buildings, no money and no influence.'],
            ['start' => 40.0, 'end' => 50.0, 'text' => 'Yet within a generation the message had reached Rome itself.'],
        ];
    }

    private function section(MediaProcessingLog $run, ServiceSectionType $type, float $start, float $end, ?Song $song = null): ServiceSection
    {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => $song === null ? null : ChurchServiceItem::factory()->create(['song_id' => $song->id])->id,
            'section_type' => $type,
            'start_time' => $start,
            'end_time' => $end,
            'duration' => $end - $start,
            'needs_manual_review' => false,
            'metadata' => ['review_flags' => []],
        ]);
    }

    private function song(string $title, string $lyrics): Song
    {
        return Song::factory()->create(['title' => $title, 'canonical_key' => Song::canonicalizeKey($title), 'lyrics_plain' => $lyrics]);
    }

    private function hold(ServiceSection $section, ContentHoldCheck $foundBy): void
    {
        app(HoldSectionForContentReview::class)($section->refresh(), 'Found by '.$foundBy->value, 'census register', $foundBy);
    }

    /**
     * As a record raised before holds recorded their binding.
     */
    private function forgetBinding(ServiceSection $section): void
    {
        $metadata = $section->refresh()->metadata?->toArray() ?? [];
        unset($metadata[HoldSectionForContentReview::METADATA_KEY][0]['song_id']);
        $section->forceFill(['metadata' => $metadata])->save();
    }

    /**
     * A song sung from 100 s to 300 s over unbroken sound, its later verses after 200 s.
     */
    private function runWithSungEdge(): MediaProcessingLog
    {
        $run = $this->runWithTranscript([
            ['start' => 110.0, 'end' => 125.0, 'text' => 'Praise the Lord, ye heavens adore him.'],
            ['start' => 125.0, 'end' => 140.0, 'text' => 'Praise him, angels in the height.'],
            ['start' => 210.0, 'end' => 225.0, 'text' => 'Sun and moon rejoice before him.'],
            ['start' => 240.0, 'end' => 255.0, 'text' => 'Praise him all ye stars of light.'],
        ]);

        config([
            'media-processing.segmentation.adaptive_thresholds.enabled' => false,
            'media-processing.segmentation.rms_threshold' => -45.0,
        ]);

        $lines = [];

        for ($tenth = 0; $tenth < 4000; $tenth++) {
            $time = $tenth / 10;
            $lines[] = sprintf('pts_time:%.3f', $time);
            $lines[] = sprintf('lavfi.astats.Overall.RMS_level=%.1f', $time >= 100.0 && $time < 300.0 ? -18.0 : -60.0);
        }

        Storage::disk('local')->put('service-transcripts/run.rms.json', implode("\n", $lines));
        $run->forceFill(['rms_log_path' => 'service-transcripts/run.rms.json'])->save();

        return $run;
    }

    /** As a re-detection that carried the hold to a section with a new span. */
    private function moveSpan(ServiceSection $section, float $start, float $end): void
    {
        $section->refresh()->forceFill(['start_time' => $start, 'end_time' => $end, 'duration' => $end - $start])->save();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function records(ServiceSection $section): array
    {
        return $section->metadata?->toArray()[HoldSectionForContentReview::METADATA_KEY] ?? [];
    }
}
