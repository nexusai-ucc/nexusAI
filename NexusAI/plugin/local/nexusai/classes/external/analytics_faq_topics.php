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
 * External function `local_nexusai_analytics_faq_topics`.
 *
 * Returns the course students' questions grouped by topic (DOC-D02). The topics come
 * from the classification stored by the classify_messages task (ASIST-07), so this
 * never calls the backend. Only accessible to users with the
 * `local/nexusai:manage` capability (teachers and admins).
 *
 * @package    local_nexusai
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Returns the course students' questions grouped by topic (DOC-D02).
 */
class analytics_faq_topics extends external_api {
    /**
     * Parameters for execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course ID', VALUE_REQUIRED),
            'days'     => new external_value(PARAM_INT, 'Days back (1..365)', VALUE_DEFAULT, 30),
        ]);
    }

    /**
     * Return value for execute().
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'course_id'       => new external_value(PARAM_INT, 'Course ID'),
            'days'            => new external_value(PARAM_INT, 'Time window'),
            'total_questions' => new external_value(PARAM_INT, 'Questions with a topic'),
            'topics'          => new external_multiple_structure(
                new external_single_structure([
                    'topic'             => new external_value(PARAM_RAW, 'Topic name'),
                    'count'             => new external_value(PARAM_INT, 'Questions of the topic'),
                    'clarifications'    => new external_value(PARAM_INT, 'Of those, how many ask for a new explanation'),
                    'example_questions' => new external_multiple_structure(
                        new external_value(PARAM_RAW, 'Example question')
                    ),
                ])
            ),
            'pending'         => new external_value(PARAM_INT, 'Questions not classified yet'),
            'offtopic'        => new external_value(PARAM_INT, 'Questions that have nothing to do with studying'),
            'conversation'    => new external_value(PARAM_INT, 'Greetings, thanks and other comments'),
            'inappropriate'   => new external_value(PARAM_INT, 'Inappropriate messages; their text is never returned'),
            'unclear'         => new external_value(PARAM_INT, 'Questions whose topic could not be worked out'),
            'nocontext'       => new external_value(PARAM_INT, 'The same, as the first message of a conversation'),
        ]);
    }

    /**
     * Returns the course students' questions grouped by topic (DOC-D02).
     *
     * @param int $courseid Course ID
     * @param int $days Days back (1..365)
     * @return array
     */
    public static function execute(int $courseid, int $days = 30): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'days'     => $days,
        ]);

        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        // Only teachers / admins see the FAQ dashboard. Students don't.
        require_capability('local/nexusai:manage', $context);
        \local_nexusai\local\course_guard::require_enabled((int) $params['courseid']);

        $days = max(1, min(365, (int) $params['days']));

        return \local_nexusai\local\course_analytics::faq_topics((int) $params['courseid'], $days);
    }
}
