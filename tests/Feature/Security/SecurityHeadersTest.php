<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    private const string EXPECTED_PERMISSIONS_POLICY = 'accelerometer=(), autoplay=(self "https://www.youtube.com"), battery=(), bluetooth=(), browsing-topics=(), camera=(), compute-pressure=(), conversion-measurement=(), display-capture=(), document-domain=(), encrypted-media=(self "https://www.youtube.com"), focus-without-user-activation=(), gamepad=(), geolocation=(), gyroscope=(), hid=(), idle-detection=(), interest-cohort=(), join-ad-interest-group=(), keyboard-map=(), local-fonts=(), magnetometer=(), microphone=(), payment=(), publickey-credentials-get=(), run-ad-auction=(), screen-wake-lock=(), serial=(), shared-autofill=(), speaker-selection=(), storage-access=(), sync-script=(), sync-xhr=(), trust-token-redemption=(), usb=(), web-share=(), window-management=(), xr-spatial-tracking=()';

    #[Test]
    public function it_returns_security_headers_on_web_responses(): void
    {
        $response = $this->get('/');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Download-Options', 'noopen');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('X-XSS-Protection', '0');
        $response->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $response->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        $response->assertHeader('X-Permitted-Cross-Domain-Policies', 'none');
        $response->assertHeader('Permissions-Policy', self::EXPECTED_PERMISSIONS_POLICY);
        $response->assertHeader('Content-Security-Policy');
    }

    #[Test]
    public function it_returns_security_headers_on_api_responses(): void
    {
        $response = $this->getJson('/api/sermons');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('X-Download-Options', 'noopen');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('X-XSS-Protection', '0');
        $response->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $response->assertHeader('Cross-Origin-Resource-Policy', 'same-origin');
        $response->assertHeader('X-Permitted-Cross-Domain-Policies', 'none');
        $response->assertHeader('Permissions-Policy', self::EXPECTED_PERMISSIONS_POLICY);
        $response->assertHeader('Content-Security-Policy');
    }

    #[Test]
    public function it_returns_hsts_header_on_secure_requests(): void
    {
        $response = $this->get('https://localhost/');

        $response->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
    }

    #[Test]
    public function it_returns_correct_csp_directives(): void
    {
        $response = $this->get('/');

        $csp = $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("default-src 'self'", $csp);
        $this->assertStringContainsString("script-src 'self' 'unsafe-inline' 'unsafe-eval'", $csp);
        $this->assertStringContainsString("style-src 'self' 'unsafe-inline'", $csp);
        $this->assertStringContainsString("img-src 'self' data:", $csp);
        $this->assertStringContainsString("frame-ancestors 'self'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);
    }

    /** The tracker loads from pkg.api.bible (resources/js/scripture-fums.js) and reports to fums.api.bible. */
    #[Test]
    public function it_lets_the_bible_passage_view_tracker_load_and_report(): void
    {
        $directives = collect(explode('; ', (string) $this->get('/')->headers->get('Content-Security-Policy')))
            ->mapWithKeys(fn (string $directive): array => [strtok($directive, ' ') => explode(' ', $directive)]);

        $this->assertContains('https://pkg.api.bible', $directives['script-src']);
        $this->assertContains('https://fums.api.bible', $directives['connect-src']);
    }

    #[Test]
    public function it_includes_upgrade_insecure_requests_on_secure_requests(): void
    {
        $response = $this->get('https://localhost/');
        $csp = $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString('upgrade-insecure-requests', $csp);
    }

    #[Test]
    public function it_does_not_include_upgrade_insecure_requests_on_insecure_requests(): void
    {
        $response = $this->get('http://localhost/');
        $csp = $response->headers->get('Content-Security-Policy');

        $this->assertStringNotContainsString('upgrade-insecure-requests', $csp);
    }

    #[Test]
    public function it_whitelists_do_spaces_origins_in_csp(): void
    {
        config(['filesystems.disks.do_spaces.endpoint' => 'https://nyc3.digitaloceanspaces.com']);
        config(['filesystems.disks.do_spaces.bucket' => 'my-bucket']);
        config(['filesystems.disks.do_spaces.cdn_endpoint' => 'https://cdn.example.com']);

        $response = $this->get('/');
        $csp = $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString('https://my-bucket.nyc3.digitaloceanspaces.com', $csp);
        $this->assertStringContainsString('https://cdn.example.com', $csp);
    }

    #[Test]
    public function it_does_not_repeat_the_bucket_when_the_endpoint_already_names_it(): void
    {
        config(['filesystems.disks.do_spaces.endpoint' => 'https://my-bucket.nyc3.digitaloceanspaces.com']);
        config(['filesystems.disks.do_spaces.bucket' => 'my-bucket']);
        config(['filesystems.disks.do_spaces.cdn_endpoint' => 'https://cdn.example.com']);

        $response = $this->get('/');
        $csp = $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("media-src 'self' https://my-bucket.nyc3.digitaloceanspaces.com https://cdn.example.com", $csp);
        $this->assertStringNotContainsString('my-bucket.my-bucket', $csp);
    }

    #[Test]
    public function it_adds_local_origins_to_csp_in_local_environment(): void
    {
        $this->app['env'] = 'local';

        $response = $this->get('/');
        $csp = $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString('http://localhost:*', $csp);
        $this->assertStringContainsString('ws://localhost:*', $csp);
        $this->assertStringContainsString("font-src 'self' data: http://localhost:*", $csp);
        $this->assertStringContainsString("img-src 'self' data:", $csp);
        $this->assertStringContainsString('http://localhost:*', $csp);
    }

    #[Test]
    public function it_does_not_allow_data_fonts_in_non_local_environment(): void
    {
        $this->app['env'] = 'production';

        $response = $this->get('/');
        $csp = $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("font-src 'self'", $csp);
        $this->assertStringNotContainsString("font-src 'self' data:", $csp);
    }
}
