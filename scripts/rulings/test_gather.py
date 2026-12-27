"""On the operator's machine, plain gathering must reproduce every banked answer byte for byte."""
import contextlib
import io
import json
import pathlib
import runpy
import unittest
from unittest.mock import patch


ROOT = pathlib.Path(__file__).resolve().parents[2]
FIXTURE = ROOT / 'tests/Fixtures/Rulings/edge-rulings.json'
SOURCE = ROOT / 'storage/scratch/end-listen-20261114/versions.json'


class GatherReproducibilityTest(unittest.TestCase):
    def test_overnight_pairs_accept_both_points_without_a_preference(self):
        bank = json.loads(FIXTURE.read_text())['rulings']
        page = [r for r in bank if r['source'] == 'edge-review-20261227']
        self.assertEqual([
            (949, 460281, 'start', [4619.99, 4622.5]),
            (1091, None, 'start', [15.285, 16.05]),
            (1177, 2359, 'start', [4103.08, 4105.3]),
            (1259, 3241, 'end', [2113.0, 2115.31]),
        ], [(r['run'], r['section_id'], r['edge'], r['points']) for r in page])
        self.assertTrue(all(r['answer_source'] == 'operator' and r['answer'] == 'both' and r['expect'] == 'either'
                            and 'preferred_time' not in r and 'required_mix' not in r for r in page))
        prior = next(r for r in bank if r['id'] == 'moved-edges-listening-20261201:s1091-sermon')
        self.assertEqual(('keep', 16.05), (prior['expect'], prior['heard']))

    def test_unheard_song_pairs_accept_both_points_and_prefer_the_shorter_song(self):
        bank = json.loads(FIXTURE.read_text())['rulings']
        page = [r for r in bank if r['source'] == 'edge-review-20261227b']
        self.assertEqual([
            (968, 950, 'end', [1131.8, 1133.8], 1131.8, 'E40'),
            (1304, 3870, 'start', [142.648, 148.4], 148.4, 'E41'),
            (1306, 3906, 'start', [3154.56, 3164.4], 3164.4, 'E41'),
        ], [(r['run'], r['section_id'], r['edge'], r['points'], r['preferred_time'], r['decision']) for r in page])
        self.assertTrue(all(r['answer_source'] == 'operator' and r['expect'] == 'either' for r in page))

    def test_spoken_pairs_record_only_the_chosen_cut_and_bind_both_reading_outputs(self):
        bank = json.loads(FIXTURE.read_text())['rulings']
        page = [r for r in bank if r['source'] == 'edge-review-20261226d']
        self.assertCountEqual([
            (971, 'section', 499802, 'end', 977.72, [970.23]),
            (1020, 'section', 1342, 'end', 1259.92, [1242.92]),
            (1244, 'section', 3042, 'start', 991.893, [997.096]),
            (1244, 'sermon', None, 'start', 991.893, [997.096]),
        ], [(r['run'], r['output'], r['section_id'], r['edge'], r['heard'], r['rejected_points']) for r in page])
        self.assertTrue(all(r['expect'] == 'keep' and r['answer_source'] == 'operator'
                            and not r['superseded'] for r in page))
        self.assertTrue(next(r for r in bank if r['id'] == 'operator-20261225:1020-s1342-end')['superseded'])

    def test_blind_pairs_keep_acceptable_points_distinct_from_e40_preferences(self):
        bank = json.loads(FIXTURE.read_text())['rulings']
        review = [r for r in bank if r['source'] == 'edge-review-20261226']
        self.assertEqual(33, len(review))
        self.assertEqual(28, len({r['section_id'] for r in review}))
        self.assertTrue(all(r['answer_source'] == 'operator' and r['superseded'] == (r['section_id'] == 3222) for r in review))
        either = [r for r in review if r['expect'] == 'either']
        self.assertEqual(26, len(either))
        self.assertTrue(all(len(set(r['points'])) == 2 and r['answer'] == 'both' for r in either))
        preferred = {r['section_id']: r for r in review if 'preferred_time' in r}
        self.assertEqual(13, len(preferred))
        self.assertEqual(3143.53, preferred[3339]['preferred_time'])
        self.assertTrue(all(r['edge'] == 'end' and r['preferred_time'] == min(r['points']) for r in preferred.values()))
        self.assertEqual({1134, 3032, 4330, 2500, 503429, 3789}, {r['section_id'] for r in review if r['expect'] == 'keep'})
        mix = next(r for r in review if r['section_id'] == 3789)
        self.assertEqual({'audio_fade_out': 1, 'voice_removal_from': 4001.095}, mix['required_mix'])
        rejected = next(r for r in review if r['section_id'] == 3222)
        self.assertEqual([1373.6, 1374.2], rejected['rejected_points'])
        self.assertTrue(rejected['requires_review'])
        self.assertEqual(('inward', 1373.6), (rejected['expect'], rejected['heard']))
        self.assertNotIn('storage/', json.dumps(review))
        self.assertNotIn('https://', json.dumps(review))

    def test_second_listening_supersedes_the_earlier_endings(self):
        bank = json.loads(FIXTURE.read_text())['rulings']
        page = {r['section_id']: r for r in bank if r['source'] == 'edge-review-20261226b'}
        self.assertEqual(27, len(page))
        self.assertEqual(20, sum(r.get('decision') == 'E40' for r in page.values()))
        for section in (3222, 3528, 3659):
            self.assertEqual([page[section]], [r for r in bank if r['section_id'] == section
                                               and r['edge'] == 'end' and not r['superseded']])
        self.assertEqual('keep', page[3222]['expect'])
        self.assertEqual({'audio_fade_out': 1.6, 'voice_removal_from': 1372}, page[3222]['required_mix'])
        self.assertTrue(page[2261]['requires_review'])
        self.assertEqual([1317.3, 1320.17], page[2261]['rejected_points'])
        for item in page.values():
            if item['answer'] == 'both':
                self.assertEqual('either', item['expect'])
                self.assertEqual(2, len(item['points']))

    def test_third_listening_accepts_only_the_heard_points_and_the_new_fade(self):
        bank = json.loads(FIXTURE.read_text())['rulings']
        page = [r for r in bank if r['source'] == 'edge-review-20261226c']
        self.assertEqual(15, len(page))
        self.assertTrue(all(not r['superseded'] and 'preferred_time' not in r for r in page))
        self.assertFalse({952, 2702, 3032, 3173, 3379}.intersection(r['section_id'] for r in page))
        both = [r for r in page if r['answer'] == 'both']
        self.assertEqual(14, len(both))
        self.assertEqual(6, sum(r['edge'] == 'start' for r in both))
        self.assertTrue(all(r['expect'] == 'either' and len(set(r['points'])) == 2 for r in both))
        current, = [r for r in page if r['section_id'] == 2261]
        self.assertEqual(('keep', 1316.5), (current['expect'], current['heard']))
        self.assertEqual({'audio_fade_out': 0.2, 'voice_removal_from': None}, current['required_mix'])
        prior, = [r for r in bank if r['section_id'] == 2261 and r['source'] == 'edge-review-20261226b']
        self.assertTrue(prior['superseded'])
        self.assertEqual([1317.3, 1320.17], prior['rejected_points'])

    def test_december_25_decisions_include_approved_song_endings_and_the_later_breath_fix(self):
        bank = json.loads(FIXTURE.read_text())['rulings']
        day = [r for r in bank if r['ruled_on'] == '2026-12-25']
        self.assertEqual(39, len(day))
        self.assertEqual(13, sum(r['source'] == 'last-notes-20261225' for r in day))
        rechecks = [r for r in day if r['source'] == 'song-endings-recheck-20261225']
        self.assertEqual(5, len(rechecks))
        self.assertEqual({503429, 336237}, {r['section_id'] for r in rechecks if r['superseded']})
        self.assertEqual(['talk-endings-20261225'], [r['source'] for r in day if r['section_id'] == 216555])

    @unittest.skipUnless(SOURCE.is_file(), 'Requires the operator’s saved listening pages')
    def test_plain_gather_reproduces_the_banked_fixture_without_writing_it(self):
        expected = FIXTURE.read_text()
        output = io.StringIO()
        real_open = open

        class RetainedOutput(io.StringIO):
            def close(self):
                pass

        fixture_output = RetainedOutput()

        def capture_fixture(file, mode='r', *args, **kwargs):
            if pathlib.Path(file).resolve() == FIXTURE and mode == 'w':
                return fixture_output
            return real_open(file, mode, *args, **kwargs)

        with patch('builtins.open', side_effect=capture_fixture), contextlib.redirect_stdout(output):
            runpy.run_path(str(ROOT / 'scripts/rulings/gather.py'), run_name='__main__')

        actual = fixture_output.getvalue()
        bank = json.loads(actual)
        fade = [r for r in bank['rulings'] if r['source'] == 'fade-speech-listen-20261114']
        self.assertEqual(12, len(fade))
        self.assertEqual(7, sum(r['expect'] == 'either' for r in fade))
        self.assertEqual(3, sum(r['expect'] == 'keep' for r in fade))
        self.assertEqual(2, sum(r['expect'] == 'inward' for r in fade))
        single = next(r for r in fade if r['section_id'] == 3050)
        self.assertEqual((490.37, 'keep', 'yes'), (single['heard'], single['expect'], single['answer']))
        leaning = next(r for r in fade if r['section_id'] == 166091)
        self.assertEqual(([3930.38, 3931.48], 'B is better'), (leaning['points'], leaning['note']))
        self.assertEqual(10, len({r['section_id'] for r in fade}))
        self.assertEqual(expected, actual)


if __name__ == '__main__':
    unittest.main()
