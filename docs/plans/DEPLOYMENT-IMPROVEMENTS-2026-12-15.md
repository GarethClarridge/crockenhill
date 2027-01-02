# Safer and faster production releases

**2027-01-01 · Failed release and rollback rehearsed
([#1372](https://github.com/GarethClarridge/crockenhill/issues/1372)).** See
[the record](#rehearsal-record-1-january-2027). The production image and the GitHub workflows
were not exercised.

**29 December 2026 · Remaining proofs.** Check the current pinning PR before starting [#1422](https://github.com/GarethClarridge/crockenhill/issues/1422).
Use an isolated stack for [#1372](https://github.com/GarethClarridge/crockenhill/issues/1372). Record the running image, schema and a sentinel row before
inducing failure. Check the served revision, worker recovery, release lock and unchanged data
after rollback. For [#1423](https://github.com/GarethClarridge/crockenhill/issues/1423) repeat with a long job and verify exactly one completion.
Keep the database upgrade separate under [#1388](https://github.com/GarethClarridge/crockenhill/issues/1388). The 23 December rehearsal still needs an
unedited restore of a backup made after [#1477](https://github.com/GarethClarridge/crockenhill/issues/1477). Live cutover waits for historic completion
and a separate decision.

**2026-12-17 · D1–D6 live.** The host was staged ([item 11](PROD-ACTIONS-PENDING.md)), and the first release
[run 50092066248](https://github.com/GarethClarridge/crockenhill/actions/runs/50092066248) went live. Timings: the
slowest gate (PHPUnit) took 11m09s, the build ran beside it at 2m28s, the release took 1m11s, and the total was
about 12m30s against the baseline's ~20m. [D4](#d4--shorten-the-critical-path) now records the
five-before/five-after comparison. Each slice's rehearsals are still owed. D7–D8
not started. The release procedure is `scripts/release.sh`, covered by `ReleaseScriptTest`,
`PostDeploySmokeScriptTest` and `ProductionReleaseWorkflowTest` with a fake Docker.

**2026-12-22 · Boxes reconciled.** A tick means every part of that box is in the code or recorded
below. On this date the open boxes in D1–D6 were the rehearsals
([#1372](https://github.com/GarethClarridge/crockenhill/issues/1372) covers the failed release and
rollback) and the MySQL, Redis and Caddy pins.

**2026-12-15 · Planned.** Reviewed the [deploy](../../.github/workflows/deploy.yml)
and [rollback](../../.github/workflows/rollback.yml) workflows, [Compose](../../docker-compose.prod.yml),
[Supervisor](../../docker/production/supervisord.conf) and [smoke checks](../../scripts/post-deploy-smoke.sh).
No live host inspection, outage measurement or rollback rehearsal has taken place.
The maintainer needs to reconcile the server configuration before changing it and choose
a quiet window for the first worker transition. This plan authorises no production action.

Keep Actions, GHCR and Compose. Visitors should see fewer interruptions, the operator
should be able to recover a known working release, and recordings should finish processing
across deployments. Deliver D1–D6 independently in order, then tackle worker separation.
Until D7, schedule releases outside active media processing and defer if a job is running.

## Baseline

[11 December run](https://github.com/GarethClarridge/crockenhill/actions/runs/48787078257)
took about 20 minutes from validation start to completion. Validation took 15m 29s
(including Pint 3m 26s and core PHPUnit 9m 44s). Dusk ran concurrently for 2m 58s.
Build and push took 2m 16s, image smoke 51s and production deployment about 1m 12s.
The deployment duration includes preparation and checks. Actual visitor downtime is unknown.

## Release controls

### D1 · Prevent stale releases

**Built 2026-12-17.** The deploy job's first step compares `github.sha` with `git ls-remote` on
the `master` tip, inside the shared `production` lock. A superseded commit skips every remote
step. A lookup error, or a run from any other ref, fails the job. The rehearsal is owed.
Since 2026-12-24 the same check also runs before the lock, so an outdated run no longer joins the queue
and cancels the newest one ([#1454](https://github.com/GarethClarridge/crockenhill/issues/1454)).

- [x] Inside the shared production lock, before any remote writes, compare the candidate
  SHA with the current remote master tip. Skip superseded pushes, fail on lookup errors
  and restrict manual deploys to current master. Keep deliberate rollback separate.
- [x] Add a release hold (added 2026-12-21, import review IR6; built 2026-12-23,
  [how to use it](../operations/production.md#holding-releases)). While `releases/hold` exists on the
  host, `scripts/release.sh` refuses to deploy or roll back before any write, and prints the reason
  stored in the file. A historic round needs this because publication is bound to the exact release
  it was prepared on, and every push to `master` deploys, documentation included. An explicit
  override keeps emergency rollback possible, and says that it strands the open round.
- [ ] Rehearse two builds finishing in reverse order and a rerun of an old commit.
  Only the current candidate may reach the host. Confirm a rollback still works.

### D2 · Isolate infrastructure changes

**Partly built 2026-12-17.** The release refuses a host compose file whose sha256 differs from
`docker/production/compose.sha256`. It requires healthy MySQL and Redis without starting them,
pulls only the app by digest, migrates with `run --rm --no-deps` and swaps with
`up -d --no-deps app`. It fails if a dependency container ID changes, and logs dependency
images. Still owed: host reconciliation, and the pins themselves, which wait for the running
versions (item 11, step 2). Also owed: the disposable-stack check.

**Host reconciled 2026-12-17.** Host file sha256 `35ab539a…` against the repository:
- The host lacked the `app-livestream` mount, so original uploads lived only in the container
  layer and died at every deploy. The directory was empty when checked. The staged file adds
  the mount.
- The host mounted `app-transcripts`, which the repository had dropped. It held 0 files, so the
  staged file drops it and the volume `crockenhill_app-transcripts` is now an orphan.
- The host's MySQL block (an `environment:` mapping from `DB_*`, and a `-p` healthcheck) was
  folded into the repository verbatim.
- The host never set `APP_RELEASE_IDENTIFIER`, so the first release seeds from the image's SHA
  tag.

After reconciliation, `docker compose config --hash` for mysql, redis and caddy is identical
between the host file and the staged file. Redis and Caddy also match their running containers.
MySQL's running label (created 2026-08-11) already differed from the host file, so that
difference predates this change.

Running dependency images, for the pins: `mysql:8.0@sha256:7dcddc01f13bab2f15cde676d44d01f61fc9f99fe7785e86196dfc07d358ae2b`,
`redis:7-alpine@sha256:7f7d30b7fdd09467bac58198a1f166dd69789d348d4fe859cccb20e0cf287fbe`,
`caddy:2@sha256:ba5419d52b77fc3e52d78418342ed27f009d9d36dbae790d12a5dfbbde1b4ab7`.
Writing a pin changes the config hash, so it is applied in a maintenance window rather than
at go-live.

- [x] Compare the host Compose file with the repository version and reconcile differences,
  especially persistent mounts. Record the approved checksum and stop on unexpected drift.
  Stage future file changes explicitly before enforcing a new checksum.
- [ ] Pin MySQL, Redis and Caddy. Check dependency health, pull only the app and use
  dependency-free migration and replacement commands. Move infrastructure updates to a
  separate maintenance procedure with a verified backup before database changes.
- [x] On a disposable stack, verify dependency container IDs stay unchanged through deploy
  and rollback. An unhealthy dependency or configuration mismatch must stop migration.

### D3 · Make failed probes meaningful

**Built 2026-12-17.** `/up` is probed inside the app container with a 5 s timeout, and only 200
passes. Writes are tested as `www` on all five write roots. A manifest with no route rows fails.
`PostDeploySmokeScriptTest` shows that a redirect, an unwritable mount and an empty manifest
each fail the script, and each test fails against the previous script.

- [x] Probe /up inside the app with a timeout and require HTTP 200. Host localhost reaches
  Caddy and a redirect can pass curl's current check. Keep public TLS canaries and repeat
  cached requests. Reject a manifest with no usable routes.
- [x] Test writes as www on public, temp, livewire-tmp, livestream and logs. Prove that a
  redirect, an unwritable mount and an empty manifest each fail the script independently.
  Retain database, Redis, Horizon and scheduler checks.

## Delivery time and recovery

### D4 · Shorten the critical path

**Built 2026-12-17.** Guards & PHPStan, Pint, PHPUnit, Dusk and the candidate build run as
concurrent jobs. The build pushes only the SHA tag. `promote-latest` and `deploy` need every
gate plus the image smoke. Pint benchmark, Sail container with 10 cores: cold serial 348 s,
cold `--parallel` 51 s, warm cache 3–4 s either way, so CI uses `--parallel` with an
`actions/cache` keyed by `composer.lock` and `pint.json`.

**Measured 2026-12-19 ([#1374](https://github.com/GarethClarridge/crockenhill/issues/1374)).**
Median time from validation start to deploy completion fell from **16m 25s to 11m 24s**,
a saving of **5m 01s (31%)**. Total runner time across five releases was **98m 04s before**
and **98m 41s after**, an increase of 37 seconds.

| Cohort | Deploy run | Elapsed (mm:ss) | Runner time (mm:ss) | Slowest gate (mm:ss) |
| --- | --- | ---: | ---: | --- |
| Before | [#1528](https://github.com/GarethClarridge/crockenhill/actions/runs/49546090851) | 16:25 | 19:09 | Master Validation (11:41) |
| Before | [#1529](https://github.com/GarethClarridge/crockenhill/actions/runs/49550290496) | 16:23 | 19:19 | Master Validation (10:23) |
| Before | [#1530](https://github.com/GarethClarridge/crockenhill/actions/runs/49922124870) | 14:35 | 17:50 | Master Validation (9:30) |
| Before | [#1531](https://github.com/GarethClarridge/crockenhill/actions/runs/50048705267) | 18:19 | 21:18 | Master Validation (10:42) |
| Before | [#1532](https://github.com/GarethClarridge/crockenhill/actions/runs/50067114674) | 17:18 | 20:28 | Master Validation (11:57) |
| After | [#1533](https://github.com/GarethClarridge/crockenhill/actions/runs/50092066248) | 12:21 | 21:25 | PHPUnit (11:09) |
| After | [#1534](https://github.com/GarethClarridge/crockenhill/actions/runs/50109672162) | 11:51 | 24:03 | PHPUnit (8:18) |
| After | [#1535](https://github.com/GarethClarridge/crockenhill/actions/runs/50132089149) | 11:24 | 19:48 | PHPUnit (10:10) |
| After | [#1538](https://github.com/GarethClarridge/crockenhill/actions/runs/50360663365) | 10:06 | 16:22 | PHPUnit (8:52) |
| After | [#1542](https://github.com/GarethClarridge/crockenhill/actions/runs/50362718713) | 9:15 | 17:03 | PHPUnit (7:48) |

The sample uses the last five successful releases before the change and the first five
successful releases after it. Elapsed time runs from the earliest validation runner log
to the final Deploy runner log; runner time sums displayed job durations, counting
parallel jobs separately. Neither measures visitor downtime or billed minutes.

Excluded the [Dusk failure](https://github.com/GarethClarridge/crockenhill/actions/runs/50338457940)
that skipped deployment and four green runs that skipped deployment because master had moved on.
Composer usually reused its cache; Pint missed on the first run and restored on subsequent runs.
Build time varied, with the PHP base-image change taking the longest. Full attempt counts were
not independently verified. Replacing the fastest post-change run with the
[next successful release](https://github.com/GarethClarridge/crockenhill/actions/runs/50368830280)
gives an 11m 51s median and 103m 51s total runner time. This is a small observational sample.

PHPUnit was the slowest gate on all five post-change releases. Leave CI unchanged for now;
if further savings matter, profile PHPUnit before adding runner capacity. The controlled
failed-release and rollback rehearsal remains separate
([#1372](https://github.com/GarethClarridge/crockenhill/issues/1372)).

- [x] Run Pint, PHPStan and PHPUnit concurrently alongside Dusk. Benchmark parallel Pint
  with a cache keyed by tooling and configuration. Preserve schema, typing, safety and
  dedicated checks. Start a candidate build concurrently, withholding latest and production
  promotion until every gate including image smoke passes.
- [x] Compare five comparable runs before and after using median elapsed time and total
  runner minutes. Results and limitations are recorded above.
- [ ] Force a failed check in a controlled rehearsal and confirm nothing is promoted.

### D5 · Keep the tested image recoverable

**Built 2026-12-17.** Smoke, migration and deployment all use `repo@digest`.
`APP_RELEASE_IDENTIFIER` is the SHA. The release checks the running image ID and SHA, records
`releases/attempted.env`, and advances `releases/known-good.env` (current and previous) in one
rename after the smoke checks pass. Broad pruning is replaced by removal of this repository's
unprotected images, and a disk check runs before any pull. The first release seeds the record
from the verified running image. The registry-disabled rehearsal is owed.

- [x] Use the build digest for smoke, migration and deployment. Keep the commit SHA for
  APP_RELEASE_IDENTIFIER. Verify the running image matches the candidate. Record the
  attempted release separately and advance current and previous successful SHA/digest
  pairs atomically only after public checks pass.
- [ ] Replace broad pruning with targeted cleanup protecting both releases. Check disk
  headroom before pulling. Seed the initial known-good record from the verified running
  image. Rebuild a SHA with a different digest and prove promotion still uses the tested
  one. Confirm the previous image can start with registry access disabled.

### D6 · Share the release procedure

**Built 2026-12-17.** `scripts/release.sh deploy|rollback` serves both workflows. Rollback
defaults to the previous release, or to the last known-good one after a failed swap. It accepts
only recorded releases and uses the local image first. The guard script now inspects
`scripts/release.sh` and both workflows. Job locks and scheduler mutexes moved to their own
Redis database (`REDIS_LOCK_DB`), so the cache clear no longer releases them. Queue pause flags
still live in the cache store and are cleared. The rehearsals are owed.

- [x] Extract one versioned script for both workflows. Validate the requested target,
  default rollback to the previous successful release when healthy and offer the last
  known good release after a failed swap. Use the retained local image first.
- [x] Preserve deploy-only verified backup and forward migrations, expand/contract schema
  changes and manual database recovery. Both paths coordinate workers, replace the app,
  invalidate incompatible cached data without losing queue locks, optimise except views,
  sync schedule monitoring, generate the sitemap and run compatible smoke checks.
  Update the view-cache guard to inspect the shared script.
- [x] Rehearse a failed backup, failed post-swap canary and confirmed rollback against
  the migrated schema. Verify no migration follows backup failure and no failed candidate
  becomes known good. Report the running digest and recovery target on failure.
  Keep rollback manual until schema and queued-job compatibility are demonstrated.

## Media continuity and availability

### D7 · Drain Horizon independently

- [ ] Separate web and Horizon services using the same image and shared media mounts.
  Keep exactly one scheduler. Pause new consumption and verify active jobs finish before
  retiring old workers. Prevent Supervisor restarting them during drain. Allow for the
  7,200-second job timeout and 7,260-second retry interval. On drain timeout alert the
  operator and preserve the worker. Check job payload compatibility across releases.
- [ ] Rehearse deploy and rollback during a long synthetic media job. Verify one completion,
  no lost source file, no retry delay, one scheduler and successful pickup of the next job.
  Move the Horizon probe to the worker service.

### D8 · Decide whether blue-green deployment is worthwhile

- [ ] Measure public failures and startup time across representative swaps. Replace
  recursive ownership changes in the [startup script](../../docker/production/entrypoint.sh)
  with targeted initialisation after testing fresh and populated volumes.
- [ ] If disruption remains material and memory and disk permit two web instances, trial
  a second web container behind Caddy after D7. Switch only after readiness passes,
  drain uploads and test switching back. Otherwise record the measurements and close D8.

## Rehearsal record, 1 January 2027

A disposable Compose project on a development machine, with its own volumes, network and
registry, dummy secrets and `MAIL_MAILER=log`. All of it was removed afterwards.

**Real:** `scripts/release.sh` and `post-deploy-smoke.sh`, unedited, at commit `e6f5afa`; the
production Compose services, volumes and healthchecks; MySQL 8.0, Redis 7 and Caddy 2; the app
code, `--no-dev` vendor, and the nginx, Supervisor, PHP-FPM and entrypoint configuration.

**Stand-in:** the app image. It was Ubuntu 26.04 with PHP 8.5, without ffmpeg, Python or model
weights, because Debian and PyTorch downloads were blocked. A local `registry:2` replaced GHCR, so
the Compose `image:` line named it (the only edit; the approved checksum was that file's). Caddy
served plain HTTP, so TLS was not tested. Vite assets were prebuilt. The release SHAs for B and C
were made up.

Images: A `sha256:01625bba…` (current code), B `sha256:0c7abb2e…` (a new table, and the talks
page throws), C `sha256:a3aa9422…` (another new table). A was started by hand first, and a
sentinel row written.

| Step | Outcome and evidence |
| --- | --- |
| `deploy` B | Seeded A as known good, backed up, migrated (274 to 275 rows in `migrations`) and swapped. The `/christ/talks` canary failed; exit 1. `attempted.env` named B, `known-good.env` still named A. The report gave B's running digest and A as the recovery target. |
| Stop the registry, then `rollback` | A pull failed with `connection refused`. The script chose `last-good` and used the retained A image. Running digest `01625bba…`; all smoke checks passed against the migrated schema (B's table still there). Sentinel unchanged. Horizon and the scheduler running; a queued `sitemap:generate` then ran. |
| `deploy` C with `SELECT` revoked from the app's database user | `mysqldump` failed: "nothing was migrated". C's table absent, no backup file left, app container unchanged, A still known good. |
| `deploy` C again, then stop the registry and `rollback` | C went live (A became previous; B's image was removed). The rollback chose `previous` and ran A with all smoke checks passing and C's table still there. Sentinel unchanged. |
| `deploy` with Redis stopped, then with a wrong compose checksum | Each refused before any backup or migration; app and sentinel unchanged. |

The MySQL, Redis and Caddy container IDs were the same from start to finish.

**Fault found and fixed:** a release refused in preflight reported "Recovery target: none
recorded", because the record had not been read yet. Re-run after the fix, it named A.

**Not covered:** `release.sh` holds no lock of its own. The GitHub `production` concurrency group
was not exercised; no hold file or other state stopped the next release after a failure. The
dummy data had no sermons or meetings, so those canaries did not run. No long job was in flight
(that is [#1423](https://github.com/GarethClarridge/crockenhill/issues/1423)).

## Closeout

Record run links, timings and rehearsal results against each slice. Update the
[production runbook](../operations/production.md) as procedures ship and track outstanding
host actions in [the operator checklist](PROD-ACTIONS-PENDING.md). Archive after D1–D7
are verified and the D8 decision and any adopted changes are complete.
