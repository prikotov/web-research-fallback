# Способы доступа: справочник (проверено 2026-11-25, поисковики перепроверены 2026-11-28)

Только переиспользуемое знание: поведение важных сайтов и способов.
Сетевые пробы и тестовые запросы владельца сюда не пишутся.

## Важные сайты: поведение и рабочий способ

| Сайт | Поведение для ботов | Рабочий способ |
|---|---|---|
| finam.ru | 403 / JS-challenge; WAF ужесточился: browser UA уже не хватает | chrome (25.11) |
| rbc.ru | 200 с пустым телом | chrome; `--virtual-time-budget` ломает RBC (0 байт) — не используем |
| tass.ru | 200, JS-оболочка servicepipe (1.8–2.4 КБ) | chrome (25.11); playwright с системным Chrome — 929 КБ за 5 с (28.11); jina через прокси; UA chrome обязан совпадать с платформой/версией реального браузера |
| scribd.com | JS-challenge и direct, и proxy | способ не найден |
| archive.ph / archive.today | 000 и direct, и proxy из РФ | недоступен; в перебор не добавлен |
| sberbank.ru, gosuslugi.ru, digital.gov.ru | TLS errno 60 без российских CA в trust store | системная установка сертификатов НУЦ Минцифры (gosuslugi.ru/crt); прокси не лечит |
| web.archive.org (снапшоты) | 429 при частых запросах | прокси; снапшоты бывают в cp1251 — декодировать по charset |
| bloomberg.com | 200, крупный DOM (7,3 МБ) | direct (28.11) |
| linkedin.com, bbc.com/news | direct: таймаут (исходящая блокировка); через прокси 200 (28.11) | curl через прокси с браузерным профилем; браузер — только `--proxy` |
| medium.com | SPA: curl'у через прокси — 200 с JS-оболочкой 84 КБ и для существующего поста, и для несуществующего; браузер показывает настоящий DOM (в т.ч. 404) (29.11) | браузер через прокси; `200` с оболочкой содержанием не считать |
| reuters.com | curl: 401 на все способы; headless-браузеры — заглушка 1,5 КБ (`cmsg`) | способ не найден (28.11) |
| stackoverflow.com | JS-challenge всеми способами (direct, прокси, chrome); jina — пустой markdown (28.11) | не открывается; ответы искать на зеркалах/других сайтах |
| superuser.com | JS-challenge direct и chrome; jina — 5,7 КБ markdown с ответами (28.11) | jina |
| raw.githubusercontent.com | 200 direct (28.11) — исходники Chromium и документация | direct |

## Поисковые движки

| Движок | Результат из РФ | Пригодность |
|---|---|---|
| api.tavily.com/search | доступен, нужен Bearer-ключ | да, движок tavily (ключ в конфиге) |
| api.search.brave.com/res/v1/web/search | доступен, нужен X-Subscription-Token | да, движок brave (ключ в конфиге) |
| s.jina.ai (поиск) | direct 451; без ключа 401 | да, движок jina: ключ + прокси |
| r.jina.ai (reader) | direct 451; через прокси 200 markdown без ключа | да: `curl --config <jina-конфиг> https://r.jina.ai/<url>` (SKILL.md, шаг 4) |
| lite.duckduckgo.com/lite/ POST q= | 200, релевантно (25.11 и 28.11); ссылки прямые (обёртка `uddg=` не встретилась, но декодируется). 28.11: после 5–6 запросов подряд — 202 без результатов (rate limit), результаты не парсятся | да, движок ddg — первый среди движков без ключа; серия запросов — с паузой |
| bing.com/search с mkt=ru-RU&setlang=ru | 200, серверный HTML; URL источников в редиректах `/ck/a?…u=a1<base64url>`. Нестабилен: 25.11 релевантно; 28.11 на тот же запрос — 2 прогона случайных результатов, 2 релевантных | да, движок bing — в auto после ddg |
| bing.com/search без mkt | 200, но рынок по умолчанию en | нет: нерелевантно для русских запросов |
| google.com/search | enablejs; Chrome рендерит, но URL в шифрованных /goto-токенах | нет: URL источников не извлечь |
| ya.ru / yandex.ru/search | SmartCaptcha даже через headless Chrome | нет: captcha боту, обход запрещён |
| go.mail.ru/search | JS-оболочка; через Chrome — оболочка авторизации | нет: результатов нет |

## JS-challenge и headless Chrome

| Сайт | curl/browser-UA | headless Chrome |
|---|---|---|
| tass.ru | 200, оболочка servicepipe | 200, полный DOM с результатами |
| google.com/search | 200, enablejs | DOM с результатами, но URL в /goto-токенах |
| ya.ru / yandex.ru/search | SmartCaptcha | SmartCaptcha |
| go.mail.ru/search | JS-оболочка | оболочка авторизации |

Вывод: эмуляция Chrome открывает контент-сайты, но не поисковики:
google прячет URL, yandex требует captcha, mail — авторизацию.
Feed-экспорты (RSS/Atom) проверены как способ и удалены: покрывают только свежие
item топ-30 лент и дублируют chrome.

