<?php
/**
 * Фикстура HTTP-ответов для тестов fetch.php и WrfClient::fetch (запускает tests/lib.php).
 * Ответ зависит от пути и User-Agent — как WAF/JS-challenge на живых сайтах.
 */
declare(strict_types=1);

$p = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
$send = static function (int $code, string $body, string $type = 'text/html; charset=utf-8'): void {
    http_response_code($code);
    header('Content-Type: ' . $type);
    header('Content-Length: ' . strlen($body));
    echo $body;
};
switch ($p) {
    case '/ok':
        $send(200, '<!doctype html><html><head><title>Статья</title></head><body><h1>Заголовок открытой страницы</h1><p>Текст статьи.</p></body></html>');
        break;
    case '/redirect':
        header('Location: /ok', true, 301);
        break;
    case '/forbid':
        // WAF по UA: исследовательский UA получает 403, браузерный — страницу
        if (str_contains($ua, 'web-research-fallback')) {
            $send(403, '<html><body>Forbidden</body></html>');
        } else {
            $send(200, '<html><body><h1>Статья для браузера</h1></body></html>');
        }
        break;
    case '/forbid403':
        // WAF режет всех: 403 независимо от UA — браузер может пройти
        $send(403, '<html><body><h1>403 Forbidden</h1></body></html>');
        break;
    case '/subs.vtt':
        // субтитры: отдаются любому клиенту
        $send(200, "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nОригинал <c> строка</c>\n\n00:00:02.000 --> 00:00:04.000\nОригинал строка\nвторая строка\n", 'text/vtt; charset=utf-8');
        break;
    case '/subs-blocked.vtt':
        // автоперевод: YouTube отвечает 429 без browser-impersonation
        $send(429, '', 'text/plain');
        break;
    case '/auth401':
        // бот-фильтр или закрытый раздел: 401 без тела
        $send(401, '<html><body>Unauthorized</body></html>');
        break;
    case '/boom':
        $send(500, '<html><body>Internal Server Error</body></html>');
        break;
    case '/challenge':
        $send(200, '<html><head><title>Just a moment...</title></head><body>Checking your browser before accessing the site.</body></html>');
        break;
    case '/shell':
        $send(200, '<html><body><div id="root"></div><script src="/app.js"></script></body></html>');
        break;
    case '/empty':
        $send(200, '');
        break;
    case '/json':
        $send(200, '{"ok":true}', 'application/json');
        break;
    default:
        $send(404, '<html><body>Not found</body></html>');
}
