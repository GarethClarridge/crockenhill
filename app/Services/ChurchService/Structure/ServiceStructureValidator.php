<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

use App\Data\ServiceStructure;
use App\Data\ServiceStructureSection;
use App\Enums\ServiceSectionType;
use App\Jobs\DetectServiceStructure;
use App\Services\ChurchService\ChurchServiceSongLinker;
use App\Services\Song\SongCatalogueNaming;
use App\Support\SectionReviewFlagPolicy;
use App\Support\SermonAutoExtractionPolicy;
use App\Support\ServiceSectionConfidence;

/**
 * The deterministic gate between LLM structure proposals and persistence.
 *
 * Hard failures route the run to manual review; soft failures annotate
 * individual sections with review flags and let the run continue. No LLM
 * output reaches ServiceSectionSyncService::sync() without passing this.
 */
class ServiceStructureValidator
{
    public const FLAG_LOW_CONFIDENCE = 'structure_low_confidence';

    public const FLAG_MICRO_SECTION = 'structure_micro_section';

    /**
     * A section longer than its type can plausibly be.
     *
     * The twin of {@see self::FLAG_MICRO_SECTION}, and it exists because the
     * detector's confidence is a judgement about how it *typed* a section, not
     * about how much evidence underwrites the span it claimed. Section 1977
     * (sermon 1043, 2024-12-29) claimed 29.5 minutes as one song on the strength
     * of a 30-second spoken announcement — "let's stand and sing", then nothing —
     * and scored itself 0.94 with no review flag at all. Section 3437 repeats it
     * at 7.1 minutes and 0.97, its only flag one the policy always demotes.
     *
     * Blindness alone cannot catch these: a genuine four-minute hymn is also
     * ~95% unobserved, because sung words are not speech. What separates them is
     * that the claimed length is impossible for the type.
     */
    public const FLAG_MACRO_SECTION = 'structure_macro_section';

    /**
     * The longest a section of each type can plausibly run, in seconds.
     *
     * Only types with a fixed ceiling appear; a sermon's is configured, and read by
     * {@see self::plausibleMaximumSeconds()}. Six minutes for a song is the
     * operator's own figure, and the corpus agrees emphatically: of 1,078 song
     * sections across the 406 completed operation-4 runs, **1,049 (97.3%) are
     * inside it**, and the whole tail beyond is 20 between six and ten minutes,
     * six to fifteen, two to twenty and one at 29.5.
     *
     * Deliberately not config-backed. This is domain knowledge about what a sung
     * item is, not an operator tunable, and the existing
     * `SERVICE_STRUCTURE_MIN_SECTION` seam has no counterpart worth adding.
     *
     * `other` is the obvious next candidate — it reaches 3,021 seconds against a
     * 145-second mean — but it is a catch-all with no established ceiling, so
     * inventing one here would manufacture review rather than measure it.
     *
     * @var array<string, float>
     */
    private const PLAUSIBLE_MAXIMUM_SECONDS = [
        'song' => 360.0,
    ];

    public const FLAG_BENEDICTION_SUSPECT = 'structure_benediction_suspect';

    public const FLAG_OOS_CROSS_TYPE_INVERSION = 'structure_oos_cross_type_inversion';

    /**
     * The detector declined to type a section whose claimed OoS item names one.
     *
     * Deliberately absent from {@see self::REANNOTATED_FLAGS}, like the two
     * inversion flags it sits beside: those are computed against the OoS items a
     * run claimed at detection time, and a later re-annotation would be judging
     * them against whatever items the service holds now.
     */
    public const FLAG_OOS_TYPE_UNRESOLVED = 'structure_oos_type_unresolved';

    /**
     * Two sections claim one order-of-service item that is not a performed piece: a slide deck
     * shown through the reading and the sermon (974), a "Reading" placeholder (942). Such an
     * item can describe more than one section, so this is a flag; a song or any other typed item
     * claimed twice still fails hard, since song identity flows through the item (operator,
     * 2026-10-14). Left out of {@see self::REANNOTATED_FLAGS} like the inversion flags beside it.
     */
    public const FLAG_OOS_SHARED_ITEM = 'structure_oos_shared_item';

    /**
     * A section claims an OoS item printed *before* one an earlier section
     * already claimed, within the same OpenLP item type.
     *
     * This was a hard failure on the premise that only a same-type inversion
     * could mean the detector had swapped two sections. The 2023-08-20 corpus
     * run disproved it: the transcript has the service leader announcing the
     * deviation out loud ("It's not in the book", "Not that song — we're going
     * to sing that"), and the detector's claims matched the sung lyrics. Songs
     * really are performed out of printed order here — 2 of 35 services with
     * two or more persisted song claims (6%) already show it, against 42% for
     * the cross-type inversion that has always been tolerated.
     *
     * So it is a flag, not a blocker. Unlike {@see self::FLAG_OOS_CROSS_TYPE_INVERSION}
     * it is NOT demoted in {@see SectionReviewFlagPolicy}: at 6% it is
     * both rare enough to review and the stronger of the two signals. It does not
     * block sermon auto-extraction — an ordering flag says nothing about boundaries.
     */
    public const FLAG_OOS_SAME_TYPE_INVERSION = 'structure_oos_same_type_inversion';

    /**
     * One sermon that {@see SilenceSnapService}
     * rebuilt from sermon fragments separated only by a reading or a prayer.
     *
     * Deliberately forces manual review and blocks auto-extraction: the merge
     * moves the sermon's own boundaries, and the pattern is rare enough that a
     * human should confirm it rather than have a mis-merge publish silently.
     */
    public const FLAG_SERMON_INTERRUPTION_MERGED = 'structure_sermon_interruption_merged';

    /**
     * Two talks separated only by readings or prayers, raised on both talks.
     *
     * The talk-shaped twin of {@see self::FLAG_SERMON_INTERRUPTION_MERGED}, and deliberately
     * not a merge. A service holds one sermon, so two sermon fragments are one sermon; it can
     * hold several talks, so the same shape is sometimes one talk that read a passage and
     * resumed (1356's Bach talk around Psalm 150, 936's partner update around 1 Peter 1) and
     * sometimes two talks (1117: an Open Doors talk, a prayer, then "Moving on" into another).
     * Only the words at the join tell them apart, and that is the judgement the detector got
     * wrong, so a person makes it. Forcing review is what keeps the resumed case from
     * publishing a talk without its ending.
     */
    public const FLAG_TALK_INTERRUPTED = 'structure_talk_interrupted';

