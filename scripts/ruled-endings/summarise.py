"""Summarise private JSONL from replay.php. Supply the expected run IDs, one per line.

The named issue cohorts identify earlier evidence gaps, not current diagnoses.
Assessment counts include repeated calls. The listening list records changes, not approvals.
"""

import argparse
import csv
import sys
import json
from collections import Counter, defaultdict
from datetime import date
from pathlib import Path


def prior_reviews(records):
    """Index by run and output only. These are leads for review, never automatic approvals."""
    index = defaultdict(list)
    for item in records:
        if item.get("superseded"):
            continue
        if item["output"] == "sermon":
            output = "sermon"
        elif item.get("section_id") is not None:
            output = f"section:{item['section_id']}"
        else:
            continue
        index[int(item["run"]), output].append({
            **{key: item.get(key) for key in ("id", "expect", "edge", "heard", "part")},
            "answer_source": item.get("answer_source", "operator"),
        })
    return index


def musical_risks(row):
    """Compare a fully attributed observation to the existing edit, without proposing a new mix."""
    for key, trace in row.get("attributed", {}).items():
        if trace["status"] != "observed":
            continue
        plan = row["baseline"][key]
        spans = plan.get("segments", [])
        if len(spans) != 1 or plan.get("audio_segments") or plan.get("audio_voice_removal"):
            yield key, {"review": "missing, split or remixed output"}
            continue
        start, end = spans[0]["start_time"], spans[0]["end_time"]
        attack, decay = trace["attack"], trace["decay"]
        if not trace["safe_from"] <= attack < decay <= trace["safe_until"]:
            raise ValueError(f"Invalid music trace for {row['run']}/{key}")
        if start >= decay or end <= attack:
            yield key, {"review": "disjoint observation"}
            continue
        fade = plan.get("audio_fade_out") or 0
        margins = {"start_after_attack": start - attack, "end_before_decay": decay - end,
                   "lead_beyond_observed_gap": trace["safe_from"] - start,
                   "tail_beyond_observed_gap": end - trace["safe_until"]}
        if fade:
            margins["fade_before_decay"] = decay - (end - fade)
        yield key, {name: round(delta, 3) for name, delta in margins.items() if round(delta, 3) > 0}


def verified_rows(rows, reference):
    """Allow experimental code to change, but require identical inputs and baseline plans."""
    fields = ("revision", "source_sha256", "service", "supplementary_track_sha256",
              "rows_sha256", "types", "overrides", "reads", "baseline")
    frozen = {}
    for row in reference:
        run = int(row["run"])
        if run in frozen or "missing" in row:
            raise ValueError(f"Duplicate or missing reference run {run}")
        frozen[run] = {key: row[key] for key in fields if key in row}
    for row in rows:
        run = int(row["run"])
        if run not in frozen:
            raise ValueError(f"No unique reference for run {run}")
        prior = frozen.pop(run)
        changed = [key for key in fields if (key in prior) != (key in row) or prior.get(key) != row.get(key)]
        if changed:
            raise ValueError(f"Run {run} differs from reference in {', '.join(changed)}")
        yield row
    if frozen:
        raise ValueError(f"Unmatched reference runs {sorted(frozen)}")


def read_reports(paths):
    for path in paths:
        with path.open() as stream:
            for line in stream:
                yield json.loads(line)


def match_controls(queue, pool, excluded):
    """Development only. Prefer the same service slot, closest date and similar duration."""
    used = set(excluded)
    controls = []
    for item in sorted(queue, key=lambda entry: (entry["run"], entry["output"], entry["variant"])):
        day, slot = item["service"]
        spans = item["before"]["segments"]
        duration = sum(part["end_time"] - part["start_time"] for part in spans)

        def rank(control):
            stamp, service = control["service"]
            days = abs((date.fromisoformat(stamp[:10]) - date.fromisoformat(day[:10])).days)
            return service != slot, days, abs(control["duration"] - duration), control["run"], control["output"]

        eligible = (c for c in pool if c["kind"] == item["kind"] and c["service"] not in used)
        control = min(eligible, key=rank, default=None)
        if control is None:
            raise ValueError(f"No distinct development control for {item['run']}/{item['output']}")
        used.add(control["service"])
        controls.append((item, control))
    return controls


