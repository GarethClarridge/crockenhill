<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\SermonService;
use App\Models\Sermon;
use App\Services\Public\PodcastFeedService;
use App\Services\Sermon\SermonStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use SimpleXMLElement;
use Tests\TestCase;

class PodcastFeedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Clear cache before each test (including flexible cache created-timestamp keys)
        Cache::forget(PodcastFeedService::cacheKey(SermonService::Morning));
        Cache::forget(PodcastFeedService::cacheKey(SermonService::Evening));
        Cache::flush();

        // Mock SermonStorageService to avoid hitting real S3
        $this->mockStorageService();
    }

    protected function mockStorageService(): MockInterface
    {
        $mock = Mockery::mock(SermonStorageService::class);
        $mock->shouldReceive('getAudioDeliveryUrl')
            ->andReturnUsing(fn (Sermon $sermon) => "https://example.com/sermons/{$sermon->audio_file_path}");
        $mock->shouldReceive('getFileSize')
            ->andReturn(10485760); // 10MB default
        $mock->shouldReceive('getThumbnailUrl')
            ->andReturn(null);
        $mock->shouldReceive('getVideoUrl')
            ->andReturn(null);
        $mock->shouldReceive('clearCachedMetadata')
            ->andReturnNull();

        $this->app->instance(SermonStorageService::class, $mock);

        return $mock;
    }

    protected function mockStorageServiceWithCallCounts(int $audioDeliveryUrlCalls, int $fileSizeCalls): void
    {
        $mock = Mockery::mock(SermonStorageService::class);
        $mock->shouldReceive('getAudioDeliveryUrl')
            ->times($audioDeliveryUrlCalls)
            ->andReturnUsing(fn (Sermon $sermon) => "https://example.com/sermons/{$sermon->audio_file_path}");
        $mock->shouldReceive('getFileSize')
            ->times($fileSizeCalls)
            ->andReturn(10485760);
        $mock->shouldReceive('getThumbnailUrl')
            ->zeroOrMoreTimes()
            ->andReturn(null);
        $mock->shouldReceive('getVideoUrl')
            ->zeroOrMoreTimes()
            ->andReturn(null);
        $mock->shouldReceive('clearCachedMetadata')
            ->zeroOrMoreTimes()
            ->andReturnNull();

        $this->app->instance(SermonStorageService::class, $mock);
    }

    #[Test]
    public function morning_feed_returns_valid_rss(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
            'duration' => 2700, // 45 minutes
        ]);

        $response = $this->get('/christ/talks/morning/feed');

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/rss+xml; charset=UTF-8');

        $content = $response->getContent();
        $this->assertStringContainsString('<rss version="2.0"', $content);
        $this->assertStringContainsString('xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd"', $content);
    }

    #[Test]
    public function evening_feed_returns_valid_rss(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Evening->value,
            'audio_file_path' => 'test.mp3',
        ]);

        $response = $this->get('/christ/talks/evening/feed');

        $response->assertStatus(200);

        $content = $response->getContent();
        $this->assertStringContainsString('Sunday evenings at Crockenhill', $content);
    }

    #[Test]
    public function feeds_announce_their_new_url_to_podcast_directories(): void
    {
        $content = $this->get('/christ/talks/morning/feed')->assertOk()->getContent();

        $this->assertStringContainsString(
            '<itunes:new-feed-url>'.url('/christ/talks/morning/feed').'</itunes:new-feed-url>',
            $content,
        );
        $this->assertSame(1, substr_count($content, '<itunes:new-feed-url>'));
    }

    #[Test]
    public function other_service_feed_returns_404(): void
    {
        $response = $this->get('/christ/talks/other/feed');
        $response->assertStatus(404);
    }

    #[Test]
    public function invalid_service_feed_returns_404(): void
    {
        $response = $this->get('/christ/talks/invalid/feed');
        $response->assertStatus(404);
    }

    #[Test]
    public function feed_excludes_sermons_without_audio(): void
    {
        // Create sermon without audio by inserting directly with null
        $noAudioSermon = Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => null,
            'title' => 'No Audio Sermon',
        ]);

        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'has-audio.mp3',
            'title' => 'Has Audio Sermon',
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        $this->assertStringNotContainsString('No Audio Sermon', $content);
        $this->assertStringContainsString('Has Audio Sermon', $content);
    }

    #[Test]
    public function feed_excludes_sermons_with_empty_audio_path(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => null,
            'title' => 'Empty Audio Path Sermon',
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        $this->assertStringNotContainsString('Empty Audio Path Sermon', $content);
    }

    #[Test]
    public function feed_only_includes_correct_service_type(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'morning.mp3',
            'title' => 'Morning Service Sermon',
        ]);

        Sermon::factory()->create([
            'service' => SermonService::Evening->value,
            'audio_file_path' => 'evening.mp3',
            'title' => 'Evening Service Sermon',
        ]);

        $morningResponse = $this->get('/christ/talks/morning/feed');
        $morningContent = $morningResponse->getContent();

        $this->assertStringContainsString('Morning Service Sermon', $morningContent);
        $this->assertStringNotContainsString('Evening Service Sermon', $morningContent);

        // Clear cache for the next request
        Cache::forget(PodcastFeedService::cacheKey(SermonService::Evening));

        $eveningResponse = $this->get('/christ/talks/evening/feed');
        $eveningContent = $eveningResponse->getContent();

        $this->assertStringContainsString('Evening Service Sermon', $eveningContent);
        $this->assertStringNotContainsString('Morning Service Sermon', $eveningContent);
    }

    #[Test]
    public function feed_formats_duration_correctly(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
            'duration' => 2700, // 45 minutes = 00:45:00
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        $this->assertStringContainsString('<itunes:duration>00:45:00</itunes:duration>', $content);
    }

    #[Test]
    public function feed_formats_long_duration_correctly(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
            'duration' => 5432, // 1:30:32
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        $this->assertStringContainsString('<itunes:duration>01:30:32</itunes:duration>', $content);
    }

    #[Test]
    public function feed_handles_null_duration(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
            'duration' => null,
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        $this->assertStringContainsString('<itunes:duration>00:00:00</itunes:duration>', $content);
    }

    #[Test]
    public function feed_includes_canonical_url(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
            'slug' => 'test-sermon',
            'date' => '2024-06-15',
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        $this->assertStringContainsString('<link>http://localhost/christ/talks/2024/06/test-sermon</link>', $content);
    }

    #[Test]
    public function feed_includes_podcast_summary(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
            'reference' => 'John 3:16',
            'preacher' => 'Mark Drury',
            'series' => 'Gospel of John',
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        $this->assertStringContainsString('A sermon on John 3:16 from Mark Drury as part of our Gospel of John series.', $content);
        $this->assertStringNotContainsString('Only part of this sermon was recorded.', $content);
    }

    #[Test]
    public function feed_discloses_partial_recordings_in_episode_descriptions(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'partial.mp3',
            'reference' => 'John 3:16',
            'preacher' => 'Mark Drury',
            'series' => 'Gospel of John',
            'partial_recording' => true,
        ]);

        $content = $this->get('/christ/talks/morning/feed')->assertOk()->getContent();
        $summary = 'Only part of this sermon was recorded. A sermon on John 3:16 from Mark Drury as part of our Gospel of John series.';

        $this->assertStringContainsString("<itunes:summary>{$summary}</itunes:summary>", $content);
        $this->assertStringContainsString("<itunes:subtitle>{$summary}</itunes:subtitle>", $content);
        $this->assertStringContainsString("<description>{$summary}</description>", $content);
    }

    /**
     * Read as a podcast app reads it: what matters is the text once the XML is parsed, not how the
     * source is escaped.
     */
    #[Test]
    #[DataProvider('titlesNeedingEscaping')]
    public function podcast_apps_read_titles_and_descriptions_as_they_were_written(string $text, string $expected): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
            'title' => $text,
            'reference' => 'John 3:16',
            'preacher' => "Sean O'Brien",
            'series' => $text,
        ]);

        $item = $this->parsedFeedItem();
        $itunes = $item->children('http://www.itunes.com/dtds/podcast-1.0.dtd');
        $summary = "A sermon on John 3:16 from Sean O'Brien as part of our {$expected} series.";

        $this->assertSame($expected, (string) $item->title);
        $this->assertSame($expected, (string) $itunes->title);
        $this->assertSame($summary, (string) $item->description);
        $this->assertSame($summary, (string) $itunes->summary);
        $this->assertSame($summary, (string) $itunes->subtitle);
        $this->assertSame("Sean O'Brien", (string) $item->children('https://podcastindex.org/namespace/1.0')->person);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function titlesNeedingEscaping(): array
    {
        return [
            'apostrophe' => ["God's promise", "God's promise"],
            'quotation marks' => ['"I am" and “I will”', '"I am" and “I will”'],
            'ampersand' => ['Law & grace', 'Law & grace'],
            'less-than and greater-than signs' => ['Me < him > <b>all</b>', 'Me < him > <b>all</b>'],
            'end of a CDATA section' => ['Before ]]> after', 'Before ]]> after'],
            'text that already looks like a code' => ['The &amp; sign', 'The &amp; sign'],
            'characters XML does not allow' => ["God's\x0Bpromise\x00 to\u{FFFE}us", "God's promise  to us"],
            'accents and dashes' => ['Noël – ½ told', 'Noël – ½ told'],
        ];
    }

    private function parsedFeedItem(): SimpleXMLElement
    {
        $feed = simplexml_load_string((string) $this->get('/christ/talks/morning/feed')->assertOk()->getContent());

        $this->assertInstanceOf(SimpleXMLElement::class, $feed, 'The feed should be valid XML.');
        $this->assertCount(1, $feed->channel->item);

        return $feed->channel->item[0];
    }

    #[Test]
    public function feed_identifies_the_preacher_as_a_podcast_person(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
            'preacher' => 'Mark Drury',
        ]);

        $response = $this->get('/christ/talks/morning/feed');

        $response->assertOk();
        $this->assertStringContainsString('<podcast:person role="speaker">Mark Drury</podcast:person>', (string) $response->getContent());
    }

    #[Test]
    public function feed_includes_rfc2822_pub_date(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
            'date' => '2024-06-15',
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        // RFC 2822 format: Sat, 15 Jun 2024 00:00:00 +0000
        $this->assertStringContainsString('<pubDate>Sat, 15 Jun 2024 00:00:00 +0000</pubDate>', $content);
    }

    #[Test]
    public function feed_includes_guid_with_prefix(): void
    {
        $sermon = Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        $this->assertStringContainsString("<guid isPermaLink=\"false\">sermon-{$sermon->id}</guid>", $content);
    }

    #[Test]
    public function feed_includes_itunes_metadata(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        $this->assertStringContainsString('<itunes:author>Crockenhill Baptist Church</itunes:author>', $content);
        $this->assertStringContainsString('<itunes:explicit>false</itunes:explicit>', $content);
        $this->assertStringContainsString('<itunes:episodeType>full</itunes:episodeType>', $content);
        $this->assertStringContainsString('<itunes:category text="Religion &amp; Spirituality">', $content);
        // Podcast 2.0 elements
        $this->assertStringContainsString('xmlns:podcast="https://podcastindex.org/namespace/1.0"', $content);
        $this->assertStringContainsString('<podcast:locked>no</podcast:locked>', $content);
        $this->assertStringContainsString('<podcast:guid>', $content);
    }

    #[Test]
    public function feed_includes_atom_self_link(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        $this->assertStringContainsString('xmlns:atom="http://www.w3.org/2005/Atom"', $content);
        $this->assertStringContainsString('<atom:link href="http://localhost/christ/talks/morning/feed" rel="self" type="application/rss+xml" />', $content);
    }

    #[Test]
    public function feed_orders_sermons_by_date_descending(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'old.mp3',
            'title' => 'Old Sermon',
            'date' => '2024-01-01',
        ]);

        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'new.mp3',
            'title' => 'New Sermon',
            'date' => '2024-06-01',
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        // New sermon should appear before old sermon
        $newPosition = strpos($content, 'New Sermon');
        $oldPosition = strpos($content, 'Old Sermon');

        $this->assertLessThan($oldPosition, $newPosition);
    }

    #[Test]
    public function feed_respects_items_limit(): void
    {
        // Create more sermons than the default limit
        config(['podcast.items_limit' => 5]);

        for ($i = 1; $i <= 10; $i++) {
            Sermon::factory()->create([
                'service' => SermonService::Morning->value,
                'audio_file_path' => "sermon-{$i}.mp3",
                'title' => "Sermon Number {$i}",
                'date' => now()->subDays($i),
            ]);
        }

        // Clear cache since we changed config
        Cache::forget(PodcastFeedService::cacheKey(SermonService::Morning));

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        // Count the number of <item> tags
        $itemCount = substr_count($content, '<item>');
        $this->assertEquals(5, $itemCount);
    }

    #[Test]
    public function feed_is_valid_xml(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        // Check XML structure
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $content);
        $this->assertStringContainsString('<rss version="2.0"', $content);
        $this->assertStringContainsString('</rss>', $content);

        // Verify XML is parseable
        $xml = simplexml_load_string($content);
        $this->assertNotFalse($xml, 'Feed should be valid XML');
    }

    #[Test]
    public function feed_handles_empty_database_gracefully(): void
    {
        // Ensure the test is deterministic even if baseline fixtures/seed data exist
        Sermon::query()->delete();
        Cache::forget(PodcastFeedService::cacheKey(SermonService::Morning));

        $response = $this->get('/christ/talks/morning/feed');

        $response->assertStatus(200);

        $content = $response->getContent();

        // Should still contain channel metadata
        $this->assertStringContainsString('<channel>', $content);
        $this->assertStringContainsString('Sunday mornings at Crockenhill', $content);

        // Should not have any items
        $this->assertStringNotContainsString('<item>', $content);
    }

    #[Test]
    public function feed_uses_cache_when_underlying_data_does_not_change(): void
    {
        $this->mockStorageServiceWithCallCounts(audioDeliveryUrlCalls: 1, fileSizeCalls: 1);

        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
            'title' => 'Cached Sermon',
        ]);

        $this->get('/christ/talks/morning/feed')
            ->assertSee('Cached Sermon');

        $this->get('/christ/talks/morning/feed')
            ->assertSee('Cached Sermon');
    }

    #[Test]
    public function feed_route_is_named_correctly(): void
    {
        $this->assertTrue(
            Route::has('podcast.feed'),
            'Podcast feed route should be named "podcast.feed"'
        );
    }

    #[Test]
    #[Group('dedicated')]
    #[Group('cache-headers')]
    public function feed_includes_cache_control_header(): void
    {
        // Validate controller-level cache headers without middleware overrides.
        $this->withoutMiddleware();

        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
        ]);

        $response = $this->get('/christ/talks/morning/feed');

        // Check both directives are present (order may vary)
        $cacheControl = $response->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age='.config('podcast.cache.ttl'), $cacheControl);
    }

    #[Test]
    public function morning_feed_has_correct_title(): void
    {
        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        $this->assertStringContainsString('<title>Sunday mornings at Crockenhill Baptist Church</title>', $content);
    }

    #[Test]
    public function evening_feed_has_correct_title(): void
    {
        $response = $this->get('/christ/talks/evening/feed');
        $content = $response->getContent();

        $this->assertStringContainsString('<title>Sunday evenings at Crockenhill Baptist Church</title>', $content);
    }

    #[Test]
    public function feed_includes_enclosure_with_file_size(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        // Check enclosure has correct attributes
        $this->assertStringContainsString('url="https://example.com/sermons/test.mp3"', $content);
        $this->assertStringContainsString('type="audio/mpeg"', $content);
        $this->assertStringContainsString('length="10485760"', $content); // Mocked 10MB
    }

    #[Test]
    public function feed_includes_episode_image(): void
    {
        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
        ]);

        $response = $this->get('/christ/talks/morning/feed');
        $content = $response->getContent();

        // Episode should have itunes:image (falls back to podcast artwork if no thumbnail)
        $this->assertStringContainsString('<itunes:image href="http://localhost/images/podcast/MorningArtwork.jpg"', $content);
    }

    #[Test]
    public function feed_cache_key_is_versioned_for_dto_schema_changes(): void
    {
        // The cached value serializes PodcastFeedItemReadModel objects; the key
        // version must roll whenever that DTO's shape changes so an old
        // serialized value can never rehydrate with uninitialised properties.
        // If this assertion fails because the DTO changed, bump the version —
        // do not reuse the old key.
        $this->assertSame('podcast_feed_v2_morning', PodcastFeedService::cacheKey(SermonService::Morning));

        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
        ]);

        $this->get('/christ/talks/morning/feed')->assertOk();

        $this->assertTrue(Cache::has(PodcastFeedService::cacheKey(SermonService::Morning)));
    }

    #[Test]
    public function http_freshness_follows_the_configured_origin_fresh_ttl(): void
    {
        $this->withoutMiddleware();
        config(['podcast.cache.ttl' => 120]);

        Sermon::factory()->create([
            'service' => SermonService::Morning->value,
            'audio_file_path' => 'test.mp3',
        ]);

        $response = $this->get('/christ/talks/morning/feed');

        $this->assertStringContainsString(
            'max-age=120',
            (string) $response->headers->get('Cache-Control'),
            'expected the Cache-Control max-age to follow the configured origin fresh TTL',
        );
    }
}
