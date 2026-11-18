# Audio-Only Service Runs for the 2003–2013 Recordings

**Date:** 2026-11-17
**Status:** Plan only. Nothing built. §2 measured and Q1–Q4 settled 11-18.
**Origin:** Operator, 2026-11-17, after the speaker-library listening (video plan W12 step 4): "the much
older 'sermons' might benefit from being put through the whole pipeline, as some of these appear to be
whole services. Also audio quality is sometimes poor and could be improved."
**Related:** [video plan](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md) W12 ·
[silent-source exclusion](SILENT-SOURCE-EXCLUSION-AND-ALERT-VISIBILITY-2026-09-01.md) ·
[music and silence detection](MUSIC-AND-SILENCE-DETECTION-2026-09-25.md)

## 1. Goal

Put each 2003–2013 recording that holds more than a sermon through the same service pipeline the
weekly livestream uses, so its sermon is cut on the preacher's own words, its songs and readings become
sections, and its published audio gets the same treatment as every other recording. No historic-only
behaviour: every change is one the weekly pipeline could take (an audio-only service, e.g. a week the
camera fails).

## 2. Evidence

| What | Result | Source |
|---|---|---|
| Recordings | 773 from 2003–13, all audio-only MP3, imported by ID3 tag as sermons | `sermons` |
| Length | 48 under 25 min, 619 at 25–45, 131 at 45–60, 7 over 60 | `sermons.duration` |
| Midpoint not preaching | 13 of 49 heard (9 songs, 3 noise or static, 3 Bible readings). The 49 were chosen because the voice disputed their tag, so this overstates the corpus rate | listening 11-17 |
| Songs inside recordings | **113 of 773 hold at least one song** (a run of ≥ 60 s where music, singing or choir scores ≥ 0.5): **68 hold two or more** (median 9.8 song minutes; 17 in December, carol services), 45 hold one (24 of those in the last 15 %, a closing hymn). By year: 10–21 a year 2003–09, then 6 (2010), 2, 2, 0 (2013) — the later files were cut to the sermon. Every recording the operator heard as a song (38, 40, 141, 142, 214, 241, 479, 565, 592) is among the 113; none of the 137 sermon-only recordings from 2014 on has one | `storage/scratch/speaker-library-20261117-w12s4/songs.py` → `songs.json` (AudioSet AST timelines, 5 s windows) |
| Silence padding | **10 recordings, all 2009 Steve Marchant.** Mostly silent (1–11 audible minutes, then digital silence to full length): 498, 514, 516, 518, 535, 540. 3–17 silent minutes: 493, 511, 537, 545 | `storage/scratch/enhance-spike-20261117/profile-corpus.json` (per-minute levels, all 773) |
| Flat-level recordings | **10 recordings, all 2003 Bryan Martin**, Sept–Dec: 37, 53, 55, 56, 58, 59, 60, 61, 62, 63 (under 6 dB between quiet and loud across the whole file). In the trial, 60 kept its untreated version and 57 heard no difference | as above |

The silence-padded and flat recordings are defects of the source, not of this pipeline. They need their
own outcome (§5) whatever is decided here.

## 3. What already works on audio

- **Detection is audio-only already.** `ClassifyServiceAudio`, `DetectServiceStructure`, both
  `ProjectLivestreamServiceStructure` passes, song matching and merging, `ProposeSectionTalkTypes`,
  `TranscribeOutputEdges`, `IdentifySpeaker`, the transcript and analysis jobs read audio or text only.
- **The front end only needs a file ffmpeg can read.** `GenerateRmsLog` and `TranscribeFullService` call
  it a "source video" and validate it as one, but read it through ffmpeg.
- **Upsert exists.** `SermonCreationService` matches an existing sermon by (date, service, content type),
  keeps manual edits and identity fields, and refuses a downgrade (livestream > video > audio). An
  audio-only service run would refresh the existing audio sermon in place rather than duplicate it.
- **Published speech treatment exists** (`audio_treatment.speech`: denoise chosen by pause level, then
  loudness to −16 LUFS), applied inside the cut.

## 4. What is missing

1. **Entry point.** A run kind for an audio-only service source: upload or historic import, validation
   as audio, `source_kind = audio` recorded on the run.
2. **Media cut.** `VideoExtractionService::extractMedia()` cuts video and audio together; it needs an
   audio-only mode (no video stream, the same treated public audio). `ExtractSermon` and
   `PrepareSectionPublicationCandidates` call it.
