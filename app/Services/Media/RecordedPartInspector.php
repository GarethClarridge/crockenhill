<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Data\RecordedPart;
use App\Data\RecordedParts;
use App\Enums\MediaType;
use App\Exceptions\RecordingPartsException;
use App\Services\Media\Video\VideoStorageService;
use App\Services\Processing\MediaValidationService;
use Carbon\CarbonImmutable;
use Symfony\Component\Process\Process;

/**
 * Reads the parts of a service's recording before anything is started, refuses those that cannot make one
 * recording, and works out the order they were recorded in where their times or names settle it.
 *
 * It never guesses an order: where nothing settles it, the parts come back as they were given with the
 * reason, and a person has to say.
 */
class RecordedPartInspector
{
    public const int MOST_PARTS = 10;

    /** How far short of its stated length a part may stop before it is taken to be cut off. */
    private const float SHORTFALL_SECONDS = 5.0;

    /** How far apart a part's sound and picture may end and still be joined by copying. */
    private const float STREAM_END_SECONDS = 0.25;

    private const float TAIL_SECONDS = 30.0;

    public function __construct(
        private readonly MediaValidationService $validation,
        private readonly VideoStorageService $storage,
    ) {}

    /**
     * @param  list<array{name: string, path: string, full_path: string}>  $files  as they were given
     *
     * @throws RecordingPartsException naming the file and what is wrong with it
     */
    public function inspect(array $files, MediaType $type): RecordedParts
    {
        if (count($files) < 2) {
            throw new RecordingPartsException('Choose every part of the service together. Only one file was sent.');
        }

        if (count($files) > self::MOST_PARTS) {
            throw new RecordingPartsException(sprintf('A service can have at most %d parts.', self::MOST_PARTS));
        }

        foreach ($files as $file) {
            if (! is_file($file['full_path']) || (int) filesize($file['full_path']) === 0) {
                throw new RecordingPartsException("“{$file['name']}” is missing or empty. Choose the files again.");
            }
        }

        $bytes = array_sum(array_map(static fn (array $file): int => (int) filesize($file['full_path']), $files));

        if ($bytes > $this->validation->maxFileSizeBytes($type)) {
            throw new RecordingPartsException("Together, the parts are over the limit of {$this->validation->maxFileSizeForDisplay($type)}.");
        }

        $this->requireSpace($bytes);

        $parts = [];
        $seen = [];

        foreach ($files as $file) {
            $sha256 = (string) hash_file('sha256', $file['full_path']);

            if (isset($seen[$sha256])) {
                throw new RecordingPartsException("“{$seen[$sha256]}” and “{$file['name']}” are the same recording. Choose each part once.");
            }

            $seen[$sha256] = $file['name'];
            $parts[] = $this->measure($file, $sha256, $type);
        }

        $pictures = array_unique(array_map(static fn (RecordedPart $part): ?string => $part->picture, $parts));

        if ($type !== MediaType::Audio && count($pictures) > 1) {
            throw new RecordingPartsException('The parts have pictures of different sizes ('.implode(', ', array_map(
                static fn (RecordedPart $part): string => "“{$part->name}” is ".strtok((string) $part->picture, ' '),
                $parts,
            )).'), so they cannot be joined. Save them at one size, then choose them again.');
        }

        return $this->inOrder($parts);
    }

    /**
     * The joined recording is as big as its parts together, and the steps after the join need as much again.
     *
     * @throws RecordingPartsException
     */
    public function requireSpace(int $bytes): void
    {
        if (! $this->storage->validateStorageSpace($bytes)) {
            throw new RecordingPartsException('The website does not have enough free space to join these parts. Try again later.');
        }
    }

    /**
     * @param  non-empty-list<RecordedPart>  $parts
     */
    private function inOrder(array $parts): RecordedParts
    {
        [$byTime, $timeProblem] = $this->byTime($parts);
        [$byName, $nameProblem] = $this->byName($parts);

        if ($byTime !== null && $byName !== null && $byTime !== $byName) {
            return new RecordedParts($parts, null, 'The numbers in the file names disagree with the times they were recorded.');
        }

        if ($nameProblem !== null) {
            return new RecordedParts($byTime ?? $parts, null, $nameProblem);
        }

        // Times that clash are a warning about the files themselves, which a number in the name does not settle.
        if ($byTime === null && $timeProblem !== null) {
            return new RecordedParts($byName ?? $parts, null, $timeProblem);
        }

        return match (true) {
            $byTime !== null => new RecordedParts($byTime, RecordedParts::ORDER_FROM_TIMES),
            $byName !== null => new RecordedParts($byName, RecordedParts::ORDER_FROM_NAMES),
            default => new RecordedParts($parts, null, 'The files do not say when they were recorded.'),
        };
    }

