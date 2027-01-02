<?php

declare(strict_types=1);

namespace Tests\Unit\Scripts;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\Support\DeployScriptSandbox;

/**
 * scripts/release.sh is the one release procedure for deploy and rollback
 * (docs/plans/DEPLOYMENT-IMPROVEMENTS-2026-12-15.md, D2/D5/D6). These run it
 * against the fake docker in tests/Fixtures/Deploy/bin and assert on what it
 * did, and on what it refused to do.
 */
class ReleaseScriptTest extends TestCase
{
    private const string SCRIPT = 'scripts/release.sh';

    private const string REPO = 'ghcr.io/garethclarridge/crockenhill';

    private const string RUNNING_SHA = '1111111111111111111111111111111111111111';

    private const string CANDIDATE_SHA = '2222222222222222222222222222222222222222';

    private const string OLDER_SHA = '3333333333333333333333333333333333333333';

    private DeployScriptSandbox $sandbox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sandbox = new DeployScriptSandbox;
    }

    #[Test]
    public function a_deploy_backs_up_migrates_swaps_only_the_app_and_runs_the_shared_steps_in_order(): void
    {
        $process = $this->deploy();

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));

        $this->assertCallsInOrder([
            'mysqldump --single-transaction',
            'run --rm --no-deps app php artisan migrate --pretend --force',
            'run --rm --no-deps app php artisan migrate --force',
            'exec -T app php artisan horizon:terminate',
            'up -d --no-deps app',
            'exec -T app php artisan cache:clear',
            'exec -T app php artisan optimize --except=views',
            'exec -T app php artisan schedule-monitor:sync',
            'exec -T app php artisan sitemap:generate',
            'exec -T app php artisan monitoring:canaries',
        ]);
    }

    #[Test]
    public function a_deploy_never_starts_recreates_or_pulls_a_dependency(): void
    {
        $this->deploy();

        $calls = $this->sandbox->calls();

        $this->assertDoesNotMatchRegularExpression('/ up -d(?! --no-deps app$)/m', $calls);
        $this->assertStringNotContainsString('compose -f docker-compose.prod.yml --env-file .env.production pull', $calls);
        $this->assertDoesNotMatchRegularExpression('/run --rm (?!--no-deps)/', $calls);
        $this->assertStringNotContainsString('prune', $calls);
    }

    #[Test]
    public function a_successful_deploy_seeds_the_running_release_then_advances_both_records(): void
    {
        $process = $this->deploy();

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $this->assertSame([
            'CURRENT_SHA' => self::CANDIDATE_SHA,
            'CURRENT_DIGEST' => $this->digest('c'),
            'PREVIOUS_SHA' => self::RUNNING_SHA,
            'PREVIOUS_DIGEST' => $this->digest('a'),
        ], $this->knownGood());
        $this->assertSame([
            'APP_IMAGE_DIGEST' => $this->digest('c'),
            'RELEASE_SHA' => self::CANDIDATE_SHA,
        ], $this->stateFile('running.env'));
    }

    /**
     * Releases before scripts/release.sh never set APP_RELEASE_IDENTIFIER, so
     * the release running when the script is first used is known only by its
     * SHA tag.
     */
    #[Test]
    public function the_first_release_seeds_from_the_image_tag_when_the_running_app_reports_no_release(): void
    {
        $process = $this->deploy(environment: [
            'FAKE_RUNNING_SHA' => '',
            'FAKE_RUNNING_CONFIG_IMAGE' => self::REPO.':'.self::RUNNING_SHA,
        ]);

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $this->assertSame(self::RUNNING_SHA, $this->knownGood()['PREVIOUS_SHA']);
        $this->assertSame($this->digest('a'), $this->knownGood()['PREVIOUS_DIGEST']);
    }

    /**
     * Two builds of one SHA have different digests; the one that passed the
     * image smoke is the one that must run, whatever the tag now points at.
     */
    #[Test]
    public function the_release_runs_the_tested_digest_not_the_tag(): void
    {
        $this->deploy(digest: $this->digest('d'));

        $this->assertSame($this->digest('d'), $this->knownGood()['CURRENT_DIGEST']);
        $this->assertStringNotContainsString(self::REPO.':', $this->sandbox->calls());
    }

    #[Test]
    public function a_compose_file_that_differs_from_the_approved_one_stops_before_any_remote_write(): void
    {
        $process = $this->deploy(environment: ['APPROVED_COMPOSE_SHA256' => str_repeat('0', 64)]);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('is not the approved file', $process->getErrorOutput());
        $this->assertNoRemoteWrites();
    }

    #[Test]
    public function a_refused_compose_file_still_names_the_recorded_recovery_target(): void
    {
        $this->readyToRollBack();

        $process = $this->deploy(environment: ['APPROVED_COMPOSE_SHA256' => str_repeat('0', 64)]);

        $error = $process->getErrorOutput();
        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString(
            'Recovery target:     last known good '.self::CANDIDATE_SHA.' ('.self::REPO.'@'.$this->digest('c').')',
            $error,
        );
        $this->assertStringContainsString('This deploy changed nothing', $error);
        $this->assertStringContainsString('Put the matching Compose file in place first', $error);
        $this->assertStringNotContainsString('Recover with the Rollback workflow', $error, 'A rollback fails the same check.');
        $this->assertNoRemoteWrites();
    }

    #[Test]
    public function an_unhealthy_dependency_stops_the_release_before_migration(): void
    {
        $process = $this->deploy(environment: ['FAKE_MYSQL_STATUS' => 'Up 2 minutes (unhealthy)']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Dependency mysql is not healthy', $process->getErrorOutput());
        $this->assertNoRemoteWrites();
    }

    #[Test]
    public function a_failed_backup_runs_no_migration_and_keeps_the_known_good_release(): void
    {
        $process = $this->deploy(environment: ['FAKE_FAIL' => 'backup']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('The database backup failed; nothing was migrated.', $process->getErrorOutput());
        $this->assertStringNotContainsString('artisan migrate --', $this->sandbox->calls());
        $this->assertStringNotContainsString('up -d', $this->sandbox->calls());
        $this->assertFileDoesNotExist($this->sandbox->root.'/backups/db-1-1.sql.gz');
        $this->assertSame(self::RUNNING_SHA, $this->knownGood()['CURRENT_SHA']);
        $this->assertSame(self::CANDIDATE_SHA, $this->stateFile('attempted.env')['ATTEMPTED_SHA']);
    }

    /** mysqldump writes its closing line last, so a dump without one was cut short, whatever the exit codes say. */
    #[Test]
    public function a_dump_without_its_closing_line_runs_no_migration(): void
    {
        $process = $this->deploy(environment: ['FAKE_DOCKER_OVERRIDE' => $this->dumpOverride(<<<'SH'
            echo "INSERT INTO pages VALUES ('-- Dump completed');"
            printf 'INSERT INTO pages VALUES ('
            SH)]);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('The database backup failed; nothing was migrated.', $process->getErrorOutput());
        $this->assertStringNotContainsString('artisan migrate --', $this->sandbox->calls());
        $this->assertStringNotContainsString('up -d', $this->sandbox->calls());
        $this->assertSame([], glob($this->sandbox->root.'/backups/*') ?: []);
    }

    /** Several megabytes, so that a check which stopped reading early would break the pipe and refuse it. */
    #[Test]
    public function a_long_complete_dump_is_accepted(): void
    {
        $process = $this->deploy(environment: ['FAKE_DOCKER_OVERRIDE' => $this->dumpOverride(<<<'SH'
            seq 1 700000
            echo '-- Dump completed on 2026-12-23 10:00:00'
            SH)]);

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $dump = (string) gzdecode((string) file_get_contents($this->sandbox->root.'/backups/db-1-1.sql.gz'));
        $this->assertStringContainsString("\n700000\n-- Dump completed", $dump);
    }

    #[Test]
    public function only_the_dump_is_made_private_to_its_owner(): void
    {
        $process = $this->deploy();

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $this->assertSame(0600, $this->mode('backups/db-1-1.sql.gz'));

        foreach (['releases/attempted.env', 'releases/known-good.env', 'releases/running.env'] as $file) {
            $this->assertSame(0666 & ~umask(), $this->mode($file), $file);
        }

        foreach (['releases', 'backups'] as $folder) {
            $this->assertSame(0777 & ~umask(), $this->mode($folder), $folder);
        }
    }

    /** Writing over a file keeps its mode, so what an interrupted run left behind must go first. */
    #[Test]
    public function a_part_written_dump_left_behind_does_not_pass_on_its_mode(): void
    {
        mkdir($this->sandbox->root.'/backups');
        touch($this->sandbox->root.'/backups/db-1-1.sql.gz.partial');

        $this->deploy();

        $this->assertSame(0600, $this->mode('backups/db-1-1.sql.gz'));
    }

    /** The second command really overlaps: the first one's fake `up` runs it. */
    #[Test]
    #[DataProvider('overlappingCommands')]
    public function a_command_started_during_another_is_refused_at_once(string $first, string $second): void
    {
        $this->readyToRollBack();
        $root = $this->sandbox->root;
        $override = $this->overrideOnSwap(sprintf(
            'FAKE_DOCKER_OVERRIDE= FAKE_DOCKER_LOG=%1$s/second.log bash %2$s %3$s >%1$s/second.txt 2>&1; echo $? >%1$s/second.status',
            $root,
            dirname(__DIR__, 3).'/'.self::SCRIPT,
            $second,
        ));

        $process = $this->sandbox->run(self::SCRIPT, explode(' ', $first), $this->environment(['FAKE_DOCKER_OVERRIDE' => $override]));

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $refusal = (string) file_get_contents($root.'/second.txt');
        $this->assertSame("1\n", file_get_contents($root.'/second.status'), $refusal);
        $this->assertStringContainsString('Another release or rollback is running on this server', $refusal);
        $this->assertStringNotContainsString('Recover with the Rollback workflow', $refusal);
        $this->assertFileDoesNotExist($root.'/second.log', 'The refused command must not call Docker at all.');
    }

    /** @return array<string, array{string, string}> */
    public static function overlappingCommands(): array
    {
        $deploy = 'deploy '.self::OLDER_SHA.' sha256:'.str_repeat('b', 64).' backups/db-2-1.sql.gz';

        return [
            'a rollback during a deploy' => [$deploy, 'rollback'],
            'a deploy during a rollback' => ['rollback', $deploy],
            'a deploy during a deploy' => [$deploy, $deploy],
        ];
    }

    /** Only a lock that is held may be reported as another release. Anything else has to be put right first. */
    #[Test]
    #[DataProvider('lockFailures')]
    public function a_lock_that_cannot_be_taken_refuses_with_its_own_reason(?string $flock, string $reason): void
    {
        $commands = $this->sandbox->root.'/commands';
        mkdir($commands);

        foreach (['bash', 'env', 'mkdir'] as $command) {
            symlink((new ExecutableFinder)->find($command) ?? $command, "{$commands}/{$command}");
        }

        if ($flock !== null) {
            file_put_contents("{$commands}/flock", "#!{$commands}/bash\n{$flock}\n");
            chmod("{$commands}/flock", 0755);
        }

        $process = $this->deploy(environment: ['PATH' => $commands]);

        $error = $process->getErrorOutput();
        $this->assertSame(1, $process->getExitCode(), $error);
        $this->assertStringContainsString($reason, $error);
        $this->assertStringContainsString('This deploy changed nothing', $error);
        $this->assertStringNotContainsString('Another release', $error);
        $this->assertStringNotContainsString('Recover with the Rollback workflow', $error);
        $this->assertSame('', $this->sandbox->calls());
    }

    /** @return array<string, array{?string, string}> */
    public static function lockFailures(): array
    {
        return [
            'flock is missing' => [null, 'flock is not installed'],
            'flock fails' => ['exit 71', 'flock failed with status 71'],
            'flock fails with the status it uses by default for a held lock' => ['exit 1', 'flock failed with status 1'],
        ];
    }

    /**
     * The workflows upload the script before they call it, so a second release overwrites the file that the first
     * is still running, even though the lock then refuses it.
     */
    #[Test]
    public function an_upload_during_a_release_runs_nothing_from_the_new_file(): void
    {
        $override = $this->overrideOnSwap($this->sandbox->uploadOver(self::SCRIPT));

        $process = $this->sandbox->run(
            $this->sandbox->root.'/'.self::SCRIPT,
            ['deploy', self::CANDIDATE_SHA, $this->digest('c'), 'backups/db-1-1.sql.gz'],
            $this->environment(['FAKE_DOCKER_OVERRIDE' => $override]),
        );

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $this->assertStringContainsString('is live and known good', $process->getOutput());
        $this->assertFileDoesNotExist($this->sandbox->root.'/ran-new');
    }

    /** A lock that something else had inherited would refuse every later release. */
    #[Test]
    #[DataProvider('endings')]
    public function the_lock_ends_with_the_release_even_if_something_it_started_lives_on(string $ending, int $exitCode): void
    {
        $pidFile = $this->sandbox->root.'/left-behind';
        $override = $this->overrideOnSwap("sleep 60 >/dev/null 2>&1 & echo \$! >{$pidFile}; {$ending}");

        try {
            $first = $this->deploy(environment: ['FAKE_DOCKER_OVERRIDE' => $override]);
        } catch (ProcessSignaledException $killed) {
            $first = $killed->getProcess();
        }

        $second = $this->deploy(digest: $this->digest('d'));

        $leftBehind = new Process(['kill', trim((string) file_get_contents($pidFile))]);
        $leftBehind->run();

        $this->assertSame($exitCode, $first->getExitCode(), $this->sandbox->output($first));
        $this->assertTrue($leftBehind->isSuccessful(), 'What was left behind must outlive both releases.');
        $this->assertSame(0, $second->getExitCode(), $this->sandbox->output($second));
    }

    /** @return array<string, array{string, int}> */
    public static function endings(): array
    {
        return [
            'success' => [':', 0],
            'failure' => ['exit 3', 3],
            'killed' => ['kill -KILL $PPID', 137],
        ];
    }

    #[Test]
    public function a_failed_post_swap_canary_never_makes_the_candidate_known_good_and_reports_the_recovery_target(): void
    {
        $process = $this->deploy(environment: ['FAKE_CANARY_STATUS' => '500']);

        $this->assertSame(1, $process->getExitCode());
        $this->assertSame(self::RUNNING_SHA, $this->knownGood()['CURRENT_SHA']);

        $error = $process->getErrorOutput();
        $this->assertStringContainsString('RELEASE FAILED (deploy '.self::CANDIDATE_SHA.')', $error);
        $this->assertStringContainsString('Running app release: '.self::CANDIDATE_SHA, $error);
        $this->assertStringContainsString('Recovery target:     last known good '.self::RUNNING_SHA, $error);
    }

    #[Test]
    public function a_dependency_container_replaced_during_the_release_fails_it(): void
    {
        $override = $this->sandbox->root.'/override.sh';
        file_put_contents($override, <<<'SH'
            fake_docker_override() {
              case "$*" in
                *' ps -q mysql')
                  count_file="$FAKE_STATE_DIR/mysql-ps-count"
                  count=$(( $(cat "$count_file" 2>/dev/null || echo 0) + 1 ))
                  echo "$count" >"$count_file"
                  echo "container-mysql-$count"
                  return 0
                  ;;
              esac
              return 1
            }
            SH);

        $process = $this->deploy(environment: ['FAKE_DOCKER_OVERRIDE' => $override]);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('A dependency container changed during the release.', $process->getErrorOutput());
        $this->assertSame(self::RUNNING_SHA, $this->knownGood()['CURRENT_SHA']);
    }

    #[Test]
    public function a_deploy_rejects_a_target_that_is_not_a_full_sha_and_digest(): void
    {
        $short = $this->sandbox->run(self::SCRIPT, ['deploy', 'abc123', $this->digest('c'), 'backups/x.sql.gz'], $this->environment());
        $tag = $this->sandbox->run(self::SCRIPT, ['deploy', self::CANDIDATE_SHA, 'latest', 'backups/x.sql.gz'], $this->environment());

        $this->assertSame(1, $short->getExitCode());
        $this->assertStringContainsString('Not a full git SHA', $short->getErrorOutput());
        $this->assertSame(1, $tag->getExitCode());
        $this->assertStringContainsString('Not an image digest', $tag->getErrorOutput());
        $this->assertNoRemoteWrites();
    }

    #[Test]
    public function the_image_is_pulled_only_when_it_is_not_already_on_the_host(): void
    {
        $this->deploy();
        $this->assertStringNotContainsString("\npull ", "\n".$this->sandbox->calls());

        $missing = new DeployScriptSandbox;
        $process = $this->deploy(sandbox: $missing, environment: ['FAKE_MISSING_IMAGE' => self::REPO.'@'.$this->digest('c')]);

        $this->assertSame(0, $process->getExitCode(), $missing->output($process));
        $this->assertStringContainsString('pull '.self::REPO.'@'.$this->digest('c'), $missing->calls());
    }

    #[Test]
    public function a_pull_is_refused_when_docker_lacks_disk_headroom(): void
    {
        $process = $this->deploy(environment: [
            'FAKE_MISSING_IMAGE' => self::REPO.'@'.$this->digest('c'),
            'MIN_FREE_GB' => '999999',
        ]);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('GB are needed to pull the image', $process->getErrorOutput());
        $this->assertStringNotContainsString('artisan migrate --', $this->sandbox->calls());
    }

    #[Test]
    public function cleanup_removes_only_unprotected_images_of_this_repository(): void
    {
        $process = $this->deploy(environment: [
            'FAKE_IMAGE_LIST' => implode('\n', [
                'sha256:id-of-'.self::REPO.'@'.$this->digest('c'),
                'sha256:id-of-'.self::REPO.'@'.$this->digest('a'),
                'sha256:stale-one',
                'sha256:stale-two',
                '',
            ]),
        ]);

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $calls = $this->sandbox->calls();
        $this->assertStringContainsString('image rm sha256:stale-one', $calls);
        $this->assertStringContainsString('image rm sha256:stale-two', $calls);
        $this->assertStringNotContainsString('image rm sha256:id-of-', $calls);
        $this->assertStringContainsString('image ls --no-trunc --format {{.ID}} '.self::REPO, $calls);
    }

    #[Test]
    public function a_healthy_rollback_defaults_to_the_previous_release_and_needs_no_registry(): void
    {
        $this->writeKnownGood(self::CANDIDATE_SHA, $this->digest('c'), self::RUNNING_SHA, $this->digest('a'));
        $this->markRunning(self::CANDIDATE_SHA, $this->digest('c'));

        $process = $this->sandbox->run(self::SCRIPT, ['rollback'], $this->environment(['FAKE_FAIL' => 'pull']));

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $this->assertStringContainsString('No target given; using previous.', $process->getOutput());
        $this->assertStringContainsString('Using the retained local image', $process->getOutput());
        $this->assertSame([
            'CURRENT_SHA' => self::RUNNING_SHA,
            'CURRENT_DIGEST' => $this->digest('a'),
            'PREVIOUS_SHA' => '',
            'PREVIOUS_DIGEST' => '',
        ], $this->knownGood());
    }

    #[Test]
    public function a_rollback_takes_no_backup_and_runs_no_migration_but_shares_the_post_swap_steps(): void
    {
        $this->writeKnownGood(self::CANDIDATE_SHA, $this->digest('c'), self::RUNNING_SHA, $this->digest('a'));
        $this->markRunning(self::CANDIDATE_SHA, $this->digest('c'));

        $this->sandbox->run(self::SCRIPT, ['rollback', 'previous'], $this->environment());

        $calls = $this->sandbox->calls();
        $this->assertStringNotContainsString('mysqldump', $calls);
        $this->assertStringNotContainsString('artisan migrate --', $calls);
        $this->assertCallsInOrder([
            'exec -T app php artisan horizon:terminate',
            'up -d --no-deps app',
            'exec -T app php artisan cache:clear',
            'exec -T app php artisan optimize --except=views',
            'exec -T app php artisan schedule-monitor:sync',
            'exec -T app php artisan sitemap:generate',
            'exec -T app php artisan monitoring:canaries',
        ]);
    }

    #[Test]
    public function after_a_failed_swap_the_default_rollback_target_is_the_last_known_good_release(): void
    {
        $this->writeKnownGood(self::RUNNING_SHA, $this->digest('a'), self::OLDER_SHA, $this->digest('b'));
        $this->markRunning(self::CANDIDATE_SHA, $this->digest('c'));

        $process = $this->sandbox->run(self::SCRIPT, ['rollback'], $this->environment());

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $this->assertStringContainsString('No target given; using last-good.', $process->getOutput());
        $this->assertSame(self::RUNNING_SHA, $this->knownGood()['CURRENT_SHA']);
        $this->assertSame(self::OLDER_SHA, $this->knownGood()['PREVIOUS_SHA']);
    }

    #[Test]
    public function a_rollback_refuses_a_release_that_never_passed_its_checks(): void
    {
        $this->writeKnownGood(self::CANDIDATE_SHA, $this->digest('c'), self::RUNNING_SHA, $this->digest('a'));
        $this->markRunning(self::CANDIDATE_SHA, $this->digest('c'));

        $unknown = $this->sandbox->run(self::SCRIPT, ['rollback', self::OLDER_SHA], $this->environment());
        $garbage = $this->sandbox->run(self::SCRIPT, ['rollback', 'main'], $this->environment());

        $this->assertSame(1, $unknown->getExitCode());
        $this->assertStringContainsString('is not a recorded successful release', $unknown->getErrorOutput());
        $this->assertSame(1, $garbage->getExitCode());
        $this->assertStringContainsString('Rollback target must be previous, last-good or a full git SHA', $garbage->getErrorOutput());
        $this->assertStringNotContainsString('up -d', $this->sandbox->calls());
    }

    #[Test]
    public function a_rollback_with_nothing_recorded_says_so(): void
    {
        $this->writeKnownGood(self::CANDIDATE_SHA, $this->digest('c'), '', '');
        $this->markRunning(self::CANDIDATE_SHA, $this->digest('c'));

        $process = $this->sandbox->run(self::SCRIPT, ['rollback'], $this->environment());

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('No previous successful release is recorded.', $process->getErrorOutput());
    }

    /**
     * IR6: publishing a historic batch needs the exact release it was prepared on, and every push to
     * master deploys. The hold is what keeps an open round from being stranded by one.
     */
    #[Test]
    public function a_held_release_refuses_a_deploy_before_any_remote_write(): void
    {
        $this->hold('historic batch two is open');

        $process = $this->deploy();

        $this->assertSame(1, $process->getExitCode());
        $error = $process->getErrorOutput();
        $this->assertStringContainsString('historic batch two is open', $error);
        $this->assertStringContainsString('Release held', $error);
        $this->assertStringNotContainsString('Recover with the Rollback workflow', $error);
        $this->assertNoRemoteWrites();
        $this->assertFileDoesNotExist($this->sandbox->root.'/releases/known-good.env');
    }

    #[Test]
    public function an_empty_hold_file_is_still_a_hold(): void
    {
        $this->hold('');

        $process = $this->deploy();

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('No reason was recorded', $process->getErrorOutput());
        $this->assertNoRemoteWrites();
    }

    /** Pulling several gigabytes takes minutes, in which a round may be opened. */
    #[Test]
    public function a_hold_placed_during_the_pull_stops_the_release_before_the_backup(): void
    {
        $override = $this->sandbox->root.'/override.sh';
        file_put_contents($override, <<<'SH'
            fake_docker_override() {
              if [ "${1:-}" = pull ]; then
                echo 'opened during the pull' >releases/hold
              fi
              return 1
            }
            SH);

        $process = $this->deploy(environment: [
            'FAKE_DOCKER_OVERRIDE' => $override,
            'FAKE_MISSING_IMAGE' => self::REPO.'@'.$this->digest('c'),
        ]);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('opened during the pull', $process->getErrorOutput());
        $this->assertStringNotContainsString('mysqldump', $this->sandbox->calls());
        $this->assertStringNotContainsString('up -d', $this->sandbox->calls());
        $this->assertFileDoesNotExist($this->sandbox->root.'/releases/attempted.env');
    }

    #[Test]
    public function a_hold_stops_a_rollback_too(): void
    {
        $this->readyToRollBack();
        $this->hold('historic batch two is open');

        $process = $this->sandbox->run(self::SCRIPT, ['rollback'], $this->environment());

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('historic batch two is open', $process->getErrorOutput());
        $this->assertNoRemoteWrites();
        $this->assertSame(self::CANDIDATE_SHA, $this->knownGood()['CURRENT_SHA']);
    }

    #[Test]
    public function an_overridden_hold_lets_a_rollback_through_with_a_warning(): void
    {
        $this->readyToRollBack();
        $this->hold('historic batch two is open');

        $process = $this->sandbox->run(self::SCRIPT, ['rollback'], $this->environment(['RELEASE_HOLD_OVERRIDE' => 'true']));

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $this->assertStringContainsString('must be prepared again', $this->sandbox->output($process));
        $this->assertSame(self::RUNNING_SHA, $this->knownGood()['CURRENT_SHA']);
        $this->assertFileExists($this->sandbox->root.'/releases/hold', 'Lifting the hold stays the operator\'s decision.');
    }

    /** The hold is lifted by removing it. An override left in the host's own settings must not lift it either. */
    #[Test]
    public function a_deploy_cannot_override_a_hold_and_a_rollback_takes_no_override_from_the_env_file(): void
    {
        $this->readyToRollBack();
        $this->hold('historic batch two is open');
        file_put_contents($this->sandbox->root.'/.env.production', "RELEASE_HOLD_OVERRIDE=true\n", FILE_APPEND);

        $deploy = $this->deploy(environment: ['RELEASE_HOLD_OVERRIDE' => 'true']);
        $rollback = $this->sandbox->run(self::SCRIPT, ['rollback'], $this->environment());

        $this->assertSame(1, $deploy->getExitCode());
        $this->assertSame(1, $rollback->getExitCode());
        $this->assertNoRemoteWrites();
    }

    /** IR7: replacing the container deletes its log, so a release keeps a copy. */
    #[Test]
    public function a_swap_first_saves_the_outgoing_containers_log(): void
    {
        $process = $this->deploy();

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $this->assertCallsInOrder([
            'logs --timestamps container-app',
            'exec -T app php artisan horizon:terminate',
            'up -d --no-deps app',
        ]);

        $saved = $this->savedLogs();
        $this->assertCount(1, $saved);
        $this->assertStringContainsString(self::RUNNING_SHA, $saved[0]);
        $contents = (string) gzdecode((string) file_get_contents($saved[0]));
        $this->assertStringContainsString('written to stdout', $contents);
        $this->assertStringContainsString('written to stderr', $contents);
        $this->assertSame(0600, fileperms($saved[0]) & 0777);
    }

    #[Test]
    public function a_log_that_cannot_be_saved_does_not_stop_the_release(): void
    {
        $process = $this->deploy(environment: ['FAKE_FAIL' => 'logs']);

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $this->assertStringContainsString("Could not save the outgoing container's log", $this->sandbox->output($process));
        $this->assertSame([], $this->savedLogs());
        $this->assertSame([], glob($this->sandbox->root.'/releases/logs/*') ?: [], 'A part-written log is not left behind.');
    }

    #[Test]
    public function only_the_five_newest_saved_logs_are_kept(): void
    {
        mkdir($this->sandbox->root.'/releases/logs', 0777, true);

        foreach (range(1, 6) as $age) {
            $file = $this->sandbox->root."/releases/logs/app-old-{$age}.log.gz";
            touch($file, time() - $age * 3600);
        }

        $process = $this->deploy();

        $this->assertSame(0, $process->getExitCode(), $this->sandbox->output($process));
        $names = array_map('basename', $this->savedLogs());
        $this->assertCount(5, $names);
        $this->assertContains('app-old-4.log.gz', $names);
        $this->assertNotContains('app-old-5.log.gz', $names);
    }

    private function dumpOverride(string $body): string
    {
        return $this->override('*mysqldump*', "{$body}\nreturn 0");
    }

    /** Runs $body when the app container is replaced, then carries on as usual. */
    private function overrideOnSwap(string $body): string
    {
        return $this->override("*' up -d --no-deps app'", $body);
    }

    private function override(string $call, string $body): string
    {
        $path = $this->sandbox->root.'/override.sh';
        file_put_contents($path, "fake_docker_override() {\ncase \"\$*\" in\n{$call})\n{$body}\n;;\nesac\nreturn 1\n}\n");

        return $path;
    }

    private function mode(string $path): int
    {
        return fileperms($this->sandbox->root.'/'.$path) & 0777;
    }

    private function hold(string $reason): void
    {
        @mkdir($this->sandbox->root.'/releases');
        file_put_contents($this->sandbox->root.'/releases/hold', $reason);
    }

    private function readyToRollBack(): void
    {
        $this->writeKnownGood(self::CANDIDATE_SHA, $this->digest('c'), self::RUNNING_SHA, $this->digest('a'));
        $this->markRunning(self::CANDIDATE_SHA, $this->digest('c'));
    }

    /** @return list<string> */
    private function savedLogs(): array
    {
        return array_values(glob($this->sandbox->root.'/releases/logs/*.log.gz') ?: []);
    }

    /** @param array<string, string> $environment */
    private function deploy(?string $digest = null, array $environment = [], ?DeployScriptSandbox $sandbox = null): Process
    {
        $sandbox ??= $this->sandbox;

        return $sandbox->run(
            self::SCRIPT,
            ['deploy', self::CANDIDATE_SHA, $digest ?? $this->digest('c'), 'backups/db-1-1.sql.gz'],
            $this->environment($environment, $sandbox),
        );
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function environment(array $overrides = [], ?DeployScriptSandbox $sandbox = null): array
    {
        $sandbox ??= $this->sandbox;

        return [
            'APPROVED_COMPOSE_SHA256' => hash_file('sha256', $sandbox->root.'/docker-compose.prod.yml'),
            'SMOKE_SCRIPT' => dirname(__DIR__, 3).'/scripts/post-deploy-smoke.sh',
            'MIN_FREE_GB' => '0',
            'FAKE_RUNNING_SHA' => self::RUNNING_SHA,
            'FAKE_RUNNING_IMAGE_ID' => 'sha256:id-of-'.self::REPO.'@'.$this->digest('a'),
            'FAKE_REPO_DIGEST' => self::REPO.'@'.$this->digest('a'),
            ...$overrides,
        ];
    }

    private function digest(string $character): string
    {
        return 'sha256:'.str_repeat($character, 64);
    }

    private function writeKnownGood(string $currentSha, string $currentDigest, string $previousSha, string $previousDigest): void
    {
        @mkdir($this->sandbox->root.'/releases');
        file_put_contents($this->sandbox->root.'/releases/known-good.env', implode("\n", [
            "CURRENT_SHA={$currentSha}",
            "CURRENT_DIGEST={$currentDigest}",
            "PREVIOUS_SHA={$previousSha}",
            "PREVIOUS_DIGEST={$previousDigest}",
            '',
        ]));
    }

    private function markRunning(string $sha, string $digest): void
    {
        file_put_contents($this->sandbox->stateDir.'/running-sha', $sha);
        file_put_contents($this->sandbox->stateDir.'/running-image', 'sha256:id-of-'.self::REPO.'@'.$digest);
    }

    /** @return array<string, string> */
    private function knownGood(): array
    {
        return $this->stateFile('known-good.env');
    }

    /** @return array<string, string> */
    private function stateFile(string $name): array
    {
        $path = $this->sandbox->root.'/releases/'.$name;
        $this->assertFileExists($path);

        $values = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [$key, $value] = explode('=', $line, 2);
            $values[$key] = $value;
        }

        return array_intersect_key($values, array_flip(['CURRENT_SHA', 'CURRENT_DIGEST', 'PREVIOUS_SHA', 'PREVIOUS_DIGEST', 'APP_IMAGE_DIGEST', 'RELEASE_SHA', 'ATTEMPTED_SHA']));
    }

    private function assertNoRemoteWrites(): void
    {
        $calls = $this->sandbox->calls();

        foreach (['mysqldump', 'artisan migrate --', 'up -d', 'pull', 'image rm', 'horizon:terminate'] as $write) {
            $this->assertStringNotContainsString($write, $calls, "Expected no '{$write}' before the release was refused.");
        }

        $this->assertFileDoesNotExist($this->sandbox->root.'/releases/attempted.env');
    }

    /** @param list<string> $fragments */
    private function assertCallsInOrder(array $fragments): void
    {
        $calls = $this->sandbox->calls();
        $offset = 0;

        foreach ($fragments as $fragment) {
            $position = strpos($calls, $fragment, $offset);
            $this->assertNotFalse($position, "Expected '{$fragment}' after offset {$offset} in:\n{$calls}");
            $offset = $position + strlen($fragment);
        }
    }
}