3. **Video-only steps skip, by rule rather than by failure.** `AssessSermonVideoQuality`,
   `GenerateThumbnail` (an audio sermon gets the branded default, as uploaded audio does now),
   `AwaitHistoricSermonVideoStorage`.
4. **Song sections without video.** Song clips are `song_videos`. An audio-only service has no video;
   the song's audio is published as a clip (Q2, settled 11-18).
5. **Richness.** An audio-only service run must rank above a plain audio sermon (it cuts better) and
   below video. Today both are "audio".

## 5. Defects of the source: operator rulings 11-17

**R1. An incomplete recording is treated as a recent one would be:** the existing `partial_recording`
flag (the public page and podcast say "Only part of this sermon was recorded."). It is hand-set today
because a cut's edge cannot tell a deliberate sermon-only file from a lost ending; **trailing digital
silence can be told**, so the pipeline should set the flag itself when a recording's audible audio ends
well before the file does, and trim the silence. Same rule for weekly and historic. Applies to the 10
silence-padded 2009 recordings (§2). No flag is flipped by hand locally; production's copies follow the
same path when they are reprocessed or released.

**R2. A sermon's record has value without a usable recording**, if only to keep the gap in a series
visible. This applies to new recordings as much as old: a service whose recording is silent or lost should
still produce the sermon record (date, service, preacher, title, passage, series) with no media and a
"no recording" note, not nothing. Today the silent-source exclusion ends such a run with no sermon. The
public sermon page already renders without a player; the podcast feed must skip media-less sermons (an
item needs an enclosure); listing and series pages need the note. To build: where the record's facts come
from when the audio cannot supply them (order of service, the catalogue, the ID3 tag), and the note.

- **Flat-level recordings** (the 10 from 2003): complete, not partial. The operator heard speech in 60 and
  57; 37's midpoint had none. They stay published as poor-quality recordings unless listening finds no
  recoverable speech, which R2 then covers (record kept, media withdrawn).
- **Speaker embedding** counted duration, not sound, so 498 was embedded from silence. Windows should be
  chosen from classified speech (W12 step 4 follow-up).

## 6. Audio quality

**Trial 11-17** (page `9CUhz8LEt3voV3uuLAs2JU`; evidence `storage/scratch/enhance-spike-20261117/`, answers
decoded with `versions.json`). 15 clips of 45 s classified speech: 13 of the noisiest 2003–13 recordings
and 2 typical controls, each untreated, as published now (`audio_treatment.speech` decisions: denoise by
pause level, then loudnorm), and through DeepFilterNet3 (spike in a throwaway container, nothing added to
the app), all at −16 LUFS, blind A/B/C, 1×.

| Pause level vs loudness | Clips | Operator chose |
|---|---|---|
| ≤ −10 dB | 838, 323, 374, 470, 539, 684, 750, 799 (control) | **model, 8 of 8** |
| −7 to 0 dB | 33, 141, 189, 190 | model (33), untreated (141, a family service), no difference (189, chatter), can't tell (190, static) |
| > 0 dB (noise louder than speech) | 60, 57 | untreated (60), no difference (57) |
| −32.6 dB (clean control) | 576 | can't tell |

The current published treatment was chosen **0 of 15**. The model never lost a clip whose speech sits
clearly above its noise, and did no audible harm to either control; where noise matches the speech
nothing recovers it. Candidate rule: the model replaces `afftdn` inside `denoise_by_pause` for parts at or
below about −10 dB; above that, as now. 13 noisy clips cannot place the line precisely.

Before adoption: (1) the DeepFilterNet Python package needs torch 2.0's torchaudio API, which conflicts with
the image's pinned torch 2.15 (ECAPA). **Standalone Rust `deep-filter` 0.5.6 tested 11-17** (release
binary, sha256 `14e02a1c…57166` for aarch64 Linux; static x86_64 musl build also published; no torch):
with `-D` it aligns sample-for-sample with the Python output, correlation 0.94–0.9999, difference −8 to
−39 dB relative to the signal, largest on the noisiest clips (189, 57, 374, 750, 190, 838). CPU 0.31× real
time single-threaded (~12 min per 40-min sermon). Not bit-identical, so the six were A/B'd blind
(page `9MH6fkWUPqvxaKznwSqGKG`, 11-17): **Rust better on 374 and 750** (both model wins in the trial),
no difference on 838 and 57, different-but-neither on 189 (background chatter) and 190 (no audible speech
in either). The binary is never worse, so the trial's verdict carries to it and the torch conflict is
avoided: **the binary is the candidate to adopt**. It also offers
`--atten-lim-db` (cap the attenuation), a natural knob for the boundary band, and a LADSPA plugin FFmpeg
could load inside the existing treatment chain; (2) a second blind round, using the binary, at the boundary (−15 to −5 dB) and on weekly 2024–26 audio (**done 11-18**, below);
(3) approval of the new dependency. CPU cost measured at ~0.12× real time (~5 min per 40-min sermon).

