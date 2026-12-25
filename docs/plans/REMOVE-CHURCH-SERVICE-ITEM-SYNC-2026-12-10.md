# Remove the old item sync: every item write goes through the projector

*Written 2026-12-10. Status: steps 1–5 done locally on 2026-12-10; step 6 (production) not
started. Follows slice 3 of the
[service review backlog plan](SERVICE-REVIEW-BACKLOG-2026-12-09.md), which moved OpenLP and email
plans onto the evidence projector ("one reconciliation path").*

## What success looks like

- `ChurchServiceItemSyncService` and its test file no longer exist. Nothing else writes service
  items except `ChurchServiceProjectionPersister` (plus the narrow song write-back in
  `MatchSongsFromTranscript`, which keeps its own rule).
- Every live item written after the change carries `source_assertion_hashes`.
- The ingest guard loses its livestream special cases, and the
  `unnormalized_legacy_items` reason can only be raised by rows that genuinely predate evidence.
- Who benefits: the operator. What observably improves: no new "Unnormalized legacy items"
  proposals from livestream runs, and fewer flagged services in the review queue.

## Why

Measured locally on 2026-12-10, counting live rows only:

| Source | With evidence | Without evidence | Services |
|---|---:|---:|---:|
| Livestream | 1,793 | 1,344 | 141 |
| OpenLP | 3,631 | 135 | 17 |
| Email | 0 | 30 | 3 |
| Manual | 0 | 25 | 3 |

Livestream is the only source still producing rows without evidence. In
`LivestreamChurchServiceProjectionService::projectItems()` a run writes the item list twice. It
first ingests its evidence, and the projector rebuilds the list *with* hashes. The old sync then
rewrites the same rows from the run's payloads, and `resolveMetadata()` replaces the metadata
without the hashes. The guard in `IngestChurchServiceSourceRevision::unexplainedLegacyItems()`
only stopped this from raising proposals by special-casing "this run's own rows". That special case
needed four extra rules during slice 3, and `ReconcileSelfProjectedMergeProposalsCommand` exists
only to clean up after it.

The admin save writes twice in the same way: the sync, then a Manual revision that the projector
rebuilds anyway.

## The three callers and what replaces each

| Caller | Today | After |
|---|---|---|
| `LivestreamChurchServiceProjectionService::projectItems()` | Ingest, then sync, then link sections, then `finalize()` with the sync's conflicts | Ingest only. The persister writes the rows, and the section links come from the projected `livestream_service_section_id`. |
| `SaveChurchServiceFromAdmin::execute()` | Sync as Manual, link songs, ingest Manual revision, `finalize()` | Ingest the Manual revision only. The projector already gives Manual authority over every field. |
| `ResolvePendingStructureMerge::acceptIncoming()` | Sync in `replace_mode` | Deleted together with the action. Nothing is parked locally or in production (checked 2026-12-10). This brings forward the read-side retirement that slice 3 deferred to a later release; the column drop still ships separately. |

## What the sync does that must survive

Each row below is a behaviour of the sync that a caller relies on. Step 1 pins each one with a test
against the projector path *before* any deletion. A row marked "verify" may already be covered; the
test settles it either way.

| # | Sync behaviour | Where it must live afterwards |
|---|---|---|
| B1 | Collapses OpenLP's generic custom slide + Bible reading into one reading | OpenLP parser / adapter (verify — slice 3 rule 4 may already cover it) |
| B2 | Resolves catalogue song identity on incoming items | Projector normalisation (already there, revision 4, 2026-08-21) |
| B3 | Fills a blank `song_id` on a planned item from the run's confirmed section (`MatchSongsFromTranscript` relies on this) | Projector field winner for `song_id` (verify) |
| B4 | Clears a section's old item link before re-linking | Persister claims by section (slice 3 rule 2) — verify that a re-detection moving a section to a different item leaves no stale link |
| B5 | A planned item that a person or its own source deleted is not brought back by a run | Projector/persister (verify; regression case: service 785, re-import 18424) |
| B6 | Matching: stable match, then position fallback | Persister claims (two passes, slice 3 rule 2) |
| B7 | Item order: anchors on the plan, or takes the recording's order | Projector ordering (slice 3 rule 3) |
| B8 | Resequences duplicate positions and enforces the active-position unique constraint | Persister (it already offsets positions by 100000 during writes) |
| B9 | Conflicts that open review: `preserved_existing_song`, `preserved_existing_item`, match conflicts, merge evidence (refining pass only) | Projection conflicts. These already stage a proposal; `finalize()` stops taking a `syncResult`. Each conflict type is either mapped to a projection conflict or deleted with a recorded reason. |
| B10 | Provisional pass suppresses conflicts and review state | Same rule applied to projection conflicts in `projectItems()` |
| B11 | Reviewed service: a machine source never writes | Already in the ingest (`reviewed_service` staging reason) |
| B12 | Admin save: the "service changed since you opened it" check, reopening a reviewed service, the inbound-email link, `songLinker->linkForService()` | Kept in `SaveChurchServiceFromAdmin` around the ingest |

