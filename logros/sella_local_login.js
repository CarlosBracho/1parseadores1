/**
 * Sella 2027 · login local en pc01 + exportacion de sesion.
 *
 * Flujo:
 *   1. Abre Chrome con un perfil dedicado (visible por defecto).
 *   2. Si no hay sesion, deja la ventana para iniciar sesion (usuario/clave/2FA).
 *      Si el config trae usuario/clave/TOTP, intenta hacerlo solo.
 *   3. Espera a detectar la sesion y exporta cookies + User-Agent a
 *      sella_2027_session.json.
 *   4. Opcionalmente ejecuta logros_sella_2027.php.
 *   5. Cierra Chrome al terminar (salvo --keep-open).
 *
 * Uso:
 *   node sella_local_login.js
 *   node sella_local_login.js --login-only
 *   node sella_local_login.js --keep-open
 *   node sella_local_login.js --headless
 */

'use strict';

const fs = require('fs');
const path = require('path');
const crypto = require('crypto');
const { spawnSync } = require('child_process');

let puppeteer;
try {
    puppeteer = require('../parseadores_ia/node_modules/puppeteer-core');
} catch (e) {
    console.error('No se encontro puppeteer-core en parseadores_ia/node_modules.');
    console.error('Ejecuta: cd parseadores_ia && npm install');
    process.exit(1);
}

const DIR = __dirname;
const CONFIG_PATH = path.join(DIR, 'sella_local_config.json');
const SESSION_PATH = path.join(DIR, 'sella_2027_session.json');
const LOG_PATH = path.join(DIR, 'sella_local.log');
const PROFILE_DIR = path.join(DIR, 'sella_profile');

const DEFAULTS = {
    login_url: 'https://old.sellatuparley.com/users/login',
    usuario: '',
    clave: '',
    totp_secret: '',
    headless: false,
    keep_open: false,
    run_scraper: true,
    scraper: 'logros_sella_2027.php',
    php_path: 'E:\\laragon\\bin\\php\\php-8.3.29-nts-Win32-vs16-x64\\php.exe',
    login_timeout_sec: 300,
    scraper_timeout_ms: 900000,
    session_check_url: '',
};

const args = new Set(process.argv.slice(2));
const flag = (name) => args.has(name);

function log(msg) {
    const line = '[' + new Date().toISOString() + '] ' + msg;
    console.log(msg);
    try {
        fs.appendFileSync(LOG_PATH, line + '\n', 'utf8');
    } catch (_) { /* sin log si no se puede escribir */ }
}

function loadConfig() {
    let cfg = { ...DEFAULTS };
    if (fs.existsSync(CONFIG_PATH)) {
        try {
            const own = JSON.parse(fs.readFileSync(CONFIG_PATH, 'utf8'));
            cfg = { ...cfg, ...own };
        } catch (e) {
            log('Config invalida (' + CONFIG_PATH + '): ' + e.message);
        }
    } else {
        fs.writeFileSync(CONFIG_PATH, JSON.stringify(DEFAULTS, null, 2), 'utf8');
        log('Creado config por defecto: ' + CONFIG_PATH);
    }
    return cfg;
}

function findBrowser() {
    const candidates = [
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
    ];
    for (const c of candidates) {
        if (fs.existsSync(c)) {
            return c;
        }
    }
    throw new Error('No se encontro Chrome ni Edge.');
}

function base32Decode(input) {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    let bits = '';
    const clean = input.replace(/=+$/g, '').replace(/\s+/g, '').toUpperCase();
    for (const ch of clean) {
        const val = alphabet.indexOf(ch);
        if (val < 0) {
            continue;
        }
        bits += val.toString(2).padStart(5, '0');
    }
    const bytes = [];
    for (let i = 0; i + 8 <= bits.length; i += 8) {
        bytes.push(parseInt(bits.slice(i, i + 8), 2));
    }
    return Buffer.from(bytes);
}

function totp(secret, digits = 6, period = 30) {
    const key = base32Decode(secret);
    const counter = Math.floor(Date.now() / 1000 / period);
    const buf = Buffer.alloc(8);
    buf.writeUInt32BE(Math.floor(counter / 0x100000000), 0);
    buf.writeUInt32BE(counter >>> 0, 4);
    const hmac = crypto.createHmac('sha1', key).update(buf).digest();
    const offset = hmac[hmac.length - 1] & 0x0f;
    const code = ((hmac[offset] & 0x7f) << 24
        | (hmac[offset + 1] & 0xff) << 16
        | (hmac[offset + 2] & 0xff) << 8
        | (hmac[offset + 3] & 0xff)) % (10 ** digits);
    return String(code).padStart(digits, '0');
}

async function hasLoginForm(page) {
    return page.evaluate(() => {
        return !!document.querySelector(
            'input[name="data[User][usuario]"], input[name="username"]'
        );
    }).catch(() => false);
}

