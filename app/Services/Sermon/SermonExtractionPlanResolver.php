<?php

declare(strict_types=1);

namespace App\Services\Sermon;

use App\Actions\HoldSectionForContentReview;
use App\Data\ChurchServiceTranscript;
use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\DeadFeedExcision;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\PublicationPlanValidator;
use App\Services\ChurchService\ServiceSectionSyncService;
use App\Services\ChurchService\Structure\DeadFeedInsideSection;
use App\Services\ChurchService\Structure\SermonContinuationScreen;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Scripture\ScriptureReferenceResolver;
use App\Services\Scripture\SpokenPassage;
use App\Support\CanonicalJson;
use App\Support\SermonAutoExtractionPolicy;
use App\Support\ServiceArtifactDisk;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/** Composes named sections upstream; execution resolves their current bounds without fallback. */
class SermonExtractionPlanResolver
{
    /**
     * "Let's pray" (1240) or "Let's bow our heads again in prayer together" (1197). A corpus
     * scan of every "pray" cue inside a reading the sermon could take found only these two
     * leader handovers among the reading's own words ("when you pray…", 2026-10-05).
     */
    private const PRAYER_HANDOVER = "/\\blet(?:'s| us) (?:pray\\b|[^.?!]*\\bin prayer\\b)/i";

    /**
     * Less of the reading than this after a handover is the reading ending into its prayer.
     */
    private const READING_AFTER_HANDOVER_SECONDS = 30.0;

    /** The longest gap between parts, holding no other section, that plays straight through (amended D1). */
    private const SILENT_GAP_SECONDS = 15.0;

    /** How far past the recording's end a section may run and be cut to that end. */
    private const SOURCE_END_OVERRUN_SECONDS = 1.0;

    /** A first section starting within this of the recording's start is what the recording opens with. */
    private const RECORDING_OPENS_WITH_SECTION_SECONDS = 5.0;

    /** The longest item between two readings that leaves them one group: a comment on the next one. */
    private const BETWEEN_READINGS_SECONDS = 90.0;

    /** Between sections walked back from the sermon, the longest stretch no section accounts for. */
    private const UNACCOUNTED_GAP_SECONDS = 30.0;

    /** A December service reading at least this many passages before its sermon reads lessons (a carol service). */
    private const LESSONS_READINGS = 4;

    public function __construct(
        private readonly ScriptureReferenceResolver $scriptureReferences,
        private readonly SermonContinuationScreen $continuations,
        private readonly PublicationPlanValidator $validator,
        private readonly SpokenPassage $spokenPassages,
        private readonly SermonExposurePolicy $exposure,
        private readonly ReadingsReferredTo $readingsReferredTo,
    ) {}

    /** Bank an exact legacy answer before section mutation, without rewriting composition state. */
    public function bankLegacyReview(MediaProcessingLog $log): void
    {
        $log->refresh();
        $review = $log->processing_metadata?->raw['sermon_composition_review'] ?? null;
        if (! is_array($review) || array_key_exists('identity_version', $review)) {
            return;
        }
        $upgrade = $this->composed($log)['upgrade'];
        if ($upgrade !== null) {
            $log->writeProcessingMetadata(static fn (array $metadata): array => ($metadata['sermon_composition_review'] ?? null) === $review
                ? [...$metadata, 'sermon_composition_review' => $upgrade] : $metadata);
        }
    }

    /**
     * Which sections the sermon is made of, from the run as it stands. Writes nothing: a caller that
     * changes the sections or their evidence records the answer with {@see self::persistComposition()}.
     *
     * @param  ChurchServiceTranscript|null  $transcript  Which transcript to read; the run's own when null
     * @return array<string, mixed>
     */
    public function compose(MediaProcessingLog $log, ?ChurchServiceTranscript $transcript = null): array
    {
        return $this->composed($log, $transcript)['composition'];
    }

    /** Require continuous measurements. Only prolonged dropouts count towards the lost majority. */
    private function mostlyLost(OutputEdgeEvidence $evidence, float $from, float $to): bool
    {
        if ($to - $from < DeadFeedInsideSection::MINIMUM_SECONDS) {
            return false;
        }
        $previous = $from;
        $since = null;
        $lost = 0.0;
        foreach ($evidence->levels()?->between($from, $to) ?? [] as $sample) {
            if (EdgeTimings::OBSERVED_GAP + 0.001 < $sample['time'] - $previous) {
                return false;
            }
            if ($sample['rms'] <= DeadFeedInsideSection::DROPOUT_LEVEL_DB) {
                $since ??= $sample['time'];
            } elseif ($since !== null) {
                if ($previous - $since >= DeadFeedInsideSection::MINIMUM_SECONDS) {
                    $lost += $previous - $since;
                }
                $since = null;
            }
            $previous = $sample['time'];
        }
        if ($since !== null && $previous - $since >= DeadFeedInsideSection::MINIMUM_SECONDS) {
            $lost += $previous - $since;
        }

        return $to - $previous <= EdgeTimings::OBSERVED_GAP + 0.001 && $lost > ($to - $from) / 2;
    }

    /**
     * Recompute composition after detection or review, and record it on the run and its sermon section.
     *
     * @return array<string, mixed>
     */
    public function persistComposition(MediaProcessingLog $log): array
    {
        $review = $log->processing_metadata?->raw['sermon_composition_review'] ?? null;
        ['composition' => $composition, 'sermon' => $sermon, 'upgrade' => $upgrade] = $this->composed($log);
        $log->writeProcessingMetadata(static function (array $metadata) use ($composition, $upgrade, $review): array {
            $metadata['sermon_composition'] = $composition;
            if ($upgrade !== null && ($metadata['sermon_composition_review'] ?? null) === $review) {
                $metadata['sermon_composition_review'] = $upgrade;
            }

            return $metadata;
        });
        if ($sermon !== null) {
            $this->applyCompositionState($sermon, $composition);
            $sermon->save();
        }

        return $composition;
    }

