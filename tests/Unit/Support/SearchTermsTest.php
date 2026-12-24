<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\SearchTerms;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SearchTermsTest extends TestCase
{
    #[Test]
    #[DataProvider('emptySearches')]
    public function it_treats_anything_without_words_as_no_search(mixed $input): void
    {
        $terms = SearchTerms::from($input);

        $this->assertTrue($terms->isEmpty());
        $this->assertSame('', $terms->text());
        $this->assertSame([], $terms->likePatterns());
    }

    /** @return iterable<string, array{mixed}> */
    public static function emptySearches(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'spaces only' => [" \t\u{00A0} "];
        yield 'an array from the address' => [['grace']];
        yield 'a number' => [316];
        yield 'an apostrophe alone' => ["'"];
        yield 'quotation marks around nothing' => ['“ ”'];
    }

    #[Test]
    public function it_splits_on_any_spacing_and_drops_repeats(): void
    {
        $terms = SearchTerms::from("  Amazing\u{00A0}grace \n AMAZING  love ");

        $this->assertSame('Amazing grace love', $terms->text());
        $this->assertSame(['%Amazing%', '%grace%', '%love%'], $terms->likePatterns());
    }

    #[Test]
    public function a_search_for_zero_is_still_a_search(): void
    {
        $terms = SearchTerms::from('0');

        $this->assertFalse($terms->isEmpty());
        $this->assertSame(['%0%'], $terms->likePatterns());
    }

    #[Test]
    public function it_keeps_five_words(): void
    {
        $this->assertSame('one two three four five', SearchTerms::from('one two one three four five six')->text());
    }

    #[Test]
    public function it_reads_one_hundred_characters_and_counts_letters_not_bytes(): void
    {
        $this->assertSame(str_repeat('é', 100), SearchTerms::from(str_repeat('é', 101))->text());
    }

    #[Test]
    public function wildcards_are_searched_for_as_typed(): void
    {
        $this->assertSame(['%100\\%%', '%a\\_b%', '%c\\\\d%'], SearchTerms::from('100% a_b c\\d')->likePatterns());
    }

    #[Test]
    public function either_kind_of_apostrophe_matches_the_other(): void
    {
        $this->assertSame(['%God_s%'], SearchTerms::from("God's")->likePatterns());
        $this->assertSame(['%God_s%'], SearchTerms::from('God’s')->likePatterns());
        $this->assertSame('God’s', SearchTerms::from('God’s')->text());
    }

    #[Test]
    #[DataProvider('quotedSearches')]
    public function quotation_marks_around_words_are_not_searched_for(string $typed): void
    {
        $terms = SearchTerms::from($typed);

        $this->assertSame('Grace alone', $terms->text());
        $this->assertSame(['%Grace%', '%alone%'], $terms->likePatterns());
    }

    /** @return iterable<string, array{string}> */
    public static function quotedSearches(): iterable
    {
        yield 'straight double' => ['"Grace alone"'];
        yield 'straight single' => ["'Grace alone'"];
        yield 'curly double' => ['“Grace alone”'];
        yield 'curly single' => ['‘Grace alone’'];
    }

    #[Test]
    public function an_emoji_becomes_a_character_the_database_can_compare(): void
    {
        $terms = SearchTerms::from('grace🙏');

        $this->assertSame('grace🙏', $terms->text());
        $this->assertSame(["%grace\u{FFFD}%"], $terms->likePatterns());
    }

    #[Test]
    public function broken_text_is_made_readable(): void
    {
        $this->assertTrue(mb_check_encoding(SearchTerms::from("gr\xFFace")->text(), 'UTF-8'));
    }

    #[Test]
    public function cleaning_a_box_that_is_still_being_typed_in_keeps_its_spaces(): void
    {
        $this->assertSame('john ', SearchTerms::clean('john '));
        $this->assertSame(100, mb_strlen(SearchTerms::clean(str_repeat('a', 150))));
        $this->assertSame('', SearchTerms::clean(['john']));
    }

    #[Test]
    public function an_exact_value_is_kept_as_given(): void
    {
        $this->assertSame(' Café – God’s “people” ', SearchTerms::exactValue(' Café – God’s “people” '));
        $this->assertSame('2024', SearchTerms::exactValue(2024));
        $this->assertSame('', SearchTerms::exactValue(''));
    }

    #[Test]
    #[DataProvider('valuesNoColumnCouldHold')]
    public function an_exact_value_no_column_could_hold_is_no_value(mixed $input): void
    {
        $this->assertNull(SearchTerms::exactValue($input));
    }

    /** @return iterable<string, array{mixed}> */
    public static function valuesNoColumnCouldHold(): iterable
    {
        yield 'missing' => [null];
        yield 'emoji' => ['Romans🙏'];
        yield 'broken text' => ["Romans\xFF"];
        yield 'list' => [['Romans']];
    }
}
