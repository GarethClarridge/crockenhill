<?php

declare(strict_types=1);

namespace Tests\Feature\Config;

use App\Enums\MediaType;
use App\Services\Processing\MediaValidationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An upload passes through Caddy, nginx, PHP and Livewire before the application checks its size. Each has
 * its own limit, and the lowest one decides, so none may be lower than the size the upload page promises.
 */
class UploadLimitsTest extends TestCase
{
    private const array UNITS = [
        'G' => 1024 ** 3,
        'GiB' => 1024 ** 3,
        'GB' => 1000 ** 3,
    ];

    #[Test]
    #[DataProvider('serverLimits')]
    public function each_server_limit_leaves_room_for_the_largest_livestream(string $file, string $pattern): void
    {
        $this->assertSame(1, preg_match($pattern, (string) file_get_contents(base_path($file)), $limit), "{$file} sets no limit.");

        // More than the recording itself, because the request also carries the form around it.
        $this->assertGreaterThan($this->largestLivestreamBytes(), (int) $limit[1] * self::UNITS[$limit[2]], $file);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function serverLimits(): array
    {
        return [
            'Caddy' => ['Caddyfile', '/^\s*max_size (\d+)(GiB|GB)$/m'],
            'nginx' => ['docker/production/nginx.conf', '/^\s*client_max_body_size (\d+)(G);$/m'],
            'PHP request' => ['docker/production/php.ini', '/^post_max_size = (\d+)(G)$/m'],
            'PHP file' => ['docker/production/php.ini', '/^upload_max_filesize = (\d+)(G)$/m'],
        ];
    }

    #[Test]
    public function livewire_accepts_the_largest_livestream(): void
    {
        $this->assertSame(1, preg_match('/\bmax:(\d+)\b/', (string) config('livewire.temporary_file_upload.rules'), $limit));

        $this->assertGreaterThanOrEqual($this->largestLivestreamBytes(), (int) $limit[1] * 1024);
    }

    private function largestLivestreamBytes(): int
    {
        return app(MediaValidationService::class)->maxFileSizeBytes(MediaType::Livestream);
    }
}
