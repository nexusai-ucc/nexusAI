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
 * HelpPanel — "Help" tab of NexusAI Materials (ONB-07 / #430).
 *
 * Explains what each of the 5 tools of the teacher panel is and what it is
 * for. Copy taken from `AYUDA_DOCENTE_ONBOARDING.md` section 5
 * (ONB-08 / #431) — direct translation to English, the source doc is only
 * in Spanish.
 *
 * 100% static content, no API calls.
 */

const T = {
    es: {
        intro: "Guía rápida de las herramientas de NexusAI en este curso.",
        cards: [
            {
                title: "Material",
                body: "Acá subís y gestionás los archivos que alimentan al asistente. Cada archivo pasa por un proceso de indexado (lo ves como “procesando” → “indexado”). Una vez indexado, el asistente puede citarlo en sus respuestas. Podés reemplazar un archivo manteniendo su historial.",
            },
            {
                title: "Preguntas de alumnos (Gaps + FAQ)",
                body: "Gaps detectados: temas sobre los que tus alumnos preguntan mucho y el material no cubre bien — te señala dónde reforzar. FAQ: las preguntas más frecuentes agrupadas por tema, para que veas qué les cuesta sin leer cada conversación.",
            },
            {
                title: "Analytics",
                body: "Uso del asistente en tu curso: cuántas consultas, en qué unidades se concentran, evolución en el tiempo. Sirve para ver qué temas generan más dudas.",
            },
            {
                title: "Generar examen",
                body: "Crea un borrador de examen (múltiple choice, V/F, desarrollo) a partir del material indexado. Revisá y editá las preguntas y usá “Crear examen en Moodle”: en la misma pantalla elegís nombre, unidad, fechas, calificación y aviso. El examen queda oculto si no lo marcás visible. “Exportar como GIFT” sirve para llevar las preguntas a otro curso. Siempre revisá las preguntas antes de usarlas.",
            },
            {
                title: "Buscar",
                body: "Búsqueda semántica sobre todo el material del curso: encontrás dónde se explica un concepto aunque no sepas el nombre exacto del archivo.",
            },
        ],
    },
    en: {
        intro: "Quick guide to the NexusAI tools in this course.",
        cards: [
            {
                title: "Material",
                body: "This is where you upload and manage the files that feed the assistant. Each file goes through an indexing process (you'll see “processing” → “indexed”). Once indexed, the assistant can cite it in its answers. You can replace a file while keeping its history.",
            },
            {
                title: "Student questions (Gaps + FAQ)",
                body: "Detected gaps: topics your students ask about a lot that the material doesn't cover well — flags where to reinforce. FAQ: the most frequent questions grouped by topic, so you can see what's tripping students up without reading every conversation.",
            },
            {
                title: "Analytics",
                body: "Assistant usage in your course: how many queries, which units they concentrate on, evolution over time. Useful for seeing which topics generate the most doubts.",
            },
            {
                title: "Generate exam",
                body: "Creates a draft exam (multiple choice, true/false, open-ended) from the indexed material. Review and edit the questions, then use “Create exam in Moodle”: on the same screen you choose the name, unit, dates, grading and notification. The exam stays hidden unless you mark it visible. “Export as GIFT” takes the questions to another course. Always review the questions before using them.",
            },
            {
                title: "Search",
                body: "Semantic search across all the course material: find where a concept is explained even if you don't know the exact file name.",
            },
        ],
    },
};

export default function HelpPanel({ lang = "es" }) {
    const t = T[lang] || T.es;

    return (
        <>
            <p className="nexusai-documents__intro">{t.intro}</p>

            <div className="nexusai-doc-card nexusai-help">
                {t.cards.map(({ title, body }) => (
                    <div key={title} className="nexusai-help__card">
                        <h3 className="nexusai-documents__heading nexusai-help__card-title">{title}</h3>
                        <p className="nexusai-help__card-body">{body}</p>
                    </div>
                ))}
            </div>
        </>
    );
}
