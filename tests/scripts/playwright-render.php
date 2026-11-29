<?php
/**
 * Тесты playwright-render: тестируемый файл scripts/playwright-render.cjs — рендер URL
 * через Playwright с выбором движка. Модуль playwright подменён заглушкой
 * (tests/fixtures/playwright-stub/node_modules) — она пишет полученные аргументы
 * (прокси, канал, UA, навигация) в журнал и ведёт себя по WRF_STUB_MODE.
 * Внешний интернет и настоящие браузеры не нужны. Нужен node (иначе тест пропускается).
 * Запуск: php tests/scripts/playwright-render.php (или через tests/run.php). Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once dirname(__DIR__, 2) . '/shared/WrfClient.php';

$root = dirname(__DIR__, 2);
$script = $root . '/scripts/playwright-render.cjs';
$stub = $root . '/tests/fixtures/playwright-stub/node_modules';
$tmp = sys_get_temp_dir() . '/wrf_test_pw_' . getmypid();
mkdir($tmp);
$log = $tmp . '/stub.log';

$node = WrfClient::nodeBin();
check($node !== null, 'node есть в PATH');
if ($node === null) {
    // инструмент не установлен — пропуск отмечен явно, а не спрятан в «OK, 1 тест»
    echo "playwright-render: SKIP — node нет в PATH, способ playwright недоступен, рендер не проверялся\n";
    exit(0);
}
check(is_file($stub . '/playwright/index.js'), 'заглушка playwright на месте');

/** @return array{rc:int,stdout:string,stderr:string,report:array,launches:list<array>} */
$run = function (array $args, array $env = []) use ($node, $script, $stub, $log): array {
    @unlink($log);
    $env = $env + ['NODE_PATH' => $stub, 'WRF_STUB_LOG' => $log];
    $cmd = escapeshellarg($node) . ' ' . escapeshellarg($script);
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    $r = runProc($cmd, $env);
    $d = json_decode($r['stdout'], true);
    $launches = [];
    foreach (is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [] as $line) {
        $j = json_decode((string)$line, true);
        if (is_array($j)) {
            $launches[] = $j;
        }
    }
    return $r + ['report' => is_array($d) ? $d : [], 'events' => $launches];
};
$launchesOf = static fn (array $r): array => array_values(array_map(static fn ($e) => $e['launch'], array_filter($r['events'], static fn ($e) => isset($e['launch']))));
$out = $tmp . '/page.html';

