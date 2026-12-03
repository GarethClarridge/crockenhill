<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Actions\WithdrawRetiredRunEvidence;
use App\Enums\ChurchServiceCanonicalFinalization;
use App\Enums\ChurchServiceProposalStatus;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\User;
use App\Services\ChurchService\ChurchServiceEvidenceSet;
use App\Services\ChurchService\OwnRunStructureFinalisation;
use App\Services\ChurchService\SourceAdapters\LivestreamSourceAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * 1130 (2026-12-02): retirement withdrew a run's sermon but left its livestream evidence standing, so
 * the service projected the union of every run it ever had. A later run titled the sermon "But God:
 * Divine Reversals", the retired one "Divine Reversals"; the two never matched, so the service kept two
 * sermons, and register G19 finalised that union on 18 of 19 canary services. Withdrawing a retired
 * run's evidence is a new revision under its own source key, so lineage prunes it on any database.
 */
class WithdrawRetiredRunEvidenceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_retired_runs_evidence_leaves_an_unreviewed_services_projection(): void
    {
        [$service, $retired, $latest] = $this->serviceWithTwoRuns();
        $this->assertSame(
            ['Ephesians chapter 2', 'Divine Reversals', 'But God: Divine Reversals'],
            $this->titles($service),
            'the union of both runs, as the canary held it',
        );

        $this->retire($retired);
        $this->assertSame(1, app(WithdrawRetiredRunEvidence::class)->execute($retired));

        $this->assertSame(['Ephesians chapter 2', 'But God: Divine Reversals'], $this->titles($service));
        $this->assertSame(
            [$latest->processing_id.'|v1'],
            app(ChurchServiceEvidenceSet::class)->records($service->fresh()->sourceRecords)->pluck('source_key')->all(),
            'a withdrawal is no evidence, so the evidence set is what a destination without the retired run holds',
        );
        $this->assertSame(0, app(WithdrawRetiredRunEvidence::class)->execute($retired), 'a second withdrawal is a no-op');
    }

    #[Test]
    public function a_run_that_is_not_retired_keeps_its_evidence(): void
    {
        [, $retired] = $this->serviceWithTwoRuns();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not retired');

        app(WithdrawRetiredRunEvidence::class)->execute($retired);
    }

    #[Test]
    public function on_a_reviewed_service_the_withdrawal_stages_the_latest_runs_own_structure_and_g19_finalises_it(): void
    {
        $operator = User::factory()->create(['is_admin' => true]);
        [$service, $retired, $latest] = $this->serviceWithTwoRuns(reviewedBeforeLatest: true);
        $union = $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->sole();
        $this->assertSame(['Ephesians chapter 2', 'Divine Reversals', 'But God: Divine Reversals'], array_column($union->proposed_items, 'title'));

        $this->assertSame(
            "evidence from run {$retired->processing_id} still stands beside the latest run's: retire it first",
            app(OwnRunStructureFinalisation::class)->plan($service->fresh())['refusal'] ?? null,
        );

        $this->retire($retired);
        app(WithdrawRetiredRunEvidence::class)->execute($retired);

        $proposal = $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->sole();
        $this->assertSame(
            $latest->processing_id.'|v1',
            $proposal->triggerSourceRecord->source_key,
            'a withdrawal adds no evidence, so the proposal is the latest run\'s, as a destination stages it',
        );
        $this->assertSame(['Ephesians chapter 2', 'But God: Divine Reversals'], array_column($proposal->proposed_items, 'title'));

        $finalisation = app(OwnRunStructureFinalisation::class);
        $plan = $finalisation->plan($service->fresh());
        $this->assertNull($plan['refusal']);
        $this->assertSame($proposal->id, $plan['accept']);
        $finalisation->apply($service->fresh(), $plan, $operator->id);

        $this->assertSame(['Ephesians chapter 2', 'But God: Divine Reversals'], $this->titles($service));
    }

    /**
     * @return array{ChurchService, MediaProcessingLog, MediaProcessingLog}
     */
    private function serviceWithTwoRuns(bool $reviewedBeforeLatest = false): array
    {
        $service = ChurchService::factory()->create(['date' => '2005-11-20', 'service' => 'evening']);
        $retired = $this->processingRun($service, '51c2f8d8-a290-44cf-b76c-cf7ed2becd59');
        $latest = $this->processingRun($service, 'eb4f7528-773f-49c9-970d-f00eec05c8ed');

        $this->ingest($service, $retired, [
            ['position' => 1, 'type' => 'custom', 'section_type' => 'sermon', 'title' => 'Divine Reversals', 'assertion_key' => '363199'],
            ['position' => 2, 'type' => 'bibles', 'section_type' => 'bible_reading', 'title' => 'Ephesians chapter 2', 'assertion_key' => '363198'],
        ]);

        if ($reviewedBeforeLatest) {
            $service->refresh()->forceFill([
                'reviewed_canonical_revision' => $service->canonical_revision,
                'canonical_finalization' => ChurchServiceCanonicalFinalization::Manual,
            ])->saveQuietly();
        }

        $this->ingest($service, $latest, [
            ['position' => 1, 'type' => 'bibles', 'section_type' => 'bible_reading', 'title' => 'Ephesians chapter 2', 'assertion_key' => '372707'],
            ['position' => 2, 'type' => 'custom', 'section_type' => 'sermon', 'title' => 'But God: Divine Reversals', 'assertion_key' => '372708'],
        ]);

        return [$service, $retired, $latest];
    }

    private function processingRun(ChurchService $service, string $processingId): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->audio()->completed()->create([
            'processing_id' => $processingId,
            'church_service_id' => $service->id,
        ]);
    }

    /** @param  list<array<string, mixed>>  $items */
    private function ingest(ChurchService $service, MediaProcessingLog $run, array $items): void
    {
        app(IngestChurchServiceSourceRevision::class)->execute(
            $service->fresh(),
            app(LivestreamSourceAdapter::class)->adapt($run, $items, null),
        );
    }

    private function retire(MediaProcessingLog $run): void
    {
        $run->putRetirement(['recorded_by' => 'operator', 'note' => 'test', 'lane' => 'historic']);
        $run->forceFill(['superseded_at' => now()])->save();
    }

    /** @return list<string> */
    private function titles(ChurchService $service): array
    {
        return $service->fresh()->items()->orderBy('position')->pluck('title')->all();
    }
}
