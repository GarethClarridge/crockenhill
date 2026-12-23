<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The production image's nginx, PHP and PHP-FPM settings, which no other test loads.
 */
class ProductionWebServerConfigTest extends TestCase
{
    /** @var array<string, string> Header name to the nginx variable suffix for it. */
    private const array SHARED_HEADERS = [
        'X-Frame-Options' => 'x_frame_options',
        'X-Content-Type-Options' => 'x_content_type_options',
        'Referrer-Policy' => 'referrer_policy',
        'Permissions-Policy' => 'permissions_policy',
    ];

    /**
     * nginx drops an add_header whose value is empty, so mapping each header from
     * PHP's own response means PHP responses carry only the application's value.
     */
    #[Test]
    public function nginx_adds_a_security_header_only_when_php_has_not_sent_it(): void
    {
        $nginx = $this->read('docker/production/nginx.conf');

        foreach (self::SHARED_HEADERS as $header => $suffix) {
            $this->assertMatchesRegularExpression(
                '/map\s+\$upstream_http_'.$suffix.'\s+\$default_'.$suffix.'\s*\{\s*\'\'\s+"[^"]+";\s*default\s+\'\';\s*\}/',
                $nginx,
                "No map supplies a default {$header} only when PHP sent none.",
            );

            preg_match_all('/^\s*add_header\s+'.$header.'\s+(.+);$/m', $nginx, $matches);
            $this->assertNotEmpty($matches[1], "nginx never adds {$header}.");

            foreach ($matches[1] as $arguments) {
                $this->assertSame('$default_'.$suffix.' always', $arguments);
            }
        }
    }

    /** A location with any add_header of its own inherits none from the server block. */
    #[Test]
    public function every_location_with_its_own_header_repeats_the_security_headers(): void
    {
        preg_match_all('/^\s*location\s[^\n]*\{\n(.*?)^\s*\}/ms', $this->read('docker/production/nginx.conf'), $matches);

        $overriding = array_filter($matches[1], fn (string $block): bool => str_contains($block, 'add_header'));
        $this->assertNotEmpty($overriding, 'The static asset location should set its own Cache-Control.');

        foreach ($overriding as $block) {
            foreach (array_keys(self::SHARED_HEADERS) as $header) {
                $this->assertStringContainsString("add_header {$header} ", $block);
            }
        }
    }

    #[Test]
    public function php_does_not_announce_its_version(): void
    {
        $settings = parse_ini_file($this->path('docker/production/php.ini'), true, INI_SCANNER_RAW);

        $this->assertIsArray($settings);
        $this->assertSame('Off', $settings['PHP']['expose_php'] ?? null);
    }

    #[Test]
    public function nginx_and_php_fpm_share_a_socket_that_names_no_php_version(): void
    {
        preg_match('/fastcgi_pass\s+unix:(\S+);/', $this->read('docker/production/nginx.conf'), $nginx);
        preg_match('/^listen\s*=\s*(\S+)/m', $this->read('docker/production/php-fpm.conf'), $fpm);

        $this->assertSame('/run/php/php-fpm.sock', $nginx[1] ?? null);
        $this->assertSame($nginx[1], $fpm[1] ?? null);
    }

    private function read(string $path): string
    {
        return (string) file_get_contents($this->path($path));
    }

    private function path(string $path): string
    {
        return dirname(__DIR__, 3).'/'.$path;
    }
}
