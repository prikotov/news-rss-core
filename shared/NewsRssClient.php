<?php
/**
 * Общий клиент news-rss-core: источники RSS, HTTP, разбор RSS 2.0, SQLite-кэш,
 * поиск, CLI-помощники. PHP 8.4+, ext-curl, pdo_sqlite, ext-mbstring, ext-simplexml. Без composer.
 *
 * Кэш — SQLite в data/ навыка: items по guid/link, уникальность по источнику и link.
 */
declare(strict_types=1);

final class NewsRssClient
{
    public const UA = 'Mozilla/5.0 (research; news-rss-core)';
    public const DB_DEFAULT = __DIR__ . '/../data/news_rss.sqlite';
    /** Свежесть кэша: старше — поиск предупреждает, что ленты устарели. */
    public const STALE_MIN = 60;
    /** Вежливый обход: пауза между лентами. */
    public const PAUSE_US = 300000;

    /** Источники: id → [название, URL, что сильно]. */
    public const SOURCES = [
        'interfax' => ['Интерфакс', 'https://www.interfax.ru/rss.asp', 'финансы, назначения, облигации; много рыночных сводок'],
        'tass' => ['ТАСС', 'https://tass.ru/rss/v2.xml', 'прямые новости, широкий охват'],
        'ria' => ['РИА Новости', 'https://ria.ru/export/rss2/archive/index.xml', 'краткие новости, широкий охват'],
        'prime' => ['ПРАЙМ', 'https://1prime.ru/export/rss2/archive/index.xml', 'макроэкономика, рыночные сводки'],
        'rbc' => ['РБК', 'https://rssexport.rbc.ru/rbcnews/news/30/full.rss', 'финансы, бизнес'],
        'kommersant' => ['Коммерсантъ', 'https://www.kommersant.ru/RSS/news.xml', 'отраслевая аналитика, вся лента дня'],
    ];

    public static function timeout(): int
    {
        $v = getenv('NEWS_RSS_CORE_TIMEOUT');
        return is_string($v) && preg_match('~^\d+$~', $v) === 1 ? (int)$v : 30;
    }

    /** База: env NEWS_RSS_CORE_DB (тесты) → data/ навыка. */
    public static function dbPath(): string
    {
        $v = getenv('NEWS_RSS_CORE_DB');
        return is_string($v) && $v !== '' ? $v : self::DB_DEFAULT;
    }

    public static function baseUrl(string $source): string
    {
        $v = getenv('NEWS_RSS_CORE_BASE_URL');
        return rtrim(is_string($v) && $v !== '' ? $v : self::SOURCES[$source][1], '/');
    }

    public static function nowUtc(): string
    {
        // 'U' внутри формата date() — epoch-секунды; поэтому суффикс конкатенируем.
        return gmdate('Y-m-d H:i:s') . ' UTC';
    }

    // ------------------------------------------------------------------
    // HTTP
    // ------------------------------------------------------------------

    /** GET через curl → ['status', 'body']. */
    public static function http(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::timeout(),
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => self::UA,
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        unset($ch);
        return ['body' => is_string($body) ? $body : $err, 'status' => $status];
    }

    // ------------------------------------------------------------------
    // Разбор RSS (чистые функции)
    // ------------------------------------------------------------------

    /**
     * RSS 2.0 → item'ы. SimpleXML с подавлением предупреждений: ленты содержат
     * entity и CDATA. Поля: title, link, guid, description, category, published_at (UTC), date.
     */
    public static function parseRss(string $xml): array
    {
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NOCDATA | LIBXML_NOENT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($doc === false || !isset($doc->channel)) {
            throw new RuntimeException('RSS: не удалось разобрать ленту (нет channel или XML битый)');
        }
        $out = [];
        foreach ($doc->channel->item as $item) {
            $title = self::text((string)($item->title ?? ''));
            $link = trim((string)($item->link ?? ''));
            $guid = trim((string)($item->guid ?? ''));
            if ($link === '' && $guid === '') {
                continue;
            }
            $ts = self::parseDate((string)($item->pubDate ?? ''));
            $out[] = [
                'title' => $title,
                'link' => $link !== '' ? $link : $guid,
                'guid' => $guid,
                'description' => self::text((string)($item->description ?? '')),
                'category' => self::text((string)($item->category ?? '')),
                'published_at' => $ts !== null ? gmdate('Y-m-d H:i:s', $ts) . 'Z' : null,
                'date' => $ts !== null ? gmdate('Y-m-d', $ts) : null,
            ];
        }
        return $out;
    }

