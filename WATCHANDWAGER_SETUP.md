# WatchAndWager — descarga con huella de Chrome y controles MTP

## Qué se corrigió

Cloudflare devolvía **HTTP 403 "Just a moment..."** a las peticiones hechas con
PHP/cURL (huella TLS de OpenSSL). No era el proxy ni los headers: era la huella
del cliente. La descarga se delega a `bin/watchandwager_fetch.py`, que usa
`curl_cffi` con `impersonate="chrome"` a través del proxy configurado.

Flujo del productor:

```
watchandwager_creador_json.php
        │
        ▼
includes/watchandwager_http.php  (ww_get_json)
        │ 1. caché fresca (15 s)
        │ 2. Python + curl_cffi + proxy
        │ 3. cURL nativo (fallback)
        │ 4. última copia buena (cache_stale)
        ▼
watchandwager_cards.json + watchandwager_cards.meta.json
```

## Archivos

| Archivo | Función |
|---|---|
| `bin/watchandwager_fetch.py` | Descarga con huella Chrome y valida JSON |
| `includes/watchandwager_http.php` | `ww_get_json()`, caché, logs, fallback |
| `includes/watchandwager_config.php` | Configuración base (autodetecta `.venv`) |
| `includes/watchandwager_config.local.php` | **Secretos** (no se sube a git) |
| `watchandwager_creador_json.php` (raíz) | Productor: descarga `/data/cards` y escribe el snapshot |
| `includes/watchandwager_cards_file.php` | Lock, handoff, lectura y frescura del snapshot |
| `includes/admin_mtp_watchandwager_cierre2_proxy.php` | Alerta **123** (cierres) |
| `includes/admin_mtp_watchandwager_hora2_proxy.php` | Alerta **122** (aperturas) |
| `includes/watchandwager_creador.php` | Programación de carreras |
| `includes/watchandwager.php` | Visor legado |
| `alertas_proxy.sql` | Crea las alertas 122 y 123 |

## Windows / Laragon

```powershell
cd E:\laragon\www\1parseadores1
python -m venv .venv
.\.venv\Scripts\python.exe -m pip install --upgrade pip curl_cffi
.\.venv\Scripts\python.exe -c "import curl_cffi; print(curl_cffi.__version__)"
```

Probar el productor:

```powershell
E:\laragon\bin\php\php-8.3.29-nts-Win32-vs16-x64\php.exe watchandwager_creador_json.php
```

Salida esperada:

```
[OK] python HTTP 200 | 179xxx bytes JSON | comprimido gzip | cards=61 | age=0s | ...\watchandwager_cards.json
```

## AlmaLinux 8 / CWP

Rutas confirmadas: docroot `/home/parsea1/public_html`, kernel `el8_10`,
PHP 8.3.36, `proc_open` habilitado, `open_basedir` vacío.

1. Instalar Python 3.11+:

```bash
sudo dnf install -y python3.11 python3.11-pip
```

2. Crear el venv como el usuario del hosting:

```bash
sudo -u parsea1 /usr/bin/python3.11 -m venv /home/parsea1/wwvenv
sudo -u parsea1 /home/parsea1/wwvenv/bin/pip install --upgrade pip curl_cffi
sudo -u parsea1 /home/parsea1/wwvenv/bin/python -c "import curl_cffi; print(curl_cffi.__version__)"
```

3. Enlazar el venv al proyecto:

```bash
ln -s /home/parsea1/wwvenv /home/parsea1/public_html/.venv
```

Alternativa: fijar la ruta en `includes/watchandwager_config.local.php`:

```php
'fetcher' => [
    'python' => '/home/parsea1/wwvenv/bin/python',
],
```

4. Directorio de datos:

```bash
mkdir -p /home/parsea1/ww_data/{cache,logs,tmp}
chown -R parsea1:parsea1 /home/parsea1/ww_data
```

5. Probar:

```bash
sudo -u parsea1 php /home/parsea1/public_html/watchandwager_creador_json.php
curl -sS https://parseadores1.us.to/watchandwager_creador_json.php
```

## Configuración

`includes/watchandwager_config.local.php` (ignorado por git):

