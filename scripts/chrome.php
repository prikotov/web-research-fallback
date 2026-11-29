<?php

declare(strict_types=1);

/**
 * chrome.php — страница в headless Chrome (--dump-dom). Примитив: прячет поиск бинарника,
 * UA под платформу браузера и ретранслятор для прокси с паролем (Chrome пароль прокси не берёт).
 *
 *   php <skill-dir>/scripts/chrome.php URL [--out FILE] [--timeout N] [--proxy]
 *
 * --proxy — через прокси из конфига проекта (флаг без значения: пароль не входит в командную строку).
 * stdout — JSON {ok, out, bytes, via, note, elapsed}; DOM — в файле out (по умолчанию /tmp/wrf_chrome_<hash>.html),
 * он сохраняется и при отказе, чтобы агент посмотрел заглушку. note: challenge / js-shell / empty body /
 * no chrome binary / chrome exit N / relay not started. Код выхода 0/1.
 */
require_once dirname(__DIR__) . '/shared/WrfClient.php';

const USAGE = 'usage: php <skill-dir>/scripts/chrome.php URL [--out FILE] [--timeout N] [--proxy]';

[$pos, $opt] = WrfClient::argv($argv, ['proxy']);
$url = $pos[0] ?? null;
$timeout = WrfClient::intOpt($opt, 'timeout', 20, 1);
$report = ['ok' => false, 'out' => null, 'bytes' => 0, 'via' => null, 'note' => null, 'elapsed' => 0, 'error' => null];
if ($url === null) {
    $report['error'] = USAGE;
} elseif ($timeout === null) {
    $report['error'] = '--timeout: expected an integer >= 1';
}

if ($report['error'] === null) {
    WrfClient::ensureConfigIgnored();
    $proxy = isset($opt['proxy']) ? WrfClient::loadProxy() : null;
    if (isset($opt['proxy']) && $proxy === null) {
        $report['error'] = '--proxy: no proxy configured (.web-research-fallback.config.json or WEB_RESEARCH_FALLBACK_PROXY)';
    }
}
if ($report['error'] === null) {
    $t = microtime(true);
    $via = 'direct';
    if ($proxy !== null) {
        if (!WrfClient::relayAvailable()) {
            $r = ['body' => '', 'status' => 0, 'note' => 'relay unavailable (pcntl missing)', 'url' => $url];
            $via = null;
        } else {
            $relay = WrfClient::relayStart($proxy);
            if ($relay === null) {
                $r = ['body' => '', 'status' => 0, 'note' => 'relay not started', 'url' => $url];
                $via = null;
            } else {
                $via = 'relay';
                try {
                    $r = WrfClient::chromeFetch($url, $timeout * 1000, $relay['url']);
                } finally {
                    WrfClient::relayStop($relay);
                }
            }
        }
    } else {
        $r = WrfClient::chromeFetch($url, $timeout * 1000);
    }
    $report['elapsed'] = round(microtime(true) - $t, 1);
    $report['via'] = $r['note'] === 'no chrome binary' ? null : $via;
    $note = WrfClient::attemptNote($r);
    $report['note'] = $note !== '' ? $note : null;
    $report['bytes'] = strlen($r['body']);
    if ($r['body'] !== '') {
        $out = is_string($opt['out'] ?? null) && $opt['out'] !== '' ? $opt['out'] : '/tmp/wrf_chrome_' . substr(md5($url), 0, 10) . '.html';
        if (file_put_contents($out, $r['body']) !== false) {
            $report['out'] = $out;
        }
    }
    $report['ok'] = $r['status'] === 200 && $r['body'] !== '' && !in_array($note, WrfClient::JS_NOTES, true);
}
WrfClient::emit($report);
if ($report['error'] !== null) {
    fwrite(STDERR, $report['error'] . "\n");
}
exit($report['ok'] ? 0 : 1);
