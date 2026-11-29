<?php
/**
 * Тесты vtt: тестируемый файл scripts/vtt.php — субтитры → текст (WebVTT, json3,
 * DOM-обёртка браузера). Запуск: php tests/scripts/vtt.php (или через tests/run.php). Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once dirname(__DIR__, 2) . '/shared/WrfClient.php';

$root = dirname(__DIR__, 2);
$script = $root . '/scripts/vtt.php';
$tmp = sys_get_temp_dir() . '/wrf_test_vtt_' . getmypid();
mkdir($tmp);

/** @return array{rc:int,stdout:string,stderr:string,report:array} */
$run = function (array $args) use ($script, $tmp): array {
    $r = runPhp($script, $args, isolatedEnv($tmp));
    $d = json_decode($r['stdout'], true);
    return $r + ['report' => is_array($d) ? $d : []];
};

try {
    check(lintOk($script), 'php -l scripts/vtt.php');
    $vtt = $tmp . '/a.ru.vtt';
    file_put_contents($vtt, "WEBVTT\nKind: captions\nLanguage: ru\n\n00:00:00.000 --> 00:00:02.000\nПривет <c> мир</c>\n\n00:00:02.000 --> 00:00:04.000\nПривет мир\nэто <00:00:03.000>тест\n\n00:00:04.000 --> 00:00:06.000\nэто тест\nконец &amp; точка\n");
    $json3 = $tmp . '/b.en.json3';
    file_put_contents($json3, '{"events":[{"segs":[{"utf8":"Раз "},{"utf8":"два\\n"}]},{"segs":[{"utf8":"три\\n"}]}]}');
    $dom = $tmp . '/c.html';
    file_put_contents($dom, "<!DOCTYPE html><html><head><meta name=\"color-scheme\" content=\"light dark\"></head><body><pre>WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nИз браузера &amp; DOM-обёртки\n</pre></body></html>");

    $r = $run([]);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'usage'), 'usage: без файлов — код 1, JSON с usage');
    $r = $run([$tmp . '/missing.vtt']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'file not found'), 'отсутствующий файл — код 1, ошибка');
    file_put_contents($tmp . '/page.html', '<html><head><title>Sorry...</title></head><body></body></html>');
    $r = $run([$tmp . '/page.html']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'not subtitles'), 'не субтитры (страница Sorry) — код 1, ошибка');

    $out = $tmp . '/text.txt';
    $r = $run([$vtt, '--out', $out]);
    check($r['rc'] === 0 && ($r['report']['ok'] ?? false) === true && ($r['report']['out'] ?? '') === $out, 'vtt: код 0, ok, out');
    check(file_get_contents($out) === "Привет мир\nэто тест\nконец & точка", 'vtt: без таймкодов, тегов, повторов; сущности декодированы');
    check(($r['report']['files'][0]['format'] ?? '') === 'vtt' && ($r['report']['files'][0]['lines'] ?? 0) === 3 && ($r['report']['chars'] ?? 0) > 20, 'vtt: отчёт — формат, строки, символы');

    $r = $run([$json3, '--out', '-']);
    check($r['rc'] === 0 && $r['stdout'] === "Раз два\nтри\n", 'json3: склеивание сегментов, «--out -» — текст в stdout');

    $r = $run([$dom, '--out', $out]);
    check($r['rc'] === 0 && file_get_contents($out) === 'Из браузера & DOM-обёртки', 'DOM-обёртка браузера распакована, сущности декодированы');

    $r = $run([$vtt, $json3, '--out', $out]);
    check($r['rc'] === 0 && count($r['report']['files'] ?? []) === 2 && file_get_contents($out) === "Привет мир\nэто тест\nконец & точка\nРаз два\nтри", 'несколько файлов: текст через пустую строку');

    $r = $run([$vtt]);
    $default = (string)($r['report']['out'] ?? '');
    check($r['rc'] === 0 && str_starts_with($default, '/tmp/wrf_subs_') && str_ends_with($default, '.txt') && is_file($default), 'без --out: /tmp/wrf_subs_<hash>.txt');
    @unlink($default);
} finally {
    rmrf($tmp);
}

testFinish('vtt');