    /**
     * A talk shorter than {@see self::TALK_FRAGMENT_SECONDS}: almost always a fragment of
     * something else, so a person decides what it is before anything is cut.
     *
     * Across 196 talks in the historic corpus (2026-09-28) the only two under a minute were
     * "Children dismissed" (14 s) and "Children come forward" (23 s), and model draws produced
     * others the same way ("Introduction to the prayer and reading", 24 s). The shortest real
     * talk in that day's answer key is a 96 s testimony.
     */
    public const FLAG_TALK_FRAGMENT = 'structure_talk_fragment';

    public const FLAG_ENSEMBLE_DISAGREES = 'structure_ensemble_disagrees';

    public const FLAG_ENSEMBLE_DEGRADED = 'structure_ensemble_degraded';

    private const TALK_FRAGMENT_SECONDS = 60.0;

    /**
     * What may sit between two talks for {@see self::FLAG_TALK_INTERRUPTED}; anything else,
     * a song above all, separates them.
     *
     * @var list<ServiceSectionType>
     */
    private const TALK_INTERRUPTION_TYPES = [
        ServiceSectionType::BibleReading,
        ServiceSectionType::Prayer,
    ];

    /**
     * The sermon-side boundary evidence found a corroborated material-risk
     * transition. This is intentionally separate from generic structure
     * uncertainty so the extraction gate can route only this class of risk.
     */
    public const FLAG_SERMON_BOUNDARY_MATERIAL_RISK = 'structure_sermon_boundary_material_risk';

    public const FLAG_OOS_STRUCTURE_MISMATCH = 'oos_structure_mismatch';

    /**
     * A song section widened across so much unsectioned sustained sound that the sound may be
     * a second song. Raised by {@see SustainedSoundSongSections}, not by validation.
     */
    public const FLAG_SONG_WIDENED_TO_SUSTAINED_SOUND = 'structure_song_widened_to_sustained_sound';

    /**
     * A song section proposed over sustained sound no section held. Raised by
     * {@see SustainedSoundSongSections}, not by validation.
     */
    public const FLAG_UNIDENTIFIED_SINGING = 'structure_unidentified_singing';

    /**
     * A section typed as something other than a song whose audio is sung.
     *
     * Raised by {@see MistypedSungSections}, not by validation. Measured over the corpus on
     * 2026-09-16: sound alone calls 48 non-song sections fully active, nearly all notices and
     * welcomes against a compressed noise floor, so word rate is the second axis — §1301 "Lo He
     * Comes With Clouds Descending" runs at 44 words a minute against 88–227 for the spoken
     * ones. Together they leave 13 sections, of which exactly one is absorbed into a sermon's
     * span; the extraction planner applies that second test, because the span it would be
     * absorbed into does not exist yet when structure is detected.
     *
     * Never raised on a sermon, song or children's talk. A sermon section carrying an
     * unregistered flag would fail {@see SermonAutoExtractionPolicy}'s final test
     * and quietly stop the sermon extracting automatically.
     */
    public const FLAG_SECTION_READS_AS_SUNG = 'structure_section_reads_as_sung';

    /**
     * Applied by {@see SungSpanInsideSermon} to a sermon section holding 30 s or more of
     * sustained sound, at under 40 words a minute, that no song section holds: a hymn inside
     * the sermon (sermon 885). Non-disqualifying, like a material boundary risk: the extraction
     * planner turns it into a boundary risk that holds the sermon for review.
     */
    public const FLAG_SERMON_CONTAINS_SUNG_SPAN = 'structure_sermon_contains_sung_span';

    /**
     * Applied by {@see DeadFeedInsideSection} to a sermon or short talk overlapping 15 s or
     * more of source audio at or below -80 dB: a dead feed, not a pause. Nothing can restore
     * the words, so the talk goes to review to be accepted or excluded. Non-disqualifying:
     * the cut is not in question.
     */
    public const FLAG_TALK_AUDIO_DROPOUT = 'structure_talk_audio_dropout';

    /**
     * Applied by {@see DeadFeedInsideSection} to a song lying wholly over a dead feed (1050
     * §1584), holding one inside it, or running into one that is not verified digital zero. Held:
     * a phantom song, or media that would carry the gap. An edge that runs into digital zero is
     * moved instead, with no flag.
     */
    public const FLAG_SONG_OVER_DEAD_FEED = 'structure_song_over_dead_feed';

    /**
     * Applied by {@see SustainedSoundSongSections} to a song widened into a neighbouring interior
     * `other` section across windows the audio classifier hears as music (1028, 1262). Held,
     * because it moves an edge the detector chose.
     */
    public const FLAG_SONG_WIDENED_INTO_MUSIC = 'structure_song_widened_into_music';

    /**
     * Applied by {@see SongSpeechEdges} to a song section under half sustained, on a run whose
     * other songs read as sung, with a spoken lead-in of 25 s or a spoken tail of 20 s: a song
     * that swallowed a prayer or talk (974 §988, 1475). Held rather than trimmed, because the
     * separate item's own boundary is not known.
     */
    public const FLAG_SONG_SWALLOWS_SPEECH = 'structure_song_swallows_speech';

    /**
     * Applied by {@see SongSpeechEdges} to a sermon when a trim leaves speech between an
     * adjacent song and a section its media is cut from — the sermon, a reading it could take,
     * or its concluding prayer: either that section's own words, which the song had swallowed,
     * or an announcement, which is rightly excluded (D1). The sound cannot tell which, so
     * bounds stay and the sermon is asked about; extraction is not held (F07, operator
     * 2026-10-05: 9 of 27 start trims follow a sermon, mostly announcements; I2 extended it to
     * the reading and prayer, 5 more trims follow a reading before the sermon).
     */
    public const FLAG_SERMON_ADJACENT_SPEECH_UNOWNED = 'structure_sermon_adjacent_speech_unowned';

