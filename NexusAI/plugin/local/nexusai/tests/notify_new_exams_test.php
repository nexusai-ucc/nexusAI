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
 * Tests for the new-exam notification (CAL-08, issue #739).
 *
 * @package    local_nexusai
 * @category   test
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai;

use local_nexusai\task\notify_new_exams;

/**
 * Covers who is told about a new exam, when and how many times.
 *
 * @covers \local_nexusai\task\notify_new_exams
 * @covers \local_nexusai\notifier
 */
final class notify_new_exams_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Teacher who creates the exam. */
    private \stdClass $teacher;

    /** @var \stdClass Student. */
    private \stdClass $student;

    /**
     * A course with NexusAI on, a teacher and a student.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/course/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'local_nexusai');
        set_config('default_course_enabled', 1, 'local_nexusai');
        set_config('enableavailability', 1);
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['numsections' => 2]);
        $this->teacher = $gen->create_and_enrol($this->course, 'editingteacher');
        $this->student = $gen->create_and_enrol($this->course, 'student');
    }

    /**
     * A quiz with its pending exam row, as the exam web service leaves them.
     *
     * @param array $quiz Quiz and activity fields.
     * @param int $notify Whether the teacher asked for the notice.
     * @return \stdClass The quiz, with cmid and examid.
     */
    private function exam(array $quiz = [], int $notify = 1): \stdClass {
        global $DB;
        $quiz = $this->getDataGenerator()->create_module(
            'quiz',
            $quiz + ['course' => $this->course->id, 'name' => 'Midterm', 'section' => 1]
        );
        $quiz->examid = $DB->insert_record('local_nexusai_exams', (object) [
            'uuid' => \core\uuid::generate(),
            'courseid' => $this->course->id,
            'userid' => $this->teacher->id,
            'params' => '{}',
            'cmid' => $quiz->cmid,
            'notifystudents' => $notify,
            'timecreated' => time(),
        ]);
        return $quiz;
    }

    /**
     * Runs the task and returns what it sent.
     *
     * @return array Messages.
     */
    private function run_task(): array {
        $sink = $this->redirectMessages();
        (new notify_new_exams())->execute();
        $messages = $sink->get_messages();
        $sink->close();
        return $messages;
    }

    /**
     * The exam row.
     *
     * @param \stdClass $quiz Output of exam().
     * @return \stdClass
     */
    private function row(\stdClass $quiz): \stdClass {
        global $DB;
        return $DB->get_record('local_nexusai_exams', ['id' => $quiz->examid], '*', MUST_EXIST);
    }

    /**
     * One notice per student, with the link and dates, and never again.
     */
    public function test_notifies_each_student_once(): void {
        $second = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->getDataGenerator()->create_and_enrol($this->course, 'student', ['suspended' => 1]);
        $quiz = $this->exam(['name' => 'Sets & maps', 'timeopen' => time() + HOURSECS, 'timeclose' => time() + DAYSECS]);

        $messages = $this->run_task();

        $ids = array_map(static fn($m) => (int) $m->useridto, $messages);
        sort($ids);
        $this->assertSame([(int) $this->student->id, (int) $second->id], $ids);
        $this->assertSame('newexam', $messages[0]->eventtype);
        $this->assertStringContainsString('/mod/quiz/view.php?id=' . $quiz->cmid, $messages[0]->contexturl);
        $this->assertStringContainsString('Opens: ', $messages[0]->fullmessage);
        $this->assertStringContainsString('Closes: ', $messages[0]->fullmessage);
        $this->assertStringContainsString('Sets &amp; maps', $messages[0]->fullmessagehtml);
        $this->assertNotNull($this->row($quiz)->timenotified);
        $this->assertCount(0, $this->run_task());
    }

    /**
     * A hidden quiz waits, and goes out when it is shown.
     */
    public function test_hidden_quiz_waits_until_shown(): void {
        $quiz = $this->exam(['visible' => 0]);
        $this->assertCount(0, $this->run_task());
        $this->assertNull($this->row($quiz)->timenotified);

        set_coursemodule_visible($quiz->cmid, 1);
        $this->assertCount(1, $this->run_task());
    }

    /**
     * A hidden unit or a hidden course also keep the notice waiting.
     */
    public function test_hidden_unit_or_course_waits(): void {
        global $DB;
        $this->exam();
        $section = ['course' => $this->course->id, 'section' => 1];

        // Only the unit flag: the quiz itself stays visible.
        $DB->set_field('course_sections', 'visible', 0, $section);
        rebuild_course_cache($this->course->id, true);
        $this->assertCount(0, $this->run_task());
        $DB->set_field('course_sections', 'visible', 1, $section);
        rebuild_course_cache($this->course->id, true);

        $DB->set_field('course', 'visible', 0, ['id' => $this->course->id]);
        $this->assertCount(0, $this->run_task());
        $DB->set_field('course', 'visible', 1, ['id' => $this->course->id]);

        $this->assertCount(1, $this->run_task());
    }

    /**
     * Nothing if the teacher did not ask or NexusAI is off in the course.
     */
    public function test_not_asked_or_course_off(): void {
        $this->exam([], 0);
        $this->assertCount(0, $this->run_task());

        $quiz = $this->exam();
        local\course_guard::set_enabled((int) $this->course->id, false);
        $this->assertCount(0, $this->run_task());
        $this->assertSame(1, (int) $this->row($quiz)->notifystudents);
    }

    /**
     * A closed or deleted quiz is not announced and stops being pending.
     */
    public function test_closed_or_deleted_quiz_is_dropped(): void {
        global $DB;
        $closed = $this->exam(['timeclose' => time() - HOURSECS]);
        $deleted = $this->exam();
        $DB->set_field('course_modules', 'deletioninprogress', 1, ['id' => $deleted->cmid]);
        rebuild_course_cache($this->course->id, true);

        $this->assertCount(0, $this->run_task());

        foreach ([$closed, $deleted] as $quiz) {
            $this->assertSame(0, (int) $this->row($quiz)->notifystudents);
            $this->assertNull($this->row($quiz)->timenotified);
        }
    }

    /**
     * Only students of the required group are told.
     */
    public function test_group_restriction(): void {
        $gen = $this->getDataGenerator();
        $group = $gen->create_group(['courseid' => $this->course->id]);
        $member = $gen->create_and_enrol($this->course, 'student');
        $gen->create_group_member(['groupid' => $group->id, 'userid' => $member->id]);
        $this->exam(['availability' => json_encode(
            \core_availability\tree::get_root_json([\availability_group\condition::get_json((int) $group->id)])
        )]);

        $messages = $this->run_task();

        $this->assertCount(1, $messages);
        $this->assertSame((int) $member->id, (int) $messages[0]->useridto);
    }

    /**
     * A restriction that keeps everybody out, here a date, leaves the notice pending.
     */
    public function test_restriction_for_everybody_waits(): void {
        $quiz = $this->exam(['availability' => json_encode(
            \core_availability\tree::get_root_json([\availability_date\condition::get_json('>=', time() + DAYSECS)])
        )]);

        $this->assertCount(0, $this->run_task());
        $this->assertNull($this->row($quiz)->timenotified);
    }

    /**
     * An exam with nobody to tell is only evaluated again when the cache expires.
     */
    public function test_nobody_to_notify_is_retried_later(): void {
        global $DB;
        $quiz = $this->exam(['availability' => json_encode(
            \core_availability\tree::get_root_json([\availability_date\condition::get_json('>=', time() + DAYSECS)])
        )]);
        $this->assertCount(0, $this->run_task());

        $DB->set_field('course_modules', 'availability', null, ['id' => $quiz->cmid]);
        rebuild_course_cache($this->course->id, true);
        $this->assertCount(0, $this->run_task());

        // Stands for those 15 minutes going by.
        \cache::make('local_nexusai', 'examnorecipients')->purge();
        $this->assertCount(1, $this->run_task());
    }
}
