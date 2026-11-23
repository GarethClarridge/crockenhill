<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use App\Contracts\ServiceTranscriptionInterface;
use App\Data\ChurchServiceTranscript;
use App\Data\SuspectTranscriptBlock;
use App\Jobs\ClassifyServiceAudio;
use App\Models\MediaProcessingLog;
use App\Services\Processing\StorageAdapterHelper;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Decode a run's looping transcript stretches again before detection reads them.
 *
 * The repetition screen flags a loop on every transcript the pipeline writes, but until 2026-11-23
 * only `service:recover-transcript-repetition` repaired one, and only for the runs it was pointed at.
 * The A3 sample found 1197 and 1323 still looping on transcripts written by later recovery kinds:
 * detection had read "And the Lord is born in human form" ×22 as the words of the introduction to
 * the reading that the operator heard there. A loop is a known-bad transcript, so it is repaired by
 * the normal path, weekly and historic alike, rather than worked around by its readers.
 *
 * Decodes from the run's recorded audio, as {@see UntranscribedSpeechRecovery} does, so it works
 * after the source video is cleaned up. The repair itself is {@see ServiceTranscriptRepetitionRecovery}:
 * the retry replaces only the block's span, and a retry that loops again or hears nothing is banked
 * unobservable. A decode that could not be made changes nothing, and is recorded.
 */
class TranscriptRepetitionRepair
{
    /** Shared with the command, so both write the same transcript version. */
    public const ARTIFACT_KIND = 'normalized-repetition-recovered';

    /** Where each attempt is recorded on the run, repaired or not. */
    public const METADATA_KEY = 'transcript_repetition_repair';

    public function __construct(
        private readonly ServiceTranscriptReader $transcripts,
        private readonly ServiceTranscriptRepetitionScreen $screen,
        private readonly ServiceTranscriptRepetitionRecovery $recovery,
        private readonly ServiceAudioWindowExtractor $extractor,
        private readonly ServiceTranscriptionInterface $transcription,
        private readonly ServiceArtifactStorage $artifacts,
        private readonly StorageAdapterHelper $storage,
    ) {}

    /**
     * @return array{blocks: int, recovered: int, unavailable: int, still_looping: int}
     */
    public function repair(MediaProcessingLog $log): array
    {
        $none = ['blocks' => 0, 'recovered' => 0, 'unavailable' => 0, 'still_looping' => 0];
        $transcript = $this->transcripts->tryRead($log);

        if (! $transcript instanceof ChurchServiceTranscript || $this->screen->screen($transcript) === []) {
            return $none;
        }

        $audio = ClassifyServiceAudio::recordedAudio($log);
        $isDownloaded = $audio !== null && $this->storage->isS3CompatibleDisk(Storage::disk($audio['disk']));
        $local = $audio === null ? null : $this->storage->downloadToTemp($audio['path'], $audio['disk'], 'local', 'temp/transcript-repetition');

        try {
            $result = $this->recovery->recover(
                $transcript,
                fn (float $start, float $end): ?ChurchServiceTranscript => $local === null ? null : $this->decode($log, $local, $start, $end),
            );
        } finally {
            if ($isDownloaded && is_string($local)) {
                $this->storage->cleanupTempFile($local);
            }
        }

        $outcome = [
            'blocks' => $result->blocks,
            'recovered' => $result->recovered,
            'unavailable' => $result->unavailable,
            'still_looping' => $result->stillLooping,
        ];

        $log->writeProcessingMetadata(static function (array $metadata) use ($outcome): array {
            $metadata[self::METADATA_KEY][] = [...$outcome, 'recorded_at' => now()->toIso8601String()];

            return $metadata;
        });

        if ($result->changedAnything()) {
            $path = $this->artifacts->putJson($log->processing_id, self::ARTIFACT_KIND, $result->transcript->toArray());
            $log->refresh();
            $log->installServiceTranscript(
                $path,
                $result->transcript,
                array_map(static fn (SuspectTranscriptBlock $block): array => $block->toArray(), $this->screen->screen($result->transcript)),
            );
        }

        return $outcome;
    }

    /**
     * No priming, for the reason {@see ServiceTranscriptRecovery} records: the whole-service prompt
     * makes the model invent service-shaped speech over music, reproducing the loop.
     */
    private function decode(MediaProcessingLog $log, string $audio, float $start, float $end): ?ChurchServiceTranscript
    {
        try {
            $clip = $this->extractor->extract($audio, $start, $end, $log->processing_id);

            try {
                return $this->transcription->transcribeService($clip, $log->processing_id.'-repetition-'.((int) round($start)), '');
            } finally {
                $this->extractor->delete($clip);
            }
        } catch (Throwable $exception) {
            Log::warning('A looping transcript stretch could not be decoded again', [
                'processing_id' => $log->processing_id, 'start' => $start, 'end' => $end, 'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}
