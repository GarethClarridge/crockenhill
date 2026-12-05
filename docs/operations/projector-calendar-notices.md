# Projector-only calendar notices

To advertise a confirmed church meeting on the projector but not on the website calendar, use one of these prefixes in the event title in Google Calendar:

- `[projector:members-meeting] Church members’ meeting`
- `[projector:trustees-meeting] Trustees’ meeting`

Use a timed event and leave visibility at the calendar default. The next calendar sync keeps these events out of the website calendar and sends only the category and start/end times to the projector feed. The feed is publicly readable, so do not use this option for confidential timings. Event titles, venues, notes and guests do not pass through the projector feed.

Events marked **Private**, and Busy placeholders with no public event details, are excluded from both outputs. Removing a projector tag turns the event back into an ordinary website calendar entry at the next sync. A deleted or newly private projector event disappears after the next successful sync and the feed cache refreshes.
