<?php

declare(strict_types=1);

namespace App\Services\ChurchService\SectionPublication;

use App\Data\ChurchServiceTranscript;
use App\Data\SuspectTranscriptBlock;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Exceptions\OutputPlanInvalid;
use App\Exceptions\OutputSpanCrossesHeldSection;
use App\Models\ServiceSection;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\SongEndOutro;
use App\Services\ChurchService\SongEndStems;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\RmsAnalysisService;
use App\Services\Media\Audio\SustainedSound;
use App\Support\PublicationCandidate;
use App\Support\ServiceArtifactDisk;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToReadFile;

/**
 * @phpstan-type PlannedEndStems array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}
 * @phpstan-type PublishedCutSelection array{status: string, cut: array{start_time: float, end_time: float, end_reason: string|null}|null, voice_removal_from?: float|null, stems?: PlannedEndStems|null}
 * @phpstan-type BoundaryEvidenceInputs array{
 *     transcript: ChurchServiceTranscript|null,
 *     transcript_input: array{path: string|null, status: string},
 *     rms_data: list<array{time: float, rms: float}>,
 *     rms_threshold: float|null,
 *     rms_input: array{path: string|null, status: string, sample_count: int, threshold: float|null},
 *     transcript_sha256: string|null,
 *     rms_sha256: string|null,
 *     loop_blocks: list<SuspectTranscriptBlock>
 * }
 * @phpstan-type BoundaryEvidencePayload array{
 *     version: int,
 *     candidate: array{kind: 'inclusive', start_time: float, end_time: float},
 *     published_cut: array{status: string, source: 'recorded_candidate'|'stored_bounds', start_time: float, end_time: float, end_reason: string|null, guard: string|null},
 *     action: 'retain_inclusive_candidate',
 *     inputs: array{
 *         service_transcript: array{path: string|null, status: string},
 *         rms_log: array{path: string|null, status: string, sample_count: int, threshold: float|null}
 *     },
 *     start_evidence: array<string, mixed>,
 *     end_evidence: array<string, mixed>,
 *     lyric_edges: list<array<string, mixed>>,
 *     looped_transcript: list<array<string, mixed>>,
 *     song_content: array<string, mixed>|null,
 *     song_music: array<string, mixed>|null,
 *     speech_under_loop: array<string, mixed>|null,
 *     song_ends: list<array<string, mixed>>,
 *     inputs_fingerprint: string,
 *     risks: list<array{kind: string, detail: string}>,
 *     decision: 'release_eligible'|'review'
 * }
 * @phpstan-type BoundaryEvidence array{
 *     version: int,
 *     candidate: array{kind: 'inclusive', start_time: float, end_time: float},
 *     published_cut: array{status: string, source: 'recorded_candidate'|'stored_bounds', start_time: float, end_time: float, end_reason: string|null, guard: string|null},
 *     action: 'retain_inclusive_candidate',
 *     inputs: array{
 *         service_transcript: array{path: string|null, status: string},
 *         rms_log: array{path: string|null, status: string, sample_count: int, threshold: float|null}
 *     },
 *     start_evidence: array<string, mixed>,
 *     end_evidence: array<string, mixed>,
 *     lyric_edges: list<array<string, mixed>>,
 *     looped_transcript: list<array<string, mixed>>,
 *     song_content: array<string, mixed>|null,
 *     speech_under_loop: array<string, mixed>|null,
 *     song_ends: list<array<string, mixed>>,
 *     inputs_fingerprint: string,
 *     risks: list<array{kind: string, detail: string}>,
 *     decision: 'release_eligible'|'review',
 *     recorded_at: string
 * }
 *
 * Records the timed evidence around an inclusive song candidate.
 *
 * This is deliberately an evidence and routing pass, not an interval cutter.
 * The service transcript supplies wordless gaps and the RMS log confirms that a
 * gap contains audio rather than silence or an unobservable scene change. A
 * corroborated gap near a candidate edge is enough to hold the inclusive clip
 * for review, but never changes the section's stored times.
 */
final class SongPublicationBoundaryEvidenceService
{
    public const METADATA_KEY = 'song_publication_boundary';

    /**
     * 2 (2026-09-15): records {@see SongLyricsOutsideSection} observations under `lyric_edges`.
     * 3 (2026-09-16): records {@see SongLoopedTranscript} observations under `looped_transcript`,
     * so a clip resting on a decode loop reaches a reviewer instead of publishing itself.
     * 4 (2026-09-16): a wordless gap inside a repetition block no longer counts as boundary
     * evidence, so a clip held for spoken framing the loop invented is released. This changes
     * what banked evidence says without changing what it was read from, which the fingerprint
     * cannot see — the version is the only thing that makes those rows stale.
     * 5 (2026-09-16): {@see SongLoopedTranscript} judges a loop by whether its phrase is in the
     * bound song's own lyrics rather than by how much of the section it covers. The fingerprint
     * catches sections with a bound song, whose lyrics it now hashes, but a section with none
     * keeps both its fingerprint and its evidence, so only the version reaches those.
     * 6 (2026-09-23): records {@see SongSectionWithoutSong} under `song_content`, so a short
     * section that only announces its song, or sings something else, reaches a reviewer.
     * 7 (2026-09-23): records {@see SongSpeechUnderLoop} under `speech_under_loop`, so a loop
     * that manufactured sung text over a prayer or talk reaches a reviewer.
     * 8 (2026-09-24): records {@see SongOpeningAndClosing} under `song_ends`, so a clip that
     * opens after its first verse or closes before its last, with the church still singing
     * beyond the edge, reaches a reviewer.
     * 9 (2026-10-24): {@see SongLyricsOutsideSection} holds a song's own opening sung after the
     * introduction up to the start by its loudness, not its pauses (1240, 1345), recorded under
     * each lyric edge's `sung_opening`.
     * 10 (2026-10-24): the clip is judged as it will be cut, from an operator's "start here" or
     * "end here" ({@see OutputEdgeAnswers}): 1240's correct cut was held for the sung opening its
     * answered start took in. Records {@see SongQuietIntroduction} under `quiet_introduction`.
     * 11 (2026-10-25): S8 keeps decode loops as observations, never clip-review risks;
     * S9 lowers the automatic duration floor to 55 seconds.
     * 12 (2026-10-31): records {@see SongSectionWithoutMusic} under `song_music`, so a clip the
     * classifier hears no music in (992 §163678, the words read before the song) reaches a reviewer.
     * 13 (2026-11-16): the trailing hold judges the cut that publishes (RA3 R1, plan §4.1d):
     * the recorded candidate's end, with reach tested against the stored end, recorded under
     * `published_cut`. Evidence banked under an earlier version is stale, and the backfill
     * re-assesses it. Only a recorded cut matching the current banked-evidence plan is accepted;
     * otherwise the stored-bounds judgement stands, with the selection status fingerprinted.
     * 14 (2026-12-15): a recorded cut with banked stems is judged by ear's proxies, talking left in the clip or
     * singing past the cut ({@see self::judgeOnStems()}), not by the last wordless gap. The stems are
     * fingerprinted, so evidence banked before them is stale.
     */
    public const VERSION = 14;

