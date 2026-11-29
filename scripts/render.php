<?php

declare(strict_types=1);

/**
 * render.php — страница в браузерном движке через Playwright (scripts/playwright-render.cjs).
 * Примитив: прячет поиск node и модуля playwright, stealth-настройки запуска, авторизацию
 * прокси (Playwright отвечает на 407 сам) и передачу пароля прокси — через env, не через аргументы.
 *
 *   php <skill-dir>/scripts/render.php URL [--out FILE] [--timeout N] [--proxy] [--engines chrome,chromium,firefox,webkit]
 *
 * --proxy — через прокси из конфига проекта. Движки по порядку: системный Google Chrome (без загрузки
 * браузеров) → chromium → firefox → webkit; https-прокси поддерживают только chromium-движки.
 * stdout — JSON {ok, out, bytes, engine, note, elapsed}; DOM — в файле out (по умолчанию
 * /tmp/wrf_render_<hash>.html). Код выхода 0/1.
 */
require_once dirname(__DIR__) . '/shared/WrfClient.php';

const USAGE = 'usage: php <skill-dir>/scripts/render.php URL [--out FILE] [--timeout N] [--proxy] [--engines chrome,chromium,firefox,webkit]';

[$pos, $opt] = WrfClient::argv($argv, ['proxy']);
$url = $pos[0] ?? null;
$timeout = WrfClient::intOpt($opt, 'timeout', 20, 1);
$report = ['ok' => false, 'out' => null, 'bytes' => 0, 'engine' => null, 'note' => null, 'elapsed' => 0, 'error' => null];
if ($url === null) {
    $report['error'] = USAGE;
} elseif ($timeout === null) {
    $report['error'] = '--timeout: expected an integer >= 1';
} elseif (isset($opt['engines']) && !preg_match('~^[a-z]+(,[a-z]+)*$~', (string)$opt['engines'])) {
    $report['error'] = '--engines: comma-separated engine names';
}

if ($report['error'] === null) {
    WrfClient::ensureConfigIgnored();
    $proxy = isset($opt['proxy']) ? WrfClient::loadProxy() : null;
    if (isset($opt['proxy']) && $proxy === null) {
        $report['error'] = '--proxy: no proxy configured (.web-research-fallback.config.json or WEB_RESEARCH_FALLBACK_PROXY)';
    } elseif (!WrfClient::playwrightAvailable()) {
        $report['note'] = 'playwright not available (node or module missing)';
    }
}
if ($report['error'] === null && $report['note'] === null) {
    $out = is_string($opt['out'] ?? null) && $opt['out'] !== '' ? $opt['out'] : '/tmp/wrf_render_' . substr(md5($url), 0, 10) . '.html';
    $tmp = (string)tempnam(sys_get_temp_dir(), 'wrf_render_');
    $t = microtime(true);
    $r = WrfClient::playwrightRender($url, $proxy, $timeout, $tmp, isset($opt['engines']) ? explode(',', (string)$opt['engines']) : []);
    $report['elapsed'] = round(microtime(true) - $t, 1);
    $body = is_file($tmp) ? (string)file_get_contents($tmp) : '';
    @unlink($tmp);
    $report['engine'] = $r['engine'];
    $report['note'] = $r['note'] !== '' ? WrfClient::maskProxy($r['note'], $proxy) : null;
    $report['bytes'] = strlen($body);
    if ($body !== '' && file_put_contents($out, $body) !== false) {
        $report['out'] = $out;
    }
    $report['ok'] = $r['status'] === 200 && $body !== '';
}
WrfClient::emit($report);
if ($report['error'] !== null) {
    fwrite(STDERR, $report['error'] . "\n");
}
exit($report['ok'] ? 0 : 1);
