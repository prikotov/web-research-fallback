<?php
/**
 * Фикстура: upstream-прокси с Basic-auth для тестов ретранслятора (scripts/relay.php).
 *
 *   php tests/fixtures/upstream-proxy.php --listen 127.0.0.1:0 --auth user:pass --log FILE [--tls CERT --key KEY]
 *
 * stdout — одна строка JSON {"ok":true,"listen":"127.0.0.1:PORT"}; каждая строка запроса — в FILE
 * (method, target, auth: ok|none|bad). Обслуживает соединения по одному; туннель CONNECT — до закрытия.
 * С --tls принимает соединения по TLS (самоподписанный сертификат теста).
 */
declare(strict_types=1);

$opt = [];
for ($i = 1; $i < $argc; $i++) {
    if (str_starts_with($argv[$i], '--') && isset($argv[$i + 1]) && !str_starts_with($argv[$i + 1], '--')) {
        $opt[substr($argv[$i], 2)] = $argv[++$i];
    }
}
$listen = $opt['listen'] ?? '127.0.0.1:0';
$log = $opt['log'] ?? sys_get_temp_dir() . '/wrf_upstream_proxy.log';
[$user, $pass] = explode(':', (string)($opt['auth'] ?? ':'), 2) + ['', ''];
$expect = 'Basic ' . base64_encode($user . ':' . $pass);

$ctx = stream_context_create(isset($opt['tls']) ? ['ssl' => ['local_cert' => $opt['tls'], 'local_pk' => $opt['key'] ?? $opt['tls']]] : []);
$server = @stream_socket_server((isset($opt['tls']) ? 'ssl://' : 'tcp://') . $listen, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if (!is_resource($server)) {
    fwrite(STDERR, "upstream-proxy: cannot listen: {$errstr}\n");
    exit(1);
}
echo json_encode(['ok' => true, 'listen' => (string)stream_socket_get_name($server, false)]), "\n";
fflush(STDOUT);
file_put_contents($log, '');

/** Прочитать заголовок запроса/ответа: [первая строка, заголовки, остаток]. */
$readHead = static function ($sock): ?array {
    $buf = '';
    while (strlen($buf) < 65536) {
        $c = fread($sock, 1);
        if ($c === false || $c === '') {
            return null;
        }
        $buf .= $c;
        if (str_ends_with($buf, "\r\n\r\n")) {
            break;
        }
    }
    $cut = strpos($buf, "\r\n\r\n");
    if ($cut === false) {
        return null;
    }
    $lines = explode("\r\n", substr($buf, 0, $cut));
    return [(string)array_shift($lines), $lines, substr($buf, $cut + 4)];
};
$pipe = static function ($a, $b): void {
    while (true) {
        $r = [$a, $b];
        $w = null;
        $e = null;
        if (@stream_select($r, $w, $e, 10) < 1) {
            return;
        }
        foreach ($r as $s) {
            $d = fread($s, 65536);
            if ($d === false || $d === '') {
                return;
            }
            if (fwrite($s === $a ? $b : $a, $d) === false) {
                return;
            }
        }
    }
};

while (true) {
    $client = @stream_socket_accept($server, 30);
    if (!is_resource($client)) {
        continue;
    }
    stream_set_timeout($client, 10);
    if (isset($opt['tls']) && empty(stream_get_meta_data($client)['crypto'])) {
        @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
    }
    $head = $readHead($client);
    if ($head === null) {
        fclose($client);
        continue;
    }
    [$line, $headers, $rest] = $head;
    [$method, $target] = array_slice(explode(' ', $line), 0, 2) + [null, null];
    $auth = 'none';
    foreach ($headers as $h) {
        if (stripos($h, 'proxy-authorization:') === 0) {
            $auth = trim(substr($h, strlen('proxy-authorization:'))) === $expect ? 'ok' : 'bad';
        }
    }
    file_put_contents($log, "{$method} {$target} auth={$auth}\n", FILE_APPEND);
    if ($auth !== 'ok') {
        fwrite($client, "HTTP/1.1 407 Proxy Authentication Required\r\nProxy-Authenticate: Basic realm=\"t\"\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($client);
        continue;
    }
    if ($method === 'CONNECT') {
        [$host, $port] = array_slice(explode(':', $target), 0, 2) + [null, '0'];
        $up = @stream_socket_client('tcp://' . $host . ':' . (int)$port, $errno, $errstr, 5);
        if (!is_resource($up)) {
            fwrite($client, "HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\n\r\n");
            fclose($client);
            continue;
        }
        fwrite($client, "HTTP/1.1 200 Connection established\r\n\r\n");
        if ($rest !== '') {
            fwrite($up, $rest);
        }
        $pipe($client, $up);
        fclose($up);
        fclose($client);
        continue;
    }
    // абсолютная форма: переслать как origin-form
    $u = parse_url((string)$target);
    $host = (string)($u['host'] ?? '');
    $port = (int)($u['port'] ?? (($u['scheme'] ?? '') === 'https' ? 443 : 80));
    $up = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 5);
    if (!is_resource($up)) {
        fwrite($client, "HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\n\r\n");
        fclose($client);
        continue;
    }
    $path = ($u['path'] ?? '/') . (isset($u['query']) ? '?' . $u['query'] : '');
    $fwd = "GET {$path} HTTP/1.1\r\n";
    foreach ($headers as $h) {
        if (stripos($h, 'proxy-') !== 0) {
            $fwd .= $h . "\r\n";
        }
    }
    fwrite($up, $fwd . "Connection: close\r\n\r\n");
    while (!feof($up)) {
        $d = fread($up, 65536);
        if ($d === false || $d === '') {
            break;
        }
        fwrite($client, $d);
    }
    fclose($up);
    fclose($client);
}
