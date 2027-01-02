Contributing
============

Please open an issue before a larger change. Pull requests go to the `development` branch. `main`
holds released states only. By contributing you agree that your work is published under the GNU GPL
v3 or later. Please be kind to each other, see CODE_OF_CONDUCT.md. Who decides what is in GOVERNANCE.md.

Where a contribution comes from
-------------------------------

Every commit has to be signed off: `git commit -s` adds a line with your name and address. With it you
declare what the Developer Certificate of Origin 1.1 says (https://developercertificate.org/): that you
wrote the change or may pass it on under the licence of this plugin. A pull request without these lines
is not merged. `git rebase --signoff` adds them afterwards.

Checks before a pull request
----------------------------

Install the plugin in a Moodle site at `mod/vimipad` (from Moodle 5.1 on below `public/`). How to
set up a whole test environment is described in
docs/dev/moodle-test-environment-setup.md. Then:

| Check | How |
|---|---|
| PHP syntax, coding style, PHPDoc | moodle-plugin-ci phplint, phpcs --max-warnings 0, phpdoc --max-warnings 0 |
| Structure, database, upgrade steps | moodle-plugin-ci validate, savepoints |
| Templates, JavaScript, styles, Gherkin | moodle-plugin-ci mustache, grunt --max-lint-warnings 0 |
| JavaScript unit tests | npm run typecheck, npm test (js/tests), npm run build (writes amd/build/editor_lazy.min.js) |
| PHP unit tests | moodle-plugin-ci phpunit |
| Behat | moodle-plugin-ci behat --profile chrome |
| Browser stories, accessibility | tests/playwright/README.md |
| Static analysis | .github/phpstan/README.md |
| PHP versions | phpcs --standard=PHPCompatibility --runtime-set testVersion 8.2-8.4 |
| Security patterns | semgrep --config .github/semgrep/moodle.yaml, and its test: semgrep --test --config … moodle.php |
| Load | tests/load/README.md |
| Workflows | actionlint, zizmor, python3 -m unittest discover -s .github/scripts |

A skipped test is not a passed test. New functionality comes with automated tests, and a bug fix with a
test that fails without the fix. Every delivered build has a higher number in version.php, and an entry
in CHANGELOG.md.

Dependencies
------------

The plugin ships React as part of its editor bundle; thirdpartylibs.xml names version and licence. It uses
no other library at runtime.

Packages for building and testing are listed in package.json and pinned in package-lock.json, GitHub actions
by the hash of a commit. A new one is added only if Moodle or the language cannot do it, if it is maintained
and has a licence that fits the GPL. Dependabot proposes updates every week. `npm audit` runs with every
change and once a week; a known vulnerability is fixed, or named with the reason in
`.github/audit-exceptions.json`.

What the pipelines do
---------------------

| Workflow | Runs on | Purpose |
|---|---|---|
| moodle-ci.yml | development and pull requests to it | quick feedback on all supported Moodle versions |
| moodle-release.yml | main and pull requests to it | qualifies the state that may be released |
| playwright.yml | by hand, and for a release | user stories in a real browser, on Moodle 4.5 and 5.3 |
| load.yml | by hand, and for a release | load test with JMeter on a site of its own |
| security.yml | changes and weekly | npm audit, workflow checks, Semgrep, PHPCompatibility, CodeQL, Scorecard (main only) |
| release-artefact.yml | version tags, by hand | builds, checks and publishes the release ZIP |
| release-orchestrator.yml | by hand, with a tag | does all of this for a release, see below |

PHP 8.1 and older are not tested. A tagged release needs every check listed in
`.github/release-requirements.json`, successful and on the very commit that is packed. A missing,
skipped or neutral check stops it. A ZIP built by hand, without a tag, is a trial and not a release.

Making a release
----------------

1. In version.php set the release, `MATURITY_STABLE` and a build of the day of the commit. Merge to main.
2. Set the tag, `v` and the release, on that commit.
3. Actions, **Release orchestrator**, Run workflow, give the tag.

The orchestrator first looks at what would stop the release later, such as a tag that does not fit
version.php. Then it takes care of moodle-release.yml, playwright.yml, security.yml and load.yml on the commit of the
tag: a run that is green and complete is used again, a running one is awaited, everything else is started.
If release_guard.py agrees, it starts release-artefact.yml. In the end it downloads the ZIP, its signature, the
bill of materials (CycloneDX) and the checksums, and compares the checksums and the bill with the ZIP and the
commit. Expect up to an hour, or some ten minutes if all runs are there. The page of the run lists every check
with its result, commit and address.

If it says "Not released", it names the reason, and nothing was built unless it names release-artefact.yml.
Follow the address, mend the cause and start it again. Green runs are kept. After a change to the code the tag
belongs to the old commit and has to be set anew. Files that are already published are never replaced: if they
do not fit, delete the release, keep the tag and start again.

The push of the tag starts release-artefact.yml as well. If the checks are not there yet, that run is red. This
is expected, and the orchestrator does not mind. What people have to try, such as the screen reader, is not part
of this and stays to be done.

Coverage
--------

Coverage is measured on Moodle 4.5 with PHP 8.3, for PHP and JavaScript apart and for lines and
branches apart, and kept as an artefact of the run. `.github/scripts/coverage.sh` measures PHP: lines
as PHPUnit counts them, for the code a test names in `@covers`, and branches as Xdebug counts them, for
all code a test runs. Files without any test count as well. Pages such as view.php have figures of their
own; `tests/pages_test.php` runs them. `.github/scripts/page_coverage.php` measures in addition what
browser tests run of them. `critical` in `.github/coverage.json` names the code that decides about access and
stored data; it has figures of its own, too.

`.github/scripts/coverage_check.py` reads the reports. A missing or empty report, one from another
commit, and one that leaves out a file of the plugin are errors. The maintainer has set the floors in
`.github/coverage.json`: no figure below 90 %, those for changed lines included. A build below a floor
fails. Raise a floor when the coverage has grown, never lower one to get a build through.

Every floor needs a figure, and all code needs a floor. If there is nothing to count, take the floor
away and give the reason in `notapplicable`. That is an error again as soon as there is something to
count. Parts without a changed line need nothing for `changed-lines`.

`.github/scripts/suites.py` lists the test suites of the plugin and checks after a run that every test
file has run. Moodle gives every subplugin a suite of its own.

PHPUnit 11, which Moodle 5.x uses, reports `@covers` and `@dataProvider` as deprecated. They stay as
long as Moodle 4.5 is supported: its PHPUnit 9 does not know the attributes that replace them. There are
no other deprecations, and new ones have to be looked into.

The upload to Coveralls starts once the maintainer has registered the repository there and set the
variable `COVERALLS_ENABLED` to `true`.
