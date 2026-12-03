<?php
/**
 * news-rss-core / fetch — обновить кэш из лент (все или --source), с паузой между
 * лентами. Повторная загрузка не дублирует item'ы. Один источник упал — остальные
 * сохраняются, итог — код 1 с перечнем.
 *
 * php scripts/fetch.php [--source interfax,tass]
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/shared/NewsRssClient.php';

$usage = 'php scripts/fetch.php [--source interfax,tass]';
[$pos, $opt] = NewsRssClient::argv($argv);
if ($pos !== []) {
    NewsRssClient::fail('fetch.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$list = NewsRssClient::sources($opt);
$pdo = NewsRssClient::connect();
$results = [];
$errors = [];
foreach ($list as $s) {
    try {
        $results[] = NewsRssClient::fetchSource($pdo, $s);
    } catch (RuntimeException $e) {
        $errors[] = ['source' => $s, 'error' => $e->getMessage()];
        fwrite(STDERR, 'warn: ' . $e->getMessage() . "\n");
    }
}
$out = NewsRssClient::envelope('fetch') + [
    'requested' => $list,
    'fetched' => array_sum(array_column($results, 'fetched')),
    'inserted' => array_sum(array_column($results, 'inserted')),
    'results' => $results,
    'errors' => $errors,
    'cache' => NewsRssClient::cacheState($pdo),
];
if ($errors !== [] && $results === []) {
    NewsRssClient::fail('все ленты недоступны', $out);
}
NewsRssClient::emit($out, $errors === [] ? 0 : 1);
