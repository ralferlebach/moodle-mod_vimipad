#!/usr/bin/env python3
"""Check coverage reports before anybody believes their numbers.

    coverage_check.py --php coverage.xml --branches branches.json --js lcov.info \
        --meta coverage-meta.json --sha <commit> --base origin/main [--json result.json]

An error, always: a report that is missing or cannot be read, one made from another
commit, and one that leaves out files of the plugin. A file without any test belongs in
the report with zero, or the figure looks better than it is.

A figure that is not there is no good figure. Each one with a floor has to be in the
reports with something counted, and each part that has code has to have a floor. The
exceptions are written down with their reasons in "notapplicable", and are an error
themselves once there is something to count. Changed lines need none: without a change
in a part there is nothing to cover, and the table says so.

.github/coverage.json holds the floors. While "confirmed" is false, falling below one is
a warning; the maintainer confirms the floors, not this script. Lines and branches are
never mixed, neither are the languages, and each of these parts has figures of its own:

    php           classes and functions, which unit tests can run
    php-pages     pages such as view.php, which only browser tests can run
    php-critical  what decides about access and about stored data, named in "critical"
    ts, amd       the TypeScript sources of the editor, and the AMD modules
"""
import argparse
import json
import os
import pathlib
import re
import subprocess
import sys
# Safe here: read_clover() refuses documents that define entities.
import xml.etree.ElementTree as ElementTree  # nosemgrep: python.lang.security.use-defused-xml.use-defused-xml

ROOT = pathlib.Path(__file__).resolve().parents[2]
# What does not run on a site, and what is generated.
LEFT_OUT = re.compile(r'(^|/)(tests|lang|tools|node_modules|\.github|coverage)/|(^|/)version\.php$'
                      r'|(^|/)amd/build/|^js/tests/|(^|/)[^/]+\.config\.js$|^build\.mjs$|\.d\.ts$')


def tracked(root):
    """The files of the plugin."""
    run = subprocess.run(['git', 'ls-files'], cwd=root, capture_output=True, text=True, check=True)
    return [name for name in run.stdout.split('\n') if name and not LEFT_OUT.search(name)]


def relative(path, names):
    """A path from a report as a path in the plugin, or None if it is not one of its files."""
    parts = path.replace('\\', '/').split('/')
    for start in range(len(parts)):
        candidate = '/'.join(parts[start:])
        if candidate in names:
            return candidate
    return None


def read_clover(path, names):
    """Line hits per file: {file: {line: hits}}."""
    text = pathlib.Path(path).read_text(encoding='utf-8')
    if '<!DOCTYPE' in text or '<!ENTITY' in text:
        raise ValueError('A Clover report defines no entities.')
    result = {}
    for element in ElementTree.fromstring(text).iter('file'):
        name = relative(element.get('name'), names)
        if name:
            result[name] = {int(line.get('num')): int(line.get('count'))
                            for line in element.iter('line') if line.get('type') == 'stmt'}
    return result


def read_lcov(path, names):
    """Line hits and branch hits per file."""
    lines, branches, name = {}, {}, None
    for row in pathlib.Path(path).read_text(encoding='utf-8').splitlines():
        kind, _, value = row.partition(':')
        if kind == 'SF':
            name = relative(value, names)
            if name:
                lines[name], branches[name] = {}, [0, 0]
        elif name and kind == 'DA':
            number, hits = value.split(',')[:2]
            lines[name][int(number)] = int(hits)
        elif name and kind == 'BRDA':
            branches[name][1] += 1
            branches[name][0] += value.split(',')[3] not in ('-', '0')
    return lines, branches


def changed_lines(base, root):
    """The lines added or changed since the common ancestor with a base: {file: {lines}}."""
    ancestor = subprocess.run(['git', 'merge-base', base, 'HEAD'], cwd=root, capture_output=True, text=True, check=True)
    run = subprocess.run(['git', 'diff', '-U0', '--no-color', '--diff-filter=AMR', ancestor.stdout.strip()],
                         cwd=root, capture_output=True, text=True, errors='replace', check=True)
    result, name = {}, None
    for row in run.stdout.split('\n'):
        if row.startswith('+++ '):
            name = row[6:] if row.startswith('+++ b/') else None
        match = re.match(r'@@ -\S+ \+(\d+)(?:,(\d+))? @@', row)
        if match and name:
            start, count = int(match[1]), int(match[2] or 1)
            result.setdefault(name, set()).update(range(start, start + count))
    return result


def is_page(root, name):
    """Whether a PHP file is a page: something a browser asks for, not a class or library."""
    path = root / name
    return name.split('/')[-1] == 'settings.php' or "config.php'" in path.read_text(encoding='utf-8', errors='replace')


def ratio(hits):
    """Covered and total over {file: {line: hits}}."""
    values = [count for file in hits.values() for count in file.values()]
    return [sum(1 for count in values if count > 0), len(values)]


def percent(pair):
    return 100.0 * pair[0] / pair[1] if pair[1] else 100.0


