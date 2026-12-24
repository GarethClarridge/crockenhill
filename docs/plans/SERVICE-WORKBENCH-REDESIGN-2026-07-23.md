# Service workbench redesign — closeout plan

> **Status (2026-12-24): feature delivered; the visual baselines remain.** The information
> architecture and backend status contract shipped in `98dd4cab5` and `473ba42c9`. Do not reopen
> that implementation as a redesign project. The orphan partial is deleted and the main actions have
> browser tests ([#1424](https://github.com/GarethClarridge/crockenhill/issues/1424)). Defer only the
> visual fixture until the design-system refresh has stabilised the shared admin shell.

## Delivered contract

The service workbench now provides:

- one page heading and a compact service identity;
- one truthful rollup status, explanation, and next action;
- one chronological `<ol>` service record combining plan and recording evidence;
- neutral plan-only/recording-only provenance rather than treating every unmatched row as an error;
- visible transcript evidence and contextual review/publication actions;
- a collapsed **Technical processing details** disclosure for run IDs, steps, diagnostics, and
  destructive upload removal;
- source-coverage guidance for OpenLP and email plans;
- responsive row stacking, stable `wire:key` values, and authorised Livewire actions.

The old alignment-table partial family was removed. The plan does not own review predicates,
publication eligibility, extraction policy, matching, or run-supersession rules.

New feature assertions belong in `tests/Feature/Livewire/Admin/ChurchServices/`. Do not add to the
legacy flat `tests/Feature/Livewire/AdminChurchServiceTest.php`; the simplification closeout plan
owns folding that suite into the namespaced tests.

## Delivery 1 — delete the orphaned header partial

**Done 2026-12-24.** `processing-run-header.blade.php` had no Blade include, PHP reference or test
reference. The delete button under Technical processing details had already replaced it.

## Remaining delivery 2 — prove browser behaviour

**Done 2026-12-24, except one keyboard check.** `tests/Browser/ChurchServiceWorkbenchTest.php`
covers, with factory data and fixed dates:

- editing the plan, saving it and returning to the read view;
- reaching, opening and closing Technical processing details by keyboard;
- confirming an upload's deletion, which leaves another service's upload alone, and cancelling one.

Answering review questions is covered by the other `ChurchService*` browser tests, mostly by clicking.
Not covered: opening a review row and using its action by keyboard alone. Merge and publication stay
optional, and only where a fixture can make them deterministic and reversible.

Keep browser assertions behavioural; appearance belongs to Playwright.

## Remaining delivery 3 — lock the visual result

**Depends on design-system refresh Phases 2–5.** The dependency avoids approving a baseline that is
immediately invalidated by the planned admin-shell, component, typography, and screenshot-runner
changes.

After those phases land:

1. add a deterministic Playwright workbench fixture;
2. capture desktop and mobile states with a stable date, transcript excerpts, clean rows, one real
   attention row, and a failed-run summary;
3. keep UUIDs and relative timestamps out of the screenshot region;
4. review row density, transcript readability, focus styling, warning-colour restraint, and narrow
   viewport wrapping;
5. assert only the minimal interaction needed to expose a screenshot state—Dusk remains the owner
   of behaviour.

## Existing PHP/Livewire coverage to preserve

The namespaced suites and rollup-query tests must continue to prove:

- exactly one `<h1>` and no duplicate Back action;
- `ProcessingFailed` precedence without an old failure overriding a better surviving run;
- plan-only, recording-only, processing, failed, completed, and multiple-run rendering;
- OpenLP/email source guidance;
- unmatched recording rows are neutral unless a real review predicate applies;
- transcript excerpts are visible without a disclosure;
- static rows are not buttons and actionable rows retain correct ARIA;
- technical detail is collapsed but available;
- edit, review, merge, publication, replacement-upload, and delete actions remain admin-authorised.

Primary homes:

- `tests/Feature/Livewire/Admin/ChurchServices/ShowChurchServiceTest.php`
- `tests/Feature/Livewire/Admin/ChurchServices/ServiceFlowRowRenderingTest.php`
- `tests/Feature/Queries/ChurchServiceRollupQueryTest.php`

## Completion criteria

This plan closes when:

1. the orphan partial is deleted (done);
2. the highest-value workbench interactions have deterministic Dusk coverage (done, except the
   review-row keyboard check above);
3. the post-refresh desktop/mobile Playwright baselines are approved; and
4. the relevant focused tests, PHPStan, Pint, full parallel suite, and Dusk suite pass.

If the design refresh is cancelled rather than delayed, Delivery 3 becomes immediately executable
against the current design. Do not keep this plan open indefinitely for an abandoned dependency.

**Who benefits:** operators and volunteers reviewing Sunday services.

**What observably improves:** the delivered workbench stops carrying dead markup, its critical
keyboard workflows are regression-tested, and its stable post-refresh layout has visual baselines.
