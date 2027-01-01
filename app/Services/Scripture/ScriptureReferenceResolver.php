<?php

declare(strict_types=1);

namespace App\Services\Scripture;

use App\Data\VerseRange;
use App\Data\ScriptureSpan;
use TechWilk\BibleVerseParser\BiblePassage;
use TechWilk\BibleVerseParser\BiblePassageParser;
use TechWilk\BibleVerseParser\BibleReference;

class ScriptureReferenceResolver
{
    private const int MAX_TYPED_LENGTH = 200;

    public function __construct(
        private readonly BiblePassageParser $parser,
    ) {}

    /** Only filter uncorroborated text guesses. A matching speaker or voice remains evidence. */
    public function isBookOrReference(string $name): bool
    {
        $passage = $this->parse($name)[0] ?? null;
        if ($passage === null) {
            return false;
        }

        $book = $passage->from()->book();

        return in_array(strtolower($name), [strtolower($book->name()), strtolower($book->singularName())], true)
            || preg_match('/[0-9]/', $name) === 1;
    }

    /**
     * Normalize a raw reference string to a canonical form.
     *
     * Returns null if the reference cannot be parsed (unparseable input).
     * The normalized form is used as the cache key for scripture_passages.
     */
    public function normalize(string $reference): ?string
    {
        $passages = $this->parse($reference);

        if ($passages === []) {
            return null;
        }

        // Use the first passage for normalization (single-reference sermons only)
        return (string) $passages[0];
    }

    /**
     * Normalize a raw reference string to a canonical form, preserving every passage.
     *
     * Unlike {@see normalize()}, which returns only the first passage (for use as a
     * single-reference cache key), this joins all parsed passages so multi-part
     * references such as "John 3:16-18, 4:1-2" are kept whole ("John 3:16-18,
     * John 4:1-2"). Returns null if the reference cannot be parsed.
     */
    public function normalizeAll(string $reference): ?string
    {
        $passages = $this->parse($reference);

        if ($passages === []) {
            return null;
        }

        return implode(', ', array_map(static fn (BiblePassage $passage): string => (string) $passage, $passages));
    }

    /**
     * The passages a person plainly typed, or [] when the text is not wholly Bible references.
     *
     * Stricter than the parser, because this decides whether typed words are a reference at all.
     * Each book needs a chapter after it ("Acts" and "1 John" are ordinary search words), and a
     * passage stays in one book. The parser also reads any long number as a packed verse, so
     * "1001001", a song's licence number, would be Genesis 1:1.
     *
     * @return list<ScriptureSpan>
     */
    public function spans(string $text): array
    {
        if (mb_strlen($text) > self::MAX_TYPED_LENGTH || preg_match('/\d{4}/', $text) === 1) {
            return [];
        }

        foreach (preg_split('/[&,;]|\band\b/i', $text) ?: [] as $section) {
            if (preg_match('/[a-z]{2}/i', $section) === 1 && preg_match('/[a-z].*\d/i', $section) !== 1) {
                return [];
            }
        }

        $spans = [];

        foreach ($this->parse($text) as $passage) {
            $from = $passage->from();
            $to = $passage->to();
            $book = $from->book();

            if ($book->positionInCanon() !== $to->book()->positionInCanon() || $from->verse() < 1 || $to->verse() < 1) {
                return [];
            }

            $reference = (string) $passage;

            // A whole book is written as its name alone, which would not read back as a reference.
            if ($from->chapter() === 1 && $from->verse() === 1 && $to->chapter() === $book->lastChapter()
                && $to->verse() === $book->versesInChapter($to->chapter())) {
                $reference = $book->name().($to->chapter() === 1 ? ' 1:1-'.$to->verse() : ' 1-'.$to->chapter());
            }

            $span = new ScriptureSpan($reference, $from->integerNotationCanonOrder(), $to->integerNotationCanonOrder());
            $spans[$span->key()] ??= $span;
        }

        return array_values($spans);
    }

