import csv
import io
import unittest

from summarise import source_difference, summarise, verified_rows, write_queue


class SummaryTest(unittest.TestCase):
    def setUp(self):
        same = {"outputs": 1, "changes": [], "listen": []}
        self.row = dict(run=1, revision="a", candidates={"voice": "b"}, rows_sha256="c",
                        reads={"x": "y"}, seconds={"repeat": 1}, types={"section:986": "short_talk"},
                        baseline={"section:986": {"refused": "missing words"}},
                        comparison={"voice": same, "speech": same})

    def test_pre_attribution_answers_count_as_operator_and_superseded_answers_are_excluded(self):
        from summarise import prior_reviews
        record = dict(run=1, output="section", section_id=986)
        answers = prior_reviews([record, dict(record, superseded=True), dict(record, answer_source="other")])
        self.assertEqual(["operator", "other"], [r["answer_source"] for r in answers[1, "section:986"]])

    def test_reference_allows_new_candidates_but_rejects_drift(self):
        updated = dict(self.row, candidates={"voice": "new"})
        self.assertEqual([updated], list(verified_rows([updated], [self.row])))
        for key in ("revision", "baseline", "reads", "overrides", "supplementary_track_sha256"):
            with self.subTest(key=key), self.assertRaisesRegex(ValueError, key):
                list(verified_rows([dict(updated, **{key: None})], [self.row]))

    def test_reference_requires_one_to_one_run_membership(self):
        for old, new in ((1, 0), (0, 1), (2, 1), (1, 2)):
            with self.assertRaises(ValueError):
                list(verified_rows([self.row] * new, [self.row] * old))

    def test_refusals_do_not_become_approvals(self):
        result = summarise([self.row], {1, 2})
        self.assertEqual({2: "no result"}, result["missing_runs"])
        self.assertEqual(1, result["baseline_missing"]["short_talk"])
        self.assertEqual("refused", result["prior_gap_cohorts"]["1523"]["1/section:986"])
        self.assertFalse(result["development_listening_queue"])

    def test_coverage_counts_a_missing_probe_even_when_the_output_was_planned(self):
        row = dict(self.row, baseline={"section:986": {"segments": [{"start_time": 1, "end_time": 9}]}},
                   coverage={"section:986": [{"issue": 1523, "windows": 1, "missing": [{"start": 1}]}]},
                   ownership={"section:12": {"status": "ambiguous"}})
        result = summarise([row], {1})
        self.assertEqual(1, result["evidence_probes"]["1523/incomplete"])
        self.assertEqual("planned", result["prior_gap_cohorts"]["1523"]["1/section:986"])
        self.assertEqual(1, result["ownership"]["ambiguous"])

    def test_music_checks_require_observed_edges_and_distinguish_prior_review_sources(self):
        trace = dict(status="observed", start_status="observed", end_status="observed",
                     attack=1.5, decay=8.9, safe_from=1.0, safe_until=9.2)
        row = dict(self.row, attributed={"section:986": trace},
                   baseline={"section:986": {"segments": [{"start_time": 1.6, "end_time": 9}], "audio_fade_out": 0.5}})
        reviews = [dict(run=1, output="section", section_id=986, answer_source=s) for s in ("operator", "claude-review", None)]
        check = summarise([row], {1}, reviews)["music_checks"]["1/section:986"]
        self.assertEqual({"start_after_attack": 0.1, "fade_before_decay": 0.4}, check["flags"])
        self.assertEqual(["operator", "claude-review", None], [r["answer_source"] for r in check["prior_reviews"]])
        trace["status"] = "dropout"
        self.assertFalse(summarise([row], {1})["music_checks"])

    def test_empty_sermon_with_missing_words_is_an_evidence_gap(self):
        row = dict(self.row, types={"sermon": "sermon"},
                   baseline={"sermon": {"segments": [], "reason": "edge_word_timings_missing"}})
        self.assertEqual(1, summarise([row], {1})["baseline_missing"]["sermon"])

    def test_source_differences_preserve_joins_and_do_not_double_count_overlaps(self):
        def spans(*pairs):
            return [dict(start_time=start, end_time=end) for start, end in pairs]

        before = spans((6, 10), (1, 4), (2, 5))
        after = spans((0, 2), (2, 3), (4, 7))
        self.assertEqual([[3, 4], [7, 10]], source_difference(before, after))
        self.assertEqual([[0, 1], [5, 6]], source_difference(after, before))
        self.assertEqual([[1, 5], [6, 10]], source_difference(before, []))
        with self.assertRaises(ValueError):
            source_difference(spans((2, 1)), [])

    def test_queue_keeps_a_mix_change_at_identical_times_without_exporting_private_paths(self):
        plan = {"segments": [{"start_time": 2, "end_time": 9}], "audio_fade_out": 0.0}
        changed = dict(plan, audio_voice_removal={"from": 8, "instruments": {"path": "private"}})
        row = dict(self.row, baseline={"section:986": plan}, service=["2026-01-02", "morning"],
                   changed_plans={"voice": {"section:986": changed}})
        row["comparison"] = dict(self.row["comparison"], voice=dict(outputs=1, changes={"section:986": ["mix"]},
                                                                    listen=["section:986"]))
        output = io.StringIO()
        write_queue(summarise([row], {1}), output)
        self.assertNotIn("private", output.getvalue())
        record, = csv.DictReader(io.StringIO(output.getvalue()))
        self.assertEqual("", record["Removed source intervals (s)"])
        self.assertEqual("", record["Added source intervals (s)"])
        self.assertEqual("8", record["Proposed voice removal (s)"])
        self.assertEqual("0.0", record["Existing fade (s)"])
        self.assertEqual("no", record["Source hash recorded"])

    def test_controls_exclude_changed_services_even_when_replayed_under_another_id(self):
        key = "section:986"
        plan = {"segments": [{"start_time": 2, "end_time": 9}]}
        stable = dict(self.row, baseline={key: plan}, service=["2025-01-01", "morning"])
        changed = dict(stable, run=2, changed_plans={"voice": {key: dict(plan, audio_fade_out=1)}})
        changed["comparison"] = dict(stable["comparison"], voice=dict(outputs=1, changes={key: ["mix"]}, listen=[key]))
        other = dict(stable, run=3, service=["2025-01-08", "morning"])
        far = dict(stable, run=4, service=["2024-01-01", "morning"])
        for rows in ([far, stable, changed, other], [other, changed, stable, far]):
            pair, = summarise(rows, {1, 2, 3, 4}, controls=True)
            self.assertEqual(3, pair[1]["run"])
        with self.assertRaisesRegex(ValueError, "No distinct"):
            summarise([stable, changed], {1, 2}, controls=True)

    def test_mixed_revisions_and_repeated_inputs_are_rejected(self):
        for other in (self.row, dict(self.row, run=2, revision="z")):
            with self.assertRaises(ValueError):
                summarise([self.row, other], {1, 2})


if __name__ == "__main__":
    unittest.main()
