<?php

declare(strict_types=1);

/**
 * fetch.php — получает содержимое адреса; следующий способ выбирается по типу отказа, а не по номеру в списке.
 *
 *   php <skill-dir>/scripts/fetch.php URL [--out FILE] [--timeout N] [--proxy URL] [--no-wayback] [--no-chrome] [--no-playwright] [--no-ytdlp] [--subs origin,ru,en]
 *
 * Диагнозы (WrfClient::diagnose) и что за ними следует:
 *   сеть (DNS/connect/timeout)       → смена маршрута: прокси; затем открытый http-вариант (SNI/DPI-блок) → архив
 *   TLS (сертификату не доверяем)    → http-вариант того же адреса → архив
 *   403 / прочие 4xx / обрыв curl    → браузерные заголовки → смена IP (прокси) → браузеры → reader-сервисы → архив
 *   429                              → смена IP → браузеры → reader-сервисы → архив
 *   JS-заглушка (challenge/оболочка) → браузеры: напрямую, затем через прокси → reader-сервисы → архив
 *   401 / 404 / 410 / 5xx            → сразу архив
 *   видеохостинг                     → сразу yt-dlp (метаданные и субтитры), без браузеров
 * Браузерные способы запускаются только по маршрутам, которые дошли до сайта (WrfClient::browserPlan).
 *
 * Тело — в файл (out), JSON-отчёт — в stdout: {url, ok, method, status, bytes, out, final_url,
 * proxy_available, config, hint, attempts[{method,status,note}], tools, diagnosis, error}. Секреты
 * в отчёт не попадают. Предупреждения — в stderr. Код выхода: 0 — тело получено, 1 — все способы мимо или неверный ввод.
 */
require_once dirname(__DIR__) . '/shared/WrfClient.php';

const USAGE = 'usage: php <skill-dir>/scripts/fetch.php URL [--out FILE] [--timeout N] [--proxy URL] [--no-wayback] [--no-chrome] [--no-playwright] [--no-ytdlp] [--subs origin,ru,en]';

[$pos, $opt] = WrfClient::argv($argv, ['no-wayback', 'no-chrome', 'no-playwright', 'no-ytdlp']);

$url = $pos[0] ?? null;
$timeout = WrfClient::intOpt($opt, 'timeout', 20, 1);
$attempts = [];
$result = null;
$proxy = null;
$configPath = null;
$tlsOnOriginal = false;
$video = $url !== null && WrfClient::isVideoUrl($url);

$error = null;
if ($url === null) {
    $error = USAGE;
} elseif ($timeout === null) {
    $error = '--timeout: expected an integer >= 1';
}
// приоритет языков субтитров: «origin» (язык ролика) и коды языков через запятую
$subs = is_string($opt['subs'] ?? null) ? $opt['subs'] : 'origin,ru,en';
if ($error === null && !preg_match('~^(origin|[a-z]{2,3})(,(origin|[a-z]{2,3}))*$~i', str_replace(' ', '', $subs))) {
    $error = '--subs: expected comma-separated language codes, e.g. origin,ru,en';
}
$subs = strtolower(str_replace(' ', '', $subs));

$tools = [
    'chrome' => WrfClient::chromeBin() !== null,
    'relay' => WrfClient::relayAvailable(),
    'playwright' => WrfClient::playwrightAvailable(),
    'ytdlp' => WrfClient::ytdlpBin() !== null,
];

