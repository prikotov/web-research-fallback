<?php
/**
 * Тесты docs/skill-md: тестируемый файл SKILL.md и метаданные копии.
 * Конвенции skill-creator: размер до 500 строк, name = имя папки, frontmatter
 * (license, package, version, updated, hash), обязательные разделы, команды в форме
 * `<skill-dir>/scripts/…`, без личных путей; version/updated/hash = верхней записи
 * CHANGELOG.md; hash = отпечаток файлов навыка.
 * Запуск: php tests/docs/skill-md.php (или через tests/run.php). Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';

$root = dirname(__DIR__, 2);
$skill = (string)file_get_contents($root . '/SKILL.md');

// frontmatter
check(preg_match('~\A---\n(.*?)\n---\n~s', $skill, $m) === 1, 'skill-md: frontmatter обрамлён ---');
$fm = [];
foreach (preg_split('~\n~', $m[1] ?? '') as $line) {
    if (preg_match('~^([a-z_]+):\s*(.*)$~', $line, $k)) {
        $fm[$k[1]] = trim($k[2], " \t\"'");
    }
}
check(preg_match('~^[a-z0-9]+(-[a-z0-9]+)*$~', $fm['name'] ?? '') === 1 && strlen($fm['name'] ?? '') <= 64, 'skill-md: name — kebab-case, до 64 символов');
check(($fm['name'] ?? '') === basename($root), 'skill-md: имя папки = name');
check(strlen($fm['description'] ?? '') > 0 && strlen($fm['description'] ?? '') <= 1024, 'skill-md: description до 1024 символов');
check(($fm['license'] ?? '') === 'MIT', 'skill-md: license');
check(preg_match('~^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $fm['package'] ?? '') === 1, 'skill-md: package — URL репозитория-источника');
check(preg_match('~^\d+\.\d+\.\d+$~', $fm['version'] ?? '') === 1, 'skill-md: version — семантическая версия');
check(preg_match('~^\d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC$~', $fm['updated'] ?? '') === 1, 'skill-md: updated — YYYY-MM-DD HH:MM UTC');
check(preg_match('~^[0-9a-f]{64}$~', $fm['hash'] ?? '') === 1, 'skill-md: hash — 64 hex');

// размер и разделы
check(count(file($root . '/SKILL.md', FILE_IGNORE_NEW_LINES)) <= 500, 'skill-md: до 500 строк');
foreach (['Когда использовать', 'Как использовать', 'Результат', 'Правила для агента'] as $h) {
    check(preg_match('~^## ' . preg_quote($h, '~') . '$~m', $skill) === 1, "skill-md: раздел «{$h}»");
}

// команды: только <skill-dir>/scripts/…, без абсолютных путей и путей от корня проекта
preg_match_all('~```(?:bash|sh)\n(.*?)```~s', $skill, $blocks);
$cmdLines = 0;
foreach ($blocks[1] as $block) {
    foreach (preg_split('~\n~', $block) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (str_contains($line, 'scripts/')) {
            $cmdLines++;
            check(preg_match('~^php <skill-dir>/scripts/[a-z-]+\.php~', $line) === 1, "skill-md: команда через <skill-dir>/scripts/: {$line}");
        }
    }
}
check($cmdLines >= 6, 'skill-md: не меньше 6 примеров команд');
check(!str_contains($skill, '<skills-dir>'), 'skill-md: плейсхолдер один — <skill-dir>');
check(substr_count($skill, '`<skill-dir>` — каталог этого SKILL.md, подставь его в команду') === 1, 'skill-md: пояснение плейсхолдера перед командами — одна строка');

// личные пути в доке и коде
$docs = ['SKILL.md', 'README.md', 'AGENTS.md', 'CHANGELOG.md'];
foreach (glob($root . '/references/*.md') ?: [] as $f) {
    $docs[] = substr($f, strlen($root) + 1);
}
foreach ($docs as $doc) {
    if (!is_file($root . '/' . $doc)) {
        check(false, "skill-md: есть файл {$doc}");
        continue;
    }
    check(preg_match('~(/home/|/Users/|/var/www/)~', (string)file_get_contents($root . '/' . $doc)) === 0, "skill-md: личных путей нет в {$doc}");
}
// секреты: в репозитории только пример конфига, сам конфиг закрыт .gitignore
check(is_file($root . '/.web-research-fallback.config.example.json'), 'skill-md: пример конфига .web-research-fallback.config.example.json');
check(!is_file($root . '/.web-research-fallback.config.json'), 'skill-md: конфиг с секретом не лежит в репозитории навыка (он в корне проекта-потребителя и входит в hash)');
$gitignore = (string)file_get_contents($root . '/.gitignore');
foreach (['.web-research-fallback.config.json', '.wrf_config.json'] as $entry) {
    check(in_array($entry, array_map('trim', explode("\n", $gitignore)), true), "skill-md: .gitignore закрывает {$entry}");
}

// CHANGELOG: верхняя запись = version/updated/hash
$chlog = (string)file_get_contents($root . '/CHANGELOG.md');
check(preg_match('~^## (\d+\.\d+\.\d+) — (\d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC)\n\nhash: ([0-9a-f]{64})\n~m', $chlog, $top) === 1, 'skill-md: CHANGELOG начинается с записи «## version — updated» и строки hash');
check(preg_match_all('~^## (\d+\.\d+\.\d+) — (\d{4}-\d{2}-\d{2} \d{2}:\d{2} UTC)$~m', $chlog, $entries, PREG_SET_ORDER) >= 1, 'skill-md: в CHANGELOG есть записи «## version — updated»');
check(($entries[0][1] ?? '') === ($fm['version'] ?? '') && ($entries[0][2] ?? '') === ($fm['updated'] ?? ''), 'skill-md: верхняя запись CHANGELOG = version и updated из SKILL.md');
check(str_contains($chlog, 'hash: ' . ($fm['hash'] ?? 'x')), 'skill-md: hash из SKILL.md есть в CHANGELOG');

// hash: sha256 по файлам навыка (без .git/ и data/), строки hash: → соль «hash: package»
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$files = [];
foreach ($it as $f) {
    $path = $f->getPathname();
    if ($f->isFile() && !str_contains($path, '/.git/') && !str_contains($path, '/data/')) {
        $files[] = $path;
    }
}
sort($files);
$blob = '';
foreach ($files as $path) {
    $blob .= preg_replace('~^hash: .*$~m', 'hash: package', (string)file_get_contents($path));
}
check(hash('sha256', $blob) === ($fm['hash'] ?? ''), 'skill-md: hash совпадает с отпечатком файлов (пересчитай: php <skill-creator>/scripts/hash.php --write <skill-dir>)');

testFinish('skill-md');