    /**
     * The composition, the sermon section it is recorded on, and an operator's older review rewritten in
     * the current form when it still answers these sections. Keep a review decision only while
     * its section and evidence identity remains unchanged.
     *
     * @return array{composition: array<string, mixed>, sermon: ServiceSection|null, upgrade: array<string, mixed>|null}
     */
    private function composed(MediaProcessingLog $log, ?ChurchServiceTranscript $transcript = null): array
    {
        $sections = array_values($log->serviceSections()->orderBy('start_time')->orderBy('id')->get()->all());
        $identity = $this->inputIdentity($log, $sections, $transcript);
        $sermons = array_values(array_filter($sections, static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::Sermon));
        $risks = [];
        $introduction = ['section' => null, 'unsectioned' => null];
        $pendingEdgeEvidence = null;
        $selected = [];
        $sermon = count($sermons) === 1 ? $sermons[0] : null;
        if ($sermon === null) {
            $risks[] = ['kind' => 'sermon_membership_unresolved', 'detail' => 'Identify one sermon section before extraction.'];
        } else {
            $selected[] = $sermon;
            if (in_array(ServiceStructureValidator::FLAG_SERMON_CONTAINS_SUNG_SPAN, $sermon->metadata->reviewFlags ?? [], true)) {
                // The cut would carry singing no song section claims (885: run 949's closing hymn).
                $risks[] = ['kind' => 'sermon_contains_sung_span', 'detail' => 'The sermon section holds sustained singing that no song section claims, so the published sermon media would contain it.'];
            }
            foreach ($sections as $section) {
                if ($section->id !== $sermon->id && $this->continues($section, $sermon->id)) {
                    // An embedded continuation is already present; a partial overlap joins the sermon's span.
                    if ($section->start_time >= $sermon->start_time && $section->end_time <= $sermon->end_time) {
                        continue;
                    }
                    $selected[] = $section;
                }
            }
            usort($selected, static fn (ServiceSection $a, ServiceSection $b): int => $a->start_time <=> $b->start_time);
            $first = $selected[0];
            $last = $selected[count($selected) - 1];
            // Amended D1 (operator, 2026-10-11): the prayer directly before the sermon is part of
            // it, whatever comes before that prayer (936's song between reading and prayer).
            $preceding = array_values(array_filter($sections, static fn (ServiceSection $section): bool => $section->start_time < $first->start_time && ! in_array($section, $selected, true)));
            $sound = new OutputEdgeEvidence($log);
            $prayerBefore = $preceding === [] ? null : $preceding[count($preceding) - 1];
            if ($prayerBefore?->section_type === ServiceSectionType::Prayer && $prayerBefore->end_time <= $first->start_time + 0.001) {
                // A missing reading can leave the prayer before it looking adjacent to the sermon.
                $from = (float) $prayerBefore->end_time;
                $to = (float) $first->start_time;
                if (! $this->mostlyLost($sound, $from, $to) || ! array_any($sound->cues(), static fn (array $cue): bool => $cue['start'] >= $from && $cue['end'] <= $to && preg_match('/\b(?:bible reading|readings|read from the bible)\b/i', $cue['text']) === 1)) {
                    $selected[] = $prayerBefore;
                }
            }
            $reference = $sermon->metadata?->raw['sermon_reference'] ?? null;
            $readings = array_values(array_filter($sections, static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::BibleReading && $section->start_time < $first->start_time));
            $membership = $this->scriptureReferences->sermonReadingMembership(
                is_string($reference) ? $reference : null,
                array_map(static fn (ServiceSection $reading): ?string => $reading->metadata?->readingReference, $readings),
            );
            if ($membership['review'] && ! $this->isServiceOfLessons($log, $readings)) {
                $choice = $this->readingFromContext($log, $sections, $readings, $first, $reference, $transcript);
                if ($choice !== null) {
                    $membership['selected'] = [$choice];
                }
            }
            // A single matching reading can share the opening seam with the sermon.
            // Competing parts and readings enclosing the sermon still need review.
            $overlapsSelected = static fn (ServiceSection $reading): bool => array_any($selected, static fn (ServiceSection $part): bool => $reading->end_time > $part->start_time + 0.001 && $reading->start_time < $part->end_time - 0.001);
            $readingsBefore = $this->readingsDirectlyBefore($sections, $first);
            // A group reading without a passage, with another reading further back that nothing
            // chose, leaves which is the sermon's open (a "let us turn to…" typed as a reading).
            $undecided = array_any($readingsBefore, static fn (ServiceSection $reading): bool => $reading->metadata?->readingReference === null)
                && array_any($readings, static fn (ServiceSection $reading, int $index): bool => ! in_array($reading, $readingsBefore, true) && ! in_array($index, $membership['selected'], true));
            if ($readingsBefore !== [] && ! $undecided && ! $this->isServiceOfLessons($log, $readings) && ! array_any($readingsBefore, $overlapsSelected)) {
                // Operator ruling 2026-10-13: every reading directly before the sermon is the
                // sermon's, whichever passage it preaches (936: Acts 17, Romans 4 and 1 Peter 4
                // before a sermon on 1 Peter), as well as those reading its passage further back
                // (1250's Job 29 and 30, read apart from Job 31).
                $selectedReadings = array_values(array_filter($readings, static fn (ServiceSection $reading, int $index): bool => in_array($reading, $readingsBefore, true)
                    || in_array($index, $membership['selected'], true), ARRAY_FILTER_USE_BOTH));
                $membership = ['selected' => [], 'review' => false, 'could_be_cut' => array_values(array_unique([...$membership['could_be_cut'],
                    ...array_keys(array_filter($readings, static fn (ServiceSection $reading): bool => in_array($reading, $readingsBefore, true)))]))];
            } else {
                $selectedReadings = array_map(static fn (int $index): ServiceSection => $readings[$index], $membership['selected']);
            }
            if (! $this->isServiceOfLessons($log, $readings)) {
                $selectedReadings = $this->withTheReadingsReadAlongside($sections, $readings, $selectedReadings, $overlapsSelected);
            }
            $readTogether = $selectedReadings;
            $selectedReadings = $this->thoseTheSermonUses($log, $selectedReadings, is_string($reference) ? $reference : null, $sermon, $transcript);
            $membership['could_be_cut'] = array_values(array_filter($membership['could_be_cut'], static fn (int $index): bool => ! in_array($readings[$index], $readTogether, true) || in_array($readings[$index], $selectedReadings, true)));
            $single = count($selectedReadings) === 1 ? $selectedReadings[0] : null;
            $sharedSeam = $single !== null && $first === $sermon
                && $single === ($preceding[array_key_last($preceding)] ?? null)
                && $this->sharesOpeningSeam($single, $sermon);
            if ($selectedReadings !== [] && ($sharedSeam || ! array_any($selectedReadings, $overlapsSelected))) {
                // One reading holding the passage, or several reading it in parts (1250).
                foreach ($selectedReadings as $reading) {
                    if (! $this->mostlyLost($sound, (float) $reading->start_time, (float) $reading->end_time)) {
                        $selected[] = $reading;
                    }
                }
            } elseif ($membership['review'] || $selectedReadings !== []) {
                // A reading sharing verses without holding the sermon's passage is a sermon reading
                // past it, or one part of a reference no set of readings covers: plausible, so
                // asked, never dropped.
                $risks[] = ['kind' => 'sermon_reading_membership_unresolved', 'detail' => 'Choose the sermon reading: references are missing or multiple readings are plausible.'];
            }
            $introduction = $this->readingIntroduction($log, $sections, $selected, $transcript);
            if ($introduction['section'] !== null) {
                $selected[] = $introduction['section'];
            }
            foreach ($membership['could_be_cut'] as $index) {
                foreach ($this->prayerHandovers($log, $readings[$index], $transcript) as $cue) {
                    $risks[] = [
                        'kind' => 'sermon_reading_contains_prayer_handover',
                        'detail' => sprintf('Reading %s hands over to prayer at %.3f–%.3fs ("%s"): is a prayer inside the reading?', $readings[$index]->metadata->readingReference ?? '#'.$readings[$index]->id, $cue['start'], $cue['end'], trim($cue['text'], " \"'")),
                        'semantic_identity' => CanonicalJson::hash([$this->reviewSectionIdentity($readings[$index], $sections), $cue]),
                    ];
                }
            }
            $beforeSong = [];
            $afterLast = false;
            foreach ($sections as $section) {
                if ($section === $last) {
                    $afterLast = true;

                    continue;
                }
                if (! $afterLast || in_array($section, $selected, true) || $section->end_time <= $last->end_time) {
                    continue;
                }
                if ($section->section_type === ServiceSectionType::Song) {
                    break;
                }
                $beforeSong[] = $section;
            }
            $prayers = array_filter($beforeSong, static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::Prayer);
            $response = count($prayers) === 1 ? array_slice($beforeSong, 0, array_key_first($prayers) + 1) : [];
            if (count($response) === 1) {
                $selected[] = $prayers[0];
            } elseif ($response !== [] && $this->reflectionAndPrayer($last, $response, $this->transcript($log, $transcript))) {
                array_push($selected, ...$response);
            } elseif ($prayers !== []) {
                $risks[] = ['kind' => 'sermon_prayer_membership_unresolved', 'detail' => 'Choose the concluding prayer: intervening sections or multiple prayers make membership uncertain.'];
            }
            foreach ($selected as $part) {
                if ($part->section_type === ServiceSectionType::BibleReading
                    && in_array(ServiceStructureValidator::FLAG_LOW_CONFIDENCE, $part->metadata->reviewFlags ?? [], true)) {
                    // Operator 2026-11-27, amending K11: no sermon is cut before every part of it is
                    // confirmed. A reading's own low confidence asks nothing (it makes no clip of its
                    // own); cut with the sermon, it is asked here, once (1346 lost its last verse).
                    $risks[] = [
                        'kind' => 'sermon_reading_bounds_unconfirmed',
                        'section_id' => $part->id,
                        'detail' => sprintf('Reading %s (%.3f–%.3fs) was placed with low confidence: confirm where it starts and ends before the sermon is cut with it.',
                            $part->metadata->readingReference ?? '#'.$part->id, (float) $part->start_time, (float) $part->end_time),
                        'semantic_identity' => $this->reviewSectionIdentity($part, $sections),
                    ];
                }
            }
            try {
                foreach ($this->uncoveredSpeech($log, $sections, $selected, $sermon->id, $transcript) as $cue) {
                    $risks[] = ['kind' => 'sermon_uncovered_speech', 'detail' => sprintf('Speech outside identified sections at %.3f–%.3fs: %s', $cue['start'], $cue['end'], $cue['text'])];
                }
            } catch (OutputEdgeTimingsMissing $exception) {
                $pendingEdgeEvidence = $exception->getMessage();
            }
        }

        $review = $log->processing_metadata?->raw['sermon_composition_review'] ?? null;
        $answered = [];
        // Whether the sections were chosen by the rules or by an operator's review of these inputs:
        // only the first is evidence that the rules compose this sermon unaided.
        $selectionSource = 'rules';
        $reviewedSelection = is_array($review) ? $this->reviewedSelection($log, $sections, $review, $identity, $transcript) : null;
        if ($reviewedSelection !== null) {
            $selectionSource = 'operator_review';
            $selected = $reviewedSelection;
            if ($sermon !== null && ! in_array($sermon, $selected, true)) {
                throw new InvalidArgumentException('Sermon composition must include the identified sermon');
            }
            // The review answers the risks it was shown, not the input identity alone: a flag
            // such as a sung span is not part of that identity, so a risk raised after the review
            // is a new question (a review recorded before risks were kept answers none).
            $semantic = ($review['identity_version'] ?? null) === 2;
            $shown = array_map(static fn (array $risk): string => self::riskKey($risk, $semantic), array_filter(is_array($review['answered_risks'] ?? null) ? $review['answered_risks'] : [], is_array(...)));
            if ($semantic) {
                $shown = [...$shown, ...array_filter(is_array($review['upgraded_answered_risk_keys'] ?? null) ? $review['upgraded_answered_risk_keys'] : [], is_string(...))];
            }
            $answered = array_values(array_filter($risks, static fn (array $risk): bool => in_array(self::riskKey($risk, $semantic), $shown, true)));
            $risks = array_values(array_filter($risks, static fn (array $risk): bool => ! in_array(self::riskKey($risk, $semantic), $shown, true)));
        }
        usort($selected, static fn (ServiceSection $a, ServiceSection $b): int => $a->start_time <=> $b->start_time);
        $composition = [
            'edge_word_timings_pending' => $pendingEdgeEvidence,
            'introduction' => $introduction['unsectioned'],
            'input_identity' => $identity,
            'selected_section_ids' => array_map(static fn (ServiceSection $section): int => $section->id, $selected),
            'selection_source' => $selectionSource,
            'sermon_section_id' => $sermon?->id,
            'bible_section_id' => collect($selected)->first(fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::BibleReading)?->id,
            'trailing_section_ids' => array_values(array_map(fn (ServiceSection $section): int => $section->id, array_filter($selected, fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::Prayer
                && $sermon !== null && $section->start_time >= $sermon->end_time))),
            'requires_review' => $risks !== [],
            'risks' => $risks,
            'answered_risks' => $answered,
            'method' => 'identified_sections',
            'decision' => $risks === [] ? 'section_exact' : 'review',
        ];
        $upgrade = null;
        if ($reviewedSelection !== null && ! array_key_exists('identity_version', $review)) {
            $upgrade = [
                ...$review,
                'identity_version' => 2,
                'semantic_input_identity' => $this->inputIdentity($log, $sections, semantic: true),
                'selected_sections' => array_map(fn (ServiceSection $section): array => ['id' => $section->id, 'identity' => $this->reviewSectionIdentity($section, $sections)], $reviewedSelection),
                'upgraded_from' => 'exact_legacy_match',
                'upgraded_at' => now()->toIso8601String(),
                'upgraded_answered_risk_keys' => array_map(static fn (array $risk): string => self::riskKey($risk, true), $answered),
            ];
        }

        return ['composition' => $composition, 'sermon' => $sermon, 'upgrade' => $upgrade];
    }

