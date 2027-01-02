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
 * Part of the NexusAI plugin (local_nexusai).
 *
 * @copyright  2026 NexusAI Team — UCC
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Course calendar client (CAL-01, CAL-04).
 *
 * Unlike the rest of this plugin's api/*.js, it does NOT call a
 * local_nexusai_* external function — it calls Moodle's native web services
 * DIRECTLY through core/ajax. No Python backend or HMAC involved:
 * Moodle already exposes them with ajax=true globally and their real
 * implementation (calendar/externallib.php) only checks that the user is
 * logged in and enrolled in the course — it requires no extra capability to read.
 *
 * CAL-04 (#319): `core_calendar_get_action_events_by_course` (already used)
 * ONLY returns "action events" — events tied to a module with an action
 * provider (an Assignment due date, a Quiz closing). A generic event
 * created directly from Moodle's native calendar (e.g. "Holiday", a one-off
 * notice with no activity attached) never shows up there, and neither does the
 * opening of a quiz that also has a closing date (#739). Those two come from
 * the plugin's own `local_nexusai_calendar_course_events`, because Moodle's
 * `core_calendar_get_calendar_events` is not available through ajax. With only
 * an opening date the event comes through both calls, so they are
 * deduplicated by event id.
 */

const MOCK_EVENTS = [
    {
        id: 1,
        name: "TP2 — Entrega final",
        timestart: Math.floor(Date.now() / 1000) + 3 * 86400,
        timesort: Math.floor(Date.now() / 1000) + 3 * 86400,
        overdue: false,
        component: "mod_assign",
        url: "#",
    },
    {
        id: 2,
        name: "Parcial 1",
        timestart: Math.floor(Date.now() / 1000) + 10 * 86400,
        timesort: Math.floor(Date.now() / 1000) + 10 * 86400,
        overdue: false,
        component: "mod_quiz",
        url: "#",
    },
    {
        id: 3,
        name: "Feriado — no hay clase",
        timestart: Math.floor(Date.now() / 1000) + 6 * 86400,
        timesort: Math.floor(Date.now() / 1000) + 6 * 86400,
        overdue: false,
        component: "course",
        url: "#",
    },
];

async function getMoodleAjax() {
    if (typeof window === "undefined" || !window.M?.cfg) return null;
    try {
        const ajax = await new Promise((resolve, reject) => {
            // eslint-disable-next-line no-undef
            window.require(["core/ajax"], resolve, reject);
        });
        return ajax;
    } catch {
        return null;
    }
}

// Action event names arrive HTML-escaped (Moodle's exporter), and React would
// show the entities literally. A textarea decodes them without ever creating
// elements, so an escaped tag stays as plain text.
function decodeEntities(text) {
    if (typeof text !== "string") return text;
    const textarea = document.createElement("textarea");
    textarea.innerHTML = text;
    return textarea.value;
}

/**
 * Fetches the course notices (CAL-04) and quiz openings (#739) that
 * `get_action_events_by_course` may not return, in the shape CalendarPanel.jsx
 * already consumes.
 */
async function fetchCourseEvents(ajax, courseId, timestart, timeend) {
    const [responsePromise] = ajax.call([{
        methodname: "local_nexusai_calendar_course_events",
        args: { courseid: courseId, timestart, timeend },
    }]);
    const response = await responsePromise;

    return (response?.events || []).map((e) => ({ ...e, timesort: e.timestart, overdue: false }));
}

/**
 * Upcoming course events: real due dates/exams (action events) +
 * generic notices created by hand in the native calendar (CAL-04, #319) +
 * quiz openings (#739).
 *
 * @param {number} courseId
 * @param {number} [days] Window ahead in days (default 30).
 * @returns {Promise<Array>} Combined events, sorted by timesort.
 */
export async function getUpcomingEvents(courseId, days = 30) {
    const ajax = await getMoodleAjax();

    const now = Math.floor(Date.now() / 1000);
    const timesortfrom = now;
    const timesortto = now + days * 86400;

    if (!ajax) {
        await new Promise((r) => setTimeout(r, 400));
        return MOCK_EVENTS.filter((e) => e.timesort <= timesortto);
    }

    // Important: the element returned by ajax.call() has to be awaited before
    // reading its properties. `ajax.call([...])` returns an array of
    // promises (jQuery Deferred) — awaiting the ARRAY (instead of the element)
    // does not resolve it, so `response` would still be the unresolved promise
    // if `.events` is read in the same step.
    const [actionEventsPromise] = ajax.call([{
        methodname: "core_calendar_get_action_events_by_course",
        args: { courseid: courseId, timesortfrom, timesortto, limitnum: 20 },
    }]);

    const [actionResponse, courseEvents] = await Promise.all([
        actionEventsPromise,
        // A failure here must not take down the due dates, but it must not be silent.
        fetchCourseEvents(ajax, courseId, timesortfrom, timesortto).catch((err) => {
            console.warn("[NexusAI/calendar] course events failed:", err);
            return [];
        }),
    ]);

    const actionEvents = (actionResponse?.events || []).map((e) => ({ ...e, name: decodeEntities(e.name) }));

    const actionIds = new Set(actionEvents.map((e) => e.id));
    const extraEvents = courseEvents.filter((e) => !actionIds.has(e.id));

    return [...actionEvents, ...extraEvents].sort((a, b) => a.timesort - b.timesort);
}
