<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\HistoricReleaseObjectStore;
use App\Contracts\HistoricSourceFilesystemInspector;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\EnsureUserIsMember;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceMergeProposal;
use App\Models\ChurchServiceReviewSession;
use App\Models\ChurchServiceSourceRecord;
use App\Models\LivestreamSegment;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\SermonProcessingStep;
use App\Models\ServiceSection;
use App\Models\SongVideo;
use App\Models\User;
use App\Presenters\PageCardPresenter;
use App\Presenters\PageImagePresenter;
use App\Presenters\RelatedPagePresenter;
use App\Seo\SermonArchiveSeoPresenter;
use App\Seo\SermonItemListPresenter;
use App\Services\Calendar\MeetingChangeNotices;
use App\Services\Calendar\NormalMeetingTimes;
use App\Services\Calendar\WeeklyMeetingCalendar;
use App\Services\ChurchService\OutputEdges\SongEnds\SpokenOutroRemoval;
use App\Services\ChurchService\OutputEdges\SongEnds\SpokenOutroSearch;
use App\Services\ChurchService\OutputEdges\SongEnds\VoiceLeftAtEnd;
use App\Services\ChurchService\SongEndOutro;
use App\Services\HistoricMedia\HistoricProcessingThroughput;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\HistoricMedia\HistoricStagingQueuePause;
use App\Services\Import\DarwinHistoricSourceFilesystemInspector;
use App\Services\Import\FilesystemHistoricReleaseObjectStore;
use App\Services\Import\HistoricImportMutationFreeze;
use App\Services\Import\LinuxHistoricSourceFilesystemInspector;
use App\Services\Media\Audio\SermonTranscriptReader;
use App\Services\Media\Audio\TranscriptStorageService;
use App\Services\Media\Video\BoundedFfmpeg;
use App\Services\Members\MemberAccess;
use App\Services\Processing\ProcessingRunAttempt;
use App\Services\Processing\ProcessingRunAttemptStack;
use App\Services\Public\MeetingListCache;
use App\Services\Public\PageImageCacheService;
use App\Services\Public\PageListCache;
use App\Services\Public\PreacherListCache;
use App\Services\Public\PublicMeetingReadModelCache;
use App\Services\Public\PublicPageReadModelCache;
use App\Services\Public\SermonRepository;
use App\Services\Sermon\SermonExposurePolicy;
use App\Services\Sermon\SermonStorageService;
use App\Sitemap\SermonSitemapPresenter;
use App\Support\BibleCanon;
use App\Support\CodeRevision;
use App\Support\ParallelTestingProcessLimiter;
use App\Support\RepositoryCommit;
use App\Support\WorkerCode;
use Closure;
use Faker\Factory as FakerFactory;
use Faker\Generator as FakerGenerator;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;
use RuntimeException;
use Sentry\Laravel\ServiceProvider as SentryServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        /**
         * Performance Optimization: Register core stateless repositories, services, and presenters
         * as singletons to reduce object instantiation overhead during the request cycle.
         */
        $this->app->singleton(PageImageCacheService::class);
        $this->app->singleton(PageImagePresenter::class);
        $this->app->singleton(PageCardPresenter::class);
        $this->app->singleton(RelatedPagePresenter::class);
        $this->app->singleton(PublicPageReadModelCache::class);
        $this->app->singleton(PublicMeetingReadModelCache::class);
        $this->app->singleton(SermonArchiveSeoPresenter::class);
        $this->app->singleton(BibleCanon::class);

        $this->app->bind(SongEndOutro::class, SpokenOutroSearch::class);
        $this->app->bind(VoiceLeftAtEnd::class, SpokenOutroRemoval::class);

        /**
         * HIR7: every write to a public release destination goes through this
         * boundary, so a test can substitute a deterministic one and production
         * cannot accidentally get an implementation that emulates a capability
         * the real store lacks.
         */
        $this->app->bind(HistoricReleaseObjectStore::class, FilesystemHistoricReleaseObjectStore::class);

        /**
         * HIR-D4 approved Darwin and production Linux and nothing else. An
         * unknown platform fails closed here rather than reaching a verifier
         * that would have to guess at mount and protection facts.
         */
        $this->app->bind(HistoricSourceFilesystemInspector::class, static fn (): HistoricSourceFilesystemInspector => match (PHP_OS_FAMILY) {
            'Darwin' => new DarwinHistoricSourceFilesystemInspector,
            'Linux' => new LinuxHistoricSourceFilesystemInspector,
            default => throw new RuntimeException(
                'Historic source acquisition is only supported on Darwin and Linux hosts; '
                .PHP_OS_FAMILY.' cannot expose the required mount and protection facts.'
            ),
        });

        /**
         * Performance Optimization: These collaborators carry request-level memoization,
         * so they should be shared within a single request / job lifecycle without
         * leaking state across long-running workers.
         */
        $this->app->scoped(MemberAccess::class);
        $this->app->scoped(SermonRepository::class);
        $this->app->scoped(PageListCache::class);
        $this->app->scoped(PreacherListCache::class);
        $this->app->scoped(MeetingListCache::class);
        $this->app->scoped(WeeklyMeetingCalendar::class);
        $this->app->scoped(NormalMeetingTimes::class);
        $this->app->scoped(MeetingChangeNotices::class);
        $this->app->scoped(SermonExposurePolicy::class);
        $this->app->scoped(SermonStorageService::class);
        $this->app->scoped(SermonTranscriptReader::class);
        $this->app->scoped(TranscriptStorageService::class);
        $this->app->scoped(SermonItemListPresenter::class);
        $this->app->scoped(SermonSitemapPresenter::class);
        $this->app->scoped(HistoricStagingContextRegistry::class);
        $this->app->scoped(HistoricImportMutationFreeze::class);

        $this->registerDeterministicFakerForVisualRegression();
        $this->registerErrorTracking();

        if ($this->app->runningInConsole()) {
            WorkerCode::recordBoot(RepositoryCommit::current());

            if (WorkerCode::isQueueWorker()) {
                WorkerCode::recordBootRevision(CodeRevision::compute(base_path()));
            }
        }
    }

    /**
     * Load Sentry only where it has a key. composer.json stops Laravel discovering the package, so
     * everywhere else none of it runs, and its performance tracing is never loaded at all.
     */
    private function registerErrorTracking(): void
    {
        if (filled(config('sentry.dsn'))) {
            $this->app->register(SentryServiceProvider::class);
        }
    }

    public function boot(): void
    {
        $this->freezeClockForVisualRegression();
        $this->registerStaleWorkerExit();
        $this->registerEncodeStopOnJobTimeout();
        $this->registerProcessingRunAttempts();
        $this->registerHistoricStagingQueueContext();
        $this->registerHistoricImportMutationFreeze();

        // An open page's requests go to Livewire's own address. Livewire repeats the page's checks
        // there only for the middleware it is told about, and of ours it knows only `auth`.
        Livewire::addPersistentMiddleware([EnsureEmailIsVerified::class, EnsureUserIsMember::class, EnsureUserIsAdmin::class]);

        if (! extension_loaded('gd')) {
            throw new RuntimeException(
                'Thumbnail generation requires the GD PHP extension. Install php-gd.'
            );
        }

        if (isset($_SERVER['argv']) && is_array($_SERVER['argv'])) {
            $_SERVER['argv'] = ParallelTestingProcessLimiter::apply($_SERVER['argv']);
            $_SERVER['argc'] = count($_SERVER['argv']);
        }

        $this->registerAccountEmails();

        Password::defaults(function () {
            return Password::min(12)
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised();
        });
    }

    private function registerHistoricImportMutationFreeze(): void
    {
        $guard = static function (): void {
            app(HistoricImportMutationFreeze::class)->assertMutationAllowed();
        };

        foreach ([
            ChurchService::class,
            ChurchServiceItem::class,
            ChurchServiceMergeProposal::class,
            ChurchServiceReviewSession::class,
            ChurchServiceSourceRecord::class,
            LivestreamSegment::class,
            MediaProcessingLog::class,
            Sermon::class,
            SermonProcessingStep::class,
            ServiceSection::class,
            SongVideo::class,
        ] as $model) {
            $model::saving($guard);
            $model::deleting($guard);
        }
    }

    /**
     * The emails Laravel sends about an account, in the church's words.
     */
    private function registerAccountEmails(): void
    {
        VerifyEmail::toMailUsing(static fn (User $user, string $url): MailMessage => (new MailMessage)
            ->subject('Confirm your email address')
            ->markdown('emails.verify-email', ['url' => $url, 'minutes' => config()->integer('auth.verification.expire', 60)]));

        ResetPassword::toMailUsing(static fn (User $user, string $token): MailMessage => (new MailMessage)
            ->subject('Choose a new password')
            ->markdown('emails.reset-password', [
                'url' => route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()]),
                'minutes' => config()->integer('auth.passwords.users.expire'),
            ]));
    }

    /**
     * Stop a worker whose checkout has moved past the commit it booted on, before it takes
     * another job: it would run the old code under the new commit's name. Every worker
     * container restarts on exit (`restart: unless-stopped`; Horizon's supervisor in
     * production), so the replacement boots on current code. A job already running finishes.
     *
     * Registered ahead of the staging pause, so a stale worker exits even while paused.
     */
    private function registerStaleWorkerExit(): void
    {
        Queue::looping(function (Looping $event): ?bool {
            if (! app(WorkerCode::class)->isStale()) {
                return null;
            }

            Log::warning('Queue worker is running code from an older commit; exiting so it restarts on current code', [
                'boot_commit' => WorkerCode::bootCommit(),
                'current_commit' => RepositoryCommit::current(),
                'queue' => $event->queue,
            ]);

            app('queue.worker')->shouldQuit = true;

            return false;
        });
    }

    private function registerEncodeStopOnJobTimeout(): void
    {
        Event::listen(static fn (JobTimedOut $event) => BoundedFfmpeg::stopRunning());
    }

    /**
     * Keep a run to its newest attempt. Registered ahead of the staging context, whose refusal fails
     * a job: one already dropped here must not mark the newer attempt's run as failed.
     */
    private function registerProcessingRunAttempts(): void
    {
        $this->app->singleton(ProcessingRunAttemptStack::class);

        Queue::createPayloadUsing(static fn (string $connection, ?string $queue, array $payload): array => ProcessingRunAttempt::payloadFor($payload));
        Queue::before(static fn (JobProcessing $event) => ProcessingRunAttempt::jobStarting($event->job));
        Event::listen(static fn (JobAttempted|JobTimedOut $event) => ProcessingRunAttempt::jobStopped($event->job));

        foreach ([LivestreamSegment::class, MediaProcessingLog::class, Sermon::class, SermonProcessingStep::class, ServiceSection::class, SongVideo::class] as $model) {
            $model::saving(static fn () => ProcessingRunAttempt::assertCurrent());
            $model::deleting(static fn () => ProcessingRunAttempt::assertCurrent());
        }
    }

    private function registerHistoricStagingQueueContext(): void
    {
        Queue::createPayloadUsing(fn (): array => app(HistoricStagingContextRegistry::class)->queuePayload());

        /**
         * Hold historic workers still while the staging volume is away.
         *
         * `Looping` fires before the worker fetches a job, and returning false
         * pauses that iteration rather than taking work. This is the only hook
         * that can stop a job being consumed: by `Queue::before` the job is
         * already reserved, and the worker fires it regardless of a release.
         *
         * Returning null rather than true when the worker may proceed leaves the
         * decision to any other listener — `until()` stops at the first
         * non-null response, and this listener has no opinion about workers it
         * does not serve.
         */
        Queue::looping(function (Looping $event): ?bool {
            try {
                return app(HistoricStagingQueuePause::class)->shouldPause((string) $event->queue)
                    ? false
                    : null;
            } catch (\Throwable $exception) {
                return $this->historicQueueGuardFailureDecision((string) $event->queue, $exception);
            }
        });

        Queue::before(function (JobProcessing $event): void {
            try {
                app(HistoricStagingContextRegistry::class)->activateQueuePayload(
                    $event->job->payload(),
                    $event->job->resolveName(),
                );
            } catch (\Throwable $exception) {
                /**
                 * This listener runs before the job fires, so an exception raised
                 * here never reaches the job's own `failed()` handler and the run
                 * it owns is never marked. On 2026-09-03 that stranded five
                 * historic runs reading `processing` with every queue empty and
                 * nothing in `failed_jobs` — indistinguishable from healthy
                 * queuing, and a state no retry path accepts.
                 *
                 * Failing the job routes through its `failed()` handler, which
                 * marks the run. The worker checks `isDeleted()` immediately after
                 * this event, so the job body never runs against unactivated
                 * staging configuration.
                 */
                Log::error('Historic staging activation failed; failing the job so its run is marked', [
                    'job' => $event->job->resolveName(),
                    'connection' => $event->connectionName,
                    'error' => $exception->getMessage(),
                ]);

                $event->job->fail($exception);
            }
        });

        /**
         * Both hooks close the same activation; they are told apart so D7's
         * instrumentation can say whether the job finished or threw when the
         * depth moved.
         */
        $deactivate = static fn (string $source): Closure => static function (JobProcessed|JobExceptionOccurred $event) use ($source): void {
            app(HistoricStagingContextRegistry::class)->deactivate($source, $event->job->resolveName());
        };

        Queue::after($deactivate(HistoricStagingContextRegistry::SOURCE_QUEUE_AFTER));
        Queue::exceptionOccurred($deactivate(HistoricStagingContextRegistry::SOURCE_QUEUE_EXCEPTION));
    }

    private function historicQueueGuardFailureDecision(string $queue, \Throwable $exception): ?bool
    {
        $servedQueues = array_values(array_filter(
            array_map(trim(...), explode(',', $queue)),
            static fn (string $name): bool => $name !== '',
        ));

        try {
            $historicQueues = array_values(app(HistoricProcessingThroughput::class)->configuredQueues());
        } catch (\Throwable $configurationException) {
            Log::error('Historic staging pause check and queue classification failed; holding worker', [
                'queue' => $queue,
                'error' => $exception->getMessage(),
                'classification_error' => $configurationException->getMessage(),
            ]);

            return false;
        }

        if (array_intersect($servedQueues, $historicQueues) === []) {
            Log::warning('Historic staging pause check failed for non-historic worker; allowing it to proceed', [
                'queue' => $queue,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        Log::error('Historic staging pause check failed; holding historic worker', [
            'queue' => $queue,
            'error' => $exception->getMessage(),
        ]);

        return false;
    }

    /**
     * Bind a seeded Faker generator so factory output is reproducible across runs.
     *
     * Why: Playwright visual-regression baselines require byte-identical seed data
     * between the run that captured the baseline and every subsequent verification
     * run. Unseeded faker produces different sentences, dates, and paragraph
     * lengths each time `db:seed` runs, which changes page heights and breaks
     * snapshot diffs even when the application code has not changed.
     */
    private function registerDeterministicFakerForVisualRegression(): void
    {
        $seed = config('playwright.seed');

        if ($seed === null || $seed === '') {
            return;
        }

        $this->app->singleton(FakerGenerator::class, function () use ($seed): FakerGenerator {
            $generator = FakerFactory::create(config('app.faker_locale', 'en_US'));
            $generator->seed((int) $seed);

            return $generator;
        });
    }

    /**
     * Freeze Carbon::now() to a fixed instant so time-windowed queries are stable.
     *
     * Why: CalendarController::index filters events within `now()` to
     * `now()->addMonths(6)`. As real-time ticks forward across event boundaries,
     * the set of events on /calendar changes, which changes page height and
     * breaks visual regression snapshots.
     */
    private function freezeClockForVisualRegression(): void
    {
        $frozen = config('playwright.frozen_now');

        if ($frozen === null || $frozen === '') {
            return;
        }

        Carbon::setTestNow(Carbon::parse($frozen));
    }
}
