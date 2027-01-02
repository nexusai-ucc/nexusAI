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
 * External function `local_nexusai_exam_create`.
 *
 * Creates a native Moodle quiz from the questions the teacher reviewed in the
 * exam generator (DOC-D10). It does not call the Python backend.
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
use local_nexusai\local\exam_activity;

/**
 * Creates a native Moodle quiz from the questions reviewed by the teacher.
 */
class exam_create extends external_api {
    /**
     * Parameters for execute().
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        $int = static fn(string $desc, int $default) => new external_value(PARAM_INT, $desc, VALUE_DEFAULT, $default);
        return new external_function_parameters([
            'courseid'  => new external_value(PARAM_INT, 'Course ID'),
            'requestid' => new external_value(PARAM_ALPHANUMEXT, 'UUID v4 of this exam, to create it only once'),
            'section'   => new external_value(PARAM_INT, 'Section number'),
            'name'      => new external_value(PARAM_RAW, 'Exam name, plain text'),
            'questions' => new external_multiple_structure(
                new external_single_structure([
                    'question_type' => new external_value(PARAM_ALPHANUMEXT, 'multiple_choice|true_false|open'),
                    'question'      => new external_value(PARAM_RAW, 'Question text, plain text'),
                    'options'       => new external_multiple_structure(
                        new external_value(PARAM_RAW, 'Option, plain text'),
                        'Options of a multiple choice question',
                        VALUE_DEFAULT,
                        []
                    ),
                    'correct_index' => $int('Correct option; true_false: 0 true, 1 false', -1),
                    'explanation'   => new external_value(PARAM_RAW, 'Explanation / model answer', VALUE_DEFAULT, ''),
                    'maxmark'       => new external_value(PARAM_FLOAT, 'Mark of the question', VALUE_DEFAULT, 1),
                ]),
                'Questions, in order (1..20)'
            ),
            'intro'          => new external_value(PARAM_RAW, 'Description, plain text', VALUE_DEFAULT, ''),
            'visible'        => new external_value(PARAM_BOOL, 'Visible to students', VALUE_DEFAULT, false),
            'timeopen'       => $int('Opening time, 0 for none', 0),
            'timeclose'      => $int('Closing time, 0 for none', 0),
            'timelimit'      => $int('Time limit in seconds, 0 for none', 0),
            'grade'          => new external_value(PARAM_FLOAT, 'Maximum grade', VALUE_DEFAULT, 10),
            'gradepass'      => new external_value(PARAM_FLOAT, 'Grade to pass', VALUE_DEFAULT, 0),
            'attempts'       => $int('Attempts allowed, 0 for unlimited', 1),
            'shuffleanswers' => new external_value(PARAM_BOOL, 'Shuffle the options', VALUE_DEFAULT, true),
            'password'       => new external_value(PARAM_RAW, 'Password, empty for none', VALUE_DEFAULT, ''),
            'reviewmode'     => new external_value(PARAM_ALPHA, 'afterclose|immediately|never', VALUE_DEFAULT, 'afterclose'),
            'notifystudents' => new external_value(PARAM_BOOL, 'Notify students when visible', VALUE_DEFAULT, true),
        ]);
    }

    /**
     * Return value for execute().
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'cmid'    => new external_value(PARAM_INT, 'Course module of the quiz'),
            'url'     => new external_value(PARAM_URL, 'Quiz page'),
            'editurl' => new external_value(PARAM_URL, 'Quiz settings page'),
            'visible' => new external_value(PARAM_BOOL, 'Whether students can see it'),
            'created' => new external_value(PARAM_BOOL, 'False if this request had already created it'),
        ]);
    }

    /**
     * Creates the quiz, or returns the one this request already created.
     *
     * @param int $courseid Course ID
     * @param string $requestid UUID v4 of this exam
     * @param int $section Section number
     * @param string $name Exam name
     * @param array $questions Questions, in order
     * @param string $intro Description
     * @param bool $visible Visible to students
     * @param int $timeopen Opening time
     * @param int $timeclose Closing time
     * @param int $timelimit Time limit in seconds
     * @param float $grade Maximum grade
     * @param float $gradepass Grade to pass
     * @param int $attempts Attempts allowed
     * @param bool $shuffleanswers Shuffle the options
     * @param string $password Password
     * @param string $reviewmode When students can review
     * @param bool $notifystudents Notify students when visible
     * @return array
     */
    public static function execute(
        int $courseid,
        string $requestid,
        int $section,
        string $name,
        array $questions,
        string $intro = '',
        bool $visible = false,
        int $timeopen = 0,
        int $timeclose = 0,
        int $timelimit = 0,
        float $grade = 10,
        float $gradepass = 0,
        int $attempts = 1,
        bool $shuffleanswers = true,
        string $password = '',
        string $reviewmode = 'afterclose',
        bool $notifystudents = true
    ): array {
        global $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid'       => $courseid,
            'requestid'      => $requestid,
            'section'        => $section,
            'name'           => $name,
            'questions'      => $questions,
            'intro'          => $intro,
            'visible'        => $visible,
            'timeopen'       => $timeopen,
            'timeclose'      => $timeclose,
            'timelimit'      => $timelimit,
            'grade'          => $grade,
            'gradepass'      => $gradepass,
            'attempts'       => $attempts,
            'shuffleanswers' => $shuffleanswers,
            'password'       => $password,
            'reviewmode'     => $reviewmode,
            'notifystudents' => $notifystudents,
        ]);

        $context = \context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/nexusai:manage', $context);
        \local_nexusai\local\course_guard::require_enabled((int) $params['courseid']);

        $course = get_course($params['courseid']);
        exam_activity::require_can_create($course, (bool) $params['visible']);

        $requestid = \core_text::strtolower($params['requestid']);
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $requestid)) {
            throw new \moodle_exception('examrequestinvalid', 'local_nexusai');
        }

        // Looked up before validating: a late retry must not fail because the closing time has passed.
        $exam = exam_activity::find((int) $course->id, (int) $USER->id, $requestid)
            ?? exam_activity::create($course, (int) $USER->id, $requestid, exam_activity::validate($course, $params));

        return [
            'cmid'    => $exam['cmid'],
            'url'     => (new \moodle_url('/mod/quiz/view.php', ['id' => $exam['cmid']]))->out(false),
            'editurl' => (new \moodle_url('/course/modedit.php', ['update' => $exam['cmid']]))->out(false),
            'visible' => $exam['visible'],
            'created' => $exam['created'],
        ];
    }
}
