# Способы доступа: справочник (проверено 2026-11-25, поисковики перепроверены 2026-11-28)

Только переиспользуемое знание: поведение важных сайтов и способов.
Сетевые пробы и тестовые запросы владельца сюда не пишутся.

## Важные сайты: поведение и рабочий способ

| Сайт | Поведение для ботов | Рабочий способ |
|---|---|---|
| finam.ru | 403 / JS-challenge; WAF ужесточился: browser UA уже не хватает | chrome |
| rbc.ru | 200 с пустым телом | chrome; `--virtual-time-budget` ломает RBC (0 байт) — не используем |
| tass.ru | 200, JS-оболочка servicepipe (1.8–2.4 КБ) | chrome; UA chrome обязан совпадать с платформой/версией реального браузера |
| scribd.com | JS-challenge и direct, и proxy | способ не найден |
| archive.ph / archive.today | 000 и direct, и proxy из РФ | недоступен; в перебор не добавлен |
| sberbank.ru, gosuslugi.ru, digital.gov.ru | TLS errno 60 без российских CA в trust store | системная установка сертификатов НУЦ Минцифры (gosuslugi.ru/crt); прокси не лечит |
| web.archive.org (снапшоты) | 429 при частых запросах | прокси; снапшоты бывают в cp1251 — декодировать по charset |
| stackoverflow.com | JS-challenge всеми способами (direct, прокси, chrome); jina — пустой markdown (28.11) | не открывается; ответы искать на зеркалах/других сайтах |
| superuser.com | JS-challenge direct и chrome; jina — 5,7 КБ markdown с ответами (28.11) | jina |
| raw.githubusercontent.com | 200 direct (28.11) — исходники Chromium и документация | direct |

## Поисковые движки

| Движок | Результат из РФ | Пригодность |
|---|---|---|
| api.tavily.com/search | доступен, нужен Bearer-ключ | да, движок tavily (ключ в конфиге) |
| api.search.brave.com/res/v1/web/search | доступен, нужен X-Subscription-Token | да, движок brave (ключ в конфиге) |
| s.jina.ai (поиск) | direct 451; без ключа 401 | да, движок jina: ключ + прокси |
| r.jina.ai (reader) | direct 451; через прокси 200 markdown без ключа | да, способ jina в fetch.php |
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
- `chromeFetch` прокси не передаёт. Адрес с учётными данными в аргументе к тому же
  виден в списке процессов.
- Обходы:
  - Локальный ретранслятор без авторизации (Chrome → 127.0.0.1 → ретранслятор добавляет
    Proxy-Authorization → https-прокси). Проверено 2026-11-28 на реальном прокси
    (https + Basic): Chrome с `--proxy-server=http://127.0.0.1:<port>` получил YouTube
    (DOM 1,3 МБ за 7,5 с; без прокси — таймаут 20 с) и example.com по http и https.
  - Ответ на 407 через протокол управления браузером (CDP: `page.authenticate` в Puppeteer,
    `proxy.username/password` в Playwright) — вне `--dump-dom`, не проверялось.
  - Расширение с `webRequest.onAuthRequired` — не проверялось.
- Способ chrome-proxy в навыке не реализован: потребность не подтверждена (JS-challenge
  сайты берутся direct chrome; рендер с зарубежным IP даёт jina через прокси).
  Если понадобится — через ретранслятор: он работает и для прокси с паролем, и без.

## Внутри-сайтовый поиск

Альтернативный вид поиска: у многих сайтов есть собственный поиск,
и он отдаёт HTML без JS. Шаблоны проверенных сайтов:

| Сайт | Шаблон |
|---|---|
| Kommersant | `https://www.kommersant.ru/Search/Results?search_query={query}` |
| RIA | `https://ria.ru/services/search/getmore/?query={query}&tags_limit=20&interval%5B%5D=year&sort%5B%5D=date` |
| Interfax | `https://www.interfax.ru/search/?df={from}&dt={to}&phrase={query}` |
| PRIME | `https://1prime.ru/services/search/getmore/?tags_limit=20&date_from={from}&date_to={to}&query={query}` |

## Диагностика кодов

- 000 / connect timeout — сеть или блокировка способа; пробовать прокси.
- read timeout — сервер принял соединение и молчит. fetch.php трактует errno 28
  как сетевую ошибку: вариации пропускает, идёт сразу в прокси.
- 403 — блокировка/гео/WAF; прокси (exit IP), затем Wayback.
- 429 — rate limit: пауза; прокси меняет IP; Wayback для архивных копий.
- 502 через прокси — прокси не достучался до origin; http-вариант, другой способ.
- JS-challenge — тело содержит «Just a moment»/«Client Challenge»; fetch.php
  считает такой 200 неуспехом и продолжает перебор способов.
- Пустое тело при 200 — тоже отказ: триггерит chrome и reader-сервисы.
- Сетевые errno curl 6 (DNS), 7 (connect), 28 (timeout) — признак блокировки
  способа, а не сайта: fetch.php пропускает вариации и идёт сразу в прокси.
  HTTP-отказы (403/429/5xx) — наоборот, сначала браузерный UA и смена схемы.
- TLS errno 60/35/77/80… — недоверие к сертификату (российские сайты на CA
  Минцифры): отчёт возвращает hint с официальной страницей установки
  (gosuslugi.ru/crt); прокси бесполезен, проверка локальная. Hint даётся только
  при TLS-отказе на исходном адресе: errno 35 на варианте схемы (https к порту
  без TLS) — не про сертификаты Минцифры (2026-11-28).
- Конфиг не найден — `config: null`, `proxy_available: false`: прокси и ключи
  недоступны, перебор идёт без них. Где искать конфиг — в README.
