#!/usr/bin/env python3
"""Probes for release_guard.py: one good candidate, and every way to fail."""

import contextlib
import copy
import io
import json
import os
import tempfile
import unittest

import release_guard

REPO = "owner/plugin"
CORE = "owner/core"
SHA = "a" * 40
CORE_SHA = "c" * 40
REQUIREMENTS = {
    "workflows": {"release.yml": ["Matrix 1", "Matrix 2"], "browser.yml": ["Stories"]},
    "core_repository": CORE,
}


def run(number, workflow_id, **changes):
    """A finished green run."""
    return {"id": workflow_id, "run_number": number, "run_attempt": 1, "head_sha": SHA,
            "status": "completed", "conclusion": "success", **changes}


def job(identifier, name, **changes):
    """A finished green job."""
    return {"id": identifier, "name": name, "head_sha": SHA, "status": "completed", "conclusion": "success", **changes}


GOOD = {
    "runs": {"release.yml": [run(5, 50)], "browser.yml": [run(3, 30)]},
    "jobs": {50: [job(1, "Matrix 1"), job(2, "Matrix 2"), job(3, "Extra")], 30: [job(4, "Stories")]},
    "artifacts": {50: ["report", f"vimipad-core-{CORE_SHA}"], 30: [f"vimipad-core-{CORE_SHA}"]},
    "tags": [{"name": "v1.1.0", "commit": {"sha": CORE_SHA}}, {"name": "v1.0.0", "commit": {"sha": "d" * 40}}],
}