```php
return [
    'proxy' => [
        'enabled'  => true,
        'scheme'   => 'http',
        'host'     => 'isp.decodo.com',
        'port'     => 10001,
        'username' => 'user-XXXXXXXX-country-us',
        'password' => 'XXXXXXXX',
    ],
    // 'fetcher' => ['python' => '/home/parsea1/wwvenv/bin/python'],
    // 'refresh_token' => 'token-largo-y-aleatorio',
];
```

Variables de entorno admitidas: `WW_PROXY`, `WW_PROXY_USER`, `WW_PROXY_PASS`,
`WW_PYTHON`, `WW_IMPERSONATE`.

Parámetros relevantes en `includes/watchandwager_config.php`:

```php
'cache' => [
    'ttl'            => 15,  // cards: el productor corre cada 20 s
    'ttl_detail'     => 300,
    'ttl_detail_near'=> 120,
    'ttl_detail_far' => 900,
],
'mtp' => [
    'max_age'       => 20,  // antigüedad máxima aceptada por los controles
    'missing_grace' => 60,  // tolerancia si el snapshot no existe entre ciclos
],
```

### Refresco forzado

``` 
/watchandwager_creador_json.php?force=1&token=EL_TOKEN
```

Requiere `refresh_token` configurado. Sin token, responde 403.

## Regla de ejecución del productor

Antes de descargar, `watchandwager_creador_json.php` consulta la BD y solo
continúa si hay al menos una carrera que cumpla:

- `fec_carrera = hoy`
- `hipodromo.mtp_WatchandWager = 1`
- `simulcast = 0` y `eje_primero = 0`
- `est_carrera = 1`
- `est_cierre IN (1,2)`
- `mtp_control IN (0,1,2,3,4,5,8)`
- `hor_carrera > '00:00:00'`
- `hor_carrera` entre `hora_actual - past_grace` y `hora_actual + close_window`
  (por defecto **-10 min / +10 min**). Las canceladas con horas viejas quedan
  fuera y no disparan al productor.

Si no hay ninguna: responde `[SKIP] ...`, **no descarga y no escribe snapshot**.
La caché de 15 s y el cron de 20 s se mantienen; el script decide si usarlos.

- Las carreras `est_cierre=3` (programadas con `hor_carrera='01:00:00'`) **no**
  disparan al productor. Las abre otro servicio y la hora2 reutiliza el `_usado`
  que deja el cierre.
- El productor escribe `ww_data/state/producer_last_run.json` con
  `skip` / `success` / `error`.
- Si el último estado es `skip` (sin carreras en ventana, menos de 3 min), el
  cierre **no cuenta fallo ni envía Telegram**; solo muestra el aviso.
- Si el estado es `error`, no existe o está viejo, el cierre sí cuenta fallo.
- `?force=1&token=...` ignora la regla y descarga.
- Configuración: `producer.close_window_minutes` (10), `producer.past_grace_minutes`
  (10) y `producer.enabled` (`false` vuelve al comportamiento anterior:
  descargar siempre).
  - `past_grace_minutes=0` deja solo los próximos 10 min, sin tolerancia después
    del cierre; el cierre podría no alcanzar a cerrar una carrera demorada.
  - `close_window_minutes` controla cuántos minutos antes del cierre empieza.
- Diagnóstico: `WW_PRODUCER_DRY_RUN=1` muestra la decisión sin descargar.
- Prueba de ventana: `WW_PRODUCER_WINDOW_MINUTES=1`.
- Simular una hora: `WW_PRODUCER_NOW="2026-11-26 21:55:00"`.

## Controles MTP por snapshot (cierre/apertura)

```
watchandwager_creador_json.php (cron cada 20 s)
   → watchandwager_cards.json + meta (fetched_at)

cierre2_proxy (cada 3 s)
   → renombra a watchandwager_cards_usado.json
   → procesa cierre con los datos en memoria

hora2_proxy (cada 10 s)
   → reclama _usado con un nombre único, lo lee y lo borra
   → procesa apertura
```

- Lock único en `ww_data/locks/watchandwager_cards.lock`.
- El cierre consume el público y deja el `_usado` para la hora.
- La hora reclama con un rename atómico: no puede borrar un archivo nuevo.
- Consumir antes de procesar evita inserts duplicados en `quiencierrayabre`.
- Si el snapshot falta o supera `max_age`, no se tocan carreras.
- Si falta el snapshot entre ciclos, el cierre no cuenta fallo hasta que pasen
  `missing_grace` segundos sin una ejecución buena.
