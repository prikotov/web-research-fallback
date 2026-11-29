<?php

declare(strict_types=1);

/**
 * search.php — поиск источников: auto → tavily → brave → jina (только прокси) → ddg → bing;
 * каждый движок direct → прокси (движок без ключа — одна попытка).
 * ddg раньше bing: bing нестабилен — на тот же запрос отдаёт то релевантную выдачу,
 * то случайные результаты (проверено 2026-11-28, см. references/methods.md).
 *
 *   php <skill-dir>/scripts/search.php "запрос" [--limit N] [--engine auto|tavily|brave|jina|bing|ddg] [--proxy URL]
 *
 * JSON в stdout: {query, engine, method, status, note, results[{title,url,snippet}],
 * attempts[{engine,method,status,note}], config, error}. status/note — последней попытки.
 * tavily/brave/jina пропускаются без ключей в конфиге. Сниппеты — только навигация.
 * google/yandex/mail.ru не используем: enablejs / captcha / оболочка авторизации
 * (проверено 2026-11-25, см. references/methods.md).
 * Предупреждения — в stderr. Код выхода: 0 — есть результаты, 1 — пусто или неверный ввод.
 */
require_once dirname(__DIR__) . '/shared/WrfClient.php';

const USAGE = 'usage: php <skill-dir>/scripts/search.php "запрос" [--limit N] [--engine auto|tavily|brave|jina|ddg|bing] [--proxy URL]';

[$pos, $opt] = WrfClient::argv($argv);

$query = $pos[0] ?? null;
$limit = WrfClient::intOpt($opt, 'limit', 10, 1);
$engineOpt = is_string($opt['engine'] ?? null) ? $opt['engine'] : 'auto';

$error = null;
if ($query === null || trim($query) === '') {
    $error = USAGE;
} elseif ($limit === null) {
    $error = '--limit: expected an integer >= 1';
} elseif ($engineOpt !== 'auto' && !in_array($engineOpt, WrfClient::ENGINES, true)) {
    $error = '--engine: unknown "' . $engineOpt . '", expected auto|' . implode('|', WrfClient::ENGINES);
}

$r = ['results' => null, 'status' => 0, 'note' => $error ?? 'no results'];
$attempts = [];
$configPath = null;
$engineUsed = null;
$method = null;
if ($error === null) {
    WrfClient::ensureConfigIgnored();
    $configPath = WrfClient::foundConfigPath();
    $proxy = WrfClient::loadProxy(is_string($opt['proxy'] ?? null) && $opt['proxy'] !== '' ? $opt['proxy'] : null);

    $engines = $engineOpt === 'auto' ? WrfClient::ENGINES : [$engineOpt];
    foreach ($engines as $eng) {
        $call = match ($eng) {
            'tavily' => static fn (?string $p) => WrfClient::tavilySearch($query, $p, $limit),
            'brave' => static fn (?string $p) => WrfClient::braveSearch($query, $p, $limit),
            'jina' => static fn (?string $p) => WrfClient::jinaSearch($query, $p, $limit),
            'bing' => static fn (?string $p) => WrfClient::bingSearch($query, $p, $limit),
            default => static fn (?string $p) => WrfClient::ddgLite($query, $p, $limit),
        };
        // jina: только через прокси (451 из РФ), поэтому без direct-попытки; остальные — direct → прокси
        $tries = $eng === 'jina' ? [['jina', $proxy]] : [[$eng, null], [$eng . '-proxy', $proxy]];
        foreach ($tries as [$label, $p]) {
            if ($label !== $eng && ($p === null || WrfClient::isConfigMissing($r['note']))) {
                continue; // proxy-попытка: без прокси или когда движку не хватает ключа — бессмысленна
            }
            $r = $call($p);
            $method = $label;
            $attempts[] = ['engine' => $eng, 'method' => $method, 'status' => $r['status'], 'note' => $r['note']];
            if ($r['results'] !== null) {
                $engineUsed = $eng;
                break 2;
            }
        }
    }
}

WrfClient::emit([
    'query' => $query,
    'engine' => $engineUsed,
    'method' => $r['results'] !== null ? $method : null,
    'status' => $r['status'],
    'note' => $r['note'],
    'results' => $r['results'] ?? [],
    'attempts' => $attempts,
    'config' => $configPath,
    'error' => $error,
]);
if ($error !== null) {
    fwrite(STDERR, $error . "\n");
}
exit($r['results'] !== null ? 0 : 1);
