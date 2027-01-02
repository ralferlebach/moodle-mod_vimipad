#!/usr/bin/env python3
"""Probes for release_orchestrator.py, with a real git repository and a GitHub that answers from memory."""

import base64
import contextlib
import io
import json
import os
import pathlib
import stat
import subprocess
import tempfile
import unittest
import zipfile
from unittest import mock

import release_orchestrator
import release_sbom

REPO, CORE, TAG = "owner/plugin", "owner/core", "v1.2.0"
CORE_SHA, OTHER = "c" * 40, "e" * 40
JOBS = {"ci.yml": ["Matrix 1", "Matrix 2"], "browser.yml": ["Stories"], "security.yml": ["Rules"]}
ARTEFACT = release_orchestrator.ARTEFACT
VERSION = """<?php
$plugin->component = 'mod_vimix';
$plugin->version = {build};
$plugin->release = '{release}';
$plugin->requires = 2024100700;
$plugin->maturity = {maturity};
$plugin->dependencies = ['mod_vimipad' => {needs}];
"""


def version(build="2027010200", release="1.2.0", maturity="MATURITY_STABLE", needs="2027010200"):
    """A version.php."""
    return VERSION.format(build=build, release=release, maturity=maturity, needs=needs)


class FakeGitHub:
    """Runs, releases and tags in memory. A started run ends as `ends` says; releasing adds files."""

    def __init__(self, commit, core):
        self.commit, self.uses_core = commit, core
        self.list, self.jobs, self.artifacts, self.started = [], {}, {}, []
        self.ends = {}
        self.release, self.files = None, {}
        self.moved = self.lost = None
        self.core_version = version()
        self.core_release = {"tag_name": "v1.2.0"}
        self.core_tags = [{"name": "v1.2.0", "commit": {"sha": CORE_SHA}}]

    def add(self, workflow, conclusion="success", commit=None, core=CORE_SHA, event="push", branch="main",
            leave=None, polls=0):
        """Add a run, finished or finishing after some questions."""
        number = len(self.list) + 1
        self.list.append({
            "id": number, "workflow": workflow, "run_number": number, "run_attempt": 1, "event": event,
            "head_sha": commit or self.commit, "head_branch": branch, "html_url": f"https://example.invalid/{number}",
            "status": "in_progress" if polls else "completed", "conclusion": None if polls else conclusion,
            "polls": polls, "end": conclusion})
        self.jobs[number] = [name for name in JOBS.get(workflow, []) if name != leave]
        self.artifacts[number] = [f"vimipad-core-{core}"] if self.uses_core and workflow != "security.yml" else []
        return number

    def publish(self, commit=None, leave=None, spoil=None):
        """Put the files of a release there."""
        with tempfile.TemporaryDirectory() as folder:
            path = os.path.join(folder, "p.zip")
            with zipfile.ZipFile(path, "w") as archive:
                archive.writestr("vimix/version.php", version())
            data = release_sbom.read(path)
            bill = json.dumps(release_sbom.create(path, commit or self.commit, TAG)).encode()
        base = "moodle-mod_vimix-1.2.0-2027010200"
        files = {".zip": data, ".zip.sha256": release_sbom.checksum(data).encode(), ".zip.sigstore.json": b"{}",
                 ".cdx.json": bill, ".cdx.json.sha256": release_sbom.checksum(bill).encode()}
        if spoil:
            files[spoil] += b" "
        self.files = {number: content for number, (end, content) in enumerate(files.items()) if end != leave}
        names = {number: base + end for number, end in enumerate(files) if end != leave}
        self.release = {"html_url": "https://example.invalid/r", "assets": [
            {"id": number, "name": name, "browser_download_url": f"https://example.invalid/{name}"}
            for number, name in names.items()]}

    def start(self, repository, workflow, tag, inputs):
        """Start a workflow, as GitHub would."""
        self.started.append((workflow, tag, inputs))
        if self.lost == workflow:
            return
        end = self.ends.get(workflow, {})
        self.add(workflow, event="workflow_dispatch", branch=tag, polls=2, **end)
        if workflow == ARTEFACT and end.get("conclusion", "success") == "success":
            self.publish()

    def pages(self, path):
        """Lists."""
        if "/workflows/" in path:
            name = path.split("/workflows/")[1].split("/")[0]
            return [{"workflow_runs": [run for run in self.list if run["workflow"] == name]}]
        if path.startswith(f"repos/{CORE}/tags"):
            return [self.core_tags]
        number = int(path.split("/runs/")[1].split("/")[0])
        if "/jobs" in path:
            run = self.list[number - 1]
            return [{"jobs": [{"id": 1, "name": name, **{key: run[key] for key in ("head_sha", "status", "conclusion")}}
                              for name in self.jobs[number]]}]
        return [{"artifacts": [{"name": name} for name in self.artifacts[number]]}]

    def one(self, path):
        """Single objects."""
        if "/actions/runs/" in path:
            run = self.list[int(path.rsplit("/", 1)[1]) - 1]
            if run["polls"]:
                run["polls"] -= 1
                if not run["polls"]:
                    run.update(status="completed", conclusion=run["end"])
            return run
        if path == f"repos/{REPO}/releases/tags/{TAG}":
            return self.release
        if path == f"repos/{REPO}/commits/tags/{TAG}":
            return {"sha": self.moved or self.commit}
        if path == f"repos/{CORE}/releases/latest":
            return self.core_release
        if path.startswith(f"repos/{CORE}/commits/"):
            return {"sha": CORE_SHA}
        if path.startswith(f"repos/{CORE}/contents/version.php"):
            return {"content": base64.b64encode(self.core_version.encode()).decode()}
        raise AssertionError(path)

    def download(self, repository, asset, path):
        """One file of the release."""
        pathlib.Path(path).write_bytes(self.files[asset])


