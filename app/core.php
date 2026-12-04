<?php
/**
 * Kern: Datenordner, Speicher, Einstellungen, HTTP-Hilfen.
 * Wird von index.php geladen – direkt aufgerufen tut diese Datei nichts.
 */
declare(strict_types=1);
defined('NN_APP') || exit;

const NN_VERSION = '2.6.0';
const NN_GUARD = "<?php exit; ?>\n"; // erste Zeile jeder Datendatei: im Browser kommt nichts heraus

// ------------------------------------------------------------------ Datenordner

/**
 * Ordner für Einstellungen, Schlüssel und Protokoll. Er liegt möglichst AUSSERHALB
 * des App-Ordners, damit Updates nichts überschreiben:
 *   1. Umgebungsvariable NOTIFIER_DATA_DIR (optional, z. B. für Tests)
 *   2. <Webspace>/private/nuki-opener-notifier   (neben httpdocs/public_html, nicht im Web)
 *   3. <App-Ordner>/data                         (Notlösung, per .htaccess gesperrt)
 * Ein vorhandener Ordner mit config.php hat immer Vorrang.
 */
function data_dir(): string
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $candidates = data_dir_candidates();
    foreach ($candidates as $c) {
        if (@is_file($c . '/config.php')) {
            return $dir = $c;
        }
    }
    foreach ($candidates as $c) {
        if (prepare_data_dir($c)) {
            return $dir = $c;
        }
    }
    return $dir = '';
}

function data_dir_candidates(): array
{
    $env = getenv('NOTIFIER_DATA_DIR');
    if (is_string($env) && $env !== '') {
        return [rtrim($env, '/')];
    }
    $list = [];
    foreach (webspace_roots() as $root) {
        $list[] = $root . '/private/nuki-opener-notifier';
    }
    $list[] = APP_DIR . '/data';
    return array_values(array_unique($list));
}

/** Mögliche Wurzeln des Webspace (oberhalb aller Web-Ordner), beste zuerst. */
function webspace_roots(): array
{
    $app = (string)realpath(APP_DIR);
    $roots = [];
    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $home = (string)((posix_getpwuid(posix_geteuid()) ?: [])['dir'] ?? '');
        $home = $home !== '' ? (string)@realpath($home) : '';
        if ($home !== '' && $home !== '/' && str_starts_with($app, $home . '/')) {
            $roots[] = $home;
        }
    }
    // sonst: der Ordner, der den Haupt-Web-Ordner enthält (je nach Anbieter httpdocs, public_html, htdocs)
    for ($d = dirname($app); $d !== dirname($d); $d = dirname($d)) {
        foreach (['httpdocs', 'public_html', 'htdocs'] as $web) {
            if (@is_dir($d . '/' . $web)) {
                $roots[] = $d;
                break 2;
            }
        }
    }
    return array_values(array_unique($roots));
}

function prepare_data_dir(string $d): bool
{
    if (!@is_dir($d) && !@mkdir($d, 0700, true)) {
        return false;
    }
    if (!@is_writable($d)) {
        return false;
    }
    if (!is_file($d . '/.htaccess')) {
        @file_put_contents($d . '/.htaccess', "Require all denied\n");
    }
    if (!is_file($d . '/README.txt')) {
        @file_put_contents($d . '/README.txt', DATA_README);
    }
    return true;
}

/** true, wenn der Datenordner innerhalb des Web-Ordners liegt (nur durch .htaccess + PHP-Sperre geschützt). */
function data_dir_in_webroot(): bool
{
    $data = (string)realpath(data_dir());
    $doc = (string)realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $app = (string)realpath(APP_DIR);
    foreach ([$doc, $app] as $web) {
        if ($web !== '' && ($data === $web || str_starts_with($data, $web . '/'))) {
            return true;
        }
    }
    return false;
}

/** Pfad zum Anzeigen: relativ zur Webspace-Wurzel bzw. zum App-Ordner. */
function data_dir_display(): string
{
    $data = (string)realpath(data_dir());
    $app = (string)realpath(APP_DIR);
    if (str_starts_with($data, $app . '/')) {
        return '(App-Ordner)/' . substr($data, strlen($app) + 1);
    }
    foreach (webspace_roots() as $root) {
        if (str_starts_with($data, $root . '/')) {
            return '(Webspace)/' . substr($data, strlen($root) + 1);
        }
    }
    return $data;
}

const DATA_README = <<<'TXT'
Nuki Door-Opener Push-Notification-Service – Datenordner
=========================================================
Hier liegen Einstellungen, Schlüssel und Protokoll. App-Updates ändern diesen Ordner nicht.

