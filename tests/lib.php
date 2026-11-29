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
    // playwright-модуль: env задан и указывает в никуда → навык считает способ недоступным (без поиска по диску)
    return ['WEB_RESEARCH_FALLBACK_CONFIG' => $tmp . '/none.json', 'WEB_RESEARCH_FALLBACK_PROXY' => '', 'WEB_RESEARCH_FALLBACK_PLAYWRIGHT_MODULES' => $tmp . '/no-node_modules', 'no_proxy' => '', 'NO_PROXY' => ''];
}

/**
 * Запуск команды в отдельном процессе (через sh).
 * @param array<string,string> $env поверх окружения (пустая строка сбрасывает переменную)
 * @return array{rc:int,stdout:string,stderr:string}
 */
function runProc(string $cmd, array $env = [], ?string $cwd = null): array
{
    $envArr = getenv();
    foreach ($env as $k => $v) {
        $envArr[$k] = $v;
    }
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $envArr);
    if (!is_resource($proc)) {
        throw new RuntimeException('proc_open failed: ' . $cmd);
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['rc' => proc_close($proc), 'stdout' => $stdout, 'stderr' => $stderr];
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
    return runProc($cmd, $env, $cwd);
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
 * Фейковый google-chrome для PATH: печатает $body (пустая строка — exit 1 без вывода);
 * $onlyWithProxy — печатает тело, только если среди аргументов есть --proxy-server= (иначе exit 1).
 * Возвращает каталог, который ставится первым в PATH.
 */
function fakeChromeDir(string $tmp, string $body, bool $onlyWithProxy = false): string
{
    $bin = $tmp . '/bin-' . md5($body . ($onlyWithProxy ? '1' : '0'));
    if (!is_dir($bin)) {
        mkdir($bin, 0755, true);
    }
    $script = $body === '' ? "#!/bin/sh\nexit 1\n" : "#!/bin/sh\n" . ($onlyWithProxy ? "case \"$*\" in *--proxy-server=*) ;; *) exit 1;; esac\n" : '') . "printf '%s\\n' " . escapeshellarg($body) . "\n";
    file_put_contents($bin . '/google-chrome', $script);
    chmod($bin . '/google-chrome', 0755);
    return $bin;
}

/**
 * PATH с каталогом, где есть только node (симлинк) — для тестов playwright без chrome в PATH.
 * Возвращает null, если node нет.
 */
function pathWithNodeOnly(string $tmp): ?string
{
    $node = \WrfClient::nodeBin();
    if ($node === null) {
        return null;
    }
    $dir = $tmp . '/nodebin';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    if (!file_exists($dir . '/node')) {
        symlink($node, $dir . '/node');
    }
    return $dir;
}

/**
 * Фейковый yt-dlp для PATH: пишет аргументы и содержимое конфига (--config-location) в $WRF_STUB_LOG.args,
 * поведение — по env WRF_STUB_MODE; адреса дорожек — на HTTP-фикстуру $WRF_STUB_FIX:
 *   ok           — ручная дорожка ru по $WRF_STUB_FIX/subs.vtt
 *   urls         — ручная ru заблокирована (subs-blocked.vtt → 429), автоматическая en доступна (subs.vtt)
 *   urls-blocked — обе дорожки отдают 429
 *   nosubs       — дорожек нет; fail — ошибка с адресом прокси в тексте (проверка маскирования)
 * Возвращает каталог, который ставится первым в PATH.
 */
function fakeYtdlpDir(string $tmp): string
{
    $bin = $tmp . '/ytdlp-bin';
    if (!is_dir($bin)) {
        mkdir($bin, 0755, true);
    }
    $script = <<<'SH'
#!/bin/sh
printf '%s\n' "$@" > "$WRF_STUB_LOG.args"
conf=""; dir=""
prev=""
for a in "$@"; do
  case "$prev" in --config-location) conf="$a";; --paths) dir="$a";; esac
  prev="$a"
