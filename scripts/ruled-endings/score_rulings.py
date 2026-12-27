"""Score current listening decisions against replay.php JSONL, without opening any media.

Example: python3 scripts/ruled-endings/score_rulings.py --variant shared runs-*.jsonl
Use --variant baseline for an inventory of the reference alone. Status 1 means a new
failure or lost coverage. A clean comparison can still contain prior failures, missing
evidence, operator review and preferences. The scores measure cuts, not audible quality.
"""

import argparse
import json
from collections import Counter, defaultdict
from pathlib import Path

from summarise import read_reports


def output_key(item):
    if item['output'] == 'sermon':
        return 'sermon'
    section = item.get('section_id') or item.get('bound_section_id')
    return f'section:{section}' if section else None


def edge_time(plan, section_bounds, item):
    """Match SermonVideoPart::segmentIndex. Never infer a missing part from cut proximity."""
    if not plan:
        return None, 'absent_output'
    if 'refused' in plan or plan.get('reason') == 'edge_word_timings_missing':
        return None, 'missing_evidence'
    segments = plan.get('segments')
    if not segments:
        return None, 'empty_plan'
    start = item['edge'] == 'start'
    index = 0 if start else len(segments) - 1
    if item.get('part'):
        section = section_bounds.get(str(item['part']['section_id']))
        if not section:
            return None, 'missing_part_bounds'
        overlaps = [i for i, span in enumerate(segments)
                    if span['start_time'] < section['end_time'] and span['end_time'] > section['start_time']]
        if not overlaps:
            return None, 'absent_part'
        part = overlaps[0 if start else -1]
        if part == index:
            return None, 'part_is_outer_edge'
        index = part
    return segments[index][item['edge'] + '_time'], None


def meets(item, cut, alternatives):
    """RuledEndingsTestCase::cutMeetsRuling tolerances, without the RMS silence exception."""
    expect = item['expect']
    delta = round(cut - item['heard'], 6)
    outward = delta if item['edge'] == 'end' else -delta
    if expect == 'outward':
        return outward > 0.05
    if expect == 'inward':
        return outward < -0.05
    if expect == 'at':
        return abs(round(cut - item['ruled_time'], 6)) <= 1
    if expect not in ('keep', 'either', 'between'):
        raise ValueError(f'Unknown ruling expectation {expect}')
    points = alternatives or (item['points'] if expect != 'keep' else [item['heard']])
    return any(abs(round(cut - point, 6)) <= 0.31 for point in points)


def evaluate(item, plan, bounds, alternatives, missing):
    if missing:
        return {'gap': missing}
    cut, gap = edge_time(plan, bounds, item)
    if gap:
        return {'gap': gap, 'reason': (plan or {}).get('reason')}
    result = {'cut': cut, 'timing': meets(item, cut, alternatives)}
    if plan.get('reason'):
        result['reason'] = plan['reason']
    if 'required_mix' in item:
        mix = {'audio_fade_out': plan.get('audio_fade_out'),
               'voice_removal_from': (plan.get('audio_voice_removal') or {}).get('from')}
        result.update(mix=mix, mix_matches=mix == item['required_mix'])
    if 'preferred_time' in item:
        result['preferred'] = abs(round(cut - item['preferred_time'], 6)) <= 0.31
    result['passes'] = result['timing'] and result.get('mix_matches', True) and not item.get('requires_review')
    return result


def compare(before, after, item):
    if 'gap' in after:
        return 'gap' if 'gap' in before else 'lost_coverage'
    if item.get('requires_review'):
        return 'review'
    if 'gap' in before:
        return 'new_coverage_pass' if after['passes'] else 'new_coverage_failure'
    if before['passes'] and not after['passes']:
        return 'new_failure'
    if not before['passes']:
        return 'fixed' if after['passes'] else 'baseline_failure'
    return 'pass'


def index_runs(rows, variant):
    runs = {}
    identity = None
    for row in rows:
        run = int(row['run'])
        if run in runs:
            raise ValueError(f'Duplicate run {run}')
        runs[run] = row
        if 'missing' in row:
            continue
        current = (row['revision'], row['candidates'])
        if identity is not None and identity != current:
            raise ValueError('Mixed replay revisions')
        identity = current
        if variant == 'baseline':
            continue
        comparison = row.get('comparison', {}).get(variant)
        plans = row.get('changed_plans', {}).get(variant)
        if comparison is None or plans is None or comparison['outputs'] != len(row['baseline']):
            raise ValueError(f'Incomplete {variant} comparison for run {run}')
        if set(comparison['changes']) != set(plans) or not set(plans).issubset(row['baseline']):
            raise ValueError(f'Mismatched {variant} plans for run {run}')
    if identity is None:
        raise ValueError('No completed replay runs')
    return runs, identity


def score(rows, records, variant='shared'):
    runs, identity = index_runs(rows, variant)
    groups = defaultdict(list)
    for item in records:
        if not item.get('superseded'):
            groups[item['run'], output_key(item), item['edge'], (item.get('part') or {}).get('section_id')].append(item)

    outcomes, gaps, preferences = Counter(), Counter(), Counter()
    failures, details = [], []
    for (run, key, edge, part), group in groups.items():
        row = runs.get(run, {})
        missing = 'missing_run' if not row or 'missing' in row else 'unbound_section' if not key else None
        base = row.get('baseline', {}).get(key)
        changes = row['changed_plans'][variant] if not missing and variant != 'baseline' else {}
        candidate = changes[key] if key in changes else base
        bounds = row.get('section_bounds') or {}
        # Concurrent approvals of the same edge allow either cut, as in assertRuledEdge.
        alternatives = [r['heard'] for r in group] if len(group) > 1 and all(r['expect'] == 'keep' for r in group) else []
        for item in group:
            before = evaluate(item, base, bounds, alternatives, missing)
            after = evaluate(item, candidate, bounds, alternatives, missing)
            outcome = compare(before, after, item)
            outcomes[outcome] += 1
            if 'gap' in after:
                gaps[after['gap']] += 1
            if 'preferred_time' in item:
                preferences['missing' if 'gap' in after else 'met' if after['preferred'] else 'missed'] += 1
            if outcome in ('new_failure', 'lost_coverage'):
                failures.append(item['id'])
            details.append({
                'id': item['id'], 'answer_source': item.get('answer_source', 'operator'),
                'run': run, 'output': key, 'part': part, 'edge': edge, 'outcome': outcome,
                'changed_output': key in changes, 'baseline': before, 'candidate': after,
                **{field: item[field] for field in ('expect', 'heard', 'points', 'ruled_time', 'preferred_time',
                                                    'required_mix', 'requires_review', 'rejected_points') if field in item},
            })
    return {'variant': variant, 'revision': identity[0], 'candidates': identity[1], 'runs': len(runs),
            'current_rulings': len(details), 'outcomes': outcomes, 'gaps': gaps, 'preferences': preferences,
            'regressions': failures, 'details': details}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('reports', nargs='+', type=Path)
    parser.add_argument('--variant', default='shared')
    args = parser.parse_args()
    fixture = Path(__file__).resolve().parents[2] / 'tests/Fixtures/Rulings/edge-rulings.json'
    report = score(read_reports(args.reports), json.loads(fixture.read_text())['rulings'], args.variant)
    print(json.dumps(report, indent=2, allow_nan=False))
    raise SystemExit(int(bool(report['regressions'])))
