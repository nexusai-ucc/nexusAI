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

import { randomFloat } from "../api/random";

/**
 * Client of the NexusAI documents API.
 *
 * Calls Moodle's External Functions through core/ajax. Each call goes out
 * signed with Moodle's sesskey (CSRF) and, on the server, the PHP plugin
 * signs it with HMAC and does the POST/GET/DELETE to the Python backend.
 *
 * Mock fallback: when run outside Moodle (standalone dev, Storybook),
 * returns sample data instead of failing — handy for iterating on the UI.
 */

// ============================================================
// Mock state (for dev outside Moodle)
// ============================================================
const MOCK_DOCS = [
    {
        id: "mock-1",
        course_id: 2,
        uploader_id: 2,
        filename: "apunte-derivadas.pdf",
        mime_type: "application/pdf",
        status: "indexed",
        error_message: null,
    },
    {
        id: "mock-2",
        course_id: 2,
        uploader_id: 2,
        filename: "teorema-fundamental.pdf",
        mime_type: "application/pdf",
        status: "indexed",
        error_message: null,
    },
    {
        id: "mock-3",
        course_id: 2,
        uploader_id: 2,
        filename: "scanned-class-3.pdf",
        mime_type: "application/pdf",
        status: "error",
        error_message: "The PDF has no extractable text. Only PDFs with text are supported, not scanned ones.",
    },
];

// ============================================================
// Helper to get Moodle's core/ajax
// ============================================================
let cachedFetchMany = null;
async function getMoodleAjax() {
    if (cachedFetchMany) return cachedFetchMany;
    if (typeof window === "undefined" || !window.M || !window.M.cfg) {
        return null;
    }
    try {
        const ajax = await new Promise((resolve, reject) => {
            // eslint-disable-next-line no-undef
            window.require(["core/ajax"], resolve, reject);
        });
        cachedFetchMany = ajax.call;
        return cachedFetchMany;
    } catch (err) {
        // eslint-disable-next-line no-console
        console.warn("[NexusAI/documents] core/ajax no disponible:", err);
        return null;
    }
}

async function callMoodle(methodname, args) {
    const fetchMany = await getMoodleAjax();
    if (!fetchMany) {
        throw new Error("core/ajax not available (running outside Moodle)");
    }
    const [responsePromise] = fetchMany([{ methodname, args }]);
    const response = await responsePromise;
    return response;
}

// ============================================================
// Public operations
// ============================================================

/**
 * Lists the course documents.
 *
 * UX-17 (#387): `limit`/`offset` are optional — without `limit`, the backend
 * returns everything up to its internal cap (used by ExamGeneratorPanel.jsx,
 * which needs to choose among all the indexed documents, not one page).
 *
 * @param {number} courseId
 * @param {number} [limit]  Max items per page. No value: no paging.
 * @param {number} [offset] Position to page from (default 0).
 * @returns {Promise<{total:number, items:Array}>}
 */
export async function listDocuments(courseId, limit = null, offset = 0) {
    if (typeof window === "undefined" || !window.M?.cfg) {
        await new Promise((r) => setTimeout(r, 300));
        const all = MOCK_DOCS.filter((d) => d.course_id === courseId);
        const items = limit != null ? all.slice(offset, offset + limit) : all;
        return { total: all.length, items };
    }
    return callMoodle("local_nexusai_document_list", { courseid: courseId, limit, offset });
}

/**
 * Current state of a document (for polling).
 *
 * @param {number} courseId
 * @param {string} documentId
 * @returns {Promise<object>}
 */
export async function getDocumentStatus(courseId, documentId) {
    if (typeof window === "undefined" || !window.M?.cfg) {
        await new Promise((r) => setTimeout(r, 200));
        return MOCK_DOCS.find((d) => d.id === documentId);
    }
    return callMoodle("local_nexusai_document_status", {
        courseid: courseId,
        documentid: documentId,
    });
}

/**
 * Preview of the text extracted from a document (CONT-08 / #357).
 *
 * @param {number} courseId
 * @param {string} documentId
 * @returns {Promise<{document_id:string, filename:string, status:string, preview:?string, char_count:number, truncated:boolean}>}
 */
export async function getDocumentPreview(courseId, documentId) {
    if (typeof window === "undefined" || !window.M?.cfg) {
        await new Promise((r) => setTimeout(r, 200));
        const doc = MOCK_DOCS.find((d) => d.id === documentId);
        const sample = "A derivative measures the instantaneous rate of change of a function. "
            + "Formalmente, f'(x) = lim(h→0) [f(x+h) - f(x)] / h. ".repeat(12);
        return {
            document_id: documentId,
            filename: doc?.filename || "",
            status: doc?.status || "indexed",
            preview: doc?.status === "indexed" ? sample.slice(0, 600) : null,
            char_count: doc?.status === "indexed" ? 600 : 0,
            truncated: doc?.status === "indexed",
        };
    }
    return callMoodle("local_nexusai_document_preview", {
        courseid: courseId,
        documentid: documentId,
    });
}

