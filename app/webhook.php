<?php
/**
 * Empfang der Klingel-Meldung von Nuki:  POST index.php?hook=<webhook_key>
 *
 * Ablauf: Schlüssel in der URL prüfen → ggf. Signatur prüfen → Nuki sofort mit 200
 * antworten → Duplikate/Entprellen → Pushover → Protokoll.
 * Kein Nuki-Token nötig: Nuki schickt die Meldung von selbst (eingerichtet über die Weboberfläche).
 */
declare(strict_types=1);
defined('NN_APP') || exit;

function webhook_handle(string $key): void
{
    $cfg = config();
    $wk = (string)$cfg['secrets']['webhook_key'];
    $method = substr((string)preg_replace('/[^A-Z]/', '', (string)($_SERVER['REQUEST_METHOD'] ?? '')), 0, 10);
    if (data_dir() === '' || strlen($wk) < 32 || !hash_equals($wk, $key)) {
        webhook_log_unknown($key, $method);
        respond(404, 'not found');
        return;
    }
    if ($method !== 'POST') { // z. B. eine Prüfung per GET – bestätigen, aber kein Push
        respond(200, 'ok');
        log_event(['ts' => iso(microtime(true)), 'result' => 'Abruf ohne Meldung', 'method' => $method,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'headers' => request_headers()]);
        return;
    }
    ignore_user_abort(true);
    $received = microtime(true);
    $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
    $headers = request_headers();
    $json = json_decode($raw, true);
    $isTest = is_array($json) && !empty($json['_test']);

    // Signatur: "auto" verlangt sie, sobald Nuki einmal korrekt signiert hat.
    $sig = verify_signature($raw, $headers, (string)$cfg['secrets']['nuki_secret']);
    $mode = (string)$cfg['settings']['signature_mode'];
    $seen = !empty((store_read('state') ?? [])['signature_seen']);
    if (($mode === 'on' || ($mode === 'auto' && $seen)) && $sig !== 'ok') {
        respond(401, 'bad signature');
        log_event(['ts' => iso($received), 'result' => 'abgelehnt (Signatur)', 'sig' => $sig,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'headers' => $headers, 'body' => substr($raw, 0, 2000)]);
        return;
    }

    // Nuki sofort antworten, erst danach Pushover (Nuki wartet nicht auf uns).
    header('Connection: close');
    respond(200, 'ok');
    finish_request();

    $eventTime = find_event_time($json);
    $fingerprint = find_event_id($json) ?? hash('sha256', $raw);
    $isEmpty = trim($raw) === '' || $json === [];
    $debounce = max(0, (int)$cfg['settings']['debounce_seconds']);

    $result = store_update('state', function (array &$st) use ($fingerprint, $debounce, $received, $isEmpty, $isTest, $sig) {
        $st += ['seen' => [], 'last_push' => 0.0, 'signature_seen' => false, 'last_ring' => 0.0];
        if ($isEmpty) {
            return 'leer';
        }
        if (!$isTest && $sig === 'ok' && !$st['signature_seen']) {
            $st['signature_seen'] = true;
            $st['signature_seen_at'] = iso($received);
        }
        if (in_array($fingerprint, (array)$st['seen'], true)) {
            return 'doppelt';
        }
        $st['seen'] = array_slice(array_merge((array)$st['seen'], [$fingerprint]), -100);
        if ($isTest) {
            return 'push'; // Tests werden nicht entprellt und zählen nicht als Klingeln
        }
        $st['last_ring'] = $received;
        if ($received - (float)$st['last_push'] < $debounce) {
            return 'entprellt';
        }
        $st['last_push'] = $received;
        return 'push';
    }) ?? 'push';

    $push = null;
    if ($result === 'push' && $isTest) {
        $result = 'Test empfangen'; // Webhook-Test aus der Oberfläche: kein Push
    } elseif ($result === 'push' && empty($cfg['settings']['enabled'])) {
        $result = 'pausiert';
    } elseif ($result === 'push') {
        $push = pushover_send($cfg, $eventTime ?? $received, $isTest);
        $result = isset($push['skipped']) ? 'Pushover fehlt' : (($push['http'] ?? 0) === 200 ? 'gesendet' : 'Push-Fehler');
    }

    log_event([
        'ts'         => iso($received),
        'result'     => $result,
        'test'       => $isTest,
        'event_time' => $eventTime !== null ? iso($eventTime) : null,
        'delay_s'    => $eventTime !== null ? round($received - $eventTime, 3) : null,
        'event'      => find_event_label($json),
        'sig'        => $sig,
        'push'       => $push,
        'ip'         => $_SERVER['REMOTE_ADDR'] ?? '',
        'headers'    => $headers,
        'body'       => substr($raw, 0, 4000),
    ]);
}

