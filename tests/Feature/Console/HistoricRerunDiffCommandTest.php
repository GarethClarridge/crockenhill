<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\ContentHoldCheck;
use App\Enums\ProcessingStatus;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ScripturePassage;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\SongVideo;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\HistoricMedia\HistoricRerunSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HistoricRerunDiffCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = 'rerun-diff-test-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists(storage_path('app/private/'.$this->directory));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/private/'.$this->directory));

        parent::tearDown();
    }

    #[Test]
    public function it_writes_a_snapshot_bound_to_its_membership(): void
    {
        $run = $this->processingRun();
        $this->section($run, ServiceSectionType::Sermon, 600, 2400);

        $this->artisan('historic-import:rerun-snapshot', ['runs' => [$run->id, $run->id], '--output' => $this->path('before.json')])
            ->expectsOutputToContain('Captured 1 run(s)')
            ->assertSuccessful();

        $snapshot = HistoricRerunSnapshot::fromFile(storage_path('app/private/'.$this->path('before.json')));

        self::assertSame([$run->id], $snapshot->membership);
        self::assertCount(1, $snapshot->runs[$run->id]['sections']);
        self::assertSame('0600', substr(sprintf('%o', fileperms(storage_path('app/private/'.$this->path('before.json')))), -4));
    }

    #[Test]
    public function it_refuses_to_overwrite_a_snapshot(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);

        $this->artisan('historic-import:rerun-snapshot', ['runs' => [$run->id], '--output' => $this->path('before.json')])
            ->expectsOutputToContain('created once')
            ->assertFailed();
    }

    #[Test]
    public function it_refuses_a_run_that_does_not_exist(): void
    {
        $this->artisan('historic-import:rerun-snapshot', ['runs' => [999_999], '--output' => $this->path('before.json')])
            ->expectsOutputToContain('run #999999 not found')
            ->assertFailed();

        self::assertFileDoesNotExist(storage_path('app/private/'.$this->path('before.json')));
    }

    #[Test]
    public function it_reports_nothing_for_an_unchanged_run(): void
    {
        $run = $this->processingRun();
        $this->section($run, ServiceSectionType::Song, 100, 300);
        $this->section($run, ServiceSectionType::Sermon, 600, 2400);
        $this->snapshot([$run->id]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')])
            ->expectsOutputToContain('0 of 1 run(s) changed; 0 need attention')
            ->assertSuccessful();

        self::assertSame([], $this->report()['runs'][(string) $run->id]['changes']);
    }

    /**
     * Sync renumbers every section after an insert. Pairing by order would compare each
     * shifted section with its neighbour and report every one as changed.
     */
    #[Test]
    public function it_pairs_sections_by_overlap_so_an_insert_reads_as_one_addition(): void
    {
        $run = $this->processingRun();
        $this->section($run, ServiceSectionType::Song, 100, 300, order: 1);
        $reading = $this->section($run, ServiceSectionType::BibleReading, 400, 550, order: 2);
        $sermon = $this->section($run, ServiceSectionType::Sermon, 600, 2400, order: 3);
        $this->snapshot([$run->id]);

        $sermon->update(['section_order' => 4]);
        $reading->update(['section_order' => 3]);
        $this->section($run, ServiceSectionType::Prayer, 320, 390, order: 2);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')])
            ->assertSuccessful();

        $changes = $this->report()['runs'][(string) $run->id]['changes'];

        self::assertSame(['section_added'], array_column($changes, 'kind'));
        self::assertStringContainsString('prayer 320.0–390.0', $changes[0]['section']);
    }

    #[Test]
    public function it_reports_retyping_rebinding_and_span_moves_on_a_paired_section(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Other, 100, 400);
        $this->snapshot([$run->id]);

        $section->update(['section_type' => ServiceSectionType::ShortTalk, 'end_time' => 380, 'duration' => 280, 'title' => 'Augustine of Hippo']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')])
            ->assertSuccessful();

        $kinds = array_column($this->report()['runs'][(string) $run->id]['changes'], 'kind');

        self::assertContains('section_retyped', $kinds);
        self::assertContains('section_retitled', $kinds);
        self::assertContains('section_span_moved', $kinds);
    }

    #[Test]
    public function it_ignores_boundary_snapping_below_half_a_second(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Sermon, 600, 2400);
        $this->snapshot([$run->id]);

        $section->update(['end_time' => 2400.3, 'duration' => 1800.3]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain('0 of 1 run(s) changed')
            ->assertSuccessful();
    }

    #[Test]
    public function it_needs_attention_when_a_live_hold_is_gone(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300, holds: [$this->hold('Looped text')]);
        $this->snapshot([$run->id]);

        $section->update(['metadata' => ['review_flags' => ['content_defect_hold']]]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')])
            ->expectsOutputToContain('live loop_screen hold on')
            ->assertFailed();

        self::assertSame(['hold_dropped'], array_column($this->report()['runs'][(string) $run->id]['changes'], 'kind'));
    }

    #[Test]
    public function it_reports_a_hold_cleared_by_its_check_without_needing_attention(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300, holds: [$this->hold('Looped text')]);
        $this->snapshot([$run->id]);

        $section->update(['metadata' => ['content_holds' => [[...$this->hold('Looped text'), 'cleared_at' => now()->toIso8601String()]], 'review_flags' => ['content_defect_hold']]]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')])
            ->assertSuccessful();

        self::assertSame(['hold_cleared'], array_column($this->report()['runs'][(string) $run->id]['changes'], 'kind'));
    }

    /**
     * A hold follows its content, so a re-detection that splits or moves a section may
     * leave it on a different row. That is containment kept, not lost.
     */
    #[Test]
    public function it_follows_a_hold_carried_to_another_section(): void
    {
        $run = $this->processingRun();
        $first = $this->section($run, ServiceSectionType::Song, 100, 300, holds: [$this->hold('Looped text')]);
        $second = $this->section($run, ServiceSectionType::Song, 400, 600);
        $this->snapshot([$run->id]);

        $first->update(['metadata' => []]);
        $second->update(['metadata' => ['content_holds' => [$this->hold('Looped text')]]]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')])
            ->assertSuccessful();

        $kinds = array_column($this->report()['runs'][(string) $run->id]['changes'], 'kind');

        self::assertContains('hold_carried', $kinds);
        self::assertNotContains('hold_dropped', $kinds);
    }

    #[Test]
    public function it_needs_attention_when_a_section_leaves_review_or_loses_its_media(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Sermon, 600, 2400);
        $section->update(['needs_manual_review' => true, 'extracted_video_path' => 'sections/1.mp4', 'extracted_at' => now()]);
        $this->snapshot([$run->id]);

        $section->update(['needs_manual_review' => false, 'extracted_video_path' => null, 'extracted_at' => null]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain('left review')
            ->expectsOutputToContain('lost its extracted media')
            ->assertFailed();
    }

    /**
     * A detection round cuts nothing (plan §4.0), so its sections lose their old clips and the
     * review a clip decides has not been made yet. Those are pending until the frozen commit's
     * extraction, whose diff applies the full checks; they do not fail a round.
     */
    #[Test]
    public function a_detection_round_leaves_media_custody_pending_rather_than_failing(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $section->update(['needs_manual_review' => true, 'extracted_video_path' => 'sections/1.mp4', 'extracted_at' => now()]);
        $this->snapshot([$run->id]);

        $section->update(['needs_manual_review' => false, 'extracted_video_path' => null, 'extracted_at' => null]);
        $this->deferMedia($run);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')])
            ->expectsOutputToContain('pending extraction')
            ->assertSuccessful();

        $result = $this->report()['runs'][(string) $run->id];

        self::assertSame([], $result['attention']);
        self::assertContains('Song 100.0–300.0 → Song 100.0–300.0 lost its extracted media', array_map(static fn (string $item): string => str_replace('§'.$section->id.' song', 'Song', $item), $result['pending']));
    }

    /**
     * Full pass 2026-10-10: once Tier C is dispatched the latest stamp no longer defers media, but
     * the clips a recompose discarded are only re-cut when the run's queued cut reaches the one
     * ffmpeg worker, hours later. Until that cut finishes they are still pending, not lost.
     */
    #[Test]
    public function an_extraction_still_running_leaves_media_custody_pending(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $section->update(['extracted_video_path' => 'sections/1.mp4', 'extracted_at' => now()]);
        $this->snapshot([$run->id]);

        $section->update(['extracted_video_path' => null, 'extracted_at' => null]);
        $this->deferMedia($run);
        $run->amendLatestCorpusRerunStamp(['media' => 'extracted', 'extraction_dispatched_at' => '2026-09-24T20:00:00+00:00']);
        $run->update(['status' => ProcessingStatus::Pending]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        $result = $this->report()['runs'][(string) $run->id];

        self::assertNotContains(true, array_map(static fn (string $item): bool => str_contains($item, 'lost its extracted media'), $result['attention']));
        self::assertContains(true, array_map(static fn (string $item): bool => str_contains($item, 'lost its extracted media'), $result['pending']));
    }

    /**
     * Round 2026-12-05, run 991: the cut of a re-detected talk was refused for an unplaced edge.
     * A refused cut is containment, listed for review; media lost for any other cause still stops.
     */
    #[Test]
    #[DataProvider('blockedExtractions')]
    public function a_refused_cut_is_pending_while_other_lost_media_needs_attention(?string $reason, bool $refused): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::ShortTalk, 100, 300);
        $section->update(['extracted_video_path' => 'sections/1.mp4', 'extracted_at' => now()]);
        $this->snapshot([$run->id]);

        $section->update([
            'extracted_video_path' => null,
            'extracted_at' => null,
            'metadata' => $reason === null ? [] : ['publication_candidate_extraction_blocked' => ['reason' => $reason]],
        ]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        $result = $this->report()['runs'][(string) $run->id];
        $lost = static fn (array $items): array => array_values(array_filter($items, static fn (string $item): bool => str_contains($item, 'lost its extracted media')));

        self::assertCount($refused ? 0 : 1, $lost($result['attention']));
        self::assertCount($refused ? 1 : 0, $lost($result['pending']));
    }

    public static function blockedExtractions(): array
    {
        return [
            'invalid plan' => ['cut_plan_invalid', true],
            'reaches held content' => ['span_crosses_held_section', true],
            'missing word timings' => ['edge_word_timings_missing', false],
            'nothing recorded' => [null, false],
        ];
    }

    /**
     * Full pass 2026-10-10, run 964: an extraction that parks the run for review (sermon composition)
     * cuts nothing until the review is answered, so the clips it will replace are still pending.
     */
    #[Test]
    public function an_extraction_held_for_review_leaves_media_custody_pending(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $section->update(['extracted_video_path' => 'sections/1.mp4', 'extracted_at' => now()]);
        $this->snapshot([$run->id]);

        $section->update(['extracted_video_path' => null, 'extracted_at' => null]);
        $this->deferMedia($run);
        $run->amendLatestCorpusRerunStamp(['media' => 'extracted', 'extraction_dispatched_at' => '2026-09-24T20:00:00+00:00']);
        $metadata = $run->fresh()?->processing_metadata?->toArray() ?? [];
        $run->update([
            'status' => ProcessingStatus::Failed,
            'processing_metadata' => [...$metadata, 'manual_review' => ['status' => 'required', 'reason_code' => 'sermon_composition_review']],
        ]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        $result = $this->report()['runs'][(string) $run->id];

        self::assertNotContains(true, array_map(static fn (string $item): bool => str_contains($item, 'lost its extracted media'), $result['attention']));
        self::assertContains(true, array_map(static fn (string $item): bool => str_contains($item, 'lost its extracted media'), $result['pending']));
    }

    /**
     * Full pass 2026-10-11, run 968: a talk flagged for review is kept out of publication candidates
     * until it is answered, so a finished cut leaves it without a clip until then: pending, not lost.
     */
    #[Test]
    public function a_section_under_review_that_lost_its_clip_is_pending(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::ShortTalk, 100, 300);
        $section->update(['extracted_video_path' => 'sections/1.mp4', 'extracted_at' => now()]);
        $this->snapshot([$run->id]);

        $section->update(['extracted_video_path' => null, 'extracted_at' => null, 'needs_manual_review' => true]);
        $this->deferMedia($run);
        $run->amendLatestCorpusRerunStamp(['media' => 'extracted', 'extraction_dispatched_at' => '2026-09-24T20:00:00+00:00']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        $result = $this->report()['runs'][(string) $run->id];

        self::assertNotContains(true, array_map(static fn (string $item): bool => str_contains($item, 'lost its extracted media'), $result['attention']));
        self::assertContains(true, array_map(static fn (string $item): bool => str_contains($item, 're-cut once its review is answered'), $result['pending']));
    }

    /**
     * A song the re-run's matching demoted from confirmed to inferred is never published, so its
     * cut drops the clip by design: a counted finding for the follow-up round, not a custody loss
     * (full pass 2026-10-11, run 1311's "I Will Sing of the Lamb"; 62 songs).
     */
    #[Test]
    public function a_song_demoted_to_an_inferred_match_that_lost_its_clip_is_pending(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $section->update([
            'extracted_video_path' => 'sections/1.mp4',
            'extracted_at' => now(),
            'song_match_type' => ServiceSectionSongMatchType::Confirmed,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval,
        ]);
        $this->snapshot([$run->id]);

        $section->update([
            'extracted_video_path' => null,
            'extracted_at' => null,
            'song_match_type' => ServiceSectionSongMatchType::Inferred,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
        ]);
        $this->deferMedia($run);
        $run->amendLatestCorpusRerunStamp(['media' => 'extracted', 'extraction_dispatched_at' => '2026-09-24T20:00:00+00:00']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        $result = $this->report()['runs'][(string) $run->id];

        self::assertSame([], $result['attention']);
        self::assertContains(true, array_map(static fn (string $item): bool => str_contains($item, 'song match demoted to inferred'), $result['pending']));
    }

    /**
     * A song found playing a recording another song section also plays makes no clip (S18), even
     * when its earlier clip was public: a withdrawal by design, not a custody loss. Run 965's
     * "Who has held the oceans" (partner 1334) latched a round-wide stop on 12-07.
     */
    #[Test]
    public function a_published_song_marked_as_a_played_recording_that_lost_its_clip_is_pending(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $section->update([
            'extracted_video_path' => 'sections/1.mp4',
            'extracted_at' => now(),
            'song_match_type' => ServiceSectionSongMatchType::Confirmed,
            'publication_status' => ServiceSectionPublicationStatus::Published,
            'published_at' => now(),
        ]);
        $this->snapshot([$run->id]);

        $section->update([
            'extracted_video_path' => null,
            'extracted_at' => null,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
            'published_at' => null,
            'metadata' => ['played_recording' => ['partner_keys' => ['77d3e1f3-fa9d-4d69-bd60-f78f8706dc06|3|189.994|405.54']]],
        ]);
        $this->deferMedia($run);
        $run->amendLatestCorpusRerunStamp(['media' => 'extracted', 'extraction_dispatched_at' => '2026-09-24T20:00:00+00:00']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        $result = $this->report()['runs'][(string) $run->id];

        self::assertSame([], $result['attention']);
        self::assertContains(true, array_map(static fn (string $item): bool => str_contains($item, 'played recording'), $result['pending']));
    }

    /**
     * Only the demotion is excused: a confirmed song that keeps its match and loses its clip is
     * still a custody loss.
     */
    #[Test]
    public function a_confirmed_song_that_lost_its_clip_still_needs_attention(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $section->update(['extracted_video_path' => 'sections/1.mp4', 'extracted_at' => now(), 'song_match_type' => ServiceSectionSongMatchType::Confirmed]);
        $this->snapshot([$run->id]);

        $section->update(['extracted_video_path' => null, 'extracted_at' => null]);
        $this->deferMedia($run);
        $run->amendLatestCorpusRerunStamp(['media' => 'extracted', 'extraction_dispatched_at' => '2026-09-24T20:00:00+00:00']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        self::assertContains(true, array_map(static fn (string $item): bool => str_contains($item, 'lost its extracted media'), $this->report()['runs'][(string) $run->id]['attention']));
    }

    /**
     * A song the re-run found to be something never published (the leader's spoken introduction,
     * runs 992 and 1079) loses its unpublished working copy by design: pending, not a custody loss.
     */
    #[Test]
    public function a_never_published_song_retyped_to_an_unpublished_type_that_lost_its_clip_is_pending(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 150);
        $section->update(['extracted_video_path' => 'sections/1.mp4', 'extracted_at' => now(), 'publication_status' => ServiceSectionPublicationStatus::PendingApproval]);
        $this->snapshot([$run->id]);

        $section->update([
            'section_type' => ServiceSectionType::Other,
            'title' => 'Introduction to concluding song',
            'extracted_video_path' => null,
            'extracted_at' => null,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
        ]);
        $this->deferMedia($run);
        $run->amendLatestCorpusRerunStamp(['media' => 'extracted', 'extraction_dispatched_at' => '2026-09-24T20:00:00+00:00']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        $result = $this->report()['runs'][(string) $run->id];

        self::assertSame([], $result['attention']);
        self::assertContains(true, array_map(static fn (string $item): bool => str_contains($item, 'retyped to other, which is never published'), $result['pending']));
    }

    /**
     * Final round, run 1142 §164721 (2026-12-08): a re-detected six-second song flagged as a micro
     * section got no clip, and its earlier clip was only ever an unpublished staging candidate with
     * no song video. That is a withheld clip, not a custody loss; before this it latched a round
     * stop on every watcher pass.
     */
    #[Test]
    public function a_never_published_song_that_became_a_micro_section_and_lost_its_clip_is_pending(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 1534.0, 1540.01);
        $section->update(['extracted_video_path' => 'sections/1.mp4', 'extracted_at' => now(), 'publication_status' => ServiceSectionPublicationStatus::NotApplicable]);
        $this->snapshot([$run->id]);

        $section->update([
            'start_time' => 1538.96,
            'end_time' => 1545.09,
            'duration' => 6.13,
            'extracted_video_path' => null,
            'extracted_at' => null,
            'metadata' => ['review_flags' => ['structure_low_confidence', ServiceStructureValidator::FLAG_MICRO_SECTION]],
        ]);
        $this->deferMedia($run);
        $run->amendLatestCorpusRerunStamp(['media' => 'extracted', 'extraction_dispatched_at' => '2026-09-24T20:00:00+00:00']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        $result = $this->report()['runs'][(string) $run->id];

        self::assertSame([], $result['attention']);
        self::assertContains(true, array_map(static fn (string $item): bool => str_contains($item, 'a micro section, which gets no clip; its old copy was never published'), $result['pending']));
    }

    /** A micro section whose earlier clip was a published song video still loses media. */
    #[Test]
    public function a_published_song_that_became_a_micro_section_and_lost_its_clip_still_needs_attention(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 1534.0, 1540.01);
        $section->update(['extracted_video_path' => 'sections/1.mp4', 'extracted_at' => now()]);
        SongVideo::factory()->quarantined()->create(['service_section_id' => $section->id, 'publication_state' => 'published']);
        $this->snapshot([$run->id]);

        $section->update([
            'extracted_video_path' => null,
            'extracted_at' => null,
            'metadata' => ['review_flags' => [ServiceStructureValidator::FLAG_MICRO_SECTION]],
        ]);
        $this->deferMedia($run);
        $run->amendLatestCorpusRerunStamp(['media' => 'extracted', 'extraction_dispatched_at' => '2026-09-24T20:00:00+00:00']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        self::assertContains(true, array_map(static fn (string $item): bool => str_contains($item, 'lost its extracted media'), $this->report()['runs'][(string) $run->id]['attention']));
    }

    /**
     * The follow-up round, run 1002 (2026-10-14): an earlier structure left song 859's clip on what
     * became an "other" section. Recomposition inserted a section, so the sync re-bound that row to
     * new content, clip and all, and a fresh row took the "other" span with no media. The clip was
     * never the section's own and its song video survives: pending, not a custody loss.
     */
    #[Test]
    public function a_stale_song_clip_left_behind_on_a_non_song_section_is_pending(): void
    {
        [$run, $stale] = $this->staleSongClipRebound();

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        $result = $this->report()['runs'][(string) $run->id];

        self::assertSame([], $result['attention']);
        self::assertContains(true, array_map(static fn (string $item): bool => str_contains($item, 'a stale song clip on a section that is not a song'), $result['pending']));
        self::assertNotNull(SongVideo::find($stale->id));
    }

    /** If the stale clip's song video is gone, the clip is lost, whoever it belonged to. */
    #[Test]
    public function a_stale_song_clip_whose_song_video_is_gone_still_needs_attention(): void
    {
        [$run, $stale] = $this->staleSongClipRebound();
        $stale->delete();

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        self::assertContains(true, array_map(static fn (string $item): bool => str_contains($item, 'lost its extracted media'), $this->report()['runs'][(string) $run->id]['attention']));
    }

    /**
     * Only a never-published copy is excused: a published section retyped away still loses media.
     */
    #[Test]
    public function a_published_song_retyped_to_an_unpublished_type_that_lost_its_clip_still_needs_attention(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 150);
        $section->update(['extracted_video_path' => 'sections/1.mp4', 'extracted_at' => now()]);
        SongVideo::factory()->quarantined()->create(['service_section_id' => $section->id, 'publication_state' => 'published']);
        $this->snapshot([$run->id]);

        $section->update([
            'section_type' => ServiceSectionType::Other,
            'extracted_video_path' => null,
            'extracted_at' => null,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
        ]);
        $this->deferMedia($run);
        $run->amendLatestCorpusRerunStamp(['media' => 'extracted', 'extraction_dispatched_at' => '2026-09-24T20:00:00+00:00']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        self::assertContains(true, array_map(static fn (string $item): bool => str_contains($item, 'lost its extracted media'), $this->report()['runs'][(string) $run->id]['attention']));
    }

    #[Test]
    public function a_finished_extraction_that_left_a_section_without_media_needs_attention(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $section->update(['extracted_video_path' => 'sections/1.mp4', 'extracted_at' => now()]);
        $this->snapshot([$run->id]);

        $section->update(['extracted_video_path' => null, 'extracted_at' => null]);
        $this->deferMedia($run);
        $run->amendLatestCorpusRerunStamp(['media' => 'extracted', 'extraction_dispatched_at' => '2026-09-24T20:00:00+00:00']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')]);

        self::assertContains(true, array_map(static fn (string $item): bool => str_contains($item, 'lost its extracted media'), $this->report()['runs'][(string) $run->id]['attention']));
    }

    /**
     * Deferring media defers only what media decides. A hold is content, and losing one fails a
     * round as it fails any re-run.
     */
    #[Test]
    public function a_detection_round_still_needs_attention_when_a_live_hold_is_gone(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Sermon, 600, 2400, holds: [$this->hold('Saved sermon text repeats a loop')]);
        $this->snapshot([$run->id]);

        $section->update(['metadata' => []]);
        $this->deferMedia($run);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain('hold on')
            ->assertFailed();
    }

    /**
     * The round records the plan extraction would cut on its stamp; `sermon_extraction_plan`
     * still describes the media that exists, so the round's plan is what the diff compares.
     */
    #[Test]
    public function a_detection_round_is_compared_on_the_plan_it_would_cut(): void
    {
        $run = $this->processingRun();
        $run->update(['processing_metadata' => ['sermon_extraction_plan' => ['mode' => 'single_span', 'segments' => [['start_time' => 600.0, 'end_time' => 2400.0]]]]]);
        $this->snapshot([$run->id]);

        $this->deferMedia($run, ['mode' => 'single_span', 'segments' => [['start_time' => 640.0, 'end_time' => 2400.0]]]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')])
            ->assertSuccessful();

        $kinds = array_column($this->report()['runs'][(string) $run->id]['changes'], 'kind');

        self::assertContains('run_extraction_plan_changed', $kinds);
        self::assertContains('sermon_span_moved', $kinds);
    }

    /**
     * Review finding 16 (2026-11-23): the plan kept only the main spans, so a 26 s change to the MP3 alone (J4b) read
     * as no plan difference and the re-cut decision missed it.
     */
    #[Test]
    public function a_change_to_the_mp3s_spans_alone_is_a_plan_change(): void
    {
        $run = $this->processingRun();
        $video = [['start_time' => 600.0, 'end_time' => 1500.0], ['start_time' => 1500.0, 'end_time' => 2400.0]];
        $run->update(['processing_metadata' => ['sermon_extraction_plan' => ['mode' => 'concat_spans', 'segments' => $video]]]);
        $this->snapshot([$run->id]);

        $this->deferMedia($run, ['mode' => 'concat_spans', 'segments' => $video,
            'audio_segments' => [['start_time' => 600.0, 'end_time' => 1487.0], ['start_time' => 1513.0, 'end_time' => 2400.0]]]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')])
            ->assertSuccessful();

        $kinds = array_column($this->report()['runs'][(string) $run->id]['changes'], 'kind');
        self::assertContains('run_extraction_plan_changed', $kinds);
        self::assertNotContains('sermon_span_moved', $kinds, 'the outer span is unchanged');
    }

    /** An older MP3, cut before J4b, shares its video's spans: that is no change. */
    #[Test]
    public function an_mp3_with_no_spans_of_its_own_shares_its_videos(): void
    {
        $run = $this->processingRun();
        $video = [['start_time' => 600.0, 'end_time' => 2400.0]];
        $run->update(['processing_metadata' => ['sermon_extraction_plan' => ['mode' => 'single_span', 'segments' => $video]]]);
        $this->snapshot([$run->id]);

        $this->deferMedia($run, ['mode' => 'single_span', 'segments' => $video, 'audio_segments' => null]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')])
            ->assertSuccessful();

        self::assertNotContains('run_extraction_plan_changed', array_column($this->report()['runs'][(string) $run->id]['changes'], 'kind'));
    }

    /**
     * A round never runs publication, so a section that became published during one is not
     * pending anything: it is a real change of custody.
     */
    #[Test]
    public function a_detection_round_still_needs_attention_when_a_section_becomes_published(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::ShortTalk, 100, 300);
        $this->snapshot([$run->id]);

        $section->forceFill([
            'publication_status' => 'published',
            'published_sermon_id' => Sermon::factory()->create()->id,
            'published_at' => now(),
            'extracted_video_path' => 'sections/1.mp4',
            'extracted_audio_path' => 'sections/1.mp3',
            'extracted_at' => now(),
        ])->save();
        $this->deferMedia($run);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain('became public')
            ->assertFailed();
    }

    /**
     * Song review is a publication state, not `needs_manual_review`: only the boundary-evidence
     * backfill ever set the flag on a song. A song whose flag drops while it still waits for
     * approval has not left review (15 of canary 1's 23 reports).
     */
    #[Test]
    public function a_song_still_pending_approval_has_not_left_review(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $section->update(['needs_manual_review' => true, 'publication_status' => 'pending_approval']);
        $this->snapshot([$run->id]);

        $section->update(['needs_manual_review' => false]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->doesntExpectOutputToContain('left manual review')
            ->assertSuccessful();
    }

    #[Test]
    public function a_section_that_leaves_approval_still_leaves_review(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $section->update(['publication_status' => 'pending_approval', 'extracted_video_path' => 'sections/1.mp4', 'extracted_audio_path' => 'sections/1.mp3', 'extracted_at' => now()]);
        $this->snapshot([$run->id]);

        $section->update(['publication_status' => 'approved']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain('left review')
            ->assertFailed();
    }

    /**
     * The historic path publishes a song's clip into quarantine: the section reads `published`
     * while its video stays out of public view, pending §4.5. That is a change, not a custody loss.
     */
    #[Test]
    public function a_song_published_into_quarantine_is_a_change_not_an_exposure(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $this->snapshot([$run->id]);

        $section->forceFill(['publication_status' => 'published', 'published_at' => now(), 'extracted_video_path' => 'sections/1.mp4', 'extracted_audio_path' => 'sections/1.mp3', 'extracted_at' => now()])->save();
        SongVideo::factory()->quarantined()->create(['service_section_id' => $section->id]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')])
            ->doesntExpectOutputToContain('became public')
            ->assertSuccessful();

        self::assertContains('section_published_into_quarantine', array_column($this->report()['runs'][(string) $run->id]['changes'], 'kind'));
    }

    #[Test]
    public function a_song_video_that_becomes_public_needs_attention(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $video = SongVideo::factory()->quarantined()->create(['service_section_id' => $section->id]);
        $this->snapshot([$run->id]);

        $video->update(['publication_state' => 'published']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain('became public')
            ->assertFailed();
    }

    #[Test]
    public function a_sermon_that_becomes_public_needs_attention(): void
    {
        $run = $this->processingRun();
        $run->sermon?->update(['publication_state' => 'quarantined']);
        $this->snapshot([$run->id]);

        $run->sermon?->update(['publication_state' => 'published']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain('became public')
            ->assertFailed();
    }

    /**
     * Extraction parks a run whose sermon is held: containment working, with a named repair
     * (`sermons:re-extract --held-section`). It is pending, not a failed re-run.
     */
    #[Test]
    public function a_run_parked_for_its_held_sermon_is_pending_not_failed(): void
    {
        $run = $this->processingRun();
        $this->section($run, ServiceSectionType::Sermon, 600, 2400, holds: [$this->hold('H10b listening: the stored transcript is wrong in this window')]);
        $this->snapshot([$run->id]);

        $run->update([
            'status' => 'failed',
            'current_step' => 'manual_review_required',
            'processing_metadata' => ['manual_review' => ['status' => 'required', 'reason_code' => 'sermon_section_content_held']],
        ]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')])
            ->expectsOutputToContain('parked for its held sermon')
            ->assertSuccessful();

        self::assertSame([], $this->report()['runs'][(string) $run->id]['attention']);
    }

    #[Test]
    public function it_reports_a_song_review_verdict_that_changed(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $section->update(['metadata' => ['song_publication_review' => ['reasons' => [['kind' => 'short_song_clip']]]]]);
        $this->snapshot([$run->id]);

        $section->update(['metadata' => ['song_publication_review' => ['reasons' => [['kind' => 'song_identity_unverified']]]]]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json'), '--output' => $this->path('diff.json')])
            ->assertSuccessful();

        $changes = array_values(array_filter(
            $this->report()['runs'][(string) $run->id]['changes'],
            static fn (array $change): bool => $change['kind'] === 'section_song_review_changed',
        ));

        self::assertSame([['short_song_clip'], ['song_identity_unverified']], [$changes[0]['before'], $changes[0]['after']]);
    }

    #[Test]
    public function it_needs_attention_when_a_run_is_left_unfinished(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);

        $run->update(['status' => 'failed', 'current_step' => 'extract_sermon']);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain('run is failed after the re-run')
            ->assertFailed();
    }

    /**
     * Canary 3 re-detected run 936, a failed sibling took its service in reconciliation, and the
     * diff reported the supersession as a plain change: every later round then refused the run.
     */
    #[Test]
    public function it_needs_attention_when_a_run_is_superseded_by_the_re_run(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);

        $run->update(['superseded_at' => now()]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain('run was superseded by the re-run')
            ->assertFailed();
    }

    /**
     * Enrichment is queued, not awaited, so nothing noticed when sermons 908–915 never got
     * their passage. Every batch's diff is the reconciliation: a reference without a passage
     * needs attention whether or not the re-run changed it.
     */
    #[Test]
    public function it_needs_attention_for_a_sermon_reference_with_no_linked_passage(): void
    {
        $sermon = Sermon::factory()->create(['reference' => 'Titus 3:1-8', 'scripture_passage_id' => null]);
        $run = $this->processingRun();
        $run->update(['sermon_id' => $sermon->id]);
        $this->snapshot([$run->id]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain(sprintf('sermon %d names Titus 3:1-8 but no passage is linked', $sermon->id))
            ->assertFailed();
    }

    #[Test]
    public function it_does_not_flag_a_sermon_with_no_reference(): void
    {
        $sermon = Sermon::factory()->create(['reference' => null, 'scripture_passage_id' => null]);
        $run = $this->processingRun();
        $run->update(['sermon_id' => $sermon->id]);
        $this->snapshot([$run->id]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain('0 need attention')
            ->assertSuccessful();
    }

    #[Test]
    public function it_does_not_flag_a_run_that_was_already_unfinished(): void
    {
        $run = $this->processingRun();
        $run->update(['status' => 'failed', 'current_step' => 'manual_review_required']);
        $this->snapshot([$run->id]);

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain('0 of 1 run(s) changed; 0 need attention')
            ->assertSuccessful();
    }

    #[Test]
    public function it_refuses_a_snapshot_whose_membership_was_edited(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);

        $path = storage_path('app/private/'.$this->path('before.json'));
        $data = json_decode((string) file_get_contents($path), true);
        $data['membership'][] = 1;
        chmod($path, 0600);
        file_put_contents($path, json_encode($data));

        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain('membership does not match its recorded hash')
            ->assertFailed();
    }

    private function processingRun(): MediaProcessingLog
    {
        // A linked sermon, as every historic sermon but 908–915 is; the unlinked case has its own test.
        return MediaProcessingLog::factory()->livestream()->completed()->create([
            'sermon_id' => Sermon::factory()->create(['reference' => 'John 3:16', 'scripture_passage_id' => ScripturePassage::factory()])->id,
            'sermon_start_time' => 600.0,
            'sermon_end_time' => 2400.0,
        ]);
    }

    /**
     * Stamp the run as a finished detection round that deferred its media.
     *
     * @param  array<string, mixed>|null  $plan
     */
    private function deferMedia(MediaProcessingLog $run, ?array $plan = null): void
    {
        $run->putCorpusRerunStamp([
            'grounds' => 'corpus_rerun',
            'git_commit' => str_repeat('a', 40),
            'media' => 'deferred',
            'dispatched_at' => '2026-09-24T19:00:00+00:00',
            'media_recorded_at' => '2026-09-24T19:30:00+00:00',
            'deferred_extraction_plan' => $plan ?? $run->fresh()?->processing_metadata?->toArray()['sermon_extraction_plan'] ?? null,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $holds
     */
    /**
     * Run 1002's shape: an "other" section carrying a song's clip, then a sync that re-binds its row
     * to a prayer elsewhere and gives the "other" span a fresh row with no media.
     *
     * @return array{0: MediaProcessingLog, 1: SongVideo}
     */
    private function staleSongClipRebound(): array
    {
        $run = $this->processingRun();
        $row = $this->section($run, ServiceSectionType::Other, 1811.88, 1833.08, order: 11);
        $row->update(['title' => 'Introduction to the next song', 'extracted_video_path' => 'sermons/songs/859/1229.mp4', 'extracted_at' => now()]);
        $stale = SongVideo::factory()->quarantined()->create(['service_section_id' => $row->id]);
        $this->snapshot([$run->id]);

        $row->update(['section_type' => ServiceSectionType::Prayer, 'title' => 'Prayer', 'start_time' => 1381.08, 'end_time' => 1807.14, 'duration' => 1807.14 - 1381.08]);
        $this->section($run, ServiceSectionType::Other, 1811.88, 1833.08, order: 12)->update(['title' => 'Introduction to the next song']);
        $this->deferMedia($run);
        $run->amendLatestCorpusRerunStamp(['media' => 'extracted', 'extraction_dispatched_at' => '2026-10-13T23:30:00+00:00']);

        return [$run, $stale];
    }

    private function section(MediaProcessingLog $run, ServiceSectionType $type, float $start, float $end, ?int $order = null, array $holds = []): ServiceSection
    {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => $type,
            'section_order' => $order ?? (int) $start,
            'title' => ucfirst($type->value),
            'start_time' => $start,
            'end_time' => $end,
            'duration' => $end - $start,
            'metadata' => $holds === [] ? [] : ['content_holds' => $holds, 'review_flags' => ['content_defect_hold']],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function hold(string $reason): array
    {
        return [
            'reason' => $reason,
            'evidence' => 'test',
            'found_by' => ContentHoldCheck::LoopScreen->value,
            'start_time' => 100,
            'end_time' => 300,
            'held_at' => '2026-09-24T00:00:00+00:00',
        ];
    }

    /**
     * @param  list<int>  $runIds
     */
    private function snapshot(array $runIds): void
    {
        $this->artisan('historic-import:rerun-snapshot', ['runs' => $runIds, '--output' => $this->path('before.json')])
            ->assertSuccessful();
    }

    private function path(string $name): string
    {
        return $this->directory.'/'.$name;
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        return json_decode((string) file_get_contents(storage_path('app/private/'.$this->path('diff.json'))), true);
    }
}
