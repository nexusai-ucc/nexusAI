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

import { describe, it, expect, vi, beforeEach, afterEach } from "vitest";
import { render, screen, waitFor, fireEvent } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import ExamGeneratorPanel from "./ExamGeneratorPanel.jsx";

vi.mock("./api.js", () => ({
    listDocuments: vi.fn(),
    listGaps: vi.fn(),
    getFaqTopics: vi.fn(),
}));
vi.mock("../api/quiz.js", () => ({
    generateExam: vi.fn(),
    createExam: vi.fn(),
}));
vi.mock("./gift.js", () => ({
    downloadGiftFile: vi.fn(),
}));
vi.mock("../api/courseSections.js", () => ({
    listCourseSections: vi.fn(),
}));

import { listDocuments } from "./api.js";
import { generateExam, createExam } from "../api/quiz.js";
import { downloadGiftFile } from "./gift.js";
import { listCourseSections } from "../api/courseSections.js";

const QUESTIONS = [
    {
        question_type: "multiple_choice",
        question: "¿Qué es una derivada?",
        options: ["A", "B", "C", "D"],
        correct_index: 1,
        explanation: "Porque sí.",
        source_filename: "apunte1.pdf",
    },
    {
        // Reversed order on purpose: the marked answer is "Falso".
        question_type: "true_false",
        question: "¿Es continua?",
        options: ["Falso", "Verdadero"],
        correct_index: 0,
        explanation: "",
    },
];

const CREATED = {
    cmid: 12,
    url: "http://moodle.test/mod/quiz/view.php?id=12",
    editurl: "http://moodle.test/course/modedit.php?update=12",
    visible: false,
    created: true,
};

const CLOSE = "2099-06-10T12:00";
const UUID_V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

beforeEach(() => {
    vi.clearAllMocks();
    listDocuments.mockResolvedValue({ items: [{ id: "doc-1", filename: "apunte1.pdf", status: "indexed" }] });
    listCourseSections.mockResolvedValue([{ section: 0, name: "General" }, { section: 2, name: "Unidad 2" }]);
    generateExam.mockResolvedValue({ questions: QUESTIONS });
    createExam.mockResolvedValue(CREATED);
});

afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

async function generate(user) {
    await user.click(await screen.findByLabelText(/apunte1\.pdf/));
    await user.click(screen.getByRole("button", { name: "Siguiente" }));
    await user.click(screen.getByRole("button", { name: /Generar examen/ }));
    await screen.findByText(/Banco generado/);
}

async function openForm(questions = QUESTIONS) {
    generateExam.mockResolvedValue({ questions });
    const user = userEvent.setup();
    render(<ExamGeneratorPanel courseId={7} />);
    await generate(user);
    await user.click(screen.getByRole("button", { name: "Crear examen en Moodle" }));
    return user;
}

async function fillRequired(user) {
    await user.type(screen.getByLabelText("Nombre del examen"), "Parcial 1");
    fireEvent.change(screen.getByLabelText("Cierre"), { target: { value: CLOSE } });
}

const submit = (user) => user.click(screen.getByRole("button", { name: "Crear examen" }));

