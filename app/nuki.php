<?php
/**
 * Nuki Web API (https://api.nuki.io) – nur für die Aktionen der Weboberfläche.
 *
 * Der API-Token wird bei jeder Aktion im Formular eingegeben, nur für diese eine
 * Anfrage benutzt und NIRGENDS gespeichert oder protokolliert.
 * Benötigte Token-Rechte (Nuki Web → API → API-Token):
 *   „Geräte anzeigen“, „Protokoll ansehen und Benachrichtigungen erhalten“,
 *   „Mitteilungen anzeigen und verwalten“ – mehr nicht (kein Öffnen möglich).
 */
declare(strict_types=1);
defined('NN_APP') || exit;

const NUKI_DEVICE_TYPES = ['0' => 'Smart Lock 1/2', '1' => 'Box', '2' => 'Opener', '3' => 'Smartdoor', '4' => 'Smart Lock 3/4', '5' => 'Smart Lock 5'];
const NUKI_ACTIONS = ['1' => 'Ring to Open an', '2' => 'Ring to Open aus', '3' => 'Öffnen', '224' => 'KLINGELN',
    '240' => 'Tür auf', '241' => 'Tür zu', '243' => 'Firmware-Update', '252' => 'Initialisierung', '254' => 'Log an', '255' => 'Log aus'];
const NUKI_TRIGGERS = ['0' => 'System', '1' => 'manuell', '2' => 'Taste', '3' => 'automatisch', '4' => 'Web', '5' => 'App',
    '6' => 'Auto-Lock', '7' => 'Zubehör', '254' => 'Dauermodus', '255' => 'Keypad'];
const NUKI_NOTIFICATION_STATUS = ['0' => 'init', '1' => 'aktiv', '2' => 'FEHLGESCHLAGEN'];
const NUKI_OS = ['0' => 'Android', '1' => 'iOS', '2' => 'Webhook'];

final class NukiError extends RuntimeException
{
}

function nuki_base(): string
{
    $e = getenv('NUKI_API'); // nur für Tests
    return is_string($e) && $e !== '' ? rtrim($e, '/') : 'https://api.nuki.io';
}

