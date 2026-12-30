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
 * Scheduled tasks for local_nexusai.
 *
 * Moodle's cron runs these tasks automatically according to the defined
 * frequency. `send_calendar_alerts` runs every hour to send students
 * upcoming due-date notifications. `classify_messages` runs every 15 minutes
 * to classify the new chat questions by topic. `notify_new_exams` runs every
 * 5 minutes to announce the exams that became visible.
 *
 * @package    local_nexusai
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        'classname'  => '\local_nexusai\task\send_calendar_alerts',
        'blocking'   => 0,
        'minute'     => '0',
        'hour'       => '*',
        'day'        => '*',
        'month'      => '*',
        'dayofweek'  => '*',
    ],
    [
        'classname'  => '\local_nexusai\task\classify_messages',
        'blocking'   => 0,
        'minute'     => '*/15',
        'hour'       => '*',
        'day'        => '*',
        'month'      => '*',
        'dayofweek'  => '*',
    ],
    [
        'classname'  => '\local_nexusai\task\notify_new_exams',
        'blocking'   => 0,
        'minute'     => '*/5',
        'hour'       => '*',
        'day'        => '*',
        'month'      => '*',
        'dayofweek'  => '*',
    ],
];
