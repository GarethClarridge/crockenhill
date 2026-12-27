# Plans index

Plans outside the historic import were checked against the code **2026-12-22**. The historic and architecture plans and this
index were brought up to date **2026-12-24**, after a review of the processing code. The whole index was last
reconciled **2026-08-24**. The historic programme's three prior
authorities were superseded by the single
[incremental convergence plan](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md) under
maintainer decisions REV-D1–REV-D4 and archived as evidence records. This directory contains
executable active plans only; completed or superseded decision records live in
`docs/archived-plans/`.

The OoS email-parser redesign is archived and the shared semantic parser is the sole weekly/
historic implementation. The historic programme and video plan are current worklists; their completed execution
journals are archived evidence, not backlog. **Media-plan cleanup, 2026-11-06:** current work and
acceptance were reconciled from recorded evidence; no fresh corpus or production census was run.

## Deploy-time actions

Changes merged in code that still need applying to production by hand live in
[`PROD-ACTIONS-PENDING.md`](PROD-ACTIONS-PENDING.md). Check it after any deploy that
touched `.env` or production data. It is a running list, not a complete audit.

## How to use this index

**Historic import, 21 December.** [Six services are published on production](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md#04-getting-production-complete-the-map-2026-10-16).
The observation passed on 22 December and the deployment hold is lifted.
Weekly processing remains paused. No further whole-video pass.

**Edge faults and better sources, 22 December.** [Video plan §4.9](HISTORIC-VIDEO-DEFECT-DISCOVERY-AND-ACCEPTANCE-2026-08-29.md#49-edge-faults-better-sources-and-the-one-re-cut-batch-2026-12-22)
owns the one re-cut batch ([#1467](https://github.com/GarethClarridge/crockenhill/issues/1467)): fixes live, new source files ready for 55 services, nothing
re-processed. The trial of six waits for the operator's go. Part 6 holds the 23 December readiness review and its order.
**Next, 25 December:** the recordings made since 30 August are on Sonnics and checked. The cut-planner tidy-up, AM15 ([#1471](https://github.com/GarethClarridge/crockenhill/issues/1471), register G31), and clips for services with no sermon ([#1505](https://github.com/GarethClarridge/crockenhill/issues/1505)) were merged on 25 December. Five of the new recordings were then processed and heard with nothing published (R24), and the faults they showed are fixed. Next: replay the closing-prayer fix ([#1541](https://github.com/GarethClarridge/crockenhill/issues/1541)), listen to a sample of songs ([#1470](https://github.com/GarethClarridge/crockenhill/issues/1470)) and check finished cuts automatically ([#1469](https://github.com/GarethClarridge/crockenhill/issues/1469)), then the trial of six on the operator's go.

**The import only orchestrates the weekly logic (operator, 24 December, register G30).** There should be as little separate logic as
possible, so a fix goes into the code both use. [#1503](https://github.com/GarethClarridge/crockenhill/issues/1503) lists where the code falls short: [#1504](https://github.com/GarethClarridge/crockenhill/issues/1504) (done 25 December) was needed before weekly
services restart, and [#1505](https://github.com/GarethClarridge/crockenhill/issues/1505) (also done) before the re-cut batch.

**Post-round service review (2026-12-09).** The [service review backlog plan](SERVICE-REVIEW-BACKLOG-2026-12-09.md) owns the weekly pipeline and workbench changes to bring the local backlog of 1,948 attention entries below 100 outstanding human decisions. Its follow-on, [remove the old item sync](REMOVE-CHURCH-SERVICE-ITEM-SYNC-2026-12-10.md), routes livestream runs and admin saves through the evidence projector so that no new item is written without evidence.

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
| Public metadata keyword search and `/search` | `SITE-SEARCH` | Semantic sermon search later swaps only the sermon-archive ranking branch; site-wide search remains deterministic metadata search |
| Shared `EmbeddingServiceInterface`, `VectorMath`, embedding config and `themes` table, and whether embeddings use `laravel/ai` | `SONG-SCRIPTURE-AND-THEME-SEARCH` | Semantic sermon search consumes these contracts and adds only sermon chunks/pivots |
| Song title cleanup, genuine alternative titles and naming ownership across OpenLP sync | [Song title curation](SONG-TITLE-CURATION-AND-OPENLP-SYNC-2026-09-22.md) | Search and historic matching consume effective names; historic relinking/publication remain with the historic plans |
| Timestamped sermon indexing and semantic sermon ranking | `SEMANTIC-SERMON-SEARCH` | It consumes durable current/historic artifacts but does not alter acquisition or promotion |
| Future live OBS sidecars | `LIVESTREAM-TRANSCRIPT-REUSE` | Never a historic-import shortcut; invalid/missing sidecars fall back to the normal full-service transcriber |
| Brand tokens, shared component variants and broad visual baselines | `DESIGN-SYSTEM-REFRESH` | Feature plans own their information architecture, copy and behaviour; rebase onto final tokens |

## What to work on next

The order is in GitHub issues, not here: [P1 now](https://github.com/GarethClarridge/crockenhill/issues?q=is%3Aopen+is%3Aissue+label%3AP1),
[P2 next](https://github.com/GarethClarridge/crockenhill/issues?q=is%3Aopen+is%3Aissue+label%3AP2),
[P3 later](https://github.com/GarethClarridge/crockenhill/issues?q=is%3Aopen+is%3Aissue+label%3AP3).
A plan with no open issue is not scheduled.

Each plan's issues are linked here or from its row below. The two largest plans have several:

- **Historic import:** new recordings to try first ([#1468](https://github.com/GarethClarridge/crockenhill/issues/1468)), the re-cut batch ([#1467](https://github.com/GarethClarridge/crockenhill/issues/1467)) with its checks on finished cuts ([#1469](https://github.com/GarethClarridge/crockenhill/issues/1469))
  and on songs ([#1470](https://github.com/GarethClarridge/crockenhill/issues/1470)), clips for services with no sermon ([#1505](https://github.com/GarethClarridge/crockenhill/issues/1505)), fixes before the second publishing batch ([#1406](https://github.com/GarethClarridge/crockenhill/issues/1406)), the remaining batches
  ([#1407](https://github.com/GarethClarridge/crockenhill/issues/1407)), weekly processing ([#1409](https://github.com/GarethClarridge/crockenhill/issues/1409)) and what it needs first ([#1504](https://github.com/GarethClarridge/crockenhill/issues/1504), [#1473](https://github.com/GarethClarridge/crockenhill/issues/1473), [#1456](https://github.com/GarethClarridge/crockenhill/issues/1456)), new transcription models ([#1472](https://github.com/GarethClarridge/crockenhill/issues/1472)), older transcripts ([#1420](https://github.com/GarethClarridge/crockenhill/issues/1420)) and removing the import tools
  ([#1434](https://github.com/GarethClarridge/crockenhill/issues/1434)). [#1503](https://github.com/GarethClarridge/crockenhill/issues/1503) covers making the import run the weekly process. The deferred 2003–2013 audio recordings are [#1419](https://github.com/GarethClarridge/crockenhill/issues/1419).
- **Architecture:** AM1 [#1408](https://github.com/GarethClarridge/crockenhill/issues/1408), AM7 [#1425](https://github.com/GarethClarridge/crockenhill/issues/1425), AM8–AM10 [#1431](https://github.com/GarethClarridge/crockenhill/issues/1431) with [#1506](https://github.com/GarethClarridge/crockenhill/issues/1506) and [#1507](https://github.com/GarethClarridge/crockenhill/issues/1507) (which includes deleting both shadow modes, G32), AM12 [#1422](https://github.com/GarethClarridge/crockenhill/issues/1422),
  AM13 [#1423](https://github.com/GarethClarridge/crockenhill/issues/1423), and AM15 [#1471](https://github.com/GarethClarridge/crockenhill/issues/1471). The issues for AM4a, AM5, AM6, AM11 and AM14 are closed.
  AM3's remaining work is part of [#1406](https://github.com/GarethClarridge/crockenhill/issues/1406).

### What each piece waits for

These are technical dependencies, not priorities.

- **Newcomer path** ([#1400](https://github.com/GarethClarridge/crockenhill/issues/1400)) and **site search** both change the header. Do one, then the other. Neither owns
  a header refactor.
- **Site search:** architecture AM5 and Delivery 1 are done, so only the complete `/search` page with its header entry
  ([#1412](https://github.com/GarethClarridge/crockenhill/issues/1412)) is left. It needs no embeddings or new dependency.
- **Song search:** exact scripture-reference search and curated theme browsing come before any
  semantic infrastructure. The song familiarity picker follows its list and detail pages ([#1371](https://github.com/GarethClarridge/crockenhill/issues/1371)).
- **Visual consolidation:** the style guide's migration order (§B11) follows the public header and page
  work. Then create and approve the service-workbench Playwright baselines once, against final tokens.
- **Shared semantic layer:** the song plan owns the generic embedding foundation; song semantic
  search and sermon semantic indexing build on it independently. Site Search Delivery 1, which the
  sermon archive's `q` ranking branch needed, was built on 23 December.
- **Waiting for a decision, so no issue yet:** GA5 Measurement Protocol, newcomer photographs (N3) and
  weekly content (N4).
- **Sentry** ([#1432](https://github.com/GarethClarridge/crockenhill/issues/1432)): built on 25 December. It sends nothing until the maintainer creates the EU account and adds the key. Do
  not merge it during an import round or re-cut batch, because adding a package changes the code revision.
- **Unused-code check** ([#1517](https://github.com/GarethClarridge/crockenhill/issues/1517)): tried on 25 December; nothing deleted. Waits for the maintainer to decide whether to keep it.
- **Issues that start with a decision:** a second step at admin sign-in ([#1516](https://github.com/GarethClarridge/crockenhill/issues/1516), which has no plan), live captions ([#1421](https://github.com/GarethClarridge/crockenhill/issues/1421)) and how long to keep
  original recordings ([#1408](https://github.com/GarethClarridge/crockenhill/issues/1408)).

Search/semantic backfills may launch against the current admitted corpus. Historic completion is
not a launch dependency: as import rounds land (and finally at historic closeout), rerun
stale/idempotent backfills and calibration so newly admitted sermons, songs and service evidence
join the same features.

## Parallel programme and maintenance lanes

```text
HISTORIC Email+OpenLP RG-A ──> thin round/video fixes ──> video ──> hymn ──> rounds/releases ──> IC8
            │
            └── current-era source back-fill after production remeasurement

OOS PARSER D0-D5 deterministic build ──> D6 paid evaluation ──> D7 approved shared cutover
                 └── consumes IC3 truth; does not own or block historic rounds by omission

ARCHITECTURE AM1-AM5/AM11 safety ────────────────────────────────────────────> independent value
ARCHITECTURE AM8-AM10 permanent processing ──> waits for historic closeout unless a gate requires it
ARCHITECTURE AM15 cut planner (#1471, done) ──> five new services (done) ──> trial of six ──> re-cut batch (#1467) ──> weekly
SHARED CODE (G30) #1505 before the re-cut batch (done); #1504 before weekly (done)

CODE QUALITY WP3 / independent WP4 slices ─> PHPStan level-9 sessions/flip
```

None of these lanes blocks public product work except where a plan explicitly says so.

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

**Song and speech boundaries (25 December).** [Place cuts from evidence in the recording](OUTPUT-EDGE-EVIDENCE-2026-12-25.md)
records the duration experiments and how to replace arbitrary limits in the shared planner
([#1545](https://github.com/GarethClarridge/crockenhill/issues/1545)). The video plan still owns the re-cut batch and its acceptance.

The [post-round audit work package](HISTORIC-VIDEO-POST-ROUND-AUDIT-2026-10-22.md)
records discovery stopped at 45 services on 11-05, supplemental review stopped after 100 services
on 11-06, and a completed 2,127-file decode. Old October and November unfinished review batches
are not resume instructions. Current-output acceptance, semantic audio and delivery remain open;
changed hashes invalidate dependent checks.

| Group | Plan | Verified status | Next independently useful slice |
|---|---|---|---|
| H0 | [Historic incremental convergence](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md) | Six 2024 evenings applied, closed out and published on production, 21 December. Observation passed 22 December. 703 held for real review. G21 stands; the pipeline freeze is lifted (G27); weekly remains paused. | The [import review](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md#21-december-import-review-findings-and-plan): part B is live and its proof on the host is owed; part C's list and rehearsal come before any pipeline-made replacement; part D before the bulk rounds. |
| M0 | [Architectural maintainability delivery](ARCHITECTURAL-MAINTAINABILITY-DELIVERY-2026-08-12.md) | AM3 Delivery 1 landed 12-21 and Delivery 1b (logs that outlast a release) 12-23; 1b's proof on the host is owed before the second historic round. AM2, AM4a, AM4b, AM5, AM6 and AM14 are done, AM11 is built and AM12 is partly done; the rest is not started. The immediate safety lane and post-G9 permanent-core lane are explicitly separated. AM8–AM10 were reviewed 12-24 ([#1506](https://github.com/GarethClarridge/crockenhill/issues/1506), [#1507](https://github.com/GarethClarridge/crockenhill/issues/1507)). **AM15 (cut planner)** is planned; nothing built | All of AM15, starting with AM15.0 ([#1471](https://github.com/GarethClarridge/crockenhill/issues/1471)), before the re-cut batch. Only AM-D1 is still to be decided |
| H1 | [Sentry error tracking](SENTRY-ERROR-TRACKING.md) | Delivery 1 built 2026-12-25; off until it has a key ([#1432](https://github.com/GarethClarridge/crockenhill/issues/1432)) | Create the EU account and add the key (maintainer, production action 19); sequence caught terminal processing reporting after architecture AM8 |
| M1 | [Code-quality remediation](CODE-QUALITY-REMEDIATION-2026-07-19.md) | WP2 and WP6 done, except `podcast.enabled` (Q3); WP3 done, except two test files; other items open; level 8 | WP4 and WP7 ([#1428](https://github.com/GarethClarridge/crockenhill/issues/1428)), and the WP8 dead-code trial ([#1517](https://github.com/GarethClarridge/crockenhill/issues/1517)) |
| Product | [Google Analytics enhancement](GOOGLE-ANALYTICS-ENHANCEMENT-2026-06-19.md) | GA1-GA4 shipped; GA6 manual; GA5 optional | Register dimensions/key events in GA4; decide GA5 separately |
| Product | [Talks acceptance and production follow-up](TALKS-AND-SHORT-TALK-DETECTION-2026-09-18.md) | PR1–PR4 recorded landed 09-23/24; separate PR3 evaluation/PR5 transferred to historic work. Implementation history archived 11-06. | Verify remaining visual baselines and production actions; reconcile current talk-type/identity candidates and historic detection acceptance. Do not rebuild the feature from its old plan ([#1414](https://github.com/GarethClarridge/crockenhill/issues/1414)) |
| Product | [Service workbench redesign](SERVICE-WORKBENCH-REDESIGN-2026-07-23.md) | A-D shipped. Orphan partial deleted and the main actions covered by Dusk 2026-12-24 ([#1424](https://github.com/GarethClarridge/crockenhill/issues/1424)) | Visual fixture after design refresh ([#1413](https://github.com/GarethClarridge/crockenhill/issues/1413)) |
| Product | [Design system refresh](DESIGN-SYSTEM-REFRESH-2026-07-20.md) | Not started; mostly superseded 2026-11-17 | Title ordinals are built; the repair of stored titles on production is owed. The combined [style guide](../design-style-guide.md) §B11 lists the other items that still stand; the migration order there replaces Phases 2–5 ([#1413](https://github.com/GarethClarridge/crockenhill/issues/1413)) |
| Product | [Newcomer UX](NEWCOMER-UX-BACKLOG-2026-07-11.md) | O19 built; the rest not started | O17/O20/O21 ([#1368](https://github.com/GarethClarridge/crockenhill/issues/1368)) and O16 ([#1398](https://github.com/GarethClarridge/crockenhill/issues/1398)); neither waits for the newcomer page ([#1400](https://github.com/GarethClarridge/crockenhill/issues/1400)) |
| Product | [Site search](SITE-SEARCH-2026-07-20.md) | Delivery 1, sermon search, built 2026-12-23 ([#1411](https://github.com/GarethClarridge/crockenhill/issues/1411)) | Delivery 2: a complete linked `/search` release ([#1412](https://github.com/GarethClarridge/crockenhill/issues/1412)) |
| Product | [Song familiarity](SONG-FAMILIARITY-RATING-2026-07-20.md) | List and detail pages built; picker badge not started | List/detail as one usable release ([#1371](https://github.com/GarethClarridge/crockenhill/issues/1371)); picker badge can follow independently |
| Product | [Song title curation and OpenLP sync](SONG-TITLE-CURATION-AND-OPENLP-SYNC-2026-09-22.md) | Planned 2026-09-22; direction revised to one-off local correction and manual SQLite export back to authoritative OpenLP; no data changed | ST1 inventory, ST2 number/identity protection, local cleanup/research, then ST5 verified export and round trip ([#1416](https://github.com/GarethClarridge/crockenhill/issues/1416)) |
| Product | [Song scripture/theme/semantic search](SONG-SCRIPTURE-AND-THEME-SEARCH-2026-07-20.md) | Not started | Exact tagged scripture search first, then themes; embeddings are a later shared foundation ([#1417](https://github.com/GarethClarridge/crockenhill/issues/1417), then [#1418](https://github.com/GarethClarridge/crockenhill/issues/1418)) |
| Product | [Semantic sermon search](SEMANTIC-SERMON-SEARCH-AND-QA-2026-06-18.md) | Not started; old backlog gates cleared | Define/index the already-durable timestamped eligible corpus; do not wait for full archive re-transcription ([#1418](https://github.com/GarethClarridge/crockenhill/issues/1418)) |
| Product | [OBS transcript reuse](LIVESTREAM-TRANSCRIPT-REUSE-FROM-OBS-2026-06-20.md) | Deferred pending real sidecar evidence | Operational live-caption trial + Phase 0 comparison; app plumbing only after go/no-go ([#1421](https://github.com/GarethClarridge/crockenhill/issues/1421)) |

### Supporting records

These support the plans above. They are not worklists, apart from the remaining steps named here.

| Record | What it holds |
|---|---|
| [Remove the old item sync](REMOVE-CHURCH-SERVICE-ITEM-SYNC-2026-12-10.md) | Steps 1–5 done. The production step and the later column drop remain ([#1433](https://github.com/GarethClarridge/crockenhill/issues/1433)) |
| [Service review](SERVICE-REVIEW-2026-12-12.md) | What the December review screen delivered, and the volunteer walkthrough still to run |
| [Sermon 703 rehearsal](SERMON-703-REHEARSAL-HANDOVER-2026-12-21.md) | Completed 2026-12-21; outcome is in programme §0.4 |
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
| Architecture D1 source-recording archive/retention policy | Architecture AM1 only |
| Code quality Q3 (`podcast.enabled`) and Q4 (level-9 config flip) | Respective code-quality slices only |
| Provide/approve song scripture import columns, theme vocabulary and calibration reports | Corresponding song data/flag flips |
| Fresh operational OpenLP database and manual installation of the verified corrected SQLite copy | Song title ST5 handoff; inventory and local rehearsal can proceed |
| Newcomer photographs/consent, weekly editor, Christianity Explored decision | N3/N4 and O18 ([#1401](https://github.com/GarethClarridge/crockenhill/issues/1401)) only |
| GA4 console access and key-event choice | GA6 |
| Real OBS recordings + LocalVocal sidecars and preferred format | OBS Phase 0/1 |
| Historic operator inputs: review consequential unresolved media questions; recover current-era sources after remeasurement; decide irreducible residue after the post-video census; approve exact era releases and verify the already-decided §8.4 access policy on production | Only the historic programme; see the incremental convergence plan §0 and §10 |

## Recently archived or superseded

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
