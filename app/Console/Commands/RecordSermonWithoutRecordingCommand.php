<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RecordSermonWithoutRecording;
use App\Enums\NoRecordingReason;
use App\Enums\TalkType;
use App\Models\Sermon;
use App\Services\Sermon\SermonStorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * The operator's path for a sermon whose recording is confirmed missing, unusable or never made (audio-only plan R2,
 * review finding 15, 2026-11-23). Exact silence has the pipeline's own evidence and is not taken here.
 *
 * The operator names the surviving sermon, so a paired tape's two rows are never guessed between, and the evidence is
 * checked against that sermon's own file before anything is withdrawn: a file called missing must be absent from its
 * disk, and one judged unusable must be the bytes the operator heard, by sha256. The record is kept; the file's path
 * moves to its provenance.
 *
 * Kept for weekly use as well as the historic import; it is not a one-shot.
 */
class RecordSermonWithoutRecordingCommand extends Command
{
    protected $signature = 'sermons:record-without-recording
        {sermon : The surviving sermon\'s id}
        {reason : missing_file, unintelligible_noise or never_recorded}
        {--evidence= : How the recording was confirmed missing or unusable}
        {--judged-sha256= : For unintelligible_noise, the sha256 of the file you listened to}';

    protected $description = 'Keep a sermon\'s record when its recording is confirmed missing, unusable or never made';

    private const array REASONS = [NoRecordingReason::MissingFile, NoRecordingReason::UnintelligibleNoise, NoRecordingReason::NeverRecorded];

    public function handle(RecordSermonWithoutRecording $record, SermonStorageService $storage): int
    {
        try {
            $reason = NoRecordingReason::tryFrom((string) $this->argument('reason'));

            if (! in_array($reason, self::REASONS, true)) {
                throw new RuntimeException('The reason must be one of missing_file, unintelligible_noise or never_recorded; exact silence is the pipeline\'s.');
            }

            $evidence = trim((string) $this->option('evidence'));

            if ($evidence === '') {
                throw new RuntimeException('--evidence must say how the recording was confirmed.');
            }

            $sermon = Sermon::query()->find((int) $this->argument('sermon'));

            if (! $sermon instanceof Sermon || $sermon->content_type !== TalkType::Sermon) {
                throw new RuntimeException('No sermon has that id.');
            }

            $service = $sermon->service ?? throw new RuntimeException("Sermon {$sermon->id} has no service to name its occasion by.");

            $checked = $this->check($sermon, $reason, $storage);
            $kept = $record(
                $sermon->date,
                $service,
                $reason,
                [],
                sermonId: $sermon->id,
                confirmedUnplayable: array_filter([
                    'evidence' => $evidence,
                    'checked' => $checked,
                    'judged_sha256' => $reason === NoRecordingReason::UnintelligibleNoise ? (string) $this->option('judged-sha256') : null,
                    'via' => 'sermons:record-without-recording',
                    'confirmed_at' => now()->toIso8601String(),
                ], static fn (mixed $value): bool => $value !== null),
            );

            if (! $kept instanceof Sermon) {
                throw new RuntimeException('The sermon was not kept without a recording.');
            }

            $this->info("Sermon {$kept->id} is kept without a recording ({$reason->value}).");

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * The evidence, checked against the sermon's own file.
     *
     * @return string what was checked
     */
    private function check(Sermon $sermon, NoRecordingReason $reason, SermonStorageService $storage): string
    {
        $info = filled($sermon->audio_file_path) ? $storage->getSermonFileInfo($sermon) : null;
        $present = $info !== null && Storage::disk($info['disk'])->exists($info['path']) && Storage::disk($info['disk'])->size($info['path']) > 0;

        if ($reason !== NoRecordingReason::UnintelligibleNoise) {
            if ($present) {
                throw new RuntimeException("Sermon {$sermon->id} has a playable file at {$info['path']}; it is not missing.");
            }

            return 'file_absent';
        }

        $judged = strtolower(trim((string) $this->option('judged-sha256')));

        if (preg_match('/^[0-9a-f]{64}$/', $judged) !== 1) {
            throw new RuntimeException('--judged-sha256 must name the file you listened to.');
        }

        if (! $present) {
            throw new RuntimeException("Sermon {$sermon->id} has no file to judge; use missing_file.");
        }

        $stream = Storage::disk($info['disk'])->readStream($info['path']);

        if (! is_resource($stream)) {
            throw new RuntimeException("Sermon {$sermon->id}'s file could not be read.");
        }

        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);
            $actual = hash_final($context);
        } finally {
            fclose($stream);
        }

        if (! hash_equals($actual, $judged)) {
            throw new RuntimeException("Sermon {$sermon->id}'s file is {$actual}, not the file you judged.");
        }

        return 'sha256_match';
    }
}
