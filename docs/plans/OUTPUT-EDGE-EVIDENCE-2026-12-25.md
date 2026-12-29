# Place song and speech cuts from evidence in the recording

25 December 2026 · Proposed delivery for [#1545](https://github.com/GarethClarridge/crockenhill/issues/1545) · Shared weekly and historic planner

[Audio model pilot](../archived-plans/OUTPUT-EDGE-AUDIO-PILOT-2026-12-25.md) · One known service supported keeping the shared planner.

**Goal.** A listener hears the whole intended item, including its quiet opening and final consonant
or chord. A change in speaking pace, musical tempo or transcription drift should not make a clip
lose content or acquire the next item's words. Replace **every arbitrary duration** with evidence
of the event it approximates. This includes rarely used rules and rules that produced no change
in the first replay.

**29 December 2026.** The comparison in §3 is available. Extend its coverage for [#1546](https://github.com/GarethClarridge/crockenhill/issues/1546).
Use the [song-ending results](SONG-ENDINGS-2026-12-28.md) before changing §4. The independent
finished-clip check failed its acceptance limit. For [#1550](https://github.com/GarethClarridge/crockenhill/issues/1550), the one-service pilot above cannot
establish a general winner. Freeze held-out services and blind the comparison before any
approved wider evaluation. Keep provider access and spend subject to separate approval.

**Original design.** The isolated trials in §4
point to the onset search as the first behaviour to replace. Keep E38 in place while testing
the replacement on changed and unchanged songs. GitHub holds priorities. This plan
does not reschedule the [historic batch](https://github.com/GarethClarridge/crockenhill/issues/1467) or authorise
reprocessing, paid calls, re-cutting or publication.

## 1. What a cut must establish

1. **Locate the sound.** Find candidate onsets, pauses, returns, losses of signal and endings on the
   recording clock. Preserve the range of plausible times and which evidence supports each.
2. **Identify the content.** Attribute words, singing, instruments and silence to the relevant items.
   Two items can sound at once. A singer ending and a leader starting are separate events.
3. **Choose the edit.** Use the safe interval the evidence permits. Apply the requested lead, tail,
   fade or voice removal there. Preserve operator decisions and the existing rules for overlaps,
   especially E27, E28 and E38 in the [decision register](HISTORIC-IMPORT-DECISIONS-2026-09-03.md).

Use the existing planners and evidence readers. Record competing interpretations and the reason
for a decision in the cut audit. If the sound continues to the end of a window, the end is unknown.
Request more evidence through preparation, bounded by recording coverage, known neighbouring
events and processing budgets. If the evidence is missing, contradictory or still ambiguous, use
the existing unresolved/review path. Never translate a timeout, unavailable decode or absent lyric
match into permission to cut. No new historic-only planner.

A retained number needs a specific justification. Frame spacing comes from the source. A decoder
chunk size can bound a request. A noise filter needs validation across recording conditions. A fade
length can express an editorial choice. None of these can settle who is speaking. Moving an
assumption into configuration, increasing a cap, or substituting a classifier score with no
validation leaves the problem open.

## 2. Evidence from the local archive

The [follow-up experiments](OUTPUT-EDGE-INVESTIGATION-2026-12-25.md) test which observations can
replace the timings. Use those findings alongside the sensitivity results below.

### Scope and method

The [dated inventory](OUTPUT-EDGE-TIMINGS-2026-12-25.csv) identifies 141 named scalar timings by
file, line and proposed check at `a3c65c7fe`. The initial 143 included two settings in an unmerged
closing-announcement experiment. The replay used an isolated working snapshot. After that draft
was dropped, 46 potentially affected talk cases were rechecked with the committed end planner.
The distribution by primary purpose is an engineering judgement.

| Primary purpose | Settings | Question |
|---|---:|---|
| Infer content or decide whether to move | 37 | What sound or words would the move add or remove? |
| Limit search distance | 25 | Has the relevant event actually been found? |
| Edit margins and fades | 24 | What edit is wanted and how much safe space exists? |
| Align words and boundaries | 21 | Do the surrounding words and independent timings agree? |
| Measure sound | 19 | What distinguishes signal from noise in this recording? |
| Sample and collect evidence | 15 | What resolution and coverage are available? |

The inventory covers `OutputEdges/` and adjacent song and word timing services. It excludes
inline calculations, arrays of offsets, counts converted to seconds, configuration and upstream
helpers. The [extended inventory](OUTPUT-EDGE-EXTENDED-TIMINGS-2026-12-25.csv) adds 169 entries.
The [follow-up study](OUTPUT-EDGE-INVESTIGATION-2026-12-25.md) maps inline expressions and
later changes. The 310 entries include measurement and editorial settings as well as arbitrary
limits. Complete the audit in §3 and repeat it in §7.

The read-only replay used saved words, levels, stems and sustained-note measurements from 272
services. Sermons used the saved structure spans before subsequent processing. Of 1,763 candidates,
204 lacked required word timings (121 songs, 22 short talks, 61 sermons). The remaining 1,559
outputs came from 271 services. Their fresh baselines matched 1,539 earlier plans exactly. The
20 differences included recent corrections. All comparisons used a fresh baseline on the same inputs.
A pilot of 21 outputs matched before and after speeding up access to ordered samples.

One setting at a time was varied, sometimes deliberately to an extreme. Of 44 settings selected,
43 were reached. `NextLine.NEXT_WORD_REACH` was not exercised. Of 24,144 output/setting trials,
20 needed unavailable evidence when varying `SONG_END_LEAD`. **35 settings moved an outer edge,
28 by at least one second.** A total of 926 distinct outputs changed in some respect, including
voice removal, fades and internal spans. The following counts refer only to first and last cuts.
Each output counts once per row even if several trials moved it.

| Largest movement under any trial | Songs / 1,070 | Short talks / 278 | Sermons / 211 |
|---|---:|---:|---:|
| Any outer movement | 731 | 55 | 50 |
| Over 0.31 s | 624 | 39 | 36 |
| At least 1 s | 512 | 15 | 10 |
| At least 3 s | 132 | 8 | 6 |
| At least 5 s | 30 | 3 | 3 |

### Which assumptions matter

| Assumption | Baseline → trial (s) | Outputs changed | Largest outer movement (s) |
|---|---:|---:|---:|
| Wait kept before music | 5 → 0 | 258 | 4.989 |
| Silence kept after music | 6.5 → 0 | 147 | 6.105 |
| Speech onset search and step-back together | 1 → 3 | 92 | 3.41 |
| Assumed length per mistimed word | 0.33 → 0.6 | 84 | 1.89 |
| Minimum missed ending | 2.5 → 0 | 79 | 3.31 |
| Word anchoring distance | 2 → 5 | 63 | 11.68 |
| Longest spoken word | 1 → 2 | 57 | 10.44 |
| Minimum missed introduction | 3.5 → 0 | 30 | 3.37 |
| Follow final word | 0.3 → 1.5 | 11 | 0.589 |
| Trace voice before removal | 3 → 60 | 3 | 6.8 |
| Longest musical outro in SongMusicEdges | 30 → 90 | 0 of 73 reached | 0 |

**Sensitivity is not an error rate.** For 740 matched outer edges, the comparison used the latest
applicable non-superseded rulings by run, output and edge, excluding identified Claude reviews
and individual part rulings. Across all variations 92 distinct edges lost a numerical match at
least once and 20 gained one. The check used the [ruling tolerances](../../tests/Support/RuledEndingsTestCase.php)
without the silence exception. Two different times can both sound right. Of the 28 songs in the
[December sample](HISTORIC-SONG-ACCEPTANCE-MEASUREMENT-2026-10-11.md), 27 matched the replay
at both outer times. At least one trial moved 28 previously accepted edge positions. The sample
and the cases below are now development evidence. No fresh listening or production inference.

The CSV uses seconds. Empty trial fields mean untested. Zero reached means no opportunity to
observe the rule. Changed counts include edits within a clip. Movement columns count outputs
by the larger outer shift. Match columns count edges per experiment, so adding rows overcounts
distinct edges. The named setting may have several callers. Local working files in
`storage/scratch/duration-audit/` include `changes.csv`, `coverage.csv`, `voice-check.csv`,
`cross.csv`, `separate.txt` and `synthetic.csv`. They are disposable and the replay must be
reproducible without them. Keep private recordings, transcripts and local paths out of GitHub.

## 3. Establish a repeatable comparison · [#1546](https://github.com/GarethClarridge/crockenhill/issues/1546)

Extend the existing ruling and replay tools. Start from the CSV and follow each use to the
decision it can affect. Include arithmetic in `SongEndSpokenWords`, overlapping decode offsets,
`SustainedNotesTrack` rests and breaks, `LeadingQuietAssessment`, joins, evidence preparation,
final trims and any upstream or downstream limit that can decide what a listener hears.
Distinguish multiple purposes of one number. For each use record the proxy, intended event,
available evidence, conflict behaviour, test and disposition.

- Freeze run and section identities, source and evidence hashes, model versions, overrides and
  code revision. Reproduce the baseline before varying one use at a time. Report unmatched,
  missing and changed inputs. Never reuse a cached plan across variants.
- Capture start, end, internal joins, audio/video differences, fade, removal, reasons, holds,
  coverage, processing cost and review volume. Compare the content added or lost. Inspect both
  the changed section and its neighbours. Coordinate evidence gaps with [#1523](https://github.com/GarethClarridge/crockenhill/issues/1523) and [#1524](https://github.com/GarethClarridge/crockenhill/issues/1524).
- Move a timestamp across each old limit with audio held fixed. Separately vary a pause, word,
  held note or outro while keeping ownership fixed. The edit should track the actual event.
  Include contrasts where changing the speaker or inserting another lyric should change the edit.
- Reserve services unseen during development, separated by service rather than clip. Include
  recording eras, quiet and noisy rooms, different speakers, overlapping items and incomplete
  evidence. Preselect the sample and pass criteria. Compare finished clips blind where possible
  against the source, including unchanged controls. Record listening separately from machine flags.
  Coordinate with [#1468](https://github.com/GarethClarridge/crockenhill/issues/1468), [#1469](https://github.com/GarethClarridge/crockenhill/issues/1469) and [#1470](https://github.com/GarethClarridge/crockenhill/issues/1470).

### Running it

```bash
scripts/ruled-endings/capture-archive.sh before 9     # every whole-service recording, about 7 minutes
scripts/ruled-endings/capture-archive.sh after 9      # again, once the code has changed
vendor/bin/sail php scripts/ruled-endings/compare-archive.php before after > storage/scratch/comparison.json
```

Name a few runs after the number of shards to try a change on them in seconds. Take both captures
the same way. A refactor must pass with `--parity`, which allows no difference at all. The capture
asks the services the pipeline asks, including the trims `ExtractSermon` makes after planning, and
gives every output an outcome and a reason.

### Moving the word timings

```bash
DRIFT=late:0.1 scripts/ruled-endings/capture-archive.sh late 7     # or early:0.1, or mixed:0.1
```

This moves every saved word time by that much, never outside the audio that was transcribed. The sound is not moved and
nothing is saved.

**Result, 29 December, 0.1 s late and early** (2,698 outputs, 5,558 edges, #1548's changes included):

| | Late | Early |
|---|---:|---:|
| Edges that move more than 0.5 s | 369 | 378 |
| Outputs that change between ready and held | 15 | 33 |

Many of the moved edges are songs whose saved timings are filed by exact cut time, so a moved cut finds none. Those count
as missing inputs, not as sensitivity. For spoken outputs with complete evidence, 221 different moved edges were
transcribed: 149 keep the same words and **72 change them** (47 starts, 25 ends). So a tenth of a second can still change
what a listener hears. The usual loss or gain is one opening or closing sentence.

### Checking later corrections · [#1564](https://github.com/GarethClarridge/crockenhill/issues/1564)

Parts 1–3 merged through [#1571](https://github.com/GarethClarridge/crockenhill/issues/1571). The reviewer change is present in local commit
`8f94874a9`. Verify the target branch before treating it as shipped. Exercise a clip ending
before and after the detected boundary, a straddling line and a missing clip. Match the words
to playback, distinguish proposed text, and verify editable bounds after reopening the review.
A row hash difference requires investigation even when playback matches. Compare stored JSON
and the values loaded for hashing without weakening the parity test.

Use this comparison for the protection fixes. The 28 December scratch replay counted 1,340 sermon
resolver calls, but 874 were audio recordings that never reach this planner. Of the 459 current
whole-service recordings, 361 have a planned sermon, 96 lack word timings and 2 have no sermon section.
Separate missing evidence, unresolved decisions and publication eligibility. Compare proposed
cuts with stored candidate provenance separately from comparing planner versions. A review
screen discrepancy needs a case where the reviewer actually sees the affected evidence.

Check required speech intervals even if the initial placement already included them. Verify
coverage across the union of each output's final spans after joins, excisions and extraction
trims. Record any explicit operator exception. For a song moved past dependent speech, protect
the earliest permitted opening while allowing a later start and an independent end edit.

## 4. Distinguish talking from singing · [#1547](https://github.com/GarethClarridge/crockenhill/issues/1547)

In `SongEndOutro`, separate locating a voice near an estimated word time from following a voice
already sounding when removal starts. For **We Are Here To Praise You** (1227 §2794), the
measured gap was 1.595 s. The shared one-second setting controls both decisions.

| Isolated replay | Removal from (s) | Clip end (s) | Fade (s) |
|---|---:|---:|---:|
| Disable the E38 correction | 170.095 | 172.300 | 2.205 |
| E38 baseline | 168.500 | 172.300 | 3.800 |
| Increase only the initial step-back to 3 s | 168.500 | 172.300 | 2.205 |
| Increase only the onset search to 3 s | 164.000 | 170.300 | 5.800 |

Across the [92 songs affected by the combined trial](OUTPUT-EDGE-INVESTIGATION-2026-12-25.md#which-use-of-one-second-matters),
changing the search alone reproduced all combined end and removal decisions. The step back
alone changed five fades without moving either boundary and changed all three fields on
§216555. Include that exception and §2698 when testing interactions.

The controlled voice returned at 5 s. The initial correction found it at lags through 1 s and
missed at 1.1 s. The additional guarded correction succeeded at 1.8 and 3 s but missed at 3.1
and 5 s. Simply widening the latter to 60 s shortened §2059 by 6.8 s and §2814 by 6.1 s
(the latter previously accepted), and removed voice suppression on §175597.

**Candidate to evaluate.** Follow voice runs back to an observed onset. Protect aligned lyrics
and the last sung phrase. Compare speech with singing and choir across the candidate interval,
using agreed words, accompaniment and the local rise from quiet to check attribution. Locate
the speaker's breath separately. If speech overlaps the outro, preserve the instruments until
their observed decay and listen for speech leaking through separation.

Of 21 selected voice returns, 12 had corroborated lyrics. Among the remaining nine, the six E38
candidates had peak speech above peak singing or choir. The other three showed the reverse.
This reproduces six decisions on the examples that suggested the comparison. Five corrected
clips had been heard as right. §216555 needed a further breath correction. Include §939,
where talking was heard but the original plan had no removal.

A separate check had stems for 18 of 20 December cases. Combining an observed voice return
with the score comparison and lyric protection flagged all four explicit speech complaints and
one accepted ending. One further ambiguous answer mentioned speech. Five-second classifier
windows can include the next speaker. Treat this as a hypothesis and test uninterrupted singing,
partial words, simultaneous voices, missing lyrics and missing stems before changing E38.

## 5. Preserve complete spoken thoughts · [#1548](https://github.com/GarethClarridge/crockenhill/issues/1548)

In a synthetic talk, sound began at 5 s. With a timestamp 1.00 s early, `SmearedStart` placed
the cut at 4.5 s. With the same sound and a timestamp 1.01 s early, it left the cut at 7 s.
Extending the tolerance to 3 s reproduced the jump at 3.01 s.

- Align sequences across decodes. Use agreement on neighbouring words, observed pauses and
  local levels to find the actual sound of a stretched or stacked word. Preserve uncertainty
  when decodes disagree. A long word alone cannot prove a timing error.
- Follow the first and last words to their acoustic boundaries. Distinguish a rhetorical pause
  from a handover using sentence completion, adjacent item text, another voice and music.
  Include repeated Amens, introductions, dead feed, passages paired with talks and split joins.
- Revisit 997 §1202 (5.013 s earlier, competing opening fragments), 1004 §4843 (5.28 s
  earlier), 1127 (10.44 s earlier), 1034 (8.51 s later, risking the opening question) and
  1314 §3990 (11.68 s earlier, restoring a numerical match). Listen before judging any change.

For E39, coordinate with [#1564](https://github.com/GarethClarridge/crockenhill/issues/1564).
Use the same evidence when requesting word timings and placing the ending. Check the words
after a title within the same sentence as well as later sentences. Of 20 transcript matches
on 28 December, only five returned plans. Keep the other 15 visible as evidence gaps.

**Timing validation ([#1561](https://github.com/GarethClarridge/crockenhill/issues/1561)).** Test stretched words, collapsed consecutive timestamps,
valid silence and an exhausted retry budget with a fake provider. Vary the input window on
retry. Exclude unusable timings from placement and hold uncertain cuts. Check for speech
before moving forward. Test a recording that resumes mid-sentence separately and retain a
reading’s only announcement. Compare changed outputs under §3 before acceptance.

**Assumed word length removed, 29 December.** No rule now assumes 0.33 s for a mistimed word. A drawn-out word is placed
before the next word by its number of letters, at the pace that speaker is talking. That place is an estimate, so it
cannot show that a start falls inside a word. The 1.0 s pause between two sounds (`SmearedStart::PAUSE`) stays: every
value tried from 0.5 to 3.0 s changed some cuts, and nothing better was found to replace it.

### Simplify the spoken-start decision

Make this a separate maintenance change under #1548. Start where the retry rule predicts the
later quiet trim. Keep specialised measurements and give one place responsibility for applying
adjustments in order and enforcing protections. A maintainer should be able to find the
effective start, what limits further movement and the decision history independently. Some
rules amend an earlier entry and others append one. Sections 500327 and 4601 show why reading
the last entry cannot reliably identify the opening.

Demonstrate that the retry no longer needs to anticipate a later rule and that common checks
have one owner. Trace ordinary, operator-set, failed-recovery and dead-feed openings. Use §3
to verify identical plans, stored audit format, answer identities, evidence requests and review
outcomes. Keep changes to the placement rules separate so regressions can be attributed.

## 6. Follow the music and then choose the edit · [#1549](https://github.com/GarethClarridge/crockenhill/issues/1549)

Trace the first soft notes, accompaniment, sustained pitches, rests and final decay against the
local noise floor. Use neighbouring lyric order, announcements and music continuity to separate
consecutive songs. Test hum, applause, clicks, dropouts, abrupt source endings, speech over
music and exceptionally long introductions and outros. Include 1295 §3768 (30.33 s shift)
and 1256 §186711 (20.64 s). Check short missed passages as well as the largest moves.

Report the first and last attributable sound independently of how much quiet the edit keeps.
When the desired margin does not fit, protect the words and notes first. If two items overlap,
evaluate the mix and both outputs. A shorter wait alone is no evidence of a better opening.

## 7. Acceptance and retirement · [#1545](https://github.com/GarethClarridge/crockenhill/issues/1545)

Use §3 for each replacement. Keep the previous rule available for comparison during evaluation.
For a reported fault, reproduce it before changing behaviour. Run focused PHPUnit coverage,
the existing ruling checks and repository quality gates. Investigate every lost approval,
including silence-only moves and changed mixes at identical times. Record independently heard
improvements, regressions, unresolved cases and the effect on evidence requests and reviews.
Reject changes with unexplained loss of accepted content. Revert the affected change if it
regresses. Preserve source evidence and hand decisions.

Repeat the inventory on the final code. Remove superseded thresholds and redundant fallback
paths. For every surviving value, show the real technical constraint, validated measurement
or explicit editorial decision and the test proving it cannot silently decide content ownership.
If an event still cannot be established, record the missing evidence against the parent issue
and leave it open. Zero observed changes alone never retires a proxy.
