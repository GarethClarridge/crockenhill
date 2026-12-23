<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Dom\Element;
use Dom\HTMLDocument;
use Livewire\Component;
use Livewire\Features\SupportTesting\Testable;

/**
 * Reads a page's head as a browser does, so a test compares what a visitor sees
 * rather than how the source happens to be escaped.
 */
trait ReadsDocumentHead
{
    /**
     * @return array{title: ?string, description: ?string, canonical: ?string, robots: ?string}
     */
    private function documentHead(string $html): array
    {
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $title = $document->querySelector('head > title')?->textContent;

        return [
            'title' => $title === null ? null : trim($title),
            'description' => $document->querySelector('meta[name="description"]')?->getAttribute('content'),
            'canonical' => $document->querySelector('link[rel="canonical"]')?->getAttribute('href'),
            'robots' => $document->querySelector('meta[name="robots"]')?->getAttribute('content'),
        ];
    }

    /**
     * @return list<string>
     */
    private function scriptBodies(string $html): array
    {
        $bodies = [];

        foreach (HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('script') as $script) {
            if ($script instanceof Element) {
                $bodies[] = trim((string) $script->textContent);
            }
        }

        return $bodies;
    }

    /**
     * Every head the component's last response asked the browser to show.
     *
     * @param  Testable<covariant Component>  $component
     * @return list<array<string, mixed>>
     */
    private function sentHeads(Testable $component): array
    {
        return collect($component->effects['dispatches'] ?? [])
            ->where('name', 'document-head-updated')
            ->pluck('params')
            ->values()
            ->all();
    }
}