/**
 * Uploads a file — converts it to base64 and calls the External Function.
 *
 * @param {number} courseId
 * @param {File} file  File from the HTML5 input (drag-and-drop or file input)
 * @returns {Promise<object>}  Initial document state (status='pending' or 'indexing')
 */
const ACCEPTED_MIME_TYPES = new Set([
    "application/pdf",
    "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
    "application/vnd.openxmlformats-officedocument.presentationml.presentation",
    "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
    "text/plain",
    "text/csv",
    "text/markdown",
    "text/html",
]);

// The browser often sends an empty file.type (or a generic one, e.g. "application/octet-stream")
// for CSV, Markdown and sometimes HTML. When that happens we derive the MIME type from
// the extension instead of rejecting the file.
const EXTENSION_MIME_TYPES = {
    pdf: "application/pdf",
    docx: "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
    pptx: "application/vnd.openxmlformats-officedocument.presentationml.presentation",
    xlsx: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
    txt: "text/plain",
    csv: "text/csv",
    md: "text/markdown",
    markdown: "text/markdown",
    html: "text/html",
    htm: "text/html",
};

function resolveMimeType(file) {
    if (ACCEPTED_MIME_TYPES.has(file.type)) return file.type;

    const ext = file.name.split(".").pop()?.toLowerCase();
    const byExtension = ext ? EXTENSION_MIME_TYPES[ext] : undefined;
    return byExtension || file.type;
}

// `section`: course section where the activity is created (0 = General); it is
// required, because all material becomes a Moodle activity (VIS-03).
// `visible`: whether students see the activity (Moodle's eye icon).
export async function uploadDocument(courseId, file, section, visible = true) {
    if (!file) throw new Error("No file provided");
    if (section === null || section === undefined) throw new Error("Choose a unit");

    const mimeType = resolveMimeType(file);
    if (!ACCEPTED_MIME_TYPES.has(mimeType)) {
        throw new Error(
            `Unsupported format: ${file.type || "unknown"}. `
            + "Accepted: PDF, DOCX, PPTX, XLSX, CSV, MD, HTML and TXT."
        );
    }
    if (file.size > 20 * 1024 * 1024) {
        throw new Error(`File too large (${formatBytes(file.size)}). Maximum: 20 MB`);
    }
    if (file.size === 0) {
        throw new Error("The file is empty");
    }

    // Convert File → base64. FileReader is async but we wrap it in a Promise.
    const contentB64 = await fileToBase64(file);

    // Mock fallback.
    if (typeof window === "undefined" || !window.M?.cfg) {
        await new Promise((r) => setTimeout(r, 600));
        const mock = {
            id: `mock-${Date.now()}`,
            course_id: courseId,
            uploader_id: 2,
            filename: file.name,
            mime_type: mimeType,
            section,
            cmid: 1000 + MOCK_DOCS.length,
            visible,
            status: "pending",
            error_message: null,
        };
        MOCK_DOCS.unshift(mock);
        // Simulate a state transition for the demo.
        setTimeout(() => { mock.status = "indexing"; }, 1500);
        setTimeout(() => { mock.status = "indexed"; }, 4000);
        return mock;
    }

    return callMoodle("local_nexusai_document_upload", {
        courseid:    courseId,
        filename:    file.name,
        mimetype:    mimeType,
        content_b64: contentB64,
        section,
        visible,
    });
}

/**
 * Replaces the file of an existing document without changing its document_id
 * (CONT-07 / #356) — old chat citations keep pointing at the same id.
 *
 * Same type/size validations as `uploadDocument`.
 *
 * @param {number} courseId
 * @param {string} documentId
 * @param {File} file
 * @returns {Promise<object>} Document state after the replacement.
 */
export async function replaceDocument(courseId, documentId, file) {
    if (!file) throw new Error("No file provided");

    const mimeType = resolveMimeType(file);
    if (!ACCEPTED_MIME_TYPES.has(mimeType)) {
        throw new Error(
            `Unsupported format: ${file.type || "unknown"}. `
            + "Accepted: PDF, DOCX, PPTX, XLSX, CSV, MD, HTML and TXT."
        );
    }
    if (file.size > 20 * 1024 * 1024) {
        throw new Error(`File too large (${formatBytes(file.size)}). Maximum: 20 MB`);
    }
    if (file.size === 0) {
        throw new Error("The file is empty");
    }

    const contentB64 = await fileToBase64(file);

    if (typeof window === "undefined" || !window.M?.cfg) {
        await new Promise((r) => setTimeout(r, 600));
        const mock = MOCK_DOCS.find((d) => d.id === documentId);
        if (mock) {
            mock.filename = file.name;
            mock.mime_type = mimeType;
            mock.status = "pending";
            mock.error_message = null;
            setTimeout(() => { mock.status = "indexing"; }, 1500);
            setTimeout(() => { mock.status = "indexed"; }, 4000);
        }
        return mock || { id: documentId, filename: file.name, mime_type: mimeType, status: "pending" };
    }

    return callMoodle("local_nexusai_document_replace", {
        courseid:    courseId,
        documentid:  documentId,
        filename:    file.name,
        mimetype:    mimeType,
        content_b64: contentB64,
    });
}

