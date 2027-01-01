<?php

declare(strict_types=1);

namespace App\Data;

/** What the model suggested for one song, after every reference has been checked. */
final readonly class SongScriptureSuggestions
{
    /**
     * @param  list<array{span: ScriptureSpan, confidence: float}>  $accepted
     * @param  list<array{reference: string, reason: string}>  $rejected
     */
    public function __construct(
        public array $accepted,
        public array $rejected,
        public string $lyricsHash,
        public string $model,
    ) {}
}
