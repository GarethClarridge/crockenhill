<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Pins the release controls in docs/plans/DEPLOYMENT-IMPROVEMENTS-2026-12-15.md
 * that live in workflow and compose files rather than in scripts/release.sh
 * (which tests/Unit/Scripts/ReleaseScriptTest.php covers).
 */
class ProductionReleaseWorkflowTest extends TestCase
{
    private const array GATES = ['static-analysis', 'pint', 'phpunit', 'dusk', 'build', 'smoke'];

    /**
     * IR7: Docker keeps the live view and the files keep the record. Scheduled and `exec` commands
     * never reach Docker's log, and a release deletes that log with the container.
     */
    #[Test]
    public function production_processes_send_logs_to_bounded_docker_streams_and_dated_files(): void
    {
        $app = $this->compose()['services']['app'];
        $this->assertSame('stack', $app['environment']['LOG_CHANNEL'] ?? null);
        $this->assertSame('errorlog,daily', $app['environment']['LOG_STACK'] ?? null);
        $this->assertSame('30', $app['environment']['LOG_DAILY_DAYS'] ?? null);
        $this->assertSame('json-file', $app['logging']['driver']);
        $this->assertSame(['max-size' => '50m', 'max-file' => '3'], $app['logging']['options']);
        $this->assertContains('app-logs:/var/www/html/storage/logs', $app['volumes']);
        $this->assertStringContainsString('error_log = /proc/self/fd/2', (string) file_get_contents($this->path('docker/production/php.ini')));
        $nginx = (string) file_get_contents($this->path('docker/production/nginx.conf'));
        $this->assertStringContainsString('error_log /dev/stderr', $nginx);
        $this->assertStringContainsString('access_log /dev/stdout', $nginx);
        $supervisor = (string) file_get_contents($this->path('docker/production/supervisord.conf'));
        foreach (['nginx', 'php-fpm', 'scheduler', 'horizon'] as $program) {
            $block = explode('[program:', explode("[program:{$program}]", $supervisor)[1])[0];
            $this->assertStringContainsString("stdout_logfile=/dev/stdout\nstdout_logfile_maxbytes=0", $block);
            $this->assertTrue(str_contains($block, 'redirect_stderr=true')
                || str_contains($block, "stderr_logfile=/dev/stderr\nstderr_logfile_maxbytes=0"));
        }
    }

    /**
     * D2: the host's compose file must match this checksum, and a release stops
     * on anything else. Changing docker-compose.prod.yml therefore means
     * recording the new checksum here and staging the file on the host by hand.
     */
    #[Test]
    public function the_approved_compose_checksum_matches_the_repository_compose_file(): void
    {
        $recorded = strtok((string) file_get_contents($this->path('docker/production/compose.sha256')), ' ');

        $this->assertSame(
            hash_file('sha256', $this->path('docker-compose.prod.yml')),
            $recorded,
            'docker-compose.prod.yml changed without updating docker/production/compose.sha256. '
            .'Record the new checksum, and stage the file on the host before the next release '
            .'(docs/operations/production.md, "Changing infrastructure").',
        );
    }

    /** D5: the tested image is addressed by digest; the SHA is only the release identifier. */
    #[Test]
    public function the_app_service_runs_an_image_by_digest_and_reports_the_release_sha(): void
    {
        $app = $this->compose()['services']['app'];

        $this->assertStringStartsWith('ghcr.io/garethclarridge/crockenhill@${APP_IMAGE_DIGEST:?', $app['image']);
        $this->assertStringStartsWith('${RELEASE_SHA:?', $app['environment']['APP_RELEASE_IDENTIFIER']);
    }

    /** D4: gates and the candidate build run side by side. */
    #[Test]
    public function the_gates_and_the_candidate_build_run_concurrently(): void
    {
        $jobs = $this->workflow('deploy')['jobs'];

        foreach (['static-analysis', 'pint', 'phpunit', 'dusk', 'build'] as $job) {
            $this->assertArrayHasKey($job, $jobs);
            $this->assertArrayNotHasKey('needs', $jobs[$job], "{$job} must not wait for another job.");
        }

        $this->assertSame('build', $jobs['smoke']['needs']);
    }

    /** D4: nothing is promoted until every gate, image smoke included, has passed. */
    #[Test]
    public function latest_and_production_wait_for_every_gate(): void
    {
        $jobs = $this->workflow('deploy')['jobs'];

        foreach (['promote-latest', 'deploy'] as $job) {
            $needs = $jobs[$job]['needs'];
            sort($needs);
            $gates = self::GATES;
            sort($gates);

            $this->assertSame($gates, $needs, "{$job} must need every gate.");
        }

        $buildStep = $this->step($jobs['build'], 'Build and push');
        $this->assertSame('${{ steps.image.outputs.repo }}:${{ github.sha }}', $buildStep['with']['tags']);
    }

    /** Nightly backups that MySQL refused went unnoticed until December 2026, because nothing had restored one. */
    #[Test]
    public function the_built_image_must_make_a_backup_that_restores(): void
    {
        $step = $this->step($this->workflow('deploy')['jobs']['smoke'], 'Restore a backup made by the built image');

        $this->assertSame('./scripts/check-image-backup.sh "$IMAGE"', $step['run']);
        $this->assertSame('${{ needs.build.outputs.image_repo }}@${{ needs.build.outputs.image_digest }}', $step['env']['IMAGE']);
        $this->assertArrayNotHasKey('continue-on-error', $step);
        $this->assertArrayNotHasKey('if', $step);
    }

