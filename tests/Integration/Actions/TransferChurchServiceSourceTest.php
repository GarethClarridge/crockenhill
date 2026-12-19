<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Actions\TransferChurchServiceSource;
use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceSourceRecord;
use App\Models\Song;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use App\Support\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Spring 2022 (building work): the 2pm slides were filed on the evening service while the 2pm
 * recording sat on the morning one. A source key belongs to one service at a time; moving it
 * withdraws it where it was and carries the same evidence to where it belongs.
 */
class TransferChurchServiceSourceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_transferred_source_leaves_its_old_service_and_projects_on_the_new_one(): void
    {
        [$evening, $morning] = $this->sameDayServices();
        $this->slides($evening, ['Opening', 'Grace']);

        app(TransferChurchServiceSource::class)->transfer($evening, $morning, ChurchServiceSource::OpenLp, 'slides.osz', 'The 2pm slides belong to the 2pm service.');

        $this->assertSame([], $evening->fresh()->items()->pluck('title')->all());
        $this->assertSame(['Opening Hymn', 'Grace Hymn'], $morning->fresh()->items()->orderBy('position')->pluck('title')->all());
        $this->assertTrue($this->leaf($evening)->isWithdrawal());

        $moved = $this->leaf($morning);
        $this->assertEquals(['church_service_id' => $evening->id, 'note' => 'The 2pm slides belong to the 2pm service.'], $moved->processing_fingerprint['transferred_from']);
        $this->assertSame('openlp-osz', $moved->processing_fingerprint['format']);
    }

    #[Test]
    public function a_transferred_key_cannot_be_claimed_back_by_its_old_service(): void
    {
        [$evening, $morning] = $this->sameDayServices();
        $this->slides($evening, ['Opening', 'Grace']);
        app(TransferChurchServiceSource::class)->transfer($evening, $morning, ChurchServiceSource::OpenLp, 'slides.osz', 'note');

        $this->slides($morning, ['Opening', 'Grace', 'Bread'], 'v2');
        $this->assertSame(['Opening Hymn', 'Grace Hymn', 'Bread Hymn'], $morning->fresh()->items()->orderBy('position')->pluck('title')->all(), 'the lineage continues on its new service');

        $this->expectException(RuntimeException::class);
        $this->slides($evening, ['Opening'], 'v3');
    }

    #[Test]
    public function a_withdrawn_source_leaves_the_service_without_moving(): void
    {
        [$evening] = $this->sameDayServices();
        $this->slides($evening, ['Opening', 'Grace']);

        app(TransferChurchServiceSource::class)->withdraw($evening, ChurchServiceSource::OpenLp, 'slides.osz', 'A copy of another date’s plan.');

        $this->assertSame([], $evening->fresh()->items()->pluck('title')->all());
        $this->assertSame('A copy of another date’s plan.', $this->leaf($evening)->processing_fingerprint['note']);
    }

    #[Test]
    public function only_a_source_with_live_evidence_can_move(): void
    {
        [$evening, $morning] = $this->sameDayServices();
        $this->slides($evening, ['Opening']);
        app(TransferChurchServiceSource::class)->withdraw($evening, ChurchServiceSource::OpenLp, 'slides.osz', 'note');

        $this->expectException(RuntimeException::class);
        app(TransferChurchServiceSource::class)->transfer($evening, $morning, ChurchServiceSource::OpenLp, 'slides.osz', 'note');
    }

    #[Test]
    public function a_source_cannot_move_onto_its_own_service(): void
    {
        [$evening] = $this->sameDayServices();
        $this->slides($evening, ['Opening']);

        $this->expectException(RuntimeException::class);
        app(TransferChurchServiceSource::class)->transfer($evening, $evening, ChurchServiceSource::OpenLp, 'slides.osz', 'note');
    }

    /** @return array{ChurchService, ChurchService} */
    private function sameDayServices(): array
    {
        $evening = ChurchService::factory()->create(['date' => '2022-03-13', 'service' => 'evening']);
        $morning = ChurchService::factory()->create(['date' => '2022-03-13', 'service' => 'morning']);

        return [$evening, $morning];
    }

    /** @param list<string> $songs */
    private function slides(ChurchService $service, array $songs, string $version = 'v1'): void
    {
        $items = [];
        foreach ($songs as $index => $name) {
            $song = Song::query()->firstWhere('title', "{$name} Hymn")
                ?? Song::factory()->create(['title' => "{$name} Hymn", 'alternate_title' => null, 'praise_number' => null]);
            $items[] = ['position' => $index + 1, 'type' => 'song', 'title' => $song->title, 'song_id' => $song->id];
        }

        app(IngestChurchServiceSourceRevision::class)->execute($service, new ChurchServiceSourceRevision(
            source: ChurchServiceSource::OpenLp,
            sourceKey: 'slides.osz',
            inputHash: CanonicalJson::hash([$items, $version]),
            assertions: app(ChurchServiceAssertionNormalizer::class)->normalize($items, ChurchServiceEvidenceKind::Planned),
            processingFingerprint: ['format' => 'openlp-osz', 'version' => 1],
        ));
    }

    private function leaf(ChurchService $service): ChurchServiceSourceRecord
    {
        $records = $service->sourceRecords()->get();

        return $records->reject(fn (ChurchServiceSourceRecord $record): bool => $records->contains('supersedes_id', $record->id))->sole();
    }
}
