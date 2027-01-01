# Keep talking out of song endings

28 December 2026 · **Repair built** (`031ef3eb6`). The check failed its limit and is not built · Weekly and historic services alike

**Goal.** No published song ends with someone talking, whatever they say, and no song loses its last
note or word to achieve that. A bad ending is caught before it is published, by a check that does not
depend on the rule that chose it.

**Where it stands.** The repair cleaned 17 of the 41 known faults on 28 December and more on 29 December (step 3). The check on finished
sound failed (step 1), so nothing yet catches the endings the repair misses. The maintainer accepts some error here.

**Issues.** The check is the song-ending part of [#1469](https://github.com/GarethClarridge/crockenhill/issues/1469).
The repair is part of [#1547](https://github.com/GarethClarridge/crockenhill/issues/1547) and replaces the approach
tried for [#1560](https://github.com/GarethClarridge/crockenhill/issues/1560). It follows the
[edge evidence plan](OUTPUT-EDGE-EVIDENCE-2026-12-25.md), section 4.

**Not included.** Re-cutting, publishing, production changes and paid calls. Each needs its own yes.
Sermons, talks and song openings are also outside this plan.

## 1. What is wrong now

Several rules can choose where a song ends. One shared step, `SpokenOutroRemoval`, then runs after them to
take talking out. **When that step is unsure, it leaves the talking in and says nothing.** The song goes on
towards publication as if its ending were clean.

A read-only replay on 28 December recorded why:

| Song | What the shared step did |
|---|---|
| 2751 | Found the talking, then left it in because taking it out would shorten the music |
| 1340, 175130 | Gave up: nobody had asked for the separated voice and music it needs |
| 504837 | Took out only part of the talking, because the first spoken words were counted as singing |
| 3580 (suspected) | Looked only at the moment of the cut, where nobody was speaking |
| 2620, 173997, 174968 (suspected) | Gave up: no separated voice and music |

It lacked the separated sound for 661 of the 1,158 songs that can be planned. Most of those endings are
probably clean, but nothing in the processing can tell which.

The code for #1560 added a list of phrases ("sit down", "let's pray") after the ending had been
chosen. Replayed over 1,320 songs, it moved 26 endings. Judged by transcripts, sound levels and the
existing rulings, it was right on 3 (504837, 2751, 1340) and worse on 22, where it stopped the music
early although the talking had already been removed. The last, 175130, is wrong either way. It also worked around the shared step instead of repairing it.

**How common it might be.** In 119 of 1,309 songs, the last transcript line inside the song is a spoken
direction. Under today's rules:

| Planned ending | Songs |
|---|---:|
| Ends before the line starts | 20 |
| Has talking taken out | 37 |
| Runs past the line's stated start, with nothing taken out | 48 |
| Cannot be planned until its word timings are prepared | 14 |

The 48 are **suspects, not faults**. Transcript lines often start seconds before the words are said.
The first two rows are not proven clean either. The search also used a phrase list, so it misses other
wording. Step 1 replaces these guesses with a count.

## 2. The design

**A check on the finished sound.** After a song is cut, transcribe its ending and compare the words with
the song's lyrics. Talking after the last sung word holds the song for review.

**Repair the shared step.** Three changes, all to the step that already exists:

1. **Ask for what it needs.** When words after the last lyric suggest talking, prepare the separated sound.
2. **Look at everything after the last sung word,** not only at the moment of the cut.
3. **Never give up silently.** Every ending is clean, has its talking taken out, ends before the
   talking, or is held for review.

The check comes first because it protects new services at once and gives the repair an independent
measure. It stays afterwards.

### Rulings both must keep

- **E28:** the last sung word is kept, and no time limit decides how far an ending may move.
- **E29, E30:** talking over an outro is taken out by voice separation, and the music fades naturally.
- **E33:** no spoken words in a published song.
- **E36, E40:** keep the last note however long it is held, but not the room noise after it.
- **E38:** talking is taken out from where it began.
- Endings set by hand stay as they are.

### Rules for the code

- No phrase list, and no list of words to ignore.
- No new time limit that decides whether something is singing or talking.
- No switch between old and new behaviour. The old code goes in the change that replaces it.
- No separate version for historic services.

## 3. Steps

### Step 0. Set #1560's code aside

Remove the uncommitted changes from `SongEndOutro`, `PastTheSongsLastNote` and
`SongEndFadeSpeechTest`. A copy is in `storage/scratch/listen-1560/1560.patch`. Its three correct songs
become test cases in step 3.

### Step 1. Measure the check, changing nothing

1. Make the ending of every song that can be planned, using today's rules: about 1,150 short sound
   files. The finished files on disk will not do, because some were cut under older rules.
2. Transcribe each ending twice, starting at different points, with the local transcriber.
3. Find the last word that belongs to the lyrics. Report later words only if both transcriptions hear
   them **and** the sound there contains a voice. This guards against words the transcriber invents
   over fading music, such as "Thank you".
4. If no lyric is found, look further back. If the lyrics are missing or do not fit, report "cannot tell".
5. Settle the reported songs and a random sample of the others from their sound and transcripts. Put on
   a listening page only those that stay in doubt.

**Test songs.** It must report 2751, 504837 and 1340. It should pass the 22 endings that are already
right. 175130, 2620, 3580, 173997 and 174968 are suspected faults to settle first.

**Result.** Faults found, faults missed in the sample, good songs wrongly reported, "cannot tell" songs,
and time per service.

**Go on only if** it reports every confirmed fault and wrongly reports no more than 1 good song in 50.
That limit is a proposal: about 23 songs across the archive, or one every couple of months of weekly
services. If it fails, record the result on #1469 and stop. The first finished-cut check, on
25 December, looked useful on old cuts and failed on new ones, which is why this one is measured on
today's rules.

#### Result, 28 December: failed

Today's rules made 1,152 of the 1,158 endings. The other six are 17, 19 and 21 (no saved audio), 897 and 1404
(planned end before the start) and 2285 (refused by the cutter). 942 belong to songs that are published or
awaiting approval in the local database.

**Comparing words with the lyrics is not enough.** 594 of the 1,152 endings had unmatched words after the
last lyric, nearly all of them misheard singing. The transcriber also invents sentences over plain music,
such as "I'll see you next time", and its first pass missed the talking in 1340.

**The sound itself is a better signal, but not good enough.** The rule tested uses the project's existing
classifier. It reports a song when speech leads singing by more than 0.4 in total over 5-second and 2.5-second
stretches, and the separated voice is louder than -60 dB in the last 2.5 seconds.

| | Songs | Talking found | Good songs wrongly reported |
|---|---:|---:|---:|
| Archive songs, used to choose the rule | 942 | 31 of 33 | 16 of 909 (1 in 57) |
| Fresh songs, rule fixed beforehand | 179 | all 8 known | 4 of 171 (1 in 43), or 5 with 174859 |

- **It misses confirmed faults.** The operator heard talking in 175597 and 3962, and the rule passed both.
  In 3962 the talking scored only 0.2, among endings that otherwise look clean, so there may be others.
- **It reports too many good songs** on the fresh set. The count includes 2623, where the talking is
  too faint to matter. 174859 could not be told either way.
- **No setting passes.** Cut-offs from 0.3 to 1.0, with the voice measured over the last 2.5 or 5 seconds,
  all miss 3962.
- **What was heard:** the operator judged the 27 doubtful endings. The other faults are judged from transcripts
  and sound levels. 175130 is **not** a fault: no talking is audible.

So step 2 does not go ahead as written. Seven of the eight songs named above stay as faults to fix.
The 41 known faults are a test set for step 3, and the classifier can still help to compare
endings there, though not as the only judge.

### Step 2. Add the check to processing

- Run it in `PrepareSectionPublicationCandidates`, on the finished sound, before the job decides whether
  a song needs approval. Weekly and historic services both use this job.
- Save the words, times and result with the clip's other extraction details, tied to that exact clip.
  A re-cut song is checked again.
- `SongPublicationReviewPolicy` gives the reason, as it already does for loudness: "Someone is
  talking at the end: 'Please sit down'". The song uses the existing review screen.
- If transcription fails, retry. If it still fails, hold the song as "ending not checked". Never treat
  a failure as a pass.
- Decide what "cannot tell" does from its count in step 1. The default is to publish and record it, so
  songs without lyrics do not fill the review list.
- Already published songs are reported, never withdrawn automatically.

**Tests.** Talking held; clean ending passes; invented words over music pass; lyrics missing;
transcription failure; re-cut checked again; published song left alone.

**Cost.** Local checks are free. Production sends sound to OpenAI, probably under a minute per song.
Confirm the price in step 1 and get a yes before this goes live. Use the existing transcription
interface, because [#1472](https://github.com/GarethClarridge/crockenhill/issues/1472) will replace the model behind it.

### Step 3. Repair the shared step and compare it

#### Built on 28 December

A first sizing found that giving the step its separated sound changed only 3 of the 41 faults, and the work was stopped.
That was wrong. Each fault showed only the first safeguard that stopped it; the largest group, 17 songs where nobody is
speaking at the exact cut, is simple to fix once the ones behind it are fixed too.

**What changed:**

- **One place, last.** `VoiceLeftAtEnd::inPlan()` takes out the last talking after every rule that can move the end.
  Taken out sooner, it stopped the song being brought back to its last music, and some songs ran on into more talking.
- **It looks back** from the cut to the last voice, and on past a gap too short to be a pause.
- **It ignores a voice no louder than a breath** (`BREATH_DB`), and needs some speech in the stretch (`NO_SPEECH`).
  Both levels were already in the code.
- **Removed:** the check that the words agree, because words over music are stretched across seconds; the refusal to
  shorten the music; and the list of seating phrases in `SpokenOutroRemoval::overLastNote()`.

**Result,** replayed over all 1,158 songs and compared with the rules on 28 December. The changed endings were made with
the real cutter, then transcribed and scored:

| | Songs |
|---|---:|
| Known faults now clean | 17 of 41 |
| Partly fixed: the last phrase goes, some talking stays (2565, 3153) | 2 |
| Still talking: 19 unchanged; 2620, 174968 and 504837 changed without being fixed | 22 |
| Other songs whose ending moves | 21 |

**Listening.** The operator compared 20 of the other songs blind, on the trial version: all 40 endings were good enough to
publish. The new one was preferred on 4, today's on 1 and neither on 15. The built version moves fewer songs,
and some by a different amount, so those exact endings were checked by transcript only. No sung line is lost in them.

**Limits.** The rule was chosen on these songs, so its success on new services is unproven. Another 149 songs, none of
them known faults, have no separated sound stored, so the replay could not show what happens to them. 13 of the 41 faults had no
separated sound stored; it was made for the trial, and a real pass has to prepare it. The rest of step 4's deletions
have not been tried.

**Known faults** before the repair: 806, 939, 1073, 1134, 1145, 1288, 1310, 1340, 2277,
2447, 2565, 2620, 2751, 2763, 2972, 3009, 3050, 3153, 3251, 3364, 3403, 3483, 3515, 3580, 3632, 3962, 4005, 4616, 4673, 4746,
165498, 166203, 173997, 174968, 175597, 335851, 336041, 465410, 501675, 502084, 504837. These are section numbers, which
change if a service is detected again. 336041 is among the worst, with about seven seconds of talking.

#### Continued on 29 December

The step still gave up on several known faults, for three reasons. Each now has a general rule and a test.

- **Talking straight after the last sung word, with no quiet between.** The voice is split where the talking starts, but
  only where two transcriptions agree on a word there, the classifier hears speech in it, and the voice falls first.
- **A voice after a breath-level gap.** It is followed back to its own start, not treated as part of the singing.
- **A lyric held over a rest.** A line begun just before a flickering voice is still being sung, and is kept.

Replayed over the archive, 82 song endings change from the previous version. No start moves, no song changes between
ready and held, and none loses coverage. The endings below were made with the real cutter, then transcribed and scored.
Nobody has listened to them.

| The 40 known faults outside the paused trial | Sections |
|---|---|
| No talking left in the transcript or the score | 806, 1073, 1134, 1145, 1310\*, 1340, 2447, 2620\*, 2751, 2972\*, 3009, 3050, 3251\*, 3580, 3632, 3962\*, 166203, 173997\*, 174968\*, 335851, 336041\*, 465410, 501675\*, 502084 |
| Doubtful: no spoken words heard, but the score leans to speech | 2277\*, 2763, 3364, 3515, 4616, 4673\* |
| Still talking, or scored as talking | 939, 1288, 2565, 3153\*, 3403\*, 3483, 4005, 4746, 165498, 175597 |

\* Made with separated sound prepared for the trial. It is not stored for these songs, so an archive capture shows them
unrepaired. The planner asks for it, and a real pass has to prepare it before cutting.

939 and 3153 stay because their talking begins in the same five seconds as the last singing, and protecting the singing
comes first. In 3153 "Do please sit down" is kept and only the line after it is taken out.

The original step follows.

Make the three changes on a branch and compare its endings with today's, without changing any processing.
The step takes the proposed ending and decides in this order:

1. **Find the last sung word** from the lyrics, agreed transcriptions and the separated voice.
2. **Find where talking begins** after it. Follow the voice back to its start.
3. **No talking:** keep the proposed ending.
4. **Talking over music:** take the voice out from where it began and end where the music dies away.
5. **Talking that cannot be taken out cleanly, or with no music left:** end before the talking (E33).
   This is 2751's case.
6. **Evidence still missing or in conflict:** hold the song. Do not guess.

Separating the sound is slow, so count how many more songs need it and how long that adds per service.

The hard cases are people talking while others still sing, repeated or improvised lines, wrong or
missing lyrics, and a leader speaking the next song's words.

Start with failing tests for 2751, 504837 and 1340, plus any of the other five that step 1 confirms.
Then replay every song and run the step 2 check on **every** ending that changes.

**Go on only if:**

- every confirmed fault is fixed;
- the 22 good endings do not get worse;
- no approved ending is lost without a reason that has been checked;
- the check reports fewer faults overall and none that are new;
- fewer songs are held, or each extra hold is explained.

Include services not used while building it. Their number and selection are fixed before the comparison.

### Step 4. Merge it and delete what it replaces

One pull request makes the shared step the only place that removes talking. Expected to go:

- the phrase lists: `spokenDirection()`, `hasDirection()` and `beforeFadeSpeech()` in `SongEndOutro`, and
  the seating phrases in `SpokenOutroRemoval::overLastNote()`;
- the older version beneath it, `VoiceLeftAtEnd`, which it falls back to when unsure;
- the hidden swaps in `AppServiceProvider`, where asking for `VoiceLeftAtEnd` or `SongEndOutro` gives you a
  different class. They make the code easy to misread;
- the separate removal decisions in `AgreedSpeech`, `TailSpeech` and `LastNote` that it makes redundant.

Trace every caller before deleting. The song-ending files hold about 4,500 lines, and `SongEndOutro`
alone has about 40 fixed numbers. Report the lines, rules and numbers removed. **If the total does not
fall, this has become another sticking plaster and should not be merged.**

Run the ruled-endings tests, full suite, PHPStan and Pint. Then update #1560, #1547 and #1469 with what
was proved and what is still open.

### Step 5. Afterwards

Songs already cut keep their endings until they are re-cut. That belongs to the re-cut batch
([#1467](https://github.com/GarethClarridge/crockenhill/issues/1467)). Finish step 2 before that batch, so that the check covers it.
Steps 3 and 4 should also come first if song endings are to be re-cut only once.

The 162 songs that cannot be planned yet are not cut at all. Most relevant is
[#1524](https://github.com/GarethClarridge/crockenhill/issues/1524), which prepares the missing words.

## 4. Main risks

| Risk | Answer |
|---|---|
| The transcriber invents words | Two transcriptions and a voice in the sound; measured in step 1 |
| The transcriber misses quiet talking | Check a random sample of endings it passed |
| Improvised singing looks like talking | Test it separately; hold when the evidence disagrees |
| The check and the shared step make the same mistake | The check hears the finished sound, not the planner's evidence. Both use the lyrics, so the listening sample still matters |
| The repair adds rules without removing any | The deletion test in step 4 |

## 5. Decisions needed

1. Set #1560's code aside and start step 1? **Recommended.** It changes no processing and costs nothing.
2. Is 1 good song in 50 an acceptable number to be asked about? **Suggested limit**, to settle before the
   results are seen.

Production cost and re-cutting come back as separate questions once there are numbers.
