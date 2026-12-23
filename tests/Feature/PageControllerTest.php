<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PageArea;
use App\Livewire\Christ\BibleRequestForm;
use App\Models\Page;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PageControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Page::query()
            ->whereIn('slug', ['sermons', 'standard-page', 'free-bible', 'some-page', 'admin-only'])
            ->delete();
    }

    #[Test]
    public function show_page_returns_200_for_valid_area_with_landing_page(): void
    {
        // Use 'sermons' because the section landing routes intentionally take precedence over CMS pages.
        // /sermons is handled dynamically by PageController::showPage.
        Page::factory()->create([
            'area' => PageArea::Sermons,
            'slug' => 'sermons',
        ]);

        $this->assertSame('/sermons', route('pages.show.area', ['area' => 'sermons'], false));

        $response = $this->get('/sermons');

        $response->assertStatus(200);
    }

    #[Test]
    public function show_page_returns_404_for_invalid_area(): void
    {
        // Areas like 'foo' are not in PageArea enum, so PageController::showPage should abort(404)
        $response = $this->get('/foo');

        $response->assertStatus(404);
    }

    #[Test]
    public function show_page_redirects_unauthenticated_guest_for_members_area_landing_page(): void
    {
        // No landing page exists
        $response = $this->get('/members');

        $response->assertRedirect(route('login'));
    }

    #[Test]
    public function show_page_returns_404_when_landing_page_is_missing_for_non_members_area(): void
    {
        // Both christ and community have explicit landing routes in web.php.
        // Let's use 'sermons' area which only has dynamic PageController route for /sermons
        Page::query()->where('area', PageArea::Sermons)->where('slug', 'sermons')->delete();

        $response = $this->get('/sermons');

        $response->assertStatus(404);
    }

    #[Test]
    public function show_resolves_default_view_for_standard_page(): void
    {
        $page = Page::factory()->create([
            'area' => PageArea::Christ,
            'slug' => 'standard-page',
        ]);

        $this->assertSame('/christ/standard-page', route('pages.show.public', [
            'area' => 'christ',
            'slug' => 'standard-page',
        ], false));

        $response = $this->get('/christ/standard-page');

        $response->assertStatus(200);
        $response->assertViewIs('pages.show');
    }

    #[Test]
    public function the_free_bible_page_has_its_own_view_whatever_its_content(): void
    {
        Page::factory()->create([
            'area' => PageArea::Christ,
            'slug' => 'free-bible',
            'heading' => 'Ask us for a Bible',
            'markdown' => 'New words above the form.',
        ]);

        $this->get('/christ/free-bible')
            ->assertOk()
            ->assertViewIs('pages.christ.free-bible')
            ->assertSee('New words above the form.')
            ->assertSeeLivewire(BibleRequestForm::class);
    }

    /**
     * The database matches these to the same page, so they must not lose the form.
     *
     * @return array<string, array{string}>
     */
    public static function otherSpellingsOfTheFreeBibleAddress(): array
    {
        return [
            'capitals in the slug' => ['/christ/Free-Bible'],
            'a capital in the area' => ['/Christ/free-bible'],
            'a trailing space' => ['/christ/free-bible%20'],
        ];
    }

    #[Test]
    #[DataProvider('otherSpellingsOfTheFreeBibleAddress')]
    public function other_spellings_of_the_free_bible_address_keep_the_form(string $address): void
    {
        Page::factory()->create(['area' => PageArea::Christ, 'slug' => 'free-bible']);

        $this->get($address)
            ->assertOk()
            ->assertViewIs('pages.christ.free-bible')
            ->assertSeeLivewire(BibleRequestForm::class);
    }

    #[Test]
    public function a_page_of_the_same_name_in_another_area_is_an_ordinary_page(): void
    {
        Page::factory()->create(['area' => PageArea::Church, 'slug' => 'free-bible']);

        $this->get('/church/free-bible')
            ->assertOk()
            ->assertViewIs('pages.show')
            ->assertDontSeeLivewire(BibleRequestForm::class);
    }

    #[Test]
    public function a_view_file_named_after_a_page_does_not_take_it_over(): void
    {
        $views = storage_path('framework/testing/page-views-'.Str::random(8));
        File::makeDirectory($views.'/pages/christ', 0755, true);
        File::put($views.'/pages/christ/standard-page.blade.php', 'Taken over');
        View::addLocation($views);
        Page::factory()->create(['area' => PageArea::Christ, 'slug' => 'standard-page']);

        try {
            $this->get('/christ/standard-page')->assertOk()->assertViewIs('pages.show');
        } finally {
            File::deleteDirectory($views);
        }
    }

    #[Test]
    public function the_free_bible_address_is_not_found_without_its_page(): void
    {
        $this->get('/christ/free-bible')->assertNotFound();
    }

    #[Test]
    public function show_returns_404_for_non_existent_page(): void
    {
        $response = $this->get('/christ/non-existent');

        $response->assertStatus(404);
    }

    #[Test]
    public function show_returns_404_when_area_and_slug_do_not_match(): void
    {
        Page::factory()->create([
            'area' => PageArea::Church,
            'slug' => 'some-page',
        ]);

        $response = $this->get('/christ/some-page');

        $response->assertStatus(404);
    }

    #[Test]
    public function show_respects_visibility_guard(): void
    {
        $page = Page::factory()->admin()->create([
            'area' => PageArea::Church,
            'slug' => 'admin-only',
        ]);

        $response = $this->get('/church/admin-only');

        // PublicPageVisibilityGuard::enforce returns a 403 (ForbiddenResponse) for admin pages if guest
        $response->assertStatus(403);
    }

    #[Test]
    public function a_visitor_page_does_not_recommend_policies(): void
    {
        Page::factory()->create(['area' => PageArea::Church, 'slug' => 'standard-page']);
        Page::factory()->create(['area' => PageArea::Church, 'slug' => 'ordinary-page', 'admin' => 'no']);
        Page::factory()->create(['area' => PageArea::Church, 'slug' => 'privacy-notice', 'admin' => 'no']);

        $response = $this->get('/church/standard-page')->assertOk();

        $this->assertSame(['ordinary-page'], $response->viewData('links')->pluck('slug')->all());
    }

    #[Test]
    public function a_members_page_still_offers_its_policy_pages(): void
    {
        Page::factory()->create(['area' => PageArea::Members, 'slug' => 'standard-page']);
        Page::factory()->create(['area' => PageArea::Members, 'slug' => 'rota-policy', 'admin' => 'no']);

        $response = $this->actingAs(User::factory()->create())->get('/members/standard-page')->assertOk();
        $this->assertContains('rota-policy', $response->viewData('links')->pluck('slug')->all());
    }
}
