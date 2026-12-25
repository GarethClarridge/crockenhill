<?php

declare(strict_types=1);

namespace Tests\Feature\Monitoring;

use App\Models\User;
use App\Services\Monitoring\ErrorReport;
use ErrorException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Sentry\Attachment\Attachment;
use Sentry\Breadcrumb;
use Sentry\CheckInStatus;
use Sentry\Context\OsContext;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\ExceptionMechanism;
use Sentry\Frame;
use Sentry\Laravel\ServiceProvider;
use Sentry\SentrySdk;
use Sentry\Stacktrace;
use Sentry\State\Scope;
use Sentry\UserDataBag;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Concerns\RecordsErrorReports;
use Tests\TestCase;

class ErrorReportTest extends TestCase
{
    use RecordsErrorReports;
    use RefreshDatabase;

    /** Every item an event may hold. A new one has to be added here on purpose. */
    private const ALLOWED = [
        'environment', 'exception', 'level', 'platform', 'release', 'sdk', 'server_name', 'timestamp', 'transaction',
    ];

    #[Test]
    public function an_error_on_a_page_is_reported_without_anything_about_the_visitor(): void
    {
        $this->recordErrorReports();

        $this->visitABrokenPage()->assertInternalServerError();

        $report = $this->onlyReport();
        file_put_contents('/tmp/claude-0/s/450202343868/scratchpad/sample.txt', $this->sentToSentry()[0]."\n\n", FILE_APPEND);
        $this->assertEqualsCanonicalizing(self::ALLOWED, array_keys($report));
        $this->assertSame('commit-of-the-running-image', $report['release']);
        $this->assertSame('website', $report['server_name']);
        $this->assertSame('POST /broken/{person}', $report['transaction']);

        $exception = $this->errorIn($report);
        $this->assertSame(RuntimeException::class, $exception['type']);
        $this->assertSame(ErrorReport::WITHHELD, $exception['value']);
        $this->assertFalse($exception['mechanism']['handled']);

        $frame = array_last($exception['stacktrace']['frames']);
        $this->assertEqualsCanonicalizing(['filename', 'function', 'in_app', 'lineno'], array_keys($frame));
        $this->assertSame('/tests/Feature/Monitoring/ErrorReportTest.php', $frame['filename']);
        $this->assertTrue($frame['in_app']);

        $this->assertNothingPersonalWasSent();
    }

    /** The settings that stop Sentry gathering are a second lock. This opens them all, to test the first. */
    #[Test]
    public function nothing_personal_is_sent_even_when_sentry_gathers_everything_it_can(): void
    {
        $this->recordErrorReports([
            'default_integrations' => true,
            'send_default_pii' => true,
            'max_request_body_size' => 'always',
            'context_lines' => 5,
            'max_breadcrumbs' => 100,
            'server_name' => 'website',
            'breadcrumbs' => array_fill_keys(array_keys(config('sentry.breadcrumbs')), true),
        ]);

        $this->visitABrokenPage()->assertInternalServerError();

        $gathered = Event::createEvent();
        SentrySdk::getCurrentHub()->configureScope(function (Scope $scope) use (&$gathered): void {
            $gathered = $scope->applyToEvent($gathered);
        });
        $this->assertNotEmpty($gathered->getBreadcrumbs(), 'This test proves nothing unless Sentry gathered something.');
        $this->assertNotNull($gathered->getUser());

        $this->assertEqualsCanonicalizing(self::ALLOWED, array_keys($this->onlyReport()));
        $this->assertNothingPersonalWasSent();
    }