config.php       Einstellungen. GEHEIM ist der Block "secrets" (beim Teilen schwärzen).
password.php     Passwort-Hash der Weboberfläche.
                 Passwort vergessen: Datei löschen, Seite neu laden, mit neuem
                 Einrichtungscode ein neues Passwort setzen (Einstellungen bleiben).
setup-code.php   Einrichtungscode – nur bis zur Einrichtung vorhanden.
events.php       Protokoll der Klingel-Meldungen (enthält keine Schlüssel).
state.php        Entprell- und Signaturstatus.
login-guard.php  Sperre nach falschen Passwörtern.
sounds.php       Zwischenspeicher der Pushover-Töne.
update.php       Stand des letzten Updates per Klick.
nuki-check.php   Letzte Prüfung bei Nuki (Geräte-Namen, Opener-Protokoll, Push-Ziele).
backup.zip       App-Version vor dem letzten Update (nur Programmcode, keine Daten).

Alle .php-Dateien beginnen mit "<?php exit; ?>" und geben im Browser nichts preis.
Komplett zurücksetzen: vorher in der Weboberfläche den Nuki-Webhook entfernen
und an der Nuki Bridge den Callback, dann diesen Ordner löschen.

TXT;

// ------------------------------------------------------------------ Speicher

function store_file(string $name): string
{
    return data_dir() . '/' . $name . '.php';
}

function store_encode(array $data, string $comment = ''): string
{
    $head = NN_GUARD;
    if ($comment !== '') {
        foreach (explode("\n", $comment) as $line) {
            $head .= rtrim('# ' . $line) . "\n";
        }
    }
    return $head . json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

function store_decode(string $raw): ?array
{
    $p = strpos($raw, "\n{");
    if ($p === false) {
        return null;
    }
    $data = json_decode(substr($raw, $p + 1), true);
    return is_array($data) ? $data : null;
}

function store_read(string $name): ?array
{
    $raw = @file_get_contents(store_file($name));
    return $raw === false ? null : store_decode($raw);
}

/** Schreibt atomar (temporäre Datei + Umbenennen), Rechte 0600. */
function store_write(string $name, array $data, string $comment = ''): bool
{
    $file = store_file($name);
    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, store_encode($data, $comment), LOCK_EX) === false) {
        return false;
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Lesen-Ändern-Schreiben unter Dateisperre (für gleichzeitige Aufrufe).
 * $fn bekommt die Daten als Referenz und darf einen Wert zurückgeben.
 */
function store_update(string $name, callable $fn)
{
    $fh = @fopen(store_file($name), 'c+');
    if ($fh === false) {
        return null;
    }
    flock($fh, LOCK_EX);
    $data = store_decode((string)stream_get_contents($fh)) ?? [];
    $result = $fn($data);
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, store_encode($data));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    return $result;
}

function store_delete(string $name): void
{
    @unlink(store_file($name));
}

// ------------------------------------------------------------------ Protokoll

