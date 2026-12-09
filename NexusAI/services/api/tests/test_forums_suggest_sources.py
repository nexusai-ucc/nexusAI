"""La sugerencia de respuesta del foro no nombra archivos ni fuentes.

La publica el docente y puede apoyarse en material oculto para los alumnos,
así que una cita como «(fuente: "Examen modelo.pdf")» revelaría que existe.
"""

import pytest

from app.forums.router import _SUGGEST_SYSTEM, _strip_source_mentions


def test_prompt_no_longer_asks_to_cite_files():
    assert "citá el nombre del archivo" not in _SUGGEST_SYSTEM
    assert "No menciones nombres de archivos" in _SUGGEST_SYSTEM


@pytest.mark.parametrize(
    ("text", "expected"),
    [
        (
            'Es escrito, 45 minutos (fuente: "Examen modelo del recuperatorio.pdf"). ¡Suerte!',
            "Es escrito, 45 minutos. ¡Suerte!",
        ),
        (
            'No se permiten apuntes (podés consultarlo en el "Examen modelo.pdf"). ¡Buena suerte!',
            "No se permiten apuntes. ¡Buena suerte!",
        ),
        ('Dura 45 minutos [Fuente: "Examen modelo.pdf"]', "Dura 45 minutos"),
        ("See the slides (source: Unit 2).", "See the slides."),
    ],
)
def test_strip_source_mentions_removes_citations(text, expected):
    assert _strip_source_mentions(text) == expected


def test_strip_source_mentions_keeps_other_parentheses():
    text = "Son 10 preguntas (6 puntos) y 1 de desarrollo (4 puntos)."
    assert _strip_source_mentions(text) == text
