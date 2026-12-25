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
 * Pages cannot be loaded without running them. A copy of each is started instead and
 * stopped where it loads config.php, which is enough to count its branches. All of them
 * count as missed. What browser tests run of them is measured by page_coverage.php.
 *
 * A test can run a page too, by including it, but Xdebug starts afresh each time a file is
 * included. So after every page the test calls vimi_keep_branches(), or only the last
 * one would count.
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
    /**
     * Remember which branches of the pages have run so far.
     *
     * @return array For each page the names of its branches that have run, as keys.
     */
    function vimi_keep_branches(): array {
        static $kept = [];
        $root = dirname(__DIR__, 2) . '/';
        foreach (xdebug_get_code_coverage() as $path => $file) {
            // Pages are in the folder of the plugin itself.
            if (dirname($path) . '/' !== $root) {
                continue;
            }
            foreach ($file['functions'] ?? [] as $function => $entry) {
                foreach ($entry['branches'] as $number => $branch) {
                    if ($branch['hit']) {
                        $kept[$path]["$function:$number"] = true;
                    }
                }
            }
        }
        return $kept;
    }

    (static function (): void {
        $root = dirname(__DIR__, 2) . '/';
        $output = getenv('VIMI_BRANCHES');
        $pid = getmypid();
        // Only what is measured, and not the tests: Xdebug 3.5 crashes when it follows the
        // branches of a class with __call(), which a test may well have.
        $skipped = '~(^|/)(tests|lang|tools|node_modules|\.github|\.git)/|(^|/)version\.php$~';
        $measured = static function (string $folder) use (&$measured, $root, $skipped): array {
            $paths = [];
            foreach (new FilesystemIterator($root . $folder, FilesystemIterator::SKIP_DOTS) as $entry) {
                $name = $folder . $entry->getFilename();
                if ($entry->isDir() && !preg_match($skipped, "$name/")) {
                    $paths = [...$paths, ...$measured("$name/")];
                } else if ($entry->isFile() && $entry->getExtension() === 'php' && !preg_match($skipped, $name)) {
                    $paths[] = $root . $name;
                }
            }
            return $paths;
        };
        $paths = $measured('');
        xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, $paths);
        xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE | XDEBUG_CC_BRANCH_CHECK);
        register_shutdown_function(static function () use ($root, $output, $pid, $paths): void {
            if (getmypid() !== $pid) {
                return;
            }
            global $CFG;
            $names = array_map(static fn(string $path): string => substr($path, strlen($root)), $paths);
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
            $copies = [];
            $folder = sys_get_temp_dir() . '/vimi_pages_' . $pid;
            mkdir($folder);
            file_put_contents("$folder/stop.php", '<?php throw new RuntimeException("stop");');
            xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [...$paths, "$folder/"]);
            foreach ($names as $number => $name) {
                if (in_array($root . $name, get_included_files(), true)) {
                    continue;
                }
                $code = file_get_contents($root . $name);
                $copies[$name] = "$folder/$number.php";
                file_put_contents($copies[$name], preg_replace(
                    '~require(?:_once)?\s*\(?\s*[^;]*config\.php\'\)?~',
                    "require(__DIR__ . '/stop.php')",
                    $code,
                    1
                ));
                try {
                    (static function (string $path): void {
                        // What the administration tree hands to a settings.php.
                        $ADMIN = (object) ['fulltree' => false];
                        ob_start();
                        @include($path);
                    })($copies[$name]);
                } catch (Throwable $stopped) {
                    if ($stopped->getMessage() !== 'stop') {
                        fwrite(STDERR, "Not counted: $name, " . $stopped->getMessage() . "\n");
                    }
                } finally {
                    ob_end_clean();
                }
            }
            $data = xdebug_get_code_coverage();
            $kept = vimi_keep_branches();
            array_map('unlink', glob("$folder/*.php"));
            rmdir($folder);
            $files = [];
            foreach ($names as $name) {
                $run = !isset($copies[$name]);
                $functions = $data[$copies[$name] ?? $root . $name]['functions'] ?? null;
                if ($functions === null) {
                    $files[$name] = null;
                    continue;
                }
                $total = 0;
                $hit = 0;
                $missed = [];
                foreach ($functions as $title => $function) {
                    foreach ($function['branches'] as $number => $branch) {
                        $total++;
                        if ($run && ($branch['hit'] || isset($kept[$root . $name]["$title:$number"]))) {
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
