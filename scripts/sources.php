<?php
/**
 * news-rss-core / sources — шесть RSS-лент: id, название, URL, сильные стороны, состояние кэша.
 *
 * php scripts/sources.php
 * stdout — JSON, ошибки — stderr + JSON, код выхода 0/1.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/shared/NewsRssClient.php';

$usage = 'php scripts/sources.php';
[$pos] = NewsRssClient::argv($argv);
if ($pos !== []) {
    NewsRssClient::fail('sources.php не принимает позиционных аргументов', ['usage' => $usage]);
}
$state = [];
try {
    $state = NewsRssClient::cacheState(NewsRssClient::connectReadonly());
} catch (RuntimeException) {
    $state = null;
}
$sources = [];
foreach (NewsRssClient::SOURCES as $id => [$name, $url, $strength]) {
    $sources[] = ['id' => $id, 'name' => $name, 'url' => $url, 'strength' => $strength, 'cache' => $state[$id] ?? null];
}
NewsRssClient::emit(NewsRssClient::envelope('sources') + ['count' => count($sources), 'cache_exists' => $state !== null, 'sources' => $sources]);
