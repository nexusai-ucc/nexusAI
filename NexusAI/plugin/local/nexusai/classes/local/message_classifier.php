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
 * Classifies the chat questions by topic, with the conversation around them (ASIST-07).
 *
 * Each question is classified once, after it was answered, and the result is stored
 * with the message. The teacher's panel only reads it (local\course_analytics), so
 * reloading the panel or changing the period never changes a classification.
 *
 * The backend gets the question, its standalone version when the chat wrote one, the
 * messages before it, the start of the answer and the topics the course already has.
 *
 * @package    local_nexusai
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai\local;

use local_nexusai\external\backend_client;

/**
 * Finds the questions not classified yet, sends them in batches and stores the result.
 */
class message_classifier {
    /** @var int Questions sent in one request (the backend's maximum). */
    const BATCH_SIZE = 10;

    /** @var int Questions of one course classified in one run. */
    const MAX_PER_COURSE = 100;

    /** @var int Requests in a row that may fail before a course is left for the next run. */
    const MAX_FAILURES = 4;

    /** @var int Times a question is sent before it is left as unclear. */
    const MAX_ATTEMPTS = 3;

    /** @var int Days back; the panel shows up to a year. */
    const MAX_DAYS = 365;

    /** @var int Topics sent to be reused, most used first (the backend's maximum). */
    const MAX_TOPICS = 80;

    /** @var int Longest topic name. */
    const MAX_TOPIC_CHARS = 80;

    /** @var int Previous messages sent with a question. */
    const HISTORY_MESSAGES = 4;

    /** @var int Characters of each previous message. */
    const HISTORY_CHARS = 300;

    /** @var int Characters of the question and of its standalone version. */
    const QUESTION_CHARS = 1000;

    /** @var int Characters of the answer. */
    const ANSWER_CHARS = 400;

    /** @var string[] Categories the backend returns. Only academic has a topic. */
    const CATEGORIES = ['academic', 'offtopic', 'conversation', 'inappropriate', 'unclear', 'nocontext'];

    /** @var string[] How a question relates to the conversation before it. */
    const FOLLOWUPS = ['none', 'followup', 'clarification'];

    /** @var string Tables and conditions of the questions not classified yet. */
    private const PENDING_SQL = "FROM {local_nexusai_interactions} i
        JOIN {local_nexusai_messages} m ON m.id = i.messageid
       WHERE m.category IS NULL AND m.role = :role AND i.timecreated >= :since";

    /**
     * Courses with questions not classified yet.
     *
     * @return int[] Course ids.
     */
    public static function pending_courses(): array {
        global $DB;
        return array_map('intval', $DB->get_fieldset_sql(
            'SELECT DISTINCT i.courseid ' . self::PENDING_SQL . ' ORDER BY i.courseid',
            ['role' => 'user', 'since' => time() - self::MAX_DAYS * DAYSECS]
        ));
    }

    /**
     * Classifies the pending questions of a course, up to MAX_PER_COURSE.
     *
     * A question the backend returns no valid result for is sent again by itself in the
     * next run; after MAX_ATTEMPTS it is left as unclear.
     *
     * A failed request may be an outage or one question the AI provider always rejects. A
     * failed batch is sent again question by question. A question that fails alone counts
     * an attempt only if another request of this run worked, which shows it was not an
     * outage. After MAX_FAILURES in a row the rest waits for the next run. New questions go
     * in random order, so the same ones do not fail first every time.
     *
     * @param int $courseid Course.
     * @param backend_client $client Backend client, with the system role.
     * @param int $requests Requests left for this run; reduced with each one.
     * @return int Questions classified.
     * @throws \moodle_exception If the backend is down. What was already classified stays.
     */
    public static function classify_course(
        int $courseid,
        backend_client $client,
        int &$requests = PHP_INT_MAX
    ): int {
        $context = \context_course::instance($courseid, IGNORE_MISSING);
        if (!$context) {
            return 0;
        }
        $coursename = format_string(get_course($courseid)->fullname, true, ['context' => $context, 'escape' => false]);

        $queue = self::pending_batches($courseid);
        $classified = 0;
        $worked = false;
        $failures = 0;
        $suspects = [];
        // Failed since the last request that worked: they may be an outage.
        $recent = [];
        while ($queue && $requests > 0) {
            $ids = array_shift($queue);
            $messages = self::load_messages($ids);
            if (!$messages) {
                continue;
            }
            $topics = self::topics($courseid);
            $requests--;
            try {
                $response = $client->classify_messages($courseid, $coursename, $topics, $messages);
            } catch (\moodle_exception $e) {
                if ($e->errorcode === 'errorbackendunreachable' || ++$failures >= self::MAX_FAILURES) {
                    self::count_attempts($suspects);
                    throw $e;
                }
                if (count($messages) > 1) {
                    $queue = array_merge(array_chunk(array_column($messages, 'id'), 1), $queue);
                } else {
                    $recent[] = $messages[0]['id'];
                }
                $lasterror = $e;
                continue;
            }
            $worked = true;
            $failures = 0;
            $suspects = array_merge($suspects, $recent);
            $recent = [];
            $classified += self::store_results(
                $courseid,
                array_column($messages, 'id'),
                array_column($topics, 'id'),
                is_array($response['results'] ?? null) ? $response['results'] : []
            );
        }
        if (!$worked && isset($lasterror)) {
            throw $lasterror;
        }
        self::count_attempts(array_merge($suspects, $recent));
        return $classified;
    }

