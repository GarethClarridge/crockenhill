# Code-Quality Remediation Plan — Phase 9 follow-through

> **Comprehensive reconciliation (2026-08-12).** The live code still matches the open mechanical
> findings: `AiServiceProvider` retains its two silent fallbacks, both audio transcription methods
> retain the `'unknown'` processing-id default, all 12 bare Google Calendar PHPStan ignores remain,
> `spatie/laravel-data` still has eight extending DTOs, and PHPStan remains at level 8. The only
> completed slices remain WP2.1 and WP6.1.
>
> Ownership is now narrower. Historic/convergence one-shot retirement is exclusively Gate G9/WP10
> of the two historic-readiness plans; it is not WP5 here and must not be scheduled from this file.
>
> **Coordination with [architectural maintainability](ARCHITECTURAL-MAINTAINABILITY-DELIVERY-2026-08-12.md):**
> AM9 (transcription/transcript-storage split) overlaps **WP2.5**'s `'unknown'` processing-id
> defaults, and AM11 (calendar sync) overlaps **WP2.7**'s Google Calendar PHPStan-ignore typing.
> Either side may land first — WP2.5 and WP2.7 are explicitly *not* held for AM. Whichever lands
> second marks the other item complete rather than redoing it. Do not batch these into one diff.
> The archived simplification parent is context only. R9-R11 are complete, so level-9 remediation
> sessions may start at level 8; maintainer Q4 blocks only the final `level: 9` config flip.
>
> **Recommended delivery:** WP2's fail-closed bindings/signature/config fixes plus WP6.2 first;
> WP3 and approved WP4 slices independently; level-9 sessions next; dependency refreshes in their
> own maintenance PR, never mixed with behavioural remediation. WP4a is
> done (25 December 2026, #1428).

> **WP2 and WP6 are DONE (2026-12-24, #1427), except `podcast.enabled` in WP2.3, which waits for
> Q3, and WP2.8, which WP1 owns.** The 2026-08-12 reconciliation above predates this. Next: the
> last two files of WP3, the approved WP4 slices and WP7 (#1428). WP4 was settled on 31 December 2026.

> **WP2.1 and WP6.1 are DONE (2026-07-24).** The `#[Computed]` call-syntax bug is fixed and guarded
> by a regression test that was proven to fail against the old code. See the completion notes in
> WP2.1 and WP6 for what was verified.
>
> WP1 remains a routine update rather than a security emergency; its original premise was a stale
> local vendor tree (see the WP1 correction note). This is the implementation plan for
> every finding in the Phase 9 code-quality review
> ([../reviews/july-2026-simplification/code-quality-review-2026-07-19.md](../reviews/july-2026-simplification/code-quality-review-2026-07-19.md)
> — "the findings doc"; F-numbers below refer to it). It is written to be executed by an agent
> with no prior context: every item names its files, steps, tests, and acceptance check.
>
> **Dependencies:** none on the
> [simplification closeout plan](../archived-plans/JULY-2026-SIMPLIFICATION-REMAINDER-2026-07-19.md),
> which completed on 2026-12-23. WP7's former R9-R11 gate is satisfied.
> Read `AGENTS.md` before starting any work package.
>
> **Agents must not, without maintainer input:** (a) keep the WP8 packages after the trial —
> dependency changes need approval per AGENTS.md, and only the trial is approved; (b) enable `Model::shouldBeStrict()` outside
> the WP4b survey procedure; (c) flip PHPStan to level 9 before Q4; (d) delete
> `config/podcast.php`'s `enabled` key before maintainer answers open question Q3; (e) run any
> production command or delete any historic/convergence one-shot.
>
> **Maintainer answers needed** (each blocks only the item that cites it):
> - **Q3:** Should the podcast feed route be gateable by config, or delete the unread
>   `podcast.enabled` key? (Recommendation: delete.) → WP2 step 4.
> - **Q4:** Sign-off on the final level-9 config flip with no baseline. The remediation sessions
>   themselves can proceed first while CI remains pinned at level 8.

## Work-package overview and sequencing

| WP | What | Kind | Blocked by |
|---|---|---|---|
| WP1 | Routine dependency refresh (includes medialibrary and the former WP2.8 list; no security emergency) | mechanical | dependency-change approval/review |
| WP2 | **DONE 2026-12-24, except `podcast.enabled` (Q3).** Mechanical sweep: computed-property fix (2.1 DONE 2026-07-24), provider bindings, dead config, small idiom residue (F6.1, F2.3, F3.3, F2.6, F2.7, F2.2, F1.3, F5.3) | mechanical | — |
| WP3 | **DONE 2026-12-25, except two test files (see WP3).** PHPUnit mock-notice sweep (F4.2) | mechanical, wide | — |
| WP4 | **Settled 2026-12-31; 4b waits for the maintainer.** Judgment items: laravel-data removal, Eloquent strict-mode survey, test-env branch inversion, thumbnail test speed, js-yaml override, `validationRules()` relocation (F2.4, F6.2, F2.5, F4.3, F5.2, F2.2a) | design | per-item, see below |
| WP5 | **Removed from this plan** — historic readiness G9/WP10 owns one-shot retirement | external | historic G9 |
| WP6 | **DONE 2026-12-24.** Regression nets: query-count assertions (6.1 DONE 2026-07-24) + computed-call structural test (F6.1 guard, §5 opportunity) | mechanical | WP2 item 1 |
| WP7 | PHPStan level-9 ratchet in clustered sessions (F1.1, F1.3 completion) | design | Q4 blocks only final config flip |
| WP8 | Dead-code detector: one trial, then keep or drop ([#1517](https://github.com/GarethClarridge/crockenhill/issues/1517); added 2026-12-24) | trial | **DONE 2027-01-01.** The check was dropped and the 28 items that only tests used were deleted |

WP2+WP6 as one PR stack; WP3 and WP4 items independently as answers/approvals arrive; WP7 can
start after that stack; WP1 is a separate maintenance PR and need not block the quality fixes.

## Quality gates (every PR, from AGENTS.md)

`vendor/bin/sail artisan test --compact --parallel` (focused per change, full before merge, first
run captured with `tee`) · `vendor/bin/sail composer phpstan` at 0 errors ·
`vendor/bin/sail bin pint --dirty --format agent` · `vendor/bin/sail artisan dusk` only where
noted (WP2 item 1 touches the public sermons page). All commands run through Sail; if a
full-suite run drowns in `getaddrinfo for mysql failed` errors, that is Docker container DNS
breakage — fix with `vendor/bin/sail down && vendor/bin/sail up -d`, do not debug the tests.

---

## WP1 — spatie/laravel-medialibrary version bump (F5.1) — downgraded from urgent 2026-07-20

> **Correction (2026-07-20):** F5.1's premise was wrong. `composer.lock` has carried
> **11.23.1** — which includes both CVE fixes (patched in 11.23.0 per the GitHub advisories) —
> since commit `ac2ced40f` (2026-07-03), so production (which installs from the lock) was never
> exposed during the review period. The review's `composer audit` read 11.22.1 from a **stale
> local vendor tree**; `composer audit` audits installed packages, not the lock. Fixed
> 2026-07-20 by running `vendor/bin/sail composer install` — audit is now clean with no code or
> lock change. Lesson: verify version claims against `composer.lock` (and prod), not local
> `composer show`/`composer audit` output.

What remains is routine drift. Consolidate it with the former WP2.8 dependency sweep so there is
one dependency-only PR, not two plans for the same lockfile change:

1. Re-resolve the approved patch/minor Composer and npm packages, including
   `spatie/laravel-medialibrary`; no new major and no new package.
2. Focused tests: `vendor/bin/sail artisan test --compact --parallel --filter=Media` plus the
   meeting/page media suites (`--filter=Meeting`).
3. Run the frontend build, relevant tool smoke checks and full project gates; `composer audit`
   stays clean. Record any deliberately deferred major separately.

## WP2 — Mechanical sweep (one PR stack; commits in this order)

### 2.1 Livewire `#[Computed]` call-syntax fix (F6.1) — the perf bug — **DONE 2026-07-24**

> **Completion note (2026-07-24).** All ten call sites converted to property access; ten was the
> true count (the plan's prose said "nine"). The 3× claim was **confirmed empirically**, not just
> asserted: with the bug temporarily reintroduced, the new WP6.1 guard reported
> `select count(*) … from sermons where content_type = ?` → 3 and the 24-row browse `SELECT` → 3.
> With the fix, every query in a browse render runs exactly once.
>
> Three things the plan did not anticipate:
>
> 1. **The staleness check found a real hazard, and it was fixed.** `dispatchMetadataUpdate()` reads
>    `seoTitle`/`seoDescription`/`seoCanonical` *before* render, and all five mutating hooks call
>    it. Livewire can batch several `wire:model.live` updates into one request, in which case an
>    earlier hook would memoize the SEO strings and a later hook would dispatch that stale copy.
>    Fixed by `unset($this->seoTitle, $this->seoDescription, $this->seoCanonical)` at the top of
>    `dispatchMetadataUpdate()` — one place rather than five, and it covers the Blade
>    `@js($this->seoTitle)` read too. `sermons` needs no unset: nothing reads it before render.
> 2. **The `@property-read` docblocks became load-bearing.** Property access resolves types through
>    the class docblock, so PHPStan level 8 immediately failed on `BrowseSermons`' two option
>    properties (declared `array<int, …>`, methods return `list<…>`). Fixed by tightening the
>    annotations, not by casting.
> 3. **`ShowChurchService`'s two computeds live in the `ReviewsServiceSections` trait**, which had
>    no `@property-read` block at all. Added there rather than on the component, so future consumers
>    inherit it. `preacherOptions()` genuinely was not a `list` — it `filter()`s before `map()`, so
>    its keys were gapped (a JSON-object-not-array hazard in the Livewire payload). Both methods
>    rewritten to `array_map` over the underlying array, matching `BrowseSermons`' existing idiom.
>
> Gates: pint clean · PHPStan 0 errors · full parallel suite 5552 passed / 17203 assertions / 0
> failures (the 124 PHPUnit notices are WP3's pre-existing backlog, unchanged) · Dusk 47 passed.

Livewire memoizes computed properties only on **property access** (`$this->sermons`); method
calls (`$this->sermons()`) re-execute the body. Measured effect: `/christ/sermons` runs its
count/rows/preachers/scripture-passages query block 3× per request.

Sites to convert from `$this->name()` to `$this->name` (all confirmed `#[Computed]`):

- `app/Livewire/Sermons/BrowseSermons.php` lines 139 (`sermons()`), 142 (`enabledBooks()`),
  145 (`enabledChapters()`), 146–148 (`preacherOptions()`, `seriesOptions()` — line 148 calls
  both again), 222 and 238 (`sermons()` inside `presentedSermons()`/the JSON-LD presenter).
- `app/Livewire/Admin/ChurchServices/ShowChurchService.php` lines 67–68
  (`sectionTypeOptions()`, `preacherOptions()`).

Re-grep before editing — line numbers drift:
`grep -rnE '\$this->(sermons|enabledBooks|enabledChapters|preacherOptions|seriesOptions|sectionTypeOptions)\(\)' app/Livewire resources/views/livewire`

**Staleness check (do this, don't skip):** `BrowseSermons`'s `updated*` hooks (lines ~65–93)
mutate filter properties and call `resetPage()` before render. With memoization now effective,
verify no computed property is *read* earlier in the same request cycle than a mutation that
should invalidate it — in particular trace `dispatchMetadataUpdate()`: if it reads `seoTitle`/
`seoDescription`/`seoCanonical`/`sermons` before `resetPage()` has taken effect, add
`unset($this->sermons, $this->seoTitle, …)` at the top of the mutating hooks (Livewire's
documented cache-bust idiom). If nothing reads computeds before render, no unsets are needed.

Tests: extend the existing browse-page feature coverage with a query-duplication assertion (see
WP6.1, which lands in the same PR). Run Dusk (`vendor/bin/sail artisan dusk`) — this touches the
public sermons page render path.

### 2.2 `AiServiceProvider` binding consistency (F2.3) — **DONE 2026-12-24**

> **Completion note.** Both bindings now throw on an unknown name. Accepted: analysis `mock`,
> `openai`; transcription `mock`, `local`, `openai`. A blank value still means OpenAI in both, as it
> always has, so no working setting changes meaning. Leaving the variable out still gives `mock`,
> the default in `config/media-processing.php` (this plan said the default was `openai`).

`app/Providers/AiServiceProvider.php`: two bindings diverge from the family idiom
(`match` + `InvalidArgumentException` on unknown config value, as used by
`ServiceTranscriptionInterface` and `ServiceStructureInterface` at lines 50–73):

- `SermonAnalysisInterface` (lines 30–38): if/else, silent fallback to the paid
  `SermonAnalysisService` on typos.
- `TranscriptionServiceInterface` (lines 40–48): `match` but with a silent `default =>` arm.

Convert both to explicit `match` arms (`'mock'`, `'local'` where applicable, `'openai'`) with a
throwing default, message style copied from line 57–59. **Behaviour note:** this makes an
unrecognised `media-processing.analysis.service` / `media-processing.transcription.service`
value throw instead of silently billing OpenAI — that is the point. Check `.env.example` and
`config/media-processing.php` defaults name a valid value (`openai`), and update any provider
test that asserted the fallback (`grep -rn "AiServiceProvider" tests`).

### 2.3 Dead config keys (F3.3) — **DONE 2026-12-24, except `podcast.enabled` (Q3)**

> **Completion note.** Both calendar blocks are deleted. **The thumbnail `ffmpeg` block is live and
> stays:** `FrameExtractionService` reads the whole `thumbnail-generation` array, then
> `ffmpeg.path`, `ffmpeg.threads` and `ffmpeg.timeout`, so the grep below finds nothing and deleting
> the block would stop every thumbnail. Only its unread `probe_path` went, with the equally unread
> `processing.memory_limit`.

Delete, then re-verify each with the grep shown:

- `config/calendar.php`: the whole `performance` block (~line 63) and whole `google` block
  (~line 75). The live `GOOGLE_CALENDAR_ID` read is `services.google.calendar_id` in
  `config/services.php` — do not touch that. Verify: `grep -rn "calendar.performance\|calendar.google" app tests resources routes` → 0 hits.
- `config/thumbnail-generation.php`: the `ffmpeg` block (lines ~11–13). The live ffmpeg path is
  `media-processing.video.ffmpeg_path`. Verify: `grep -rn "thumbnail-generation.ffmpeg" app tests` → 0.
- `config/podcast.php`: `enabled` — **only after maintainer answers Q3** (recommendation:
  delete; the feed route has never been gated). If the answer is "make it gate", instead add the
  check in `PodcastFeedController` + a feature test for the disabled state.

### 2.4 `SermonRepository::getExistingSeries()` exception narrowing (F2.6) — **DONE 2026-12-24**

`app/Services/Public/SermonRepository.php` (catch at ~line 237): narrow
`catch (\Exception)` to `catch (\Illuminate\Database\QueryException)` so only DB-level failures
degrade to an empty series list; anything else propagates. Keep the `Log::warning`. Do **not**
sweep the other ~100 broad catches — the media-pipeline ones are deliberate resilience.

### 2.5 Drop `$processingId = 'unknown'` defaults (F2.7) — **DONE 2026-12-24**

> **Completion note.** The default is gone from the interface and all three implementations, not
> only `AudioTranscriptionService`: callers are typed to the interface. This also completes step 5
> of AM9 in the architectural maintainability plan.

`app/Services/Media/Audio/AudioTranscriptionService.php` lines 71 and 189: make `$processingId`
a required `string` parameter. Verified callers all pass it explicitly
(`MatchSongsFromTranscript:488`, `TranscribeSpeechSegments:214`, `TranscribeAudio:74`) — re-grep
`-e "transcribe("` before editing. Update any test that relied on the default.

### 2.6 `Sermon::$fillable` stale comments (F2.2) — **DONE 2026-12-24**

`app/Models/Sermon.php` lines ~118–154: delete the historical comments of the form
`// Renamed from 'filename' for consistency` and similar migration narration. Keep any comment
stating a *current* constraint (e.g. the integer-bounding security comment in
`validationRules()` stays).

### 2.7 `GoogleCalendarSyncService` ignore identifiers (F1.3, minimal form) — **DONE 2026-12-24**

> **Completion note.** All 12 were still needed: 11 `property.notFound`, one `if.alwaysTrue`. They
> use `@phpstan-ignore <identifier> (<reason>)`, not the `-next-line` form below: PHPStan treats an
> identifier after `@phpstan-ignore-next-line` as a comment and still hides every error there.

`app/Services/Calendar/GoogleCalendarSyncService.php` has 12 bare
`/** @phpstan-ignore-next-line */` comments (lines ~57–191). For each, run phpstan without the
ignore to learn the identifier, then rewrite as
`@phpstan-ignore-next-line <identifier> (<one-clause reason>)`. Do **not** attempt full typing
of the Google payloads here — that belongs to WP7 session 3.

### 2.8 Routine dependency bumps (F5.3)

Owned by WP1. Do not create a second lockfile PR from this section.

## WP3 — PHPUnit mock-notice sweep (F4.2)

> **Status (2026-12-25, #1428):** 195 tests gave the notice; 11 still do, all in
> `tests/Feature/Services/LegacySermonImporterTest.php`, which is on the do-not-invest list and goes
> when the importer does. No opt-out attribute was used. After that, `failOnPhpunitNotice="true"` in
> `phpunit.xml` would make the suite fail on a new one.

124 PHPUnit 13 "mock without expectations" notices. Enumerate per directory (compact mode hides
them): `vendor/bin/sail php vendor/bin/phpunit tests/<dir> --display-all-issues --no-progress`
for `tests/Unit`, `tests/Integration`, `tests/Feature` (the last is large — run per subfolder if
slow). For each flagged test:

1. If the double never gets `shouldReceive`/`expects` → replace `createMock`/`Mockery::mock`
   with `createStub()` (PHPUnit) or keep Mockery but add
   `#[AllowMockObjectsWithoutExpectations]` only where a shared fixture genuinely serves both
   styles.
2. While there, delete or strengthen constructor-only tests
   (`it_can_be_instantiated_in_test_environment` in `AudioCompressionServiceTest` is the known
   example — a test asserting only "no exception on new" adds nothing; PHPUnit-guidelines rule
   "do not remove tests without approval" applies to files, so *strengthen* rather than delete
   where in doubt, and list any outright deletions in the PR description).
3. Skip any one-shot tests explicitly owned by historic G9—port useful assertions to their surviving
   homes rather than polishing doomed tests.

Acceptance: full-suite notice count reported in the PR (target ≤ a handful of justified
`#[AllowMockObjectsWithoutExpectations]` sites); zero behaviour changes.

## WP4 — Judgment items (independent; each its own small PR)

### 4a. Drop `spatie/laravel-data` (F2.4) — **DONE 25 December 2026 ([#1428](https://github.com/GarethClarridge/crockenhill/issues/1428))**

On 24 December there were nine classes: the eight below and `SongTitleHygieneReport`. [#1508](https://github.com/GarethClarridge/crockenhill/issues/1508) deleted one of
them, `SpeakerMatchResult`, on 25 December. [#1428](https://github.com/GarethClarridge/crockenhill/issues/1428) names a use of `toArray()` that searching for the class name misses;
[#1509](https://github.com/GarethClarridge/crockenhill/issues/1509) deleted it. Only `SermonAnalysis` still needed its own `toArray()`.

Evidence (July): 8/56 `app/Data/` classes extend `Spatie\LaravelData\Data` (`SermonAnalysis`,
`SongTitleMatch`, `LivestreamSegment`, `LivestreamProcessingResult`, `SpeakerMatchResult`,
`SpeakerEmbeddingResult`, `SongCatalogSyncReport`, `SermonMetadata`); zero `::from()` calls,
zero validation calls, four validation attributes total. Procedure:

1. For each class that is left: `grep -rn "<Class>" app tests` and check instance usage for inherited
   behaviour — chiefly `->toArray()` / `->all()` / array-casting. Add a hand-written
   `toArray()` (match current output shape exactly — write a characterisation test per class
   first: instantiate, `toArray()`, assert snapshot) and remove `extends Data`; convert the four
   `Required`/`Max` attributes to plain PHPDoc (they were never enforced — nothing calls
   validation).
2. `composer remove spatie/laravel-data`; delete `config/data.php`.
3. Watch `LivestreamSegment` specifically (cast-adjacent) and confirm its Eloquent serialization
   does not rely on laravel-data behaviour.
4. Full gates. R10 has already removed the song-cluster casts; do not restore or account for them.
5. Afterwards, optionally do the `app/Data/` domain-subfolder reorganisation (platform review
   F6) in a separate PR so files move once. Apply the namespace-move checklist from AGENTS.md /
   the R5 instructions (explicit `use`, external siblings, moved files' own siblings, Blade
   inline FQCNs, then full suite).

### 4b. `Model::shouldBeStrict()` survey (F6.2) — survey first, decide second — **SURVEYED 31 December 2026 (#1428); not turned on**

> **Result: outcome B.** The full suite (14,572 tests) ran once with all three checks on, logging each
> violation instead of throwing, so that one failure could not hide the next. It found 35 places in `app/`
> covering 15 relations or columns. This is a floor: only code that tests run is seen, and Laravel reports
> lazy loading only on models loaded more than one at a time.
>
> | What | Where (number of places) |
> |---|---|
> | Lazy loading, 26 places | `ServiceSection.processingLog` (13), `ServiceSection.churchServiceItem` (5), `ChurchServiceItemAssertion.sourceRecord` (3), `MediaProcessingLog.churchService` (2), `MediaProcessingLog.sermon` (1), `Sermon.latestProcessingLog` (1), `Sermon.publishedServiceSection` (1) |
> | Reading a column that was not loaded, 7 places | `Sermon` `thumbnail_generated_at` and `updated_at` (`SermonStorageService::thumbnailVersion()`), `transcript_file_path` and `video_file_path` (accessors on the model); `ChurchServiceItemAssertion` `id` and `song_id` (`ChurchServiceProjector`); `User.updated_at` (`ConvergeHistoricChurchService`) |
> | A value silently thrown away, 2 places | `Page.sort_order` in `PageFormData`: the column is not fillable. The editor has no field for it, so nothing anyone types is lost today |
>
> One finding is worth a look whatever is decided. `ChurchServiceConvergenceBundleImporter` builds assertions
> with `exists = true` and no `id`, and Eloquent's `is()` then treats any two of them as the same model.
> `ChurchServiceProjector::fieldDecisions()` uses `is()` to say which source supplied each field, so in that
> path every source may be credited with every winning field. The effect on stored data was not traced.
>
> **For the maintainer:** fix these a few at a time, turning the checks on in the testing environment first,
> or drop the idea.

1. Branch; add `Model::shouldBeStrict(! app()->isProduction());` to
   `AppServiceProvider::boot()`.
2. Full parallel suite with `tee`; collect every `LazyLoadingViolationException` /
   missing-attribute / silently-discarded error.
3. Outcome A (clean or a handful of fixable violations): fix them, keep the flag, note each fix.
   Outcome B (violations are widespread): write the list into a short decision note appended to
   this plan and ask the maintainer whether to fix incrementally (flag on in `testing` env only
   first) or drop the idea. Do not merge a red suite.

### 4c. Invert the two `environment('testing')` branches (F2.5) — **DONE 31 December 2026 (#1428)**

> **Completion note.** All three branches are gone, so tests run the same code as the live site.
> `StorageAdapterHelper::createFFMpeg()` always returns FFmpeg (a test that needs none fakes the helper, as
> several already did), and the `RequiresFfmpeg` trait went with the null it guarded. `SitemapService` uses the
> test token whenever one is set. `VideoSegmentationService` takes an optional `FFProbe`, like
> `ExtractedMediaDurationProbe`, so its made-up test metadata is deleted and its two tests now check real
> behaviour with a fake probe. The three `AppServiceProvider` hooks stay.

- `app/Services/Processing/StorageAdapterHelper.php:234` and
  `app/Services/Public/SitemapService.php:229`: replace the env check with an injected/config
  seam — read the surrounding code to pick the natural one (a config key the test sets, or a
  constructor collaborator the test fakes). The pattern to copy is whatever Phase 18 used when
  it removed the same smell elsewhere (`git log --grep="environment" --oneline` to find it).
- R10 has landed but `VideoSegmentationService` still contains a testing-environment branch. Include
  it in the same survey: replace it only if a natural injected/config seam exists; otherwise record
  why it remains. Leave the three documented `AppServiceProvider` hooks alone.

### 4d. Thumbnail test-render speed (F4.3) — **DONE 31 December 2026 (#1428): test moved, sizes kept**

> **Completion note.** Step 1 is done: `ThumbnailCanvasComposerTest` is now in `tests/Integration/Services`.
> Step 2 is **leave it**. The four thumbnail test files took 93 seconds in serial on a shared machine, which the
> parallel run spreads across workers. A small test canvas would need the live site's 1280x720 constants to
> become settings, and the composer tests check exact pixels (the foreground's top edge at 50 and right edge at
> 1229, the title near 43), from layout sizes that are rounded to whole pixels. Smaller canvases would mean
> looser checks.

The 11 slowest tests (5–12 s each) are full-resolution GD renders in
`ThumbnailGenerationServiceTest`, `ThumbnailGenerationServiceCandidateTest`, and
`Tests\Unit\Services\ThumbnailCanvasComposerTest`. Two independent moves:

1. Re-home `ThumbnailCanvasComposerTest` from `tests/Unit` to `tests/Integration` (it renders
   canvases; "Unit" is a lie the suite layout tells).
2. Introduce a test-profile canvas size: a `thumbnail-generation.canvas` config the tests set to
   a proportionally-scaled small geometry, with pixel assertions rewritten as ratios. **Only do
   this if the assertions scale cleanly** — if the composer's layout maths has absolute-pixel
   branches, record that in the PR and keep full-size renders (accepting the ~80 s serial cost)
   rather than weakening assertions.

### 4e. js-yaml override (F5.2) — **NOT NEEDED, checked 31 December 2026 (#1428)**

> **Completion note.** No override was added and the lock file is unchanged. `@lhci/cli` and `@lhci/utils`
> are now 0.17.0, which asks for `js-yaml` ^5.5.0; the only copy in `package-lock.json` is 5.6.0.
> `npm audit` no longer lists js-yaml. It does list a high-severity advisory for `ws` 8.0.0 to 8.23.3, which is
> a routine update for WP1, not part of this item.

Dev-only moderate DoS via `@lhci/cli → @lhci/utils → js-yaml@3.14.2`. Check
`npm view @lhci/cli versions` for a release bumping js-yaml; if none, add a `package.json`
`overrides` entry pinning `js-yaml` ≥ 3.15 **under the @lhci scope only**, then run the
Lighthouse CI workflow once (or its local equivalent) to prove @lhci still parses its config.
If it breaks, revert and record "accepted risk: dev-only tooling" here.

### 4f. `Sermon::validationRules()` relocation (F2.2a) — lowest priority — **KEEP, 31 December 2026 (#1428)**

> **Completion note.** It stays on the model. It has one caller outside tests, `SermonFormData`, and a static
> `validationRules()` on the model is how this app's models already do it. Moving only this one would add a
> class and make `Sermon` the odd one out, without removing any complexity.

Optional finish of the model slim-down: move the 56-line static into a dedicated
`App\Models\Rules\SermonValidationRules` (or a Form Request if all consumers are HTTP — check
callers: `grep -rn "validationRules" app`). Skip entirely if consumers span Livewire + API +
jobs and the move adds a class without removing complexity — record "keep" here if so.

## WP5 — Historic/convergence one-shot retirement — external ownership

No executable work remains here. The final-readiness and readiness-remediation plans own the
operation, exact closeout, rollback window and G9/WP10 retirement release. This plan neither names
deletion gates nor duplicates their checklist. Revisit the code-quality finding only after those
plans report the tools deleted.

## WP6 — Regression nets (lands with WP2.1)

1. **Query-duplication assertion** — **DONE 2026-07-24**.
   `BrowseSermonsTest::browsing_runs_each_listing_query_only_once` captures every query of a
   `Livewire::test(BrowseSermons::class)` render via `DB::listen()`, keys them by SQL + bindings,
   and asserts no key repeats. The "no identical query more than once" form was chosen over a
   pinned count, as the plan allowed — the count is not stable across filter combinations. The
   guard was verified by temporarily reverting the two `$this->sermons()` call sites: it failed
   with both offending queries at count 3, which is the F6.1 measurement reproduced as a test.
2. **Computed-call structural test** — **DONE 2026-12-24**, in
   `tests/Integration/Livewire/ComputedPropertiesAreReadAsPropertiesTest.php`. It found one call made
   since WP2.1, `$this->preacherOptions()` in `ReviewsServiceSections::updatedSpeakerEdits()`, now a
   property read. The original instruction: alongside
   `tests/Integration/Livewire/Traits/AdminLivewireComponentsUseTraitTest.php`, add a test that
   reflects over `app/Livewire` classes, collects method names carrying
   `Livewire\Attributes\Computed`, and asserts no `$this-><name>()` call syntax appears in the
   component source or its Blade view (simple token/regex scan of the files is fine — the goal
   is preventing regression of the whole class of bug, and a string scan catches it).

## WP7 — PHPStan level-9 ratchet (F1.1) — sessions unblocked; flip gated on Q4

Current state: level 8, 0 errors, empty `phpstan-baseline.neon` (keep it empty — no baseline
entries at any point; that is the ratchet's value). The July count is obsolete after R9-R11 and
the historic programme's large additions. Re-run the trial and plan from the current clusters;
do not quote or target the old estimate:

`vendor/bin/sail php vendor/bin/phpstan analyse --level=9 --memory-limit=2G --no-progress --error-format=raw > /tmp/l9.txt`
then aggregate: `cut -d: -f1 /tmp/l9.txt | sort | uniq -c | sort -rn`.

Fix in bounded sessions, each ending with the full quality gates at level 8. The clusters below
are starting points, not a promise that the current report still has four equal batches. Q4 is
needed only before the final config flip:

1. **Session 1 — typed job payloads** (the bug-adjacent cluster): `SendCompletionNotification`
   (~36 errors: give the notification payload a `@phpstan-type` array shape or a small DTO at
   the dispatch site), `SubmitToProcessing`, `MoveSermonToPrivateStorage`,
   `SermonMetadataIntegrationService`, `MetadataExtractionService`. Rule from the phpstan
   preamble: fix underlying types, no `@var` overrides, no casts-to-silence.
2. **Session 2 — Livewire + read path**: typed URL-bound properties in `BrowseSongs` (~14) and
   siblings; `SermonRepository` pluck generics; `PodcastFeedService`; `SermonApiController`.
3. **Session 3 — external payload boundaries**: `GoogleCalendarSyncService` full typing (delete
   the 12 ignores WP2.7 annotated); `ApiBibleClient`; `StructureEvaluateCommand` (44), which **stays** (successor regression mechanism
   per the remainder plan) so it must be typed, mostly `config()`/JSON casts.
4. **Session 4 — media-services remainder + the flip**: whatever survives in
   `app/Services/Media/**` post-R10/R11 (ffmpeg param casts, `file_exists` on mixed, etc.);
   then set `level: 9` in `phpstan.neon`, run `vendor/bin/sail composer phpstan` → must be 0,
   and update the AGENTS.md quality-gate line if it names the level.

Level 10 (1,248 errors at trial): **do not attempt**; reassess after level 9 has held for a few
weeks of normal development.

## Removal checks

For [#1509](https://github.com/GarethClarridge/crockenhill/issues/1509) and [#1511](https://github.com/GarethClarridge/crockenhill/issues/1511) · 29 December 2026

Check scheduled commands, queued payloads, deployment scripts and recovery procedures as well as
direct callers. Never run an obsolete repair to test reachability. Respect the IC8 exclusions in
[AGENTS.md](../../AGENTS.md). A retained recovery dependency blocks that deletion only.

For each format, record the environment, date, reader, current writer and read-only count.
Treat missing access or an unrecognised variant as unresolved. Compare with the open PR before
starting a second change. Test the current format and all retained variants. Leave the post-import
group until [#1407](https://github.com/GarethClarridge/crockenhill/issues/1407). Verify the surviving audit and a representative read after each removal.

## WP8 — Dead-code detector trial

Tracked in [#1517](https://github.com/GarethClarridge/crockenhill/issues/1517). The maintainer agreed to one trial on 24 December 2026. Keeping the check is a separate decision.

`shipmonk/dead-code-detector` (1.6.1 that day) is a PHPStan extension that lists methods, constants and
properties nothing uses. Laravel and Livewire support comes from `amarucci/phpstan-laravel-deadcode` (0.3.0: one
author, four releases), so read its source before installing it.

1. Wait for [#1508](https://github.com/GarethClarridge/crockenhill/issues/1508)–[#1512](https://github.com/GarethClarridge/crockenhill/issues/1512), which already list much of what it would find.
2. Install both as development packages on a branch, outside an import round or re-cut batch. Run them from a
   separate PHPStan config, so that the normal check does not change during the trial.
3. Mark each finding as real, a false alarm, or already owned. Skip the one-shot tools that [#1434](https://github.com/GarethClarridge/crockenhill/issues/1434) deletes.
   Before deleting a method, look for uses in Blade, config, queue payloads and scheduled commands.
4. Record the counts here. Keep the check only if the false alarms can be excluded by a few general rules, not
   a baseline: `phpstan-baseline.neon` stays empty. Otherwise remove both packages.

**Result, 25 December 2026.** Both packages were run on a throwaway copy of the code, so neither was ever in this
repository's `composer.json`. The add-on's source was read first: it only reads files, and runs nothing when installed.

The run covered the app, routes, config, database, scripts and tests, and reported anything used only by tests. It gave
339 findings. 42 are import or detector-evaluation tools, left out. That leaves 297, too many to be the small job
agreed, so **nothing was deleted**. They were sorted by kind, not checked one by one:

| Findings | What they are |
|---|---|
| 116 | False alarms of four kinds: `$tries`, `$timeout` and similar on queued jobs (46), Livewire form classes, which the add-on doesn't read (30), factory methods that tests use (38), and `$implicit` on validation rules (2) |
| 55 | Probably real: the name appears nowhere else in the app, templates, JavaScript, routes, config or scripts. 34 are still used by tests, and at least three of those are test controls on mock services, so should stay |
| 126 | Not judged. Includes unused factory and test helpers (26), `validationRules()` methods that only tests call (10), and at least one false alarm: `MediaUpload::checkProcessingStatus()` is called from JavaScript |

**Time:** the normal check took 30 and 52 seconds in two runs on a shared machine. Adding the detector to it cost 7 to 9
seconds, but then gave 694 findings, 356 of them constructors that Laravel calls. The run used above includes
the tests, which removes those, and takes about 1 minute 45 seconds as a separate step.

**Recommendation: don't keep it on every pull request.** General rules could remove most of the 116, but not the
single cases like the JavaScript one, and those would need a list of exceptions. It does find real leftovers, so it is
worth running by hand once in a while. **The maintainer decides.** The 55 were then checked, as below.

**The probably-real findings, checked one by one, 30 December 2026.** The run was repeated the same way on a copy of
the current code, which was then deleted: 343 findings, of which 53 are probably real (#1510 and #1520 removed code
in between). Each was searched for in Blade, JavaScript, config, routes, scripts, queued jobs and commands.

| Findings | What happened |
|---|---|
| 16 | **Deleted.** Nothing anywhere used them, tests included: `reasonCount`, `hasImportedService`, `planByKey`, `ProcessingStep::tryFromString`, `getProcessingIdFromSermon`, `getLongestSpeechSegment`, three `PageImagePresenter::headingImage*Url` methods, `OutputEdgeAnswers::$ownerTitle`, `SOUND_REASON_KINDS`, `shouldExposeVideoThumbnail`, `getLastModified`, `hasBlockingReviewFlag`, the factory state `onDate`, and the Livewire action `MediaUpload::uploadMedia` |
| 1 | Kept: the factory state `automaticallyCategorized`, which the tests for #1553 and #1555 now use |
| 4 | Kept: test controls on mock services (`useStructure`, `useStructureSequence`, `useStructureThenThrow`, `useTranscript`) |
| 2 | Left to their owners: `settleBankedSplit` (#1471, kept on purpose under #1512) and `baselineFaithful` (order-of-service parser evaluation) |
| 2 | Left: `ServiceStructureValidator::OOS_REVIEW_FLAGS` and `OOS_REVIEW_REASONS`. `EnsembleEvidenceVersion` hashes that file, so editing it changes what banked evidence is compared with |
| 28 | Left, because tests use them and the maintainer has not agreed to remove tests. Listed below |

**Decision, 1 January 2027.** The maintainer decided not to keep the check, and to delete the 28 items that only
tests used, with their tests. Neither package was ever in `composer.json`.

**Result, 1 January 2027.** All 28 were checked again in Blade, JavaScript, config, routes, scripts, queued jobs and
string calls. None had gained a use, and all were deleted:

- Data objects: `ChurchServiceTranscript::SOURCE_SIDECAR`; `OosEmailSourceDocument::exactLine`, `promptBody`;
  `SermonMetadata::withOriginalName`; `ThumbnailResult::getThumbnailPath`, `getMetadata`, `getMetadataValue`
- Jobs: `CreateSermonTranscriptFromService::FLAG_EVIDENCE_INCOMPLETE`, `FLAG_REPETITION_SUSPECT`;
  `GenerateThumbnail::getSermonId`, `getVideoPath`; `ProcessingJob::setProcessingId`
- Models and presenters: `SermonBuilder::processingCompleted`, `processingFailed`, `processingInProgress`,
  `bySourceType`; `LivestreamSegment::getSegmentsSummary`; `PageImagePresenter::hasImage`
- Services and support: `BritishEnglishConverter::clearCache`, `getStats`; `ChurchServiceProposalCensus::fromProposals`;
  `VideoExtractionService::extractSegmentAsFile`; `SermonExposurePolicy::shouldIncludeInSitemap`;
  `SermonStorageService::clearInternalCaches`; `SongLyricOcrService::extractLyrics`; `MojibakeRepair::repairNullable`;
  `ServiceSectionConfidence::increase`; `SongCatalogueTitlePolicy::matchTypeFor`

Two things went with them. `VideoExtractionService::extractConcatenatedSegmentAsFile` had no other caller in the app
once `extractSegmentAsFile` went, and `SermonStorageService::clearCachedMetadata` no longer accepts no sermon. Tests
that only used a deleted item as a helper now check the same behaviour another way. The methods listed in
[#1507](https://github.com/GarethClarridge/crockenhill/issues/1507) had already been deleted.

## Closure

When WP1-WP4, WP6 and WP8 are done and WP7 is either done or explicitly parked at the Q4 flip: append a dated
completion note per WP here, update the findings doc's header with "remediated by
CODE-QUALITY-REMEDIATION-2026-07-19", and archive this plan to `docs/archived-plans/` with a
pointer header once WP7 lands. WP5 closes by reference to historic G9; it does not keep this plan
open. Report any rejected/kept-as-is item (4b outcome B, 4d fallback,
4f "keep") in the note rather than deleting its section.