## Delivery order

### 1. Pin the behaviours (tests first, no production code changes)

- For B1–B12, write the test against the projector path (`IngestChurchServiceSourceRevision` plus
  the persister). Where it fails, that is the gap step 2 fills.
- Go through `ChurchServiceItemSyncServiceTest` (about 70 cases) and sort each case as **ported**
  (the same behaviour is now tested on the projector path), **obsolete** (it tests the double write
  or `replace_mode`), or **contradicted** (the projector does something different on purpose, with
  the ruling named). The list goes in the PR description. Deleting the file is approved under
  this plan; deleting an individual case is not, unless the case appears in that list.

### 2. Close the gaps in the projector and persister

- Only what step 1 showed to be missing. No new configuration and no compatibility flag.

### 3. Switch the three callers and delete

- `projectItems()`: remove the sync call and its ordering-conflict branch, and take the item ids
  for `linkSectionsToItems()` from the persisted rows. `finalize()` loses its `syncResult`
  parameter.
- `SaveChurchServiceFromAdmin`: ingest only. Keep B12.
- Delete `ResolvePendingStructureMerge`, its inbox entry and its tests. Keep the
  `pending_structure_merge_*` columns until a later release drops them (expand/contract).
- Delete `ChurchServiceItemSyncService` and its test file. Update `HistoricImportRuntimeEvidenceCollector`'s
  path list and the docblocks that cite the sync (`ChurchServiceFormData`, `ServiceItemCatalogueSongResolver`,
  `ServiceStructureValidator`, `MatchSongsFromTranscript`, `OosEmailParserServiceTest`, `AdminChurchServiceTest`).
- Remove the guard's livestream exceptions: the `ServiceSection` lookup by processing id, and the
  livestream branch in `unexplainedLegacyItems()`. Keep the OpenLP/email "rebuilt from its own
  evidence" rule until step 5 has run.
- Delete `ReconcileSelfProjectedMergeProposalsCommand` once step 5 shows it has nothing to clear.

### 4. Rehearse on an isolated copy of local

Same procedure as the slice 3 rehearsal (`storage/scratch/service-review-openlp-evidence-20261210/`):

- Re-project every service with a livestream run, on the new code, in an isolated database.
  Capture the cohort before and after.
- **Pass:** zero live rows without evidence written by the rehearsal; no item lost that a source
  names; matched readings keep their reference and matched hymns their catalogue identity; service
  391 as a regression case; the proposal total does not rise above 1,434 and the cause of every
  new proposal is named.
- No paid calls. Re-projection reads stored sections only; nothing dispatches
  `DetectServiceStructure`.

### 5. Give the existing rows evidence

- Run `ReprojectCurrentEraChurchServicesCommand` as a dry run over the 141 livestream services,
  and read its classifications. Apply only after the operator approves, with a database backup
  first (as on 2026-12-10).
- The 135 OpenLP, 30 email and 25 manual rows are not this plan's work. They need the operator's
  answers or a re-ingested email (slice 3 "Still open").

### 6. Production

- Production has 3 services with 32 rows without evidence, and no parked merges (checked against
  the 2 December dump). The code change ships normally. Step 5 is not needed there unless a
  production dry run finds livestream rows without evidence.

## Outcome (2026-12-10)

### What changed from the steps above

- **The guard keeps its "rebuilt from its own evidence" rule** for all sources until step 5's apply
  has run; only the livestream processing-id lookup is gone. Removing the rule now would stage
  every one of the 1,100 rows step 5 rebuilds.
- **The persister's claims check the observation before trusting a stored identity.** The sync
  rewrote rows in place without their canonical identities, so service 1105's "Welcome" row
  carried "Opening prayer"'s identity and the guard staged rows the run's own evidence rebuilds
  exactly. An identity claim is now refused when the row and the item come from different
  livestream sections. This took the rebuild's held services from 67 to 31.
- **The projector took over two things the sync did.** Policy version 8: a heard reading joins the
  planned reading that contains it or that it contains (21 such pairs in 15 local services), and an
  item's title has its whitespace collapsed (OpenLP catalogue titles carry double spaces).
- **`ServiceItemMergeOrderResolver` was deleted with the sync**, its only caller.
- **`ReconcileSelfProjectedMergeProposalsCommand` was deleted**: its dry run found 0 of 21
  proposals to retire.
