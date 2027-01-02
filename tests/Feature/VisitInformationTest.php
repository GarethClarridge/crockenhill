<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PageArea;
use App\Models\Meeting;
use App\Models\Page;
use Database\Seeders\MeetingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class VisitInformationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function find_us_gives_the_full_address_and_a_plain_directions_link_above_the_page_text(): void
    {
        Page::factory()->create(['area' => PageArea::Church, 'slug' => 'find-us', 'admin' => 'no', 'markdown' => 'Parking and buses.', 'body' => '<p>Parking and buses.</p>']);

        $response = $this->get('/church/find-us')->assertOk()
            ->assertSeeInOrder(['Eynsford Road', 'Kent BR8 8JS', 'Get directions', 'Parking and buses.']);

        $this->assertMatchesRegularExpression(
            '#<a [^>]*href="https://www\.google\.com/maps/dir/\?api=1(&amp;|&)destination=[^"]*BR8\+8JS"\s*>#',
            (string) $response->getContent(),
        );
    }

    #[Test]
    public function other_church_pages_do_not_repeat_the_directions(): void
    {
        Page::factory()->create(['area' => PageArea::Church, 'slug' => 'history', 'admin' => 'no']);

        $this->get('/church/history')->assertOk()->assertDontSee('Get directions');
    }

    #[Test]
    public function sunday_mornings_shows_the_start_time_and_links_its_location_to_find_us(): void
    {
        $this->seed(MeetingSeeder::class);
        $meeting = Meeting::query()->where('slug', 'sunday-mornings')->firstOrFail();
        $page = Page::factory()->create(['area' => PageArea::Community, 'slug' => 'sunday-mornings', 'admin' => 'no']);
        $meeting->update(['page_id' => $page->id]);

        $content = (string) $this->get('/community/sunday-mornings')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<time datetime="10:30">\s*10:30am\s*</time>#', $content);
        $this->assertMatchesRegularExpression('#<a href="/church/find-us"[^>]*>Crockenhill Baptist Church</a>#', $content);
    }
}
