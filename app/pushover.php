<?php
/**
 * Pushover: Nachricht senden, Zugangsdaten prüfen, Töne laden.
 * API: https://pushover.net/api
 */
declare(strict_types=1);
defined('NN_APP') || exit;

function pushover_base(): string
{
    $e = getenv('PUSHOVER_API'); // nur für Tests
    return is_string($e) && $e !== '' ? rtrim($e, '/') : 'https://api.pushover.net/1';
}

/** Eingebaute Töne (Ersatz, falls die Liste nicht von Pushover geladen werden kann). */
const PUSHOVER_SOUNDS = [
    'pushover' => 'Pushover (Standard von Pushover)', 'bike' => 'Bike', 'bugle' => 'Bugle',
    'cashregister' => 'Cash Register', 'classical' => 'Classical', 'cosmic' => 'Cosmic',
    'falling' => 'Falling', 'gamelan' => 'Gamelan', 'incoming' => 'Incoming',
    'intermission' => 'Intermission', 'magic' => 'Magic', 'mechanical' => 'Mechanical',
    'pianobar' => 'Piano Bar', 'siren' => 'Siren', 'spacealarm' => 'Space Alarm',
    'tugboat' => 'Tug Boat', 'alien' => 'Alien Alarm (lang)', 'climb' => 'Climb (lang)',
    'persistent' => 'Persistent (lang)', 'echo' => 'Pushover Echo (lang)',
    'updown' => 'Up Down (lang)', 'vibrate' => 'Nur vibrieren', 'none' => 'Stumm',
];

function pushover_configured(array $cfg): bool
{
    return strlen((string)$cfg['secrets']['pushover_user']) === 30
        && strlen((string)$cfg['secrets']['pushover_token']) === 30;
}

/**
 * Sendet den Klingel-Push. $sound überschreibt den eingestellten Ton (für „Ton testen“).
 * @return array Kurzinfo fürs Protokoll (HTTP-Status, Dauer, ggf. Fehler)
 */
function pushover_send(array $cfg, float $eventTime, bool $isTest, ?string $sound = null): array
{
    if (!pushover_configured($cfg)) {
        return ['skipped' => 'Pushover nicht eingerichtet'];
    }
    $s = $cfg['settings'];
    $priority = max(-1, min(2, (int)$s['pushover_priority']));
    $fields = [
        'token'     => (string)$cfg['secrets']['pushover_token'],
        'user'      => (string)$cfg['secrets']['pushover_user'],
        'title'     => ($isTest ? '[Test] ' : '') . (string)$s['title'],
        'message'   => str_replace('{zeit}', date('H:i:s', (int)$eventTime), (string)$s['message']),
        'priority'  => (string)$priority,
        'timestamp' => (string)(int)$eventTime,
    ];
    $sound ??= (string)$s['pushover_sound'];
    if ($sound !== '') {
        $fields['sound'] = $sound;
    }
    if ($priority === 2) {
        $fields['retry'] = '30';   // Notfall: alle 30 s wiederholen …
        $fields['expire'] = '300'; // … höchstens 5 Minuten oder bis bestätigt
    } elseif ((int)$s['pushover_ttl_minutes'] > 0) {
        $fields['ttl'] = (string)((int)$s['pushover_ttl_minutes'] * 60);
    }

    $result = [];
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        $r = http_request('POST', pushover_base() . '/messages.json',
            ['Content-Type: application/x-www-form-urlencoded'], http_build_query($fields), 6);
        $result = ['http' => $r['code'], 'ms' => $r['ms'], 'attempt' => $attempt];
        if ($r['code'] !== 200) {
            $result['error'] = $r['error'] !== '' ? $r['error'] : substr($r['body'], 0, 300);
        }
        if ($r['code'] === 200 || ($r['code'] >= 400 && $r['code'] < 500)) {
            break; // Erfolg oder Konfigurationsfehler: nicht wiederholen
        }
    }
    return $result;
}

/** Prüft User Key + App Token bei Pushover. @return string Fehlertext, '' = gültig */
function pushover_validate(string $user, string $token): string
{
    $r = http_request('POST', pushover_base() . '/users/validate.json',
        ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['token' => $token, 'user' => $user]), 6);
    $j = json_decode($r['body'], true);
    if ($r['code'] === 200 && ($j['status'] ?? 0) === 1) {
        return '';
    }
    if ($r['code'] === 0) {
        return 'Pushover nicht erreichbar: ' . $r['error'];
    }
    return 'Pushover lehnt die Schlüssel ab: ' . implode(' ', (array)($j['errors'] ?? ['HTTP ' . $r['code']]));
}

/**
 * Verfügbare Töne inkl. eigener, in Pushover hochgeladener Töne (24 h zwischengespeichert).
 * @return array<string,string> name => Bezeichnung
 */
function pushover_sounds(array $cfg): array
{
    $sounds = PUSHOVER_SOUNDS;
    $cache = store_read('sounds');
    if (is_array($cache['sounds'] ?? null) && ($cache['time'] ?? 0) > time() - 86400) {
        $sounds = $cache['sounds'];
    } elseif (pushover_configured($cfg)) {
        $r = http_request('GET', pushover_base() . '/sounds.json?token=' . rawurlencode((string)$cfg['secrets']['pushover_token']), [], null, 4);
        $j = json_decode($r['body'], true);
        if ($r['code'] === 200 && is_array($j['sounds'] ?? null) && $j['sounds'] !== []) {
            $sounds = array_map('strval', $j['sounds']);
            store_write('sounds', ['time' => time(), 'sounds' => $sounds]);
        }
    }
    if (isset($sounds['bike'])) {
        $sounds['bike'] .= ' – dezente Fahrradklingel (empfohlen)';
    }
    return $sounds;
}
