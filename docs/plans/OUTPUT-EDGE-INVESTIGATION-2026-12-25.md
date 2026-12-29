# What can replace elapsed time at a cut?

**29 December 2026.** These measurements describe the earlier revision. [#1570](https://github.com/GarethClarridge/crockenhill/issues/1570) removed the
closing announcement rest and reach settings. Use the [current comparison](OUTPUT-EDGE-EVIDENCE-2026-12-25.md#running-it)
and recheck callers before treating any inventory entry as current.

25 December 2026 · Evidence for the [delivery plan](OUTPUT-EDGE-EVIDENCE-2026-12-25.md)

**Recommendation.** Start with the song onset search. It explains the widespread movement
attributed to the shared one-second setting. Preserve alternatives through the later passes
and require a reason grounded in the sound or words for choosing between them. For speech,
align whole phrases and judge the content retained. The apparent winner on short talk
openings changes when the scoring tolerance changes.

The experiments refer to the local replay described in the plan at `a3c65c7fe`. By
`051e48f3e` the closing song announcement check had landed with a 10 s rest, 45 s reach
and three-sentence lookback. Check which still exist before the next audit. Keep the dated counts and
earlier rulings fixed for this comparison.

## Method and limits

The local 272-service replay defines the cohort. The comparison below separates three questions.
Can we identify the owner of a sound? Can we locate its start or end? Can we choose a good edit
from those observations? Success at one does not imply success at the others.

Use saved source evidence only. The song experiment starts from the section and available
separation, without reading an approved cut to pick the answer. The speech comparison uses
the original finished-file audit because its assessments refer to specific cuts. Earlier rulings
and machine assessments are separate measures. The archive has already informed development.
Reserve unseen services for a subsequent test. No new listening judgements are implied.

The stored separation contains vocal and backing levels every 0.1 s and an instrument FLAC.
It does not retain a vocal waveform. Pitch measured from the original mix minus the instrument
track is an estimate and can include residual accompaniment. Check the estimate against the
saved vocal levels before interpreting it. A missing stem or decode is a coverage gap.

## Which use of one second matters?

Take all 92 songs whose end, voice removal or fade changed when both uses of
`SongEndOutro::PAUSE_TO_SPEECH` went from 1 to 3 s. Repeat with each use changed
separately. All 92 baseline triples matched the previous replay. The combined trial
reproduced the previous changes. Count songs with a difference from baseline in each
field, including adding or removing a value.

| Widened use | Any change | End | Voice removal | Fade |
|---|---:|---:|---:|---:|
| Initial step back only | 6 | 1 | 1 | 6 |
| Onset search only | 92 | 85 | 60 | 84 |
| Both | 92 | 85 | 60 | 84 |

Onset search alone reproduced the combined end and removal on all 92, and the fade on
91. On §2698 the fade was 5.7 s with search alone and 4.2 s with both. On §216555 the
step back alone lengthened the clip by 2 s while search alone shortened it by 2.6 s.
For *We Are Here To Praise You* the isolated step back changed only the fade. See the
[individual results](OUTPUT-EDGE-EVIDENCE-2026-12-25.md#4-distinguish-talking-from-singing--1547).

The sample was selected on a combined change. Opposing effects that cancelled outside
these 92 remain possible. Repeat both isolated variants across unchanged controls when
building the permanent replay. For [#1547](https://github.com/GarethClarridge/crockenhill/issues/1547),
first establish which voice return belongs to the speaker, then trace that same return
back to its onset. Calculate the fade separately from the protected musical tail.

## Song endings · experiment design

The diagnostic starts at the recorded section end. It splits the local instrument levels into
two groups by iterating their means, then takes each transition from the louder to the quieter
group as a candidate release. No minimum note, silence, gap or maximum outro length is imposed.
Compare the closest release to the raw end and to the current cut on identical cases. As an
upper bound, also count cases where **any** release matches an accepted endpoint. Only the
upper bound gets to see the answer. The stored windows themselves reflect earlier preparation,
so this is a test on available evidence, not a blind pass over entire recordings.

For voice attribution, match three-word phrases across distinct overlapping window positions.
Use phrases present in the lyrics as singing examples and other phrases in the service transcript
as provisional speech examples. Keep one of each per song, nearest the section end. Repetition,
spoken lyrics, hallucinations and stretched timestamps can all mislabel these examples.
Measure content ownership, acoustic release and the chosen edit separately.

## Speech · agreement between two decodes

The 25 December finished-cut exercise saved one decode spanning the cut and one of the kept
side alone. Match consecutive word pairs occurring once in each decode, anchored by the nearest
pair on the kept side within the level trace. Compare the first word's start for openings and the
second word's end for endings. This measures disagreement between two views of the same audio.
Neither view supplies a true word boundary. Here and below AUC is the fraction of positive versus
negative pairs ranked in the expected order, with half credit for ties. Chance is 0.5.

| Evidence set | Paired / available | Median disagreement flagged / comparison | AUC for detecting a flagged cut |
|---|---:|---:|---:|
| Earlier finished-file audit | 320 / 345 | 235 / 110 ms | 0.562 |
| Audit starts | 162 / 186 | 430 / 280 ms | 0.528 |
| Audit ends | 158 / 159 | 70 / 60 ms | 0.576 |
| Earlier ruling positions | 683 / 781 | 105 / 90 ms | 0.540 |

The audit sample contains 45 confirmed fault labels and 300 sampled comparison positions.
It is enriched for errors. Among the matched positions, disagreement above 0.4 s identifies
16 of 40 flagged cuts and also flags 78 of 280 comparisons. A further five flagged positions
have no usable pair. Ruling positions compare requests to move in or out with keep/either
answers. They include older decisions and may overlap the audit. Do not pool these sets.

Across 9,496 matched word observations, 247 spanned over one second in the across-cut decode.
Of these, 125 were above a locally estimated sound threshold for less than half their span,
but 53 were active for at least 80%. The corresponding counts among 9,249 shorter observations
were 2,115 and 5,225. These are observations with possible repeats. The threshold divides
10 ms levels around the edge by iterated group means. Sound can be music, breath, another
word or noise. Long duration enriches for suspect timing but cannot determine that a word
is stretched. A quiet gap alone also fails. A level transition of the right direction was
within 0.31 s at 29 of 45 flagged cuts and 207 of 300 comparison positions.

**Implication for [#1548](https://github.com/GarethClarridge/crockenhill/issues/1548).**
Use disagreement to express uncertainty. Identify which phrase to keep before trying to time
it. Check whether a competing boundary cuts a corroborated word or loses a complete clause.
Report starts and ends separately. Neither agreement nor proximity to quiet can clear a cut.

### Can sound repair word timing?

At 348 matched positions, at least two further saved window positions contained the same unique
word pair and a level transition was present. Use their median word time as a consistency check.
Median absolute differences were 340 ms for the across-cut view, 343 ms for the kept view,
329 ms for their midpoint and 400 ms after snapping that midpoint to the nearest level crossing.
On the 97 positions disagreeing by over 0.4 s, the figures were 730, 405, 455 and 545 ms.
Shared model errors are possible. The other decodes cannot establish the true acoustic boundary.
A nearest-crossing repair did not improve consistency. Test constrained alignment of the
whole phrase, including its neighbours, before considering any one crossing.

## Song attribution · full results

Of 1,191 song sections, 920 had retrievable separated levels in the windows checked and 909 of
those had lyrics. We could subtract the stored instrument FLAC from the matching source mix for
910. Median per-clip absolute level error against the saved vocal series was 0.10 dB and 845
had a median error at most 1 dB. This validates level agreement, not pitch identity.

The phrase test yielded 507 lyric and 865 other transcript spans from 884 songs. On 488 songs
both were present. The difference between peak speech and peak singing/choir had AUC 0.896.
Simply choosing the larger score called 63 lyric spans speech and missed 121 other spans.
Median vocal level minus backing level alone had AUC 0.508. In the original 21 selected cases
the six proposed removals all had quieter median backing than the other fifteen. That attractive
separation does not generalise to the phrase sample. Do not turn it into a new loudness cutoff.

**Pitch test.** Estimate period by the strongest positive autocorrelation peak at candidate lags
9–70 samples on 50 ms blocks at 4.9 kHz. Compare successive periods where both correlations
exceed 0.4 and at least two differences are available. Exclude spans whose median reconstructed
level error exceeds 1 dB. These are diagnostic measurement choices. Integer periods quantise
small changes. The median motion was zero cents in lyric spans and about 45 cents in the
other spans. Pitch was measurable for 472/507 and 548/865 respectively. Missing pitch is
informative about coverage and must never be interpreted as silence.

On those same 1,020 spans across 246 services, standardised logistic regressions with five
folds grouped by service gave the following out-of-fold comparisons. Speech is the positive
class. The error counts use 0.5 only for comparing the experiments.

| Inputs | AUC | Lyric called speech | Other span missed |
|---|---:|---:|---:|
| Classifier difference | 0.879 | 43 | 101 |
| Vocal minus backing level | 0.676 | 150 | 206 |
| Backing level | 0.835 | 65 | 152 |
| Pitch motion | 0.701 | 103 | 197 |
| Periodicity | 0.795 | 113 | 169 |
| Classifier and levels | 0.889 | 46 | 103 |
| Classifier, levels, motion and periodicity | 0.888 | 48 | 106 |

These are proxy labels. Spoken lyrics, instrumental leakage, silence and adjacent speech
inside classifier windows remain confounders. The extra pitch analysis does not earn a
place in the production path on this evidence. Use lyric agreement as protection, look
for positive evidence of speech, and retain uncertainty on conflict. No score here is a
safe standalone trigger for suppressing voice.

### Can the simple release detector place the edit?

The full comparison had 204 song endings with usable levels, a candidate release, a current
plan and an earlier accepted or specified position. Use 0.31 s for this diagnostic throughout.
The section end matched 37, the closest release 47, the current cut 128 and the best
possible choice of release 79. Median absolute errors were 2.48, 1.15, 0.005 and 0.50 s.
Restricting releases to after the last matched lyric and before the next transcript phrase
left a candidate on just 76, of which 24 matched. Word evidence is valuable for ownership
but brittle as an absolute exclusion boundary.

## What if we start again from the section?

Use the latest available keep/either/specified positions by exact service and section or
sermon. Exclude superseded, identified Claude and individual part answers. The comparisons
below count matches within 0.31 s of any accepted point at the latest applicable time.
The raw anchor is the section boundary or, for sermons, the composed structure span.
The simple alternative uses the closest transcript cue boundary of the corresponding side.
No fixed search radius or existing edge correction is used in that alternative.

| Output | Positions | Raw | Nearest cue | Current plan |
|---|---:|---:|---:|---:|
| Song start | 174 | 67 | 43 | 81 |
| Song end | 241 | 48 | 12 | 150 |
| Short talk start | 41 | 21 | 18 | 18 |
| Short talk end | 77 | 50 | 44 | 56 |
| Sermon start | 54 | 16 | 16 | 21 |
| Sermon end | 88 | 39 | 35 | 70 |

These positions were selected for earlier review. Some informed the planner itself. Alternative
cuts through silence may also be good, and time alone cannot judge a fade or removal. This is
a diagnostic comparison, not accuracy on unseen services. The strongest case for examining
what later corrections undo is the short talk opening. Trace each loss and recovery before
changing the planner. Keep the content decisions that explain the large gains on endings.

### Does the scoring tolerance decide the result?

The diagnostic itself uses a fixed time. Repeat it at several tolerances. Each cell shows
raw and planned matches against exactly the same earlier accepted times.

| Positions | 0.1 s | 0.31 s | 0.5 s | 1 s | 2 s |
|---|---:|---:|---:|---:|---:|
| All 675 | 170 / 320 | 241 / 396 | 266 / 425 | 330 / 471 | 382 / 522 |
| 241 song endings | 18 / 133 | 48 / 150 | 62 / 166 | 80 / 180 | 107 / 208 |
| 41 short talk openings | 20 / 17 | 21 / 18 | 22 / 20 | 26 / 28 | 26 / 29 |

The apparent advantage of raw talk openings reverses between 0.5 and 1 s. There is no
basis here for reverting to raw starts. Record acceptable intervals in verified quiet and
which words must be present or absent. Use distance as a debugging aid.

## Breaths, coughs and incidental sound

The human notes in the [rulings](../../tests/Fixtures/Rulings/edge-rulings.json) identify three
breath cases (§267202, §2198, §3201) and a cough comparison (§1986). Inspect the interval
between alternatives where available, otherwise the last second as a probe. Include the second
before §216555's detected speech and, separately, the last second on four 12 December
speech complaints (§1725, §3430, §4642, §936). These are clip-level notes, not frame labels.

Peak speech minus peak singing was positive on all nine probes. It ranged from 0.03 to 0.86
on the incidental examples and 0.03 to 0.77 on the speech complaints. The cough comparison
included a choice explicitly described as having no speech. Pitch motion passed the measurement
checks on just one of five incidental probes and three of four speech complaints. A speech-like
window can include the speaker just beyond the cut. A weak voice track can also leave a breath
in the backing track. Neither is evidence for removing everything in that window.

Preserve the distinction between an isolated return followed by quiet and one continuing into
verified speech. Compare original and instrument tracks for leakage. Annotate the actual onset,
last sung phoneme, breath, first intelligible word and last chord on ambiguous clips before
claiming reliable incidental-sound detection. Keep uncertain examples for review. The existing
labels cannot establish a reliable breath or cough classifier.

## What later passes undo

Across the 675 reviewed positions above, 241 raw boundaries, 168 nearest cues and 396 planned
cuts matched. Where a saved level trace covered the raw anchor and had a rise for an opening
or a fall for an ending, the nearest such crossing matched 89/237 against 117 raw and 145
planned. Only 47 of those 237 positions were songs. A nearby change in level is a poor way to
choose which sound belongs in the output.

For [#1546](https://github.com/GarethClarridge/crockenhill/issues/1546), record both ends after
initial placement and after each subsequent pass. The diagnostic replay traced all 41 reviewed
short talk openings and 208 songs selected for a change of match status on either edge or a
shift of at least five seconds in a sensitivity trial. All 249 reproduced both replay endpoints
within 1 ms. Count changes over 1 ms. A reversal means movements in both directions, even if
the final result was correct. These deliberately selected song counts cannot estimate prevalence.

| Edge | Moved more than once | Reversed direction | Raw match lost | Match gained |
|---|---:|---:|---:|---:|
| Short talk opening | 13 | 10 | 9 | 6 |
| Song opening | 72 | 29 | 23 | 37 |
| Song ending | 21 | 9 | 15 | 117 |

In 25 song opening and nine ending reversals the only moves were initial placement and
`songsMusic`. Four more opening reversals involved an operator decision. Keep that authority
distinct. Look at the evidence available to each pass before removing either correction.

For short talk openings, initial placement gained four matches and lost three, the check after
song sound gained two and lost one, then `sentenceStarts` gained four and lost nine. The
running total was **21 → 22 → 23 → 18**. Later passes made no further changes in match status.
A later move can recover an earlier loss, so these pass counts differ from net comparisons.

| Section | Times from the source in seconds | What to check by ear |
|---|---|---|
| §1149 | 947.817 accepted → 959.047 first word | Did a quiet introduction disappear? |
| §2654 | 738.913 → 746.213 first word, accepted 746.25 or 743.95 | Which earlier sound is from the preceding item? |
| §1077 | 1152.38 → 1151.54 accepted → 1152.51 | Does the off-window correction discard a syllable? |
| §1396 | 1117.66 → 1128.27 → 1124.48 accepted | Which phrase did the sentence check recover? |
| §4135 | 595.96 → 595.10 → 610.14 after song, accepted 610.13 | Can a long move be justified by continuing music? |

Listen to both winners and losers in context. Small offsets in quiet may be interchangeable.
Keep a candidate with its supporting word sequence and sound interval until competing evidence
has been considered. Test whether a later pass can name the content it rescues or excludes
before allowing it to displace an earlier candidate. Simply disabling a pass cannot be evaluated
by its intermediate count because downstream inputs would change.

### Can the next word anchor an unreliable first word?

From all 300 short talk sections take the first cue starting in the section with at least
three normalised words. Match its opening three words exactly and uniquely in each saved
decode window overlapping the cue. Compare distinct window positions. This can include
sections without enough evidence to complete a plan. It does not guarantee the cue begins
the talk. For 207 sections with at least two matches, median ranges of word start times
were **1.652, 0.989 and 0.986 s** in sequence. The first varied more than the second in
149 and less in 39, allowing 1 ms for rounding. Even among the 46 with exactly two views
the medians were 0.690, 0.412 and 0.449 s. More views allow larger ranges.

For §1149, two views disagreed by 12.587 s on word one but only 0.227 s on word three.
For §4135 the ranges were 15.51 and 4.71 s. In 134 cases the first word varied by over
one second. Only five had a second word varying by under 0.31 s, or 14 taking either
of the next two. Search for a stable phrase on both sides and align the intervening
audio. Assuming the next word is correct would just move the problem along.

## Does the three-second opening rule protect speech?

Of 300 short talks, 22 lacked timings and one had an operator-set start. For the other
277, compare the existing leading quiet assessment with one that drops the extra wait.
Keep the one second of presentation space and require that trimming actually advances
the start. This isolates the trigger. It leaves the level estimate, first-sound detector
and transcript safeguard unchanged. The experiment compares proposals before excision.

The existing assessment trimmed 18 and protected two because it found words in the quiet.
All 18 trims survived to the final plan. Without the extra wait, 60 more trims were
proposed and one more was protected. The additional trims ranged from 0.011 to 1.999 s
with median 0.254 s. Only nine had comparable opening rulings. Two kept a time match,
one lost it and six missed both ways. None gained a match. That small sample cannot
establish which edits sound better.

The safeguard checks for a cue **wholly inside** the discarded interval. A quiet first
syllable in a cue crossing the proposed cut can escape that test. For #1548, check every
overlapping phrase, locate its first audible sound and compare the proposed removal with
the preceding item's tail. When the interval is verified empty, the retained space is
an editorial choice. Test the sermon action separately before applying the same conclusion.

## Where else timing enters the decision

The [extended inventory](OUTPUT-EDGE-EXTENDED-TIMINGS-2026-12-25.csv) adds 134 declarations
in 56 service files and 35 configuration defaults in `config/media-processing.php` at
`a3c65c7fe`. Together with the original 141 this is **310 named entries to inspect**.
This is a source inventory. It includes aliases, fallback defaults, frame counts, review
previews and measurement tolerances. A setting can also control several decisions. The count
does not measure independent arbitrary limits or prove that a path runs on a given output.
Only the trials in the delivery plan have single-setting sensitivity results. Follow each
entry to its caller and classify its effect before scheduling removal.

### Follow one recording through the pipeline

| Stage | Examples of assumptions in seconds | Evidence to retain or obtain |
|---|---|---|
| Source and segmentation | `RmsAnalysisService` has a 30 s fallback, a configured 60 s minimum for parsed sections and a fallback clock of 43 frames/s. The sermon candidate minimum is 300 s. | Record actual sample timestamps, discontinuities and retained spans. Check which thresholds affected the input to the primary planner. A short section can contain a complete item. |
| Structure | Snap window 30, section minimum 15. `SongLyricEdgeExtension` searches 90, allows a 15 pause and nudges 3. `SongSpeechEdges` needs 25 lead or 20 tail and 30 remaining. | Compare adjacent item identities, aligned lyric order and complete speech. Record the raw proposal and changes before edge planning. A downstream correction cannot find missing evidence by widening a local search. |
| Musical continuity | `SustainedSound` uses six and two 5 s bins (30 and 10 s), a 0.3 pause and derived margins elsewhere. `SustainedNotesTrack` bridges 0.3 breaks and 1 s rests and tests for hum over 5. | Distinguish a continuing note, rest between phrases, room hum and instrument decay. Preserve sample resolution and expose uncertainty at the bin edges. |
| Feed failure | `DeadFeedInsideSection` checks 15 s at −80 dB with 1 s edge tolerance. Freeze/black defaults are 20/5. `EdgeTimings` uses 2 for dead feed. | Cross-check source continuity, repeated frames, audio dropout and word coverage. Separate detection, review and safe excision. A quiet prayer can be intentional. |
| Joins | `SermonExtractionPlanResolver` can merge an unclaimed gap up to 15. `JoinSplit` can split above 6 when both measures agree. Speech measurement and evidence reach 30 and 35. | Trace whether merging and splitting treat the same interval differently. Verify speech on both sides, what belongs between them and continuity on each rendered MP3 and video. |
| Final edits | Leading quiet uses 300 s of context, 12 dB below estimated speech, four of five samples, a 3 s trigger and 1 s retained. Tail checks use 15 padding, 5 proximity, last words within 10 and 0.5 margin. | Separate first or last attributable sound from presentation space. Protect soft words and distinguish padding from an interrupted recording. Check both talk planning and the separate sermon action. |
| Review and release | Preview lengths, publication minimums and validation tolerances can control what is reviewed or published. | Keep editorial choices explicit. Check that the preview includes both sides of the disputed event and never treat missing context as an empty interval. |

### Inline timings missed by a named-constant count

The following is a manual map of additional expressions and compound windows. Paths are
relative to `app/Services/ChurchService` unless stated. Do not add the examples to 310 as
independent limits. Some compose the same rule or express numerical precision.

| Source and lines or symbol | What to probe |
|---|---|
| `SongEndSpokenWords` 62–69, 125–128 | Cue range −0.5/+6, decode proximity 1, minimum word 0.03, window edge exclusions and 0.011 agreement. Track whether a word disappears just because a window moved. |
| `SongEndOutro` 303–485, 908–1069 | Fade clamp 1.5, proximity 0.5, 1 s probe, preceding 12 and 9 s searches, 1 s words and spacing, ±1.5 rise and −6/+2 reference. Separate corroboration from the edit margin. |
| `SongMusicEdges` 103–206, 329, 394 and `REACH` | 0.05 inset, 1.5 gaps and neighbour guard, +2 and −4.5/+0.5 probes. Twelve classifier steps can span 60 s. Report truncated runs at both ends. |
| `SongStartGap::REACHES`, `SongEndSpeechOnset::SLIDES`, `SongTailSpeechOnset` | Start views −14/+6 and −11/+9. End views start at −9, −7, −5, −3 for 12 s. Tail starts −22 to −4 in steps of 3. Check whether another view contains the complete phrase. |
| `OutputEdgeDecodeWindow` 94–100, `OutputEdgeWordTimings` 111–116, `OutputEdges/WordEdges/{SentenceCheckedEdge,SongOpeningSentence}` | ±32 with 0.15 gap, ±1, ±40 and a 1 s opening limit. Compare identity of aligned words across shifted windows. |
| `OutputEdges/{SoundLevels,SentenceStart}` and `SpokenEnds/{LastWordSounds,NextLine}` under it | ±0.1, 1 s bins and a 30 s reference, 0.1–0.5 margin, 0.101, 0.05 and 0.01 tolerances. Separate sample rounding from audibility or word ownership. |
| `OutputEdges/OutputPasses/SentenceTheRecordingJoins` 42 and `SongEnds/SilenceOrSpeech` 210 under OutputEdges | ±1 and 0.1. Test continuity and ownership across the join. |
| `Structure/ServiceStructureEnsembleComposer` 532–645, 862, 1026–1027, 1165–1170 and `ServiceStructureValidator` 67–69 | 1 s overlap or remnant, 15 s spreads, 30/15/20 by type, 2 s coverage and a 360 s song check. Distinguish proposals, validation flags and actual moves. |
