<?php
/**
 * Тесты render: тестируемый файл scripts/render.php — Playwright-рендер (модуль подменён
 * заглушкой tests/fixtures/playwright-stub). Нужен node (иначе SKIP). Прокси — через env, не argv.
 * Запуск: php tests/scripts/render.php (или через tests/run.php). Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once dirname(__DIR__, 2) . '/shared/WrfClient.php';

$root = dirname(__DIR__, 2);
$script = $root . '/scripts/render.php';
$stub = $root . '/tests/fixtures/playwright-stub/node_modules';
$tmp = sys_get_temp_dir() . '/wrf_test_render_' . getmypid();
mkdir($tmp);

/** @return array{rc:int,stdout:string,stderr:string,report:array} */
$run = function (array $args, array $env = []) use ($script, $tmp): array {
    $r = runPhp($script, $args, $env + isolatedEnv($tmp));
    $d = json_decode($r['stdout'], true);
    return $r + ['report' => is_array($d) ? $d : []];
};

try {
    check(lintOk($script), 'php -l scripts/render.php');
    $r = $run([]);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'usage') && str_contains($r['stderr'], 'usage:'), 'usage: без URL — код 1, JSON с usage');
    $r = $run(['https://example.com/', '--engines', 'chrome,,x']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), '--engines'), '--engines мусор — код 1, error');
    $r = $run(['https://example.com/', '--proxy']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'no proxy configured'), '--proxy без прокси — код 1, подсказка');
    $r = $run(['https://example.com/']);
    check($r['rc'] === 1 && ($r['report']['note'] ?? '') === 'playwright not available (node or module missing)', 'модуль не найден — ok=false, note playwright not available');

    if (WrfClient::nodeBin() === null) {
        check(true, 'SKIP: node нет в PATH — рендер не проверялся');
    } else {
        $env = array_merge(isolatedEnv($tmp), ['WEB_RESEARCH_FALLBACK_PLAYWRIGHT_MODULES' => $stub, 'WRF_STUB_MODE' => 'ok', 'WRF_STUB_LOG' => $tmp . '/stub.log']);
        $out = $tmp . '/page.html';
        $r = $run(['https://example.com/', '--out', $out], $env);
        check($r['rc'] === 0 && ($r['report']['ok'] ?? false) === true && ($r['report']['engine'] ?? '') === 'chrome' && str_contains((string)file_get_contents($out), 'Rendered by stub') && ($r['report']['via'] ?? null) === null && array_key_exists('elapsed', $r['report']), 'ok: код 0, engine=chrome, DOM в out');
        check(array_keys($r['report']) === ['ok', 'out', 'bytes', 'engine', 'note', 'elapsed', 'error'], 'контракт: ok, out, bytes, engine, note, elapsed, error');
        $r = $run(['https://example.com/', '--proxy'], array_merge($env, ['WRF_STUB_MODE' => 'fail_direct', 'WEB_RESEARCH_FALLBACK_PROXY' => 'http://u:SECRETPW@127.0.0.1:1']));
        $log = is_file($tmp . '/stub.log') ? (string)file_get_contents($tmp . '/stub.log') : '';
        check($r['rc'] === 0 && str_contains($log, '"password":"SECRETPW"') && !str_contains($r['stdout'], 'SECRETPW') && !str_contains($r['stderr'], 'SECRETPW'), 'proxy: прокси с паролем ушёл в Playwright (заглушка видит), в выводе его нет');
        $r = $run(['https://example.com/', '--engines', 'firefox'], array_merge($env, ['WRF_STUB_MODE' => 'fail']));
        check($r['rc'] === 1 && ($r['report']['ok'] ?? true) === false && $r['report']['engine'] === null && str_contains((string)($r['report']['note'] ?? ''), 'closed'), 'fail: код 1, note с причиной, engine=null');
        $r = $run(['https://example.com/'], array_merge($env, ['WRF_STUB_MODE' => 'fail', 'WEB_RESEARCH_FALLBACK_PROXY' => 'https://u:SECRETPW@127.0.0.1:1', 'WRF_STUB_FAILMSG' => '1']));
        check(!str_contains($r['stdout'], 'SECRETPW') && !str_contains($r['stderr'], 'SECRETPW'), 'proxy: секрет не попадает в stdout/stderr при ошибке');
    }
} finally {
    rmrf($tmp);
}

testFinish('render');
