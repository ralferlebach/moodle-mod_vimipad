#!/usr/bin/env python3
"""Tests for the inventory of the test suites."""
import os
import pathlib
import subprocess
import sys
import tempfile
import unittest

SCRIPT = pathlib.Path(__file__).with_name('suites.py').resolve()
FILES = ['mod/x/tests/a_test.php', 'mod/x/assess/y/tests/b_test.php']


class SuitesTest(unittest.TestCase):

    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = pathlib.Path(temp.name)
        for name in FILES + ['mod/x/tests/helper.php', 'mod/x/node_modules/z/c_test.php', 'mod/xy/tests/d_test.php']:
            self.write(name, '<?php')
        self.suites({'core_suite': 'lib/tests', 'mod_x_suite': 'mod/x/tests', 'y_suite': 'mod/x/assess/y/tests',
                     'mod_xy_suite': 'mod/xy/tests'})
        self.report({name: 2 for name in FILES})

    def write(self, name, text):
        path = self.root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(text)

    def suites(self, folders):
        self.write('phpunit.xml', '<phpunit><testsuites>' + ''.join(
            f'<testsuite name="{name}"><directory suffix="_test.php">{folder}</directory></testsuite>'
            for name, folder in folders.items()) + '</testsuites></phpunit>')

    def report(self, counts):
        self.write('junit.xml', '<testsuites><testsuite name="all">' + ''.join(
            f'<testsuite name="c" file="/ci/moodle/{name}">' + '<testsuite name="provider">' + '<testcase name="t"/>' * count
            + '</testsuite></testsuite>' for name, count in counts.items()) + '</testsuite></testsuites>')

    def run_script(self, action, plugin='mod/x'):
        report = {'list': 'phpunit.xml', 'check': 'junit.xml'}[action]
        run = subprocess.run([sys.executable, str(SCRIPT), action, report, plugin],
                             cwd=self.root, capture_output=True, text=True, env={**os.environ, 'PYTHONDONTWRITEBYTECODE': '1'})
        return run.returncode, run.stdout.strip() or run.stderr.strip()

    def test_list(self):
        self.assertEqual(self.run_script('list'), (0, 'mod_x_suite,y_suite'))
        self.assertEqual(self.run_script('list', 'mod/xy/'), (0, 'mod_xy_suite'))

    def test_file_in_no_suite(self):
        self.suites({'mod_x_suite': 'mod/x/tests'})
        code, text = self.run_script('list')
        self.assertEqual(code, 1)
        self.assertIn(FILES[1], text)
        self.assertNotIn(FILES[0], text)

    def test_no_suite(self):
        self.assertEqual(self.run_script('list', 'mod/none'), (1, '::error::No tests.'))

    def test_all_have_run(self):
        self.assertEqual(self.run_script('check'), (0, '4 tests from 2 files have run.'))

    def test_left_out(self):
        for counts in ({FILES[0]: 3}, {FILES[0]: 3, FILES[1]: 0}):
            self.report(counts)
            code, text = self.run_script('check')
            self.assertEqual(code, 1)
            self.assertIn(FILES[1], text)
            self.assertNotIn(FILES[0], text)


if __name__ == '__main__':
    unittest.main()