class GuardTest(unittest.TestCase):
    """The decision for a set of answers from GitHub."""

    def decide(self, change=None, requirements=None, commit=SHA, rehearsal=False):
        """Evaluate the good candidate after changing something about it."""
        state = copy.deepcopy(GOOD)
        if change:
            change(state)

        def fetch(path):
            if "/workflows/" in path:
                name = path.split("/workflows/")[1].split("/")[0]
                return [{"workflow_runs": state["runs"].get(name, [])}]
            if "/jobs" in path:
                jobs = state["jobs"][int(path.split("/runs/")[1].split("/")[0])]
                # Two pages, as GitHub answers for a large matrix.
                return [{"jobs": jobs[:1]}, {"jobs": jobs[1:]}]
            if "/artifacts" in path:
                names = state["artifacts"][int(path.split("/runs/")[1].split("/")[0])]
                return [{"artifacts": [{"name": name} for name in names]}]
            return [state["tags"]]

        return release_guard.evaluate(fetch, REPO, commit, requirements or REQUIREMENTS, rehearsal)

    def refused(self, reason, change=None, **options):
        """Expect a refusal whose text names the reason."""
        problems, _, core = self.decide(change, **options)
        self.assertTrue(problems, "must be refused")
        self.assertIn(reason, "\n".join(problems))
        self.assertTrue(core is None or problems)

    def test_a_fully_qualified_candidate_passes(self):
        problems, evidence, core = self.decide()
        self.assertEqual([], problems)
        self.assertEqual({"commit": CORE_SHA, "tag": "v1.1.0"}, core)
        self.assertEqual(4, len(evidence))

    def test_a_missing_required_job(self):
        self.refused("'Matrix 2' found 0 times", lambda s: s["jobs"][50].pop(1))

    def test_a_job_that_did_not_succeed(self):
        for conclusion in ("skipped", "neutral", "failure", "cancelled", "timed_out", None):
            with self.subTest(conclusion):
                self.refused(f"'Stories' is completed/{conclusion}",
                             lambda s, c=conclusion: s["jobs"][30][0].update(conclusion=c))

    def test_a_job_that_is_still_running(self):
        self.refused("in_progress", lambda s: s["jobs"][50][0].update(status="in_progress", conclusion=None))

    def test_a_workflow_that_never_ran_here(self):
        self.refused("browser.yml: no run", lambda s: s["runs"].pop("browser.yml"))

    def test_a_run_of_another_commit(self):
        self.refused("release.yml: no run", lambda s: s["runs"]["release.yml"][0].update(head_sha="b" * 40))

    def test_a_job_of_another_commit(self):
        self.refused("belongs to commit", lambda s: s["jobs"][50][1].update(head_sha="b" * 40))

    def test_an_old_green_run_does_not_outweigh_a_later_failure(self):
        def later_failure(state):
            state["runs"]["release.yml"].append(run(6, 60, conclusion="failure"))
            state["jobs"][60] = [job(8, "Matrix 1", conclusion="failure"), job(9, "Matrix 2")]
            state["artifacts"][60] = state["artifacts"][50]
        self.refused("run 60 is completed/failure", later_failure)

    def test_runs_with_different_core_commits(self):
        self.refused("different mod_vimipad commits",
                     lambda s: s["artifacts"].update({30: ["vimipad-core-" + "e" * 40]}))

    def test_a_run_that_does_not_name_its_core_commit(self):
        self.refused("names 0 mod_vimipad commits", lambda s: s["artifacts"].update({30: ["report"]}))
        self.refused("names 0 mod_vimipad commits", lambda s: s["artifacts"].update({30: ["vimipad-core-main"]}))

    def test_a_core_commit_that_was_never_released(self):
        self.refused("carries no release tag", lambda s: s["tags"].pop(0))
        self.refused("carries no release tag", lambda s: s["tags"][0].update(name="playground"))

    def test_a_workflow_without_the_core(self):
        requirements = {**REQUIREMENTS, "without_core": ["browser.yml"]}

        def change(state):
            state["artifacts"][30] = []
        self.assertEqual([], self.decide(change, requirements)[0])
        # It still has to be green, and the others still have to name the commit.
        self.refused("'Stories' is completed/failure",
                     lambda s: s["jobs"][30][0].update(conclusion="failure"), requirements=requirements)
        self.refused("names 0 mod_vimipad commits", lambda s: s["artifacts"].update({50: []}), requirements=requirements)
        self.refused("no run names a mod_vimipad commit",
                     requirements={**REQUIREMENTS, "without_core": ["browser.yml", "release.yml"]})

    def test_a_rehearsal_forgives_the_missing_tag_and_nothing_else(self):
        problems, evidence, core = self.decide(lambda s: s["tags"].pop(0), rehearsal=True)
        self.assertEqual(([], CORE_SHA), (problems, core["commit"]))
        self.assertIn("no release tag yet", evidence[-1])
        self.refused("'Matrix 2' found 0 times", lambda s: s["jobs"][50].pop(1), rehearsal=True)
        self.refused("different mod_vimipad commits",
                     lambda s: s["artifacts"].update({30: ["vimipad-core-" + "e" * 40]}), rehearsal=True)

    def test_an_empty_list_or_a_short_commit(self):
        self.refused("list of required jobs is empty", requirements={"workflows": {}})
        self.refused("list of required jobs is empty", requirements={"workflows": {"release.yml": []}})
        self.refused("not a full commit id", commit="main")

    def test_a_plugin_without_dependency_needs_no_core(self):
        problems, _, core = self.decide(requirements={"workflows": REQUIREMENTS["workflows"]})
        self.assertEqual(([], None), (problems, core))

    def test_exit_codes_and_output_file(self):
        with tempfile.TemporaryDirectory() as folder, contextlib.redirect_stdout(io.StringIO()):
            path, output = os.path.join(folder, "r.json"), os.path.join(folder, "out")
            with open(path, "w", encoding="utf-8") as handle:
                json.dump({"workflows": {"release.yml": ["Matrix 1"]}, "core_repository": CORE}, handle)

            def fetch(url):
                if "/workflows/" in url:
                    return [{"workflow_runs": GOOD["runs"]["release.yml"]}]
                if "/jobs" in url:
                    return [{"jobs": GOOD["jobs"][50]}]
                if "/artifacts" in url:
                    return [{"artifacts": [{"name": f"vimipad-core-{CORE_SHA}"}]}]
                return [GOOD["tags"]]

            self.assertEqual(0, release_guard.main([REPO, SHA, path, "--output", output], fetch))
            with open(output, encoding="utf-8") as handle:
                self.assertEqual(f"core={CORE_SHA}\n", handle.read())
            self.assertEqual(1, release_guard.main([REPO, "b" * 40, path], fetch))
            self.assertEqual(0, release_guard.main([REPO, SHA, path, "--rehearsal"], fetch))
            self.assertEqual(2, release_guard.main([], fetch))


if __name__ == "__main__":
    unittest.main()
