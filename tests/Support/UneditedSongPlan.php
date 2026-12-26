<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\SongMusicEdit;

/** Reconstruct the pre-E40 comparison in private replay captures. */
final class UneditedSongPlan extends SongMusicEdit
{
    public static function bindBaseline(): void
    {
        foreach (EdgeReplayReport::VARIANTS as [$original]) {
            app()->singleton($original, $original);
        }
        app()->instance(SongMusicEdit::class, new self);
    }

    public function apply(OutputEdgeEvidence $evidence, ServiceSection $section, array $plan): array
    {
        return $plan;
    }

    public function place(array $plan, array $trace, ?SoundLevels $levels = null): array
    {
        return $plan;
    }
}
