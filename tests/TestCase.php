<?php

declare(strict_types=1);

namespace Tests;

use App\Services\HistoricMedia\HistoricStagingGuard;
use App\Services\Public\MeetingListCache;
use App\Services\Public\PageListCache;
use App\Services\Public\PreacherListCache;
use App\Services\Public\SermonRepository;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Testing\WithCachedCommands;
use Illuminate\Foundation\Testing\WithCachedConfig;
use Illuminate\Foundation\Testing\WithCachedEvents;
use Illuminate\Foundation\Testing\WithCachedRoutes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use ReflectionMethod;

abstract class TestCase extends BaseTestCase
{
    use WithCachedCommands;
    use WithCachedConfig;
    use WithCachedEvents;
    use WithCachedRoutes;

    private const TEST_OPENAI_API_KEY = 'testy-test-key';

    private const TEST_OPENAI_BASE_URI = 'http://127.0.0.1:1/v1';

    private static bool $viewCacheCleared = false;

    private static bool $publicDiskCreated = false;

    /**
     * Never true in a test class: Laravel seeds only when that class is the first to touch a
     * worker's database, and then the seeded rows stay for every later test on that worker.
     * Tests that require seeded data should call the relevant seeders explicitly.
     *
     * @var bool
     */
    protected $seed = false;

    /**
     * Setup the test environment.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->forceSafeOpenAiTestConfiguration();
        $this->preventPwnedPasswordsNetworkCall();

        // Fail loudly on any unmocked Laravel Http facade call rather than
        // letting it hang on a real external request. Tests that need an HTTP
        // response set their own Http::fake([...]), which overrides this.
        Http::preventStrayRequests();

        // VIDEO_EXTRACTION_ENCODER=h264_videotoolbox with HOST_FFMPEG_URL runs the cut
        // suites through the Mac's hardware encoder (scripts/ffmpeg_host_server.py).
        $hostFfmpeg = config('media-processing.video_extraction.host_ffmpeg.url');
        if (is_string($hostFfmpeg) && $hostFfmpeg !== '') {
            Http::allowStrayRequests([rtrim($hostFfmpeg, '/').'/run']);
        }

        // Clear compiled views once per process to prevent stale cached
        // class references after component refactors.
        if (! self::$viewCacheCleared) {
            $this->artisan('view:clear');
            self::$viewCacheCleared = true;
        }

        // A fresh checkout has no public disk folder, which the app reads as a
        // detached media volume (TalkSpeakerService) even when a test fakes the
        // disk. Production's image creates it. Forced, so parallel workers
        // creating it together do not fail.
        if (! self::$publicDiskCreated) {
            File::makeDirectory(storage_path('app/public'), 0755, true, true);
            self::$publicDiskCreated = true;
        }

        $this->app->forgetInstance(SermonRepository::class);
        $this->app->forgetInstance(PageListCache::class);
        $this->app->forgetInstance(PreacherListCache::class);
        $this->app->forgetInstance(MeetingListCache::class);

        // HistoricStagingGuard caches its pristine disk baseline in a static
        // property, deliberately outliving any one instance in production (see
        // its docblock). Many tests configure different disk roots within one
        // PHP process, so without this reset the first test to activate a
        // historic staging context would poison every later one.
        HistoricStagingGuard::resetBaselineForTesting();

        Cache::flush();
    }

    /**
     * Run a job as the queue does: the container supplies every service handle() states, except the
     * ones given here, which fill its first parameters in order.
     */
    protected function handleJob(object $job, mixed ...$services): void
    {
        $parameters = array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            (new ReflectionMethod($job, 'handle'))->getParameters(),
        );
        $given = array_combine(array_slice($parameters, 0, count($services)), array_values($services));

        $this->app->call([$job, 'handle'], $given);
    }

    /**
     * Rebind the breach verifier so password validation never reaches
     * api.pwnedpasswords.com during the suite.
     *
     * Production keeps Password::defaults()->uncompromised() byte-for-byte
     * (see AppServiceProvider). Only the test container swaps the verifier for
     * a no-network fake that treats every password as not-breached. A test
     * that genuinely needs to assert breach rejection can rebind locally.
     */
    private function preventPwnedPasswordsNetworkCall(): void
    {
        $this->app->instance(UncompromisedVerifier::class, new class implements UncompromisedVerifier
        {
            /**
             * @param  array<string, mixed>  $data
             */
            public function verify($data): bool
            {
                return true;
            }
        });
    }

    private function forceSafeOpenAiTestConfiguration(): void
    {
        putenv('OPENAI_API_KEY='.self::TEST_OPENAI_API_KEY);
        putenv('OPENAI_BASE_URL='.self::TEST_OPENAI_BASE_URI);
        $_ENV['OPENAI_API_KEY'] = self::TEST_OPENAI_API_KEY;
        $_ENV['OPENAI_BASE_URL'] = self::TEST_OPENAI_BASE_URI;
        $_SERVER['OPENAI_API_KEY'] = self::TEST_OPENAI_API_KEY;
        $_SERVER['OPENAI_BASE_URL'] = self::TEST_OPENAI_BASE_URI;

        config([
            'openai.api_key' => self::TEST_OPENAI_API_KEY,
            'openai.base_uri' => self::TEST_OPENAI_BASE_URI,
            'media-processing.transcription.openai_api_key' => self::TEST_OPENAI_API_KEY,
            'media-processing.analysis.openai_api_key' => self::TEST_OPENAI_API_KEY,
        ]);
    }

    /**
     * Clean up per-worker sitemap files written during parallel test runs.
     */
    protected function tearDown(): void
    {
        $token = config('app.test_token');
        if ($token !== null) {
            $path = public_path("sitemap-test-{$token}.xml");
            if (file_exists($path)) {
                unlink($path);
            }
        }

        parent::tearDown();
    }
}