try {
    // ---- Неверный ввод и отсутствие модуля
    $r = $run([]);
    check($r['rc'] === 2 && str_contains((string)($r['report']['error'] ?? ''), 'usage'), 'usage: без URL и --out — код 2');
    $r = $run(['https://example.com/', '--out', $out], ['NODE_PATH' => $tmp . '/no-modules']);
    check($r['rc'] === 1 && ($r['report']['ok'] ?? true) === false && ($r['report']['error'] ?? '') === 'playwright module not found', 'модуль не найден — код 1, ok=false');

    // ---- Успех: первый движок — системный chrome (channel), без прокси; UA и stealth-аргументы
    $r = $run(['https://example.com/', '--out', $out], ['WRF_STUB_MODE' => 'ok']);
    check($r['rc'] === 0 && ($r['report']['ok'] ?? false) === true && ($r['report']['engine'] ?? '') === 'chrome', 'ok: код 0, ok=true, engine=chrome');
    check(($r['report']['title'] ?? '') === 'Rendered by stub' && ($r['report']['bytes'] ?? 0) > 100 && str_contains((string)file_get_contents($out), 'Rendered by stub'), 'ok: title, bytes, тело в файле --out');
    $l = $launchesOf($r);
    check(count($l) === 1 && ($l[0]['channel'] ?? null) === 'chrome' && !isset($l[0]['proxy']), 'ok: один запуск, channel=chrome, без прокси');
    check(($l[0]['ignoreDefaultArgs'][0] ?? '') === '--enable-automation' && in_array('--disable-blink-features=AutomationControlled', $l[0]['args'] ?? [], true), 'ok: снят --enable-automation, AutomationControlled отключён');
    $ctx = array_values(array_filter($r['events'], static fn ($e) => isset($e['context'])))[0]['context'] ?? [];
    check(str_contains((string)($ctx['userAgent'] ?? ''), 'Chrome/157.0.0.0') && !str_contains((string)($ctx['userAgent'] ?? ''), 'Headless'), 'ok: UA по версии браузера, без Headless');
    $goto = array_values(array_filter($r['events'], static fn ($e) => isset($e['goto'])))[0]['goto'] ?? [];
    check(($goto['url'] ?? '') === 'https://example.com/' && ($goto['waitUntil'] ?? '') === 'domcontentloaded', 'ok: навигация с waitUntil=domcontentloaded');

    // ---- Движки по порядку: недостающие пропускаются, errors — при полном провале
    $r = $run(['https://example.com/', '--out', $out], ['WRF_STUB_MODE' => 'missing']);
    check($r['rc'] === 0 && ($r['report']['engine'] ?? '') === 'chrome', 'missing: chromium/firefox/webkit нет — системный chrome сработал');
    $r = $run(['https://example.com/', '--out', $out, '--engines', 'chromium,firefox'], ['WRF_STUB_MODE' => 'missing']);
    check($r['rc'] === 1 && ($r['report']['errors']['chromium'] ?? '') === 'browser executable missing' && ($r['report']['errors']['firefox'] ?? '') === 'browser executable missing', 'missing: выбранные движки отсутствуют — код 1, ошибки по движкам');
    $r = $run(['https://example.com/', '--out', $out, '--engines', 'chrome,webkit'], ['WRF_STUB_MODE' => 'fail']);
    check($r['rc'] === 1 && ($r['report']['ok'] ?? true) === false && count($r['report']['errors'] ?? []) === 2 && str_contains((string)($r['report']['error'] ?? ''), 'closed'), 'fail: все движки упали — код 1, error и errors');

    // ---- JS-challenge: ждёт, пока уйдут маркеры заглушки
    $r = $run(['https://example.com/', '--out', $out], ['WRF_STUB_MODE' => 'challenge']);
    check($r['rc'] === 0 && str_contains((string)file_get_contents($out), 'Rendered by stub'), 'challenge: дождался настоящего тела');
    check(count(array_filter($r['events'], static fn ($e) => isset($e['wait']))) >= 2, 'challenge: были паузы ожидания');

    // ---- Прокси: через env, с учётными данными; в выводе секрета нет
    $r = $run(['https://example.com/', '--out', $out, '--engines', 'chrome'], ['WRF_STUB_MODE' => 'fail_direct', 'WRF_PROXY' => 'https://u:SECRETPW@127.0.0.1:1']);
    check($r['rc'] === 0 && ($l = $launchesOf($r))[0]['proxy']['server'] === 'https://127.0.0.1:1' && $l[0]['proxy']['username'] === 'u' && $l[0]['proxy']['password'] === 'SECRETPW', 'proxy: прокси с учётными данными передан в launch (Playwright отвечает на 407)');
    check(!str_contains($r['stdout'], 'SECRETPW') && !str_contains($r['stderr'], 'SECRETPW'), 'proxy: секрет не попадает в stdout/stderr');

    // ---- https-прокси для firefox и webkit не поддерживается — движок пропускается
    $r = $run(['https://example.com/', '--out', $out, '--engines', 'firefox'], ['WRF_STUB_MODE' => 'ok', 'WRF_PROXY' => 'https://u:SECRETPW@127.0.0.1:1']);
    check($r['rc'] === 1 && ($r['report']['errors']['firefox'] ?? '') === 'https proxy is not supported by this engine' && count($launchesOf($r)) === 0, 'proxy: https-прокси — firefox пропущен без запуска');

    // ---- Прокси без пароля
    $r = $run(['https://example.com/', '--out', $out, '--engines', 'webkit'], ['WRF_STUB_MODE' => 'fail_direct', 'WRF_PROXY' => 'http://127.0.0.1:1']);
    $l = $launchesOf($r);
    check($r['rc'] === 0 && ($l[0]['proxy']['server'] ?? '') === 'http://127.0.0.1:1' && !isset($l[0]['proxy']['username']) && !isset($l[0]['proxy']['password']), 'proxy: без учётных данных — только server');
} finally {
    rmrf($tmp);
}

testFinish('playwright-render');