/**
 * Aufruf mit falschem Schlüssel protokollieren (höchstens 20 pro Stunde). Zeigt z. B., dass
 * Nuki noch eine alte Webhook-Adresse benutzt. Vom Schlüssel nur Länge + 4 Zeichen.
 */
function webhook_log_unknown(string $key, string $method): void
{
    if (data_dir() === '') {
        return;
    }
    $now = time();
    $allowed = store_update('state', function (array &$st) use ($now) {
        $hits = array_filter((array)($st['unknown_hook_hits'] ?? []), fn($t) => $t > $now - 3600);
        if (count($hits) >= 20) {
            return false;
        }
        $hits[] = $now;
        $st['unknown_hook_hits'] = array_values($hits);
        return true;
    });
    if ($allowed !== true) {
        return;
    }
    log_event([
        'ts'      => iso(microtime(true)),
        'result'  => 'falsche Adresse',
        'method'  => $method,
        'key'     => strlen($key) . ' Zeichen, beginnt mit „' . substr((string)preg_replace('/[^A-Za-z0-9]/', '', $key), 0, 4) . '“',
        'ip'      => $_SERVER['REMOTE_ADDR'] ?? '',
        'headers' => request_headers(),
        'body'    => (string)file_get_contents('php://input', false, null, 0, 2000),
    ]);
}

function finish_request(): void
{
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
        return;
    }
    if (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
        return;
    }
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
}

/** Anfrage-Header (klein geschrieben), ohne Cookie/Authorization. */
function request_headers(): array
{
    $h = [];
    foreach ($_SERVER as $key => $value) {
        if (str_starts_with((string)$key, 'HTTP_')) {
            $h[strtolower(str_replace('_', '-', substr((string)$key, 5)))] = substr((string)$value, 0, 300);
        }
    }
    if (isset($_SERVER['CONTENT_TYPE'])) {
        $h['content-type'] = (string)$_SERVER['CONTENT_TYPE'];
    }
    unset($h['cookie'], $h['authorization']);
    return $h;
}

/**
 * HMAC-Signatur von Nuki prüfen (X-Nuki-Signature-SHA256, älter: X-Nuki-Signature = SHA1).
 * @return string ok | falsch | fehlt | kein-secret
 */
function verify_signature(string $raw, array $headers, string $secret): string
{
    if ($secret === '') {
        return 'kein-secret';
    }
    $sha256 = $headers['x-nuki-signature-sha256'] ?? null;
    $sha1 = $headers['x-nuki-signature'] ?? null;
    if ($sha256 === null && $sha1 === null) {
        return 'fehlt';
    }
    if ($sha256 !== null && hash_equals(hash_hmac('sha256', $raw, $secret), strtolower(trim($sha256)))) {
        return 'ok';
    }
    if ($sha1 !== null && hash_equals(hash_hmac('sha1', $raw, $secret), strtolower(trim($sha1)))) {
        return 'ok';
    }
    return 'falsch';
}

/** Zeitpunkt des Ereignisses im Nuki-Payload (Format nicht offiziell dokumentiert). */
function find_event_time($json): ?float
{
    if (!is_array($json)) {
        return null;
    }
    foreach (['date', 'timestamp'] as $key) {
        $v = find_key($json, $key);
        if (is_int($v) || is_float($v) || (is_string($v) && preg_match('/^\d{9,13}$/', $v) === 1)) {
            $n = (float)$v;
            return $n > 1e12 ? $n / 1000 : $n; // Epoch in ms oder s
        }
        if (is_string($v) && $v !== '') {
            try {
                return (float)(new DateTimeImmutable($v))->format('U.u');
            } catch (Exception $e) {
                // nächsten Kandidaten probieren
            }
        }
    }
    return null;
}

/** Art des Ereignisses, falls der Payload sie nennt (nur zur Anzeige im Protokoll). */
function find_event_label($json): ?string
{
    if (!is_array($json)) {
        return null;
    }
    foreach (['triggerEvent', 'event', 'eventType', 'type', 'action', 'state'] as $key) {
        $v = find_key($json, $key);
        if (is_scalar($v) && (string)$v !== '') {
            return $key . '=' . substr((string)$v, 0, 40);
        }
    }
    return null;
}

function find_event_id($json): ?string
{
    if (!is_array($json)) {
        return null;
    }
    foreach (['smartlockLog', 'log'] as $c) {
        if (isset($json[$c]['id']) && is_scalar($json[$c]['id'])) {
            return 'id:' . $json[$c]['id'];
        }
    }
    return null;
}

function find_key(array $a, string $key)
{
    if (array_key_exists($key, $a) && !is_array($a[$key])) {
        return $a[$key];
    }
    foreach ($a as $v) {
        if (is_array($v) && ($r = find_key($v, $key)) !== null) {
            return $r;
        }
    }
    return null;
}
