# Volunteer service review

A volunteer who attended should be able to name the first decision, find the clip, explain what approval does and recognise completion without training. Test this with an unfamiliar volunteer before treating the design as validated.

## Delivery on 18 December 2026

- **A16, V2 and V3.** The comparison uses the projector’s full decision key, describes the legacy guard as a risk of losing items, and shows notices and chapter times in readable form.
- **A4.** Consecutive interrupted talks such as 2060, 174802 and 174804 now share one question when all are ready for that decision. Confirming separate talks records an answer on each, and a change to the clips invalidates the group.
- **A18.** Approval, the approved job and automatic judgement check neighbouring talks in the same recording. Readings, prayers and brief “Other” sections of up to ten seconds can separate a talk from its ending. The local check on 1110 blocked 4536 for 4539. The merge test covers the intervening greeting and discards the earlier candidate. No live clip was merged.
- **A17 and A19.** Only an identified edge on the same item can replace a section question. On 991 and 995 the nearby disputes concern the presence of readings, so the song and sermon retain their checks. Of 29 local low-confidence talks, 25 had a reviewed type and none had a bound start answer. The page asks those talks about their edges, keeping any fragment question.
- **V12, A21, A22 and A27.** A volunteer can record a preached passage, open corrections from a negative answer and see when a clip is withheld. The operator sees missing sources, word timings and stale sermon text. Empty speech segments cannot be chosen. Song approval waits for a pending clip. Unmatched text guesses that name a Bible book or passage are filtered. Recorded speaker matches are preserved.
- **A20 and V15.** The flag recalculator checks current item links, preserving an unresolved pair. The scoped local recalculation cleared 980, 190536, 1487 and 460960. A second dry run found zero further changes. Services 675 and 710 remain open with canonical revision 1 and no reviewed revision. Both services can link to the same inbox email. A held order is labelled as held and resolved single orders no longer offer another edit.
- **A23–A26, read-only local checks.** All proposed OpenLP song IDs were present in 18 of 24 services. Membership says nothing about repetitions, order or omitted items. The merge dry run held all 25 services, 13 for standing reasons and 12 for visible row changes. Emails 5, 6 and 10 all cite a missing ignored line. Email 6 also uses line 13 more than once. Keep validation in force pending a corrected extraction and operator review. Of 86 pending approvals, 54 needed approval, 21 belonged to retired runs, five had blocked cuts, three had manual holds and one had a possible missing ending. Two, including 1928, passed the judgement with unverified history. The answer recorded on 1928 concerns its talk type alone. No proposal, email or publication was actioned.

**Local transcript reconciliation.** Run 1274 already held the current derivation. Reconciliation cleared the stale flags on 3433 and 3437 without rewriting any text. Service 768 remains open. Run 1244 still has an unsettled span on 3037. Run 1145 failed without a sermon.

**Verification.** The clean Sail parallel run completed 12,974 tests without errors or failures, with one skip and 199 PHPUnit notices. All 75 Dusk tests passed, including the mobile group confirmation and correction controls. PHPStan reported zero errors. Pint ran on the changed PHP files explicitly because Git ownership checks prevented dirty-file discovery inside Sail.

**Still open.** The human checks below and the volunteer walkthrough remain. The interrupted group still needs a person to decide whether the talks are separate. The email parser and the decisions on changed proposal rows require separate follow-up. Do not count these checks as decisions saved.

## Status on 17 December 2026

Delivery steps 1–4 are implemented. The page groups questions by decision across uploads. Leaving a question for later keeps it open. A held section asks one question at a time, and each answer settles only its own question (431898f8c). The bulk "Confirm these items are correct" button was removed on 17 December (136425c96), because a bulk confirm answers questions the page has not yet asked. A held song asks its doubt as a question whose answers publish or adjust it. Where a cut was refused at an edge, the page asks where the clip starts or ends (7f32b3155).

The recorded order and plan comparison share one page. Reviewers can seek within a local candidate clip and preview a shorter ending before saving. The comparison still shows unmatched items. The investigation below remains separate and its counts describe the 12 December local data.

Verification on 15 December completed step 5. All 171 focused tests and 68 Dusk tests passed, including narrow-screen review and keyboard interaction. Pint passed and PHPStan reported zero errors. The parallel run reported 12,789 tests with two skips, 199 PHPUnit notices and no failures.

