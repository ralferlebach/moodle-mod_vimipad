#!/usr/bin/env python3
"""Fail on known vulnerabilities of level high or critical, except those with a reason.

An exception names one advisory, says why it does no harm here, and ends on a date.
After that date, or once the advisory is gone, it counts as an error, so the list
cannot grow old unnoticed. Runtime dependencies cannot have exceptions.

Advisories of lower levels do not fail the check, but each one is named as a warning, so
that they can be looked at as well.

    npm audit --json | audit_check.py [--runtime] exceptions.json
"""
import datetime
import json
import sys

LEVELS = ('high', 'critical')


def advisories(report, lower=False):
    """The advisories of level high or critical in an npm audit report, or the lower ones: id -> (package, level)."""
    if 'vulnerabilities' not in report:
        raise ValueError('This is no npm audit report: ' + json.dumps(report)[:200])
    found = {}
    for name, entry in report['vulnerabilities'].items():
        for cause in entry['via']:
            # A string only points to another package of the same report.
            if isinstance(cause, dict) and (cause['severity'] in LEVELS) != lower:
                found[cause['url'].rsplit('/', 1)[-1]] = (name, cause['severity'])
    return found


def problems(report, exceptions, today, runtime=False):
    """What stands against a pass, as sentences."""
    found = advisories(report)
    if runtime:
        return [f'{key}: {name} ({level}) is shipped code.' for key, (name, level) in found.items()]
    result = []
    for key, (name, level) in sorted(found.items()):
        entry = exceptions.get(key)
        if entry is None:
            result.append(f'{key}: {name} ({level}).')
        elif not entry.get('reason'):
            result.append(f'{key}: the exception for {name} has no reason.')
        elif datetime.date.fromisoformat(entry['until']) < today:
            result.append(f'{key}: the exception for {name} ended on {entry["until"]}.')
    result += [f'{key}: the exception is no longer needed.' for key in sorted(set(exceptions) - set(found))]
    return result


def main():
    args = [a for a in sys.argv[1:] if a != '--runtime']
    with open(args[0], encoding='utf-8') as handle:
        exceptions = json.load(handle)
    report = json.load(sys.stdin)
    result = problems(report, exceptions, datetime.date.today(), '--runtime' in sys.argv)
    lower = advisories(report, lower=True)
    for key, (name, level) in sorted(lower.items()):
        print(f'::warning::{key}: {name} ({level}).')
    for line in result:
        print('::error::' + line)
    if not result:
        print(f'No open advisory of level high or critical, {len(lower)} of a lower level.')
    return 1 if result else 0


if __name__ == '__main__':
    sys.exit(main())