describe("ExamCreateForm — formulario", () => {
    it("abre en la misma pantalla con los valores por defecto y los avisos", async () => {
        await openForm([...QUESTIONS, { question_type: "open", question: "¿Por qué?", options: [], correct_index: -1, explanation: "" }]);

        expect(screen.getByRole("heading", { name: "Crear examen en Moodle" })).toHaveFocus();
        expect(screen.getByLabelText("Visible para los alumnos")).not.toBeChecked();
        expect(screen.getByLabelText("Nota máxima")).toHaveValue(10);
        expect(screen.getByLabelText("Intentos permitidos")).toHaveValue("1");
        expect(screen.getByLabelText("Cuándo ve el alumno la nota y las respuestas")).toHaveValue("afterclose");
        expect(screen.getByLabelText("Notificar a los alumnos")).toBeChecked();
        expect(screen.getByText(/zona horaria de este dispositivo: .*UTC/)).toBeInTheDocument();
        expect(screen.getByText(/no aparece en el calendario/)).toBeInTheDocument();
        expect(screen.getByText(/el aviso a los alumnos sale cuando lo hagas visible/)).toBeInTheDocument();
        expect(screen.getByText(/corregir a mano/)).toBeInTheDocument();
        expect(await screen.findByRole("option", { name: "Unidad 2" })).toBeInTheDocument();
    });

    it("manda exactamente los datos del contrato, con las ediciones de la vista previa", async () => {
        const user = userEvent.setup();
        render(<ExamGeneratorPanel courseId={7} />);
        await generate(user);
        await user.type(screen.getByLabelText("Enunciado de la pregunta 1"), " (editada)");
        await user.click(screen.getByRole("button", { name: "Crear examen en Moodle" }));
        await fillRequired(user);
        await screen.findByRole("option", { name: "Unidad 2" });
        await user.selectOptions(screen.getByLabelText("Unidad"), "2");
        fireEvent.change(screen.getByLabelText("Apertura"), { target: { value: "2099-06-10T10:00" } });
        await user.type(screen.getByLabelText(/Duración en minutos/), "30");
        await submit(user);

        const args = createExam.mock.calls[0][0];
        expect(args).toEqual({
            courseId: 7,
            requestId: expect.stringMatching(UUID_V4),
            section: 2,
            name: "Parcial 1",
            intro: "",
            visible: false,
            timeOpen: new Date(2099, 5, 10, 10, 0).getTime() / 1000,
            timeClose: new Date(2099, 5, 10, 12, 0).getTime() / 1000,
            timeLimit: 1800,
            grade: 10,
            gradePass: 0,
            attempts: 1,
            shuffleAnswers: true,
            password: "",
            reviewMode: "afterclose",
            notifyStudents: true,
            questions: [
                {
                    question_type: "multiple_choice",
                    question: "¿Qué es una derivada? (editada)",
                    options: ["A", "B", "C", "D"],
                    correct_index: 1,
                    explanation: "Porque sí.",
                    maxmark: 1,
                },
                {
                    question_type: "true_false",
                    question: "¿Es continua?",
                    options: ["Verdadero", "Falso"],
                    correct_index: 1,
                    explanation: "",
                    maxmark: 1,
                },
            ],
        });
    });

    it("muestra los errores junto a cada campo y no llama a Moodle", async () => {
        const user = await openForm();
        await submit(user);

        expect(screen.getByLabelText("Nombre del examen")).toHaveAccessibleDescription("Poné un nombre al examen.");
        expect(screen.getByLabelText("Nombre del examen")).toHaveFocus();
        expect(screen.getByLabelText("Cierre")).toHaveAccessibleDescription(/hace falta una fecha de cierre/);

        fireEvent.change(screen.getByLabelText("Apertura"), { target: { value: "2099-06-10T10:00" } });
        fireEvent.change(screen.getByLabelText("Cierre"), { target: { value: "2099-06-10T09:00" } });
        expect(screen.getByLabelText("Cierre")).toHaveAccessibleDescription(/posterior a la apertura/);

        fireEvent.change(screen.getByLabelText("Apertura"), { target: { value: "" } });
        fireEvent.change(screen.getByLabelText("Cierre"), { target: { value: "2000-01-01T10:00" } });
        expect(screen.getByLabelText("Cierre")).toHaveAccessibleDescription(/fecha futura/);
        expect(createExam).not.toHaveBeenCalled();
    });

    it.each([
        ["Apertura", /Completá la fecha y la hora/],
        ["Cierre", /Completá la fecha y la hora/],
        [/Duración en minutos/, /número válido/],
        ["Nota máxima", /número válido/],
        ["Nota para aprobar (0 = sin nota)", /número válido/],
        ["Puntaje por pregunta", /número válido/],
    ])("no envía si el campo %s está a medio completar", async (label, message) => {
        const user = await openForm();
        await fillRequired(user);
        const input = screen.getByLabelText(label);
        // jsdom never reports bad input: the browser does, with an empty value.
        let badInput = true;
        Object.defineProperty(input, "validity", { configurable: true, get: () => ({ badInput }) });
        await submit(user);

        expect(createExam).not.toHaveBeenCalled();
        expect(input).toHaveAccessibleDescription(message);
        expect(input).toHaveFocus();

        badInput = false;
        fireEvent.blur(input);
        expect(input).not.toHaveAccessibleDescription(message);
        await submit(user);
        await waitFor(() => expect(createExam).toHaveBeenCalledTimes(1));
    });

    it("verdadero/falso se muestra con los textos de Moodle, sin edición, y se elige la correcta", async () => {
        const user = userEvent.setup();
        render(<ExamGeneratorPanel courseId={7} />);
        await generate(user);

        expect(screen.queryByLabelText("Pregunta 2, opción 1")).not.toBeInTheDocument();
        expect(screen.queryByDisplayValue("Verdadero")).not.toBeInTheDocument();
        expect(screen.getByText("Verdadero")).toBeInTheDocument();
        const [first, second] = [1, 2].map((o) => screen.getByLabelText(`Pregunta 2: la opción ${o} es la correcta`));
        expect(second).toBeChecked();

        await user.click(first);
        await user.click(screen.getByRole("button", { name: "Crear examen en Moodle" }));
        await fillRequired(user);
        await submit(user);
        expect(createExam.mock.calls[0][0].questions[1]).toMatchObject({
            options: ["Verdadero", "Falso"], correct_index: 0,
        });
    });

    it("un verdadero/falso irreconocible obliga a elegir antes de crear o exportar", async () => {
        generateExam.mockResolvedValue({ questions: [{ ...QUESTIONS[1], options: ["Sí", "No"] }] });
        const user = userEvent.setup();
        render(<ExamGeneratorPanel courseId={7} />);
        await generate(user);

        await user.click(screen.getByRole("button", { name: /Exportar como GIFT/ }));
        expect(downloadGiftFile).not.toHaveBeenCalled();
        expect(screen.getByRole("alert")).toHaveTextContent("Marcá cuál es la respuesta correcta.");

        await user.click(screen.getByRole("button", { name: "Crear examen en Moodle" }));
        expect(screen.queryByLabelText("Nombre del examen")).not.toBeInTheDocument();

        await user.click(screen.getByLabelText("Pregunta 1: la opción 1 es la correcta"));
        await user.click(screen.getByRole("button", { name: /Exportar como GIFT/ }));
        expect(downloadGiftFile).toHaveBeenCalledTimes(1);
    });

    it.each(["a<b", "<b>Parcial</b>", "Parcial <"])("rechaza el nombre %s por parecer HTML", async (name) => {
        const user = await openForm();
        await fillRequired(user);
        fireEvent.change(screen.getByLabelText("Nombre del examen"), { target: { value: name } });
        await submit(user);

        expect(screen.getByLabelText("Nombre del examen")).toHaveAccessibleDescription(/etiquetas HTML/);
        expect(createExam).not.toHaveBeenCalled();
    });

    it.each([
        "a < b y c > d",
        "Unidad 2 -> límites",
        '<span lang="es" class="multilang">Parcial</span>',
    ])("acepta el nombre %s", async (name) => {
        const user = await openForm();
        await fillRequired(user);
        fireEvent.change(screen.getByLabelText("Nombre del examen"), { target: { value: name } });
        await submit(user);

        await waitFor(() => expect(createExam).toHaveBeenCalledTimes(1));
    });

    it("no abre el formulario con preguntas incompletas", async () => {
        generateExam.mockResolvedValue({
            questions: [{ ...QUESTIONS[0], question: " ", options: ["A", ""], correct_index: 5 }],
        });
        const user = userEvent.setup();
        render(<ExamGeneratorPanel courseId={7} />);
        await generate(user);
        await user.click(screen.getByRole("button", { name: "Crear examen en Moodle" }));

        const statement = screen.getByLabelText("Enunciado de la pregunta 1");
        expect(statement).toHaveAccessibleDescription(/enunciado.*opciones vacías.*respuesta correcta/);
        expect(statement).toHaveFocus();
        expect(screen.queryByLabelText("Nombre del examen")).not.toBeInTheDocument();
    });

    it("volver a las preguntas no pierde lo cargado", async () => {
        const user = await openForm();
        await user.type(screen.getByLabelText("Nombre del examen"), "Parcial 1");
        await user.click(screen.getByRole("button", { name: "Volver a las preguntas" }));

        expect(screen.getByRole("button", { name: "Crear examen en Moodle" })).toHaveFocus();
        await user.click(screen.getByRole("button", { name: "Crear examen en Moodle" }));
        expect(screen.getByLabelText("Nombre del examen")).toHaveValue("Parcial 1");
    });
});