    /** @param array<string, mixed> $composition */
    private function applyCompositionState(ServiceSection $sermon, array $composition): void
    {
        $metadata = $sermon->metadata?->toArray() ?? [];
        $metadata['sermon_boundary'] = $composition;
        $flags = array_values(array_diff($sermon->metadata->reviewFlags ?? [], [SermonAutoExtractionPolicy::COMPOSITION_REVIEW_FLAG]));
        if (($composition['risks'] ?? []) !== []) {
            $flags[] = SermonAutoExtractionPolicy::COMPOSITION_REVIEW_FLAG;
            $sermon->needs_manual_review = true;
        } elseif ($flags === [] && ($sermon->metadata->reviewFlags ?? []) !== []) {
            $sermon->needs_manual_review = false;
        }
        $metadata['review_flags'] = $flags;
        $sermon->metadata = ServiceSectionMetadata::fromArray($metadata);
    }

    /**
     * A section ending a fraction past the recording ends with it (1136, 1219 failed their cut).
     * Evidence preparation takes its edges through this too, so it decodes where the plan looks.
     */
    public static function endWithinRecording(float $end, ?float $duration): float
    {
        return $duration !== null && $end > $duration && $end <= $duration + self::SOURCE_END_OVERRUN_SECONDS ? $duration : $end;
    }

    /**
     * The parts of a sermon output as the plan starts and ends them: each selected section bounded
     * by the recording, and the introduction's opening taken. Silent-gap joining is not applied,
     * as the edges evidence preparation follows up are asked of every part seam.
     *
     * @param  list<ServiceSection>  $selectedSections  In output order
     * @param  array{reading_section_id: int, start_time: float, end_time: float}|null  $introduction
     * @return list<array{start_time: float, end_time: float}>
     */
    public function plannedParts(MediaProcessingLog $log, array $selectedSections, ?array $introduction): array
    {
        $spans = array_map(static fn (ServiceSection $section): array => ['start_time' => (float) $section->start_time,
            'end_time' => self::endWithinRecording((float) $section->end_time, $log->duration)], $selectedSections);

        return $this->withIntroduction($spans, $selectedSections, $introduction);
    }

    /**
     * Consecutive parts with a gap of at most {@see self::SILENT_GAP_SECONDS} that no other section
     * claims play straight through (amended D1, operator 2026-10-11): a cut over a pause of a few
     * seconds is a visible jump for nothing (992's 5.2 s, 995's 1.8 s). The earlier part takes the
     * gap, so the parts meet: no cut, but each part's sound is still treated as its own. Parts of
     * one sermon (it and its continuations) join into one span instead.
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  array<int, ServiceSection>  $sections
     * @param  list<ServiceSection>  $selected
     * @return list<array{start_time: float, end_time: float}>
     */
    private function throughSilentGaps(array $spans, array $sections, array $selected): array
    {
        $sermonIds = array_map(static fn (ServiceSection $section): int => $section->id,
            array_filter($selected, static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::Sermon));
        // Parts of one sermon are one voice: they join and share their sound treatment.
        $isSermonPart = fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::Sermon
            || array_any($sermonIds, fn (int $id): bool => $this->continues($section, $id));
        $joined = [];
        $parts = [];

        foreach ($spans as $index => $span) {
            $last = array_key_last($joined);
            $previous = $last === null ? null : $joined[$last];
            $claimed = $previous !== null && array_any($sections, static fn (ServiceSection $section): bool => ! in_array($section, $selected, true)
                && $section->start_time < $span['start_time'] && $section->end_time > $previous['end_time']);

            if ($last !== null && self::SILENT_GAP_SECONDS + 0.001 >= $span['start_time'] - $previous['end_time'] && ! $claimed) {
                if ($isSermonPart($parts[$last]) && $isSermonPart($selected[$index])) {
                    $joined[$last]['end_time'] = $span['end_time'];

                    continue;
                }

                // Different items meet: the video plays through, and each keeps its own sound
                // treatment, which one span would share (Codex review, 2026-10-13).
                $joined[$last]['end_time'] = $span['start_time'];
            }

            $joined[] = $span;
            $parts[] = $selected[$index];
        }

        return $joined;
    }

    /**
     * Selected sections may overlap at a seam: overlap is benign, and the join through silent gaps
     * ends the earlier where the later begins (1300's readings, 2026-10-18). A section that starts
     * before the previous one or ends inside it would lose or reorder audio, so it is refused.
     */
    private static function nestsInPrevious(float $start, float $end, float $previousStart, float $previousEnd): bool
    {
        return $start < $previousStart || $end <= $previousEnd;
    }

    /**
     * What a review answered about a risk: its kind and the detail it was shown, which names the
     * reading, interval or text in doubt. The same kind about something else is a new question.
     *
     * @param  array<mixed>  $risk
     */
    private static function riskKey(array $risk, bool $semantic = false): string
    {
        $kind = $risk['kind'] ?? null;
        $detail = $semantic ? ($risk['semantic_identity'] ?? $risk['detail'] ?? null) : ($risk['detail'] ?? null);

        return (is_string($kind) ? $kind : '').'|'.(is_string($detail) ? $detail : '');
    }

    /**
     * Cues in a reading the sermon could take where the leader hands over to prayer with the
     * reading section still running after it: 1240's single "Job 36-37" reading held Job 36,
     * "Let's pray", the prayer and Job 37, and 1197's ran 38 s into the prayer after it (I2).
     * The words only ask; membership stays with the references. A handover in the reading's
     * closing seconds hands over to the prayer after it.
     *
     * @return list<array{start: float, end: float, text: string}>
     */
    private function prayerHandovers(MediaProcessingLog $log, ServiceSection $reading, ?ChurchServiceTranscript $candidate = null): array
    {
        $transcript = $this->transcript($log, $candidate);

        if ($transcript === null) {
            return [];
        }

        $handovers = [];

        foreach ($transcript->cues as $cue) {
            if ($cue['start'] >= $reading->start_time && $cue['end'] <= $reading->end_time - self::READING_AFTER_HANDOVER_SECONDS
                && preg_match(self::PRAYER_HANDOVER, str_replace('’', "'", $cue['text'])) === 1) {
                $handovers[] = ['start' => (float) $cue['start'], 'end' => (float) $cue['end'], 'text' => $cue['text']];
            }
        }

        return $handovers;
    }

    /** What was said: the candidate being previewed, or the run's stored transcript. */
    private function transcript(MediaProcessingLog $log, ?ChurchServiceTranscript $candidate): ?ChurchServiceTranscript
    {
        if ($candidate !== null) {
            return $candidate;
        }

        $path = $log->serviceTranscriptPath();
        $raw = $path === null ? null : rescue(static fn (): ?string => Storage::disk(ServiceArtifactDisk::for($path))->get($path), null, false);

        return is_string($raw) ? ChurchServiceTranscript::fromArray(json_decode($raw, true)) : null;
    }

