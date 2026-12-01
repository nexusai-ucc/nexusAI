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

import { describe, it, expect, vi, beforeEach } from "vitest";
import { render, screen, waitFor } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import ChatApp from "./ChatApp.jsx";

// ChatApp orquesta el flujo central del producto (ASIST-*): enviar una
// pregunta, mostrar la respuesta streameada con sus fuentes citadas, el
// estado "no encontré esto en el material" (grounded === false), y la
// recuperación ante un error del backend con "Reintentar". Se mockea la capa
// de transporte (api/chat.js, api/history.js) — el streaming SSE real y el
// proxy PHP están fuera del alcance de un test de componente React.
vi.mock("./api/chat.js", () => ({
    sendMessage: vi.fn(),
    sendMessageStream: vi.fn(),
    submitMessageFeedback: vi.fn().mockResolvedValue({ ok: true }),
}));
vi.mock("./api/history.js", () => ({
    getSessionMessages: vi.fn(),
}));

import { sendMessageStream } from "./api/chat.js";

// The finished answer is repeated in the screen-reader announcement
// (.nexusai-sr-only); text queries look only at the visible bubbles.
const VISIBLE = { ignore: "script, style, .nexusai-sr-only" };

const BASE_PROPS = { courseid: 5, userid: 1, sesskey: "sk", wwwroot: "http://moodle.local", lang: "es" };

function openChat() {
    render(<ChatApp {...BASE_PROPS} />);
    return userEvent.setup();
}

async function askQuestion(user, text) {
    await user.click(screen.getByLabelText("Abrir chat"));
    await user.type(screen.getByLabelText("Tu pregunta"), text);
    await user.click(screen.getByLabelText("Enviar mensaje"));
}

// Simula la secuencia de callbacks que sendMessageStream() dispara en un
// intercambio real (meta con fuentes → tokens → answer_meta → done).
function streamImpl({ sources = [], hasRelevantContext = true, grounded = true, answer = "La respuesta." } = {}) {
    return async (_params, { onMeta, onToken, onAnswerMeta, onDone }) => {
        onMeta?.({ session_id: "sess-1", sources, has_relevant_context: hasRelevantContext });
        for (const word of answer.split(" ")) {
            onToken?.(word + " ");
        }
        onAnswerMeta?.({ grounded });
        onDone?.({ assistant_message_id: "real-msg-1" });
    };
}

beforeEach(() => {
    vi.clearAllMocks();
    // jsdom no implementa scrollIntoView; ChatApp lo llama en cada mensaje
    // nuevo para el auto-scroll (ver ChatApp.jsx, efecto sobre messagesEndRef).
    Element.prototype.scrollIntoView = vi.fn();
});

