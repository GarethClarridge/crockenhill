<?php

declare(strict_types=1);

namespace Tests\Feature\Frontend;

use App\Livewire\Church\Songs\BrowseSongs;
use App\Models\Song;
use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A page link whose class is missing from the built stylesheet goes unstyled or hidden, so this reads
 * the file `npm run build` wrote. Do not name a class here: Tailwind scans tests/ too, and the mention
 * alone would put it in the stylesheet and hide the fault.
 */
class PaginationStylesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_built_stylesheet_has_every_class_the_page_links_use(): void
    {
        $stylesheet = $this->builtStylesheet();
        $classes = $this->pageLinkClasses();

        $missing = array_values(array_filter(
            $classes,
            static fn (string $class): bool => preg_match(
                '/\.'.preg_quote((string) preg_replace('/[^\w-]/', '\\\\$0', $class), '/').'(?![\w\\\\-])/',
                $stylesheet,
            ) !== 1,
        ));

        $this->assertSame([], $missing, 'The built stylesheet lacks classes the page links use. Run `npm run build` if it is out of date.');
    }

    #[Test]
    public function the_page_links_come_from_a_folder_the_production_image_scans(): void
    {
        // The image builds its stylesheet from resources/ alone, so a view in vendor/ passes the
        // test above and still goes unstyled on the live site.
        $this->assertStringStartsWith(
            resource_path('views').DIRECTORY_SEPARATOR,
            View::getFinder()->find('livewire::tailwind'),
        );
    }

    /** @return list<string> */
    private function pageLinkClasses(): array
    {
        Song::factory()->count(49)->create();
        $this->actingAs(User::factory()->create());

        $classes = [];

        // The first, middle and last pages between them show every state of every link.
        $component = Livewire::test(BrowseSongs::class)->set('range', 'all');

        foreach ([1, 2, 3] as $page) {
            $html = $component->call('gotoPage', $page)->html();

            $document = new DOMDocument;
            @$document->loadHTML($html);
            $nodes = (new DOMXPath($document))->query('//nav[@aria-label="Pagination Navigation"]/descendant-or-self::*[@class]');
            $this->assertNotFalse($nodes);
            $this->assertGreaterThan(0, $nodes->length, "Page {$page} shows no page links.");

            foreach ($nodes as $node) {
                if ($node instanceof DOMElement) {
                    array_push($classes, ...(preg_split('/\s+/', trim($node->getAttribute('class'))) ?: []));
                }
            }
        }

        return array_values(array_unique($classes));
    }

    private function builtStylesheet(): string
    {
        $this->assertFileExists(public_path('build/manifest.json'), 'Run `npm run build` first.');

        /** @var array<string, array{file: string}> $manifest */
        $manifest = File::json(public_path('build/manifest.json'));

        return File::get(public_path('build/'.$manifest['resources/css/app.css']['file']));
    }
}
