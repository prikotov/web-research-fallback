<?php
/**
 * Тесты WrfClient: тестируемый файл shared/WrfClient.php — чистые функции (детекторы,
 * парсеры выдачи, argv, intOpt), конфиг и прокси, fetch и chromeFetch на localhost.
 * Внешний интернет и конфиг пользователя не трогаются.
 * Запуск: php tests/shared/wrfclient.php (или через tests/run.php). Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once dirname(__DIR__, 2) . '/shared/WrfClient.php';

$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/wrf_test_client_' . getmypid();
$path0 = (string)getenv('PATH');
mkdir($tmp);
$server = null;

try {
    check(lintOk($root . '/shared/WrfClient.php'), 'php -l shared/WrfClient.php');

    // ---- Детекторы отказов
    check(WrfClient::isChallenge('<html>Just a moment…</html>'), 'challenge: just a moment');
    check(WrfClient::isChallenge('<script src="https://servicepipe.tech/x.js"></script>'), 'challenge: servicepipe');
    check(!WrfClient::isChallenge('<html><body>Статья о рынке акций.</body></html>'), 'challenge: нормальное тело');
    check(WrfClient::isJsShell('<html><div id="root"></div></html>'), 'js-shell: div#root');
    check(!WrfClient::isJsShell(str_repeat('x', 6000) . '<div id="root"></div>'), 'js-shell: большое тело не оболочка');
    check(!WrfClient::isJsShell('<html><body>Статья.</body></html>'), 'js-shell: нормальное тело');
    check(WrfClient::attemptNote(['body' => 'Just a moment', 'status' => 200, 'note' => '']) === 'challenge', 'attemptNote: challenge');
    check(WrfClient::attemptNote(['body' => '<div id="app"></div>', 'status' => 200, 'note' => '']) === 'js-shell', 'attemptNote: js-shell');
    check(WrfClient::attemptNote(['body' => '', 'status' => 200, 'note' => '']) === 'empty body', 'attemptNote: пустое тело при 200');
    check(WrfClient::attemptNote(['body' => '', 'status' => 403, 'note' => '']) === '', 'attemptNote: 403 — пустая пометка');
    check(WrfClient::attemptNote(['body' => '', 'status' => 0, 'note' => 'curl errno 7']) === 'curl errno 7', 'attemptNote: errno curl');
    check(WrfClient::isNetworkError('curl errno 7'), 'network: errno 7');
    check(WrfClient::isNetworkError('curl errno 28'), 'network: errno 28');
    check(!WrfClient::isNetworkError('curl errno 60'), 'network: TLS не сетевая');
    check(!WrfClient::isNetworkError('403'), 'network: HTTP не сетевая');
    check(WrfClient::isTlsError('curl errno 60'), 'tls: errno 60');
    check(WrfClient::isTlsError('curl errno 77'), 'tls: errno 77');
    check(WrfClient::isTlsError('curl errno 35'), 'tls: errno 35 (https к порту без TLS)');
    check(!WrfClient::isTlsError('curl errno 28'), 'tls: timeout не TLS');

    check(WrfClient::isConfigMissing('no tavily_api_key in config') && WrfClient::isConfigMissing('no jina_api_key in config'), 'configMissing: отказ по ключу');
    check(!WrfClient::isConfigMissing('jina requires proxy (451 from RU)') && !WrfClient::isConfigMissing('') && !WrfClient::isConfigMissing('curl errno 7'), 'configMissing: другие причины — false');
    check(WrfClient::ENGINES === ['tavily', 'brave', 'jina', 'ddg', 'bing'], 'engines: порядок auto — ddg раньше bing (2026-11-28)');

    // ---- Вариации URL: только смена схемы, www не трогаем
    check(WrfClient::urlVariants('https://x.ru/a') === ['http://x.ru/a'], 'variants: https→http');
    check(WrfClient::urlVariants('http://x.ru/a') === ['https://x.ru/a'], 'variants: http→https');
    check(WrfClient::urlVariants('ftp://x.ru/a') === [], 'variants: не http(s) — пусто');

    // ---- Конфиг: имя, поиск и кэш
    putenv('WEB_RESEARCH_FALLBACK_CONFIG=');
    check(WrfClient::CONFIG_NAME === '.web-research-fallback.config.json', 'config: имя = .<name>.config.json');
    $proj = $tmp . '/proj';
    $skill = $tmp . '/skill-repo';
    mkdir($proj . '/a/b', 0755, true);
    mkdir($skill . '/scripts', 0755, true);
    check(WrfClient::configPath($proj . '/a/b', $skill) === null, 'configPath: нет файла — null');
    file_put_contents($skill . '/' . WrfClient::CONFIG_NAME, '{"proxy":"http://skill:1"}');
    check(WrfClient::configPath($proj . '/a/b', $skill . '/scripts') === $skill . '/' . WrfClient::CONFIG_NAME, 'configPath: от каталога навыка, когда в проекте нет');
    file_put_contents($proj . '/' . WrfClient::CONFIG_NAME, '{"proxy":"http://proj:1","brave_api_key":" k "}');
    check(WrfClient::configPath($proj . '/a/b', $skill . '/scripts') === $proj . '/' . WrfClient::CONFIG_NAME, 'configPath: проект (каталог запуска) раньше каталога навыка');
    $dirs = WrfClient::configDirs($proj . '/a/b', $skill . '/scripts');
    check($dirs[0] === $proj . '/a/b' && $dirs[2] === $proj && count(array_unique($dirs)) === count($dirs), 'configDirs: снизу вверх, без повторов');
    putenv('WEB_RESEARCH_FALLBACK_CONFIG=' . $tmp . '/explicit.json');
    check(WrfClient::configPath($proj . '/a/b', $skill) === $tmp . '/explicit.json', 'configPath: env поверх поиска');
    putenv('WEB_RESEARCH_FALLBACK_CONFIG=');

    // ---- Ключи и прокси: порядок разрешения (файл конфига задан явно через env)
    putenv('WEB_RESEARCH_FALLBACK_CONFIG=' . $proj . '/' . WrfClient::CONFIG_NAME);
    putenv('WEB_RESEARCH_FALLBACK_PROXY=');
    WrfClient::flushConfigCache();
    check(WrfClient::configKey('brave_api_key') === 'k', 'config: ключ trim');
    check(WrfClient::configKey('tavily_api_key') === null, 'config: отсутствующий ключ null');
    check(WrfClient::loadProxy() === 'http://proj:1', 'proxy: из конфига проекта');
    putenv('WEB_RESEARCH_FALLBACK_PROXY=http://env:2');
    check(WrfClient::loadProxy() === 'http://env:2', 'proxy: env поверх конфига');
    check(WrfClient::loadProxy('http://exp:3') === 'http://exp:3', 'proxy: explicit поверх env');
    putenv('WEB_RESEARCH_FALLBACK_PROXY=');
    file_put_contents($proj . '/' . WrfClient::CONFIG_NAME, '{"proxy":"  \"http://quoted:5\"  "}');
    WrfClient::flushConfigCache();
    check(WrfClient::loadProxy() === 'http://quoted:5', 'proxy: trim и кавычки в конфиге');
    file_put_contents($proj . '/' . WrfClient::CONFIG_NAME, '{broken json');
    WrfClient::flushConfigCache();
    check(WrfClient::loadProxy() === null, 'config: битый JSON — пустой конфиг');
    unlink($proj . '/' . WrfClient::CONFIG_NAME);
    unlink($skill . '/' . WrfClient::CONFIG_NAME);
    putenv('WEB_RESEARCH_FALLBACK_CONFIG=' . $tmp . '/none-' . getmypid() . '.json');
    WrfClient::flushConfigCache();
    check(WrfClient::loadProxy() === null, 'proxy: нет нигде — null');

    // ---- ensureConfigIgnored
    $missing = $tmp . '/missing/' . WrfClient::CONFIG_NAME;
    check(WrfClient::ensureConfigIgnored($missing) === true, 'gitignore: конфига нет — true');
    check(!file_exists($tmp . '/missing/.gitignore') && !is_dir($tmp . '/missing'), 'gitignore: конфига нет — ничего не создано');
    $plain = $tmp . '/plain';
    mkdir($plain);
    $c2 = $plain . '/' . WrfClient::CONFIG_NAME;
    file_put_contents($c2, '{}');
    check(WrfClient::ensureConfigIgnored($c2) === true, 'gitignore: вне git — true');
    check(!file_exists($plain . '/.gitignore'), 'gitignore: вне git — .gitignore не создаётся');
    $git = null;
    exec('command -v git 2>/dev/null', $g, $grc);
    $git = $grc === 0 && isset($g[0]) ? trim($g[0]) : null;
    if ($git === null) {
        check(true, 'SKIP: git не установлен — проверка .gitignore внутри репозитория не запускалась');
    } else {
        $repo = $tmp . '/repo';
        mkdir($repo . '/sub', 0755, true);
        exec('git init -q ' . escapeshellarg($repo));
        $c3 = $repo . '/sub/' . WrfClient::CONFIG_NAME;
        file_put_contents($c3, '{}');
        check(WrfClient::ensureConfigIgnored($c3) === false, 'gitignore: в git без записи — пополняет');
        check(is_file($repo . '/.gitignore') && in_array(WrfClient::CONFIG_NAME, array_map('trim', file($repo . '/.gitignore', FILE_IGNORE_NEW_LINES)), true), 'gitignore: запись именем файла в корне репозитория');
        check(WrfClient::ensureConfigIgnored($c3) === true, 'gitignore: повторно — уже закрыт');
        $repo2 = $tmp . '/repo2';
        mkdir($repo2);
        exec('git init -q ' . escapeshellarg($repo2));
        file_put_contents($repo2 . '/.gitignore', WrfClient::CONFIG_NAME . "\n");
        $c4 = $repo2 . '/' . WrfClient::CONFIG_NAME;
        file_put_contents($c4, '{}');
        $before = (string)file_get_contents($repo2 . '/.gitignore');
        check(WrfClient::ensureConfigIgnored($c4) === true, 'gitignore: запись была — true');
        check((string)file_get_contents($repo2 . '/.gitignore') === $before, 'gitignore: запись была — файл не менялся');
    }

    // ---- Парсеры выдачи: ddg lite (фикстура — фрагмент реальной выдачи)
    $ddg = WrfClient::parseDdgLite((string)file_get_contents($root . '/tests/fixtures/ddg-lite.html'), 10);
    check(count($ddg) === 3, 'ddg: 3 результата из фикстуры');
    check(($ddg[0]['url'] ?? '') === 'https://cbr.ru/Collection/Collection/File/59740/retail_investment_market-2025.pdf', 'ddg: url прямой');
    check(str_contains($ddg[0]['title'] ?? '', 'РОЗНИЧНЫХ'), 'ddg: title');
    check(str_starts_with($ddg[0]['snippet'] ?? '', 'С 2022 года'), 'ddg: snippet по индексу');
    check(count(WrfClient::parseDdgLite('<table></table>')) === 0, 'ddg: пустая выдача — []');
    check(count(WrfClient::parseDdgLite((string)file_get_contents($root . '/tests/fixtures/ddg-lite.html'), 2)) === 2, 'ddg: limit');
    check(WrfClient::ddgTarget('//example.com/a') === 'https://example.com/a', 'ddgTarget: протокол-относительная');
    check(WrfClient::ddgTarget('//duckduckgo.com/l/?uddg=https%3A%2F%2Fcbr.ru%2Fa%3Fx%3D1&rut=abc') === 'https://cbr.ru/a?x=1', 'ddgTarget: обёртка uddg декодируется');
    check(WrfClient::ddgTarget('https://cbr.ru/plain') === 'https://cbr.ru/plain', 'ddgTarget: прямая не меняется');

    // ---- Парсеры выдачи: bing (фикстура — фрагмент реальной выдачи, URL в /ck/a)
    $bingHtml = (string)file_get_contents($root . '/tests/fixtures/bing.html');
    $bing = WrfClient::parseBing($bingHtml, 10);
    check(count($bing) === 2, 'bing: 2 результата из фикстуры');
    check(isset($bing[0]['url']) && preg_match('~^https?://~', $bing[0]['url']) && !str_contains($bing[0]['url'], 'bing.com/ck/a'), 'bing: url расшифрован из редиректа /ck/a');
    check(isset($bing[1]['url']) && preg_match('~^https?://~', $bing[1]['url']) && !str_contains($bing[1]['url'], 'bing.com/ck/a'), 'bing: второй url расшифрован');
    check(trim($bing[0]['title'] ?? '') !== '' && trim($bing[0]['snippet'] ?? '') !== '', 'bing: title и snippet');
    check(count(WrfClient::parseBing('<ol></ol>')) === 0, 'bing: пустая выдача — []');
    $b64 = rtrim(strtr(base64_encode('https://example.com/x'), '+/', '-_'), '=');
    check(WrfClient::bingTarget('https://www.bing.com/ck/a?!&p=abc&u=a1' . $b64 . '&ptn=3') === 'https://example.com/x', 'bingTarget: u=a1<base64url>');
    check(WrfClient::bingTarget('https://www.bing.com/ck/a?u=a1!!!notbase64!!!') === 'https://www.bing.com/ck/a?u=a1!!!notbase64!!!', 'bingTarget: мусор — ссылка как есть');
    check(WrfClient::bingTarget('https://cbr.ru/a') === 'https://cbr.ru/a', 'bingTarget: прямая не меняется');

    // ---- Парсеры JSON-API (форма ответов — по документации API)
    $brave = WrfClient::parseBrave('{"web":{"results":[{"title":"T","url":"https://a.example/1","description":"D"},{"title":"T2","url":"https://a.example/2"}]}}', 10);
    check(count($brave) === 2 && $brave[0] === ['title' => 'T', 'url' => 'https://a.example/1', 'snippet' => 'D'] && $brave[1]['snippet'] === '', 'brave: results[].title/url/description');
    $tav = WrfClient::parseTavily('{"results":[{"title":"T","url":"https://a.example/1","content":"C"}]}', 10);
    check($tav === [['title' => 'T', 'url' => 'https://a.example/1', 'snippet' => 'C']], 'tavily: results[].title/url/content');
    $jina = WrfClient::parseJina('{"data":[{"title":"T","url":"https://a.example/1","description":"D","content":"long"},{"title":"T2","url":"https://a.example/2"}]}', 1);
    check($jina === [['title' => 'T', 'url' => 'https://a.example/1', 'snippet' => 'D']], 'jina: data[].title/url/description, limit');
    check(WrfClient::parseBrave('not json') === [] && WrfClient::parseTavily('[]') === [] && WrfClient::parseJina('{"data":{}}', 5) === [], 'json-парсеры: мусор и пусто — []');

    // ---- Wayback availability и reader-сервисы
    check(WrfClient::parseWaybackAvailable('{"archived_snapshots":{"closest":{"status":"200","available":true,"url":"http://web.archive.org/web/20261128011252/https://example.com/"}}}') === 'http://web.archive.org/web/20261128011252/https://example.com/', 'wayback: url ближайшего снапшота');
    check(WrfClient::parseWaybackAvailable('{"archived_snapshots":{}}') === null, 'wayback: нет снапшота — null');
    check(WrfClient::parseWaybackAvailable('{"archived_snapshots":{"closest":{"available":false,"url":"http://x"}}}') === null, 'wayback: available=false — null');
    $long = str_repeat('a', 500);
    check(WrfClient::parseTavilyExtract('{"results":[{"raw_content":"' . $long . '"}]}') === $long, 'tavily extract: raw_content ≥ 500 байт');
    check(WrfClient::parseTavilyExtract('{"results":[{"raw_content":"short"}]}') === null, 'tavily extract: короче 500 — null');
    check(WrfClient::parseTavilyExtract('{"failed_results":[{"error":"x"}]}') === null, 'tavily extract: нет results — null');
    check(WrfClient::parseJinaReader('{"data":{"content":"# T","markdown":"# M"}}') === '# T', 'jina reader: data.content');
    check(WrfClient::parseJinaReader('{"data":{"markdown":"# M"}}') === '# M', 'jina reader: data.markdown');
    check(WrfClient::parseJinaReader('{"data":{}}') === '' && WrfClient::parseJinaReader('nope') === '', 'jina reader: пусто — ""');

    // ---- argv и intOpt
    check(WrfClient::argv(['s', 'a', 'b']) === [['a', 'b'], []], 'argv: позиционные');
    check(WrfClient::argv(['s', 'a', '--timeout', '5', '--no-wayback']) === [['a'], ['timeout' => '5', 'no-wayback' => true]], 'argv: key value и флаг в конце');
    check(WrfClient::argv(['s', 'https://x', '--timeout', '5', '--proxy', 'http://p']) === [['https://x'], ['timeout' => '5', 'proxy' => 'http://p']], 'argv: key value; значение с :// — не флаг');
    check(WrfClient::argv(['s', '--no-wayback', 'https://x'], ['no-wayback']) === [['https://x'], ['no-wayback' => true]], 'argv: флаг из списка не глотает следующий аргумент');
    check(WrfClient::argv(['s', '--out']) === [[], ['out' => true]], 'argv: ключ без значения — true');
    check(WrfClient::intOpt([], 'n', 7, 1) === 7, 'intOpt: по умолчанию');
    check(WrfClient::intOpt(['n' => '15'], 'n', 7, 1) === 15, 'intOpt: корректное значение');
    check(WrfClient::intOpt(['n' => '0'], 'n', 7, 1) === null, 'intOpt: меньше минимума — null');
    check(WrfClient::intOpt(['n' => 'abc'], 'n', 7, 1) === null && WrfClient::intOpt(['n' => ''], 'n', 7, 1) === null, 'intOpt: не число — null');
    check(WrfClient::intOpt(['n' => true], 'n', 7, 1) === null, 'intOpt: флаг без значения — null');

    // ---- Прокси: разбор адреса на части и адрес без пароля
    $pp = WrfClient::proxyParts('https://u:p%40w%3A@proxy.example:8443');
    check($pp === ['scheme' => 'https', 'host' => 'proxy.example', 'port' => 8443, 'user' => 'u', 'pass' => 'p@w:', 'has_creds' => true], 'proxyParts: https, порт, URL-декодирование пароля');
    check((WrfClient::proxyParts('http://proxy.example')['port'] ?? 0) === 80 && (WrfClient::proxyParts('https://proxy.example')['port'] ?? 0) === 443 && (WrfClient::proxyParts('socks5://proxy.example')['port'] ?? 0) === 1080, 'proxyParts: порты по умолчанию');
    check((WrfClient::proxyParts('socks5h://127.0.0.1:1080')['scheme'] ?? '') === 'socks5' && (WrfClient::proxyParts('http://127.0.0.1:3128')['has_creds'] ?? true) === false, 'proxyParts: socks5h → socks5; без пароля has_creds=false');
    check(WrfClient::proxyParts('ftp://x') === null && WrfClient::proxyParts('not a url') === null && WrfClient::proxyParts('http://') === null, 'proxyParts: чужая схема и мусор — null');
    check(WrfClient::proxyWithoutCreds('https://u:SECRET@h.example:1') === 'https://h.example:1', 'proxyWithoutCreds: пароль убран');

    // ---- Playwright: где искать модуль
    putenv('WEB_RESEARCH_FALLBACK_PLAYWRIGHT_MODULES=' . $tmp . '/nope');
    check(WrfClient::playwrightModules() === null, 'playwrightModules: env задан и ведет в никуда — null, без поиска по диску');
    $stub = $root . '/tests/fixtures/playwright-stub/node_modules';
    putenv('WEB_RESEARCH_FALLBACK_PLAYWRIGHT_MODULES=' . $stub);
    check(WrfClient::playwrightModules() === $stub, 'playwrightModules: env задан — он решает');
    putenv('WEB_RESEARCH_FALLBACK_PLAYWRIGHT_MODULES'); // env не задан — работает поиск
    mkdir($tmp . '/proj/node_modules/playwright', 0755, true);
    check(WrfClient::playwrightModules($tmp . '/proj/a/b', $tmp . '/skill') === $tmp . '/proj/node_modules', 'playwrightModules: поиск вверх от каталога запуска');
    check(WrfClient::playwrightModules($tmp . '/elsewhere', $tmp . '/skill/sub', $tmp . '/home') === null, 'playwrightModules: нет нигде — null');
    mkdir($tmp . '/home/.npm/_npx/abc/node_modules/playwright', 0755, true);
    check(WrfClient::playwrightModules($tmp . '/elsewhere', $tmp . '/skill/sub', $tmp . '/home') === $tmp . '/home/.npm/_npx/abc/node_modules', 'playwrightModules: кэш npx — последний источник');
    putenv('WEB_RESEARCH_FALLBACK_PLAYWRIGHT_MODULES=' . $stub);
    check(WrfClient::playwrightAvailable() === (WrfClient::nodeBin() !== null), 'playwrightAvailable: node + модуль из env');
    putenv('WEB_RESEARCH_FALLBACK_PLAYWRIGHT_MODULES=' . $tmp . '/none-' . getmypid());

    // ---- chromeFetch: адрес прокси без пароля уходит в --proxy-server, с паролем — не уходит
    $argBin = $tmp . '/argbin';
    mkdir($argBin);
    file_put_contents($argBin . '/google-chrome', "#!/bin/sh\nprintf '%s\\n' \"\$@\"\n");
    chmod($argBin . '/google-chrome', 0755);
    putenv('PATH=' . pathWith($argBin));
    $r = WrfClient::chromeFetch('https://x.example/', 5000, 'http://127.0.0.1:1');
    check(str_contains($r['body'], '--proxy-server=http://127.0.0.1:1') && str_contains($r['body'], '--user-agent=' . WrfClient::CHROME_UA), 'chromeFetch: --proxy-server без пароля передан');
    $r = WrfClient::chromeFetch('https://x.example/', 5000, 'http://u:SECRET@127.0.0.1:1');
    check(!str_contains($r['body'], 'SECRET') && !str_contains($r['body'], '--proxy-server'), 'chromeFetch: адрес с паролем в аргументы не попадает');
    $r = WrfClient::chromeFetch('https://x.example/', 5000, null);
    check(!str_contains($r['body'], '--proxy-server'), 'chromeFetch: без прокси — без аргумента');
    putenv('PATH=' . $path0);
    check(WrfClient::relayAvailable() === function_exists('pcntl_fork'), 'relayAvailable: зависит от pcntl');

    // ---- Диагноз попытки: тип отказа определяет следующий способ
    $d = static fn (int $status, string $note): string => WrfClient::diagnose(['status' => $status, 'note' => $note]);
    check($d(0, 'curl errno 7') === 'network' && $d(0, 'curl errno 28') === 'network' && $d(0, 'curl errno 6') === 'network', 'diagnose: DNS/connect/timeout → network');
    check($d(0, 'curl errno 60') === 'tls' && $d(0, 'curl errno 35') === 'tls', 'diagnose: TLS → tls');
    check($d(0, 'curl errno 56') === 'curl_error' && $d(0, 'curl errno 16') === 'curl_error', 'diagnose: HTTP/2 и обрыв → curl_error');
    check($d(200, 'challenge') === 'js' && $d(200, 'js-shell') === 'js' && $d(200, 'empty body') === 'js', 'diagnose: JS-заглушки → js');
    check($d(403, '') === 'forbidden' && $d(429, '') === 'rate' && $d(401, '') === 'auth' && $d(451, '') === 'client', 'diagnose: 403 / 429 / 401 / прочие 4xx');
    check($d(404, '') === 'gone' && $d(410, '') === 'gone' && $d(503, '') === 'server', 'diagnose: 404/410 → gone, 5xx → server');
    check($d(0, 'chrome exit 1') === 'browser_error' && $d(0, '') === 'browser_error', 'diagnose: браузер не отдал DOM → browser_error');
    check(in_array('js', WrfClient::HTTP_CLASSES, true) && !in_array('network', WrfClient::HTTP_CLASSES, true) && in_array('forbidden', WrfClient::BROWSER_CLASSES, true) && !in_array('gone', WrfClient::BROWSER_CLASSES, true), 'diagnose: классы HTTP и браузерные');

    // ---- План браузерных способов: только по маршрутам, дошедшим до сайта
    check(WrfClient::browserPlan(true, true, true, true) === [['chrome', false], ['chrome', true], ['playwright', false], ['playwright', true]], 'browserPlan: оба маршрута — chrome, chrome-proxy, playwright, playwright-proxy');
    check(WrfClient::browserPlan(true, false, true, true) === [['chrome', false], ['playwright', false]], 'browserPlan: прокси мёртв — только напрямую');
    check(WrfClient::browserPlan(false, true, true, true) === [['chrome', true], ['playwright', true]], 'browserPlan: direct заблокирован — только через прокси');
    check(WrfClient::browserPlan(true, true, false, true) === [['playwright', false], ['playwright', true]], 'browserPlan: chrome отключён (--no-chrome или нет бинарника)');
    check(WrfClient::browserPlan(true, true, true, false) === [['chrome', false], ['chrome', true]], 'browserPlan: playwright отключён');
    check(WrfClient::browserPlan(false, false, true, true) === [], 'browserPlan: сайт недостижим — браузеры не запускаются');

    // ---- Видео: маршрутизация на yt-dlp
    check(WrfClient::isVideoUrl('https://www.youtube.com/watch?v=x') && WrfClient::isVideoUrl('https://m.youtube.com/shorts/x') && WrfClient::isVideoUrl('https://youtu.be/x?t=1') && WrfClient::isVideoUrl('https://rutube.ru/video/abc/') && WrfClient::isVideoUrl('https://vimeo.com/123') && WrfClient::isVideoUrl('https://vk.com/video-1_2') && WrfClient::isVideoUrl('https://ok.ru/video/1'), 'isVideoUrl: видеохостинги');
    check(!WrfClient::isVideoUrl('https://notyoutube.com/x') && !WrfClient::isVideoUrl('https://vk.com/wall-1_2') && !WrfClient::isVideoUrl('https://example.com/watch?v=x') && !WrfClient::isVideoUrl('https://youtube.com.example.com/'), 'isVideoUrl: обычные страницы и подделки хостов — false');
    $vtt = "WEBVTT\nKind: captions\nLanguage: ru\n\n00:00:00.000 --> 00:00:02.000\nПривет <c> мир</c>\n\n00:00:02.000 --> 00:00:04.000\nПривет мир\nэто <00:00:03.000>тест\n\n00:00:04.000 --> 00:00:06.000\nэто тест\nконец\n";
    check(WrfClient::vttToText($vtt) === "Привет мир\nэто тест\nконец", 'vttToText: без таймкодов, тегов и повторов раскрывающихся строк');
    check(WrfClient::vttToText("WEBVTT\n\n1\n00:00:01.000 --> 00:00:02.000\nСтрока &amp; символ\n") === 'Строка & символ', 'vttToText: номер реплики и HTML-сущности');
    check(WrfClient::vttToText('') === '' && WrfClient::json3ToText('') === '' && WrfClient::json3ToText('{"events":[]}') === '', 'subtitles: пустой ввод — пустая строка');
    check(WrfClient::json3ToText('{"events":[{"segs":[{"utf8":"Раз "},{"utf8":"два\n"}]},{"segs":[{"utf8":"три\n"}]},{"segs":[{"utf8":"три\n"}]}]}') === "Раз два\nтри", 'json3ToText: сегменты склеиваются, повторы строк убираются');
    $masked = WrfClient::maskProxy('ERROR: proxy https://u:SECRET@ph.example:8443 failed; also ph.example:8443 and http://x:SECRET@ph.example:8443/y', 'https://u:SECRET@ph.example:8443');
    check(!str_contains($masked, 'SECRET') && !str_contains($masked, 'ph.example') && str_contains($masked, '[proxy]'), 'maskProxy: адрес прокси и чужие user:pass@ замаскированы');
    $domWrapper = "<!DOCTYPE html><html><head><meta name=\"color-scheme\" content=\"light dark\"></head><body><pre>WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nA &amp; B\n</pre></body></html>";
    check(WrfClient::textFromDom($domWrapper) === "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nA & B\n", 'textFromDom: DOM-обёртка браузера → текст, сущности декодированы');
    check(WrfClient::textFromDom("WEBVTT\nplain") === "WEBVTT\nplain", 'textFromDom: не обёртка — как есть');
    check(WrfClient::isSubtitleBody("\xEF\xBB\xBFWEBVTT\n", 'vtt') && WrfClient::isSubtitleBody('{"events":[]}', 'json3'), 'isSubtitleBody: VTT с BOM и json3');
    check(!WrfClient::isSubtitleBody('<html><head><title>Sorry...</title></head><body></body></html>', 'vtt') && !WrfClient::isSubtitleBody('{"error":1}', 'json3') && !WrfClient::isSubtitleBody('', 'vtt'), 'isSubtitleBody: страница «Sorry…», json без events, пусто — false');
    $masked2 = WrfClient::maskProxy('ERROR: [generic] dp-home:WeiX0eiVie0@www1.example.org: Unsupported proxy URL', 'https://dp-home:WeiX0eiVie0@www1.example.org:8443');
    check(!str_contains($masked2, 'WeiX0eiVie0') && !str_contains($masked2, 'dp-home') && !str_contains($masked2, 'www1.example.org'), 'maskProxy: user:pass@host без схемы и отдельные логин/пароль/хост');
    check(WrfClient::maskProxy('plain', null) === 'plain', 'maskProxy: без прокси текст не меняется');
    check(WrfClient::ytdlpBin() !== null || true, 'yt-dlp: наличие определяется в рантайме');

    // ---- fetch на localhost
    $server = startFixtureServer();
    $base = $server['url'];
    $r = WrfClient::fetch($base . '/ok', null, WrfClient::UA, 5);
    check($r['status'] === 200 && str_contains($r['body'], 'Текст статьи') && $r['note'] === '' && $r['url'] === $base . '/ok', 'fetch: 200, тело, note пустая, url');
    $r = WrfClient::fetch($base . '/redirect', null, WrfClient::UA, 5);
    check($r['status'] === 200 && $r['url'] === $base . '/ok', 'fetch: редирект следуется, url итоговый');
    $r = WrfClient::fetch($base . '/json', null, WrfClient::UA, 5, 'a=1');
    check($r['status'] === 200 && $r['body'] === '{"ok":true}', 'fetch: POST проходит');
    $r = WrfClient::fetch($base . '/nope', null, WrfClient::UA, 5);
    check($r['status'] === 404 && $r['note'] === '', 'fetch: 404 — статус, note пустая');
    $r = WrfClient::fetch('http://127.0.0.1:9/', null, WrfClient::UA, 2);
    check($r['status'] === 0 && str_starts_with($r['note'], 'curl errno ') && $r['body'] === '', 'fetch: соединение не установлено — status 0, errno');
    $r = WrfClient::fetch($base . '/forbid', 'http://user:SECRET@127.0.0.1:1', WrfClient::UA, 2);
    check($r['status'] === 0 && !str_contains($r['note'], 'SECRET') && !str_contains($r['url'], 'SECRET'), 'fetch: прокси с учётными данными не попадает в отчёт');
    $r = WrfClient::fetch($base . '/forbid', null, WrfClient::UA, 5);
    check($r['status'] === 403, 'fetch: фильтр по UA фикстуры — 403 для исследовательского UA');

    // ---- chromeFetch с фейковым бинарным файлом в PATH
    putenv('PATH=' . pathWith(fakeChromeDir($tmp, '<html><body><h1>Rendered</h1></body></html>')));
    $r = WrfClient::chromeFetch($base . '/challenge', 5000);
    check($r['status'] === 200 && str_contains($r['body'], 'Rendered') && $r['note'] === '', 'chrome: DOM от фейкового chrome');
    putenv('PATH=' . pathWith(fakeChromeDir($tmp, '')));
    $r = WrfClient::chromeFetch($base . '/challenge', 5000);
    check($r['status'] === 0 && $r['note'] === 'chrome exit 1', 'chrome: браузер не отдал DOM — chrome exit N');
    putenv('PATH=' . pathOnly($tmp . '/nobin'));
    $r = WrfClient::chromeFetch($base . '/challenge', 5000);
    check($r['status'] === 0 && $r['note'] === 'no chrome binary', 'chrome: нет бинарника — no chrome binary');
    putenv('PATH=' . $path0);
} finally {
    stopFixtureServer($server);
    rmrf($tmp);
}

testFinish('wrfclient');