async function safe$(page, selector) {
    try {
        return await page.$(selector);
    } catch (e) {
        return null;
    }
}

async function sessionCookies(page) {
    let cookies;
    try {
        cookies = await page.cookies();
    } catch (e) {
        return [];
    }
    return cookies.filter((c) => {
        const name = c.name;
        return (name === 'CAKEPHP'
            || name === 'next-auth.session-token'
            || name === '__Secure-next-auth.session-token'
            || name === 'access_token')
            && c.value;
    });
}

async function isLoggedIn(page) {
    const url = page.url();
    if (/\/auth\/login|\/users\/login/i.test(url)) {
        return false;
    }
    if (await hasLoginForm(page)) {
        return false;
    }
    const cookies = await sessionCookies(page);
    return cookies.length > 0;
}

async function hasVisibleLoginForm(page) {
    return page.evaluate(() => {
        const visible = (el) => {
            if (!el) {
                return false;
            }
            const s = getComputedStyle(el);
            return s.display !== 'none' && s.visibility !== 'hidden' && el.offsetHeight > 0;
        };
        return visible(document.querySelector('#usuario-nologeado'))
            || visible(document.querySelector('#UserLoginForm'))
            || visible(document.querySelector('input[name="username"]'));
    }).catch(() => false);
}

function buildCheckUrl(cfg) {
    const origin = new URL(cfg.login_url).origin;
    const fecha = new Date().toISOString().slice(0, 10);
    return origin + '/sport/games/byleague/3309/CONCACAF%20CUP' + fecha;
}

async function checkSessionInPage(page, url) {
    return page.evaluate(async (u) => {
        try {
            const opts = {
                method: 'HEAD',
                redirect: 'manual',
                credentials: 'include',
                cache: 'no-store',
            };
            let r = await fetch(u, opts);
            if (r.status === 405 || r.status === 501) {
                r = await fetch(u, { ...opts, method: 'GET' });
            }
            if (r.type === 'opaqueredirect') {
                return false;
            }
            if (r.type === 'basic' && (r.status === 200 || r.status === 204 || r.status === 304)) {
                return true;
            }
            return false;
        } catch (e) {
            return null;
        }
    }, url).catch(() => null);
}

async function probeSession(browser, url) {
    const probe = await browser.newPage();
    let status = 0;
    let location = '';
    const onResponse = (res) => {
        if (status === 0 && res.url() === url) {
            status = res.status();
            location = res.headers()['location'] || '';
        }
    };
    probe.on('response', onResponse);
    try {
        await probe.goto(url, { waitUntil: 'domcontentloaded', timeout: 30000 });

        // Redireccion dura a login => sin sesion.
        if (status >= 300 && status < 400 && /\/users\/login|\/auth\/login/i.test(location)) {
            return false;
        }

        // Si la pagina final muestra el formulario de login visible, tampoco hay sesion.
        if (await hasVisibleLoginForm(probe)) {
            return false;
        }

        // 404/500 no confirman sesion, pero tampoco son un redirect a login.
        return status === 0 || status === 200 || status === 204 || status === 304;
    } catch (e) {
        return false;
    } finally {
        probe.off('response', onResponse);
        await probe.close().catch(() => {});
    }
}

async function fillIfPresent(page, selector, value) {
    const el = await safe$(page, selector);
    if (!el) {
        return false;
    }
    try {
        await el.click({ clickCount: 3 });
        await page.type(selector, value, { delay: 25 });
        return true;
    } catch (e) {
        return false;
    }
}

async function tryAutoLogin(page, cfg) {
    if (!cfg.usuario || !cfg.clave) {
        return false;
    }
    log('Config con usuario/clave: intentando login automatico...');

    const oldUser = 'input[name="data[User][usuario]"]';
    const oldPass = 'input[name="data[User][contrasena]"]';
    const newUser = 'input[name="username"]';
    const newPass = 'input[name="password"]';

    const filledUser = await fillIfPresent(page, oldUser, cfg.usuario)
        || await fillIfPresent(page, newUser, cfg.usuario);
    const filledPass = await fillIfPresent(page, oldPass, cfg.clave)
        || await fillIfPresent(page, newPass, cfg.clave);

    if (!filledUser || !filledPass) {
        log('No se encontraron los campos de login; se espera login manual.');
        return false;
    }

    await page.keyboard.press('Enter').catch(() => {});
    await new Promise((r) => setTimeout(r, 4000));

    const codeInput = await safe$(page, 'input[name="codigo"]');
    if (codeInput) {
        if (cfg.totp_secret) {
            const code = totp(cfg.totp_secret);
            log('2FA detectado: enviando codigo TOTP ' + code);
            await codeInput.click({ clickCount: 3 }).catch(() => {});
            try {
                await page.type('input[name="codigo"]', code, { delay: 40 });
            } catch (e) { /* la pagina navego mientras se escribia */ }
            await page.keyboard.press('Enter').catch(() => {});
        } else {
            log('2FA detectado y sin totp_secret: escribe el codigo en la ventana.');
        }
    }
    return true;
}

