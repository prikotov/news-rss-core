<?php
/**
 * Офлайн-тесты news-rss-core: shared/NewsRssClient.php — разбор RSS, кэш, поиск,
 * CLI-контракты. Сеть не трогают; SQLite — временная база.
 * Запуск: php tests/shared/client.php. Код выхода 0/1.
 */
declare(strict_types=1);

require_once __DIR__ . '/../lib.php';
require_once __DIR__ . '/../fixtures.php';
require dirname(__DIR__, 2) . '/shared/NewsRssClient.php';

// parseRss: счёт, даты, entity/CDATA
foreach (['interfax' => 25, 'prime' => 25, 'ria' => 100, 'tass' => 100, 'rbc' => 12, 'kommersant' => 12] as $src => $n) {
    $items = NewsRssClient::parseRss(fixtureXml($src));
    check(count($items) === $n, "parseRss {$src}: {$n} item'ов");
    $first = $items[0];
    check(($first['title'] ?? '') !== '' && str_starts_with((string)($first['link'] ?? ''), 'https://'), "parseRss {$src}: title и link");
    check(preg_match('~^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}Z$~', (string)($first['published_at'] ?? '')) === 1, "parseRss {$src}: published_at UTC");
    check(($first['date'] ?? '') === '2026-12-03', "parseRss {$src}: date");
}
$interfax = NewsRssClient::parseRss(fixtureXml('interfax'));
check($interfax[0]['description'] !== '', 'parseRss: description не пустой');
check($interfax[0]['category'] !== '', 'parseRss interfax: category');

// parseDate: RFC 822 → UTC
check(NewsRssClient::parseDate('Thu, 03 Dec 2026 17:46:00 +0300') === gmmktime(14, 46, 0, 12, 3, 2026), 'parseDate: +0300 → UTC');
check(NewsRssClient::parseDate('') === null && NewsRssClient::parseDate('garbage') === null, 'parseDate: мусор → null');

// text: entity и пробелы
check(NewsRssClient::text('  A &amp; B <b>x</b>  ') === 'A & B <b>x</b>', 'text: entity, пробелы');
try {
    NewsRssClient::parseRss('<html>not rss</html>');
    check(false, 'parseRss: не-RSS должен бросать');
} catch (RuntimeException) {
    check(true, 'parseRss: не-RSS бросает');
}

// nowUtc: суффикс UTC без подстановки epoch (регрессия: «U» в формате date())
check(preg_match('~^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} UTC$~', NewsRssClient::nowUtc()) === 1, 'nowUtc: формат YYYY-MM-DD HH:MM:SS UTC');

// words
check(NewsRssClient::words('  Сбербанк   ДИВИДЕНДЫ ') === ['сбербанк', 'дивиденды'], 'words: нижний регистр, без пустых');
check(NewsRssClient::words('   ') === [], 'words: пусто');

// Кэш: вставка, дедупликация, состояние
$db = sys_get_temp_dir() . '/news-rss-core-test-' . getmypid() . '.sqlite';
@unlink($db);
$pdo = NewsRssClient::connect($db);
$items = NewsRssClient::parseRss(fixtureXml('kommersant'));
check(NewsRssClient::store($pdo, 'kommersant', $items, '2026-12-03 10:00:00 UTC') === [12, 0], 'store: 12 новых');
check(NewsRssClient::store($pdo, 'kommersant', $items, '2026-12-03 10:05:00 UTC') === [0, 12], 'store: повтор — 0 новых, дубли пропущены');
NewsRssClient::logFetch($pdo, 'kommersant', 200, 12, 'inserted 0', '2026-12-03 10:05:00 UTC');
$ria = NewsRssClient::parseRss(fixtureXml('ria'));
NewsRssClient::store($pdo, 'ria', array_slice($ria, 0, 50), '2026-12-03 10:00:00 UTC');
$state = NewsRssClient::cacheState($pdo);
check($state['kommersant']['items'] === 12 && $state['ria']['items'] === 50 && $state['interfax']['items'] === 0, 'cacheState: счётчики по источникам');
check($state['kommersant']['last_fetched_at'] === '2026-12-03 10:05:00 UTC', 'cacheState: последняя выборка');

// search: кириллица без регистра, AND, источники, даты
// Слово из реального заголовка фикстуры — в верхнем регистре
$word = '';
foreach ($items as $it) {
    preg_match_all('~[А-Яа-яЁё]{6,}~u', $it['title'], $m);
    foreach ($m[0] as $w) {
        if (mb_strlen($w, 'UTF-8') > mb_strlen($word, 'UTF-8')) {
            $word = $w;
        }
    }
}
check($word !== '', 'search: слово из фикстуры найдено');
$r = NewsRssClient::search($pdo, mb_strtoupper($word, 'UTF-8'), [], null, null);
$r2 = NewsRssClient::search($pdo, mb_strtolower($word, 'UTF-8'), [], null, null);
check(count($r) > 0 && count($r) === count($r2), 'search: кириллица регистронезависимо (' . count($r) . ')');
check($r[0]['relevance'] >= ($r[count($r) - 1]['relevance'] ?? 0), 'search: сортировка по релевантности');
check(NewsRssClient::search($pdo, $word, ['interfax'], null, null) === [], 'search: фильтр по пустому источнику → пусто');
$onlyK = NewsRssClient::search($pdo, $word, ['kommersant'], null, null);
check(count(array_filter($onlyK, static fn(array $x): bool => $x['source'] !== 'kommersant')) === 0, 'search: только kommersant');
$multi = NewsRssClient::search($pdo, $word, ['kommersant', 'ria'], null, null);
check(count($multi) >= count($onlyK), 'search: несколько источников');
check(NewsRssClient::search($pdo, $word, [], '2027-01-01', null) === [], 'search: дата из будущего → пусто');
check(NewsRssClient::search($pdo, $word . ' ничего-не-существует-xyz', [], null, null) === [], 'search: AND — все слова обязательны');
check(NewsRssClient::search($pdo, '   ', [], null, null) === [], 'search: пустой запрос');
$rows = NewsRssClient::search($pdo, "сбер'", [], null, null);
check(is_array($rows), 'search: апостроф в запросе не ломает');
@unlink($db);

// CLI-контракты: отказы без сети
$skill = dirname(__DIR__, 2);
$run = static function (string $script, string $args) use ($skill): array {
    exec('php ' . escapeshellarg($skill . '/scripts/' . $script) . ' ' . $args . ' 2>/dev/null', $o, $rc);
    return [$rc, implode("\n", $o)];
};
foreach ([
    ['search.php', '', '--query', 'search без опций'],
    ['search.php', '--query ""', '--query', 'search с пустым запросом'],
    ['search.php', '--query x --source bad', '--source', 'search с чужим источником'],
    ['search.php', '--query x --from 2026-12-10 --till 2026-12-01', '--from', 'search from > till'],
    ['search.php', '--query x --limit 0', '--limit', 'search с limit 0'],
    ['fetch.php', '--source nope', '--source', 'fetch с чужим источником'],
    ['sources.php', 'positional', 'позиционных', 'sources с позиционным'],
] as [$script, $args, $needle, $label]) {
    [$rc, $out] = $run($script, $args);
    check($rc === 1 && str_contains($out, '"ok": false') && str_contains($out, $needle), $label);
}

testFinish('shared/client');
