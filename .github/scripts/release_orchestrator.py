#!/usr/bin/env python3
"""Bring one release tag from "set" to "published", or say what is in the way.

    release_orchestrator.py REPOSITORY TAG

1. The tag is checked and resolved to one commit. Everything below is about that commit.
2. What would stop the release later is looked at first, as the checks take most of an hour: the tag against
   version.php, and for the plugins that need mod_vimipad whether a release of it is new enough.
3. For every workflow in release-requirements.json of that commit a run that fits is used again. A run that is
   still going is waited for. What is missing, or did not succeed, is started on the tag.
4. release_guard.py decides, as it does in release-artefact.yml. Without its yes nothing is built.
5. release-artefact.yml builds, installs, signs and publishes the package. It asks release_guard.py again.
6. The published files are downloaded and compared: checksums, and a bill of materials that names this commit.

Starting it again is harmless. Green runs are used again, and a complete release is left as it is. Files that
were published from another commit, or only in part, are never replaced: that is for a person to decide.

Needs the gh command line client with leave to start workflows. Returns 0 only for a published, complete release.
"""

import base64
import json
import os
import pathlib
import re
import subprocess
import sys
import tempfile
import time

import release_guard
import release_sbom

TAG = re.compile(r"v\d+\.\d+\.\d+(-(alpha|beta|RC|dev)[0-9A-Za-z.]*)?")
ARTEFACT = "release-artefact.yml"
STABLE = "MATURITY_STABLE"


class Stop(Exception):
    """A reason not to release."""


class GitHub:
    """The answers of GitHub, through the gh command line client."""

    def __init__(self, sleep=time.sleep):
        self.sleep = sleep

    def call(self, *arguments, again=3):
        """One call. Reading is tried again, as a run of an hour meets a hiccup now and then."""
        while True:
            run = subprocess.run(["gh", "api", *arguments], capture_output=True, text=True)
            if run.returncode == 0:
                return run.stdout
            if "HTTP 404" in run.stderr:
                return None
            if not again:
                raise Stop(f"GitHub did not answer {arguments[-1]}: {run.stderr.strip()[:300]}")
            again -= 1
            self.sleep(20)

    def pages(self, path):
        """Every page of a list."""
        answer = self.call("--paginate", "--slurp", path)
        if answer is None:
            raise Stop(f"GitHub does not know {path}.")
        return json.loads(answer)

    def one(self, path):
        """One object, or None if there is none."""
        answer = self.call(path)
        return None if answer is None else json.loads(answer)

    def start(self, repository, workflow, tag, inputs):
        """Start a workflow on a tag. Never tried twice, or it might run twice."""
        fields = [part for name, value in inputs.items() for part in ("-f", f"inputs[{name}]={value}")]
        path = f"repos/{repository}/actions/workflows/{workflow}/dispatches"
        if self.call("-X", "POST", "-f", f"ref=refs/tags/{tag}", *fields, path, again=0) is None:
            raise Stop(f"{workflow} could not be started. It has to be on the default branch, with workflow_dispatch.")

    def download(self, repository, asset, path):
        """Save one file of a release."""
        with open(path, "wb") as handle:
            subprocess.run(["gh", "api", "-H", "Accept: application/octet-stream",
                            f"repos/{repository}/releases/assets/{asset}"], check=True, stdout=handle)


def git(folder, *arguments):
    """The output of git, or a reason to stop."""
    run = subprocess.run(["git", "-C", str(folder), *arguments], capture_output=True, text=True)
    if run.returncode:
        raise Stop(f"git {arguments[0]}: {run.stderr.strip() or 'nothing found'}")
    return run.stdout


def resolve(folder, tag):
    """The commit of a tag. An annotated tag leads to its commit."""
    if not TAG.fullmatch(tag):
        raise Stop(f"{tag!r} is no release tag. Expected is for example v1.2.0 or v1.2.0-RC1.")
    try:
        return git(folder, "rev-parse", "--verify", "--quiet", f"refs/tags/{tag}^{{commit}}").strip()
    except Stop:
        raise Stop(f"There is no tag {tag}.") from None


def facts(folder, commit, tag):
    """What the tagged commit says about itself, and whether it can become this release."""
    version = release_sbom.declared(git(folder, "show", f"{commit}:version.php"))
    if tag != f"v{version['release']}":
        raise Stop(f"The tag is {tag}, but version.php has the release {version['release']}.")
    if "-" not in tag and version["maturity"] != STABLE:
        raise Stop(f"{tag} is no preview, but version.php has {version['maturity']} and not {STABLE}.")
    date = git(folder, "log", "-1", "--format=%cd", "--date=format:%Y%m%d", commit).strip()
    if version["version"][:8] != date:
        raise Stop(f"version.php has the build {version['version']}, but the tagged commit is of {date}.")
    if not git(folder, "ls-tree", "--name-only", commit, ".github/workflows/release-orchestrator.yml"):
        raise Stop(f"{tag} is older than this way to release. Its files cannot be checked.")
    version["requirements"] = json.loads(git(folder, "show", f"{commit}:.github/release-requirements.json"))
    return version


