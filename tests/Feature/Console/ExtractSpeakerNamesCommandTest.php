<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Contracts\SpeakerNameExtractor;
use App\Data\SpeakerNameDocument;
use App\Data\SpeakerNameReading;
use App\Models\InboundEmail;
use App\Models\Preacher;
use App\Models\SpeakerNameExtraction;
use App\Models\SpeakerNameMention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `speakers:extract-names` (video plan §4.1f W12 step 3; register P9).
 */
class ExtractSpeakerNamesCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_preview_makes_no_call_and_stores_nothing(): void
    {
        $this->email('2026-07-26', 'Andrew Wilson is our preacher this morning.');
        $extractor = $this->mock(SpeakerNameExtractor::class);
        $extractor->shouldNotReceive('read');

        $this->artisan('speakers:extract-names', ['--emails' => true])
            ->expectsOutputToContain('Preview (no calls made)')
            ->assertSuccessful();

        $this->assertSame(0, SpeakerNameExtraction::query()->count());
    }

    #[Test]
    public function apply_stores_each_document_once_and_assigns_no_preacher(): void
    {
        $andrew = Preacher::factory()->create(['name' => 'Andrew Wilson', 'slug' => 'andrew-wilson']);
        $this->email('2026-07-26', 'Andrew Wilson is our preacher this morning.');
        $this->email('2025-01-05', '');

        $extractor = $this->mock(SpeakerNameExtractor::class);
        $extractor->shouldReceive('read')->once()->andReturnUsing(fn (SpeakerNameDocument $document): SpeakerNameReading => new SpeakerNameReading(
            status: 'completed',
            mentions: [['name' => 'Andrew Wilson', 'role' => 'preaching', 'service_reference' => 'this_morning',
                'organisation' => null, 'quote' => 'Andrew Wilson is our preacher this morning', 'passage' => 0]],
        ));

        $this->artisan('speakers:extract-names', ['--emails' => true, '--apply' => true])->assertSuccessful();
        $this->artisan('speakers:extract-names', ['--emails' => true, '--apply' => true])->assertSuccessful();

        $mention = SpeakerNameMention::query()->sole();
        $this->assertSame('2026-07-26', $mention->target_date?->toDateString());
        $this->assertSame('morning', $mention->target_service);
        $this->assertSame($andrew->id, $mention->preacher_id);
        $this->assertSame(1, SpeakerNameExtraction::query()->count());
    }

    #[Test]
    public function the_date_range_and_limit_bound_what_is_read(): void
    {
        $this->email('2020-03-01', 'Mark is preaching.');
        $this->email('2024-03-03', 'Peter is preaching.');
        $this->email('2024-03-10', 'Jon is preaching.');

        $extractor = $this->mock(SpeakerNameExtractor::class);
        $extractor->shouldReceive('read')->once()->andReturn(new SpeakerNameReading(status: 'completed'));

        $this->artisan('speakers:extract-names', ['--emails' => true, '--from' => '2024-01-01', '--limit' => 1, '--apply' => true])
            ->assertSuccessful();

        $this->assertSame('2024-03-03', SpeakerNameExtraction::query()->sole()->document_date?->toDateString());
    }

    #[Test]
    public function an_invalid_date_is_refused(): void
    {
        $this->artisan('speakers:extract-names', ['--from' => '1 May'])->assertFailed();
    }

    private function email(string $date, string $body): InboundEmail
    {
        return InboundEmail::factory()->create([
            'subject' => 'Order of service',
            'body_plain' => $body,
            'processing_metadata' => ['parsing' => ['resolved_date' => $date, 'resolved_service' => 'morning']],
        ]);
    }
}
