# Eficiencia real por turno — ISABEL vs NAKARI

**Semana 1:** lunes 23/11/2026 → domingo 29/11/2026 (hora Venezuela)
**Semana 2 (referencia):** lunes 30/11/2026 → domingo 06/12/2026
**Fuente:** `chat2` (mensajes de taquillas y respuestas de Soporte).
**Reporte visual:** `REPORTE_EFICIENCIA_TURNOS.html`

---

## Turnos reales

Solo existen **dos turnos**:

| Turno | Horario (Venezuela) |
|---|---|
| 1 | 11:00 AM – 04:30 PM |
| 2 | 04:30 PM – 10:00 PM |

De **10:00 PM a 11:00 AM** no hay turno asignado: es **fuera de horario** y responsabilidad del supervisor.

---

## Regla aplicada

- Si en el turno asignado a una operadora **respondió el SUPERVISOR**, se cuenta como **falla de esa operadora**.
- Si respondió la **otra operadora**, también es un mensaje que la asignada no atendió.
- Si no hubo respuesta, es un mensaje perdido.
- **No atendido por ella** = supervisor + otra operadora + sin respuesta.
- Los mensajes de 10:00 PM a 11:00 AM **no se cargan a ISABEL ni a NAKARI**: son fuera de horario.

---

## Semana 1 — Cumplimiento en turnos asignados

| Operadora | Mensajes en sus turnos | Respondió ella | % propia | Supervisor (falla) | % falla sup. | Otra operadora | Sin resp. | No atendido | % no atendido | Mediana propia |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| **ISABEL** | 68 | 40 | **58,8 %** | 27 | **39,7 %** | 1 | 0 | 28 | **41,2 %** | **39 s** |
| **NAKARI** | 81 | 37 | 45,7 % | 12 | **14,8 %** | 26 | 6 | 44 | 54,3 % | 54 s |

### Lectura

- **Por fallos de supervisor:** NAKARI tiene menos proporción (14,8 % vs 39,7 %).
- **Por cobertura total:** ISABEL es mejor (41,2 % no atendido vs 54,3 % de NAKARI).
- La diferencia está en que, cuando NAKARI falla, **26 mensajes los cubre ISABEL** y 6 quedan sin respuesta. En los turnos de ISABEL solo 1 lo cubre NAKARI y ninguno queda sin respuesta.
- ISABEL además responde más rápido en sus propios turnos: **39 s** vs **54 s**.

---

## Semana 1 — Turnos por día

| Día | Turno | Asignada | Mensajes | Ella | Supervisor | Otra | Sin resp. | Estado |
|---|---|---|---:|---:|---:|---:|---:|---|
| Lunes | 16:30 | ISABEL | 24 | 15 | 9 | 0 | 0 | falla: supervisor |
| Martes | 11:00 | Sin asignar | 3 | 0 | 0 | 3 | 0 | sin operadora |
| Martes | 16:30 | ISABEL | 3 | 3 | 0 | 0 | 0 | cubierto |
| Miércoles | 11:00 | Sin asignar | 28 | 0 | 7 | 17 | 4 | sin operadora |
| Miércoles | 16:30 | NAKARI | 5 | 1 | 4 | 0 | 0 | falla: supervisor |
| Jueves | 11:00 | Sin asignar | 50 | 0 | 4 | 33 | 13 | sin operadora |
| Jueves | 16:30 | NAKARI | 22 | 12 | 5 | 4 | 1 | falla: supervisor |
| Viernes | 11:00 | NAKARI | 21 | 7 | 0 | 14 | 0 | cubierto (por ISABEL) |
| Viernes | 16:30 | ISABEL | 10 | 5 | 4 | 1 | 0 | falla: supervisor |
| Sábado | 11:00 | ISABEL | 31 | 17 | 14 | 0 | 0 | falla: supervisor |
| Sábado | 16:30 | NAKARI | 11 | 6 | 0 | 4 | 1 | cubierto |
| Domingo | 11:00 | NAKARI | 22 | 11 | 3 | 4 | 4 | falla: supervisor |

**Fuera de horario (10:00 PM – 11:00 AM):** los mensajes de esa franja no se asignan a ISABEL ni a NAKARI; son responsabilidad del supervisor.

**Franjas sin operadora:** 3 mensajes el martes 11:00, 28 el miércoles 11:00 y 50 el jueves 11:00. Son responsabilidad del supervisor: debía asignar operadora o cubrirlas.

---

## Conclusión

1. **ISABEL cubre mejor sus turnos**: 58,8 % de respuestas propias y 41,2 % de mensajes no atendidos por ella, frente a 45,7 % y 54,3 % de NAKARI.
2. **NAKARI tiene menos fallos de supervisor** (14,8 % vs 39,7 %), pero muchos de sus mensajes los terminó cubriendo ISABEL (26) o quedaron sin respuesta (6).
3. **ISABEL es más rápida** en sus propios turnos: 39 s vs 54 s.
4. El punto más grave sigue siendo la **planificación**: 81 mensajes en franjas sin operadora (martes, miércoles y jueves 11:00) y toda la franja de 10:00 PM a 11:00 AM fuera de horario.

---

## Nota técnica

La página `eficiencia_respuesta_mensajes.php` ya está publicada en:

- https://parseadores1.us.to/eficiencia_respuesta_mensajes.php
- https://ny7.undo.it/eficiencia_respuesta_mensajes.php

Muestra solo los dos turnos, permite editar/confirmar la semana y calcula la eficiencia por fecha.
