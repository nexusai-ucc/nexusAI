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
 * One chat question and its answer, with the conversation kept in Moodle (DATA-05).
 *
 * Shared by the non-streaming web service (external/chat_send.php) and the
 * streaming script (chat_stream.php):
 *
 * 1. The question is stored before calling the backend, so it is not lost if
 *    the backend fails. If the moderation rejects it, it is deleted: it must
 *    not come back to the model as history (DEF-11).
 * 2. The backend gets the last messages as history (it no longer stores the
 *    conversation, see DATA-04) and the token limits set by the admin.
 * 3. With the answer, the assistant message, the interaction metrics, the
 *    unanswered-question signal and the token usage are stored here.
 *
 * A multi-course conversation stays in the course where the chat was opened,
 * with the list of courses it searched; before, it ended up in whichever
 * course came first among the student's enrolments.
 *
 * @package    local_nexusai
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai\local;

/**
 * Prepares the request for a chat question and stores what comes back.
 */
class chat_turn {
    /** @var \stdClass Conversation. */
    public \stdClass $session;

    /** @var \stdClass The stored question. */
    public \stdClass $question;

    /** @var int Course where the chat is open. */
    public int $courseid;

    /** @var int User asking. */
    public int $userid;

    /** @var bool Whether the user asks as a teacher (drives the token budget). */
    public bool $isteacher;

    /** @var int[] Courses searched. */
    public array $courseids;

    /** @var array Course names by id, for multi-course answers. */
    public array $coursenames;

    /** @var bool Whether the question started the conversation. */
    private bool $newsession;

    /**
     * Resolves the courses, stores the question and keeps what is needed for the request.
     *
     * @param int $userid User asking (always $USER->id).
     * @param int $courseid Course where the chat is open.
     * @param string $question Question, already validated.
     * @param string|null $sessionuuid Existing conversation, or null for a new one.
     * @param bool $multicourse Whether to search every course of the user with NexusAI on.
     */
    public function __construct(int $userid, int $courseid, string $question, ?string $sessionuuid, bool $multicourse) {
        $this->userid = $userid;
        $this->courseid = $courseid;
        $this->isteacher = has_capability('local/nexusai:manage', \context_course::instance($courseid));
        $this->courseids = [$courseid];
        $this->coursenames = [];
        if ($multicourse) {
            $this->resolve_courses();
        }
        $this->newsession = $sessionuuid === null || $sessionuuid === '';
        $this->session = chat_store::get_or_create_session($userid, $courseid, $sessionuuid, $this->courseids);
        $this->question = chat_store::add_message($this->session, 'user', $question);
    }

    /**
     * Every enrolled course with NexusAI on; the teacher budget applies if the
     * user manages any of them.
     */
    private function resolve_courses(): void {
        $courses = enrol_get_users_courses($this->userid, true, ['id', 'shortname', 'fullname']);
        $ids = [];
        $names = [];
        foreach ($courses as $course) {
            $cid = (int) $course->id;
            if (!course_guard::is_enabled($cid)) {
                continue;
            }
            // Same capability check search_query.php already does for its own
            // multi-course search (MMR-301 item 14): being enrolled and the course
            // having NexusAI on is not enough, the user needs local/nexusai:use there.
            if (!has_capability('local/nexusai:use', \context_course::instance($cid))) {
                continue;
            }
            $ids[] = $cid;
            $names[(string) $cid] = $course->fullname ?? $course->shortname ?? 'Course';
            if (has_capability('local/nexusai:manage', \context_course::instance($cid))) {
                $this->isteacher = true;
            }
        }
        if (!in_array($this->courseid, $ids, true)) {
            array_unshift($ids, $this->courseid);
        }
        $this->courseids = $ids;
        $this->coursenames = $names;
    }

    /**
     * Whether the conversation searches several courses.
     *
     * @return bool
     */
    public function is_multicourse(): bool {
        return count($this->courseids) > 1;
    }

    /**
     * The role the usage is recorded with.
     *
     * @return string student or teacher.
     */
    public function role(): string {
        return $this->isteacher ? 'teacher' : 'student';
    }

