<?php

declare(strict_types=1);

namespace Tests\Feature\Config;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The speech denoiser is a downloaded binary, so each image pins it by digest. The production image and
 * the local one must pin the same artifacts, at the path the denoiser is configured to run.
 */
class DeepFilterImagePinTest extends TestCase
{
    private const array PINNED = [
        'amd64' => ['x86_64-unknown-linux-musl', '70775e251eee44c0f2451a1e833326cf8bcbbe304d3e7cd12851e6fce72ef7da'],
        'arm64' => ['aarch64-unknown-linux-gnu', '14e02a1c0028f3ca0bdf83b62b3336e56ba0556894ef295a95e8573f06557166'],
    ];

    #[Test]
    public function both_images_pin_each_architecture_s_artifact_by_digest_at_the_configured_path(): void
    {
        $binary = (string) config('media-processing.speech_treatment.deep_filter.binary');
        $this->assertSame('/usr/local/bin/deep-filter', $binary);

        foreach (['Dockerfile', 'docker/8.4/Dockerfile'] as $file) {
            $contents = (string) file_get_contents(base_path($file));

            foreach (self::PINNED as $arch => [$asset, $sha256]) {
                $this->assertMatchesRegularExpression("/{$arch}\\) asset={$asset}; sha256={$sha256} ;;/", $contents, "{$file} does not pin {$arch}.");
            }

            $this->assertStringContainsString('releases/download/v0.5.6/deep-filter-0.5.6-$asset', $contents, $file);
            $this->assertStringContainsString("echo \"\$sha256  {$binary}\" | sha256sum -c -", $contents, $file);
            $this->assertStringContainsString('exit 1 ;;', $contents, "{$file} must refuse an architecture without a pin.");
        }
    }
}
