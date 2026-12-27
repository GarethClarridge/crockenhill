<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Throwable;

/** Scope to one service. Even a failed evidence read must repeat across candidate plans. */
final class FrozenEdgeReads
{
    /** @var array<string, string|Throwable> */
    private array $reads = [];

    public function read(string $disk, string $path, Closure $load): string
    {
        $key = hash('sha256', $disk."\0".$path);
        if (! isset($this->reads[$key])) {
            try {
                $this->reads[$key] = $load();
            } catch (Throwable $error) {
                $this->reads[$key] = $error;
            }
        }
        $value = $this->reads[$key];

        return $value instanceof Throwable ? throw $value : $value;
    }

    /** @return array<string, string|null> */
    public function manifest(): array
    {
        $manifest = array_map(static fn (string|Throwable $value): ?string => $value instanceof Throwable ? null : hash('sha256', $value), $this->reads);
        ksort($manifest);

        return $manifest;
    }
}
