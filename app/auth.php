<?php
/**
 * Login der Weboberfläche: Ersteinrichtung mit Einrichtungscode, Passwort,
 * signiertes Sitzungs-Cookie, CSRF-Schutz, Sperre nach Fehlversuchen.
 */
declare(strict_types=1);
defined('NN_APP') || exit;

const SESSION_DAYS = 30;
const GUARD_MAX_FAILS = 5;     // pro IP …
const GUARD_WINDOW = 900;      // … in 15 Minuten → 15 Minuten gesperrt
const PASSWORD_MIN = 10;

// ------------------------------------------------------------------ Passwort

function password_stored(): string
{
    return (string)((store_read('password') ?? [])['hash'] ?? '');
}

function password_save(string $plain): bool
{
    return store_write('password', ['hash' => password_hash($plain, PASSWORD_DEFAULT), 'changed' => date('c')],
        "Passwort-Hash der Weboberfläche (GEHEIM).\nPasswort vergessen: diese Datei löschen und die Seite neu laden.");
}

function password_problem(string $new, string $repeat): string
{
    if (strlen($new) < PASSWORD_MIN) {
        return 'Das Passwort braucht mindestens ' . PASSWORD_MIN . ' Zeichen.';
    }
    if ($new !== $repeat) {
        return 'Die beiden Passwörter stimmen nicht überein.';
    }
    return '';
}

// ------------------------------------------------------------------ Einrichtungscode

/** Einmaliger Code für die Ersteinrichtung; steht in setup-code.php im Datenordner (nur per Dateimanager/FTP lesbar). */
function setup_code(): string
{
    $d = store_read('setup-code');
    if (!empty($d['code'])) {
        return (string)$d['code'];
    }
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $c = '';
    for ($i = 0; $i < 12; $i++) {
        $c .= $abc[random_int(0, strlen($abc) - 1)];
    }
    $code = implode('-', str_split($c, 4));
    store_write('setup-code', ['code' => $code, 'created' => date('c')],
        "Einrichtungscode für die Weboberfläche:\n\n    $code\n\nWird nach der Einrichtung automatisch gelöscht.");
    return $code;
}

function setup_code_matches(string $input): bool
{
    $norm = fn(string $s) => strtoupper((string)preg_replace('/[^A-Za-z0-9]/', '', $s));
    $code = (string)((store_read('setup-code') ?? [])['code'] ?? '');
    return $code !== '' && hash_equals($norm($code), $norm($input));
}

/** Erzeugt fehlende Schlüssel (bestehende bleiben, damit der Nuki-Webhook weiter funktioniert). */
function ensure_secrets(): bool
{
    $cfg = config();
    $s = &$cfg['secrets'];
    $s['webhook_key'] = strlen((string)$s['webhook_key']) >= 32 ? $s['webhook_key'] : random_hex(20);
    $s['nuki_secret'] = strlen((string)$s['nuki_secret']) >= 32 ? $s['nuki_secret'] : random_hex(20);
    $s['bridge_key'] = strlen((string)$s['bridge_key']) >= 32 ? $s['bridge_key'] : random_hex(20);
    $s['session_key'] = strlen((string)$s['session_key']) >= 64 ? $s['session_key'] : random_hex(32);
    unset($s);
    return config_save($cfg);
}

// ------------------------------------------------------------------ Sitzung

function session_cookie_name(): string
{
    return is_https() ? '__Secure-nn_session' : 'nn_session';
}

function cookie_path(): string
{
    return (string)(parse_url(app_base_url(), PHP_URL_PATH) ?: '/');
}

