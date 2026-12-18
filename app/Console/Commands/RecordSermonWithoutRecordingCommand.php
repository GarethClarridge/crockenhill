<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RecordSermonWithoutRecording;
use App\Enums\NoRecordingReason;
use App\Enums\TalkType;
use App\Models\Sermon;
use FilesystemIterator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * The operator's path for a sermon whose recording is confirmed missing, unusable, another sermon's or never made (audio-only plan R2,
 * review finding 15, 2026-11-23). Exact silence has the pipeline's own evidence and is not taken here.
 *
 * The operator names the surviving sermon, so a paired tape's two rows are never guessed between, and the evidence is
 * checked against that sermon's own audio and video before anything is withdrawn: files called missing must be absent
 * from a disk that is answering, and files judged unusable or wrong must each be bytes the operator heard, by sha256. The record
 * is kept; each file's path moves to its provenance.
 *
 * Kept for weekly use as well as the historic import; it is not a one-shot.
 */
class RecordSermonWithoutRecordingCommand extends Command
{
    protected $signature = 'sermons:record-without-recording
        {sermon : The surviving sermon\'s id}
        {reason : missing_file, unintelligible_noise, wrong_recording or never_recorded}
        {--evidence= : How the recording was confirmed missing, unusable or wrong}
        {--judged-sha256=* : For unintelligible_noise and wrong_recording, the sha256 of each file (audio and video) you listened to}';

    protected $description = 'Keep a sermon\'s record when its recording is confirmed missing, unusable, wrong or never made';

    private const array REASONS = [NoRecordingReason::MissingFile, NoRecordingReason::UnintelligibleNoise, NoRecordingReason::WrongRecording, NoRecordingReason::NeverRecorded];

    /** Reasons about what a file holds, so the operator names the bytes they heard. */
    private const array JUDGED_REASONS = [NoRecordingReason::UnintelligibleNoise, NoRecordingReason::WrongRecording];

    public function handle(RecordSermonWithoutRecording $record): int
    {
        try {
            $reason = NoRecordingReason::tryFrom((string) $this->argument('reason'));

            if (! in_array($reason, self::REASONS, true)) {
                throw new RuntimeException('The reason must be one of missing_file, unintelligible_noise, wrong_recording or never_recorded; exact silence is the pipeline\'s.');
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

            $assets = $record::recordingAssets($sermon);
            $checked = $this->check($sermon, $reason, $assets);
            $kept = $record(
                $sermon->date,
                $service,
                $reason,
                [],
                sermonId: $sermon->id,
                confirmedUnplayable: array_filter([
                    'evidence' => $evidence,
                    'checked' => $checked,
                    'assets' => $assets,
                    'judged_sha256' => in_array($reason, self::JUDGED_REASONS, true) ? implode(',', $this->judgedHashes()) : null,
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
     * The evidence, checked against the sermon's own audio and video.
     *
     * @param  array{disk: string, audio: ?string, video: ?string}  $assets
     * @return string what was checked
     */
    private function check(Sermon $sermon, NoRecordingReason $reason, array $assets): string
    {
        $present = $this->presentFiles($assets);

        if (! in_array($reason, self::JUDGED_REASONS, true)) {
            if ($present !== []) {
                throw new RuntimeException("Sermon {$sermon->id} has a playable file at {$present[0]['path']}; it is not missing.");
            }

            return 'file_absent';
        }

        $judged = $this->judgedHashes();

        if ($judged === [] || preg_grep('/^[0-9a-f]{64}$/', $judged, PREG_GREP_INVERT) !== []) {
            throw new RuntimeException('--judged-sha256 must name each file you listened to.');
        }

        if ($present === []) {
            throw new RuntimeException("Sermon {$sermon->id} has no file to judge; use missing_file.");
        }

        foreach ($present as $file) {
            $actual = $this->sha256($sermon, $file['disk'], $file['path']);

            if (! in_array($actual, $judged, true)) {
                throw new RuntimeException("Sermon {$sermon->id}'s file {$file['path']} is {$actual}, not the file you judged.");
            }
        }

        return 'sha256_match';
    }

    /**
     * The sermon's own audio and video that exist with bytes.
     *
     * @param  array{disk: string, audio: ?string, video: ?string}  $assets
     * @return list<array{disk: string, path: string}>
     */
    private function presentFiles(array $assets): array
    {
        $present = [];

        foreach ([$assets['audio'], $assets['video']] as $path) {
            if ($path === null || blank($path)) {
                continue;
            }

            $disk = $assets['disk'];
            $this->requireReachable($disk);

            if (Storage::disk($disk)->exists($path) && Storage::disk($disk)->size($path) > 0) {
                $present[] = ['disk' => $disk, 'path' => $path];
            }
        }

        return $present;
    }

    /**
     * A detached volume answers "no such file" for everything, and can leave its mount point behind
     * as an empty folder (2026-09-03). Neither says anything about one recording.
     */
    private function requireReachable(string $disk): void
    {
        $root = config("filesystems.disks.{$disk}.root");

        if (config("filesystems.disks.{$disk}.driver") === 'local' && is_string($root) && $root !== ''
            && (! is_dir($root) || ! (new FilesystemIterator($root))->valid())) {
            throw new RuntimeException("Media disk '{$disk}' is not reachable: its root is absent or empty.");
        }
    }

    private function sha256(Sermon $sermon, string $disk, string $path): string
    {
        $stream = Storage::disk($disk)->readStream($path);

        if (! is_resource($stream)) {
            throw new RuntimeException("Sermon {$sermon->id}'s file {$path} could not be read.");
        }

        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);

            return hash_final($context);
        } finally {
            fclose($stream);
        }
    }

    /** @return list<string> */
    private function judgedHashes(): array
    {
        return array_values(array_filter(array_map(
            static fn (mixed $hash): string => strtolower(trim((string) $hash)),
            (array) $this->option('judged-sha256'),
        )));
    }
}
