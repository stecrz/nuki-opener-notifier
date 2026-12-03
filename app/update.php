<?php
/**
 * Update per Klick: neueste Version aus dem (öffentlichen) GitHub-Repository laden und
 * die App-Dateien ersetzen. Der Datenordner (Einstellungen, Schlüssel, Protokoll) wird nie
 * angefasst. Vor jedem Update wird die laufende Version gesichert (backup.zip im Datenordner),
 * „Vorherige Version wiederherstellen“ spielt sie zurück.
 */
declare(strict_types=1);
defined('NN_APP') || exit;

const UPDATE_REPO = 'stecrz/nuki-opener-notifier'; // eigener Fork? Hier „besitzer/repo“ eintragen.
const UPDATE_BRANCH = 'main';
const UPDATE_MAX_BYTES = 5 * 1024 * 1024;
const UPDATE_UA = 'User-Agent: nuki-opener-notifier-updater';

final class UpdateError extends RuntimeException
{
}

function update_api(): string
{
    $e = getenv('NOTIFIER_UPDATE_API'); // nur für Tests
    return is_string($e) && $e !== '' ? rtrim($e, '/') : 'https://api.github.com';
}

function update_download(): string
{
    $e = getenv('NOTIFIER_UPDATE_DOWNLOAD'); // nur für Tests
    return is_string($e) && $e !== '' ? rtrim($e, '/') : 'https://codeload.github.com';
}

function update_repo_url(): string
{
    return 'https://github.com/' . UPDATE_REPO;
}

/** Was ist installiert? (Stand des letzten Updates per Klick; leer = von Hand hochgeladen) */
function update_installed(): array
{
    return (store_read('update') ?? []) + ['sha' => '', 'installed_at' => '', 'previous' => ''];
}

function update_backup_file(): string
{
    return data_dir() . '/backup.zip';
}

/** Neuesten Stand auf GitHub abfragen. @return array{sha:string, message:string, date:string, version:string} */
function update_check(): array
{
    $h = ['Accept: application/vnd.github+json', UPDATE_UA];
    $r = http_request('GET', update_api() . '/repos/' . UPDATE_REPO . '/commits/' . UPDATE_BRANCH, $h, null, 8);
    update_fail_on($r, 'GitHub');
    $j = json_decode($r['body'], true);
    $sha = (string)($j['sha'] ?? '');
    if (preg_match('/^[0-9a-f]{40}$/', $sha) !== 1) {
        throw new UpdateError('Unerwartete Antwort von GitHub.');
    }
    $file = http_request('GET', update_api() . '/repos/' . UPDATE_REPO . '/contents/app/core.php?ref=' . $sha,
        ['Accept: application/vnd.github.raw', UPDATE_UA], null, 8);
    $version = $file['code'] === 200 && preg_match("/const NN_VERSION = '([^']+)'/", $file['body'], $m) ? $m[1] : '?';
    return [
        'sha'     => $sha,
        'message' => strtok((string)($j['commit']['message'] ?? ''), "\n") ?: '',
        'date'    => (string)($j['commit']['committer']['date'] ?? ''),
        'version' => $version,
    ];
}

function update_fail_on(array $r, string $what): void
{
    if ($r['code'] === 200) {
        return;
    }
    throw new UpdateError(match (true) {
        $r['code'] === 0                           => $what . ' nicht erreichbar: ' . $r['error'],
        $r['code'] === 404                         => 'Repository ' . UPDATE_REPO . ' nicht gefunden – Updates per Klick gehen nur, wenn es öffentlich ist.',
        in_array($r['code'], [403, 429], true)     => $what . ' begrenzt gerade die Anfragen (geteilte IP des Webspace?). Später erneut versuchen oder direkt „Neueste Version installieren“.',
        default                                    => $what . ' antwortet mit HTTP ' . $r['code'] . '.',
    });
}

/**
 * Lädt den Stand $sha (oder den neuesten von UPDATE_BRANCH) und ersetzt die App-Dateien.
 * @return string Meldung für die Oberfläche
 */
function update_install(string $sha = ''): string
{
    if ($sha !== '' && preg_match('/^[0-9a-f]{40}$/', $sha) !== 1) {
        throw new UpdateError('Ungültiger Versionsstand.');
    }
    update_require_zip();
    $ref = $sha !== '' ? $sha : 'refs/heads/' . UPDATE_BRANCH;
    $r = http_request('GET', update_download() . '/' . UPDATE_REPO . '/zip/' . $ref, [UPDATE_UA], null, 30);
    update_fail_on($r, 'GitHub');
    if (strlen($r['body']) > UPDATE_MAX_BYTES) {
        throw new UpdateError('Download ist unerwartet groß – abgebrochen.');
    }
    $files = update_zip_files($r['body'], true);
    $version = preg_match("/const NN_VERSION = '([^']+)'/", $files['app/core.php'], $m) ? $m[1] : '?';

    update_check_writable(array_keys($files));
    update_make_backup();
    try {
        update_write_files($files);
    } catch (UpdateError $e) {
        update_write_files(update_zip_files((string)file_get_contents(update_backup_file()), false));
        throw new UpdateError($e->getMessage() . ' Die vorherige Version wurde wiederhergestellt.');
    }
    store_write('update', [
        'sha'          => $sha,
        'version'      => $version,
        'installed_at' => date('c'),
        'previous'     => NN_VERSION,
    ], 'Stand des letzten Updates per Klick (unkritisch).');
    return 'Version ' . $version . ' installiert (vorher ' . NN_VERSION . '). Einstellungen und Schlüssel sind unverändert.';
}

