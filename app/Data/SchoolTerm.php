<?php

declare(strict_types=1);

namespace App\Data;

use Carbon\CarbonImmutable;

/**
 * A stretch of the rota named after a school term: from the Sunday before its first school day to the
 * Sunday before the next one starts. It takes in the holidays that follow, so every Sunday is in one.
 */
final readonly class SchoolTerm
{
    /** @param  CarbonImmutable|null  $to  Null until the first day of the term after it is published */
    public function __construct(
        public string $key,
        public string $name,
        public CarbonImmutable $from,
        public ?CarbonImmutable $to,
    ) {}
}
