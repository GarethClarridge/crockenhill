# Can an audio model choose better cuts?

25 December 2026 · [#1550](https://github.com/GarethClarridge/crockenhill/issues/1550) · [Evidence plan](../plans/OUTPUT-EDGE-EVIDENCE-2026-12-25.md) · [Earlier investigation](../plans/OUTPUT-EDGE-INVESTIGATION-2026-12-25.md)

**Keep the shared planner.** On one previously examined service, two alternatives improved
the apparent opening of a children's talk. Both introduced more problems elsewhere.
Reviewing the planner's edits gave no consistent gain. This pilot supports retiring no rules
and leaves the wider comparison open.

## What listeners would hear

The recording lasted 75 minutes 43 seconds. A fresh Gemini 4 Hydrogen request judged each
transition against the source. These are **model judgements**. No human listening results
were collected. The table covers Hydrogen's low reasoning setting, which produced a
complete response for each approach. The join counts once although it has two cuts.

| Listening check | A Planner | B Whole service | C Transitions | D Hybrid | E Review |
|---|---|---|---|---|---|
| Talk opening | Fault | Fault | Pass | Pass | Fault |
| Talk ending | Pass | Pass | Fault | Pass | Pass |
| Song opening | Pass | Pass | Fault | Fault | Pass |
| Song ending | Pass | Pass | Fault | Fault | Pass |
| Sermon opening | Pass | Fault | Fault | Held | Pass |
| Reading to sermon join | Pass | Fault | Fault | Held | Pass |
| Sermon ending | Pass | Pass | Pass | Fault | Pass |
| **Passed / judged** | **6/7** | **4/7** | **2/7** | **2/5** | **6/7** |
| Planner flags cleared / new flags | — | 0 / 2 | 1 / 5 | 1 / 3 | 0 / 0 |

- **Talk.** The judge heard a missing first word in A. C and D kept more of the link
  between the hymn and the service theme. B began about 13 seconds later at the explicit
  introduction to the family talk. The source supports both possible editorial starting
  points. Deciding whether to keep the link is separate from preserving its first word.
- **Song.** C let incoming speech intrude on the ending. D placed the ending in speech
  long after the music. E kept all eight planner times but dropped the 0.3-second song
  fade. Both versions passed. This single example cannot establish that the fade is redundant.
- **Sermon.** B and C included earlier remarks before the invitation to read. C also kept
  prayer at the join. D proposed a start outside the assigned transition and requested
  more context for the join. Both checks were held. Its late ending included the next
  song announcement.

A separate blind check of Flash-Lite's first review found a particularly consequential
change. Rounding the reading's end down by 0.94 seconds put the splice inside its last
word. Two saved alignments placed the word's end 0.36 and 0.425 seconds after that cut.
The repeat retained the planner's precise times. The judge also criticised the opening of
a talk excerpt when asked about its ending. We excluded that criticism. These checks show
why a model verdict alone cannot settle a disputed edit.

## How the pilot ran

The planner at `3b331f0db` replayed nine outputs from six known services. All nine agreed
with the saved replay. One talk ended 2.60 seconds earlier than an older historical plan.
The paid comparison used one service containing all three item types and a join. The
other services were preparation cases. None qualifies as an unseen test.

The models received the same editorial brief covering ownership, complete phrases,
instrumental decay, overlap, fades, voice removal, defects and requests for more context.
B–D had item order and approximate locations, with no planner times, rulings or audit
labels. B received the complete recording in one request. C and D received five labelled
source excerpts together. D supplied event boundaries and exclusion limits. A local
search chose the quietest 40 ms within the available gap up to one second from the event,
holding invalid or unresolved edits. Those parameters were exploratory. E received the
source excerpts, current times and rendered edges in a fresh request.

We randomised isolated renders and included a byte-identical copy of A in each group.
The judge agreed on both copies in all seven groups. Hydrogen judged its own model
family's proposals, so this checks consistency only. No listener workload or human
agreement rate can be inferred. The sample did not establish performance on sustained
notes, speech over music, voice removal or irreparable source defects.

## Repeatability, latency and cost

Each model received two identical requests per approach at default reasoning. Request
hashes matched within every pair. Flash-Lite returned timings outside the source or
the supplied transitions, sometimes beyond the end of the service. It also made errors
with one transition per request. All eight default Hydrogen calls hit the 4,096-token
output cap. We recorded them as incomplete. The four low reasoning calls below ran
once each. Their repeatability remains unknown.

| Hydrogen low reasoning | API seconds | Estimated USD |
|---|---:|---:|
| B Whole service | 74.63 | 0.2320 |
| C Transitions | 21.92 | 0.0764 |
| D Event identification | 24.27 | 0.0804 |
| E Review | 12.80 | 0.0798 |

**Estimated total $2.01 against a $5 ceiling.** The total includes 16 default calls,
four low reasoning calls, 18 single-transition diagnostics, 14 blind assessments and
two access probes. It uses returned token counts including reasoning and incomplete
responses at [Google's standard rates](https://aistudio.google.com/docs/pricing).
Input/output dollars per million tokens were $0.30/$2.50 for `gemini-3.5-flash-lite`
and $1.50/$7.50 for `gemini-4-hydrogen`. This is a usage estimate, not an invoice.
The figures exclude local preparation and rendering. Shared requests covered multiple
items, so per-item costs cannot be separated reliably.

The private pilot bundle retains the source and evidence hashes, prompts, model identifiers,
raw responses, request hashes, timings, randomisation keys, renders and checksums. No
recordings or transcripts accompany this report. Only Gemini was authorised for the pilot.
Astra was not tested. No archive, publication or production changes were made.

## Implications for the evidence plan

Keep the [#1546](https://github.com/GarethClarridge/crockenhill/issues/1546) replay and
ruling work as the basis for comparison. Continue distinguishing speech from singing
([#1547](https://github.com/GarethClarridge/crockenhill/issues/1547)), preserving complete
spoken thoughts ([#1548](https://github.com/GarethClarridge/crockenhill/issues/1548))
and following musical events ([#1549](https://github.com/GarethClarridge/crockenhill/issues/1549)).
Keep source bounds, word and join checks, fade and removal controls, and review holds.
If testing model assistance further, ask it to choose between locally identified phrases
or musical events. The pilot gives no basis for accepting its timestamps automatically.

The original decision criterion remains untested. On unseen services, source-confirmed
fixes must exceed new faults, with no newly lost words or lyrics and no increase in
review minutes. The proposed holdout is ten of the next thirty eligible unseen services,
selected by a seeded hash of service date and slot. No holdout was drawn in this pilot.
