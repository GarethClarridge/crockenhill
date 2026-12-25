# Production Operations

Written 2026-07-05. Sources of truth, in order: `docker-compose.prod.yml`,
`docker/production/supervisord.conf`, `config/horizon.php`, `bootstrap/app.php` (schedule),
`.github/workflows/deploy.yml`, `scripts/release.sh`. If this document disagrees with any of them, they win.

## Stack

Single-server Docker Compose (`docker-compose.prod.yml`):

- **caddy** — TLS termination / reverse proxy (Let's Encrypt via volume-persisted certs).
- **app** — `ghcr.io/garethclarridge/crockenhill@{digest}`. One container runs nginx, php-fpm,
  the scheduler (`schedule:work`), and **Laravel Horizon**, all under supervisord.
- **mysql** (8.0) and **redis** (7, AOF-persisted — it holds the queue).

Named volumes persist storage, temp-upload space (`app-temp` — the disk-pressure bottleneck for
large livestream uploads), original uploads, the historic import's private files and quarantine,
logs, MySQL, and Redis data.

`app-historic-quarantine` (`storage/app/private/historic-quarantine`, added 2026-12-21) holds imported
historic media until it is published. It is private, owned by `www` with mode 700, and has no second
copy by decision (ruling C2).

`app-livestream` (`storage/app/livestream`) holds the **original uploaded recordings**
(`livestream/temp/{uuid}.ext`) and is permanent. `app-temp` does not cover it: only the original
upload lives under `livestream/`, and derived processing artifacts under `temp/`. Without this
volume every source recording is destroyed on deploy, taking in-flight processing runs and any
chance of re-deriving a lost asset with it. Adding a new local write root means five coordinated
changes (compose mount, compose declaration, `Dockerfile` `mkdir`, `entrypoint.sh` chown/chmod,
`WRITABLE_PATHS` in `scripts/post-deploy-smoke.sh`);
`tests/Feature/Config/ProductionStoragePersistenceTest.php` holds them in agreement in both
directions.

`app-private-state` (`storage/app/private`, added with #1406) holds the historic import's staging files,
convergence ledger and closeout evidence. It is owned by `www` with mode 700, and quarantine keeps its
own volume inside it. **Run every import command as `www`** (`exec -T -u www app …`): the website and
the workers cannot read files that root leaves there. The volume survives a release, but it is not a
second copy, so still copy the ledger and evidence off the server.

**Removed 2026-07-25:** `app-private`, an earlier volume at the same path, when children's-talk media
moved to Spaces. The new volume has a different name on purpose, so the old one cannot come back.
The old volume was no longer on the host on 23 December 2026.

## Versions

This table is the authority. `tests/Unit/Config/VersionMatrixTest.php` reads it, and names any file that
disagrees. To change a version, change the table and the files together.

| Software | Version | Where |
|---|---|---|
| PHP | 8.5 | The live image, and GitHub's tests |
| PHP, local development | 8.4 | Sail and Jules, and the oldest version that Composer and PHPStan accept |
| Node | 26 | The live image's build, and GitHub's tests |
| Node, local development | 22 | Sail |
| Composer | 2 | The live image's build, and GitHub's tests |
| Playwright | 1.66.1 | The npm package and the container it runs in, which must match exactly |
| MySQL client | 8.4 | The live image: `mysqldump` for backups, and `mysql` |
| MySQL server | 8.0 | The live site, GitHub's tests and Sail |

- **Local development is deliberately behind.** PHP stays on 8.4 until the historic import is finished. Code
  must therefore run on both. GitHub's tests run only on 8.5. PHPStan is set to refuse syntax that 8.4 lacks,
  but it reads only `app/`. Sail's Node only builds assets for local use.
- `Dockerfile` names an exact patch of every image, and each GitHub Action is fixed to one commit, so a build
  does not move to a newer version by itself. System packages, some Python ones and Docker's own build tools
  still can. Dependabot proposes updates, and a patch needs no change here. It does not offer a new minor or
  major version of PHP: change that by hand, in the image and the tests together.
- MySQL, Redis and Caddy in `docker-compose.prod.yml` still follow a tag that moves. Fixing them is part of
  [#1422](https://github.com/GarethClarridge/crockenhill/issues/1422).

## Queues (Horizon)

Workers are managed by Horizon, not raw `queue:work` (adopted June 2026). `supervisor-media` runs 2
processes in production with `balance => false`, giving each worker the full queue list in strict
priority order:

`video-processing, audio-processing, sermon-processing, livestream-processing,
speaker-identification, default`

`supervisor-historic` runs 1 process for the four `historic-*` queues. The archive is processed on another
machine, so this worker only has work if an imported recording is repaired on the live site. It holds,
and logs a warning every five minutes, while the historic staging folder is absent. Until December 2026
production ran a supervisor for each of the four, and all four sat idle. Never give these queues to
`supervisor-media`: it would hold as well, and the weekly work with it.

Invariants (enforced in `config/horizon.php` comments — do not "tidy" them away):

- `timeout` (7200 s) must stay below `REDIS_QUEUE_RETRY_AFTER` (7260 s) or jobs run twice.
- supervisord's `stopwaitsecs` for the horizon program stays ≥ 7260 so supervisord-initiated
  restarts let a 2-hour media job drain. **Deploys are different**: a container swap is bounded
  by Docker's ~10 s stop grace, so a job in flight at deploy time is killed and re-released
  after `retry_after`. This is deliberate.

Dashboard: `/horizon`, gated by the `viewHorizon` gate (admin). Failed jobs: inspect and retry
from Horizon, or via the API retry endpoint (`docs/api/media-processing.md`).

A livestream run showing status `Failed` with current step `manual_review_required` is not a
crash — it is parked awaiting segment confirmation (admin review inbox, or the API
`confirm-segment` endpoint). The `awaitingManualSermonReview` scope finds these.

## Scheduler

`schedule:work` under supervisord; tasks defined in `bootstrap/app.php`, production-only.
Highlights: `calendar:sync` (4-hourly), temp-file and unpublished-section-asset cleanup
(6-hourly), `scripture:refresh-passages` (daily), `queue:prune-batches` and `queue:prune-failed`
(daily, keeping 90 days), `health:check` (every 5 min),
`horizon:snapshot` (every 5 min), and spatie/laravel-backup (`backup:clean` 01:00,
`backup:run` 01:30, `backup:monitor` 08:00 — to the private `do_spaces_backups` disk).
Schedule execution is monitored by spatie/laravel-schedule-monitor plus a per-minute heartbeat
that the `ScheduleCheck` health check verifies.

## Monitoring

- `/health` — spatie/laravel-health dashboard, admin-only. Checks run via the scheduled
  `health:check` every 5 minutes (results for not-due checks show as `skipped` — expected).
  A failed check is emailed at most once an hour, and is also shown to admins at the top of the
  members home, which does not depend on email.
  - **Email Delivery** fails once Mailgun refuses a health, backup or account email, until one is
    accepted. A release does not reset it. The first refusal is logged as an error. A refused
    "processing failed" email, or one sent with `Mail::raw`, does not count. Until something has been
    refused it is green, so an outage from before the check existed shows only after the next refusal.
    `SCHEDULE_HEARTBEAT_URL`, if set, only proves that the scheduler runs: it goes on being pinged
    while email is broken.
  - **Unfinished Recordings** finds a weekly recording that has stood still for 12 hours. It fails until
    one health email reporting that recording has been accepted, then stays as a warning until the run is
    [cancelled](../plans/PROD-ACTIONS-PENDING.md#16-close-the-recordings-that-never-finished-1460). One
    that stopped more than a week ago is only a warning. It says nothing while any job is queued, so a
    job left in a paused queue hides a stopped recording until the queue is empty.
- Logs are in three places:
  - `docker compose … logs app` is the live view: Laravel, PHP, Nginx, the scheduler and Horizon, up
    to 3 × 50 MB. It is deleted with the container.
  - `storage/logs/laravel-YYYY-MM-DD.log` (the `app-logs` volume) is the record of Laravel's own lines,
    including those from scheduled and `exec` commands, which never reach Docker. It survives
    releases. 30 days are kept (`LOG_DAILY_DAYS`), with no limit on size. What a command prints is
    not logged, so save the output of an import command yourself.
  - `releases/logs/` on the host holds the Docker log of each of the last five containers a release or
    rollback replaced. Recreating the container by hand saves nothing.
- Error tracking: Sentry ([#1432](https://github.com/GarethClarridge/crockenhill/issues/1432)), **off until `SENTRY_LARAVEL_DSN` is set**
  (`docs/plans/PROD-ACTIONS-PENDING.md`, action 19). Alerts leave out the message, which is in the log above.
- One outstanding one-time task: `docs/operations/horizon-staging-smoke-test.md`.

## Deploy and rollback

Push to `master` → `.github/workflows/deploy.yml`. These run side by side: **Guards & PHPStan**,
**Pint** (parallel, cached), **PHPUnit** (core + dedicated), **Dusk**, and the **candidate build**,
which pushes the image tagged with the commit SHA. **smoke** then boots that image by digest, and
checks that it compresses a request that came through Caddy, sends `X-Content-Type-Options` once and does
not name its PHP version. It also has the image back up a
throwaway database, and restores the result (`scripts/check-image-backup.sh`). Only when every one of these has passed
does the **newest-commit** check run, and only then can `latest` move to the digest.

That check skips the `latest` tag and the **deploy** job if `master` has moved on. It runs before the `production` lock, because
GitHub keeps only one run waiting there: an outdated run that joined could cancel the newest one. Moving `latest`
has its own lock and second check, so an older commit cannot move it back.

The deploy job holds the `production` lock (shared with rollback). Its first step skips the
release unless the commit is still the tip of `master`. This covers builds that finish out of
order and re-runs of old commits. A failure to read the tip fails the job. Nothing is written to
the host before that check.

Both workflows then upload and run `scripts/release.sh`, the one release procedure:

1. Preflight. Stop if [releases are on hold](#holding-releases). The host's
   `docker-compose.prod.yml` must match `docker/production/compose.sha256`. MySQL and Redis must
   already be healthy, because a release never starts or recreates them. The script also records the dependency container IDs and logs their images.
2. Use the image already on the host, or pull it by digest if Docker has `MIN_FREE_GB` (8) free.
   Before a pull, it removes this repository's images except the current and previous releases.
3. Record the attempt in `releases/attempted.env`.
4. **Deploy only:** take a verified backup to `backups/`, then migrate forward with
   `run --rm --no-deps`. A failed backup stops the release before any migration.
5. Run `horizon:terminate`, save the outgoing container's log to `releases/logs/` (the newest five are
   kept, and a failure to save one only warns), then `up -d --no-deps app`. Check that the container runs the
   release's image ID and reports its SHA, and write `releases/running.env`.
6. Run `cache:clear`, `optimize --except=views`, `schedule-monitor:sync` and `sitemap:generate`.
   Job locks and scheduler mutexes live in their own Redis database (`REDIS_LOCK_DB`, 2), so the
   cache clear cannot release them.
7. Run `scripts/post-deploy-smoke.sh`: `/up` inside the app must answer 200; storage writes are
   tested as `www`; then database, Redis, Horizon, scheduler and the public TLS route canaries.
   Check that the dependency containers are unchanged.
8. Advance `releases/known-good.env`, the current and previous successful SHA/digest pairs,
   in a single rename. A failed release never becomes known good.

On failure the script prints the running release and the recovery target.

**Rollback** (`rollback.yml`, manual, from `master`, type `rollback`). Leave the target empty
for the default. When the known-good release is running, that is the previous one. After a
failed deploy has left something else running, it is the last known-good one. You can also
give `previous`, `last-good` or the SHA of a recorded release. A rollback uses the retained
local image, so it works without the registry. It takes no backup, runs no migration and leaves
the schema as it is. [Database restore](#restoring-the-database) is manual.

Manual Compose commands need the running release's variables:

```bash
cd /srv/crockenhill
docker compose -f docker-compose.prod.yml --env-file .env.production \
  --env-file releases/running.env exec -T app php artisan about
```

Until D7 of the [deployment plan](../plans/DEPLOYMENT-IMPROVEMENTS-2026-12-15.md), release
outside active media processing, and wait if a job is running.

### Restoring the database

There are two kinds of backup. A release leaves a gzipped SQL file in `backups/` on the host. The
nightly archive has one inside it: unpack the archive to get the `.sql.gz` file. If an archive password
is set (`BACKUP_ARCHIVE_PASSWORD`), ordinary `unzip` cannot open the archive. Use 7-Zip and that
password, which must be kept somewhere other than the server.

Both files restore the same way. Load the file into a new, empty database first: nothing live changes
until step 4. Run the commands **one at a time**, because some would swallow lines pasted after them.

```bash
cd /srv/crockenhill
umask 077   # these files hold everything in the database
mkdir -p restore   # not backups/, where each release deletes all but the newest five
dc() { docker compose -f docker-compose.prod.yml --env-file .env.production --env-file releases/running.env "$@"; }
sql() { dc exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -uroot "$@"' sh "$@"; }
live="$(dc exec -T mysql printenv MYSQL_DATABASE)"
```

1. **Try the backup.** Any error means that the restore is incomplete. For error 3105, see
   [below](#a-backup-that-stops-with-error-3105). Then check the newest rows and some counts in `restored`.

   ```bash
   gunzip -c backup.sql.gz > restore/restore.sql
   sql -e 'CREATE DATABASE restored'
   sql restored < restore/restore.sql
   ```

2. **Stop the site.** [Hold releases](#holding-releases) first. Look at the running and pending jobs in
   `/horizon`: stopping the app kills a running job, and step 5 explains what can happen to the others.

   ```bash
   dc stop app
   ```

3. **Back up the live database.** Go on only if this prints `Backup is good`.

   ```bash
   (
     set -o pipefail
     file=restore/before-restore.sql.gz
     dc exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysqldump -uroot --single-transaction --quick \
       --skip-lock-tables --no-tablespaces --set-gtid-purged=OFF --triggers --hex-blob "$MYSQL_DATABASE"' </dev/null | gzip >"$file" &&
       gzip -t "$file" && [ "$(gzip -dc "$file" | wc -c)" -gt 0 ] && echo 'Backup is good'
   )
   ```

4. **Replace the live database.** The first command **cannot be undone**: from then on, the file from
   step 3 is the only copy of what was live. The app's database user keeps its rights. Migrate before the
   app starts, so that it never meets an older schema. `cache:clear` empties only the cache's own Redis
   database, not the queue or the job locks.

   ```bash
   sql -e "DROP DATABASE \`$live\`; CREATE DATABASE \`$live\`"
   sql "$live" < restore/restore.sql
   dc run --rm --no-deps app php artisan migrate --force
   dc run --rm --no-deps app php artisan cache:clear
   dc start app
   ```

   If the load or the migration fails, leave the app stopped. To go back, unpack the file from step 3 over
   `restore/restore.sql` and repeat this step.
5. **Check the site, `/health` and `/horizon`.** The queue is in Redis, so it was not restored. Jobs queued
   after the backup was taken may refer to rows that no longer exist, or to a new row that has been
   given the same number. Look at each failed job before you retry it. Do not use `queue:clear`,
   `horizon:clear`, `FLUSHDB` or `FLUSHALL` to tidy up: they erase good jobs, and the last two can erase
   the locks as well.
6. **Tidy up.** Run `sql -e 'DROP DATABASE restored'`, delete `restore/restore.sql`, and lift the hold.
   Delete `restore/before-restore.sql.gz` when you are sure that you do not need it.

#### A backup that stops with error 3105

MariaDB's `mysqldump` writes a value for the generated column `church_service_items.active_position`.
MySQL refuses it and stops there, so most tables are missing. Nothing in the file is lost. This affects
every nightly file from an image that still had MariaDB's client: those made before the fix was released
in December 2026, and any made after rolling back to an older image. Make the column an ordinary one for
the load:

```bash
sed -i '/^ *`active_position` .*GENERATED ALWAYS AS/s/ GENERATED ALWAYS AS .* STORED//' restore/restore.sql
```

Drop and create `restored` again, and load the edited file. Straight after **each** load of it, into
`restored` and into the live database (before migrating), turn the column back. This also recalculates it:

```sql
ALTER TABLE church_service_items MODIFY active_position int
  GENERATED ALWAYS AS ((case when (deleted_at is null) then position else NULL end)) STORED;
```

### Holding releases

A historic batch can only be published by the release it was prepared on, and every push to
`master` deploys. Hold releases from before you prepare the operation until its last batch is
published:

```bash
cd /srv/crockenhill
echo 'historic batch open' > releases/hold   # any file there is a hold, even an empty one
rm releases/hold                             # lifts it
```

- Before placing it, check that no Deploy run is in progress. The script checks at the start and
  again after pulling the image, and a release past that point carries on.
- A held Deploy or Rollback run fails with "Release held" and the file's text, before it touches
  the running site. **That text appears in the public workflow log**, so put no names or addresses
  in it.
- After lifting the hold, re-run the latest Deploy run on `master`. The pushes made meanwhile are not live.
- Rollback has a tick box to go ahead anyway, for when the site must come back at once. The open
  batch must then be prepared again. A deploy has no override.
- The hold stops only `scripts/release.sh`. It does not stop a Compose command typed on the host, a
  migration run by hand, an edit to `.env.production` or a change to `CHURCH_SERVICES_PUBLIC_FROM`.

## Changing infrastructure

A release replaces only the app. Edits to `docker-compose.prod.yml` (dependency images, mounts,
networks) are staged by hand in a quiet window:

1. Update `docker-compose.prod.yml` and `docker/production/compose.sha256` together.
   `ProductionReleaseWorkflowTest` fails if they disagree.
2. Before touching MySQL, take and verify a backup. The release script's `backup_database` shows
   the procedure.
3. Copy the file to `/srv/crockenhill/` **immediately before merging**, and check `sha256sum` against
   the recorded value. Until both have happened, the host and `master` disagree, and every deploy and
   rollback is refused. Then apply dependency changes deliberately, e.g.
   `docker compose ... up -d --no-deps redis`.
4. The next release checks the new checksum, and applies any change to the app service when it
   replaces the container.

## One-shot data convergence

The local/production reconciliation and R8 one-shot retirement procedure is in
[`r8-data-convergence-runbook.md`](r8-data-convergence-runbook.md). It owns the manual ordering,
source checksums, backup boundaries and postconditions for the song, historic OoS, legacy usage,
sermon and media-identity operations. Do not use the retired local-to-production sermon SQL patch.
