<?php

declare(strict_types=1);

namespace App\Data;

use App\Services\Scripture\ScriptureReferenceResolver;
use TechWilk\BibleVerseParser\BiblePassage;
use TechWilk\BibleVerseParser\BibleReference;
use TechWilk\BibleVerseParser\Book;

/**
 * An unbroken run of verses in one book, never reversed or empty (#1605).
 *
 * Verses are counted through the book by its chapter lengths, so the last verse of one chapter and the
 * first of the next are consecutive. {@see ScriptureReferenceResolver::continuousRange()} reads one.
 */
final readonly class VerseRange
{
    private function __construct(public Book $book, public int $first, public int $last) {}

    /** Null when the last verse comes before the first, or either is not in the book. */
    public static function between(Book $book, int $first, int $last): ?self
    {
        return $first < 1 || $last < $first || $last > array_sum($book->chapterStructure()) ? null : new self($book, $first, $last);
    }

    /** Null when the passage goes from one book to another. */
    public static function of(BiblePassage $passage): ?self
    {
        [$from, $to] = [$passage->from(), $passage->to()];

        return $from->book()->positionInCanon() !== $to->book()->positionInCanon() || $from->verse() < 1 || $to->verse() < 1
            ? null
            : self::between($from->book(), self::count($from), self::count($to));
    }

    /** Which verse of its book this is. */
    public static function count(BibleReference $verse): int
    {
        $before = 0;

        for ($chapter = 1; $chapter < $verse->chapter(); $chapter++) {
            $before += $verse->book()->versesInChapter($chapter);
        }

        return $before + $verse->verse();
    }

    public function isInBookOf(self $other): bool
    {
        return $this->book->positionInCanon() === $other->book->positionInCanon();
    }

    public function covers(self $other): bool
    {
        return $this->isInBookOf($other) && $this->first <= $other->first && $this->last >= $other->last;
    }

    public function equals(self $other): bool
    {
        return $this->covers($other) && $other->covers($this);
    }

    /** As the rota saves passages, such as "Mark 1:40-2:12", or "Mark 2" for all of a chapter. */
    public function __toString(): string
    {
        return (string) new BiblePassage($this->verse($this->first), $this->verse($this->last));
    }

    private function verse(int $count): BibleReference
    {
        $chapter = 1;

        while ($count > $this->book->versesInChapter($chapter)) {
            $count -= $this->book->versesInChapter($chapter++);
        }

        return new BibleReference($this->book, $chapter, $count, '');
    }
}
