<?php

declare(strict_types=1);

namespace Tests\Feature\Health;

use App\Models\MediaProcessingLog;
use App\Models\User;
use App\Services\Media\TempDiskSpace;
use App\Services\Monitoring\ErrorReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Spatie\Health\Models\HealthCheckResultHistoryItem;
use Spatie\Health\ResultStores\ResultStore;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Concerns\RecordsErrorReports;
use Tests\TestCase;
use Throwable;

/**
 * Production refused every email for six months (#1437). The refused warning crashed `health:check`
 * before it stored its results, and the only alert about it was another email.
 */
class RefusedEmailTest extends TestCase
{
    use RecordsErrorReports;
    use RefreshDatabase;

    private ?Throwable $refusal = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();

        Http::fake([
            '*/sitemap.xml' => Http::response('<urlset></urlset>', 200),
            '*/church/members' => Http::response('', 302),
            '*' => Http::response('<html><body>Crockenhill Baptist Church</body></html>', 200),
        ]);

        Mail::extend('fallible', fn (): AbstractTransport => new class(fn (): ?Throwable => $this->refusal) extends AbstractTransport
        {
            /** @param  \Closure(): ?Throwable  $refusal */
            public function __construct(private readonly \Closure $refusal)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                if (($refusal = ($this->refusal)()) instanceof Throwable) {
                    throw $refusal;
                }
            }

            public function __toString(): string
            {
                return 'fallible';
            }
        });

        config([
            'mail.default' => 'fallible',
            'mail.mailers.fallible' => ['transport' => 'fallible'],
            'health.notifications.mail.to' => 'admin@example.org',
            // A floor far beyond any real disk, so there is always a failure to warn about.
            'media-processing.storage.temp_disk_min_free_gb' => 1_000_000,
        ]);

        // Free space cannot be measured in a folder nothing has written to yet.
        File::ensureDirectoryExists(TempDiskSpace::path());

        $this->refusal = new TransportException('Unable to send an email: Forbidden (code 401).');
    }

    #[Test]
    public function a_refused_warning_neither_fails_the_health_check_nor_loses_its_results(): void
    {
        $this->artisan('health:check')->assertSuccessful();

        $this->assertSame('failed', $this->latestStatus('TempDiskSpace'));
    }

    #[Test]
    public function the_health_page_shows_that_email_is_refused_until_one_is_accepted(): void
    {
        $this->checkTwice();
        $this->assertSame('failed', $this->latestStatus('EmailDelivery'));

        $this->refusal = null;
        $this->travel(61)->minutes();
        $this->checkTwice();
        $this->assertSame('ok', $this->latestStatus('EmailDelivery'));
    }

    /** scripts/release.sh clears the cache. A green check sends no warning, so it would never find out. */
    #[Test]
    public function a_release_does_not_hide_that_email_is_refused(): void
    {
        $this->checkTwice();

        $this->artisan('cache:clear')->assertSuccessful();
        $this->travel(5)->minutes();
        $this->artisan('health:check', ['--no-notification' => true])->assertSuccessful();
        $this->assertSame('failed', $this->latestStatus('EmailDelivery'));

        $this->refusal = null;
        $this->travel(5)->minutes();
        $this->checkTwice();
        $this->assertSame('ok', $this->latestStatus('EmailDelivery'));
    }

    #[Test]
    public function a_long_outage_is_logged_once(): void
    {
        $log = Log::spy();

        foreach (range(1, 3) as $hour) {
            $this->artisan('health:check')->assertSuccessful();
            $this->artisan('cache:clear')->assertSuccessful();
            $this->travel(61)->minutes();
        }

        $log->shouldHaveReceived('error')
            ->withArgs(fn (string $message): bool => str_contains($message, 'email was refused'))
            ->once();
    }

    /** Sentry sends its own email, so it can say that the website's email is refused. */
    #[Test]
    public function each_outage_is_reported_to_sentry_once(): void
    {
        $this->recordErrorReports();

        $this->checkTwice();
        $this->travel(61)->minutes();
        $this->checkTwice();

        file_put_contents('/tmp/claude-0/s/450202343868/scratchpad/health.txt', json_encode(array_map(fn ($r) => array_column($r['exception']['values'], 'type'), $this->errorReports()), JSON_PRETTY_PRINT));
        $this->assertSame(['code 401. '.ErrorReport::WITHHELD], $this->reportedRefusals());
        $this->assertSame('failed', $this->latestStatus('EmailDelivery'));

        $this->refusal = null;
        $this->travel(61)->minutes();
        $this->checkTwice();
        $this->refusal = new TransportException('Unable to send an email to admin@example.org: Forbidden (code 401).');
        $this->travel(61)->minutes();
        $this->checkTwice();

        $this->assertCount(2, $this->reportedRefusals(), 'A new outage is a new report.');
        $this->assertStringNotContainsString('admin@example.org', implode('', $this->sentToSentry()));
    }

    #[Test]
    public function a_stopped_recording_is_emailed_once_however_long_the_email_is_delayed(): void
    {
        $this->stoppedRecording();
        $this->checkTwice();
        $this->travel(1)->days();
        $this->checkTwice();
        $this->assertSame('failed', $this->latestStatus('UnfinishedRecordings'), 'A refused email has told nobody.');

        $this->refusal = null;
        $this->travel(1)->days();
        $this->checkTwice();
        $this->assertSame('warning', $this->latestStatus('UnfinishedRecordings'));

        $this->artisan('cache:clear')->assertSuccessful();
        $this->travel(1)->days();
        $this->checkTwice();
        $this->assertSame('warning', $this->latestStatus('UnfinishedRecordings'), 'A release must not repeat the email.');
    }

    #[Test]
    public function a_recording_that_stops_just_after_another_warning_waits_for_the_next_email(): void
    {
        $this->refusal = null;
        $this->artisan('health:check')->assertSuccessful();

        $this->travel(5)->minutes();
        $this->stoppedRecording();
        $this->checkTwice();
        $this->assertSame('failed', $this->latestStatus('UnfinishedRecordings'), 'Health emails are an hour apart, so none has named it yet.');

        $this->travel(61)->minutes();
        $this->checkTwice();
        $this->assertSame('warning', $this->latestStatus('UnfinishedRecordings'));
    }

    #[Test]
    public function a_failure_that_is_not_a_refused_email_still_surfaces(): void
    {
        $this->refusal = new RuntimeException('A fault in the notification itself');

        $this->expectExceptionMessage('A fault in the notification itself');

        $this->artisan('health:check')->run();
    }

    #[Test]
    public function an_account_email_that_is_refused_shows_on_the_health_page_too(): void
    {
        $user = User::factory()->create();

        try {
            // The test email in docs/plans/PROD-ACTIONS-PENDING.md, item 15.
            Password::sendResetLink(['email' => $user->email]);
            $this->fail('Only the health check may carry on past a refused email.');
        } catch (TransportException) {
        }

        $this->artisan('health:check', ['--no-notification' => true])->assertSuccessful();

        $this->assertSame('failed', $this->latestStatus('EmailDelivery'));
    }

    #[Test]
    public function the_members_home_tells_an_admin_and_nobody_else(): void
    {
        $this->checkTwice();

        $this->actingAs(User::factory()->crockenhillAdmin()->create())
            ->get('/church/members')
            ->assertOk()
            ->assertSeeText('Something on the website needs fixing')
            ->assertSeeText('the website cannot send email')
            ->assertSee(route('health'));

        $this->actingAs(User::factory()->create(['is_admin' => false, 'email_verified_at' => now()]))
            ->get('/church/members')
            ->assertOk()
            ->assertDontSeeText('Something on the website needs fixing');
    }

    #[Test]
    public function the_members_home_says_nothing_when_no_check_has_failed(): void
    {
        HealthCheckResultHistoryItem::query()->delete();

        $this->actingAs(User::factory()->crockenhillAdmin()->create())
            ->get('/church/members')
            ->assertOk()
            ->assertDontSeeText('Something on the website needs fixing');
    }

    /**
     * Without Redis, as here, checks of it report errors of their own.
     *
     * @return list<string>
     */
    private function reportedRefusals(): array
    {
        return collect($this->errorReports())
            ->map($this->errorIn(...))
            ->where('type', TransportException::class)
            ->pluck('value')
            ->values()
            ->all();
    }

    private function stoppedRecording(): void
    {
        MediaProcessingLog::factory()->livestream()->processing()->create(['updated_at' => now()->subHours(20)]);
    }

    /** The second check reports what sending the first one's warning found. The store tells runs apart by the second. */
    private function checkTwice(): void
    {
        $this->artisan('health:check')->assertSuccessful();
        $this->travel(5)->minutes();
        $this->artisan('health:check')->assertSuccessful();
    }

    private function latestStatus(string $check): ?string
    {
        return collect(app(ResultStore::class)->latestResults()?->storedCheckResults ?? [])
            ->firstWhere('name', $check)?->status;
    }
}
