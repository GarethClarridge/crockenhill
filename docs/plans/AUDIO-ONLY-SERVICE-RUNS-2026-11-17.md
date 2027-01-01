# Audio-Only Service Runs for the 2003–2013 Recordings

**Date:** 2026-11-17 · **Revised:** 2026-11-19, after the implementation review (§13).
**Status (12-31): new source discovery.** The old CBC drive contains candidates for 70 additional occasions and lossless tape transfers; reconcile the source census before the deferred audio-only rollout (see 12-31 handoff below). No dispatch or release authorised.
**Status (12-20): deferred (register G21).** Stage D was never dispatched; only the held-out selection exists
(`stage-d/`). The archive is not part of the historic import. When it runs, it is its own operation on the then-current
revision, held-out set first, under §15.3. Earlier status lines are dated evidence.
**Status (11-23):** the second implementation review (§15) found three blockers and recommends holding the 773-recording dispatch. B01–B22, including B18b, implemented through `8ef9901fb` (§11.5–§11.6). The first review recommended
holding the archive canary and weekly rollout pending the fixes and acceptance checks in §13.
Q1–Q4, Q6, Q7 settled; Q5 replaced by an automatic per-part choice, settled 11-19 (§12.3). Nothing
processed, exported or released.
**Status (11-28):** canary runs 128, 235, 241 and 511 settled by listening and ruling, and three code faults fixed
(edge answers, join checks lost on retry, no way to answer "no sermon"); see the dated notes at the end and §15.5.
Next: the checks still owed under §15.3 item 1, the one `MediaProcessingVersion` bump, then stage C parts 3–5.
**Status (11-29):** the bump is made (version 17, `7c11c5e35`); the clone is on `56f392908` and stage C part 3 is
prepared but not started, blocked only on the Staging drive (unplugged 11-29). **Order changed 11-29: stage C part 3
runs before the video plan's pre-freeze edge pass**, not after it (§15.3 item 1, notes at the end).
**Status (11-30):** the 11-29 evening attempt at part 3 is a **rehearsal, not evidence**: it found three faults, now
fixed (notes at the end). Part 3 is re-run from a clean start on the fixed revision.
**Origin:** Operator, 2026-11-17, after the speaker-library listening (video plan W12 step 4): "the much
older 'sermons' might benefit from being put through the whole pipeline, as some of these appear to be
whole services. Also audio quality is sometimes poor and could be improved."
**Related:** [video plan](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md) W12 ·
[decisions register](HISTORIC-IMPORT-DECISIONS-2026-09-03.md) ·
[silent-source exclusion](../archived-plans/SILENT-SOURCE-EXCLUSION-AND-ALERT-VISIBILITY-2026-09-01.md) ·
[music and silence detection](MUSIC-AND-SILENCE-DETECTION-2026-09-25.md) ·
[PROD-ACTIONS](PROD-ACTIONS-PENDING.md) item 8

## 1. Goal

Put every 2003–2013 audio recording (Q1) through the service pipeline the weekly livestream uses, as an
**audio-only service run**, so that each one gets: its sermon cut on the preacher's own words; pre- and
post-service chatter and silence trimmed; songs, readings and other talks as sections, songs published as
audio clips (Q2); `partial_recording` set where the recording stops short (R1); a record kept where there
is no usable recording (R2); the published speech treatment, with `deep-filter` as its denoiser (Q4); and a
full-service transcript. Already-public sermons are re-cut in place (Q3).

**No historic-only behaviour** (register G2, strengthened 24 December by G30: the import only orchestrates the weekly logic). Everything
except the selection and release tooling (§4.11) must be what
an ordinary weekly upload of an audio-only service would get, e.g. a week the camera fails.

## 2. Evidence

