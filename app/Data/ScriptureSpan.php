<?php

declare(strict_types=1);

namespace App\Data;

/**
 * One Bible passage as an inclusive range of verses, each packed as book, chapter and verse
 * (Psalm 23:1 is 19023001).
 */
final readonly class ScriptureSpan
{
    public function __construct(
        public string $reference,
        public int $startVerse,
        public int $endVerse,
    ) {}

    /** The start of the first chapter the passage touches. */
    public function chapterStart(): int
    {
        return intdiv($this->startVerse, 1000) * 1000;
    }

    /** The end of the last chapter the passage touches. */
    public function chapterEnd(): int
    {
        return intdiv($this->endVerse, 1000) * 1000 + 999;
    }

    public function key(): string
    {
        return $this->startVerse.'-'.$this->endVerse;
    }
}