    /**
     * Whether two references parse and cover exactly the same overall verse
     * span — i.e. they are formatting variants of one reference.
     *
     * Stricter than referencesAgree(): agreement accepts one reference nesting
     * inside the other, which would wrongly bless a corrupted rendering that
     * happens to parse (api.bible renders "Matthew 1:1-2:1" as "Matthew
     * 1:1-21", a valid reference nested inside the true span). An unparseable
     * side never matches.
     */
    public function referencesRenderSameSpan(string $left, string $right): bool
    {
        $leftSpans = $this->verseSpans($left);
        $rightSpans = $this->verseSpans($right);

        if ($leftSpans === [] || $rightSpans === []) {
            return false;
        }

        return $this->envelope($leftSpans) === $this->envelope($rightSpans);
    }

    /**
     * Whether two references name the same reading, allowing subrange forms.
     *
     * A transcript-derived reference often subdivides the planned passage
     * ("Luke 18:31-33, 35-43" heard against a planned "Luke 18:31-43"), and
     * strict string comparison flags that as a conflict. Two references agree
     * when (a) every passage on each side overlaps at least one passage on the
     * other, so no passage is read in isolation, and (b) one side's overall
     * span contains the other's. Requirement (b) accepts the same reading split
     * at different points ("John 3:1-10, 11-20" vs "John 3:1-5, 6-20", both
     * cover 1-20) while rejecting a crossing overlap where each side reads
     * beyond the other ("Luke 18:31-43" vs "Luke 18:40-50" share 40-43 but each
     * extends past) — a genuine conflict. An unparseable side never agrees.
     */
    public function referencesAgree(string $left, string $right): bool
    {
        $leftSpans = $this->verseSpans($left);
        $rightSpans = $this->verseSpans($right);

        if ($leftSpans === [] || $rightSpans === []) {
            return false;
        }

        if (! $this->everySpanOverlapsOne($leftSpans, $rightSpans)
            || ! $this->everySpanOverlapsOne($rightSpans, $leftSpans)) {
            return false;
        }

        return $this->oneSpanContainsTheOther($leftSpans, $rightSpans);
    }

    /**
     * Whether every passage of the inner reference lies wholly inside one passage of the outer.
     *
     * A reading often carries more than the sermon expounds ("Jonah 1:17, 2:1-10" read, "Jonah
     * 2:1-10" preached), which referencesAgree() rejects because the extra passage overlaps
     * nothing on the other side. Containment pairs the sermon with the reading it is drawn from
     * while a sermon reading past the passage still does not. An unparseable side never contains.
     */
    public function referenceContains(string $outer, string $inner): bool
    {
        $outerSpans = $this->verseSpans($outer);
        $innerSpans = $this->verseSpans($inner);

        if ($outerSpans === [] || $innerSpans === []) {
            return false;
        }

        return array_all($innerSpans, static fn (array $span): bool => array_any($outerSpans,
            static fn (array $outerSpan): bool => $outerSpan[0] <= $span[0] && $outerSpan[1] >= $span[1]));
    }

