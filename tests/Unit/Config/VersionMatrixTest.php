<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Holds every file that names a version to the table in docs/operations/production.md ("Versions").
 * The table's two "local development" rows are the only differences from the live site that it allows.
 */
class VersionMatrixTest extends TestCase
{
    private const string MATRIX = 'docs/operations/production.md';

    private const string SETUP_ACTION = '.github/actions/setup-laravel/action.yml';

    private const string NIGHTLY = '.github/workflows/nightly.yml';

    private const string PRODUCTION_COMPOSE = 'docker-compose.prod.yml';

    /** @var array<string, list<array{string, string}>> Table row to the files that name it, and how to find each version. */
    private const array SOURCES = [
        'PHP' => [
            ['Dockerfile', '/^FROM php:([\d.]+)/m'],
            [self::SETUP_ACTION, "/^  php-version:\n.*\n    default: '(.+)'/m"],
            [self::NIGHTLY, '/\bphp(\d+\.\d+)\b/'],
            ['phpstan.neon', '/^\s+max: (\d+)$/m'],
        ],
        'PHP, local development' => [
            ['docker-compose.yml', "~context: '\./docker/(.+)'~"],
            ['docker/8.4/Dockerfile', '/\bphp(\d+\.\d+)\b/'],
            ['jules-setup.sh', '/\bphp(\d+\.\d+)\b/'],
            ['composer.json', '/"php": "\^([\d.]+)"/'],
            ['phpstan.neon', '/^\s+min: (\d+)$/m'],
        ],
        'Node' => [
            ['Dockerfile', '/^FROM node:([\d.]+)/m'],
            [self::SETUP_ACTION, "/^  node-version:\n.*\n    default: '(.+)'/m"],
            [self::NIGHTLY, "/^\s+node-version: '(.+)'/m"],
            ['.nvmrc', '/^([\d.]+)$/m'],
            ['package.json', '/"node": ".+ \|\| \^([\d.]+)"/'],
        ],
        'Node, local development' => [
            ['docker/8.4/Dockerfile', '/^ARG NODE_VERSION=(.+)$/m'],
            ['package.json', '/"node": "\^([\d.]+) \|\| /'],
        ],
        'Composer' => [
            ['Dockerfile', '/^FROM composer:([\d.]+)/m'],
            [self::SETUP_ACTION, '/^\s+tools: composer:v(.+)$/m'],
            [self::NIGHTLY, '~getcomposer\.org/installer \| php -- --(\d+) ~'],
        ],
        'Playwright' => [
            ['package.json', '~"@playwright/test": "(.+)"~'],
            ['package-lock.json', '~"node_modules/@playwright/test": \{\s+"version": "(.+)"~'],
            [self::NIGHTLY, '~mcr\.microsoft\.com/playwright:v([\d.]+)~'],
            ['tests/Playwright/README.md', '~mcr\.microsoft\.com/playwright:v([\d.]+)~'],
        ],
        'MySQL client' => [
            ['Dockerfile', '/^FROM mysql:([\d.]+)/m'],
        ],
        'MySQL server' => [
            [self::PRODUCTION_COMPOSE, '/image: [\'"]?mysql:([\d.]+)/'],
            ['docker-compose.yml', '/image: [\'"]?mysql:([\d.]+)/'],
            ['.github/workflows/deploy.yml', '/image: [\'"]?mysql:([\d.]+)/'],
            [self::NIGHTLY, '/image: [\'"]?mysql:([\d.]+)/'],
            ['.github/workflows/pr.yml', '/image: [\'"]?mysql:([\d.]+)/'],
        ],
        'MySQL server, live site' => [
            [self::PRODUCTION_COMPOSE, '/^    image: mysql:([\d.]+)/m'],
        ],
        'Redis, live site' => [
            [self::PRODUCTION_COMPOSE, '/^    image: redis:([\d.]+)/m'],
        ],
        'Caddy, live site' => [
            [self::PRODUCTION_COMPOSE, '/^    image: caddy:([\d.]+)/m'],
        ],
    ];

    #[Test]
    public function every_file_agrees_with_the_version_table(): void
    {
        $this->assertSame([], $this->drift());
    }