## Reader-сервисы

| Сервис | Результат | Вердикт |
|---|---|---|
| r.jina.ai/<url> (через прокси) | 200, markdown с текстом статьи | в цепочке (шаг jina) |
| api.tavily.com/extract (ключ) | 401 без ключа — эндпоинт существует | в цепочке (шаг tavily), ждёт ключ |
| brave search API | только поиск, тела страниц не отдаёт | только search.php |
| markdown.new/<url> (Cloudflare) | 200, но markdown пустой на сайтах с WAF | не пригоден |
| api.allorigins.win/raw?url= | 522 | не пригоден |
| textise.net/showText.aspx | 403 | не пригоден |

Chrome-способ включается автоматически при пометках challenge/js-shell/empty body
(в любой попытке, не только последней); `--no-chrome` отключает. Прокси в chrome
не передаётся — почему, в таблице ниже.

## Chrome и прокси (проверено 2026-11-28, Google Chrome 157, Linux)

Опыт: локальный HTTP-прокси с Basic-auth на 127.0.0.1; смотрели, приходит ли к прокси
заголовок Proxy-Authorization (полный журнал: 12 и 16 запросов, ни одного с заголовком).
Второй опыт — реальный https-прокси с паролем.

Первоисточники (проверено 2026-11-28):

- Chromium, `net/proxy_resolution/proxy_config_service_linux.cc`, функция `FixupProxyHostScheme`
  (применяется к `http_proxy`, `https_proxy`, `all_proxy`): схема отбрасывается (`host.find("://")`),
  затем `LOG(WARNING) << "Proxy authentication parameters ignored, see bug 16709"` —
  учётные данные вырезаются, остаётся хост.
- Chromium, `net/docs/proxy.md`, раздел «Proxy credentials in manual proxy settings»:
  «Chrome does not implement this, and will not use any credentials embedded in the proxy
  settings. Proxy authentication will instead go through the ordinary flow to find credentials.»

| Как задан прокси | Прокси с паролем | Прокси без пароля |
|---|---|---|
| `--proxy-server=http://host:port` | `ERR_INVALID_AUTH_CREDENTIALS`: запросы пришли без Proxy-Authorization; диалога в headless нет | работает |
| `--proxy-server=http://user:pass@host:port` | не работает: соединений к прокси нет, `ERR_BLOCKED_BY_CLIENT` | — |
| env `http_proxy`/`https_proxy`/`all_proxy` = `http://user:pass@host:port` | `ERR_INVALID_AUTH_CREDENTIALS`: все запросы пришли без Proxy-Authorization — учётные данные из env Chrome не берёт | работает (http- и https-цели) |
| env `https_proxy=https://host:port` | `ERR_EMPTY_RESPONSE`: схему `https` у прокси Chrome трактует как обычный HTTP и говорит с TLS-портом открытым текстом | — |
| `--proxy-server=https://host:port` | доходит до прокси по TLS, но 407 без диалога → `ERR_INVALID_AUTH_CREDENTIALS` | работает |

Выводы:

- Авторизованный прокси в headless Chrome `--dump-dom` не работает напрямую:
  учётные данные Chrome не берёт ни из аргумента, ни из переменных окружения
  (это проектное решение Chromium, bug 16709).
- Напрямую `chromeFetch` прокси с паролем не получает: Chrome его отбросит, а адрес
  с учётными данными в аргументе виден в списке процессов.
- Обходы:
  - Локальный ретранслятор без авторизации (Chrome → 127.0.0.1 → ретранслятор добавляет
    Proxy-Authorization → https-прокси). Проверено 2026-11-28 на реальном прокси
    (https + Basic): Chrome с `--proxy-server=http://127.0.0.1:<port>` получил DOM 1,3 МБ
    за 7,5 с от сайта, недоступного из РФ напрямую (без прокси — таймаут 20 с); example.com
    по http и https. Мишень — видеохостинг, только как заблокированный из РФ адрес: видео
    навык не обрабатывает — агент зовёт yt-dlp по рецепту из SKILL.md.
  - Ответ на 407 через протокол управления браузером (CDP: `page.authenticate` в Puppeteer,
    `proxy.username/password` в Playwright) — вне `--dump-dom`. В навыке реализовано
    способами playwright / playwright-proxy (28.11: tass.ru через системный Chrome).
  - Расширение с `webRequest.onAuthRequired` — не проверялось.
- Способ chrome-proxy реализован через ретранслятор: Chrome получает только
  `http://127.0.0.1:<порт>`, ретранслятор сам добавляет Proxy-Authorization к upstream
  (http, https, socks5). Работает и для прокси с паролем, и без.
- Триггер браузерных способов — JS-заглушка или HTTP-отказ 403/429 на curl-способах;
  401 в триггер не входит: reuters.com отдаёт 401 curl'у, а браузерам — заглушку.

### Другие движки и авторизованный прокси (проверено 2026-11-28)

Опыт: тот же локальный HTTP-прокси с Basic-auth (смотрим Proxy-Authorization);
Firefox — через Marionette (DOM читается скриптом, `--screenshot` не подходит).

