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
 * Tests for exam_create.
 *
 * @package    local_nexusai
 * @category   test
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai\external;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/external_testcase.php');

/**
 * Tests for exam_create.
 *
 * @covers \local_nexusai\external\exam_create
 * @covers \local_nexusai\local\exam_activity
 */
final class exam_create_test extends external_testcase {
    /**
     * Arguments of a valid request that only sends what has no default.
     *
     * @param int $courseid Course id.
     * @param array $overrides Values to replace or add.
     * @return array
     */
    private function args(int $courseid, array $overrides = []): array {
        return $overrides + [
            'courseid' => $courseid,
            'requestid' => \core\uuid::generate(),
            'section' => 1,
            'name' => 'Parcial',
            'questions' => [['question_type' => 'true_false', 'question' => 'q', 'correct_index' => 0]],
            'timeclose' => time() + DAYSECS,
        ];
    }

    /**
     * With the defaults the exam is hidden, and repeating the request returns the same one.
     */
    public function test_creates_once_with_the_defaults(): void {
        global $DB;
        $data = $this->setup_course('editingteacher');
        $args = $this->args((int) $data->course->id);

        $first = $this->call(exam_create::class, $args);
        $again = $this->call(exam_create::class, $args);

        $this->assertTrue($first['created']);
        $this->assertFalse($first['visible']);
        $this->assertStringContainsString('/mod/quiz/view.php?id=' . $first['cmid'], $first['url']);
        $this->assertStringContainsString('/course/modedit.php?update=' . $first['cmid'], $first['editurl']);
        $this->assertFalse($again['created']);
        $this->assertSame($first['cmid'], $again['cmid']);
        $this->assertSame(1, $DB->count_records('quiz'));
        $quiz = $DB->get_record('quiz', [], '*', MUST_EXIST);
        $this->assertEquals(1, $quiz->attempts);
        $this->assertEquals(10, $quiz->grade);
        $this->assertEquals(1, $quiz->sumgrades);
    }

    /**
     * A retry after the quiz was deleted creates it again.
     */
    public function test_a_deleted_exam_can_be_created_again(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $data = $this->setup_course('editingteacher');
        $args = $this->args((int) $data->course->id);
        $first = $this->call(exam_create::class, $args);
        course_delete_module($first['cmid']);
        // Deprecated in Moodle 5.2: it warns, but it is the function every supported version has.
        $this->resetDebugging();

        $second = $this->call(exam_create::class, $args);

        $this->assertTrue($second['created']);
        $this->assertNotSame($first['cmid'], $second['cmid']);
        $this->assertSame(1, $DB->count_records('local_nexusai_exams'));
    }

    /**
     * A request id cannot be reused by another user or in another course, and has to be a UUID v4.
     */
    public function test_rejects_a_foreign_or_malformed_request_id(): void {
        $data = $this->setup_course('editingteacher');
        $courseid = (int) $data->course->id;
        $args = $this->args($courseid);
        $this->call(exam_create::class, $args);

        $this->assert_call_fails('examrequestinvalid', exam_create::class, $this->args($courseid, ['requestid' => 'abc']));

        $other = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($data->user->id, $other->id, 'editingteacher');
        \local_nexusai\local\course_guard::set_enabled((int) $other->id, true);
        $this->assert_call_fails('examrequestused', exam_create::class, ['courseid' => (int) $other->id] + $args);

        $colleague = $this->getDataGenerator()->create_and_enrol($data->course, 'editingteacher');
        $this->setUser($colleague);
        $this->assert_call_fails('examrequestused', exam_create::class, $args);
    }

    /**
     * Without any one of the permissions, or with NexusAI off, nothing is created.
     */
    public function test_requires_every_permission(): void {
        global $DB;
        $data = $this->setup_course('editingteacher');
        $courseid = (int) $data->course->id;
        $context = \context_course::instance($courseid);
        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        $capabilities = ['local/nexusai:manage', 'moodle/course:manageactivities', 'mod/quiz:addinstance',
            'moodle/question:add', 'moodle/course:activityvisibility'];

        foreach ($capabilities as $capability) {
            assign_capability($capability, CAP_PROHIBIT, $roleid, $context->id, true);
            $this->assert_call_fails('nopermissions', exam_create::class, $this->args($courseid));
            unassign_capability($capability, $roleid, $context->id);
        }
        $this->disable_course($courseid);
        $this->assert_call_fails('coursedisabled', exam_create::class, $this->args($courseid));

        $this->assertSame(0, $DB->count_records('quiz'));
        $this->assertSame(0, $DB->count_records('local_nexusai_exams'));
    }

    /**
     * A student cannot create exams.
     */
    public function test_a_student_cannot_create_exams(): void {
        $data = $this->setup_course();
        $this->assert_call_fails('nopermissions', exam_create::class, $this->args((int) $data->course->id));
    }
}
