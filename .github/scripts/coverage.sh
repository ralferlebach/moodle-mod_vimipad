#!/bin/bash
# Lines and branches of one plugin, measured with Xdebug in two runs.
#
#     cd <moodle> && bash mod/vimipad/.github/scripts/coverage.sh mod/vimipad /tmp/out
#
# Moodle has to be set up for PHPUnit. Writes coverage.xml (Clover), branches.json and
# coverage-meta.json. The report covers this plugin only, with all its files. Xdebug
# that is not loaded by default goes in with XDEBUG_SO=xdebug.so.
set -euo pipefail

plugin=${1:?Folder of the plugin, from the Moodle folder}
mkdir -p "${2:?Folder for the reports}"
out=$(cd "$2" && pwd)
driver=(-d xdebug.mode=coverage -d pcov.enabled=0 -d memory_limit=-1)
if [ -n "${XDEBUG_SO:-}" ]; then
    driver=(-d "zend_extension=$XDEBUG_SO" "${driver[@]}")
fi

python3 - "$plugin" <<'PYTHON'
import re
import sys

plugin = sys.argv[1].rstrip('/') + '/'
text = open('phpunit.xml', encoding='utf-8').read()


def own(match):
    return '\n'.join(row for row in match[0].split('\n') if not re.search(r'<(directory|file)', row) or plugin in row)


with open('phpunit-coverage.xml', 'w', encoding='utf-8') as handle:
    handle.write(re.sub(r'<coverage.*?</coverage>', own, text, flags=re.S))
PYTHON
suites=$(python3 "${plugin%/}/.github/scripts/suites.py" list phpunit.xml "$plugin")

rm -f "$out/coverage.xml" "$out/branches.json" "$out/junit.xml"
# The property tests stay out of the second run. Xdebug follows every path through every
# loop, and what takes seconds without it takes hours with it.
XDEBUG_MODE=coverage php "${driver[@]}" vendor/bin/phpunit -c phpunit-coverage.xml --testsuite "$suites" \
    --fail-on-warning --fail-on-skipped --coverage-clover "$out/coverage.xml" --log-junit "$out/junit.xml"
python3 "${plugin%/}/.github/scripts/suites.py" check "$out/junit.xml" "$plugin"
XDEBUG_MODE=coverage VIMI_BRANCHES="$out/branches.json" php "${driver[@]}" \
    -d "auto_prepend_file=$PWD/${plugin%/}/.github/scripts/branch_coverage.php" \
    vendor/bin/phpunit --testsuite "$suites" --exclude-group property --fail-on-warning --fail-on-skipped
rm -f phpunit-coverage.xml
# Paths as they are in the repository, so that other tools find the files.
sed -i "s#\"$PWD/${plugin%/}/#\"#g" "$out/coverage.xml"
printf '{"sha": "%s", "moodle": "%s", "php": "%s"}\n' "${GITHUB_SHA:-local}" \
    "${MOODLE_BRANCH:-local}" "$(php -r 'echo PHP_VERSION;')" > "$out/coverage-meta.json"
