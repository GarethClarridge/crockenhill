<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\PreacherSource;
use App\Enums\SermonService;
use App\Enums\SermonSourceType;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Enums\TitleGenerationStrategy;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\Processing\RequiredMediaOutputs;

final readonly class SermonCreationOptions
{
    /**
     * @param  array{
     *     title: string,
     *     series: string|null,
     *     reference: string|null,
     *     points: list<string>,
     *     summary: string|null,
     *     transcript: string
     * }|null  $aiAnalysis
     */
    public function __construct(
        // Required fields
        public string $audioFilePath,
        public string $originalFilename,
        public SermonSourceType $sourceType,

        // Optional fields with defaults
        public ?string $videoFilePath = null,
        public ?string $transcriptFilePath = null,
        public ?array $aiAnalysis = null,
        public ?string $livestreamProcessingId = null,
        public ?float $segmentStartTime = null,
        public ?float $segmentEndTime = null,
        public TalkType $contentType = TalkType::Sermon,

        // Title generation strategy
        public TitleGenerationStrategy $titleStrategy = TitleGenerationStrategy::AiWithFallback,

        // Override defaults
        public ?string $preacher = null,
        public ?int $preacherId = null,
        public ?PreacherSource $preacherSource = null,
        public ?float $preacherConfidence = null,
        public ?bool $needsPreacherReview = null,
        public ?SermonService $service = null,
        public ?string $date = null,
        public ?string $customTitle = null,

        // ID3 metadata fields (extracted from audio file tags)
        public ?string $id3Title = null,
        public ?string $id3Preacher = null,
        public ?string $id3Series = null,
        public ?string $id3Reference = null,
        public ?float $duration = null,

        // Bypass the upsert reject path (used by the historic-video import --force flag)
        public bool $forceOverwrite = false,

        // Curated historic manifest facts; outrank ID3 and AI where present (F44)
        public ?HistoricEditorialFacts $editorialFacts = null,

        // The service section publishing this talk; its identity outranks the date/service/type key
        public ?ServiceSection $publishingSection = null,

        // The series an operator accepted in talk review; outranks ID3 and AI, never the curated series already on a talk
        public ?string $reviewedSeries = null,

        // The MP3's own measured length, where it can differ from the video's (review finding 5)
        public ?float $audioDuration = null,
    ) {}

    public function withoutVideo(): self
    {
        return new self(...[...get_object_vars($this), 'videoFilePath' => null]);
    }

    /**
     * Curated facts describe the service's sermon, so they must not be applied
     * to a children's talk extracted from the same recording.
     */
    public function curatedFacts(): ?HistoricEditorialFacts
    {
        if ($this->contentType !== TalkType::Sermon) {
            return null;
        }

        return $this->editorialFacts;
    }

    /**
     * The sermon's playable length.
     *
     * A livestream sermon is cut from source-timestamped spans of the service
     * recording. Where FFprobe has observed the emitted media length, that
     * explicit duration wins; where it is absent or zero, the source span
     * supplies the fallback.
     *
     * That last fallback is the outer source *window*, which for a concat plan
     * spans the gap between the extracted spans and so overstates the emitted
     * media — P8-Q13b, eight sermons by up to 887 s. It is correct only for a
     * single-span cut. Callers whose run may be a concat must supply `duration`
     * from {@see MediaProcessingLog::sermonDurationForRecord()} rather than let
     * this fallback answer.
     */
    public function resolvedDuration(): ?float
    {
        if ($this->duration !== null && $this->duration > 0.0) {
            return $this->duration;
        }

        if ($this->segmentStartTime === null
            || $this->segmentEndTime === null
            || $this->segmentEndTime <= $this->segmentStartTime) {
            return null;
        }

        return round($this->segmentEndTime - $this->segmentStartTime, 3);
    }

    /**
     * Create options for audio upload processing
     *
     * @param  array{
     *     title: string,
     *     series: string|null,
     *     reference: string|null,
     *     points: list<string>,
     *     summary: string|null,
     *     transcript: string
     * }|null  $aiAnalysis
     */
    public static function fromAudioUpload(MediaProcessingLog $log, ?array $aiAnalysis): self
    {
        $id3 = $log->processing_metadata?->id3Metadata;

        return new self(
            audioFilePath: self::requireAudioFilePath($log->source_file_path, $log->processing_id),
            originalFilename: $log->original_filename,
            sourceType: SermonSourceType::AudioUpload,
            transcriptFilePath: $log->transcript_file_path,
            aiAnalysis: $aiAnalysis,
            titleStrategy: TitleGenerationStrategy::AiWithFallback,
            service: $log->extracted_service,
            date: $log->extracted_date?->toDateString(),
            id3Title: $id3?->title,
            id3Preacher: $id3?->preacher,
            id3Series: $id3?->series,
            id3Reference: $id3?->reference,
            duration: $log->duration,
            editorialFacts: $log->processing_metadata?->editorialFacts,
        );
    }

    /**
     * Create options for video upload processing
     *
     * @param  array{
     *     title: string,
     *     series: string|null,
     *     reference: string|null,
     *     points: list<string>,
     *     summary: string|null,
     *     transcript: string
     * }|null  $aiAnalysis
     */
    public static function fromVideoUpload(MediaProcessingLog $log, ?array $aiAnalysis): self
    {
        $id3 = $log->processing_metadata?->id3Metadata;

        return new self(
            audioFilePath: self::requireAudioFilePath($log->audio_file_path, $log->processing_id),
            originalFilename: $log->original_filename,
            sourceType: SermonSourceType::VideoUpload,
            videoFilePath: $log->video_file_path,
            transcriptFilePath: $log->transcript_file_path,
            aiAnalysis: $aiAnalysis,
            titleStrategy: TitleGenerationStrategy::AiWithFallback,
            service: $log->extracted_service,
            date: $log->extracted_date?->toDateString(),
            id3Title: $id3?->title,
            id3Preacher: $id3?->preacher,
            id3Series: $id3?->series,
            id3Reference: $id3?->reference,
            duration: $log->duration,
            editorialFacts: $log->processing_metadata?->editorialFacts,
        );
    }

    /**
     * What a talk cut by the service pipeline came from: a service with picture,
     * or one recorded as sound only.
     */
    public static function serviceSourceType(MediaProcessingLog $log): SermonSourceType
    {
        return app(RequiredMediaOutputs::class)->requiresMainVideo($log)
            ? SermonSourceType::Livestream
            : SermonSourceType::AudioService;
    }

    /**
     * Create options for livestream processing
     *
     * @param  array{
     *     original_filename?: string,
     *     video_file_path?: string|null,
     *     livestream_processing_id?: string,
     *     segment_start_time?: float|null,
     *     segment_end_time?: float|null,
     * }  $metadata
     */
    public static function fromLivestream(MediaProcessingLog $log, array $metadata): self
    {
        $facts = $log->processing_metadata?->editorialFacts;

        return new self(
            audioFilePath: self::requireAudioFilePath($log->audio_file_path, $log->processing_id),
            originalFilename: $metadata['original_filename'] ?? $log->original_filename,
            sourceType: self::serviceSourceType($log),
            videoFilePath: $metadata['video_file_path'] ?? null,
            livestreamProcessingId: $metadata['livestream_processing_id'] ?? $log->processing_id,
            segmentStartTime: $metadata['segment_start_time'] ?? null,
            segmentEndTime: $metadata['segment_end_time'] ?? null,
            titleStrategy: TitleGenerationStrategy::FilenameOnly,
            preacher: $facts?->speaker,
            preacherSource: $facts?->speaker === null ? null : PreacherSource::Manual,
            needsPreacherReview: $facts?->speaker === null ? null : false,
            service: $log->extracted_service,
            date: $log->extracted_date?->toDateString(),
            duration: $log->sermonDurationForRecord(),
            editorialFacts: $facts,
            audioDuration: $log->sermonAudioDurationForRecord(),
        );
    }

    public static function fromServiceSection(
        ServiceSection $section,
        MediaProcessingLog $log,
        string $date,
        SermonService $service
    ): self {
        $speaker = $section->publicationTalkSpeaker();
        $contentType = $section->section_type === ServiceSectionType::ShortTalk
            ? ($section->publicationTalkType() ?? throw new \RuntimeException('Short talk type must be reviewed before publication'))
            : TalkType::Sermon;

        $facts = $contentType === TalkType::Sermon
            ? $log->processing_metadata?->editorialFacts
            : null;

        $curatedSpeaker = $speaker === null ? $facts?->speaker : null;

        return new self(
            audioFilePath: self::requireAudioFilePath($section->extracted_audio_path, $log->processing_id),
            originalFilename: $section->title ?: $log->original_filename,
            sourceType: self::serviceSourceType($log),
            videoFilePath: $section->extracted_video_path,
            livestreamProcessingId: $log->processing_id,
            segmentStartTime: $section->start_time,
            segmentEndTime: $section->end_time,
            contentType: $contentType,
            titleStrategy: TitleGenerationStrategy::FilenameOnly,
            preacher: $speaker['preacher_name'] ?? $curatedSpeaker,
            preacherId: $speaker['preacher_id'] ?? null,
            preacherSource: isset($speaker['source'])
                ? PreacherSource::tryFrom((string) $speaker['source'])
                : ($curatedSpeaker === null ? null : PreacherSource::Manual),
            preacherConfidence: $speaker['confidence'] ?? null,
            needsPreacherReview: false,
            service: $service,
            date: $date,
            customTitle: $section->title,
            duration: (float) $section->duration,
            editorialFacts: $facts,
            publishingSection: $section,
            reviewedSeries: $contentType === TalkType::Sermon ? null : $section->publicationTalkSeries(),
        );
    }

    private static function requireAudioFilePath(?string $audioFilePath, string $processingId): string
    {
        if (! is_string($audioFilePath) || $audioFilePath === '') {
            throw new \InvalidArgumentException("Missing audio file path for processing log {$processingId}");
        }

        return $audioFilePath;
    }
}
