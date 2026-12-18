<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use App\Contracts\ServiceTranscriptionInterface;
use App\Data\ChurchServiceTranscript;
use App\Data\ServiceSourceMap;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Transcribes a service recorded in parts one part at a time, so no cue can
 * straddle a join between recordings.
 *
 * Each part is cut from the working file at its exact samples, transcribed by
 * the configured service, and its cues moved to the part's place on the shared
 * axis. A sentence that runs on across the join is then two cues, one each side,
 * which is what the recordings hold: the join is a break in the tape, and
 * nothing either side may be timed across it.
 *
 * Each part's own artifacts are recorded on the parent run under part-prefixed
 * kinds ({@see ServiceArtifactStorage::beginPartScope()}), and the whole joined
 * recording is archived as the run's `audio`, on the same axis as the merged
 * cues, because the classifier and every listening surface read that one file.
 */
class JoinAwareServiceTranscription
{
    private readonly AudioChunkingService $chunking;

    private readonly ServiceArtifactStorage $artifacts;

    public function __construct(
        private readonly ServiceTranscriptionInterface $transcription,
        ?AudioChunkingService $chunking = null,
        ?ServiceArtifactStorage $artifacts = null,
    ) {
        $this->chunking = $chunking ?? app(AudioChunkingService::class);
        $this->artifacts = $artifacts ?? app(ServiceArtifactStorage::class);
    }

    public function transcribe(string $workingPath, string $processingId, ServiceSourceMap $map): ChurchServiceTranscript
    {
        if (! $map->hasJoins()) {
            return $this->transcription->transcribeService($workingPath, $processingId);
        }

        $cues = [];
        $unobservable = [];
        $source = null;
        $directory = dirname($workingPath).'/.parts-'.Str::uuid()->toString();

        if (! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException("Could not create part directory [{$directory}].");
        }

        try {
            foreach ($map->parts as $part) {
                $partPath = $directory.'/part-'.$part['ordinal'].'.flac';
                $this->slice($workingPath, $part['axis_start_sample'], $part['axis_end_sample'], $partPath);

                $offset = (float) $part['axis_start_sample'] / $map->sampleRate;
                $partEnd = (float) $part['axis_end_sample'] / $map->sampleRate;
                $partProcessingId = $processingId.'-part-'.$part['ordinal'];
                ServiceArtifactStorage::beginPartScope($partProcessingId, $processingId, $part['ordinal'], $offset);

                try {
                    $transcript = $this->transcription->transcribeService($partPath, $partProcessingId);
                } finally {
                    ServiceArtifactStorage::endPartScope($partProcessingId);
                }

                $source ??= $transcript->source;

                foreach ($transcript->cues as $cue) {
                    $cues[] = [
                        'start' => min($partEnd, $cue['start'] + $offset),
                        'end' => min($partEnd, $cue['end'] + $offset),
                        'text' => $cue['text'],
                    ];
                }

                foreach ($transcript->unobservableWindows as $window) {
                    $unobservable[] = [
                        'start' => min($partEnd, $window['start'] + $offset),
                        'end' => min($partEnd, $window['end'] + $offset),
                        'reason' => $window['reason'],
                    ];
                }

                @unlink($partPath);
            }

            $this->archiveJoinedAudio($workingPath, $processingId, $map);
        } finally {
            foreach (glob($directory.'/*') ?: [] as $leftover) {
                @unlink($leftover);
            }

            @rmdir($directory);
        }

        return ChurchServiceTranscript::fromCues($cues, $map->durationSeconds(), $source ?? ChurchServiceTranscript::SOURCE_MOCK, $unobservable);
    }

    /**
     * Archive the whole joined recording as the run's own `audio`, after every part, so it is the
     * latest `audio` the run records and spans the same axis as the merged cues.
     */
    private function archiveJoinedAudio(string $workingPath, string $processingId, ServiceSourceMap $map): void
    {
        $compressed = $this->chunking->compressAudioForTranscription($workingPath, $processingId);

        try {
            $this->artifacts->archiveAudio($processingId, $compressed, [
                'profile' => TranscriptionAudioProfile::fallback() + ['codec' => 'mp3'],
                'joined_parts' => count($map->parts),
            ]);
        } finally {
            if (file_exists($compressed)) {
                unlink($compressed);
            }
        }
    }

    private function slice(string $workingPath, int $startSample, int $endSample, string $output): void
    {
        $process = new Process([
            (string) config('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg'),
            '-v', 'error', '-nostdin', '-y', '-i', $workingPath,
            '-map', '0:a:0',
            '-af', "atrim=start_sample={$startSample}:end_sample={$endSample},asetpts=PTS-STARTPTS",
            '-c:a', 'flac', $output,
        ]);
        $process->setTimeout(1800);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Could not cut a part from the working source: '.trim($process->getErrorOutput()));
        }
    }
}
