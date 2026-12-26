import hashlib
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory

from review_changes import changes, levels, peak, verdict


class ReviewChangesTest(unittest.TestCase):
    def test_a_mix_change_at_the_same_time_requires_the_heard_mix(self):
        old = dict(segments=[dict(start_time=1, end_time=2)])
        new = dict(old, audio_voice_removal={"from": 1.5})
        pair = {"before": old, "after": new, "a": "after"}
        answer = {"choice": "a"}
        self.assertEqual("accepted", verdict(pair, answer, new, "end"))
        self.assertEqual("rejected", verdict(pair, answer, old, "end"))
        self.assertEqual("new edit", verdict(pair, answer, dict(new, audio_fade_out=1), "end"))
        self.assertEqual("unheard", verdict(None, None, new, "end"))
        row = dict(run=5, types={"section:1": "song"}, service=[None, None],
                   baseline={"section:1": old}, changed_plans={"shared": {"section:1": new}})
        change, = changes(row, {}, {}, Path("."))
        self.assertEqual(["mix only", None, 1.5, 2], change[5:9])

    def test_only_frozen_logs_supply_levels_and_gaps_are_not_silence(self):
        with TemporaryDirectory() as folder:
            root = Path(folder)
            path = root / "service-transcripts/2020-01-01/morning-x.rms.json"
            path.parent.mkdir(parents=True)
            raw = b"frame:1 pts_time:3.5\nlavfi.astats.Overall.RMS_level=-34.5\n"
            path.write_bytes(raw)
            row = dict(run=99, service=["2020-01-01", "morning"], reads={})
            self.assertEqual([], levels(row, root))
            key = hashlib.sha256(("service_artifacts\0" + path.relative_to(root).as_posix()).encode()).hexdigest()
            row["reads"][key] = hashlib.sha256(raw).hexdigest()
            self.assertEqual(-34.5, peak(levels(row, root), 3.49, 3.55))
            self.assertIsNone(peak([(3.5, -40), (4, -40)], 3.5, 4.01))
            path.write_bytes(raw + b"changed")
            with self.assertRaises(ValueError):
                levels(row, root)

    def test_e40_keeps_acceptable_and_preferred_endings_distinct(self):
        a = dict(segments=[dict(start_time=1, end_time=4)])
        b = dict(segments=[dict(start_time=1, end_time=6)])
        pair = {"before": a, "after": b}
        for cut in (a, b):
            self.assertEqual("accepted", verdict(pair, {"choice": "both", "right": "both"}, cut, "end"))
        answer = {"choice": "both", "preferred": "today (shorter)"}
        self.assertEqual("preferred", verdict(pair, answer, a, "end"))
        self.assertEqual("acceptable alternative", verdict(pair, answer, b, "end"))
        self.assertEqual("rejected", verdict(pair, {"choice": "neither"}, b, "end"))
