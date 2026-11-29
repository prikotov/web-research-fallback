<?php
/**
 * Тесты relay: тестируемый файл scripts/relay.php — локальный ретранслятор прокси
 * (механика — shared/WrfRelay.php; запуск/останов — WrfClient::relayStart/relayStop).
 * Fixture: сервер фикстур HTTP-ответов, поддельный upstream-прокси с Basic-auth
 * (tests/fixtures/upstream-proxy.php, с TLS — сертификат теста из openssl),
 * поддельный SOCKS5 с логином и паролем (tests/fixtures/upstream-socks5.php).
 * Проверяются: отказ без env, строка готовности, подстановка Proxy-Authorization,
 * туннель CONNECT, отказ upstream при неверном пароле, socks5, TLS к upstream,
 * останов без осиротевших процессов. Запуск: php tests/scripts/relay.php. Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once dirname(__DIR__, 2) . '/shared/WrfClient.php';
require_once dirname(__DIR__, 2) . '/shared/WrfRelay.php';

$root = dirname(__DIR__, 2);
$script = $root . '/scripts/relay.php';
$tmp = sys_get_temp_dir() . '/wrf_test_relay_' . getmypid();
mkdir($tmp);
$php = escapeshellarg(PHP_BINARY);
$http = $up = $socks = $upTls = null;
$relays = [];
$baseline = relayProcesses();

/** Необработанный запрос через ретранслятор сырым сокетом: [строка статуса, тело после заголовка ответа]. */
$talk = function (string $relayUrl, string $request): array {
    $conn = stream_socket_client('tcp://' . substr($relayUrl, strlen('http://')), $errno, $errstr, 5);
    if (!is_resource($conn)) {
        return ['', ''];
    }
    stream_set_timeout($conn, 5);
    fwrite($conn, $request);
    $buf = '';
    while (strpos($buf, "\r\n\r\n") === false && strlen($buf) < 65536) {
        $c = fread($conn, 4096);
        if ($c === false || $c === '') {
            break;
        }
        $buf .= $c;
    }
    $cut = strpos($buf, "\r\n\r\n");
    $head = $cut !== false ? substr($buf, 0, $cut) : $buf;
    $rest = $cut !== false ? substr($buf, $cut + 4) : '';
    while (substr_count($rest, "\n") < 1 && ($c = fread($conn, 4096)) !== false && $c !== '') {
        $rest .= $c;
    }
    fclose($conn);
    return [strtok($head, "\r\n") ?: '', $rest];
};
$relayFor = function (string $upstream) use (&$relays): array {
    $r = WrfClient::relayStart($upstream);
    check($r !== null, 'relay: запущен для ' . preg_replace('~//[^@]*@~', '//***@', $upstream));
    if ($r !== null) {
        $relays[] = $r;
        check(preg_match('~^http://127\.0\.0\.1:\d+$~', $r['url']) === 1, 'relay: слушает 127.0.0.1:<порт>');
    }
    return $r ?? ['url' => 'http://127.0.0.1:9', 'listen' => '', 'proc' => ''];
};

