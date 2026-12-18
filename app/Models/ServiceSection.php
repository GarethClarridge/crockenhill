<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\MarkPlayedRecordingSongs;
use App\Data\ServiceSectionMetadata;
use App\Data\ServiceSectionMetadataCast;
use App\Data\TalkSpeakerMetadata;
use App\Enums\MediaOutputKind;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionStatus;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\TalkReadingPairing;
use App\Support\BirthdaySong;
use App\Support\MediaAssetPath;
use App\Support\MediaProcessingVersion;
use App\Support\PlayedRecordingPartners;
use Database\Factories\ServiceSectionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * @property int $id
 * @property int $media_processing_log_id
 * @property int|null $church_service_item_id
 * @property ServiceSectionType $section_type
 * @property int $section_order
 * @property string|null $title
 * @property string|null $summary
 * @property float $start_time
 * @property float $end_time
 * @property float $duration
 * @property float|null $confidence
 * @property ServiceSectionStatus $status
 * @property bool $needs_manual_review
 * @property array<int, int> $source_segment_ids
 * @property ServiceSectionMetadata|null $metadata
 * @property ServiceSectionSongMatchType|null $song_match_type
 * @property int|null $matched_item_id
 * @property int|null $expected_item_id
 * @property ServiceSectionPublicationStatus $publication_status
 * @property int|null $published_sermon_id
 * @property string|null $extracted_video_path
 * @property string|null $extracted_audio_path
 * @property MediaOutputKind|null $output_media_kind
 * @property string|null $asset_disk
 * @property Carbon|null $published_at
 * @property Carbon|null $extracted_at
 * @property Carbon|null $unpublished_expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ChurchServiceItem|null $churchServiceItem
 * @property-read Sermon|null $publishedSermon
 * @property-read Collection<int, SongVideo> $songVideos
 * @property-read MediaProcessingLog $processingLog
 *
 * @method static \Database\Factories\ServiceSectionFactory factory(...$parameters)
 * @method static Builder<ServiceSection> newModelQuery()
 * @method static Builder<ServiceSection> newQuery()
 * @method static Builder<ServiceSection> query()
 *
 * @mixin \Eloquent
 */
class ServiceSection extends Model
{
    /** @use HasFactory<ServiceSectionFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'media_processing_log_id',
        'church_service_item_id',
        'section_type',
        'section_order',
        'title',
        'summary',
        'start_time',
        'end_time',
        'duration',
        'confidence',
        'status',
        'needs_manual_review',
        'source_segment_ids',
        'metadata',
        'song_match_type',
        'matched_item_id',
        'expected_item_id',
        'publication_status',
        'published_sermon_id',
        'published_at',
        'extracted_video_path',
        'extracted_audio_path',
        'output_media_kind',
        'asset_disk',
        'extracted_at',
        'unpublished_expires_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'media_processing_log_id' => 'integer',
            'church_service_item_id' => 'integer',
            'section_type' => ServiceSectionType::class,
            'output_media_kind' => MediaOutputKind::class,
            'section_order' => 'integer',
            'start_time' => 'float',
            'end_time' => 'float',
            'duration' => 'float',
            'confidence' => 'float',
            'status' => ServiceSectionStatus::class,
            'needs_manual_review' => 'boolean',
            'source_segment_ids' => 'array',
            'metadata' => ServiceSectionMetadataCast::class,
            'song_match_type' => ServiceSectionSongMatchType::class,
            'matched_item_id' => 'integer',
            'expected_item_id' => 'integer',
            'publication_status' => ServiceSectionPublicationStatus::class,
            'published_sermon_id' => 'integer',
            'published_at' => 'datetime',
            'extracted_at' => 'datetime',
            'unpublished_expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<MediaProcessingLog, $this>
     */
    public function processingLog(): BelongsTo
    {
        return $this->belongsTo(MediaProcessingLog::class, 'media_processing_log_id');
    }

    /**
     * @return BelongsTo<ChurchServiceItem, $this>
     */
    public function churchServiceItem(): BelongsTo
    {
        return $this->belongsTo(ChurchServiceItem::class, 'church_service_item_id')
            ->withTrashed();
    }

    /**
     * @return BelongsTo<Sermon, $this>
     */
    public function publishedSermon(): BelongsTo
    {
        return $this->belongsTo(Sermon::class, 'published_sermon_id');
    }