function cookie_set(string $name, string $value, int $expires): void
{
    setcookie($name, $value, [
        'expires'  => $expires,
        'path'     => cookie_path(),
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function session_key(): string
{
    return (string)config()['secrets']['session_key'];
}

/** Ändert sich mit dem Passwort → alte Sitzungen werden ungültig. */
function password_version(): string
{
    return substr(hash('sha256', password_stored()), 0, 16);
}

function session_issue(): void
{
    $exp = time() + SESSION_DAYS * 86400;
    $payload = 'v1.' . $exp . '.' . password_version() . '.' . random_hex(8);
    $value = $payload . '.' . hash_hmac('sha256', $payload, session_key());
    cookie_set(session_cookie_name(), $value, $exp);
    $_COOKIE[session_cookie_name()] = $value;
}

function session_valid(): bool
{
    $parts = explode('.', (string)($_COOKIE[session_cookie_name()] ?? ''));
    if (count($parts) !== 5 || strlen(session_key()) < 64) {
        return false;
    }
    [$ver, $exp, $pv, $rnd, $mac] = $parts;
    return hash_equals(hash_hmac('sha256', "$ver.$exp.$pv.$rnd", session_key()), $mac)
        && $ver === 'v1' && (int)$exp > time() && hash_equals(password_version(), $pv);
}

function session_end(): void
{
    cookie_set(session_cookie_name(), '', time() - 3600);
    unset($_COOKIE[session_cookie_name()]);
}

/** Alle Sitzungen auf allen Geräten beenden (neuer Signaturschlüssel). */
function session_end_all(): void
{
    $cfg = config();
    $cfg['secrets']['session_key'] = random_hex(32);
    config_save($cfg);
    session_end();
}

// ------------------------------------------------------------------ CSRF / Herkunft

function csrf_token(): string
{
    return hash_hmac('sha256', 'csrf|' . ($_COOKIE[session_cookie_name()] ?? ''), session_key());
}

function csrf_valid(): bool
{
    return session_key() !== '' && hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''));
}

/**
 * Formular kommt von dieser Seite. Moderne Browser senden Sec-Fetch-Site (maßgeblich),
 * ältere nur Origin. Ergänzt das CSRF-Token; Login und Einrichtung haben nur diese Prüfung.
 */
function same_origin(): bool
{
    $site = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
    if ($site !== '') {
        return in_array($site, ['same-origin', 'none'], true);
    }
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '' || $origin === 'null') {
        return true;
    }
    $o = parse_url($origin);
    $host = ($o['host'] ?? '') . (isset($o['port']) ? ':' . $o['port'] : '');
    return is_array($o) && strcasecmp($host, (string)($_SERVER['HTTP_HOST'] ?? '')) === 0;
}

// ------------------------------------------------------------------ Sperre nach Fehlversuchen

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '?');
}

/** @return int Sekunden, die diese IP noch gesperrt ist (0 = frei) */
function guard_blocked(): int
{
    $g = store_read('login-guard') ?? [];
    $now = time();
    $fails = array_filter((array)($g['ips'][client_ip()] ?? []), fn($t) => $t > $now - GUARD_WINDOW);
    if (count($fails) < GUARD_MAX_FAILS) {
        return 0;
    }
    return max(1, (int)min($fails) + GUARD_WINDOW - $now);
}

function guard_record(bool $success): void
{
    $now = time();
    $total = store_update('login-guard', function (array &$g) use ($success, $now) {
        $g += ['ips' => [], 'all' => []];
        $ip = client_ip();
        foreach ($g['ips'] as $k => $list) {
            $g['ips'][$k] = array_values(array_filter((array)$list, fn($t) => $t > $now - GUARD_WINDOW));
            if ($g['ips'][$k] === []) {
                unset($g['ips'][$k]);
            }
        }
        $g['all'] = array_values(array_filter((array)$g['all'], fn($t) => $t > $now - GUARD_WINDOW));
        if ($success) {
            unset($g['ips'][$ip]);
        } else {
            $g['ips'][$ip][] = $now;
            $g['all'][] = $now;
        }
        return count($g['all']);
    });
    if (!$success && $total > 30) {
        sleep(3); // viele Fehlversuche von überall → bremsen
    }
}