    /**
     * K18 (operator 11-05): the preacher's introduction before the sermon's reading is in the
     * sermon's media, however long, typed `other` (18434's 219-s "Sermon introduction") or in no
     * section at all (1027's 233 s the recording opens with). It is the stretch directly before
     * the first part when that part is a reading — an `other` section ending at most
     * {@see self::UNACCOUNTED_GAP_SECONDS} before it, or else the time since the section before —
     * and naming the passage is evidence that it introduces the reading. K20 also admits a
     * section identified as a sermon introduction when its words frame the preacher's message.
     * A leader merely handing the reading to someone stays out (T4). An unsectioned introduction starts
     * where the section before it ends (F2: speech after a song belongs to the next item), and a
     * stretch the song's music runs through is no introduction of its own.
     *
     * @param  list<ServiceSection>|array<int, ServiceSection>  $sections  The run's sections in time order
     * @param  list<ServiceSection>  $selected
     * @return array{section: ?ServiceSection, unsectioned: array{reading_section_id: int, start_time: float, end_time: float}|null}
     */
    private function readingIntroduction(MediaProcessingLog $log, array $sections, array $selected, ?ChurchServiceTranscript $candidate): array
    {
        $none = ['section' => null, 'unsectioned' => null];
        usort($selected, static fn (ServiceSection $a, ServiceSection $b): int => $a->start_time <=> $b->start_time);
        $opening = $selected[0] ?? null;

        if ($opening?->section_type !== ServiceSectionType::BibleReading) {
            return $none;
        }

        $before = array_values(array_filter($sections, static fn (ServiceSection $section): bool => ! in_array($section, $selected, true)
            && (float) $section->start_time < (float) $opening->start_time));
        usort($before, static fn (ServiceSection $a, ServiceSection $b): int => [$a->end_time, $a->start_time] <=> [$b->end_time, $b->start_time]);
        $previous = $before === [] ? null : $before[count($before) - 1];

        // A section running into the reading leaves no stretch that is only the introduction.
        if ($previous !== null && (float) $previous->end_time > (float) $opening->start_time + 0.001) {
            return $none;
        }

        $readingStart = (float) $opening->start_time;
        $typed = $previous?->section_type === ServiceSectionType::Other
            && $readingStart - (float) $previous->end_time <= self::UNACCOUNTED_GAP_SECONDS;
        $from = match (true) {
            $previous === null => 0.0,
            $typed => (float) $previous->start_time,
            default => (float) $previous->end_time,
        };
        $transcript = $readingStart > $from ? $this->transcript($log, $candidate) : null;
        if ($transcript === null) {
            return $none;
        }

        $references = array_values(array_map(static fn (ServiceSection $reading): ?string => $reading->metadata?->readingReference,
            array_filter($selected, static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::BibleReading)));

        $framesSermon = $typed && strcasecmp(trim($previous->title ?? ''), 'Sermon introduction') === 0
            && $this->framesOwnPreaching($transcript->sliceText($from, min((float) $previous->end_time, $readingStart)));

        if (! $framesSermon && ! $this->spokenPassages->isNamedIn($transcript->sliceText($from, $readingStart), $references)) {
            return $none;
        }

        // 1154 (operator 11-06): music past the stretch's first window is the song still sounding,
        // so the introduction is a sentence begun under it. The reading's start drops that partial
        // sentence and avoids a hard cut from the singing into its middle.
        $timeline = app(CueSafeExtractionPlan::class)->audioTimeline($log);
        $afterSongsLastNote = $from + ($timeline->windowSeconds ?? 0.0);
        if ($timeline !== null && $afterSongsLastNote < $readingStart && $timeline->musicShare($afterSongsLastNote, $readingStart) > 0.0) {
            return $none;
        }

        return $typed
            ? ['section' => $previous, 'unsectioned' => null]
            : ['section' => null, 'unsectioned' => ['reading_section_id' => $opening->id, 'start_time' => $from, 'end_time' => $readingStart]];
    }

    private function framesOwnPreaching(string $text): bool
    {
        $text = str_replace('’', "'", $text);

        return preg_match("/\\bI(?:'ve| have) (?:been preaching|had the opportunity to preach)\\b|\\bmy (?:choice of|preparation for (?:this|the)) sermon\\b/iu", $text) === 1;
    }

    /**
     * The `other` section an operator may add as the sermon's introduction: the earliest chosen section,
     * running straight into the chosen reading with no section between, as K18 takes one by rule. The
     * rules cannot always tell a preacher's own introduction from a leader's handover (canary 216, 11-30:
     * a guest introducing himself names no passage, and his voice scored no further from the sermon than a handover), so
     * the operator, who can hear it, chooses. Null when the selection opens on anything else.
     *
     * @param  list<ServiceSection>  $selected  The chosen sections in time order
     */
    private function reviewedIntroduction(MediaProcessingLog $log, array $selected): ?ServiceSection
    {
        [$first, $next] = [$selected[0] ?? null, $selected[1] ?? null];
        if ($first?->section_type !== ServiceSectionType::Other || $next?->section_type !== ServiceSectionType::BibleReading) {
            return null;
        }
        $end = (float) $first->end_time;
        $readingStart = (float) $next->start_time;
        if ($end > $readingStart + 0.001 || $readingStart - $end > self::UNACCOUNTED_GAP_SECONDS) {
            return null;
        }
        $between = $log->serviceSections()->whereKeyNot([$first->id, $next->id])
            ->where('start_time', '<', $readingStart)->where('end_time', '>', $end)->exists();

        return $between ? null : $first;
    }

    /** @param list<int> $sectionIds */
    public function reviewComposition(MediaProcessingLog $log, array $sectionIds, string $inputIdentity, int $userId): void
    {
        $current = $this->persistComposition($log);
        if ($current['input_identity'] !== $inputIdentity) {
            throw new InvalidArgumentException('Sections or coverage evidence changed; reload before reviewing composition.');
        }
        if ($sectionIds === [] || count($sectionIds) !== count(array_unique($sectionIds))) {
            throw new InvalidArgumentException('Choose each selected section once.');
        }
        $sections = $log->serviceSections()->whereIn('id', $sectionIds)->get();
        if ($sections->count() !== count($sectionIds)) {
            throw new InvalidArgumentException('Composition contains a section outside this run.');
        }
        $introduction = $this->reviewedIntroduction($log, array_values($sections->sortBy('start_time')->all()));
        // Only the complete response already identified by the planner may include Other sections.
        $selectedIds = array_values($current['selected_section_ids']);
        $sermonIndex = array_search($current['sermon_section_id'], $selectedIds, true);
        $response = $sermonIndex !== false && $current['trailing_section_ids'] !== []
            ? array_slice($selectedIds, $sermonIndex + 1) : [];
        $completeResponse = array_diff($response, $sectionIds) === [];
        foreach ($sections as $section) {
            if (! in_array($section->section_type, [ServiceSectionType::Sermon, ServiceSectionType::BibleReading, ServiceSectionType::Prayer], true)
                && ! $this->continues($section, (int) $current['sermon_section_id'])
                && ! ($completeResponse && $section->section_type === ServiceSectionType::Other && in_array($section->id, $response, true))
                && $section->id !== $introduction?->id) {
                throw new InvalidArgumentException('Select only the sermon introduction, reading, sermon parts and concluding prayer.');
            }
        }
        if (! in_array($current['sermon_section_id'], $sectionIds, true)) {
            throw new InvalidArgumentException('Composition must include the identified sermon.');
        }
        $previousStart = 0.0;
        $previousEnd = 0.0;
        foreach ($sections->sortBy('start_time') as $section) {
            $start = (float) $section->start_time;
            $end = (float) $section->end_time;
            if (! is_finite($start) || ! is_finite($end) || self::nestsInPrevious($start, $end, $previousStart, $previousEnd) || $end <= $start
                || ($log->duration !== null && $end > $log->duration + 0.001)) {
                throw new InvalidArgumentException('Invalid selected section bounds: unordered, nested or outside source');
            }
            $previousStart = $start;
            $previousEnd = $end;
        }
        $sermonParts = $sections->filter(fn (ServiceSection $section): bool => $section->id === $current['sermon_section_id']
            || $this->continues($section, (int) $current['sermon_section_id']));
        $sermonStart = (float) $sermonParts->min('start_time');
        $sermonEnd = (float) $sermonParts->max('end_time');
        $songStart = $log->serviceSections()->where('section_type', ServiceSectionType::Song)
            ->where('start_time', '>=', $sermonEnd)->min('start_time');
        // Amended D1 (operator 10-11): the rules take the prayer directly before the sermon, so a review may keep it.
        $prayerBefore = $log->serviceSections()->where('end_time', '<=', $sermonStart + 0.001)->orderByDesc('end_time')->orderByDesc('start_time')->first();
        foreach ($sections as $section) {
            // A reading running on into the sermon still comes before it: it ends where the sermon begins, as at a seam.
            if (($section->section_type === ServiceSectionType::BibleReading && $section->start_time >= $sermonStart)
                || ($section->section_type === ServiceSectionType::Prayer && $section->id !== $prayerBefore?->id
                    && ($section->start_time < $sermonEnd || ($songStart !== null && $section->end_time > $songStart)))) {
                throw new InvalidArgumentException('Select the reading before the sermon and the concluding prayer before the post-sermon song.');
            }
        }
        $answeredRisks = [...$current['answered_risks'], ...$current['risks']];
        $allSections = array_values($log->serviceSections()->orderBy('start_time')->orderBy('id')->get()->all());
        $byId = $sections->keyBy('id');
        $bindings = [];
        foreach ($sectionIds as $id) {
            $section = $byId->get($id);
            if (! $section instanceof ServiceSection) {
                throw new InvalidArgumentException('Composition contains a section outside this run.');
            }
            $bindings[] = ['id' => $id, 'identity' => $this->reviewSectionIdentity($section, $allSections)];
        }
        $reviewIdentity = $this->inputIdentity($log, $allSections, semantic: true);
        $log->writeProcessingMetadata(static function (array $metadata) use ($sectionIds, $inputIdentity, $userId, $answeredRisks, $bindings, $reviewIdentity): array {
            $metadata['sermon_composition_review'] = [
                'identity_version' => 2,
                'semantic_input_identity' => $reviewIdentity,
                'selected_sections' => $bindings,
                'selected_section_ids' => $sectionIds,
                'input_identity' => $inputIdentity,
                'answered_risks' => $answeredRisks,
                'coverage_resolved' => true,
                'reviewed_by_user_id' => $userId,
                'reviewed_at' => now()->toIso8601String(),
            ];

            return $metadata;
        });
        $this->persistComposition($log);
    }

