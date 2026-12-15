# Volunteer service review

A volunteer who attended should be able to name the first decision, find the clip, explain what approval does and recognise completion without training. Test this with an unfamiliar volunteer before treating the design as validated.

## Status on 15 December 2026

Delivery steps 1–4 are implemented. The page groups questions by decision across uploads. Leaving a question for later keeps it open. Bulk confirmation is limited to eligible sections shown to the reviewer. Saving corrections, approving a clip and publishing it remain separate actions.

The recorded order and plan comparison share one page. Reviewers can seek within a local candidate clip and preview a shorter ending before saving. The comparison still shows unmatched items. The investigation below remains separate and its counts describe the 12 December local data.

Verification on 15 December completed step 5. All 171 focused tests and 68 Dusk tests passed, including narrow-screen review and keyboard interaction. Pint passed and PHPStan reported zero errors. The parallel run reported 12,789 tests with two skips, 199 PHPUnit notices and no failures.

**Still open** — run the walkthrough below with someone unfamiliar with the page before signing off volunteer usability.

## Delivery

1. Lead with unanswered questions across all uploads. Count actionable cards, show progress, let people leave a question unanswered and return to it. Keep plan conflicts, held sermons, missing sermons, structure questions, song matches, speaker checks and publication decisions reachable. Preserve processing, missing recording and failure states. Never infer completion from the visible subset.
2. Give each decision context, a preview where available, plain choices and an explicit consequence. Show the known speaker with one searchable correction field. Explain talk categories. Save changes before approval and respect existing media, publication and review checks. Distinguish approval, publication and withholding.
3. Show the recorded order once. Keep routine transitions, transcripts, matching notes, original plan and technical details available on demand. Keep the plan visible when there is no usable recording. Retain manual editing, timing, splitting, merging and upload recovery.
4. Let reviewers listen near cuts, move in seconds, mark times and preview within available media. Keep clock entry and existing bounds. A clip cannot supply footage outside itself.
5. Verify with Sail feature tests, browser interactions including keyboard and narrow screens, static analysis and the parallel suite. Check deferred items survive as outstanding work, and distinguish a completed review from a queued publication.

## What a volunteer should see

Open the date and service, then read the outstanding questions. With several checks, jump to one by title. Each card represents one form, so several concerns about a single clip share one decision. A recording with disputed events lists its individual questions together. Earlier uploads carry their upload dates. The service list remains the place to choose another service.

| Situation | First decision | What happens next |
| --- | --- | --- |
| Talk | Identify the talk and speaker. Watch the end if necessary. | Save corrections first. A shorter clip needs preparing again. Approve publication separately once the clip is ready. |
| Reading or song | Check the passage or song and compare it with the plan. | Confirm a correct identification or save corrections. A song with a timing concern needs a listen. |
| Sermon | Select the reading, sermon parts and closing prayer by name and time. | Save the selection. A hold may still need resolving. |
| Missing sermon | Identify the sermon or explain what happened instead. | Confirming absence lets processing finish without a sermon. |
| Disputed order | Listen, choose a version or supply the correction. | Show what was recorded and explain if clips need making again. |
| Conflicting plans | Compare sources and choose which updates to keep. | Save the amended plan. Leave unselected updates pending. |
| Unsure | Leave the question for later. | Pause playback and move on. Keep the underlying review open. Returning to the page shows unanswered questions again. |
| No outstanding work | Check what is published or waiting for publication. | Return to the list of services needing attention. Processing, failed uploads and missing recordings have separate messages. |

Separate the recording from its source records. Read through the events in order, reveal introductions when useful, open a row for the transcript or corrections, and compare other entries separately. Shortening an extracted talk is distinct from setting the start and end of a future cut in the full recording. Only offer playback from the media the existing admin routes can serve.

## Walkthrough before sign-off

Give someone who attended the service the page without instructions. Within ten seconds, can they say what needs checking and why? Can they find the relevant audio, decide what will happen if they approve, and tell when they are finished? Repeat with a service with several questions, a missing recording and a service where all checks are complete. Try leaving the first question open while resolving the second. Check the result on a phone and with the keyboard alone.

## Matching investigation for a separate change

Local service 570, morning of 19 May 2024, showed 19 recorded rows followed by 11 plan-only rows. Welcome, Opening prayer, Prayer of intercession, God’s upside-down kingdom and Closing prayer appeared both recording-only and plan-only. The keys of the kingdom (section 2276) matched Heidelberg-week31-keys.pptx while an identically titled plan row remained unmatched. Notices matched Notices2024Looped.pptx, with Notices and Notices2024NotLooped.pptx also left over.

These are observations from the local presenter, not evidence of production prevalence. Compare item provenance, projection identities and persisted links before and after combining slides, emails and recording-derived items. Check repeated legitimate occurrences separately. Do not deduplicate by title, rewrite links or change matching here. Keep every unmatched entry inspectable in the comparison.

### Direction of the links

A second read of local data on 12 December 2026 narrowed the problem. Of the 11 extra rows, eight were marked `observed_only` and sourced solely from the livestream. Each already pointed to a section in the displayed recording via `church_service_items.livestream_service_section_id`.

| Service item | Section it points to | Section’s own item link |
| --- | --- | --- |
| 8492 Welcome | 2268 | none |
| 16412 Notices | 2269 | 3827 Notices2024Looped.pptx |
| 16413 Paul’s trustworthy saying | 2270 | 3833 Reading |
| 37111 Opening prayer | 2275 | none |
| 37112 The keys of the kingdom | 2276 | 3831 Heidelberg-week31-keys.pptx |
| 35245 Prayer of intercession | 2278 | none |
| 37113 God’s upside-down kingdom | 174966 | none |
| 37114 Closing prayer | 174969 | none |

The remaining three were OpenLP items (3828, 3837 and 3838). A missing link does not establish that a song was omitted.

In `ServiceRecordTimeline`, consumption for the plan comparison uses the section’s active item, then expected and matched IDs. The final loop emits every unconsumed item as `planned_only`, regardless of its occurrence state. This explains how a recording-derived item can receive a misleading label. It does not establish which link should win.

Across the local database, 2,929 active `ChurchServiceItem` rows were `observed_only` with a non-null section ID and an existing `livestreamServiceSection`. Filtering that set with `whereDoesntHave('serviceSections')` left **247 items across 53 services**. This counts asymmetric relationships, not confirmed duplicate UI rows. It includes no check for fallback metadata, implicit song matches or which recording is current. Investigate the five empty links separately from the three links to other legitimate evidence. Preserve repeated songs, deliberate overrides and slide provenance in any future fix.