    /**
     * Body of the request to the backend's chat.
     *
     * @return array
     */
    public function payload(): array {
        $limits = usage_store::limits($this->role());
        $payload = [
            'question' => $this->question->content,
            'course_id' => $this->courseid,
            'user_id' => $this->userid,
            'is_teacher' => $this->isteacher,
            'history' => chat_store::history((int) $this->session->id, (int) $this->question->id),
            'token_limit_hourly' => $limits['hourly'],
            'token_limit_daily' => $limits['daily'],
        ];
        if ($this->is_multicourse()) {
            $payload['course_ids'] = $this->courseids;
            $payload['course_names'] = $this->coursenames;
        }
        return $payload;
    }

    /**
     * Asks the backend's non-streaming chat. A question the moderation rejects is deleted.
     *
     * @param \local_nexusai\external\backend_client $client Client.
     * @return array The backend's response.
     * @throws \moodle_exception If the backend does not answer the question.
     */
    public function ask(\local_nexusai\external\backend_client $client): array {
        try {
            return $client->chat($this->payload());
        } catch (moderation_exception $e) {
            $this->reject($e->rejection);
            throw $e;
        }
    }

    /**
     * Deletes the question after the moderation rejected it, and the conversation
     * if it was new (DEF-11). Earlier messages are kept.
     *
     * Only blocked content is counted: a moderation failure says nothing about the
     * question. A database error is logged and not thrown, so the student still
     * gets the reason of the rejection.
     *
     * @param string $rejection moderation::BLOCKED or moderation::UNAVAILABLE.
     */
    public function reject(string $rejection): void {
        try {
            chat_store::delete_question($this->session, $this->question, $this->newsession);
            if ($rejection === moderation::BLOCKED) {
                moderation::record_block($this->courseid);
            }
        } catch (\dml_exception $e) {
            debugging('[NexusAI] Cleanup of a rejected question failed: ' . $e->getMessage(), DEBUG_NORMAL);
        }
    }

    /**
     * Stores the answer and what the backend returned with it.
     *
     * @param string $answer Answer text.
     * @param array $done The backend's `done` event, or the JSON response of the non-streaming chat.
     * @param string $endpoint stream or messages.
     * @param bool $withusage Whether to store the usage that comes in $done (the stream).
     *                        The non-streaming chat gets it from the X-NexusAI-Usage header instead.
     * @return \stdClass The assistant message.
     */
    public function finish(string $answer, array $done, string $endpoint, bool $withusage): \stdClass {
        $metrics = is_array($done['metrics'] ?? null) ? $done['metrics'] : [];
        // What the question means within the conversation: "explain it better" alone says nothing (ASIST-07).
        $standalone = is_string($done['standalone_question'] ?? null) ? trim($done['standalone_question']) : '';
        if ($standalone !== '') {
            chat_store::set_standalone($this->question, $standalone);
        }
        $answermessage = chat_store::add_message(
            $this->session,
            'assistant',
            $answer,
            isset($done['prompt_tokens']) ? (int) $done['prompt_tokens'] : null,
            isset($done['completion_tokens']) ? (int) $done['completion_tokens'] : null
        );
        chat_store::record_interaction($this->courseid, $this->userid, $this->question, $answer, $metrics, $endpoint);
        if (!$this->is_multicourse() && is_array($done['gap'] ?? null)) {
            chat_store::record_gap(
                $this->courseid,
                $this->userid,
                $standalone ?: $this->question->content,
                $done['gap'],
                $standalone !== '' ? (int) $this->question->id : null
            );
        }
        if ($withusage && is_array($done['usage'] ?? null)) {
            // The question's uuid groups the calls of one question (DEF-12).
            usage_store::record_calls(
                $this->userid,
                $this->courseid,
                $this->role(),
                $done['usage'],
                $this->question->uuid
            );
        }
        if (is_array($done['budget'] ?? null)) {
            usage_store::remember_budget($this->userid, $this->role(), $done['budget']);
        }
        return $answermessage;
    }
}