    /**
     * Applied by {@see UntranscribedSpeechBeforeSection} to a section after a song when the
     * classifier hears speech before its first cue that the transcript holds no words for: its
     * own opening, lost to the decode, or the tail of something else. Asked about with the
     * interval in a note; bounds unchanged and extraction not held (F11, operator 2026-10-05).
     */
    public const FLAG_UNTRANSCRIBED_SPEECH_BEFORE_SECTION = 'structure_untranscribed_speech_before_section';

    /**
     * Applied by DetectServiceStructure when a validated structure has a
     * sermon but no bible_reading section near it, and a feedback-guided
     * retry could not recover one — the reading is likely embedded in
     * another section, so the published sermon audio would lack it.
     *
     * It asks for a reviewer only when the sermon carries no `sermon_reference`
     * either (D5, 2026-09-03). The absent reading *section* costs nothing a
     * reviewer can recover — the sermon span extracts correctly either way, per
     * {@see SermonAutoExtractionPolicy} — so the only actionable
     * case is a sermon that will publish with no Scripture reference at all and
     * nobody asked to supply one. Six of the eight sermons this flag had
     * stopped already stated their passage from the preaching itself; review
     * earns its cost when the pipeline made a choice, not when it noticed a
     * fact. {@see SectionReviewFlagPolicy} owns that rule.
     */
    public const FLAG_MISSING_PREACHED_READING = 'structure_missing_preached_reading';

    /**
     * The detector names a song twice for the same window — once as the section's
     * `songTitle`, once as the chapter marker covering it — and nothing downstream
     * reconciles them. When they name different songs, one of them is wrong, and
     * the section's confidence says nothing about which: both observed cases scored
     * 0.98 and 1.000 with `needs_manual_review` false.
     *
     * The consequence is not cosmetic. The section's `songTitle` drives the
     * catalogue link, {@see ChurchServiceSongLinker}
     * writes that song's title onto the item, and the marker's naming survives only
     * inside `source_evidence`, where nothing reads it. A wrong link also breaks the
     * merge into the planned OoS item, which mints a duplicate item instead.
     *
     * This flag records the disagreement only. It deliberately does not pick a
     * winner: the marker was right in both observed cases, but two cases are not a
     * rule, and guessing is what produced the defect.
     *
     * Its premise — that the marker is a second *naming of the song* — held for the two
     * founding cases and for almost nothing else. Re-read against the whole live corpus on
     * 2026-09-03, thirteen of the fourteen sections it was holding were agreement the
     * comparison could not see: twelve markers were structural labels ("Opening worship",
     * "Closing song", and in two cases the sermon title or the reading's reference), and the
     * thirteenth named the same song by its first line. So the marker is now required to
     * name a catalogued song before the comparison runs at all, and where the catalogue can
     * name both sides the row ids decide rather than the text
     * {@see self::songTitleContradictsChapterMarker()}.
     */
    public const FLAG_SONG_TITLE_MARKER_MISMATCH = 'song_title_marker_mismatch';

    /**
     * All review flags that an alignment/structure pass owns and recalculates:
     * cleared at the start of each run and only re-added when still applicable.
     * These flags are cleared before each validation pass so re-runs are
     * idempotent.
     *
     * @var array<int, string>
     */
    public const OOS_REVIEW_FLAGS = [
        self::FLAG_OOS_STRUCTURE_MISMATCH,
        'unmatched_song_section',
        'song_alignment_inferred',
        'song_name_reference_only',
        'ambiguous_short_talk',
        'inferred_short_talk',
        'presentation_positional_fallback',
        self::FLAG_LOW_CONFIDENCE,
        self::FLAG_MICRO_SECTION,
        self::FLAG_MACRO_SECTION,
        self::FLAG_BENEDICTION_SUSPECT,
        self::FLAG_TALK_INTERRUPTED,
        self::FLAG_TALK_FRAGMENT,
        self::FLAG_SONG_TITLE_MARKER_MISMATCH,
        'unknown_section_type',
    ];

    /** @var list<string> OpenLP item types whose items are not authored in performance order. */
    private const SEPARATELY_ORDERED_RAW_TYPES = ['custom', 'presentations', 'images'];

    /**
     * The only flags a re-derivation over a banked structure may add or remove
     * {@see self::reannotate()}.
     *
     * Every one is a fact the structure itself carries — a section's confidence, its
     * duration, its position against the end of the recording, the chapter marker covering
     * it — so re-reading the banked structure re-asks exactly the question the run asked.
     *
     * It is deliberately narrower than {@see self::OOS_REVIEW_FLAGS} in two directions.
     * Flags later stages write (`oos_structure_mismatch`, `unmatched_song_section`, the
     * children's-talk pair) are cleared and rewritten by the run that owns them, and this
     * pass holds no evidence about any of them. And the two OoS inversion flags are left
     * alone even though the same annotation derives them: they compare *printed* item
     * positions, which live in `church_service_items` and are rewritten by every later merge
     * and projection, so re-deriving them from today's items answers a different question
     * from the one the detector was asked. Banking each claimed item's position at detection
     * time is what would make them re-derivable.
     *
     * @var array<int, string>
     */
    public const REANNOTATED_FLAGS = [
        self::FLAG_LOW_CONFIDENCE,
        self::FLAG_MICRO_SECTION,
        self::FLAG_MACRO_SECTION,
        self::FLAG_BENEDICTION_SUSPECT,
        self::FLAG_TALK_INTERRUPTED,
        self::FLAG_TALK_FRAGMENT,
        self::FLAG_SONG_TITLE_MARKER_MISMATCH,
    ];

    /**
     * All review reasons that an alignment/structure pass owns and recalculates.
     *
     * @var array<int, string>
     */
    public const OOS_REVIEW_REASONS = [
        self::FLAG_OOS_STRUCTURE_MISMATCH,
        'unmatched_song_section',
        'song_alignment_inferred',
        'song_name_reference_only',
        'ambiguous_short_talk',
        'inferred_short_talk',
        'presentation_positional_fallback',
        self::FLAG_LOW_CONFIDENCE,
        self::FLAG_MICRO_SECTION,
        self::FLAG_MACRO_SECTION,
        self::FLAG_BENEDICTION_SUSPECT,
        self::FLAG_TALK_INTERRUPTED,
        self::FLAG_TALK_FRAGMENT,
        'unknown_section_type',
    ];