def summarise(rows, expected, records=(), *, controls=False):
    pool, excluded = [], set()
    seen, gaps, queue, changes = set(), {}, [], {}
    index = prior_reviews(records)
    music_checks = {}
    identity = None
    counts, times, missing, music = Counter(), Counter(), Counter(), Counter()
    assessments, coverage, gaps_by_output = {}, Counter(), {}
    ownership, attributed, music_holds = Counter(), Counter(), Counter()
    cohorts = {"1523": {}, "1524": {}}
    for row in rows:
        run = int(row["run"])
        if run in seen or run not in expected:
            raise ValueError(f"Unexpected or duplicate run {run}")
        seen.add(run)
        if "missing" in row:
            gaps[run] = row["missing"]
            continue
        current = (row["revision"], row["candidates"])
        if identity is not None and current != identity:
            raise ValueError("Mixed revisions")
        identity = current
        if not row["rows_sha256"] or not row["reads"] or "repeat" not in row["seconds"]:
            raise ValueError(f"Incomplete evidence for {run}")
        times.update(row["seconds"])
        counts["services_replayed"] += 1
        counts["runs_without_source_hash"] += int(not row.get("source_sha256"))
        counts["sections_with_overrides"] += len(row.get("overrides", {}))
        for key, plan in row["baseline"].items():
            kind = row["types"][key]
            counts[kind] += 1
            refused = "refused" in plan or plan.get("reason") == "edge_word_timings_missing"
            if refused:
                missing[kind] += 1
            state = "refused" if refused else "planned" if plan.get("segments") else "empty"
            if key in {f"section:{i}" for i in (2064, 1383, 1348, 986, 1463, 959, 500327, 4438, 4601)}:
                cohorts["1523"][f"{run}/{key}"] = state
            if run in (1215, 18429) and kind == "song":
                cohorts["1524"][f"{run}/{key}"] = state
        for trace in row.get("music", {}).values():
            for field in ("status", "start_status", "end_status"):
                music[f"{field}/{trace[field]}"] += 1
        for window in row.get("ownership", {}).values():
            ownership[window["status"]] += 1
        for trace in row.get("attributed", {}).values():
            for field in ("status", "start_status", "end_status"):
                attributed[f"{field}/{trace[field]}"] += 1
        for key, risks in musical_risks(row):
            music_checks[f"{run}/{key}"] = {"flags": risks, "prior_reviews": index[run, key],
                                          "override": row.get("overrides", {}).get(key.split(":")[-1])}
        for key, probes in row.get("coverage", {}).items():
            for probe in probes:
                issue = probe["issue"]
                if issue == 1523 and row["types"][key] not in ("short_talk", "bible_reading"):
                    continue
                if issue == 1524 and row["types"][key] != "song":
                    continue
                coverage[f"{issue}/probes"] += 1
                if probe["missing"]:
                    coverage[f"{issue}/missing_words"] += 1
                if not probe["windows"]:
                    coverage[f"{issue}/no_window"] += 1
                if probe.get("stems_available") is False:
                    coverage[f"{issue}/missing_stems"] += 1
                if not probe["windows"] or probe["missing"] or probe.get("stems_available") is False:
                    coverage[f"{issue}/incomplete"] += 1
                    gaps_by_output.setdefault(f"{run}/{key}", []).append({
                        **probe, "missing": [{field: window[field] for field in ("start", "end", "window_rule", "word_timing")
                                              if field in window} for window in probe["missing"]]
                    })
        required = {"voice", "speech"}
        if any(name.endswith("SpokenEndCandidate") for name in row["candidates"]):
            required.update(("ending", "search"))
        if any(name.endswith("MusicalEditReplay") for name in row["candidates"]):
            required.add("music")
            if row["music_holds"]:
                music_holds.update(row["music_holds"].values())
        if any(name.endswith("SongMusicEdit") for name in row["candidates"]):
            required = {"shared"}
        if required != set(row["comparison"]):
            raise ValueError(f"Missing candidate comparisons for {run}")
        if controls:
            stamp, slot = row["service"]
            service = (stamp[:10], slot)
            if any(c["changes"] or c["listen"] for c in row["comparison"].values()):
                excluded.add(service)
            else:
                for key, plan in row["baseline"].items():
                    parts = plan.get("segments", [])
                    if (len(parts) != 1 or "refused" in plan or plan.get("reason") == "edge_word_timings_missing"
                            or key.split(":")[-1] in row.get("overrides", {}) or f"{run}/{key}" in gaps_by_output):
                        continue
                    start, end = parts[0]["start_time"], parts[0]["end_time"]
                    if end > start:
                        pool.append(dict(run=run, service=service, output=key, kind=row["types"][key],
                                         start=start, end=end, duration=end - start))
        for variant in row["comparison"]:
            assessments.setdefault(variant, Counter())
            comparison = row["comparison"][variant]
            if comparison["outputs"] != len(row["baseline"]):
                raise ValueError(f"Missing {variant} outputs for {run}")
            for observations in row.get("assessments", {}).get(variant, {}).values():
                for observation in observations:
                    assessments[variant][observation.get("reason") or observation.get("decision") or observation["status"]] += 1
            if comparison["changes"]:
                changes[f"{run}/{variant}"] = comparison["changes"]
            for key in comparison["listen"]:
                before = row["baseline"][key].get("segments", [])
                after = row["changed_plans"][variant][key].get("segments", [])
                queue.append({"kind": row["types"][key], "removed": source_difference(before, after), "added": source_difference(after, before),
                              "run": run, "output": key, "variant": variant, "prior_reviews": index[run, key],
                              "service": row.get("service"), "source_sha256": row.get("source_sha256"),
                              "issues": sorted({p["issue"] for p in gaps_by_output.get(f"{run}/{key}", [])}),
                              "before": row["baseline"][key], "after": row["changed_plans"][variant][key]})
    for run in expected - seen:
        gaps[run] = "no result"
    if controls:
        if gaps:
            raise ValueError("Incomplete manifest for control selection")
        return match_controls(queue, pool, excluded)
    return {"music_edit_holds": music_holds, "music_checks": music_checks, "identity": identity, "counts": counts, "baseline_missing": missing, "missing_runs": gaps,
            "worker_seconds": times, "music_coverage": music, "assessments": assessments,
            "ownership": ownership, "attributed_music": attributed, "evidence_probes": coverage,
            "incomplete_evidence": gaps_by_output, "prior_gap_cohorts": cohorts, "changes": changes, "development_listening_queue": queue}