The [review question redesign](#review-question-redesign) now covers structure, talk and song checks. Missing-sermon previews await a real example. The verification above covers the original delivery only.

**Next work.** Follow the [December 16 backlog sequence](SERVICE-REVIEW-BACKLOG-2026-12-09.md#december-16-delivery-sequence) to remove unnecessary questions before further interface work. The local inventory listed 166 sections with a human decision on 17 December (238 on 16 December evening, 251 before steps 1 and 2). See the [17 December recount](SERVICE-REVIEW-BACKLOG-2026-12-09.md#recount-17-december). Run the [walkthrough](#walkthrough-before-sign-off) with someone unfamiliar with the page before signing off volunteer usability. A [simulated volunteer pass on 17 December](#simulated-volunteer-pass--17-december-2026) lists nine problems that stop a volunteer finishing (V1–V9) and fifteen automation candidates (A1–A15). A1, V4 (with A5's organisation answer) and V5 are built. The [safety check](#safety-check-of-a2a15--17-december-2026-late) found most of A2–A15 unsafe as worded. Work only from its verdicts: the narrower A2, A3 with binding, A4, A12 reworded and A13 split. A7 is built as T15 and applied locally.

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

## Review question redesign

Proposed on 15 December 2026. Ask volunteers what they heard. Show the part of the recording that distinguishes the answers and explain what each answer will change.

### Delivery status — 15 December 2026

The page side of steps 1, 2 and 4 is built, with step 3 for the structure questions and (16 December) the talk and song section checks. `EnsembleQuestionFocus` holds the shared comparison and the question, previews and choices. `EnsembleReviewExport` now uses its comparison and sermon-stretch grouping. The export's own clip windows are unchanged.

- Each structure question is its own check, headed by the question it asks. A reading or prayer that is exactly a disputed sermon stretch is asked and counted once, and both answers are saved together.
- Previews cover the disputed stretch with ten seconds either side, clamped to the recording. Candidates more than 60 seconds apart also get a preview each. Marks show each candidate. The transcript shows only the cues in the preview, with the disputed words highlighted. Playback stops at the preview's end. Replay, five-second steps, 30 seconds more context and the whole section are offered. Without the archived recording, the prepared clip is used on its own clock and the page says what it can't play.
- Choices are one per distinct outcome, each with its consequence. The page looks the answers up on the server, so it never sends an answer kind or a version. Removal sits under "Other corrections". Where an identity choice leaves several endings, the question asks in stages; otherwise each choice names both. A correction can be listened to before it is saved. Uncovered speech can be played.
- "Skip for now" saves nothing. "I'm not sure" saves a deferral. Both leave the question outstanding. Recorded answers read back in the words of the choice that saved them.

Verified on 15 December:
- The 120 focused tests passed, including fixtures from 1025, 930, 938 and 967 and a sermon-stretch pair.
- All 69 Dusk tests passed. The new browser test, at 390 px wide, checks that playback starts at the preview and stops at its end. It also checks replay, a keyboard step back and the pause on skipping.
- PHPStan reported zero errors.
- The parallel run reported 12,824 tests, two skipped and 199 PHPUnit notices. Seven failed in `WatchHistoricRerunCommandTest`, and the same seven fail on the committed tree without this change.

**Step 4's impossible references, done 16 December.** The composer drops a reference no passage answers where draws become claims, so it makes no claim, like a missing one, and joins the one citing variant. Of 1,827 references banked on 457 local runs, 10 do not parse, in five runs. Replayed against HEAD (`storage/scratch/impossible-references-20261216/`):
- 1092 no longer asks about its reading (Hosea 11:12–12:14). Draws 0 and 1 now form one variant instead of splitting over two spellings, so the composed sermon runs to 34:16.8. The prayer inside the disputed stretch is stored as its own disputed section, but the page asks it with the sermon ending as one question. Two questions become one.
- 1327's vague "Genesis 45 and a second passage not identifiable from the transcript" joins "Genesis 45; 2 Corinthians 5", which covers the same span. The same two questions remain.
- 1042, 1211 and 1324 are unchanged.

**Judgement calls, built 16 December.** Each structure question except a missing sermon or reduced coverage offers "This is a judgement call" beside "I'm not sure". It saves an acceptance, so the proposal stands and the question closes, marked `judgement_call` with the question's class: the check, the section type and what the versions disagree on (`sermon:end`, `bible_reading:presence`). Where a reading or prayer settles a sermon stretch, both questions are saved together. The ruling reads back as "A judgement call: the proposal was kept". The question snapshot keeps both candidate points. `structure:ensemble-batch-report` counts judgement calls by class, apart from confirmations and corrections; that is the list of classes needing a default. Page answers never feed the ruled regression set, which `scripts/rulings/gather.py` builds from the listening pages. Asking what the speech says, rather than where it belongs, is part of step 3.

**Step 3 for the section checks, built 16 December.** `SectionCheckFocus` picks the stretch that answers each section check. Previews play from the archived recording on the same player as the structure questions (`recording-player-state` and `recording-previews` partials), above the clip as it will be published. Local human checks, 15 December inventory: 114 talk type, 77 talk speaker, 96 held songs.
- Talk type and speaker: 20 seconds before the talk to 45 seconds in. Of 147 talk checks, the speaker was named 12.5–18 s before three talks and within 6 s of three more. Matching proposed names found only those and matched a prayer for an eight-way "John" tie, so it was dropped for the fixed lead-in.
- Held songs: the edge the review reasons doubt, ten seconds either side. End: trailing content, singing past the cut, closing missing. Start: introduction moved, quiet introduction, opening missing. Lyrics outside the clip: the side they lie on. Other reasons: both edges, or the whole of a clip of three minutes or less. Local split: 32 end, 21 start, 18 both, 24 whole or both by length.
- Song identification: the 25 seconds with the most transcribed words, else the opening. No local check needs a person (all 0 human; RA4 repairs them).
- No words are marked as disputed on a section check.
- Not built: missing sermon. No local run is offered "Was there a sermon?" and no banked composition has a `sermon_absence` question. Build it when one exists.

**Not yet done.** The volunteer walkthrough.

**Added 15 December: judgement calls (register Q17, K23).** The choices give no way to say an answer has no repeatable answer. The reviewer can only pick one or press "I'm not sure", which defers the question, so a 50:50 call gets saved as a firm ruling. Add "This is a judgement call". It closes the question, saves `either` with both points and lists the question's class as needing a class default. Outcomes settled by a class default record that fact and stay out of the ruled regression set. Where a question asks whether speech belongs to an item, ask instead what the speech says ("does the speaker sum up the sermon, or only announce the hymn?") and let the rule map the answer to a cut. K23's recap rule for sermon endings before a hymn is a separate change under K21.

### What needs fixing

The latest stored structure results for 74 local recordings contained 102 open disputes. In 61, at least one interpretation omitted the section. Of the remainder, 13 differed at the end, 10 at the start, 15 at both ends and three had identical timings. Some timing differences also involved identity or plan links. These counts describe local data only. The examples below describe the choices, without assuming which interpretation is correct.

The admin page spans every alternative plus ten seconds either side. It takes the first 12 transcript cues around the proposed section, so an ending question can show the introduction. Reviewers must compare nearly identical timestamps and work out whether choosing a version differs from keeping the proposal. Removing the whole section appears alongside routine timing choices.

### First acceptance case — service 720, recording 1025

Both versions of *Make Every Effort* (2 Peter 1:5–11) start at 32:29.16. They end at 1:05:41.33 and 1:06:25. The disputed 43.67 seconds may contain the conclusion or the introduction to the next hymn.

**Where does the sermon finish?** Show the title and passage once. Play 1:05:31–1:06:35 by default, marking both possible endings on the recording clock. Show the matching transcript inline with the disputed words highlighted. Keep precise source times for playback and saving.

**What do you hear after 1:05:41?**

| Answer | Result |
| --- | --- |
| The sermon or closing prayer continues to 1:06:25 | Use the later ending |
| The next part of the service begins | Use the earlier ending |
| The sermon finishes somewhere in between | Open the ending correction at this passage and preview before saving |
| I’m not sure | Leave the decision open |

Offer replay, five-second steps, more context, the whole section and other corrections. Explain that the answer is saved and an administrator must remake the prepared clips. A volunteer should be able to decide after about a minute of listening without seeking through a 34-minute sermon.

### Delivery order

1. **Focus timing questions.** Compare the proposed section and alternatives. For one disputed boundary, play from ten seconds before the earliest candidate to ten seconds after the latest. For widely separated candidates, offer short labelled previews at each point and continuous playback between them. For two disputed boundaries, provide separate start and end previews. Select transcript cues overlapping each preview, keeping the disputed words visible. Clamp playback to available media and distinguish recording time from elapsed clip time. If the clip omits the disputed interval, use the archived recording where available or explain the gap and show available transcript evidence.
2. **Ask about the specific disagreement.** Use the question as the card and navigation heading. Show one choice per distinct outcome. Keep exceptional actions such as removing a sermon under other corrections. Where identity and timing both differ, ask in stages and show only compatible choices. Offer manual correction for other combinations. Keep the consequence visible and put processing counts and diagnostics in details.
3. **Apply the same approach to other checks.** For a missing sermon, present likely speeches with identifying words and playable excerpts. For speaker checks, start at an introduction or clear speech. For song identification, play recognisable lyrics. For incomplete songs, preview the suspect transition. For suspected loops, play both occurrences. For uncovered speech, play the gap itself. Use neutral wording and retain wider context whenever the evidence is inconclusive.
4. **Reduce unnecessary questions and clarify progress.** Resolve reference differences before raising a dispute. A reference that cannot exist, such as Hosea 11:12–14 when Hosea 11 has 12 verses, makes no claim. It no longer falls back to its raw text, so formatting differences in it cannot create a dispute. Preserve meaningful chapter, verse, plan and occurrence differences. Count each independently answerable question once, even when several share a recording. Distinguish skipping for this visit from saving an unresolved answer. Both remain outstanding. Keep recorded answers readable in the same terms as the original choices.

### Additional cases to verify

| Local recording | Decision and evidence |
| --- | --- |
| 930 | Where does Luke 1:39–56 begin? Preview 15:24 and 18:10 with opening words. Both versions finish at 20:11. |
| 938 | Was *Trusting God in difficult times* a separate talk? Preview the transitions at 0:56 and 6:03. Allow a separate talk, part of another activity, a different activity or uncertainty. |
| 1092 | Ask nothing about the reading. Both shorter references (Hosea 11:12–14) cannot exist and every version shares the reading's times, so step 4 resolves it to Hosea 11:12–12:14. The sermon question remains: does it end at 30:41.9 or 34:16.8? |
| 967 | Which planned talk was this, and where did it finish? Name the plan entries, then preview the disputed ending. Verify that choosing an ending cannot silently change the plan link. |

### Implementation and verification

Share deterministic comparison and preview selection between `EnsembleReviewExport` and the admin page. Start with the export’s difference and boundary handling. Replace the broad range and cue selection in `ShowChurchService` and use the resulting question, previews and choices in `EnsembleAnswerWording` and `ensemble-review.blade.php`. No new AI call is needed.

Map choices to existing answer actions and exact alternatives. Only combine choices when their saved effects agree. Preserve original evidence, stale-answer checks, uncovered speech safeguards, manual corrections, re-extraction holds and separate publication approval. Keep plan matching changes in the separate investigation below.

Write regression fixtures from the examples above. Verify preview bounds, cue selection, missing media, equivalent labels with different saved effects, answer readback and progress after skipping or deferring. Use Dusk on narrow screens and with keyboard controls to check playback starts and stops at the intended points, replay works and leaving a question pauses audio. Run the project quality gates before sign-off.

## Walkthrough before sign-off

Give someone who attended the service the page without instructions. Within ten seconds, can they say what needs checking and why? Can they find the relevant audio, decide what will happen if they approve, and tell when they are finished? Repeat with a service with several questions, a missing recording and a service where all checks are complete. Try leaving the first question open while resolving the second. Check the result on a phone and with the keyboard alone.

For the redesigned questions, check whether the volunteer can explain each choice before pressing it. Record listening time, manual seeking and how often they need the full correction form. Compare with the current page on the same examples and check that the saved answers reflect what the volunteer intended.

## Simulated volunteer pass — 17 December 2026

This was not the walkthrough above. Subagents played the volunteer on the review inbox at `/admin/services`. They decided what they would answer, answered nothing and changed nothing. The aim was to find what stops a volunteer finishing and what a machine could settle.

**Method and limits.**
- Pages were rendered server-side at 16:42 with `Livewire::test(...)->html()`, because the browser could not reach the local host.
- The inbox showed 178 items in 129 service groups.
- Coverage:
  - All 50 held-run segment items were reviewed.
  - The rest was sampled: 10 of 50 service flags (every fifth), 19 of 49 section decisions (stratified so every reason appears), and the list page with all 3 emails and 7 of 26 evidence proposals.
- Counts from a sample are indicative only.
- Three commits landed after the renders, so some findings may already be fixed:
  - 4f9c37dec sends held runs without a segment to choose to their service page.
  - dc2935d78 names uncommon speakers by voice.
  - 4f55a1172 asks each structure doubt its own question.
- By the reviewer's database check, 6 of the 19 sampled sections (1255, 1375, 3281, 190536, 467316, 467524) no longer need review.
- Items marked **verified** were confirmed in the code. The rest are the reviewers' readings.

Evidence is in `storage/scratch/volunteer-review-20261217/`:
- `findings-segments.md`
- `findings-sample-flags.md`
- `findings-sample-sections.md`
- `findings-sample-list-proposals.md`
- `render.php`, which re-renders the pages.

Recheck each item against the current page before building.

### What stops a volunteer finishing

**V1. Stale proposals look live and make Save fail (verified).**
- *Cause:* `ShowChurchService::evidenceProposals()` loads Pending and Stale proposals, and `reviewChecks()` opens with "Which changes belong in the plan?" whenever either exists.
- *What the volunteer sees:* stale cards keep the "Include in this review" toggle and the decision select, marked only by a grey "Stale" pill. `ReviewChurchServiceEvidence` (lines 88–104) accepts only Pending, so a ticked stale card fails with "One or more selected proposals are no longer available. Reload the page before reviewing." Reloading changes nothing.
- *Scale:* 66 of 76 sampled cards were stale. Across the 10 flagged services: 120 stale and 3 pending. In 7 of the 10 flagged services, and both email services (791, 1010), check 1 had nothing live.
- **Built 17 December (A1).** The service page loads only Pending proposals, as the inbox and counts already did. The status pill went with them. Locally, 431 services lose a check 1 that held nothing but stale cards. The 5,301 stale rows stay in the database.

**V2. A safeguard is presented as a question.**
- All 76 sampled cards show "These versions disagree. Which one is right?" with "Unnormalized legacy items — … projecting would delete items no source can account for". A volunteer cannot answer it.
- 1121 reports summary and chapter-marker disagreement where both look identical.

**V3. The evidence table gives nothing to judge by.**
- All 1,285 sampled rows say "No recorded match explanation — check this assertion yourself."
- "Observed Only / Planned Only / Planned And Observed" is jargon.
- Livestream sources show as a raw `uuid|v1`.
- The same comparison repeats 9–15 times per page. 791's title picker offers "Psalm 145:1-7" twelve times and lists case-only variants.

**V4. The speaker question offers no candidates and no "nobody" answer.**
- It is a free-text box over an invisible datalist (`partials/section-review-panel.blade.php`, about lines 95–112).
- No render showed a "Possible speaker", and there is no button to accept a suggestion.
- A partner video (4776, 4611) or promo (128071) has no correct answer. The hint to leave it blank "if this was not a talk" does not fit a video.
- 128071 suggested Mark Drury at a voice score of 0.24.
- 461252 ("Big David") has three David candidates the page never shows.
- **Built 17 December (candidates).** The question offers as buttons the speakers the service's text named and any voice at the 0.80 naming bar. Weaker voice-only scores are never offered. A written name with no record is stated ("The service names “Owen”…"). A button fills the answer, and saving is still the reviewer's step. The hint no longer says to leave the box blank, which the save refused. Locally, 9 of the 46 talks waiting for a speaker carry candidates.
- **Decided and built 17 December (A5): name the organisation.** A published talk must carry a preacher (`sermons.preacher` is NOT NULL), so a partner video or promo is answered with the organisation: the partner typed in, or the church in one click (`podcast.owner.name`). Publishing creates a speaker record for the organisation the first time it is used. Making the column nullable was considered and declined: it would touch every public page and feed that shows a speaker.

**V5. A content hold never says what the problem was.**
- The page asks "Has the problem found in this song been fixed?" under a strip reading only "Manual review" (1460: two songs joined). `content_holds[].reason` and the recheck result are not shown.
- 1462 is still asked although its hold has `cleared_at`.
- 790 asks about "the problem found in this song" without naming it.
- **Built 17 December.** Under the question, the page lists each live hold: the date it was found, its reason (six coded September reasons are given in words) and the latest automatic re-check's conclusion. Cleared and released holds are left out. All 48 held sections locally have a live hold. 1462 has two live of three, so it is rightly still asked.

**V6. Emails can only be cleared destructively.**
- All three have been pending since 28 July.
- 791 has both orders imported but offers only Re-parse and Reject ("This cannot be undone").
- 799 is `should_import:false` yet offers "Edit & approve", with validator jargon such as "Source line 13 is assigned more than once".
- 1010 offers only "Edit this order".
- Archive copies of the same emails exist (641, 645, 646).

**V7. Some checks can't be answered, or offer the wrong answers.**
- 995 says the evidence "has changed or is unavailable, so this can't be answered" and shows no buttons.
- 1016 checks 6–8 offer only "Save…" with no confirming answer.
- 991 and 1016 song pickers omit the plan's OpenLP title. 1016 offers three spellings of one carol. 991's only way out is "None of these is right".
- `FLAG_ENSEMBLE_DISAGREES` maps to a start question, but 2897's doubt is the end: the benediction sits inside the song clip.

**V8. Questions repeat or survive their answer.**
- 5 of 10 flagged services ask about the same item twice (991, 995, 717, 790, 1016).
- An interrupted talk pair (1960, 1962) asks the same fact on both halves.
- 735 re-asks a question answered and applied on 9 October.
- 1010's checks remain after its `needs_review` flag cleared.

**V9. The held-run segment page is a dead end.**
- All 50 pages say "The source video is no longer available" (the `livestream/temp` working copies were cleaned up; the masters are on the external drives) and show no buttons. Every run already has a quarantined sermon cut.
- Holds: 31 composition, 16 ensemble, 3 content.
- 9 composition runs have nothing left to answer (950, 1072, 1118, 1124, 1128, 1208, 1268, 1335, 18425).
- `ResumeAnsweredEnsembleReview` refuses any run with cut media (verified), so answers on the service page cannot release the 16 ensemble runs. Only `sermons:re-extract --apply-answers` can.
- The three content-hold pages tell the volunteer to run a shell command.
- The 50-item cap hid run 1143, five sermon-length speech blocks with no cut and the only one needing the ear.
- 4f9c37dec may have dealt with the routing. Release is still open.

**Lesser problems.**
- **Counts:** the header reads "Needs attention 910" against "Showing the newest 178 of 910". `AdminAttentionCounts::total` sums unlike units. `SOURCE_CAP` (50) silently truncates 3 of 4 sources.
- **Ordering and labels:** newest first, with no type filter, effort hint or starting point. "1 service needs checking" is the commonest summary, and every group's button reads "Review service".
- **Page length:** median about 85 KB of text, largest 565 KB, all checks on one page.
- **Entry points:** the Evidence queue, check 1 and the held-runs link each count review work separately.
- **Wording:**
  - Generic "Is this part of the service correct?" questions in 972, 798 and 617.
  - Clip-check jargon ("share 2 word pairs", "the classifier heard no music there").
  - "Daniel Chapter 4 .pptx" appears as a plan item.
  - 973's OpenLP card shows "SummaryNo source claim".
  - "2 more questions about this after this one" doesn't say what they are.
  - The audio-dropout question gives no position.
- **Possible render artefact:** the text `= until) { $event.target.pause() }` came from `output-edges.blade.php` line 83 in 108 of 129 renders. It may be the text renderer; check in a browser.

### What a machine could settle

The reviewers judged roughly 15 of the 19 sampled sections settleable from evidence the system already holds. The listening needed was short: a few seconds of boundary in about 4 of 10 flagged services, and two dropouts. Genuinely human: surnames (798 "Owen", 2166 "Stephen"), which David (461252), and run 1143.

Ranked by expected reach:

| # | Rule | Settles in the sample | Risk |
|---|---|---|---|
| A1 | Show only Pending proposals; collapse Stale as history | 87% of cards; check 1 on 7 of 10 flagged services | Very low; stale rows stay in the database |
| A2 | Auto-accept OpenLP song rows that resolve to a catalogue song by hymn number or normalised title; link title variants the same way before asking | 798, 993, 1012, 617, 540, 991, 1016 | OpenLP also holds slides and readings, so songs only; carols with alternate titles |
| A3 | Drop checks that cannot be answered, already have an applied answer, or whose hold has `cleared_at` | 995, 735, 1462, 1010 | Low |
| A4 | Ask once per item and once per interrupted pair | 5 of 10 flagged services; 1960/1962 | Low |
| A5 | No-speaker default for partner and church updates and videos with no written name and no voice match | 4776, 4611, 128071 | A real presenter goes unnamed |
| A6 | Speaker from the introduction or summary when it uniquely matches a known speaker; never suggest one below the voice floor | 799, 1010 | A name mentioned for someone else |
| A7 | A fragment under about 35 s that introduces an unrecorded item is not a talk | 3752, 3281 | Measure the threshold on the corpus first |
| A8 | Clear inversion and low-confidence flags on church or partner updates when the classifier is at least 0.95 and the voice is named | 798, 467524, 1255, 335949 | Low |
| A9 | Shared plan item: an adjacent update and video with the same title stem is a yes | 190536 | Low |
| A10 | Auto-settle a proposal that is a no-op after case and whitespace normalisation | 1121 | Low |
| A11 | Settle emails whose orders are all imported or have an archive twin; treat `should_import:false` as evidence only | 791, 799 | Email is the completeness source; never drop items only it names |
| A12 | Default a recording that stops early to "plan correct" for items after its end | 973 | A real omission looks like truncation |
| A13 | Held runs: sweep `ResumeAnsweredSermonComposition::recheck` over composition holds with nothing left to answer, after re-attaching masters; give "already cut, source gone" runs a default rather than a question | 9 + up to 41 runs | Re-cut needs the master from the external drives; the ensemble route is an operator decision |
| A14 | Don't gate a song on "short_partial, uncorroborated" when plan, OpenLP and transcript agree | 1016 | A real clipped song |
| A15 | Auto-confirm "Does the plan reflect what happened?" when every section matches and nothing was edited | All 10 flagged services carry it | A matching but wrong order |

Before the next pass, re-run the inventory and the voice auto-accept over the whole queue, because the renders predate three commits. Then re-sample rather than reviewing every item.

### Safety check of A2–A15 — 17 December 2026, late

The rules above are the reviewers' proposals. They were checked against the code, local data and the decisions register. **Do not build any of them as worded.** The verdicts below say what survives.

**Common hazard.** The two confirm actions a rule would reuse record a person's review.
- Accepting a proposal (`ReviewChurchServiceEvidence`) writes a Manual source revision. That puts the result at the top of the identity lattice (manual > OpenLP > email > livestream), sets `source = manual` and sets `reviewed_canonical_revision`. From then on, `standingReasons()` stages every later machine revision for review (`reviewed_service`).
- "The plan is correct" (`MarkServiceReviewed`) stores a user id and drops `canonical_conflict`.
- An automatic answer sent through either action would falsify who decided. It would also freeze machine guesses against later correction and add future questions.
- Class decisions already have a safe route: `ChurchServiceProposalRuleService`. The operator authors one accept or reject over an enumerated set of proposals, with a rationale, and each service is settled through the same review action. Use it for A2, A10 and A11.

**A2: unsafe as worded.** Locally, 25 proposals are pending, 24 from OpenLP. In 8 services the legacy-items guard still stands, and the projection is much shorter than the service:

| Service | Items now | Items projected | Items the guard can't explain |
|---|---|---|---|
| 798 | 9 | 4 | 8 emailed: welcome, prayers, 1 Timothy 1:1-11, 2 hymns |
| 973 | 12 | 5 | 10 hand-entered |
| 972 | 19 | 17 | 11 hand-entered |
| 799 | 15 | 14 | 13 emailed |

Accepting the proposal's items would delete those rows, and hand entries are never machine-explained. Title resolution is also not portable: production has 497 `legacy-song-N` rows that local lacks.

**What survives from A2.** In 12 services (415, 476, 489, 540, 549, 627, 993, 994, 996, 999, 1012, 1128), `standingReasons()` now returns nothing. The `unnormalized_legacy_items` reason on their cards is stale, and a fresh machine revision would apply directly. Re-evaluating pending proposals against current staging reasons is the safe A2. That is a write through the normal machine path, so it is an operator decision and needs a test first.

**A3: only with binding.**
- Hiding a check because it "cannot be answered" (995) treats missing evidence as a pass (G7/Q15). Fix the cause or route it to the operator.
- "Already answered" must bind the stored answer to the flag it settles and to the section's current type and window, because re-detection reuses section ids. Saved answers are not version-checked.
- 735 is not a repeat of the same question. Section 1288 now carries `structure_low_confidence`, and the 9 October answers set its title and end.
- 1462 was not cleared (V5).

**A4: low risk.** It is presentation only, provided one answer is written to both sections.
- Re-rendered with current code, 717's repeat is gone: 2 checks instead of 5 (4f55a1172 and A1).
- 623 still asks "Is this a separate talk…?" on both 1960 and 1962.
- Their confirmed types differ (1960 partner update, automatic at 0.99; 1962 church update, by the operator). That does not settle the question, because if the halves are one talk, one of the labels is wrong. Ask once.

**A5: the answer is decided, automation is not.** Under V4, a partner video or promo is now answered by naming the organisation. An automatic default stays unbuilt. "No written name and no voice match" is an absence of evidence, and church updates are given by members whose voices may not be enrolled.

**A6: suggestions, not answers.** 1cb4c5145 already offers text-named speakers as buttons. The service summary is model-written, so a name in it is not independent evidence.

**A7: decided by the operator 17 December, not built: a talk under a minute is not a talk ("rules have exceptions").** My E28 objection was a stretch, because E28 governs cut edges, not what counts as a talk. The line already exists: `ServiceStructureValidator` sets `structure_talk_fragment` on every talk under 60 s and asks "Is this the whole item?".
- **Scope (operator's choice):** answer only "What kind of talk was this?", automatically, as "not a talk" (withheld). Keep asking "Is this the whole item?". That question is the only thing that catches 4539 (38 s), the end of family talk 4536 split off by the Mary's song reading. The fragment flag cannot single it out, because 7 of the 9 short sections carry it.
- **Exceptions:**
  - Never override an operator answer: 690, *The Siwela children*, 39 s, a partner update.
  - Run after T12, so 3751, *Heidelberg Q99*, 45 s, stays a family talk while its proposal holds.
- **Reach locally:** 9 short talks. It would settle the talk-type question on 3281, 3752, 3960, 4409 and 4539. 4319 and 1077 were already withheld (T11). 3960, *Food hub presentation*, 52 s, was proposed as a partner update at 0.92.
- **Built 17 December as register T15** (`TalkTypeAutomaticConfirmation::RULE_SHORT_TALK`, sharing `ServiceStructureValidator::TALK_FRAGMENT_SECONDS`). **Applied locally on 17 December** through `service:propose-talk-types --section … --apply`.
  - 3281, 3752, 3960 and 4409 are withheld under T15. 3281 and 4539 had changed input, so they were re-proposed with a model call first.
  - 4539's new proposal was a children's talk at 0.96, so T12 confirmed it ahead of T15, as designed.
  - The apply exposed an older bug. When a talk's speaker was named, automatically or by hand, `TalkSpeakerService` reset `needs_manual_review` from content holds alone. That dropped 4539's "Is this the whole item?" question. It is fixed: naming now keeps any flag the review policy still asks (test `naming_the_speaker_keeps_a_structure_question`).
  - Locally, 21 talks are out of review while carrying a flag the policy asks about, 4539 among them. **All 21 put back in review on 17 December (operator: "for now")**, setting `needs_manual_review` only. Undo snapshot: `storage/scratch/speaker-naming-review-reopen-20261217/undo-before.json`.

**A8: rejected.** The cross-type inversion flag is already always demoted (`SectionReviewFlagPolicy`). `structure_low_confidence` is a boundary doubt, and a talk-type score and a voice name say nothing about boundaries. 4133 was a false auto-confirm at 0.98.

**A9: no case.** Its only example (190536) was already settled, and title-stem matching is the fuzzy text matching the source model rules out.

**A10: no case.** 1121 is not a no-op. Two active livestream records (runs 3e4af0ce and d5f57aac) carry different summaries and chapter ends (1353.1 against 1353.47 s). This is a choice of which run the service follows, which is the retirement decision.

**A11: unverified.** The archive twins (641, 645, 646) were not checked, and email is the completeness source. Use a decision rule only after an item-by-item comparison.

**A12: reword.** Items after a recording's end are "not observed". That is not "plan confirmed", and it must not reach `MarkServiceReviewed`. The `planned_only` label is already known to mislead (247 items in 53 services; see the matching investigation below).

**A13: split.** An operator-run recheck after the masters are re-attached is fine. A default for "already cut, source gone" may only keep the cut quarantined and off the volunteer list, as 4f9c37dec does. It must never release it.

**A14: rejected.** Plan, OpenLP and transcript agreeing settles which song it is, not whether the recording holds all of it. `short_partial` is a completeness doubt (`SongPublicationReviewPolicy`).

**A15: rejected as worded.** Of 253 flagged services locally, 62 carry recorded item conflicts and 25 `projection_requires_review`. Matching sections do not answer those. The other 165 carry no reason at all. Find out why they are flagged before clearing anything.

## Second simulated volunteer pass (Opus) — 18 December 2026

This repeated the 17 December pass with Opus reviewers on the current code, after V1, V4, V5, T15, the held-run routing and the speaker-naming fix. Nothing was answered or changed.

**Method and limits.**
- Pages were re-rendered on 18 December the same way (`Livewire::test(...)->html()`). Render with `tinker --execute 'require …'`, because `tinker <file>` runs the file and then waits at the prompt.
- The inbox now shows 131 items in 97 groups: 50 service flags, 49 section decisions, 25 proposals, 3 emails, 3 held-run segments and 1 publication approval (178 in 129 on 17 December).
- **Sample:** 40 items.
  - The 24 items from the 17 December sample still in the inbox were carried over.
  - Random items were added to bring each slice back to size: 10 flags, 16 sections, and 14 proposals, emails, held runs and the publication approval.
  - Of the 39 earlier items, 15 had left the inbox: 14 of the 19 sections and flag 1010. All 10 proposals and emails remain.
- The largest service page is now 56 KB of text (565 KB on 17 December), mostly because of V1.
- Items marked **verified** were confirmed in the code or the rendered page by the parent session. The rest are the reviewers' readings.
- 7 of the 16 sampled sections (510, 733, 1255, 1750, 4539, 174802, 190536) are among the 21 talks put back in review late on 17 December. Some of what they ask was caused by that reopen, not by the page.

Evidence is in `storage/scratch/volunteer-review-opus-20261217/`:
- `findings-opus-flags.md`
- `findings-opus-sections.md`
- `findings-opus-list-proposals.md`
- `render-index.php` and `render-services.php`, with the renders and `sample.json`.

### Status of V1–V9

- **V1 fixed.** No stale cards were seen. All 8 proposal cards in the sample are Pending.
- **V2 still present.** Every card still opens with the legacy-items guard posed as "Which one is right?".
  - On 993, 1012 and 540 the guard is also stale: they are among the 12 services named under "What survives from A2".
- **V3 still present, now root-caused (V10).** "Planned Only", raw source uuids and raw JSON remain. The repeated comparisons are gone.
- **V4 partly fixed.**
  - Speaker buttons appear where text or voice names someone.
  - 2166 ("Stephen") still shows no suggestion. The name is in the transcript, not the plan text, and no preacher record matches.
  - 799's "Owen" is offered from the text, but no speaker record exists, so someone still has to give the surname. This corrects the 17 December reading, which counted it as settleable.
  - 790 would offer "Ezekiel", a Bible book (V16).
- **V5 partly fixed.**
  - Hold reasons, dates and re-checks are shown.
  - Some reasons are still jargon: 790's "decode … 09-17 context fix … new_wrong or both_wrong", and "graded short_partial" on 1016 and 2172.
  - 2897's re-check reads as good news ("no longer holds the content…") when it only means the span moved by 20 s. `ContentHoldRechecker` checks lyrics and cannot see a benediction.
- **V6 still present, and wider (V15).**
- **V7 still present** on 995, 991 and 1016. New dead ends are listed under V12.
- **V8 partly fixed.**
  - 717's repeat is gone.
  - 991, 995, 790 and 1016 still ask about the same moment twice (V11).
  - 174802 asks its interrupted-group question three times.
- **V9 moved.** Held runs now open the service page, but check 1 there is disabled because the source recording is gone (`segment-confirmation.blade.php:84`). That applies to all three sampled runs (1092, 1143, 1155).
  - In 1143 the flagged "Possible sermon" block is #5, but the detected sermon (section 2157, 2203–3419 s) lies in block #9. Two 0-second speech rows still offer "This is the sermon".

### New problems

**V10. Every proposal row says "No recorded match explanation" (verified).**
- The card looks up `field_decisions[revision_hash:assertion_key]` (`partials/evidence-review.blade.php:105`).
- `ChurchServiceProjector::fieldDecisionKey()` writes `source:source_key:revision_hash:assertion_key`, so the lookup never matches.
- This affects all 25 pending proposals. The explanations exist. Most read "Only Openlp asserted this item".
- The fix is display-only, with no risk.

**V11. A dispute that touches a section's edge is not matched to it (verified).**
- `SectionReviewQuestions.php:121-123` tests overlap with strict `<` and `>`.
- 995's dispute ends at 253.246 s, exactly where the sermon starts. 991's dispute starts 0.13 s after *Love Divine* ends.
- The section then gets its generic start or end question as well as the dispute's, so the volunteer is asked about the same moment twice.
- Check whether the dispute actually asks about that edge before hiding a question (A17).

**V12. Questions with no usable answer.**
- **Whole-song question with no buttons.**
  - 1016 asks "Is the whole song in the clip?" three times, with no Yes or No.
  - The question opens from any publication-review reason, but its buttons render only while the section awaits approval (`section-review-panel.blade.php:21-29, 280`).
  - 461695 has the same problem: its cut is blocked by `edge_word_timings_missing`, so it never awaits approval and no button shows.
- **Passage question with nothing to answer with.** 1015's "Which passage was preached?" shows no passage and offers only "Yes, the passage is right". The form has no passage field.
- **Yes-only buttons.**
  - Six sampled sections offer only Yes: 1255, 190536, 3752, 2897, 3045 and 4539.
  - On 2897 the honest answer is No: the benediction starts at 1:16:50 and the clip runs to 1:17:02.
  - On 3045 the order shown is livestream-sourced, so "came out of the printed order" cannot be judged.
  - 1016's "Does the music added … belong?" also offers only Yes. "No" means editing the end time by hand.
- **Questions only a machine can answer.**
  - On 3040 and 3045, `sermon_text_predates_evidence` asks whether the transcript matches, but only re-slicing clears it (`FlagSermonTextPredatesEvidence`). The page shows no saved text to compare.
- **Withholding not mentioned.**
  - 3752 is withheld under T15, but the page doesn't say so.
  - Its remaining button reads "Yes, it's a whole talk".
- **Pause banner that leads nowhere.**
  - 3640's header says processing is paused until the sermon is checked.
  - The page asks no sermon question, and the held-sermons link is hidden whenever other checks exist (`show-church-service.blade.php:45-48`).

**V13. A talk can be published before the question about its missing ending (verified).**
- On 1110, check 2 offers "Publish this clip" for 4536 (*God raises up the weak*).
- Check 3 asks "Was this a talk?" of 4539, and only after that comes "Is this a whole talk?". That is the question that catches 4539 as 4536's ending, split off by Mary's song.
- A volunteer working in order can publish 4536 without its last 38 s.
- Asking 4539's type first also invites a wrong Yes.

**V14. Reopening talks brought back questions already settled.**
- "Was this a talk?" is asked of talks whose type is already confirmed: 510, 733, 1255 and 4539 in the sample, and 25 of the 29 open low-confidence talks locally.
- `structure_low_confidence` maps to the type question (`SectionReviewQuestion.php:95`), but A8's verdict calls it a boundary doubt. The question asks neither boundary.
- 733's type was answered by the operator on 11 November.
- 190536's shared-item flag is stale: it now links item 33856 and 980 links item 4600. The page does not name the other part, and the question gates publication.

**V15. Emails are hard to find and easy to lose.**
- The group summary has no email part (`ListChurchServices.php:190-197`). None of the service pages for 791, 799 or 1010 mentions its email. A two-order email files under Morning only.
- All three emails are `invalid_extraction`, so "Retain as evidence" is hidden. The only ways out are Re-parse and Reject.
- 791's email shows "imported" for both orders, but the service holds no email items and `plan_outcomes` says `held_for_review`. That email is the only evidence of 791's Family Talk (probably section 460375, typed Other).
- 799 offers "Edit & approve" for an order already imported, because the single-order branch ignores `resolved` (`inbound-email-attention-row.blade.php:31-35`).
- No email source records exist locally (5,443 livestream and 614 OpenLP), so the emailed rows are exactly what the legacy-items guard protects.

**V16. Smaller findings.**
- **Speaker names.** 790's stored names are `["Ezekiel","Janet"]`, so the page would say "The service names “Ezekiel”…".
- **Answers that contradict the order.**
  - 995 and 717 show answers marked "applied" on 11 October that contradict the current order. 995's answer says the sermon runs from 0:00; the order starts it at 4:13.
  - Check whether re-detection replaced those rulings before relying on stored answers (see A3's binding).
- **Song pickers.** 991's options are invented titles ("Psalm 29 hymn") and omit the one the order shows as "Matches plan". 1016 offers three spellings of *Christians Awake*.
- **Recordings that start or end mid-item without saying so.** 5 of 10 flagged services (995, 973, 735, 727, 1016).
- **Plan junk.**
  - ".pptx", "<copy>" and a WhatsApp jpeg appear as plan items.
  - 973 lists its sermon and reading twice, and "1 Timothy 3:1-17" doesn't exist (the chapter has 16 verses).
- **No section for 1016's prayer.** The prayer at 34:54–37:01 has no section, which is the flag's own cause, so the volunteer can't include it.
- **Short recording graded partial.** 1016's full service is 39.85 min, so it is graded `short_partial` against a 40-minute cut-off (`HistoricVideoCorroborationGrade.php:39`).
- **Mixed times and phantom questions.**
  - 2162 gives its reason in seconds ("224.79s") and its player end in m:ss ("3:44"), and the two disagree.
  - 2162 and 2172 show "1 more question: Should we publish?" even though Yes already publishes.
- **Overlapping clips.** 540's proposed sermon end of 1:05:55 carries the hymn announcement and overlaps the next song's clip by 10 s.
- **1121 may only be bookkeeping.** The other run's processing log (1374) was superseded on 16 October, but its source record still asserts. The card shows one run's summary twice. The operator should confirm.
- **Counts.**
  - The header's "Needs attention 840" sums unlike units, against 131 items shown and a table total of 740.
  - Older services show one item while their pages ask 3–6 questions: 631, 649, 587, 577, 540, 617 and 1121.
  - The 55 held runs appear in neither total, apart from the 3 listed.
  - 727 still shows a shell command in its technical details.

### Automation and review candidates (A16–A27)

The reviewers estimated that existing evidence could settle about half the sampled questions. That estimate includes clearer explanations, duplicate questions and work moved to the operator. Track those improvements separately. Count a decision as saved only after the repair or answer has been applied and verified against the outstanding question. The A2–A15 safety decisions still apply.

| # | Proposed action | Examples or scope | Risk and safeguards |
|---|---|---|---|
| A16 | Fix the field-decision key (V10) | Every proposal row's explanation | None; display only |
| A17 | Suppress only the edge question that an open dispute asks about the same section (V11) | 991, 995 | Proximity alone can hide a neighbour's question or the opposite edge. Keep both questions if the match is uncertain |
| A18 | Ask fragment, type and interruption questions before publication. Block approval and publication while a related fragment or interruption could change the clip | 1110 (4536/4539) | High. A volunteer can skip ahead and a queued job can bypass the page |
| A19 | Where the current talk type is confirmed, ask about the boundaries doubted by `structure_low_confidence` | 510, 733, 1255, 4539. Check all 25 local cases against A3 | A stale answer can hide a real doubt. A type confirmation alone settles neither edge |
| A20 | Withdraw the shared-item flag when the two sections no longer link the same item | 190536/980 | The links may be wrong, but that affects the plan row only. Must not write a Manual revision or mark the service reviewed |
| A21 | Route machine-only flags away from volunteers: `sermon_text_predates_evidence` (5 open) to the operator's re-slice step, `edge_word_timings_missing` to a word-timing re-run, "source gone" held runs to an operator list | 3040, 3045, 461695, 1092, 1143, 1155 | None if the question is hidden, never answered, and cuts stay quarantined. Regeneration stays per run and operator-run |
| A22 | Don't ask the whole-song question until the clip awaits approval | 1016 (×3), 2172 | A clipped song is asked later, at approval |
| A23 | Read-only comparison of OpenLP proposals whose songs already appear in the plan with the same song IDs | 973, 790 | High. Rejecting through `ChurchServiceProposalRuleService` writes a Manual revision and can mark the service reviewed |
| A24 | The safe A2 from the safety check: re-evaluate the 12 pending proposals whose staging reasons are gone | 993, 1012, 540 | Slide and image items ("24May", ".pptx", WhatsApp jpeg) enter the plan. Operator-run, test first |
| A25 | Ingest emails as email source records through `EmailSourceAdapter`, so the guard has evidence and emails can close | 791, 799, 1010, 798 | All three parses are `invalid_extraction` (a validator nit), and 798's is wrong in substance: hymn 568's title went to the sermon. Fix the validator first, then an operator rule |
| A26 | Assess pending approvals with `AutomaticPublicationJudgement` in a read-only report | 1928 among 86 local pending approvals | High. A clean result can include a deliberate deferral. No approval or dispatch in this pass |
| A27 | Drop speaker candidates equal to a Bible book or reading reference in the same service | 790 | Daniel, John and Mark are also people's names; never turn a name into an answer |

### Checks before implementation

- **A17.** Test exact contact (995) and a 0.13 s gap (991). In each case verify which item and edge the dispute covers. `SectionReviewQuestions::askedByEnsembleQuestion()` currently suppresses both edge questions together. Keep the opposite edge and any adjacent item's independent question available.
- **A18.** Test service 1110 through direct approval, automatic publication and a job queued before the doubt arose. Recheck the related sections on the server at approval and again before publication. If 4539 belongs to 4536, keep the old clip blocked until the corrected cut is ready. If the items are separate, allow the usual checks to proceed. An unrelated talk must remain eligible.
- **A19.** Apply A3 to previous answers. Require the same flag, section type and time window. Update both `SectionReviewQuestions::open()` and `ConfirmServiceSection::apply()` so the displayed question and the flag it settles agree. Test that confirming one edge leaves the other open, that both can be settled and that a changed window invalidates the earlier answer. Preserve any separate fragment question.
- **A23.** Song IDs alone cannot establish the order, repetitions or non-song items. Under `ReviewChurchServiceEvidence`, rejecting the last pending proposal with no legacy merge outstanding can complete manual review. Leave proposals pending. Any future rejection based on song matches alone would need a separate path proven to preserve the canonical revision and review state, including on the last proposal.
- **A26.** Record why each section entered pending approval. A save can park a section there (`SaveServiceSection.php:276–291`). Keep deliberate deferrals and unknown histories pending. Before considering any write, require evidence that the section was parked by a save without a deliberate hold, the A18 safeguard, a fresh eligibility check and an explicit operator decision.

**Smaller candidates, not ranked:**
- Ask an interrupted group once and write the answer to every section in it (174802, 2060, 174804). Presentation only. The A4 caveat still applies: different type labels don't prove separate talks.
- Recompute the same-type inversion against OpenLP or email positions only, so a livestream-sourced order can't confirm itself (3045).
- A trailing-speech re-check for kept benedictions that can only confirm a defect, never clear one (2897).
- Check adjacent clips for overlap (540). Risk: the edge that moves may be the wrong one.
- Song identity from transcript lyrics plus the OpenLP song (617). Identity only, never completeness.
- Pre-select the segment holding the detected sermon (1143). This is a suggestion only, and it is moot until the masters are re-attached.
- Limit `uncorroborated_partial_recording` to songs touching the recording's ends (1016 ×4). This needs an operator decision. It differs from rejected A14 because it uses position, not agreement between sources, but mid-recording dropouts are a risk.

**Still unsafe, as already ruled:** auto-accepting proposals or "plan is correct"; A2 as worded (798, 799 and 972 would lose rows); closing an email because it shows "imported"; treating 1121 as a no-op.

**Earlier per-item calls reversed by this pass:**
- Don't dismiss 791's email or reject 799's.
- Don't accept 798's proposed hymns. The hymn was lost by the email parse, and the fix is a plan edit.
- 1121 can't be judged from its card.

### Held recordings on 18 December

The original `services:reconcile-stale-sermon-review` dry run wrongly proposed cancelling eight holds. Six were composition holds (1066, 1128, 1208, 1211, 1335 and 1382) and two failed structure validation (1092 and 1155). All eight had linked sermons. The missing files were staged under `livestream/temp`, which says nothing about the archive originals. The action now considers only segment-selection reasons. The repeat dry run proposed zero cancellations and zero resumptions. All 55 holds remain.

The original dry run saved composition state. All 55 processing logs and sections 1302, 1482, 2157, 2395 and 465820 showed updates during the run (13:02:29–13:04:23 UTC). All five already appeared in the 17 December review inventory. There was no exact before-image to restore. Both the eligibility check and the weekly recheck after an ensemble answer now use the resolver without persisting the proposed cut. Extraction still records its decision.

Run 1145 failed the 20-minute speech threshold. Its existing X3 exclusion already accounts for the missing sermon. On 1244, section 3037 is a 43-second *All Hail The Lamb* clip. Its recorded item relink preserved both endpoints (329.964–373 seconds). The short-song check remains unresolved.

### A23 follow-up on 18 December — ordered songs

Compared the 24 pending local OpenLP proposals with their plans, keeping every `songs` row in position order, including repeats and missing IDs. Checked the trigger assertions separately in source order.

| Proposal compared with current plan | Services |
|---|---|
| All IDs known and identical in order across all three versions | 540, 607, 694, 785, 790, 972, 973, 994, 1012 |
| Same sequence including an unidentified song | 996 |
| Proposal drops a song row | 415, 476, 489, 549, 627 |
| Proposal drops a song and reorders others | 546 |
| Same rows by song ID in a different order | 617 |
| Proposal adds an unidentified song | 1128 |
| At least one proposed ID absent from the plan | 784, 798, 799, 993, 999, 1018 |

Even the nine complete matches all differ in the ordered list of item types and titles. Start manual comparison with 973. Its five proposed rows omit seven current rows, including the sermon and the 1 Timothy reading. On 790 the proposal adds an Ezekiel image and changes Notices from custom to image. On 694 the current sermon title and Luke reference disappear from the proposed titles. Check the underlying evidence before deciding whether to retain those rows. No automatic disposition follows from matching songs. No writes or decisions saved.

### What still needs a person

- **Names and facts:**
  - The surnames for "Stephen" (2166) and "Owen" (799).
  - The organisation or presenter for 790's video.
  - The passage for 1015: the operator preached it.
  - Whether 991's Psalm 16 was read or sung.
  - The 174802 group, asked once.
  - 4539, which is kept deliberately: the answer is No, it is the end of 4536.
- **Listening, usually 10–60 s each:**
  - 2897's end and 1750's dropout at 16:34–17:18.
  - Clip ends on 2162, 2172 and 3640.
  - Song starts on 991, 993, 1016 and 972.
  - 617's *As With Gladness*, 540's song introduction, and 791's possible Family Talk.

### Suggested order

1. A16. Restore the proposal explanations.
2. V13/A18. Enforce the publication block and verify it on 1110 before relying on question order.
3. V12, A17, A19 and A22. Give each outstanding question a usable answer and preserve independent doubts.
4. A21, A20 and V15. Route machine checks to the operator, verify stale links and surface email evidence.
5. Assess A24, A25 and A26 separately. A24 and A25 each need a test, dry run and operator decision before writing. A26 stays read-only. Keep A23 read-only as well.

## Sermon endings over a hymn announcement — automation for a separate change

Seven of the 102 disputes (974, 1020, 1025, 1042, 1104, 1154 and 1197) arise in `SongSpeechEdges::sermonsAskedAboutExposedSpeech()`. When a trim moves a song's start later, a sermon or concluding prayer before it is extended to the new start. Some versions trimmed the song and some did not, so the sermon end differs.

The local transcripts were read on 15 December 2026. In all seven, the extended stretch is the hymn announcement, sometimes with quoted lyrics, or silence. None contains sermon content. The preacher's Amen sits before the stretch in 1025, 1042 and 1154. It opens the stretch only in 974. In 1197 the stretch opens with the congregation's answering "Amen. Amen.", and in 1154 a later "Amen" follows the announcement. 1104's prayer ends without an Amen. In 1020 the stretch is silence after an announcement both versions already include.

The extension predates the 28 October ruling that a sermon ends on the preacher's Amen and that song introductions are excluded. Extend only through a preacher's Amen that opens the stretch, using `SermonSongIntroductionCheck`'s rule that an answering Amen does not count. Otherwise keep the existing end. Six disputes should then agree. In 974 the versions should then differ only by the 1.9-second Amen. Check whether K16 restores the Amen at extraction before deciding whether 974 still needs asking.

Write failing fixtures from these seven first. Recompose the saved bundles with `structure:ensemble-replay` and confirm which disputes close, without provider calls. Check whether the change needs an evidence version, and whether a version change would mark saved answers stale.

**Built 16 December.** The section now takes the stretch only through the cue that opens it, when that cue ends on an Amen that is not the congregation answering. Otherwise it keeps its end, and nothing is asked. Canary 11 still holds on current transcripts: in 949, 1028 and 1304 the Amen opens or straddles the stretch. Fixtures from 1025, 1028, 1154 and 1197 cover it. The rule reads the transcript, so the change alters `SoundStage`'s evidence version. Only a four-draw run in flight would notice, and none was running. Saved answers are not version-checked.

Measured by replaying all 457 banked runs with the new code and with HEAD's (`storage/scratch/sermon-hymn-announcement-20261215/`):
- The sermon end no longer disputes in 974, 1025, 1104, 1154 or 1197. 1042 and 1315 keep only their existing question about where the sermon starts. In 1020, three draws now end on the preacher's Amen. The fourth draw's own output runs through the announcement, so the dispute stays, now 3 to 1 for the Amen.
- 18 runs opened a dispute over a short announcement or prayer stretch that some draws mark and others leave empty. HEAD's extension had hidden these. Each waited only on edge words around the new, earlier sermon end: the cut-aware composer asks a filler dispute whenever it cannot plan the cut. Gathering that evidence closed all of them: local Whisper, plus the song-introduction check's OpenAI calls, banked on the runs. Detection gathers it as standard.
- Also closed: 1238's song question. Nothing else changed.

A replay reads only banked evidence. Before trusting a dispute count from one, check for `edge_word_timings_missing`.

**Follow-up the same day: closing-hymn starts.** Run 1025's re-extraction then refused, because applying the structure would delete song 4905's clip. The song's trimmed start (3985.0) falls inside the announcement's last line. Under the old code the extended sermon made that a join, and cue safety (`TranscriptCueBoundaries::finish()`) keeps a join where it is. Left with a gap, the start widened back to the line's start. That moved 31 of the 37 closing hymns stored at such a join, by 1–27 s, each taking a spoken line, and every move would have re-cut a clip.

SongSpeechEdges now marks a song whose start it trimmed after the sermon or closing prayer, and cue safety keeps that start. A first version keyed on "a prayer before" moved 30 songs after opening prayers, which the old code never extended.

Measured against the code before 12-16 across all 143 songs after a sermon or prayer in the affected runs, 6 starts still move: 1216, 1254, 1301, 1307, 18422 and 18427, by 0.14–7.8 s. Each stays inside the announcement, before the singing, because the composed song now comes from a different draw or a whole-second start is restored to the next line. Those songs' clips will be re-cut when their runs are next re-detected. Gathering evidence for 1066 and 18427 again closed two filler disputes that the moved song edges had reopened.

**Recommended 16 December, not yet confirmed: leave the six as they are.** All six are published clips. Both the stored and the new start are announcement speech, so neither is better. Re-detecting a whole run would also bring in every other change since it was last detected (about 20 other songs in these runs already compose differently from what is stored) and could open new questions. If something else re-detects them, the media guard refuses before any clip is replaced. Run 1025 was then re-extracted and completed; sermon 960 ends on the preacher's Amen (backlog, 12-15 evening).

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
