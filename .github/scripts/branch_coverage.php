<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Measures branch coverage of this plugin over one whole PHPUnit run.
 *
 * PHPUnit's own path coverage takes hours on a Moodle suite, because it merges the
 * data after every test. This file is prepended to the run instead, tells Xdebug to
 * look at the plugin's folder only, and writes the result once at the end:
 *
 *     VIMI_BRANCHES=branches.json php -d zend_extension=xdebug.so \
 *         -d xdebug.mode=coverage -d pcov.enabled=0 \
 *         -d auto_prepend_file=<plugin>/.github/scripts/branch_coverage.php \
 *         vendor/bin/phpunit --testsuite <suite>
 *
 * A branch is a stretch of opcodes without a jump, as Xdebug defines it. It counts as
 * covered if any test ran it, whatever the test names in its covers annotation.
 *
 * Files no test loaded are loaded at the end, so that their branches count as missed.
 * Pages cannot be loaded without running them. They are listed with null, never as
 * covered; browser tests go through them.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

if (getenv('VIMI_BRANCHES') !== false && function_exists('xdebug_start_code_coverage')) {
    (static function (): void {
        $root = dirname(__DIR__, 2) . '/';
        $output = getenv('VIMI_BRANCHES');
        $pid = getmypid();
        xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [$root]);
        xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE | XDEBUG_CC_BRANCH_CHECK);
        register_shutdown_function(static function () use ($root, $output, $pid): void {
            if (getmypid() !== $pid) {
                return;
            }
            global $CFG;
            $names = [];
            $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
            foreach ($all as $file) {
                $name = substr($file->getPathname(), strlen($root));
                $skip = '~(^|/)(tests|lang|tools|node_modules|\.github|\.git)/|(^|/)version\.php$~';
                if ($file->getExtension() === 'php' && !preg_match($skip, $name)) {
                    $names[] = $name;
                }
            }
            $loaded = get_included_files();
            foreach ($names as $name) {
                $page = preg_match('~config\.php\'~', file_get_contents($root . $name)) || basename($name) === 'settings.php';
                if (!$page && !in_array($root . $name, $loaded, true)) {
                    try {
                        (static function (string $path) use ($CFG): void {
                            require_once($path);
                        })($root . $name);
                    } catch (Throwable $error) {
                        fwrite(STDERR, "Not measured: $name, " . $error->getMessage() . "\n");
                    }
                }
            }
            $data = xdebug_get_code_coverage();
            $files = [];
            foreach ($names as $name) {
                $functions = $data[$root . $name]['functions'] ?? null;
                if ($functions === null) {
                    $files[$name] = null;
                    continue;
                }
                $total = 0;
                $hit = 0;
                $missed = [];
                foreach ($functions as $function) {
                    foreach ($function['branches'] as $branch) {
                        $total++;
                        if ($branch['hit']) {
                            $hit++;
                        } else {
                            $missed[] = $branch['line_start'];
                        }
                    }
                }
                sort($missed);
                $files[$name] = ['branches' => $total, 'covered' => $hit, 'missedlines' => array_values(array_unique($missed))];
            }
            ksort($files);
            file_put_contents($output, json_encode([
                'driver' => 'Xdebug ' . phpversion('xdebug'), 'php' => PHP_VERSION, 'files' => $files,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        });
    })();
}
