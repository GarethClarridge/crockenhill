<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Data\ProcessingMetadata;
use App\Services\ChurchService\Structure\ValidationContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class ValidationContextTest extends TestCase
{
    /**
     * A lossless video concatenation is the fragments left between songs excised for copyright, so it holds no songs.
     */
    #[Test]
    public function a_lossless_video_concatenation_omits_its_songs(): void
    {
        $this->assertTrue(ValidationContext::recordingOmitsSongs($this->withConcatenation('lossless')));
    }

    /**
     * Two tape sides of one audio service are joined whole (canary 38, 142, 216, 11-28): nothing was cut out,
     * so the songs on them are still there to detect and clip.
     */
    #[Test]
    public function two_tape_sides_joined_whole_keep_their_songs(): void
    {
        $this->assertFalse(ValidationContext::recordingOmitsSongs($this->withConcatenation('sample_join')));
    }

    #[Test]
    #[TestWith(['none'])]
    #[TestWith([''])]
    #[TestWith([null])]
    public function a_single_recording_keeps_its_songs(?string $concatenation): void
    {
        $this->assertFalse(ValidationContext::recordingOmitsSongs($this->withConcatenation($concatenation)));
        $this->assertFalse(ValidationContext::recordingOmitsSongs(null));
    }

    #[Test]
    public function a_silent_tail_must_cover_the_entire_remainder(): void
    {
        $gap = ['start' => 200.0, 'end' => 550.0, 'reason' => 'decode_failed'];
        $silence = ['start' => 550.0, 'end' => 600.0, 'reason' => 'window_holds_no_sound'];

        $this->assertFalse((new ValidationContext(600.0, 200.0, unobservableWindows: [$gap, $silence]))->recordingHoldsNoSoundAfter(200.0));
        $this->assertTrue((new ValidationContext(600.0, 200.0, unobservableWindows: [
            $silence, [...$silence, 'start' => 199.0, 'end' => 550.0],
        ]))->recordingHoldsNoSoundAfter(200.0));
        $this->assertFalse((new ValidationContext(600.0, 200.0, cues: [
            ['start' => 199.0, 'end' => 201.0, 'text' => 'Still speaking'],
        ], unobservableWindows: [[...$silence, 'start' => 200.0]]))->recordingHoldsNoSoundAfter(200.0));
    }

    private function withConcatenation(?string $concatenation): ProcessingMetadata
    {
        return ProcessingMetadata::fromArray(['historic_import' => ['concatenation' => $concatenation]]);
    }
}