def check(args, root=ROOT):
    """Returns (errors, warnings, figures)."""
    errors, warnings, figures = [], [], {}
    names = set(tracked(root))
    given = {'php': args.php, 'ts': args.js, 'amd': args.js}
    config = json.loads((root / '.github/coverage.json').read_text(encoding='utf-8'))
    hits = {}
    pages = {name for name in names if name.endswith('.php') and is_page(root, name)}
    critical = {name for name in names if any(re.search(pattern, name) for pattern in config.get('critical', []))}
    parts = {
        'php': lambda name: name not in pages, 'php-pages': lambda name: name in pages,
        'php-critical': lambda name: name in critical,
        'ts': lambda name: name.startswith('js/'), 'amd': lambda name: name.startswith('amd/'),
    }

    def add(key, measure, pairs):
        chosen = [pair for name, pair in pairs.items() if parts[key](name)]
        if chosen:
            figures[f'{key}-{measure}'] = [sum(pair[0] for pair in chosen), sum(pair[1] for pair in chosen)]

    if args.meta:
        try:
            meta = json.loads(pathlib.Path(args.meta).read_text(encoding='utf-8'))
            if meta.get('sha') != args.sha:
                errors.append(f"The reports were made from commit {meta.get('sha')}, not from {args.sha}.")
        except (OSError, ValueError) as error:
            errors.append(f'No usable description of the reports: {error}')

    def scope(found, pattern, language):
        missing = sorted(name for name in names if re.search(pattern, name) and name not in found)
        allowed = config.get('unmeasured', {})
        missing = [name for name in missing if name not in allowed]
        if missing:
            errors.append(f'The {language} report leaves out: ' + ', '.join(missing))

    if args.php:
        try:
            hits['php'] = read_clover(args.php, names)
            scope(hits['php'], r'\.php$', 'PHP')
            for key in ('php', 'php-pages', 'php-critical'):
                add(key, 'lines', {name: ratio({name: lines}) for name, lines in hits['php'].items()})
        except (OSError, ValueError, TypeError, ElementTree.ParseError) as error:
            errors.append(f'No usable PHP report: {error}')
    if args.branches:
        try:
            report = json.loads(pathlib.Path(args.branches).read_text(encoding='utf-8'))['files']
            scope(report, r'\.php$', 'PHP branch')
            uncounted = sorted(name for name, entry in report.items() if entry is None and name in names)
            if uncounted:
                errors.append('No branches were counted for: ' + ', '.join(uncounted))
            for key in ('php', 'php-pages', 'php-critical'):
                add(key, 'branches', {name: (entry['covered'], entry['branches'])
                                      for name, entry in report.items() if entry and name in names})
        except (OSError, ValueError, KeyError, TypeError) as error:
            errors.append(f'No usable PHP branch report: {error}')
    if args.js:
        try:
            hits['js'], branches = read_lcov(args.js, names)
            scope(hits['js'], config.get('jsfiles', r'^(js/src/.*\.tsx?|amd/src/.*\.js)$'), 'JavaScript')
            for key in ('ts', 'amd'):
                add(key, 'lines', {name: ratio({name: lines}) for name, lines in hits['js'].items()})
                add(key, 'branches', branches)
        except (OSError, ValueError, IndexError) as error:
            errors.append(f'No usable JavaScript report: {error}')

    unchanged = set()
    if args.base:
        changed = changed_lines(args.base, root)
        for language, files in hits.items():
            touched = {name: {n: c for n, c in lines.items() if n in changed.get(name, ())} for name, lines in files.items()}
            for key in ('php', 'php-pages') if language == 'php' else ('ts', 'amd'):
                add(key, 'changed-lines', {name: ratio({name: lines}) for name, lines in touched.items()})
                if not figures.get(f'{key}-changed-lines', [0, 0])[1]:
                    unchanged.add(f'{key}-changed-lines')

    floors, excused = config.get('floors', {}), config.get('notapplicable', {})
    for key in sorted(set(floors) | set(excused) | set(figures)):
        if not given[key.split('-')[0]]:
            continue
        counted = figures.get(key, [0, 0])[1]
        if key in excused:
            if key in floors or counted or not str(excused[key]).strip():
                errors.append(f'{key}: "notapplicable" is for figures without a floor and with nothing to count, and '
                              'takes a reason.')
        elif key not in floors:
            if counted and not key.endswith('changed-lines'):
                errors.append(f'{key}: there is something to count, but no floor for it.')
        elif not counted and key not in unchanged:
            errors.append(f'{key}: there is a floor, but the reports count nothing for it.')

    for key, pair in figures.items():
        floor = floors.get(key)
        if floor is not None and pair[1] and percent(pair) + 0.005 < floor:
            text = f'{key}: {percent(pair):.2f} % is below the floor of {floor} %.'
            (errors if config.get('confirmed') else warnings).append(text)
    return errors, warnings, figures


def main():
    parser = argparse.ArgumentParser()
    for name in ('php', 'branches', 'js', 'meta', 'sha', 'base', 'json'):
        parser.add_argument('--' + name)
    args = parser.parse_args()
    if not (args.php or args.js):
        parser.error('No report given.')
    errors, warnings, figures = check(args)
    table = ['| Coverage | Covered | Total | % |', '|---|---:|---:|---:|']
    table += [f'| {key} | {a} | {b} | {percent([a, b]):.2f} |' if b else f'| {key} | 0 | 0 | nothing to cover |'
              for key, (a, b) in figures.items()]
    print('\n'.join(table))
    if os.environ.get('GITHUB_STEP_SUMMARY'):
        with open(os.environ['GITHUB_STEP_SUMMARY'], 'a', encoding='utf-8') as handle:
            handle.write('\n'.join(table + ['']) + '\n')
    for text in warnings:
        print('::warning::' + text)
    for text in errors:
        print('::error::' + text)
    if args.json:
        pathlib.Path(args.json).write_text(json.dumps({
            'sha': args.sha, 'figures': figures, 'warnings': warnings, 'errors': errors}, indent=2) + '\n', encoding='utf-8')
    return 1 if errors else 0


if __name__ == '__main__':
    sys.exit(main())