- Los `_proxy` usan `fechaquien` en `quiencierrayabre` (los originales usan la
  columna inexistente `fechaaquien`).

## Alertas y panel

1. Ejecutar `alertas_proxy.sql` (crea 122 y 123).
2. `admin/admin_mtp_carrera_WatchandWager2.php` ya apunta a los `_proxy` y
   refresca la hora cada 10 s.
3. Las alertas **22/23 no se modifican**. Las nuevas son **122/123**.
4. No abras el panel viejo y el nuevo a la vez.

> Los originales, si se invocan, intentarán descargar directo, recibirán 403 de
> Cloudflare y podrán enviar Telegram de fallo. No tocan carreras porque no
> obtienen datos.

### Cron del productor

Cron no acepta segundos; se usan tres entradas por minuto:

```cron
* * * * * php /home/parsea1/public_html/watchandwager_creador_json.php >/dev/null 2>&1
* * * * * sleep 20; php /home/parsea1/public_html/watchandwager_creador_json.php >/dev/null 2>&1
* * * * * sleep 40; php /home/parsea1/public_html/watchandwager_creador_json.php >/dev/null 2>&1
```

El cron sigue cada 20 s; si no hay carreras en la ventana, el script responde
`[SKIP]` y no descarga.

## Telegram del cierre (alerta 123)

- El cierre **ya no** usa la condición de 30 minutos desde `ultima_bien`.
- Envía cuando acumula `telegram.after_failures` fallas consecutivas (por defecto **5**).
- Throttle real: `ww_data/state/cierre_last_telegram` guarda la hora del último
  **intento** de envío; no repite antes de `telegram.throttle_minutes`
  (por defecto **1 minuto**).
- El contador `contadorfallos` se reinicia **solo** si Telegram respondió 2xx.
  Si el envío falla, se registra en el log y se reintenta después del throttle.
- Si el cierre no se ejecuta (panel cerrado y sin cron), no hay aviso.
- La alerta 123 debe existir y estar activa (`alertas_proxy.sql`).
- `cont_fallos_reporte` y `min_para_reportar` de la fila 123 ya **no** los usa el
  cierre; el umbral y el throttle se controlan por configuración.
- `hora2_proxy` (alerta 122) conserva su lógica anterior; no se cambió.

```php
'telegram' => [
    'after_failures'   => 5,
    'throttle_minutes' => 1, // 0 = sin throttle
],
```

## Consumo de proxy (se factura por GB)

La respuesta viaja **comprimida con gzip**; se factura el tamaño comprimido.

| Endpoint | JSON descomprimido | Transferido (gzip) | Ratio |
|---|---:|---:|---:|
| `/data/cards` | 179 KB | **23 KB** | ~7.7x |
| `/cards/{id}?results=true` | 414 KB | **67 KB** | ~6.2x |

Estimación **máxima** (todo el día con carreras cerca del cierre):
- Cards: 23 KB × 3/min × 1440 ≈ **99 MB/día** (~3 GB/mes).
- Detalles: 67 KB × 10 × 96 (cada 15 min) ≈ **64 MB/día** (~1.9 GB/mes).
- Fuera de la ventana de 10 min, el productor no descarga: 0.
- Cerca del post time el detalle sube a 2 min, pero solo para tarjetas activas.

El servidor no soporta `304 Not Modified` (probado con `If-None-Match`), por lo
que no se usa revalidación condicional.

## Seguridad

- Las credenciales del proxy estuvieron en un archivo público y en texto plano:
  **rotar la contraseña de Decodo**.
- No subir `includes/watchandwager_config.local.php` ni `.venv/`.
- El endpoint raíz usa el proxy; si no necesitas refresco público, protégelo con
  `refresh_token` y/o restringe por IP en CWP.
- Los endpoints `_proxy` no tienen guardia de sesión, igual que los originales.

## Nota

El bloqueo de Cloudflare puede ser una restricción deliberada del operador
(geográfica o de acceso automatizado). Verifica que el uso de estos datos cumpla
los términos de WatchAndWager; la alternativa formal es solicitar autorización
o una IP permitida.
