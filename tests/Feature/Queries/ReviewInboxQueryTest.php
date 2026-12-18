<?php

declare(strict_types=1);

namespace Tests\Feature\Queries;

use App\Enums\InboundEmailStatus;
use App\Enums\SermonService;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\InboundEmail;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Queries\ReviewInboxQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\WithInboundEmailTestHelpers;

class ReviewInboxQueryTest extends TestCase
{
    use RefreshDatabase;
    use WithInboundEmailTestHelpers;

    private ReviewInboxQuery $query;

    protected function setUp(): void
    {
        parent::setUp();
        $this->query = app(ReviewInboxQuery::class);
    }

    #[Test]
    public function it_groups_disparate_items_by_resolved_service_slot(): void
    {
        $date = '2026-06-07';
        $serviceValue = 'morning';

        // 1. Inbound Email
        InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Pending->value,
            'processing_metadata' => $this->processingMetadata($date, $serviceValue, []),
        ]);

        // 2. Flagged Section
        $run = MediaProcessingLog::factory()->livestream()->completed()->create([
            'extracted_date' => $date,
            'extracted_service' => $serviceValue,
        ]);
        // Null the item relation so the run identity (extracted_date/service)
        // resolves the group. Left unset, the factory attaches a random
        // ChurchServiceItem -> ChurchService, which resolveGroupContext() prefers,
        // scattering this section into an unrelated, faker-dependent group.
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval->value,
            'needs_manual_review' => true,
        ]);

        // 3. Awaiting Manual Review Segment
        MediaProcessingLog::factory()->livestream()->manualReviewRequired()->create([
            'extracted_date' => $date,
            'extracted_service' => $serviceValue,
        ]);

        // 4. Church Service with pending merge AND flagged for review
        ChurchService::factory()->create([
            'date' => $date,
            'service' => SermonService::Morning,
            'pending_structure_merge_source' => 'openlp',
            'needs_review' => true,
        ]);

        $result = $this->query->build();

        $this->assertCount(1, $result['groups']);
        $group = $result['groups'][0];
        $this->assertSame($date, $group['date']);
        $this->assertSame($serviceValue, $group['service_value']);

        $kinds = collect($group['items'])->pluck('kind')->toArray();
        $this->assertContains('email', $kinds);
        $this->assertContains('section_review', $kinds);
        $this->assertContains('segment', $kinds);
        $this->assertContains('merge', $kinds);
        $this->assertContains('service_flag', $kinds);
    }

    #[Test]
    public function it_pins_unattributed_items_to_the_top(): void
    {
        // Unattributed item (failed parse)
        InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Failed->value,
            'processing_metadata' => null,
        ]);

        // Attributed item (far in the future)
        InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Pending->value,
            'processing_metadata' => $this->processingMetadata('2099-01-01', 'morning', []),
        ]);

        $result = $this->query->build();

        $this->assertCount(2, $result['groups']);
        $this->assertSame('unattributed', $result['groups'][0]['key']);
        $this->assertSame('2099-01-01|morning', $result['groups'][1]['key']);
    }

    #[Test]
    public function it_sorts_groups_chronologically_descending(): void
    {
        InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Pending->value,
            'processing_metadata' => $this->processingMetadata('2026-06-01', 'morning', []),
        ]);

        InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Pending->value,
            'processing_metadata' => $this->processingMetadata('2026-06-07', 'morning', []),
        ]);

        $result = $this->query->build();

        $this->assertCount(2, $result['groups']);
        $this->assertSame('2026-06-07', $result['groups'][0]['date']);
        $this->assertSame('2026-06-01', $result['groups'][1]['date']);
    }

    #[Test]
    public function it_sorts_services_within_the_same_date(): void
    {
        InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Pending->value,
            'processing_metadata' => $this->processingMetadata('2026-06-07', 'evening', []),
        ]);

        InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Pending->value,
            'processing_metadata' => $this->processingMetadata('2026-06-07', 'morning', []),
        ]);

        $result = $this->query->build();

        $this->assertCount(2, $result['groups']);
        $this->assertSame('morning', $result['groups'][0]['service_value']);
        $this->assertSame('evening', $result['groups'][1]['service_value']);
    }

    #[Test]
    public function it_caps_each_source_independently(): void
    {
        // 51 emails
        InboundEmail::factory()->count(ReviewInboxQuery::SOURCE_CAP + 1)->create([
            'status' => InboundEmailStatus::Pending->value,
            'processing_metadata' => null, // Unattributed
        ]);

        // 1 flagged service
        ChurchService::factory()->create([
            'date' => '2026-06-07',
            'service' => SermonService::Morning,
            'needs_review' => true,
        ]);

        $result = $this->query->build();

        $this->assertSame(ReviewInboxQuery::SOURCE_CAP, $result['counts']['emails']);
        $this->assertSame(1, $result['counts']['services']);

        // Check the actual items in the unattributed group
        $unattributedGroup = collect($result['groups'])->firstWhere('key', 'unattributed');
        $this->assertCount(ReviewInboxQuery::SOURCE_CAP, $unattributedGroup['items']);
    }

    /**
     * §9: "Evidence-tier imports (IC1) enter the census, not the weekly attention inbox." The
     * descending date order alone would not hold once the current-era back-fill (IC4) starts
     * flagging services inside the recent window, so the boundary is explicit.
     */
    #[Test]
    public function it_excludes_pre_era_historic_services_from_the_weekly_inbox(): void
    {
        config(['church.services.public_from' => '2020-01-01']);

        ChurchService::factory()->create([
            'date' => '2026-06-07',
            'service' => SermonService::Morning,
            'needs_review' => true,
        ]);
        ChurchService::factory()->create([
            'date' => '2011-04-17',
            'service' => SermonService::Morning,
            'needs_review' => true,
        ]);

        $result = $this->query->build();

        $this->assertSame(1, $result['counts']['services']);
        $this->assertNull(collect($result['groups'])->firstWhere('date', '2011-04-17'));
    }

    /**
     * A run held for sermon composition, an ensemble disagreement or a content hold has no segment
     * to choose: its questions are asked on the service page, so a "segment" item would send the
     * reviewer to a page with no button. Fifty such holds once filled the capped source and hid the
     * one run with a real choice.
     */
    #[Test]
    public function it_lists_only_held_runs_whose_segment_page_offers_a_choice(): void
    {
        MediaProcessingLog::factory()->livestream()->manualReviewRequired('sermon_composition_review')
            ->count(ReviewInboxQuery::SOURCE_CAP)
            ->create(['extracted_date' => '2025-01-05', 'extracted_service' => 'morning', 'updated_at' => now()]);
        MediaProcessingLog::factory()->livestream()->manualReviewRequired('service_structure_ensemble_review')
            ->create(['extracted_date' => '2025-01-12', 'extracted_service' => 'morning', 'updated_at' => now()]);

        $choice = MediaProcessingLog::factory()->livestream()->manualReviewRequired('multiple_qualifying_speech_blocks')
            ->create(['extracted_date' => '2024-03-03', 'extracted_service' => 'evening', 'updated_at' => now()->subYear()]);

        $withSegments = MediaProcessingLog::factory()->livestream()->manualReviewRequired('llm_structure_validation_failed')
            ->create(['extracted_date' => '2024-03-10', 'extracted_service' => 'evening', 'updated_at' => now()->subYear()]);
        $metadata = $withSegments->processing_metadata->toArray();
        $metadata['manual_review']['speech_segments'] = [['start' => 0.0, 'end' => 1800.0]];
        $withSegments->forceFill(['processing_metadata' => $metadata])->save();

        $result = $this->query->build();

        $runIds = collect($result['groups'])
            ->flatMap(fn (array $group): array => $group['items'])
            ->where('kind', 'segment')
            ->map(fn (array $item): int => $item['run']->id)
            ->sort()
            ->values()
            ->all();

        $this->assertSame([$choice->id, $withSegments->id], $runIds);
        $this->assertSame(2, $result['counts']['segments']);
    }

    #[Test]
    public function it_reports_accurate_summary_counts(): void
    {
        InboundEmail::factory()->create(['status' => InboundEmailStatus::Pending->value]);
        // Pinned to the current era: the factory's default date is `faker->date()`, which ranges
        // back to 1970 and so can land behind the era boundary the inbox is now scoped to.
        ChurchService::factory()->create(['date' => '2026-06-07', 'needs_review' => true]);

        $run = MediaProcessingLog::factory()->livestream()->manualReviewRequired()->create();

        $run2 = MediaProcessingLog::factory()->livestream()->completed()->create(['sermon_id' => null]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run2->id,
            'needs_manual_review' => true,
        ]);

        $result = $this->query->build();

        $this->assertSame(1, $result['counts']['emails']);
        $this->assertSame(1, $result['counts']['services']);
        $this->assertSame(1, $result['counts']['segments']);
        $this->assertSame(1, $result['counts']['sections']);
        $this->assertSame(4, $result['counts']['all']);
    }

    #[Test]
    public function it_labels_publication_only_sections_separately_from_processing_reviews(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->completed()->create();
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'confidence' => 0.99,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval,
        ]);

        $item = collect($this->query->build()['groups'])
            ->pluck('items')->flatten(1)->first();

        $this->assertSame('publication_approval', $item['kind']);
    }

    #[Test]
    public function it_excludes_low_confidence_filler_but_keeps_low_confidence_publishable_sections(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->completed()->create();

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Other,
            'confidence' => 0.5,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
            'metadata' => ['review_flags' => ['structure_low_confidence']],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Song,
            'confidence' => 0.5,
            'needs_manual_review' => true,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
            'metadata' => ['review_flags' => ['structure_low_confidence']],
        ]);

        $result = $this->query->build();

        $this->assertSame(1, $result['counts']['sections']);
    }
}
