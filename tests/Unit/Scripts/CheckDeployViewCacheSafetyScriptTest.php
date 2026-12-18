<?php

declare(strict_types=1);

namespace Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class CheckDeployViewCacheSafetyScriptTest extends TestCase
{
    private string $projectRoot;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->projectRoot = dirname(__DIR__, 3);
        $this->directory = sys_get_temp_dir().'/view-cache-guard-'.bin2hex(random_bytes(8));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->directory]))->run();

        parent::tearDown();
    }

    #[Test]
    public function it_passes_for_the_repository_release_script_and_workflows(): void
    {
        $process = $this->runGuard();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput());
    }

    #[Test]
    public function it_fails_when_the_release_script_does_not_optimize_except_views(): void
    {
        $process = $this->runGuard($this->file('release.sh', "php artisan cache:clear\n"), $this->file('workflow.yml', ''));

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('must use: php artisan optimize --except=views', $process->getOutput());
    }

    #[Test]
    public function it_fails_when_a_workflow_runs_an_unsafe_view_step(): void
    {
        $release = $this->file('release.sh', "php artisan optimize --except=views\n");

        $viewCache = $this->runGuard($release, $this->file('a.yml', "run: php artisan view:cache\n"));
        $optimize = $this->runGuard($release, $this->file('b.yml', "run: php artisan optimize\n"));

        $this->assertSame(1, $viewCache->getExitCode());
        $this->assertStringContainsString('must not run view:cache or view:clear', $viewCache->getOutput());
        $this->assertSame(1, $optimize->getExitCode());
        $this->assertStringContainsString('Found unsafe optimize command', $optimize->getOutput());
    }

    private function file(string $name, string $contents): string
    {
        file_put_contents($this->directory.'/'.$name, $contents);

        return $this->directory.'/'.$name;
    }

    private function runGuard(string ...$arguments): Process
    {
        $process = new Process(['bash', 'scripts/check-deploy-view-cache-safety.sh', ...$arguments], $this->projectRoot);
        $process->run();

        return $process;
    }
}
