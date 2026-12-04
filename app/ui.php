<?php
/**
 * Weboberfläche: Einrichtung, Login, Status, Einstellungen, Nuki-Verbindung, Protokoll.
 * HTML mit wenig JavaScript (nur Weg B: Fenster zur Bridge, Live-Bestätigung); strenge Content-Security-Policy.
 */
declare(strict_types=1);
defined('NN_APP') || exit;

function ui_handle(): void
{
    $GLOBALS['nn_nonce'] = base64_encode(random_bytes(12));
    // Formulare dürfen nur hierher und an die Bridge im Heimnetz gehen (Weg B: Token geht direkt an die Bridge).
    [$bip, $bport] = bridge_host(config()['bridge']);
    $formAction = "'self'" . (preg_match('/^[A-Za-z0-9.\-]{1,100}$/', $bip) === 1 ? ' http://' . $bip . ':' . $bport : '');
    header("Content-Security-Policy: default-src 'none'; style-src 'nonce-{$GLOBALS['nn_nonce']}'; script-src 'nonce-{$GLOBALS['nn_nonce']}'; connect-src 'self'; img-src data:; form-action $formAction; frame-ancestors 'none'; base-uri 'none'");
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin'); // bei "no-referrer" senden Browser "Origin: null"
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
    $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

    if (!is_https() && !is_localhost()) {
        if ($post) {
            respond(403, 'Bitte über https:// aufrufen.');
            return;
        }
        $host = (string)preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
        header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        return;
    }
    if (data_dir() === '') {
        page('Fehler', '<section><h2>Kein beschreibbarer Datenordner</h2><p>Die App konnte weder <code>private/nuki-opener-notifier</code> im Webspace noch <code>data/</code> im App-Ordner anlegen. Im Dateimanager deines Webspace die Schreibrechte prüfen (Anleitung → Fehlersuche).</p></section>');
        return;
    }
    if (password_stored() === '') {
        ui_setup($post);
        return;
    }
    if (!session_valid()) {
        ui_login($post);
        return;
    }
    if (!$post && ($_GET['poll'] ?? '') === 'bridge') { // Live-Bestätigung nach „Eintragen“
        respond(200, (string)json_encode(['seen' => (int)((store_read('state') ?? [])['bridge_seen'] ?? 0)]), 'application/json');
        return;
    }
    if ($post) {
        if (!same_origin() || !csrf_valid()) {
            flash('bad', 'Formular abgelaufen – bitte noch einmal versuchen.');
            redirect();
            return;
        }
        ui_action(post('a'));
        return;
    }
    ui_dashboard();
}

// ------------------------------------------------------------------ Einrichtung + Login

function ui_setup(bool $post): void
{
    $error = '';
    if ($post) {
        $wait = guard_blocked();
        $problem = password_problem(post('password'), post('password2'));
        if ($wait > 0) {
            $error = 'Zu viele Fehlversuche – bitte in ' . (int)ceil($wait / 60) . ' Minuten erneut.';
        } elseif (!same_origin()) {
            $error = 'Ungültige Anfrage.';
        } elseif (!setup_code_matches(post('code'))) {
            guard_record(false);
            $error = 'Der Einrichtungscode stimmt nicht.';
        } elseif ($problem !== '') {
            $error = $problem;
        } elseif (!ensure_secrets() || !password_save(post('password'))) {
            $error = 'Speichern fehlgeschlagen – ist der Datenordner beschreibbar?';
        } else {
            guard_record(true);
            store_delete('setup-code');
            session_issue();
            flash('ok', 'Eingerichtet. Nächster Schritt: Pushover-Zugang eintragen.');
            redirect('pushover');
            return;
        }
    }
    setup_code(); // legt setup-code.php an, falls noch nicht vorhanden
    $reset = config()['secrets']['webhook_key'] !== '';
    $file = data_dir_display() . '/setup-code.php';
    page('Einrichtung', ($error !== '' ? '<div class="flash bad">' . h($error) . '</div>' : '') . '
<section>
  <h2>' . ($reset ? 'Neues Passwort setzen' : 'Einrichtung') . '</h2>
  <p>' . ($reset ? 'Die Passwort-Datei wurde gelöscht. Einstellungen und Nuki-Webhook bleiben erhalten.'
        : 'Willkommen! Lege das Passwort für diese Seite fest.') . '</p>
  <p>Den <b>Einrichtungscode</b> findest du im Dateimanager deines Webspace (oder per FTP) in<br><code>' . h($file) . '</code><br>
  <span class="hint">So kann niemand außer dir die Einrichtung abschließen. Die Datei wird danach gelöscht.</span></p>
  <form method="post" autocomplete="off">
    <input type="text" name="username" value="admin" autocomplete="username" hidden>
    <label>Einrichtungscode</label>
    <input type="text" name="code" required autocomplete="one-time-code" placeholder="XXXX-XXXX-XXXX">
    <label>Neues Passwort <span class="hint">mindestens ' . PASSWORD_MIN . ' Zeichen – am besten vom Passwort-Manager erzeugen lassen</span></label>
    <input type="password" name="password" required minlength="' . PASSWORD_MIN . '" autocomplete="new-password">
    <label>Passwort wiederholen</label>
    <input type="password" name="password2" required minlength="' . PASSWORD_MIN . '" autocomplete="new-password">
    <button>Einrichten</button>
  </form>
</section>');
}

