# July 2026 Simplification — closeout plan

> **Archived 2026-12-23: complete.** R14 folded the five flat Livewire suites into their
> component-owned homes ([#1373](https://github.com/GarethClarridge/crockenhill/issues/1373),
> [#1426](https://github.com/GarethClarridge/crockenhill/issues/1426)) and R15 closed this tracker.
> R8 and R12 were never completed here: the historic plan's closeout (IC8,
> [#1434](https://github.com/GarethClarridge/crockenhill/issues/1434)) still owns those deletions,
> and `AGENTS.md` still lists them as not to be invested in. The text below is the plan as it stood.

> **Status (checked 2026-12-22): only R14 and R15 remain.** R1–R11 are complete. R13 was settled on
> 2026-12-10, when `f3455d80f` deleted both pieces of code it asked about. R14's five flat suites
> still exist: 115 tests, of which
> [#1373](https://github.com/GarethClarridge/crockenhill/issues/1373) covers the two sermon suites.
>
> The former parent backlog is now an
> [archived decision record](JULY-2026-SIMPLIFICATION-BACKLOG-2026-07-05.md).
> This file is deliberately self-contained for the remaining work.
>
> **Ownership correction:** R8 and R12 are not work packages in this plan any more. Historic
> acquisition, Email/OpenLP/video convergence, hymn evidence, Bundle A/B promotion and every
> import-related one-shot retirement are owned exclusively by
> [incremental convergence plan](../plans/HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md)
> (which superseded the final-readiness and readiness-remediation plans on 2026-08-14; where this
> document says "G9/WP10" read its **historic closeout / IC8**). Its rounds
> decide when those tools can be deleted. Do not reconstruct that operation from
> this plan or its archived parent.
>
> **Agents must not:** run production commands; add coverage to the five legacy flat test suites;
> change the staged-merge policy without measured evidence; or hold R14/R15 behind the historic
> import, which is now a separate programme.
>
> **Consumers of this plan's output.**
> [Architectural maintainability](../plans/ARCHITECTURAL-MAINTAINABILITY-DELIVERY-2026-08-12.md) depends on
> three outcomes here and owns none of them:
>
> - **R13b** produces the `ChurchServiceItemSyncService` caller/evidence decision that AM's EX-H
>   consumes when defining the single canonical-writer target.
> - **R14** should precede AM6 (admin side-effect authorisation classification), so AM6 never adds
>   assertions to a flat suite that R14 is folding in. AM6 waits for R14; **R14 does not wait for AM6.**
> - **R15** owns the `AGENTS.md` refresh, including deleting the stale R9/R10 do-not-invest entries.
>   R15 closes independently and **must not be held for any AM package.**

## Outcome

Close the July simplification programme without keeping an active tracker full of completed work:

1. make an evidence-based keep/simplify decision for the two deferred church-service seams;
2. fold the five duplicate Livewire suites into their component-owned homes; and
3. archive this closeout plan after its own work is complete.

## Disposition of the former R-items

| Items | Disposition |
|---|---|
| R1-R7 | Complete 2026-07-20/21 |
| R8 | Delegated to historic readiness G9/WP10; no deletion is authorised here |
| R9-R11 | Complete 2026-07-21; their PHPStan/workbench gates are released |
| R12 | Delegated to historic readiness; the old paragraph and runbook are superseded |
| R13 | Settled 2026-12-10: both seams deleted by `f3455d80f` |
| R14 | Open here and unblocked: five duplicate-suite fold-ins |
| R15 | Open here: archive this tracker after R14 |

The detailed implementation history remains in git and the archived parent record. It is omitted
here so completed/delegated instructions cannot be mistaken for current work.

## Recommended delivery order

R14, then R15. R14 is independent of the historic import.

## R13a — staged structure-merge decision

> **Settled 2026-12-10: deleted.** `ResolvePendingStructureMerge` went in `f3455d80f` and nothing in
> `app` writes a pending merge any more. The `pending_structure_merge_*` columns are still read. Their
> removal is owned by [the item-sync plan](../plans/REMOVE-CHURCH-SERVICE-ITEM-SYNC-2026-12-10.md). The
> original question is kept below for reference.

**Question:** does the pending-structure-merge workflow still earn its complexity under the
primary pipeline?

1. **Query the evidence that already exists; do not wait for future services.** Pending-merge
   proposals, review state and operator decisions are persisted, so the question is answerable now
   over the accumulated live-path history. Scope the query to weekly-path revisions and exclude bulk
   historic staging, whose source ordering differs — that is a *filter on existing rows*, not a
   reason to start a new observation period.
2. If, and only if, the accumulated live-path history contains too few merge events to distinguish
   "rare and uniform" from "varied", record that as the finding and **decide `keep` on insufficient
   evidence**. A workflow that has not been exercised enough to characterise is not one to delete.
   Do not convert this into an open-ended wait.
3. From persisted proposals/review state and operator decisions, record:
   - how often a pending merge was raised;
   - the source pairing and reason;
   - whether the operator accepted incoming, kept current or edited manually; and
   - whether the choice changed any publication outcome.
4. Prefer an existing read-only query/report. Add durable instrumentation only if the current data
   cannot answer the question; do not create a one-shot command merely to count it once.
5. Append the measured totals and decision here:
   - **simplify** when the workflow is rare and the operator consistently accepts the same policy;
     the follow-up PR may apply that policy automatically, retain `needs_review` plus a readable
     diff reason, and delete only machinery made unreachable; or
   - **keep** when real choices vary or the workflow prevents wrong canonical state. Record why and
     close the item without refactoring.

The measurement note is a complete deliverable even when the decision is “keep”, including when
“keep” is reached on insufficient accumulated evidence. R13a is answerable from current data and
must not block R15.

## R13b — `ChurchServiceItemSyncService` reassessment

> **Settled 2026-12-10: deleted** in `f3455d80f`. Every item write now goes through the evidence
> projector. The original question is kept below for reference.

This is a separate decision from R13a and does not wait for it.

Separate the **current pre-G9 decision** from the **permanent post-G9 target**. Historic-readiness
may temporarily justify compatibility callers/writers; it must not make them permanent by inertia.
Record whether the intended steady state is one path from immutable source revision through
`ChurchServiceProjector`/its persister to canonical items, and name the historic G9/WP10 deletion
trigger for any caller that is retained only for the import window.

1. Enumerate current callers and classify each responsibility: source projection, manual editing,
   catalogue-song resolution, merge application or compatibility-only behaviour.
2. Verify whether livestream projection still needs full merge authority and whether cross-source
   song-title matching still fires in production-shaped tests.
3. Choose one outcome:
   - **keep as one service** when splitting would duplicate ordering/identity rules;
   - **extract a pure resolver/policy** only where at least two callers genuinely share it; or
   - **delete a dead branch** after proving it has no caller and no retained evidence contract.
4. Add focused characterisation tests only for surviving behaviour touched by an implementation
   PR. A “keep” decision needs no new tests.

Append the caller map, evidence and decision here before any code change.

## R14 — duplicate-suite fold-ins

This work is unblocked. The legacy files are
deletion-scheduled, so port missing assertions; do not polish or extend them in place.

| Legacy flat file | Component-owned home |
|---|---|
| `tests/Feature/Livewire/Admin/EditSermonTest.php` | `tests/Feature/Livewire/Admin/Sermons/EditSermonTest.php` |
| `tests/Feature/Livewire/Admin/ListSermonsTest.php` | `tests/Feature/Livewire/Admin/Sermons/` |
| `tests/Feature/Livewire/AdminUserTest.php` | `tests/Feature/Livewire/Admin/Users/` |
| `tests/Feature/Livewire/AdminMeetingTest.php` | `tests/Feature/Livewire/Admin/Meetings/` |
| `tests/Feature/Livewire/AdminChurchServiceTest.php` | `tests/Feature/Livewire/Admin/ChurchServices/` |

For each file, in its own green commit:

1. diff every test method against the component-owned suites;
2. port only behaviour not already covered, placing cross-cutting trait/invariant coverage in its
   single structural home;
3. run the focused old and new suites together before deletion;
4. delete the flat file in the same commit; and
5. run PHPStan, Pint and the full parallel suite before merge.

Re-diff `AdminChurchServiceTest.php` rather than relying on the July inventory: the service
workbench and historic-import programme both changed church-service behaviour after this item was
first drafted. New workbench/familiarity tests belong only in the namespaced suites.

After the fold-ins, confirm `AGENTS.md` still states the durable conventions: one suite per
component, tests deleted with their subject, one integrity home, and eval manifests for
probabilistic seams. Amend it only if a rule is missing; do not duplicate rules already present.

## R15 — closeout

R15 depends only on R14, not on the historic import.

1. R13's decisions are recorded above.
2. Confirm all five flat suites are gone and the full suite is green.
3. Update `docs/plans/README.md` and `docs/README.md`.
4. Move this file to `docs/archived-plans/` with a dated completion header.

Historic one-shot cleanup remains visible in its own plans until their G9/WP10 closes; it is not a
reason to keep this simplification tracker active.

## Quality gates

For every code PR: focused PHPUnit coverage first; `vendor/bin/sail composer phpstan` at zero;
`vendor/bin/sail bin pint --dirty`; full `vendor/bin/sail artisan test --parallel --compact`.
Dusk is required only if an R13 implementation changes browser behaviour.
