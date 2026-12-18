<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Actions\SaveChurchServiceFromAdmin;
use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceItemSource;
use App\Enums\ChurchServiceSource;
use App\Enums\SermonService;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Models\User;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use App\Services\ChurchService\LivestreamChurchServiceProjectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A livestream run projected onto a service whose plan is recorded evidence.
 *
 * These behaviours were pinned against `ChurchServiceItemSyncService`, which wrote a run's rows
 * a second time after the projector and dropped their evidence. The sync is gone; every row is
 * now written by the projector, so the same behaviours are pinned here end to end (remove the
 * old item sync plan, 2026-12-10). Each test names the sync test it replaces where the
 * behaviour carried over unchanged.
 */
class LivestreamRunAgainstRecordedPlanTest extends TestCase
{
    use RefreshDatabase;

    private const string DATE = '2026-03-22';

    private ChurchService $churchService;

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake();
        $this->churchService = ChurchService::factory()->create([
            'date' => self::DATE,
            'service' => SermonService::Morning->value,
            'source' => 'openlp',
            'needs_review' => false,
        ]);
    }

    /** Replaces `test_detected_run_interleaves_its_own_items_between_order_of_service_anchors`. */
    #[Test]
    public function the_run_places_its_own_items_between_the_planned_ones(): void
    {
        $this->recordPlan([
            ['type' => 'songs', 'title' => 'Opening Song'],
            ['type' => 'bibles', 'title' => 'Joshua 1', 'scripture_reference' => 'Joshua 1'],
            ['type' => 'songs', 'title' => 'Closing Song'],
        ]);

        $this->projectRun([
            ['type' => ServiceSectionType::Welcome, 'title' => 'Welcome'],
            ['type' => ServiceSectionType::Song, 'title' => 'Opening Song'],
            ['type' => ServiceSectionType::Prayer, 'title' => 'Opening Prayer'],
            ['type' => ServiceSectionType::BibleReading, 'title' => 'Joshua 1', 'reference' => 'Joshua 1'],
            ['type' => ServiceSectionType::Sermon, 'title' => 'The faithfulness of God'],
            ['type' => ServiceSectionType::Song, 'title' => 'Closing Song'],
        ]);

        $this->assertSame(
            ['Welcome', 'Opening Song', 'Opening Prayer', 'Joshua 1', 'The faithfulness of God', 'Closing Song'],
            $this->titles(),
        );
        $this->assertEveryRowCarriesEvidence();
    }

    /** Replaces `test_detected_run_does_not_duplicate_an_order_of_service_bible_reading`. */
    #[Test]
    public function a_heard_reading_is_the_planned_reading(): void
    {
        $this->recordPlan([['type' => 'bibles', 'title' => 'Joshua 1', 'scripture_reference' => 'Joshua 1']]);

        $this->projectRun([['type' => ServiceSectionType::BibleReading, 'title' => 'Joshua 1', 'reference' => 'Joshua 1']]);

        $this->assertSame(['Joshua 1'], $this->titles());
        $this->assertSame(ChurchServiceItemSource::OpenLp, $this->item('Joshua 1')->source);
    }

    /** Replaces `test_detected_run_splices_order_of_service_items_it_missed_between_anchors`. */
    #[Test]
    public function a_planned_item_the_run_missed_keeps_its_place(): void
    {
        $this->recordPlan([
            ['type' => 'songs', 'title' => 'Opening Song'],
            ['type' => 'custom', 'title' => 'Notices'],
            ['type' => 'songs', 'title' => 'Closing Song'],
        ], ChurchServiceSource::Email);

        $this->projectRun([
            ['type' => ServiceSectionType::Song, 'title' => 'Opening Song'],
            ['type' => ServiceSectionType::Song, 'title' => 'Closing Song'],
        ]);

        $this->assertSame(['Opening Song', 'Notices', 'Closing Song'], $this->titles());
    }

    /** Replaces `test_a_detected_reading_anchors_to_a_planned_subrange_of_the_same_passage`. */
    #[Test]
    public function a_reading_of_part_of_the_planned_passage_is_the_planned_reading(): void
    {
        $this->recordPlan([['type' => 'bibles', 'title' => 'Joshua 1', 'scripture_reference' => 'Joshua 1']]);

        $this->projectRun([['type' => ServiceSectionType::BibleReading, 'title' => 'Joshua 1:1-9', 'reference' => 'Joshua 1:1-9']]);

        $this->assertSame(['Joshua 1'], $this->titles());
    }

    /** Replaces `test_a_detected_reading_anchors_to_the_plan_by_its_metadata_reference`. */
    #[Test]
    public function a_descriptively_titled_reading_matches_the_plan_by_its_reference(): void
    {
        $this->recordPlan([['type' => 'bibles', 'title' => 'Acts 17:22-31', 'scripture_reference' => 'Acts 17:22-31']]);

        $this->projectRun([['type' => ServiceSectionType::BibleReading, 'title' => 'Paul addresses the Areopagus', 'reference' => 'Acts 17:22-31']]);

        $this->assertSame(['Acts 17:22-31'], $this->titles());
    }

    /** Replaces `test_a_detected_reading_of_a_different_passage_stays_a_separate_item`. */
    #[Test]
    public function a_reading_of_a_different_passage_is_a_second_reading(): void
    {
        $this->recordPlan([['type' => 'bibles', 'title' => 'Acts 17:22-31', 'scripture_reference' => 'Acts 17:22-31']]);

        $this->projectRun([['type' => ServiceSectionType::BibleReading, 'title' => 'Faith credited as righteousness', 'reference' => 'Romans 4:4-5']]);

        $this->assertCount(2, $this->titles());
    }

    /** Replaces `test_a_reading_that_runs_past_the_planned_one_stays_a_separate_item`. */
    #[Test]
    public function a_reading_that_runs_past_the_planned_passage_is_a_second_reading(): void
    {
        $this->recordPlan([['type' => 'bibles', 'title' => 'Luke 18:31-43', 'scripture_reference' => 'Luke 18:31-43']]);

        $this->projectRun([['type' => ServiceSectionType::BibleReading, 'title' => 'Luke 18:40-50', 'reference' => 'Luke 18:40-50']]);

        $this->assertCount(2, $this->titles());
    }

    /**
     * Service 429's shape: the plan split a chapter into readings and the detector heard the
     * chapter whole. The heard reading is one of them, so it joins one planned reading and adds
     * no reading of its own.
     */
    #[Test]
    public function a_heard_chapter_joins_one_of_the_planned_readings_inside_it(): void
    {
        $this->recordPlan([
            ['type' => 'bibles', 'title' => 'Job 3:1-5', 'scripture_reference' => 'Job 3:1-5'],
            ['type' => 'bibles', 'title' => 'Job 3:6-10', 'scripture_reference' => 'Job 3:6-10'],
        ]);

        [$section] = $this->projectRun([['type' => ServiceSectionType::BibleReading, 'title' => 'Job 3', 'reference' => 'Job 3:1-26']]);

        $this->assertSame(['Job 3:1-5', 'Job 3:6-10'], $this->titles());
        $this->assertNotNull($section->fresh()?->church_service_item_id);
    }

    /** Two plans name their passages exactly, so a different reference is a different reading. */
    #[Test]
    public function two_plans_naming_different_extents_keep_two_readings(): void
    {
        $this->recordPlan([['type' => 'bibles', 'title' => 'Job 1:1-22', 'scripture_reference' => 'Job 1:1-22']]);
        $this->recordPlan([['type' => 'bibles', 'title' => 'Job 1:1-12', 'scripture_reference' => 'Job 1:1-12']], ChurchServiceSource::Email);

        $this->assertCount(2, $this->titles());
    }

    /** Replaces `test_a_reading_anchors_through_the_verbose_reference_openlp_records`. */
    #[Test]
    public function a_reading_matches_through_the_verbose_header_openlp_records(): void
    {
        $this->recordPlan([[
            'type' => 'bibles',
            'title' => 'Luke 15:1-32',
            'scripture_reference' => 'Luke 15:1-32',
            'source_title' => 'Luke 15:1-32 New International Version (Anglicised), Copyright line',
        ]]);

        $this->projectRun([['type' => ServiceSectionType::BibleReading, 'title' => 'Luke 15:1-10', 'reference' => 'Luke 15:1-10']]);

        $this->assertSame(['Luke 15:1-32'], $this->titles());
    }

    /** Replaces `test_an_exact_reference_claims_its_own_row_before_a_broader_one`. */
    #[Test]
    public function an_exact_reference_claims_its_own_planned_reading_before_a_broader_one(): void
    {
        $this->recordPlan([
            ['type' => 'bibles', 'title' => 'Joshua 1', 'scripture_reference' => 'Joshua 1'],
            ['type' => 'bibles', 'title' => 'Joshua 1:1-9', 'scripture_reference' => 'Joshua 1:1-9'],
        ]);

        [$section] = $this->projectRun([['type' => ServiceSectionType::BibleReading, 'title' => 'Joshua 1:1-9', 'reference' => 'Joshua 1:1-9']]);

        $this->assertSame($this->item('Joshua 1:1-9')->id, $section->fresh()?->church_service_item_id);
        $this->assertNull($this->item('Joshua 1')->livestream_service_section_id);
    }

    /** Replaces `test_detected_run_anchors_on_song_id_when_titles_disagree`. */
    #[Test]
    public function a_shared_catalogue_song_matches_whatever_the_titles_say(): void
    {
        $song = Song::factory()->create(['title' => 'Great Is Thy Faithfulness']);
        $this->recordPlan([['type' => 'songs', 'title' => 'Great Is Thy Faithfulness, O God My Father', 'song_id' => $song->id]]);

        $this->projectRun([['type' => ServiceSectionType::Song, 'title' => 'Great is thy faithfulness', 'song_id' => $song->id]]);

        $this->assertSame(['Great Is Thy Faithfulness, O God My Father'], $this->titles());
    }

    /**
     * Replaces the sync's `normaliseString()`. OpenLP catalogue titles carry double spaces, and
     * song matching copies them onto the section ("May The Mind Of Christ  My Saviour", services
     * 1053, 1097 and 1124 in the remove-the-old-item-sync rehearsal, 2026-12-10).
     */
    #[Test]
    public function an_unplanned_heard_title_shows_with_its_spaces_collapsed(): void
    {
        $song = Song::factory()->create(['title' => 'May The Mind Of Christ  My Saviour #810']);

        $this->projectRun([['type' => ServiceSectionType::Song, 'title' => ' May The Mind Of Christ  My Saviour ', 'song_id' => $song->id]]);

        $this->assertSame(['May The Mind Of Christ My Saviour'], $this->titles());
    }

    /**
     * Replaces `test_missed_and_unexpected_song_together_report_a_conflict`, and deliberately
     * contradicts it: the sync flagged the service for review (`song_substitution_suspected`).
     * The projector keeps what each source says — the planned song, unheard, and the heard song,
     * unplanned — and asks nothing. Both rows show their own evidence on the service page.
     */
    #[Test]
    public function a_planned_song_unheard_beside_an_unplanned_song_heard_keeps_both_without_a_question(): void
    {
        $this->recordPlan([['type' => 'songs', 'title' => 'Planned Song']]);

        $this->projectRun([['type' => ServiceSectionType::Song, 'title' => 'A Completely Different Song']]);

        $this->assertEqualsCanonicalizing(['Planned Song', 'A Completely Different Song'], $this->titles());
        $this->assertFalse((bool) $this->churchService->fresh()?->needs_review);
        $this->assertSame(0, $this->churchService->mergeProposals()->count());
    }

    /**
     * Replaces `test_detected_order_contradicting_the_plan_reports_a_conflict`. The run heard
     * the planned songs the other way round. The recording's order is what happened, so it
     * stands, without the sync's `detected_order_contradicts_plan` review flag.
     */
    #[Test]
    public function the_recording_order_stands_when_it_contradicts_the_plan(): void
    {
        $this->recordPlan([
            ['type' => 'songs', 'title' => 'Song A'],
            ['type' => 'songs', 'title' => 'Song B'],
        ]);

        $this->projectRun([
            ['type' => ServiceSectionType::Song, 'title' => 'Song B'],
            ['type' => ServiceSectionType::Song, 'title' => 'Song A'],
        ]);

        $this->assertSame(['Song B', 'Song A'], $this->titles());
    }

    /**
     * Replaces `reprojection_replaces_stale_section_pointers_on_preserved_planned_items`. Section
     * ids are reused by re-detection: the same section row first heard one planned song, then
     * another. Only the row it now matches may point at it.
     */
    #[Test]
    public function a_reused_section_moves_to_the_planned_item_it_now_matches(): void
    {
        $song = Song::factory()->create(['title' => 'O holy night']);
        $this->recordPlan([
            ['type' => 'songs', 'title' => 'O holy night', 'song_id' => $song->id],
            ['type' => 'songs', 'title' => "Of The Father's Heart Begotten"],
        ]);

        $log = $this->createLog();
        [$section] = $this->createSections($log, [['type' => ServiceSectionType::Song, 'title' => "Of The Father's Heart Begotten"]]);
        app(LivestreamChurchServiceProjectionService::class)->project($log);
        $this->assertSame($this->item("Of The Father's Heart Begotten")->id, $section->fresh()?->church_service_item_id);

        $this->confirmSong($section->fresh() ?? $section, 'O holy night', $song);
        app(LivestreamChurchServiceProjectionService::class)->project($log->fresh() ?? $log);

        $this->assertSame($this->item('O holy night')->id, $section->fresh()?->church_service_item_id);
        $this->assertNull($this->item("Of The Father's Heart Begotten")->livestream_service_section_id);
        $this->assertSame(1, $this->churchService->items()->where('livestream_service_section_id', $section->id)->count());
    }

    /**
     * Replaces `a_livestream_projection_does_not_restore_an_item_a_planned_source_vouched_for`
     * (service 785): a person's save replaced the plan's "Notices", and a run that heard notices
     * must not bring the planned one back beside it.
     */
    #[Test]
    public function a_run_does_not_restore_a_planned_item_a_person_replaced(): void
    {
        $admin = User::factory()->admin()->create();
        $this->recordPlan([['type' => 'images', 'title' => 'Notices', 'section_type' => 'notices']]);

        app(SaveChurchServiceFromAdmin::class)->execute(
            validated: ['date' => self::DATE, 'service' => SermonService::Morning->value],
            syncPayload: [[
                'position' => 1, 'type' => 'custom', 'section_type' => 'notices', 'title' => 'Notices and welcome',
                'source_title' => null, 'openlp_search_title' => null, 'song_id' => null, 'metadata' => null,
            ]],
            churchService: $this->churchService->fresh(),
            userId: $admin->id,
        );

        $this->projectRun([['type' => ServiceSectionType::Notices, 'title' => 'Notices']]);

        $this->assertSame(['Notices and welcome'], $this->titles());
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function recordPlan(array $items, ChurchServiceSource $source = ChurchServiceSource::OpenLp): void
    {
        $items = array_map(fn (array $item, int $index): array => ['position' => $index + 1, ...$item], $items, array_keys($items));
        $assertions = app(ChurchServiceAssertionNormalizer::class)->normalize($items, ChurchServiceEvidenceKind::Planned);

        app(IngestChurchServiceSourceRevision::class)->execute($this->churchService, new ChurchServiceSourceRevision(
            source: $source,
            sourceKey: 'plan.osz',
            inputHash: hash('sha256', json_encode($assertions, JSON_THROW_ON_ERROR)),
            assertions: $assertions,
            processingFingerprint: ['format' => 'test-plan', 'version' => 1],
        ));
    }

    /**
     * @param  list<array{type: ServiceSectionType, title: string, reference?: string, song_id?: int}>  $sections
     * @return list<ServiceSection>
     */
    private function projectRun(array $sections): array
    {
        $log = $this->createLog();
        $created = $this->createSections($log, $sections);
        $result = app(LivestreamChurchServiceProjectionService::class)->project($log);

        $this->assertSame($this->churchService->id, $result['church_service_id']);

        return $created;
    }

    private function createLog(): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => self::DATE,
            'extracted_service' => SermonService::Morning->value,
        ]);
    }

    /**
     * @param  list<array{type: ServiceSectionType, title: string, reference?: string, song_id?: int}>  $sections
     * @return list<ServiceSection>
     */
    private function createSections(MediaProcessingLog $log, array $sections): array
    {
        $created = [];

        foreach ($sections as $index => $data) {
            $section = ServiceSection::factory()->create([
                'media_processing_log_id' => $log->id,
                'church_service_item_id' => null,
                'section_type' => $data['type'],
                'section_order' => $index + 1,
                'title' => $data['title'],
                'confidence' => 0.9,
                'needs_manual_review' => false,
                'metadata' => isset($data['reference'])
                    ? ['confidence_level' => 'high', 'reading_reference' => $data['reference']]
                    : null,
            ]);

            if (isset($data['song_id'])) {
                $song = Song::query()->findOrFail($data['song_id']);
                $this->confirmSong($section, $data['title'], $song);
            }

            $created[] = $section;
        }

        return $created;
    }

    private function confirmSong(ServiceSection $section, string $title, Song $song): void
    {
        $section->forceFill([
            'title' => $title,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed,
            'metadata' => [
                ...$section->metadata?->toArray() ?? [],
                'transcript_song_match' => [
                    'song_id' => $song->id,
                    'title' => $song->title,
                    'confidence' => 0.95,
                    'match_source' => 'title_hint_canonical',
                ],
            ],
        ])->save();
    }

    /** @return list<string> */
    private function titles(): array
    {
        return $this->churchService->items()->orderBy('position')->pluck('title')->all();
    }

    private function item(string $title): ChurchServiceItem
    {
        return $this->churchService->items()->where('title', $title)->sole();
    }

    private function assertEveryRowCarriesEvidence(): void
    {
        foreach ($this->churchService->items()->get() as $item) {
            $this->assertTrue($item->hasNormalizedEvidence(), "Row '{$item->title}' was written without evidence.");
        }
    }
}
