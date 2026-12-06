# PROJECT_ARCHITECTURE.md

## Descripción General
Este proyecto es una aplicación Web basada en PHP para la gestión de apuestas hípicas y loterías. Utiliza Laragon como entorno de desarrollo local.

## Tecnologías Utilizadas
- **Backend**: PHP 8.x
- **Base de Datos**: MySQL (Conexión remota detectada en `Connections/conexionbanca.php`)
- **Frontend**: HTML, CSS (Bootstrap 4/5), JavaScript (jQuery, SpryAssets)
- **Servidor**: Apache/Nginx (Laragon)

## Estructura de Directorios Principal
- `admin/`: Módulo de administración.
- `agente/`: Módulo para agentes.
- `distri/`: Módulo para distribuidores.
- `includes/`: Lógica central, funciones y librerías.
- `Connections/`: Configuraciones de conexión a base de datos.
- `ventas/`: Módulos de venta y taquilla.
- `parseadores_ia/`: Scripts relacionados con el procesamiento de datos externos e IA.

## Flujo de Datos
El orquestador `parseadores_ia/web_scraping_inh.php` crea de forma automatizada carreras nuevas e inscritos en la base de datos, concilia y muta directamente los estados en la tabla `inscritos`, delega el reintegro e invalidación de apuestas al motor de tickets (`includes/procesar_ticket_retirados_hnac.php` y `includes/procesar_ticket_reintegraret_hnac.php`) en tiempo real, e intercepta la transición de estados de carreras para automatizar localmente el cierre de las mismas mutando la tabla `carrera_hnac` y registrando el evento en la tabla `bitacora`. También evalúa la consistencia de arranque ante estados cerrados preexistentes en la red, previene bucles infinitos de procesamiento de retirados, e intercepta el arribo de ganadores y dividendos para realizar la pre-carga atómica activa de resultados simples en `resultados_oficiales_hnac` y forzar el estatus de revisión humana `est_confirmacion_hnac = 2` en caliente. Adicionalmente, cuenta con una rutina de apagado automático diferido: si transcurren 10 minutos continuos sin detectarse carreras programadas para el día en curso, despacha la notificación oficial `"No hay Carreras Hoy Procedo a Cerrar."` y finaliza su ejecución de manera limpia (liberando el puntero del proceso hijo de Node.js mediante `pclose`).

## Protocolo de Zona Horaria y Canal Privado de Nombres (2026-05-23)
- **Zona Horaria:** La conversión de hora de Venezuela (VET, UTC-4) a Hawaii (HST, UTC-10) se realiza mediante la constante aritmética neta `-21300` segundos sobre el timestamp Unix base construido con la string completa `"YYYY-MM-DD HH:MM:SS"`, garantizando invarianza absoluta al `date.timezone` del OS anfitrión (Windows Laragon / Linux VPS AlmaLinux / PHP 5.6-8.3). El margen administrativo de +5 minutos está incluido en la constante unificada (`-21600 + 300 = -21300`).
- **Canal Privado de Nombres (`#`):** El bot `parseadores_ia/bot/inh_bot.js` serializa los nombres reales de los caballos (`horseNode.name`) en formato `num:NOMBRE` unidos por `_`, concatenados al final del campo `raceDatePrefixed` mediante el delimitador `#`. El orquestador PHP separa el bloque con `explode('#', $raceItem, 2)` antes del parseo de campos escalares, hidrata el array asociativo `$mapaNombresCaballos[]` y lo utiliza en el `for` de inserciones masivas en `inscritos`, con fallback a `"SIN ASIGNAR"`. La validación `count($fields) === 8` se preserva íntegra.
- **Opacidad Visual CLI:** La traza de monitoreo (`echo "[g:i s]..."`) aplica `preg_replace('/#[^.]+/u', '', $racesBlock)` sobre una copia `$racesBlockVisible` antes de emitir a stdout, manteniendo `$racesBlock` original intacta en memoria. Los nombres de competidores permanecen invisibles en la consola de Linux pero se persisten correctamente en MariaDB 10.
- **Alertas Telegram de Apertura:** Al consolidarse la creación física de una carrera en MariaDB (`$estadoBD == 0`), se despacha `despacharAlertaTelegram()` tras el cierre del `for` de inscritos. Disparo único por carrera, protegido por la flag `verificada_en_bd` de la caché volátil multidimensional.

## Módulo de Alertas y Trazabilidad
Se cuenta con un sistema de auditoría y monitoreo sobre las alertas de sincronización (`includes/watchandwager_creador.php` y `includes/mtp_betbird.php`). Toda invocación (Llamado - Tipo 0) o corrida exitosa tras superar los filtros de reposo (Ejecución Efectiva - Tipo 1) es registrada en la tabla `alertas_registros` indicando la IP física del servidor mediante una rutina multi-entorno robusta. El panel administrativo (`admin/alertas_lista.php` y `admin/alertas_edit.php`) ha sido reintegrado visualmente al estilo clásico naranja/gris de la suite administrativa del software, manteniendo la compatibilidad nativa y utilizando un visor modal asíncrono para el historial de ejecuciones (`admin/alertas_historial_ajax.php`) desacoplado de las librerías JS de Bootstrap mediante estilos CSS modernos y un controlador nativo en JS puro (XMLHttpRequest y funciones inline de apertura/cierre), previniendo cualquier conflicto con versiones antiguas de jQuery. Adicionalmente, el panel muestra el tiempo transcurrido desde el último llamado y la última ejecución efectiva de cada alerta mediante subconsultas SQL atómicas, y la función `chequearEnvio()` incluye un temporizador de desbloqueo de 5 segundos para evitar bloqueos del formulario. Con salvaguardas defensivas en la cabecera `includes/cabeceraadmin.php` para evitar ReferenceErrors del objeto global `alertify` en los ciclos de reloj del sistema. Toda visualización de marcas de tiempo en el listado y modal de historial se desfasa en +6 horas para homologar las horas de Hawaii (HST) al huso horario de Venezuela (VET), y el listado se ordena por fecha de última ejecución de forma descendente (`ultima_ejecucion DESC`) para priorizar visualmente las alertas ejecutadas más recientemente, habiendo sido eliminados los botones interactivos de "INICIAR" / "PAUSAR" para resguardar la consistencia y simplificar las acciones directas de la tabla.