    private function sharesOpeningSeam(ServiceSection $reading, ServiceSection $sermon): bool
    {
        $overlap = $reading->end_time - $sermon->start_time;
        $passage = $reading->metadata?->readingReference;
        $reference = $sermon->metadata?->raw['sermon_reference'] ?? null;

        // Each part must have more material of its own than it shares with the other.
        return $overlap > 0 && $overlap < $sermon->start_time - $reading->start_time
            && $overlap < $sermon->end_time - $reading->end_time
            && $passage !== null && is_string($reference)
            && $this->scriptureReferences->referenceContains($passage, $reference);
    }

    /** @param list<ServiceSection> $parts */
    private function reflectionAndPrayer(ServiceSection $sermon, array $parts, ?ChurchServiceTranscript $transcript): bool
    {
        $prayer = array_pop($parts);
        if ($transcript === null || $prayer?->section_type !== ServiceSectionType::Prayer || $parts === []) {
            return false;
        }
        $end = $sermon->end_time;
        foreach ([...$parts, $prayer] as $part) {
            if (($part !== $prayer && $part->section_type !== ServiceSectionType::Other)
                || $part->start_time < $end || $part->start_time - $end > self::SILENT_GAP_SECONDS) {
                return false;
            }
            $end = $part->end_time;
        }
        $invitation = $this->sectionWords($parts[0], $transcript);
        foreach (array_slice($parts, 1) as $response) {
            if (! preg_match('/\b(?:Lord|God|Father)\b/i', $this->sectionWords($response, $transcript))) {
                return false;
            }
        }

        return preg_match('/\breflect(?:ing)? on (?:this|the) (?:passage|message|reading)\b.*\b(?:then|in) (?:silent )?prayer\b/is', $invitation) === 1
            && preg_match('/\bamen[.!]?\s*$/i', $this->sectionWords($prayer, $transcript)) === 1;
    }

    private function sectionWords(ServiceSection $part, ChurchServiceTranscript $transcript): string
    {
        return implode(' ', array_column(array_filter($transcript->cues,
            static fn (array $cue): bool => $cue['start'] >= $part->start_time && $cue['end'] <= $part->end_time), 'text'));
    }

    /**
     * @param  array<int, ServiceSection>  $sections
     * @param  list<ServiceSection>  $readings
     */
    private function readingFromContext(MediaProcessingLog $log, array $sections, array $readings, ServiceSection $first, mixed $reference, ?ChurchServiceTranscript $candidate): ?int
    {
        if (count($readings) === 2 && is_string($reference)) {
            // An opening excerpt repeated in full after a song is not a second sermon reading.
            [$early, $later] = $readings;
            $excerpt = $early->metadata?->readingReference;
            $full = $later->metadata?->readingReference;
            if ($excerpt !== null && $full !== null
                && $this->scriptureReferences->referenceContains($full, $reference)
                && $this->scriptureReferences->referenceContains($full, $excerpt)
                && ! $this->scriptureReferences->referenceContains($excerpt, $full)
                && array_any($sections, static fn (ServiceSection $part): bool => $part->section_type === ServiceSectionType::Song
                    && $part->start_time >= $early->end_time && $part->end_time <= $later->start_time)) {
                return 1;
            }
        }

        if ($reference !== null || $readings === []) {
            return null;
        }
        $transcript = $this->transcript($log, $candidate);
        if ($transcript === null) {
            return null;
        }
        $opening = fn (ServiceSection $part): string => implode(' ', array_slice(
            preg_split('/(?<=[.!?])\s+/', $this->sectionWords($part, $transcript), 3) ?: [], 0, 2));
        if (count($readings) === 1 && $readings[0]->metadata?->readingReference !== null
            && preg_match('/\b(?:that|the|this) passage (?:that )?we (?:have |just )?read (?:gives|shows|tells|teaches|introduces)\b/i', $opening($first))) {
            return 0;
        }
        $index = array_key_last($readings);
        $last = $readings[$index];
        if ($this->readingsDirectlyBefore($sections, $first) === [$last]
            && preg_match('/\b(?:hear|have|listen to) (?:the|our) main (?:bible )?reading\b/i', $opening($last))) {
            return $index;
        }

        return null;
    }

    /**
     * The group of readings directly before the sermon (operator ruling 2026-10-13): reached from
     * the sermon's first part back over the prayers and short items between them (936: a notice
     * and the prayer before the sermon), then on through readings and the short comments between
     * them (930's "500 years after Isaiah…"). Anything else ends it: a song, a talk, a prayer
     * between readings, or more than half a minute no section accounts for.
     *
     * @param  list<ServiceSection>|array<int, ServiceSection>  $sections  The run's sections in time order
     * @return list<ServiceSection>
     */
    private function readingsDirectlyBefore(array $sections, ServiceSection $first): array
    {
        $preceding = array_reverse(array_values(array_filter($sections, static fn (ServiceSection $section): bool => $section->end_time <= $first->start_time + 0.001)));
        $short = static fn (ServiceSection $section): bool => $section->end_time - $section->start_time <= self::BETWEEN_READINGS_SECONDS;
        $group = [];
        $after = (float) $first->start_time;

        foreach ($preceding as $section) {
            // Time no section accounts for could hold anything: it ends the group.
            if ($after - (float) $section->end_time > self::UNACCOUNTED_GAP_SECONDS) {
                break;
            }
            $after = (float) $section->start_time;

            if ($section->section_type === ServiceSectionType::BibleReading) {
                $group[] = $section;

                continue;
            }

            $passable = $group === []
                ? $section->section_type === ServiceSectionType::Prayer || ($section->section_type === ServiceSectionType::Other && $short($section))
                : $section->section_type === ServiceSectionType::Other && $short($section);

            if (! $passable) {
                break;
            }
        }

        return array_reverse($group);
    }

    /**
     * The selected readings and those read back to back with them, in time order (post-round audit
     * class scan, 2026-10-23: 1270's Job 11 before the passage's Job 12, 1302's Deuteronomy 24 and
     * Matthew 19 either side of its Matthew 5). Readings separated only by short comments, with no
     * more than half a minute no section accounts for, are one reading, as they are directly before
     * the sermon ({@see readingsDirectlyBefore()}); a song, prayer or talk between them parts them
     * (1250). A neighbour running into a selected part is already partly in the cut and is left out.
     *
     * @param  list<ServiceSection>|array<int, ServiceSection>  $sections  The run's sections in time order
     * @param  list<ServiceSection>  $readings  The readings before the sermon, in time order
     * @param  list<ServiceSection>  $selectedReadings
     * @param  callable(ServiceSection): bool  $overlapsSelected
     * @return list<ServiceSection>
     */
    private function withTheReadingsReadAlongside(array $sections, array $readings, array $selectedReadings, callable $overlapsSelected): array
    {
        if ($selectedReadings === []) {
            return [];
        }

        $groups = [];
        $group = [];
        $groupEnd = 0.0;
        foreach ($sections as $section) {
            $joinsGroup = $group !== [] && (float) $section->start_time - $groupEnd <= self::UNACCOUNTED_GAP_SECONDS;
            if (in_array($section, $readings, true)) {
                if (! $joinsGroup && $group !== []) {
                    $groups[] = $group;
                    $group = [];
                }
                $group[] = $section;
                $groupEnd = (float) $section->end_time;

                continue;
            }
            if ($joinsGroup && $section->section_type === ServiceSectionType::Other && $section->end_time - $section->start_time <= self::BETWEEN_READINGS_SECONDS) {
                $groupEnd = (float) $section->end_time;

                continue;
            }
            if ($group !== []) {
                $groups[] = $group;
            }
            $group = [];
        }
        if ($group !== []) {
            $groups[] = $group;
        }

        $alongside = array_merge(...array_values(array_filter($groups, static fn (array $readGroup): bool => array_any($readGroup, static fn (ServiceSection $reading): bool => in_array($reading, $selectedReadings, true)))));

        return array_values(array_filter($readings, static fn (ServiceSection $reading): bool => in_array($reading, $selectedReadings, true)
            || (in_array($reading, $alongside, true) && ! $overlapsSelected($reading))));
    }

