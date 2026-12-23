<?php

declare(strict_types=1);

namespace Tests\Feature\Config;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * Guards the cross-file invariant that a storage path the application writes to
 * in production is persisted across deploys, and that the three files which
 * together make that true agree with each other.
 *
 * Production runs an image pinned to a git SHA, so anything written to a path
 * that is not a named volume lives in the container's writable layer and is
 * destroyed when the next deploy replaces the container. This has bitten twice.
 * `storage/app/livestream` (the original uploaded recordings) failed silently:
 * database rows survive pointing at nothing, so listings render and only the
 * asset routes 404. `storage/app/private` was mounted, then unmounted in July
 * 2026 when children's-talk media moved to Spaces, just as the historic import
 * began to keep its staging files, ledger and closeout evidence there.
 *
 * Three files must agree for a path to be safe:
 *   - docker-compose.prod.yml  mounts the named volume AND declares it
 *   - Dockerfile               mkdir -p's it, so Docker seeds a new volume with
 *                              www:www ownership instead of creating it root-owned
 *   - entrypoint.sh            chowns/chmods it at boot, which is what makes
 *                              ownership right regardless of the order volume and
 *                              image directory came into existence
 *
 * Omitting any one of the three is a silent write failure rather than a loud
 * one, so this asserts all three rather than just the mount.
 */
class ProductionStoragePersistenceTest extends TestCase
{
    /**
     * Storage paths the application writes to in production, relative to the
     * project root. Add to this list when a new local write root appears — that
     * is the moment the mount is needed, not later.
     *
     * @var list<string>
     */
    private const array PERSISTED_STORAGE_PATHS = [
        'storage/app/public',
        'storage/app/temp',
        'storage/app/livewire-tmp',
        'storage/app/livestream',
        'storage/app/private',
        'storage/app/private/historic-quarantine',
        'storage/logs',
    ];

    /**
     * Private roots only their owner may open. The entrypoint handles them outside its recursive
     * blocks, so their files keep their own permissions. A parent comes before its children.
     *
     * @var list<string>
     */
    private const array OWNER_ONLY_STORAGE_PATHS = [
        'storage/app/private',
        'storage/app/private/historic-quarantine',
    ];

    /** Each command is matched to the end of its line: one path here is the start of another. */
    #[Test]
    public function each_owner_only_path_has_a_dedicated_private_volume(): void
    {
        $mounts = $this->appServiceMounts();
        $entrypoint = $this->readProjectFile('docker/production/entrypoint.sh');

        foreach (self::OWNER_ONLY_STORAGE_PATHS as $path) {
            $root = '/var/www/html/'.$path;
            $this->assertArrayHasKey($root, $mounts);
            $this->assertSame(1, array_count_values($mounts)[$mounts[$root]]);
            $this->assertMatchesRegularExpression('~^chown www:www '.preg_quote($root).'$~m', $entrypoint);
            $this->assertMatchesRegularExpression('~^chmod 700 '.preg_quote($root).'$~m', $entrypoint);
        }
    }

    /**
     * A release migrates in a container that never runs the entrypoint, and that container is the
     * first to use a new volume. Docker seeds the volume from the image, so the image alone must
     * already give `www` the folder. Creating only a child leaves its parent owned by root, which
     * is how the first historic batch found it.
     */
    #[Test]
    public function the_image_gives_www_every_owner_only_path_parent_first(): void
    {
        preg_match('~install -d -m 700 -o www -g www ([^&\\\\\n]+)~', $this->readProjectFile('Dockerfile'), $matches);

        $this->assertSame(self::OWNER_ONLY_STORAGE_PATHS, explode(' ', trim($matches[1] ?? '')));
    }

    /** The smoke script is shell, so it cannot share the list; this holds the two together. */
    #[Test]
    public function the_release_smoke_writes_to_every_persisted_path(): void
    {
        preg_match('~^WRITABLE_PATHS="\$\{WRITABLE_PATHS:-([^}]+)\}"$~m', $this->readProjectFile('scripts/post-deploy-smoke.sh'), $matches);

        $this->assertEqualsCanonicalizing(self::PERSISTED_STORAGE_PATHS, explode(' ', $matches[1] ?? ''));
    }

    /**
     * The volume that held children's-talk media until July 2026 may still exist on the host. Docker
     * seeds only an empty volume, so reusing its name could bring back its old files and ownership.
     */
    #[Test]
    public function the_private_volume_does_not_reuse_the_name_of_the_one_removed_in_july(): void
    {
        $this->assertNotContains('app-private', $this->appServiceMounts());
        $this->assertArrayNotHasKey('app-private', $this->compose()['volumes']);
    }

    #[Test]
    public function every_persisted_storage_path_is_mounted_as_a_named_volume(): void
    {
        $mounts = $this->appServiceMounts();

        foreach (self::PERSISTED_STORAGE_PATHS as $path) {
            $this->assertArrayHasKey(
                '/var/www/html/'.$path,
                $mounts,
                "docker-compose.prod.yml does not mount a volume at {$path}, so everything written there is destroyed on the next deploy.",
            );
        }
    }

    /**
     * The converse of the test above, so the list is the single source of truth
     * in both directions. Without this, a path the application has stopped
     * writing to keeps its mount, its `mkdir` and its chown indefinitely. A stale
     * mount is not a data-loss bug, but it is four files claiming a requirement
     * that no longer exists. Before removing one, check every command that writes
     * there as well as the web application: that is what the July 2026 removal of
     * `storage/app/private` missed.
     */
    #[Test]
    public function no_storage_path_is_mounted_that_the_application_no_longer_writes_to(): void
    {
        foreach ($this->appServiceMounts() as $containerPath => $volumeName) {
            $relative = str_replace('/var/www/html/', '', $containerPath);

            $this->assertContains(
                $relative,
                self::PERSISTED_STORAGE_PATHS,
                "Volume {$volumeName} is mounted at {$relative}, which is not a path the application writes to. Remove the mount, its declaration, its Dockerfile mkdir and its entrypoint chown/chmod together.",
            );
        }
    }