class Release:
    """One tag on its way."""

    def __init__(self, github, repository, tag, commit, version, core=None, sleep=time.sleep, clock=time.monotonic):
        self.github, self.repository, self.tag, self.commit = github, repository, tag, commit
        self.version, self.core, self.sleep, self.clock = version, core, sleep, clock
        self.requirements = version["requirements"]
        self.rows = []

    def runs(self, workflow):
        """The runs of a workflow on this commit, oldest first."""
        path = f"repos/{self.repository}/actions/workflows/{workflow}/runs?head_sha={self.commit}&per_page=100"
        runs = release_guard.collect(self.github.pages(path), "workflow_runs")
        return sorted((run for run in runs if run["head_sha"] == self.commit),
                      key=lambda run: (run["run_number"], run["run_attempt"]))

    def uses_core(self, workflow):
        """Whether the workflow was made with mod_vimipad."""
        return bool(self.core) and workflow not in self.requirements.get("without_core", [])

    def fits(self, workflow):
        """Whether the latest run is all that the release asks of this workflow."""
        problems, _, number = release_guard.check_workflow(
            self.github.pages, self.repository, self.commit, workflow, self.requirements["workflows"][workflow])
        if problems or not self.uses_core(workflow):
            return not problems
        path = f"repos/{self.repository}/actions/runs/{number}/artifacts?per_page=100"
        names = {item["name"] for item in release_guard.collect(self.github.pages(path), "artifacts")}
        return f"vimipad-core-{self.core['commit']}" in names

    def begin(self, workflow, inputs, patience=300):
        """Start a workflow on the tag and find its run."""
        before = {run["id"] for run in self.runs(workflow)}
        self.github.start(self.repository, workflow, self.tag, inputs)
        end = self.clock() + patience
        while self.clock() < end:
            self.sleep(10)
            new = [run for run in self.runs(workflow) if run["id"] not in before and run["event"] == "workflow_dispatch"]
            if new:
                return new[-1]["id"]
        raise Stop(f"{workflow} was started, but no run on {self.commit} appeared. Was the tag moved?")

    def wait(self, numbers, patience):
        """Wait until the runs are over."""
        end = self.clock() + patience
        while True:
            runs = [self.github.one(f"repos/{self.repository}/actions/runs/{number}") for number in numbers]
            if all(run and run["status"] == "completed" for run in runs):
                return runs
            if self.clock() >= end:
                raise Stop("Not finished in time: " + ", ".join(
                    run["html_url"] for run in runs if run and run["status"] != "completed"))
            self.sleep(30)

    def check(self, patience=4 * 3600):
        """Use, await or start every required workflow, then let the guard decide."""
        how = {}
        try:
            # The second round is for runs that were already going, and then turned out to be red, to lack a job, or
            # to have been made with another mod_vimipad. What was started here is not started again.
            for _ in range(2):
                pending = []
                for workflow in self.requirements["workflows"]:
                    runs = self.runs(workflow)
                    if runs and runs[-1]["status"] != "completed":
                        how.setdefault(workflow, "was running")
                        pending.append(runs[-1]["id"])
                    elif self.fits(workflow):
                        how.setdefault(workflow, "used again")
                    elif how.get(workflow) != "started":
                        how[workflow] = "started"
                        pending.append(self.begin(workflow, {"vimipad_ref": self.core["ref"]} if self.uses_core(workflow) else {}))
                if not pending:
                    break
                self.wait(pending, patience)
        finally:
            self.rows = [(workflow, (self.runs(workflow) or [None])[-1], how.get(workflow, "not reached"))
                         for workflow in self.requirements["workflows"]]
        problems, _, core = release_guard.evaluate(self.github.pages, self.repository, self.commit, self.requirements)
        if not problems and self.core and core["commit"] != self.core["commit"]:
            problems = [f"the runs used mod_vimipad {core['commit']}, not {self.core['commit']}"]
        if problems:
            raise Stop("Nothing was built, as the commit is not qualified:\n- " + "\n- ".join(problems))

    def names(self):
        """The files of a complete release."""
        package = f"moodle-{self.version['component']}-{self.version['release']}-{self.version['version']}"
        return [package + end for end in (".zip", ".zip.sha256", ".zip.sigstore.json", ".cdx.json", ".cdx.json.sha256")]

    def published(self):
        """The files of the release if it is complete, None if there are none yet. Anything else is a reason to stop."""
        release = self.github.one(f"repos/{self.repository}/releases/tags/{self.tag}")
        if not release or not release["assets"]:
            return None
        assets = {asset["name"]: asset for asset in release["assets"]}
        advice = f"Look at {release['html_url']}. If it is to be made anew, delete the release, keep the tag, and start again."
        missing = [name for name in self.names() if name not in assets]
        if missing:
            raise Stop(f"The release has files, but not {', '.join(missing)}. {advice}")
        with tempfile.TemporaryDirectory() as folder:
            paths = {name: os.path.join(folder, name) for name in self.names()}
            for name, path in paths.items():
                self.github.download(self.repository, assets[name]["id"], path)
            archive, checksum, _, bill, billsum = self.names()
            try:
                release_sbom.compare_checksum(paths[archive], paths[checksum])
                release_sbom.compare_checksum(paths[bill], paths[billsum])
                release_sbom.validate(paths[archive], paths[bill], self.commit, self.tag)
            except (release_sbom.Refused, OSError, ValueError, KeyError) as error:
                raise Stop(f"The published files do not fit {self.commit}: {error}. {advice}") from None
        return [assets[name] for name in self.names()]

    def publish(self, patience=45 * 60):
        """Let release-artefact.yml do its work, once."""
        # The push of the tag starts it as well. If that one is still at it, two would be in each other's way.
        going = [run["id"] for run in self.runs(ARTEFACT) if run["head_branch"] == self.tag and run["status"] != "completed"]
        if going:
            self.wait(going, patience)
            self.rows.append((ARTEFACT, self.runs(ARTEFACT)[-1], "was running"))
        assets = self.published()
        if assets:
            return assets
        now = self.github.one(f"repos/{self.repository}/commits/tags/{self.tag}")
        if not now or now["sha"] != self.commit:
            raise Stop(f"The tag was moved meanwhile, to {now['sha'] if now else 'nowhere'}. Nothing was built.")
        run = self.wait([self.begin(ARTEFACT, {})], patience)[0]
        self.rows = [row for row in self.rows if row[0] != ARTEFACT] + [(ARTEFACT, run, "started")]
        if run["conclusion"] != "success" or run["head_sha"] != self.commit:
            raise Stop(f"{ARTEFACT} ended with {run['conclusion']}: {run['html_url']}")
        assets = self.published()
        if not assets:
            raise Stop(f"{ARTEFACT} was successful, but the release {self.tag} has no files.")
        return assets


