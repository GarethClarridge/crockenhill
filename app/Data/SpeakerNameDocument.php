<?php

declare(strict_types=1);

namespace App\Data;

/**
 * The parts of one source document that can name a service's speakers (W12 step 3, P9).
 *
 * For a run these are the spoken passages around the talks, never the whole sermon: sermon
 * bodies and readings are full of Peter, Mark, Andrew and John who are not preaching. The
 * input hash covers the passages, the document's identity and the extractor versions, so an
 * unchanged document is never paid for twice.
 */
final readonly class SpeakerNameDocument
{
    /**
     * @param  list<array{label: string, text: string, start: float|null}>  $passages
     * @param  array<string, mixed>  $versions
     * @param  array<string, mixed>  $provenance
     */
    public function __construct(
        public string $sourceType,
        public int $sourceId,
        public ?string $date,
        public ?string $service,
        public array $passages,
        public array $versions = [],
        public array $provenance = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->passages === [];
    }

    public function inputHash(): string
    {
        return hash('sha256', (string) json_encode([
            'source_type' => $this->sourceType,
            'source_id' => $this->sourceId,
            'date' => $this->date,
            'service' => $this->service,
            'passages' => $this->passages,
            'versions' => $this->versions,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    public function characterCount(): int
    {
        return array_sum(array_map(static fn (array $passage): int => mb_strlen($passage['text']), $this->passages));
    }
}
