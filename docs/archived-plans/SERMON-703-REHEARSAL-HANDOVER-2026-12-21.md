> **Archived 29 December 2026.** The rehearsal ended on 21 December. Programme §0.4 owns disposition. Sermon 703 remains held for review.
> Historical evidence only. See the [plans index](../plans/README.md).

# Claude handover — sermon 703, 21 December 2026

**Completed 21 December 2026.** Outcome recorded in programme §0.4 ("Corrected incumbent 703"); evidence in `round703/evidence.list`.

Continue the isolated rehearsal of the corrected incumbent replacement. Read AGENTS.md,
[programme §0.4](../plans/HISTORIC-IMPORT-INCREMENTAL-CONVERGENCE-2026-08-14.md) and
[decision X10](../plans/HISTORIC-IMPORT-DECISIONS-2026-09-03.md). HEAD at pause was
`e659dc8a1`. Documentation commits `a1d97749a` and `e659dc8a1` record the
successful 689 round. No application changes. G22 stays frozen, weekly processing
stays paused. No production mutations, release or main-checkout data work.
All three rehearsal containers were stopped at handover.

## Decisions and evidence

- X10 binds **703** (slug `persistant-prayer`) to **1179**, Sunday 3 March 2024
  **evening**. Correct only service. Keep the original title “Persistant prayer”,
  slug, Mark Drury and Luke 18:1–8. **702** stays morning with run 958.
  Do not join by the incorrect morning label. Source service 1039, sermon 1098,
  processing key `f20e7de3-3b1f-49b4-87d3-b858fd533e63`.
- The operator explicitly answered “Confirm one sermon with the reading included”
  for this isolated rehearsal only. Luke 18:1–8 at 59–124 seconds belongs inside
  the sermon. Section 2365 has only `structure_low_confidence`. Its existing boundary
  decision requires no review. Do not recut or create an additional reading.
- Service 1039 is recording-only, no plans or pending proposals. Six livestream
  revisions exist. The sole active source has one assertion, “Introduction to
  Persistent Prayer”. Historical items include duplicate positions, so use the
  active assertion. The source and destination had matching empty plan evidence.
- Downloaded the incumbent through its public audio link. SHA-256 matches the
  refreshed census. No private production access was needed.

## Where work stopped

Private root relative to checkout is
`storage/scratch/deploy-readiness-20261116-wp58/refresh-20261220/`.
Work in `round703/`. Verify `shasum -a 256 -c inputs.sha256` there.
The MP3 is in `public/legacy/sermons/2024-03-03pm.mp3`. Keep the local signing
key private. Check free space first. Only about 1 GiB remained internally.
The graph scan found eight files totalling about 174 MB on /Volumes/Staging.
Files have not been staged. Prefer external scratch if space is tight.

The only review test was `source.php` inside a rolled-back transaction in
`fresh_source`. ConfirmServiceSection cleared the section flag but the service
still had needs_review=true. The script wrote graph-1179.json and rolled back.
**No saved review, export, destination database round703, apply, closeout or
release exists yet.** boot.php, dest.php and run.sh are adapted scaffolding.
Do not assume the scripts are finished.

## Resume

1. Check the internal Docker network `crockenhill-w10-isolated-20261220`.
   Start only `crockenhill-w10-isolated-{mysql,export,dest2}-20261220` and wait
   for MySQL. In round703, source run.sh and use src for the rollback-only probe.
   Keep the source and destination guards. Stop all three when finished.
2. Extend source.php within the transaction. Use ReviewChurchServiceEvidence
   with empty proposal IDs and resolutions, the active assertion as one included
   observed item, the rehearsal user, current revision and hash. Inspect the
   actual result. Require exactly one final item and no review flag. Never set
   flags directly. Check that the export maps this revision to the same assertion
   after section confirmation. See ../followup/observed/palm.php for the export
   pattern. Palm had plans and a proposal, so do not copy its temporary plan tables,
   proposal logic, exclusions or destination IDs. Check reviewer email hash and
   destination identity. If the service review cannot be represented, retain the hold.
3. Use ../followup/files.py from round703 with argument 1179 after checking space.
   Recover the batch hash from ../followup/runs.tsv for run 1179. Export A,
   bind against ../production-census.jsonl with target_sermon_id 703 and
   corrections {"service":"evening"}, then export B against the bound A.
   Verify staging hashes and run the exact Scripture preflight. Check whether
   service-artifact paths and reviewer mapping need the Palm-specific handling.
4. Restore a new isolated round703 from ../round689/backup.sql.gz after checking
   backup.sha256 in that directory. It is the observed_copy dump from before 689.
   Verify 702 and 703 against baseline and confirm the evening service is absent.
   Use a fresh operation, new manifest and exact bundles. Adapt ../round689/prove.sh,
   round.php and verify.php after inspecting all hardcoded IDs, paths, DB guards,
   hashes, run and service keys. Derive the operation ID from preparation. The
   expected service identity is 2024-03-03|evening. Never run 689 scripts unchanged.
5. Follow §0.4 signed round proof. Bind historic_video, video_services and
   convergence at preparation. Verify exact audit, unchanged replay, seven
   reports, genuine signed round closeout and separately signed local release.
   Never edit operation state or target fingerprints. Use the writable sitemap
   path during release and original web root for HTTP checks. Verify service
   correction history, morning 702 and all 703 other incumbent rows, original MP3,
   redirect, dated page, API, sitemap and served replacement audio. Check evening
   versus morning feed membership where applicable. Keep all evidence private.
   A successful copy proves no production approval. Record any remaining hold.
