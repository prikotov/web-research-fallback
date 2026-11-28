<?php

declare(strict_types=1);

/**
 * fetch.php — перебор способов доступа к URL: direct → вариации → прокси → chrome → reader-сервисы → Wayback.
 *
 *   php <skill-dir>/scripts/fetch.php URL [--out FILE] [--timeout N] [--proxy URL] [--no-wayback] [--no-chrome]
 *
 * Тело — в файл (out), JSON-отчёт — в stdout: {url, ok, method, status, bytes, out, final_url,
 * proxy_available, config, hint, attempts[{method,status,note}], error}. Секреты в отчёт не попадают.
 * Предупреждения — в stderr. Код выхода: 0 — тело получено, 1 — все способы мимо или неверный ввод.
 */
require_once dirname(__DIR__) . '/shared/WrfClient.php';

const USAGE = 'usage: php <skill-dir>/scripts/fetch.php URL [--out FILE] [--timeout N] [--proxy URL] [--no-wayback] [--no-chrome]';

[$pos, $opt] = WrfClient::argv($argv, ['no-wayback', 'no-chrome']);

$url = $pos[0] ?? null;
$timeout = WrfClient::intOpt($opt, 'timeout', 20, 1);
$attempts = [];
$result = null;
$proxy = null;
$configPath = null;
$tlsOnOriginal = false;

$error = null;
if ($url === null) {
    $error = USAGE;
} elseif ($timeout === null) {
    $error = '--timeout: expected an integer >= 1';
}

/** Одна попытка; true — тело получено. */
$try = function (string $method, string $u, bool $useProxy = false, string $ua = WrfClient::UA, ?int $t = null, array $h = [], bool $chrome = false) use (&$attempts, &$result, &$tlsOnOriginal, &$proxy, $timeout, $url): bool {
    $r = $chrome ? WrfClient::chromeFetch($u, ($t ?? $timeout) * 1000) : WrfClient::fetch($u, $useProxy ? $proxy : null, $ua, $t ?? $timeout, null, $h);
    $note = WrfClient::attemptNote($r);
    $attempts[] = ['method' => $method, 'status' => $r['status'], 'note' => $note];
    if ($u === $url && WrfClient::isTlsError($note)) {
        $tlsOnOriginal = true;
    }
    if ($result === null && $r['status'] === 200 && $r['body'] !== '' && !in_array($note, WrfClient::JS_NOTES, true)) {
        $result = ['method' => $method, 'status' => 200, 'bytes' => strlen($r['body']), 'body' => $r['body'], 'url' => $r['url']];
    }
    return $result !== null;
};
$lastNote = static function () use (&$attempts): string {
    return (string)end($attempts)['note'];
};
$jsSeen = static function () use (&$attempts): bool {
    foreach ($attempts as $a) {
        if (in_array($a['note'], WrfClient::JS_NOTES, true)) {
            return true;
        }
    }
    return false;
};

if ($error === null) {
    WrfClient::ensureConfigIgnored();
    $configPath = WrfClient::foundConfigPath();
    $proxy = WrfClient::loadProxy(is_string($opt['proxy'] ?? null) && $opt['proxy'] !== '' ? $opt['proxy'] : null);

    if (!$try('direct', $url)) {
        if (WrfClient::isTlsError($lastNote())) {
            // Сертификаты НУЦ Минцифры: доверие локальное, прокси не лечит.
            // Причина и официальная ссылка установки — в hint отчёта.
            $attempts[] = ['method' => 'proxy', 'status' => null, 'note' => 'skipped: TLS-доверие локальное, прокси не лечит'];
        } else {
            // Сетевая ошибка (DNS/connect/timeout, типично для блокировок из РФ) —
            // вариации на том же способе бессмысленны: сразу прокси.
            if (!WrfClient::isNetworkError($lastNote())) {
                if (!$try('direct-browser', $url, false, WrfClient::UA_BROWSER, min(12, $timeout), WrfClient::BROWSER_HEADERS)) {
                    foreach (WrfClient::urlVariants($url) as $i => $v) {
                        if ($try('direct-variant-' . ($i + 1), $v, false, WrfClient::UA_BROWSER, min(12, $timeout), WrfClient::BROWSER_HEADERS)) {
                            break;
                        }
                    }
                }
            }
            if ($result === null && $proxy !== null) {
                if (!$try('proxy', $url, true, WrfClient::UA_BROWSER, null, WrfClient::BROWSER_HEADERS)) {
                    if (!WrfClient::isNetworkError($lastNote())) {
                        foreach (WrfClient::urlVariants($url) as $i => $v) {
                            if ($try('proxy-variant-' . ($i + 1), $v, true, WrfClient::UA_BROWSER, min(12, $timeout), WrfClient::BROWSER_HEADERS)) {
                                break;
                            }
                        }
                    }
                }
            }
        }
        // Chrome-способ (приём news-web): JS-челлендж, JS-оболочка или пустое тело — рендерим браузером.
        // Прокси chrome не передаётся (см. WrfClient::chromeFetch).
        if ($result === null && $jsSeen() && !isset($opt['no-chrome'])) {
            $try('chrome', $url, false, WrfClient::CHROME_UA, null, [], true);
        }
        // Jina reader (r.jina.ai): рендерит JS, отдаёт markdown; из РФ только прокси.
        if ($result === null && $jsSeen() && $proxy !== null) {
            $jr = WrfClient::jinaReader($url, $proxy);
            if ($jr['body'] !== '') {
                $attempts[] = ['method' => 'jina', 'status' => 200, 'note' => 'reader markdown'];
                $result = ['method' => 'jina', 'status' => 200, 'bytes' => strlen($jr['body']), 'body' => $jr['body'], 'url' => $url];
            } else {
                $attempts[] = ['method' => 'jina', 'status' => $jr['status'], 'note' => $jr['note']];
            }
        }
        // Tavily extract (ключ в конфиге): тело через их рендер.
        if ($result === null && $jsSeen()) {
            $tv = WrfClient::tavilyExtract($url, $proxy);
            if ($tv !== null) {
                $attempts[] = ['method' => 'tavily', 'status' => 200, 'note' => ''];
                $result = ['method' => 'tavily', 'status' => 200, 'bytes' => strlen($tv['body']), 'body' => $tv['body'], 'url' => $url];
            } elseif (WrfClient::configKey('tavily_api_key') !== null) {
                $attempts[] = ['method' => 'tavily', 'status' => 0, 'note' => 'extract failed'];
            }
        }
        // Wayback: публичный архив, если мёртв на всех способах.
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
    // reader-сервисы отдают текст (markdown), остальное — HTML
    $ext = in_array($result['method'], ['jina', 'tavily'], true) ? '.md' : '.html';
    $out = isset($opt['out']) && is_string($opt['out']) && $opt['out'] !== '' ? $opt['out'] : '/tmp/wrf_' . substr(md5($url), 0, 10) . $ext;
    file_put_contents($out, $result['body']);
}
// hint — только при TLS-отказе на исходном адресе (на варианте схемы errno 35 — не про сертификаты Минцифры)
$hint = $tlsOnOriginal ? 'TLS-отказ: сертификат сайта выпущен НУЦ Минцифры и не входит в системный trust store. '
    . 'Установите корневой сертификат в систему с официальной страницы: ' . WrfClient::RU_CA_INSTALL_URL : null;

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
    'error' => $error,
]);
if ($error !== null) {
    fwrite(STDERR, $error . "\n");
}
exit($result !== null ? 0 : 1);
