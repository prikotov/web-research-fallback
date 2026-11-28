<?php
/**
 * Тесты docs/md-hygiene: маркеры списков во всех документах репозитория.
 * Маркер списка — только с начала строки, иначе это склейка.
 * Запуск: php tests/docs/md-hygiene.php (или через tests/run.php). Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';

$root = dirname(__DIR__, 2);
$docs = ['SKILL.md', 'README.md', 'AGENTS.md', 'CHANGELOG.md'];
foreach (glob($root . '/references/*.md') ?: [] as $f) {
    $docs[] = substr($f, strlen($root) + 1);
}
foreach ($docs as $doc) {
    check(is_file($root . '/' . $doc), "md-hygiene: есть файл {$doc}");
    if (!is_file($root . '/' . $doc)) {
        continue;
    }
    $bad = 0;
    foreach (file($root . '/' . $doc, FILE_IGNORE_NEW_LINES) as $ln) {
        // строка списка начинается с "- " (с отступом ≤2) — иначе это склейка
        if (preg_match('~^\s{0,2}- [A-ZА-ЯЁ`*_]~u', $ln) === 0 && preg_match('~[.)»]\s+- [A-ZА-ЯЁ]~u', $ln) === 1) {
            $bad++;
        }
    }
    check($bad === 0, "md-hygiene: склеенный маркер списка в {$doc} ({$bad})");
}

testFinish('md-hygiene');
