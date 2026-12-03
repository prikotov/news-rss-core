# AGENTS.md — для ИИ-агентов, разрабатывающих этот репозиторий

## Что это за проект

**news-rss-core** — навык для ИИ-агентов: шесть RSS-лент (Интерфакс, ТАСС, РИА,
ПРАЙМ, РБК, Коммерсантъ) в SQLite-кэше с поиском по словам, датам и источникам.

Назначение файлов:

- `SKILL.md` — агенту-пользователю: когда применять, как действовать, что получится.
- `README.md` — человеку: зачем навык нужен, как установить и настроить.
- `AGENTS.md` — агенту-разработчику: архитектура, контракты вывода, правила разработки.
- `CHANGELOG.md` — история улучшений: проблема → решение.
- `references/feeds.md` — ленты, форматы, ловушки, даты проверок.
- `shared/NewsRssClient.php` — источники, HTTP, разбор RSS, кэш, поиск, CLI.

Навык локальный: репозиторий не публикуется на GitHub, поля `package` в SKILL.md
нет. Устанавливается симлинком в `.agents/skills/` проекта-потребителя.

## Архитектура

```
scripts/                 — sources.php, fetch.php, search.php
shared/                  — NewsRssClient.php: HTTP, parseRss, SQLite (items, fetch_log), search, CLI
references/feeds.md      — ленты и ловушки
tests/                   — docs/, shared/client.php (разбор, кэш, поиск, CLI-отказы); run.php
tests/fixtures/*.xml     — живые ленты 2026-12-03 (крупные обрезаны до 12 item'ов)
data/news_rss.sqlite     — кэш навыка (в .gitignore); env NEWS_RSS_CORE_DB подменяет путь
.github/workflows/ci.yml — CI: `php -l` + `php tests/run.php`
```

Контракт вывода: результат — JSON в stdout (`ok: true`, `source: news-rss`,
`operation`, `fetched_at`); ошибки — в stderr и в JSON (`ok: false`, `error`,
`usage`/`hint`); код выхода 0/1. Частичный отказ `fetch` (часть лент упала) —
`ok: true`, `errors[]` заполнен, код 1.

Контракт кэша: `items(source, link UNIQUE, guid, title, description, category,
published_at, date, fetched_at)`; повторная вставка игнорируется. `fetch_log` —
каждая попытка выборки, включая ошибки; `cacheState` читает свежесть из него.

Контракт поиска: SQL отбирает кандидатов по источникам и датам (до 20 000 свежих),
PHP фильтрует по словам (`mb_strtolower`, AND) и сортирует по релевантности.
Срез по `--limit` делает скрипт, чтобы вернуть `total`.

## Правила разработки

- Новая лента — строка в `SOURCES`, фикстура в `tests/fixtures/`, счёт в
  `tests/shared/client.php`, строка в `references/feeds.md` с датой проверки.
- Тесты не ходят в сеть: фикстуры — сырые XML, SQLite — временная база.
- Не менять порядок слов в `--query` семантически: AND, без стемминга. Если нужен
  стемминг — отдельная опция и отдельный тест.
- PHP 8.4+; composer — только когда без него не решить.
- Офлайн-тесты (`php tests/run.php`) и `php -l` должны проходить до коммита.
- После правки SKILL.md пересчитай `hash` (`php <skill-dir>/scripts/hash.php --write`
  в skill-creator) и обнови `version`, `updated` и верхнюю запись CHANGELOG.