/** Spielt die vor dem letzten Update gesicherte Version zurück. */
function update_restore(): string
{
    update_require_zip();
    $raw = @file_get_contents(update_backup_file());
    if ($raw === false) {
        throw new UpdateError('Keine gesicherte Version vorhanden.');
    }
    $files = update_zip_files($raw, false);
    $version = preg_match("/const NN_VERSION = '([^']+)'/", $files['app/core.php'], $m) ? $m[1] : '?';
    update_check_writable(array_keys($files));
    update_write_files($files);
    store_write('update', ['sha' => '', 'version' => $version, 'installed_at' => date('c'), 'previous' => NN_VERSION],
        'Stand des letzten Updates per Klick (unkritisch).');
    @unlink(update_backup_file());
    return 'Version ' . $version . ' wiederhergestellt.';
}

function update_require_zip(): void
{
    if (!class_exists('ZipArchive')) {
        throw new UpdateError('Die PHP-Erweiterung „zip“ fehlt auf diesem Server – Update bitte von Hand (Anleitung → Updates).');
    }
}

/**
 * ZIP lesen und prüfen. $github: Dateien liegen in einem Oberordner (repo-<stand>/).
 * Nur App-Dateien mit harmlosen Pfaden; data/ nur die .htaccess.
 * @return array<string,string> relativer Pfad => Inhalt
 */
function update_zip_files(string $raw, bool $github): array
{
    $tmp = data_dir() . '/update-' . bin2hex(random_bytes(4)) . '.zip';
    if (@file_put_contents($tmp, $raw) === false) {
        throw new UpdateError('Datenordner nicht beschreibbar.');
    }
    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) {
        @unlink($tmp);
        throw new UpdateError('Download ist kein gültiges ZIP.');
    }
    $files = [];
    $total = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string)$zip->getNameIndex($i);
        if ($github) {
            $slash = strpos($name, '/');
            $name = $slash === false ? '' : substr($name, $slash + 1);
        }
        if ($name === '' || str_ends_with($name, '/')
            || preg_match('#^[A-Za-z0-9._\-]+(/[A-Za-z0-9._\-]+)*$#', $name) !== 1
            || preg_match('#(^|/)\.\.?(/|$)#', $name) === 1
            || preg_match('#^(\.git|\.github)(/|$)#', $name) === 1
            || (str_starts_with($name, 'data/') && $name !== 'data/.htaccess')) {
            continue;
        }
        $content = $zip->getFromIndex($i);
        $total += is_string($content) ? strlen($content) : 0;
        if (!is_string($content) || $total > UPDATE_MAX_BYTES) {
            $zip->close();
            @unlink($tmp);
            throw new UpdateError('ZIP-Inhalt fehlerhaft oder zu groß.');
        }
        $files[$name] = $content;
    }
    $zip->close();
    @unlink($tmp);
    if (!isset($files['index.php'], $files['app/core.php']) || !str_contains($files['app/core.php'], 'NN_VERSION')) {
        throw new UpdateError('Das ZIP enthält keine gültige Version dieser App.');
    }
    return $files;
}

function update_check_writable(array $paths): void
{
    foreach ($paths as $rel) {
        $target = APP_DIR . '/' . $rel;
        $dir = dirname($target);
        $ok = is_file($target) ? is_writable($target) && is_writable($dir) : (is_dir($dir) ? is_writable($dir) : is_writable(dirname($dir)));
        if (!$ok) {
            throw new UpdateError('Keine Schreibrechte für ' . $rel . ' – Update bitte von Hand (Anleitung → Updates).');
        }
    }
}

/** Laufende Version sichern (nur App-Dateien, keine Daten). */
function update_make_backup(): void
{
    $zip = new ZipArchive();
    $file = update_backup_file();
    if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new UpdateError('Sicherung konnte nicht angelegt werden.');
    }
    $add = function (string $rel) use ($zip) {
        if (is_file(APP_DIR . '/' . $rel)) {
            $zip->addFile(APP_DIR . '/' . $rel, $rel);
        }
    };
    foreach (['index.php', '.htaccess', 'README.md', 'LICENSE', '.gitignore', 'data/.htaccess'] as $rel) {
        $add($rel);
    }
    foreach (scandir(APP_DIR . '/app') ?: [] as $f) {
        if (is_file(APP_DIR . '/app/' . $f) && preg_match('/^[A-Za-z0-9._\-]+$/', $f) === 1 && !str_ends_with($f, '.tmp')) {
            $add('app/' . $f);
        }
    }
    if (!$zip->close()) {
        throw new UpdateError('Sicherung konnte nicht geschrieben werden.');
    }
}

/** Jede Datei erst als Temp-Datei schreiben, dann umbenennen; index.php zuletzt. */
function update_write_files(array $files): void
{
    uksort($files, fn($a, $b) => ($a === 'index.php') <=> ($b === 'index.php') ?: strcmp($a, $b));
    foreach ($files as $rel => $content) {
        $target = APP_DIR . '/' . $rel;
        if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0755, true)) {
            throw new UpdateError('Ordner für ' . $rel . ' konnte nicht angelegt werden.');
        }
        $tmp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, $content) === false || !@rename($tmp, $target)) {
            @unlink($tmp);
            throw new UpdateError('Datei ' . $rel . ' konnte nicht geschrieben werden.');
        }
        @chmod($target, 0644);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($target, true);
        }
    }
}