function ui_login(bool $post): void
{
    $error = '';
    if ($post && post('a') === 'login') {
        $wait = guard_blocked();
        if ($wait > 0) {
            $error = 'Zu viele Fehlversuche – bitte in ' . (int)ceil($wait / 60) . ' Minuten erneut.';
        } elseif (!same_origin()) {
            $error = 'Ungültige Anfrage.';
        } elseif (password_verify(post('password'), password_stored())) {
            guard_record(true);
            if (password_needs_rehash(password_stored(), PASSWORD_DEFAULT)) {
                password_save(post('password'));
            }
            session_issue();
            redirect();
            return;
        } else {
            guard_record(false);
            $error = 'Falsches Passwort.';
        }
    }
    page('Anmelden', ($error !== '' ? '<div class="flash bad">' . h($error) . '</div>' : '') . '
<section>
  <h2>Anmelden</h2>
  <form method="post">
    <input type="hidden" name="a" value="login">
    <input type="text" name="username" value="admin" autocomplete="username" hidden>
    <label>Passwort</label>
    <input type="password" name="password" required autofocus autocomplete="current-password">
    <button>Anmelden</button>
  </form>
  <p class="hint">Passwort vergessen? Im Dateimanager des Webspace die Datei <code>' . h(data_dir_display()) . '/password.php</code> löschen und diese Seite neu laden.</p>
</section>');
}

// ------------------------------------------------------------------ Aktionen (eingeloggt, POST)

function ui_action(string $a): void
{
    $cfg = config();
    if (str_starts_with($a, 'nuki_')) {
        ui_nuki($a);
        return;
    }
    if (str_starts_with($a, 'update_')) {
        ui_update($a);
        return;
    }
    switch ($a) {
        case 'logout':
            session_end();
            redirect();
            return;

        case 'logout_all':
            session_end_all();
            redirect();
            return;

        case 'mode_off':
        case 'mode_normal':
        case 'mode_high': // Schnellschalter: Aus = kein Push, Normal = Priorität 0, Wichtig = Priorität 1
            $cfg['settings']['enabled'] = $a !== 'mode_off';
            if ($a !== 'mode_off') {
                $cfg['settings']['pushover_priority'] = $a === 'mode_high' ? 1 : 0;
            }
            config_save($cfg) || flash('bad', 'Speichern fehlgeschlagen.');
            redirect('mode');
            return;

        case 'save_settings':
            $cfg['settings'] = settings_from_post($cfg['settings'], pushover_sounds($cfg));
            config_save($cfg) ? flash('ok', 'Einstellungen gespeichert.') : flash('bad', 'Speichern fehlgeschlagen.');
            redirect('settings');
            return;

        case 'test_push': // mit den Werten im Formular, gespeichert wird nichts
            $draft = settings_from_post($cfg['settings'], pushover_sounds($cfg));
            $r = pushover_send(['settings' => $draft] + $cfg, microtime(true), true);
            $unsaved = $draft != $cfg['settings'] ? ' Noch nicht gespeichert – dauerhaft erst mit „Speichern“.' : '';
            if (isset($r['skipped'])) {
                flash('bad', 'Erst den Pushover-Zugang eintragen.');
            } elseif ($r['http'] === 200) {
                flash('ok', 'Test-Push gesendet (' . $r['ms'] . ' ms), Ton: ' . ($draft['pushover_sound'] ?: 'Standard') . '.' . $unsaved);
            } else {
                flash('bad', 'Pushover-Fehler HTTP ' . $r['http'] . ': ' . ($r['error'] ?? '') . $unsaved);
            }
            $GLOBALS['nn_draft'] = $unsaved !== '' ? $draft : null;
            redirect('settings');
            return;

        case 'save_pushover':
            $user = post('pushover_user') !== '' ? trim(post('pushover_user')) : (string)$cfg['secrets']['pushover_user'];
            $token = post('pushover_token') !== '' ? trim(post('pushover_token')) : (string)$cfg['secrets']['pushover_token'];
            if (preg_match('/^[A-Za-z0-9]{30}$/', $user) !== 1 || preg_match('/^[A-Za-z0-9]{30}$/', $token) !== 1) {
                flash('bad', 'User Key und App Token haben je genau 30 Zeichen (Buchstaben und Ziffern).');
            } elseif (($err = pushover_validate($user, $token)) !== '') {
                flash('bad', $err . ' – nicht gespeichert.');
            } else {
                $cfg['secrets']['pushover_user'] = $user;
                $cfg['secrets']['pushover_token'] = $token;
                store_delete('sounds');
                config_save($cfg) ? flash('ok', 'Pushover-Zugang geprüft und gespeichert. Jetzt einen Test-Push senden.')
                    : flash('bad', 'Speichern fehlgeschlagen.');
            }
            redirect('pushover');
            return;

        case 'self_test':
            ui_self_test($cfg);
            redirect('status');
            return;

        case 'save_bridge': // IP + Port speichern, dann gleich prüfen, ob die Bridge diese App per http erreicht
            [$ip, $port] = bridge_host(['ip' => trim(post('bridge_ip')), 'port' => trim(post('bridge_port'))]);
            if (preg_match('/^[A-Za-z0-9.\-]{1,100}$/', $ip) !== 1) {
                flash('bad', 'IP-Adresse fehlt oder ist ungültig, z. B. 192.168.178.40.');
            } else {
                $cfg['bridge']['ip'] = $ip;
                $cfg['bridge']['port'] = $port; // leer oder ungültig → 8080
                config_save($cfg) ? bridge_check() : flash('bad', 'Speichern fehlgeschlagen.');
            }
            redirect('bridge');
            return;

        case 'save_bridge_opts':
            $changed = !empty($cfg['bridge']['path_style']) !== isset($_POST['path_style']);
            $cfg['bridge']['push_on_open'] = isset($_POST['push_on_open']);
            $cfg['bridge']['path_style'] = isset($_POST['path_style']);
            if (!config_save($cfg)) {
                flash('bad', 'Speichern fehlgeschlagen.');
            } elseif ($changed) {
                bridge_check();
                flash('warn', 'Adresse geändert: App neu bei der Bridge eintragen und den alten Eintrag entfernen.');
            } else {
                flash('ok', 'Gespeichert.');
            }
            redirect('bridge');
            return;

        case 'bridge_test':
            bridge_check();
            redirect('bridge');
            return;

        case 'bridge_rotate':
            $cfg['secrets']['bridge_key'] = random_hex(20);
            if (config_save($cfg)) {
                bridge_check();
                store_update('state', function (array &$st) {
                    unset($st['bridge_seen']);
                });
                flash('warn', 'Neue Adresse erzeugt: App neu bei der Bridge eintragen und den alten Eintrag entfernen.');
            } else {
                flash('bad', 'Speichern fehlgeschlagen.');
            }
            redirect('bridge');
            return;

        case 'refresh_log':
            redirect('log');
            return;

        case 'clear_log':
            store_delete('events');
            store_delete('events-old');
            flash('ok', 'Protokoll geleert.');
            redirect('log');
            return;

        case 'change_password':
            $problem = password_problem(post('new'), post('new2'));
            if (!password_verify(post('current'), password_stored())) {
                flash('bad', 'Das aktuelle Passwort stimmt nicht.');
            } elseif ($problem !== '') {
                flash('bad', $problem);
            } elseif (!password_save(post('new'))) {
                flash('bad', 'Speichern fehlgeschlagen.');
            } else {
                session_issue();
                flash('ok', 'Passwort geändert. Andere Geräte sind abgemeldet.');
            }
            redirect('account');
            return;
    }
    redirect();
}

/** Einstellungen aus dem Formular übernehmen (geprüft); Unbekanntes bleibt wie in $s. */
function settings_from_post(array $s, array $sounds): array
{
    $d = config_defaults()['settings'];
    $s['title'] = substr(trim(post('title')), 0, 100) ?: $d['title'];
    $s['message'] = substr(trim(post('message')), 0, 250) ?: $d['message'];
    $s['pushover_sound'] = isset($sounds[post('pushover_sound')]) ? post('pushover_sound') : $s['pushover_sound'];
    $s['pushover_ttl_minutes'] = max(0, min(1440, (int)post('pushover_ttl_minutes')));
    $s['debounce_seconds'] = max(0, min(300, (int)post('debounce_seconds')));
    $s['signature_mode'] = in_array(post('signature_mode'), ['auto', 'on', 'off'], true) ? post('signature_mode') : 'auto';
    $s['timezone'] = in_array(post('timezone'), timezone_identifiers_list(), true) ? post('timezone') : $s['timezone'];
    return $s;
}

/**
 * Nuki-Aktionen: Ergebnis wird direkt angezeigt (kein Redirect), damit der Token für den
 * nächsten Klick im Feld stehen bleibt. Er steht nur in dieser Antwort, gespeichert wird er nicht.
 */
function ui_nuki(string $a): void
{
    $token = substr((string)preg_replace('/\s+/', '', post('token')), 0, 200);
    try {
        $token = nuki_clean_token($token);
        $notice = null;
        if ($a === 'nuki_register') {
            $extra = array_values(array_intersect(array_map('strval', (array)($_POST['events'] ?? [])), ['open', 'smartlock']));
            $notice = ['ok', nuki_register($token, (int)post('opener_id'), isset($_POST['rotate']), $extra)];
        } elseif ($a === 'nuki_unregister') {
            $notice = ['ok', nuki_unregister($token)];
        } elseif (str_starts_with($a, 'nuki_delete:')) {
            $notice = ['ok', nuki_delete_notification($token, substr($a, 12))];
        } elseif ($a !== 'nuki_check') {
            redirect('nuki');
            return;
        }
    } catch (NukiError $e) {
        ui_dashboard(null, $token, ['bad', $e->getMessage()]);
        return;
    }
    try {
        if ($notice !== null) {
            usleep(300000); // Nuki erlaubt nur wenige Anfragen pro Sekunde
        }
        $check = nuki_check($token);
    } catch (NukiError $e) {
        $check = null;
        $notice = $notice !== null ? [$notice[0], $notice[1] . ' (Liste konnte nicht geladen werden: ' . $e->getMessage() . ')']
            : ['bad', $e->getMessage()];
    }
    ui_dashboard($check, $token, $notice);
}

/** Update: Prüfen zeigt das Ergebnis direkt an, Installieren/Wiederherstellen leitet um (neuer Code). */
function ui_update(string $a): void
{
    try {
        if ($a === 'update_check') {
            ui_dashboard(null, '', null, ['info' => update_check()]);
            return;
        }
        if ($a === 'update_install') {
            flash('ok', update_install(post('sha')));
        } elseif ($a === 'update_restore') {
            flash('ok', update_restore());
        }
    } catch (UpdateError $e) {
        if ($a === 'update_check') {
            ui_dashboard(null, '', null, ['error' => $e->getMessage()]);
            return;
        }
        flash('bad', $e->getMessage());
    }
    redirect('update');
}

/** Schickt eine signierte Test-Meldung an die eigene Webhook-Adresse – wie Nuki es tut, aber ohne Push. */
function ui_self_test(array $cfg): void
{
    $start = microtime(true);
    $date = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $start))->format('Y-m-d\TH:i:s.v\Z');
    $body = (string)json_encode(['_test' => true, 'date' => $date]);
    $r = http_request('POST', webhook_url((string)$cfg['secrets']['webhook_key']), [
        'Content-Type: application/json',
        'X-Nuki-Signature-SHA256: ' . hash_hmac('sha256', $body, (string)$cfg['secrets']['nuki_secret']),
    ], $body, 10);
    if ($r['code'] !== 200) {
        flash('bad', 'Webhook-Test fehlgeschlagen: ' . ($r['code'] ? 'HTTP ' . $r['code'] : $r['error'])
            . '. (Manche Server können sich nicht selbst erreichen – dann einfach klingeln.)');
        return;
    }
    for ($i = 0; $i < 20; $i++) {
        foreach (read_events(5) as $e) {
            if (!empty($e['test']) && ($e['event_time'] ?? '') === iso($start)) {
                flash($e['result'] === 'Test empfangen' ? 'ok' : 'bad', 'Webhook-Adresse erreichbar: Antwort nach ' . $r['ms']
                    . ' ms, Meldung verarbeitet („' . $e['result'] . '“, Signatur ' . ($e['sig'] ?? '-') . ').');
                return;
            }
        }
        usleep(250000);
    }
    flash('ok', 'Webhook-Adresse antwortet (HTTP 200 nach ' . $r['ms'] . ' ms), Protokolleintrag folgt.');
}

/**
 * Prüft, ob die Bridge diese App erreichen würde: Test-Meldung über http an die eigene Bridge-Adresse
 * (ohne Push), Weiterleitungen werden nicht verfolgt. Ergebnis landet in state.php → „bridge_http“.
 */
function bridge_check(): void
{
    $url = bridge_url((string)config()['secrets']['bridge_key']);
    $start = microtime(true);
    $ts = DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $start))->format('Y-m-d\TH:i:s.v\Z');
    $body = (string)json_encode(['_test' => true, 'deviceType' => 2, 'nukiId' => 0, 'mode' => 3, 'state' => 1,
        'stateName' => 'online', 'ringactionTimestamp' => $ts, 'ringactionState' => true]);
    $r = http_request('POST', $url, ['Content-Type: application/json'], $body, 10);
    $result = ['url' => $url, 'at' => date('c'), 'code' => $r['code'], 'error' => substr($r['error'], 0, 200),
        'redirect' => $r['code'] >= 300 && $r['code'] < 400, 'ok' => $r['code'] === 200];
    store_update('state', function (array &$st) use ($result) {
        $st['bridge_http'] = $result;
    });
}

// ------------------------------------------------------------------ Hauptseite

/**
 * $check/$token/$notice: Ergebnis einer Nuki-Aktion. Der Token wird nur in dieser Antwort
 * wieder ins Feld gesetzt, nicht gespeichert.
 */