class OrchestratorTest(unittest.TestCase):
    """One start with one situation at GitHub."""

    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.folder = folder.name
        self.now = 0
        self.git("init", "--quiet")
        self.commit = self.tagged(TAG, version())

    def git(self, *arguments):
        """git in the plugin repository of this test."""
        who = {"GIT_AUTHOR_NAME": "t", "GIT_AUTHOR_EMAIL": "t@example.invalid", "GIT_AUTHOR_DATE": "2027-01-02T12:00:00+0100"}
        who.update({key.replace("AUTHOR", "COMMITTER"): value for key, value in who.items()})
        return subprocess.run(["git", "-C", self.folder, "-c", "commit.gpgsign=false", "-c", "tag.gpgsign=false", *arguments],
                              check=True, capture_output=True, text=True, env={**os.environ, **who}).stdout.strip()

    def tagged(self, tag, text, core=True, orchestrator=True):
        """A commit with a tag on it."""
        root = pathlib.Path(self.folder)
        (root / ".github/workflows").mkdir(parents=True, exist_ok=True)
        requirements = {"workflows": JOBS}
        if core:
            requirements.update(core_repository=CORE, without_core=["security.yml"])
        (root / ".github/release-requirements.json").write_text(json.dumps(requirements))
        (root / "version.php").write_text(text)
        workflow = root / ".github/workflows/release-orchestrator.yml"
        workflow.write_text("x") if orchestrator else workflow.unlink()
        self.git("add", "-A")
        self.git("commit", "--quiet", "--allow-empty", "-m", "x")
        self.git("tag", "-f", "-a", tag, "-m", "x")
        return self.git("rev-parse", "HEAD")

    def start(self, github, tag=TAG, **environment):
        """Start the orchestrator. Time passes only while it sleeps."""
        def sleep(seconds):
            self.now += seconds
        page = os.path.join(self.folder, "summary.md")
        pathlib.Path(page).write_text("")
        out = io.StringIO()
        variables = {"GITHUB_STEP_SUMMARY": page, "CORE_REF": "", **environment}
        with mock.patch.dict(os.environ, variables), contextlib.redirect_stdout(out):
            code = release_orchestrator.main([REPO, tag], github, self.folder, sleep=sleep, clock=lambda: self.now)
        self.assertIn(pathlib.Path(page).read_text().strip(), out.getvalue())
        return code, out.getvalue()

    def fake(self, *green, core=True):
        """GitHub with green runs of some workflows."""
        github = FakeGitHub(self.commit, core)
        for workflow in green:
            github.add(workflow)
        return github

    def refused(self, reason, github, **options):
        """Expect that nothing is released, and why. The package is not even built."""
        code, text = self.start(github, **options)
        self.assertEqual(1, code, text)
        self.assertIn(reason, text)
        self.assertNotIn(ARTEFACT, [workflow for workflow, _, _ in github.started])
        return text

    def started(self, github):
        """What was started."""
        return [workflow for workflow, _, _ in github.started]

    def test_from_nothing_to_the_release(self):
        github = self.fake()
        code, text = self.start(github)
        self.assertEqual(0, code, text)
        self.assertEqual([("ci.yml", TAG, {"vimipad_ref": "v1.2.0"}), ("browser.yml", TAG, {"vimipad_ref": "v1.2.0"}),
                          ("security.yml", TAG, {}), (ARTEFACT, TAG, {})], github.started)
        for part in (self.commit, CORE_SHA, "| ci.yml | success (started)", "https://example.invalid/4", ".cdx.json.sha256]("):
            self.assertIn(part, text)

    def test_a_plugin_without_mod_vimipad(self):
        self.commit = self.tagged(TAG, version(), core=False)
        github = self.fake(core=False)
        self.assertEqual(0, self.start(github)[0])
        self.assertEqual([{}] * 4, [inputs for _, _, inputs in github.started])

    def test_green_runs_are_used_again(self):
        github = self.fake(*JOBS)
        code, text = self.start(github)
        self.assertEqual((0, [ARTEFACT]), (code, self.started(github)), text)
        self.assertIn("(used again)", text)

    def test_a_running_one_is_awaited(self):
        github = self.fake("browser.yml", "security.yml")
        github.add("ci.yml", polls=3)
        self.assertEqual(0, self.start(github)[0])
        self.assertEqual([ARTEFACT], self.started(github))

    def test_runs_that_do_not_count_are_replaced(self):
        for name, run in {"foreign commit": {"commit": OTHER}, "red": {"conclusion": "failure"},
                          "cancelled": {"conclusion": "cancelled"},
                          "a job is missing": {"leave": "Matrix 2"}, "another mod_vimipad": {"core": OTHER},
                          "running, then red": {"conclusion": "failure", "polls": 2},
                          "running, with another mod_vimipad": {"core": OTHER, "polls": 2}}.items():
            with self.subTest(name):
                github = self.fake("browser.yml", "security.yml")
                github.add("ci.yml", **run)
                code, text = self.start(github)
                self.assertEqual((0, ["ci.yml", ARTEFACT]), (code, self.started(github)), text)

    def test_nothing_is_built_unless_every_check_is_green(self):
        for name, end in {"ci.yml: run 3 is completed/failure": {"conclusion": "failure"},
                          "completed/cancelled": {"conclusion": "cancelled"},
                          "'Matrix 2' found 0 times": {"leave": "Matrix 2"}, "different mod_vimipad": {"core": OTHER}}.items():
            with self.subTest(name):
                github = self.fake("browser.yml", "security.yml")
                github.ends["ci.yml"] = end
                text = self.refused(name, github)
                self.assertEqual(["ci.yml"], self.started(github), "started once, not again and again")
                self.assertIn("https://example.invalid/3", text)
                self.assertIsNone(github.release)

    def test_a_run_that_never_appears(self):
        for how in ("lost", "foreign"):
            github = self.fake("browser.yml", "security.yml")
            if how == "lost":
                github.lost = "ci.yml"
            else:
                github.ends["ci.yml"] = {"commit": OTHER}
            self.assertIn("no run on this commit", self.refused("no run on", github))

    def test_a_run_that_does_not_end(self):
        github = self.fake("browser.yml", "security.yml")
        github.add("ci.yml", polls=10 ** 6)
        self.refused("Not finished in time: https://example.invalid/3", github)

    def test_a_complete_release_is_left_alone(self):
        github = self.fake()
        github.publish()
        code, text = self.start(github)
        self.assertEqual((0, []), (code, github.started), text)
        self.assertIn("Already published", text)
        # And so it is after a release made here.
        github = self.fake()
        self.start(github)
        count = len(github.started)
        self.assertEqual((0, count), (self.start(github)[0], len(github.started)))

    def test_published_files_that_do_not_fit_are_not_replaced(self):
        for reason, change in {"do not fit": {"commit": OTHER},
                               "but not moodle-mod_vimix-1.2.0-2027010200.cdx.json": {"leave": ".cdx.json"},
                               "zip.sha256 names another checksum": {"spoil": ".zip"}}.items():
            with self.subTest(reason):
                github = self.fake(*JOBS)
                github.publish(**change)
                self.assertIn("delete the release, keep the tag", self.refused(reason, github))
                self.assertEqual([], github.started)

    def test_a_release_page_without_files_is_filled(self):
        github = self.fake(*JOBS)
        github.release = {"html_url": "x", "assets": []}
        self.assertEqual(0, self.start(github)[0])

    def test_the_package_fails(self):
        github = self.fake(*JOBS)
        github.ends[ARTEFACT] = {"conclusion": "failure"}
        code, text = self.start(github)
        self.assertEqual((1, [ARTEFACT]), (code, self.started(github)))
        self.assertIn("ended with failure", text)
        github = self.fake(*JOBS)
        github.publish = lambda: None
        self.assertIn("has no files", self.start(github)[1])

    def test_the_run_the_tag_itself_started(self):
        # It is still going, and succeeds: no second one.
        github = self.fake(*JOBS)
        github.add(ARTEFACT, branch=TAG, polls=2)
        wait = github.one

        def one(path):
            answer = wait(path)
            if "/actions/runs/" in path and answer["workflow"] == ARTEFACT and answer["status"] == "completed":
                github.publish()
            return answer
        github.one = one
        self.assertEqual((0, []), (self.start(github)[0], github.started))
        # It was refused, as the checks were missing: a new one.
        github = self.fake(*JOBS)
        github.add(ARTEFACT, "failure", branch=TAG)
        self.assertEqual((0, [ARTEFACT]), (self.start(github)[0], self.started(github)))

    def test_the_tag_is_moved_meanwhile(self):
        github = self.fake(*JOBS)
        github.moved = OTHER
        self.refused("The tag was moved", github)

    def test_tags_that_are_none(self):
        for tag in ("1.2.0", "main", "v1.2", "v1.2.0;rm", "--all", "v1.2.0^{}", "v1.2.0-x", "v1.2.0\n", ""):
            with self.subTest(tag):
                github = self.fake()
                self.refused("is no release tag", github, tag=tag)
                self.assertEqual([], github.started)
        self.refused("There is no tag v9.9.9", self.fake(), tag="v9.9.9")

    def test_a_commit_that_cannot_become_this_release(self):
        for reason, text in {"version.php has the release 1.2.1": version(release="1.2.1"),
                             "MATURITY_ALPHA": version(maturity="MATURITY_ALPHA"),
                             "is of 20270102": version(build="2027010100")}.items():
            with self.subTest(reason):
                self.commit = self.tagged(TAG, text)
                github = self.fake()
                self.refused(reason, github)
                self.assertEqual([], github.started, "known before an hour of checks")
        self.commit = self.tagged(TAG, version(), orchestrator=False)
        self.refused("older than this way", self.fake())

    def test_a_preview_need_not_be_stable(self):
        commit = self.tagged("v1.2.0-RC1", version(release="1.2.0-RC1", maturity="MATURITY_RC"))
        self.assertEqual("MATURITY_RC", release_orchestrator.facts(self.folder, commit, "v1.2.0-RC1")["maturity"])

    def test_mod_vimipad_comes_first(self):
        github = self.fake()
        github.core_release = None
        self.refused("no release of mod_vimipad yet", github)
        github = self.fake()
        github.core_version = version(build="2026122800")
        self.refused("needs mod_vimipad 2027010200, but v1.2.0 has 2026122800", github)
        self.assertEqual([], github.started)

    def test_a_named_mod_vimipad(self):
        github = self.fake()
        self.assertEqual(0, self.start(github, CORE_REF="v1.2.9")[0])
        self.assertEqual({"vimipad_ref": "v1.2.9"}, github.started[0][2])

    def test_usage(self):
        with contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(2, release_orchestrator.main([]))


