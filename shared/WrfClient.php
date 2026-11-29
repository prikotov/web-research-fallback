<?php

declare(strict_types=1);

/**
 * WrfClient — общий клиент web-research-fallback (перебор способов доступа к недоступным сайтам).
 *
 * PHP 8.4+, ext-curl, без composer-зависимостей. Общий код — в shared/, скрипты — в scripts/.
 * Секреты: только конфиг проекта (.web-research-fallback.config.json) или рантайм-env
 * (WEB_RESEARCH_FALLBACK_PROXY, WEB_RESEARCH_FALLBACK_CONFIG); в stdout, логи и отчёты
 * значения прокси и ключей не выводятся. В дочерние процессы (ретранслятор, Playwright)
 * адрес прокси с паролем передаётся через env, не через аргументы.
 */
final class WrfClient
{
    public const UA = 'Mozilla/5.0 (research; web-research-fallback)';
    public const UA_BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
    /** UA для headless Chrome: должен совпадать с платформой/версией реального
     *  браузера, иначе JS-challenge фингерпринтит несоответствие (проверено:
     *  Win/126 → оболочка 2.4 КБ, Linux/146 → 589 КБ контента). Строка из news-web. */
    public const CHROME_UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/146.0.0.0 Safari/537.36';
    /** Полный набор заголовков браузера: некоторые WAF смотрят не только на UA. */
    public const BROWSER_HEADERS = [
        'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language' => 'ru-RU,ru;q=0.9,en;q=0.8',
        'Sec-Fetch-Dest' => 'document',
        'Sec-Fetch-Mode' => 'navigate',
        'Sec-Fetch-Site' => 'none',
        'Sec-Fetch-User' => '?1',
        'Upgrade-Insecure-Requests' => '1',
        'sec-ch-ua' => '"Chromium";v="126", "Google Chrome";v="126", "Not.A/Brand";v="24"',
        'sec-ch-ua-mobile' => '?0',
        'sec-ch-ua-platform' => '"Windows"',
    ];
    /** Конфиг проекта: дотфайл в корне проекта, где используется навык. */
    public const CONFIG_NAME = '.web-research-fallback.config.json';
    /** Прокси из окружения (поверх конфига). */
    public const ENV_PROXY = 'WEB_RESEARCH_FALLBACK_PROXY';
    /** Явный путь к конфигу (поверх поиска). */
    public const ENV_CONFIG = 'WEB_RESEARCH_FALLBACK_CONFIG';
    /** Официальная страница установки сертификатов НУЦ Минцифры (Госуслуги — портал Минцифры). */
    public const RU_CA_INSTALL_URL = 'https://www.gosuslugi.ru/crt';
    private const CHALLENGE_MARKERS = ['just a moment', 'client challenge', 'checking your browser', 'enable javascript and cookies', 'access denied', 'enablejs', 'js-challenge-loader', 'servicepipe.tech'];
    /** Пометки попытки, после которых страница считается отданной только браузеру. */
    public const JS_NOTES = ['challenge', 'js-shell', 'empty body'];
    /** Движки поиска в порядке auto: ddg раньше bing — bing нестабилен (отдаёт случайные
     *  результаты с кодом 200; проверено 2026-11-28, references/methods.md). */
    public const ENGINES = ['tavily', 'brave', 'jina', 'ddg', 'bing'];

    /** @var array<string,array> кэш прочитанных конфигов: путь → содержимое */
    private static array $configCache = [];

    /* ---------- Конфиг и секреты ---------- */

    /**
     * Путь конфига: env WEB_RESEARCH_FALLBACK_CONFIG → первый существующий файл при подъёме
     * от каталога запуска, затем от каталога навыка. null — конфига нет.
     * $cwd и $skillDir — точки начала поиска (по умолчанию: текущий каталог и корень навыка).
     */
    public static function configPath(?string $cwd = null, ?string $skillDir = null): ?string
    {
        $env = getenv(self::ENV_CONFIG);
        if ($env !== false && $env !== '') {
            return $env;
        }
        foreach (self::configDirs($cwd, $skillDir) as $dir) {
            if (is_file($dir . '/' . self::CONFIG_NAME)) {
                return $dir . '/' . self::CONFIG_NAME;
            }
        }
        return null;
    }

    /** Каталоги поиска конфига снизу вверх: от каталога запуска, затем от каталога навыка; без повторов. */
    public static function configDirs(?string $cwd = null, ?string $skillDir = null): array
    {
        $dirs = [];
        $cwd = $cwd ?? getcwd();
        foreach ([$cwd !== false ? $cwd : null, $skillDir ?? dirname(__DIR__)] as $start) {
            $dir = $start;
            while (is_string($dir) && $dir !== '' && !in_array($dir, $dirs, true)) {
                $dirs[] = $dir;
                $parent = dirname($dir);
                if ($parent === $dir) {
                    break;
                }
                $dir = $parent;
            }
        }
        return $dirs;
    }

    /** Найденный конфиг для отчёта: путь существует — путь; иначе null (env с несуществующим путём — тоже null). */
    public static function foundConfigPath(): ?string
    {
        $p = self::configPath();
        return $p !== null && is_file($p) ? $p : null;
    }

    /** Конфиг навыка целиком (proxy + ключи поисковых API); пустой массив — конфига нет. */
    public static function config(): array
    {
        $p = self::configPath();
        if ($p === null || !is_file($p)) {
            return [];
        }
        if (isset(self::$configCache[$p])) {
            return self::$configCache[$p];
        }
        $d = json_decode((string)file_get_contents($p), true);
        if (!is_array($d)) {
            fwrite(STDERR, "⚠️  конфиг не читается как JSON-объект: {$p}\n");
            $d = [];
        }
        return self::$configCache[$p] = $d;
    }

    public static function configKey(string $key): ?string
    {
        $v = self::config()[$key] ?? null;
        $v = is_string($v) ? trim($v) : '';
        return $v !== '' ? $v : null;
    }

    /** Сброс кэша конфига (после записи файла тем же процессом). */
    public static function flushConfigCache(): void
    {
        self::$configCache = [];
    }

    /** Прокси: --proxy → env WEB_RESEARCH_FALLBACK_PROXY → конфиг проекта. null если нет. */
    public static function loadProxy(?string $explicit = null): ?string
    {
        if ($explicit !== null && $explicit !== '') {
            return $explicit;
        }
        $env = getenv(self::ENV_PROXY);
        if ($env !== false && trim($env) !== '') {
            return trim(trim($env), "\"'");
        }
        $v = self::config()['proxy'] ?? '';
        $v = is_string($v) ? trim(trim($v), "\"'") : '';
        return $v !== '' ? $v : null;
    }

