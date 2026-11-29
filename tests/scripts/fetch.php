<?php
/**
 * Тесты fetch: тестируемый файл scripts/fetch.php — вызов скрипта как его зовёт агент.
 * Fixture — локальный HTTP-сервер (tests/fixtures/router.php), фейковый chrome и yt-dlp в PATH,
 * поддельный upstream-прокси с Basic-auth (для chrome-proxy / playwright-proxy) и заглушка модуля playwright.
 * Проверяются код выхода, JSON-контракт stdout, выбор способа по типу отказа, отсутствие секрета в выводе.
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
$methods = static fn (array $report): array => array_column($report['attempts'] ?? [], 'method');
$notes = static fn (array $report): string => implode(';', array_map(static fn ($a) => $a['method'] . '=' . $a['status'] . '=' . $a['note'], $report['attempts'] ?? []));
$leak = static fn (array $r): bool => str_contains($r['stdout'], 'SECRET') || str_contains($r['stderr'], 'SECRET');
$CONTRACT = 'url,ok,method,status,bytes,out,final_url,proxy_available,config,hint,attempts,tools,diagnosis,error';
$dom = '<html><body><h1>Rendered by chrome</h1></body></html>';
$nobin = null;

try {
    check(lintOk($script), 'php -l scripts/fetch.php');
    $server = startFixtureServer();
    $base = $server['url'];
    $hp = substr($base, strlen('http://'));
    $nobin = pathOnly($tmp . '/nobin');
    $nodePath = pathWithNodeOnly($tmp);
    $ytdlpBin = fakeYtdlpDir($tmp);
    $stubLog = $tmp . '/stub.log';

    // ---- Неверный ввод: код 1, в stdout JSON-контракт, usage в stderr
    $r = $run([]);
    check($r['rc'] === 1 && ($r['report']['ok'] ?? true) === false && str_contains((string)($r['report']['error'] ?? ''), 'usage'), 'usage: без URL — код 1, JSON с error=usage');
    check($keys($r['report']) === $CONTRACT, 'usage: ключи JSON-контракта');
    check(array_keys($r['report']['tools'] ?? []) === ['chrome', 'relay', 'playwright', 'ytdlp'], 'tools: chrome, relay, playwright, ytdlp');
    check(str_contains($r['stderr'], 'usage:') && str_contains($r['stderr'], '--no-ytdlp'), 'usage: текст с флагами в stderr');
    foreach ([['--timeout', '0'], ['--timeout', 'abc'], ['--timeout'], ['--timeout', '-1']] as $bad) {
        $r = $run(array_merge([$base . '/ok'], $bad));
        check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), '--timeout'), 'timeout ' . implode(' ', $bad) . ' — код 1, error');
    }

    // ---- Открытая страница: одна попытка direct, тело в файл
    $out = $tmp . '/article.html';
    $r = $run([$base . '/ok', '--out', $out, '--no-wayback', '--no-chrome'], ['PATH' => $nobin]);
    check($r['rc'] === 0 && ($r['report']['ok'] ?? false) === true && $keys($r['report']) === $CONTRACT, 'ok: код 0, ok=true, контракт');
    check(($r['report']['method'] ?? '') === 'direct' && ($r['report']['status'] ?? 0) === 200 && ($r['report']['bytes'] ?? 0) > 100, 'ok: method=direct, status=200, bytes');
    check(($r['report']['out'] ?? '') === $out && str_contains((string)file_get_contents($out), 'Текст статьи'), 'ok: тело в файле --out');
    check(($r['report']['final_url'] ?? '') === $base . '/ok' && ($r['report']['proxy_available'] ?? true) === false && ($r['report']['hint'] ?? null) === null && ($r['report']['diagnosis'] ?? null) === null && $r['stderr'] === '', 'ok: final_url, proxy_available=false, hint=null, diagnosis=null, stderr пуст');
    check($methods($r['report']) === ['direct'], 'ok: одна попытка direct');

    // ---- Редирект: final_url — итоговый адрес
    $r = $run([$base . '/redirect', '--out', $tmp . '/r.html', '--no-wayback', '--no-chrome'], ['PATH' => $nobin]);
    check($r['rc'] === 0 && ($r['report']['final_url'] ?? '') === $base . '/ok', 'redirect: final_url после редиректа');

    // ---- 403 по UA: достаточно браузерных заголовков — браузеры и прокси не нужны
    $r = $run([$base . '/forbid', '--out', $tmp . '/f.html', '--no-wayback'], ['PATH' => pathWith(fakeChromeDir($tmp, $dom))]);
    check($r['rc'] === 0 && ($r['report']['method'] ?? '') === 'direct-browser' && $methods($r['report']) === ['direct', 'direct-browser'], 'forbid: 403 → direct-browser отдал страницу, дальше ничего не запускалось');

    // ---- 403 всем curl: заголовки не помогли, прокси нет → браузер; вариантов схемы больше нет
    $r = $run([$base . '/forbid403', '--out', $tmp . '/403.html', '--no-wayback', '--no-playwright'], ['PATH' => pathWith(fakeChromeDir($tmp, $dom))]);
    check($r['rc'] === 0 && ($r['report']['method'] ?? '') === 'chrome' && $methods($r['report']) === ['direct', 'direct-browser', 'chrome'], '403: заголовки → браузер; без вариантов схемы');

    // ---- TLS: сертификату не доверяем → http-вариант того же адреса; hint объясняет
    $r = $run(['https://' . $hp . '/ok', '--out', $tmp . '/tls.html', '--no-wayback'], ['PATH' => $nobin]);
    check($r['rc'] === 0 && ($r['report']['method'] ?? '') === 'direct-variant-1' && str_contains((string)file_get_contents($tmp . '/tls.html'), 'Текст статьи'), 'tls: direct errno 60/35 → http-вариант отдал страницу');
    check($methods($r['report']) === ['direct', 'direct-variant-1'] && str_contains((string)($r['report']['hint'] ?? ''), 'gosuslugi.ru/crt'), 'tls: две попытки, hint про сертификаты');

    // ---- Сеть: маршрут заблокирован → прокси → открытый http-вариант → архив; браузеров нет
    $r = $run(['http://127.0.0.1:9/x', '--no-wayback', '--proxy', 'http://user:SECRET@127.0.0.1:1'], ['PATH' => $nobin]);
    check($r['rc'] === 1 && $methods($r['report']) === ['direct', 'proxy', 'direct-variant-1'] && ($r['report']['diagnosis'] ?? '') === 'network' && !$leak($r), 'network: direct → proxy → http-вариант; diagnosis=network; без браузеров');

    // ---- 404 / 401 / 5xx: помогает только архив — браузеры и reader не запускаются
    foreach ([['/nope', 'gone', 404], ['/auth401', 'auth', 401], ['/boom', 'server', 500]] as [$path, $diagName, $code]) {
        $r = $run([$base . $path, '--no-wayback'], ['PATH' => pathWith(fakeChromeDir($tmp, $dom))]);
        check($r['rc'] === 1 && $methods($r['report']) === ['direct'] && ($r['report']['attempts'][0]['status'] ?? 0) === $code && ($r['report']['diagnosis'] ?? '') === $diagName, "$code ($diagName): одна попытка direct, дальше только архив");
    }

    // ---- JS-заглушка: curl-варианты бесполезны — сразу браузеры; инструменты отключены → reader → архив
    $r = $run([$base . '/challenge', '--no-wayback', '--no-chrome', '--no-playwright', '--proxy', 'http://user:SECRET@127.0.0.1:1'], ['PATH' => $nobin]);
    check($r['rc'] === 1 && $methods($r['report']) === ['direct', 'proxy', 'jina'] && ($r['report']['diagnosis'] ?? '') === 'js' && !$leak($r), 'challenge: direct → proxy (другой IP мог отдать сразу) → jina; без direct-browser и вариантов схемы');
    $r = $run([$base . '/challenge', '--no-wayback', '--no-chrome'], ['PATH' => $nobin]);
    check($r['rc'] === 1 && $methods($r['report']) === ['direct', 'playwright'] && str_ends_with($notes($r['report']), 'playwright==playwright not available (node or module missing)'), 'challenge: playwright недоступен — пометка, чтобы было видно, почему не пробовали');

    // ---- Пустое тело при 200: неоднозначно — одна retry с браузерными заголовками, затем браузеры
    $r = $run([$base . '/empty', '--no-wayback', '--no-chrome', '--no-playwright'], ['PATH' => $nobin]);
    check($r['rc'] === 1 && $methods($r['report']) === ['direct', 'direct-browser'] && ($r['report']['diagnosis'] ?? '') === 'js', 'empty: direct → direct-browser → (инструменты отключены)');

    // ---- chrome-proxy: Chrome напрямую не прошёл, через ретранслятор к рабочему прокси — прошёл
    $upstream = startFixtureProcess(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/fixtures/upstream-proxy.php') . ' --auth user:SECRET --log ' . escapeshellarg($tmp . '/upstream.log'));
    $upAddr = (string)($upstream['info']['listen'] ?? '127.0.0.1:9');
    $r = $run([$base . '/challenge', '--out', $tmp . '/cp.html', '--no-wayback', '--no-playwright', '--proxy', 'http://user:SECRET@' . $upAddr], ['PATH' => pathWith(fakeChromeDir($tmp, $dom, true))]);
    check($r['rc'] === 0 && ($r['report']['method'] ?? '') === 'chrome-proxy' && file_get_contents($tmp . '/cp.html') === $dom, 'chrome-proxy: тело получено через ретранслятор к рабочему прокси');
    check($methods($r['report']) === ['direct', 'proxy', 'chrome', 'chrome-proxy'], 'chrome-proxy: порядок direct → proxy → chrome → chrome-proxy');
    check(($r['report']['tools']['relay'] ?? false) === true && ($r['report']['proxy_available'] ?? false) === true && !$leak($r), 'chrome-proxy: tools.relay=true; пароль не попадает в stdout/stderr');
    check(is_file($tmp . '/upstream.log') && substr_count((string)file_get_contents($tmp . '/upstream.log'), ' auth=ok') >= 1, 'chrome-proxy: curl через прокси дошёл до upstream с авторизацией');
    stopFixtureProcess($upstream);
    $upstream = null;
    check(relayProcesses() === $baseline, 'chrome-proxy: ретранслятор остановлен' . ($x = array_diff_key(relayProcesses(), $baseline) ? ' — остались: ' . json_encode($x) : ''));

    // ---- Мёртвый прокси: браузеры через него не запускаются
    $r = $run([$base . '/challenge', '--no-wayback', '--no-playwright', '--proxy', 'http://user:SECRET@127.0.0.1:1'], ['PATH' => pathWith(fakeChromeDir($tmp, $dom, true))]);
    check($r['rc'] === 1 && $methods($r['report']) === ['direct', 'proxy', 'chrome', 'jina'] && ($r['report']['proxy_available'] ?? false) === true && !$leak($r), 'dead proxy: proxy errno 7 → chrome напрямую, chrome-proxy не запускался, jina через мёртвый прокси тоже мимо');

    // ---- playwright: заглушка модуля; напрямую, затем через рабочий прокси
    if ($nodePath !== null) {
        $pwEnv = array_merge(isolatedEnv($tmp), ['WEB_RESEARCH_FALLBACK_PLAYWRIGHT_MODULES' => $stub, 'WRF_STUB_MODE' => 'ok', 'PATH' => pathWithNodeOnly($tmp)]);
        $r = runPhp($script, [$base . '/challenge', '--out', $tmp . '/pw.html', '--no-chrome', '--no-wayback'], $pwEnv);
        $d = json_decode($r['stdout'], true) ?: [];
        check($r['rc'] === 0 && ($d['method'] ?? '') === 'playwright' && $methods($d) === ['direct', 'playwright'] && str_contains((string)($d['attempts'][1]['note'] ?? ''), 'engine=chrome'), 'playwright: JS-заглушка → сразу playwright (движок в пометке), без curl-вариантов');
        check(($d['tools']['playwright'] ?? false) === true && ($d['tools']['chrome'] ?? true) === false && str_contains((string)file_get_contents($tmp . '/pw.html'), 'Rendered by stub'), 'playwright: tools отражает инструменты, тело в out');
        $upstream = startFixtureProcess(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/fixtures/upstream-proxy.php') . ' --auth u:SECRETPW --log ' . escapeshellarg($tmp . '/upstream2.log'));
        $r = runPhp($script, [$base . '/challenge', '--out', $tmp . '/pw2.html', '--no-chrome', '--no-wayback', '--proxy', 'http://u:SECRETPW@' . $upstream['info']['listen']], array_merge($pwEnv, ['WRF_STUB_MODE' => 'fail_direct']));
        $d = json_decode($r['stdout'], true) ?: [];
        check($r['rc'] === 0 && ($d['method'] ?? '') === 'playwright-proxy' && $methods($d) === ['direct', 'proxy', 'playwright', 'playwright-proxy'], 'playwright-proxy: прямой не прошёл → через рабочий прокси');
        check(!str_contains($r['stdout'], 'SECRETPW') && !str_contains($r['stderr'], 'SECRETPW'), 'playwright-proxy: пароль не попадает в stdout/stderr');
        stopFixtureProcess($upstream);
        $upstream = null;
        $r = runPhp($script, [$base . '/challenge', '--no-chrome', '--no-wayback', '--no-playwright'], $pwEnv);
        check($r['rc'] === 1 && !in_array('playwright', $methods(json_decode($r['stdout'], true) ?: []), true), 'no-playwright: попыток playwright нет');
    } else {
        check(true, 'SKIP: node нет в PATH — способы playwright в fetch.php не проверялись');
    }

    // ---- Видео: содержимое даёт yt-dlp; субтитры скачивает навык; перебор способов не запускается
    $yt = 'https://www.youtube.com/watch?v=abc123';
    $upstream = startFixtureProcess(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tests/fixtures/upstream-proxy.php') . ' --auth user:SECRET --log ' . escapeshellarg($tmp . '/upstream-video.log'));
    $upAddr = (string)($upstream['info']['listen'] ?? '127.0.0.1:9');
    $ytEnv = ['PATH' => pathWith($ytdlpBin), 'WRF_STUB_LOG' => $stubLog, 'WRF_STUB_FIX' => $base];
    @unlink($stubLog . '.args');
    $r = $run([$yt, '--out', $tmp . '/video.md', '--proxy', 'http://user:SECRET@' . $upAddr], $ytEnv + ['WRF_STUB_MODE' => 'ok']);
    check($r['rc'] === 0 && ($r['report']['method'] ?? '') === 'yt-dlp' && $methods($r['report']) === ['yt-dlp'] && ($r['report']['tools']['ytdlp'] ?? false) === true && array_key_exists('diagnosis', $r['report']) && $r['report']['diagnosis'] === null, 'video: одна попытка yt-dlp, без curl и браузеров');
    $body = (string)@file_get_contents($tmp . '/video.md');
    check(str_contains($body, '# Тестовый ролик') && str_contains($body, '2026-11-28') && substr_count($body, 'Оригинал строка') === 1 && str_contains($body, 'вторая строка') && str_contains($body, 'субтитры (ru, ручные, curl-proxy)'), 'video: markdown с метаданными и транскриптом без повторов; дорожка скачана навыком через прокси');
    check(($r['report']['attempts'][0]['note'] ?? '') === 'subtitles=ru via curl-proxy', 'video: пометка — язык и способ скачивания');
    $args = is_file($stubLog . '.args') ? (string)file_get_contents($stubLog . '.args') : '';
    check(str_contains($args, '--config-location') && !str_contains($args, 'SECRET-IN-ARGV') && str_contains($args, "--proxy http://user:SECRET@127.0.0.1:") && !str_contains($args, '--write-subs'), 'video: прокси — в конфиге (с --), не в аргументах; yt-dlp субтитры сам не качает');
    check(!$leak($r) && glob(sys_get_temp_dir() . '/wrf_ytdlp_*') === [], 'video: пароля нет в выводе, рабочий каталог удалён');
    check(is_file($tmp . '/upstream-video.log') && str_contains((string)file_get_contents($tmp . '/upstream-video.log'), 'subs.vtt auth=ok'), 'video: запрос субтитров пошёл через прокси с авторизацией');

    // приоритет языков по умолчанию: оригинал → ru → en; автопереводы (ru-en) не пробуются
    $r = $run([$yt, '--out', $tmp . '/v4.md'], $ytEnv + ['WRF_STUB_MODE' => 'urls']);
    $body4 = (string)@file_get_contents($tmp . '/v4.md');
    check($r['rc'] === 0 && ($r['report']['attempts'][0]['note'] ?? '') === 'subtitles=en via curl', 'subs order: оригинал (en, авто) взят сразу, заблокированная ru не тратила времени');
    check(str_contains($body4, 'субтитры (en — оригинал, авто, curl)') && str_contains($body4, '## Транскрипт (en)') && substr_count($body4, 'Оригинал строка') === 1 && str_contains($body4, 'вторая строка'), 'subs order: формат vtt выбран из списка форматов, транскрипт без повторов, источник указан');
    // явный порядок ru первым: ручная ru заблокирована (429) → следующая дорожка
    $r = $run([$yt, '--out', $tmp . '/v4b.md', '--subs', 'ru,origin,en'], $ytEnv + ['WRF_STUB_MODE' => 'urls']);
    check($r['rc'] === 0 && ($r['report']['attempts'][0]['note'] ?? '') === 'subtitles=en via curl; failed: ru:429', 'subs order: --subs ru,origin — ru 429 → оригинал, пометка объясняет');
    $r = $run([$yt, '--subs', 'ru,,xx'], $ytEnv + ['WRF_STUB_MODE' => 'ok']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), '--subs'), 'subs: неверный список языков — код 1, error');

    // curl получает 429 на обе дорожки: без браузера — метаданные с честной пометкой
    $r = $run([$yt, '--out', $tmp . '/v5.md', '--subs', 'ru,origin'], $ytEnv + ['WRF_STUB_MODE' => 'urls-blocked']);
    check($r['rc'] === 0 && ($r['report']['method'] ?? '') === 'yt-dlp' && ($r['report']['attempts'][0]['note'] ?? '') === 'no subtitles: ru:429, en:429' && str_contains((string)@file_get_contents($tmp . '/v5.md'), 'субтитров нет (ru:429, en:429)'), 'subs blocked: без браузера — метаданные, пометка no subtitles с причинами');
    // то же с браузером: curl 429 → chrome отдаёт DOM-обёртку с VTT → транскрипт получен
    $vttDom = "<!DOCTYPE html><html><head><meta name=\"color-scheme\" content=\"light dark\"></head><body><pre>WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nОригинал &lt;c&gt; строка&lt;/c&gt;\n\n00:00:02.000 --> 00:00:04.000\nОригинал строка\nвторая строка\n</pre></body></html>";
    // PATH: фейковый chrome и фейковый yt-dlp впереди системных (системный yt-dlp затемнён)
    $r = $run([$yt, '--out', $tmp . '/v6.md', '--subs', 'ru,origin', '--proxy', 'http://user:SECRET@' . $upAddr], array_merge($ytEnv, ['PATH' => fakeChromeDir($tmp, $vttDom) . ':' . pathWith($ytdlpBin), 'WRF_STUB_MODE' => 'urls-blocked']));
    $body6 = (string)@file_get_contents($tmp . '/v6.md');
    check($r['rc'] === 0 && ($r['report']['attempts'][0]['note'] ?? '') === 'subtitles=ru via chrome-proxy' && str_contains($body6, '## Транскрипт (ru)') && substr_count($body6, 'Оригинал строка') === 1 && str_contains($body6, 'субтитры (ru — перевод, ручные, chrome-proxy)'), 'subs via chrome: curl 429 → chrome через ретранслятор; DOM-обёртка распакована, повторы убраны');
    stopFixtureProcess($upstream);
    $upstream = null;
    check(relayProcesses() === $baseline, 'subs via chrome: ретранслятор остановлен' . ($x = array_diff_key(relayProcesses(), $baseline) ? ' — остались: ' . json_encode($x) : ''));

    $r = $run([$yt, '--no-ytdlp'], ['PATH' => $ytdlpBin]);
    check($r['rc'] === 1 && $notes($r['report']) === 'yt-dlp==disabled by --no-ytdlp' && ($r['report']['diagnosis'] ?? '') === 'video', 'video: --no-ytdlp — пометка, diagnosis=video');
    $r = $run([$yt], ['PATH' => $nobin]);
    check($r['rc'] === 1 && $notes($r['report']) === 'yt-dlp==yt-dlp not available' && str_contains((string)($r['report']['hint'] ?? ''), 'yt-dlp') && ($r['report']['diagnosis'] ?? '') === 'video', 'video: без yt-dlp — подсказка установить, diagnosis=video');
    $r = $run([$yt, '--proxy', 'http://user:SECRET@127.0.0.1:1'], $ytEnv + ['WRF_STUB_MODE' => 'fail']);
    check($r['rc'] === 1 && str_starts_with((string)($r['report']['attempts'][0]['note'] ?? ''), 'yt-dlp: ERROR') && !str_contains((string)($r['report']['attempts'][0]['note'] ?? ''), 'SECRET') && !str_contains((string)($r['report']['attempts'][0]['note'] ?? ''), '127.0.0.1:1'), 'video: ошибка yt-dlp — в пометке, адрес прокси замаскирован');
    $r = $run([$yt, '--out', $tmp . '/video2.md'], $ytEnv + ['WRF_STUB_MODE' => 'nosubs']);
    check($r['rc'] === 0 && ($r['report']['attempts'][0]['note'] ?? '') === 'no subtitles' && str_contains((string)file_get_contents($tmp . '/video2.md'), 'только метаданные — субтитров нет — у ролика нет дорожек'), 'video: без дорожек — метаданные, пометка no subtitles');
    $r = $run(['https://vk.com/video-1_2', '--out', $tmp . '/v3.md'], $ytEnv + ['WRF_STUB_MODE' => 'ok']);
    check($r['rc'] === 0 && ($r['report']['method'] ?? '') === 'yt-dlp', 'video: vk.com/video — тоже видео');

    // ---- Флаги не глотают следующий аргумент; --out по умолчанию в /tmp
    $r = $run(['--no-wayback', '--no-chrome', '--no-playwright', $base . '/ok'], ['PATH' => $nobin]);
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
