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

use html_writer;
use mod_vimipad\local\clock;
use mod_vimipad\local\service\journal_service;
use moodle_url;
use stdClass;

/**
 * What learners have written about their work, in the journal tab and where a teacher grades.
 *
 * @package    mod_vimipad
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class journal_panel {
    /** @var int How many entries a page shows. */
    private const PER_PAGE = 50;

    /**
     * The journal of the map that is open.
     *
     * @param int $cmid The course module.
     * @param moodle_url $pageurl The journal tab.
     * @param bool $readonly Whether the map may only be looked at.
     * @param bool $foreigngroup Whether it belongs to a group this person is not in.
     * @param bool $cangrade Whether this person may grade.
     */
    public function __construct(
        /** @var int The course module. */
        private readonly int $cmid,
        /** @var moodle_url The journal tab. */
        private readonly moodle_url $pageurl,
        /** @var bool Whether the map may only be looked at. */
        private readonly bool $readonly,
        /** @var bool Whether it belongs to a group this person is not in. */
        private readonly bool $foreigngroup,
        /** @var bool Whether this person may grade. */
        private readonly bool $cangrade
    ) {
    }

    /**
     * What was written along the way, the newest first.
     *
     * @param stdClass|null $ws The map, or null if nobody has begun.
     */
    public function render(?stdClass $ws): void {
        global $OUTPUT, $PAGE, $USER;

        echo $OUTPUT->heading(get_string('tab:journal', 'mod_vimipad'), 4);
        // Being allowed to look at a group's map, or to help with it, does not open
        // what its members wrote about their work. That is for graders.
        if ($this->foreigngroup && !$this->cangrade) {
            echo html_writer::tag('p', get_string('journal:foreigngroup', 'mod_vimipad'), ['class' => 'text-muted']);
            return;
        }
        $journalservice = new journal_service();
        $foreignjournal = $this->readonly || $this->foreigngroup;
        // It grows without bound over a course, so a page takes only so many entries.
        $total = 0;
        if ($ws !== null) {
            $total = $foreignjournal
                ? $journalservice->count_teacher_visible((int) $ws->id)
                : $journalservice->count_entries_for_user((int) $ws->id, (int) $USER->id);
        }
        $page = self::page($total);
        $from = $page * self::PER_PAGE;
        $entries = ($ws === null) ? [] : ($foreignjournal
            ? $journalservice->get_teacher_visible((int) $ws->id, $from, self::PER_PAGE)
            : $journalservice->get_entries_for_user(
                (int) $ws->id,
                (int) $USER->id,
                $from,
                self::PER_PAGE
            ));

        if (empty($entries)) {
            echo html_writer::tag('p', get_string('journal:none', 'mod_vimipad'), ['class' => 'text-muted']);
            return;
        }

        $authors = self::authors($entries);
        $buckets = journal_buckets::bucketise($entries, clock::now());
        $hasrevisionbuttons = false;

        foreach ($buckets as $bucketkey => $group) {
            echo html_writer::start_tag('details', ['class' => 'vimipad-journal-bucket', 'open' => 'open']);
            echo html_writer::tag(
                'summary',
                get_string('journal:bucket:' . $bucketkey, 'mod_vimipad') . ' (' . count($group) . ')'
            );
            foreach ($group as $entry) {
                $this->render_entry($entry, $authors[$entry->userid] ?? null, (int) $ws->id);
                $hasrevisionbuttons = $hasrevisionbuttons || !empty($entry->revisionref);
            }
            echo html_writer::end_tag('details');
        }

        if ($total > self::PER_PAGE) {
            echo $OUTPUT->paging_bar($total, $page, self::PER_PAGE, $this->pageurl, 'journalpage');
        }

        if ($hasrevisionbuttons) {
            echo html_writer::div('', '', ['id' => 'vimipad-revision-viewer', 'class' => 'vimipad-revision-viewer-host mt-3']);
            $PAGE->requires->js_call_amd('mod_vimipad/revision', 'init', [$this->cmid]);
        }
    }

    /**
     * One entry of a journal.
     *
     * @param stdClass $entry The entry.
     * @param stdClass|null $author Who wrote it, if the account is still there.
     * @param int $workspaceid The map it belongs to.
     */
    private function render_entry(stdClass $entry, ?stdClass $author, int $workspaceid): void {
        global $OUTPUT;

        echo html_writer::start_tag('div', ['class' => 'vimipad-journal-entry']);
        if ($author) {
            echo $OUTPUT->user_picture($author, ['size' => 35, 'link' => true, 'includefullname' => true]);
            echo ' ' . html_writer::link(
                new moodle_url('/message/index.php', ['id' => $author->id]),
                get_string('journal:message', 'mod_vimipad'),
                ['class' => 'small']
            );
        }
        echo html_writer::tag('span', ' · ' . userdate($entry->timecreated), ['class' => 'text-muted small']);
        if (!empty($entry->revisionref)) {
            echo html_writer::tag(
                'span',
                ' · ' . get_string('journal:atrevision', 'mod_vimipad', (int) $entry->revisionref),
                ['class' => 'text-muted small']
            );
        }
        echo html_writer::div(format_text($entry->entrytext, FORMAT_PLAIN), 'vimipad-journal-text');
        if (!empty($entry->revisionref)) {
            echo html_writer::start_div('vimipad-revision-buttons');
            echo html_writer::tag('button', get_string('journal:showstate', 'mod_vimipad'), [
                'type' => 'button',
                'class' => 'btn btn-sm btn-outline-secondary vimipad-showstate',
                'data-vimipad-revision' => (int) $entry->revisionref,
                'data-workspaceid' => $workspaceid,
            ]);
            echo html_writer::tag('button', get_string('revision:playtitle', 'mod_vimipad'), [
                'type' => 'button',
                'class' => 'btn btn-sm btn-outline-secondary vimipad-playstate',
                'data-vimipad-play-revision' => (int) $entry->revisionref,
                'data-workspaceid' => $workspaceid,
            ]);
            echo html_writer::end_div();
        }
        echo html_writer::end_tag('div');
    }

    /**
     * Render what the learners have written for teachers along the way, page by page.
     *
     * @param int $workspaceid The map.
     * @param moodle_url $pageurl The detail page URL.
     * @return void
     */
    public static function render_for_grading(int $workspaceid, moodle_url $pageurl): void {
        global $OUTPUT;

        $service = new journal_service();
        $total = $service->count_teacher_visible($workspaceid);
        $page = self::page($total);
        $journal = $service->get_teacher_visible($workspaceid, $page * self::PER_PAGE, self::PER_PAGE);
        if ($journal) {
            echo html_writer::tag('h4', get_string('journal:teacherheading', 'mod_vimipad'), [
                'class' => 'mt-4', 'id' => 'vimipad-journal',
            ]);
            $authors = self::authors($journal);
            $jitems = [];
            foreach ($journal as $entry) {
                $author = $authors[$entry->userid] ?? null;
                $meta = ($author ? fullname($author) : (string) $entry->userid) . ' · ' . userdate($entry->timecreated);
                $jitems[] = html_writer::tag(
                    'li',
                    html_writer::tag('div', s($meta), ['class' => 'text-muted small']) .
                    html_writer::tag('div', s($entry->entrytext)),
                    ['class' => 'mb-2']
                );
            }
            echo html_writer::tag('ul', implode('', $jitems), ['class' => 'list-unstyled']);
            if ($total > self::PER_PAGE) {
                // The journal is far down. The next page of it opens there.
                echo $OUTPUT->paging_bar(
                    $total,
                    $page,
                    self::PER_PAGE,
                    new moodle_url($pageurl, null, 'vimipad-journal'),
                    'journalpage'
                );
            }
        }
    }

    /**
     * The page that is asked for, or the first one if there is no such page.
     *
     * @param int $total How many entries there are.
     * @return int The page, beginning with 0.
     */
    private static function page(int $total): int {
        $page = optional_param('journalpage', 0, PARAM_INT);
        return $page < 0 || $page * self::PER_PAGE >= $total ? 0 : $page;
    }

    /**
     * Who wrote these entries.
     *
     * @param stdClass[] $entries The entries.
     * @return stdClass[] The accounts that are still there, by id.
     */
    private static function authors(array $entries): array {
        global $DB;

        $ids = array_unique(array_map(static fn(stdClass $entry): int => (int) $entry->userid, $entries));
        return $DB->get_records_list('user', 'id', $ids);
    }
}
