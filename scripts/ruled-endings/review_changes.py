"""List changed song edges, matching exact mixes to the private blind key and levels to frozen reads.

Run against the JSONL from replay.php --shared. A low peak is a review aid, never an approval.
"""
import argparse
import csv
import hashlib
import json
import math
import re
import sys
from pathlib import Path

from score_rulings import index_runs
from summarise import read_reports


def levels(row, root):
    """Only open RMS logs identified by the run's read manifest."""
    day, service = row["service"]
    if not day or not re.fullmatch(r"\d{4}-\d{2}-\d{2}", day[:10]) or service not in ("morning", "evening", "other"):
        return []
    for path in (root / "service-transcripts" / day[:10]).glob(f"{service}-*.rms.json"):
        key = hashlib.sha256(("service_artifacts\0" + path.relative_to(root).as_posix()).encode()).hexdigest()
        digest = row["reads"].get(key)
        if not digest or path.is_symlink():
            continue
        raw = path.read_bytes()
        if hashlib.sha256(raw).hexdigest() != digest:
            raise ValueError(f"RMS log changed for {row['run']}")
        return [(float(t), float(v)) for t, v in re.findall(
            rb"pts_time:([\d.]+)\s+lavfi.astats.Overall.RMS_level=(\S+)", raw)]
    return []


def signature(plan, edge):
    if edge == "start":
        return (plan["segments"][0]["start_time"],)
    return (plan["segments"][-1]["end_time"], plan.get("audio_fade_out"), plan.get("audio_voice_removal"))


def verdict(pair, answer, plan, edge):
    if not pair:
        return "unheard"
    for version in ("before", "after"):
        if signature(pair[version], edge) != signature(plan, edge):
            continue
        if answer["choice"] == "neither":
            return "rejected"
        if answer["choice"] != "both":
            return "accepted" if pair[answer["choice"]] == version else "rejected"
        if answer.get("preferred", answer.get("right")) == "both":
            return "accepted"
        preferred = "before" if answer["preferred"].startswith("today") else "after"
        return "preferred" if version == preferred else "acceptable alternative"
    return "new edit"


def peak(samples, start, end):
    selected = [(t, db) for t, db in samples if start <= t < end]
    if not selected or selected[0][0] - start > 0.1 or end - selected[-1][0] > 0.1:
        return None
    if any(right[0] - left[0] > 0.1 for left, right in zip(selected, selected[1:])):
        return None
    maximum = max(db for _, db in selected)
    return round(maximum, 2) if math.isfinite(maximum) else None


def changes(row, pairs, answers, root):
    samples = None
    for key, plan in (row["changed_plans"]["shared"] or {}).items():
        old = row["baseline"][key]
        if row["types"][key] != "song" or any(len(p.get("segments", [])) != 1 or p.get("audio_segments") for p in (old, plan)):
            raise ValueError(f"Inspect complex change {row['run']} {key} in full plans")
        if samples is None:
            samples = levels(row, root)
        for edge in ("start", "end"):
            before, after = signature(old, edge), signature(plan, edge)
            if before == after:
                continue
            x, y = before[0], after[0]
            section = key.split(":")[1]
            question = f"pair-{section}-{edge}"
            pair = pairs.get(question)
            if pair and (pair["run"] != row["run"] or signature(pair["before"], edge) != before):
                raise ValueError(f"Listening baseline differs for {question}")
            result = verdict(pair, answers.get(question), plan, edge)
            removed = (y > x) == (edge == "start")
            mix = edge == "end" and before[2] != after[2]
            affected = [x, y]
            if edge == "end":
                for time, fade, removal in (before, after):
                    affected.append(time - (fade or 0))
                    if removal:
                        affected.append(removal["from"])
            low, high = min(affected), max(affected)
            yield [row["run"], section, edge, x, y, "mix only" if x == y else "removed" if removed else "added",
                   peak(samples, min(x, y), max(x, y)), low, high, peak(samples, low, high),
                   *([before[1], after[1], (before[2] or {}).get("from"), (after[2] or {}).get("from")] if edge == "end" else [None]*4),
                   mix, result, section in row.get("overrides", {})]


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("reports", nargs="+", type=Path)
    args = parser.parse_args()
    storage = Path(__file__).resolve().parents[2] / "storage"
    pairs, answers = {}, {}
    for source, prefix, count in [("edge-review-20261226", "pair", 33), ("edge-review-20261226b", "round2", 27),
                                  ("edge-review-20261226c", "round3", 15)]:
        folder = storage / "scratch" / source
        page = {item["id"]: item for item in json.loads((folder / "key.json").read_text())}
        replies = {item["id"]: item for item in json.loads((folder / "answers.json").read_text())["answers"]}
        if len(page) != count or page.keys() != replies.keys():
            parser.error(f"Incomplete listening key for {source}")
        for question, pair in page.items():
            key = "pair-" + question.removeprefix(prefix + "-")
            pairs[key], answers[key] = pair, replies[question]
    rows, _ = index_runs(read_reports(args.reports), "shared")
    writer = csv.writer(sys.stdout)
    writer.writerow(["Run", "Section", "Edge", "Before", "After", "Content", "Moved peak dBFS", "Affected from",
                     "Affected to", "Affected peak dBFS", "Fade before", "Fade after", "Removal before", "Removal after",
                     "Voice mix changed", "Listening", "Has override"])
    for run, row in sorted(rows.items()):
        if "missing" not in row:
            writer.writerows(changes(row, pairs, answers, storage / "app/private/service-artifacts"))
