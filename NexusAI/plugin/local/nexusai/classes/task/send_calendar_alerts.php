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
 * Scheduled task — sends NexusAI calendar notifications (CAL-02).
 *
 * Runs every hour. Reads local_nexusai_cal_alerts for alerts whose notification
 * time has already arrived (now >= event start - days_before * 1 day, with the
 * event's current date), sends Moodle's native notification to each student, and
 * then marks the alert as notified to avoid duplicates.
 *
 * @package    local_nexusai
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_nexusai\task;

/**
 * Sends NexusAI calendar notifications whose alert time has arrived (CAL-02).
 */
class send_calendar_alerts extends \core\task\scheduled_task {
    /**
     * Task's visible name in Site administration → Server → Scheduled tasks.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('messageprovider:cal_alert', 'local_nexusai');
    }

    /**
     * Finds the due alerts in Moodle's own table (DATA-05), notifies each student and marks them as sent.
     */
    public function execute(): void {
        // Off site-wide: nothing to send (CURSO-01).
        if (!\local_nexusai\local\course_guard::plugin_enabled()) {
            return;
        }

        \local_nexusai\local\calendar_store::delete_orphans();

        foreach (\local_nexusai\local\calendar_store::due(time()) as $alert) {
            $userid = (int) $alert->userid;
            if ($userid <= 0) {
                continue;
            }

            // The course turned NexusAI off: the alert stays pending and goes
            // out if it is turned on again.
            $courseid = (int) $alert->courseid;
            if (!\local_nexusai\local\course_guard::is_enabled($courseid)) {
                continue;
            }

            // A group event is only for its group and for who can see every group.
            $context = \context_course::instance($courseid);
            if (
                $alert->groupid && !groups_is_member($alert->groupid, $userid)
                    && !has_capability('moodle/site:accessallgroups', $context, $userid)
            ) {
                continue;
            }

            $userto = \core_user::get_user($userid);
            if (!$userto || $userto->deleted) {
                continue;
            }

            $eventname = format_string($alert->eventname, true, ['context' => $context, 'escape' => false]);

            $noreply    = \core_user::get_noreply_user();
            $fromemail  = trim(get_config('local_nexusai', 'alert_from_email'));
            if (!empty($fromemail)) {
                $noreply        = clone $noreply;
                $noreply->email = $fromemail;
            }

            $message                     = new \core\message\message();
            $message->component          = 'local_nexusai';
            $message->name               = 'cal_alert';
            $message->userfrom           = $noreply;
            $message->userto             = $userto;
            $message->subject            = get_string('cal_alert_subject', 'local_nexusai', $eventname);
            $message->fullmessage        = get_string('cal_alert_body', 'local_nexusai', $eventname);
            $message->fullmessageformat  = FORMAT_PLAIN;
            $message->fullmessagehtml    = '<p>'
                . get_string('cal_alert_body', 'local_nexusai', s($eventname))
                . '</p>';
            $message->smallmessage       = $eventname;
            $message->notification       = 1;

            message_send($message);

            \local_nexusai\local\calendar_store::mark_notified((int) $alert->id);
        }
    }
}
