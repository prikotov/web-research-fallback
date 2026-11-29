---
name: web-research-fallback
description: "Доступ к сайтам, которые не открываются — диагностика ошибки, повтор через прокси, варианты URL, Wayback Machine, поиск через lite.duckduckgo. Применяй в любом проекте, когда страница не грузится (timeout, 000, 403, 502, 429, JS-challenge) и нужно проверить источник, а не сдаваться."
license: MIT
package: https://github.com/prikotov/web-research-fallback
version: 0.1.0
updated: 2026-11-29 08:31 UTC
hash: 3273ba01afae0739b9cb29f1f97c3c97a88e19554600296e5ef97966398a79ab
---

# Web Research Fallback

Нужные веб-источники часто недоступны: блокировки, фильтры, JS-challenge,
недоверенные сертификаты. Сдаться после первой ошибки значит потерять ценный
источник. Навык даёт способ получить содержимое и сообщить, каким способом оно получено.

Скрипты навыка — примитивы: прячут секреты (пароль прокси, ключи API) и рутину
(ретранслятор, stealth-настройки браузера, разбор субтитров). Что и в каком порядке
пробовать — решаешь ты по таблице диагнозов: ты знаешь curl, браузеры и yt-dlp
лучше любого скрипта-обёртки.

## Когда использовать

Сайт не отвечает при попытке его открыть: connect/read timeout, HTTP 000/403/502/429,
JS-challenge («Just a moment», «Client Challenge»). Не делай вывод «источник
недоступен» после первой попытки — пробуй другие способы доступа по таблице ниже.

Адрес источника неизвестен — сначала найди кандидатов (`search.php`), затем открывай.

Адрес видеохостинга (youtube.com, rutube.ru, vimeo.com…) — не страница: ролик получай
сам через `yt-dlp` (раздел «Видео»).

Навык не нужен, когда страница открылась обычным запросом.

Граница: навык **получает** тело источника (файл в `/tmp`), но не разбирает его. Извлечение
текста статьи, метаданных, тезисов — задача навыка разбора (в этом проекте — `knowledge-extraction`):
передай ему полученный файл.

## Как использовать

`<skill-dir>` — каталог этого SKILL.md, подставь его в команду.

Каждый примитив печатает JSON в stdout, тела сохраняет в `/tmp/wrf_*`, ошибки ввода
пишет в `error` и stderr. Код выхода 0 — успех, 1 — отказ.

**Шаг 1: профиль curl (прокси и заголовки браузера, без пароля в командной строке)**

```bash
php <skill-dir>/scripts/tool-conf.php --tool curl
```

Результат шага: JSON `{ok, tool, path, proxy, error}`. `path` — файл с правами 0600:
адрес прокси (если настроен), User-Agent и заголовки браузера. Сам секрет агенту не нужен:
читает его только curl через `--config`. `proxy: false` — прокси не настроен: работай
напрямую или попроси у пользователя конфиг `.web-research-fallback.config.json` (README,
«Конфиг и секреты»). После работы: `rm <path>`.

**Шаг 2: страница через curl.** `<path>` — значение `path` из ответа шага 1.

```bash
# напрямую (пустой --proxy отменяет прокси из профиля)
curl --config <path> --proxy "" -sS -L -m 20 -o /tmp/page.html -w '%{http_code} %{size_download} %{url_effective}\n' "URL"

# через прокси (адрес прокси — в профиле)
curl --config <path> -sS -L -m 20 -o /tmp/page.html -w '%{http_code} %{size_download} %{url_effective}\n' "URL"
```

Результат шага: код HTTP, размер и итоговый адрес — в stdout, тело — в файле.
Диагноз — по коду и телу; он определяет следующий шаг:

| Ответ | Диагноз | Что делать |
|-------|---------|------------|
| `000` (curl: Could not resolve / connect timed out / Operation timed out) | маршрут заблокирован | через прокси; прокси тоже `000` → http-вариант того же адреса (SNI/DPI-блок лечит открытый http) → Шаг 5 |
| curl: SSL certificate problem (errno 60/35/77) | сертификату не доверяем — российские сайты на сертификатах НУЦ Минцифры | http-вариант адреса; прокси не помогает (доверие локальное). Пользователю — установить сертификат с официальной страницы https://www.gosuslugi.ru/crt |
| `403` | WAF: по UA, адресу или отпечатку TLS | напрямую с профилем (уже есть) → через прокси → Шаг 3 |
| `429` | лимит по IP или бот-фильтр | через прокси → Шаг 3 → Шаг 5 |
| `200`, в теле маркеры JS-заглушки | нужен браузер | Шаг 3 |
| `200`, тело пустое или `< 5 КБ` с `<div id="root"` / `id="app"` | JS-оболочка | Шаг 3 |

