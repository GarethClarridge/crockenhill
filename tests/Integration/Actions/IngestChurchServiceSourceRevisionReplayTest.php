<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceSourceRecord;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use App\Support\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * 2026-12-19: importing the approved email archive again over itself failed on ten plans. Each had
 * been replaced by a revised email the manifest names as its successor, under another key. The
 * replay of the replaced plan tried to supersede a revision that already had its successor, and the
 * one-successor constraint refused it.
 */
class IngestChurchServiceSourceRevisionReplayTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function replaying_a_plan_the_manifest_has_replaced_changes_nothing(): void
    {
        $service = ChurchService::factory()->create(['date' => '2023-04-07', 'service' => 'other']);
        $this->ingest($service, 'original', ['Welcome', 'Hymn 1'], 'batch-1');
        $revised = $this->ingest($service, 'revised', ['Welcome', 'Hymn 2'], 'batch-1', supersedes: 'original');
        $records = $service->sourceRecords()->count();

        $result = $this->ingest($service, 'original', ['Welcome', 'Hymn 1'], 'batch-2');

        $this->assertSame($records, $service->sourceRecords()->count(), 'a replaced plan gains no revision');
        $this->assertFalse($result['created']);
        $this->assertSame(['Welcome', 'Hymn 2'], $service->fresh()->items()->orderBy('position')->pluck('title')->all());
        $this->assertSame($revised['record']->id, ChurchServiceSourceRecord::query()->where('source_key', 'revised')->latest('id')->value('id'));
    }

    #[Test]
    public function replaying_the_revised_plan_still_records_a_new_revision(): void
    {
        $service = ChurchService::factory()->create(['date' => '2023-04-07', 'service' => 'other']);
        $this->ingest($service, 'original', ['Welcome', 'Hymn 1'], 'batch-1');
        $this->ingest($service, 'revised', ['Welcome', 'Hymn 2'], 'batch-1', supersedes: 'original');

        $result = $this->ingest($service, 'revised', ['Welcome', 'Hymn 2'], 'batch-2', supersedes: 'original');

        $this->assertTrue($result['created']);
        $this->assertSame(
            ChurchServiceSourceRecord::query()->where('source_key', 'revised')->orderBy('id')->value('id'),
            $result['record']->supersedes_id,
            'the replay continues its own lineage; the archive declares the replaced plan on every import',
        );
        $this->assertSame(['Welcome', 'Hymn 2'], $service->fresh()->items()->orderBy('position')->pluck('title')->all());
    }

    #[Test]
    public function a_second_plan_cannot_replace_a_plan_another_has_already_replaced(): void
    {
        $service = ChurchService::factory()->create(['date' => '2023-04-07', 'service' => 'other']);
        $this->ingest($service, 'original', ['Welcome', 'Hymn 1'], 'batch-1');
        $this->ingest($service, 'revised', ['Welcome', 'Hymn 2'], 'batch-1', supersedes: 'original');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('superseded incompatibly');
        $this->ingest($service, 'another-revision', ['Welcome', 'Hymn 3'], 'batch-1', supersedes: 'original');
    }

    /**
     * @param  list<string>  $titles
     * @return array{record: ChurchServiceSourceRecord, created: bool}
     */
    private function ingest(ChurchService $service, string $key, array $titles, string $batch, ?string $supersedes = null): array
    {
        $items = array_map(fn (string $title, int $index): array => ['position' => $index + 1, 'type' => 'custom', 'title' => $title], $titles, array_keys($titles));
        $result = app(IngestChurchServiceSourceRevision::class)->execute($service, new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Email,
            sourceKey: $key,
            inputHash: CanonicalJson::hash($items),
            assertions: app(ChurchServiceAssertionNormalizer::class)->normalize($items, ChurchServiceEvidenceKind::Planned),
            processingFingerprint: ['format' => 'test', 'version' => 1, 'manifest_supersedes_source_key' => $supersedes],
            supersedesSourceKey: $supersedes,
            batchHash: $batch,
        ));

        return ['record' => $result->sourceRecord, 'created' => $result->wasCreated];
    }
}
