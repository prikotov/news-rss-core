<?php
/**
 * Раннер тестов news-rss-core. Один файл — один тестируемый: docs/ (структура
 * SKILL.md), shared/ (разбор RSS, кэш, поиск, CLI-отказы всех скриптов).
 * Запуск: php tests/run.php. Код выхода 0/1.
 */
declare(strict_types=1);

$tests = ['docs/skill-md.php', 'shared/client.php'];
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
    exit(1);
}
