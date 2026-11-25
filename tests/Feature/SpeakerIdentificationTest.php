<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Contracts\SpeakerIdentificationInterface;
use App\Data\SpeakerEmbeddingResult;
use App\Data\SpeakerMatchResult;
use App\Enums\PreacherSource;
use App\Enums\SampleSource;
use App\Jobs\IdentifySpeaker;
use App\Models\MediaProcessingLog;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\SpeakerProfile;
use App\Models\SpeakerSample;
use App\Services\Preacher\NullSpeakerIdentificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use OpenAI\Exceptions\TransporterException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientExceptionInterface;
use Tests\TestCase;

class SpeakerIdentificationTest extends TestCase
{
    use RefreshDatabase;

    // =========================================================================
    // Model relationship tests
    // =========================================================================

    #[Test]
    public function test_speaker_profile_belongs_to_preacher(): void
    {
        $preacher = Preacher::factory()->create();
        $profile = SpeakerProfile::factory()->create(['preacher_id' => $preacher->id]);

        $this->assertTrue($profile->preacher->is($preacher));
    }

    #[Test]
    public function test_speaker_profile_has_many_samples(): void
    {
        $profile = SpeakerProfile::factory()->create();
        SpeakerSample::factory()->count(3)->create(['speaker_profile_id' => $profile->id]);

        $this->assertCount(3, $profile->samples);
    }

    #[Test]
    public function test_preacher_has_many_speaker_profiles(): void
    {
        $preacher = Preacher::factory()->create();
        SpeakerProfile::factory()->create([
            'preacher_id' => $preacher->id,
            'provider' => 'provider1',
        ]);
        SpeakerProfile::factory()->create([
            'preacher_id' => $preacher->id,
            'provider' => 'provider2',
        ]);

        $this->assertCount(2, $preacher->speakerProfiles);
    }

    #[Test]
    public function test_speaker_profile_active_scope(): void
    {
        SpeakerProfile::factory()->create(['is_active' => true]);
        SpeakerProfile::factory()->inactive()->create();

        $activeProfiles = SpeakerProfile::active()->get();

        $this->assertCount(1, $activeProfiles);
        $this->assertTrue($activeProfiles->first()->is_active);
    }

    #[Test]
    public function test_speaker_profile_cascades_on_preacher_delete(): void
    {
        $preacher = Preacher::factory()->create();
        $profile = SpeakerProfile::factory()->create(['preacher_id' => $preacher->id]);
        SpeakerSample::factory()->count(2)->create(['speaker_profile_id' => $profile->id]);

        $preacher->delete();

        $this->assertDatabaseMissing('speaker_profiles', ['id' => $profile->id]);
        $this->assertDatabaseMissing('speaker_samples', ['speaker_profile_id' => $profile->id]);
    }

    #[Test]
    public function test_speaker_sample_source_enum_cast(): void
    {
        $sample = SpeakerSample::factory()->backfill()->create();

        $this->assertInstanceOf(SampleSource::class, $sample->source);
        $this->assertEquals(SampleSource::Backfill, $sample->source);
    }

    #[Test]
    public function test_effective_threshold_uses_profile_override(): void
    {
        $profile = SpeakerProfile::factory()->create([
            'accept_threshold' => 0.85,
            'margin_threshold' => 0.15,
        ]);

        $this->assertEquals(0.85, $profile->getEffectiveAcceptThreshold());
        $this->assertEquals(0.15, $profile->getEffectiveMarginThreshold());
    }

    #[Test]
    public function test_effective_threshold_falls_back_to_config(): void
    {
        config([
            'media-processing.speaker_identification.accept_threshold' => 0.75,
            'media-processing.speaker_identification.margin_threshold' => 0.10,
        ]);

        $profile = SpeakerProfile::factory()->create([
            'accept_threshold' => null,
            'margin_threshold' => null,
        ]);

        $this->assertEquals(0.75, $profile->getEffectiveAcceptThreshold());
        $this->assertEquals(0.10, $profile->getEffectiveMarginThreshold());
    }

    // =========================================================================
    // NullSpeakerIdentificationService tests
    // =========================================================================

    #[Test]
    public function test_null_service_returns_failed_embedding(): void
    {
        $service = new NullSpeakerIdentificationService;
        $result = $service->extractEmbedding('/fake/path.mp3');

        $this->assertFalse($result->success);
        $this->assertNull($result->embedding);
        $this->assertNotEmpty($result->errorMessage);
    }

    #[Test]
    public function test_null_service_returns_no_match(): void
    {
        $service = new NullSpeakerIdentificationService;
        $result = $service->identify('/fake/path.mp3', new Collection);

        $this->assertFalse($result->matched);
        $this->assertNotEmpty($result->reason);
    }

    #[Test]
    public function test_null_service_update_profile_returns_unchanged(): void
    {
        $profile = SpeakerProfile::factory()->create(['sample_count' => 5]);
        $service = new NullSpeakerIdentificationService;

        $returned = $service->updateProfile($profile, []);

        $this->assertEquals($profile->id, $returned->id);
        $this->assertEquals(5, $returned->sample_count);
    }

    // =========================================================================
    // SpeakerEmbeddingResult DTO tests
    // =========================================================================

    #[Test]
    public function test_speaker_embedding_result_success_factory(): void
    {
        $embedding = array_fill(0, 256, 0.5);
        $result = SpeakerEmbeddingResult::success($embedding, 60.0);

        $this->assertTrue($result->success);
        $this->assertEquals($embedding, $result->embedding);
        $this->assertEquals(60.0, $result->durationUsed);
        $this->assertNull($result->errorMessage);
    }

    #[Test]
    public function test_speaker_embedding_result_failed_factory(): void
    {
        $result = SpeakerEmbeddingResult::failed('Something went wrong');

        $this->assertFalse($result->success);
        $this->assertNull($result->embedding);
        $this->assertEquals('Something went wrong', $result->errorMessage);
    }

    // =========================================================================
    // SpeakerMatchResult DTO tests
    // =========================================================================

    #[Test]
    public function test_speaker_match_result_no_profiles_factory(): void
    {
        $result = SpeakerMatchResult::noProfiles();

        $this->assertFalse($result->matched);
        $this->assertEquals('No active speaker profiles', $result->reason);
    }

    #[Test]
    public function test_speaker_match_result_error_factory(): void
    {
        $result = SpeakerMatchResult::error('Extraction failed');

        $this->assertFalse($result->matched);
        $this->assertTrue($result->errored);
        $this->assertEquals('Extraction failed', $result->reason);
    }

    #[Test]
    public function test_speaker_match_result_to_log_array(): void
    {
        $result = SpeakerMatchResult::noMatch(0.6, 0.5, [], 'Score too low');

        $log = $result->toLogArray();

        $this->assertArrayHasKey('matched', $log);
        $this->assertArrayHasKey('errored', $log);
        $this->assertArrayHasKey('top_score', $log);
        $this->assertArrayHasKey('reason', $log);
        $this->assertFalse($log['matched']);
        $this->assertFalse($log['errored']);
        $this->assertEquals(0.6, $log['top_score']);
    }
}
