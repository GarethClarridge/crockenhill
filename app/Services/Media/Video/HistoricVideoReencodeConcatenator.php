<?php

declare(strict_types=1);

namespace App\Services\Media\Video;

/**
 * The historic importer's name for {@see RecordingConcatenator::reencode()}, so that the importer itself
 * need not change. Delete it with the importer.
 */
class HistoricVideoReencodeConcatenator
{
    public function __construct(private readonly RecordingConcatenator $concatenator) {}

    /** @param list<string> $files */
    public function concatenate(array $files, string $outputPath): void
    {
        $this->concatenator->reencode($files, $outputPath);
    }
}
