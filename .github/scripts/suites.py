#!/usr/bin/env python3
"""Which test suites a plugin has, and whether all of its tests have run.

    suites.py list <phpunit.xml> <folder of the plugin>     prints the names for --testsuite
    suites.py check <junit.xml> <folder of the plugin>      after the run

Run both in the Moodle folder. Moodle makes a suite of its own for every subplugin, so
the suite with the name of the plugin does not hold all of its tests. A test file that no
suite would run, and one of which nothing has run, is an error: a test that is left out
looks like one that has passed.
"""
import pathlib
import sys
# Both files come from Moodle and PHPUnit on the same machine, never from outside.
import xml.etree.ElementTree as ElementTree  # nosemgrep: python.lang.security.use-defused-xml.use-defused-xml


def test_files(plugin):
    """The test files of the plugin and its subplugins, seen from the Moodle folder."""
    return sorted(path.as_posix() for path in pathlib.Path(plugin).rglob('*_test.php')
                  if 'node_modules' not in path.parts and '.github' not in path.parts)


def find_suites(config, plugin):
    """Returns (names of the suites, test files in none of them)."""
    folders = {suite.get('name'): [(folder.text or '').strip().strip('/') + '/' for folder in suite.iter('directory')]
               for suite in ElementTree.parse(config).getroot().iter('testsuite')}
    own = pathlib.Path(plugin).as_posix() + '/'
    folders = {name: paths for name, paths in folders.items() if any(path.startswith(own) for path in paths)}
    known = tuple(path for paths in folders.values() for path in paths)
    return list(folders), [name for name in test_files(plugin) if not name.startswith(known)]


def not_run(report, plugin):
    """Returns (number of tests that have run, test files of which none has)."""
    count, ran = 0, set()
    for suite in ElementTree.parse(report).getroot().iter('testsuite'):
        cases = len(suite.findall('testcase'))
        count += cases
        if suite.get('file') and any(True for _ in suite.iter('testcase')):
            ran.add(suite.get('file').replace('\\', '/'))
    return count, [name for name in test_files(plugin) if not any(path.endswith('/' + name) for path in ran)]


def main():
    if len(sys.argv) != 4 or sys.argv[1] not in ('list', 'check'):
        sys.exit(__doc__)
    _, action, report, plugin = sys.argv
    result, missing = (find_suites if action == 'list' else not_run)(report, plugin.rstrip('/'))
    if missing or not result:
        sys.exit('::error::' + ('No tests.' if not missing else 'These tests are left out: ' + ', '.join(missing)))
    print(','.join(result) if action == 'list' else f'{result} tests from {len(test_files(plugin))} files have run.')


if __name__ == '__main__':
    main()
