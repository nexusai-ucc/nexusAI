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
 * Validation and payload shape of the previewed questions (#738).
 */

/**
 * @param {Object} q Previewed question.
 * @returns {Array<'statement'|'options'|'correct'>} Problems that block creating the quiz.
 */
export function questionErrors(q) {
    const errors = [];
    const options = q.options || [];
    const validIndex = (count) => Number.isInteger(q.correct_index) && q.correct_index >= 0 && q.correct_index < count;

    if (!String(q.question || "").trim()) errors.push("statement");
    if (q.question_type === "multiple_choice") {
        if (options.length < 2 || options.some((o) => !String(o).trim())) errors.push("options");
        if (!validIndex(options.length)) errors.push("correct");
    } else if (q.question_type === "true_false" && !validIndex(2)) {
        errors.push("correct");
    }
    return errors;
}

// Moodle always shows its own two answers for true/false.
export function trueFalseLabels(lang) {
    return lang === "es" ? ["Verdadero", "Falso"] : ["True", "False"];
}

/**
 * Puts a generated true/false question in Moodle's order and wording, so the
 * preview, the GIFT export and the created quiz agree. Other types pass through.
 */
export function normalizeQuestion(q, lang) {
    if (q.question_type !== "true_false") return q;
    return { ...q, options: trueFalseLabels(lang), correct_index: trueFalseIndex(q) };
}

// 0 = True, 1 = False, null if the text is not a recognised true/false answer.
function truthValue(text) {
    const word = String(text ?? "").trim().replace(/\.+$/, "").trim().toLowerCase();
    if (["verdadero", "verdadera", "true", "v", "t"].includes(word)) return 0;
    if (["falso", "falsa", "false", "f"].includes(word)) return 1;
    return null;
}

// The contract fixes 0 = True, 1 = False, and the options may come in another
// order: the text of the marked one decides, or else the other one's. When
// neither is recognised, -1 makes the teacher choose instead of guessing.
function trueFalseIndex(q) {
    const index = q.correct_index;
    if (index !== 0 && index !== 1) return -1;
    const marked = truthValue(q.options?.[index]);
    if (marked !== null) return marked;
    const other = truthValue(q.options?.[1 - index]);
    return other === null ? -1 : 1 - other;
}

/**
 * Maps the previewed questions to the arguments of local_nexusai_exam_create.
 * Extra fields (source_filename, source_topic) are dropped: Moodle rejects them.
 *
 * @param {Array} questions
 * @param {number} maxmark Points of each question.
 * @param {string} lang 'es' | 'en'
 * @returns {Array}
 */
export function toExamQuestions(questions, maxmark, lang = "es") {
    return questions.map((q) => {
        let options = [];
        let correctIndex = 0;
        if (q.question_type === "true_false") {
            options = trueFalseLabels(lang);
            correctIndex = trueFalseIndex(q);
        } else if (q.question_type !== "open") {
            options = q.options.map((o) => String(o).trim());
            correctIndex = q.correct_index;
        }
        return {
            question_type: q.question_type,
            question: q.question.trim(),
            options,
            correct_index: correctIndex,
            explanation: q.explanation || "",
            maxmark,
        };
    });
}
