<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media;

use App\Services\Media\TempDiskSpace;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TempDiskSpaceTest extends TestCase
{
    #[Test]
    public function path_resolves_from_configured_disk_root(): void
    {
        Config::set('media-processing.storage.temp_disk', 'local');
        Config::set('filesystems.disks.local.root', '/tmp/custom-root');

        $this->assertSame('/tmp/custom-root', TempDiskSpace::path());
    }

    #[Test]
    public function path_falls_back_to_storage_path_when_root_is_missing(): void
    {
        Config::set('media-processing.storage.temp_disk', 'non-existent');

        $this->assertSame(storage_path('app'), TempDiskSpace::path());
    }

    #[Test]
    public function path_falls_back_to_storage_path_when_root_is_empty(): void
    {
        Config::set('media-processing.storage.temp_disk', 'local');
        Config::set('filesystems.disks.local.root', '');

        $this->assertSame(storage_path('app'), TempDiskSpace::path());
    }

    #[Test]
    public function min_free_bytes_calculates_correctly_from_gb_config(): void
    {
        Config::set('media-processing.storage.temp_disk_min_free_gb', 10);
        $expected = 10 * 1024 ** 3;

        $this->assertSame($expected, TempDiskSpace::minFreeBytes());
    }

    /**
     * Unmeasurable is a different statement from unbounded: this key exists for a volume whose
     * free space cannot be read at all.
     */
    #[Test]
    public function checks_are_disabled_when_the_volume_is_declared_unmeasurable(): void
    {
        Config::set('media-processing.storage.temp_disk_min_free_gb', 1024 * 1024);
        Config::set('media-processing.storage.temp_disk_unmeasurable', true);

        $this->assertTrue(TempDiskSpace::checksDisabled());
    }

    #[Test]
    public function checks_are_enabled_by_default(): void
    {
        $this->assertFalse(TempDiskSpace::checksDisabled());
    }
}
