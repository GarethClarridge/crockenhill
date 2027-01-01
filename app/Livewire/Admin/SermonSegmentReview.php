<?php

declare(strict_types=1);

namespace App\Livewire\Admin;

use App\Actions\ConfirmLivestreamSermonSegment;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithNotifications;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\User;
use App\Services\Media\Video\VideoStorageService;
use App\Services\Sermon\PublicSermonProtection;
use App\Services\Sermon\SermonCreationService;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Component;

class SermonSegmentReview extends Component
{
    use WithAdminAuthorization;
    use WithNotifications;

    public MediaProcessingLog $processingLog;

    public function mount(MediaProcessingLog $processingLog): void
    {
        abort_unless($processingLog->canUseManualSermonReview() || $this->asksWhichRecordingToUse($processingLog), 404);

        $this->processingLog = $processingLog;
    }

    public function confirmSegment(int $segmentId, ConfirmLivestreamSermonSegment $confirmSegment): void
    {
        $this->authorizeAdmin();

        /** @var User $user */
        $user = Auth::user();

        try {
            $confirmSegment->execute(
                $this->processingLog->processing_id,
                $segmentId,
                $user,
            );
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return;
        }

        $this->processingLog->refresh();
        $this->success('Sermon segment confirmed. Processing will resume shortly.');
    }

    public function replaceSermon(int $sermonId, PublicSermonProtection $publicSermons): void
    {
        $this->authorizeAdmin();

        try {
            $publicSermons->replace($this->processingLog, $sermonId, (int) Auth::id());
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return;
        }

        $this->processingLog->refresh();
        $this->success('Processing has started. This recording will replace the sermon.');
    }

    public function keepSermon(PublicSermonProtection $publicSermons): void
    {
        $this->authorizeAdmin();

        try {
            $publicSermons->keepCurrent($this->processingLog, (int) Auth::id());
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return;
        }

        $this->processingLog->refresh();
        $this->success('The sermon stays as it is. This recording will not be used.');
    }

    public function render(VideoStorageService $videoStorageService, PublicSermonProtection $publicSermons, SermonCreationService $sermons): View
    {
        if ($this->asksWhichRecordingToUse($this->processingLog)) {
            $waiting = PublicSermonProtection::isHeldForChoice($this->processingLog);

            return view('livewire.admin.sermon-replacement-choice', [
                'waiting' => $waiting,
                'choices' => $waiting ? $publicSermons->protectedSermons($this->processingLog)->map(fn (Sermon $sermon): array => [
                    'sermon' => $sermon,
                    'replaceable' => $sermons->canReplaceRecording($sermon, $this->processingLog),
                ]) : collect(),
            ])->layout('layouts.admin', [
                'title' => 'Choose which recording to use',
                'heading' => 'Choose which recording to use',
            ]);
        }

        $this->processingLog->loadMissing('segments');

        $sourcePath = $this->processingLog->source_file_path;
        $sourceAvailable = is_string($sourcePath)
            && $sourcePath !== ''
            && $videoStorageService->sourceVideoExistsForPath($sourcePath);

        return view('livewire.admin.sermon-segment-review', [
            'segments' => $this->processingLog->segments->sortBy('start_time')->values(),
            'confirmedSegmentId' => $this->processingLog->manuallyConfirmedSegmentId(),
            'requiresReview' => $this->processingLog->offersSermonSegmentConfirmation(),
            'sourceAvailable' => $sourceAvailable,
        ])->layout('layouts.admin', [
            'title' => 'Choose sermon segment',
            'heading' => 'Choose sermon segment',
        ]);
    }

    /** True once answered too, so the page can say what was chosen. */
    private function asksWhichRecordingToUse(MediaProcessingLog $processingLog): bool
    {
        return ($processingLog->manualReviewMetadata()['reason_code'] ?? null) === MediaProcessingLog::REVIEW_REASON_SERMON_REPLACEMENT;
    }
}
