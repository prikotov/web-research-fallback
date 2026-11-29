# AGENTS.md — для ИИ-агентов, разрабатывающих этот репозиторий

## Что это за проект

**web-research-fallback** — навык для ИИ-агентов: доступ к веб-источникам, к которым
затруднён доступ (перебор способов: direct → прокси → headless Chrome напрямую и через
ретранслятор → Playwright → reader-сервисы → Wayback), и поиск источников для агентов
(tavily/brave/jina/ddg/bing). PHP 8.4+, ext-curl; опционально pcntl, node + playwright.

Назначение файлов:

- `SKILL.md` — агенту-пользователю: когда применять, как действовать, что получится.
- `README.md` — человеку: зачем навык нужен, как установить и настроить.
- `AGENTS.md` — агенту-разработчику: архитектура, контракты вывода, правила разработки.
- `CHANGELOG.md` — история улучшений: проблема → решение → PR.
- `references/methods.md` — справочник поведения сайтов и способов: только
  переиспользуемое знание с датой проверки; сетевые пробы и тестовые запросы
  владельца туда не пишутся.

Навык устанавливается в рабочие проекты (симлинком или git-клоном). После мержа
в `main` синхронизируй установленные git-клоны (`git pull --ff-only`); симлинки
обновляются сами.

## Архитектура

```
shared/WrfClient.php — общий клиент: конфиг/прокси, fetch, детекторы отказов
                       (challenge/js-shell/empty body/сеть/TLS), диагноз попытки и план браузерных
                       способов, chrome, запуск ретранслятора, playwright, yt-dlp (субтитры → текст),
                       wayback, поисковые движки, reader/extract, разбор выдачи
shared/WrfRelay.php  — локальный ретранслятор прокси без авторизации: upstream http/https
                       (Basic) и socks5 (логин/пароль), ветка на соединение (pcntl)
scripts/fetch.php     — перебор способов доступа к URL; тело в файл, JSON-отчёт
scripts/search.php    — поиск источников; JSON со списком кандидатов
scripts/relay.php     — служебный: точка входа ретранслятора (запускает fetch.php)
scripts/playwright-render.cjs — служебный: рендер URL через Playwright, движки по порядку
references/methods.md — справочник: сайты, движки, браузеры и прокси, коды (с датой проверки)
tests/                — тесты зеркально исходникам: tests/scripts/ (fetch, search, relay,
                       playwright-render), tests/shared/ (wrfclient), tests/docs/ (skill-md,
                       md-hygiene); lib.php — помощники (фейковый chrome и yt-dlp в PATH),
                       run.php — раннер, fixtures/ — HTTP-роутер (отказы: 403, 401, 404, 5xx,
                       challenge, пустое тело), поддельные upstream-прокси (HTTP/TLS/SOCKS5),
                       заглушка модуля playwright, фрагменты выдачи поисковиков
.github/workflows/ci.yml — CI: php -l + php tests/run.php на каждый push/PR
```

**Контракт вывода `fetch.php`** (stdout, машиночитаемый, не ломать):
`url, ok, method, status, bytes, out, final_url, proxy_available, config, hint,
attempts[{method,status,note}], tools{chrome,relay,playwright,ytdlp}, diagnosis, error`. Пометки note:
`challenge`, `js-shell`, `empty body`, `curl errno N`, `no snapshot`, `engine=<движок>`
(playwright), `<инструмент> not available`. Код выхода 0/1; при неверном вводе —
JSON с `ok=false` и текстом в `error`. Способы: direct, direct-browser, direct-variant-N,
proxy, proxy-variant-N, chrome, chrome-proxy, playwright, playwright-proxy, jina, tavily,
yt-dlp, wayback, wayback-proxy. `diagnosis` — класс отказа сайта (WrfClient::diagnose) при
`ok=false`: по нему агент решает, что сообщить пользователю.

**Выбор способа** — решающее дерево по диагнозу (README, «Выбор способа по типу отказа»):
чистые функции `WrfClient::diagnose` и `WrfClient::browserPlan` (тесты в tests/shared);
ветки — в scripts/fetch.php (тесты в tests/scripts/fetch.php по одной на ветку). Новая ветка =
новая строка таблицы в README и новый сценарий в тесте. Видеохосты (`WrfClient::isVideoUrl`)
идут только в yt-dlp.

