<?php

declare(strict_types=1);

/**
 * Sella 2027 · vista de solo lectura.
 *
 * No ejecuta el scraper. Reutiliza el panel de logros_sella_2027.php
 * (pestañas por deporte, juegos guardados y log de 7 días).
 */

define('SELLA27_PANEL_ONLY', true);

require __DIR__ . '/logros_sella_2027.php';
