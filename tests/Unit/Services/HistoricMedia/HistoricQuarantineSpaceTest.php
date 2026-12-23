<?php

declare(strict_types=1);

namespace Tests\Unit\Services\HistoricMedia;

use App\Data\HistoricProcessingResultImportPlan;
use App\Services\HistoricMedia\HistoricProcessingResultAssetTransfer;
use App\Services\HistoricMedia\HistoricQuarantineSpace;
use App\Services\Import\HistoricImportProductionGuard;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * IR3: a batch and the weekly uploads share one disk, and uploads are refused below the floor.
 */
class HistoricQuarantineSpaceTest extends TestCase
{
    private const GiB = 1024 ** 3;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('media-processing.storage.temp_disk_min_free_gb', 20);
        Config::set('media-processing.storage.temp_disk_unmeasurable', false);
    }

    /** 25 GiB fits in 26 GiB free, and would leave the uploads one. The floor is kept as well as the batch. */
    #[Test]
    public function a_batch_that_fits_but_eats_into_the_upload_floor_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/25\.00 GB.+26\.00 GB.+20\.00 GB/');

        $this->space(26 * self::GiB)->assertRoomFor([$this->service('create', 25)]);
    }

    #[Test]
    public function a_batch_that_leaves_exactly_the_floor_is_accepted(): void
    {
        $this->space(26 * self::GiB)->assertRoomFor([$this->service('create', 6)]);

        $this->expectException(RuntimeException::class);
        $this->space(26 * self::GiB - 1)->assertRoomFor([$this->service('create', 6)]);
    }

    #[Test]
    public function every_service_and_every_role_is_counted(): void
    {
        $this->space(26 * self::GiB)->assertRoomFor([$this->service('create', 3), $this->service('create', 3)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/9\.00 GB/');
        $this->space(26 * self::GiB)->assertRoomFor([
            $this->service('create', 3, ['sermon_audio', 'service_audio']),
            $this->service('create', 3),
        ]);
    }

    /** A replay or a resume copies nothing, so a full disk must not stop it. */
    #[Test]
    public function services_already_applied_need_no_room(): void
    {
        $this->space(0)->assertRoomFor([$this->service('already_present', 25)]);
        $this->space(null, guarded: true)->assertRoomFor([$this->service('already_present', 25)]);

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function free_space_that_cannot_be_read_is_refused_only_where_production_is_guarded(): void
    {
        $this->space(null)->assertRoomFor([$this->service('create', 1)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot be read');
        $this->space(null, guarded: true)->assertRoomFor([$this->service('create', 1)]);
    }

    #[Test]
    public function a_volume_the_operator_declared_unmeasurable_is_not_judged(): void
    {
        Config::set('media-processing.storage.temp_disk_unmeasurable', true);

        $this->space(0, guarded: true)->assertRoomFor([$this->service('create', 25)]);

        $this->assertStringContainsString('not measured', $this->space(0)->describe([$this->service('create', 25)]));
    }

    #[Test]
    public function the_dry_run_line_names_what_is_needed_free_and_kept(): void
    {
        $short = $this->space(26 * self::GiB)->describe([$this->service('create', 25)]);

        $this->assertMatchesRegularExpression('/25\.00 GB.+26\.00 GB.+20\.00 GB/', $short);
        $this->assertStringContainsString('would be refused', $short);
        $this->assertStringNotContainsString(
            'would be refused',
            $this->space(26 * self::GiB)->describe([$this->service('create', 6)]),
        );
    }

    private function space(?int $freeBytes, bool $guarded = false): HistoricQuarantineSpace
    {
        $guard = $this->createStub(HistoricImportProductionGuard::class);
        $guard->method('guardsCurrentEnvironment')->willReturn($guarded);

        return new class(app(HistoricProcessingResultAssetTransfer::class), $guard, $freeBytes) extends HistoricQuarantineSpace
        {
            public function __construct(
                HistoricProcessingResultAssetTransfer $assets,
                HistoricImportProductionGuard $guard,
                private readonly ?int $measured,
            ) {
                parent::__construct($assets, $guard);
            }

            protected function freeBytes(): ?int
            {
                return $this->measured;
            }
        };
    }

    /**
     * @param  'create'|'already_present'  $classification
     * @param  list<string>  $roles
     * @return array<string, mixed>
     */
    private function service(string $classification, int $gigabytes, array $roles = ['sermon_audio']): array
    {
        return [
            'identity' => '2026-08-02|morning',
            'media_plan' => new HistoricProcessingResultImportPlan(
                classification: $classification,
                reason: 'Test plan.',
                planHash: str_repeat('a', 64),
                bundleHash: str_repeat('b', 64),
                service: [],
                assets: [[
                    'path' => 'sermons/audio.mp3',
                    'size' => $gigabytes * self::GiB,
                    'sha256' => str_repeat('c', 64),
                    'kind' => 'audio',
                    'roles' => $roles,
                ]],
            ),
        ];
    }
}