try {
    check(lintOk($script), 'php -l scripts/relay.php');
    check(lintOk($root . '/shared/WrfRelay.php'), 'php -l shared/WrfRelay.php');
    check(WrfClient::relayAvailable(), 'relay: pcntl и скрипт доступны');
    if (!WrfClient::relayAvailable()) {
        throw new RuntimeException('relay unavailable');
    }

    // ---- Неверный ввод: без env и с чужой схемой — код 1, ничего не слушает
    $env = isolatedEnv($tmp);
    unset($env[WrfRelay::ENV_UPSTREAM]);
    $r = runPhp($script, [], $env);
    check($r['rc'] === 1 && str_contains($r['stderr'], WrfRelay::ENV_UPSTREAM) && $r['stdout'] === '', 'relay: без env — код 1, подсказка в stderr');
    $r = runPhp($script, [], $env + [WrfRelay::ENV_UPSTREAM => 'ftp://127.0.0.1:21']);
    check($r['rc'] === 1 && str_contains($r['stderr'], 'not an http/https/socks5'), 'relay: ftp:// — код 1');
    $r = runPhp($script, ['--listen', '0.0.0.0:0'], $env + [WrfRelay::ENV_UPSTREAM => 'http://127.0.0.1:1']);
    check($r['rc'] === 1 && str_contains($r['stderr'], '127.0.0.1'), 'relay: слушать можно только 127.0.0.1');

    // ---- Fixture: HTTP-сервер ответов и upstream-прокси с Basic-auth
    $http = startFixtureServer();
    $httpHostPort = substr($http['url'], strlen('http://'));
    $log = $tmp . '/upstream.log';
    $up = startFixtureProcess($php . ' ' . escapeshellarg($root . '/tests/fixtures/upstream-proxy.php') . ' --auth u:p --log ' . escapeshellarg($log));
    $upAddr = (string)($up['info']['listen'] ?? '');
    check($upAddr !== '', 'upstream-прокси фикстуры запущен');
    $upLines = static fn (): array => array_values(array_filter(array_map('trim', is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [])));
    $upLog = static function () use ($log): void {
        if (is_file($log)) {
            file_put_contents($log, '');
        }
    };

    // ---- HTTP upstream с паролем: обычный запрос — ретранслятор добавляет Proxy-Authorization
    $relay = $relayFor('http://u:p@' . $upAddr);
    $upLog();
    $r = WrfClient::fetch($http['url'] . '/ok', $relay['url'], WrfClient::UA_BROWSER, 5);
    check($r['status'] === 200 && str_contains($r['body'], 'Текст статьи'), 'http upstream: запрос через ретранслятор — 200 и тело');
    $lines = $upLines();
    check(in_array("GET {$http['url']}/ok auth=ok", $lines, true), 'http upstream: Proxy-Authorization добавлен, запрос в абсолютной форме');
    check(str_contains($r['body'], 'Текст статьи') && !str_contains($r['body'], 'Proxy-Authorization'), 'http upstream: заголовок прокси не попал в ответ');

    // ---- HTTP upstream: туннель CONNECT — 200 клиенту, байты идут в обе стороны
    $upLog();
    [$status, $rest] = $talk($relay['url'], "CONNECT {$httpHostPort} HTTP/1.1\r\nHost: {$httpHostPort}\r\n\r\n");
    check(str_starts_with($status, 'HTTP/1.1 200'), 'CONNECT: ретранслятор ответил 200');
    $upLog();
    $conn = stream_socket_client('tcp://' . $relay['listen'], $errno, $errstr, 5);
    fwrite($conn, "CONNECT {$httpHostPort} HTTP/1.1\r\nHost: {$httpHostPort}\r\n\r\n");
    $buf = fread($conn, 4096);
    fwrite($conn, "GET /json HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
    $resp = $buf;
    while (!str_contains($resp, "\r\n\r\n") && ($c = fread($conn, 4096)) !== false && $c !== '') {
        $resp .= $c;
    }
    while (!str_contains($resp, '{"ok":true}') && ($c = fread($conn, 4096)) !== false && $c !== '') {
        $resp .= $c;
    }
    fclose($conn);
    check(str_contains($resp, '{"ok":true}'), 'CONNECT: обмен через туннель до цели');
    check(in_array("CONNECT {$httpHostPort} auth=ok", $upLines(), true), 'CONNECT: к upstream ушёл с авторизацией');
    WrfClient::relayStop($relay);
    $left = array_diff_key(relayProcesses(), $baseline);
    check($left === [], 'relay: после остановки процессов не осталось' . ($left ? ' — остались: ' . json_encode($left) . ' relay pid=' . ($relay['pid'] ?? '?') . ' proc pid=' . proc_get_status($relay['proc'])['pid'] : ''));

    // ---- Неверный пароль upstream: 407 прозрачно клиенту
    $relay = $relayFor('http://u:WRONG@' . $upAddr);
    $upLog();
    $r = WrfClient::fetch($http['url'] . '/ok', $relay['url'], WrfClient::UA, 5);
    check(in_array($r['status'], [407, 0], true) && $r['body'] === '', 'http upstream: неверный пароль — ответ не 200');
    check(in_array("GET {$http['url']}/ok auth=bad", $upLines(), true), 'http upstream: upstream увидел неверную авторизацию');
    $conn = stream_socket_client('tcp://' . $relay['listen'], $errno, $errstr, 5);
    fwrite($conn, "CONNECT {$httpHostPort} HTTP/1.1\r\nHost: {$httpHostPort}\r\n\r\n");
    $resp = (string)fread($conn, 4096);
    fclose($conn);
    check(str_contains($resp, ' 407 '), 'CONNECT: неверный пароль — 407 прозрачно клиенту');
    WrfClient::relayStop($relay);
    $left = array_diff_key(relayProcesses(), $baseline);
    check($left === [], 'relay: после остановки процессов не осталось (2)' . ($left ? ' — остались: ' . json_encode($left) : ''));

    // ---- SOCKS5 upstream с логином и паролем
    $slog = $tmp . '/socks.log';
    $socks = startFixtureProcess($php . ' ' . escapeshellarg($root . '/tests/fixtures/upstream-socks5.php') . ' --auth u:p --log ' . escapeshellarg($slog));
    $socksAddr = (string)($socks['info']['listen'] ?? '');
    $relay = $relayFor('socks5://u:p@' . $socksAddr);
    $r = WrfClient::fetch($http['url'] . '/ok', $relay['url'], WrfClient::UA, 5);
    check($r['status'] === 200 && str_contains($r['body'], 'Текст статьи'), 'socks5: запрос через ретранслятор — 200 и тело');
    [$status] = $talk($relay['url'], "CONNECT {$httpHostPort} HTTP/1.1\r\nHost: {$httpHostPort}\r\n\r\n");
    check(str_starts_with($status, 'HTTP/1.1 200'), 'socks5: CONNECT — 200 клиенту');
    $slogLines = is_file($slog) ? array_map('trim', file($slog, FILE_IGNORE_NEW_LINES)) : [];
    check(in_array("{$httpHostPort} auth=ok", $slogLines, true), 'socks5: сервер увидел CONNECT с верным логином');
    WrfClient::relayStop($relay);
    $relay = $relayFor('socks5://u:NOPE@' . $socksAddr);
    $r = WrfClient::fetch($http['url'] . '/ok', $relay['url'], WrfClient::UA, 5);
    check($r['status'] !== 200, 'socks5: неверный пароль — ответ не 200');
    WrfClient::relayStop($relay);
    $left = array_diff_key(relayProcesses(), $baseline);
    check($left === [], 'relay: после остановки процессов не осталось (3)' . ($left ? ' — остались: ' . json_encode($left) : ''));

    // ---- TLS к upstream (https-прокси): проверка сертификата по имени хоста; без доверия — 502
    $openssl = null;
    exec('command -v openssl 2>/dev/null', $o, $rc);
    if ($rc === 0 && isset($o[0])) {
        $openssl = trim($o[0]);
    }
    if ($openssl === null) {
        check(true, 'https upstream: пропущено — нет openssl CLI');
    } else {
        $crt = $tmp . '/cert.pem';
        $key = $tmp . '/key.pem';
        exec($openssl . ' req -x509 -newkey rsa:2048 -nodes -keyout ' . escapeshellarg($key) . ' -out ' . escapeshellarg($crt) . ' -subj /CN=127.0.0.1 -addext subjectAltName=IP:127.0.0.1 -days 2 >/dev/null 2>&1', $o, $rc);
        check($rc === 0 && is_file($crt) && is_file($key), 'https upstream: самоподписанный сертификат теста создан');
        if (is_file($crt)) {
            $tlog = $tmp . '/upstream-tls.log';
            $upTls = startFixtureProcess($php . ' ' . escapeshellarg($root . '/tests/fixtures/upstream-proxy.php') . ' --auth u:p --tls ' . escapeshellarg($crt) . ' --key ' . escapeshellarg($key) . ' --log ' . escapeshellarg($tlog));
            $upTlsAddr = (string)($upTls['info']['listen'] ?? '');
            putenv('SSL_CERT_FILE=' . $crt);
            $relay = $relayFor('https://u:p@' . $upTlsAddr);
            $r = WrfClient::fetch($http['url'] . '/ok', $relay['url'], WrfClient::UA, 5);
            check($r['status'] === 200 && str_contains($r['body'], 'Текст статьи'), 'https upstream: запрос через TLS к прокси — 200 (сертификат доверен через SSL_CERT_FILE)');
            check(is_file($tlog) && str_contains((string)file_get_contents($tlog), ' auth=ok'), 'https upstream: авторизация доставлена по TLS');
            WrfClient::relayStop($relay);
            putenv('SSL_CERT_FILE');
            $relay = $relayFor('https://u:p@' . $upTlsAddr);
            $r = WrfClient::fetch($http['url'] . '/ok', $relay['url'], WrfClient::UA, 5);
            check($r['status'] === 502, 'https upstream: сертификат не доверен — 502, без слепого доверия');
            WrfClient::relayStop($relay);
            $left = array_diff_key(relayProcesses(), $baseline);
    check($left === [], 'relay: после остановки процессов не осталось (4)' . ($left ? ' — остались: ' . json_encode($left) : ''));
        }
    }

    // ---- Останов уже остановленного и пустого дескриптора — без ошибок
    WrfClient::relayStop(['proc' => 'x', 'listen' => '', 'url' => '', 'pid' => 0]);
    check(true, 'relay: остановка пустого дескриптора без ошибок');
} finally {
    foreach ($relays as $r) {
        if (isset($r['proc']) && is_resource($r['proc'])) {
            WrfClient::relayStop($r);
        }
    }
    stopFixtureProcess($upTls);
    stopFixtureProcess($socks);
    stopFixtureProcess($up);
    stopFixtureServer($http);
    rmrf($tmp);
}

testFinish('relay');
