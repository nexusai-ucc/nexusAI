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

import { describe, it, expect } from "vitest";
import { normalizeQuestion, questionErrors, toExamQuestions } from "./examQuestions.js";
import { toGiftFormat } from "./gift.js";

const trueFalse = (options, correctIndex) => ({
    question_type: "true_false",
    question: "¿Es continua?",
    options,
    correct_index: correctIndex,
    explanation: "",
});

describe("normalizeQuestion — verdadero/falso", () => {
    it.each([
        [["Falsa", "Verdadera"], 1, 0],
        [["Falsa", "Verdadera"], 0, 1],
        [["F", "V"], 1, 0],
        [["F", "T"], 0, 1],
        [[" FALSO. ", " verdadero. "], 1, 0],
        [["Verdadero", "Falso"], 1, 1],
        // The marked one is not recognised: the other one decides.
        [["Falso", "Correcto"], 1, 0],
        [["Sí", "Verdadera"], 0, 1],
    ])("opciones %j con la %i marcada dan el índice %i, también en el GIFT", (options, marked, expected) => {
        const question = normalizeQuestion(trueFalse(options, marked), "es");

        expect(question).toMatchObject({ options: ["Verdadero", "Falso"], correct_index: expected });
        expect(questionErrors(question)).toEqual([]);
        expect(toExamQuestions([question], 1)[0].correct_index).toBe(expected);
        expect(toGiftFormat([question])).toContain(expected === 0 ? "{TRUE}" : "{FALSE}");
    });

    it.each([
        [["Sí", "No"], 0],
        [["Verdadero", "Falso"], -1],
        [["Verdadero", "Falso"], 2],
    ])("opciones %j con índice %i quedan sin respuesta marcada", (options, marked) => {
        const question = normalizeQuestion(trueFalse(options, marked), "es");

        expect(question.correct_index).toBe(-1);
        expect(questionErrors(question)).toEqual(["correct"]);
    });
});