Успех — это содержимое (заголовок, текст), а не код `200`: SPA отдаёт curl'у оболочку и для
существующей статьи, и для несуществующей. Доверяй только DOM из браузера; `200` с оболочкой
в сумме 80 КБ может оказаться страницей 404 (проверено 29.11 на Medium).
| `401` | бот-фильтр или закрытый раздел | браузеры не помогают → Шаг 5 |
| `404`, `410`, `5xx` | удалено или сломано | Шаг 5 |
| `200` с телом | готово | разбирать файл |

Маркеры заглушки: `grep -i -m1 -E "just a moment|client challenge|checking your browser|enable javascript|js-challenge-loader|servicepipe" /tmp/page.html`.

Правила экономии попыток: curl-варианты (другие заголовки, смена схемы) при JS-заглушке
бесполезны — curl не исполняет JS; браузер напрямую — только если прямой маршрут дошёл до
сайта; браузер через прокси — только если прокси живой.

**Шаг 3: браузер**

```bash
# headless Chrome (--dump-dom): быстро, берёт большинство JS-challenge
php <skill-dir>/scripts/chrome.php "URL" --out /tmp/page.html

# через прокси из конфига (пароль остаётся внутри: Chrome получает только 127.0.0.1)
php <skill-dir>/scripts/chrome.php "URL" --proxy --out /tmp/page.html

# Playwright: движки chrome → chromium → firefox → webkit, без --enable-automation
php <skill-dir>/scripts/render.php "URL" --proxy --out /tmp/page.html
```

| Опция | Описание | Значения | По умолчанию |
|-------|----------|----------|--------------|
| `URL` | Позиционный, обязательный | адрес страницы | — |
| `--out` | Куда сохранить DOM | путь к файлу | `/tmp/wrf_chrome_<hash>.html`, `/tmp/wrf_render_<hash>.html` |
| `--timeout` | Секунд | целое ≥ 1 | 20 |
| `--proxy` | Через прокси из конфига проекта | флаг | напрямую |
| `--engines` | Только для `render.php` | `chrome,chromium,firefox,webkit` | все по порядку |

Результат шага: `chrome.php` → `{ok, out, bytes, via, note, elapsed}`, `render.php` →
`{ok, out, bytes, engine, note, elapsed}`. `note`: `challenge` / `js-shell` / `empty body` —
браузер получил заглушку (DOM сохранён в `out` — посмотри); `no chrome binary`,
`playwright not available` — инструмента нет в окружении (установку решает пользователь);
`relay not started` — ретранслятор для прокси не запустился.

```bash
# TASS: curl получает JS-оболочку, Chrome — полный DOM
php <skill-dir>/scripts/chrome.php "https://tass.ru/ekonomika/27998251" --out /tmp/tass.html

# Finam: 403 и challenge для curl, Chrome проходит
php <skill-dir>/scripts/chrome.php "https://www.finam.ru/publications/item/dolya-fizlits-v-birzhevykh-torgakh-aktsiyami-v-oktyabre-sostavila-69-20251110-2119/"

# Сайт, заблокированный из РФ (прямой маршрут — таймаут): curl и браузер — только через прокси
php <skill-dir>/scripts/chrome.php "https://www.bbc.com/news" --proxy
```

Порядок браузеров: `chrome.php` → `chrome.php --proxy` → `render.php` → `render.php --proxy`.
После неудачи инструмента сначала сменить IP тем же инструментом, затем менять инструмент.
`--proxy` для https-прокси в Playwright поддерживают только движки chrome и chromium.

**Шаг 4: reader-сервис (рендер с чужого IP, markdown)**

```bash
php <skill-dir>/scripts/tool-conf.php --tool jina
curl --config <path> -sS -m 45 -o /tmp/page.json "https://r.jina.ai/URL"
rm <path>
```

Результат шага: JSON, текст статьи — в `data.content`. Из РФ работает только через прокси.
Содержимое за JS-challenge не додумывать: нет тела — нет факта.

**Шаг 5: архив Wayback**

```bash
curl -sS -m 20 "https://archive.org/wayback/available?url=<адрес, urlencoded>"
```

Результат шага: JSON; снапшот — `archived_snapshots.closest.url`, пусто — снапшота нет.
Снапшот открывай как обычную страницу (Шаг 2, при `429` — через прокси). Wayback — публичный
архив; подписки и авторизацию он не обходит.

**Шаг 6: зафиксировать результат**

Запиши в карточку источника или отчёт проекта: адрес, способ получения (curl напрямую /
через прокси / chrome / render / jina / Wayback-снапшот), итог «проверено (способ, снапшот)»
или «не проверено (диагноз)», дату.

### Видео — сам агент через yt-dlp

Ролик — это данные yt-dlp, а не страница. Действуй по шагам; пароль прокси не выводить.

