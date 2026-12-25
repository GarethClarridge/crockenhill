<?php

declare(strict_types=1);

namespace Tests\Feature\Queries;

use App\Enums\InboundEmailStatus;
use App\Enums\SermonService;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\ChurchServiceMergeProposal;
use App\Models\InboundEmail;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Queries\AdminAttentionCounts;
use App\Queries\ServiceReviewCohortQuery;
use App\Support\ServiceSectionConfidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminAttentionCountsTest extends TestCase
{
    use RefreshDatabase;

    private AdminAttentionCounts $query;

    protected function setUp(): void
    {
        parent::setUp();

        $this->query = app(AdminAttentionCounts::class);
    }

    #[Test]
    public function it_returns_all_zeros_when_nothing_needs_attention(): void
    {
        $counts = $this->query->counts();

        $this->assertSame([
            'pending_emails' => 0,
            'awaiting_segment_runs' => 0,
            'flagged_sections' => 0,
            'pending_publication_approvals' => 0,
            'pending_merges' => 0,
            'services_needing_review' => 0,
        ], $counts);
        $this->assertSame(0, $this->query->total($counts));
    }

    #[Test]
    public function it_counts_pending_and_failed_inbound_emails_only(): void
    {
        InboundEmail::factory()->create(['status' => InboundEmailStatus::Pending->value]);
        InboundEmail::factory()->create(['status' => InboundEmailStatus::Failed->value]);
        InboundEmail::factory()->create(['status' => InboundEmailStatus::Processed->value]);
        InboundEmail::factory()->create(['status' => InboundEmailStatus::Rejected->value]);

        $this->assertSame(2, $this->query->counts()['pending_emails']);
    }

    #[Test]
    public function it_counts_runs_awaiting_manual_sermon_review(): void
    {
        MediaProcessingLog::factory()->livestream()->manualReviewRequired()->create();
        MediaProcessingLog::factory()->livestream()->completed()->create();

        $this->assertSame(1, $this->query->counts()['awaiting_segment_runs']);
    }

    #[Test]
    public function it_counts_only_held_runs_whose_segment_page_offers_a_choice(): void
    {
        MediaProcessingLog::factory()->livestream()->manualReviewRequired('multiple_qualifying_speech_blocks')->create();
        MediaProcessingLog::factory()->livestream()->manualReviewRequired('sermon_composition_review')->create();
        MediaProcessingLog::factory()->livestream()->manualReviewRequired('service_structure_ensemble_review')->create();

        $this->assertSame(1, $this->query->counts()['awaiting_segment_runs']);
    }

    #[Test]
    public function the_review_cohort_lists_the_same_held_runs_the_badge_counts(): void
    {
        $choice = MediaProcessingLog::factory()->livestream()->manualReviewRequired('multiple_qualifying_speech_blocks')->create();
        MediaProcessingLog::factory()->livestream()->manualReviewRequired('sermon_composition_review')->create();
        MediaProcessingLog::factory()->livestream()->manualReviewRequired('service_structure_ensemble_review')->create();

        $cohort = app(ServiceReviewCohortQuery::class)->capture();

        $this->assertSame([$choice->id], array_column($cohort['awaiting_segment_runs'], 'id'));
        $this->assertSame(
            $this->query->counts()['awaiting_segment_runs'],
            ServiceReviewCohortQuery::totals($cohort)['awaiting_segment_runs'],
        );
    }

    #[Test]
    public function an_excluded_run_no_longer_waits_for_sermon_review(): void
    {
        MediaProcessingLog::factory()->livestream()->manualReviewRequired()->create();
        $excluded = MediaProcessingLog::factory()->livestream()->manualReviewRequired()->create();
        $metadata = $excluded->processing_metadata->toArray();
        $metadata['exclusion'] = [
            'reason' => MediaProcessingLog::EXCLUSION_REASON_NO_SERMON_IN_SOURCE,
            'evidence' => ['note' => 'Children\'s programme only.', 'recorded_by' => 'operator'],
            'recorded_at' => now()->toIso8601String(),
        ];
        $excluded->forceFill(['processing_metadata' => $metadata])->save();

        $this->assertSame(1, $this->query->counts()['awaiting_segment_runs']);
        $this->assertFalse($excluded->fresh()->requiresManualSermonReview());
    }

    #[Test]
    public function it_counts_sections_flagged_for_low_confidence_only_not_just_pending_approval(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->completed()->create([
            'extracted_date' => '2026-06-07',
            'extracted_service' => SermonService::Morning->value,
        ]);

        // A review candidate for low confidence alone — a raw pending_approval
        // count would miss this section entirely (contract C1).
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable->value,
            'confidence' => ServiceSectionConfidence::HIGH_THRESHOLD - 0.1,
        ]);

        $this->assertSame(1, $this->query->counts()['flagged_sections']);
    }

    #[Test]
    public function it_reports_publication_approval_separately_from_processing_review(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->completed()->create();
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Prayer,
            'needs_manual_review' => false,
            'confidence' => 0.99,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval,
        ]);

        $counts = $this->query->counts();

        $this->assertSame(0, $counts['flagged_sections']);
        $this->assertSame(1, $counts['pending_publication_approvals']);
    }

    #[Test]
    public function it_counts_pending_merges_and_services_needing_review(): void
    {
        ChurchService::factory()->create([
            'date' => '2026-05-31',
            'service' => SermonService::Morning,
            'needs_review' => true,
        ]);
        $withProposal = ChurchService::factory()->create([
            'date' => '2026-05-31',
            'service' => SermonService::Evening,
            'needs_review' => false,
        ]);
        ChurchServiceMergeProposal::factory()->for($withProposal)->create();

        $counts = $this->query->counts();

        $this->assertSame(1, $counts['pending_merges']);
        $this->assertSame(1, $counts['services_needing_review']);
    }

    /**
     * A historic round imports hundreds of services flagged `needs_review` on purpose (REV-D2),
     * and this count feeds the members-home badge. Counting them would make the badge a constant
     * three-figure number that tells the operator nothing about the week's actual work.
     */
    #[Test]
    public function it_does_not_count_pre_era_historic_services_needing_review(): void
    {
        config(['church.services.public_from' => '2020-01-01']);

        ChurchService::factory()->create([
            'date' => '2026-05-31',
            'service' => SermonService::Morning,
            'needs_review' => true,
        ]);
        ChurchService::factory()->create([
            'date' => '2011-04-17',
            'service' => SermonService::Morning,
            'needs_review' => true,
        ]);

        $this->assertSame(1, $this->query->counts()['services_needing_review']);
    }

    /**
     * The public read paths fail closed on an unset boundary; this one must not. Silently
     * dropping work out of the operator's own queue is the worse failure.
     */
    #[Test]
    public function an_unset_era_boundary_hides_nothing_from_the_operator(): void
    {
        config(['church.services.public_from' => null]);

        ChurchService::factory()->create([
            'date' => '2011-04-17',
            'service' => SermonService::Morning,
            'needs_review' => true,
        ]);

        $this->assertSame(1, $this->query->counts()['services_needing_review']);
    }

    #[Test]
    public function flagged_sections_count_is_zero_when_section_publishing_is_disabled(): void
    {
        config(['media-processing.section_publishing.enabled' => false]);

        $run = MediaProcessingLog::factory()->livestream()->completed()->create();
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'needs_manual_review' => true,
        ]);

        $counts = $this->query->counts();

        $this->assertSame(0, $counts['flagged_sections']);
        $this->assertSame(0, $counts['pending_publication_approvals']);
    }

    #[Test]
    public function all_counts_are_zero_when_service_tracking_is_disabled(): void
    {
        config(['service-tracking.enabled' => false]);

        InboundEmail::factory()->create(['status' => InboundEmailStatus::Pending->value]);
        MediaProcessingLog::factory()->livestream()->manualReviewRequired()->create();
        ChurchService::factory()->create([
            'needs_review' => true,
        ]);

        $counts = $this->query->counts();

        $this->assertSame(0, $this->query->total($counts));
        $this->assertSame(0, $counts['pending_emails']);
        $this->assertSame(0, $counts['awaiting_segment_runs']);
    }

    #[Test]
    public function total_sums_every_count(): void
    {
        InboundEmail::factory()->create(['status' => InboundEmailStatus::Pending->value]);
        // Pinned to the current era: the factory's default date is `faker->date()`, which ranges
        // back to 1970 and so can land behind the era boundary this count is now scoped to.
        ChurchService::factory()->create(['date' => '2026-05-31', 'needs_review' => true]);

        $this->assertSame(2, $this->query->total());
    }

    #[Test]
    public function cached_counts_are_reused_within_the_cache_window(): void
    {
        $this->assertSame(0, $this->query->cached()['pending_emails']);

        InboundEmail::factory()->create(['status' => InboundEmailStatus::Pending->value]);

        $this->assertSame(0, $this->query->cached()['pending_emails']);
        $this->assertSame(1, $this->query->counts()['pending_emails']);
    }
}
