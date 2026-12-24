Contributing
============

Please open an issue before a larger change. Pull requests go to the `development` branch. `main`
holds released states only. By contributing you agree that your work is published under the GNU GPL
v3 or later.

Checks before a pull request
----------------------------

Install the plugin in a Moodle site at `mod/vimipad` (from Moodle 5.1 on below `public/`). Then:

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

A skipped test is not a passed test. A bug fix comes with a test that fails without the fix. Every
delivered build has a higher number in version.php, and an entry in CHANGELOG.md.

What the pipelines do
---------------------

| Workflow | Runs on | Purpose |
|---|---|---|
| moodle-ci.yml | development and pull requests to it | quick feedback on all supported Moodle versions |
| moodle-release.yml | main and pull requests to it | qualifies the state that may be released |
| playwright.yml | development, main, weekly, by hand | user stories in a real browser, on Moodle 4.5 and 5.3 |
| security.yml | changes and weekly | npm audit, workflow checks, Semgrep, PHPCompatibility, CodeQL, Scorecard (main only) |
| release-artefact.yml | version tags, by hand | builds, checks and publishes the release ZIP |

PHP 8.1 and older are not tested. A tagged release needs every check listed in
`.github/release-requirements.json`, successful and on the very commit that is packed. A missing,
skipped or neutral check stops it. A ZIP built by hand, without a tag, is a trial and not a release.

Coverage
--------

Coverage is measured on Moodle 4.5 with PHP 8.3, for PHP and JavaScript apart and for lines and
branches apart, and kept as an artefact of the run. `.github/scripts/coverage.sh` measures PHP: lines
as PHPUnit counts them, for the code a test names in `@covers`, and branches as Xdebug counts them, for
all code a test runs. Files without any test count as well. Pages such as view.php have figures of their
own: unit tests cannot run them, so they stay at zero. `.github/scripts/page_coverage.php` measures them
while browser tests run. `critical` in `.github/coverage.json` names the code that decides about access and
stored data; it has figures of its own, too.

`.github/scripts/coverage_check.py` reads the reports. A missing or empty report, one from another
commit, and one that leaves out a file of the plugin are errors. The floors in `.github/coverage.json`
are what the last build reached. They only warn while `confirmed` is `false`; setting it to `true` is up
to the maintainer. Raise a floor when the coverage has grown, never lower one to get a build through.

The upload to Coveralls starts once the maintainer has registered the repository there and set the
variable `COVERALLS_ENABLED` to `true`.
