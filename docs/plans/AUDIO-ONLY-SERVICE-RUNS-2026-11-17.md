# Audio-Only Service Runs for the 2003–2013 Recordings

**Date:** 2026-11-17 · **Revised:** 2026-11-18, after a critical review (§10)
**Status:** In build. B01–B11 built 11-18 (§11.5); the rest is planned in §12 for the next session.
Q1–Q4, Q6, Q7 settled; Q5 replaced by an automatic per-part choice (§12.3, operator to confirm the
recommended option). Nothing processed, exported or released.
**Origin:** Operator, 2026-11-17, after the speaker-library listening (video plan W12 step 4): "the much
older 'sermons' might benefit from being put through the whole pipeline, as some of these appear to be
whole services. Also audio quality is sometimes poor and could be improved."
**Related:** [video plan](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md) W12 ·
[decisions register](HISTORIC-IMPORT-DECISIONS-2026-09-03.md) ·
[silent-source exclusion](SILENT-SOURCE-EXCLUSION-AND-ALERT-VISIBILITY-2026-09-01.md) ·
[music and silence detection](MUSIC-AND-SILENCE-DETECTION-2026-09-25.md) ·
[PROD-ACTIONS](PROD-ACTIONS-PENDING.md) item 8

## 1. Goal

Put every 2003–2013 audio recording (Q1) through the service pipeline the weekly livestream uses, as an
**audio-only service run**, so that each one gets: its sermon cut on the preacher's own words; pre- and
post-service chatter and silence trimmed; songs, readings and other talks as sections, songs published as
audio clips (Q2); `partial_recording` set where the recording stops short (R1); a record kept where there
is no usable recording (R2); the published speech treatment, with `deep-filter` as its denoiser (Q4); and a
full-service transcript. Already-public sermons are re-cut in place (Q3).

**No historic-only behaviour.** Everything except the selection and release tooling (§4.11) must be what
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
together. Historic readiness demands main video and transcript, and a thumbnail for a video-less sermon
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

**4.11 Historic tooling (allowed under G2; must stay out of weekly behaviour).** The 808-row manifest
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

## 12. Remaining work (written 11-18; to be implemented in a later session)

### 12.1 Where things stand

Built and committed, full suite green after each: B01–B05 (`babbcf891`), B06–B08 lean and B07
(`2fd27dec2`), B09–B11 (`00bc192cd`); plan records `710a4bd27`, `122b56ece`, `b4e807e02`. An audio-only
whole-service run can today be cut (sermon, talks, songs) and published locally as MP3s, but nothing
creates one yet: the intake (B18) is deliberately last. Not yet done from stage A: **A3, the canary's
ground truth** (§8), and the operator's confirmation of §12.3.

Evidence lives in `storage/scratch/audio-only-20261118/` (gitignored): `ao1/` manifest and bindings,
`ao2/` design pass, `ao4/` meter re-score, `round3/` clips, answers (`answers/rulings/`), windowed
transcripts (`asr10/`, `window-words.json`) and the hum scan (`hum.py`). The schema dump is rebuilt from
the committed dump plus pending migrations, never from the dev database.

### 12.2 Packages, in order

Each: failing test first, focused tests, pint, PHPStan 0, full suite, one commit. Every migration rebuilds
the schema dump. The normal-output contract test names any new column that must be classified.

1. **B12, chains and readiness.** In `ProcessingPipelineBuilder`, leave `AssessSermonVideoQuality` and
   frame `GenerateThumbnail` out of every chain (initial, post-review, re-extract, adopted) when
   `RequiredMediaOutputs::requiresMainVideo()` is false; give a whole-service audio run its own
   `processingPipelineProfile()` (`service_audio`) and the livestream service chain; derive
   `ProcessingPhaseRegistry` offsets from the run's actual job classes. `HistoricProcessingResultReadinessService`:
   a main sermon cut as audio needs `audio_file_path` and its transcript, not video or thumbnail (the
   thumbnail rule in §11.1 is to be confirmed); a published audio song needs its clip of that kind; add a
   per-output selection so a song can be released while its sermon is held (G12). `IdentifySpeaker`: a
   whole-service audio run embeds the sermon cut, not the whole file. Check `CreateSermonTranscriptFromService`
   with no video.
2. **B13, portable bundles.** Carry `service_source` and `source_capabilities` through the metadata
   serializer; audio-only main and section roles with size and sha256; `HistoricAssetPromotion` and release
   relocation for a sermon with audio and no video; the sermon-promotion bundle family too; a round trip of
   a whole audio-only run (export, import, readiness twice).
3. **B14, release, redirects, rollback.** A `sermon_redirects` table owned by the release: the 16
   absorbed second parts (`ao1/identity-bindings.json`) redirect their dated URL to the surviving sermon,
   their feed item is withdrawn, both undone by rollback; clip kind and MIME inside the signed membership.
   Q3a (PROD-ACTIONS item 8, every production media file archived and verified) gates the first
   production change; no production access in this package.
