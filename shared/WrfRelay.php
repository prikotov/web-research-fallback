<?php

declare(strict_types=1);

/**
 * WrfRelay — локальный ретранслятор прокси без авторизации.
 *
 * Браузер → 127.0.0.1:<случайный порт> (ретранслятор) → upstream-прокси с учётными данными.
 * Нужен потому, что браузеры не берут учётные данные прокси из настроек
 * (references/methods.md, «Chrome и прокси»).
 *
 * Upstream: http и https (TLS к прокси, Basic-авторизация), socks5 (логин и пароль по RFC 1929).
 * Адрес upstream с паролем приходит через env WRF_RELAY_UPSTREAM — не через аргументы:
 * аргументы видны в списке процессов. Одна ветка (pcntl_fork) на соединение, блокирующий I/O
 * с таймаутами. После строки готовности в stdout ничего не пишет; ошибки — в stderr,
 * без адреса upstream и учётных данных.
 * Готовность: {"ok":true,"listen":"127.0.0.1:PORT","pid":<собственный pid>} — pid нужен остановке:
 * pid дочернего процесса из proc_open может быть промежуточной оболочкой, а не ретранслятором.
 */
final class WrfRelay
{
    public const ENV_UPSTREAM = 'WRF_RELAY_UPSTREAM';
    /** Секунд на одно чтение заголовка или ответа: длинные ответы не рвутся, зависшие закрываются. */
    private const READ_TIMEOUT = 120;
    private const CONNECT_TIMEOUT = 15;
    /** Секунд тишины в туннеле до закрытия. */
    private const IDLE_TIMEOUT = 60;
    /** Секунд жизни одной ветки соединения (pcntl_alarm). */
    private const LIFETIME = 900;
    private const MAX_HEAD = 65536;