/** Зафиксировать попытку; true — тело получено. $trustNote — пометку не пересчитывать по телу (yt-dlp). */
$record = function (string $method, array $r, ?string $engine = null, bool $trustNote = false) use (&$attempts, &$result, &$tlsOnOriginal, $url): bool {
    $note = $trustNote ? (string)($r['note'] ?? '') : WrfClient::attemptNote($r);
    if ($engine !== null && $note === '') {
        $note = 'engine=' . $engine;
    }
    $attempts[] = ['method' => $method, 'status' => $r['status'], 'note' => $note];
    if (($r['url'] ?? $url) === $url && WrfClient::isTlsError($note)) {
        $tlsOnOriginal = true;
    }
    if ($result === null && $r['status'] === 200 && $r['body'] !== '' && !in_array($note, WrfClient::JS_NOTES, true)) {
        $result = ['method' => $method, 'status' => 200, 'bytes' => strlen($r['body']), 'body' => $r['body'], 'url' => $r['url']];
    }
    return $result !== null;
};
/** Попытка curl. */
$try = function (string $method, string $u, bool $useProxy = false, string $ua = WrfClient::UA, ?int $t = null, array $h = []) use ($record, &$proxy, $timeout): bool {
    return $record($method, WrfClient::fetch($u, $useProxy ? $proxy : null, $ua, $t ?? $timeout, null, $h));
};
$lastAttempt = static function () use (&$attempts): array {
    return $attempts === [] ? ['status' => 0, 'note' => ''] : end($attempts);
};
$diag = static function () use ($lastAttempt): string {
    return WrfClient::diagnose($lastAttempt());
};
$isHttp = static fn (string $c): bool => in_array($c, WrfClient::HTTP_CLASSES, true);
/** Смена схемы адреса (http↔https) — дешёвый способ, когда https не работает. Возвращает true при успехе. */
$tryVariants = function (string $u) use ($try, $timeout, &$urlHttp): bool {
    foreach (WrfClient::urlVariants($u) as $i => $v) {
        if ($try('direct-variant-' . ($i + 1), $v, false, WrfClient::UA_BROWSER, min(12, $timeout), WrfClient::BROWSER_HEADERS)) {
            $urlHttp = $v;
            return true;
        }
        $urlHttp = $v;
    }
    return false;
};

