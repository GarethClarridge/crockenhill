# Plans index

**29 December 2026.** [Open issues](https://github.com/GarethClarridge/crockenhill/issues?q=is%3Aissue+is%3Aopen)
set priority and completion criteria. A plan explains implementation and dependencies. A recorded
trial, a merge and a production verification are separate results. This reconciliation used repository
code, issues and recorded evidence. No fresh production or corpus checks were run.

- [Work by priority](#what-to-work-on-next) · [Dependencies](#what-each-piece-waits-for) · [Operator decisions](#decisions-and-operator-inputs)
- [Active plans](#active-plans) · [Supporting records](#supporting-records) · [Archived work](#recently-archived-or-superseded)

Before implementation, read the current issue and its latest comments, then the owning section below.
Check the current branch and open PRs for work already in progress. Follow [AGENTS.md](../../AGENTS.md)
for test isolation, data passes and deletion restrictions. If a gate lacks evidence, record the
missing proof and keep the affected output on hold. An issue label grants no production access.

## Deploy-time actions

Changes merged in code that still need applying to production by hand live in
[`PROD-ACTIONS-PENDING.md`](PROD-ACTIONS-PENDING.md). Check it after any deploy that
touched `.env` or production data. It is a running list, not a complete audit.

## How to use this index

**Historic import, 21 December.** [Six services are published on production](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md#04-getting-production-complete-the-map-2026-10-16).
The observation passed on 22 December and the deployment hold is lifted.
Weekly processing remains paused. No further whole-video pass.

**Trial result, 27 December.** The [re-cut trial](https://github.com/GarethClarridge/crockenhill/issues/1467) ran locally. Only one of six sermons came out right automatically.
The batch is on hold. Start at [video plan §4.9 part 8](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md#8-trial-of-six-and-decision-audit-2026-12-27) for the results, local evidence and next replay.
[#1554](https://github.com/GarethClarridge/crockenhill/issues/1554) tracks reproducing decisions without hand answers, including editorial ones (register G33).

**The import only orchestrates the weekly logic (operator, 24 December, register G30).** There should be as little separate logic as
possible, so a fix goes into the code both use. [#1503](https://github.com/GarethClarridge/crockenhill/issues/1503) lists where the code falls short: [#1504](https://github.com/GarethClarridge/crockenhill/issues/1504) (done 25 December) was needed before weekly
services restart, and [#1505](https://github.com/GarethClarridge/crockenhill/issues/1505) (also done) before the re-cut batch.

**Service review.** The [backlog plan](SERVICE-REVIEW-BACKLOG-2026-12-09.md) owns the
review workload and recount. Its 1,948 entries are a dated baseline. The
[item sync removal](REMOVE-CHURCH-SERVICE-ITEM-SYNC-2026-12-10.md) shipped steps 1–5.
Production reconciliation and the later column retirement remain separate.

**Historic work (reconciled 2026-11-06):** start with the
[video worklist](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md) for post-round
acceptance, or the [programme §0.4](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md#04-getting-production-complete-the-map-2026-10-16)
for production convergence. The six documents have distinct responsibilities:

| Document | Owns |
|---|---|
| This index | Navigation and ownership, no execution checklist |
| [Programme](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md) | Cross-source convergence, production census/apply, release policy and IC8 |
| [Video worklist](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md) | Current processing work, dependencies and acceptance status |
| [Round runbook](HISTORIC-ROUND-RUNBOOK.md) | Local round execution, isolation, watching and recovery |
| [Rulings register](HISTORIC-IMPORT-DECISIONS-2026-09-03.md) | Binding operator rulings and supersession |
| [Output audit](HISTORIC-VIDEO-POST-ROUND-AUDIT-2026-10-22.md) | Quality checks, samples, agent-first review and acceptance ledger |
| [Audio-only services](AUDIO-ONLY-SERVICE-RUNS-2026-11-17.md) | The 2003–2013 sound-only services: build, both implementation reviews (§13, §15), the stage C canary (§14, checklist §15.5) and the gates before the 773-recording dispatch (§15.3). **Deferred 12-20 (G21)**: not part of the historic import |

The specialist [song measurement protocol](HISTORIC-SONG-ACCEPTANCE-MEASUREMENT-2026-10-11.md)
continues to own its units and sampling contract. Complete pre-consolidation snapshots are in
`../archived-plans/` with dated headers and links back to their active owners. Historical session
notes, old counts and superseded “next” instructions are evidence, never a second backlog.

**Keep this structure:** update current status in place; record each procedure once and link to it;
link completed work to durable evidence; archive detailed execution journals. When retiring an
old checkbox, cite its closure or carry it as explicitly unverified—do not silently drop it.
Do not append another dated handoff below an obsolete one.

- The historic import has **one** plan. Its §2 decision record, §3 safety model and §4 finding
  dispositions are binding; the archived predecessors hold finding/decision evidence only.
  Wherever an older document says "G9" or "G9/WP10", read the new plan's **historic
  closeout / IC8**.
- Maintenance, historic readiness and operator tasks can run in parallel where their own gates allow.
- A plan's “next slice” is the smallest useful deliverable, not permission to execute later gated
  phases.
- The code and tests remain authoritative. Re-check every dated file/line inventory before coding.

## Ownership boundaries (do not duplicate these elsewhere)

| Concern | Sole owner | Consumers / boundary |
|---|---|---|
| Historic source acquisition, Email/OpenLP/video manifests, Bundle A/B, hymn evidence, production rounds, releases and retirement | [Historic incremental convergence](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md) | Other plans may consume admitted sermons/songs later; they do not add import steps or gates |
| Permanent weekly/historic OoS email normalisation, semantic annotation, deterministic compilation, targeted repair and parser evaluation | Implemented; [archived OoS email parser redesign](../archived-plans/ORDER-OF-SERVICE-EMAIL-PARSER-REDESIGN-2026-08-19.md) records its acceptance | Historic IC3 supplies authoritative ground truth and consumes the parser; it still owns evidence tiers, finalisation policy and every historic round/release |
| Generic exception capture, release tags and Sentry privacy/noise policy | `SENTRY-ERROR-TRACKING.md` | Independent layer, approved 2026-12-24; historic D7 accepted rotating logs for the import instead. It reports the architectural plan's final terminal-failure owner rather than defining state transitions |
| Generic storage durability, queue timing, rotating logs, schema-compatible rollback, runtime versions/startup and permanent processing/UI ownership | `ARCHITECTURAL-MAINTAINABILITY-DELIVERY-2026-08-12.md` | Historic plans may impose stricter operation evidence; code-quality/design/search retain the narrower ownership listed here |
| Public metadata keyword search and `/search` | [Shipped site search](../archived-plans/SITE-SEARCH-2026-07-20.md) | Semantic sermon search later swaps only the sermon-archive ranking branch; site-wide search remains deterministic metadata search |
| Shared `EmbeddingServiceInterface`, `VectorMath`, embedding config and `themes` table, and whether embeddings use `laravel/ai` | `SONG-SCRIPTURE-AND-THEME-SEARCH` | Semantic sermon search consumes these contracts and adds only sermon chunks/pivots |
| Song title correction | OpenLP, per the maintainer on [#1416](https://github.com/GarethClarridge/crockenhill/issues/1416) | Website curation and export are withdrawn. Preserve current sync behaviour. |
| Timestamped sermon indexing and semantic sermon ranking | `SEMANTIC-SERMON-SEARCH` | It consumes durable current/historic artifacts but does not alter acquisition or promotion |
| Future live OBS sidecars | `LIVESTREAM-TRANSCRIPT-REUSE` | Never a historic-import shortcut; invalid/missing sidecars fall back to the normal full-service transcriber |
| Brand tokens, shared component variants and broad visual baselines | `DESIGN-SYSTEM-REFRESH` | Feature plans own their information architecture, copy and behaviour; rebase onto final tokens |

## What to work on next

The order is in GitHub issues, not here: [P1 now](https://github.com/GarethClarridge/crockenhill/issues?q=is%3Aopen+is%3Aissue+label%3AP1),
[P2 next](https://github.com/GarethClarridge/crockenhill/issues?q=is%3Aopen+is%3Aissue+label%3AP2),
[P3 later](https://github.com/GarethClarridge/crockenhill/issues?q=is%3Aopen+is%3Aissue+label%3AP3).
A plan with no open issue is not scheduled.

| Work | Implementation boundaries |
|---|---|
| Trial and cuts | [#1554](https://github.com/GarethClarridge/crockenhill/issues/1554) owns the independent replay. [#1561](https://github.com/GarethClarridge/crockenhill/issues/1561) covers unusable timings and [#1564](https://github.com/GarethClarridge/crockenhill/issues/1564) covers retained speech and review. [#1545](https://github.com/GarethClarridge/crockenhill/issues/1545) groups [#1546](https://github.com/GarethClarridge/crockenhill/issues/1546), [#1547](https://github.com/GarethClarridge/crockenhill/issues/1547), [#1548](https://github.com/GarethClarridge/crockenhill/issues/1548) and [#1549](https://github.com/GarethClarridge/crockenhill/issues/1549). [#1523](https://github.com/GarethClarridge/crockenhill/issues/1523) and [#1524](https://github.com/GarethClarridge/crockenhill/issues/1524) cover missing evidence. [#1550](https://github.com/GarethClarridge/crockenhill/issues/1550) has a pilot only. |
| Acceptance | [#1468](https://github.com/GarethClarridge/crockenhill/issues/1468) tracks the five-service follow-up, including [#1536](https://github.com/GarethClarridge/crockenhill/issues/1536) and [#1544](https://github.com/GarethClarridge/crockenhill/issues/1544). [#1541](https://github.com/GarethClarridge/crockenhill/issues/1541) awaits listening. [#1469](https://github.com/GarethClarridge/crockenhill/issues/1469) checks finished clips, [#1470](https://github.com/GarethClarridge/crockenhill/issues/1470) covers sampling and [#1560](https://github.com/GarethClarridge/crockenhill/issues/1560) uses the shared song repair. |
| Production | [#1406](https://github.com/GarethClarridge/crockenhill/issues/1406) protects later batches. [#1457](https://github.com/GarethClarridge/crockenhill/issues/1457) protects originals. [#1467](https://github.com/GarethClarridge/crockenhill/issues/1467) covers re-cut material within [#1407](https://github.com/GarethClarridge/crockenhill/issues/1407). [#1409](https://github.com/GarethClarridge/crockenhill/issues/1409) owns restart, including [#1397](https://github.com/GarethClarridge/crockenhill/issues/1397), [#1408](https://github.com/GarethClarridge/crockenhill/issues/1408), [#1437](https://github.com/GarethClarridge/crockenhill/issues/1437), [#1456](https://github.com/GarethClarridge/crockenhill/issues/1456) and [#1473](https://github.com/GarethClarridge/crockenhill/issues/1473). [#1472](https://github.com/GarethClarridge/crockenhill/issues/1472) carries the February contingency. |
| After the import | [#1434](https://github.com/GarethClarridge/crockenhill/issues/1434) owns tool retirement. [#1419](https://github.com/GarethClarridge/crockenhill/issues/1419) and [#1420](https://github.com/GarethClarridge/crockenhill/issues/1420) are separate decisions after weekly restart. [#1503](https://github.com/GarethClarridge/crockenhill/issues/1503) limits differences between weekly and historic processing. |
| Processing architecture | [#1431](https://github.com/GarethClarridge/crockenhill/issues/1431) groups [#1506](https://github.com/GarethClarridge/crockenhill/issues/1506) and [#1507](https://github.com/GarethClarridge/crockenhill/issues/1507). [#1514](https://github.com/GarethClarridge/crockenhill/issues/1514) precedes or accompanies [#1513](https://github.com/GarethClarridge/crockenhill/issues/1513). [#1508](https://github.com/GarethClarridge/crockenhill/issues/1508), [#1509](https://github.com/GarethClarridge/crockenhill/issues/1509), [#1511](https://github.com/GarethClarridge/crockenhill/issues/1511) and [#1512](https://github.com/GarethClarridge/crockenhill/issues/1512) each have separate removal conditions. |
| Operations | [#1399](https://github.com/GarethClarridge/crockenhill/issues/1399) covers the audit workflow, [#1460](https://github.com/GarethClarridge/crockenhill/issues/1460) stalled recordings, [#1461](https://github.com/GarethClarridge/crockenhill/issues/1461) disk space, [#1458](https://github.com/GarethClarridge/crockenhill/issues/1458) headers and [#1462](https://github.com/GarethClarridge/crockenhill/issues/1462) private follow-up. [#1388](https://github.com/GarethClarridge/crockenhill/issues/1388) is a rehearsal, separate from release work. |
| Public information | [#1556](https://github.com/GarethClarridge/crockenhill/issues/1556) and [#1558](https://github.com/GarethClarridge/crockenhill/issues/1558) correct current details. [#1557](https://github.com/GarethClarridge/crockenhill/issues/1557) retires or hides meetings. [#1559](https://github.com/GarethClarridge/crockenhill/issues/1559) derives regular times. [#1553](https://github.com/GarethClarridge/crockenhill/issues/1553) and [#1555](https://github.com/GarethClarridge/crockenhill/issues/1555) cover exceptions. [#1403](https://github.com/GarethClarridge/crockenhill/issues/1403) verifies calendar access. [#1402](https://github.com/GarethClarridge/crockenhill/issues/1402) and [#1404](https://github.com/GarethClarridge/crockenhill/issues/1404) cover images. [#1405](https://github.com/GarethClarridge/crockenhill/issues/1405) covers seeded audio. |

### What each piece waits for

These are technical dependencies, not priorities.

- **Header.** Both search deliveries shipped ([#1411](https://github.com/GarethClarridge/crockenhill/issues/1411) and [#1412](https://github.com/GarethClarridge/crockenhill/issues/1412)). Preserve the search entry when adding the newcomer path ([#1400](https://github.com/GarethClarridge/crockenhill/issues/1400)).
- **Song search:** exact scripture-reference search and curated theme browsing come before any
  semantic infrastructure. The song familiarity picker follows its list and detail pages ([#1371](https://github.com/GarethClarridge/crockenhill/issues/1371)).
- **Visual consolidation:** the style guide's migration order (§B11) follows the public header and page
  work. Then create and approve the service-workbench Playwright baselines once, against final tokens.
- **Shared semantic layer:** the song plan owns the generic embedding foundation; song semantic
  search and sermon semantic indexing build on it independently. Site Search Delivery 1, which the
  sermon archive's `q` ranking branch needed, was built on 23 December.
- **Waiting for a decision, so no issue yet:** GA5 Measurement Protocol, newcomer photographs (N3) and
  weekly content (N4).
- **Sentry** ([#1432](https://github.com/GarethClarridge/crockenhill/issues/1432)): built on 25 December. It sends nothing until the maintainer creates the EU account and adds the key. Use production action 19.
- **Unused-code check** ([#1517](https://github.com/GarethClarridge/crockenhill/issues/1517)): tried on 25 December; nothing deleted. Waits for the maintainer to decide whether to keep it.
- **Issues that start with a decision:** a second step at admin sign-in ([#1516](https://github.com/GarethClarridge/crockenhill/issues/1516), which has no plan), live captions ([#1421](https://github.com/GarethClarridge/crockenhill/issues/1421)) and how long to keep
  original recordings ([#1408](https://github.com/GarethClarridge/crockenhill/issues/1408)).

Search/semantic backfills may launch against the current admitted corpus. Historic completion is
not a launch dependency: as import rounds land (and finally at historic closeout), rerun
stale/idempotent backfills and calibration so newly admitted sermons, songs and service evidence
join the same features.

### Where to find implementation checks

| Scope | Tests and stop conditions |
|---|---|
| Processing, retries and duplicate uploads | [Architecture AM8](ARCHITECTURAL-MAINTAINABILITY-DELIVERY-2026-08-12.md#am8--one-terminal-media-processing-failure-owner) |
| Obsolete commands and readers | [Code quality](CODE-QUALITY-REMEDIATION-2026-07-19.md#removal-checks) |
| Independent replay and quiet speech | [Video §4.9 part 8](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md#8-trial-of-six-and-decision-audit-2026-12-27) |
| Comparison, reviewer evidence and word timings | [Output edge evidence](OUTPUT-EDGE-EVIDENCE-2026-12-25.md) |
| Meeting details, cancellations and visitor journeys | [Newcomer UX](NEWCOMER-UX-BACKLOG-2026-07-11.md) |
| Release and database rehearsals | [Deployment](DEPLOYMENT-IMPROVEMENTS-2026-12-15.md) |

## Import dependencies

| Gate | Evidence before proceeding |
|---|---|
| Local trial | The five unseen services were heard. The next six were a separate trial. Only one automatic sermon initially passed. Resolve [#1554](https://github.com/GarethClarridge/crockenhill/issues/1554) and compare candidates by ear before requesting the [#1467](https://github.com/GarethClarridge/crockenhill/issues/1467) batch decision. |
| Replacement | Reconcile the corrected fields, storage and recovery proof in [#1406](https://github.com/GarethClarridge/crockenhill/issues/1406). Check the independent copy under [#1457](https://github.com/GarethClarridge/crockenhill/issues/1457) before replacing public audio. A held re-cut remains excluded. |
| Publication | Use programme §7 for quarantine and audit, then §8 for each release. Preserve exact membership and the reason for each hold. |
| Weekly restart | Confirm [#1409](https://github.com/GarethClarridge/crockenhill/issues/1409) prerequisites and observe one ordinary upload before processing the backlog. Verify the single-recording repair path before IC8. |

## Active plans

[Deployment improvements](DEPLOYMENT-IMPROVEMENTS-2026-12-15.md) covers release safety, CI time, rollback and media
worker continuity. D1–D6 are live. The rehearsals ([#1372](https://github.com/GarethClarridge/crockenhill/issues/1372), [#1422](https://github.com/GarethClarridge/crockenhill/issues/1422)) and the image pins ([#1422](https://github.com/GarethClarridge/crockenhill/issues/1422)) are
owed, and D7–D8 have not started ([#1423](https://github.com/GarethClarridge/crockenhill/issues/1423)).

**Historic video:** the [focused video plan](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md)
owns execution and acceptance; the [rulings register](HISTORIC-IMPORT-DECISIONS-2026-09-03.md) holds
every ruling in force; the [round runbook](HISTORIC-ROUND-RUNBOOK.md) is the procedure.
The [ensemble follow-up](HISTORIC-VIDEO-ENSEMBLE-DETECTION-2026-09-28.md) carries evaluation ownership;
[talks](TALKS-AND-SHORT-TALK-DETECTION-2026-09-18.md) retains unverified visual/production work.
[Music and silence](MUSIC-AND-SILENCE-DETECTION-2026-09-25.md) remains a design reference;
[song acceptance](HISTORIC-SONG-ACCEPTANCE-MEASUREMENT-2026-10-11.md) owns its measurement protocol.
Nothing here authorises a dispatch, a provider call or a release.

**Outcome review, agreed 2026-11-06:** [Claude handoff and implementation follow-up](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md#11-outcome-review--handoff-for-claude-operator-agreed-2026-11-06).
Weekly stays paused until historic completion. Minimise manual review; judge complete talk/song
outputs, generalisation and operator effort. The register records supersession; the existing
video, audit, round and architecture plans own the remaining work.

**Pre-round review automation (planned 2026-11-06):** [video §4.1d](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md#41d-pre-round-review-automation-build-plan-2026-11-06)
owns the measured queue baseline and RA1–RA6 build sequence: evidence routing, stale-text refresh,
song boundaries/identity, repetition recovery, consequential structure checks and reusable answers.
Talk-type confirmation and other reserved decisions remain explicit; no round or data apply is started.

**Last-round checklist (planned 2026-11-10; the round closed 2026-12-09, so this is a record):** [video §4.1f](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md#41f-making-the-next-round-the-last-review-2026-11-10)
lists what was done or disposed of before the last corpus-wide round (G13), in work packages W1–W19. Do not
start from it. What is still owed from it is carried by video §4.0 (W15) and §4.2 (W17).

**Cut-planner refactor (planned 2026-11-11):** [architecture AM15](ARCHITECTURAL-MAINTAINABILITY-DELIVERY-2026-08-12.md#am15--cut-planner-ordered-typed-rules-over-evidence-loaded-once)
owns the restructuring of the code that places each talk's and song's cut. It changes no cut. All of it
([#1471](https://github.com/GarethClarridge/crockenhill/issues/1471)) was merged before the re-cut batch, so that the batch tests it (G31). Outputs may still
overlap (E27, E28).

**Song and speech boundaries.** [The investigation](OUTPUT-EDGE-INVESTIGATION-2026-12-25.md) records the baseline experiments. [Place cuts from evidence in the recording](OUTPUT-EDGE-EVIDENCE-2026-12-25.md)
records the duration experiments and how to replace arbitrary limits in the shared planner
([#1545](https://github.com/GarethClarridge/crockenhill/issues/1545)). The video plan still owns the re-cut batch and its acceptance.

**Song endings (28 December, repair built).** [Keep talking out of song endings](SONG-ENDINGS-2026-12-28.md) measured a
check on each finished ending ([#1469](https://github.com/GarethClarridge/crockenhill/issues/1469)), which failed its limit, and repaired the step that
removes talking, which cleans 17 of the 41 known faults.

The [post-round audit work package](HISTORIC-VIDEO-POST-ROUND-AUDIT-2026-10-22.md)
records discovery stopped at 45 services on 11-05, supplemental review stopped after 100 services
on 11-06, and a completed 2,127-file decode. Old October and November unfinished review batches
are not resume instructions. Current-output acceptance, semantic audio and delivery remain open;
changed hashes invalidate dependent checks.

| Group | Plan | Verified status | Next independently useful slice |
|---|---|---|---|
| H0 | [Historic incremental convergence](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md) | Six 2024 evenings applied, closed out and published on production, 21 December. Observation passed 22 December. 703 held for real review. G21 stands; the pipeline freeze is lifted (G27); weekly remains paused. | The [import review](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md#21-december-import-review-findings-and-plan): part B is live and its proof on the host is owed; part C's list and rehearsal come before any pipeline-made replacement; part D before the bulk rounds. |
| M0 | [Architecture](ARCHITECTURAL-MAINTAINABILITY-DELIVERY-2026-08-12.md) | AM7 and AM15 shipped on 25 December. AM11 needs scheduled-run observation. | AM3 host proof with [#1406](https://github.com/GarethClarridge/crockenhill/issues/1406), AM-D1 with [#1408](https://github.com/GarethClarridge/crockenhill/issues/1408), AM12 with [#1422](https://github.com/GarethClarridge/crockenhill/issues/1422). AM8–10 wait for historic closeout. |
| H1 | [Sentry error tracking](SENTRY-ERROR-TRACKING.md) | Delivery 1 built 2026-12-25; off until it has a key ([#1432](https://github.com/GarethClarridge/crockenhill/issues/1432)) | Create the EU account and add the key (maintainer, production action 19); sequence caught terminal processing reporting after architecture AM8 |
| M1 | [Code-quality remediation](CODE-QUALITY-REMEDIATION-2026-07-19.md) | WP2 and WP6 done, except `podcast.enabled` (Q3); WP3 done, except two test files; other items open; level 8 | WP4 and WP7 ([#1428](https://github.com/GarethClarridge/crockenhill/issues/1428)), and the decision after the WP8 dead-code trial ([#1517](https://github.com/GarethClarridge/crockenhill/issues/1517)) |
| Product | [Google Analytics enhancement](GOOGLE-ANALYTICS-ENHANCEMENT-2026-06-19.md) | GA1-GA4 shipped; GA6 manual; GA5 optional | Register dimensions/key events in GA4; decide GA5 separately |
| Product | [Talks acceptance and production follow-up](TALKS-AND-SHORT-TALK-DETECTION-2026-09-18.md) | PR1–PR4 recorded landed 09-23/24; separate PR3 evaluation/PR5 transferred to historic work. Implementation history archived 11-06. | Verify remaining visual baselines and production actions; reconcile current talk-type/identity candidates and historic detection acceptance. Do not rebuild the feature from its old plan ([#1414](https://github.com/GarethClarridge/crockenhill/issues/1414)) |
| Product | [Service workbench redesign](SERVICE-WORKBENCH-REDESIGN-2026-07-23.md) | A-D shipped. Orphan partial deleted and the main actions covered by Dusk 2026-12-24 ([#1424](https://github.com/GarethClarridge/crockenhill/issues/1424)) | Visual fixture after design refresh ([#1413](https://github.com/GarethClarridge/crockenhill/issues/1413)) |
| Product | [Design system refresh](DESIGN-SYSTEM-REFRESH-2026-07-20.md) | Ordinals shipped. Wider refresh pending. | Title ordinals are built; the repair of stored titles on production is owed. The combined [style guide](../design-style-guide.md) §B11 lists the other items that still stand; the migration order there replaces Phases 2–5 ([#1413](https://github.com/GarethClarridge/crockenhill/issues/1413)) |
| Product | [Newcomer UX](NEWCOMER-UX-BACKLOG-2026-07-11.md) | O19 built; the rest not started | O17/O20/O21 ([#1368](https://github.com/GarethClarridge/crockenhill/issues/1368)) and O16 ([#1398](https://github.com/GarethClarridge/crockenhill/issues/1398)); neither waits for the newcomer page ([#1400](https://github.com/GarethClarridge/crockenhill/issues/1400)) |
| Product | [Song familiarity](SONG-FAMILIARITY-RATING-2026-07-20.md) | List and detail shipped | Picker badge unscheduled |
| Product | [Song scripture/theme/semantic search](SONG-SCRIPTURE-AND-THEME-SEARCH-2026-07-20.md) | Not started | Exact tagged scripture search first, then themes; embeddings are a later shared foundation ([#1417](https://github.com/GarethClarridge/crockenhill/issues/1417), then [#1418](https://github.com/GarethClarridge/crockenhill/issues/1418)) |
| Product | [Semantic sermon search](SEMANTIC-SERMON-SEARCH-AND-QA-2026-06-18.md) | Not started; old backlog gates cleared | Define/index the already-durable timestamped eligible corpus; do not wait for full archive re-transcription ([#1418](https://github.com/GarethClarridge/crockenhill/issues/1418)) |
| Product | [OBS transcript reuse](LIVESTREAM-TRANSCRIPT-REUSE-FROM-OBS-2026-06-20.md) | Deferred pending real sidecar evidence | Operational live-caption trial + Phase 0 comparison; app plumbing only after go/no-go ([#1421](https://github.com/GarethClarridge/crockenhill/issues/1421)) |

### Supporting records

These support the plans above. They are not worklists, apart from the remaining steps named here.

| Record | What it holds |
|---|---|
| [Remove the old item sync](REMOVE-CHURCH-SERVICE-ITEM-SYNC-2026-12-10.md) | Steps 1–5 done. The production step and the later column drop remain ([#1433](https://github.com/GarethClarridge/crockenhill/issues/1433)) |
| [Service review](SERVICE-REVIEW-2026-12-12.md) | What the December review screen delivered, and the volunteer walkthrough still to run |
| [Hardware video encoding spike](HARDWARE-VIDEO-ENCODING-SPIKE-2026-10-11.md) | Why the Mac's hardware encoder was not enough on its own; cited in `config/media-processing.php` |
| [Historic import findings](HISTORIC-IMPORT-FINDINGS-2026-09-04.md) | September findings; the programme plan supersedes its counts |
| [Review queue causes](HISTORIC-REVIEW-QUEUE-CAUSES-2026-09-03.md) | September survey of why items needed review |
| [Children's-talk speakers](CHILDRENS-TALK-SPEAKER-DECISIONS-2026-09-03.md) | Decided and built 2026-09-03; cited in `TalkSpeakerService` |
| [Speaker identification root cause](SPEAKER-IDENTIFICATION-ROOT-CAUSE-2026-09-03.md) | Diagnosis and the September fixes; cited in the speaker services and production actions |

Move the encoding spike and the two speaker records to the archive in the next change that already
touches `app` or `config`. Moving them alone would change the code revision that import evidence is
bound to.

## Decisions and operator inputs

| Decision/input | Blocks only |
|---|---|
| Create the Sentry EU account and project, and choose where alerts go | Sentry only ([#1432](https://github.com/GarethClarridge/crockenhill/issues/1432)) |
| Approve `laravel/fortify`, and choose codes, passkeys or both | Second step at admin sign-in only ([#1516](https://github.com/GarethClarridge/crockenhill/issues/1516)) |
| Approve or refuse `laravel/ai`, for embeddings only, once Delivery 3 of the song plan has compared it | Search by meaning only ([#1418](https://github.com/GarethClarridge/crockenhill/issues/1418)) |
| Architecture AM-D1 source-recording archive/retention policy | AM1 and the weekly restart decision |
| Code quality Q3 (`podcast.enabled`) and Q4 (level-9 config flip) | Respective code-quality slices only |
| Provide/approve song scripture import columns, theme vocabulary and calibration reports | Corresponding song data/flag flips |
| Trial acceptance, price and dispatch | [#1467](https://github.com/GarethClarridge/crockenhill/issues/1467) only. Publication requires its own decision. |
| Coffee Cup breaks | Calendar portion of [#1558](https://github.com/GarethClarridge/crockenhill/issues/1558) only |
| Keep or drop the dead-code check | WP8 trial complete, [#1517](https://github.com/GarethClarridge/crockenhill/issues/1517) |
| Newcomer photographs, consent, weekly editor and Christianity Explored decision | N3/N4 and O18 ([#1401](https://github.com/GarethClarridge/crockenhill/issues/1401)) only |
| GA4 console access and key-event choice | GA6 |
| Real OBS recordings + LocalVocal sidecars and preferred format | OBS Phase 0/1 |
| Historic operator inputs: review consequential unresolved media questions; recover current-era sources after remeasurement; decide irreducible residue after the post-video census; approve exact era releases and verify the already-decided §8.4 access policy on production | Only the historic programme; see the incremental convergence plan §0 and §10 |

## Recently archived or superseded

- [29 December · sermon 703 rehearsal](../archived-plans/SERMON-703-REHEARSAL-HANDOVER-2026-12-21.md) — The rehearsal ended on 21 December. Programme §0.4 owns disposition. Sermon 703 remains held for review.

- [29 December · song title curation](../archived-plans/SONG-TITLE-CURATION-AND-OPENLP-SYNC-2026-09-22.md) — The maintainer chose OpenLP for corrections in [#1416](https://github.com/GarethClarridge/crockenhill/issues/1416). Do not run the website cleanup or SQLite export.

- [29 December · site search](../archived-plans/SITE-SEARCH-2026-07-20.md) — Both deliveries shipped. Preserve the existing search route and navigation.

- **2026-12-22:** [livestream/OpenLP merge handover](../archived-plans/LIVESTREAM-OOS-MERGE-FIX-HANDOVER-2026-08-28.md)
  (shipped in August) and
  [silent-source exclusion](../archived-plans/SILENT-SOURCE-EXCLUSION-AND-ALERT-VISIBILITY-2026-09-01.md)
  (all seven criteria met).
- **Media-plan evidence cleanup, 2026-11-06:** full pre-cleanup snapshots preserve
  [video execution](../archived-plans/HISTORIC-VIDEO-EXECUTION-RECORD-THROUGH-2026-11-06.md),
  [audit discovery/checkpoints](../archived-plans/HISTORIC-POST-ROUND-AUDIT-EVIDENCE-2026-11-06.md),
  [ensemble implementation](../archived-plans/HISTORIC-ENSEMBLE-IMPLEMENTATION-RECORD-2026-11-06.md),
  [talks implementation](../archived-plans/TALKS-IMPLEMENTATION-RECORD-2026-11-06.md) and
  [ruling narratives](../archived-plans/HISTORIC-RULINGS-REGISTER-SNAPSHOT-2026-11-06.md).
  Current files retain the agreed decisions, unresolved work and evidence owners; archival does
  not certify completion. The Claude handoff remains in video §1.1.
- [OoS email parser redesign](../archived-plans/ORDER-OF-SERVICE-EMAIL-PARSER-REDESIGN-2026-08-19.md)
  — archived 2026-08-21 after Delivery 7 acceptance passed, the semantic parser became the sole
  weekly/historic path, the legacy whole-document path was deleted, and every remaining evaluation
  surface received explicit IC8 retirement ownership. Gate 5 now measures both REV-D2 unattended
  tiers and passes on the recompiled v6 artifact; Email RG-A is unblocked.
- [OoS parser Luna non-inferiority evaluation](../archived-plans/OOS-PARSER-MODEL-EVALUATION-2026-08-17.md)
  — closed 2026-08-18 without a model verdict. Both `effort=none` arms materially disagreed with
  themselves on the same deterministic 30-source sample (nano 24/30; Luna 19/30), so the planned
  non-inferiority inference was refused. Nano remains configured only as the status quo; Luna was
  neither adopted nor rejected; the 536 discordant sources are not adjudicated.
  **Round six then ran the effort arms: `nano/low` is 77.0% at `n = 100` against `none`'s 80.0%, and
  routing stability got *worse*.** Reasoning effort is not the lever; do not run higher efforts or
  another model-only evaluation. The permanent response is now owned by the
  [OoS email parser redesign](../archived-plans/ORDER-OF-SERVICE-EMAIL-PARSER-REDESIGN-2026-08-19.md): narrow semantic
  annotation plus deterministic compilation, measured against IC3 truth rather than another
  whole-document prompt/model comparison.
- [Historic archive final import readiness](../archived-plans/HISTORIC-ARCHIVE-FINAL-IMPORT-READINESS-2026-08-07.md),
  [historic archive readiness remediation](../archived-plans/HISTORIC-ARCHIVE-READINESS-REMEDIATION-2026-07-31.md)
  and [historic import safety remediation](../archived-plans/HISTORIC-IMPORT-SAFETY-REMEDIATION-2026-08-12.md)
  — archived 2026-08-14, superseded by the incremental convergence plan (REV-D1–D4); they remain
  the F/B/HIR finding and FR-D/HIR-D decision evidence record.
- [July 2026 simplification backlog](../archived-plans/JULY-2026-SIMPLIFICATION-BACKLOG-2026-07-05.md)
  — archived 2026-08-12; completed parent decision record.
- [July 2026 simplification closeout](../archived-plans/JULY-2026-SIMPLIFICATION-REMAINDER-2026-07-19.md)
  — complete and archived 2026-12-23. The one-off import tools it handed over stay with IC8
  ([#1434](https://github.com/GarethClarridge/crockenhill/issues/1434)).
- [R8 data convergence correctness](../archived-plans/R8-DATA-CONVERGENCE-CORRECTNESS-2026-07-29.md)
  and [historic archive import/promotion](../archived-plans/HISTORIC-ARCHIVE-IMPORT-AND-PROMOTION-2026-07-24.md)
  — prior art only; their work-package sequences were superseded by the archived 2026-07/08
  historic plans and now by the incremental convergence plan.
- [Local processing portability](../archived-plans/LOCAL-PROCESSING-PORTABILITY-2026-07-28.md)
  — superseded by portable source assertions and Bundle A/B contracts.

## Conventions for active plans

- Open with a dated status, verified against code, and state what cannot proceed without a human.
- Give every PR/slice an observable outcome; infrastructure phases name their first consumer.
- Prefer an independently usable vertical slice. When a dependency is real, name one owner and
  make consumers reference it rather than copying its specification.
- Move completed/superseded plans to `docs/archived-plans/`; do not retain parallel executable
  sequences as “context”. Git history is the detailed archive.
- Work found by an audit gets a GitHub issue with a priority label. Add it to a plan only when it
  needs one.
