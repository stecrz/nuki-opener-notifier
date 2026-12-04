<?php
/**
 * Nuki Door-Opener Push-Notification-Service
 * ==========================================
 * Einziger Einstiegspunkt:
 *   index.php?hook=<geheimer Schlüssel>   Klingel-Meldung von Nuki Web (POST) → Push aufs Handy
 *   index.php?bridge=<geheimer Schlüssel> Klingel-Meldung der Nuki Bridge (POST, http) → Push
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

require APP_DIR . '/app/nuki.php';
require APP_DIR . '/app/auth.php';
require APP_DIR . '/app/docs.php';
require APP_DIR . '/app/update.php';
require APP_DIR . '/app/ui.php';
ui_handle();