if ($error === null) {
    WrfClient::ensureConfigIgnored();
    $configPath = WrfClient::foundConfigPath();
    $proxy = WrfClient::loadProxy(is_string($opt['proxy'] ?? null) && $opt['proxy'] !== '' ? $opt['proxy'] : null);
    $urlHttp = $url; // адрес, по которому сайт отвечает по HTTP (может стать вариантом схемы)

    // Скачиватель субтитров по URL из yt-dlp (YouTube отвечает 429 без browser-impersonation):
    // curl через прокси → curl напрямую → Chrome через ретранслятор → Chrome → Playwright.
    $subtitleDownloader = function (string $u) use ($proxy, $tools, $opt, $timeout): array {
        $last = ['body' => '', 'status' => 0, 'note' => '', 'url' => $u, 'method' => 'curl'];
        // при настроенном прокси — только прокси-маршрут: прямой для видеохостов из РФ обычно заблокирован
        $curlTries = $proxy !== null ? [['curl-proxy', $proxy, $timeout]] : [['curl', null, $timeout]];
        foreach ($curlTries as [$m, $p, $t]) {
            $r = WrfClient::fetch($u, $p, WrfClient::UA_BROWSER, $t, null, WrfClient::BROWSER_HEADERS);
            if ($r['status'] === 200 && $r['body'] !== '') {
                return $r + ['method' => $m];
            }
            $last = $r + ['method' => $m];
        }
        if ($tools['chrome'] && !isset($opt['no-chrome'])) {
            if ($proxy !== null) {
                if ($tools['relay']) {
                    $relay = WrfClient::relayStart($proxy);
                    if ($relay !== null) {
                        try {
                            $r = WrfClient::chromeFetch($u, $timeout * 1000, $relay['url']);
                        } finally {
                            WrfClient::relayStop($relay);
                        }
                        if ($r['status'] === 200 && $r['body'] !== '') {
                            return $r + ['method' => 'chrome-proxy'];
                        }
                    }
                }
            } else {
                $r = WrfClient::chromeFetch($u, $timeout * 1000);
                if ($r['status'] === 200 && $r['body'] !== '') {
                    return $r + ['method' => 'chrome'];
                }
            }
        }
        if ($tools['playwright'] && !isset($opt['no-playwright'])) {
            $out = (string)tempnam(sys_get_temp_dir(), 'wrf_pw_');
            $r = WrfClient::playwrightRender($u, $proxy, $timeout, $out);
            $body = is_file($out) ? (string)file_get_contents($out) : '';
            @unlink($out);
            if ($r['status'] === 200 && $body !== '') {
                return ['body' => $body, 'status' => 200, 'note' => '', 'url' => $u, 'method' => $proxy !== null ? 'playwright-proxy' : 'playwright'];
            }
        }
        return $last;
    };

    if ($video) {
        // Видеохостинг: содержимое — метаданные и субтитры — даёт yt-dlp; браузеры и архив не нужны.
        if (isset($opt['no-ytdlp'])) {
            $attempts[] = ['method' => 'yt-dlp', 'status' => null, 'note' => 'disabled by --no-ytdlp'];
        } elseif (!$tools['ytdlp']) {
            $attempts[] = ['method' => 'yt-dlp', 'status' => null, 'note' => 'yt-dlp not available'];
        } else {
            $work = sys_get_temp_dir() . '/wrf_ytdlp_' . bin2hex(random_bytes(4));
            try {
                $record('yt-dlp', WrfClient::ytdlpExtract($url, $proxy, $timeout, $work, $subtitleDownloader, $subs), 'yt-dlp', true);
            } finally {
                if (is_dir($work)) {
                    foreach (glob($work . '/*') ?: [] as $f) {
                        @unlink($f);
                    }
                    @rmdir($work);
                }
            }
        }
    } elseif (!$try('direct', $url)) {
        $class = $diag();
        $directOk = $isHttp($class) || $class === 'curl_error'; // прямой маршрут дошёл до сайта
        $proxyOk = false;    // маршрут через прокси дошёл до сайта
        $proxyBlocked = false;

        if ($class === 'tls') {
            // Сертификату не доверяем (НУЦ Минцифры): доверие локальное, прокси не лечит. Сайт может отвечать по http.
            if (!$tryVariants($url)) {
                $class = $diag();
                $directOk = $isHttp($class);
            }
        } elseif (!$directOk) {
            // Маршрут заблокирован (исходящие блокировки из РФ): смена маршрута — прокси.
            if ($proxy !== null) {
                if (!$try('proxy', $url, true, WrfClient::UA_BROWSER, null, WrfClient::BROWSER_HEADERS)) {
                    $c = $diag();
                    if ($isHttp($c)) {
                        $proxyOk = true;
                        $class = $c;
                    } else {
                        $proxyBlocked = true;
                    }
                }
            }
            // Без прокси или прокси тоже заблокирован: SNI/DPI-блок лечит открытый http до того же хоста.
            if ($result === null && !$proxyOk) {
                if (!$tryVariants($url)) {
                    $c = $diag();
                    $directOk = $isHttp($c);
                    if ($directOk) {
                        $class = $c;
                    }
                }
            }
        } else {
            // Сайт ответил напрямую. Дешёвые уточнения curl перед дорогими браузерами:
            // 403/прочие 4xx/обрыв — браузерные заголовки; пустое тело при 200 — тоже (неоднозначный признак).
            $note = (string)$lastAttempt()['note'];
            if (in_array($class, ['forbidden', 'client', 'curl_error'], true) || $note === 'empty body') {
                if (!$try('direct-browser', $url, false, WrfClient::UA_BROWSER, min(12, $timeout), WrfClient::BROWSER_HEADERS)) {
                    $class = $diag();
                }
            }
            // Смена IP: геоблок, лимит по IP, бот-фильтр по адресу или TLS-отпечатку; при JS-заглушке
            // другой IP иногда получает контент сразу — дешевле браузера.
            if ($result === null && in_array($class, WrfClient::BROWSER_CLASSES, true) && $proxy !== null) {
                if (!$try('proxy', $url, true, WrfClient::UA_BROWSER, null, WrfClient::BROWSER_HEADERS)) {
                    $c = $diag();
                    if ($isHttp($c)) {
                        $proxyOk = true;
                    } else {
                        $proxyBlocked = true;
                    }
                }
            }
        }

        // Браузерные способы — только по маршрутам, дошедшим до сайта; порядок chrome → chrome-proxy → playwright → playwright-proxy.
        if ($result === null && in_array($class, WrfClient::BROWSER_CLASSES, true)) {
            $useChrome = !isset($opt['no-chrome']);
            $usePw = !isset($opt['no-playwright']);
            foreach (WrfClient::browserPlan($directOk, $proxy !== null && !$proxyBlocked, $useChrome && $tools['chrome'], $usePw && $tools['playwright']) as [$tool, $viaProxy]) {
                if ($tool === 'chrome') {
                    if ($viaProxy) {
                        // Chrome → локальный ретранслятор без авторизации → прокси с учётными данными (другой exit IP).
                        if (!$tools['relay']) {
                            $attempts[] = ['method' => 'chrome-proxy', 'status' => null, 'note' => 'relay unavailable (pcntl missing)'];
                            continue;
                        }
                        $relay = WrfClient::relayStart($proxy);
                        if ($relay === null) {
                            $attempts[] = ['method' => 'chrome-proxy', 'status' => null, 'note' => 'relay not started'];
                            continue;
                        }
                        try {
                            $record('chrome-proxy', WrfClient::chromeFetch($urlHttp, $timeout * 1000, $relay['url']));
                        } finally {
                            WrfClient::relayStop($relay);
                        }
                    } else {
                        $record('chrome', WrfClient::chromeFetch($urlHttp, $timeout * 1000));
                    }
                } else {
                    $pwOut = (string)tempnam(sys_get_temp_dir(), 'wrf_pw_');
                    $r = WrfClient::playwrightRender($urlHttp, $viaProxy ? $proxy : null, $timeout, $pwOut);
                    @unlink($pwOut);
                    $record($viaProxy ? 'playwright-proxy' : 'playwright', $r, $r['engine']);
                }
                if ($result !== null) {
                    break;
                }
            }
            // Почему инструмент не пробовали — видно в отчёте, а не угадывается.
            if ($useChrome && !$tools['chrome'] && $directOk) {
                $attempts[] = ['method' => 'chrome', 'status' => null, 'note' => 'no chrome binary'];
            }
            if ($usePw && !$tools['playwright'] && ($directOk || ($proxy !== null && !$proxyBlocked))) {
                $attempts[] = ['method' => 'playwright', 'status' => null, 'note' => 'playwright not available (node or module missing)'];
            }
        }

        // Reader-сервисы — после браузеров: рендерят JS с другого IP; полезны и при 403 от WAF.
        $refused = static function () use (&$attempts): bool {
            foreach ($attempts as $a) {
                if (in_array($a['status'], [403, 429], true)) {
                    return true;
                }
            }
            return false;
        };
        $jsSeen = static function () use (&$attempts): bool {
            foreach ($attempts as $a) {
                if (in_array($a['note'], WrfClient::JS_NOTES, true)) {
                    return true;
                }
            }
            return false;
        };
        if ($result === null && ($jsSeen() || $refused())) {
            if ($proxy !== null) {
                $jr = WrfClient::jinaReader($url, $proxy);
                if ($jr['body'] !== '') {
                    $attempts[] = ['method' => 'jina', 'status' => 200, 'note' => 'reader markdown'];
                    $result = ['method' => 'jina', 'status' => 200, 'bytes' => strlen($jr['body']), 'body' => $jr['body'], 'url' => $url];
                } else {
                    $attempts[] = ['method' => 'jina', 'status' => $jr['status'], 'note' => WrfClient::maskProxy($jr['note'], $proxy)];
                }
            }
        }
        if ($result === null && ($jsSeen() || $refused())) {
            $tv = WrfClient::tavilyExtract($url, $proxy);
            if ($tv !== null) {
                $attempts[] = ['method' => 'tavily', 'status' => 200, 'note' => ''];
                $result = ['method' => 'tavily', 'status' => 200, 'bytes' => strlen($tv['body']), 'body' => $tv['body'], 'url' => $url];
            } elseif (WrfClient::configKey('tavily_api_key') !== null) {
                $attempts[] = ['method' => 'tavily', 'status' => 0, 'note' => 'extract failed'];
            }
        }
        // Архив — последний источник: снапшот, а не живая страница.
        if ($result === null && !isset($opt['no-wayback'])) {
            $snap = WrfClient::waybackSnapshot($url);
            if ($snap !== null) {
                if (!$try('wayback', $snap) && $proxy !== null) {
                    $try('wayback-proxy', $snap, true);
                }
            } else {
                $attempts[] = ['method' => 'wayback', 'status' => null, 'note' => 'no snapshot'];
            }
        }
    }
}

