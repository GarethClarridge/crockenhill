<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\EmbedSermonVoice;
use App\Data\SpeakerNamingVerdict;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Models\SpeakerEmbedding;
use App\Services\ChurchService\ChurchServiceReviewSynchronizer;
use App\Services\Import\HistoricImportMutationFreeze;
use App\Services\Import\ImportIngressGate;
use App\Services\Preacher\EcapaSpeakerIdentificationService;
use App\Services\Preacher\SpeakerNaming;
use App\Services\Preacher\TalkSpeakerService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RecheckUnresolvedTalkSpeakers implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 3600;

    public function __construct()
    {
        $this->onQueue(config('media-processing.speaker_identification.queue', 'speaker-identification'));
    }

    public function handle(
        SpeakerNaming $naming,
        EmbedSermonVoice $audio,
        TalkSpeakerService $speakers,
        ChurchServiceReviewSynchronizer $reviews,
        HistoricImportMutationFreeze $freeze,
        ImportIngressGate $ingress,
    ): void {
        if (! config('media-processing.speaker_identification.enabled')
            || config('media-processing.speaker_identification.mode') !== 'enforce'
            || $freeze->isFrozen() || $ingress->isBlocked()) {
            return;
        }

        $subjects = SpeakerEmbedding::query()
            ->where('status', SpeakerEmbedding::STATUS_EMBEDDED)
            ->where('model_version', EcapaSpeakerIdentificationService::MODEL_VERSION)
            ->where('audible_share', '>=', (float) config('media-processing.speaker_identification.naming.subject_min_audible_share', 0.70))
            ->whereHas('serviceSection', fn ($query) => $query
                ->notSuperseded()->notExcluded()
                ->where('section_type', ServiceSectionType::ShortTalk->value)
                ->whereNull('published_sermon_id')
                ->whereIn('publication_status', [ServiceSectionPublicationStatus::NotApplicable, ServiceSectionPublicationStatus::PendingApproval])
                ->whereJsonContains('metadata->review_flags', 'talk_speaker_review'))
            ->with('serviceSection.churchServiceItem.churchService')
            ->lazyById(100);

        $library = null;
        foreach ($subjects as $voice) {
            $section = $voice->serviceSection;
            if ($section === null || $section->reviewedTalkSpeaker() !== null || $section->isWithheldTalk()) {
                continue;
            }

            $library ??= $naming->voiceLibraryFingerprint();
            $key = 'talk-speaker-recheck:'.$section->id;
            $evidence = hash('sha256', serialize([
                $library, $voice->getRawOriginal(), $naming->writtenEvidenceForSection($section),
                config('media-processing.speaker_identification.naming'),
            ]));
            if (Cache::get($key) === $evidence) {
                continue;
            }

            $verdict = $naming->verdictForSection($section);
            if ($verdict->outcome !== SpeakerNamingVerdict::NAMED) {
                Cache::put($key, $evidence, now()->addDays(90));

                continue;
            }

            // Only read media for a potential match. Never replace an embedding or
            // withdraw a question because a disk is offline or a clip has changed.
            $located = $audio->locateSection($section) ?? $audio->locateInRunAudio($section);
            if ($located === null || $audio->hashLocated($located) !== $voice->audio_sha256) {
                continue;
            }

            DB::transaction(function () use ($section, $voice, $verdict, $speakers, $reviews): void {
                $current = ServiceSection::query()->notSuperseded()->notExcluded()->lockForUpdate()->find($section->id);
                if ($current === null || $current->getRawOriginal() !== $section->getRawOriginal()
                    || SpeakerEmbedding::query()->lockForUpdate()->find($voice->id)?->getRawOriginal() !== $voice->getRawOriginal()) {
                    return;
                }

                $speakers->applyNamingVerdict($current, $verdict);
                $current->saveQuietly();
                $service = $current->processingLog->churchService;
                if ($service !== null) {
                    $reviews->reconcileServiceReview($service);
                }
            });
        }
    }
}
