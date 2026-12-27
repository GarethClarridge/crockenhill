import json
import unittest
from pathlib import Path
from tempfile import TemporaryDirectory

from compare import compare, fingerprint, load


class ReplayTest(unittest.TestCase):
    def test_only_matched_inputs_with_baseline_parity_enter_review(self):
        with TemporaryDirectory() as directory:
            root = Path(directory)
            for folder in ("RuledEndings", "RuledEndingPlans"):
                (root / folder).mkdir()
                (root / folder / "example.json.gz").write_bytes(b"frozen")
            digest = fingerprint(root / "RuledEndings/example.json.gz")
            row = dict(revision="a", capture="example", run_id=1, outputs=2, changes={},
                       evidence_sha256=digest, snapshot_sha256=digest, missing={"song": "gap"}, listen=[])
            candidate = dict(row, revision="b", variant="voice", assessments=[{"reason": "missing_stems"}], changes={"sermon": ["fade"]}, listen=["sermon"])
            result = compare({"example": row}, {"example": candidate}, root)
            self.assertFalse(result["exercised"])
            for reason, acted in [("quiet_at_removal", False), ("speech", True), ("new_suppression", True)]:
                assessed = dict(candidate, assessments=[{"reason": reason}])
                report = compare({"example": row}, {"example": assessed}, root)
                self.assertEqual(acted, report["exercised"])
            self.assertEqual({"missing_stems": 1}, result["assessment_counts_including_repeats"])
            self.assertEqual(1, len(result["development_listening_queue"]))
            self.assertIn("song", result["missing_by_capture"]["example"])
            for before in (dict(candidate, variant=""), dict(row, evidence_sha256="other"), dict(row, run_id=2)):
                result = compare({"example": before}, {"example": candidate}, root)
                self.assertIn("example", result["excluded"])
                self.assertFalse(result["development_listening_queue"])

    def test_mixed_revisions_are_rejected(self):
        with TemporaryDirectory() as directory:
            root = Path(directory)
            for key in ("a", "b"):
                (root / f"{key}.json").write_text(json.dumps(dict(capture=key, revision=key)))
            with self.assertRaises(ValueError):
                load(root)


if __name__ == "__main__":
    unittest.main()