    /** The clip ends while the church is still singing (4652, heard 12-12). */
    public const SINGING_PAST_THE_CUT_KIND = 'song_cut_while_singing';

    private const LEADING_CUE_WINDOW_SECONDS = 5.0;

    private const STORED_END_REACH_TOLERANCE_SECONDS = 5.0;

    /**
     * Class B residue (plan row 3): a cut ending on the voice track's own talking can carry a short
     * spoken tail the cut-based judgement cannot see (94692), so the stored-bounds hold stays.
     * Delete this guard, and {@see self::judgeTrailing()}'s second judgement, when class B has its
     * own design or the plan records the class as settled.
     */
    private const GUARD_CLASS_B_VOICE_TRACK_TALKING = 'class_b_voice_track_talking';

    /**
     * Statuses that mean the storage layer itself failed rather than that the
     * artifact is genuinely absent. They are held for review just the same, but
     * they are named separately and logged, because a misconfigured disk or an
     * unmounted volume would otherwise convert a whole pass into a review
     * backlog with nothing recorded to say why.
     */
    private const STORAGE_ERROR_STATUSES = ['unavailable', 'threshold_unavailable'];

    public function __construct(
        private readonly RmsAnalysisService $rmsAnalysisService,
        private readonly SongLyricsOutsideSection $lyricsOutsideSection,
        private readonly SongLoopedTranscript $loopedTranscript,
        private readonly SongSectionWithoutSong $sectionWithoutSong,
        private readonly SongSectionWithoutMusic $sectionWithoutMusic,
        private readonly SongSpeechUnderLoop $speechUnderLoop,
        private readonly SongOpeningAndClosing $openingAndClosing,
        private readonly SongQuietIntroduction $quietIntroduction,
    ) {}

