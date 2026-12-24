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
 * Measures which branches of the pages the browser tests run.
 *
 * Unit tests cannot run a page such as view.php. This file is prepended to every
 * request of the web server the browser tests talk to:
 *
 *     VIMI_PAGES=<empty folder> php -d zend_extension=xdebug.so \
 *         -d xdebug.mode=coverage -d pcov.enabled=0 \
 *         -d auto_prepend_file=<plugin>/.github/scripts/page_coverage.php -S ...
 *
 * Every request leaves one file in the folder. Afterwards
 *
 *     php <plugin>/.github/scripts/page_coverage.php <that folder> [branches.json]
 *
 * prints the pages with their branches, those that ran, and the lines of the others.
 * With the branches.json of the unit tests, pages no request has reached are listed too.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState

(static function (): void {
    global $argv;

    $root = dirname(__DIR__, 2) . '/';
    $folder = getenv('VIMI_PAGES');
    if (PHP_SAPI === 'cli') {
        if (empty($argv[1]) || !is_dir($argv[1])) {
            return;
        }
        $pages = [];
        foreach (glob($argv[1] . '/*.json') as $request) {
            foreach (json_decode(file_get_contents($request), true) as $name => $branches) {
                foreach ($branches as $branch => [$line, $hit]) {
                    $pages[$name][$branch] = [$line, $hit || ($pages[$name][$branch][1] ?? false)];
                }
            }
        }
        $files = [];
        if (!empty($argv[2])) {
            foreach (json_decode(file_get_contents($argv[2]), true)['files'] as $name => $file) {
                if (is_file($root . $name) && preg_match('~config\.php\'~', file_get_contents($root . $name))) {
                    $files[$name] = $file;
                }
            }
        }
        foreach ($pages as $name => $branches) {
            $missed = array_column(array_filter($branches, static fn(array $branch): bool => !$branch[1]), 0);
            sort($missed);
            $files[$name] = [
                'branches' => count($branches), 'covered' => count($branches) - count($missed),
                'missedlines' => array_values(array_unique($missed)),
            ];
        }
        ksort($files);
        echo json_encode(['files' => $files], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        return;
    }
    if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
        // Asked for by a browser. There is nothing to see here.
        http_response_code(404);
        exit(1);
    }
    if (PHP_SAPI !== 'cli-server' || !$folder || !function_exists('xdebug_start_code_coverage')) {
        return;
    }
    // Only a request for a page of this plugin is worth the time.
    $script = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');
    if (!$script || !str_starts_with($script, $root) || str_contains(substr($script, strlen($root)), 'tests/')) {
        return;
    }
    // Opcache may join branches, and a request with it would not match one without.
    ini_set('opcache.enable', '0');
    xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [$script]);
    xdebug_start_code_coverage(XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE | XDEBUG_CC_BRANCH_CHECK);
    register_shutdown_function(static function () use ($root, $folder, $script): void {
        $branches = [];
        foreach (xdebug_get_code_coverage()[$script]['functions'] ?? [] as $function => $data) {
            // PHP may number the branches differently from one request to the next, so
            // each is known by its place on its line.
            $onthisline = [];
            foreach ($data['branches'] as $branch) {
                $line = $branch['line_start'];
                $onthisline[$line] = ($onthisline[$line] ?? 0) + 1;
                $branches["$function:$line:$onthisline[$line]"] = [$line, (bool) $branch['hit']];
            }
        }
        file_put_contents($folder . '/' . uniqid('', true) . '.json', json_encode([substr($script, strlen($root)) => $branches]));
    });
})();
