<?php
/**
 * Общие помощники тестов web-research-fallback. Подключается из тестовых файлов в tests/.
 * Сеть — только localhost (сервер фикстур); внешний интернет и реальный конфиг тесты не трогают.
 */
declare(strict_types=1);

$GLOBALS['TEST_FAIL'] = 0;
$GLOBALS['TEST_N'] = 0;

function check(bool $cond, string $label): void
{
    $GLOBALS['TEST_N']++;
    if (!$cond) {
        $GLOBALS['TEST_FAIL']++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}

function lintOk(string $file): bool
{
    $o = [];
    exec('php -l ' . escapeshellarg($file) . ' 2>&1', $o, $rc);
    return $rc === 0;
}

/**
 * Окружение теста, изолированное от конфига пользователя: конфиг задан явным
 * несуществующим путём, прокси из env сброшен.
 * @return array<string,string>
 */
function isolatedEnv(string $tmp): array
{
    // no_proxy сброшен: curl не должен обходить прокси для 127.0.0.1 (зависит от окружения пользователя)
    return ['WEB_RESEARCH_FALLBACK_CONFIG' => $tmp . '/none.json', 'WEB_RESEARCH_FALLBACK_PROXY' => '', 'no_proxy' => '', 'NO_PROXY' => ''];
}

/**
 * Запуск php-скрипта в отдельном процессе.
 * @param list<string> $args аргументы
 * @param array<string,string> $env поверх окружения (пустая строка сбрасывает переменную)
 * @return array{rc:int,stdout:string,stderr:string}
 */
function runPhp(string $script, array $args = [], array $env = [], ?string $cwd = null): array
{
    // абсолютный путь к интерпретатору: тесты подменяют PATH (фейковый chrome), php должен находиться всегда
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script);
    foreach ($args as $a) {
        $cmd .= ' ' . escapeshellarg($a);
    }
    $envArr = getenv();
    foreach ($env as $k => $v) {
        $envArr[$k] = $v;
    }
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $envArr);
    if (!is_resource($proc)) {
        throw new RuntimeException('proc_open failed: ' . $script);
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['rc' => proc_close($proc), 'stdout' => $stdout, 'stderr' => $stderr];
}

/**
 * Локальный HTTP-сервер фикстур (tests/fixtures/router.php) на свободном порту.
 * @return array{proc:resource,url:string}
 */
function startFixtureServer(): array
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!is_resource($sock)) {
        throw new RuntimeException("no free port: {$errstr}");
    }
    $name = (string)stream_socket_get_name($sock, false);
    fclose($sock);
    $port = (int)substr(strrchr($name, ':'), 1);
    $spec = [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
    $proc = proc_open('php -S 127.0.0.1:' . $port . ' ' . escapeshellarg(__DIR__ . '/fixtures/router.php'), $spec, $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('fixture server not started');
    }
    fclose($pipes[0]);
    $deadline = microtime(true) + 10;
    do {
        $c = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($c)) {
            fclose($c);
            return ['proc' => $proc, 'url' => 'http://127.0.0.1:' . $port];
        }
        usleep(50000);
    } while (microtime(true) < $deadline);
    proc_terminate($proc);
    proc_close($proc);
    throw new RuntimeException('fixture server not ready');
}

/** @param array{proc:resource}|null $server */
function stopFixtureServer(?array $server): void
{
    if ($server === null) {
        return;
    }
    proc_terminate($server['proc']);
    proc_close($server['proc']);
}

/**
 * Фейковый google-chrome для PATH: печатает $body (пустая строка — exit 1 без вывода).
 * Возвращает каталог, который ставится первым в PATH.
 */
function fakeChromeDir(string $tmp, string $body): string
{
    $bin = $tmp . '/bin';
    if (!is_dir($bin)) {
        mkdir($bin, 0755, true);
    }
    $script = $body === '' ? "#!/bin/sh\nexit 1\n" : "#!/bin/sh\nprintf '%s\\n' " . escapeshellarg($body) . "\n";
    file_put_contents($bin . '/google-chrome', $script);
    chmod($bin . '/google-chrome', 0755);
    return $bin;
}

/** PATH с каталогом $dir первым. */
function pathWith(string $dir): string
{
    return $dir . ':' . (getenv('PATH') ?: '/usr/bin:/bin');
}

/** PATH = только $dir (без системных каталогов: там может быть настоящий chrome). */
function pathOnly(string $dir): string
{
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

function rmrf(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    exec('rm -rf ' . escapeshellarg($dir));
}

function testFinish(string $label): never
{
    $fail = $GLOBALS['TEST_FAIL'];
    $n = $GLOBALS['TEST_N'];
    if ($fail > 0) {
        fwrite(STDERR, "{$label}: {$fail} из {$n} тестов упали\n");
        exit(1);
    }
    echo "{$label}: OK, {$n} тестов\n";
    exit(0);
}
