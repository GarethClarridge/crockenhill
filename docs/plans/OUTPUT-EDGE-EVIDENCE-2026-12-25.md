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

### What each duration decides

Traced in the code on 1 January 2027. Each name is a class in the file of the same name, and values are seconds.
A value with more than one meaning has a numbered entry for each. All the classes are under `app/Services`.
Plain numbers written in the code are marked *inline*.
**Varied** marks the limits the tests added with this table move across.

**Shared limits (`OutputEdges/EdgeTimings`)**

| Limit | Used by | Event it stands for |
|---|---|---|
| `CUE_BOUNDARY_TOLERANCE` .05, `SENTENCE_START_SLACK` .05 | most edge rules; `SentenceStarts`, `SentenceStart`, `SmearedStart` | two times are the same place |
| `ANCHOR_REACH` 2 | (1) `WordPause`, `HeardOpening`, `AudibleCueOpenings`, `NextLine` (2) `WordPause`, `HeardStart`, `SilenceOrSpeech`, `OpeningInvitation`, `SongOpeningSentence`, `WordHeardElsewhere`, `NextLine` | (1) a heard word belongs to this line (2) a word this long is stretched, so its times are not trusted |
| `SONG_END_REACH` 30 | (1) `SungWords`, `SilenceOrSpeech`, `SpeechOverMusic`, `SpeechAfterSong` (2) `SongsMusic`, `SongChangeDip` (3) `AnswerIdentity` (4) `SilenceOrSpeech::HELD_WORD_REPEATED_CUE` | (1) how far to look for what ends the song (2) another song is next to this one (3) which evidence an answer depends on (4) the same line said again nearby |
| `SONG_END_LEAD` .5 | `SpeechOverMusic`, `SpeechAfterSong`, `SongCutBefore` | a line starting just before the cut is the speech after it |
| `SPOKEN_END_TAIL` .3, at most half the pause | `SpokenEndTail`, `LastLineSounds`, `SplitJoin` | the last word dies away |
| `DROPPED_WORD_REACH` 1, `DROPPED_WORD_QUIET` .15 | (1) `DroppedWords`, `SentenceStarts` (2) `LastWordSounds`, `SentenceTheRecordingJoins` use the quiet alone | (1) a word with no time of its own has ended (2) the voice has stopped |
| `LAST_WORD_REACH` .3 **Varied** | (1) `LastWordSounds` (2) `PastTheSongsLastNote` (3) `SentenceTheRecordingJoins` | (1) the word sounds past its timed end (2) the song still sounds at a spoken start (3) the join is quiet |
| `SONG_END_FADE_MIN` 1.5 | `SongFade`, `LastNote`, `TailSpeech` | no event: how the fade should sound |
| `LONGEST_HEARD_WORD` 1.5 | `SungWords`, `SilenceOrSpeech`, `HeardOpening` | longer is a held note or a stretched time, not a spoken word |
| `LONGEST_SPOKEN_WORD` 1 | `SentenceStart`, `SentenceStarts`, `AudibleCueOpenings`, `LastWordSounds`, `SmearedStart`, `SongCutBefore`, `SilenceOrSpeech`, `DecodedWords` | the word's times are at speaking pace |
| `OBSERVED_GAP` .1 | (1) `WordPause`, `HeardOpening`, `DroppedWords`, `LastWordSounds` (2) `SpokenOpening`, `OpeningSentenceTail`, `SermonExtractionPlanResolver` | (1) nothing is said between two words (2) the sound levels have no hole |
| `OBSERVED_PAUSE` .5 | `AudibleCueOpenings`, `HeardOpening`, `SpokenOpening`, `ReadingHandover`, `DecodedWords` | the speaker paused, so a new sentence can open |
| `AMEN_QUIET_SECONDS` 1 | (1) `ClosingAmen` (2) `PastTheSongsLastNote` | (1) the congregation has finished (2) the song has finished |
| `FIRST_WORD_LEAD` .5 | (1) `SentenceStarts`, `SmearedStart`, `OpeningQuiet`, `ClosingAmen`, `SplitJoin`, `ReadingHandover`, `OpeningSentenceTail`, `SpokenOpening` (2) `AudibleCueOpenings`, `SpokenOpening` | (1) room left before the first word (2) the cut is at the line's opening |
| `FIRST_WORD_QUIET_REACH` .5 | `SentenceStarts`, `PastTheSongsLastNote` | where the quiet before a first word is looked for |
| `DEAD_FEED_SECONDS` 2 | (1) `OutOfDeadFeed` (2) `SongMusicEdges` (3) `AudibleCueOpenings` | (1) the feed was lost (2) a wait before the first note worth removing (3) the recording opens during speech |

