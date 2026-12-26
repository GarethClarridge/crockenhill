"""Compare two fresh EDGE_REPLAY_RUN directories against the same ruling snapshots.

Run the RuledEndingsShard tests once per revision with a distinct EDGE_REPLAY_RUN.
Supply the resulting storage/scratch/edge-replays directories as baseline and candidate.
Always check PHPUnit's exit status separately for ruling failures.
"""

import argparse
import hashlib
import json
from collections import Counter
from pathlib import Path


ACTIONS = {"voice": {"speech", "new_suppression", "seating_direction"}, "search": {"agreed_return"},
           "music": {"applied", "applied_end"}, "speech": {"aligned_opening"}, "ending": {"aligned_ending"}}


def load(directory):
    rows = {}
    for path in sorted(directory.glob("*.json")):
        row = json.loads(path.read_text())
        if row["capture"] != path.stem:
            raise ValueError(f"Capture mismatch in {path}")
        rows[path.stem] = row
    if len({(row["revision"], row.get("variant"), row.get("candidate_sha256")) for row in rows.values()}) != 1:
        raise ValueError(f"Expected one code revision in {directory}")
    return rows


def fingerprint(path):
    return hashlib.sha256(path.read_bytes()).hexdigest() if path.is_file() else None


def compare(baseline, candidate, fixtures):
    expected = {p.name.removesuffix(".json.gz") for p in (fixtures / "RuledEndings").glob("*.json.gz")}
    if not expected:
        raise ValueError("No ruling captures found")
    gaps, changed, listen, missing = {}, {}, [], {}
    outputs = 0
    assessments = Counter()
    candidate_info = next(iter(candidate.values()))
    if any(row.get("variant") for row in baseline.values()):
        raise ValueError("Baseline must use the original planner")
    for name in sorted(expected | baseline.keys() | candidate.keys()):
        a, b = baseline.get(name), candidate.get(name)
        if not a or not b or name not in expected:
            gaps[name] = "unmatched capture"
            continue
        if a["run_id"] != b["run_id"]:
            gaps[name] = "run identity mismatch"
            continue
        if a["changes"]:
            gaps[name] = "baseline does not reproduce snapshot"
            continue
        if any(a[key] != b[key] or a[key] != fingerprint(fixtures / folder / f"{name}.json.gz")
               for key, folder in (("evidence_sha256", "RuledEndings"), ("snapshot_sha256", "RuledEndingPlans"))):
            gaps[name] = "changed or missing inputs"
            continue
        outputs += b["outputs"]
        observations = b.get("assessments", [])
        for observation in observations.values() if isinstance(observations, dict) else observations:
            assessments[observation.get("reason") or observation.get("decision") or observation["status"]] += 1
        if b["missing"]:
            missing[name] = b["missing"]
        if b["changes"]:
            changed[name] = b["changes"]
        listen.extend({"capture": name, "run": b["run_id"], "output": key} for key in b["listen"])
    variant = candidate_info.get("variant")
    acted = sum(assessments[name] for name in ACTIONS.get(variant, ()))
    return {
        "acted": acted, "abstained": sum(assessments.values()) - acted,
        "exercised": not variant or (acted > 0 and bool(listen)),
        "baseline_revision": next(iter(baseline.values()))["revision"],
        "candidate_revision": candidate_info["revision"],
        "variant": candidate_info.get("variant"),
        "candidate_sha256": candidate_info.get("candidate_sha256"),
        "assessment_counts_including_repeats": assessments,
        "baseline_worker_seconds": sum(row.get("seconds", 0) for row in baseline.values()),
        "candidate_worker_seconds": sum(row.get("seconds", 0) for row in candidate.values()),
        "missing_output_count": sum(map(len, missing.values())),
        "captures_expected": len(expected), "outputs_including_repeated_captures": outputs,
        "excluded": gaps, "missing_by_capture": missing, "changes": changed,
        "development_listening_queue": listen,
    }


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("baseline", type=Path)
    parser.add_argument("candidate", type=Path)
    args = parser.parse_args()
    result = compare(load(args.baseline), load(args.candidate), Path(__file__).resolve().parents[2] / "tests/Fixtures")
    print(json.dumps(result, indent=2))
    raise SystemExit(int(bool(result["excluded"]) or not result["exercised"]))
