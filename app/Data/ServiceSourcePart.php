<?php

declare(strict_types=1);

namespace App\Data;

/**
 * One recording that is part of a service, in the order it was played: side A
 * and side B of a cassette, or a stream restarted mid-service. The expected
 * size and sha256 bind the part to the file its membership was approved for.
 */
final readonly class ServiceSourcePart
{
    public function __construct(
        public int $ordinal,
        public string $sourceKey,
        public string $absolutePath,
        public string $sha256,
        public int $bytes,
    ) {}
}
