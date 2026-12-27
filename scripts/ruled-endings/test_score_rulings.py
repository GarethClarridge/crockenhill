import unittest

from score_rulings import edge_time, meets, score


def plan(end=10, **fields):
    return {'segments': [{'start_time': 2, 'end_time': end}], **fields}


def run(before, after=None):
    changed = {'section:7': after} if after is not None else []
    return {'run': 42, 'revision': 'one', 'candidates': {}, 'baseline': {'section:7': before},
            'changed_plans': {'shared': changed},
            'comparison': {'shared': {'changes': list(changed), 'outputs': 1}}}


def ruling(**fields):
    return {'id': 'example', 'run': 42, 'output': 'section', 'section_id': 7,
            'edge': 'end', 'expect': 'keep', 'heard': 10, **fields}


class ScoreRulingsTest(unittest.TestCase):
    def test_no_change_and_no_assessment_are_distinct(self):
        result = score([run(plan())], [
            ruling(section_id=None, bound_section_id=7), ruling(id='unbound', section_id=None),
            ruling(id='old', superseded=True), ruling(id='other', run=99), ruling(id='absent', section_id=8),
        ])
        self.assertEqual({'pass': 1, 'gap': 3}, result['outcomes'])
        self.assertEqual({'missing_run': 1, 'unbound_section': 1, 'absent_output': 1}, result['gaps'])
        self.assertEqual('operator', result['details'][0]['answer_source'])

    def test_loss_of_coverage_or_an_approval_is_named_individually(self):
        for after, status in [(plan(9), 'new_failure'), ({'refused': 'private'}, 'lost_coverage'),
                              ({'segments': []}, 'lost_coverage')]:
            result = score([run(plan(), after)], [ruling()])
            self.assertEqual([ruling()['id']], result['regressions'])
            self.assertEqual({status: 1}, result['outcomes'])
        self.assertEqual({'fixed': 1}, score([run(plan(9), plan())], [ruling()])['outcomes'])
        self.assertEqual({'baseline_failure': 1}, score([run(plan(9))], [ruling()])['outcomes'])

    def test_timing_tolerances_and_direction_follow_the_edge(self):
        self.assertTrue(meets(ruling(), 10.31, []))
        self.assertFalse(meets(ruling(expect='inward'), 9.95, []))
        self.assertTrue(meets(ruling(expect='outward'), 10.051, []))
        self.assertTrue(meets(ruling(expect='inward', edge='start'), 10.051, []))
        self.assertFalse(meets(ruling(expect='at', ruled_time=10), 8.99, []))

    def test_points_are_discrete_and_an_e40_preference_is_not_a_rejection(self):
        item = ruling(expect='either', points=[8, 10], preferred_time=8)
        report = score([run(plan(8), plan(10))], [item])
        self.assertEqual({'pass': 1}, report['outcomes'])
        self.assertEqual({'missed': 1}, report['preferences'])
        self.assertFalse(meets(item, 9, []))
        self.assertEqual({'pass': 2}, score([run(plan(8))], [ruling(), ruling(id='tie', heard=8)])['outcomes'])

    def test_mix_and_review_do_not_pass_on_timing_alone(self):
        item = ruling(required_mix={'audio_fade_out': 1, 'voice_removal_from': 9})
        before = plan(audio_fade_out=1, audio_voice_removal={'from': 9, 'instruments': {'path': 'private'}})
        report = score([run(before, plan())], [item])
        self.assertEqual(['example'], report['regressions'])
        self.assertNotIn('private', str(report))
        report = score([run(plan(8))], [ruling(expect='inward', requires_review=True)])
        self.assertEqual({'review': 1}, report['outcomes'])
        self.assertFalse(report['details'][0]['candidate']['passes'])

    def test_inner_part_follows_its_section_after_a_split_and_cannot_bind_an_outer_edge(self):
        parts = {'segments': [{'start_time': a, 'end_time': b} for a, b in [(0, 3), (5, 6), (7, 8), (9, 11)]]}
        bounds = {'123': {'start_time': 5, 'end_time': 8}}
        item = ruling(output='sermon', part={'section_id': 123})
        self.assertEqual((8, None), edge_time(parts, bounds, item))
        self.assertEqual((5, None), edge_time(parts, bounds, dict(item, edge='start')))
        self.assertEqual((None, 'missing_part_bounds'), edge_time(parts, {}, item))
        self.assertEqual((None, 'part_is_outer_edge'), edge_time(plan(), bounds, item))

    def test_inconsistent_evidence_is_rejected(self):
        missing = run(plan(), plan(12))
        missing['changed_plans']['shared'] = []
        for rows in [[missing], [run(plan()), run(plan())],
                     [run(plan()), dict(run(plan()), run=43, revision='two')]]:
            with self.assertRaises(ValueError):
                score(rows, [ruling()])


if __name__ == '__main__':
    unittest.main()
