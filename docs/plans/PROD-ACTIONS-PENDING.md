# Pending production actions

**29 December 2026 · Using this record.** Check the live state before repeating dated steps.
Keep credentials and detailed inventories private. Require a recovery path and an agreed window
for changes. Record the date, deployed revision, verification and any remaining hold.

| Outcome | Procedure and evidence |
|---|---|
| Restore email | Action 15 ([#1437](https://github.com/GarethClarridge/crockenhill/issues/1437)), then an agreed delivery check for [#1398](https://github.com/GarethClarridge/crockenhill/issues/1398). Action 19 ([#1432](https://github.com/GarethClarridge/crockenhill/issues/1432)) verifies independent alerts. |
| Protect recordings | Action 8 ([#1457](https://github.com/GarethClarridge/crockenhill/issues/1457)). Before replacement compare manifests and restore a sample to a separate location. Agree cost, retention and recurring protection. |
| Second batch | Action 12 ([#1406](https://github.com/GarethClarridge/crockenhill/issues/1406)). Verify persistent storage on the host before proceeding. |
| Weekly readiness | Actions 3, 4, 9 and 10 for speaker data, then the remaining [#1409](https://github.com/GarethClarridge/crockenhill/issues/1409) gates. Action 13 needs a real upload. |
| Maintenance | Action 14 ([#1461](https://github.com/GarethClarridge/crockenhill/issues/1461)) and action 16 ([#1460](https://github.com/GarethClarridge/crockenhill/issues/1460)). Refresh inventories before acting. Keep private follow-up outside this file. |

Changes that are merged in code but still need applying to production by hand, because
they touch `.env.production` or production data rather than the repository.

**Started 2026-09-04. This is not a complete audit of everything outstanding on prod** —
it begins with the speaker-identification items and should be added to as further
deploy-time actions arise. Tick items off here when they are done, with the date.

**2026-12-22 — both held pushes are live.** The observation of the six published evenings passed and
the hold is lifted. `e52ad2ac6` went live at 23:14 UTC and `9b9dc9cba` at 23:47 UTC. The second brought
the 22 December changes to how sermons are cut, the CommonMark security fix, Symfony 8 mail and HTTP,
Bible parser 3.0 and Laravel 13.49. After each one, 34 routes and 36 delivery and privacy checks
passed, with no 5xx response. **Production cannot send email**: see
[action 15](#15-get-the-live-site-sending-email-again-1437).

Keep series thumbnails (#1383) off `master` until its new Compose file is on the production
host. The deploy refuses a host file that does not match `docker/production/compose.sha256`, so
merging it early would block every later push. Its review points are fixed on the local branch
`codex/series-thumbnail-layout`. The trial on ten real sermons is still owed.

See [programme §0.4](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md#04-getting-production-complete-the-map-2026-10-16)
for the exact membership, operation, evidence paths and remaining sequence. Weekly restart
and publication are separate decisions. The action list below still applies.

**This round.** The four passages were fetched, signing is active and the two phase approvals
were retired. Cached configuration already supplied the correct approval path. Passing a
replacement environment variable to `docker exec` alone would not update cached config.
Run import and release commands as `www`. The private parent is root-owned. The ledger
directory was provisioned for apply. Check the closeout directory and sitemap permissions
before proceeding. Preserve Docker logs before container replacement, capture command output
privately and copy the ledger and closeout evidence to the host after closeout.

**After publication.** `storage/app/private/historic-staging`, `historic-convergence` and
`historic-import` have a volume, and logs outlast a release, since #1406's code went live on 23 December. Test
ownership and recovery across replacement as in [action 12](#12-prepare-the-container-for-the-first-historic-batch).
Retain the separate host transfer and local originals until custody and recovery are verified. Check
the copy off-site before treating the volume as backed up.

**Earlier 21 December rehearsals.** Temporary downtime is acceptable.
Sermon 689 recovered on an isolated copy through signed video round closeout and
separate signed release; corrected 703 (morning to evening, X10) passed the same route, and
so did a seven-service batch (five creates, 689, 703) under one operation and one release.
For future rounds fetch missing Scripture passages with `--apply` before the window.
Prepare the exact `historic_video` manifest binding up front
alongside both bundles. Check sitemap writability before release. If publication
commits before a sitemap failure, inspect the journal before retrying the same
authorisation. Verify public routes and CDN audio afterwards. All 82 candidates were screened.
Only 689 entered the first production batch. The review for 703 was simulated. The separate Palm Sunday replay left all 704 existing rows
unchanged. For manual reviews, including a plan-only item confirms it in the final order.
Preserve unverified plans separately. Run the Scripture passage preflight
on every exact media bundle before the window. See [programme §0.4](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md#04-getting-production-complete-the-map-2026-10-16).

**2026-12-20 read-only refresh** on `dc8791bdb`. Horizon and scheduler running, ingress
open, ten queues empty, all migrations applied. Items 1, 2 and 9 remain open before weekly
processing. Speaker identification was enabled in enforce mode, 21 of 25 active profiles had
zero centroids and no embeddings were enrolled. Sermon 764 remains the only default Visiting
Speaker. Only sermons were public by configuration. The asset audit still found 35 missing
transcripts, 804 present references and zero check errors. One CPU, 1,968 MiB RAM, 702 MiB
available, 1,139 MiB swap used and 25 GiB disk free. No load test or production changes.
See [programme §0.4](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md#04-getting-production-complete-the-map-2026-10-16).

**2026-11-17 W10 reconciliation** against deployed image `589d2d5a6`. The visit was read-only.
The dated dispositions below supersede the earlier counts and statuses where they differ.

| Item | Disposition |
|---|---|
| 1 | **Open before processing.** The effective setting and `.env.production` both had speaker identification enabled. |
| 2 | **Carried.** 21 of 25 active profiles have zero centroids. Deactivation is still pending. |
| 3 | **Carried for confirmation.** One sermon currently has the exact fallback label and default source, production ID 764 (2026-01-25 morning). The earlier list of 53 needs reconciling against current sermon IDs and assignments before using its proposals. |
| 4 | **Carried for listening.** The three probable voice mismatches still need identification and a disposition before enumerating bindings. |
| 5 | **Effective behaviour verified.** Only sermons are public. Neither exposure variable is set explicitly, so the desired restricted default is in effect. |
| 6 | **Carried for directory verification.** Both old RSS endpoints return 301 and both new feeds advertise their new URL. Apple Podcasts Connect and Spotify for Podcasters still need checking. |
| 7 | **Public heading checked.** Page 58 is Talks, has attached media, and its rendered heading image returns 200. A separate Talks page card image remains unverified. |

**2026-12-02/03 W10 refresh** on production image `55fc49797`. The visit was read-only.

| Item | Current disposition |
|---|---|
| 1 | **Open before processing.** Effective configuration and `.env.production` both show speaker identification enabled in `enforce` mode. |
| 2 | **Open.** 21 of 25 active profiles still have all-zero centroids. |
| 3 | **One production fallback remains.** ID 764 (2026-01-25 morning) is the only exact default "Visiting Speaker" label. Hold its binding to local 960 pending confirmation. The historical 53 were a local worklist and are not a production patch. |
| 4 | **Listening remains open.** The three voice discrepancies map to production IDs 26 (Andy Laws), 130/475/543 (Dave Manderscheid) and 92 (John Stevens). Keep these rows and labels as they stand and exclude the disputed recordings from any newly confirmed voice reference set until adjudicated. |
| 5 | **Restricted default verified.** Only sermons are public. Neither exposure variable is explicitly set. |
| 6 | **Public endpoints verified.** Both legacy feeds return 301 and the current feeds advertise the new canonical URLs. Directory-side confirmation remains open. |
| 7 | **Page heading verified.** Page 58 has a heading media record and its publicly rendered image responds. A separate Talks page card was not found on the public home, Christ or Church pages. |

---

## 1. Switch speaker identification off while the voice library is built

**Status:** not yet applied · **Urgency:** first step of [item 9](#9-set-up-the-new-speaker-naming-1456-video-plan-41f-w12)

Written in September for the old method, which the live code no longer uses. It matters now for another reason: with
naming on, the site names new sermons as soon as the library holds any voices, before anyone has measured it.

In `/srv/crockenhill/.env.production`:

```
SPEAKER_IDENTIFICATION_ENABLED=false
```

Then restart the app container so the config cache picks it up.

**Verify:**

```bash
cd /srv/crockenhill && docker compose -f docker-compose.prod.yml --env-file .env.production \
  exec -T app php artisan config:show media-processing.speaker_identification.enabled
```

Expect `false`. `IdentifySpeaker`'s first gate then records `outcome=skipped` and returns,
so no job chain changes and nothing else is affected.

## 3. Correct the 53 "Visiting Speaker" sermons

**Status:** not started · **Urgency:** low · **Needs a person, not a command**

`IdentifySpeaker` used to stamp a "Visiting Speaker" fallback on every declined match. The
cause is fixed; the existing rows are untouched and still carry a name nobody chose
(`preacher_source=default`).

[`SPEAKER-IDENTIFICATION-ROOT-CAUSE-2026-09-03.md`](SPEAKER-IDENTIFICATION-ROOT-CAUSE-2026-09-03.md)
§11.5 holds proposals for 32 of those recordings — 24 at a confidence band measured at
96–99% accuracy, 8 at ~87%, 2 too weak to use. They are proposals for confirmation, not
assignments.

## 4. Listen to three probable mislabels

**Status:** not started · **Urgency:** low · **Needs an ear**

Three preachers hold one archive and one production recording whose voices sit in impostor
territory, so one record of each pair is wrong (different people average 0.197, the same
person 0.662):

| name | across-set similarity |
|---|---|
| Andy Laws | **0.232** |
| Dave Manderscheid | **0.335** |
| John Stevens | **0.396** |

Detail in §11.6 of the same record, which also lists nine preacher name variants (typos and
organisation suffixes) each currently holding a separate preacher record and public sermon
listing.

---

## 5. Rename the children's-talk exposure variable (talks plan PR1)

**Status:** not yet applied · **Urgency:** with the deploy that ships `TalkType`

`CHILDRENS_TALKS_PUBLIC` is gone; per-type exposure is now one list. Sermons are always public
whatever the list says. In `/srv/crockenhill/.env.production`, remove `CHILDRENS_TALKS_PUBLIC`
if present and set the equivalent:

```
# was CHILDRENS_TALKS_PUBLIC=false (or unset)
PUBLIC_TALK_TYPES=sermon
# was CHILDRENS_TALKS_PUBLIC=true
PUBLIC_TALK_TYPES=sermon,childrens_talk
```

Then restart the app container so the config cache picks it up.

**Verify:**

```bash
cd /srv/crockenhill && docker compose -f docker-compose.prod.yml --env-file .env.production \
  exec -T app php artisan config:show church.talks.public_types
```

Leaving the old variable in place does nothing; forgetting the new one leaves children's talks
members-only, which is the safe default.

---

## 6. Move the podcast feeds in the directories (talks plan PR2)

**Status:** not yet applied · **Urgency:** soon after the deploy that moves `/christ/sermons` to `/christ/talks`

The feeds moved from `/christ/sermons/{morning,evening}/feed` to `/christ/talks/{morning,evening}/feed`.
The old URLs 301 and both feeds now carry `<itunes:new-feed-url>`, so subscribers' apps follow on
their own — but the directory listings are the one step that cannot be automated:

- **Apple Podcasts Connect:** for each show, confirm the feed URL has updated to the
  `/christ/talks/…/feed` address (Apple normally picks up `new-feed-url` itself; update by hand if not).
- **Spotify for Podcasters:** Settings → RSS feed → change each feed URL to the new address.

Keep `<itunes:new-feed-url>` in the feeds until both directories show the new URL, and keep
the 301s indefinitely.

## 7. Check the Talks nav page's heading image (talks plan PR2)

**Status:** not yet applied · **Urgency:** after the deploy

The migration `rename_sermons_nav_page_to_talks` renames nav page 58 from `sermons` / "Sermons"
to `talks` / "Talks" — no hand step. One thing to look at: if that page's heading image is
served from the storage fallback (`pages/headings/{size}/sermons.webp`) rather than a media-library
upload, it will stop showing, because the fallback path is built from the slug. Open
`/christ/talks` and the page card that links to it; if the image is missing, upload it on the
page in admin (or copy the files to `…/talks.webp`).

---

## 8. Archive every production sermon media file before any re-cut (audio-only service plan Q3a)

**Status:** partial, 21 December 2026. Complete before publishing a re-cut.
The original 689 MP3 was retrieved from the CDN before apply and remains at
`storage/scratch/readiness-860ecf558/2024-01-07-pm.mp3` (15,568,762 bytes, SHA-256
`f045222cbebee0489e041c46eae353ab4dfa63cc1b4f8cc0bab4dbd74e9e78ad`).
It matches the pre-apply census. Preserve it with its original path
`legacy/sermons/2024-01-07-pm.mp3` in the verified archive. This local copy and the
matching 703 sample do not establish complete archive coverage.

Re-cutting replaces a sermon's published audio. The 2014–2020 recordings exist only on production, and
production's copies of every other year are not proven to match the local archive. Take a listing of every
sermon media object production serves (path, size, sha256), copy every object to storage outside production,
and verify each copy against the listing. Nothing is deleted or changed on production. Also check that production
holds the 35 2003–13 files that are local only and absent from the August archive copy (`reclaimed-20260826`),
listed in the audio-only plan §2 and `storage/scratch/q6q7-20261118/hashes.json`. Done when the copy's
manifest matches the listing exactly, with the manifest kept beside the copy. See
`docs/plans/AUDIO-ONLY-SERVICE-RUNS-2026-11-17.md` §7 Q3.

---

## 9. Set up the new speaker naming ([#1456](https://github.com/GarethClarridge/crockenhill/issues/1456), video plan §4.1f W12)

**Status:** not started. Rewritten 24 December: there is no trial (`shadow`) period any more (register G32) ·
**Urgency:** before weekly services restart ([#1409](https://github.com/GarethClarridge/crockenhill/issues/1409))

The code and the ECAPA weights are live. The voice library is empty, so each new sermon records `skipped_no_library` and is
left unnamed. On 20 December the settings were on, in `enforce` mode, so **the site would start naming sermons as soon as the
library has recordings in it.** Item 1 switches naming off first.

1. **Do item 1.** The commands below work with naming switched off.
2. **Check the names the library would learn from.** It counts only sermons whose `preacher_source` is `id3` or `manual`. Count
   production's rows by `preacher_source`, and listen to the "Mark Drury" ones from 2025 on (28 on 3 December): the old
   process sometimes put Mark's name in by default. Do item 10 first, so that audio filed under the wrong sermon is left out.
3. **Build the library.** Preview `php artisan speakers:embed`, then run it with `--apply`. It took about 9 seconds a recording on the
   development machine. The server has one processor and 2 GB of memory, so try a few recordings first.
4. **Measure it.** `php artisan speakers:name --measure` scores the naming against the confirmed names, and `php artisan speakers:name`
   shows who it would name. Neither writes anything. **Judge it on visiting preachers named wrongly**, not the overall figure.
   On the development machine it named 574 of 883 and got two wrong, but only five of those named were visitors.
5. **Switch naming on:** `SPEAKER_IDENTIFICATION_ENABLED=true`. There is no `SPEAKER_IDENTIFICATION_MODE` any more. Restart the
   app container.
6. **Listen to the first few it names,** visitors above all. A wrong name is corrected on the sermon's admin page, and a name set by
   hand is never overwritten.

**Known limit:** the weekly pipeline does not collect written names. `speakers:extract-names` is a command
only, so on a new recording only the voice-alone bar can name; a speaker with fewer than ten confirmed
recordings is proposed or waits.

---

## 10. Withdraw sermon audio that holds another sermon's recording

After the release that adds the `wrong_recording` reason, and before item 9 step 3 so no copy enters the
voice library. First: production's sermon of 2006-05-28 evening, "God's Soverign Favour To David", holds
a copy of the 2006-05-14 "Ambition" recording (local row 284; operator listened 2026-11-26). The same applies to
four more (local rows 205, 271, 283 and 526, copies of 78, 116, 279 and 525). Confirm each production file
is the same copy, then run `php artisan sermons:record-without-recording <production id> wrong_recording
--evidence="Copy of <date> <title>" --judged-sha256=<hash of that file>`. 194 and 291 are to be
flagged, not unlinked (their audio is not the filed sermon; video plan §4.1f W12).

## 11. Stage the release procedure before the next push (deployment plan D1–D6)

**Status:** done 2026-12-17. Steps 1–5 were applied, and the first release (`052154b8e`, run 50092066248) went live with the release records seeded. The old host file is kept as `docker-compose.prod.yml.pre-release-script-20261217`. Still open: the pins from step 2, applied in a maintenance window by [Changing a pinned image](../operations/production.md#changing-a-pinned-image) (#1422). The orphan volume `crockenhill_app-transcripts` (0 files) can be removed with `docker volume rm` once you are happy. The rehearsals below are also still owed.

The next deploy refuses to touch the host until its `docker-compose.prod.yml` matches
`docker/production/compose.sha256`. It stops before any write, so pushing first is safe, but the
deploy fails until this is done. In a quiet window, with no media job running:

1. **Reconcile.** Diff the host file against the repository's previous version
   (`git show HEAD~1:docker-compose.prod.yml`, or the commit before `scripts/release.sh` landed),
   paying most attention to the persistent mounts. Fold any host-only difference that matters
   into the repository before staging. Note whether `.env.production` sets `IMAGE_TAG`; it is
   now unused.
2. **Record dependency versions** for D2's pins:
   `docker compose -f docker-compose.prod.yml --env-file .env.production images mysql redis caddy`
   (pins land in a later staged change, with a verified backup before any MySQL change).
3. **Stage.** Copy the repository's `docker-compose.prod.yml` to `/srv/crockenhill/` and check
   `sha256sum docker-compose.prod.yml` against `docker/production/compose.sha256`.
4. **Write `releases/running.env`** for the release now running, so manual Compose commands and
   the Production Audit workflow keep working until the first new release rewrites it:

   ```bash
   cd /srv/crockenhill && mkdir -p releases
   c=$(docker ps -q --filter label=com.docker.compose.service=app | head -n1)
   sha=$(docker inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$c" | sed -n 's/^APP_RELEASE_IDENTIFIER=//p')
   digest=$(docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$(docker inspect --format '{{.Image}}' "$c")" | sed -n 's|^ghcr.io/garethclarridge/crockenhill@||p' | head -n1)
   printf 'APP_IMAGE_DIGEST=%s\nRELEASE_SHA=%s\n' "$digest" "$sha" > releases/running.env
   ```

5. **Push.** The first release seeds `releases/known-good.env` from the verified running
   release, so a rollback target exists from then on.

From now on, the Compose commands elsewhere in this file need `--env-file releases/running.env`
after `--env-file .env.production`.

Rehearsals still owed, each recorded in the plan against its slice: two builds finishing in
reverse order and a re-run of an old run (D1). Dependency container IDs unchanged through a
deploy and a rollback (D2). A forced failed check promoting nothing, plus five-run timings
before and after (D4). A previous image starting with registry access disabled (D5). A failed
backup, a failed post-swap canary and a confirmed rollback against the migrated schema (D6).

---

## 12. Prepare the container for the first historic batch

**Status:** first batch published 2026-12-21. Rewritten 23 December for the release that carries
[#1406](https://github.com/GarethClarridge/crockenhill/issues/1406), which went live that morning (`475efa3f8`, 10:18 UTC) ·
**Urgency:** before the next batch

Reasons and evidence: findings IR3–IR9 and IR11 in the
[import review](HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md#21-december-import-review-findings-and-plan).

```bash
cd /srv/crockenhill
set -o pipefail
dc() { docker compose -f docker-compose.prod.yml --env-file .env.production --env-file releases/running.env "$@"; }
private=/var/www/html/storage/app/private
```

### Once, with the release that carries #1406

The release is out, so step 3 is done. Steps 4 and 5 are owed before the next batch. Whether steps 1 and 2 were done is not
recorded here: check step 1 on the server.

1. **Name the weekly transcription provider.** `SERVICE_TRANSCRIPTION_SERVICE` in `.env.production`
   must be the real one, not `mock` or missing. Runtime evidence is refused otherwise.
2. **Save anything still needed from the container's `storage/app/private`**, apart from
   `historic-quarantine`. The new volume starts empty, so this release still loses it. It is the last
   that does.
3. **Check that no Deploy is running. Then copy the new `docker-compose.prod.yml` to the host
   immediately before merging #1438 to `master`** (not before #1406 part B merges into #1438), as in
   [Changing infrastructure](../operations/production.md#changing-infrastructure). Too early, and every
   other deploy is refused. Not at all, and this one is.
4. **Afterwards, prove that the volume lasts.** Write a file, let the next release replace the container,
   then read it back and delete it. Check too that `storage/logs` has a `laravel-` file for today, and
   its size a week later: the files have no size limit.

   ```bash
   dc exec -T -u www app sh -c "date > $private/.persistence-check"
   dc exec -T -u www app cat "$private/.persistence-check"   # after the next release
   ```

5. **Put the saved ledger and evidence back**, then give the copies to `www`.

   ```bash
   dc cp <host folder>/historic-convergence "app:$private/"
   dc cp <host folder>/historic-import "app:$private/"
   dc exec -T -u root app chown -R www:www "$private/historic-convergence" "$private/historic-import"
   ```

### For a batch that replaces a pipeline-made sermon

Do this on your own computer while preparing the batch. The agreed wording for the 36 such sermons is in
`storage/scratch/overnight-20261223/list36/corrections.json`. No command reads that file. The binding takes
corrections from its mapping, one entry per run:

1. For each sermon in this batch that has an agreed correction, put it in that run's entry. Only `title`,
   `service`, `reference`, `series`, `summary` and `meta_description` can be corrected. Entries that only repeat the
   website's series can be left out.

   ```json
   [
     {"processing_key": "<run>", "target_sermon_id": 730, "corrections": {"title": "<agreed title>", "series": "<agreed series>"}},
     {"processing_key": "<run>", "target_sermon_id": 733}
   ]
   ```

2. Bind, with a census taken from production for this batch, then export Bundle B against the bound file.

   ```bash
   vendor/bin/sail artisan historic-import:bind-production-sermons --bundle=<bundle A> \
     --census=<census.jsonl> --mapping=<mapping.json> --output=<new bound A, under storage/scratch>
   ```

   A misspelt field, a run or sermon that does not match, a blank value or an unreadable reference is refused and
   nothing is written. **A correction you leave out is not noticed, and neither is a typing mistake in the wording
   itself**, so check the result against the agreed list:

   ```bash
   jq '.production_binding.entries[] | select(.corrections != []) | {target_sermon_id, corrections}' <bound A>
   ```

3. After publishing a corrected reference, look at the sermon's page. If the Bible passage is missing, production
   had not stored it: `sermons:enrich-scripture --dry-run` lists what it would fetch, and the same command
   without `--dry-run` fetches it.

### For every batch

1. **Hold releases.** Check that no Deploy run is in progress, then
   [create `releases/hold`](../operations/production.md#holding-releases). It does not stop a migration
   run by hand or a change to `CHURCH_SERVICES_PUBLIC_FROM`, so do neither. If the operation, its
   approval or its runtime evidence was prepared under an earlier release, prepare it again.
2. **Check the transfer.** Check the file hashes, and that `www` can read every staged file: the `find`
   should print nothing. The dry run prints the quarantine space, and an apply is refused if it
   would leave uploads less than their free-space floor.

   ```bash
   dc exec -T app php artisan config:show filesystems.disks.historic_staging.root
   dc exec -T -u www app find <staging folder> ! -readable
   ```

3. **Take the round dump and test-restore it.** The approval must name the dump, its SHA-256 and the
   date of the test restore. The check proves that they were recorded, not that the dump restores.
4. **Block ingress:** `import:ingress block --operation=<id> --reason=<why> --by=<you>`. Avoid admin
   edits until step 6 is done.
5. **Run every import command as `www` and keep its output.** Start with the dry run. Creating the
   service rows and converging them each need their own signed approval, passed as below. The plan
   expires an hour after the dry run unless you set `--expires-at`.
   **Leave both `-e` options out of every other command.** Where the approval is set but not used, it
   freezes sermon writes, so publishing would refuse.

   ```bash
   dc exec -T -u www -e APP_CONFIG_CACHE=/tmp/none.php \
     -e HISTORIC_IMPORT_PRODUCTION_APPROVAL=<approval path inside the container> \
     app php artisan <command> 2>&1 | tee -a <log on the host>
   ```

6. **After the apply**, expect "Services applied" to match the batch and no "held" lines. Run the exact
   audit and the replay. Release ingress (`import:ingress release --operation=<id>`), then run the
   closeout: exact closeout refuses while ingress is blocked.
7. **Copy the ledger and evidence off the server** after the apply, after closeout and after
   publication. They now survive a release, but the volume is their only copy. Without the ledger,
   `--resume` cannot tell which services are done.

   ```bash
   dc cp "app:$private/historic-convergence" <host folder>/
   dc cp "app:$private/historic-import" <host folder>/
   ```

8. **Publish with the separately signed release.** Its dry run checks that the sitemap can be written,
   and so does the release before it publishes anything. Check the old link, page, API and audio of a
   replaced sermon. If the sitemap step still fails, inspect the journal, then retry the same
   authorisation.
9. **Lift the hold.** Remove `releases/hold`, then re-run the latest Deploy run on `master`. Delete the
   staging copy before uploads resume, since they need 20 GB free.

**Before weekly processing restarts**, also check two settings with `config:show`.
`media-processing.service_structure.transcription_service` must name the real provider, not `mock`.
`media-processing.storage.service_artifact_disk` should be empty. If it is `service_artifacts`, its
default folder is on the private volume, which has no second copy.

## 13. Raise the upload limits (#1397)

**29 December · Verification only.** [#1397](https://github.com/GarethClarridge/crockenhill/issues/1397) records the limits, space and error handling as
complete. Steps below describe the original setup. Recheck current free space and arrange
one approved upload over 2 GB with an agreed processing outcome. Verify one accepted run
and no stalled validation. Change settings again only if a new check shows drift.

The app accepts livestreams up to 5 GB. It was 8 GB until 23 December 2026, but one upload needs about four
times its size free: nginx, PHP and Livewire each keep a copy while the upload is handled, and the app then
refuses the file unless twice its size is still free. That is 20 GiB for 5 GB, and the server had 26 GiB.

The pull request that raises the limits deploys when it merges, and changes nginx, PHP and Livewire by itself.
Two things on the host are changed by hand: the app's own limit and the file Caddy reads.

1. **Check the free disk** with `df -h`, when nothing has been uploaded for a day. It must be more than 20 GiB.
   A copy can stay for a day, so a second recording the same day needs 25 GiB. MySQL and Redis share this disk.
2. **Compare the Caddyfiles.** On 23 December the host's file differed from the repository's only by the upload
   limit, once the repository's copy took on the host's `:80` block. Keep any other difference that matters.
3. **Set the app's own limit before merging**, because it overrides the default in the code:
   `MEDIA_PROCESSING_LIVESTREAM_MAX_FILE_SIZE=5368709120` in `.env.production`. The deploy starts a new
   container, which reads it.
4. **Merge**, let the deploy finish, and check that `config:show media-processing.types.livestream.max_file_size`
   says 5368709120.
5. **Validate the new Caddyfile before using it.** Save it on the host as `Caddyfile.new`. Caddy keeps the old settings until it is reloaded, but a
   file that does not load takes the site down at its next restart:

   ```bash
   cd /srv/crockenhill && cp Caddyfile Caddyfile.before-1397
   in_caddy() { docker compose -f docker-compose.prod.yml --env-file .env.production --env-file releases/running.env exec -T caddy "$@"; }
   in_caddy sh -c 'cat > /tmp/Caddyfile' < Caddyfile.new
   in_caddy caddy validate --config /tmp/Caddyfile --adapter caddyfile
   ```

6. **Replace it in place** with `cat Caddyfile.new > Caddyfile`. Do not use `mv`: the container mounts this
   one file, and would go on reading the old one. Check that `in_caddy cat /etc/caddy/Caddyfile` shows the
   new limit, then run `in_caddy caddy reload --config /etc/caddy/Caddyfile`.
7. **Upload a real recording over 2 GB.** #1397 stays open until that works.

---

## 14. Clear out what has built up on the server

**Status:** not started · **Urgency:** low, but it makes room for large uploads

Found by a read-only audit on 23 December 2026. The server had 26 GB free, and uploads stop below 20 GB.
Do this when no recording is being processed. Check each size again first.

1. **System journal, 2.8 GB.** Nothing limits it, so it can reach 4 GB. Set a limit, then trim it:

   ```bash
   mkdir -p /etc/systemd/journald.conf.d
   printf '[Journal]\nSystemMaxUse=500M\n' > /etc/systemd/journald.conf.d/size.conf
   systemctl restart systemd-journald && journalctl --vacuum-size=500M
   ```

2. **Old application logs, 0.9 GB.** In the `app-logs` volume, nothing has written to `laravel.log`,
   `scheduler.log`, `scheduler.log.1`, `php-errors.log`, `queue-worker.log` or `horizon.log` since
   21 December. The dated `laravel-YYYY-MM-DD.log` files replaced them, so leave those. Look through
   `laravel.log` for anything still wanted before deleting it.
3. **MySQL change logs, 0.7 GB.** They are kept for 30 days, for a database of 33 MB. Seven days is enough
   beside the nightly backup. Check that last night's backup worked, then run in MySQL:

   ```sql
   SET PERSIST binlog_expire_logs_seconds = 604800;
   FLUSH BINARY LOGS;
   PURGE BINARY LOGS BEFORE NOW() - INTERVAL 7 DAY;
   ```

4. **An unused volume.** `docker volume rm crockenhill_app-transcripts` (empty, and the site no longer uses it).
5. **Settings nothing reads.** Remove `QUEUE_WORKER_MEMORY` and `OPENAI_MODEL` from `.env.production`.
   **Keep `CACHE_PREFIX`:** `config/cache.php` reads it, so removing it changes the name of every cached
   entry, and would probably sign everyone out. Sermon analysis reads `ANALYSIS_MODEL`, which is not set,
   so it uses the default `gpt-5.6-luna`. That is the model wanted, so nothing needs setting. The four
   `MYSQL_*` lines are not needed either, because Compose sets them from the `DB_*` ones. Leave those until
   MySQL is next changed (#1388), since removing them changes its container.

---

## 15. Get the live site sending email again (#1437)

**Status:** not started, set aside by the operator on 23 December 2026 · **Urgency:** health and backup
alerts, failed-processing warnings, account confirmation and password resets all depend on it

Mailgun refuses every message with `Forbidden (code 401)`. The log holds about 4,300 refusals from
11 June 2026 on, nearly all of them hourly health alerts and a few from sign-up. The last website
email known to have arrived was on 1 March. A test on 23 December failed the same way, so the December
package updates did not cause it. **Not known:** why Mailgun rejects the key. It may have been deleted
or replaced, or limited to certain IP addresses.

1. **Operator only.** In Mailgun's EU region, check the key's status and any IP restrictions, then
   create a sending key for `mg.crockenhill.org`. Put it in `MAILGUN_SECRET` in `.env.production`.
   Never paste it into a chat, an issue or this file.
2. Save the container's Docker log, because the next step deletes it.
3. Recreate only the app container so it reads the new value, then rebuild the cached settings.
   Wait if a recording is being processed. The site is briefly unavailable.

   ```bash
   cd /srv/crockenhill
   dc() { docker compose -f docker-compose.prod.yml --env-file .env.production --env-file releases/running.env "$@"; }
   dc up -d --no-deps --force-recreate app
   dc exec -T app php artisan optimize --except=views
   set -a; . ./releases/running.env; set +a
   ./scripts/post-deploy-smoke.sh
   ```

4. Send a password reset to your own account. The Bible request page does not exist on production, so
   it cannot be used for this.

   ```bash
   dc exec -T -u www app php artisan tinker --execute 'dump(Illuminate\Support\Facades\Password::sendResetLink(["email" => "<your account email>"]));'
   ```

   `passwords.sent` means that Mailgun accepted it, and an error shows its refusal. `passwords.throttled`
   means that one was asked for in the last minute.

**Verify:** the email arrives, and "Email Delivery" on `/health` is green after the next check.

**Before the key is replaced,** run step 4 once after the first release with the "Email Delivery" check.
The check starts green and learns of this outage only when an email is next refused. The command records
the refusal, and `/health` and the members home then show it within five minutes. `Mail::raw` would not
be recorded.

---

## 16. Close the recordings that never finished (#1460)

**Status:** not started · **Urgency:** low. Nothing is waiting for them

Production had 26 `pending` and 8 `processing` recordings on 23 December 2026. Once the release with the
"Unfinished Recordings" check is live, `/health` and the members home list the latest five and the total.
They send no email, because they stopped long ago.

Cancel them one at a time. Cancelling does not touch the sermon or its published files, but it does this:

- It replaces the run's step and error message, which are the evidence of what went wrong.
- **For a livestream, whole-service audio or auto-trimmed video it permanently deletes the run's working
  files, including the original upload if it is still there.** `MEDIA_PAUSE_TEMP_FILE_CLEANUP` does not
  prevent that. For other types it deletes nothing, but the six-hourly clean-up may then remove the
  upload.

1. **List them all.** This only reads. Leave out any that is still being processed, which `updated_at`
   shows:

   ```bash
   cd /srv/crockenhill
   dc() { docker compose -f docker-compose.prod.yml --env-file .env.production --env-file releases/running.env "$@"; }
   dc exec -T -u www app php artisan tinker --execute 'App\Models\MediaProcessingLog::query()->notSuperseded()->whereNull("historic_import_operation_id")->whereIn("status", ["pending", "started", "processing"])->orderBy("id")->toBase()->get(["id", "status", "current_step", "created_at", "updated_at", "sermon_id"])->each(function ($run) { echo json_encode($run), PHP_EOL; });'
   ```

2. **Record the run, and keep the output:**

   ```bash
   dc exec -T -u www app php artisan tinker --execute 'dump(App\Models\MediaProcessingLog::findOrFail(<run number>)->only(["processing_id", "processing_type", "status", "current_step", "created_at", "updated_at", "sermon_id", "source_file_path"]));'
   ```

3. **Check that it is the right one.** A `pending` run whose step is `preparing`, with no
   `source_file_path`, is a leftover from the upload form used before 16 February 2026, and has nothing to
   lose. For a `processing` run, play its sermon on the site first. If `source_file_path` names a file that
   is the only copy, copy it off the server.
4. **Cancel it**, using the `processing_id` from step 2. Expect `success` to be `true`:

   ```bash
   dc exec -T -u www app php artisan tinker --execute 'dump(app(App\Services\Processing\UnifiedMediaProcessor::class)->cancel("<processing_id>"));'
   ```

---

## 17. Repair stored titles such as "28Th June" ([#1370](https://github.com/GarethClarridge/crockenhill/issues/1370))

**Status:** not started. The code is live; the plan for it is [design system 1.1](DESIGN-SYSTEM-REFRESH-2026-07-20.md) ·
**Urgency:** low. Wrong capitals in some sermon and talk titles

Do not apply it between a historic production census and its batch: the census is bound to each whole sermon row, so the batch
would refuse a repaired sermon. Read the dry run first, because it does not show everything a save can change (the command's docblock
lists the rest). `dc` is defined in [action 12](#12-prepare-the-container-for-the-first-historic-batch).

```bash
dc exec -T -u www app php artisan sermons:fix-title-ordinals            # dry run
dc exec -T -u www app php artisan sermons:fix-title-ordinals --apply
```

---

## 18. Remove the old voice and structure settings ([#1508](https://github.com/GarethClarridge/crockenhill/issues/1508), [#1507](https://github.com/GarethClarridge/crockenhill/issues/1507))

**Status:** not started · **Urgency:** low, once the release that carries both is live. Nothing reads them after that

Delete any of these lines that are in `/srv/crockenhill/.env.production`:

```
SPEAKER_IDENTIFICATION_MODE
SPEAKER_IDENTIFICATION_PROVIDER
SPEAKER_MODEL_VERSION
SPEAKER_ACCEPT_THRESHOLD
SPEAKER_MARGIN_THRESHOLD
SPEAKER_EXTRACTION_DURATION
SPEAKER_SCRIPT_PATH
SERVICE_STRUCTURE_MODE
SERVICE_STRUCTURE_SHADOW_MODEL
```

Keep `SPEAKER_IDENTIFICATION_ENABLED` and any `SPEAKER_NAMING_…` line.

---

## 19. Switch on error alerts ([#1432](https://github.com/GarethClarridge/crockenhill/issues/1432))

**Status:** not started. The code sends nothing until this is done · **Urgency:** next. Nobody is told of an error today

1. **Operator only.** Create an account at sentry.io. Choose the **European Union** as the data storage
   location: it cannot be changed later. Create a project for **Laravel**, and an alert that emails you
   about each new issue. In the project's Security & Privacy settings, turn on "Prevent Storing of IP
   Addresses".
2. Copy the project's DSN, its address for reports. An EU one contains `.de.sentry.io`. Add it to
   `/srv/crockenhill/.env.production`, and nowhere else:

   ```
   SENTRY_LARAVEL_DSN=
   ```

3. Recreate the app container and rebuild the cached settings, as in steps 2 and 3 of
   [action 15](#15-get-the-live-site-sending-email-again-1437).
4. Send a test error. Do not use `sentry:test`: it skips the site's privacy filter.

   ```bash
   dc exec -T -u www app php artisan tinker --execute 'report(new RuntimeException("Testing error alerts"));'
   ```

**Verify:** the email arrives. In Sentry, the error names the release in `releases/running.env`, says "The
full message is in the site's log" and shows no message, user or address.

**To switch it off,** empty the value and repeat step 3.

---

## 20. Fill in the Sunday rota for the first time ([#1598](https://github.com/GarethClarridge/crockenhill/issues/1598))

**Status:** waits for the release · **Urgency:** optional. The scheduler does the same at 03:00 the next morning

```bash
dc exec -T -u www app php artisan rota:add-sundays
```

It adds the Sundays and services missing from last Sunday to the end of next year, and changes nothing
already there, so it is safe to repeat.

**Verify:** a second run says "Sundays added to the rota: 0". The rota page no longer offers to add
missing Sundays.

---

## 21. Turn on the members' list ([#1606](https://github.com/GarethClarridge/crockenhill/issues/1606))

**Status:** waits for the release · **Urgency:** now. Until this is done, anyone who signs up and confirms
an email address can use the members' area, and the site does not show a sign-up link

1. Open `/admin/member-list`. Paste the email column from the members' contact list, check the changes and
   save them.
2. Look at "Accounts that would lose access". Approve your own address if it is there, and any account the
   church uses to upload recordings: it stops working otherwise. Leave anybody who is not a member.
3. Add this to `/srv/crockenhill/.env.production`:

   ```
   MEMBERS_LIST_REQUIRED=true
   ```

4. Recreate the app container and rebuild the cached settings, as in steps 2 and 3 of
   [action 15](#15-get-the-live-site-sending-email-again-1437).

**Verify:** you can still open `/admin/member-list`, and it says the list is in use. The login page offers
"Sign up". An account that is not on the list sees "Members only". The next upload through the API works.

**If you are locked out:** `dc exec -u www app php artisan members:recover-admin <your address>`. To switch the
list off, remove the line and repeat step 4.

---

## Not on this list

The old Resemblyzer profiles are not re-enrolled: the ECAPA library (item 9) replaced them. Item 2, which retired the empty ones,
was dropped on 25 December: #1508 removed the code that read them, and a later release drops their tables.
