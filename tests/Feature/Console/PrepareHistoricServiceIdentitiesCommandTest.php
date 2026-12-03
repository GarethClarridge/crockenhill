<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Data\PortableChurchServiceSourceRevision;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceSourceRecord;
use App\Services\ChurchService\ChurchServiceEvidenceSet;
use App\Services\HistoricMedia\HistoricProcessingResultBundle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PrepareHistoricServiceIdentitiesCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_creates_only_verified_recording_only_identities_and_replays_without_writes(): void
    {
        $existing = ChurchService::factory()->create(['date' => '2026-08-16', 'service' => 'morning']);
        $existing->refresh();
        Bus::fake();
        $bundle = app(HistoricProcessingResultBundle::class)->make(
            str_repeat('a', 64),
            ['pipeline_version' => 1],
            [
                $this->service('2026-08-02'),
                $this->service('2026-08-09', str_repeat('b', 64)),
                $this->service('2026-08-16'),
            ],
        );
        $path = tempnam(sys_get_temp_dir(), 'historic-identities-');
        self::assertIsString($path);
        file_put_contents($path, json_encode($bundle, JSON_THROW_ON_ERROR));
        $command = 'service-tracking:prepare-historic-service-identities';
        $arguments = ['media-bundle' => $path];

        try {
            self::assertSame(0, Artisan::call($command, $arguments));
            $output = Artisan::output();
            self::assertSame(1, preg_match('/Plan hash: ([a-f0-9]{64})/', $output, $plan));
            self::assertStringContainsString('2026-08-09|morning', $output);
            $this->assertDatabaseCount('church_services', 1);

            $this->artisan($command, [...$arguments, '--apply' => true, '--plan-hash' => str_repeat('0', 64)])
                ->assertFailed();
            $this->assertDatabaseCount('church_services', 1);

            $apply = [...$arguments, '--apply' => true, '--plan-hash' => $plan[1]];
            $this->artisan($command, $apply)->assertSuccessful();
            $this->assertDatabaseHas('church_services', [
                'date' => '2026-08-02',
                'service' => 'morning',
                'source' => 'livestream',
                'canonical_hash' => null,
            ]);
            $this->assertDatabaseMissing('church_services', ['date' => '2026-08-09']);
            $this->assertDatabaseCount('church_service_source_records', 0);
            $this->assertDatabaseCount('church_service_items', 0);
            $this->assertDatabaseCount('church_service_review_sessions', 0);

            $this->artisan($command, $apply)->assertSuccessful();
            $this->assertDatabaseCount('church_services', 2);
            self::assertSame($existing->getAttributes(), $existing->fresh()->getAttributes());
            Bus::assertNothingDispatched();
        } finally {
            unlink($path);
        }
    }

    /** @return array<string, mixed> */
    private function service(string $date, ?string $evidenceSetHash = null): array
    {
        $run = (string) Str::uuid();
        $revision = [
            'source_key' => $run.'|v1',
            'input_hash' => str_repeat('d', 64),
            'revision_hash' => str_repeat('e', 64),
            'processing_fingerprint' => ['format' => 'livestream-projection', 'version' => 1, 'processing_id' => $run],
            'service_content' => ['summary' => 'Recorded service'],
            'payload_complete' => true,
            'assertions' => [],
        ];
        $record = (new ChurchServiceSourceRecord)->forceFill([
            'id' => -1,
            'source' => ChurchServiceSource::Livestream,
            'source_key' => $revision['source_key'],
            'revision_hash' => $revision['revision_hash'],
            'processing_fingerprint' => $revision['processing_fingerprint'],
        ]);

        return [
            'date' => $date,
            'service' => 'morning',
            'source_manifest_hash' => str_repeat('a', 64),
            'evidence_set_hash' => $evidenceSetHash ?? app(ChurchServiceEvidenceSet::class)->hash(collect([$record])),
            'pre_review_hash' => str_repeat('f', 64),
            'media_graph' => ['processing_key' => $run],
            'livestream_source_revision' => PortableChurchServiceSourceRevision::seal(ChurchServiceSource::Livestream, $revision),
            'assets' => [],
        ];
    }
}
