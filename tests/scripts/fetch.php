<?php
/**
 * Тесты fetch: тестируемый файл scripts/fetch.php — вызов скрипта как его зовёт агент.
 * Fixture — локальный HTTP-сервер (tests/fixtures/router.php), фейковый chrome в PATH,
 * поддельный upstream-прокси с Basic-auth (для chrome-proxy) и заглушка модуля playwright.
 * Проверяются код выхода, JSON-контракт stdout, перебор способов, отсутствие секрета в выводе.
 * Запуск: php tests/scripts/fetch.php (или через tests/run.php). Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once dirname(__DIR__, 2) . '/shared/WrfClient.php';

$root = dirname(__DIR__, 2);
$script = $root . '/scripts/fetch.php';
$stub = $root . '/tests/fixtures/playwright-stub/node_modules';
$tmp = sys_get_temp_dir() . '/wrf_test_fetch_' . getmypid();
mkdir($tmp);
$path0 = (string)getenv('PATH');
$server = null;
$upstream = null;
$baseline = relayProcesses();

/** @return array{rc:int,stdout:string,stderr:string,report:array} */
$run = function (array $args, array $env = []) use ($script, $tmp, $path0): array {
    $r = runPhp($script, $args, $env + isolatedEnv($tmp) + ['PATH' => $path0]);
    $d = json_decode($r['stdout'], true);
    return $r + ['report' => is_array($d) ? $d : []];
};
$keys = static fn (array $report): string => implode(',', array_keys($report));
$notes = static fn (array $report): string => implode(';', array_map(static fn ($a) => $a['method'] . '=' . $a['note'], $report['attempts'] ?? []));
$CONTRACT = 'url,ok,method,status,bytes,out,final_url,proxy_available,config,hint,attempts,tools,error';