/**
 * Deletes a document.
 *
 * @param {number} courseId
 * @param {string} documentId
 */
export async function deleteDocument(courseId, documentId) {
    if (typeof window === "undefined" || !window.M?.cfg) {
        await new Promise((r) => setTimeout(r, 200));
        const idx = MOCK_DOCS.findIndex((d) => d.id === documentId);
        if (idx >= 0) MOCK_DOCS.splice(idx, 1);
        return { success: true };
    }
    return callMoodle("local_nexusai_document_delete", {
        courseid:   courseId,
        documentid: documentId,
    });
}

/**
 * Re-indexes an already uploaded document, without asking for a new file (CONT-09,
 * #358) — reuses the file already stored on the server.
 *
 * @param {number} courseId
 * @param {string} documentId
 */
export async function reindexDocument(courseId, documentId) {
    if (typeof window === "undefined" || !window.M?.cfg) {
        await new Promise((r) => setTimeout(r, 300));
        const mock = MOCK_DOCS.find((d) => d.id === documentId);
        if (mock) {
            mock.status = "pending";
            mock.error_message = null;
            setTimeout(() => { mock.status = "indexing"; }, 1000);
            setTimeout(() => { mock.status = "indexed"; }, 2500);
        }
        return mock || { id: documentId, status: "pending" };
    }
    return callMoodle("local_nexusai_document_reindex", {
        courseid:   courseId,
        documentid: documentId,
    });
}

// ============================================================
// Helpers
// ============================================================

/**
 * Converts a File to a base64 string (without the `data:...;base64,` prefix).
 *
 * @param {File} file
 * @returns {Promise<string>}
 */
function fileToBase64(file) {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => {
            // reader.result comes as "data:application/pdf;base64,XXXXX"
            // We strip the data URL prefix to send only the plain base64.
            const result = reader.result;
            const commaIdx = result.indexOf(",");
            resolve(commaIdx >= 0 ? result.substring(commaIdx + 1) : result);
        };
        reader.onerror = () => reject(reader.error || new Error("FileReader failed"));
        reader.readAsDataURL(file);
    });
}

export function formatBytes(bytes) {
    if (bytes < 1024) return bytes + " B";
    if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + " KB";
    return (bytes / 1024 / 1024).toFixed(1) + " MB";
}


// ============================================================
// Feature G — Teacher gaps
// ============================================================

const MOCK_GAPS = {
    course_id: 2,
    days: 30,
    total: 3,
    items: [
        {
            question: "how do you compute the determinant of a 4x4 matrix?",
            count: 5,
            last_asked_at: new Date(Date.now() - 86400000).toISOString(),
            avg_similarity: 0.18,
            question_ids: ["mock-1a", "mock-1b"],
            is_archived: false,
        },
        {
            question: "what is the chain rule for partial derivatives?",
            count: 3,
            last_asked_at: new Date(Date.now() - 3 * 86400000).toISOString(),
            avg_similarity: 0.32,
            question_ids: ["mock-2a"],
            is_archived: false,
        },
        {
            question: "ejercicios resueltos de integrales por partes",
            count: 2,
            last_asked_at: new Date(Date.now() - 10 * 86400000).toISOString(),
            avg_similarity: null,
            question_ids: ["mock-3a"],
            is_archived: false,
        },
    ],
};

/**
 * Lists the teacher's gaps — unanswered questions, grouped.
 *
 * @param {number} courseId
 * @param {number} [days]   Time window (default 30).
 * @param {number} [limit]  Max items per page (default 30).
 * @param {boolean} [includeArchived] Include already archived gaps (DOC-D08).
 * @param {number} [offset] Position to page from (UX-15, default 0).
 * @returns {Promise<{course_id:number, days:number, total:number, items:Array}>}
 */
export async function listGaps(courseId, days = 30, limit = 30, includeArchived = false, offset = 0) {
    const fetchMany = await getMoodleAjax();
    if (!fetchMany) {
        await new Promise((r) => setTimeout(r, 400));
        return { ...MOCK_GAPS, course_id: courseId, days };
    }

    const [responsePromise] = fetchMany([{
        methodname: "local_nexusai_gaps_list",
        args: { courseid: courseId, days, limit, includearchived: includeArchived, offset },
    }]);
    const response = await responsePromise;

    return response;
}

