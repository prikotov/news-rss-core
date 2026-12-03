<?php
/**
 * Помощник офлайн-тестов news-rss-core: фикстуры — живые RSS-ленты 2026-12-03
 * (крупные обрезаны до 12 item'ов).
 */
declare(strict_types=1);

require_once __DIR__ . '/lib.php';

function fixtureXml(string $name): string
{
    $body = (string)file_get_contents(dirname(__DIR__) . "/tests/fixtures/{$name}.xml");
    check($body !== '', "fixture {$name} прочитана");
    return $body;
}