    #[Test]
    public function every_mounted_volume_is_declared_in_the_top_level_volumes_block(): void
    {
        $compose = $this->compose();
        $declared = array_keys((array) ($compose['volumes'] ?? []));

        foreach ($this->appServiceMounts() as $containerPath => $volumeName) {
            $this->assertContains(
                $volumeName,
                $declared,
                "Volume {$volumeName} is mounted at {$containerPath} but never declared, so compose cannot create it.",
            );
        }
    }

    #[Test]
    public function the_dockerfile_creates_every_persisted_storage_app_directory(): void
    {
        $dockerfile = $this->readProjectFile('Dockerfile');

        foreach ($this->storageAppPaths() as $path) {
            $this->assertStringContainsString(
                $path,
                $dockerfile,
                "The Dockerfile never creates {$path}, so Docker seeds its named volume root-owned and writes fail silently.",
            );
        }
    }

    #[Test]
    public function the_entrypoint_fixes_ownership_on_every_persisted_storage_path(): void
    {
        $entrypoint = $this->readProjectFile('docker/production/entrypoint.sh');

        [$chown, $chmod] = $this->entrypointOwnershipBlocks($entrypoint);

        foreach (self::PERSISTED_STORAGE_PATHS as $path) {
            $absolute = '/var/www/html/'.$path;
            if (in_array($path, self::OWNER_ONLY_STORAGE_PATHS, true)) {
                // The dedicated test checks owner-only permissions outside the recursive blocks.
                continue;
            }

            $this->assertStringContainsString(
                $absolute,
                $chown,
                "entrypoint.sh does not chown {$path}; a root-owned mounted volume is a silent write failure.",
            );
            $this->assertStringContainsString(
                $absolute,
                $chmod,
                "entrypoint.sh does not chmod {$path}; a root-owned mounted volume is a silent write failure.",
            );
        }
    }

    /**
     * The original uploaded recordings are the one population whose loss is
     * unrecoverable: a derived asset can be regenerated only while its source
     * survives, so if this mount goes, nothing can be rebuilt. Asserted
     * separately from the list above so deleting the entry cannot quietly
     * disable the check.
     */
    #[Test]
    public function source_recordings_are_persisted_even_though_the_temp_volume_looks_like_it_covers_them(): void
    {
        $mounts = $this->appServiceMounts();

        $this->assertArrayHasKey('/var/www/html/storage/app/livestream', $mounts);
        $this->assertArrayHasKey(
            '/var/www/html/storage/app/temp',
            $mounts,
            'storage/app/temp holds derived processing artifacts and is a separate concern from livestream/.',
        );
        $this->assertNotSame(
            $mounts['/var/www/html/storage/app/livestream'],
            $mounts['/var/www/html/storage/app/temp'],
            'Uploads live under livestream/ and derived artifacts under temp/; one volume cannot stand in for the other.',
        );
    }

    /**
     * Container path => volume name, for the app service's named-volume mounts.
     *
     * @return array<string, string>
     */
    private function appServiceMounts(): array
    {
        $compose = $this->compose();
        $mounts = [];

        /** @var list<string|array{type: string, source: string, target: string}> $volumes */
        $volumes = (array) ($compose['services']['app']['volumes'] ?? []);

        foreach ($volumes as $mount) {
            if (is_array($mount)) {
                // The long form; a bind there is no more deploy-durable than a short one.
                if ($mount['type'] === 'volume') {
                    $mounts[$mount['target']] = $mount['source'];
                }

                continue;
            }

            $parts = explode(':', $mount);

            if (count($parts) < 2) {
                continue;
            }

            [$source, $target] = $parts;

            // Bind mounts start with . or / and are not deploy-durable volumes.
            if (str_starts_with($source, '.') || str_starts_with($source, '/')) {
                continue;
            }

            $mounts[$target] = $source;
        }

        return $mounts;
    }

    /** @return list<string> */
    private function storageAppPaths(): array
    {
        return array_values(array_filter(
            self::PERSISTED_STORAGE_PATHS,
            fn (string $path): bool => str_starts_with($path, 'storage/app/'),
        ));
    }

    /**
     * The chown and chmod argument lists, so a path appearing in one but not the
     * other is caught rather than passing on a substring match of the whole file.
     *
     * @return array{string, string}
     */
    private function entrypointOwnershipBlocks(string $entrypoint): array
    {
        $chownStart = strpos($entrypoint, 'chown -R www:www');
        $chmodStart = strpos($entrypoint, 'chmod -R 775');

        $this->assertNotFalse($chownStart, 'entrypoint.sh no longer contains a chown -R www:www block.');
        $this->assertNotFalse($chmodStart, 'entrypoint.sh no longer contains a chmod -R 775 block.');
        $this->assertGreaterThan($chownStart, $chmodStart, 'Expected the chmod block to follow the chown block.');

        return [
            substr($entrypoint, $chownStart, $chmodStart - $chownStart),
            substr($entrypoint, $chmodStart),
        ];
    }

    /** @return array<string, mixed> */
    private function compose(): array
    {
        return (array) Yaml::parse($this->readProjectFile('docker-compose.prod.yml'));
    }

    private function readProjectFile(string $relativePath): string
    {
        $path = base_path($relativePath);

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
