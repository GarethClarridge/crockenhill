<?php

declare(strict_types=1);

namespace Tests\Unit\Services\HistoricMedia;

use App\Services\HistoricMedia\HistoricProcessingResultBundle;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class HistoricProcessingResultBundleTest extends TestCase
{
    #[Test]
    public function it_builds_and_decodes_a_hash_verified_portable_bundle(): void
    {
        $bundles = new HistoricProcessingResultBundle;
        $bundle = $bundles->make(
            str_repeat('a', 64),
            ['git_commit' => str_repeat('b', 40), 'pipeline_version' => 1],
            [$this->service()],
        );

        $decoded = $bundles->decode(json_encode($bundle, JSON_THROW_ON_ERROR));

        $this->assertSame(HistoricProcessingResultBundle::FORMAT, $decoded['format']);
        $this->assertSame($bundle['bundle_hash'], $decoded['bundle_hash']);
    }

    #[Test]
    public function it_rejects_hash_drift(): void
    {
        $bundles = new HistoricProcessingResultBundle;
        $bundle = $bundles->make(str_repeat('a', 64), ['pipeline_version' => 1], [$this->service()]);
        $bundle['services'][0]['date'] = '2026-08-02';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('hash does not match');

        $bundles->validate($bundle);
    }

    #[Test]
    public function it_rejects_duplicate_natural_identities(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Duplicate natural service identity');

        (new HistoricProcessingResultBundle)->make(
            str_repeat('a', 64),
            ['pipeline_version' => 1],
            [$this->service(), $this->service('other-run')],
        );
    }

    #[Test]
    public function it_rejects_local_ids_paths_and_runtime_state(): void
    {
        $service = $this->service();
        $service['media_graph']['sections'][0]['owner_id'] = 42;
        $service['media_graph']['sections'][0]['path'] = '/tmp/output.mp4';
        $service['media_graph']['queue_name'] = 'media';

        $this->expectException(RuntimeException::class);

        (new HistoricProcessingResultBundle)->make(
            str_repeat('a', 64),
            ['pipeline_version' => 1],
            [$service],
        );
    }

    /**
     * Stage C part 4 (12-02): the inventory carries a publication candidate's minted UUID and a talk-type
     * rule's name, but the bundle's own guard read both as local row ids, refusing 727 video sections and
     * every canary run with a song clip. A numeric value under either key is still a row and is refused.
     */
    #[Test]
    public function it_carries_a_minted_candidate_uuid_and_a_rule_name_but_not_row_ids_under_those_keys(): void
    {
        $service = $this->service();
        $service['media_graph']['sections'][0]['metadata'] = [
            'song_video_extraction' => ['candidate_id' => '412cba8f-1929-41fd-8a01-fab2a6bb5915'],
            'talk_type' => ['rule_id' => 'T7-item', 'reasons' => [['rule_id' => null]]],
        ];

        $bundle = (new HistoricProcessingResultBundle)->make(str_repeat('a', 64), ['pipeline_version' => 1], [$service]);

        $this->assertSame('412cba8f-1929-41fd-8a01-fab2a6bb5915', $bundle['services'][0]['media_graph']['sections'][0]['metadata']['song_video_extraction']['candidate_id']);

        foreach ([['song_video_extraction' => ['candidate_id' => 370755]], ['talk_type' => ['rule_id' => 12]]] as $metadata) {
            $service['media_graph']['sections'][0]['metadata'] = $metadata;

            try {
                (new HistoricProcessingResultBundle)->make(str_repeat('a', 64), ['pipeline_version' => 1], [$service]);
                $this->fail('A numeric '.array_key_first($metadata).' identity was carried.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('local database identity', $exception->getMessage());
            }
        }
    }

    /**
     * Stage C part 4 (12-02): the inventory carries a boundary's input files as service-artifact paths
     * (HistoricProcessingResultInventory::portableBoundaryInputs), but the bundle refused `path` there,
     * failing 1,189 video song sections and every canary run with a song. The same key elsewhere in the
     * section's metadata is still unclassified.
     */
    #[Test]
    public function it_carries_a_boundary_input_files_artifact_path_but_not_a_path_elsewhere(): void
    {
        $service = $this->service();
        $service['media_graph']['sections'][0]['metadata'] = ['song_publication_boundary' => ['inputs' => [
            'rms_log' => ['path' => 'service-transcripts/2003-09-28/morning.rms.json', 'status' => 'available'],
        ]]];

        $bundle = (new HistoricProcessingResultBundle)->make(str_repeat('a', 64), ['pipeline_version' => 1], [$service]);

        $this->assertSame('service-transcripts/2003-09-28/morning.rms.json', $bundle['services'][0]['media_graph']['sections'][0]['metadata']['song_publication_boundary']['inputs']['rms_log']['path']);

        $service['media_graph']['sections'][0]['metadata'] = ['song_publication_boundary' => ['evidence' => ['path' => 'service-transcripts/x.json']]];
        $this->expectExceptionMessage('unclassified path field');

        (new HistoricProcessingResultBundle)->make(str_repeat('a', 64), ['pipeline_version' => 1], [$service]);
    }

    /**
     * Stage C part 4 (12-02), from walking every canary and video run with these rules: the bundle refused
     * shapes the inventory and serializer carry on purpose. A run's portable artifact paths (233 video runs),
     * a talk-type classifier's token limit and call count (42 and 40), a thumbnail's selected candidate label
     * (20) and a null identity (5). Each still fails in any other form.
     */
    #[Test]
    public function it_carries_the_portable_shapes_the_inventory_writes_and_nothing_wider(): void
    {
        $service = $this->service();
        $service['media_graph']['metadata'] = ['service_transcript_path' => 'service-transcripts/2003-09-28/morning.json'];
        $service['media_graph']['publications'] = [['publication_key' => 'main', 'thumbnail_metadata' => ['selected_thumbnail_candidate_id' => 'candidate-5']]];
        $service['media_graph']['sections'][0]['metadata'] = [
            'talk_type' => ['versions' => ['max_completion_tokens' => 8000], 'provenance' => ['attempts' => 1]],
            'publication' => ['demoted' => ['previously_published_sermon_id' => null]],
        ];

        $bundle = (new HistoricProcessingResultBundle)->make(str_repeat('a', 64), ['pipeline_version' => 1], [$service]);

        $this->assertSame('candidate-5', $bundle['services'][0]['media_graph']['publications'][0]['thumbnail_metadata']['selected_thumbnail_candidate_id']);

        $refused = [
            'numeric candidate label' => ['publications', [['publication_key' => 'main', 'thumbnail_metadata' => ['selected_thumbnail_candidate_id' => 7]]]],
            'a real sermon id' => ['sections', [['section_key' => 'historic-run:section:1', 'metadata' => ['publication' => ['demoted' => ['previously_published_sermon_id' => 42]]]]]],
            'attempts outside talk-type provenance' => ['sections', [['section_key' => 'historic-run:section:1', 'metadata' => ['retry_state' => ['attempts' => 3]]]]],
            'a transcript path elsewhere' => ['sections', [['section_key' => 'historic-run:section:1', 'metadata' => ['service_transcript_path' => 'service-transcripts/x.json']]]],
        ];

        foreach ($refused as $case => [$field, $value]) {
            $candidate = $this->service();
            $candidate['media_graph'][$field] = $value;

            try {
                (new HistoricProcessingResultBundle)->make(str_repeat('a', 64), ['pipeline_version' => 1], [$candidate]);
                $this->fail("The bundle carried {$case}.");
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function it_rejects_an_unclassified_relative_path_field(): void
    {
        $service = $this->service();
        $service['media_graph']['sections'][0]['unexpected_path'] = 'historic/structure.json';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unclassified path field');

        (new HistoricProcessingResultBundle)->make(
            str_repeat('a', 64),
            ['pipeline_version' => 1],
            [$service],
        );
    }

    #[Test]
    public function it_represents_shared_physical_content_once_with_all_logical_roles(): void
    {
        $contentHash = hash('sha256', 'shared media');
        $bundle = (new HistoricProcessingResultBundle)->make(
            str_repeat('a', 64),
            ['pipeline_version' => 1],
            [[
                ...$this->service(),
                'assets' => [
                    [
                        'role' => 'run_audio_file_path',
                        'path' => 'historic/batch/full.mp3',
                        'size' => 12,
                        'sha256' => $contentHash,
                    ],
                    [
                        'role' => 'publication:main:audio_file_path',
                        'path' => 'historic/batch/sermon.mp3',
                        'size' => 12,
                        'sha256' => $contentHash,
                    ],
                ],
            ]],
        );

        $assets = $bundle['services'][0]['assets'];

        $this->assertCount(1, $assets);
        $this->assertSame([
            'publication:main:audio_file_path',
            'run_audio_file_path',
        ], $assets[0]['roles']);
        $this->assertSame('unknown', $assets[0]['kind']);
    }

    /** @return array<string, mixed> */
    private function service(string $processingKey = 'historic-run'): array
    {
        return [
            'date' => '2026-08-01',
            'service' => 'morning',
            'source_manifest_hash' => str_repeat('c', 64),
            'evidence_set_hash' => str_repeat('d', 64),
            'pre_review_hash' => str_repeat('e', 64),
            'media_graph' => [
                'processing_key' => $processingKey,
                'sections' => [['section_key' => "{$processingKey}:section:1"]],
            ],
            'livestream_source_revision' => [
                'source_key' => "{$processingKey}|v1",
                'revision_hash' => str_repeat('f', 64),
                'assertions' => [],
            ],
            'assets' => [
                [
                    'role' => 'main_video',
                    'path' => 'historic/batch/main.mp4',
                    'size' => 123,
                    'sha256' => str_repeat('1', 64),
                ],
            ],
        ];
    }
}
