<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Data\SpeakerNameDocument;
use App\Models\InboundEmail;
use App\Services\Preacher\OpenAiSpeakerNameExtractor;
use App\Services\Preacher\SpeakerNameDocumentBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The date an order-of-service email is "for" (video plan §4.1f W12 step 3).
 *
 * "Next Sunday" in an email is counted from the service the email is for, not from the day it
 * was sent. When the parser found no date in an email it fell back to the day it was received, so
 * a Friday email for Sunday's service got a Friday date, and its "Next Sunday: Gareth preaching"
 * notice was bound to the coming Sunday instead of the one after (sermon 858, 2026-03-01).
 */
class SpeakerNameEmailDateTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function fallbackDates(): array
    {
        return [
            'Friday, for Sunday' => ['2026-02-27', '2026-02-27', 'Fwd: order of service for sunday morning', '2026-03-01'],
            'Saturday, for tomorrow' => ['2026-03-14', '2026-03-14', 'Revised order of service for tomorrow morning', '2026-03-15'],
            'Wednesday, details for Sunday' => ['2025-11-19', '2025-11-19', 'Re: details for sunday', '2025-11-23'],
        ];
    }

    #[Test]
    #[DataProvider('fallbackDates')]
    public function a_date_that_is_only_the_day_it_was_received_becomes_the_sunday_it_is_for(string $received, string $resolved, string $subject, string $expected): void
    {
        $document = $this->documentFor($received, $resolved, $subject);

        $this->assertSame($expected, $document->date);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function datesToKeep(): array
    {
        return [
            'an explicit Christmas Day date' => ['2025-12-23', '2025-12-25', 'Fwd: Christmas Day order of service'],
            'an explicit Good Friday date' => ['2023-04-06', '2023-04-07', 'final order of service for good friday'],
            'Good Friday received on the day' => ['2023-04-07', '2023-04-07', 'Good Friday order of service'],
            'Maundy Thursday received on the day' => ['2023-04-06', '2023-04-06', 'Fwd: maundy thurs order of service'],
            'already a Sunday' => ['2026-03-01', '2026-03-01', 'Sunday morning order of service'],
            'a Christmas email received on a Monday' => ['2023-12-25', '2023-12-25', 'christmas morning'],
        ];
    }

    #[Test]
    #[DataProvider('datesToKeep')]
    public function a_date_the_email_really_names_is_left_alone(string $received, string $resolved, string $subject): void
    {
        $document = $this->documentFor($received, $resolved, $subject);

        $this->assertSame($resolved, $document->date);
    }

    #[Test]
    public function an_email_with_no_date_stays_without_one(): void
    {
        $email = InboundEmail::factory()->create([
            'subject' => 'order of service for sunday',
            'received_at' => '2026-02-27 09:00:00',
            'processing_metadata' => ['parsing' => ['resolved_service' => 'morning']],
        ]);

        $this->assertNull(app(SpeakerNameDocumentBuilder::class)->forEmail($email)->date);
    }

    /**
     * Addressing someone is not crediting them. "Gareth, please see attached PP" asks Gareth to put a
     * slide up; it is not a statement that Gareth preaches (sermon 1164, 2023-01-08).
     */
    #[Test]
    public function the_extractor_is_told_an_addressee_is_not_a_speaker(): void
    {
        $prompt = app(OpenAiSpeakerNameExtractor::class)->systemPrompt();

        $this->assertStringContainsStringIgnoringCase('addressed', $prompt);
        $this->assertStringContainsString('please see attached PP', $prompt);
    }

    #[Test]
    public function the_prompt_version_moved_so_existing_emails_are_read_again(): void
    {
        $this->assertSame('speaker-names-prompt-3', OpenAiSpeakerNameExtractor::PROMPT_VERSION);
    }

    private function documentFor(string $received, string $resolved, string $subject): SpeakerNameDocument
    {
        $email = InboundEmail::factory()->create([
            'subject' => $subject,
            'received_at' => $received.' 09:00:00',
            'processing_metadata' => ['parsing' => ['resolved_date' => $resolved, 'resolved_service' => 'morning']],
        ]);

        return app(SpeakerNameDocumentBuilder::class)->forEmail($email);
    }
}
