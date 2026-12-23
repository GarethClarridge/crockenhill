<?php

declare(strict_types=1);

namespace Tests\Feature\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every public request reaches nginx through Caddy, which adds a `Via` header. nginx does not compress
 * those unless `gzip_proxied` allows it, so `gzip on` alone sent the whole site uncompressed until
 * December 2026. The image smoke in deploy.yml checks the same thing against a running nginx.
 */
class ProductionCompressionTest extends TestCase
{
    #[Test]
    public function nginx_compresses_requests_that_arrive_through_caddy(): void
    {
        $this->assertMatchesRegularExpression('/^\s*gzip on;$/m', $this->nginxConfig());
        $this->assertMatchesRegularExpression('/^\s*gzip_proxied any;$/m', $this->nginxConfig());
    }

    #[Test]
    #[DataProvider('compressedTypes')]
    public function nginx_compresses_the_text_the_site_sends(string $type): void
    {
        $this->assertContains($type, $this->gzipTypes());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function compressedTypes(): array
    {
        return [
            'stylesheets' => ['text/css'],
            'scripts' => ['application/javascript'],
            'Livewire responses' => ['application/json'],
            'sitemap' => ['application/xml'],
            'podcast feeds' => ['application/rss+xml'],
        ];
    }

    #[Test]
    public function nginx_leaves_the_processing_status_stream_uncompressed(): void
    {
        $this->assertNotContains('text/event-stream', $this->gzipTypes(), 'Compressing the stream would hold progress updates back.');
    }

    /**
     * @return list<string>
     */
    private function gzipTypes(): array
    {
        $this->assertSame(1, preg_match('/^\s*gzip_types\s+([^;]+);/m', $this->nginxConfig(), $types));

        return preg_split('/\s+/', trim($types[1])) ?: [];
    }

    private function nginxConfig(): string
    {
        return (string) file_get_contents(base_path('docker/production/nginx.conf'));
    }
}
