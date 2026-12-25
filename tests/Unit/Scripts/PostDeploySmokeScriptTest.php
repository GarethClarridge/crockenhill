<?php

declare(strict_types=1);

namespace Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\DeployScriptSandbox;

/**
 * scripts/post-deploy-smoke.sh decides whether a release is kept. Each failure
 * below once passed silently or could have: a redirect satisfied `curl -f`, a
 * root-run write probe passed on a root-owned volume, and an empty manifest
 * checked nothing. Each must fail the script on its own.
 */
class PostDeploySmokeScriptTest extends TestCase
{
    private const string SCRIPT = 'scripts/post-deploy-smoke.sh';

    private DeployScriptSandbox $sandbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sandbox = new DeployScriptSandbox;
    }

    #[Test]
    public function it_passes_a_healthy_release(): void
    {
        $process = $this->sandbox->run(self::SCRIPT);

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $this->assertStringContainsString('Production post-deploy smoke checks passed.', $process->getOutput());
    }

    #[Test]
    public function it_probes_up_inside_the_app_container_with_a_timeout(): void
    {
        $this->sandbox->run(self::SCRIPT);

        $this->assertMatchesRegularExpression(
            '/^compose .* exec -T app curl .*--max-time 5 http:\/\/127\.0\.0\.1\/up$/m',
            $this->sandbox->calls(),
        );
    }

    #[Test]
    public function a_redirect_from_up_fails_the_script(): void
    {
        $process = $this->sandbox->run(self::SCRIPT, [], ['FAKE_UP_STATUS' => '302']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('[FAIL] App answers /up with HTTP 200', $process->getErrorOutput());
        $this->assertStringContainsString('[PASS] Storage volumes are writable by www', $process->getOutput());
    }

    #[Test]
    public function an_unwritable_mount_fails_the_script(): void
    {
        chmod($this->sandbox->appRoot.'/storage/app/livestream', 0555);

        if (is_writable($this->sandbox->appRoot.'/storage/app/livestream')) {
            $this->markTestSkipped('Running as root: a read-only directory is still writable.');
        }

        $process = $this->sandbox->run(self::SCRIPT);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('[FAIL] Storage volumes are writable by www', $process->getErrorOutput());
        $this->assertStringContainsString('[PASS] App answers /up with HTTP 200', $process->getOutput());
    }

    #[Test]
    public function the_write_probe_runs_as_www_on_every_write_root(): void
    {
        $this->sandbox->run(self::SCRIPT);

        $this->assertStringContainsString(
            'exec -T -u www app sh -c',
            $this->sandbox->calls(),
        );

        foreach (['storage/app/public', 'storage/app/temp', 'storage/app/livewire-tmp', 'storage/app/livestream', 'storage/app/private', 'storage/app/private/historic-quarantine', 'storage/logs'] as $path) {
            $this->assertStringContainsString(" {$path}", $this->sandbox->calls());
        }
    }

    #[Test]
    public function an_empty_manifest_fails_the_script(): void
    {
        $process = $this->sandbox->run(self::SCRIPT, [], ['FAKE_MANIFEST' => '']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('[FAIL] Route canary manifest has no usable routes', $process->getErrorOutput());
    }

    #[Test]
    public function a_manifest_without_route_rows_fails_the_script(): void
    {
        $process = $this->sandbox->run(self::SCRIPT, [], ['FAKE_MANIFEST' => 'Some warning on stdout\n']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('[FAIL] Route canary manifest has no usable routes', $process->getErrorOutput());
    }

    #[Test]
    public function a_public_canary_returning_the_wrong_status_fails_the_script(): void
    {
        $process = $this->sandbox->run(self::SCRIPT, [], ['FAKE_CANARY_STATUS' => '500']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('[FAIL] Canary /', $process->getErrorOutput());
    }

    /** The workflows upload this file over itself, which can happen while a release is running it. */
    #[Test]
    public function an_upload_during_the_checks_runs_nothing_from_the_new_file(): void
    {
        $upload = $this->sandbox->uploadOver(self::SCRIPT);
        $override = $this->sandbox->root.'/override.sh';
        file_put_contents($override, "fake_docker_override() { {$upload}; return 1; }\n");

        $process = $this->sandbox->run($this->sandbox->root.'/'.self::SCRIPT, [], ['FAKE_DOCKER_OVERRIDE' => $override]);

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $this->assertFileDoesNotExist($this->sandbox->root.'/ran-new');
    }

    #[Test]
    public function a_stopped_horizon_fails_the_script(): void
    {
        $process = $this->sandbox->run(self::SCRIPT, [], ['FAKE_HORIZON_STATE' => 'STOPPED']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('[FAIL] Horizon is running under Supervisor', $process->getErrorOutput());
    }
}
