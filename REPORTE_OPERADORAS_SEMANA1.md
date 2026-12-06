# Reporte de eficiencia — Operadoras de Soporte

**Semana 1:** lunes 23/11/2026 → domingo 29/11/2026 (hora Venezuela)
**Semana 2 (referencia):** lunes 30/11/2026 → domingo 06/12/2026
**Fuente:** tabla `chat2` del sistema de apuestas (mensajes de taquillas y respuestas de Soporte).
**Generado:** 06/12/2026

---

## 1. Metodología

- Los mensajes se guardan en **HST**; se convirtieron a **VET (UTC−4)** sumando 6 horas.
- Turnos usados (hora Venezuela):
  - **11:00 → 16:30**
  - **16:30 → 22:00**
  - **22:00 → 11:00 del día siguiente**
- La operadora asignada se tomó de las tablas de horario de la semana 1 y 2.
- Una respuesta válida es el **primer mensaje de Soporte posterior** en la misma conversación (`id_taquilla`).
- Operadora que respondió: `nom_sup` (`ISAB` → ISABEL, `nakari` → NAKARI). Supervisores y otros quedan como “otro”.
- **Turnos sin asignar:** franjas de la tabla sin operadora. Se miden aparte porque no se pueden atribuir a ninguna.

> Supuesto: la primera tabla corresponde a la semana del 23–29/11 y la segunda a la del 30/11–06/12. Si la “semana 1” es otra, el análisis se recalcula con las mismas reglas.

---

## 2. Resultado principal — Semana 1

| Operadora asignada | Mensajes | Respondidos | % resp. | Respondidos por ella | % de ella | Mediana | ≤ 5 min | Sin respuesta |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| **ISABEL** | 68 | 68 | **100,0 %** | 40 | **58,8 %** | **41 s** | 98,5 % | **0** |
| **NAKARI** | 99 | 93 | 93,9 % | 37 | 37,4 % | 62 s | 98,9 % | 6 |
| **Sin asignar** | 128 | 105 | 82,0 % | — | — | 53 s | 85,3 % | 23 |

### Lectura

- **ISABEL fue la más eficiente** en la semana 1:
  - Respondió el **100 %** de los mensajes que llegaron en sus turnos.
  - Mediana de respuesta: **41 segundos**.
  - Atendió personalmente el **58,8 %** de los mensajes de sus turnos.
- **NAKARI** tuvo **más carga** (99 mensajes, +46 % que ISABEL), pero:
  - Respondió el **93,9 %**; quedaron **6 mensajes sin respuesta**.
  - Mediana de **62 segundos** (21 s más lenta que ISABEL).
  - Solo atendió personalmente el **37,4 %** de los mensajes de sus turnos: la mayor parte la cubrió la otra operadora o un supervisor.

---

## 3. Carga por día y turno (Semana 1)

| Día | Turno | Asignada | Mensajes |
|---|---|---|---:|
| Lunes | 16:30 | ISABEL | 24 |
| Martes | 11:00 | Sin asignar | 3 |
| Martes | 16:30 | ISABEL | 3 |
| Miércoles | 11:00 | Sin asignar | 28 |
| Miércoles | 16:30 | NAKARI | 5 |
| Miércoles | 22:00 | Sin asignar | 1 |
| Jueves | 11:00 | Sin asignar | **50** |
| Jueves | 16:30 | NAKARI | 22 |
| Jueves | 22:00 | Sin asignar | 1 |
| Viernes | 11:00 | NAKARI | 21 |
| Viernes | 16:30 | ISABEL | 10 |
| Sábado | 11:00 | ISABEL | 31 |
| Sábado | 16:30 | NAKARI | 11 |
| Sábado | 22:00 | Sin asignar | 3 |
| Domingo | 11:00 | NAKARI | 22 |
| Domingo | 16:30 | Sin asignar | **42** |
| Domingo | 22:00 | NAKARI | 18 |

**Hallazgo:** 128 mensajes (30 % de la semana) llegaron en franjas **sin operadora asignada**, sobre todo jueves 11:00 (50), domingo 16:30 (42) y miércoles 11:00 (28). Esos mensajes se respondieron en un 82 %, pero no se pueden atribuir a ISABEL ni a NAKARI.

### Quién respondió realmente (Semana 1)

| Operador (`nom_sup`) | Respuestas |
|---|---:|
| ISAB (ISABEL) | 121 |
| SUPERVISOR | 96 |
| nakari (NAKARI) | 79 |

El **SUPERVISOR** cubrió 96 respuestas, casi tantas como NAKARI. Eso explica por qué el porcentaje “de ella” de NAKARI es bajo: buena parte de sus turnos la cubrió el supervisor o ISABEL.

---

## 4. Semana 2 (referencia)

| Operadora asignada | Mensajes | Respondidos | % resp. | Por ella | % de ella | Mediana | ≤ 5 min | Sin respuesta |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| ISABEL | 41 | 40 | 97,6 % | 29 | 70,7 % | 98 s | 95,0 % | 1 |
| NAKARI | 22 | 20 | 90,9 % | 14 | 63,6 % | 85 s | 100 % | 2 |
| Sin asignar | 29 | 29 | 100 % | — | — | 73 s | 93,1 % | 0 |

En la semana 2 la carga fue mucho menor y **NAKARI mejoró su participación** (63,6 % de sus turnos, frente a 37,4 % en la semana 1), aunque ISABEL mantuvo mejor porcentaje de atención propia.

---

## 5. Conclusión

1. **ISABEL fue la operadora más eficiente de la semana 1**: 100 % de respuesta, 0 mensajes sin atender y la mejor mediana (41 s).
2. **NAKARI** absorbió más volumen, pero fue más lenta (62 s), dejó 6 mensajes sin respuesta y dependió más de la otra operadora en sus propios turnos.
3. El principal problema no es solo la operadora: **el 30 % de los mensajes cayeron en turnos sin asignar**, especialmente jueves 11:00 y domingo 16:30. Eso diluye la eficiencia del equipo y hace que las respuestas se crucen entre operadoras.
4. Recomendación operativa: cubrir las franjas sin asignar (jueves 11:00, domingo 16:30, miércoles 11:00) antes de evaluar solo a las operadoras.

---

## 6. Nota técnica

La lógica de respuestas automáticas (`chat_auto`) está implementada y corriendo en **parseadores 1**:

- `includes/chat_auto.php` — motor (código, agradecimiento, propiedad, reglas de taquilla, Telegram).
- `includes/chat_auto_panel.php` — panel de control con token.
- `chat-auto.service` — daemon cada 5 s.

Usa la base de datos del servidor principal, por lo que la lógica ya opera sobre los datos reales. Para publicar el mismo panel/servicio *dentro* del servidor principal (ny7) falta acceso al servidor; no está disponible desde esta sesión.
