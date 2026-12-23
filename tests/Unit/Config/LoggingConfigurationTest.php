<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LoggingConfigurationTest extends TestCase
{
    /** @var array<string, array{env: string|null, server: string|null, process: string|false}> */
    private array $previous = [];

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/logging-configuration-'.bin2hex(random_bytes(6));
        File::makeDirectory($this->directory);
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $name => $value) {
            putenv($value['process'] === false ? $name : "{$name}={$value['process']}");

            if ($value['env'] === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $value['env'];
            }

            if ($value['server'] === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $value['server'];
            }
        }

        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function default_channels_respect_the_log_level_environment_variable(): void
    {
        $channels = $this->channelsWith(['LOG_LEVEL' => 'warning']);

        $this->assertSame('warning', $channels['single']['level']);
        $this->assertSame('warning', $channels['daily']['level']);
        $this->assertSame('warning', $channels['syslog']['level']);
        $this->assertSame('warning', $channels['errorlog']['level']);
    }

    /**
     * IR7: a release replaces the container and Docker's copy of its log with it, and a scheduled
     * command's output reaches neither. The daily file is on a volume, so both survive there.
     */
    #[Test]
    public function the_production_stack_writes_to_the_error_log_and_a_month_of_daily_files(): void
    {
        $channels = $this->channelsWith(['LOG_STACK' => 'errorlog,daily', 'LOG_DAILY_DAYS' => '30']);

        $this->assertSame(['errorlog', 'daily'], $channels['stack']['channels']);
        $this->assertSame(30, $channels['daily']['days']);
    }

    #[Test]
    public function an_environment_that_sets_nothing_keeps_the_single_file(): void
    {
        $channels = $this->channelsWith([]);

        $this->assertSame(['single'], $channels['stack']['channels']);
        $this->assertSame(7, $channels['daily']['days']);
    }

    /** A release runs Artisan as root, which may write the day's first line before the site does. */
    #[Test]
    public function a_daily_file_can_be_written_by_a_user_who_did_not_create_it(): void
    {
        $daily = $this->channelsWith([])['daily'];

        Log::build([...$daily, 'path' => "{$this->directory}/laravel.log"])->info('first line of the day');

        $files = File::files($this->directory);
        $this->assertCount(1, $files);
        $this->assertSame(0666, $files[0]->getPerms() & 0777);
    }

    #[Test]
    public function a_log_file_that_cannot_be_written_does_not_break_the_request(): void
    {
        $stack = $this->channelsWith(['LOG_STACK' => 'daily,single'])['stack'];
        File::put("{$this->directory}/not-a-folder", '');
        config([
            'logging.channels.daily.path' => "{$this->directory}/not-a-folder/laravel.log",
            'logging.channels.single.path' => "{$this->directory}/single.log",
        ]);

        Log::build($stack)->info('still recorded elsewhere');

        $this->assertStringContainsString('still recorded elsewhere', File::get("{$this->directory}/single.log"));
    }

    /**
     * @param  array<string, string>  $environment
     * @return array<string, array<string, mixed>>
     */
    private function channelsWith(array $environment): array
    {
        foreach (['LOG_LEVEL', 'LOG_STACK', 'LOG_DAILY_DAYS'] as $name) {
            $this->previous[$name] ??= [
                'env' => $_ENV[$name] ?? null,
                'server' => $_SERVER[$name] ?? null,
                'process' => getenv($name),
            ];

            if (isset($environment[$name])) {
                putenv("{$name}={$environment[$name]}");
                $_ENV[$name] = $_SERVER[$name] = $environment[$name];
            } else {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            }
        }

        /** @var array{channels: array<string, array<string, mixed>>} $config */
        $config = require config_path('logging.php');

        return $config['channels'];
    }
}