    /**
     * Seconds of slack allowed at the end of the recording (transcription
     * duration and section ends can disagree by a rounding margin).
     */
    private const END_TOLERANCE_SECONDS = 1.0;

    /**
     * Adjacent sections are allowed to overlap: the detector places seams
     * approximately, and preserving both spans merely duplicates a few seconds
     * across two clips, where clamping one back would fabricate a boundary the
     * detector never asserted. Only *gross containment* — a section lying almost
     * entirely inside its predecessor, which means it is not the item it claims
     * to be — is incoherent enough to reject.
     *
     * Both conditions must hold. The fraction alone would reject a 20s section
     * sharing 15s with its neighbour, which is a seam on a short item rather than
     * incoherence (micro-sections are already flagged separately); the absolute
     * floor alone would reject a long, legitimately-overlapping pair.
     *
     * Measured over the nine rejected proposals held in
     * `processing_metadata.service_structure_proposal`: real seams reach at most
     * 8.3% of the shorter section (16.9s), while the sole pathological structure
     * — a sermon timestamped to 41410s inside a 4408s recording — overlaps by
     * 37,179%. The gap between those is four orders of magnitude, so the exact
     * cut is not load-bearing. That structure is independently rejected by
     * `timestamps_outside_recording`.
     */
    private const GROSS_CONTAINMENT_FRACTION = 0.5;

    private const GROSS_CONTAINMENT_MINIMUM_SECONDS = 60.0;

    /**
     * A short bible_reading ending this close to the end of the recording is
     * suspected of being a closing benediction, not the preached text (F12).
     */
    private const BENEDICTION_END_WINDOW_SECONDS = 120.0;

    /**
     * The catalogue is consulted only to decide whether a chapter marker is a second
     * naming of a song {@see self::songTitleContradictsChapterMarker()}; the resolver
     * behind it is built lazily, so a structure with no songs never loads it.
     */
    public function __construct(private SongCatalogueNaming $songCatalogue = new SongCatalogueNaming) {}

    public function validate(ServiceStructure $structure, ValidationContext $context): ValidationResult
    {
        $hardFailures = [];

        if ($structure->isEmpty()) {
            return new ValidationResult($structure, [
                ['code' => 'no_sections', 'message' => 'The detected structure contains no sections.'],
            ]);
        }

        $structure = $this->dropSongsTheRecordingCannotContain($structure, $context);

        $this->checkChronology($structure, $hardFailures);
        $this->checkRecordingBounds($structure, $context, $hardFailures);
        $this->checkCoverage($structure, $context, $hardFailures);
        $this->checkSermons($structure, $context, $hardFailures);
        $inversions = $this->checkOosAnchoring($structure, $context, $hardFailures);

        $annotated = $this->annotateSoftFlags($structure, $context, $inversions);

        return new ValidationResult(
            structure: $annotated,
            hardFailures: $hardFailures,
            unmatchedOosItemIds: $this->unmatchedOosItemIds($structure, $context),
        );
    }

    /**
     * Re-derive {@see self::REANNOTATED_FLAGS} for a structure that has already been
     * validated and persisted, so a change to these rules reaches runs that will never be
     * detected again.
     *
     * Only the soft-flag half of {@see self::validate()} runs, and only for
     * {@see self::REANNOTATED_FLAGS}. The hard checks ask whether a proposal may be persisted
     * at all, and this structure was persisted long ago — re-asking would be judging a
     * decision on evidence (the transcript cues) a completed run no longer has to hand.
     * Anchoring is not walked either: the inversions it returns are measured against printed
     * item positions that later merges rewrite, so no inversion is claimed here.
     */
    public function reannotate(ServiceStructure $structure, ValidationContext $context): ServiceStructure
    {
        return $this->annotateSoftFlags(
            $this->withoutReviewFlags($this->dropSongsTheRecordingCannotContain($structure, $context)),
            $context,
            /**
             * Empty on purpose. Every OoS-derived flag is computed against the
             * items a run claimed when it was detected, and a re-annotation has
             * only whatever items the service holds now — so these are neither
             * re-added nor withdrawn here, which is why none of them appear in
             * {@see self::REANNOTATED_FLAGS}.
             */
            ['cross_type' => [], 'same_type' => [], 'unresolved_type' => [], 'shared_item' => []],
        );
    }

    /**
     * The same structure with every section's review flags cleared, so
     * {@see self::annotateSoftFlags()} — which merges — reports what the current rules
     * derive rather than that plus whatever a previous pass banked.
     */
    private function withoutReviewFlags(ServiceStructure $structure): ServiceStructure
    {
        return new ServiceStructure(
            array_map(
                static fn (ServiceStructureSection $section): ServiceStructureSection => $section->withoutReviewFlags(),
                $structure->sections,
            ),
            $structure->notes,
            $structure->model,
            $structure->summary,
            $structure->notices,
            $structure->chapterMarkers,
            $structure->sermonAbsence,
        );
    }