    /**
     * Of several readings to be cut with the sermon, those it uses ({@see ReadingsReferredTo}): 32789's Philippians 4
     * ended the two minutes' silence, and its sermon on Ephesians 2 never went back to it.
     *
     * @param  list<ServiceSection>  $readings
     * @return list<ServiceSection>
     */
    private function thoseTheSermonUses(MediaProcessingLog $log, array $readings, ?string $preached, ServiceSection $sermon, ?ChurchServiceTranscript $candidate): array
    {
        if (count($readings) < 2) {
            return $readings;
        }
        $used = $this->readingsReferredTo->among(
            array_map(static fn (ServiceSection $reading): array => ['reference' => $reading->metadata?->readingReference, 'start' => (float) $reading->start_time, 'end' => (float) $reading->end_time], $readings),
            $preached, ['start' => (float) $sermon->start_time, 'end' => (float) $sermon->end_time], $this->transcript($log, $candidate)->cues ?? []);

        return array_map(static fn (int $index): ServiceSection => $readings[$index], $used);
    }

    /**
     * A carol service's readings are its lessons, not the sermon's (operator ruling 2026-10-13: 930
     * read five, 1196 six): a December service reading at least four passages before its sermon.
     *
     * @param  list<ServiceSection>  $readingsBeforeTheSermon
     */
    private function isServiceOfLessons(MediaProcessingLog $log, array $readingsBeforeTheSermon): bool
    {
        $date = $log->churchService?->date;

        return $date !== null && (int) $date->format('n') === 12 && count($readingsBeforeTheSermon) >= self::LESSONS_READINGS;
    }

    /**
     * Whether a section's review state lets its cut go ahead, low confidence aside where something
     * else answers it: a reading the composition cuts with its sermon, whose doubt is the
     * composition's own `sermon_reading_bounds_unconfirmed` question (operator 2026-11-27, amending
     * pattern D of 2026-10-13: the sermon waits for that answer instead of being cut), and a sermon
     * the recording opens with (pattern B: seven evening recordings that are only the sermon,
     * 23–28 minutes from the preacher's first word, held for want of a reading to pair with).
     * A review that flag alone asked for goes with it.
     *
     * A section the operator's composition review took into the sermon is no longer asked whether
     * it is a fragment: the review answered that (1288's 28-s "Matthew 6:1", operator 2026-10-22).
     * Flags that dispute where its own cut falls still stand.
     *
     * @param  array<int, string>  $flags
     * @param  ServiceSection|null  $firstSection  The run's first section in time
     */
    private function reviewStatePermitsTheCut(ServiceSection $section, array $flags, ?ServiceSection $firstSection, bool $operatorReviewed = false): bool
    {
        $opensTheRecording = $section->section_type === ServiceSectionType::Sermon
            && $firstSection?->is($section) === true
            && (float) $section->start_time <= self::RECORDING_OPENS_WITH_SECTION_SECONDS;
        $needsReview = (bool) $section->needs_manual_review;

        if (($section->section_type === ServiceSectionType::BibleReading || $opensTheRecording)
            && in_array(ServiceStructureValidator::FLAG_LOW_CONFIDENCE, $flags, true)) {
            $flags = array_values(array_diff($flags, [ServiceStructureValidator::FLAG_LOW_CONFIDENCE]));
            $needsReview = $needsReview && $flags !== [];
        }

        if ($operatorReviewed && in_array(ServiceStructureValidator::FLAG_MICRO_SECTION, $flags, true)) {
            $flags = array_values(array_diff($flags, [ServiceStructureValidator::FLAG_MICRO_SECTION]));
            $needsReview = $needsReview && $flags !== [];
        }

        return SermonAutoExtractionPolicy::reviewStatePermitsAutoExtraction($needsReview, $flags);
    }

    /**
     * @param  array{section_id: int, start_time: float, end_time: float}|null  $heldSpanAuthority
     * @return array{mode: 'single_span'|'concat_spans', source: 'service_sections', segments: list<array{start_time: float, end_time: float}>, audio_segments?: list<array{start_time: float, end_time: float}>|null, metadata: array<string, mixed>}
     */
    public function resolve(MediaProcessingLog $processingLog, ?array $heldSpanAuthority = null, ?ChurchServiceTranscript $transcript = null): array
    {
        // Composed afresh, never read back: a stored composition keeps its identity when the
        // membership rules change (964 kept a cut without its reading). Only the operator's
        // review is reused, and compose() keeps that by identity.
        $composition = $this->compose($processingLog, $transcript);
        $sections = $processingLog->serviceSections()->orderBy('start_time')->orderBy('id')->get()->values()->all();
        // The sermon section carries this composition's questions while it is planned; nothing is saved.
        foreach ($sections as $section) {
            if ($section->id === ($composition['sermon_section_id'] ?? null)) {
                $this->applyCompositionState($section, $composition);
            }
        }
        $byId = collect($sections)->keyBy('id');
        $spans = [];
        $held = [];
        $requiresReview = ($composition['requires_review'] ?? true) === true;
        $authority = $heldSpanAuthority ?? $processingLog->authorisedHeldSermonSpan();
        $previousStart = 0.0;
        $previousEnd = 0.0;
        $seen = [];
        $selectedSections = [];
        /** @var list<array{section_id: int, section_type: string, flags: list<string>, needs_manual_review: bool}> $stateBlocked selected sections whose own review state stops the cut */
        $stateBlocked = [];
        foreach ($composition['selected_section_ids'] ?? [] as $id) {
            $section = is_int($id) ? $byId->get($id) : null;
            if (! $section instanceof ServiceSection || in_array($id, $seen, true)) {
                throw new InvalidArgumentException('Sermon composition repeats a section or names one outside its source run');
            }
            $start = (float) $section->start_time;
            $end = (float) $section->end_time;
            $end = self::endWithinRecording($end, $processingLog->duration);
            if (! is_finite($start) || ! is_finite($end) || self::nestsInPrevious($start, $end, $previousStart, $previousEnd) || $end <= $start
                || ($processingLog->duration !== null && $end > $processingLog->duration + 0.001)) {
                throw new InvalidArgumentException('Invalid selected section bounds: unordered, nested or outside source');
            }
            $seen[] = $id;
            $selectedSections[] = $section;
            $previousStart = $start;
            $previousEnd = $end;
            $flags = $section->metadata->reviewFlags ?? [];
            $isHeld = HoldSectionForContentReview::isHeld($flags);
            $authorised = $isHeld && $authority !== null && $section->id === $authority['section_id']
                && abs($start - $authority['start_time']) < 0.001 && abs($end - $authority['end_time']) < 0.001
                && SermonAutoExtractionPolicy::reviewStatePermitsHeldSpanRepair($flags);
            if ($isHeld && ! $authorised) {
                $held[] = $id;
                $requiresReview = true;
            } elseif (! $authorised && ! $this->reviewStatePermitsTheCut($section, $flags, $sections[0] ?? null, ($composition['selection_source'] ?? null) === 'operator_review')) {
                $requiresReview = true;
                $stateBlocked[] = ['section_id' => $section->id, 'section_type' => $section->section_type->value, 'flags' => $flags, 'needs_manual_review' => (bool) $section->needs_manual_review];
            }
            $spans[] = ['start_time' => $start, 'end_time' => $end];
        }
        $spans = $this->withIntroduction($spans, $selectedSections, $composition['introduction'] ?? null);
        $spans = $this->throughSilentGaps($spans, $sections, $selectedSections);
        $structureSpans = $spans;

        try {
            $sermon = $byId->get($composition['sermon_section_id'] ?? null);
            $cuePlan = app(CueSafeExtractionPlan::class)->forSpans($processingLog, $spans, sermonEnd: true,
                edgeAnswers: $sermon instanceof ServiceSection ? OutputEdgeAnswers::of($sermon, $selectedSections) : null,
                transcript: $transcript);
        } catch (OutputEdgeTimingsMissing $exception) {
            // Nothing can be cut until the edge words are decoded, but the structure's own verdict
            // still stands: a re-cut may decode them first only when the structure needs no review.
            return ['mode' => 'single_span', 'source' => 'service_sections', 'segments' => [],
                'metadata' => [...$composition, 'requires_review' => true, 'reason' => 'edge_word_timings_missing',
                    'edge_word_timings_error' => $exception->getMessage(), 'edge_word_timings_window' => $exception->window, 'cue_edge_widening' => [],
                    'structure_requires_review' => $requiresReview,
                    'structure_reason' => match (true) {
                        $held !== [] => 'sermon_section_content_held',
                        $requiresReview => 'sermon_composition_review',
                        default => null,
                    },
                    'structure_segments' => $spans,
                    'held_sermon_section_ids' => $held,
                    'review_state_blocked_sections' => $stateBlocked,
                    'held_span_authorised_section_id' => $authority['section_id'] ?? null]];
        }
        $excision = app(DeadFeedExcision::class)->apply($processingLog, $selectedSections, $cuePlan['segments']);
        $spans = $excision['segments'];
        // J4b: a video run's MP3 spans, where J4 splits a join the video keeps whole. A dead-feed excision takes
        // the same interior seams out of the MP3's list; where that leaves the pair breaking its rule, the MP3 is cut with the video.
        $audioSegments = $excision['dead_feed_excisions'] === [] || $cuePlan['audio_segments'] === null
            ? $cuePlan['audio_segments']
            : app(DeadFeedExcision::class)->audioSegmentsAfter($processingLog, $selectedSections, $spans, $cuePlan['audio_segments']);
        // Only a plan whose final spans pass every check may be executed (S6). A trailing prayer
        // the K16 end falls before is left out by that answer, as a dropped prayer may be
        // (operator 10-29); a part of the sermon itself is sermon content, and still asked (962, 1150).
        $sermonId = (int) ($composition['sermon_section_id'] ?? 0);
        $endedBefore = array_values(array_filter($selectedSections, fn (ServiceSection $section): bool => $section->id !== $sermonId
            && ! $this->continues($section, $sermonId)
            && array_any($cuePlan['ended_before'], static fn (array $span): bool => $section->start_time >= $span['start_time'] - 0.001 && $section->end_time <= $span['end_time'] + 0.001)));
        $cutSections = array_values(array_filter($selectedSections, static fn (ServiceSection $section): bool => ! in_array($section, $endedBefore, true)));
        $violations = $spans === [] ? [] : $this->validator->validate($processingLog, $cutSections, $spans, $cuePlan['cue_edge_widening'], $cuePlan['unresolved_intervals'] ?? [], $audioSegments);
        $violated = static fn (string $kind): array => array_merge([], ...array_column(
            array_filter($violations, static fn (array $violation): bool => $violation['kind'] === $kind),
            'section_ids',
        ));
        $crossed = $violated('crosses_held_section');
        $requiresReview = $requiresReview || $violations !== [];

        return [
            'mode' => count($spans) > 1 ? 'concat_spans' : 'single_span',
            'source' => 'service_sections',
            'segments' => $spans,
            'audio_segments' => $audioSegments,
            'metadata' => [
                ...$composition,
                'cue_edge_widening' => $cuePlan['cue_edge_widening'],
                'dead_feed_excisions' => $excision['dead_feed_excisions'],
                ...(isset($cuePlan['unresolved_intervals']) ? ['unresolved_intervals' => $cuePlan['unresolved_intervals']] : []),
                'strategy' => 'identified_sections',
                'requires_review' => $requiresReview,
                'reason' => match (true) {
                    $held !== [] => 'sermon_section_content_held',
                    $crossed !== [] => 'sermon_span_crosses_held_section',
                    $violated('edge_unresolved') !== [] => 'sermon_edge_unresolved',
                    $violated('operator_edge_refused') !== [] => 'sermon_operator_edge_refused',
                    $violations !== [] => 'sermon_plan_invalid',
                    $requiresReview => 'sermon_composition_review',
                    default => null,
                },
                'held_sermon_section_ids' => $held,
                'review_state_blocked_sections' => $stateBlocked,
                'crossed_held_section_ids' => $crossed,
                'plan_violations' => $violations,
                'ended_before_section_ids' => array_map(static fn (ServiceSection $section): int => $section->id, $endedBefore),
                'sermon_boundary' => $composition,
                'continuation_section_ids' => array_values(array_filter($seen, fn (int $id): bool => $id !== $composition['sermon_section_id'] && $byId->get($id) instanceof ServiceSection && $this->continues($byId->get($id), (int) $composition['sermon_section_id']))),
                'held_span_authorised_section_id' => $authority['section_id'] ?? null,
                'structure_segments' => $structureSpans,
            ],
        ];
    }

