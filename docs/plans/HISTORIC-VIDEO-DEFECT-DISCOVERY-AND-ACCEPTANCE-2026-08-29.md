# Historic Video Defect Discovery and Acceptance Plan

**29 December 2026 · Acceptance remains open.** The [shared planner checks](OUTPUT-EDGE-EVIDENCE-2026-12-25.md#checking-later-corrections--1564)
and [song repair](SONG-ENDINGS-2026-12-28.md) are development evidence. They do not lift the batch hold.

**30 December 2026.** For the big re-cut, start at [§4.9 part 9](#9-the-big-re-cut-planned-again-2026-12-30).

**27 December 2026.** Start at [§4.9 part 8](#8-trial-of-six-and-decision-audit-2026-12-27).
The local trial finished. One sermon passed automatically. Listening and batch approval remain open.
[#1554](https://github.com/GarethClarridge/crockenhill/issues/1554) tracks the replay without hand decisions (G33). These six are separate from the production release below.

**21 December 2026.** The local processing round closed on 9 December. Six automatic evening
services are now published on production. Exact audit passed 6/6. Keep 703 out pending real
review. The observation passed on 22 December and the deployment hold is lifted. For closeout and publication see
[programme §0.4](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md#04-getting-production-complete-the-map-2026-10-16) and §4.0 below.
Only named repairs remain in scope. Earlier pre-freeze instructions are historical.
Weekly processing remains paused. No release is authorised.

**20 December replay.** Programme §0.4 supersedes W10’s counts. The matched catalogue
rehearsal found 433 planned and 17 recording-only video services, 142 combined projection
conflicts and 25 video evidence holds. On 21 December six recording-only services passed automatic
apply, exact audit and unchanged replay on the copy. Eleven remain held. For service 588
the operator judged the hymn probably sung, with its position unknown. The 29 March 2026 morning
manual replay passed on a separate copy using only the six recorded items. See programme §0.4 for the transfer hash and
incumbent publication findings.

**Weekly runs on production with the OpenAI Whisper API (operator 11-16, R13)**, so the checklist
now also proves the rules on that backend (rows 9–15). Since 11-20 (R21) the production
backend's measurement runs after the round, on whisper-1's replacement, before the weekly take-over.
**OpenAI retires both production transcription models on 2027-02-26.** See
[the production transcription migration](#production-transcription-migration-planned-2026-11-19) in §4.2.

**State 11-29:** the one `MediaProcessingVersion` bump is made (17, `7c11c5e35`), which makes every banked edge
decode stale, so the pre-freeze edge pass now covers all 450 round members. **Order before the freeze (11-29):**
archive canary re-run (W18, stage C part 3) → edge pass on the 450 → replay and inventory → W13 → freeze. W8 is closed.

**State 12-02:** stage C part 3 done (11-30); the edge pass on all 450 done (12-01, 0 failures); its replay traced and
every listening page of 12-01 banked (last cut-changing commit `18c94eca2`). G7 findings A and B built 12-02 (audio
plan, 11-30 G7 notes). W18 stage C part 5 (capacity) and the stage D held-out set were done 12-02 (audio plan §15.5).
Still before the freeze: W18 part 4 (release rehearsal, on a clone moved to HEAD, because the export, release-hold
and retirement code changed 12-02); W10's server visit (rows 6, 15, 16); then W13 on the candidate: push, CI green,
the guarded replay again (it covers every cut-changing commit since the 12-01 replay at `4e5881ab3`, including
12-02's `5c743c410` and Codex's `557683ee0` final-word guard, `eaff69c7b` reading boundaries and `818e0ed9e`
short-sermon silence; for the last, check 514, 535 and 498), inventory, K21 recount, freeze record.

**State 12-03:** W18 part 4 passed in the isolated audio rehearsal. W10's live capture and
binding inventory are complete. After both source lanes, both video samples passed quarantined
apply, exact audit and replay on the restored production copy. October required one verified song
alias on both isolated copies. Catalogue parity and the combined evidence review remain open
before the freeze. Details are under W10 below.

**State 12-04:** W13 is done up to a draft freeze record; **next is the local preflight (runbook §6), then dispatch
on the operator's go-ahead.** The candidate is `529f768f4` (pushed, CI green: Deploy 47351279430, CodeQL
47351279434). It carries three cut changes, each heard: songs end before spoken words over their closing music
(`5e4a87c54`, 23 ends heard); untranscribed speech is not added to a song (register E33, 1277 §3475); a recording
that opens mid-sentence keeps its fragment out of a recovered opening (six readings). The guarded 450-run replay on
it passed (`storage/scratch/guarded-replay-final2-20261204/`): 449 rows clean; 1045 hit a MySQL lock-wait timeout,
was replayed alone and passed. Against the 8f10d3f99 replay, only those six readings and their sermons changed.
Inventory and K21 recount done (K21 identical to 12-03). Local commits since, unpushed and outside `CodeRevision`
(5dab7345… unchanged): `568f80e83` and `a188ba653` bank nine rulings from two pages (all six "Old Ruling Misses"
either; "Standing Cut Misses": 997's sermon end keeps the Amen, 980 and 1196 either); `1813021ba` guards
`scripts/ruled-endings/capture.php` like the replay and moves the open-defect fixtures (8 now checked; 1233's start
gets its own; five on re-detect runs stay open). Draft freeze record:
`storage/scratch/release-candidate-20261204/freeze-record-draft.json` (newest ruling per edge: 276 of 1,293 ruled
edges miss, none for the operator; 210 are on re-detect runs, the rest held, preacher-held, or 1233's open defect;
`misses-explained.json`). Video 450 (re-detect 251), audio stage D 40 + 727. Post-detection carries: 1154 §3754
(1401.64 or 1407.50), 1219 §2694 (341.605), the 1065/1327 composition approvals (1327's hold at 1628–1870 s), 1108
§1897, 18434, 1068's hymn title. Preflight found (read-only, nothing changed; operator: "not yet"): the round clone
is at `ae5117afd`; main's workers share Redis DB 0 with the round; Sonnics has 28 GiB free (the 11-02 private tar
was 13 GiB); three stale `FetchBibleTextForSermon` jobs sit in DB 4 `queues:default` since about 10-18, which run
once main moves there; the Staging link speed is unmeasured.

**State 12-09 — the last round is finished and closed; start at [§4.8](#48-post-round-review-through-the-routine-review-pages-decided-2026-12-09).**
The final round (snapshot `final-round-20261208t`, clone at `bbd16958c`, 215 dispatched of 450 members) ran
12-08 09:00 → 12-09 03:10: 166 completed, 48 held for review, 1 failed (1332, timing check: audio ends 2050.26 s
against 2055.03 s). Closed 12-09 per runbook §8: queues empty, pause flags cleared, `crockenhill-round` removed
(clone kept), main back on Redis 0/1 with one worker per queue, ffmpeg LaunchAgent on main's script.
`verify-output-generations`: 365 of 366 current; **1305** still serves its pre-11-02 generation (the last of the
ten stale generations; the round did not re-cut its sermon). **Owed:** the post-round private-storage tar
(17 GB; Sonnics has 2.8 GiB free, so the operator chooses a destination). There are no more corpus-wide rounds:
the held runs are answered through the routine review pages (§4.8), and repairs go through single-run routes (§4.6).

**Start here (11-17):** [§4.1f "Work packages to the last round"](#work-packages-to-the-last-round-review-2026-11-17--follow-these-the-text-below-is-the-record)
is the ordered list of everything left (W1–W17), with a done-when for each and the operator
decisions it needs. Everything else in §4 is the record behind it. Where they disagree, the work
packages are current.

This cleanup made no fresh corpus/production census and ran no processing. Detailed execution
history through 11-06 is in the [archived record](../archived-plans/HISTORIC-VIDEO-EXECUTION-RECORD-THROUGH-2026-11-06.md).
Use the current work below; an archived “next”, “owed” or “final round” is not a second backlog.

## 1. Outcome and boundaries

Turn source recordings into clean, complete videos of talks and songs with minimal manual review.
Produce faithful, usable historic outputs through the shared weekly livestream pipeline, then
accept exact artifacts before the programme's separately authorised release. Processing completion,
content acceptance, delivery verification and release authority are distinct.

| Responsibility | Authoritative document |
|---|---|
| Binding operator rulings | [Rulings register](HISTORIC-IMPORT-DECISIONS-2026-09-03.md) |
| Starting, freezing, watching, stopping and closing a local round | [Round runbook](HISTORIC-ROUND-RUNBOOK.md) |
| Output-quality checks, evidence, sampling and agent-first escalation | [Post-round audit](HISTORIC-VIDEO-POST-ROUND-AUDIT-2026-10-22.md) |
| Song measurement units and protocol | [Song acceptance](HISTORIC-SONG-ACCEPTANCE-MEASUREMENT-2026-10-11.md) |
| Production census, cross-source convergence, release and retirement | [Programme](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md) |

Follow those owners rather than copying their procedures here. The audit owns the operator's
2026-10-29 preference for Codex/Claude doing supported checks before escalating residual questions.
Containment is not acceptance; a missing or unassessable check is not a pass.

### 1.1 Outcome review — handoff for Claude (operator agreed 2026-11-06)

The operator accepted the design review with two explicit corrections: **weekly processing stays
paused until historic completion**, and **minimising manual review is a goal**, stronger than merely
keeping the queue manageable. The [rulings register](HISTORIC-IMPORT-DECISIONS-2026-09-03.md) owns
the amended decisions; §4.1c below owns their implementation follow-up.

- G5/R8 are reaffirmed. Do not pursue the rejected proposal for early weekly resumption.
- G7/Q15 replace "the review queue is the point": minimise operator work while measuring complete,
  usable outputs, material omissions and contamination. Escalate consequential residual uncertainty.
- G8 keeps full corpus comparison but requires a reason for repeating model work, rendering or
  listening. Reuse valid evidence; use the audit's bounded stopping rule and E23's soft-miss policy.
- K20 corrects the K17 overgeneralisation. K18's passage-name check is one source of evidence for
  a sermon introduction. The run 1301 omission is fixed in the resolver (§4.1b). The recut and output verification are pending.
- D24 retains the ensemble provisionally and requires source-first checks of unanimous results.
  K21 calls for a measured replacement of consequential middle/earlier-line ending selection.
- E27 sets the overlap priority: substantive speech/complete singing, musical introductions, then
  natural transitions. Incidental overlapping speech can be necessary; a fade cannot isolate it.
- G12 makes each talk/song independently renderable; architecture AM8 owns the orchestration
  follow-up. Unrelated sermon enrichment should not gate song preparation.

**Status:** decisions and planned work only. No processing code, outputs, holds or release status
were changed by this write-up. The §4.1b K19 reach-back was separate work, answered and built
11-06 on its own listening page; this review did not answer it. Preserve specific
rulings under Q13 and test measured changes before adoption. The architecture work retains its
existing sequencing; this review does not make a broad refactor a new prerequisite for the round.

## 2. Completed work and archived evidence

| Recorded closure | Evidence and practical consequence |
|---|---|
| 11-02/03 round | Snapshot `round-20261102a`: 420/423 members and 13/15 imports completed at close; these are historical counts, followed by repairs, not today's acceptance denominator. Host encoder retained at `--jobs 2`. |
| Stuck runs and held compositions | 11-03 repairs covered 1148/1150/1178/1190/1196/18424/18432; 11-04 resolved compositions on 962/1042/1197/1148/1150. All five latter runs completed. New transcript-review items remain below. |
| Deleted clips and re-approvals | All 126 clips deleted by the 10-29 replay were re-cut in the November round. The four previously predicted re-approvals were unnecessary after spans were restored. Do not repeat either old checklist. |
| No-recorded-song class (E26) | Built and applied 11-04: announcement-only candidates no longer make song clips; three pending candidates became `not_applicable`. This does not clear other song holds. |
| Container access and asset audit | 21 host-valid clips became readable after recreating the stale app container. Audit disk/batch resolution was fixed. Fresh-container checks remain in the runbook; the old “1,507 lost files” reading was never a loss count. |
| Promotion and Scripture fixes | Standalone historic recuts now include promotion; output-generation verification added. Oversized Scripture tracking tokens are stored whole and failed storage is surfaced. Code fixes are recorded complete; data application/verification is still owed below. |
| Introduction/start fixes | K18 recognition, K19 opening preservation and quiet-speech/dead-feed protection built 11-06. These are measured code changes, not proof that current delivered outputs incorporate them. |

Exact commits, tests, measurements, listening answers, backup receipts and rejected variants are
in the [11-06 snapshot](../archived-plans/HISTORIC-VIDEO-EXECUTION-RECORD-THROUGH-2026-11-06.md).
Earlier history remains in the [10-29 record](../archived-plans/HISTORIC-VIDEO-EXECUTION-RECORD-THROUGH-2026-10-29.md)
and its linked September/October logs. The rulings register owns decisions; the audit owns acceptance.

## 3. Current measurement status

Recount eligible runs, open/unassessable rulings and changed output generations on final code.
The 11-05 local inventory and 11-06 samples are dated evidence, not final release membership.
The last recorded ruled-endings result is 659/659 after the K19 reach-back was built and its six
moved captures rebaselined on their own evidence (§4.1b). Those captures still need recapture after
the change is applied to outputs.

Discovery stopped at 45 services after two clean batches. The supplemental Luna review inspected
100 services / 1,116 section contexts without a new confirmed boundary class; the operator stopped
its remaining round-4 A/B work on 11-06. Do not resume it from an older audit handoff. These results
neither clear known defects nor establish semantic/audio acceptance. The audit's current ledger
records the full-decode and complementary-media checks, their limits and what must be rebound.

## 4. Remaining work in execution order

### 4.0 Round status

**Post-round audit, 20 December.** §5 records the final dispatch. The following local
counts cover all operations, including earlier attempts. They cannot be compared directly
with that dispatch or used as export membership.

| Historic operation | Completed logs | Failed logs |
|---|---:|---:|
| 2 | 5 | 4 |
| 3 | 24 | 6 |
| 4 | 378 | 53 |
| 5 | 1 | 0 |
| Total | 408 | 63 |

**Current membership check.** Applying the inventory's `notSuperseded()` scope gives
399 completed and 57 failed historic logs. The 117 stopped logs in the inventory comprise
these 57 plus 60 outside historic operations. Do not add the two lists together.

- [x] Exclude superseded failures 931, 934, 935, 937, 959 and 1374 from the worklist.
  This removes both projection failures and the RMS failure. Do not retry them.
- [x] Of the 57, 56 are manual reviews. Keep 1145 (no qualifying speech) excluded, along
  with 882 and 904 outside the historic operations.
- [ ] Check the remaining **55 review stops** against prior decisions and current membership
  via §4.8. There are 32 sermon composition, 17 ensemble, 3 section content holds,
  2 structure validation and 1 multiple-block case. These overlap section questions.
- [x] 1332 remains recorded as an extraction failure. **Superseded 12-22 (G24, G26):** a whole local
  recording was found, so 1332 gets a new run from it in the [§4.9](#49-edge-faults-better-sources-and-the-one-re-cut-batch-2026-12-22) batch. Keep the
  earlier cut until then and do not retry the old source.
- [ ] Finish the [§4.9](#49-edge-faults-better-sources-and-the-one-re-cut-batch-2026-12-22) batch ([#1467](https://github.com/GarethClarridge/crockenhill/issues/1467)): trial ran on 12-27. Repairs and listening remain open. The rest is on hold.
- [ ] Work through current in-scope holds via §4.8, then W15 and §§4.3–4.6 for acceptance.
  Recheck the [service inventory](SERVICE-REVIEW-BACKLOG-2026-12-09.md) after each group.
  Do not repeat W14. The separate audio archive is deferred (register G21). The pipeline
  freeze is lifted (G27).

### 4.1 Current processing work

§4.1a is the pre-freeze sequence; §4.1b separates remaining repairs from post-round verification.
The outcome-review follow-up in §4.1c informs that work without making a broad architecture
refactor a new prerequisite. The cut-planner refactor from the 11-11 code review is
[architecture AM15](ARCHITECTURAL-MAINTAINABILITY-DELIVERY-2026-08-12.md#am15--cut-planner-ordered-typed-rules-over-evidence-loaded-once).
The round has closed, and the refactor is the next coding job, before the re-cut batch ([#1471](https://github.com/GarethClarridge/crockenhill/issues/1471), G31). §4.1e proposed
speaker-identification repair and a bounded proposal pass; the last round then ran with identification on (P14). §4.1f (11-10) orders all of
this so that the next round can be the last corpus-wide one. Preserve accepted limitations
and specific operator rulings.

### 4.1a Before the next round: regression coverage and combined verification (2026-10-29)

1. **Settle the current start work.** K19 reach-back is built and ruled (§4.1b); opening thanks needs
   no rule; K20's run 1301 omission is fixed in the resolver. Write reproducing tests before fixes,
   preserve handover/song counterexamples and measure each change. Do not revive the rejected broad
   first-sentence rule or closing-prayer prompt experiments from the archive.
2. **Replay final code across the eligible corpus.** Compare recorded executed cuts with plans,
   including internal joins, refusals and review consequences. Disks must be read-only: a database
   rollback does not undo file deletion. Reconcile section identities and latest rulings, with
   explicit reuse/reprocess/unassessable dispositions under G8. Use real banked evidence; missing
   edge/K16 evidence is a prerequisite to gather, not a pass or an invented stand-in.
   **First replay RUN 11-07** on `f80bf4fdf` (`storage/scratch/final-replay-20261107/STATUS.md`): 452 runs, 44 min.
   No moved edge breaks its latest ruling; 0 review-flag changes. Changed: 5 full sermon plans, 17 sermon starts,
   12 K18 part additions, 13 songs (945 never cut, 1295 held), 2 talks, 10 structures (split-song/music snap).
   **430 sermon ends are unassessable** (K16/edge words under signature v16 are missing), so the next round's edge
   step is the prerequisite for a complete comparison. The first pass leaked 4 writes after a deadlock (983/1042
   `introduction: null` + `updated_at`; restored 11-07, see below); the guarded pass committed nothing.
   **Edge step on the 42 changed runs, 11-07** (`historic-import:prepare-output-edges`, 15 min, 0 failures;
   945/1019 left out as stopped runs; `storage/scratch/edge-step-20261107/`). Their word decodes were already
   banked under v16 (45 s of Whisper in all); the missing evidence was the K16 answers and sentence checks.
   Replayed after it (`final-replay-20261107-after-edge/`): all 42 are assessable. No moved edge breaks its
   latest ruling (16 met, 12 have no ruling). 0 review-flag changes. 30 sermons change:
   K18 adds a first part on 990/1040/1074/1169/1172/1224/1313/1315/18434 and leaves the existing edges alone;
   962 now ends at 3798.94, the cut its 10-29 ruling preferred; 893's last end moves −27.3 s (met).
   **1337 FIXED 11-07 (held content, not held bounds).** K18's introduction starts at the song section's end
   (1773.94), and the cue-safe start rightly widened to the first spoken word, 1770.33. But song 4276's section
   had grown past its music over that sentence: its own cut ends at 1769.42 (E24), and its wrong-song hold was
   recorded on 1659–1767.49. `heldSectionsCrossed` now judges a held song, talk or reading by its own planned
   cut plus its holds' recorded spans, inside its bounds. A held sermon, or a held section whose cut cannot be
   planned, keeps its whole span. Measured on all 35 runs with a held section: only 1337 changes (no longer
   refused; same cut, end 3818.96 against ruled 3819.0). 1304 (inside 3870's hold span), 1049 (12 ms into
   1572's boundary hold) and 1347 (song into held sermon 4386's bounds) stay refused
   (`storage/scratch/held-crossing-20261107/`).
   The first replay pass's four leaked rows were restored 11-07 to their binlog before-images (JSON and
   `updated_at` verified identical).
   **Replay continuation 11-12** (`storage/scratch/final-replay-20261112/`): the first edge pass's
   route-derived list omitted 17 completed runs. Both extra preparation processes completed (17/17,
   exit 0), bringing coverage to all 440 completed replay candidates; the other 12 candidates are
   failed runs. The extra logs add three unchecked sentence edges to the original 107 (110 total);
   these are unresolved placements, not positive sentence-completeness evidence. Initial preflight
   stopped on MySQL's `Out of sort memory` before writing a baseline; no replay or inventory ran.
   Retried with `SET SESSION sort_buffer_size = 67108864` on the flight connection, retaining the
   unchanged ordered SHA-256 query and audited harness. Preflight passed and bound two shards;
   the 452-run replay is in progress. Postflight must use the same session buffer setting and pass
   before inventory. No source changes, tests, commits or migration during this replay.
   **Early findings, not final results:** run 938 has invalid song plans (including §627:
   start 1827, proposed end 1819.49). The tail-speech search reaches before a short section's
   start and picks up its introduction; the publication validator correctly rejects the interval.
   Preserve this replay before adding a start-bound regression/fix. Static unchecked-edge accounting
   (`unchecked-sentence-analysis.json` in the replay folder) identifies 61 of 110 as lacking a timing
   window; 49 remain unknown. This is a conservative current-evidence reconciliation, not a
   preparation-time snapshot or acceptance of those cuts. Replay/postflight results remain pending.
   **Completed replay/postflight:** all 452 runs are journalled and both shards exited 0.
   Pre/post snapshots match for binlog, every table's rows/checksum, local disk listings,
   server, source hashes, membership and shard count. Postflight nevertheless correctly **FAILS**
   on replay errors: invalid section plans on 14 runs (15 section errors), and missing edge timings
   in the fallback sermon plan on 13 runs. `postflight-differences.json` contains only these errors;
   there is no `postflight-pass.json`, and inventory was withheld. These final counts supersede
   the partial counts above. Repair/re-evidence and a new clean replay are required before inventory.
   **Repairs built 11-13 (WP10, WP12):** fourteen of the fifteen section errors were one mechanism
   from `5d8db2cf8` (11-07, after that day's replay): the song tail-speech search read words before
   the section's own start, so on short songs it took the spoken introduction as the cut. It now
   ignores pre-section words and hands back to the existing song-end rules when nothing usable is
   left. 1339 was a section end rounded 5 ms past the source (from `b8dbf24fc`); ends within the
   sermon planner's existing one-second overrun allowance now stop at the measured source end. The
   thirteen missing-timing runs were an evidence gap: preparation did not enumerate the composed
   introduction opening (1027, 1053, 1072; now taken from the resolver's own rule), and ten failed
   runs were outside the 11-12 preparation list. No ruled ending moved (596 captures); suite 11,278
   green. The first replay's analysis (`final-replay-20261112/analysis/WP11-report.md`) is
   provisional: 430 unassessable sermon ends fall to one (1019, no banked K16 answer) plus the
   error runs. Reported, not fixed: three further places where preparation and
   planning derive windows separately (duration-normalised section ends, dependent-song review
   before edge overrides, exposed-edge follow-up from raw section bounds); no local case found.
   The church update migration was applied to the working database and the schema dump regenerated.
   **Completed 11-13 on `46fa18690`** (`storage/scratch/final-replay-20261113/`; evidence top-up in
   `edge-step-20261113/`, 27/27 prepared): fresh guarded 452-run replay, post-flight PASS, inventory
   run. Pre/post database, binlog, disk and source snapshots match; zero execution errors, zero
   unexpected holds; 1019/1335 remains the named K16 content hold (no banked ending answer).
   Analysis in `final-replay-20261113/analysis/WP14-report.md`: 573 outer edges move against stored
   cuts (40 starts, 533 ends); 117 unchecked sentence edges (40 internal joins, 77 exposed), all
   stopped by the absent timing window beside a cue gap, none unidentified; unassessable sermon
   ends 430 (11-07) to 1. Of the 425 runs clean on 11-12, only 1172/2324 changes (the same
   tail-search correction; its end returns to the stored 2072.36). Thirteen of the fourteen repaired
   song ends return to their 11-07 plan; 938/627 ends 2.35 s earlier on a valid in-section onset.
   Inventory: 1,037 sections / 2,209 records, 377 processing-human sections, 0 unassessable
   (11-07: 1,062 / 2,268, 375, 39). The human sections are 335 talk-type/speaker (whole classes
   owned by T8 / §4.1f row 7 and §4.1e) plus 42 others; about 34 are potential sound or ending
   questions. **Owed before §4.1f row 1 can close:** 59 moved ends miss their latest banked ruling
   time; later hearings settle nine, leaving **50 needing a Q13 disposition** (listed with both
   times and the ruling wording in WP14 §5), and 1019's held disposition must be carried into the
   freeze record or answered. Harness note: `run-shards.sh` needs `rg` on the path.
   **Triage of the 50, 11-13** (`storage/scratch/ruling-reconcile-20261113/WP15-report.md`,
   `triage.json`; words, levels and register, no listening): **28 settled** (the interval between
   the banked and replayed end holds only decay, room floor or next-item speech; E21/E24/E28–E30
   cited per row), **17 need the operator's ear** (page "Ending Reconciliation",
   `https://claude.ai/artifact/67P3QTk4KTZWfY9EMq2bLK`, `rulings` collection, A/B map in
   `versions.json`; unanswered), **5 defects**. A scan of the same classes over all 452 runs /
   1,294 song outputs adds four more defective ends, so nine ends in four mechanisms, none fixed:
   tail onset placed after the next item's utterance has begun (1007/1261, 1314/3989); onset
   agreement starting on a later part of the next item (1138/2124); spoken voice labelled as the
   last sung phrase, kept without removal (1245/3050, 964/94692, 1069/1696, 1174/2336); cut and
   fade truncating a final sung word (1268/4731, 1180/2371). The scan's 129 broad-screen
   candidates are a screen, not defects. Row 1 stays open on the 17 answers and these four
   mechanisms; a fix changes planning code, so it owes another replay.
   **Answers and first fixes, 11-13.** The operator answered 16 of the 17 (1294/166088 unanswered);
   banked through `scripts/rulings/gather.py` (17 records, 17 earlier ones superseded; no fixture
   is captured after them, so no regression assertion changes). Replayed end stands in 8 (1023,
   1073/1712, 1119, 1148, 1222, 1250, 1256, 1272); returns to the banked end in 5 (979 sermon
   2142.78, 1196, 1208, 1267, 1304); needs a new end in 3 (1073/267202 before the breath at
   3774.41; 1200 before "Please" at 458.44; 1307 between 333.8 and 336.115). Remarks not banked
   as rules, awaiting the operator: "if speech must be included, whole sentences are preferred"
   (1200) and three mentions of a breath at the cut. Design study of the four mechanisms in
   `storage/scratch/end-defects-20261113/WP16-report.md`. **Built:** the late-agreement fix (with
   stems banked and no outro ending found, the earlier cut stands; moves 1138, 1232, 1235) and
   the final-sung-word fix (`SongTailLastLyric`: the bound song's lyrics protect a last word two
   decodes agree on, fade starts after it; tolerance half the word's letters; 5 moves, 2
   fade-only; 1268's fade becomes 0.27 s, unheard). **Not built:** the tail-speech change (keep
   the earlier end when the extension crosses a speech-only window; 51 moves, agrees with every
   answered case it touches, 41 without a banked time) and the spoken-as-sung mechanism (no valid
   design; the rollback variant was measured and rejected). 979, 1267 and 1304 are not covered by
   either built fix. **Later 11-13:** the tail-speech change is built as measured (an earlier end
   stands when the tail's move crosses a speech-only window, unless that end cuts a lyric-placed
   last sung word; the all-windows veto is kept; offline re-measure reproduces the 51 moves
   exactly; none heard). A study of the six rejected ends and the spoken-as-sung mechanism
   (`storage/scratch/end-defects-20261113-wp19/WP19-report.md`) proposes four rules, none built:
   keep a lone Amen after a kept line (979; 1 move); never split a spoken line two windows hear
   starting (1200; 9 moves, none away); tell spoken from sung words in the last voiced run (10
   moves, fixes 1245/964/1069/1174, two away: 1267/3353 by 0.14 s, 1304/3875 by 0.30 s); let
   tail ends take the E29 outro treatment (1304/3870, 1307) — unmeasured, because `songEnd()`
   returns before E29 and no tail cut has separated stems (0 of 284). Seven operator questions
   are put in that report and are unanswered. **Built after that:** the lone-Amen rule (untied
   answers only; 979 → 2142.64, the only sermon end moved) and the line-split rule (needs bound
   lyrics; runs after the speech-crossing check and before the lyric guard; six ends move, none
   away from a ruling: 1040/1507, 1200/2509 → 458.137, 1210/2577, 1288/3611, 1302/166251 by
   −6.37 s, 1381/167073; unheard). **Operator answers 11-13 (register E32):** Amens stay with their
   prayers, unrepeated (the built lone-Amen rule); no speech under a song's end, else a whole
   sentence (the built line-split rule); a song ends before the next speaker's breath (new);
   fractions of a second earlier than an accepted time are acceptable, confirmed by ear on a page.
   **Built on that:** spoken-from-sung (`SongEndSpokenWords`; bound lyrics, two-window agreement,
   speech above singing and choir; it corrects a selected ending and never revives an outro E30
   rejected). Re-measured on the built code over 413 stem reads: 10 ends move, as predicted; away
   from a ruling 1267/3353 (0.14 s) and 1304/3875 (0.30 s); fades of 4.6 s (997/1199) and 4.8 s
   (1267/3342); all four to be heard (`storage/scratch/end-fixes-20261113-wp21/`). **Breath rule
   studied, not built:** no banked evidence labels a breath; the best screen (a voice rise before
   the next utterance with no agreed word on it) moves 64 ends, 7 away from rulings, 62 with the
   final chord unprotected; the narrow variant moves 2, one away. To be re-measured once tail ends
   have separated stems. Still unbuilt: E29 for tail ends; the operator authorised its stem
   separation at the 284 tail cuts on 11-13. The replay owed must follow it.
   **11-14, tail outro built and measured.** `f1da1af9a`: a tail end takes E29's outro reading at
   stems separated over the whole tail search; the edge step separates them too. Stems separated
   at all 284 tail ends (direct `SongEndStems::prepare`, no other processing; 284 of 284 banked).
   The rule moves **215 of 284** (105 silence, 70 under speech with voice removal, 27 recording
   cut; 107 with voice removal, 33 fades over 3 s); against rulings 19 towards, 18 away, of which
   three contradict one (1200/2509 ends after "Please remain standing" on voice removal;
   1108/1897; 964/879) and two carry music past a keep (1250/3124, 929/532); the other 13 fall
   between accepted points or within a frame (`storage/scratch/end-fixes-20261113-wp22/`,
   `end-study-20261114-wp25/`). **Unheard: the rule stands or falls on the operator's page**
   "New Song Endings" (`https://claude.ai/artifact/9NXgAitw3SBdiwf59yR7eF`, 45 questions,
   `rulings` collection, A/B map in `storage/scratch/end-listen-20261114/versions.json`; no
   answers yet). **Breath (E32) re-measured on 611 ends with stems:** 231 have the voice removed
   after the last sung word, 342 keep no audible voice rise, 28 undecidable, 10 keep one (four
   are speech, one a click; 1146/2187, 1281/3515, 1281/3516, 1303/3856, 1345/166782 look like
   breaths with the final chord still sounding). No rule ends before those without cutting the
   chord: breath is a watch list, not a rule. **Class B:** 964/94692 fixed by spoken-from-sung;
   1168/2303, 1293/3666, 1290/3628 not; the one candidate rule mends two and moves two ends heard
   right (1042/1521, 1146/2187), so the class is proposed as named residue with its hold kept
   (operator to confirm). **Answers 11-14 (all 45; banked as 59 records, 19 superseded; `gather.py`
   now reads the page).** Tail outro, 35 ends: either 27, new better 5 (1200/2509, 1304/3870,
   1230/2836, 1367/4574, 983/1107), old better 2 (18422/335851, 1218/2686), neither 1
   (1247/3092). **The tail outro rule stands.** Spoken-from-sung, 8 ends: new better 4, old
   better 2 (1304/3875, 1267/3342), either 1, neither 1 (1245/3050 "both include speech").
   1307: speech starts straight after the chord, no sung Amen. 1294/166088: either. **Built on
   the answers:** word ownership no longer re-anchors a natural silence where neither reading
   removes voice (1304/3875 back to 1322.27), and a corroborated final lyric refutes an earlier
   removal, with "for ever"/"forever" matched (1267/3342 back to 308.535, fade 1.7); the only two
   ends that move in 1,294 plans; no regression in 2,064 records. **Left, named:** 18422/335851
   and 1218/2686 (talking under the outro with no pause in the voice track; the only general
   change reverts 21 ends including two the operator preferred new); 1247/3092 (a real carol whose section
   end is about a minute late; already held as `structure_song_swallows_speech`; needs its
   structure corrected, and held sections are to be left off future ending pages). **Speech inside a
   fade and 1245, heard 11-14 (ten answers, banked; 2,076 records).** The candidate rule (a voice
   return inside the fade, with a non-lyric word heard by two independent decodes, ends the song
   before it and fades only after the last sung sound) was better at 1168/2303 and 1299/214775,
   either at seven (1295/166091 noted as better), worse at none; 1245/3050 ending 490.37 before
   its spoken run "ends cleanly". **Built `9ec03a526`:** exactly those ten ends move in 1,294
   plans; the rule reuses only the stems the existing path selects (a broader stem read moved
   eight further ends, three of them accepted, and was not kept). **Replay run 11-14 on
   `9ec03a526`** (`storage/scratch/final-replay-20261114/`): 452 runs, postflight PASS, all 1,294
   treatments match, one expected hold and none unexpected, no table, disk or binlog change;
   inventory: 1,037 sections, 2,209 records, 0 unassessable, 271 runs routed. 1019/1335 stays the named K16 content hold and is to be listed as held in
   the freeze record.
3. **Record the required routes.** 942/974/1363 retain X7's hand-edited structures (`reExtract`, no
   recompose). 1295 remains held under S10. Split-song fixes need recompose; 1120's lyric extension
   cannot be reached by extraction alone. K18's extraction-plan fix reaches 942 without structural
   edits. Derive every other route from current dependencies rather than copying the old round.
   **Routes derived 11-07** from the replay (`historic-import:review-inventory`, `routes.json` in
   `storage/scratch/review-inventory-20261107/`): 435 runs. Edge step only: 391. Re-extract sermon: 27 + 5 without
   the edge step. Recompose: 10 (1020/1073/1106/1138/1220/1261/1294/1308/18422; 945 is a stopped run and is routed
   through its own failure first). Section re-cuts: 945 and 1295 (1295's four songs stay held under S10). X7's
   942/974/1363 need no recompose (their structures replay unchanged). The edge step was run on the 42 changed
   runs (step 2); the rest is the round's first stage (runbook §4.2, "Edge evidence for the rest of the corpus").
4. **Verify changed and unresolved outcomes.** Keep internal-join coverage (1208/1235/1250 and the
   split-sermon joins), all applicable heard-edge guards, and explicit open-defect fixtures. Recount
   old unassessable/miss cohorts rather than treating 17/87/98 as current counts. Use E23 dispositions;
   reconcile named old misses through the audit's residue ledger, not silent closure. Capture 1096's
   10-31 acceptable ends if still absent from the regression evidence. Reconcile the 1262 reading/join
   cases and 1108/1215 song-edge cases against current identities and rulings.
5. **Run the applicable quality gates on final code.** Focused regressions, PHPStan, Pint, full
   parallel suite and Dusk for browser behaviour. Rebind captures after newly gathered edge evidence;
   keep a fixture's expected output separate from its listening ruling. Review conflicting changes
   under Q13 and E27. No processing tests run in the round clone.
   **Speed the ruled-endings set once the processing logic stops changing (operator 11-09).** It
   is about a third of the suite's test time: about 1,060 s of 3,069 s on 11-09. Each case rebuilds
   its run from a gzipped capture and re-plans it, and a run with several rulings is rebuilt once
   per entry. Candidates: rebuild once per capture, cache decoded fixtures per process, retire
   superseded entries. Time each case before choosing. Architecture AM15.2 (planned 11-11) is the
   route once the round has closed: each case plans from evidence built in memory, not from a
   rebuilt run. Measured 11-09:
   - The suite was capped at 4 workers by `ParallelTestingProcessLimiter` and is now capped at 8
     (`a74cb355a`): 13:28 → 8:21–11:01.
   - Beyond the worker count, the limit is the project folder shared from the Mac (gRPC FUSE),
     not CPU or MySQL. Test storage in `/tmp` (22 failures: commands build `storage/` paths
     themselves) and CLI opcache (no gain) were tried and dropped.
6. **Freeze and execute only through the runbook.** First close §4.1f: the edge evidence, the
   complete replay, the moved acceptance checks and the production census all come before the
   freeze (11-10). Fresh membership, revision/worker checks,
   storage headroom, backups and pause/resume preflight; representative encoded transitions and
   internal joins before expansion. At close, verify actual destination generations with hashes,
   application-container readability and the post-round items below. Acceptance follows under the
   audit; completion is not a release decision.

### 4.1b Exploratory pre-round findings (2026-11-05)

Reconciled through the 11-06 record; older interpretations and exact evidence are preserved in
[the snapshot's §4.1b](../archived-plans/HISTORIC-VIDEO-EXECUTION-RECORD-THROUGH-2026-11-06.md#41b-exploratory-pre-round-findings-2026-11-05).

| Work/status | Next action and evidence |
|---|---|
| **K19 reach-back — built 11-06** | `openedOnStraddledInvitation()`; operator answered “Opening Invitations” (record below). Changed starts 1244/1247/1250 join/1308/1339 need recapture after application. Keep 954's previously approved join after checking the source dropout below. |
| **1301 introduction — fixed in code (K20)** | The resolver now accepts a section labelled “Sermon introduction” when its transcript corroborates the preacher's own preaching or sermon preparation. The existing music check still applies. The two source-backed 1301 captures add 1914.10–1959.96 and retain the same ending. A scan of 442 frozen packets found 33 preceding `other` windows, of which only 1301 met the new criteria. A read-only check of the current local sections and 1301 transcript confirmed the same window. Apply through the round, retaining 1301's separate R10 recompose route. No-passage stretches on 1044/1258/960/1163 still need evidence-based disposition. |
| **Opening thanks / 1233 — no rule** | Operator 11-06 “Opening Thanks”: either on 941/1128/1230/1117, A (keep the thanks) on 1258, so no opening-thanks rule; rulings `operator-20261106:*` in `gather.py`. 1233's preferred start about 1651.0 remains an open-defect fixture (needs a wider decode window). |
| **Quiet spoken openings — built, apply/verify** | `transcribedSpeechSounds()` protects 1308 and 928's internal reading start. 1308's announcement reach-back is now K19's (built 11-06, 1513.54 → 1509.34). 1136 is now an accepted source limitation (keep 15.06); 1354 drops only an optional invitation under K19. |
| **K18/K19 captures — evidence refresh** | Changed starts need current edge/K16 evidence and recapture after application. K18 starts at 0.0 on 1027/1053/1072 currently lack decoded edge evidence. Preserve 1040's either and 1154's preferred exclusion; apply Q13/E27 to conflicts. |
| **Split songs — built, application pending** | 1294 is ruled one continuous song, one clip; do not ask again. Recompose applies the blind-window/music snap fix (also affects 1073/1106 and other measured spans). Verify actual clips, identity holds and continuity. Evidence: `storage/scratch/split-song-snap-20261105/`. |
| **Ten stale main-output generations — repair built, data verification pending** | 1025/1055/1133/1199/1214/1286/1299/1305/1325/1349 retain old quarantine generations. Preserve staged bytes; the recorded recovery route is the next full extraction/promotion chain. Under G8, any narrower recovery must be explicitly evidenced. Verify video/audio/transcript together with `historic-import:verify-output-generations --hash`. |
| **33 Scripture refreshes — code fixed, application pending** | Verify the migration/schema, retry through the chosen round and check current passage timestamps/content. Exact sermon IDs are retained in the snapshot §4.1b; no refresh was performed by the diagnosis. |
| **1225/1250 degraded analysis — post-round check** | Verify fresh analysis, cleared degraded flags, transcript stamps and displayed metadata after the planned extraction. Use the narrower existing reanalysis route if extraction is not needed. A completed run alone does not settle this. |
| **Audible edge and transcript residue — acceptance follow-up** | Preserve the heard clipped endings 1235 §2915 (“now”) and 1236 §2936 (“land”) as regression cases; reconcile repairs/current outputs. Check 1307 §4665's faded announcement lead under E27. Review `transcript_repetition_suspect` on 962 §846 and 1197 §2476 rather than assuming a loop from text repetition. |
| **K16 sentence-line change — built, verify actual outcomes** | v3 is the current recorded implementation; the broad v4 closing-prayer variants were rejected. Reconcile actual outcomes against its measured gains/losses, including 1140's conclusion. A narrower closing-prayer proposal for 1007/1178/1293 is unbuilt and unaccepted; assess only under K21/G8, not as an automatic next experiment. |

**K19 reach-back, 11-06 night (operator: "we do need to do these"); built after the answers below.** Trial
`storage/scratch/k19-reach-20261106/trial.patch`, built as `CueSafeExtractionPlan::openedOnStraddledInvitation()`. Where detection cut inside a sentence that is an
invitation or the reading's announcement (`OPENING_INVITATION`), and the cut sits at detection or at that sentence's end,
the start goes back to the sentence's start: overriding K19's "never earlier than detection". The sentence's start is a
sentence boundary or the window's silent opening margin (≥ 0.5 s, not at the recording's opening, so a clipped window is
none); never across music (`musicShare` ≥ 0.5 refuses: 1154's stretch is 0.97, held at its "A is better" cut). Replay
(`storage/scratch/k19-reach-20261106/`, read-only, against the committed `dead-feed-speech-20261106/after.json`): **5 of
729 starts change, all earlier, none ruled**: 1308 1513.54 → 1509.34 ("Colossians chapter 4, starting to read at verse
2."), 1339 1809.85 → 1803.21 ("Genesis chapter 37 verses 1 to 11."), 1247 962.01 → 959.91 and 1250 join 2182.57 →
2179.72 (both were opening mid-sentence at detection), 1244 997.04 → 992.32 ("we're going to turn to our Bible reading").
Not reached: 1354 (window clipped to "Let's" by the song's last cue; within K19 as ruled), 954 span 1 (the reach-back is
undone by the dead-feed move to 1567.85; its "do be encouraged to turn… to Titus" stays out). Ruled endings: 6 failures,
all fidelity on the moved runs' captures, no ruling broken. **Paged "Opening Invitations"**
(`k19-reach-listening-20261106`, https://claude.ai/artifact/Mz3YfpveTjy4rDsvcJZSkR): 1250 is the judgement call (the
preacher's handover to the reader, cf. 1292/1233); the other four check the regained sentence sounds whole (B cuts on
the first word's onset). **Operator 11-06:** 1250 B, 1308 can't tell (inaudible on its near-dead feed; its 10-18 "late"
stands and B meets it), 1339 B, 1247 either, 1244 B; so no handover guard. **Built:** failing tests first
(`WordTimedOutputEdgesTest::a_start_detection_cut_inside_an_invitation_opens_on_that_sentence`: 1308, 1250, music
refusal, 1354 clipped window), K19 docblock amended; replay of the built rule = the trial's five moves exactly
(`built.json`); rulings `operator-20261106:{1250,1339,1247,1244}-sermon-start*`; six captures rebaselined on their own
evidence (`rebaseline.py`, originals in `before/`, `live_revision`); ruled endings 659/659.

**954 sermon join, source check (11-11).** The 11-05 transcript-based review reported a lost
invitation at the join. The staged master matches run 954's recorded SHA-256. Both channels
show the dropout. The 1562.51 reach-back adds a brief signal around 1562.54–1562.92, followed
by 4.48 s below −80 dBFS peak before the feed begins to return at 1567.40. Sustained
speech-level audio resumes around 1568.10. The transcript alone cannot establish that the
invitation is recoverable across that gap. Keep the 1357.00 → 1567.85 join that the operator
heard and approved on 10-22. Record the dropout as a source limitation. The earlier preview
may contain a faint fragment whose intelligibility is unverified. Source measurements and
decoded previews of both joins are in `storage/scratch/954-invitation-preflight/`.
Verify the applied join in the round.

### 4.1c Outcome-review follow-up (agreed 2026-11-06; implementation pending)

Apply these directions to the existing repair and acceptance work. Do not restart completed
discovery, replace §4.1a's current freeze sequence with a new programme, or infer that the work
below has already been implemented. Broader orchestration work stays with architecture AM8.

| Follow-up | Next useful result and verification | Owner |
|---|---|---|
| Introduction completeness (K20) | The run 1301 omission is fixed in the resolver and verified against source replays and handover/song counterexamples. Apply it and verify the resulting output. Keep unreached cases explicit. | This plan §4.1b / extraction planning |
| Ending disagreement (K21) | Banked-vote inventory and selector comparison below. Reconcile the missing banks and measure a conclusion-aware choice before changing the selector. No automatic human question for every model disagreement. | This plan / `SermonSongIntroductionCheck` |
| Competing boundaries (E27) | Exercise speech over a musical introduction and speech over an outro using actual rendered transitions. Compare with named rulings, preserve complete content, and report compromises; do not claim a fade removes speech selectively. | This plan / edge planning; audit owns audible acceptance |
| Generalisation and operator effort (D24/Q15) | Report source-first completeness and unflagged errors on fresh recordings alongside questions/review minutes per service. Preserve the distinction between known-case regression evidence and independent evaluation. | Post-round audit §0 |
| Bounded repeated work (G8) | Full corpus comparison yields explicit reuse/reprocess/unassessable dispositions and affected stages. A round names the defect classes/evidence gaps it addresses and its stopping condition; unchanged valid evidence is reused. | Round runbook §6; audit stopping rule |
| Independent outputs (G12) | Characterise sermon enrichment failures delaying song preparation; propose the smallest orchestration change that isolates outputs while preserving shared provenance, retries, custody and per-output publication checks. **One case found 12-24:** a service with no sermon never gets clips of its songs and talks. That is fixed separately and sooner, in [#1505](https://github.com/GarethClarridge/crockenhill/issues/1505). | Architectural maintainability AM8, at its existing gate |

**K21 banked-vote inventory (2026-11-10).** Checked the 450 non-excluded historic runs in the
11-07 replay membership against the current question identities. The edge-preparation and cut
planner spans agreed on the questions and bank matches. There were 203 matching banks, 396
questions without a matching bank and six runs without a question. The matching banks contained
three earlier-line fallbacks and no middle-line fallback. The comparison ran the banked calls
through the current selector and its existing end guards.
The evidence and reproducible read-only analysis are in `storage/scratch/k21-ending-votes-20261110/`.

| Run | Finding and next disposition |
|---|---|
| 956 | The recorded cut and final model vote end at 3816.10, on “preaching” in the middle of the conclusion. The later vote ends on “the” at 3822.50. The 11-04 answer to the identical prompt reaches the sentence break at 3822.78, outside the active either ruling. Banked word timings corroborate the approved alternatives at 3798.50 (“resurrection”) and 3831.84 (“quoted”). The saved 3798.50 end and repaired reading join replay together. Apply and verify them in one cut in the round. |
| 1244 and 1274 | The preacher and congregation Amens attracted different votes. Earlier and later selection produce the same preacher’s Amen after the existing step-back. The planned ends are 3788.96 and 4076.84. Keep the current handling. |
| 1140 | The recorded 1813.085 cut omits the last application. The 11-04 trial matches the current prompt text, but there is no answer for the current full identity. Its three distinct sermon lines offer an early ending before the application, a middle line cut mid-clause at 1841.95, and a late line through the song announcement. Banked word timings place the end of “Let’s do that, shall we?” at 1852.91, just before the call to sing. Replay that as a candidate and hear the transition before choosing an end. |

The older 11-04 sample of 611 answer sets contained one middle fallback and five earlier
fallbacks. All six prompts still match, and five lack a bank for the full current identity.
Besides 1140, three disagreed over adjacent Amens (1052, 1077, 1244). The other two would
extend into a prayer invitation (1161) or a recitation of song lyrics (1375). Selecting the
earlier or later numbered line supplies no general replacement. Finish the edge banks and
repeat the inventory before the freeze. Measure any adjudication against complete spoken
conclusions and the named rulings, including cases where an answer needs a boundary inside a
transcript line.

**Named repair preflight (2026-11-10).** Edge preparation completed for both runs. For 956,
the approved 3798.50 end was saved and the planner placed it exactly. The newly banked inner
answer also moved the reading join from 2070.00 to 2074.915, adding the leader's thanks to the
reader. One current decode places the start of the next invitation at 2074.82. The earlier
bank chose “commandment” at 2069.74, but its prompt differs after the handover near the music,
so the current identity does not accept it. The selector now steps back before a fragmented
thanks to the reader followed by the call to sing. Of 212 banked reading answers compared,
only 956's current answer moved, to “commandment” at 2069.74. Its full plan keeps the reading
end at 2070.00 and places the saved sermon end at 3798.50. Banked word timings put the end of
“commandment” before the reading cut and the leader's thanks more than three seconds after it.
The round applies both ends in one cut. For 1140, the new bank still selects the early
conclusion. The operator approved the 1852.91 preview,
and the named re-cut completed in local quarantine with that exact recorded end. The new
video is 1751.478 s and decoded in full. The approval clip, encoded ending and run record are
in the same scratch directory.

### 4.1d Pre-round review automation build plan (2026-11-06)

**Status: proposed implementation, requested by the operator.** Reduce human decisions by resolving
their causes before review, while preserving complete and accurate outputs. This section owns the
bounded pre-round build sequence; §4.1a still owns freeze readiness, the audit owns acceptance, and
the runbook owns dispatch. Planning does not start a round, change data, approve publication or
amend a ruling. Extend the existing pipeline/services; do not build a second review engine or make
AM8's broader orchestration refactor a prerequisite.

#### Baseline and what the counts mean

Read-only local database measurement on 2026-11-06, after the November round and subsequent repairs:

| Current reason | Sections | Implication for the build |
|---|---:|---|
| Any processing-review reason | 898 | Distinct sections; excludes publication approval as a reason, but can overlap approval candidates |
| Explicit manual-review boolean | 473 across 281 runs | Only part of the queue; scanning this flag alone misses much of the work |
| Talk-type confirmation | 335 | T2 explicitly reserves confirmation; classification also controls access under T1 |
| Speaker review | 302 | Historic speaker identification remains disabled under P3; investigate banked predictions and eligibility, do not trust them automatically |
| Song-publication concerns | 228 | 171 have this as their sole processing-review reason; highest-priority measured candidate for removing whole questions |
| Low confidence / inferred song / unmatched song | 70 / 46 / 31 | Separate dashboard predicates, overlapping the above |
| Pending publication approval | 564 | Separate obligation, not an automatic-clearance target |

The 473 explicitly flagged sections include 53 stale sermon-text flags, 43 content-defect holds,
35 repetition suspects, 106 low-confidence structure flags and 28 missing-reading flags. These
are overlapping annotations, not independent decisions or estimates of removable work. Cross-type
OoS inversion is already non-blocking under `SectionReviewFlagPolicy`; the 37 occurrences are not
37 extra clearance opportunities. Song-publication reason occurrences include trailing content
130, short clip 28, partial-source corroboration 22, lyrics outside the section 20, no identified
song 13, moved musical introduction 12, no music 11 and adjacent same song 10. Several can occur
on one section; stored reason evidence may itself need refreshing.

Existing dry runs: `services:rederive-structure-review-flags` inspected 459 runs, proposed **zero**
section changes, and could not fully rederive 24 runs because structures were absent or had drifted.
`services:recompute-section-review-flags` proposed 11 row changes and seven service resyncs; only
two currently flagged, non-superseded sections would lose their manual flag (§1594/run 1051 and
§1829/run 1098). Neither command was applied. Generic flag cleanup is therefore a small task,
not the main strategy. Recount at implementation/freeze; these figures are not release membership.

#### Delivery sequence

**RA1 — Exact review inventory and dependency-aware routing (first, small).** Extend existing
reporting/query paths to emit one record per actionable reason with run/section/service identity,
current output generation, source/evidence fingerprints, hold origin, relevant ruling and the
next operation. Use `ServiceReviewDashboardQuery::reviewReasons()` and its SQL predicate as the
shared definition; add agreement tests rather than inventing a cheaper competing count. Include
service-only, merge and stopped-run obligations separately; distinguish excluded/superseded records
from unresolved work. The 13 non-excluded stopped runs in the earlier census need explicit routes,
including 945's structure failure and 1143's multiple speech blocks; do not revive excluded 1145.

Take the inventory against §4.1a step 2's read-only replay of final code, not only today's
stored outputs: built-but-unapplied work (split-song/music-window snap, K18/K19 starts, the ten
stale main generations, Scripture refreshes) may already remove some reasons, and RA3–RA5 must not
be built against defects that application will clear. Assign each reason to **already resolved by
current evidence**, **resolved by pending application of built work** (named fix, verified after
the round), **automatic repair/evidence work**, **human decision reserved by ruling**, or
**unassessable with a named missing input**. Report unique
sections/questions removable only when *all* reasons clear, plus stages to reuse/repeat. Compare all
eligible runs under G8. Reuse current manifests/replay artifacts in `storage/scratch/`; any new
one-shot reporting command needs the project's deletion trigger. Avoid the full dashboard's
blob-heavy sorted load, which failed with MySQL sort-memory exhaustion during this assessment;
use bounded reads and test exact count equivalence.

**RA1 BUILT 11-07 (`9105d4dc4`):** `ServiceReviewInventoryQuery` + `ReviewReasonRouter` + `PendingApplication`,
reported by the one-shot `historic-import:review-inventory` (read-only; fails unless its section count equals
the dashboard's). Live, against the 11-07 replay: 1,062 sections / 2,268 records; **898 processing-review
sections** (= the 11-06 baseline): 27 clear without human work (pending application and/or current evidence; the
only flagless booleans are 1594/1829, matching the recompute dry run), 457 need only automatic stages or pending work, 375 keep a
human decision (talk type 335, speaker 302 and non-recheckable holds are reserved), 39 are blocked on missing
edge evidence. Records by stage: RA3 353, RA5 331, RA4 173, RA2 56, sound treatment 22, hold recheck 3. 37
cross-type inversions and 25 missing-reading flags with a known passage are resolved under the current policy.
Found while building: the candidate predicate's legacy song clause has no `reviewReasons()` entry; it is
inventoried as `song_without_catalogue_item`. Also listed: 456 services flagged for review and 455 pending
merges (all but one are the same services: convergence obligations, not review automation), and 74 stopped
runs, of which 16 are historic-era (≥ 880): 15 unresolved plus excluded 1145.

**RA2 — Complete evidence refresh before escalating stale text (early).** Reuse
`CreateSermonTranscriptFromService`, `FlagSermonTextPredatesEvidence`, transcript recovery and
`ContentHoldRechecker`. Determine which of the 53 stale-text sections have settled current spans;
re-slice those through the existing writer and refresh dependent analysis/Scripture only where
invalidated. Changed or unsettled spans route through the existing composition/extraction chain.
Do not re-encode unchanged media just to refresh text. Clear a stale-text reason only after the
saved text matches the current source transcript and executed spans, including composite joins;
failed writes, incomplete evidence and stale published/holding generations retain their obligations.
Recheck code-found holds only through their recorded checker; human-found holds remain proposals
for the operator under D5. Integrate this ordering into normal processing so the same stale-text
queue does not recur. Test partial failures, retries and a second idempotent pass.

**RA2 BUILT AND APPLIED 11-07 (`da9be3499`; `--execute` reconciled 30 runs, rewrote 0 texts; one `sermon_text_predates_evidence` flag remains, §2175 on excluded 1145; the 8 runs still owed are failed or have no sermon: 894, 930, 945, 978, 1095, 1144, 1145, 1380).** The 53 stale-text records were not stale text. In every
completed owed run (33) the round re-sliced the sermon on 11-02/03 from the transcript the run
holds (its derivation stamp equals a fresh hash of that transcript), but `TranscribeFullService`
had replaced the September recovery transcript without updating `service_transcript_content`,
so the run compared a correct derivation against a stamp for a transcript it no longer held. The
same gap would have hidden real staleness: a re-transcription with no re-slice read as current.
Fix: `MediaProcessingLog::installServiceTranscript()` writes path, windows, screen and content
stamp in one metadata write; every writer that installs new cues uses it (`TranscribeFullService`
both branches, recovery replay, H10b repair, untranscribed-speech recovery, repetition recovery).
`putServiceTranscriptPath()` stays for re-pointing the same content (migration, screen).
`historic-import:regenerate-owed-sermon-text` now corrects the content stamp on reconcile, but
only after re-reading the held transcript and confirming it is still the one inspected. It also
reconciles held-back (unsettled-span) runs whose text already is the slice, without rewriting
anything for them. Dry run 11-07: **30 runs reconcile (25 settled + 5 held back), 0 texts
rewritten.** Short-talk sections carry the run-level hold only (talks store no text), so they
clear with their run. Remaining:
- 2057/4090/73105: their cuts change on application; re-extraction re-slices through
  `CreateSermonTranscriptFromService`.
- §4153 (1327) `sermon_evidence_incomplete`: 242 s at 1628–1870 s, where two banked
  untranscribed-speech recoveries both failed. A re-slice can't settle it; it needs new evidence (RA4's
  escalation budget), not RA2.
- `published_reference_contradicts_sermon` (963 §173549, 1066 §1689): both analyses are current
  and both contradictions are editorial (963 is an all-age Christmas talk on 2 Cor 9:15 published
  as the carol reading; 1066 expounds 2 Chronicles 1 *and* Colossians 2). Re-routed: RA2 only
  when the analysis is owed, otherwise an operator decision (as on 10-18 via `SaveSermonDetails`).
- Runs 894/930 (owed, no sermon) and 978/1144 (no recorded plan) carry no RA2 record.

**RA3 — Song boundary repair plus post-cut verification (largest measured opportunity).** Start
with the 130 trailing-content cases and classify the *actual rendered* defect: stale evidence,
removable unrelated speech, genuine continuing singing, instrumental ending, overlap or missing
source. Reuse `SongPublicationReviewPolicy`, `SongPublicationBoundaryEvidenceService` and existing
edge planners. Complete application routes for already-built split-song/music-window fixes
(1294's one-song ruling is settled), lyric extension and musical-introduction protection; do not
rebuild them or re-ask accepted cases. Compare each repair's planned and executed boundaries and
regenerate boundary evidence against the new media fingerprint before re-evaluating its reason.

Automatic resolution requires intact first/last sung lines and musical introduction/ending, no
unresolved second song, and compliance with E27/S11. A short duration alone neither proves a
fragment nor proves completeness. For short/partial sources, seek bounded corroboration; absence
of evidence remains unresolved. Adjacent same-song sections merge only through supported existing
rules/rulings and continuity evidence, never title equality alone. Preserve doxologies, medleys,
quiet introductions, repeated verses and speech/music overlap as counterexamples. Sound-treatment
and loudness failures use their existing repair/measurement stages. Removing a boundary concern
does not itself approve or publish the clip.

**RA3 measured 11-07 (read-only; nothing built).** Of 362 RA3 records over 275 sections, 125 are
`song_boundary_trailing_content`, from 130 sections (about 70 sections have only RA3 reasons
open). Scratch: `storage/scratch/ra2-20261107/trailing_*`, `tail_signal*`, `tails.txt`.
- **Evidence vs rendered clip.** The check judges the stored inclusive bounds: `asCut()` applies
  operator edge answers but not the planner's edge rules. 74 of 123 extracted clips end elsewhere
  (39 later, 34 partway into the tail). Re-judging against `CueSafeExtractionPlan::forSection()`
  drops 32 reasons, but **none of the 128 planned clips stops before its tail**. All 32 drops are
  the 5 s `CANDIDATE_END_TOLERANCE_SECONDS` cliff (147's end moved 0.14 s). Re-judging alone would
  hide 33 real holds: **rejected**. Judging the planned cut is still right, but only with the cliff
  replaced.
- **What the tails are** (from the decoded words; only the first 230 characters were read, so
  speech late in a tail can be missed): about 88 continuing singing (the wordless gap was an
  instrumental break, e.g. 147 is the second half of *Great Is The Lord*, not a prayer), 18 speech
  only ("Thank you. Please take your seats", a spoken benediction), 22 singing then speech, and
  1 decoded garbage (3182). Labels in `labels.json`.
- **Two defects, not one.** (a) Check precision: sung tails are held. (b) Planner recall: the
  spoken tails sit up to 60 s inside the song section, but the song-end rules (E24
  `speechOverMusic`, `songEndBySoundOrSpeech`) look only around the stored end
  (`SONG_END_LEAD`/`REACH`), so speech the structure left inside the song is never cut.
- **Signal not established.** The whole-tail classifier speech share separates sung (90th
  percentile 0.05) from spoken (median 0.2), but dilution misses 9 of 18 spoken tails at 0.2. The
  per-window peak flags 30 of 88 "sung" tails at 0.2, which is either label error (truncated
  reading) or speech next to the tail. Next: label from the full tail using word timings plus
  per-window classes, then a listening page for the cases that stay ambiguous. Only then propose
  (a) a sung-tail exemption and (b) an inside-section song-end search, each with a replay and
  counterexamples (doxologies, sung Amens: 1099, 2782).
- **Full-tail relabel (11-07, later):** reading the full decoded text changed 26 labels, so the
  230-character reading was unreliable. Now 83 sung, 22 sung then speech (SP), 19 speech,
  5 unclear, 1 garbage (`labels_full.json`). Words per minute (the `SungSpanInsideSermon` /
  `MistypedSungSections` measure) works here *inverted*. Whisper decodes congregational hymns
  densely (sung median 76 wpm), while spoken tails are a wordless outro plus a short "Thank you"
  (median 9). At <40: 16 of 19 speech, 2 of 83 sung. But 3 speech tails decode at speech rate
  (136468 benediction 60, 176320 46, 2164 43), and any whole-tail exemption (≥40 wpm and music
  ≥0.9) **also releases 15–18 of the 22 SP tails**, publishing a final "Shall we pray together?".
  The E24 cue-start classifier test finds 7 of 22 SP onsets and **0 of 19** speech tails (a cue
  opens before the line is said: "Thank you" reads speech 0.01), and fires on 3795's sung Amen.
  **Order: fix (b) first.** Extend `songEndBySoundOrSpeech`'s word-timed onset search to speech
  inside the section. Only then add (a) an exemption on what remains, re-measured on planned cuts.
- **Listening page published and answered 11-07** (https://claude.ai/artifact/WRdeYyjsBhJvTQFFih9RNN,
  27 questions; answers in `storage/scratch/trailing-tails-listening-20261107/answers/rulings/`,
  ids `<run>-s<section>`).
- **Fix (b) diagnosis (11-07, go given; nothing built).** In all 41 SP/speech tails, the planner
  bounds the song at a *later* speech cue (at or after the stored end) and cuts just before it.
  The spoken line inside the tail is kept as song, because `speechAfterSong()` takes an inside
  cue only where the classifier hears speech at its start (11-06 guard, 1311 §4931), which it
  almost never does here (`sp_diag.jsonl`). Two blockers stop a test-first build. (1) There is no
  word-level evidence: `OutputEdgeWordTimings::timingWindow()` decodes only the cues touching the
  edge ±1 s, and these lines are 5–30 s inside. (2) The text is doubtful: 10 of the tails' spoken
  lines are a lone "Thank you.", Whisper's commonest hallucination over music, where the
  classifier hears music. Those 10 are added to the listening page (now 27 questions). Next: the
  operator's answers, then a decode of a word-timing window from the last sung line to the
  stored end (local whisper; needs a go), then the rule test-first.
- **Tail answers (11-07, 27 rulings).** Results: 11 sung, 2 all speech, 9 sung then speech,
  5 other. Measured against the replay's stored and planned ends (`trailing_replay.jsonl`):
  - **Speech starts close to the stored end, not 5–30 s inside.** Each sung-then-speech note gives
    an onset 0.2–9.4 s before the stored end (669 2.0, 1435 0.8, 2187 1.7, 2904 4.4, 3182 0.2,
    3430 4.2, 3447 9.4, 136468 4.1, 176320 2.2). The inside cue that carries the words opens
    8–34 s earlier, over music (176320 "In just a moment…" opens 12 s early; 136468's
    benediction opens 8 s early). So blocker (1) is smaller than diagnosed. A word-timing window
    from about 12 s before the stored end covers every onset, so no window from the last sung
    line is needed.
  - **The 10 "Thank you." lines were real speech at the cue in 1 case.** That case is 1986, all
    speech. 5 are decoding errors over singing (1435, 1477, 2991, 3297, 136390). In 2 the real
    speech comes 21–34 s after the cue (3430, 3447). In 2 the song runs past the end (1780, 3427),
    and in 1 the tail holds the start of the next song (2639, from 26:13). Blocker (2) is
    confirmed: neither the cue text nor its start time is evidence of speech.
  - **New defect: the song section ends while singing continues (5).** 1780, 1915 and 3103 sing
    to at least the clip's end, 5–6 s past the stored end. 3427 and 961 continue beyond it. In
    1780, 1915 and 3103 the stored end sits on the start of the next speech cue, which opens
    early, the same mechanism as above. The planned cut ends 1.5–6 s short in these three.
  - **The planned cut is acceptable on 9 tails and wrong on 6 known ones.** Acceptable: 2187,
    3182, 3430, 136468, 176320, 1986, and 2639 (it ends 1.5 s before the next song). It keeps
    speech on 669 (+4 s), 3447 (+5 s) and 2164 (+9 s, no risk raised). It drops singing on
    2991 (22 s), 2904 (12 s) and 1435 (4 s), all on the `timed_transcript_wordless_gap_before_final_cue`
    or inclusive bases. The planned check still flags 7 of the 11 all-sung tails (check
    precision, defect 1).
  - Next: a word-timing decode of [stored end − 12 s, stored end + 8 s] on the 41 SP/speech tails
    and the 5 song-continues sections (local whisper; needs a go). Then the onset rule
    test-first, judged against these 27 rulings.
- **Word-timing decode (11-07, read-only, `storage/scratch/tail-words-20261107/`).** Covered 55
  sections: the 41 SP/speech tails, the 5 song-continues sections and all 27 ruled. 2174 (run
  1145) has no audio.
  - **A window over 30 s is unusable at the edge.** Whisper joins its two chunks 30 s in. Words
    before the join were dropped (3430 lost all its speech), and the first word after it snapped
    to the join (+6.1 s in 9 sections). Even single-chunk windows stack words at their own edges,
    so any word within 0.25 s of a window edge is ignored. The windows used are
    [end − 22, end + 6] (`words2.jsonl`) and [end − 12, end + 6] (`words3.jsonl`). The 18 s window
    did worse: it missed 2904 and 669.
  - **Over music, words smear.** Whisper stretches words back across the singing ("moment"
    2.5 s; 3447's "number of you" 15 s), and decoded pace does not separate singing from speech.
    Sung lines decode at 2.7–3.8 words a second, speech at 3.1–5.7.
  - **Candidate rule (`rule.py`).** Take the last run of 3+ words, each ≤1 s, with gaps ≤1 s,
    starting before the stored end. The classifier's 5 s window at its start, or the next, must
    read speech ≥0.5. Join an earlier qualifying run within 3 s, then cut 0.5 s before the start.
    On the 27 rulings: 669 (+2.2 → −4.0), 1435 (−5.0 → −0.5) and 2904 (−16.3 → −4.0) are fixed.
    136468, 176320, 2187 and 3182 stay within a second of the ruled onset. 3430 and 3447 are
    missed (Whisper lost the speech in both decodes; the planned cut stands). No all-sung tail
    moves (336237 fires at +0.4, after its end). The parameters were chosen on these same 27
    rulings.
  - **Unruled:** the rule fires on 24 of the 31 decodable tails and moves the cut ≥0.5 s on 21.
    That includes 3795 by −13.1 s (a doxology after the song, classifier speech 0.88: spoken or
    sung?). The 14 moves of ≥1 s are on a listening page,
    https://claude.ai/artifact/FwEwZTpnr4MhBe2NBcB2kH (`storage/scratch/tail-onset-listening-20261107/`,
    `answers-map.json` maps earlier/later to planned/rule). The page has no answers yet.
  - The 5 song-continues sections are not addressed. Their decodes show a wordless outro after
    the last lyric, then speech, and the song end needs extending, not shortening. That is a
    separate fix.
  - Next: the operator's answers. If the rule holds, build it test-first in
    `songEndBySoundOrSpeech` with a durable decode window kind in `OutputEdgeWordTimings`.
- **Endings answered (11-07, 14 rulings; `tail-onset-listening-20261107/answers/`).** Rule
  right 3 (1073, 1521, 2303), planned right 2 (1089, 3796), either 7, neither 2 (3795: the
  earlier ending still has a spoken "Amen"; 1897: even the earlier one has "Well let's…").
  - Three times the rule ended too late: a word before the run is real speech, decoded as a
    smeared word (1089 "this" −5.7, 1897 "to" −4.5) or as a lone word (3795 "Amen" −13.7, 1.4 s
    before the run). Extending back through every non-music window fixes 1089 and 3795, but it
    cuts 11 s of 2904's quiet singing, which also reads as neither music nor speech (E25). The
    same applies to a "move later than planned only across music" guard: it fixes 1089 and
    breaks 2904. No signal here separates 1089 from 2904.
  - **Rule v3a (`rule3.py`, `onset3`):** v1, extended back only through words whose classifier
    window reads speech ≥0.5 (gap ≤3 s). Only 3795 changes, to −14.2. Across all 41 rulings it
    moves 20 cuts. Rule right where planned was wrong: 7 (669, 1435, 2904, 1073, 1521, 2303,
    3795). Planned right where the rule is wrong: 2. 1089 keeps about 5.5 s of speech ("…this
    year to the Lord"), and 3796 ends about 2 s before the planned cut, losing the end of the
    singing (its stacked "Do you please sit down" is timed early). 1897 is wrong both ways, the
    rule less so. Either is fine on 7, and 4 are within a second of the ruled onset. Unchanged
    misses: 3430, 3447, 1986, 2164. No all-sung tail moves.
- **Kept looking (11-07, operator: "keep looking").**
  - The timeline's `singing` score does not separate 2904 from 1089: both read about 0.02 speech,
    about 0.04 music and 0.000 singing before the speech.
  - **Cross-window agreement (`words4.jsonl`, `consensus.py`):** seven 12 s windows 3 s apart over
    [end − 22, end + 8]. A word counts when two windows agree on it (same text, starts within
    0.4 s, ≥1 s from both edges, ≤1 s long). This removes the edge stacking and the smearing.
    3430 is found for the first time (−3.9 against ruled −4.2), and 2904 lands at −3.7 (−4.4),
    176320 at −2.3 (−2.2). The first word or two of an utterance usually drops out (136468 by
    1.4 s, 2187 by 0.8 s), and 3796 and 669 have no agreed words.
  - **Rule v5 (`rule5.py`, gate from `score_all.py pure`):** an agreed-word run (≥3 words, gaps
    ≤1.5 s) starting before the end. In at least one classifier window over its first 2 s, speech
    is ≥0.5 and music <0.5. The cut is the run start − 1.5 s. When no agreed run passes, fall back
    to v3a (with the same pure gate), then to the planned cut. A cut is never moved later than
    planned through windows that are all pure speech (1986).
  - **The pure gate matters.** With speech-only, both v3a and v5 move 3 of the 74 decodable
    sung-labelled tails earlier. In 2819 the sung "O Church of Christ rejoice" sits in a window
    reading speech 0.54 with music 0.55; 3811 is "your Holy Name"; 3546's words are stacked.
    With the pure gate, **0 of 74**.
  - **v5 (pure) on the 41 rulings: 5 bad**, against 10 for the planned cut (1780 excluded from
    both: song continues, separate fix). It fixes 176320, 3182, 2904, 3430, 1435 and 1073, and
    669 goes from keeping 4.2 s of speech to losing 2.0 s of outro (at the limit). 3796 now
    stays planned (right). It makes one cut worse than planned: 1089, where the onset falls
    between the rule's −3.8 and the planned −6.2. Still wrong: 2303 (no pure run; the planned cut
    stands, the old rule's −3.1 was right), 1521 (−6.5; the margin overshoots the ruled −5.5),
    and 3447 (keeps 5.1 s).
- **Kept looking once more (11-07, `rule6.py`, toggles via env).** Nothing beats v5 (pure gate).
  - **1089 is probably right under v5, not a miss.** Each window that starts mid-music pins an
    utterance's first word to its own start, but the window starting at −4 places "I want to
    dedicate" at −3.3, so v5's −3.8 cut leaves the speech out. The ruling only says −6.2 beats
    −0.8, and −3.8 lies between. It counts as untested, not wrong.
  - **Lead-in words from windows that do not pin them** (onset = their median, cut − 0.5): this
    moves 3430 back onto sung words (cuts 3.4 s). It is not kept.
  - **The 28 s decodes as extra voters:** their stacked words agree by chance with pinned words
    elsewhere (336237 cuts sung, 3182 cuts 2.4 s, 216616 a new sung false move). Not kept.
  - **Gate over 3 s instead of 2:** no change. 2303 never forms an agreed run (only one sliding
    window decodes it cleanly).
  - **Singing-aware gate** (also pass speech ≥0.6 with singing <0.01: speech over an
    instrumental outro reads singing 0.000, while 2819/3811's sung lines read 0.039–0.048): this
    fixes 2303, but the v3a fallback then fires on stacked words in 3796 (ruled planned) and 3546
    (sung-labelled). It is a wash and is not kept. Stacked word groups are right in 136468/2187
    and wrong in 3796/3546; no signal here tells which.
- **v5 BUILT (11-07, operator: "build it").** `SongTailSpeechOnset` holds the rule (windows,
  agreement, pure-speech gate, wide fallback, never later than planned through speech alone).
  `CueSafeExtractionPlan::songEnd()` asks it after the existing rules (now `songEndByCues()`), and
  its cut replaces theirs with reason `song_end_tail_speech_onset` (the replaced decision is kept
  under `replaced`, with a 1.5 s fade). `PrepareOutputEdgeEvidence` banks the eight tail windows
  (`window_rule` `song-tail-slide-12-step-3-v1`) for every song before the song cuts are planned.
  - The rule reads the decoder's **unjoined tokens** (`OutputEdgeWordTimings::read()['tokens']`,
    new), because joining a punctuation token stretches the word before it. With joined words,
    669 and 3795 lost their fixes ("together." ran over 1 s).
  - Re-scored as built, on the scratch decodes (`php_rule.php`): it matches v5 on every tail
    except 136468. There the window between the cuts reads music 0.4989 (rounded to 0.50 in the
    scratch analysis), so the planned −5.25 stands, within the ruled −4.1's 2 s. 0 of 74 sung
    tails move.
  - **Evidence is optional.** Without the tail windows banked, the earlier decision stands, so no
    run's plan fails. The windows are decoded by the edge step, so they arrive with the rest of
    the edge step (runbook §4.2, the round's first stage), not before.
  - **Not measured: song ends outside the 130 trailing tails.** It applies to every song end once
    its windows are banked. The round's redraw listing must show the `song_end_tail_speech_onset`
    moves on non-trailing songs before they are trusted.
  - **Not changed: the next item's start.** `afterSongSound()` only moves a start later, and this
    reason is not in its list, so speech the song no longer keeps does not reach the next item's
    clip either, where that item starts at the stored boundary. This is unchanged from before
    and stays open.
  - **Remaining misses and what they would need:** 1521 and 2303 start speech over an instrumental
    outro, in mixed 5 s windows (finer classifier windows). 3447's "please sit down" is 5 s
    before the next speech, over music (a merge across music). 669 loses 2.0 s of outro (at the
    limit).
- **Defect (a), check precision: a lyric-ended tail (11-07, read-only, nothing built;
  `storage/scratch/tail-lyrics-20261107/`).** Each tail cue was matched against its own song's
  `lyrics_plain` with the existing readers (`SongLyricsOutsideSection::wordPairs`, or ≥2
  `SongLyricIdentityCheck::contentWords` with half or more in the lyrics). All 130 sections have a
  song with lyrics.
  - **Signal:** "the last content cue in the tail is the song's own lyric" holds for 67 of 83 sung
    tails, 2 of 22 SP (3430, 3795), 0 of 19 speech and 4 of 5 unclear. The sung misses are sung
    Amens (1099, 1680, 2782, 2304) and garbled last lines.
  - **Guard: the last lyric cue must be ≤12 s long.** Whisper stretches its final cue to 30 s over
    the outro, and speech hides in it: 2187 (ruled speech at 38:57), 3430 and 669. With the guard
    the rule releases **53 of 83 sung tails and 0 of the 46 others**. Against the 27 tail rulings,
    no ruled speech is released. Pairs alone (no word-share) release 39.
  - **The same rule cannot see a song that carries on past the cut.** Of the 4 released sections
    that have rulings, 3 are ruled "song continues" (961, 1915, 3103). Only 336237 is plainly
    right. The singing after the cut has no decoded words, and the classifier's music share just
    after the stored end does not mark it either (1915 reads 0.0, while 29 of the 49 unruled
    released sections read ≥0.5). The trailing hold on these is coincidental (it fired on an
    earlier instrumental break), but releasing it would leave a short clip with no hold. The
    5 song-continues sections stay the separate fix noted above.
  - **Listening page (11-07):** https://claude.ai/artifact/C5NUzCJsTdG9245ov3qkar
    (`storage/scratch/song-end-listening-20261107/`, `rulings`, ids `<run>-s<section>`). A
    stratified 16 of the 49 unruled released sections: 8 with music after the stored end, 8
    without. It asks whether the planned cut ends right, is cut short, or keeps speech.
  - **Answered 11-07 (16 rulings; the page was rebuilt as A = the clip's ending with the planned
    fade applied, B = the 12 s after it).** No clip keeps speech (0 of 16). Every
    `song_end_silence` end is right (6 of 6: 862, 1087, 2168, 3041, 4046, 4713). Every fade end is
    cut short (10 of 10): 7 `song_end_speech`, 3 `song_end_fade`, and 147, which has no replayed
    edge. In 9 the outro's last note rings into the first second after the cut. In 3282 it rings
    for 6 s, and in 4623 the song's last word is after the cut (speech starts 3 s later).
  - **Mechanism: a stretched first spoken word.** The banked edge decode stretches the first spoken
    word back over the last note: "I" 1.84 s (1814), "Oh," 1.92 s (1572), "Let's" 1.75 s (4623),
    "It's" 1.12 s (175597), "Oh," 5.9 s (2513), "Please" 0.84 s (796). `song_end_speech` cuts at
    `cutInGap()`, 0.1 s before that word's start, so the fade (E7) takes the note. E24 places the
    cut at the speech onset; the onset is what is wrong, not the fade.
  - **Corpus (final replay, `smear_census.jsonl`):** the first word at a `song_end_speech` cut has a
    median length of 0.56 s. It is ≥0.6 s at 154 of 329 cuts and ≥1 s at 82. At `song_end_fade`
    cuts with a word there, 62 of 117 are ≥0.6 s. This is a weekly defect, not a historic one,
    and nothing holds it. Length alone does not separate it: 2819's 0.59 s and 3886's
    zero-length stacked "We" were also cut short.
  - **For the exemption:** this defect is in exempt and unheld clips alike, so the exemption
    neither causes nor hides it. The song-continues cases (961, 1915, 3103: seconds of singing
    after the cut, an early-opening speech cue) remain separate.
  - Next: fix the speech onset at fade cuts first (find where the spoken word really starts,
    measured on these 10 plus the RA3 tail rulings), then the exemption on what remains.
- **Fade-cut onset: level rules measured and rejected (11-07, read-only,
  `song-end-listening-20261107/rise_rule.py`, `levels_census.jsonl`).** Scored on the 10 answers
  and on the latest `edge-rulings.json` song-end ruling at each fade cut (97 sections).
  - In the levels, speech shows as a sharp rise after the outro decays (+1.7 s 1814, +1.7 1572,
    +1.5 147, about +1.5 2819, +0.8 3886, +1.3 175597, +1.2 796). Of the other 3, 3282's next item
    is a song, 4623 is loud music throughout (speech at +2.9), and 2513 has no rise.
  - **Plain rise rule** (≥8 dB over the 0.3 s low, ≤3 s ahead, cut at the low): moves 303 of 576
    fade cuts (median 1.1 s) and breaks 30 ruled-right ends. Rejected.
  - **Gated on a stretched first word** (≥0.6–1.0 s, rise inside it): fixes 2 of 10 (1814, 1572)
    and breaks 3–5 ruled-right ends (canary-13 1221 §2719 and 1304 §4884, 1294 §166088, 1198
    §2484). Rejected. 3886's and 2819's first words are not stretched (the decode stacked or
    dropped them), and 796's and 175597's rise falls after the stretched word ends.
  - 1814's older `keep` (queue sample 10-24, "song") answered whether the tail was song. It is not
    an edge ruling and does not conflict with "cut short".
  - Next candidate: v5's cross-window agreed words, used *after* the cut. The edge step already
    banks the 8 tail windows over [end − 22, end + 8] for every song, so this needs no new
    evidence in the round. Measuring it needs those windows decoded for the 10 answered sections
    and the ruled fade-cut ends (local whisper).
- **Agreed words after the cut: measured; the evidence cannot separate the two groups (11-07,
  `song-end-listening-20261107/decode5.php`, `words5.jsonl`, `agreed_rule.py`).**
  - **Windows:** four 12 s windows from cut − 9/−7/−5/−3 s (one Whisper chunk each, well under
    28 s). Two-window agreement with a 1 s edge margin covers cut − 6 to cut + 6. 103 sections
    (9 answered, 94 ruled), 0 errors.
  - **Production coverage gap:** the banked tail windows sit at the stored end
    ([end − 22, end + 8]), so they reach two-window agreement only to end + 5. 59 of 576 fade
    cuts lie beyond that (up to +27.9 s), and a build would need windows on the cut.
  - **Agreed speech starts about 1 s after the cut in both groups.** In the cut-short answers it
    starts at +0.94 to +2.0 s; in the 57 ruled ends with a run, the median is +1.07 s
    (quartiles +0.72 to +2.06). A rule moving the cut to onset − 0.3 s moves 5 of the 9 answered
    ends and breaks 32–35 ruled-right ends (canary 13/15; the 10-20, 10-21 and 10-24 pages).
  - So today's "cut short" and those earlier "right" rulings describe the same kind of ending. Per
    "rulings are evidence", this is re-asked with clips: the A/B page
    https://claude.ai/artifact/DPy8bRhbWWBa4Cvc8gxQBF (`storage/scratch/song-end-compare-20261107/`,
    `answers-map.json` maps A/B to current/later). 13 pairs: 5 of today's and 8 ruled right,
    each the last 12 s with the pipeline's fade. If the later ending wins generally, the earlier
    rulings were acceptable, not best, and the rule is worth building. If not, today's answers
    were stricter than the standard.
  - **Answered 11-07 (13 pairs):** later 2 (2819; 3010, ruled `keep` before), current 2 (1508,
    175130, both ruled right before), either 9. Operator: "Where either is fine I prefer the
    longer cut." That gives later 11, current 2. So the earlier rulings at these cuts were
    acceptable, not best.
    **E21 is unchanged.** Operator 11-07: "Either means either. I don't want a blanket rule that
    later of the either options is better. But here on song ends that is generally the case. The
    aim is for everything up to the first spoken word to be in the song." That is E24's target
    (speech belongs to the next item), not a tie-break.
  - **The 2 where current wins already have speech at the cut.** The planner cut in the pause
    between two spoken sentences ("…sit down" / "I'm going to leave"; "Let us pray together." /
    "Let us just close with"). The agreed run is the *second* sentence. Raw decoded words cannot
    guard this: 3010's "in prayer" at +0.2–1.3 s is not speech (operator: "I can't hear any
    speech in the gap"), and it never agrees between windows.
  - **Guard: music at the cut.** In the classifier window holding cut + 0.5 s, music reads 0.02
    (1508) and 0.25 (175130); in every later/either pair it reads ≥0.48 (3010 0.56, 1814 0.48).
    "Music < 0.3 means no move" blocks those 2 and 8 ruled ends where the music had already stopped
    (0.01–0.02: 3304, 3598, 4876, 4858, 1895, 2694, 3524, 4648). After the guard, 27 ruled
    `keep`/`either` ends still move later. In the A/B sample every guarded move on a ruled end
    was later or either (2719, 4884, 2718, 3010, 3734, 4685), so they read as acceptable, not best.
    Parameters were chosen on these 13 pairs. A build must replay all 576 fade cuts and put a
    stratified sample of the moves on a listening page before it is trusted.
- **Fade-cut onset BUILT (11-07, operator: "Yes, start"; uncommitted).** `SongEndSpeechOnset`
  (rule `song-end-slide-12-step-2-v1`, reason `song_end_agreed_speech_onset`):
  - **Windows:** four 12 s windows on the cut (cut − 9/−7/−5/−3 s).
  - **Rule:** the first run of ≥2 agreed words from cut − 0.5 s, cut at its start − 0.3 s, only later.
  - **Guard:** nothing moves where music < 0.3 in the classifier window at cut + 0.5 s.
  - **Shared agreement:** v5's cross-window agreement moved to `AgreedEdgeWords`, which
    `SongTailSpeechOnset` now uses unchanged (its 10 unit tests pass).
  - **Planner:** `CueSafeExtractionPlan::songEnd()` asks it only when v5 does not fire and the
    decision is `song_end_speech` or `song_end_fade`. The fade is recomputed from the decision's
    new `last_sound` (E7), and the replaced decision is kept under `replaced`.
  - **The next item still starts at the replaced cut** (`afterSongSound()`): agreement can miss the
    speech's first word (796's "Would you"). The two outputs overlap by the moved second (E27).
  - **Banking:** `PrepareOutputEdgeEvidence` banks the windows on each fade cut after the song plans
    (at the replaced cut where the rule already moved it), before the sentence check. Without them,
    the old decision stands.
  - **Scored as built on the 103 decoded sections** (`php_rule.php`): it matches the scratch scorer
    except 3131 (0.07 s; a window trimmed at the recording's end). All 13 A/B pairs behave as heard.
    Of the ruled ends, 27 met `keep`/`either` rulings now move later (acceptable, not best; to be
    heard), 2 unmet rulings become met, and 1 unmet ruling moves and stays unmet.
  - **Ruled-endings fixtures are not re-captured.** They bank no cut windows, so the rule stays
    inert there. Re-capturing would turn the 27 moves into fixture failures before they are heard.
  - **Corpus replay (all 576 fade cuts decoded, 0 errors; `php_rule.jsonl`):** 246 move later.
    The median move is 1.4 s, p90 3.5 s, max 5.4 s: under 0.5 s 29, 0.5–1 s 74, 1–2 s 61,
    2–4 s 62, ≥4 s 20. That is wider than the A/B pairs (0.57–1.76 s), and the long moves are the
    risk (the agreed run may be a later sentence).
  - **Listening page:** https://claude.ai/artifact/FeRiRZuCdxy2DgaEKaz47R
    (`storage/scratch/song-end-moves-20261107/`, `answers-map.json`). 20 unheard moves,
    stratified by size (3/3/4/5/5), current versus the rule's ending, each the last 12 s with a
    fade. The later fade is approximated as min(4, fade + move); it is exact unless the old fade
    was raised to the 1.5 s minimum.
  - Full suite green (11,100 tests), Dusk 63 green, PHPStan and Pint clean. Next: the answers. A
    size cap or a stricter run would come from them.
  - **Answers (11-08, 20 of 20; `answers/rulings/`):** later 2 (3131, 3695), either 10, current 4
    (828 +5.2 s, 2312 +4.4 s, 3639 +4.2 s, 336053 +2.1 s), neither 4. By size: under 2 s, no
    current; 2–4 s, 1 later, 2 either, 1 current, 1 neither; ≥4 s, 3 current, 1 either, 1
    neither, never later. In the rejected long moves the speech's first phrase ("Please sit
    down", "Let's pray") was decoded but not agreed (stacked or stretched timings), so the run
    found was the next sentence.
    - A words-only guard (text heard in two windows, at any timing, between the cut and the run)
      was scored and rejected: it blocks 17 of 20, including both preferred moves. 336053
      (current) and 3695 (later) have near-identical decodes ("Please sit down" then "and let's
      …" at +2.2–2.4 s), so no word rule separates them.
    - **Neither notes:** 1305 and 1354 want about halfway; 1353 says both fade the last sung word;
      1305 and 1354 say the earlier ending fades the last sung word too. This is about how the fade
      starts, not where the cut is. 1259: the speech comes straight after the last sung word, so
      it is a hard cut or speech over the outro.
  - **4 s limit BUILT (11-08):** `SongEndSpeechOnset::MOST`; a move of 4 s or more keeps the cut.
    It cancels 20 of the 246 corpus moves, leaving 226. Unit test from 1168 §2312.
  - **Fade start measured (11-08, `storage/scratch/song-end-fade-20261108/plans.jsonl`, all 576
    fade cuts):** the planner's last sung sound is within 1.5 s of the cut in 371 (within 0.5 s in
    287), so E7's 1.5 s minimum starts the fade before it. Often it is the cut itself: the decoded
    sung word is stretched to the speech. Elsewhere it is too early, because the transcript missed
    the last sung line (4461: −3.7 s, though "Glory to you, O Lord" is sung up to −0.8 s). Agreed
    cut-window words find a sung word in only 156 of 576, so they cannot place the last note.
    - The moves page approximated the later fade as min(4, fade + move). Where the old fade had
      been raised to 1.5 s, that started the later fade up to 2 s earlier than the build would
      (336053: −1.5 s played against +0.58 s built). 4451's "both fade the last word" is real
      for the current ending.
  - **Fade listening page:** https://claude.ai/artifact/3rvQUS5YRYBuCTAoE2ddLD
    (`song-end-fade-20261108/`, `answers-map.json`). 11 short-gap endings (8 heard before, 3
    new) at their built cuts, each with 1.5 s / 0.75 s / 0.3 s fades in random order, plus the
    4 s after. A shorter minimum would amend E7.
  - **Fade answers (11-08, 11 of 11): a shorter fade is rejected and E7 stands.** 8 answered:
    all fine 5 (2 of them "longer better"), 1.5 s 3 (1 "longer better"); a shorter fade was never
    preferred. The fade takes the last word only where the cut itself is too early:
    - 828 needs about 1 s more and 3891 about 1.5 s more. Both are long moves that the 4 s limit
      now leaves at the old cut; on the moves page, 3891 was "about halfway".
    - 4451: the speech starts straight after the last sung word, so any fade before the cut takes
      the word ("not sure what to do"), as 3234 on the moves page did.
  - **4 s limit REMOVED (11-08, E28):** "Arbitrary time limits seem wrong." The rule moves cuts as
    built (246 of 576). Next: identify the last sung word and the first spoken one; fades may run
    over the speech; overlap is fine.
  - **Evidence step 1, DTW word times (11-08, `storage/scratch/song-end-dtw-20261108/`):** a second
    whisper-server with `--dtw large.v3.turbo --no-flash-attn` (flash attention silently disables
    DTW). `t_dtw` marks a word's end (median 0.03 s from whisper's end on clear speech). The median
    number of agreed words per section rises from 7.5 to 12. On the 23 heard sections decoded first,
    the rule is right on 20 (17 with the current timings). The long moves now find the first phrase
    (2312 +0.46, 3891 +2.00, 4461 +1.40, 3879 +0.52, 828 +1.67, against a heard +1). Misses:
    3695 early, 336053 late.
    - **Corpus decode done (576, 0 errors; `score.py 0.8`).** A DTW word starts at the previous
      word's end, or 0.8 s before its own end after a pause. On all 31 heard sections the rule is
      right on 28 with DTW, against 25 with the current timings (0.6 s gives 26).
      - Misses: 3010 early (+0.06 against a heard +1.07; the operator heard no speech in the gap),
        3695 early, 336053 late.
      - Corpus moves: 238 (246 now), median 0.72 s (1.4), p90 3.1 s (3.5), ≥4 s 10 (20).
      - Against the current timings, 168 sections end more than 0.5 s earlier, 58 more than 0.5 s
        later, and 350 within 0.5 s.
  - **Target logic (operator, 11-08):**
    - At a clear silence after the music, the song ends at the silence.
    - With an outro and then talking, the outro fades from the end of the last sung word to the
      first spoken word.
    - When the talking starts at once, the fade runs over the speech until the outro has finished,
      not for a fixed time.
    - Open: a long outro (fade all of it, or play on and fade at the end?); music under a prayer
      (underscoring); the song continuing after speech.
  - **Vocal separation (Demucs htdemucs, two stems, about 3 s of CPU per 24 s clip;
    `song-end-separation-20261108/`):**
    - The instrument track shows the outro ending under speech: 4451 by +1.9, 3891 by +5.4, 828 by
      +1.9.
    - The voice track shows a pause between singing and speech that the mix hides (3891: 0 to
      +2.7).
    - 3234 is singing, speech ("Let's remain standing, because"), then the next song ("All heaven
      declares").
    - The operator proposed taking the speech out of the voice track instead of fading. Page
      https://claude.ai/artifact/XZ5CGHMdyGKtgJW6ETByf7 compares current / fade logic / speech
      removed (4451, 3891; 828 has two versions).
    - If removal is adopted, it removes only speech positively identified as speech; the lyrics
      protect sung words.
    - **Answers (11-08, "seems promising"):**
      - 3891: all fine ("C [removed] could do with a fade to tidy up").
      - 4451: none; removal "is promising, but could probably do with a fade to deal with the
        leftover sounds where the speech has been removed".
      - 828: the fade logic (end at the silence).
      - Round 2 on the same page: removed, against removed with the outro faded from the first
        spoken word to the outro's end.
      - Round 2 answer (operator): the fade is better than none, but starts too late: "if you start
        a fade on the first spoken word, the first sound of the speech is still quite audible".
        Start it on the last sung word, with a maximum length ("it doesn't make sense to fade out a
        whole musical outro unnecessarily").
      - **Fade rule (operator, 11-08), for speech over an outro:** fade from the end of the last sung
        word to the end of the outro. If the last sung word is more than 4 s before the speech,
        fade from 4 s before the speech instead. The 4 s caps how long before the speech the fade
        may start, not the fade's length.
      - Round 3 plays this rule against round 2's fade. For 3891 it is 0.1 to 5.4; for 4451, 0.1 to
        1.9. A first draft with a 4 s maximum length was replaced before it was answered.
      - **Round 3 answers:**
        - 3891: the operator's rule is right, against the round 2 fade.
        - 4451: can't tell. "I don't think the fade is going to rescue this one unfortunately.
          We might have to accept it." Where the speech follows the singing at once, the ending is
          an accepted imperfection, not a target.

**RA3e — Song ends that run into speech: build plan (11-08, operator: "plan and then implement it
yourself and then commit to master").** Implements the target logic heard on 11-08 (§4.1d above;
E28, and E29 below). Scope: song ends whose cut is `song_end_speech` / `song_end_fade` (576 in the
corpus). The other song-end reasons are unchanged. Each phase is committed on its own, with its
tests green.

1. **DTW word times for the cut decodes.**
   - Infra: a second whisper-server, `com.crockenhill.whisper-aligned-server`, on :2025, run with
     `--dtw large.v3.turbo --no-flash-attn` (flash attention silently disables DTW). Config:
     `media-processing.transcription.local_whisper_aligned_url`, env `LOCAL_WHISPER_ALIGNED_URL`.
   - Data path: `transcribeEdgeWindow($path, aligned: true)` sends the request there and keeps each
     word's `t_dtw` as `aligned_end`.
   - Evidence: `SongEndSpeechOnset` windows carry `word_timing: dtw`. Identity and `read()` require
     it, so DTW decodes never mix with plain ones. Tokens keep `aligned_end`.
   - `AgreedEdgeWords` times a word from its aligned end: it starts at the previous word's end, or
     0.8 s before its own end after a pause. `RULE` becomes `song-end-slide-12-step-2-dtw-v2`.
   - Pass: the heard sections match the scratch scorer (28 of 31).
2. **Vocal separation evidence.**
   - Dependency: Demucs (htdemucs, two stems) in both Dockerfiles, with its weights baked in. The
     local containers get it by pip until they are rebuilt.
   - `scripts/separate_song_end.py <audio> <start> <end> <out-dir>` writes the instrument track
     (FLAC) and JSON levels, voice and instruments in dB every 0.1 s, plus the model and revision.
   - `SongEndStems` runs it on cut − 8 s … cut + 16 s and banks both as service artifacts.
     `PrepareOutputEdgeEvidence` banks it for every fade cut, after the cut decodes.
3. **The decision (`CueSafeExtractionPlan`).**
   - Inputs: the first spoken word S = the agreed run's start (`SongEndSpeechOnset`); from the
     separated tracks, the last sung word L and the outro end E.
     - **L** = the end of the voice track's last activity before S, followed by a quiet of at
       least 0.3 s. If there is no such quiet, L = S: the speech follows the singing at once.
     - **E** = the first time after L when the instrument track falls 25 dB below its level over
       the 3 s before L, and stays there for 1 s.
   - **Silence** (E ≤ S): the song ends at E, with a 0.1 s fade. `song_end_outro_silence`.
   - **Speech over the outro** (E > S): the song ends at E. From L the voice track is replaced by
     the instrument track (0.15 s crossfade), and the sound fades from max(L, S − 4) to E.
     `song_end_outro_under_speech`, with `voice_removed_from`.
   - **No separation banked:** the agreed-speech cut as now.
   - The next item still starts at the replaced cut (E28: overlap is fine).
4. **Rendering.**
   - `extractMedia()` takes the voice removal: the instrument file and the offset in the last span.
     It builds that span's sound as the original up to L, crossfaded to the instruments, before the
     loudness treatment and the fade.
   - `forSection()` carries it as `audio_voice_removal`. A changed removal re-extracts the
     candidate, as a changed fade already does.
5. **Measure and record.**
   - Replay on the heard sections: 3891, 4451 and 828 must reproduce the heard boundaries.
   - Count the corpus split: silence / speech over the outro / no evidence.
   - Register E29, then the full suite, Dusk, PHPStan and Pint, then commit.
   - Still open: music under a prayer (underscoring); the song continuing after speech; the lyric
     check that protects sung words from removal (removal starts only at L, which the voice track's
     quiet places, not at a non-lyric word).

   **Built 11-08.**
   - **Phase 1 committed (`0fc461f85`).** The production class matches the scorer on all 576 DTW
     decodes (`song-end-dtw-20261108/php_rule.jsonl`), 28 of 31 heard right.
   - **Launch agent: loaded by the operator 11-08** (:2025, DTW on, reachable from Docker). The Sail
     image was rebuilt with demucs 4.0.1. The session could not install launch agents. The plist is
     `scripts/launchd/com.crockenhill.whisper-aligned-server.plist`; load it with
     `cp scripts/launchd/com.crockenhill.whisper-aligned-server.plist ~/Library/LaunchAgents/ &&
     launchctl load ~/Library/LaunchAgents/com.crockenhill.whisper-aligned-server.plist`. Until
     then, aligned cut decodes refuse and those song ends keep their planned cut.
   - **Phase 2.** demucs 4.1.0 needs `sphn`, which has no Linux wheel, so both images pin 4.0.1
     (same htdemucs weights, `955717e8`). The running containers got it by pip, with weights in
     `/opt/torch`. The container separates 24 s in 13 s.
   - **Phase 3, as built.**
     - The talking starts where the voice track comes back (at least 0.2 s of voice) within 1 s
       of the agreed onset. 828's onset was 0.7 s early against its voice.
     - The singing stopped where the quiet before it began, if that quiet lasts at least 0.3 s.
       Voice blips under 0.2 s are skipped.
     - The outro has ended when the instruments stay 20 dB below their level over the 3 s before
       min(L, cut) for 1 s, or until the talking, if that comes sooner (talking leaks into the
       instrument track). Plan step 3 said 25 dB; 828's outro fell only 20 dB before the talking.
     - On the separated heard ends: 3891 under the speech (L 0, talking +2.8, end +4.3); 828
       silence at +1.8 (heard about +1.9); 2312 under the speech, faded from 4 s before the
       talking. 4451's aligned decodes find no onset after its cut, so it keeps its cut.
     - The ending keeps reason `song_end_agreed_speech_onset` and adds `song_end_outro`
       (`silence` / `under_speech`), `speech`, `last_sung` and `outro_end`.
   - **Phase 4.** `extractMedia(voiceRemoval:)` crossfades the recording into the instrument track
     over 0.15 s, before treatment and the fade. A real-ffmpeg test checks that the recording's
     tones give way to the track's, by more than 20 dB both ways.
   - **Corpus split (11-08, `song-end-outro-20261108/corpus_eval.jsonl`).** All 238 fade cuts whose
     aligned decodes find an onset were separated on the host (mps, about 3 s each, 0 errors):
     - **Under the speech: 126.** End median +3.1 s (p90 +6.3, max +14.8). Fade median 3.65 s
       (p90 6.4, max 17.4). In 24 there is no pause before the talking.
     - **Silence: 107.** End median +0.8 s (p90 +2.8). 19 end before the planned cut.
     - **No ending (underscoring): 5.**
     - Time the outro runs on after the talking starts: under 2 s 82, 2–4 s 29, 4–8 s 12, 8 s or
       more 3. Those long ones are the open underscoring question; E28 rules out a time limit,
       so they wait for the operator's ear.
   - Full suite green (11,122 tests, the same 163 PHPUnit notices as before); PHPStan and Pint
     clean.
   - **Rendered-endings page (11-08):** https://claude.ai/artifact/RTt8A25Do85ydYyMaPUbhE
     (`song-end-rendered-20261108/`). 18 unheard ends: 6 under the speech, 6 with the outro running
     4 s or more under the talking (the 3 longest included), and 6 at a silence (2 before the
     planned cut).
     - Rendered as `extractMedia` would: the 0.15 s crossfade into the instrument track, the fade
       from max(L, S − 4) to E, a 0.1 s fade at a silence.
     - A = the ending as published, B = the 5 s after.
     - **Answers (11-08, 18 of 18):**
       - Under the speech 6/6 right; silence 6/6 right.
       - Long 4/6 too long (1966, 2031, 173622, 3926; 1966 "outro ends about 69:39" = cut + 2.6
         against E + 14.8); 3769 and 3627 right.
       - Operator: the long ones leave removed speech over near-silence, which sounds bad.
       - Operator: some silences are the recording itself cutting from music. Explore a fade.
     - **Cause, long:** under talking, the instrument track carries short spikes of leaked speech, so
       the strict 1 s all-quiet test only passed in pauses. Built (uncommitted): once the talking
       starts, a second is quiet when half its frames are 20 dB down. Also fixed a float floor
       that put the talking one frame early, and E = V is now `under_speech`, not silence.
       - 1966 → +3.2, 2031 → +3.0, 173622 → +5.1, 3926 → +4.8.
       - Under the speech, the median end − V falls from 1.4 to 0.53 s; ≥ 4 s from 15 to 5.
       - Earlier heard (3891, 336053, 2312) move 0.3–0.7 s earlier; the rest are unchanged.
     - **Hard recording cuts:** 17 of 107 silence ends drop ≥ 30 dB in one frame to ≤ −70 dB
       (1314, 212330, 637 among them).
     - **Round-two page (11-08):** https://claude.ai/artifact/Twxci7xCtYcsSVYfPCpnS5
       (`song-end-round2-20261108/`, blind order in `versions.json`):
       - 12 heard: before vs new.
       - 6 unheard, still ≥ 3 s under the talking.
       - 6 hard cuts at fades of 0.1 / 1.5 / 3 s.
     - **Round-two answers (11-08, 24 of 24):**
       - Heard 12: new better 6 (1966, 2031, 3627, 3769, 3926, 936), either 5, neither 1 (173622:
         "shorter is better, but still too long").
       - 3926: shorter is better but still too long. The operator suspects a spike from the OBS
         switch from the song scene to the speech scene; ideally finish before it or hide it in the
         fade.
       - Unheard 6: right 5; 2922 too long (E + 13.3).
       - Hard cuts: 3 s chosen for 1314 and 637, 1.5 s for 212330; 1236 "3 s or 1.5 s fine"; 4359
         any. 0.1 s chosen nowhere.
       - 176320: too short; ends about 3 s later. The stream drops out for 1.4 s at −2.4, the outro
         comes back at about −50 dB, then the recording cuts out for good at +0.3.
     - **Built 11-08 (round 3):**
       - The half-quiet second under the talking is adopted.
       - `recording_cut`: the sound falls ≥ 30 dB below the second before, to ≤ −70 dB, within
         0.3 s. It fades over 3 s into the cut. That is 17 of 107 silences, all 6 heard among them.
       - A muted stretch the music returns from (a ≥ 25 dB rise to above −60 dB, for 0.5 s, before
         the talking) is a dropout. The search resumes there, against the returned level. Only
         176320 (→ +0.3, recording cut) and 175132 (→ +0.6) are affected.
       - Tried and rejected:
         - Requiring the end frame itself to be quiet moved 105 ends 0.5 s later (1966 → +3.7).
         - Requiring quiet all the way to the talking sent 4359 and 931 to no ending.
       - **Amended (operator, 11-08): never fade the last sung word.**
         - A recording cut fades from max(E − 3, L).
         - 3 s would have crossed L in 11 of 17 cuts.
         - Fades now: 3 s ×6, 1–2 s ×5, 0.3–0.7 s ×3, 0.1 s ×3 (2758, 4269, and 1166, where
           the singing runs into the cut).
         - 637 drops from the 3 s it was ruled with to 0.3 s.
       - **Spike measurement (11-08, `spike_rows.json`):** the largest instrument frame in the 3 s
         after V, against the median of the 0.5 s before V.
         - Heard too long: 173622 +25 dB, 3926 +33, 2922 +35, all above the outro's own level.
         - Heard right/new/either: ≤ +14 dB (3769 +14, 3473 +14).
         - Corpus (125 under the speech): ≥ 20 dB in 7, ≥ 15 in 12, ≥ 10 in 24.
         - Shape:
           - Mostly 0.2–0.3 s bursts while the voice is no louder (173622, 2922, 1991, 176323):
             not leaked talking.
           - 3926 instead stays −27 to −36 dB for over 1 s from the talking.
         - Ending at the spike's onset (≥ 20 dB) would move 2922 (13.3 → about 3.6), 3926 (4.8 →
           about 1.6), 173622 (5.1 → about 2.6) and 1991 (3.4 → 3.2), and no heard right ending.
         - Whether it is the OBS switch is unverified; the video's scene change at the same moment
           would show it.
         - An absolute noise floor (quiet at ≤ −60 dB) also fixes 2922 and 173622 but cuts 2819,
           ruled right at +7.6, to +1.6. Rejected.
       - **Video check (11-08, `scene_check.json`, read-only from the staging sources):**
         - 48 endings checked: the 24 biggest jumps and the 24 smallest.
         - At a 0.25 threshold, no video scene change coincides with a spike.
         - 3926 and 2922 stay flat (scene score about 0.02) through their spikes.
         - 173622's only change is 2.2 s before the talking, about 3 s before its spike.
         - The OBS-switch explanation is not supported visually. A mic unmuted or handled, with no
           change on screen, would fit the bursts.
       - **Quiet-frame page (11-08):** https://claude.ai/artifact/AYzx4H7TqF1DHspQG1H5eN
         (`song-end-quietframe-20261108/`). Current against end-frame-quiet; 8 heard, 6 unheard;
         blind order in `versions.json`.
       - **Quiet-frame answers (11-08):** either 10, neither 4 (2331, 3627, 3811 "speech too
         noticeable in both", 3926). "Doesn't matter much either way": the current rule stays.
       - **Audible talking (11-08):**
         - Measure: the 90th percentile, over V..E, of the voice level plus the fade's gain.
         - All 6 heard bad: −41 to −29 dB.
         - Heard fine: ≤ −43 dB, except 1966 (−36).
         - Built on the working copy only (`endBeforeTheTalkingShows`, −42 dB, uncommitted): the
           latest end ≤ E at which that percentile stays at or under −42.
         - Moves 21 of 125 endings with talking over the outro (median 1.1 s sooner, max 3.2 s).
           Only 1966 among the heard fine.
         - The 95th percentile or the maximum also cut endings ruled right (216672 → +1.9, 4407 →
           +2.1). Rejected.
         - 2922 still ends at +10.1.
         - Page: https://claude.ai/artifact/YLC7BLkRnpNovuwm6KeUNF
           (`song-end-talking-20261108/`): 7 heard, 6 unheard it moves, 4 unheard just under the
           threshold (single version).
       - **Audible-talking answers (11-08, 17 of 17):**
         - Heard 7: new better 3 (2331, 3811, 3926), either 1 (3627), neither 3.
         - Unheard moved 6: new better 4, either 2.
         - Kept 4: right 4.
         - No ending preferred the current version. **Built and committed.**
         - The "neither" endings are all about where the singing ends:
           - 173622: "the last sung word isn't at 72:20, that's the first spoken sound (an intake
             of breath). The last sung word is a few seconds earlier." A breath on the voice
             track stopped the walk back.
           - 2922: "should finish about 35:09" (= cut + 0.4). The accompaniment is almost
             inaudible, all vocal, so the outro's level is meaningless.
           - 1966: the new end "removes the 'has done' at the end of the lyrics". The singing
             runs later than L (−5.3).
       - Open:
         - The last sung word: breaths (173622), singing past the pause (1966). The lyric check
           would place it.
         - Inaudible accompaniment (2922). Measured: the accompaniment is ≥ 30 dB under the
           singing in only 3 of 235 endings, and one is 2819, ruled right at +7.6. Not a class;
           not built.
         - Last sung word, measured:
           - 39 of 234 ends put L at the edge of the 6 s window.
           - The voice level is taken over onset − 6 to onset + 2, so loud talking sets it. Singing
             more than 20 dB under the talking then reads as quiet (1966: singing −47 to −55 until
             about −2.8, talking −23).
           - A breath above the threshold that sets reads as voice (173622: −56 at −0.4 to +0.2,
             singing ends near −3.5).
           - Some edge cases are genuine long instrumentals (2312).
         - The spike rule is measured, not built; audible talking now covers 3926.
       - **Last sung word, built on the working copy (11-08, uncommitted; `lastSung()`):**
         - Voice is judged against the singing's own level: the 90th percentile over the whole
           separated stretch before V.
         - A sung phrase lasts ≥ 0.5 s and peaks within 10 dB of that level.
         - Voice running into V is the talking's onset, unless no pause precedes it (4451).
         - With no sung phrase, L is the edge of the stretch (2312).
         - Results: 1966 −5.3 → −2.8; 173622 +0.2 → −3.8 (now a silence at +1.8); 3627 +2.6 →
           −0.9 (E 4.6 → 6.3).
         - L moves in 88 of 238 endings, audibly in 63. L at the window edge: 46, up from 39.
           Mostly voice tracks with no singing (2081, 336237) or singing that stops early.
         - Page: https://claude.ai/artifact/MrFLq8vz5eZbXRam64qduq
           (`song-end-lastsung-20261108/`): 3 heard, 9 unheard; current vs new.
         - **Answers (11-08):**
           - New 1 (1966), current 1 (3627), either 8.
           - Neither 2: 173622 "both still have the breathy sound"; 175597 "both end with
             speech".
           - Committed for 1966 (lyrics no longer taken out).
           - Both neithers are silence endings with voice after L that nothing removes: 28 of
             102 silence or recording-cut ends have voice above the singing threshold between L
             and E.
         - **Leftover voice, built on the working copy (11-08, uncommitted;
           `voiceAfterTheSinging`):**
           - Silence and recording-cut endings with voice after L take the voice out from L, as
             endings under the talking do. That covers 28 endings.
           - Page: https://claude.ai/artifact/J3wmKgHXTnYZ9PwcLgnTkH
             (`song-end-breath-20261108/`): 10 endings, as now vs removed.
           - **Answers (11-08):**
             - Removed better 3 (2858, 3586, 907), either 4, current 0.
             - Neither 3:
               - 175597 and 173622 sounded "identical" both ways.
               - 677: "this is not actually the end of this song".
             - Committed.
             - 175597's spoken word is as loud in the instrument track as in the voice track
               (−41 against −42 dB), so removal cannot take it out.
             - 173622's breathy sound is an instrument-track jump from −57 to −19 dB at +0.9.
             - Ending at the first leftover voice would cut 1.3–3.1 s of outro from the three
               endings removal improved.
           - **Instrument jumps after L (≥ 20 dB above the 0.5 s before):** 10 endings.
             - 173622 +0.9, 2922 +2.7 (E 10.1; heard +0.4), 3926 +0.9 (E 1.8), 1340, 1542,
               1991, 752.
             - Also 1966 −0.4, and the dropout returns 176320 and 175132, which are music.
           - **Noise rule, built on the working copy (11-08, uncommitted;
             `noiseAfterTheSinging`):**
             - After L, the first instrument frame ≥ 20 dB above the median of the 0.5 s before.
               That median must be above digital silence, so dropout returns are excluded.
             - The song ends before it. 7 endings move:
               - 173622 1.8 → 0.9
               - 2922 10.1 → 4.8
               - 3926 1.8 → 0.9, now a silence
               - 1966 2.1 → −0.4, now a silence
               - 752 1.7 → 0.8
               - 1340 3.2 → 2.9
               - 1991 3.4 → 3.3
             - Page: https://claude.ai/artifact/4nfXnkULB63GcfpZNPgu7C
               (`song-end-noise-20261108/`).
             - **Answers (11-09):**
               - Noise better 3 (173622, 2922, 3926), either 3 (1966, 1991, 752), current 0.
               - Committed.
               - Notes:
                 - 2922 "still too long".
                 - 173622 "only removes the second of two spikes". The first, at −0.3, is a
                   breath that is mostly in the voice track (−82 → −54 dB); removal takes that
                   part out, leaving +8 dB in the instrument track over a −54 dB outro.
                 - 752: "neither really deals with the problem".
                 - 1340: "both have a whole line of speech".
             - Ending at sudden voice-track jumps does not separate breaths from the endings
               removal fixed: 57 endings have one, mostly the breath before the talking, including
               907 and 2858. Rejected.
         - 3234, underscoring, and the lyric protection check.
       - **Song-end lane closed 11-09 (operator: "record the six misses").** No more one-ending
         rules. These six stay as they are now cut, as named misses (audit "Named residue"):
         - 2922: still too long (heard end about cut + 0.4; now E 4.8). The accompaniment is
           nearly inaudible, so the outro level means nothing; 3 of 235 endings are like this,
           and one of them (2819) is ruled right. Not a class.
         - 173622: the first breath (−0.3) is left. It is mostly in the voice track; removal takes
           that part out, leaving +8 dB in the instrument track over a −54 dB outro.
         - 752: "neither really deals with the problem" (noise rule 1.7 → 0.8).
         - 1340: a whole line of speech is left in both versions (3.2 → 2.9).
         - 175597: the spoken word is as loud in the instrument track as in the voice track
           (−41 against −42 dB), so voice removal cannot take it out.
         - 677: "this is not actually the end of this song". This belongs to the song carrying on
           past the cut (961/1915/3103), which RA3 step (a) takes next, not to the ending rules.
         - Still open and owned by RA3 below: the song carrying on past the cut, the lyric-ended
           tail exemption, the planner missing speech inside the section, music under a prayer
           (underscoring) and the lyric protection check. 3234 and 4451 (speech straight after the
           last sung word) are accepted imperfections (11-08).
       - **The song carrying on past the cut (11-09, read-only so far;
         `storage/scratch/song-continues-20261109/`).** The 11-07 "song continues" notes were
         re-read against where each clip stopped and against today's planned cut (guarded probe,
         `probe.php`: read-only disks, autocommit off, savepoint, no staging context):
         - 961 (heard to ≥ 1127.3, the clip end) now ends at 1133.72 before "do please sit down";
           3427 (≥ 267.5, clip end) now ends at 274.07. Inclusive widening moved both; neither is
           listened to yet. 3427's fade still holds the reader's "Psalm 148" (272.2–273.9, the
           cue opens at 261.5), and reading § 3428 still starts at 261.5, inside the song.
         - 1915: the operator's 36:01 was the clip end. Separated, the outro ends 2159.0, digital
           silence to 2171.5, so today's `song_end_silence` 2159.46 is right.
         - 3103: today 1998.14 (`song_end_speech`); with stems banked the outro rule ends it at the
           silence +2.5 (2000.6), matching "33:20". Arrives with the edge step.
         - 677: not an ending. The doxology is § 678, the same title, starting at 677's end with no
           gap; both already hold `adjacent_same_song`, and run 945 is a stopped run with its own
           route. Owned by the adjacent same-song merge work above.
         - **1780 is a real class.** The cut (810.98) sits on a zero-length garbage cue ("Savaş 2")
           after a hallucinated "Thank you." (791–810.98). The aligned decodes agree on sung words
           after the cut; separated, singing runs to +1.5, the outro to +4.3, digital silence to
           +8.5, then speech. `beforeAgreedSpeech()` asks `SongEndOutro` only after an agreed speech
           onset, and 1780 has none (the 815 window reads music 0.53), so the old cut stands.
         - Screen: 338 of 576 fade cuts have no agreed onset. 17 of them have words agreed across
           windows after the cut with the cut in music; separated, 5 continue (1780; 4634 sings to
           +3.5; 3539 keeps a −30 dB outro to the speech at +3.5; 4562 holds a note to +3; 336327
           runs on about 11 s), 2 are fine (806: the next song starts at the cut; 1094), 1 unclear
           (2581). The word screen cannot see a wordless outro, so all 338 are being separated
           (`corpus/`) to measure the class before any rule.
         - **Candidate (`eval.php`):** with no agreed onset, the talking = the first voice return
           after a quiet ≥ 0.3 s following the cut; then `SongEndOutro::ending()` unchanged. It moves
           224 of 338 (174 later, median +2.25 s; 50 earlier) and moves 24 ruled ends by ≥ 1 s,
           about 12 of them ruled keep. Narrowing to a last sung word ≥ +0.5 s still moves 4–5 of
           its 6 ruled ends, and 50 endings would end before their own last sung word. Not
           rejected (operator 11-09: "accepted cuts aren't necessarily perfect"): page
           https://claude.ai/artifact/Pwm6ZoAdDRKbyeqMkPe7Xa (`rulings`, ids `<run>-s<section>`,
           `versions.json` maps Version 1/2 to current/new): the 24 ruled moves, 1780/4634/3539/
           4562/336327 plus 2771 (talking at the cut), and 8 fresh moves. Round 1: 17 answered
           (`versions-v1.json`).
         - **Guarded v2 (`eval2.php`):** two guards. (1) Speech at the cut: the classifier window at
           cut + 0.5 s reads music < 0.3 (or none), so the cut stands. This is the onset rule's own
           guard (175130, 3598). (2) The outro is measured from max(cut, last sung word), so it never
           ends before its singing (4562). v2 moves 106 of 338 (86 later, 20 earlier). Kinds: 161
           speech_at_cut, 39 no_ending, 24 no talking seen; silence 60, under_speech 49,
           recording_cut 5. Round 2 (same page, `versions.json`) asked 15: 7 ruled moves, 8 fresh.
         - **Answers 11-09 (32), scored against v2:**
           - *silence* (outro dies before the talking): 4 new (1780, 2702, 3539, 163060), 5 either,
             4562 neither on the v1 clip ("about 58:43"; v2 ends 58:43.8). None current.
           - *recording_cut*: 1462 either.
           - *under_speech* with a fade ≥ 2 s: 3 new (3515, 4634, 165462), 5 either, and 336327
             neither (singing read as talking; "halfway through the last verse"). None current.
           - *under_speech* with a fade < 2 s (talking starts as the singing stops, so the new end
             is near a hard cut at the speech): 4 current (1521, 2806, 175905, 216555), 3754
             either. None new.
           - Unmoved by v2: 175130, 3598, 3661 current (the guards hold them); 3350, 3642, 4874
             either; 1897 neither (both cuts keep "Well let's turn to", a speech_at_cut cut that
             is too late: separate from this lane).
           - Corpus: under_speech fade < 2 s = 18 of 49. Without them v2 moves 88.
           - Open: 336327 (verse over steady music reads as talk on the voice track), and 1897.
             **Recorded as named misses 11-09 (operator), with 672 and 336013** (voice removal
             leaves the talking audible under the music). Cut as the current rules leave them;
             audit "Named residue".
         - **Round 3 (11-09, 13 fresh under_speech, `versions.json`; round 2's map kept as
           `versions-r2.json`): the 2 s fade line does not hold.**
           - Above 2 s (6): 2399 new; 2274, 2595, 2540 either; 3107 (2.6 s) and 3127 (2.1 s)
             current.
           - Below 2 s (7): 2897 and 2707 current; 3374, 175829, 1674 either. 672 and 336013
             neither, though the new one is better: "the spoken 'We have heard a joyful sound' is
             audible", "still has quite a bit of speech noise". The voice removal leaves the talking
             audible under the music.
           - All 27 under_speech answers: 8 current, 6 new (counting 672/336013), 12 either, 336327
             neither. No measured feature (fade, last sung, speech, voiced at cut, music after,
             noise) separates the 8. The silence and recording-cut endings stay 14 answers with
             none current.
         - **Built 11-09 (E30):** `SongEndOutro::endingFromTheVoiceTrack()`, asked by
           `CueSafeExtractionPlan::beforeAgreedSpeech()` when no onset is agreed and
           `SongEndSpeechOnset::musicPlaysAfter()` holds. It keeps only silence and recording-cut
           endings. Reason `song_end_voice_track_talking` keeps the replaced cut for the next item
           and for evidence preparation. Checked over the corpus (`check-app.php`): it moves 64,
           the scorer's 65 less 3895, whose music after the cut is just under 0.3 (the scorer
           rounded it to 0.3). Not built: under_speech endings; 336327; the voice removal leaving
           talking audible (672, 336013).
       - **Lyric-ended tail exemption re-measured 11-09 (read-only, nothing built;
         `storage/scratch/tail-exemption-20261109/`, guarded like `probe.php`, E30 laid over from
         `song-continues-20261109/corpus/`).** 1,174 historic song sections planned, no errors.
         - The trailing hold fires on 104 planned cuts (122 on stored bounds): 94 of the 11-07 130
           plus 10 new. The rule (last tail content cue is the song's own lyric, ≤ 12 s, no content
           words after it) releases 35: 30 of 58 sung, 2 of 22 sung-then-spoken (2351, 2762: the
           speech is already after the cut), 1 spoken (3427) and 2 new (637, 176225).
         - **Today's planned cuts are the 11-07 cuts for all 35.** The fade-cut onset, RA3e outro
           and E30 move a cut only once the edge step banks agreed words, DTW and stems, and none
           of the 35 has them. So the 9 released "cut short" rulings (796, 1572, 1814, 2819,
           175597, 3282, 3886, 4623, plus 3103 continues) are still cut short here; the exemption
           would publish them without a hold. A re-measure on round cuts needs the edge step's
           evidence for these sections first.
         - **New false release: 3427.** The hymn is Psalm 148 and the reader then reads Psalm 148,
           so the reading's "Praise the Lord from the heavens" (273.9, inside the fade) matches the
           song's own lyrics. A lyric match cannot tell a psalm hymn from its psalm reading.
         - Only 336237 is ruled right among the released.
         - **Edge step run on the 91 runs behind the 104 holds (11-09, operator go;
           `storage/scratch/edge-step-20261109/`).** 91 prepared, 0 failed: 3,336 tail windows,
           544 fade-cut windows, 136 stem separations; 1 h 46 min on 4 processes (GPU-bound, runbook
           updated). It moves 151 of 1,175 planned song ends.
         - **Re-measure on round cuts** (`scored-after-edge.txt`; pre-edge results in `pre-edge/`):
           101 held (91 of the 130, 10 new). The rule releases 24: 18 sung, 3 sung-then-spoken
           (837, 1927, 3795: their cuts moved 1–15 s earlier, before the speech), 1 spoken (3427),
           2 new. Known wrong among them: 3427 (psalm reading), and 1814, 3282, 3886, still ruled
           cut short (the edge evidence did not move 3282 or 3886; 1814 moved 1 s earlier). 175597
           is a named miss ("That's fine." has no content words, so the rule cannot see it). 2819
           releases with "Let's pray" in the transcript, but under voice removal (below). Ruled
           right: 336237 only; 17 unruled.
         - **The hold reads speech that voice removal has taken out.** 9 held cuts end
           `under_speech` with voice removal (796, 936, 2404, 216616, 2762, 2819, 3811, 4333, 4623).
           The trailing check measures transcript to the end of the fade, so the removed talking
           counts as trailing content; 8 of the 9 are held for words that the output does not
           carry. The check should judge the audible output: to the speech onset where the voice is
           removed after it. That is a precision fix to the hold itself, separate from the
           exemption, and it needs listening to confirm the removed talking is inaudible
           (672/336013 say it sometimes is not).
         - **Verdict:** the exemption as specified is not safe alone (4 known-wrong releases of 7
           ruled or known). Next: the audible-tail fix to the hold, then a listening page of the
           unruled releases before any build.
         - **Listening page (11-09):** https://claude.ai/artifact/3LVxbfRgnmNUgUTiqRpjwb
           (`storage/scratch/tail-exemption-listening-20261109/`, `rulings`, ids `<run>-s<section>`): the 17
           unruled releases ("does A end right?") and the 9 voice-removed tails ("can you hear the talking?"),
           rendered from the round cuts with voice removal mirrored from `withoutVoice()`.
         - **Answered 11-09 (26):** voice-removed tails 9 of 9 inaudible, so the audible-tail fix to the
           hold is supported. Released: 16 of 17 right; 837 cut short softly ("ideally an extra second
           with the last note of the outro").
         - **Speech guard on the exemption:** treat the last lyric cue as sung only where the
           classifier window at its start reads speech < 0.5. That stops 3 of the 24: 3427 (psalm reading, 0.61),
           175597 (named miss, 0.61) and 2819 (0.62, under voice removal; the audible-tail fix takes its
           "Let's pray" out of the tail anyway). Every right release reads ≤ 0.03.
         - With the guard, it releases 21: 17 right (16 + 336237), 837 soft, and 1814, 3282, 3886 ruled cut
           short on 11-07 (their cuts unchanged or earlier). The hold only catches those three by
           coincidence: their cuts are the defect, not their tails.
       - **Plan: the song hold judges the clip that publishes (11-09, operator "Yes" to plan + measure;
         nothing built).** Found while scoping the audible-tail fix: production's
         `SongPublicationBoundaryEvidenceService::assess()` judges the stored bounds (plus operator
         edge answers, `asCut()`), not the cut that publishes. That cut, with its fade and voice removal,
         is recorded as `publication_candidate_extraction` in `PrepareSectionPublicationCandidates`
         *before* `requiresApproval()` runs, so the hold can read it. One change, three parts:
         1. `asCut()` takes the recorded candidate cut's outer bounds when present (operator answers are
            already inside it; the planner applies them).
         2. Replace the 5 s `CANDIDATE_END_TOLERANCE_SECONDS` cliff, which 11-07 found clears 32 real
            holds when the planned cut is judged (above). Candidates, measured read-only first: (R1) test
            transcript reach against the stored end, the bound the transcript was segmented against,
            while the tail is measured to the cut; (R2) no cliff at all.
         3. End the judged tail where the recorded cut takes the voice out (`audio_voice_removal.from`):
            past it the clip carries no voice (9 of 9 heard inaudible, page 3LVxb).
         Measure on all historic song sections: holds under stored bounds (today), planned cut + current
         cliff, R1, R2, each with and without part 3; list every section whose hold changes, score
         against the tail labels, the tail/end rulings and page 3LVxb. Then re-run the exemption on the
         chosen variant. Build test-first only after the operator has the numbers. Later users of the
         same "voice present until" bound: the lyric protection check, anything reading cut text.
       - **Measured 11-09 (`storage/scratch/hold-variants-20261109/`, read-only, the service's own private
         steps called through a bound closure; S reproduces production `assess()` on all 1,175).** Trailing holds:
         S (today) 122 · P0 planned cut + today's reach test 100 · R1 reach against stored end 107 · R2 no
         reach test 157 · with part 3: P0V 104, R1V 111, R2V 161.
         - **R2 rejected:** it adds about 55 holds on clips whose last seconds have no cue (many with
           round stored ends, 2000.0, 2115.0): what the reach test exists for, including 637 and 176225,
           heard right on page 3LVxb.
         - **R1 (part 1 + 2):** 23 released, 8 new. Of the released, 12 are labelled or ruled and look
           right: the cut now ends before the speech (921, 1986, 2991, 4220, 4276, 136468, 837 soft), heard
           right (3753, 3795, 4713), or the song-continues fix (961, 1915). 4 are the voice-removed cuts
           whose last gap sits just before the talking (692, 3103, 3627, 176323). 7 unlabelled (1265, 2447,
           3981, 4336, 94692, 173672, 175128) end 4–18 s *later* than stored: a new short gap near the end
           makes the tail < 10 s. Whether the extra seconds are song needs listening. The 8 new holds
           (511, 2072, 2108, 3222, 3561, 4134, 4677, 232943) are unlabelled.
         - **Part 3 alone adds holds (correction to the earlier claim that 8 of the 9 voice-removed cuts
           are held for removed words).** In all 9 the judged tail starts at an instrumental break 40–50 s
           earlier; cutting the talking leaves it well over 10 s. In 4 (692, 3103, 3627, 176323), removing
           the talking moves the last gap back to the break, and the hold then sees a long sung tail. So
           part 3 belongs with the exemption (the line before the cut becomes the song's own lyric), not
           with the hold alone.
         - **The weakness under all of it is "the last wordless gap"**: an instrumental break reads as the
           gap before trailing content (defect (a)), and moving an end creates or removes a near-end gap.
           The variants above only move that brittleness around.
         - **Heard 11-10 (page SW7Za1JVWsWWVdxLEfmAaP, `storage/scratch/later-endings-listening-20261110/`,
           answers in `answers/rulings/`): 5 of the 7 later ends are right** (2447, 3981, 4336, 173672,
           175128). **Two are cut faults that today's hold catches only by accident** (it judges the stored
           end, not the cut):
           - **1265** `song_end_silence`, ends 1394.35, 2 s before the next speech: "the extra seconds are
             random noise. Should finish about 23:07" (≈1387, stored end 1385.8). The silence end runs
             through non-song noise to the gap before the speech.
           - **94692** `song_end_voice_track_talking` (E30), ends 3937.99 with a 0.1 s fade: "speech in
             the last second". The prayer cue is timed from 3929.68; the voice track put the talking
             later, and the end still lands about a second into it.
           So R1 as it stands would publish 2 wrong ends out of 7 unlabelled releases. The hold is right to
           judge the published cut; the faults are in the planner's end. Fix (or class-measure) those two
           mechanisms before R1 is built.
         - **Class-measured 11-10 (`storage/scratch/end-faults-20261110/`, read-only, all 1,175, no errors).**
           - **A (1265's mechanism):** 1265 ends in digital zero from 1386.4. Bursts at 1391.5 (0.6 s) and
             1394.0 (0.05 s) fall in 5 s windows classed music, so `beforeMusicResumes` treats each as the
             music coming back and steps on to the next silence. Of 593 silence ends, 21 skipped a silence
             for a burst with a longest run < 1 s in a music window. One is 1959, the case the rule was
             written for (music did come back: longest run 0.35 s, 0.95 s above threshold in 2 s), so
             "burst < 1 s" alone would break it. The levels cannot separate the classes yet; they need the ear.
           - **B (94692's mechanism):** the `song_end_fade` cut at 3937.79 was already inside the talking
             (voice track active from 3936.4, classifier speech 0.69, singing 0.004). `talkingAfter` only
             looks after the cut, so E30 took the talking for the last sung voice. Only 132 ends have banked
             stems; on those, 9 have a voice-track onset in a speech window 0.4–2.6 s before the end.
             Already heard on today's cut: 94692 bad; 2447, 1521, 3107, 2858 right. 2303 ends at the later
             version the 11-07 tail-onset page turned down (329.4 was chosen), now with a 2.47 s fade. 2187 was heard only
             on an older cut. 3628 and 3666 are unheard.
           - Paged on QJrrG1msJ4HKgQrtJpCZ77: the 19 unheard A ends (version 1 = the earlier silence,
             version 2 = today's) and B ends 2187, 2303, 3628, 3666.
           - **Heard 11-10 (`end-faults-20261110/answers/rulings/`). A: no one chose today's end.** The
             earlier silence: 529, 682, 1172, 1749, 2108, 2566, 2834, 3280, 3589, 3603, 3645, 4089.
             Either: 941, 1635, 1680, 3237, 3672, 174798. 4616 neither: "outro ends about 72:36, but the
             speech needs to be removed. Or it could end before the speech at 72:32" (speech over the
             outro, its own case). With 1265, that makes 19 of 19 for the earlier silence or either.
             **The levels do not separate 1959:** after the skipped silence it has 22% of the time above
             threshold and a longest run of 0.37 s, against 2566 at 29%/0.28 s, 3603 at 28%/0.53 s and
             3589 at 29%/0.51 s (`probe4.php`). 1959 is re-asked on 358G41D77A9Dzu2rVkoqvP (its ruling is
             from canary 13, and rulings are evidence). If it comes back as the earlier silence or either,
             the measured rule is "a silence of ≥ 1 s after the last sung sound ends the song unless the
             sound after it holds for ≥ 1 s".
           - **B:** 2187 right ("no speech, but an intake of breath"). 2303 speech at 5:30 and 3666 speech
             at 6:27, both `song_end_fade`, onset 2.2 and 2.6 s before the end. 3628 speech at 7:25, "but
             faded so not really a problem". Of the 9 voice-track hits, 3 are bad (94692, 2303, 3666), 1 is
             soft (3628) and 5 are right (2447, 1521, 3107, 2858, 2187). Stems exist for only 132 of the
             1,175 ends, so the class's size outside them is unknown.
           - **1959 re-asked 11-10 (358G41D77A9Dzu2rVkoqvP, `end-faults-1959-20261110/answers/`): version 1,
             the earlier silence (714.41).** This supersedes canary 14's "right" at 720.0, and so does the
             reason `beforeMusicResumes` was written. Canary 13's earlier complaint (713.62 clipped "shielded
             by your powerful hand") is about an end 0.8 s before this one. **All 21 heard class A ends agree:
             the earlier silence or either.**
       - **A silence ends the song unless the music truly comes back (class A).**
         1. **Rule.** In `beforeMusicResumes`, the sound after a found silence counts as the music
            coming back only when it stays above the level threshold for ≥ 1 s
            (`SONG_END_SILENCE_SECONDS`, the length the silence itself must last), not just when its first
            sample sits in a window classed music. Otherwise the found silence is returned. No new
            threshold: the silence and its return are judged over the same length.
         2. **Scope.** `beforeMusicResumes` has three callers: the `song_end_silence` path (line ~2746,
            the one measured), the `firstQuiet` path (~2784) and the `lastGap` path (~2792). Before
            building, re-run `end-faults-20261110/measure.php` with the rule applied to all three
            (read-only) and list every end that moves. Ends on the other two paths that were never heard go
            on a page before they change; if any of them must not move, limit the rule to the silence path.
            **Scope replay 11-10:** all 1,175 songs, no errors. The rule moves 50 ends across all three
            paths, or 36 on the silence path alone. The 14 extra moves come from `firstQuiet` (3)
            and `lastGap` (11). The full list and 30 listening comparisons are in
            `storage/scratch/silence-end-scope-20261110/{changes.tsv,index.html}`. Start with 946 §788:
            its 3870.89 end was ruled right on 10-22, and both candidates move it to 3867.64.
            **Heard 11-10:** the proposed §788 end is right. All 20 comparisons on the silence path
            accepted the proposed end or either. The current cuts were preferred for fallback cases
            §175130 and §3201, so the sustained-return check applies only to the silence path when
            cutting the song itself. The following spoken output keeps its own boundary, since the
            noise omitted by the song cut does not belong to the spoken item. §4567 was ruled
            neither, with an end at 7:20, and remains a separate miss.
            Two of the new earlier rulings still fail under either candidate: §529's preferred
            silence starts before the planner searches, and §3589's preferred gap never qualifies
            as a full second of sampled silence. Neither can be fixed by changing what follows an
            already detected silence.
         3. **Tests first** (`SongEndEdgesTest`):
            - 1265 shape: digital zero after the last sung sound, then a 0.6 s and a 0.05 s burst in a
              music window. The end is at the first silence.
            - 1959 shape: a 1.6 s silence, then a return whose longest run is 0.37 s. The end is at the
              first silence. This replaces the canary 13 test at line ~752, whose expectation (play on to
              720) is now ruled wrong.
            - Music that really comes back: a silence, then ≥ 1 s held above threshold. It still plays on.
         4. **Fixture.** Mark `canary14:003-1117-end` (720.0, keep) superseded in
            `tests/Fixtures/Rulings/edge-rulings.json`. Add the 11-10 rulings from
            `end-faults-20261110/answers/` and `end-faults-1959-20261110/answers/`, with 1959, 1265 and the
            12 v1 ends as `inward` and the 6 either ends as `either`. The 30 scope page rulings are also
            in the register. The original captures retain their input evidence, with revised cut
            expectations only for the affected song outputs.
         5. **Then** replay the hold variants with the fix in. The hold change (R1, the hold judges the
            published cut) waits on this.
            **Replay with the fix 11-10:** re-running the 36 changed cuts with the applied planner
            reproduced the silence-only candidate results. R1 holds 107, as before, but now holds
            §1265 and releases §4134. It still releases §94692 with speech in its tail. Counts and
            section IDs are in `storage/scratch/silence-end-scope-20261110/hold-final/summary.json`.
       - **Not planned yet: class B.** 3 bad / 1 soft / 5 right on the voice track, and the track covers
         only 132 ends. It needs its own design: talking the voice track hears inside the fade, told
         apart from breaths and the right endings. 4616 (speech over the outro, "end before the speech
         at 72:32 or remove it") is a single case and joins the named residue.

**RA4 — Targeted song identity and transcript-repetition recovery (after RA1 routing).** Extend
`MatchSongsFromTranscript` and `SongCatalogueTitlePolicy` only where the inventory demonstrates
missing resolution. Reuse admitted catalogue/lyrics and permissible independent service evidence;
respect D4's exclusion of email from detection and do not count a projection derived from the same
transcript as independent corroboration. Require distinguishing sung content for identity;
announced titles, shared choruses, markers, multiple songs and suspect transcripts retain explicit
contradiction handling. A high model score alone does not establish identity or completeness.

For the 35 repetition suspects, reuse `ServiceTranscriptRepetitionRecovery` and its padded-window
decode, but first characterise legitimate repetition (1197 §2476 call-and-response, songs and
prayers) versus decoder loops and sparse/missing speech (including 962 §846). A fresh decode that
merely looks less repetitive is insufficient evidence of faithful recovery. Preserve surrounding
cues, compare against source audio, and retain unobservable windows when evidence remains missing.
Missing decodes cannot clear holds; fluent replacement text cannot prove that words were recovered.
Refresh dependent text/structure through RA2 only after adoption under measured rules. Bank retries
and evidence so an unchanged failure is not repeatedly sent to models. No new arbitrary retry
count: define and test a finite per-class escalation budget against the existing retry contracts.

**RA5 — Resolve consequential structure questions from evidence (bounded, measured).** Reuse
`CutAwareEnsembleComposer`, `EnsembleReviewGate`, output-edge evidence and the extraction planner.
Before asking about low confidence, order, missing reading or disagreement, obtain the missing
bounded evidence and compare actual candidate cuts, identity, metadata and access consequences.
Already-equivalent outcomes may settle under D11–D16; identical empty/unavailable plans must never
count as agreement. A sermon with a supported current reference needs no missing-reading question
under D3; do not invent the passage or assume a printed order reflects what happened.

Incorporate the existing K20 introduction, K21 ending and E27 overlap work rather than creating
parallel heuristics. Low confidence is not cured by raising the stored score. Protect omissions,
quiet speech, internal readings, dropouts and split sermons even when the ensemble agrees. Changes
to a general rule require saved-draw replay, counterexamples and the D9 operator decision. A model
answer must cite current source evidence and satisfy deterministic constraints; disagreement that
changes substantive content remains unresolved. Missing evidence is a separate outcome, not a vote.

**RA6 — Preserve valid answers and make reserved decisions cheap (before freeze).** Reuse existing
answer/hold actions and evidence identities. Recomposition must not repeatedly ask an already
settled question when its semantic subject and all relevant dependencies are unchanged; changes to
content, spans, type, access or supporting evidence must invalidate the affected answer. Test the
1148/1197 section-renumbering cases: matching numeric IDs or matching labels is not enough, and a
reused answer must never silently discard a sermon part. Do not weaken the existing fingerprint
gate to recover an old approval.

For 335 talk-type and 302 speaker-review occurrences, prepare source-backed proposed decisions
with the shortest useful evidence and group related questions by service. Audit why banked speaker
predictions are still surfaced while historic identification is disabled; suppressing a stale
prediction must not silently assign a speaker, change visibility or erase a real identity task.
Keep honest unknown identities under P3. T2 currently requires talk-type confirmation and T1 makes
it access-sensitive: implement proposal/batch-confirmation assistance with per-item evidence and
exceptions, not automatic confirmation. §4.1e owns the proposed speaker-identification repair and
resumption sequence. Reuse the workbench; no general redesign. Any proposal to
remove that human gate needs a separately recorded ruling and measured classification/access
evidence, so it is not a prerequisite for this round. The same boundary applies to human-origin
content holds, sermon absence, unresolved interruption questions and release acceptance.

#### Common implementation and accuracy contract

- Keep resolution inside the existing owning service/job/action. A successful resolution withdraws
  only the reason it proves false, recomputes remaining section/service obligations and records the
  evidence and rule version. It must not forge `manual_review.confirmed_at` or erase hold history.
- Evidence records bind source hash, relevant transcript/structure/rulings, executed spans and
  output generation as applicable. Failed or partial writes cannot leave a cleared flag. Retry,
  concurrent evidence replacement and supersession must be idempotent and reject stale results.
- Run expensive work only for changed/missing dependencies or declared evaluation samples.
  Preserve G8's whole-corpus comparison, existing staging/custody and publication gates. No automatic
  data apply, model dispatch or release follows from this plan.
- Prove reported bugs red → green, cover multiple simultaneous holds, source-limited cases,
  legitimate repetition, same-title different songs and changed/reused rulings. Add query/reason
  parity and no-publication/access-change assertions. Run focused tests, PHPStan, Pint and the full
  parallel suite for implementation; Dusk for changed workbench interactions. Mocks establish
  contracts, not model quality or audible correctness.

#### Verification, sequencing and stopping

Ship RA1 first (on the final-code replay), then RA2 and the already-built repairs/RA3 boundary
path; RA3 classifies only reasons the replay shows survive application. RA4 and RA5 expand only
where the census and real-evidence trials show worthwhile reductions; RA6 supports these stages
and prepares the residual human queue. Finish §4.1a's existing start work before freezing the
combined code. This is a sequence of bounded changes, not a requirement to solve every review
class or introduce a new platform before dispatch. No clearance percentage is promised from counts.

For each change, report before/after unique questions and sections, remaining reasons, automated
repairs, failed/unassessable cases, model/encode cost and operator questions/minutes per service.
Also report lost substantive words/verses, added unrelated material, wrong identities/types,
incorrectly cleared holds and access/publication changes. Measure saved work only after all
blocking reasons for an item settle; moving a problem to a hidden flag is not improvement.

Use the output audit and song protocol's existing sampling/acceptance contract, not a second
competing sample rule. Replay the eligible corpus read-only, then examine newly auto-resolved
classes and a predeclared stratified sample of apparent passes/unflagged outputs, including fresh
recordings not used to tune the rule. Keep known regressions separate from generalisation evidence;
source-first review must not infer correctness from agreement between related transcripts/models.
Check actual audio and internal joins where text cannot answer the question. Report denominators,
uncertainty and unassessable cases; zero observed misses is not proof of zero risk.

Do not enable automatic clearance for a class with an unexplained material regression or inadequate
evidence; keep its existing hold while other proven improvements proceed. Freeze only after the
chosen changes pass their tests and real-output comparisons, current routing/membership is recorded,
and remaining human decisions are explicit. Apply through the next authorised round, then verify
actual destination generations and rerun the affected checks before acceptance. Stop expanding a
class when the bounded evidence work is exhausted: present the exact consequential residual
question rather than opening another whole-corpus discovery or processing round.

### 4.1e Speaker identification before the next run (proposed 2026-11-08)

**11-17: scheduled before the freeze as work package W12 in §4.1f, with automatic naming as the
target (register G15).** Nothing is built yet. The text below is the design W12 follows.

**Status: go given 11-09 (operator: "We're going to do it"), not started.** The operator asked on
11-08 to consider fixing and resuming speaker identification before the next processing run. On 11-09
they authorised doing it as this section proposes: implementation, dependency changes, re-enrolment and
inference. Automatic assignment still needs the separately agreed adoption decision in the target below.
P3 and the historic speaker-off preflight/watch stay in force until that work replaces them. Weekly resumption still waits for historic completion under G5/R8.

**Target:** useful ranked speaker proposals for confirmation before the next run, followed by
automatic assignment only if measured accuracy supports a separately agreed adoption decision.
Reduce repeated naming work without overwriting confirmed identities or clearing real identity,
content, access or publication obligations. Do not simply turn the existing implementation back on.

#### Evidence and current blockers

The [September root-cause record](SPEAKER-IDENTIFICATION-ROOT-CAUSE-2026-09-03.md), §§10–12, owns
the experiments and their limits. On the same 104 recordings, ECAPA-TDNN with five averaged windows
improved rank-1 identification from 73.1% to 95.2% over the current Resemblyzer opening-window
approach. On the larger evaluation, nearest-recording accuracy was 89.5%, falling to 76.6% when the
three dominant speakers were excluded. These results justify evaluating the replacement, not
unrestricted automatic naming. The application still binds only Resemblyzer or the null provider.

Repository review on 11-08 found:

- `TalkSpeakerService::detectAndStore()` auto-accepts a match without consulting the configured
  `shadow`/`enforce` mode. Setting shadow globally therefore does not protect short-talk identities.
- `IdentifySpeaker` preserves ID3 assignments but can overwrite a manual assignment on an enforced
  match. Its shadow path also writes confidence and, on a decline, the review flag; it is not a
  purely observational pass.
- Detection-only livestream rounds stop before `IdentifySpeaker`; enabling the flag alone cannot
  add proposals to that round. The historic watcher also stops on identification enabled or queued.
- Local `.env` is disabled but retains `mode=enforce`. Defaults and dated production-action counts
  are not evidence of the effective settings or current profile pool in any executing worker.

This review checked repository code and saved evidence, not current production state. The old
zero-profile and fabricated "Visiting Speaker" causes have code fixes; verify outstanding data
cleanup rather than assuming either that it was applied or that it remains untouched.

#### Proposed delivery sequence

1. **Make proposal mode dependable.** Reproduce the sermon/short-talk mode and identity-protection
   gaps with failing tests before fixing them. Define one consistent contract: proposals may update
   their own evidence, but cannot become a reviewed identity, overwrite confirmed names, withdraw
   existing identity questions or alter other holds, visibility or publication. Disabled, no-match,
   ambiguous, missing-audio and provider-error cases remain distinguishable. Reject stale results
   and make retries idempotent.
2. **Integrate the evaluated encoder.** (The `speaker-id-ecapa` branch named in earlier notes is not in
   the repository, checked 11-10; start from the September record's method.) Subject to dependency approval, add ECAPA-TDNN using the
   existing speaker-identification interface. Pin the model revision and compatible CPU runtime
   dependencies, bake weights into the image and verify offline inference. Version the extraction
   policy and keep ECAPA embeddings separate from Resemblyzer profiles: dimensions, scores and old
   thresholds are not interchangeable. Start from the measured five-window approach; explicitly
   evaluate shorter talks and insufficient-speech cases rather than assuming five distinct minutes
   exist. Use the actual talk's audio, not a whole service containing several speakers.
3. **Build a verified reference library.** Use confirmed manual/ID3 identities across recording
   history, excluding placeholder names, catalogue codes, disputed labels and unverified model
   assignments. Reconcile aliases. Reuse saved embeddings only when source identity and extraction
   provenance can be verified; otherwise regenerate the affected evidence. Evaluate comparison with
   multiple recordings per person rather than assuming one centroid captures their history.
   Evaluate grouping recurring unknown voices so one confirmed name can reduce repeated questions;
   group membership alone must not propagate an unreviewed name as fact.
4. **Validate before adoption.** Hold out recordings across dates/eras, recent services, short talks,
   infrequent speakers and speakers absent from the reference library. Exclude the same recording,
   duplicate excerpts and shared-source copies from both reference and test sets. Report proposal
   rank accuracy, false accepted identities, abstentions/coverage and results by speaker population,
   with denominators and uncertainty. Derive any acceptance/margin rules from this encoder's evidence;
   old Resemblyzer thresholds and aggregate accuracy do not establish safe automatic assignment.
5. **Run a bounded proposal pass only after approval.** Reconcile the eligible current recordings
   and existing confirmations. Reuse suitable retained clips without repeating transcription or
   video processing; missing clips need explicit evidence acquisition, not an invented result.
   Store ranked names, source/span identity, model/extraction/reference-library versions and scores.
   Bind proposals to current evidence, preserve stale results as historical rather than current,
   and reuse RA6's review/batch-confirmation workflow with per-item exceptions.

#### Before freeze and any later automatic assignment

Present the implementation, held-out results, remaining unknowns, runtime cost and expected operator
work before deciding whether the next run can include proposals. Choose explicitly between a
separate bounded speaker pass and a tested integration into the selected pipeline mode. Before any
historic dispatch, record the permitted scope in P3's owning rulings register and reconcile the
runbook/preflight/watch with it; do not bypass the existing speaker-off stop or silently enable the
feature for every worker. Check effective cached configuration and worker versions, with a tested
return to disabled mode. Switching off does not undo prior assignments, which is why proposals and
confirmed identities must stay separate.

Run focused regression tests, PHPStan, Pint and the full parallel suite for implementation; Dusk
where review interactions change. Test provider failures and queue timing as well as successful
matches. Mock tests prove application contracts; actual held-out audio proves model usefulness.

Automatic assignment is a later decision requiring agreed precision/coverage criteria and evidence
for the populations it would cover. Unknown or ambiguous identities retain honest wording and
review; a high score is not confirmation. Planning this work grants no processing or release
authority. If evidence is insufficient before the next run, keep identification disabled and
record the residual identity work explicitly.

### 4.1f Making the next round the last (review 2026-11-10)

#### Work packages to the last round (review 2026-11-17) — follow these; the text below is the record

Read-only review of the plans, register, 11-16/17 work packages, code, CI and the local database.
Nothing was run. Where this block and the older text below disagree, this block is current.

**Corrections to the older text.** The push landed: `origin/master` is `37a913cd6`. Production
runs `61332ab29` (deployed 11-16 20:40 UTC, CI green). **HEAD `37a913cd6` is red in CI** and is
not deployed. Run 944's replacement (run 20934, service 569) completed 11-16 with its Psalm 77
address typed `sermon`. No data pass is in flight.

**Rules for the agent doing the work.** One package at a time, in order. Check each dated claim
against the code and database first. Failing test before a fix. No test or Dusk run during a data
pass; tests only from the main checkout. Nothing here authorises a round, a production change
or a release: those are the operator's (list at the end). Paid model and transcription calls are
authorised only for W3, W5 and W11 (W4 moved after the round, R21), within R17's $12 ceiling in total; stop and ask before
going past it. A build that moves a
cut owes W13 again. Put evidence in `storage/scratch/<topic>-<date>-wpNN/report.md` and update
the state column here in place; no diaries.

| Row | State 11-17 | Package |
|---|---|---|
| 1 Edge evidence and complete replay | Passed on `9ec03a526` (11-14); owed on the candidate. **11-29:** version 17 made all banked edge evidence stale; the pass covers all 450 members (`edge-pass-20261129/README.md`, four run lists) and runs after W18's re-run, before W13 | W13 |
| 2 Acceptance checks that mean reprocessing | 11-27: measured on a 45-run sample. No new shared cut-changing cause shown; L1–L6 triaged with no listening needed; join argument integrity and song stage 2 remain unassessed until the round; evaluator fixed for deleted subjects (`w9-acceptance-20261127/report.md`, W9 note) | W9 |
| 3 Open cut-changing items and review classes | Hold check, G14 and row 12 built; RA4 and RA5 classes to be resolved down to edge cases (G16); **Closed 11-27:** remainder listed (W5 note); low-confidence question kept; hand setting left to the round | W5 |
| 4 Stopped runs | 11-17: 954 corrected to 2 John 1:10-11 (curated); 844's Luke 1:26–56 confirmed from its analysis, X13 clean-up has run. Owed: operator review of 569 then re-extract; 945's review (`named-runs-20261117-wp08/report.md`). **11-29: no re-extract owed** (20934 typed the address `sermon`, sermon 1314 exists); 945's merge is moot under S18 (W8 note) | W8 |
| 5 Bytes and tags | Done; 49 sermons and 6 songs re-encode in the round (`peak-1055-20261112/pns-manifest.json`) | W13 |
| 6 Production census and rehearsal | 12-03: live census and binding inventory refreshed. Both sampled service rows were created by Email/OpenLP and passed quarantined apply, exact audit and replay on the copy. October required a verified catalogue alias. Across the candidate, 16 recording-only identities need rows and 41 services need catalogue parity. | W10 |
| 7 Talk-type detection and confirmation | 11-17: proposals stored on 283 of 334 (255 by model, $0.31); 201 of 225 typed match the labels, no exposing error. Bar ruled (T12); automatic confirmation, T11 withholding and the approval change built (`31b5d9278`) and applied: 165 confirmed, 6 withheld, 163 of 334 still questions. **W11 done.** Talks still wait on a named speaker (P8, W12) (`talk-types-20261117-wp11/report.md`) | W11 |
| 8 Repair route | Done 11-14 | — |
| 9 Weekly backend | 11-17: W3 decided (R20): production song ends use whisper-1 word ends through the same rule (sample: speech left in 3 of 149, upper bound 5.8%, accepted as residue); built (`02f1c34bd`): an OpenAI-provider run banks all four song-end windows and plans cuts with none unavailable; local timing unchanged. **W3 done.** 11-20: W4 moved out of the pre-freeze work to the transcription migration (R21) | — |
| 10 Fresh-services trial | Moved after the round as the take-over validation (R16, 11-17) | W17 |
| 11 CI-validated revision | 11-17: green again from `213a433cc` (W1 done: parallel-token disk roots in two tests, the song handler's audio rule); owed again on the candidate 11-29: `CodeRevision` no longer counts Finder's `.DS_Store`/`._*` (`56f392908`), which had made the clone differ from main and could have moved the frozen revision mid-round | W13 |
| 12 Windows derived twice | Built (`c0e81c4d6`); evidence top-up not counted | W13 |
| 13 Missing songs | 11-17: seven added locally (1163–1169; 1165's title and 4345 = "Welcome Home" confirmed by ear) and listed for OpenLP; they bind at W13's replay. **W7 done.** | W7 |
| 14 Round measures | 11-17: redraw comparison built (`ebd7b718f`). 11-27: stage capacity (wall × width) and logged spend added to `video-pass-status --performance-report` (runbook §5.4). Built; **done when the round's canary shows them** | W6 |
| 15 Pending production actions | 12-03: items 1–7 refreshed in the [register](PROD-ACTIONS-PENDING.md). Speaker identification is enabled in `enforce`; the settings change remains open before processing. | W10 |
| 16 Production configuration and capacity | 12-03: effective config diff saved. One CPU, 1,968 MiB RAM, 30 GiB free. Torch, Demucs, classifier and ECAPA weights present. No processing benchmark was run during the read-only visit. | W10 |
| 17 Speaker naming (new; G15) | 11-26: built and applied to local sermons (299 named, 48 waiting) and talks (260 named); production not deployed (W12 "Built and applied") | W12 |
| 18 Archive canary (new; G17) | 11-20: canary runs on `../crockenhill-audio-canary`; 4 defects fixed; holds open on 511, 516, 518, 154, 128, 241, 540, 545 and 498; A3 ground truth and the export/import/release/rollback rehearsal not done. 11-28: held cases settled; checks, version bump and stage C parts 3–5 owed 11-29: bumped (17); clone on `56f392908`; part 3 prepared (`stagec-20261129/` on the clone: withdraw, dispatch, saved answers, ground-truth check with baseline), blocked on the Staging drive; runs **before** the edge pass | W18 |
| 19 Wrong-recording checks (new 11-26) | 11-27: both checks built test first and running in `ProcessTranscriptWithAI`, committed (`6afa83802`, `1b6d1f174`); each raises a hold and withdraws nothing. Duplicate audio: 3 pairs held in 788,140 local pairs at the shipped 0.90 (62 at the brief's 0.75). Filed passage: 1 hold in 455 sermons with a banked analysis; 802 historic sermons unmeasured (no transcript). Evidence `storage/scratch/wrong-recording-20261127-wp19/report.md` | W19 |

**W1 — Master green.** Three tests fail in CI only, all checking media inside a run's recorded
staging context: `ExtractedSectionMediaCheckerTest::all_reuse_checks_…`,
`SongPublicationHandlerTest::it_checks_reusable_media_passes_with_video_only`,
`ApproveSectionForPublicationTest::approval_checks_media_only_in_the_runs_recorded_batch_root`.
Compare the CI test environment (`.github/workflows/deploy.yml`) with `.env.testing`, reproduce,
fix. *Done when* the Deploy workflow is green on HEAD. A green push deploys; that is safe while
production processing is paused.

**W2 — Put the operator decisions to the operator, once.** W3, W5, W11 and W12 wait on them.
Gather the "Operator decisions" list at the end of this block into one page or message: for each,
the evidence in two or three sentences, the recommendation and the cost or risk (register Q11).
Record each answer in the register with its date before the package that needs it starts.
Some decisions need a measurement first: W3's route, and W11's and W12's bars. Put those once
their numbers exist, not before. *Done when* each decision is answered or explicitly left open with what waits on it.

**W3 — Song-end word timing on production: measure, then choose (row 9).** The WP63 brief's
option A (whisper.cpp with DTW inside the production image) is **not adopted**. It would put a
second transcriber beside the API, add about 1.6 GB to the image and about 3 GB of memory
(estimates), and it rests on 28 of 31 heard endings against 25 of 31. Both of those figures are
whisper.cpp; whisper-1 has never been scored. Score three arms on the 31 heard endings of 11-08
(`storage/scratch/song-end-dtw-20261108/score.py`, targets `T`) and on every banked ruling on a
song end: (a) local aligned DTW, the baseline; (b) whisper-1's own word times through the same
agreement rule, as unaligned windows under their own rule identity; (c) no word rule, the
fallback built in `c6f90e508` (the voice-track ending where stems exist, else the planner's cut).
The 31 endings are 124 windows of 12 s, about 25 minutes of audio at whisper-1's $0.006 a minute
(checked 11-17), so about $0.15. Even if each short request were billed as a full minute it would
be under $1. Adopt (b) or (c) if it cuts no sung word and leaves no more speech than
(a) on the material cases. Consider option A only if both lose material endings; W10's capacity
figures then decide whether it fits. Whichever is chosen is one shared code path (G2). *Done
when* the choice is ruled in the register, built, and an OpenAI-provider run prepares edges and
plans cuts with no refusal. A change that moves cuts owes W13.

**W4 — Moved after the round (11-20, register R21).** No longer pre-freeze. The round transcribes
locally on whisper.cpp, the backend its thresholds were fitted on, and whisper-1 is retired on
2027-02-26, so this measurement is now step 1 of the
[production transcription migration](#production-transcription-migration-planned-2026-11-19), run on
the replacement backend before W17. The original brief below is kept as the record.

> *Original brief (11-17):* Every edge threshold was fitted on
> whisper.cpp tokens; whisper-1 has never been scored, and on production it also makes the
> full-service transcript that structure and song matching read. Declare a sample of 10 services
> and a seed. Cost at the 11-17 prices: a 70-minute full transcript is about $0.42, its edge
> windows about $0.15, and four structure draws on gpt-5.6-luna about $0.10, so about $7 for 10
> services, inside R17's $12 ceiling. Prepare edges and plan cuts with the OpenAI provider in a process of its own
> (evidence is namespaced by provider), read-only replay; compare with local cuts and banked
> rulings. *Done when* each difference class is fixed in shared code or named residue with a hold.

**W5 — Resolve the open review classes down to edge cases (row 3; register G16).** These are
not residue yet. Keep building shared fixes until only edge cases are left.
- **A class** is two or more sections that share a cause. Each class gets a fix in the step that
  owns it: a failing test first, a replay over the corpus showing no edge heard right moves and no
  content is lost, then application through the pipeline (G3).
- **An edge case** is a section whose cause no other section shares, or a source limitation (a
  dropout, missing audio, a dead feed). Only an edge case may stay as residue, under E23's
  conditions and with its hold kept. Rulings already made stand: 18422/335851, 1218/2686,
  1247/3092, §1572, §2718, the five breath cases and run 1019 (X15).
- **Stop a class** when everything left in it is an edge case. List those with their causes and
  put them to the operator once, at W13.

**Size (11-14 inventory, `final-replay-20261114/inventory.jsonl`; recount before starting and on
W13's inventory):** RA4 is 112 sections in 96 runs; RA5 is 249 sections in 181 runs. 67 of the
RA5 sections also wait on talk type or speaker; do W11 and W12 first, then recount.

**Order, cheapest and largest first:**
1. **48 song labels** where the catalogue song exists and only the label differs (Q6: "a title
   variant is not a question"). **Corrected and part done 11-26:** the 46 sections were not label
   differences; each was held by an evidence gate. Two gates contradicted S3 (any two sources) and
   are fixed in `SongCatalogueTitlePolicy`: the 0.75 floor no longer applies when the slides and a
   second source agree (13 sections; the stored slide text names the matched hymn in all 13), and
   the suspect-transcript veto no longer applies when the order of service names the song (6).
   Applied locally to those 19 (undo `review-classes-20261126-wp05/apply-undo.json`).
   **Veto change withdrawn on review, 11-26:** the structure model writes the title "as heard" with the
   planned titles in its prompt, so inside a damaged block `heard` can echo `planned`. The veto now lifts
   only for `planned` with `projected`; the 6 are held again (undo
   `codex-review-20261126/fixes/rehold-undo.json`). Left: 20
   with a single source (S3; two are title variants the resolver misses, 1243 Thee/You and 163668
   word order; 4345 binds to 1169 at W13's replay), 4 suspect with transcript sources only, 3
   chapter-marker mismatches. Section titles and item songs are not rewritten by the stored-row
   pass; song matching in W13 and the round writes them.
2. **Other song identities:** 19 single-source, 10 from a suspect transcript, 4 title-marker
   mismatches, 20 unidentifiable. 12 of the 20 are "Happy Birthday", which makes no clip and asks
   no question (register S13). **Not built (checked 11-20):** an unaccompanied "Happy Birthday"
   still reads as a song without music and goes to a reviewer (`SongSectionWithoutMusic`), and
   §361 still carries `unmatched_song_section`. Build S13 in the shared song step, failing test
   first: a birthday song keeps its order-of-service place, makes no clip and raises no question,
   weekly and historic alike. Apply it to the 12 sections and recount.
   **S13 BUILT AND APPLIED 11-26** (`App\Support\BirthdaySong`, used by song matching and the
   stored-row pass; the section stays a song, marked `birthday_song`): all 12 cleared (undo
   `review-classes-20261126-wp05/s13-undo.json`). The other identities in this item are open.
3. **35 transcript-repetition suspects** (§4.1d RA4: tell legitimate repetition from decoder
   loops before re-decoding). **Measured 11-26 (28 left):** 17 have no loop or gap in their run's
   current transcript, and every such flag corpus-wide (23) is on a run RT4 re-transcribed
   (R22). Their stored sermon text still comes from the old transcript (186 runs owe a re-slice,
   68 more with unsettled spans), so nothing is cleared before the round re-detects and re-slices.
   Cause fixed: `installServiceTranscript()` now screens the spoken sections again
   (`RescreenTranscriptHolds`), so a replaced transcript moves both holds. Left, to recheck on the
   round: sparse "Thank you" stretches (569, 1133, 1302's start, 3450, 4611, 335938) and repeated
   phrases (1302, 1530, 1593, 1985, 2157, 2175), some rhetorical, some decoder loops. Counts of
   text-derived review reasons before the round understate what is stale.
4. **173 low-confidence structures** (103 flagged, 70 by score). Find why first: low confidence is
   not cured by raising the score (§4.1d RA5). **Measured 11-26, nothing built (D9 decision
   owed):** 106 sections left; the score is each draw's own, the lowest kept, under 0.85. Over
   2,733 ensemble sections, all four draws agree on type and both edges within 15 s less often
   when the score is low (songs 33% against 52%; fewer than three draws support the section 25%
   against 1%), so the score carries something. Proposed rule: no low-confidence question where
   three of four draws agree on type and edges within 15 s: 62 of the 101 measurable meet it,
   24 sections would leave processing review (14 on RT4 runs), the rest keep other reasons.
   **Checked 11-26:** among the 62, no agreeing draw contradicts the section's song or reading
   (readings differ by a verse or are more precise; talk *type* often differs and keeps its own
   T12 step). Effect if applied: 14 song holds lift (still judged by the song publication
   policy), 7 reading holds lift (no output change, K11), and 17 talks scored under 0.85 would
   become eligible to publish once typed and named. **The score also gates outputs on its own**
   (`TalkPublicationHandler::isEligible`, `DetectServiceStructure` sermon auto-extraction), so a
   build needs one "confidence settled" test read by the question and both gates; removing only
   the question would leave those talks neither asked about nor published. Draw agreement is not
   truth, and none of the 62 has been heard. Build (if approved) in the ensemble composer so the
   round applies it. Scripts and rows: `review-classes-20261126-wp05/{agree,identity,outputs}.*`.
   **Heard 11-26, rule not approved:** the page cut at raw section times, not the planned cut, so it
   did not test publication (talks 4 of 5 right, songs 1 of 7). Edge step then run on 983, 1219,
   1239, 1244, 1296, 956, 1232 (`low-confidence-listen-20261126/{plan,words}.*`). By decoded words
   and classifier the planned cuts' starts are clean; ends of 806, 2972 and 2694 still appear to
   keep spoken words (the open "speech inside the section" class, unheard on the planned cut).
   Talk 2857's end cuts its last 0.15 s of sound; a level scan finds the shape on 15 of 183
   plannable talk ends (149 not plannable), unheard.
   **Planned ends heard 11-26** (page WNEoAKkzUDCvzoPcYvBYjK, 8): faults confirmed on 806 §806
   (cut 463.02, speech from about 456) and 1219 §2694 (cut 345.56, speech from about 341); both are
   a leader quoting the **next** hymn's words as they introduce it, over or just after the music.
   2972 §2972 ends right (the word decodes had suggested otherwise). Talks: 4 right; 1232 §2857
   clips the last 0.1 s (stored end, no edge window: the next line is over 1 s away; the operator
   suspects the source): a soft miss, left. The level scan is not a detector (4 flagged ends heard
   right). Open, not measured: whether words from the next song's title or lyrics, absent from
   this song's, separate such tails (E30 reopens only on new separating evidence).
   **Measured 11-26, read-only, nothing built** (`next-song-words-20261126/`): 957 songs with a
   next song (539 plannable, 418 judged at the stored end) give 31 hits. Words alone are not
   safe: sung shared phrases (a doxology) would cut 2638 and 3753, ruled keep. Requiring the
   classifier to hear speech (≥ 0.5) leaves 11 (5 planned), none against a ruling except 2694's
   10-24 "ok" at 345.33, which today's answer reverses; 806 enters only if music < 0.2 also
   counts, a condition fitted to it. Unheard: 939, 2500, 2718, 3192 (planned).
   **Heard 11-26 (page 9qNrMADUXZrQ1uoGfCtuMT) and DROPPED:** the rule's cut was better on 939,
   made no difference on 2718 and 3192, and on 2500 stopped before the singing finished (today's
   cut there keeps speech, so 2500's true end lies between 962.2 and 968.19). 806, 2694, 939 and
   2500 stay known "speech inside the section" misses, to recheck on the round's cuts. The
   low-confidence rule above is dropped too (operator agreed 11-26). Not yet banked into the
   ruled-endings regression set: the 11-26 answers on pages D5wL6sdaNpaka8V7gWzowG,
   WNEoAKkzUDCvzoPcYvBYjK and 9qNrMADUXZrQ1uoGfCtuMT.
   **Banked 11-26:** the two planned-cut pages are in `edge-rulings.json` (14 records); the raw-time
   page D5wL… is deliberately left out. Of the 8 met by today's cuts, 4 are captured as tests (929,
   1217, 1325, 1330). 1199, 1221, 1239 and 1256 capture but do not reproduce their live cut, so
   they are not in the test set (cause not found). **Decided:** S15 (tail exemption not built), S16
   (fade speech residue; re-hear §3666's new cut after the round).
5. **Order-of-service mismatches:** 42 same-type inversions, 23 unresolved item types, 3 shared
   items. **11-26, part done:** all 23 unresolved types were a closing hymn announced as the
   recording ends; 21 meet E26 (`UnrecordedSongAnnouncement`, in the song step and the stored-row
   pass; applied, undo `review-classes-20261126-wp05/ann-undo.json`), §1872 and §174663 have the
   hymn starting and stay held. **Song inversions (S14, operator 11-26):** all 21 were confirmed
   matches; the 19 with sung or projected evidence are cleared (undo `inv-undo.json`), 2 named
   only by plan and announcement are still asked.
   Undiagnosed: 8 non-song inversions (sermon, notices, talk), measured against items since
   replaced, so today's items can't judge them. Edge: 3 shared items (run 1299).
6. **Talk shape:** 19 audio dropouts, 11 interrupted talks, 8 fragments, 14 micro-sections, 18
   untranscribed speech before a section, 14 unowned speech beside a sermon. **Reviewed 11-26:**
   dropouts (16 left) are source limitations (edge cases; sermons and talks marked partial, P13);
   interrupted talks (6, D15) and fragments (3) are questions by ruling. Micro-sections were mostly
   songs: 14 song sections in review were never recorded, and now ask nothing about a clip
   (`UnrecordedSongReview`, E26, applied, undo `review-classes-20261126-wp05/e26-undo.json`;
   identity doubts stay). Untranscribed speech (16, 15 on RT4 runs) and unowned speech beside a
   sermon (14, 11 on RT4 runs; a question by F07) were raised on transcripts since replaced:
   recount after the round.
7. **Cut items:** the lyric-ended tail exemption (`wp60/brief.md`); speech inside a fade
   (1293/3666, 1290/3628); 1233's start; the no-passage stretches on 1044, 1258, 960 and 1163;
   music under a prayer and speech missed inside a section (read from W13's replay); the
   lyric-protection check on rendered clips (with W9). **11-26:** the published-cut hold (R1) was
   built 11-16. Not built: the lyric-ended tail exemption, which on the 11-09 measure releases 21
   holds including 3 endings ruled cut short (1814, 3282, 3886) that nothing else would hold:
   operator decision owed; class B (speech inside a fade end) residue also awaits confirmation.
   The rest waits on W13's replay or W9.

**Items 2 and 5 diagnosed and the closing list written 11-26** (read-only;
`review-classes-20261126-wp05/rest/report.md`). 656 processing-review sections, 231 in RA4/RA5,
each listed with its cause (a section can have two). 35 should clear at W13's replay or the round
(stale identity or order evidence, W7's songs, split songs); 8 were one class, slide decks and
images chained as one block in the same-type order check (28 of 39 inversions on 481 runs), now
ruled and built (register S17; stored flags clear on re-detection); 54 are edge cases or source
limitations; 9 are questions by ruling; 56 wait for a recount after the round.
**Low confidence, 102, read from words 11-26** (`low-confidence-review-20261126/report.md`;
nothing heard, no planned cut checked): 3 wrong (§3509 and §1044 readings start late; §128071 is
a played promotional video typed as a talk), 7 doubtful or not judgeable, 26 listed under another
cause, 66 where the words support type and identity but the edges are unheard. §1044 had all four
draws agreeing, so the dropped agreement rule would have released it. **W5 is not done:** those
edges are unheard, and the three faults have no fix.

**Planned cuts of the plausible talks, 11-26** (edge step on 51 services; page
QtQiE6PDNpd3kUbpbw4NK7, five answers): 18 of 24 clean on word timings (not heard); §3559 right;
§4704, §4569 and §335949 opened on the prayer's Amen, the decoder having timed the talk's words in
the quiet after it. **Built:** a start placed beside an Amen waits for the sound to resume (F4 by
sound); the replay of 885 plannable spoken sections moves four starts, those three and §2697
(same shape, unheard). Open: §1255 starts mid-sentence (a false full stop); §1987 loses its first
15 s into the carol before it. Rulings not yet gathered into `edge-rulings.json`. Songs (30),
readings (7) and sermons (5) are prepared and not yet triaged.

**Song faults traced and worked, 11-27** (`storage/scratch/song-fault-trace-20261127/report.md`).
Talk and song rulings of 11-26 were banked (`7a20e826a`); reading ends fixed or held
(`02afe9c8c`, `2f5991cae`; held: §1626, §2796, §3269, §3772, §161848, §246169, §335858).
**Built (`f9f82d83c`):** the split-line rule repeats while it moves, a further move needing a
decode that timed the word (§3038 → 414.78); a transcript line whose timing cannot be right no
longer blocks a song opening's full stop (§1240 → 1678.64, unheard). Replay of 835 plannable songs
moved only those two; 547 of 1,391 lack edge word timings and were not tested. The first version of
the split-line change broke §214775's ruled ending, caught by the suite and not the replay.
**Rejected:** no sentence trim where the classifier hears no speech (three ruled edges worse); three
versions of a sung-short-line guard for §1879 (spoken lines read as sung; four ruled endings move
about 1 s; six saved ruled cases fail). A song-end rule also moves the next spoken item's start
(`afterSongSound`), so a replay must cover spoken sections too.
§3769 needs nothing (register S10).

**For hand setting** (operator agreed 11-27; nothing set yet; Set edge on the service review
screen; all are held for review, as low confidence and not for the edge fault, so clearing that
review must set the edge first). Times other than §752's are read from evidence, unheard:

| Section | Service | Edge | Set near |
|---|---|---|---|
| §1879 | 2025-03-16 morning (635) | end | 8:48 (527.96) |
| §1288 | 2026-03-22 morning (735) | end | 1:21–1:23 |
| §3680 | 2021-12-19 morning (453) | start | 3:50 |
| §3680 | 2021-12-19 morning (453) | end | 5:27–5:29 |
| §752 | 2025-02-09 morning (628) | start | 21:07 (ruled 10-24) |
| §1255 | 2026-04-12 morning (1010) | start | 20:26 (1226.16, "Do please sit down. And I've asked Andrew…"; ruled `short`; speech after a song belongs to the next item) |
| §3269 | 2022-09-18 morning (451) | end | 17:54 (about 1074.5: after "…and praise.", before "Let's continue singing") |
| §3772 | 2021-12-12 morning (428) | end | 16:02 (about 962.4: after "…saviour Jesus is.", before "And we want to continue to sing") |

§4370 (2020-12-13 morning) cannot be set this way, because Set edge covers sermons, short talks
and songs only. It does not need to be: its dropped verse is now asked as sermon 1346's
composition question (`e1eef7e25`).

**Remaining held spoken ends and faults rechecked 11-27** (read-only,
`storage/scratch/w5-readings-20261127/`). The seven ends held by `2f5991cae` were three readings,
two talks and two sermons, not seven readings. An unresolved edge is enforced only where an output
is planned (`PublicationPlanValidator`), so each was planned as the output that cuts it:
- **Readings outside any sermon** (§1626, §2796): no output, so nothing asks, and nothing needs
  to.
- **§246169** (Luke 15, run 894): cut with its sermon, but its end meets the next part, so no cut
  is made there. Nothing is lost.
- **Sermons** (§161848, §335858): the sermon plans are not refused. They end on "So it's time
  we added ours." and on the preacher's Amen, read from words.
- **Talks** (§3269, §3772): held correctly. Both stop after the first word of the next song's
  introduction ("Let's | continue singing", "we | want to continue to sing"). Two cases are too
  few for a rule, so both are added to the hand-set table above.

§1044 and §3509 (readings starting late) are not cut with their runs' sermons (981 cuts
1051+1053, 1280 cuts 4785+4787), so neither reaches an output. Their remaining hold is
`structure_untranscribed_speech_before_section`, owed a recount after the round.

§1987's lost 15 s sit under a transcript "Thank" (994–1007.9 s) / "you" (1007.9–1016.2 s) laid
over real speech. That is item 3's sparse "Thank you" class, which is rechecked on the round's
transcript, not a fault in how talk starts are placed. §128071 is the only played video among the
corpus's short talks: the talk-type step already answered "none of these", and it is held and
unpublished.

The dashboard's benediction exemption was deleted 11-27. The flag is only ever set on readings,
and a reading's low confidence no longer asks.

**W5 remainder, 11-27: every case left, with its cause and hold.** This is the list for W13.
*Hand-set edge cases*, each with a cause no other section shares; held until set (table above):
§1879, §1288, §3680 (start and end), §752, §1255, §3269, §3772.

*Edge cases and source limitations, held:*
- §128071: a played video typed as a talk; held by talk type.
- 16 audio dropouts: P13 partial.
- §1872 and §174663: a closing hymn that starts as the recording ends.
- 3 shared items (run 1299).
- §2857: last 0.1 s clipped; a soft miss, left.
- §3666: fade speech; S16 residue.
- The 54 edge cases or source limitations on the 11-26 closing list
  (`review-classes-20261126-wp05/rest/report.md`).

*Questions by ruling*, which stay:
- 6 interrupted talks (D15) and 3 fragments.
- 2 song inversions named only by plan and announcement (S14).
- Unowned speech beside a sermon (F07).
- The four sermon composition questions on low-confidence readings (999, 1235, 1346, 1352;
  K11 amended).
- The 9 questions by ruling on the closing list.

*Low confidence on songs and talks*: **kept (operator 11-27).** The agreement rule was dropped
11-26, and 5 of the 18 songs held only by low confidence were faulty, so the score still catches
faults. The question stays as residue under E23, with its hold kept.

**Hand setting withdrawn (operator 11-27).** The round re-detects and re-plans these sections, so
an edge set now would be redone anyway. Each one stays held, so nothing wrong is published. If a
fault recurs, the round asks about it again on the round's cut. The table above records where
each edge was read to belong, for checking the round's cuts against.

*Owed on the round's output* (cannot be judged on transcripts since replaced):
- The 56 sections on replaced transcripts, including 16 cases of untranscribed speech before a
  section, among them §1044 and §3509.
- The sparse "Thank you" and repeated-phrase stretches, among them §1987.
- 8 non-song order inversions.
- The known speech-inside-section misses 806, 2694, 939 and 2500.
- The lyric-ended tail exemption (S15).
- 35 that should clear at W13's replay.

**W5 closed 11-27 on this list.** The round's recounts are carried into W13, not done here.

For each class report sections before and after, questions per service (Q15), what moved, and
any paid calls (within R17). A fix that moves cuts owes W13; batch them so W13 runs once. *Done
when* every class is resolved and the remainder is one list of edge cases, each with its cause
and hold.

**W6 — Round measures (row 14).** Add a read-only redraw comparison to
`structure:ensemble-batch-report`; take `video-pass-status --performance-report` before and after
each stage; report cost from logged tokens and name what is unlogged; CPU as wall seconds times
worker width unless the operator wants more. *Done when* the canary shows each.

**W7 — Missing songs (row 13; register S12).** Add the songs to the **local** catalogue before
the freeze, the way "Rejoice" was added on 10-21 (song 1162). Give each row its catalogue title,
the lyrics seen on its slides (from the section's OCR metadata) and `import_metadata.local_addition`
with `by`, `reason`, `added_at` and `evidence`, so the next OpenLP sync updates the same row by
its canonical key and does not make a twin. The songs are My God How Wonderful Thou Art, Great
Providence of Heaven, Christ the Word from Everlasting, Did You Know?, Strength Will Rise and
Creation Sings the Father's Song (sections and first lines in `sol-20261116/wp61/partA-missing-songs.md`).
"Welcome Home" is added only once section 4345 is shown to be that song. Then list every local
addition, 1162 included, in the song curation plan as "to add to OpenLP" for the operator. No merge
and no identity change. The sections bind on the next song matching: W13's replay and the round.

**W8 — Named runs.** 20934: operator reviews `/admin/services/569`, then `sermons:re-extract`
(`run-944-refreeze-20261115-wp42/v2-commands.md` §6). 1019: sermon 954 still reads 3 John
1:10-11; correct to 2 John by the hand-ruled route. It then stays held into the round as named
residue (operator, 11-17).
1380: sermon 844 now reads Luke 1:26–56 with no provenance; confirm and record it, and check
that X13's seeded-residue clean-up has run on it (844 is one of the three seeder rows). 945: open
review. 1107 and 1143 stay held. *Done when* each is finished or listed held in the freeze record.

**W8, 11-29 (read-only).** *20934:* the Psalm 77 address came back typed `sermon` (section 363194,
181.0–941.3 s), and sermon 1314 (2024-05-12 evening, Psalms 77:1-20, 919.37 s, quarantined) was cut
from it, so the handoff's retype and `sermons:re-extract` (needed only for a `short_talk` result) are
not owed. What is left is the operator's listen, and the round re-cuts it on version 17 anyway.
*945:* the open answer is the All People/doxology merge (§679/§680, `run-945-doxology-20261115-wp48/`).
Both sections fall within §678–683, which S18 counts as played recordings, so after the round's
`MarkPlayedRecordings` step they make no clip whatever their structure. The merge answer is not
banked: the round's marking settles the output, and the three accepted edges (§671, §683, §687) are
checked against the round's cuts instead. W8 closes with 1107 and 1143 held, 1019 named residue (X15).

**W9 — Pre-freeze acceptance on the historic outputs (row 2).** The audit's "Before the freeze"
lanes, agent-first, on a declared sample of historic services and the replay's planned cuts:
source-first completeness, every assembled join, transcription gaps, detector evaluation, song
protocol stage 2/M2/M4, and questions and minutes per service. *Done when* each lane reports
checked and unassessable counts and every finding is fixed and measured, held, or named. The
fresh-services trial is **not** here: it moved after the round as the take-over validation
(register R16, W17).

**W9 measured 11-27** (`storage/scratch/w9-acceptance-20261127/report.md`; 45 of the 452 replay
runs, seed 20261127). Joins, transcription gaps and source-first structure were checked by
instrument; whether each join keeps the whole argument needs reading or listening and was not
assessed. Song stage 2 measured 55 of 143 services: 77 wait on open ensemble questions. Review
minutes cannot be taken before there are answers. Listening questions L1–L6: triaged below.
*Detector evaluation, corrected the same day:* the case book was not unscoreable as a whole (8 of
205 cases named a run, section or sermon that had gone), but the evaluator would have scored a
deleted section as `correctly_silent` or `missed`; it now scores `unassessable`, test first.
Against the 09-24 evaluation, 29 of the 31 transcript cases that stopped being `contained` are on
runs since re-transcribed that no longer record the block. **Limit:** section ids are reused by
re-detection (§3368, recorded as the song "Your Word", is now a sermon), and the book records no
type or window to catch it, so section cases give no regression verdict on current state and will
give none after the round. Not built.

**L1–L6 triaged 11-27 from words, classifier and levels: no listening page needed** (L5 was asked
and answered, S18). L1: no sustained singing outside a song section during any of the six services,
and no song section over six minutes. L2: unsectioned or `other` stretches are spoken material that
no output takes (D25's to own); 18434's 218 s sermon introduction is in the replay's planned cut (K18).
L3: the 1239 stretch is a prayer and its handover; the four skipped short talks are separate talks.
L4: four of the five windows do have transcript lines; 1324 2035–2055 does not, one of 7 such
stretches (15–25 s) inside sermons in 449 assessed runs (1154, 1205, 1242, 1288, 1324, 1368, 1370).
`UntranscribedSpeechRecovery` decodes these when a run is re-detected; check the seven on the round's
output. L6: 962 §842 takes in the rest of the music; 1040 §1507 and 1243 §3027 now stop before
speech; 1326 §4134 stops where the feed drops to digital silence (595–605 s).

**W10 — Server visit (rows 6, 15, 16).** Refresh `deploy-readiness-20261116-wp58/server-visit.md`
for the deployed revision. Read-only on the server: revision, `migrate:status`, idle queues,
`config:show media-processing` saved for a diff with local, the transcription provider (default
is `mock`), speaker identification off (PROD-ACTIONS item 1, needed before any production run),
`nproc` and memory, torch/demucs/classifier present in the image, the census export and a dump.
Reconcile PROD-ACTIONS items 1–7, items 3 and 4 before the binding map. Then locally: compare,
enumerate the binding map, rehearse one small era on a production copy. The dump's hand-entered
preacher names feed W12 step 2, so W10 comes before W12's reference library.

**2026-12-02/03 refresh.** Production image `55fc497976404e54911c028b602a9d3ad76b551f`
had no pending deployed migrations and all ten queues were empty. The live snapshot contains
5,399 rows, 804 hashed assets, 35 missing transcript paths and zero seed matches. The SQL dump
restored and both candidate-only December 2 migrations ran on the isolated copy. The inventory
disposes all 704 production sermons. In the video era it carries 82 enrich candidates, one
explicit service correction (703), 63 leave-as-is dispositions and four holds (718, 720, 726 and
764). It records 365 local create candidates and 1,361 clip relinks by canonical song key, with
one clip missing its catalogue entry (local song 1162, "Rejoice").

**Video rehearsal held.** The 2023-10-29 morning and 2023-12-03 evening bundles bound to
production sermons 674 and 672. The 86 transferred assets and both incumbent MP3s passed SHA-256
verification. The exact preflight first refused because the two church-service identities were
absent from the production copy. Across the candidate inventory, 448 of 450 distinct date/slot
identities have no production service row. Adding the two empty date/slot records on the copy let the pair
reach convergence. Both services then held with zero applied, zero files in quarantine and no
change to the incumbent recordings. Prospective evidence-set hashes match for both services.
The computed pre-review projection hashes differ because the local canonical projection carries
`livestream_projection.source_segment_ids` and the exported assertion carries
`livestream_projection.source_segment_keys`. A portable representation is needed on both sides
of the canonical comparison. Prove the service-row prerequisites and repeat quarantined apply,
exact audit and no-op replay before freezing. Evidence is in
`storage/scratch/deploy-readiness-20261116-wp58/w10-20261202/report.md`.

**2026-12-03 follow-up.** Commit `9d0aa2cbc` makes segment provenance portable in the canonical
hash (projection policy 7). The isolated audio canary's 19 services were re-finalised under G19.
All 19 hashes changed and every item order was preserved. The four- and five-service rehearsal
bundle pairs were exported again. The earlier convergence, audit and release evidence is for
policy 6. On the two earlier video fixtures, both policy-7 machine-only hashes now reproduce on
the destination. Re-finalising the already-reviewed fixture produced a review bound to the old
Manual list, so it still held against the empty destination.

The media exporter now checks automatic finalisation against the same projection, policy and audit
as the convergence exporter. A separate recording-only fixture of the two samples passed
quarantined apply and exact audit under policy 7. Apply created 92 quarantine assets and replay
created zero. This exercised the automatic path on the production copy with fixture identities
and refreshed review flags. The source-lane rehearsal below is still the W10 acceptance check.

Use IC7's Email and OpenLP lanes before video. Stage the exact production-bound Email assertions
and OpenLP manifest in the local review workflow before finalising video. Bind the review to the
combined evidence and to the pre-video base the destination will actually have. Use the
production-copy apply to verify both prerequisites, including the manual-review path where video
adds a conflicting proposal. Empty service rows are only for own-run-only identities still absent
after the source lanes. The August evidence comparison found 429 of the 448 missing identities
covered by Email or OpenLP, including both rehearsal services. Its estimate of 221 conflicting
projections across the 450 services is provisional until the current source lanes have run.
The `service-tracking:prepare-historic-service-identities` dry run and apply are bound to Bundle A.
They prove recording-only membership with the exact evidence-set hash and leave missing source-lane
prerequisites visible. Four isolated recording-only identities were created and replayed.

The current Email bundle was rebuilt from all 553 approved entries with reusable parses and no
paid calls. It staged 658 revisions across 632 identities on each isolated copy and created both
sampled production-copy service rows. On the 450 video identities, the Email-only checkpoint gave
409 matching evidence sets and 41 mismatches. The 41 all have a song-catalogue assertion difference
(46 assertions in total). A shared catalogue and matching normalized evidence are therefore
prerequisites alongside identical files. Reconcile the song catalogue on both sides before either
source import, then compare active revision hashes before recording reviews. The 614-archive
OpenLP manifest passed the current preflight and all 614 archives imported on each copy without
failure. After both lanes, 434 of the 450 video identities carry planned evidence and 16 identities
still need a recording-only row. The 41 evidence mismatches remain. The current source projection
found 215 conflicting services, 235 with complete audits and 431 changed item lists.

Both sample service rows were created by the real source lanes. The combined evidence and
prospective projection hashes match across the copies for both. December 3 evening has ten
projected items and no conflict. On the isolated source copy, reprojection replaced the
compatibility-era item list and its superseded proposal was marked stale. The resulting automatic
bundle pair applied to the restored copy, created 49 quarantine assets, passed the exact audit and
created zero assets on replay. October 29 morning initially had twenty projected items and two
song membership and order disagreements. Both trace to the same song. The Email calls it “What a
Faithful God Have I”, the chorus of catalogue song 587, “Lord I Come Before Your Throne Of Grace”.
After adding the alias to both isolated catalogues and replaying the approved Email entry, the
19-item automatic projection matched on both sides. Quarantined apply created 43 assets, exact
audit passed and core database and file hashes stayed equal on replay. The shared catalogue still
needs the alias. See `storage/scratch/deploy-readiness-20261116-wp58/w10-20261202/` for the private
evidence, including the exact 16 identities and the pre-alias census of 215 conflicts.

The latest SQLite found in scratch, `song-catalogue-transfer-20261002.sqlite`, contains 1,160 songs
and predates all eight local-only entries 1162–1169. W7 wrote 1163–1169 to the local Laravel
`songs` table and catalogued them as additions for OpenLP. Song 1162 was added there on October 21.
Use a catalogue input that includes the later changes when resolving the lane hash mismatches.

**2026-11-17 visit record.** Production ran image `589d2d5a6` with no pending migrations.
All ten queues were empty at the observation, with Horizon and the scheduler running and
import ingress open. Production has one CPU and 1,968 MiB RAM. Torch, Demucs and the pinned
audio classifier weights are present. Effective transcription is OpenAI and speaker
identification is enabled. The private return under
`storage/scratch/deploy-readiness-20261116-wp58/w10-20261117/` includes the redacted config
diff, checked SQL dump, and a complete 5,399-row census. The census verified 804 asset hashes
and reported 35 missing transcript paths. Its seed gate stopped acceptance on one alias,
ID 19 (`guest speaker`), whose parent is `Guest Speaker` and is referenced by a manually
assigned sermon. The other four seed checks were clear. The alias needs a disposition before
using this census for binding. Production actions are reconciled in the
[pending actions register](PROD-ACTIONS-PENDING.md). The binding map and production-copy
rehearsal remain open pending census acceptance and the preacher review in items 3 and 4.

**Seed-gate disposition (11-17): alias 19 is not residue; census accepted.** All 54 production
aliases are their own preacher's lower-cased name (one batch, 2026-02-18), so `guest speaker` →
preacher 19 "Guest Speaker" is that preacher's name. The seeder's alias is the same text pointed
at Visiting Speaker. The signature compared the text alone; it now also needs an owner named
otherwise, in the census, bundle refusal and `sermons:clear-seeded-residue` (which would have
deleted production's real alias). Re-applied to the captured rows bound by hash, every kind is
zero (`census-seed-reevaluation.json`). Nothing on production was changed.

**Binding map enumerated (11-17, local, read-only).** The visit's local census was cut short by a
full disk; the local graph was regenerated from the database (sermons and songs as before; clips =
every `song_videos` row per song). Of 150 production sermons in 2020-03-22…2026-08-23: 83 have a
unique local date/service/type candidate, 3 are operator holds (718, 720, 726), 6 are duplicate
production rows, and 58 have no local candidate — all 2022–23 evening sermons, production-only.
The duplicates: 624/625 (2022-07-03 evening) and 627/628 (2022-07-24 evening) have no local
candidate; **702 and 703 (2024-03-03 morning) both match local 896 and need one chosen.** Songs:
production and local numbering never coincide, so all 319 songs with clips (1,361 clips) need a
relink by canonical key; one, local 1162 "Rejoice" (S12), is absent from production. Files:
`sermon-identity-candidates.json`, `clip-song-candidates.json`. The production-copy rehearsal
still waits on items 3 and 4, which W12's voice library now feeds.

**W11 — Talk types, confirmed automatically (row 7; register G15).** The proposal step is built
(rules first, then the model) but has never run on real sections, and every talk still needs a
confirmation (T2) and an approval (`TalkPublicationHandler::requiresApproval()` returns `true`).
This has to land before the freeze, not after. A proposal of "sermon" or "not a talk" changes the
service's structure, and so its cuts: run 944's Psalm 77 address was one.
1. Run the free preview of `service:propose-talk-types` and report how many talks the rules
   decide and the model calls for the rest. Apply within R17's ceiling (worst case about $4).
2. Measure against the study's labels and the operator's 22 answers
   (`storage/scratch/talk-type-rules-20261111/final-labels.json`, `operator-answers-20261112.json`).
   The held-out half was seen during rule refinement, so this measure is optimistic. The
   independent check is the fresh services after the round (W17). A type found wrong there is
   relabelled through the type step with no re-cut, because the outcomes that change structure
   are not automated (step 3). Report a confusion table by type. Count separately the two errors that expose
   something: a non-sermon typed `sermon` (public), and a testimony typed as anything else
   (released to members; G10 withholds testimonies).
3. Build automatic confirmation in the shared step, for weekly and historic alike. A type is
   confirmed, recorded `source=automatic`, when the evidence meets the bar the operator rules on
   from step 2's numbers (amending T2); anything below the bar stays a question. **Ruled 11-17
   (T11):** a "not a talk" proposal is withheld automatically, and a "sermon" proposal stays a
   question (7 of 334 in the study).
4. A talk with a confirmed type and no reason, flag or hold advances through
   `AutomaticPublicationJudgement` as a song does (G14). Remove the unconditional `true`.
5. Apply over every existing short talk before W13, so the replay sees the structural outcomes.
*Done when* the bar is ruled, steps 3–4 are built with tests, the pass is applied, and the
remaining talk questions are counted. The series field on the review form can follow the round.

**W12 — Speaker named automatically (new row 17; register G15, P9).** §4.1e has had a go since
11-09, dependency changes included, but nothing is built: there is no ECAPA code (checked 11-17).
Locally 444 sermons carry the placeholder preacher (`preacher_source=default`), all from 2020–26
but one, and 11 a model guess, all awaiting review; 807 carry an ID3 name (2003–13).

**Revised 11-17 (P9): written evidence names; the voice groups, confirms and carries.** Voice
cannot name a preacher it has never heard, and visitors are both its weakest population (76.6%
nearest-recording accuracy without the three dominant speakers) and the people most often named in
writing or aloud. The regular preacher is the reverse: rarely written down, near-certain by voice.
Sources, read 11-17 (read-only):

| Source | Gives | Measured 11-17 |
|---|---|---|
| Production's hand-entered names | A direct name for the matched local sermon (P7 keeps it), and reference audio | April 2025 dump: 128 sermons 2020–24 named (117 Mark Drury); ~380 from 2014–19 bridge the ID3 archive's 2013 end. W10's dump adds 2025–26 |
| Spoken introduction in the service transcript | Mostly visitors: "we have a visitor today, Brian Hassler, who's going to preach", "Terry Bear from Cold Harbour Evangelical Church will be our preacher" | A crude pattern matched 85 of 457 stored service transcripts, with false hits; already transcribed |
| Order-of-service email or text | As above, less often | 45 of ~470 emails from 2020–26 mention preaching or a speaker; none in 2022–23 |
| Preaching/leading rota | Every service, visitors included | One in Drive (July–September 2016). The operator may obtain 2020–26 later; **build without it** |
| Google calendar `speaker` | Unknown | 3 local events; W10 checks production's |
| Video | No names: a fixed front camera, no captions or name slides | Face recognition rejected: same never-seen limit as voice, video only where the audio is already good, a new model dependency, and children's faces in children's talks |

Steps, in order:

1. **Proposal mode safe (§4.1e step 1), unchanged.** Failing tests first: a proposal never
   overwrites a confirmed, manual or ID3 name; `TalkSpeakerService` honours the mode.
   **Built 11-17 (red → green, suite 11,795 green).** `IdentifySpeaker` skips a manual name
   (`skipped_confirmed`), re-reads the source under a row lock before writing and records `stale`
   when a name was confirmed mid-run, and in any mode but `enforce` writes nothing to the sermon.
   `TalkSpeakerService` stores a non-enforce verdict as `predicted` only. This mattered more after
   W11: a shadow match written as `reviewed` would have let a typed talk publish without approval.
   Nine existing tests had relied on the default `shadow` naming speakers; they now set `enforce`.
2. **W10's dump before the library.** Production's hand-entered names bind to the matched local
   sermons as names (P7), and their audio joins the reference library as confirmed identities.
3. **One named-speaker evidence step** over finished sections, the same shape as W11's talk-type
   step and needing no round, shared by weekly and historic. It reads the service transcript's
   spoken introductions (welcome, notices, the lead-in to the talk) and the order of service, and
   returns names with verbatim quotes. Bind each name to the right service: "next Sunday … Andrew
   will be preaching" names the next service, not this one. Resolve first names, roles ("the
   pastor") and abbreviations against `preachers` and `preacher_aliases` as at the service date;
   record a name that resolves to no preacher as itself, never as a guess. Measure the extraction
   on held-out services before trusting it. No new dependency.
   **Built 11-17, not yet run:** `speakers:extract-names` (free preview by default; `--apply`
   makes the calls) stores `speaker_name_extractions` and `speaker_name_mentions`. A mention is
   kept only if its quote is verbatim in the passage it cites and contains the name. Resolution is
   read-only (`alias`, `full_name`, `first_name`, `ambiguous` with candidates, `unresolved`) and
   never creates a preacher. The OoS semantic parser is untouched (its fingerprints feed
   structure). The weekly pipeline phase waits for the measurement. Measure against production's
   hand-entered names (April 2025 dump: 128 sermons 2020–24) before any use.
   **Run 11-17 ($0.31 + $0.25 re-run, flex; 1,109 documents, 0 failed)**
   (`storage/scratch/speaker-names-20261117-w12s3/report.md`). The pilot changed the prompt (exclude
   people preaching at other churches; "last Sunday" binds back), and a missed introduction in an
   8-second gap between sections changed the lead-in to the 4 minutes before each talk. Results:
   - Coverage: 88 of the 444 unnamed local sermons have a preaching mention at their exact service
     (96 with date-only mentions), 48 resolved to a preacher record. 184 of 334 talks have a talk
     mention.
   - Against production (124 services; 114 are the pastor, rarely named): 8 agree (5 full, 3 first
     name), 2 conflict, 3 date-only. Both conflicts are wrong-date bindings, not misread names. A
     forwarded email's "Laurie is preaching this Sunday" meant the week before. "In a few weeks
     time … Ralph is going to be speaking" was bound to that evening.
   - Two truth visitors (Joshua Bell 2023-11-19, Malcolm Jones 2024-05-12) are named nowhere in
     their transcripts. Only the voice can reach them.
   - **Conclusion:** text alone is not an automatic-naming source (2 wrong dates in 10 checked).
     It is a name source that needs the voice to agree, as P9 already says.
4. **ECAPA (§4.1e steps 2–3).** Five averaged windows over the section's own audio, beside the
   torch already in the image; pinned weights baked in. Reference library from confirmed names only
   (ID3, production hand-entered, operator-confirmed; never the historic-video sermons' current
   names, which the operator treats as all wrong, 10-23). Group recordings by voice (average
   linkage, deliberately over-clustered); same-day morning/evening pairs are a strong extra link.
   **Encoder built 11-17:** provider `ecapa`
   (`EcapaSpeakerIdentificationService`, `scripts/extract_ecapa_embedding.py`), version
   `spkrec-ecapa-voxceleb@0f99f2d0/5x60-centred-v1`. Both Dockerfiles pin torch 2.15.0, torchaudio
   2.11.1 and speechbrain 1.1.2, and bake the model at revision `0f99f2d0`, load-tested offline at
   build. Re-embedding six of September's recordings matched their stored vectors at cosine
   0.9996–0.99999; ~9 s per recording on local CPU. Recordings under 200 s get the same centres
   clamped inside the clip (a 90 s talk gets 3 windows) instead of September's skip under 300 s;
   that population is unmeasured. Under 15 s of audio is its own outcome, not a failure. The ECAPA
   layers were verified in throwaway Ubuntu 24.04 / Python 3.12 and bookworm / Python 3.11 images,
   and the rebuilt Sail image embeds offline as a non-root user with no network (after two
   Launchpad PPA 503 failures). Embeddings are stored per sermon and audio hash
   (`speaker_embeddings`, `speakers:embed`); the library, grouping and held-out measurement
   follow the corpus pass.

   **Measured 11-17** (evidence `storage/scratch/speaker-library-20261117-w12s4/`,
   `measurement.json`). Corpus pass: 1,227 of 1,263 sermons embedded, all with 5 windows, 0 failed,
   0 too short; 36 have no audio on any disk. Library = 824 recordings, 88 speakers (748 ID3,
   76 production-named via the W10 map's unique candidates; ID3 and production never disagree).
   Leave-one-out nearest named recording, same-date neighbours excluded:
   - closed set 715/763 = **93.7%** (CI 91.8–95.2); dominant three 98.0%; **everyone else 78.9%**
     (CI 72–84); 2003–13 93.2%; production-named 2020–26 72/73.
   - by similarity: ≥ 0.90 → 98.3% (605); 0.85–0.90 → 90%; 0.80–0.85 → 93%; below 0.80 → ~52%.
   - open set (own speaker removed): 62/824 still named at ≥ 0.90, but **52 of those are one
     recording**, sermon 291 ("Trevor Baker", 2006-06-25), which sits at 0.97 to Bryan Martin.
     Without it: 9/823 at 0.90, 20/823 at 0.85. The rest at ≥ 0.93 are four cross-date pairs at
     0.99 with different hashes and different ID3 names (78/205, 139/194, 279/283, 280/284): a
     re-encoded duplicate or a wrong tag, i.e. library noise, not encoder error. A margin does not
     help in the open set (the impostor is one confident neighbour).
   - text vs voice (232 preaching mentions bound to a service): 64 agree, 18 disagree, 11 voice
     picks one of the text's candidates, 6 outside them, 72 name no preacher record.
   - grouping (average linkage): 341/378 unnamed 2020–26 recordings fall in a single-name group at
     every cut 0.25–0.35; mixed labelled groups rise 11 → 17 as the cut widens, so cut fine (0.25).
   - short talks: **unmeasured**; only sermons are embedded.

   Reading: above ~0.90 the limit is the library's labels, not the encoder. Before step 5 adopts a
   threshold, the library needs a listening pass on its outliers (291, the four 0.99 pairs, and
   the closed-set errors outside the dominant three: Laurie Everest / Brian West / David Williams,
   John Carrick / Bryan Martin). That listening is the same work PROD-ACTIONS items 3–4 ask for.

   **Listened 11-17** (page `NMgUVB5UCihQ6pW76omrdu`, answers in
   `storage/scratch/speaker-listen-20261117/answers/`; 49 recordings the voice disputed, each against
   reference clips). Tag wrong on 6: 291 → Bryan Martin, 283 → Peter Clarridge, 194 → Oliver Gay,
   205 → John Carrick, 976 → Gareth Clarridge; 108 is a partner update, not a sermon. Tag confirmed
   on 17 (incl. 78, 79, 270, 298, 314: the voice was wrong). **13 had no preaching at their
   midpoint** (9 songs, 3 noise/static, 3 Bible readings, two read by Dave Manderscheid), so the
   fixed windows embedded songs and other voices; the rest could not be told by ear. No record was
   changed; the corrections are `overrides-listening-20261117.json`, applied in the measurement only.
   Re-measured with the relabels (selection-biased upward: the voice chose which tags were heard):
   closed set 95.0% (everyone else 81.4%); ≥ 0.90 → 606/608; **open set 2/823 named at 0.90,
   9/823 at 0.85** (was 62 and 142); text vs voice 76 agree / 6 disagree. Also dropping the 13
   no-preaching recordings: 96.8%, everyone else 86.7%, 2/810 at 0.85. Next: windows from speech
   only. The corpus is being classified (music/speech, the pipeline's own classifier) to choose
   them and to count how many old "sermons" hold songs, i.e. are partial services (operator
   suggestion, 11-17: put the older recordings through the whole pipeline, and improve their audio).
   **Speech-only windows 11-18** (`embed_speech.py` → `embeddings-speech-*.jsonl`; outputs `-speech`): same
   five centres, each 60 s built from the 12 nearest 5 s windows the classifier calls speech (speech ≥ 0.5,
   music and singing < 0.3); 1,064 recordings re-embedded, 163 newest unclassified at the time kept fixed
   windows. With the relabels and the 13 dropped: **no gain** — closed set 96.8% → 96.7%, 2 wrong at
   ≥ 0.90 either way, coverage at strict thresholds +2 to +10, false names at loose thresholds up (at
   0.80, 51 → 62 of 810), pure labelled groups slightly fewer. The fixed windows were already mostly in
   speech; the songs and silence only spoiled the handful heard (and the silence-padded 498, 516, 518,
   535, now < 36 speech windows). **Keep the fixed-window policy**; speech selection does not earn a
   change. Chatter and other voices are untouched by either (a reading is speech).
   **Built and applied 11-25/26** (the rule is `SpeakerNamingRule`; bars in register P10, P11). It
   supersedes the design in steps 5 and 6 below where they differ.
   - **Library and data (local only):** 21 track-code "preachers" moved to the placeholder, duplicate
     preacher records merged, 5 listened tags corrected, production's hand-entered names applied as
     `manual` except unsupported 2025+ "Mark Drury" labels; first-name variants resolved at read time.
   - **Sermons:** `speakers:name --apply` named 299 of 347 unnamed sermons as `speaker_model`
     (automatic, never joins the library). 48 stayed unnamed (35 written names the voice does not
     back, 12 no evidence, 1 conflict). Undo files in `storage/scratch/speaker-naming-20261125/`.
   - **Weekly:** `IdentifySpeaker` embeds the sermon and applies the rule; `enforce` writes a named
     verdict, `shadow` only recorded it (deleted 12-25: G32, #1507). Talks go through `TalkSpeakerService` to the same rule, with
     embeddings on `speaker_embeddings.service_section_id`.
   - **Written names are not collected weekly:** `speakers:extract-names` is still a command only.
   - **Talks:** a section with no cut of its own is heard in its time window of the run's service
     audio (`e7faae50d`; 14 of 14 sections with both picked the same closest speaker). Local: 331 of
     334 talk sections embedded. Listening on the run-audio group, 11-26
     (https://claude.ai/artifact/UzoYtMWszsEYcpZZ15rkbf, answers in
     `storage/scratch/talk-voice-check3-20261126/`): 16 of 16 audible clips matched the rule,
     including sermon 1182 (Laurie Everest, now `manual`). Section 4775's clip held no sound.
   - **Applied to local talks 11-26:** 245 named by rule, 15 from the listening answers
     (`manual`), 38 no match, 31 shortlists, 3 short or without audio. 4775 and 4611 were left
     unasked. Undo snapshot: `apply-undo.json` in the same folder.
   - **Measurement corrected on review, 11-26.** `--measure` now scores the bars through the naming rule
     itself (0.15 lead, silence filter, 10-recording bar, subject not counted). At the ruled 0.80: voice
     alone names 573, wrong 2 (the earlier table said 697 and 11); open set 3 of 168 (was 6). The whole
     rule over 883 confirmed sermons: 574 named, 2 wrong. **By cohort:** dominant 509 named, 0 wrong;
     regular 60, 0 wrong; **visitor 5 named, 3 right, 2 wrong** (sermons 280 and 439, listened below). Talks confirmed by hand: 15 named right,
     0 wrong, and 0 of 15 named as someone else with their speaker taken out of the library. All 15 come
     from listening answers, so this bounds the talk false-name rate only loosely (about 20% at 95%).
   - **The two visitor "errors" listened 11-26** (https://claude.ai/artifact/HDZQdBKeCyr1Ce2Jhcjm74,
     answers in `codex-review-20261126/listen/answers/`). Neither is shown to be a naming fault.
     439 is a whole fellowship service tagged "Steve Marchant And Others", so no single name scores it.
     280: operator, "definitely not Bryan … an English accent". Its 0.99 match is sermon 284 (tagged
     Bryan Martin, "God's Soverign Favour To David"), which **holds a copy of 280's audio** (envelopes
     line up at about 4 s; both transcribe as "Ambition", Luke 18). The encoder was right and 284's file
     is wrong. 284 matches nothing else at 0.75, so it has misnamed nothing.
   - **Duplicated audio (11-26).** Of 184 voice pairs at 0.975 or higher, four hold the same audio:
     78/205 (both John Carrick), 116/271 (both Bryan Martin; the audio is 116's), 280/284 (the audio is
     280's) and 525/526 (both Steve Marchant). The check searched ±60 s at the same position, at 0.975
     and above only, so it is a lower bound.
   - **Sermon 284 withdrawn 11-26** (operator: "We should also unlink the audio. This sermon apparently
     doesn't have an available recording"), locally through
     `sermons:record-without-recording 284 wrong_recording` (new reason). Its voice embedding is deleted,
     so it has left the library (undo `codex-review-20261126/fixes/sermon284-undo.json`). The operator
     then asked for the other duplicates to be fixed too ("We should fix those as well").
   - **Four more wrong files withdrawn 11-26** (a whole-file check over 7,917 pairs at 0.95 or higher):
     205 (copy of 78), 271 (of 116), 526 (of 525) and 283 (of 279), each filed under a passage the audio
     does not preach. 205 and 283 are back to their original preacher, Bryan Martin: the 11-17 relabel
     heard the copy, not their sermon (undo `codex-review-20261126/fixes/pairs-undo.json`). Re-measured at
     0.80: voice alone names 570, wrong 1 (439).
   - **Open for the operator:** 194 (filed Ephesians 4, preaches Matthew 14) and 291 (filed 2 Corinthians
     12, preaches 1 Samuel 22) have no copy elsewhere, but their audio is not their sermon either; both
     were also relabelled on 11-17. 1167 and 1168 are one recording entered twice (12-10 and 12-11-2022).
     **Ruled and worked out 11-26:** operator, "194 and 291 should be flagged". Both are marked for review
     locally with `recording_metadata.suspect_recording`; audio and preacher unchanged (undo
     `codex-review-20261126/fixes/flag-undo.json`). The only visible marker is the preacher-review one,
     which does not show the reason (a W19 hold needs its own). The right date for 1167/1168 is Sunday
     11 December (1167): both source files say "Sunday 10th December 2022", a Saturday. 1168 is left over
     from backup run 1249, superseded by 1248 on 09-10; both are quarantined.
     **1168 removed 11-26** (operator: "Yes") by `historic-import:retire-run` on run 1249: its three files
     moved under `superseded/` on `historic_quarantine` (rows in
     `codex-review-20261126/fixes/sermon1168-undo.json`). Retirement makes the `2022-12-10-morning`
     identity dispatchable again, so **W13's membership must leave the backup source out**.
     A wrong file with no near-identical voice pair would not be found this way.
   - **Silence guard, built and applied 11-26** (register P12). Silence embeds to a fixed vector:
     4775's silent stretches matched Steve Marchant at 0.80 (its 25 s of speech matched Laurie
     Everest at 0.85) because five of his 2009 references are wholly silent where the encoder
     listens. The encoder now stores `audible_share`; all 1,227 sermon and 331 talk vectors were
     re-made. Below 0.70: 12 references (11 Steve Marchant, 1 Jez Heath) and talks 4775 and 4611.
     Measured on confirmed names: named wrong 2 before and after; named 589 → 582 (the silent
     recordings); the one real loss is Jez Heath, whose two recordings can no longer match each
     other. No applied talk name changed. Some fully audible 2003–05 recordings also sit near the
     silence vector (0.30–0.63); not investigated.
   - **Partial recordings (register P13):** a sermon or talk whose own section carries
     `structure_talk_audio_dropout` is marked `partial_recording` by sermon creation. Applied to
     sermons 894, 924, 979, 1015, 1027, 1218, 1247 and 1263; the flagged talks have no record yet.
   - **Owed:** sermon 914 still holds an old model guess (Laurie Everest) that the rule does not
     back (written "Jeff Laws", closest voice Geoff Laws 0.77); the unnamed sermons and talks;
     production (PROD-ACTIONS item 9). P3 and the runbook's speaker-off stop are unchanged for rounds.

5. **Naming rule.** A written name and the voice agreeing (the voice's nearest confirmed speaker or
   group) names automatically. Either alone is a ranked proposal, unless the voice alone meets the
   operator's measured bar. They disagreeing is a question. Neither: P8, the talk waits. A group
   membership never propagates an unreviewed name as fact.
6. **Validate (§4.1e step 4)** on held-out recordings, reported for the pastor, regular local
   preachers and visitors separately, with denominators. The operator rules the bar.

In the same build, change the runbook's speaker-off preflight and watcher stop (§5.1, §6 step 4)
and amend P3. Run the bounded pass over every finished sermon and talk before W13; it moves no
cut. *Done when* the bar is ruled, naming is built and tested, the pass is applied, and every
placeholder preacher is either named or waiting as a counted question. PROD-ACTIONS item 1 (off on
production) stands until this is deployed. A rota found later is one more written source in step 3.

**W18 — Archive canary passes on the candidate (row 18; register G17).** The 2003–13 audio-only
archive runs on the same frozen revision as the round, so its canary must pass before the freeze:
[audio-only plan](AUDIO-ONLY-SERVICE-RUNS-2026-11-17.md) §8 stage C's content, publication and effort
bar, A3's written ground truth, the open holds settled, and the capacity figures (§8) that size the
archive dispatch. A defect it finds is a commit before W13, like any other.
*11-28:* the held cases are settled (audio plan, notes at the end); still owed are §15.3 item 1's remaining checks,
the processing-version bump, and stage C parts 3–5. *11-29:* bump made (`7c11c5e35`); part 3 prepared and runs
first of the remaining pre-freeze work, before row 1's edge pass, so a defect it finds lands before that pass
(audio plan §15.3 item 1, note 11-29). *Done when* stage C's
pass is recorded and the held-out recordings for stage D are named.

**W19 — Catch a wrong recording (row 19; planned 11-26, built 11-27).** Operator, asked whether the
pipeline checks for this: "There should be". It does not. The upload hash stops only byte-identical
files, and `FlagPublishedReferenceContradictsSermon` needs a sermon section from structure detection,
which audio and direct video uploads never run; where analysis wrote the published reference, both its
sides come from the same audio. Six wrong 2003–13 files were found on 11-26 by hand (284, 205, 271,
283, 526 withdrawn; 194 and 291 open; W12's record). Two checks, each for weekly and historic uploads
alike, each **raising a hold for the operator and withdrawing nothing**:

1. **The same audio as another sermon (build first).** Keep a compact loudness fingerprint per sermon,
   compare every new recording with the others at any offset, and hold both when they share audio.
   Measured basis (`codex-review-20261126/fixes/dups2.py`): 100 ms loudness envelopes, duplicate when
   two of three 20 s probes correlate at 0.75 or higher at one offset; over 7,917 pairs it flagged five,
   all the same audio (four wrong files and 1167/1168, one recording entered twice). Unrelated 20 s
   probes reached 0.62 in one control, so the margin is not wide. That run compared only pairs whose
   voices were already 0.95 alike; the build must compare without that filter and report its false
   holds over the whole catalogue before the rule is fixed. It cannot catch a wrong file with no twin
   (194, 291).
2. **Audio that does not match what is filed.** Where a person or a tag filed the passage, compare it
   with the passage read or preached in the transcript, on every pipeline. The heard side must be
   derived without sight of the filed one (check first what the analysis prompt is given; riding on that
   call is the intention, not verified). A different opening reading is legitimate (899's carols), so a
   hold needs no heard passage to overlap the filed one, and the false-hold rate is measured before
   it is switched on. It cannot judge a recording with no filed passage.

**Order.** Both change processing code, and stage D (G17) runs on the round's frozen revision, so they
are committed before W13. Neither moves a cut. They also belong before the production voice library is
built (PROD-ACTIONS item 9 step 3), so no copy becomes a reference. *Done when* both are built test
first, each has its measured false-hold rate on the local catalogue, and 284's and 194's cases are
regression tests. The one-off sweep of the existing catalogue is separate and not scheduled (operator,
11-26: "We don't need to do it now").

**Owed after W19 (11-27, register G18; built 11-27, see the register):** weekly sermons are published at creation, before W19's checks run, so a hold there only flags. G18 makes weekly start unpublished and publish at the end of the chain when nothing holds it. The archive and historic release already refuses an unreviewed W19 hold (`1b6d1f174`). Build G18 before W13.

**W19 built 11-27** (evidence: `storage/scratch/wrong-recording-20261127-wp19/report.md`). Both checks run
from `ProcessTranscriptWithAI` on every pipeline, wrapped so a failed check is logged and never fails the run.
Each writes the hold already used for 194 and 291, `recording_metadata.suspect_recording`, as an entry under
`checks` with `needs_preacher_review` set (`SuspectRecordingHold`); neither touches audio, preacher, publication
or a cut. A hold is derived: it is withdrawn when the evidence goes, and the same evidence is not raised again
after the operator saves the sermon.
1. *Same audio* (`HoldSermonsSharingAudio`, `SharedAudioMatcher`, `LoudnessEnvelope`, table
   `sermon_audio_fingerprints`): one byte per 100 ms of RMS level, kept per sermon and re-measured only when the
   file's sha256 changes. **The threshold shipped is 0.90, not the brief's 0.75 (operator agreed 11-27; the
   three matching pairs go to a listening page; measuring check 2 on 2003–13 is "not yet").** **11-27 later:** the
   transcripts settled the three pairs without listening (`duplicate-pairs-20261127/report.md`). 214 and 369 were
   withdrawn as `wrong_recording`. 347 is a Good Friday address recorded over 201's tape; its usable first 16:12
   is owed. The matcher probed from one side only, so it missed 347 against 201. It now probes from each side in
   turn (regression test), and the 0.90 count is unchanged because 201→347 was the only one-way match. The table
   was filled for 1,253 existing sermons from W19's envelopes at no cost, and the check on 347 holds 347 and 201.
   Measured with no voice filter
   over all 788,140 unordered pairs of the 1,256 local sermons whose file was found (1,576,280 ordered; sermon 843's
   file was not found): 0.75 matches 62 pairs, nearly all spurious (a few recordings, 38/214 among them,
   correlate at 0.75 to 0.87 with many others); 0.80 matches 22, 0.85 matches 5, 0.90 and 0.95 match 3. The 3
   (38/214, 201/347, 292/369) each have at least two probes at 0.91 or more at one offset, are not listened to, and
   are not yet held locally. The highest second-best probe among all other pairs is 0.863, so the margin at 0.90 is
   narrow. The five withdrawn copies and 1168 have no audio left, so the catalogue no longer holds the earlier
   six; the earlier measurements had two of three probes at 0.93 or more for each. The numpy measurement and the PHP matcher
   agreed on 465 pairs (65 matches). Cost: about 13 s of ffmpeg per recording to fingerprint, and about 50 ms per
   pair compared, so about a minute against the whole catalogue.
2. *Filed passage not heard* (`HoldSermonFiledUnderAPassageNotHeard`): the filed passage is the sermon's
   reference unless its provenance is `ai_analysis` or `generated`; the heard passage is the analysis's reference.
   The analysis prompt is given the transcript and the list of existing series names only, never the sermon's
   reference, title, preacher or date, so the heard side is derived without sight of the filed one. (The
   structure model is given the planned order of service, so a section's `sermon_reference` is not used.) A
   sermon is held only when no heard passage overlaps the filed one **and** the transcript never names the filed
   book and chapter, which is what clears 899's carol case. Measured over the 455 local sermons that have a banked
   analysis and a transcript (454 from 2020 to 2026, one from 2003): 1 hold, sermon 899 (filed Matthew 2:1-12, heard 2 Corinthians
   9:15; its recording is right and its reference is the known wrong one), 3 make no claim (analysis found no
   passage), 451 clear. Without the transcript leg there would have been 5 holds (876, 917, 945, 998 as well). The
   other 802 sermons (all 2003-13) have no transcript and no analysis locally, so the check is unmeasured on the
   archive; measuring it needs a local Whisper pass over 491 hours and about 800 analysis calls, estimated at
   US$20 at the list price in `openai-price-snapshot-20260928.json` (gpt-5.6-terra, 2.00 input and 12.00 output
   per million tokens), and was not spent.
Regression tests: 284's case (`HoldSermonsSharingAudioTest`, a copy of 280's audio starting a few seconds
differently, both held, nothing withdrawn) and 194's and 291's (`HoldSermonFiledUnderAPassageNotHeardTest`, plus
the job test). The existing catalogue was not swept.

**S18 detection built 11-27** (register S18; evidence `storage/scratch/s18-recorded-songs-20261127/report.md`).
A new step, `MarkPlayedRecordings`, runs after the refining projection, so it is inside the detection round and
before any clip is cut; a failed check is logged and never fails the run. Each song section keeps a loudness
fingerprint read from its run's RMS log (`LoudnessEnvelope::fromRmsLog`, table
`service_section_audio_fingerprints`; no new ffmpeg pass). It is compared with every other song section
(`PlayedRecordingMatcher`: three 20 s probes at 25/50/75%, coarse then fine, two at 0.90 or more within 1 s, both
sides probed, sections under 40 s not probed). Both sections of a match are marked `played_recording`. A marked
section keeps its title and identity questions but makes no clip (`SongPublicationHandler::isEligible`), and its
clip questions are settled as for an unrecorded song (`UnrecordedSongReview`, dashboard low confidence). Two runs of one church
service, and a superseded run, are never partners; two sections of one run are, when they do not overlap. The
mark is derived and lifted when the match goes.
- Measured over 826,255 pairs of 1,355 song sections (RMS logs missing for 52 sections, which the round
  regenerates): 111 pairs at 0.90, 110 sections (67 published locally). 26 of the 29 known leads; missed 2641
  and 3353 (19 s) and 3350 (played once). 680 and 3351, which have no clip, are found. All 111 pairs are one song except
  for differently titled copies ("Opening hymn" 4458; the doxology 680 split from All People; 10,000 Reasons spelled
  two ways) and **one open pair, 1107/1187 (2026, Glory Be / How Sure the Scriptures, both 138 s, probes 0.93 to
  0.95): owed one listen** (same recording, or the same tune sung live). The full 100 ms search finds 118 pairs; the shipped coarse step
  misses 8 (one-off pairs inside clusters already marked) and adds only 1107/1187.
- Not found, by design (operator 11-27: "I don't mind those songs producing clips, I just don't need them to"):
  a recording played once. 72 of 139 probed singing-ban songs match nothing; loudness statistics do not separate
  recordings from live singing.
- Applies at the round. Nothing is marked locally yet (the table needs `artisan migrate`).

**W13 — Candidate revision (rows 1, 11, 12, 18).** *12-04: done to the draft freeze record on `529f768f4`;
see "State 12-04" at the top.* *11-29:* W18's re-run, then the edge pass on all 450 members
(row 1), come first. After the last cut-changing commit: full gates and
CI green; evidence top-up for moved windows; the guarded replay (harness in
`final-replay-20261114/`) with post-flight PASS; inventory and routes; moved ends reconciled
against rulings (words and levels first, a page only for what needs the ear); K21 recount; then
the freeze record: membership, routes, held list, named residue, for both the video corpus and the
audio-only archive (G17). The 251 runs re-transcribed on 11-23/24 (audio-only plan §14.5c RT4; register
R22) still carry sections detected from their old text, so their route is re-detect, never recompose;
none has banked draws that fit its new transcript (checked 11-24), so `rerun-redetect` takes them
even unnamed.

Carry forward W10's exact Email and OpenLP inputs and the resulting local combined-evidence
proposal census. Finalise what the evidence settles and record consequential unresolved cases in
the held list. Before freeze, prove the sampled production-copy apply, exact audit and no-op replay
with the same source-lane inputs.

**W14 — The round.** Runbook §§3–8, on the operator's dispatch authority. Two operations on the one
frozen revision (G17): the video round first, then the audio-only archive (stage D), each with its
own membership, holds, measurements and rollback, and never running at once. **W15 — After it**,
single-run routes only: R15's backfill and demotion, `verify-output-generations --hash`, held
releases, audit §7, thumbnails (regenerated after W12's names), AM15. A class defect found later is a commit plus the single-run routes
over the named runs, never another corpus-wide dispatch. **W16** production convergence
(programme §§7–8). **W17** weekly take-over (§4.2): the services recorded from 2026-08-30 run on
production through the ordinary upload route as the take-over validation (register R16). That
is the independent check of every automatic rule, talk types and speaker names included. It
reports source-first completeness, unflagged errors, and questions and review minutes per
service. A finding there is fixed in shared code and applied to historic runs through the
single-run routes.

**What stays manual after all this:** only consequential residue that the measured rules cannot
settle (an unnamed speaker among it, P8), and the release decisions reserved to the operator
(C1, G4). W11 and W12 remove the per-service talk-type confirmation and most speaker naming.
Count what is left per service in W9, on the round, and in W17 (Q15).

**Operator decisions, to put together:** the song-end timing route after W3's measurement; the
bars for automatic talk types and speaker names, once measured (W11, W12); the edge cases left after W5, once, at W13; review of service 569 (W8); the
server visit (W10); dispatch authority (W14); where the originals from 2026-08-30 are (W17).
Decided 11-17: the $12 ceiling for paid measurement calls (R17); classes are resolved, not
parked (G16); the three converted batch-only tests from `wp74` are kept; a birthday song makes no clip (S13); 1019 stays held into
the round as named residue (X15).

**Status: planned 11-10 from a review the operator asked for; nothing built, run or decided by
this section.** The operator wants the next round to be the last and as much automation as is
reasonable (G13). The review read this plan, the runbook, the audit, the programme, the register
and the 11-07 review inventory. It ran no processing and did not look at production.

**State on 2026-11-16 (supersedes "nothing built, run" above for these items).** Final code is
`8bf3d5311` (the talk-type work ends `8e1b0822e`; `8bf3d5311` fixes the importer's dry run, which
overflowed MySQL's sort buffer by loading whole log rows to name a skip). Validated locally on
`8e1b0822e`: full suite, PHPStan, Pint, Dusk 64 of 64; `8bf3d5311` has its importer file's 50 tests,
Pint and PHPStan. The `reference_provenance` migration is applied locally. **Run 944's replacement
is running** (register X8): retired, purged, and `2024-05-12-evening` dispatched 11-16 as run
`1868e98f-40d0-4d7c-a7e6-8d1cde2adf76`, 1 of 463 under operation
`historic-09e9a926927af3b8a36ba3e0e51f66f1`. **Owed, in order:** (1) review the new recording on
`/admin/services/569`, retype the Psalm 77 address to `sermon` if it returns as `short_talk`, then
`sermons:re-extract` (handoff `v2-commands.md` §6; no preacher); (2) sermon 954's reference
correction to 2 John 1:10-11 (needs the migration, now applied); (3) run 1019's partial recording,
released once its reference is corrected or kept held, operator's ruling; (4) `service:propose-talk-types`
over the 355 short-talk sections in 288 runs: the preview is free, `--apply` makes paid calls (luna
$0.20/$1.20 per million tokens standard, about half on flex; worst case about $4, 355 calls of
8,000 tokens each; not yet measured on a real run); (5) the server visit
(`storage/scratch/deploy-readiness-20261116-wp58/`), still NO-GO until it is validated and pushed.
**Superseded 11-17:** the push has landed (`origin/master` = `37a913cd6`); production runs
`61332ab29`; run 944's replacement completed as run 20934; HEAD is red in CI (work package W1).

**Review 11-16, at the operator's request: what is left, and what the checklist did not cover.**
Read-only; nothing was built or run. The operator ruled that weekly runs on production with the
Whisper API (register R13) and agreed to the rest, so rows 9–15 are added below.

- **Review automation is the largest unbuilt part.** The 11-14 inventory has 873 sections with a
  processing-review reason: 141 clear on application, 355 are routed to a repair stage and 377 are
  reserved for the operator. `automatic_repair` in `ReviewReasonRouter` means "routed to a stage",
  not "a built repair exists". The 355 fall as RA3 150, RA5 147, RA4 93, sound treatment 17, hold
  recheck 3 (a section can sit in more than one). RA4 and RA5 have no build. RA3's hold check on
  the published cut is unbuilt: `CANDIDATE_END_TOLERANCE_SECONDS` is still in
  `SongPublicationBoundaryEvidenceService` (checked 11-16). Build that first, then decide RA4 and
  RA5 class by class from the inventory; each class is built and measured or recorded as left as
  it is (row 3).
- **The 377 reserved sections** are 335 talk type (302 of them also speaker) and 42 content holds
  and others. Neither talk type nor speaker changes a cut. **Superseded 11-17 by G15 (both
  automated before the freeze, W11 and W12):** speaker
  identification (§4.1e) and talk-type measurement and confirmation (steps 4–5 below) follow the
  round as bounded passes over finished sections.
- **Row 2 has not started** (audit status table). It is the main risk of a second round.
- **Row 1's last replay is on `9ec03a526`.** Twelve commits follow it; they touch
  `ProcessingPipelineBuilder` and the `structure_missing_preached_reading` flag. The replay and
  the inventory are rerun on the frozen candidate after the last cut-changing build.

**"Last round" means the last corpus-wide dispatch.** A later finding is repaired on the named run
through the routes the runbook already has (`sections:recut`, `ProcessingRunOrchestrator::reExtract`,
`sermons:re-extract --held-section`), under the same hash and hold checks. That is repair through
the pipeline, not another round. It only works if the repair route outlives the round (row 8).

**Why the round would not be the last as the plan stood.** A round allows one recompose and one cut
per run per commit, and any commit restarts every worker (runbook §1, §4.2). A defect found after
the freeze therefore cannot be fixed inside the round. Four things were set to surface defects
only after the freeze: the audit's checks, the edge evidence, the unbuilt cut-changing work and
production. Each row below moves one of them ahead of the freeze.

| # | Before the freeze | Done when | Owner |
|---|---|---|---|
| 1 | **Edge evidence for every member, then a complete replay.** Run `historic-import:prepare-output-edges` on every remaining member before the freeze, not as the round's first stage. It writes evidence files and the run's and sermon's composition metadata (`compose()`; source read 11-11), and never changes a run's status or cuts. 42 runs were prepared 11-07 and 91 more were timed 11-09 (`storage/scratch/edge-step-20261109/`); recount what is left. **Pass run 11-12 on `99b6287a9`, authorised by the operator** (`storage/scratch/edge-step-20261112/`): all 423 members (435 in the 11-07 inventory less the 12 stopped runs), four shards, 09:13–12:57 UTC, every shard exit 0 and no error field in any run's output. Decoded fresh: 6,768 of 9,936 song-tail windows, 1,104 of 1,612 fade-cut windows, 32 of 8,679 edge word windows; 276 of 403 fade cuts had stems separated; the rest were already banked. Sentence checks: 388 edges, 1 asked, 107 reported unchecked (to be explained by the replay). It must be topped up for any window a later change moves. The replay and the inventory are next. Run it after the last edge-moving change (row 3), because evidence is keyed by window, model and signature. Then rerun the replay and the inventory. | No sermon end is unassessable for missing evidence (430 on 11-07); stems exist at every fade cut; replay and inventory are rerun on the candidate revision with every moved edge accounted for. | §4.1a steps 2–3; runbook §4.2 |
| 2 | **Acceptance checks whose failure means reprocessing.** Run them now on current outputs and the replay's planned cuts, with rendered audio where the question is audible: source-first completeness on a fresh declared sample (omitted talks, readings, songs and long `other` sections); the transcription-gap follow-up and H10's transcript-negative runs (a failure needs re-transcription); every assembled sermon join; the detector/transcript evaluation; song protocol stage 2/M2/M4. Checks that need the final bytes (full decode, hashes, delivery, thumbnails, editorial fields) stay after the round. | Each lane reports checked/unassessable counts and findings. Every finding is fixed and measured, held, or recorded as residue before the freeze. The post-round audit then confirms; it should not be the first look. | Audit §0 "Before the freeze" and §7 |
| 3 | **Every open cut-changing item gets one of two answers: built and measured, or left as it is and named.** No item stays "pending" at the freeze. The list is below. | Each item below carries a build commit and measurement, or a recorded disposition (held, soft miss under E23, named residue). | §§4.1a–4.1d |
| 4 | **Stopped runs.** 15 historic-era runs are stopped and not excluded (1145 is excluded). 11 are parked on a sermon content hold: 1003, 1019, 1039, 1084, 1095, 1107, 1121, 1176, 1187, 1373, 1380. Four failed for their own reason: 882 (no RMS data for a song period), 904 (transcription interrupted by a host shutdown), 945 (structure failed validation, sections cover 64%), 1143 (several speech blocks over the sermon threshold). **Routes 11-14** (`storage/scratch/checklist-20261114-wp23/row4-stopped-runs.md`): 882 and 904 are excluded as duplicate recordings (runs 18426 and 18432 are kept; operator agreed 11-14); the 11 held runs take `sermons:re-extract --held-section` and a release page (1003 done as the row 8 test); 945 retries through its own failure; 1143 stays held. **Held cuts run 11-14** (`storage/scratch/held-cuts-20261114/`, row and file before-images per run, one at a time): 1039, 1107, 1084, 1121, 1176 and 1187 completed, each with its hold unchanged, no new failed job and the sermon re-cut (ends 8–40 s earlier; summaries and points rewritten by the re-run analysis). 1373 failed in extraction at 20:29 when the Staging drive disconnected (FFmpeg "Device not configured"); its rows are unchanged. **Finished 11-15** once the drive was back: 1373's interrupted extraction job ran again when the workers restarted and completed; 1095, 1380 and 1019 completed through the same driver (holds unchanged, no new failed job; 1380 gained its missing sermon audio); 945's retry passed structure validation (21 sections) and completed. **Release findings 11-15** (`storage/scratch/held-release-20261115-wp44/`): eight loop holds measured as gone (loop absent from the saved text, text equal to the current span slice, delivered audio matching the banked decode) and were released on that measurement with the operator's agreement, after six RA2 reconciliations that rewrote no text: 1003, 1039, 1084, 1095, 1121, 1176, 1187, 1373. Three went to the operator's ear (page `Egy5iKjR29fG2AAw92boHM`): 1107 stays held ("the audio is cutting in and out. It is not usable"), 1019 stays held (passage cannot be told from the clip; the weeks around it may settle it; K16 still open), 1380 is confirmed as Luke 1:26–56 against its saved Luke 2:1–20 label and stays held until the label is corrected. Routes for those three and 945's open review are in `storage/scratch/held-followup-20261115-wp45/`. | Each has a route written down (held-section cut and release page, retry through its own failure, or exclusion with a reason) and is either a round member or explicitly out. | RA1 routes; runbook §4.2 |
| 5 | **Anything that changes encoded bytes or file tags.** Diagnose 1055's +5.6 dBTP video peak and scan the corpus for the same cause. **Diagnosed 11-12** (`storage/scratch/peak-1055-20261112/`): the treatment reaches the encoder at −1.5 dBTP; the video's audio is one channel duplicated to stereo, and FFmpeg's AAC decoder reconstructs the encoder's noise-substitution (PNS) bands with a right-channel transient of +5.6 in the first second. Apple's decoder gives +0.1 on the same file. `-aac_pns 0` removes it in both decoders (−1.1/−1.1) with no change in loudness and 0.03% in size; mid/side and intensity stereo are not the cause. The reproduction's first 47 packets match the delivered file byte for byte. Stored reports: 57 videos over the peak target, 55 on this dual-mono speech path (parts by excess: 33 under 1 dB, 18 at 1–3, 7 at 3–6, 1 over 6). **Measured on all 57 failing parts in current runs, 11-12** (each part's audio encoded alone, with and without PNS; `pns-results.jsonl`, 119 min): with PNS off 51 of 57 meet the −0.5 target against 23 as encoded alone; a left/right difference over 0.5 dB appears in 21 baselines and in none with PNS off; loudness moves by at most 0.1 LU; PNS off is never worse by more than 0.2 dB. Six stay above target: 1346 part 2 at +3.2 on both channels and 1341 part 2 at +0.4 (a second cause, not PNS), and four within 0.2 dB of target. **Limit of this measurement:** only 20 baselines reproduce their recorded peak, because a later part of a joined output is encoded after the parts before it; a faithful check of those encodes the whole joined output. No cut position is involved. **Fix not built:** the flag belongs in the shared video audio encode (`VideoExtractionService`), and the encode recipe is also described in `MediaProcessingVersion`, so adding it raises which existing outputs count as stale and how the round re-encodes them (391 runs are routed to the edge step only). `HistoricVideoReencodeConcatenator` encodes AAC too and has not been checked. **Ruled 11-12 (register A5):** build the option for every new encode, keep it out of the processing signature (edge words, stems, sentence checks and song-introduction checks are all keyed by that signature, so adding it there would discard every banked window), and re-encode only the affected outputs in the round. **Built 11-12 (`cbd6a12ff`):** `-aac_pns 0` on the shared video audio encode; the signature is pinned by a test; each treatment report records `video_encoding.aac_pns: false`, so a new encode can be told from an old one. **Round route (proposed, not run):** 49 sermons through `sermons:re-extract`, and 6 song sections (961/827, 962/841, 964/874, 1052/1602, 1059/3697, 1309/3929) by expiring those candidates and `sections:recut`; the list is in `storage/scratch/peak-1055-20261112/pns-manifest.json`. Six parts are expected to stay above target under A4 (964/874; sermons of runs 1009, 1017, 1042, 1341, 1346). The fallback concatenator keeps duplicated stereo, so it can show the same fault; its recipe is fingerprinted and was left alone. P5's partial-recording wording: the podcast summary is built and tested (`5f816aa63`); the downloadable MP3's tags are not, and no tag-writing path exists. Read 11-12: the flag is set by hand on the sermon (`SaveSermonDetails`) after the MP3 is encoded on every path, and a direct audio upload is published as uploaded, so tagging cannot ride on the existing encode. It needs either a new finalisation step before publication or a rewrite of a published file when the flag changes. Three local recordings are flagged, all livestream. The public page and the feed already say it; the API resource does not carry the flag. **Ruled 11-12 (register P6): named residue; the tags are not built.** **Built 11-12 (`b3c71c516`):** the API response carries the flag and the page's wording, and the audio descriptions in structured data say it too. Speaker's name, read from code 11-11: branded thumbnails bake it in and can be rebuilt from the retained frame; feeds read current data; MP3s carry no speaker tag. So §4.1e's late names need thumbnails regenerated and feeds refreshed, not a cut; recheck once MP3 tagging lands. | The peak has a cause and a corpus count, fixed or accepted; P5 wording is built and tested; the list of name-bearing artefacts and their regeneration route is recorded. | Audit §7 "Thumbnails and partial recordings"; sound treatment stage |
| 6 | **Production census and one small era rehearsal.** Run programme §0.4 step 0 on the server (read-only) and compare identities with the local graph. Rehearse export and quarantined apply of one small era, with media, on a production copy. Check the song catalogue: clips bind local song IDs, and an OpenLP merge re-binds nothing. **Similarity measured 11-14** (`storage/scratch/prod-similarity-20261114-wp31/report.txt`; nothing heard): all 85 matched production sermons share the local recording; only 11 of 82 are the same cut within 5 s; production lacks the joined reading in 33 of 61 where local has one, carries extra material in 48 of 82 (30 of 35 pipeline cuts), some end mid-sermon (671, 756), and sits at −23 to −26 LUFS against local −16.4. 718, 720 and 726 align only in part (726's production file is twice the local source's length) and are to be checked before either copy is trusted. Keep-or-replace is the operator's decision; replacing needs an importer binding from an approved run to its production sermon id, unbuilt. The census export command exists (`historic-import:production-census`, `686c7530d`) and awaits the server visit. **Ruled 11-14 (register P7, X10):** matched production sermons are replaced by the local cut, the historic media stays on production, and 718, 720 and 726 are held back. **Built 11-14, not run on real data:** `historic-import:bind-production-sermons` adds an explicit, hash-bound run-to-production-sermon binding to an approved bundle, checked against a complete hashed census; apply updates the bound sermon in quarantine, keeps its id, address and hand-entered details, fills summary and points only where empty, writes new files under a binding prefix so nothing is overwritten, and records the previous row, the old files and every unapplied local value in `sermons.media_replacement_history` (a new nullable column). Corrections are an enumerated allow-list (703's service label). A new sermon whose address is already taken on production (local 899 and 1139 against production 382 and 172) is given the next free one at binding time. Owed: the fresh census and dump from the server visit, the enumerated mapping, the rehearsal of apply on a production copy. The deploy's own backup now takes a consistent non-locking dump and stops the deploy if it fails (`deploy.yml`; proved only by simulation). Deploy readiness and the server-visit steps are in `storage/scratch/deploy-readiness-20261114-wp35/`; the push waits on a queue check on the server, because a deploy restarts Horizon working. | Create/enrich/leave-alone dispositions exist for every production row in the historic range; membership changes are fed into row 1's recount; the rehearsal applied media end to end; catalogue differences are listed with their relink route. | Programme §0.4, IC5, §7 |
| 7 | **Talk-type detection for the weekly pipeline.** See "Talk-type detection" below. Type does not change a cut, so the work must be shaped so that it needs no round: a step of its own over finished sections, not a change to the structure prompt. Speaker identification is §4.1e's and is not repeated here. **Implementation plan written 11-14** (`storage/scratch/talk-type-plan-20261114-wp34/plan.md`, five build packages and an evaluation; not started): the step runs over existing sections with no re-detection, round or cut, and needs no new column. The study's held-out half was seen during rule refinement, so an independent measure needs fresh services. 190427 is settled by register X8. | **Design accepted 11-11 with one amendment (register T8).** **Ground-truth page published 11-11** (334 pending talks; `storage/scratch/talk-type-truth-20261111/`; answers in the page's `rulings` collection, keyed by section id; no answers yet). Still to do: the type step is confirmed to run on existing sections without re-detection. Measurement and any ruling on automatic confirmation can follow the round. | Register T1, T2, G10; RA6 |
| 8 | **Repair route after the round.** **Decided 11-11 (register C7): the route is kept.** Masters on the Sonnics archive, a database dump at closeout and the promotion tooling outlive IC8. | One named run is taken through each single-run route as a test before the freeze. **Done 11-14, authorised by the operator** (`storage/scratch/row8-repair-test-20261114/`, before-images of rows and files per run). `sections:recut` on 1306 re-cut two promoted songs and then **failed at promotion**: a clips-only recut carried no authority to replace a quarantine file (the only authority was the run-wide one a sermon re-extraction issues). Fixed in `246feb49c`: republishing a song over its own file records the published bytes' size and hash, promotion replaces the quarantine copy only for those bytes, once. 1306 was finished through `sermons:re-extract` (songs and sermon video replaced, run completed). `sections:recut` then passed on 970 on the new authority (only §931 replaced). `sermons:re-extract --held-section=1233` passed on 1003 (run completed, section still held, sermon re-cut 1.54–1324.37). No new failed jobs in any. Local sermon summaries and points were rewritten by the re-run analysis on 1306 and 1003. | §4.6; programme IC8 |
| 9 | **The weekly backend (added 11-16; register R13).** Weekly runs on production and transcribes with the OpenAI Whisper API. The round runs on whisper.cpp `large-v3-turbo`, a second aligned whisper server, and host classifier and ffmpeg services; `docker-compose.prod.yml` defines none of them. Read from code 11-16: production's full-service and edge transcripts come from `whisper-1`; `OpenAiServiceTranscriptionService::transcribeEdgeWindow` throws a non-retryable refusal for an aligned window; `PrepareOutputEdgeWordTimings` asks for an aligned decode on every window that carries `word_timing` (the song-end windows). The classifier and stem separation reach production by the image build (music plan §10, `Dockerfile`); that is unverified on the server. **Work:** (a) list every rule that reads evidence only a local backend produces (aligned word ends, two-decode agreement, the classifier timeline, separated stems) and establish, with a reproducing test where a chain fails, what a production run does at each: fail, hold, or fall back; (b) choose per rule between giving production the evidence and a path that works without it, in shared code, never a historic-only or local-only branch (G2); (c) measure the chosen behaviour on a declared sample by preparing edges and planning cuts with the OpenAI backend and comparing with the local cuts and their rulings. (c) makes paid calls and needs the operator's go-ahead and a cost estimate first. A change to shared cut code owes row 1's evidence top-up and replay. | Each such rule has its production behaviour recorded and measured; every difference is fixed before the freeze or named as residue with its hold; a production run cannot fail or cut differently for want of a local service without that being recorded. | §4.2; register R13, G2 |
| 10 | **Trial on fresh services (added 11-16; register R14; moved after the round 11-17, R16, W17).** Run a declared sample of the services recorded from 2026-08-30 onward through the ordinary upload route, on the backend row 9 settles where that is possible, with nothing published. Declare the sample, seed and size before the draw. First confirm that the originals from 2026-08-30 are preserved. These recordings were never used to tune a rule, so the same sample serves row 2's source-first check and the talk-type measure that row 7 says needs fresh services. Not resumption (G5, R8). | The sample has run end to end through the upload entry point; each finding is fixed and measured, held, or named; questions and review minutes per service are reported (D24/Q15). | Audit §0; §4.2; register R14 |
| 11 | **Freeze on a revision CI has validated (added 11-16).** CI has not run on the commits above `origin/master` (`3498602e7`; 272 on 11-16). Push from the operator's terminal and get CI green on the candidate revision before the freeze. A fix CI forces in `app`, `config`, `database`, `resources` or `routes` after the freeze changes the code revision that dispatch and evidence checks compare (R2). | The frozen revision is one CI passed, or each CI failure is recorded as unrelated to processing. | Runbook §6; `deploy-readiness-20261116-wp58/` |
| 12 | **Windows derived twice (added 11-16).** The 11-13 replay repair reported three places where evidence preparation and cut planning derive their windows separately: duration-normalised section ends, dependent-song review before edge overrides, and exposed-edge follow-up from raw section bounds (§4.1a step 2, "Reported, not fixed"; no local case found). A weekly run has one draw and no replay, so a mismatch there is missing evidence on a live service. This joins row 3's list. | Each of the three has one derivation with a test, or is named residue with what a mismatch would do. | §4.1a step 2 |
| 13 | **Songs missing from the catalogue (added 11-16).** The catalogue cannot be edited or synced during a round (runbook §2.4), and only a new song is safe to add before one (S4; merges still wait for the relink). The 11-14 inventory has 31 unmatched and 46 inferred song sections. Recount which of them are songs absent from OpenLP, add those, and sync before the freeze ("Rejoice" for 1363 §4534 is the known case). No merge and no identity change. | The missing songs are listed, added and synced, or listed as left out; the list is recorded in the song curation plan. | Song curation plan; RA4; runbook §2.4 |
| 14 | **What only the round can measure (added 11-16).** Before the freeze, confirm that the round records: the redraw change rate and the consequential flips on the recomposed runs; time, CPU and cost per stage per service; questions and review minutes per service. Check on the canary that each is written before expansion. | Each measure has a named source in the round's records, seen on the canary. | §4.2; §4.1c (D24/Q15); runbook §3 |
| 15 | **Pending production actions (added 11-16).** [PROD-ACTIONS-PENDING](PROD-ACTIONS-PENDING.md) has seven items, was last reconciled 10-16 and says it is not a complete audit. Reconcile it in the server visit. Items 3 and 4 (the 53 "Visiting Speaker" sermons and three probable mislabels) change hand-entered details that the production binding keeps, so they are settled before the binding map is enumerated. | Each item is applied, withdrawn or carried with a reason; the binding map is built after items 3 and 4. | Programme §0.4 step 1; row 6 |

**Row 3: the open cut-changing items (state on 11-10).**

- Song hold judges the published cut (R1, §4.1d RA3): measured, not built. The 5 s
  `CANDIDATE_END_TOLERANCE_SECONDS` is still in `SongPublicationBoundaryEvidenceService`. With the
  silence fix in (`741918dbd`), R1 holds 107 and still releases §94692 with speech in its tail,
  so it waits on class B or an explicit guard.
  **Built 11-16 (`02ede61fa`, evidence VERSION 13).** The trailing hold is judged on the recorded
  cut only when today's planner, run from banked evidence, makes the same spans, fade and voice
  removal (the tolerances extraction reuse uses, now shared in `PublicationCandidate::sameMediaPlan`)
  and the same final end reason; a stale, refused or unavailable plan keeps the stored-bounds
  judgement, and `published_cut.status` records which. The named class B guard stays. The
  freshness test was added because a recorded cut carries no planner version and the round does
  not re-record every cut (702 reused, 462 recut, 10 unrecorded, 2 blocked — §1572, §2718 — on
  11-16), and `RecordDeferredCorpusRerunMedia` judges before it cuts. Read-only census of 1,176
  historic songs: 123 → 116 trailing risks, 11 released, 4 newly held (2072, 3163, 3222, 3561);
  707 cuts used, 463 stale, 6 signature mismatch; §94692 and §1265 stay held. §1730 releases on a
  7.2 s tail and has not been listened to. No hold was changed: nothing reassesses without a
  preparation job or the backfill's `--execute`, and removing a reason does not by itself clear
  `needs_manual_review` or `pending_approval`. The true release count shows only after the round
  recuts the 463. Evidence: `storage/scratch/sol-20261116/wp66`, `wp68`, `wp69`.
  **Ruled 11-16 (register R15, G14):** §3163 and §3222 are held by backfill and demotion once the
  round has recorded its cuts; §1730's release stands unheard; §1572 and §2718 keep their recorded
  cuts as named residue. A released section already in pending approval stays there today (the
  auto-publish job refuses pending to published; 10 of the 11 releases, and 69 of the 463 stale-cut
  sections are pending with no reason). G14 removes that step for sections with no reason, flag or
  hold; C1's release batch is unchanged.
  **G14 built 11-17 (WP73 comparison, WP74 build):** `AutoPublishServiceSection` asks one fresh
  judgement (`AutomaticPublicationJudgement`: retirement, holds, blocking flags, eligibility, fresh
  `requiresApproval`, extraction block, candidate staleness, media present) for a new candidate and
  for one already pending, under its row lock; a clean pending section advances through
  `ApproveSectionForPublication` with `source=automatic`. No new transition, no sweep. The batch
  approve action and its workbench button are removed; its tests are converted, none deleted (three
  cover retired batch-only behaviour and await a deletion ruling). The comparison found one
  difference among the 164 clean-labelled songs: the approval action looked for the clip outside
  the run's recorded staging context and refused six existing clips;
  `ExtractedSectionMediaChecker` now reads inside that context for every caller. Read-only forecast
  over the 329 pending historic songs: 170 advance (160 of the 164, plus the 10 releases above),
  159 held (154 fresh review reasons, 3 stale candidates §3771/§3773/§3775, 2 manual review);
  §2072 held by today's trailing reason. All 170 are reached by the round's ordinary preparation
  (102 reuse, 68 recut). Nothing was advanced. Not listened to: eight songs with few transcribed
  words (1843, 1845, 2531, 3438, 3010, 3462, 3922, 4208) all carry music and pass. Evidence:
  `storage/scratch/sol-20261116/wp73`, `wp74`.
- **Row 12 built 11-16 (`c0e81c4d6`, WP62):** clamped section ends
  (`SermonExtractionPlanResolver::endWithinRecording`), dependent-opening windows read from the
  plan's own audit (`DependentSongOpening::plannedWindows`), exposed edges from `plannedParts`
  (clamp and introduction), each with a red-to-green test. Residue: silent-gap joining is not
  applied to exposed edges (extra asks only, never missing evidence). Row 1's evidence top-up is
  owed for runs where a selected sermon section ends within a second past the recording end or a
  song start's dependent window differs from the plan-final start; not yet counted.
- **Row 9, first part built 11-16 (`c6f90e508`, WP64):** a song-end window the transcriber cannot
  align (`TranscriptionCapabilityUnavailable`) is recorded as unavailable and the edge step carries
  on; every other failure still stops it. With no aligned window the song-end speech rule returns
  nothing and the planner keeps its own cut, so production does not yet reproduce the 11-08
  aligned-timing endings. Giving production aligned word ends, and the paid measurement (c), are
  still open. Deployed with CI green on `c628d066b`.
- Lyric-ended tail exemption with its speech guard: measured 11-09, not built.
- Class B, speech inside a fade end (94692, 2303, 3666 bad; 3628 soft): no design. Stems cover
  132 of 1,175 ends, so its size is unknown until row 1 has run. Design it after row 1, or record
  the class as named residue with its hold kept.
- Still listed open under RA3: the planner missing speech inside the section (the onset rule is
  built, `5d8db2cf8`; the surviving mixed-music cases need the replay), music under a prayer (E29
  sets the default; whether cuts find the prayer onset needs the replay) and the lyric protection
  check (no check over rendered outputs exists). Under-speech endings are disposed of by E30: the
  cut stands, the audible residue stays named, and it reopens only on new separating evidence.
- Done, with application left to the round: K21's first banked-vote inventory and the local 1140
  repair (`52906772a`), the 956 reading-join guard (`82e980be4`), 954's approved join with its
  dropout recorded (§4.1b), and K20's run 1301 omission (`15abead41`; R10's recompose still applies).
  Open: K21's recount after edge evidence, E27 overlap on rendered transitions (needs listening),
  1233's start (needs a wider decode) and the other four no-passage stretches under §4.1b
  (1044, 1258, 960, 1163).
- RA4 (173 records on 11-07) and RA5 (331, 49 of them unassessable): no build; both wait for the
  inventory after the replay. RA6's answer preservation (the 1148/1197 renumbering cases) matters
  most here: a recompose that re-asks settled questions is manual work the round would create.
  **RA6 answer preservation built 11-11, uncommitted:** composition approval hashed numeric
  section ids, so equivalent sections with new ids re-asked. A review now records a content
  identity for each selected section (type, span, references, continuation, talk type and
  access; not title or model notes), and an existing approval gains it the next time a
  persisting `compose()` finds it still valid exactly (`upgraded_from: exact_legacy_match`).
  All 18 local reviewed runs hold the old form, so they are upgraded by the edge step's
  `compose()` before any recompose. A changed span, reference, membership or access still
  re-asks. Full suite 11,191 tests with no failure, PHPStan and Pint clean. Audit 11-12 (pure
  identity calls, no `compose()` on real runs): 17 of the 18 validate under both the old and the
  new gate; 1250's approval is already stale and re-asks either way. Section sync and section
  removal now bank a still-valid approval before they replace any row (built 11-12), so the 17
  are preserved with no prior manual step. Banking writes the review record only; if it fails
  for any reason but a database error it is reported and the sync carries on. The 1148 case was not harmless renumbering: its old sections became
  short dropout fragments and sermon material moved into new rows, so re-asking it was right.
  1197 kept its ids and was invalidated by rewritten wider dependencies.
- **Added 11-11, read from code and not reproduced:** a song end the operator sets by ear keeps
  the planner's fade and voice removal (`CueSafeExtractionPlan::withOperatorEdges()`). An end set
  later than the separated-audio window (the cut + 16 s) would leave the clip's tail silent. Local
  count 11-11: two songs have an operator-set end; both have a fade recorded, neither a voice
  removal, though their cuts may predate E29. Architecture AM15.0 step 3 writes the test and AM-D6
  holds the options. **Ruled 11-11 (register E31):** the fade and voice removal are kept and an end outside
  the window is refused. **Built 11-12, uncommitted:** the planner refuses such an end through the
  refused-edge route, reading the window stored beside the instrument track (no fixed duration);
  a fade alone needs no separated track and is never refused for this. Reproduced first: an end
  at 4507.36 s was accepted with coverage ending at 4507.11 s. Extraction also rejects voice
  removal that outruns its track, allowing 1 ms because the windows are recorded to the
  millisecond. Measured 11-12: no stored cut carries voice removal yet; the 43 planner captures
  of 11-09 clear their tracks by 8.4–16.6 s; 137 banked tracks are sample-exact FLAC and one
  window differs from its file by 2 µs. 3803 and 3922 are unchanged.
- Built but unapplied work is not on this list. The round applies it: K18/K19/K20 starts, split-song
  snap, the ten stale generations, the 33 Scripture refreshes, the song-end rules through `741918dbd`.

**Talk-type detection (row 7): state on 11-10 and planned work. No ruling is changed here.**
The operator's direction (11-10): the weekly pipeline needs more work before it detects talk type
automatically. Speaker identification has its own plan (§4.1e) and is not duplicated here.

What exists. The structure model proposes `talk_type` for each short talk as one field of its
structure answer (`OpenAiServiceStructureService`), with no confidence and no reasons. Only a type
the operator confirms is published (T2), and every short talk also needs approval
(`TalkPublicationHandler::requiresApproval()` returns `true`). Local count on 11-10, 355 short-talk
sections:

| Proposed type | Sections |
|---|---:|
| `childrens_talk` | 134 |
| `partner_update` | 44 |
| `testimony` | 18 |
| none | 159 |

- **No type has ever been confirmed locally**, so the proposals have never been measured.
- **45% have no proposal.** The prompt allows a children's talk only on structural cues and says
  "null when none of these is clear". The unproposed titles are recurring kinds: catechism talks,
  heroes of faith, Bible-character series, "Family Talk". 156 of the 159 are bound to an
  order-of-service item, so there is evidence the proposal does not use.
- **Ruled 11-10 (T7): catechism, hero-of-faith and Bible-character talks are children's talks.**
  Those names identify the series the talk belongs to, and the series is to be recorded. T1's
  four types stand. The `sermons` row already has a `series` field; the section proposal does not
  carry one yet.
- **A wrong non-sermon type is not harmless.** Standalone testimonies are withheld by default
  (G10), so a testimony typed as a children's talk would be released to members.

Planned work, in order:

1. **Ground truth.** One published review page (ruled 11-11: an artefact, not an admin screen) on
   which the operator confirms the type of the pending talks (type
   only; transcript opening, the bound item's title, the proposal). "None of the four" is an
   allowed answer. These are the first confirmed types and the only measure available.
   **Built 11-11:** <https://claude.ai/artifact/VympHgFStUNCyG59j8NTBr>. 334 talks, not the 355
   counted on 11-10: 20 belong to superseded runs and one to an excluded run. Proposals among the
   334: 116 children's talk, 43 partner update, 18 testimony, 157 none. The page shows the proposal
   beside each talk, as planned here, so the answers may lean towards it.
   **Changed by the operator 11-11, after seeing the page:** confirming every talk by hand is not
   sensible ("I'm not really doing anything you can't do"); the proposals seen so far looked right.
   The talks are read by agents, blind to the proposal, rules are derived from the readings and
   applied automatically, and the operator sees only the talks where rule, reading and proposal
   disagree. The rules must handle two cases the operator named: speech that is not a talk in its
   own right (a comment on a reading or song, an extended introduction, a link), and family
   services, where a children's talk and a sermon are told apart by whether the same service has
   a full-length sermon. Study in `storage/scratch/talk-type-rules-20261111/` (started 11-11).
   Automatic confirmation still needs step 5's ruling on the numbers.
   **Study run 11-11/12** (evidence and rules by Sol, blind reading by Luna, tables by Claude):
   nine ordered rules, frozen before the held-out half was run, decide 93 of 167 held-out talks
   with a reading agreeing on 88, and 99 of 167 derivation talks with 98 agreeing. "Full-length
   sermon" measures at about 16 minutes: the longest sermon per service has a gap between 825 s
   and 1,100 s. All 334 now carry a type: children's talk 228, partner update 41, not a talk 33,
   testimony 14, sermon 7, could not tell 11. The operator's seven answers on the first page all
   match. Luna agreed with Sol on 121 of the 166 talks both read and over-called sermons (10).
   Sol's assessment after seeing the held-out half: keep the T7 item rule, the declared-series
   rule, the testimony frame, the family main-address rule and direct address to children;
   leave partner updates, links and the three memorised recurring series to the model step.
   **Open for the operator (page republished with these 15):** an address to adults in a service
   that also has a full sermon (11), a member's report on a conference or event (3), a
   remembrance of church members (1). 4775 is typed not a talk: its video was not captured (66
   words in 3 minutes). Files: `final-labels.json`, `results.json`, `rule-changes.md`,
   `residue-final.json` in the study folder.
   **The operator answered all 15 on 11-12 (register T9;** `operator-answers-20261112.json`**).**
   Ten are family talks: nine of the eleven addresses to adults in a morning service that has a
   full sermon, and the remembrance. Four are none of the four: the three event reports and
   "Making Bible reading profitable", with the note that a type for general short talks is
   wanted. One is open: 190427 (evening, 12 May 2024, run 944) was answered none of the four with
   a question. Its recording is 56 minutes with no songs: a reading of Psalm 77, this 13-minute
   talk on Psalm 77, then a 39-minute sermon on another text. That fits the operator's guess
   that two recordings are joined, in which case this is a sermon.
   **Ruled 11-12 (T10):** the new type is the church update, members only. **Built 11-12
   (`a7d54421c`, corrected by `41556695f`):** a fifth type, absent from public pages, listings,
   search, feed, sitemap, API and structured data, with a test for each; "none of these types"
   stays a separate review answer; the children's talk type is shown as "Family Talk"
   everywhere. Full suite 11,250 tests with no failure, Dusk 64, PHPStan and Pint clean.
   The migration that widens `sermons.content_type` is applied locally and in the schema dump
   (`46fa18690`, confirmed 11-14); on production it runs at deploy. The old wording remains as data in
   3 sermon titles, 3 slugs, 6 service-item titles and 1 section title, untouched. A
   members-only talk's media link is a storage URL that works for anyone who has it, as for
   other members-only talks.
   **Built 11-15/16, before run 944's re-import and the last round (operator, 11-15: make the code
   changes first, so that later code-bound records are made once on final code):** steps 2 and 3
   and both rules owed from T9, as packages B1–B5 of
   `storage/scratch/talk-type-plan-20261114-wp34/plan.md` (`02bb450ee`, `69c5c3c68`, `ee8662968`,
   `53f07e033`, `95825c7ca`; evidence in `storage/scratch/talk-type-build-20261115-b1` … `-b5`).
   Ordered rules run first and name the rule that decided; the model (`media-processing.talk_type`,
   the structure step's model, unmeasured) is asked only when they give no decision. A family-talk
   answer for an evening or unknown service is recorded unresolved. `ProposeSectionTalkTypes` runs
   in every chain after structure is settled and cannot fail a run; `service:propose-talk-types`
   previews or applies over existing sections and **has not been run**. A series accepted in review
   reaches the talk's `series` field; a differing series already on the sermon is kept and recorded
   on the section. Nothing confirms a type or approves a talk (T2, G10 unchanged). Full suite
   11,661 tests, no failure. **Not built:** the review-form field that accepts a series and shows a
   series conflict; a mock classifier (without an API key each proposal fails and is logged).
   **Consequences:** the main-address rule needs teaching and application in the text, so some
   sermons in family services go to the model; the round will make paid talk-type calls for the
   talks the rules leave undecided. Steps 4 and 5 (measurement, automatic confirmation) are open.
2. **Apply T7 and record the series.** A talk in a catechism, hero-of-faith or Bible-character
   series is proposed as a children's talk, and the series is proposed beside the type and
   published in the talk's `series` field. Any other kind that step 1 answers "none of the four"
   is grouped and put to the operator; nothing further is assumed.
3. **Make type detection its own step.** A classifier over a finished short-talk section: its
   transcript, its bound order-of-service item, its recurring title or series and its place in the
   service. It records the proposed type, the proposed series, a confidence and the reasons. T7's
   series rule is applied from the bound item's title before the model is asked, and which of the
   two decided is recorded (amendment accepted 11-11, T8). It does not touch the structure
   prompt, so it moves no section and can be rerun on existing sections at any time. The same step
   runs for weekly uploads; nothing is historic-only.
4. **Measure by type against step 1.** A confusion table, with testimony errors and "typed when
   it should be none" counted separately. Hold out part of step 1's answers from any tuning.
5. **Decide automatic confirmation.** The operator sees step 4's numbers and rules which types,
   if any, are confirmed without review, amending T2. Testimony stays manual unless ruled
   otherwise (G10). Whether approval then follows without a separate click is a further ruling.

Steps 1 and 3's design come before the freeze; the rest can follow the round, because a
type changes access and labelling, not a cut.

**Order (superseded 11-17 by work packages W1–W17 at the top of this section).** Row 3 first (it changes cuts), with row 7's design alongside; then row 1 and the replay; rows 2, 4, 5, 6 and 8
can run alongside. **Order from 11-16:** row 9's reading of the code first, because its answer can
change shared cut code; then row 3 with row 12 (RA3's hold check, then RA4 and RA5 by class) and
row 13; row 11's push as soon as the tree is clean, so that CI and the server visit (rows 6, 15)
stop waiting; rows 2 and 10 together on one declared sample; then row 1's top-up, replay and
inventory on the candidate, and row 14 on the canary. Then §4.1a steps 5–6 and the runbook. If a row cannot be finished, record what
is left out and why: an explicit hold or named residue is a disposition, an unlisted gap is the
next round.

### 4.2 Regular uploads are the lasting outcome

Weekly processing resumes after the historic import is done (G5/R8, explicitly reaffirmed 11-06);
preparation can proceed now. Early weekly resumption was considered and rejected.
Historic livestream and weekly livestream share processing, but historic evidence does not certify
production hardware/backends or direct-upload modes. The old mode-by-mode inventory is dated evidence
in the [record](../archived-plans/HISTORIC-VIDEO-EXECUTION-RECORD-THROUGH-2026-10-29.md#42-regular-uploads-are-the-lasting-outcome), not current runtime proof.

- [ ] **Where weekly runs is ruled (11-16, register R13): production, transcribing with the OpenAI
  Whisper API.** Follow R21 for the post-round comparison and R16 for the fresh trial
  (§4.1f rows 9 and 10). Still owed here, on the server at take-over: the actual classifier
  capacity, models, encoder, worker settings and speaker-off state.
- [ ] Make consequential review journeys usable in admin: edge questions, content-hold release,
  held-sermon recuts and talk–reading answers. Carry Q1's shared review-question/consequence pattern,
  durable answers and common publication predicate; talks stay ask-only. Verify implementation before
  assuming the old “not built” status still holds.
- [x] Give weekly runs the protections that only historic runs had ([#1504](https://github.com/GarethClarridge/crockenhill/issues/1504)): wait for the sermon video to be stored, keep
  a failed run's recording, and report a silent one. Done 12-25; not yet seen on a real weekly run. Register G30.
- [x] Make clips for a service that has no sermon ([#1505](https://github.com/GarethClarridge/crockenhill/issues/1505)). Merged 12-25. Weekly takes the same path, so a carol service would have lost them.
- [x] **Merged 12-25.** Land architecture AM15 (cut planner, [#1471](https://github.com/GarethClarridge/crockenhill/issues/1471)) before the re-cut batch (G31), so that the batch tests it and the take-over check
  below runs on the planner weekly will use. AM15
  changes no cut; its acceptance is the round's recorded cuts replayed unchanged.
- [ ] Run the services recorded from 2026-08-30 through the production weekly path at take-over (R16, §4.1f W17; a few run earlier under R24), measuring time,
  CPU and cost, with all questions answerable and outputs accepted under the audit procedure.
- [ ] Preserve originals for the backlog from 2026-08-30 onward and process oldest first after take-over. **12-24:** those found are
  on Sonnics in `ChurchPC-Dec2026/`; five mornings, one evening and everything after 29 November are not (§4.9 part 6, [#1468](https://github.com/GarethClarridge/crockenhill/issues/1468)).
- [x] Accept a service recorded in more than one part ([#1473](https://github.com/GarethClarridge/crockenhill/issues/1473)). The upload page takes the parts together and joins them, sharing the
  historic import's re-encoding and audio joins. 43 archive mornings were split like this. Not yet seen on a real split service.
- [ ] Extend the source-reviewed evaluation set beyond deterministic cut fixtures to structure and
  song identity; score before and after take-over. Keep mock-response tests distinct from model evidence.
- [ ] Measure model redraw stability when a pipeline attempt legitimately needs new answers under
  G8. Compare its decided outcomes with the prior measurement and report consequential flips;
  do not selectively reuse answers to conceal instability. Reuse valid evidence where permitted.
  The November K16 redraw measurements are archived evidence, not an unperformed reword trial.
- [ ] Audit already-published weekly clips read-only for the redesigned edge/sync classes; any
  production recuts require their own operational authority.

**Direct-upload scope:** the 09-22 local whole-sermon reproduction found no pathological loops in
five cases; it did not establish a rate or provider equivalence. No speculative safeguard is owed
for that unreproduced case. Direct-mode timed transcription/repetition work is the decided legacy
transcript follow-up in programme §6 (after historic completion and weekly take-over), not a blocker
for this livestream round. Another backend needs its own verification before use.

#### Production transcription migration (planned 2026-11-19)

**Starts after the historic import (operator, 12-23, register R23); tracked as [#1472](https://github.com/GarethClarridge/crockenhill/issues/1472).** The import transcribes
locally and is not affected. If it is still open on 2027-02-26, standalone sermon uploads to production will fail to
transcribe from that day and weekly cannot restart on `whisper-1`, so raise this again in good time.

Replace `whisper-1` for weekly services and `gpt-4o-transcribe` for standalone sermon uploads
**before 2027-02-26**, when OpenAI shuts down both models. The standalone model is a constant in
`AudioTranscriptionService::Model`, so changing it needs a release; the weekly one is `SERVICE_TRANSCRIPTION_MODEL`. The weekly backend in R13/R20 is the
baseline for the existing take-over work. If take-over lands after the shutdown, verify the chosen
replacement on production for W17. This assessment uses the recorded weekly setup and checked-in
code. Confirm the live model settings and deployed revision at the server visit.
[OpenAI deprecation schedule](https://developers.openai.com/api/docs/deprecations)

| Path | Current model | Proposed next step |
|---|---|---|
| Weekly full-service transcription and output edges | `whisper-1`, $0.36/audio hour. The full-service pass supplies timed cues for structure, song matching and sermon slicing. Edge decodes supply word ends for cuts. | Trial **ElevenLabs Scribe v3** first ($0.20/audio hour on self-serve batch plans, released 11-09) and **Microsoft MAI-Transcribe-2** as the price challenger ($0.10/audio hour through the end of 2026, Azure preview). Both return word timings. Recheck Microsoft’s ongoing rate and availability before choosing. A 90-minute service costs $0.54 today, about $0.30 with Scribe or $0.15 at Microsoft’s introductory rate, before edge calls and plan fees. [Scribe models](https://elevenlabs.io/docs/overview/models) · [ElevenLabs pricing](https://elevenlabs.io/docs/changelog/2026/11/17) · [Microsoft launch pricing](https://microsoft.ai/news/mai-transcribe-2-is-the-fastest-most-accurate-and-cheapest-speech-recognition-model-in-the-world/) · [Azure word timings](https://learn.microsoft.com/en-us/azure/ai-services/speech-service/mai-transcribe) |
| Standalone sermon uploads | `gpt-4o-transcribe`, about $0.36/audio hour. The caller consumes transcript text. | Migrate to **`gpt-transcribe`**, released in July 2026, at $0.27/audio hour. Use the existing file endpoint and read `text` from the JSON response. Verify a standalone upload through transcript storage and analysis. OpenAI documents word and segment timestamps only for `whisper-1`, so the weekly path needs a provider that supplies them. [OpenAI pricing](https://developers.openai.com/api/docs/pricing) · [File migration](https://developers.openai.com/cookbook/examples/migrating_from_whisper_to_gpt_transcribe) · [Timestamp support](https://developers.openai.com/api/docs/guides/speech-to-text) |
| Local Mac and historic processing | whisper.cpp `large-v3-turbo`, plus the second server running the same model with DTW for aligned edges. No per-minute API charge. | Keep both local servers as the baseline. Trial **Parakeet TDT 0.6B v2 via Core ML** if transcription throughput becomes a bottleneck. Measure wall-clock time and replay the cut checks before adopting it. [NVIDIA model card](https://huggingface.co/nvidia/parakeet-tdt-0.6b-v2) · [FluidAudio](https://github.com/FluidInference/FluidAudio) |

**Selection evidence.** The public benchmark gives word error rates of 1.9% for Scribe v3, 2.0% for
MAI-Transcribe-2, 3.3% for `gpt-transcribe` and 4.0% for `gpt-4o-transcribe`. Score Crockenhill's own
audio before selecting the weekly backend. Compare exact Bible references and names, missing speech
over outros, and invented words over music or silence. For cut quality, listen to consequential
changes in the resulting clips. [Artificial Analysis benchmark](https://artificialanalysis.ai/speech-to-text/non-streaming/)

1. **Carries W4 (register R21, 11-20); after the round, before W17.** Run both weekly candidates on
   a declared sample of 10 services with a seed, and on a few complete services with varied audio, and replay the existing
   song-end sample through the same cut rules. Reuse the banked R20 decodes. Against the local DTW
   baseline, `whisper-1` matched 140 of 149 ends and left audible speech in 3 of 149. Record changes
   against the heard rulings as well as the baseline, including speech left in or singing cut early.
   Record latency, billed audio and the cost of edge calls. [Decision register, R20](HISTORIC-IMPORT-DECISIONS-2026-09-03.md)
2. Check the chosen provider's timed cues through service structure and sermon transcript slicing,
   then check its word ends through the song-end agreement rule. Record the provider, model and
   timing method in the stored evidence so replay uses the right baseline.
3. Verify both production upload paths on the deployed revision before the shutdown date. Reuse the
   weekly take-over evidence where it covers that model and revision.

### 4.3 Acceptance evidence still owed

The [audit](HISTORIC-VIDEO-POST-ROUND-AUDIT-2026-10-22.md) owns the complete checklist, agent-first procedure, sampling and stopping rule;
its §7 reconciles the former September checkbox backlog. Do not recreate those boxes here.
Outstanding lanes are source-first completeness and independent clean-case checks, full media and
join verification, detector evaluation, song acceptance, final editorial QA and real delivery.
Changed artifacts invalidate dependent checks. Older flags and “no issue found” reviews require
current evidence; unknown disposition remains open, not silently passed.

### 4.4 Bind deferred identity disputes

**The three adoption decisions are complete locally, not deferred.** The 10-18 record supersedes
this section's old pending instructions: kept runs 1120, 1034 and 1375 were corrected, re-detected,
re-cut and their seven identity holds released under X4. Poorer runs 930, 1035 and 1374 remain
excluded; retained assets were not deleted. The run-to-service mapping is 1120→617, 1034→1018,
1375→1121. Other quality holds, including 1034's song-boundary holds, are separate.

- [ ] Verify that mapping, exclusions and current assets in the next membership reconciliation and
  production census. Do not repeat adoption or clear unrelated holds. The dated evidence is in the
  [complete record](../archived-plans/HISTORIC-VIDEO-EXECUTION-RECORD-THROUGH-2026-10-29.md), under “Duplicate identity, 1034, 1120, 1375: released under X4”.

### 4.5 Prove acceptance, then converge and release

- [ ] Finish the audit's current-artifact acceptance ledger (§7), including the song protocol,
  editorial QA, reviewed speaker/partial-recording presentation and deferred thumbnail generation.
- [ ] Supply accepted membership and residual dispositions to programme §0.4/IC5 for the fresh
  cross-source census and rehearsal; an unresolved item stays held rather than blocking unrelated
  accepted outputs without cause.
- [ ] Complete programme §§7–8 for production apply, release authorisation and destination observation.
  This file neither grants release nor duplicates those procedures.

### 4.6 Lasting evaluation and long-term custody (added 2026-10-16)

- [ ] Re-score the current ruling ledger on final evidence and maintain the passing CI ratchet.
  The full 10-23 capture supersedes the 883/168-capture backlog; later wider decodes reduced active
  unassessable rulings to six in the 10-27/28 record, but subsequent changes require a fresh count.
  Keep unmet/unassessable cases explicit and preserve original hearing evidence and part identity.
- [ ] Add replay coverage for structure answers, the loop page and song stage 1; the edge ratchet
  alone does not cover them.
- [ ] A second copy of source masters remains **operator-deferred** until a destination is available
  (likely the staging drive after processing). Do not confuse this with C2's deliberate single-copy
  quarantine/staging outputs. Retain C6 until processing/custody permits cleanup to resume.
- [ ] **Before the freeze (moved from "before IC8" on 11-10, §4.1f row 8):** the repair route is
  kept (decided 11-11, register C7); the test of each single-run route on a named run is owed. The
  masters/promotion tooling currently live locally. After the last round, a finding is repaired on
  the named run through the existing single-run routes, not by another corpus-wide dispatch.

### 4.7 Legacy sermon transcripts (decided 2026-10-17; planned, not built)

The decided scope and implementation contract now live once in
[programme §6, legacy transcript follow-up](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md#legacy-transcript-follow-up-decided-2026-10-17).
It includes production-only sermons and starts after historic completion and weekly take-over.

### 4.8 Post-round review through the routine review pages (decided 2026-12-09)

**Decision (operator, 12-09):** the runs still held after the last round are answered through the same
admin review pages weekly processing will use (the review inbox at `/admin/services` and the service
workbench), not through listening pages, scripts or round commands. The point is twofold: clear the holds,
and learn how well the routine pages work before weekly processing restarts. Every problem met on the way is
a finding against the pages, fixed as routine product work (no historic-only behaviour), and logged here.

**What is held (12-09, read-only count; `storage/scratch/review-inventory-20261209/` has the RA1 inventory).**
The inbox's held-run source (`MediaProcessingLog::awaitingManualSermonReview()`) matches 83 runs:
48 from the final round, 32 held by the 12-06/07 pre-round batch and never cut by the final round (its cut
list took only answered runs), and two September leftovers. `*` = the run already has cut media.

| Hold reason | Runs | Answer on the pages today |
|---|---|---|
| `sermon_composition_review` | 47 (33 *) | Workbench section panel, "Sermon section IDs" (typed ids) → Save recomposes. **Run stays held** (finding F3). "No sermon" (`ConfirmNoSermon`) resumes, but only where the run has no sermon section. |
| `service_structure_ensemble_review` | 25 (18 *) | `answerEnsembleQuestion`. Settling it syncs sections only when nothing is cut yet; for the 18 cut runs the answer is stored until "the structure is next re-detected". **Run stays held either way** (F3, F4). |
| `llm_structure_validation_failed` | 4 (1116*, 1244*, 1092, 1155) | No answer on the pages (F5). |
| `sermon_section_content_held` | 3 (1019, 1271*, 1368) | Section review; check whether the run resumes (F5). |
| `unplaced_content_hold` | 1 (951*) | Check (F5). |
| `sermon_recut_much_shorter` | 1 (981*) | Confirming the sermon section resumes the run (`AcceptSermonRecutShortening`). Works. |
| `multiple_qualifying_speech_blocks` | 1 (1143, September; RA1 says it needs an explicit route) | "Pick the correct sermon segment" (`confirmRunSegment`) resumes. Works if its segments survive. |
| `no_qualifying_speech_block` | 1 (1145, **excluded**: "do not revive", §4.1d RA1) | Nothing; it is noise in the inbox (F2). |

Also check when reached: 1382 is bound to church service id 1, which looks wrong for 24 Nov 2024.

**Findings so far (from reading the code; none fixed yet):**

- **F1 — checked, not a defect.** Each inbox source is capped at `ReviewInboxQuery::SOURCE_CAP` (50, newest
  first), but the page takes its total from `AdminAttentionCounts` (same `awaitingManualSermonReview()`
  predicate, uncapped) and says "Showing the newest N of M — resolve items to see older ones". With 83 held,
  the oldest runs appear only as newer ones clear; expect that, it is not a fault.
- **F2 — an excluded run waited for review forever. Fixed 12-09.** 1145 already carries the model's own
  exclusion (`exclusion.reason = no_sermon_in_source`, recorded by the operator 09-19), and an excluded run is
  "terminal and not revisited", but `awaitingManualSermonReview()` and `requiresManualSermonReview()` ignored
  it. Both now skip an excluded run, so the inbox and its count drop to 82. No new "discard" answer was needed:
  the exclusion is the answer.
- **F3 — answering a composition or ensemble hold does not restart the run.** Only `confirmRunSegment`,
  `ConfirmNoSermon` and `AcceptSermonRecutShortening` call `ProcessingRunOrchestrator::resumeAfterManualReview()`;
  saving a composition and answering an ensemble question record the answer and stop. During the rounds,
  `sermons:re-extract` and the round's recompose did the restarting, so the gap never showed. A weekly run held
  for composition would stay held after the operator answered it. Fix: once the answer leaves no open review
  on the run, confirm the manual review and resume it, as `ConfirmNoSermon` does. `resumeAfterManualReview()`
  already enters a historic run's staging context, so the same path serves both.
  **Composition half built 12-09 (uncommitted at writing):** `ResumeAnsweredSermonComposition`, called from
  `ConfirmServiceSection`: confirming the sermon of a run held for `sermon_composition_review` recomposes it (in
  the run's staging context) and, if nothing still needs review, confirms the hold and resumes the run. Tests in
  `tests/Integration/Actions/ResumeAnsweredSermonCompositionTest.php`. **Before answering the 33 composition
  holds that already have cut media, try one named run first:** the post-review chain has resumed historic runs
  before (`ConfirmNoSermon`, canaries 516/518), but not ones whose earlier cut is already promoted to quarantine,
  and §4.1f row 8 found a clips-only recut failing at promotion for lack of authority. **Ensemble half built 12-09:** `ResumeAnsweredEnsembleReview`, called from the page's `answerEnsembleQuestion`:
  when the answer synced the sections of a run held for `service_structure_ensemble_review` that has nothing cut, and
  the gate extraction itself applies (over the plan's spans) finds nothing left to review, the hold is confirmed and
  the run resumes. A run with cut media is never released by the page (F4).
- **F4 — an ensemble answer on an already-cut run is deferred to a re-detection that will not come.** Weekly runs
  are held before cutting, so this is historic-shaped; for the 18 cut runs the page records the answer and leaves the sections alone
  (a sync deletes the unpublished clips of any section whose span changes). **Built 12-09:**
  `sermons:re-extract <id> --apply-answers` replays the stored answers over the banked draws (no model calls),
  previews the answered structure, refuses if a non-sermon section holding cut media would lose it, then writes the
  sections and re-cuts. Run one named run at a time, `--dry-run` first, then `historic-import:verify-output-generations --hash`.
- **F5 — the smaller reasons, read 12-09.**
  - `llm_structure_validation_failed` (1092, 1116, 1155, 1244): the hold offers its speech segments, and the
    page's segment pick resumes the run (the job says so). Answerable today. 1092/1116/1155 failed on coverage
    (8–24% of speech sectioned); 1244 on one OoS item claimed by two sections.
  - `sermon_section_content_held` (1019, 1271, 1368): by design released only by
    `sermons:re-extract … --held-section=<id>` once the span is checked ("the hold stays"). No page answer. This is
    a single-run route (§4.6), so it stays a command; a page answer would be new behaviour, not a fix.
  - `unplaced_content_hold` (951): re-detection refused because a content hold would be left unplaced; no
    segments are offered. No page answer; same single-run route.
  - `multiple_qualifying_speech_blocks` (1143): segment pick, answerable today.
- **F6 — every held run was offered the segment picker, whatever held it. Fixed 12-09.** The workbench card and
  the standalone segment page showed "Pick the correct sermon segment" on all 83, and
  `ConfirmLivestreamSermonSegment` accepted a pick for any hold, resuming the run on the guess a composition,
  ensemble or content hold had refused (the content-hold code says so in as many words). Now
  `MediaProcessingLog::offersSermonSegmentConfirmation()` gates the picker, the pill and the action: a
  sermon-confidence reason, or a hold that recorded the speech segments it offers. On 12-09 data that is
  1092, 1116, 1143, 1155 and 1244; the other 77 no longer show it.
- **F7 — the services hub failed to load: MySQL error 1038 "Out of sort memory". Fixed 12-09.** Found on the
  first visit to `/admin/services` (from a phone over the LAN). Nine local `church_services` rows carry more
  than 256 KB of `import_metadata` (largest 565 KB). MySQL 8.0's default `sort_buffer_size` is 256 KB, and the
  hub selected that column in every sorted query: the "This Sunday" fallback, the paged list, and sorting by
  Source. `ListChurchServices` now sorts and pages without the column, then loads it by primary key for the
  rows shown, which the run matcher still needs for contract C2. The page then failed in the review inbox on
  `media_processing_logs.processing_metadata` (127 local runs over 200 KB, largest 525 KB), which is sorted
  in many queries across the review pages. Rather than patch each, the `mysql` connection now sets
  `sort_buffer_size` to 8 MB per session (`config/database.php`); MySQL 8.0.12+ grows the buffer only as a
  sort needs it. Checked on local data: the inbox, the Source sort, proposals, and every held run's segment
  page and service workbench (167 pages) all render. Production will meet the same rows once the historic
  import lands there.
- **F8 — a run's own second projection staged a proposal against its own items. Fixed 12-09.** The inbox
  showed 1,948 items, not the 82 holds. 455 of them were pending structure proposals, all
  `unnormalized_legacy_items`, 432 raised on 12-06/12-08. The livestream chain projects at least twice (provisional,
  then refining) and again on every re-detection. Each pass writes items directly without
  `source_assertion_hashes`, so the next pass's ingest guard read the run's own items as legacy. `e8fc05a88`
  (08-29) had covered only the first projection. A weekly run would hit this whenever its refining pass changed
  anything. Now `IngestChurchServiceSourceRevision::hasUnexplainedLegacyItems()` exempts livestream items linked
  to the ingesting run's own sections. A planned OpenLP or email item the run merged into still stages: the first
  cut of the rule rewrote such an item as livestream (caught by `test_refining_projection_fills_a_blank_song_link_on_a_planned_item`).
  `service:reconcile-self-projected-proposals` now calls the same rule; its dry run finds 146 of 450 self-inflicted.
  The other 303 stand on unevidenced OpenLP/email/manual items from the May–July legacy imports, and 1 on another
  run's items.
  **G19 must not be applied to those 303 as it stands.** It checks source records, and those items have none, so
  its 12-09 dry run "accepts" 249 of them. Accepting replaces OpenLP's identities with the run's guesses (391:
  "1 Chronicles 17:16-27" → "David's prayer", song numbers dropped). That is contrary to its own "OpenLP source is
  left for review". G19 needs the same item check before it is applied (open).
  Local access from the phone needed `APP_URL=http://Gs-MacBook-Pro.local` in `.env`, because
  `UrlServiceProvider` pins every generated URL to `APP_URL`. That is a local setting, not a finding.

**Order.** F2, F6 and F3's composition half are built. Next: F4 and F3's ensemble half (operator decision on
what an answer on an already-cut run should do). Answering can start meanwhile: one cut composition run as a
trial, then the composition holds, the five segment-pick holds, and the 7 uncut ensemble holds once F3's ensemble
half lands. Log each new page
finding here as F6 onwards, with the run that showed it. After each answer, check the run left the inbox,
and its outputs with `historic-import:verify-output-generations`.

**Dispositions recorded 12-09.**
- **1332 — source defect, earlier cut kept (do not retry). Superseded 12-22: this was not the only recording
  ([§4.9](#49-edge-faults-better-sources-and-the-one-re-cut-batch-2026-12-22)).** The only recording then known of the 14 Mar 2021 service (a
  YouTube-backup webm) has a 4.76 s hole in its audio at 2,993 s from corrupt data in the file. All three attempts
  ended 4.77 s short, so a retry fails the same way, and the timing check was right to refuse (sound would run 5 s
  behind the picture after that point). Sermon 1257's existing cut is sound: video 2,055.47 s, audio 2,055.50 s; an
  earlier encode filled the hole, so picture and sound stay aligned. The Mac encoding server drops a gap like this
  where the earlier encode filled it; one case, so the encoder is unchanged unless it recurs.
- **1305 — blocked on three open ensemble questions, not on promotion.** Quarantine still serves the 18 Oct file;
  the 3 Nov cut sits in staging and matches the run's record byte for byte (SHA-256 6a69b6de…), cut but never
  promoted. `sermons:re-extract --apply-answers` applied its three recorded answers (10-11: song, two readings;
  no cut media lost), but the plan still refuses with `sermon_composition_review`: the song at 1415–1615 s, the
  sermon at 1860–3662 s and the closing prayer at 3683–3780 s are unanswered on the service page (church service
  1056). Answer them there; the sermon question's alternatives end at 3662.0 s or run to 3779.5 s (the prayer's end).
  Then `sermons:re-extract 3e244583-b9ce-46a1-8c57-011c449496f1`, then `verify-output-generations --hash`.
- **Post-round private-storage tar** taken 12-09 to `/Volumes/Staging/_post-final-round-20261209-backup/`
  (`private-app-storage.tar`, 17.7 GB, SHA-256 verified against the source: 116,801 files, no differences; two
  files written by a test run after the tar are the only exceptions). Sonnics space is cleared only on the operator's say-so.

**Done when:** the inbox holds no historic run except recorded dispositions; each finding is fixed or disposed
of; 1332 (retry or accept the short source) and 1305 (single-run re-extract) are settled.

### 4.9 Edge faults, better sources and the one re-cut batch (2026-12-22)

**State, 12-27.** The trial ran locally. The remaining batch is on hold. Part 8 updates the earlier readiness review.
Tracked as [#1467](https://github.com/GarethClarridge/crockenhill/issues/1467). Rulings: register G23–G26, G28, K24, K25, E34, E35, A7.

**1. What the listening audit found.** Every start, end and join of the 648 finished sermons and talks was
listened to by an audio model and flagged ones rechecked against the source. **62 recordings have words lost,
clipped or stray** (53 sermons, 9 talks); 8 more are uncertain. The operator chose which kinds to fix, all fixes
first, then one batch.

**2. What is fixed in code** (commits after `e52ad2ac6`, all on `master`):
- `7a31182b0`: a spoken start waits for the dropped word before it to stop sounding (G23).
- `ad0afc162`: spoken items start and end on their own whole words (G24, E35).
- `b2a45deea`: the service MP3 keeps the recording's own time across holes in the sound (G25).

The ruling check is clean (1,605). The full suite has since passed with all three (13,325 tests, one skipped, at
`895b156f5`), and they went live in the second push of 12-22 (`9b9dc9cba`).

**3. Better source files (G26).** All 448 finished runs were compared with every other copy of the service.

| Group | Services | New source |
|---|---:|---|
| A. First half missing: the run used only the sermon clip | 43 mornings | 40 are camera clips the importer joins itself; 3 (1066, 1372, 1011) are one converted file each |
| B. YouTube's copy skips words inside the sermon | 10 | One mended file each: the camera's recording over the skips, YouTube's for the songs |
| B. 1332, 14 March 2021 | 1 | The local 1080p recording |
| F. Never imported: Carols by Candlelight, 20 December 2020 (G29, added 12-24) | 1 evening | The only copy found, 720p. It has no old run, so there is nothing to retire or carry over |

- **Group B's losses.** 118 skips, 226 s in all, inside finished sermons and talks: 1185 57.7 s, 1203 45.5, 1129 32.4,
  1164 28.4, 1133 24.6, 18430 22.2, 1167 7.2, 1135 5.1, 1118 1.7, 1100 1.4. YouTube closes up a dropped stream, so
  words vanish with no silence to show it.
- **Files.** 161 files, 60.7 GB, at `/Volumes/Staging/HistoricWork/better-sources-20261222/Services/`. That folder may hold
  only listed recordings. The draft manifest is `storage/scratch/better-sources-20261222/manifest-draft.json`, rule
  `better-sources-g26-20261222` (`better-sources-g29-20261224` for group F), 55 services, **not in force**; never edit the frozen manifest in place.
- **Checks passed.** Copies match by SHA-256. All 40 joins keep every packet, with sound in place. The 13 built files
  keep sound in place, picture and sound agree to a frame, and in the ten mended ones the words at the longest skips are back.
  The importer's own dry run has not been done; it needs the operator's go. Group F's copy matches by SHA-256 and decodes to the end
  without errors; the other 54 entries did not change when it was added.
- **Left out.** 1142's 10:05 clip (practice), 1172's 12:11 clip (after the service) and 1372's two greeting videos
  (order unknown). 1055 has a separate ten-minute opening clip; it is outside the 43 and not built.
- **Hand-set times.** The seven on these services carry over (`hand-set-times-carried.json`).

**4. The batch.** Groups A, B and F are new runs. Group C is about 95 runs re-cut from the same source with the fixes,
hand-set times, K24, K25 and noise removal turned off where it silenced words (952, 1229). Separately, 33 recordings
would change content, not only edges. Two of them (1183, 18431) are in group A; compare each of the rest with
its finished file before cutting. Per-run detail is in
`BATCH-PLAN.md`, `batch-notes.md` and `HANDOVER.md` in `storage/scratch/edge-fixes-20261222/`.

- [x] Fix the faults; build and check the sources.
- [x] **Merged 12-25.** Make clips for services with no sermon ([#1505](https://github.com/GarethClarridge/crockenhill/issues/1505)) before the batch, so that none is processed twice. Of the runs on this Mac, 978 and 1144
  have songs or talks and no sermon. Group F is a carol service, so it may be a third.
- [x] Initial local trial ran on 12-27. No further spend or dispatch authorised here.
- [x] **Importer dry run on `manifest-draft.json`, on the operator's go (12-25).** Accepted: 55 entries, no errors, 79.8 GiB needed and 154.7 GiB free.
  Manifest hash `c556dead…`, plan hash `e9141448…` (`storage/scratch/importer-practice-20261225/`). It skips 53 entries whose old runs still stand; only
  2020-12-20 evening and 2021-03-14 morning would go. The joins were not tried, because those two are single files.
- [ ] **Retire the old runs first.** Found by the same check: `historic-import:retire-run` refused all 54, because it wants a note of which run created
  the sermon and runs from before 2 December have none. It now also accepts the order of events (the run cut its sermon, then the row appeared, with no
  earlier run of that service). That proves 49, including 1132, 1187, 1185 and 1332. **Still refused, rightly:** 1380, 1381, 18430 and 18431 took over
  an older sermon row, and 18421 has an earlier run (919). They need a decision before the batch, not before the trial.
- [x] New operation prepared for the trial (part 8). Check its binding again before any further dispatch.
- [ ] Save the old runs' titles, speaker names and review answers, **and build a way to put them back**.
  `historic-import:retire-run` deletes the old sermon record, and nothing carries over by itself. On 12-23 the 54 runs held
  20 structure answers (18 runs), 20 hand-set preachers, 18 sections with content holds and 1 operator edge. Built
  25 December. Only a dry run of restoration was recorded for 1187. Under G33, compare the fresh result first.
- [ ] Group F: check the right to publish it before release. Part of it shows a choir in another building, with subtitles, so it may be
  someone else's film. The email plan for that evening may say.
- [ ] Check free space first. On 12-24: Sonnics 69 GiB (after the new recordings were copied), this Mac 28 GiB, Staging 176 GiB.
- [ ] Operator listening and acceptance of the six after repairs (part 8).
- [ ] Price the whole batch from the trial. Known so far: the five-service trial used about $0.06 in all, or 1.2 cents a service (64 calls, all on flex;
  prices of 12-02), so about $0.08 for the trial of six. The earlier figure here was about $0.10 a service for structure draws. The K16 votes
  (about 90 sermons) and other calls are not priced.
- [ ] Repeat the replay behind group C (two small changes came after it), prepare edge evidence and K16 answers, then
  judge the 17 faults that had no plan or an unknown ending (`line_up.py`).
- [ ] Group D (part 7): ship the music-edge rule, prepare edge evidence again for the batch's runs (it measures held notes and decodes
  the moved ends), then re-cut. No time is set by hand. Ten of the 34 songs also lack word timings, which the same step makes.
- [ ] Group E (part 7): re-cut the songs whose start moves to the music. **Added 12-24; the operator said not now.** 434 songs on 203
  recordings; the other affected songs are on nine group B recordings and get the new start from their new runs. Songs only: the sermon is not re-cut.
  1. Run after the code is final, and with group D, so no song is cut twice. Count the songs again first: 991 of the 1,138 clips were measured.
  2. Prepare edge evidence for each run (`historic-import:prepare-output-edges`). The new rule needs two decodes at each start just after talking;
     without them a song starts on its first clear note, which can be up to a second late.
  3. Check free space and that each source is still there: `sections:recut <processing ids> --dry-run`.
  4. Re-cut a few runs, time them, and compare their starts with the ones heard on 12-24. Then price and run the rest with `sections:recut`.
  5. Compare every new clip with the one it replaces: only the start should have moved, except on group D's songs.
- [ ] The rest of the batch, then compare every output with the finished file it replaces.
- [ ] **Two sermons already on production are in the batch (G28).** Their public audio is byte-identical to the audited files.
  - Run 1157, 16 June 2024, production sermon 767: starts partway through “2 Chronicles”. The operator agreed a start of 2.55 s.
  - Run 1134, 29 September 2024, production sermon 765: opens with its subject missing. The new rules leave it where it is and
    no start is set by hand, so it needs one.
  - Make sure both are in group C, then replace the live files through their own signed release. 765 has public video as well.

**5. Not known.** 177 services use a YouTube copy with no camera file over the sermon, so skips there cannot be checked.
Of the 51 that could be, 11 skip, mostly between November 2023 and April 2025, so that is not a fair sample. Skips
during the songs of the ten mended services cannot be seen either.

**Custody.** Both scratch folders and a bundle of the three local commits are copied to
`/Volumes/Staging/crockenhill-edge-listening-backup-20261222/`. No recording on Sonnics was deleted or changed.

**Three Sonnics folders were renamed (operator; two on 12-22, `_Duplicates` on 12-24), because the old names misdescribed them.** Older
documents use the old names. Every file kept its place inside, size and date, and each folder has a `READ ME FIRST.txt`.

| Old name | New name | Holds |
|---|---|---|
| `_Rejected` | `_OtherServiceRecordings` | 510 files: the other clips of over 100 services, from the 31 July sort |
| `Services Quarantine` | `_OtherServiceRecordings-2026-08-26` | 11 recordings that overlap another of the same service |
| `_Duplicates` | `_LowerQualityCopies-plus-8-others` | 162 files, none byte-identical to one in `Services/`: 154 the same length as a copy there (146 at lower resolution), and 8 that differ, each explained in its note. One was the only copy of a service (group F) |

Do not move clips from them into `Services/`: the importer refuses a root holding unlisted recordings.

**Space cleared on Sonnics, 12-24 (operator approved).** 426 files (88 GiB) were deleted after a full SHA-256 comparison with the copy kept.
The old `HistoricWork/staging` and `HistoricWork/calibration-corpus` files (58 GiB) are now only on Staging; the other 30 GiB are second
copies of recordings still on Sonnics. The log is `storage/scratch/sonnics-space-20261224/deleted.jsonl`. Keep
`HistoricWork/reclaimed-20260826`: it holds the 2003–13 audio, and most of it has only one other local copy that was found.

**6. Readiness review (12-23, before the trial).** Part 8 supersedes the proposed order below. Read-only: plans, code, the local database and the December audit files. No tests, dry run
or listening. **Verdict: close to ready for the trial of six, not for the whole batch.**

| Finding | Evidence | Where it goes |
|---|---|---|
| The rules have no independent test. They were fitted to the faults they fix. | 146 captures rebaselined and 26 answers added from the same audit | [#1468](https://github.com/GarethClarridge/crockenhill/issues/1468) |
| Songs were not in the edge audit, and song stage 2 is unfinished. | The audit's 648 outputs hold no songs. 1,138 song sections on 298 current runs have a cut clip; 1,029 have a `SongVideo` row | [#1470](https://github.com/GarethClarridge/crockenhill/issues/1470) |
| Nothing checks a finished cut. `OutputEdgeCheck` and `SermonCutProbe` only plan. | Only the outside audio model found the 62 faulty recordings | [#1469](https://github.com/GarethClarridge/crockenhill/issues/1469) |
| Some faults are fixed by hand, not by rule, so weekly could repeat them. | `s9` replay of 125 faulty edges on 118 recordings: 79 move, 29 do not, 10 have no plan, 7 have an unknown ending. Moved edges were checked by measuring the sound, not all heard, so a move is not proof of a fix. Unmoved with no hand-set time: 1134's opening, and the uncertain endings of 973, 1382 and 1110 | [#1469](https://github.com/GarethClarridge/crockenhill/issues/1469) |
| Hand decisions on the 54 runs would be lost. | Part 4 | [#1467](https://github.com/GarethClarridge/crockenhill/issues/1467) |
| The cut planner keeps growing, and planning a sermon's cut writes to the database. | 3,779 lines on 11-11, 6,018 now, 159 methods | [#1471](https://github.com/GarethClarridge/crockenhill/issues/1471), architecture AM15 |
| Production has not run today's pipeline on a whole service, or timed one. | Its 18 completed whole services are all older; the last was on 1 March 2026. One CPU and 1,968 MiB; the voice library is empty ([#1456](https://github.com/GarethClarridge/crockenhill/issues/1456)); email is refused ([#1437](https://github.com/GarethClarridge/crockenhill/issues/1437)) | [#1409](https://github.com/GarethClarridge/crockenhill/issues/1409) |
| 223 of the 456 current historic runs are stopped or have a flagged section. | 57 failed. Many flags clear by machine, so this is not a count of questions | §4.8, [#1407](https://github.com/GarethClarridge/crockenhill/issues/1407) |

**Order. G28, G30, G31 (steps 2, 3 and 5), R23 and R24 (step 3) are decided; the rest is proposed:**

1. **Copied and checked 12-24.** The recordings are in `/Volumes/Sonnics/ChurchPC-Dec2026/` ("New recordings", below). Still missing: some
   services the operator is not sure exist. Delete nothing from the laptop or USB drive until someone has looked there.
2. **Merged 25 December.** All of AM15 ([#1471](https://github.com/GarethClarridge/crockenhill/issues/1471)): the replay of every recording before and after gives the same cuts. Any `app/` change gives
   `CodeRevision` a new value and voids evidence bound to the old one, so finish code changes before the batch. The batch
   also needs [#1505](https://github.com/GarethClarridge/crockenhill/issues/1505). [#1504](https://github.com/GarethClarridge/crockenhill/issues/1504) is for weekly services and must land before they restart; [#1506](https://github.com/GarethClarridge/crockenhill/issues/1506) and the rest of [#1507](https://github.com/GarethClarridge/crockenhill/issues/1507) can wait until after
   the batch.
3. **Done 25 December (R24).** Five unseen services were run with nothing published, and every sermon, talk and song was heard. See
   "The five-service trial" below.
4. Listen to a sample of songs, and build the check on finished cuts.
5. Prove the carry-over of hand decisions on 1187 in the trial of six (built 25 December), then the price, then the batch.
6. Time one whole service on production before weekly restarts.

**New recordings (checked 12-24).** 32 GB, one folder a date, with the OpenLP service files. All 24 recordings over 100 MB were read to the
end with no errors. Lengths and sound levels were measured; nobody has listened to them.

| | Services |
|---|---|
| Whole mornings (6) | 27 Sep, 11 Oct, 1 Nov (720p), 8 Nov, 15 Nov, 22 Nov |
| Part mornings (3) | 13 Sep (starts 10:57), 25 Oct (starts 10:49), 29 Nov (two files, four to five minutes missing between them; the first was never closed properly but reads) |
| Evenings with sound (13), 20 to 35 minutes | 23 and 30 Aug, 13 and 27 Sep, 4, 11, 18 and 25 Oct, 1, 8, 15 (two files), 22 and 29 Nov |
| Evening with no sound | 6 Sep: silent throughout |
| Not in the folder | Mornings of 30 Aug, 6 Sep, 20 Sep, 4 Oct and 18 Oct; 20 Sep evening; everything after 29 Nov |

**The five-service trial (25 December).** Runs 32788 to 32792, on this Mac, held privately on `historic_staging`. They made 5 sermons, 4 talks and
13 songs. Of the first 22 answers, 13 were right as they were. The faults, all fixed in the code weekly services share:

| Fault | Fix | Effect on the archive |
|---|---|---|
| A sermon lost its closing prayer: two of three answers named it, but the votes were miscounted ([#1541](https://github.com/GarethClarridge/crockenhill/issues/1541)) | A last line named by two of three answers stands | No other ending moves. One sermon may gain a few seconds: 31 May 2026 (below) |
| A sermon opened on a reading it never mentions | K6 as amended: only readings the sermon refers to are kept | 1002 loses John 14 |
| A sermon and a talk opened in the wrong place, under one stretched word ([#1542](https://github.com/GarethClarridge/crockenhill/issues/1542)) | E37 | Four other starts move: 1234, 1206, 951 and 1319 |
| Three songs lost their last notes ([#1543](https://github.com/GarethClarridge/crockenhill/issues/1543)) | E36 | 168 songs on 114 runs end later, by 1.0 s at the median and 5.9 s at most; none ends sooner and no start moves |
| An answer was refused because a song had been renamed after the question was asked | The check no longer counts the new name | Four older recordings waiting for answers had the same problem |

All 13 songs on the song-ending page were approved, one after talking was taken out, and so were the corrected sermons and talk. The archive
moves above are planned only: **nothing in the archive has been re-cut**, and they belong in the batch (part 4). Still open: a recorded message too quiet to follow
([#1544](https://github.com/GarethClarridge/crockenhill/issues/1544)), orders of service filed under the wrong service ([#1536](https://github.com/GarethClarridge/crockenhill/issues/1536)), and no preacher named for 15 November (voice match 0.80).
The trial tested the cuts, not the weekly publishing step.

**Replayed over the archive (25 December, on `75bc30300`).** All 463 current runs, 2,711 outputs, nothing written. The moves are group G in
`BATCH-PLAN.md`.

- **Closing prayers.** No sermon ending moves. The three sermons first suspected are unaffected: 1 September 2024 already runs to the time set by
  hand, 9 May 2021 is already past its "Amen", and 28 July 2024 does not change. On 31 May 2026 (run 1001) two of three saved answers ended on an
  "Amen" 8 s after the finished file stops. Its question has changed since, so it is asked again in the batch and compared by ear.
- **Run 942 would lose 84 s if it were re-cut today** (its plan ends at 2077, its file at 2161). It stops for composition review, and is one of
  the 33 sermons to compare with their finished files first.
- **Not covered.** 126 songs and 100 sermons cannot be planned until their edge evidence is prepared, so their moves are unknown. 1002's loss of
  John 14 is one of them.

**Carry-over ([#1467](https://github.com/GarethClarridge/crockenhill/issues/1467)), built 25 December.** `historic-import:apply-carried-decisions` puts saved decisions on the run that
replaces an old one. It reports unless given `--apply`, never overwrites a later decision, and refuses anything it cannot match. The file is
`storage/scratch/carry-over-20261225/decisions.json`: 34 of the 54 services, with 20 preachers, 8 edges, one talk speaker and 3 content holds, all timed on the new
recording. The 20 structure answers are only shown for comparison. 1187 was chosen to check a preacher and a sermon start. The trial checked the proposed restoration by dry run only (part 8).

**Check on finished cuts ([#1469](https://github.com/GarethClarridge/crockenhill/issues/1469)): built, tested and taken out again, 25 December.** It held a
finished sermon or talk whose start or end fell inside a sound. On old cuts it looked useful: 60 of 118 known faults found, 18 of 210 good cuts stopped. On cuts
the present rules make it is not. The operator heard 36 starts and ends without knowing which it had picked:

| | Heard | Rejected |
|---|---|---|
| Cuts it would have stopped | 24 | 3 (1306 sermon start, 1308 sermon start, 981 talk end), only the first for a sound at the cut |
| Cuts it would have passed | 12 | 2 (1059 sermon start, 1348 talk end); a third, 1240, is "as good as it can get" |

It would have added about 74 questions across the archive, most of them about good cuts. The code is saved in `storage/scratch/finished-cut-check-20261225/removed-hold/`.
**So nothing checks a finished cut unattended yet, and #1469 stays open.** Not tried, because it costs money: a second audio model listening to each cut, as in the
December audit.

**The five faults that page found:**

- **1306:** opens on the song's end and "Good. Please be seated". Known (E35): set by hand.
- **1308:** leaves out the reading's announcement. Known (K19). The trial used the existing run. See K25 and part 8 for the later decision.
- **1059:** opens inside "Bibles". The recording is silent until that moment, so its first sound is the middle of a word.
- **981 and 1348:** end on a song announcement. Three more endings were accepted with "ideally wouldn't have" the same thing (1038, 1064, 1327), and four that
  announce a song were accepted without comment (1229, 1287, 1300, 18433). Of 278 talks, roughly a third end on one. E34 lets a finished talk do that, but does not say
  where a new cut goes. **Built 25 December (E39):** a talk that ends on a bare "let's sing again" ends at the sentence before it.
  18 talks move, 1348 among them, and the operator heard all 18 right. 981 does not: "we're going to sing about the scriptures" is not bare, so its rejected end needs
  setting by hand. Most of the 18 need the words around the new end decoded first, which the edge step does when the batch prepares a run.

23 August evening has no service record in the local database, so the historic import seems to have missed it.

**Proposed for the trial, chosen unheard:** mornings 11 Oct (ordinary), 8 Nov (Remembrance; silent start and a 30-second silence) and
15 Nov (two slide presentations); evenings 18 Oct (ordinary) and 22 Nov (three-minute silence near the start). That is about 22 items to hear.
The rest stay unheard for the take-over check (R16).

- **What it can show.** If 1 item in 10 were faulty, 22 items have about a 90% chance of including one; at 1 in 30, about even. It finds common faults, not rare ones.
- **Time.** 2 to 3½ hours one after another, from the recorded stage times. An estimated 1½ hours if queued together with two cuts at a time, the most
  this Mac has done reliably (runbook, host ffmpeg row). `HISTORIC_MEDIA_WORKERS_FFMPEG` is 1 now. It can run overnight, with the Mac awake and both drives
  attached. No tests or commits while it runs.
- **Cost.** About $0.10 a service for structure draws; the other calls are not priced.
- **Before starting.** Prove nothing can be published. `SERMON_STORAGE_DISK` is `historic_staging` here, which turns off
  `WeeklyPublicationGate`, so check what state a sermon is created in. The trial therefore tests the cuts, not the weekly publishing step.

**7. Songs and earlier answers (12-23).** An audio model heard 164 song starts and ends, then every finished edge that could be
measured was compared with the operator's saved answers and with the recording. Nothing was cut.

- **Songs against rulings:** 345 songs, 419 edges. Of the 24 more than 1 s inside an approved point, 4 need re-cutting and 163874 is
  already in group A. The other 19 are later rules at work (spoken introduction left out, end before the talking), dead sound, or a
  section since split in two.
- **Song ends:** 994 of 1,005 measured. This found six that no ruling covered, where the music or singing carries on for 5 to 20 s after our cut.
- **Song starts:** 986 of 1,005 measured. Ten start partway through the played introduction, against D6.
- **Sermons and talks against rulings:** 492 edges on 389 recordings. Three are faults the `s9` replay does not mend: 1244, 967 and 968.
- **No mismatch:** 371 talk types and speaker names against the sermon records, 9 separately saved talk types, 3 song names. Of 33 edges
  set by hand, 17 match and 16 could not be measured.
- **Heard by the operator (12-23):** 19 new starts and ends; 16 approved, three re-timed.
- **Songs with no music at the edge:** a sweep of all 1,048 finished songs found seven more edges on six songs: one opens with loud noise, two run
  on into speech (E33) and the rest into room noise. Spoken introductions were left alone (E9). Second round heard (12-23): nine of ten approved, 4794 a second sooner.
- **Fixed by a rule, not by hand (operator, 12-23: rules that apply to future services too).** The old rules waited for a silence a noisy
  room never gives, trusted words the decoder had stretched over an outro, and placed starts by words alone. `SongMusicEdges` now checks
  each cut against the classifier's music windows and, only where the cut clearly misses the music, moves it to the first or last held
  note (`SustainedNotes`, `scripts/measure_sustained_notes.py`, 26 s for a 71-minute service), stopping before any talking over the last notes (E33).
  Weekly services and the re-cut use the same code.
- **How it was tested:** it reaches 25 of the 26 edges set by ear on 12-23: 19 through the real planner, six by testing the rule alone
  because those songs lack word timings. Not used to build it, ten starts the operator had set by ear earlier:
  all ten land within 3 s. Run over all 997 finished songs, 36 other edges
  move, and every one has been heard or falls where an earlier ruling put it (third and fourth rounds, 12-24).
- **Checked again after the operator questioned the unheard moves:** three of them were wrong. The rule now refuses a move unless the sound it adds is
  mostly held notes and the sound it leaves out has almost none. Good and bad moves were far apart (added 52% or more against 16% or less;
  left out 11% or less).
- **Third round heard (12-24): 30 of 31 approved.** The one refused (4315) had taken 9 s of steady mains hum for an introduction: hum holds a note as an organ does.
  Its reading never changes, though, and none of 22,254 five-second stretches of music in the finished songs was that steady, so steady sound no longer
  counts as music. That changed four starts out of 997 songs: 4315 and 3451 stay where they are, and 3922 and 4318, which open on about 17 s of
  hum, now open on their music (both approved in the fourth round, with the ends of 4686 and 4786). 3451 had been counted as ruled when the approved points were 4180 and 4184, not the rule's 4174.8.
- The one approved edge it leaves is 165124, which keeps 5.8 s of quiet after the song.
- **Not covered:** 958, 4652 and 3639 run straight into another song, so music alone cannot say where one ends; the boundary between the songs must be put right.
- **Songs now start at their music (operator, 12-24, replacing E9 for song clips).** No spoken introduction. Talking and music do not overlap at
  a start (operator, on hearing 16; the same in about 600 starts decoded twice), so a clip opens between them. `SongMusicEdges` finds the first
  note after the last window of talking alone, which passes over notes in a speaker's voice and the end of a song just before this one;
  `SongStartGap` then opens up to 1.3 s before that note, but never before the last word has finished, from two decodes there. Preparation banks those
  decodes; without them the start stays on the note.
- **What it changes:** 443 of 991 measured songs start later, by a median of 8 s; 437 of them leave out talking. 14 of these opened on the
  end of the song before. The first count given to the operator was about 360. Older rulings that approved a start with its spoken introduction no
  longer apply to starts. Of the 16 heard, 11 were right, three opened up to a second late and two too early; the rule above corrects those five.
  Nine more starts, those five among them, were all heard as right (12-24). **Nothing has been re-cut yet: that is group E in part 4.**
- **Not proved.** The end test needs loud sound for 2 s after the cut, and the noise sweep looks only for 5 s or more, so smaller faults can slip through.

These are group D in `BATCH-PLAN.md`: 34 songs and 3 other edges, whose times are the rule's test, not settings. Evidence for
[#1470](https://github.com/GarethClarridge/crockenhill/issues/1470) and [#1469](https://github.com/GarethClarridge/crockenhill/issues/1469).

#### 8. Trial of six and decision audit (2026-12-27)

**Batch held.** About 1¾ hours locally. Four of the 55 items were dispatched, leaving 51 pending. Three completed and
one stopped. The other two trial services used existing runs. No operator listening page yet. The one automatic pass
below is a timing comparison. It does not establish acceptance of the finished files. The earlier cost estimate is
still an estimate. [#1467](https://github.com/GarethClarridge/crockenhill/issues/1467) owns listening, pricing and the batch.

| Service | Run | First result and what survives |
|---|---|---|
| 14 Mar 2021 | 1332 → 32826 | End 3329.96 s against 3330.233 s on the new clock. Two played recordings correctly have no song clip. |
| 5 Sep 2021 | 1308 | Automatic start 1516.9 s includes Colossians 4. Re-cut by hand at 1557.7 s for Matthew 5 (K25). Score the original plan. |
| 9 Nov 2025 | 1049 | Dry run moves the sermon after the reading from 2039.2 to 2034.5 s, restoring “Will you please sit down?” Existing sermon kept. Cause unknown. |
| 4 Feb 2024 | 1185 → 32824 | About 14 s of silence at the join. “Your Word” held because singing may continue about 4 s beyond the cut. |
| 28 Jan 2024 | 1187 → 32825 | About 9 s of silence at the join. The model named the same preacher as the old decision. |
| 13 Oct 2024 | 1132 → 32823 | All four drafts agreed on the Zimbabwe update. Validation rejected a talk against a prayer item before cutting. The order lists it twice and the slide filename affected the match. One similar prior case found. |

Local evidence under `storage/scratch/trial-of-six-20261227/` includes `operation.txt`, `dispatch.txt`, `progress.txt`,
`before-recut.ser`, `dry-1049.txt`, `dry-1308.txt` and `recut-1308.txt`. Both `carry-2103.txt` and `carry-2401.txt`
are dry runs. Keep `storage/scratch/carry-over-20261225/decisions.json` for comparisons on the replacement recordings.
Songs and talks still need listening (#1470), alongside the finished-cut checks (#1469).

**First decision audit (G33, [#1554](https://github.com/GarethClarridge/crockenhill/issues/1554)).** On this Mac, 466 whole-service runs without a superseding run
(408 completed, 58 failed), 4,920 sections and 648 linked sermon or talk records. This snapshot excludes replaced
runs and does not cover every earlier listening decision. The 734 evaluation rows overlap.

| Evidence | Rows | Interpretation |
|---|---:|---|
| Structure answers | 315 | 195 choices, 100 acceptances, 8 removals, 6 corrections and 6 deferrals |
| Sermon speakers | 125 | Identification skipped after 89 hand confirmations and disabled for 36. No independent prediction from those runs. |
| Talk speakers | 17 | 13 overrides, two free-text names and two proposal confirmations. Excludes 273 automatic acceptances. |
| Composition and section reviews | 18 + 33 | Compare selected passages and classifications before using answers. |
| Content holds on sections | 195 | 39 open, 82 released, 74 cleared. Includes machine findings. Check the original fault and the reason for release separately. |
| Cut times | 27 | 21 song, five sermon and one talk boundary |
| Damaged reading examples | 4 | K24 (1352, 1327, 1323) and K25 (1308) |

**Replay limits.** In `storage/scratch/decision-audit-20261227/`, start with `cases.csv` and `comparison.csv`.
`detail.json` feeds `export.py`. Use only the control column from `edges.json` because the first attempt retained cached
answers. `stripped.php` removed the cut answers in memory and `replayed.json` contains the two matching passes.
`compare.py` checks the pairing and repeat. Other decisions and previously prepared evidence remained in place.
Five cuts were within 0.5 s, 20 differed by more and two were inconclusive (1140 no segments, 1309 missing word timings).
A difference alone does not prove a fault. Check 1148 (+84.8 s) and 1042 (+79.24 s) for hymn announcements and song
starts for lost music against the current policy in part 7. No media rendered or changes written to the database by this audit.

**Where to resume.** Start with the January and February joins. The raw feed contains room noise. Noise reduction
turns it into silence and stretched first-word timings start the cut early. The muted-feed check correctly stayed out.
Compare actual speech onset before and after processing on the roughly 25 candidates with gaps of at least 8 s and
on good joins, including quiet speech and deliberate pauses. Evaluate damaged readings separately. K25 lost the first
31 s almost entirely before the volume jumped mid-verse. Test retaining the next intact reading against K24 and intact
multiple readings before generalising. For October, replay the four drafts, the earlier example and real contradictions
before relaxing the check. Trace 1049 through the planner. Use shared weekly logic (G30).

The target is six correct automatic results. Keep saved decisions as evidence, preserve holds and withhold uncertain
outputs. A full replay without hand decisions, independent speaker evaluation and checks on unseen services (#1468)
remain outstanding. This record grants no further dispatch, paid calls, release or restart of weekly processing.

**How to evaluate the next candidate ([#1554](https://github.com/GarethClarridge/crockenhill/issues/1554)).** Freeze the source, revision, evidence and
set of withheld decisions. Keep known answers for scoring only. Distinguish a replay of saved
sections from a fresh projection. For each service record correct decisions, wrong inclusions,
omissions, abstentions and unavailable evidence. Attribute differences to the earliest changed
step. Compare disputed cuts to the source and preserve existing holds. A missing input cannot
count as a pass. Use separate results for development cases and unseen services.

**Quiet speech ([#1544](https://github.com/GarethClarridge/crockenhill/issues/1544)).** Compare speech levels within each voice segment against the surrounding
programme. Include normal voice changes, music, intentional quiet and pauses as controls.
Determine prevalence before proposing a rule. Compare isolated renders at fixed playback volume
for intelligibility, clipping and raised noise. Keep the original and require listening before release.

**27 December, next local replay.** The batch remains held. The following are development results in the
shared planner. No new media was made. Keep the earlier results above as the baseline.

| Service | Without cut or composition answers, on saved sections | From four saved drafts without rulings |
|---|---|---|
| February | 2106.88 → 2119.85, one second before the denoised onset | Valid, no disputes. K16 answer unavailable for this projection. |
| January | 1233.79 → 1244.42, same margin | Valid, no disputes. Same join. |
| November | 2034.54 → 2038.69, after the seating request | Same join. Two filler questions before checking their effect on cuts. |
| September | 1516.90 → 1557.66, Matthew 5 after a fragment of Colossians | One filler question. K16 answer unavailable for this projection. |
| March | 3329.82 end before rendering | Valid, no disputes. K16 answer unavailable for this projection. |
| October | No completed sections | Four invalid drafts now valid. No disputes. Word times unavailable at 1227.60–1235.44. |

October and the previous example both name a partner update with initials matching a prayer focus. A distinct prayer
follows. Resolve the link to the prayer without relaxing the validator. In 47 stored incompatible-item examples,
five conflicts cleared, 36 persisted and six could not be reproduced from the current item records including retired
ones. The separate four-draft test used each run's input snapshot. The read-only projection uses derived rows and
synthetic IDs. It cannot establish the production cut where the question differs from the one banked.
No new K16 answers have been requested. Review the title, timing and prompt identities before paying for any.

The old seating check required music. A complete direction followed by a measured pause can now go after the
music has stopped. Do not split mixed directions from the same line. For detached joins the measurement must
match both cuts and the evidence identity. Keep the original measurement point on repeat. A complete earlier
line or an earlier denoised sound run vetoes the move. The first archive screen (before adding the single-span
seating case and whole-reading dropout test) saw nine denoised moves, one seating move and one partial reading
move in 408 completed runs. 281 returned segments without review, 26 with review and 101 no segments. Those
are planner outcomes with existing section decisions, not accepted files. None of the five December 25 controls
(32788–32792) moved in that screen. These are previously heard controls, not a new blind sample.

K24 omitted the reading on 1323 and 1352. On 1327 the current structure has no reading between the prayer and
sermon. The transcript announces readings in that gap and 61% of measured samples are at or below −80 dB.
The prayer is no longer treated as adjacent. All three still have review gates in the resulting plans.
The additional candidate 1322 loses an invitation to turn to Genesis 48 with no recorded reading following it.
Check its new start by ear. The rule counts only continuous dropouts of at least 15 seconds covering a majority
of the interval. This is a candidate policy, not an operator ruling. The 523-reading screen concerns completed
runs with join evidence and does not include failed K24 runs.

**Local evidence** in `storage/scratch/decision-audit-20261227/` (private, ignored by git):

- `baseline.txt`, `automatic.txt`, `project-time.ndjson` distinguish edge-only, composition plus edge, and
  new projection. Discard `project.ndjson`, whose synthetic columns sorted times as text. `structure.php` and
  `shard.php` run the saved four-draw replay without rulings or cut-neutrality suppression. `score.py` generates
  `audit-scored.csv`, `answer-free.csv` and `listening.csv`. A changed ID, span or disputed item is not a wrong answer by itself.
- 734 records cover 317 runs. `replaced.csv` adds 22 observations from 46 replaced runs. The separate 34-service
  carry-over file holds eight edges, 20 preachers, one talk speaker, 20 structure answers and three holds.
  Do not add these counts. The 22 December `rulings-review.csv` reopens 13 of 37. `earlier-song-answers.csv`
  has 64 answers on 61 distinct edges, including starts heard before the change of policy.
- `voices-clean.php` strips the subject's name, filters references before counting or ranking, excludes the entire
  date and identical audio hashes and uses the shared naming rule. Identical verdicts with and without the extra
  hash exclusion. 120/125 sermon identities and 9/17 talk identities matched, 13 abstentions and no wrong names.
  Written mentions, linked service, talk type and the current alias list remain. This does not prove a new speaker.
- `composed-after.ndjson` removes the composition answers. Of 18 reviews, six matched section IDs (three still held),
  twelve differed (eight held). Reconcile replaced section IDs before scoring. Of 33 section reviews, 16 concern talk
  type alone, five include speaker, two placement and ten lack a specific answer key. Of 39 open holds, 26 concern
  source audio and eight boundaries. Keep all holds. Cleared and released states do not by themselves validate the cut.
- `compared.ndjson` has source levels around all 27 saved times, 25 proposals and 20 finished edges. Seven recorded
  finished paths were unavailable. `notes.ndjson` adds unbound scratch note tracks for diagnosis only, never publication.
  13/19 song starts land within half a second. Section 2918 still loses 16.82 seconds with 65% held notes. Investigate
  the music and speech classification. 1148 and 1042 end on unresolved K16 answers with no last line. Both retain
  hymn introductions after Amen and are withheld. 1140 lacks K16 and 1309 lacks word times. With supplementary
  tracks and K25 the timing count is 16 close, nine different, two missing. Content review remains necessary.
- `trial-listening.csv` locates the 21 song and talk sections. 17 quarantine files decoded, matching planned duration
  to about 1 ms. Three have no candidate, and the old non-applicable 1573 path is missing. Your Word ends at
  2104.30 with −31.1 dBFS in its last quarter second. This does not distinguish a held note from continued singing.
  Keep the existing warning. No listening acceptance or independent verification of all cuts yet.
- `cost.txt` uses the 2 December snapshot and local usage log. 31 attributable chat calls cost an estimated $0.05354,
  three unassigned $0.00334. At four attempts per 103 minutes, 51 more take about 22 hours and $0.73 including
  those unassigned calls. At three completions per window, about 29 hours and $0.97. Neither scenario includes
  extra retries, unlogged calls or a different provider. This is not a spending approval.

**Claude handover, 27 December 2026, #1554 and #1467 still open.** Read AGENTS.md first and preserve the entire
dirty checkout, including the original four plan edits and the new untracked
`app/Services/ChurchService/OutputEdges/OutputPasses/SpokenOpening.php`. Committed to master later that day, after the review below.
Do not dispatch, spend, overwrite media, remove overrides, lift holds, publish or restart processing. Check
active passes and the testing database before tests. The full suite in `full3.log` passed (14,207 tests,
one skipped, 11 PHPUnit notices), PHPStan passed (`stan3.log`), Pint ran on changed PHP paths because Git
ownership blocked dirty-mode discovery. The deliberately changed snapshots cover 1308, 1352 and 1322.
Earlier failed suite logs are retained. See the 27 December comments on both GitHub issues.

The structure replay finished. Combine `structure.ndjson` (first 76) and `replay-0.ndjson` through
`replay-4.ndjson` (110 more) using `score.py`. All 315 structure questions are accounted for across 181
runs plus five additional trial runs. 20 exact type and span matches, 117 same type with overlapping
but different spans, 25 absences as ruled, 107 disputed, 13 on invalid results, 19 possible omissions
or reclassifications, seven possible inclusions, six deferrals and one acceptance with no target.
These are overlap screens, not confirmed false-positive or false-negative counts. All five December 25
controls validated, with two talk disputes on 32788 and a song dispute on 32791. No truly unseen run.
Of 19 reviewed talk types, the original proposals matched 11, conflicted on four and abstained on four.
See `talk-types.csv`, `holds.csv` and the 734-row `audit-scored.csv`. Keep all review mechanisms.

**Review of the handover, 27 December, evening (Claude).** The complete archive was replayed on the final code against the
committed code: 1,340 runs, 360 with cuts, with and without the saved edge answers. **16 services change with the answers in
place, and 1308 as well without them.** This replaces the earlier screen, which ran before the last code change and missed 962 and 1211.

| Rule | Services whose cut moves | Check |
|---|---|---|
| Silence before the second part | 962, 1045, 1109, 1112, 1211, 1212, 1216, 1255, 1257, 32824, 32825 | Local Whisper on each removed stretch (6 to 19 s) found no speech, and each new start opens on the first word. 962 and 1112 were already held. |
| Request to sit | 1049 | Removes only "Will you please sit down?" |
| Lost reading | 1322, 1323, 1327, 1352 | The last three are K24's and stay held. 1322 is new: about 22 s of its 5-minute reading is left, and that is only the invitation to turn to Genesis 48. The general rule leaves it out, with no ruling of its own (K24, 12-27). |

One fault found and fixed, failing test first: the new opening rule could move a start the operator had already answered. No
archive cut depended on it. Scripts and results: `storage/scratch/spoken-opening-review-20261227/`.

This closes the join, archive and answer-bypass checks in step 2 below. Still open there: 1148 and 1042, both held.

Continue in this order:

1. Trace K16 prompt identity on the fresh projected structures in `project-time.php` against the recorded
   sections. Preserve identity checks. Use read-only SQL and no provider calls. October needs audio timing
   evidence that was never banked. The normal cut probe writes temporary rows even though it rolls back.
   The scratch projection avoids those writes. Prove the effect of the three filler disputes independently.
2. Recheck the nine moved joins against sound, especially quiet openings, and 1322 before accepting the new
   dropout policy. Re-run the complete archive screen on the final code. Verify that no explicit edge answer
   or safety gate is bypassed. Resolve 1148 and 1042 from complete thought and prayer endings.
3. Review 2918 and the six other numerical song discrepancies in `listening.csv`, bind music measurements
   to their sources, and check the trial clips in `trial-listening.csv`. Keep Your Word held. No audio was
   rendered. Finish semantic reconciliation of the structure, composition and hold discrepancies, evaluate
   real unseen services only when authorised, and retest before any release decision.

**Trial finished, 27 December, 20:01 UTC (operator: "Yes, finish the trial").** All six services have a
finished sermon, chosen by the rules, and every file's length matches its plan. Local transcription of each
start, join and end found no fault in the three sermons cut in this pass. The operator has not listened yet:
the page is <https://claude.ai/artifact/HvRb3HZxTSij7hUFbRxzBX> (private; answers in `rulings`, ids
`trial6-*`). Nothing was published. Logged AI use for the pass was about 2 cents.

- 32824 and 32825 were re-cut. The silences at their joins (14 s and 9 s) are gone.
- 32823 was processed again, and its four drafts now pass. It stopped twice on faults in our own code, both
  fixed with failing tests first. The review gate read the run's own tidied reading title as new evidence
  (`a9b1e5607`). The sermon was then saved over the record of a talk the run had published first
  (`ec13ae8f1`); the same fault could reach a weekly service held for review. Talk record 1530 was put back
  from its section's own values and the sermon re-cut as 1531. The old rows are in
  `storage/scratch/trial-finish-20261227/before-restore.ser` and on Staging.
- Known faults left: "He is exalted" (504837) ends with "Please sit down" (#1560, with ten other songs to
  check), and October's talk 504914 seems to open on five seconds of the song before it (asked on the page).
- "Your Word" (504840) stays held.

**Listening answers, 27 December (18 of 18): 15 right, 3 starts wrong.** All eleven songs are right, including
the held "Your Word". Four of six sermons are right: 32823, 32824, 32825 and 1049.

- 504914 (talk) opens on about nine seconds of the song before it. Stretched word timing; #1561.
- 32826 (sermon) opens mid-sentence. The recording is silent until then, in both saved copies; #1561.
- 1308 (sermon): "I think (as he says 'and then') that we should have included a previous reading." This
  conflicts with K25, which left Colossians 4 out because its start is nearly silent and then jumps to full
  volume mid-verse. The page did not say so. Told why, the operator agreed to keep it out, so this start is
  accepted and the score is 16 of 18.

Rules for the two remaining faults already exist and stop short of them: the move to the first heard word needs
quiet before it (504914 has a song), and `OpeningSentenceTail` acts only at the start of a recording (32826 is 21
minutes in). #1561 widens both; not built.

#### 9. The big re-cut, planned again (2026-12-30)

**Baseline from 30 December.** It replaces the group sizes, order and estimates of parts 4 and 6. Listening
answers and rulings there still stand. All 459 current whole-service recordings were planned on `7d64ef916` and each planned cut
was compared with the finished one. Times within 0.05 s count as the same.

**What would be cut**

| Work | Size | State |
|---|---|---|
| New runs from better sources (groups A, B and F) | 51: 50 replacements and Carols by Candlelight (20 December 2020) | 37 held for the Takeout (below). Of all 51, five old runs refuse to be replaced (below) |
| Sermons cut again from the same source | 89, by more than a quarter of a second | 34 of them may be held for badly timed words (#1561) |
| Songs and talks cut again | 397 songs and 90 talks, on 177 recordings | Ready. 283 of the songs start later |
| Sermons that can't be planned yet | 62 | Their words or their ending beside a song haven't been read. Known after step 1 |

The sermon and clip work is on 198 recordings altogether. `sections:recut` keeps a clip only if its planned cut is unchanged, so
songs that move because a rule changed are included. It may also make clips that don't exist yet: up to 154 songs and 31 talks.

**Reading starts and muted songs (31 December).** These changes apply to the remaining work, including another cut of 1250 from the middle group.
The counts above include the new decisions. They are totals for the planned batch, before subtracting work already done.

- Re-cut **1295, 1306 and 1329**. Their final starts are 1831.74 s, 1381.74 s and 1840.89 s respectively.
  On 1295 the reader now starts just 0.64 s earlier than in the finished file. On 1329 the reader repeats Luke 24 verses 1–12.
- Include **965, 1218 and 1250** subject to the existing word timing checks (#1561). Check both the first and third readings on 1250.
  The reader must repeat the complete reference before an announcement naming it can be dropped.
- Keep **1268 and 1271** in the failed group and **1272** with the unapplied answers. Use the updated reading starts when those holds clear.
- Retire four unpublished clips after backup and a fresh publication check. On **1377** retire section 4780, on **18423** sections 335931
  and 335936, and on **32792** section 504790. Include 32792 even though it belongs to the earlier five. Keep the songs in the service records.
  Skip extraction for **1138** section 2124 and **1198** section 499505. Neither has a clip.
- The local batch lists use `handover-and-muted.json` for these nine sermon plans and six song decisions. Rebuild that input when the
  evidence changes. Keep the retirement work separate from sermon re-cuts and respect the existing holds.

**Added for their sound (30 December).** Speech is now levelled and words lost to noise removal are put back (#1544), but that does not move a cut, so
nothing would re-cut a recording for it. 205 finished recordings whose cut is unmoved, or moves a quarter of a second or less, were compared with their
sources (120 sermons, 85 talks). Re-cutting them all would add about 31 GB, which does not fit, for a difference nobody would hear in most. Two are added:

- "Remain faithful in Pergamon" (sermon 1120, run 1201): a reading of nearly two minutes far below the preaching. Its own sermon re-cut.
- "Cattle" (section 4715, run 1253): a remark of a few seconds was silenced. `sections:recut` with `--section=4715`, which cuts a named clip though it has not moved.

Not added: "Operation Forgiveness" (section 1032, run 978) lost about 40 seconds of quiet speech, but is not for publication. "Jesus in 1 and 2 Samuel"
(section 1613, run 1055) opens on a hymn's last line, now silenced, and a long near-silence; settle its start first, or a re-cut may bring the singing back.
The scan can miss losses under about five seconds and voices too faint for the transcriber. Scripts: `storage/scratch/quiet-voice-20261230/` (`scan205.py`, `recheck205.py`).

**Left out**

- 25 sermons that move by a quarter of a second or less. Cutting them would take hours and nobody would hear it.
- 28 sermons whose cut waits on a review question or hold already on file.
- 43 recordings whose saved answers aren't in their sections. They refuse a sermon re-cut until `historic-import:rerun-recompose`
  has run. 41 are finished recordings, with 81 songs and 18 talks that would move. Recompose them after the batch, except 942-style hand edits (X7).
- 51 recordings that failed or stopped. They belong to the review queue (#1407).

**Takeout review and source decision (G36, maintainer, 31 December).** The Takeout has been recovered and compared; the checklist below records the original request, not outstanding download work. Where the stream covers the whole service, use it alone; do not join camera speech merely to prefer the camera. Mend only 5 June 2022, 19 November 2023, 5 and 12 May, 2 June, 1 and 15 September and 27 October 2024, 6 April and 1 June 2025, using camera across the stream skips. The pilots are 1 September 2024 (run 1140, mend) and 20 July 2025 (stream alone). Full service coverage, words, sound synchronisation and song transitions still need verification; sound-level matching does not prove them. The one-file-per-service importer constraint remains. A draft manifest and practice importer run precede release, but neither is authorised now.

**Pilot listening answers (1 January 2027).** The maintainer listened to both joins and two restored speech passages in the 1 September 2024 mended pilot, and to the opening, a song, sermon and ending of the 20 July 2025 stream: **all eight samples were OK**. On 20 July the opening is during background music before the service, which is normal. The ending cuts off during the handover to communion, also normal. The last line before that handover is hard to hear and will probably be cut; that is an observation, not a settled cut boundary. These answers accept the samples, not unlistened parts or the complete service coverage and transitions.

The 1 September pilot uses stream until 1993.467 s, camera `11-01.mkv` from 101.500 to 1790.200 s, then stream from 3666.467 s. Its two joins were selected from waveform matches at quiet points; the camera span restores about 15.7 s relative to the stream. The 3978.766 s output decoded fully without errors. Sampled output audio matched its sources on both sides of the joins and in a restored passage; source and output picture frames were compared at the joins. The file is `/Volumes/Sonnics/recovery-pilot-20240901-20261231/2024-09-01-mended.mp4` (1,327,302,473 bytes); the eight listening clips and working evidence are in `storage/scratch/source-audit-20261230/pilot-20240901-work/`. Rendering took 4m26s and full decode 50s. The exact peak disk use was not measured. No other mend, import, importer practice run, dispatch, retirement or release was authorised by the listening answers.

The Takeout wait under G34 ends for 12 November 2023 and 29 March 2026 because it adds nothing useful; that does not authorise processing. Review 4 May 2025 separately: the stream stops at 10:57 but may supply a song after the 10:30 camera ends. The 19 December 2021 evening carols have no new copy: the candidate is the morning service. The priority 4 2020 files give no established improvement. Check possible lost song time on 14 January 2024 (stream 2156–2302 s, about 6 s) and 5 May 2024 (1322–1533 s, about 3 s), without camera corroboration. The 18 August 2024 stream appears to cover 10:30–11:26, subject to content checks. Evidence and corrected service matrix: `storage/scratch/source-audit-20261230/`; dense and whole sound-level review in `claude-review-20261231/`.

**Held until the new Takeout arrives (G34, maintainer, 30 December)**

37 of the 51 new runs are held; the other 14 are not. The held services' camera clips add the missing first halves but not the songs: at least half of each
service's planned songs are missing, and no YouTube copy was found on the drives. Processing them now would mean processing them twice.
28 January and 13 October 2024 have the same gap, but already ran in the trial of six. They will need a second run once their songs arrive, which makes 39.

What the Takeout should supply, in download order (75 services, about 290 GB at a typical 3.8 GB each):

| Order | Wanted | Services |
|---|---|---:|
| 1 | Songs for the 39 above | 39 |
| 2 | Songs for other mornings with half or fewer of theirs | 9 |
| 3 | Replacements for YouTube Studio copies. One, 17 November 2024, is also in row 2 | 18 |
| 4 | Better copies of 2020 services that Takeout gave us at 480p or 720p, if there are any | 10 |

- [ ] Match the Takeout's CSV to the list by date, title and length, and tell the maintainer which batches to download. It is not known whether the CSV
  names the batch; the download page or `archive_browser.html` may be needed. Nor is it known that every wanted service is on YouTube.
- [ ] Download in groups to a new folder on a drive, never into `Services/`. On 30 December Staging had 145 GB free and Sonnics 69 GB, so all 75 do not fit
  at once. Google's links last about seven days. The export was ordered in 1 GB batches; most of these videos are larger, so it may need ordering again.
- [ ] Check each download: whole service, resolution, sound, and words skipped where the stream dropped.
- [ ] Select one file per service under G36 above. The importer refuses two entries for one service.
- [ ] Add the files to the draft manifest, repeat the importer's practice run, then ask before releasing the hold.

**Not decided:** three of the 14 use a Studio copy in their mended file (17 May 2020, 27 October 2024 and 6 April 2025). Running them now may mean running them again.
Takeout services are not redone for picture alone: in short samples from six services the camera and Takeout pictures were nearly identical.
Lists: `storage/scratch/source-audit-20261230/` (`takeout-wanted.csv`, `sources-in-use.csv`).

**Settle first**

1. **Five old runs refuse to be replaced:** 18421, 18430, 18431, 1380 and 1381. For the last four, the sermon record is older than the run,
   so retirement won't delete it. 18421 is refused because an earlier failed run exists for that service. Needed: a retirement that keeps such
   a record for the new run to use. 18431 (29 September 2024) matters most: its sermon is on the live site and opens badly.
2. **Space.** Staging has 145 GB free. The better sources need about 53 GB of working copies, and the importer keeps 20 GB clear. Re-cuts leave
   the old files in place. A rough total with every old file kept is 135 GB, so the batch may not fit in one go. Check after each stage; deleting
   old copies needs the maintainer's yes.
3. **Changes to content, not only edges.** Compare with the finished file before accepting: 936, 942, 965, 989, 1218, 1230, 1250, 1265, 1270, 1306,
   1312, 1318, 1322, 1325, 1329, 1338, 1339, 1360. Run 942 no longer loses its closing prayer: its plan now ends where the finished file does. 1270 would lose
   five minutes and must not be cut until that is explained.

**Order**

1. **A middle group of 25 services first** (maintainer, 30 December: something between the six the rules were fitted to and the whole batch).
   Chosen by rule or by a seeded random draw, not by what they would show, and fixed before anything is cut (`middle.json`):
   - **Never heard while the rules were built (17):** all 12 with a sermon or clips to cut again (966, 1003, 1006, 1010, 1030, 1065, 1090, 1097, 1193,
     1377, 18427, 18433), and five new runs from better sources (7 April and 22 December 2024; 27 April, 15 June and 24 August 2025).
     **All five are now held (G34), so the group is 20 services.** Whether to replace them is not decided.
     Another 406 services have had at least one cut heard, so these are nearly all the fresh ones there are.
   - **Random mix (8):** drawn from the 56 services with both a sermon and clips ready: 960, 964, 988, 1052, 1168, 1220, 1250, 1282.

   **Not started; it needs the maintainer's yes.** Back up the current files and rows first, and publish nothing. The five new runs need their old local runs
   retired, which deletes those sermon records: save them first, then put back the hand-set preachers for 7 April 2024 and 27 April 2025
   (`historic-import:apply-carried-decisions`).

   Read these services' evidence, cut them, then listen, fresh ones first: up to 24 sermons and at least 32 songs and talks. About 9 to 10 hours on the
   Mac and well under a dollar. Record the real times, to replace the estimates below. Report the fresh and mixed results separately, and count cuts
   already heard apart from new ones. A fault gets a general fix, then a new random draw, before the batch goes on.
   **Prepare the middle group before cutting it. Not started; the maintainer chose on 30 December to leave it for another session, and it still needs a yes.**
   None of these steps cuts, replaces or publishes anything.

   - [ ] **Evidence for 19 of the 20 re-cuts** (`historic-import:prepare-output-edges`); 1003 needs none. It includes some paid model checks.
     Allow 30 to 75 minutes. Two parts are uncertain: 966, 1006, 1010, 1065, 1090, 1097, 1193, 18427 and 18433 first ask how a song leads into the
     sermon, and may ask for more once that is answered; and measuring held notes over a whole recording has not been timed.
   - [ ] **Plan all 20 again** and list every cut that is held or has moved. A few minutes.
   - [ ] **On hold with those services (G34).** **Practice import of the five new services** (`sermons:import-historic-videos --dry-run` with the approved manifest). Not timed; a guess is 5 to 10 minutes.
   - [ ] Show the maintainer the results and a time for the batch, then ask again before the backup, retiring the five old runs, and cutting.

   **Already done, 30 December:** #1523, #1524 and #1593 are live and closed (`f4f033f5c`). A replay of all 459 recordings on the saved evidence moved no cut.
   Their fixes ask for new evidence on 11 recordings, none of them in this group: 974, 976, 1027, 1034, 1049, 1130, 1154, 1215, 1272, 1352 and 18429.
   With that evidence, one cut changes: "Praise My Soul The King Of Heaven" (section 462050, run 1154) ends at 1485.28 s. The maintainer heard it and it is right;
   the clip still has to be cut again.
2. **Read the evidence for the rest** of the 281 recordings (`historic-import:prepare-output-edges`). It cuts nothing. About 6 hours at November's measured
   0.85 recordings a minute. It includes the separated sound that #1560's twelve songs need; the two on run 1164 get theirs from its new run.
   Then plan everything again, because the counts above will move.
3. The remaining new runs that are not held, sermons and clips, in stages. The held runs follow once their Takeout copies are built and checked. Start with the known bad openings (#1561) and the content changes above.
4. Audit every new cut once with a paid audio model (#1469). The maintainer hears the flagged ones and a random sample of the rest.

**Time and cost, estimated**

| Part | Time | Basis |
|---|---|---|
| Evidence | about 6 h | November's rate |
| 51 new runs | 22 to 29 h; about 6 to 8 h of it for the 14 not held | the trial of six |
| 89 to 151 sermons | about 8 to 13 h four at a time; 27 to 45 h one at a time | Four: timed on 30 December, below. One: 18 minutes each, from one sermon |
| About 490 clips | about 6 h | 13 minutes for 19 songs in October |

**Timed 30 December, real code with video, sermons of about 27 minutes:** one alone took 12 min 50 s, about 10 of them on sound, which uses one processor core.
Four at once took 18 min 47 s, 4 min 42 s each, with a load of 10 at most and 3 GB of memory. This is the cutting alone, without the job's other steps, and the
batch's sermons average nearer 30 minutes. New runs and clips were not timed this way.

**Cut the middle group's sermons six at a time,** and compare the times with these estimates; go back to four if six is no quicker. Six is untested. The limit is
the video encoder, which takes two at a time (set in October; leave it) and works out at a little over 2 minutes a sermon however many are running. Sound barely
slowed with four at once, and memory is not a limit. In a steady queue, where one sermon's sound runs while others encode, the estimate is about 3½ minutes a
sermon with four and 2½ with six: 5 to 9 hours against 4 to 6 for the 89 to 151 sermons, cutting only. Eight or more should gain little: the load already
touched 10, the number of cores, with four. The historic FFmpeg queue has one worker today, so set it to six first (`HISTORIC_MEDIA_WORKERS_FFMPEG`).

That is about 42 to 54 hours of the Mac running with sermons cut four at a time, or 60 to 85 one at a time. Model calls should come to under $2: $0.73 to $0.97 for the new runs, and
well under a dollar for endings and new summaries. The audit in step 4 is a separate $3 to $6 and needs its own yes.
Sermons whose words change get a new summary and points; the rest keep theirs (`7d64ef916`, maintainer's decision, 30 December).

**Limits.** This is a plan on the evidence saved today, not a listening result. 281 recordings still lack something a real cut would read first.
Each stage needs the maintainer's yes. Lists and scripts: `storage/scratch/batch-plan-20261230/` (`stages.json`, `list.csv`, `runs.csv`, `retire.json`).

## 5. Go/no-go

| Decision | Recorded status / next evidence |
|---|---|
| Last-round readiness | Superseded by the 9 December closure. Use §4.0 for remaining work. |
| Processing | **12-09: the last round is finished and closed (166 completed, 48 held, 1332 failed); no further corpus-wide dispatch. Held runs are answered through the routine review pages (§4.8); repairs on named runs only (§4.6).** **12-27: the §4.9 trial ran locally. Acceptance failed. Further dispatch and spend remain on hold.** Earlier: November round and named repairs closed. K19 reach-back built and ruled 11-06, not yet applied; it and the other later built fixes need the measured routes and output checks above. No new dispatch authority. |
| Content acceptance | Incomplete. Recheck the earlier ten stale main generations against current hashes; other coverage, content and editorial obligations are in the audit ledger. The old 21-container-path incident is resolved, not an outstanding loss. |
| Production convergence and delivery | Fresh programme census, rehearsal and destination verification still required. |
| Public release | No batch authorised; programme §8 owns the separate act. |
| Weekly processing | Paused until historic completion, explicitly reaffirmed 11-06. |

Update current statuses in place. Keep detailed execution diaries in dated evidence records;
link their closure or carry an item as explicitly unverified. Never infer closure from archival.
