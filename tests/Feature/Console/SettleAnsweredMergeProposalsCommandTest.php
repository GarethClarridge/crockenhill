<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceItemSource;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Events\ChurchServiceCanonicalListChanged;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceMergeProposal;
use App\Models\Song;
use App\Models\User;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use App\Services\ChurchService\ChurchServiceProposalCensus;
use App\Services\ChurchService\ChurchServiceProposalRuleService;
use App\Support\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A merge proposal staged under an earlier rule keeps its service waiting after the rule that
 * raised it stops holding: 13 local proposals had no live cause once the guard learnt that a
 * planned row the projection merges into the heard row is explained (service review backlog plan,
 * journey 2, 2026-12-10).
 */
class SettleAnsweredMergeProposalsCommandTest extends TestCase
{
    use RefreshDatabase;

    private const string REPORT = 'private/service-review/test-settle-answered-merge-proposals.json';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    #[Test]
    public function a_proposal_nothing_stands_behind_is_settled_and_the_projection_applied(): void
    {
        [$service, $proposal, $legacy] = $this->stagedOnALegacyRowItsEvidenceNowExplains();

        $this->artisan('service:settle-answered-merge-proposals', ['--report' => self::REPORT])->assertSuccessful();

        $this->assertSame('settleable', $this->report()['services'][0]['outcome']);
        $this->assertSame(ChurchServiceProposalStatus::Pending, $proposal->fresh()?->status, 'A dry run changes nothing.');

        Event::fake();
        $this->artisan('service:settle-answered-merge-proposals', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $this->assertSame('settled', $this->report()['services'][0]['outcome']);
        $this->assertSame(ChurchServiceProposalStatus::Stale, $proposal->fresh()?->status);
        $this->assertSame([$legacy->id], $service->items()->pluck('id')->all());
        $this->assertTrue($service->items()->sole()->hasNormalizedEvidence());
        $this->assertFalse($service->fresh()?->needs_review);
        $this->assertNull($service->fresh()?->review_reason);
        Event::assertNotDispatched(ChurchServiceCanonicalListChanged::class);
    }

    #[Test]
    public function a_proposal_whose_reason_still_stands_is_held(): void
    {
        $service = ChurchService::factory()->create();
        ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 1,
            'type' => 'custom',
            'title' => 'Hand-typed notice',
            'source' => ChurchServiceItemSource::Email,
        ]);
        $this->ingest($service, ChurchServiceSource::OpenLp, [['position' => 1, 'type' => 'custom', 'title' => 'Welcome']]);
        $proposal = $service->mergeProposals()->sole();

        $this->artisan('service:settle-answered-merge-proposals', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $result = $this->report()['services'][0];
        $this->assertSame('held', $result['outcome']);
        $this->assertSame(['unnormalized_legacy_items'], $result['standing_reasons']);
        $this->assertSame(ChurchServiceProposalStatus::Pending, $proposal->fresh()?->status);
    }

