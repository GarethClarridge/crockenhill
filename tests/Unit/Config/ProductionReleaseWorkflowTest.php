<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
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

        foreach (['promote-latest', 'newest-commit', 'deploy'] as $job) {
            $this->assertSame([], array_diff(self::GATES, $jobs[$job]['needs']), "{$job} must need every gate.");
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

    /**
     * GitHub keeps one run waiting per concurrency group and cancels it when another joins, so an older
     * commit in the queue can cancel the newest one's release (issue 1454). It must drop out first.
     */
    #[Test]
    public function an_outdated_commit_drops_out_before_it_joins_the_production_queue(): void
    {
        $workflow = $this->workflow('deploy');
        $early = $workflow['jobs']['newest-commit'] ?? null;
        $deploy = $workflow['jobs']['deploy'];

        $this->assertIsArray($early, 'deploy.yml must check for a newer commit before the deploy job.');

        // First check: after the gates, which take minutes, and outside every queue.
        $this->assertSame(self::GATES, $early['needs']);
        $this->assertArrayNotHasKey('concurrency', $workflow);
        $this->assertArrayNotHasKey('concurrency', $early);
        $this->assertArrayNotHasKey('environment', $early);
        $this->assertSame('${{ steps.candidate.outputs.current }}', $early['outputs']['current']);

        // The deploy job, which joins the queue, is skipped unless that check passed.
        $this->assertContains('newest-commit', $deploy['needs']);
        $this->assertSame("needs.newest-commit.outputs.current == 'true'", $deploy['if'] ?? null);
        $this->assertSame(['group' => 'production', 'cancel-in-progress' => false], $deploy['concurrency']);

        // Second check: inside the queue, because a newer commit can arrive while this one waits.
        $this->assertSame('candidate', $deploy['steps'][1]['id'] ?? null);
    }

    /**
     * Pull requests merged together once moved `latest` back to an older commit three times (issue 1498).
     * The queue keeps a newer commit from tagging between this one's check and its tag.
     */
    #[Test]
    public function an_outdated_commit_cannot_move_latest(): void
    {
        $promote = $this->workflow('deploy')['jobs']['promote-latest'];

        // First check: an outdated commit never joins the queue, where it could cancel the newest one.
        $this->assertContains('newest-commit', $promote['needs']);
        $this->assertSame("needs.newest-commit.outputs.current == 'true'", $promote['if'] ?? null);
        $this->assertSame(['group' => 'latest-tag', 'cancel-in-progress' => false], $promote['concurrency'] ?? null);

        // Second check: inside the queue, for a newer commit that arrived meanwhile or a re-run of an old job.
        $steps = array_column($promote['steps'], null, 'name');
        $check = $steps['Confirm the candidate is the master tip'] ?? [];
        $tag = $steps['Point latest at the tested digest'];
        $names = array_keys($steps);

        $this->assertSame('candidate', $check['id'] ?? null);
        $this->assertSame("steps.candidate.outputs.current == 'true'", $tag['if'] ?? null);
        $this->assertLessThan(array_search($tag['name'], $names, true), array_search($check['name'], $names, true));

        // Reading the tip needs the checkout, and nothing else in the workflow may move the tag.
        $this->assertStringStartsWith('actions/checkout@', $promote['steps'][0]['uses'] ?? '');
        $this->assertSame('read', $promote['permissions']['contents'] ?? null);
        $this->assertSame(1, substr_count((string) file_get_contents($this->path('.github/workflows/deploy.yml')), ':latest"'));
    }

    #[Test]
    #[TestWith(['newest-commit'])]
    #[TestWith(['promote-latest'])]
    #[TestWith(['deploy'])]
    public function each_check_lets_only_the_newest_master_commit_through(string $job): void
    {
        $newest = str_repeat('a', 40);
        $older = str_repeat('b', 40);

        [$exitCode, $output] = $this->runCandidateCheck($job, $newest, "{$newest}\trefs/heads/master");
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString("current=true\n", $output);

        [$exitCode, $output] = $this->runCandidateCheck($job, $older, "{$newest}\trefs/heads/master");
        $this->assertSame(0, $exitCode);
        $this->assertSame("current=false\n", $output);

        [$exitCode, $output] = $this->runCandidateCheck($job, $newest, '');
        $this->assertNotSame(0, $exitCode, 'An unreadable tip must fail the job.');
        $this->assertSame('', $output);

        [$exitCode, $output] = $this->runCandidateCheck($job, $newest, "{$newest}\trefs/heads/master", 'refs/heads/other');
        $this->assertNotSame(0, $exitCode, 'A run from another branch must fail the job.');
        $this->assertSame('', $output);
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

    /**
     * Runs a job's master-tip check with a stand-in for `git` that prints the given `ls-remote` answer.
     *
     * @return array{int, string} The exit code, and what the step wrote to GITHUB_OUTPUT.
     */
    private function runCandidateCheck(string $job, string $commit, string $remoteTip, string $ref = 'refs/heads/master'): array
    {
        $step = $this->step($this->workflow('deploy')['jobs'][$job] ?? ['steps' => []], 'Confirm the candidate is the master tip');
        $this->assertSame(['CANDIDATE_SHA' => '${{ github.sha }}'], $step['env']);

        $outputFile = (string) tempnam(sys_get_temp_dir(), 'candidate-check-');

        try {
            $process = new Process(
                ['bash', '-c', 'git() { printf "%s\n" "$REMOTE_TIP"; }'."\n".$step['run']],
                $this->path(''),
                [
                    'CANDIDATE_SHA' => $commit,
                    'GITHUB_OUTPUT' => $outputFile,
                    'GITHUB_REF' => $ref,
                    'GITHUB_STEP_SUMMARY' => '/dev/null',
                    'REMOTE_TIP' => $remoteTip,
                ],
            );

            return [$process->run(), (string) file_get_contents($outputFile)];
        } finally {
            unlink($outputFile);
        }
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
