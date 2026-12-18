<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\ChurchServiceSource;
use App\Support\CanonicalJson;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A verified portable payload retains the source's immutable revision hash.
 * The receipt also covers the exported data after replacing source-local links.
 */
final readonly class PortableChurchServiceSourceRevision
{
    private const int Version = 1;

    /**
     * @param  array<string, mixed>  $payload
     */
    private function __construct(
        private ChurchServiceSource $source,
        private array $payload,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function seal(ChurchServiceSource $source, array $payload): array
    {
        unset($payload['portable_receipt']);

        return [
            ...$payload,
            'portable_receipt' => [
                'version' => self::Version,
                'sha256' => self::digest($source, $payload),
            ],
        ];
    }

    /** @param  array<string, mixed>  $payload */
    public static function verify(ChurchServiceSource $source, array $payload): ?self
    {
        if (! array_key_exists('portable_receipt', $payload)) {
            return null;
        }

        $receipt = $payload['portable_receipt'];
        unset($payload['portable_receipt']);
        $revisionHash = $payload['revision_hash'] ?? null;
        if (! is_array($receipt) || count($receipt) !== 2 || ($receipt['version'] ?? null) !== self::Version
            || ! is_string($receipt['sha256'] ?? null) || ! hash_equals(self::digest($source, $payload), $receipt['sha256'])
            || ! is_string($revisionHash) || preg_match('/\A[a-f0-9]{64}\z/', $revisionHash) !== 1
            || ! is_array($payload['assertions'] ?? null) || ! array_is_list($payload['assertions'])) {
            throw new RuntimeException('Church-service portable revision receipt does not match its payload.');
        }

        return new self($source, $payload);
    }

    public function hashFor(ChurchServiceSourceRevision $revision): string
    {
        $sourceAssertions = array_map(self::expectedAssertion(...), $this->payload['assertions']);
        $installedAssertions = array_map(self::withoutLocalIdentities(...), $revision->assertions);
        if ($this->source !== $revision->source
            || $this->payload['source_key'] !== $revision->sourceKey
            || $this->payload['input_hash'] !== $revision->inputHash
            || $this->payload['batch_hash'] !== $revision->batchHash
            || $this->payload['payload_complete'] !== $revision->payloadComplete
            || CanonicalJson::hash($this->payload['processing_fingerprint']) !== CanonicalJson::hash($revision->processingFingerprint)
            || CanonicalJson::hash($this->payload['service_content']) !== CanonicalJson::hash($revision->serviceContent)
            || CanonicalJson::hash($sourceAssertions) !== CanonicalJson::hash($installedAssertions)) {
            throw new RuntimeException('Remapped church-service revision differs from its verified portable payload.');
        }

        return $this->payload['revision_hash'];
    }

    /**
     * Restore the stable processing identity from its portable representation.
     * The caller resolves a section's destination row separately.
     *
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, mixed>|null
     */
    public static function restoreProcessingIdentity(?array $metadata, ?string $sectionProcessingKey = null): ?array
    {
        $metadata ??= [];
        $processingKey = $metadata['livestream_processing_key'] ?? null;
        $sectionKey = $metadata['livestream_service_section_key'] ?? null;
        unset($metadata['livestream_processing_key'], $metadata['livestream_service_section_key']);
        if (is_string($sectionKey)) {
            $sectionRun = $sectionProcessingKey ?? Str::before($sectionKey, ':section:');
            if ($processingKey !== null && $processingKey !== $sectionRun) {
                throw new RuntimeException('Portable section and processing keys identify different runs.');
            }
            $processingKey = $sectionRun;
        }
        if (is_string($processingKey)) {
            $metadata['livestream_processing_id'] = $processingKey;
        }

        return $metadata === [] ? null : $metadata;
    }

    /**
     * @param  array<string, mixed>  $assertion
     * @return array<string, mixed>
     */
    private static function expectedAssertion(array $assertion): array
    {
        $assertion['metadata'] = self::restoreProcessingIdentity($assertion['metadata'] ?? null);

        return self::withoutLocalIdentities($assertion);
    }

    /**
     * @param  array<string, mixed>  $assertion
     * @return array<string, mixed>
     */
    private static function withoutLocalIdentities(array $assertion): array
    {
        unset($assertion['song_id']);
        $metadata = $assertion['metadata'] ?? [];
        unset($metadata['livestream_service_section_id'], $metadata['oos_item_id']);
        $assertion['metadata'] = $metadata === [] ? null : $metadata;

        return $assertion;
    }

    /** @param  array<string, mixed>  $payload */
    private static function digest(ChurchServiceSource $source, array $payload): string
    {
        return CanonicalJson::hash(['version' => self::Version, 'source' => $source->value, 'revision' => $payload]);
    }
}
