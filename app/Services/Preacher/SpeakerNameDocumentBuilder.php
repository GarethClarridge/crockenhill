<?php

declare(strict_types=1);

namespace App\Services\Preacher;

use App\Contracts\SpeakerNameExtractor;
use App\Data\ChurchServiceTranscript;
use App\Data\SpeakerNameDocument;
use App\Enums\ServiceSectionType;
use App\Models\InboundEmail;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\SpeakerNameExtraction;
use App\Services\Preacher\OpenAiSpeakerNameExtractor as Extractor;
use App\Support\ServiceArtifactDisk;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Chooses what the speaker-name extractor reads (W12 step 3, P9).
 *
 * From a run, the passages where a service names its speakers: the welcome, notices, prayers
 * and other spoken items whole; the opening and close of each sermon and talk; and the four
 * minutes before each talk, whatever sections or gaps they cross ("Peter's going to come and
 * preach" often ends a song's section or falls between two). Sermon bodies, and songs and
 * readings away from a talk, are left out: they name Peter, Mark, Andrew and John constantly,
 * and none of those is the preacher. From an email, its subject and body.
 */
class SpeakerNameDocumentBuilder
{
    /** @var list<ServiceSectionType> */
    private const array WHOLE_TYPES = [
        ServiceSectionType::Welcome,
        ServiceSectionType::Notices,
        ServiceSectionType::Prayer,
        ServiceSectionType::Other,
    ];

    private const float TALK_OPENING_SECONDS = 150.0;

    private const float TALK_CLOSING_SECONDS = 30.0;

    /**
     * Read as a time window, not as the end of the previous section: on 2023-11-26
     * "Andrew's going to come up" fell in an 8-second gap between two sections and was missed.
     */
    private const float LEAD_IN_SECONDS = 240.0;

    private const int MAX_PASSAGE_CHARACTERS = 4000;

    private const int MAX_EMAIL_CHARACTERS = 8000;

    public function forRun(MediaProcessingLog $run): SpeakerNameDocument
    {
        $service = $run->churchService;
        $date = $service?->date?->toDateString() ?? $run->extracted_date?->toDateString();
        $serviceName = $service?->service->value ?? $run->extracted_service?->value;
        [$transcript, $transcriptProvenance] = $this->transcript($run);

        /** @var Collection<int, ServiceSection> $sections */
        $sections = $run->serviceSections()->notSuperseded()
            ->orderBy('start_time')->orderBy('section_order')->orderBy('id')->get();

        $passages = $transcript === null ? [] : $this->runPassages($sections->values(), $transcript);

        return new SpeakerNameDocument(
            sourceType: SpeakerNameExtraction::SOURCE_TRANSCRIPT,
            sourceId: $run->id,
            date: $date,
            service: $serviceName,
            passages: $passages,
            versions: $this->versions(SpeakerNameExtraction::SOURCE_TRANSCRIPT),
            provenance: ['run_id' => $run->id, 'processing_id' => $run->processing_id,
                'section_count' => $sections->count(), 'transcript' => $transcriptProvenance],
        );
    }

    /** A subject naming a service that is held on a weekday, whose own date is right. */
    private const string WEEKDAY_SERVICE_SUBJECT = '/good friday|maundy|christmas|boxing day|easter|carol|new year/i';

    public function forEmail(InboundEmail $email): SpeakerNameDocument
    {
        $metadata = $email->processing_metadata ?? [];
        $parsing = is_array($metadata['parsing'] ?? null) ? $metadata['parsing'] : [];
        $archive = is_array($metadata['archive'] ?? null) ? $metadata['archive'] : [];
        $date = $this->emailServiceDate(
            $this->dateString($parsing['resolved_date'] ?? null) ?? $this->dateString($archive['ground_truth_date'] ?? null),
            $email,
        );
        $servicesPresent = array_values(array_filter((array) ($archive['services_present'] ?? []), 'is_string'));
        $resolvedService = is_string($parsing['resolved_service'] ?? null) ? $parsing['resolved_service'] : null;
        $service = count($servicesPresent) > 1 ? null : ($servicesPresent[0] ?? $resolvedService);

        $body = trim((string) $email->body_plain);
        $text = trim('Subject: '.trim((string) $email->subject)."\n\n".mb_substr($body, 0, self::MAX_EMAIL_CHARACTERS));

        return new SpeakerNameDocument(
            sourceType: SpeakerNameExtraction::SOURCE_EMAIL,
            sourceId: $email->id,
            date: $date,
            service: $service,
            passages: $body === '' ? [] : [['label' => 'order of service email', 'text' => $text, 'start' => null]],
            versions: $this->versions(SpeakerNameExtraction::SOURCE_EMAIL),
            provenance: ['inbound_email_id' => $email->id, 'services_present' => $servicesPresent,
                'supersedes' => $archive['curation']['supersedes'] ?? null, 'truncated' => mb_strlen($body) > self::MAX_EMAIL_CHARACTERS],
        );
    }

    /**
     * The date the email's service is on, which "next Sunday" in its notices is counted from.
     *
     * When the parser finds no date in an email it falls back to the day the email was received.
     * A Friday email for Sunday's service then gets a Friday date, and "Next Sunday: X preaching"
     * is bound to the coming Sunday instead of the one after. A date that differs from the day of
     * receipt was named by the email itself (Christmas Day, Good Friday) and is kept, as is any
     * service the subject says is a special weekday one.
     */
    private function emailServiceDate(?string $date, InboundEmail $email): ?string
    {
        if ($date === null) {
            return $date;
        }

        $day = Carbon::parse($date)->startOfDay();

        if ($day->isSunday() || $day->toDateString() !== $email->received_at->toDateString()) {
            return $date;
        }

        if (preg_match(self::WEEKDAY_SERVICE_SUBJECT, (string) $email->subject) === 1) {
            return $date;
        }

        return $day->next(Carbon::SUNDAY)->toDateString();
    }

    /**
     * @return array<string, mixed>
     */
    public function versions(string $sourceType): array
    {
        return [
            'extractor' => SpeakerNameExtractor::VERSION,
            'prompt' => Extractor::PROMPT_VERSION,
            'schema' => Extractor::SCHEMA_VERSION,
            'model' => config('media-processing.speaker_names.model'),
            'reasoning_effort' => config('media-processing.speaker_names.reasoning_effort'),
            'document' => $sourceType === SpeakerNameExtraction::SOURCE_TRANSCRIPT ? 2 : 1,
        ];
    }

    /**
     * @param  Collection<int, ServiceSection>  $sections
     * @return list<array{label: string, text: string, start: float|null}>
     */
    private function runPassages(Collection $sections, ChurchServiceTranscript $transcript): array
    {
        $passages = [];

        foreach ($sections as $section) {
            $type = $section->section_type;

            if (in_array($type, self::WHOLE_TYPES, true)) {
                $this->add($passages, $transcript, $section, 'whole', $section->start_time, $section->end_time);

                continue;
            }

            if ($this->isTalk($type)) {
                $this->add($passages, $transcript, $section, 'speech before', max(0.0, $section->start_time - self::LEAD_IN_SECONDS), $section->start_time);
                $this->add($passages, $transcript, $section, 'opening', $section->start_time, min($section->end_time, $section->start_time + self::TALK_OPENING_SECONDS));
                $closingStart = max($section->start_time + self::TALK_OPENING_SECONDS, $section->end_time - self::TALK_CLOSING_SECONDS);
                if ($closingStart < $section->end_time) {
                    $this->add($passages, $transcript, $section, 'closing', $closingStart, $section->end_time);
                }
            }
        }

        return $passages;
    }

    /**
     * @param  list<array{label: string, text: string, start: float|null}>  $passages
     */
    private function add(array &$passages, ChurchServiceTranscript $transcript, ServiceSection $section, string $part, float $start, float $end): void
    {
        if (! is_finite($start) || ! is_finite($end) || $end <= $start) {
            return;
        }

        $text = trim(preg_replace('/\s+/u', ' ', $transcript->sliceText($start, $end)) ?? '');
        if ($text === '') {
            return;
        }

        $passages[] = [
            'label' => sprintf('%s "%s", %s, %s–%s', $section->section_type->value, (string) $section->title, $part, $this->clock($start), $this->clock($end)),
            'text' => mb_substr($text, 0, self::MAX_PASSAGE_CHARACTERS),
            'start' => round($start, 3),
        ];
    }

    private function isTalk(ServiceSectionType $type): bool
    {
        return $type === ServiceSectionType::Sermon || $type === ServiceSectionType::ShortTalk;
    }

    private function clock(float $seconds): string
    {
        $whole = (int) floor($seconds);

        return sprintf('%d:%02d', intdiv($whole, 60), $whole % 60);
    }

    private function dateString(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }

    /**
     * @return array{ChurchServiceTranscript|null, array<string, mixed>}
     */
    private function transcript(MediaProcessingLog $run): array
    {
        $path = $run->serviceTranscriptPath();
        $provenance = ['path' => $path, 'status' => 'not_recorded', 'content_hash' => null];
        if ($path === null) {
            return [null, $provenance];
        }

        try {
            $disk = Storage::disk(ServiceArtifactDisk::for($path));
            if (! $disk->exists($path)) {
                return [null, array_replace($provenance, ['status' => 'missing'])];
            }
            $content = (string) $disk->get($path);
            $transcript = ChurchServiceTranscript::fromArray(json_decode($content, true, 512, JSON_THROW_ON_ERROR));

            return [$transcript, array_replace($provenance, [
                'status' => $transcript->isEmpty() ? 'empty' : 'available',
                'content_hash' => hash('sha256', $content),
            ])];
        } catch (\Throwable) {
            return [null, array_replace($provenance, ['status' => 'unavailable'])];
        }
    }
}
