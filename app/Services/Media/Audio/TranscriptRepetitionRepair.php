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
        $result = $this->preview($log);

        if (! $result instanceof TranscriptRepetitionRecoveryResult) {
            return ['blocks' => 0, 'recovered' => 0, 'unavailable' => 0, 'still_looping' => 0];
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

        if (! $result->changedAnything()) {
            $this->recordSuspectsIfUnscreened($log, $result->transcript);
        }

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
     * What {@see self::repair()} would install, decoded the same way and written nowhere; null when
     * the run has no readable transcript or nothing loops. A listening page built from this shows the
     * text the pipeline would write, not an approximation of it.
     */
    public function preview(MediaProcessingLog $log): ?TranscriptRepetitionRecoveryResult
    {
        $transcript = $this->transcripts->tryRead($log);

        if (! $transcript instanceof ChurchServiceTranscript || $this->screen->screen($transcript) === []) {
            return null;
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

        return $result;
    }

    /**
     * Decoded as words with aligned ends, unprimed (the edge decode sends no prompt), and cued by
     * {@see WordTimedCues}: the retry's segments start where the window does, so on 1197 the
     * introduction to the reading began 16 s early, inside the hymn (L4 listening, 2026-11-23).
     *
     * Public so `service:recover-transcript-repetition` decodes the same way: it installs under this
     * class's artifact kind, so a segment-timed decode there would pass for an aligned one.
     */
    public function decode(MediaProcessingLog $log, string $audio, float $start, float $end): ?ChurchServiceTranscript
    {
        try {
            $clip = $this->extractor->extract($audio, $start, $end, $log->processing_id);

            try {
                $words = WordTimedCues::aligned(EdgeWindowWords::refitted($this->transcription->transcribeEdgeWindow($clip, true)));

                return ChurchServiceTranscript::fromCues(WordTimedCues::cues($words), $end - $start, ChurchServiceTranscript::SOURCE_LOCAL_WHISPER);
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

    /**
     * A transcript installed without a screening stamp reads as unknown, and its readers take unknown
     * as "no loops". When no decode could change it, the loops found now are recorded, so they stay
     * out of the words every later step reads.
     */
    private function recordSuspectsIfUnscreened(MediaProcessingLog $log, ChurchServiceTranscript $transcript): void
    {
        $path = $log->refresh()->serviceTranscriptPath();

        if ($path === null || $log->recordedTranscriptSuspectBlocks() !== null) {
            return;
        }

        $log->putServiceTranscriptPath(
            $path,
            $transcript->unobservableWindows,
            array_map(static fn (SuspectTranscriptBlock $block): array => $block->toArray(), $this->screen->screen($transcript)),
        );
    }
}
