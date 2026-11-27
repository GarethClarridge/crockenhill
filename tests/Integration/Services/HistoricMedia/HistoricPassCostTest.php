<?php

declare(strict_types=1);

namespace Tests\Integration\Services\HistoricMedia;

use App\Services\HistoricMedia\HistoricPassCost;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class HistoricPassCostTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        File::delete($this->files);

        parent::tearDown();
    }

    #[Test]
    public function it_prices_the_passs_own_calls_and_keeps_calls_with_no_run_apart(): void
    {
        $log = $this->log([
            $this->line('2026-11-27 12:00:00', ['processing_id' => 'in-pass', 'input_tokens' => 1_000_000, 'cached_input_tokens' => 500_000, 'output_tokens' => 100_000]),
            $this->line('2026-11-27 12:00:01', ['processing_id' => 'in-pass', 'service_tier' => 'flex', 'input_tokens' => 1_000_000]),
            // No run id (talk types, speaker names): counted only inside the pass's window.
            $this->line('2026-11-27 12:30:00', ['processing_id' => null, 'operation' => 'talk_type', 'input_tokens' => 1_000_000]),
            $this->line('2026-11-26 09:00:00', ['processing_id' => null, 'operation' => 'talk_type', 'input_tokens' => 9_000_000]),
            $this->line('2026-11-27 12:00:02', ['processing_id' => 'another-run', 'input_tokens' => 9_000_000]),
            // An earlier round of the same run is not this pass's spend.
            $this->line('2026-11-20 12:00:00', ['processing_id' => 'in-pass', 'input_tokens' => 9_000_000]),
            '[2026-11-27 12:00:03] local.INFO: Something else {"processing_id":"in-pass"}',
        ]);

        $cost = $this->cost($log);

        // 0.5M fresh at $2 + 0.5M cached at $0.20 + 0.1M out at $10, then a flex call at half price.
        $this->assertSame(2, $cost['attributed']['calls']);
        $this->assertEqualsWithDelta(2.10 + 1.00, $cost['attributed']['usd'], 0.000001);
        $this->assertSame(1, $cost['unattributed']['calls']);
        $this->assertEqualsWithDelta(2.00, $cost['unattributed']['usd'], 0.000001);
        $this->assertSame(['talk_type'], array_column($cost['unattributed']['groups'], 'operation'));
        $this->assertEqualsWithDelta(5.10, $cost['total_usd'], 0.000001);
        $this->assertSame([], $cost['unpriced']);
        $this->assertNotEmpty($cost['not_logged']);
    }

    #[Test]
    public function a_model_or_tier_without_a_stated_price_is_named_and_left_out_of_the_total(): void
    {
        $log = $this->log([
            $this->line('2026-11-27 12:00:00', ['processing_id' => 'in-pass', 'requested_model' => 'unknown-model', 'input_tokens' => 5]),
            $this->line('2026-11-27 12:00:01', ['processing_id' => 'in-pass', 'service_tier' => 'priority', 'input_tokens' => 7]),
        ]);

        $cost = $this->cost($log);

        $this->assertSame(0.0, $cost['total_usd']);
        $this->assertSame(['unknown-model', 'test-model'], array_column($cost['unpriced'], 'model'));
        $this->assertSame([5, 7], array_column($cost['unpriced'], 'input_tokens'));
    }

    #[Test]
    public function it_refuses_a_log_it_cannot_read_rather_than_reporting_no_spend(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('usage log');

        $this->cost('/nonexistent/laravel.log');
    }

    /** @return array<string, mixed> */
    private function cost(string $log): array
    {
        return app(HistoricPassCost::class)->report(
            [$log],
            [
                'format' => 'crockenhill-openai-price-snapshot',
                'taken_at' => '2026-11-27',
                'unit' => 'per_million_tokens',
                'service_tier_multipliers' => ['flex' => 0.5],
                'models' => ['test-model' => ['input' => 2.0, 'cached_input' => 0.2, 'output' => 10.0]],
            ],
            ['in-pass'],
            Carbon::parse('2026-11-27 11:00:00'),
            Carbon::parse('2026-11-27 13:00:00'),
        );
    }

    /** @param array<string, mixed> $context */
    private function line(string $at, array $context): string
    {
        return "[{$at}] local.INFO: OpenAI chat completion usage ".json_encode([
            'operation' => 'service_structure',
            'requested_model' => 'test-model',
            'service_tier' => 'default',
            'input_tokens' => 0,
            'cached_input_tokens' => 0,
            'output_tokens' => 0,
            ...$context,
        ]).' ';
    }

    /** @param list<string> $lines */
    private function log(array $lines): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'usage-log');
        file_put_contents($path, implode("\n", $lines)."\n");

        return $this->files[] = $path;
    }
}
