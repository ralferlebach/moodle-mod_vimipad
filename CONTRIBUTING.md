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
| Workflows | actionlint, zizmor, python3 -m unittest discover -s .github/scripts |

A skipped test is not a passed test. A bug fix comes with a test that fails without the fix. Every
delivered build has a higher number in version.php, and an entry in CHANGELOG.md.

What the pipelines do
---------------------

| Workflow | Runs on | Purpose |
|---|---|---|
| moodle-ci.yml | development and pull requests to it | quick feedback on all supported Moodle versions |
| moodle-release.yml | main and pull requests to it | qualifies the state that may be released |
| playwright.yml | main, weekly, by hand | user stories in a real browser |
| security.yml | changes and weekly | npm audit, workflow checks, CodeQL, Scorecard |
| release-artefact.yml | version tags, by hand | builds, checks and publishes the release ZIP |

PHP 8.1 and older are not tested. A tagged release needs every check listed in
`.github/release-requirements.json`, successful and on the very commit that is packed. A missing,
skipped or neutral check stops it. A ZIP built by hand, without a tag, is a trial and not a release.

Coverage
--------

Coverage is measured on Moodle 4.5 with PHP 8.3 and kept as an artefact of the run, separately for
PHP and JavaScript. `tests/coverage.php` lists what counts, files without any test included. PHP is
measured by lines. The upload to Coveralls starts once the maintainer has registered the repository
there and set the variable `COVERALLS_ENABLED` to `true`.