    /** RFC 822 (Thu, 03 Dec 2026 17:46:00 +0300) → timestamp UTC; иначе null. */
    public static function parseDate(string $s): ?int
    {
        $s = trim($s);
        if ($s === '') {
            return null;
        }
        $ts = strtotime($s);
        return $ts === false ? null : $ts;
    }

    /** Текст: entity → символы, пробелы схлопнуты, обрезан. */
    public static function text(string $s): string
    {
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = preg_replace('~\s+~u', ' ', $s) ?? $s;
        return trim($s);
    }

    // ------------------------------------------------------------------
    // Кэш
    // ------------------------------------------------------------------

    public const SCHEMA = <<<'SQL'
CREATE TABLE IF NOT EXISTS items(
  id INTEGER PRIMARY KEY,
  source TEXT NOT NULL,
  link TEXT NOT NULL,
  guid TEXT,
  title TEXT NOT NULL,
  description TEXT,
  category TEXT,
  published_at TEXT,
  date TEXT,
  fetched_at TEXT NOT NULL,
  UNIQUE(source, link));
CREATE INDEX IF NOT EXISTS idx_items_date ON items(date);
CREATE INDEX IF NOT EXISTS idx_items_source ON items(source);
CREATE TABLE IF NOT EXISTS fetch_log(
  id INTEGER PRIMARY KEY, source TEXT, ts TEXT, status INTEGER, items INTEGER, note TEXT);
SQL;