**Spoken starts and ends (`OutputEdges`)**

| Limit | Event it stands for |
|---|---|
| `SentenceStart::SENTENCE_START_PAUSE` .5; *inline* .5 to .1 before the word | a pause that separates sentences; room before the word. Pause **varied**, its exact limit not |
| `SentenceStarts::WINDOW_FIRST_WORD` .2 | the word was timed by the edge of its audio window |
| `SmearedStart::PAUSE` 1 | (1) separate runs of sound (2) enough quiet before an opening (3) a faint sound is someone else |
| `SplitJoin::SPLIT_START_MARGIN` 1, also `SpokenOpening` | room after dead air |
| `HeardStart::MUSIC_MOVE_SECONDS` 1 | the start jumped over music |
| `OpeningInvitation::OPENING_MARGIN_PAUSE` .5, `SongOpeningSentence::SONG_START_SENTENCE_PAUSE` 1 | the invitation, or the song's spoken opening, is its own sentence |
| `ReadingHandover::SENTENCE_GAP_SECONDS` 5; *inline* 12 | the reader walks to the front; how much of the reader's opening to compare |
| `OpeningSentenceTail` *inline* 1.5; 2 before and 1 after; 1; .1 | the first line is at the cut; where a muted microphone comes back; it was muted; the line ends |
| `SpokenOpening` *inline* 1.5 | which lines are left after the cut |
| `SentenceTheRecordingJoins::RECORDING_OPENING` .5 | the clip opens with the recording |
| `LastWordSounds` level .6, linger .05, frame .02 | the voice is still up; it is dying away; one sample |
| `NextLine` drift .5, clipped word .2, next word 3 | line and word times disagree; the word was clipped; the next line follows |
| `SentenceStop` at the cut .6, `ClosingSongAnnouncement` *inline* .3 | the sentence stops at the cut; the line belongs to the end |
| `ClosingAmen::AMEN_QUIET_REACH` .3, `WordHeardElsewhere::SAME_WORD_GAP` .1 | the Amen's own quiet; one word heard twice |
| `SoundLevels` `SAME_WORD_QUIET` .1, `ONSET_DIP_REACH` .25, `HEARD_SECONDS` .1 | the same word goes on; a dip before a new word; a sound, not a click |
| `PastTheSongsLastNote::SONG_TAIL_REACH` 10 | how long a song may run into a spoken start |

**Where a song ends**

