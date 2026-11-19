<?php

declare(strict_types=1);

namespace Tests\Unit\Services\HistoricMedia;

use App\Services\HistoricMedia\HistoricProcessingMetadataSerializer;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class HistoricProcessingMetadataSerializerTest extends TestCase
{
    #[Test]
    public function structure_ensemble_evidence_stays_local_review_state(): void
    {
        $rms = ['kind' => 'rms', 'path' => 'service-transcripts/2026-03-22/morning-x.rms.json', 'sha256' => str_repeat('a', 64)];
        $result = (new HistoricProcessingMetadataSerializer)->serialize([
            'service_artifacts' => [
                $rms,
                ['kind' => 'service_structure_ensemble', 'disk' => 'service_artifacts', 'path' => 'service-transcripts/x.ensemble.a.input.json', 'attempt_id' => 'a'],
            ],
            'service_structure_ensemble' => [['attempt_id' => 'a', 'input_path' => 'service-transcripts/x.ensemble.a.input.json']],
            'service_structure_ensemble_rulings' => [['ruling_key' => 'r', 'operator_id' => 1, 'kind' => 'remove']],
            'service_structure_recompose' => ['attempt_id' => 'a', 'requested_at' => '2026-10-02T10:00:00+00:00'],
        ]);

        $this->assertSame(['service_artifacts' => [$rms]], $result);
    }

    /**
     * 2026-10-15: a retried detection's failure record (949, 964, 1148, 1196, 1210, 1218) and the
     * sections copied aside before a re-detection are local review state.
     */
    #[Test]
    public function detection_retry_and_redetection_snapshots_stay_local(): void
    {
        $result = (new HistoricProcessingMetadataSerializer)->serialize([
            'rms_log_path' => 'service-transcripts/x.rms.json',
            'service_structure_retry' => ['generated_at' => '2026-09-28T16:48:11+00:00', 'failure_codes' => ['non_chronological']],
            'structure_redetection_snapshot' => ['sections' => [['id' => 9, 'metadata' => ['superseded' => ['previous_signature' => ['church_service_item_id' => 1]]]]]],
        ]);

        $this->assertSame(['rms_log_path' => 'service-transcripts/x.rms.json'], $result);
    }

    #[Test]
    public function it_preserves_supported_durable_blocks_and_removes_runtime_state(): void
    {
        $result = (new HistoricProcessingMetadataSerializer)->serialize([
            'service_artifacts' => [
                ['kind' => 'rms', 'path' => 'historic/batch/run/rms.json', 'sha256' => str_repeat('a', 64)],
            ],
            'historic_import' => [
                'concatenation' => 'lossless',
                'sources' => [[
                    'path' => '/Volumes/archive/service.mkv',
                    'mtime' => 123456,
                    'sha256' => str_repeat('b', 64),
                    'size' => 123,
                ]],
                'imported_at' => '2026-07-30T12:00:00Z',
            ],
            'rms_log_path' => 'historic/batch/run/rms.json',
            'queue_name' => 'media',
            'job_id' => 'local-job',
            'attempt_count' => 2,
        ]);

        $this->assertSame([
            'historic_import' => [
                'concatenation' => 'lossless',
                'sources' => [['sha256' => str_repeat('b', 64), 'size' => 123]],
            ],
            'rms_log_path' => 'historic/batch/run/rms.json',
            'service_artifacts' => [
                ['kind' => 'rms', 'path' => 'historic/batch/run/rms.json', 'sha256' => str_repeat('a', 64)],
            ],
        ], $result);
    }

    /**
     * A service recorded as sound is cut against its joined source, its probed capabilities and
     * the incumbent it replaces, and each part's speech treatment is its evidence. The export
     * carries all four, without the local file key or the local sermon id.
     */
    #[Test]
    public function it_carries_the_audio_service_evidence_without_local_identities(): void
    {
        $sha = str_repeat('c', 64);
        $result = (new HistoricProcessingMetadataSerializer)->serialize([
            'service_source' => [
                'schema_version' => 1,
                'source_map_sha256' => $sha,
                'parts' => [['ordinal' => 1, 'source_key' => 'sermons/2005/side-a.mp3', 'sha256' => $sha, 'bytes' => 10, 'decoded_samples' => 48000, 'source_sample_rate' => 44100, 'axis_start_sample' => 0, 'axis_end_sample' => 48000]],
                'axis' => ['sample_rate' => 48000, 'channels' => 1, 'total_samples' => 48000, 'working_sha256' => $sha, 'working_bytes' => 99],
                'joins' => [],
            ],
            'source_capabilities' => ['schema_version' => 1, 'audio' => ['present' => true], 'picture' => ['disposition' => 'absent']],
            'incumbent_recording' => ['sermon_id' => 77, 'sha256' => $sha, 'duration_seconds' => 1800.5, 'bytes' => 1234],
            'audio_treatment' => ['parts' => [['mode' => 'dynamic', 'denoise' => 'deep_filter', 'duration' => 56.3]]],
        ]);

        $this->assertSame('', $result['service_source']['parts'][0]['source_key']);
        $this->assertSame($sha, $result['service_source']['parts'][0]['sha256']);
        $this->assertSame('absent', $result['source_capabilities']['picture']['disposition']);
        $this->assertSame(['sha256' => $sha, 'duration_seconds' => 1800.5, 'bytes' => 1234], $result['incumbent_recording']);
        $this->assertSame('deep_filter', $result['audio_treatment']['parts'][0]['denoise']);
    }

    #[Test]
    public function an_unclassified_metadata_block_fails_the_export_closed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unclassified processing metadata: a_block_nobody_classified.');

        (new HistoricProcessingMetadataSerializer)->serialize([
            'a_block_nobody_classified' => ['harmless' => true],
        ]);
    }

    #[Test]
    public function a_block_classified_as_local_review_state_is_dropped(): void
    {
        $this->assertSame([], (new HistoricProcessingMetadataSerializer)->serialize([
            'speaker_identification' => ['decision' => 'skipped'],
            'sermon_composition' => ['parts' => []],
            // Local sermon ids; the destination binds through its own production mapping.
            'sermon_binding' => ['main_sermon_id' => 235, 'absorbed_sermon_ids' => [], 'linked_section_sermon_ids' => [233]],
        ]));
    }

    #[Test]
    public function it_rejects_unknown_id_bearing_metadata(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('oos_item_id');

        (new HistoricProcessingMetadataSerializer)->serialize([
            'oos_item_id' => 42,
        ]);
    }

    #[Test]
    public function it_rejects_nested_local_identities(): void
    {
        $this->expectException(RuntimeException::class);

        (new HistoricProcessingMetadataSerializer)->serialize([
            'service_structure' => [
                'sections' => [['owner_id' => 42]],
            ],
        ]);
    }

    /**
     * Every pilot run failed portable inventory on this one field: the aligner
     * writes `oos_item_id` onto each structure section, and the guard correctly
     * refused to carry a local primary key. The section itself is portable, so
     * the identity is dropped and the rest travels.
     */
    #[Test]
    public function it_drops_the_local_oos_item_identity_from_structure_sections(): void
    {
        $result = (new HistoricProcessingMetadataSerializer)->serialize([
            'service_structure' => [
                'model' => 'sol',
                'sections' => [[
                    'type' => 'sermon',
                    'title' => 'Opening pastoral reflection',
                    'oos_item_id' => 4211,
                    'start_time' => 0,
                    'end_time' => 367.998,
                ]],
            ],
        ]);

        $this->assertArrayNotHasKey('oos_item_id', $result['service_structure']['sections'][0]);
        $this->assertSame('sermon', $result['service_structure']['sections'][0]['type']);
        $this->assertSame(367.998, $result['service_structure']['sections'][0]['end_time']);
        $this->assertSame('sol', $result['service_structure']['model']);
    }

    #[Test]
    public function it_still_rejects_an_unknown_structure_identity(): void
    {
        $this->expectException(RuntimeException::class);

        (new HistoricProcessingMetadataSerializer)->serialize([
            'service_structure' => [
                'sections' => [['church_service_id' => 515]],
            ],
        ]);
    }

    #[Test]
    public function it_rejects_absolute_paths(): void
    {
        $this->expectException(RuntimeException::class);

        (new HistoricProcessingMetadataSerializer)->serialize([
            'service_transcript_path' => '/tmp/local-transcript.json',
        ]);
    }

    /**
     * F44: the curated facts must survive the bundle boundary. `occasion` has no
     * column on any model, so this block is the only thing that carries it to the
     * destination at all.
     */
    #[Test]
    public function it_carries_curated_editorial_facts_into_the_bundle(): void
    {
        $result = (new HistoricProcessingMetadataSerializer)->serialize([
            'historic_import' => [
                'concatenation' => 'none',
                'sources' => [['sha256' => str_repeat('c', 64), 'size' => 99]],
                'editorial_facts' => [
                    'occasion' => 'Harvest Thanksgiving',
                    'title' => 'The God Who Provides',
                    'speaker' => 'Rev. Alan Brown',
                    'scripture_reference' => 'Ruth 2:1-23',
                    'series' => 'Ruth',
                ],
            ],
        ]);

        $this->assertSame([
            'occasion' => 'Harvest Thanksgiving',
            'title' => 'The God Who Provides',
            'speaker' => 'Rev. Alan Brown',
            'scripture_reference' => 'Ruth 2:1-23',
            'series' => 'Ruth',
        ], $result['historic_import']['editorial_facts']);
    }

    #[Test]
    public function it_omits_editorial_facts_that_were_left_undecided(): void
    {
        $result = (new HistoricProcessingMetadataSerializer)->serialize([
            'historic_import' => [
                'concatenation' => 'none',
                'sources' => [['sha256' => str_repeat('d', 64), 'size' => 42]],
                'editorial_facts' => [
                    'occasion' => null,
                    'title' => null,
                    'speaker' => null,
                    'scripture_reference' => null,
                    'series' => null,
                ],
            ],
        ]);

        $this->assertArrayNotHasKey('editorial_facts', $result['historic_import']);
    }

    #[Test]
    public function it_still_rejects_an_editorial_fact_carrying_an_absolute_path(): void
    {
        $this->expectException(RuntimeException::class);

        (new HistoricProcessingMetadataSerializer)->serialize([
            'historic_import' => [
                'editorial_facts' => ['title' => '/Volumes/CBC Drive/leaked.mkv'],
            ],
        ]);
    }
}