4. **B15, R1.** Tail measurement on the original axis (§11.1), proposal of `partial_recording` only with
   corroborated lost sermon, `sermons.recording_metadata`. Fixtures shaped like 498, 511, 514, 516, 518,
   535 (lost endings) and 493, 537, 540, 545 (dropouts with sound returning).
5. **B16, R2** and **B17, feed availability**, as §11.1.
6. **B18, intake connected.** `processing_intent` on the API (`ProcessMediaRequest`) and the upload form;
   probe and `putSourceCapabilities()` at intake; ordered multi-file upload assembled by
   `ServiceSourceAssembler` into the run's working source with `putServiceSourceMap()`; intent and ordered
   membership in the dedup key; audit the 23 remaining literal livestream checks
   (`grep -rn "MediaType::Livestream" app`). Historic tooling only: an adapter that reads the 808-row
   manifest, binds each run to its sermon (`sermon_id`) and records the incumbent's measured duration and
   sha256 as `processing_metadata.incumbent_recording` for the shortening hold.
7. **B19, upload, review and presentation.** The whole-service option on the upload form; the candidate
   review panel plays an audio song's own MP3; "No recording is available" wherever R2 shows a sermon
   without media. Frontend skill applies; no Dusk under this programme.
8. **B20–B22, the speech treatment**, as §12.3, then the pinned `deep-filter` binary in the root
   `Dockerfile` and `docker/8.4/Dockerfile` (x86_64 musl artifact, its own checksum, licences, image
   digest, timing on the worker architecture).

Then stage C (§8) on a frozen clone.

### 12.3 The speech treatment, chosen per part by measurement

The operator's direction (11-18): settings differ by microphone, and the choice should be automatable,
both hum and overcorrection. Treatment is already decided per item (reading, sermon, prayer each its own
part, §11.5); a microphone change inside one item is not yet a part boundary and is left to the canary to
show whether it is needed.

For each speech part, on the untreated sound:

1. **Measure** raw loudness and the pause level (existing pipeline meter), and **hum**: the spectral peak
   at 50 Hz and each harmonic to 200 Hz against the median of its neighbours (±4–12 Hz). Measured on round
   3: clean recordings 6–10 dB at every harmonic (spectral noise); 2003–06 tapes 20–72 dB at 50 Hz;
   weekly 1066 50/28/26 dB; 1063 22/16/15; 60 Hz never stands out.
2. **Remove hum** with a notch at each harmonic at least **20 dB** above its neighbours (the existing
   `hum_hz` filter, made per harmonic), first, before any denoiser; measure again to confirm it is gone.
3. **Choose the denoiser**: `deep-filter -D` after the working gain when the pause level is above
   **−25 dB** by the pipeline meter; today's `afftdn` tiers otherwise. On round 3 this agrees with 13 of
   the operator's 18 answers; the five it misses were close calls, none a version the operator called
   harmful.
4. **Guard against overcorrection**: transcribe six 11 s windows across the part (placed on speech from
   the full-service transcript) in the chosen version and in untreated and today's versions, and compare
   each window's word count with the best of them. If any window falls below **0.6** the choice falls back
   (model → today → untreated) and the report says why. Measured on round 3: the worst window was 0.00 for
   exactly the two versions the operator heard as inaudible (1063's reading, 1066) and at least 0.84 for
   every other version of every recording. Windows, not whole clips: long-form transcription skipped
   3.5–30 s of 55's model version. Locally this uses the local Whisper; on production (R13) the OpenAI
   provider, about a minute of audio per version per part, to be costed at the canary.
5. **Record** every measurement, the choice and any fallback in the part's treatment report; the
   thresholds (20 dB, −25 dB, 0.6, window count) are config values bound into the processing signature,
   not switches.

Order is part of the rule: hum notch, then working gain, then the denoiser, then measurement and
normalisation. Test 1066 and 1063 notch-first: if the model keeps their speech once the hum is gone, the
fallback is needed less often. Validation before activation: rerun the round-3 set through the built
selection and compare with the answers (expect the 13 agreements and no harmful version chosen).

**Recommended (operator to confirm):** this rule with the guard and no new dependency. The alternative,
an automatic speech-quality model to choose between audible versions, is a new dependency and would need
its own listening check.

### 12.4 Owed by the operator

- Confirm §12.3 (or choose the quality-score alternative).
- Calibrate the shortening hold (120 s and 10 %) on ruled examples, once A3 gives some.
- Confirm that audio-only and no-recording sermons take no generated thumbnail (§11.1).
- Q3a: the production media archive (PROD-ACTIONS item 8), before the first production change.