    /**
     * @param  non-empty-list<RecordedPart>  $parts
     * @return array{0: non-empty-list<RecordedPart>|null, 1: string|null} the order, or what is wrong with the times
     */
    private function byTime(array $parts): array
    {
        $sources = array_unique(array_map(static fn (RecordedPart $part): ?string => $part->startSource, $parts));

        if (count($sources) !== 1 || $sources[0] === null) {
            return [null, null];
        }

        usort($parts, static fn (RecordedPart $a, RecordedPart $b): int => $a->startedAt <=> $b->startedAt);

        foreach (new RecordedParts($parts, null)->gaps() as $index => $gap) {
            $before = $parts[$index];
            $after = $parts[$index + 1];

            if ($gap !== null && $after->startedAt > $before->startedAt) {
                continue;
            }

            return [null, $after->startedAt < $before->endedAt()
                ? "The times of “{$before->name}” and “{$after->name}” overlap, so they may be two copies of the same thing."
                : "“{$before->name}” and “{$after->name}” were recorded more than two hours apart, so they may not be one service."];
        }

        return [$parts, null];
    }

    /**
     * @param  non-empty-list<RecordedPart>  $parts
     * @return array{0: non-empty-list<RecordedPart>|null, 1: string|null} the order, or what is wrong with the numbers
     */
    private function byName(array $parts): array
    {
        $numbers = array_filter(array_map(static fn (RecordedPart $part): ?int => $part->number, $parts), static fn (?int $number): bool => $number !== null);

        if (count($numbers) !== count($parts)) {
            return [null, null];
        }

        usort($parts, static fn (RecordedPart $a, RecordedPart $b): int => $a->number <=> $b->number);
        sort($numbers);

        return $numbers === range(1, count($parts))
            ? [$parts, null]
            : [null, 'The numbers in the file names are not 1 to '.count($parts).', so a part may be missing or chosen twice.'];
    }

    /**
     * @param  array{name: string, path: string, full_path: string}  $file
     */
    private function measure(array $file, string $sha256, MediaType $type): RecordedPart
    {
        $name = $file['name'];
        $data = json_decode($this->probe(['-print_format', 'json', '-show_streams', '-show_format', $file['full_path']]), true);
        $audio = null;
        $video = null;

        foreach (is_array($data) && is_array($data['streams'] ?? null) ? $data['streams'] : [] as $stream) {
            if (($stream['codec_type'] ?? null) === 'audio') {
                $audio ??= $stream;
            } elseif (($stream['codec_type'] ?? null) === 'video' && (int) data_get($stream, 'disposition.attached_pic', 0) === 0) {
                $video ??= $stream;
            }
        }

        if ($audio === null && $video === null) {
            throw new RecordingPartsException("“{$name}” cannot be read. The recording, or the copy you made of it, may have stopped before it was finished.");
        }

        if ($audio === null) {
            throw new RecordingPartsException("“{$name}” has no sound.");
        }

        if ($type !== MediaType::Audio && $video === null) {
            throw new RecordingPartsException("“{$name}” has no picture.");
        }

        $stated = is_numeric(data_get($data, 'format.duration')) ? (float) $data['format']['duration'] : null;
        $ends = $this->streamEnds($file['full_path'], $stated, [$audio['index'], ...($video === null ? [] : [$video['index']])]);
        $measured = $ends === [] ? 0.0 : max($ends);

        if ($measured <= 0.0 || ($stated !== null && $measured < $stated - self::SHORTFALL_SECONDS)) {
            throw new RecordingPartsException("“{$name}” is incomplete: it stops before its end. Copy it again from the camera or computer that recorded it.");
        }

        [$startedAt, $startSource] = $this->start($name, $data);

        return new RecordedPart(
            name: $name,
            path: $file['path'],
            sha256: $sha256,
            bytes: (int) filesize($file['full_path']),
            // The join puts the next part after this length, stated or (for a recording that crashed) counted.
            durationSeconds: $stated ?? $measured,
            format: implode('|', array_map(static fn (?array $stream): string => $stream === null ? '' : implode(':', array_map(
                static fn (string $key): string => (string) ($stream[$key] ?? ''),
                ['index', 'codec_name', 'profile', 'width', 'height', 'sample_aspect_ratio', 'pix_fmt', 'r_frame_rate', 'sample_rate', 'channels'],
            )), [$video, $audio])),
            picture: $video === null ? null : $this->picture($video),
            streamsEndTogether: count($ends) < 2 || max($ends) - min($ends) <= self::STREAM_END_SECONDS,
            startedAt: $startedAt,
            startSource: $startSource,
            number: $this->number($name),
        );
    }