    /**
     * Разбор адреса прокси на части; null — не http/https/socks5(h)://host[:port].
     * @return array{scheme:string,host:string,port:int,user:string,pass:string,has_creds:bool}|null
     */
    public static function proxyParts(string $proxy): ?array
    {
        $u = parse_url(trim($proxy));
        if (!is_array($u) || empty($u['scheme']) || empty($u['host']) || !is_string($u['host'])) {
            return null;
        }
        $scheme = strtolower((string)$u['scheme']);
        if ($scheme === 'socks5h') {
            $scheme = 'socks5';
        }
        if (!in_array($scheme, ['http', 'https', 'socks5'], true)) {
            return null;
        }
        $default = ['https' => 443, 'socks5' => 1080, 'http' => 80][$scheme];
        $user = rawurldecode((string)($u['user'] ?? ''));
        $pass = rawurldecode((string)($u['pass'] ?? ''));
        return [
            'scheme' => $scheme,
            'host' => $u['host'],
            'port' => (int)($u['port'] ?? $default),
            'user' => $user,
            'pass' => $pass,
            'has_creds' => isset($u['user']) || isset($u['pass']),
        ];
    }

    /** Адрес прокси без учётных данных — для браузеров и отчётов: scheme://host[:port]. */
    public static function proxyWithoutCreds(string $proxy): string
    {
        $p = self::proxyParts($proxy);
        return $p === null ? $proxy : $p['scheme'] . '://' . $p['host'] . ':' . $p['port'];
    }

    /* ---------- Ретранслятор прокси ---------- */

    /** Доступен ли способ chrome-proxy: pcntl (ветки) и скрипт ретранслятора. */
    public static function relayAvailable(): bool
    {
        if (!is_file(__DIR__ . '/WrfRelay.php') || !is_file(dirname(__DIR__) . '/scripts/relay.php')) {
            return false;
        }
        require_once __DIR__ . '/WrfRelay.php';
        return function_exists('pcntl_fork') && class_exists(WrfRelay::class);
    }

