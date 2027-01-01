<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Page;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsDocumentHead;
use Tests\TestCase;

class BladeShellRenderingTest extends TestCase
{
    use ReadsDocumentHead;
    use RefreshDatabase;

    private const string AWKWARD_TEXT = 'God\'s love & "mercy" <script>alert(1)</script>';

    // -------------------------------------------------------------------------
    // What a visitor reads in the browser tab, whichever shell wrote the title
    // -------------------------------------------------------------------------

    #[Test]
    public function page_title_shows_special_characters_once(): void
    {
        Page::factory()->create([
            'slug' => 'awkward-title-page',
            'area' => 'church',
            'heading' => self::AWKWARD_TEXT,
            'body' => 'Body content',
        ]);

        $response = $this->get('/church/awkward-title-page');

        $response->assertOk();
        $this->assertTitleReads(self::AWKWARD_TEXT.' | Crockenhill Baptist Church', (string) $response->getContent());
    }

    #[Test]
    public function admin_title_shows_special_characters_once(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'email_verified_at' => now()]);
        $page = Page::factory()->create([
            'slug' => 'awkward-admin-page',
            'area' => 'church',
            'heading' => self::AWKWARD_TEXT,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.pages.edit', $page));

        $response->assertOk();
        $this->assertTitleReads('Edit: '.self::AWKWARD_TEXT.' | Crockenhill Baptist Church', (string) $response->getContent());
    }

    #[Test]
    public function sign_in_title_and_description_show_special_characters_once(): void
    {
        $html = Blade::render(
            "@extends('layouts.main') @section('content') <x-auth.shell :\$heading :description=\"\$heading\">Form</x-auth.shell> @endsection",
            ['heading' => self::AWKWARD_TEXT],
        );

        $this->assertTitleReads(self::AWKWARD_TEXT.' | Crockenhill Baptist Church', $html);
        $this->assertSame(self::AWKWARD_TEXT, $this->documentHead($html)['description']);
    }

    #[Test]
    public function a_page_with_an_empty_heading_still_renders_under_the_site_name(): void
    {
        $html = Blade::render(
            "@extends('layouts.main') @section('content') <x-page.shell heading=\"\" description=\"Something\">Body text</x-page.shell> @endsection",
        );

        $this->assertTitleReads('Crockenhill Baptist Church', $html);
        $this->assertStringContainsString('Body text', $html);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function fixedTitles(): array
    {
        return [
            'home, which already names the church' => ['/', 'Crockenhill Baptist Church | Worshipping God, Strengthening believers, Proclaiming Jesus Christ'],
            'area landing page' => ['/community', 'Community | Crockenhill Baptist Church'],
            'error page' => ['/no-such-page-here', 'Page not found | Crockenhill Baptist Church'],
        ];
    }

    #[Test]
    #[DataProvider('fixedTitles')]
    public function pages_without_a_shell_keep_their_titles(string $path, string $title): void
    {
        $this->assertTitleReads($title, (string) $this->get($path)->getContent());
    }

    /**
     * Laravel escapes a section's inline content as it is stored, so a title sent
     * that way is escaped a second time by the layout. Titles go through the stack.
     */
    #[Test]
    public function no_view_escapes_its_title_before_the_layout_does(): void
    {
        $offenders = [];

        foreach (File::allFiles(resource_path('views')) as $view) {
            // The block form of @push escapes what it prints, just as a section does.
            if (preg_match('/@section\(\s*[\'"]title[\'"]|@push\(\s*[\'"]title[\'"]\s*\)/', $view->getContents()) === 1) {
                $offenders[] = $view->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders);
    }

    private function assertTitleReads(string $expected, string $html): void
    {
        $this->assertSame($expected, $this->documentHead($html)['title']);
        $this->assertNotContains('alert(1)', $this->scriptBodies($html), 'Unsafe text ran as code.');
    }

    // -------------------------------------------------------------------------
    // x-auth.shell
    // -------------------------------------------------------------------------

    #[Test]
    public function auth_shell_pushes_heading_as_page_title(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertSee('<title>Members&#039; log in | Crockenhill Baptist Church</title>', false);
    }

    #[Test]
    public function auth_shell_pushes_description_as_meta_description(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertSee('<meta name="description" content="Log in to the members&#039; area of Crockenhill Baptist Church">', false);
    }

    #[Test]
    public function auth_shell_forgot_password_title_is_correct(): void
    {
        $response = $this->get('/forgot-password');

        $response->assertOk();
        $response->assertSee('<title>Forgot password | Crockenhill Baptist Church</title>', false);
    }

    #[Test]
    public function auth_shell_forgot_password_description_is_correct(): void
    {
        $response = $this->get('/forgot-password');

        $response->assertOk();
        $response->assertSee('<meta name="description" content="Reset your password">', false);
    }

    // -------------------------------------------------------------------------
    // x-page.shell (via pages/show.blade.php)
    // -------------------------------------------------------------------------

    #[Test]
    public function page_shell_pushes_heading_as_page_title(): void
    {
        Page::factory()->create([
            'slug' => 'shell-test-page',
            'area' => 'church',
            'heading' => 'Shell Test Page',
            'body' => 'Body content',
        ]);

        $response = $this->get('/church/shell-test-page');

        $response->assertOk();
        $response->assertSee('<title>Shell Test Page | Crockenhill Baptist Church</title>', false);
    }

    #[Test]
    public function page_shell_pushes_description_as_meta_description(): void
    {
        Page::factory()->create([
            'slug' => 'shell-desc-page',
            'area' => 'church',
            'heading' => 'Shell Desc Page',
            'description' => 'A custom page description for SEO.',
            'body' => 'Body content',
        ]);

        $response = $this->get('/church/shell-desc-page');

        $response->assertOk();
        $response->assertSee('<meta name="description" content="A custom page description for SEO.">', false);
    }

    #[Test]
    public function page_shell_emits_canonical_url(): void
    {
        Page::factory()->create([
            'slug' => 'shell-canonical-page',
            'area' => 'church',
            'heading' => 'Shell Canonical Page',
            'body' => 'Body content',
        ]);

        $response = $this->get('/church/shell-canonical-page');

        $response->assertOk();
        $response->assertSee('<link rel="canonical"', false);
    }

    // -------------------------------------------------------------------------
    // layouts.admin (the layout behind the full-page admin components)
    // -------------------------------------------------------------------------

    #[Test]
    public function admin_layout_pushes_heading_as_page_title(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'email_verified_at' => now()]);

        $response = $this->actingAs($admin)->get('/admin/meetings');

        $response->assertOk();
        $response->assertSee('<title>Meetings | Crockenhill Baptist Church</title>', false);
    }

    #[Test]
    public function layout_preloads_the_vite_built_pattern_asset(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertSee(
            '<link rel="preload" as="image" href="'.Vite::asset('resources/svg/pattern.svg').'">',
            false
        );
        // The unhashed public copy is never referenced by the built CSS; preloading
        // it downloads the pattern twice and logs an unused-preload warning.
        $response->assertDontSee('href="/svg/pattern.svg"', false);
    }

    #[Test]
    public function shells_render_main_content_with_tabindex(): void
    {
        // Auth Shell
        $this->get('/login')->assertSee('id="main-content"', false)->assertSee('tabindex="-1"', false);

        // Page Shell
        Page::factory()->create(['slug' => 'tabindex-test', 'area' => 'church']);
        $this->get('/church/tabindex-test')->assertSee('id="main-content"', false)->assertSee('tabindex="-1"', false);

        // Admin layout
        $admin = User::factory()->create(['is_admin' => true, 'email_verified_at' => now()]);
        $this->actingAs($admin)->get('/admin/meetings')->assertSee('id="main-content"', false)->assertSee('tabindex="-1"', false);
    }
}