| Движок | env-прокси | Пароль из env | Напрямую с авторизованным прокси | Замечания |
|---|---|---|---|---|
| Google Chrome 157 | да; схема `https` отбрасывается | нет | нет | обходы: ретранслятор (выше); Playwright 1.60 — через CDP: example.com за 1,5–1,8 с |
| Firefox 159 | да: системные настройки читают env (прокси на закрытый порт — мгновенная ошибка навигации) | нет: запрос к прокси пришёл без авторизации, страница не загрузилась | нет | prefs только `http`/`ssl`/`socks` — TLS к прокси (`https`-прокси) не настраивается; chrome-контекст Marionette без XPCOM (`Services`, `Components.classes` недоступны) — авто логин менеджера паролей так не засеять; временное MV2-расширение с `webRequest.onAuthRequired` ставится (`Addon:Install`), но авторизацию не подставило (с паузой 2,5 с); MV3 не проверялся |
| WebKit | — | — | — | сборки под установленные Playwright 1.60 и 1.65.1 нет (лежит webkit-2092 чужой версии), не проверялся |
| Yandex Browser 26.10 (Chromium) | — | — | нет: 70 запросов без авторизации, `ERR_TUNNEL_CONNECTION_FAILED` | headless без своих настроек не отдал DOM даже напрямую (контроль висел 40 с) |

Вывод: пароль прокси из env не берёт ни один проверенный движок — это общее проектное
решение, а не особенность Chrome. Штатно авторизованный прокси умеют только обвязки
(Playwright — ответ на 407 через протокол управления). В навыке применены оба обхода:
ретранслятор (способ chrome-proxy — один код на любой движок, вызываемый по CLI) и
Playwright (способы playwright / playwright-proxy; в окружении 28.11 — модуль 1.65.1 из
кэша npx и системный Chrome 157, без загрузки браузеров; сборок firefox/webkit нет —
движки пропускаются).

## Внутри-сайтовый поиск

Альтернативный вид поиска: у многих сайтов есть собственный поиск,
и он отдаёт HTML без JS. Шаблоны проверенных сайтов:

| Сайт | Шаблон |
|---|---|
| Kommersant | `https://www.kommersant.ru/Search/Results?search_query={query}` |
| RIA | `https://ria.ru/services/search/getmore/?query={query}&tags_limit=20&interval%5B%5D=year&sort%5B%5D=date` |
| Interfax | `https://www.interfax.ru/search/?df={from}&dt={to}&phrase={query}` |
| PRIME | `https://1prime.ru/services/search/getmore/?tags_limit=20&date_from={from}&date_to={to}&query={query}` |

## Диагностика кодов — что делает агент (таблица диагнозов в SKILL.md)

- `000` / connect timeout / Could not resolve — маршрут заблокирован (исходящие блокировки
  из РФ): повторить через прокси; прокси тоже `000` → открытый http-вариант того же адреса
  (SNI/DPI-блок); затем Wayback.
- read timeout (сервер принял соединение и молчит) — как `000`: маршрут до сайта плохой,
  сменить маршрут, а не заголовки.
- TLS-отказ curl (errno 60/35/77…, «SSL certificate problem») — недоверие к сертификату
  (российские сайты на CA Минцифры): прокси бесполезен, доверие локальное. http-вариант
  адреса; пользователю — официальная страница установки сертификатов (gosuslugi.ru/crt).
- 403 — блокировка/гео/WAF (по UA, адресу или отпечатку TLS): браузерный профиль curl
  (уже в `tool-conf.php --tool curl`) → прокси (exit IP) → браузер → Wayback.
- 429 — rate limit: пауза; прокси меняет IP; браузер; Wayback для архивных копий.
- 502 через прокси — прокси не достучался до origin; http-вариант, другой способ.
- JS-challenge — тело содержит «Just a moment»/«Client Challenge»/servicepipe: curl его не
  решит — сразу браузер (`chrome.php`, затем `render.php`).
- Пустое тело при 200 или мелкая оболочка с `<div id="root">` — тоже браузер.
- 401 — бот-фильтр или закрытый раздел: браузеры не помогают (reuters.com), сразу Wayback.
- Конфиг не найден (`tool-conf.php` отвечает `proxy: false`) — прокси и ключи недоступны:
  работать напрямую или попросить у пользователя конфиг; где его искать — в README.
- Видеохостинги (youtube.com, rutube.ru, vimeo.com, …) — не страница: агент зовёт yt-dlp
  по рецепту из SKILL.md. Субтитры YouTube (28.11): yt-dlp без browser-impersonation получает
  `HTTP Error 429` на timedtext; url дорожки из `--print-json` скачивается curl'ом через прокси
  с браузерными заголовками (оригинальные дорожки — авто и ручные); ручные переводные YouTube
  отдаёт как «Sorry…» даже браузеру; автопереводы (tlang) — 429. В конфиге yt-dlp опция пишется
  `--proxy`: без «--» адрес прокси становится позиционным аргументом и попадает в текст ошибки.
  Для полных форматов yt-dlp просит `curl_cffi` и JS-рутайм (`deno`, или `--js-runtimes node`).