describe("ExamCreateForm — creación", () => {
    it("ante un error muestra el mensaje de Moodle, conserva todo y reusa el requestid", async () => {
        createExam.mockRejectedValueOnce({ message: "La unidad elegida no existe.", errorcode: "invalidsection" });
        const user = await openForm();
        await fillRequired(user);
        await submit(user);

        expect(await screen.findByRole("alert")).toHaveTextContent("La unidad elegida no existe.");
        expect(screen.getByLabelText("Nombre del examen")).toHaveValue("Parcial 1");

        await submit(user);
        await screen.findByText("El examen se creó en Moodle.");
        const [first, second] = createExam.mock.calls;
        expect(second[0].requestId).toBe(first[0].requestId);
    });

    it("un fallo de red muestra el mensaje genérico", async () => {
        createExam.mockRejectedValue(new Error("Failed to fetch"));
        const user = await openForm();
        await fillRequired(user);
        await submit(user);

        expect(await screen.findByRole("alert")).toHaveTextContent("No se pudo crear el examen. Intentá de nuevo.");
    });

    it("un doble clic crea un solo examen y el botón queda deshabilitado", async () => {
        createExam.mockReturnValue(new Promise(() => {}));
        const user = await openForm();
        await fillRequired(user);
        await user.dblClick(screen.getByRole("button", { name: "Crear examen" }));

        expect(screen.getByRole("button", { name: "Creando examen..." })).toBeDisabled();
        expect(screen.getByRole("button", { name: "Volver a las preguntas" })).toBeDisabled();
        expect(createExam).toHaveBeenCalledTimes(1);
    });

    it("al terminar ofrece los enlaces y otro examen usa un requestid nuevo", async () => {
        const user = await openForm();
        await fillRequired(user);
        await submit(user);

        const view = await screen.findByRole("link", { name: "Ver examen" });
        expect(view).toHaveAttribute("href", CREATED.url);
        expect(view).toHaveAttribute("target", "_blank");
        expect(view).toHaveAttribute("rel", "noopener noreferrer");
        expect(screen.getByRole("link", { name: "Más opciones en Moodle" })).toHaveAttribute("href", CREATED.editurl);
        expect(screen.getByText("Está oculto para los alumnos.")).toBeInTheDocument();

        await user.click(screen.getByRole("button", { name: "Generar otro examen" }));
        await user.click(screen.getByRole("button", { name: "Siguiente" }));
        await user.click(screen.getByRole("button", { name: /Generar examen/ }));
        await user.click(await screen.findByRole("button", { name: "Crear examen en Moodle" }));
        expect(screen.getByLabelText("Nombre del examen")).toHaveValue("");
        await fillRequired(user);
        await submit(user);

        await waitFor(() => expect(createExam).toHaveBeenCalledTimes(2));
        const [first, second] = createExam.mock.calls;
        expect(second[0].requestId).not.toBe(first[0].requestId);
    });

    it("genera un UUID v4 sin crypto.randomUUID (http sin TLS)", async () => {
        const real = globalThis.crypto;
        vi.stubGlobal("crypto", { getRandomValues: (a) => real.getRandomValues(a) });
        const user = await openForm();
        await fillRequired(user);
        await submit(user);

        expect(createExam.mock.calls[0][0].requestId).toMatch(UUID_V4);
    });
});
