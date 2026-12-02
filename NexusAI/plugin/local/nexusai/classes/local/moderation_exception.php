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
 * Error of a chat question rejected by the backend's moderation (DEF-11).
 *
 * @package    local_nexusai
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai\local;

/**
 * The same error as any other backend response, plus why it was rejected.
 */
class moderation_exception extends \moodle_exception {
    /** @var string moderation::BLOCKED or moderation::UNAVAILABLE. */
    public string $rejection;

    /**
     * Constructor.
     *
     * @param string $rejection moderation::BLOCKED or moderation::UNAVAILABLE.
     * @param string $detail Status and body of the response.
     */
    public function __construct(string $rejection, string $detail) {
        $this->rejection = $rejection;
        parent::__construct('errorbackend', 'local_nexusai', '', $detail);
    }
}
