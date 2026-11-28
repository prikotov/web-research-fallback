# AGENTS.md — для ИИ-агентов, разрабатывающих этот репозиторий

## Что это за проект

**web-research-fallback** — навык для ИИ-агентов: доступ к веб-источникам, к которым
затруднён доступ (перебор способов: direct → прокси → headless Chrome →
reader-сервисы → Wayback), и поиск источников для агентов
(tavily/brave/jina/ddg/bing). PHP 8.4+, ext-curl, без composer.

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
                       (challenge/js-shell/empty body/сеть/TLS), chrome, wayback,
                       поисковые движки, reader/extract, разбор выдачи (чистые функции)
scripts/fetch.php     — перебор способов доступа к URL; тело в файл, JSON-отчёт
scripts/search.php    — поиск источников; JSON со списком кандидатов
references/methods.md — справочник: сайты, движки, reader-сервисы, коды
tests/                — тесты зеркально исходникам: tests/scripts/ (fetch, search),
                       tests/shared/ (wrfclient), tests/docs/ (skill-md, md-hygiene);
                       lib.php — помощники, run.php — раннер, fixtures/ — HTTP-роутер
                       и фрагменты реальной выдачи поисковиков
.github/workflows/ci.yml — CI: php -l + php tests/run.php на каждый push/PR
```

**Контракт вывода `fetch.php`** (stdout, машиночитаемый, не ломать):
`url, ok, method, status, bytes, out, final_url, proxy_available, config, hint,
attempts[{method,status,note}], error`. Пометки note: `challenge`, `js-shell`,
`empty body`, `curl errno N`, `no snapshot`. Код выхода 0/1; при неверном вводе —
JSON с `ok=false` и текстом в `error`.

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
