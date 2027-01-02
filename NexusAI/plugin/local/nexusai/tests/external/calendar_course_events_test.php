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
 * Tests for local_nexusai_calendar_course_events (CAL-04 #319, CAL-08 #739).
 *
 * @package    local_nexusai
 * @category   test
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai\external;

use core_external\external_api;

/**
 * Covers which course notices and quiz openings each user gets.
 *
 * @covers \local_nexusai\external\calendar_course_events
 */
final class calendar_course_events_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Student. */
    private \stdClass $student;

    /**
     * A course with NexusAI on and one student, with the admin logged in to create content.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/calendar/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'local_nexusai');
        set_config('default_course_enabled', 1, 'local_nexusai');
        set_config('enableavailability', 1);
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
    }

    /**
     * A quiz of the course that opens tomorrow and closes the day after, unless told otherwise.
     *
     * @param array $fields Quiz and activity fields.
     * @return \stdClass The quiz, with cmid.
     */
    private function quiz(array $fields = []): \stdClass {
        return $this->getDataGenerator()->create_module('quiz', $fields + [
            'course' => $this->course->id,
            'name' => 'Midterm',
            'timeopen' => time() + DAYSECS,
            'timeclose' => time() + 2 * DAYSECS,
        ]);
    }

    /**
     * A calendar event of the course, tomorrow unless told otherwise.
     *
     * @param string $name Name.
     * @param array $fields Other fields.
     * @return int Event id.
     */
    private function event(string $name, array $fields = []): int {
        return (int) $this->getDataGenerator()->create_event($fields + [
            'name' => $name,
            'courseid' => $this->course->id,
            'eventtype' => 'course',
            'timestart' => time() + DAYSECS,
        ])->id;
    }

    /**
     * Calls the web service as a user, over the next 30 days unless told otherwise.
     *
     * @param \stdClass $user User.
     * @param int|null $start Start of the window.
     * @param int|null $end End of the window.
     * @return array Events, after the return value check.
     */
    private function fetch(\stdClass $user, ?int $start = null, ?int $end = null): array {
        $this->setUser($user);
        $result = calendar_course_events::execute(
            (int) $this->course->id,
            $start ?? time(),
            $end ?? time() + 30 * DAYSECS
        );
        $result = external_api::clean_returnvalue(calendar_course_events::execute_returns(), $result);
        $this->setAdminUser();
        return $result['events'];
    }

    /**
     * A quiz with both dates gives its opening, and course notices come with it, in order.
     */
    public function test_quiz_opening_and_course_notice(): void {
        $quiz = $this->quiz();
        $notice = $this->event('Holiday', ['timestart' => time() + HOURSECS]);

        $events = $this->fetch($this->student);

        $this->assertCount(2, $events);
        $this->assertSame($notice, $events[0]['id']);
        $this->assertSame('course', $events[0]['component']);
        $this->assertStringContainsString('/calendar/view.php?view=day', $events[0]['url']);
        $this->assertSame('mod_quiz', $events[1]['component']);
        $this->assertSame((int) $quiz->timeopen, $events[1]['timestart']);
        $this->assertStringContainsString('/mod/quiz/view.php?id=' . $quiz->cmid, $events[1]['url']);
    }

    /**
     * Hidden and restricted quizzes do not show.
     */
    public function test_hidden_or_restricted_quiz(): void {
        $this->quiz(['visible' => 0]);
        $this->quiz(['availability' => json_encode(
            \core_availability\tree::get_root_json([\availability_date\condition::get_json('>=', time() + DAYSECS)])
        )]);

        $this->assertSame([], $this->fetch($this->student));
    }

    /**
     * Other courses, other groups and personal events stay out; the user's group does not.
     */
    public function test_other_courses_and_groups(): void {
        $gen = $this->getDataGenerator();
        $other = $gen->create_course();
        $gen->enrol_user($this->student->id, $other->id, 'student');
        $this->quiz(['course' => $other->id]);
        $this->event('Other course', ['courseid' => $other->id]);
        $this->event('Personal', ['eventtype' => 'user', 'userid' => $this->student->id]);
        $mine = $gen->create_group(['courseid' => $this->course->id]);
        $theirs = $gen->create_group(['courseid' => $this->course->id]);
        $gen->create_group_member(['groupid' => $mine->id, 'userid' => $this->student->id]);
        $expected = $this->event('My group', ['eventtype' => 'group', 'groupid' => $mine->id]);
        $this->event('Their group', ['eventtype' => 'group', 'groupid' => $theirs->id]);

        $this->assertSame([$expected], array_column($this->fetch($this->student), 'id'));
    }

    /**
     * A student with an override sees their own opening instead of the general one.
     */
    public function test_user_override(): void {
        global $DB;
        $quiz = $this->quiz();
        $classmate = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $record = $DB->get_record('quiz', ['id' => $quiz->id], '*', MUST_EXIST);
        $record->cmid = $quiz->cmid;
        $own = time() + HOURSECS;
        $manager = new \mod_quiz\local\override_manager($record, \context_module::instance($quiz->cmid));
        $manager->save_override(['userid' => $this->student->id, 'timeopen' => $own]);

        $this->assertSame([$own], array_column($this->fetch($this->student), 'timestart'));
        $this->assertSame([(int) $quiz->timeopen], array_column($this->fetch($classmate), 'timestart'));
    }

    /**
     * Events outside the window stay out, and the window is capped at 120 days.
     */
    public function test_window(): void {
        $this->event('Past', ['timestart' => time() - DAYSECS]);
        $near = $this->event('Near');
        $later = $this->event('Later', ['timestart' => time() + 100 * DAYSECS]);
        $this->event('Too far', ['timestart' => time() + 130 * DAYSECS]);

        $this->assertSame([$near], array_column($this->fetch($this->student), 'id'));
        $all = $this->fetch($this->student, time(), time() + 365 * DAYSECS);
        $this->assertSame([$near, $later], array_column($all, 'id'));
    }

    /**
     * A user who is not enrolled is rejected.
     */
    public function test_not_enrolled(): void {
        $outsider = $this->getDataGenerator()->create_user();

        $this->expectException(\require_login_exception::class);
        $this->fetch($outsider);
    }
}