/**
 * Archives or unarchives a detected gap (DOC-D08, issue #383).
 *
 * @param {number} courseId
 * @param {string[]} questionIds Row IDs returned by listGaps (not the text).
 * @param {boolean} archived true to archive, false to unarchive.
 * @returns {Promise<{course_id:number, archived:boolean, affected:number}>}
 */
export async function archiveGap(courseId, questionIds, archived) {
    const fetchMany = await getMoodleAjax();
    if (!fetchMany) {
        await new Promise((r) => setTimeout(r, 300));
        return { course_id: courseId, archived, affected: questionIds.length };
    }

    const [responsePromise] = fetchMany([{
        methodname: "local_nexusai_gaps_archive",
        args: { courseid: courseId, questionids: questionIds, archived },
    }]);
    const response = await responsePromise;

    return response;
}

const MOCK_FAQ_TOPICS = {
    course_id: 2,
    days: 30,
    total_questions: 14,
    topics: [
        {
            topic: "Midterm dates and format",
            count: 6,
            clarifications: 2,
            example_questions: [
                "which topics are in the midterm?",
                "is the midterm open book?",
            ],
        },
        {
            topic: "Determinants and matrices",
            count: 5,
            clarifications: 1,
            example_questions: [
                "how do you compute the determinant of a 4x4 matrix?",
            ],
        },
        {
            topic: "Chain rule",
            count: 3,
            clarifications: 1,
            example_questions: [
                "what is the chain rule for partial derivatives?",
            ],
        },
    ],
    pending: 2,
    offtopic: 1,
    conversation: 4,
    inappropriate: 0,
    unclear: 1,
    nocontext: 1,
};

/**
 * Students' questions grouped by topic, and how many have no topic or are not
 * classified yet (DOC-D02, ASIST-07).
 *
 * @param {number} courseId
 * @param {number} [days] Time window (default 30).
 * @returns {Promise<{course_id:number, days:number, total_questions:number, topics:Array}>}
 */
export async function getFaqTopics(courseId, days = 30) {
    const fetchMany = await getMoodleAjax();
    if (!fetchMany) {
        await new Promise((r) => setTimeout(r, 400));
        return { ...MOCK_FAQ_TOPICS, course_id: courseId, days };
    }

    const [responsePromise] = fetchMany([{
        methodname: "local_nexusai_analytics_faq_topics",
        args: { courseid: courseId, days },
    }]);
    const response = await responsePromise;

    return response;
}

const MOCK_ANALYTICS_DASHBOARD = {
    course_id: 2,
    period_days: 30,
    top_queries: [
        { question: "which topics are in the midterm?", count: 6 },
        { question: "how do you compute the determinant of a 4x4 matrix?", count: 5 },
        { question: "what is the chain rule for partial derivatives?", count: 3 },
        { question: "is the midterm open book?", count: 2 },
    ],
    daily_message_counts: Array.from({ length: 14 }, (_, i) => {
        const d = new Date();
        d.setDate(d.getDate() - (13 - i));
        return {
            date: d.toISOString().slice(0, 10),
            message_count: Math.round(3 + randomFloat() * 12),
        };
    }),
    quiz_score_distribution: {
        total_attempts: 27,
        average_score: 68.4,
        buckets: [
            { range: "0-20", count: 1 },
            { range: "20-40", count: 3 },
            { range: "40-60", count: 6 },
            { range: "60-80", count: 11 },
            { range: "80-100", count: 6 },
        ],
    },
    gaps_ratio: {
        gaps_detected: 12,
        questions_answered: 78,
        ratio: 0.133,
    },
    feedback_ratio: {
        helpful_count: 34,
        total_rated: 41,
        useful_pct: 82.9,
    },
    topics_consulted: 9,
    blocked_messages: 2,
};

/**
 * Aggregated metrics dashboard of a course for the teacher (ANALYTICS-01/02):
 * top queries, daily usage, quiz score distribution and gaps ratio.
 *
 * @param {number} courseId
 * @param {number} [days] Time window (default 30).
 * @returns {Promise<{course_id:number, period_days:number, top_queries:Array,
 *   daily_message_counts:Array, quiz_score_distribution:Object, gaps_ratio:Object,
 *   topics_consulted:number, blocked_messages:number}>}
 */
export async function getAnalyticsDashboard(courseId, days = 30) {
    const fetchMany = await getMoodleAjax();
    if (!fetchMany) {
        await new Promise((r) => setTimeout(r, 400));
        return { ...MOCK_ANALYTICS_DASHBOARD, course_id: courseId, period_days: days };
    }

    const [responsePromise] = fetchMany([{
        methodname: "local_nexusai_analytics_dashboard",
        args: { courseid: courseId, days },
    }]);
    const response = await responsePromise;

    return response;
}
