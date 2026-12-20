<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Publication\ApproveSectionForPublication;
use App\Enums\ServiceSectionPublicationStatus;
use App\Exceptions\MediaCustodyMismatch;
use App\Models\ServiceSection;
use App\Services\ChurchService\SectionPublication\SectionPublicationHandlerFactory;
use App\Services\ChurchService\ServiceSectionPublicationTransitionService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PublishApprovedServiceSection implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 600;

    public function __construct(
        private int $serviceSectionId
    ) {}

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('publish-service-section-'.$this->serviceSectionId))
                ->releaseAfter(60)
                ->expireAfter($this->timeout + 120),
        ];
    }

    public function handle(
        SectionPublicationHandlerFactory $handlerFactory,
    ): void {
        if (! (bool) config('media-processing.section_publishing.enabled', true)) {
            return;
        }

        DB::transaction(function () use ($handlerFactory): void {
            $section = ServiceSection::query()
                ->with('processingLog')
                ->lockForUpdate()
                ->find($this->serviceSectionId);

            if (! $section instanceof ServiceSection) {
                return;
            }

            if (
                $section->publication_status === ServiceSectionPublicationStatus::Published
                && $section->published_sermon_id !== null
            ) {
                return;
            }

            if (
                $section->publication_status !== ServiceSectionPublicationStatus::Approved
                || $section->published_sermon_id !== null
            ) {
                return;
            }

            if ($section->isPlayedRecording()) {
                Log::info('Withheld an approved song identified as a played recording', ['service_section_id' => $section->id]);

                return;
            }

            $processingLog = $section->processingLog;
            if (! $processingLog->isWholeServiceRun()) {
                throw new \RuntimeException('Only sections of a whole-service run can be published');
            }

            $handler = $handlerFactory->forSection($section);
            if ($handler === null) {
                throw new \RuntimeException('No publication handler registered for section type: '.$section->section_type->value);
            }

            // Approved earlier, but something approval required no longer holds: its cut failed or went
            // stale, its paired reading was held, or its classification (speaker, type) changed. It goes
            // back to approval, where the precheck names the repair; a refusal thrown from publish would
            // leave it approved once the job's tries ran out, with nothing to dispatch it again.
            if (($blocker = $this->approvalNoLongerHolds($section)) !== null) {
                app(ServiceSectionPublicationTransitionService::class)->revokeApproval($section);
                $section->save();
                Log::warning('Returned an approved section to approval: '.$blocker, [
                    'service_section_id' => $section->id,
                    'reason' => $blocker,
                ]);

                return;
            }

            try {
                $handler->publish($section);
            } catch (MediaCustodyMismatch $refusal) {
                // The talk transaction rolled back, but its in-memory paths and status changed.
                $section->refresh();
                app(ServiceSectionPublicationTransitionService::class)->revokeApproval($section);
                $section->needs_manual_review = true;
                $section->save();
                Log::warning('Held section for media custody review', [
                    'service_section_id' => $section->id,
                    'reason' => $refusal->getMessage(),
                ]);
            }
        });
    }

    private function approvalNoLongerHolds(ServiceSection $section): ?string
    {
        $blocker = app(ApproveSectionForPublication::class)->approvalBlocker($section);
        if ($blocker !== null) {
            return $blocker;
        }
        $approved = $section->metadata?->publication?->approvedSignature;

        return $approved !== null && ! hash_equals($approved, $section->classificationSignature())
            ? 'its classification changed since approval'
            : null;
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('PublishApprovedServiceSection job failed', [
            'service_section_id' => $this->serviceSectionId,
            'error' => $exception->getMessage(),
        ]);
    }
}