    /**
     * Where each stream's last packet ends. The end of the file is read first; the whole of it only when that
     * finds too little, as it does for a recording that states no length or cannot be searched.
     *
     * @param  list<int>  $streams
     * @return array<int, float>
     */
    private function streamEnds(string $path, ?float $stated, array $streams): array
    {
        if ($stated !== null && $stated > self::TAIL_SECONDS * 2) {
            $ends = $this->packetEnds($path, $streams, ['-read_intervals', sprintf('%.3F%%', $stated - self::TAIL_SECONDS)]);

            if ($ends !== [] && count($ends) === count($streams) && max($ends) >= $stated - self::SHORTFALL_SECONDS) {
                return $ends;
            }
        }

        return $this->packetEnds($path, $streams);
    }

    /**
     * @param  list<int>  $streams
     * @param  list<string>  $interval
     * @return array<int, float>
     */
    private function packetEnds(string $path, array $streams, array $interval = []): array
    {
        $ends = [];
        $lines = $this->probe([...$interval, '-show_entries', 'packet=stream_index,pts_time,duration_time', '-of', 'csv=p=0', $path]);

        foreach (explode("\n", $lines) as $line) {
            [$stream, $pts, $duration] = [...explode(',', trim($line)), null, null];

            if (is_numeric($stream) && is_numeric($pts) && in_array((int) $stream, $streams, true)) {
                $ends[(int) $stream] = max($ends[(int) $stream] ?? 0.0, (float) $pts + (is_numeric($duration) ? (float) $duration : 0.0));
            }
        }

        return $ends;
    }

    /**
     * When the recording began: the date and time a recorder puts in the name, in the church's own time, or
     * else what the file itself states.
     *
     * @return array{0: CarbonImmutable|null, 1: string|null}
     */
    private function start(string $name, mixed $data): array
    {
        if (preg_match('/(?<!\d)(20\d{2})[-_. ]?(\d{2})[-_. ]?(\d{2})(?:[-_. T]+|\s+at\s+)(\d{2})[-_.:]?(\d{2})[-_.:]?(\d{2})(?!\d)/i', $name, $match) === 1
            && checkdate((int) $match[2], (int) $match[3], (int) $match[1]) && $match[4] < 24 && $match[5] < 60 && $match[6] < 60) {
            return [
                CarbonImmutable::create((int) $match[1], (int) $match[2], (int) $match[3], (int) $match[4], (int) $match[5], (int) $match[6], 'Europe/London'),
                RecordedPart::TIME_FROM_NAME,
            ];
        }

        $stated = data_get($data, 'format.tags.creation_time');

        if (is_string($stated)) {
            $startedAt = rescue(static fn (): CarbonImmutable => CarbonImmutable::parse($stated, 'UTC'), null, false);

            // A camera whose clock was never set states 1904 or 1970.
            if ($startedAt instanceof CarbonImmutable && $startedAt->year >= 2000) {
                return [$startedAt, RecordedPart::TIME_FROM_FILE];
            }
        }

        return [null, null];
    }

    private function number(string $name): ?int
    {
        if (preg_match('/(?<![a-z])(?:part|pt|side)[\s._-]*(?:(\d{1,2})|([a-j]))(?![a-z\d])/i', $name, $match) !== 1) {
            return null;
        }

        return $match[1] !== '' ? (int) $match[1] : ord(strtolower($match[2])) - ord('a') + 1;
    }

    /** @param  array<string, mixed>  $stream */
    private function picture(array $stream): string
    {
        $shape = (string) ($stream['sample_aspect_ratio'] ?? '1:1');

        return sprintf('%dx%d %s', $stream['width'] ?? 0, $stream['height'] ?? 0, in_array($shape, ['0:1', 'N/A'], true) ? '1:1' : $shape);
    }

    /** @param  list<string>  $arguments */
    private function probe(array $arguments): string
    {
        $process = new Process([(string) config('media-processing.ffmpeg.ffprobe_path', '/usr/bin/ffprobe'), '-v', 'error', ...$arguments]);
        $process->setTimeout(600);
        $process->run();

        return $process->getOutput();
    }
}
