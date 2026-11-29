<?php
/**
 * Раннер тестов web-research-fallback: запускает тестовые файлы, сводит код выхода.
 * Один тестовый файл — на один тестируемый: scripts/fetch.php → tests/scripts/fetch.php,
 * shared/WrfClient.php → tests/shared/wrfclient.php, SKILL.md → tests/docs/skill-md.php.
 * Новый тестовый файл — новая строка в списке $tests.
 * Запуск: php tests/run.php (из любого каталога). Код выхода 0/1.
 */
declare(strict_types=1);

$tests = ['docs/skill-md.php', 'docs/md-hygiene.php', 'shared/wrfclient.php', 'scripts/search.php', 'scripts/relay.php', 'scripts/playwright-render.php', 'scripts/chrome.php', 'scripts/render.php', 'scripts/vtt.php', 'scripts/tool-conf.php'];
$fail = [];
foreach ($tests as $t) {
    $o = [];
    exec('php ' . escapeshellarg(__DIR__ . '/' . $t) . ' 2>&1', $o, $rc);
    echo ($rc === 0 ? 'OK  ' : 'FAIL ') . $t . "\n";
    if ($rc !== 0) {
        $fail[] = $t;
        echo implode("\n", $o), "\n";
    }
}
if ($fail !== []) {
    fwrite(STDERR, 'FAIL: ' . implode(', ', $fail) . "\n");
    exit(1);
}