    #[Test]
    public function an_event_filled_with_personal_details_is_sent_without_them(): void
    {
        $this->recordErrorReports();

        $frame = new Frame('App\Example::handle', '/app/Example.php', 12, 'secret-raw', '/secret-path/Example.php', ['name' => 'secret-argument']);
        $frame->setPreContext(['secret-source'])->setContextLine('secret-source')->setPostContext(['secret-source']);

        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag(
            new RuntimeException('secret-message'),
            new Stacktrace([$frame]),
            new ExceptionMechanism('secret-mechanism', false, ['code' => 'secret-code']),
        )]);
        $event->setStacktrace(new Stacktrace([$frame]))
            ->setMessage('secret-message %s', ['secret-parameter'])
            ->setLogger('secret-logger')
            ->setTransaction('/secret-address')
            ->setModules(['secret-module' => '1'])
            ->setRequest(['url' => 'https://example.org/?token=secret-query', 'cookies' => ['a' => 'secret-cookie'], 'headers' => ['a' => ['secret-header']], 'data' => ['a' => 'secret-body']])
            ->setContext('laravel', ['secret-context' => 'secret-context'])
            ->setExtra(['session' => 'secret-session'])
            ->setTags(['person' => 'secret-tag', 'command' => 'mail:send secret-person@example.org'])
            ->setUser(new UserDataBag('secret-id', 'secret-email', '203.0.113.9', 'secret-username'))
            ->setOsContext(new OsContext('Linux', null, null, 'secret-host'))
            ->setFingerprint(['secret-fingerprint'])
            ->setBreadcrumb([new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'log', 'secret-log', ['bindings' => ['secret-binding']])]);
        $event->setAttachments([Attachment::fromBytes('secret-file.txt', 'secret-attachment')]);

        SentrySdk::getCurrentHub()->captureEvent($event);

        $this->assertSame([[
            'type' => RuntimeException::class,
            'value' => ErrorReport::WITHHELD,
            'stacktrace' => ['frames' => [['filename' => '/app/Example.php', 'lineno' => 12, 'in_app' => true, 'function' => 'App\Example::handle']]],
            'mechanism' => ['type' => 'generic', 'handled' => false],
        ]], $this->onlyReport()['exception']['values']);
        $this->assertStringNotContainsString('secret', $this->sentToSentry()[0]);
        $this->assertStringNotContainsString('203.0.113.9', $this->sentToSentry()[0]);
    }

    #[Test]
    public function an_error_in_a_background_job_is_reported(): void
    {
        $this->recordErrorReports();

        Queue::connection('database')->push(new BrokenJob('Gareth Exampleton'));
        app('queue.worker')->runNextJob('database', 'default', new WorkerOptions(maxTries: 1));

        $report = $this->onlyReport();
        file_put_contents('/tmp/claude-0/s/450202343868/scratchpad/sample.txt', $this->sentToSentry()[0]."\n\n", FILE_APPEND);
        $this->assertSame('commit-of-the-running-image', $report['release']);
        $this->assertSame(LogicFault::class, $this->errorIn($report)['type']);
        $this->assertContains(BrokenJob::class.'::handle', array_column($this->errorIn($report)['stacktrace']['frames'], 'function'));
        $this->assertNothingPersonalWasSent();
    }

    #[Test]
    public function an_error_in_a_command_is_reported_with_its_name_and_not_its_arguments(): void
    {
        $this->recordErrorReports();
        Artisan::command('broken:command {person}', fn () => throw new LogicFault('Gareth Exampleton'));

        $before = $_SERVER['argv'];

        try {
            $_SERVER['argv'] = ['artisan', 'broken:command', 'Gareth Exampleton'];
            $status = app(Kernel::class)->handle(new ArgvInput, new NullOutput);
        } finally {
            $_SERVER['argv'] = $before;
        }

        $this->assertSame(1, $status);
        $report = $this->onlyReport();
        file_put_contents('/tmp/claude-0/s/450202343868/scratchpad/sample.txt', $this->sentToSentry()[0]."\n\n", FILE_APPEND);
        $this->assertSame('commit-of-the-running-image', $report['release']);
        $this->assertSame(['command' => 'broken:command'], $report['tags']);
        $this->assertNothingPersonalWasSent();
    }

    #[Test]
    public function what_laravel_does_not_log_as_an_error_is_not_reported(): void
    {
        $this->recordErrorReports();
        Route::get('/broken/invalid', fn () => throw ValidationException::withMessages(['email' => 'Wrong']));
        Route::get('/broken/forbidden', fn () => abort(403));

        $this->get('/no-such-page/at/all')->assertNotFound();
        $this->getJson('/broken/invalid')->assertUnprocessable();
        $this->get('/broken/forbidden')->assertForbidden();
        $this->get('/church/members')->assertRedirect();

        $this->assertSame([], $this->sentToSentry());
    }

    #[Test]
    public function an_error_reported_and_then_thrown_is_one_report(): void
    {
        $this->recordErrorReports();
        Route::get('/broken/twice', function (): never {
            $fault = new LogicFault('Once is enough');
            report($fault);

            throw $fault;
        });

        $this->get('/broken/twice')->assertInternalServerError();

        $this->onlyReport();
    }

    #[Test]
    public function only_errors_are_sent(): void
    {
        $this->recordErrorReports();

        \Sentry\captureMessage('Gareth Exampleton');
        \Sentry\captureCheckIn('a-task', CheckInStatus::ok());
        \Sentry\logger()->info('Gareth Exampleton');
        \Sentry\logger()->flush();

        $this->assertSame([], $this->sentToSentry());
    }

    #[Test]
    public function requests_to_other_services_carry_nothing_from_sentry(): void
    {
        $this->recordErrorReports();
        Http::fake();

        Http::get('https://example.org');

        Http::assertSent(fn ($request): bool => ! $request->hasHeader('sentry-trace') && ! $request->hasHeader('baggage'));
    }

    #[Test]
    public function without_a_key_none_of_sentry_is_loaded(): void
    {
        $this->assertNull(config('sentry.dsn'));
        $this->assertNull($this->app->getProvider(ServiceProvider::class));
        $this->assertNull(SentrySdk::getCurrentHub()->getClient());

        $this->visitABrokenPage()->assertInternalServerError();
    }

    #[Test]
    public function a_mistyped_key_does_not_break_the_site(): void
    {
        $this->recordErrorReports(['dsn' => 'not a key']);

        $this->get('/up')->assertOk();
        $this->visitABrokenPage()->assertInternalServerError();

        $this->assertSame([], $this->sentToSentry());
    }

    /** @return array<string, array{string, ?string}> */
    public static function environments(): array
    {
        return [
            'the live site' => ['production', 'https://public-key@sentry.invalid/1'],
            'development' => ['local', null],
            'tests' => ['testing', null],
        ];
    }

    #[Test]
    #[DataProvider('environments')]
    public function only_the_live_site_uses_the_key(string $environment, ?string $key): void
    {
        $before = $_SERVER;

        try {
            $_SERVER['APP_ENV'] = $environment;
            $_SERVER['SENTRY_LARAVEL_DSN'] = 'https://public-key@sentry.invalid/1';
            $_SERVER['APP_RELEASE_IDENTIFIER'] = 'commit-of-the-running-image';
            $settings = require config_path('sentry.php');
        } finally {
            $_SERVER = $before;
        }

        $this->assertSame($key, $settings['dsn']);
        $this->assertSame('commit-of-the-running-image', $settings['release']);
    }

    /** An update that adds a switch turns it on unless config/sentry.php names it. */
    #[Test]
    public function everything_the_package_can_gather_is_switched_off(): void
    {
        $package = require base_path('vendor/sentry/sentry-laravel/config/sentry.php');

        foreach (['breadcrumbs', 'tracing'] as $group) {
            foreach (array_keys($package[$group]) as $switch) {
                if (! str_ends_with($switch, '_threshold_ms')) {
                    $this->assertFalse(config("sentry.{$group}.{$switch}"), "sentry.{$group}.{$switch}");
                }
            }
        }
    }

    #[Test]
    public function the_settings_survive_the_config_cache(): void
    {
        $cached = eval('return '.var_export(config('sentry'), true).';');

        $this->assertSame(config('sentry'), $cached);
        $this->assertIsCallable($cached['before_send']);
    }

    /** @return array<string, array{string, string}> */
    public static function messages(): array
    {
        return [
            'a missing property' => ['Attempt to read property "title" on null (View: /secret/file.blade.php)', 'Attempt to read property "title" on null. '],
            'a missing method' => ['Call to undefined method App\Models\Page::secret()', 'Call to undefined method App\Models\Page::secret(). '],
            'a wrong argument' => ['App\Example::run(): Argument #1 ($id) must be of type ?int, string given, called in /secret.php on line 3', 'App\Example::run(): Argument #1 ($id) must be of type ?int, string given. '],
            'a query with its values' => ['SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry \'secret@example.org\' for key \'email\' (SQL: insert into `users` (`email`) values (secret@example.org))', 'SQLSTATE[23000]. '],
            'a refused email' => ['Expected response code "250" but got code "550", with message "550 5.1.1 secret@example.org"', 'but got code "550". '],
            'a file name' => ['file_get_contents(/srv/Secret Preacher.mp3): Failed to open stream', ''],
            'a value that matches no case' => ['Unhandled match case \'Secret\'', ''],
            'anything the site says itself' => ['No preacher called Secret Person', ''],
        ];
    }

    #[Test]
    #[DataProvider('messages')]
    public function a_message_is_sent_only_where_its_wording_is_about_the_code(string $message, string $sent): void
    {
        $this->recordErrorReports();

        report(new ErrorException($message));

        $this->assertSame($sent.ErrorReport::WITHHELD, $this->errorIn($this->onlyReport())['value']);
    }

    /** One visit that puts something personal in each place Sentry looks. */
    private function visitABrokenPage(): TestResponse
    {
        Route::middleware('web')->post('/broken/{person}', function (Request $request, string $person): never {
            Log::info('Message to gareth.exampleton@example.org', ['person' => $person]);
            DB::select('select ? as person', ['Gareth Exampleton']);

            throw new RuntimeException("No talk by {$person} in /recordings/Gareth Exampleton.mp3, gareth.exampleton@example.org", 0, new LogicFault('Gareth Exampleton'));
        });

        return $this
            ->actingAs(User::factory()->create(['name' => 'Gareth Exampleton', 'email' => 'gareth.exampleton@example.org']))
            ->withSession(['note' => 'exampleton-session'])
            ->withCookie('choice', 'exampleton-cookie')
            ->withHeader('X-Example', 'exampleton-header')
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.9', 'PATH_INFO' => '/broken/Gareth%20Exampleton'])
            ->post('/broken/Gareth%20Exampleton?token=exampleton-query', ['message' => 'exampleton-body']);
    }

    private function assertNothingPersonalWasSent(): void
    {
        foreach ($this->sentToSentry() as $sent) {
            $this->assertDoesNotMatchRegularExpression('/exampleton|203\.0\.113\.9/i', $sent);
        }
    }
}

class LogicFault extends RuntimeException {}

class BrokenJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $person) {}

    public function handle(): void
    {
        throw new LogicFault("Could not write to {$this->person}");
    }
}
