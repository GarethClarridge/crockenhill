<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Data\SpeakerEmbeddingResult;
use App\Enums\PreacherSource;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\SpeakerEmbedding;
use App\Services\Preacher\EcapaSpeakerIdentificationService;

/**
 * Stages what the speaker-naming rule reads: a library of confirmed recordings, and the voice the
 * encoder hears in a new recording's audio.
 */
trait SeedsSpeakerVoices
{
    /**
     * Confirmed recordings of one speaker, all in this voice. Ten or more make the speaker common,
     * so the voice alone may name them.
     *
     * @param  list<float>  $vector
     */
    private function commonSpeaker(Preacher $preacher, array $vector = [1.0, 0.0], int $recordings = 10): void
    {
        foreach (range(1, $recordings) as $week) {
            $sermon = Sermon::factory()->create([
                'date' => sprintf('2015-03-%02d', $week),
                'service' => 'morning',
                'preacher_id' => $preacher->id,
                'preacher' => $preacher->name,
                'preacher_source' => PreacherSource::Id3->value,
            ]);
            SpeakerEmbedding::factory()->create(['sermon_id' => $sermon->id, 'embedding' => $vector]);
        }
    }

    /**
     * The encoder hears this voice in whatever audio it is given.
     *
     * @param  list<float>  $vector
     */
    private function sectionVoice(array $vector): void
    {
        $encoder = $this->createStub(EcapaSpeakerIdentificationService::class);
        $encoder->method('extractEmbedding')->willReturn(SpeakerEmbeddingResult::success($vector, 120.0, 5, 1.0));
        $this->instance(EcapaSpeakerIdentificationService::class, $encoder);
    }
}
