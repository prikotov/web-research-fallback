<?php
/**
 * Тесты tool-conf: тестируемый файл scripts/tool-conf.php — конфиг с прокси для
 * стороннего инструмента (yt-dlp, curl): секрет в файле 0600, наружу только путь.
 * Запуск: php tests/scripts/tool-conf.php (или через tests/run.php). Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';

$root = dirname(__DIR__, 2);
$script = $root . '/scripts/tool-conf.php';
$tmp = sys_get_temp_dir() . '/wrf_test_tc_' . getmypid();
mkdir($tmp);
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
    check($r['rc'] === 0 && file_get_contents($path) === "proxy = \"http://u:SECRET@127.0.0.1:3128\"\n" && !str_contains($r['stdout'], 'SECRET'), 'curl: прокси из конфига проекта, proxy = "URL", секрет не в выводе');
    unlink($path);

    $r = $run(['--tool', 'ytdlp'], ['WEB_RESEARCH_FALLBACK_PROXY' => 'http://env:PW@127.0.0.1:1']);
    $path = (string)($r['report']['path'] ?? '');
    check($r['rc'] === 0 && file_get_contents($path) === "--proxy http://env:PW@127.0.0.1:1\n", 'ytdlp: env поверх конфига');
    unlink($path);
    check(glob(sys_get_temp_dir() . '/wrf_ytdlp_*.conf') === [] && glob(sys_get_temp_dir() . '/wrf_curl_*.conf') === [], 'временных конфигов не осталось');
} finally {
    rmrf($tmp);
}

testFinish('tool-conf');
