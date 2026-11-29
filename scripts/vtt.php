<?php

declare(strict_types=1);

/**
 * vtt.php — субтитры → текст. Примитив для агента: yt-dlp скачал файлы (или браузер отдал
 * DOM-обёртку <pre>…</pre>) — этот скрипт убирает таймкоды, теги, повторы «раскрывающихся»
 * строк автоматических субтитров и HTML-сущности.
 *
 *   php <skill-dir>/scripts/vtt.php FILE [FILE…] [--out FILE]
 *
 * Формат — по содержимому (WebVTT или json3). stdout — JSON {ok, files[{file,format,lines}], out, chars};
 * текст — в файле out (по умолчанию /tmp/wrf_subs_<hash>.txt; «--out -» — прямо в stdout).
 * Код выхода 0/1.
 */
require_once dirname(__DIR__) . '/shared/WrfClient.php';

const USAGE = 'usage: php <skill-dir>/scripts/vtt.php FILE [FILE…] [--out FILE|-]';

[$pos, $opt] = WrfClient::argv($argv);
$files = array_values(array_filter($pos, static fn (string $f): bool => $f !== ''));
$report = ['ok' => false, 'files' => [], 'out' => null, 'chars' => 0, 'error' => null];
if ($files === []) {
    $report['error'] = USAGE;
}

$text = '';
foreach ($files as $f) {
    if ($report['error'] !== null) {
        break;
    }
    if (!is_file($f)) {
        $report['error'] = "file not found: {$f}";
        break;
    }
    $raw = WrfClient::textFromDom((string)file_get_contents($f));
    $format = WrfClient::isSubtitleBody($raw, 'json3') ? 'json3' : (WrfClient::isSubtitleBody($raw, 'vtt') ? 'vtt' : null);
    if ($format === null) {
        $report['error'] = "not subtitles (WebVTT/json3 expected): {$f}";
        break;
    }
    $part = $format === 'json3' ? WrfClient::json3ToText($raw) : WrfClient::vttToText($raw);
    $report['files'][] = ['file' => $f, 'format' => $format, 'lines' => substr_count($part, "\n") + ($part !== '' ? 1 : 0)];
    if ($text !== '' && $part !== '') {
        $text .= "\n";
    }
    $text .= $part;
}
if ($report['error'] === null) {
    $out = is_string($opt['out'] ?? null) && $opt['out'] !== '' ? $opt['out'] : '/tmp/wrf_subs_' . substr(md5(implode('|', $files)), 0, 10) . '.txt';
    if ($out === '-') {
        fwrite(STDOUT, $text . ($text !== '' ? "\n" : ''));
        exit(0);
    }
    if (file_put_contents($out, $text) === false) {
        $report['error'] = "cannot write: {$out}";
    } else {
        $report['ok'] = true;
        $report['out'] = $out;
        $report['chars'] = mb_strlen($text);
    }
}
WrfClient::emit($report);
if ($report['error'] !== null) {
    fwrite(STDERR, (string)$report['error'] . "\n");
}
exit($report['ok'] ? 0 : 1);
