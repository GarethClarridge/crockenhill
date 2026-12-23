<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Sermon;
use App\Presenters\SermonViewPresenter;
use App\Services\Media\Thumbnail\ThumbnailSeriesPalette;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SermonThumbnailUXTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    public function test_sermon_card_renders_the_series_portrait_behind_a_live_title(): void
    {
        $sermon = $this->sermonWithPortrait();

        $response = $this->get('/christ/talks');
        $response->assertStatus(200);
        $response->assertSee('thumbnails/test-card.webp', false);
        $response->assertDontSee('thumbnails/test-plain.webp', false);
        $response->assertSee('data-sermon-card-portrait', false);
        // The portrait is decorative; the heading over it provides the card's accessible name.
        $response->assertSee('role="presentation"', false);
        $response->assertSee('Sermon with Portrait', false);
        $response->assertSee('--series-ground: '.ThumbnailSeriesPalette::background($sermon->series), false);
        // The title panel is behind the image, so a failed image only has to remove itself.
        $response->assertSee('onerror="this.remove()"', false);
    }

    /** @param array<string, mixed> $metadata */
    #[DataProvider('cardsWithoutACurrentPortrait')]
    public function test_sermon_card_shows_plain_series_colour_without_a_current_portrait(array $metadata): void
    {
        $sermon = $this->sermonWithPortrait($metadata);

        $response = $this->get('/christ/talks');
        $response->assertStatus(200);
        $response->assertDontSee('data-sermon-card-portrait', false);
        $response->assertDontSee('thumbnails/test-plain.webp', false);
        $response->assertSee('Sermon with Portrait', false);
        $response->assertSee('--series-ground: '.ThumbnailSeriesPalette::background($sermon->series), false);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function cardsWithoutACurrentPortrait(): array
    {
        return [
            'an older layout with the title drawn in' => [['thumbnail_series_key' => null]],
            'drawn in the colour of a previous series' => [['thumbnail_series_key' => 'romans']],
            'no portrait on the picture' => [['composition_mode' => 'flat_fallback']],
            'no card picture' => [['card_thumbnail_path' => null]],
        ];
    }

    /** @param array<string, mixed> $metadata */
    private function sermonWithPortrait(array $metadata = []): Sermon
    {
        Storage::disk('public')->put('thumbnails/test-card.webp', 'fake content');
        Storage::disk('public')->put('thumbnails/test-plain.webp', 'fake content');

        return Sermon::factory()->create([
            'title' => 'Sermon with Portrait',
            'series' => 'The Book of Joshua',
            'date' => '2026-02-19',
            'thumbnail_file_path' => 'thumbnails/test-overlay.webp',
            'thumbnail_metadata' => [
                'plain_thumbnail_path' => 'thumbnails/test-plain.webp',
                'card_thumbnail_path' => 'thumbnails/test-card.webp',
                'composition_mode' => 'layered_subject',
                'thumbnail_series_key' => 'the book of joshua',
                ...$metadata,
            ],
        ]);
    }

    public function test_sermon_card_does_not_render_livestream_badge(): void
    {
        $sermon = Sermon::factory()->create([
            'title' => 'Livestream Sermon',
            'source_type' => 'livestream',
            'date' => '2026-02-19',
        ]);

        $response = $this->get('/christ/talks');
        $response->assertStatus(200);
        $response->assertDontSee('animate-pulse');
    }

    public function test_sermon_page_renders_thumbnail_when_no_video(): void
    {
        $sermon = Sermon::factory()->create([
            'title' => 'Sermon Page Thumbnail',
            'slug' => 'sermon-page-thumbnail',
            'thumbnail_file_path' => 'thumbnails/page.jpg',
            'video_file_path' => null,
            'date' => '2026-02-19',
        ]);

        // Mock the file existence
        Storage::disk('public')->put('thumbnails/page.jpg', 'fake content');

        $response = $this->followingRedirects()->get("/christ/talks/{$sermon->slug}");
        $response->assertStatus(200);
        $response->assertSee(app(SermonViewPresenter::class)->thumbnailUrl($sermon), false);
    }
}
