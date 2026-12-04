<?php
/**
 * Empfang der Klingel-Meldungen:
 *   POST index.php?hook=<webhook_key>    von Nuki Web (Webhook, über das Internet)
 *   POST index.php?bridge=<bridge_key>   von der Nuki Bridge (Callback aus dem Heimnetz, http)
 *
 * Ablauf: Schlüssel in der URL prüfen → (Webhook: ggf. Signatur prüfen) → sofort mit 200
 * antworten → Duplikate/Entprellen → Pushover → Protokoll.
 * Kein Nuki-Token nötig: Nuki bzw. die Bridge schicken die Meldung von selbst.
 */
declare(strict_types=1);
defined('NN_APP') || exit;

const OPENER_STATES = ['0' => 'untrained', '1' => 'online', '3' => 'rto active', '5' => 'open', '7' => 'opening', '253' => 'boot run', '255' => 'undefined'];

function webhook_handle(string $key): void
{
    $cfg = config();
    $method = request_method();
    if (!key_matches((string)$cfg['secrets']['webhook_key'], $key)) {
        webhook_log_unknown($key, $method, 'Nuki Web');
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

    ring_dispatch([
        'received'    => $received,
        'raw'         => $raw,
        'headers'     => $headers,
        'test'        => $isTest,
        'empty'       => trim($raw) === '' || $json === [],
        'sig'         => $sig,
        'fingerprint' => find_event_id($json) ?? hash('sha256', $raw),
        'event_time'  => find_event_time($json),
        'event'       => find_event_label($json),
    ]);
}

/**
 * Callback der Nuki Bridge. Die Bridge meldet jede Zustandsänderung aller Geräte, die mit ihr
 * gekoppelt sind. Hier zählt nur der Opener (deviceType 2):
 *   ringactionState = true      → es hat geklingelt (ringactionTimestamp = Zeitpunkt)
 *   state 7/5 im Dauermodus (3) → Opener öffnet; im Dauermodus ist das meist das Klingeln
 * Meldungen anderer Geräte (z. B. Smart Lock an der Wohnungstür) werden nicht gespeichert, nur gezählt.
 */
function bridge_handle(string $key): void
{
    $cfg = config();
    $method = request_method();
    if (!key_matches((string)$cfg['secrets']['bridge_key'], $key)) {
        webhook_log_unknown($key, $method, 'Bridge');
        respond(404, 'not found');
        return;
    }
    if ($method !== 'POST') {
        respond(200, 'ok');
        log_event(['ts' => iso(microtime(true)), 'source' => 'Bridge', 'result' => 'Abruf ohne Meldung', 'method' => $method,
            'ip' => $_SERVER['REMOTE_ADDR'] ?? '', 'headers' => request_headers()]);
        return;
    }
    ignore_user_abort(true);
    $received = microtime(true);
    $raw = (string)file_get_contents('php://input', false, null, 0, 65536);
    $headers = request_headers();
    header('Connection: close');
    respond(200, 'ok');
    finish_request();

    $j = json_decode($raw, true);
    $j = is_array($j) ? $j : [];
    $isTest = !empty($j['_test']);
    $other = isset($j['deviceType']) && is_numeric($j['deviceType']) && (int)$j['deviceType'] !== 2;
    if (!$isTest) { // Bridge meldet sich = Eintragung klappt (zeigt die Weboberfläche live an)
        store_update('state', function (array &$st) use ($other) {
            $st['bridge_seen'] = time();
            if ($other) {
                $st['bridge_other'] = (int)($st['bridge_other'] ?? 0) + 1;
            }
        });
    }
    if (!isset($j['deviceType']) || !is_numeric($j['deviceType'])) { // unbekanntes Format: zur Fehlersuche protokollieren
        log_event(['ts' => iso($received), 'source' => 'Bridge', 'result' => 'unbekannte Meldung', 'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
            'headers' => $headers, 'body' => substr($raw, 0, 2000)]);
        return;
    }
    if ($other) { // andere Geräte an der Bridge (z. B. Smart Lock): nur mitzählen, nichts speichern
        return;
    }
    $state = (int)($j['state'] ?? -1);
    $mode = (int)($j['mode'] ?? 0);
    $ringTs = is_scalar($j['ringactionTimestamp'] ?? null) ? (string)$j['ringactionTimestamp'] : '';
    $stateName = is_scalar($j['stateName'] ?? null) ? substr((string)$j['stateName'], 0, 30) : (OPENER_STATES[(string)$state] ?? (string)$state);
    $modeText = $mode === 3 ? 'Dauermodus' : ($mode === 2 ? 'Tür-Modus' : 'Modus ' . $mode);

    $trigger = null;
    if (in_array($j['ringactionState'] ?? false, [true, 1, '1', 'true'], true)) {
        $trigger = 'Klingeln';
        $fingerprint = 'ring:' . ($ringTs !== '' ? $ringTs : hash('sha256', $raw));
        $eventTime = find_event_time(['date' => $ringTs]);
    } elseif ($mode === 3 && in_array($state, [5, 7], true) && !empty($cfg['bridge']['push_on_open'])) {
        $trigger = 'Öffnen im Dauermodus';
        $fingerprint = 'open:' . hash('sha256', $raw);
        $eventTime = null;
    }
    $common = ['source' => 'Bridge', 'received' => $received, 'raw' => $raw, 'headers' => $headers, 'test' => $isTest];
    if ($trigger === null) {
        log_event(['ts' => iso($received), 'source' => 'Bridge', 'result' => 'ignoriert', 'test' => $isTest,
            'event' => 'Opener: ' . $stateName . ' · ' . $modeText, 'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
            'headers' => $headers, 'body' => substr($raw, 0, 2000)]);
        return;
    }
    ring_dispatch($common + [
        'fingerprint' => $fingerprint,
        'event_time'  => $eventTime,
        'event'       => $trigger . ' · ' . $stateName . ' · ' . $modeText,
    ]);
}

/**
 * Gemeinsamer Ablauf für Webhook und Bridge, nachdem der Absender seine Antwort hat:
 * Duplikate/Entprellen → Pushover → Protokoll.
 */
function ring_dispatch(array $m): void
{
    $cfg = config();
    $m += ['source' => 'Nuki Web', 'test' => false, 'empty' => false, 'sig' => null, 'event_time' => null, 'event' => null, 'headers' => []];
    $received = (float)$m['received'];
    $isTest = (bool)$m['test'];
    $debounce = max(0, (int)$cfg['settings']['debounce_seconds']);

    $result = store_update('state', function (array &$st) use ($m, $debounce, $received, $isTest) {
        $st += ['seen' => [], 'last_push' => 0.0, 'signature_seen' => false, 'last_ring' => 0.0];
        if ($m['empty']) {
            return 'leer';
        }
        if (!$isTest && $m['sig'] === 'ok' && !$st['signature_seen']) {
            $st['signature_seen'] = true;
            $st['signature_seen_at'] = iso($received);
        }
        if (in_array($m['fingerprint'], (array)$st['seen'], true)) {
            return 'doppelt';
        }
        $st['seen'] = array_slice(array_merge((array)$st['seen'], [$m['fingerprint']]), -100);
        if ($isTest) {
            return 'push'; // Tests werden nicht entprellt und zählen nicht als Klingeln
        }
        $st['last_ring'] = $received;
        $st['last_ring_source'] = $m['source'];
        if ($received - (float)$st['last_push'] < $debounce) {
            return 'entprellt';
        }
        $st['last_push'] = $received;
        return 'push';
    }) ?? 'push';

    $eventTime = $m['event_time'];
    $push = null;
    if ($result === 'push' && $isTest) {
        $result = 'Test empfangen'; // Test aus der Oberfläche: kein Push
    } elseif ($result === 'push' && empty($cfg['settings']['enabled'])) {
        $result = 'pausiert';
    } elseif ($result === 'push') {
        $push = pushover_send($cfg, $eventTime ?? $received, false);
        $result = isset($push['skipped']) ? 'Pushover fehlt' : (($push['http'] ?? 0) === 200 ? 'gesendet' : 'Push-Fehler');
    }

    log_event(array_filter([
        'ts'         => iso($received),
        'source'     => $m['source'] !== 'Nuki Web' ? $m['source'] : null,
        'result'     => $result,
        'test'       => $isTest,
        'event_time' => $eventTime !== null ? iso($eventTime) : null,
        'delay_s'    => $eventTime !== null ? round($received - $eventTime, 3) : null,
        'event'      => $m['event'],
        'sig'        => $m['sig'],
        'push'       => $push,
        'ip'         => $_SERVER['REMOTE_ADDR'] ?? '',
        'headers'    => $m['headers'],
        'body'       => substr((string)$m['raw'], 0, 4000),
    ], fn($v) => $v !== null));
}

/** Bridge-artige Meldung ohne Schlüssel (Adresse abgeschnitten?): nur protokollieren, nichts auslösen. */
function bridge_keyless(): void
{
    $raw = (string)file_get_contents('php://input', false, null, 0, 4096);
    $j = json_decode($raw, true);
    if (is_array($j) && isset($j['deviceType'])) {
        webhook_log_unknown('', 'POST', 'Bridge', 'ohne Schlüssel');
    }
    respond(404, 'not found');
}

function request_method(): string
{
    return substr((string)preg_replace('/[^A-Z]/', '', (string)($_SERVER['REQUEST_METHOD'] ?? '')), 0, 10);
}

function key_matches(string $stored, string $given): bool
{
    return data_dir() !== '' && strlen($stored) >= 32 && hash_equals($stored, $given);
}

/**
 * Aufruf mit falschem Schlüssel protokollieren (höchstens 20 pro Stunde). Zeigt z. B., dass
 * Nuki oder die Bridge noch eine alte Adresse benutzt. Vom Schlüssel nur Länge + 4 Zeichen.
 */
function webhook_log_unknown(string $key, string $method, string $source, string $result = 'falsche Adresse'): void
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
        'source'  => $source !== 'Nuki Web' ? $source : null,
        'result'  => $result,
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