def find_core(github, version, ref):
    """The mod_vimipad release to test with: the one named, or else the latest. None if this plugin needs none."""
    repository = version["requirements"].get("core_repository")
    if not repository:
        return None
    if not ref:
        latest = github.one(f"repos/{repository}/releases/latest")
        if not latest:
            raise Stop("There is no release of mod_vimipad yet. It has to be released first.")
        ref = latest["tag_name"]
    commit = github.one(f"repos/{repository}/commits/{ref}")
    if not commit:
        raise Stop(f"mod_vimipad has no {ref}.")
    answer = github.one(f"repos/{repository}/contents/version.php?ref={commit['sha']}")
    have = release_sbom.declared(base64.b64decode(answer["content"]).decode("utf-8"))["version"]
    needed = version["dependencies"]["mod_vimipad"]
    if int(have) < int(needed):
        raise Stop(f"This plugin needs mod_vimipad {needed}, but {ref} has {have}. Release mod_vimipad first.")
    return {"ref": ref, "commit": commit["sha"]}


def report(lines):
    """Say it in the log and on the page of the run."""
    text = "\n".join(lines)
    print(text)
    if os.environ.get("GITHUB_STEP_SUMMARY"):
        with open(os.environ["GITHUB_STEP_SUMMARY"], "a", encoding="utf-8") as handle:
            handle.write(text + "\n")


def table(release):
    """The state of every run, with its commit and its address."""
    lines = ["", "| Check | Result | Commit | Run |", "|---|---|---|---|"]
    for workflow, run, how in release.rows:
        if run:
            result, commit, address = run["conclusion"] or run["status"], run["head_sha"][:10], run["html_url"]
        else:
            result, commit, address = "no run on this commit", "", ""
        lines.append(f"| {workflow} | {result} ({how}) | {commit} | {address} |")
    return lines + [""]


def main(arguments, github=None, folder=None, **times):
    """Run the whole way for the command line."""
    if len(arguments) != 2:
        print(__doc__)
        return 2
    repository, tag = arguments
    github = github or GitHub()
    folder = folder or pathlib.Path(__file__).resolve().parents[2]
    release = None
    lines = [f"## Release {tag}", ""]
    try:
        commit = resolve(folder, tag)
        lines.append(f"Tag `{tag}` is commit `{commit}`.")
        print(lines[-1], flush=True)
        version = facts(folder, commit, tag)
        release = Release(github, repository, tag, commit, version, **times)
        assets = release.published()
        if assets:
            lines += ["", "**Already published from this commit, and complete.** Nothing was started."]
        else:
            release.core = find_core(github, version, os.environ.get("CORE_REF"))
            if release.core:
                lines.append(f"Tested with mod_vimipad `{release.core['ref']}`, commit `{release.core['commit']}`.")
            release.check()
            assets = release.publish()
            lines += table(release) + ["**Published, and the files were checked.**"]
        report(lines + [""] + [f"- [{asset['name']}]({asset['browser_download_url']})" for asset in assets])
        return 0
    except (Stop, subprocess.CalledProcessError, KeyError, ValueError) as error:
        reason = str(error) if isinstance(error, Stop) else f"{type(error).__name__}: {error}"
        report(lines + (table(release) if release and release.rows else [""]) + [f"**Not released.** {reason}"])
        print("::error::" + reason.replace("%", "%25").replace("\n", "%0A"))
        return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