async function waitForLogin(page, browser, cfg) {
    const deadline = Date.now() + Math.max(30, Number(cfg.login_timeout_sec) || 300) * 1000;
    const checkUrl = cfg.session_check_url || buildCheckUrl(cfg);
    let warned = false;
    let lastProbe = 0;

    while (Date.now() < deadline) {
        if (Date.now() - lastProbe > 3000) {
            lastProbe = Date.now();
            const state = await checkSessionInPage(page, checkUrl);
            if (state === true) {
                return true;
            }
            if (state === null && await probeSession(browser, checkUrl)) {
                return true;
            }
        }

        if (!warned && await page.evaluate(() => !!document.querySelector(
            'iframe[src*="challenges.cloudflare.com"], input[name="cf-turnstile-response"]'
        )).catch(() => false)) {
            log('Turnstile detectado: si no pasa solo, completalo en la ventana.');
            warned = true;
        }

        const codeInput = await safe$(page, 'input[name="codigo"]');
        if (codeInput && cfg.totp_secret) {
            const code = totp(cfg.totp_secret);
            log('Rellenando 2FA con TOTP...');
            await codeInput.click({ clickCount: 3 }).catch(() => {});
            try {
                await page.type('input[name="codigo"]', code, { delay: 40 });
            } catch (e) { /* la pagina navego mientras se escribia */ }
            await page.keyboard.press('Enter').catch(() => {});
        }

        await new Promise((r) => setTimeout(r, 2500));
    }
    return false;
}

async function exportSession(page) {
    let cookies = [];
    for (let i = 0; i < 3; i++) {
        try {
            cookies = await page.cookies('https://sellatuparley.com', 'https://old.sellatuparley.com');
            break;
        } catch (e) {
            try {
                cookies = await page.cookies();
                break;
            } catch (e2) {
                await new Promise((r) => setTimeout(r, 600));
            }
        }
    }

    let userAgent = '';
    for (let i = 0; i < 3; i++) {
        try {
            userAgent = await page.evaluate(() => navigator.userAgent);
            break;
        } catch (e) {
            await new Promise((r) => setTimeout(r, 600));
        }
    }

    const keep = cookies.filter((c) => /(^|\.)sellatuparley\.com$/i.test(c.domain.replace(/^\./, '')));
    const cookie = keep.map((c) => c.name + '=' + c.value).join('; ');
    const payload = {
        cookie,
        user_agent: userAgent,
        exported_at: new Date().toISOString(),
        source: 'pc01-local',
        final_url: page.url(),
        cookies: keep.map((c) => c.name),
    };
    fs.writeFileSync(SESSION_PATH, JSON.stringify(payload, null, 2), 'utf8');
    fs.chmodSync(SESSION_PATH, 0o600);
    return payload;
}

