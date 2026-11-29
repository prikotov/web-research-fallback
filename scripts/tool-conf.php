<?php

declare(strict_types=1);

/**
 * tool-conf.php — конфиг-файл с адресом прокси для стороннего инструмента, без вывода секрета.
 * Примитив для агента: агент знает, как звать yt-dlp или curl, но не должен видеть пароль прокси.
 *
 *   php <skill-dir>/scripts/tool-conf.php --tool ytdlp|curl|curl-plain|jina|tavily [--proxy URL]
 *
 * stdout — JSON {ok, tool, path, proxy, error}: path — файл с правами 0600. curl: адрес прокси
 * (если настроен) + User-Agent и заголовки браузера; curl-plain: только прокси; jina: как curl +
 * Accept: application/json (+ ключ из конфига); tavily: прокси + ключ из конфига; ytdlp: «--proxy URL».
 * Прокси — из --proxy, env или конфига проекта. Файл удаляет агент после использования (rm).
 * Код выхода 0/1.
 */
require_once dirname(__DIR__) . '/shared/WrfClient.php';

const USAGE = 'usage: php <skill-dir>/scripts/tool-conf.php --tool ytdlp|curl|curl-plain|jina|tavily [--proxy URL]';

[$pos, $opt] = WrfClient::argv($argv);
$tool = is_string($opt['tool'] ?? null) ? strtolower($opt['tool']) : null;
$report = ['ok' => false, 'tool' => $tool, 'path' => null, 'proxy' => false, 'error' => null];
if ($tool === null || !in_array($tool, WrfClient::TOOLS, true)) {
    $report['error'] = USAGE;
} else {
    WrfClient::ensureConfigIgnored();
    $r = WrfClient::toolConfig($tool, is_string($opt['proxy'] ?? null) && $opt['proxy'] !== '' ? $opt['proxy'] : null);
    $report = ['ok' => $r['ok'], 'tool' => $tool, 'path' => $r['path'], 'proxy' => $r['proxy'], 'error' => $r['error']];
}
WrfClient::emit($report);
if ($report['error'] !== null) {
    fwrite(STDERR, (string)$report['error'] . "\n");
}
exit($report['ok'] ? 0 : 1);
