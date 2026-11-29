<?php
/**
 * Тесты search: тестируемый файл scripts/search.php — вызов скрипта как его зовёт агент.
 * Проверяются код выхода, JSON-контракт stdout и отказ на неверном вводе без сети.
 * Сетевые движки (tavily/brave/jina/bing/ddg) офлайн не вызываются — их парсеры
 * покрыты в tests/shared/wrfclient.php.
 * Запуск: php tests/scripts/search.php (или через tests/run.php). Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';

$root = dirname(__DIR__, 2);
$script = $root . '/scripts/search.php';
$tmp = sys_get_temp_dir() . '/wrf_test_search_' . getmypid();
mkdir($tmp);

/** @return array{rc:int,stdout:string,stderr:string,report:array} */
$run = function (array $args) use ($script, $tmp): array {
    $r = runPhp($script, $args, isolatedEnv($tmp));
    $d = json_decode($r['stdout'], true);
    return $r + ['report' => is_array($d) ? $d : []];
};
$CONTRACT = 'query,engine,method,status,note,results,attempts,config,error';

try {
    check(lintOk($script), 'php -l scripts/search.php');

    // ---- Неверный ввод: код 1, JSON-контракт, ошибка в error и stderr, попыток нет
    $r = $run([]);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'usage'), 'usage: без запроса — код 1, error=usage');
    check(implode(',', array_keys($r['report'])) === $CONTRACT, 'usage: ключи JSON-контракта');
    check(($r['report']['engine'] ?? null) === null && ($r['report']['results'] ?? null) === [] && ($r['report']['attempts'] ?? null) === [], 'usage: engine=null, results=[], attempts=[]');
    check(str_contains($r['stderr'], 'usage:'), 'usage: текст в stderr');
    $r = $run(['   ']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), 'usage'), 'usage: пустой запрос — код 1');

    // ---- Неизвестный движок: отказ до сети
    $r = $run(['запрос', '--engine', 'google']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), '--engine: unknown "google"'), 'engine: неизвестный — код 1, error');
    check(($r['report']['attempts'] ?? null) === [] && ($r['report']['note'] ?? '') === ($r['report']['error'] ?? 'x'), 'engine: попыток нет, note = error');

    // ---- limit
    $r = $run(['запрос', '--limit', '0']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), '--limit'), 'limit 0 — код 1, error');
    $r = $run(['запрос', '--limit', '-3']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), '--limit'), 'limit -3 — код 1, error');
    $r = $run(['запрос', '--limit', 'ten']);
    check($r['rc'] === 1 && str_contains((string)($r['report']['error'] ?? ''), '--limit'), 'limit ten — код 1, error');
    // ---- Движок без ключа в конфиге: одна попытка без сети, без повера через прокси
    $r = $run(['запрос', '--engine', 'tavily', '--proxy', 'http://127.0.0.1:1']);
    check($r['rc'] === 1 && count($r['report']['attempts'] ?? []) === 1 && ($r['report']['attempts'][0]['note'] ?? '') === 'no tavily_api_key in config', 'engine: без ключа — одна попытка, без proxy-повера');
    check(($r['report']['engine'] ?? null) === null && ($r['report']['status'] ?? -1) === 0 && ($r['report']['note'] ?? '') === 'no tavily_api_key in config', 'engine: без ключа — engine=null, status и note попытки');
    check(($r['report']['config'] ?? null) === null && !str_contains($r['stdout'], '127.0.0.1:1'), 'engine: config=null без конфига; адрес прокси не выводится');
} finally {
    rmrf($tmp);
}

testFinish('search');
