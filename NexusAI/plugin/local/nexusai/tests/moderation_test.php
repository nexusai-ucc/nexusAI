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
 * Tests for the chat questions rejected by the backend's moderation (DEF-11).
 *
 * @package    local_nexusai
 * @category   test
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai;

use local_nexusai\external\backend_client;
use local_nexusai\local\chat_turn;
use local_nexusai\local\data_cleanup;
use local_nexusai\local\moderation;
use local_nexusai\local\moderation_exception;

/**
 * Tests for the chat questions rejected by the backend's moderation.
 *
 * @covers \local_nexusai\local\moderation
 * @covers \local_nexusai\local\moderation_exception
 * @covers \local_nexusai\local\chat_turn
 * @covers \local_nexusai\local\chat_store
 * @covers \local_nexusai\local\data_cleanup
 * @covers \local_nexusai\external\analytics_dashboard
 * @covers \local_nexusai\external\backend_client::response_error
 */
final class moderation_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Student. */
    private \stdClass $student;

    /**
     * A course with NexusAI on and a logged-in student.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_nexusai');
        set_config('default_course_enabled', 1, 'local_nexusai');
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($this->student);
    }

    /**
     * A question of the student in the course.
     *
     * @param string $question Text.
     * @param string|null $session Existing conversation, or null for a new one.
     * @return chat_turn
     */
    private function ask(string $question, ?string $session = null): chat_turn {
        return new chat_turn((int) $this->student->id, (int) $this->course->id, $question, $session, false);
    }

    /**
     * A client whose chat fails.
     *
     * @param \moodle_exception $error Error.
     * @return backend_client
     */
    private function failing_client(\moodle_exception $error): backend_client {
        $client = $this->createMock(backend_client::class);
        $client->method('chat')->willThrowException($error);
        return $client;
    }

    /**
     * Only a 400 with a known reason in the header is a rejection, in any letter case.
     */
    public function test_rejection_comes_from_the_header_of_a_400(): void {
        $blocked = ['X-NexusAI-Moderation' => 'content_blocked'];
        $this->assertSame(moderation::BLOCKED, moderation::rejection(400, $blocked));
        $this->assertSame(
            moderation::UNAVAILABLE,
            moderation::rejection(400, ['x-nexusai-moderation' => 'moderation_unavailable'])
        );

        $this->assertNull(moderation::rejection(400, []));
        $this->assertNull(moderation::rejection(400, ['x-nexusai-moderation' => 'other']));
        $this->assertNull(moderation::rejection(400, ['x-nexusai-moderation' => ['content_blocked', 'other']]));
        foreach ([0, 200, 429, 503] as $status) {
            $this->assertNull(moderation::rejection($status, $blocked));
        }
    }

    /**
     * A rejection keeps the error the frontend already shows; other errors do not change.
     */
    public function test_response_error_keeps_the_message(): void {
        $body = '{"detail":"No cumple las normas"}';
        $rejected = backend_client::response_error(400, $body, ['x-nexusai-moderation' => 'content_blocked']);
        $this->assertInstanceOf(moderation_exception::class, $rejected);
        $this->assertSame(moderation::BLOCKED, $rejected->rejection);

        $other = backend_client::response_error(400, $body, []);
        $this->assertNotInstanceOf(moderation_exception::class, $other);
        $this->assertSame('errorbackend', $rejected->errorcode);
        $this->assertSame($other->getMessage(), $rejected->getMessage());
    }

    /**
     * Regression of DEF-11: a blocked question does not come back as history, and
     * the earlier messages are kept.
     */
    public function test_def11_blocked_question_is_not_sent_as_history(): void {
        global $DB;
        $first = $this->ask('¿Qué es Bayes?');
        $first->finish('Un teorema', [], 'stream', false);
        $uuid = $first->session->uuid;

        $this->ask('bloqueada', $uuid)->reject(moderation::BLOCKED);

        $this->assertSame(2, $DB->count_records('local_nexusai_messages'));
        $this->assertSame(
            [['role' => 'user', 'content' => '¿Qué es Bayes?'], ['role' => 'assistant', 'content' => 'Un teorema']],
            $this->ask('Otra', $uuid)->payload()['history']
        );
    }

    /**
     * A conversation started by a rejected question is deleted with it.
     */
    public function test_new_conversation_is_deleted_with_the_question(): void {
        global $DB;
        $this->ask('bloqueada')->reject(moderation::BLOCKED);

        $this->assertSame(0, $DB->count_records('local_nexusai_messages'));
        $this->assertSame(0, $DB->count_records('local_nexusai_chat_sessions'));
    }

    /**
     * Without streaming, both reasons delete the question but only blocked
     * content is counted, and the student still gets the error.
     */
    public function test_non_streaming_chat_rejects_the_question(): void {
        global $DB;
        foreach ([moderation::UNAVAILABLE => 0, moderation::BLOCKED => 1] as $reason => $count) {
            try {
                $this->ask('rechazada')->ask($this->failing_client(new moderation_exception($reason, 'HTTP 400: x')));
                $this->fail('Expected the rejection.');
            } catch (moderation_exception $e) {
                $this->assertSame($reason, $e->rejection);
            }
            $this->assertSame(0, $DB->count_records('local_nexusai_messages'));
            $this->assertSame($count, moderation::count_blocks((int) $this->course->id, time()));
        }
    }

    /**
     * Any other error keeps the question, as before.
     */
    public function test_other_errors_keep_the_question(): void {
        global $DB;
        foreach ([429, 503] as $status) {
            try {
                $this->ask('Pregunta')->ask($this->failing_client(backend_client::response_error($status, 'x', [])));
                $this->fail('Expected the error.');
            } catch (\moodle_exception $e) {
                $this->assertSame('errorbackend', $e->errorcode);
            }
        }
        $this->assertSame(2, $DB->count_records('local_nexusai_messages', ['role' => 'user']));
        $this->assertSame(0, $DB->count_records('local_nexusai_mod_blocks'));
    }

    /**
     * The table cannot say who wrote a blocked question, what it said or at what time.
     */
    public function test_the_count_keeps_only_the_course_and_the_day(): void {
        global $DB;
        moderation::record_block((int) $this->course->id);

        $row = $DB->get_record('local_nexusai_mod_blocks', [], '*', MUST_EXIST);
        $this->assertEqualsCanonicalizing(['id', 'courseid', 'timeday'], array_keys((array) $row));
        $this->assertSame(0, (int) $row->timeday % DAYSECS);
    }

    /**
     * The dashboard counts the blocks of its course and period.
     */
    public function test_dashboard_counts_by_course_and_period(): void {
        global $DB;
        $cid = (int) $this->course->id;
        $other = (int) $this->getDataGenerator()->create_course()->id;
        moderation::record_block($cid);
        moderation::record_block($cid);
        moderation::record_block($other);
        $today = time() - time() % DAYSECS;
        $DB->insert_record('local_nexusai_mod_blocks', (object) ['courseid' => $cid, 'timeday' => $today - 20 * DAYSECS]);

        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);
        $this->assertSame(2, external\analytics_dashboard::execute($cid, 7)['blocked_messages']);
        $month = \core_external\external_api::clean_returnvalue(
            external\analytics_dashboard::execute_returns(),
            external\analytics_dashboard::execute($cid, 30)
        );
        $this->assertSame(3, $month['blocked_messages']);
    }

    /**
     * Students cannot see the count.
     */
    public function test_students_cannot_see_the_count(): void {
        $this->expectException(\required_capability_exception::class);
        external\analytics_dashboard::execute((int) $this->course->id);
    }

    /**
     * Deleting a course deletes its count and keeps the others.
     */
    public function test_course_deletion_removes_its_count(): void {
        global $DB;
        $other = (int) $this->getDataGenerator()->create_course()->id;
        moderation::record_block((int) $this->course->id);
        moderation::record_block($other);
        set_config('enabled', 0, 'local_nexusai');

        data_cleanup::delete_course((int) $this->course->id);

        $this->assertSame([$other], array_map('intval', $DB->get_fieldset_select('local_nexusai_mod_blocks', 'courseid', '1 = 1')));
    }
}
