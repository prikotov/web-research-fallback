#!/usr/bin/env node
'use strict';

/**
 * playwright-render.cjs — рендер URL браузерным движком через Playwright.
 *
 * Служебный скрипт: вызывается из scripts/fetch.php (способы playwright / playwright-proxy).
 * Движки по порядку: google chrome (channel, системный браузер, без загрузки) → chromium → firefox → webkit;
 * первый успешный. Авторизацию прокси берёт на себя Playwright (ответ на 407 через протокол управления).
 *
 *   node <skill-dir>/scripts/playwright-render.cjs URL --out FILE [--timeout N] [--engines chrome,chromium,firefox,webkit]
 *
 * Прокси — через env WRF_PROXY (URL, с учётными данными или без): аргументы видны в списке процессов.
 * stdout — JSON {ok, engine, bytes, title, status, error?, errors?}; тело — в файле --out.
 * Учётные данные прокси из сообщений об ошибках маскируются. Код выхода 0/1 (2 — неверный ввод).
 */

const fs = require('fs');

const args = { _: [], timeout: 25, engines: 'chrome,chromium,firefox,webkit', out: '' };
for (let i = 2; i < process.argv.length; i++) {
  const a = process.argv[i];
  if (a === '--out' || a === '--timeout' || a === '--engines') {
    args[a.slice(2)] = process.argv[++i];
  } else if (a.startsWith('--out=')) {
    args.out = a.slice(6);
  } else if (a.startsWith('--timeout=')) {
    args.timeout = a.slice(10);
  } else {
    args._.push(a);
  }
}
const emit = (obj, code) => {
  process.stdout.write(JSON.stringify(obj) + '\n');
  process.exit(code);
};

const url = args._[0];
const timeoutMs = Math.max(1, parseInt(args.timeout, 10) || 25) * 1000;
if (!url || !args.out) {
  emit({ ok: false, engine: null, error: 'usage: playwright-render.cjs URL --out FILE [--timeout N] [--engines a,b]' }, 2);
}

const SECRETS = [];
const proxy = (() => {
  const s = process.env.WRF_PROXY || '';
  if (!s) return null;
  try {
    const u = new URL(s);
    const username = decodeURIComponent(u.username);
    const password = decodeURIComponent(u.password);
    for (const v of [username, password]) if (v.length >= 3) SECRETS.push(v);
    return { scheme: u.protocol.replace(':', ''), server: `${u.protocol}//${u.hostname}${u.port ? ':' + u.port : ''}`, username: username || undefined, password: password || undefined };
  } catch (e) {
    return null;
  }
})();
const mask = (s) => {
  let r = String(s);
  for (const x of SECRETS) r = r.split(x).join('***');
  return r.split('\n')[0].slice(0, 160);
};

// Те же маркеры, что WrfClient::CHALLENGE_MARKERS и isJsShell
const MARKERS = ['just a moment', 'client challenge', 'checking your browser', 'enable javascript and cookies', 'access denied', 'enablejs', 'js-challenge-loader', 'servicepipe.tech'];
const looksBlocked = (html) => {
  const h = String(html || '');
  const head = h.slice(0, 4000).toLowerCase();
  return MARKERS.some((m) => head.includes(m)) || (h.length < 5000 && /<div id="(root|app|__next)"/.test(h));
};
const chromeUA = (version) => {
  const m = /\d+/.exec(String(version || ''));
  const major = m ? m[0] : '146';
  const platform = process.platform === 'darwin' ? 'Macintosh; Intel Mac OS X 10_15_7' : process.platform === 'win32' ? 'Windows NT 10.0; Win64; x64' : 'X11; Linux x86_64';
  return `Mozilla/5.0 (${platform}) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/${major}.0.0.0 Safari/537.36`;
};

let pw;
try {
  pw = require('playwright');
} catch (e) {
  emit({ ok: false, engine: null, error: 'playwright module not found' }, 1);
}

const KEY = { chrome: 'chromium', chromium: 'chromium', firefox: 'firefox', webkit: 'webkit' };

async function render(engine) {
  const type = pw[KEY[engine]];
  const launch = { headless: true, timeout: Math.min(timeoutMs, 20000) };
  if (engine === 'chrome') launch.channel = 'chrome';
  if (engine === 'chrome' || engine === 'chromium') {
    launch.ignoreDefaultArgs = ['--enable-automation'];
    launch.args = ['--disable-blink-features=AutomationControlled'];
  }
  if (proxy) launch.proxy = { server: proxy.server, username: proxy.username, password: proxy.password };
  const browser = await type.launch(launch);
  try {
    const ctx = { locale: 'ru-RU', viewport: { width: 1920, height: 1080 }, extraHTTPHeaders: { 'Accept-Language': 'ru-RU,ru;q=0.9,en;q=0.8' } };
    if (engine === 'chrome' || engine === 'chromium') ctx.userAgent = chromeUA(browser.version());
    const context = await browser.newContext(ctx);
    const page = await context.newPage();
    page.on('dialog', (d) => d.dismiss().catch(() => {}));
    const resp = await page.goto(url, { timeout: timeoutMs, waitUntil: 'domcontentloaded' });
    // JS-challenge решается несколько секунд: ждём, пока уйдут маркеры заглушки
    const deadline = Date.now() + Math.min(timeoutMs, 20000);
    let html = await page.content();
    while (looksBlocked(html) && Date.now() < deadline) {
      await page.waitForTimeout(500);
      html = await page.content();
    }
    if (looksBlocked(html)) {
      throw new Error('still blocked after wait (' + (html.length < 5000 && /<div id="(root|app|__next)"/.test(html) ? 'js-shell' : 'challenge') + ')');
    }
    return { html, status: resp ? resp.status() : null, title: await page.title().catch(() => '') };
  } finally {
    await browser.close().catch(() => {});
  }
}

(async () => {
  const engines = String(args.engines).split(',').map((s) => s.trim()).filter((s) => KEY[s]);
  const errors = {};
  for (const engine of engines) {
    if (proxy && proxy.scheme === 'https' && (engine === 'firefox' || engine === 'webkit')) {
      errors[engine] = 'https proxy is not supported by this engine';
      continue;
    }
    try {
      const r = await render(engine);
      fs.writeFileSync(args.out, r.html);
      emit({ ok: true, engine, bytes: Buffer.byteLength(r.html), title: r.title, status: r.status }, 0);
    } catch (e) {
      const msg = mask(e && e.message ? e.message : e);
      errors[engine] = /Executable doesn't exist/i.test(msg) ? 'browser executable missing' : msg;
    }
  }
  // error — ошибка первого движка (самый приоритетный): ошибка последнего часто «нет сборки» и сбивает с толку
  const first = engines.find((e) => errors[e]);
  emit({ ok: false, engine: null, error: first ? errors[first] : 'no engine tried', errors }, 1);
})();
