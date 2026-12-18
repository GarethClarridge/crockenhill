<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceCanonicalFinalization;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceItemSource;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\ServiceSection;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use App\Support\CanonicalJson;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * R8 WP2/WP3: no source ingress may finish without either applying a projection or
 * staging a reviewable proposal. A revision that does neither is evidence nobody will
 * ever see.
 */
class IngestChurchServiceSourceRevisionStagingTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function a_new_source_explaining_legacy_rows_cannot_silently_expand_a_pending_order(): void
    {
        $service = ChurchService::factory()->create();
        ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 1,
            'type' => 'custom',
            'title' => 'Welcome',
            'source' => ChurchServiceItemSource::Email,
        ]);
        $this->ingest($service, ChurchServiceSource::OpenLp, [$this->item(1, 'images', 'Slide.jpg')]);
        $original = $service->mergeProposals()->sole();

        $this->ingest($service, ChurchServiceSource::Email, [$this->item(1, 'custom', 'Welcome')]);

        $this->assertSame(['Welcome'], $service->items()->pluck('title')->all());
        $this->assertSame(ChurchServiceProposalStatus::Stale, $original->refresh()->status);
        $pending = $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->sole();
        $this->assertContains('pending_order_changes', array_column($pending->conflicts, 'kind'));
        $this->assertCount(2, $pending->proposed_items);
    }

    #[Test]
    public function unchanged_pending_rows_can_still_gain_their_missing_evidence(): void
    {
        $service = ChurchService::factory()->create();
        $row = ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 1,
            'type' => 'bibles',
            'title' => 'Joshua 1:1-9',
            'source' => ChurchServiceItemSource::Email,
        ]);
        $reading = [$this->item(1, 'bibles', 'Joshua 1:1-9')];
        $this->ingest($service, ChurchServiceSource::OpenLp, $reading);
        $original = $service->mergeProposals()->sole();

        $this->ingest($service, ChurchServiceSource::Email, $reading);

        $this->assertSame(ChurchServiceProposalStatus::Stale, $original->refresh()->status);
        $this->assertTrue($row->refresh()->hasNormalizedEvidence());
        $this->assertSame(1, $service->mergeProposals()->count());
    }

    #[Test]
    public function an_email_reading_matches_the_same_passage_under_a_different_title(): void
    {
        $service = ChurchService::factory()->create();
        $this->ingest($service, ChurchServiceSource::OpenLp, [
            ['position' => 5, 'type' => 'bibles', 'title' => 'Joshua 1:1-9', 'source_title' => 'Joshua 1:1-9 New International Version', 'scripture_reference' => 'Joshua 1:1-9'],
        ]);
        $this->ingest($service, ChurchServiceSource::Email, [
            [
                'type' => 'bibles',
                'section_type' => 'bible_reading',
                'title' => 'Joshua 1:1-9',
                'source_title' => 'Bible Reading: Joshua 1:1-9',
                'metadata' => ['reading_reference' => 'Joshua 1:1-9'],
            ],
        ]);

        $this->assertSame(['email', 'openlp'], $service->items()->sole()->metadata['source_assertion_sources']);
    }

    #[Test]
    public function an_email_reprojection_does_not_restore_a_deleted_section_link(): void
    {
        $service = ChurchService::factory()->create();
        $welcome = $this->livestreamRow($service, 'run-a');
        $sectionId = $welcome->livestream_service_section_id;
        $this->ingest($service, ChurchServiceSource::OpenLp, [$this->item(1, 'custom', 'Welcome')]);
        ServiceSection::query()->findOrFail($sectionId)->delete();
        $this->assertNull($welcome->refresh()->livestream_service_section_id);

        $email = [$this->item(1, 'custom', 'Welcome'), $this->item(2, 'images', 'Notices')];
        $this->ingest($service, ChurchServiceSource::Email, $email);
        $this->ingest($service, ChurchServiceSource::Email, $email);

        $this->assertSame(['Welcome', 'Notices'], $service->items()->orderBy('position')->pluck('title')->all());
        $this->assertNull($welcome->refresh()->livestream_service_section_id);
        $this->assertNull($welcome->metadata['livestream_service_section_id'] ?? null);
        $record = $service->sourceRecords()->where('source', ChurchServiceSource::Livestream)->sole();
        $this->assertSame($sectionId, $record->assertions()->sole()->metadata['livestream_service_section_id']);
    }

    #[Test]
    public function legacy_items_with_no_normalized_evidence_stage_a_proposal_instead_of_vanishing(): void
    {
        $service = ChurchService::factory()->create();
        ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 1,
            'type' => 'custom',
            'title' => 'Legacy hand-edited item',
            'source' => ChurchServiceItemSource::Email,
        ]);

        $this->ingest($service, ChurchServiceSource::Email, [
            $this->item(1, 'custom', 'Email item'),
        ]);

        $service->refresh();
        $proposal = $service->mergeProposals()->firstOrFail();

        $this->assertSame(ChurchServiceProposalStatus::Pending, $proposal->status);
        $this->assertTrue($service->needs_review);
        $this->assertSame('projection_requires_review', $service->review_reason);
        $this->assertContains(
            'unnormalized_legacy_items',
            array_column($proposal->conflicts, 'kind'),
        );
        $this->assertSame(
            ['Legacy hand-edited item'],
            $service->items()->pluck('title')->all(),
            'The legacy item must survive until a reviewer decides its fate.',
        );
        $this->assertNull($service->canonical_hash);
    }

    /**
     * The July 2026 OpenLP import wrote rows before evidence was recorded. Once that archive is
     * ingested as evidence, the projection rebuilds the same row from it, so nothing is lost and no
     * one needs asking (service review backlog plan, slice 3, 2026-12-10).
     */
    #[Test]
    public function a_legacy_row_its_own_source_now_evidences_is_rebuilt_in_place_without_a_proposal(): void
    {
        $service = ChurchService::factory()->create();
        $legacy = ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 1,
            'type' => 'bibles',
            'title' => 'Psalm 101:1-8',
            'source' => ChurchServiceItemSource::OpenLp,
        ]);

        $this->ingest($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'bibles', 'Psalm 101:1-8'),
        ]);

        $service->refresh();
        $this->assertSame([], $service->mergeProposals()->get()->all());
        $this->assertSame([$legacy->id], $service->items()->pluck('id')->all(), 'The legacy row keeps its identity, and so its section links.');
        $this->assertTrue($service->items()->sole()->hasNormalizedEvidence());
    }

    /**
     * Service 415: the July import's planned "He Is Exalted #485" row and the run's heard "He is
     * exalted" row are one song, and the projection builds one item from the plan and the
     * observation. The heard row takes that item by its section, so the planned row is the copy
     * the projection collapses, not a row no evidence explains (service review backlog plan,
     * journey 2, 2026-12-10). Six services were held on exactly this.
     */
    #[Test]
    public function a_planned_row_the_projection_merges_into_the_heard_row_is_explained(): void
    {
        $service = ChurchService::factory()->create();
        $planned = ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 1,
            'type' => 'songs',
            'title' => 'He Is Exalted',
            'source' => ChurchServiceItemSource::OpenLp,
        ]);
        $heard = $this->livestreamRow($service, 'run-415', 'He Is Exalted', 'song', 'songs');

        $this->ingest($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'songs', 'He Is Exalted'),
        ]);

        $service->refresh();
        $this->assertSame([], $service->mergeProposals()->get()->all());
        $this->assertSame([$heard->id], $service->items()->pluck('id')->all(), 'The heard row keeps its section link.');
        $this->assertSoftDeleted($planned);
        $this->assertSame(['livestream', 'openlp'], collect($service->items()->sole()->metadata['source_assertion_sources'])->sort()->values()->all());
    }

    #[Test]
    public function a_planned_row_with_a_different_title_from_the_merged_item_still_stages(): void
    {
        $service = ChurchService::factory()->create();
        ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 1,
            'type' => 'songs',
            'title' => 'Before The Throne',
            'source' => ChurchServiceItemSource::OpenLp,
        ]);
        $this->livestreamRow($service, 'run-416', 'He Is Exalted', 'song', 'songs');

        $this->ingest($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'songs', 'He Is Exalted'),
        ]);

        $this->assertContains(
            'unnormalized_legacy_items',
            array_column($service->mergeProposals()->firstOrFail()->conflicts, 'kind'),
        );
    }

    #[Test]
    public function a_legacy_row_claimed_only_by_another_sources_evidence_still_stages(): void
    {
        $service = ChurchService::factory()->create();
        ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 1,
            'type' => 'bibles',
            'title' => 'Psalm 101:1-8',
            'source' => ChurchServiceItemSource::OpenLp,
        ]);

        $this->ingest($service, ChurchServiceSource::Email, [
            $this->item(1, 'bibles', 'Psalm 101:1-8'),
        ]);

        $this->assertContains(
            'unnormalized_legacy_items',
            array_column($service->mergeProposals()->firstOrFail()->conflicts, 'kind'),
        );
    }

    #[Test]
    public function a_manual_row_is_never_explained_by_machine_evidence(): void
    {
        $service = ChurchService::factory()->create();
        ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 1,
            'type' => 'custom',
            'title' => 'Welcome',
            'source' => ChurchServiceItemSource::Manual,
        ]);

        $this->ingest($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'custom', 'Welcome'),
        ]);

        $this->assertContains(
            'unnormalized_legacy_items',
            array_column($service->mergeProposals()->firstOrFail()->conflicts, 'kind'),
        );
    }

    #[Test]
    public function a_legacy_row_its_own_source_does_not_name_still_stages(): void
    {
        $service = ChurchService::factory()->create();
        ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 1,
            'type' => 'songs',
            'title' => 'Amazing Grace (original)',
            'source' => ChurchServiceItemSource::OpenLp,
        ]);

        $this->ingest($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'songs', 'How Good Is The God We Adore'),
        ]);

        $service->refresh();
        $this->assertContains(
            'unnormalized_legacy_items',
            array_column($service->mergeProposals()->firstOrFail()->conflicts, 'kind'),
        );
        $this->assertSame(['Amazing Grace (original)'], $service->items()->pluck('title')->all());
    }

    /**
     * A plan arriving on a service its one livestream run already projected. The run's row has no
     * assertion hashes, because the livestream projection writes rows directly, but its own
     * observation is on record and would rebuild it. So the plan projects beside it rather than
     * raising a question (service review backlog plan, slice 3, 2026-12-10).
     */
    #[Test]
    public function a_plan_projects_beside_the_rows_of_the_services_one_livestream_run(): void
    {
        $service = ChurchService::factory()->create();
        $welcome = $this->livestreamRow($service, 'run-a');

        $this->ingest($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'images', 'Notices'),
        ]);

        $service->refresh();
        $this->assertSame([], $service->mergeProposals()->get()->all());
        $this->assertContains($welcome->id, $service->items()->pluck('id')->all(), 'The run\'s row keeps its identity, and so its section link.');
        $this->assertEqualsCanonicalizing(['Welcome', 'Notices'], $service->items()->pluck('title')->all());
    }

    /**
     * Service 529 (2026-12-10 rehearsal): the July import wrote the plan's "Notices" slide, the run
     * linked its notices section to that row and retyped it `custom`, and the archive calls it an
     * `images` slide. Title and type no longer agree, but the row and the projected item both come
     * from the same observation, so they are the same item and the row is rebuilt in place.
     */
    #[Test]
    public function a_row_is_matched_to_the_item_built_from_its_own_observation_whatever_its_type(): void
    {
        $service = ChurchService::factory()->create();
        $notices = $this->livestreamRow($service, 'run-a', 'Notices', 'notices');
        $notices->forceFill(['source' => ChurchServiceItemSource::OpenLp])->save();

        $this->ingest($service, ChurchServiceSource::OpenLp, [
            [...$this->item(1, 'images', 'Notices'), 'section_type' => 'notices'],
        ]);

        $service->refresh();
        $this->assertSame([], $service->mergeProposals()->get()->all());
        $this->assertSame([$notices->id], $service->items()->pluck('id')->all(), 'The row keeps its identity, and so its section link.');
        $this->assertSame('images', $service->items()->sole()->type);
    }

    /**
     * Service 1105 (remove-the-old-item-sync rehearsal, 2026-12-10): the item sync rewrote a run's
     * rows in place without their canonical identities, so the "Welcome" row carried the identity
     * of the "Opening prayer" item. Claiming by identity first gave the projected "Welcome" the
     * wrong row, and the guard staged rows the run's own evidence rebuilds exactly. A row built
     * from an observation is that observation's row, whatever identity it was left holding.
     */
    #[Test]
    public function a_row_is_claimed_by_its_own_observation_before_a_stale_identity(): void
    {
        $service = ChurchService::factory()->create();
        [$welcomeSection, $prayerSection] = ServiceSection::factory()->count(2)->create();
        app(IngestChurchServiceSourceRevision::class)->execute(
            $service,
            new ChurchServiceSourceRevision(
                source: ChurchServiceSource::Livestream,
                sourceKey: 'run-a|v1',
                inputHash: CanonicalJson::hash(['run-a', $welcomeSection->id, $prayerSection->id]),
                assertions: app(ChurchServiceAssertionNormalizer::class)->normalize([
                    ['position' => 1, 'type' => 'custom', 'title' => 'Welcome', 'livestream_processing_id' => 'run-a', 'livestream_service_section_id' => $welcomeSection->id],
                    ['position' => 2, 'type' => 'custom', 'title' => 'Opening prayer', 'livestream_processing_id' => 'run-a', 'livestream_service_section_id' => $prayerSection->id],
                ], ChurchServiceEvidenceKind::Observed),
                processingFingerprint: ['format' => 'livestream-projection', 'version' => 1],
            ),
            project: false,
        );
        $welcome = ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 1, 'type' => 'custom', 'title' => 'Welcome', 'source' => ChurchServiceItemSource::Livestream,
            'livestream_service_section_id' => $welcomeSection->id, 'canonical_identity' => 'custom:opening prayer#1', 'metadata' => [],
        ]);
        $prayer = ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => 2, 'type' => 'custom', 'title' => 'Opening prayer', 'source' => ChurchServiceItemSource::Livestream,
            'livestream_service_section_id' => $prayerSection->id, 'canonical_identity' => 'custom:welcome#1', 'metadata' => [],
        ]);

        $this->ingest($service, ChurchServiceSource::OpenLp, [$this->item(1, 'images', 'Notices')]);

        $this->assertSame([], $service->mergeProposals()->get()->all());
        $this->assertSame('Welcome', $welcome->fresh()?->title);
        $this->assertSame($welcomeSection->id, $welcome->fresh()?->livestream_service_section_id);
        $this->assertSame('Opening prayer', $prayer->fresh()?->title);
        $this->assertSame($prayerSection->id, $prayer->fresh()?->livestream_service_section_id);
    }

    /**
     * The 2026-12-10 rehearsal's counterexample: the run's section linked to the planned reading,
     * but the projector keeps the plan's reading and the run's differently-named observation apart.
     * The observation-only item carries no OpenLP evidence, so it must not take the OpenLP row from
     * the planned item that does; that cost 76 extra questions when it did.
     */
    #[Test]
    public function an_observation_does_not_take_a_plan_row_from_the_item_carrying_the_plan(): void
    {
        $service = ChurchService::factory()->create();
        $reading = $this->livestreamRow($service, 'run-a', "The Lord's Prayer");
        $reading->forceFill(['source' => ChurchServiceItemSource::OpenLp, 'type' => 'bibles', 'title' => 'Matthew 6:5-15'])->save();

        $this->ingest($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'bibles', 'Matthew 6:5-15'),
        ]);

        $this->assertSame([], $service->mergeProposals()->get()->all());
        $this->assertContains($reading->id, $service->items()->pluck('id')->all());
        $this->assertSame('Matthew 6:5-15', $reading->fresh()?->title);
    }

    /**
     * The guard does not count runs. Two runs whose evidence both stands are both observations of
     * the service, and choosing between them is retirement's job, not the guard's (decided
     * 2026-12-10: reruns follow the latest run through retirement). Two runs observing the same
     * item are one item to the projector, so their duplicate row would still be asked about.
     */
    #[Test]
    public function a_plan_projects_beside_two_runs_whose_evidence_both_stands(): void
    {
        $service = ChurchService::factory()->create();
        $first = $this->livestreamRow($service, 'run-a');
        $second = $this->livestreamRow($service, 'run-b', 'Closing prayer');

        $this->ingest($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'images', 'Notices'),
        ]);

        $this->assertSame([], $service->mergeProposals()->get()->all());
        $this->assertContains($first->id, $service->items()->pluck('id')->all());
        $this->assertContains($second->id, $service->items()->pluck('id')->all());
    }

    /**
     * Retirement is the one mechanism that says a run no longer counts: it withdraws the run's
     * evidence with an empty revision under the same key. A row whose observation was withdrawn is
     * not rebuilt from anything, so a plan arriving still stages rather than quietly keeping it.
     */
    #[Test]
    public function a_plan_still_stages_over_a_row_whose_runs_evidence_was_withdrawn(): void
    {
        $service = ChurchService::factory()->create();
        $this->livestreamRow($service, 'run-a');
        app(IngestChurchServiceSourceRevision::class)->execute(
            $service,
            new ChurchServiceSourceRevision(
                source: ChurchServiceSource::Livestream,
                sourceKey: 'run-a|v1',
                inputHash: CanonicalJson::hash(['run-a', 'withdrawn']),
                assertions: [],
                processingFingerprint: ['format' => 'livestream-projection', 'version' => 1],
            ),
            project: false,
        );

        $this->ingest($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'images', 'Notices'),
        ]);

        $this->assertContains(
            'unnormalized_legacy_items',
            array_column($service->mergeProposals()->firstOrFail()->conflicts, 'kind'),
        );
    }

    #[Test]
    public function a_projection_conflict_stages_a_proposal_rather_than_writing_canonical_items(): void
    {
        $service = ChurchService::factory()->create();

        $this->ingest($service, ChurchServiceSource::Email, [
            $this->item(1, 'custom', 'Prayer'),
            $this->item(2, 'custom', 'Prayer'),
        ]);

        $this->assertCount(2, $service->fresh()->items);

        $this->ingest($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'custom', 'Prayer'),
        ]);

        $service->refresh();
        $proposal = $service->mergeProposals()->latest('id')->firstOrFail();

        $this->assertContains(
            'ambiguous_repeat_match',
            array_column($proposal->conflicts, 'kind'),
        );
        $this->assertTrue($service->needs_review);
        $this->assertNotSame([], $proposal->field_decisions);
    }

    #[Test]
    public function an_unambiguous_revision_still_applies_directly(): void
    {
        $service = ChurchService::factory()->create();

        $this->ingest($service, ChurchServiceSource::Email, [
            $this->item(1, 'custom', 'Welcome'),
            $this->item(2, 'custom', 'Sermon'),
        ]);

        $service->refresh();

        $this->assertCount(0, $service->mergeProposals);
        $this->assertNotNull($service->canonical_hash);
        $this->assertSame(['Welcome', 'Sermon'], $service->items()->orderBy('position')->pluck('title')->all());
    }

    #[Test]
    public function identical_later_machine_evidence_preserves_manual_final_authority(): void
    {
        $service = ChurchService::factory()->create();
        $items = [
            $this->item(1, 'custom', 'Welcome'),
            $this->item(2, 'custom', 'Sermon'),
        ];
        $this->ingest($service, ChurchServiceSource::Email, $items);
        $service->refresh()->forceFill([
            'reviewed_canonical_revision' => $service->canonical_revision,
            'canonical_finalization' => ChurchServiceCanonicalFinalization::Manual,
        ])->saveQuietly();
        $canonicalRevision = $service->canonical_revision;

        $this->ingest($service, ChurchServiceSource::Email, $items, str_repeat('d', 64));

        $service->refresh();
        $this->assertSame(ChurchServiceCanonicalFinalization::Manual, $service->canonical_finalization);
        $this->assertSame($canonicalRevision, $service->canonical_revision);
        $this->assertSame(['Welcome', 'Sermon'], $service->items()->orderBy('position')->pluck('title')->all());
    }

    #[Test]
    public function changed_machine_evidence_stages_review_without_erasing_manual_authority(): void
    {
        $service = ChurchService::factory()->create();
        $this->ingest($service, ChurchServiceSource::Email, [
            $this->item(1, 'custom', 'Welcome'),
            $this->item(2, 'custom', 'Sermon'),
        ]);
        $service->refresh()->forceFill([
            'reviewed_canonical_revision' => $service->canonical_revision,
            'canonical_finalization' => ChurchServiceCanonicalFinalization::Manual,
        ])->saveQuietly();

        $this->ingest($service, ChurchServiceSource::OpenLp, [
            $this->item(1, 'custom', 'Welcome'),
            $this->item(2, 'custom', 'Changed sermon'),
            $this->item(3, 'custom', 'Closing prayer'),
        ]);

        $service->refresh();
        $this->assertSame(ChurchServiceCanonicalFinalization::Manual, $service->canonical_finalization);
        $this->assertTrue($service->needs_review);
        $this->assertDatabaseHas('church_service_merge_proposals', [
            'church_service_id' => $service->id,
            'status' => ChurchServiceProposalStatus::Pending->value,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function ingest(
        ChurchService $service,
        ChurchServiceSource $source,
        array $items,
        ?string $inputHash = null,
    ): void {
        app(IngestChurchServiceSourceRevision::class)->execute(
            $service,
            new ChurchServiceSourceRevision(
                source: $source,
                sourceKey: "{$source->value}-{$service->getKey()}",
                inputHash: $inputHash ?? CanonicalJson::hash($items),
                assertions: app(ChurchServiceAssertionNormalizer::class)->normalize(
                    $items,
                    ChurchServiceEvidenceKind::Planned,
                ),
                processingFingerprint: ['format' => 'test', 'version' => 1],
            ),
        );
    }

    /**
     * A row a livestream run projected directly, with that run's observation recorded unprojected,
     * as the livestream projection leaves it.
     */
    private function livestreamRow(ChurchService $service, string $processingId, string $title = 'Welcome', ?string $sectionType = null, string $type = 'custom'): ChurchServiceItem
    {
        $section = ServiceSection::factory()->create();
        app(IngestChurchServiceSourceRevision::class)->execute(
            $service,
            new ChurchServiceSourceRevision(
                source: ChurchServiceSource::Livestream,
                sourceKey: "{$processingId}|v1",
                inputHash: CanonicalJson::hash([$processingId, $section->id]),
                assertions: app(ChurchServiceAssertionNormalizer::class)->normalize(
                    [[
                        'position' => 1,
                        'type' => $type,
                        'title' => $title,
                        'section_type' => $sectionType,
                        'livestream_processing_id' => $processingId,
                        'livestream_service_section_id' => $section->id,
                    ]],
                    ChurchServiceEvidenceKind::Observed,
                ),
                processingFingerprint: ['format' => 'livestream-projection', 'version' => 1],
            ),
            project: false,
        );

        return ChurchServiceItem::factory()->for($service, 'churchService')->create([
            'position' => $service->items()->count() + 1,
            'type' => $type,
            'title' => $title,
            'source' => ChurchServiceItemSource::Livestream,
            'livestream_service_section_id' => $section->id,
            'metadata' => [],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function item(int $position, string $type, string $title): array
    {
        return [
            'position' => $position,
            'type' => $type,
            'title' => $title,
            'assertion_key' => strtolower($title).'-'.$position,
        ];
    }
}