    /**
     * Whether two references share any verses at all — the loosest comparison,
     * for evidence ranking rather than gating.
     *
     * A sermon usually expounds a subrange of the passage read (reading
     * "1 Timothy 3:14-4:16", sermon on "4:7-10"), and may also read past it —
     * a crossing overlap referencesAgree() would reject. Ranking the preached
     * text only needs to know the two passages touch; an unparseable side
     * never overlaps.
     */
    public function referencesOverlap(string $left, string $right): bool
    {
        $leftSpans = $this->verseSpans($left);
        $rightSpans = $this->verseSpans($right);

        if ($leftSpans === [] || $rightSpans === []) {
            return false;
        }

        foreach ($leftSpans as [$from, $to]) {
            foreach ($rightSpans as [$otherFrom, $otherTo]) {
                if ($from <= $otherTo && $to >= $otherFrom) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * How a reading stands to the sermon's passage when choosing the sermon's reading:
     * `match` when they agree or the reading holds the whole passage, `partial` when they only
     * share verses, `unrelated` when they share none, and `unknown` when either side is
     * missing or does not parse.
     */
    public function readingRelation(?string $sermonReference, ?string $readingReference): string
    {
        if ($sermonReference === null || $readingReference === null
            || $this->normalizeAll($sermonReference) === null || $this->normalizeAll($readingReference) === null) {
            return 'unknown';
        }

        if ($this->referencesAgree($sermonReference, $readingReference) || $this->referenceContains($readingReference, $sermonReference)) {
            return 'match';
        }

        return $this->referencesOverlap($sermonReference, $readingReference) ? 'partial' : 'unrelated';
    }

    /**
     * Which of the readings before a sermon its media takes. The one matching reading is cut
     * when every reading's relation is known. Several readings are cut together when they are
     * the preached passage read in parts (run 1250, operator 2026-10-07: Job 29, 30 and 31 read
     * around a song and a prayer, "Job 29-31" preached): each lies within the passage without
     * holding it, no two share a verse, and together they read every verse of it
     * ({@see self::readingsCoverPassage()}). Several matches otherwise, an unknown reference, or
     * only a partial overlap leave the choice to review, among the readings that could be the
     * one: every reading but the unrelated. Ensemble composition holds exactly the readings this
     * can cut to their edges, so both stages share one rule.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, string|null>  $readingReferences
     * @return array{selected: list<TKey>, review: bool, could_be_cut: list<TKey>}
     */
    public function sermonReadingMembership(?string $sermonReference, array $readingReferences): array
    {
        $relations = array_map(fn (?string $reading): string => $this->readingRelation($sermonReference, $reading), $readingReferences);
        $matches = array_keys($relations, 'match', true);
        $unknown = in_array('unknown', $relations, true);

        if (count($matches) === 1 && ! $unknown) {
            return ['selected' => $matches, 'review' => false, 'could_be_cut' => $matches];
        }

        $related = array_keys(array_filter($relations, static fn (string $relation): bool => $relation !== 'unrelated'));

        if (! $unknown && $sermonReference !== null
            && $this->readingsCoverPassage($sermonReference, array_map(static fn (int|string $key): string => (string) $readingReferences[$key], $related))) {
            return ['selected' => $related, 'review' => false, 'could_be_cut' => $related];
        }

        $review = count($matches) > 1 || $unknown || in_array('partial', $relations, true);

        return ['selected' => [], 'review' => $review, 'could_be_cut' => $review ? $related : []];
    }

    /**
     * Whether spoken words name a passage of the reference: its book and one of its chapters, as
     * a speaker introduces a reading ("Hebrews chapter 9", "Numbers 21", "First John 3"). Verses
     * alone, or a book without its chapter, name no passage. The book is matched as transcribed,
     * capitalised: several are ordinary words ("numbers", "job", "acts").
     */
    public function namesPassage(string $text, string $reference): bool
    {
        foreach ($this->parse($reference) as $passage) {
            $book = $passage->from()->book();
            $names = [];

            foreach (array_unique([$book->name(), $book->singularName()]) as $name) {
                $names[] = preg_quote($name, '/');

                if (preg_match('/^([123]) (.+)$/', $name, $numbered) === 1) {
                    $names[] = '(?i:'.['1' => 'first', '2' => 'second', '3' => 'third'][$numbered[1]].') '.preg_quote($numbered[2], '/');
                }
            }

            $chapters = $passage->from()->book()->positionInCanon() === $passage->to()->book()->positionInCanon()
                ? range($passage->from()->chapter(), $passage->to()->chapter())
                : [$passage->from()->chapter()];

            if (preg_match('/\b(?:'.implode('|', $names).')\b[\s,]+(?:(?i:chapter)\s+)?(?:'.implode('|', $chapters).')\b/u', $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether readings are a passage read in parts: at least two, each lying within the passage
     * without holding all of it, no verse read twice, and every verse of the passage read. A
     * chapter break is no gap: Job 29:25 runs on to 30:1.
     *
     * @param  list<string>  $readings
     */
    public function readingsCoverPassage(string $passage, array $readings): bool
    {
        if (count($readings) < 2 || $this->verseOrdinals($passage) === []) {
            return false;
        }

        $parts = [];

        foreach ($readings as $reading) {
            if (! $this->referenceContains($passage, $reading) || $this->referenceContains($reading, $passage)) {
                return false;
            }

            array_push($parts, ...$this->verseOrdinals($reading));
        }

        usort($parts, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        foreach ($parts as $index => [$from]) {
            if ($index > 0 && $from <= $parts[$index - 1][1]) {
                return false;
            }
        }

        return array_all($this->verseOrdinals($passage), static function (array $span) use ($parts): bool {
            $reached = $span[0] - 1;

            foreach ($parts as [$from, $to]) {
                if ($from <= $reached + 1 && $to > $reached) {
                    $reached = $to;
                }
            }

            return $reached >= $span[1];
        });
    }

    /** Adjacent ranges can split a reading at a chapter boundary. Gaps and repeats matter. */
    public function sameContinuousReading(string $single, string $split): bool
    {
        $expected = $this->verseOrdinals($single);
        if (count($expected) !== 1) {
            return false;
        }

        [$next, $last] = $expected[0];
        foreach ($this->verseOrdinals($split) as [$start, $end]) {
            if ($start !== $next || $end < $start) {
                return false;
            }
            $next = $end + 1;
        }

        return $next === $last + 1;
    }

    /**
     * The verses of a reference that names one unbroken run in one book, or null for anything less
     * certain: several parts, part of a verse ("8a"), "ff", a whole book by name alone, or "Jude 1",
     * which could be a verse or a chapter.
     */
    public function continuousRange(string $reference): ?VerseRange
    {
        $reference = trim($reference);
        $passages = $this->parse($reference);
        // The parser drops what it can't read after a verse number. The first digit may be a book's ("1Jn").
        $isPlain = preg_match('/\/|(?<!^)\d(?!v)[a-z]{1,2}\b/i', $reference) === 0;
        $hasNumbers = preg_match('/^\d?\D+\d/', $reference) === 1;

        if (count($passages) !== 1 || ! $isPlain || ! $hasNumbers) {
            return null;
        }

        $isVerseOrChapter = $passages[0]->from()->book()->chaptersInBook() === 1 && preg_match('/^\d?\D+1$/', $reference) === 1;

        return $isVerseOrChapter ? null : VerseRange::of($passages[0]);
    }

    /**
     * Each passage as an inclusive span of verses counted through its book, so the last verse of
     * one chapter and the first of the next are consecutive.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function verseOrdinals(string $reference): array
    {
        $ordinal = static fn (BibleReference $verse): int => $verse->book()->positionInCanon() * 100_000 + VerseRange::count($verse);

        return array_values(array_map(static fn (BiblePassage $passage): array => [$ordinal($passage->from()), $ordinal($passage->to())], $this->parse($reference)));
    }

    /**
     * Whether one reference's overall span [min from, max to] contains the
     * other's. The same reading split at different points still nests; two
     * references that each read past their shared verses (a crossing overlap)
     * do not.
     *
     * @param  non-empty-list<array{0: int, 1: int}>  $leftSpans
     * @param  non-empty-list<array{0: int, 1: int}>  $rightSpans
     */
    private function oneSpanContainsTheOther(array $leftSpans, array $rightSpans): bool
    {
        [$leftFrom, $leftTo] = $this->envelope($leftSpans);
        [$rightFrom, $rightTo] = $this->envelope($rightSpans);

        $leftContainsRight = $leftFrom <= $rightFrom && $leftTo >= $rightTo;
        $rightContainsLeft = $rightFrom <= $leftFrom && $rightTo >= $leftTo;

        return $leftContainsRight || $rightContainsLeft;
    }

    /**
     * The [min from, max to] span covering every passage.
     *
     * @param  non-empty-list<array{0: int, 1: int}>  $spans
     * @return array{0: int, 1: int}
     */
    private function envelope(array $spans): array
    {
        $from = $spans[0][0];
        $to = $spans[0][1];

        foreach ($spans as [$spanFrom, $spanTo]) {
            $from = min($from, $spanFrom);
            $to = max($to, $spanTo);
        }

        return [$from, $to];
    }

    /**
     * How many verses a reference names, or null when it does not parse or a passage crosses
     * chapters (no count is known without each chapter's length). A whole chapter counts its
     * verses ("Psalm 95" is 11).
     */
    public function verseCount(string $reference): ?int
    {
        $spans = $this->verseSpans($reference);

        if ($spans === [] || array_any($spans, static fn (array $span): bool => intdiv($span[0], 1000) !== intdiv($span[1], 1000))) {
            return null;
        }

        return array_sum(array_map(static fn (array $span): int => $span[1] - $span[0] + 1, $spans));
    }

    /**
     * Each passage as an inclusive [from, to] span in the parser's integer
     * notation (book/chapter/verse packed into one comparable integer).
     *
     * @return list<array{0: int, 1: int}>
     */
    private function verseSpans(string $reference): array
    {
        return array_values(array_map(
            static fn (BiblePassage $passage): array => [
                $passage->from()->integerNotationCanonOrder(),
                $passage->to()->integerNotationCanonOrder(),
            ],
            $this->parse($reference)
        ));
    }

    /**
     * @param  list<array{0: int, 1: int}>  $spans
     * @param  list<array{0: int, 1: int}>  $others
     */
    private function everySpanOverlapsOne(array $spans, array $others): bool
    {
        foreach ($spans as [$from, $to]) {
            $overlaps = false;

            foreach ($others as [$otherFrom, $otherTo]) {
                if ($from <= $otherTo && $to >= $otherFrom) {
                    $overlaps = true;

                    break;
                }
            }

            if (! $overlaps) {
                return false;
            }
        }

        return true;
    }

    /**
     * Parse a reference into passages, returning [] when it cannot be parsed.
     *
     * @return array<int, BiblePassage>
     */
    private function parse(string $reference): array
    {
        $reference = trim($reference);

        if ($reference === '') {
            return [];
        }

        try {
            return $this->parser->parse($this->normaliseSingleChapterReferences($reference));
        } catch (\Throwable) {
            return [];
        }

    }

    /**
     * Insert an explicit "1:" chapter for single-chapter book verse references.
     *
     * For single-chapter books (Obadiah, Philemon, 2 John, 3 John, Jude) a bare
     * "Book N" reference means verse N, but the parser reads N as a (non-existent)
     * chapter and rejects it — and reads "Book 1" as the whole book rather than
     * verse 1. Rewriting "Book N" to "Book 1:N" before parsing fixes both, while
     * leaving the verse expression (ranges such as "3-5", "3–5" or "3 to 5", and
     * verse lists) for the parser to normalise.
     *
     * Each separator-delimited section is handled independently, so a single
     * offending part of a multi-part reference (e.g. the "Jude 3" in
     * "John 3:16; Jude 3") is rewritten in place while the rest is preserved.
     */
    private function normaliseSingleChapterReferences(string $reference): string
    {
        // Keep the separators (&, ",", ";", "and") so the reference can be reassembled.
        $tokens = preg_split('/(\s*(?:&|,|;|\band\b)\s*)/i', $reference, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($tokens === false) {
            return $reference;
        }

        // Section tokens are at even indices; captured separators sit between them.
        for ($index = 0; $index < count($tokens); $index += 2) {
            $tokens[$index] = $this->normaliseSingleChapterSection($tokens[$index]);
        }

        return implode('', $tokens);
    }

    /**
     * Rewrite a "Book N" section for a single-chapter book to "Book 1:N".
     *
     * Returns the section unchanged when it is not of that shape, already names a
     * chapter (contains ":"), or the book is not a single-chapter book. Book
     * recognition (including abbreviations) is delegated to the parser, so forms
     * such as "Phlm 6" are handled.
     */
    private function normaliseSingleChapterSection(string $section): string
    {
        $trimmed = trim($section);

        // Split a leading book name from a trailing verse expression that begins
        // with a digit and does not already specify a chapter (no ":").
        if (! preg_match('/^(.+?)\s+(\d[^:]*)$/', $trimmed, $matches)) {
            return $section;
        }

        [, $bookName, $verses] = $matches;

        try {
            $bookPassages = $this->parser->parse($bookName);
        } catch (\Throwable) {
            return $section;
        }

        if ($bookPassages === [] || $bookPassages[0]->from()->book()->chaptersInBook() !== 1) {
            return $section;
        }

        return $bookName.' 1:'.$verses;
    }
}