class CallsTest(unittest.TestCase):
    """What is said to the gh command line client, with one that only writes it down."""

    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.folder = pathlib.Path(folder.name)
        path = mock.patch.dict(os.environ, {"PATH": f"{folder.name}:{os.environ['PATH']}"})
        path.start()
        self.addCleanup(path.stop)
        self.github = release_orchestrator.GitHub(sleep=lambda seconds: None)

    def gh(self, script):
        """The stand-in."""
        file = self.folder / "gh"
        file.write_text(f'#!/bin/bash\nprintf "%s\\n" "$*" >> "{self.folder}/calls"\n{script}\n')
        file.chmod(file.stat().st_mode | stat.S_IXUSR)

    def calls(self):
        """Its notes."""
        return (self.folder / "calls").read_text().splitlines()

    def test_start(self):
        self.gh("")
        self.github.start(REPO, "ci.yml", TAG, {"vimipad_ref": "v1.2.0"})
        self.assertEqual(["api -X POST -f ref=refs/tags/v1.2.0 -f inputs[vimipad_ref]=v1.2.0 "
                          "repos/owner/plugin/actions/workflows/ci.yml/dispatches"], self.calls())

    def test_a_start_is_not_repeated(self):
        self.gh('echo "HTTP 502" >&2; exit 1')
        with self.assertRaisesRegex(release_orchestrator.Stop, "did not answer"):
            self.github.start(REPO, "ci.yml", TAG, {})
        self.assertEqual(1, len(self.calls()))

    def test_reading_is_repeated(self):
        self.gh(f'[ "$(wc -l < "{self.folder}/calls")" -lt 3 ] && {{ echo "HTTP 502" >&2; exit 1; }}; echo "{{\\"a\\": 1}}"')
        self.assertEqual({"a": 1}, self.github.one("x"))
        self.assertEqual(3, len(self.calls()))

    def test_what_is_not_there(self):
        self.gh('echo "gh: Not Found (HTTP 404)" >&2; exit 1')
        self.assertIsNone(self.github.one("x"))
        with self.assertRaisesRegex(release_orchestrator.Stop, "does not know"):
            self.github.pages("x")
        with self.assertRaisesRegex(release_orchestrator.Stop, "default branch"):
            self.github.start(REPO, "ci.yml", TAG, {})


if __name__ == "__main__":
    unittest.main()