    /**
     * The edge audit of the sermon cut extraction would make, without writing anything. Edge
     * questions are asked and answered on this plan and no other: an answer's key names the spans
     * it was planned from, which composing changes (canary 241's reading runs on to its sermon).
     *
     * @return list<array<string, mixed>>
     *
     * @throws OutputEdgeTimingsMissing
     */
    public function previewEdgeAudit(MediaProcessingLog $processingLog): array
    {
        $metadata = $this->resolve($processingLog)['metadata'];

        if (($metadata['reason'] ?? null) === 'edge_word_timings_missing') {
            throw new OutputEdgeTimingsMissing((string) $metadata['edge_word_timings_error'], $metadata['edge_word_timings_window'] ?? null);
        }

        return $metadata['cue_edge_widening'] ?? [];
    }

    public function hasAutoExtractableSermonSection(MediaProcessingLog $processingLog): bool
    {
        $plan = $this->resolve($processingLog);

        return $plan['segments'] !== [] && ($plan['metadata']['requires_review'] ?? true) === false;
    }

    /**
     * Apply the composed opening both when planning the cut and when enumerating its edge evidence.
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<ServiceSection>  $selectedSections
     * @param  array{reading_section_id: int, start_time: float, end_time: float}|null  $introduction
     * @return list<array{start_time: float, end_time: float}>
     */
    public function withIntroduction(array $spans, array $selectedSections, ?array $introduction): array
    {
        if ($introduction !== null && ($selectedSections[0] ?? null)?->id === $introduction['reading_section_id']) {
            $spans[0] = ['start_time' => (float) $introduction['start_time'], 'end_time' => $spans[0]['end_time']];
        }

        return $spans;
    }

    /**
     * A sermon part is either recorded by a marker or named by the detector's own notes on an
     * `other` section. Reading the notes here means no separate screening pass, and no
     * re-projection that drops the marker, can leave a part out of the cut.
     */
    private function continues(ServiceSection $section, int $sermonId): bool
    {
        if ($section->metadata?->sermonContinuation?->continues($sermonId) === true) {
            return true;
        }

        return $this->notedContinuation($section) !== null;
    }

    /** @return array{evidence: string, source: 'detector_notes'}|null */
    private function notedContinuation(ServiceSection $section): ?array
    {
        if ($section->section_type !== ServiceSectionType::Other) {
            return null;
        }

        $evidence = $this->continuations->evidence($section);

        return $evidence === null ? null : ['evidence' => $evidence, 'source' => 'detector_notes'];
    }

    /**
     * The identity {@see self::compose()} would record now: what a recorded composition's
     * `input_identity` is compared with to show its sections have not moved since.
     */
    public function currentInputIdentity(MediaProcessingLog $log): string
    {
        return $this->inputIdentity($log, $log->serviceSections()->orderBy('start_time')->orderBy('id')->get()->values()->all());
    }

    /**
     * What a composition, and the operator's review of it, is bound to: the sections the plan
     * depends on ({@see self::planDependencies()}) and the coverage evidence, not every section
     * in the run, so an edit elsewhere keeps a reviewed selection.
     *
     * @param  array<int, ServiceSection>  $sections
     */
    private function inputIdentity(MediaProcessingLog $log, array $sections, ?ChurchServiceTranscript $candidate = null, bool $semantic = false): string
    {
        $sections = array_values($sections);
        $deadFeed = app(DeadFeedExcision::class);
        $dependencies = $this->planDependencies($sections);
        if ($semantic) {
            $sectionIdentities = array_map(fn (ServiceSection $section): string => $this->reviewSectionIdentity($section, $sections), $dependencies);
            sort($sectionIdentities, SORT_STRING);
        } else {
            $sectionIdentities = array_map(fn (ServiceSection $section): array => [
                $section->id, $section->section_type->value, (float) $section->start_time, (float) $section->end_time,
                $section->metadata?->readingReference, $section->metadata?->raw['sermon_reference'] ?? null,
                $section->metadata?->sermonContinuation?->toArray() ?? $this->notedContinuation($section),
            ], $dependencies);
        }

        return hash('sha256', (string) json_encode([
            'sections' => $sectionIdentities,
            'duration' => $log->duration,
            'transcript' => $candidate === null ? $this->evidenceHash($log->serviceTranscriptPath()) : $this->candidateEvidenceHash($log, $candidate),
            'audio_timeline' => $this->evidenceHash($log->audio_timeline_path),
            ...($deadFeed->identity($log) === null ? [] : ['dead_feed_input_identity' => $deadFeed->inputIdentity($log)]),
        ]));
    }

