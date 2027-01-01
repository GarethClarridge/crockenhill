<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PageArea;
use App\Models\Meeting;
use App\Models\Page;
use App\Presenters\RelatedPagePresenter;
use App\Services\Public\SitemapService;
use App\Services\Public\SiteSearchService;
use App\Support\WithdrawnMeetings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WithdrawnMeetingsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, int}>
     */
    public static function oldAddresses(): array
    {
        $permanent = [
            'community/family-talk', 'community/adventurers', 'community/1150', 'community/messy-church',
            'meetings/family-talk/events', 'meetings/adventurers/events', 'meetings/1150/events', 'meetings/messy-church/events',
            'whats-on/1150', 'whats-on/adventurers', 'whatson/1150', 'whatson/adventurers', 'messy-church',
        ];
        $temporary = [
            'community/buzz-club', 'meetings/buzz-club/events', 'buzz-club', 'whats-on/buzz-club', 'whatson/buzzclub',
        ];

        $cases = [];

        foreach ([301 => $permanent, 302 => $temporary] as $status => $addresses) {
            foreach ($addresses as $address) {
                $cases[$address] = [$address, $status];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('oldAddresses')]
    public function an_old_address_reaches_community_in_one_redirect_without_the_records(string $address, int $status): void
    {
        $this->get('/'.$address)->assertStatus($status)->assertRedirect('/community');
    }

    #[Test]
    #[DataProvider('oldAddresses')]
    public function an_old_address_reaches_community_in_one_redirect_while_the_records_remain(string $address, int $status): void
    {
        $this->createWithdrawnRecords();

        $this->get('/'.$address)->assertStatus($status)->assertRedirect('/community');
    }

    #[Test]
    public function withdrawn_meetings_are_not_on_public_lists_while_their_records_remain(): void
    {
        Cache::flush();
        $this->createWithdrawnRecords();
        $kept = Page::factory()->create(['area' => PageArea::Community, 'slug' => 'baby-talk', 'heading' => 'Kept meeting', 'admin' => 'no']);
        Meeting::factory()->create(['page_id' => $kept->id, 'slug' => 'baby-talk']);

        $related = app(RelatedPagePresenter::class)->forVisitors('community', limit: null);
        $this->assertSame(['baby-talk'], $related->pluck('slug')->all());

        $search = app(SiteSearchService::class)->search('meeting', false);
        $this->assertSame(['Kept meeting'], array_column($search->pages, 'name'));

        $sitemap = app(SitemapService::class);
        $sitemap->generate();
        $xml = (string) file_get_contents($sitemap->getFilePath());
        unlink($sitemap->getFilePath());

        $this->assertStringContainsString('/community/baby-talk', $xml);

        foreach (WithdrawnMeetings::slugs() as $slug) {
            $this->assertStringNotContainsString("/community/{$slug}<", $xml);
        }
    }

    #[Test]
    public function the_community_page_names_none_of_them(): void
    {
        $this->createWithdrawnRecords();

        $response = $this->get('/community')->assertOk();

        foreach (['Family Talk', 'Buzz Club', 'Adventurers', '1150', 'Messy Church'] as $name) {
            $response->assertDontSee($name);
        }
    }

    private function createWithdrawnRecords(): void
    {
        foreach (WithdrawnMeetings::slugs() as $slug) {
            $page = Page::factory()->create([
                'area' => PageArea::Community,
                'slug' => $slug,
                'heading' => Str::headline($slug).' meeting',
                'admin' => 'no',
                'navigation' => true,
            ]);
            Meeting::factory()->create(['page_id' => $page->id, 'slug' => $slug]);
        }
    }
}
