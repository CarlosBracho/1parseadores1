# Eficiencia real por turno — ISABEL vs NAKARI

**Semana 1:** lunes 23/11/2026 → domingo 29/11/2026 (hora Venezuela)
**Semana 2 (referencia):** lunes 30/11/2026 → domingo 06/12/2026
**Fuente:** `chat2` (mensajes de taquillas y respuestas de Soporte).
**Reporte visual:** `REPORTE_EFICIENCIA_TURNOS.html`

---

## Regla aplicada

- Si en el turno asignado a una operadora **respondió el SUPERVISOR**, se cuenta como **falla de esa operadora**.
- Si respondió la **otra operadora**, también es un mensaje que la asignada no atendió (cobertura cruzada).
- Si no hubo respuesta, es un mensaje perdido.
- **No atendido por ella** = supervisor + otra operadora + sin respuesta.

---

## Semana 1 — Cumplimiento en turnos asignados

| Operadora | Mensajes en sus turnos | Respondió ella | % propia | Supervisor (falla) | % falla sup. | Otra operadora | Sin resp. | No atendido | % no atendido | Mediana propia |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| **ISABEL** | 68 | 40 | **58,8 %** | 27 | **39,7 %** | 1 | 0 | 28 | **41,2 %** | **39 s** |
| **NAKARI** | 99 | 37 | 37,4 % | 30 | 30,3 % | 26 | 6 | 62 | 62,6 % | 54 s |

### Lectura

- **Por fallos de supervisor:** NAKARI tiene menos proporción (30,3 % vs 39,7 %).
- **Por cobertura total:** ISABEL es claramente mejor (41,2 % no atendido vs 62,6 % de NAKARI).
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
| Miércoles | 22:00 | Sin asignar | 1 | 0 | 1 | 0 | 0 | sin operadora |
| Jueves | 11:00 | Sin asignar | 50 | 0 | 4 | 33 | 13 | sin operadora |
| Jueves | 16:30 | NAKARI | 22 | 12 | 5 | 4 | 1 | falla: supervisor |
| Jueves | 22:00 | Sin asignar | 1 | 0 | 1 | 0 | 0 | sin operadora |
| Viernes | 11:00 | NAKARI | 21 | 7 | 0 | 14 | 0 | cubierto (por ISABEL) |
| Viernes | 16:30 | ISABEL | 10 | 5 | 4 | 1 | 0 | falla: supervisor |
| Sábado | 11:00 | ISABEL | 31 | 17 | 14 | 0 | 0 | falla: supervisor |
| Sábado | 16:30 | NAKARI | 11 | 6 | 0 | 4 | 1 | cubierto |
| Sábado | 22:00 | Sin asignar | 3 | 0 | 3 | 0 | 0 | sin operadora |
| Domingo | 11:00 | NAKARI | 22 | 11 | 3 | 4 | 4 | falla: supervisor |
| Domingo | 16:30 | Sin asignar | 42 | 0 | 6 | 30 | 6 | sin operadora |
| Domingo | 22:00 | NAKARI | 18 | 0 | 18 | 0 | 0 | falla: supervisor |

**Franjas sin operadora — responsabilidad del supervisor:** 128 mensajes (30 % de la semana), sobre todo jueves 11:00 (50), domingo 16:30 (42) y miércoles 11:00 (28). El supervisor debía asignar operadora o cubrirlas, pero **solo cubrió 22 de 128 (17,2 %)**. Las operadoras cubrieron 83 fuera de su turno (64,8 %) y 23 quedaron sin respuesta (18 %). De las 79 respuestas totales del supervisor, **57 fueron fallas en turnos de operadoras y 22 cobertura de franjas sin asignar**.

---

## Conclusión

1. **ISABEL cubre mejor sus turnos**: 58,8 % de respuestas propias y 41,2 % de mensajes no atendidos por ella, frente a 37,4 % y 62,6 % de NAKARI.
2. **NAKARI tiene menos fallos de supervisor** (30,3 % vs 39,7 %), pero eso se debe a que muchos de sus mensajes los terminó cubriendo ISABEL (26) o quedaron sin respuesta (6).
3. **ISABEL es más rápida** en sus propios turnos: 39 s vs 54 s.
4. El punto más grave no es la operadora, sino las **franjas sin asignar**: 128 mensajes (30 %) que son **responsabilidad del supervisor**. Solo cubrió 22 de 128 (17,2 %); las operadoras cubrieron 83 fuera de su turno y 23 quedaron sin respuesta.

---

## Nota técnica

La lógica de respuestas automáticas (`chat_auto`) está en **parseadores 1**:

- `includes/chat_auto.php` — motor.
- `includes/chat_auto_panel.php` — panel.
- `chat-auto.service` — daemon.

Usa la base de datos del servidor principal. Para publicar el panel/servicio *dentro* de ny7 (`172.233.161.9`) falta acceso SSH/FTP a ese servidor.