- **Step 5 uses a new one-shot command, `service:rebuild-unevidenced-rows`, not
  `service-tracking:reproject-current-era`.** The current-era command applies through the
  persister without the ingest guard, so it would delete the 190 OpenLP, email and manual rows no
  evidence accounts for. The new command rebuilds a service only when it is unreviewed, has no
  pending proposal or projection conflict, every row without evidence is rebuilt from its own
  source's evidence, and no row's title, type, song, section or order changes and no row is added
  or removed. It announces no list change, so it queues no structure re-detection.
- **The sync's merge-evidence review flags are gone and not replaced** (`detected_order_contradicts_plan`,
  `thin_anchor_coverage`, `song_substitution_suspected`, `unexpected_detected_song`). The projector
  keeps what each source says; 225 services still carry the sticky "Incoming service data
  conflicted with existing items." reason from them, which this plan does not clear.
- The app stopped reading `pending_structure_merge_source` and its JSON key on 2026-12-25 (#1433).
  A later contract release drops the column.

### Step 4: rehearsal (isolated copy, `storage/scratch/remove-item-sync-20261210/`)

- **Rebuild:** 114 services rebuildable (1,100 rows), 31 held: 26 with a pending proposal, 4 with
  no source evidence, and 1 whose rebuild would change it (service 1110: "Rejoice" would lose song
  1162, which the sync wrote after the run's last projection). After the apply every item id,
  position, type, title, song and section matched the live database exactly. A second dry run
  found nothing more to rebuild.
- **Every current run projected once** (458 runs) after the rebuild: pending proposals 26 → 23,
  no new kind of question, and 13 services changed, each for a named cause: duplicate readings
  collapse into the planned reading (418, 598, 421); planned titles and readings take the plan's
  title (441, 521, 587, 589, 1012); two services whose stale `unnormalized_legacy_items` proposals
  the claims fix settled gain their plan rows (784, 1012); service 1110's row follows its reused
  section; and two heard songs stay unpaired — run 1164 (service 570) awaits song matching after
  its re-cut, and 1128's "Hymn 900" has only an inferred match (the only song section in the
  corpus named by number alone). Run 1305 fails as before: its payload repeats a superseded
  revision.
- Service 391 is unchanged: 17 rows, all with evidence.

### Step 5: dry run on local

`storage/app/private/service-review/rebuild-unevidenced-rows-dry-run-20261210.json`, identical
to the rehearsal: 114 rebuildable, 31 held as above.

### Step 5: apply on local (approved by the operator, 2026-12-10)

Backup first: `storage/scratch/rebuild-apply-local-20261210/crockenhill-before-apply.sql.gz`.
114 services rebuilt, 1,100 rows given their evidence. Every item id, position, type, title, song,
section and source matched the snapshot taken before; no job was queued (214 parked, as before);
pending proposals stayed at 26; a second dry run found nothing to rebuild. 434 rows without
evidence remain, all in the 31 held services.

**The guard's "rebuilt from its own evidence" rule stays** until those 31 are settled. It is what
lets a held service's run explain its own rows on the next projection (784 and 1012 settled that
way in the rehearsal); removing it now would keep the 26 with pending proposals stuck.

### Tests

The sync's test file was sorted into: replaced by a projector-path test naming the sync test it
replaces (`LivestreamRunAgainstRecordedPlanTest`, 17 tests), already covered by the projector or
ingest tests, or deleted with the behaviour it pinned (the merge-evidence flags, the ordering
constraint escape, the pending-structure-merge resolution). One sync behaviour is deliberately
reversed: a planned song unheard beside an unplanned song heard keeps both and asks nothing.

## Decisions

1. **Decided 2026-12-10 (operator): delete `ResolvePendingStructureMerge` in this plan**, rather
   than in the later release slice 3 deferred it to. Nothing is parked anywhere, and keeping it
   would mean keeping the sync.
2. **Decided 2026-12-10 (operator): this plan lands before the 214 parked
   `ReconcileServiceSections` jobs are released.** Each of those jobs re-projects, and on the
   current code each one would write more rows without evidence.
3. Step 5's apply waits for the operator to read the dry run. **Approved and run 2026-12-10.**
4. **Decided 2026-12-10 (operator): a list change no longer re-detects a run whose detection input
   is unchanged.** Every change to a service's item list queued paid structure re-detection for
   every run on the service; that is how the 214 jobs were parked. Detection reads only the
   planned items, transcript, timeline and RMS log, so
   `ChurchServiceReconciliationDispatcher` now skips a run whose latest banked input
   (`EnsembleReviewGate::inputIsCurrent()`) still matches. A plan that arrives or changes after
   the run still re-detects it, which is what the trigger was built for (March 2026, "re-alignment
   when OoS arrives after livestream processing").
5. **Decided 2026-12-10 (operator):** the 26 pending questions are answered in the review page, one
   by one; the code change is pushed.

## Hazards

- Any commit restarts every queue worker. Commit when no data pass is running.
- Run tests only from the main checkout, and not while a data pass is in flight.
