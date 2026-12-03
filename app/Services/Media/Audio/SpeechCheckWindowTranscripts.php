<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use App\Contracts\ServiceTranscriptionInterface;
use App\Models\MediaProcessingLog;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Transcribes the short windows the speech-treatment check compares, and banks
 * each transcript on its run by the window audio's sha256, the check version
 * and the backend, so a re-cut reads the same words and makes the same choice
 * (whisper-1 gave identical text on 72 repeated windows, plan §12.3).
 *
 * Windows are decoded in isolation with no priming, as output-edge windows are.
 */
class SpeechCheckWindowTranscripts
{
    public const string VERSION = 'speech-check-v1';

    public function __construct(
        private readonly ServiceTranscriptionInterface $transcription,
        private readonly ServiceArtifactStorage $artifacts,
    ) {}

    public function backend(): string
    {
        $provider = (string) config('media-processing.service_structure.transcription_service', 'mock');

        return $provider.':'.match ($provider) {
            'local' => (string) config('media-processing.transcription.local_whisper_model', 'small'),
            'openai' => (string) config('media-processing.service_structure.transcription_model', 'whisper-1'),
            'mock' => 'mock',
            default => throw new RuntimeException('Unknown speech-check transcription provider: '.$provider),
        };
    }

    public function text(MediaProcessingLog $log, string $windowWav): string
    {
        $sha256 = hash_file('sha256', $windowWav);

        if (! is_string($sha256)) {
            throw new RuntimeException("Could not read the check window [{$windowWav}].");
        }

        $identity = ['audio_sha256' => $sha256, 'version' => self::VERSION, 'backend' => $this->backend()];
        $kind = 'speech-check-'.substr(hash('sha256', implode("\0", $identity)), 0, 32);
        $banked = $this->banked($log, $kind, $identity);

        if ($banked !== null) {
            return $banked;
        }

        $words = $this->transcription->transcribeEdgeWindow($windowWav);
        $text = trim(implode(' ', array_map(static fn (array $word): string => trim($word['word']), $words)));
        $this->artifacts->putJson($log->processing_id, $kind, ['identity' => $identity, 'text' => $text, 'recorded_at' => now()->toIso8601String()]);

        return $text;
    }

    /**
     * @param  array{audio_sha256: string, version: string, backend: string}  $identity
     */
    private function banked(MediaProcessingLog $log, string $kind, array $identity): ?string
    {
        foreach (ServiceArtifactStorage::recordedFor($log->fresh() ?? $log) as $entry) {
            if ($entry['kind'] !== $kind) {
                continue;
            }

            try {
                $payload = json_decode((string) Storage::disk($entry['disk'])->get($entry['path']), true);
            } catch (Throwable) {
                continue;
            }

            if (is_array($payload) && ($payload['identity'] ?? null) === $identity && is_string($payload['text'] ?? null)) {
                return $payload['text'];
            }
        }

        return null;
    }
}
