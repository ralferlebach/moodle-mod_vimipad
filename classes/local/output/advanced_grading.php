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

namespace mod_vimipad\local\output;

use cm_info;
use context_module;
use mod_vimipad\form\grade_form;
use mod_vimipad\local\clock;
use stdClass;

/**
 * Grading a submission with a rubric or a marking guide.
 *
 * Moodle calls this advanced grading. The form must exist before the page is printed, because it
 * processes what was sent, and is shown further down. So it is kept for the request.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class advanced_grading {
    /** @var grade_form|null The form, built once per request. */
    private static ?grade_form $form = null;

    /** @var array|null What resolve() has found: form, grading instance and submission. */
    private static ?array $resolved = null;

    /**
     * Resolve the active advanced-grading form for this submission, if any.
     *
     * Builds the grade form (with the rubric / marking guide element) once per
     * request and stashes it for rendering. Returns null when no advanced method
     * is active, so the caller falls back to the numeric grade.
     *
     * @param cm_info|stdClass $cm The course module.
     * @param context_module $context The module context.
     * @param stdClass $instance The activity instance.
     * @param stdClass $snapshot The snapshot being graded.
     * @return array|null [grade_form $form, \gradingform_instance $gradinginstance, int $itemid] or null.
     */
    public static function resolve(
        cm_info|stdClass $cm,
        context_module $context,
        stdClass $instance,
        stdClass $snapshot
    ): ?array {
        global $CFG, $DB, $USER;

        if (self::$form !== null) {
            return self::$resolved;
        }

        if ((int) $instance->grade <= 0) {
            return null;
        }
        require_once($CFG->dirroot . '/grade/grading/lib.php');
        $manager = get_grading_manager($context, 'mod_vimipad', 'submissions');
        if (!$manager->get_active_method()) {
            return null;
        }
        $controller = $manager->get_active_controller();
        if (!$controller || !$controller->is_form_available()) {
            return null;
        }
        // Without this the rubric or guide does not know what its points are worth, and there is no grade.
        $controller->set_grade_range(make_grades_menu((int) $instance->grade), true);

        $itemid = (int) $snapshot->id;
        $storedid = (int) ($DB->get_field(
            'vimipad_gradeinstance',
            'instanceid',
            ['snapshotid' => $itemid, 'raterid' => (int) $USER->id]
        ) ?: 0);
        $gradinginstance = $controller->get_or_create_instance($storedid, (int) $USER->id, $itemid);

        $feedbackrecord = $DB->get_records('vimipad_grade', ['snapshotid' => $itemid], '', 'id, feedback', 0, 1);
        $feedback = $feedbackrecord ? (string) reset($feedbackrecord)->feedback : '';

        $form = new grade_form(grading_panel::detail_url($cm, $itemid)->out(false), [
            'cmid' => (int) $cm->id,
            'snapshotid' => $itemid,
            'maxgrade' => $instance->grade,
            'gradinginstance' => $gradinginstance,
            'feedback' => $feedback,
        ]);

        self::$form = $form;
        self::$resolved = [$form, $gradinginstance, $itemid];
        return self::$resolved;
    }

    /**
     * The form with the rubric or marking guide, if there is one.
     *
     * @return grade_form|null
     */
    public static function form(): ?grade_form {
        return self::$form;
    }

    /**
     * Store what was filled in, and what it is worth.
     *
     * Other criteria or remarks can lead to the same points. So it is noted here if anything has changed. The
     * submission counts as graded again when the grade is saved.
     *
     * @param \gradingform_instance $filled The rubric or guide.
     * @param array $data What was sent.
     * @param int $snapshotid The submission.
     * @param int $raterid The grader.
     * @return float The points, or -1 for none.
     */
    public static function submit(\gradingform_instance $filled, array $data, int $snapshotid, int $raterid): float {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        $before = self::filling($filled);
        $points = (float) $filled->submit_and_get_grade($data, $snapshotid);
        self::store_instance($snapshotid, $raterid, (int) $filled->get_id());
        $after = self::filling($filled);
        if ($after === null || $after !== $before) {
            $DB->set_field('vimipad_snapshot', 'gradepending', 1, ['id' => $snapshotid]);
        }
        $transaction->allow_commit();
        return $points;
    }

    /**
     * What a rubric or marking guide is filled in with, to see whether that has changed.
     *
     * @param \gradingform_instance $filled The rubric or guide.
     * @return array|null Points, level and remark by criterion, or null for a method that we do not know.
     */
    private static function filling(\gradingform_instance $filled): ?array {
        // A rubric and a marking guide have the same under different names.
        if (method_exists($filled, 'get_rubric_filling')) {
            $filling = $filled->get_rubric_filling(true);
        } else if (method_exists($filled, 'get_guide_filling')) {
            $filling = $filled->get_guide_filling(true);
        } else {
            return null;
        }
        $criteria = array_map(static fn(array $one): array => [
            (string) ($one['levelid'] ?? ''), (string) ($one['score'] ?? ''), (string) ($one['remark'] ?? ''),
        ], $filling['criteria']);
        ksort($criteria);
        return $criteria;
    }

    /**
     * Persist the advanced-grading instance id for this submission and grader.
     *
     * @param int $snapshotid The snapshot (itemid).
     * @param int $raterid The grader.
     * @param int $instanceid The gradingform instance id.
     * @return void
     */
    private static function store_instance(int $snapshotid, int $raterid, int $instanceid): void {
        global $DB;

        $existing = $DB->get_record('vimipad_gradeinstance', ['snapshotid' => $snapshotid, 'raterid' => $raterid]);
        $record = (object) [
            'snapshotid' => $snapshotid,
            'raterid' => $raterid,
            'instanceid' => $instanceid,
            'timemodified' => clock::now(),
        ];
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record('vimipad_gradeinstance', $record);
        } else {
            $DB->insert_record('vimipad_gradeinstance', $record);
        }
    }
}
