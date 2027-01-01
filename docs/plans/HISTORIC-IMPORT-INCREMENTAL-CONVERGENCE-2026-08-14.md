# Historic Import: Incremental Convergence Plan

> **21 December 2026. Six services published on production.** Start at
> [§0.4](#04-getting-production-complete-the-map-2026-10-16). Closeout and the signed release are
> verified and sermon 689 is back online. The observation passed on 22 December and the deployment
> hold is lifted. Weekly processing remains paused.
>
> **27 December.** The local trial of six finished with one correct automatic sermon. The re-cut batch remains on hold. A subsequent read-only replay improved four openings on existing structures and validated the October drafts. Missing evidence still blocks an independent six-service pass.
> See [video plan §4.9 part 8](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md#8-trial-of-six-and-decision-audit-2026-12-27) and [#1554](https://github.com/GarethClarridge/crockenhill/issues/1554) for the decision audit (G33).
>
> **24 December.** The operator ruled that the import is only an orchestration of the weekly logic (register G30). A review of
> the processing code found that it has drifted from that: [§0.3](#03-design-rule-bulk-is-only-orchestration) and [#1503](https://github.com/GarethClarridge/crockenhill/issues/1503).
> Part 8 of video §4.9 supersedes the pre-trial sequence in part 6.

> **Status (2026-08-14): plan of record for the whole historic-import programme.** This plan
> supersedes the executable content of the three prior authorities, now archived:
> [final import readiness](../archived-plans/HISTORIC-ARCHIVE-FINAL-IMPORT-READINESS-2026-08-07.md)
> (findings F1, F29–F66 and decisions FR-D1–FR-D10),
> [readiness remediation](../archived-plans/HISTORIC-ARCHIVE-READINESS-REMEDIATION-2026-07-31.md)
> (blockers B1–B21, WP0–WP10, gates G0–G9) and
> [safety remediation](../archived-plans/HISTORIC-IMPORT-SAFETY-REMEDIATION-2026-08-12.md)
> (HIR0–HIR8, HIR-D1–HIR-D8). Their findings and decisions remain the evidence record; their
> *sequences and gates* are replaced by §3–§7 here. The change of direction is the reviewed
> maintainer decision set REV-D1–REV-D4
> (`docs/reports/historic-import-plan-review-2026-08-14.md`), restated authoritatively in §2.
>
> **Production mutation is permitted only as a §7 round**: approved manifests, pre-round backup,
> incremental apply, audit report — and never publishes anything; release is always a separate
> signed act (§8). The one-shot windowed operation, its ingress freeze and its G-gate ladder no
> longer exist.
>
> **Consolidated 2026-10-29.** Closed execution journals are in the
> [programme evidence snapshot](../archived-plans/HISTORIC-PROGRAMME-EXECUTION-RECORD-THROUGH-2026-10-29.md); §§0/6/10 carry current work.
> No live census or production verification was performed for this documentation reconciliation.
>
> **Email/OpenLP corpus settlement is complete.** The final expectation is **553 approved sources /
> 539 identities / 20 operator-approved accepted holds**. Both lanes reconcile with zero unstaged
> approved sources, zero unstaged identities and zero unexplained identities. The remaining red
> proposal census is a cross-source convergence result, not an Email/OpenLP corpus defect and not a
> reason to delay the video source that can supply its missing evidence.
>
> **Cannot proceed without a human:** recovery of authoritative source material for any current-era
> services still reported as unevidenced, consequential media ambiguities that evidence cannot
> settle, and every exact release batch. The §8.4 access/content policy was decided 2026-10-17;
> verify it on production rather than asking for the same policy decision again.

## 0. Current execution brief — use this for new work

### 0.1 Current execution sequence — reconciled 2026-11-06

| Order | Slice | Recorded status / next action |
|---|---|---|
| 1 | Email/OpenLP settlement | Completed 08-24 in rehearsal: 553 approved Email sources / 539 identities / 20 approved holds; 614 OpenLP includes. Both lanes reconciled with zero unexplained/unstaged membership. Residual cross-source proposals are not parser corpus defects. |
| 2 | Round authority and corroboration provenance | Completed 08-25/26: exact manifest/plan/operation bindings, resume and notification containment; historic video grade carried end to end. Retain tests; no rebuild owed. |
| 3 | Video calibration and source freeze | Completed; accepted model decisions and manifest revisions are preserved in the [evidence snapshot](../archived-plans/HISTORIC-PROGRAMME-EXECUTION-RECORD-THROUGH-2026-10-29.md). Do not restart six-service calibration from its old instructions. |
| 4 | Video processing and acceptance | [Video worklist](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md) owns post-round acceptance; closed November processing does not certify later changed outputs. |
| 5 | Production census and current-era sources | §0.4 owns identity comparison; IC4 owns evidence back-fill on a fresh production count. |
| 6 | Convergence and hymn lane | Re-census after accepted full-grade video, resolve proposal classes and catalogue dependencies, regenerate IC6's exact apply artifact. |
| 7 | Apply, release and closeout | §§7–8 govern each production round and separately signed era release; IC8 follows closure and the repair-route decision. |

### 0.2 Historical execution snapshots

The superseded 08-24 execution table and dated narratives are in the
[programme evidence snapshot](../archived-plans/HISTORIC-PROGRAMME-EXECUTION-RECORD-THROUGH-2026-10-29.md). They are not execution authority.

### 0.3 Design rule: bulk is only orchestration

Historic-only code may select approved inputs, verify hashes, concatenate declared segments, bind
private staging/operation context, pace dispatch and transport results. It must not reimplement
segmentation, transcription, structure detection, song matching, sermon extraction, analysis,
thumbnailing or review. `HistoricVideoImporter` already calls `UnifiedMediaProcessor::process()`
with type `livestream`, which reaches the same `ProcessingPipelineBuilder::buildLivestreamChainJobs()`
used by the weekly upload. Preserve that seam; the corpus is meant to exercise it.

**Ruled 24 December (register G30): "the historic import should just be an orchestration of the weekly logic. There should
be as little separate logic as possible."** The entry point is shared, but the code behind it has drifted. That day 54 shared
files used a class made for the import, and some protections covered historic runs only, so weekly was the weaker path: waiting for the
sermon video, keeping a failed run's recording and reporting a silent one. [#1503](https://github.com/GarethClarridge/crockenhill/issues/1503) lists the differences and which are fair.

- Fix each one in the shared code by removing the historic check. Do not add a weekly version beside it.
- Set what is fair (disk, queue, private results, alerts) once, when a run starts.
- Do not rebuild tools that IC8 deletes.

Do not add Horizon, a second batch framework, a new historic processing pipeline, or a general
audit subsystem for this one-off. Prefer a small command fix and focused regression test. The
round evidence pack may be a reviewed collection of existing JSON reports with their hashes.

### 0.4 Getting production complete: the map (2026-10-16)

#### 21 December 2026 — first production video apply

**Closed out and published. Do not reapply or repeat the release.** Keep the deployed
release, schema, storage settings and `CHURCH_SERVICES_PUBLIC_FROM` unchanged until the
observation checks below pass. Hold pushes and merges to master (including docs and
Dependabot), deployments, rollbacks and further container recreation during that window.
No other batch or weekly restart is authorised.

| 2024 evening service | Production sermon | Result at apply |
|---|---:|---|
| 7 January | 689 | Replaced in place. Existing site routes temporarily unavailable |
| 24 March | 769 | Created in quarantine |
| 31 March | 768 | Created in quarantine |
| 16 June | 767 | Created in quarantine |
| 7 July | 766 | Created in quarantine |
| 29 September | 765 | Created in quarantine |

All six finalised automatically. **703 remains out** pending real review of 3 March.
The seven-service rehearsal used a simulated review. The screening of 82 enrichment
candidates below did not approve the other 81 for this round.

- **Preparation.** `1ce67bd87` added the persistent private volume. `86aaca642` deployed the
  release SHA and OpenAI provider checks and changed log routing. Both deployments passed CI.
  Production resolved the four missing passages (2 Chronicles 30:1–12, Daniel 2, Daniel 9:20–27
  and Matthew 21:1–11). The exact preflight found all six. Spatie backed up to
  `do_spaces_backups`. The explicit `enriched.sql.gz` restored into `six86aaca642` with
  704 incumbents unchanged. On that copy the exact audit passed 6/6 and replay created zero
  assets with identical table and file hashes. Only incumbent 689 changed during apply.
- **Live checks.** All 5,538 census rows still matched after transfer. Only the capture time
  and code revision changed in the header. All 420 staged files (844,688,804 bytes) matched
  their hashes. Production had about 30 GiB free. The host copy is under
  `/srv/crockenhill/historic-six-1ce67/assets/`. The container staging directory is disposable.
  Keep the host and local copies. The runtime encryption evidence covers Spaces, not the
  local Docker volume. Allow space for both staging and quarantine plus 8 GB for deployment.
- **Approval and apply.** The deployed config cache contained the signing key and approval
  path. Two separately signed, expiring plans covered identity creation and convergence.
  Both active approvals were removed after use. Six identities were created. The first
  convergence dry run failed because the private parent was root-owned. Creating
  `historic-convergence` as `www:www` mode 0700 resolved it. Commands ran as `www`.
  All six applied with no holds. Output matched the rehearsal. No live replay was performed.
- **Pre-publication audit.** 6/6 passed, 438 files for 438 references, none missing. Zero song videos,
  outstanding jobs or external notifications. All 24 guest requests (slug, dated page,
  audio and API for each sermon) returned 404. This verifies those routes only. Check
  member-visible service details, including readings and songs, separately because the
  live cutoff is 1980-01-01. Existing CDN objects may still be reachable.

**Private evidence.** Operation `historic-a43359aa47de5f5f217fb891ebe3acce` reached
`complete` at closeout. External notifications were disabled during apply. The live pack is
`storage/scratch/production-six-1ce67bd87/live/` (parent directory named for the earlier
storage deployment). Verify `evidence.sha256` there, including the restored dump one level up.
See `manifest.json`, `operation.txt`, `plan.txt`, both signed approvals, `applied.txt`,
`audit.json`, `routes.json`, `ledger.jsonl` and the seven §7.3 reports. The deployed-code
rehearsal is in `storage/scratch/deploy-readiness-20261116-wp58/refresh-20261220/six86aaca642/`.
The manifest SHA-256 is `c0ff029cba21280c48bba698e06c08c4c2131d9825ae80a74f26b137d85d5f27`.
Keep the preparation hash distinct from the applied plan hash in `plan.txt`.

**21 December follow-up.** Formal closeout verified. Private receipts are in
`storage/scratch/production-six-1ce67bd87/closeout-verified/`. The original archive passed
read-back verification including 689. The operator approved these six as cut and confirmed
rights for all six MP3s and the MP4s for 689, 765 and 766. Keep all six transcripts and
the other three videos private. See `readiness/` beside the receipts for the delivery manifest.
**Published and verified 21 December.** The first attempt stopped on the cached import freeze.
All 18 destination hashes matched and guests were denied at both endpoints. The operator
accepted the nine retained private copies under §3.1. After journalled reconciliation the
same signed attempt completed with the approval variable cleared for that process alone.
See `release/receipt.json` beside the closeout evidence. No objects were deleted or replaced.
All six are live. 689's old URL resolves, the evening feed and sitemap contain all six,
and the nine approved files passed origin/CDN hashes, ranges and CDN seek/decode samples.
Both endpoints denied all six transcripts and three withheld videos. Guest service links
require login. Live Chrome check with the operator’s signed-in account passed.
Login returned to 7 January evening and its sermon linked back to the service. Filtering by
2024 and Evening returned exactly the six services. Each linked to the expected sermon and
showed audio, with video listed only for January, July and September. The account had edit
access, so this check did not isolate the ordinary member role. The stale approval setting was
removed after publication on 21 December. Only the app container was recreated on the same
image. The editing guard allowed mutations, 430 preserved files matched after restoration,
the journal and target fingerprint verified and all 34 guest checks passed. The follow-up after
the window closed passed on 22 December (item 4 below).

**Remaining work after the pilot** (separate tasks)

1. **Investigate opening cuts locally. Done 22 December, and widened to every edge:** all 648 finished
   sermons and talks were listened to, 62 have word faults, and the fixes and the one re-cut batch are
   in [video plan §4.9](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md#49-edge-faults-better-sources-and-the-one-re-cut-batch-2026-12-22). The original brief was: select a representative sample of
   recordings with automatic opening trims, including apparently clean ones. Compare source
   and output at normal speed, record how often speech is lost and whether review caught it.
   Use 765 (run 1134, quiet opening) and 767 (run 1157, clipped first mention of Chronicles)
   as examples. Neither triggered boundary review. The operator heard no material problem in
   765 and accepted the repeated reference in 767. Keep both cuts unchanged. Do not infer a
   corpus defect rate from these six or start a bulk re-cut.
2. **Review sermon 703 (3 March 2024).** Check run 1179 and service 1039 against the source
   recording and the proposed morning-to-evening correction under X10. Record the actual
   review decision. The simulated review in the seven-service rehearsal cannot clear 703.
3. **Propose the next production batch.** Refresh the remaining candidates against the
   post-pilot production census. List exact IDs, exclusions and unresolved holds. Apply
   lessons from the opening checks, private media staging and cached approval freeze.
   Require a separate rehearsal and approval for the proposed membership before applying.
   Leave out services waiting for a new run or re-cut in [video plan §4.9](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md#49-edge-faults-better-sources-and-the-one-re-cut-batch-2026-12-22), or they
   would be applied twice. None of the 55 with new sources is among the six already published.
4. **Close observation and lift the deployment hold. Done 22 December.** The window ended at
   22:37:10 UTC and the checks passed at 22:40: 34/34 routes, feeds and sitemap, 36/36 delivery and
   privacy, 18/18 playback, release journal and editing guard. All six sermons are still published.
   The container's full log has no 5xx response and one error, the overdue unpublished-asset
   cleanup, last seen on 21 December at 23:55 and since recovered. Its transcript warnings are the
   35 already known to be missing, none of them among the six. Evidence is in
   `storage/scratch/production-six-1ce67bd87/observation-20261222/`. A deploy deletes the
   container's logs, `historic-import` and `historic-convergence`, so they were saved first,
   with the encrypted release record, to `predeploy-20261222/` there and in
   `/srv/crockenhill/historic-six-1ce67/` on the host. All 420 staged files match the host's
   `assets/`. The first push (`e52ad2ac6`) went live at 23:14 UTC and the same route, delivery and
   privacy checks passed again. As expected, that deploy removed `historic-staging`,
   `historic-import` and `historic-convergence` from the container, and the four historic workers
   wait until staging exists again. **Before the next batch,** make the folders persistent (IR4,
   #1406) and put the saved convergence ledger and evidence back. The second push
   (`9b9dc9cba`) went live at 23:47 UTC and passed the same checks.

#### Earlier readiness findings

**Readiness audit, 20 December 2026 (superseded for the six above).**
This checklist supersedes earlier sequencing and counts. The heading date preserves existing links.
The uncommitted publication and audio changes the audit found are committed as `88d71f591` and
`4dd98cf18` (full suite green, 13,252 tests). No current production manifest, full rehearsal or
release receipt was verified. Reuse prior evidence where inputs and outputs still match.

**Reviewed and amended 20 December (operator).** Pipeline development stopped here (G22, lifted 22 December by G27). The
2003–13 audio archive leaves the definition of done (G21). Review answers may follow the
quarantined apply. Each step now states when it is done.

**20 December follow-up.** Step 1 complete. Continue step 2 on isolated copies. Keep weekly
processing paused. No blanket reprocessing, production apply or release.

Private evidence beside W10 in `storage/scratch/deploy-readiness-20261116-wp58/refresh-20261220/`.
Verify `evidence.sha256`. Use `fresh/` for the current replay. The earlier 553-entry runs were
interrupted and superseded. The 19 December Email manifest adjusts five spring 2022 assignments
and excludes the duplicate filed under 10 April. The current export has **552** entries.

- Production `dc8791bdb` had all migrations applied. The census found 5,538 rows. All 704
  sermons and their asset records were unchanged. Preserve the 381 sermons from 2014–19
  without local date, slot and type matches. See `sermon-inventory.tsv`, `census-delta.json`
  and [pending actions](PROD-ACTIONS-PENDING.md). The four live audits are in
  `production-readonly-audits.txt`. The fifth, against W10’s October bundle on the untouched
  restore, failed as expected because the service was absent. It gives no post-apply assurance.
- Match against the 1,672 active production songs. All 1,621 quarantined clip references
  (369 distinct songs) resolve by key, including local 1162–1169. Local 587 maps to 1207
  with the alias already present. Avoid the October transfer, which removes that alias.
- Both copies received Email then the same 614 OpenLP archives. All were already present on
  the source. The restore imported 614 with zero failures and recovered both sources for
  each of the three incumbent services without changing their IDs. Live IC4 coverage remains zero.
- Of the 41 original cases, 37 match, 10 April is excluded as above, 3 and 17 April differ by
  service slot, and 26 June projects differently from matching evidence (all 2022 mornings).
  See `fresh/original-41.json`. Across the full comparison, hold 25 video and 22 other
  identities for the operator (`fresh/holds.json`). These overlap the original cases.
- The 450 video identities now split into 433 with local plans and 17 recording-only.
  Two further missing destination rows, 20 and 27 March 2022 morning, have local plans.
  Keep them out of recording-only creation. Combined projection conflicts fell from 215 to
  142. This count is separate from evidence differences. None of the 47 completed local
  review sessions intersected the video set.

#### 21 December copy rehearsal

Use `followup/` under the refresh directory above. The 20 December counts describe the
starting copies. No production apply, release or weekly restart was performed.

- Applied the [19 December building-work ruling](SERVICE-REVIEW-BACKLOG-2026-12-09.md)
  using `TransferChurchServiceSource` on a separate restored copy. All eight PM archives
  now belong to morning. Created 20 and 27 March morning only for those transfers.
  The manifest stays unchanged. The eight transferred revision hashes still differ.
  The transfer fingerprint includes the previous service’s database ID. Recomputing in
  memory with only that ID substituted reproduced every original hash (`transfer-proof.jsonl`).
  Keep the eight on hold. Do not rewrite stored hashes or substitute IDs in an import.
- The source and restored copy each failed the lineage audit on ten Email links before
  transfer. The count was unchanged afterwards. See `lineage.tsv` and `*-lineages.txt`.
  These findings concern imported evidence. The untouched production baseline passed.
- The 17 recording-only identities had ten readiness failures and one additional review hold
  (1179). Keep 983, 1114, 1144, 1166, 1171, 1179, 1184, 1196, 1280, 1316 and 1363 with the
  operator. See `readiness.jsonl` for the reasons. Do not create their rows speculatively.
- Before the real window, check each exact Bundle A with
  `historic-import:enrich-scripture-passages`. The first copy apply correctly refused a
  missing passage. The isolated fixture used four cached passage rows from the source
  and passed all six read-only preflights. Live enrichment remains outstanding.

- Six automatic cases passed on the copy (1191, 1175, 1173, 1157, 1152, 1134).
  After scoped reprojection, the exporter verified 420 transfer objects. The bound identity
  command created six service rows. The applies created five sermon rows and enriched 689.
  All six sermons were quarantined. Exact audit passed for each. Replay created zero extra
  assets and preserved database and file hashes after the initial 438 asset writes.
  See `recording-results.json`, `final-state.tsv` and `followup.sha256`.
  **Hold production enrichment.** The dated page and API for sermon 689 returned 200 on
  the baseline and 404 after quarantine. The old slug changed from 301 to 404
  (`visibility.jsonl`). The incumbent MP3 still matched the census. See the later signed recovery proof below.
- **Continuity scope (21 December).** See `continuity/` beside `followup/` for the
  census join, lineage register, reproduction script and checksums. The 450 video slots
  overlap 87 published sermons by date and service. W10 marked 81 for possible enrichment
  and 703 for enrichment with correction. Screen all 82 individually before replacement.
  Retain the four existing holds and leave 719 alone. The other W10 enrichment candidate,
  692, falls outside the video set (run 1189 superseded). These are screening counts.
  Only 689 has a measured public outage on the copy. The bound replacement branch in
  `HistoricMediaGraphPersister` changes the incumbent's disk, paths and publication state
  together. Verify the existing page, redirect, API and playable audio after release.
- All ten Email failures link distinct source keys within the same service. Active revisions
  match across copies for all ten, so evidence parity alone misses these broken links.
  Eight intersect the video set. The exceptions are 27 December 2015 morning and
  7 April 2023 other. None concerns the manual sample. Source service 588 maps to
  destination 481. Destination 588 is 15 March 2026 morning.
- **Operator decision, 21 December.** On 18 August 2024 morning (source service 588,
  run 1142, proposal 10705), Tell Out My Soul (628) was **probably sung, exact position
  unknown**. Both plans include it before the main Luke reading. They disagree on its
  position relative to the earlier reading. The recording starts partway through the
  service. The prayer thanks God for hymn writers without naming the hymn. See
  `question.json`, `order.tsv` and the opening transcript for run 1142.
  Keep the hymn as `planned_only` evidence. Neither observation nor omission is established.
  Do not ask the operator to choose a plan again.
- **Manual replay proved on copies, 21 December.** Leave 10705 pending. Use the
  29 March 2026 morning rehearsal below for step 2. Never infer that an unrecorded
  item happened just because a manual review included it.
- After the drive reconnected, macOS could read HistoricWork while the main Sail container
  could not see its staging directory. The rehearsal used verified copies of the selected
  files at the expected paths. Verify live worker mount visibility before any data pass.

#### 21 December contested review and continuity checks

Use `followup/manual.sha256` and run `verify-manual.py` from that directory. No
production writes or shared pipeline changes. Keep both rehearsal databases isolated.
The test reviewer, cached Scripture passages and rehearsal bundles are copy fixtures.

- Of 142 combined conflicts, 131 had matching plan evidence and projection. Of those,
  39 passed media readiness. None of their existing review bases matched the destination
  or the combined projection. For 36 the destination had no canonical hash. Do not
  transplant decisions by changing hashes. The 25 September 2022 harvest review (1260)
  persisted on the source copy despite a post-commit Redis dispatch failure. The target
  first lacked the synthetic reviewer, then held the differing base. No target sermon.
- **Successful route for run 1011.** In temporary source tables, project Email and OpenLP
  first and require the resulting hash to match destination service 591. Rebuild the
  Livestream revision from the classified sections, then review its proposal. This
  regenerated revision differs from the stored one. The source transaction rolled back
  after export. The original proposal 10750 remains pending. The reader explicitly
  starts at 2 Peter 3:10, correcting the planned start at verse 1.
- **Reject the first variant as a model for content.** The audit and replay passed,
  but including nine plan-only decisions made those items manually confirmed in the
  canonical list. The projector marks every included manual item confirmed. The audit
  checks reproduction of that list. It cannot establish that the events happened.
- **Use `followup/observed/` for the proof.** On a separate restore, the review retained
  nine unverified items as excluded plan-only decisions without final positions. The
  six recorded items alone formed the manual order. Both original source records stayed
  unchanged. Export, binding, passage preflight, quarantined apply (169 assets), exact
  audit and replay (zero new assets, identical table and file hashes) passed. This
  proves a fresh review against aligned plans. Portability of existing reviews with
  different bases remains unproved. Hold those cases, including 1260.
- All 704 incumbent rows matched baseline after that replay. With `CACHE_DRIVER=array`,
  689 returned 301/200/200 on both copies. Earlier probes returned 500 because the
  isolated rate limiter tried Redis. Explicit creation alongside 689 was refused by
  the census binding check. The signed round below supersedes the initial recovery hold. The eight transfer and ten lineage holds still stand.
- Rechecked all eleven recording-only holds. Only 1179 passed readiness and it still
  needs review. Check preacher identity on 983, 1280, 1316 and 1363, section decisions
  on 1166, 1316, 1363 and 1144 (also missing its main sermon), failed runs 1114 and
  1184, the unclassified path on 1196 and Scripture enrichment on 1171.


#### 21 December incumbent recovery

**Operator decision.** Temporary downtime during quarantine is acceptable if access
returns. Keep the existing in-place binding. No parallel public copy is needed.
The single-service proof below clears the shared recovery concern. It does not approve
any of the 82 candidates for production or resolve their individual holds.

- Run 1191, sermon 689. See `recovery/` beside `followup/`. The signed dry run on a
  clone of the audited apply refused release. The operation was still `planned` with
  zero checkpoints. An exact convergence audit and unchanged replay alone cannot
  satisfy `HistoricImportOperationCloseout` or the release command's Complete gate.
- **Release mechanics only.** On disposable clones only, the fixture supplied Complete
  and rebound the target to the clone. Never make those edits in a real operation.
  The first release committed publication before the read-only sitemap write failed.
  Check actual state before retrying. With a writable sitemap directory, the second
  signed batch released just 689 and regenerated its sitemap entry. Use the final
  `second/http.php` probe with the original Vite assets. Earlier probes using the
  empty sitemap directory as web root returned 500 for missing frontend assets.
  The old slug redirected (301), the dated page and API returned 200 and audio
  redirected (302) to the replacement. The local MP3 matched quarantine exactly
  and decoded fully (1080.696 seconds). The old MP3 retained its census hash.
  No live CDN request was made.

**Signed round passed without fixture state (21 December, commit `a1d97749a`).**
See `round689/evidence.list` beside `recovery/`. The isolated database was restored
from a hashed dump of observed_copy. Operation `historic-e71ea18174fb4667be92ec88ab7e0b8f`
used the existing §7.3 video round route. No direct state or fingerprint edits.

1. Prepare a fresh operation with the SHA-256 of the exact round manifest under
   `historic_video` alongside `video_services` (bound A) and `convergence` (B).
   The earlier two-binding operation cannot be retrofitted. Retain the applied plan
   separately from the preparation hash. Verify the target and release identifier.
2. For 1191 the apply created 89 assets. All 86 bundle digests were present.
   Exact audit passed and replay created zero assets with matching table and file
   hashes. Release dry-run correctly refused Planned. Build the seven reports from
   the actual round, check membership against both bundles and destination rows,
   and retain the backup receipt. The verifier trusts the signed reports for
   membership. Review them before signing. The scratch scripts are copy-specific.
3. `historic-import:complete-video-round-closeout` rejected a corrupted signature,
   accepted the signed cover and accepted an unchanged repeat. The journal recorded
   one completion. The same signed release dry-run now passed. This uses the round
   gate, separate from the one-shot checkpoint route. Use real operator review,
   backup evidence and separately authorised exact release membership in production.
4. A deliberate read-only sitemap failure occurred after publication. Check journal
   and public state first. With a writable sitemap directory the identical signed
   `historic-import:release-batch` retry completed. Two attempts, one sermon release,
   one sitemap entry. All four routes changed from 404 to 301/200/200/302 (old slug,
   dated page, API, audio). The locally HTTP-served MP3 matched quarantine and decoded
   fully. Original bytes and all 703 other incumbent rows matched baseline.
   This proves one uncorrected replacement on local storage. Live CDN delivery,
   corrected 703 and multi-service batches remain unproved.

**Corrected incumbent 703 passed the same signed round (21 December, after `e659dc8a1`).**
See `round703/evidence.list` (58 hashes) beside `round689/`. Run 1179, service 1039,
bound to 703 under [X10](HISTORIC-IMPORT-DECISIONS-2026-09-03.md) with
`corrections: {"service":"evening"}`. Operation `historic-4fd0adfb1b63376d02798517c82a916c`.

1. Review on `fresh_source`, rolled back after export. Confirming section 2365's only
   flag (`structure_low_confidence`) left the active livestream revision and its single
   assertion unchanged. `ReviewChurchServiceEvidence` with no proposal ids (the five on
   1039 are all stale) and that assertion as one included observed item produced one
   final item and cleared the service flag. B maps the decision to that assertion and
   carries the rehearsal reviewer hash. The operator's "one sermon with the reading
   included" answer covers this rehearsal only.
2. All 40 bound assets staged with matching hashes. Scripture preflight: one passage,
   already present. The destination was restored from `round689/backup.sql.gz` (704
   incumbents matched baseline, no 3 March evening service) and re-dumped as this round's
   backup receipt.
3. Apply created 43 assets; exact audit passed; replay created zero with matching table
   and file hashes. Release refused Planned. A corrupted cover was refused; the signed
   cover completed closeout and an unchanged repeat was accepted. Release with a writable
   sitemap path succeeded in one attempt.
4. 703 kept title, slug, preacher, reference and date; service became evening, with the
   morning row and original MP3 hash in `media_replacement_history`. 702 and the other 703
   incumbents matched baseline. Old slug 301 to `/christ/talks/2024/03/persistant-prayer`,
   dated page and API 200, audio 302; served MP3 matched quarantine; one sitemap entry.
   703 moved to the evening feed and listing; 702 stays in morning.
5. Remaining: 703's four routes return 404 between apply and release (accepted downtime).
   Empty summary and points were filled from the local run; the local title was not
   applied. The converged service reads `review_state=not_reviewed` with Manual
   finalisation, as Palm's 591 did. Production still needs real review, live CDN
   delivery and exact batch approval. The multi-service round below supersedes this hold.

**Seven-service signed round passed (21 December, after `519f4261e`).** See
`roundmulti/evidence.list` (62 hashes) beside `round703/`. Operation
`historic-8ad8fb04f44cfe7d2bca7f4f2d66b4ce`, one A and one B bundle, one cover, one release batch.
Members: creates 1134, 1152, 1157, 1173 and 1175 (sermons 766–770), replacement 1191 (689) and
corrected 1179 (703, evening). 1011 was left out. Its review shadows the source tables with
temporary tables for the whole session, which would hide the other services' evidence from a
combined export. Combining a plan-bearing review with others remains unproved.

1. All seven share source batch `d25d2085…`. One rolled-back transaction on `fresh_source` re-ran
   the 703 review, exported A, bound it and exported B. Six services are byte-identical to their
   single-service bound exports. 1179 differs only in the review timestamp. Only 1179 carries a
   reviewer hash.
2. All 460 bound assets staged with matching hashes. The restore lacked four passages; they were
   copied from `fresh_source` as a stand-in for the provider fetch. Production must fetch them
   with `--apply` before the window. The destination was restored from `round689/backup.sql.gz`:
   704 incumbents matched baseline, none of the seven identities was present.
3. Apply reported seven services applied, 481 assets (each the bound count plus three). The exact
   audit passed 7 of 7; replay created none, with identical table and file hashes. Release refused
   Planned. Seven reports and the cover carry seven completed items and no residue. A corrupted
   cover was refused; the signed cover and an unchanged repeat were accepted.
4. **Partial failure:** a read-only sitemap failed after publication. All seven were already
   published, never a subset. The journal had seven `sermon_released` and no completion. The
   identical signed retry completed: two `release_batch_started`, still seven releases, one
   completion, one sitemap entry per sermon.
5. All seven return 301/200/200/302. Served MP3s match quarantine and decode without error;
   both original MP3s keep their census hashes. Only 689 and 703 changed among incumbents; both
   kept slug, title, reference, preacher and date with replacement history. 702 stays morning;
   all seven are in the evening feed and listing. Media moved to
   `/Volumes/Staging/HistoricWork/roundmulti-offload-20261221` after hash checks.
6. Membership was rebuilt by script, as in the earlier rounds.
   `historic-import:report-video-round-membership` expects a dispatch import plan, not a
   convergence transfer, so it was not used. Live CDN delivery and exact production batch approval
   remain open.

**All three signed rounds rerun under X16 (21 December, commit `56d100df0`).** See
`roundmultix16/`, `round703x16/` and `round689x16/` (`evidence.list` in each, 64, 59 and 60
hashes). Each used a fresh operation, a new signing key and the same restore point
(`round689/backup.sql.gz`), and followed its original route.

1. **Seven services** (`historic-810a8244…`). The first attempt filled the internal disk during
   release and killed the isolated MySQL; that copy was discarded (`broken-diskfull-20261221/`)
   and the round rerun from the restore. Apply output was identical to `roundmulti`, the audit
   passed 7 of 7, and the replay created no assets. The deliberate sitemap failure again
   left all seven published before the signed retry completed. Served MP3s and feeds were identical
   to `roundmulti`. The post-release check differed only in the new `replaced_from_local: []` in
   689's and 703's replacement history. Both are hand-entered rows, so X16 replaced nothing.
2. **Corrected 703** (`historic-069e2f41…`). The bundles differ from `round703` only in the
   review's timestamp and id. It created 43 assets, passed the audit, created none on replay,
   released in one attempt, and served the same MP3 bytes. The feeds were identical.
3. **689** (`historic-6c16c44d…`). Bundle A and the bound bundle are byte-identical to the
   originals, and B has identical content. It created 89 assets, passed the audit and created
   none on replay. The interrupted release and the identical signed retry gave the same
   seven-event journal as before, with one sermon release. The served MP3 and binding hash
   matched the original, and the other 703 incumbents matched the baseline.

Media for all three is on `/Volumes/Staging/HistoricWork/*x16-offload-20261221`, hash-checked
(502, 46 and 92 files). Live CDN delivery and exact production batch approval remain open.

#### 21 December screening of the 82 enrichment candidates

Read-only, on the main local database and the 20 December census. See `screen82/` beside
`continuity/` (`outcome.tsv`, `screen.jsonl`, `screen.sha256`). Candidates: the 81 W10 enrich
candidates in the video set, plus 703 screened against run 1179 under X10.

- **Service and date.** Each local main sermon sits in the production row's slot with the same
  content type. The binding keeps production's title, reference, series and preacher, but that
  says nothing about which value is right; it depends on how the production row was made. The
  46 rows from 2022–24 were typed in at the time (`source_type manual`, created within days of
  the service). The five preacher differences there are local "Visiting Speaker" placeholders,
  and the ten reference differences are verse ranges either way. The 36 rows from 2025–26 came
  from the earlier pipeline (livestream or video upload, all created before speaker profiles
  existed on 18 February 2026). Their title, summary and points all differ, and 14 references
  differ, several of them old-extractor shapes (Romans 5:1, 2 Peter 1:2, Genesis 42:38, Luke
  1:1-80). Keeping production there would pair new media with older-pipeline text; X16 now
  takes the local text for these rows. 727 is a judgement: the reading was 2 Chronicles 1 and
  the sermon expounds Colossians 2:2-3; X10 keeps the website's, by correction. 748 names
  different preachers; attribution is left to the speaker-ID plan. No production row fits the other service that day
  better, apart from the known 703 correction. 680's production MP3 is named `-pm` in the morning
  slot; its title and reference match the local morning recording, which has no evening run.
- **Asset hashes.** Every production file present on the census is hashed: 82 audio, 35 video,
  33 thumbnails, 5 transcripts (31 transcripts are the known missing ones). No two candidates
  share a production or local audio hash, and no local cut equals its production MP3. All 82
  local cuts exist on `historic_quarantine` (read from the host because the main container
  does not mount the drive).
- **Review base.** All 82 are `not_reviewed` with no review session. Source and destination
  revisions and evidence hashes match for all 82. 22 are among the 142 combined conflicts and
  25 have one pending merge proposal, so neither can carry a decision by base.
- **Fields filled.** Under P7 as screened: 45 gain summary and points, one gains summary. The
  other 36 are the pipeline-made rows from 2025–26, whose summary, points and media came from the
  earlier pipeline. **Decided (X16):** a bound replacement of a pipeline-made row takes the local
  title, reference, series, summary, meta description, points and (unless a placeholder)
  preacher; hand-entered rows keep P7. Built and tested in `HistoricMediaGraphPersister`, which
  changes the code revision, so the signed rehearsals above had to be rerun before production
  (done 21 December at `56d100df0`; see "All three signed rounds rerun under X16").
- **Outcome.** 27 clear for batch (604, 605, 670, 671, 672, 674, 676, 679, 687, 689, 691, 695,
  702, 703, 707, 709, 713, 714, 730, 733, 735, 737, 741, 743, 744, 747, 750). The pipeline-made
  rows among them wait for IR1 and IR2 in the import review below. Ten need a fresh
  review by the 1011 route first (677, 688, 693, 694, 698, 699, 700, 710, 752, 755). Seven are
  held on failed runs (696, 697, 705, 727, 751, 758, 762). 38 are refused by the export guards in
  `HistoricProcessingResultInventory`: 22 unresolved preacher identity, 14 unclassified `path`
  field, two section outside the run, and six of them also an unsettled section decision. These
  are mechanism refusals, not per-sermon rulings. **Ruled (X17):** 745 is published as
  partial, and 680 stays morning (the evening was a carol service; only the file name is wrong).
  727's entry corrects the title and reference back to the website's, which X16 would
  otherwise replace. The four ruled entries are in `screen82/ruled-entries.json`.

#### 21 December import review: findings and plan

Claude's critical review of `48a815c06..86aaca642`, everything since Codex's
[23 November review](AUDIO-ONLY-SERVICE-RUNS-2026-11-17.md#15-second-implementation-review-2026-11-23),
with a closer second pass over `dc8791bdb..86aaca642`. Probes ran in a disposable container.
Production, its `.env`, the media and `storage/scratch` were not seen, so statements about them
come from these documents or the operator.

**Since this review.** The first batch was published later on 21 December (see
[the production apply](#21-december-2026--first-production-video-apply)). The review below is as written before that.

**Verdict.** The first batch (six 2024 evening services: 689 replaced, five created) needs no code
change. It can go ahead once [production action 12](PROD-ACTIONS-PENDING.md#12-prepare-the-container-for-the-first-historic-batch)
is done. Batches that replace a pipeline-made row, and the bulk rounds, are not ready.

**What held up.** All three 23 November blockers are fixed and tested. Approvals are bound to the
operation, target, release, corpus, plan and expiry, and the plan is rechecked under lock.
Visitors get a 404 for quarantined media. The previous release has the same quarantine mount and
no migration lies between them.

| ID | Finding | Basis | Holds up | Work |
|---|---|---|---|---|
| IR1 | **X16 can lose good text.** A title, preacher and series corrected in the admin form were overwritten: the form marks only a changed reference as curated, and X16 ignores `preacher_source = manual`. An empty local reference, series, summary, description or points also blanks a filled production value. The old values stay in the replacement history, but the exact audit passes. | Reproduced | Any pipeline-made row: 36 candidates, including at least nine of the 27 clear for batch (730, 733, 735, 737, 741, 743, 744, 747, 750) | C |
| IR2 | **X16 has not been rehearsed on a row it changes.** The three signed rounds replaced only hand-entered rows, so `replaced_from_local` was empty. | Records above | As IR1 | C |
| IR3 | **Production has no room for the bulk rounds.** Quarantine was measured at about 0.70 GiB a service on 4 September, so about 290 GiB for 414 services. Production had 25 GiB free on 20 December, and uploads are refused below 20 GiB by default. Release keeps the quarantine copy. Neither apply nor release checks free space. | Records and code | Bulk rounds. After about seven services it could also block weekly uploads | D |
| IR4 | **Import folders are neither persistent nor writable by `www`.** Only `historic-quarantine` is mounted. The default staging folder, the convergence ledger and the closeout evidence sit in the container layer, which the next release deletes. `storage/app/private` belongs to root. As `www`, even the dry run fails to create the ledger. As root, the site cannot read the quarantined media, so admin previews return 404. | Reproduced | Every round | A, B |
| IR5 | **The approval path is ignored when configuration is cached**, and every release caches it. `HISTORIC_IMPORT_PRODUCTION_APPROVAL` passed to `exec` reads back as null. When it does work, it freezes only that process, not the website or Horizon, and any command it does not authorise, such as the release, cannot save sermons. | Null value reproduced, rest from code | Every round | A |
| IR6 | **A release between preparing an operation and publishing it strands the batch.** Publication requires the exact release, migrations and `CHURCH_SERVICES_PUBLIC_FROM` the operation was prepared with. Every push to `master` deploys, documentation included. A quarantined incumbent such as 689 would stay offline. | Code | Every round | A, B |
| IR7 | **Production logs do not outlast a release.** Since `86aaca642` they go to Docker, and each release replaces the container. Log lines from scheduled commands go nowhere. `exec` output is not captured. | Scheduled loss reproduced | §7.1's log precondition | A, B |
| IR8 | **Two gates accept weak evidence.** `backup_receipt` passes any non-blank text. Runtime evidence checks the sermon disk but not the quarantine mount. It also never checks `service_structure.transcription_service`, the provider for weekly full-service transcription, which defaults to `mock`. | Code | Every round. The provider matters only to step 7 | A, B |
| IR9 | **A sitemap failure reports a failed release after the sermons are public.** | Rehearsed above (689) | Nothing: the same signed release can be retried | A, B |
| IR10 | **Automatic rules were judged on the services that prompted them.** The projection policy went from 10 to 26 on 18–19 December against the same 891 services. T13's word limit was set after seeing its cases, and T14 rests on ten answers. | Records | Bulk rounds | D |
| IR11 | **The six-hourly clean-up may delete quarantined clips.** `media:cleanup-unpublished-section-assets` removes media of rejected sections extracted over 48 hours ago, and an imported section keeps its original extraction time. The audit would then find files missing. Blocking ingress stops it. | Read, not run | Rounds with rejected sections that carry media | A, B |
| IR12 | **Some communion lines read as unidentified songs**, such as "Communion – 1 Corinthians 11:23-26" and "Communion 10.30" entered as custom items. They raise a false question and fail safe. | Reproduced | Nothing | Not planned. G22 no longer prevents a fix (G27) |

**A. Before the first batch (operator, no deploy).** Published 21 December. The container's files were
saved and the hold lifted on 22 December (§0.4 above).

- [x] Work through production action 12, which covers IR4–IR9 and IR11 by hand.
  *Done when* the six are published, 689's old link, page, API and audio respond, and the ledger
  and closeout evidence are stored outside the container.

**B. One release after the first batch is published.** Land it with C's code, so that evidence
bound to `CodeRevision` is proved again only once. This is import tooling and operations, not a
pipeline change. Start each item with a failing test.

**Built, merged with C (#1438, #1439) and live since 23 December.** The operator's steps are in
[action 12](PROD-ACTIONS-PENDING.md#once-with-the-release-that-carries-1406).

- [ ] Mount one private volume at `storage/app/private`, owned by `www`, and keep quarantine's own
  volume inside it (IR4). *Done when* `ProductionStoragePersistenceTest` covers it (it does), and files
  written there by `www` survive a container replacement (to be shown on the host).
- [ ] Keep production logs through releases: [AM3](ARCHITECTURAL-MAINTAINABILITY-DELIVERY-2026-08-12.md#am3--bounded-production-logs)
  (IR7). Built; still to be shown on the host.
- [x] Add a release hold: [deployment plan D1](DEPLOYMENT-IMPROVEMENTS-2026-12-15.md#d1--prevent-stale-releases) (IR6).
- [x] Refuse an apply when the batch would leave less than the upload floor free (IR3). Check that
  the sitemap can be written before publishing (IR9). Make the clean-up skip the quarantine disk (IR11).
- [x] Require `backup_receipt` to name the dump, its SHA-256 and the date of its test restore. Have
  runtime evidence write to and read from the quarantine mount as `www`, and check
  `service_structure.transcription_service` (IR8). Approvals and runtime evidence made before this
  release are refused after it, so prepare them again. Round covers signed before it stay valid as
  records.

**C. Before replacing any pipeline-made row (IR1, IR2).** IR1 is data loss.

- [x] Settle the X16 amendment. Agreed 21 December as X18 in the
  [register](HISTORIC-IMPORT-DECISIONS-2026-09-03.md).
- [x] Build X18 in `HistoricMediaGraphPersister::boundReplacementAttributes`, starting from the two
  reproduced cases as failing tests. Make the exact audit refuse a filled field that becomes blank.
  Mark a title changed in the admin form as curated, as X14 does for references. Built 23 December
  (`cf8effe9f`, `538198057`), merged and live the same day (#1438):
  - A blank local value leaves production's. The passage and filters stay or go with the reference,
    and the profile, source and confidence with the preacher.
  - The audit compares each replaced row with the one stored in its replacement history
    (`ProductionSermonBinding::blankedFields`). It names each emptied field, and fails when that
    history is missing, repeated or incomplete. It reads the live row, so a field an editor
    empties on purpose after the replacement also fails.
  - Only titles changed in the form from that release on are marked. **A title corrected earlier is
    still replaced unless its binding carries a correction**, so the list and the rehearsal below
    are still owed before any pipeline-made row is replaced.
  - A series the website already has is kept, and changes only by a correction (X20).
- [x] Give the same protection to a retired weekly run's published sermon, which a release replaces
  by another route (`RetiredRunReplacement`). Agreed and built 23 December as X19, on the same branch.
- [ ] List production, local and resulting values for all 36 rows. Flag possible hand edits:
  `preacher_source = manual`, which the admin form sets on save, or a "Sermon updated by admin" line
  in the old `storage/logs/laravel.log` (only logged since April 2026). The operator marks what to
  keep, and those values enter the binding as corrections, as 727's did. **Listed and answered
  23 December** (X20): 10 of the 36 rows need corrections. Still to do: enter them in the binding, as
  [action 12](PROD-ACTIONS-PENDING.md#for-a-batch-that-replaces-a-pipeline-made-sermon) says.
- [ ] Rehearse a signed round with at least one pipeline-made row and one such correction.
  *Done when* apply, audit, replay and release pass on the release revision, and the row's
  text matches the agreed list.
  **Rehearsed on made-up rows 25 December**, now a test:
  `HistoricAudioReleaseRehearsalTest::a_signed_round_leaves_every_pipeline_made_row_with_the_agreed_text`. It puts four
  rows (corrected, partly blank locally, preacher set by hand, series kept) through the real commands, signed
  approvals, audit, replay, closeout and release. It found no fault in the import. Still owed: the same round on the
  restored database, with real rows and the agreed corrections.

**D. Before the bulk rounds.**

- [ ] Measure the first batch's real size, settle where quarantine and staging live (§10), and size
  each round from that measurement (IR3).
- [ ] Hand-check a random sample of automatically settled services under the
  [audit §7](HISTORIC-VIDEO-POST-ROUND-AUDIT-2026-10-22.md) population row (IR10).
- [ ] Finish what steps 5 and 6 already own: production originals archived (action 8), the hymn
  route (IC6), and the 38 candidates that the export guards refuse.

**Not findings.** Quarantine has one copy by ruling (C2). The operator accepted 689's downtime on
21 December. `converge-historic-service` reports success with services held by design (IC2), so
read its "applied" and "held" lines.

#### Completed and reusable

- The source selection and August Email/OpenLP settlement stand (§0.1). W10 on 2–3 December
  refreshed the production census, restored a dump and inventoried 704 sermons. The export
  included 804 hashed assets and 35 missing transcript paths. See
  `storage/scratch/deploy-readiness-20261116-wp58/w10-20261202/report.md`.
- The isolated copies took 553 approved Email entries and 614 OpenLP archives. Both sampled
  services passed quarantined apply, exact audit and replay under projection policy 7.
  December 3 evening created 49 quarantine assets and October 29 morning created 43 after
  an alias correction. Both samples used automatic finalisation. The contested manual path
  still needs proof. See [video §4.1f, W10](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md).
- The final video dispatch is closed. All 34 subsequent recut runs completed locally.
  Across all non-null historic operation IDs, local publication state was quarantined for
  all 652 Sermon rows (including talks) and 1,621 SongVideo rows. These are database counts,
  not distinct accepted outputs or a file integrity check.

#### Remaining work in dependency order

1. [x] **Refresh production facts.** Compare the live revision, migrations, effective configuration,
   workers and queues with [pending production actions](PROD-ACTIONS-PENDING.md). The 17 December
   deployment supersedes the W10 image. Refresh the read-only `historic-import:production-census`,
   song catalogue and isolated restore. Run `audit:sermon-assets`, `audit:section-assets`,
   `audit:service-evidence-coverage`, `service-tracking:audit-convergence` and
   `service-tracking:audit-source-revision-lineages`. Compare with W10. Account for
   production-only sermons, especially 2014–19, and weekly services. Recheck IC4 coverage and
   obtain missing authoritative sources. Preserve richer incumbent metadata and media.
   *Done when* a dated census and the five audit outputs sit beside W10's, with every
   difference from W10 listed.
2. [ ] **Make the source evidence agree on copies.** W10 found 41 of 450 differing evidence sets,
   each with a catalogue difference. Check canonical keys, the song 587 alias “What a Faithful God
   Have I”, local additions 1162–1169 and subsequent changes. All eight rows exist locally.
   Rehearse Email then OpenLP with identical approved inputs and catalogue on both sides.
   Compare active revision hashes by identity before recording decisions. Explain or hold every
   remaining difference. Recount the earlier 434 planned and 16 recording-only services and
   215 pre-alias conflicts. Create only genuinely missing recording-only rows via bound Bundle A.
   Prove a conflicting review survives export, apply, exact audit and unchanged replay.
   This is on the critical path: clips bind local song IDs and an OpenLP merge re-binds nothing.
   *Done when* each of the 41 is fixed, explained or held, and a rehearsal on matching
   catalogues shows no unexplained difference.
3. [x] **Deferred: the 2003–13 audio archive is not part of this import (G21).** It was never
   dispatched on the main checkout: the database has five historic operations, all video, and
   `storage/scratch/audio-only-20261118/stage-d/` holds only the 40-service held-out selection
   (`held-out.json`, `select.py`, `select.out`). Stage C ran in the canary clone only. The shared
   code it changed is committed and tested, so weekly processing has it either way. When the
   archive runs, it is its own operation on the then-current revision, held-out set first,
   under the [audio plan](AUDIO-ONLY-SERVICE-RUNS-2026-11-17.md) §15.3 and G20.
4. [ ] **Settle membership and quality.** Use the [review recount](SERVICE-REVIEW-BACKLOG-2026-12-09.md)
   and video §§4.3–4.8. Reconcile stopped runs, exclusions, superseded attempts, service merges
   and approval holds against exact membership. Use existing workbench decisions and named
   repairs only. Verify R15, current output generations with hashes, custody, thumbnails,
   speaker and editorial checks, song acceptance and the [audit §7 ledger](HISTORIC-VIDEO-POST-ROUND-AUDIT-2026-10-22.md).
   Record accepted and held outputs with reasons by era. The review target alone cannot admit
   a batch. **Answering may finish after the quarantined apply (step 6)**: quarantine keeps apply
   and release separate, so only release waits on it. Keep this order by default, but do not let
   unanswered sections hold up steps 5–6. **Time the answering sessions** (questions, minutes per
   service): it is the best available measure of weekly review effort.
   *Done when* every member run and section is accepted or held with a reason, by era.
5. [ ] **Rehearse the exact destination changes.** Rebuild create/enrich/leave/hold bindings.
   W10 listed 365 creates, 82 enrich candidates, correction 703, 63 unchanged and holds
   718/720/726/764 in the video era. Recheck disputed voices and aliases before binding.
   Archive production originals before replacing public cuts (production action 8).
   Exercise backup recovery, quarantine apply, exact audit and no-op replay on the restored
   copy with the final manifests. Regenerate the hymn reconciliation on that converged copy.
   *Done when* apply, exact audit and no-op replay pass on the restored copy with the final
   manifests.
6. [ ] **Apply under §7, then decide release under §8.** The import review above sets what each
   kind of batch waits for: first batch A, pipeline-made rows C, bulk rounds D.
   With approved manifests, RG-B checks
   and a fresh backup per round, apply Email/OpenLP first, then media quarantined by era, then
   the hymn lane once IC6 is satisfied. Audit each round before proceeding. Release only accepted
   outputs: verify audience controls, sign each exact release batch separately, observe destination
   playback and access, and explicitly hold every unreleased remainder, including outputs whose
   review is still open. Record evidence and outstanding exceptions.
   *Done when* every round is applied and audited and every era is released or held.
7. [ ] **Prove weekly take-over** ([#1409](https://github.com/GarethClarridge/crockenhill/issues/1409)). Preserve originals from 30 August 2026 onward (those found are
   on Sonnics, with some services missing, [#1468](https://github.com/GarethClarridge/crockenhill/issues/1468); five were tried on 25 December, R24). Resolve
   production actions 3, 4, 9 and 10 using action 9 for the current voice setup, including wrong recordings before
   voice enrolment, and measuring the naming before it is switched on (G32). Verify actual provider, model
   migration and worker capacity (video §4.2, R21). **Check memory on the production server:**
   the denoiser peaked at 1,016 MiB RSS (container 1,234 MiB) on a 2,580 s part in the audio
   canary (audio plan §15.5, part 2b), and the server has 1,968 MiB and one CPU; PHP's
   `memory_limit` does not cover it. After historic disposition, run the W17
   production canary through ordinary upload, check completeness, errors, cost and review
   effort, then resume weekly and process the backlog oldest first. Complete IC8 only after
   confirming the retained single-run repair and recovery routes.
   **Built 25 December, G30.** Verify the shared run protections ([#1504](https://github.com/GarethClarridge/crockenhill/issues/1504)), and clips for a service with no sermon ([#1505](https://github.com/GarethClarridge/crockenhill/issues/1505)).
   *Done when* the canary passes and the weekly backlog is processed.

#### Decisions, software and deferrals

- **No pipeline freeze (G27, 22 December).** G22 is lifted entirely. Every pipeline change still
  gives `CodeRevision` a new value and voids evidence bound to the old one, so make changes before
  a batch is dispatched, never while it runs.
- **Operator decisions** cover contested identities, unavailable evidence, consequential content
  and publication questions and exact release batches. Existing audience rulings stand. A held
  item needs an explicit disposition and owner.
- **Known implementation gap** remains IC6/F60. The importer consumes the date-only XLSX.
  Verify or build and test a bound route for known-service JSON rows before hymn apply.
  Catalogue parity and manual replay are outstanding proofs. Diagnose a reproducible failure
  before commissioning further pipeline changes.
- **Defer** general song-edge tuning, further detached-talk matching and optional workflow
  improvements. Legacy transcript enrichment follows take-over (§6). The 2003–13 audio archive
  is deferred (step 3, G21). Keep the deferred second master copy and cleanup restrictions
  visible under video §4.6.

**Done** means the last production round is audited, every era released or explicitly held
and the production weekly canary passed. The 2003–13 audio archive is not part of it. A clean
local queue is insufficient.

## 1. Goal and value

Backfill the website from the historic content — emailed orders of service, OpenLP archives,
livestream/sermon recordings, and the hymn workbook — so that production reaches the durable state
each service would have if its sources had arrived through the current application at the time.
Members gain the authenticated service history linking talks, songs and Scripture under G10/G11;
visitors retain access to eligible public sermons. Song usage history extends to 2004; historic
sermons gain the current pipeline's transcripts, sections and media.

Two standing requirements shape everything here:

1. **Minimal manual review.** Residual human work is a designed quantity: cross-source
   corroboration and automatic finalisation do the clearing; the operator handles genuine
   ambiguity, era release decisions and spot-checks. Repeated refinement rounds are expected and
   cheap; per-item human adjudication at corpus scale is a design failure.
   **Strengthened 2026-11-06 (G7/Q15):** explicitly minimise manual review, measuring operator
   questions/time alongside substantive omissions, contamination and usable talk/song outputs.
   G8 now requires full corpus comparison with justified repeated stages and reuse of valid
   evidence; refinement rounds are bounded by their purpose and the audit's stopping rule.
2. **Bulk is the weekly path.** Historic processing runs the same code as weekly processing —
   `UnifiedMediaProcessor`, `OosEmailParserService`/`InboundEmailImportService`,
   `ImportChurchServiceFromOpenLp`, `ChurchServiceProjector`, the proposal/review inbox. Every
   parser, projector or review improvement made for the import must land on the shared path, and
   single-use machinery is kept to the promotion/transport layer and retired at closeout (§11).

## 2. Decision record

### 2.1 REV-D1 — incremental convergence replaces the one-shot operation

Production apply is a repeatable, per-service, idempotent convergence round behind the
quarantine/release seam — not a windowed atomic operation. Rounds run as lanes mature; a defective
round is fixed forward per service (or superseded) rather than rolled back wholesale; completeness
is a report driven to 100% across rounds, not a precondition. Retired with the operation model, as
*gates*: the ingress freeze, deploy/config freeze, window budgets and split thresholds, the exact
whole-operation closeout, the provably no-op second import, timed restore/RPO/RTO drills, and
forced-crash recovery proofs. Retained: everything in §3.2.

### 2.2 REV-D2 — held email extractions import as flagged evidence

The unattended boundary has three tiers:

- **Existence widens.** A parsed plan whose *identity* (date + service slot) is corroborated by the
  approved curation manifest imports as source evidence regardless of content confidence, flagged
  for review instead of being held outside the service graph. Identity failures (the
  manifest-corroboration gate, which caught 8 of 8 date errors with zero false passes — do not
  weaken it) and known-bad extractions (`InvalidExtraction` for *content* reasons) still hold.
- **Unattended finalisation does not widen.** Automatic finalisation still requires the existing
  bar — confidence ≥ 0.90 with two-attempt consensus — or cross-source agreement established by
  convergence. Widening beyond that waits on the item-level ground truth (IC3) exactly as HIR-D8
  requires. Adjudication still never sets `consensus` (HIR-D6).
- **Unattended publication stays zero.** Release is a signed operator act; a service carrying
  unreviewed, unfinalised email evidence is not release-eligible.

This is the recorded maintainer decision that HIR-D6/HIR-D7's "Axis B" (never change what imports
unattended without one) requires, taken 2026-08-14 at evidence level only.

### 2.3 REV-D3 — staging rehearsal and backups replace the infrastructure rehearsal

Gating evidence per lane is: a clean staging rehearsal on `crockenhill_rehearsal` with its audit
report; a verified pre-round production database backup; the landed create-only object path; and
the post-round audit report. The archived HIR8 §14 rehearsal steps 1, 2, 4 and 6–11 (production-
shaped deploy, acquisition host custody v2, freeze-window webhook, disposable restore targets,
interleaved release attempts, timed rollback repetition) stop gating. All landed HIR0–HIR7 code is
kept and in service.

### 2.4 REV-D4 — video is sequenced after the email lane settles

Maintainer's call, against the review's recommendation to parallelise; do not re-propose
parallelism. The email lane **settles** when: (a) IC1 is implemented and a staging round shows
holds reduced to the identity/content-invalid residue; (b) the genuinely-manual adjudications
measured by the first semantic RG-A are done; and (c) IC3's ground truth exists. That state triggers
IC5. The earlier "~14" figure is a superseded legacy-v12 estimate, not a release condition.

**Operational reading amended 2026-08-25:** IC1 and IC3 are done, the current Email/OpenLP manifests
reconcile on a clean rehearsal, all 20 accepted holds are operator-approved, and every remaining
invalid/proposal is enumerated. The REV-D4 trigger is therefore **met**. It is a source-lane
settlement trigger, not the final §9 convergence gate: requiring that gate to pass before IC5 would
make video wait for the video evidence needed to clear 223 uncorroborated services. The gate remains
red truthfully until that evidence arrives. Do not force evidence-dependent classes into the
terminal `automated` or `irreducible` statuses; inspect and automate only repeated classes with a
credible shared weekly-path improvement, then re-census after IC5.

### 2.5 HIR-D8 — cross-source corroboration may finalise unattended

**Binding decisions, consolidated 2026-10-29; no policy change.**

- **08-19:** independent cross-source corroboration may replace the 0.90 model-confidence
  threshold for unattended finalisation only for the dimension proved. OpenLP proves planned
  song membership/count/order; the hymn workbook proves actual membership, never count/order.
  Source absence is neutral; disagreement routes the affected dimension to review. Identity/date
  manifest gates and the existing confidence-plus-consensus route for uncorroborated dimensions
  remain. Adjudication never manufactures `consensus`; finalisation never authorises publication.
- **08-24/25:** a complete livestream can corroborate all three song dimensions. For historic
  video, only manifest grade `full` qualifies; `short_partial`, `fragmented`, `unknown` and missing
  grades stay neutral. Grade propagation through importer metadata and source provenance was
  completed 08-25; the old description of it being absent is superseded. This historic qualification
  does not change ordinary weekly behaviour. `full` is a recorded grade, not proof that every
  planned song was actually recorded: acceptance and performed/planned reconciliation still apply.
- **08-25:** retain membership, count and order verdicts for diagnosis, but report unique
  proposals/services as review load. Dimension totals overlap; they are not three independent
  failures or three operator decisions.
- **08-21:** resolve historic song identity in `ChurchServiceAssertionNormalizer`, not merely at
  comparison time. Strong identity must repair projection grouping as well as corroboration;
  loosening comparison alone could clear review on duplicated/mis-paired items.
- **Accepted consequences:** catalogue changes are versioned reprojection events under
  `policyVersion`, changing assertions/projection hashes and invalidating affected approvals and
  portable bundles. Invariant 4 (§3.2) explicitly permits this derivation while retaining source
  provenance. Some sources helped build the catalogue, so key-resolved agreement is partially
  circular: accuracy reporting must distinguish it from literal-title independent agreement.

The diagnostic replays, corrected interpretations and evidence supporting these decisions are in
[the programme evidence snapshot §2.5](../archived-plans/HISTORIC-PROGRAMME-EXECUTION-RECORD-THROUGH-2026-10-29.md#25-hir-d8--cross-source-corroboration-may-finalise-unattended).
The withdrawn “29 automatically converged” claim and intermediate “decision stays open” text are
historical, not competing policy. IC3 owns the final current-corpus convergence certificate.

### 2.6 Carried and lapsed prior decisions

FR-D1–FR-D10, HIR-D1–HIR-D7 and the archived §5 decision table remain binding wherever their
object survives — notably FR-D2 (release via signed `historic-import:release-batch`, never as an
import side effect), FR-D4 (accuracy floors: precision ≥ 0.98 stops a batch, recall ≥ 0.85 routes
to review, identity/hash/supersession/visibility at 100%), FR-D8 (source custody duration and
return of the drive), FR-D9 (fail-closed manifest adjudication with written reasons), D10
(one-person project; no multi-human control, ever — also recorded in `AGENTS.md`), HIR-D1
(Spaces semantics: conditional create honoured, conditional delete ignored → never delete by
path), and HIR-D5/D6/D7 (investment discipline and Axis B, now amended by REV-D2). Decisions whose
object was the one-shot operation — the 480-minute ingress window, checkpoint window splits,
freeze/approval protection (FR-D5/D6/D7 in part) — **lapse with the machinery rather than being
relitigated**. HIR-D8 is decided and its projector implementation has landed (§2.5); the corrected,
catalogued corpus certificate remains IC3 work.

## 3. Safety model

### 3.1 Why incremental convergence is safe here

Three properties, all landed, bound the blast radius of any import mistake to "wrong but private,
fixable per service":

1. **Quarantine-until-release.** Imported sermons/talks carry
   `SermonPublicationState::Quarantined` and every public surface excludes them — archive pages,
   podcast/feeds, sitemap, direct asset delivery — via `app/Services/Public/SermonRepository.php`,
   `SitemapService.php`, `PreacherListCache.php`, `PublicChurchServiceArchiveService.php` and
   `PublicServiceContentEligibility.php`. Services are additionally dark behind the
   `church.services.public_from` era boundary (`config/church.php`). Publication happens only
   through `historic-import:release-batch` (`HistoricSermonPublicationService`, HIR7).
2. **Create-only object writes.** A durable ownership claim precedes any byte;
   writes are conditional creates; compensation never deletes by path (HIR-D1: Spaces ignores
   conditional delete); failures orphan and are reconciled by a human.
3. **Idempotent per-service classification.** Every apply classifies each target as
   `already_present` / `create` / `safe_enrichment` / `blocked_difference` / `conflict` before
   writing; re-running a round is safe by construction. `apply` is an operation, not a
   classification; manifest `included`/`excluded` is corpus curation, not target classification.

### 3.2 Hard invariants

Every one is enforced by landed code and named tests; none may be weakened by any IC package.

| # | Invariant | Enforcing seam |
|---|---|---|
| 1 | No public surface exposes quarantined or pre-boundary content (audience preservation, was F29) | The §3.1 read-side services and `SermonExposurePolicy`; release only via signed batch |
| 2 | Exact approved manifests — never globs, rescans or ad-hoc subsets — are the sole mutation authority (was F37/F48) | `OosCurationManifest`, `OpenLpCurationManifest`, `HistoricVideoCurationManifest`, plan-hash checks in every import command |
| 3 | Parsing, provenance and mutation bind to one immutable byte snapshot whose hash equals the approved manifest hash (was F49/F50, B15) | `OosArchiveParseCacheBinding` (HIR2), snapshot checks in the OoS/OpenLP importers |
| 4 | Source evidence is immutable and single-origin, **save for versioned catalogue resolution** (amended 2026-08-21, §2.5); supersession is explicit lineage; source silence never removes another source's occurrence (was F30, B3, B5) | `IngestChurchServiceSourceRevision`, source adapters, `ChurchServiceProjector` |
| 5 | Manual final authority is never silently overwritten by machine evidence (was F40) | Projector/review-state services |
| 6 | Object storage is create-only under a prior durable claim; no DB transaction spans object I/O; cleanup deletes only exact owned receipts or not at all (was F45-objects, HIR7) | `HistoricSermonPublicationService`, `HistoricReleaseObjectStore` implementations |
| 7 | Historic bulk work emits no external notification, model/domain event or after-commit authoritative side effect; ordinary weekly processing still alerts (was F51/F52) | `ProcessingNotificationRouter` historic containment, convergence event audit |
| 8 | Every Scripture passage settles as linked-or-approved-absent before export/apply (was F59, HIR3) | `HistoricScripturePassageRequirements`, `EnrichHistoricScripturePassagesCommand` |
| 9 | Portable artifacts carry no raw email body, secret, local path, user ID or private note; private reports are `0700`/`0600` (was F33/F34) | `HistoricImportArtifactRedactor`/`ArtifactWriter`, bundle exporters |
| 10 | One source-key identity across PHP, bundles and MySQL; provenance recorded even for unchanged normalised content (was F54/F55) | Shared key value objects and their parity tests |
| 11 | Per-service apply runs under lock against current state; stale plans rebind or refuse (was F41-lock) | `ConvergeHistoricChurchService` |
| 12 | The date/identity manifest-corroboration gate on email extraction stays fail-closed (8/8 recall measured) | `OosArchiveEvaluator` gate reasons |
| 13 | Approved video bytes are hash-verified immediately before dispatch and outputs hash-verified after (was F31) | `HistoricVideoImporter`, `HistoricVideoCurationManifest::verifiedPath()` |
| 14 | Same-day special-service identity collisions fail closed; curated occasion/title facts are carried (was F44) | Identity resolver + manifest curation fields |

**Amendment to invariant 4, 2026-08-21 (maintainer, §2.5).** `song_canonical_key` may be resolved
against the song catalogue when an assertion is normalised, so that stored evidence carries an
inference made at normalisation time rather than a literal source string alone. The immutability
that invariant 4 protects is thereby narrowed, deliberately, to this shape:

- What a source *said* remains immutable: `source_title` and `normalized_title` are never rewritten
  by catalogue state, and no other field may acquire a catalogue dependence under this amendment.
- The resolved key is reproducible, not free-form: it must be derivable from the catalogue plus the
  source title, so any assertion can be re-derived from its byte snapshot and a stated catalogue
  version. Invariant 3's snapshot binding is untouched.
- A catalogue change is a **reprojection event**. It may change assertions, `canonical_identity` and
  `proposed_hash`, and therefore may invalidate approved proposals and exported bundles. It is
  carried out as a versioned round under `policyVersion`, never as an in-place edit.
- Single-origin is unaffected: resolution adds a key to one source's own assertion and never merges,
  borrows or infers content across sources.

Anything wider than this — resolving titles, borrowing another source's text, or storing a key that
cannot be re-derived — remains prohibited by invariant 4 as written.

The permanent regression canary (`HistoricNormalOutputContractTest` and the WP0/B-series red-test
suite) is retained forever as the portable-processing contract, exactly as the archived plan's
WP10 already required.

### 3.3 Round gates

Each lane round passes three gates; there is no other gate ladder.

- **RG-A (staging):** the lane's corpus stages cleanly on a certified-clean `crockenhill_rehearsal`
  (`historic-import:provision-rehearsal-database`), and the audit report (§7.3) reconciles:
  exact membership against the approved manifest (was F53), zero unexplained identities (F1 rule),
  held residue enumerated by reason, proposal census run (§9). Focused tests, Pint, PHPStan green.
  The manifest reconciliation is produced, not configured: run
  `oos:generate-corpus-expectation --manifest=<approved manifest>` and feed the artifact to
  `services:proposal-census --expectation=` (or `church.historic_corpus.expectation`). Setting
  `HISTORIC_CORPUS_EXPECTED_SERVICES` by hand no longer certifies anything and is ignored while an
  expectation is present.

  A round declaring more than one source kind is certified from **one artifact per lane**, because
  each is a hash-locked derivation of exactly one approved manifest and there is one manifest per
  lane. So an `email,openlp` round runs `oos:generate-corpus-expectation` *and*
  `openlp:generate-corpus-expectation`, and passes both to `services:proposal-census
  --expectation=<email> --expectation=<openlp>`. A declared kind with no artifact is
  `expectation_source_kind_unapproved`: the Email reconciliation is never read as covering OpenLP.
  Membership goes the other way — one certificate spans every lane, so
  `services:generate-corpus-membership --source=email --batch-hash=<email> --source=openlp
  --batch-hash=<openlp>` produces the single artifact `--membership=` takes. Note that the corpus
  size the gate reports is the **union** of the lanes' approved identities, not their sum: both
  lanes describe the same services from different evidence.

  **Sequencing rule (2026-08-25):** this final convergence gate is expected to remain red while an
  approved later source is still needed to resolve a proposal. A red gate still prevents RG-B for
  the affected converged service state, but it does not undo a source-lane settlement trigger such
  as REV-D4 or forbid staging the named next source. The Email/OpenLP rehearsal has 223 services in
  exactly that state awaiting video. `source_item_projection_stale` is truthful until their
  proposals settle; do not suppress it or invent a terminal class status to make the gate pass.
- **RG-B (production apply):** approved manifest + plan hash presented; pre-round verified
  database backup taken; `HistoricImportProductionGuard` satisfied for the named round (IC2
  re-scopes it from one-shot GO to per-round approval); apply executes only §3.2-compliant writes;
  post-round audit report generated and reviewed.
- **RG-C (release):** §8 — era accuracy evidence at the FR-D4 floors, spot-check against the truth
  set, editorial QA, acceptance journeys; signed release batch.

**Historic closeout** (supersedes G9 wherever other plans reference it): every lane's audit report
at 100% disposed membership, final releases done, drive returned per FR-D8. It triggers IC8
retirement, and is when other plans' "post-G9" work (architecture AM8–AM10, simplification R8
deletions) unblocks.

## 4. Finding and gate dispositions

Superseded documents keep the finding text; this table is the binding disposition. "Kept" items
appear in §3.2; "report" items live in the §7.3 audit report; "lapsed" items impose no further
work or evidence.

| Disposition | Findings |
|---|---|
| **Kept as hard invariant** | F29, F30, F31, F33, F34, F37, F40, F41 (lock half), F44, F48, F49, F50, F51, F52, F54, F55, F59; HIR1–HIR3, HIR6–HIR7 code |
| **Kept as open work** | F60 (IC6), current-era back-fill (IC4, after remeasurement), post-video convergence census, video corroboration-grade propagation, video manifest population and resumable operation binding (IC5) |
| **Reframed as report** | F32 (per-source accounting; exit contract changes in IC2), F53 (exact membership), F57 (round audit completeness), per-round cost/throughput accounting (was F58's measurement half) |
| **Closed with evidence** | F1 completeness (Email lane, 2026-08-16; evidence in the programme snapshot), F2, F3, F4, F42, F43, F46's guard code, F61, F62, F63, F64, F65, F66; B1–B21 (all repaired; red tests retained); HIR0–HIR7 landed |
| **Lapsed with the one-shot model** | F35 (journal-resume proof), F36 (forensic two-copy custody ceremony — read-only original, one verified working copy and hash inventory remain required practice), F38 (checkpoint *exactness* gating — checkpoints stay as tooling), F39 (fingerprint *binding* — fingerprints stay as recorded provenance), F45 (timed restore/RPO/RTO drills — verified backups remain mandatory), F46 (freeze/watchboard/change-control window), F47 (forced-crash recovery proof), F56 (freeze-sweep semantics — ingress lock tooling retained for optional brief pauses), F58 (window budget); HIR4/HIR5 evidence obligations; HIR8 steps 1, 2, 4, 6–11; safety invariants 4, 5 and 9 of the archived safety plan |

**F1 completeness, closed 2026-08-16 (Email lane).** The census could not fail for an approved
entry that never staged: `services:generate-corpus-membership` built the expected membership by
querying `church_service_source_records`, so a held entry was absent from both sides of the
comparison, and `church.historic_corpus.expected_services` was a scalar an operator typed — on the
2026-08-15 round, from what that round had just staged. `oos:generate-corpus-expectation` now
derives the expectation from the approved manifest alone (`OosApprovedCorpus`), which is possible
because every field a staged revision carries is already a function of the manifest: `batch_hash`
is the curation plan hash, `input_hash` is the entry's approved `sha256`, and the source key is
`OosCurationEntryFactory::sourceKey()`. `ChurchServiceCorpusExpectation` reconciles it against the
staged corpus and the census gate refuses without it. Extra identities are admitted only where an
approved entry's origin explains them on that entry's approved date — the hash-covered
`service_beyond_manifest` rule — because one email legitimately stages both that Sunday's orders,
which is exactly why the scalar comparison was the wrong instrument and is now suppressed whenever
an expectation is present. Intentional holds carry an operator's written reason through
`--accepted-holds`, on FR-D9's fail-closed-with-reasons pattern. **The OpenLP lane now has its
producer.** The populated v2 curation fields in batch `openlp-curated-2026-08-23` feed
`OpenLpApprovedCorpus`, which derives the expectation from the approved OpenLP manifest alone.
The combined census accepts one hash-locked expectation per lane, so its `email,openlp` round can
now certify all 614 staged OpenLP identities alongside Email.

G0–G9 as a ladder is retired; their still-live content maps to RG-A/RG-B/RG-C and §3.2. The
archived per-gate audit table's open items are absorbed as follows: G1/PR5's manifest-field
population → IC5; G2 census/completeness → RG-A; G3 round trips → closed; G5 rehearsal → RG-A per
lane; G7/G8 window approvals → RG-B per round; G9 → historic closeout.

## 5. Corpus facts and evidence regimes

Locations (recounted 2026-08-24): Email at `storage/scratch/oos` + `oos-verbatim`, authority batch
`oos-curated-2026-08-22-additional-services` (557 entries: 554 include, 3 exclude; 540 distinct
primary identities and 665 identities when declared additional services are included); OpenLP at
`storage/scratch/ServiceRecords`, authority batch `openlp-curated-2026-08-23` (655 entries: 614
include, 36 duplicate-of, 5 exclude); video at `/Volumes/Sonnics/Services` (1.0 TB, 649 supported
recording files grouped into 462 identities: 347 morning, 115 evening). The old 506-file and
`_Rejected/` descriptions predate the mounted corpus's current layout and are retired. **`_Rejected/` is not
junk (found 22 December), and is now called `_OtherServiceRecordings/`:** the 31 July sort kept one file
per service, so it holds the first halves of 43 mornings; see register G26 and [video plan §4.9](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md#49-edge-faults-better-sources-and-the-one-re-cut-batch-2026-12-22). The hymn
workbook crosstabs cover 2004–2018 + 2023 (5,759 known-service occurrences over 1,306 identities;
888 identities have no other source; date-only lane implemented and quarantined).

**Eras are defined by which sources survive.** Do not reconcile the opaque historic pairs
`193/220` or `538/662`; their source manifests have moved. Before a release decision, derive each
era denominator afresh from the exact approved Email, OpenLP, video and hymn artifacts used by that
round and retain the producing report.

| Era | Surviving sources | Accuracy method |
|---|---|---|
| 2004–2008 | Hymn date-only | Song membership by date; no service split |
| 2009–2013 | Hymn only | Song membership; no cross-check exists |
| 2014–2018 | Email + Hymn | Cross-source song membership |
| 2019 → 2020-03-21 | Email only | Hand-verified truth set — nothing else exists (zero video: recording starts 2020-03-22) |
| 2020-03-22 → 2022 | Email + video (OpenLP from 2021) | Video corroboration, **graded by recording completeness** (much of 2020 is sermon-only and cannot corroborate song membership); evenings weak until 2022 and never inventoried by the drive's morning-only CSV |
| 2023–2026 | Email + OpenLP + Hymn | Count, sequence and membership all checkable |

Cross-source shape: **375 of 521 email identities (72%) carry at least one corroborating source**;
the three-source union is ~1,594 service identities. (Measured 2026-08-14 against the then-current
521-identity corpus. The denominator is now 538 and the 17 added identities have not been tested for
corroboration, so the 72% is stale in the optimistic direction — re-measure before it informs a
release decision.) OpenLP is the only source proving item *order/count*; the hymn lane proves song
*membership* only — any corroboration rule must say which dimension it relies on.

Email lane baseline (archive-v12, fresh parse, report SHA-256 `acf6b18a…36a55`; measured against the
521-identity corpus and **not** restated for the 538 one — the report hash pins these figures to that
run): 370/534 sources held; 157/521 identities staged; ~95% of sources take a corrective second call
(~1,100 model calls per full re-run — budget accordingly, and do not trim the retry: it produces the
consensus that lets 0.75–0.89 plans finalise); self-reported confidence is weakly calibrated (78.7%
identity-exactness in the 0.90–1.00 band); the genuinely manual residue is ~14 items (6 identity
disagreements, 8 date corrections).

## 6. Work packages

The executable order is §0. IC1's evidence-tier behaviour and IC3's shared semantic-parser,
ground-truth and corroboration work are complete. IC2's per-service convergence semantics landed,
but its claim that every production lane was hash-bound was too broad; §0 slice 2 owns the remaining
portable Email, OpenLP and video command boundaries. Do not buy another whole-corpus model run.

### IC1 — Email evidence-tier import — completed

Implemented and rehearsal-settled; §0.1 records the final expectation. The full parser/cache/hold
investigation and test evidence are in the [programme snapshot](../archived-plans/HISTORIC-PROGRAMME-EXECUTION-RECORD-THROUGH-2026-10-29.md). §2.2 remains binding.

### IC2 — Incremental apply semantics — completed

Core and command authority bindings are complete (08-26), including portable Email, OpenLP and
video operation identity. The old “command bindings still open” heading is superseded by §0.1's
completion evidence. Production application still requires §7.

### IC3 — Item-level ground truth and convergence — corpus settled; final convergence open

Email/OpenLP clean rehearsal completed 08-24; no restart of the 15-item parser investigation is owed.
Regenerate combined membership and the proposal census after accepted video and catalogue curation.
The dated residual was 398 proposals / 21 classes, chiefly 223 uncorroborated services and 135
with disagreements. These are a baseline, not current counts. Do not classify an evidence-dependent
class as terminal merely to clear the gate. Apply §2.5's dimension-specific evidence rules and §3's
predeclared accuracy/lineage gates; resolve surviving classes or explicitly retain them.

Reconcile era denominators before release (the older 193/220 and 538/662 disagreement is not solved
by copying a table). Cache caution remains: a parser-code fix does not prove cached extractions were
refreshed; inspect behaviour and provenance, not a rewritten resolve timestamp. Targeted fresh parses
can regress, so retain compared evidence; do not authorise a full paid reparse by inference.

### IC4 — Current-era evidence back-fill (drive-free; any time)

The 08-09 count of three services / 32 items is historical. Run current production evidence
coverage first; recover authoritative sources for every still-unevidenced service, ingest via the
ordinary source-revision path and reproject. Never manufacture evidence. Agents perform the audit
and ingest preparation; the operator supplies genuinely unavailable source material.

### IC5 — Video and OpenLP completion

OpenLP curation, video calibration and the original full-manifest dispatch are completed evidence,
not current work. Their exact hashes, model rulings and experiments are retained in the
[programme snapshot](../archived-plans/HISTORIC-PROGRAMME-EXECUTION-RECORD-THROUGH-2026-10-29.md). Later local rounds and output acceptance are owned solely by
the [video worklist](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md); use its current membership and the runbook, never the original
470-identity list. Per-dispatched-file size/hash verification remains mandatory; corpus-wide
verification is separately explicit, not inferred from a bounded pass.

After accepted staging: regenerate membership and proposals, then export exact Bundle A membership
per era. Only `full` video with applicable independent evidence may corroborate the dimensions
allowed by §2.5; the workbook proves song membership, never count/order. Keep video re-detection
independent of uncorroborated Email (operator 09-25). Re-evaluate disagreements, including performed
versus planned songs, before declaring residue irreducible. Report per-era accuracy and evidence basis.

### IC6 — Hymn lane

The hymn workbook has two deliberately different roles. Its human-curated `Known Usage` data is
used early, before this package, as IC3 corroboration for Email song membership and HIR-D8
finalisation; it must not wait for the hymn mutation lane. What waits until after Email/OpenLP/video
convergence is applying hymn occurrences to the service graph: regenerate and hash-bind the hymn
reconciliation against the exact converged corpus (F60), disposition all 5,759 known-service rows including
cross-source duplicates, then apply through the landed operation-owned controls (F61) with the
proven no-op/reconciliation semantics (F62). The date-only lane stays quarantined until its signed
release. The workbook's `a`/`p`/`●` markers carry the service attribution; the contract tolerates
the known phantom row.

**New source snapshot (received 2026-08-16).**
`storage/scratch/Hymn database @ 16.08.2026.xlsx` (SHA-256
`0a6ac2043138c2e0abbf3fdcf314220d2d567a0ec812c3504d49e300213296c6`) contains the `2025` and
`2026` year sheets and supersedes `Hymn database @ 15.03.2026.xlsx` as their authority.
`HistoricHymnReconciliation::SheetAuthority` and its regression tests name the August snapshot so
all further IC3 corroboration uses it; earlier supplied snapshots remain hash-bound, superseded
sources. After the preceding convergence work, regenerate the apply artifact against that exact
rehearsal corpus and review its anomalies, duplicates, unresolved titles and fuzzy candidates;
do not carry forward the old `1,941 / 1,867 / 74` dry-run contract unless the new result reproduces
it and it is approved again. F60 must also close the current artifact gap: the retained builder
emits JSON, whereas `service-tracking:import-historic-song-usage-reports` consumes the derived XLSX
date-only lane and does not apply the JSON's known-service rows. Define and test the bound
reconciliation-to-apply artifact before either lane is imported through a new operation manifest.

### IC7 — Production rounds

The §7 procedure, per lane per round: Email+OpenLP evidence first (drive-free), then video/media
Bundle A rounds per era, then hymn. Each round is RG-B-gated and ends with the audit report. No
round publishes anything.

**W10 finding, 2026-12-03.** Reconcile the song catalogue before rehearsing the Email/OpenLP
lanes against the production copy. Apply the same approved inputs on both sides and compare the
active machine revision hashes before finalising local reviews. The Email rehearsal produced 41
different evidence sets across the 450 video-era identities despite identical input, with a
catalogue assertion difference on every mismatch. After those lanes, prepare any remaining
recording-only identities from the approved Bundle A and run video convergence against the resulting
destination state.

### IC8 — Retirement (at historic closeout)

As the archived WP10: record every one-shot's deletion trigger; remove spent commands, temporary
compatibility writers/readers and the historic-only guard/ledger surface in R8/R12 ownership
order; contract schema in a later release than reader removal; retain the exact auditors, portable
contract tests, §3.2 canaries and public read-side tests permanently; archive this plan and
reconcile the plans index. The retirement surface is *larger* than WP10 anticipated — it now also
includes the ingress-freeze tooling and one-shot ceremony left unused by REV-D1 — and that is the
point.

**Measured 23 December 2026 ([#1434](https://github.com/GarethClarridge/crockenhill/issues/1434)).** By name search, so approximate: 360 of 1,334 app files and 82,934 of 272,882
lines are reachable only from console commands. Four small classes (448 lines) have no user outside tests and need not wait
for closeout, if the operator agrees to delete the three tests: `HistoricImportAssetTransferService`,
`HistoricImportCheckpointPlanner`, `HistoricImportDispositionEvidence` and `OosEmailExtractionTruncatedException` (no
test). `HistoricNormalOutputContract` and `HistoricNormalOutputServiceManifest` look unused but serve the permanent
canary (§3.2), so keep them. `CutReviewEvidence` is used by `scripts/ruled-endings/capture.php`.

**What G30 changes here (24 December).** [#1503](https://github.com/GarethClarridge/crockenhill/issues/1503) moves the better behaviour into the shared code first, so that IC8 only removes
tools and checks. If IC8 ran first, protections that exist only for historic runs would be deleted with them.

### Legacy transcript follow-up (decided 2026-10-17)

**Operator, 2026-10-17:** do it, and include the sermons that exist only on production. Plan it
now, build later.

**Scope.** Every published sermon from before the historic video era (before 2020-03-22) that has
audio and no transcript:
- **2003–2013:** 808 local rows (494 hours, audio only); 1 has a transcript.
  - 807 have a named preacher and 685 a Scripture reference.
  - Their audio is on this machine (`storage/app/public/sermons/audio`, 2.0 GB).
- **2014–2019:** exist only on production; uncounted.

**Production is the record.** This machine's database was built here, not restored from production
(§0.4), so local sermon ids do not match production's, even for 2003–2013.
- **Membership:** read from production by the census export (§0.4, step 0). For each
  sermon, record its production id, slug, date, service, audio path, audio size and SHA-256, and
  whether it has a transcript.
- **Identity:** every later step keys on (production sermon id, audio SHA-256), never on a local row.

**Not touched:** titles, preachers, references, series, publication state and audio (register P4).
No structure detection, cutting, AI titles or summaries.

**One transcription step, shared with direct uploads** (G9; no historic-only behaviour). A legacy
sermon is a direct audio upload that already exists.
- **Today's direct path** (`TranscribeAudio`; video plan §4.2) returns untimed prose with no loop screening.
- **The step:** build one step that transcribes a sermon's audio with local Whisper
  `large-v3-turbo`, `max_context=0` and timed cues.
  - It keeps the cues as an artifact and runs `ServiceTranscriptRepetitionScreen`, then
    `ServiceTranscriptRepetitionRecovery`. Both already take a transcript, not a run.
  - It writes the markdown transcript through `TranscriptStorageService`.
- **Who uses it:** new direct uploads use it before their AI step; a legacy sermon uses it with no AI
  step.
- **What it closes:** the video plan §4.2's direct-upload safeguard item, which is open because the direct path
  cannot be screened.
- **One format change:** the sermon page and `ProcessTranscriptWithAI` still read markdown; only the
  cue artifact is new.

**Route.**
1. **Build, test-first,** on master after the historic import's rounds (any time; it touches no
   round):
   - the shared step;
   - `sermons:transcribe-legacy`, which reads the membership file and is resumable, with a verdict
     per sermon that survives re-runs;
   - a transcript-only promotion bundle and its production importer.
2. **Audio.**
   - **2003–2013:** use the local copy only where its SHA-256 matches production's (restore only if
     byte-identical).
   - **2014–2019, and any mismatch:** download from production storage into a holding directory on
     an internal disk, hashing each file.
3. **Sample before the run.**
   - Time about 10 sermons on host Whisper.
   - Listen to about 20 for level problems; audio treatment only if they show some.
   - Read about 10 transcripts for quality, including names and places.
   - The timing gives the full run's length: 494 hours plus 2014–2019, likely days.
4. **Run, after the historic import is done** (weekly's take-over first; Whisper is the rounds'
   bottleneck, and the run must not share the drives with a cut).
   - Local only, no paid calls.
   - A sermon still flagged by the screen after recovery is held, not shipped, and listed for the
     operator.
5. **Promote,** as a production round (§0.4, step 6). The bundle carries, for each
   sermon: production id, slug, audio SHA-256, the transcript, the cue artifact and provenance
   (code revision, model, decoding options). The importer on production:
   - **dry-runs first**;
   - writes only where the sermon still has no transcript and its audio SHA-256 matches;
   - stores under the production id;
   - changes no other field. `SermonObserver` clears the sermon's cached metadata.
   - **Rollback:** delete what the bundle's ledger wrote.
6. **Afterwards:** search (site search and the Scripture search plans) can use the transcripts.
   They appear on public sermon pages, as the sermon archive is public (G11).

**Tests:**
- the shared step on a direct upload and on an existing sermon, with no AI step for the latter;
- screen and recovery on a looping fixture;
- resumability;
- the importer refusing on a hash mismatch, on an existing transcript and on an unknown id, and
  changing no other field.

**Open before the run:**
- the production count for 2014–2019 (the census);
- whether production's audio for 2003–2013 matches the local copy;
- the sample's timing.


## 7. Production round procedure

Replaces WP9 and the archived runbook (`docs/operations/r8-data-convergence-runbook.md` carries a
supersession banner; do not execute it).

### 7.1 Preconditions (RG-B)

- The lane's RG-A staging evidence exists for the same parser/code version.
- Approved manifest + plan hash for exactly this round's corpus subset.
- Code deployed; four quality checks green on that commit.
- Pre-round production database backup taken and verified restorable (the spatie backup plus an
  explicit round dump; verification = a test restore of the dump, not a size check).
- The FR-D7 log-only operation record exists (architecture plan AM3 Delivery 1 — rotating logs
  retained long enough to cover a round and its review). FR-D7 accepted logs *instead of* Sentry;
  what it accepted must actually be running before the first round. **23 December:** log files that
  survive a release are built and not yet live (IR7). Save each command's output in any case: only
  log lines reach the files.
- The container is prepared as in [production action 12](PROD-ACTIONS-PENDING.md#12-prepare-the-container-for-the-first-historic-batch):
  import folders owned by `www`, commands run as `www`, and enough free space for the round's staging and
  quarantine (IR3–IR5). Keep 8 GB free for a deploy, or 20 GB while uploads are open.
- Releases are [held](../operations/production.md#holding-releases) from preparing the operation until
  its last batch is published: no deploy, rollback, migration or change to
  `CHURCH_SERVICES_PUBLIC_FROM` (IR6).
- `HistoricImportProductionGuard` presented with the named round approval.
- Recommended: `import:ingress block` from the apply until the audit and replay pass. No freeze is
  required (REV-D3), but the approval freezes only the command that carries it, and the block also
  stops the six-hourly media clean-up (IR5, IR11). Release it before an exact closeout, which refuses
  while ingress is blocked.

### 7.2 Apply

Run the lane's apply command with the round's operation id. Per-service transaction, lock and
classification as landed. First hard error stops the round (residue is fine; errors are not);
fix forward and re-run — re-runs classify completed services `already_present`. The command also
succeeds when services are held, so check that "Services applied" matches the round.

### 7.3 Round evidence pack (replaces exact closeout)

The earlier plan promised one aggregate command that does not exist. Do not build a general audit
framework for a one-off import. Assemble and hash the existing lane report, manifest expectation,
combined membership/census, asset audit (for media), Scripture settlement, operation notification/
nested-job ledger and cost/duration output. Add a short cover record naming the round, commit,
operation id, manifest/plan hashes, backup receipt and every non-zero residue. Store it in the
private batch ledger and have the maintainer review it. An unexplained identity, changed input hash,
unowned asset or external historic notification is a defect; an enumerated hold/pending proposal is
reported recoverable residue.

**Operation 4 closeout residue (recorded 09-19; closure not established by this reconciliation).**
The verifier core exists, but its real backup receipt and `HISTORIC_IMPORT_EVIDENCE_SIGNING_KEY`
were still required. Rebuild the seven reports from `storage/scratch/operation-4-round-evidence/`
on the converged state, verify the expected 474-item cover against actual operation membership,
review every disposition/residue, sign and run the verifier before applying its closeout transition.
Neither receipt nor key may be inferred. This is specific outstanding operation evidence, not a
new general framework or permission to release.

## 8. Release policy

1. **Unit: era slice** (§5 table). Service eras become available to verified signed-in users by moving `church.services.public_from`
   backwards and/or releasing the era's sermon batch via `historic-import:release-batch`; media
   below the publication threshold is withheld from listing via the existing exposure inputs
   (`SermonVideoQualityStatus`, `SermonVideoVisibilityOverride` in `SermonExposurePolicy`) while
   the service page stays complete.
2. **Evidence per era before release (RG-C):** accuracy at the FR-D4 floors on IC3's measure,
   stated with its evidence basis; the 2019→2020-03-21 sub-era is hand-verified-or-unpublished by
   construction. Spot-check the acceptance journeys: browse year/date/service/occasion; find by
   preacher/scripture/song; planned vs observed items distinguished honestly; no misleading auth
   bounce; honest 404/private responses; stable URLs; feeds/sitemap/caches correct; no
   notification/analytics flood. Editorial QA for titles/slugs/occasions/unknown speakers.
3. **Every release is a controlled batch** with owner and observation, never an import side
   effect (carried §F.6). Corrections and unpublishing use the ordinary application tools without
   deleting provenance.
4. **Release-policy decisions (operator, 2026-10-17):**
   - The service archive, including its listing and individual service pages, is authenticated-only.
     It is not a public visitor feature. Service links, search and sitemap exposure must follow
     that boundary. The separate sermon archive remains public. This supersedes the public-service
     exposure assumptions in §8.1–§8.2; an era threshold never grants anonymous service access.
   - Songs are eligible for authenticated access only, permanently. They must never become public;
     an era release must preserve that restriction, including direct media access.
   - Do not release standalone testimonies, prayer requests or prayers, or private occasions, by
     default. Any exception needs an explicit operator decision for the named content.
   - Prayers already within a sermon's agreed extraction boundaries remain part of that sermon.
     This policy does not change the cut rules or require re-cutting those prayers out.
   - Retain reviewed, explicitly approved release batches; preserve curated sermon metadata and
     verify uncertain speakers and references. Unresolved quality or identity cases stay held.
   - Apply the church's existing policy when reviewing identifiable children or sensitive material.
     Corrections and takedowns use ordinary tools and preserve provenance.
   These decisions settle the content/access policy; they do not authorise any release batch or
   establish copyright/CCLI licence coverage. Verify applicable permissions and actual access
   enforcement before release. No production settings or publication state changed with this ruling.
5. **Production enforcement verification remains open.** Local implementation was recorded 10-17;
   that dated report is not proof of today's deployment, bucket policy or CDN behaviour. Compare the
   actual revision/settings with [pending production actions](PROD-ACTIONS-PENDING.md), then verify:
   - authenticated/verified service pages, intended destination after login, guest navigation and
     sitemap exclusion; regenerate the cached sitemap after the applicable deployment;
   - `public_from` as an era bound for signed-in users only;
   - gated song players, private objects, signed cloud URLs and local range/private-cache handling;
   - existing-object ACLs, bucket policy and logged-out direct/CDN reachability. The existing
     `songs:privatise-videos --disk=do_spaces` dry run prepares any separately approved ACL apply;
     an ACL check alone cannot certify bucket/CDN privacy;
   - outstanding visual/browser and full-suite evidence on the actual release revision, without
     treating the 10-17 focused test totals as current proof.
   Codex/Claude perform supported checks under the [audit procedure](HISTORIC-VIDEO-POST-ROUND-AUDIT-2026-10-22.md); only unresolved
   questions and reserved release/mutation decisions go to the operator. Before release, rehearse a
   small era and complete the audit's cross-surface, feed, old-link and partial-recording checks;
   repeat representative object-identity/playback checks at the destination in the observation window.
   Use the existing rollback process if destination acceptance fails. No release is authorised here.

The former pre-implementation baseline, step-by-step build list and local validation results are
in the [programme evidence snapshot](../archived-plans/HISTORIC-PROGRAMME-EXECUTION-RECORD-THROUGH-2026-10-29.md#8-release-policy). They are historical evidence,
not a second rollout procedure. Items 1–4 above remain the release policy.

## 9. Review-load design (carried)

The archived §9.4 automate-first loop is unchanged and now serves staging rounds: run the proposal
census per round (`services:proposal-census --gate` semantics with corpus-completeness evidence);
classify proposal *classes*; automate a class away where a deterministic rule exists (rule-level
dispositions with `decision_rule_version`); hand humans only irreducible ambiguity. Evidence-tier
imports (IC1) enter the census, not the weekly attention inbox. The weekly inbox keeps its
narrower `needs_review` semantics on purpose.

**Nonterminal evidence dependencies (2026-08-25).** The persisted class-review statuses
`automated` and `irreducible` are terminal. A class waiting for a named, approved later source is
neither. Record that dependency in this plan and leave the class unclassified until the source is
staged and the census is regenerated. Do not add an `awaiting_evidence` status merely to advance
sequencing: if such a status is later added for UI clarity, the gate must list it separately,
require a reason naming the dependency, and remain red while any such class exists. An unknown
status currently falls through the gate's terminal accounting, so adding the constant alone would
be unsafe. REV-D4 independently permits the named next source to stage while this gate is red.

## 10. Open decisions and operator inputs

| Outstanding item | Owner / disposition |
|---|---|
| Fresh production census and final cross-source proposals | Agents, §0.4/IC3/IC5. Recount rather than reuse 223/135; operator receives only surviving irreducible questions. |
| Missing current-era sources | IC4: agent identifies exact gaps; operator supplies unavailable evidence. |
| Duplicate catalogue songs and alternative titles | The maintainer moved corrections to OpenLP ([#1416](https://github.com/GarethClarridge/crockenhill/issues/1416)). Check the synced catalogue before IC5 re-census/IC6 and reproject only on changed evidence. Old 19-group/138-title counts are not current tasks. |
| Hymn artifact and era denominator reconciliation | IC3/IC6; bind exact converged membership and account for every row before apply. |
| **Storage for the bulk rounds (IR3)** | Operator, who leaned towards a volume on 21 December and asked for the price. Recommended: attach a 100 GiB block volume for quarantine and staging, grow it only as rounds need, and delete it at IC8. [DigitalOcean charges](https://docs.digitalocean.com/products/volumes/details/pricing/) $0.10 per GiB a month (checked 21 December, before any VAT): $10 a month at 100 GiB and $40 at the estimated full 400 GiB. Volumes [can grow but not shrink](https://docs.digitalocean.com/products/volumes/how-to/increase-size/), and billing stops only when the volume is deleted. It needs a mount change but no new code. A private Spaces bucket would cost up to $8 a month for 400 GiB at [$0.02 per GiB](https://docs.digitalocean.com/products/spaces/details/pricing/), but needs new code. **24 December: the operator asked why not Spaces, and the agent now recommends a separate private bucket** as the cheaper choice; not decided. The code to change is at least the free-space check (`HistoricQuarantineSpace`) and the admin previews that open a local path. Either way, published copies stay in Spaces: up to about $6 a month for 290 GiB. Blocks bulk rounds only. |
| Production enforcement and exact release signatures | §8; policy is decided, verification and batch authority remain. |
| Repair route, source custody and weekly take-over | Video §§4.2/4.6 before IC8; legacy transcript work follows take-over. |
| Historic VAD proposal and unobservable-song yield | **Revalidation needed, not an approved rule.** The 08-28 proposed inference “no VAD speech means no singing” was never acceptance proof. Check current recovery/corroboration behaviour and actual content before considering a truth-rule change; do not revive it as an automatic implementation task. Measure present neutral evidence, not the six-case calibration's 2/6 extrapolation. |
| 08-27 processing-log test-isolation leak | **Closure not established in this review.** Reproduce the named `tests/Unit/Services/` + `ImportHistoricVideoBatchCommandTest` interaction on the current tree before treating it as a defect; no blanket waiver of current quality gates. |

**Reconciled closures:** the six-service calibration, model adoption, original curation/freeze and
round bindings are completed in §0.1, despite still appearing “open” in the old table. The 207-class
interpretation was retracted: 398 proposals formed 21 dimension-based classes in the dated census.
No framing/asset exemption is owed. Closed investigations and the original caveats remain in the
[evidence snapshot](../archived-plans/HISTORIC-PROGRAMME-EXECUTION-RECORD-THROUGH-2026-10-29.md#10-open-decisions-and-operator-inputs).

Maintain this table in place. Store execution narratives in dated evidence, not below a contradictory
“only these rows are open” table. Do not turn an unverified old issue into a current blocker or a pass.

## 11. Permanent vs disposable surface

Permanent (invest freely): shared parsers/projector/review, §3.2 invariant enforcement, the
canary/red-test suites, the public archive, the audit-report command, quarantine/release seam.
Disposable at closeout (name the trigger in every new addition, per the carried safety invariant):
historic commands, staging guards/contexts, bundles and transfer, checkpoints/journal, ingress
locks, release ledger, production guard. Do not grow the disposable surface except where an IC
package requires it. Under G30 nothing disposable may decide how a recording is processed (§0.3).
