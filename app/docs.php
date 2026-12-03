<?php
/**
 * Anleitung in der Weboberfläche: README.md (liegt im App-Ordner) als HTML.
 * Kleiner Markdown-Umsetzer nur für das, was die README benutzt:
 * Überschriften, Absätze, Listen (auch verschachtelt), Tabellen, Code, fett/kursiv, Links.
 */
declare(strict_types=1);
defined('NN_APP') || exit;

function docs_html(): string
{
    $md = @file_get_contents(APP_DIR . '/README.md');
    if ($md === false) {
        return '<p>README.md fehlt im App-Ordner – die Anleitung steht auch im GitHub-Repository.</p>';
    }
    return markdown_html($md);
}

function markdown_html(string $md): string
{
    $lines = preg_split('/\R/', $md) ?: [];
    $n = count($lines);
    $out = '';
    $i = 0;
    while ($i < $n) {
        $line = $lines[$i];
        if (trim($line) === '') {
            $i++;
        } elseif (str_starts_with($line, '```')) {
            $code = [];
            for ($i++; $i < $n && !str_starts_with($lines[$i], '```'); $i++) {
                $code[] = $lines[$i];
            }
            $i++;
            $out .= '<pre>' . h(implode("\n", $code)) . '</pre>';
        } elseif (preg_match('/^(#{1,6})\s+(.*)$/', $line, $m)) {
            $i++;
            if (strlen($m[1]) > 1) { // Titel (#) steht schon im Seitenkopf
                $tag = 'h' . min(6, strlen($m[1]) + 1);
                $out .= '<' . $tag . ' id="doc-' . h(md_slug($m[2])) . '">' . md_inline($m[2]) . '</' . $tag . '>';
            }
        } elseif (str_starts_with(ltrim($line), '|')) {
            $rows = [];
            for (; $i < $n && str_starts_with(ltrim($lines[$i]), '|'); $i++) {
                $rows[] = $lines[$i];
            }
            $out .= md_table($rows);
        } elseif (preg_match('/^\s*([-*]|\d+\.)\s+/', $line)) {
            $block = [];
            for (; $i < $n && trim($lines[$i]) !== '' && (preg_match('/^\s*([-*]|\d+\.)\s+/', $lines[$i]) || preg_match('/^\s/', $lines[$i])); $i++) {
                $block[] = $lines[$i];
            }
            $out .= md_list($block);
        } else {
            $para = [];
            for (; $i < $n && trim($lines[$i]) !== '' && !preg_match('/^(#|```|\s*\||\s*([-*]|\d+\.)\s)/', $lines[$i]); $i++) {
                $para[] = trim($lines[$i]);
            }
            $out .= '<p>' . md_inline(implode(' ', $para)) . '</p>';
        }
    }
    return $out;
}

/** Anker wie bei GitHub: klein, Satzzeichen weg, Leerzeichen → "-". */
function md_slug(string $text): string
{
    $text = function_exists('mb_strtolower') ? mb_strtolower($text) : strtolower($text);
    return str_replace(' ', '-', (string)preg_replace('/[^\p{L}\p{N} \-]/u', '', $text));
}

function md_list(array $lines): string
{
    $items = [];
    foreach ($lines as $l) {
        if (preg_match('/^(\s*)([-*]|\d+\.)\s+(.*)$/', $l, $m)) {
            $items[] = [strlen($m[1]), ctype_digit($m[2][0]) ? 'ol' : 'ul', $m[3]];
        } elseif ($items !== []) {
            $items[count($items) - 1][2] .= ' ' . trim($l); // Fortsetzungszeile
        }
    }
    $html = '';
    $stack = []; // [Einrückung, Tag]
    foreach ($items as [$indent, $tag, $text]) {
        while ($stack !== [] && $indent < end($stack)[0]) {
            $html .= '</li></' . array_pop($stack)[1] . '>';
        }
        if ($stack === [] || $indent > end($stack)[0]) {
            $html .= '<' . $tag . '>';
            $stack[] = [$indent, $tag];
        } else {
            $html .= '</li>';
        }
        $html .= '<li>' . md_inline($text);
    }
    while ($stack !== []) {
        $html .= '</li></' . array_pop($stack)[1] . '>';
    }
    return $html;
}

function md_table(array $rows): string
{
    $html = '<table>';
    foreach ($rows as $k => $row) {
        $cells = array_map('trim', explode('|', trim(trim($row), '|')));
        if (preg_match('/^[\s|:\-]+$/', $row)) {
            continue; // Trennzeile |---|
        }
        $t = $k === 0 ? 'th' : 'td';
        $html .= '<tr>' . implode('', array_map(fn($c) => "<$t>" . md_inline($c) . "</$t>", $cells)) . '</tr>';
    }
    return $html . '</table>';
}

function md_inline(string $s): string
{
    $codes = [];
    $s = (string)preg_replace_callback('/`([^`]+)`/', function ($m) use (&$codes) {
        $codes[] = '<code>' . h($m[1]) . '</code>';
        return "\x00" . (count($codes) - 1) . "\x00";
    }, $s);
    $s = h($s);
    $s = (string)preg_replace('/\*\*(.+?)\*\*/u', '<b>$1</b>', $s);
    $s = (string)preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/u', '<i>$1</i>', $s);
    $s = (string)preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/u', fn($m) => md_link($m[2], $m[1]), $s);
    $s = (string)preg_replace_callback('/&lt;(https?:\/\/[^\s&]+)&gt;/u', fn($m) => md_link($m[1], $m[1]), $s);
    return (string)preg_replace_callback('/\x00(\d+)\x00/', fn($m) => $codes[(int)$m[1]], $s);
}

/** $href und $text sind schon HTML-maskiert. Nur Anker und http(s)-Links. */
function md_link(string $href, string $text): string
{
    if (str_starts_with($href, '#')) {
        return '<a href="#doc-' . substr($href, 1) . '">' . $text . '</a>';
    }
    if (preg_match('#^https?://#', $href)) {
        return '<a href="' . $href . '" target="_blank" rel="noopener noreferrer">' . $text . '</a>';
    }
    return $text;
}
