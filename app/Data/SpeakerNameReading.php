<?php

declare(strict_types=1);

namespace App\Data;

/**
 * What the extractor read in one document: named speakers with verbatim quotes, or a failure.
 *
 * A mention's quote has already been checked against its passage, so every stored mention is
 * something the document actually says.
 */
final readonly class SpeakerNameReading
{
    /**
     * @param  list<array{name: string, role: string, service_reference: string, organisation: string|null, quote: string, passage: int}>  $mentions
     * @param  array<string, mixed>  $provenance
     */
    public function __construct(
        public string $status,
        public array $mentions = [],
        public ?string $reason = null,
        public array $provenance = [],
    ) {}

    /**
     * @param  array<string, mixed>  $provenance
     */
    public static function failed(string $reason, array $provenance = []): self
    {
        return new self(status: 'failed', reason: $reason, provenance: $provenance);
    }

    public function failedReading(): bool
    {
        return $this->status === 'failed';
    }
}
