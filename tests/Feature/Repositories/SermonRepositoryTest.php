<?php

declare(strict_types=1);

namespace Tests\Feature\Repositories;

use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\TalkType;
use App\Models\Preacher;
use App\Models\ScripturePassage;
use App\Models\Sermon;
use App\Models\SermonScriptureFilter;
use App\Services\Public\SermonRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SermonRepositoryTest extends TestCase
{
    use RefreshDatabase;

    private SermonRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        SermonScriptureFilter::query()->delete();
        Sermon::query()->delete();
        Preacher::query()->delete();

        $this->repository = app(SermonRepository::class);
        Cache::flush();
    }

    // ── Series Retrieval ─────────────────────────────────────────────────────

    #[Test]
    public function it_returns_sermons_for_a_specific_series(): void
    {
        Sermon::factory()->create(['series' => 'Study in Romans', 'content_type' => TalkType::Sermon, 'reference' => null]);
        Sermon::factory()->create(['series' => 'Study in John', 'content_type' => TalkType::Sermon, 'reference' => null]);

        $result = $this->repository->getSermonsBySeries('Study in Romans');

        $this->assertCount(1, $result);
        $this->assertEquals('Study in Romans', $result->first()->series);
    }

    #[Test]
    public function it_returns_sermons_for_a_series_ordered_by_date_descending(): void
    {
        Sermon::factory()->create([
            'series' => 'Study in Romans',
            'date' => '2024-01-01',
            'content_type' => TalkType::Sermon,
            'reference' => null,
        ]);
        Sermon::factory()->create([
            'series' => 'Study in Romans',
            'date' => '2024-01-15',
            'content_type' => TalkType::Sermon,
            'reference' => null,
        ]);

        $result = $this->repository->getSermonsBySeries('Study in Romans');

        $this->assertCount(2, $result);
        $this->assertEquals('2024-01-15', $result->first()->date->format('Y-m-d'));
        $this->assertEquals('2024-01-01', $result->last()->date->format('Y-m-d'));
    }

    #[Test]
    public function it_returns_unique_series_names_sorted_alphabetically(): void
    {
        Sermon::factory()->create(['series' => 'Romans Study', 'content_type' => TalkType::Sermon, 'reference' => null]);
        Sermon::factory()->create(['series' => 'John Study', 'content_type' => TalkType::Sermon, 'reference' => null]);
        Sermon::factory()->create(['series' => 'John Study', 'content_type' => TalkType::Sermon, 'reference' => null]);
        Sermon::factory()->create(['series' => 'Acts Study', 'content_type' => TalkType::Sermon, 'reference' => null]);

        $result = $this->repository->getExistingSeries();

        $this->assertCount(3, $result);
        $this->assertEquals(['Acts Study', 'John Study', 'Romans Study'], $result);
    }

    #[Test]
    public function it_filters_out_null_and_empty_series_names(): void
    {
        Sermon::factory()->create(['series' => 'Valid Series', 'content_type' => TalkType::Sermon, 'reference' => null]);
        Sermon::factory()->create(['series' => null]);
        Sermon::factory()->create(['series' => '']);

        $result = $this->repository->getExistingSeries();

        $this->assertCount(1, $result);
        $this->assertEquals(['Valid Series'], $result);
    }

    #[Test]
    public function it_excludes_childrens_talks_from_series_retrieval(): void
    {
        Sermon::factory()->create(['series' => 'Sermon Series', 'content_type' => TalkType::Sermon, 'reference' => null]);
        Sermon::factory()->create(['series' => 'Children Series', 'content_type' => TalkType::ChildrensTalk, 'reference' => null]);

        $result = $this->repository->getExistingSeries();

        $this->assertContains('Sermon Series', $result);
        $this->assertNotContains('Children Series', $result);
    }

    #[Test]
    public function it_returns_no_series_when_the_database_query_fails(): void
    {
        $connection = DB::connection();
        $prefix = $connection->getTablePrefix();
        $connection->setTablePrefix('missing_');
        Log::spy();

        try {
            $this->assertSame([], $this->repository->getExistingSeries());
        } finally {
            $connection->setTablePrefix($prefix);
        }

        Log::shouldHaveReceived('warning')->with('Failed to retrieve existing series', Mockery::type('array'))->once();
    }

    #[Test]
    public function it_does_not_hide_an_error_that_is_not_from_the_database(): void
    {
        DB::connection()->beforeExecuting(static function (): never {
            throw new LogicException('A fault in our own code');
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A fault in our own code');

        $this->repository->getExistingSeries();
    }

    // ── Preacher & Service Retrieval ─────────────────────────────────────────

    #[Test]
    public function it_returns_sermons_for_a_specific_preacher(): void
    {
        $preacher = Preacher::factory()->create();
        $otherPreacher = Preacher::factory()->create();

        $preacherSermon = Sermon::factory()->create([
            'preacher_id' => $preacher->id,
            'content_type' => TalkType::Sermon,
            'reference' => null,
        ]);
        Sermon::factory()->create([
            'preacher_id' => $otherPreacher->id,
            'content_type' => TalkType::Sermon,
            'reference' => null,
        ]);

        $result = $this->repository->getSermonsByPreacher($preacher);

        $this->assertCount(1, $result);
        $this->assertEquals($preacherSermon->id, $result->first()->id);
    }

    #[Test]
    public function it_returns_sermons_by_service(): void
    {
        Sermon::factory()->create(['service' => SermonService::Morning, 'content_type' => TalkType::Sermon, 'reference' => null]);
        Sermon::factory()->create(['service' => SermonService::Evening, 'content_type' => TalkType::Sermon, 'reference' => null]);

        $result = $this->repository->getSermonsByService(SermonService::Morning);

        $this->assertCount(1, $result);
        $this->assertEquals(SermonService::Morning, $result->first()->service);
    }

    // ── Scripture Metadata Retrieval ─────────────────────────────────────────

    #[Test]
    public function it_retrieves_scripture_books_without_filters(): void
    {
        SermonScriptureFilter::factory()->create(['bible_book' => 'Genesis']);
        SermonScriptureFilter::factory()->create(['bible_book' => 'Exodus']);
        SermonScriptureFilter::factory()->create(['bible_book' => 'Genesis']);

        $books = $this->repository->getScriptureBooks();

        $this->assertCount(2, $books);
        $this->assertContains('Genesis', $books);
        $this->assertContains('Exodus', $books);
    }

    #[Test]
    public function it_retrieves_scripture_books_with_preacher_filter(): void
    {
        $preacher = Preacher::factory()->create();
        $sermon = Sermon::factory()->create(['preacher_id' => $preacher->id, 'content_type' => TalkType::Sermon, 'reference' => null]);
        SermonScriptureFilter::factory()->create(['sermon_id' => $sermon->id, 'bible_book' => 'John']);

        $otherSermon = Sermon::factory()->create(['preacher_id' => null, 'content_type' => TalkType::Sermon, 'reference' => null]);
        SermonScriptureFilter::factory()->create(['sermon_id' => $otherSermon->id, 'bible_book' => 'Mark']);

        $books = $this->repository->getScriptureBooks($preacher->id);

        $this->assertCount(1, $books);
        $this->assertContains('John', $books);
        $this->assertNotContains('Mark', $books);
    }

    #[Test]
    public function it_retrieves_scripture_books_with_series_filter(): void
    {
        $sermon = Sermon::factory()->create(['series' => 'Gospel', 'content_type' => TalkType::Sermon, 'reference' => null]);
        SermonScriptureFilter::factory()->create(['sermon_id' => $sermon->id, 'bible_book' => 'John']);

        $otherSermon = Sermon::factory()->create(['series' => 'Epistles', 'content_type' => TalkType::Sermon, 'reference' => null]);
        SermonScriptureFilter::factory()->create(['sermon_id' => $otherSermon->id, 'bible_book' => 'Romans']);

        $books = $this->repository->getScriptureBooks(null, 'Gospel');

        $this->assertCount(1, $books);
        $this->assertContains('John', $books);
        $this->assertNotContains('Romans', $books);
    }

    #[Test]
    public function it_retrieves_scripture_chapters_with_filters(): void
    {
        $sermon = Sermon::factory()->create(['series' => 'Gospel', 'content_type' => TalkType::Sermon, 'reference' => null]);
        SermonScriptureFilter::factory()->create(['sermon_id' => $sermon->id, 'bible_book' => 'John', 'bible_chapter' => 1]);
        SermonScriptureFilter::factory()->create(['sermon_id' => $sermon->id, 'bible_book' => 'John', 'bible_chapter' => 3]);

        $otherSermon = Sermon::factory()->create(['series' => 'Epistles', 'content_type' => TalkType::Sermon, 'reference' => null]);
        SermonScriptureFilter::factory()->create(['sermon_id' => $otherSermon->id, 'bible_book' => 'John', 'bible_chapter' => 5]);

        $chapters = $this->repository->getScriptureChapters('John', null, 'Gospel');

        $this->assertCount(2, $chapters);
        $this->assertContains(1, $chapters);
        $this->assertContains(3, $chapters);
        $this->assertNotContains(5, $chapters);
    }

    /**
     * Anybody can put a name in the address, so what it finds must be kept apart from the real list.
     */
    #[Test]
    #[DataProvider('seriesNamesThatMatchNothing')]
    public function a_series_name_that_matches_nothing_does_not_change_the_real_lists(string $unknown): void
    {
        $sermon = Sermon::factory()->create(['series' => 'Paul in Rome', 'content_type' => TalkType::Sermon, 'reference' => null]);
        SermonScriptureFilter::factory()->create(['sermon_id' => $sermon->id, 'bible_book' => 'Acts', 'bible_chapter' => 28]);

        $this->assertSame([], $this->repository->getScriptureBooks(series: $unknown)->all());
        $this->assertSame([], $this->repository->getScriptureChapters('Acts', series: $unknown)->all());

        foreach (['Paul in Rome', null] as $series) {
            $this->assertSame(['Acts'], $this->repository->getScriptureBooks(series: $series)->all());
            $this->assertSame([28], $this->repository->getScriptureChapters('Acts', series: $series)->all());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function seriesNamesThatMatchNothing(): iterable
    {
        yield 'misspelt' => ['Paul in Rome!'];
        yield 'the word used for no series' => ['all'];
    }

    #[Test]
    public function a_book_name_that_matches_nothing_does_not_change_the_real_chapters(): void
    {
        SermonScriptureFilter::factory()->create(['bible_book' => 'Acts', 'bible_chapter' => 28]);

        $this->assertSame([], $this->repository->getScriptureChapters('Acts!')->all());
        $this->assertSame([28], $this->repository->getScriptureChapters('Acts')->all());
    }

    // ── Caching & Invalidation ───────────────────────────────────────────────

    #[Test]
    public function it_caches_preacher_sermon_listing(): void
    {
        $preacher = Preacher::factory()->create();
        Sermon::factory()->create(['preacher_id' => $preacher->id, 'title' => 'Original Title', 'reference' => null]);

        $first = $this->repository->getSermonsByPreacher($preacher);

        // Bypass observers so the cache is not auto-cleared by the update.
        Sermon::query()->where('preacher_id', $preacher->id)->update(['title' => 'Updated Title']);

        $cached = $this->repository->getSermonsByPreacher($preacher);
        $this->assertEquals($first->first()->title, $cached->first()->title, 'Cache should serve the stale result before invalidation');
        $this->assertNotEquals('Updated Title', $cached->first()->title);
    }

    #[Test]
    public function it_caches_series_for_display_sorted_alphabetically(): void
    {
        Sermon::factory()->create(['series' => 'Z Series', 'content_type' => TalkType::Sermon, 'reference' => null]);
        Sermon::factory()->create(['series' => 'A Series', 'content_type' => TalkType::Sermon, 'reference' => null]);

        $result = $this->repository->getSeriesForDisplay();

        $this->assertContains('A Series', $result);
        $this->assertContains('Z Series', $result);
        $this->assertLessThan(
            array_search('Z Series', $result),
            array_search('A Series', $result)
        );

        // Verify the cache is serving the result: a second call without DB changes returns identical data.
        $cached = $this->repository->getSeriesForDisplay();
        $this->assertSame($result, $cached, 'Second call should return the cached series list');
    }

    // ── Public Search ────────────────────────────────────────────────────────

    /**
     * The rule that matters most: a search narrows the public archive and never widens it.
     */
    #[Test]
    #[DataProvider('searchableFields')]
    public function search_never_returns_unreleased_or_other_types(string $field): void
    {
        $matching = $this->attributesMatchingZebraIn($field);
        $published = $this->searchableSermon([...$matching, 'slug' => 'published']);
        $this->searchableSermon([...$matching, 'slug' => 'quarantined', 'publication_state' => SermonPublicationState::Quarantined]);
        $this->searchableSermon([...$matching, 'slug' => 'talk', 'content_type' => TalkType::ChildrensTalk]);
        $this->searchableSermon(['slug' => 'no-match']);

        $this->assertSame([$published->id], $this->search('zebra'));

        // With a filter set as well, sharing that filter must not let them back in.
        foreach (['quarantined', 'talk'] as $slug) {
            Sermon::query()->where('slug', $slug)->update(['preacher_id' => $published->preacher_id, 'series' => $published->series]);
        }

        $this->assertSame([$published->id], $this->repository->publicBrowseQuery(
            preacherId: $published->preacher_id,
            series: $published->series,
            q: 'zebra',
        )->pluck('id')->all());
    }

    /** @return iterable<string, array{string}> */
    public static function searchableFields(): iterable
    {
        yield 'title' => ['title'];
        yield 'preacher as printed' => ['preacher'];
        yield 'series' => ['series'];
        yield 'reference' => ['reference'];
        yield 'shown summary' => ['summary'];
        yield 'preacher profile' => ['preacherProfile.name'];
        yield 'passage as shown' => ['scripturePassage.display_reference'];
        yield 'passage as stored' => ['scripturePassage.normalized_reference'];
    }

    #[Test]
    public function a_match_on_a_hidden_summary_is_not_a_result(): void
    {
        $this->searchableSermon(['summary' => 'About a zebra.', 'show_summary' => false]);

        $this->assertSame([], $this->search('zebra'));
    }

    #[Test]
    public function every_word_must_match_but_not_in_the_same_place(): void
    {
        $both = $this->searchableSermon(['title' => 'A zebra', 'series' => 'Quokka studies']);
        $this->searchableSermon(['title' => 'A zebra']);
        $this->searchableSermon(['series' => 'Quokka studies']);

        $this->assertSame([$both->id], $this->search('quokka ZEBRA'));
        $this->assertSame([], $this->search('zebra quokka aardvark'));
    }

    #[Test]
    public function an_empty_search_returns_the_whole_public_archive_newest_first(): void
    {
        $older = $this->searchableSermon(['date' => '2026-01-04']);
        $newer = $this->searchableSermon(['date' => '2026-01-11']);

        foreach ([null, '', '   '] as $q) {
            $this->assertSame([$newer->id, $older->id], $this->search($q));
        }
    }

    #[Test]
    public function wildcards_match_only_themselves(): void
    {
        $percent = $this->searchableSermon(['title' => 'Give 100% today']);
        $underscore = $this->searchableSermon(['title' => 'The snake_case text']);
        $backslash = $this->searchableSermon(['title' => 'Either\\or']);
        $this->searchableSermon(['title' => 'Give 1000 today']);

        $this->assertSame([$percent->id], $this->search('100%'));
        $this->assertSame([$underscore->id], $this->search('_'));
        $this->assertSame([$backslash->id], $this->search('\\'));
    }

    #[Test]
    public function either_apostrophe_finds_either_apostrophe(): void
    {
        $curly = $this->searchableSermon(['title' => 'God’s zebra', 'date' => '2026-01-04']);
        $straight = $this->searchableSermon(['title' => "God's zebra", 'date' => '2026-01-11']);

        $this->assertSame([$straight->id, $curly->id], $this->search("god's"));
        $this->assertSame([$straight->id, $curly->id], $this->search('god’s'));
    }

    #[Test]
    public function text_the_sermons_table_cannot_hold_finds_nothing_and_does_not_fail(): void
    {
        $this->searchableSermon(['title' => 'A zebra']);

        $this->assertSame([], $this->search('zebra🦓'));
        $this->assertSame([], $this->search('🦓'));
        $this->assertSame([], $this->search("zebra\xFF"));
    }

    /** @return list<int> */
    private function search(?string $q): array
    {
        return array_values($this->repository->publicBrowseQuery(q: $q)->pluck('id')->all());
    }

    /**
     * A sermon whose every searched field is fixed, as the factory fills several at random.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function searchableSermon(array $attributes = []): Sermon
    {
        $attributes += [
            'title' => 'Plain title',
            'preacher' => 'Plain Preacher',
            'preacher_id' => null,
            'series' => 'Plain series',
            'reference' => 'Ruth 1',
            'scripture_passage_id' => null,
            'summary' => 'Plain summary.',
            'show_summary' => true,
        ];
        $sermon = Sermon::factory()->create($attributes);

        // Saving copies the profile's name over the printed one, so a test of either would test both.
        Sermon::query()->whereKey($sermon->id)->update(['preacher' => $attributes['preacher']]);

        return $sermon->refresh();
    }

    /** @return array<string, mixed> */
    private function attributesMatchingZebraIn(string $field): array
    {
        $preacher = Preacher::factory()->create(['name' => $field === 'preacherProfile.name' ? 'Zebra Smith' : 'Plain Preacher']);

        return ['preacher_id' => $preacher->id] + match ($field) {
            'preacherProfile.name' => [],
            'scripturePassage.display_reference' => ['scripture_passage_id' => ScripturePassage::factory()->create([
                'normalized_reference' => 'Ruth 1', 'display_reference' => 'Zebra 1',
            ])->id],
            'scripturePassage.normalized_reference' => ['scripture_passage_id' => ScripturePassage::factory()->create([
                'normalized_reference' => 'Zebra 1', 'display_reference' => 'Ruth 1',
            ])->id],
            default => [$field => 'Zebra Crossing'],
        };
    }
}
