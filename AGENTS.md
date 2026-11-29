# AGENTS.md — для ИИ-агентов, разрабатывающих этот репозиторий

## Что это за проект

**web-research-fallback** — навык для ИИ-агентов: доступ к веб-источникам, к которым
затруднён доступ, и поиск источников. Решение «что пробовать дальше» принимает агент по
таблице диагнозов в SKILL.md; скрипты — примитивы, которые прячут секреты (пароль прокси,
ключи API) и рутину (ретранслятор, stealth-настройки браузера, разбор субтитров, поиск).
PHP 8.4+, ext-curl; опционально pcntl, node + playwright, yt-dlp.

Назначение файлов:

- `SKILL.md` — агенту-пользователю: когда применять, таблица диагнозов и команды, результат, правила.
- `README.md` — человеку: зачем навык нужен, как установить и настроить, как устроены примитивы.
- `AGENTS.md` — агенту-разработчику: архитектура, контракты вывода, правила разработки.
- `CHANGELOG.md` — история улучшений: проблема → решение → PR.
- `references/methods.md` — справочник поведения сайтов и инструментов: только
  переиспользуемое знание с датой проверки; сетевые пробы и тестовые запросы
  владельца туда не пишутся.

Навык устанавливается в рабочие проекты (симлинком или git-клоном). После мержа
в `main` синхронизируй установленные git-клоны (`git pull --ff-only`); симлинки
обновляются сами.

## Архитектура

```
shared/WrfClient.php — библиотека: конфиг/прокси (секреты не выводятся), curl для поиска,
                       детекторы заглушек (challenge/js-shell/empty body), chrome, запуск
                       ретранслятора, playwright, разбор выдачи и субтитров, конфиги для
                       сторонних инструментов
shared/WrfRelay.php  — локальный ретранслятор прокси без авторизации: upstream http/https
                       (Basic) и socks5 (логин/пароль), ветка на соединение (pcntl)
scripts/tool-conf.php — примитив: конфиг 0600 для curl / yt-dlp / jina / tavily
scripts/chrome.php    — примитив: headless Chrome; --proxy — через ретранслятор
scripts/render.php    — примитив: Playwright (вызывает playwright-render.cjs)
scripts/vtt.php       — примитив: субтитры WebVTT/json3 → текст
scripts/search.php    — примитив: поиск источников; JSON со списком кандидатов
scripts/relay.php     — служебный: точка входа ретранслятора (запускает chrome.php)
scripts/playwright-render.cjs — служебный: рендер через Playwright (запускает render.php)
references/methods.md — справочник: сайты, движки, браузеры и прокси, коды (с датой проверки)
tests/                — тесты зеркально исходникам: tests/scripts/ (tool-conf, chrome, render,
                       vtt, search, relay, playwright-render), tests/shared/ (wrfclient),
                       tests/docs/ (skill-md, md-hygiene); lib.php — помощники (фейковый chrome
                       в PATH, сервер фикстур, поддельные upstream-прокси), run.php — раннер
.github/workflows/ci.yml — CI: php -l + php tests/run.php на каждый push/PR
```

Все примитивы: результат — JSON в stdout; предупреждения и ошибки ввода — в stderr; код
выхода 0/1; тела — в `/tmp/wrf_*`. Секреты в JSON не попадают.

**Контракт `tool-conf.php`**: `--tool ytdlp|curl|curl-plain|jina|tavily [--proxy URL]` →
`{ok, tool, path, proxy, error}`; файл 0600 в /tmp, удаляет агент.
**Контракт `chrome.php`**: `URL [--out FILE] [--timeout N] [--proxy]` →
`{ok, out, bytes, via, note, elapsed, error}`; `via` = direct | relay; note — `challenge`,
`js-shell`, `empty body`, `no chrome binary`, `chrome exit N`, `relay not started`.
**Контракт `render.php`**: `URL [--out FILE] [--timeout N] [--proxy] [--engines a,b]` →
`{ok, out, bytes, engine, note, elapsed, error}`.
**Контракт `vtt.php`**: `FILE… [--out FILE|-]` → `{ok, files[{file,format,lines}], out, chars, error}`.
**Контракт `search.php`**: `query, engine, method, status, note, results[{title,url,snippet}],
attempts[{engine,method,status,note}], config, error`.
**Контракт `scripts/relay.php`**: env `WRF_RELAY_UPSTREAM` — адрес upstream с учётными данными;
stdout — одна строка `{"ok":true,"listen":"127.0.0.1:PORT","pid":PID}`; ошибки — в stderr
без адреса upstream. Останов — SIGTERM группе процессов (`WrfClient::relayStop`).
**Контракт `scripts/playwright-render.cjs`**: `URL --out FILE [--timeout N] [--engines…]`;
прокси — env `WRF_PROXY`; stdout — JSON `{ok, engine, bytes, title, status, error, errors}`;
учётные данные прокси из ошибок маскируются.

## Правила разработки

- Прямые коммиты в `main` запрещены (branch protection): ветка → PR → merge.
- Секреты — только конфиг проекта `.web-research-fallback.config.json` (в корне
  проекта-потребителя, в `.gitignore`, права 600) или рантайм-env
  `WEB_RESEARCH_FALLBACK_PROXY` / `WEB_RESEARCH_FALLBACK_CONFIG`; в коде, доке и
  коммитах секретов нет. Конфиг в репозиторий навыка не класть: он входит в hash копии.
  Пример — `.web-research-fallback.config.example.json`.
- Не отключать проверку TLS (`-k`/VERIFYPEER=false); при TLS-отказе агент сообщает
  причину и официальную ссылку установки сертификатов (таблица диагнозов в SKILL.md).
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
  `shared/WrfClient.php` → `tests/shared/wrfclient.php`; зарегистрируй в `tests/run.php`.
  Тесты офлайн: сеть — localhost-сервер фикстур, chrome — фейковый бинарник в PATH,
  playwright — заглушка модуля, конфиг пользователя изолирован через env.
  fixture-вход → ожидаемый код выхода и формат вывода.
- **Граница навыка**: скрипты — примитивы, которые прячут секрет или рутину, а не обёртки над
  инструментами, которые агент знает сам (curl, yt-dlp, браузеры). Новая тонкость инструмента —
  строка в таблице диагнозов SKILL.md или в `references/methods.md`, а не ветка в скрипте.
  Решения «что пробовать дальше» в скрипт не переносить (решение Дмитрия, 28.11: `fetch.php`
  с деревом способов удалён, обёртка yt-dlp снята).
- Разбор полученного тела (HTML → текст статьи, метаданные) — не задача навыка: это `knowledge-extraction`.
  Наблюдение O2 отчёта 29.11 («агент 14 вызовов парсил DOM») — не основание добавлять парсер
  (решение Дмитрия, 29.11). `vtt.php` остаётся: субтитры без конвертации — не данные, а таймкоды.
- Улучшение навыка оформляй по skill-creator (`references/package.md`): запись в
  `CHANGELOG.md` (проблема → решение → PR), затем `version`, `updated` (UTC) и `hash`
  (`php <skill-creator>/scripts/hash.php --write <skill-dir>`); тест
  `tests/docs/skill-md.php` сверяет их.
- Офлайн-тесты (`php tests/run.php`) и `php -l` должны проходить до PR;
  CI гоняет их на каждый push/PR.
