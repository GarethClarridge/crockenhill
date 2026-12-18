<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\ChurchServiceSourceRecord;

readonly class ChurchServiceSourceIngestionResult
{
    public function __construct(
        public ChurchServiceSourceRecord $sourceRecord,
        public bool $wasCreated,
        /** The revision was recorded but its projection was staged as a proposal instead of written. */
        public bool $staged = false,
    ) {}
}
