<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Actions\RecordSpeakerNameExtraction;
use App\Data\SpeakerNameDocument;
use App\Data\SpeakerNameReading;
use App\Enums\ServiceSectionType;
use App\Models\InboundEmail;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\PreacherAlias;
use App\Models\ServiceSection;
use App\Models\SpeakerNameExtraction;
use App\Services\Preacher\OpenAiSpeakerNameExtractor;
use App\Services\Preacher\SpeakerNameDocumentBuilder;
use App\Services\Preacher\SpeakerNameMentionResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Named-speaker evidence (video plan §4.1f W12 step 3; register P9).
 */
class SpeakerNameEvidenceTest extends TestCase
{
    use RefreshDatabase;

    // ── Document builder ─────────────────────────────────────────────────────

    /**
     * Sermon bodies, songs and readings name Peter, Mark and Andrew constantly; none of them
     * is the preacher. Only the spoken items, each talk's opening and close, and the lead-in
     * before a talk are read.
     */
    #[Test]
    public function a_run_document_reads_spoken_items_talk_edges_and_lead_ins_only(): void
    {
        $run = $this->runWithTranscript([
            ['start' => 0, 'end' => 20, 'text' => 'Welcome everyone, we have a visitor today, Brian Hassler, who is going to preach.'],
            ['start' => 20, 'end' => 50, 'text' => 'Sung lyric about the king.'],
            ['start' => 200, 'end' => 240, 'text' => 'Peter is going to come and preach to us now.'],
            ['start' => 240, 'end' => 300, 'text' => 'Reading from Mark chapter one about Andrew and Peter.'],
            ['start' => 300, 'end' => 320, 'text' => 'Good morning, my name is Brian.'],
            ['start' => 600, 'end' => 640, 'text' => 'Simon Peter and Andrew his brother left their nets.'],
            ['start' => 1960, 'end' => 2000, 'text' => 'Amen. Thank you.'],
        ]);
        $this->section($run, ServiceSectionType::Welcome, 0, 20, 1);
        $this->section($run, ServiceSectionType::Song, 20, 240, 2);
        $this->section($run, ServiceSectionType::BibleReading, 240, 300, 3);
        $this->section($run, ServiceSectionType::Sermon, 300, 2000, 4);

        $document = app(SpeakerNameDocumentBuilder::class)->forRun($run->fresh());
        $text = implode(' | ', array_column($document->passages, 'text'));

        $this->assertStringContainsString('Brian Hassler, who is going to preach', $text);
        $this->assertStringContainsString('my name is Brian', $text);
        $this->assertStringContainsString('Amen. Thank you.', $text);
        $this->assertStringNotContainsString('Sung lyric', $text);
        $this->assertStringNotContainsString('Simon Peter and Andrew', $text);
        $this->assertSame('2024-05-12', $document->date);
        $this->assertSame('morning', $document->service);
    }

    /**
     * The four minutes before a talk are read as a time window, whatever sections or gaps
     * they cross. On 2023-11-26 "Andrew's going to come up" fell in an 8-second gap between a
     * reading and the song before the sermon, belonged to no section, and was missed.
     */
    #[Test]
    public function the_minutes_before_a_talk_are_read_across_sections_and_gaps(): void
    {
        $run = $this->runWithTranscript([
            ['start' => 100, 'end' => 140, 'text' => 'Earlier reading about Andrew and Peter.'],
            ['start' => 1522, 'end' => 1597, 'text' => 'This is the word of the Lord.'],
            ['start' => 1599, 'end' => 1604, 'text' => "Andrew's going to come up."],
            ['start' => 1606, 'end' => 1720, 'text' => 'Sung verse.'],
            ['start' => 1723, 'end' => 1760, 'text' => 'Opening of the talk.'],
        ]);
        $this->section($run, ServiceSectionType::BibleReading, 90, 150, 1);
        $this->section($run, ServiceSectionType::BibleReading, 1522, 1598, 2);
        $this->section($run, ServiceSectionType::Song, 1606, 1723, 3);
        $this->section($run, ServiceSectionType::Sermon, 1723, 3000, 4);

        $text = implode(' ', array_column(app(SpeakerNameDocumentBuilder::class)->forRun($run->fresh())->passages, 'text'));

        $this->assertStringContainsString("Andrew's going to come up.", $text);
        $this->assertStringNotContainsString('Earlier reading about Andrew', $text);
    }

    #[Test]
    public function a_run_without_a_stored_transcript_is_an_empty_document(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create(['processing_metadata' => []]);
        $this->section($run, ServiceSectionType::Welcome, 0, 20, 1);

        $document = app(SpeakerNameDocumentBuilder::class)->forRun($run);

        $this->assertTrue($document->isEmpty());
        $this->assertSame('not_recorded', $document->provenance['transcript']['status']);
    }

