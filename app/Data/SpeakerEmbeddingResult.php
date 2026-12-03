<?php

declare(strict_types=1);

namespace App\Data;

use Spatie\LaravelData\Data;

class SpeakerEmbeddingResult extends Data
{
    /**
     * @param  list<float>|null  $embedding
     */
    public function __construct(
        public readonly bool $success,
        public readonly ?array $embedding = null,
        public readonly ?float $durationUsed = null,
        public readonly ?string $errorMessage = null,
        public readonly ?int $windowCount = null,
        public readonly bool $insufficientAudio = false,
        public readonly ?float $audibleShare = null,
    ) {}

    /**
     * @param  list<float>  $embedding
     */
    public static function success(array $embedding, float $durationUsed, ?int $windowCount = null, ?float $audibleShare = null): self
    {
        return new self(
            success: true,
            embedding: $embedding,
            durationUsed: $durationUsed,
            windowCount: $windowCount,
            audibleShare: $audibleShare,
        );
    }

    /**
     * The audio was read but held too little sound to embed: nothing to measure, not a fault.
     */
    public static function insufficientAudio(string $errorMessage): self
    {
        return new self(
            success: false,
            errorMessage: $errorMessage,
            insufficientAudio: true,
        );
    }

    public static function failed(string $errorMessage): self
    {
        return new self(
            success: false,
            errorMessage: $errorMessage,
        );
    }
}