    public static function main(array $argv): int
    {
        [, $opt] = WrfClient::argv($argv, []);
        $listen = is_string($opt['listen'] ?? null) && $opt['listen'] !== '' ? $opt['listen'] : '127.0.0.1:0';
        if (!preg_match('~^127\.0\.0\.1:\d+$~', $listen)) {
            fwrite(STDERR, "relay: --listen must be 127.0.0.1:PORT\n");
            return 1;
        }
        $upstream = getenv(self::ENV_UPSTREAM);
        $upstream = is_string($upstream) && trim($upstream) !== '' ? trim($upstream) : null;
        $parts = $upstream !== null ? WrfClient::proxyParts($upstream) : null;
        if ($parts === null) {
            fwrite(STDERR, 'relay: env ' . self::ENV_UPSTREAM . " is not set or is not an http/https/socks5 proxy URL\n");
            return 1;
        }
        if (!function_exists('pcntl_fork')) {
            fwrite(STDERR, "relay: pcntl extension is required\n");
            return 1;
        }
        $server = @stream_socket_server('tcp://' . $listen, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
        if (!is_resource($server)) {
            fwrite(STDERR, "relay: cannot listen on 127.0.0.1 (errno {$errno})\n");
            return 1;
        }
        echo json_encode(['ok' => true, 'listen' => (string)stream_socket_get_name($server, false), 'pid' => getmypid()]), "\n";
        fflush(STDOUT);

        pcntl_async_signals(true);
        pcntl_signal(SIGCHLD, SIG_IGN);
        pcntl_signal(SIGPIPE, SIG_IGN);
        // SIGTERM: завершить всю свою группу (ветки соединений) и себя. Группа своя — только если
        // процесс лидер группы (proc_open с create_new_session из chrome.php); иначе — только выйти,
        // чтобы не задеть группу терминала, из которой ретранслятор запустили вручную.
        $stop = static function (): void {
            pcntl_signal(SIGTERM, SIG_DFL);
            $leader = !function_exists('posix_getpgid') || posix_getpgid(0) === posix_getpid();
            if ($leader) {
                if (function_exists('posix_kill')) {
                    posix_kill(0, SIGTERM);
                } else {
                    exec('kill -TERM 0 2>/dev/null');
                }
            }
            exit(0);
        };
        pcntl_signal(SIGTERM, $stop);
        pcntl_signal(SIGINT, $stop);
        while (true) {
            $client = @stream_socket_accept($server, 1);
            if (!is_resource($client)) {
                continue;
            }
            $pid = pcntl_fork();
            if ($pid === -1) {
                fclose($client);
                continue;
            }
            if ($pid === 0) {
                fclose($server);
                pcntl_signal(SIGTERM, SIG_DFL);
                pcntl_signal(SIGINT, SIG_DFL);
                pcntl_alarm(self::LIFETIME);
                exit(self::serve($client, $parts));
            }
            fclose($client);
        }
    }

    /** Обслужить одно соединение клиента. */
    private static function serve($client, array $up): int
    {
        stream_set_timeout($client, self::READ_TIMEOUT);
        $head = self::readHead($client);
        if ($head === null) {
            return 1;
        }
        [$line, $headers, $rest] = $head;
        $parts = preg_split('~\s+~', trim($line)) ?: [];
        if (count($parts) < 3 || !preg_match('~^[A-Z]+$~', $parts[0])) {
            return 1;
        }
        $method = $parts[0];
        $target = $parts[1];
        [$host, $port] = self::targetHostPort($method, $target);
        if ($host === null) {
            self::badGateway($client, 'bad request target');
            return 1;
        }

        $upstream = self::connectUpstream($up);
        if ($upstream === null) {
            self::badGateway($client, 'upstream connect failed');
            return 1;
        }
        stream_set_timeout($upstream, self::READ_TIMEOUT);

        if ($up['scheme'] === 'socks5') {
            if (!self::socks5Connect($upstream, $up, $host, $port)) {
                self::badGateway($client, 'socks5 connect failed');
                return 1;
            }
            if ($method === 'CONNECT') {
                fwrite($client, "HTTP/1.1 200 Connection Established\r\n\r\n");
                self::pipe($client, $upstream, $rest);
                return 0;
            }
            $req = "{$parts[0]} " . self::originForm($target) . " HTTP/1.1\r\n" . self::forwardHeaders($headers, null, $host, $port);
            fwrite($upstream, $req);
            self::streamResponse($client, $upstream);
            return 0;
        }

        if ($method === 'CONNECT') {
            $req = "CONNECT {$host}:{$port} HTTP/1.1\r\nHost: {$host}:{$port}\r\n" . self::authHeader($up) . "Proxy-Connection: Keep-Alive\r\n\r\n";
            fwrite($upstream, $req);
            $resp = self::readHead($upstream);
            if ($resp === null || !preg_match('~^HTTP/\d\.\d 200\b~', $resp[0])) {
                // отказ прокси (407 и др.) — прозрачно клиенту
                $out = $resp !== null ? $resp[0] . "\r\n" . implode('', array_map(static fn (string $h): string => $h . "\r\n", $resp[1])) : "HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\n";
                @fwrite($client, $out . "\r\n");
                return 1;
            }
            fwrite($client, "HTTP/1.1 200 Connection Established\r\n\r\n");
            self::pipe($client, $upstream, $rest);
            return 0;
        }
        // абсолютная форма: прокси сам маршрутит по адресу в строке запроса
        $req = trim($line) . "\r\n" . self::forwardHeaders($headers, $up, $host, $port);
        fwrite($upstream, $req);
        self::streamResponse($client, $upstream);
        return 0;
    }

    /** Соединение с upstream-прокси; для https — TLS с проверкой сертификата по имени хоста прокси. */
    private static function connectUpstream(array $up)
    {
        $ctx = stream_context_create(['ssl' => ['peer_name' => $up['host'], 'verify_peer' => true, 'verify_peer_name' => true]]);
        $sock = @stream_socket_client('tcp://' . $up['host'] . ':' . $up['port'], $errno, $errstr, self::CONNECT_TIMEOUT, STREAM_CLIENT_CONNECT, $ctx);
        if (!is_resource($sock)) {
            fwrite(STDERR, "relay: upstream connect failed (errno {$errno})\n");
            return null;
        }
        if ($up['scheme'] !== 'https') {
            return $sock;
        }
        stream_set_timeout($sock, self::CONNECT_TIMEOUT);
        if (@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
            while (($err = openssl_error_string()) !== false) {
                $last = $err;
            }
            fwrite(STDERR, 'relay: upstream TLS failed' . (isset($last) ? " ({$last})" : '') . "\n");
            fclose($sock);
            return null;
        }
        return $sock;
    }

    /** Цель: для CONNECT — «host:port» («[v6]:port»); иначе host и порт из URL (по схеме). */
    private static function targetHostPort(string $method, string $target): array
    {
        if ($method === 'CONNECT') {
            if (preg_match('~^\[(.+)\]:(\d+)$~', $target, $m)) {
                return [$m[1], (int)$m[2]];
            }
            if (preg_match('~^([^:\s]+):(\d+)$~', $target, $m)) {
                return [$m[1], (int)$m[2]];
            }
            return [null, 0];
        }
        $u = parse_url($target);
        if (!is_array($u) || empty($u['host']) || !is_string($u['host'])) {
            return [null, 0];
        }
        return [$u['host'], (int)($u['port'] ?? (($u['scheme'] ?? '') === 'https' ? 443 : 80))];
    }

    /** SOCKS5: приветствие, логин/пароль (RFC 1929) при наличии, CONNECT к host:port (домен или IP). */
    private static function socks5Connect($sock, array $up, string $host, int $port): bool
    {
        if (fwrite($sock, $up['has_creds'] ? "\x05\x01\x02" : "\x05\x01\x00") === false) {
            return false;
        }
        $m = self::readExact($sock, 2);
        if ($m === null || $m[0] !== "\x05") {
            return false;
        }
        if ($m[1] === "\x02") {
            $user = $up['user'];
            $pass = $up['pass'];
            if ($up['has_creds'] === false || strlen($user) > 255 || strlen($pass) > 255) {
                return false;
            }
            if (fwrite($sock, "\x01" . chr(strlen($user)) . $user . chr(strlen($pass)) . $pass) === false) {
                return false;
            }
            $a = self::readExact($sock, 2);
            if ($a !== "\x01\x00") {
                return false;
            }
        } elseif ($m[1] !== "\x00") {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $addr = "\x01" . inet_pton($host);
        } elseif (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $addr = "\x04" . inet_pton($host);
        } else {
            $addr = "\x03" . chr(strlen($host)) . $host;
        }
        if (fwrite($sock, "\x05\x01\x00" . $addr . pack('n', $port)) === false) {
            return false;
        }
        $h = self::readExact($sock, 4);
        if ($h === null || $h[0] !== "\x05" || $h[1] !== "\x00") {
            return false;
        }
        if ($h[3] === "\x01") {
            $len = 4;
        } elseif ($h[3] === "\x04") {
            $len = 16;
        } else {
            $l = self::readExact($sock, 1);
            if ($l === null) {
                return false;
            }
            $len = ord($l);
        }
        return self::readExact($sock, $len + 2) !== null;
    }

    /** Заголовок запроса/ответа до пустой строки: [первая строка, заголовки без CRLF, байты после заголовка]. */
    private static function readHead($sock): ?array
    {
        $buf = '';
        while (strlen($buf) < self::MAX_HEAD) {
            $chunk = fread($sock, 1);
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $buf .= $chunk;
            if (str_ends_with($buf, "\r\n\r\n") || str_ends_with($buf, "\n\n")) {
                break;
            }
        }
        $cut = strpos($buf, "\r\n\r\n");
        if ($cut !== false) {
            $head = substr($buf, 0, $cut);
            $rest = substr($buf, $cut + 4);
        } elseif (($cut = strpos($buf, "\n\n")) !== false) {
            $head = substr($buf, 0, $cut);
            $rest = substr($buf, $cut + 2);
        } else {
            return null;
        }
        $lines = preg_split('~\r?\n~', $head) ?: [];
        $line = (string)array_shift($lines);
        return [$line, $lines, $rest];
    }

    private static function readExact($sock, int $len): ?string
    {
        $buf = '';
        while (strlen($buf) < $len) {
            $chunk = fread($sock, $len - strlen($buf));
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    /** Заголовки клиента → заголовки к upstream: без Proxy-*, с Host и Proxy-Authorization, Connection: close. */
    private static function forwardHeaders(array $headers, ?array $up, string $host, int $port): string
    {
        $out = '';
        $hasHost = false;
        foreach ($headers as $h) {
            if (stripos($h, 'proxy-') === 0 || stripos($h, 'connection:') === 0) {
                continue;
            }
            if (stripos($h, 'host:') === 0) {
                $hasHost = true;
            }
            $out .= $h . "\r\n";
        }
        if (!$hasHost) {
            $out .= 'Host: ' . $host . ($port > 0 && !in_array($port, [80, 443], true) ? ":{$port}" : '') . "\r\n";
        }
        $out .= self::authHeader($up);
        return $out . "Connection: close\r\n\r\n";
    }

    private static function authHeader(?array $up): string
    {
        return $up !== null && $up['has_creds'] ? 'Proxy-Authorization: Basic ' . base64_encode($up['user'] . ':' . $up['pass']) . "\r\n" : '';
    }

    /** Абсолютный URL → путь запроса (origin-form). */
    private static function originForm(string $target): string
    {
        $u = parse_url($target);
        if (!is_array($u) || !isset($u['host'])) {
            return $target;
        }
        $path = $u['path'] ?? '/';
        return ($path === '' ? '/' : $path) . (isset($u['query']) ? '?' . $u['query'] : '');
    }

    /** Ответ upstream клиенту до закрытия соединения (upstream просим Connection: close). */
    private static function streamResponse($client, $upstream): void
    {
        while (!feof($upstream)) {
            $data = fread($upstream, 65536);
            if ($data === false || $data === '') {
                break;
            }
            if (fwrite($client, $data) === false) {
                break;
            }
        }
    }

    /** Двунаправленная перекачка до закрытия одной из сторон или тишины дольше IDLE_TIMEOUT. */
    private static function pipe($a, $b, string $pendingToB): void
    {
        stream_set_timeout($a, self::IDLE_TIMEOUT);
        stream_set_timeout($b, self::IDLE_TIMEOUT);
        if ($pendingToB !== '') {
            fwrite($b, $pendingToB);
        }
        while (true) {
            $r = [$a, $b];
            $w = null;
            $e = null;
            $n = @stream_select($r, $w, $e, self::IDLE_TIMEOUT);
            if ($n === false || $n === 0) {
                return;
            }
            foreach ($r as $sock) {
                $data = fread($sock, 65536);
                if ($data === false || $data === '') {
                    return;
                }
                if (fwrite($sock === $a ? $b : $a, $data) === false) {
                    return;
                }
            }
        }
    }

    private static function badGateway($client, string $why): void
    {
        fwrite(STDERR, "relay: {$why}\n");
        @fwrite($client, "HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    }
}