    /** Each case changes one file, so the comparison above cannot pass by finding nothing. */
    #[Test]
    #[DataProvider('changes')]
    public function a_version_that_drifts_is_reported_with_its_file(string $file, string $pattern, string $replacement, string $report): void
    {
        $changed = preg_replace($pattern, $replacement, $this->read($file), 1, $count);

        $this->assertSame(1, $count, "Nothing in {$file} matches {$pattern}.");
        $this->assertStringContainsString($report, implode("\n", $this->drift([$file => (string) $changed])));
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function changes(): array
    {
        return [
            'PHP in the live image' => ['Dockerfile', '/^FROM php:[\d.]+/m', 'FROM php:8.6.1', 'Dockerfile: PHP is 8.6.1'],
            'PHP in GitHub\'s tests' => [self::SETUP_ACTION, "/default: '8\.\d'/", "default: '8.4'", self::SETUP_ACTION.': PHP is 8.4'],
            'PHP in Sail' => ['docker-compose.yml', '~\./docker/[\d.]+~', './docker/8.5', 'docker-compose.yml: PHP, local development is 8.5'],
            'Composer\'s minimum PHP' => ['composer.json', '/"php": "[^"]+"/', '"php": "^8.5"', 'composer.json: PHP, local development is 8.5'],
            'Node in the live image' => ['Dockerfile', '/^FROM node:[\d.]+/m', 'FROM node:27.0.0', 'Dockerfile: Node is 27.0.0'],
            'Node in GitHub\'s tests' => [self::NIGHTLY, "/node-version: '\d+'/", "node-version: '22'", self::NIGHTLY.': Node is 22'],
            'Composer' => ['Dockerfile', '/^FROM composer:[\d.]+/m', 'FROM composer:3.0.0', 'Dockerfile: Composer is 3.0.0'],
            'the Playwright package alone' => ['package.json', '~("@playwright/test": ")[^"]+~', '${1}1.0.0', 'package.json: Playwright is 1.0.0'],
            'the Playwright container alone' => [self::NIGHTLY, '~playwright:v[\d.]+~', 'playwright:v1.0.0', self::NIGHTLY.': Playwright is 1.0.0'],
            'the MySQL client' => ['Dockerfile', '/^FROM mysql:[\d.]+/m', 'FROM mysql:9.7.1', 'Dockerfile: MySQL client is 9.7.1'],
            'the MySQL server' => [self::PRODUCTION_COMPOSE, '/mysql:[\d.]+/', 'mysql:8.4.13', self::PRODUCTION_COMPOSE.': MySQL server is 8.4.13'],
            'a patch of the live MySQL server' => [self::PRODUCTION_COMPOSE, '/mysql:[\d.]+/', 'mysql:8.0.47', self::PRODUCTION_COMPOSE.': MySQL server, live site is 8.0.47'],
            'the live Redis' => [self::PRODUCTION_COMPOSE, '/redis:[\d.]+/', 'redis:7.4.13', self::PRODUCTION_COMPOSE.': Redis, live site is 7.4.13'],
            'the live Caddy' => [self::PRODUCTION_COMPOSE, '/caddy:[\d.]+/', 'caddy:2.12.0', self::PRODUCTION_COMPOSE.': Caddy, live site is 2.12.0'],
            'a live image without its digest' => [
                self::PRODUCTION_COMPOSE, '/(redis:[^@\s]+)\S*/', '$1', self::PRODUCTION_COMPOSE.': redis:7.4.12-alpine is not fixed to an exact version and digest',
            ],
            'a version that is no longer named' => ['.nvmrc', '/.+/', 'lts', '.nvmrc: Node is not named'],
            'an image without an exact version' => ['Dockerfile', '/^FROM composer:[\d.]+/m', 'FROM composer:2', 'Dockerfile: composer:2 is not an exact version'],
            'an action fixed only to a tag' => [
                self::SETUP_ACTION, '~actions/cache@\S+ # \S+~', 'actions/cache@v6', self::SETUP_ACTION.': actions/cache@v6 is not fixed to a commit, with its version in a comment',
            ],
        ];
    }

    /**
     * A merged change to the live Compose file blocks every release until the server's copy matches, so
     * nothing may offer one automatically. Dependabot's `docker` updates read Dockerfiles, not Compose files.
     */
    #[Test]
    public function dependabot_does_not_update_compose_files(): void
    {
        $updates = Yaml::parse($this->read('.github/dependabot.yml'))['updates'];

        $this->assertNotContains('docker-compose', array_column($updates, 'package-ecosystem'));
    }

    /** The backup check restores into the live server's version, which it reads from the Compose file. */
    #[Test]
    public function the_backup_check_uses_the_live_mysql_image(): void
    {
        preg_match('/^MYSQL_IMAGE=.*\$\((sed .+)\)\}"$/m', $this->read('scripts/check-image-backup.sh'), $command);
        $sed = Process::fromShellCommandline($command[1] ?? 'false', dirname(__DIR__, 3));

        $this->assertMatchesRegularExpression('/^mysql:[\d.]+@sha256:[0-9a-f]{64}$/', trim($sed->mustRun()->getOutput()));
    }

    /**
     * @param  array<string, string>  $changed  File contents to use in place of what is on disk.
     * @return list<string>
     */
    private function drift(array $changed = []): array
    {
        $contents = fn (string $file): string => $changed[$file] ?? $this->read($file);
        $table = $this->table($contents(self::MATRIX));
        $drift = [];

        foreach (self::SOURCES as $software => $sources) {
            $expected = $table[$software] ?? $this->fail(self::MATRIX." has no version for {$software}.");

            foreach ($sources as [$file, $pattern]) {
                preg_match_all($pattern, $contents($file), $matches);

                if ($matches[1] === []) {
                    $drift[] = "{$file}: {$software} is not named, but ".self::MATRIX." says {$expected}";
                }

                foreach (array_unique($matches[1]) as $found) {
                    $found = $this->readable($found);

                    if ($found !== $expected && ! str_starts_with($found, "{$expected}.")) {
                        $drift[] = "{$file}: {$software} is {$found}, but ".self::MATRIX." says {$expected}";
                    }
                }
            }
        }

        return [
            ...$drift,
            ...$this->floatingImages($contents('Dockerfile')),
            ...$this->floatingLiveImages($contents(self::PRODUCTION_COMPOSE)),
            ...$this->floatingActions($contents),
        ];
    }

    /** @return array<string, string> */
    private function table(string $document): array
    {
        $section = explode("\n## ", explode("\n## Versions\n", $document)[1] ?? '')[0];
        preg_match_all('/^\| ([^|]+?) \| ([\d.]+) \|/m', $section, $matches);

        return array_combine($matches[1], $matches[2]);
    }

    /** PHPStan writes 8.4 as 80400. */
    private function readable(string $version): string
    {
        return preg_match('/^(\d)(\d\d)\d\d$/', $version, $parts) === 1 ? $parts[1].'.'.(int) $parts[2] : $version;
    }

    /** @return list<string> */
    private function floatingImages(string $dockerfile): array
    {
        preg_match_all('/^FROM (\S+)/m', $dockerfile, $matches);
        $floating = array_filter($matches[1], fn (string $image): bool => preg_match('/:\d+\.\d+\.\d+(-|$)/', $image) !== 1);

        return array_values(array_map(fn (string $image): string => "Dockerfile: {$image} is not an exact version", $floating));
    }

    /**
     * Every image but the site's own, which each release names by digest.
     *
     * @return list<string>
     */
    private function floatingLiveImages(string $compose): array
    {
        preg_match_all('/^\s+image: (?!ghcr\.io\/garethclarridge\/crockenhill@)(\S+)/m', $compose, $matches);
        $floating = array_filter($matches[1], fn (string $image): bool => preg_match('/:\d+\.\d+\.\d+(-\w+)?@sha256:[0-9a-f]{64}$/', $image) !== 1);

        return array_values(array_map(
            fn (string $image): string => self::PRODUCTION_COMPOSE.": {$image} is not fixed to an exact version and digest",
            $floating,
        ));
    }

    /**
     * @param  callable(string): string  $contents
     * @return list<string>
     */
    private function floatingActions(callable $contents): array
    {
        $root = dirname(__DIR__, 3).'/';
        $paths = [
            ...(array) glob($root.'.github/workflows/*.y*ml'),
            ...(array) glob($root.'.github/actions/*/action.y*ml'),
        ];
        $floating = [];

        foreach ($paths as $path) {
            $file = substr((string) $path, strlen($root));
            preg_match_all('/^[\s-]*uses: (?!\.\/)(.+)$/m', $contents($file), $matches);

            foreach ($matches[1] as $action) {
                if (preg_match('/^\S+@[0-9a-f]{40} # v?\d+\.\d+\.\d+$/', $action) !== 1) {
                    $floating[] = "{$file}: {$action} is not fixed to a commit, with its version in a comment";
                }
            }
        }

        return $floating;
    }

    private function read(string $relative): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/'.$relative);
    }
}
