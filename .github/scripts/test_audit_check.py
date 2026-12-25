#!/usr/bin/env python3
"""Tests for the dependency check: every way it must not pass, and the way it may."""
import datetime
import pathlib
import sys
import unittest

sys.path.insert(0, str(pathlib.Path(__file__).parent))
import audit_check  # noqa: E402

TODAY = datetime.date(2026, 12, 23)
HIGH = {'vulnerabilities': {
    'parser': {'via': [{'severity': 'high', 'url': 'https://github.com/advisories/GHSA-aaaa'}]},
    'user': {'via': ['parser']},
    'small': {'via': [{'severity': 'moderate', 'url': 'https://github.com/advisories/GHSA-bbbb'}]},
}}


class AuditTest(unittest.TestCase):

    def check(self, exceptions, report=None, runtime=False):
        return audit_check.problems(report or HIGH, exceptions, TODAY, runtime)

    def test_finding_without_exception_fails(self):
        self.assertEqual(len(self.check({})), 1)

    def test_reasoned_exception_passes(self):
        self.assertEqual(self.check({'GHSA-aaaa': {'reason': 'Tests only.', 'until': '2027-01-31'}}), [])

    def test_exception_ends(self):
        self.assertIn('ended', self.check({'GHSA-aaaa': {'reason': 'Tests only.', 'until': '2026-12-22'}})[0])

    def test_exception_needs_a_reason(self):
        self.assertIn('no reason', self.check({'GHSA-aaaa': {'reason': '', 'until': '2027-01-31'}})[0])

    def test_unused_exception_fails(self):
        clean = {'vulnerabilities': {}}
        self.assertIn('no longer', self.check({'GHSA-aaaa': {'reason': 'x', 'until': '2027-01-31'}}, clean)[0])

    def test_shipped_code_has_no_exceptions(self):
        self.assertEqual(len(self.check({'GHSA-aaaa': {'reason': 'x', 'until': '2027-01-31'}}, runtime=True)), 1)

    def test_lower_levels_are_named(self):
        self.assertEqual(audit_check.advisories(HIGH, lower=True), {'GHSA-bbbb': ('small', 'moderate')})
        self.assertEqual(audit_check.advisories(HIGH), {'GHSA-aaaa': ('parser', 'high')})

    def test_a_failed_audit_is_no_pass(self):
        with self.assertRaises(ValueError):
            self.check({}, {'error': {'code': 'ENOTFOUND'}})


if __name__ == '__main__':
    unittest.main()
