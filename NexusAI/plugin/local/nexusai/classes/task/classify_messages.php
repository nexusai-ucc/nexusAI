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
    /** @var int Failed courses after which the backend is considered down. */
    const MAX_FAILURES = 3;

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
     * @throws \moodle_exception If any course failed, so the task shows as failed and runs again.
     */
    public function execute(): void {
        message_classifier::delete_unused_topics();
        if (!course_guard::plugin_enabled() || !course_guard::backend_configured()) {
            return;
        }

        $client = new \local_nexusai\external\backend_client();
        $client->set_role('system');
        $failures = 0;
        $lasterror = null;
        foreach (message_classifier::pending_courses() as $courseid) {
            if (!course_guard::is_enabled($courseid)) {
                continue;
            }
            try {
                $classified = message_classifier::classify_course($courseid, $client);
                mtrace("[NexusAI] Course $courseid: $classified questions classified.");
            } catch (\moodle_exception $e) {
                mtrace("[NexusAI] Course $courseid: classification failed: " . $e->getMessage());
                $lasterror = $e;
                if (++$failures >= self::MAX_FAILURES) {
                    break;
                }
            }
        }
        if ($lasterror !== null) {
            throw $lasterror;
        }
    }
}
