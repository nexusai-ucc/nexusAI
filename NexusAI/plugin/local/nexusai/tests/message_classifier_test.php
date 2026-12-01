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
 * Tests of the classification of chat questions with their context (ASIST-07).
 *
 * @package    local_nexusai
 * @category   test
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai;

use local_nexusai\external\backend_client;
use local_nexusai\local\chat_store;
use local_nexusai\local\chat_turn;
use local_nexusai\local\course_analytics;
use local_nexusai\local\data_cleanup;
use local_nexusai\local\message_classifier;
use local_nexusai\local\sse_relay;

/**
 * Covers what is sent to classify, what is stored and what the teacher's panel shows.
 *
 * @covers \local_nexusai\local\message_classifier
 * @covers \local_nexusai\task\classify_messages
 * @covers \local_nexusai\local\course_analytics
 * @covers \local_nexusai\local\chat_turn
 * @covers \local_nexusai\local\chat_store
 * @covers \local_nexusai\local\privacy_store
 * @covers \local_nexusai\external\analytics_faq_topics
 */
final class message_classifier_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Student. */
    private \stdClass $student;

    /** @var array[] Requests the fake backend got. */
    private array $requests = [];

    /**
     * A course with NexusAI on and a student.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('enabled', 1, 'local_nexusai');
        set_config('default_course_enabled', 1, 'local_nexusai');
        $this->course = $this->getDataGenerator()->create_course(['fullname' => 'Análisis']);
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($this->student);
        $this->requests = [];
    }

    /**
     * Asks a question and stores its answer.
     *
     * @param string $question Question.
     * @param string $answer Answer.
     * @param string|null $session Conversation, or null for a new one.
     * @param string|null $standalone Standalone version returned by the backend.
     * @return chat_turn
     */
    private function ask(
        string $question,
        string $answer = 'respuesta',
        ?string $session = null,
        ?string $standalone = null
    ): chat_turn {
        $turn = new chat_turn((int) $this->student->id, (int) $this->course->id, $question, $session, false);
        $turn->finish($answer, ['standalone_question' => $standalone, 'gap' => ['is_gap' => true]], 'stream', false);
        return $turn;
    }

    /**
     * A backend client that records each request and answers with a callback.
     *
     * @param callable $reply fn(array $message, array $topics): ?array, the result of a question without its id.
     * @return backend_client
     */
    private function backend(callable $reply): backend_client {
        $client = $this->getMockBuilder(backend_client::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['classify_messages'])
            ->getMock();
        $client->method('classify_messages')->willReturnCallback(
            function (int $courseid, string $coursename, array $topics, array $messages) use ($reply): array {
                $this->requests[] = ['course' => $coursename, 'topics' => $topics, 'messages' => $messages];
                $results = [];
                foreach ($messages as $message) {
                    $result = $reply($message, $topics);
                    if ($result !== null) {
                        $results[] = $result + ['id' => $message['id'], 'followup' => 'none',
                            'topic_id' => null, 'new_topic' => null];
                    }
                }
                return ['course_id' => $courseid, 'results' => $results];
            }
        );
        return $client;
    }

    /**
     * Classifies the course with the fake backend.
     *
     * @param callable $reply See backend().
     * @return int Questions classified.
     */
    private function classify(callable $reply): int {
        return message_classifier::classify_course((int) $this->course->id, $this->backend($reply));
    }

    /**
     * A stored message.
     *
     * @param chat_turn $turn Turn.
     * @return \stdClass
     */
    private function stored(chat_turn $turn): \stdClass {
        global $DB;
        return $DB->get_record('local_nexusai_messages', ['id' => $turn->question->id], '*', MUST_EXIST);
    }

    /**
     * The standalone question is stored and used for the unanswered questions; the student's message stays.
     */
    public function test_standalone_question_is_stored_and_used_for_the_gap(): void {
        global $DB;
        $turn = $this->ask('explicamelo mejor', 'r', null, ' Explicame qué es una derivada ');

        $this->assertSame('explicamelo mejor', $this->stored($turn)->content);
        $this->assertSame('Explicame qué es una derivada', $this->stored($turn)->standalone);
        $this->assertSame('Explicame qué es una derivada', $DB->get_field('local_nexusai_gaps', 'question', []));
        $this->assertSame('explicamelo mejor', chat_store::history((int) $turn->session->id)[0]['content']);
    }

    /**
     * An older backend returns no standalone question, or it may come empty or not be text.
     *
     * @dataProvider unusable_standalone_provider
     * @param array $done What the backend returned.
     */
    public function test_without_a_standalone_question_the_original_is_used(array $done): void {
        global $DB;
        $turn = new chat_turn((int) $this->student->id, (int) $this->course->id, 'Bayes', null, false);
        $turn->finish('r', $done + ['gap' => ['is_gap' => true]], 'stream', false);

        $this->assertNull($this->stored($turn)->standalone);
        $this->assertSame('Bayes', $DB->get_field('local_nexusai_gaps', 'question', []));
    }

    /**
     * Cases of test_without_a_standalone_question_the_original_is_used().
     *
     * @return array
     */
    public static function unusable_standalone_provider(): array {
        return [
            'missing' => [[]],
            'null' => [['standalone_question' => null]],
            'empty' => [['standalone_question' => '  ']],
            'not text' => [['standalone_question' => ['x']]],
        ];
    }

    /**
     * The standalone question stays on the server: the browser does not get it.
     */
    public function test_relay_does_not_send_the_standalone_question_to_the_browser(): void {
        $turn = new chat_turn((int) $this->student->id, (int) $this->course->id, 'otro', null, false);
        $out = '';
        $relay = new sse_relay($turn, function (string $bytes) use (&$out): void {
            $out .= $bytes;
        });
        $relay->write('data: ' . json_encode(['type' => 'done', 'standalone_question' => 'SECRETA']) . "\n\n");

        $this->assertStringNotContainsString('SECRETA', $out);
        $this->assertSame('SECRETA', $this->stored($turn)->standalone);
    }

    /**
     * A question goes with its conversation and its own answer, cut to size. The first one goes without its answer.
     */
    public function test_questions_are_sent_with_their_context(): void {
        $first = $this->ask('qué es una derivada?', str_repeat('a', 1000));
        $this->ask('explicamelo mejor', str_repeat('b', 1000), $first->session->uuid, 'Explicame qué es una derivada');
        $this->ask('de otra conversación');

        $this->assertSame(3, $this->classify(fn() => ['category' => 'academic', 'new_topic' => 'Derivadas']));

        $this->assertCount(1, $this->requests);
        $this->assertSame('Análisis', $this->requests[0]['course']);
        [$one, $two, $three] = $this->requests[0]['messages'];
        $this->assertSame(['id' => (int) $first->question->id, 'question' => 'qué es una derivada?'], $one);
        $this->assertSame('Explicame qué es una derivada', $two['standalone_question']);
        $this->assertSame([
            ['role' => 'user', 'content' => 'qué es una derivada?'],
            ['role' => 'assistant', 'content' => str_repeat('a', message_classifier::HISTORY_CHARS)],
        ], $two['history']);
        $this->assertSame(str_repeat('b', message_classifier::ANSWER_CHARS), $two['answer']);
        $this->assertSame(['id', 'question'], array_keys($three));
    }

    /**
     * Later batches reuse the topics: by id, or by name whatever its case. Nothing is classified twice.
     */
    public function test_topics_are_reused_and_questions_are_classified_once(): void {
        global $DB;
        for ($i = 0; $i < message_classifier::BATCH_SIZE + 1; $i++) {
            $this->ask("pregunta $i");
        }
        $reply = static fn(array $message, array $topics) => $topics
            ? ['category' => 'academic', 'topic_id' => $topics[0]['id']]
            : ['category' => 'academic', 'new_topic' => 'Derivadas'];
        $this->assertSame(message_classifier::BATCH_SIZE + 1, $this->classify($reply));
        $this->assertCount(2, $this->requests);
        $this->assertSame([], $this->requests[0]['topics']);
        $this->assertSame('Derivadas', $this->requests[1]['topics'][0]['name']);

        $this->ask('una más');
        $this->classify(fn() => ['category' => 'academic', 'new_topic' => ' DERIVADAS ']);
        $this->assertSame(1, $DB->count_records('local_nexusai_topics'));
        $this->assertCount(1, $this->requests[2]['messages']);

        $this->assertSame(0, $this->classify($reply));
        $this->assertCount(3, $this->requests);
        $this->assertSame([], message_classifier::pending_courses());
    }

    /**
     * A question without a valid result is sent again by itself, and is left as unclear after the last attempt.
     */
    public function test_invalid_results_are_retried_alone_and_then_left_as_unclear(): void {
        $bad = [
            $this->ask('sin resultado'),
            $this->ask('categoría inventada'),
            $this->ask('sin tema'),
            $this->ask('tema de otro curso'),
        ];
        $good = $this->ask('buena');
        $foreign = $this->foreign_topic();
        $reply = static function (array $message) use ($foreign): ?array {
            return [
                'sin resultado' => null,
                'categoría inventada' => ['category' => 'otra'],
                'sin tema' => ['category' => 'academic', 'new_topic' => '  '],
                'tema de otro curso' => ['category' => 'academic', 'topic_id' => $foreign],
                'buena' => ['category' => 'offtopic'],
            ][$message['question']];
        };

        $this->assertSame(1, $this->classify($reply));
        $this->assertSame('offtopic', $this->stored($good)->category);
        $this->assertNull($this->stored($bad[0])->category);

        $this->classify($reply);
        $this->assertSame([5, 1, 1, 1, 1], array_map(static fn($r) => count($r['messages']), $this->requests));

        $this->classify($reply);
        foreach ($bad as $turn) {
            $this->assertSame('unclear', $this->stored($turn)->category);
            $this->assertNull($this->stored($turn)->topicid);
        }
        $this->assertSame([], message_classifier::pending_courses());
    }

    /**
     * A topic of another course.
     *
     * @return int Topic id.
     */
    private function foreign_topic(): int {
        global $DB;
        return (int) $DB->insert_record('local_nexusai_topics', ['uuid' => \core\uuid::generate(),
            'courseid' => $this->getDataGenerator()->create_course()->id, 'name' => 'Ajeno', 'namehash' => 'x',
            'timecreated' => time()]);
    }

    /**
     * A failed request is not an attempt: with the backend down for hours, no question is left as unclear.
     */
    public function test_a_failed_request_is_not_an_attempt(): void {
        $turn = $this->ask('pregunta');
        for ($i = 0; $i <= message_classifier::MAX_ATTEMPTS; $i++) {
            try {
                $this->classify(static function (): array {
                    throw new \moodle_exception('errorbackend', 'local_nexusai');
                });
                $this->fail('The failure should reach the task.');
            } catch (\moodle_exception $e) {
                $this->assertSame('errorbackend', $e->errorcode);
            }
        }
        $this->assertNull($this->stored($turn)->category);
        $this->assertSame(0, (int) $this->stored($turn)->classifyattempts);
    }

    /**
     * One question the provider always rejects does not stop the others, even in the only batch.
     */
    public function test_a_rejected_question_does_not_stop_the_others(): void {
        $bad = $this->ask('RECHAZADA');
        $good = [];
        for ($i = 0; $i < message_classifier::BATCH_SIZE + 3; $i++) {
            $good[] = $this->ask("pregunta $i");
        }
        $reply = static function (array $message): array {
            if ($message['question'] === 'RECHAZADA') {
                throw new \moodle_exception('errorbackend', 'local_nexusai');
            }
            return ['category' => 'conversation'];
        };

        $this->assertSame(count($good), $this->classify($reply));
        foreach ($good as $turn) {
            $this->assertSame('conversation', $this->stored($turn)->category);
        }
        $this->assertNull($this->stored($bad)->category);
        $this->assertSame(1, (int) $this->stored($bad)->classifyattempts);

        // By itself there is nothing to tell it from an outage; with another question there is.
        for ($i = 0; $i < message_classifier::MAX_ATTEMPTS - 1; $i++) {
            $this->ask("otra $i");
            $this->classify($reply);
        }
        $this->assertSame('unclear', $this->stored($bad)->category);
    }

    /**
     * An outage in the middle of a run counts no attempts, and the requests stop.
     *
     * @dataProvider outage_provider
     * @param string $errorcode Error the client throws.
     * @param int $requests Requests expected, the one that works included.
     */
    public function test_an_outage_midway_counts_no_attempts(string $errorcode, int $requests): void {
        global $DB;
        for ($i = 0; $i < 2 * message_classifier::BATCH_SIZE; $i++) {
            $this->ask("pregunta $i");
        }
        try {
            $this->classify(function () use ($errorcode): array {
                if (count($this->requests) > 1) {
                    throw new \moodle_exception($errorcode, 'local_nexusai');
                }
                return ['category' => 'conversation'];
            });
            $this->fail('The failure should reach the task.');
        } catch (\moodle_exception $e) {
            $this->assertSame($errorcode, $e->errorcode);
        }
        $this->assertCount($requests, $this->requests);
        $this->assertSame(0, $DB->count_records_select('local_nexusai_messages', 'classifyattempts > 0'));
        $this->assertSame(
            message_classifier::BATCH_SIZE,
            $DB->count_records('local_nexusai_messages', ['category' => 'conversation'])
        );
    }

    /**
     * Cases of test_an_outage_midway_counts_no_attempts().
     *
     * @return array
     */
    public static function outage_provider(): array {
        return [
            'error response' => ['errorbackend', 1 + message_classifier::MAX_FAILURES],
            'no connection' => ['errorbackendunreachable', 2],
        ];
    }

    /**
     * The requests of a run are limited.
     */
    public function test_requests_are_limited(): void {
        for ($i = 0; $i < 2 * message_classifier::BATCH_SIZE; $i++) {
            $this->ask("pregunta $i");
        }
        $requests = 1;
        $client = $this->backend(fn() => ['category' => 'conversation']);
        $classified = message_classifier::classify_course((int) $this->course->id, $client, $requests);

        $this->assertSame(message_classifier::BATCH_SIZE, $classified);
        $this->assertSame(0, $requests);
    }

    /**
     * With the backend down the task ends without an error, so Moodle does not delay the next
     * run, and it starts with the courses the last run did not reach.
     */
    public function test_task_does_not_fail_and_takes_turns(): void {
        global $DB;
        set_config('api_endpoint', 'http://127.0.0.1:9', 'local_nexusai');
        set_config('api_key', 'test-key', 'local_nexusai');
        set_config('shared_secret', 'test-secret', 'local_nexusai');
        $courses = [];
        for ($i = 0; $i < task\classify_messages::MAX_FAILURES + 1; $i++) {
            $this->course = $this->getDataGenerator()->create_course();
            $this->getDataGenerator()->enrol_user($this->student->id, $this->course->id, 'student');
            $this->ask('hola');
            $courses[] = (int) $this->course->id;
        }
        $pattern = implode('.*', array_map(static fn($id) => "Course $id: classification failed", [
            $courses[0], $courses[1], $courses[2], $courses[3], $courses[0], $courses[1],
        ]));
        $this->expectOutputRegex("/$pattern/s");
        (new task\classify_messages())->execute();
        $this->assertSame((string) $courses[2], get_config('local_nexusai', 'classify_lastcourse'));
        (new task\classify_messages())->execute();
        $this->assertSame(0, $DB->count_records_select('local_nexusai_messages', 'classifyattempts > 0'));
    }

    /**
     * Deleting a conversation leaves in the unanswered questions only what the student wrote.
     */
    public function test_deleting_a_conversation_removes_its_context_from_the_gaps(): void {
        global $DB;
        $turn = new chat_turn((int) $this->student->id, (int) $this->course->id, 'y en mi caso?', null, false);
        $turn->finish('r', ['standalone_question' => 'DATO PERSONAL',
            'gap' => ['is_gap' => true, 'embedding' => [0.5]]], 'stream', false);
        $other = $this->ask('otra', 'r', null, 'Otra completa');
        $this->assertSame(1, $DB->count_records('local_nexusai_gaps', ['messageid' => $turn->question->id]));

        chat_store::delete_session((int) $this->student->id, $turn->session->uuid);

        $gaps = array_values($DB->get_records('local_nexusai_gaps', null, 'id'));
        $this->assertSame('y en mi caso?', $gaps[0]->question);
        $this->assertSame(local\store_util::question_hash('y en mi caso?'), $gaps[0]->questionhash);
        $this->assertNull($gaps[0]->embedding);
        $this->assertNull($gaps[0]->messageid);
        $this->assertSame('Otra completa', $gaps[1]->question);

        local\privacy_store::delete((int) $this->student->id, (int) $this->course->id);
        $this->assertSame('otra', $DB->get_field('local_nexusai_gaps', 'question', ['id' => $gaps[1]->id]));
    }

    /**
     * The student's own export includes what was stored about their questions.
     */
    public function test_self_service_export_includes_the_classification(): void {
        $this->ask('explicamelo mejor', 'r', null, 'Explicame qué es una derivada');
        $this->classify(fn() => ['category' => 'academic', 'followup' => 'clarification', 'new_topic' => 'Derivadas']);

        $export = \core_external\external_api::clean_returnvalue(
            external\privacy_export::execute_returns(),
            external\privacy_export::execute((int) $this->course->id)
        );
        $question = $export['messages'][0];
        $this->assertSame(
            ['Explicame qué es una derivada', 'academic', 'clarification', 'Derivadas'],
            [$question['standalone'], $question['category'], $question['followup'], $question['topic']]
        );
        $this->assertNull($export['messages'][1]['category']);
    }

    /**
     * Questions without an answer, or older than what the panel shows, are not sent.
     */
    public function test_unanswered_and_old_questions_are_not_pending(): void {
        global $DB;
        new chat_turn((int) $this->student->id, (int) $this->course->id, 'sin respuesta', null, false);
        $this->assertSame([], message_classifier::pending_courses());

        $this->ask('vieja');
        $this->assertSame([(int) $this->course->id], message_classifier::pending_courses());
        $DB->set_field('local_nexusai_interactions', 'timecreated', time() - 366 * DAYSECS);
        $this->assertSame([], message_classifier::pending_courses());
    }

    /**
     * The task classifies with the system role, and skips courses with NexusAI off.
     */
    public function test_task_classifies_only_courses_with_nexusai_on(): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/filelib.php');
        set_config('api_endpoint', 'http://backend.test', 'local_nexusai');
        set_config('api_key', 'test-key', 'local_nexusai');
        set_config('shared_secret', 'test-secret', 'local_nexusai');
        $turn = $this->ask('hola');
        $task = new task\classify_messages();

        local\course_guard::set_enabled((int) $this->course->id, false);
        $task->execute();
        $this->assertNull($this->stored($turn)->category);

        local\course_guard::set_enabled((int) $this->course->id, true);
        \curl::mock_response(json_encode(['results' => [['id' => (int) $turn->question->id,
            'category' => 'conversation', 'followup' => 'none', 'topic_id' => null, 'new_topic' => null]]]));
        $this->expectOutputRegex('/1 questions classified/');
        $task->execute();
        $this->assertSame('conversation', $this->stored($turn)->category);
        $this->assertSame(0, $DB->count_records('local_nexusai_topics'));
    }

    /**
     * The panel shows the stored topics, always the same, and only counts the other messages.
     */
    public function test_panel_reads_the_stored_classification(): void {
        $first = $this->ask('qué es una derivada?');
        $this->ask('qué es una derivada?');
        $this->ask('explicamelo mejor', 'r', $first->session->uuid, 'Explicame qué es una derivada');
        $this->ask('y otro?', 'r', $first->session->uuid);
        $this->ask('qué es una matriz?');
        $this->ask('INSULTO');
        $this->ask('gracias');
        $this->ask('no entendí');
        $this->classify(static fn(array $message) => [
            'qué es una derivada?' => ['category' => 'academic', 'new_topic' => 'Derivadas'],
            'explicamelo mejor' => ['category' => 'academic', 'new_topic' => 'Derivadas', 'followup' => 'clarification'],
            'y otro?' => ['category' => 'academic', 'new_topic' => 'Derivadas', 'followup' => 'followup'],
            'qué es una matriz?' => ['category' => 'academic', 'new_topic' => 'Matrices'],
            'INSULTO' => ['category' => 'inappropriate'],
            'gracias' => ['category' => 'conversation'],
            'no entendí' => ['category' => 'nocontext'],
        ][$message['question']]);
        $this->ask('pendiente');

        $this->setAdminUser();
        $courseid = (int) $this->course->id;
        // There is no backend configured: reading the panel cannot call it.
        $result = \core_external\external_api::clean_returnvalue(
            external\analytics_faq_topics::execute_returns(),
            external\analytics_faq_topics::execute($courseid)
        );
        $this->assertSame([
            ['topic' => 'Derivadas', 'count' => 4, 'clarifications' => 1,
                'example_questions' => ['qué es una derivada?', 'Explicame qué es una derivada']],
            ['topic' => 'Matrices', 'count' => 1, 'clarifications' => 0, 'example_questions' => ['qué es una matriz?']],
        ], $result['topics']);
        $this->assertSame(5, $result['total_questions']);
        $this->assertSame(
            [1, 0, 1, 1, 0, 1],
            array_map(static fn($k) => $result[$k], ['pending', 'offtopic', 'conversation', 'inappropriate',
                'unclear', 'nocontext'])
        );
        $this->assertStringNotContainsString('INSULTO', json_encode($result));
        $this->assertSame($result, external\analytics_faq_topics::execute($courseid));

        $questions = array_column(course_analytics::question_counts($courseid, 0), 'question');
        $this->assertNotContains('insulto', $questions);
        $this->assertNotContains('explicamelo mejor', $questions);
        $this->assertContains('explicame qué es una derivada', $questions);
    }

    /**
     * Topics go when their last question is deleted, and with their course.
     */
    public function test_unused_topics_are_deleted(): void {
        global $DB;
        $foreign = $this->foreign_topic();
        $one = $this->ask('una');
        $this->ask('dos');
        $this->classify(fn($message) => ['category' => 'academic', 'new_topic' => $message['question']]);
        chat_store::delete_session((int) $this->student->id, $one->session->uuid);

        message_classifier::delete_unused_topics();
        $this->assertFalse($DB->record_exists('local_nexusai_topics', ['id' => $foreign]));
        $this->assertSame(['dos'], $DB->get_fieldset_select('local_nexusai_topics', 'name', ''));

        data_cleanup::delete_course((int) $this->course->id);
        $this->assertSame(0, $DB->count_records('local_nexusai_topics'));
    }
}
