<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Actions\SaveChurchServiceFromAdmin;
use App\Actions\ServiceReview\MarkServiceReviewed;
use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Enums\SermonService;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\Song;
use App\Models\User;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use App\Support\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Service review backlog plan, journey 2: a reviewed email plan followed by an OpenLP upload that
 * agrees with it, and by one that disagrees in one field. What a person decided — the rows, the
 * reading's reference, the hymn's catalogue identity, their own edit — must survive, and only the
 * disagreement may ask a question.
 */
class ReviewedPlanThenSecondSourceTest extends TestCase
{
    use RefreshDatabase;

    private const string DATE = '2026-11-01';

    private Song $hymn;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hymn = Song::factory()->create(['title' => 'Be Thou My Vision']);
    }

    #[Test]
    public function an_agreeing_openlp_upload_after_a_saved_review_asks_nothing_and_keeps_the_rows(): void
    {
        $service = $this->reviewedBySave();
        $before = $this->rows($service);

        $this->ingest($service, ChurchServiceSource::OpenLp, $this->plan());

        $service->refresh();
        $this->assertSame([], $this->pendingProposalConflictKinds($service));
        $this->assertFalse($service->needs_review);
        $this->assertSame($before, $this->rows($service));
    }

    #[Test]
    public function an_agreeing_openlp_upload_after_mark_reviewed_asks_nothing_and_keeps_the_rows(): void
    {
        $service = $this->planned();
        $this->assertNull(app(MarkServiceReviewed::class)->execute($service, User::factory()->admin()->create()->id));
        $before = $this->rows($service);

        $this->ingest($service, ChurchServiceSource::OpenLp, $this->plan());

        $service->refresh();
        $this->assertSame([], $this->pendingProposalConflictKinds($service));
        $this->assertFalse($service->needs_review);
        $this->assertSame($before, $this->rows($service));
    }

    #[Test]
    public function a_one_field_disagreement_asks_about_that_field_and_leaves_the_reviewed_rows(): void
    {
        $service = $this->reviewedBySave();
        $before = $this->rows($service);
        $plan = $this->plan();
        $plan[1]['scripture_reference'] = 'Psalm 24:1-10';

        $this->ingest($service, ChurchServiceSource::OpenLp, $plan);

        $service->refresh();
        $this->assertTrue($service->needs_review);
        $this->assertNotSame([], $this->pendingProposalConflictKinds($service));
        $this->assertSame($before, $this->rows($service));
    }

    #[Test]
    public function an_agreeing_openlp_upload_after_an_unedited_saved_review_asks_nothing(): void
    {
        $service = $this->reviewedBySave(renamePrayer: false);
        $before = $this->rows($service);

        $this->ingest($service, ChurchServiceSource::OpenLp, $this->plan());

        $service->refresh();
        $this->assertSame([], $this->pendingProposalConflictKinds($service));
        $this->assertFalse($service->needs_review);
        $this->assertSame($before, $this->rows($service));
    }

    /** The email plan, then a person's save that keeps every row and, unless told otherwise, renames the prayer. */
    private function reviewedBySave(bool $renamePrayer = true): ChurchService
    {
        $service = $this->planned();
        $rows = $service->items()->orderBy('position')->get();

        app(SaveChurchServiceFromAdmin::class)->execute(
            validated: ['date' => self::DATE, 'service' => SermonService::Morning->value],
            syncPayload: $rows->map(fn (ChurchServiceItem $row): array => [
                'id' => $row->id,
                'position' => $row->position,
                'type' => $row->type,
                'section_type' => null,
                'title' => $renamePrayer && $row->title === 'Prayer' ? 'Prayer of confession' : $row->title,
                'source_title' => null,
                'openlp_search_title' => null,
                'song_id' => $row->song_id,
                'metadata' => $row->metadata,
            ])->values()->all(),
            churchService: $service->fresh(),
            userId: User::factory()->admin()->create()->id,
        );

        $service->refresh();
        $this->assertNotNull($service->reviewed_canonical_revision);
        $this->assertFalse($service->needs_review);
        $this->assertSame($renamePrayer ? 'Prayer of confession' : 'Prayer', $service->items()->where('type', 'custom')->value('title'));

        return $service;
    }

    private function planned(): ChurchService
    {
        $service = ChurchService::factory()->create([
            'date' => self::DATE,
            'service' => SermonService::Morning,
            'needs_review' => false,
        ]);
        $this->ingest($service, ChurchServiceSource::Email, $this->plan());
        $service->refresh();

        $this->assertSame($this->hymn->id, $service->items()->where('type', 'songs')->value('song_id'));
        $this->assertSame('scripture:psalm 23:1-6#1', $service->items()->where('type', 'bibles')->value('canonical_identity'));

        return $service;
    }

    /** @return list<array<string, mixed>> */
    private function plan(): array
    {
        return [
            ['position' => 1, 'type' => 'songs', 'title' => 'Be Thou My Vision', 'song_id' => $this->hymn->id],
            ['position' => 2, 'type' => 'bibles', 'title' => 'Psalm 23', 'scripture_reference' => 'Psalm 23:1-6'],
            ['position' => 3, 'type' => 'custom', 'title' => 'Prayer'],
        ];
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

    /** @return list<array{id: int, position: int, title: string, song_id: int|null, canonical_identity: string|null}> */
    private function rows(ChurchService $service): array
    {
        return $service->items()->orderBy('position')->get()
            ->map(fn (ChurchServiceItem $row): array => [
                'id' => $row->id,
                'position' => $row->position,
                'title' => $row->title,
                'song_id' => $row->song_id,
                'canonical_identity' => $row->canonical_identity,
            ])->values()->all();
    }

    /** @return list<string> */
    private function pendingProposalConflictKinds(ChurchService $service): array
    {
        return $service->mergeProposals()
            ->where('status', ChurchServiceProposalStatus::Pending)
            ->get()
            ->flatMap(fn ($proposal): array => array_column($proposal->conflicts, 'kind'))
            ->values()
            ->all();
    }
}
