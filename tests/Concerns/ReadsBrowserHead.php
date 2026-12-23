<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Laravel\Dusk\Browser;
use PHPUnit\Framework\Assert;

/**
 * Checks the live document head in a browser test. Dusk's own selectors look only
 * inside the body.
 */
trait ReadsBrowserHead
{
    private function assertHeadBecomes(
        Browser $browser,
        string $title,
        string $description,
        string $canonicalPath,
        string $robots = 'max-image-preview:large',
    ): Browser {
        $fullTitle = $title.' | Crockenhill Baptist Church';

        $browser->waitUntil('document.title === '.json_encode($fullTitle, JSON_THROW_ON_ERROR), 10, "The title never became: {$fullTitle}");

        /** @var array{description: string, canonical: string, robots: string} $head */
        $head = $browser->script(<<<'JS'
            const canonical = new URL(document.querySelector('link[rel="canonical"]').href);

            return {
                description: document.querySelector('meta[name="description"]').content,
                canonical: decodeURIComponent(canonical.pathname + canonical.search),
                robots: document.querySelector('meta[name="robots"]').content,
            };
            JS)[0];

        Assert::assertSame($description, $head['description']);
        Assert::assertSame($canonicalPath, $head['canonical']);
        Assert::assertSame($robots, $head['robots']);

        return $browser;
    }
}