/** Anfrage an Nuki; wirft NukiError bei Fehlern. @return mixed JSON-Antwort */
function nuki_call(string $token, string $method, string $path, ?array $payload = null, string $what = '')
{
    $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
    $body = null;
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
        $body = (string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $r = http_request($method, nuki_base() . $path, $headers, $body, 10);
    if ($r['code'] >= 200 && $r['code'] < 300) {
        return $r['body'] === '' ? null : json_decode($r['body'], true);
    }
    $what = $what !== '' ? " ($what)" : '';
    throw new NukiError(match (true) {
        $r['code'] === 0   => 'Nuki nicht erreichbar' . $what . ': ' . $r['error'],
        $r['code'] === 401 => 'Token ungültig oder abgelaufen.',
        $r['code'] === 403 => 'Dem Token fehlt ein Recht' . $what . '. Nötig: Geräte anzeigen, Protokoll ansehen …, Mitteilungen anzeigen und verwalten.',
        $r['code'] === 429 => 'Zu viele Anfragen an Nuki – eine Minute warten.',
        default            => 'Nuki antwortet mit HTTP ' . $r['code'] . $what . ': ' . substr(strip_tags($r['body']), 0, 200),
    }, $r['code']);
}

function nuki_clean_token(string $token): string
{
    $token = (string)preg_replace('/\s+/', '', $token);
    if ($token === '') {
        throw new NukiError('Bitte den Nuki-API-Token eingeben.');
    }
    if (preg_match('/^[\x21-\x7e]{20,200}$/', $token) !== 1) {
        throw new NukiError('Das sieht nicht nach einem Nuki-API-Token aus.');
    }
    return $token;
}

/** @return array{0: array, 1: array} [alle Geräte, nur Opener] */
function nuki_devices(string $token): array
{
    $devices = nuki_call($token, 'GET', '/smartlock', null, 'Geräte anzeigen');
    $devices = is_array($devices) ? $devices : [];
    $openers = array_values(array_filter($devices, fn($d) => (int)($d['type'] ?? -1) === 2));
    return [$devices, $openers];
}

function nuki_pick_opener(array $openers, int $wanted): array
{
    foreach ($openers as $o) {
        if ($wanted > 0 && (int)$o['smartlockId'] === $wanted) {
            return $o;
        }
    }
    if (count($openers) === 1) {
        return $openers[0];
    }
    if ($openers === []) {
        throw new NukiError('Im Nuki-Konto wurde kein Opener gefunden.');
    }
    $list = implode(', ', array_map(fn($o) => ($o['name'] ?? '?') . ' (ID ' . $o['smartlockId'] . ')', $openers));
    throw new NukiError('Mehrere Opener gefunden: ' . $list . ' – bitte die gewünschte ID ins Feld „Opener-ID“ eintragen.');
}

/** IDs der Webhooks, die zu dieser Installation gehören (gespeicherte ID oder gleiche Adresse). */
function nuki_own_ids(array $notifications, string $storedId): array
{
    $base = parse_url(app_base_url() . 'index.php');
    $ids = [];
    foreach ($notifications as $n) {
        $id = (string)($n['notificationId'] ?? '');
        $p = parse_url((string)($n['pushId'] ?? ''));
        $sameUrl = (int)($n['os'] ?? -1) === 2 && is_array($p)
            && ($p['host'] ?? '') === ($base['host'] ?? '') && ($p['path'] ?? '') === ($base['path'] ?? '');
        if ($id !== '' && ($id === $storedId || $sameUrl)) {
            $ids[] = $id;
        }
    }
    return $ids;
}

/**
 * Nur lesend: Geräte, letzte Opener-Einträge, registrierte Push-Ziele.
 * Das Ergebnis (ohne Token, nur die angezeigten Felder) wird als „letzte Prüfung“ gespeichert,
 * damit die Oberfläche es auch ohne Token anzeigen kann.
 */
function nuki_check(string $token): array
{
    $cfg = config();
    [$devices, $openers] = nuki_devices($token);
    $opener = null;
    $log = [];
    if ($openers !== []) {
        $opener = $openers[0];
        foreach ($openers as $o) {
            if ((int)$o['smartlockId'] === (int)$cfg['nuki']['opener_id']) {
                $opener = $o;
            }
        }
        $log = nuki_call($token, 'GET', '/smartlock/' . (int)$opener['smartlockId'] . '/log?limit=20', null, 'Protokoll ansehen') ?? [];
    }
    $notifications = nuki_call($token, 'GET', '/notification', null, 'Mitteilungen anzeigen') ?? [];
    $notifications = is_array($notifications) ? $notifications : [];
    $pick = fn($a, array $keys) => array_intersect_key(is_array($a) ? $a : [], array_flip($keys));
    $result = [
        'time'          => date('c'),
        'devices'       => array_map(fn($d) => $pick($d, ['smartlockId', 'type', 'name']), $devices),
        'opener'        => $opener !== null ? $pick($opener, ['smartlockId', 'type', 'name']) : null,
        'log'           => array_map(fn($l) => $pick($l, ['date', 'action', 'trigger', 'name'])
            + ['openerLog' => $pick($l['openerLog'] ?? [], ['activeCm', 'activeRto', 'source'])], is_array($log) ? $log : []),
        'notifications' => array_map(fn($n) => $pick($n, ['notificationId', 'os', 'status', 'lastActiveDate', 'pushId', 'settings']), $notifications),
        'own_ids'       => nuki_own_ids($notifications, (string)$cfg['nuki']['notification_id']),
    ];
    store_write('nuki-check', $result, 'Letzte Prüfung bei Nuki (Geräte-Namen, Opener-Protokoll, Push-Ziele). Kein Token.');
    return $result;
}

/** Ereignis-Namen der Nuki-API → Anzeige */
const NUKI_EVENT_LABELS = ['ring' => 'Klingeln', 'open' => 'Öffnen', 'smartlock' => 'Gerätestatus'];

/**
 * Legt den Klingel-Webhook an (oder erneuert ihn): nur dieser Opener, nur „ring“ (+ „open“).
 * „open“: Im Dauermodus/Ring to Open meldet der Opener ein Klingeln intern als Öffnen –
 * Nukis Klingel-Mitteilung kommt dann offenbar nicht, die Öffnen-Mitteilung schon.
 * Alte Webhooks dieser Installation werden erst NACH dem erfolgreichen Anlegen gelöscht.
 */
function nuki_register(string $token, int $wantedOpener, bool $rotate, array $extraEvents = ['open']): string
{
    $cfg = config();
    [, $openers] = nuki_devices($token);
    $opener = nuki_pick_opener($openers, $wantedOpener > 0 ? $wantedOpener : (int)$cfg['nuki']['opener_id']);

    $key = (string)$cfg['secrets']['webhook_key'];
    $secret = (string)$cfg['secrets']['nuki_secret'];
    if ($rotate) {
        $key = random_hex(20);
        $secret = random_hex(20);
    }
    $url = webhook_url($key);
    if (!str_starts_with($url, 'https://') && !is_localhost()) {
        throw new NukiError('Die Seite läuft nicht über HTTPS – Nuki braucht eine https-Adresse.');
    }

    $existing = nuki_call($token, 'GET', '/notification', null, 'Mitteilungen anzeigen') ?? [];
    $old = nuki_own_ids(is_array($existing) ? $existing : [], (string)$cfg['nuki']['notification_id']);

    // Varianten: lehnt Nuki (400/422) das eigene Secret oder „open“ ab, die nächste probieren.
    $events = array_values(array_unique(array_merge(['ring'], array_intersect($extraEvents, ['open', 'smartlock']))));
    $withExtra = $events !== ['ring'];
    $variants = [[true, $events], [false, $events]];
    if ($withExtra) {
        array_push($variants, [true, ['ring']], [false, ['ring']]);
    }
    $created = null;
    $used = null;
    foreach ($variants as [$withSecret, $ev]) {
        $payload = [
            'pushId'   => $url,
            'os'       => 2,
            'language' => 'de',
            'settings' => [['smartlockId' => (int)$opener['smartlockId'], 'triggerEvents' => $ev]],
        ] + ($withSecret ? ['secret' => $secret] : []);
        try {
            $created = nuki_call($token, 'PUT', '/notification', $payload, 'Webhook anlegen');
            $used = [$withSecret, $ev];
            break;
        } catch (NukiError $e) {
            if (!in_array($e->getCode(), [400, 422], true)) {
                throw $e;
            }
            $lastError = $e;
        }
    }
    if ($used === null) {
        throw $lastError;
    }
    [$secretAccepted, $events] = $used;

    $note = $withExtra && $events === ['ring'] ? ' Nuki hat die zusätzlichen Ereignisse abgelehnt – nur Klingeln angelegt.' : '';
    if (!is_array($created) || empty($created['notificationId'])) {
        foreach ((array)nuki_call($token, 'GET', '/notification', null, 'Mitteilungen anzeigen') as $n) {
            if (($n['pushId'] ?? '') === $url) {
                $created = $n;
            }
        }
    }
    $nid = (string)($created['notificationId'] ?? '');
    if (!empty($created['secret']) && $created['secret'] !== $secret) {
        $secret = (string)$created['secret']; // Nuki hat ein eigenes Secret vergeben → übernehmen
        $note .= ' Nuki hat ein eigenes Secret vergeben, es wurde übernommen.';
    } elseif (!$secretAccepted) {
        $note .= ' Nuki hat das eigene Secret abgelehnt – Signaturprüfung bleibt offen.';
    }

    $secretChanged = $secret !== $cfg['secrets']['nuki_secret'];
    $cfg['secrets']['webhook_key'] = $key;
    $cfg['secrets']['nuki_secret'] = $secret;
    $cfg['nuki'] = [
        'opener_id'       => (int)$opener['smartlockId'],
        'opener_name'     => (string)($opener['name'] ?? ''),
        'notification_id' => $nid,
        'registered_at'   => date('Y-m-d H:i:s'),
        'events'          => $events,
    ];
    if (!config_save($cfg)) {
        throw new NukiError('Webhook angelegt, aber die Einstellungen konnten nicht gespeichert werden (Datenordner beschreibbar?).');
    }
    if ($secretChanged) {
        store_update('state', function (array &$st) {
            $st['signature_seen'] = false; // neues Secret → erst wieder auf signierte Meldung warten
            unset($st['signature_seen_at']);
        });
    }

    $removed = 0;
    foreach ($old as $id) {
        if ($id !== $nid) {
            try {
                nuki_call($token, 'DELETE', '/notification/' . rawurlencode($id), null, 'alten Webhook löschen');
                $removed++;
            } catch (NukiError $e) {
                $note .= ' Alter Webhook ' . $id . ' konnte nicht gelöscht werden: ' . $e->getMessage();
            }
        }
    }
    $status = NUKI_NOTIFICATION_STATUS[(string)($created['status'] ?? '')] ?? '?';
    $labels = implode(' + ', array_map(fn($e) => NUKI_EVENT_LABELS[$e] ?? $e, $events));
    return 'Webhook für „' . ($opener['name'] ?? '?') . '“ (' . $labels . ') angelegt (ID ' . ($nid ?: '?') . ', Status ' . $status . ')'
        . ($removed ? ', ' . $removed . ' alter entfernt' : '') . '.' . $note
        . ' Jetzt einmal klingeln und unten ins Protokoll schauen. Den Token in Nuki Web wieder löschen.';
}

function nuki_unregister(string $token): string
{
    $cfg = config();
    $list = nuki_call($token, 'GET', '/notification', null, 'Mitteilungen anzeigen') ?? [];
    $ids = nuki_own_ids(is_array($list) ? $list : [], (string)$cfg['nuki']['notification_id']);
    foreach ($ids as $id) {
        nuki_call($token, 'DELETE', '/notification/' . rawurlencode($id), null, 'Webhook löschen');
    }
    $cfg['nuki'] = config_defaults()['nuki'];
    config_save($cfg);
    return $ids === [] ? 'Bei Nuki war kein Webhook dieser Installation registriert.'
        : count($ids) . ' Webhook(s) bei Nuki entfernt. Es kommen keine Klingel-Meldungen mehr an.';
}

/** Ein beliebiges Push-Ziel des Nuki-Kontos löschen (auch alte Webhooks oder Nuki-App-Geräte). */
function nuki_delete_notification(string $token, string $id): string
{
    $cfg = config();
    $found = null;
    foreach ((array)(nuki_call($token, 'GET', '/notification', null, 'Mitteilungen anzeigen') ?? []) as $x) {
        if (is_array($x) && (string)($x['notificationId'] ?? '') === $id) {
            $found = $x;
        }
    }
    if ($found === null) {
        throw new NukiError('Dieses Push-Ziel gibt es bei Nuki nicht (mehr).');
    }
    nuki_call($token, 'DELETE', '/notification/' . rawurlencode($id), null, 'Push-Ziel löschen');
    if ($id === (string)$cfg['nuki']['notification_id']) {
        $cfg['nuki'] = config_defaults()['nuki'];
        config_save($cfg);
    }
    $host = (int)($found['os'] ?? -1) === 2 ? ' → ' . parse_url((string)($found['pushId'] ?? ''), PHP_URL_HOST) : '';
    return 'Push-Ziel gelöscht: ' . (NUKI_OS[(string)($found['os'] ?? '')] ?? 'os ' . ($found['os'] ?? '?')) . $host . '.';
}

/**
 * Einschätzung eines Push-Ziels für die Anzeige: [css-Klasse, Text].
 * $current = ID des zuletzt aktiven Nuki-App-Eintrags mit Ereignissen (vermutlich das aktuelle Handy).
 */
function nuki_target_hint(array $x, bool $own, string $current): array
{
    $events = [];
    foreach ((array)($x['settings'] ?? []) as $set) {
        $events = array_merge($events, (array)($set['triggerEvents'] ?? []));
    }
    $status = (int)($x['status'] ?? 0);
    if ((int)($x['os'] ?? -1) === 2) {
        return $own ? ['ok', 'Webhook dieser Installation – behalten.']
            : ['warn', 'Anderer Webhook, nicht diese Installation – löschen, wenn du ihn nicht kennst.'];
    }
    return match (true) {
        $events === []  => ['', 'Nuki-App ohne Ereignisse – bekommt nichts, kann weg.'],
        $status === 2   => ['', 'Nuki-App, Zustellung fehlgeschlagen – kann weg.'],
        $status === 0   => ['', 'Nuki-App, nie aktiv geworden (z. B. alte Installation oder Reset) – kann weg.'],
        (string)($x['notificationId'] ?? '') === $current
                        => ['ok', 'Nuki-App, zuletzt aktiv – vermutlich dein aktuelles Handy. Behalten.'],
        default         => ['', 'Nuki-App auf einem anderen Gerät – behalten, falls du es noch nutzt.'],
    };
}

/** ID des zuletzt aktiven Nuki-App-Eintrags mit Ereignissen. */
function nuki_current_phone(array $notifications): string
{
    $best = '';
    $bestTime = 0;
    foreach ($notifications as $x) {
        $hasEvents = false;
        foreach ((array)($x['settings'] ?? []) as $set) {
            $hasEvents = $hasEvents || (array)($set['triggerEvents'] ?? []) !== [];
        }
        $t = (int)strtotime((string)($x['lastActiveDate'] ?? ''));
        if ((int)($x['os'] ?? -1) !== 2 && (int)($x['status'] ?? 0) === 1 && $hasEvents && $t > $bestTime) {
            $best = (string)($x['notificationId'] ?? '');
            $bestTime = $t;
        }
    }
    return $best;
}