done
if [ -n "$conf" ]; then echo "--- config:" >> "$WRF_STUB_LOG.args"; cat "$conf" >> "$WRF_STUB_LOG.args"; fi
for a in "$@"; do case "$a" in *SECRET*) echo "SECRET-IN-ARGV" >> "$WRF_STUB_LOG.args";; esac; done
meta='"id":"abc123","title":"Тестовый ролик","uploader":"Канал","upload_date":"20261128","duration":61,"webpage_url":"https://www.youtube.com/watch?v=abc123","description":"Описание ролик"'
f="$WRF_STUB_FIX"
case "$WRF_STUB_MODE" in
  fail) echo "ERROR: [generic] Unable to download webpage: proxy https://u:SECRET@127.0.0.1:1 unreachable" >&2; exit 1;;
  ok) printf '{%s,"subtitles":{"ru":[{"ext":"vtt","url":"%s/subs.vtt"}]}}' "$meta" "$f";;
  urls) printf '{%s,"language":"en","subtitles":{"ru":[{"ext":"vtt","url":"%s/subs-blocked.vtt"}]},"automatic_captions":{"en":[{"ext":"json3","url":"%s/nope.json3"},{"ext":"vtt","url":"%s/subs.vtt"}],"ru-en":[{"ext":"vtt","url":"%s/subs.vtt"}]}}' "$meta" "$f" "$f" "$f" "$f";;
  urls-blocked) printf '{%s,"language":"en","subtitles":{"ru":[{"ext":"vtt","url":"%s/subs-blocked.vtt"}]},"automatic_captions":{"en":[{"ext":"vtt","url":"%s/subs-blocked.vtt"}]}}' "$meta" "$f" "$f";;
  nosubs) printf '{%s}' "$meta";;
  *) printf '{%s}' "$meta";;
esac
printf '\n'
SH;
    file_put_contents($bin . '/yt-dlp', $script . "\n");
    chmod($bin . '/yt-dlp', 0755);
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

/**
 * Фоновый процесс фикстуры (CLI-сервер), печатающий первую строкой JSON о готовности.
 * @param array<string,string> $env поверх окружения
 * @return array{proc:resource,info:array<string,mixed>}
 */
function startFixtureProcess(string $cmd, array $env = []): array
{
    $envArr = getenv();
    foreach ($env as $k => $v) {
        $envArr[$k] = $v;
    }
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, $envArr);
    if (!is_resource($proc)) {
        throw new RuntimeException('fixture process not started: ' . $cmd);
    }
    fclose($pipes[0]);
    stream_set_timeout($pipes[1], 10);
    $line = fgets($pipes[1]);
    fclose($pipes[1]);
    $info = is_string($line) ? json_decode($line, true) : null;
    if (!is_array($info)) {
        proc_terminate($proc);
        proc_close($proc);
        throw new RuntimeException('fixture process printed no ready line: ' . $cmd);
    }
    return ['proc' => $proc, 'info' => $info];
}

/** @param array{proc:resource}|null $p */
function stopFixtureProcess(?array $p): void
{
    if ($p === null || !is_resource($p['proc'])) {
        return;
    }
    proc_terminate($p['proc']);
    proc_close($p['proc']);
}

/**
 * Живые процессы ретранслятора (scripts/relay.php): pid => 'ppid pgid stat etime args'.
 * Для проверки «не осиротел»; непустой список попадает в сообщение упавшего теста.
 */
function relayProcesses(): array
{
    $out = [];
    exec("ps -eo pid=,ppid=,pgid=,stat=,etime=,args= 2>/dev/null", $out);
    $found = [];
    foreach ($out as $line) {
        if (preg_match('~^\s*(\d+)\s+(\d+)\s+(\d+)\s+(\S+)\s+(\S+)\s+(.*)$~', trim($line), $m) && preg_match('~(^|/)php[0-9.]*\s+\S*scripts/relay\.php(\s|$)~', $m[6])) {
            $found[(int)$m[1]] = trim($m[2] . ' ' . $m[3] . ' ' . $m[4] . ' ' . $m[5] . ' ' . mb_substr($m[6], 0, 80));
        }
    }
    return $found;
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