    /**
     * The pending questions of a course: first the new ones in batches, then the
     * ones already tried, one by one.
     *
     * @param int $courseid Course.
     * @return int[][] Message ids.
     */
    private static function pending_batches(int $courseid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            'SELECT DISTINCT m.id, m.classifyattempts ' . self::PENDING_SQL . ' AND i.courseid = :courseid
           ORDER BY m.classifyattempts, m.id',
            ['role' => 'user', 'since' => time() - self::MAX_DAYS * DAYSECS, 'courseid' => $courseid],
            0,
            self::MAX_PER_COURSE
        );
        $new = [];
        $tried = [];
        foreach ($rows as $row) {
            if ((int) $row->classifyattempts === 0) {
                $new[] = (int) $row->id;
            } else {
                $tried[] = (int) $row->id;
            }
        }
        shuffle($new);
        return array_merge(array_chunk($new, self::BATCH_SIZE), array_chunk($tried, 1));
    }

    /**
     * Questions with their context. The ones without text are left as unclear.
     *
     * @param int[] $ids Message ids.
     * @return array[] In the backend's format.
     */
    private static function load_messages(array $ids): array {
        global $DB;
        $messages = [];
        foreach ($DB->get_records_list('local_nexusai_messages', 'id', $ids, 'id') as $message) {
            $item = self::with_context($message);
            if ($item !== null) {
                $messages[] = $item;
            } else {
                self::store((int) $message->id, 'unclear', 'none', null);
            }
        }
        return $messages;
    }

    /**
     * Deletes the topics no question uses any more, for example because their only
     * questions were deleted: a topic name comes from what students asked.
     */
    public static function delete_unused_topics(): void {
        global $DB;
        $DB->delete_records_select(
            'local_nexusai_topics',
            'NOT EXISTS (SELECT 1 FROM {local_nexusai_messages} m WHERE m.topicid = {local_nexusai_topics}.id)'
        );
    }

    /**
     * A question with what is needed to understand it, in the backend's format.
     *
     * The answer only goes with a previous conversation: without one the question either
     * names its topic or cannot be classified, and the answer would be a guess.
     *
     * @param \stdClass $message Question record.
     * @return array|null Null if the question has no text.
     */
    private static function with_context(\stdClass $message): ?array {
        $question = self::crop((string) $message->content, self::QUESTION_CHARS);
        if ($question === '') {
            return null;
        }
        $item = ['id' => (int) $message->id, 'question' => $question];
        $standalone = self::crop((string) $message->standalone, self::QUESTION_CHARS);
        if ($standalone !== '') {
            $item['standalone_question'] = $standalone;
        }

        $history = [];
        foreach (array_reverse(self::neighbours($message, '<', 'DESC', self::HISTORY_MESSAGES)) as $previous) {
            $content = self::crop((string) $previous->content, self::HISTORY_CHARS);
            if ($content !== '' && in_array($previous->role, ['user', 'assistant'], true)) {
                $history[] = ['role' => $previous->role, 'content' => $content];
            }
        }
        if ($history) {
            $item['history'] = $history;
            $next = self::neighbours($message, '>', 'ASC', 1);
            if ($next && $next[0]->role === 'assistant') {
                $answer = self::crop((string) $next[0]->content, self::ANSWER_CHARS);
                if ($answer !== '') {
                    $item['answer'] = $answer;
                }
            }
        }
        return $item;
    }

    /**
     * Messages right before or after one, in the same conversation.
     *
     * @param \stdClass $message Message record.
     * @param string $operator < for the previous ones, > for the next ones.
     * @param string $direction DESC for the previous ones, ASC for the next ones.
     * @param int $limit Maximum.
     * @return \stdClass[] Closest first.
     */
    private static function neighbours(\stdClass $message, string $operator, string $direction, int $limit): array {
        global $DB;
        return array_values($DB->get_records_select(
            'local_nexusai_messages',
            "sessionid = :sessionid AND (timecreated $operator :time1 OR (timecreated = :time2 AND id $operator :id))",
            [
                'sessionid' => $message->sessionid,
                'time1' => $message->timecreated,
                'time2' => $message->timecreated,
                'id' => $message->id,
            ],
            "timecreated $direction, id $direction",
            'id, role, content',
            0,
            $limit
        ));
    }

    /**
     * The course's topics, most used first.
     *
     * @param int $courseid Course.
     * @return array[] [{id, name}]
     */
    private static function topics(int $courseid): array {
        global $DB;
        $rows = $DB->get_records_sql(
            'SELECT t.id, t.name, COUNT(m.id) AS total
               FROM {local_nexusai_topics} t
          LEFT JOIN {local_nexusai_messages} m ON m.topicid = t.id
              WHERE t.courseid = :courseid
           GROUP BY t.id, t.name
           ORDER BY COUNT(m.id) DESC, t.id',
            ['courseid' => $courseid],
            0,
            self::MAX_TOPICS
        );
        return array_values(array_map(static fn($t) => ['id' => (int) $t->id, 'name' => $t->name], $rows));
    }

    /**
     * Stores the valid results of a batch and counts an attempt for the other questions.
     *
     * @param int $courseid Course.
     * @param int[] $messageids Questions sent.
     * @param int[] $topicids Topics sent.
     * @param array $results What the backend returned.
     * @return int Questions classified.
     */
    private static function store_results(int $courseid, array $messageids, array $topicids, array $results): int {
        global $DB;
        $pending = array_fill_keys($messageids, true);
        $classified = 0;
        foreach ($results as $result) {
            $id = is_array($result) && is_int($result['id'] ?? null) ? $result['id'] : 0;
            $category = $result['category'] ?? null;
            $followup = $result['followup'] ?? null;
            if (
                !isset($pending[$id]) || !in_array($category, self::CATEGORIES, true)
                || !in_array($followup, self::FOLLOWUPS, true)
            ) {
                continue;
            }
            $topicid = null;
            if ($category === 'academic') {
                $topicid = in_array($result['topic_id'] ?? null, $topicids, true)
                    ? $result['topic_id']
                    : self::topic_for($courseid, $result['new_topic'] ?? null);
                if ($topicid === null) {
                    continue;
                }
            }
            self::store($id, $category, $followup, $topicid);
            unset($pending[$id]);
            $classified++;
        }

        self::count_attempts(array_keys($pending));
        return $classified;
    }

    /**
     * Counts an attempt for each question, and leaves as unclear the ones with no attempts left.
     *
     * @param int[] $ids Message ids.
     */
    private static function count_attempts(array $ids): void {
        global $DB;
        foreach ($ids as $id) {
            $attempts = 1 + (int) $DB->get_field('local_nexusai_messages', 'classifyattempts', ['id' => $id]);
            $DB->set_field('local_nexusai_messages', 'classifyattempts', $attempts, ['id' => $id]);
            if ($attempts >= self::MAX_ATTEMPTS) {
                self::store($id, 'unclear', 'none', null);
            }
        }
    }

    /**
     * The course topic with that name, created if it does not exist.
     *
     * @param int $courseid Course.
     * @param mixed $name Name the backend returned.
     * @return int|null Null if the name is not valid.
     */
    private static function topic_for(int $courseid, $name): ?int {
        global $DB;
        $name = is_string($name) ? trim(clean_param($name, PARAM_TEXT)) : '';
        if ($name === '' || \core_text::strlen($name) > self::MAX_TOPIC_CHARS) {
            return null;
        }
        $hash = store_util::question_hash($name);
        $id = $DB->get_field('local_nexusai_topics', 'id', ['courseid' => $courseid, 'namehash' => $hash]);
        if (!$id) {
            $id = $DB->insert_record('local_nexusai_topics', (object) [
                'uuid' => store_util::uuid(),
                'courseid' => $courseid,
                'name' => $name,
                'namehash' => $hash,
                'timecreated' => time(),
            ]);
        }
        return (int) $id;
    }

    /**
     * Stores a classification. Nothing happens if the question was deleted meanwhile.
     *
     * @param int $messageid Question.
     * @param string $category One of CATEGORIES.
     * @param string $followup One of FOLLOWUPS.
     * @param int|null $topicid Topic, for academic questions only.
     */
    private static function store(int $messageid, string $category, string $followup, ?int $topicid): void {
        global $DB;
        $DB->execute(
            'UPDATE {local_nexusai_messages}
                SET category = :category, followup = :followup, topicid = :topicid
              WHERE id = :id',
            ['category' => $category, 'followup' => $followup, 'topicid' => $topicid, 'id' => $messageid]
        );
    }

    /**
     * Text without outer spaces, cut to a length.
     *
     * @param string $text Text.
     * @param int $chars Maximum characters.
     * @return string
     */
    private static function crop(string $text, int $chars): string {
        return \core_text::substr(trim($text), 0, $chars);
    }
}
