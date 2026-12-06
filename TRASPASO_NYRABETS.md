# TRASPASO — NYRA Bets watcher y comparación con el sistema

Documento de traspaso para abrir una sesión nueva de OpenCode en `E:\laragon\www\1parseadores1`
y continuar sin perder contexto.

Última actualización: 2026-11-29 (HST).

---

## 1. Qué se construyó

`includes/nyrabets.php` — watcher de NYRA Bets que:

- Consulta `ListRaces.ashx` del IAPI de NYRA cada 7 s (daemon systemd).
- Registra los **cierres** (paso de FUTURE/DEFERRED a RUNNING/FINISHED/RESULT_CONFIRMED/CLOSED).
- Guarda los últimos **1000** cierres en `cierres.json`.
- Compara cada cierre con la tabla `carrera` del sistema (hora de cierre en BD, estado, cerrador, Δ).
- Guarda un **registro diario** de hipódromos del sistema que NYRA no traía ese día.
- Se pausa solo cuando no hay carreras abiertas (anti-abuso).
- Página con **3 pestañas** y actualización por AJAX (sin recargar).

## 2. Dónde corre

| Cosa | Valor |
|---|---|
| Servidor | `139.144.233.235:52457` (usuario `root`, AlmaLinux 8.10, PHP 8.3) |
| Llave SSH | `%USERPROFILE%\.ssh\id_ed25519` |
| Archivo | `/home/parsea1/public_html/includes/nyrabets.php` |
| Datos | `/home/parsea1/ww_data/nyrabets/` |
| Servicio | `nyrabets-watch.service` (systemd, `User=parsea1`, `Restart=always`) |
| URL | https://parseadores1.us.to/includes/nyrabets.php |
| Local | `E:\laragon\www\1parseadores1\includes\nyrabets.php` |

### Operación

```bash
systemctl status nyrabets-watch
systemctl restart nyrabets-watch
journalctl -u nyrabets-watch -f
su -s /bin/bash parsea1 -c 'php /home/parsea1/public_html/includes/nyrabets.php --status'
su -s /bin/bash parsea1 -c 'php /home/parsea1/public_html/includes/nyrabets.php --once'
```

### Despliegue (desde PowerShell)

```powershell
$k="$env:USERPROFILE\.ssh\id_ed25519"
scp -i $k -P 52457 -o BatchMode=yes 'E:\laragon\www\1parseadores1\includes\nyrabets.php' root@139.144.233.235:/home/parsea1/public_html/includes/nyrabets.php
```

Ojo: PowerShell rompe las comillas anidadas en comandos SSH. Para scripts remotos, escribir el `.sh`
local, enviarlo por `scp` y ejecutarlo con `bash /tmp/x.sh` (nunca `ssh "…php -r '…'…"`).

## 3. API de NYRA (descubierta)

```
POST https://brk0201-iapi-webservice.nyrabets.com/ListRaces.ashx
Content-Type: application/x-www-form-urlencoded
request={"header":{"fragmentLanguage":"Javascript","clientIdentifier":"nyra.next.browser.1.4.0","version":2,"fragmentVersion":""},"cohort":"A--","wageringCohort":"NBI"}
```

Estados `raceStatus`: 1 FUTURE, 2 DEFERRED, 3 RUNNING, 4 FINISHED, 5 RESULT_CONFIRMED,
6 ABANDONED, 7 CLOSED. La página marca cierre con 3/4/5/7.

Otros endpoints:
- `ListPools.ashx` con `{"header":…,"raceIds":[ids]}` → pools con `poolStatus` (1 abierta, 2 cerrada).
  **Los pools desaparecen al cerrar: no hay marca de hora.**
- `ListCards.ashx` → cards.
- `RequestQueueToken` + `GetRaces.ashx` requieren sesión/queue; no se usan.

## 4. BD del sistema

```
Host 172.233.161.9 · base apuestas · user externo95
Credenciales en Connections/conexionbanca.php (se reutiliza con include)
```

Tabla `carrera` (americana; `carrera_hnac` es solo nacionales):

