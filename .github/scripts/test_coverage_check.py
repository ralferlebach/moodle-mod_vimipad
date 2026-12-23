#!/usr/bin/env python3
"""Tests for the coverage check: the normal case passes, every spoilt one does not."""
import argparse
import json
import pathlib
import subprocess
import sys
import tempfile
import unittest

sys.path.insert(0, str(pathlib.Path(__file__).parent))
import coverage_check  # noqa: E402

SHA = 'a' * 40


class CoverageTest(unittest.TestCase):

    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.root = pathlib.Path(self.temp.name)
        self.addCleanup(self.temp.cleanup)
        self.write('classes/a.php', '<?php\n1;\n2;\n')
        self.write('classes/untested.php', '<?php\n1;\n')
        self.write('tests/a_test.php', '<?php\n')
        self.write('lang/en/x.php', '<?php\n')
        self.write('version.php', '<?php\n')
        self.write('amd/src/m.js', 'one;\ntwo;\n')
        self.write('amd/build/m.min.js', 'x')
        self.config(confirmed=True)
        self.git('init', '-q', '-b', 'main')
        self.commit()
        self.clover({'classes/a.php': {2: 1, 3: 0}, 'classes/untested.php': {2: 0}})
        self.write('out/branches.json', json.dumps({'files': {
            'classes/a.php': {'branches': 4, 'covered': 3}, 'classes/untested.php': None}}))
        self.write('out/lcov.info', 'SF:amd/src/m.js\nDA:1,1\nDA:2,1\nBRDA:1,0,0,1\nBRDA:1,0,1,-\nend_of_record\n')
        self.write('out/meta.json', json.dumps({'sha': SHA}))

    def write(self, name, text):
        path = self.root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(text)

    def git(self, *args):
        subprocess.run(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.invalid', *args],
                       cwd=self.root, check=True, capture_output=True)

    def commit(self):
        self.write('.gitignore', 'out/\n')
        self.git('add', '-A')
        self.git('commit', '-q', '-m', 'x')

    def config(self, confirmed, **floors):
        floors = floors or {'php_lines': 30, 'php_branches': 70, 'js_lines': 100, 'js_branches': 50}
        self.write('.github/coverage.json', json.dumps({
            'confirmed': confirmed, 'floors': {key.replace('_', '-'): value for key, value in floors.items()}}))

    def clover(self, files):
        rows = ''.join(
            f'<file name="/ci/moodle/mod/x/{name}">' + ''.join(f'<line num="{n}" type="stmt" count="{c}"/>' for n, c in lines.items())
            + '</file>' for name, lines in files.items())
        self.write('out/coverage.xml', f'<coverage><project>{rows}</project></coverage>')

    def run_check(self, **changes):
        values = {'php': 'out/coverage.xml', 'branches': 'out/branches.json', 'js': 'out/lcov.info', 'meta': 'out/meta.json'}
        values = {key: str(self.root / value) for key, value in values.items()}
        args = {**values, 'sha': SHA, 'base': None, 'json': None, **changes}
        return coverage_check.check(argparse.Namespace(**args), self.root)

    def test_control(self):
        errors, warnings, figures = self.run_check()
        self.assertEqual(errors, [])
        self.assertEqual(figures, {'php-lines': [1, 3], 'php-branches': [3, 4], 'js-lines': [2, 2], 'js-branches': [1, 2]})
        self.assertEqual(len(warnings), 1)
        self.assertIn('classes/untested.php', warnings[0])

    def test_missing_reports(self):
        for name in ('php', 'branches', 'js', 'meta'):
            with self.subTest(report=name):
                self.assertEqual(len(self.run_check(**{name: str(self.root / 'out/none')})[0]), 1)

    def test_empty_report(self):
        self.write('out/lcov.info', '')
        self.assertTrue(any('leaves out' in text for text in self.run_check()[0]))

    def test_hostile_report(self):
        self.write('out/coverage.xml', '<!DOCTYPE a [<!ENTITY x "y">]><coverage>&x;</coverage>')
        self.assertIn('defines no entities', self.run_check()[0][0])

    def test_report_of_another_commit(self):
        self.assertIn('not from', self.run_check(sha='b' * 40)[0][0])

    def test_untested_file_left_out(self):
        self.clover({'classes/a.php': {2: 1, 3: 1}})
        self.assertIn('classes/untested.php', self.run_check()[0][0])

    def test_confirmed_floor(self):
        self.config(True, php_lines=34)
        self.assertIn('below the floor', self.run_check()[0][0])

    def test_unconfirmed_floor_only_warns(self):
        self.config(False, php_lines=34)
        errors, warnings, _ = self.run_check()
        self.assertEqual(errors, [])
        self.assertTrue(any('below the floor' in text for text in warnings))

    def test_changed_lines(self):
        self.git('checkout', '-q', '-b', 'work')
        self.write('classes/a.php', '<?php\n1;\n2;\n3;\n4;\n')
        self.commit()
        self.clover({'classes/a.php': {2: 0, 3: 1, 4: 1, 5: 0}, 'classes/untested.php': {2: 0}})
        self.assertEqual(self.run_check(base='main')[2]['php-changed-lines'], [1, 2])


if __name__ == '__main__':
    unittest.main()