    /**
     * Legacy answers keep their exact row/evidence gate until a persisting compose banks
     * their semantic bindings. Versioned answers require every selected part to match once.
     *
     * @param  list<ServiceSection>  $sections
     * @param  array<string, mixed>  $review
     * @return list<ServiceSection>|null
     */
    private function reviewedSelection(MediaProcessingLog $log, array $sections, array $review, string $identity, ?ChurchServiceTranscript $candidate): ?array
    {
        $ids = $review['selected_section_ids'] ?? null;
        if (! is_array($ids) || $ids === [] || ! array_is_list($ids) || ! array_all($ids, static fn (mixed $id): bool => is_int($id)) || count(array_unique($ids)) !== count($ids)) {
            return null;
        }

        if (! array_key_exists('identity_version', $review)) {
            if (array_key_exists('semantic_input_identity', $review) || array_key_exists('selected_sections', $review)
                || ($review['input_identity'] ?? null) !== $identity) {
                return null;
            }
            $byId = collect($sections)->keyBy('id');
            $selected = [];
            foreach ($ids as $id) {
                $section = $byId->get($id);
                if (! $section instanceof ServiceSection) {
                    return null;
                }
                $selected[] = $section;
            }

            return $selected;
        }

        if ($review['identity_version'] !== 2
            || ($review['semantic_input_identity'] ?? null) !== $this->inputIdentity($log, $sections, $candidate, semantic: true)) {
            return null;
        }
        $bindings = $review['selected_sections'] ?? null;
        if (! is_array($bindings) || ! array_is_list($bindings) || count($bindings) !== count($ids)) {
            return null;
        }
        $selected = [];
        foreach ($bindings as $index => $binding) {
            if (! is_array($binding) || ($binding['id'] ?? null) !== $ids[$index] || ! is_string($binding['identity'] ?? null)) {
                return null;
            }
            $matches = array_values(array_filter($sections, fn (ServiceSection $section): bool => $this->reviewSectionIdentity($section, $sections) === $binding['identity']));
            if (count($matches) !== 1 || in_array($matches[0], $selected, true)) {
                return null;
            }
            $selected[] = $matches[0];
        }

        return $selected;
    }

    /**
     * Sync's type/span identity locates content; exact reviewed bounds and evidence still
     * bind the answer. A continuation names its subject by content too.
     *
     * @param  list<ServiceSection>  $sections
     */
    private function reviewSectionIdentity(ServiceSection $section, array $sections): string
    {
        $material = static fn (ServiceSection $part): array => ServiceSectionSyncService::materialIdentity([
            'section_type' => $part->section_type->value, 'start_time' => (float) $part->start_time, 'end_time' => (float) $part->end_time,
        ]);
        $marker = $section->metadata?->sermonContinuation;
        $continuation = $marker?->toArray() ?? $this->notedContinuation($section);
        if ($marker !== null) {
            $subject = collect($sections)->first(static fn (ServiceSection $part): bool => $part->id === $marker->ofSectionId);
            unset($continuation['of_section_id']);
            $continuation['subject'] = $subject instanceof ServiceSection ? $material($subject) : ['unresolved_id' => $marker->ofSectionId];
        }

        return CanonicalJson::hash([
            ...$material($section),
            'bounds' => [(float) $section->start_time, (float) $section->end_time],
            'reading_reference' => $section->metadata?->readingReference,
            'sermon_reference' => $section->metadata?->raw['sermon_reference'] ?? null,
            'continuation' => $continuation,
            'talk_type' => $section->publicationTalkType()?->value,
            'public' => $this->sectionIsPublic($section),
        ]);
    }

    private function sectionIsPublic(ServiceSection $section): ?bool
    {
        $type = $section->publicationTalkType();

        return $type === null ? null : $this->exposure->isTypePublic($type);
    }

    /**
     * The sections {@see self::compose()} reads: every sermon part, every reading before the
     * sermon (membership has no window), and every section from the first of those to the first
     * song after the sermon, that song included — the prayer the plan may select and anything
     * a cut could widen into. A section moving into or out of that stretch changes the set.
     * Without exactly one sermon the plan cannot be scoped, so every section counts.
     *
     * @param  array<int, ServiceSection>  $sections
     * @return list<ServiceSection>
     */
    private function planDependencies(array $sections): array
    {
        $sections = array_values($sections);
        $sermons = array_values(array_filter($sections, static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::Sermon));

        if (count($sermons) !== 1) {
            return $sections;
        }

        $parts = array_values(array_filter($sections, fn (ServiceSection $section): bool => $section->id === $sermons[0]->id || $this->continues($section, $sermons[0]->id)));
        $partsStart = min((float) $sermons[0]->start_time, ...array_map(static fn (ServiceSection $section): float => (float) $section->start_time, $parts));
        $partsEnd = max((float) $sermons[0]->end_time, ...array_map(static fn (ServiceSection $section): float => (float) $section->end_time, $parts));
        $from = min([$partsStart, ...array_map(
            static fn (ServiceSection $reading): float => (float) $reading->start_time,
            array_filter($sections, static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::BibleReading && $section->start_time < $partsStart),
        )]);
        $songs = array_filter($sections, static fn (ServiceSection $section): bool => $section->section_type === ServiceSectionType::Song && $section->start_time >= $partsEnd);
        $until = $songs === [] ? INF : min(array_map(static fn (ServiceSection $song): float => (float) $song->start_time, $songs));

        return array_values(array_filter($sections, static fn (ServiceSection $section): bool => in_array($section, $parts, true)
            || ((float) $section->start_time <= $until && (float) $section->end_time > $from)));
    }

    private function evidenceHash(?string $path): ?string
    {
        if ($path === null) {
            return null;
        }
        $disk = Storage::disk(ServiceArtifactDisk::for($path));
        if (! $disk->exists($path)) {
            return 'missing';
        }
        $raw = $disk->get($path);

        return is_string($raw) ? hash('sha256', $raw) : 'missing';
    }

    /**
     * Use timed words corroborated as speech only between identified parts of the same sermon.
     * Identified songs and other sections already cover their intentionally excluded content.
     *
     * @param  array<int, ServiceSection>  $sections
     * @param  list<ServiceSection>  $selected
     * @return list<array{start: float, end: float, text: string}>
     */
    private function uncoveredSpeech(MediaProcessingLog $log, array $sections, array $selected, int $sermonId, ?ChurchServiceTranscript $candidate = null): array
    {
        usort($selected, static fn (ServiceSection $a, ServiceSection $b): int => $a->start_time <=> $b->start_time);
        $gaps = [];
        foreach ($selected as $index => $section) {
            $next = $selected[$index + 1] ?? null;
            if ($next !== null && $section->end_time < $next->start_time
                && ($section->id === $sermonId || $this->continues($section, $sermonId))
                && ($next->id === $sermonId || $this->continues($next, $sermonId))) {
                $pair = app(CueSafeExtractionPlan::class)->forSpans($log, [
                    ['start_time' => (float) $section->start_time, 'end_time' => (float) $section->end_time],
                    ['start_time' => (float) $next->start_time, 'end_time' => (float) $next->end_time],
                ], transcript: $candidate)['segments'];
                if (count($pair) === 2) {
                    $gaps[] = [$pair[0]['end_time'], $pair[1]['start_time']];
                }
            }
        }
        if ($gaps === []) {
            return [];
        }
        $before = $gaps[0][0];
        $after = $gaps[count($gaps) - 1][1];
        $path = $log->serviceTranscriptPath();
        $timelinePath = $log->audio_timeline_path;
        if ($path === null && $timelinePath === null) {
            return [];
        }
        if ($path === null || $timelinePath === null) {
            return [['start' => $before, 'end' => $after, 'text' => 'Required coverage evidence is missing.']];
        }
        $transcriptDisk = Storage::disk(ServiceArtifactDisk::for($path));
        $timelineDisk = Storage::disk(ServiceArtifactDisk::for($timelinePath));
        if (! $transcriptDisk->exists($path) || ! $timelineDisk->exists($timelinePath)) {
            return [['start' => $before, 'end' => $after, 'text' => 'Required coverage evidence is missing.']];
        }
        $raw = $candidate === null ? $transcriptDisk->get($path) : CanonicalJson::encode($candidate->toArray());
        $audio = $timelineDisk->get($timelinePath);
        if (! is_string($raw) || ! is_string($audio)) {
            return [['start' => $before, 'end' => $after, 'text' => 'Required coverage evidence is missing.']];
        }
        $transcript = ChurchServiceTranscript::fromArray(json_decode($raw, true));
        $timeline = AudioTimeline::fromJson($audio);
        $uncovered = [];
        foreach ($transcript->cues as $cue) {
            $pieces = [];
            foreach ($gaps as [$from, $to]) {
                $start = max($from, $cue['start']);
                $end = min($to, $cue['end']);
                if ($end > $start) {
                    $pieces[] = [$start, $end];
                }
            }
            foreach ($sections as $section) {
                $remaining = [];
                foreach ($pieces as [$from, $to]) {
                    if ($section->end_time <= $from || $section->start_time >= $to) {
                        $remaining[] = [$from, $to];

                        continue;
                    }
                    if ($section->start_time > $from) {
                        $remaining[] = [$from, (float) $section->start_time];
                    }
                    if ($section->end_time < $to) {
                        $remaining[] = [(float) $section->end_time, $to];
                    }
                }
                $pieces = $remaining;
            }
            foreach ($pieces as [$from, $to]) {
                if ($timeline->speechShare($from, $to) > 0) {
                    $uncovered[] = ['start' => $from, 'end' => $to, 'text' => $cue['text']];
                }
            }
        }

        return $uncovered;
    }

    private function candidateEvidenceHash(MediaProcessingLog $log, ChurchServiceTranscript $candidate): string
    {
        $raw = $log->storedServiceTranscriptContents();
        if (is_string($raw) && CanonicalJson::hash(ChurchServiceTranscript::fromArray(json_decode($raw, true, flags: JSON_THROW_ON_ERROR))->toArray()) === CanonicalJson::hash($candidate->toArray())) {
            return hash('sha256', $raw);
        }

        return hash('sha256', CanonicalJson::encode($candidate->toArray()));
    }
}
