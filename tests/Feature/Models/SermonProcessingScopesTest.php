<?php

declare(strict_types=1);

namespace Tests\Feature\Models;

use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SermonProcessingScopesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function scope_automated_finds_sermons_with_transcript_or_processing_logs(): void
    {
        /** @var Sermon $automatedByTranscript */
        $automatedByTranscript = Sermon::factory()->create([
            'transcript_file_path' => 'transcripts/sermon.txt',
        ]);

        /** @var Sermon $automatedByLog */
        $automatedByLog = Sermon::factory()->create([
            'transcript_file_path' => null,
        ]);
        MediaProcessingLog::factory()->create([
            'sermon_id' => $automatedByLog->id,
        ]);

        /** @var Sermon $manual */
        $manual = Sermon::factory()->create([
            'transcript_file_path' => null,
        ]);

        $results = Sermon::automated()->get();

        $this->assertTrue($results->contains($automatedByTranscript));
        $this->assertTrue($results->contains($automatedByLog));
        $this->assertFalse($results->contains($manual));
    }

    #[Test]
    public function scope_manual_finds_sermons_without_transcript_and_without_processing_logs(): void
    {
        /** @var Sermon $automatedByTranscript */
        $automatedByTranscript = Sermon::factory()->create([
            'transcript_file_path' => 'transcripts/sermon.txt',
        ]);

        /** @var Sermon $automatedByLog */
        $automatedByLog = Sermon::factory()->create([
            'transcript_file_path' => null,
        ]);
        MediaProcessingLog::factory()->create([
            'sermon_id' => $automatedByLog->id,
        ]);

        /** @var Sermon $manual */
        $manual = Sermon::factory()->create([
            'transcript_file_path' => null,
        ]);

        $results = Sermon::manual()->get();

        $this->assertFalse($results->contains($automatedByTranscript));
        $this->assertFalse($results->contains($automatedByLog));
        $this->assertTrue($results->contains($manual));
    }
}
