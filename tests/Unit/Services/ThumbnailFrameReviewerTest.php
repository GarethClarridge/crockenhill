<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Models\Sermon;
use App\Services\Media\Thumbnail\ThumbnailFrameReviewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ThumbnailFrameReviewerTest extends TestCase
{
    public function test_pose_history_skips_the_database_when_series_or_date_is_missing(): void
    {
        DB::shouldReceive('connection')->never();
        $reviewer = new ThumbnailFrameReviewer;

        $this->assertSame([], $reviewer->recentSeriesPoses((new Sermon)->setRawAttributes(['date' => '2026-12-21'])));
        $this->assertSame([], $reviewer->recentSeriesPoses(new Sermon(['series' => 'Joshua'])));
    }

    public function test_pose_history_query_failure_does_not_break_frame_review(): void
    {
        DB::shouldReceive('connection')->once()->andThrow(new \RuntimeException('Database unavailable'));
        Sermon::setConnectionResolver(DB::getFacadeRoot());
        Log::spy();
        $reviewer = new ThumbnailFrameReviewer;

        $this->assertSame([], $reviewer->recentSeriesPoses((new Sermon)->setDateFormat('Y-m-d')->setRawAttributes([
            'series' => 'Joshua',
            'date' => '2026-12-21',
        ])));
        Log::shouldHaveReceived('warning')
            ->with('Sermon frame review pose history unavailable', ['exception' => \RuntimeException::class])
            ->once();
    }
}
