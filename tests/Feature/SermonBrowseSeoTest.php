<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Sermon;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ReadsDocumentHead;
use Tests\TestCase;

/**
 * Wiring smoke tests for sermon archive <head> meta tags.
 *
 * The archive title/description/canonical variant matrix (book, chapter,
 * preacher, series, pagination) is exhaustively covered at the presenter level
 * in Tests\Integration\Presenters\SermonArchiveSeoPresenterTest. These tests
 * only prove the presenter output reaches the rendered <head>: one unfiltered
 * archive case and one filtered case (which also exercises the canonical query
 * string and HTML-escaping through the Blade layer).
 */
class SermonBrowseSeoTest extends TestCase
{
    use ReadsDocumentHead;
    use RefreshDatabase;

    public function test_unfiltered_archive_renders_presenter_seo_in_the_head(): void
    {
        $response = $this->get('/christ/talks');

        $response->assertStatus(200);
        $response->assertSee('<title>Sermons | Crockenhill Baptist Church</title>', false);
        $response->assertSee('<meta name="description" content="Explore the sermon archive at Crockenhill Baptist Church. Watch or listen to Bible teaching from our Sunday services, filtered by scripture, preacher, or series.">', false);
        $response->assertSee('<link rel="canonical" href="http://localhost/christ/talks">', false);
    }

    public function test_filtered_archive_renders_dynamic_presenter_seo_in_the_head(): void
    {
        $response = $this->get('/christ/talks?book=John&chapter=3');

        $response->assertStatus(200);
        $response->assertSee('<title>John 3 | Sermons | Crockenhill Baptist Church</title>', false);
        $response->assertSee('<meta name="description" content="Watch or listen to Bible-based sermons on John 3 from Crockenhill Baptist Church. Explore recent teaching from our morning and evening services.">', false);
        $response->assertSee('<link rel="canonical" href="http://localhost/christ/talks?book=John&amp;chapter=3">', false);
    }

    public function test_individual_sermon_page_renders_canonical_and_title_in_the_head(): void
    {
        $sermon = Sermon::factory()->create([
            'title' => 'The Glory of Christ',
            'preacher' => 'John Owen',
            'slug' => 'the-glory-of-christ',
            'date' => '2024-03-20',
        ]);

        $canonicalUrl = url('/christ/talks/2024/03/the-glory-of-christ');
        $response = $this->get($canonicalUrl);

        $response->assertStatus(200);
        $response->assertSee('<title>The Glory of Christ | John Owen | Crockenhill Baptist Church</title>', false);
        $response->assertSee('<link rel="canonical" href="'.$canonicalUrl.'">', false);
    }

    public function test_a_searched_archive_is_described_but_kept_out_of_search_engines(): void
    {
        $response = $this->get('/christ/talks?'.http_build_query(['q' => ' "grace" &  truth ', 'book' => 'John']))->assertOk();

        $this->assertSame([
            'title' => '"grace" & truth | John | Sermons | Crockenhill Baptist Church',
            'description' => 'Watch or listen to Bible-based sermons matching \'"grace" & truth\' on John from Crockenhill Baptist Church. Explore recent teaching from our morning and evening services.',
            'canonical' => 'http://localhost/christ/talks?book=John',
            'robots' => 'noindex, follow',
        ], $this->documentHead((string) $response->getContent()));
    }

    /**
     * The heading is outside the part of the page that changes, so it would outlive the search.
     */
    public function test_the_page_heading_does_not_mention_the_search(): void
    {
        $html = (string) $this->get('/christ/talks?q=zebra&book=John')->assertOk()->getContent();
        $heading = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('h1');

        $this->assertSame('John | Sermons', trim((string) $heading?->textContent));
    }

    #[DataProvider('awkwardSearches')]
    public function test_an_awkward_search_address_still_opens(string $query): void
    {
        Sermon::factory()->create();

        $this->get('/christ/talks?'.$query)->assertOk();
    }

    /** @return iterable<string, array{string}> */
    public static function awkwardSearches(): iterable
    {
        yield 'emoji' => ['q=%F0%9F%99%8F'];
        yield 'broken text' => ['q=gr%FFace'];
        yield 'list' => ['q[]=grace'];
        yield 'nested list' => ['q[a][b]=grace'];
        yield 'empty' => ['q='];
        yield 'very long' => ['q='.str_repeat('a+', 500)];
    }
}
