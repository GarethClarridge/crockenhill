<?php

declare(strict_types=1);

namespace Tests\Feature\Actions;

use App\Actions\HoldSermonsSharingAudio;
use App\Enums\RecordingAvailability;
use App\Models\Sermon;
use App\Models\SermonAudioFingerprint;
use App\Services\Media\Audio\LoudnessEnvelope;
use App\Services\Sermon\SuspectRecordingHold;
use App\Support\MediaAssetPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\SyntheticLoudness;
use Tests\TestCase;

class HoldSermonsSharingAudioTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, string> envelope by audio path */
    private array $envelopes = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(MediaAssetPath::disk());

        $extractor = $this->getMockBuilder(LoudnessEnvelope::class)->onlyMethods(['fromFile'])->getMock();
        $extractor->method('fromFile')->willReturnCallback(fn (string $path): ?string => $this->envelopes[basename($path)] ?? null);
        $this->app->instance(LoudnessEnvelope::class, $extractor);
    }

    #[Test]
    public function it_stores_the_envelope_of_a_two_hour_recording(): void
    {
        $envelope = str_repeat("\x80", 72000);
        $sermon = $this->sermonWithAudio('two-hour.mp3', $envelope);

        app(HoldSermonsSharingAudio::class)($sermon);

        $stored = SermonAudioFingerprint::query()->where('sermon_id', $sermon->id)->firstOrFail();
        $this->assertSame($envelope, $stored->envelope);
        $this->assertSame(7200, $stored->seconds);
    }

    /**
     * Sermon 284 (filed as Bryan Martin's "God's Soverign Favour To David", 2006-05-21) held a copy of
     * sermon 280's audio ("Ambition", 2006-05-14): the same recording, starting a few seconds
     * differently. Both are held; neither is withdrawn.
     */
    #[Test]
    public function it_holds_both_sermons_when_one_holds_a_copy_of_the_others_audio(): void
    {
        $original = $this->sermonWithAudio('ambition.mp3', SyntheticLoudness::recording(280, 1900), ['id' => 280, 'preacher' => 'Bryan Martin']);
        $copy = $this->sermonWithAudio('david.mp3', SyntheticLoudness::reencoded(SyntheticLoudness::startingLater($this->envelopes['ambition.mp3'], 4, 77), 3), ['id' => 284, 'preacher' => 'Bryan Martin']);

        $this->assertSame([], app(HoldSermonsSharingAudio::class)($original)['partners']);
        $outcome = app(HoldSermonsSharingAudio::class)($copy);

        $this->assertSame([280], $outcome['partners']);

        foreach ([[$original->fresh(), 284], [$copy->fresh(), 280]] as [$sermon, $partner]) {
            $this->assertTrue($sermon->needs_preacher_review);
            $this->assertSame([$partner], $sermon->recording_metadata[SuspectRecordingHold::KEY]['checks']['duplicate_audio']['partners']);
            $this->assertNotNull($sermon->audio_file_path, 'The check withdraws nothing.');
            $this->assertNotSame(RecordingAvailability::NoRecording, $sermon->recording_availability);
        }

        $this->assertSame('Bryan Martin', $copy->fresh()->preacher);
    }

    #[Test]
    public function it_holds_nothing_for_different_recordings_but_keeps_their_fingerprints(): void
    {
        $one = $this->sermonWithAudio('one.mp3', SyntheticLoudness::recording(1, 1900));
        $two = $this->sermonWithAudio('two.mp3', SyntheticLoudness::recording(2, 1900));

        app(HoldSermonsSharingAudio::class)($one);
        $this->assertSame([], app(HoldSermonsSharingAudio::class)($two)['partners']);

        $this->assertFalse($one->fresh()->needs_preacher_review);
        $this->assertFalse($two->fresh()->needs_preacher_review);
        $this->assertSame(2, SermonAudioFingerprint::query()->count());
        $this->assertNull($two->fresh()->recording_metadata);
    }

    #[Test]
    public function it_ignores_a_sermon_already_withdrawn_for_having_no_recording(): void
    {
        $withdrawn = $this->sermonWithAudio('old.mp3', SyntheticLoudness::recording(5, 1900));
        app(HoldSermonsSharingAudio::class)($withdrawn);
        $withdrawn->update(['recording_availability' => RecordingAvailability::NoRecording]);

        $same = $this->sermonWithAudio('new.mp3', $this->envelopes['old.mp3']);

        $this->assertSame([], app(HoldSermonsSharingAudio::class)($same)['partners']);
    }

    #[Test]
    public function it_measures_a_file_once_and_does_not_raise_the_same_hold_again(): void
    {
        $one = $this->sermonWithAudio('one.mp3', SyntheticLoudness::recording(9, 1900));
        $two = $this->sermonWithAudio('two.mp3', SyntheticLoudness::startingLater($this->envelopes['one.mp3'], 10, 8));
        app(HoldSermonsSharingAudio::class)($one);
        app(HoldSermonsSharingAudio::class)($two);

        // The operator reviewed it and saved the sermon, which clears the review flag.
        $two->fresh()->update(['needs_preacher_review' => false]);
        app(HoldSermonsSharingAudio::class)($two->fresh());

        $this->assertFalse($two->fresh()->needs_preacher_review, 'The same evidence is not raised twice.');
        $this->assertSame(2, SermonAudioFingerprint::query()->count());
    }

    #[Test]
    public function it_withdraws_both_holds_once_the_audio_no_longer_matches(): void
    {
        $one = $this->sermonWithAudio('one.mp3', SyntheticLoudness::recording(9, 1900));
        $two = $this->sermonWithAudio('two.mp3', SyntheticLoudness::startingLater($this->envelopes['one.mp3'], 10, 8));
        app(HoldSermonsSharingAudio::class)($one);
        app(HoldSermonsSharingAudio::class)($two);

        // The right recording is attached to the second sermon.
        Storage::disk(MediaAssetPath::disk())->put('sermons/audio/two.mp3', 'the right recording');
        $this->envelopes['two.mp3'] = SyntheticLoudness::recording(10, 1900);
        app(HoldSermonsSharingAudio::class)($two->fresh());

        foreach ([$one, $two] as $sermon) {
            $this->assertFalse($sermon->fresh()->needs_preacher_review);
            $this->assertNull($sermon->fresh()->recording_metadata);
        }
    }

    #[Test]
    public function it_makes_no_claim_when_the_audio_cannot_be_measured(): void
    {
        $sermon = $this->sermonWithAudio('unreadable.mp3', null);

        $this->assertSame([], app(HoldSermonsSharingAudio::class)($sermon)['partners']);
        $this->assertSame(0, SermonAudioFingerprint::query()->count());
    }

    #[Test]
    public function it_leaves_a_sermon_with_no_audio_alone(): void
    {
        $sermon = Sermon::factory()->create(['audio_file_path' => null]);

        $this->assertSame([], app(HoldSermonsSharingAudio::class)($sermon)['partners']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function sermonWithAudio(string $name, ?string $envelope, array $attributes = []): Sermon
    {
        if ($envelope !== null) {
            $this->envelopes[$name] = $envelope;
        }

        Storage::disk(MediaAssetPath::disk())->put("sermons/audio/{$name}", "bytes of {$name}");

        return Sermon::factory()->create([
            'audio_file_path' => "sermons/audio/{$name}",
            'needs_preacher_review' => false,
            'recording_metadata' => null,
            ...$attributes,
        ]);
    }
}