**Round 2, 11-18** (page `Td6zkYX54uDBSb2btbD5yu`; evidence `storage/scratch/enhance-spike-20261117/round2/`, answers
decoded with `versions.json`). 15 clips of 45 s, each as published today, `deep-filter -D` (full) and
`deep-filter -D -a 20` (capped at 20 dB removed), blind A/B/C at −16 LUFS, 1×.

| Clips | Pause level | Operator chose |
|---|---|---|
| 10 archive 2003–09 (64, 85, 380, 240, 52, 544, 243, 86, 300, 324) | −15 to −6 dB | **full 8**, capped 1 (85, −6.4 dB), no difference 1 (86) |
| Weekly 1107, the band | −14.0 dB | no difference |
| Weekly controls 1081, 1088, 961, 990 | −32 to −51 dB, and gated | no difference on all four; on 1081 and 1088 the version noted as worse was **today's** (`nr=12:nf=-50:tn=1`) |

Across both rounds the model at full strength has not lost a clip whose speech sits 5 dB or more above
its noise (16 of 18 won, 2 no difference), and it did no audible harm to any of 6 clean or gated controls,
where today's treatment was the one heard as worse. The cap won once, at the edge of the band; it
earns no place. Weekly audio rarely needs rescue (of 239 weekly sermons with service audio, 95 are gated, 142 sit at −80 to −20 dB, 2 at ≥ −20 dB; `round2/weekly-scan.json`), so for weekly
the case is that the model is no worse than today and simpler.

**Recommended rule:** `deep-filter -D` at full strength replaces both `afftdn` tiers in `denoise_by_pause`
for speech parts with pause level at or below −5 dB, weekly and historic alike; above −5 dB (noise as
loud as the speech) the part is left untreated, as round 1 found nothing recovers it. Loudness to
−16 LUFS after, as now. Needs the dependency approval below; the static x86_64 musl binary runs in the
production image without torch.

## 7. Decisions for the operator

- **Q1. Which recordings. Settled 11-18 (operator): all 773.** Songs are not the only gain: every recording also gets
  its pre- and post-service chatter and silence trimmed, `partial_recording` set where it stops short (R1), the
  published speech treatment (§6, applied inside the cut), and a full-service transcript, songs included, which
  the boundary work needs. A sermon-only file should come out as the same sermon with cleaner edges; the canary
  (§8 step 4) takes recordings from all three groups in §2 (two or more songs, one song, none) to check that.
- **Q2. Songs from audio-only services. Settled 11-18 (operator): audio clips.** The song is published as an audio
  clip cut on the same song rules as video clips, and recorded as sung.
- **Q4. Adopt `deep-filter`. Settled 11-18 (operator): yes.** The static x86_64 binary, pinned by version and
  sha256 and baked into the image, replaces both `afftdn` tiers in `denoise_by_pause` outright by the §6 rule (no
  switch kept); the CLI rather than the LADSPA plugin, because the CLI is what was heard. Tests pin the treatment
  chosen per pause level and the binary's checksum. Weekly and historic alike.
- **Q3. Re-cutting already-public sermons. Settled 11-18 (operator): yes, once two conditions hold.**
  (a) **Everything is archived first.** Before any re-cut replaces published audio, a copy of every production
  sermon media file, all years, is held outside production and checked by size and sha256 against a listing taken
  from production. The 2014–2020 recordings exist only on production (the local database has none between 2014 and
  2019), so this is a production action (PROD-ACTIONS item 8), not a local check. (b) **Each new cut is reviewed
  like any other run**, and a re-cut much shorter than the sermon it replaces is held for review rather than
  published (weekly too: a large loss of length is as suspect as a downgrade in richness).

## 8. Order of work (when told to start)

1. ~~Finish §2's measurements; settle Q1–Q4~~ (done 11-18). Archive of production sermon media verified (Q3a)
   before step 5 publishes anything.
2. Audio-only extraction mode, with tests, used by `ExtractSermon` and section candidates.
3. Run kind, intake validation and the video-only skips, with tests.
4. Canary: 10 recordings through the pipeline on a clone (from each §2 group: two or more songs, one song, none), listening page for the cuts.
5. Measure against the canary's ruled answers; then the rest in passes, as the video corpus was.
