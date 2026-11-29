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

    check(WrfClient::isConfigMissing('no tavily_api_key in config') && WrfClient::isConfigMissing('no jina_api_key in config'), 'configMissing: отказ по ключу');
    check(!WrfClient::isConfigMissing('jina requires proxy (451 from RU)') && !WrfClient::isConfigMissing('') && !WrfClient::isConfigMissing('curl errno 7'), 'configMissing: другие причины — false');
    check(WrfClient::ENGINES === ['tavily', 'brave', 'jina', 'ddg', 'bing'], 'engines: порядок auto — ddg раньше bing (2026-11-28)');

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

    // ---- toolConfig: конфиг для стороннего инструмента — секрет в файле 0600, наружу только путь
    putenv('WEB_RESEARCH_FALLBACK_CONFIG=' . $proj . '/' . WrfClient::CONFIG_NAME);
    file_put_contents($proj . '/' . WrfClient::CONFIG_NAME, '{"proxy":"http://u:SECRET@p.example:3128","jina_api_key":"JKEY"}');
    WrfClient::flushConfigCache();
    $before = glob(sys_get_temp_dir() . '/wrf_*.conf') ?: [];
    $tc = WrfClient::toolConfig('ytdlp');
    check($tc['ok'] && is_string($tc['path']) && is_file($tc['path']) && (fileperms($tc['path']) & 0777) === 0600 && file_get_contents($tc['path']) === "--proxy http://u:SECRET@p.example:3128\n" && $tc['proxy'] === true && !str_contains(json_encode($tc), 'SECRET'), 'toolConfig ytdlp: файл 0600 с --proxy, proxy:true, в отчёте только путь');
    @unlink((string)$tc['path']);
    $tc = WrfClient::toolConfig('curl');
    $c = (string)file_get_contents((string)$tc['path']);
    check(str_starts_with($c, "proxy = \"http://u:SECRET@p.example:3128\"\n") && str_contains($c, 'user-agent = "' . WrfClient::UA_BROWSER . '"') && substr_count($c, 'header = "') === count(WrfClient::BROWSER_HEADERS) && str_contains($c, 'connect-timeout = 15'), 'toolConfig curl: proxy + UA + браузерные заголовки + connect-timeout');
    @unlink((string)$tc['path']);
    $tc = WrfClient::toolConfig('curl-plain');
    check(file_get_contents((string)$tc['path']) === "proxy = \"http://u:SECRET@p.example:3128\"\n", 'toolConfig curl-plain: только proxy');
    @unlink((string)$tc['path']);
    $tc = WrfClient::toolConfig('jina');
    $c = (string)file_get_contents((string)$tc['path']);
    check(str_contains($c, 'header = "Accept: application/json"') && str_contains($c, 'header = "Authorization: Bearer JKEY"') && str_contains($c, 'user-agent'), 'toolConfig jina: профиль curl + Accept json + ключ из конфига');
    @unlink((string)$tc['path']);
    check(WrfClient::toolConfig('git')['ok'] === false && str_contains((string)WrfClient::toolConfig('git')['error'], 'unknown tool'), 'toolConfig: неизвестный инструмент — ошибка');
    check(WrfClient::toolConfig('tavily')['ok'] === false && str_contains((string)WrfClient::toolConfig('tavily')['error'], 'no tavily_api_key'), 'toolConfig tavily: без ключа — ошибка');
    file_put_contents($proj . '/' . WrfClient::CONFIG_NAME, '{}');
    WrfClient::flushConfigCache();
    $tc = WrfClient::toolConfig('curl');
    check($tc['ok'] && $tc['proxy'] === false && !str_contains((string)file_get_contents((string)$tc['path']), 'proxy =') && str_contains((string)file_get_contents((string)$tc['path']), 'user-agent'), 'toolConfig curl без прокси: профиль без proxy, proxy:false');
    @unlink((string)$tc['path']);
    check(WrfClient::toolConfig('ytdlp')['ok'] === false && WrfClient::toolConfig('curl-plain')['ok'] === false, 'toolConfig: ytdlp и curl-plain без прокси — ошибка');
    check(WrfClient::toolConfig('ytdlp', 'http://x:1')['ok'] === true && WrfClient::toolConfig('ytdlp', 'ftp://x')['ok'] === false, 'toolConfig: явный --proxy работает, чужая схема — ошибка');
    foreach (glob(sys_get_temp_dir() . '/wrf_*.conf') ?: [] as $f) {
        if (!in_array($f, $before, true)) {
            @unlink($f);
        }
    }
    putenv('WEB_RESEARCH_FALLBACK_CONFIG=' . $tmp . '/none-' . getmypid());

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