    /**
     * @return HasMany<SongVideo, $this>
     */
    public function songVideos(): HasMany
    {
        return $this->hasMany(SongVideo::class, 'service_section_id');
    }

    /**
     * Exclude sections belonging to a superseded processing run (a duplicate or
     * earlier processing of the same service). They are kept for audit but never
     * count toward review — the winning run owns the service's structure. Mirrors
     * the exclusion in ServiceReviewDashboardQuery's review-candidate predicate so
     * the read and reconcile sides share one definition.
     *
     * @param  Builder<ServiceSection>  $query
     * @return Builder<ServiceSection>
     */
    public function scopeNotSuperseded(Builder $query): Builder
    {
        return $query->whereDoesntHave('processingLog', function (Builder $log): void {
            $log->whereNotNull('superseded_at');
        });
    }

    /**
     * Exclude sections of a run excluded from the archive (register X2, X3: rehearsals,
     * funerals, a recording with no sermon). Release refuses their rows, so no review
     * answer about them can publish anything.
     *
     * @param  Builder<ServiceSection>  $query
     * @return Builder<ServiceSection>
     */
    public function scopeNotExcluded(Builder $query): Builder
    {
        return $query->whereDoesntHave('processingLog', fn (Builder $log): Builder => $log->excluded());
    }

