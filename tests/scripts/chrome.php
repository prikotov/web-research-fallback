<?php
/**
 * Тесты chrome: тестируемый файл scripts/chrome.php — headless Chrome с ретранслятором прокси.
 * Fixture — фейковый chrome в PATH (печать DOM или заглушки), мёртвый прокси для --proxy.
 * Запуск: php tests/scripts/chrome.php (или через tests/run.php). Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once dirname(__DIR__, 2) . '/shared/WrfClient.php';

$root = dirname(__DIR__, 2);
$script = $root . '/scripts/chrome.php';
$tmp = sys_get_temp_dir() . '/wrf_test_chrome_' . getmypid();
mkdir($tmp);
$path0 = (string)getenv('PATH');
$baseline = relayProcesses();
$dom = '<html><body><h1>Rendered by chrome</h1><p>' . str_repeat('x', 300) . '</p></body></html>';

/** @return array{rc:int,stdout:string,stderr:string,report:array} */
$run = function (array $args, array $env = []) use ($script, $tmp, $path0): array {
    $r = runPhp($script, $args, $env + isolatedEnv($tmp) + ['PATH' => $path0]);
    $d = json_decode($r['stdout'], true);
    return $r + ['report' => is_array($d) ? $d : []];
};

try {
    check(lintOk($script), 'php -l scripts/chrome.php');
    $r = $run([]);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'usage') && str_contains($r['stderr'], 'usage:'), 'usage: без URL — код 1, JSON с usage');
    $r = $run(['https://example.com/', '--timeout', '0']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), '--timeout'), 'timeout 0 — код 1, error');
    $nobin = pathOnly($tmp . '/nobin');
    $r = $run(['https://example.com/', '--proxy'], ['PATH' => $nobin]);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'no proxy configured'), '--proxy без прокси в конфиге — код 1, подсказка');
    $r = $run(['https://example.com/'], ['PATH' => $nobin]);
    check($r['rc'] === 1 && ($r['report']['ok'] ?? true) === false && ($r['report']['note'] ?? '') === 'no chrome binary' && $r['report']['via'] === null, 'chrome нет в PATH — ok=false, note no chrome binary');

    $out = $tmp . '/page.html';
    $r = $run(['https://example.com/', '--out', $out], ['PATH' => pathWith(fakeChromeDir($tmp, $dom))]);
    check($r['rc'] === 0 && ($r['report']['ok'] ?? false) === true && ($r['report']['via'] ?? '') === 'direct' && file_get_contents($out) === $dom && ($r['report']['bytes'] ?? 0) > 300 && $r['report']['note'] === null, 'direct: код 0, DOM в out, via=direct');
    check(array_keys($r['report']) === ['ok', 'out', 'bytes', 'via', 'note', 'elapsed', 'error'], 'контракт: ok, out, bytes, via, note, elapsed, error');

    // заглушка JS-challenge: ok=false, но DOM сохранён для осмотра
    $r = $run(['https://example.com/', '--out', $tmp . '/c.html'], ['PATH' => pathWith(fakeChromeDir($tmp, '<html><head><title>Just a moment...</title></head><body></body></html>'))]);
    check($r['rc'] === 1 && ($r['report']['ok'] ?? true) === false && ($r['report']['note'] ?? '') === 'challenge' && is_file($tmp . '/c.html'), 'challenge: ok=false, note challenge, DOM сохранён');

    // --proxy: ретранслятор запускается и останавливается; chrome получает только 127.0.0.1
    $r = $run(['https://example.com/', '--out', $tmp . '/p.html', '--proxy'], ['PATH' => pathWith(fakeChromeDir($tmp, $dom, true)), 'WEB_RESEARCH_FALLBACK_PROXY' => 'http://u:SECRET@127.0.0.1:1']);
    check($r['rc'] === 0 && ($r['report']['via'] ?? '') === 'relay' && file_get_contents($tmp . '/p.html') === $dom && !str_contains($r['stdout'], 'SECRET') && !str_contains($r['stderr'], 'SECRET'), 'proxy: через ретранслятор (via=relay), chrome — только с --proxy-server=127.0.0.1, секрета нет');
    check(relayProcesses() === $baseline, 'proxy: ретранслятор остановлен' . ($x = array_diff_key(relayProcesses(), $baseline) ? ' — остались: ' . json_encode($x) : ''));

    // --proxy без --proxy-server-условия: фейковый chrome без условия тоже берёт тело через ретранслятор
    $r = $run(['https://example.com/', '--proxy'], ['PATH' => pathWith(fakeChromeDir($tmp, '<html><body>x</body></html>')), 'WEB_RESEARCH_FALLBACK_PROXY' => 'http://u:SECRET@127.0.0.1:1']);
    check($r['rc'] === 0 && ($r['report']['via'] ?? '') === 'relay' && str_starts_with((string)($r['report']['out'] ?? ''), '/tmp/wrf_chrome_') && is_file((string)($r['report']['out'] ?? '')), 'proxy: out по умолчанию /tmp/wrf_chrome_<hash>.html');
    @unlink((string)($r['report']['out']));
} finally {
    putenv('PATH=' . $path0);
    rmrf($tmp);
}

testFinish('chrome');