function ui_dashboard(?array $check = null, string $token = '', ?array $notice = null, ?array $update = null): void
{
    if (strlen((string)config()['secrets']['bridge_key']) < 32) {
        ensure_secrets(); // Installationen vor 2.4.0: Bridge-Schlüssel nachrüsten
    }
    $cfg = config();
    $s = $cfg['settings'];
    $n = $cfg['nuki'];
    $st = store_read('state') ?? [];
    $log = read_events(30);
    $sounds = pushover_sounds($cfg);
    $pushoverOk = pushover_configured($cfg);
    $hookOk = $n['notification_id'] !== '';
    $events = (array)$n['events'];
    $eventText = $events !== [] ? implode(' + ', array_map(fn($e) => NUKI_EVENT_LABELS[$e] ?? $e, $events)) : 'Klingeln';
    $withOpen = $events === [] || in_array('open', $events, true);
    $withState = in_array('smartlock', $events, true);
    $check ??= store_read('nuki-check'); // letzte Prüfung, auch ohne Token sichtbar
    $draft = flash_cookie()['d']; // nach „Test“: ungespeicherte Werte einmal wieder anzeigen
    $f = is_array($draft) ? array_replace($s, array_intersect_key($draft, $s)) : $s;

    $lastReal = null;
    foreach ($log as $e) {
        if (empty($e['test']) && isset($e['event_time']) && ($e['result'] ?? '') === 'gesendet') {
            $lastReal = $e;
            break;
        }
    }
    $bridgeLast = null;
    foreach (read_events(200) as $e) {
        if (($e['source'] ?? '') === 'Bridge' && empty($e['test']) && !in_array($e['result'] ?? '', ['falsche Adresse', 'Abruf ohne Meldung'], true)) {
            $bridgeLast = $e;
            break;
        }
    }
    $sigText = match ($s['signature_mode']) {
        'on'    => ['ok', 'immer erzwungen'],
        'off'   => ['warn', 'aus'],
        default => !empty($st['signature_seen'])
            ? ['ok', 'erzwungen – Nuki signiert (seit ' . fmt_time((string)($st['signature_seen_at'] ?? '')) . ')']
            : ['', 'automatisch – noch offen, Nuki hat bisher keine signierte Meldung geschickt'],
    };

    $status = status_row('Pushover', $pushoverOk ? 'ok' : 'bad', $pushoverOk ? 'eingerichtet' : 'fehlt – unten eintragen')
        . status_row('Nuki Bridge', $bridgeLast ? 'ok' : '', $bridgeLast
            ? 'meldet sich – zuletzt ' . fmt_time((string)$bridgeLast['ts']) . ' („' . ($bridgeLast['result'] ?? '') . '“)'
            : 'noch keine Meldung – siehe „Weg B: Nuki Bridge“')
        . status_row('Nuki-Webhook', $hookOk ? 'ok' : ($bridgeLast ? '' : 'bad'), $hookOk
            ? 'angelegt für „' . $n['opener_name'] . '“ · ' . $eventText . ' (seit ' . $n['registered_at'] . ')'
            : ($bridgeLast ? 'nicht angelegt – nicht nötig, die Bridge meldet' : 'nicht angelegt – unten verbinden'))
        . status_row('Letztes Klingeln', '', !empty($st['last_ring'])
            ? fmt_time(iso((float)$st['last_ring'])) . (($st['last_ring_source'] ?? '') === 'Bridge' ? ' · über die Bridge' : '')
                . ($lastReal && $lastReal['delay_s'] !== null ? ' · bis Server ' . number_format((float)$lastReal['delay_s'], 1, ',', '') . ' s' : '')
            : 'noch keins')
        . status_row('Signaturprüfung', $sigText[0], $sigText[1])
        . status_row('Datenordner', data_dir_in_webroot() ? 'warn' : 'ok', data_dir_display()
            . (data_dir_in_webroot() ? ' – liegt im App-Ordner: beim Update data/ nicht löschen'
                : ' – außerhalb des Web-Ordners, Updates überschreiben nichts'))
        . status_row('Server', function_exists('fastcgi_finish_request') ? 'ok' : 'warn', 'PHP ' . PHP_VERSION
            . (function_exists('fastcgi_finish_request') ? ' · schnelle Antwort an Nuki' : ' · ohne PHP-FPM (etwas langsamer)')
            . (function_exists('curl_init') ? '' : ' · ohne cURL'));

    $mode = !$s['enabled'] ? 'off' : ((int)$s['pushover_priority'] >= 1 ? 'high' : 'normal');
    $modeBtn = fn(string $m, string $label) => '<button name="a" value="mode_' . $m . '"' . ($m === $mode ? ' class="on" aria-pressed="true"' : ' aria-pressed="false"') . '>' . $label . '</button>';
    $html = '
<section id="mode">
  <h2>Push beim Klingeln</h2>
  <form method="post" action="#mode" class="seg">' . csrf_field() . $modeBtn('off', '🔕 Aus') . $modeBtn('normal', '🔔 Normal') . $modeBtn('high', '📣 Wichtig') . '</form>
  <p class="hint">' . ['off' => 'Kein Push. Das Klingeln steht nur im Protokoll.', 'normal' => 'Push mit Ton.',
        'high' => 'Laut, auch bei Stummschalter und Fokus.'][$mode] . '</p>
  <details><summary class="hint">Am iPhone einstellen</summary><ul class="hint">
    <li>Für „Wichtig“: Pushover-App → Einstellungen → „Critical Alerts“ für High Priority einschalten.</li>
    <li>Vorlesen über AirPods: iPhone-Einstellungen → Mitteilungen → „Mitteilungen ankündigen“, dort Pushover einschalten (Apple-Einstellung, gilt für alle Stufen).</li>
  </ul></details>
</section>

<section id="status">
  <h2>Status</h2>
  <table class="status">' . $status . '</table>
  <details class="secret"><summary>Webhook-Adresse (Nuki Web) <span class="tag">GEHEIM</span></summary>
    <input type="text" readonly value="' . h(webhook_url((string)$cfg['secrets']['webhook_key'])) . '">
    <p class="hint">An diese Adresse schickt Nuki bei jedem Klingeln eine Meldung, die App sendet daraufhin den Push.
    „Webhook anlegen“ übergibt sie automatisch an Nuki, eintragen musst du sie nirgends. Wer sie kennt, könnte
    falsche Pushes auslösen, aber keine Tür öffnen. Neu erzeugen: Häkchen „neue Webhook-Adresse“ beim Anlegen.</p>
    <form method="post" class="actions">' . csrf_field() . '<button name="a" value="self_test" class="secondary">Webhook-Adresse testen</button></form>
    <p class="hint">Schickt eine Test-Meldung, wie Nuki sie schickt, an diese Adresse und prüft, ob sie ankommt und
    verarbeitet wird. Es kommt kein Push (den testest du unter „Klingelton ausprobieren“). Nuki selbst ist nicht beteiligt;
    ob Nuki beim Klingeln sendet, zeigt „Nur prüfen“ unter Nuki.</p>
  </details>
</section>

<section id="settings">
  <h2>Benachrichtigung</h2>
  <form method="post">' . csrf_field() . '
    <button name="a" value="save_settings" class="default-submit" tabindex="-1" aria-hidden="true">Speichern</button>
    <div class="row">
      <div><label>Titel</label><input type="text" name="title" maxlength="100" value="' . h($f['title']) . '"></div>
      <div><label>Text <span class="hint">{zeit} = Uhrzeit des Klingelns</span></label><input type="text" name="message" maxlength="250" value="' . h($f['message']) . '"></div>
    </div>
    <div class="row">
      <div><label>Klingelton</label><div class="combo">' . select('pushover_sound', $sounds, (string)$f['pushover_sound'])
        . '<button name="a" value="test_push" class="secondary">Test</button></div></div>
      <div><label>Gültigkeit (Minuten) <span class="hint">nicht zugestellte Pushes verfallen; 0 = nie</span></label>
        <input type="number" name="pushover_ttl_minutes" min="0" max="1440" value="' . (int)$f['pushover_ttl_minutes'] . '"></div>
    </div>
    <p class="hint">„Test“ schickt einen Push mit den Werten im Formular und der Stufe oben. Übernommen wird erst mit „Speichern“.</p>
    <div class="row">
      <div><label>Entprellen (Sekunden) <span class="hint">weiteres Klingeln → kein neuer Push</span></label>
        <input type="number" name="debounce_seconds" min="0" max="300" value="' . (int)$f['debounce_seconds'] . '"></div>
      <div><label>Zeitzone</label><input type="text" name="timezone" value="' . h($f['timezone']) . '"></div>
    </div>
    <div class="row">
      <div><label>Signaturprüfung <span class="hint">nur Nuki Web</span></label>' . select('signature_mode', [
            'auto' => 'Automatisch (empfohlen)', 'on' => 'Immer erzwingen', 'off' => 'Aus'], (string)$f['signature_mode']) . '</div>
    </div>
    <p class="hint">„Automatisch“ lehnt unsignierte Meldungen ab, sobald einmal eine signierte von Nuki Web kam. Einfach so lassen.</p>
    <div class="actions"><button name="a" value="save_settings">Speichern</button></div>
  </form>
</section>

<section id="pushover" class="secret">
  <h2>Pushover-Zugang <span class="tag">GEHEIM</span></h2>
  <p class="hint">pushover.net: Konto anlegen, App fürs iPhone (einmalig 4,99 €). <b>User Key</b> steht oben rechts im Dashboard; unter „Create an Application/API Token“ eine App „Haustür“ anlegen → <b>API Token</b>. Eigene Töne (z. B. ein Ding-Dong) unter „Your Custom Sounds“ hochladen – sie erscheinen dann oben in der Auswahl.</p>
  <form method="post" autocomplete="off">' . csrf_field() . '
    <input type="hidden" name="a" value="save_pushover">
    <div class="row">
      <div><label>User Key</label>' . secret_input('pushover_user', (string)$cfg['secrets']['pushover_user'], 'maxlength="30" placeholder="30 Zeichen"') . '</div>
      <div><label>API Token</label>' . secret_input('pushover_token', (string)$cfg['secrets']['pushover_token'], 'maxlength="30" placeholder="30 Zeichen"') . '</div>
    </div>
    <div class="actions"><button>Prüfen &amp; speichern</button></div>
  </form>
</section>

