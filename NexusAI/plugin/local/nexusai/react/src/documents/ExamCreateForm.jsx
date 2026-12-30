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
 * ExamCreateForm — creates the Moodle quiz from the previewed bank (#738).
 *
 * The parent keeps it mounted (and `hidden`) while the teacher goes back to the
 * questions, so the values and the request id survive. A new bank mounts a new
 * form, and therefore a new request id.
 */

import { useEffect, useRef, useState } from "react";
import { createExam } from "../api/quiz.js";
import { listCourseSections } from "../api/courseSections.js";
import { getFriendlyErrorMessage } from "../components/errors.js";
import { IconClipboardList } from "../components/icons.jsx";
import { toExamQuestions } from "./examQuestions.js";

const INITIAL_VALUES = {
    name: "",
    intro: "",
    section: "0",
    visible: false,
    timeOpen: "",
    timeClose: "",
    timeLimit: "",
    grade: "10",
    gradePass: "0",
    attempts: "1",
    maxmark: "1",
    shuffleAnswers: true,
    password: "",
    reviewMode: "afterclose",
    notifyStudents: true,
};

// Order of the fields on screen: the first one with an error gets the focus.
const VALIDATED_FIELDS = ["name", "timeOpen", "timeClose", "timeLimit", "grade", "gradePass", "maxmark"];

// A half-typed date or a malformed number reads as "" (the same as an empty
// field), so only the input's validity tells them apart.
const BAD_INPUT_ERRORS = {
    timeOpen: "dateIncomplete",
    timeClose: "dateIncomplete",
    timeLimit: "numberInvalid",
    grade: "numberInvalid",
    gradePass: "numberInvalid",
    maxmark: "numberInvalid",
};

// crypto.randomUUID only exists in secure contexts (not on plain http sites).
function uuidV4() {
    if (globalThis.crypto.randomUUID) return globalThis.crypto.randomUUID();
    const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join("");
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

// datetime-local has no zone: Date reads it in the browser's one.
function toUnix(value) {
    return value ? Math.floor(new Date(value).getTime() / 1000) : 0;
}

function browserZone() {
    const offset = -new Date().getTimezoneOffset();
    const pad = (n) => String(Math.floor(n)).padStart(2, "0");
    const utc = `UTC${offset < 0 ? "-" : "+"}${pad(Math.abs(offset) / 60)}:${pad(Math.abs(offset) % 60)}`;
    const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
    return zone ? `${zone}, ${utc}` : utc;
}

// Moodle's validation errors arrive as readable text with an errorcode; anything
// else (network, backend HTTP errors) goes through the shared friendly messages.
function createErrorMessage(err, fallback, lang) {
    const message = err?.message || "";
    if (err?.errorcode && message && !/HTTP\s+\d+/.test(message)) return message;
    return getFriendlyErrorMessage(err, fallback, lang);
}

// Mirrors the server check (PARAM_TEXT must leave the name untouched): PHP's
// strip_tags drops any "<" not followed by a space, except multilang tags.
function looksLikeHtml(name) {
    const rest = name
        .replace(/<span(?:\s+lang="[\w-]+"|\s+class="multilang"){2}\s*>([^<]*)<\/span>/g, "$1")
        .replace(/<lang lang="[\w-]+"\s*>([^<]*)<\/lang>/g, "$1");
    return /<(?![ \t\n\r\f\v])/.test(rest);
}

function validate(values) {
    const errors = {};
    const name = values.name.trim();
    const open = toUnix(values.timeOpen);
    const close = toUnix(values.timeClose);
    const timeLimit = Number(values.timeLimit || 0);
    const grade = Number(values.grade);
    const gradePass = Number(values.gradePass || 0);

    if (!name) errors.name = "nameRequired";
    else if (name.length > 255) errors.name = "nameTooLong";
    else if (looksLikeHtml(name)) errors.name = "nameHtml";

    if (close) {
        if (open && close <= open) errors.timeClose = "closeBeforeOpen";
        else if (close <= Date.now() / 1000) errors.timeClose = "closeInPast";
    } else if (values.reviewMode === "afterclose") {
        errors.timeClose = "closeRequired";
    }
    if (!Number.isInteger(timeLimit) || timeLimit < 0) errors.timeLimit = "timeLimitInvalid";
    if (!(grade > 0)) errors.grade = "gradeInvalid";
    else if (!(gradePass >= 0 && gradePass <= grade)) errors.gradePass = "gradePassInvalid";
    if (!(Number(values.maxmark) > 0)) errors.maxmark = "maxmarkInvalid";
    return errors;
}

const TEXT = {
    es: {
        title: "Crear examen en Moodle",
        summary: (n) => `Se van a usar las ${n} preguntas de la vista previa.`,
        back: "Volver a las preguntas",
        general: "General",
        name: "Nombre del examen",
        intro: "Descripción (opcional)",
        section: "Unidad",
        generalSection: "General",
        visible: "Visible para los alumnos",
        visibleHint: "Si queda sin marcar, el examen se crea oculto.",
        time: "Tiempo",
        timeOpen: "Apertura",
        timeClose: "Cierre",
        timeLimit: "Duración en minutos (vacío = sin límite)",
        zone: (z) => `Las fechas se interpretan en la zona horaria de este dispositivo: ${z}.`,
        grading: "Calificación",
        grade: "Nota máxima",
        gradePass: "Nota para aprobar (0 = sin nota)",
        attempts: "Intentos permitidos",
        unlimited: "Ilimitados",
        maxmark: "Puntaje por pregunta",
        security: "Seguridad (opcional)",
        shuffle: "Mezclar las respuestas",
        password: "Contraseña",
        results: "Resultados",
        reviewMode: "Cuándo ve el alumno la nota y las respuestas",
        afterclose: "Después del cierre",
        immediately: "Apenas entrega",
        never: "Nunca (ni nota ni respuestas)",
        notice: "Aviso",
        notify: "Notificar a los alumnos",
        warnNoDates: "Sin fechas, el examen no aparece en el calendario.",
        warnHidden: "El examen queda oculto: el aviso a los alumnos sale cuando lo hagas visible.",
        warnOpen: "Hay preguntas abiertas: las vas a tener que corregir a mano.",
        submit: "Crear examen",
        creating: "Creando examen...",
        genericError: "No se pudo crear el examen. Intentá de nuevo.",
        success: "El examen se creó en Moodle.",
        alreadyCreated: "Este examen ya se había creado con el primer envío; los cambios que hiciste después no se aplicaron. Revisalo desde Moodle.",
        hiddenNote: "Está oculto para los alumnos.",
        view: "Ver examen",
        more: "Más opciones en Moodle",
        another: "Generar otro examen",
        newTab: "(se abre en una pestaña nueva)",
        errors: {
            nameRequired: "Poné un nombre al examen.",
            dateIncomplete: "Completá la fecha y la hora, o dejá el campo vacío.",
            numberInvalid: "Escribí un número válido.",
            nameTooLong: "El nombre puede tener hasta 255 caracteres.",
            nameHtml: "El nombre no puede tener etiquetas HTML. Si usás “<”, dejá un espacio después.",
            closeBeforeOpen: "El cierre tiene que ser posterior a la apertura.",
            closeInPast: "El cierre tiene que ser una fecha futura.",
            closeRequired: "Para mostrar los resultados después del cierre hace falta una fecha de cierre.",
            timeLimitInvalid: "La duración tiene que ser un número entero de minutos.",
            gradeInvalid: "La nota máxima tiene que ser mayor que 0.",
            gradePassInvalid: "La nota para aprobar va de 0 a la nota máxima.",
            maxmarkInvalid: "El puntaje tiene que ser mayor que 0.",
        },
    },
    en: {
        title: "Create exam in Moodle",
        summary: (n) => `The ${n} questions of the preview will be used.`,
        back: "Back to the questions",
        general: "General",
        name: "Exam name",
        intro: "Description (optional)",
        section: "Unit",
        generalSection: "General",
        visible: "Visible to students",
        visibleHint: "If left unchecked, the exam is created hidden.",
        time: "Timing",
        timeOpen: "Opens",
        timeClose: "Closes",
        timeLimit: "Duration in minutes (empty = no limit)",
        zone: (z) => `Dates are read in this device's time zone: ${z}.`,
        grading: "Grading",
        grade: "Maximum grade",
        gradePass: "Grade to pass (0 = none)",
        attempts: "Attempts allowed",
        unlimited: "Unlimited",
        maxmark: "Points per question",
        security: "Security (optional)",
        shuffle: "Shuffle the answers",
        password: "Password",
        results: "Results",
        reviewMode: "When students see the grade and answers",
        afterclose: "After the exam closes",
        immediately: "As soon as they submit",
        never: "Never (no grade, no answers)",
        notice: "Notification",
        notify: "Notify students",
        warnNoDates: "Without dates, the exam won't show up in the calendar.",
        warnHidden: "The exam stays hidden: students are notified once you make it visible.",
        warnOpen: "There are open questions: you will have to grade them manually.",
        submit: "Create exam",
        creating: "Creating exam...",
        genericError: "Couldn't create the exam. Try again.",
        success: "The exam was created in Moodle.",
        alreadyCreated: "This exam had already been created by the first submission; later changes were not applied. Check it in Moodle.",
        hiddenNote: "It is hidden from students.",
        view: "View exam",
        more: "More options in Moodle",
        another: "Generate another exam",
        newTab: "(opens in a new tab)",
        errors: {
            nameRequired: "Give the exam a name.",
            dateIncomplete: "Fill in both the date and the time, or leave the field empty.",
            numberInvalid: "Enter a valid number.",
            nameTooLong: "The name can have up to 255 characters.",
            nameHtml: "The name can't contain HTML tags. If you use “<”, leave a space after it.",
            closeBeforeOpen: "The closing date must be after the opening date.",
            closeInPast: "The closing date must be in the future.",
            closeRequired: "A closing date is needed to show results after the exam closes.",
            timeLimitInvalid: "The duration must be a whole number of minutes.",
            gradeInvalid: "The maximum grade must be greater than 0.",
            gradePassInvalid: "The grade to pass goes from 0 to the maximum grade.",
            maxmarkInvalid: "The points must be greater than 0.",
        },
    },
};

export default function ExamCreateForm({ courseId, lang = "es", questions, hidden = false, onBack, onNewExam }) {
    const L = TEXT[lang] || TEXT.es;
    const [values, setValues] = useState(INITIAL_VALUES);
    const [sections, setSections] = useState([]);
    const [attempted, setAttempted] = useState(false);
    const [badFields, setBadFields] = useState({});
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const [result, setResult] = useState(null);
    const [requestId] = useState(uuidV4);
    const busyRef = useRef(false);
    const formRef = useRef(null);
    const titleRef = useRef(null);
    const successRef = useRef(null);
    const errorRef = useRef(null);

    useEffect(() => {
        let cancelled = false;
        listCourseSections(courseId)
            .then((list) => { if (!cancelled) setSections(list || []); })
            // Without the list the exam goes to General (0), like the material upload.
            .catch(() => {});
        return () => { cancelled = true; };
    }, [courseId]);

    useEffect(() => {
        if (!hidden) titleRef.current?.focus();
    }, [hidden]);

    useEffect(() => {
        if (result) successRef.current?.focus();
    }, [result]);

    useEffect(() => {
        if (error) errorRef.current?.focus();
    }, [error]);

    const errors = { ...(attempted ? validate(values) : {}), ...badFields };

    // Drops the bad input error of a field once the browser accepts it again.
    const recheck = (field) => (e) => {
        if (e.target.validity.badInput || !badFields[field]) return;
        setBadFields((prev) => {
            const next = { ...prev };
            delete next[field];
            return next;
        });
    };

    const set = (field) => (e) => {
        const { type, checked, value } = e.target;
        setValues((prev) => ({ ...prev, [field]: type === "checkbox" ? checked : value }));
    };

    const inputProps = (field) => ({
        id: `nexusai-exam-${field}`,
        value: values[field],
        onChange: (e) => {
            set(field)(e);
            recheck(field)(e);
        },
        onBlur: recheck(field),
        "aria-invalid": !!errors[field],
        "aria-describedby": errors[field] ? `nexusai-exam-${field}-error` : undefined,
    });

    // Label + control + error message; the label wraps only its own text so the
    // accessible name does not include the error.
    const field = (name, label, control, wide = false) => (
        <div className={`nexusai-exam__field${wide ? " nexusai-exam__field--wide" : ""}`}>
            <label htmlFor={`nexusai-exam-${name}`}>{label}</label>
            {control}
            {errors[name] && (
                <p id={`nexusai-exam-${name}-error`} className="nexusai-exam__field-error" role="alert">
                    {L.errors[errors[name]]}
                </p>
            )}
        </div>
    );

    const check = (name, label) => (
        <label className="nexusai-exam__check">
            <input type="checkbox" checked={values[name]} onChange={set(name)} />
            {label}
        </label>
    );

    const handleSubmit = async (e) => {
        e.preventDefault();
        // The ref blocks a second submit fired before React disables the button.
        if (busyRef.current) return;
        setAttempted(true);
        const bad = {};
        Object.entries(BAD_INPUT_ERRORS).forEach(([name, key]) => {
            if (formRef.current?.querySelector(`#nexusai-exam-${name}`)?.validity.badInput) bad[name] = key;
        });
        setBadFields(bad);
        const found = { ...validate(values), ...bad };
        const invalid = VALIDATED_FIELDS.find((name) => found[name]);
        if (invalid) {
            formRef.current?.querySelector(`#nexusai-exam-${invalid}`)?.focus();
            return;
        }

        busyRef.current = true;
        setBusy(true);
        setError(null);
        try {
            setResult(await createExam({
                courseId,
                requestId,
                section: Number(values.section),
                name: values.name.trim(),
                intro: values.intro.trim(),
                visible: values.visible,
                timeOpen: toUnix(values.timeOpen),
                timeClose: toUnix(values.timeClose),
                timeLimit: Number(values.timeLimit || 0) * 60,
                grade: Number(values.grade),
                gradePass: Number(values.gradePass || 0),
                attempts: Number(values.attempts),
                shuffleAnswers: values.shuffleAnswers,
                password: values.password,
                reviewMode: values.reviewMode,
                notifyStudents: values.notifyStudents,
                questions: toExamQuestions(questions, Number(values.maxmark), lang),
            }));
        } catch (err) {
            setError(createErrorMessage(err, L.genericError, lang));
        } finally {
            busyRef.current = false;
            setBusy(false);
        }
    };

    if (result) {
        const link = (href, label, className) => (
            <a className={className} href={href} target="_blank" rel="noopener noreferrer" title={`${label} ${L.newTab}`}>
                {label}
            </a>
        );
        return (
            <div className="nexusai-exam__create" hidden={hidden}>
                <div className="nexusai-exam__success" role="status">
                    <h3 className="nexusai-documents__heading" tabIndex={-1} ref={successRef}>{L.success}</h3>
                    {!result.created && <p>{L.alreadyCreated}</p>}
                    {!result.visible && <p>{L.hiddenNote}</p>}
                </div>
                <div className="nexusai-exam__preview-actions nexusai-exam__result-actions">
                    {link(result.url, L.view, "nexusai-btn nexusai-btn--primary")}
                    {link(result.editurl, L.more, "nexusai-btn nexusai-btn--secondary")}
                    <button type="button" className="nexusai-btn nexusai-btn--secondary" onClick={onNewExam}>
                        {L.another}
                    </button>
                </div>
            </div>
        );
    }

    const warnings = [
        !values.timeOpen && !values.timeClose && L.warnNoDates,
        !values.visible && values.notifyStudents && L.warnHidden,
        questions.some((q) => q.question_type === "open") && L.warnOpen,
    ].filter(Boolean);
    const sectionList = sections.length ? sections : [{ section: 0, name: L.generalSection }];

    return (
        <div className="nexusai-exam__create" hidden={hidden}>
            <div className="nexusai-exam__preview-header">
                <h3 className="nexusai-documents__heading" tabIndex={-1} ref={titleRef}>{L.title}</h3>
                <button type="button" className="nexusai-btn nexusai-btn--secondary" onClick={onBack} disabled={busy}>
                    {L.back}
                </button>
            </div>
            <p className="nexusai-exam__hint">{L.summary(questions.length)}</p>

            <form ref={formRef} onSubmit={handleSubmit} noValidate aria-busy={busy}>
                <fieldset className="nexusai-exam__group">
                    <legend>{L.general}</legend>
                    <div className="nexusai-exam__form">
                        {field("name", L.name, <input type="text" maxLength={255} required {...inputProps("name")} />, true)}
                        {field("intro", L.intro, <textarea rows={2} {...inputProps("intro")} />, true)}
                        {field("section", L.section, (
                            <select {...inputProps("section")}>
                                {sectionList.map((s) => (
                                    <option key={s.section} value={s.section}>{s.name}</option>
                                ))}
                            </select>
                        ))}
                    </div>
                    {check("visible", L.visible)}
                    <p className="nexusai-exam__hint">{L.visibleHint}</p>
                </fieldset>

                <fieldset className="nexusai-exam__group">
                    <legend>{L.time}</legend>
                    <div className="nexusai-exam__form nexusai-exam__form--dates">
                        {field("timeOpen", L.timeOpen, <input type="datetime-local" {...inputProps("timeOpen")} />)}
                        {field("timeClose", L.timeClose, <input type="datetime-local" {...inputProps("timeClose")} />)}
                        {field("timeLimit", L.timeLimit, <input type="number" min={0} step={1} {...inputProps("timeLimit")} />)}
                    </div>
                    <p className="nexusai-exam__hint">{L.zone(browserZone())}</p>
                </fieldset>

                <fieldset className="nexusai-exam__group">
                    <legend>{L.grading}</legend>
                    <div className="nexusai-exam__form">
                        {field("grade", L.grade, <input type="number" min={0} step="any" {...inputProps("grade")} />)}
                        {field("gradePass", L.gradePass, <input type="number" min={0} step="any" {...inputProps("gradePass")} />)}
                        {field("attempts", L.attempts, (
                            <select {...inputProps("attempts")}>
                                <option value="0">{L.unlimited}</option>
                                {Array.from({ length: 10 }, (_, i) => (
                                    <option key={i + 1} value={i + 1}>{i + 1}</option>
                                ))}
                            </select>
                        ))}
                        {field("maxmark", L.maxmark, <input type="number" min={0} step="any" {...inputProps("maxmark")} />)}
                    </div>
                </fieldset>

                <details className="nexusai-exam__group">
                    <summary>{L.security}</summary>
                    {check("shuffleAnswers", L.shuffle)}
                    <div className="nexusai-exam__form">
                        {field("password", L.password, <input type="password" autoComplete="new-password" {...inputProps("password")} />)}
                    </div>
                </details>

                <fieldset className="nexusai-exam__group">
                    <legend>{L.results}</legend>
                    <div className="nexusai-exam__form">
                        {field("reviewMode", L.reviewMode, (
                            <select {...inputProps("reviewMode")}>
                                <option value="afterclose">{L.afterclose}</option>
                                <option value="immediately">{L.immediately}</option>
                                <option value="never">{L.never}</option>
                            </select>
                        ), true)}
                    </div>
                </fieldset>

                <fieldset className="nexusai-exam__group">
                    <legend>{L.notice}</legend>
                    {check("notifyStudents", L.notify)}
                </fieldset>

                {warnings.length > 0 && (
                    <ul className="nexusai-exam__warnings">
                        {warnings.map((w) => <li key={w}>{w}</li>)}
                    </ul>
                )}

                {error && (
                    <div className="nexusai-alert nexusai-alert--error" role="alert" tabIndex={-1} ref={errorRef}>
                        <span>{error}</span>
                    </div>
                )}

                <button type="submit" className="nexusai-btn nexusai-btn--primary" disabled={busy || !questions.length}>
                    <IconClipboardList size={15} />
                    {busy ? L.creating : L.submit}
                </button>
            </form>
        </div>
    );
}
