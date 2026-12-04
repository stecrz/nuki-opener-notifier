<?php
/**
 * Nuki Door-Opener Push-Notification-Service
 * ==========================================
 * Einziger Einstiegspunkt:
 *   index.php?hook=<geheimer Schlüssel>   Klingel-Meldung von Nuki Web (POST) → Push aufs Handy
 *   index.php?bridge=<geheimer Schlüssel> Klingel-Meldung der Nuki Bridge (POST, http) → Push
 *   index.php/bridge/<geheimer Schlüssel> dasselbe ohne „?“ (Einstellung unter Weg B)
 *   alles andere                          Weboberfläche (mit Login)
 *
 * Diese Datei und app/ enthalten KEINE Geheimnisse und keinen Nuki-Token.
 * Einstellungen und Schlüssel liegen im Datenordner außerhalb des Web-Ordners
 * (siehe app/core.php und README.md) und bleiben bei Updates erhalten.
 */
declare(strict_types=1);

if (PHP_VERSION_ID < 80100) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'PHP 8.1 oder neuer nötig – in der Verwaltung deines Webspace die PHP-Version umstellen.';
    exit;
}

define('NN_APP', true);
define('APP_DIR', __DIR__);
require APP_DIR . '/app/core.php';
require APP_DIR . '/app/pushover.php';
app_boot();

if (isset($_GET['hook']) && is_string($_GET['hook'])) {
    require APP_DIR . '/app/webhook.php';
    webhook_handle($_GET['hook']);
    exit;
}
if (isset($_GET['bridge']) && is_string($_GET['bridge'])) {
    require APP_DIR . '/app/webhook.php';
    bridge_handle($_GET['bridge']);
    exit;
}
// Bridge-Adresse ohne „?“ (index.php/bridge/<Schlüssel>), falls die Bridge den Teil nach „?“ weglässt
if (preg_match('#/index\.php/bridge/([A-Za-z0-9]{1,100})/?$#', (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), $m)) {
    require APP_DIR . '/app/webhook.php';
    bridge_handle($m[1]);
    exit;
}
// JSON per POST über http ohne Schlüssel: vermutlich die Bridge mit abgeschnittener Adresse → protokollieren
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !is_https() && str_contains(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'json')) {
    require APP_DIR . '/app/webhook.php';
    bridge_keyless();
    exit;
}

require APP_DIR . '/app/nuki.php';
require APP_DIR . '/app/auth.php';
require APP_DIR . '/app/docs.php';
require APP_DIR . '/app/update.php';
require APP_DIR . '/app/ui.php';
ui_handle();