<section id="nuki">
  <h2>Nuki verbinden</h2>
  <p class="hint">In <b>Nuki Web</b> (web.nuki.io) unter <b>API</b> einen API-Token mit genau diesen Rechten erzeugen:
  „Geräte anzeigen“, „Protokoll ansehen und Benachrichtigungen erhalten“, „Mitteilungen anzeigen und verwalten“.
  Damit lässt sich keine Tür öffnen. Der Token wird nur für die gewählte Aktion benutzt und <b>nicht gespeichert</b> –
  danach in Nuki Web wieder löschen.</p>
  <form method="post" action="#nuki" autocomplete="off">' . csrf_field() . '
    <label>Nuki-API-Token <span class="tag">GEHEIM</span> <span class="hint">für jede Aktion nötig; nach „Nur prüfen“ bleibt er stehen, sonst wird das Feld geleert</span></label>
    ' . secret_input('token', $token) . '
    <div class="row">
      <div><label>Opener-ID <span class="hint">nur nötig bei mehreren Openern</span></label>
        <input type="text" name="opener_id" inputmode="numeric" value="' . ($n['opener_id'] ? (int)$n['opener_id'] : '') . '"></div>
      <div>
        <label class="check spaced"><input type="checkbox" name="events[]" value="open"' . ($withOpen ? ' checked' : '') . '> auch „Öffnen“ melden – nötig im Dauermodus / Ring to Open</label>
        <label class="check"><input type="checkbox" name="events[]" value="smartlock"' . ($withState ? ' checked' : '') . '> auch „Gerätestatus“ melden – Test, falls sonst nichts ankommt</label>
        <label class="check"><input type="checkbox" name="rotate"> neue Webhook-Adresse + neues Secret erzeugen</label>
      </div>
    </div>
    <div class="actions">
      <button name="a" value="nuki_register">Webhook anlegen / erneuern</button>
      <button name="a" value="nuki_check" class="secondary">Nur prüfen</button>
      <button name="a" value="nuki_unregister" class="danger">Webhook entfernen</button>
    </div>
    ' . ($notice !== null ? '<div class="flash ' . h($notice[0]) . '">' . h($notice[1]) . '</div>' : '')
      . ($check !== null ? render_check($check) : '') . '
  </form>
</section>

' . render_bridge($cfg) . '

<section id="log">
  <h2>Protokoll <span class="hint">letzte 30 Meldungen, neueste oben</span></h2>
  <form method="post" action="#log" class="actions top">' . csrf_field() . '
    <button name="a" value="refresh_log" class="secondary small">Aktualisieren</button>
    <button name="a" value="clear_log" class="danger small">Leeren</button>
  </form>
  ' . render_events($log) . '
  <p class="hint">„bis Server“ = Klingeln bis Eingang hier (aufs iPhone meist &lt; 1 s mehr) · „ignoriert“ = Zustandsänderung, kein Klingeln.</p>
</section>

' . render_stored_data($cfg) . '

<section id="account">
  <h2>Konto</h2>
  <form method="post">' . csrf_field() . '
    <input type="hidden" name="a" value="change_password">
    <input type="text" name="username" value="admin" autocomplete="username" hidden>
    <div class="row">
      <div><label>Aktuelles Passwort</label><input type="password" name="current" autocomplete="current-password" required></div>
      <div></div>
      <div><label>Neues Passwort</label><input type="password" name="new" minlength="' . PASSWORD_MIN . '" autocomplete="new-password" required></div>
      <div><label>Wiederholen</label><input type="password" name="new2" minlength="' . PASSWORD_MIN . '" autocomplete="new-password" required></div>
    </div>
    <div class="actions"><button>Passwort ändern</button></div>
  </form>
  <form method="post" class="actions">' . csrf_field() . '
    <button name="a" value="logout" class="secondary">Abmelden</button>
    <button name="a" value="logout_all" class="secondary">Auf allen Geräten abmelden</button>
  </form>
</section>';
    $html .= render_update($update) . '
<section id="anleitung">
  <details><summary><h2>Anleitung</h2> <span class="hint">README – zum Aufklappen tippen</span></summary>
  <div class="doc">' . docs_html() . '</div></details>
</section>';
    page('Haustür-Klingel', $html, true);
}