    /**
     * Does the chapter marker covering this song section name a *different song* than
     * the section itself?
     *
     * Only songs are checked: a marker over a prayer or a reading is a description,
     * not a second naming of the same thing.
     *
     * The marker must itself name a song before a difference between the two can mean
     * anything, and most markers do not — chapter markers are the detector's own content
     * labels, so "Opening worship", "Closing song" and "Congregational singing" cover song
     * sections routinely, and a song sitting inside a marker called "Opening worship" is
     * exactly what correct alignment looks like. Comparing the two was a category error:
     * of the fourteen sections this flag held on 2026-09-03, twelve compared a song title
     * against a marker that was never a song title at all, and a thirteenth compared a song
     * against its own first line. {@see SongCatalogueNaming::namesASong()} is the gate, and
     * it separates the two classes cleanly — across the 311 distinct chapter markers in the
     * corpus every structural label scores at most 0.69 against the catalogue while every
     * song naming scores 0.93 or better.
     *
     * The catalogue is then allowed to prove agreement but never disagreement. Two namings
     * that resolve to one row are the one song they are, however little the strings look
     * alike — that is what reads "Behold Our God" and "Who has held the oceans in His hands"
     * as agreement. Two namings that resolve to *different* rows prove nothing, because the
     * catalogue carries duplicates: "My Hope Is Built #779" and "My hope is built on nothing
     * less" are two rows for one hymn, and reading their ids as a contradiction would flag a
     * section whose marker names exactly the song it found. So a disagreement still has to be
     * a disagreement in the text, compared with containment allowed so that a hymnbook number
     * or a casing difference stays agreement.
     *
     * @param  list<array{title: string, start_time: float, end_time: float}>|array<int|string, mixed>  $chapterMarkers
     */
    private function songTitleContradictsChapterMarker(ServiceStructureSection $section, array $chapterMarkers): bool
    {
        if ($section->type !== ServiceSectionType::Song) {
            return false;
        }

        $sectionTitle = (string) $section->songTitle;
        $markerTitle = $this->coveringChapterMarkerTitle($section, $chapterMarkers) ?? '';

        if (self::normaliseSongTitle($sectionTitle) === '' || self::normaliseSongTitle($markerTitle) === '') {
            return false;
        }

        if (! $this->songCatalogue->namesASong($markerTitle)) {
            return false;
        }

        $sectionSongId = $this->songCatalogue->songId($sectionTitle);
        $markerSongId = $this->songCatalogue->songId($markerTitle);

        if ($sectionSongId !== null && $sectionSongId === $markerSongId) {
            return false;
        }

        return ! str_contains(self::normaliseSongTitle($sectionTitle), self::normaliseSongTitle($markerTitle))
            && ! str_contains(self::normaliseSongTitle($markerTitle), self::normaliseSongTitle($sectionTitle));
    }

    /**
     * The title of the marker overlapping this section by the most time, or null
     * when no marker covers it.
     *
     * Boundaries are compared with overlap rather than equality: snapping moves a
     * section's edges to silence after the markers are written, so the two rarely
     * share an exact boundary.
     *
     * @param  list<array{title: string, start_time: float, end_time: float}>|array<int|string, mixed>  $chapterMarkers
     */
    private function coveringChapterMarkerTitle(ServiceStructureSection $section, array $chapterMarkers): ?string
    {
        $bestTitle = null;
        $bestOverlap = 0.0;

        foreach ($chapterMarkers as $marker) {
            if (! is_array($marker)) {
                continue;
            }

            $title = $marker['title'] ?? null;

            if (! is_string($title)) {
                continue;
            }

            $overlap = min($section->endTime, (float) ($marker['end_time'] ?? 0))
                - max($section->startTime, (float) ($marker['start_time'] ?? 0));

            if ($overlap > $bestOverlap) {
                $bestOverlap = $overlap;
                $bestTitle = $title;
            }
        }

        return $bestTitle;
    }

