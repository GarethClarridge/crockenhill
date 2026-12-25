<?php

declare(strict_types=1);

namespace Tests\Integration\Data;

use App\Data\ApiBiblePassageResult;
use App\Data\PodcastFeedItemReadModel;
use App\Data\SongTitleHygieneReport;
use App\Data\SongTitleMatch;
use App\Data\SpeakerEmbeddingResult;
use App\Enums\SongTitleDefect;
use App\Enums\SongTitleHygieneVerdict;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProcessingResultsDataTest extends TestCase
{
    use RefreshDatabase;

    // ── ApiBiblePassageResult ─────────────────────────────────────────────────

    #[Test]
    public function api_bible_passage_result_stores_all_properties(): void
    {
        $result = new ApiBiblePassageResult(
            passageId: 'JHN.3.16',
            displayReference: 'John 3:16',
            htmlContent: '<p>For God so loved the world...</p>',
            copyright: '© ESV Bible',
            fumsToken: 'token-abc-123',
        );

        $this->assertSame('JHN.3.16', $result->passageId);
        $this->assertSame('John 3:16', $result->displayReference);
        $this->assertSame('<p>For God so loved the world...</p>', $result->htmlContent);
        $this->assertSame('© ESV Bible', $result->copyright);
        $this->assertSame('token-abc-123', $result->fumsToken);
    }

    #[Test]
    public function api_bible_passage_result_supports_null_fums_token(): void
    {
        $result = new ApiBiblePassageResult(
            passageId: 'ROM.8.1',
            displayReference: 'Romans 8:1',
            htmlContent: '<p>There is therefore now no condemnation...</p>',
            copyright: '© ESV',
            fumsToken: null,
        );

        $this->assertNull($result->fumsToken);
    }

    // ── PodcastFeedItemReadModel ───────────────────────────────────────────────

    #[Test]
    public function podcast_feed_item_stores_all_properties(): void
    {
        $item = new PodcastFeedItemReadModel(
            canonicalUrl: 'https://example.com/sermons/42',
            enclosureLength: 10485760,
            enclosureUrl: 'https://cdn.example.com/sermons/42.mp3',
            episodeImageUrl: 'https://cdn.example.com/sermons/42.jpg',
            itunesDuration: '00:45:30',
            podcastSummary: 'A sermon about grace.',
            preacherName: 'Jane Smith',
            publishedAt: '2024-03-10T10:30:00Z',
            sermonId: 42,
            title: 'Amazing Grace',
            transcriptUrl: 'https://example.com/sermons/42/transcript',
        );

        $this->assertSame('https://example.com/sermons/42', $item->canonicalUrl);
        $this->assertSame(10485760, $item->enclosureLength);
        $this->assertSame('https://cdn.example.com/sermons/42.mp3', $item->enclosureUrl);
        $this->assertSame('https://cdn.example.com/sermons/42.jpg', $item->episodeImageUrl);
        $this->assertSame('00:45:30', $item->itunesDuration);
        $this->assertSame('A sermon about grace.', $item->podcastSummary);
        $this->assertSame('Jane Smith', $item->preacherName);
        $this->assertSame('2024-03-10T10:30:00Z', $item->publishedAt);
        $this->assertSame(42, $item->sermonId);
        $this->assertSame('Amazing Grace', $item->title);
        $this->assertSame('https://example.com/sermons/42/transcript', $item->transcriptUrl);
    }

    #[Test]
    public function podcast_feed_item_supports_null_optional_fields(): void
    {
        $item = new PodcastFeedItemReadModel(
            canonicalUrl: 'https://example.com/sermons/1',
            enclosureLength: 1024,
            enclosureUrl: 'https://cdn.example.com/1.mp3',
            episodeImageUrl: null,
            itunesDuration: '00:30:00',
            podcastSummary: 'Summary',
            preacherName: null,
            publishedAt: '2024-01-01T10:00:00Z',
            sermonId: 1,
            title: 'Sermon Title',
            transcriptUrl: null,
        );

        $this->assertNull($item->episodeImageUrl);
        $this->assertNull($item->preacherName);
        $this->assertNull($item->transcriptUrl);
    }

    // ── SpeakerEmbeddingResult ────────────────────────────────────────────────

    #[Test]
    public function speaker_embedding_result_success_factory(): void
    {
        $result = SpeakerEmbeddingResult::success([0.1, 0.2, 0.3], 2.5);

        $this->assertTrue($result->success);
        $this->assertSame([0.1, 0.2, 0.3], $result->embedding);
        $this->assertSame(2.5, $result->durationUsed);
        $this->assertNull($result->errorMessage);
    }

    #[Test]
    public function speaker_embedding_result_failed_factory(): void
    {
        $result = SpeakerEmbeddingResult::failed('Audio too short');

        $this->assertFalse($result->success);
        $this->assertNull($result->embedding);
        $this->assertNull($result->durationUsed);
        $this->assertSame('Audio too short', $result->errorMessage);
    }

    #[Test]
    public function speaker_embedding_result_json_form_keeps_every_key_in_order(): void
    {
        $this->assertSame(
            '{"success":true,"embedding":[0.1,0.2],"durationUsed":2.5,"errorMessage":null,"windowCount":3,"insufficientAudio":false,"audibleShare":0.75}',
            json_encode(SpeakerEmbeddingResult::success([0.1, 0.2], 2.5, 3, 0.75)),
        );
    }

    // ── Song title results ────────────────────────────────────────────────────

    #[Test]
    public function song_title_match_json_form_keeps_every_key_in_order(): void
    {
        $this->assertSame(
            '{"songId":7,"matchType":"fuzzy","confidence":0.9123}',
            json_encode(new SongTitleMatch(7, SongTitleMatch::TYPE_FUZZY, 0.9123)),
        );
    }

    #[Test]
    public function song_title_hygiene_report_json_form_gives_enum_values_in_order(): void
    {
        $report = new SongTitleHygieneReport(SongTitleHygieneVerdict::Clean, [SongTitleDefect::cases()[0]], 'One', 'Two');

        $this->assertSame(
            json_encode([
                'verdict' => SongTitleHygieneVerdict::Clean->value,
                'defects' => [SongTitleDefect::cases()[0]->value],
                'original' => 'One',
                'normalised' => 'Two',
            ]),
            json_encode($report),
        );
    }
}