function render_events(array $events): string
{
    if ($events === []) {
        return '<p>Noch keine Meldungen. Nach dem Einrichten einmal klingeln.</p>';
    }
    $out = '<div class="events">';
    foreach ($events as $e) {
        $push = $e['push'] ?? null;
        $cls = in_array($e['result'] ?? '', ['gesendet', 'Test empfangen'], true) ? 'ok'
            : (in_array($e['result'] ?? '', ['entprellt', 'doppelt', 'pausiert', 'Abruf ohne Meldung', 'ignoriert'], true) ? '' : 'bad');
        $line = fmt_time((string)($e['ts'] ?? '')) . (!empty($e['source']) ? ' · ' . h($e['source']) : '')
            . ' · <span class="' . $cls . '">' . h($e['result'] ?? '?') . '</span>'
            . (!empty($e['test']) ? ' (Test)' : '')
            . (!empty($e['event']) ? ' · ' . h($e['event']) : '')
            . (isset($e['delay_s']) ? ' · bis Server ' . number_format((float)$e['delay_s'], 1, ',', '') . ' s' : '')
            . (isset($e['sig']) ? ' · Signatur ' . h($e['sig']) : '')
            . (isset($push['http']) ? ' · Pushover ' . (int)$push['http'] . ' in ' . (int)$push['ms'] . ' ms' : '');
        $headers = array_filter((array)($e['headers'] ?? []), fn($k) => preg_match('/nuki|user-agent|content-type/', (string)$k) === 1, ARRAY_FILTER_USE_KEY);
        $out .= '<details><summary>' . $line . '</summary><pre>'
            . h(json_encode(array_filter(['method' => $e['method'] ?? null, 'key' => $e['key'] ?? null, 'body' => $e['body'] ?? '',
                'headers' => $headers, 'ip' => $e['ip'] ?? '', 'push' => $push], fn($v) => $v !== null),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
            . '</pre></details>';
    }
    return $out . '</div>';
}

function render_check(array $c): string
{
    $rows = '';
    foreach ($c['devices'] as $d) {
        $rows .= '<tr><td>' . h($d['smartlockId'] ?? '') . '</td><td>' . h(NUKI_DEVICE_TYPES[(string)($d['type'] ?? '')] ?? 'Typ ' . ($d['type'] ?? '?'))
            . '</td><td>' . h($d['name'] ?? '') . '</td></tr>';
    }
    $html = '<div class="check-result"><p class="hint">Stand der letzten Prüfung: <b>' . h(fmt_time((string)($c['time'] ?? ''))) . '</b>'
        . ' – aktualisieren mit Token und „Nur prüfen“. Gespeichert wird nur dieses Ergebnis, nie der Token.</p>'
        . '<h3>Geräte im Nuki-Konto</h3><table><tr><th>ID</th><th>Typ</th><th>Name</th></tr>' . $rows . '</table>';

    if ($c['opener']) {
        $rows = '';
        $rings = 0;
        foreach ($c['log'] as $l) {
            $rings += (int)($l['action'] ?? 0) === 224 ? 1 : 0;
            $ol = (array)($l['openerLog'] ?? []);
            $mode = !empty($ol['activeCm']) ? ' · Dauermodus' : (!empty($ol['activeRto']) ? ' · Ring to Open' : '');
            $rows .= '<tr><td>' . fmt_time((string)($l['date'] ?? '')) . '</td><td>' . h(NUKI_ACTIONS[(string)($l['action'] ?? '')] ?? 'Aktion ' . ($l['action'] ?? '?'))
                . '</td><td>' . h(NUKI_TRIGGERS[(string)($l['trigger'] ?? '')] ?? '') . (($l['name'] ?? '') !== '' ? ' · ' . h($l['name']) : '') . h($mode) . '</td></tr>';
        }
        $html .= '<h3>Protokoll „' . h($c['opener']['name'] ?? '') . '“ – letzte ' . count($c['log']) . ' Einträge, davon ' . $rings . '× Klingeln</h3>'
            . '<table><tr><th>Zeit</th><th>Ereignis</th><th>Auslöser</th></tr>' . $rows . '</table>';
    }

    $names = array_column($c['devices'], 'name', 'smartlockId');
    $current = nuki_current_phone($c['notifications']);
    $items = '';
    foreach ($c['notifications'] as $x) {
        $targets = [];
        foreach ((array)($x['settings'] ?? []) as $set) {
            $targets[] = (isset($set['smartlockId']) ? ($names[$set['smartlockId']] ?? 'ID ' . $set['smartlockId']) : 'alle Geräte')
                . ': ' . implode(', ', (array)($set['triggerEvents'] ?? []));
        }
        $id = (string)($x['notificationId'] ?? '');
        $own = in_array($id, $c['own_ids'], true);
        $os = (int)($x['os'] ?? -1);
        [$hintCls, $hintText] = nuki_target_hint($x, $own, $current);
        $items .= '<li>' . h(NUKI_OS[(string)($x['os'] ?? '')] ?? 'os ' . ($x['os'] ?? '?')) . ($os === 2 ? '' : ' (Nuki-App)')
            . ' · Status ' . h(NUKI_NOTIFICATION_STATUS[(string)($x['status'] ?? '')] ?? '?')
            . ' · zuletzt aktiv ' . h(fmt_time((string)($x['lastActiveDate'] ?? '')))
            . ($own ? ' · <b class="ok">diese Installation</b>' : '')
            . '<br><span class="hint">Ereignisse: ' . h($targets !== [] ? implode(' | ', $targets) : 'keine') . '</span>'
            . '<br><code>' . h((string)($x['pushId'] ?? '')) . '</code>'
            . '<br><span class="' . $hintCls . '">→ ' . h($hintText) . '</span>'
            . ($id !== '' ? '<br><button name="a" value="nuki_delete:' . h($id) . '" class="danger small">Bei Nuki löschen</button>' : '')
            . '</li>';
    }
    $html .= '<h3>Registrierte Push-Ziele bei Nuki</h3>'
        . '<p class="hint">Alle Ziele, an die Nuki Mitteilungen schickt; in Nuki Web nicht sichtbar. „iOS/Android“ = die Nuki-App '
        . 'auf einem Handy (jede Installation, jeder Reset legt einen neuen Eintrag an, alte bleiben liegen). „Webhook“ = eine '
        . 'Adresse wie diese App. Die Einträge hängen am Nuki-Konto, nicht am Token. Alte Webhooks dieser Installation löscht '
        . '„Webhook anlegen“ selbst. Ein gelöschter Nuki-App-Eintrag des aktuellen Handys meldet sich beim nächsten Öffnen der App meist neu an.</p>' . ($items !== '' ? '<ul class="targets">' . $items . '</ul>'
            : '<p>Keine – auch kein iPhone für die Nuki-App-Pushes registriert.</p>');
    return $html . check_diagnosis($c) . '</div>';
}

// ------------------------------------------------------------------ Bausteine

/**
 * Weg B als geführter Ablauf: Es erscheint nur, was gerade dran ist.
 * Der API-Token der Bridge geht nie an diesen Server: Das Token-Formular öffnet die Anfrage direkt aus dem Browser
 * (im Heim-WLAN) an die Bridge. Die Antwort der Bridge darf die Seite nicht lesen (https-Seite, http-Bridge, kein CORS),
 * darum erscheint sie in einem kleinen Fenster; ob das Eintragen geklappt hat, sieht die App an der ersten Meldung.
 */
function render_bridge(array $cfg): string
{
    $b = $cfg['bridge'];
    $url = bridge_url((string)$cfg['secrets']['bridge_key']);
    [$ip, $port] = bridge_host($b);
    $base = $ip !== '' ? 'http://' . $ip . ':' . $port : '';
    $st = store_read('state') ?? [];
    $chk = (array)($st['bridge_http'] ?? []);
    $chk = ($chk['url'] ?? '') === $url ? $chk : []; // Test gilt nur für die aktuelle Adresse
    $redirect = !empty($chk['redirect']);
    $ready = $base !== '' && $chk !== [] && !$redirect; // auch wenn sich der Server nicht selbst erreicht: weitermachen
    $seen = (int)($st['bridge_seen'] ?? 0);
    $rang = null;
    $keyless = false;
    $latest = true;
    foreach (read_events(200) as $e) {
        if (($e['source'] ?? '') !== 'Bridge' || !empty($e['test'])) {
            continue;
        }
        $r = (string)($e['result'] ?? '');
        if ($latest && $r === 'ohne Schlüssel' && empty($b['path_style'])) {
            $keyless = true; // nur die jüngste echte Bridge-Meldung zählt
        }
        $latest = false;
        if ($seen === 0 && !in_array($r, ['falsche Adresse', 'Abruf ohne Meldung', 'ohne Schlüssel'], true)) {
            $seen = (int)strtotime((string)$e['ts']); // Meldungen von vor 2.5.0
        }
        if (in_array($r, ['gesendet', 'entprellt', 'doppelt', 'pausiert', 'Pushover fehlt', 'Push-Fehler'], true)) {
            $rang = $e;
            break;
        }
    }
    $host = (string)parse_url(app_base_url(), PHP_URL_HOST);
    $retest = '<form method="post" action="#bridge" class="actions">' . csrf_field() . '<button name="a" value="bridge_test" class="secondary small">Erneut prüfen</button></form>';

    $howto = 'Nuki-App → <i>Geräte verwalten</i> → <i>Zubehör</i> „Bridge“ → <i>Bridge verwalten</i> → auf <b>Bridge</b> tippen → <b>HTTP-API</b> einschalten.
      Danach die Bridge-Einstellungen verlassen, sonst antwortet die Bridge nicht.';

    $ipForm = '<form method="post" action="#bridge">' . csrf_field() . '
      <div class="row">
        <div><label>IP-Adresse der Bridge <span class="hint">steht unter HTTP-API</span></label><input type="text" name="bridge_ip" maxlength="100" placeholder="192.168.178.40" autocomplete="off" spellcheck="false" value="' . h($ip) . '"></div>
        <div><label>Port</label><input type="number" name="bridge_port" min="1" max="65535" value="' . $port . '"></div>
      </div>
      <div class="actions"><button name="a" value="save_bridge">Speichern und prüfen</button></div></form>';

    if ($chk === []) {
        $checkHtml = '';
    } elseif ($redirect) {
        $checkHtml = '<div class="flash bad"><b>Dein Webspace leitet http auf https um.</b> Dem folgt die Bridge nicht. So schaltest du das ab:<ol>
          <li>In der Verwaltung deines Webspace die Domain <b>' . h($host) . '</b> öffnen, Bereich SSL/TLS bzw. Hosting-Einstellungen.</li>
          <li>„HTTP auf HTTPS umleiten“ ausschalten (auch „HTTPS erzwingen“ oder „permanente 301-Weiterleitung“). Das Zertifikat bleibt an.</li>
          <li>Eine eigene Weiterleitung in einer <code>.htaccess</code> im Web-Ordner entfernen.</li></ol>
          Die Weboberfläche bleibt trotzdem nur über https erreichbar.' . $retest . '</div>';
    } elseif (!empty($chk['ok'])) {
        $checkHtml = '<p class="ok">✓ Diese App ist für die Bridge über http erreichbar.</p>';
    } elseif ((int)($chk['code'] ?? 0) === 0) {
        $checkHtml = '<p class="hint">Nicht prüfbar, der Server erreicht sich nicht selbst. Einfach weitermachen.</p>';
    } else {
        $checkHtml = '<div class="flash bad">Test über http: HTTP ' . (int)$chk['code'] . ' – so käme die Bridge nicht durch. Hosting-Einstellungen der Domain prüfen.' . $retest . '</div>';
    }

    // Token-Formular direkt an die Bridge. Jeder Knopf bringt per formaction nur seine eigenen Parameter mit (geht auch ohne JavaScript).
    $panel = '';
    if ($base !== '') {
        $remove = '';
        foreach ([0, 1, 2] as $id) {
            $remove .= '<button name="id" value="' . $id . '" formaction="' . h($base . '/callback/remove') . '" data-kind="remove" class="danger small">' . $id . '</button>';
        }
        $panel = '
    <form id="bridge-form" method="get" action="' . h($base . '/callback/list') . '" target="nn_bridge" rel="noopener noreferrer" autocomplete="off"
      data-poll="' . h(app_base_url() . '?poll=bridge') . '" data-seen="' . $seen . '" data-list="' . h($base . '/callback/list') . '">
      <button formaction="' . h($base . '/callback/list') . '" data-kind="list" class="default-submit" tabindex="-1" aria-hidden="true">Liste</button>
      <p class="flash note"><b>Nur im WLAN der Bridge</b> – zu Hause, nicht über Mobilfunk.</p>
      <label>API-Token der Bridge <span class="hint">geht nur an die Bridge, wird nicht gespeichert</span></label>
      ' . secret_input('token', '', 'required placeholder="aus der Nuki-App"') . '
      <div class="actions">
        <button name="url" value="' . h($url) . '" formaction="' . h($base . '/callback/add') . '" data-kind="add">Eintragen</button>
        <button formaction="' . h($base . '/callback/list') . '" data-kind="list" class="secondary">Liste anzeigen</button>
      </div>
      <div class="actions sub"><span class="hint">Eintrag entfernen, Nr.:</span>' . $remove . '</div>
      <div id="bridge-msg" aria-live="polite">
        <div class="flash note" data-msg="add" hidden><b>Warte auf die Bridge …</b> Zum Bestätigen in der Nuki-App den Dauermodus kurz aus- und wieder einschalten.</div>
        <div class="flash ok" data-msg="ok" hidden>✓ Eingetragen – die Bridge meldet sich.</div>
        <div class="flash bad" data-msg="timeout" hidden><b>Keine Meldung von der Bridge.</b> Im kleinen Fenster nachsehen:<ul>
          <li><i>HTTP 401</i> → Token falsch</li>
          <li>lädt nicht → anderes WLAN, IP/Port falsch oder Nuki-App noch in den Bridge-Einstellungen</li>
          <li>Liste ohne diese App → nicht eingetragen (höchstens 3 Einträge)</li></ul>
          <div class="actions"><button type="button" data-act="wait" class="secondary small">Weiter warten</button></div></div>
        <div class="flash" data-msg="list" hidden>Die Liste steht im kleinen Fenster. Diese App ist der Eintrag mit <code>' . h($host) . '</code>, die Nummer (<code>id</code>) brauchst du zum Entfernen.</div>
        <div class="flash" data-msg="remove" hidden>Gesendet. Im kleinen Fenster erscheint gleich die aktuelle Liste.</div>
        <div class="flash bad" data-msg="blocked" hidden>Fenster blockiert – Pop-ups für diese Seite erlauben.</div>
      </div>
      <p class="hint">Die Bridge antwortet in einem kleinen Fenster.</p>
    </form>';
    }

    if ($keyless) {
        $main = '<p class="flash bad">Die Bridge lässt den Teil der Adresse nach „?“ weg. Unter „Weitere Einstellungen“ „Adresse ohne ?“ ankreuzen,
          dann die App neu eintragen und den alten Eintrag entfernen.</p>';
    } else {
        $main = '';
    }
    if ($rang !== null && !$keyless) {
        $main .= '<p class="ok">✓ Läuft – letztes Klingeln über die Bridge: ' . h(fmt_time((string)$rang['ts'])) . '</p>
  <details><summary>Bridge verwalten</summary>' . $ipForm . $checkHtml . ($ready ? '<h3>Einträge der Bridge</h3>' . $panel : '') . '</details>';
    } else {
        $step = fn(string $cls, string $title, string $body = '') => '<li class="' . $cls . '"><b>' . $title . '</b>' . ($body !== '' ? '<div>' . $body . '</div>' : '') . '</li>';
        $main .= '<ol class="steps">'
            . ($ip === ''
                ? $step('', 'HTTP-API der Bridge einschalten', $howto)
                : $step('done', '✓ HTTP-API der Bridge eingeschaltet'))
            . ($ready
                ? $step('done', '✓ Bridge ' . h($ip . ':' . $port), '<details><summary class="hint">ändern</summary>' . $ipForm . $checkHtml . '</details>')
                : $step('', 'IP-Adresse und Port eintragen', $ipForm . $checkHtml))
            . (!$ready ? $step('todo', 'App bei der Bridge eintragen')
                : ($seen > 0
                    ? $step('done', '✓ Bei der Bridge eingetragen', '<details><summary class="hint">Einträge verwalten</summary>' . $panel . '</details>')
                    : $step('', 'App bei der Bridge eintragen', $panel)))
            . ($ready && $seen > 0 ? $step('', 'Klingeln', 'Einmal unten klingeln. Kommt der Push, steht hier „Läuft“.') : $step('todo', 'Klingeln'))
            . '</ol>';
    }

    return '
<section id="bridge">
  <h2>Weg B: Nuki Bridge</h2>
  <p class="hint">Die Bridge meldet das Klingeln direkt aus deinem WLAN an diese App, ohne Nuki Web.</p>
  ' . $main . '
  <details><summary>Weitere Einstellungen</summary>
    <form method="post" action="#bridge">' . csrf_field() . '
      <label class="check"><input type="checkbox" name="push_on_open"' . (!empty($b['push_on_open']) ? ' checked' : '') . '> Push schon beim Öffnen im Dauermodus (empfohlen)</label>
      <p class="hint">Die Bridge meldet das Öffnen 1–3 s vor dem Klingeln, der Push kommt so früher. Abschalten, falls auch Öffnen per App pusht.</p>
      <label class="check"><input type="checkbox" name="path_style"' . (!empty($b['path_style']) ? ' checked' : '') . '> Adresse ohne „?“ (<code>index.php/bridge/…</code>)</label>
      <p class="hint">Nur nötig, wenn hier ein Hinweis dazu erscheint.</p>
      <div class="actions"><button name="a" value="save_bridge_opts" class="secondary">Speichern</button></div>
    </form>
    <details class="secret"><summary>Adresse dieser App für die Bridge <span class="tag">GEHEIM</span></summary>
      <input type="text" readonly value="' . h($url) . '">
      <p class="hint">Mit http, weil die Bridge kein https kann. Wer sie kennt, kann falsche Pushes auslösen, aber keine Tür öffnen.</p>
      <form method="post" action="#bridge" class="actions">' . csrf_field() . '<button name="a" value="bridge_rotate" class="danger small">Neue Adresse erzeugen</button></form>
    </details>
  </details>
</section>';
}

/** IP und Port der Bridge aus den Einstellungen (auch das alte Format „ip:port“ aus 2.4.0). @return array{0:string,1:int} */
function bridge_host(array $b): array
{
    $ip = (string)($b['ip'] ?? '');
    $port = (int)($b['port'] ?? 0);
    if (preg_match('/^(.+):(\d{1,5})$/', $ip, $m)) {
        [$ip, $port] = [$m[1], (int)$m[2]];
    }
    return [$ip, $port >= 1 && $port <= 65535 ? $port : 8080];
}

/**
 * Textfeld mit verdecktem Inhalt und „zeigen“-Schalter im Feld. Ohne JavaScript und bewusst
 * kein Passwort-Feld, damit der Schlüsselbund nicht fragt. Browser ohne Verdeck-Funktion zeigen den Text.
 */
function secret_input(string $name, string $value, string $attrs = ''): string
{
    static $n = 0;
    $id = 'reveal-' . (++$n);
    return '<div class="sf"><input type="checkbox" id="' . $id . '" class="reveal">'
        . '<input type="text" class="masked" name="' . h($name) . '" value="' . h($value) . '" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false"' . ($attrs !== '' ? ' ' . $attrs : '') . '>'
        . '<label for="' . $id . '" class="eye"><span class="show">zeigen</span><span class="hide">verbergen</span></label></div>';
}


function render_update(?array $u): string
{
    $inst = update_installed();
    $since = $inst['installed_at'] !== '' ? ' · per Update installiert ' . fmt_time((string)$inst['installed_at']) : ' · von Hand hochgeladen';
    $result = '';
    $install = '';
    if (isset($u['error'])) {
        $result = '<div class="flash bad">' . h($u['error']) . '</div>';
    } elseif (isset($u['info'])) {
        $i = $u['info'];
        $same = $inst['sha'] !== '' ? $inst['sha'] === $i['sha'] : version_compare($i['version'], NN_VERSION, '<=');
        $result = '<div class="flash ' . ($same ? 'ok' : 'warn') . '">'
            . ($same ? 'Aktuell – auf GitHub ist Version ' : 'Neue Version auf GitHub: ') . h($i['version'])
            . ' · ' . h(fmt_time($i['date'])) . ' · „' . h($i['message']) . '“ (' . h(substr($i['sha'], 0, 7)) . ')</div>'
            . '<input type="hidden" name="sha" value="' . h($i['sha']) . '">';
        $install = '<button name="a" value="update_install"' . ($same ? ' class="secondary"' : '') . '>' . ($same ? 'Trotzdem neu installieren' : 'Jetzt aktualisieren') . '</button>';
    }
    $backup = is_file(update_backup_file());
    return '
<section id="update">
  <h2>Update</h2>
  <p>Installiert: <b>Version ' . h(NN_VERSION) . '</b>' . h($since) . '</p>
  <form method="post" action="#update">' . csrf_field() . $result . '
    <div class="actions">' . $install . '
      <button name="a" value="update_check" class="secondary">Nach Updates suchen</button>
      ' . ($u === null || isset($u['error']) ? '<button name="a" value="update_install" class="secondary">Neueste Version installieren</button>' : '') . '
      ' . ($backup ? '<button name="a" value="update_restore" class="danger">Vorherige Version wiederherstellen' . ($inst['previous'] !== '' ? ' (' . h($inst['previous']) . ')' : '') . '</button>' : '') . '
    </div>
  </form>
  <p class="hint">Lädt die neueste Version aus dem GitHub-Repository <a href="' . h(update_repo_url()) . '" target="_blank" rel="noopener noreferrer">' . h(UPDATE_REPO) . '</a>
  und ersetzt die App-Dateien. Einstellungen, Schlüssel und Protokoll bleiben erhalten, sie liegen im Datenordner.
  Die laufende Version wird vorher gesichert.</p>
</section>';
}

/** Alles, was die App speichert – Klartext im Klartext, das Passwort nur als Hinweis (Hash). */
function render_stored_data(array $cfg): string
{
    $sec = $cfg['secrets'];
    $n = $cfg['nuki'];
    $val = fn($v) => $v !== '' && $v !== null ? '<code>' . h((string)$v) . '</code>' : '<span class="hint">– leer –</span>';
    $row = fn(string $label, string $hint, string $value) => '<tr><td>' . h($label) . '<br><span class="hint">' . h($hint) . '</span></td><td>' . $value . '</td></tr>';
    $json = fn($d) => '<pre class="scroll">' . h((string)json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre>';

    $state = store_read('state') ?? [];
    if (isset($state['seen'])) {
        $state['seen'] = count((array)$state['seen']) . ' Fingerabdrücke zur Erkennung doppelter Meldungen';
    }
    $sounds = store_read('sounds');
    $pw = store_read('password') ?? [];
    $dir = h(data_dir_display());

    return '
<section id="data" class="secret">
  <details><summary><h2>Gespeicherte Daten</h2> <span class="tag">GEHEIM</span> <span class="hint">zum Aufklappen tippen</span></summary>
  <p class="hint">Alles, was die App speichert, liegt im Datenordner <code>' . $dir . '</code>. Was im Klartext gespeichert ist,
  steht hier im Klartext. Nur das Passwort ist als Hash gespeichert und lässt sich nicht anzeigen.
  Vor dem Teilen eines Screenshots alles mit <span class="tag">GEHEIM</span> zuklappen oder schwärzen.</p>

  <details open><summary><b>config.php – Schlüssel</b> <span class="tag">GEHEIM</span></summary>
  <table>'
        . $row('Webhook-Schlüssel', 'Teil der Webhook-Adresse, an die Nuki Web das Klingeln meldet', $val($sec['webhook_key']))
        . $row('Bridge-Schlüssel', 'Teil der Bridge-Adresse, an die die Nuki Bridge das Klingeln meldet', $val($sec['bridge_key']))
        . $row('Nuki-Secret', 'damit unterschreibt Nuki seine Meldungen (Signaturprüfung)', $val($sec['nuki_secret']))
        . $row('Sitzungs-Schlüssel', 'unterschreibt dein Login-Cookie; „Auf allen Geräten abmelden“ erzeugt einen neuen', $val($sec['session_key']))
        . $row('Pushover User Key', 'dein Pushover-Konto (Empfänger)', $val($sec['pushover_user']))
        . $row('Pushover API Token', 'deine Pushover-App „Haustür“ (Absender)', $val($sec['pushover_token']))
        . '</table></details>

  <details open><summary><b>config.php – Nuki-Verbindung und Bridge</b></summary>
  <table>'
        . $row('Opener', 'Gerät, für das der Webhook angelegt ist', $val($n['opener_id'] ? $n['opener_name'] . ' (ID ' . $n['opener_id'] . ')' : ''))
        . $row('Webhook-ID bei Nuki', 'zum Erneuern/Entfernen', $val($n['notification_id']))
        . $row('Angelegt', '', $val($n['registered_at']))
        . $row('Ereignisse', 'worauf Nuki meldet', $val(implode(', ', (array)$n['events'])))
        . $row('Nuki-API-Token', 'wird nie gespeichert', '<span class="hint">– nicht gespeichert –</span>')
        . $row('Bridge-IP und Port', 'Ziel der Formulare unter „Weg B“', $val(bridge_host($cfg['bridge'])[0] !== '' ? implode(':', bridge_host($cfg['bridge'])) : ''))
        . $row('Öffnen im Dauermodus melden', 'Bridge', $val(!empty($cfg['bridge']['push_on_open']) ? 'ja' : 'nein'))
        . $row('Adresse ohne „?“', 'Bridge', $val(!empty($cfg['bridge']['path_style']) ? 'ja' : 'nein'))
        . $row('API-Token der Bridge', 'wird nie gespeichert; das Formular unter „Weg B“ schickt ihn direkt an die Bridge', '<span class="hint">– nicht gespeichert –</span>')
        . '</table></details>

  <details open><summary><b>config.php – Einstellungen</b> <span class="hint">bearbeiten unter „Benachrichtigung“</span></summary>'
        . $json($cfg['settings']) . '</details>

  <details open><summary><b>password.php – Passwort</b></summary>
  <p>Nur als bcrypt-Hash gespeichert (nicht umkehrbar, daher nicht anzeigbar)'
        . (!empty($pw['changed']) ? ' · zuletzt geändert ' . h(fmt_time((string)$pw['changed'])) : '') . '.</p></details>

  <details open><summary><b>Weitere Dateien</b></summary>
  <p><code>events.php</code> = Protokoll (siehe oben) · <code>nuki-check.php</code> = letzte Prüfung bei Nuki (siehe unter Nuki) · <code>setup-code.php</code> = Einrichtungscode, nach der Einrichtung gelöscht
  · <code>sounds.php</code> = Tonliste von Pushover, ' . (is_array($sounds['sounds'] ?? null) ? count($sounds['sounds']) . ' Töne' : 'leer') . ', 24 h zwischengespeichert</p>
  <p><code>state.php</code> – Zustand für Entprellen und Signaturprüfung:</p>' . $json($state) . '
  <p><code>login-guard.php</code> – Fehlversuche beim Login (IP-Adressen, 15 Minuten):</p>' . $json(store_read('login-guard') ?? []) . '
  </details>
  </details>
</section>';
}

/** Kurzbefund: Kam das letzte Klingeln aus dem Nuki-Protokoll hier an – und liefert Nuki Web überhaupt? */
function check_diagnosis(array $c): string
{
    $first = function (int $action) use ($c): ?int {
        foreach ($c['log'] as $l) {
            if ((int)($l['action'] ?? 0) === $action) {
                return strtotime((string)($l['date'] ?? '')) ?: null;
            }
        }
        return null;
    };
    $ring = $first(224);
    $open = $first(3);
    $any = $web = 0; // letzte echte Meldung (egal woher) bzw. von Nuki Web
    $bridge = false;
    foreach (read_events(300) as $e) {
        if (!empty($e['test']) || !in_array($e['result'] ?? '', ['gesendet', 'entprellt', 'doppelt', 'pausiert', 'Pushover fehlt', 'Push-Fehler', 'leer', 'abgelehnt (Signatur)'], true)) {
            continue; // zählt nur, was als Meldung eines Ereignisses ankam
        }
        $t = (int)strtotime((string)($e['ts'] ?? ''));
        $any = max($any, $t);
        if (($e['source'] ?? '') === 'Bridge') {
            $bridge = true;
        } else {
            $web = max($web, $t);
        }
    }
    $bridgeHint = ' → <a href="#bridge">Weg B: Nuki Bridge</a>';
    if ($ring !== null && $any >= $ring - 30) {
        return '<p class="flash ok">Das letzte Klingeln (' . h(fmt_time(date('c', $ring))) . ') kam hier an.</p>';
    }

    $own = null;
    foreach ($c['notifications'] as $x) {
        if (in_array((string)($x['notificationId'] ?? ''), $c['own_ids'], true)) {
            $own = $x;
        }
    }
    if ($own === null) {
        return $bridge ? '<p class="hint">Kein Nuki-Webhook angemeldet – nicht nötig, die Bridge meldet.</p>'
            : '<p class="flash bad">Für diese Installation ist bei Nuki kein Webhook angemeldet → „Webhook anlegen“ oder <a href="#bridge">Weg B: Nuki Bridge</a>.</p>';
    }
    if ((int)($own['status'] ?? 0) === 2) {
        return '<p class="flash bad">Nuki führt den Webhook als FEHLGESCHLAGEN → neu anlegen und unten im Protokoll nach Fehlern schauen.</p>';
    }
    $events = [];
    foreach ((array)($own['settings'] ?? []) as $set) {
        $events = array_merge($events, (array)($set['triggerEvents'] ?? []));
    }
    $since = strtotime((string)config()['nuki']['registered_at']) ?: 0;
    $init = (int)($own['status'] ?? 0) === 0 ? ' Nuki führt ihn weiter als „init“, hat ihn also offenbar nie benutzt.' : '';

    // Öffnen ist angemeldet, kam aber nicht an → Nuki Web liefert an diesen Webhook gar nichts.
    if (in_array('open', $events, true) && $open !== null && $open >= $since && $web < $open - 30) {
        return '<div class="flash bad">Nuki Web liefert an diesen Webhook nichts: Um ' . h(fmt_time(date('c', $open)))
            . ' wurde der Opener geöffnet, angemeldet ist „Öffnen“, angekommen ist nichts.' . h($init)
            . ($bridge ? ' Die Bridge meldet sich bereits – den Webhook kannst du entfernen.' : $bridgeHint . '.') . '</div>';
    }
    if ($ring === null || $ring < $since) {
        return '<p class="hint">Seit dem Anlegen des Webhooks hat Nuki noch kein Klingeln protokolliert – einmal klingeln und erneut prüfen.</p>';
    }
    $msg = 'Nuki hat um ' . fmt_time(date('c', $ring)) . ' ein Klingeln protokolliert, hier kam aber nichts an. ';
    if (!in_array('open', $events, true)) {
        return '<p class="flash bad">' . h($msg . 'Webhook mit Häkchen „auch Öffnen melden“ erneuern: Im Dauermodus schickt Nuki die Klingel-Mitteilung offenbar nicht.') . '</p>';
    }
    return '<div class="flash bad">' . h($msg) . 'Test: Haustür einmal per Nuki-App öffnen und erneut prüfen. Kommt auch das nicht an, liefert Nuki Web an diesen Webhook nichts'
        . $bridgeHint . '.</div>';
}

function page(string $title, string $body, bool $nav = false): void
{
    $flashes = '';
    foreach (flash_take() as $f) {
        $div = '<div class="flash ' . h((string)($f[0] ?? '')) . '">' . h((string)($f[1] ?? '')) . '</div>';
        $pos = ($f[2] ?? '') !== '' ? strpos($body, '<section id="' . $f[2] . '"') : false;
        $end = $pos !== false ? strpos($body, '</h2>', $pos) : false;
        if ($end !== false) {
            $body = substr_replace($body, $div, $end + 5, 0); // direkt unter die Überschrift des Abschnitts
        } else {
            $flashes .= $div;
        }
    }
    $menu = $nav ? '<nav><a href="#mode">Push</a><a href="#status">Status</a><a href="#settings">Benachrichtigung</a><a href="#pushover">Pushover</a><a href="#nuki">Nuki</a><a href="#bridge">Bridge</a><a href="#log">Protokoll</a><a href="#data">Daten</a><a href="#account">Konto</a><a href="#update">Update</a><a href="#anleitung">Anleitung</a></nav>' : '';
    respond(200, '<!doctype html>
<html lang="de"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="color-scheme" content="light dark">
<title>' . h($title) . ' – Nuki Door-Opener Push</title>
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22%3E%3Ctext y=%22.9em%22 font-size=%2290%22%3E%F0%9F%94%94%3C/text%3E%3C/svg%3E">
<style nonce="' . h($GLOBALS['nn_nonce']) . '">' . CSS . '</style>
</head><body><main>
<header><h1>🔔 Nuki Door-Opener Push-Notification-Service</h1>' . $menu . '</header>
' . $flashes . $body . '
' . (str_contains($body, 'id="bridge-form"') ? '<script nonce="' . h($GLOBALS['nn_nonce']) . '">' . BRIDGE_JS . '</script>' : '') . '
<footer>Version ' . NN_VERSION . ($nav ? ' · <a href="#anleitung">Anleitung</a> · <a href="https://github.com/stecrz/nuki-opener-notifier" target="_blank" rel="noopener noreferrer">GitHub</a>' : '') . '</footer>
</main></body></html>', 'text/html; charset=utf-8');
}

function status_row(string $label, string $cls, string $text): string
{
    $icon = ['ok' => '✓ ', 'warn' => '⚠︎ ', 'bad' => '✗ '][$cls] ?? '';
    return '<tr><td>' . h($label) . '</td><td class="' . $cls . '">' . $icon . h($text) . '</td></tr>';
}

function select(string $name, array $options, string $current): string
{
    $html = '<select name="' . h($name) . '">';
    foreach ($options as $value => $label) {
        $html .= '<option value="' . h($value) . '"' . ((string)$value === $current ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    return $html . '</select>';
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function post(string $key): string
{
    $v = $_POST[$key] ?? '';
    return is_string($v) ? $v : '';
}

function fmt_time(string $iso): string
{
    if ($iso === '') {
        return '–';
    }
    try {
        $d = (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone(date_default_timezone_get()));
    } catch (Exception $e) {
        return h($iso);
    }
    return ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'][(int)$d->format('w')] . ' ' . $d->format('d.m. H:i:s');
}

function flash(string $type, string $msg): void
{
    $GLOBALS['nn_flash'][] = [$type, $msg];
}

/**
 * Nach POST immer umleiten (kein doppeltes Absenden beim Neuladen). Meldungen reisen im signierten
 * Cookie mit und erscheinen im Abschnitt $anchor, nicht oben auf der Seite.
 */
function redirect(string $anchor = '', string $query = ''): void
{
    $draft = $GLOBALS['nn_draft'] ?? null;
    if ((!empty($GLOBALS['nn_flash']) || $draft !== null) && session_key() !== '') {
        $list = array_map(fn($f) => [$f[0], $f[1], $anchor], $GLOBALS['nn_flash'] ?? []);
        $v = rtrim(strtr(base64_encode((string)json_encode(['f' => $list, 'd' => $draft])), '+/', '-_'), '=');
        cookie_set('nn_flash', $v . '.' . hash_hmac('sha256', 'flash|' . $v, session_key()), time() + 120);
    }
    header('Location: ' . app_base_url() . ($query !== '' ? '?' . $query : '') . ($anchor !== '' ? '#' . $anchor : ''), true, 303);
}

function flash_take(): array
{
    return array_merge(flash_cookie()['f'], $GLOBALS['nn_flash'] ?? []);
}

/** Inhalt des Meldungs-Cookies (einmalig, wird beim Lesen gelöscht): f = Meldungen, d = Formular-Entwurf. */
function flash_cookie(): array
{
    static $data = null;
    if ($data !== null) {
        return $data;
    }
    $data = ['f' => [], 'd' => null];
    $c = (string)($_COOKIE['nn_flash'] ?? '');
    if ($c !== '') {
        cookie_set('nn_flash', '', time() - 3600);
        [$v, $mac] = explode('.', $c, 2) + ['', ''];
        if (session_key() !== '' && hash_equals(hash_hmac('sha256', 'flash|' . $v, session_key()), $mac)) {
            $stored = json_decode((string)base64_decode(strtr($v, '-_', '+/')), true);
            $data['f'] = is_array($stored['f'] ?? null) ? $stored['f'] : [];
            $data['d'] = is_array($stored['d'] ?? null) ? $stored['d'] : null;
        }
    }
    return $data;
}

const BRIDGE_JS = <<<'JS'
(function () {
  var f = document.getElementById('bridge-form');
  if (!f || !window.fetch || !window.URLSearchParams) return;
  var box = document.getElementById('bridge-msg'), timer = null, until = 0;
  function msg(name) {
    box.querySelectorAll('[data-msg]').forEach(function (el) { el.hidden = el.getAttribute('data-msg') !== name; });
  }
  function poll() {
    fetch(f.dataset.poll, {cache: 'no-store', credentials: 'same-origin'})
      .then(function (r) { return r.ok ? r.json() : null; })
      .catch(function () { return null; })
      .then(function (j) {
        if (j && j.seen > Number(f.dataset.seen)) {
          msg('ok');
          setTimeout(function () { location.reload(); }, 2500);
        } else if (Date.now() > until) {
          msg('timeout');
        } else {
          timer = setTimeout(poll, 2500);
        }
      });
  }
  function wait() { clearTimeout(timer); msg('add'); until = Date.now() + 120000; timer = setTimeout(poll, 2500); }
  f.addEventListener('submit', function (e) {
    var b = e.submitter;
    if (!b || !b.dataset.kind) return; // ohne submitter: normales Formular (neuer Tab)
    e.preventDefault();
    var token = f.elements.token.value.trim(), p = new URLSearchParams();
    if (b.name) p.set(b.name, b.value);
    p.set('token', token);
    var w = window.open('', 'nn_bridge', 'popup,width=520,height=360');
    if (!w) { msg('blocked'); return; }
    try { w.opener = null; } catch (x) {}
    w.location.href = b.formAction + '?' + p.toString();
    var kind = b.dataset.kind;
    if (kind !== 'list') { // danach automatisch die aktuelle Liste
      setTimeout(function () {
        try { w.location.href = f.dataset.list + '?' + new URLSearchParams({token: token}).toString(); } catch (x) {}
      }, 3000);
    }
    if (kind === 'add') { wait(); } else { clearTimeout(timer); msg(kind); }
  });
  box.addEventListener('click', function (e) {
    if (e.target.getAttribute('data-act') === 'wait') { wait(); }
  });
})();
JS;

const CSS = <<<'CSS'
:root{--bg:#f3f4f6;--card:#fff;--text:#1d1f23;--muted:#6b7280;--line:#e2e4e8;--accent:#0a66d8;--ok:#1a7f37;--warn:#a85d00;--bad:#c62828}
@media (prefers-color-scheme:dark){:root{--bg:#111316;--card:#1b1e22;--text:#e8eaed;--muted:#9aa0a6;--line:#2e3238;--accent:#5aa2ff;--ok:#4cc26a;--warn:#e0a03a;--bad:#ff6b6b}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}
main{max-width:780px;margin:0 auto;padding:12px 16px 40px}
h1{font-size:19px;margin:10px 0 6px}h2{font-size:17px;margin:0 0 10px}h3{font-size:15px;margin:18px 0 6px}
nav{display:flex;flex-wrap:wrap;gap:4px 14px;font-size:14px}nav a{color:var(--accent);text-decoration:none}
section{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:16px;margin:14px 0}
section.secret,details.secret{border-left:4px solid var(--warn)}details.secret{padding-left:10px;margin-top:12px}
label{display:block;font-weight:600;margin:12px 0 4px}
.hint{color:var(--muted);font-size:13px;font-weight:400}
.tag{font-size:11px;font-weight:700;color:var(--warn);border:1px solid var(--warn);border-radius:4px;padding:0 4px;vertical-align:middle}
input[type=text],input[type=password],input[type=number],select{width:100%;padding:9px 10px;border:1px solid var(--line);border-radius:8px;background:var(--bg);color:var(--text);font:inherit}
label.check{display:flex;gap:8px;align-items:center}label.spaced{margin-top:38px}
button{padding:9px 14px;border-radius:8px;border:1px solid var(--accent);background:var(--accent);color:#fff;font:inherit;font-weight:600;cursor:pointer;margin:14px 8px 0 0}
button.secondary{background:transparent;color:var(--accent)}button.danger{background:transparent;border-color:var(--bad);color:var(--bad)}
.combo{display:flex;gap:8px;align-items:center}.combo button{margin:0;white-space:nowrap}
.seg{display:flex;border:1px solid var(--accent);border-radius:10px;overflow:hidden;margin:0}.seg button{flex:1;margin:0;border:0;border-radius:0;background:transparent;color:var(--accent);padding:12px 6px;font-size:16px}.seg button+button{border-left:1px solid var(--accent)}.seg button.on{background:var(--accent);color:#fff}#mode .hint{margin:8px 0 0}#mode ul{margin:6px 0 0}
.actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:14px}.actions button{margin:0}.actions>.danger:not(.small){margin-left:auto}
.actions.sub{margin-top:10px;gap:6px}.actions.sub .hint{margin-right:4px}.actions.sub .danger{min-width:34px}.actions.top{margin:-4px 0 8px}.actions.top .danger{margin-left:auto}#bridge-msg .flash{margin:12px 0 0}#bridge-msg .actions{margin-top:8px}
form.inline{margin-top:18px;padding-top:4px;border-top:1px solid var(--line)}
.row{display:grid;grid-template-columns:1fr 1fr;gap:0 14px}@media (max-width:600px){.row{grid-template-columns:1fr}label.spaced{margin-top:12px}}
table{width:100%;border-collapse:collapse;font-size:13.5px}th,td{text-align:left;padding:6px;border-bottom:1px solid var(--line);vertical-align:top;overflow-wrap:anywhere}
table.status td:first-child{color:var(--muted);width:34%}
.ok{color:var(--ok)}.warn{color:var(--warn)}.bad{color:var(--bad)}.flash.warn,.flash.note{border-color:var(--warn)}.flash.note b{color:var(--warn)}
.flash{padding:10px 14px;border-radius:10px;margin:12px 0;border:1px solid;background:var(--card)}
code,pre{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12.5px;word-break:break-all}
pre{white-space:pre-wrap;background:var(--bg);padding:8px;border-radius:8px;margin:6px 0}
details summary{cursor:pointer}.events details{border-bottom:1px solid var(--line);padding:6px 0;font-size:13.5px}
.check-result{overflow-x:auto}ul{padding-left:18px}li{margin:6px 0}
footer{color:var(--muted);font-size:12px;text-align:center;margin-top:20px}footer a{color:inherit}
pre.scroll{max-height:220px;overflow:auto}button.small{padding:4px 10px;font-size:13px;margin-top:6px}
ul.targets li{padding-bottom:6px;border-bottom:1px solid var(--line)}
summary h2{display:inline}#data details{margin:10px 0}#data details summary{padding:4px 0}
.flash ol,.flash ul{margin:6px 0 0;padding-left:20px;color:var(--text)}.check-result .ok,.check-result .warn{font-weight:600}
.sf{position:relative}.sf input.masked{padding-right:92px;-webkit-text-security:disc}
.sf input.reveal{position:absolute;opacity:0;width:1px;height:1px;margin:0;pointer-events:none}
.sf .eye{position:absolute;right:6px;top:50%;transform:translateY(-50%);margin:0;padding:3px 8px;border-radius:6px;font-size:13px;font-weight:600;color:var(--accent);cursor:pointer;background:var(--card);border:1px solid var(--line)}
.sf .eye .hide,.sf input.reveal:checked~.eye .show{display:none}.sf input.reveal:checked~.eye .hide{display:inline}
.sf input.reveal:checked~input.masked{-webkit-text-security:none}.sf input.reveal:focus-visible~.eye{outline:2px solid var(--accent)}
@supports not (-webkit-text-security:disc){.sf .eye{display:none}.sf input.masked{padding-right:10px}}
ol.steps>li{margin:12px 0}ol.steps li.todo{color:var(--muted)}ol.steps li.done>b{color:var(--ok)}#bridge-msg ul{margin:6px 0 0}#bridge-msg li{margin:2px 0}ol.steps li>div{margin-top:4px}#bridge details{margin:10px 0}ol.steps li>code{word-break:normal;white-space:nowrap}ol.steps ol{margin:6px 0}ol.steps details{margin-top:8px}
.default-submit{position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden}
.doc h3{font-size:16px;margin:22px 0 6px}.doc h4{font-size:15px}.doc table{margin:8px 0}.doc a{color:var(--accent)}
CSS;