    #[Test]
    public function an_email_document_takes_its_resolved_date_and_leaves_the_service_open_when_it_covers_both(): void
    {
        $email = InboundEmail::factory()->create([
            'subject' => 'details for sunday 26th july',
            'body_plain' => 'Andrew Wilson is our preacher this morning.',
            'processing_metadata' => [
                'parsing' => ['resolved_date' => '2026-07-26', 'resolved_service' => 'morning'],
                'archive' => ['services_present' => ['morning', 'evening']],
            ],
        ]);

        $document = app(SpeakerNameDocumentBuilder::class)->forEmail($email);

        $this->assertSame('2026-07-26', $document->date);
        $this->assertNull($document->service);
        $this->assertStringContainsString('Andrew Wilson is our preacher this morning.', $document->passages[0]['text']);
    }

    // ── Extractor validation (no provider call) ──────────────────────────────

    /**
     * A stored mention is always something the document says: a quote that is not in its
     * passage, or a name that is not in its quote, is dropped, however plausible.
     */
    #[Test]
    public function the_extractor_keeps_only_mentions_quoted_verbatim_from_their_passage(): void
    {
        $document = $this->document([['label' => 'welcome', 'text' => 'Welcome. Malcolm Jones will be preaching this evening.', 'start' => 0.0]]);
        $content = json_encode(['mentions' => [
            ['name' => 'Malcolm Jones', 'role' => 'preaching', 'service_reference' => 'this_evening', 'organisation' => null, 'quote' => 'Malcolm  Jones will be preaching', 'passage' => 0],
            ['name' => 'Mark Drury', 'role' => 'preaching', 'service_reference' => 'this_service', 'organisation' => null, 'quote' => 'Mark Drury is preaching', 'passage' => 0],
            ['name' => 'Andrew', 'role' => 'preaching', 'service_reference' => 'this_service', 'organisation' => null, 'quote' => 'Malcolm Jones will be preaching', 'passage' => 0],
            ['name' => 'Malcolm', 'role' => 'singing', 'service_reference' => 'this_service', 'organisation' => null, 'quote' => 'Malcolm Jones', 'passage' => 0],
            ['name' => 'Malcolm', 'role' => 'preaching', 'service_reference' => 'this_service', 'organisation' => null, 'quote' => 'Malcolm Jones', 'passage' => 3],
        ]], JSON_THROW_ON_ERROR);

        $reading = app(OpenAiSpeakerNameExtractor::class)->validated($content, $document, []);

        $this->assertSame('completed', $reading->status);
        $this->assertCount(1, $reading->mentions);
        $this->assertSame('Malcolm Jones', $reading->mentions[0]['name']);
        $this->assertSame(
            ['quote_not_in_passage', 'name_not_in_quote', 'bad_role', 'unknown_passage'],
            array_column($reading->provenance['dropped'], 'reason'),
        );
    }

    #[Test]
    public function a_response_that_is_not_the_schema_is_a_failed_reading(): void
    {
        $reading = app(OpenAiSpeakerNameExtractor::class)->validated('{"names": []}', $this->document([]), []);

        $this->assertTrue($reading->failedReading());
        $this->assertSame([], $reading->mentions);
    }

    // ── Resolver ─────────────────────────────────────────────────────────────

    #[Test]
    public function a_reference_is_placed_relative_to_its_document(): void
    {
        $resolver = app(SpeakerNameMentionResolver::class);

        $this->assertSame(['date' => '2024-05-12', 'service' => 'evening'], $resolver->target('2024-05-12', 'evening', 'this_service'));
        $this->assertSame(['date' => '2024-05-12', 'service' => 'morning'], $resolver->target('2024-05-12', null, 'this_morning'));
        $this->assertSame(['date' => '2024-05-19', 'service' => null], $resolver->target('2024-05-12', 'morning', 'next_sunday'));
        $this->assertSame(['date' => '2024-05-19', 'service' => 'evening'], $resolver->target('2024-05-12', 'morning', 'next_sunday_evening'));
        $this->assertSame(['date' => '2024-05-12', 'service' => 'morning'], $resolver->target('2024-05-09', 'morning', 'next_sunday_morning'));
        $this->assertSame(['date' => '2024-05-05', 'service' => null], $resolver->target('2024-05-12', 'morning', 'last_sunday'));
        $this->assertSame(['date' => '2024-05-05', 'service' => 'evening'], $resolver->target('2024-05-12', 'morning', 'last_sunday_evening'));
        $this->assertSame(['date' => null, 'service' => null], $resolver->target('2024-05-12', 'morning', 'unclear'));
        $this->assertSame(['date' => null, 'service' => null], $resolver->target(null, 'morning', 'this_service'));
    }

