#!/usr/bin/env python3
"""Decide whether a commit may be released.

A release must rest on named checks of exactly the commit that is archived. This
script asks GitHub for the latest run of every required workflow on that commit
and compares its jobs with the list in release-requirements.json. A job that is
missing, still running, failed, cancelled, skipped or neutral is not a pass, and
neither is any other green check the list does not mention.

Plugins that depend on mod_vimipad also have to show which commit of it they were
tested with: every required run leaves an artifact named vimipad-core-<sha>. All of
them must name the same commit, and that commit must carry a release tag in the
mod_vimipad repository, or the tested combination could not be installed. Workflows
that do not use mod_vimipad at all are listed under "without_core".

A rehearsal asks the same questions before any tag exists. It accepts a mod_vimipad
commit without a tag, and says so. It never leads to a release.

Usage: release_guard.py REPOSITORY COMMIT REQUIREMENTS [--rehearsal] [--output FILE]

Needs the gh command line client with read access to actions. Prints the evidence
and returns 0, or prints every reason against a release and returns 1.
"""

import json
import re
import subprocess
import sys

CORE_ARTIFACT = re.compile(r"^vimipad-core-([0-9a-f]{40})$")
RELEASE_TAG = re.compile(r"^v\d+\.\d+\.\d+")


def gh_pages(path):
    """Fetch every page of a GitHub API list and return the pages."""
    output = subprocess.run(
        ["gh", "api", "--paginate", "--slurp", path], check=True, capture_output=True, text=True
    ).stdout
    return json.loads(output)


def collect(pages, key):
    """Join one list that is spread over several pages."""
    return [item for page in pages for item in (page[key] if key else page)]


def check_workflow(fetch, repository, commit, workflow, required):
    """Compare the latest run of one workflow with its required jobs.

    Returns the problems, the evidence lines and the run id.
    """
    path = f"repos/{repository}/actions/workflows/{workflow}/runs?head_sha={commit}&per_page=100"
    runs = [run for run in collect(fetch(path), "workflow_runs") if run["head_sha"] == commit]
    if not runs:
        return [f"{workflow}: no run on commit {commit}"], [], None

    # The latest run counts. An older green one does not outweigh a later failure.
    run = max(runs, key=lambda item: (item["run_number"], item["run_attempt"]))
    problems = []
    if run["status"] != "completed" or run["conclusion"] != "success":
        problems.append(f"{workflow}: run {run['id']} is {run['status']}/{run['conclusion']}")

    jobs = collect(fetch(f"repos/{repository}/actions/runs/{run['id']}/jobs?filter=latest&per_page=100"), "jobs")
    by_name = {}
    for job in jobs:
        by_name.setdefault(job["name"], []).append(job)
    evidence = []
    for name in required:
        found = by_name.get(name, [])
        if len(found) != 1:
            problems.append(f"{workflow}: required job '{name}' found {len(found)} times in run {run['id']}")
            continue
        job = found[0]
        if job["head_sha"] != commit:
            problems.append(f"{workflow}: job '{name}' belongs to commit {job['head_sha']}")
        elif job["status"] != "completed" or job["conclusion"] != "success":
            problems.append(f"{workflow}: job '{name}' is {job['status']}/{job['conclusion']}")
        else:
            evidence.append(f"{workflow} run {run['id']} job {job['id']}: {name}")
    return problems, evidence, run["id"]


def check_core(fetch, repository, core_repository, run_ids, rehearsal=False):
    """Find the one mod_vimipad commit all required runs were made with."""
    problems = []
    seen = {}
    for workflow, run_id in run_ids.items():
        artifacts = collect(fetch(f"repos/{repository}/actions/runs/{run_id}/artifacts?per_page=100"), "artifacts")
        commits = {match.group(1) for item in artifacts if (match := CORE_ARTIFACT.match(item["name"]))}
        if len(commits) != 1:
            problems.append(f"{workflow}: run {run_id} names {len(commits)} mod_vimipad commits, expected one")
        else:
            seen[workflow] = commits.pop()
    if len(set(seen.values())) > 1:
        listing = ", ".join(f"{workflow}={commit}" for workflow, commit in sorted(seen.items()))
        problems.append(f"the runs used different mod_vimipad commits: {listing}")
    if problems or not seen:
        return problems or ["no run names a mod_vimipad commit"], None

    commit = next(iter(seen.values()))
    tags = collect(fetch(f"repos/{core_repository}/tags?per_page=100"), None)
    names = [tag["name"] for tag in tags if tag["commit"]["sha"] == commit and RELEASE_TAG.match(tag["name"])]
    if not names and rehearsal:
        return [], {"commit": commit, "tag": "(no release tag yet, needed for a release)"}
    if not names:
        return [f"mod_vimipad commit {commit} carries no release tag in {core_repository}"], None
    return [], {"commit": commit, "tag": sorted(names)[-1]}


def evaluate(fetch, repository, commit, requirements, rehearsal=False):
    """Check everything and return problems, evidence and the core commit."""
    if not re.fullmatch(r"[0-9a-f]{40}", commit):
        return [f"'{commit}' is not a full commit id"], [], None
    if not requirements.get("workflows") or not all(requirements["workflows"].values()):
        return ["the list of required jobs is empty"], [], None

    problems, evidence, run_ids = [], [], {}
    for workflow, required in requirements["workflows"].items():
        found, lines, run_id = check_workflow(fetch, repository, commit, workflow, required)
        problems += found
        evidence += lines
        if run_id is not None:
            run_ids[workflow] = run_id

    core = None
    if requirements.get("core_repository"):
        using_core = {name: number for name, number in run_ids.items() if name not in requirements.get("without_core", [])}
        found, core = check_core(fetch, repository, requirements["core_repository"], using_core, rehearsal)
        problems += found
        if core:
            evidence.append(f"mod_vimipad {core['tag']} = {core['commit']}")
    return problems, evidence, core


def main(arguments, fetch=gh_pages):
    """Run the check for the command line."""
    output = None
    rehearsal = "--rehearsal" in arguments
    arguments = [argument for argument in arguments if argument != "--rehearsal"]
    if "--output" in arguments:
        position = arguments.index("--output")
        output = arguments[position + 1]
        arguments = arguments[:position] + arguments[position + 2:]
    if len(arguments) != 3:
        print(__doc__)
        return 2
    repository, commit, path = arguments
    with open(path, encoding="utf-8") as handle:
        requirements = json.load(handle)

    problems, evidence, core = evaluate(fetch, repository, commit, requirements, rehearsal)
    for line in evidence:
        print(f"  ok   {line}")
    for line in problems:
        print(f"  FAIL {line}")
    if problems:
        print(f"Commit {commit} is not qualified for a release.")
        return 1
    if output and core:
        with open(output, "a", encoding="utf-8") as handle:
            handle.write(f"core={core['commit']}\n")
    if rehearsal:
        print(f"Rehearsal: commit {commit} has passed every required check. Nothing is released.")
    else:
        print(f"Commit {commit} is qualified for a release.")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