function log_event(array $entry): void
{
    $file = store_file('events');
    clearstatcache(true, $file);
    if (is_file($file) && filesize($file) > 1024 * 1024) {
        @rename($file, store_file('events-old'));
    }
    $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    if (!is_file($file)) {
        $line = NN_GUARD . $line;
    }
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

/** Letzte Einträge, neueste zuerst. */
function read_events(int $n = 30): array
{
    $lines = @file(store_file('events'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $out = [];
    for ($i = count($lines) - 1; $i >= 0 && count($out) < $n; $i--) {
        if (($lines[$i][0] ?? '') === '{') {
            $e = json_decode($lines[$i], true);
            if (is_array($e)) {
                $out[] = $e;
            }
        }
    }
    return $out;
}

// ------------------------------------------------------------------ Einstellungen

function config_defaults(): array
{
    return [
        // GEHEIM – erzeugt bzw. eingetragen über die Weboberfläche
        'secrets' => [
            'webhook_key'    => '', // Teil der Webhook-Adresse (40 Hex-Zeichen)
            'bridge_key'     => '', // Teil der Bridge-Adresse (40 Hex-Zeichen)
            'nuki_secret'    => '', // Signatur-Secret für Nuki (40 Hex-Zeichen)
            'session_key'    => '', // signiert Login-Cookies (64 Hex-Zeichen)
            'pushover_user'  => '', // Pushover User Key (30 Zeichen)
            'pushover_token' => '', // Pushover App Token (30 Zeichen)
        ],
        'settings' => [
            'enabled'              => true,
            'title'                => 'Haustür',
            'message'              => '🔔 Es klingelt – {zeit}',
            'pushover_sound'       => 'bike',  // dezente Fahrradklingel, klingt anders als die iOS-Töne
            'pushover_priority'    => 0,       // -1 leise, 0 normal, 1 hoch, 2 Notfall
            'pushover_ttl_minutes' => 10,      // nicht zugestellte Pushes verfallen danach
            'debounce_seconds'     => 15,      // weiteres Klingeln in dieser Zeit → kein neuer Push
            'signature_mode'       => 'auto',  // auto | on | off (siehe README)
            'timezone'             => 'Europe/Berlin',
        ],
        'nuki' => [
            'opener_id'       => 0,
            'opener_name'     => '',
            'notification_id' => '',
            'registered_at'   => '',
            'events'          => [], // bei Nuki angemeldete Ereignisse, z. B. ["ring","open"]
        ],
        'bridge' => [
            'ip'           => '',   // IP der Nuki Bridge im Heimnetz (nur für die Links in der Anleitung)
            'port'         => 8080, // Port der HTTP-API der Bridge
            'path_style'   => false, // true: Adresse index.php/bridge/<Schlüssel> statt index.php?bridge=<Schlüssel>
            'push_on_open' => true, // im Dauermodus auch „Opener öffnet“ als Klingeln werten
        ],
    ];
}

const CONFIG_COMMENT = <<<'TXT'
Nuki Door-Opener Push-Notification-Service – Einstellungen
Wird von der Weboberfläche geschrieben. Von Hand nur ändern, wenn nötig (gültiges JSON).
==== GEHEIM: der komplette Block "secrets" – beim Teilen schwärzen ====
"settings", "nuki" und "bridge" sind unkritisch.
TXT;

function config(bool $reload = false): array
{
    static $cfg = null;
    if ($cfg === null || $reload) {
        $stored = data_dir() !== '' ? (store_read('config') ?? []) : [];
        $cfg = config_defaults();
        foreach ($cfg as $section => $values) {
            if (isset($stored[$section]) && is_array($stored[$section])) {
                $cfg[$section] = array_replace($values, $stored[$section]);
            }
        }
    }
    return $cfg;
}

function config_save(array $cfg): bool
{
    $ok = store_write('config', $cfg, CONFIG_COMMENT);
    config(true);
    return $ok;
}

function app_boot(): void
{
    $tz = (string)config()['settings']['timezone'];
    if (!in_array($tz, timezone_identifiers_list(), true)) {
        $tz = 'Europe/Berlin';
    }
    date_default_timezone_set($tz);
}

// ------------------------------------------------------------------ HTTP

function respond(int $code, string $body, string $type = 'text/plain; charset=utf-8'): void
{
    http_response_code($code);
    header('Content-Type: ' . $type);
    header('Content-Length: ' . strlen($body));
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    echo $body;
}

/** @return array{code:int, body:string, error:string, ms:int} */
function http_request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 8): array
{
    $t = microtime(true);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(4, $timeout),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_HTTPHEADER     => $headers,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = $resp === false ? curl_error($ch) : '';
        unset($ch);
    } else {
        $ctx = stream_context_create(['http' => [
            'method'          => $method,
            'header'          => implode("\r\n", $headers),
            'content'         => $body ?? '',
            'timeout'         => $timeout,
            'ignore_errors'   => true,
            'follow_location' => 0, // wie cURL: Weiterleitungen nicht folgen
        ]]);
        $resp = @file_get_contents($url, false, $ctx);
        $rh = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        $code = isset($rh[0]) && preg_match('/\s(\d{3})(\s|$)/', $rh[0], $m) ? (int)$m[1] : 0;
        $err = $resp === false ? 'Verbindung fehlgeschlagen' : '';
    }
    return [
        'code'  => $code,
        'body'  => is_string($resp) ? $resp : '',
        'error' => $err,
        'ms'    => (int)round((microtime(true) - $t) * 1000),
    ];
}

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443'
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function is_localhost(): bool
{
    $host = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
}

/** Basis-URL der App mit abschließendem "/", z. B. https://klingel.example.de/ */
function app_base_url(): string
{
    $host = (string)preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
    return (is_https() ? 'https' : 'http') . '://' . $host . rtrim($dir, '/') . '/';
}

function webhook_url(string $key): string
{
    return app_base_url() . 'index.php?hook=' . $key;
}

/** Adresse für den Callback der Nuki Bridge – immer http, https kann die Bridge nicht. */
function bridge_url(string $key, ?bool $pathStyle = null): string
{
    $pathStyle ??= !empty(config()['bridge']['path_style']);
    return 'http://' . substr(app_base_url(), strpos(app_base_url(), '://') + 3) . 'index.php' . ($pathStyle ? '/bridge/' : '?bridge=') . $key;
}

// ------------------------------------------------------------------ Sonstiges

function random_hex(int $bytes): string
{
    return bin2hex(random_bytes($bytes));
}

function iso(float $t): string
{
    $dt = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $t));
    return $dt->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d\TH:i:s.vP');
}

function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