    #[Test]
    public function names_resolve_read_only_and_an_unknown_name_stays_as_said(): void
    {
        $andrew = Preacher::factory()->create(['name' => 'Andrew Wilson', 'slug' => 'andrew-wilson']);
        PreacherAlias::query()->updateOrCreate(['alias' => 'a. wilson'], ['preacher_id' => $andrew->id]);
        $malcolm = Preacher::factory()->create(['name' => 'Malcolm Jones', 'slug' => 'malcolm-jones']);
        $peterOne = Preacher::factory()->create(['name' => 'Peter Clarridge', 'slug' => 'peter-clarridge']);
        $peterTwo = Preacher::factory()->create(['name' => 'Peter Brown', 'slug' => 'peter-brown']);
        $preachers = Preacher::query()->count();
        $resolver = app(SpeakerNameMentionResolver::class);

        $this->assertSame(['resolution' => 'full_name', 'preacher_id' => $andrew->id, 'candidate_preacher_ids' => [$andrew->id]], $resolver->preacher('Rev. Andrew Wilson'));
        $this->assertSame('first_name', $resolver->preacher('Malcolm')['resolution']);
        $this->assertSame($malcolm->id, $resolver->preacher('Malcolm')['preacher_id']);
        $this->assertSame($andrew->id, $resolver->preacher('Andrew W')['preacher_id']);
        $this->assertSame(['resolution' => 'ambiguous', 'preacher_id' => null, 'candidate_preacher_ids' => [$peterOne->id, $peterTwo->id]], $resolver->preacher('Peter'));
        $this->assertSame(['resolution' => 'unresolved', 'preacher_id' => null, 'candidate_preacher_ids' => null], $resolver->preacher('Terry Bear'));
        $this->assertSame($preachers, Preacher::query()->count());
    }

    // ── Recorder ─────────────────────────────────────────────────────────────

    #[Test]
    public function a_reading_is_stored_once_and_a_changed_document_supersedes_it(): void
    {
        $malcolm = Preacher::factory()->create(['name' => 'Malcolm Jones', 'slug' => 'malcolm-jones']);
        $recorder = app(RecordSpeakerNameExtraction::class);
        $document = $this->document([['label' => 'notices', 'text' => 'Next Sunday Malcolm will be preaching.', 'start' => 42.0]]);
        $reading = new SpeakerNameReading(status: 'completed', mentions: [[
            'name' => 'Malcolm', 'role' => 'preaching', 'service_reference' => 'next_sunday',
            'organisation' => null, 'quote' => 'Malcolm will be preaching', 'passage' => 0,
        ]]);

        $this->assertFalse($recorder->isCurrent($document));
        $this->assertSame('stored', $recorder->record($document, $reading));
        $this->assertTrue($recorder->isCurrent($document));
        $this->assertSame('unchanged', $recorder->record($document, $reading));

        $mention = SpeakerNameExtraction::query()->current()->sole()->mentions()->sole();
        $this->assertSame('2024-05-19', $mention->target_date?->toDateString());
        $this->assertNull($mention->target_service);
        $this->assertSame('first_name', $mention->resolution);
        $this->assertSame($malcolm->id, $mention->preacher_id);
        $this->assertSame(42.0, $mention->cue_start);

        $changed = $this->document([['label' => 'notices', 'text' => 'Next Sunday Malcolm will be preaching. Changed.', 'start' => 42.0]]);
        $this->assertSame('stored', $recorder->record($changed, $reading));
        $this->assertSame(2, SpeakerNameExtraction::query()->count());
        $this->assertSame($changed->inputHash(), SpeakerNameExtraction::query()->current()->sole()->input_hash);
    }

    #[Test]
    public function a_failed_reading_is_recorded_and_read_again_next_time(): void
    {
        $recorder = app(RecordSpeakerNameExtraction::class);
        $document = $this->document([['label' => 'welcome', 'text' => 'Welcome.', 'start' => 0.0]]);

        $this->assertSame('stored', $recorder->record($document, SpeakerNameReading::failed('The response stopped early (length).')));
        $this->assertFalse($recorder->isCurrent($document));
        $this->assertSame('failed', SpeakerNameExtraction::query()->current()->sole()->status);
    }

    /**
     * @param  list<array{label: string, text: string, start: float|null}>  $passages
     */
    private function document(array $passages): SpeakerNameDocument
    {
        return new SpeakerNameDocument(
            sourceType: SpeakerNameExtraction::SOURCE_TRANSCRIPT,
            sourceId: 7,
            date: '2024-05-12',
            service: 'morning',
            passages: $passages,
            versions: ['extractor' => 'test'],
        );
    }

    /**
     * @param  list<array{start: float|int, end: float|int, text: string}>  $cues
     */
    private function runWithTranscript(array $cues): MediaProcessingLog
    {
        Storage::fake('speaker_names_test');
        config(['media-processing.storage.service_artifact_disk' => 'speaker_names_test']);
        $path = 'service-transcripts/speaker-names.json';
        Storage::disk('speaker_names_test')->put($path, json_encode(['cues' => $cues, 'duration' => 2000, 'source' => 'sidecar'], JSON_THROW_ON_ERROR));

        return MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2024-05-12',
            'extracted_service' => 'morning',
            'church_service_id' => null,
            'processing_metadata' => ['service_transcript_path' => $path],
        ]);
    }

    private function section(MediaProcessingLog $run, ServiceSectionType $type, float $start, float $end, int $order): ServiceSection
    {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => $type->value,
            'section_order' => $order,
            'title' => ucfirst($type->value),
            'start_time' => $start,
            'end_time' => $end,
            'duration' => $end - $start,
        ]);
    }
}
