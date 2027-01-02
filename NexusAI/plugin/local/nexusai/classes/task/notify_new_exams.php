<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Scheduled task — announces the exams created from NexusAI (CAL-08, issue #739).
 *
 * @package    local_nexusai
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai\task;

use local_nexusai\local\course_guard;
use local_nexusai\local\exam_activity;
use local_nexusai\notifier;

/**
 * Sends the new-exam notification once the quiz is visible to students.
 *
 * Polling, and not an event observer, so it works however the teacher shows the quiz:
 * the eye icon, the settings form, the whole unit or the whole course.
 */
class notify_new_exams extends \core\task\scheduled_task {
    /** @var int Most exams announced in one run; the rest go out in the next one. */
    const MAX_EXAMS_PER_RUN = 20;

    /**
     * Task's visible name in Site administration → Server → Scheduled tasks.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_notify_new_exams', 'local_nexusai');
    }

    /**
     * Goes through the pending exams: drops the ones that can no longer be announced,
     * announces the visible ones and leaves the rest for a later run.
     */
    public function execute(): void {
        global $DB;

        if (!course_guard::plugin_enabled()) {
            return;
        }

        $sql = "SELECT x.id, x.courseid, x.userid, x.cmid, c.visible AS coursevisible,
                       cm.visible AS cmvisible, cm.deletioninprogress, q.name, q.timeopen, q.timeclose
                  FROM {" . exam_activity::TABLE . "} x
             LEFT JOIN {course} c ON c.id = x.courseid
             LEFT JOIN {modules} m ON m.name = 'quiz'
             LEFT JOIN {course_modules} cm ON cm.id = x.cmid AND cm.course = x.courseid AND cm.module = m.id
             LEFT JOIN {quiz} q ON q.id = cm.instance
                 WHERE x.notifystudents = 1 AND x.timenotified IS NULL AND x.cmid IS NOT NULL
              ORDER BY x.id";

        $sent = 0;
        foreach ($DB->get_records_sql($sql) as $exam) {
            if ($sent >= self::MAX_EXAMS_PER_RUN) {
                break;
            }

            // Deleted or already closed: there is nothing left to announce. timenotified stays
            // empty because nobody was told.
            if ($exam->name === null || $exam->deletioninprogress || ($exam->timeclose && $exam->timeclose <= time())) {
                $DB->set_field(exam_activity::TABLE, 'notifystudents', 0, ['id' => $exam->id]);
                continue;
            }

            if (!$exam->coursevisible || !$exam->cmvisible || !course_guard::is_enabled((int) $exam->courseid)) {
                continue;
            }

            try {
                if ($this->announce($exam)) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                // A broken course must not hold back the other exams.
                mtrace('local_nexusai: could not announce exam ' . $exam->id . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Announces one exam whose course and quiz are visible.
     *
     * @param \stdClass $exam Row of the query in execute().
     * @return bool Whether the notification was sent.
     */
    private function announce(\stdClass $exam): bool {
        $course = get_course($exam->courseid);
        $cm = get_fast_modinfo($course)->get_cm($exam->cmid);
        // A visible quiz inside a hidden unit still counts as hidden for the notice.
        if (!$cm->get_section_info()->visible) {
            return false;
        }

        // Nobody to tell (no students yet, or a restriction keeps them all out): try again in
        // 15 minutes, because finding that out means going through every enrolled student.
        $nobody = \cache::make('local_nexusai', 'examnorecipients');
        if ($nobody->get($exam->id)) {
            return false;
        }
        $recipients = notifier::exam_recipients($course, $cm, (int) $exam->userid);
        if (!$recipients) {
            $nobody->set($exam->id, 1);
            return false;
        }
        if (!$this->claim((int) $exam->id)) {
            return false;
        }

        notifier::notify_new_exam($course, $cm, $exam, $recipients, (int) $exam->userid);
        return true;
    }

    /**
     * Marks the exam as notified before sending, so no other run can send it again.
     *
     * @param int $examid Exam row id.
     * @return bool False if another run got it first.
     */
    private function claim(int $examid): bool {
        global $DB;

        $lock = \core\lock\lock_config::get_lock_factory('local_nexusai_newexam')->get_lock('exam_' . $examid, 0);
        if (!$lock) {
            return false;
        }
        try {
            $pending = $DB->record_exists_select(
                exam_activity::TABLE,
                'id = ? AND notifystudents = 1 AND timenotified IS NULL',
                [$examid]
            );
            if ($pending) {
                $DB->set_field(exam_activity::TABLE, 'timenotified', time(), ['id' => $examid]);
            }
            return $pending;
        } finally {
            $lock->release();
        }
    }
}
