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
 * External function: local_nexusai_calendar_course_events (CAL-04 #319, CAL-08 #739).
 *
 * The NexusAI calendar needs the course notices and quiz openings, which are not action
 * events, and core_calendar_get_calendar_events is not available through AJAX.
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
 * Returns the course notices and quiz openings the current user can see.
 */
class calendar_course_events extends external_api {
    /** @var int Longest window that can be asked for. */
    const MAX_WINDOW = 120 * DAYSECS;

    /** @var int Most events returned. */
    const MAX_EVENTS = 200;

    /**
     * Parameters for execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid'  => new external_value(PARAM_INT, 'Course ID'),
            'timestart' => new external_value(PARAM_INT, 'Unix time where the window starts'),
            'timeend'   => new external_value(PARAM_INT, 'Unix time where the window ends (120 days at most)'),
        ]);
    }

    /**
     * Return value for execute().
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'events' => new external_multiple_structure(
                new external_single_structure([
                    'id'        => new external_value(PARAM_INT, 'Event ID in Moodle'),
                    'name'      => new external_value(PARAM_RAW, 'Plain text name, not escaped'),
                    'timestart' => new external_value(PARAM_INT, 'Unix time of the event'),
                    'component' => new external_value(PARAM_ALPHAEXT, "'course' or 'mod_quiz'"),
                    'url'       => new external_value(PARAM_URL, 'Page of the quiz or of the calendar day'),
                ])
            ),
        ]);
    }

    /**
     * Returns the course notices and quiz openings the current user can see.
     *
     * @param int $courseid Course ID
     * @param int $timestart Start of the window
     * @param int $timeend End of the window
     * @return array
     */
    public static function execute(int $courseid, int $timestart, int $timeend): array {
        global $CFG, $USER;
        require_once($CFG->dirroot . '/calendar/lib.php');

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid'  => $courseid,
            'timestart' => $timestart,
            'timeend'   => $timeend,
        ]);

        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/nexusai:use', $context);
        \local_nexusai\local\course_guard::require_enabled((int) $params['courseid']);

        $course = get_course($params['courseid']);
        $start = max(0, $params['timestart']);
        $end = min($params['timeend'], $start + self::MAX_WINDOW);
        if ($end < $start) {
            return ['events' => []];
        }

        // Core picks, among the general date of a quiz and its group or user overrides,
        // the one that applies to this user.
        $groups = array_keys(groups_get_all_groups($course->id, $USER->id));
        $rows = calendar_get_legacy_events($start, $end, [(int) $USER->id], $groups ?: false, [(int) $course->id]);

        // Only this course's quizzes are here, which also drops those of other courses.
        $quizzes = get_fast_modinfo($course)->get_instances_of('quiz');

        $events = [];
        foreach ($rows as $row) {
            if (!empty($row->modulename)) {
                $cm = $row->modulename === 'quiz' && $row->eventtype === 'open' ? ($quizzes[$row->instance] ?? null) : null;
                if (!$cm || !$cm->uservisible) {
                    continue;
                }
                $component = 'mod_quiz';
                $namecontext = $cm->context;
                $url = $cm->url;
            } else {
                // The user's own events come along with course 0.
                if ((int) $row->courseid !== (int) $course->id) {
                    continue;
                }
                $component = 'course';
                $namecontext = $context;
                $url = new \moodle_url(
                    '/calendar/view.php',
                    ['view' => 'day', 'course' => $course->id, 'time' => $row->timestart]
                );
            }
            $events[] = [
                'id'        => (int) $row->id,
                'name'      => format_string($row->name, true, ['context' => $namecontext, 'escape' => false]),
                'timestart' => (int) $row->timestart,
                'component' => $component,
                'url'       => $url->out(false),
            ];
        }

        usort($events, static fn($a, $b) => [$a['timestart'], $a['id']] <=> [$b['timestart'], $b['id']]);

        return ['events' => array_slice($events, 0, self::MAX_EVENTS)];
    }
}