| Limit | Event it stands for |
|---|---|
| `SoundLevels` `SONG_END_SILENCE_SECONDS` 1, its tail .3, `SONG_END_QUIET_SECONDS` .25 | (1) the song has stopped (2) the music has really come back; the ring of the last note; a gap between sounds |
| `SilenceOrSpeech::SONG_END_PAUSE_REACH` 1, `SongCutBefore::SONG_BEFORE_REACH` 2, `SungWords::SONG_END_INSIDE_REACH` 30 | how far back into the singing each may look |
| `SongFade::SONG_END_FADE_MAX` 4 | no event: how the fade should sound |
| `SongEndSpeechOnset` slides −9, −7, −5, −3, each 12 long | four audio windows, so a word must be heard in more than one |
| `AgreedEdgeWords` `EDGE` 1, `TOLERANCE` .4, `WORD_SECONDS` 1, `AFTER_PAUSE` .8 | placed by the window's edge; the same word heard twice; speaking pace; the longest a word is taken to last. The last is also used by `WordTimedCues` |
| `SongEndSpeechOnset` `RUN_GAP` 1.5, `BEFORE_CUT` .5, `MUSIC_AT` .5 | one run of speech; the run reaches the cut; music plays after it |
| `SongEndSpeechOnset::LEAD` .3, also `AgreedSpeech`, `SongTailSpeechOnset`, `SongEndOutro`, `SongMusicEdges` | room before the speaker's first word |
| `SongTailSpeechOnset` slides −22 to −4 (12 long), wide window −22 to +6 | the same, looking further back |
| `SongTailSpeechOnset` `AGREED_RUN_GAP` 1.5, `WIDE_RUN_GAP` 1, `JOIN_SECONDS` 3, `GATE_SECONDS` 2 | one run of speech; runs that belong together; it opens in speech |
| `SongTailSpeechOnset` `AGREED_MARGIN` 1.5, `WIDE_MARGIN` .5, `LINE_DRIFT` 1 | how far the two kinds of evidence may disagree about the same words. The first is **varied** |
| `SongTailSpeechOnset` `OUTRO_LOOKBACK` 15, `OUTRO_FADE` 1.5, `OUTRO_DECODE_SECONDS` 14, `BEFORE_END` .5 | the search for speech over an outro, and its fade |
| `SongTailLastLyric` `AGREE` .4, `EDGE` .25 | the same lyric heard twice; placed by the window's edge |
| `SongEndSpokenWords` *inline* .03, .011; 1 and .5 | a real word; words stacked on one instant; the word is at the change of speaker |
| `SongEndStems` 8 before, 16 after | the audio whose voice and instruments are separated |
| `SongEndOutro::PAUSE_TO_SPEECH` 1 **Varied** | (1) how far round the speaker's first word the voice is searched (2) how far back from there the voice is followed |
| `SongEndOutro::PAUSE_SECONDS` .3, also `SpokenOutroRemoval` | (1) the singer stopped (2) a breath before talking. **Varied** |
| `SongEndOutro` `VOICED_SECONDS` .2, `TALKING_HELD` .3, `SUNG_PHRASE_SECONDS` .5 | a voice, talking, or a sung phrase, not a noise |
| `SongEndOutro` `TALKING_BEFORE_REMOVAL` 3, `TALKING_WINDOW` 2.5, `TALKING_QUIET_BEFORE` 1.5 | enough talking to remove; where it is measured; the quiet before it |
| `SongEndOutro` `OUTRO_REFERENCE` 3, `OUTRO_GONE_FOR` 1, `SONG_LEVEL_FROM` 8 to `SONG_LEVEL_TO` 1.5 | how loud the outro was; it has gone; how loud the song was |
| `SongEndOutro` `SOUND_HELD` .6, `AUDIBLE_HELD` .5, `SOUND_GONE_MARGIN` .3, `SOUND_GONE_MOVE` .3, `SOUND_GONE_FADE` .5 | the sound is real; it has gone; the edit that follows |
| `SongEndOutro` `LEAD_IN` 4 (also `LastNote`), `CLICK` .1, `DIRECTION_FADE` .8, `RECORDING_CUT_FADE` 3, *inline* 1.5 | no event: how the fade should sound |
| `SongEndOutro::WORDLESS_PAUSE` 4, `SINGING_PAST_THE_CUT` 3 (also `SongPublicationBoundaryEvidenceService`) | a wordless voice after the song; singing was cut off |
| `SongEndOutro` *inline* −6 to +2; 12 and 9; 1.5 | the voice read round the speaker's first word; how near a spoken direction must be; where the voice may come back |
| `LastNote` `LONGEST` 30, `VOICE_HELD` .3, `LEAD` .1 | the longest last note; a voice is up; room before it |

**Following a song's music (`SongMusicEdges` unless named)**

| Limit | Event it stands for |
|---|---|
| `SustainedNotesTrack::LONGEST_REST` 1 **Varied** | (1) the music has ended, not rested (2) a hum just before a chord is part of it |
| `SustainedNotesTrack` `LONGEST_BREAK` .3, `HUM_SECONDS` 5 | a note goes on; mains hum, not music |
| `LONGEST_OUTRO` 30 **Varied** | music after the singing is still this song |
| `BETWEEN_SONGS` 10 | the next song's introduction starts here |
| `MISSED_ENDING` 2.5, `MISSED_INTRODUCTION` 3.5 | music was left out. Smaller amounts stay left out |
| `KEPT_SILENCE` 6.5, `KEPT_WAIT` 5, `KEPT_TALKING` 1 | silence or talking was kept and should go |
| `REACH` 12 windows; `AudioTimeline` windows are 5 each, so 60 | how far the music is followed |
| `MUSIC_CARRIES_ON` 3, `MUSIC_UNDER_LAST_WORDS` 1 | the music did not stop; it is under the last words |
| `TAIL` .3, `LEAD` .2 (also `SongMusicEdit`, `LastNote`, `SongsMusic`) | the last note rings; room before the first |
| *inline* 4.5 back and 2 on; 1.5; 1.5 | where the last note is looked for; room before the next song; one run of talking |
| `SongMusicEdit::ROOM_NOISE_PREFERENCE` 1 | no event: an edit too small to make |
| `SongStartGap` reaches −14/+6 and −11/+9 | two audio windows round the start |
| `SongStartGap` `AFTER_WORD` .3, `SOFT_OPENING` 1.3, `FINISHES_WITHIN` .25 | the last spoken word has died; a soft first note; the word finishes in time. The first is **varied** |
| `SongChangeDip` 30, 20, 45 and 15, 30, 5; `SoundLevels::quietestSecond` *inline* 30 and .5 | transcript reach; a stretched line; search before and after; shortest song; least move; the level a dip is judged against, and the middle of its second |

