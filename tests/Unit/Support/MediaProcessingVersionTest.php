<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\MediaProcessingVersion;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MediaProcessingVersionTest extends TestCase
{
    #[Test]
    public function disabling_aac_noise_substitution_keeps_the_entire_banked_evidence_signature(): void
    {
        $this->assertSame(17, config('media-processing.media_processing_version'));
        config([
            'media-processing.media_processing_version' => 17,
            'media-processing.video_extraction.encoder' => 'libx264',
            'media-processing.video_extraction.reencode_crf' => 23,
            'media-processing.video_extraction.reencode_preset' => 'faster',
            'media-processing.audio_enhancement' => ['enabled' => true],
            'media-processing.audio_treatment' => ['speech' => ['target_lufs' => -16]],
        ]);

        $this->assertSame([
            'version' => 17,
            'video' => ['codec' => 'libx264', 'audio_codec' => 'aac', 'sample_rate' => 48000, 'audio_bitrate' => 128000, 'crf' => 23, 'preset' => 'faster'],
            'enhancement' => ['enabled' => true],
            'audio_treatment' => ['speech' => ['target_lufs' => -16]],
        ], MediaProcessingVersion::signature());
    }

    /**
     * The per-part speech treatment changes the cut's audio, not the evidence the cut is planned from,
     * so like A5 it stays out of the signature and banked edge decodes stay valid; each part's choice and
     * thresholds are recorded on the run instead (audio-only plan §12.3).
     */
    #[Test]
    public function the_speech_treatment_choice_keeps_the_entire_banked_evidence_signature(): void
    {
        $before = MediaProcessingVersion::signature();

        config([
            'media-processing.speech_treatment.selection.hum_notch_db' => 99.0,
            'media-processing.speech_treatment.deep_filter.binary' => '/elsewhere/deep-filter',
            'media-processing.speech_treatment.levelling' => 'dynaudnorm=f=999',
        ]);

        $this->assertSame($before, MediaProcessingVersion::signature());
        $this->assertArrayNotHasKey('speech_selection', (array) config('media-processing.audio_treatment'));
        $this->assertArrayNotHasKey('deep_filter', (array) config('media-processing.audio_treatment'));
    }

    #[Test]
    public function libx264_cuts_keep_the_video_stamp_they_were_given_before_videotoolbox(): void
    {
        Config::set('media-processing.video_extraction.encoder', 'libx264');
        Config::set('media-processing.video_extraction.reencode_crf', 23);
        Config::set('media-processing.video_extraction.reencode_preset', 'veryfast');

        $this->assertSame(
            ['codec' => 'libx264', 'audio_codec' => 'aac', 'sample_rate' => 48000, 'audio_bitrate' => 128000, 'crf' => 23, 'preset' => 'veryfast'],
            MediaProcessingVersion::signature()['video'],
        );
    }

    #[Test]
    public function a_videotoolbox_cut_is_stamped_with_its_encoder_and_quality(): void
    {
        Config::set('media-processing.video_extraction.encoder', 'libx264');
        $libx264 = MediaProcessingVersion::signature();
        Config::set('media-processing.video_extraction.encoder', 'h264_videotoolbox');
        Config::set('media-processing.video_extraction.videotoolbox_quality', 60);

        $this->assertSame(
            ['codec' => 'h264_videotoolbox', 'audio_codec' => 'aac', 'sample_rate' => 48000, 'audio_bitrate' => 128000, 'quality' => 60, 'keyframe_interval' => 250],
            MediaProcessingVersion::signature()['video'],
        );
        $this->assertFalse(MediaProcessingVersion::matches($libx264));
    }
}
