<?php
/**
 * Фикстура: SOCKS5-сервер с логином и паролем (RFC 1929) для тестов ретранслятора.
 *
 *   php tests/fixtures/upstream-socks5.php --listen 127.0.0.1:0 --auth user:pass --log FILE
 *
 * stdout — одна строка JSON {"ok":true,"listen":"127.0.0.1:PORT"}; каждая команда CONNECT — в FILE
 * (host:port auth=ok|bad). Обслуживает соединения по одному.
 */
declare(strict_types=1);

$opt = [];
for ($i = 1; $i < $argc; $i++) {
    if (str_starts_with($argv[$i], '--') && isset($argv[$i + 1]) && !str_starts_with($argv[$i + 1], '--')) {
        $opt[substr($argv[$i], 2)] = $argv[++$i];
    }
}
$server = @stream_socket_server('tcp://' . ($opt['listen'] ?? '127.0.0.1:0'), $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
if (!is_resource($server)) {
    fwrite(STDERR, "upstream-socks5: cannot listen: {$errstr}\n");
    exit(1);
}
echo json_encode(['ok' => true, 'listen' => (string)stream_socket_get_name($server, false)]), "\n";
fflush(STDOUT);
$log = $opt['log'] ?? sys_get_temp_dir() . '/wrf_upstream_socks5.log';
file_put_contents($log, '');
[$user, $pass] = explode(':', (string)($opt['auth'] ?? ':'), 2) + ['', ''];

$exact = static function ($sock, int $len): ?string {
    $buf = '';
    while (strlen($buf) < $len) {
        $c = fread($sock, $len - strlen($buf));
        if ($c === false || $c === '') {
            return null;
        }
        $buf .= $c;
    }
    return $buf;
};

while (true) {
    $client = @stream_socket_accept($server, 30);
    if (!is_resource($client)) {
        continue;
    }
    stream_set_timeout($client, 10);
    $g = $exact($client, 2 + 1); // VER NMETHODS METHODS(1)
    if ($g === null || $g[0] !== "\x05") {
        fclose($client);
        continue;
    }
    $nmethods = ord($g[1]);
    $exact($client, max(0, $nmethods - 1));
    fwrite($client, "\x05\x02");
    $v = $exact($client, 2);
    if ($v === null || $v[0] !== "\x01") {
        fclose($client);
        continue;
    }
    $ul = ord($v[1]); // VER уже в $v[0], ULEN — в $v[1]
    $u = (string)$exact($client, $ul);
    $pl = ord((string)$exact($client, 1));
    $p = (string)$exact($client, $pl);
    $ok = $u === $user && $p === $pass;
    fwrite($client, $ok ? "\x01\x00" : "\x01\x01");
    if (!$ok) {
        fclose($client);
        continue;
    }
    $h = $exact($client, 4);
    if ($h === null || $h[1] !== "\x01") {
        fclose($client);
        continue;
    }
    if ($h[3] === "\x01") {
        $addr = inet_ntop((string)$exact($client, 4));
    } elseif ($h[3] === "\x04") {
        $addr = '[' . inet_ntop((string)$exact($client, 16)) . ']';
    } else {
        $len = ord((string)$exact($client, 1));
        $addr = (string)$exact($client, $len);
    }
    $port = unpack('n', (string)$exact($client, 2))[1];
    file_put_contents($log, "{$addr}:{$port} auth=ok\n", FILE_APPEND);
    $up = @stream_socket_client('tcp://' . ($h[3] === "\x03" ? $addr : trim($addr, '[]')) . ':' . $port, $errno, $errstr, 5);
    if (!is_resource($up)) {
        fwrite($client, "\x05\x05\x00\x01" . inet_pton('0.0.0.0') . pack('n', 0));
        fclose($client);
        continue;
    }
    fwrite($client, "\x05\x00\x00\x01" . inet_pton('0.0.0.0') . pack('n', 0));
    while (true) {
        $r = [$client, $up];
        $w = null;
        $e = null;
        if (@stream_select($r, $w, $e, 10) !== 1) {
            break;
        }
        foreach ($r as $s) {
            $d = fread($s, 65536);
            if ($d === false || $d === '') {
                break 2;
            }
            if (fwrite($s === $client ? $up : $client, $d) === false) {
                break 2;
            }
        }
    }
    fclose($up);
    fclose($client);
}