    /**
     * Запуск локального ретранслятора (scripts/relay.php) для upstream-прокси.
     * Адрес upstream с учётными данными передаётся ребёнку через env, не через аргументы.
     * @return array{proc:resource,listen:string,url:string,pid:int}|null
     */
    public static function relayStart(string $upstream): ?array
    {
        if (!self::relayAvailable() || self::proxyParts($upstream) === null) {
            return null;
        }
        $env = getenv();
        $env[WrfRelay::ENV_UPSTREAM] = $upstream;
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']];
        $proc = proc_open(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/relay.php'), $spec, $pipes, null, $env, ['create_new_session' => true]);
        if (!is_resource($proc)) {
            return null;
        }
        fclose($pipes[0]);
        stream_set_timeout($pipes[1], 10);
        $line = fgets($pipes[1]);
        fclose($pipes[1]);
        $d = is_string($line) ? json_decode($line, true) : null;
        if (!is_array($d) || empty($d['ok']) || !is_string($d['listen'] ?? null)) {
            self::relayStop(['proc' => $proc, 'listen' => '', 'url' => '', 'pid' => 0]);
            return null;
        }
        return ['proc' => $proc, 'listen' => $d['listen'], 'url' => 'http://' . $d['listen'], 'pid' => (int)($d['pid'] ?? 0)];
    }

    /**
     * Останов ретранслятора: SIGTERM самому процессу и его группе (ветки соединений),
     * ожидание ухода, при необходимости SIGKILL. Гарантирует, что ветки не остаются.
     */
    public static function relayStop(array $relay): void
    {
        if (!is_resource($relay['proc'] ?? null)) {
            return;
        }
        // Настоящий pid ретранслятора — из его строки готовности; pid из proc_get_status может быть
        // промежуточной оболочкой (наблюдалось на раннере GitHub Actions).
        $st = proc_get_status($relay['proc']);
        $pid = (int)($relay['pid'] ?? 0) > 0 ? (int)$relay['pid'] : (int)($st['pid'] ?? 0);
        $alive = static function (int $p): bool {
            return $p > 0 && function_exists('posix_kill') && posix_kill($p, 0);
        };
        $signal = static function (int $sig) use ($relay, $pid): void {
            if (function_exists('posix_kill')) {
                @posix_kill($pid, $sig);
                @posix_kill(-$pid, $sig); // группа, если ретранслятор — её лидер
            }
            proc_terminate($relay['proc'], $sig);
        };
        // ожидание: proc_get_status забирает завершившегося ребёнка (иначе он зомби, а зомби «жив» для kill(pid, 0))
        $gone = function () use ($relay, $alive, $pid): bool {
            $st = proc_get_status($relay['proc']);
            return empty($st['running']) && !$alive($pid);
        };
        if (!empty($st['running'])) {
            $signal(SIGTERM);
            $deadline = microtime(true) + 3;
            while (!$gone() && microtime(true) < $deadline) {
                usleep(50000);
            }
            if (!$gone()) {
                $signal(SIGKILL);
                $deadline = microtime(true) + 1;
                while (!$gone() && microtime(true) < $deadline) {
                    usleep(50000);
                }
            }
        }
        proc_close($relay['proc']);
    }

    /**
     * Конфиг с секретом должен быть закрыт .gitignore репозитория, где он лежит.
     * git check-ignore; иначе пополняем .gitignore корня репозитория именем файла
     * (не значением). Конфига нет или он вне git-репозитория — защищать нечего, true.
     * Предупреждения — в STDERR.
     */
    public static function ensureConfigIgnored(?string $path = null): bool
    {
        $p = realpath($path ?? (self::configPath() ?? ''));
        if ($p === false || !is_file($p)) {
            return true;
        }
        $out = [];
        exec('git -C ' . escapeshellarg(dirname($p)) . ' rev-parse --show-toplevel 2>/dev/null', $out, $rc);
        if ($rc !== 0 || !isset($out[0]) || trim($out[0]) === '') {
            return true;
        }
        $top = trim($out[0]);
        $rel = ltrim(substr($p, strlen($top)), '/');
        exec('git -C ' . escapeshellarg($top) . ' check-ignore -q -- ' . escapeshellarg($rel) . ' 2>/dev/null', $o2, $rc2);
        if ($rc2 === 0) {
            return true;
        }
        $gi = $top . '/.gitignore';
        $entry = basename($p);
        $lines = is_file($gi) ? array_map('trim', file($gi, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];
        if (in_array($entry, $lines, true)) {
            return true;
        }
        $content = is_file($gi) ? rtrim((string)file_get_contents($gi)) . "\n" : '';
        if (file_put_contents($gi, $content . $entry . "\n") === false) {
            fwrite(STDERR, "⚠️  конфиг {$p} не закрыт .gitignore: нет записи в {$gi}\n");
            return false;
        }
        fwrite(STDERR, "⚠️  .gitignore пополнен записью {$entry}: {$gi}\n");
        return false;
    }

    /* ---------- Сеть ---------- */

    /**
     * GET/POST через curl; прокси любой схемы (http/https/socks) поддерживает CURLOPT_PROXY.
     * @param string|null $data тело POST
     * @param array<string,string> $headers заголовки
     * @return array{body:string,status:int,note:string,url:string}
     */
    public static function fetch(string $url, ?string $proxy = null, string $ua = self::UA, int $timeout = 20, ?string $data = null, array $headers = []): array
    {
        $ch = curl_init($url);
        $hdrs = $headers;
        if ($data !== null && !isset($hdrs['Content-Type'])) {
            $hdrs['Content-Type'] = 'application/x-www-form-urlencoded';
        }
        $curlHeaders = [];
        foreach ($hdrs as $k => $v) {
            $curlHeaders[] = "$k: $v";
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(15, $timeout),
            CURLOPT_USERAGENT => $ua,
            CURLOPT_HTTPHEADER => $curlHeaders,
        ]);
        if ($proxy !== null && $proxy !== '') {
            curl_setopt($ch, CURLOPT_PROXY, $proxy);
        }
        if ($data !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        }
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $effective = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $errno = curl_errno($ch);
        // curl_close() не нужен с PHP 8.0 (deprecated в 8.5): handle освобождается при выходе.
        unset($ch);
        if ($body === false) {
            // сообщение curl может содержать адрес прокси — в отчёт только errno
            return ['body' => '', 'status' => 0, 'note' => 'curl errno ' . $errno, 'url' => $url];
        }
        return ['body' => (string)$body, 'status' => $status, 'note' => $status === 0 ? 'curl errno ' . $errno : '', 'url' => $effective];
    }

    /* ---------- Детекторы отказов ---------- */

    public static function isChallenge(string $body): bool
    {
        $head = strtolower(substr($body, 0, 4000));
        foreach (self::CHALLENGE_MARKERS as $m) {
            if (str_contains($head, $m)) {
                return true;
            }
        }
        return false;
    }

    /** JS-оболочка: 200 и тело есть, но контент рендерится только браузером
     *  (TASS: 1.8 КБ с div#root против 619 КБ DOM с результатами). */
    public static function isJsShell(string $body): bool
    {
        return strlen($body) < 5000 && (bool)preg_match('~<div id="(root|app|__next)"~', $body);
    }

    /** Классы отказа, при которых сайт ответил по HTTP (маршрут до него работает). */
    public const HTTP_CLASSES = ['js', 'forbidden', 'rate', 'auth', 'gone', 'server', 'client', 'other'];
    /** Классы отказа, при которых следующие способы — смена IP и/или браузер. */
    public const BROWSER_CLASSES = ['js', 'forbidden', 'rate', 'client', 'curl_error'];

    /**
     * Диагноз попытки — чем именно сайт отказал. Определяет следующий способ, а не номер в списке.
     *   network    — маршрут не работает (DNS/connect/timeout): лечит смена маршрута — прокси;
     *   tls        — сертификату не доверяем: доверие локальное, прокси не лечит; остаётся http-вариант;
     *   curl_error — соединение есть, curl споткнулся (HTTP/2, обрыв): повтор с браузерными заголовками;
     *   js         — JS-заглушка (challenge / js-shell / пустое тело): нужен браузер;
     *   forbidden  — 403 (WAF, гео): смена IP и браузер;   rate — 429: смена IP;
     *   client     — прочие 4xx (400, 405, 451…): браузер, смена IP;   auth — 401: браузеры не помогают;
     *   gone       — 404/410, server — 5xx: только архив;   browser_error — браузер не отдал DOM.
     */
    public static function diagnose(array $attempt): string
    {
        $note = (string)($attempt['note'] ?? '');
        $status = (int)($attempt['status'] ?? 0);
        if (preg_match('~^curl errno (\d+)$~', $note, $m)) {
            if (self::isTlsError($note)) {
                return 'tls';
            }
            return in_array((int)$m[1], [6, 7, 28], true) ? 'network' : 'curl_error';
        }
        if (in_array($note, self::JS_NOTES, true)) {
            return 'js';
        }
        if ($status === 403) {
            return 'forbidden';
        }
        if ($status === 429) {
            return 'rate';
        }
        if ($status === 401) {
            return 'auth';
        }
        if (in_array($status, [404, 410], true)) {
            return 'gone';
        }
        if ($status >= 500) {
            return 'server';
        }
        if ($status >= 400) {
            return 'client';
        }
        if ($status === 0) {
            return 'browser_error';
        }
        return 'other';
    }

    /**
     * План браузерных способов: для каждого инструмента — напрямую, затем через прокси;
     * только по маршрутам, которые дошли до сайта. Порядок: chrome → chrome-proxy → playwright → playwright-proxy.
     * @return list<array{0:string,1:bool}> [инструмент, через прокси]
     */
    public static function browserPlan(bool $directOk, bool $proxyOk, bool $chrome, bool $playwright): array
    {
        $plan = [];
        foreach (['chrome', 'playwright'] as $tool) {
            if (!($tool === 'chrome' ? $chrome : $playwright)) {
                continue;
            }
            if ($directOk) {
                $plan[] = [$tool, false];
            }
            if ($proxyOk) {
                $plan[] = [$tool, true];
            }
        }
        return $plan;
    }

    /** Пометка попытки по телу и статусу: challenge / js-shell / empty body / note curl. */
    public static function attemptNote(array $r): string
    {
        if (self::isChallenge($r['body'])) {
            return 'challenge';
        }
        if (self::isJsShell($r['body'])) {
            return 'js-shell';
        }
        if ($r['status'] === 200 && $r['body'] === '') {
            return 'empty body';
        }
        return (string)($r['note'] ?? '');
    }

    /** Движок отказал из-за отсутствия ключа в конфиге (повтор через прокси бессмыслен). */
    public static function isConfigMissing(string $note): bool
    {
        return (bool)preg_match('~^no [a-z_]+ in config$~', $note);
    }

    /** Смена схемы http/https: legacy-сайты только по http или битый TLS.
     *  www-вариант не нужен: CURLOPT_FOLLOWLOCATION сам следует редиректам www. */
    public static function urlVariants(string $url): array
    {
        if (!preg_match('~^(https?)://(.*)$~', $url, $m)) {
            return [];
        }
        [, $scheme, $rest] = $m;
        $other = $scheme === 'https' ? 'http' : 'https';
        return ["$other://{$rest}"];
    }

    /** Сетевая ошибка (DNS/connect/timeout): типична для исходящих блокировок из РФ;
     *  вариации UA/схемы на том же способе бессмысленны — сразу прокси. */
    public static function isNetworkError(string $note): bool
    {
        return (bool)preg_match('/curl errno (6|7|28)\b/', $note);
    }

    /** TLS-отказ (errno 60 и род.): российские сайты на сертификатах НУЦ Минцифры,
     *  которых нет в дефолтном trust store. Лечится системной установкой сертификатов,
     *  а не прокси: доверие к сертификату проверяется локально. */
    public static function isTlsError(string $note): bool
    {
        return (bool)preg_match('/curl errno (35|51|58|60|77|80|82|83|90|91)\b/', $note);
    }

    /* ---------- Headless Chrome ---------- */

    /** Headless Chrome для JS-челленджей (приём из skills/news-web t-invest-agent). */
    public static function chromeBin(): ?string
    {
        foreach (['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser'] as $bin) {
            $out = [];
            exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null', $out, $rc);
            if ($rc === 0 && isset($out[0]) && trim($out[0]) !== '') {
                return trim($out[0]);
            }
        }
        return null;
    }

    /**
     * Headless Chrome --dump-dom. $proxyServer — только адрес без учётных данных (обычно локальный
     * ретранслятор, http://127.0.0.1:PORT): Chrome не берёт учётные данные прокси ни из аргумента,
     * ни из env (references/methods.md, 2026-11-28), а адрес с паролем в аргументе виден в списке процессов.
     * @param string|null $proxyServer scheme://host:port или null
     */
    public static function chromeFetch(string $url, int $timeoutMs = 30000, ?string $proxyServer = null): array
    {
        $bin = self::chromeBin();
        if ($bin === null) {
            return ['body' => '', 'status' => 0, 'note' => 'no chrome binary', 'url' => $url];
        }
        $cmd = escapeshellarg($bin) . ' --headless=new --disable-gpu --disable-blink-features=AutomationControlled'
            . ' --window-size=1920,1080 --user-agent=' . escapeshellarg(self::CHROME_UA)
            . ' --dump-dom --timeout=' . (int)$timeoutMs
            . ($proxyServer !== null && self::proxyParts($proxyServer) !== null && !self::proxyParts($proxyServer)['has_creds'] ? ' --proxy-server=' . escapeshellarg($proxyServer) : '')
            . ' ' . escapeshellarg($url) . ' 2>/dev/null';
        $lines = [];
        exec($cmd, $lines, $rc);
        $body = implode("\n", $lines);
        if ($rc !== 0 || $body === '') {
            return ['body' => '', 'status' => 0, 'note' => 'chrome exit ' . $rc, 'url' => $url];
        }
        return ['body' => $body, 'status' => 200, 'note' => '', 'url' => $url];
    }

    /* ---------- Wayback ---------- */

    /** Ближайший снапшот Wayback (API обычно доступен напрямую). */
    public static function waybackSnapshot(string $url): ?string
    {
        $r = self::fetch('https://archive.org/wayback/available?url=' . rawurlencode($url));
        return $r['status'] === 200 ? self::parseWaybackAvailable($r['body']) : null;
    }

    /** URL ближайшего снапшота из ответа archive.org/wayback/available; null — снапшота нет. */
    public static function parseWaybackAvailable(string $json): ?string
    {
        $d = json_decode($json, true);
        $snap = is_array($d) ? ($d['archived_snapshots']['closest'] ?? null) : null;
        return is_array($snap) && !empty($snap['available']) && is_string($snap['url'] ?? null) ? $snap['url'] : null;
    }

    /* ---------- Поисковые движки: сеть ---------- */

    /** Поиск через lite.duckduckgo.com/lite/ (POST q=). @return array{results:?array,status:int,note:string} */
    public static function ddgLite(string $query, ?string $proxy = null, int $limit = 10): array
    {
        $r = self::fetch('https://lite.duckduckgo.com/lite/', $proxy, self::UA, 20, http_build_query(['q' => $query]));
        if ($r['status'] !== 200 || $r['body'] === '') {
            return ['results' => null, 'status' => $r['status'], 'note' => $r['note']];
        }
        $out = self::parseDdgLite($r['body'], $limit);
        return ['results' => $out ?: null, 'status' => 200, 'note' => ''];
    }

    /** Brave Search API: свой индекс, JSON, ключ X-Subscription-Token. */
    public static function braveSearch(string $query, ?string $proxy = null, int $limit = 10): array
    {
        $key = self::configKey('brave_api_key');
        if ($key === null) {
            return ['results' => null, 'status' => 0, 'note' => 'no brave_api_key in config'];
        }
        $r = self::fetch('https://api.search.brave.com/res/v1/web/search?q=' . rawurlencode($query) . '&count=' . $limit, $proxy, self::UA, 25, null, ['X-Subscription-Token' => $key, 'Accept' => 'application/json']);
        if ($r['status'] !== 200) {
            return ['results' => null, 'status' => $r['status'], 'note' => $r['note']];
        }
        $out = self::parseBrave($r['body'], $limit);
        return ['results' => $out ?: null, 'status' => 200, 'note' => ''];
    }

    /** Tavily: search API для агентов, ключ Bearer. */
    public static function tavilySearch(string $query, ?string $proxy = null, int $limit = 10): array
    {
        $key = self::configKey('tavily_api_key');
        if ($key === null) {
            return ['results' => null, 'status' => 0, 'note' => 'no tavily_api_key in config'];
        }
        $body = json_encode(['query' => $query, 'max_results' => $limit, 'search_depth' => 'basic']);
        $r = self::fetch('https://api.tavily.com/search', $proxy, self::UA, 30, $body, ['Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json']);
        if ($r['status'] !== 200) {
            return ['results' => null, 'status' => $r['status'], 'note' => $r['note']];
        }
        $out = self::parseTavily($r['body'], $limit);
        return ['results' => $out ?: null, 'status' => 200, 'note' => ''];
    }

    /** Jina s.jina.ai: поиск для агентов; из РФ direct = 451, только через прокси.
     *  Поиск требует ключ (401 без него); reader r.jina.ai — без ключа. */
    public static function jinaSearch(string $query, ?string $proxy = null, int $limit = 10): array
    {
        $key = self::configKey('jina_api_key');
        if ($key === null) {
            return ['results' => null, 'status' => 0, 'note' => 'no jina_api_key in config'];
        }
        if ($proxy === null) {
            return ['results' => null, 'status' => 0, 'note' => 'jina requires proxy (451 from RU)'];
        }
        $h = ['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $key];
        $r = self::fetch('https://s.jina.ai/' . rawurlencode($query), $proxy, self::UA, 40, null, $h);
        if ($r['status'] !== 200) {
            return ['results' => null, 'status' => $r['status'], 'note' => $r['note']];
        }
        $out = self::parseJina($r['body'], $limit);
        return ['results' => $out ?: null, 'status' => 200, 'note' => ''];
    }

    /** Поиск Bing: серверный HTML, рынок ru-RU обязателен (без него словари).
     *  URL органики лежит в редиректе /ck/a?…u=a1<base64url>. */
    public static function bingSearch(string $query, ?string $proxy = null, int $limit = 10): array
    {
        $url = 'https://www.bing.com/search?q=' . rawurlencode($query) . '&mkt=ru-RU&setlang=ru';
        $r = self::fetch($url, $proxy, self::UA_BROWSER, 25);
        if ($r['status'] !== 200 || $r['body'] === '') {
            return ['results' => null, 'status' => $r['status'], 'note' => $r['note']];
        }
        $out = self::parseBing($r['body'], $limit);
        return ['results' => $out ?: null, 'status' => 200, 'note' => ''];
    }

    /* ---------- Поисковые движки: разбор выдачи (чистые функции) ---------- */

    /**
     * @return list<array{title:string,url:string,snippet:string}>
     */
    public static function parseDdgLite(string $html, int $limit = 10): array
    {
        $out = [];
        preg_match_all('~<a(?=[^>]*class=["\']result-link["\'])[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)</a>~s', $html, $mm, PREG_SET_ORDER);
        foreach ($mm as $m) {
            $out[] = ['title' => trim((string)preg_replace('/\s+/', ' ', strip_tags($m[2]))), 'url' => self::ddgTarget($m[1]), 'snippet' => ''];
        }
        preg_match_all('~class=["\']result-snippet["\'][^>]*>(.*?)</td>~s', $html, $sn, PREG_SET_ORDER);
        foreach ($sn as $i => $s) {
            if (isset($out[$i])) {
                $out[$i]['snippet'] = mb_substr(trim((string)preg_replace('/\s+/', ' ', strip_tags($s[1]))), 0, 300);
            }
        }
        return array_slice($out, 0, $limit);
    }

    /** Ссылка ddg: прямая, протокол-относительная (//…) или обёртка /l/?uddg=<encoded>. */
    public static function ddgTarget(string $href): string
    {
        if (str_starts_with($href, '//')) {
            $href = 'https:' . $href;
        }
        $host = (string)parse_url($href, PHP_URL_HOST);
        if (str_ends_with(strtolower($host), 'duckduckgo.com')) {
            parse_str((string)parse_url($href, PHP_URL_QUERY), $q);
            if (isset($q['uddg']) && is_string($q['uddg']) && $q['uddg'] !== '') {
                return $q['uddg'];
            }
        }
        return $href;
    }

    /**
     * @return list<array{title:string,url:string,snippet:string}>
     */
    public static function parseBing(string $html, int $limit = 10): array
    {
        $out = [];
        preg_match_all('~<li class="b_algo".*?</li>~s', $html, $bm, PREG_SET_ORDER);
        foreach ($bm as $b0) {
            if (!preg_match('~<h2[^>]*>.*?<a[^>]*href="([^"]+)"[^>]*>(.*?)</a>~s', $b0[0], $m)) {
                continue;
            }
            $snippet = '';
            if (preg_match('~<p[^>]*>(.*?)</p>~s', $b0[0], $p)) {
                $snippet = mb_substr(trim((string)preg_replace('/\s+/', ' ', strip_tags($p[1]))), 0, 300);
            }
            $out[] = [
                'title' => trim((string)preg_replace('/\s+/', ' ', strip_tags($m[2]))),
                'url' => self::bingTarget(html_entity_decode($m[1], ENT_QUOTES)),
                'snippet' => $snippet,
            ];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /** URL источника из ссылки Bing: прямой либо редирект /ck/a?…u=a1<base64url>. */
    public static function bingTarget(string $href): string
    {
        if (preg_match('/[?&]u=a1([^&"]+)/', $href, $u)) {
            $dec = base64_decode(strtr($u[1], '-_', '+/'), true);
            if ($dec !== false && preg_match('~^https?://~', $dec)) {
                return $dec;
            }
        }
        return $href;
    }

    /**
     * @return list<array{title:string,url:string,snippet:string}>
     */
    public static function parseBrave(string $json, int $limit = 10): array
    {
        $d = json_decode($json, true);
        $out = [];
        foreach ((is_array($d) ? ($d['web']['results'] ?? []) : []) as $it) {
            $out[] = ['title' => (string)($it['title'] ?? ''), 'url' => (string)($it['url'] ?? ''), 'snippet' => mb_substr((string)($it['description'] ?? ''), 0, 300)];
        }
        return array_slice($out, 0, $limit);
    }

    /**
     * @return list<array{title:string,url:string,snippet:string}>
     */
    public static function parseTavily(string $json, int $limit = 10): array
    {
        $d = json_decode($json, true);
        $out = [];
        foreach ((is_array($d) ? ($d['results'] ?? []) : []) as $it) {
            $out[] = ['title' => (string)($it['title'] ?? ''), 'url' => (string)($it['url'] ?? ''), 'snippet' => mb_substr((string)($it['content'] ?? ''), 0, 300)];
        }
        return array_slice($out, 0, $limit);
    }

    /**
     * @return list<array{title:string,url:string,snippet:string}>
     */
    public static function parseJina(string $json, int $limit = 10): array
    {
        $d = json_decode($json, true);
        $out = [];
        foreach (array_slice((is_array($d) ? ($d['data'] ?? []) : []), 0, $limit) as $it) {
            $out[] = ['title' => (string)($it['title'] ?? ''), 'url' => (string)($it['url'] ?? ''), 'snippet' => mb_substr((string)($it['description'] ?? $it['content'] ?? ''), 0, 300)];
        }
        return $out;
    }

    /* ---------- Сервисы, отдающие тело ---------- */

    /** Tavily extract: тело страницы через их рендер; нужен ключ, из РФ — прокси. */
    public static function tavilyExtract(string $url, ?string $proxy = null): ?array
    {
        $key = self::configKey('tavily_api_key');
        if ($key === null) {
            return null;
        }
        $r = self::fetch('https://api.tavily.com/extract', $proxy, self::UA, 40, json_encode(['urls' => [$url]]), ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $key]);
        if ($r['status'] !== 200) {
            return null;
        }
        $raw = self::parseTavilyExtract($r['body']);
        return $raw === null ? null : ['body' => $raw, 'status' => 200];
    }

    /** raw_content первой ссылки из ответа api.tavily.com/extract; null — тела нет (или короче 500 байт). */
    public static function parseTavilyExtract(string $json): ?string
    {
        $d = json_decode($json, true);
        $raw = is_array($d) ? ($d['results'][0]['raw_content'] ?? null) : null;
        return is_string($raw) && strlen($raw) >= 500 ? $raw : null;
    }

    /** Jina r.jina.ai: reader, рендерит JS и отдаёт markdown; из РФ только прокси. */
    public static function jinaReader(string $url, ?string $proxy = null): array
    {
        if ($proxy === null) {
            return ['body' => '', 'status' => 0, 'note' => 'jina requires proxy (451 from RU)'];
        }
        $h = ['Accept' => 'application/json'];
        $key = self::configKey('jina_api_key');
        if ($key !== null) {
            $h['Authorization'] = 'Bearer ' . $key;
        }
        $r = self::fetch('https://r.jina.ai/' . $url, $proxy, self::UA, 45, null, $h);
        if ($r['status'] !== 200) {
            return ['body' => '', 'status' => $r['status'], 'note' => $r['note']];
        }
        $md = self::parseJinaReader($r['body']);
        return ['body' => $md, 'status' => 200, 'note' => $md === '' ? 'empty reader content' : ''];
    }

    /** markdown статьи из ответа r.jina.ai (data.content или data.markdown); '' — пусто. */
    public static function parseJinaReader(string $json): string
    {
        $d = json_decode($json, true);
        if (!is_array($d)) {
            return '';
        }
        $data = is_array($d['data'] ?? null) ? $d['data'] : [];
        return (string)($data['content'] ?? $data['markdown'] ?? '');
    }

    /* ---------- Playwright ---------- */

    public const ENV_PLAYWRIGHT_MODULES = 'WEB_RESEARCH_FALLBACK_PLAYWRIGHT_MODULES';

    /** node из PATH или null. */
    public static function nodeBin(): ?string
    {
        $out = [];
        exec('command -v node 2>/dev/null', $out, $rc);
        return $rc === 0 && isset($out[0]) && trim($out[0]) !== '' ? trim($out[0]) : null;
    }

    /**
     * Каталог node_modules с модулем playwright: env WEB_RESEARCH_FALLBACK_PLAYWRIGHT_MODULES
     * (задан — решает он, в том числе «модуля нет»); иначе поиск вверх от каталога запуска,
     * затем от каталога навыка, затем кэш npx (~/.npm/_npx/<hash>/node_modules).
     * null — модуль не найден.
     */
    public static function playwrightModules(?string $cwd = null, ?string $skillDir = null, ?string $home = null): ?string
    {
        // env задан — он решает: каталог с playwright или «модуля нет» (поиск не продолжается)
        $env = getenv(self::ENV_PLAYWRIGHT_MODULES);
        if (is_string($env) && $env !== '') {
            return is_dir(rtrim($env, '/') . '/playwright') ? rtrim($env, '/') : null;
        }
        foreach (self::configDirs($cwd, $skillDir) as $dir) {
            if (is_dir($dir . '/node_modules/playwright')) {
                return $dir . '/node_modules';
            }
        }
        $home = $home ?? (getenv('HOME') ?: null);
        if (is_string($home) && $home !== '') {
            foreach (glob($home . '/.npm/_npx/*/node_modules/playwright', GLOB_ONLYDIR) ?: [] as $hit) {
                return dirname($hit);
            }
        }
        return null;
    }

    /** Доступен ли способ playwright: node и модуль playwright. */
    public static function playwrightAvailable(): bool
    {
        return self::nodeBin() !== null && self::playwrightModules() !== null;
    }

    /**
     * Рендер через scripts/playwright-render.cjs: движки chrome → chromium → firefox → webkit,
     * первый успешный. Прокси (с учётными данными или без) передаётся через env.
     * @return array{body:string,status:int,note:string,url:string,engine:?string}
     */
    public static function playwrightRender(string $url, ?string $proxy, int $timeout, string $out): array
    {
        $node = self::nodeBin();
        $modules = self::playwrightModules();
        if ($node === null || $modules === null) {
            return ['body' => '', 'status' => 0, 'note' => 'playwright not available (node or module missing)', 'url' => $url, 'engine' => null];
        }
        $env = getenv();
        $env['NODE_PATH'] = $modules;
        unset($env['WRF_PROXY']);
        if ($proxy !== null) {
            $env['WRF_PROXY'] = $proxy;
        }
        $script = dirname(__DIR__) . '/scripts/playwright-render.cjs';
        $cmd = escapeshellarg($node) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($url) . ' --out ' . escapeshellarg($out) . ' --timeout ' . (int)$timeout;
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $spec, $pipes, null, $env);
        if (!is_resource($proc)) {
            return ['body' => '', 'status' => 0, 'note' => 'playwright: process not started', 'url' => $url, 'engine' => null];
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $d = json_decode($stdout, true);
        if (!is_array($d) || empty($d['ok'])) {
            $err = is_array($d) ? (string)($d['error'] ?? 'render failed') : 'no JSON output';
            return ['body' => '', 'status' => 0, 'note' => mb_substr($err, 0, 200), 'url' => $url, 'engine' => null];
        }
        $body = is_file($out) ? (string)file_get_contents($out) : '';
        return ['body' => $body, 'status' => 200, 'note' => '', 'url' => $url, 'engine' => isset($d['engine']) ? (string)$d['engine'] : null];
    }

    /* ---------- Видео: yt-dlp ---------- */

    /** Хосты видеохостингов: для них перебор способов не нужен — содержимое даёт yt-dlp. */
    public const VIDEO_HOSTS = ['youtube.com', 'youtu.be', 'youtube-nocookie.com', 'rutube.ru', 'vimeo.com', 'dailymotion.com', 'vkvideo.ru', 'coub.com', 'twitch.tv'];
    /** Хосты, где видео определяется путём. */
    public const VIDEO_HOSTS_BY_PATH = ['vk.com' => '/video', 'ok.ru' => '/video'];

    /** Адрес видеохостинга (ролик, а не страница сайта). */
    public static function isVideoUrl(string $url): bool
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        $path = (string)parse_url($url, PHP_URL_PATH);
        foreach (self::VIDEO_HOSTS as $h) {
            if ($host === $h || str_ends_with($host, '.' . $h)) {
                return true;
            }
        }
        foreach (self::VIDEO_HOSTS_BY_PATH as $h => $prefix) {
            if (($host === $h || str_ends_with($host, '.' . $h)) && str_starts_with($path, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /** yt-dlp из PATH или null. */
    public static function ytdlpBin(): ?string
    {
        $out = [];
        exec('command -v yt-dlp 2>/dev/null', $out, $rc);
        return $rc === 0 && isset($out[0]) && trim($out[0]) !== '' ? trim($out[0]) : null;
    }

    /** Стереть учётные данные и адрес прокси из текста (сообщения об ошибках внешних программ). */
    public static function maskProxy(string $text, ?string $proxy): string
    {
        if ($proxy === null) {
            return $text;
        }
        $p = self::proxyParts($proxy);
        $variants = [$proxy];
        if ($p !== null) {
            $variants[] = $p['scheme'] . '://' . $p['host'] . ':' . $p['port'];
            $variants[] = $p['host'] . ':' . $p['port'];
            $variants[] = $p['host'];
            if ($p['has_creds']) {
                $variants[] = $p['user'] . ':' . $p['pass'] . '@' . $p['host'];
                if (strlen($p['pass']) >= 3) {
                    $variants[] = $p['pass'];
                }
                if (strlen($p['user']) >= 3) {
                    $variants[] = $p['user'];
                }
            }
        }
        foreach (array_filter($variants, static fn (string $v): bool => $v !== '') as $v) {
            $text = str_replace($v, '[proxy]', $text);
        }
        // и любой другой «user:pass@host» (со схемой или без) — на случай, если программа напечатает адрес в ином виде
        return (string)preg_replace('~(?:[a-z][a-z0-9+.-]*://)?[^\s/:@]+:[^\s/@]+@[^\s/:@]+~i', '[proxy]', $text);
    }

    /** WebVTT-субтитры → текст: без таймкодов, тегов и повторов «раскрывающихся» строк автоматических субтитров. */
    public static function vttToText(string $vtt): string
    {
        $out = [];
        $prev = [];
        $cue = [];
        $inCue = false;
        $flush = static function () use (&$out, &$prev, &$cue): void {
            foreach ($cue as $line) {
                if (!in_array($line, $prev, true)) {
                    $out[] = $line;
                }
            }
            if ($cue !== []) {
                $prev = $cue;
            }
            $cue = [];
        };
        foreach (preg_split('~\r?\n~', $vtt) ?: [] as $raw) {
            $line = trim($raw);
            if ($line === '') {
                if ($inCue) {
                    $inCue = false;
                    $flush();
                }
                continue;
            }
            if (!$inCue) {
                if (preg_match('~^\d{2}:\d{2}:\d{2}\.\d{3}\s*-->\s*\d{2}:\d{2}:\d{2}\.\d{3}~', $line)) {
                    $inCue = true;
                }
                continue;
            }
            $text = trim((string)preg_replace('~\s+~', ' ', html_entity_decode((string)preg_replace('~<[^>]*>~', '', $raw), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ($text !== '') {
                $cue[] = $text;
            }
        }
        if ($inCue) {
            $flush();
        }
        return implode("\n", $out);
    }

    /** json3-субтитры (YouTube) → текст: сегменты событий склеиваются, «\n» разделяет строки. */
    public static function json3ToText(string $json): string
    {
        $d = json_decode($json, true);
        $text = '';
        foreach ((is_array($d) ? ($d['events'] ?? []) : []) as $ev) {
            foreach (($ev['segs'] ?? []) as $seg) {
                $text .= (string)($seg['utf8'] ?? '');
            }
        }
        $lines = [];
        foreach (preg_split('~\n~', $text) ?: [] as $line) {
            $line = trim((string)preg_replace('~\s+~', ' ', html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ($line !== '' && ($lines === [] || end($lines) !== $line)) {
                $lines[] = $line;
            }
        }
        return implode("\n", $lines);
    }

    /**
     * Текст из DOM-обёртки браузера: Chrome/Playwright показывают text/* как
     * <html><head>…</head><body><pre>текст</pre></body></html>. Не обёртка — вернуть как есть.
     */
    public static function textFromDom(string $dom): string
    {
        if (preg_match('~^\s*(?:<!DOCTYPE html>)?<html>\s*<head[^>]*>.*?</head>\s*<body>\s*<pre[^>]*>(.*)</pre>\s*</body>\s*</html>\s*$~is', $dom, $m)) {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return $dom;
    }

    /** Это тело — субтитры (WebVTT или json3), а не страница «Sorry…» или ошибка. */
    public static function isSubtitleBody(string $body, string $ext): bool
    {
        $body = preg_replace('~^\xEF\xBB\xBF~', '', $body);
        if ($ext === 'json3') {
            $d = json_decode($body, true);
            return is_array($d) && isset($d['events']) && is_array($d['events']);
        }
        return (bool)preg_match('~^\s*WEBVTT~', $body);
    }

    /**
     * Содержимое видеоролика через yt-dlp: метаданные → markdown; субтитры скачивает сам навык.
     *
     * yt-dlp отдаёт подписанные URL субтитров (requested_subtitles), но сам часто не может их
     * скачать без browser-impersonation (YouTube отвечает 429). Поэтому файлы субтитров, которые
     * yt-dlp успел записать, используются, а остальные скачиваются по URL цепочкой $downloader
     * (curl → браузеры). Языки перебираются в порядке запроса; автоперевод бывает заблокирован
     * («Sorry…», 429) — тогда берётся следующий язык (обычно оригинал), и пометка это указывает.
     *
     * Прокси — через конфиг-файл с правами 0600 во временном каталоге, не через аргументы.
     * @param callable|null $downloader fn(string $url): array{body:string,status:int,note:string,method:string}
     * @param string $workDir каталог для конфига и субтитров (удаляет вызывающая сторона)
     * @param string $langs приоритет языков через запятую; «origin» — язык ролика (по умолчанию origin,ru,en:
     *                    оригинал точнее для цитат, перевод делает агент)
     * @return array{body:string,status:int,note:string,url:string,engine:?string}
     */
    public static function ytdlpExtract(string $url, ?string $proxy, int $timeout, string $workDir, ?callable $downloader = null, string $langs = 'origin,ru,en'): array
    {
        $bin = self::ytdlpBin();
        if ($bin === null) {
            return ['body' => '', 'status' => 0, 'note' => 'yt-dlp not available', 'url' => $url, 'engine' => null];
        }
        if (!is_dir($workDir) && !@mkdir($workDir, 0700, true) && !is_dir($workDir)) {
            return ['body' => '', 'status' => 0, 'note' => 'yt-dlp: work dir not created', 'url' => $url, 'engine' => null];
        }
        $conf = $workDir . '/yt-dlp.conf';
        $cfg = "--no-playlist\n";
        if ($proxy !== null) {
            // в конфиге yt-dlp имя опции — с «--»: без него «proxy <url>» станет позиционным аргументом (адресом видео)
            $cfg .= '--proxy ' . str_replace(["\r", "\n"], '', $proxy) . "\n";
        }
        if (@file_put_contents($conf, $cfg) === false) {
            return ['body' => '', 'status' => 0, 'note' => 'yt-dlp: config not written', 'url' => $url, 'engine' => null];
        }
        chmod($conf, 0600);
        $socket = max(5, min($timeout, 20));
        $cmd = escapeshellarg($bin)
            . ' --config-location ' . escapeshellarg($conf)
            . ' --skip-download --sub-langs "ru,en" --write-auto-subs'
            . ' --socket-timeout ' . $socket . ' --no-progress --no-warnings --ignore-config'
            . ' --print-json --paths ' . escapeshellarg($workDir) . ' -o "%(id)s.%(ext)s" ' . escapeshellarg($url) . ' 2>&1';
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            @unlink($conf);
            return ['body' => '', 'status' => 0, 'note' => 'yt-dlp: process not started', 'url' => $url, 'engine' => null];
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $deadline = microtime(true) + $timeout * 3;
        $buffer = '';
        while (true) {
            $buffer .= (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
            $st = proc_get_status($proc);
            if (!$st['running']) {
                $buffer .= (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc, SIGKILL);
                break;
            }
            usleep(100000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        @unlink($conf);
        $lines = preg_split('~\r?\n~', rtrim($buffer)) ?: [];
        $meta = null;
        foreach (array_reverse($lines) as $l) {
            $d = json_decode((string)$l, true);
            if (is_array($d) && isset($d['id'])) {
                $meta = $d;
                break;
            }
        }
        if ($meta === null) {
            $err = '';
            foreach (array_reverse($lines) as $l) {
                $l = trim((string)$l);
                if ($l !== '' && !str_starts_with($l, '{')) {
                    $err = $l;
                    break;
                }
            }
            $err = mb_substr(self::maskProxy(preg_replace('~\x1b\[[0-9;]*m~', '', $err), $proxy), 0, 200);
            return ['body' => '', 'status' => 0, 'note' => 'yt-dlp: ' . ($err !== '' ? $err : 'no output'), 'url' => $url, 'engine' => null];
        }

        // Субтитры скачивает сам навык (yt-dlp без browser-impersonation получает 429). Кандидаты — в порядке $langs
        // (по умолчанию оригинал → ru → en), внутри языка ручные дорожки раньше автоматических; автопереводы
        // (код вида «ru-en») не пробуем — YouTube блокирует их чаще всего, а перевод надёжнее сделать из транскрипта.
        $manual = is_array($meta['subtitles'] ?? null) ? $meta['subtitles'] : [];
        $auto = is_array($meta['automatic_captions'] ?? null) ? $meta['automatic_captions'] : [];
        $origin = strtolower((string)($meta['language'] ?? ''));
        $pickTrack = static function (array $tracks, string $lang): ?array {
            $list = $tracks[$lang] ?? null;
            if (!is_array($list) || $list === []) {
                return null;
            }
            foreach (['vtt', 'json3'] as $ext) {
                foreach ($list as $t) {
                    if (is_array($t) && ($t['ext'] ?? '') === $ext && is_string($t['url'] ?? null) && $t['url'] !== '') {
                        return ['ext' => $ext, 'url' => $t['url']];
                    }
                }
            }
            $t = $list[0] ?? null;
            return is_array($t) && is_string($t['url'] ?? null) && $t['url'] !== '' ? ['ext' => (string)($t['ext'] ?? 'vtt'), 'url' => $t['url']] : null;
        };
        $candidates = [];
        $order = [];
        foreach (preg_split('~\s*,\s*~', (string)$langs) ?: [] as $want) {
            $want = strtolower(trim((string)$want));
            if ($want === 'origin') {
                $want = $origin;
            }
            if ($want !== '' && !in_array($want, $order, true)) {
                $order[] = $want;
            }
        }
        foreach ($order as $l) {
            if ($l === '' || str_contains((string)$l, '-')) {
                continue;
            }
            $tr = $pickTrack($manual, (string)$l);
            if ($tr === null) {
                $tr = $pickTrack($auto, (string)$l);
                if ($tr !== null) {
                    $tr['kind'] = 'авто';
                }
            } else {
                $tr['kind'] = 'ручные';
            }
            if ($tr !== null) {
                $candidates[(string)$l] = $tr;
            }
        }
        $transcript = '';
        $lang = null;
        $kind = null;
        $via = null;
        $failed = [];
        $downloader ??= static fn (string $u): array => [
            'method' => $proxy !== null ? 'curl-proxy' : 'curl',
        ] + self::fetch($u, $proxy, self::UA_BROWSER, max(5, min($timeout, 30)), null, self::BROWSER_HEADERS);
        foreach ($candidates as $l => $tr) {
            $r = $downloader($tr['url']);
            $body = (string)($r['body'] ?? '');
            if ((int)($r['status'] ?? 0) !== 200 || $body === '') {
                $failed[] = $l . ':' . ((int)($r['status'] ?? 0) ?: 'error');
                continue;
            }
            $body = self::textFromDom($body);
            if (!self::isSubtitleBody($body, $tr['ext'])) {
                // страница «Sorry…», consent или пустой ответ — YouTube блокирует этот трек
                $failed[] = $l . ':blocked';
                continue;
            }
            $transcript = $tr['ext'] === 'json3' ? self::json3ToText($body) : self::vttToText($body);
            $lang = (string)$l;
            $kind = (string)$tr['kind'];
            $via = (string)($r['method'] ?? 'curl');
            break;
        }
        if ($transcript === '') {
            $lang = $kind = $via = null;
        }
        $title = (string)($meta['title'] ?? '');
        $date = (string)($meta['upload_date'] ?? '');
        if (strlen($date) === 8) {
            $date = substr($date, 0, 4) . '-' . substr($date, 4, 2) . '-' . substr($date, 6, 2);
        }
        $dur = (int)($meta['duration'] ?? 0);
        $duration = $dur > 0 ? sprintf('%d:%02d:%02d', intdiv($dur, 3600), intdiv($dur % 3600, 60), $dur % 60) : '';
        $origin = (string)($meta['language'] ?? '');
        $md = "# {$title}\n\n"
            . '- Автор: ' . (string)($meta['uploader'] ?? ($meta['channel'] ?? '')) . "\n"
            . '- Дата публикации: ' . $date . "\n"
            . ($duration !== '' ? '- Длительность: ' . $duration . "\n" : '')
            . '- Язык ролика: ' . ($origin !== '' ? $origin : 'не указан') . "\n"
            . '- Адрес: ' . (string)($meta['webpage_url'] ?? $url) . "\n"
            . '- Источник текста: ' . ($transcript !== ''
                ? 'субтитры (' . $lang . ($origin === '' ? '' : ($lang !== $origin ? ' — перевод' : ' — оригинал')) . ($kind ? ', ' . $kind : '') . ($via ? ', ' . $via : '') . ')'
                : 'только метаданные — субтитров нет' . ($failed !== [] ? ' (' . implode(', ', $failed) . ')' : '') . ($candidates === [] ? ' — у ролика нет дорожек' : '')) . "\n\n"
            . "## Описание\n\n" . trim((string)($meta['description'] ?? '')) . "\n\n"
            . ($transcript !== '' ? "## Транскрипт ({$lang})\n\n{$transcript}\n" : '');
        $note = $transcript !== ''
            ? 'subtitles=' . $lang . ($via ? ' via ' . $via : '') . ($failed !== [] ? '; failed: ' . implode(', ', $failed) : '')
            : 'no subtitles' . ($failed !== [] ? ': ' . implode(', ', $failed) : '');
        return ['body' => $md, 'status' => 200, 'note' => $note, 'url' => (string)($meta['webpage_url'] ?? $url), 'engine' => 'yt-dlp'];
    }

    /* ---------- CLI ---------- */

    /**
     * Разбор простых CLI-аргументов: позиционные + --key value / --flag.
     * $flags — имена опций без значения (boolean true), даже если дальше идёт не `--`.
     * @return array{0:list<string>,1:array<string,string|bool>}
     */
    public static function argv(array $argv, array $flags = []): array
    {
        $pos = [];
        $opt = [];
        $n = count($argv);
        for ($i = 1; $i < $n; $i++) {
            $a = $argv[$i];
            if (str_starts_with($a, '--')) {
                $k = substr($a, 2);
                if (!in_array($k, $flags, true) && $i + 1 < $n && !str_starts_with($argv[$i + 1], '--')) {
                    $opt[$k] = $argv[++$i];
                } else {
                    $opt[$k] = true;
                }
            } else {
                $pos[] = $a;
            }
        }
        return [$pos, $opt];
    }

    /** Целая опция ≥ $min; не задана — $default; задана неверно (флаг без значения, не число, меньше $min) — null. */
    public static function intOpt(array $opt, string $key, int $default, int $min = 1): ?int
    {
        if (!array_key_exists($key, $opt)) {
            return $default;
        }
        $v = $opt[$key];
        if (!is_string($v) || !preg_match('/^\d{1,9}$/', trim($v))) {
            return null;
        }
        $int = (int)trim($v);
        return $int >= $min ? $int : null;
    }

    /** JSON-отчёт в stdout (без секретов). */
    public static function emit(array $report): void
    {
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    }
}