| Campo | Uso |
|---|---|
| `fec_carrera` | DATE, HST |
| `hor_carrera` | TIME, HST (se sobrescribe con la hora real de cierre) |
| `num_carrera` | número |
| `nom_hipodromo` | MAYÚSCULAS (MEADOWLANDS, DEL MAR…) |
| `est_carrera` / `est_cierre` | 0/1 = CERRADA (AUT/MAN); 1/2 = PRE-CERRADA; 1/3 = ABIERTA |
| `CERRADOX` / `ABIERTOX` | quién cerró / abrió (`offtrack`, `WATCHANDWAGER`) |

Comparación: Δ = hora BD − hora NYRA. Negativo = el sistema cerró antes; positivo = después.
Tolerancia ±30 s (`NYRA_DB_TOLERANCE`).

## 5. Hallazgos importantes

- Relojes alineados al segundo (servidor = Google = BD).
- El sistema cierra en el **post programado** (−10 s a +20 s).
- NYRA cierra en la **salida real**, 40–100 s después del post (mediana ~50 s).
  Por eso casi todas las filas dan «después»: no es un error, son dos eventos distintos.
- NYRA cierra apuestas cuando arranca la carrera; `ListPools` no expone hora de cierre.
- Alias de hipódromos verificados por hora de salida: `SARATOGA CARRETAS`↔`Saratoga Harness`,
  `WOODBINE HARNESS`↔`Woodbine Mohawk`, `WOODBINE`↔`Woodbine TBred`.
- Hoy el sistema tuvo 268 carreras y 10 sin NYRA (AUSTRALIA A - FLEMINGTON, con horas raras 03:39–03:43).

## 6. Estructura de la página

- Pestañas: **Carreras US** (ventana −2 h/+12 h), **Últimos 1000 cierres**, **Sistema sin NYRA**
  (faltantes de hoy + registro diario).
- Actualización AJAX: `?solo=json` (tarjetas/contadores) y `?solo=us|cierres|faltantes`
  (fragmento del panel). Cierres con `&v=<md5>` → 204 si no cambió.
- La pestaña activa vive en el hash (`#us`, `#cierres`, `#faltantes`).
- En pausa: `refresh_ms=30000`, aviso «Watcher en pausa hasta…», punto gris.

## 7. Archivos de datos

| Archivo | Contenido |
|---|---|
| `cierres.json` | últimos 1000 cierres con `db_*` |
| `snapshot.json` | última foto del feed + `db_today` |
| `registro_diario.json` | una entrada por fecha: hipódromos ausentes en NYRA |
| `estado_watcher.json` | `paused`, `resume_hst`, `motivo` |
| `watch.log` | bitácora |

## 8. Reglas del proyecto (importantes)

- PHP 8.3 estricto; validar APIs con `context7` antes de escribir.
- Respaldos en la misma carpeta con `_AAAAMMDD-HHMM_respaldo.php.bak` antes de sobrescribir.
- No borrar archivos: comentar o renombrar para deshabilitar.
- No editar `crond` sin autorización expresa.
- Panel de cerradores: https://ny7.undo.it/admin/alertas_lista.php

## 9. Pendientes / decisiones abiertas

1. **TwinSpires BRIS BatchAPI vía proxy Decodo**: es la mejor fuente de MTP real
   (`/Tote/OddsMtpPost`), pero `twinspires.com` responde 403 por IP desde el servidor.
   Falta probarlo a través del proxy y, si responde, integrarlo como cuarto cerrador.
2. **NYRA**: dejar como confirmación, no como cerrador (llega ~45 s tarde por diseño).
3. **W&W por VPN**: Cloudflare bloquea la IP de Proton; W&W sigue en proxy Decodo.
4. Sintonía fina W&W pendiente de aprobación (`mtp.max_age`, cadencia, prune de `proxy_use`).

## 10. Respaldos existentes

`includes/nyrabets_*_respaldo.php.bak` (1443, 1444, 1448, 1529, 1530, 1535, 1536, 1538, 1542, 1547, 1553).