    /**
     * @return BoundaryEvidence
     */
    public function assess(ServiceSection $section): array
    {
        $recorded = $section;
        $section = $this->asCut($section);
        $start = (float) $section->start_time;
        $end = (float) $section->end_time;
        $inputs = $this->loadInputs($section);
        $selection = $this->publishedCut($recorded, $inputs);
        $publishedCut = $selection['cut'];

        // Read from the run's own metadata rather than the transcript artifact, so a screen
        // still speaks for the section when the file behind it can no longer be reached.
        $looped = $this->loopedTranscript->observe($section);

        if ($this->unavailableBoundaryInputs($inputs) !== []) {
            $storageError = $this->hasStorageError($inputs);

            if ($storageError) {
                Log::warning('Song boundary evidence could not be read from storage; holding the clip for review', [
                    'service_section_id' => $section->id,
                    'processing_id' => $section->processingLog->processing_id,
                    'service_transcript_status' => $inputs['transcript_input']['status'],
                    'rms_log_status' => $inputs['rms_input']['status'],
                    'missing_inputs' => $this->unavailableBoundaryInputs($inputs),
                ]);
            }

            $evidence = [
                'version' => self::VERSION,
                'candidate' => [
                    'kind' => 'inclusive',
                    'start_time' => $start,
                    'end_time' => $end,
                ],
                'published_cut' => $this->publishedCutEvidence($selection, $start, $end, null),
                'action' => 'retain_inclusive_candidate',
                'inputs' => [
                    'service_transcript' => $inputs['transcript_input'],
                    'rms_log' => $inputs['rms_input'],
                ],
                'start_evidence' => $this->unavailableBoundaryEvidence('start', $section, $inputs),
                'end_evidence' => $this->unavailableBoundaryEvidence('end', $section, $inputs),
                'lyric_edges' => [],
                'looped_transcript' => $looped,
                'song_content' => null,
                'song_music' => null,
                'speech_under_loop' => null,
                'song_ends' => [],
                'quiet_introduction' => null,
                'inputs_fingerprint' => $this->fingerprintOf($section, $inputs, $selection),
                'risks' => [
                    [
                        'kind' => $storageError
                            ? 'song_boundary_evidence_unreadable'
                            : 'song_boundary_evidence_unavailable',
                        'detail' => $this->unavailableBoundaryDetail($inputs, $storageError),
                    ],
                ],
                'decision' => 'review',
            ];

            return $this->withRecordedAt($section, $evidence);
        }

        $cues = $inputs['transcript'] instanceof ChurchServiceTranscript
            ? $this->sectionCues($inputs['transcript'], $start, $end)
            : [];
        $gaps = $this->wordlessGaps($cues, $start, $end);
        $risks = [];

        $startEvidence = $this->defaultBoundaryEvidence(
            side: 'start',
            section: $section,
            cues: $cues,
            inputs: $inputs,
        );
        $endEvidence = $this->defaultBoundaryEvidence(
            side: 'end',
            section: $section,
            cues: $cues,
            inputs: $inputs,
        );

        $leading = $this->leadingObservation($inputs, $cues, $gaps, $start);

        if ($leading !== null) {
            $startEvidence = $leading['evidence'];

            if ($leading['risk'] === true) {
                $risks[] = $leading['reason'];
            }
        }

        $heard = $this->judgeOnStems($selection);
        [$trailing, $guard] = $heard === null ? $this->judgeTrailing($inputs, $cues, $gaps, $end, $publishedCut) : [null, null];

        if ($heard !== null) {
            $endEvidence = $heard['evidence'];
            array_push($risks, ...$heard['risks']);
        } elseif ($trailing !== null) {
            $endEvidence = $trailing['evidence'];

            if ($trailing['risk'] === true) {
                $risks[] = $trailing['reason'];
            }
        }

        $sound = $inputs['rms_threshold'] === null ? null : SustainedSound::fromSamples($inputs['rms_data'], $inputs['rms_threshold']);
        $lyricEdges = $inputs['transcript'] instanceof ChurchServiceTranscript
            ? $this->lyricsOutsideSection->observe($section, $inputs['transcript'], $sound)
            : [];

        foreach ($lyricEdges as $lyricEdge) {
            if ($lyricEdge['risk']) {
                $risks[] = ['kind' => SongLyricsOutsideSection::RISK_KIND, 'detail' => $lyricEdge['detail']];
            }
        }

        $songContent = $inputs['transcript'] instanceof ChurchServiceTranscript
            ? $this->sectionWithoutSong->observe($section, $inputs['transcript'])
            : null;

        if (($songContent['risk'] ?? false) === true) {
            $risks[] = ['kind' => SongSectionWithoutSong::RISK_KIND, 'detail' => $songContent['detail']];
        }

        $timeline = $this->audioTimeline($section);
        $songMusic = $this->sectionWithoutMusic->observe($section, $timeline);

        if (($songMusic['risk'] ?? false) === true) {
            $risks[] = ['kind' => SongSectionWithoutMusic::RISK_KIND, 'detail' => $songMusic['detail']];
        }

        $speechUnderLoop = $this->speechUnderLoop->observe($section, $inputs['loop_blocks'], $sound);

        if (($speechUnderLoop['risk'] ?? false) === true) {
            $risks[] = ['kind' => SongSpeechUnderLoop::RISK_KIND, 'detail' => $speechUnderLoop['detail']];
        }

        $edgeSound = $inputs['rms_threshold'] === null
            ? null
            : SustainedSound::fromSamples($inputs['rms_data'], $inputs['rms_threshold'], SustainedSound::EDGE_WINDOW_BINS);
        $songEnds = $inputs['transcript'] instanceof ChurchServiceTranscript
            ? $this->openingAndClosing->observe($section, $inputs['transcript'], $edgeSound)
            : [];

        foreach ($songEnds as $songEnd) {
            if ($songEnd['risk']) {
                $risks[] = [
                    'kind' => $songEnd['edge'] === 'opening' ? SongOpeningAndClosing::OPENING_RISK_KIND : SongOpeningAndClosing::CLOSING_RISK_KIND,
                    'detail' => $songEnd['detail'],
                ];
            }
        }

        $quietIntroduction = $inputs['transcript'] instanceof ChurchServiceTranscript
            ? $this->quietIntroduction->observe($section, $inputs['transcript'], $timeline)
            : null;

        if (($quietIntroduction['risk'] ?? false) === true) {
            $risks[] = ['kind' => SongQuietIntroduction::RISK_KIND, 'detail' => $quietIntroduction['detail']];
        }

        return $this->withRecordedAt($section, [
            'version' => self::VERSION,
            'candidate' => [
                'kind' => 'inclusive',
                'start_time' => $start,
                'end_time' => $end,
            ],
            'published_cut' => $this->publishedCutEvidence($selection, $start, $end, $guard),
            'action' => 'retain_inclusive_candidate',
            'inputs' => [
                'service_transcript' => $inputs['transcript_input'],
                'rms_log' => $inputs['rms_input'],
            ],
            'start_evidence' => $startEvidence,
            'end_evidence' => $endEvidence,
            'lyric_edges' => $lyricEdges,
            'looped_transcript' => $looped,
            'song_content' => $songContent,
            'song_music' => $songMusic,
            'speech_under_loop' => $speechUnderLoop,
            'song_ends' => $songEnds,
            'quiet_introduction' => $quietIntroduction,
            'inputs_fingerprint' => $this->fingerprintOf($section, $inputs, $selection),
            'risks' => $risks,
            'decision' => $risks === [] ? 'release_eligible' : 'review',
        ]);
    }

    /**
     * A fingerprint of everything an assessment of this section reads, taken now.
     *
     * Bounds and version cannot see a transcript replaced under a banked clearance:
     * the version-2 backfill found 23 published clips newly held that way. Compare
     * this with the banked `inputs_fingerprint` to know the evidence is still current.
     */
    public function inputsFingerprint(ServiceSection $section): string
    {
        $recorded = $section;
        $section = $this->asCut($section);
        $inputs = $this->loadInputs($section);

        return $this->fingerprintOf($section, $inputs, $this->publishedCut($recorded, $inputs));
    }

    /**
     * The edges where {@see SongLyricsOutsideSection} finds the song's own lyrics sung outside
     * the span the section is given, judged over the run's sound as {@see self::assess()} judges
     * them. Null when the transcript or the sound cannot be read, so absence is never vouched for.
     *
     * The span is taken as given, not as cut, so a caller can test a span the section once had.
     *
     * @return list<string>|null The detail of each risky edge
     */
    public function lyricsOutsideRisks(ServiceSection $section): ?array
    {
        $inputs = $this->loadInputs($section);

        if (! $inputs['transcript'] instanceof ChurchServiceTranscript || $inputs['rms_threshold'] === null) {
            return null;
        }

        $sound = SustainedSound::fromSamples($inputs['rms_data'], $inputs['rms_threshold']);

        return array_values(array_map(
            static fn (array $edge): string => $edge['detail'],
            array_filter(
                $this->lyricsOutsideSection->observe($section, $inputs['transcript'], $sound),
                static fn (array $edge): bool => $edge['risk'],
            ),
        ));
    }

    /**
     * The section as its clip will be cut: an operator's "start here" or "end here" replaces the
     * stored bound, as the cut planner applies it after every edge rule. A copy, never saved.
     */
    private function asCut(ServiceSection $section): ServiceSection
    {
        $answers = OutputEdgeAnswers::recordsOf($section);

        if ($answers === []) {
            return $section;
        }

        $cut = clone $section;

        if (isset($answers['start'])) {
            $cut->start_time = $answers['start']['time'];
        }

        if (isset($answers['end'])) {
            $cut->end_time = $answers['end']['time'];
        }

        $cut->duration = max(0.0, (float) $cut->end_time - (float) $cut->start_time);

        return $cut;
    }