    /** The image's build record is public, and Buildx puts the push event in it unless the builder is told not to. */
    #[Test]
    public function the_public_build_record_leaves_out_commit_authors(): void
    {
        $build = $this->workflow('deploy')['jobs']['build'];

        $this->assertSame('provenance-add-gha=false', $this->step($build, 'Set up Docker Buildx')['with']['driver-opts'] ?? null);
        $this->assertSame('mode=min', $this->step($build, 'Build and push')['with']['provenance']);
    }

    /** `migrate` loads this file into an empty database, so ignoring dumps must not ignore it. */
    #[Test]
    public function the_image_leaves_out_database_dumps_but_keeps_the_schema(): void
    {
        $rules = file($this->path('.dockerignore'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($rules);

        $dumps = array_search('**/*.sql', $rules, true);
        $schema = array_search('!/database/schema/*.sql', $rules, true);

        $this->assertIsInt($dumps);
        $this->assertIsInt($schema);
        $this->assertGreaterThan($dumps, $schema, 'The last matching rule wins, so the exception must come second.');
    }

    /**
     * D1: the master-tip check comes before every remote step, and every remote
     * step is skipped when the candidate has been superseded.
     */
    #[Test]
    public function only_the_master_tip_reaches_the_host(): void
    {
        $deploy = $this->workflow('deploy')['jobs']['deploy'];
        $steps = $deploy['steps'];

        $this->assertSame('production', $deploy['concurrency']['group']);
        $this->assertSame('candidate', $steps[1]['id'] ?? null, 'The master-tip check must follow checkout directly.');
        $this->assertStringContainsString('git ls-remote --exit-code origin refs/heads/master', $steps[1]['run']);
        $this->assertStringContainsString('refs/heads/master', $steps[1]['run']);

        $remoteSteps = array_filter($steps, fn (array $step): bool => str_starts_with((string) ($step['uses'] ?? ''), 'appleboy/'));

        $this->assertNotEmpty($remoteSteps);

        foreach ($remoteSteps as $step) {
            $this->assertSame("steps.candidate.outputs.current == 'true'", $step['if'] ?? null, "{$step['name']} must be skipped for a superseded candidate.");
        }
    }

    /** D6: both workflows run the one release script and share the production lock. */
    #[Test]
    public function deploy_and_rollback_share_the_release_script_and_lock(): void
    {
        $deploy = $this->releaseStep($this->workflow('deploy')['jobs']['deploy']);
        $rollback = $this->releaseStep($this->workflow('rollback')['jobs']['rollback']);

        $this->assertStringContainsString('./scripts/release.sh deploy "$RELEASE_SHA" "$IMAGE_DIGEST" "$BACKUP_FILE"', $deploy);
        $this->assertStringContainsString('./scripts/release.sh rollback', $rollback);

        foreach (['deploy', 'rollback'] as $name) {
            $raw = (string) file_get_contents($this->path(".github/workflows/{$name}.yml"));
            $this->assertStringNotContainsString('docker compose', $raw, "{$name}.yml must release through scripts/release.sh.");
        }

        $this->assertSame('production', $this->workflow('rollback')['concurrency']['group']);
    }

    /** IR6: only a rollback may go ahead on a hold, and only when the operator ticks the box for that run. */
    #[Test]
    public function only_the_rollback_workflow_can_pass_a_hold_override(): void
    {
        $workflow = $this->workflow('rollback');
        // An unquoted `on` is a boolean to YAML 1.1 parsers and a string to this one.
        $input = ($workflow['on'] ?? $workflow[1])['workflow_dispatch']['inputs']['override_hold'];
        $step = $this->step($workflow['jobs']['rollback'], 'Roll back');

        $this->assertSame('boolean', $input['type']);
        $this->assertFalse($input['default']);
        $this->assertSame('${{ inputs.override_hold }}', $step['env']['RELEASE_HOLD_OVERRIDE']);
        $this->assertContains('RELEASE_HOLD_OVERRIDE', explode(',', $step['with']['envs']));
        $this->assertStringNotContainsString(
            'RELEASE_HOLD_OVERRIDE',
            (string) file_get_contents($this->path('.github/workflows/deploy.yml')),
        );
    }

    /** @param array<string, mixed> $job */
    private function releaseStep(array $job): string
    {
        foreach ($job['steps'] as $step) {
            $script = $step['with']['script'] ?? '';

            if (str_contains($script, 'release.sh')) {
                return $script;
            }
        }

        $this->fail('No step runs scripts/release.sh.');
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed>
     */
    private function step(array $job, string $name): array
    {
        foreach ($job['steps'] as $step) {
            if (($step['name'] ?? null) === $name) {
                return $step;
            }
        }

        $this->fail("No step named {$name}.");
    }

    /** @return array<string, mixed> */
    private function workflow(string $name): array
    {
        return (array) Yaml::parseFile($this->path(".github/workflows/{$name}.yml"));
    }

    /** @return array<string, mixed> */
    private function compose(): array
    {
        return (array) Yaml::parseFile($this->path('docker-compose.prod.yml'));
    }

    private function path(string $relative): string
    {
        return dirname(__DIR__, 3).'/'.$relative;
    }
}
