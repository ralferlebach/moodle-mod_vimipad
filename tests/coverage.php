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
 * What counts as this plugin's own code when coverage is measured.
 *
 * Everything that runs on a site is listed, files without any test included, so the
 * figure has an honest denominator. Pages and forms count as well as classes.
 *
 * @package    mod_vimipad
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * The files and folders coverage is measured on.
 */
return new class extends phpunit_coverage_info {
    /** @var array The folders to include, relative to the plugin. */
    protected $includelistfolders = ['backup', 'db'];

    /** @var array The files to include, relative to the plugin. */
    protected $includelistfiles = [
        'export.php',
        'grade.php',
        'index.php',
        'mod_form.php',
        'report.php',
        'settings.php',
        'view.php',
    ];

    /** @var array The folders to exclude, relative to the plugin. */
    protected $excludelistfolders = ['tests'];

    /**
     * Adds the classes of every diagram form and assessor, including later ones.
     */
    public function __construct() {
        foreach (glob(dirname(__DIR__) . '/{assess,form}/*/classes', GLOB_BRACE) as $folder) {
            $this->includelistfolders[] = substr($folder, strlen(dirname(__DIR__)) + 1);
        }
    }
};