$out = null;
if ($result !== null) {
    // yt-dlp и reader-сервисы отдают текст (markdown), остальное — HTML
    $ext = in_array($result['method'], ['jina', 'tavily', 'yt-dlp'], true) ? '.md' : '.html';
    $out = isset($opt['out']) && is_string($opt['out']) && $opt['out'] !== '' ? $opt['out'] : '/tmp/wrf_' . substr(md5($url), 0, 10) . $ext;
    file_put_contents($out, $result['body']);
}
// hint — только при TLS-отказе на исходном адресе (на варианте схемы errno 35 — не про сертификаты Минцифры)
$hint = null;
if ($tlsOnOriginal) {
    $hint = 'TLS-отказ: сертификат сайта выпущен НУЦ Минцифры и не входит в системный trust store. '
        . 'Установите корневой сертификат в систему с официальной страницы: ' . WrfClient::RU_CA_INSTALL_URL;
} elseif ($video && $result === null) {
    $hint = 'Видеохостинг: содержимое ролика (метаданные и субтитры) даёт yt-dlp — установите его (pip install yt-dlp) '
        . 'или передайте ролик навыку knowledge-extraction; браузеры и архив здесь не помогают.';
}
// diagnosis — класс отказа сайта: последняя попытка получить саму страницу (не reader-сервис и не архив)
$diagnosis = null;
if ($result === null) {
    if ($video) {
        $diagnosis = 'video';
    } else {
        // приоритет — попытке, дошедшей до сайта (что сайт сделал); иначе — последней попытке маршрута
        foreach ([true, false] as $httpOnly) {
            foreach (array_reverse($attempts) as $a) {
                if (in_array($a['method'], ['jina', 'tavily', 'wayback', 'wayback-proxy'], true) || preg_match('~^(chrome|no chrome|playwright not|relay |disabled|still blocked|net::|Target page|browserType)~', (string)$a['note'])) {
                    continue;
                }
                $c = WrfClient::diagnose($a);
                if ($httpOnly && !in_array($c, WrfClient::HTTP_CLASSES, true)) {
                    continue;
                }
                $diagnosis = $c;
                break 2;
            }
        }
        $diagnosis ??= $diag();
    }
}

WrfClient::emit([
    'url' => $url,
    'ok' => $result !== null,
    'method' => $result['method'] ?? null,
    'status' => $result['status'] ?? null,
    'bytes' => $result['bytes'] ?? 0,
    'out' => $out,
    'final_url' => $result['url'] ?? null,
    'proxy_available' => $proxy !== null,
    'config' => $configPath,
    'hint' => $hint,
    'attempts' => $attempts,
    'tools' => $tools,
    'diagnosis' => $diagnosis,
    'error' => $error,
]);
if ($error !== null) {
    fwrite(STDERR, $error . "\n");
}
exit($result !== null ? 0 : 1);