**Контракт `scripts/relay.php`**: stdin не нужен; env `WRF_RELAY_UPSTREAM` — адрес upstream
с учётными данными; stdout — одна строка `{"ok":true,"listen":"127.0.0.1:PORT"}`;
ошибки — в stderr без адреса upstream. Останов — SIGTERM группе процессов
(`WrfClient::relayStop`).

**Контракт способа yt-dlp** (`WrfClient::ytdlpExtract`): markdown с метаданными и транскриптом;
субтитры скачивает навык (downloader-цепочка из fetch.php), порядок языков — `--subs`;
прокси — только через конфиг-файл 0600 (`--proxy` в конфиге, без `--` строка станет позиционным
аргументом), адрес прокси маскируется (`WrfClient::maskProxy`, включая `user:pass@host` без схемы).

**Контракт `scripts/playwright-render.cjs`**: `URL --out FILE [--timeout N] [--engines…]`;
прокси — env `WRF_PROXY`; stdout — JSON `{ok, engine, bytes, title, status, error, errors}`;
учётные данные прокси из ошибок маскируются.

**Контракт вывода `search.php`**: `query, engine, method, status, note,
results[{title,url,snippet}], attempts[{engine,method,status,note}], config, error`.
Код выхода 0/1. Сниппеты — только навигация.

Диагностика и предупреждения — в stderr, не в JSON-отчёт. Изменение контракта —
правь SKILL.md, README.md и этот файл одним изменением.

## Правила разработки

- Прямые коммиты в `main` запрещены (branch protection): ветка → PR → merge.
- Секреты — только конфиг проекта `.web-research-fallback.config.json` (в корне
  проекта-потребителя, в `.gitignore`, права 600) или рантайм-env
  `WEB_RESEARCH_FALLBACK_PROXY` / `WEB_RESEARCH_FALLBACK_CONFIG`; в коде, доке и
  коммитах секретов нет. Конфиг в репозиторий навыка не класть: он входит в hash копии.
  Пример — `.web-research-fallback.config.example.json`.
- Не отключать проверку TLS (`-k`/VERIFYPEER=false); при TLS-отказе — `hint`
  с официальной ссылкой установки сертификатов.
- Не обходить подписки/авторизацию/captcha; массовый сбор через `/search/`
  сайтов запрещён (robots) — только точечные запросы.
- Новое поведение сайтов и способов фиксировать в `references/methods.md`
  с датой проверки; отрицательные результаты — тоже.
- Секреты в дочерние процессы (ретранслятор, node) — только через env; добавляя аргумент
  командной строки, проверь, что он не может нести адрес прокси с паролем.
- Ретранслятор: одна ветка pcntl на соединение, жизнь ветки ограничена `pcntl_alarm`;
  останов — SIGTERM всей группе (proc_open с `create_new_session`); тест проверяет, что
  процессов не осталось. Тесты ретранслятора — на поддельных upstream-прокси фикстур
  (`tests/fixtures/upstream-proxy.php`, `upstream-socks5.php`), без сети.
- Останов ретранслятора — по pid из его строки готовности, не из `proc_get_status`: на раннере
  GitHub Actions pid из proc_get_status оказался промежуточным процессом (CI падал на «процессы
  не остались», локально — нет). Воспроизвести окружение CI локально: `podman run --rm -v
  <skill-dir>:/src/web-research-fallback -w /src/web-research-fallback php:8.4-cli`
  (`docker-php-ext-install pcntl`; там нет node и git — тесты отмечают это как SKIP).
- Для каждого скрипта — тест зеркально пути: `scripts/x.php` → `tests/scripts/x.php`,
  `shared/WrfClient.php` → `tests/shared/wrfclient.php`; регистрируй в `tests/run.php`.
  Тесты офлайн: сеть — localhost-сервер фикстур, chrome — фейковый бинарник в PATH,
  конфиг пользователя изолирован через env. fixture-вход → ожидаемый код выхода и формат вывода.
- Улучшение навыка оформляй по skill-creator (`references/package.md`): запись в
  `CHANGELOG.md` (проблема → решение → PR), затем `version`, `updated` (UTC) и `hash`
  (`php <skill-creator>/scripts/hash.php --write <skill-dir>`); тест
  `tests/docs/skill-md.php` сверяет их.
- Офлайн-тесты (`php tests/run.php`) и `php -l` должны проходить до PR;
  CI гоняет их на каждый push/PR.