    private function audioTimeline(ServiceSection $section): ?AudioTimeline
    {
        $contents = $section->processingLog->storedAudioTimelineContents();

        if ($contents === null) {
            return null;
        }

        try {
            return AudioTimeline::fromJson($contents);
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    /**
     * @param  BoundaryEvidenceInputs  $inputs
     * @param  PublishedCutSelection  $selection
     */
    private function fingerprintOf(ServiceSection $section, array $inputs, array $selection): string
    {
        return hash('sha256', json_encode([
            'candidate' => [(float) $section->start_time, (float) $section->end_time],
            'published_cut' => $selection,
            'service_transcript' => [$inputs['transcript_input']['status'], $inputs['transcript_sha256']],
            'rms_log' => [$inputs['rms_input']['status'], $inputs['rms_sha256']],
            'lyric_inputs' => $this->lyricsOutsideSection->inputs($section),
            'looped_inputs' => $this->loopedTranscript->inputs($section),
            'verse_inputs' => $this->openingAndClosing->inputs($section),
            'policy' => config('media-processing.section_publishing.song_boundary', []),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  BoundaryEvidenceInputs  $inputs
     * @return list<string>
     */
    private function unavailableBoundaryInputs(array $inputs): array
    {
        $unavailable = [];

        if ($inputs['transcript_input']['status'] !== 'available') {
            $unavailable[] = 'service transcript ('.$inputs['transcript_input']['status'].')';
        }

        if ($inputs['rms_input']['status'] !== 'available') {
            $unavailable[] = 'RMS log ('.$inputs['rms_input']['status'].')';
        }

        return $unavailable;
    }

    /**
     * @param  BoundaryEvidenceInputs  $inputs
     */
    private function hasStorageError(array $inputs): bool
    {
        return in_array($inputs['transcript_input']['status'], self::STORAGE_ERROR_STATUSES, true)
            || in_array($inputs['rms_input']['status'], self::STORAGE_ERROR_STATUSES, true);
    }

    /**
     * @param  BoundaryEvidenceInputs  $inputs
     * @return array<string, mixed>
     */
    private function unavailableBoundaryEvidence(string $side, ServiceSection $section, array $inputs): array
    {
        return [
            'decision' => 'review',
            'basis' => 'boundary_evidence_unavailable',
            'side' => $side,
            'candidate_time' => $side === 'start' ? (float) $section->start_time : (float) $section->end_time,
            'transcript_status' => $inputs['transcript_input']['status'],
            'rms_status' => $inputs['rms_input']['status'],
            'missing_inputs' => $this->unavailableBoundaryInputs($inputs),
            'storage_error' => $this->hasStorageError($inputs),
            'method' => 'positive_start_end_evidence_required',
        ];
    }

    /**
     * @param  BoundaryEvidenceInputs  $inputs
     */
    private function unavailableBoundaryDetail(array $inputs, bool $storageError = false): string
    {
        $lead = $storageError
            ? 'Boundary evidence could not be read from storage, so release eligibility cannot be established'
            : 'Positive transcript and RMS evidence is required at both candidate boundaries';

        return $lead.'; unavailable inputs: '.implode(', ', $this->unavailableBoundaryInputs($inputs)).'.';
    }

    /**
     * @param  BoundaryEvidencePayload  $evidence
     * @return BoundaryEvidence
     */
    private function withRecordedAt(ServiceSection $section, array $evidence): array
    {
        $recordedAt = null;
        $existing = $section->metadata?->toArray()[self::METADATA_KEY] ?? null;

        if (is_array($existing)) {
            $existingRecordedAt = $existing['recorded_at'] ?? null;
            unset($existing['recorded_at']);

            if ($existing == $evidence && is_string($existingRecordedAt) && $existingRecordedAt !== '') {
                $recordedAt = $existingRecordedAt;
            }
        }

        $evidence['recorded_at'] = $recordedAt ?? now()->toIso8601String();

        return $evidence;
    }

    /**
     * @return array{
     *     transcript: ChurchServiceTranscript|null,
     *     transcript_input: array{path: string|null, status: string},
     *     rms_data: list<array{time: float, rms: float}>,
     *     rms_threshold: float|null,
     *     rms_input: array{path: string|null, status: string, sample_count: int, threshold: float|null},
     *     transcript_sha256: string|null,
     *     rms_sha256: string|null,
     *     loop_blocks: list<SuspectTranscriptBlock>
     * }
     */
    private function loadInputs(ServiceSection $section): array
    {
        $processingLog = $section->processingLog;
        $transcriptPath = $processingLog->serviceTranscriptPath();
        $transcript = null;
        $transcriptSha256 = null;
        $transcriptStatus = $transcriptPath === null ? 'not_recorded' : 'missing';

        if ($transcriptPath !== null) {
            try {
                $disk = ServiceArtifactDisk::for($transcriptPath);

                if (Storage::disk($disk)->exists($transcriptPath)) {
                    $transcriptContent = (string) Storage::disk($disk)->get($transcriptPath);
                    $transcriptSha256 = hash('sha256', $transcriptContent);
                    $decoded = json_decode(
                        $transcriptContent,
                        true,
                        512,
                        JSON_THROW_ON_ERROR,
                    );
                    $transcript = ChurchServiceTranscript::fromArray($decoded);
                    $transcriptStatus = $transcript->isEmpty() ? 'empty' : 'available';
                }
            } catch (\Throwable) {
                $transcript = null;
                $transcriptStatus = 'unavailable';
            }
        }

        $rmsPath = is_string($processingLog->rms_log_path) && $processingLog->rms_log_path !== ''
            ? $processingLog->rms_log_path
            : null;
        $rmsData = [];
        $rmsThreshold = null;
        $rmsSha256 = null;
        $rmsStatus = $rmsPath === null ? 'not_recorded' : 'missing';

        if ($rmsPath !== null) {
            try {
                $disk = ServiceArtifactDisk::for($rmsPath);

                if (Storage::disk($disk)->exists($rmsPath)) {
                    $rmsContent = (string) Storage::disk($disk)->get($rmsPath);
                    $rmsSha256 = hash('sha256', $rmsContent);
                    $rmsData = $this->rmsAnalysisService->extractRmsData($rmsContent);

                    if ($rmsData === []) {
                        $rmsStatus = 'empty';
                    } else {
                        try {
                            $rmsThreshold = (float) $this->rmsAnalysisService->determineThreshold($rmsContent)['threshold'];
                            $rmsStatus = 'available';
                        } catch (\Throwable) {
                            $rmsStatus = 'threshold_unavailable';
                        }
                    }
                }
            } catch (\Throwable) {
                $rmsData = [];
                $rmsThreshold = null;
                $rmsStatus = 'unavailable';
            }
        }

        return [
            'transcript' => $transcript,
            'transcript_input' => [
                'path' => $transcriptPath,
                'status' => $transcriptStatus,
            ],
            'rms_data' => $rmsData,
            'rms_threshold' => $rmsThreshold,
            'rms_input' => [
                'path' => $rmsPath,
                'status' => $rmsStatus,
                'sample_count' => count($rmsData),
                'threshold' => $rmsThreshold,
            ],
            'transcript_sha256' => $transcriptSha256,
            'rms_sha256' => $rmsSha256,
            // Read from the run's metadata, so they are available even when the transcript
            // artifact above could not be reached.
            'loop_blocks' => $this->loopedTranscript->blocksFor($section),
        ];
    }

    /**
     * @return list<array{start: float, end: float, text: string}>
     */
    private function sectionCues(ChurchServiceTranscript $transcript, float $start, float $end): array
    {
        return array_values(array_filter(
            $transcript->cues,
            static fn (array $cue): bool => $cue['end'] > $start && $cue['start'] < $end,
        ));
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return list<array{
     *     start_time: float,
     *     end_time: float,
     *     duration: float,
     *     previous_index: int,
     *     next_index: int,
     *     previous_cue_end: float,
     *     next_cue_start: float
     * }>
     */
    private function wordlessGaps(array $cues, float $start, float $end): array
    {
        $minimumGap = (float) config(
            'media-processing.section_publishing.song_boundary.minimum_wordless_gap_seconds',
            3,
        );
        $gaps = [];

        for ($index = 0; $index < count($cues) - 1; $index++) {
            $previousEnd = max($start, $cues[$index]['end']);
            $nextStart = min($end, $cues[$index + 1]['start']);
            $duration = $nextStart - $previousEnd;

            if ($duration < $minimumGap) {
                continue;
            }

            $gaps[] = [
                'start_time' => $previousEnd,
                'end_time' => $nextStart,
                'duration' => $duration,
                'previous_index' => $index,
                'next_index' => $index + 1,
                'previous_cue_end' => $cues[$index]['end'],
                'next_cue_start' => $cues[$index + 1]['start'],
            ];
        }

        return $gaps;
    }

    /**
     * @param  BoundaryEvidenceInputs  $inputs
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{
     *     start_time: float,
     *     end_time: float,
     *     duration: float,
     *     previous_index: int,
     *     next_index: int,
     *     previous_cue_end: float,
     *     next_cue_start: float
     * }>  $gaps
     * @return array{risk: bool, evidence: array<string, mixed>, reason: array{kind: string, detail: string}}|null
     */
    private function leadingObservation(array $inputs, array $cues, array $gaps, float $start): ?array
    {
        if ($cues === [] || $gaps === [] || $cues[0]['start'] > $start + self::LEADING_CUE_WINDOW_SECONDS) {
            return null;
        }

        $gap = $gaps[0];
        $rms = $this->rmsEvidence($inputs, $gap['start_time'], $gap['end_time']);
        $baseEvidence = [
            'basis' => 'timed_transcript_wordless_gap',
            'candidate_start_time' => $start,
            'first_cue_start_time' => $cues[0]['start'],
            'gap' => $gap,
            'rms' => $rms,
        ];

        if ($this->gapIsUnobservable($inputs['transcript'], $gap['start_time'], $gap['end_time'])) {
            return [
                'risk' => false,
                'evidence' => [
                    ...$baseEvidence,
                    'decision' => 'keep_inclusive',
                    'basis' => 'unobservable_gap',
                ],
                'reason' => [
                    'kind' => 'song_boundary_unobservable_gap',
                    'detail' => 'The first transcript gap overlaps an unobservable window, so it is not treated as evidence for a song boundary.',
                ],
            ];
        }

        if ($this->gapIsLooped($inputs['loop_blocks'], $gap['start_time'], $gap['end_time'])) {
            return [
                'risk' => false,
                'evidence' => [
                    ...$baseEvidence,
                    'decision' => 'keep_inclusive',
                    'basis' => 'looped_gap',
                ],
                'reason' => [
                    'kind' => 'song_boundary_looped_gap',
                    'detail' => 'The first transcript gap falls inside a repetition block, so the cues around it are not a record of what was said and the gap is not treated as evidence for a song boundary.',
                ],
            ];
        }

        if ($rms['status'] !== 'audio_present') {
            return [
                'risk' => false,
                'evidence' => [
                    ...$baseEvidence,
                    'decision' => 'keep_inclusive',
                    'basis' => 'transcript_gap_without_rms_corroboration',
                ],
                'reason' => [
                    'kind' => 'song_boundary_without_rms_corroboration',
                    'detail' => 'A transcript gap was observed, but the RMS log does not independently corroborate audio in it.',
                ],
            ];
        }

        $gapOffset = $gap['start_time'] - $start;
        $minimum = (float) config(
            'media-processing.section_publishing.song_boundary.min_spoken_framing_seconds',
            3,
        );

        if ($minimum > 0.0 && $gapOffset < $minimum) {
            return [
                'risk' => false,
                'evidence' => [
                    ...$baseEvidence,
                    'decision' => 'keep_inclusive',
                    'basis' => 'spoken_framing_below_floor',
                    'gap_offset_seconds' => $gapOffset,
                    'minimum_spoken_framing_seconds' => $minimum,
                ],
                'reason' => [
                    'kind' => 'song_boundary_spoken_framing_below_floor',
                    'detail' => sprintf(
                        'The first audio-backed wordless gap begins %.1fs into the candidate, below the %.1fs framing floor; too short to be an introduction, so the inclusive clip is not held.',
                        $gapOffset,
                        $minimum,
                    ),
                ],
            ];
        }

        // Speech that opens a clip never holds it (ruled 2026-10-10): of twelve held clips sampled across
        // 24–230 s of opening, none held anything that should not be there. Since 2026-12-24 a new cut starts
        // at the music, so this is a clip cut before then, or a sentence that runs on over the introduction.
        return [
            'risk' => false,
            'evidence' => [
                ...$baseEvidence,
                'decision' => 'keep_inclusive',
                'basis' => 'spoken_introduction',
                'gap_offset_seconds' => $gapOffset,
            ],
            'reason' => [
                'kind' => 'song_boundary_spoken_introduction',
                'detail' => sprintf(
                    'Speech opens the candidate and the first audio-backed wordless gap begins %.1fs in; a spoken introduction may be in the clip, so the inclusive clip is not held.',
                    $gapOffset,
                ),
            ],
        ];
    }

    /**
     * A signature binds stored bounds/settings, not planner code or evidence. Accept only a cut
     * the current planner would produce from banked evidence. forSection() reads that evidence;
     * it never prepares decodes, asks a model, extracts media or persists its result.
     *
     * @param  BoundaryEvidenceInputs  $inputs
     * @return PublishedCutSelection
     */
    private function publishedCut(ServiceSection $section, array $inputs): array
    {
        $candidate = $section->metadata?->raw['publication_candidate_extraction'] ?? null;
        if (! is_array($candidate)) {
            return ['status' => 'not_recorded', 'cut' => null];
        }
        if (($candidate['media_signature'] ?? null) !== $section->mediaSignature()) {
            return ['status' => 'signature_mismatch', 'cut' => null];
        }
        $segments = PublicationCandidate::canonicalSegments($candidate['segments'] ?? null);
        if ($segments === [] || array_any($segments, static fn (array $span): bool => ! is_finite($span['start_time'])
            || ! is_finite($span['end_time']) || $span['end_time'] <= $span['start_time'])) {
            return ['status' => 'invalid_candidate', 'cut' => null];
        }
        if ($inputs['transcript_input']['status'] !== 'available') {
            return ['status' => 'plan_unavailable', 'cut' => null];
        }

        try {
            $planned = app(CueSafeExtractionPlan::class)->forSection($section);
        } catch (OutputEdgeTimingsMissing|OutputPlanInvalid|OutputSpanCrossesHeldSection|UnableToReadFile|\JsonException|\UnexpectedValueException) {
            return ['status' => 'plan_unavailable', 'cut' => null];
        } catch (\RuntimeException $exception) {
            // The planner's two untyped evidence failures predate OutputEdgeTimingsMissing.
            // Other runtime failures must reach the caller, as they do in candidate preparation.
            if ($exception->getMessage() !== 'The transcript required for cue-safe cuts could not be read.'
                && ! str_starts_with($exception->getMessage(), 'edge_word_timings_invalid:')) {
                throw $exception;
            }

            return ['status' => 'plan_unavailable', 'cut' => null];
        }

        if (CueSafeExtractionPlan::unresolvedEdges($planned['cue_edge_widening']) !== []
            || CueSafeExtractionPlan::refusedOperatorEdges($planned['cue_edge_widening']) !== []) {
            return ['status' => 'plan_unavailable', 'cut' => null];
        }

        $reason = PublicationCandidate::finalEndReason($candidate);
        if (! PublicationCandidate::sameMediaPlan($candidate, $planned) || $reason !== PublicationCandidate::finalEndReason($planned)) {
            return ['status' => 'stale_plan', 'cut' => null];
        }

        $removalFrom = $planned['audio_voice_removal']['from'] ?? null;

        return ['status' => 'used', 'cut' => [
            'start_time' => $segments[0]['start_time'],
            'end_time' => $segments[array_key_last($segments)]['end_time'],
            'end_reason' => $reason,
        ], 'voice_removal_from' => is_numeric($removalFrom) ? (float) $removalFrom : null,
            'stems' => $reason === EdgeReason::SongEndVoiceTrackTalking->value
                ? null
                : app(SongEndStems::class)->forPlannedEnd($section->processingLog, $planned['cue_edge_widening'])];
    }

    /**
     * @param  PublishedCutSelection  $selection
     * @return array{status: string, source: 'recorded_candidate'|'stored_bounds', start_time: float, end_time: float, end_reason: string|null, guard: string|null}
     */
    private function publishedCutEvidence(array $selection, float $start, float $end, ?string $guard): array
    {
        $cut = $selection['cut'];

        return ['status' => $selection['status'], ...($cut === null
            ? ['source' => 'stored_bounds', 'start_time' => $start, 'end_time' => $end, 'end_reason' => null, 'guard' => $guard]
            : ['source' => 'recorded_candidate', ...$cut, 'guard' => $guard])];
    }

    /**
     * The clip's end as it is heard (journey 4 step 5, decided 12-15): judged on the separation banked for the
     * planned cut, it is held when talking comes back before any voice removal starts
     * ({@see SongEndOutro::talkingInTheClip()}) or the singing carries on past the cut
     * ({@see SongEndOutro::singingPastTheCut()}). This replaces the last-wordless-gap rule, which fired on the pause
     * between a hymn's verses: 12 of the 20 ends it held were heard right on 12-12. Replayed over 352 planned ends and
     * the rulings register it releases no end heard to need something it would have held for.
     *
     * Null, leaving the transcript rule to judge, without a recorded cut the current plan produces, without banked
     * stems, or on the voice track's own talking, whose class B guard stands.
     *
     * @param  PublishedCutSelection  $selection
     * @return array{evidence: array<string, mixed>, risks: list<array{kind: string, detail: string}>}|null
     */
    private function judgeOnStems(array $selection): ?array
    {
        $cut = $selection['cut'];
        $stems = $selection['stems'] ?? null;
        if ($cut === null || $stems === null || $cut['end_reason'] === EdgeReason::SongEndVoiceTrackTalking->value) {
            return null;
        }

        $outro = app(SongEndOutro::class);
        $removalFrom = $selection['voice_removal_from'] ?? null;
        $talking = $outro->talkingInTheClip($stems, $cut['end_time'], $removalFrom);
        $singing = $outro->singingPastTheCut($stems, $cut['end_time']);
        $risks = [];
        if ($talking !== null) {
            $risks[] = ['kind' => 'song_boundary_trailing_content', 'detail' => sprintf(
                'Talking comes back at %.2fs, before the clip ends at %.2fs%s; the clip is held for review.',
                $talking, $cut['end_time'], $removalFrom === null ? ' with nothing taking it out' : sprintf(' and before the voice is taken out from %.2fs', $removalFrom),
            )];
        }
        if ($singing >= SongEndOutro::SINGING_PAST_THE_CUT) {
            $risks[] = ['kind' => self::SINGING_PAST_THE_CUT_KIND, 'detail' => sprintf(
                'The singing carries on for %.1fs past the cut at %.2fs; the clip may end before the song does.',
                $singing, $cut['end_time'],
            )];
        }

        return ['evidence' => [
            'basis' => 'separated_stems_at_the_planned_cut',
            'candidate_end_time' => $cut['end_time'],
            'voice_removal_from' => $removalFrom,
            'talking_from' => $talking,
            'singing_past_the_cut_seconds' => $singing,
            'decision' => $risks === [] ? 'keep_inclusive' : 'review',
        ], 'risks' => $risks];
    }

    /**
     * The trailing observation on the clip that publishes: gaps and tail measured to the recorded
     * cut's end, reach tested against the stored end. With no recorded cut it is the stored-bounds
     * judgement. A cut ending on the voice track's own talking is also judged on the stored bounds,
     * and holds if either does ({@see self::GUARD_CLASS_B_VOICE_TRACK_TALKING}).
     *
     * @param  BoundaryEvidenceInputs  $inputs
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{
     *     start_time: float,
     *     end_time: float,
     *     duration: float,
     *     previous_index: int,
     *     next_index: int,
     *     previous_cue_end: float,
     *     next_cue_start: float
     * }>  $gaps
     * @param  array{start_time: float, end_time: float, end_reason: string|null}|null  $cut
     * @return array{0: array{risk: bool, evidence: array<string, mixed>, reason: array{kind: string, detail: string}}|null, 1: string|null}
     */
    private function judgeTrailing(array $inputs, array $cues, array $gaps, float $end, ?array $cut): array
    {
        $stored = $this->trailingObservation($inputs, $cues, $gaps, $end, $end);

        if ($cut === null) {
            return [$stored, null];
        }

        $cutCues = $inputs['transcript'] instanceof ChurchServiceTranscript
            ? $this->sectionCues($inputs['transcript'], $cut['start_time'], $cut['end_time'])
            : [];
        $cutGaps = $this->wordlessGaps($cutCues, $cut['start_time'], $cut['end_time']);
        $published = $this->trailingObservation($inputs, $cutCues, $cutGaps, $cut['end_time'], $end);

        if ($cut['end_reason'] === EdgeReason::SongEndVoiceTrackTalking->value && ($stored['risk'] ?? false) === true) {
            return [($published['risk'] ?? false) === true ? $published : $stored, self::GUARD_CLASS_B_VOICE_TRACK_TALKING];
        }

        return [$published, null];
    }

    /**
     * @param  BoundaryEvidenceInputs  $inputs
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{
     *     start_time: float,
     *     end_time: float,
     *     duration: float,
     *     previous_index: int,
     *     next_index: int,
     *     previous_cue_end: float,
     *     next_cue_start: float
     * }>  $gaps
     * @param  float  $reachEnd  the stored end the transcript was segmented against, which the reach test uses
     * @return array{risk: bool, evidence: array<string, mixed>, reason: array{kind: string, detail: string}}|null
     */
    private function trailingObservation(array $inputs, array $cues, array $gaps, float $end, float $reachEnd): ?array
    {
        if (count($cues) < 2 || $gaps === []) {
            return null;
        }

        $tailWindow = (float) config(
            'media-processing.section_publishing.song_boundary.trailing_evidence_window_seconds',
            60,
        );
        $minimumTrailingContent = (float) config(
            'media-processing.section_publishing.song_boundary.minimum_trailing_content_seconds',
            10,
        );

        if ($tailWindow <= 0.0) {
            return null;
        }

        $lastCue = $cues[count($cues) - 1];

        // Without timed content reaching the candidate's edge there is no tail
        // to judge, only a candidate that stops before its recorded end.
        if ($lastCue['end'] < $reachEnd - self::STORED_END_REACH_TOLERANCE_SECONDS) {
            return null;
        }

        /**
         * Take the last wordless gap inside the tail window, whatever cue
         * follows it.
         *
         * Requiring the gap to sit immediately before the *final* cue only ever
         * matched a tail transcribed as one cue. A benediction arrives as
         * several, so the case this exists to catch -- roughly 27 seconds of
         * speech after the singing -- matched nothing at all. Taking the last
         * qualifying gap also measures the tail conservatively: an internal
         * pause inside the tail shortens the measured span, which errs towards
         * keeping the clip inclusive rather than towards a review hold.
         */
        $gap = null;

        foreach (array_reverse($gaps) as $candidateGap) {
            if ($candidateGap['end_time'] < $end - $tailWindow) {
                break;
            }

            $gap = $candidateGap;

            break;
        }

        if ($gap === null) {
            return null;
        }

        /**
         * Measure the trailing span -- the end of the gap to the end of the
         * candidate -- not the final cue's own length. A closing cue of four
         * seconds at the end of a 27-second tail is still a 27-second tail.
         */
        $trailingContentSeconds = $end - $gap['end_time'];

        if ($trailingContentSeconds < $minimumTrailingContent) {
            return null;
        }

        $rms = $this->rmsEvidence($inputs, $gap['start_time'], $gap['end_time']);
        $baseEvidence = [
            'basis' => 'timed_transcript_wordless_gap_before_final_cue',
            'candidate_end_time' => $end,
            'final_cue' => [
                'start' => $lastCue['start'],
                'end' => $lastCue['end'],
                'duration' => $lastCue['end'] - $lastCue['start'],
            ],
            'trailing_content_seconds' => $trailingContentSeconds,
            'gap' => $gap,
            'rms' => $rms,
        ];

        if ($this->gapIsUnobservable($inputs['transcript'], $gap['start_time'], $gap['end_time'])) {
            return [
                'risk' => false,
                'evidence' => [
                    ...$baseEvidence,
                    'decision' => 'keep_inclusive',
                    'basis' => 'unobservable_gap',
                ],
                'reason' => [
                    'kind' => 'song_boundary_unobservable_gap',
                    'detail' => 'The final transcript gap overlaps an unobservable window, so it is not treated as evidence of following content.',
                ],
            ];
        }

        if ($this->gapIsLooped($inputs['loop_blocks'], $gap['start_time'], $gap['end_time'])) {
            return [
                'risk' => false,
                'evidence' => [
                    ...$baseEvidence,
                    'decision' => 'keep_inclusive',
                    'basis' => 'looped_gap',
                ],
                'reason' => [
                    'kind' => 'song_boundary_looped_gap',
                    'detail' => 'The final transcript gap falls inside a repetition block, so the cues around it are not a record of what was said and the gap is not treated as evidence of following content.',
                ],
            ];
        }

        if ($rms['status'] !== 'audio_present') {
            return [
                'risk' => false,
                'evidence' => [
                    ...$baseEvidence,
                    'decision' => 'keep_inclusive',
                    'basis' => 'transcript_gap_without_rms_corroboration',
                ],
                'reason' => [
                    'kind' => 'song_boundary_without_rms_corroboration',
                    'detail' => 'A final transcript gap was observed, but the RMS log does not independently corroborate audio in it.',
                ],
            ];
        }

        return [
            'risk' => true,
            'evidence' => [
                ...$baseEvidence,
                'decision' => 'review',
                'tail_window_seconds' => $tailWindow,
                'minimum_trailing_content_seconds' => $minimumTrailingContent,
            ],
            'reason' => [
                'kind' => 'song_boundary_trailing_content',
                'detail' => sprintf(
                    'Timed transcript and RMS evidence show a final audio-backed wordless gap followed by %.1fs of timed content at the candidate edge; the inclusive clip is held for review.',
                    $trailingContentSeconds,
                ),
            ],
        ];
    }

    /**
     * @param  array{
     *     rms_data: list<array{time: float, rms: float}>,
     *     rms_threshold: float|null
     * }  $inputs
     * @return array{status: string, sample_count: int, active_sample_count: int, active_ratio: float, threshold: float|null, peak_rms: float|null}
     */
    private function rmsEvidence(array $inputs, float $start, float $end): array
    {
        $threshold = $inputs['rms_threshold'];

        if ($threshold === null) {
            return [
                'status' => 'unavailable',
                'sample_count' => 0,
                'active_sample_count' => 0,
                'active_ratio' => 0.0,
                'threshold' => null,
                'peak_rms' => null,
            ];
        }

        $samples = array_values(array_filter(
            $inputs['rms_data'],
            static fn (array $sample): bool => $sample['time'] >= $start
                && $sample['time'] <= $end
                && $sample['rms'] > -999.0,
        ));

        if ($samples === []) {
            return [
                'status' => 'no_samples',
                'sample_count' => 0,
                'active_sample_count' => 0,
                'active_ratio' => 0.0,
                'threshold' => $threshold,
                'peak_rms' => null,
            ];
        }

        $activeSamples = array_filter(
            $samples,
            static fn (array $sample): bool => $sample['rms'] > $threshold,
        );
        $activeRatio = count($activeSamples) / count($samples);
        $minimumActiveRatio = max(0.0, min(1.0, (float) config(
            'media-processing.section_publishing.song_boundary.minimum_rms_active_ratio',
            0.25,
        )));

        return [
            'status' => $activeRatio >= $minimumActiveRatio ? 'audio_present' : 'quiet',
            'sample_count' => count($samples),
            'active_sample_count' => count($activeSamples),
            'active_ratio' => round($activeRatio, 3),
            'threshold' => $threshold,
            'peak_rms' => round(max(array_column($samples, 'rms')), 1),
        ];
    }

    /**
     * @param  BoundaryEvidenceInputs  $inputs
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array<string, mixed>
     */
    private function defaultBoundaryEvidence(string $side, ServiceSection $section, array $cues, array $inputs): array
    {
        return [
            'decision' => 'keep_inclusive',
            'basis' => 'inclusive_candidate',
            'side' => $side,
            'candidate_time' => $side === 'start' ? (float) $section->start_time : (float) $section->end_time,
            'transcript_status' => $inputs['transcript_input']['status'],
            'rms_status' => $inputs['rms_input']['status'],
            'timed_cues_in_candidate' => count($cues),
            'method' => 'no_recut_before_bulk',
        ];
    }

    /**
     * Whether a repetition block covers this gap.
     *
     * A wordless gap is evidence only because the cues around it are a record of what was said.
     * Inside a loop they are not: the decode repeated a phrase the audio did not produce, so the
     * silence it leaves between two of those cues says nothing about whether the singing had
     * started or stopped. The same reasoning as {@see self::gapIsUnobservable()}, reached by a
     * different route — there the transcript never saw the stretch, here it misreports it.
     *
     * @param  list<SuspectTranscriptBlock>  $blocks
     */
    private function gapIsLooped(array $blocks, float $start, float $end): bool
    {
        foreach ($blocks as $block) {
            if ($block->overlaps($start, $end)) {
                return true;
            }
        }

        return false;
    }

    private function gapIsUnobservable(?ChurchServiceTranscript $transcript, float $start, float $end): bool
    {
        if (! $transcript instanceof ChurchServiceTranscript) {
            return false;
        }

        foreach ($transcript->unobservableWindows as $window) {
            if ($window['end'] > $start && $window['start'] < $end) {
                return true;
            }
        }

        return false;
    }
}
