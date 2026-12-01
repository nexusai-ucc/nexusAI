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
 * Scheduled task: classifies the new chat questions by topic (ASIST-07).
 *
 * Runs every 15 minutes, so classifying never makes a student wait. The calls are
 * recorded as the system's and do not count towards any user's token limit.
 *
 * @package    local_nexusai
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai\task;

use local_nexusai\local\course_guard;
use local_nexusai\local\message_classifier;

/**
 * Classifies the pending questions of every course with NexusAI on.
 */
class classify_messages extends \core\task\scheduled_task {
    /** @var int Courses in a row that may fail before the rest waits for the next run. */
    const MAX_FAILURES = 3;

    /** @var int Requests to the backend in one run, in the whole site (up to 10 questions each). */
    const MAX_REQUESTS = 60;

    /**
     * Task's visible name in Site administration → Server → Scheduled tasks.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_classify_messages', 'local_nexusai');
    }

    /**
     * Classifies each course; one that fails does not stop the others.
     *
     * Each run starts after the last course of the previous one, so no course is always
     * left out. Failures are only logged: if the task failed, Moodle would wait longer and
     * longer to run it again (up to a day), even after the backend was back.
     */
    public function execute(): void {
        if (!course_guard::plugin_enabled()) {
            return;
        }
        message_classifier::delete_unused_topics();
        if (!course_guard::backend_configured()) {
            return;
        }

        $client = new \local_nexusai\external\backend_client();
        $client->set_role('system');
        $requests = self::MAX_REQUESTS;
        $failures = 0;
        foreach (self::in_turn(message_classifier::pending_courses()) as $courseid) {
            if (!course_guard::is_enabled($courseid)) {
                continue;
            }
            if ($requests <= 0 || $failures >= self::MAX_FAILURES) {
                mtrace('[NexusAI] The remaining courses wait for the next run.');
                break;
            }
            set_config('classify_lastcourse', $courseid, 'local_nexusai');
            try {
                $classified = message_classifier::classify_course($courseid, $client, $requests);
                mtrace("[NexusAI] Course $courseid: $classified questions classified.");
                $failures = 0;
            } catch (\Throwable $e) {
                mtrace("[NexusAI] Course $courseid: classification failed: " . $e->getMessage());
                $failures++;
            }
        }
    }

    /**
     * The courses, starting after the last one of the previous run.
     *
     * @param int[] $courseids Course ids, in order.
     * @return int[]
     */
    private static function in_turn(array $courseids): array {
        $last = (int) get_config('local_nexusai', 'classify_lastcourse');
        return array_merge(
            array_filter($courseids, static fn($id) => $id > $last),
            array_filter($courseids, static fn($id) => $id <= $last)
        );
    }
}
