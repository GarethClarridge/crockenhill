<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Data\ApiBiblePassageResult;
use App\Models\ScripturePassage;
use App\Services\HistoricMedia\HistoricProcessingResultBundle;
use App\Services\Scripture\ApiBibleClient;
use App\Services\Scripture\ScriptureOperatorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use RuntimeException;
use Tests\TestCase;

/**
 * Decision D3's pre-apply enrichment pass. The read-only default is the gate the
 * runbook runs before the window; --apply is the pass itself.
 */
class EnrichHistoricScripturePassagesCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $bundlePath;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.api_bible.enabled', true);
        Config::set('services.api_bible.default_bible_id', 'bible-a');
        Config::set('services.api_bible.refresh_after_days', 28);
        Config::set('services.api_bible.daily_budget', 5000);
        Cache::flush();

        $path = tempnam(sys_get_temp_dir(), 'crockenhill-bundle-');
        self::assertIsString($path);
        $this->bundlePath = $path;
    }

    protected function tearDown(): void
    {
        if (is_file($this->bundlePath)) {
            unlink($this->bundlePath);
        }

        parent::tearDown();
    }

    #[Test]
    public function it_reports_and_fails_when_the_destination_cannot_satisfy_the_bundle(): void
    {
        $this->writeBundle(['John 3:16', 'Acts 2:1']);

        $this->artisan('historic-import:enrich-scripture-passages', ['media-bundle' => $this->bundlePath])
            ->expectsOutputToContain('Required passage identities: 2')
            ->expectsOutputToContain('Missing:                     2')
            ->expectsOutputToContain('bible-a|Acts 2:1')
            ->expectsOutputToContain('bible-a|John 3:16')
            ->assertExitCode(1);
    }

    #[Test]
    public function it_passes_when_every_identity_is_already_present(): void
    {
        ScripturePassage::factory()->create(['bible_id' => 'bible-a', 'normalized_reference' => 'John 3:16']);
        $this->writeBundle(['John 3:16']);

        $this->artisan('historic-import:enrich-scripture-passages', ['media-bundle' => $this->bundlePath])
            ->expectsOutputToContain('The destination can satisfy every Scripture Passage this bundle requires.')
            ->assertExitCode(0);
    }

    #[Test]
    public function it_fetches_only_the_identities_the_bundle_carries(): void
    {
        ScripturePassage::factory()->create(['bible_id' => 'bible-a', 'normalized_reference' => 'John 3:16']);
        $this->writeBundle(['John 3:16', 'Acts 2:1']);

        $client = $this->mockClientWithBudget();
        $client->expects($this->once())
            ->method('searchPassage')
            ->with('Acts 2:1')
            ->willReturn(new ApiBiblePassageResult(
                passageId: 'ACT.2.1',
                displayReference: 'Acts 2:1',
                htmlContent: '<p>When the day of Pentecost came.</p>',
                copyright: 'NIV',
                fumsToken: 'tok',
            ));
        $this->app->instance(ApiBibleClient::class, $client);

        $this->artisan('historic-import:enrich-scripture-passages', [
            'media-bundle' => $this->bundlePath,
            '--apply' => true,
            '--delay' => 0,
        ])
            ->expectsOutputToContain('Every required Scripture Passage is now present.')
            ->assertExitCode(0);

        $this->assertDatabaseHas('scripture_passages', [
            'bible_id' => 'bible-a',
            'normalized_reference' => 'Acts 2:1',
        ]);
    }

    #[Test]
    public function it_fails_when_an_identity_cannot_be_resolved(): void
    {
        $this->writeBundle(['Hesitations 4:2']);

        $client = $this->mockClientWithBudget();
        $client->expects($this->once())->method('searchPassage')->willReturn(null);
        $this->app->instance(ApiBibleClient::class, $client);

        $this->artisan('historic-import:enrich-scripture-passages', [
            'media-bundle' => $this->bundlePath,
            '--apply' => true,
            '--delay' => 0,
        ])
            ->expectsOutputToContain('bible-a|Hesitations 4:2 (not_found)')
            ->assertExitCode(1);

        $this->assertDatabaseCount('scripture_passages', 0);
    }

    /**
     * HIR0 red test for review finding 8 (Low), owned by package **HIR3**.
     *
     * `--delay` documents itself as "milliseconds to sleep between API calls",
     * but the loop `continue`s past the sleep on both the exception path and the
     * not-found path. Only a resolved passage is paced.
     *
     * That inverts the risk. The pass this command exists for is a large
     * pre-window run against api.bible, and the references most likely to fail
     * are exactly the ones a historic corpus carries — so a run dominated by
     * invalid references issues its calls as fast as the loop executes, which is
     * when throttling matters most.
     *
     * The gaps are measured between the client calls themselves rather than
     * through a faked sleep boundary, so this stays a statement about observable
     * pacing and cannot pass merely because some particular sleep API was used.
     * HIR3 adds the full `Sleep`-faked matrix on top of it.
     *
     * @see docs/reviews/historic-import-commit-review-2026-08-12.md finding 8
     * @see docs/archived-plans/HISTORIC-IMPORT-SAFETY-REMEDIATION-2026-08-12.md §9 (HIR3)
     */
    #[Test]
    #[Group('hir-red')]
    public function it_paces_unsuccessful_api_attempts_as_well_as_successful_ones(): void
    {
        $delayMs = 250;
        $this->writeBundle(['Hesitations 4:2', 'Hesitations 4:3', 'Hesitations 4:4']);

        $calledAt = [];
        $client = $this->stubClientWithBudget();
        $client->method('searchPassage')->willReturnCallback(
            static function () use (&$calledAt): ?ApiBiblePassageResult {
                $calledAt[] = microtime(true);

                return null;
            },
        );
        $this->app->instance(ApiBibleClient::class, $client);

        $this->artisan('historic-import:enrich-scripture-passages', [
            'media-bundle' => $this->bundlePath,
            '--apply' => true,
            '--delay' => $delayMs,
        ])->assertExitCode(1);

        $this->assertCount(3, $calledAt, 'Every missing identity must have been attempted.');

        for ($index = 1; $index < count($calledAt); $index++) {
            $this->assertGreaterThanOrEqual(
                ($delayMs * 0.8) / 1000,
                $calledAt[$index] - $calledAt[$index - 1],
                'An unsuccessful lookup must still be followed by the configured delay.',
            );
        }
    }

    /**
     * HIR3's pacing matrix, measured at the boundary rather than on the clock.
     *
     * The red test above proves the observable gaps are real; these prove which
     * paths reach the sleep at all, which the wall clock cannot distinguish from
     * a slow test runner.
     */
    #[Test]
    public function every_attempted_lookup_is_paced_whatever_its_outcome(): void
    {
        Sleep::fake();
        $this->writeBundle(['John 3:16', 'Hesitations 4:2', 'Numbers 1:1', 'Acts 2:1']);

        $client = $this->stubClientWithBudget();
        $client->method('searchPassage')->willReturn(null);
        $this->app->instance(ApiBibleClient::class, $client);

        $scripture = $this->createStub(ScriptureOperatorService::class);
        $scripture->method('ensurePassage')->willReturnCallback(
            function (string $bibleId, string $reference): array {
                if ($reference === 'Hesitations 4:2') {
                    throw new RuntimeException('api.bible refused the request');
                }

                if ($reference === 'Numbers 1:1') {
                    return ['status' => 'not_found', 'passage' => null];
                }

                return ['status' => 'linked', 'passage' => ScripturePassage::factory()->create([
                    'bible_id' => $bibleId,
                    'normalized_reference' => $reference,
                ])];
            },
        );
        $this->app->instance(ScriptureOperatorService::class, $scripture);

        $this->artisan('historic-import:enrich-scripture-passages', [
            'media-bundle' => $this->bundlePath,
            '--apply' => true,
            '--delay' => 250,
        ])->assertExitCode(1);

        /**
         * Four attempts — one resolved, one thrown, one not found, one resolved
         * — and three gaps between them. The final item has nothing left to pace
         * against, so it does not sleep.
         */
        Sleep::assertSleptTimes(3);
        Sleep::assertSequence([
            Sleep::for(250)->milliseconds(),
            Sleep::for(250)->milliseconds(),
            Sleep::for(250)->milliseconds(),
        ]);
    }

    #[Test]
    public function an_item_the_budget_check_stopped_is_never_paced(): void
    {
        Sleep::fake();
        $this->writeBundle(['John 3:16', 'Acts 2:1']);

        $client = $this->createMock(ApiBibleClient::class);
        $client->method('hasDailyBudget')->willReturn(false);
        $client->expects($this->never())->method('searchPassage');
        $this->app->instance(ApiBibleClient::class, $client);

        $this->artisan('historic-import:enrich-scripture-passages', [
            'media-bundle' => $this->bundlePath,
            '--apply' => true,
            '--delay' => 250,
        ])
            ->expectsOutputToContain('budget_exhausted')
            ->assertExitCode(1);

        Sleep::assertNeverSlept();
    }

    #[Test]
    public function a_zero_delay_paces_nothing(): void
    {
        Sleep::fake();
        ScripturePassage::factory()->create(['bible_id' => 'bible-a', 'normalized_reference' => 'John 3:16']);
        $this->writeBundle(['John 3:16', 'Acts 2:1']);

        $client = $this->stubClientWithBudget();
        $client->method('searchPassage')->willReturn(null);
        $this->app->instance(ApiBibleClient::class, $client);

        $this->artisan('historic-import:enrich-scripture-passages', [
            'media-bundle' => $this->bundlePath,
            '--apply' => true,
            '--delay' => 0,
        ])->assertExitCode(1);

        Sleep::assertNeverSlept();
    }

    /**
     * `(int) '-500'` is a negative sleep and `(int) 'fast'` is no sleep at all.
     * Both read as "the operator asked for pacing and silently got none", so the
     * command refuses before it opens the bundle.
     */
    #[Test]
    #[DataProvider('unusableDelays')]
    public function it_refuses_a_delay_it_cannot_honour(int|string $delay, string $expected): void
    {
        Sleep::fake();
        $this->writeBundle(['John 3:16']);

        $client = $this->mockClientWithBudget();
        $client->expects($this->never())->method('searchPassage');
        $this->app->instance(ApiBibleClient::class, $client);

        $this->artisan('historic-import:enrich-scripture-passages', [
            'media-bundle' => $this->bundlePath,
            '--apply' => true,
            '--delay' => $delay,
        ])
            ->expectsOutputToContain($expected)
            ->assertExitCode(1);

        Sleep::assertNeverSlept();
    }

    /** @return array<string, array{int|string, string}> */
    public static function unusableDelays(): array
    {
        return [
            'negative' => [-500, 'must be a whole number of milliseconds'],
            'not a number' => ['fast', 'must be a whole number of milliseconds'],
            'fractional' => ['12.5', 'must be a whole number of milliseconds'],
            'beyond the bound' => [60_001, 'exceeds the 60000ms bound'],
        ];
    }

    /**
     * A disabled client resolves nothing, so an --apply run that "succeeded"
     * against it would report every identity as an unremarkable not_found and
     * leave the operator believing the pass had run.
     */
    #[Test]
    public function it_refuses_to_apply_while_api_bible_is_disabled(): void
    {
        Config::set('services.api_bible.enabled', false);
        $this->writeBundle(['John 3:16']);

        $client = $this->mockClientWithBudget();
        $client->expects($this->never())->method('searchPassage');
        $this->app->instance(ApiBibleClient::class, $client);

        $this->artisan('historic-import:enrich-scripture-passages', [
            'media-bundle' => $this->bundlePath,
            '--apply' => true,
        ])
            ->expectsOutputToContain('api.bible is disabled')
            ->assertExitCode(1);
    }

    #[Test]
    public function it_fails_on_a_bundle_file_it_cannot_read(): void
    {
        $this->artisan('historic-import:enrich-scripture-passages', [
            'media-bundle' => '/nonexistent/bundle.json',
        ])
            ->expectsOutputToContain('Bundle file is missing')
            ->assertExitCode(1);
    }

    /** @param list<string> $references */
    private function writeBundle(array $references): void
    {
        $bundle = app(HistoricProcessingResultBundle::class)->make(
            str_repeat('6', 64),
            ['pipeline_version' => 1],
            [[
                'date' => '2026-08-02',
                'service' => 'morning',
                'source_manifest_hash' => str_repeat('1', 64),
                'evidence_set_hash' => str_repeat('2', 64),
                'pre_review_hash' => str_repeat('3', 64),
                'media_graph' => [
                    'processing_key' => 'historic-run',
                    'publications' => array_map(static fn (string $reference): array => [
                        'slug' => 'sermon-'.md5($reference),
                        'scripture_passage' => [
                            'bible_id' => 'bible-a',
                            'normalized_reference' => $reference,
                        ],
                        'scripture_passage_outcome' => ['status' => 'linked'],
                    ], $references),
                ],
                'livestream_source_revision' => [],
                'assets' => [],
            ]],
        );

        file_put_contents($this->bundlePath, json_encode($bundle, JSON_THROW_ON_ERROR));
    }

    /** @return MockObject&ApiBibleClient */
    private function mockClientWithBudget(): MockObject
    {
        $client = $this->createMock(ApiBibleClient::class);
        $client->method('hasDailyBudget')->willReturn(true);

        return $client;
    }

    /** @return Stub&ApiBibleClient */
    private function stubClientWithBudget(): Stub
    {
        $client = $this->createStub(ApiBibleClient::class);
        $client->method('hasDailyBudget')->willReturn(true);

        return $client;
    }
}