try {
    check(lintOk($script), 'php -l scripts/fetch.php');
    $server = startFixtureServer();
    $base = $server['url'];

    // ---- Неверный ввод: код 1, в stdout JSON-контракт, usage в stderr
    $r = $run([]);
    check($r['rc'] === 1, 'usage: без URL — код 1');
    check(($r['report']['ok'] ?? true) === false && ($r['report']['url'] ?? null) === null && str_contains((string)($r['report']['error'] ?? ''), 'usage'), 'usage: JSON с ok=false и error=usage');
    check($keys($r['report']) === $CONTRACT, 'usage: ключи JSON-контракта');
    check(str_contains($r['stderr'], 'usage:'), 'usage: текст в stderr');
    $r = $run([$base . '/ok', '--timeout', '0']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), '--timeout'), 'timeout 0 — код 1, error');
    $r = $run([$base . '/ok', '--timeout', 'abc']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), '--timeout'), 'timeout abc — код 1, error');
    $r = $run([$base . '/ok', '--timeout']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), '--timeout'), 'timeout без значения — код 1, error');

    // ---- Открытая страница: direct, тело в файл
    $out = $tmp . '/article.html';
    $r = $run([$base . '/ok', '--out', $out, '--no-wayback', '--no-chrome']);
    check($r['rc'] === 0 && ($r['report']['ok'] ?? false) === true, 'ok: код 0, ok=true');
    check($keys($r['report']) === $CONTRACT, 'ok: ключи JSON-контракта');
    check(($r['report']['method'] ?? '') === 'direct' && ($r['report']['status'] ?? 0) === 200 && ($r['report']['bytes'] ?? 0) > 100, 'ok: method=direct, status=200, bytes');
    check(($r['report']['out'] ?? '') === $out && str_contains((string)file_get_contents($out), 'Текст статьи'), 'ok: тело в файле --out');
    check(($r['report']['final_url'] ?? '') === $base . '/ok' && ($r['report']['proxy_available'] ?? true) === false && ($r['report']['hint'] ?? null) === null && ($r['report']['error'] ?? null) === null, 'ok: final_url, proxy_available=false, hint=null, error=null');
    check(count($r['report']['attempts'] ?? []) === 1 && $notes($r['report']) === 'direct=', 'ok: одна попытка direct с пустой пометкой');
    check($r['stderr'] === '', 'ok: stderr пуст');

    // ---- Редирект: final_url — итоговый адрес
    $r = $run([$base . '/redirect', '--out', $tmp . '/r.html', '--no-wayback', '--no-chrome']);
    check($r['rc'] === 0 && ($r['report']['final_url'] ?? '') === $base . '/ok', 'redirect: final_url после редиректа');

    // ---- HTTP-отказ → браузерный UA (перебор способов)
    $r = $run([$base . '/forbid', '--out', $tmp . '/f.html', '--no-wayback', '--no-chrome']);
    check($r['rc'] === 0 && ($r['report']['method'] ?? '') === 'direct-browser' && str_contains((string)file_get_contents($tmp . '/f.html'), 'Статья для браузера'), 'forbid: 403 → direct-browser отдал страницу');
    check($notes($r['report']) === 'direct=;direct-browser=' && ($r['report']['attempts'][0]['status'] ?? 0) === 403, 'forbid: попытки direct 403, direct-browser 200');

    // ---- JS-challenge без chrome и архива: все способы мимо, код 1; секрет прокси не выводится;
    //      TLS-ошибка на варианте схемы не даёт ложный hint
    $r = $run([$base . '/challenge', '--no-wayback', '--no-chrome', '--proxy', 'http://user:SECRET@127.0.0.1:1'], ['PATH' => pathOnly($tmp . '/nobin')]);
    check($r['rc'] === 1 && ($r['report']['ok'] ?? true) === false && ($r['report']['method'] ?? null) === null && ($r['report']['out'] ?? null) === null, 'challenge: код 1, ok=false, method=null, out=null');
    check(($r['report']['proxy_available'] ?? false) === true, 'challenge: proxy_available=true при --proxy');
    check(str_contains($notes($r['report']), 'direct=challenge') && str_contains($notes($r['report']), 'direct-browser=challenge') && str_contains($notes($r['report']), 'direct-variant-1=curl errno 35') && str_contains($notes($r['report']), 'proxy=curl errno 7'), 'challenge: перебор direct → direct-browser → вариант схемы → прокси');
    check(str_contains($notes($r['report']), 'jina=curl errno 7'), 'challenge: jina через прокси после JS-пометки');
    check(!str_contains($r['stdout'], 'SECRET') && !str_contains($r['stderr'], 'SECRET'), 'challenge: учётные данные прокси не попадают в stdout/stderr');
    check(($r['report']['hint'] ?? null) === null, 'challenge: TLS-ошибка на варианте схемы не даёт hint');

    // ---- JS-challenge: headless Chrome отдаёт DOM (фейковый бинарник в PATH)
    $dom = '<html><body><h1>Rendered by chrome</h1></body></html>';
    $outC = $tmp . '/chrome.html';
    $r = $run([$base . '/challenge', '--out', $outC, '--no-wayback'], ['PATH' => pathWith(fakeChromeDir($tmp, $dom))]);
    check($r['rc'] === 0 && ($r['report']['method'] ?? '') === 'chrome' && file_get_contents($outC) === $dom, 'challenge: method=chrome, тело — DOM из chrome');
    $methods = array_column($r['report']['attempts'] ?? [], 'method');
    check(in_array('chrome', $methods, true) && !in_array('jina', $methods, true) && !in_array('wayback', $methods, true), 'challenge: chrome до jina, без wayback после успеха');

    // ---- Chrome не помог: попытка зафиксирована, код 1
    $r = $run([$base . '/challenge', '--no-wayback'], ['PATH' => pathWith(fakeChromeDir($tmp, ''))]);
    check($r['rc'] === 1 && str_contains($notes($r['report']), 'chrome=chrome exit 1'), 'challenge: chrome exit 1 в attempts, код 1');

    // ---- JS-оболочка и пустое тело — отказ с пометкой
    $r = $run([$base . '/shell', '--no-wayback', '--no-chrome'], ['PATH' => pathOnly($tmp . '/nobin')]);
    check($r['rc'] === 1 && str_starts_with($notes($r['report']), 'direct=js-shell'), 'shell: пометка js-shell');
    $r = $run([$base . '/empty', '--no-wayback', '--no-chrome'], ['PATH' => pathOnly($tmp . '/nobin')]);
    check($r['rc'] === 1 && str_starts_with($notes($r['report']), 'direct=empty body'), 'empty: пометка empty body');

    // ---- 404 — не успех и не перебор до конца: попытки с HTTP-отказами, код 1
    $r = $run([$base . '/nope', '--no-wayback', '--no-chrome'], ['PATH' => pathOnly($tmp . '/nobin')]);
    check($r['rc'] === 1 && ($r['report']['ok'] ?? true) === false && str_starts_with($notes($r['report']), 'direct=;direct-browser=;direct-variant-1=curl errno 35'), '404: варианты перебраны, код 1');
    check(($r['report']['hint'] ?? null) === null, '404: hint нет');

    // ---- Чистый 403 на всех curl-способах → браузер (новый триггер, кроме JS-заглушек)
    $r = $run([$base . '/forbid403', '--out', $tmp . '/403.html', '--no-wayback', '--no-playwright'], ['PATH' => pathWith(fakeChromeDir($tmp, $dom))]);
    check($r['rc'] === 0 && ($r['report']['method'] ?? '') === 'chrome' && str_starts_with($notes($r['report']), 'direct=;direct-browser=;direct-variant-1=curl errno 35;chrome='), '403: отказ по HTTP → chrome, успех');

    // ---- chrome-proxy: chrome напрямую не прошёл, через ретранслятор к прокси с паролем — прошёл
    $upHostPort = substr($server['url'], strlen('http://'));
    $upstream = startFixtureProcess(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/fixtures/upstream-proxy.php') . ' --auth user:SECRET --log ' . escapeshellarg($tmp . '/upstream.log'));
    $r = $run([$base . '/challenge', '--out', $tmp . '/cp.html', '--no-wayback', '--no-playwright', '--proxy', 'http://user:SECRET@' . ($upstream['info']['listen'] ?? '127.0.0.1:9')], ['PATH' => pathWith(fakeChromeDir($tmp, $dom, true))]);
    $m = array_column($r['report']['attempts'] ?? [], 'method');
    check($r['rc'] === 0 && ($r['report']['method'] ?? '') === 'chrome-proxy' && file_get_contents($tmp . '/cp.html') === $dom, 'chrome-proxy: тело получено через ретранслятор');
    check(in_array('chrome', $m, true) && in_array('chrome-proxy', $m, true) && array_search('chrome-proxy', $m, true) === array_search('chrome', $m, true) + 1, 'chrome-proxy: идёт сразу после chrome');
    check(($r['report']['tools']['relay'] ?? false) === true && ($r['report']['proxy_available'] ?? false) === true, 'chrome-proxy: tools.relay=true, proxy_available=true');
    check(!str_contains($r['stdout'], 'SECRET') && !str_contains($r['stderr'], 'SECRET'), 'chrome-proxy: пароль прокси не попадает в stdout/stderr');
    check(is_file($tmp . '/upstream.log') && str_contains((string)file_get_contents($tmp . '/upstream.log'), ' auth=ok'), 'chrome-proxy: curl-попытки дошли до upstream с авторизацией');
    stopFixtureProcess($upstream);
    $upstream = null;
    $left = array_diff_key(relayProcesses(), $baseline);
    check($left === [], 'chrome-proxy: ретранслятор остановлен, процессов не осталось' . ($left ? ' — остались: ' . json_encode($left) : ''));

    // ---- chrome-proxy без chrome в PATH — не запускается
    $r = $run([$base . '/challenge', '--no-wayback', '--no-playwright', '--proxy', 'http://user:SECRET@127.0.0.1:1'], ['PATH' => pathOnly($tmp . '/nobin')]);
    $n = $notes($r['report']);
    check($r['rc'] === 1 && str_contains($n, 'chrome=no chrome binary') && !str_contains($n, 'chrome-proxy'), 'chrome-proxy: без chrome не запускается');

    // ---- playwright: заглушка модуля, системный chrome (channel); прямой запуск, затем через прокси
    $nodePath = pathWithNodeOnly($tmp);
    $pwEnv = array_merge(isolatedEnv($tmp), ['WEB_RESEARCH_FALLBACK_PLAYWRIGHT_MODULES' => $stub, 'WRF_STUB_MODE' => 'ok', 'PATH' => $nodePath ?: pathOnly($tmp . '/nobin')]);
    if ($nodePath === null) {
        check(true, 'SKIP: node нет в PATH — способ playwright в fetch.php не проверялся');
    }
    if ($nodePath !== null) {
        $r = runPhp($script, [$base . '/challenge', '--out', $tmp . '/pw.html', '--no-chrome', '--no-wayback'], $pwEnv);
        $d = json_decode($r['stdout'], true) ?: [];
        check($r['rc'] === 0 && ($d['method'] ?? '') === 'playwright' && str_contains((string)file_get_contents($tmp . '/pw.html'), 'Rendered by stub'), 'playwright: сработал после отказа curl и chrome');
        check(($d['tools']['playwright'] ?? false) === true && ($d['tools']['chrome'] ?? true) === false, 'playwright: tools отражает наличие инструментов');
        $pwAttempts = array_values(array_filter($d['attempts'] ?? [], static fn ($a) => str_starts_with((string)$a['method'], 'playwright')));
        check(count($pwAttempts) === 1 && $pwAttempts[0]['method'] === 'playwright' && $pwAttempts[0]['note'] === 'engine=chrome', 'playwright: попытка с движком в пометке');
        $pwEnv2 = array_merge($pwEnv, ['WRF_STUB_MODE' => 'fail_direct']);
        $r = runPhp($script, [$base . '/challenge', '--out', $tmp . '/pw2.html', '--no-chrome', '--no-wayback', '--proxy', 'http://u:SECRETPW@127.0.0.1:1'], $pwEnv2);
        $d = json_decode($r['stdout'], true) ?: [];
        $pwAttempts = array_values(array_filter($d['attempts'] ?? [], static fn ($a) => str_starts_with((string)$a['method'], 'playwright')));
        check($r['rc'] === 0 && ($d['method'] ?? '') === 'playwright-proxy' && count($pwAttempts) === 2 && str_contains((string)$pwAttempts[0]['note'], 'ERR_CONNECTION_RESET'), 'playwright-proxy: после провала прямого — через прокси');
        check(!str_contains($r['stdout'], 'SECRETPW') && !str_contains($r['stderr'], 'SECRETPW'), 'playwright-proxy: пароль прокси не попадает в stdout/stderr');
        $r = runPhp($script, [$base . '/challenge', '--no-chrome', '--no-wayback', '--no-playwright'], $pwEnv);
        $d = json_decode($r['stdout'], true) ?: [];
        $pwAttempts = array_values(array_filter($d['attempts'] ?? [], static fn ($a) => str_starts_with((string)$a['method'], 'playwright')));
        check($r['rc'] === 1 && $pwAttempts === [] && !str_contains(implode(';', array_column($d['attempts'] ?? [], 'note')), 'playwright'), 'no-playwright: попыток playwright нет');

    }
    // ---- playwright недоступен — попытка с пометкой, чтобы было видно, почему не пробовали
    $r = $run([$base . '/challenge', '--no-chrome', '--no-wayback'], ['PATH' => pathOnly($tmp . '/nobin')]);
    check($r['rc'] === 1 && str_contains($notes($r['report']), 'playwright=playwright not available') && ($r['report']['tools']['playwright'] ?? true) === false, 'playwright: недоступен — пометка в attempts, tools.playwright=false');

    // ---- Флаги не глотают следующий аргумент; --out по умолчанию в /tmp
    $r = $run(['--no-wayback', '--no-chrome', $base . '/ok'], ['PATH' => pathOnly($tmp . '/nobin')]);
    check($r['rc'] === 0 && ($r['report']['url'] ?? '') === $base . '/ok' && str_starts_with((string)($r['report']['out'] ?? ''), '/tmp/wrf_') && str_ends_with((string)($r['report']['out'] ?? ''), '.html'), 'flags: флаги перед URL, out по умолчанию /tmp/wrf_<hash>.html');
    if (is_file((string)($r['report']['out'] ?? ''))) {
        unlink((string)$r['report']['out']);
    }
} finally {
    stopFixtureProcess($upstream);
    stopFixtureServer($server);
    putenv('PATH=' . $path0);
    rmrf($tmp);
}

testFinish('fetch');
