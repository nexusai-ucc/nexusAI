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
 * Tests for calendar reminders with the current event data (CAL-08, issue #739).
 *
 * @package    local_nexusai
 * @category   test
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai;

use local_nexusai\local\calendar_store;
use local_nexusai\task\send_calendar_alerts;

/**
 * Covers what send_calendar_alerts sends after the event changes.
 *
 * @covers \local_nexusai\local\calendar_store
 * @covers \local_nexusai\task\send_calendar_alerts
 */
final class calendar_alerts_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Student. */
    private \stdClass $student;

    /**
     * A course with NexusAI on and one student.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->dirroot . '/calendar/lib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enabled', 1, 'local_nexusai');
        set_config('default_course_enabled', 1, 'local_nexusai');
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
    }

    /**
     * A course event with a 3-day reminder of the student, saved with a stale name and date.
     *
     * @param int $timestart Real start of the event.
     * @param array $event Other event fields.
     * @return int Event id.
     */
    private function event_with_reminder(int $timestart, array $event = []): int {
        $eventid = (int) $this->getDataGenerator()->create_event($event + [
            'courseid' => $this->course->id,
            'eventtype' => 'course',
            'name' => 'New name',
            'timestart' => $timestart,
        ])->id;
        calendar_store::save((int) $this->student->id, (int) $this->course->id, $eventid, 'Old name', time() + DAYSECS, 3);
        return $eventid;
    }

    /**
     * Runs the task and returns what it sent.
     *
     * @return array Messages.
     */
    private function run_task(): array {
        $sink = $this->redirectMessages();
        (new send_calendar_alerts())->execute();
        $messages = $sink->get_messages();
        $sink->close();
        return $messages;
    }

    /**
     * The date and name of the event decide, not the saved copy; a sent reminder is not repeated.
     */
    public function test_uses_the_current_date_and_name(): void {
        global $DB;
        $eventid = $this->event_with_reminder(time() + 10 * DAYSECS);
        $this->assertCount(0, $this->run_task());

        $DB->set_field('event', 'timestart', time() + 2 * DAYSECS, ['id' => $eventid]);
        $messages = $this->run_task();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('New name', $messages[0]->subject);

        $DB->set_field('event', 'timestart', time() + DAYSECS, ['id' => $eventid]);
        $this->assertCount(0, $this->run_task());
    }

    /**
     * A deleted event sends nothing and its reminder is removed.
     */
    public function test_deleted_event_removes_the_reminder(): void {
        global $DB;
        $eventid = $this->event_with_reminder(time() + DAYSECS);
        \calendar_event::load($eventid)->delete();

        $this->assertCount(0, $this->run_task());
        $this->assertSame(0, $DB->count_records('local_nexusai_cal_alerts'));
    }

    /**
     * A hidden event waits until it is shown.
     */
    public function test_hidden_event_stays_pending(): void {
        global $DB;
        $eventid = $this->event_with_reminder(time() + DAYSECS, ['visible' => 0]);
        $DB->set_field('event', 'visible', 0, ['id' => $eventid]);
        $this->assertCount(0, $this->run_task());

        $DB->set_field('event', 'visible', 1, ['id' => $eventid]);
        $this->assertCount(1, $this->run_task());
    }

    /**
     * Nothing is sent for an event that already started, or that belongs to another course.
     */
    public function test_past_and_foreign_events_send_nothing(): void {
        $this->event_with_reminder(time() - MINSECS);
        $other = $this->getDataGenerator()->create_course();
        $this->event_with_reminder(time() + DAYSECS, ['courseid' => $other->id]);

        $this->assertCount(0, $this->run_task());
    }

    /**
     * A student with a quiz extension keeps the reminder of their own event, and nobody else gets it.
     */
    public function test_user_override_of_a_quiz(): void {
        global $DB;
        $quiz = $this->getDataGenerator()->create_module(
            'quiz',
            ['course' => $this->course->id, 'name' => 'Midterm', 'timeclose' => time() + 10 * DAYSECS]
        );
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $record = $DB->get_record('quiz', ['id' => $quiz->id], '*', MUST_EXIST);
        $record->cmid = $quiz->cmid;
        $manager = new \mod_quiz\local\override_manager($record, \context_module::instance($quiz->cmid));
        $manager->save_override(['userid' => $this->student->id, 'timeclose' => time() + DAYSECS]);

        $event = $DB->get_record('event', ['modulename' => 'quiz', 'userid' => $this->student->id], '*', MUST_EXIST);
        $this->assertSame(0, (int) $event->courseid);
        foreach ([$this->student, $other] as $user) {
            calendar_store::save((int) $user->id, (int) $this->course->id, (int) $event->id, 'Midterm', 0, 3);
        }

        $messages = $this->run_task();

        $this->assertCount(1, $messages);
        $this->assertSame((int) $this->student->id, (int) $messages[0]->useridto);
    }

    /**
     * A group event is only announced to members of the group.
     */
    public function test_group_event_needs_membership(): void {
        $group = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $this->event_with_reminder(time() + DAYSECS, ['eventtype' => 'group', 'groupid' => $group->id]);
        $this->assertCount(0, $this->run_task());

        $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $this->student->id]);
        $this->assertCount(1, $this->run_task());
    }
}
