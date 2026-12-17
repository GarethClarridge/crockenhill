<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\MediaOutputKind;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionStatus;
use App\Enums\ServiceSectionType;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServiceSection>
 */
class ServiceSectionFactory extends Factory
{
    protected $model = ServiceSection::class;

    public function configure(): static
    {
        $pendingSectionOrders = [];

        return $this->afterMaking(function (ServiceSection $section) use (&$pendingSectionOrders): void {
            $processingLogId = $section->media_processing_log_id;

            if (is_int($processingLogId)) {
                $requestedOrder = is_int($section->section_order) && $section->section_order > 0
                    ? $section->section_order
                    : 1;
                $occupiedOrders = $pendingSectionOrders[$processingLogId] ?? [];

                if (
                    isset($occupiedOrders[$requestedOrder])
                    || ServiceSection::query()
                        ->where('media_processing_log_id', $processingLogId)
                        ->where('section_order', $requestedOrder)
                        ->exists()
                ) {
                    $maxPendingOrder = $occupiedOrders === [] ? 0 : max(array_keys($occupiedOrders));
                    $maxPersistedOrder = (int) ServiceSection::query()
                        ->where('media_processing_log_id', $processingLogId)
                        ->max('section_order');

                    $requestedOrder = max($maxPendingOrder, $maxPersistedOrder) + 1;
                    $section->section_order = $requestedOrder;
                }

                $pendingSectionOrders[$processingLogId][$requestedOrder] = true;
            }

            if (is_numeric($section->start_time) && is_numeric($section->end_time)) {
                $section->duration = max(0.0, (float) $section->end_time - (float) $section->start_time);
            }

            if (
                is_string($section->extracted_video_path)
                && $section->extracted_video_path !== ''
                && is_string($section->extracted_audio_path)
                && $section->extracted_audio_path !== ''
            ) {
                $section->extracted_at ??= now();
            }

            if ($section->published_sermon_id !== null || $section->published_at !== null) {
                $section->publication_status = ServiceSectionPublicationStatus::Published;
            }

            if (
                in_array($section->publication_status, [
                    ServiceSectionPublicationStatus::Approved,
                    ServiceSectionPublicationStatus::Published,
                ], true)
            ) {
                // A section cut as audio has its MP3 alone; the publication media check refuses a video.
                if ($section->outputMediaKind() !== MediaOutputKind::Audio) {
                    $section->extracted_video_path ??= 'sermons/sections/'.($section->id ?? 'pending').'/video.mp4';
                }
                $section->extracted_audio_path ??= 'sermons/audio/section-'.($section->id ?? 'pending').'.mp3';
                $section->extracted_at ??= now();
            }

            if ($section->publication_status === ServiceSectionPublicationStatus::Published) {
                $section->published_sermon_id ??= Sermon::factory()->create()->id;
                $section->published_at ??= now();
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $startTime = (float) $this->faker->numberBetween(0, 3000);
        // Capped below the six-minute ceiling a sung item is held to
        // {@see \App\Services\ChurchService\Structure\ServiceStructureValidator::FLAG_MACRO_SECTION}.
        // The old 30-900s range straddled it, so a default `song` section drew a
        // review flag about 40% of the time and any test asserting its exact
        // flags failed at that rate. A test that wants an implausible length
        // must now say so. The floor is a minute for the same reason: a shorter talk is
        // withheld as not a talk (T15), so a test wanting one must set its times.
        $duration = (float) $this->faker->numberBetween(60, 300);
        $endTime = $startTime + $duration;

        return [
            'media_processing_log_id' => MediaProcessingLog::factory()->livestream(),
            'church_service_item_id' => ChurchServiceItem::factory(),
            // Never a short talk by chance: an unconfirmed short talk always awaits its
            // talk type, so a random one would put an unrelated test's section in review.
            'section_type' => $this->faker->randomElement(array_values(array_filter(
                ServiceSectionType::cases(),
                static fn (ServiceSectionType $type): bool => $type !== ServiceSectionType::ShortTalk,
            ))),
            'section_order' => $this->faker->unique()->numberBetween(1, 100),
            'title' => $this->faker->optional()->sentence(3),
            'start_time' => $startTime,
            'end_time' => $endTime,
            'duration' => $duration,
            'confidence' => 0.9,
            'status' => ServiceSectionStatus::Identified,
            'needs_manual_review' => false,
            'source_segment_ids' => [$this->faker->numberBetween(1, 20)],
            'metadata' => [
                'confidence_level' => 'high',
                'classification_mode' => 'openlp_aligned',
            ],
            'song_match_type' => null,
            'matched_item_id' => null,
            'expected_item_id' => null,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
            'published_sermon_id' => null,
            'published_at' => null,
            'extracted_video_path' => null,
            'extracted_audio_path' => null,
            'extracted_at' => null,
            'unpublished_expires_at' => null,
        ];
    }
}