**Шаг 1: конфиг с прокси.** Адрес прокси с паролем останется в файле, ты получишь только путь.

```bash
php <skill-dir>/scripts/tool-conf.php --tool ytdlp
```

Результат шага: JSON `{ok, tool, path, proxy, error}`; `path` — файл с правами 0600
(yt-dlp: `--proxy URL`). `ok=false` — прокси не настроен: работай без `--config-location`
или спроси пользователя.

**Шаг 2: метаданные и дорожки.**

```bash
yt-dlp --config-location <path> --skip-download --print-json "https://www.youtube.com/watch?v=<id>"
```

Результат шага: JSON с `title`, `uploader`, `upload_date`, `duration`, `language`, `description`,
`subtitles` (ручные дорожки) и `automatic_captions` (автоматические) — язык → список форматов с `url`.
Автопереводы (код вида `ru-en`) не запрашивай: YouTube их блокирует.

**Шаг 3: субтитры.** Сначала оригинал (по нему цитируют; перевод — твоя работа), затем `ru`.

```bash
yt-dlp --config-location <path> --skip-download --write-subs --write-auto-subs --sub-langs "en,ru" -o "/tmp/%(id)s.%(ext)s" "https://www.youtube.com/watch?v=<id>"
```

Результат шага: файлы `/tmp/<id>.<язык>.vtt`. Если `HTTP Error 429` (YouTube требует
browser-impersonation) — возьми `url` дорожки формата `vtt` из JSON шага 2 и скачай сам
(Шаг 2 общей части: `curl --config <path> …`; для youtube.com из РФ — через прокси).

**Шаг 4: текст.**

```bash
php <skill-dir>/scripts/vtt.php /tmp/<id>.en.vtt --out /tmp/<id>.en.txt
```

Результат шага: текст без таймкодов, тегов и повторов; JSON `{ok, files[{file,format,lines}], out, chars}`.
Страница «Sorry…» вместо субтитров — дорожка заблокирована, возьми другой язык.

**Шаг 5: убрать конфиги.** `rm <path>`.

### Поиск адресов — `search.php`

Адрес источника неизвестен — найди кандидатов (title, url, snippet); какой движок сработал —
в поле `engine`. Движки, ключи и порядок auto — в README.

```bash
php <skill-dir>/scripts/search.php "запрос" [--limit N] [--engine auto|tavily|brave|jina|ddg|bing] [--proxy URL]
```

| Опция | Описание | Значения | По умолчанию |
|-------|----------|----------|--------------|
| `"запрос"` | Позиционный, обязательный: формулировка как для поисковика | строка | — |
| `--limit` | Сколько результатов вернуть | целое ≥ 1 | 10 |
| `--engine` | Движок поиска | `auto`, `tavily`, `brave`, `jina`, `ddg`, `bing` | `auto` |

```bash
php <skill-dir>/scripts/search.php "moex retail investors share 2021"
php <skill-dir>/scripts/search.php "обзор рисков финансовых рынков" --limit 5 --engine ddg
```

Результат шага: JSON `results[]` (`title`, `url`, `snippet`), `engine`, `attempts[]`.
Сниппет — только для выбора URL, информацию из него не брать.

## Результат

Тела — в файлах `/tmp/wrf_*` (HTML из браузеров, текст субтитров), отчёты — JSON в stdout
примитивов. Отказ примитива — `ok: false` и причина в `note`/`error`; тело заглушки
сохраняется, чтобы ты посмотрел, что именно отдал сайт.

## Правила для агента

- Секреты (прокси, ключи API) — только конфиг проекта `.web-research-fallback.config.json`
  в корне проекта или рантайм-env. Не выводить их в stdout, отчёты, заметки; не передавать
  в аргументах командной строки — только через `tool-conf.php`. Конфиги из `/tmp/wrf_*.conf`
  удалять после использования. Никогда `curl -v` с прокси: debug печатает адрес с паролем.
- Не отключать проверку сертификатов (`-k` / VERIFYPEER=false): при TLS-отказе сообщи
  пользователю причину и официальную ссылку установки сертификатов, а не слепое доверие.
- Не обходить платные подписки и авторизацию; Wayback — публичный архив.
- Уважать rate limit: паузы, не долбить 429. Временные файлы — в `/tmp`, не мусорить в проекте.
- Отсутствие доступа ≠ отсутствие содержимого; содержимое за JS-challenge не додумывать.
  Факт — только из тела страницы. Из сниппетов поисковика информацию не брать.
- Выход за границы: все способы мимо — фиксируй «не проверено (диагноз)» и ищи другой
  источник; отказы сети и TLS, отсутствие инструментов (Chrome, node, yt-dlp) —
  настройка машины, решение за пользователем.
