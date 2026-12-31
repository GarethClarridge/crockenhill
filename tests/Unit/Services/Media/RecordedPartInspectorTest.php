<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media;

use App\Data\RecordedPart;
use App\Data\RecordedParts;
use App\Enums\MediaType;
use App\Exceptions\RecordingPartsException;
use App\Services\Media\RecordedPartInspector;
use App\Services\Media\Video\VideoStorageService;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingFixture;
use Tests\TestCase;

class RecordedPartInspectorTest extends TestCase
{
    private string $directory;

    private int $files = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'media-processing.ffmpeg.ffmpeg_path' => RecordingFixture::FFMPEG,
            'media-processing.ffmpeg.ffprobe_path' => '/usr/bin/ffprobe',
        ]);
        $this->directory = sys_get_temp_dir().'/recorded-parts-'.uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    /**
     * @param  list<string>  $names  as they were chosen, with parts of 2 seconds each
     * @param  list<string>  $expected
     */
    #[Test]
    #[DataProvider('settledOrders')]
    public function it_works_out_the_order_from_the_names(array $names, array $expected, string $order): void
    {
        $parts = $this->inspect(array_map(fn (string $name): array => $this->audio($name), $names), MediaType::Audio);

        $this->assertSame($expected, $this->names($parts));
        $this->assertSame($order, $parts->order);
        $this->assertNull($parts->problem);
    }

    /** @return array<string, array{list<string>, list<string>, string}> */
    public static function settledOrders(): array
    {
        return [
            'times' => [
                ['2026-02-22 10-31-05.wav', '2026-02-22 10-25-00.wav'],
                ['2026-02-22 10-25-00.wav', '2026-02-22 10-31-05.wav'],
                RecordedParts::ORDER_FROM_TIMES,
            ],
            'numbers' => [
                ['Service part 3.wav', 'Service Part 1.wav', 'Service pt2.wav'],
                ['Service Part 1.wav', 'Service pt2.wav', 'Service part 3.wav'],
                RecordedParts::ORDER_FROM_NAMES,
            ],
            'sides of a tape' => [
                ['side-B.wav', 'side-A.wav'],
                ['side-A.wav', 'side-B.wav'],
                RecordedParts::ORDER_FROM_NAMES,
            ],
        ];
    }

    /** @param  list<string>  $names */
    #[Test]
    #[DataProvider('unsettledOrders')]
    public function it_leaves_the_order_to_a_person_when_nothing_settles_it(array $names, string $problem): void
    {
        $parts = $this->inspect(array_map(fn (string $name): array => $this->audio($name), $names), MediaType::Audio);

        $this->assertNull($parts->order);
        $this->assertStringContainsString($problem, (string) $parts->problem);
        $this->assertCount(count($names), $parts->parts);
    }

    /** @return array<string, array{list<string>, string}> */
    public static function unsettledOrders(): array
    {
        return [
            'nothing to go on' => [['morning.wav', 'evening.wav'], 'do not say when they were recorded'],
            'only one has a time' => [['2026-02-22 10-25-00.wav', 'rest.wav'], 'do not say when they were recorded'],
            'a word that only looks like a part' => [['party 1.wav', 'depart 2.wav'], 'do not say when they were recorded'],
            'a missing number' => [['part 1.wav', 'part 3.wav'], 'a part may be missing'],
            'the same number twice' => [['a part 1.wav', 'b part 1.wav'], 'a part may be missing'],
            'the same start' => [['2026-02-22 10-25-00.wav', 'copy 2026-02-22 10-25-00.wav'], 'overlap'],
            'two services' => [['2026-02-22 10-25-00.wav', '2026-02-22 18-25-00.wav'], 'may not be one service'],
            'times against numbers' => [['part 1 2026-02-22 10-31-00.wav', 'part 2 2026-02-22 10-25-00.wav'], 'disagree'],
        ];
    }

    #[Test]
    public function it_uses_the_time_in_the_file_when_the_name_has_none_and_measures_the_gap(): void
    {
        $parts = $this->inspect([
            $this->video('b.mp4', 2, creationTime: '2026-06-07T09:32:00Z'),
            $this->video('a.mp4', 2, creationTime: '2026-06-07T09:30:00Z'),
        ]);

        $this->assertSame(['a.mp4', 'b.mp4'], $this->names($parts));
        $this->assertSame(RecordedPart::TIME_FROM_FILE, $parts->parts[0]->startSource);
        $this->assertEqualsWithDelta(118, $parts->gaps()[0], 0.2);
        $this->assertTrue($parts->canBeCopied());
    }

    #[Test]
    public function a_time_in_the_file_gives_no_gap_when_the_camera_may_have_stamped_the_end(): void
    {
        $parts = $this->inspect([
            $this->video('a.mp4', 2, creationTime: '2026-06-07T09:30:00Z'),
            $this->video('b.mp4', 70, creationTime: '2026-06-07T09:40:00Z'),
        ]);

        $this->assertSame(RecordedParts::ORDER_FROM_TIMES, $parts->order);
        $this->assertSame([null], $parts->gaps());
    }

    #[Test]
    public function a_time_in_a_name_is_the_churchs_own_time(): void
    {
        $parts = $this->inspect([$this->audio('2026-06-07 10-30-00.wav'), $this->audio('2026-06-07 10-31-00.wav')], MediaType::Audio);

        $this->assertSame('2026-06-07 09:30:00', $parts->parts[0]->startedAt?->utc()->toDateTimeString());
    }

    #[Test]
    public function parts_in_different_formats_cannot_be_copied(): void
    {
        $parts = $this->inspect([
            $this->video('part 1.mp4', 2),
            $this->video('part 2.mp4', 2, arguments: ['-ar', '44100']),
        ]);

        $this->assertFalse($parts->canBeCopied());
    }

    #[Test]
    public function only_parts_whose_streams_count_time_alike_can_be_copied(): void
    {
        $mp4 = $this->video('part 1.mp4', 2);
        $mkv = $this->video('part 1.mkv', 2);

        $this->assertFalse($this->inspect([$mp4, ['name' => 'part 2.mkv'] + $mkv])->canBeCopied());
        // Parts from one camera differ in length and content, but not in how they count time.
        $this->assertTrue($this->inspect([$mp4, $this->video('part 2.mp4', 5)])->canBeCopied());
        $this->assertTrue($this->inspect([$mkv, $this->video('part 2.mkv', 5)])->canBeCopied());
    }

    #[Test]
    public function a_part_whose_sound_stops_early_cannot_be_copied_unless_it_is_last(): void
    {
        $short = $this->video('short.mp4', 3, arguments: ['-af', 'atrim=0:2']);
        $whole = $this->video('whole.mp4', 3);

        $parts = $this->inspect([$short, $whole]);
        $this->assertFalse($parts->canBeCopied());
        $this->assertTrue($parts->withMoved(0, 1)->canBeCopied());
    }

    #[Test]
    public function a_recording_that_crashed_and_states_no_length_is_measured(): void
    {
        $crashed = $this->file('part 1.mkv');
        // Written to a pipe, so the length is never filled in: what a crash leaves behind.
        file_put_contents($crashed['full_path'], RecordingFixture::ffmpeg([
            '-f', 'lavfi', '-i', 'color=c=red:s=64x48:r=25:d=3', '-f', 'lavfi', '-i', 'sine=duration=3',
            '-c:v', 'libx264', '-c:a', 'aac', '-f', 'matroska', '-',
        ]));

        $parts = $this->inspect([$crashed, $this->video('part 2.mkv', 2)]);

        $this->assertEqualsWithDelta(3.0, $parts->parts[0]->durationSeconds, 0.1);
    }

    /** @param  callable(self): array{0: list<array{name: string, path: string, full_path: string}>, 1?: MediaType}  $files */
    #[Test]
    #[DataProvider('refusals')]
    public function it_refuses_files_that_cannot_make_one_recording(callable $files, string $message): void
    {
        $this->expectException(RecordingPartsException::class);
        $this->expectExceptionMessage($message);

        $this->inspect(...$files($this));
    }

    /** @return array<string, array{callable, string}> */
    public static function refusals(): array
    {
        return [
            'one file' => [fn (self $test): array => [[$test->audio('a.wav')], MediaType::Audio], 'Only one file was sent'],
            'too many' => [fn (self $test): array => [array_fill(0, 11, ['name' => 'a', 'path' => 'a', 'full_path' => '/a'])], 'at most 10 parts'],
            'an empty file' => [function (self $test): array {
                $empty = $test->file('part 2.mp4');
                touch($empty['full_path']);

                return [[$test->video('part 1.mp4', 1), $empty]];
            }, '“part 2.mp4” is missing or empty'],
            'the same recording twice' => [function (self $test): array {
                $file = $test->audio('part 1.wav');

                return [[$file, ['name' => 'part 2.wav'] + $file], MediaType::Audio];
            }, '“part 1.wav” and “part 2.wav” are the same recording'],
            'a file that is not a recording' => [function (self $test): array {
                $broken = $test->file('part 2.mp4');
                file_put_contents($broken['full_path'], 'not a video');

                return [[$test->video('part 1.mp4', 1), $broken]];
            }, '“part 2.mp4” cannot be read'],
            'a copy that was cut off' => [function (self $test): array {
                $cut = $test->video('part 2.mp4', 40, arguments: ['-movflags', '+faststart']);
                file_put_contents($cut['full_path'], substr((string) file_get_contents($cut['full_path']), 0, (int) (filesize($cut['full_path']) / 2)));

                return [[$test->video('part 1.mp4', 1), $cut]];
            }, '“part 2.mp4” is incomplete'],
            'no sound' => [fn (self $test): array => [[$test->video('part 1.mp4', 1), $test->video('part 2.mp4', 1, arguments: ['-an'])]], '“part 2.mp4” has no sound'],
            'no picture' => [fn (self $test): array => [[$test->video('part 1.mp4', 1), $test->audio('part 2.wav')]], '“part 2.wav” has no picture'],
            'pictures of different sizes' => [fn (self $test): array => [[$test->video('part 1.mp4', 1), $test->video('part 2.mp4', 1, size: '96x48')]], '“part 1.mp4” is 64x48, “part 2.mp4” is 96x48'],
        ];
    }

    #[Test]
    public function the_size_limit_is_for_all_the_parts_together(): void
    {
        $files = [$this->audio('part 1.wav'), $this->audio('part 2.wav')];
        config(['media-processing.types.audio.max_file_size' => (int) (filesize($files[0]['full_path']) * 1.5)]);

        $this->expectExceptionMessage('Together, the parts are over the limit');

        $this->inspect($files, MediaType::Audio);
    }

    #[Test]
    public function it_refuses_when_the_disk_has_too_little_space_for_the_join(): void
    {
        $storage = $this->createMock(VideoStorageService::class);
        $storage->method('validateStorageSpace')->willReturn(false);
        $this->app->instance(VideoStorageService::class, $storage);

        $this->expectExceptionMessage('does not have enough free space');

        $this->inspect([$this->audio('part 1.wav'), $this->audio('part 2.wav')], MediaType::Audio);
    }

    /** @param  list<array{name: string, path: string, full_path: string}>  $files */
    private function inspect(array $files, MediaType $type = MediaType::Livestream): RecordedParts
    {
        return app(RecordedPartInspector::class)->inspect($files, $type);
    }

    /** @return list<string> */
    private function names(RecordedParts $parts): array
    {
        return array_map(static fn (RecordedPart $part): string => $part->name, $parts->parts);
    }

    /** @return array{name: string, path: string, full_path: string} */
    private function file(string $name): array
    {
        $path = sprintf('%d.%s', ++$this->files, pathinfo($name, PATHINFO_EXTENSION));

        return ['name' => $name, 'path' => $path, 'full_path' => $this->directory.'/'.$path];
    }

    /** @return array{name: string, path: string, full_path: string} */
    private function audio(string $name): array
    {
        $file = $this->file($name);
        RecordingFixture::audio($file['full_path'], 2, 400 + $this->files);

        return $file;
    }

    /**
     * @param  list<string>  $arguments
     * @return array{name: string, path: string, full_path: string}
     */
    private function video(string $name, float $seconds, string $size = '64x48', ?string $creationTime = null, array $arguments = []): array
    {
        $file = $this->file($name);
        RecordingFixture::video($file['full_path'], $seconds, $this->files % 2 === 0 ? 'red' : 'blue', $size, arguments: [
            ...($creationTime === null ? [] : ['-metadata', "creation_time={$creationTime}"]), ...$arguments,
        ]);

        return $file;
    }
}
