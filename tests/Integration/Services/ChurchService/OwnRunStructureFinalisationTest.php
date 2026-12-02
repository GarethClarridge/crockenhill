<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceMergeProposal;
use App\Models\ChurchServiceProposalDecisionRule;
use App\Models\ChurchServiceSourceRecord;
use App\Models\MediaProcessingLog;
use App\Models\User;
use App\Services\ChurchService\ChurchServiceProjector;
use App\Services\ChurchService\OwnRunStructureFinalisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Register G19 (12-02): a service whose only machine evidence is our own processing runs is finalised to
 * its latest completed run's structure by a recorded rule, so the export finds it finally reviewed.
 */
class OwnRunStructureFinalisationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_latest_runs_proposal_is_accepted_an_older_runs_retired_as_stale_and_the_service_finalised(): void
    {
        $operator = User::factory()->create(['is_admin' => true]);
        $service = $this->service();
        $older = $this->processingRun($service, 'older-run', superseded: true);
        $latest = $this->processingRun($service, 'latest-run');
        $olderProposal = $this->proposal($service, $this->livestreamRecord($service, $older), 'Old title');
        $latestProposal = $this->proposal($service, $this->livestreamRecord($service, $latest), 'Latest title');

        $finalisation = app(OwnRunStructureFinalisation::class);
        $plan = $finalisation->plan($service);

        $this->assertNull($plan['refusal']);
        $this->assertSame($latestProposal->id, $plan['accept']);
        $this->assertSame([$olderProposal->id], $plan['stale']);
        $this->assertSame('latest-run', $plan['processing_id']);

        $finalisation->apply($service, $plan, $operator->id);

        $service->refresh();
        $this->assertSame(ChurchServiceProposalStatus::Accepted, $latestProposal->fresh()->status);
        $this->assertSame(ChurchServiceProposalStatus::Stale, $olderProposal->fresh()->status);
        // One review and one manual revision: a rejection reviewed in the same second tied with the
        // acceptance on `captured_at`, and the projector then chose between them by a random key.
        $this->assertSame(1, $service->reviewSessions()->count());
        $this->assertSame(1, $service->sourceRecords()->where('source', ChurchServiceSource::Manual)->count());
        $this->assertNotNull($service->reviewed_canonical_revision);
        $this->assertFalse($service->needs_review);
        $this->assertSame(hash('sha256', 'pre-review'), $service->reviewSessions()->whereNotNull('completed_at')->sole()->base_canonical_hash);
        $this->assertSame(['Latest title'], $service->items()->orderBy('position')->pluck('title')->all());
        $this->assertStringContainsString('G19', (string) ChurchServiceProposalDecisionRule::query()->whereKey($latestProposal->fresh()->decision_rule_id)->value('rationale'));
    }

    #[Test]
    public function a_service_with_an_email_source_is_left_for_review(): void
    {
        $service = $this->service();
        $run = $this->processingRun($service, 'latest-run');
        $proposal = $this->proposal($service, $this->livestreamRecord($service, $run), 'Latest title');
        ChurchServiceSourceRecord::factory()->create(['church_service_id' => $service->id, 'source' => ChurchServiceSource::Email]);

        $plan = app(OwnRunStructureFinalisation::class)->plan($service);

        $this->assertSame('a source other than our own runs: email', $plan['refusal']);
        $this->assertSame(ChurchServiceProposalStatus::Pending, $proposal->fresh()->status);
    }

    #[Test]
    public function a_service_whose_pending_proposal_is_not_the_latest_runs_is_left_for_review(): void
    {
        $service = $this->service();
        $older = $this->processingRun($service, 'older-run', superseded: true);
        $latest = $this->processingRun($service, 'latest-run');
        $this->livestreamRecord($service, $latest);
        $this->proposal($service, $this->livestreamRecord($service, $older), 'Old title');

        $plan = app(OwnRunStructureFinalisation::class)->plan($service);

        $this->assertSame('no pending proposal from the latest run latest-run', $plan['refusal']);
    }

    #[Test]
    public function a_head_record_superseded_by_a_later_revision_of_the_same_run_is_not_the_head(): void
    {
        $service = $this->service();
        $run = $this->processingRun($service, 'latest-run');
        $first = $this->livestreamRecord($service, $run);
        $stale = $this->proposal($service, $first, 'First revision');
        $head = $this->livestreamRecord($service, $run, supersedes: $first);
        $current = $this->proposal($service, $head, 'Second revision');

        $plan = app(OwnRunStructureFinalisation::class)->plan($service);

        $this->assertSame($current->id, $plan['accept']);
        $this->assertSame([$stale->id], $plan['stale']);
    }

    #[Test]
    public function a_service_with_nothing_pending_is_reported_and_not_touched(): void
    {
        $service = $this->service();
        $this->livestreamRecord($service, $this->processingRun($service, 'latest-run'));

        $this->assertSame('nothing pending', app(OwnRunStructureFinalisation::class)->plan($service)['refusal']);
    }

    #[Test]
    public function the_command_is_a_dry_run_until_applied_and_names_its_operator(): void
    {
        $operator = User::factory()->create(['is_admin' => true]);
        $service = $this->service();
        $proposal = $this->proposal($service, $this->livestreamRecord($service, $this->processingRun($service, 'latest-run')), 'Latest title');

        $this->artisan('services:finalise-own-run-structure', ['--service-ids' => (string) $service->id])
            ->expectsOutputToContain('accept')
            ->assertSuccessful();
        $this->assertSame(ChurchServiceProposalStatus::Pending, $proposal->fresh()->status);

        $this->artisan('services:finalise-own-run-structure', ['--service-ids' => (string) $service->id, '--apply' => true])
            ->assertFailed();
        $this->assertSame(ChurchServiceProposalStatus::Pending, $proposal->fresh()->status);

        $this->artisan('services:finalise-own-run-structure', ['--service-ids' => (string) $service->id, '--apply' => true, '--operator' => (string) $operator->id])
            ->assertSuccessful();
        $this->assertSame(ChurchServiceProposalStatus::Accepted, $proposal->fresh()->status);
    }

    private function service(): ChurchService
    {
        return ChurchService::factory()->create([
            'date' => '2005-11-20',
            'service' => 'evening',
            'needs_review' => true,
            'review_reason' => 'projection_requires_review',
            'projection_policy_version' => ChurchServiceProjector::PROJECTION_POLICY_VERSION,
            'canonical_revision' => 1,
            'canonical_hash' => hash('sha256', 'pre-review'),
        ]);
    }

    private function processingRun(ChurchService $service, string $processingId, bool $superseded = false): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->audio()->completed()->create([
            'processing_id' => $processingId,
            'church_service_id' => $service->id,
            'superseded_at' => $superseded ? now() : null,
        ]);
    }

    private function livestreamRecord(ChurchService $service, MediaProcessingLog $run, ?ChurchServiceSourceRecord $supersedes = null): ChurchServiceSourceRecord
    {
        return ChurchServiceSourceRecord::factory()->create([
            'church_service_id' => $service->id,
            'source' => ChurchServiceSource::Livestream,
            'source_key' => $run->processing_id.'|v1',
            'supersedes_id' => $supersedes?->id,
        ]);
    }

    private function proposal(ChurchService $service, ChurchServiceSourceRecord $trigger, string $title): ChurchServiceMergeProposal
    {
        return ChurchServiceMergeProposal::factory()->create([
            'church_service_id' => $service->id,
            'trigger_source_record_id' => $trigger->id,
            'field_decisions' => [['match_tier' => 1]],
            'conflicts' => [['kind' => 'unnormalized_legacy_items', 'canonical_identity' => 'custom:'.mb_strtolower($title)]],
            'proposed_items' => [[
                'canonical_identity' => 'custom:'.mb_strtolower($title),
                'position' => 1,
                'type' => 'custom',
                'title' => $title,
                'source' => 'livestream',
                'section_type' => 'short_talk',
                'occurrence_state' => 'observed_only',
            ]],
        ]);
    }
}