    #[Test]
    public function a_settlement_that_would_change_what_the_service_shows_is_held_unless_accepted(): void
    {
        [$service, $proposal] = $this->stagedOnALegacyRowItsEvidenceNowExplains();
        ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 2,
            'type' => 'bibles',
            'title' => 'Psalm 101:1-8',
            'source' => ChurchServiceItemSource::OpenLp,
        ]);

        $this->artisan('service:settle-answered-merge-proposals', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $result = $this->report()['services'][0];
        $this->assertSame('held', $result['outcome']);
        $this->assertSame(['Psalm 101:1-8 [openlp]'], $result['removed']);
        $this->assertSame(ChurchServiceProposalStatus::Pending, $proposal->fresh()?->status);

        $this->artisan('service:settle-answered-merge-proposals', [
            '--apply' => true,
            '--accept-changes-for' => (string) $service->id,
            '--report' => self::REPORT,
        ])->assertSuccessful();

        $this->assertSame('settled', $this->report()['services'][0]['outcome']);
        $this->assertSame(1, $service->items()->count());
    }

    /**
     * A legacy OpenLP row staged a proposal before its own evidence was on record; the evidence now
     * explains it, as the July archive's ingest did for most services.
     *
     * @return array{ChurchService, ChurchServiceMergeProposal, ChurchServiceItem}
     */
    private function stagedOnALegacyRowItsEvidenceNowExplains(): array
    {
        $service = ChurchService::factory()->create();
        $legacy = ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 1,
            'type' => 'bibles',
            'title' => 'Psalm 101:1-8',
            'source' => ChurchServiceItemSource::OpenLp,
        ]);
        $this->ingest($service, ChurchServiceSource::OpenLp, [['position' => 1, 'type' => 'bibles', 'title' => 'Psalm 101:1-8']]);
        $this->assertSame([], $service->mergeProposals()->get()->all(), 'The evidence explains the row once it is on record.');

        $legacy->forceFill(['metadata' => []])->saveQuietly();
        $proposal = $service->mergeProposals()->create([
            'trigger_source_record_id' => $service->sourceRecords()->value('id'),
            'base_canonical_revision' => $service->fresh()?->canonical_revision,
            'included_source_hashes' => [],
            'proposed_items' => [],
            'proposed_hash' => str_repeat('a', 64),
            'field_decisions' => [],
            'conflicts' => [['kind' => 'unnormalized_legacy_items']],
            'status' => ChurchServiceProposalStatus::Pending,
        ]);
        $service->forceFill(['needs_review' => true, 'review_reason' => 'projection_requires_review'])->saveQuietly();

        return [$service->fresh() ?? $service, $proposal, $legacy];
    }

    /**
     * The local corpus holds closing-hymn proposals staged under projection policy 8, before the
     * projector checked an email's songs claim by claim. Ingestion no longer stages them, so the
     * settlement command is what clears the ones already waiting, by the same projector rule.
     */
    #[Test]
    public function a_closing_selection_staged_under_the_old_rule_settles_only_where_its_claims_hold(): void
    {
        $opening = ['position' => 1, 'type' => 'song', 'title' => 'Opening', 'song_id' => Song::factory()->create()->id];
        $final = ['position' => 2, 'type' => 'song', 'title' => 'Grace', 'song_id' => Song::factory()->create()->id];
        $communion = ['position' => 3, 'type' => 'song', 'title' => 'Bread', 'song_id' => Song::factory()->create()->id];
        $email = [...$final, 'position' => 1, 'title' => 'Final hymn: Grace'];
        foreach ([
            [[$opening, $final], [$email], 'settled'],
            [[$opening, $final, $communion], [$email, [...$communion, 'position' => 2, 'title' => 'Communion hymn: Bread']], 'settled'],
            [[$opening, $final], [[...$email, 'song_id' => null]], 'settled'],
            [[$opening, $final, $communion], [$email], 'held'],
            [[$opening, $final], [[...$email, 'title' => 'Final hymn for evening service: Grace']], 'held'],
            [[$opening, $final], [[...$email, 'title' => 'Final hymn: Something else', 'song_id' => null]], 'held'],
            [[$opening, $final], [[...$email, 'title' => 'Hymn to follow sermon: Grace']], 'held'],
        ] as $case => [$slides, $message, $expected]) {
            $service = $this->stagedClosingSelection($slides, $message);
            $this->artisan('service:settle-answered-merge-proposals', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();
            $result = collect($this->report()['services'])->firstWhere('church_service_id', $service->id);
            $this->assertSame($expected, $result['outcome'], "case {$case}");
        }
    }

    #[Test]
    public function a_corroborated_closing_selection_still_needs_acceptance_to_change_rows(): void
    {
        $final = ['position' => 2, 'type' => 'song', 'title' => 'Grace', 'song_id' => Song::factory()->create()->id];
        $service = $this->stagedClosingSelection(
            [['position' => 1, 'type' => 'song', 'title' => 'Opening', 'song_id' => Song::factory()->create()->id], $final],
            [[...$final, 'position' => 1, 'title' => 'Final hymn: Grace']],
        );
        $service->items()->where('position', 1)->update(['title' => 'Revised opening']);

        $this->artisan('service:settle-answered-merge-proposals', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $result = $this->report()['services'][0];
        $this->assertSame('held', $result['outcome']);
        $this->assertNotEmpty($result['changes']);
        $this->assertSame(ChurchServiceProposalStatus::Pending, $service->mergeProposals()->sole()->status);
    }

    /**
     * Slides applied, then an email recorded beside them with the proposal policy 8 staged for it.
     *
     * @param  list<array<string, mixed>>  $slides
     * @param  list<array<string, mixed>>  $email
     */
    private function stagedClosingSelection(array $slides, array $email): ChurchService
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->ingest($service, ChurchServiceSource::OpenLp, $slides);
        $this->ingest($service, ChurchServiceSource::Email, $email, project: false);
        ChurchServiceMergeProposal::factory()->create([
            'church_service_id' => $service->id,
            'trigger_source_record_id' => $service->sourceRecords()->where('source', ChurchServiceSource::Email->value)->value('id'),
            'conflicts' => [['kind' => 'corroboration_mismatch']],
        ]);

        return $service;
    }

    /**
     * 2026-12-19: an unchanged archive re-import reopened 47 reviewed email-only services. Their
     * proposals repeat evidence the person already ruled on, so they settle without anyone, and the
     * reviewed rows stay exactly as the person left them.
     */
    #[Test]
    public function a_reviewed_service_reopened_by_an_unchanged_replay_is_settled_without_touching_its_rows(): void
    {
        [$service, $proposal, $rows] = $this->reviewedThenReplayed($this->plan());

        $this->artisan('service:settle-answered-merge-proposals', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $result = $this->report()['services'][0];
        $this->assertSame('settled', $result['outcome']);
        $this->assertSame(ChurchServiceProposalStatus::Stale, $proposal->fresh()?->status);
        $this->assertFalse($service->fresh()?->needs_review);
        $this->assertSame($rows, $service->items()->orderBy('position')->get(['id', 'title'])->toArray());
    }

    #[Test]
    public function a_reviewed_service_reopened_by_a_changed_plan_is_held(): void
    {
        $changed = $this->plan();
        $changed[1]['title'] = 'Psalm 24';
        $changed[1]['scripture_reference'] = 'Psalm 24:1-10';
        [$service, $proposal] = $this->reviewedThenReplayed($changed);

        $this->artisan('service:settle-answered-merge-proposals', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $this->assertSame('held', $this->report()['services'][0]['outcome']);
        $this->assertSame(ChurchServiceProposalStatus::Pending, $proposal->fresh()?->status);
        $this->assertTrue($service->fresh()?->needs_review);
    }

    /**
     * A reviewed email-only plan, then a replay staged as the old repeat check staged it.
     *
     * @param  list<array<string, mixed>>  $replay
     * @return array{ChurchService, ChurchServiceMergeProposal, array<int, array<string, mixed>>}
     */
    private function reviewedThenReplayed(array $replay): array
    {
        $service = ChurchService::factory()->create(['service' => 'morning']);
        $this->ingest($service, ChurchServiceSource::Email, $this->plan());
        $staged = $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->sole();
        app(ChurchServiceProposalRuleService::class)->apply(
            app(ChurchServiceProposalCensus::class)->classKey($staged),
            [$staged->id],
            'accepted',
            'The plan is what happened.',
            User::factory()->admin()->create()->id,
        );
        $this->assertNotNull($service->fresh()?->reviewed_canonical_revision);
        $rows = $service->items()->orderBy('position')->get(['id', 'title'])->toArray();

        $this->ingest($service, ChurchServiceSource::Email, $replay, project: false, batchHash: 'a-later-archive-batch');
        $proposal = ChurchServiceMergeProposal::factory()->create([
            'church_service_id' => $service->id,
            'trigger_source_record_id' => $service->sourceRecords()->where('source', ChurchServiceSource::Email->value)->max('id'),
            'conflicts' => [['kind' => 'reviewed_service']],
        ]);
        $service->forceFill(['needs_review' => true, 'review_reason' => 'projection_requires_review'])->saveQuietly();

        return [$service, $proposal, $rows];
    }

    /** @return list<array<string, mixed>> */
    private function plan(): array
    {
        $hymn = Song::query()->firstWhere('title', 'Be Thou My Vision') ?? Song::factory()->create(['title' => 'Be Thou My Vision']);

        return [
            ['position' => 1, 'type' => 'songs', 'title' => 'Be Thou My Vision', 'song_id' => $hymn->id],
            ['position' => 2, 'type' => 'bibles', 'title' => 'Psalm 23', 'scripture_reference' => 'Psalm 23:1-6'],
            ['position' => 3, 'type' => 'custom', 'title' => 'Prayer'],
        ];
    }

    /** @param list<array<string, mixed>> $items */
    private function ingest(ChurchService $service, ChurchServiceSource $source, array $items, bool $project = true, ?string $batchHash = null): void
    {
        app(IngestChurchServiceSourceRevision::class)->execute(
            $service,
            new ChurchServiceSourceRevision(
                source: $source,
                sourceKey: "{$source->value}-{$service->getKey()}",
                inputHash: CanonicalJson::hash($items),
                assertions: app(ChurchServiceAssertionNormalizer::class)->normalize($items, ChurchServiceEvidenceKind::Planned),
                processingFingerprint: ['format' => $source === ChurchServiceSource::Email ? 'email-plan' : 'test', 'version' => 1],
                batchHash: $batchHash,
            ),
            project: $project,
        );
    }

    /** @return array<string, mixed> */
    private function report(): array
    {
        return json_decode((string) Storage::disk('local')->get(self::REPORT), true, flags: JSON_THROW_ON_ERROR);
    }
}