describe("ChatApp — envío de pregunta y respuesta (flujo central)", () => {
    it("envía la pregunta, la muestra optimísticamente y renderiza la respuesta del asistente", async () => {
        sendMessageStream.mockImplementation(streamImpl({ answer: "Esta es la respuesta del asistente." }));
        const user = openChat();

        await askQuestion(user, "¿Qué es una derivada?");

        expect(await screen.findByText("¿Qué es una derivada?")).toBeInTheDocument();
        await waitFor(() =>
            expect(screen.getByText(/Esta es la respuesta del asistente\./, VISIBLE)).toBeInTheDocument()
        );
        expect(sendMessageStream).toHaveBeenCalledWith(
            expect.objectContaining({ question: "¿Qué es una derivada?", courseId: 5 }),
            expect.any(Object)
        );
    });

    it("renderiza las fuentes citadas como pills clickeables cuando hay contexto relevante", async () => {
        sendMessageStream.mockImplementation(
            streamImpl({
                sources: [
                    { document_filename: "apunte1.pdf", document_id: "doc-1", chunk_index: 0, similarity: 0.9 },
                ],
                hasRelevantContext: true,
                grounded: true,
            })
        );
        const user = openChat();
        await askQuestion(user, "¿Qué dice el apunte?");

        const pill = await screen.findByRole("button", { name: /apunte1\.pdf/ });
        expect(pill).not.toBeDisabled();
    });

    it('muestra el estado "no encontré esto en el material" ocultando fuentes cuando el backend marca grounded=false', async () => {
        sendMessageStream.mockImplementation(
            streamImpl({
                sources: [{ document_filename: "apunte1.pdf", chunk_index: 0 }],
                hasRelevantContext: true,
                grounded: false,
                answer: "No encontré información sobre eso en el material del curso.",
            })
        );
        const user = openChat();
        await askQuestion(user, "¿Cuál es la capital de la Luna?");

        await waitFor(() =>
            expect(screen.getByText(/No encontré información sobre eso/, VISIBLE)).toBeInTheDocument()
        );
        expect(screen.queryByRole("button", { name: /apunte1\.pdf/ })).not.toBeInTheDocument();
    });

    it("al fallar el envío, saca el mensaje optimista y ofrece Reintentar", async () => {
        sendMessageStream.mockRejectedValue(new Error("HTTP 503: backend down"));
        const user = openChat();

        await askQuestion(user, "¿Qué entra en el parcial?");

        expect(await screen.findByRole("alert")).toHaveTextContent(
            "El asistente no está disponible en este momento. Probá de nuevo en unos minutos."
        );
        expect(screen.queryByText("¿Qué entra en el parcial?")).not.toBeInTheDocument();

        sendMessageStream.mockImplementation(streamImpl({ answer: "Ahora sí funciona." }));
        await user.click(screen.getByRole("button", { name: "Reintentar" }));

        await waitFor(() => expect(screen.getByText(/Ahora sí funciona\./, VISIBLE)).toBeInTheDocument());
        expect(screen.queryByRole("alert")).not.toBeInTheDocument();
    });

    it("Regenerar vuelve a pedir la última pregunta y reemplaza la respuesta", async () => {
        // Arrange.
        sendMessageStream.mockImplementation(streamImpl({ answer: "Primera respuesta." }));
        const user = openChat();
        await askQuestion(user, "¿Qué es una pila?");
        await screen.findByText(/Primera respuesta\./, VISIBLE);
        sendMessageStream.mockImplementation(streamImpl({ answer: "Segunda respuesta." }));

        // Act.
        await user.click(screen.getByRole("button", { name: "Regenerar" }));

        // Assert.
        expect(await screen.findByText(/Segunda respuesta\./, VISIBLE)).toBeInTheDocument();
        expect(screen.queryByText(/Primera respuesta\./, VISIBLE)).not.toBeInTheDocument();
        expect(sendMessageStream).toHaveBeenCalledTimes(2);
    });

    it("al recibir un evento de error a mitad de stream (onError), saca el bubble parcial y muestra el error genérico", async () => {
        // A diferencia del test de arriba ("al fallar el envío"), acá el
        // fallo no es un rechazo de sendMessageStream antes de arrancar el
        // stream — es el callback onError que sendMessageStream() dispara
        // DESPUÉS de que ya llegaron tokens (evento SSE "error" a mitad de
        // respuesta). ChatApp.jsx lo maneja re-lanzándolo como excepción
        // dentro del try/catch (ver el `onError: (detail) => { throw new
        // Error(detail); }` del componente) — este test verifica que ese
        // camino realmente limpia la burbuja parcial en vez de dejarla
        // colgada, y que no hay ningún status HTTP en el detail para
        // mapear a un mensaje curado, así que cae al genérico.
        sendMessageStream.mockImplementation(async (_params, { onToken, onError }) => {
            onToken?.("Esto es lo que alcanzó ");
            onError("El proveedor LLM no respondió a tiempo");
        });
        const user = openChat();

        await askQuestion(user, "¿Qué es una integral?");

        // La burbuja parcial ("Esto es lo que alcanzó ") no debe quedar
        // colgada en pantalla — se saca junto con el mensaje optimista.
        await waitFor(() =>
            expect(screen.queryByText(/Esto es lo que alcanzó/, VISIBLE)).not.toBeInTheDocument()
        );
        expect(screen.queryByText("¿Qué es una integral?")).not.toBeInTheDocument();
        expect(await screen.findByRole("alert")).toHaveTextContent(
            "Algo salió mal. Tocá «Reintentar» para volver a enviar tu pregunta."
        );
    });

    it("un mensaje bloqueado muestra el motivo, sin «Reintentar», y «Regenerar» no lo vuelve a mandar", async () => {
        sendMessageStream.mockImplementationOnce(async (_params, { onToken, onDone }) => {
            onToken?.("Respuesta anterior.");
            onDone?.({});
        });
        const user = openChat();
        await askQuestion(user, "¿Qué es una integral?");
        await screen.findByText(/Respuesta anterior\./, VISIBLE);
        sendMessageStream.mockImplementationOnce(async (_params, { onError }) => {
            onError("Tu mensaje no cumple con las normas.", { code: "content_blocked" });
        });

        await user.type(screen.getByRole("textbox"), "mensaje bloqueado{Enter}");

        expect(await screen.findByRole("alert")).toHaveTextContent("Tu mensaje no cumple con las normas.");
        expect(screen.queryByRole("button", { name: "Reintentar" })).not.toBeInTheDocument();
        await user.click(screen.getByRole("button", { name: /Regenerar/ }));
        await waitFor(() => expect(sendMessageStream).toHaveBeenCalledTimes(3));
        expect(sendMessageStream.mock.calls[2][0].question).toBe("¿Qué es una integral?");
    });

    it("si la moderación no está disponible, muestra el motivo y deja reintentar", async () => {
        sendMessageStream.mockImplementation(async (_params, { onError }) => {
            onError("No pudimos revisar tu mensaje.", { code: "moderation_unavailable" });
        });
        const user = openChat();

        await askQuestion(user, "¿Qué es una integral?");

        expect(await screen.findByRole("alert")).toHaveTextContent("No pudimos revisar tu mensaje.");
        expect(screen.getByRole("button", { name: "Reintentar" })).toBeInTheDocument();
    });

    it("muestra el mensaje de rate limit (429) cuando el backend lo devuelve", async () => {
        sendMessageStream.mockRejectedValue(new Error('HTTP 429: {"detail":"quota exceeded"}'));
        const user = openChat();

        await askQuestion(user, "pregunta cualquiera");

        expect(await screen.findByRole("alert")).toHaveTextContent(
            "Se alcanzó el límite de uso por ahora. Probá de nuevo en unos minutos."
        );
    });
});

describe("ChatApp — accesibilidad (WCAG 2.4.3 y 4.1.3)", () => {
    it("al abrir lleva el foco a la caja de pregunta y al cerrar con Escape lo devuelve al botón", async () => {
        const user = openChat();

        await user.click(screen.getByLabelText("Abrir chat"));
        expect(screen.getByLabelText("Tu pregunta")).toHaveFocus();

        await user.keyboard("{Escape}");
        expect(screen.getByLabelText("Abrir chat")).toHaveFocus();
    });

    it("anuncia la respuesta terminada en una región aria-live", async () => {
        sendMessageStream.mockImplementation(streamImpl({ answer: "Una **integral** mide el área." }));
        const user = openChat();

        await askQuestion(user, "¿Qué es una integral?");

        await waitFor(() =>
            expect(screen.getByText(/^Respuesta del asistente: Una integral mide el área\.$/))
                .toHaveAttribute("aria-live", "polite")
        );
    });
});