function summarizeScraper(out) {
    const count = (re) => (out.match(re) || []).length;
    return {
        leagues: count(/https:\/\/old\.sellatuparley\.com\/sport\/games\/byleague\//g),
        games: count(/\bML\b/g),
        unmatched: count(/REVISAR LOS EQUIPOS PARA INGRESAR JUEGO/g),
        http302: count(/HTTP 302/g),
        http403: count(/HTTP 403/g),
        readonly: out.includes('MODO SOLO LECTURA'),
    };
}

function runScraper(cfg) {
    const php = cfg.php_path;
    const scraper = path.join(DIR, cfg.scraper || 'logros_sella_2027.php');
    if (!fs.existsSync(php)) {
        log('PHP no encontrado: ' + php + '. Se omite el scraper.');
        return null;
    }
    if (!fs.existsSync(scraper)) {
        log('Scraper no encontrado: ' + scraper);
        return null;
    }
    log('Ejecutando scraper local: ' + scraper);
    const started = Date.now();
    let res;
    try {
        res = spawnSync(php, ['-d', 'max_execution_time=0', '-d', 'memory_limit=512M', scraper], {
            cwd: DIR,
            encoding: 'utf8',
            timeout: Number(cfg.scraper_timeout_ms) || 900000,
            maxBuffer: 8 * 1024 * 1024,
        });
    } catch (e) {
        log('Error ejecutando el scraper: ' + e.message);
        return null;
    }
    const ms = Date.now() - started;
    const out = (res.stdout || '') + (res.stderr || '');
    const tail = out.slice(-4000);
    const summary = summarizeScraper(out);
    log('Scraper terminado en ' + ms + ' ms · exit=' + res.status + ' · bytes=' + out.length);
    log('Resumen: ' + summary.leagues + ' ligas · ' + summary.games + ' lineas ML · '
        + summary.unmatched + ' sin equipo · HTTP 302=' + summary.http302
        + ' · HTTP 403=' + summary.http403
        + ' · solo lectura=' + (summary.readonly ? 'si' : 'NO'));
    if (tail.trim() !== '') {
        fs.appendFileSync(LOG_PATH, '--- salida scraper (cola) ---\n' + tail + '\n', 'utf8');
    }
    return { status: res.status, ms, tail, summary };
}

async function main() {
    const cfg = loadConfig();
    const browserPath = findBrowser();
    const timeoutArg = process.argv.find((a) => a.startsWith('--timeout='));
    if (timeoutArg) {
        cfg.login_timeout_sec = Number(timeoutArg.split('=')[1]) || cfg.login_timeout_sec;
    }
    if (flag('--headless')) {
        cfg.headless = true;
    }
    if (flag('--keep-open')) {
        cfg.keep_open = true;
    }

    fs.mkdirSync(PROFILE_DIR, { recursive: true });
    log('Navegador: ' + browserPath);
    log('Perfil: ' + PROFILE_DIR);
    log('Login: ' + cfg.login_url);

    const browser = await puppeteer.launch({
        executablePath: browserPath,
        headless: cfg.headless ? true : false,
        userDataDir: PROFILE_DIR,
        defaultViewport: null,
        args: [
            '--disable-blink-features=AutomationControlled',
            '--start-maximized',
            '--no-first-run',
            '--no-default-browser-check',
        ],
        ignoreDefaultArgs: ['--enable-automation'],
    });

    let browserClosed = false;
    try {
        if (flag('--check')) {
            const checkUrl = cfg.session_check_url || buildCheckUrl(cfg);
            const p = await browser.newPage();
            await p.goto(cfg.login_url, { waitUntil: 'domcontentloaded', timeout: 60000 });
            const inPage = await checkSessionInPage(p, checkUrl);
            const tab = await probeSession(browser, checkUrl);
            log('Check sesion: inpage=' + inPage + ' · tab=' + tab + ' · ' + checkUrl);
            return;
        }

        const pages = await browser.pages();
        const page = pages.length > 0 ? pages[0] : await browser.newPage();
        await page.evaluateOnNewDocument(() => {
            Object.defineProperty(navigator, 'webdriver', { get: () => undefined });
        });
        await page.setViewport({ width: 1366, height: 900 }).catch(() => {});

        await page.goto(cfg.login_url, { waitUntil: 'domcontentloaded', timeout: 60000 });
        await new Promise((r) => setTimeout(r, 1500));

        if (flag('--probe')) {
            const title = await page.title();
            const hasForm = await hasLoginForm(page);
            log('Probe: url=' + page.url() + ' · title=' + title + ' · login_form=' + (hasForm ? 'si' : 'no'));
            return;
        }

        const checkUrl = cfg.session_check_url || buildCheckUrl(cfg);
        const initial = await checkSessionInPage(page, checkUrl);
        if (initial !== true) {
            log('No hay sesion activa. Inicia sesion en la ventana de Chrome (si no ves el formulario, pulsa "Iniciar Sesion").');
            await tryAutoLogin(page, cfg);
        } else {
            log('Sesion ya activa en el perfil.');
        }

        const ok = await waitForLogin(page, browser, cfg);
        if (!ok) {
            log('No se detecto la sesion antes del tiempo limite. Vuelve a ejecutar el .bat.');
            return;
        }

        const session = await exportSession(page);
        log('Sesion exportada: ' + session.cookie.split(';').length + ' cookies ['
            + (session.cookies || []).join(', ') + '] · ' + SESSION_PATH);
        log('Sesion final_url: ' + (session.final_url || '—'));
        log('User-Agent: ' + session.user_agent);

        // Ya no se necesita el navegador: se cierra antes de lanzar el scraper.
        if (!cfg.keep_open) {
            await browser.close().catch(() => {});
            browserClosed = true;
            log('Chrome cerrado.');
        }

        if (cfg.run_scraper && !flag('--login-only')) {
            runScraper(cfg);
        } else {
            log('Scraper omitido (--login-only o run_scraper=false).');
        }
    } finally {
        if (!cfg.keep_open && !browserClosed) {
            await browser.close().catch(() => {});
            log('Chrome cerrado.');
        } else if (cfg.keep_open) {
            log('Chrome queda abierto (--keep-open).');
        }
    }
}

main().catch((e) => {
    console.error('Error: ' + (e && e.stack ? e.stack : e));
    try {
        fs.appendFileSync(LOG_PATH, '[' + new Date().toISOString() + '] ERROR ' + (e && e.stack ? e.stack : e) + '\n', 'utf8');
    } catch (_) { /* noop */ }
    process.exit(1);
});
