<?php
/**
 * Тесты tool-conf: тестируемый файл scripts/tool-conf.php — конфиг с прокси для
 * стороннего инструмента (yt-dlp, curl): секрет в файле 0600, наружу только путь.
 * Запуск: php tests/scripts/tool-conf.php (или через tests/run.php). Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once dirname(__DIR__, 2) . '/shared/WrfClient.php';

$root = dirname(__DIR__, 2);
$script = $root . '/scripts/tool-conf.php';
$tmp = sys_get_temp_dir() . '/wrf_test_tc_' . getmypid();
mkdir($tmp);
// чужие конфиги в /tmp (от живых прогонов) не считаем: проверяем только прирост
$confBefore = glob(sys_get_temp_dir() . '/wrf_*.conf') ?: [];
$cfg = $tmp . '/.web-research-fallback.config.json';
file_put_contents($cfg, '{}');

/** @return array{rc:int,stdout:string,stderr:string,report:array} */
$run = function (array $args, array $env = []) use ($script, $tmp, $cfg): array {
    $r = runPhp($script, $args, $env + ['WEB_RESEARCH_FALLBACK_CONFIG' => $cfg, 'WEB_RESEARCH_FALLBACK_PROXY' => '']);
    $d = json_decode($r['stdout'], true);
    return $r + ['report' => is_array($d) ? $d : []];
};

try {
    check(lintOk($script), 'php -l scripts/tool-conf.php');
    $r = $run([]);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'usage') && str_contains($r['stderr'], 'usage:'), 'usage: без --tool — код 1');
    $r = $run(['--tool', 'git']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'usage'), 'неизвестный инструмент — код 1');
    $r = $run(['--tool', 'ytdlp']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'no proxy'), 'прокси не настроен — код 1, подсказка');

    $r = $run(['--tool', 'ytdlp', '--proxy', 'http://u:SECRET@127.0.0.1:3128']);
    $path = (string)($r['report']['path'] ?? '');
    check($r['rc'] === 0 && ($r['report']['ok'] ?? false) === true && is_file($path), 'ytdlp: код 0, путь к файлу');
    check((fileperms($path) & 0777) === 0600 && file_get_contents($path) === "--proxy http://u:SECRET@127.0.0.1:3128\n", 'ytdlp: файл 0600 с --proxy');
    check(!str_contains($r['stdout'], 'SECRET') && !str_contains($r['stderr'], 'SECRET') && str_starts_with($path, '/tmp/wrf_ytdlp_'), 'ytdlp: секрет только в файле, имя /tmp/wrf_ytdlp_*');
    unlink($path);

    file_put_contents($cfg, json_encode(['proxy' => 'http://u:SECRET@127.0.0.1:3128']));
    $r = $run(['--tool', 'curl']);
    $path = (string)($r['report']['path'] ?? '');
    check($r['rc'] === 0 && str_starts_with((string)file_get_contents($path), "proxy = \"http://u:SECRET@127.0.0.1:3128\"\n") && !str_contains($r['stdout'], 'SECRET'), 'curl: прокси из конфига проекта, proxy = "URL" первой строкой, секрет не в выводе');
    unlink($path);

    $r = $run(['--tool', 'ytdlp'], ['WEB_RESEARCH_FALLBACK_PROXY' => 'http://env:PW@127.0.0.1:1']);
    $path = (string)($r['report']['path'] ?? '');
    check($r['rc'] === 0 && file_get_contents($path) === "--proxy http://env:PW@127.0.0.1:1\n", 'ytdlp: env поверх конфига');
    unlink($path);

    // curl: прокси + профиль браузера; работает и без прокси
    file_put_contents($cfg, '{}');
    $r = $run(['--tool', 'curl']);
    $path = (string)($r['report']['path'] ?? '');
    $c = $path !== '' ? (string)file_get_contents($path) : '';
    check($r['rc'] === 0 && ($r['report']['proxy'] ?? true) === false && str_contains($c, 'user-agent = "Mozilla/5.0 (Windows NT 10.0; Win64; x64)') && str_contains($c, 'header = "Accept-Language: ru-RU,ru;q=0.9,en;q=0.8"') && substr_count($c, 'header = "') === count(\WrfClient::BROWSER_HEADERS) && !str_contains($c, 'proxy ='), 'curl без прокси: только профиль браузера (UA, заголовки), proxy:false');
    @unlink($path);
    file_put_contents($cfg, json_encode(['proxy' => 'http://u:SECRET@127.0.0.1:3128', 'jina_api_key' => 'JINAKEY', 'tavily_api_key' => 'TAVKEY']));
    $r = $run(['--tool', 'curl']);
    $path = (string)($r['report']['path'] ?? '');
    $c = (string)file_get_contents($path);
    check($r['rc'] === 0 && ($r['report']['proxy'] ?? false) === true && str_contains($c, "proxy = \"http://u:SECRET@127.0.0.1:3128\"\n") && str_contains($c, 'connect-timeout = 15') && !str_contains($r['stdout'], 'SECRET'), 'curl с прокси: proxy + профиль, секрета в выводе нет');
    unlink($path);
    $r = $run(['--tool', 'curl-plain']);
    $path = (string)($r['report']['path'] ?? '');
    check($r['rc'] === 0 && file_get_contents($path) === "proxy = \"http://u:SECRET@127.0.0.1:3128\"\n", 'curl-plain: только прокси');
    unlink($path);
    $r = $run(['--tool', 'jina']);
    $path = (string)($r['report']['path'] ?? '');
    $c = (string)file_get_contents($path);
    check($r['rc'] === 0 && str_contains($c, 'header = "Accept: application/json"') && str_contains($c, 'header = "Authorization: Bearer JINAKEY"') && !str_contains($r['stdout'], 'JINAKEY'), 'jina: профиль + Accept json + ключ из конфига, ключа в выводе нет');
    unlink($path);
    $r = $run(['--tool', 'tavily']);
    $path = (string)($r['report']['path'] ?? '');
    $c = (string)file_get_contents($path);
    check($r['rc'] === 0 && str_contains($c, 'header = "Authorization: Bearer TAVKEY"') && str_contains($c, 'header = "Content-Type: application/json"') && !str_contains($c, 'user-agent') && !str_contains($r['stdout'], 'TAVKEY'), 'tavily: прокси + ключ + json, без браузерного профиля');
    unlink($path);
    file_put_contents($cfg, '{"proxy":"http://u:SECRET@127.0.0.1:3128"}');
    $r = $run(['--tool', 'tavily']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'no tavily_api_key'), 'tavily без ключа — код 1');
    file_put_contents($cfg, '{}');
    $r = $run(['--tool', 'curl-plain']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'no proxy'), 'curl-plain без прокси — код 1');
    check(array_values(array_diff(glob(sys_get_temp_dir() . '/wrf_*.conf') ?: [], $confBefore)) === [], 'временных конфигов не осталось (прирост за тест пуст)');
} finally {
    rmrf($tmp);
}

testFinish('tool-conf');
