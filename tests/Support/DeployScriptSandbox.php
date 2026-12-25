<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Component\Process\Process;

/**
 * A throwaway production directory for running the deploy shell scripts against
 * the fake docker and curl in tests/Fixtures/Deploy/bin.
 *
 * The fake reads FAKE_* variables, so a test changes one answer — a redirecting
 * /up, an unhealthy MySQL, a failing backup — and asserts the script stops. The
 * fake's call log lets a test prove what did not happen, such as a migration
 * after a failed backup.
 */
final class DeployScriptSandbox
{
    public readonly string $root;

    public readonly string $appRoot;

    public readonly string $stateDir;

    public readonly string $log;

    private string $projectRoot;

    public function __construct()
    {
        $this->projectRoot = dirname(__DIR__, 2);
        $this->root = sys_get_temp_dir().'/deploy-sandbox-'.bin2hex(random_bytes(8));
        $this->appRoot = $this->root.'/container';
        $this->stateDir = $this->root.'/fake-state';
        $this->log = $this->root.'/docker.log';

        foreach (['storage/app/public', 'storage/app/temp', 'storage/app/livewire-tmp', 'storage/app/livestream', 'storage/app/private', 'storage/app/private/historic-quarantine', 'storage/logs'] as $path) {
            mkdir($this->appRoot.'/'.$path, 0777, true);
        }

        mkdir($this->stateDir, 0777, true);
        mkdir($this->root.'/scripts', 0777, true);
        touch($this->log);

        file_put_contents($this->root.'/docker-compose.prod.yml', "services: {}\n");
        file_put_contents($this->root.'/.env.production', implode("\n", [
            'APP_URL=https://example.test',
            'DB_DATABASE=crockenhill',
            'DB_USERNAME=crockenhill',
            'DB_PASSWORD=secret',
            '',
        ]));
    }

    public function __destruct()
    {
        // Restore permissions a test removed so the tree can be deleted.
        (new Process(['chmod', '-R', 'u+rwx', $this->root]))->run();
        (new Process(['rm', '-rf', $this->root]))->run();
    }

    /**
     * Copy a script to where the workflows upload it, with a longer version beside it. Returns shell code that
     * writes the longer one over the copy in place, as an upload does. Its extra lines leave a file, `ran-new`.
     */
    public function uploadOver(string $script): string
    {
        $contents = (string) file_get_contents($this->projectRoot.'/'.$script);
        file_put_contents($this->root.'/'.$script, $contents);
        file_put_contents($this->root.'/'.$script.'.new', "{$contents}\ntouch {$this->root}/ran-new\nexit 7\n");

        return "cat {$this->root}/{$script}.new >{$this->root}/{$script}";
    }

    /**
     * Run a repository script from the sandbox's production directory. An absolute path is run as it is.
     *
     * @param  list<string>  $arguments
     * @param  array<string, string>  $environment
     */
    public function run(string $script, array $arguments = [], array $environment = []): Process
    {
        $process = new Process(
            ['bash', str_starts_with($script, '/') ? $script : $this->projectRoot.'/'.$script, ...$arguments],
            $this->root,
            [
                'PATH' => $this->projectRoot.'/tests/Fixtures/Deploy/bin:'.getenv('PATH')
                    .':'.$this->projectRoot.'/tests/Fixtures/Deploy/bin-fallback',
                'FAKE_DOCKER_LOG' => $this->log,
                'FAKE_APP_ROOT' => $this->appRoot,
                'FAKE_STATE_DIR' => $this->stateDir,
                'CHECK_RETRIES' => '1',
                'CHECK_DELAY_SECONDS' => '0',
                ...$environment,
            ],
        );
        $process->setTimeout(60);
        $process->run();

        return $process;
    }

    public function calls(): string
    {
        return (string) file_get_contents($this->log);
    }

    public function output(Process $process): string
    {
        return $process->getOutput().$process->getErrorOutput();
    }
}