    public static function connect(?string $db = null): PDO
    {
        $path = $db ?? self::dbPath();
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException('не удалось создать каталог кэша: ' . $dir);
        }
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode=WAL');
        $pdo->exec(self::SCHEMA);
        return $pdo;
    }

    /** Соединение только для чтения; база должна существовать. */
    public static function connectReadonly(?string $db = null): PDO
    {
        $path = $db ?? self::dbPath();
        if (!is_file($path)) {
            throw new RuntimeException('кэш пуст: сначала php <skill-dir>/scripts/fetch.php');
        }
        $pdo = new PDO('sqlite:file:' . $path . '?mode=ro');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    /** Вставка item'ов: новые добавляются, существующие не дублируются. Возвращает [inserted, skipped]. */
    public static function store(PDO $pdo, string $source, array $items, string $fetchedAt): array
    {
        $ins = $pdo->prepare('INSERT OR IGNORE INTO items(source, link, guid, title, description, category, published_at, date, fetched_at) VALUES(?,?,?,?,?,?,?,?,?)');
        $inserted = 0;
        foreach ($items as $it) {
            $ins->execute([$source, $it['link'], $it['guid'] ?: null, $it['title'], $it['description'] ?: null, $it['category'] ?: null, $it['published_at'], $it['date'], $fetchedAt]);
            $inserted += $ins->rowCount();
        }
        return [$inserted, count($items) - $inserted];
    }

    public static function logFetch(PDO $pdo, string $source, int $status, int $items, string $note, string $ts): void
    {
        $pdo->prepare('INSERT INTO fetch_log(source, ts, status, items, note) VALUES(?,?,?,?,?)')->execute([$source, $ts, $status, $items, $note]);
    }

    /** Кэш одной ленты → HTTP, разбор, вставка; пауза после запроса. */
    public static function fetchSource(PDO $pdo, string $source): array
    {
        if (!isset(self::SOURCES[$source])) {
            self::fail("неизвестный источник «{$source}»", ['sources' => array_keys(self::SOURCES)]);
        }
        $url = self::baseUrl($source);
        $ts = self::nowUtc();
        $r = self::http($url);
        usleep(self::PAUSE_US);
        if ($r['status'] !== 200) {
            self::logFetch($pdo, $source, $r['status'], 0, 'HTTP ' . $r['status'], $ts);
            throw new RuntimeException("{$source}: HTTP {$r['status']} — {$url}");
        }
        try {
            $items = self::parseRss($r['body']);
        } catch (RuntimeException $e) {
            self::logFetch($pdo, $source, $r['status'], 0, $e->getMessage(), $ts);
            throw new RuntimeException("{$source}: {$e->getMessage()}");
        }
        [$inserted, $skipped] = self::store($pdo, $source, $items, $ts);
        self::logFetch($pdo, $source, 200, count($items), "inserted {$inserted}", $ts);
        return ['source' => $source, 'url' => $url, 'fetched' => count($items), 'inserted' => $inserted, 'skipped' => $skipped, 'fetched_at' => $ts];
    }

    /** Состояние кэша по источникам: item'ов и последняя попытка выборки (fetch_log). */
    public static function cacheState(PDO $pdo): array
    {
        $state = [];
        $n = $pdo->prepare('SELECT COUNT(*) FROM items WHERE source = ?');
        $last = $pdo->prepare('SELECT MAX(ts) FROM fetch_log WHERE source = ?');
        foreach (array_keys(self::SOURCES) as $s) {
            $n->execute([$s]);
            $last->execute([$s]);
            $state[$s] = ['items' => (int)$n->fetchColumn(), 'last_fetched_at' => $last->fetchColumn() ?: null];
        }
        return $state;
    }

    // ------------------------------------------------------------------
    // Поиск (чистая функция поверх PDO — тестируется на временной базе)
    // ------------------------------------------------------------------

    /**
     * Поиск по title/description. SQLite без ICU сравнивает LIKE регистрозависимо
     * для кириллицы, поэтому слова проверяются в PHP через mb_strtolower: слова через
     * пробел — все должны входить (AND). Фильтры SQL: источники, диапазон дат.
     * Кандидаты — до $scan последних по дате. Сортировка: релевантность, затем свежесть.
     * Возвращает все совпадения; срез по --limit делает скрипт (total до среза).
     */
    public static function search(PDO $pdo, string $query, array $sources, ?string $from, ?string $till, int $scan = 20000): array
    {
        $words = self::words($query);
        if ($words === []) {
            return [];
        }
        $sql = 'SELECT id, source, link, title, description, category, published_at, date FROM items WHERE 1=1';
        $args = [];
        if ($sources !== []) {
            $sql .= ' AND source IN (' . implode(',', array_fill(0, count($sources), '?')) . ')';
            foreach ($sources as $s) {
                $args[] = $s;
            }
        }
        if ($from !== null) {
            $sql .= ' AND date >= ?';
            $args[] = $from;
        }
        if ($till !== null) {
            $sql .= ' AND date <= ?';
            $args[] = $till;
        }
        $sql .= ' ORDER BY published_at DESC LIMIT ' . max(1, $scan);
        $st = $pdo->prepare($sql);
        $st->execute($args);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $t = mb_strtolower((string)($r['title'] ?? ''), 'UTF-8');
            $d = mb_strtolower((string)($r['description'] ?? ''), 'UTF-8');
            $score = 0;
            foreach ($words as $w) {
                if (str_contains($t, $w)) {
                    $score += 2;
                } elseif (str_contains($d, $w)) {
                    $score += 1;
                } else {
                    continue 2;
                }
            }
            $r['source_name'] = self::SOURCES[$r['source']][0] ?? $r['source'];
            $r['relevance'] = $score;
            $rows[] = $r;
        }
        usort($rows, static fn(array $a, array $b): int => [$b['relevance'], $b['published_at'] ?? ''] <=> [$a['relevance'], $a['published_at'] ?? '']);
        return $rows; // срез по --limit делает скрипт: нужен total до среза
    }

    /** Запрос → слова в нижнем регистре, без пустых. */
    public static function words(string $query): array
    {
        $ws = preg_split('~\s+~u', mb_strtolower(trim($query), 'UTF-8')) ?: [];
        return array_values(array_filter($ws, static fn(string $w): bool => $w !== ''));
    }

    /** Релевантность: слово в заголовке — 2, в описании — 1. */
    public static function relevance(array $row, array $words): int
    {
        $t = mb_strtolower((string)($row['title'] ?? ''), 'UTF-8');
        $d = mb_strtolower((string)($row['description'] ?? ''), 'UTF-8');
        $score = 0;
        foreach ($words as $w) {
            $score += str_contains($t, $w) ? 2 : (str_contains($d, $w) ? 1 : 0);
        }
        return $score;
    }

    public static function escapeLike(string $s): string
    {
        return str_replace(['%', '_', '\\'], ['\\%', '\\_', '\\\\'], $s);
    }

    // ------------------------------------------------------------------
    // CLI
    // ------------------------------------------------------------------

    public static function argv(array $argv, array $flags = []): array
    {
        $opt = [];
        $pos = [];
        $n = count($argv);
        for ($i = 1; $i < $n; $i++) {
            $a = $argv[$i];
            if (str_starts_with($a, '--')) {
                $k = substr($a, 2);
                if (in_array($k, $flags, true)) {
                    $opt[$k] = true;
                    continue;
                }
                if (str_contains($k, '=')) {
                    [$k, $v] = explode('=', $k, 2);
                    $opt[$k] = isset($opt[$k]) && is_array($opt[$k]) ? [...$opt[$k], $v] : $v;
                    continue;
                }
                $next = $argv[$i + 1] ?? '';
                $next = str_starts_with((string)$next, '--') ? '' : $next;
                if ($next !== '') {
                    $i++;
                    $opt[$k] = isset($opt[$k]) && is_array($opt[$k]) ? [...$opt[$k], $next] : $next;
                } else {
                    $opt[$k] = $opt[$k] ?? '';
                }
            } else {
                $pos[] = $a;
            }
        }
        return [$pos, $opt];
    }

    /** Опция, заданная несколько раз → список значений. */
    public static function optList(array $opt, string $key): array
    {
        $v = $opt[$key] ?? null;
        if ($v === null || $v === '' || $v === false) {
            return [];
        }
        $list = is_array($v) ? $v : [$v];
        $out = [];
        foreach ($list as $x) {
            foreach (explode(',', (string)$x) as $y) {
                $y = trim((string)$y);
                if ($y !== '') {
                    $out[] = $y;
                }
            }
        }
        return $out;
    }

    public static function optString(array $opt, string $key): ?string
    {
        $v = $opt[$key] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    public static function optFlag(array $opt, string $key): bool
    {
        return ($opt[$key] ?? false) === true;
    }

    public static function optInt(array $opt, string $key, int $min, ?int $default = null, ?int $max = null): ?int
    {
        $v = self::optString($opt, $key);
        if ($v === null) {
            return $default;
        }
        $range = $max === null ? "целое ≥ {$min}" : "целое {$min}…{$max}";
        if (preg_match('~^-?\d+$~', $v) !== 1 || (int)$v < $min || ($max !== null && (int)$v > $max)) {
            self::fail("--{$key}: ожидалось {$range}, получено «{$v}»");
        }
        return (int)$v;
    }

    public static function optDate(array $opt, string $key, ?string $default = null): ?string
    {
        $v = self::optString($opt, $key);
        if ($v === null) {
            return $default;
        }
        $d = DateTime::createFromFormat('!Y-m-d', $v);
        if ($d === false || $d->format('Y-m-d') !== $v) {
            self::fail("--{$key}: ожидалась дата YYYY-MM-DD, получено «{$v}»");
        }
        return $v;
    }

    public static function requireOpt(array $opt, string $key, string $usage): string
    {
        $v = self::optString($opt, $key);
        if ($v === null) {
            self::fail("нужна опция --{$key}", ['usage' => $usage]);
        }
        return $v;
    }

    /** Список источников: опция --source (повторяемая или через запятую); пусто — все. */
    public static function sources(array $opt): array
    {
        $list = self::optList($opt, 'source');
        foreach ($list as $s) {
            if (!isset(self::SOURCES[$s])) {
                self::fail("--source: неизвестный источник «{$s}»", ['sources' => array_keys(self::SOURCES)]);
            }
        }
        return $list === [] ? array_keys(self::SOURCES) : $list;
    }

    public static function emit(array $json, int $exit = 0): never
    {
        echo json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
        exit($exit);
    }

    public static function fail(string $error, array $extra = [], int $exit = 1): never
    {
        fwrite(STDERR, 'error: ' . $error . "\n");
        self::emit(['ok' => false, 'error' => $error] + $extra, $exit);
    }

    public static function envelope(string $operation): array
    {
        return ['ok' => true, 'source' => 'news-rss', 'operation' => $operation, 'fetched_at' => self::nowUtc()];
    }
}
