<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use Illuminate\Cache\Lock;
use Illuminate\Contracts\Cache\Lock as LockContract;
use Illuminate\Support\Facades\Cache;

/**
 * A yes or no that must survive a release. Every release runs `cache:clear`, which leaves cache locks
 * alone because they have a Redis database of their own (`locks` in config/database.php). So the flag
 * is a lock that is taken and not released.
 */
final readonly class LastingFlag
{
    /** @param  int  $seconds  how long it stays raised; 0 is until it is lowered */
    public function __construct(private string $name, private int $seconds = 0) {}

    /** Whether this call raised it, rather than finding it raised. */
    public function raise(): bool
    {
        return (bool) $this->lock()->get();
    }

    public function lower(): void
    {
        $this->lock()->forceRelease();
    }

    public function isRaised(): bool
    {
        $lock = $this->lock();

        return $lock instanceof Lock && $lock->isLocked();
    }

    private function lock(): LockContract
    {
        return Cache::lock($this->name, $this->seconds);
    }
}
