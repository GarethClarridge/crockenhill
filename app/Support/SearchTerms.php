<?php

declare(strict_types=1);

namespace App\Support;

use App\Traits\EscapesLikeWildcards;

/**
 * The words of a public search, taken from anything a visitor can put in the box or the address.
 *
 * Every word must match. A search is short on purpose: words past the limits are ignored,
 * and text() returns the words that were used so a page can show them. Quotation marks
 * around words are dropped: there is no phrase search, and titles rarely contain them.
 */
final readonly class SearchTerms
{
    use EscapesLikeWildcards;

    public const int MAX_LENGTH = 100;

    public const int MAX_TERMS = 5;

    /**
     * @param  list<string>  $terms
     */
    private function __construct(private array $terms) {}

    public static function from(mixed $input): self
    {
        $words = preg_split('/\s+/u', self::clean($input), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $terms = [];

        foreach ($words as $word) {
            $word = preg_replace('/^[\'"‘’“”]+|[\'"‘’“”]+$/u', '', $word) ?? $word;

            if ($word === '') {
                continue;
            }

            // Prefixed because PHP turns a numeric key back into an integer.
            $terms['word '.mb_strtolower($word)] ??= $word;
        }

        return new self(array_slice(array_values($terms), 0, self::MAX_TERMS));
    }

    /**
     * Readable text of a bounded length, or nothing at all. Spaces stay as typed, so this is
     * safe to write back to a box somebody is still typing in.
     */
    public static function clean(mixed $input): string
    {
        return is_string($input) ? mb_substr(mb_scrub($input, 'UTF-8'), 0, self::MAX_LENGTH) : '';
    }

    /**
     * The value of a filter that must match a whole column, or null when it is not one value a
     * utf8mb3 column could hold: a list, broken text or an emoji. Nothing is repaired, because a
     * changed value would be a different filter.
     */
    public static function exactValue(mixed $input): ?string
    {
        if (! is_string($input) && ! is_int($input)) {
            return null;
        }

        $value = (string) $input;

        // Broken text makes this false rather than 0.
        return preg_match(self::BEYOND_UTF8MB3, $value) === 0 ? $value : null;
    }

    public function isEmpty(): bool
    {
        return $this->terms === [];
    }

    public function text(): string
    {
        return implode(' ', $this->terms);
    }

    /**
     * One "contains this word" pattern for each word.
     *
     * Straight and curly apostrophes match each other, because phones type the curly one and
     * most titles have the straight one.
     *
     * @return list<string>
     */
    public function likePatterns(): array
    {
        return array_map(
            fn (string $term): string => '%'.str_replace(["'", '‘', '’'], '_', $this->escapeLike($term)).'%',
            $this->terms,
        );
    }

    /**
     * Whether every word is in this text, for lists already in memory. The same rules as
     * likePatterns(): capitals and the kind of apostrophe make no difference.
     */
    public function matches(string $text): bool
    {
        $text = self::comparable($text);

        foreach ($this->terms as $term) {
            if (! str_contains($text, self::comparable($term))) {
                return false;
            }
        }

        return ! $this->isEmpty();
    }

    private static function comparable(string $text): string
    {
        return mb_strtolower(str_replace(['‘', '’'], "'", $text));
    }
}