    private static function normaliseSongTitle(string $title): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($title)));
    }

    /**
     * Reclassify song sections on a recording that contains no songs.
     *
     * A concatenated historic recording is the fragments that survive between the
     * songs; the songs themselves were excised for copyright before the recording
     * was ever assembled. Asking a detector to find them is asking for a wrong
     * answer, and it produced two: a candidate arm labelled four song sections
     * across the unhearable first nineteen minutes of the 2024-12-22 carol service
     * and then anchored them to carol items out of printed order, failing hard on
     * `out_of_order_oos_items` for a sequence nothing in the audio could establish.
     *
     * The section is not deleted — something was said in that window and coverage
     * still has to account for it — but it cannot be a song, so it loses the type,
     * the song title and any claim on an order-of-service item.
     */
    private function dropSongsTheRecordingCannotContain(ServiceStructure $structure, ValidationContext $context): ServiceStructure
    {
        if (! $context->recordingOmitsSongs) {
            return $structure;
        }

        $sections = [];
        $changed = false;

        foreach ($structure->sections as $section) {
            if ($section->type !== ServiceSectionType::Song) {
                $sections[] = $section;

                continue;
            }

            $changed = true;
            $sections[] = $section->asNonSongInSongLessRecording();
        }

        if (! $changed) {
            return $structure;
        }

        return new ServiceStructure(
            $sections,
            [...$structure->notes, 'Song sections were reclassified: this recording is concatenated, so it contains no songs.'],
            $structure->model,
            $structure->summary,
            $structure->notices,
            $structure->chapterMarkers,
            $structure->sermonAbsence,
        );
    }

    /**
     * @param  list<array{code: string, message: string}>  $hardFailures
     */
    private function checkChronology(ServiceStructure $structure, array &$hardFailures): void
    {
        $previous = null;

        foreach ($structure->sections as $index => $section) {
            if ($section->duration() <= 0.0) {
                $hardFailures[] = [
                    'code' => 'non_chronological',
                    'message' => sprintf(
                        'Section %d (%s) has a non-positive duration (%.1fs–%.1fs).',
                        $index + 1,
                        $section->type->value,
                        $section->startTime,
                        $section->endTime
                    ),
                ];

                return;
            }

            if ($previous instanceof ServiceStructureSection
                && $this->grosslyContains($previous, $section)) {
                $overlap = $previous->endTime - $section->startTime;

                $hardFailures[] = [
                    'code' => 'non_chronological',
                    'message' => sprintf(
                        'Section %d (%s, starts %.1fs) lies almost entirely inside the previous section (%s, ends %.1fs): they share %.1fs.',
                        $index + 1,
                        $section->type->value,
                        $section->startTime,
                        $previous->type->value,
                        $previous->endTime,
                        $overlap
                    ),
                ];

                return;
            }

            $previous = $section;
        }
    }

    /**
     * Does the later section lie almost entirely inside the earlier one?
     *
     * Measured against the shorter of the two, so a brief item swallowed by a
     * long one is caught regardless of which side is longer.
     */
    /**
     * Whether two sections share time grossly, by the same measure that makes a pair
     * incoherent here; sharing less is a seam both sections keep.
     */
    public static function sharesGrossly(ServiceStructureSection $one, ServiceStructureSection $other): bool
    {
        $overlap = min($one->endTime, $other->endTime) - max($one->startTime, $other->startTime);

        if ($overlap < self::GROSS_CONTAINMENT_MINIMUM_SECONDS) {
            return false;
        }

        $shorter = min($one->duration(), $other->duration());

        return $shorter <= 0.0 || $overlap / $shorter >= self::GROSS_CONTAINMENT_FRACTION;
    }

    private function grosslyContains(ServiceStructureSection $previous, ServiceStructureSection $section): bool
    {
        $overlap = $previous->endTime - $section->startTime;

        if ($overlap < self::GROSS_CONTAINMENT_MINIMUM_SECONDS) {
            return false;
        }

        $shorter = min($previous->duration(), $section->duration());

        if ($shorter <= 0.0) {
            return true;
        }

        return ($overlap / $shorter) >= self::GROSS_CONTAINMENT_FRACTION;
    }

    /**
     * @param  list<array{code: string, message: string}>  $hardFailures
     */
    private function checkRecordingBounds(ServiceStructure $structure, ValidationContext $context, array &$hardFailures): void
    {
        foreach ($structure->sections as $index => $section) {
            if ($section->endTime > $context->recordingDuration + self::END_TOLERANCE_SECONDS) {
                $hardFailures[] = [
                    'code' => 'timestamps_outside_recording',
                    'message' => sprintf(
                        'Section %d (%s) ends at %.1fs, beyond the %.1fs recording.',
                        $index + 1,
                        $section->type->value,
                        $section->endTime,
                        $context->recordingDuration
                    ),
                ];

                return;
            }
        }
    }

    /**
     * @param  list<array{code: string, message: string}>  $hardFailures
     */
    private function checkCoverage(ServiceStructure $structure, ValidationContext $context, array &$hardFailures): void
    {
        if ($context->speechDuration <= 0.0) {
            return;
        }

        $floor = (float) config('media-processing.service_structure.coverage_floor', 0.7);
        $coverage = $this->coveredSpeechSeconds($structure, $context) / $context->speechDuration;

        if ($coverage < $floor) {
            $hardFailures[] = [
                'code' => 'insufficient_coverage',
                'message' => sprintf(
                    'Sections cover %.0f%% of the recording\'s %.0fs of speech; the floor is %.0f%%.',
                    $coverage * 100,
                    $context->speechDuration,
                    $floor * 100
                ),
            ];
        }
    }

    /**
     * The speech time the sections actually cover: the sum of each transcript
     * cue's overlap with the proposed sections. Raw section duration would let
     * a long section in the wrong (silent) part of the recording satisfy the
     * floor despite covering none of what was said. Contexts built without
     * cues fall back to the sections' own covered time.
     *
     * Sections are merged first: chronology permits adjacent sections to
     * overlap, and speech two sections share is still covered only once.
     */
    private function coveredSpeechSeconds(ServiceStructure $structure, ValidationContext $context): float
    {
        $spans = $this->mergedSectionSpans($structure);

        if ($context->cues === []) {
            return array_sum(array_map(static fn (array $span): float => $span[1] - $span[0], $spans));
        }

        $covered = 0.0;

        foreach ($context->cues as $cue) {
            foreach ($spans as [$start, $end]) {
                $covered += max(0.0, min($cue['end'], $end) - max($cue['start'], $start));
            }
        }

        return $covered;
    }

    /**
     * The union of the sections' spans, as disjoint [start, end] pairs in order.
     *
     * @return list<array{0: float, 1: float}>
     */
    private function mergedSectionSpans(ServiceStructure $structure): array
    {
        $spans = array_map(
            static fn (ServiceStructureSection $section): array => [$section->startTime, $section->endTime],
            array_filter($structure->sections, static fn (ServiceStructureSection $section): bool => $section->duration() > 0.0),
        );

        usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $merged = [];

        foreach ($spans as [$start, $end]) {
            $last = array_key_last($merged);

            if ($last !== null && $start <= $merged[$last][1]) {
                $merged[$last][1] = max($merged[$last][1], $end);

                continue;
            }

            $merged[] = [$start, $end];
        }

        return $merged;
    }

    /**
     * Whether a section of one type may claim an order-of-service item of another without
     * contradicting it: an untyped item or section claims nothing, and a talk may be listed as
     * notices (D22). The reasons are where {@see self::checkOosAnchoring()} applies the rule; a
     * reviewer's re-link is held to the same one.
     */
    public static function sectionMayClaimItemOfType(ServiceSectionType $section, ServiceSectionType $item): bool
    {
        return $item === ServiceSectionType::Other
            || $item === $section
            || $section === ServiceSectionType::Other
            || ($section === ServiceSectionType::ShortTalk && $item === ServiceSectionType::Notices);
    }

    /**
     * @param  list<array{code: string, message: string}>  $hardFailures
     */
    private function checkSermons(ServiceStructure $structure, ValidationContext $context, array &$hardFailures): void
    {
        $sermons = $structure->sectionsOfType(ServiceSectionType::Sermon);

        if (count($sermons) > 1) {
            $hardFailures[] = [
                'code' => 'multiple_sermons',
                'message' => sprintf('The structure contains %d sermon sections; a service has at most one.', count($sermons)),
            ];

            return;
        }

        if ($sermons === []) {
            return;
        }

        $sermon = $sermons[0];
        $minDuration = (float) config('media-processing.segmentation.min_sermon_duration', 300.0);

        // Only the floor rejects a proposal. A long sermon is real often enough (53 minutes,
        // 2008-03-16) that it is flagged for review instead: {@see self::plausibleMaximumSeconds()}.
        // A sermon the recording cuts short is a partial recording, not a mislabelled short talk:
        // the floor rejected the true answer for 498, 514 and 535 (tapes that run out, 11-29).
        if ($sermon->duration() < $minDuration && ! $context->recordingHoldsNoSoundAfter($sermon->endTime)) {
            $hardFailures[] = [
                'code' => 'sermon_duration_out_of_bounds',
                'message' => sprintf(
                    'The sermon lasts %.0fs; a sermon runs at least %.0fs.',
                    $sermon->duration(),
                    $minDuration
                ),
            ];
        }
    }

    private function plausibleMaximumSeconds(ServiceSectionType $type): ?float
    {
        if ($type !== ServiceSectionType::Sermon) {
            return self::PLAUSIBLE_MAXIMUM_SECONDS[$type->value] ?? null;
        }

        $configured = (float) config(
            'media-processing.section_extraction.enhanced_sermon.max_sermon_duration_seconds',
            2700
        );

        return $configured > 0.0 ? $configured : null;
    }

    /**
     * @param  list<array{code: string, message: string}>  $hardFailures
     * @return array{cross_type: array<int, true>, same_type: array<int, true>, unresolved_type: array<int, true>, shared_item: array<int, true>}
     *                                                                                                                                            Section indices whose claimed item precedes an
     *                                                                                                                                            earlier-claimed item, split by whether the two share an
     *                                                                                                                                            OpenLP type, plus those where the detector abstained on
     *                                                                                                                                            a section whose OoS item names a type.
     */
    private function checkOosAnchoring(ServiceStructure $structure, ValidationContext $context, array &$hardFailures): array
    {
        $claimed = [];
        $firstClaimedAt = [];
        $sharedItems = [];

        /** @var array<string, array{itemId: int, position: int}> $lastClaimedByType */
        $lastClaimedByType = [];
        $highestClaimedPosition = null;
        $crossTypeInversions = [];
        $sameTypeInversions = [];
        $unresolvedTypes = [];

        foreach ($structure->sections as $index => $section) {
            $itemId = $section->oosItemId;

            if ($itemId === null) {
                continue;
            }

            if (! array_key_exists($itemId, $context->oosItemTypes)) {
                $hardFailures[] = [
                    'code' => 'unknown_oos_item',
                    'message' => sprintf('Section %d (%s) claims OoS item %d, which does not exist for this service.', $index + 1, $section->type->value, $itemId),
                ];

                continue;
            }

            if (in_array($itemId, $claimed, true)) {
                if ($context->oosItemTypes[$itemId] === ServiceSectionType::Other) {
                    $sharedItems[$firstClaimedAt[$itemId]] = true;
                    $sharedItems[$index] = true;

                    continue;
                }

                $hardFailures[] = [
                    'code' => 'duplicate_oos_item',
                    'message' => sprintf('OoS item %d is claimed by more than one section.', $itemId),
                ];

                continue;
            }

            $claimed[] = $itemId;
            $firstClaimedAt[$itemId] = $index;

            $itemType = $context->oosItemTypes[$itemId];

            // OpenLP exports group items by type (all songs in one block), so
            // the printed positions of different types routinely disagree with
            // the performed order. Only a same-type inversion signals a
            // detector swap — persisting each section against the wrong
            // service item — so only that fails hard; a cross-type inversion
            // is a legitimate authoring style and merely earns a review flag.
            //
            // "Same type" means the raw OpenLP type, except custom slides, slide
            // decks and images: a service's items of those types are separate
            // things (prayers, a notices loop, a talk, the sermon), not one
            // authored block, so each is its own chain (register S17). Chaining
            // them reads a deck printed last and shown first as a detector swap.
            $rawType = $context->oosItemRawTypes[$itemId] ?? $itemType->value;
            $orderingType = in_array($rawType, self::SEPARATELY_ORDERED_RAW_TYPES, true)
                ? "{$rawType}:{$itemId}"
                : $rawType;
            $position = $context->oosItemPositions[$itemId] ?? null;

            if ($position !== null) {
                $lastOfType = $lastClaimedByType[$orderingType] ?? null;

                if ($lastOfType !== null && $position < $lastOfType['position']) {
                    // The high-water mark is deliberately not advanced: a later
                    // claim is still measured against the furthest item reached.
                    $sameTypeInversions[$index] = true;
                } else {
                    $lastClaimedByType[$orderingType] = ['itemId' => $itemId, 'position' => $position];

                    if ($highestClaimedPosition !== null && $position < $highestClaimedPosition) {
                        $crossTypeInversions[$index] = true;
                    }

                    $highestClaimedPosition = max($highestClaimedPosition ?? $position, $position);
                }
            }

            // A generic OoS item (semantic type "other", e.g. "Andrew Talk.pptx")
            // may anchor any section type — that ambiguity is exactly what the
            // transcript-grounded detector resolves (F15).
            if ($itemType !== ServiceSectionType::Other && $itemType !== $section->type) {
                /**
                 * The mirror of F15, and until 2026-09-05 the missing half of it.
                 *
                 * `Other` on a section carries no positive claim about what the
                 * section is — it is either the detector's own generic label or,
                 * where the returned type was absent or unparseable, the fallback
                 * {@see ServiceStructureSection} assigns alongside `unknown_type`.
                 * Either way, an `other` section claiming a typed OoS item is not
                 * a contradiction: one side is unspecific and the identification
                 * authority answered. That is the same shape F15 already permits
                 * in the other direction.
                 *
                 * Failing hard on it discarded six whole runs, every one of them
                 * an `other` section over an OoS `song`. It is flagged rather
                 * than silently resolved to the OoS type: adopting the item's
                 * type would be defensible — {@see ChurchServiceItemSyncService::resolveMergedSectionType()}
                 * already resolves the same disagreement that way — but it would
                 * bank a type nothing had actually classified, and the operator
                 * should see that rather than inherit it.
                 *
                 * Deliberately not demoted in {@see SectionReviewFlagPolicy},
                 * even though it can only ever land on an `other` section and
                 * that is one of the filler types whose flags are usually
                 * demoted. The premise of that demotion is that a filler
                 * section's exact type has no downstream effect — but the OoS
                 * item here says `song`, and a song's type drives catalogue
                 * linking and publishing. This flag exists precisely because the
                 * section may not be filler at all.
                 *
                 * A genuine conflict, where both sides name a type and the types
                 * differ, still fails: three of the nine on record are that, and
                 * they mean the detector anchored a section to the wrong item.
                 *
                 * Except a talk over a notices item (ruling D22, 2026-10-14): an
                 * order of service lists a report from an event the way it lists
                 * notices, so 954's "Report from Men's Event" is both. Across every
                 * banked draw on 2026-10-16 that pair is the only talk conflict that
                 * names the right item; the others (a talk over a reading, a sermon
                 * over a prayer slide) are wrong anchors and still fail.
                 */
                if (self::sectionMayClaimItemOfType($section->type, $itemType)) {
                    $unresolvedTypes[$index] = true;
                } else {
                    $hardFailures[] = [
                        'code' => 'incompatible_oos_item',
                        'message' => sprintf(
                            'Section %d is a %s but claims OoS item %d, which is a %s.',
                            $index + 1,
                            $section->type->value,
                            $itemId,
                            $itemType->value
                        ),
                    ];
                }
            }
        }

        return [
            'shared_item' => $sharedItems,
            'cross_type' => $crossTypeInversions,
            'same_type' => $sameTypeInversions,
            'unresolved_type' => $unresolvedTypes,
        ];
    }

    /**
     * @param  array{cross_type: array<int, true>, same_type: array<int, true>, unresolved_type: array<int, true>, shared_item: array<int, true>}  $inversions
     */
    private function annotateSoftFlags(ServiceStructure $structure, ValidationContext $context, array $inversions): ServiceStructure
    {
        $minSectionSeconds = (float) config('media-processing.service_structure.min_section_seconds', 15);
        $interruptedTalks = $this->interruptedTalkIndices($structure->sections);

        $sections = [];

        foreach ($structure->sections as $index => $section) {
            $flags = [];

            if ($section->confidence < ServiceSectionConfidence::HIGH_THRESHOLD) {
                $flags[] = self::FLAG_LOW_CONFIDENCE;
            }

            if ($section->duration() < $minSectionSeconds) {
                $flags[] = self::FLAG_MICRO_SECTION;
            }

            $maximumSeconds = $this->plausibleMaximumSeconds($section->type);

            if ($maximumSeconds !== null && $section->duration() > $maximumSeconds) {
                $flags[] = self::FLAG_MACRO_SECTION;
            }

            if (self::isBenedictionSuspect(
                $section->type,
                $section->duration(),
                $section->endTime,
                $context->recordingDuration,
            )) {
                $flags[] = self::FLAG_BENEDICTION_SUSPECT;
            }

            if (isset($inversions['cross_type'][$index])) {
                $flags[] = self::FLAG_OOS_CROSS_TYPE_INVERSION;
            }

            if (isset($inversions['same_type'][$index])) {
                $flags[] = self::FLAG_OOS_SAME_TYPE_INVERSION;
            }

            if (isset($inversions['unresolved_type'][$index])) {
                $flags[] = self::FLAG_OOS_TYPE_UNRESOLVED;
            }

            if (isset($inversions['shared_item'][$index])) {
                $flags[] = self::FLAG_OOS_SHARED_ITEM;
            }

            if ($this->songTitleContradictsChapterMarker($section, $structure->chapterMarkers)) {
                $flags[] = self::FLAG_SONG_TITLE_MARKER_MISMATCH;
            }

            if (isset($interruptedTalks[$index])) {
                $flags[] = self::FLAG_TALK_INTERRUPTED;
            }

            if ($section->type === ServiceSectionType::ShortTalk && $section->duration() < self::TALK_FRAGMENT_SECONDS) {
                $flags[] = self::FLAG_TALK_FRAGMENT;
            }

            // An answer can replace the section's facts. Withdraw only annotations owned here
            // which the current facts no longer earn; other passes' evidence stays intact.
            $staleFlags = array_diff(self::REANNOTATED_FLAGS, $flags);
            if (array_intersect($section->reviewFlags, $staleFlags) !== []) {
                $section = $section->withoutReviewFlags()->withReviewFlags(
                    array_values(array_diff($section->reviewFlags, $staleFlags)),
                );
            }

            $sections[] = $flags === [] ? $section : $section->withReviewFlags($flags);
        }

        return new ServiceStructure(
            $sections,
            $structure->notes,
            $structure->model,
            $structure->summary,
            $structure->notices,
            $structure->chapterMarkers,
            $structure->sermonAbsence,
        );
    }

    /**
     * The talks on either side of a run of readings and prayers {@see self::FLAG_TALK_INTERRUPTED}.
     *
     * @param  list<ServiceStructureSection>  $sections
     * @return array<int, true>
     */
    private function interruptedTalkIndices(array $sections): array
    {
        $indices = [];
        $lastTalk = null;
        $interrupted = false;

        foreach ($sections as $index => $section) {
            if ($section->type === ServiceSectionType::ShortTalk) {
                if ($lastTalk !== null && $interrupted) {
                    $indices[$lastTalk] = true;
                    $indices[$index] = true;
                }

                $lastTalk = $index;
                $interrupted = false;

                continue;
            }

            if ($lastTalk !== null && in_array($section->type, self::TALK_INTERRUPTION_TYPES, true)) {
                $interrupted = true;

                continue;
            }

            $lastTalk = null;
            $interrupted = false;
        }

        return $indices;
    }

    /**
     * Whether a section is a suspected closing benediction: a short bible_reading
     * ending within the end-of-recording window (a doxology read verbatim, not
     * the preached text). Shared by structure validation and the backfill command
     * so both agree on the geometry (F12).
     */
    public static function isBenedictionSuspect(
        ServiceSectionType $type,
        float $durationSeconds,
        float $endTime,
        float $recordingDuration,
    ): bool {
        if ($type !== ServiceSectionType::BibleReading) {
            return false;
        }

        $maxDuration = (float) config('media-processing.reading_references.benediction_max_duration_seconds', 60);

        return $durationSeconds <= $maxDuration
            && $endTime >= $recordingDuration - self::BENEDICTION_END_WINDOW_SECONDS;
    }

    /**
     * @return list<int>
     */
    private function unmatchedOosItemIds(ServiceStructure $structure, ValidationContext $context): array
    {
        $claimed = array_values(array_filter(array_map(
            static fn (ServiceStructureSection $section): ?int => $section->oosItemId,
            $structure->sections
        )));

        return array_values(array_filter(
            array_keys($context->oosItemTypes),
            static fn (int $itemId): bool => ! in_array($itemId, $claimed, true)
        ));
    }
}
