<?php
/**
 * news-rss-core / search — поиск по кэшу новостей: слова (AND, без регистра),
 * фильтр по источникам и датам. --refresh — сначала обновить кэш. Сортировка:
 * релевантность (слово в заголовке весит больше), затем свежесть.
 *
 * php scripts/search.php --query "ЛСР делистинг" [--source interfax,tass] [--from 2026-11-01] [--till 2026-12-03] [--limit 30] [--refresh]
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/shared/NewsRssClient.php';

$usage = 'php scripts/search.php --query "ЛСР делистинг" [--source interfax,tass] [--from YYYY-MM-DD] [--till YYYY-MM-DD] [--limit 30] [--refresh]';
[$pos, $opt] = NewsRssClient::argv($argv, ['refresh']);
if ($pos !== []) {
    NewsRssClient::fail('search.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$query = trim(NewsRssClient::requireOpt($opt, 'query', $usage));
if ($query === '') {
    NewsRssClient::fail('--query: пустая строка', ['usage' => $usage]);
}
$sources = NewsRssClient::sources($opt);
$from = NewsRssClient::optDate($opt, 'from');
$till = NewsRssClient::optDate($opt, 'till');
if ($from !== null && $till !== null && $from > $till) {
    NewsRssClient::fail("--from ({$from}) позже --till ({$till})");
}
$limit = NewsRssClient::optInt($opt, 'limit', 1, 30, 500);
$refresh = NewsRssClient::optFlag($opt, 'refresh');

$fetch = null;
$errors = [];
if ($refresh) {
    $pdo = NewsRssClient::connect();
    $results = [];
    foreach ($sources as $s) {
        try {
            $results[] = NewsRssClient::fetchSource($pdo, $s);
        } catch (RuntimeException $e) {
            $errors[] = ['source' => $s, 'error' => $e->getMessage()];
        }
    }
    $fetch = ['fetched' => array_sum(array_column($results, 'fetched')), 'inserted' => array_sum(array_column($results, 'inserted')), 'errors' => $errors];
} else {
    try {
        $pdo = NewsRssClient::connectReadonly();
    } catch (RuntimeException $e) {
        NewsRssClient::fail($e->getMessage(), ['usage' => $usage, 'hint' => 'php <skill-dir>/scripts/search.php --query … --refresh']);
    }
}

$all = NewsRssClient::search($pdo, $query, $sources, $from, $till);
$rows = array_slice($all, 0, $limit);
$allState = NewsRssClient::cacheState($pdo);
$state = array_intersect_key($allState, array_flip($sources));
$latest = null;
foreach ($state as $s) {
    if (($s['last_fetched_at'] ?? null) !== null && ($latest === null || $s['last_fetched_at'] > $latest)) {
        $latest = $s['last_fetched_at'];
    }
}
$stale = $latest === null || (time() - strtotime($latest)) > NewsRssClient::STALE_MIN * 60;
NewsRssClient::emit(NewsRssClient::envelope('search') + [
    'query' => $query,
    'filters' => ['sources' => $sources, 'from' => $from, 'till' => $till],
    'refreshed' => $fetch,
    'cache' => ['latest_fetched_at' => $latest, 'stale' => $stale, 'stale_after_min' => NewsRssClient::STALE_MIN, 'sources' => $state],
    'total' => count($all),
    'count' => count($rows),
    'results' => array_map(static fn(array $r): array => array_intersect_key($r, array_flip(['source', 'source_name', 'title', 'link', 'description', 'category', 'published_at', 'date', 'relevance'])), $rows),
], $refresh && $errors !== [] && count($rows) === 0 ? 1 : 0);
