# Web Research Fallback

> Доступ к веб-источникам, к которым затруднен доступ. Для любого проекта и агента.

Это **skill для AI-агентов** (формат SKILL.md): репо подключается в каталог
skills проекта (`.agents/skills` и аналоги), агент читает `SKILL.md` и сам решает,
какими способами открывать источник, вызывая скрипты-примитивы навыка. Человек может
запускать скрипты вручную — см. «Использование». `SKILL.md` — инструкция агента
(когда применять, таблица диагнозов, команды, результат, правила); этот README —
установка, устройство и справочник.

## Манифест

Политики и крупные корпорации ряда стран ограничивают доступ
к информации. Они хотят решать, что
человек должен знать, а что не должен. Однако право искать и получать информацию
закреплено международно и национально:

- **[Статья 19 Всеобщей декларации прав человека (1948)](https://www.un.org/ru/about-us/universal-declaration-of-human-rights)** — свобода искать,
  получать и распространять информацию и идеи любыми средствами и независимо
  от государственных границ. Декларация Генассамблеи ООН (резолюция 217 A (III)).
- **[Статья 19 Международного пакта о гражданских и политических правах (1966)](https://undocs.org/ru/A/RES/2200A(XXI))** —
  то же право в договорной форме. СССР подписал в 1968, ратифицировал 16.10.1973;
  Россия участвует (175 государств-участников).
- **[Статья 29 Конституции РФ, часть 4](http://www.kremlin.ru/acts/constitution)** — каждый имеет право свободно искать,
  получать, передавать, производить и распространять информацию любым
  законным способом.

Этот скилл помогает пользоваться этим правом: перебирает способы доступа
к открытым источникам — публичные архивы, зеркала — и фиксирует,
откуда и каким путём получена информация. Платные подписки и авторизацию
он не обходит: свобода информации не отменяет чужих прав.

## Зачем это нужно

Миссия — сделать информацию доступной, свободной от ограничений: сегментация
интернета, блокировки и фильтры не должны лишать агента и человека проверяемых
фактов.

Этот навык проверяет источники, которые не открываются с первой попытки,
и ищет материалы, когда адрес неизвестен.

- **Открывает то, что не открывается** — таймауты, 403/429, JS-challenge, гео-блоки:
  агент ведёт перебор способов по таблице диагнозов — curl напрямую и через прокси,
  headless-браузеры напрямую и через прокси, reader-сервис, архив Wayback
- **Работает из России** — исходящие блокировки, фильтры по IP и UA, сертификаты НУЦ
  Минцифры учтены в таблице диагнозов
- **Прячет секреты** — пароль прокси и ключи API не попадают в командную строку
  и вывод: скрипты читают конфиг проекта сами
- **Подтверждает факты первоисточником** — тело страницы плюс способ и дата проверки;
  сниппеты поисковика — только для выбора URL
- **Ищет источники по теме** — когда адрес неизвестен: Tavily/Brave/Jina (API-ключи),
  lite.duckduckgo и Bing (ru-RU) выдают кандидатов
- **Помогает с видео** — рецепт для yt-dlp и примитивы: конфиг прокси без вывода пароля,
  субтитры → текст

Почему инструкция, а не один «умный» скрипт: агент знает curl, браузеры и yt-dlp
лучше обёртки, а тонкостей у каждого инструмента больше, чем поддержится в скрипте.
Скрипты остаются там, где нужно спрятать секрет или рутину.

## Что вы получите

| Файл | Что делает |
|------|------------|
| `SKILL.md` | Инструкция агенту: когда применять, таблица диагнозов «ответ сайта → следующий шаг», команды, результат, правила |
| `scripts/tool-conf.php` | Конфиг для curl / yt-dlp / jina / tavily: пароль прокси и ключи — в файле 0600, наружу только путь |
| `scripts/chrome.php` | Headless Chrome `--dump-dom`; с `--proxy` — через локальный ретранслятор (Chrome не берёт пароль прокси) |
| `scripts/render.php` | Playwright: движки chrome → chromium → firefox → webkit, stealth-настройки, авторизация прокси силами Playwright |
| `scripts/relay.php` | Служебный: локальный ретранслятор прокси без авторизации (запускает chrome.php) |
| `scripts/playwright-render.cjs` | Служебный: рендер через Playwright (запускает render.php) |
| `scripts/vtt.php` | Субтитры WebVTT/json3 → текст без таймкодов и повторов |
| `scripts/search.php` | Поиск источников: Tavily/Brave/Jina/lite.duckduckgo/Bing → JSON кандидатов |
| `tests/` | Офлайн-тесты зеркально исходникам: `php tests/run.php` |

## Зависимости

PHP 8.4+ с расширениями `curl` и `mbstring`. Без composer-зависимостей и без внешних
skills: общая библиотека `shared/WrfClient.php` лежит внутри репо. Опционально:

- google-chrome/chromium — для `chrome.php` (JS-challenge сайты);
- php-pcntl — для `--proxy` в `chrome.php` (ретранслятор);
- node с модулем `playwright` — для `render.php`; системный Google Chrome используется
  без загрузки браузеров Playwright;
- `yt-dlp` — для видео (зовёт агент по рецепту из SKILL.md).

## Установка

Навык совместим с различными ИИ-агентами. Примеры ниже — для каталога
`.agents/skills`; для других инструментов смотрите их документацию по установке skills.

```bash
# Клон в каталог skills проекта
git clone https://github.com/prikotov/web-research-fallback.git .agents/skills/web-research-fallback

# Или симлинк на существующий клон (в любом проекте)
ln -s /path/to/web-research-fallback .agents/skills/web-research-fallback

# Общий каталог скиллов нескольких проектов
ln -s /path/to/web-research-fallback /path/to/shared/skills/web-research-fallback
```

## Использование

Команды ниже — от каталога с SKILL.md; агент подставляет `<skill-dir>`. Полный порядок
действий — в SKILL.md, здесь — устройство каждого примитива.

### tool-conf.php — конфиг для curl, yt-dlp, jina, tavily

```bash
# 1) профиль браузера + прокси из конфига проекта; в ответе — только путь к файлу 0600
php scripts/tool-conf.php --tool curl          # → {"ok":true,"path":"/tmp/wrf_curl_xxx.conf","proxy":true}

# 2) путь подставляется в curl: пароль прокси читает curl из файла, агент его не видит
curl --config /tmp/wrf_curl_xxx.conf -sS -L -m 20 -o /tmp/page.html -w '%{http_code} %{size_download}\n' "https://example.com/"

# 3) удалить файл
rm /tmp/wrf_curl_xxx.conf
```

| `--tool` | Содержимое файла | Требует |
|----------|------------------|---------|
| `curl` | `proxy = "…"` (если настроен), `user-agent`, `header = …` браузера, `connect-timeout` | — |
| `curl-plain` | только `proxy` | прокси |
| `ytdlp` | `--proxy …` | прокси |
| `jina` | профиль `curl` + `Accept: application/json` (+ `Authorization: Bearer` при ключе `jina_api_key`) | — |
| `tavily` | `proxy` + `Authorization: Bearer <tavily_api_key>` + `Content-Type: application/json` | ключ |

Результат: JSON `{ok, tool, path, proxy, error}`. Файл удаляет вызвавший после работы.
Опции: `--proxy URL` — поверх env и конфига.

### chrome.php — headless Chrome

```bash
php scripts/chrome.php "https://tass.ru/ekonomika/27998251" --out /tmp/tass.html
php scripts/chrome.php "https://www.finam.ru/..." --proxy
```

Результат: JSON `{ok, out, bytes, via, note, elapsed}`. `via`: `direct` / `relay`;
`note`: `challenge`, `js-shell`, `empty body` (DOM заглушки сохранён в `out`), `no chrome
binary`, `chrome exit N`, `relay not started`. `--proxy` — через прокси из конфига: Chrome
получает только `http://127.0.0.1:<порт>` ретранслятора. Опции: `--out FILE`, `--timeout N`
(секунд, по умолчанию 20), `--proxy`.

### render.php — Playwright

```bash
php scripts/render.php "https://example.com/" --proxy --out /tmp/page.html
```

Результат: JSON `{ok, out, bytes, engine, note, elapsed}`. Опции: `--out FILE`,
`--timeout N`, `--proxy`, `--engines chrome,chromium,firefox,webkit`. Движки по порядку:
системный Google Chrome (`channel: 'chrome'`, без загрузки браузеров) → chromium → firefox →
webkit; https-прокси поддерживают только chrome и chromium. Прокси с учётными данными
передаётся в node через env; ошибки маскируются. Где ищется модуль playwright — раздел «Конфиг и секреты».

### vtt.php — субтитры → текст

```bash
php scripts/vtt.php /tmp/dQw4w9WgXcQ.en.vtt --out /tmp/dQw4w9WgXcQ.en.txt
```

Результат: JSON `{ok, files[{file,format,lines}], out, chars}`; текст — в файле
(`--out -` — прямо в stdout). Понимает WebVTT и json3, в том числе DOM-обёртку `<pre>…</pre>`,
которую возвращает браузер для текстового адреса.

### search.php — поиск источников

```bash
php scripts/search.php "moex retail investors share 2021"
php scripts/search.php "обзор рисков финансовых рынков" --limit 5 --engine ddg
```

Движки без ключей в конфиге пропускаются; jina без прокси тоже (451 из РФ).
google/yandex/mail.ru не используем: enablejs, captcha и оболочка авторизации
(проверено 2026-11-25, таблицы — `references/methods.md`).

| Опция | Описание | По умолчанию |
|-------|----------|--------------|
| `"запрос"` | Позиционный, обязательный | — |
| `--limit` | Сколько результатов вернуть | 10 |
| `--engine` | Движок: auto (tavily → brave → jina → ddg → bing), tavily, brave, jina, ddg, bing | auto |
| `--proxy` | Прокси явно, поверх env и конфига | из env/конфига |

Результат: JSON `results[]` (`title`, `url`, `snippet`), `engine`, `method`, `status`, `note`,
`attempts[]`, `config`, `error`. Сниппеты — только для выбора URL.
Порядок и повадки движков — `references/methods.md`.

### Через агента

После установки skill агент узнаёт о нём из каталога skills и применяет, когда получает
подходящий запрос. Примеры запросов:

```
Я хочу понять по объемам кто торгует на московской бирже - основные торги к которым у меня есть доступ. Можешь найти информацию?
```

```
Ссылка https://tass.ru/ekonomika/27998251 отдаёт JS-заглушку на curl. Получи текст статьи и укажи, каким способом удалось открыть.
```

Что делает агент по такому запросу: получает профиль curl через `tool-conf.php`, смотрит
ответ по таблице диагнозов из SKILL.md, зовёт `chrome.php` / `render.php` / reader-сервис /
Wayback — и фиксирует способ и дату в карточке источника.

## Конфиг и секреты

> ⚠️ Конфиг с секретами — `.web-research-fallback.config.json` в **корне проекта,
> где используется навык**. Файл в `.gitignore` проекта, права 600; никогда
> не коммитить. Секреты не выводить в stdout, логи и отчёты.

```bash
cd /path/to/project          # проект, к которому подключён навык
cp /path/to/web-research-fallback/.web-research-fallback.config.example.json .web-research-fallback.config.json
chmod 600 .web-research-fallback.config.json
```

Параметры:

- `proxy` — URL прокси (http, https, socks5; с паролем или без). Порядок разрешения:
  `--proxy` → env `WEB_RESEARCH_FALLBACK_PROXY` → конфиг.
- `brave_api_key` — ключ Brave Search API; без него движок brave пропускается.
- `tavily_api_key` — ключ Tavily; без него движок tavily пропускается.
- `jina_api_key` — ключ Jina; без него поиск jina пропускается, reader работает без ключа.

Где скрипт ищет конфиг (первый найденный):

1. env `WEB_RESEARCH_FALLBACK_CONFIG` — явный путь.
2. Каталог запуска и его родители — обычно корень проекта, из которого агент зовёт скрипт.
3. Каталог навыка и его родители — запуск из репозитория навыка или общий конфиг группы проектов.

Конфиг не найден — прокси и ключи недоступны: `tool-conf.php --tool curl` отвечает
`proxy: false`, `--tool ytdlp` — ошибкой `no proxy`.

Модуль playwright: env `WEB_RESEARCH_FALLBACK_PLAYWRIGHT_MODULES` (каталог `node_modules`;
задан — решает он), затем `node_modules/playwright` вверх от каталога запуска и от каталога
навыка, затем кэш npx (`~/.npm/_npx/*/node_modules`).

Правила:

- Конфиг лежит в проекте-потребителе, не в репозитории навыка: иначе секрет войдёт в hash копии.
- Env-файлы проектов (`.env.dev.local`, `.env`…) скилл не читает.
- В коммитах секретов нет и быть не должно.
- При каждом запуске скрипт проверяет, что конфиг закрыт `.gitignore` репозитория,
  где он лежит; не закрыт — запись добавляется в `.gitignore` корня репозитория
  автоматически, в stderr — предупреждение. Вне git-репозитория защита не нужна.
- Конфиги для сторонних инструментов живут в `/tmp/wrf_*.conf` с правами 0600 — удалять
  после использования (`rm`).

## Как устроено

```mermaid
flowchart LR
    A[агент: SKILL.md — таблица диагнозов] -->|curl --config| C[curl]
    A --> T(tool-conf.php: конфиг 0600)
    A --> H(chrome.php)
    A --> R(render.php)
    A --> S(search.php)
    A --> V(vtt.php)
    H --> L(relay.php → прокси с паролем)
    R --> P(playwright-render.cjs → playwright)
    T -.-> C
```

```
shared/WrfClient.php  — библиотека: конфиг/прокси, curl для поиска, chrome, запуск
                        ретранслятора, playwright, разбор выдачи и субтитров,
                        конфиги для сторонних инструментов
shared/WrfRelay.php   — локальный ретранслятор прокси без авторизации (ветки на pcntl)
scripts/tool-conf.php — примитив: конфиг с прокси/ключами для curl, yt-dlp, jina, tavily
scripts/chrome.php    — примитив: headless Chrome, с --proxy — через ретранслятор
scripts/render.php    — примитив: Playwright (вызывает playwright-render.cjs)
scripts/relay.php     — служебный: точка входа ретранслятора (запускает chrome.php)
scripts/playwright-render.cjs — служебный: рендер через Playwright (запускает render.php)
scripts/vtt.php       — примитив: субтитры (WebVTT/json3, DOM-обёртка браузера) → текст
scripts/search.php    — примитив: поиск источников, JSON со списком кандидатов
references/methods.md — справочник: сайты, движки, браузеры и прокси, коды (с датой проверки)
tests/                — тесты зеркально исходникам; fixtures/ — HTTP-роутер, поддельные
                        upstream-прокси (HTTP/TLS/SOCKS5), заглушка модуля playwright
```

Тесты: `php tests/run.php`. Вместо сети — локальный HTTP-сервер фикстур
(`tests/fixtures/router.php`) и поддельные upstream-прокси, вместо браузеров — фейковый
chrome в PATH и заглушка модуля playwright; внешний интернет и настоящие браузеры
не нужны. CI гоняет `php -l` и тесты на каждый push/PR.

### Ретранслятор прокси (chrome.php --proxy)

Браузер → `127.0.0.1:<случайный порт>` (ретранслятор) → прокси с учётными данными.
Ретранслятор (`scripts/relay.php`, механика в `shared/WrfRelay.php`) слушает только
localhost, умеет upstream `http` и `https` (TLS, Basic-авторизация) и `socks5` (логин и
пароль). `chrome.php` запускает его на время одной попытки и останавливает всю группу
процессов (ветки соединений не остаются). Требует расширения php-pcntl.

Безопасность: адрес прокси с паролем ретранслятор получает через env `WRF_RELAY_UPSTREAM`,
а не через аргументы (аргументы видны в списке процессов); в stdout он ничего не печатает,
в stderr — только причины отказов без адреса. Почему Chrome не берёт пароль прокси сам —
`references/methods.md`, «Chrome и прокси».

### Playwright (render.php)

Движки: системный Google Chrome (`channel: 'chrome'`) → chromium → firefox → webkit;
без `--enable-automation`, UA под версию браузера, ожидание решения JS-challenge до 20 с.
Прокси с учётными данными передаётся через env `WRF_PROXY`; https-прокси поддерживают
только chrome и chromium. Авторизацию прокси (ответ на 407) берёт на себя Playwright.

## Российские CA (сертификаты НУЦ Минцифры)

Российские сайты (sberbank.ru, gosuslugi.ru, …) перешли на сертификаты
российского УЦ; дефолтный trust store их не знает → curl errno 60. Это диагноз `tls`
в таблице SKILL.md: прокси не лечит (доверие локальное), остаётся http-вариант адреса;
пользователю — официальная страница установки: **https://www.gosuslugi.ru/crt**
(Госуслуги — портал Минцифры). Установленный в систему корневой сертификат лечит direct.

## Правила

- Не выводить прокси/токены в stdout, логи, файлы, отчёты; никаких `curl -v` с прокси;
  адрес прокси с паролем не передавать в аргументах — только через `tool-conf.php`.
- Не отключать проверку сертификатов (`-k`): при TLS-отказе — сообщить причину
  и официальную ссылку установки.
- Не обходить подписки/авторизацию; Wayback — публичный архив.
- Rate limit уважать; временные файлы — в `/tmp`.
- «Не проверено» фиксировать явно; из сниппетов поисковика информацию не брать —
  они только для выбора URL, факт из тела страницы.
- Скрипты — примитивы (спрятать секрет или рутину); решения «что пробовать» — в SKILL.md
  для агента, не в скрипте.
- Прямые коммиты в `main` запрещены (branch protection): изменения — через ветку и pull request.

Подробнее — [SKILL.md](SKILL.md), повадки сайтов и инструментов — [references/methods.md](references/methods.md).

## Лицензия

MIT

---

> Постановка задач, архитектура, ревью — [Dmitry Prikotov](https://prikotov.pro/), реализация — Qwen4-Max в [pi](https://www.npmjs.com/package/@earendil-works/pi-coding-agent)
