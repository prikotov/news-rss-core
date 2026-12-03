# Ленты: форматы, ограничения, даты проверок

Проверено живьём 2026-12-03.

| id | Издание | URL | item'ов | Особенности |
|----|---------|-----|---------|-------------|
| interfax | Интерфакс | https://www.interfax.ru/rss.asp | 25 | `category` («В России»), description — краткая новость |
| tass | ТАСС | https://tass.ru/rss/v2.xml | 100 | RSS 2.0, UTF-8 |
| ria | РИА Новости | https://ria.ru/export/rss2/archive/index.xml | 100 | именованные поля `rian:priority`, `rian:type` |
| prime | ПРАЙМ | https://1prime.ru/export/rss2/archive/index.xml | 25 | макро и сводки |
| rbc | РБК | https://rssexport.rbc.ru/rbcnews/news/30/full.rss | ~30 | полный текст в description, тяжёлая лента (270 КБ) |
| kommersant | Коммерсантъ | https://www.kommersant.ru/RSS/news.xml | 600+ | вся лента дня, `category` — рубрика |

## Формат

RSS 2.0: `title`, `link`, `guid`, `description` (CDATA, HTML-entity),
`category`, `pubDate` (RFC 822: `Thu, 03 Dec 2026 17:46:00 +0300`). Навык хранит
время в UTC.

## Ловушки

| Факт | Следствие |
|------|-----------|
| SQLite `LIKE`/`LOWER()` без ICU регистрозависимы для кириллицы | Фильтрация слов в PHP (`mb_strtolower`), SQL — только источники и даты |
| `gmdate('Y-m-d H:i:s UTC')`: `U` — epoch-секунды | Суффикс конкатенируется отдельно (регрессия, 2026-12-03) |
| Ленты отдают только последние item'ы | Глубина поиска растёт с кэшем; для истории — навыки сайтов |
| RBC отдаёт ~270 КБ | Пауза 0,3 с между лентами, не запускать `fetch` чаще раза в минуту |
| `pubDate` без timezone даёт неверное время | `parseDate` возвращает null → `published_at` null; item остаётся в кэше |
