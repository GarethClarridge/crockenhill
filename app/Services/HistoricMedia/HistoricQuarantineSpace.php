<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Data\HistoricProcessingResultImportPlan;
use App\Enums\HistoricImportClassification;
use App\Services\Import\HistoricImportProductionGuard;
use App\Services\Media\TempDiskSpace;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use RuntimeException;

/**
 * Whether the quarantine disk can take a batch and still leave the weekly uploads their floor.
 *
 * On production quarantine shares its disk with the uploads, which are refused below that floor
 * (IR3). What must stay free is therefore the floor as well as the batch.
 * {@see TempDiskSpace::hasSpaceFor()} asks for the larger of the two, which suits an upload that is
 * soon deleted. An imported copy stays.
 *
 * Free space is measured here and never enters the plan: the plan is hashed at the dry run and
 * again at the apply, and the figure moves between them.
 */
class HistoricQuarantineSpace
{
    public function __construct(
        private readonly HistoricProcessingResultAssetTransfer $assets,
        private readonly HistoricImportProductionGuard $guard,
    ) {}

    /** @param  list<array<string, mixed>>  $servicePlans  the services this apply is about to write */
    public function assertRoomFor(array $servicePlans): void
    {
        $needed = $this->bytesToCopy($servicePlans);

        if ($needed === 0 || TempDiskSpace::checksDisabled()) {
            return;
        }

        $free = $this->freeBytes();

        if ($free === null) {
            if ($this->guard->guardsCurrentEnvironment()) {
                throw new RuntimeException('The free space on the quarantine disk cannot be read; no records were committed.');
            }

            return;
        }

        if ($this->leavesTooLittle($needed, $free)) {
            throw new RuntimeException(sprintf(
                'Historic convergence needs %s on the quarantine disk, which has %s free, and must keep %s for uploads; no records were committed.',
                $this->size($needed),
                $this->size($free),
                $this->size(TempDiskSpace::minFreeBytes()),
            ));
        }
    }

    /** @param  list<array<string, mixed>>  $servicePlans */
    public function describe(array $servicePlans): string
    {
        $needed = $this->bytesToCopy($servicePlans);
        $free = TempDiskSpace::checksDisabled() ? null : $this->freeBytes();

        return sprintf(
            'Quarantine space: up to %s to copy, free space %s, %s kept for uploads.%s',
            $this->size($needed),
            $free === null ? 'not measured' : $this->size($free),
            $this->size(TempDiskSpace::minFreeBytes()),
            $free !== null && $needed > 0 && $this->leavesTooLittle($needed, $free)
                ? ' An apply would be refused.'
                : '',
        );
    }

    /** Extracted so tests can state a disk rather than fill one. */
    protected function freeBytes(): ?int
    {
        $free = @disk_free_space(Storage::disk($this->assets->targetDiskName())->path(''));

        return $free === false ? null : (int) $free;
    }

    private function leavesTooLittle(int $needed, int $free): bool
    {
        return $free - $needed < TempDiskSpace::minFreeBytes();
    }

    /**
     * One file carrying several roles becomes one copy per role, and only a service classified as
     * new is copied at all, so a replay or a resume needs nothing.
     *
     * @param  list<array<string, mixed>>  $servicePlans
     */
    private function bytesToCopy(array $servicePlans): int
    {
        $bytes = 0;

        foreach ($servicePlans as $servicePlan) {
            $mediaPlan = $servicePlan['media_plan'] ?? null;

            if ($mediaPlan instanceof HistoricProcessingResultImportPlan
                && $mediaPlan->classification === HistoricImportClassification::Create->value) {
                $bytes += array_sum(array_column($this->assets->expand($mediaPlan->assets), 'size'));
            }
        }

        return $bytes;
    }

    private function size(int $bytes): string
    {
        return Number::fileSize($bytes, precision: 2);
    }
}
