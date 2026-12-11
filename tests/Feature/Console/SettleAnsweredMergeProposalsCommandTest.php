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
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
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

    /** @param list<array<string, mixed>> $items */
    private function ingest(ChurchService $service, ChurchServiceSource $source, array $items): void
    {
        app(IngestChurchServiceSourceRevision::class)->execute(
            $service,
            new ChurchServiceSourceRevision(
                source: $source,
                sourceKey: "{$source->value}-{$service->getKey()}",
                inputHash: CanonicalJson::hash($items),
                assertions: app(ChurchServiceAssertionNormalizer::class)->normalize($items, ChurchServiceEvidenceKind::Planned),
                processingFingerprint: ['format' => 'test', 'version' => 1],
            ),
        );
    }

    /** @return array<string, mixed> */
    private function report(): array
    {
        return json_decode((string) Storage::disk('local')->get(self::REPORT), true, flags: JSON_THROW_ON_ERROR);
    }
}
