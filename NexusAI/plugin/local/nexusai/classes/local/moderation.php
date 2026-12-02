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
 * Chat questions the backend's moderation did not let through (DEF-11).
 *
 * @package    local_nexusai
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai\local;

/**
 * Reads the backend's moderation result and counts the blocked questions.
 *
 * The count keeps only the course and the day: no user, text or time, so a
 * blocked question cannot be traced back to who wrote it.
 */
class moderation {
    /** @var string Response header with the reason, in lower case. */
    const HEADER = 'x-nexusai-moderation';

    /** @var string The content of the question was blocked. */
    const BLOCKED = 'content_blocked';

    /** @var string The moderation failed and the site rejects what it cannot check. */
    const UNAVAILABLE = 'moderation_unavailable';

    /**
     * Why the moderation rejected the question, or null if it did not.
     *
     * @param int $httpstatus Status of the response.
     * @param array $headers Response headers, as \curl::getResponse() returns them.
     * @return string|null BLOCKED, UNAVAILABLE or null.
     */
    public static function rejection(int $httpstatus, array $headers): ?string {
        if ($httpstatus !== 400) {
            return null;
        }
        $code = array_change_key_case($headers, CASE_LOWER)[self::HEADER] ?? null;
        return in_array($code, [self::BLOCKED, self::UNAVAILABLE], true) ? $code : null;
    }

    /**
     * Counts a blocked question.
     *
     * @param int $courseid Course where the chat is open.
     */
    public static function record_block(int $courseid): void {
        global $DB;
        $DB->insert_record('local_nexusai_mod_blocks', (object) [
            'courseid' => $courseid,
            'timeday' => self::day(time()),
        ]);
    }

    /**
     * Questions blocked in a course since a time. Counts the whole first day.
     *
     * @param int $courseid Course.
     * @param int $since Unix time.
     * @return int
     */
    public static function count_blocks(int $courseid, int $since): int {
        global $DB;
        return $DB->count_records_select(
            'local_nexusai_mod_blocks',
            'courseid = :courseid AND timeday >= :since',
            ['courseid' => $courseid, 'since' => self::day($since)]
        );
    }

    /**
     * Start of the (UTC) day of a time.
     *
     * @param int $time Unix time.
     * @return int
     */
    private static function day(int $time): int {
        return $time - $time % DAYSECS;
    }
}
