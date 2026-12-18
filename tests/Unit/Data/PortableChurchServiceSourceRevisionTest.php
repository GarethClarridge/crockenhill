<?php

declare(strict_types=1);

namespace Tests\Unit\Data;

use App\Data\ChurchServiceSourceRevision;
use App\Data\PortableChurchServiceSourceRevision;
use App\Enums\ChurchServiceSource;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PortableChurchServiceSourceRevisionTest extends TestCase
{
    #[Test]
    public function a_verified_revision_retains_its_original_identity_after_remapping(): void
    {
        $payload = $this->payload();
        $sealed = PortableChurchServiceSourceRevision::seal(ChurchServiceSource::Livestream, $payload);
        $receipt = PortableChurchServiceSourceRevision::verify(ChurchServiceSource::Livestream, $sealed);
        self::assertNotNull($receipt);

        $revision = new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Livestream,
            sourceKey: $payload['source_key'],
            inputHash: $payload['input_hash'],
            assertions: [[
                'assertion_key' => 'a',
                'song_id' => 902,
                'metadata' => [
                    'livestream_processing_id' => 'historic',
                    'livestream_service_section_id' => 818,
                    'livestream_projection' => ['source_segment_keys' => ['historic:segment:2']],
                ],
            ]],
            processingFingerprint: $payload['processing_fingerprint'],
        );

        self::assertSame($payload['revision_hash'], $receipt->hashFor($revision));
    }

    #[Test]
    public function a_receipt_refuses_changed_portable_assertions(): void
    {
        $sealed = PortableChurchServiceSourceRevision::seal(ChurchServiceSource::Livestream, $this->payload());
        $sealed['assertions'][0]['metadata']['livestream_projection']['source_segment_keys'] = ['historic:segment:9'];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('portable revision receipt does not match');
        PortableChurchServiceSourceRevision::verify(ChurchServiceSource::Livestream, $sealed);
    }

    #[Test]
    public function a_receipt_refuses_a_change_during_remapping(): void
    {
        $payload = $this->payload();
        $sealed = PortableChurchServiceSourceRevision::seal(ChurchServiceSource::Livestream, $payload);
        $receipt = PortableChurchServiceSourceRevision::verify(ChurchServiceSource::Livestream, $sealed);
        self::assertNotNull($receipt);
        $revision = new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Livestream,
            sourceKey: $payload['source_key'],
            inputHash: $payload['input_hash'],
            assertions: [['assertion_key' => 'different']],
            processingFingerprint: $payload['processing_fingerprint'],
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('differs from its verified portable payload');
        $receipt->hashFor($revision);
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'source_key' => 'historic|v1',
            'revision_hash' => str_repeat('a', 64),
            'input_hash' => str_repeat('b', 64),
            'batch_hash' => null,
            'processing_fingerprint' => ['version' => 1],
            'service_content' => null,
            'payload_complete' => true,
            'captured_at' => '2026-12-02T12:00:00Z',
            'assertions' => [[
                'assertion_key' => 'a',
                'metadata' => [
                    'livestream_service_section_key' => 'historic:section:1:proof',
                    'livestream_projection' => ['source_segment_keys' => ['historic:segment:2']],
                ],
            ]],
        ];
    }
}
