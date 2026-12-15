# Safer and faster production releases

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

- [ ] Inside the shared production lock, before any remote writes, compare the candidate
  SHA with the current remote master tip. Skip superseded pushes, fail on lookup errors
  and restrict manual deploys to current master. Keep deliberate rollback separate.
- [ ] Rehearse two builds finishing in reverse order and a rerun of an old commit.
  Only the current candidate may reach the host. Confirm a rollback still works.

### D2 · Isolate infrastructure changes

- [ ] Compare the host Compose file with the repository version and reconcile differences,
  especially persistent mounts. Record the approved checksum and stop on unexpected drift.
  Stage future file changes explicitly before enforcing a new checksum.
- [ ] Pin MySQL, Redis and Caddy. Check dependency health, pull only the app and use
  dependency-free migration and replacement commands. Move infrastructure updates to a
  separate maintenance procedure with a verified backup before database changes.
- [ ] On a disposable stack, verify dependency container IDs stay unchanged through deploy
  and rollback. An unhealthy dependency or configuration mismatch must stop migration.

### D3 · Make failed probes meaningful

- [ ] Probe /up inside the app with a timeout and require HTTP 200. Host localhost reaches
  Caddy and a redirect can pass curl's current check. Keep public TLS canaries and repeat
  cached requests. Reject a manifest with no usable routes.
- [ ] Test writes as www on public, temp, livewire-tmp, livestream and logs. Prove that a
  redirect, an unwritable mount and an empty manifest each fail the script independently.
  Retain database, Redis, Horizon and scheduler checks.

## Delivery time and recovery

### D4 · Shorten the critical path

- [ ] Run Pint, PHPStan and PHPUnit concurrently alongside Dusk. Benchmark parallel Pint
  with a cache keyed by tooling and configuration. Preserve schema, typing, safety and
  dedicated checks. Start a candidate build concurrently, withholding latest and production
  promotion until every gate including image smoke passes.
- [ ] Force a failed check and confirm nothing is promoted. Compare five comparable runs
  before and after using median elapsed time and total runner minutes. Treat 12–14 minutes
  as an estimate from one run. Profile slow tests before paying for more runners.

### D5 · Keep the tested image recoverable

- [ ] Use the build digest for smoke, migration and deployment. Keep the commit SHA for
  APP_RELEASE_IDENTIFIER. Verify the running image matches the candidate. Record the
  attempted release separately and advance current and previous successful SHA/digest
  pairs atomically only after public checks pass.
- [ ] Replace broad pruning with targeted cleanup protecting both releases. Check disk
  headroom before pulling. Seed the initial known-good record from the verified running
  image. Rebuild a SHA with a different digest and prove promotion still uses the tested
  one. Confirm the previous image can start with registry access disabled.

### D6 · Share the release procedure

- [ ] Extract one versioned script for both workflows. Validate the requested target,
  default rollback to the previous successful release when healthy and offer the last
  known good release after a failed swap. Use the retained local image first.
- [ ] Preserve deploy-only verified backup and forward migrations, expand/contract schema
  changes and manual database recovery. Both paths coordinate workers, replace the app,
  invalidate incompatible cached data without losing queue locks, optimise except views,
  sync schedule monitoring, generate the sitemap and run compatible smoke checks.
  Update the view-cache guard to inspect the shared script.
- [ ] Rehearse a failed backup, failed post-swap canary and confirmed rollback against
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

## Closeout

Record run links, timings and rehearsal results against each slice. Update the
[production runbook](../operations/production.md) as procedures ship and track outstanding
host actions in [the operator checklist](PROD-ACTIONS-PENDING.md). Archive after D1–D7
are verified and the D8 decision and any adopted changes are complete.