    /**
     * Scope to the sections belonging to a service. A section belongs through its
     * processing log or its projected item; either path counts.
     *
     * @param  Builder<ServiceSection>  $query
     * @return Builder<ServiceSection>
     */
    public function scopeForService(Builder $query, ChurchService|int $service): Builder
    {
        $serviceId = $service instanceof ChurchService ? $service->id : $service;

        return $query->where(function (Builder $query) use ($serviceId): void {
            $query->whereHas('processingLog', fn (Builder $log): Builder => $log->where('church_service_id', $serviceId))
                ->orWhereHas('churchServiceItem', fn (Builder $item): Builder => $item->where('church_service_id', $serviceId));
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function classificationSignaturePayload(): array
    {
        $payload = [
            'church_service_item_id' => $this->church_service_item_id,
            'section_type' => $this->section_type->value,
            'title' => $this->title,
            'start_time' => (float) $this->start_time,
            'end_time' => (float) $this->end_time,
        ];

        if ($this->section_type === ServiceSectionType::ShortTalk) {
            $payload['publication_speaker'] = $this->publicationSpeakerSignaturePayload();

            // Present only once confirmed, so an unreviewed talk's signature (and the
            // candidate media stamped with it) is unchanged by the key's existence.
            if ($this->publicationTalkType() instanceof TalkType) {
                $payload['talk_type'] = $this->publicationTalkType()->value;
            }

            // Present only once the operator accepted a series, so every other talk's approval stands.
            if (($series = $this->publicationTalkSeries()) !== null) {
                $payload['talk_series'] = $series;
            }

            // Present only for a talk cut with its reading, so every other talk's signature stands.
            if (($reading = $this->pairedReadingPayload()) !== null) {
                $payload['with_reading'] = $reading;
            }
        }

        return $payload;
    }

    /**
     * What an approval is of: the classification plus, for a short talk, the
     * confirmed speaker and type. Changing any of it invalidates the approval.
     */
    public function classificationSignature(): string
    {
        return hash('sha256', (string) json_encode($this->classificationSignaturePayload()));
    }

    /**
     * What a candidate cut depends on: which handler cuts it and where. Titles,
     * item bindings and publication facts (speaker, talk type) do not change the
     * bytes, so confirming them never makes a candidate look due for re-cutting.
     *
     * A talk cut with its reading ({@see TalkReadingPairing}) depends on the reading's bounds too,
     * and any cut on the operator's "start here" and "end here" ({@see OutputEdgeAnswers}): the
     * planner applies them after every rule, so a clip cut before one was set is stale without
     * its section moving (10-24: nineteen songs' recorded starts reached their clips only through
     * a whole re-extraction).
     *
     * @return array{section_type: string, start_time: float, end_time: float, media_processing: array<string, mixed>, with_reading?: array{section_id: int, start_time: float, end_time: float}, output_edges?: array{start?: float, end?: float}}
     */
    public function mediaSignaturePayload(): array
    {
        $payload = [
            'section_type' => $this->section_type->value,
            'start_time' => (float) $this->start_time,
            'end_time' => (float) $this->end_time,
            'media_processing' => MediaProcessingVersion::signature(),
        ];

        if (($reading = $this->pairedReadingPayload()) !== null) {
            $payload['with_reading'] = $reading;
        }

        $edges = array_map(static fn (array $record): float => $record['time'], OutputEdgeAnswers::recordsOf($this));

        if ($edges !== []) {
            $payload['output_edges'] = $edges;
        }

        return $payload;
    }

    /** @return array{section_id: int, start_time: float, end_time: float}|null */
    private function pairedReadingPayload(): ?array
    {
        if ($this->section_type !== ServiceSectionType::ShortTalk || ! isset($this->metadata?->raw[TalkReadingPairing::METADATA_KEY])) {
            return null;
        }

        $reading = app(TalkReadingPairing::class)->includedReading($this);

        return $reading === null ? null : ['section_id' => $reading->id, 'start_time' => (float) $reading->start_time, 'end_time' => (float) $reading->end_time];
    }

    public function mediaSignature(): string
    {
        return hash('sha256', (string) json_encode($this->mediaSignaturePayload()));
    }

    /**
     * What this section is cut as. Rows cut before the kind was recorded are video.
     */
    public function outputMediaKind(): MediaOutputKind
    {
        return $this->output_media_kind ?? MediaOutputKind::Video;
    }

    /**
     * The one file a song clip is published from: its video, or for a service
     * recorded as sound only, its MP3.
     */
    public function songClipPath(): ?string
    {
        return $this->outputMediaKind() === MediaOutputKind::Audio
            ? $this->extracted_audio_path
            : $this->extracted_video_path;
    }

    /**
     * The disk holding this section's extracted candidate media.
     *
     * A promoted historic candidate records its own disk, because the globally
     * configured media disk is rebound during a historic batch and moves on
     * afterwards -- so resolving through configuration would look for quarantined
     * bytes wherever the *current* run happens to point. Rows with no recorded
     * disk keep resolving through configuration exactly as before.
     */
    public function extractedAssetDisk(): string
    {
        return filled($this->asset_disk) ? (string) $this->asset_disk : MediaAssetPath::disk();
    }

    public function hasConfirmedSongMatch(): bool
    {
        return $this->song_match_type === ServiceSectionSongMatchType::Confirmed;
    }

    public function hasInferredSongMatch(): bool
    {
        return $this->song_match_type === ServiceSectionSongMatchType::Inferred;
    }

    public function hasUnmatchedSongMatch(): bool
    {
        return $this->song_match_type === ServiceSectionSongMatchType::Unmatched;
    }

    /** A birthday song: a place in the order of service, no output and no question (S13). */
    public function isBirthdaySong(): bool
    {
        return $this->section_type === ServiceSectionType::Song
            && ($this->metadata?->toArray()[BirthdaySong::METADATA_KEY] ?? false) === true;
    }

    /**
     * A song section that plays a recording another song section also plays (register S18): it keeps
     * its place and title in the order of service but makes no clip. Written by
     * {@see MarkPlayedRecordingSongs}.
     */
    public function isPlayedRecording(): bool
    {
        return $this->section_type === ServiceSectionType::Song
            && ($this->playedRecordingPartnerKeys() !== [] || $this->legacyPlayedRecordingPartnerIds() !== []);
    }

    /**
     * The song sections found playing the same recording as this one.
     *
     * @return list<int>
     */
    public function playedRecordingPartners(): array
    {
        $ids = [
            ...$this->legacyPlayedRecordingPartnerIds(),
            ...array_map(static fn (ServiceSection $section): int => $section->id, array_values(PlayedRecordingPartners::resolve($this->playedRecordingPartnerKeys()))),
        ];
        sort($ids);

        return array_values(array_unique($ids));
    }

    /** @return list<string> */
    public function playedRecordingPartnerKeys(): array
    {
        $partners = $this->metadata?->toArray()[MarkPlayedRecordingSongs::METADATA_KEY]['partner_keys'] ?? [];

        return is_array($partners) ? array_values(array_filter($partners, 'is_string')) : [];
    }

    /** @return list<int> */
    public function legacyPlayedRecordingPartnerIds(): array
    {
        $partners = $this->metadata?->toArray()[MarkPlayedRecordingSongs::METADATA_KEY]['partners'] ?? [];

        return is_array($partners) ? array_values(array_map('intval', $partners)) : [];
    }

    /**
     * The catalogue song this section is bound to: its order-of-service item's song, else the
     * song the transcript matcher recorded.
     */
    public function resolvedSongId(): ?int
    {
        $songId = $this->churchServiceItem?->song_id;

        if (is_int($songId)) {
            return $songId;
        }

        $matched = $this->metadata?->toArray()['transcript_song_match']['song_id'] ?? null;

        return is_int($matched) ? $matched : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function talkSpeakerMetadata(): array
    {
        $speaker = $this->metadata?->talkSpeaker;

        return $speaker instanceof TalkSpeakerMetadata ? $speaker->toArray() : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function predictedTalkSpeaker(): ?array
    {
        return $this->metadata?->talkSpeaker?->predicted;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function reviewedTalkSpeaker(): ?array
    {
        return $this->metadata?->talkSpeaker?->reviewed;
    }

    /**
     * @return array{preacher_id:int|null,preacher_name:string,source:string,confidence:float|null}|null
     */
    public function publicationTalkSpeaker(): ?array
    {
        return $this->metadata?->talkSpeaker?->publicationSpeaker();
    }

    /**
     * The talk type an operator confirmed; never the detector's proposal.
     */
    public function publicationTalkType(): ?TalkType
    {
        return $this->metadata?->talkType?->publicationTalkType();
    }

    /**
     * The series an operator accepted with the confirmed type; never the proposed series.
     */
    public function publicationTalkSeries(): ?string
    {
        return $this->metadata?->talkType?->publicationSeries();
    }

    public function hasResolvedTalkType(): bool
    {
        return $this->section_type !== ServiceSectionType::ShortTalk
            || $this->publicationTalkType() !== null;
    }

    /**
     * A short talk answered "not a talk": withheld, and no longer a talk-type question.
     */
    public function isWithheldTalk(): bool
    {
        return $this->section_type === ServiceSectionType::ShortTalk
            && ($this->metadata?->talkType?->isWithheld() ?? false);
    }

    public function hasResolvedTalkSpeaker(): bool
    {
        return $this->section_type !== ServiceSectionType::ShortTalk
            || $this->publicationTalkSpeaker() !== null;
    }

    /**
     * @return array<string, list<string|mixed>>
     */
    public static function validationRules(): array
    {
        return [
            'media_processing_log_id' => ['required', 'integer', 'min:1', 'exists:media_processing_logs,id'],
            'church_service_item_id' => ['nullable', 'integer', 'min:1', 'exists:church_service_items,id'],
            'section_type' => ['required', Rule::enum(ServiceSectionType::class)],
            'section_order' => ['required', 'integer', 'min:0', 'max:4294967295'],
            'title' => ['nullable', 'string', 'max:255'],
            'summary' => ['nullable', 'string'],
            'start_time' => ['required', 'numeric', 'min:0', 'max:9999999.999'],
            'end_time' => ['required', 'numeric', 'min:0', 'max:9999999.999', 'gt:start_time'],
            'duration' => ['required', 'numeric', 'min:0', 'max:9999999.999'],
            'status' => ['required', Rule::enum(ServiceSectionStatus::class)],
            'needs_manual_review' => ['boolean'],
            'source_segment_ids' => ['required', 'array'],
            'confidence' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'song_match_type' => ['nullable', Rule::enum(ServiceSectionSongMatchType::class)],
            'matched_item_id' => ['nullable', 'integer', 'min:1', 'exists:church_service_items,id'],
            'expected_item_id' => ['nullable', 'integer', 'min:1', 'exists:church_service_items,id'],
            'publication_status' => ['required', Rule::enum(ServiceSectionPublicationStatus::class)],
            'published_sermon_id' => ['nullable', 'integer', 'min:1', 'max:4294967295', 'exists:sermons,id'],
            'extracted_video_path' => ['nullable', 'string', 'max:255'],
            'extracted_audio_path' => ['nullable', 'string', 'max:255'],
            'asset_disk' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array{preacher_id:int|null,preacher_name:string,source:string}|null
     */
    private function publicationSpeakerSignaturePayload(): ?array
    {
        $speaker = $this->publicationTalkSpeaker();
        if ($speaker === null) {
            return null;
        }

        return [
            'preacher_id' => $speaker['preacher_id'],
            'preacher_name' => $speaker['preacher_name'],
            'source' => $speaker['source'],
        ];
    }
}