**Joins and lost sound**

| Limit | Event it stands for |
|---|---|
| `JoinSplit::MINIMUM_GAP` 6, also `SpokenOpening` | nobody speaks across the join |
| `JoinSpeechMeasure` `MINIMUM_RUN` .3, `CARRY` .15, `WORD_PADDING` .25, `END_INSIDE` .05, `START_INSIDE` .08, `FAR_SIDE` .02 | real speech; one phrase; a word's blurred ends; a word is cut into |
| `JoinSpeechMeasure` `REACH` 30, `JoinSpeechEvidence` `REACH` 35 | how far round the join is read |
| `JoinDenoisedLevels` frame 1024/48000, warm-up 235 frames (about 5), tail .5 | the noise filter's own delay |
| `DependentSongOpening` remaining 30; *inline* .3, 40, 15, .5 and 1 | enough song left; the talk that belongs to it; the longest window; room after the new start |
| `OutOfDeadFeed` `DEAD_FEED_RUN_SECONDS` .5, `DEAD_FEED_LEAD` .3 | sound has come back; room before it |
| `DeadFeedInsideSection` `MINIMUM_SECONDS` 15, `EDGE_TOLERANCE` 1, also `DeadFeedExcision`, `SpokenOpening`, `SermonExtractionPlanResolver` | (1) a stretch worth removing (2) enough of an item was lost (3) enough is left |
| `media-processing.video_quality.probe` frozen 20, black 5 | the picture was lost too |
| `UnresolvedIntervals` reach .5, same cut .01 | a doubt belongs to this edge |

**Evidence windows, the sermon plan and the final trims**

| Limit | Event it stands for |
|---|---|
| `OutputEdgeDecodeWindow` pause .8, cap 15; *inline* .15 and 32 | the audio window opens and closes in a pause; a hole in the levels; how far levels are read |
| `OutputEdgeWordTimings` lead-in 15, margin 1, forward 8, at most 30, gap 1; *inline* 1 each side | which words an edge is judged on |
| `DecodedWords` `SMEARED_ANYWHERE` 3, `STACKED_WORDS_SECONDS` .05 | the word's times are not real |
| `SpokenEdgeSentenceCheck` neighbour 2, context 20; `SentenceCheckedEdge` *inline* 40 | the text a model is asked about |
| `SermonSongIntroductionCheck` 150, 75, 5, 30, 1.5 | which song and talk to ask about; where its music starts; one line ends |
| `SermonExtractionPlanResolver` reading after handover 30, silent gap 15, between readings 90, unaccounted gap 30 | which items belong to the sermon |
| `SermonExtractionPlanResolver` source overrun 1 (also `RecordingEnd`), recording opens 5 | the section ends, or opens, with the recording |
| `media-processing.leading_quiet` lead 3, keep 1, speech window 300 (`LeadingQuietAssessment`, called by `TrimSermonLeadingQuiet` at extraction and `OpeningQuiet` for talks) | (1) a long quiet opening (2) quiet after a noise; room left; how loud this speaker is |
| `media-processing.recording_tail` minimum 15, runs into 5, margin .5, last words 10 (`RecordingTailAssessment`, called by `FlagSermonRunsIntoRecordingEnd` at extraction) | the recording has gone quiet; the sermon reaches it; room left; the last words are really the end |
| `VideoExtractionService` voice removal crossfade .15 | no event: how the edit should sound |

Section bounds are set earlier, by `SilenceSnapService` (30), `SongLyricEdgeExtension` (90, 15, 3), `SongSpeechEdges`
(25, 20), `UntranscribedSpeechBeforeSection` (10, 1), `SustainedSoundSongSections`, `SongMusicalIntroduction` and
`ServiceStructureEnsembleComposer`. Checks such as `SongLyricsOutsideSection` and `SongQuietIntroduction` can hold a
clip but never place a cut. These were listed, not traced use by use.

`SENTENCE_START_LONG_PAUSE`, `SMEARED_WORD_SECONDS`, `BREATH_BEFORE` and the limits in `ClosingSongAnnouncement` are
in the older CSV but no longer in the code.

**Not tested here:** fades, joins, `SongChangeDip`, lost feed, the two final trims, `ReadingHandover`, the sermon plan
and the earlier section bounds.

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