def source_difference(source, retained):
    """Return source intervals absent from the other edit, ignoring order and repeated playback."""
    events = defaultdict(lambda: [0, 0])
    for side, parts in enumerate((source, retained)):
        for part in parts:
            start, end = part["start_time"], part["end_time"]
            if not 0 <= start < end < float("inf"):
                raise ValueError("Invalid source interval")
            events[start][side] += 1
            events[end][side] -= 1
    active = covered = 0
    intervals = []
    for time, (change, overlap) in sorted(events.items()):
        was_unique = active > 0 and covered == 0
        active += change
        covered += overlap
        unique = active > 0 and covered == 0
        if unique and not was_unique:
            opening = time
        elif was_unique and not unique:
            intervals.append([opening, time])
    return intervals


def write_queue(result, stream):
    """Private review index only. The JSON retains full joins, mix paths and reasons."""
    writer = csv.writer(stream)
    writer.writerow(["Run", "Date", "Service", "Output", "Experiment", "Existing start (s)", "Proposed start (s)",
                     "Existing end (s)", "Proposed end (s)", "Existing fade (s)", "Proposed fade (s)",
                     "Existing voice removal (s)", "Proposed voice removal (s)", "Existing spans", "Proposed spans",
                     "Operator records", "Model records", "Other or unknown records", "Evidence issues",
                     "Source hash recorded", "Removed source intervals (s)", "Added source intervals (s)"])
    for item in sorted(result["development_listening_queue"], key=lambda entry: (entry["run"], entry["output"], entry["variant"])):
        date, service = item["service"] or (None, None)
        before, after = item["before"], item["after"]
        spans = [plan.get("segments", []) for plan in (before, after)]
        counts = Counter(record.get("answer_source") for record in item["prior_reviews"])
        operator = counts["operator"] + counts["operator-rule"]
        model = counts["claude-review"]
        writer.writerow([item["run"], (date or "")[:10], service, item["output"], item["variant"],
                         *(parts[0]["start_time"] if parts else None for parts in spans),
                         *(parts[-1]["end_time"] if parts else None for parts in spans),
                         *(plan.get("audio_fade_out") for plan in (before, after)),
                         *((plan.get("audio_voice_removal") or {}).get("from") for plan in (before, after)),
                         *map(len, spans), operator, model, sum(counts.values()) - operator - model,
                         " ".join(f"#{issue}" for issue in item["issues"]), "yes" if item["source_sha256"] else "no",
                         *(" | ".join(f"{start}–{end}" for start, end in item[field]) for field in ("removed", "added"))])


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument("--controls-csv", action="store_true", help="Match unchanged development services for listening")
    mode.add_argument("--queue-csv", action="store_true", help="Print only the development review index")
    parser.add_argument("--reference", action="append", type=Path, help="Require an identical earlier baseline (repeat per file)")
    parser.add_argument("manifest", type=Path)
    parser.add_argument("reports", nargs="+", type=Path)
    args = parser.parse_args()
    expected = {int(line) for line in args.manifest.read_text().splitlines()}
    if not expected:
        parser.error("No expected runs")
    rulings = Path(__file__).resolve().parents[2] / "tests/Fixtures/Rulings/edge-rulings.json"
    rows = read_reports(args.reports)
    if args.reference:
        rows = verified_rows(rows, read_reports(args.reference))
    result = summarise(rows, expected, json.loads(rulings.read_text())["rulings"], controls=args.controls_csv)
    if args.controls_csv:
        writer = csv.writer(sys.stdout)
        writer.writerow(["Changed run", "Changed output", "Experiment", "Control run", "Date", "Service",
                         "Control output", "Start (s)", "End (s)"])
        for item, control in result:
            writer.writerow([item["run"], item["output"], item["variant"], control["run"], *control["service"],
                             control["output"], control["start"], control["end"]])
        raise SystemExit(0)
    if args.queue_csv:
        if result["missing_runs"]:
            parser.error("Incomplete run manifest. Inspect the JSON report first.")
        write_queue(result, sys.stdout)
    else:
        print(json.dumps(result, indent=2))
    raise SystemExit(int(bool(result["missing_runs"])))
