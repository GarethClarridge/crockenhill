<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Exceptions\VideoProcessingException;
use App\Services\Media\Video\BoundedFfmpeg;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** An encode that hung held its worker for ever: `exec()` had no limit (#1506). */
class BoundedFfmpegTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/bounded-ffmpeg-'.uniqid();
        File::ensureDirectoryExists($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    #[Test]
    public function an_encode_is_stopped_at_its_limit_with_the_processes_it_started(): void
    {
        Config::set('media-processing.video_extraction.encode_timeout_seconds', 1);
        $this->encoder("sleep 60 &\necho \$! > {$this->directory}/child\necho started >&2\nwait");
        $startedAt = microtime(true);

        try {
            app(BoundedFfmpeg::class)->run([], 'paired section encode');
            $this->fail('The encode outlived its limit.');
        } catch (VideoProcessingException $exception) {
            $this->assertSame('FFmpeg paired section encode was stopped at its limit of 1 seconds: started', $exception->getMessage());
        }

        $this->assertLessThan(8, microtime(true) - $startedAt);
        $this->assertChildIsGone();
    }

    #[Test]
    public function a_job_that_runs_out_of_time_stops_its_encode(): void
    {
        $this->encoder("sleep 60 &\necho \$! > {$this->directory}/child\nwait");
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static fn () => event(new JobTimedOut('redis', self::createStub(Job::class))));
        pcntl_alarm(1);
        $startedAt = microtime(true);

        try {
            app(BoundedFfmpeg::class)->run([], 'paired section encode');
            $this->fail('The encode outlived its job.');
        } catch (VideoProcessingException) {
            $this->assertLessThan(8, microtime(true) - $startedAt);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
        }

        $this->assertChildIsGone();
    }

    #[Test]
    public function what_the_encoder_wrote_is_returned_and_a_failure_carries_it(): void
    {
        $this->encoder('echo "$1" >&2; exit "$2"');

        $this->assertSame("it's 1 'part'", app(BoundedFfmpeg::class)->run(["it's 1 'part'", '0'], 'cut'));

        $this->expectExceptionObject(new VideoProcessingException('FFmpeg cut failed: bad input'));
        app(BoundedFfmpeg::class)->run(['bad input', '3'], 'cut');
    }

    private function encoder(string $script): void
    {
        file_put_contents("{$this->directory}/ffmpeg", "#!/bin/sh\n{$script}\n");
        chmod("{$this->directory}/ffmpeg", 0755);
        Config::set('media-processing.ffmpeg.ffmpeg_path', "{$this->directory}/ffmpeg");
    }

    private function assertChildIsGone(): void
    {
        $pid = (int) file_get_contents("{$this->directory}/child");
        $this->assertGreaterThan(0, $pid);

        for ($wait = 0; $wait < 20 && posix_kill($pid, 0) && ! str_contains((string) @file_get_contents("/proc/{$pid}/stat"), ') Z '); $wait++) {
            usleep(100_000);
        }

        $this->assertTrue(! posix_kill($pid, 0) || str_contains((string) @file_get_contents("/proc/{$pid}/stat"), ') Z '), 'The encode left a process running.');
    }
}