| What | Result | Source |
|---|---|---|
| Catalogue | **808** sermon rows dated 2003–13, all MP3, none with video, no two byte-identical (sha256, 11-18). 773 were measured first; the other **35** were missed because their files exist only in `storage/app/public`, not in the archive copy `reclaimed-20260826` the embedding pass read; measured 11-18 (Q6): no silence padding, no flat level, 7 with one song each, 9.8 hours | `sermons`; `storage/scratch/q6q7-20261118/` (`hashes.json`, `profile-corpus.json`, `noise-scan.json`, `timelines/`, `songs.json`) |
| Length | Of the first 773: 17 under 25 min, 616 at 25–45, 131 at 45–60, 7 over 60, 2 unknown; about **486 source hours**, plus 9.8 for the 35 | `sermons.duration`; `enhance-spike-20261117/noise-scan.json` |
| Shared identity | **17 services have two files** under one date and service (5 inside the 773, 12 more with the 35): 38/39, 40/41, 48/49, 57/58, 66/67, 93/94, 128/129, 130/131, 142/143, 154/155, 163/164, 216/217, 218/219, 233/235, 241/242, 246/247, 322/323. In 15 the first file runs 44–48 min, one side of a C90 cassette, and the second is side B, often titled “continued”; the ID3 tags carry tape sides (163/164 “085A”/“085B”; 235 “124B”, the evening side). **Settled from transcripts of the joins (Q7):** 15 are one service, B carrying on from A (mid-sentence in 40/41, 142/143, 216/217 with a few words repeated, 218/219; the next point or story in 128/129, 130/131, 163/164, 93/94; the next item of the service in the rest); in **322/323 the order is reversed** (323, 48 min, opens with carols; 322 opens with the last lesson, John 1, and ends with the closing prayer). **233/235 is one evening service, 233 then 235** (operator, 11-18): a partner update talk (Barnabas Fund, ending “Now we're going to sing a hymn”) and then the sermon (235, tape “124B”, opening with a reading) | `q6q7-20261118/joins/` (local Whisper, 90 s and 5 min each side) |
| Midpoint not preaching | 13 of 49 heard (9 songs, 3 noise or static, 3 Bible readings), plus 38 heard as "a lot of a song" and 241 as a song then a reading. The 49 were chosen because the voice disputed their tag, so this overstates the corpus rate | listening 11-17 |
| Songs inside recordings | **113 of 773** have at least one run of ≥ 60 s where music, singing or choir scores ≥ 0.5 (one-window gaps bridged): **68** two or more (median 9.8 song minutes; 17 in December), **45** one (24 of them in the last 15 %). By year 10–21 a year 2003–09, then 6, 2, 2, 0 (2013). Every recording heard as a song (38, 40, 141, 142, 214, 241, 479, 565, 592) is among the 113; none of 137 sermon-only recordings from 2014 on has a run. **Limits:** the detector counts instrumental music as song, can merge adjacent songs and can miss short or quiet hymns (quiet solo singing reads as music 0.18, music plan); "later files were cut to the sermon" is inferred, not heard. It ranks recordings; it is not ground truth | `speaker-library-20261117-w12s4/songs.py` → `songs.json` |
| Trailing digital silence | **6 recordings** end in a run of minutes at the digital floor: 498, 514, 516, 518, 535 (1–11 audible minutes, then silence to the end) and 511 (17 silent minutes at the end). **4 more have interior silence but end with sound** (493, 537, 540, 545: last minute at −39 to −42 dB); they are dropouts, not lost endings. All 2009, Steve Marchant. Counted in whole minutes below −80 dB; the fractional last minute is dropped, so the exact edge is unmeasured | `enhance-spike-20261117/profile-corpus.json`, `profile_corpus.py` |
| Flat-level recordings | 10 from Sept–Dec 2003 (37, 53, 55, 56, 58, 59, 60, 61, 62, 63) have under 6 dB between the 10th and 90th percentile of their non-silent windows. This marks a compressed or noise-dominated file; it is not a completeness test. 60 kept its untreated version in the trial; 57 (not in the ten) heard no difference | as above |
| Weekly audio noise | Of 239 weekly sermons with service audio (one midpoint each, measured by the spike's meter): 95 gated, 142 at −80 to −20 dB, 2 at ≥ −20 dB | `enhance-spike-20261117/round2/weekly-scan.json` |

## 3. What already works (verified in code 11-18)

- **The service chain.** The livestream builder sequences full-service transcription, classification,
  both projections, song matching and merging, talk typing, edge evidence, extraction and
  transcript-derived analysis (`ProcessingPipelineBuilder.php:137–169`). RMS (`GenerateRmsLog`, `-vn`) and
  full transcription read the source through FFmpeg and do not validate a video stream.
- **The speech treatment.** Both extraction callers use `extractMedia()`; the MP3 is made from the same
  treated spans as the video. Speech targets −16 LUFS per measurable part with two pause-dependent
  `afftdn` tiers (`AudioTreatmentSettings::denoiseForPause`, `SectionAudioTreatment.php:73–106`); music has
  its own profile. An existing flag raises speech that sits within 20 dB of its noise
  (`FlagSermonAudioSpeechNearNoise`, `MARGIN_DB = 20.0`).
- **Silent sources.** An all-digitally-silent source ends the run with exclusion evidence and no sermon
  (`AnalyzeSegments.php:185–218`).
- **Public surfaces without media.** The sermon page omits an absent player; the podcast feed already
  excludes null and empty audio paths (`SermonBuilder.php:174–179`); the partial-recording wording already
  reaches page and podcast.

## 4. What must be built

The first version of this plan listed five items. The review found most of the real work was missing.
Each item below is code that the weekly pipeline also uses unless marked historic tooling.

**4.1 Identity: which recording is which sermon (blocker).** Most of it is now known (§2): 17 services have two files, each one
service in two parts (Q7). Matching is by (date, service, content type),
first row wins (`SermonCreationService.php:91`, `findByDateServiceAndType`); the result bundle refuses two
services with the same natural identity (`HistoricProcessingResultBundle.php:104–113`), and production
binding expects one main publication per service (`ProductionSermonBinding.php:414–425`). Before any
dispatch, bind each source (checksum + local ID) to an occasion, an ordered source part and an intended
sermon. Classify each collision from evidence as duplicate bytes, continuation, alternative capture or
distinct talk (Q7). A continuation is part 2 of one service and joins part 1 as one run's ordered sources (the run already
carries a `historic_import.sources` list; `AnalyzeSegments` uses only `sources[0]`, but only to label
silent-source evidence: what is analysed is the RMS log of the one `source_file_path`. So the parts are
assembled upstream into one working file on one time axis, with each join recorded so no edge, excision or
silence run is placed across it, §11.1). Joining
leaves one sermon where two are public today: the absorbed one's dated URL redirects to the survivor and its
feed item goes, under Q3's release checks.
Refuse ambiguous matches. Bind accepted outputs to production IDs through the existing census and mapping.
Test concurrent dispatch, rerun and retry on a real pair.

**4.2 Replacement: a re-cut must actually replace (blocker).** Today a richer incoming run takes
`enrichExisting()` (`SermonCreationService.php:356–400`), which sets video path, livestream ID and segment
times but **never the audio path**, and keeps a positive old duration, so the old MP3 stays published.
Calling the run a livestream gives it the top rank; equal-rank replacement can overwrite series, points and
an ID3 preacher; `forceOverwrite` bypasses the downgrade check; on retry `SubmitToProcessing` can write
audio, source type and duration onto an already-linked sermon directly (`SubmitToProcessing.php:145–174,
267–299`); the custody guard passes a null incumbent disk. Build an explicit replacement: rank by recorded
source and output capabilities (audio-only service ranks above a plain audio upload, below video); stage
the new media against a named incumbent and its prior hash; apply identity, duration and editorial checks
the same way on first submission, linked-run refresh, re-extraction and release; keep hand-entered fields;
keep a richer incumbent while still preparing its songs.

**4.3 Audio-only cut (blocker).** `ExtractedMedia` requires a video path (`ExtractedMedia.php:16–19`); the
encoder maps video in every span and times against it (`VideoExtractionService.php:152–225`);
`ExtractSermon` probes the video and compares the MP3 to its duration (`ExtractSermon.php:179–273`);
section preparation always registers a video (`PrepareSectionPublicationCandidates.php:503–538`); approved
short talks require both files (`TalkPublicationHandler.php:160–174`). Build an audio-only mode with its own
checks: encoded duration against the sum of source spans, first and last words, joins, loudness and peak;
carry path, disk, size, digest and treatment through candidate reuse, approval, status, promotion,
export/import and rollback.

**4.4 Outputs, readiness and release (blocker).** Define the required outputs of each outcome: video
service, audio-only service, and evidenced no recording (R2). Today submission always dispatches
`StoreSermonVideo` and registers a historic nested job whose waiter fails closed when it is missing
(`SubmitToProcessing.php:302–317`, `AwaitHistoricSermonVideoStorage.php:75–96`), so omit producer and waiter
together. ([#1504](https://github.com/GarethClarridge/crockenhill/issues/1504) replaced that waiter: `StoreSermonVideo` is now a step of every video chain, and a sermon cut as audio has no such step.) Historic readiness demands main video and transcript, and a thumbnail for a video-less sermon
(`HistoricProcessingResultReadinessService.php:65–98,223–228`); import requires an extracted video even for
an approved section (`HistoricMediaGraphPersister.php:1698–1724`); promotion, bundle roles and release
authorisation name song videos. A branded thumbnail must be a stored asset if readiness requires one.
Cover the normal, post-review, adopted-sermon and standalone section paths, and a held sermon whose song
can still proceed (G12).

**4.5 Song audio clips (blocker; Q2).** Song clips are `song_videos`: the schema requires a video path,
`ExtractedSectionMediaChecker` requires video for every section (`:20–34`), delivery declares `video/mp4`,
and the song and service pages render video. Clips and the song catalogue are **members-only**
(`routes/web.php:262–269`, auth + verified, G10/G11). Extend the clip identity to carry media kind, MIME,
disk and access policy, existing videos included; cut on the music profile with the approved boundaries,
fades and voice removal; the review panel's audio preview is the file that will be served. Record "sung"
once through the canonical service item and reconcile any existing usage (`SongUsageQuery.php:27–42`). A
held clip still records a real occurrence.

**4.6 Intake: an audio-only service upload (major).** The ordinary audio chain only validates and enhances a
sermon upload; segmentation predicates exclude plain audio, and the projections, song matching and candidate
preparation require livestream type (`MediaProcessingLog.php:386–390,2052–2055`). Make "this is a whole
service" an explicit upload intent with probed audio/video capabilities, carried through API and form
validation, dedup, phase and status lookup, review and resume, and re-extract. Keep ordinary sermon upload
unchanged. Handle MP3 cover art (FFmpeg sees it as a video stream). `TranscribeOutputEdges` can probe for
frozen or black picture on interior dropouts (`PrepareOutputEdgeEvidence.php:39`, `DeadFeedExcision.php`);
mark picture evidence inapplicable and keep uncorroborated interior pauses. Test a real MP3 through the
production-shaped entry path (the test probe accepts any format, `VideoSegmentationService.php:397–400`).

**4.7 R1: trailing silence sets `partial_recording` (major).** Measure on the original time axis with a
defined floor, minimum contiguous duration, codec-floor tolerance and the last audible moment. Trim proven
padding. Set the flag automatically only where sermon content is lost; route ambiguous endings to review
with the last words and sound. Padding alone does not prove a lost ending: a complete sermon followed by
zeros is not partial. Interior silence with sound returning (493, 537, 540, 545) is a dropout, handled by
E10/E20, not R1. Keep manual decisions across retries. Public wording and the MP3-tag exception are already
settled (P5/P6).

**4.8 R2: a record without a recording (major).** Today an exact-silence run ends with no sermon, an
excluded run cannot export, a missing file never reaches RMS, and creation demands a string audio path
(`SermonCreationOptions.php:30,266–272`, `SubmitToProcessing.php:75–78`). Build a shared, idempotent
create-or-link for a **confirmed sermon with no usable recording**, including a lost source with no upload.
Record where title, date, service, preacher, passage and series came from; disputed facts wait under P8/P9.
Distinguish confirmed no-sermon (D1), missing file, exact silence, unintelligible noise and a technical read
failure; **a failed decode never withdraws an existing playable sermon**; match an alternative recording
first. Show "no recording" on detail, listing, series and search; keep the page in the sitemap with no media
structured data, player, download or enclosure; invalidate caches when availability changes. Fix the
remaining feed gap: a dangling non-empty path can still produce a zero-byte enclosure.

**4.9 The denoiser (Q4; major).** Substituting a string into `denoise_by_pause` still builds an `afftdn=`
filter (`AudioTreatmentSettings.php:74–91,134–144`). The CLI needs decoded PCM in and out, delay
compensation (`-D`), measurement of the **processed** PCM before normalising, exact joins, cleanup on retry
and verification of the final output. Pin and verify the x86_64 musl artifact from recorded upstream
provenance at image build (the saved checksum is the aarch64 one); record the embedded model, licence
notices for code, weights and bundled dependencies (MIT/Apache-2.0 code), flags and image digest. On the
real worker architecture measure CPU, memory, temp space and the timeout for a long part; check
repeatability, sample count, start and end, loudness and peak, and bound the difference between
architectures. Fail or hold on a missing binary, clipping or partial output (the spike logged clipping
warnings). Rollback is the previous image (no switch, per Q4). Changing `audio_treatment` changes the
processing signature and makes candidates stale (`MediaProcessingVersion.php:19–25`,
`PublicationCandidate.php:87–105`): inventory affected outputs and banked evidence before the freeze, and
keep valid detection and word evidence under G8/A5.

**4.10 The shortening hold (major; Q3b).** Define "much shorter" against the measured old playable file
before replacing it, with an absolute and a relative threshold calibrated on ruled examples; record the
excluded spans. Separately hold any dropped substantive speech even below that threshold: a removed
closing hymn can be right, a lost closing prayer can pass a duration check (K16). Weekly too.

**4.11 Historic tooling (allowed under G2 and G30 if it only orchestrates; must stay out of weekly behaviour).** The 808-row manifest
(`q6q7-20261118/hashes.json` is its first draft: path, base, sha256, bytes, seconds), the
identity bindings (4.1), archive verification (Q3a), historic queue routing (bound per operation, manifest
and stage, `ProcessingRunOrchestrator.php:747–780,1174–1198`), the clone and the release. The retiring
historic importer skips root MP3s as duplicates and silently skips nested ones; do not widen it into a
general audio importer (AGENTS.md do-not-invest list): intake for these runs is explicit source
membership.

**4.12 Speaker identification.** `IdentifySpeaker` skips ID3 and manual names and embeds the original file
for plain audio (`IdentifySpeaker.php:97–115,337–341`). Speech-only windows were measured 11-18 and gave no
gain (video plan W12 step 4). These runs change nothing about naming: P3 holds until W12's measured rule
replaces it; P8/P9 on release. The listening relabels stay evidence, not overrides.

## 5. Operator rulings on the source, 11-17

**R1. An incomplete recording is treated as a recent one would be:** the existing `partial_recording`
flag ("Only part of this sermon was recorded."), set by the pipeline where trailing silence shows content
was lost (§4.7), weekly and historic alike. Candidates: the 6 trailing-silence recordings (§2), each
confirmed by its last words; no flag is flipped by hand.

**R2. A sermon's record has value without a usable recording**, if only to keep the gap in a series
visible, weekly as much as historic (§4.8).

- **Flat-level recordings** stay published as poor-quality recordings unless listening finds no recoverable
  speech, which R2 then covers (record kept, media withdrawn).

## 6. Audio quality: what the listening shows

Two blind rounds, one listener, 45 s clips chosen for their noise, at −16 LUFS, 1×.

- **Round 1, 11-17** (page `9CUhz8LEt3voV3uuLAs2JU`; `enhance-spike-20261117/`): 15 clips, each untreated,
  as published today, and DeepFilterNet3 (Python). Pause levels are the spike's meter:

  | Pause level | Clips | Operator chose |
  |---|---|---|
  | −32.6 to −10.8 dB | 576, 539, 799, 838, 323, 470, 684, 750, 374 | model 8; can't tell 1 (576, clean control) |
  | −6.7 to −4.0 dB | 33, 141, 189, 190 | model (33, −6.7), **untreated (141, −6.0)**, no difference (189, −4.4, chatter), can't tell (190, −4.0, static) |
  | +4.2, +4.3 dB | 60, 57 | untreated (60), no difference (57) |

  Today's treatment was chosen 0 of 15.
- **Rust check, 11-17** (page `9MH6fkWUPqvxaKznwSqGKG`): the standalone `deep-filter` 0.5.6 binary vs the
  Python model on six round-1 clips: Rust better on 374 and 750, no difference on 838 and 57, neither on 189
  and 190. This answers whether the binary matches the model; it adds no new recordings. Its alignment
  check truncated both outputs and excluded the first and last seconds, so ends and total duration are
  unverified.
- **Round 2, 11-18** (page `Td6zkYX54uDBSb2btbD5yu`; `round2/`): 15 clips, each as published today, `deep-filter
  -D` (full) and `-D -a 20` (capped). **No untreated version was offered.**

  | Clips | Pause level | Operator chose |
  |---|---|---|
  | 10 archive (64, 85, 380, 240, 52, 544, 243, 86, 300, 324) | −15 to −6 dB | full 8; **capped 1 (85, −6.4)**; no difference 1 (86) |
  | Weekly 1107 | −14.0 dB | no difference |
  | Weekly controls 1081, 1088, 961, 990 | −32 to −51 dB, and gated | no difference on all four; the version noted as worse on 1081 and 1088 was today's |

**What this supports.** At or below about −10 dB the model won every noisy archive clip in both rounds where a
preference was given (13 of 13; 86 at −11.0 no difference, 576 can't tell). Between −10 and −5 dB the answers are mixed: model on 33, 300, 324, 52;
untreated on 141; capped on 85. On clean and gated weekly audio no harm was heard in five clips, which is
too few to show it is never worse. Above −5 dB nothing tested recovered speech, but two clips do not show
it cannot be recovered.

**What it does not.** The first version of this plan claimed full strength "has not lost a clip whose
speech sits 5 dB or more above its noise"; 141 at −6.0 dB contradicts that. The clips were measured with
the spike's meter (best 45 s, mono 16 kHz, interpolated p10, plain `ebur128`), not the pipeline's (the whole
part, 48 kHz, 4,800-sample windows, floored at −120 dB, `loudnorm`'s `input_i`; `SectionAudioTreatment.php:
166–197`). The loudness convention alone can move a part about 3 dB, enough to move clips across −10 or
−5. The trial left out the pipeline's working gain and auditioned 44.1 kHz/96 kbps MP3s, not the 48 kHz
delivery encode. The pause statistic is a proxy for noise, not a measured speech-to-noise ratio. The 239
weekly measurements are single midpoints.

**The boundary is therefore open (Q5).** Before choosing it: re-score every heard clip with the pipeline's
own meter on the same span, then on its real publication part, and list every threshold crossing; then a
third blind round on fresh full-length parts bracketing the candidate boundary, gated weekly speech, quiet
speech, prominent chatter and speech over music, with an untreated version, ties allowed, and an explicit
"worse than today" judgement, scored on the delivered files.

## 7. Decisions

**Settled 11-18 (operator):**

- **Q1. All the 2003–13 recordings.** Every recording also gets trimmed edges, R1, the treatment and a
  full-service transcript, which the boundary work needs. A sermon-only file should come out as the same
  sermon with cleaner edges; the canary tests that (§8).
- **Q2. Songs from audio-only services are published as audio clips** (members-only, as video clips are),
  and recorded as sung (§4.5).
- **Q3. Re-cut already-public sermons, once two conditions hold.** (a) **Everything archived first:** a copy
  of every production sermon media file, all years, held outside production and checked by size and sha256
  against a listing taken from production (PROD-ACTIONS item 8). The 2014–2020 recordings exist only on
  production, and local copies cannot prove which production originals have an independent copy. This
  gates the **first production change** affecting a public row, including the import that sets it to
  quarantined. (b) **Each re-cut is reviewed like any other run**, with the shortening hold (§4.10). On
  release the sermon keeps its ID, dated URL (year/month/slug) and RSS GUID (`sermon-{id}`); hand-entered
  fields and non-empty analysis are kept; transcript, duration and enclosure match the accepted bytes.
  Analysis can re-slug and replaces summary and points (`ProcessTranscriptWithAI.php:137–169`): it must not
  on a re-cut of a public sermon.
- **Q4. Adopt `deep-filter`** (the standalone binary, no torch) as the speech denoiser, replacing `afftdn`
  outright, weekly and historic alike; the CLI, because it is what was heard (§4.9). The threshold it
  applies at is Q5.

**Open:**

- **Q5. The denoise boundary. Superseded 11-18.** Round 3 and the operator's direction ("this should be
  automatable") replace a fixed boundary with a measured choice per part: §12.3.
- **Q6. The 35 rows outside the 773. Measured 11-18.** Nothing distinguishes them but where the file lives; 12 are side B
  of a pair. Recommendation: all 808 into the manifest, so Q1's "all" means all; with the pairs joined, 791 services. Their
  absence from the archive copy goes to PROD-ACTIONS item 8: production may lack them, or the August recovery missed them.
- **Q7. The 17 two-file services. Settled 11-18.** 15 join as B after A and 322/323 as 322 after 323, from
  transcripts; 233/235 joins as 235 after 233, by the operator's reading of the transcripts (a partner talk, then the sermon). The joins are evidence for §4.1, not a
  hand repair: the pipeline joins them from the manifest's ordered sources.

## 8. Order of work (when told to start)

Ten recordings can prove the plumbing; they cannot authorise the rest. A random ten with no failures still
leaves a one-sided 95 % upper failure rate of about 26 %, and a chosen ten estimates no rate at all.

**A. Define before building.**
1. Manifest of all 808 (Q6) with checksums; identity bindings; the 17 two-file services ordered (4.1, Q7; one
   pair on the operator's page).
2. Outcomes and required outputs per kind (4.4); the replacement contract (4.2); the shortening hold
   (4.10).
3. Ground truth for the canary, written down before it runs: expected first and last substantive words,
   readings, closing prayer, song identities, complete singing and exclusions, per recording.
4. Re-score §6's heard clips with the pipeline's meter; third round; operator rules Q5.

**B. Build (each with tests; weekly code paths).**
5. Intake intent and capability probe (4.6).
6. Audio-only cut (4.3), outputs and readiness (4.4), replacement (4.2).
7. Song audio clips and access (4.5).
8. R1 (4.7) and R2 (4.8).
9. The denoiser (4.9), with its architecture checks on the production image.

**C. Canary on a frozen clone** (isolated disks and queues) through review, export, import, a signed
release rehearsal and rollback. At least: recordings from each song group (two or more, one, none), two-file
services (one mid-sentence join such as 142/143, and the reversed 322/323), a long closing prayer, interior silence with resumed speech (one of 493, 537,
540, 545), a padded truncation and a complete padded sermon (from the 6), a flat recording, a lost or
silent source with corroborating facts, a richer incumbent, and a weekly audio-only upload fixture. Keep
separate held-out recordings for step D.

**Pass, to be met before going further:**
- *Content:* actual MP3 and transcript match the ground truth at both ends and at every join; no
  unexplained loss, wrong song identity, false partial flag or false no-recording verdict.
- *Publication:* zero wrong bindings, duplicate sermons or song uses, premature replacements, anonymous
  song access or dangling enclosures; held runs leave the old sermon playable; the review preview is the
  delivered file; duration and codec as expected; treated speech at −16 LUFS within 1 LU and under the MP3
  peak ceiling; unmeasurable parts have a documented outcome; row, URL, feed and visibility compared before
  release, after release and after rollback.
- *Effort:* hold rate and review minutes per service measured.

Any repeatable defect is fixed and the affected cases re-run before expanding (S6 for a wrong binding).

**Capacity, measured at the canary.** At 486 source hours, transcription alone is about 17–19 hours on
the local Whisper at the older 25–28× benchmark, before compression, edge decodes, classification, LLM
calls and retries; the denoiser at the measured 0.31× would cost up to about 150 single-thread hours if
every part qualified. Measure eligible minutes, throughput per stage, p95 wall time, queue waits, CPU/GPU,
disk high-water mark, paid-call spend and retry amplification; set worker widths, free-space floor, a
spend limit (the register's $12 cap is for named pre-freeze work, not this) and pause/resume criteria from
them. Production runs the OpenAI Whisper backend (R13); these runs are local.

**Joined to the last round (11-20, register G17).** Stage C passes before the round's freeze (video plan
§4.1f W18), and stage D runs on the round's frozen revision as its own operation, after the video round.

**D. The rest**, in passes as the video corpus was, measured on the held-out set first. **Q3a done before
the first production change** to any public row.

## 9. Not in scope

Recordings 2014–2026 (already cut per service); speaker naming (W12); fresh weekly production services
(reserved for the post-round takeover trial, G5/R8/R16).

## 10. Review record

Critical review by Codex (`gpt-6.2-astra`, high effort), 11-18:
`storage/scratch/codex-review-20261118/report.md`. Claude checked the blockers and the evidence findings
against code and data before revising.

| # | Finding | Severity | Where now |
|---|---|---|---|
| 1 | Date/service upsert can replace the wrong sermon; 5 pairs in the 773 (confirmed), 17 in all 808 | blocker | §2, §4.1, Q7 |
| 2 | Enrichment keeps the old MP3; replacement paths inconsistent (confirmed at `:356–400`) | blocker | §4.2, Q3 |
| 3 | Cut, readiness and import require video (confirmed: `ExtractedMedia`, `StoreSermonVideo`) | blocker | §4.3, §4.4 |
| 4 | Song clips are video and members-only (confirmed: checker, routes) | blocker | §4.5, Q2 |
| 5 | 4 of the 10 "silence-padded" end with sound (confirmed); flat metric is not completeness | major | §2, §4.7, R1 |
| 6 | R2 needs a create-or-link independent of the silent run (confirmed at `AnalyzeSegments`) | major | §4.8 |
| 7 | Audio intake skips service detection; edge evidence probes picture | major | §4.6 |
| 8 | Answers contradict the −5 dB boundary (confirmed: 141 at −6.0 untreated) | major | §6, Q5 |
| 9 | Trial meter differs from the pipeline's (confirmed in `SectionAudioTreatment`) | major | §6, Q5 |
| 10 | Production equivalence of the binary unproven; signature change makes candidates stale | major | §4.9 |
| 11 | Populations mixed: 808 vs 773; detector limits (confirmed by SELECT) | major | §2, Q6 |
| 12 | Ten cannot authorise 763; canary criteria and capacity missing | major | §8 |
| 13 | Keep historic tooling out of weekly behaviour; speaker ID unchanged | major | §4.11, §4.12 |

Second critical review of §12, 11-18: begun by Codex `gpt-6.2-astra` (stopped by the Codex usage limit; its two
leads became findings 2 and 3), completed by a Claude Opus agent. Report:
`storage/scratch/codex-review-20261118b/report.md`. Findings 2, 3 and 4 checked against data and code by
Claude. Operator rulings 11-18: **no fallback** (Q4 stands: `deep-filter` replaces `afftdn` outright), and
**re-fit §12.3 on all three rounds**.

| # | Finding | Severity | Where now |
|---|---|---|---|
| 1 | The −25 dB denoiser line matches 19 of 33 named answers; seven preferred model versions sit below it | blocker | §12.3 re-fit |
| 2 | The guard against the best of three rejects the chosen model version of 54 (3/28, a Whisper misread) | blocker | §12.3 re-fit |
| 3 | `ao1` bindings still say 233 survives, 235 absorbed; `validate.py:96` enforces it; 17 absorbed, not 16 | blocker | B14, B18 |
| 4 | 46 `MediaType::Livestream` checks, several on the B12–B17 path (`PublishApprovedServiceSection.php:78`) | major | B12 |
| 5 | `ProcessingRunOrchestrator` throws on a new profile; phase-registry cache resolves a blank log to video | major | B12 |
| 6 | Per-output selection is G12/AM8, owned by the video plan | major | B12 (removed) |
| 7 | The hum notch lowers the measured pause level by up to 4.7 dB | major | §12.3 (no pause line now) |
| 8 | Hum scan: one FFT on a 45 s MP3, fixed ±1 Hz bins; code notches 3 harmonics, rule says to 200 Hz | major | §12.3 |
| 9 | Guard not deterministic on whisper-1; window transcripts not banked | major | §12.3 |
| 10 | §12.3 amended Q4 without a ruling; crash behaviour unstated | major | §12.3 (ruled: no fallback, crash holds) |
| 11 | Only an x86_64 binary pinned; local canary workers are aarch64 | major | B22 |
| 12 | Serializer drops `incumbent_recording` and the treatment report silently | major | B13 |
| 13 | §12.3 validated on the round it was fitted to; stage C has no "not worse than today" test | major | §12.3, §8 |
| 14 | Redirects: every slug route, the absorbed row's state, sitemap/series/search/API, rollback, GUIDs | major | B14 |
| 15 | "Corroborated" undefined for R1; weekly gated tails would fire | minor | B15 |

## 11. Build contracts (stage A2, adopted 11-18)

Drafted by a Codex design pass (`storage/scratch/audio-only-20261118/ao2/contracts.md`, `packages.md`,
`citations.md`), checked by Claude against code and adopted here. Proposals marked *calibrate* have no
operator ruling yet.

### 11.1 Shape

- **Vocabulary.** `MediaType` stays the submitted medium. New `ProcessingIntent` (`sermon`,
  `whole_service`) on `media_processing_logs.processing_intent` (nullable; legacy null resolves to today's
  profile: audio → sermon, livestream → whole service). New `MediaOutputKind` (`audio`, `video`, `none`) and
  `ServiceRunOutcome` (`recorded`, `no_recording`, `no_sermon`). One `RequiredMediaOutputs` authority,
  derived from intent, probed capabilities, outcome and adoption, chooses producers, waiters, media checks,
  readiness, import and release. A missing video is never turned into an audio-only output; it is decided
  before rendering.
- **Capabilities** are probed server-side per part (`processing_metadata.source_capabilities`): an MP3
  cover is `attached_picture_only`, not moving picture; a failed probe is a failure, never "absent".
  `SermonSourceType::AudioService` records origin, not capability.
- **Multi-part source:** a shared `ServiceSourceAssembler` decodes the parts in order to one untreated
  lossless working file (FLAC) with an immutable sample map (`processing_metadata.service_source`: parts,
  axis, joins). Every reader (RMS, segments, transcription chunks, classifier windows, word/edge windows,
  extraction spans, song windows, excision) splits at joins through `ServiceSourceMap`. The originals stay
  read-only; the retiring historic importer is not widened.
- **Audio-only cut:** `ExtractedMedia::videoPath` nullable with typed output descriptors (kind, MIME, disk,
  path, size, sha256, samples, treatment); an audio-only FFmpeg graph (no video maps); checks of decoded
  samples against the sum of spans, seams and joins, −16 LUFS ±1 LU, +1 dBTP, first and last words. Section
  media gets `service_sections.output_media_kind` and a replacement SQL check constraint (the current
  `service_sections_publication_media_check` requires video).
- **Replacement:** a capability rank (no recording 0 < plain audio 1 < audio service 2 < direct video 3 <
  video service 4) replaces "has a livestream id"; public re-cuts are staged in `sermon_media_replacements`
  against a named incumbent and its hashes and switched only at release; `forceOverwrite` no longer
  bypasses checks; every writer (`enrichExisting`, `SubmitToProcessing` retry, transcript, speaker, AI)
  writes through one target seam. A public re-cut keeps ID, dated URL, GUID, hand-entered fields and
  non-empty summary/points, and never re-slugs. Absorbed second parts redirect through a
  `sermon_redirects` table owned by the release.
- **Shortening hold** *calibrate*: ≥ 120 s **and** ≥ 10 % shorter than the measured old file holds, plus
  an independent hold for any omitted substantive speech.
- **R1:** a shared tail measurement on the original axis (−80 dB, ≥ 15 s, codec padding only); padding is
  trimmed; `partial_recording` is proposed only with corroborated lost sermon content; ambiguous ends are
  flagged. Decision and provenance in `sermons.recording_metadata`.
- **R2:** `sermons.recording_availability` (`available`, `no_recording`, `unassessed`; legacy null) with a
  separate `RecordSermonWithoutRecording` action and per-fact provenance; a decode failure never withdraws
  playable media; the feed drops items without positive enclosure bytes.
- **Song audio clips:** extend `song_videos` (`media_kind`, `audio_file_path`, `mime_type`,
  `access_policy` = members, size, sha256; video path nullable with a conditional constraint); same route,
  auth + verified, private storage; `<audio>` player; occurrences stay on the canonical service item.
- **Denoiser:** an injected `DeepFilterDenoiser` on prepared 48 kHz PCM inside `SectionAudioTreatment`,
  measured after processing, one config threshold (Q5) and no switch; installed in the root `Dockerfile`
  and `docker/8.4/Dockerfile` with an x86_64 checksum.
- **Thumbnail** *operator to confirm*: audio-only and no-recording sermons need no generated thumbnail;
  the existing presentation fallback is used and an incumbent's stored artwork is kept.

### 11.2 Corrections to §3–§4 found by the design pass

1. `sources[0]` is provenance only (now fixed in §4.1).
2. Audio-only approved sections need the SQL section media check replaced, not only PHP.
3. Readiness demands main video but **not** main audio today: the new matrix must add verified audio.
4. A thumbnail for an audio-only sermon is an artefact of current readiness, not a ruling (§11.1).
5. "Re-cut in place" means the public row keeps its identity at release; the current bound import
   quarantines the public row, which staging avoids.

### 11.3 Build order

B01 output requirements · B02 capability probe and intent · B03 source assembly and map · B04 join
barriers · B05 audio-only encoder and descriptors · B06 replacement staging · B07 shortening hold ·
B08 every sermon writer through the staged target · B09 section media kind and audio talks · B10 song clip
schema and delivery · B11 song audio publication and occurrences · B12 chain selection and readiness ·
B13 portable bundles · B14 release, redirects, rollback · B15 R1 · B16 R2 · B17 feed availability ·
B18 intake connected · B19 upload, review and presentation · B20 deep-filter seam · B21 pinned binary in
the images · B22 activate the denoiser (after Q5). The intake (B18) connects only once every downstream
path is safe; nothing processes until stage C.

### 11.4 Stage A1 result (11-18)

Manifest of all 808 rows (`storage/scratch/audio-only-20261118/ao1/manifest.json`, `identity-bindings.json`,
`validate.py` passes): every file re-hashed and fully decoded, 495.7 hours, none missing, empty,
undecodable or carrying cover art, no hash mismatches; 791 services, 17 ordered pairs. All 808 are public by
the local visibility rules. **233/235:** 235 keeps the main sermon identity and 233 is the partner talk, a
section of the same service (from the operator's 11-18 reading: the update, then the sermon on tape 124B);
the other 16 pairs survive as part 1 with part 2 absorbed.

### 11.5 Build log

- **B01–B02 (11-18):** `ProcessingIntent`, `MediaOutputKind`, `media_processing_logs.processing_intent`
  (portable in the normal-output contract), `SourceMediaCapabilityProbe` (cover art is
  `attached_picture_only`), `RequiredMediaOutputs` (main output kind fixed from capabilities).
- **B03:** `ServiceSourceAssembler` (parts verified by size and sha256, decoded once, joined sample-exact
  to FLAC, read back and compared sample-for-sample before it is placed; never overwrites) and
  `ServiceSourceMap` (split, clamp, identity that changes with order).
- **B04, first part:** full-service transcription runs part by part when a run has joins
  (`JoinAwareServiceTranscription`), so no cue crosses a join; extraction splits spans at joins, so each
  side is treated as its own part; silent-source evidence names every part; dead-feed excision does not
  probe or excise for a recording with no moving picture. **Not a barrier, by decision:** dropout flags
  in structure detection may read across a join. Changing `SoundStage` would change the ensemble
  evidence version (`EnsembleEvidenceVersion` hashes its source) and stale every banked draw (G8), and
  a flag only sends the section to review. Edge decode windows near a join are left to the canary's
  mid-sentence pair (142/143).
- **B05:** `extractMedia(withVideo: false)`: one treated MP3, no picture read (`-vn`, so cover art is
  never carried), checked by `AudioOutputChecker` on its decoded samples (tolerance one MP3 frame at each
  end plus a sample per span); `ExtractedMedia::videoPath` nullable with `requireVideoPath()` for the
  video callers.
- **B06–B08, lean (11-18).** Built as fixes to the existing upsert, not a new staging table: the
  existing route already keeps a held re-cut off production (a held run never passes readiness, so it is
  never exported; an accepted one reaches production only through the bound import and a signed release,
  and Q3a already accepts the import's quarantine). Built: `SermonSourceType::AudioService` (SQL enum
  expanded); rank Audio 1 < AudioService 2 < Video 3 < Livestream 4, so an audio-service re-cut enriches a
  plain audio sermon and never displaces one with video; **enrichment now replaces the MP3 and duration
  with the re-cut's** (the old MP3 used to stay published beside the new cut, a weekly fix too); an
  equal-rank re-cut keeps non-empty points and never puts the "Visiting Speaker" default over a name the
  sermon had; analysis of a sermon that predates the run keeps its slug, summary and points and only fills
  blanks (`Sermon::predatesRun`; not `isReExtraction`, which every first extraction sets); a retried
  submission records `audio_service`, not `livestream`; an audio cut neither dispatches `StoreSermonVideo`
  nor waits for it (`RequiredMediaOutputs` decides both). `forceOverwrite` has no caller and is left alone.
  Redirects for the 16 absorbed second parts are still owed (B14).
- **B07 (11-18):** `FlagSermonRecutShortening` (`sermon_recut_much_shorter`, content-loss severity, holds
  for review, preparation still allowed): ≥ 120 s and ≥ 10 % shorter than the old file, measured on disk,
  or from the intake's measurement of the incumbent's bytes (`processing_metadata.incumbent_recording`,
  bound to its sha256); an old file that cannot be measured holds as unassessable. Thresholds in
  `media-processing.replacement.shortening`, *calibrate*. The independent "dropped substantive speech"
  hold relies on the existing sermon-end checks (K16) for now; the canary's long closing prayer tests it.
- **`ExtractSermon` cuts audio-only services** through B05 (`withVideo` from `RequiredMediaOutputs`, spans
  split at the source map's joins), its observed duration from the counted samples.
- **B09–B11 (11-18).** `service_sections.output_media_kind` (null = video, every existing row) and a
  replaced `service_sections_publication_media_check`: an approved audio section needs its MP3 and no
  video; a video section is held to exactly the old rule. Both branches coalesce the kind, because in a
  CHECK a comparison with NULL is unknown and an unknown result passes (the first version let a legacy row
  with no video through; the test caught it). Song clips keep their one file in
  `song_videos.video_file_path`, so the custody, promotion and release paths that move it are unchanged;
  new `media_kind` and `mime_type` (checked together) say what the file is, existing rows video. Section
  candidates of an audio-only service, songs included, are cut as MP3 alone (music profile for songs,
  split at joins); the media checker, talk and song handlers, the import's satisfiability check, and the
  clip route (`Content-Type` from `mime_type`, members only as before) follow the kind; song players on
  the service, song and admin pages use `<audio>` for an audio clip. All three columns are portable in
  the normal-output contract; bundles without them import as video. The projection, song-matching and
  candidate jobs, and `usesSegmentationPipeline`, now ask `isWholeServiceRun()` instead of "is a
  livestream"; the remaining literal livestream checks are B18's.
- **Denoiser input level (found 11-18 building round 3).** Run 1066's quiet weekly speech (−51.7 LUFS)
  fed to `deep-filter` raw came out silent (−70 LUFS). The pipeline's order, working gain to −23 LUFS
  (capped at 40 dB) before any denoiser, is therefore required, not incidental: B20 must keep it and test
  a quiet part end to end. Round 3 was rebuilt with it.
- **A4 (11-18): re-score and round 3 built.** The pipeline's own meter reads about 3 dB below the spike's;
  on whole publication parts 141 (heard: untreated better) and 33 (heard: model better) both sit near
  −13 dB, so no threshold separates them (`ao4/rescore.md`). Of 31 fresh parts none fell between −10 and
  −5 dB. Round 3 (page `866sLyyjRZY63DfGJXpVhu`, `rulings` collection, ids `r3-<key>`; versions in
  `storage/scratch/audio-only-20261118/round3/versions.json`): 18 fresh recordings, untreated / today /
  `deep-filter -D` after the working gain, delivered encode (48 kHz mono 48 kbps), level-matched (three
  quiet ones matched below −16 because the model's output could not be raised cleanly). Q5 waits on it.
- **Round 3 answered (11-18).** Chosen: model 9 (52–65 archive, flat 2003 tapes included), untreated 2
  (58, 59: "still pretty bad"), today 2 (weekly 1066, 989), no difference 4 (clean weekly, 415), can't tell 1
  (1063: the model made its reading inaudible, other microphone, and was better for the sermon). The
  model made speech inaudible twice (1063's reading, 1066's quiet speech). **Operator, 11-18:** treatment
  should be chosen per section, since microphones differ, and the choice should be automatable: hum from
  audio analysis, overcorrection by trying to transcribe a sample.
- **Intelligibility check, measured on round 3.** Every version cut into 11 s windows and transcribed by the
  local Whisper; worst window's word count against the untreated version: **0.00 for exactly the two
  inaudible cases** (1063's reading window, 1066's last three windows), **≥ 0.84 for every other version of
  every recording**. Long-form transcription of whole 45 s clips is not usable for this: it skipped 3.5–30 s
  of 55's model version and read as a loss the operator did not hear (`round3/window-words.json`).
- **Per section, already partly so.** The sermon cut already treats each item (reading, sermon, prayer) as
  its own part with its own level and denoise choice; only parts of one sermon are joined
  (`SermonExtractionPlanResolver::throughSilentGaps`). Round 3's 1063 clip mixed two parts because the
  excerpt ran past a 27 s part, a builder artefact.

### 11.6 Build log, 11-19 (B12–B22, including B18b)

Each package: failing test first, focused tests, pint, PHPStan 0, full suite green, one commit.

- **B12 (`c829d3b08`).** A whole service recorded as sound (`processing_type` audio, intent
  `whole_service`) has its own profile, `service_audio`: the livestream service chain without
  `AssessSermonVideoQuality` and `GenerateThumbnail` (initial, post-review and adopted chains), on the
  livestream queue and failure profile. The phase registry counts offsets over that chain
  (`ProcessingPipelineBuilder::serviceAudioChainJobClasses()`), so a blank log no longer resolves it to the
  video chain; an unknown step restarts it as a service. Every orchestrator branch (`start`,
  `resumeAfterManualReview`, `startTranscriptionRound`, retry, queue, failure profile) takes it. Readiness
  is now one matrix: a sermon cut as audio needs its MP3 and transcript, no video or thumbnail; **a video
  cut now needs its MP3 too** (§11.2 item 3; all 467 local completed livestream sermons have one); a
  published song needs a clip of its section's kind. `IdentifySpeaker` embeds the sermon cut, not the whole
  recording. The named livestream-only checks now ask "whole service" (`PublishApprovedServiceSection`,
  `ReconcileServiceSections`, `PublicServiceContentEligibility`, `Sermon` validation,
  `LivestreamCreateSermonService`, the equal-rank replace in `SermonCreationService`), with a SQL mirror
  `MediaProcessingLog::scopeWholeService()`. `CreateSermonTranscriptFromService` reads no video.
- **B13 (`2651d0bed`).** The bundle carries `service_source` (each part's local `source_key` blanked; the
  map's hash does not cover it, so it still verifies on the destination), `source_capabilities`,
  `incumbent_recording` (local `sermon_id` dropped) and the `audio_treatment` report. **An unclassified
  metadata block now fails the export**: the ~55 blocks dropped silently before are an explicit local-only
  list, and a replay over all 1,377 local runs refuses none. A sound-only canary round-trips (export,
  import into shifted primary keys, same logical hash, source map verifies, no video asset). **Bug found and
  fixed:** promoting an audio song clip wrote its MP3 path into the section's `extracted_video_path`; the
  CHECK did not catch it because a held candidate is not approved. The sermon-promotion bundle family
  stays plain-audio-upload only and refuses an audio-service sermon (test pinned); those travel in Bundle A.
- **B14 (`83b06717d`).** `sermon_redirects` (absorbed row → survivor, prior state, operation, batch). The
  signed release authorisation has a **version 2** adding `song_video_media` (each clip's kind and MIME,
  checked against the row) and `sermon_redirects` (each absorbed sermon must be published, outside the
  batch, into a sermon the batch releases). Version 1 still works for video-only batches and refuses an
  audio clip; its attempt hash is unchanged, so an attempt claimed before v2 resumes. At release the
  absorbed row is quarantined (feed, sitemap, series, search and listings drop it) and
  `RedirectAbsorbedSermon` (route middleware after binding) gives a 301 to the survivor on the same route:
  dated page, slug page, audio, video, transcript, thumbnails and the API.
  `historic-import:roll-back-sermon-redirects {operation} {batch}` restores the prior state and removes the
  redirects. `ao1/identity-bindings.json` regenerated with the 11-18 ruling (235 survives, 233 linked as a
  section, nothing absorbed; previous copy `identity-bindings.before-233-235-ruling.json`); `validate.py`
  checks an explicit rulings table, not `order[0]`, and passes with all 808 files re-hashed. The explicit
  list of **16 absorbed second parts**: 39, 41, 49, 58, 67, 94, 129, 131, 143, 155, 164, 217, 219, 242, 247,
  322. They are local ids; the release names production ids through the census mapping.
- **B15, R1 (`6e20eacbe`).** `RecordingTailAssessment` reads the run's RMS frames on the original axis:
  padding is a trailing run ≤ −80 dB lasting ≥ 15 s (`media-processing.recording_tail`). Only a sermon
  ending within 5 s of the last sound is judged, on its last line: ends on **Amen** → complete, padding
  trimmed; stops **mid-sentence** (no terminal punctuation) → `partial_recording` set; otherwise
  `sermon_runs_into_recording_end` holds it for review (catalogued, preparation still allowed). A span that
  runs into padding is cut 0.5 s after the last sound (a backstop: the plan resolver already stops at the
  sound in the cases tested). The run records `recording_tail` (local-only in the bundle); the sermon gets
  `sermons.recording_metadata` (decision, tail, last words, source of the flag). A flag the pipeline did not
  set is never changed. **Measured on 475 stored weekly runs: no sermon ran into a padded tail (0 flagged);
  48 gated tails after the service were left alone.** Whisper often punctuates a line the speaker never
  finished, so the rule leans to review rather than to a false flag; the canary's 498–535 tapes test it.
- **B16, R2, and B17 (`c577ae8bf`).** `sermons.recording_availability` (`available`, `no_recording`,
  `unassessed`; null on every existing row) and `RecordSermonWithoutRecording`: create-or-link by date,
  service and type, idempotent, quarantined when new, facts with their source, preacher "Visiting Speaker"
  with review owed unless the name is from ID3. **A sermon with playable media is never withdrawn.**
  Reasons: missing file, exact silence, unintelligible noise, never recorded; a read failure is
  deliberately not a reason. The silent-source exclusion now keeps a record only when a sermon is
  confirmed, by curated editorial facts or a sermon already recorded for the slot; otherwise nothing is
  made. Readiness asks no media of a no-recording sermon. Availability and audio path changes now evict
  the cached listings and feeds. **B17:** the feed leaves out any item whose enclosure has no bytes
  (the zero-byte warning and cache eviction stay); four fixtures that relied on zero-byte episodes now
  store real bytes.
- **B18, intake (`63197ddf3`).** `processing_intent` on the API (`whole_service`, audio uploads only). Such
  an upload takes the livestream intake with the medium as a parameter: stored on the temp disk, probed
  (a failed probe fails the upload; no audio stream refuses it), capabilities recorded, cut on
  `service_audio`. Weekly livestreams are not probed by this change. The dedup key gains `:whole_service`
  only for that intent, so every existing key is unchanged. Audit of the literal livestream checks: retry,
  cancel, delete, section re-cut, status response, transcript re-decode and the `ChurchServiceItem` rule
  now ask "whole service". Left alone on purpose: the two legacy manual-review readers (pre-intent rows
  only), jobs no longer on the audio-service chain (`EnhanceAudio`, `TranscribeAudio`,
  `CreateSermonRecord`, `GenerateThumbnail`), and the historic video-round tooling (custody repairs, round
  membership, the retiring importer), which is scoped to video rounds and on the do-not-invest list.
- **B19 (`a73fcc8be`).** A "Whole service" toggle on the audio upload form (cleared when the type
  changes). "No recording is available for this sermon." on the sermon and talk pages, "No recording" on
  the listing card (index, series, search) and `recording_available` in the API. The review panel already
  plays an audio song's own MP3 (`songClipPath()` is `extracted_audio_path`), now pinned by a test.
- **B18b, multi-part intake (`a075c9030`).** The API takes `parts[]` (2–8, in playing order) instead of
  `file` for an audio upload marked `whole_service`. Each part is stored, `ServiceSourceAssembler` joins
  them into one FLAC on the temp disk (the run's `source_file_path`), the stored parts are removed, and the
  run records `service_source`; its duration is the counted samples. The run's `file_hash` is the ordered
  membership hash (`MediaProcessingLog::serviceMembershipHash`, part ordinal and sha256 in order), so the
  same parts in the same order are one request and reordered parts another service. A part that decodes to
  nothing fails the upload and leaves nothing on the temp disk. **Not built:** the admin upload form still
  sends one file (its chunked uploader is single-file); parts go through the API.
- **B18b, the manifest adapter (`40afa348a`).** `historic-import:dispatch-audio-services {bindings}
  --operation= --occasion=*` (`HistoricAudioServiceDispatcher`). The bindings file's sha256 must be the
  operation's `plan_hash`, and it is the manifest hash of the staging context
  (`HistoricStagingGuard::contextForApprovedPlan`), so the later export's `--batch-hash` is that sha256.
  Every named service is checked before any is dispatched: settled (operator ruling, a single part, or one of
  the 16 Q7 joins with part 1 surviving and part 2 absorbed; all 791 real bindings pass, none refused), parts
  re-hashed against the approved bytes, every bound sermon row present for that date and service. A single
  part goes through `process('audio', … whole_service)`, a join through `processServiceParts`, each under a
  job key from the bindings hash and occasion. The run carries `historic_import` (operation, staging
  context, execution profile), `processing_fingerprint`, `incumbent_recording` (the survivor's own part, from
  the manifest's full decode) and **`sermon_binding`**. **Bug found and fixed:** the main sermon was found
  by date, service and type with an unordered `first()`, so 233/235 would have re-cut 233 (the partner
  update) and 322/323 probably the absorbed 322. `SermonCreationService` now re-cuts the bound row, a talk
  section takes the first linked row no other section has published (233, retyped as its section's talk
  type), and a binding to a row of another occasion is refused. `sermon_binding` is local-only in the bundle
  (local ids; production binds through `ProductionSermonBinding`). Weekly runs carry no binding and are
  unchanged. **Left alone:** `RecordSermonWithoutRecording` still links by date, service and type, so a
  silent source on a two-row occasion would pick a row unbound; no canary case has one.
- **B20, the speech-treatment chooser (`795fc2d6f`), built as components, not yet in the cut.** Wiring
  it into the extraction now would hold every speech part (no binary until B21, and a missing binary holds),
  so the wiring moves to B22. Built: `MainsHumScan` (Welch over up to eight 32.8 s segments at 2 kHz, each
  harmonic of 50 Hz to 200 Hz searched ±2 % of its frequency and scored against the median of bins 3–11 Hz
  beyond; notches at the frequency found), `DeepFilterDenoiser` (`-D -o`, sample count checked; missing
  binary, crash, timeout or changed length throw `DenoiserUnavailableException`), `ContentWordsKept` (the
  §12.3 score), `SpeechCheckWindowTranscripts` (isolated window decodes through `transcribeEdgeWindow`,
  banked on the run by window sha256, check version and backend) and `SpeechTreatmentChooser` (hum → notch →
  re-scan, hum that survives holds with `SpeechTreatmentHeld`; working gain; model; 4–6 windows starting on
  transcript cues, each level-matched to −16 LUFS for the transcriber; fallback to today's `afftdn` tier for
  the pause level after the notch, else untreated). Only the model's outcome is new audio; today's tier and
  untreated come back as filters for the cut's existing chain. Thresholds in
  `media-processing.audio_treatment.speech_selection`.
  **Calibration, 11-19 (`storage/scratch/audio-only-20261118/b20/`):**
  (1) *Hum line 20 → 15 dB, for the operator to confirm.* On round 3 this scan agrees with `hum.py` on the
  fundamentals to within a few dB but reads 1063 at 19.4 (hum.py 22) and 58 at 16.6 (20), both under a
  20 dB line; clean recordings reach 12.0 at any harmonic. 15 dB is the middle of that gap on the meter the
  pipeline uses. The scan also finds strong third harmonics on the off-speed archive tapes (59, 61, 62, 63:
  21–44 dB) that `hum.py`'s fixed ±1 Hz missed.
  (2) *0.77 stands.* The original stop-word list was not saved; with the list now in code, the versions
  heard as inaudible score 0.00–0.60 and the gap runs 0.73 (989 model) to 0.80 (62 today), so 0.77 makes the
  same decisions as before (`b20/rescore_kept.py`).
  Also for stage C: count hum holds on gated weekly audio (a keyed tone in digital silence reads as hum in a
  synthetic test; round 3's gated recordings read 6–12 dB).
- **B21, pinned binaries (`bcba08e77`).** Both images install `deep-filter` 0.5.6 at
  `/usr/local/bin/deep-filter` (the configured path), choosing the artifact by `TARGETARCH`: amd64
  `x86_64-unknown-linux-musl` (static, sha256 `70775e25…f7da`), arm64 `aarch64-unknown-linux-gnu`
  (sha256 `14e02a1c…57166`); any other architecture fails the build, as does a digest mismatch, and the
  build runs `--version`. Upstream publishes **no checksums or signatures** for its release assets, so the
  provenance is the GitHub release over TLS plus the digests taken 11-19. **The aarch64 release artifact is
  byte-identical to the local binary used in rounds 1–5** (the plan had called it an unverified debug
  build; upstream ships it with debug info), so what was heard is what is pinned. Licence MIT OR
  Apache-2.0 (`LICENSE` at v0.5.6). `DeepFilterImagePinTest` keeps the two Dockerfiles and the config in
  step. **Not done, needs the operator:** running the downloaded binaries was refused by the session's
  permission check, so the x86_64 vs aarch64 comparison on the round-3 and round-4 parts and any timing are
  owed; the images have not been rebuilt.
- **Operator, 11-19 evening:** agreed the hum line of **15 dB** and that **0.77 stands**; gave permission to
  download and run the binaries and to do the rest of B21–B22.
- **B21 completed, 11-19.** Both builds run (`deep_filter 0.5.6`). On the 18 round-3 inputs and the two
  round-4 notched inputs the x86_64 and aarch64 outputs differ by at most **one 16-bit step** (3.05e-5, ≥ 76 dB
  below the signal), same lengths: no listening needed. Today's aarch64 outputs are **bit-identical** to the
  rounds' own. Timing on a quiet worker: 0.29–0.32× real time on aarch64 (13–14 s per 45 s); the x86_64 build
  under emulation ran 0.17×. The Sail image was rebuilt (digest check passed in the build) and every worker
  recreated with the binary; the production block was run in an amd64 bookworm container (digest OK,
  `--version` OK). The production image itself is rebuilt by the deploy. Evidence `b21/`.
- **Signature fix (`cae06bb8b`).** B20 had put the speech-treatment settings inside `audio_treatment`, which
  `MediaProcessingVersion::signature()` hashes whole: every banked edge decode and publication candidate would
  have read as stale, and an environment path would have entered the signature. Nothing ran in between
  (no run or section touched). They now live in `media-processing.speech_treatment`, outside the signature,
  as A5 rules for encode-side changes; the `audio_treatment` block is byte-identical to before B20, and
  `MediaProcessingVersionTest` pins it. So the "thresholds and binary sha256 join the processing signature"
  in the B22 brief is replaced: each part's choice, thresholds and the binary's sha256 are recorded in that
  part's audio report instead, and **banked evidence stays valid**. Inventory of outputs cut with today's
  treatment, which keep it unless re-cut: sermons of 463 historic and 18 weekly livestream runs, 311 talk
  sections (302 historic, 9 weekly); songs use the music profile and are untouched.
- **B22, activation (`8ef9901fb`).** `extractMedia(..., speechRun:)` chooses each speech part's treatment
  before the encode (`ExtractSermon` and `PrepareSectionPublicationCandidates` pass their run; music cuts and
  callers without a run are unchanged). `model` feeds the denoised WAV in as that part's own input and
  normalises from its own measurement with no further denoise; `today` and `untreated` use the cut's chain
  with the part's notches (`AudioTreatmentSettings::forChosenPart`); the part's report carries
  `speech_choice`. A denoiser failure fails the cut (retryable); nothing is published with a treatment
  nobody chose. Two changes found by running the real binary end to end:
  (1) `-D` aligns the start exactly (cross-correlation lag 0 on three parts) but returns **1,440 samples
  short**, so the part is padded with 100 ms of silence and cut back to its exact length; a part returned
  shorter than it went in still fails.
  (2) **The post-notch hum hold is dropped** (a proposal of §12.3 step 1, not heard): after a q=30 notch 7 of
  the 12 round-3 archive tapes still read above 15 dB (hum wandering with tape speed), three above 20 even at
  q=10, and those are the tapes the model was chosen for. Residual hum is reported, not held; the word check
  guards the voice. The notch stays q=30 (a wider one cuts into male voice fundamentals).
  Also: the untreated windows are transcribed first, and **with nothing to check against (no transcript, no
  speech cues) the model is not run and the part keeps today's tier**, so an unchecked model is never
  published. End to end on 11 round-3 parts (real binary, local Whisper, `b22/e2e.json`): 1066 and 989 →
  today (your answers), 1063 → untreated (the §12.4 case), 54, 61, 62 → model (your answers), 415, 1008, 1097
  → model (no difference), 58 and 59 → model (the two known misses); about 0.6× real time per part including
  the window decodes.
  `VideoExtractionSmartCutTest` timed out once on an FFmpeg decode under the parallel suite and passes alone
  (load, not this change).
- **Test infrastructure.** `ServiceSectionFactory` no longer backfills a video for a section cut as audio.
  `SermonContinuationScreenTest` (run 1116 §1951) failed once under parallel and passes alone; not touched
  this session.

## 12. Remaining work (written 11-18; B12–B19 done 11-19, §11.6)

### 12.1 Where things stand

B01–B11 landed on 11-18 (§11.5). B12–B22, including B18b, landed on 11-19 (§11.6).
Single-file intake and MP3 extraction are implemented. The implementation review found failures at
multipart classification, public replacement and historic export/import. §13 records the affected
cases and the evidence needed before stage C.

**Completion record for the four packages originally outstanding:**

1. ~~**B18b, multi-part intake and the manifest adapter.**~~ Done 11-19 (`a075c9030`, `40afa348a`; §11.6).
   To dispatch, the operator prepares an operation whose plan hash is the bindings file's sha256. Original brief: An ordered multi-file upload assembled by
   `ServiceSourceAssembler` with `putServiceSourceMap()` and the ordered membership in the dedup key
   (weekly code). Historic tooling only: an adapter that reads the 808-row manifest, binds each run to its
   sermon, refuses an unsettled binding, links 233 as a section of 235's service, records the incumbent's
   measured duration and sha256 as `incumbent_recording`, and dispatches under a historic import
   operation (staging, approval, queue routing). The 16 absorbed ids go into the release authorisation's
   `sermon_redirects`, mapped to production ids.
2. ~~**B20, the `deep-filter` seam.**~~ Components done 11-19 (`795fc2d6f`; §11.6); the per-part
   pre-render's wiring into `VideoExtractionService::extractMedia`, the report on the run, the thresholds in
   the processing signature and the inventory of banked evidence it stales move to B22. Original brief: Today's speech treatment is a filter chain inside the one extraction
   encode (`SectionAudioTreatment::partFilter`, one input per part in `VideoExtractionService::extractMedia`).
   `deep-filter` is a CLI on PCM, so B20 needs a **per-part pre-render** before the encode: hum scan on the
   part's pipeline PCM and per-harmonic notches; working gain; `deep-filter -D` on a 48 kHz WAV (sample
   count checked; crash, timeout or missing binary holds the part); the word check of §12.3 step 3 against
   the untreated version on 4–6 windows from the service transcript, banked by audio sha256, version and
   backend; fallback to the `afftdn` tier, then untreated; the chosen WAV then replaces the source span as
   that part's audio input, trimmed and normalised as now, with its sample count matched to the video
   span. The report records hum, notches, windows and scores. The thresholds join the processing signature.
   Changing the treatment stales candidates (§4.9): inventory banked evidence first.
3. ~~**B21, the pinned binaries.**~~ Done 11-19 (`bcba08e77`; comparison, rebuild and timing in §11.6).
   Original brief: Only an unverified aarch64 debug build exists locally
   (`enhance-spike-20261117/bin/deep-filter`, sha256 `14e02a1c…57166`). Fetch the upstream x86_64 and
   aarch64 release artifacts, verify them against upstream provenance, pin each sha256 in the root
   `Dockerfile` and `docker/8.4/Dockerfile`, record licences and image digest, and compare the two
   architectures on the round-3 and round-4 parts.
4. ~~**B22, activation**~~ Done 11-19 (§11.6). The brief as written before it was built: with timing on the worker architecture. Now also carries B20's wiring: in
   `VideoExtractionService::extractMedia`, each speech part goes through `SpeechTreatmentChooser` before the
   encode (cues from the run's service transcript); a `model` choice replaces that part's input with its WAV
   (sample count matched to the span), `today` and `untreated` prepend the notches to the existing chain
   (`today` with its `afftdn`); `SpeechTreatmentHeld` and `DenoiserUnavailableException` hold the part for
   retry; the choice report goes on the run; the `speech_selection` thresholds and the binary's sha256 join
   the processing signature. **Order:** rebuild the images and restart workers first, then inventory the
   banked evidence the treatment change stales (§4.9), then commit the wiring, since a commit with no binary
   in the workers holds every speech part.

Stage C (§8) still needs **A3, the canary's ground truth**, a frozen clone and the checks in §13.3.

Evidence lives in `storage/scratch/audio-only-20261118/` (gitignored): `ao1/` manifest and bindings,
`ao2/` design pass, `ao4/` meter re-score, `round3/` clips, answers (`answers/rulings/`), windowed
transcripts (`asr10/`, `window-words.json`) and the hum scan (`hum.py`). The schema dump is rebuilt from
the committed dump plus pending migrations, never from the dev database.

### 12.2 Packages, in order

The package text below is the original 11-18 brief. §11.6 records what shipped and §13 records the open findings.

Each: failing test first, focused tests, pint, PHPStan 0, full suite, one commit. Every migration rebuilds
the schema dump. The normal-output contract test names any new column that must be classified.

1. **B12, chains and readiness.** In `ProcessingPipelineBuilder`, leave `AssessSermonVideoQuality` and
   frame `GenerateThumbnail` out of every chain (initial, post-review, re-extract, adopted) when
   `RequiredMediaOutputs::requiresMainVideo()` is false; give a whole-service audio run its own
   `processingPipelineProfile()` (`service_audio`) and the livestream service chain; derive
   `ProcessingPhaseRegistry` offsets from the run's actual job classes. `HistoricProcessingResultReadinessService`:
   a main sermon cut as audio needs `audio_file_path` and its transcript, not video or thumbnail (the
   thumbnail rule in §11.1 is to be confirmed); a published audio song needs its clip of that kind; add a
   `IdentifySpeaker`: a
   whole-service audio run embeds the sermon cut, not the whole file. Check `CreateSermonTranscriptFromService`
   with no video. Also (second review): every `ProcessingRunOrchestrator` profile branch (`start`,
   `resumeAfterManualReview`, `startTranscriptionRound`, queue and failure-profile choice) and
   `ProcessingPhaseRegistry::pipelineForMediaType`/`jobClassesForPipeline`; the livestream-only checks on this
   path (`PublishApprovedServiceSection:78`, `PublicServiceContentEligibility:203`, `ReconcileServiceSections:43`,
   `Sermon:329`, `LivestreamCreateSermonService:45`, `SermonCreationService:460–470`), a test each; readiness for
   all three outcomes (video, audio, `no_recording`) defined here, not reworked in B16. Per-output release
   (G12) is **not** in B12: it belongs to the video plan (§4.1c, AM8).
2. **B13, portable bundles.** Carry `service_source`, `source_capabilities`, `incumbent_recording` and the
   speech-treatment report through the metadata serializer, and make an unknown key fail closed; audio-only main and section roles with size and sha256; `HistoricAssetPromotion` and release
   relocation for a sermon with audio and no video; the sermon-promotion bundle family too; a round trip of
   a whole audio-only run (export, import, readiness twice).
3. **B14, release, redirects, rollback.** A `sermon_redirects` table owned by the release: the absorbed second parts
   as an explicit id list (16 once 233/235 is corrected; regenerate `ao1/identity-bindings.json` with 235 surviving
   and 233 linked as a section to its existing row, and make `ao1/validate.py` check the rulings, not `order[0]`) redirect their dated URL to the surviving sermon,
   their feed item is withdrawn, both undone by rollback, which also restores the absorbed row's public state; every slug route
   (dated page, `/{slug}`, `/audio`, `/transcript`, thumbnails), sitemap, series, search and API covered; clip kind and MIME inside the signed membership.
   Q3a (PROD-ACTIONS item 8, every production media file archived and verified) gates the first
   production change; no production access in this package.
4. **B15, R1.** Tail measurement on the original axis (§11.1), proposal of `partial_recording` only with
   corroborated lost sermon (the sermon runs into the silence and its last words are not a closing, K16; false
   positives counted on the stored weekly runs, whose gated tails read −84 to −95 dB), `sermons.recording_metadata`. Fixtures shaped like 498, 511, 514, 516, 518,
   535 (lost endings) and 493, 537, 540, 545 (dropouts with sound returning).
5. **B16, R2** and **B17, feed availability**, as §11.1.
6. **B18, intake connected.** `processing_intent` on the API (`ProcessMediaRequest`) and the upload form;
   probe and `putSourceCapabilities()` at intake; ordered multi-file upload assembled by
   `ServiceSourceAssembler` into the run's working source with `putServiceSourceMap()`; intent and ordered
   membership in the dedup key; audit the 23 remaining literal livestream checks
   (`grep -rn "MediaType::Livestream" app`). Historic tooling only: an adapter that reads the 808-row
   manifest, binds each run to its sermon (`sermon_id`), refuses any binding that is not settled, links an
   existing row that becomes a section (create-or-link) and records the incumbent's measured duration and
   sha256 as `processing_metadata.incumbent_recording` for the shortening hold.
7. **B19, upload, review and presentation.** The whole-service option on the upload form; the candidate
   review panel plays an audio song's own MP3; "No recording is available" wherever R2 shows a sermon
   without media. Frontend skill applies; no Dusk under this programme.
8. **B20–B22, the speech treatment**, as §12.3, then the pinned `deep-filter` binary in the root
   `Dockerfile` and `docker/8.4/Dockerfile` (one artifact per architecture: x86_64 for production, aarch64 for
   the local workers that run stage C; each its own sha256, licences, image digest, timing on the worker; the two
   compared on the round-3 and round-4 parts and listened to if they differ; the binary's sha256 in the
   processing signature).

Then stage C (§8) on a frozen clone.

### 12.3 The speech treatment (re-fitted 11-18 on all three rounds)

Operator rulings: 11-18 **re-fit** the rule on every answer, not round 3 alone; 11-18 "no fallback", then
**11-19, after rounds 4–5 and the transcript measurements: "A fallback clearly makes sense here."** Q4 is
amended accordingly: `deep-filter` is the default, today's `afftdn` tiers stay as the measured fallback. A
crash, timeout or missing binary still holds the part (retried), so the output never depends on worker health.
Evidence: `storage/scratch/audio-only-20261118/refit/` (`notch_first.sh`, `windows.txt`) and `round4/`.

**The re-fit.** Of 33 named preferences (rounds 1–3; "no difference" and "can't tell" left out), the
model-always rule matches 26 (79 %; 27 counting round 2's capped choice on 85), against 19 for the
−25 dB line. The seven misses are 60 and 141 (untreated), 85 (capped), 58 and 59 (untreated), 989 and 1066
(today's). Only 1066, and 1063's reading (answered "can't tell"), were heard as harmful: both inaudible, both
weekly, both with strong mains hum (50 Hz peaks 50 and 22 dB over neighbours). The other five were
preferences for another version, with no version called harmful; 58's note says the untreated one it chose
was "still pretty bad". In round 2, 1081 and 1088 were "no difference" with today's version noted as worse.

**Hum first.** Notching 50, 100, 150 and 200 Hz (q=30) before the gain and the model keeps 1066's speech:
words per 11 s window 22/44/31/31, against 35/1/1/2 for the model without the notch and 30/40/32/32 for
untreated with the notch. The words are less accurate than untreated ("seven days" for "30 days"), so it
needs hearing: round 4, https://claude.ai/artifact/Mx4mCwhYTLqXb8D4YJVMFc (1066 and 1063, untreated, today's,
notch then model). 1063 is weaker evidence: re-cutting round 3's model clip at 0/11/22/33 s does not reproduce
round 3's empty window, so window placement or Whisper alone can make or lose a zero.

**The rule, for every speech part:**

1. **Measure hum** with a Welch average over fixed segments of the part's pipeline PCM (not the MP3), each
   harmonic of 50 Hz to 200 Hz against the median of its neighbours, the search width relative to the
   harmonic so an off-speed tape is still found. Notch each harmonic at least **20 dB** above its neighbours
   (round 3: clean recordings 6–10 dB; hummy tapes and 1063/1066 15–72 dB). Measure again; hum still above
   20 dB after the notch holds the part. The existing `hum_hz` filter's three harmonics become per-harmonic.
2. **Working gain**, then **`deep-filter -D`** on every part. No pause-level line.
3. **Word check, with fallback.** At least four and up to six 11 s windows on speech from the full-service
   transcript, spread across the part (a part too short for four is checked on what it has and the report
   says so), transcribed in the untreated version and the treated one. Score: the share of the
   untreated transcript's content words (stop-words left out) that the treated transcript keeps, in order,
   averaged over the windows with at least 5 content words. Words the treated version recovers are not
   penalised. If the model's version keeps under **0.77**, try today's `afftdn` tier for the part's pause level;
   if that also keeps under 0.77, publish untreated. The fallback tier uses the pause level measured after the
   hum notch (second review, finding 7). The report names the choice and every score.
   Measured (whisper-1, round 3 and 4): the four versions heard as inaudible score 0.00–0.63; every version
   kept by the rule scores ≥ 0.81 except the ones the rule replaces. On round 3 the rule agrees with **10 of 13
   named answers** (model always 9, the −25 dB line 8) and never picks a version heard as inaudible. Its misses
   are 58 and 59 (untreated chosen; rule gives model, today) and 62 (model chosen with "still pretty bad";
   rule gives today). It sends 1063 to untreated (today keeps 0.71); the operator preferred today there in round
   4 and called the reading "still pretty bad" untreated in round 3, so 1063 is the case to hear at stage C.
   **Why 0.77 and four windows (11-19, `refit/content-words-kept.json`):** no version scores between 0.73
   (harmed) and 0.81 (fine), so any line from 0.74 to 0.80 makes the same decisions; 0.77 is the middle. A line
   from 0.65 to 0.80 lets no inaudible version through; 0.85 and above replace program versions the operator
   chose (61, then 58). The score is agreement with the untreated transcript, which has its own errors on noisy
   audio, so fine versions score 0.81–0.90, not 1.0. Fewer windows, worst subset at the line: three change 2
   choices, two change 5, one lets 3 inaudible versions through. More than four was never measured; six adds
   coverage (66 s of a 30-minute sermon) at about $0.02 a part across three versions. Stage C records every
   score so the line is checked on recordings it was not fitted to.
4. **Record** the hum measurements, the notches, the window counts and any hold in the part's treatment
   report. The window transcripts are banked by audio sha256, version and backend and reused on a re-cut, so
   the choice does not change on a re-cut (whisper-1 gave identical text on 72 repeated windows). The
   thresholds (20 dB, 0.77, 5 content words, 4–6 windows) are config values bound into the processing signature, not switches.

**Evidence behind step 3 (rounds 4–5 and the transcript measurements, 11-18 → 11-19).** The first draft of
this rule (a word-count collapse check, no fallback) did not survive it.

- **Round 4** (https://claude.ai/artifact/Mx4mCwhYTLqXb8D4YJVMFc, `rulings`): for both 1066 and 1063 the
  operator preferred today's treatment, and named **the hum-notched model version as the inaudible one**. The
  notch does not stop the model losing the voice on these recordings.
- **Word count does not measure what the listener hears.** Both transcribers find a full count of words in
  1066's inaudible notched model version (22–44 per window), but the words are wrong: whisper-1 window 1 reads
  "spoke to him about the people of Nicosia. Did you not publish in your copy that during the next seven days",
  where untreated reads "about his royal decree. Did you not publish a decree that during the next 30 days". A
  word-count check passes both round-4 failures.
- **whisper-1 on round 3** (216 windows, `refit/whisper1/`, `refit/whisper1-words.json`): against untreated,
  the model's worst window is 0.10 for 1066 and **0.88 for 1063**, whose reading local Whisper scored 0.00. Every
  other model version is ≥ 0.52 (59). So on the production backend the check finds one of the three inaudible
  versions heard so far. The separation that §12.3 step 3 relied on (0.29 vs 0.84) was a property of local
  Whisper, as the second review warned (finding 9). Cost: 240 windows, 44 minutes of audio, $0.26 at
  $0.006 a minute.
- **Loudness removed by the model does not separate them either** (`refit/model-loudness-drop.json`): 1066
  loses 13.4 LU, but 1063 gains 2.0 and 59, 62 and 61, all acceptable, lose 10–11.

- **Transcript similarity is a better check than word count** (operator, 11-18: word count misses garbled
  words). Measure: the share of the untreated window's words that the treated transcript keeps, in order
  (windows with ≥ 8 untreated words; `refit/transcript-similarity.json`). Worst window per version, whisper-1 /
  local: the inaudible versions score **0.03/0.00 (1066), 0.08/0.00 (1063), 0.09/0.10 (1063 notched)**; every
  version not heard as inaudible scores at least **0.35/0.42** (59 and 62 model). It catches 1063 notched,
  which word count passed. It misses **1066 notched: 0.56/0.57**, inside the acceptable range (61's chosen
  model version 0.57). Its transcript is garbled, not clean (window 1 above), so the similarity measure sees
  the loss; the question is where acceptable versions sit. 59's and 62's model versions (0.35, 0.42) were never
  asked about audibility, so the acceptable range is not known yet. Round 5
  (window-by-window, transcript beside each clip) asks the operator which words in 1066 notched are heard.

- **Round 5** (https://claude.ai/artifact/NNhCTgibNW5L3Q9ghLtFF2, `rulings`): 1066 notched model, four 11 s
  windows, whisper-1 text beside each. Windows 1–3: "some words are missing or guessed" (notes: "Your
  transcription is wrong (eg Nicosia for decree)", "mostly wrong"); window 4: every word heard. Similarity per
  window, whisper-1 0.56 / 0.85 / 0.66 / 0.83, local 0.57 / 0.68 / 0.66 / 0.72: the fully heard window scores
  no higher than the faulty ones, so the measure does not separate them within this recording. The note
  suggests the listener heard "decree" where the transcriber wrote "Nicosia": the version may be followable by
  ear while defeating the transcriber. To be confirmed with the operator, not assumed.

- **Round 5 clarified (operator):** windows 1–3 have words that are inaudible in the treated version, and the
  transcript fills the gaps with invented words; the untreated version is easy to follow despite heavy noise.
  The "share of words kept" score above was too lenient: function words ("to", "the", "of") match whatever the
  meaning. **Content-word accuracy** (1 − word error rate over content words, treated against untreated,
  windows with ≥ 5 content words; `refit/content-word-accuracy.json`), mean of the four windows on whisper-1:
  inaudible versions −0.03, 0.00, 0.27, 0.53; then 62 model 0.47 and 59 model 0.50 (audibility never asked),
  415, 989 and 61 model 0.70–0.80, everything else ≥ 0.84. **Operator, 11-19:** the variation is the
  measure: a treatment that harmed the audio changes the transcript's words significantly, one that did not
  changes them little; no listening is needed to confirm each case (the round-6 page was withdrawn unanswered).
  What remains is where "significant" starts: unharmed treatments sit at 0.84–1.00 and harmed ones at ≤ 0.53,
  with 59 and 62 model (0.47, 0.50) on the harmed side.

- **Noise floor and direction (11-19).** whisper-1 re-run on all 72 untreated windows gave identical text every
  time (`refit/noise-floor.json`; $0.08): any change in the words comes from the audio. The reference can itself
  lose words (415 window 3: untreated "can't see, and the problem of being paralyzed. rush in."; both treated
  versions keep the full sentence), so the score counts only **content words the untreated transcript has and
  the treated one loses**, in order (`refit/content-words-kept.json`). Mean over the four windows, whisper-1:
  1066 model 0.00, 1063 model 0.27, 1063 notched 0.32, **59 model 0.60, 1066 notched 0.63, 62 model 0.65,
  1063 today 0.71, 989 model 0.73**; every other version ≥ 0.81. All four versions heard as inaudible fall below
  0.75, together with four versions whose words changed as much. Per window the measure is too noisy (55 and
  56 today, both fine, have single windows at 0.36 and 0.44); the mean of the windows is the unit.
  **Candidate rule (superseded by step 3: a 0.77 line with fallback): hold under 0.75.** On
  round 3 that holds 5 of 18 model versions: 59 and 62 of the 12 archive recordings, and 989, 1063 and 1066 of
  the 6 weekly ones (chosen for being noisy, so not a weekly rate).

Heard so far, the model makes the voice inaudible on four weekly versions, all with strong mains hum (1063's
reading and 1066, each with and without the notch). No archive version was reported inaudible, but rounds 1–3
asked only for a preference, so that is not evidence that the versions not chosen were audible. Transcript
similarity below about 0.2 would hold three of the four; the fourth (1066 notched, 0.56) is garbled but scores
as high as versions whose audibility was never asked. Settled 11-19 by the fallback in step 3.

### 12.4 Owed by the operator

- R1 (11-19): the review rule for an ending with no closing and no cut-off mid-sentence, and the 0.5 s
  trim margin, are proposals; hear the six padded tapes at stage C.
- R2 (11-19): new no-recording records are quarantined; decide whether a weekly one is published by hand
  or by the release.

- §12.3: hear 1063 at stage C (the rule publishes it untreated).
- §12.3 step 1 (11-19): the post-notch hum hold was dropped on the round-3 measurements (§11.6 B22); say if
  residual hum should flag for review instead.
- B18b (11-19): to dispatch, prepare an operation whose plan hash is `ao1/identity-bindings.json`'s sha256.
- Calibrate the shortening hold (120 s and 10 %) on ruled examples, once A3 gives some.
- Confirm that audio-only and no-recording sermons take no generated thumbnail (§11.1).
- Q3a: the production media archive (PROD-ACTIONS item 8), before the first production change.

## 13. Implementation review, 2026-11-19

**Review recommendation:** hold stage C and the weekly rollout. All 17 paired services take a path
that loses the audio artifact required for classification. Independently, a weekly re-cut can replace
the MP3 already served to listeners before the shortening decision protects it.

**Evidence at `8ef9901fb`.** Six focused test files passed in Sail (36 tests, 155 assertions), covering
multipart intake, historic dispatch, treatment selection, no-recording records, tail assessment and
audio-only extraction. The findings below follow the implementation across those boundaries. The
hum-scan allocation was also reproduced in isolation. This review did not rerun the full suite,
process archive recordings or exercise a production release. All 13 findings below were fixed on
11-19 (§13.4); the §13.3 acceptance on archive recordings is still owed before the canary.

### 13.1 Processing and release blockers (P1)

1. **Multipart transcription loses the service audio.** Each part is transcribed under a synthetic
   processing ID. The artifact writer cannot attach the audio to a run with that ID. The parent gets
   the merged transcript cues, but classification throws when it requests the parent's archived audio.
   Archive one playable recording on the joined timeline under the parent run, with the part transcripts
   separately identifiable. Exercise the real artifact writer through classification. [Transcription](../../app/Services/Media/Audio/JoinAwareServiceTranscription.php) · [Artifact storage](../../app/Services/Media/Audio/ServiceArtifactStorage.php) · [Classification](../../app/Jobs/ClassifyServiceAudio.php)
2. **A shortening hold can arrive after public replacement.** Re-extracting the same run writes to its
   existing public MP3 key before measuring the incumbent. The comparison can therefore report zero loss
   after the old bytes have gone. On a fresh weekly run the keys differ, but submission can still attach
   the new MP3 while its shortening flag awaits review. Measure the old object first, stage the cut at a
   distinct key and switch the public reference only on acceptance. [Extraction](../../app/Jobs/ExtractSermon.php) · [Submission](../../app/Jobs/SubmitToProcessing.php)
3. **The first cut of a paired tape skips the shortening check.** Before submission links the sermon,
   the check falls back to date and service. Two matching sermon rows make it return without assessing
   either, even though the manifest identifies the survivor and supplies its measured duration. Resolve
   the bound survivor first. Test reversed pair 323/322 with a cut short enough to trigger the hold.
   [Shortening check](../../app/Actions/FlagSermonRecutShortening.php) · [Manifest dispatch](../../app/Services/HistoricMedia/HistoricAudioServiceDispatcher.php)
4. **Production import cannot keep the partner talk in 233/235.** Staging retypes 233 as a section
   talk and keeps its slug. On import only the main sermon, 235, gets a production target. The existing
   partner-talk slug then conflicts with the unbound section publication. Carry a census-verified
   production binding for that section and test against a destination where both public rows already
   exist under different primary keys from staging. [Production import](../../app/Services/HistoricMedia/HistoricMediaGraphPersister.php)
5. **A confirmed silent sermon cannot pass export readiness (R2).** Exact silence marks the run
   excluded even when it creates or links a confirmed no-recording sermon. Readiness rejects the run
   before it examines the sermon's availability. The readiness test starts with a completed run without
   that exclusion. Exercise exact silence through export and import, with a separate assertion that an
   unconfirmed silent source remains excluded. [Silent-source outcome](../../app/Jobs/AnalyzeSegments.php) · [Readiness](../../app/Services/HistoricMedia/HistoricProcessingResultReadinessService.php)
6. **An existing video sermon can stop an audio service's songs.** Adoption requires a numeric picture
   height. An MP3 without cover art supplies none, so the run misses a suitable existing video sermon.
   Submission then rejects the lower-ranked audio replacement before song preparation. Use the probed
   capabilities in the adoption decision. Verify that the incumbent video stays published and the audio
   run prepares its song candidates. [Adoption](../../app/Services/Sermon/BetterSermonRecording.php) · [Submission](../../app/Jobs/SubmitToProcessing.php)
7. **The hum scan exceeds the worker memory limit on long speech parts.** It expands the entire
   2 kHz decode into PHP arrays to inspect up to eight 32.8-second windows. In an isolated Sail check,
   the array operations peaked at about 398 MiB for 45 minutes and exhausted the production 512 MiB
   limit at 70 minutes. Decode or stream the sampled windows independently and repeat the long-part
   check under the production limit. [Hum scan](../../app/Services/Media/Audio/MainsHumScan.php) · [PHP limit](../../docker/production/php.ini)

### 13.2 Further correctness findings (P2)

8. **A dispatch failure can strand multipart intake.** The run is persisted before queue dispatch.
   If dispatch throws, cleanup deletes the assembled FLAC, and resubmission can deduplicate to the
   pending row that now lacks its source. Transfer ownership of the FLAC when the run is persisted.
   Test a queue failure followed by resubmission and a successful retry. [Multipart intake](../../app/Services/Sermon/LivestreamSegmentationService.php)
9. **Song approval does not verify the reviewed bytes.** Candidate preparation stores the MP3 path,
   reuse checks existence, and promotion hashes the file currently at the key. A different playable MP3
   can be published under the reviewed candidate ID. Store size and digest at preparation, verify both
   on reuse and promotion, and test substitution with a same-duration clip. [Preparation](../../app/Jobs/PrepareSectionPublicationCandidates.php) · [Publication](../../app/Services/ChurchService/SectionPublication/SongPublicationHandler.php)
10. **An earlier utterance can decide whether a sermon lost its ending (R1).** The latest cue anywhere
    before the planned end can qualify. An earlier prayer's “Amen” can mark an untranscribed ending
    complete, and a stale fragment can mark it partial. Require words inside the final sermon span
    close to the last audible moment. Test that distant or absent cues send a padded ending to review.
    [Tail assessment](../../app/Services/Media/Audio/RecordingTailAssessment.php)
11. **Retry can undo a manual decision that a sermon is complete (R1).** The pipeline treats
    every false partial-recording flag as its own. The admin save changes the boolean without recording
    who cleared it. Persist manual ownership when the operator changes the decision, then retry the
    original assessment and verify that the manual clear survives. [Admin save](../../app/Actions/SaveSermonDetails.php) · [Applying the assessment](../../app/Services/Sermon/SermonCreationService.php)
12. **Recovered audio leaves a sermon marked unavailable (R2).** An upsert can attach a verified MP3
    while leaving `recording_availability=no_recording`. The public page and API still say it has no
    recording, and readiness skips media checks. Update availability with the successful attachment,
    keep the earlier reason as provenance, and test public presentation and readiness after recovery.
    [Sermon upsert](../../app/Services/Sermon/SermonCreationService.php) · [Readiness](../../app/Services/HistoricMedia/HistoricProcessingResultReadinessService.php)
13. **Later service-list edits miss completed audio runs.** The reconciliation dispatcher still
    selects completed livestreams by media type. A corrected order of service can therefore leave an
    audio run's sections and song links stale. Use the whole-service scope and exercise the canonical-list
    change event after an audio run completes. [Reconciliation dispatcher](../../app/Services/ChurchService/ChurchServiceReconciliationDispatcher.php)

### 13.3 End-to-end acceptance before the canary

| Case | Evidence to retain |
|---|---|
| A paired service reaches classification | The classifier reads the parent run's archived audio. That artifact plays across the join and spans both parts on the same timeline as the merged cues. |
| A weekly re-cut is held for shortening | Capture the incumbent public URL and SHA-256 before extraction. Both a same-run re-extraction and a fresh weekly replacement leave that URL serving the original bytes throughout review. |
| The 233/235 service imports into a production-shaped destination | Start with both public rows and shifted primary keys. After bound import, the original 235 row is the sermon, the original 233 row is the partner talk linked to its section, and both identities and URLs survive. |

### 13.4 Fixes, 2026-11-19 (uncommitted)

Each finding has a regression test written against the reported failure (finding 1's was run red on
`8ef9901fb`; the others were not re-run against it). Full suite: 12,008 tests passed in Sail;
PHPStan 0 errors. No archive recording was processed.

| # | Fix | Test |
|---|---|---|
| 1 | Each part's artifacts are recorded on the parent run as `part-N-<kind>` with its axis offset (`ServiceArtifactStorage::beginPartScope()`), and the whole joined recording is archived as the run's own `audio` after the parts | `MultipartServiceAudioArchiveTest` (real writer through `ClassifyServiceAudio`) |
| 2 | The incumbent is measured and hashed before the cut (`FlagSermonRecutShortening::measureIncumbent()`); with an incumbent the cut is staged at `<id>_sermon_<sha12>.mp3`; a held re-cut parks the run before `SubmitToProcessing` (only song candidates continue). Confirming the sermon section records an acceptance bound to the incumbent's sha256 and the cut's length (±1 s) and resumes the run (`AcceptSermonRecutShortening`); "confirm all" skips a held re-cut | `ExtractSermonTest`, `FlagSermonRecutShorteningTest`, `AcceptSermonRecutShorteningTest` |
| 3 | `incumbent()` resolves the bound survivor (`sermon_binding.main_sermon_id`) before the date/service fallback | `FlagSermonRecutShorteningTest` (survivor second, as 323/322) |
| 4 | The production binding accepts `section_targets` (section key → census sermon id), census-verified like the main target; the section's row is replaced in place, its staging retype applied as a correction. Binding refuses a section publication whose slug a census sermon holds without a target | `ProductionSermonBindingTest` (233/235 shape, ids 9233/9235, replay `already_present`) |
| 5 | Readiness audits, rather than rejects, a silent run that keeps a confirmed no-recording sermon; an unconfirmed silent source stays excluded. `recut_shortening` and its acceptance are classified local-only for export | `AnalyzeSegmentsSilentSourceExclusionTest`, `SilentSermonExportImportTest` |
| 6 | `BetterSermonRecording::quality()` ranks a source probed as having no moving picture at height 0 (cover art is no picture) | `BetterSermonRecordingTest` |
| 7 | The hum scan decodes to a temporary file and reads only its sampled segments | `MainsHumScanTest` (75-minute part under 64 MiB) |
| 8 | The run owns the assembled FLAC once its row names it, so a dispatch failure leaves it for the deduplicated resubmission and retry | `WholeServicePartsUploadTest` |
| 9 | Preparation records each candidate file's size and sha256; reuse requires them to match; song publication refuses a clip whose bytes differ, before anything moves | `SongPublicationHandlerTest`, `PrepareSectionPublicationCandidatesTest` |
| 10 | The tail's last words are the last cue inside the final span ending within 10 s of the last sound (`recording_tail.last_words_within_seconds`); none → `ambiguous_ending` | `RecordingTailAssessmentTest` |
| 11 | The admin save records `partial_recording_source: manual` with who and when on any change; the pipeline never overrides `manual` | `SermonCreationServiceTest` |
| 12 | Attaching an MP3 to a no-recording sermon sets `available` and moves the reason to `recovered_from_no_recording` (both upsert paths and `SubmitToProcessing`) | `SermonWithoutRecordingPageTest` (page, API, readiness) |
| 13 | The reconciliation dispatcher selects `wholeService()` runs | `ChurchServiceReconciliationDispatcherTest` (canonical-list event) |

Behaviour changes to know: a candidate prepared before digests existed is re-cut on its next
preparation and cannot publish until it is; a staged re-cut that is later superseded leaves its old
staged MP3 on the public disk for cleanup rather than deleting it.

## 14. Stage C canary log, 2026-11-20 and 11-21

The canary is the frozen clone `crockenhill-audio-canary` (DB `crockenhill_rehearsal_audio_canary`, local Whisper). Nothing in it is public.

### 14.1 Code changes made during the canary

| Commit | Change | Test |
|---|---|---|
| `713c460d1` | A held historic run resumes inside its recorded staging context (`ProcessingRunOrchestrator::resumeAfterManualReview`), so its retained source is found. Before this, every resumed run failed "Original video file not found". | `it_resumes_a_historic_run_inside_its_recorded_staging_context` |
| `c831a6171` | `FlagSermonRecutShortening` records but does not hold a much shorter cut when `sermon_binding.source` is `audio_only_identity_bindings` (the pipeline's cut replaces the archive's whole-side row). Any other binding still holds. | `FlagSermonRecutShorteningTest` (two cases) |
| `60568c0fc` | `TrimSermonLeadingQuiet::forSpans()` judges the opening of every span for a long quiet lead-in, not only the first. Audited as `leading_quiet_spans`. | `TrimSermonLeadingQuietTest` |

`AcceptSermonRecutShorteningTest` is a known flake (about 20%, random-status factory); it fails the same without these changes.

### 14.2 Outcomes by occasion

- **Completed:** 38, 63, 128, 130, 142, 154, 163, 216, 241, 246, 321, 323, 514, 535 and the earlier 233/235, 493, 537 cases.
- **Source audio is largely missing, so no sermon is published:** 37 (silent 141–2031 s), 498 (unobservable 150–2343 s), 540 (digital silence 425–1865 s), 545 (420–1410 s), 516 and 518. For 540 the staged part's sha256 equals the manifest's, so the silence is in the archive's own file and not from assembly. The transcript guard refused 540 and 545 ("no transcript evidence for 71.4% / 49.1% of its span"). **Ruling 11-21: all six are marked `partial_recording`** (source `manual`) on their rows. Their failed runs were not retried.
- **Still held:** 511 (children's service, last ~1000 s unintelligible); the composition reviews for 516 and 518.

### 14.3 Second listening page, 11-21 (https://claude.ai/artifact/7hVnnAzEdihkfiQorUoUuN)

Five delivered cuts, each with its start, join pause and end. 130 and 323 were ruled fine. Three problems were found:

| Run | Answer | Cause measured from the source | State |
|---|---|---|---|
| 142 | The second half of the join is just noise | Part two opens at 2682.67 s; the voice starts near 2708 s (about 25 s of room noise at about -35 dB). The trim only judged the first span. | **Fixed** in `60568c0fc`. Not yet re-cut in the canary. |
| 241 | The join has no speech | The reading and the sermon meet at 3012.92 s, so the planner makes no cut between them (the 1050 rule). The reading's voice ends near 2999 s and the sermon's first words are near 3026 s: about 27 s of non-speech sits in the output. The noise is only about 10 dB under the speech, with a cough at -6 dB, so the level trim cannot separate it, and the whole-second cue start (3012.9 s) is 13 s early. | **Open.** Needs word-timed placement of both edges of a join where parts meet. |
| 128 | The reading's and the sermon's Amens are clipped | The transcript has "Amen." at 1509.8–1510.4 s and the edge decode puts the next line's first word ("Well,") at 1509.94 s, inside it, so the cut falls at 1510.31 s while the Amen decays to about 1510.55 s. The sermon's end (3249.74 s) is the same kind. | **Open**, see below. |

The operator's direction on 11-21: word times are needed for the end of a span as well as the start.

### 14.4 The cue-end floor that was tried and reverted

A rule that stops an end falling before the closing cue's end plus the 0.3 s tail, when the decode places the next line's first word inside the closing cue, made 128's red test pass. It also moved ruled endings in `RuledEndingsRegressionTest` and its shards: 4 in the edge-test file and about 9 across the sets for the first version (1077 by +1.45 s), and 7 for the narrowed version (1138 by +2.7 s). Early decodes are common in the ruled set and most of those cuts were accepted as they stood. Everything was reverted (code, test and the one fixture edited). **Lesson:** a cue-based floor on spoken ends contradicts the ruled endings; do not retry it without a measurement across the ruled set.

### 14.5a Edge windows denoised, 11-21 (measurement only, no code)

Proposal under test: build the edge rules' level evidence from a denoised stretch of about ±30 s around
each planned edge, rather than from the raw recording. The 16 edges of 128, 130, 142 and 241 were cut ±35 s
from the original sides (the canary's staging copies were reclaimed), and run through the pipeline's
`deep-filter -D`. Margin = 90th minus 10th percentile of 50 ms windows over ±30 s. Files, scripts and
`margins.json` are in `storage/scratch/audio-only-20261121-denoise-edges/`.

| | Raw | Raw + 80 Hz high-pass | Denoised | Denoised + 80 Hz high-pass |
|---|---|---|---|---|
| 128, 130, 142 (13 edges) | 22–30 dB | 22–33 dB | 50–66 dB | 55–80 dB |
| 241 (3 edges) | **8–14 dB** | 20–29 dB | 33–44 dB | 57–64 dB |

- **142 (start of part two):** denoised, 2680–2706 s sits at −70 to −82 dB with the voice at 2707 s (−27). Raw it was
  −35 to −41 against −22, which `60568c0fc` may already handle. Denoised, it is unambiguous.
- **128 (reading's Amen):** denoised, the Amen runs 1510.05–1510.60 s and is below −60 dB by 1510.60, under −78 by 1510.70.
  The next word starts at 1511.30. The delivered cut (1510.31) is at the Amen's loudest point. This is the evidence
  §14.5 item 1 needs, and it does not depend on the decode's timing for "Well,".
- **241 (touching parts):** most of the gap's energy is **below 50 Hz** (rumble), which `deep-filter` leaves.
  So denoising alone left the gap at −33 to −36 dB against speech at −24. With an 80 Hz high-pass before measuring,
  2999–3008 and 3016–3025 s fall to −66 to −85 dB. Bursts remain at 3002, 3009–3010 and 3013–3014 s (−36 to −47 dB,
  the cough among them), so a level rule alone would still see sound there. The split needs "no words" as well,
  as §14.5 item 2 already says.
- **130 (the join that worked)** has raw margins like 128's and 142's. The level evidence was no better there:
  its edges happened to fall in long, clear pauses.
- Denoising lowers the speech level (p90) by 5–13 dB. So the denoised stretch is evidence for where sound stops
  and starts, never audio to cut. Whether it eats quiet word onsets is unmeasured: the ruled-endings replay must show it.

**Ruled-endings replay, 11-21 — denoised levels must not replace the level log.** For every ruled-endings
fixture, ±45 s around each ruled point was re-cut from the source (951 windows, 593 fixtures, 24.6 h), then
measured four ways at the pipeline's settings (48 kHz frames of 1024 samples, kept as stereo, 8 kHz `astats`):

- trim: the fixture's own levels, cut to the windows
- raw: re-measured
- hp: 80 Hz high-pass
- dn: `deep-filter -D`, then high-pass
- dng: as dn, but first gained to −23 LUFS (±40 dB) as `SpeechTreatmentChooser` does. Without that gain,
  `deep-filter` returns digital silence on quiet windows: 232 of the 951 had more than 20% `-inf` frames.

The threshold was mapped by rank, so the same share of the window's levels falls below it. Each set was replayed
through `CueSafeExtractionPlan` and judged by `assertRuledEdge`. On the original levels, all 1,589 rulings are met.
Scripts and outputs are in `storage/scratch/ruled-endings-denoise-replay-20261121/`.

On the 1,204 rulings that could be judged in every set (1,045 distinct):

| Set | Cut moved > 0.05 s | Ruling no longer met | Of those, moved inward |
|---|---|---|---|
| trim | 6 | 0 | — |
| raw | 15 | 4 | 1 |
| hp | 40 | 13 (11 rulings) | 7 |
| dn | 152 | 104 (90 rulings, 8.6%) | 85 |
| **dng** | **153** | **109 (95 rulings, 9.1%)** | **92** |

- The pipeline's gain does not rescue it: dng breaks 109, and 94 of them are the same rulings dn breaks.

- The two controls hold. Cutting the level log to windows changes nothing. Re-measuring moves 4 rulings, which is
  the measurement path's own noise.
- Denoised levels pull cuts **inward across sound**: median shift 2.7 s. Broken: 34 song ends and 39 other ends
  (sermon Amens, held words), plus 28 other starts. The denoiser removes quiet sound that the rulings count as
  sound: sung tails, held words, room tone before a voice. This is the onset-eating risk named above, now measured.
- The high-pass alone breaks 13. It is cheaper, but not free either.
- 285–363 rulings per variant set could not be judged. The decode window is chosen from the levels, so new levels
  pick a new window, and the fixture holds no words for it (`OutputEdgeTimingsMissing`). Trim loses 85 the same way,
  because the plan places every edge of the run, and some edges fall outside the windows. Judging them would need
  new Whisper decodes.
- `deep-filter` throughput: about 3× realtime per core (951 windows in about an hour on 8 workers).

**Consequence for §14.5:** keep the raw level log for every edge. Use a denoised, high-passed stretch only as
*extra* evidence at a join, on every source alike. It answers one narrow question: is the gap really free of speech?
Read it together with "no words" (241). It must never be the level the cut is placed on.

**Join check, 11-21 — one check for every join, video and audio alike.** Joins are consecutive output segments in
the 596 ruled-set plans: 331 joins, 139 of them touching. Each was measured as dng over ±30 s and decoded with the
pipeline's edge request (whisper.cpp large-v3-turbo). The canary's five joins were measured the same way.

- A *voiced run* has denoised frames ≥ p90 − 25 dB, lasts ≥ 0.3 s and is overlapped by a decoded word (±0.25 s,
  since whisper.cpp emits zero-length words).
- *Dead air* is the time kept from the last voiced run before the end cut to the first one after the start cut.
- A cut *cuts in* when a voiced run carries on ≥ 0.15 s past it.
- Scripts and results: `storage/scratch/join-check-20261121/`.

| Canary join | Dead air | Cuts in | Verdict heard |
|---|---|---|---|
| 241 m1 (touching) | 28.1 s | — | bad |
| 142 e1→s2 | 24.2 s | — | bad |
| 128 e1→s2 | 1.3 s | end, yes | bad (Amen clipped) |
| 130 m1 (touching) | 2.4 s | — | fine |
| 130 e2→s3 | 4.6 s | no | fine |

- All five canary joins are classified correctly, and they stay correct at a minimum run of 0.4 s. At 0.2 s, a cough
  masks 241. Words alone are not enough: Whisper smeared one phrase across 241's whole gap. Levels alone are not
  enough either: the cough and bursts look like speech.
- Raw level does not separate the failures. The dead stretch sits 13 dB (241) and 22 dB (142) under the window's p90,
  inside the −20 to −40 dB range of ordinary video gaps. So a raw-margin trigger would not pick the canary out.
- **Video:** median dead air is 3.1 s (p90 12.7 s). 106 of 331 joins have ≥ 5 s, and 62 have ≥ 8 s. That count is
  sensitive to the threshold: 84–150 joins across p90 − 30 to −20 dB. Of 192 cut joins, 13 cut in at the end and
  11 at the start.
- Spot checks of the video cut-in flags show real defects: 3c21ce64 cuts mid-"reading" at 2279.00, and 249ce9a3 cuts
  mid-"Dave" at 2170.76. Others leave a blip of the next sentence's onset: 012943ab, 30c51075, 4bcd5fca.
- **The ruled set cannot validate this on video.** Of the 192 cut joins, only 7 end and 3 start edges are ruled.
  None of the 24 cut-in flags is ruled. Video joins have never been listened to as joins. "Joins work on video" is
  untested, not proven.
- Two things confound video dead air:
  - Music kept next to a song. The denoiser removes it, so it reads as "no speech", but it is not dead air.
  - A 35–60 s Whisper window that opens in music can hallucinate "Thank you." and drop speech (222d0228: voice from
    2211.5 s, words from 2215.2 s). The pipeline decodes shorter windows placed on speech. This is a limit of this
    measurement, not of the pipeline.

So the check finds the canary's failures, and it flags video joins too. What those flags are worth needs listening:
a page sampling flagged and unflagged joins from both media.

**Join listening page, 11-21 (https://claude.ai/artifact/M1zfsx7iBqkwAyFpkjtro2):** 33 joins, blind to the
flags. Video: 10 cut-in flags, 8 with ≥ 8 s of dead air, 5 with 5–8 s, and 7 unflagged controls. Audio-only: the three
canary joins nobody had listened to as joins. 537 (5.4 s) and 235 (6.0 s) are flagged; 514 (0.9 s) is not. The
check also finds the canary's earlier five, which are already ruled, so they are not asked again. Answers save to
`rulings/<question id>`. The flags behind each question are in
`storage/scratch/join-check-20261121/listen/answers-map.json`, and the builder is `build_listen.py`.

**Operator's answers (33 of 33, saved in `listen/answers/rulings/`):**

| What the check said | Joins | Heard as wrong |
|---|---|---|
| Cuts into speech | 10 (all edited) | 6, all on the flagged side (3 end, 3 start); 4 fine |
| ≥ 5 s with no speech, touching parts | 8 (6 video, audio 537 and 235) | 0 |
| ≥ 5 s with no speech, edited | 7 | 5 "too long a gap", all after the start cut (7.7–28.9 s) |
| Passed | 8 (514 audio, 7 video) | 2: both starts cut into (15e48c48, re-asked, is fine) |

**Operator's rulings, 11-21** (corrections to my first reading):

- **No song may be in a join between two speech sections.** Music at a join is a defect, not a confound to discount.
- **A blip of a word is not acceptable.**
- **5 s removed is pointless; 5 min removed probably is not.**

Read with those rulings:

- **Touching parts:** 1.5–7.5 s pauses all sounded fine, including both audio-only joins. Only canary 241's 28 s
  was too long.
- **Edited joins:** every gap heard was *after the start cut* (5 of 7):
  - 68c88f92 keeps the outro of the song "What gift of grace" (removed, 1903–2191 s) after the join, which is a
    defect under the rulings.
  - e68eedaa (7.7 s) was heard as fine.
  - 4170f098 is **a measurement failure, not a song or a gap**. The song is removed before the join, and the
    sermon opens on sound straight away (the clip runs at −15 to −20 dB from the join). My decode window there
    opened in the song and returned no words, and its denoised levels collapsed to `-inf`. So its "25 s" was never
    real.
- **Cutting into speech:** precision 6/10, recall 6/8.
  - The four false flags were heard as fine, so they leave no audible blip. I had wrongly called them blips
    from word timings.
  - Three are end cuts at a word boundary where the sound runs on unbroken: e5580aa2 "word. | We're",
    4bcd5fca "reconciliation | (and)", 30c51075 "morning. | Let". The fourth is a start (d2d241cb). The
    0.15 s carry rule reads continuous sound across a word boundary as a word being cut.
  - Both misses are starts that begin mid-sentence in a micro-pause between words: cada0690 "…particular | text",
    af851a4b "…promised | and how". The levels drop there, so no voiced run crosses the cut. Word timings don't
    separate these from fine starts either. A start needs sentence-level evidence: does the kept part begin a
    sentence?
- **15e48c48: fine, once re-asked.** The cut removes 5 min (2036 → 2336 s): the prayer before the sermon, the song
  "Yes Finished! The Messiah Dies", and the children's dismissal. The first answer ("a 5 second cut is pointless")
  was given to my label "0:05:00 removed", which reads as 5 s. Labels now read "5 min 0 s removed" (page version 2),
  and the re-asked answer is "fine".
- **Audio-only:** all three joins were fine. No answer splits by medium.

**Join defects heard, in all:** 13 of 33 joins (all video). That is 6 speech cuts the check found, 2 mid-sentence
starts it missed, and 5 long gaps after a start cut (one of them a kept song outro). "Joins work on video" does not
hold: the canary's failures are one class across both media. What to change is open, for the next session; candidates
are listed in §14.5 Next item 5.

### 14.5b Join defects traced to the rules that placed them, 11-21 (analysis; no code)

Each of the 16 joins heard as defects (13 video from the join page, plus canary 241, 142 and 128) was traced to the rule
that placed its cut, through the plan's `cue_edge_widening` entries in
`storage/scratch/join-check-20261121/dump.jsonl`. Each rule was then counted across the 192 edited video joins in the
ruled-set plans, against the join check's flags (`results-25-0.3-dng.json`). The flags are the check's, not heard,
except where a run is named.

There are five causes. Four of them share one fault: **a transcript timestamp is used as the cut itself**. Words
should say which pause to cut in; the levels should place the cut inside it.

| | Cause | Heard | Across the 192 edited joins |
|---|---|---|---|
| **C1** | **An end is held to the next line's cue start.** Beside a song, `CueSafeExtractionPlan::beforeNextLine` bounds the end at the start of the following cue, with no level check. Cue starts are coarse (whole seconds in some transcripts). So the cut can land inside the last kept word: 3c21ce64 at 2279.00, before "word." (2279.64–2279.96); 249ce9a3 at 2170.76, inside "Dave." (to 2171.06). The tail branch can also run on into the next line: b801cb72 ends 0.26 s into "Let's". | 3 ends; canary 128's Amen is the same family (a decoded next-word onset used as a ceiling) | 24 ends held this way, 9 flagged as cutting in (37%), against 3 of 168 for every other end (2%). 10 of the 24 fall inside the kept word. |
| **C2** | **Starts in a transcript gap are never placed.** `OutputEdgeWordTimings::timingWindow` returns null when no cue touches the edge and there are not cues within 1 s on both sides ("an edge in a longer silence, which whole cues place"). The section boundary is then used as it is, with no audit entry. After a removed song, that "silence" is the song's outro (68c88f92, 2190.63), speech Whisper dropped after music (af851a4b, 1995.95), or a dead feed under a 30 s smeared cue (09617a06, 1789.05). | 3 | 46 of 192 starts (24%); 15 of them have ≥ 5 s of non-speech. |
| **C3** | **A start can begin mid-sentence.** The start goes to the word pause nearest the section start. The cue can itself begin mid-sentence (cada0690 "particular \| text", 4a35cf41 "was \| right."). The section boundary can be late (69a30297 "recently, \| but"). Or the decode can lose the opening, so the nearest pause is 20.7 s on (928c74c8, "every"). Ends have `SpokenEdgeSentenceCheck`; spoken starts have no sentence rule (song starts have `afterSongOpeningSentence`). | 4 (including both of the check's misses) | 14 starts cut at a zero-length pause, 6 flagged as cutting in (43%). |
| **C4** | **Long non-speech after a start.** Its sources are first words smeared over the gap, song outros and room noise. | 5 | 39 starts have a first word longer than 1.5 s. `60568c0fc`'s every-span trim was replayed on the 42 starts with ≥ 5 s of non-speech: it fixes 19, leaves 4 still at ≥ 5 s, and does nothing for 19. 16 of those 19 follow a song, where outro or noise sits above its p75 − 12 dB floor (5d6f3ec1 and 68c88f92 among them; 679c5a30 and 09617a06 are fixed). |
| **C5** | **Parts that meet are never cut** (the 1050 rule), so 241's 28 s stays. | 1 (audio) | Touching video joins of 1.5–7.5 s all sounded fine. |

142 is expected to be fixed by `60568c0fc`. The check's four false cut-in flags are a fault in the measurement script
(it reads continuous sound across a word boundary as a word being cut), not in the pipeline.

**Why C1's floor differs from the reverted §14.4 floor.** §14.4 floored ends at the closing cue's end, another
timestamp, and it moved accepted ruled endings. C1's floor is the decoded end of the word the plan already chose to
keep. Of the 43 ruled ends that could be matched to a replayed plan, none has its cut inside that word, and only 5
were held to the next line (3 keep, 1 outward, 1 inward). The sample is small, so the replay must still confirm it.

**Operator's decisions, 11-21:**

- **D1. Touching parts differ by medium.**
  - *Audio:* split where the gap is longer than 6 s (confirmed 11-21; 537 at 5.1 s and 235 at 5.6 s stay unsplit).
  - *Video:* never split touching parts, however long the gap. On video, viewers can see the recording is not broken,
    and a join is jarring.
- **D2. The join check runs in the pipeline on every output**, for every source. It is **recorded only**: a flag
  never holds a run. On the listening page the cut-in flag was right 6 times in 10, so as a hold it would stop
  about 4 good joins in 10.

**Fix plan, in this order. Each step starts with red tests from the heard joins:**

1. **J1 (C1): spoken ends are placed by sound, not by the next cue's start.**
   - `beforeNextLine` gets two limits: never before the kept word's decoded end, and never past the point where the
     next word's sound starts rising.
   - The end goes in the quiet between them, using `beforeNextWordSound`'s dip rule.
   - Where there is no quiet (continuous sound), raise the existing unresolved-edge question, never a silent cut.
   - This replaces the old item 1 (128's Amens).
   - Red tests: 3c21ce64, 249ce9a3, b801cb72, 128.
   - **Built 11-21 (`CueSafeExtractionPlan::placedBySound`, uncommitted when written).** Red tests are in
     `JoinEndPlacementTest` (the three captured runs: cuts 2279.00, 2170.76, 1763.66 before; 2279.96, between 2171.06 and 2171.6, 1763.40
     after) and `SpokenEndBesideSongTest` (128 and the no-quiet question). **It is narrower than written above, because
     the first, wider version moved ruled endings in 9 runs** (932, 973, 1132, 1135, 1159, 1210, 1270, 1288, 1348), and its
     level-rise ceiling fired on breaths and the congregation (973 at 3041.51, 1132 at 1649.02). What stands:
     - A cut is never more than 0.2 s inside the kept word's decoded end. The margin is measured: ruled-right cuts sit
       0.02, 0.12 and 0.15 s inside a decoded end (1135, 1154); the heard defects sit 0.3 s and 0.96 s inside. Past it, the
       cut is raised to the decoded end, and the tail stays short of any decoded next word that sound does not run on into.
     - A tail that carries the cut past the next cue's start into sound that is up goes back to that cue's start
       (b801cb72). 1340's ruled cut moves 3271.89 → 3271.76 by this rule, inside its ruling.
     - A decoded next-word start with sound running on into it from the kept word, and no 20 dB quiet between, is no
       pause (128's "Well," at 1509.94 inside the Amen). The cut moves on into the first quiet before the next word.
     - A cut J1 raised into continuous sound is the existing unresolved-edge question (`spoken_end_thought_unresolved`),
       with `end_by_sound` in the audit. A cut J1 did not move never asks.
     - The decode's word before the pause can be the next line's own first word (a second Amen, "Let's"), or a word said
       again (1273): both keep the old cue-start bound. A word decoded more than 0.5 s after the cue starts is replaced by
       the copy of the closing line's last word nearest its cue.
     - Fixtures: the recorded live cuts of `run-1023-2026-10-23`, `run-1277-2026-10-23` and the three `run-1340-*` files
       were updated (1023 and 1277 held the heard defects themselves). Their rulings pass.
     - **Not done:** the join check over the 192 edited joins and the listening page of moved cuts, which need the staging
       media and scripts in `storage/scratch/join-check-20261121`. Until they run, the counts in the C1 row are unconfirmed
       for the new code.
2. **J2 (C2 + C3): a spoken start begins at the first word of a sentence, found from the words.**
   - Every start at a join is decoded, including one in a transcript gap: from the section start to the first cue's
     end, with a margin.
   - From those words, search backwards into the removed section's tail for the sentence start: the word after
     sentence-final punctuation or after a pause of about 0.5 s or more. Never go into singing or music (timeline),
     and never before the previous kept part's end.
   - A start may not jump forward into a cue whose opening the decode did not hear (928c74c8).
   - With no sentence start in reach, ask.
   - Red tests: cada0690, af851a4b, 4a35cf41, 69a30297, 928c74c8, 68c88f92.
   - **Built 11-21 (`CueSafeExtractionPlan::withSentenceStarts` and `sentenceStartFor`; `OutputEdgeWordTimings::leadInWindow`).**
     Red tests are `JoinStartPlacementTest`, on the six captured runs with their lead-in decodes
     (`tests/Fixtures/JoinStarts/lead-ins.json`, decoded 11-21 from the staging media with the pipeline's own edge-window
     request, host whisper.cpp large-v3-turbo). With the pass off, the six fail. What stands:
     - **The edge step decodes a lead-in for every spoken start** (the sermon's spans and each Bible reading and short
       talk): 15 s before the section's start to the end of the first cue that reaches or follows it, plus 1 s, at most
       30 s on. It is a `window_rule` window (`spoken-start-lead-in-v1`), so it never joins the heard words the timing
       guards count. It depends on the section start and the cues alone. It rides on the existing `prepare()` call
       (`extraWindows`), so no extra decode job is added. **A run banked before this change has no lead-in decode, and its
       starts are left as they were until `historic-import:prepare-output-edges` is run on it.**
     - **The rule runs after the after-song rule.** A start is kept where the word before it closes a sentence (`. ? ! …`)
       and no word straddles it. Otherwise it moves back to the nearest first word after such a stop, within the lead-in and
       never before the previous part's end or the cut the song before it makes (`songCutBefore`, shared with
       `afterSongSound`). With no stop in reach, the nearest word after a pause of 0.5 s or more, or after silence back to the
       floor. A pause alone never makes a start a sentence start ("was | right."). The cut goes in the middle of the pause,
       0.1 to 0.5 s before the word. Moving back over music (timeline music share ≥ 0.2) is refused.
     - **With nothing to move to, it asks** (`spoken_start_sentence_unresolved`, in `unresolvedEdges`, the answer
       identity and the unresolved-excerpt export), and the start stays.
     - **Results on the six (with J3's retiming, below):** cada0690 → 2356.60 (before "It's customary"); 4a35cf41 → 2526.13 (before
       "Maybe"); 69a30297 → 2286.73 ("I don't know whether", not "but if you go"); 928c74c8 → 1518.84 ("I think we would all
       agree", where the pause rule had carried it 20 s on); 68c88f92 → 2200.39 (J3: "Do you have your Bibles"); **af851a4b asks**
       (its sentence began over the end of the song before it, whose cut holds the start at 1995.71).
     - **Not done:** the join check over the 192 edited joins and the listening page of moved starts (staging media and
       scripts, as for J1). The 46 gap starts and 14 mid-sentence starts in the C2/C3 rows are counts for the old code.
3. **J3 (rest of C4): a start is no earlier than its first heard word.**
   - `smearedOpening` applies to every spoken start, not only after a song fade.
   - `afterSongSound` runs the song-end rule even when the decode window at the song's end is null. That is why
     68c88f92's outro survived.
   - The denoised, high-passed stretch from §14.5a only answers "is this gap free of speech?", read together with
     "no words". It never places the cut. A failed decode or denoise must never read as "no speech" (4170f098).
   - **Built 11-22 (`CueSafeExtractionPlan::withoutSmear`, `onFirstHeardWord`; same pass as J2, tests in `JoinStartPlacementTest`).**
     - **Smear is taken out of the lead-in words before J2 reads them.** A word decoded over more than 1.0 s that opens a run
       of speech (the first word, one after a pause of 0.5 s, or one after another smeared word), or any word over 3.0 s, was
       said at the end of that stretch. It is put 0.33 s before the next word said at speaking pace, a run of them one step
       each (`smearedOpening`'s rule, now applied to every spoken start). A slow word inside a run ("recently," at 1.1 s) is
       not smeared: reading every word over 1.0 s as smeared made a false pause there. A word's length is its letters', since
       a stop's token stretches the word before it over the silence after.
     - **A start kept at a sentence start moves on to its first heard word** (`spoken_start_first_word`) when that word is
       more than 0.5 s on, and either its timing was smeared (the start goes 0.33 s before it) or the sound levels are under
       the speech threshold for the whole stretch (0.5 s before it). Non-speech that is not quiet is left in, since it might be
       a word the decode dropped. A pause of 3 s or more before the first word now counts as a sentence start for judging.
     - **68c88f92 is fixed:** the decode's 17 s "do" is retimed to 2200.72 and the start goes to 2200.39, so the outro does not
       survive into the sermon. J2's question for it is no longer needed.
     - **The after-song rule with no decode window is unchanged.** `afterSongSound` still runs the song-end rule with a null
       window; 68c88f92's outro is now trimmed by the first-word rule instead. If the intent was that the rule must not run
       there, say so and it is a separate change.
     - **Not built:** the denoised, high-passed stretch from §14.5a. It would need `deep-filter` run in the pipeline, which is
       J5's work. Until then the only "free of speech" evidence is the sound levels, and a failed or missing level reads as
       "not quiet", never as "no speech" (4170f098's guard holds by construction).
4. **J4 (C5, audio only, per D1): split parts that meet when the gap is longer than 6 s.**
   - The gap must hold no decoded words, and the denoised check must agree it holds no speech.
   - Both edges are placed by word timings. 1050 (placing both edges dropped the sermon's first sentence) is the
     regression to guard.
   - Video keeps the 1050 rule.
   - **Not started, 11-22 (blocked, not skipped).** Three things are missing, and none is a code question:
     1. **No fixture.** 241 is the only audio join over 6 s with a red test to write, and it exists only in the canary clone's
        database. `scripts/ruled-endings/capture.php` resolves the planner inside a rolled-back transaction on the database it
        is pointed at. Two replays have leaked or deleted data that way (10-29, 11-07), so it is not run against the canary
        clone without the operator's say-so, and a capture holds no gap decode for it either.
     2. **Words and levels cannot find 241's dead stretch.** Whisper smeared one phrase across its whole gap, and the noise
        is 10 dB under speech with rumble below 50 Hz (§14.5a). The "no speech" check J4 needs is the denoised, high-passed
        stretch, which only exists in `storage/scratch/join-check-20261121/denoise_gained.sh`. Putting it in the pipeline is
        J5's first half, so J5's measure comes before J4's split, not after.
     3. **J4b changes `ExtractSermon`'s plan shape** (two span lists, a second audio-only extraction, five checks that assume
        equal files). It should start from J4 working on audio-only runs.
     Suggested order: J5's measures (denoise in the pipeline, recorded only) → capture 241 with the measure banked → J4 → J4b.
   - **Unblocked 11-22.** J5's first half is built (`JoinSpeechEvidence`, `JoinDenoisedLevels`, `JoinSpeechMeasure`; commit
     `633ae33bf`): at the end of the edge step each join's ±35 s stretches are decoded and denoised, banked under
     `join-check-words-*` and `join-check-levels-*` (never `edge-words-`, which the song-end rules read), and the measures are
     recorded in `join_check` on the run. A failed decode or denoise is `evidence: missing`, never dead air. The canary
     clone was merged with master (`a54fe05aa`) and run 21036 (241) prepared: the join at 3012.92 s measures 28.14 s of
     dead air (14.80 before, 13.34 after) where the words alone see 0, because whisper smeared one phrase over the gap.
   - **241's fixture is the banked evidence, not a planner capture.** `capture.php` replays the planner inside a rolled-back
     transaction and is built for ruled edges, so it was not run on the clone. J4 reads the plan's join plus the banked
     stretch, and `tests/Fixtures/JoinChecks/run-241-2026-11-22.json` holds that (read-only export;
     `JoinSpeechMeasureRun241Test`). J4's red test starts from it.
   - **Cut-in fix built 11-22 (`JoinSpeechMeasure`; tests `JoinSpeechMeasureTest`).** A voiced run carrying on past a cut no longer
     counts as a cut word by itself: a decoded word must also hold the cut. Ends: the word began more than 0.05 s before it and runs
     0.02 s past. Starts: more than 0.08 s before. Measured on the 10 heard cut-in flags (`storage/scratch/join-check-20261121`, the
     banked windows): the four heard fine (967, 1049, 1300 end; 041 start) are cleared, and the end defects (2279, 1277, 1239) and
     the start defect 1293 stay. **Recall on starts is 1 of 3**: 1106 cut at a word's onset and 1016 began mid-sentence (C3, not a cut word).
     Across the 192 edited joins (offline, from the banked windows) the flags fall from 13 to 7 (ends) and from 11 to 4 (starts). Ten heard joins is a small sample and the
     margins (0.05 and 0.08 s) sit inside decode error; the flag is recorded only (D2). It never blocked J4: a touching join has no cut-in.
   - **Measure run over the banked windows 11-22 (read-only; `storage/scratch/join-check-20261121/measure-parity.php`, via tinker: no database
     or disk writes).** The shipped PHP `JoinSpeechMeasure` over all 331 video joins (192 edited, 139 touching) agrees with `analyse.py` on every
     dead-air figure and `word_over_end`, and narrows the cut-in flags as above (7 ends, 4 starts on the edited joins). Dead air over 6 s:
     40 touching joins (J4b's 40 of 139) and 48 edited ones. This is not the pipeline's own decode and denoise over those runs: that
     would write banked files and touch the real database, so it waits for a run that needs it. A per-cause count (C1–C4) still comes
     from `dump.jsonl`'s rule traces, not from the measure.
   - **J4 built 11-22 (`JoinSplit`, `CueSafeExtractionPlan::splitsAt`; tests `JoinSplitTest`, `JoinSplitPlanTest`).** On an audio-only
     output (not a song plan), a touching join is no longer skipped when the run's banked `join_check` records it `complete`,
     `dead_both` over 6 s, and no `end_cuts_in`, `start_cuts_in` or `word_over_end`. Both edges then go through the ordinary
     word rules, like any other edge. Video keeps the 1050 rule. Missing evidence never splits.
   - **Shown 11-22 on the canary clone (run 21036, replay in a rolled-back transaction with read-only disks, autocommit off, faked HTTP;
     the row's `updated_at` unchanged).** The first replay was red: the reading's end moved 14.4 s *forward* to 3027.3 (the smeared
     "Tell me if I'm right" read as its tail), past the sermon's start, so the spans overlapped and merged back into one. Two
     changes (`CueSafeExtractionPlan::splitEdgeFrom`, `JoinSpeechEvidence::wordsAround`; tests `JoinSplitEdgesRun241Test`):
     - **A split join's edges are placed from the join check's banked ±35 s words**, not the edge window (which reaches 1 s
       either side of the cut and never saw the reading's last word at 2999.0), with the smear taken out. The end sits
       0.3 s after the last heard word; the start 0.5 s (0.33 s if smeared) before the first. Without banked words the
       ordinary rules place the edge, as before.
     - **The start is never earlier than 1 s before where the denoised stretch says speech resumes** (`dead_start`). The
       decode smeared the whole phrase back over 3008 to 3027, so even retimed its words sit 10 s early. This bounds the
       start only; the words still place it.
     - **Result for 241:** reading ends 2999.30, sermon starts 3025.26 (denoised speech at 3026.26): 26 s of the 28 s removed.
     - **Defect found re-cutting 241 on the canary, fixed 11-22 (`JoinSpeechEvidence::withSplitsRestored`; tests `JoinSpeechEvidenceRestoreTest`).** The join check
     recorded the join the plan left after J4's split, and J4 reads that same record to decide whether to split. After one extraction the
     record held the split join, so the next plan found no touching join to split and came out whole; successive re-cuts would alternate.
     The check now records the join the plan was offered, putting each split pair back to its cut from the plan's own audit entries.
     Earlier tests and the replay missed it because each planned once from a record written before any split.
   - **Heard 11-22 (listening page `https://claude.ai/artifact/Cy4d5kMpJFbjG6mC1U7pwr`, from the join check's banked window, level-matched, not the treated cut):**
       241's new start is fine (the sermon's first word is whole), and the 1 s before it holds no voice, only noise or silence. The 1 s
       margin on `dead_start` stands. One join, so it is not a measurement of the margin for quieter onsets.
     - **Still unresolved on 241:** `sermon_edge_unresolved` comes from the reading's opening start (2895.4, `spoken_start_sentence_unresolved`),
       which was unresolved before J4.
5. **J4b (decided 11-21): a video run's MP3 follows the audio rule.** The video keeps its touching parts whole, but
   its MP3 is split by J4, because there is no picture to show the recording is not broken. 40 of the 139 touching
   video joins (40 of 117 runs) have more than 6 s of non-speech; some of that is music beside a song.
   - **Spans:** the planner returns the video's span list and an MP3 span list. The MP3's list is the video's with
     J4's gaps taken out between parts that meet.
   - **Extraction:** where the two lists differ, `ExtractSermon` cuts the video without its MP3 and makes the MP3 in
     a second, audio-only `extractMedia` call, the path audio-only runs already use. Where they match, the one
     encode makes both files, as now.
   - **Guard:** this undoes a deliberate design. The MP3 has been split from the video's own treated sound since a
     second cut lost 12 historic sermons' closing words. So the MP3's spans may differ from the video's only by gaps
     removed between two parts that meet. Its outer edges, and every edited join, must be identical. A test pins
     this, and the extraction refuses a pair of lists that breaks it.
   - **Checks that assume equal files:**
     - `FlagSermonAudioLengthMismatch` compares each file with its own planned length.
     - `FlagSermonRecutShortening` measures the MP3 against the MP3.
     - The `trim` record stores both lists, and re-cut detection reads both.
     - The audio-only release bundle carries the MP3's list.
   - **Tests:**
     - A touching video join over 6 s gives one video span and two MP3 spans.
     - One under 6 s gives a single encode.
     - The guard refuses MP3 spans whose outer edge differs from the video's.
   - **Built 11-22 (first slice: the span-list pair and its guard; tests `AudioSpanPairTest`, `JoinSplitPlanTest`, `ExtractSermonTest`).**
     `CueSafeExtractionPlan::forSpans` returns `audio_segments` for a video run: the plan planned again as audio-only, kept only
     if `AudioSpanPair::guarded` accepts it (same part count; outer edges and every edge not at a touching join identical; a split
     edge stays inside its own part) and it differs from the video's list, else null and the one encode makes both. A missing
     decode in that second pass gives null, never an error. `ExtractSermon` takes the outer edits made to the video's list
     (recording end, leading quiet) onto the MP3's, guards again and **throws** on a pair that breaks the rule; where the lists
     differ it cuts the video with `withPublicAudio: false` and makes the MP3 in a second `withVideo: false` call. The length
     check compares the MP3 with the video's observed length less the removed gap; `trim.audio_segments` records the list.
   - **Gaps closed 11-22.** A dead-feed excision takes the same interior seams out of the MP3's list (`DeadFeedExcision::audioSegmentsAfter`);
     where an excision falls inside a gap the MP3 already removed, the part counts differ, the guard refuses, and the MP3 is cut with the
     video. `sermon_extraction_plan.audio_segments` records the list beside `trim.audio_segments`. Re-cut detection needs no change: it
     decides whether the stored *video* may be replaced, and J4b never changes the video's spans; the MP3's replacement stays under
     `FlagSermonRecutShortening`. ~~The release bundle exports `trim` whole, so `audio_segments` travels with it.~~ *Wrong when written: `trim` was local-only
     and dropped (§15.1 blocker 3). Since 11-24, `trim` and `sermon_extraction_plan` both export their span lists.*
   - **Shown 11-22 on the canary clone (run 21036 = 241, `requiresMainVideo` stubbed true; rolled-back transaction, autocommit off, read-only disks, faked HTTP; `updated_at` unchanged; script `storage/scratch/canary/j4b-241-as-video.php` in the clone).** The video list keeps the join whole (2894.54–3012.92, 3012.92–3675.43); `audio_segments` is 2894.54–2999.30 and 3025.26–3675.43, outer edges identical, guard accepted. The clone holds only audio-only archive runs, so this is a real run's banked evidence under a stubbed video decision, not a real video run: none has banked join evidence yet.
     No edge-step change was needed: `JoinSpeechEvidence::record` banks words and levels for every join of every run at the end of the edge
     step, video included, so the resolve that `ExtractSermon` makes afterwards already sees them. Until that step has run, the MP3 stays whole.
6. **J5 (D2): the join check in the pipeline.**
   - After the plan is final, each join's measures are recorded on the run: dead air either side, cut-in, music at
     the join, and whether the decode and denoise succeeded.
   - Fix the cut-in test first, so continuous sound across a word boundary is not read as a cut word.
   - Recorded only (D2): a flag never holds the run.

**Validation:**

- A join regression set from the 38 heard joins (the join page's 33 plus the canary's 5).
- After each step, the join check is re-run over the 192 edited joins, with flag counts compared per cause.
- `RuledEndingsRegressionTest` stays green.
- A listening page of every join whose cut moved.
- Only 10 edited-join edges are ruled, so the ruled set cannot prove these steps by itself.

### 14.5c Every sound belongs to a section (D25), 11-22 (plan; no code)

**Why.** 128's recompose asked whether the notices after the sermon should be left out. "Leave it out" is recorded as a `remove`,
which `ServiceStructureEnsembleRulingApplier::settle` applies by deleting the section (lines 622–627): the stretch becomes a gap, not
part of a neighbour. Nothing checks it afterwards. The structure prompt asks the model to "cover the whole recording" and leave gaps
only for silence (`OpenAiServiceStructureService.php:40`), but `ServiceStructureValidator::checkCoverage` fails a structure only below
70% speech coverage, and `sermon_uncovered_speech` looks only at gaps inside the sermon's own span.

**Measured 11-22** (`storage/scratch/section-coverage-20261122/`, read-only, 496 local runs with sections; `gaps.json` lists every
interior gap of ≥ 1 s, `speech_gaps.json` the speech ones with their words). 2,662 gaps in 409 runs. 804 (299 runs) have at least a
second of transcript words and timeline speech somewhere in the gap; 1,389 more have timeline speech and no words; 239 hold music
(median 3.4 s); 10 lack both inputs. Of the 804, 477 end at a song and are mostly, not all, its spoken introduction (thanks, Amens and
lyric fragments among them); 62 non-song gaps carry ≥ 15 s of words (930's reading, 18426's notices, 1301's Romans 11; 18432's call to
worship sits in the 477). 1361's 406 s is Whisper hallucinating over singing.

**First version rejected 11-22.** Codex review (`review-report.md`, same folder) found that the first C1–C7: gave every gap to the
item after it by adjacency, so C2 swallowed C3–C4; kept a song's old clip start as a second set of times, against E2; aimed a global
hard failure at validation when the hole is local to an answer; and used a measure too loose to decide ownership. Moving song starts
also changes section identity in `ServiceSectionSyncService` (type and both bounds), which detaches or quarantines extracted media
(444 of the 477 songs have an extracted video locally). **Operator 11-22:** published media can be wrong too; replace it with corrected
versions. So a moved section is re-cut and its media replaced, never protected by leaving a gap.

**Second review 11-22** (`review-report-2.md`) kept D25 and found two steps wrong as written: the replacement route loses a moved
song's published identity at sync, before any re-cut (now A0), and a before/after union check misses 128 itself, because its "leave it
out" answers delete no row and its uncovered stretch already existed (A1 rewritten). Mixed stretches are split or shared, not given to
one owner (A3, A4).

**Steps (in order).**

0. **A0 — a moved section keeps its published identity (prerequisite for A4/A5, and for any re-cut that moves a published song).**
   Today `ServiceSectionSyncService` pairs rows by type and both bounds to the millisecond, then by order; a moved song start detaches
   its published video into quarantine, nulls the video's section link and clears the section's extract, publication and song-match
   state (lines 193–249, 269–303, 883–911). Publication then finds the video to replace by that section link
   (`SongPublicationHandler` 218–279, 379–435; `PrepareSectionPublicationCandidates` 336–367), so it can create a second video or
   overwrite the path the quarantined row still names. Build: sync carries a unique same-performance binding (section ↔ published
   video) across moved bounds and reorderings; the corrected clip is staged and verified, then replaces the old one under the same
   video ID and address, keeping featured state, holds and custody. Tests: moved start, reorder, retry, failed review, unchanged render
   and a genuine song substitution (which must not inherit the old video). Historic release keeps its own authorisation (G4, G10, R11).
1. **A1 — the answer guard (D25d), two checks.** Applied to each atomic batch of answers, never answer by answer (dependent answers
   would fail in between), and to banked answers on replay.
   - **Coverage after the batch:** the union of sections over the run's **original** interior after the batch is applied; speech newly
     uncovered refuses the batch. Every answer kind is in scope (written and unwritten `accept`, `choose`, `correct`, `remove`), since a
     replacement can trim other claims.
   - **Uncovered speech inside the question:** speech already uncovered within the settled question's span is shown with the question
     and resolved or recorded by its output consequence (D16), so an answer cannot settle a stretch while leaving its gap unexamined.
   The answer page offers "part of the section before/after" or a type in place of "leave it out" where the span holds speech.
   Deferral, explained sermon absence and accepted degraded coverage keep their own paths. A chosen neighbour is banked by recording,
   order-of-service item and content span (a repeated hymn title alone is ambiguous). Banked answers that now fail are re-asked only
   where the contradiction is attributable, under their original ruling key and scope. Before the refusal goes live, test its speech
   test against source audio both ways: a smeared cue or sung lyric must not veto removing a false item, and a transcript omission must
   not let speech through (missing evidence never passes as silence; untranscribed speech is D23's mark-and-ask).
   **Fixture: 128.** Its saved composition already has notices at 3252.35–3351.07 and the booklet dispute inside them; both "leave it
   out" buttons bank an unwritten `accept` with an absent resolution and no target, deleting nothing. The hymn instructions at
   3351.07–3392.8 are uncovered before any answer (the next `other` starts at 3394.87). The first check must pass the booklet answer; the
   second must surface the hymn instructions.
2. **A2 — the audit, recorded only.** One interval service, shared with `SermonExtractionPlanResolver::uncoveredSpeech` for the
   arithmetic only (the sermon check keeps its cue-safe gaps, per-cue subtraction and missing-evidence behaviour). Words count as speech
   only where cue and classifier windows intersect; overlapping cues are not double-counted. Buckets: words + speech, speech without
   words (D23 unobservable), music only, missing evidence. Run over eligible runs only (X1, X4, X7 exclusions applied), and recorded on
   the run, never a hold or a validation failure.
3. **A3 — classify the stretches by their words.** Each A2 stretch with words is classed: introduction (of which item), closing words
   of the item before, handover, content, lyric or hallucination, unclear. A stretch may be **mixed** — words before a hymn can finish
   the sermon and introduce the hymn — and is then split at the evidenced transition or shared by both items (E4), keeping whole shared
   cues and word pauses (E3–E5). Thanks spoken after a song go forward (E24/F2), not back. A repeated lyric proves neither speech nor
   hallucination (S11). Method chosen after a source-checked sample of mixed stretches, intact introductions and omissions, with false
   assignments measured on separate recordings (text rules first; a model call only if the rules miss and the cost is agreed). Unclear
   stretches stay recorded as uncovered; disputed delivery and faded transitions are heard at normal speed (Q14).
4. **A4 — ownership rules (D25a–c) through D9.** Replay the banked draws with the rules applied, and show per run what changes: section
   bounds and identity, song, sermon and talk cuts, sermon composition (a song's start bounds the sermon's end and the
   reading-introduction search), bindings (no two sections share a song item; D18 for shared `other` items), holds and questions.
   An introduction joins its song section and clip (E9); musical introductions stay governed by D6. Content becomes a typed or `other`
   section, asked only where its type could change an output (D16). Recompute both outputs either side of a moved edge: a song's new
   start moves the sermon's spoken end and can exclude a concluding prayer; reading-introduction recognition reads the previous section's
   type and end (K18/K20); an inserted `other` can break a short join or hide omitted preaching from `sermon_uncovered_speech`. Settle
   bindings (no two sections share a song item) and hold placement before projection, and feed changed ownership back into the
   composer's filler-relevance comparison. The operator approves the changes; counterexamples become fixtures.
5. **A5 — re-cut and replace.** Requires A0. Runs whose cuts change go through the re-cut route (E11); unchanged outputs are reused
   (G8). A listening page of every song clip whose start moved, and of the substantial content stretches that gained a section.
6. **A6 — a local check.** Detection and the answer path record any interior speech gap A2 finds, after answers are applied as well as
   before. It fails hard only for a consequential new loss (A1); otherwise it stays observational, since D25 permits evidenced
   uncovered sound. Acceptance is measured, not a zero count: omissions, contamination and operator minutes on an independent sample of
   changed and unchanged cases, then on R16's production backend (D24, Q15). The 70% floor stays as the gross-failure guard.

**Out of D25.** Music-only gaps (mostly short song-edge trims) are left to D6, E7 and E14; A2 counts them so a pattern would show.

**A0 built 11-22 (`ServiceSectionSyncService::pairMovedSongs`, `movedSongPayload`; tests in `ServiceSectionSyncServiceTest`).** A song
whose bounds moved keeps its row, its bound `SongVideo` (same ID, address, featured state) and its published state when it is the only
stored song of the same order-of-service item that overlaps the incoming one, and no other incoming song of that item overlaps the
stored one. Pairing runs before position pairing, so an inserted section no longer takes the song's row. The published file paths stay
(a published row must name its media); the span is part of the media signature, so the kept clip reads as stale and the next cut
replaces it. `metadata.moved_from` records the old bounds. A different item over the same span, or an ambiguous overlap, takes the old
route and releases the clip. The old "a moved bound supersedes" case was removed from `a_section_whose_span_or_type_changed_is_superseded`
by decision D25; the type-change case stays. **Not yet shown:** that the re-cut and publish replace the clip under the same video ID
end to end (A5's check), and a failed-review or retry path; those need the re-cut route.

**A1 built 11-22 (`InteriorSpeechCoverage`, `AnswerServiceStructureEnsembleQuestion::refuseNewlyUncoveredSpeech`, `ShowChurchService::uncoveredSpeechByQuestion`;
tests `InteriorSpeechCoverageTest` and four in `DetectServiceStructureTest`).** *Check 1:* `executeAll` compares the section union before and
after the batch, over the *before* structure's interior, and refuses (nothing banked) when sections that covered speech no longer do. Speech = a
cue with timeline speech under it, or timeline speech no cue covers; stretches under 1 s are ignored. A missing timeline refuses only when coverage
was actually lost, never reading as silence. 128's fixture: the booklet no-row `accept` passes; deleting the notices is refused. *Check 2:* the
answer page shows "Speech no section covers" with the words on any question whose span holds uncovered speech, pointing to "Correct it myself".
The page's "Remove claim" button is unchanged (the server guard refuses where it would lose speech). **Not yet done:** (a) banked-answer replay
is not guarded (answers recorded before A1 apply unchanged); (b) no "part of the section before/after" shortcut, only the correction form;
(c) the 1 s floor and "any timeline speech" test are unmeasured against source audio both ways, so the refusal is provisional. 128's two
questions can now be answered on the page, with (c) still owed.

**A2 built 11-22 (`InteriorSpeechAudit`, `service:audit-interior-speech`; tests `InteriorSpeechAuditTest`, `AuditInteriorSpeechCommandTest`).** Shares
its interval arithmetic with A1 (`InteriorSpeechCoverage::mergeSpans`/`subtract`), not with the sermon check. Buckets per gap of ≥ 1 s:
`words_and_speech` (cue ∩ timeline speech, overlapping cues counted once), `speech_without_words`, `music_only`, `missing_evidence`,
`silence`, each needing ≥ 1 s of its sound. Eligible = sections, not superseded (X1, X4), no recorded exclusion; X7 by `--except=942
--except=974 --except=1363`. `--execute` records `interior_speech_audit` on the run; nothing holds or fails. **Dry run, local, 11-22
(451 runs):** 716 words+speech, 1,405 speech without words, 140 music only, 4 missing evidence, 216 silence. Not comparable with the
first measure (804 / 1,389 / 239 / 10): that counted any overlap in 496 runs, this needs a second of each sound in eligible runs.
**Nothing recorded yet.** Delete the command at A6 (docblock).

**11-27: A3–A6 are not built** (operator agreed; register D25, E9, K22). Uncovered speech was sorted by the output it
touches (202 local runs whose sections match their text; words only): 31 stretches just before the sermon cut, 79 just
after it (those read were song announcements, which K16 already judges), 6 inside it, 65 beside a talk (18 of the 19 long
ones announce a song), 104 before another song, 47 elsewhere. Only the sermon cut's opening is worked (K22). §15.3
item 1's "D25 A3–A6" is withdrawn with this. The sections below are the record.

**A3 sample, ruled 11-23** (`storage/scratch/a3-sample-20261123/`: `gaps.json` = the 716, `pick.json`, `build.py`, `answers/rulings/`;
page "Gap Words Listening"). 12 words+speech gaps heard against their text. **9 next item** (1180, 1197, 1239, 1254, 1285, 1299, 1332,
1343, 18429), **2 content** (1270 a call-to-worship reading before a song; 1323 the opening of the prayer after it), **1 defer** (1328: the
song's musical outro, then a spoken quote of the hymn that starts the prayer). **None before, none both, none sung, none nothing.**
Findings:
- **Repeated text is no evidence either way (S11 confirmed).** I read 1180, 1197 and 1323 as sung lyrics or a loop; all three were
  speech (an introduction to the reading, an introduction to the song, the start of a prayer). The words repeat; the audio is speech.
  The classifier must rest on timeline speech plus neighbour context, never on repetition.
- **"Amen. Well, let's sing…" and "Amen. Thank you, Laura…" went whole to the next item** (1332, 1299, 1285); no split was asked for.
  The Amen was not ruled as the closing prayer's, so a split rule has no ruled case yet.
- **A gap can start mid-sentence** (18429, 1254): the previous section ends inside the introduction; the operator wants the whole
  introduction with the next item (18429: it begins at 21:50, before the gap). A4 moves the edge to the sentence start, not just
  the gap to the next item.
- **An introduction to a reading belongs with the reading's cut** (1197, 18429, operator: "I'd ideally like this included in the
  sermon cut").
- Next-item-by-default matches 9 of 12 and 1 of the 3 exceptions (1323) too; the remaining content case (1270) is `other`→song with
  56 s of a reading. One case does not make a content rule; the non-song gaps of ≥ 15 s (62 on 11-22) need their own sample.

**Review of the sample, 11-23 (supersedes the first finding above).** 1197 and 1323 are not "repeated words that proved nothing":
"And the Lord is born in human form" ×22 and "Oh, for grace to trust him" ×18 then "No, for grace…" ×10, each about once a second,
are decoding loops. The operator heard speech under them, so **the real words are missing**: 1197's introduction to the reading (wanted
in the sermon cut) has no text. 1180's "I cast my mind to Calvary" ×2 is a real quote of the song's first line. So the rule is not
"repetition is no evidence"; it is that a **loop is a known-bad transcript that must be recovered before A3 reads it**, and a short
repeat is not a loop.
Second: "introduction" mixes two things the operator separates. **Ownership** (D25: which section's span holds the stretch) can
default to the next item. **Cut content** cannot: a handover ("I've asked John to bring our readings… Thank you, John", 1285; "let's
stand") belongs to the next span but adds nothing to a sermon cut, while a substantive introduction ("we're making our way through
Luke… today 18:35–43", 18429) belongs in the sermon cut when that reading is preached on. A3 splits *introduction* into **handover**
and **substantive**; the sermon cut starts at the substantive sentence's start (18429: 21:50).

**Loop count, 11-23** (`storage/scratch/loop-count-20261123/`, read-only: `scan.php` → `loops.json`; `screen_all.php` →
`screen_blocks.json`). 487 runs hold a full-service transcript, all `local_whisper`. 3+ consecutive near-identical cues (≥ 8
characters): 646 spans in 230 runs, 429 of them inside songs (sung repeats and lyric loops). Outside songs at ≤ 2 s per cue: **58
spans with 5+ repeats in 45 runs (1,293 s), 10 inside sermons**; 73 with 3–4 repeats in 55 runs (mostly rhetoric, e.g. "In all
things." ×3). "Thank you." at Whisper's 30 s window cadence: 88 spans in 78 runs, mostly over music.
**The machinery exists and is not applied.** `ServiceTranscriptRepetitionScreen` (in the pipeline since P8-Q14) flags 44 of the 58
clear loops, including 1197 and 1323, and 167 runs have their blocks recorded on the row. But `ServiceTranscriptRepetitionRecovery`
runs only from `service:recover-transcript-repetition`: 58 runs hold a `repetition-recovered` transcript; 1197 and 1323 hold
`speech-recovered` ones with their loops intact (later recovery kinds do not re-run repetition recovery); 13 recovered runs still
loop (19 blocks). Structure detection, A2's audit and A3 do not read the suspect blocks, so they treat looped text as words.
The screen's 14 misses are mostly "Thank you." ×5–15 at 1–2 s and short phrases below its 4-repeat/12-word boundary.

**L1–L4 — loops are recovered before A3 (inserted ahead of A3; A0–A2 unchanged).**
- **L1** Repetition recovery becomes a pipeline step after every transcript write (first decode and each later recovery kind), not a
  one-shot command; a block whose retry still loops is banked unobservable (D23), as the recovery already does. Weekly and historic
  alike.
- **L2** Every consumer of transcript words (structure detection, A1/A2 speech coverage, A3) reads a recorded suspect block as
  speech without words, never as text.
- **L3** Close the screen's measured misses: fast "Thank you." chains over speech, and the short-phrase floor, tested against the 14.
- **L4** Prove on 1197 and 1323 first (fixtures, then a listening check that the recovered text matches the audio, as H10b found the
  retry wrong in 58/352 windows), then run over the 167 runs with recorded blocks. Local Whisper only; then rebuild the A3 sample.

**L1 and L2 built 11-23.** *L1:* `TranscriptRepetitionRepair` runs in `DetectServiceStructure` after `UntranscribedSpeechRecovery`, on
every fresh draw and reconcile, never on a recompose (its banked draws keep their text). It decodes from the run's recorded audio
(not the source video, which cleanup removes), writes the `normalized-repetition-recovered` kind the command already used, rescreens,
and records each attempt under `transcript_repetition_repair`. Fixed on the way: a retry that heard nothing removed the loop and banked
the span, but `changedAnything()` ignored it, so the loop was never written away (`emptied`). *L2:* `ChurchServiceTranscript::
withSuspectBlocksUnobservable` turns recorded blocks into `repetition_suspect` unobservable windows (shown to the model as TRANSCRIPT
UNOBSERVABLE) in the ensemble snapshot, the single-draw transcript and A2's audit. A1's coverage is unchanged: it reads timeline
speech, which a loop does not remove. Tests: `TranscriptRepetitionRepairTest`, three in `DetectServiceStructureTest`, one each in
`AuditInteriorSpeechCommandTest` and `ChurchServiceTranscriptDataTest`. **Not yet:** L3, and L4's run over 1197 and 1323.

**L4 dry decode, 11-23** (`storage/scratch/loop-repair-20261123/dry.php` → `dry-both.json`; nothing written to the runs). The repair's
own decode over each block, from the recorded audio. **1197 1387–1425** now reads "Well, let's turn in our Bibles to Matthew chapter 2…
not only this morning, but this evening, and tomorrow morning, God willing": the substantive introduction the operator wants in the
sermon cut. **1323 3521–3630** reads "…Oh, for grace to trust Him more. Amen. For God so loved the world… shall not perish but have
eternal life. For God did not send his Son… Lord, we want to thank you for our time together", matching the operator's note (verses
leading into the prayer). Their other blocks are sung text, now as sung rather than looped. 9 blocks, 9 recovered, none still looping.
**Two recovery defects found and fixed on the way** (`ServiceTranscriptRepetitionRecoveryTest`, fixture
`run-1323-overlapping-loop-blocks.json`): (1) original cues were cleared by *overlap* but retry cues kept by *midpoint*, so a cue
crossing a block edge was lost from both sides; both now use the midpoint. (2) 1323's two blocks overlap, and the opening of John 3:16
has its midpoint in the first block, whose 140 s retry (opening in singing) heard nothing after the Amen; only the second retry heard
it. Within overlapping blocks every retry now offers its words, kept where no cue already holds that time. Merging the blocks into
one decode was tried first and lost more: the 170 s window heard nothing for those 30 s. **Next:** listen to the two repaired stretches
against the audio, then L3, then run the repair over the 167 runs.

**L4 listening, 11-23** (page "Loop Repair Listening", https://claude.ai/artifact/AeCxHdAp1on21VtkvudRuw; text shown = `run-<id>.json`
`repaired`; rulings in `answers/rulings/`). **3 of 4 right, 1 partly.** 1323 7:04–9:04 right. 1323 58:42–1:00:30 right, but the
"Amen." the retry puts after the hymn (3580.6) is a hallucination. 1197 23:07–23:45 right in words, **wrong in time**: the speech starts
at 23:23, but the retry's first cue runs 1387.4–1407.2, one 20 s segment for 11 words, opening at the loop's start. 1197 14:12–14:17
**partly**: the loop was the visible part of a wider fault. The stored transcript says the same 25 s passage twice (833–851 and
857–865), the first copy with zero-length cues ("842 842"), and puts "Can you? / Lying in the manger. / You can see some of the animals"
where the operator hears none of them; after "minds" the audio says "…at the Christmas time: food and presents and family gatherings".
The repair replaced only the 5 s the screen flagged, so its text now duplicates the line after it.
Measured (`damage.php`, crude): 148 of the 525 recorded blocks have a zero-length cue of 3+ words within 30 s; repeated lines nearby are
common too but confounded by sung choruses. **Not installed** on either run.
- **L1a** The retry's cues take their times from its word timings (as `UntranscribedSpeechRecovery` already builds cues), not from
  Whisper's segment bounds, which start where the window or a pause starts. A4 moves the sermon start to the introduction's first
  word, so a 16 s early start would put 16 s of hymn into the sermon.
- **L1b** Widen what a loop repair replaces to the damaged region round it: neighbouring zero-length cues and a passage the transcript
  says twice. Source-checked sample first (choruses repeat for real).
- The hallucinated "Amen" after a hymn is noted, not fixed: one case.

**L1a built 11-23.** Probe on 1197 first: whisper.cpp's *plain* word starts were no better ("Well" 1387.5, "our" 1401.1, spread over
the hymn's last seconds); the DTW server's aligned ends put the same words at 1402.7–1403.5. So the repair decodes with
`transcribeEdgeWindow($clip, aligned: true)` (OpenAI returns its own word ends as aligned) and builds cues with `WordTimedCues`: the edge
words' timing rule (`AgreedEdgeWords::AFTER_PAUSE`, 0.8 s, now public) with punctuation kept, and the word-to-cue builder moved out of
`UntranscribedSpeechRecovery`. `TranscriptRepetitionRepair::preview()` decodes as `repair()` would and writes nothing, so listening
pages show the pipeline's own output. **Preview, local** (`preview.php` → `preview-<id>.json`): 1197's introduction now starts at
1401.9 (heard 1403); 1323 unchanged in words, its stray "Amen." now at 3584.0; 1197 14:12 still wrong (L1b). Neither run installed:
the next draw on each repairs it through `DetectServiceStructure` (L1), so there is no hand install.

**L1b sample, listened 11-23** (`storage/scratch/loop-damage-20261123/`; page "Loop Damage Listening"). The population, not a sample:
every stretch within 30 s of a recorded block, outside song sections, whose stored text has a zero-length cue of 3+ words or a line of
20+ characters said again within 60 s with its twin outside any block. 50 raw candidates → 24 groups in 23 runs after dropping loop
continuations and twins inside a block. Each stretch played twice: stored text (suspects ⚑, loop collapsed) and the stretch decoded
again as the repair decodes (`decode.php`; the group's own span, not the repair's ±30 s). 23 answered, 1378 not.

| Signal | Decoded better | Stored | Both | Can't tell |
|---|---|---|---|---|
| said twice only (12) | 11 | – | – | 1 (983) |
| zero-length only (7) | 4 | 1 (1315) | 1 (1344) | 1 (1020 12:03) |
| both signals (4) | 4 | – | – | – |

- Both "can't tell" notes say the decode's *words* are right and its span too short: 1020 12:03 decoded only the middle; on 983 (Psalm
  29 read aloud) it ends mid-sentence at the window edge and the damage runs beyond the group ("some of the incorrect words in the
  previous transcription are from this point"). Both are the sample decode's narrow window; the repair's retry is ±30 s.
- **Said twice is damage every time it was judged (15 of 15).** No genuine repeat was found, though the page warned of them.
- **Zero length alone is not**: 1315's is a real sung repeat ("Lost in wonder, love and praise" at a hymn's end, outside its song
  section) that the decode left out; 1344's ("before too long.") is the right words with no length.
- **Invented "Amen" over quiet singing, 3 more** (1150, 1280, 1288; operator: "they cover very quiet singing"). With 1323 that is 4:
  no longer one case. The decode wrote none of them.
- The decode is not perfect either: 1365 lost the first two sung lines; 1344's block decoded to "CHOIR / SINGS / The / End" (caption
  tags and stray words, not a loop, so the screen would keep them).

**Rule for L1b (from this).** The retry already decodes ±30 s and keeps only the block's span. Widen the replaced span outward from
the block over adjacent suspect cues inside the padding: a line said twice (twin within 60 s, outside the block) always; a zero-length
cue only where it touches the block or another replaced cue. Replace there only where the retry heard words; where it heard none,
keep the stored text (1315's case). *(Revisited the same day: see "Wider than the loops" below.)* Distance backs the split: every zero-length cue judged damage is within 1 s of its block (978,
991, 1005, 1020 ×2, 1025, 1280), the two that were not are 16 and 20 s away (1344, 1315); damaged twice-said lines run up to 29 s
out (1073, 1197, 1231). Caption tags in upper case ("CHOIR", "SINGS") are not words in a retry.

**Wider than the loops, measured 11-23** (operator: "were there wider problems in transcription?"; `storage/scratch/loop-wider-20261123/`).
The same two signs over all 453 transcripts, outside songs and blocks: within 30 s of a block 13.8 zero-length and 30.6 twice-said
lines per hour (2.3 h); further out in the same runs 1.5 and 8.5 per hour (118.8 h); runs with no block 0.7 and 7.0 (153.5 h). Twice-
said lines *separated* by other lines read as genuine (sermon refrains, Psalm 24, "next picture"). Lines said twice *back to back*:
299 stretches in 193 runs, 30 s+ from any block. Listened: 20, one per run, seeded draw (page "Repeated Lines Listening"; asked how many
times the line is said, the decode shown as a guide).

| Heard | Count | Fresh decode (repair's path, ±30 s) |
|---|---|---|
| Really said as often as stored | 9 | right on 8; wrote 1042's repeat once |
| Said once (written twice) | 8 | right on all 8 |
| Not said at all (1220) | 1 | right (no such line) |
| Said once, then sung as a song's first line (1180) | 1 | right |
| Page fault: no ⚑ shown (1020; zero-length cues fell outside the flag test) | 1 | – |

So about half of the back-to-back repeats away from loops are invented (≈150 lines in ≈100 runs at this rate), and the fresh decode is
right on 18 of 19, its one miss dropping a real repeat (the harmless direction). Loops, the damage beside them and these doubles are
one fault seen at three sizes, and the same decode fixes all three. Proposed: a back-to-back repeated line becomes a suspect stretch
the repair decodes again (as loops are), and L1b keeps the retry's words over suspect lines beside a loop, both through
`TranscriptRepetitionRepair`.

**Why the full-run decode doubles lines (checked 11-23, `byage.php`).** The cause was already found and fixed on 09-17
(`7bed913ac`, `LocalWhisperDecoding`: whisper-server carried its own earlier text forward and locked into it). The doubled
transcripts are the ones never decoded since. Every listened run with an invented double has no full-run decode on record (base
transcript from early September); five of the nine with a real repeat were decoded again on 09-25 or 10-11 (Tier A). Over the corpus,
outside songs and 30 s+ from loops:

| Full-run decode | Runs | Hours | Back-to-back doubles | Zero-length lines | Runs with a loop | Blocks |
|---|---|---|---|---|---|---|
| After the 09-17 fix | 201 | 129.8 | 0.52/h | 0.12/h | 22% | 63 |
| None on record (before it) | 252 | 142.7 | 1.73/h | 1.89/h | 50% | 373 |

0.52/h is about the rate of real repeats (half the sample), so a decode made since the fix barely invents them; the old 252 runs carry
about three times the doubles, sixteen times the zero-length lines and six times the loops.

**09-24's "don't re-transcribe every run" reopened (operator, 11-23).** It rested on the fresh decode being wrong in 58 of 352
listened windows. Re-counted with that day's button mapping (`h10b-corpus-20260922/listening/verdicts-20260924-operator-mapping.json`),
the same windows had the *stored* text wrong in 291: new right 240, new wrong 58, both wrong 51, can't tell 3; where both texts looked
clean, new right 83 to 31. The 45 runs then kept on stored text (13 stored better, 5 mixed, 14 neither, plus 13 since re-decoded)
mostly rest on one window each (23 of 45); 25 of the 58 new-wrong windows were the new decode repeating, which L1 now repairs. Cost:
the 252 runs hold 198 h of audio and the Tier A batch decoded at 0.07× real time, so about 14 h of local Whisper. **Decision:
re-transcribe all 252, before stage C, so A3, L1b and the canary measure the transcripts the round will use.** The doubles repair is
dropped (a decode since the fix doubles at the real-repeat rate); L1–L2 stay (22% of re-decoded runs have a loop); L1b is re-measured
after.

**R-steps, re-transcribe the pre-fix runs (planned 11-23; not started).**
- **RT1 Grounds.** `historic-import:rerun-retranscribe` admits a run only on a transcript-loss hold, a `new_better` route or a
  truncated transcript. Add a fourth: the run's installed transcript has no full-run decode recorded since 09-17 13:28 UTC
  (`7bed913ac`), i.e. no `raw` service artifact at or after it. **Built 11-23**, tests first.
- **RT2 Immutable path.** 117 of the 252 (list from `loop-wider-20261123/basefile.php`) already hold an untracked file at
  `….normalized.json`, and `TranscribeFullService`'s `putJson('normalized')` replaces a file in place without complaint (the "Conflicting
  immutable artifact" error belongs to `putJsonOnce`, used only by the failed-transcript repair), so the old text would have been destroyed
  silently. The re-transcription writes a path of its own and leaves the old file where it is (it is also the undo). **Built 11-23:**
  `ServiceArtifactStorage::unusedKind()`; test written first and shown failing.
- **RT3 Carry the 09-24 window rulings.** Before any text changes: each window ruled new-wrong or both-wrong on the 32 runs still on
  stored text becomes a hold the new transcript inherits, since content holds re-check on a transcript change and the new decode
  there is the text already heard to be wrong. (Windows on the 13 runs since re-decoded are checked for the same.)
  **Done 11-23, narrower than planned.** Re-counted from the verdicts file: 109 ruled windows (58 new-wrong + 51 both-wrong), of which 79
  are on 34 runs still on stored text, 24 on 19 runs already re-decoded and 6 on 4 superseded runs (the plan's 32 and 13 were loose). A hold
  needs a sermon, short-talk or song section the window mostly lies in; of the 79, 32 lie in no section (23 of them on runs 962 and 1019,
  outside anything cut) and 36 in prayers, readings and notices, which the release gate does not refuse on. Rule used: the 30 s window
  overlaps the section by at least 15 s. **Ten sections held** (`source_audio`, evidence = verdicts file hash): 2291, 3397, 4382, 4583,
  4608 (stored) and 1453, 1462, 4322, 173367, 176320 (re-decoded). Left unheld for overlap under 15 s: 923, 1189, 2014, 2623, 3287,
  3396, 3714 (stored); 671, 4225 (re-decoded). Work in `storage/scratch/rt3-20261123/` (`map.php`, `map.json`).
- **RT4 Dispatch.** Runbook discipline: snapshot, pinned commit, preflight (queues, worker code, mounts: the command verifies each
  run's staged source on the drive, so the CBC drive is mounted), `--max` batches. ~14 h; no tests or Dusk while it runs.
- **RT5 Re-detect the same runs** (`rerun-redetect`), so sections are not read from old text over a new transcript. Measured from
  `laravel.log` (19 runs, 11-02 → 11-16): a detection is a median 4 calls, 71k input tokens (23k cached) and 19k output tokens;
  252 runs ≈ 18M input and 4.8M output tokens on flex. The round re-detects them again, so this is the extra cost of going early.
  **Deferred to the round (operator, 11-24).** Nothing before the round reads these runs' sections on main: the stage C canary
  detects on its own clone, RT6 reads transcripts only, and section times are audio seconds, so old sections still sit over the new
  text. A pre-round sample that compares sections with words (A3's non-song gaps) re-detects only its own runs first. RT4 finished
  11-24: 251 of 252 re-transcribed, 0 failed (1143 had failed before and is outside it).
- **RT6 Measure again:** the near-loop and doubles scans (`loop-wider-20261123/scan.php`, `byage.php`) on the new transcripts; L1b
  only if near-loop damage remains. Then re-prepare the stage C clone from the re-transcribed state.
  **Measured 11-24** (`storage/scratch/rt6-20261124/`: `byage.php`, `scan.php`, copies of the 11-23 scans with the RT4 re-decodes as
  their own group). Outside songs and 30 s+ from loops; song spans are still the old detections (RT5 deferred):

  | Full-run decode | Runs | Hours | Back-to-back doubles | Zero-length lines | Runs with a loop | Blocks |
  |---|---|---|---|---|---|---|
  | After the 09-17 fix, before RT4 | 201 | 129.8 | 0.52/h | 0.12/h | 22% | 63 |
  | RT4 re-decode (the old 252, was 1.73/h, 1.89/h, 50%, 373) | 251 | 139.6 | 0.64/h | 0.07/h | 13% | 44 |

  The re-decodes now match the runs decoded since the fix: doubles at about the real-repeat rate, zero-length lines down 27×, loop
  blocks down 8×. **Near-loop damage (L1b's population: within 30 s of a block, outside songs):** 0.2 h of speech on RT4 runs with no
  zero-length or said-twice cue; 0.5 h with 1 and 2 on the other runs. The 11-23 population was 50 raw candidates; about 3 remain.
  **L1b is not built.** The said-twice rate away from loops is the same everywhere (5.3–5.7/h), so it is the corpus's ordinary repetition, not damage.
  **The stage C clone is kept, not re-prepared (operator, 11-24).** The canary's 27 runs (ids 20952–21045) are its own, decoded on the
  clone on 11-19/20 by post-fix code; the 252 re-transcribed runs are older main rows the canary never reads. Re-preparing would only
  discard its completed cuts, rulings and open holds. When canary work resumes, move the clone to current master and apply new
  migrations to its database only. **The round re-detects all 251 unaided:** none still has banked ensemble draws that fit
  (`EnsembleReviewGate::inputIsCurrent` compares transcript path and hash; RT2 gave each a new path), so even an unnamed
  `rerun-redetect` takes them and none can be routed to recompose (`storage/scratch/rt6-20261124/fit.php`).
  **Disk cleared 11-24 (runbook §9).** The pre-RT4 dump (`/Volumes/Staging/_pre-rt4-20261123/crockenhill.sql.gz`, sha256 `8c98296b…cb5c`,
  completed 11-23 21:58:19) passed `gzip -t`, has no `USE` line and restored into a side database with `sql_log_bin=0`: 62 of 64 tables
  equal live, the two others by RT4's own writes (`job_batches` +251, `sermon_processing_steps` +279). It has no binlog coordinate, so the
  purge stopped at the file holding 21:58 (`PURGE BINARY LOGS TO 'binlog.000162'`, which spans 11-17 16:36 → 11-23 22:37 and is kept).
  Free space 7.6 → 20 GiB. Future pre-pass dumps should add `--source-data=2` so the purge point is exact.

### 14.5 Next

1. **Joins: J1, J2, J3, J4, J4b and J5 in §14.5b are built** (`1246ca860`–`f12a5e664`, 11-21 to 11-22; reviewed in §15). They replaced
   the old items 1 (level-based spoken end for 128's Amens) and 2 (word-timed placement where parts meet, now audio only per D1).
   **Still open:** §14.5b's validation (the join check re-run over the 192 edited joins under the new code, and a listening page
   of every moved cut), which needs a planner replay on the staging media and so waits for the operator's say-so; and review
   findings 4 and 5 (§15.2), which concern J4 and J4b and are not yet checked against the code. The release rehearsal (item 4)
   waits on §15.1's blockers, starting with blocker 3.
2. *(Folded into item 1.)*
3. **Re-cuts 11-22 (canary clone at `250f58091`, current master):** **142 (`5c0da1ed`) re-cut cleanly**: parts 1515.73–1602.24 and 2705.81–3472.61,
   853.3 s, opens with 0.52 s of quiet (no leading-quiet trim needed), join recorded as an edited join with 4.57 s of dead air.
   **241 (`47ccabd8`) is held** at `sermon_edge_unresolved`: the reading's opening start (2894.54, section 366729) has no answer, so
   extraction refuses. The plan splits as intended (reading ends 2999.30, sermon starts 3025.26). It needs an edge answer, which is the
   operator's ear. **128 (`ca291e6c`) is refused by `EnsembleReviewGate::projectionRefusal`**: its banked ensemble answers were never projected
   into its sections (`sections_synced` false, stamp mismatch, sections 365965 and 365973 still flagged `ensemble_disagrees`); the gate only
   guards re-extraction, so its 11-20 completion never hit it. The command the refusal names (`historic-import:rerun-recompose`) works on
   corpus snapshots, which a canary run is not in, so 128 waits for a decision on how to re-project it. **Tried 11-22:** re-applying its four recorded answers
   through `AnswerServiceStructureEnsembleQuestion` is a no-op by design (sections are only re-projected while a run has no extracted
   media). The corpus recompose does fit a canary run: `historic-import:rerun-snapshot 21029`, then `historic-import:rerun-recompose <snapshot> 21029 --execute`
   (banked draws, no model call, media deferred) put the stamps in agreement and cleared `sections_synced`, but recomposing under today's rules
   raised two disputes and three majority decisions (disputes 3252.3–3326.5 "Invitation to take booklets", present in two of
   four draws, and 3351.1–3392.8; majority decisions at 348.3–424.0, 461.8–515.0 and 3326.5–3392.8). **Corrected 11-22:** this was first
   recorded as "five new structure questions on the notices"; the operator page asks **two** (54:12–55:27 and 55:51–56:33), the first two
   majority decisions concern short talks inside the 183.69–515.03 talk, and majorities do not block the gate (`EnsembleReviewGate` 130–139).
   The booklet dispute lies inside the existing notices section (3252.35–3351.07); the hymn instructions at 3351.07–3392.8 are already
   uncovered. None concerns the sermon's own cut. **These wait for D25(d) (§14.5c A1, whose fixture they are); do not answer them with
   "leave it out".** Then put them on a third listening page with song clips (241's carol, the carols in 142/143 and 322/323) and the other accepted cuts (38, 63, 154, 163, 216, 246, 321, 535).
4. Release rehearsal: export, import into a production-shaped destination, signed release and rollback, with the 233/235 mapping (`processing_key`/`section_key` from the run's bundle; template `storage/scratch/audio-only-20261118/a3/mapping-233-235.template.json`).
5. *(The join requirements listed here on 11-21 are now causes C1–C5 and steps J1–J5 in §14.5b.)*
6. Still open from earlier: the `s235-edge` listening question; making the speech-check window choice repeatable; the weekly audio-only upload fixture case; §13.3 acceptance items and the capacity measurement; `max_cost_minor_units` (200) is not enforced anywhere (*dropped 11-25*, §15.3 item 3).

## 15. Second implementation review, 2026-11-23

**Reviewer:** Codex (`gpt-6.2-astra`, medium effort), read-only, across the 61 commits `710a4bd27..48a815c06` (B01–B22, the
§13 fixes, the stage C canary fixes, J1–J5/J4b, D25 A0–A2, L1/L2). No tests, processing, database writes or canary-clone access.
Brief and reports: `storage/scratch/codex-review-20261123/` (`brief.md`, `report.md`, `full-report.md`).

**Recommendation:** hold the 773-recording dispatch until the blockers are fixed and the three conditions in §15.3 are met.

**Verification status.** Blockers 1–3 were checked against the code on 11-23. By 11-25 every major finding had been checked
against the code and all hold. Fixed: 4, 5, 6, 7, 9, 10, 11, 13, 14, 15, 16 and 17.
Fixed in part: 8 (its cue-reader part is held for a ruled-endings re-capture) and 12 (the threshold of two windows is
provisional; the window hashes and held-out listening are not done). Each fix started with a failing test.

### 15.1 Blockers

1. **A silent staging recording can withdraw playable production media.** When an import replaces a bound sermon
   (`HistoricMediaGraphPersister.php:300–322`), it writes the incoming `audio_file_path` (null for a silent source) and quarantine
   over a target that may hold verified playable audio. `ProductionSermonBinding.php:137,470` permits such a target.
   `SilentSermonExportImportTest.php:73` deletes the destination rows before importing, so the test never meets this case.
   *Checked 11-23:* the audio path is overwritten unconditionally; how `recording_availability` is carried through
   `boundReplacementAttributes` was not traced. **Do:** enforce R2 at the destination, where the playable alternative exists. Test a
   shifted-ID incumbent with real audio: its page, enclosure and GUID across import, release and rollback.

   **Fixed 11-24 (`ProductionSermonBinding::guardPlayableIncumbent`).**
   - **The rule:** a publication with no audio may not bind to a production row whose census shows audio that is
     `hashed` and has bytes, unless those bytes are one of the run's own sources (`historic_import.sources[].sha256`).
     In that case the silence verdict is about production's own file. Audio already missing in production is no
     recording to protect.
   - **Where it runs:** in `validate()`, for the main target and every section target. So it refuses at binding, and
     again at prepare and import, before any production row is written.
   - **`recording_availability`** is not in `KEPT_FIELDS`, so the staging value is applied: `no_recording` arrives with
     the withdrawn audio and `available` with new audio.
   - **Tests** (`ProductionSermonBindingTest`):
     - Target 9241 has real audio and is refused. Its row, slug, bytes and history are untouched.
     - A target whose audio is the run's own judged source is replaced and marked `no_recording`, with the old path kept
       in the replacement history.
     - A target whose audio is missing binds.
   - **Release and rollback are not exercised.** The refused case never reaches them, and the accepted case is the
     ordinary replacement path the existing release tests cover.
2. **A correctly signed release can absorb an unrelated published sermon.** `HistoricSermonReleaseAuthorisation::sermonRedirects`
   (384–423) checks only that each source is outside the batch, each target is inside it, and no source repeats. An empty list
   passes, and so does a published source from another occasion. Applying the redirect quarantines that source
   (`HistoricSermonRedirects.php:54,92`), and nothing there consults the identity bindings. *Checked 11-23.* **Do:** compare the
   batch's exact destination pairs against the approved identity bindings mapped through the production census, including the
   reversed 323/322 pair and the separate 233/235 talk. Test omitted, swapped and unrelated sources.

   **Fixed 11-24.** The destination had nothing to compare against: the approved pairs lived only in staging's
   `sermon_binding`, which was local-only and held local ids. Now:
   1. **The bundle carries the count.** `sermon_binding` exports as `{absorbed_parts, linked_sections, rule}`, with no ids.
   2. **The production mapping names the absorbed rows.** Each run lists `absorbed_targets: [<production ids>]` beside
      `section_targets`. `ProductionSermonBinding::validateAbsorbedTargets` checks them at binding and again at import:
      - exactly `absorbed_parts` rows;
      - each one in the census and of the same date and service;
      - none held, mapped twice, or the survivor itself;
      - the survivor must be a replacement target;
      - the hash-bound `previous_row` is kept, as for section targets.
   3. **The import records them.** Each survivor's replacement history entry gets `absorbed_sermon_ids`.
   4. **Release refuses anything else.** `HistoricSermonRedirects::assertProved` refuses unless the signed redirects are
      exactly the pairs on the latest history entry of each sermon the batch releases. A version 1 authorisation signs no
      redirects, so it now refuses a batch whose survivors proved an absorption, rather than leaving both parts public.
   - **Tests:**
     - `ProductionSermonBindingTest`: the absorbed row is bound and recorded. The mapping is refused when the row is
       omitted, when there is one too many, when it names another occasion, the survivor itself or a row absent from the
       census, or when the run absorbed nothing. Absorbed targets are covered by the binding hash.
     - `HistoricSermonReleaseBatchTest`: refuses an omitted pair, no pairs at all, pairs swapped between two survivors
       (the 323/322 shape), an unrelated published sermon, and a same-occasion partner talk (the 233 shape). The proved
       pairs release in either order.
   - **Operator action:** every ordered-join run (the 16 `SETTLED_JOINS`, 142/143 and the rest) needs `absorbed_targets`
     in its production mapping. The 233/235 template needs none: 233 is a section target, not absorbed.
3. **Ordinary processing produces metadata that cannot be exported.** These keys appear in none of `PORTABLE_KEYS`,
   `LOCAL_ONLY_KEYS` or `RUNTIME_KEYS`, so `HistoricProcessingMetadataSerializer::serialize` throws "Unclassified processing
   metadata" on any run that carries them:
   - `leading_quiet` and `leading_quiet_spans` (`TrimSermonLeadingQuiet.php:44,71–72`)
   - `join_check` (`JoinSpeechEvidence::METADATA_KEY`)
   - `interior_speech_audit` (`AuditInteriorSpeechCommand.php:64`)
   - `transcript_repetition_repair` (`TranscriptRepetitionRepair::METADATA_KEY`)

   Separately, `trim` and `sermon_extraction_plan` are in `LOCAL_ONLY_KEYS`, so they are dropped. That contradicts §14.5b's claim
   that the bundle carries J4b's MP3 spans. *Checked 11-23.* **Do:** classify the new keys, carry each output's final spans and
   duration in a portable form, and round-trip the actual canary metadata in a test.

   **Fixed 11-24 (`HistoricProcessingMetadataSerializer`).** Of the 11-24 canary clone's runs, 2 carried `join_check`, 17
   `leading_quiet` and 1 `leading_quiet_spans`. No run in either the clone or the local database carried the other two keys.
   - **Portable:**
     - `join_check`, `leading_quiet` and `leading_quiet_spans`: evidence for the cut, all numeric; J4 reads `join_check` when
       it plans.
     - `trim`: kept to its spans (`segments`, `audio_segments`), durations (`observed_duration`, `audio_duration`, …) and
       plan mode.
     - `sermon_extraction_plan`: kept to its spans, mode, strategy, reason and `media_processing` signature.

     These spans matter at the destination: `recordedSermonExtractionSpans`, `sermonDurationForRecord` and
     `storedSermonVideoSpans` read them. Without them, an imported concat cut falls back to its outer window, which is the
     P8-Q13b inflation.
   - **Left behind:** the plan's `sermon_boundary` and `selected_section_ids` (local section rows) and `cue_edge_widening`
     (the edge audit). A span carrying any field besides its two times fails the export.
   - **Local-only:** `interior_speech_audit` (the operator's D25 audit, read by nothing in the pipeline) and
     `transcript_repetition_repair` (attempt history, like `transcript_span_repair`; the repaired transcript travels).
   - **Tests:**
     - `HistoricProcessingMetadataSerializerTest` uses run 142's real metadata
       (`tests/Fixtures/HistoricExport/canary-run-142-metadata.json`). It checks that the export is idempotent at the
       destination, and covers J4b's MP3 spans and the span guard.
     - `HistoricProcessingResultBundleRoundTripTest::a_cut_and_its_join_evidence_round_trip_from_real_canary_metadata`
       exports and imports into a database with shifted primary keys. The logical hash matches, and the imported run reads
       back the same spans (1515.73–1602.24, 2705.81–3472.61) and duration. The test was red on the old serializer.
   - **A run that carries `trim` now has a different logical hash.** A bundle or readiness audit recorded before this commit
     will not match a rebuild, so it is exported again.

### 15.2 Major findings (unverified)

4. **J4 can treat audible, untranscribed speech as removable dead air.** `JoinSpeechMeasure.php:124–161` discards every voiced run
   that no decoded word overlaps, so a decode that returns no words can produce a long `dead_both` over audible speech. At a
   touching join, all three cut-in flags are false by construction. `JoinSplit.php:24–45` reads a time-matched summary without
   checking that its evidence is current, so a failed refresh can leave an old summary in use (`JoinSpeechEvidence.php:116,135`,
   `PrepareOutputEdgeEvidence.php:165–170`). **Do:** require current banked evidence when the summary is used, expire failed
   summaries, and keep unexplained audible spans (D23). The six-second ruling stands. The 331-join parity shows the arithmetic
   matches; it does not show deletion is safe on the 40 touching joins above 6 s.

   **Checked 11-24: confirmed, not yet fixed.**
   - **Untranscribed speech counts as dead air.** A decode that succeeds with no words banks `[]`, not null, so
     `measureJoin` records `evidence: complete`. `measure` then drops every speech run as unvoiced, and `dead_both` reads as
     the full reach on both sides. `JoinSplit::splits` checks only `dead_both`.
   - **A stale summary can be used.** If `recordJoinCheck` throws, it returns `['error' => …]` and leaves the previous
     `join_check` in place, and `JoinSplit::recordedAt` matches that by cut time alone. Nothing compares its `rule` or
     `recorded_at` with the current evidence.
   - **Proposed fix:**
     - Split only where `dead_speech` is over 6 s as well. That is the stretch with no denoised speech run at all, whatever
       the words say, so it is D23's "keep unexplained audible spans". Run 241 still splits (its `dead_speech` is 28.14).
     - Have the J4 reader refuse a summary whose `rule` is not the current one, or that was recorded before the run's
       latest banked join evidence.

   **Fixed 11-25.**
   - `JoinSplit::splits` now needs `dead_speech` over 6 s as well as `dead_both`.
     - On the banked windows (`results-25-0.3-dng.json`, offline), 7 of the 41 touching joins with `dead_both` over 6 s
       now stay whole. In each, the words run right through the cut (`dead_words` 0, a smeared decode) but an
       unworded voice sits within 2–6 s of it. Examples: 1305 and 1295. Staying whole is the safe direction.
   - Each complete join now records an `evidence_identity`: a digest of the banked word and level artifacts it was
     measured from.
     - J4 reads joins only through `JoinSpeechEvidence::recordedJoinAt`. That refuses a check made under another
       `rule`, and a join whose digest is not the one the run would bank now (another media-processing version,
       decoder or denoiser, or a refresh that died after banking).
     - Checks recorded before 11-25 carry no digest, so they split nothing until the edge step records them again.
   - Two cases now expire the old check (`joins: []`, with the `error` if there was one):
     - a refresh that throws;
     - a plan that no longer has a join.
   - Tests: `JoinSplitTest`, `JoinSpeechEvidenceTest`, `JoinSplitPlanTest`.
5. **A late quiet trim can break a real video cut, and the feed reports the wrong duration for a split MP3.** `ExtractSermon.php`
   (136–141, 217–241, 285–287, 593–598) trims every video span's opening before it validates the separate MP3 list. Moving a later
   span's start can open a gap at a touching video seam, and only the MP3's two outer edges are updated, so `AudioSpanPair`
   (50–58) can throw. The two renders choose treatment independently, and only the MP3 report drives the loudness checks. RSS
   uses the row's duration, which prefers the video's (`MediaProcessingLog.php:1167`, `PodcastFeedService.php:153`). The 241 replay
   stubbed video capability and encoded neither file. **Do:** keep touching video seams touching, validate and keep each file's
   final spans and treatment, use the MP3's measured duration for its enclosure, and rehearse two real encodes.

   **Checked 11-24: all three parts confirmed, not yet fixed.**
   - **The trim breaks a touching video seam.** `TrimSermonLeadingQuiet::forSpans` trims every span's opening, including
     one that starts where the span before it ends. On a video run that opens a gap of up to `max_lead_seconds` (3 s) where
     D1 keeps touching parts whole.
   - **The MP3 list then refuses.** `audioSegmentsFor` (`ExtractSermon.php:584–601`) copies only the video's two outer
     edges onto the MP3 list. A moved interior start leaves the MP3 span opening before the video's, `AudioSpanPair::guarded`
     throws, and the extraction fails loudly, not silently.
   - **The feed's duration is wrong for a split MP3.** `PodcastFeedService::enrichSermonForFeed` sets `itunes:duration`
     from `sermons.duration`, which `sermonDurationForRecord` fills with the video's observed length
     (`trim.observed_duration`). A split MP3 is overstated by the removed gap.
   - **No real run has met it yet:** the canary clone holds only audio-only runs, so no video run has had an MP3 split.
   - **Proposed fix:**
     - Trim only spans with no touching seam before them on video.
     - Apply the same trims to the MP3 list, keeping its interior split edges.
     - Record the MP3's own measured duration (`trim.audio_duration`) as the duration the feed reports, while the video
       keeps its own.

   **Seam and MP3 list fixed 11-25; the feed's duration fixed later the same day (below).**
   - **Seams:** `TrimSermonLeadingQuiet::forSpans` takes `keepTouchingStarts`, which `ExtractSermon` sets whenever the
     output has a picture.
     - A span that meets the one before it keeps its start. It is recorded as `kept_touching_seam`, with the quiet
       still measured.
     - Audio-only runs still trim it.
   - **MP3 list:** `ExtractSermon::audioSegmentsFor` now takes the video's spans as planned, before R1 and the trim.
     - Every MP3 edge that was the video's edge follows that edge wherever it moved.
     - An edge J4 split stays where it was placed, so the guard now sees a valid pair.
   - Tests: `TrimSermonLeadingQuietTest` and `ExtractSermonTest::a_late_quiet_trim_keeps_a_video_seam_whole_and_the_mp3_follows_the_video`.
     The extraction test was red on the old code ("MP3 span 0 ends at 990.000 where the video ends at 1000.000").
   - **Still open: the feed's duration.** `sermons.duration` is the video's length and is the only duration a sermon
     has. The feed and the JSON-LD audio object both read it.
     - Giving the MP3 its own figure needs a stored value that every writer of a sermon's media sets. Those writers
       are creation, the livestream refresh and the historic import's publication fields.
     - That is a design choice, not a one-line fix.
     - Until then, a split MP3's `itunes:duration` is overstated by the gap removed, at most a few tens of seconds per
       join.
   - Two real encodes are still to be rehearsed (the review's ask).

   **Feed duration fixed 11-25 (operator: "we should really have an accurate duration field for audio").**
   - **New column.** `sermons.audio_duration` is the MP3's own measured length, from `trim.audio_duration` through
     `MediaProcessingLog::sermonAudioDurationForRecord()`. `duration` stays the video's.
   - **Writers.** Sermon creation (`SermonCreationOptions::fromLivestream` and `SermonCreationService`) and the
     livestream refresh (`SubmitToProcessing`) set it. Only a measured value is written; nothing is cleared. The
     historic export carries it as a portable publication field (contract, persister, inventory). The promotion
     bundle takes audio uploads only, which have no separate MP3 figure, so it does not need the field.
   - **Readers.** `Sermon::audioDurationSeconds()` falls back to `duration` for every older row. It drives the feed's
     `itunes:duration` and both `AudioObject` durations (the sermon page and list JSON-LD, through
     `audio_duration_iso8601`). The `VideoObject` and the sitemap keep `duration`.
   - **No backfill.** No real video run has had an MP3 split yet, so for every existing row the fallback is
     already correct.
   - **Tests:** `PodcastFeedServiceTest::the_itunes_duration_is_the_mp3s_own_length_where_one_was_measured`,
     `SermonViewPresenterTest::audio_duration_iso8601_is_the_mp3s_length_and_falls_back_to_the_sermons`,
     `SermonDurationForRecordTest::the_mp3s_duration_is_its_own_measurement_and_reaches_the_creation_options`,
     `SermonCreationServiceTest::a_created_sermon_records_the_mp3s_own_duration_beside_the_videos`, and the refresh
     case in `SubmitToProcessingTest`. Each was red before the change.
   - **A bundle exported before this change has a different logical hash** from a rebuild, as with blocker 3, so it
     is exported again.
6. **B22 can silently clear the existing low-speech-margin hold (K13).** The settings used after the treatment is chosen drop the
   pause rules, and those rules are what enable the pause measurement (`AudioTreatmentSettings.php:109`,
   `SectionAudioTreatment.php:73–88`). A null margin then drops out of the near-noise results, and
   `FlagSermonAudioSpeechNearNoise.php:37–49` withdraws the flag (`ExtractedMedia.php:96`). **Do:** measure the original part
   whatever filter is chosen, keep the hold through a re-cut, and test it on a part that is already held.

   **Checked 11-25: confirmed, not yet fixed.** Every chosen part (model, today's or untreated) is measured through
   `forChosenPart()`, which passes no pause rules, so `SectionAudioTreatment::measure()` never reads a pause level and
   `pause_relative` is null. `ExtractedMedia::speechNearNoise()` skips a null, so the flag is never raised on a chosen part and
   is withdrawn from a section that had it. The chooser reads a pause level only on its fallback branch and does not return it.
   A model-chosen part is also measured on the denoised WAV, so a margin taken there would be the wrong one: measure the
   original part.

   **Fixed 11-25.** Each new test was red on the old code.
   - The chooser measures the original part's pause level (hum-notched, before any denoise) whatever treatment it
     chooses, and reports it as `pause_relative` in the choice. `VideoExtractionService` puts it on the chosen
     part when that part's own settings measured none (`PartLoudness::withPauseRelative`), so K13 reads a margin
     on every chosen part. A model-chosen part is still measured on the denoised sound for loudness; only the
     margin comes from the original.
   - Cost: one extra pause pass per speech part (it was already made on the fallback branch).
   - Test: `SpeechTreatmentInCutTest::a_chosen_part_reports_the_pause_margin_of_its_original_sound`. A part that
     is already held, carried through a re-cut end to end, is not tested as one scenario; the withdrawal rule
     itself is covered by the flag's own tests.
7. **The transcript repair depends on which entry point and provider ran it.** `RecoverTranscriptRepetitionCommand.php:208,253`
   still installs segment-timed text under the same artifact kind as the aligned-word path, and once the loop is gone the next draw
   skips the stretch. That can fix 1197's 16 s timing error in place. On the weekly path, the OpenAI adapter supplies standalone
   words, and `WordTimedCues.php:80–82` concatenates tokens verbatim; the local fixture supplies leading spaces
   (`OpenAiServiceTranscriptionServiceTest.php:257`). **Do:** route the command through the shared aligned repair, and test both
   token formats before running it on the 167.

   **Checked 11-25: both parts confirmed, not yet fixed.** The command's own `decode()` still calls `transcribeService()` (segment
   timing) and installs under `TranscriptRepetitionRepair::ARTIFACT_KIND`, the kind the aligned repair writes. On OpenAI,
   `transcribeEdgeWindow()` returns bare words (`'Amen'`, `'Let'`). `WordTimedCues::cues()` joins them with no separator, so the
   shared repair that runs before every draw would write "AmenLet" on the weekly backend. The command is the narrower risk; the
   pipeline repair on OpenAI is the live one.

   **Fixed 11-25. Each new test was red on the old code.**
   - **Provider format.** `WordTimedCues::cues` recognises whisper-1's word list (two or more lettered tokens, none
     opening with a space; whisper.cpp opens every word with one) and joins its words with a space.
     - The adapter's banked words are unchanged. Prefixing the space in the adapter was tried first and reverted:
       it changed banked evidence and broke 65 ruled-endings fixtures.
     - A single word split into tokens (" B" + "ibles") stays whole.
   - **Entry point.** `TranscriptRepetitionRepair::decode` is public and the command calls it, so the command and
     the pipeline decode by aligned words and install the same kind of text under `ARTIFACT_KIND`. The command's
     own segment-timed decode is gone.
   - Tests: `WordTimedCuesTest`, `OpenAiServiceTranscriptionServiceTest`, `RecoverTranscriptRepetitionCommandTest`
     (`it_installs_word_timed_text_and_never_a_segment_timed_decode`).
   - Still to do before running the command on the 167: the review's ask to rehearse it on real runs.
8. **A retry can lose words at an overlapping loop, and a failed retry can leave the loop as text.** A later empty retry clears the
   cues earlier retries kept (by midpoint), marks its whole block unobservable, and then stops earlier words filling the overlap
   (`ServiceTranscriptRepetitionRecovery.php:86,102,125,202`, `TranscriptRepetitionRepair.php:74–81`). On an older transcript with no
   screening stamp, a failed decode leaves the newly found suspects unrecorded, and downstream code reads the null stamp as an empty
   list (`ServiceStructureEnsembleInput.php:52`). `OutputEdgeWordTimings.php:36–47` reads raw cues. **Do:** merge successful
   evidence before marking intervals uncovered, persist the remaining suspects even when the decode fails, and give the cue readers
   that place cuts the same repaired view. The 0.3 s tail and midpoint rule need listening on differing segmentations; the 1323
   fixture alone cannot prove words are kept.

   **Checked 11-25: all three parts confirmed, not yet fixed.**
   - **Lost words.** Take overlapping blocks A then B, where A's retry succeeds and B's hears nothing. B's pass clears every cue
     whose midpoint is in its span, A's kept cues included (line 86), then banks B as `repetition_retry_empty`. In
     `unclaimedWordsInOverlaps()` A's words then overlap that window and are skipped (line 203).
   - **Unrecorded suspects.** When every decode fails, `changedAnything()` is false (it counts recovered, still-looping and
     emptied, not unavailable). `TranscriptRepetitionRepair::repair()` then installs nothing and stamps no suspects.
     `ServiceStructureEnsembleInput` reads the missing stamp as `?? []`, so the loop reads as words. Reach is limited to
     transcripts installed without a screening stamp.
   - **Cue readers.** `OutputEdgeWordTimings::cues()` reads the installed cues with no `withSuspectBlocksUnobservable()`.

   **(a) and (b) fixed 11-25; (c) held.**
   - **(a) Lost words.** `ServiceTranscriptRepetitionRecovery::recover` keeps what the retries heard apart from the
     transcript's own cues. A retry that hears nothing now clears only the loop text, never an earlier retry's
     words, and marks unobservable only the part of its block that no retry heard words in.
     - A later block that heard something still owns the shared span, as before.
     - Test: `a_later_empty_retry_leaves_the_words_an_overlapping_retry_kept`, the mirror of the 1323 case.
     - The review's ask for listening on differing segmentations still stands; this proves the arithmetic only.
   - **(b) Unrecorded suspects.** When no decode changed anything and the run has no screening stamp, `repair()`
     records the screen's suspect blocks against the existing transcript. Test:
     `a_failed_decode_still_records_the_suspects_on_a_transcript_with_no_stamp`.
   - **(c) Cue readers: NOT fixed, deliberately.** Giving `OutputEdgeWordTimings::cues` the repaired view
     (`withSuspectBlocksUnobservable`) was built and tested, then removed: it changed the cuts of 65 ruled-endings
     fixtures, so it would move cuts the operator has already ruled on. It needs the ruled-endings set
     re-captured and the changed cuts listened to first. The other cue readers already use the repaired view.
     *Operator, 11-25:* hold it until §15.3 item 1. That replay already re-captures with fresh evidence and listens to
     moved edges at normal speed, so 8(c) is rebuilt and heard there rather than in a re-capture of its own.
   - **(c) CLOSED unbuilt, operator, 11-28.** Each output with an edge within 30 s of a suspect block was planned twice,
     read-only: as now, and with the suspect stretches unheard (454 local video runs, 82 with blocks; no archive runs).
     - Songs: 23 same, 3 moved, 20 not comparable. Sermons: 5, 1, 4. Talks: 2, 1, 1.
     - Not comparable: 13 are refused both ways for missing local edge evidence; 12 are refused one way only, pending a
       new edge decode (11 only with the repaired view, 1 only without). Nothing was listened to.
     - Moves: run 1275's song 3444 ends at 439 s instead of 469 s, losing about 25 s the classifier hears as singing
       (speech starts about 465 s). Run 18423's second sermon part starts 9 s earlier (not heard). The other three are
       under 1 s, one of them a birthday song that makes no clip (S13).
     - Cause: a suspect block says the words are untrustworthy, but its cue timings still mark where speech is. Edge
       placement uses cues as positions, so it keeps reading the installed cues.
     - Replays: `storage/scratch/8c-check-20261127/`.
9. **D25's answer guard can approve losing continuous speech.** Two adjacent 0.7 s cues covering 1.4 s of speech each pass A1's
   floor, and are then subtracted from the gap, leaving nothing to inspect (`InteriorSpeechCoverage.php:107–126`). A2 appends every
   cue that overlaps by 0.5 s before intersecting with the classifier, so a mixed gap's text can include sung words
   (`InteriorSpeechAudit.php:64–92`). **Do:** apply the floor to the union of speech intervals, give A3 only text those intervals
   support, and test adjacent short cues, mixed gaps and banked-answer replay.

   **Checked 11-25: confirmed, not yet fixed.** `speechIn()` applies the 1.0 s floor to each cue's own intersection. It then
   subtracts every cue's span before looking for wordless speech, so two adjacent 0.7 s cues report nothing. In
   `InteriorSpeechAudit::gap()`, text is gathered from every cue overlapping by 0.5 s with no classifier check. A3 is not built,
   so the second half governs A3's input rather than a live answer.

   **Fixed 11-25. Each new test was red on the old code.**
   - **Floor on the union.** `InteriorSpeechCoverage` joins speech pieces that touch or lie within 0.5 s
     (`JOIN_SECONDS`) and applies the 1 s floor to the joined stretch, so two adjacent 0.7 s cues report 1.4 s of
     speech, with their text joined.
   - **Untranscribed speech** is now the classifier's own speech windows inside the untranscribed time
     (`AudioTimeline::speechSpans`), not the whole stretch because some window of it speaks. That is finer than
     before, so a lost region reports less untranscribed speech than it did.
   - **A2 text.** With a timeline, a cue's text joins a gap's text only where the classifier hears speech under the
     overlap; sung words no longer reach A3's input. Without a timeline the text is kept, as before.
   - Tests: `InteriorSpeechCoverageTest::adjacent_short_cues_count_as_the_continuous_speech_they_are`,
     `InteriorSpeechAuditTest::a_gaps_text_leaves_out_cues_whose_overlap_holds_no_speech`. Banked-answer replay is
     not re-tested here.
10. **A moved published song can lose its identity before its service item is resolved.** Incoming draws can have a null
    order-of-service item (`ServiceStructure.php:197`), and A0 requires the same non-null item before projection settles the match
    (`ServiceSectionSyncService.php:199–205,338–344,447–451`). A moved row can therefore fall through to detachment and quarantine.
    The regression fixture supplies the resolved ID (`ServiceSectionSyncServiceTest.php:1569`). **Do:** resolve the candidate before
    detaching. Prove the song ID, address, feature state and custody hold through a move, a failed replacement, a retry and a
    genuine substitution.

    **Checked 11-25: confirmed, not yet fixed.** `ServiceStructure` classifies with `church_service_item_id => $section->oosItemId`,
    which is null when no draw cited an item. `pairMovedSongs()` drops a null incoming item and requires the same item on both
    sides, so a moved published song with a null item falls to the `signatureChanged` branch: assets cleaned, handler notified,
    song videos detached. Projection binds the item only after sync.
    **Fixed 11-25. Each new test was red on the old code.**
    - Pairing no longer needs the incoming draw to cite an item. `pairMovedSongs` accepts a draw with a null item
      as the same song only where it names the stored row's own title (case and punctuation ignored); a different
      or missing title is a substitution and takes the ordinary route.
      - It still pairs only where the match is unique both ways: a draw over two stored songs pairs with neither.
      - A moved row keeps the item it was bound to; the draw's silence does not overwrite it.
    - Tests: `a_moved_song_whose_draw_names_no_item_keeps_its_clip_item_and_publication`,
      `an_itemless_draw_that_names_a_different_song_is_a_substitution_and_releases_the_clip`,
      `an_itemless_draw_over_two_stored_songs_is_not_paired`.
    - **Not covered:** "a failed replacement" and "a retry" from the review's list. The pairing rule is one decision
      per sync, so a retry meets the same rule; a failed replacement is the existing quarantine route.
11. **A replay can undo a redirect rollback, and the origin checks miss public caches.** Retrying a completed batch reapplies the
    signed redirects that rollback deleted (`HistoricSermonPublicationService.php:158–165`, `HistoricSermonRedirects.php:118–122`).
    Clients can keep the permanent 301 (`RedirectAbsorbedSermon.php:51`). RSS enclosures can go straight to storage or the CDN, and
    the served sitemap is a generated file (`PodcastFeedService.php:148–153`, `SitemapService.php:239`). The release test checks
    routes and the sitemap query only (`HistoricSermonReleaseBatchTest.php:260–278`). **Do:** record the rolled-back state durably,
    use a reversible redirect during the rollback window, and regenerate and fetch the real XML. Check the original enclosure bytes
    (P7), the survivor's GUID, and a client that saw the first redirect.

    **Fixed in code 11-25. The checks against real responses wait for the rehearsal.**
    - **The bug was confirmed first.** After a rollback, re-running the batch quarantined the restored sermon again.
      - `releaseRecords` applies the redirects before the command refuses to overwrite its own release report, so the
        refusal came too late.
      - The new test was red on the old code.
    - **The rollback is now kept.** Rollback marks the row `rolled_back_at` (new column) instead of deleting it.
      - A retry of the same batch leaves a rolled-back pair alone.
      - A second rollback restores nothing, so a later decision about the sermon is not overwritten.
      - A later batch may absorb the sermon afresh; its row is reused.
    - **The redirect is temporary.** It is now a 302 with `Cache-Control: no-store, private` while the release can be
      rolled back. A rolled-back row redirects nothing.
      - Switch it to 301 when the observation window closes and the release tooling is deleted (noted on
        `RedirectAbsorbedSermon`).
    - **The sitemap is regenerated.** It is a file refreshed daily at 04:00. Release (first run and retry) and
      rollback now regenerate it. The test fetches the served `/sitemap.xml` before, after and after rollback.
    - Tests: `HistoricSermonReleaseBatchTest`. These tests are new:
      - `a_retry_after_rollback_leaves_the_absorbed_sermon_restored`
      - `a_later_batch_may_absorb_a_sermon_an_earlier_rollback_restored`
      - `a_second_rollback_restores_nothing_further`
      - `the_served_sitemap_follows_the_release_and_its_rollback`

      The absorbed-part test now expects 302 and a kept row.
    - **For the rehearsal (§15.3 item 2):**
      - **Feed GUID.** It is `sermon-{id}`. A replacement keeps the production sermon's id, so the survivor's GUID
        should not change and the absorbed item simply leaves the feed. Confirm both in the served XML.
      - **CDN.** Fetch the old enclosure URL. It points at the storage or CDN object, which no middleware sees, so it
        keeps serving the original bytes (P7). Fetch the 302 through the CDN to confirm it is not cached.
      - **Migration.** The migration `add_rolled_back_at_to_sermon_redirects_table` must run on the destination
        before release.
12. **The 0.76 treatment decision can rest on one usable window.** For fixed bounds and cues the windows are placed
    deterministically, but they can yield a single eligible reference, and the score averages whatever remains. A transcript read
    failure can become an unchecked fallback (`SpeechTreatmentChooser.php:76–106,147–171`, `ContentWordsKept.php:61`,
    `ServiceTranscriptReader.php:59`). §12.3 itself found that one-window subsets admitted three inaudible versions, and `ef1fb550e`
    rests on three answers. Cost: up to 12 decodes of 11 s per fully sampled part, 18 when checking the fallback, before retries or
    J4b's second render. `DeepFilterDenoiser.php:131–140` loads the whole PCM output into PHP to count samples, which is about
    494 MiB for 90 min at 48 kHz mono. **Do:** record the eligible windows and their input hashes, tell unreadable evidence apart
    from a genuinely short part, compare repeated cuts with held-out listening, stream the sample count, and measure the longest
    qualifying part under the production memory limit.

    **Checked 11-25: confirmed, not yet fixed.**
    - **One window is enough.** The model runs whenever one window clears `min_window_content_words`, and
      `ContentWordsKept::mean()` averages whatever is left. `short_of_windows` is counted from windows, not references, and
      nothing reads it.
    - **An unreadable transcript passes unchecked.** `chooseSpeechTreatments()` uses `tryRead()->cues ?? []`. No cues means no
      windows, no references and no model; a part with a pause reading then gets today's treatment with `scores.today` null,
      chosen as `TODAY` unchecked, and nothing tells that apart from a genuinely short part.
    - **Memory.** `DeepFilterDenoiser::sampleCount()` takes the whole s16le stream through `getOutput()`: about 494 MiB as one
      PHP string for 90 minutes, on a 1,968 MiB production droplet.

    **Fixed 11-25, except where noted. Each new test was red on the old code.**
    - **(a) One window.** The model now runs only where at least `speech_treatment.selection.min_references`
      windows have enough content words to judge it by. The line is **2**, a provisional choice: the review shows
      one window is too few and nothing yet measures a better number. With fewer, the part keeps today's treatment,
      as a part with nothing to check always did. The report carries `references`, `short_of_references` and the
      threshold. Revisit it with held-out listening in the round. *Operator, 11-25:* 2 accepted as the
      provisional floor, until the window hashes and held-out listening measure it.
    - **(b) Unreadable transcript.** The report carries `transcript_readable`, so a part whose transcript could not
      be read is recorded as such. It still takes today's treatment unchecked; refusing the cut is a separate decision.
      *11-25:* kept as it is: recorded, not held. This was the recommendation put to the operator, who raised no
      objection; it was not ruled explicitly. Today's treatment is what every sermon had before the chooser, and a run
      without a readable transcript usually fails earlier, at structure detection.
    - **(c) Memory.** `DeepFilterDenoiser::sampleCount` streams the decoded PCM past a counter and holds none of it
      (test: a 300 s part, 28.8 MB, adds under 8 MB). Measuring the longest qualifying part under the production
      memory limit is still to do.
    - **Not done:** recording each window's input hash, and held-out listening of repeated cuts.
    - Tests: `SpeechTreatmentChooserTest`, `SpeechTreatmentInCutTest`, `DeepFilterDenoiserTest`.
13. **Two first-archive-cut protections cover more cases than their evidence supports.** The shortening waiver tests only the
    archive source label, so it also waives an unmeasurable incumbent and a later much shorter re-cut of an already-cut sermon
    (`FlagSermonRecutShortening.php:85–104,141–143,183,247–249`). The weekly case fails the other way: a Spaces incumbent's
    disk-relative path is handed to FFprobe as a local filename, so a measurable remote file can be held as unassessable
    (`ExtractedMediaDurationProbe.php:40–52`). **Do:** bind the waiver to the current approved whole-side bytes and target, stage
    remote bytes for measuring, and bind acceptance to the reviewed candidate's bytes as well, since an equal-length re-cut can hold
    different words.

    **Fixed 11-25 (`FlagSermonRecutShorteningTest`, with the dispatcher and serializer tests). Each new waiver and
    remote-disk test was red on the old code.**
    - **The waiver now binds to the whole side.** It applies only where all of these hold:
      - the incumbent is the binding's main sermon;
      - it was measured;
      - its sha256 is the one the intake hashed;
      - its stored `audio_file_path` is the one the dispatcher saw.

      The dispatcher now records that path in `incumbent_recording`; the export strips it as a local path. So an
      unmeasurable incumbent, a sermon an earlier round already cut, and a sermon whose file changed since dispatch
      are all held.
    - **The intake fallback is tied to the same file.** The intake's measurement stands in only while the sermon still
      plays the file it measured.
    - **Remote incumbents are staged.** The incumbent is read as a stream on every disk, hashed as it is copied to a
      local temp file, and FFprobe measures the copy. The test uses a disk whose `path()` is the bare key, as S3's is.
    - **Acceptance names the spans.** Both the assessment and the acceptance carry a digest of the re-cut's spans, as
      `new_spans_sha256`. A resumed run is re-encoded, so it is not bound to bytes; the same spans of the same source
      hold the same words.
    - **For older runs:**
      - canary runs dispatched before 11-25 carry no recorded path, so on a re-cut their archive rows are held, not
        waived;
      - acceptances given before 11-25 carry no spans digest, so a re-extraction of those runs is held again.

      Both are re-dispatched in the round.
14. **The canary's service-identity fix is historic-only** (`815d28cf9`). The archive dispatcher creates the occasion before the
    draw (`HistoricAudioServiceDispatcher.php:295,325–340`); normal detection only looks it up (`DetectServiceStructure.php:857–880`).
    With no weekly service row beforehand, projection can introduce its ID after the ensemble snapshot, and `EnsembleReviewGate.php:236`
    then refuses the operator's answer as stale. That breaks the no-historic-only rule. **Do:** move identity resolution to the
    common whole-service path, and test a weekly audio upload that has no prior service or order of service.

    **Checked 11-25: confirmed, not yet fixed.** `HistoricAudioServiceDispatcher::ensureChurchService()` uses `firstOrCreate`
    before the run. `DetectServiceStructure::resolveChurchService()` only queries and leaves `church_service_id` null when no row
    exists. `EnsembleReviewGate::snapshotIsCurrent()` compares the snapshot's `church_service_id` with the run's, so a row that
    projection creates afterwards makes the snapshot stale. A weekly upload with no row beforehand (no order-of-service email)
    meets this.

    **Fixed 11-25. The new test was red on the old code.**
    - `DetectServiceStructure::resolveChurchService` now finds or creates the occasion's church service (source
      `livestream`, `needs_review` false) before detection snapshots its evidence, for every run, as the archive
      dispatcher did. Projection then finds the row instead of introducing it, so the snapshot's `church_service_id`
      stays the run's.
    - The dispatcher's own `ensureChurchService` stays: it also removes a row it made when a run is refused.
    - Test: `DetectServiceStructureTest::detection_gives_a_run_with_no_church_service_row_its_identity_before_it_snapshots_the_evidence`.
    - Not run: a weekly upload through the real email-less path. The test drives the job with the mock structure.
15. **B15/B16 still lose operator decisions at boundaries.** A bound import keeps a production partial flag (an OR) but replaces
    its `manual` provenance with staging metadata, so a later complete assessment can clear it (`HistoricMediaGraphPersister.php:253,413`).
    Exact silence is the only production caller of the no-recording action. A confirmed missing or unusable recording has no such
    intake, and the lookup takes the occasion's first sermon (`SermonCreationService.php:137–154`, `AnalyzeSegments.php:183–209`,
    `RecordSermonWithoutRecording.php:55–64`). **Do:** keep manual ownership on import, and provide one evidence-backed operator path
    that names the surviving sermon and checks for playable media.

    **Fixed 11-25. Each new test was red on the old code.**
    - **Manual ownership survives import.** `ProductionSermonBinding::boundRecording` decides the bound flag, for both
      the persister and the replay's expected hash.
      - Production's flag is still a union with the run's.
      - Where production's `partial_recording_source` is `manual`, the operator's decision stands either way, and
        their three ownership keys stay on the merged `recording_metadata` beside the run's own assessment.
      - Replay stays `already_present`.
    - **The surviving sermon is named.** `RecordSermonWithoutRecording` takes `sermonId` and refuses to guess between
      two sermons on one occasion.
      - The exact-silence caller (`AnalyzeSegments`) names the run's sermon or the binding's `main_sermon_id`.
      - An unnamed paired tape keeps no record; the refusal is written to the run as `no_recording_record.skipped`
        and logged.
    - **One operator path.** `sermons:record-without-recording {sermon} {reason} --evidence= [--judged-sha256=]`
      covers `missing_file`, `unintelligible_noise`, `wrong_recording` (another sermon's audio, added 11-26,
      judged by hash like noise) and `never_recorded`; exact silence stays the pipeline's.
      - The evidence is checked against the sermon's own audio and video (video added on review, 11-26):
        - files called missing must be absent from a disk whose root is present and not empty;
        - each file judged unusable must hash to a `--judged-sha256` (repeat the option for each).
      - Each path moves to `no_recording.previous_audio_file_path` / `previous_video_file_path` and the column
        is cleared. The import's blocker-1 guard covers production video as well as audio.
      - Tests: `RecordSermonWithoutRecordingCommandTest`, `RecordSermonWithoutRecordingTest`,
        `AnalyzeSegmentsSilentSourceExclusionTest`, `ProductionSermonBindingTest`.
    - **Run it on production disks only.** On staging, a production file that is not on the local disk would read as
      missing. The import's blocker-1 guard still refuses such a binding.
16. **An MP3-only correction drops out of the re-cut decision.** The deferred plan and the before/after snapshots keep only the main
    segments (`RecordDeferredCorpusRerunMedia.php:146–153`, `HistoricRerunState.php:239–251`, `HistoricRerunDiff.php:58`), so a 26 s
    change to the MP3 alone shows no plan difference. The shortening check runs after extraction is already chosen. **Do:** compare
    the spans per medium, treat an older MP3 as sharing its video's spans, and keep permission to replace the video separate.

    **Fixed 11-25. Each new diff and deferred-plan test was red on the old code.**
    - **The deferred plan records the MP3.** A round's `deferred_extraction_plan` now records the MP3's own
      `audio_segments`.
    - **The snapshot compares both media.** The rerun snapshot's `extraction_plan` carries each medium's spans.
      - An MP3 with none of its own (everything cut before J4b) shares its video's, so it reads as no change.
      - A 26 s change to the MP3 alone now reports `run_extraction_plan_changed`, without `sermon_span_moved`.
    - **Video permission was already separate.** `ExtractSermon::authoriseReplacementIfCutChanged` compares only the
      video's spans, length and treatment.
      - The new pin test `an_mp3_only_change_does_not_authorise_replacing_the_stored_video` proves it, and fails when
        the video's spans differ.
    - **Shortening.** The check still runs after the encode, which is where it measures the real file. The per-medium
      diff is what shows an MP3-only change before extraction is chosen.
    - **Snapshots must be retaken.** Snapshots taken before 11-25 have no `audio_segments`, so diff a new round against
      a new snapshot. Rounds already refuse a snapshot taken on other code.
17. **A weekly first cut can lose its banked speech checks and ignore an explicit denoise override.** The window checks register
    artifacts through a separate model instance (`SpeechCheckWindowTranscripts.php:58`, `ServiceArtifactStorage.php:363`). With no
    incumbent, the shortening check returns early (`FlagSermonRecutShortening.php:133`) and extraction writes its older in-memory
    metadata over the new entries (`ExtractSermon.php:298–304`). A repeat can then pay again and choose a different treatment. The
    chooser starts from default settings, so an operator's `denoise=off` can still run deep-filter
    (`SpeechTreatmentChooser.php:55,78`, `VideoExtractionService.php:184–188`). **Do:** merge extraction results into the current
    row, honour the override, and check that a second job reuses the first job's banked calls.

    **Checked 11-25: both parts confirmed, not yet fixed.**
    - **Lost checks.** `ServiceArtifactStorage::record()` saves the speech-check entries on a freshly queried model.
      `ExtractSermon` last refreshes its own copy before extraction (line 101). Its update at line 302 merges that stale
      in-memory metadata, which drops the entries. `SpeechCheckWindowTranscripts::banked()` finds banked text only through
      those entries, so a repeat pays again.
    - **Ignored override.** `VideoExtractionService` runs the chooser for every speech cut with a run, whatever the settings.
      The chooser starts from `AudioTreatmentSettings::for(Speech)` with no run overrides, so with `denoise=off` it can still
      choose the model (deep-filter).

    **Fixed 11-25. Each new test was red on the old code.**
    - **(a) Lost checks.** `ExtractSermon` merges its results into the stored row's metadata, not its own older copy,
      so the speech checks banked while the cut was made survive. Test:
      `ExtractSermonTest::extraction_keeps_the_speech_checks_banked_while_it_ran`. A second job reusing the first's
      banked calls end to end is not tested separately; `SpeechTreatmentChooserTest::a_re_cut_reads_its_banked_window_transcripts_instead_of_decoding_again`
      covers the reuse once the entries exist.
    - **(b) Ignored override.** A run whose `audio_treatment_overrides` set the denoise (to "off" or to a filter)
      no longer goes through the chooser at all, so the model cannot run; the profile's own settings apply, as
      before the chooser existed. Tests: `SpeechTreatmentInCutTest::an_operators_denoise_off_stops_the_chooser_running_the_model`
      and `an_operators_fixed_denoise_replaces_the_choice_too`.
    - A cut with such an override has no `speech_choice` report and no hum notch from the scan; set `hum_hz` for one.

    **Not bumped:** `MediaProcessingVersion`. Findings 6, 12(a) and 17(b) change what a cut's treatment can be, and the
    file's own note says to bump it for treatment changes. Left for the operator, since a bump marks every earlier run
    stale; each part's choice and thresholds are recorded on the run either way. *Operator, 11-25:* bump once,
    after 8(c) and 12(a) settle, so earlier runs go stale in one wave rather than two. (8(c) closed unbuilt 11-28.)
    **Bumped 11-29 to 17 (`7c11c5e35`).** The wave is wider than "earlier runs": `OutputEdgeWordTimings`,
    `SongEndStems` and `JoinSpeechEvidence` accept banked evidence only under the current signature, so every banked
    edge decode, song-end stem and join check on main as well as the clone is now stale (the ruled-endings fixtures
    are not: each pins its own config).

### 15.3 Before the 773-recording dispatch

1. **Prove content on the frozen candidate.** Set aside independent ground truth for the first and last substantive words, joins,
   songs, partials and exclusions. The original §8 A3 ground truth is not the same as D25's A3 gap classification. Finish L3/L4 (L1b
   is not needed after re-transcription, §14.5c RT6; L3/L4 found not owed for the audio dispatch, 11-28, below) and D25 A3–A6 against heard examples, including speech owned in both directions and mixed cases. Settle 128's two current disputes
   and 241's opening question, then hear their delivered cuts, the outstanding 235 edge and the moved songs. Include weekly audio,
   plain sermon audio and a real video/MP3 pair. None of the 596 ruled-endings fixtures carries the new lead-in or join-check
   sidecars, so replay with fresh evidence and listen to moved edges at normal speed.

   **Where item 1 stands, 11-28.**
   - **Done:** 241's opening and delivered cut; both of 128's Amens and its disputes (they affect no output); the 235
     edge (end right, opening wrong and left as a known case). D25 A3–A6 are not built (11-27, §14.5c).
   - **Still owed:** the moved songs (after the re-run, below); the
     fresh-evidence pass on the ruled-endings runs and listening to the edges it moves (an operator decision, below).
   - **Worked 11-28 (later), clone moved to `4a3aa4b1c`, no migrations pending:**
     - **Ground truth topped up** (`a3/GROUND-TRUTH.md`, "Top-up, 2026-11-28"): first and last words, joins and songs
       for every occasion, from transcripts, levels, re-decodes, the run's own classifier timeline and the heard
       rulings; the pipeline's sections only located where to look. It lists six cuts of 11-20/21 that differ from
       the rulings, none held or asked: 38's start (1623.3 opens mid-sentence after Whisper dropped "…It's Luke 12";
       ≈ 1615.5 under K22) and end (takes "…as we sing our final hymn"); 154's reading start (two arranging
       sentences, K22) and sermon end (3858.7, sound continuous, before the "Amen" at ≈ 3859.8; owed a listen); 216's
       end (takes "Let's turn… to our last hymn"); 246's reading start (takes the reader's invitation, K22).
       Open in it: whether 216's and 246's earlier hymns were recorded at all (announced, no ≥ 60 s run).
     - **Defect fixed, `4a3aa4b1c`: every two-side service lost its songs.** `ValidationContext::recordingOmitsSongs`
       treated any `historic_import.concatenation` other than `none` as songs cut out for copyright (the 14 `lossless`
       video concatenations); the audio dispatcher writes `sample_join` for two tape sides joined whole. All 13
       two-side canary services had 0 song sections (138 `other`, many titled with the hymn), so no song clips, and
       the K16 spoken-end-beside-a-song rules never saw a song; 38's and 216's ends above are likely to change. The 17
       two-file services of the 808 are affected. Test first (`ValidationContextTest`), video behaviour unchanged.
     - **So "the moved songs" are mostly new songs.** No section in either database carries `moved_from`; the re-run
       will create song sections on the 13 services. The song listening belongs after part 3.
     - **Plain sermon audio, run 21239: path works.** Archive sermon 828 (2013-06-09, 33 min) through the ordinary
       uploader with the sermon intent: no service detection, sermon 1315 created from the ID3 tags, quarantined, MP3
       = the upload byte for byte (by design: `EnhanceAudio` makes a transcription copy only; published plain audio is
       untreated, −27.3 LUFS, peak +4.3 dBFS). **Defect seen, pre-existing, not fixed:** an audio upload from the
       ordinary uploader with no church service dates the sermon by the upload day (2026-11-28), because the audio
       branch of `ProcessingInitiator` passes pre-extracted ID3 metadata and never reads the browser's file date;
       video and livestream uploads use it. Uploads from a service page pass the service date and are unaffected.
     - **Video with its MP3, run 21240: held on one answerable question.** Main run 921's video (2023-05-07 morning,
       same SHA-256), uploaded for 2026-12-06; the livestream path took the video's embedded date, as designed, so it
       joined the clone's existing service 483 (49 order-of-service items, published sermon 867): the re-upload and
       replacement path, not a fresh week without email. Structure matches 921 (the same four songs, readings,
       sermon). The plan: reading 1105.59–1177.72, sermon 1381.56–3035.40. The sermon start is better than 921's
       1372.04 (−59 dB at 1378, speech from ≈ 1381.5); the end matches 921's 3034.99. Held `sermon_edge_unresolved`
       on the reading start (`spoken_start_sentence_unresolved`). From the words and levels the cut is right under K22
       ("We're going to have another Bible reading now, it's from Philippians chapter 2" is one sentence; speech starts
       1107.10 after quiet from 1104.11), and the answer is in `storage/scratch/canary/item1-20261128/answers-21240.json`
       on the clone. **Not recorded:** it records under an admin user's identity, so it is the operator's to apply
       (`historic-import:unresolved-edge-answers … --operator=<id> --execute`). Then the run extracts and the MP3 can
       be checked against the video cut.
       **Done 11-28 (later): the video and its MP3 are made.** The answer was recorded (operator: "I'm happy. Record
       it."); the retry then adopted 867, since run 18435's 1080p copy of the same service holds it, which is the
       designed outcome. To test what follows, on the clone only, 867 was detached from 18435 and hidden from the
       date lookup (service set to `other`; originals in `storage/scratch/canary/item1-20261128/detach-867.json`),
       and the run re-cut with `sermons:re-extract`. Result: sermon 1316, 2023-05-07 morning, Philippians 2:5-11,
       the same preacher as 867; MP3 1726.0 s mono 48 kHz at −19.4 LUFS, which is the reading and sermon with the
       hymn between removed (72.1 + 1653.8 s); video `sermons/1316/video.mp4`, quality approved. Two refusals on the
       way were both clone artefacts, each failing closed: the shortening check could not measure 867's MP3, which
       the clone did not hold (it held the cut, staged under its own key); and, once the file was copied from main,
       custody refused to replace a `historic_quarantine` sermon from `historic_staging`. In production both
       sides are the public disk. The failed submission's cleanup removed the run's source, restored with
       `historic-import:restage-source` from the uploaded file. **Left over:** the run completed with
       `manual_review.status` still `required` from the first hold; re-extracting rather than confirming the section
       does not clear it. The clone keeps 867 hidden and 1316 in its place.
     - **Weekly audio** is 2c (11-27): an ordinary-upload whole-service run with no email or church-service row.
     - **Fresh-evidence replay, read-only on main** (`storage/scratch/fresh-replay-20261128/`, guards from
       final-replay-20261114; superseded rulings skipped; a ruled section re-detection replaced is matched by type
       and overlap). 1,266 current rulings on 326 runs:
       - **557 (172 runs) cannot be planned:** `edge_word_timings_missing`. Today's code asks for edge decodes (the
         lead-in windows) these live runs never banked. This is the fresh-evidence gap, measured.
       - **594 unchanged; 115 moved > 0.05 s,** 106 of them (46 runs) on runs whose sections are unchanged since
         capture. Most moves are under 1 s and meet the ruling; about 45 move 1–37 s, concentrated in a few runs (1267's
         songs +11 to +35 s, 1044's sermon end −37 s, 1167 and 1012 starts about ±10 s, 1274, 1096, 1366, 1250).
       - **The ruled-endings suite passes on today's code** (664 tests): on the evidence the fixtures carry, every
         ruling holds. So the live moves come from the live runs' evidence, not the code.
       - **What the replay owes:** the edge step (`historic-import:prepare-output-edges`) on the ruled runs, then
         replay again and listen to what moves. It writes edge evidence to about 326 main runs and makes the paid
         sentence-check calls: an operator decision. Listening before it would judge moves that fresh evidence may
         undo.
       - **Decided 11-28: not now; done once, as the video plan's pre-freeze pass** (§4.1a step 6: "the edge
         evidence, the complete replay, the moved acceptance checks… all come before the freeze"), after the last
         change to edge code. Doing it now would be redone after any later edge change, and G17 puts this freeze
         after stage C anyway. Nothing ships in between, so waiting loses only early warning. Scope when it runs: the
         edge step only on the 172 runs that lack evidence, rebind the captures whose cuts moved (106 cases on 46
         runs), and listen only to the edges that still move. Order: last edge change → that pass → stage C part 3 on
         the same candidate → freeze. This item no longer owes its own replay.
       - **Superseded 11-29: scope and order.** *Scope:* the version 17 bump made every member's banked evidence
         stale, so the pass covers all 450 round members (membership re-run 11-29), not the 172 runs above.
         *Order:* **stage C part 3 first, then the edge pass, then the freeze.** The two share the host Whisper and
         classifier, so they run one after the other; the canary takes hours and the pass about 9–10 (the runbook's
         8 hours per 400 runs). A canary defect becomes a commit; run first, a fix that moves edges lands before the
         long pass instead of re-deciding part of it. If a commit after the pass moves windows or the signature, the
         affected windows are decoded again before the freeze (runbook §4.2). Handoff:
         `storage/scratch/edge-pass-20261129/README.md`.
     - **K22 arranging sentences at the cut's opening, measured 11-28** (`storage/scratch/k22-arranging-20261128/`,
       read-only, by Whisper's sentences): of 470 sermon cuts (main's 453 plus the canary's), **33 (7%)** open on a
       separate sentence that only arranges who reads, before the passage announcement ("We're going to have our
       Bible reading now." then "It's from 1 Samuel."); 9 more say both in one sentence (kept). **7 of the 33
       openings were heard and ruled right**, 10-12 to 10-22, before K22 (1203, 1237, 1255, 1268, 1310, 1311,
       1325); 26 are unheard. What is at stake is a few seconds of introduction on each. Whisper's full stops decide
       the sentence, and they can split one spoken sentence (21240's "…reading now, it's from Philippians 2" has no
       pause), so a built rule would inherit that error. **Decided 11-28: accepted either way, not built.** An
       opening on such a sentence, or just after it, is right; neither is asked in review (operator: "It's
       acceptable either way").
   - **L3/L4 are not owed for the audio dispatch (checked 11-28).** Of the canary's 30 runs on the clone, 13 carry
     recorded loop blocks (20 blocks). None was repaired: the runs were decoded 11-19/20, before L1 was built on 11-23,
     so L1 repairs them on the re-run. Against every sermon and talk bound and tape join (±30 s):
     - **Clear (4):** 323's block spans its tape join, 58 s before the sermon (ruled fine 11-21); 321's starts 5 s
       after the closing Amen; 163's is a 10 s loop inside a talk (its text only); 130's is hymn 916, ending where
       "Well, welcome back" resumes the sermon (the joined cut was ruled fine 11-21).
     - **One real edge, 540:** the source is digital silence at 90–180 s (−90 dB) and speech resumes at 196.2 s
       (silencedetect, −50 dB), but Whisper's 180–210 s "Thank you" cue covers it, so the sermon starts at 210.0
       mid-sentence ("…some way. As we go into these plagues") and loses about 14 s. Nothing was published (the run
       failed; the row is `partial_recording`). It is §14.5b's C2 shape: a 30 s silence cue running into resumed
       speech.
     - **Why neither step is needed here:** every canary block was detected, so L3's detection misses (fast "Thank
       you" chains, the short-phrase floor) have no canary case; undetected loops cannot be seen this way, and
       nothing pointed to one. L4's 167-run batch is video runs whose transcripts RT4 replaced. The repair's effect
       on audio cuts is checked by the re-run itself: 540's start is in the ground truth below, and any edge the
       repair moves is heard with the other moved edges. L3/L4 stay with the video lane.
     - Evidence: `processing_metadata.service_transcript_suspect_blocks` and `service_source.joins`, and
       `service_sections`, in `crockenhill_rehearsal_audio_canary`; the transcripts under the clone's
       `historic-work/service-artifacts/service-transcripts/`; 540's levels from its incumbent source file.
2. **Prove publication and reversal.** Close blockers 1–3 and findings 11, 13, 15 and 16. Complete §13.3 on a production-shaped
   destination, including:
   - 233/235 with shifted IDs
   - an absorbed pair
   - a playable incumbent opposite a silent source
   - shortening holds on the same run and on a fresh run

   Compare hashes, real HTTP/CDN responses, GUIDs, the served sitemap and private song access before release, after release, after
   rollback and after retry. Verify Q3a before changing a production row.

   **Rehearsal built 11-25 (`tests/Feature/Operations/HistoricAudioReleaseRehearsalTest`).**
   - **What it drives.** Each case runs the real chain on a destination whose primary keys staging never used:
     staging run → inventory graph → bundle → production census → binding → operation-owned import (the media half
     of convergence) → signed version 2 release → redirect rollback → retried release.
   - **What it reads at each stage.** The dated page, the audio route, the API, the morning feed (GUID and
     `itunes:duration`) and the served sitemap. Each case writes its stage table to `storage/scratch/release-rehearsal/`.
   - **The cases:**
     - **233/235.** Both rows keep their addresses; 235 is the sermon and 233 the partner talk linked to its section.
       The new bytes are served and the replaced bytes are kept. The feed keeps GUID `sermon-9235`, with the MP3's own
       `00:29:31`.
     - **Absorbed pair.** The absorbed part 302s to its survivor and leaves the feed and sitemap. Rollback restores
       all three, and a retried release leaves it restored.
     - **Silent source opposite a playable incumbent.** Binding refuses it, and every surface is unchanged.
   - **Not covered:** the shortening holds (finding 13's recut tests cover them at extraction); song clips and
     private song access; Bundle B (church-service items); real CDN responses; Q3a.
   - **Found and fixed: whole-second durations broke every bound import.** The census wrote `1500.0` as `1500`,
     which re-read as an integer, so the target's hash never matched the live row and import refused it as
     changed. 810 of the 1,259 local sermons with a duration are whole seconds. The census writer now keeps zero
     fractions, as `CanonicalJson::encodeReadable` already records for evidence artifacts. Test:
     `ProductionSermonBindingTest::a_target_whose_duration_is_a_whole_second_imports`, red before the fix. Earlier
     binding tests missed it because the factory's durations are fractional. **A census taken before this fix is
     taken again.**
   - **Found, not fixed: a bound replacement takes the incumbent offline until release.**
     - Import sets the replaced production sermon to `quarantined`, so its page, audio and API return 404 and it
       leaves the feed. The served sitemap still lists it until regenerated.
     - Release brings it back with the new recording, but release waits for the operation's closeout.
     - "Quarantine until release" (incremental convergence plan §3.1) was designed for new sermons; binding
       (11-15) inherited it.
     - Nearly every one of the 773 services replaces a published sermon, so a whole era would go dark between import
       and release. That breaks "held runs leave the old sermon playable" (§8).
     - **Operator, 11-25: accepted, not fixed.** "It doesn't really matter. No one is going to miss it. We've
       already got a month's long backlog of sermons." The window between import and release is tolerated, and
       §8's "the old sermon stays playable" does not apply to it.
3. **Prove the operation is bounded.** Measure p95 runtime, queue waits, disk and memory high-water marks, retries, paid calls,
   holds and operator minutes. Enforce the spend ceiling (`max_cost_minor_units` is still unenforced, §14.5 item 6), or an
   equivalent measured stop, before dispatch. Admission checks the plan hash and notification mode but can dispatch against a
   closed or expired operation; reject those cases, and test pause and resume. Under G17, pass stage C before the freeze, then
   dispatch audio separately on that revision. R21 puts production-provider qualification before weekly takeover.

   **11-25, admission and spend.**
   - **Admission is fixed.** `HistoricAudioServiceDispatcher` now refuses an operation that is not `planned` or
     `running`, or that has no live accepted deadline. A dry run is refused the same way.
     Test: `HistoricAudioServiceDispatcherTest::an_operation_not_admitting_work_dispatches_nothing_even_in_a_dry_run`,
     across all six cases.
   - **The spend ceiling is dropped, not built** (operator, 11-25). Nothing records spend per operation: the cost
     ledger was deleted on 09-02, and the talk-type and speaker-name calls log no run id. A field that reads as a
     limit but stops nothing is worse than no field.
     - **The stop is now the pass.** Every dispatch names its services, and the operator checks paid spend (the
       `OpenAI chat completion usage` log lines, or the provider dashboard) between passes. These runs transcribe on
       the local Whisper, so the spend is chat calls only.
     - **Owed:** a later release drops the `max_cost_minor_units` column (expand/contract). Nothing reads or writes
       it now.
     - The checkpoint's `accepted_cost_minor_units` (the video checkpoint planner) is likewise a sum nothing
       enforces. It is left for the video tooling's closeout.
   - **Pause and resume.** `round.sh pause` pauses every queue in `HistoricRerunWatch::queues()`, and autotick
     already dispatched nothing while one was paused. The audio dispatch never checked, so a pass could be queued
     behind the operator's stop. It now refuses, dry runs included, while any of those queues is paused, and
     dispatches again once they resume. Test: `a_paused_round_dispatches_nothing_until_it_is_resumed`.
     - **Coverage of the pause.** Every queue an audio run's jobs name comes from `media-processing.queues.*`, the
       historic stage queues or `speaker_identification.queue`, which reads the same env variable. All of these
       are on the paused list.
     - **Not on the list:** the Redis connection's own default queue (`REDIS_QUEUE`). It matches
       `MEDIA_PROCESSING_QUEUE_DEFAULT` only while neither is overridden, as in every checkout today.
     - **Still owed at stage C:** the live exercise, runbook §4.1 (b): `round.sh pause` mid-cut, check the
       workers go idle and the flags are set, then resume.
   - **Sermon 347 is cut by the archive run (operator, 11-27).** Its file is a Good Friday 2007 address recorded over
     sermon 201's tape. The address ends "Let's stand and sing" at 16:11, and from 16:20 to the end (34:31) the audio is
     201's John 8:12 sermon (`storage/scratch/duplicate-pairs-20261127/report.md`). No hand cut was made. Check the
     archive run's cut against this: the sermon should end near 16:12, and it should not take 201's stretch. W19's
     shared-audio hold on 347 (raised 11-27 against 201) only flags it for review; no release step reads it (checked
     11-27), so this check is the guard. 214 and 369 were withdrawn as
     `wrong_recording` on 11-27, so the import's blocker-1 guard refuses their bindings.

### 15.4 Confirmed correct by the reviewer

- Dispatch checks the approved bindings hash and each selected source's size and SHA-256. Assembly checks the joined FLAC against
  the assembled PCM (`HistoricAudioServiceDispatcher.php:73–109,213–220`, `ServiceSourceAssembler.php:172–180`).
- Plain audio and whole-service audio take separate intake paths. The join check rebuilds the originally offered touching seam,
  which settles the split/whole flip `f12a5e664` addressed (`UnifiedMediaProcessor.php:109–134`, `JoinSpeechEvidence.php:80`).
- RSS GUIDs derive from sermon IDs, both feed cache paths filter out zero-length enclosures, and v2 requires a media entry for
  every named song clip (`rss/feed.blade.php:54`, `PodcastFeedService.php:62–78`, `HistoricSermonReleaseAuthorisation.php:365–374`).

### 15.5 Stage C re-run checklist (written 11-25; not started)

The canary clone (`../crockenhill-audio-canary`, operation `historic-8389fb913ddbdf22532255be83b48843`, `planned`, deadline
2026-12-31) was kept on 11-24 with its 27 runs, rulings and holds. This brings it up to date and finishes §8's stage C. Nothing
here starts until the operator says go. Run the clone's artisan with
`docker exec -u 501 -w /var/www/html crockenhill-audio-canary-canary-tools-1 php artisan`.

**Cost.** The 11-19 → 11-22 canary made 238 paid chat calls for 27 runs, ~1.65M input (0.60M cached) and ~0.44M output tokens:
about $0.40–0.75 in all at R17's prices, mostly flex. That is 2–3 cents a service, almost all of it the four structure draws.
Transcription and the denoiser are local. Stage C is a few dozen runs; the 773-service dispatch is roughly $10–25.

**0. Before anything runs**
- [ ] No data pass on main: `ps -eo etime,command | grep artisan`. The host Whisper (:2022) and classifier (:2023) are shared
      with main, so no main pass runs alongside.
- [ ] Docker free space ≥ 20 GiB (binlog purge if not, runbook §9), and `/Volumes/Staging` mounted (the clone's disks are under
      `/Volumes/Staging/AudioCanary/`).
- [ ] The clone's `.env` still blanks `HOST_FFMPEG_URL`, because the host ffmpeg maps main's real paths.

**1. Bring the clone to the candidate**
- [x] Pin the commit: `git fetch origin master && git checkout -B audio-canary-20261119 <master HEAD>`. Record it here.
      **11-29: `56f392908`.**
- [x] Apply pending migrations to the canary database only, after `migrate:status` lists them. **11-29: none pending.** At least
      `2026_11_25_083414` (`rolled_back_at`) and `2026_11_25_151806` (`audio_duration`).
- [ ] Restart the canary workers. Check `ps` ELAPSED and that `CodeRevision` equals main's. **11-29:** revisions equal
      (`d1e39714…`) after `56f392908`; workers not restarted (they need the drive's binds back first).
- [x] **Freeze point** (bumped 11-29, `7c11c5e35`). Parts 3–5 need the frozen candidate: the one `MediaProcessingVersion` bump (§15.2; 8(c) closed
      unbuilt 11-28, so it no longer gates this). Parts 2a–2c do not, and can run first.

**2. Measurements that do not need the freeze**
- [ ] **2a. Pause and resume, live** (§15.3 item 3). Use `ROUND_TOOLS=crockenhill-audio-canary-canary-tools-1
      ROUND_PROJECT=crockenhill-audio-canary scripts/historic-round/round.sh pause` mid-cut. Confirm it runs as a user that can
      write the clone's storage: it runs as `sail`, and the clone uses uid 501. Then:
      - every queue is paused and the in-flight job finishes;
      - `historic-import:dispatch-audio-services` refuses ("paused");
      - `resume` lets work continue, and the cut completes and matches a cut that was not paused.
- [ ] **2b. Memory, 12(c).** Find the longest speech part that qualifies for the denoiser among the canary runs (235's sermon
      part is 1,626.9 s; check for longer). Run its speech treatment under the production PHP `memory_limit`, and record peak
      RSS (`/usr/bin/time -v`). Compare it with the 1,968 MiB droplet, less what else runs there.
- [ ] **2c. An audio-only upload with no email or church-service row, 14.** There is no recent audio-only weekly service
      (operator, 11-25). One would only come from a week whose livestream failed. So use one archive audio service from
      before 2010, outside the canary set and outside the stage D held-out set, uploaded through the **ordinary upload path**,
      not the historic dispatcher, which creates the row itself. Its date has no church-service row and no email, which is the
      case finding 14 fixed. Then check:
      - the church-service row is created before the ensemble snapshot;
      - any hold is answerable (evidence current);
      - the cut, treatment and MP3 duration are as expected.
      It runs on local Whisper; production's provider (R13, R21) is qualified separately.

**3. Re-run the canary set on the frozen candidate**
- [ ] Withdraw and re-dispatch the canary occasions in `bindings-canary.json` (`UnifiedMediaProcessor::cancel()` clears the
      dedup key). Re-apply the recorded rulings where the evidence still fits; anything newly raised is a finding.
- [ ] Check content against the ground truth (`storage/scratch/audio-only-20261118/a3/GROUND-TRUTH.md`, §8's pass criteria):
      - first and last substantive words, every join, songs, partials and exclusions;
      - the moved songs, and these heard results of 11-28 (notes at the end of this plan):
        - **241:** starts 2899.5; parts end 2999.30 and restart 3025.26; ends 3675.43; the reading stays.
        - **128:** the reading's Amen is whole at 1510.70 (today's code holds that end); the sermon's at 3250.40
          (known to be cut clipped at 3249.74). Its notices disputes need no answer.
        - **235:** should start 2166.4 (known to open at 2134.92) and ends right at 3918.56.
        - **511:** the Jonah talk (about 793–2035) is the sermon: type its section as the sermon.
        - **516, 518:** answer "Confirm no sermon".
      - measured, not heard (11-28, levels and transcript):
        - **540:** after the 90–180 s dropout, speech resumes at 196.2 s; the sermon should start there, not at the
          210.0 end of the "Thank you" cue. Shows whether the L1 repair recovers speech under a silence cue.
- [ ] One listening page for what needs the operator's ear only (triage from words and levels first).

**4. Real-bundle release rehearsal** (the parts the rehearsal test cannot cover)
- [x] Export the completed canary runs (`historic:export-processing-results`) and the matching convergence bundle.
      **12-02: 8 of 20 exported** (clone `storage/scratch/canary/release-rehearsal-20261202/`: `bundle-a.json` hash
      `ace5c227…`, 8 services, 857 assets, 0.26 GiB; `bundle-b.json` hash `2ed8eb72…`). Runs 38, 130, 241, 323 (with 322
      absorbed), 321, 514, 537 and 535. Findings below.
      The second pass added run 21456 (Barnabas Fund 233 and sermon 235), with 936 verified assets across nine services.
- [x] Production-shaped destination: a separate database and separate disks, rows under shifted primary keys, and an app pointed
      at it so real HTTP responses can be read. **Never activate the staging context on it, and mount the staging disks
      read-only** (the 10-29 and 11-07 incidents).
- [x] Census (taken after `de926189e`). Then bind with the 233/235 mapping (template `a3/mapping-233-235.template.json`) and
      `absorbed_targets` for every ordered join.
- [ ] Converge (Bundles A and B), sign and release, roll back, retry. Before and after each step, compare:
      - each sermon's page, audio, API, feed GUID and duration, and served sitemap;
      - song clips and private song access.
- [ ] Q3a before any production row changes.

**Part 4 findings, 12-02.** Nobody had exported a promoted historic run before; the export failed for every one, video
included. Each item was fixed test-first unless marked open. A read-only walker
(`storage/scratch/stagec-part4-20261202/guard-collect.php`) runs every completed run's graph and source revision
through the bundle's own rules: after the fixes, 0 violations on all 20 canary and 454 video runs it could build.
- Metadata written after the export was classified: `bound_rows_before_run` (local), a candidate's `media_digests`
  (travel), talk-type `input_provenance` (local) and `rule_id` (a label) (`5a0441bec`, `a5a68c9b5`).
- **No service was "finally reviewed"** (0 of 453 video, 0 of 20 canary): register **G19** and
  `services:finalise-own-run-structure` (`7084f6cd0`), applied to the canary's 19 eligible services.
- **G19 then set off a paid re-detection of every finalised run** (the canonical-list change dispatches a reconcile):
  31 calls, $0.09, no cut moved (ground-truth check identical to 11-30), 13 queued jobs cleared, canary workers stopped.
  Fixed: a run whose own accepted projection is the list is not reconciled (`e9aff3141`).
- MySQL ran out of sort memory sorting whole run rows (100–425 KB of metadata each): rows are walked by key (`c82d84b58`).
- **Promotion moves files into quarantine, but the export read only staging**: an asset is read from quarantine when one
  of the run's own rows records that path there (`43ed94878`, `962e54b26`).
- Inventory and bundle disagreed on shapes the inventory carries on purpose: candidate UUIDs, boundary input files,
  run artifact paths, classifier settings, a selected thumbnail label and null identities (`5419ac44a`, `41759971d`).
- Source revisions carried local segment ids and the run id, in Bundle A and in G19's manual revisions in Bundle B
  (`d510a921d`, `4ea865148`, `19befa623`).
- **Open: no step carries assets to the destination.** The destination reads every asset from its own staging disk, but
  nothing copies them there. For the rehearsal: copy by bundle path from the source's staging or quarantine and check
  each sha256. Production needs a recorded transfer step (W16).
- **Open, not exported:** 7 runs hold sections still in pending approval: talks awaiting talk type or speaker, and songs
  awaiting approval. These are review items (G14/G16), not export defects: 128, 142, 154, 216, 235 (the 233/235 case),
  246, 511. **G20:** omit 516 (unintelligible audio) and 518 (92 seconds of reading only) from export and retain both
  production rows. Record both dispositions alongside the census. Map the Elam presentation to row 493 by section.
  63 and 163 each have a structure step left `started` by an interrupted re-detection.
  511 has one more unclassified `path`. 154 has unsettled Scripture enrichment.
- **Open, video:** 220 runs fail inventory with "unresolved preacher identity", so the walker could not check them;
  945 has one unclassified `path`.

**Part 4 rehearsal continuation, 12-02.** The operator classified 233 and 493 as Partner Updates. The canary exported
233 as a separate section, with 235 as the main sermon. The inherited Barnabas Fund reference (Matthew 15:31–40)
failed passage normalisation. The talk names Matthew 25 and quotes verses 35–40, so the canary uses that passage.
The rehearsal binding targets 50233 by section and 50235 as the main sermon, with shifted absorbed targets 50039,
50131, 50242 and 50322 for the four joined runs. The census sidecar names the reasons to keep 516 and 518 and
omit them from the bundle. Elam (493) completed in the canary and exported a section-only bundle. The isolated
destination bound it to 50493 through its section. The 24 Elam assets (28,429,208 bytes) were also verified.

- Fixed three failures reproduced with real bundles and pinned by tests. Binding now accepts the exporter's
  publication-key asset roles, the export keeps the operator's talk-type decision while dropping the local user ID,
  and both bundles hash the same active machine revisions.
- The W16 transfer needs to cover staging, quarantine and the service-artifact disk. The destination verified all
  936 assets (336,516,746 bytes). Service audio and transcripts must land on the destination's service-artifact disk
  when it is configured.
- The destination holds 17 incumbent recordings under shifted IDs and authentic copies of the 26 earlier source
  revisions. Replaying the first revision into each service reproduced all nine exported review bases. Over HTTP,
  all 17 incumbent pages, audio files and API records were reachable, and the served sitemap listed each page.
- The first exact-hash apply held all nine. The destination held each original review base and the prospective
  source sets matched the bundles. The preflight now admits a conflicting projection when the destination
  already holds the exact base and the incoming proposal matches the recorded review. It checks the base, evidence
  and proposal identities again before replaying the Manual revision.
- The Barnabas Fund service passed that check. Its first write exposed the 255-character run path limit. Long
  asset paths now use deterministic filenames under the same operation and binding prefixes. The next real apply
  reached Livestream revision verification and rolled back on a different digest. All nine incoming digests
  differ in the read-only diagnostic. The bundle now verifies a portable payload digest separately from the original
  revision hash. The portable proposal export reproduces the reviewed source projection before deriving the destination
  identity, and carries both identities. All nine services converged in two operations, and Elam converged separately.
- Elam passed the exact audit and created zero assets on replay. Its signed local release and signed retry both passed
  using simulated operation closeout. The verified member page and MP3 returned HTTP 200, while anonymous requests
  followed the site's login boundary. The redirect rollback restored zero rows for Elam, which had no absorbed parts.
- The five-service follow-up first passed three of five exact audits. Both song-bearing services failed because a
  replay read a clip this operation had written as an incumbent, then added the operation prefix a second time. A clip
  row owned by the same operation now takes the deterministic allocation; an incumbent clip keeps its stored path
  (`an_operation_owned_song_clip_reruns_as_an_exact_no_op`, red first with the rehearsal's own message). No destination
  repair was needed: the exact audit then passed 5 of 5, and a fresh exact-hash replay created 0 assets and recorded
  `exact_noop_rerun` for 5 services. All five clips carry the prefix once.
- **Signed release is refused for 6 of the 9 converged publications: each carries an unanswered review flag.** 50233
  and 50235 (section 24, `sermon_audio_speech_near_noise`), 50537 (`sermon_evidence_incomplete`), 50038
  (`structure_ensemble_disagrees` on its short talk, `sermon_audio_speech_near_noise`), 50241
  (`sermon_audio_speech_near_noise`) and 50514 (`structure_talk_audio_dropout`, `sermon_runs_into_recording_end`;
  this plan already holds "514 partial" as its answer). The gate is correct: convergence imports held rows
  quarantined, and release refuses a batch that holds one. All five clips are cut from held runs (one in 50038, four
  in 50241), so no clip release has been rehearsed yet.
- The unheld rows were released as two signed batches, `stage-c-four-unheld-local` (50321, 50535) and
  `stage-c-five-unheld-local` (50130, 50323, with redirects 50131 → 50130 and 50322 → 50323), using the same
  simulated closeout. Over HTTP, anonymous and verified member, each released row served page 200, audio 302 to a
  playable 200, API 200, a feed item with its duration and a sitemap entry. The absorbed rows redirected, and every
  held row and clip stayed hidden. Rolling back the five's redirects restored both absorbed rows with their own audio,
  feed items and sitemap entries. A retry of the same authorisation succeeded and left them restored.
- **Speech near noise answered 12-02 (register A6):** all three sermons are fine to publish as treated, and recordings
  like these are no longer a review question. No automatic repair existed: treatment was unchanged since the runs were
  cut, so a re-extract would have measured the same margins. The 38 short talk ends at 9:26 by D25(a); the words after
  it introduce the song. The flag still holds a sermon until its code changes; no change was asked for now.
- **Holds applied on the canary 12-02:** sections of 38, 235, 241 and 514 confirmed; 21445 q0 banked as Version A
  (D25(a)). 537: the archive MP3 is digitally silent from 11.9 s to 249.7 s, inside the Ephesians 2 reading. The operator
  answered "sermon only", and the re-cut (263.6–2080.1 s, 1816.54 s) completed after three fixes:
  - `EnsembleReviewGate` counted G19's `manual` restatements of our own runs' livestream items as new evidence, which
    blocked every re-cut of a G19-finalised run. An item that only restates a livestream assertion is now detected content.
  - Promotion of an audio-only re-cut: only the video path handed the re-extract request on to promotion, so the
    fixed-path transcript collided. A pending request now permits the replacement.
  - The shortening hold was confirmed because the 263 s it removes are exactly the reading and the silence.
- **Retired runs' evidence stayed in the projection (operator chose withdrawal, 12-02).** Retirement left a run's
  livestream source records active, so each service projected the union of all its runs. G19 finalised that union on
  18 of 19 services: 112 extra items, 15 missing, and 1130 with two sermons. `WithdrawRetiredRunEvidence` now writes an
  assertion-less successor revision under each retired key once a live run's evidence stands. Retirement calls it, and
  re-running retirement on an already-retired run is the backfill. The livestream projection calls it when a replacing
  run ingests. Withdrawals are left out of the evidence set, and a proposal they stage is attributed to the latest
  run's revision. G19 refuses while another run's evidence stands, and it now marks older proposals stale rather than
  rejecting them in a second review, which tied on `captured_at` and picked a manual revision at random. On the canary,
  44 keys were withdrawn and 19 services re-finalised; each equals its latest run's own projection.
- **Livestream items are ordered alphabetically (found 12-02, fix agreed):** `LivestreamSectionToServiceItemMapper`
  passes no `start_seconds`, so every livestream assertion is untimed. The projector sorts untimed observed items by
  OpenLP/email plan position, then by identity string. 15 of 17 multi-item stage C services are out of recording order
  (1130 lists the sermon before the reading), and main is built the same way. **Agreed fix (operator, 12-02):** order
  untimed observed items by the run's own `source_position` before identity, bump `PROJECTION_POLICY_VERSION` and
  re-project. Then re-finalise the canary services, re-export both bundles, rebuild the destination (it holds the union
  content), re-converge, and release with the five clips and redirects 50039 and 50242.
- **Projection policy 6 and the canary rebuild (12-02).** Untimed livestream items use their recorded section position
  as the fallback after plan position. Service 1130's regression reproduced the reversed order before the fix. On
  local main, the same evidence projected in a different order for 402 of 456 livestream-backed services. In 64
  services, items shared by the stored list and the new projection changed relative order when matched by canonical
  identity or linked section. Three of those services have projection conflicts. The measurement was read-only.
  The canary was moved to main's commit, and all 19 services were reprojected and finalised under G19. Seventeen
  changed order, including the Ephesians 2 reading moving before the sermon on 1130. The canary workers stayed
  stopped and the queue stayed empty.
- **Completed the local release rehearsal (12-02).** Re-exported both bundle pairs and rebuilt the destination in
  a fresh database. Verified 943 bundle assets, reproduced nine prior review bases, and converged the four- and
  five-service batches. Both exact audits passed and both replays created zero assets. Signed release and retry
  published nine public sermons, Barnabas Fund for verified members, and five members-only audio clips. HTTP
  verified the four page, audio and API redirects, including 50039 → 50038 and 50242 → 50241. The podcast reports
  50537's sermon-only cut at 30:16. The evidence is in `storage/scratch/stagec-part4-20261202/`.

**5. Capacity** (§8, §15.3 item 3)
- [x] From the re-run: eligible minutes, throughput per stage, p95 wall time, queue waits, CPU, disk high-water mark, memory peak
      (2b), retries, holds and operator minutes per service.
- [x] Paid calls: total the `OpenAI chat completion usage` lines by operation, as above. That is the spend check between passes
      that replaced `max_cost_minor_units`.
- [x] Set worker widths, the free-space floor and pause/resume criteria from these numbers.

**Part 5 measured 12-02** (read-only, from the 24 runs dispatched 11-30 09:49 on the clone; HEAD's
`historic-import:video-pass-status --performance --since="2026-11-30 09:49:00"` against the canary database; evidence
`storage/scratch/stagec-part5-20261202/`: `report.txt`, `performance.json`, `price-snapshot.json`).
- **Eligible minutes:** 1,183 source minutes (49 per service, 1.06 GiB); 479 content minutes delivered.
- **Busy time per service, by stage:** ffmpeg 689 s (deep-filter dominates: `extract_sermon` p50 503 s, p95 1,037 s,
  max 1,316 s), whisper 217 s (`transcribe_full_service` p95 248 s, `transcribe_output_edges` p95 382 s), LLM 199 s
  (`detect_service_structure` p95 462 s). At widths ffmpeg 3 / whisper 1 / LLM 1 the three stages are within 15% of one
  another (230, 217, 199 s per service), so none of them is idle waiting for the others.
- **Queue waits (p95):** whisper 2,874 s and structure 1,104 s at the head of the batch, because all 24 were dispatched at once.
  Later steps' waits (talk types 15,682 s, publication candidates 6,907 s) include time held for an answer, so they are not
  capacity figures.
- **Wall time:** the batch ran 09:49–16:17 (6.5 h), including the afternoon's two listening pages. Per-run elapsed
  includes holds, so it does not give a capacity p95; the step p95s above do.
- **CPU:** not recorded. The stage busy times are the only measure (ffmpeg 16,535 s busy over 10,629 s wall = 1.6 of
  3 workers on average).
- **Disk:** the re-run wrote 1.6 GiB of working sources (68 MiB per service). The clone's whole `historic-work` is 10 GiB
  after about 100 runs since 11-19 (about 100 MiB per run, with temp cleanup paused). Memory peak is 2b's 1,234 MiB
  container.
- **Retries:** 6 runs retried. The 3 that failed are the silent sources (37, 540, 545; 11-21 ruling), 3 attempts each.
- **Holds:** 25 on 19 of 24 runs. The operator answered 14 by ear (two pages, 11-30). The rest were re-applied from
  earlier rulings. Operator minutes were not timed. The canary was chosen for hard cases, so this hold rate is an upper
  bound; the held-out set measures the real one.
- **Paid calls: $0.254 for 256 calls, about $0.011 per service, so about $8 for stage D** (rates observed 12-02, snapshot
  v2 `price-snapshot.json`: gpt-6-luna $0.10 / $0.01 / $0.50 per million tokens for input / cached input / output,
  gpt-5.6-luna $0.20 / $0.02 / $1.20, flex 50%). By operation: structure $0.203 (gpt-5.6-luna $0.105; gpt-6-luna $0.041 on
  flex and **$0.058 on the default tier**), song introductions $0.021, talk types $0.016, sermon analysis $0.010, edge
  sentence checks $0.004. **20 of the 50 gpt-6-luna calls fell back from flex to the default tier** (the flex pool was
  full), and those 20 cost more than the 30 that ran on flex. OpenAI's pricing page says Flex "won't be added to new
  models", so a successor model would run at the full rate.
- **Measurement fault:** every run's execution profile records ffmpeg width 1, while the workers ran width 3 (the clone's
  `.env`, 11-30). The dispatching container was booted before that change, and the profile records the dispatcher's
  configuration, not the workers' (memory: workers hold boot-time env). The width table in the report is therefore wrong
  for this batch. The busy times above are not affected.

**Settings for stage D (from these numbers):**
- **Widths:** ffmpeg 3, whisper 1, LLM 1. Projection for the 765 services outside the canary at 49 min each (about 625
  source hours): about 49 h of busy time on the busiest stage (ffmpeg), so about 2–3 days unattended with pipelining,
  plus holds. The held-out set (40 services, 25.9 h) should take about 3 h of machine time.
- **Free-space floor:** pause below 100 GiB free on Staging (404 GiB free on 12-02; stage D needs about 75 GiB while
  cleanup is paused), and below 10 GiB free on the Mac's internal disk (Docker; 17 GiB free on 12-02; binlogs took
  10 GiB in the 12-01 edge pass).
- **Pause when:** a free-space floor is crossed; the same failure or hold reason repeats on 3 runs in a pass (a
  repeatable defect: fix it, then re-run those cases); or the gpt-6-luna default-tier share stays above half over a pass.
  Resume after the cause is fixed, then compare one cut with an unpaused cut (2a's missing comparison).
- **Spend check between passes:** this report with `--usage-log` over the pass window and the 12-02 snapshot (copy it
  next to the stage D evidence). Pause if a pass costs more than twice $0.011 per service.

**Stage D held-out set named 12-02:** 40 services, 25.9 source hours
(`storage/scratch/audio-only-20261118/stage-d/held-out.json`, drawn by `select.py`, seed 20261202, occasions in
`select.out`). Drawn from the 731 services left after removing the canary (24), the two 2c uploads, the 11 recordings
the treatment listening rounds and refit used, and the 23 in the ao4 meter re-score. Spread by year in proportion to the
pool, with at least 2 per year from 2003 to 2013. It includes 2 two-file services, 11 recordings over 2,700 s (the
53-minute class) and 2 under 1,200 s; 22 morning, 18 evening. Each part's sha256 is recorded. Watch 235's faint-hymn start
in these older tapes. The held-out set runs first in stage D, on the frozen revision, and nothing is tuned on it
before that.

**Pass:** §8's content, publication and effort criteria. A repeatable defect is fixed, and its cases are re-run before the
773-recording dispatch (stage D, held-out set first, after the video round under G17).

**Parts 0 (preflight), 2a, 2b and 2c run 11-27** on clone commit `10e74c0ae` (operator go; six migrations applied to the
canary database). Evidence in the clone's `storage/scratch/canary/` (`watch-2c-b.out`, `memory-2b.out`). Parts 3–5 not run.
- **2a pause and resume: passed**, except the comparison with an unpaused cut, which was not made. All ten queues paused
  mid-cut, the cut in flight finished (about 16 minutes), the two following jobs waited, a dry-run dispatch was refused
  as paused and accepted after `resume`, and the waiting jobs then ran.
- **2b memory:** the longest part was 2,579.9 s (run 21027). Under `memory_limit=512M`: PHP peak 131 MiB, `deep-filter`
  peak RSS 1,016 MiB, container anonymous peak 1,234 MiB, 977 s wall. PHP's limit does not cover the denoiser. On the
  1,968 MiB, one-CPU production server this is a risk for weekly processing, not for the local archive run.
- **2c ordinary upload:** the church-service row is created before the ensemble snapshot (runs 21231 and 21232). 21232
  (2003-09-14 morning) cut 2,121.7 s from two parts, both model-treated, −16.4 LUFS, peaks −1.6 and −1.3. It then held
  `sermon_recut_much_shorter` as unassessable: the clone's sermon disk is `historic_staging`, which lacks the published
  file a weekly run would measure. A clone configuration artefact. No ensemble question arose, so "a hold is answerable"
  was not exercised. 2003-09-14 morning and 2008-03-16 evening are now used: leave them out of the held-out set.
- **Defect found (21231, 2008-03-16 evening):** all four draws read a 53-minute sermon and all were rejected for
  exceeding 2,700 s, leaving no question to answer. 137 of 805 recordings from 2003–13 run past 45 minutes (an upper
  bound on affected sermons); 1 of 491 video sermon sections does. **Fixed:** over-long is now the review flag
  `structure_macro_section`, which holds the sermon; only the five-minute floor rejects a draw (`98105f237`). Re-uploaded as
  run 21238 on that commit (21231 withdrawn): four valid draws, composition passed, sermon 94.5–3,299.7 s held with one
  reference question whose evidence is current. Left held, not cut: nothing past confirmation reads the limit.

**241 settled 11-28** (canary run 21036, clone at `e8c1da04d`).
- **Opening heard:** the reading starts at 2899.5 s; nothing is spoken before it. The held start (2894.54) opened with
  room noise.
- **Delivered cut heard, four rulings:** start, join and end clean; the reading stays, though flagged
  `sermon_audio_speech_near_noise` (the flag is not yet confirmed on the run). Parts 2899.5–2999.30 and 3025.26–3675.43,
  750 s, both model-treated, quarantined, unpublished
  (https://claude.ai/artifact/9vnpU9UT4ueWfTcdnbjLSM).
- **Defect fixed (`e8c1da04d`):** the edge export and answer commands planned the stored section bounds while extraction
  runs the reading on to the sermon, so the answer's key differed: reported applied, then asked again.
- **Defect fixed 11-28: a retry could drop a join split silently.** The 11-22 join check lacked the evidence identity
  required since 11-25, so the planner ignored it; a retry restarts at extraction and did not re-measure. The plan kept
  26 s of dead air and asked nothing. `historic-import:prepare-output-edges 21036` restored the split before 241's resume.
  Extraction now measures any touching join with no current check before it plans
  (`PrepareOutputEdgeEvidence::renewJoinCheck`); a failure is recorded and holds nothing (D2).
  `RecordDeferredCorpusRerunMedia` records its comparison plan without this, and cuts nothing.
- **Seen, not checked:** the completed run's `manual_review` metadata still reads `required` from the failed retry.

**128 looked at 11-28** (canary run 21029, read-only, today's code).
- **Disputes left unanswered:** the booklet invitation (3252.35–3326.51) and the closing hymn instructions
  (3351.07–3392.83) affect no output. They only refuse a retry of this run. Not recomposed under today's rules.
- **Both Amens heard** (https://claude.ai/artifact/1UKxxdrfyq8kWQrzEdXegq): the reading's is whole ending at 1510.70, the
  sermon's at 3250.40. Nothing was recorded on the run.
- **Reading end:** today's code holds it (`spoken_end_thought_unresolved`, 1510.31), so nothing would be cut clipped.
- **Sermon end cut clipped at 3249.74, asking nothing: left as a single case, 11-28.** The section ends 0.04 s after its
  last cue ("Amen", to 3249.7) and the next cue is 2.7 s on, so the end gets no word placement, and no rule reads the
  sound there, which is still up. **No rule change.**
  - Ends the planner never placed: 27 of 657 on local video (4%, 5 of them final), 10 of 29 on the canary (7 final).
    About half the video figures are stored plans.
  - Heard: the five unheard final ends with sound at the cut are all whole
    (https://claude.ai/artifact/VWBXmNfGhVPTzbtFYAUTQR). With 241 (whole) and 128 (clipped), 1 of 7 heard is clipped.
  - Loudness alone cannot detect a clipped word: placed ends carry sound past the cut more often than unplaced ones.
  - Replays: `storage/scratch/endsound-20261128/`.

**235 edges heard 11-28** (canary run 20957, https://claude.ai/artifact/F8gNWwHqfDB2EQxHQNzoMJ), closing `s235-edge`.
- **End:** right, at 3918.56.
- **Start: wrong.** The sermon should start at 2166.4, not 2134.92. Today's cut opens on "Now we're going to sing a
  hymn at the stage", then about 28 s of near silence (the hymn is not on the tape), then the passage announcement.
  The unsectioned stretch before the reading is taken whole because it names the passage
  (`readingIntroduction`), against K22: a sentence that only arranges what happens next is left out.
  - **Left as a single known case, operator, 11-28; no rule.** The gap is partly a very faint recording of a hymn and
    partly silence, so it may be hard to detect, and a rule fitted to one example could cut a faint reader. Watch for it
    in the held-out set (older tapes). Nothing was recorded on the canary run.
  - Measured, 453 local and 21 canary sermons: 49 have a quiet of 10 s or more starting in the first 90 s, mostly after
    the passage announcement. Of 24 cuts with an unsectioned introduction, two have one near the start (235 and run
    1352, whose announcement precedes it). Replay: `storage/scratch/introgap-20261128/`.

**511 ruled 11-28** (canary run 21040): the children's talk on Jonah, about 793–2035 s, is this recording's sermon (the
archive entry's title, series *Family Service*). The "unintelligible remainder" is digital silence from 2231.6 s to the
end, not speech. Not yet applied on the run.
- **"No sermon" answer built 11-28** (`ConfirmNoSermon`): a composition held with no sermon section (516, 518) had
  nothing to answer, since only the structure model could assert absence. The service's admin page now offers it with an
  explanation; it records the absence, confirms the service where no occasion is proposed, and resumes the run, which
  ends on the existing no-sermon path. Not covered: 498, which failed validation with no sections. Not applied to any
  canary run; Dusk not run.

**11-29: bump made, stage C part 3 prepared, order changed** (main `56f392908`; nothing processed).
- **Version 17** (`7c11c5e35`), the one bump of §15.2. It makes every banked edge decode, song-end stem and join check
  stale on main and the clone alike (§15.2 note), so the video plan's pre-freeze edge pass covers all 450 members.
- **Defect fixed, same commit: a completed run could still read `manual_review.status = required`** (21036, 21240:
  re-cut by re-extraction, never confirmed). `MediaProcessingRunTransitionService::markAsCompleted` now closes such a
  review as `resolved` by `completion`, keeping its reason; a confirmed review is untouched. Every reader that decides
  anything also checks `failed`/`manual_review_required`, so no output or count changed; the flag misled queries.
  Tests red first (`MediaProcessingRunTransitionServiceTest`). Full suite 12,523 green, PHPStan 0, Pint clean.
- **Defect fixed (`56f392908`): Finder files moved the code revision.** `CodeRevision` hashed `.DS_Store` (and would
  hash `._*`), the only difference between main and the clone on 11-19 and 11-29; a folder opened in Finder mid-round
  would have moved the frozen revision and stranded dispatch and evidence checks. They are now skipped; an untracked
  code file still counts (`CodeRevisionTest::finder_metadata_does_not_change_the_revision`, red first).
- **Prepared on the clone, not run** (`storage/scratch/canary/stagec-20261129/`, README in order): `withdraw.php` (dry
  by default; the dry run names the 24 runs), `occasions.txt` for the dispatcher, `rulings-before-rerun.json` (every
  answer on the current runs by archive sermon id, to match to the new runs' questions by content; answers held only
  in this plan are listed in the README: 493 absent, 511 Jonah talk = sermon, 516/518 no sermon, 514 partial), and
  `check.php`, the ground truth above as an automatic check (start passes in [t−1.5, t+0.8], end in [t−0.8, t+2.0],
  K22 openings either way). **Baseline on the 11-20/21 runs:** misses only where expected: 38's start and end, 216's
  end (hymn introductions), 154's end (owed a listen), 235's start and 128's end (single cases), 540's start, 511 not
  cut, and 0 song sections on every two-side service.
- **Blocked:** the Staging drive was unplugged on 11-29; the clone's disks and main's `historic-work` are on it. When it
  is back, check Docker sees the owner-only folders before restarting workers (README step 0).
- **Order changed (operator, 11-29): stage C part 3 before the edge pass** (§15.3 item 1). Then parts 4–5, then the
  video plan's W13.

**11-30: part 3 attempt of 11-29 treated as a rehearsal; three faults fixed.** All 24 re-dispatched runs stopped
(15 at review holds waiting for answers, as designed). The rest exposed three faults:
- **`retire-run` could not release a run that re-cut an archive row.** It deletes the run's sermon row, which for an
  audio-only run is the archive's own incumbent, so on 11-29 the 16 completed runs were released by hand
  (`superseded_at`, `dedup_key = null`) and the rows restored from main by hand. Each hand step then met another guard:
  six runs recorded the old run's quarantine cut as the incumbent at dispatch ("published recording could not be
  measured"), and 235's transfer refused `transcripts/sermon_235.md`, still on quarantine from the old run. **Fixed:**
  the dispatcher records every bound row as it stood (`bound_rows_before_run`, raw columns; local only, not in the
  export allowlist) and refuses a bound row still quarantined under an operation ("retire the run that produced it");
  `retire-run` restores such a row from that record and moves only the files the run put on it, under
  `superseded/{operation}/{sermon}/{run}/`. It refuses a bound row with no record, a released re-cut, and a run whose
  sections published another bound row. Tests red first (`RetireHistoricRunCommandTest`,
  `HistoricAudioServiceDispatcherTest`).
- **The 300 s sermon floor rejected true partial sermons.** 514: three draws said reading 0–137 s, sermon to 300 s,
  and the recording holds no sound from 310.6 s to the end; all three were rejected and the one kept ran the sermon
  through 1,900 s of silence. The same on **535** (two true draws of 54 s rejected; the two that passed ran into
  silence from 191.8 s) and **498** (all four draws, 133 s, rejected: "fewer than two validated draws"). **Fixed:** the
  floor does not reject a sermon after which nothing was recorded: no cue starts after it and the recording ends or its
  remainder is a `window_holds_no_sound` window (`ValidationContext::recordingHoldsNoSoundAfter`; the windows now
  travel in the ensemble's context snapshot). A short sermon followed by speech, or by a window unread for another
  reason, is still rejected. **Consequence to check on the re-run:** 498 (ruled partial 11-21, nothing published) and
  535 now reach a short partial cut, as 514 did.
- **Sermon analysis degraded on a reply that was not JSON** (235 on 11-29; main once on 11-03). It was the only model
  call without `response_format`; a malformed reply is not retried by design, so the run continued on fallback
  analysis. **Fixed:** the request asks for `json_object`.
Full suite 12,535 green, PHPStan 0, Pint clean. Clone reset and re-dispatch: clone README "11-30".
- **A re-cut archive row was public while naming files not on its disk.** Sermon creation wrote the run's staging
  paths onto a bound row but left it `published` with no disk until promotion; a run that failed between the two left
  it that way (37, 540, 545 on 11-20; 235 on 11-29). **Fixed:** the write that gives the row the run's media also gives
  it the run's custody (quarantined, the run's disk, the operation), as a row the run creates already gets. Holding
  the local row is the route B06–B08 accepted; production changes only by release. Test red first
  (`SermonCreationServiceTest`, replaced and enriched). Full suite 12,537 green. The canary re-run dispatched earlier on
  11-30 was stopped before any run reached sermon creation and re-dispatched on this revision.


**11-30 evening: stage C part 3 settled.** Of the 24: 19 completed; 37, 540 and 545 failed at the transcript guard as
ruled 11-21 (source audio largely missing; rows partial, not retried); 498 held on purpose (no sermon, ruled 11-21,
confirmed 11-30; `ConfirmNoSermon` is not offered while a sermon section exists). Holds were answered on three listening
pages (clone README §4). `check.php`: 12 misses against the ground truth, 10 explained (today's answers, E24, known
cases) and two heard: 321 right; 163's closing Amen clipped. Four fixes, each test-first, full suite green:
- `e2130dab7`: a composition review may add the `other` section running straight into the sermon's reading as its
  introduction (216's visiting preacher). A voice-matched K18 was measured and dropped: ECAPA scored 216's introduction
  0.65–0.81 against its sermon and a leader's handover 0.71–0.72 (`storage/scratch/k18-widen-20261130/`).
- `e31c62291`: a composition review may keep the prayer directly before the sermon that amended D1 already selects; the
  review guard refused it.
- `af34181d7`: spoken edges are placed among speech only. 163's edge decode wrote "*sad music*" over the Amen, read as
  the words "sad" and "music*", which left no pause after it. Song edges still read "*music*" (1272's ruled fade
  depends on it). 397 of 45,059 banked edge windows hold such descriptions. 163's file was left as cut (operator); its
  end edge (3457.2) is recorded for the next re-cut.

**Open for the G7 review (11-30, no code):**
- **A. Reference-only disputes.** 4 of 13 holding questions had identical spans and differed in reference (128 "John
  14:1-6"/"John 14"; 537 "Ephesians 2:1-6"/none; 540's reading "Exodus 10:23-26"/none; 241 "John 1:1-14"/none). Not
  holding on equal spans alone would override F08 (`sermon_references_that_change_reading_membership_disagree`): 241's
  lessons and possibly 128 and 540 pair a different reading. The F08-faithful rule: a reference disagreement holds only
  when the alternatives give different reading membership against the readings in the service (clears 537, maybe 128).
- **B. The re-cut gate is stricter than the run gate.** `EnsembleReviewGate::projectionRefusal` refuses on any section
  flagged `ensemble_disagrees` and on `sections_synced: false`, including quiet disputes `requiresReview` lets through:
  163 ran, but cannot be re-cut. Aligning them needs the planned spans inside the gate (the resolver depends on the gate).
- **C. A spoken end with no spoken words ignores the sound.** It takes the cue end: 163's Amen peaks at 3456.9
  (−25.7 dB) and fades by 3457.2, so the cue end 3456.95 is mid-word. Measured 11-30: none of the canary's 21 final
  sermon ends; main unmeasurable until the edge pass refreshes its evidence (453 of 456 plans stale), so the count is
  added to the edge-pass handoff (`storage/scratch/edge-pass-20261129/README.md`). No rule before that count.
- D (514's re-cut waiver labelled `archive_binding`) dropped: cosmetic.

**12-02: A and B built (operator: build both before the freeze).** Measurements in `storage/scratch/g7-decision-20261201/`.
- **A.** The canary's rulings show the pattern: 537, 540 and 241 differed only in whether a draw cited the passage, and the
  operator chose the cited one each time; 128 ("John 14:1-6"/"John 14") changes membership against John 13:36-14:10 and
  still asks. Rule: draws that cite nothing join the one variant that does (`withUncitedVariantsMerged`); with two or
  more citing variants the question stands. The section's shape (edges, confidence, flags, notes, link and overlap
  votes) comes from the variant that would have won alone, so the merge changes votes and citation only: the first
  build let 1268's merged votes win an overlap trim and moved §4736's ruled end 2.6 s (2338.9 → 2341.5). Replay of
  the 450 video members against `18c94eca2`: 16 compositions differ, open questions 115 → 113 (1315, 1363), seven
  sections gain the cited passage, no edge moves except 960's sermon end by 0.01 s (its answered question merged away).
- **B.** `EnsembleReviewGate::projectionRefusal` no longer refuses on a section flagged by an open question. The flag
  check (10-03) stood in for "answers not in the sections", which the projection stamp and `sections_synced` now
  check directly; an open question is held by the run's own gates (`ExtractSermon` with the plan's spans, publication
  candidates by the flag). On main it affected 945 and 18430 only.

**12-01: 450-run edge pass done on main; the moved edges traced.** All 450 members prepared once, 0 failures
(`storage/scratch/edge-pass-20261129/pass-*.log`). Replay: 1,263 of 1,266 rulings plannable (890/893/894, non-members,
refused). C closed: 0 `no_words_whole_cue` final sermon ends of 446. 38 rulings met on 11-28 and miss now, all from
rules first applied now that edge decodes are banked (J2/J3 starts, song-end onset); their A/B page is still owed.
The largest moves (`trace/FINDINGS-composition-trace.md`) are not composition changes — live sections equal the fixtures:
- **K16 re-drawn by the bump.** Its identity carries `media_processing.version`, so 16→17 re-asked all 445 questions:
  419 ends within 1 s, 23 moved >1 s, 19 tie flips (`trace/k16all.json`).
- **An untied K16 end left inside a sentence** now steps back to the last sentence end the decode heard (this commit,
  test-first). Of 448 sermon plans it moves one: 1184 ("…in everyday life." instead of "…pray for a moment and then").
  Tied answers are untouched: their line runs on into the introduction K16 keeps.
- **Song-change dips (1237, 1267, 1307) no longer fire** because RT4's clean transcript switches off
  `transcriptBreaksDown`, while the song sections are still placed from the old transcript (RT5 deferred to the round,
  R22). No code change: the round re-detects them.
- Listening page for six older rulings beaten (1063, 1323, 1001, 1044 ends; 1101, 1053 starts):
  https://claude.ai/artifact/8jqzJwAoaZwnBx7CQtpTMh (`storage/scratch/edge-pass-20261129/listening-20261201/`).
- **Page answered 12-01** (`e45b5fd73`): 1063, 1323, 1001, 1044 ends and 1053's start "either"; 1101's start A (its
  October cut). 1101 traced: the recording opens inside the leader's "here, Hosea and chapter 8.", and the start
  anchored on that line's first word. Operator: the first word is halfway through a sentence; skip the transcript's
  sentence, not the decode's "here.", unless it is the reading's only announcement (K19). A start at the recording's
  opening now skips the sentence its first line opens inside, keeping an announcement whose book the next sentence
  does not name again. Of 857 opening outputs, 15 runs move (1046, 1054, 1063, 1094, 1101, 1105, 1110, 1113, 1114,
  1139, 1147, 1159, 1166, 1173, 1179); 999, 1058, 1065, 1201 and others keep their only announcement. 1063 moves only
  0.74→0.57: J2 hears a pause before its opening words. 1046's end fixture takes its new start as a `live_revision`.
  Refined the same day (operator): where the clipped sentence is the reading's only announcement, it opens on its last
  comma clause if that is the bare reference ("to 2 Chronicles, 2 Chronicles chapter 30." → "2 Chronicles chapter
  30."); otherwise it stays whole. Moves only 1157 (0 → 1.47) of 857.
- **J2/J3 page answered 12-01** (https://claude.ai/artifact/XmARng1PzCZfikQzZqMdcx; 20 of the 31 distinct regression
  edges, the other 11 moved across silence only): B 6, either 5, A 6, neither 3. Faults traced and fixed test-first:
  J2 walked back by pauses in lead-ins decoded without punctuation (1268's congregation Amen, 1229 11 s into a prayer,
  1060's "this | morning") — the transcript's punctuation now keeps a start between sentences, still waiting out an
  Amen's quiet (F4); J2 walked back from inside a stop the decoder stretched over silence (939) — a start inside a
  sentence's last word moves on to the next sentence where the transcript line ends within 0.5 s (1198, ruled at
  "Good evening", has 1.2 s to run and keeps going back); J3 placed starts from decodes that stacked every word after
  a smeared first word at one instant (1233, 1328, 967) — such a decode no longer places a start. Across all spoken
  starts 221 move: every ruled one that moves is better (14), none worse. Unbanked: 1364 (opening not audible, so its
  first cut stands: second page https://claude.ai/artifact/Kk98BTSbQsAUZH7uBo4rkY) and 1304's song end, heard "either"
  before the leader's "Do" with a 1 s fade or at today's cut with 1.5 s: the transcript puts "Do you please sit down?"
  inside the song section, so the split-line guard (WP19 R4) never sees it — open.
- **1304 song end fixed 12-01.** The line guard already found a line the cut falls inside, wherever the transcript
  puts it; it ran only on ends the tail onset placed. 1304's end took the agreed-speech route (E29 outro silence at
  1321.77, inside "please"), so it never ran. The guard now runs on every song end the tail onset does not place: moved,
  the song ends 0.3 s before the line's first word, drops the outro reading, fades over 1.5 s, and still keeps a last
  sung word. Across all 1,285 member song ends 25 move, all earlier (`storage/scratch/song-end-guard-20261201/`).
  Heard on https://claude.ai/artifact/9iXGGijUQBjav4qi9bFQpw (nine: the four that moved away from a ruling, 1219 ruled
  earlier, the four largest moves): new better 4 (1304 → 1320.1, 1219 −4.0 s, 1242 −3.2 s, 18426 −8.7 s), either 5,
  worse 0. Banked as `song-end-line-listening-20261201`.


## 2026-12-31 — CBC drive source-recovery handoff

The newly discovered old church backup (`/Volumes/CBC drive/CBC Audio`, NTFS read-only on the Mac) must be reconciled
with the existing source census **before** stage D. This changes the input inventory, not the weekly processing rules,
and does not lift the G21 deferral.

### Evidence and limits

- Inventory: 918 MP3s and 772 WAVs (1,690 files, approximately 214.6 GiB in total).
- All 808 existing archive MP3 SHA-256 digests matched files on the drive. Those exact duplicates need not be ingested
  again. There are 110 additional MP3 hashes; 70 match 70 date/service occasions absent from the 808-row census
  (42 in 2010, 13 in 2008, 9 in 2007, 4 in 2006, one each in 2004 and 2005). Their headers are readable and
  durations total 49.19 hours (20.5–75.2 minutes). One is explicitly named `125b - FAULTY.mp3`; hold it for review.
- Of the other 40 MP3s, 16 match existing tape codes (possible alternative digitisation), 13 match existing occasions
  with a different tape/continuation code, and 11 are undated or nonstandard material, including special events.
  Do not silently treat these as duplicates or sermons.
- 55 of the 70 candidate occasions have 56 corresponding WAVs (44.1 kHz, 16-bit PCM). Fifteen WAV versions run
  more than 30 seconds longer than the MP3; for example `267b.wav` runs about 70.7 minutes versus 32.9 minutes.
  This is a promising source of additional service material, not proof of completeness or superior audio.
- Initial preservation set: 70 MP3s (~2.62 GiB) plus 56 WAVs (~17.75 GiB), ~20.37 GiB. Keep the original drive intact;
  the other WAVs may be useful as alternative masters even for the existing 808 files.

Evidence (local scratch, not a published catalogue): `storage/scratch/source-audit-20261230/cbc-audio-mp3-hash-audit.json`,
`cbc-unmatched-mp3-review.json`, `cbc-unmatched-audio-review-20261231.csv`; cross-referenced against
`storage/scratch/TapeIndex.csv` and `q6q7-20261118/all808.jsonl`. The counts are based on hashes, tape-code/occasion
matching and ffprobe, not listening or full decode. No new audio has been imported.

### Recovery and acceptance

1. Preserve the candidate sources in a separate recovery area with original relative paths, byte counts and SHA-256
   receipts; verify the copied bytes against the original. Retain the old disk and all originals (including unmatched
   WAVs) until the source catalogue and copies are independently verified. Do not reformat the drive.
2. Reconcile the 70 absent occasions against the live/production sermon census and tape index, checking dates,
   service, titles, preachers, continuations and distinct talks. Investigate the other 40 with the identity rules in
   §4.1 and Q7; keep ambiguous matches on hold. This is not a claim that 70 new sermons are ready.
3. For each available lossless master, compare the WAV and corresponding MP3 by decoded duration, silence/dropouts,
   audio quality and aligned speech/service contents. Prefer the original PCM only when it preserves at least the
   usable coverage and quality of the incumbent; recover extra usable sections where present. Record any joins,
   alternative transfers, source hashes and the selected source in the manifest. Check the explicitly faulty tape.
4. Update the held-out selection and total source census before the separate deferred audio-only operation. Re-run
   §15.3's held-out acceptance with examples of a newly recovered occasion, a longer lossless master, a continuation
   and a faulty source; use the current weekly pipeline, not special historic processing rules.
5. Prepare a reviewable manifest of genuinely new services, improved alternatives, unchanged incumbents and held
   cases; retain the current public audio. No processing dispatch, production import or publication until the
   existing review/release gates and operator approval are satisfied.
