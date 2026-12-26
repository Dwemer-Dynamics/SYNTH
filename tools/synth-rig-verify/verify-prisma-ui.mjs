#!/usr/bin/env node
/**
 * SYNTH PrismaUI Automated Verification Harness (Zero-Dependency CDP / Headless Chromium)
 *
 * Exercises every PrismaUI view and critical CHIM 4 parity invariant in a real headless
 * Chromium/Edge browser without requiring npm packages:
 *   1. Master Menu (12-tile grid, Player/Settings header, HUD Layout)
 *   2. NPC Wheel + 8 bottom switches (#npc-switches) + base64 portrait (menuPortrait)
 *      - Zero bounding-box overlaps at 1920x1080, 1280x720, and 640x360 (720p @ 200% scale)
 *      - Crisp 4x2 grid, zero [role=switch]::before leak, naturalWidth > 0 portrait
 *      - Zero "New Portrait" / "Update Portrait" buttons anywhere in index.html
 *   3. Interact Dialog (#interact-dialog) — 1:1 CHIM 4 parity
 *      - Describe What You Do, 300+ item searchable picker, Amount, Compare/Give only for transferable items
 *      - Zero invented default Quick Actions shown even if native sends legacy actions
 *   4. Chatbox (Scene drawer, NPCs, Scene Note, Narrator, Mode/Speech/Mood, PipVision without portrait button)
 *   5. Utilities (6 Fallout cards including Build Map Tiles)
 *   6. Create Character (form fields, Generate, Save, Spawn)
 *   7. Background Life + Terrain Map (life_map.js canvas + CSP img-src)
 *   8. Diaries (diarist roster + entries)
 *   9. Settings, Profiles & NPC Editor (config_manager.html)
 *  10. Plugins (plugins.html), Recent Context (recent.html), Status HUD (status_hud.html), Confirmation (confirmation.html)
 *  11. In-Game Browser (browser.html): explicit CSP allowing http://127.0.0.1:*, Player & Server Home framing,
 *      zero CSP violations, and immunity to harmless frame-ancestors warnings.
 *
 * Usage:
 *   node tools/synth-rig-verify/verify-prisma-ui.mjs [--out-dir <dir>] [--browser <path>] [--keep-screenshots]
 */

import fs from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { fileURLToPath, pathToFileURL } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const REPO_ROOT = path.resolve(__dirname, '..', '..');
const VIEWS_DIR = path.join(REPO_ROOT, 'client', 'Data', 'PrismaUI', 'views', 'SYNTH');

function parseArgs(argv) {
    const opts = {
        outDir: path.join(os.tmpdir(), `synth-rig-verify-${Date.now()}`),
        browser: process.env.SYNTH_CHROME_PATH || '',
        screenshots: true,
    };
    for (let i = 0; i < argv.length; i += 1) {
        const arg = argv[i];
        if (arg === '--out-dir' && argv[i + 1]) {
            opts.outDir = path.resolve(argv[++i]);
        } else if (arg === '--browser' && argv[i + 1]) {
            opts.browser = argv[++i];
        } else if (arg === '--no-screenshots') {
            opts.screenshots = false;
        } else if (arg === '--help' || arg === '-h') {
            console.log('Usage: node tools/synth-rig-verify/verify-prisma-ui.mjs [--out-dir <dir>] [--browser <path>] [--no-screenshots]');
            process.exit(0);
        }
    }
    return opts;
}

function findBrowser(explicitPath) {
    if (explicitPath) {
        if (fs.existsSync(explicitPath)) return explicitPath;
        throw new Error(`Browser not found at --browser / SYNTH_CHROME_PATH: ${explicitPath}`);
    }
    const candidates = [
        // Windows Chrome & Edge
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
        path.join(process.env.LOCALAPPDATA || '', 'Google', 'Chrome', 'Application', 'chrome.exe'),
        path.join(process.env.LOCALAPPDATA || '', 'Microsoft', 'Edge', 'Application', 'msedge.exe'),
        // WSL / Linux
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/usr/bin/google-chrome',
        '/usr/bin/google-chrome-stable',
        '/usr/bin/microsoft-edge',
        '/mnt/c/Program Files/Google/Chrome/Application/chrome.exe',
        '/mnt/c/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
        '/mnt/c/Program Files/Microsoft/Edge/Application/msedge.exe',
        // macOS
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
        '/Applications/Microsoft Edge.app/Contents/MacOS/Microsoft Edge',
    ].filter(Boolean);

    for (const candidate of candidates) {
        if (fs.existsSync(candidate)) return candidate;
    }
    throw new Error(
        'No Chromium/Chrome/Edge binary found. Install Chrome/Edge/Chromium or set SYNTH_CHROME_PATH=<path>.'
    );
}

function assert(condition, message) {
    if (!condition) throw new Error(message);
}

function boxesOverlap(a, b, tolerance = 0.5) {
    return (
        a.left < b.right - tolerance &&
        b.left < a.right - tolerance &&
        a.top < b.bottom - tolerance &&
        b.top < a.bottom - tolerance
    );
}

// ---- Minimal Zero-Dependency Chrome DevTools Protocol Client ----
class CdpClient {
    constructor(wsUrl) {
        this.wsUrl = wsUrl;
        this.ws = null;
        this.nextId = 1;
        this.pending = new Map();
        this.listeners = new Map();
    }

    async connect() {
        await new Promise((resolve, reject) => {
            const ws = new WebSocket(this.wsUrl);
            this.ws = ws;
            ws.addEventListener('open', () => resolve());
            ws.addEventListener('error', (err) => reject(new Error(`CDP WebSocket error: ${err?.message || err}`)));
            ws.addEventListener('message', (event) => {
                const msg = JSON.parse(String(event.data));
                if (msg.id && this.pending.has(msg.id)) {
                    const { resolve: res, reject: rej } = this.pending.get(msg.id);
                    this.pending.delete(msg.id);
                    if (msg.error) rej(new Error(`CDP ${msg.error.code}: ${msg.error.message}`));
                    else res(msg.result);
                } else if (msg.method) {
                    const handlers = this.listeners.get(msg.method);
                    if (handlers) for (const fn of handlers) fn(msg.params);
                }
            });
            ws.addEventListener('close', () => {
                for (const { reject: rej } of this.pending.values()) rej(new Error('CDP socket closed'));
                this.pending.clear();
            });
        });
    }

    on(method, fn) {
        if (!this.listeners.has(method)) this.listeners.set(method, []);
        this.listeners.get(method).push(fn);
    }

    send(method, params = {}) {
        const id = this.nextId++;
        return new Promise((resolve, reject) => {
            this.pending.set(id, { resolve, reject });
            this.ws.send(JSON.stringify({ id, method, params }));
        });
    }

    async evalJs(expression) {
        const res = await this.send('Runtime.evaluate', {
            expression,
            awaitPromise: true,
            returnByValue: true,
        });
        if (res.exceptionDetails) {
            const desc = res.exceptionDetails.exception?.description || res.exceptionDetails.text || 'JS exception';
            throw new Error(`Page eval failed: ${desc}`);
        }
        return res.result?.value;
    }

    async setViewport(width, height) {
        await this.send('Emulation.setDeviceMetricsOverride', {
            width,
            height,
            deviceScaleFactor: 1,
            mobile: false,
        });
    }

    async navigate(url) {
        const loaded = new Promise((resolve) => {
            const handler = () => resolve();
            const list = this.listeners.get('Page.loadEventFired') || [];
            list.push(handler);
            this.listeners.set('Page.loadEventFired', list);
        });
        await this.send('Page.navigate', { url });
        await loaded;
        // Let deferred scripts and initial layout settle.
        await new Promise((r) => setTimeout(r, 120));
    }

    async screenshot(filePath) {
        const { data } = await this.send('Page.captureScreenshot', { format: 'png' });
        fs.mkdirSync(path.dirname(filePath), { recursive: true });
        fs.writeFileSync(filePath, Buffer.from(data, 'base64'));
    }

    async clickElement(selector) {
        await this.send('Page.bringToFront');
        const box = await this.evalJs(`(() => {
            const el = document.querySelector(${JSON.stringify(selector)});
            if (!el) return null;
            el.scrollIntoView({ block: 'center', inline: 'center' });
            const r = el.getBoundingClientRect();
            return { x: r.left + r.width / 2, y: r.top + r.height / 2, w: r.width, h: r.height };
        })()`);
        if (!box || box.w === 0 || box.h === 0) throw new Error(`Element not clickable: ${selector}`);
        await this.send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: box.x, y: box.y });
        await this.send('Input.dispatchMouseEvent', { type: 'mousePressed', x: box.x, y: box.y, button: 'left', clickCount: 1 });
        await this.send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: box.x, y: box.y, button: 'left', clickCount: 1 });
    }

    close() {
        try {
            this.ws?.close();
        } catch {
            // ignore
        }
    }
}

async function launchBrowser(browserPath) {
    const userDataDir = fs.mkdtempSync(path.join(os.tmpdir(), 'synth-cdp-profile-'));
    const args = [
        '--headless=new',
        '--disable-gpu',
        '--no-first-run',
        '--no-default-browser-check',
        '--allow-file-access-from-files',
        '--disable-background-networking',
        '--disable-extensions',
        '--remote-debugging-port=0',
        `--user-data-dir=${userDataDir}`,
        'about:blank',
    ];
    if (process.platform === 'linux') {
        args.push('--no-sandbox', '--disable-dev-shm-usage');
    }

    const proc = spawn(browserPath, args, { stdio: ['ignore', 'pipe', 'pipe'] });
    const port = await new Promise((resolve, reject) => {
        let stderrBuf = '';
        let settled = false;
        const done = (value, isErr = false) => {
            if (settled) return;
            settled = true;
            clearTimeout(timer);
            clearInterval(portPoll);
            if (isErr) reject(value);
            else resolve(value);
        };
        const timer = setTimeout(() => {
            done(new Error(`Timed out waiting for DevTools port from ${browserPath}. Stderr:\n${stderrBuf}`), true);
        }, 15000);
        // Windows GUI Chrome often skips stderr output and writes DevToolsActivePort instead.
        const portFile = path.join(userDataDir, 'DevToolsActivePort');
        const portPoll = setInterval(() => {
            try {
                if (!fs.existsSync(portFile)) return;
                const firstLine = fs.readFileSync(portFile, 'utf8').split(/\r?\n/)[0].trim();
                if (/^\d+$/.test(firstLine)) done(Number(firstLine));
            } catch {
                // file still being written
            }
        }, 100);

        proc.stderr.on('data', (chunk) => {
            stderrBuf += chunk.toString('utf8');
            const match = stderrBuf.match(/DevTools listening on ws:\/\/127\.0\.0\.1:(\d+)\//);
            if (match) done(Number(match[1]));
        });
        proc.on('error', (err) => done(err, true));
        proc.on('exit', (code) => {
            done(new Error(`Browser exited early with code ${code}. Stderr:\n${stderrBuf}`), true);
        });
    });

    const targets = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
    const pageTarget = targets.find((t) => t.type === 'page' && t.webSocketDebuggerUrl);
    if (!pageTarget) throw new Error('No page target found in headless browser');

    const cdp = new CdpClient(pageTarget.webSocketDebuggerUrl);
    await cdp.connect();
    await cdp.send('Page.enable');
    await cdp.send('Runtime.enable');
    await cdp.send('DOM.enable');

    return {
        cdp,
        close: async () => {
            cdp.close();
            try {
                proc.kill();
            } catch {
                // ignore
            }
            await new Promise((r) => setTimeout(r, 250));
            try {
                fs.rmSync(userDataDir, { recursive: true, force: true });
            } catch {
                // ignore Windows profile lock cleanup race
            }
        },
    };
}

// Ephemeral mock local SYNTH web server for browser.html iframe framing + BGL tiles
async function startMockServer() {
    const server = http.createServer((req, res) => {
        const url = new URL(req.url, 'http://127.0.0.1');
        if (url.pathname === '/synth/ui/' || url.pathname === '/synth/ui') {
            res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
            res.end('<!doctype html><html><head><title>SYNTH Server Home</title></head><body style="background:#111;color:#18ff62;font-family:sans-serif;padding:24px;"><h1>SYNTH Server Home</h1><p>In-game frame loaded cleanly.</p></body></html>');
            return;
        }
        if (url.pathname === '/synth/ui/configuration') {
            res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
            res.end(`<!doctype html><html><head><title>SYNTH Player</title></head><body style="background:#111;color:#18ff62;font-family:sans-serif;padding:24px;"><h1>Player Configuration</h1><p>Tab: ${url.searchParams.get('tab') || ''}</p></body></html>`);
            return;
        }
        res.writeHead(404, { 'Content-Type': 'text/plain' });
        res.end('Not found');
    });

    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const { port } = server.address();
    return {
        baseUrl: `http://127.0.0.1:${port}/synth`,
        close: () => new Promise((resolve) => server.close(resolve)),
    };
}

async function runSuite() {
    const opts = parseArgs(process.argv.slice(2));
    const browserPath = findBrowser(opts.browser);
    console.log(`[synth-rig-verify] Browser: ${browserPath}`);
    console.log(`[synth-rig-verify] Views:   ${VIEWS_DIR}`);
    if (opts.screenshots) {
        fs.mkdirSync(opts.outDir, { recursive: true });
        console.log(`[synth-rig-verify] Output:  ${opts.outDir}`);
    }

    const mockServer = await startMockServer();
    const { cdp, close: closeBrowser } = await launchBrowser(browserPath);

    const results = [];
    let currentErrors = [];
    let currentCspViolations = [];

    cdp.on('Runtime.exceptionThrown', (params) => {
        const text = params.exceptionDetails?.exception?.description || params.exceptionDetails?.text || 'Uncaught exception';
        currentErrors.push(text);
    });
    cdp.on('Runtime.consoleAPICalled', (params) => {
        if (params.type === 'error') {
            const text = (params.args || []).map((a) => a.value ?? a.description ?? '').join(' ');
            currentErrors.push(`console.error: ${text}`);
        }
    });

    const snap = async (name) => {
        if (!opts.screenshots) return;
        await cdp.screenshot(path.join(opts.outDir, name));
    };

    const runCheck = async (name, fn) => {
        currentErrors = [];
        currentCspViolations = [];
        try {
            await fn();
            if (currentErrors.length > 0) {
                throw new Error(`Console/runtime errors during ${name}:\n  - ${currentErrors.join('\n  - ')}`);
            }
            results.push({ name, ok: true });
            console.log(`  PASS  ${name}`);
        } catch (err) {
            results.push({ name, ok: false, error: err.message });
            console.error(`  FAIL  ${name}: ${err.message}`);
        }
    };

    const viewUrl = (file) => pathToFileURL(path.join(VIEWS_DIR, file)).href;

    try {
        await cdp.setViewport(1920, 1080);

        // ---- Load index.html with complete mock native bridge ----
        await cdp.navigate(viewUrl('index.html'));
        const indexInit = await cdp.evalJs(`(() => {
            window.__commands = [];
            window.__csp = [];
            window.addEventListener('securitypolicyviolation', e => {
                window.__csp.push({ effectiveDirective: e.effectiveDirective, violatedDirective: e.violatedDirective, blockedURI: e.blockedURI });
            });
            window.synthCommand = (raw) => {
                const msg = JSON.parse(raw);
                window.__commands.push(msg);
                return true;
            };
            // Generate a real 64x64 baseline JPEG base64 via Canvas for menuPortrait testing
            const c = document.createElement('canvas');
            c.width = 64;
            c.height = 64;
            const ctx = c.getContext('2d');
            ctx.fillStyle = '#1b3a24';
            ctx.fillRect(0, 0, 64, 64);
            ctx.fillStyle = '#3cff82';
            ctx.beginPath();
            ctx.arc(32, 24, 14, 0, Math.PI * 2);
            ctx.fill();
            ctx.fillRect(16, 40, 32, 22);
            const dataUrl = c.toDataURL('image/jpeg', 0.85);
            window.__samplePortraitB64 = dataUrl.split(',')[1];
            // Capture internal page nonce via probe
            window.synthReceive(JSON.stringify({ version: 1, type: 'probe', nonce: '1' }));
            const ready = window.__commands.find(m => m.action === 'ready');
            window.__page = ready ? ready.page : '';
            window.__openSeq = 10;
            window.__sendToPage = (payload) => {
                window.synthReceive(JSON.stringify({ version: 1, page: window.__page, ...payload }));
            };
            // Check theme.js dynamic <style id="synth-theme-game"> injection with ZERO CSP violations
            window.__themeOk = window.synthTheme('255, 176, 0');
            const themeStyle = document.getElementById('synth-theme-game');
            const computedHue = getComputedStyle(document.documentElement).getPropertyValue('--synth-hue').trim();
            return {
                page: window.__page,
                portraitLen: window.__samplePortraitB64.length,
                cspMeta: document.querySelector('meta[http-equiv="Content-Security-Policy"]')?.content || '',
                themeOk: window.__themeOk,
                themeStyleText: themeStyle ? themeStyle.textContent : '',
                computedHue,
                cspViolations: window.__csp.slice(),
            };
        })()`);
        assert(indexInit.page, 'Failed to capture page nonce from index.html probe');
        assert(indexInit.cspMeta.includes("img-src 'self'"), `index.html CSP missing img-src 'self': ${indexInit.cspMeta}`);
        assert(indexInit.cspMeta.includes("style-src 'self' 'unsafe-inline'"), `index.html CSP missing style-src 'unsafe-inline': ${indexInit.cspMeta}`);
        assert(indexInit.themeOk && indexInit.themeStyleText.includes('255, 176, 0') && indexInit.computedHue.includes('255'),
            `theme.js failed on index.html (hue=${indexInit.computedHue})`);
        assert(indexInit.cspViolations.length === 0, `CSP violations on index.html: ${JSON.stringify(indexInit.cspViolations)}`);
        // Reset theme to default Pip-Boy green for screenshots
        await cdp.evalJs(`window.synthTheme('26, 255, 128');`);

        // ---- 1. Master Menu ----
        await runCheck('1. Master Menu (fixed 12-tile grid, HUD Layout collapsed by default, Utilities wrench)', async () => {
            const info = await cdp.evalJs(`(() => {
                // Seed localStorage as if a previous run had left hud-layout open, then verify it STILL starts collapsed!
                try { localStorage.setItem('synth_details_hud-layout', '1'); } catch {}
                const opening = String(++window.__openSeq);
                window.__masterOpening = opening;
                window.__sendToPage({
                    type: 'masterMenuSetState',
                    opening,
                    generation: '1',
                    token: 'tok-master-1',
                    modVersion: '0.9.0-rig',
                    server: true,
                    npc: {
                        name: 'Piper Wright',
                        race: 'Human',
                        location: 'Diamond City Market',
                        managed: true,
                        active: true,
                        dead: false,
                        follower: true,
                        wheelSwitches: true,
                    },
                    capabilities: [
                        'chat', 'settings', 'characterCreator', 'itemNpc',
                        'diary.player', 'diary.narrator', 'diary.npc',
                        'backgroundLife', 'lifeDashboard', 'placeUtilities', 'voiceUtilities',
                        'initializeUtilities', 'locationUtilities', 'mapTiles', 'questStopUtilities',
                        'browserHome', 'serverPlayer', 'plugins', 'contextCorner', 'infoHudCorner', 'infoHud',
                        'npcDiary', 'npcUpdate', 'npcWait', 'npcFollow', 'npcDeactivate',
                        'profileRefresh'
                    ]
                });
                // Reply to automatic hudCorners request
                const hudCmd = [...window.__commands].reverse().find(m => m.action === 'hudCorners');
                if (hudCmd) {
                    window.__sendToPage({
                        type: 'hudCorners',
                        opening,
                        generation: '1',
                        token: 'tok-master-1',
                        request: hudCmd.request,
                        status: 'ready',
                        contextCorner: 1,
                        infoHudCorner: 0,
                        recentContext: true,
                    });
                }
                // Show master menu (wheel opens first when aiming at an NPC; switch to Master Menu)
                document.getElementById('npc-wheel-menu').click();
                const hudDetails = document.getElementById('hud-layout');
                const hudCollapsedByDefault = hudDetails ? !hudDetails.open : false;
                if (hudDetails) hudDetails.open = true;
                const utilBtn = document.getElementById('utilities-button');
                const serverEl = document.getElementById('master-menu-server');
                return {
                    masterHidden: document.getElementById('master-modal').hidden,
                    wheelHidden: document.getElementById('npc-wheel').hidden,
                    serverText: serverEl ? serverEl.textContent.trim() : '',
                    serverOffline: serverEl ? serverEl.classList.contains('offline') : true,
                    tiles: Array.from(document.querySelectorAll('#shortcuts .setting-btn')).map(b => b.textContent.trim()),
                    hasSettingsBtn: Boolean(document.getElementById('master-settings-button')),
                    hasPlayerBtn: Boolean(document.getElementById('player-button')),
                    hudHidden: hudDetails ? hudDetails.hidden : true,
                    hudCollapsedByDefault,
                    utilHelp: utilBtn ? utilBtn.dataset.help : '',
                    utilIcon: utilBtn ? (utilBtn.querySelector('path')?.getAttribute('d') || '') : '',
                    contextCornerVal: document.getElementById('contextCorner')?.value,
                    infoHudCornerVal: document.getElementById('infoHudCorner')?.value,
                };
            })()`);
            assert(!info.masterHidden, 'Master Menu should be visible');
            assert(info.serverText === 'Connected' && !info.serverOffline, `Expected Connected state, got '${info.serverText}' (offline=${info.serverOffline})`);
            assert(info.tiles.length === 12, `Expected 12 Master Menu tiles, got ${info.tiles.length}: ${info.tiles.join(', ')}`);
            assert(info.hasSettingsBtn, 'Master Menu missing Settings header button');
            assert(info.hasPlayerBtn, 'Master Menu missing Player header button');
            assert(!info.hudHidden, 'HUD Layout details should be visible');
            assert(info.hudCollapsedByDefault, 'HUD Layout should start collapsed by default');
            assert(info.utilHelp.includes('Initialize SYNTH') && info.utilHelp.includes('map tiles'), `Utilities help copy stale: ${info.utilHelp}`);
            assert(info.utilIcon.startsWith('M20 4l-4 4'), `Utilities tile icon should be wrench path, got: ${info.utilIcon}`);
            assert(info.contextCornerVal === '1' && info.infoHudCornerVal === '0', 'HUD corner values mismatch');
            await snap('01-master-menu.png');

            // Verify Chat & Interact disabled (not hidden) for an inactive NPC, plus Not connected boolean server state
            const inactiveCheck = await cdp.evalJs(`(() => {
                const opening = String(++window.__openSeq);
                window.__sendToPage({
                    type: 'masterMenuSetState',
                    opening,
                    generation: '1',
                    token: 'tok-master-inactive',
                    modVersion: '0.9.0-rig',
                    server: false,
                    openMaster: true,
                    npc: {
                        name: 'Settler',
                        race: 'Human',
                        location: 'Sanctuary Hills',
                        managed: true,
                        active: false,
                        dead: false,
                        follower: false,
                        wheelSwitches: false,
                    },
                    capabilities: [
                        'chat', 'settings', 'characterCreator', 'itemNpc',
                        'diary.player', 'diary.narrator', 'diary.npc',
                        'backgroundLife', 'lifeDashboard', 'placeUtilities', 'voiceUtilities',
                        'initializeUtilities', 'locationUtilities', 'mapTiles', 'questStopUtilities',
                        'browserHome', 'serverPlayer', 'plugins', 'contextCorner', 'infoHudCorner', 'infoHud',
                        'npcActivate'
                    ]
                });
                const tiles = Array.from(document.querySelectorAll('#shortcuts .setting-btn'));
                const chatTile = document.getElementById('synth-chat-button');
                const interactTile = document.getElementById('interact-button');
                const offlineEl = document.getElementById('master-menu-server');
                const offlineText = offlineEl ? offlineEl.textContent.trim() : '';
                const offlineClass = offlineEl ? offlineEl.classList.contains('offline') : false;
                // Also verify NPC Wheel keeps all 6 core slots with aria-disabled="true" for unavailable slots!
                document.getElementById('target').click();
                const visibleMainSlots = Array.from(document.querySelectorAll('#npc-wheel .npc-slot:not([data-other]):not([hidden])'));
                const disabledMainSlots = visibleMainSlots.filter(s => s.getAttribute('aria-disabled') === 'true');
                // Restore active Piper session for subsequent tests
                const op2 = String(++window.__openSeq);
                window.__masterOpening = op2;
                window.__sendToPage({
                    type: 'masterMenuSetState',
                    opening: op2,
                    generation: '1',
                    token: 'tok-master-1',
                    modVersion: '0.9.0-rig',
                    server: true,
                    openMaster: true,
                    npc: {
                        name: 'Piper Wright',
                        race: 'Human',
                        location: 'Diamond City Market',
                        managed: true,
                        active: true,
                        dead: false,
                        follower: true,
                        wheelSwitches: true,
                    },
                    capabilities: [
                        'chat', 'settings', 'characterCreator', 'itemNpc',
                        'diary.player', 'diary.narrator', 'diary.npc',
                        'backgroundLife', 'lifeDashboard', 'placeUtilities', 'voiceUtilities',
                        'initializeUtilities', 'locationUtilities', 'mapTiles', 'questStopUtilities',
                        'browserHome', 'serverPlayer', 'plugins', 'contextCorner', 'infoHudCorner', 'infoHud',
                        'npcDiary', 'npcUpdate', 'npcWait', 'npcFollow', 'npcDeactivate',
                        'profileRefresh'
                    ]
                });
                return {
                    tileCount: tiles.length,
                    chatDisabled: Boolean(chatTile && chatTile.disabled),
                    interactDisabled: Boolean(interactTile && interactTile.disabled),
                    offlineText,
                    offlineClass,
                    wheelSlotCount: visibleMainSlots.length,
                    wheelDisabledCount: disabledMainSlots.length,
                };
            })()`);
            assert(inactiveCheck.tileCount === 12, `Inactive NPC Master Menu collapsed to ${inactiveCheck.tileCount} tiles (expected 12)`);
            assert(inactiveCheck.chatDisabled && inactiveCheck.interactDisabled, 'Chat & Interact tiles should be disabled for inactive NPC');
            assert(inactiveCheck.offlineText === 'Not connected' && inactiveCheck.offlineClass, `Expected Not connected offline state, got '${inactiveCheck.offlineText}' (offline=${inactiveCheck.offlineClass})`);
            assert(inactiveCheck.wheelSlotCount === 6, `Inactive NPC Wheel collapsed to ${inactiveCheck.wheelSlotCount} sectors (expected 6)`);
            assert(inactiveCheck.wheelDisabledCount === 5, `Expected 5 disabled sectors on inactive NPC Wheel, got ${inactiveCheck.wheelDisabledCount}`);
        });

        // ---- 2. NPC Wheel + 8 bottom switches + portrait + zero New Portrait ----
        await runCheck('2. NPC Wheel (#npc-switches 4x2, zero overlaps at 1080p/720p/360p, portrait, zero New Portrait)', async () => {
            await cdp.evalJs(`(() => {
                document.getElementById('target').click();
                const opening = window.__masterOpening;
                const swCmd = [...window.__commands].reverse().find(m => m.action === 'wheelSettings');
                if (swCmd) {
                    window.__sendToPage({
                        type: 'wheelSettings',
                        opening,
                        generation: '1',
                        token: 'tok-master-1',
                        request: swCmd.request,
                        key: '',
                        ok: true,
                        wheel: {
                            'bgl.enabled': { on: true, inherited: false, reason: '', expected: '1' },
                            'diary.auto.enabled': { on: true, inherited: true, reason: '', expected: '1' },
                            'dynamic_profile': { on: false, inherited: false, reason: '', expected: '0' },
                            'dialogue.private_thoughts.enabled': { on: true, inherited: false, reason: '', expected: '1' },
                            'memory.middle_term.enabled': { on: true, inherited: true, reason: '', expected: '1' },
                            'memory.compact_scene_history': { on: false, inherited: true, reason: '', expected: '0' },
                            'individual_memory_enabled': { on: true, inherited: false, reason: '', expected: '1' },
                            'dialogue.auto_greeting.enabled': { on: false, inherited: false, reason: '', expected: '0' },
                        }
                    });
                }
                // Deliver base64 portrait via menuPortrait
                window.__sendToPage({
                    type: 'menuPortrait',
                    opening,
                    generation: '1',
                    token: 'tok-master-1',
                    rid: 1,
                    request: 1,
                    jpeg_base64: window.__samplePortraitB64,
                });
                // Also mark interact available for next test
                window.__sendToPage({
                    type: 'interactState',
                    opening,
                    generation: '1',
                    token: 'tok-master-1',
                    state: 'available',
                });
            })()`);
            // Wait for image decode
            await new Promise((r) => setTimeout(r, 150));

            for (const vp of [
                { label: '1920x1080', w: 1920, h: 1080, snapName: '02-npc-wheel-1080p.png' },
                { label: '1280x720', w: 1280, h: 720, snapName: '02b-npc-wheel-720p.png' },
                { label: '640x360 (720p @ 200%)', w: 640, h: 360, snapName: '02c-npc-wheel-360p.png' },
            ]) {
                await cdp.setViewport(vp.w, vp.h);
                await new Promise((r) => setTimeout(r, 80));
                const metrics = await cdp.evalJs(`(() => {
                    const rect = (el) => {
                        const r = el.getBoundingClientRect();
                        return { left: r.left, top: r.top, right: r.right, bottom: r.bottom, width: r.width, height: r.height };
                    };
                    const wheel = document.getElementById('npc-wheel');
                    const ring = wheel.querySelector('.npc-wheel-ring');
                    const rr = ring.getBoundingClientRect();
                    const cx = rr.left + rr.width / 2;
                    const cy = rr.top + rr.height / 2;
                    const rIn = (117 / 400) * rr.width;
                    const rOut = (183 / 400) * rr.width;
                    const ringClearance = (r) => {
                        const closestX = Math.max(r.left, Math.min(cx, r.right));
                        const closestY = Math.max(r.top, Math.min(cy, r.bottom));
                        const minDist = Math.hypot(closestX - cx, closestY - cy);
                        const farthestX = Math.max(Math.abs(r.left - cx), Math.abs(r.right - cx));
                        const farthestY = Math.max(Math.abs(r.top - cy), Math.abs(r.bottom - cy));
                        const maxDist = Math.hypot(farthestX, farthestY);
                        return {
                            innerClear: Number((minDist - rIn).toFixed(2)),
                            outerClear: Number((rOut - maxDist).toFixed(2)),
                        };
                    };
                    const measureVisibleSlots = () => Array.from(wheel.querySelectorAll('.npc-slot:not([hidden])')).map(slot => {
                        const span = slot.querySelector('span');
                        const svg = slot.querySelector('svg');
                        const wasSelected = slot.classList.contains('is-selected');
                        slot.classList.remove('is-selected');
                        const spanUnsel = ringClearance(span.getBoundingClientRect());
                        const svgUnsel = ringClearance(svg.getBoundingClientRect());
                        const fontSizePx = parseFloat(getComputedStyle(span).fontSize) || 0;
                        slot.classList.add('is-selected');
                        const spanSel = ringClearance(span.getBoundingClientRect());
                        const svgSel = ringClearance(svg.getBoundingClientRect());
                        slot.classList.toggle('is-selected', wasSelected);
                        return { slot: slot.dataset.slot, label: span.textContent.trim(), fontSizePx, spanUnsel, spanSel, svgUnsel, svgSel };
                    });
                    const mainSlotClearance = measureVisibleSlots();
                    // Also check the Other sub-ring sector clearance, then restore main ring with TALK selected.
                    wheel.querySelector('[data-slot="other"]').click();
                    const otherSlotClearance = measureVisibleSlots();
                    wheel.querySelector('[data-slot="back"]').click();
                    const talkBtn = wheel.querySelector('[data-slot="talk"]');
                    talkBtn.focus();
                    talkBtn.dispatchEvent(new MouseEvent('mouseenter', { bubbles: true }));

                    const caption = wheel.querySelector('.npc-wheel-caption');
                    const switches = document.getElementById('npc-switches');
                    const hints = wheel.querySelector('.npc-wheel-hints');
                    const rule = wheel.querySelector('.npc-wheel-rule');
                    const switchBtns = Array.from(switches.querySelectorAll('button[data-key]'));
                    const img = wheel.querySelector('.npc-wheel-portrait img');
                    const portraitForbidden = [
                        document.getElementById('npc-wheel-refresh'),
                        document.getElementById('chat-vision-portrait'),
                        document.querySelector('[data-advanced="visionPortrait"]'),
                    ].filter(Boolean).length;
                    const badButtonTexts = Array.from(document.querySelectorAll('button'))
                        .map(b => b.textContent.trim())
                        .filter(t => /new portrait|update portrait/i.test(t));

                    return {
                        wheelHidden: wheel.hidden,
                        hasSwitchesClass: wheel.classList.contains('has-switches'),
                        switchesHidden: switches.hidden,
                        ruleDisplay: getComputedStyle(rule).display,
                        ring: rect(ring),
                        caption: rect(caption),
                        switches: rect(switches),
                        hints: rect(hints),
                        mainSlotClearance,
                        otherSlotClearance,
                        switchCount: switchBtns.length,
                        switchRects: switchBtns.map(b => rect(b)),
                        switchBeforeContents: switchBtns.map(b => getComputedStyle(b, '::before').content),
                        switchDisplays: switchBtns.map(b => getComputedStyle(b).display),
                        portraitPresent: Boolean(img),
                        portraitComplete: Boolean(img && img.complete),
                        portraitNaturalWidth: img ? img.naturalWidth : 0,
                        portraitNaturalHeight: img ? img.naturalHeight : 0,
                        portraitForbidden,
                        badButtonTexts,
                    };
                })()`);

                assert(!metrics.wheelHidden, `${vp.label}: NPC wheel is hidden`);
                assert(metrics.hasSwitchesClass && !metrics.switchesHidden, `${vp.label}: #npc-switches not visible`);
                assert(metrics.ruleDisplay === 'none', `${vp.label}: .npc-wheel-rule must be display:none when .has-switches is active`);
                // Assert readable wheel label font sizes AND ring-radius clearance (vp uses { w, h })
                const minFontPx = vp.h >= 1000 ? 13.5 : vp.h >= 700 ? 9.5 : 7.5;
                for (const [ringLabel, list] of [['main', metrics.mainSlotClearance], ['other', metrics.otherSlotClearance]]) {
                    assert(list.length >= 5, `${vp.label} (${ringLabel}): expected >= 5 visible wheel slots, got ${list.length}`);
                    for (const entry of list) {
                        assert(
                            entry.fontSizePx >= minFontPx,
                            `${vp.label} (${ringLabel}) slot '${entry.slot}' (${entry.label}) font too small (${entry.fontSizePx.toFixed(1)}px < ${minFontPx}px)`
                        );
                        for (const [stateLabel, box] of [
                            ['label', entry.spanUnsel],
                            ['label:selected', entry.spanSel],
                            ['icon', entry.svgUnsel],
                            ['icon:selected', entry.svgSel],
                        ]) {
                            if (vp.h >= 700) {
                                assert(
                                    box.innerClear > 1,
                                    `${vp.label} (${ringLabel}) slot '${entry.slot}' (${entry.label}) ${stateLabel} clips inner circle (innerClear=${box.innerClear}px)`
                                );
                                assert(
                                    box.outerClear > 1,
                                    `${vp.label} (${ringLabel}) slot '${entry.slot}' (${entry.label}) ${stateLabel} clips outer ring (outerClear=${box.outerClear}px)`
                                );
                            }
                        }
                    }
                }
                assert(metrics.switchCount === 8, `${vp.label}: expected 8 switches, got ${metrics.switchCount}`);
                for (let i = 0; i < metrics.switchCount; i += 1) {
                    assert(
                        metrics.switchBeforeContents[i] === 'none',
                        `${vp.label}: switch[${i}] leaked global [role=switch]::before (${metrics.switchBeforeContents[i]})`
                    );
                    assert(
                        metrics.switchDisplays[i] === 'block',
                        `${vp.label}: switch[${i}] display should be block, got ${metrics.switchDisplays[i]}`
                    );
                }
                // Assert 4x2 grid (2 rows of 4 buttons) and zero inter-button overlap
                const rowTops = [...new Set(metrics.switchRects.map((r) => Math.round(r.top / 4) * 4))];
                assert(rowTops.length === 2, `${vp.label}: expected 2 rows in 4x2 switch grid, got ${rowTops.length} distinct tops`);
                for (let i = 0; i < metrics.switchRects.length; i += 1) {
                    for (let j = i + 1; j < metrics.switchRects.length; j += 1) {
                        assert(
                            !boxesOverlap(metrics.switchRects[i], metrics.switchRects[j]),
                            `${vp.label}: switch[${i}] overlaps switch[${j}]`
                        );
                    }
                }
                // Assert ZERO overlaps between ring, caption, switches, hints
                assert(!boxesOverlap(metrics.ring, metrics.caption), `${vp.label}: ring overlaps caption (ring.bottom=${metrics.ring.bottom.toFixed(1)}, caption.top=${metrics.caption.top.toFixed(1)})`);
                assert(!boxesOverlap(metrics.caption, metrics.switches), `${vp.label}: caption overlaps switches (caption.bottom=${metrics.caption.bottom.toFixed(1)}, switches.top=${metrics.switches.top.toFixed(1)})`);
                assert(!boxesOverlap(metrics.switches, metrics.hints), `${vp.label}: switches overlap hints (switches.bottom=${metrics.switches.bottom.toFixed(1)}, hints.top=${metrics.hints.top.toFixed(1)})`);
                assert(metrics.ring.bottom <= metrics.caption.top + 1, `${vp.label}: ring must sit above caption`);
                assert(metrics.caption.bottom <= metrics.switches.top + 1, `${vp.label}: caption must sit above switches`);
                assert(metrics.switches.bottom <= metrics.hints.top + 1, `${vp.label}: switches must sit above hints`);

                // Portrait + Zero New Portrait assertions
                assert(
                    metrics.portraitPresent && metrics.portraitComplete && metrics.portraitNaturalWidth > 0 && metrics.portraitNaturalHeight > 0,
                    `${vp.label}: wheel portrait <img> failed to render (present=${metrics.portraitPresent}, w=${metrics.portraitNaturalWidth}, h=${metrics.portraitNaturalHeight})`
                );
                assert(metrics.portraitForbidden === 0, `${vp.label}: found forbidden New/Update Portrait button elements`);
                assert(metrics.badButtonTexts.length === 0, `${vp.label}: found forbidden portrait button labels: ${metrics.badButtonTexts.join(', ')}`);

                if (vp.snapName) await snap(vp.snapName);
            }
            // Verify arrow keys inside #npc-switches never hijack focus back to .npc-slot!
            const switchArrowOk = await cdp.evalJs(`(() => {
                const btns = Array.from(document.querySelectorAll('#npc-switches button[data-key]'));
                btns[0].focus();
                btns[0].dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true, cancelable: true }));
                const afterRight = document.activeElement;
                return Boolean(afterRight && afterRight.closest('#npc-switches') && !afterRight.classList.contains('npc-slot'));
            })()`);
            assert(switchArrowOk, 'ArrowRight inside #npc-switches hijacked focus away from switches');
            await cdp.setViewport(1920, 1080);
        });

        // ---- 3. Interact Dialog (1:1 CHIM 4 parity, 300+ items, ZERO default Quick Actions) ----
        await runCheck('3. Interact Dialog (CHIM 4 parity, 320 items, Amount, ZERO invented Quick Actions)', async () => {
            const info = await cdp.evalJs(`(() => {
                const opening = window.__masterOpening;
                document.querySelector('[data-slot="interact"]').click();
                const items = [];
                items.push({ name: 'Stimpak', count: 12, kind: 'aid', value: 48, transfer: true });
                items.push({ name: 'Pip-Boy 3000 Mk IV', count: 1, kind: 'apparel', value: 0, transfer: false });
                const kinds = ['weapon', 'apparel', 'aid', 'ammo', 'misc'];
                for (let i = 0; i < 318; i += 1) {
                    items.push({
                        name: 'Wasteland Item ' + String(i + 1).padStart(3, '0'),
                        count: (i % 5) + 1,
                        kind: kinds[i % kinds.length],
                        value: (i + 1) * 5,
                        transfer: i < 200,
                    });
                }
                // Deliberately pass legacy invented actions from native to verify UI never displays them!
                window.__sendToPage({
                    type: 'interactState',
                    opening,
                    generation: '1',
                    token: 'tok-master-1',
                    state: 'choose',
                    items,
                    actions: [
                        { id: 'examine', label: 'Examine closely', description: 'Legacy default' },
                        { id: 'greet', label: 'Wave and greet', description: 'Legacy default' },
                    ],
                });
                const dialog = document.getElementById('interact-dialog');
                const actionsEl = document.getElementById('interact-actions');
                const intent = document.getElementById('interact-intent');
                const chip = document.getElementById('interact-item');
                const compareBtn = document.getElementById('interact-compare');
                const giveBtn = document.getElementById('interact-give');
                const sendBtn = document.getElementById('interact-send');
                const amountWrap = document.getElementById('interact-amount-wrap');

                const initial = {
                    open: dialog.open,
                    target: document.getElementById('interact-target').textContent,
                    actionsHidden: actionsEl.hidden,
                    actionsCount: actionsEl.children.length,
                    focusedId: document.activeElement?.id || '',
                    chipText: chip.textContent,
                    compareHidden: compareBtn.hidden,
                    giveHidden: giveBtn.hidden,
                    sendHidden: sendBtn.hidden,
                    amountWrapHidden: amountWrap.hidden,
                    amountLabel: amountWrap.textContent.trim(),
                };

                // Immediately verify 350ms SELECT_ARM_DELAY_MS guard right after opening (before 320-item search)
                intent.value = 'Immediate press before arm delay.';
                const beforeArmCmds = window.__commands.length;
                sendBtn.click();
                const immediateDescribeSent = window.__commands.slice(beforeArmCmds).some(c => c.action === 'describe');
                intent.value = '';

                // Open searchable picker and verify 300+ rows render
                chip.click();
                const allPickerRows = document.querySelectorAll('#interact-picker-list .interact-picker-row').length;
                const search = document.getElementById('interact-picker-search');
                search.value = 'Stimpak';
                search.dispatchEvent(new Event('input', { bubbles: true }));
                const filteredRows = Array.from(document.querySelectorAll('#interact-picker-list .interact-picker-row'));
                const stimpakRow = filteredRows.find(r => r.textContent.includes('Stimpak'));
                stimpakRow.click();

                const afterTransferPick = {
                    chipText: chip.textContent,
                    amountWrapHidden: amountWrap.hidden,
                    compareHidden: compareBtn.hidden,
                    giveHidden: giveBtn.hidden,
                };

                // Pick non-transferable item -> Compare/Give must hide!
                chip.click();
                search.value = 'Pip-Boy';
                search.dispatchEvent(new Event('input', { bubbles: true }));
                const pipRow = Array.from(document.querySelectorAll('#interact-picker-list .interact-picker-row'))
                    .find(r => r.textContent.includes('Pip-Boy'));
                pipRow.click();

                const afterNonTransferPick = {
                    chipText: chip.textContent,
                    compareHidden: compareBtn.hidden,
                    giveHidden: giveBtn.hidden,
                };

                // Re-pick Stimpak for screenshot
                chip.click();
                search.value = 'Stimpak';
                search.dispatchEvent(new Event('input', { bubbles: true }));
                Array.from(document.querySelectorAll('#interact-picker-list .interact-picker-row'))
                    .find(r => r.textContent.includes('Stimpak')).click();
                intent.value = 'Hand Piper a Stimpak to patch up her shoulder.';
                intent.dispatchEvent(new Event('input', { bubbles: true }));

                return { initial, allPickerRows, afterTransferPick, afterNonTransferPick, immediateDescribeSent };
            })()`);

            assert(info.initial.open, 'Interact dialog did not open');
            assert(!info.immediateDescribeSent, 'Interact 350ms SELECT_ARM_DELAY_MS guard failed to block immediate Send');
            assert(info.initial.target === 'Piper Wright', `Interact target mismatch: ${info.initial.target}`);
            assert(info.initial.actionsHidden && info.initial.actionsCount === 0, 'Interact MUST NOT show default Quick Actions');
            assert(info.initial.focusedId === 'interact-intent', `Expected focus on #interact-intent, got ${info.initial.focusedId}`);
            assert(info.initial.chipText === 'No Item', `Expected 'No Item' chip, got ${info.initial.chipText}`);
            assert(info.initial.compareHidden && info.initial.giveHidden, 'Compare/Give must be hidden when no item chosen');
            assert(!info.initial.sendHidden, 'Send button must be visible');
            assert(info.initial.amountLabel.startsWith('Amount'), `Expected Amount label, got ${info.initial.amountLabel}`);
            assert(info.allPickerRows >= 320, `Expected >= 320 picker rows (320 items + None), got ${info.allPickerRows}`);
            assert(info.afterTransferPick.chipText === 'Item: Stimpak', 'Stimpak selection failed');
            assert(!info.afterTransferPick.amountWrapHidden, 'Amount should appear for count > 1 item');
            assert(!info.afterTransferPick.compareHidden && !info.afterTransferPick.giveHidden, 'Compare/Give should appear for transferable item');
            assert(info.afterNonTransferPick.compareHidden && info.afterNonTransferPick.giveHidden, 'Compare/Give must hide for non-transferable item');
            await snap('03-interact-dialog.png');
            await cdp.evalJs(`document.getElementById('interact-dialog').close();`);
        });

        // ---- 4. Chatbox ----
        await runCheck('4. Chatbox (Scene/Advanced drawers, Mode/Speech, PipVision without portrait button)', async () => {
            const info = await cdp.evalJs(`(() => {
                // Click Talk on wheel to set destination='talk', then receive chatSetTarget
                document.querySelector('[data-slot="talk"]').click();
                const parent = window.__masterOpening;
                const opening = String(++window.__openSeq);
                window.__chatOpening = opening;
                window.__sendToPage({
                    type: 'chatSetTarget',
                    opening,
                    parent,
                    generation: '1',
                    token: 'tok-master-1',
                    name: 'Piper Wright',
                    vision: 'stored',
                    capabilities: [
                        'send', 'chatContinue', 'chatHalt', 'chatAdvanced', 'controlSet',
                        'manualGroup', 'standingNoteRead', 'standingNoteSave', 'standingNoteClear',
                        'profileRefresh', 'narrator', 'npcFollow', 'lineDelete', 'bgl'
                    ]
                });
                window.__sendToPage({
                    type: 'chatSetGroup',
                    opening,
                    generation: '1',
                    token: 'tok-master-1',
                    targets: [
                        { rid: 1, name: 'Piper Wright', distance: 3, profile: true },
                        { rid: 2, name: 'Nick Valentine', distance: 5, profile: true },
                    ]
                });
                window.__sendToPage({
                    type: 'chatMembership',
                    opening,
                    generation: '1',
                    token: 'tok-master-1',
                    accepted: true,
                    automatic: false,
                    listener: 1,
                    members: [1, 2],
                    memberCount: 2,
                });
                const ctrlCmd = [...window.__commands].reverse().find(m => m.action === 'controlRead');
                window.__sendToPage({
                    type: 'chatSetControls',
                    opening,
                    generation: '1',
                    token: 'tok-master-1',
                    controlRequest: ctrlCmd ? ctrlCmd.request : 0,
                    pending: false,
                    mode: 'STANDARD',
                    modes: [
                        { value: 'STANDARD', label: 'Talk' },
                        { value: 'DIRECTOR', label: 'Director' },
                        { value: 'CHEATMODE', label: 'Cheat Mode' },
                        { value: 'NARRATOR', label: 'Narrator' },
                    ],
                    mood: 'neutral',
                    model: 'default',
                    models: [{ value: 'default', label: 'Default LLM' }],
                    vanillaDialogue: true,
                    hypnosis: { offered: true, reason: '', undo: false, undoName: '', busy: false },
                });
                window.__sendToPage({
                    type: 'chatSetRecent',
                    opening,
                    generation: '1',
                    token: 'tok-master-1',
                    lines: [
                        { speaker: 'Piper Wright', text: 'Blue, you seeing this? Diamond City never sleeps.', vanilla: false },
                        { speaker: 'Guard', text: 'Move along.', vanilla: true },
                    ]
                });
                window.__sendToPage({
                    type: 'chatAddLine',
                    opening,
                    generation: '1',
                    token: 'tok-master-1',
                    context: 'tok-master-1',
                    speaker: 'Sole Survivor',
                    text: 'Stay sharp, Piper.',
                    kind: 'player',
                });
                // Open Scene and Advanced drawers
                if (document.getElementById('chat-scene-drawer').hidden) document.getElementById('chat-scene-toggle').click();
                if (document.getElementById('chat-advanced-drawer').hidden) document.getElementById('chat-advanced-toggle').click();

                // Verify placeholder transitions across targets, speech, modes, and Item NPCs
                const chatInput = document.getElementById('chat-input');
                const modeSel = document.getElementById('chat-mode');
                const speechSel = document.getElementById('chat-speech');
                const placeholders = {
                    defaultTarget: chatInput.placeholder,
                };
                // Switch listener to Nick Valentine (rid 2) via chatMembership
                const talkBtns = document.querySelectorAll('#chat-target-list .scene-direct');
                const beforeTalk2 = window.__commands.length;
                talkBtns[1].click();
                const talk2Cmd = window.__commands.slice(beforeTalk2).find(c => c.action === 'groupTalk');
                if (talk2Cmd) {
                    window.__sendToPage({
                        type: 'chatMembership', opening, generation: '1', token: 'tok-master-1',
                        request: talk2Cmd.request, accepted: true, automatic: false, listener: 2, members: [1, 2], memberCount: 2,
                    });
                }
                placeholders.nickTarget = chatInput.placeholder;
                // Switch to Auto (listener 0)
                const beforeAuto = window.__commands.length;
                document.getElementById('group-auto').click();
                const autoCmd = window.__commands.slice(beforeAuto).find(c => c.action === 'groupAuto');
                if (autoCmd) {
                    window.__sendToPage({
                        type: 'chatMembership', opening, generation: '1', token: 'tok-master-1',
                        request: autoCmd.request, accepted: true, automatic: true, listener: 0, members: [1, 2], memberCount: 2,
                    });
                }
                placeholders.autoTarget = chatInput.placeholder;
                // Restore Piper Wright (listener 1)
                const beforeTalk1 = window.__commands.length;
                talkBtns[0].click();
                const talk1Cmd = window.__commands.slice(beforeTalk1).find(c => c.action === 'groupTalk');
                if (talk1Cmd) {
                    window.__sendToPage({
                        type: 'chatMembership', opening, generation: '1', token: 'tok-master-1',
                        request: talk1Cmd.request, accepted: true, automatic: false, listener: 1, members: [1, 2], memberCount: 2,
                    });
                }
                // One-shot Speech placeholders + auto-reset on send
                speechSel.value = 'WHISPER'; speechSel.dispatchEvent(new Event('change', { bubbles: true }));
                placeholders.whisper = chatInput.placeholder;
                speechSel.value = 'CLOSE'; speechSel.dispatchEvent(new Event('change', { bubbles: true }));
                placeholders.close = chatInput.placeholder;
                speechSel.value = 'SHOUT'; speechSel.dispatchEvent(new Event('change', { bubbles: true }));
                placeholders.shout = chatInput.placeholder;
                chatInput.value = 'Watch out!';
                const beforeShoutSend = window.__commands.length;
                document.getElementById('send').click();
                const shoutCmd = window.__commands.slice(beforeShoutSend).find(c => c.action === 'sendDirect');
                placeholders.afterSpeechReset = chatInput.placeholder;
                if (shoutCmd) {
                    window.__sendToPage({
                        type: 'chatSendResult', opening, generation: '1', token: 'tok-master-1',
                        request: shoutCmd.request, outcome: 'accepted',
                    });
                }
                // Item NPC placeholder preservation
                window.__sendToPage({
                    type: 'chatObjectState', opening, generation: '1', token: 'tok-master-1',
                    objects: [{ oid: 1, name: 'Desk Fan', distance: 140, held: false, isPrivate: false }],
                    selected: 1,
                });
                placeholders.itemNpc = chatInput.placeholder;
                window.__sendToPage({
                    type: 'chatObjectState', opening, generation: '1', token: 'tok-master-1',
                    objects: [{ oid: 1, name: 'Desk Fan', distance: 140, held: false, isPrivate: false }],
                    selected: 0,
                });
                // Smart Wait base copy
                modeSel.value = 'smart-wait'; modeSel.dispatchEvent(new Event('change', { bubbles: true }));
                placeholders.smartWait = chatInput.placeholder;
                placeholders.smartWaitStatus = document.getElementById('send-status').textContent;
                modeSel.value = 'STANDARD'; modeSel.dispatchEvent(new Event('change', { bubbles: true }));
                // Cheat Mode placeholder
                modeSel.value = 'CHEATMODE'; modeSel.dispatchEvent(new Event('change', { bubbles: true }));
                const cheatCtrl = [...window.__commands].reverse().find(m => m.action === 'controlSet');
                if (cheatCtrl) {
                    window.__sendToPage({
                        type: 'chatSetControls', opening, generation: '1', token: 'tok-master-1',
                        controlRequest: cheatCtrl.request, pending: false, mode: 'CHEATMODE',
                        modes: [
                            { value: 'STANDARD', label: 'Talk' },
                            { value: 'DIRECTOR', label: 'Director' },
                            { value: 'CHEATMODE', label: 'Cheat Mode' },
                            { value: 'NARRATOR', label: 'Narrator' },
                        ],
                        mood: 'neutral', model: 'default', models: [{ value: 'default', label: 'Default LLM' }],
                        vanillaDialogue: true,
                        hypnosis: { offered: true, reason: '', undo: false, undoName: '', busy: false },
                    });
                }
                placeholders.cheatMode = chatInput.placeholder;
                modeSel.value = 'STANDARD'; modeSel.dispatchEvent(new Event('change', { bubbles: true }));
                const stdCtrl = [...window.__commands].reverse().find(m => m.action === 'controlSet');
                if (stdCtrl) {
                    window.__sendToPage({
                        type: 'chatSetControls', opening, generation: '1', token: 'tok-master-1',
                        controlRequest: stdCtrl.request, pending: false, mode: 'STANDARD',
                        modes: [
                            { value: 'STANDARD', label: 'Talk' },
                            { value: 'DIRECTOR', label: 'Director' },
                            { value: 'CHEATMODE', label: 'Cheat Mode' },
                            { value: 'NARRATOR', label: 'Narrator' },
                        ],
                        mood: 'neutral', model: 'default', models: [{ value: 'default', label: 'Default LLM' }],
                        vanillaDialogue: true,
                        hypnosis: { offered: true, reason: '', undo: false, undoName: '', busy: false },
                    });
                }

                // Verify Hypnosis double-Enter safety guard (before triggering a pending controlSet)
                modeSel.value = 'hypnosis';
                modeSel.dispatchEvent(new Event('change', { bubbles: true }));
                placeholders.hypnosis = chatInput.placeholder;
                chatInput.value = 'Believe you are the Mayor of Diamond City.';
                const beforeHyp = window.__commands.length;
                document.getElementById('send').click();
                const hypSentFirstPress = window.__commands.slice(beforeHyp).some(c => c.action === 'hypnosis');
                const hypConfirmMsg = document.getElementById('send-status').textContent;
                // Second press with identical text must dispatch the hypnosis action
                document.getElementById('send').click();
                const hypSentSecondPress = window.__commands.slice(beforeHyp).some(c => c.action === 'hypnosis');
                const hypCmd = window.__commands.slice(beforeHyp).find(c => c.action === 'hypnosis');
                if (hypCmd) {
                    window.__sendToPage({
                        type: 'chatSendResult',
                        opening,
                        generation: '1',
                        token: 'tok-master-1',
                        request: hypCmd.request,
                        outcome: 'accepted',
                    });
                }
                // Leave hypnosis mode cleanly
                modeSel.value = 'STANDARD';
                modeSel.dispatchEvent(new Event('change', { bubbles: true }));
                chatInput.value = '';

                // Verify selecting an Item NPC while Hypnosis is armed disarms Hypnosis, clears confirmation, and dispatches objectSend
                modeSel.value = 'hypnosis';
                modeSel.dispatchEvent(new Event('change', { bubbles: true }));
                chatInput.value = 'Forget your press pass.';
                document.getElementById('send').click();
                const hypArmedStatusBeforeItem = document.getElementById('send-status').textContent;
                window.__sendToPage({
                    type: 'chatObjectState', opening, generation: '1', token: 'tok-master-1',
                    objects: [{ oid: 1, name: 'Desk Fan', distance: 140, held: false, isPrivate: false }],
                    selected: 1,
                });
                const itemAfterHyp = {
                    armedStatusBefore: hypArmedStatusBeforeItem,
                    statusAfter: document.getElementById('send-status').textContent,
                    modeAfter: modeSel.value,
                    recipientAfter: document.getElementById('recipient').textContent,
                    placeholderAfter: chatInput.placeholder,
                };
                const beforeItemSend = window.__commands.length;
                document.getElementById('send').click();
                const itemSendCmds = window.__commands.slice(beforeItemSend);
                itemAfterHyp.sentObjectSend = itemSendCmds.some(c => c.action === 'objectSend' && c.object === 1);
                itemAfterHyp.sentHypnosis = itemSendCmds.some(c => c.action === 'hypnosis');
                const objCmd = itemSendCmds.find(c => c.action === 'objectSend');
                if (objCmd) {
                    window.__sendToPage({
                        type: 'chatSendResult', opening, generation: '1', token: 'tok-master-1',
                        request: objCmd.request, outcome: 'accepted',
                    });
                }
                window.__sendToPage({
                    type: 'chatObjectState', opening, generation: '1', token: 'tok-master-1',
                    objects: [{ oid: 1, name: 'Desk Fan', distance: 140, held: false, isPrivate: false }],
                    selected: 0,
                });
                chatInput.value = '';

                // Verify live Vanilla Dialogue toggle immediately hides existing .vanilla line
                const vanillaLine = document.querySelector('#lines p.vanilla');
                const vanillaVisibleBefore = vanillaLine ? getComputedStyle(vanillaLine).display !== 'none' : false;
                document.getElementById('chat-vanilla-dialogue').click();
                const vanillaHiddenAfter = vanillaLine ? getComputedStyle(vanillaLine).display === 'none' : false;
                // Acknowledge controlSet so controlsBusy clears cleanly
                const vanCtrlCmd = [...window.__commands].reverse().find(m => m.action === 'controlSet');
                if (vanCtrlCmd) {
                    window.__sendToPage({
                        type: 'chatSetControls',
                        opening,
                        generation: '1',
                        token: 'tok-master-1',
                        controlRequest: vanCtrlCmd.request,
                        pending: false,
                        mode: 'STANDARD',
                        modes: [
                            { value: 'STANDARD', label: 'Talk' },
                            { value: 'DIRECTOR', label: 'Director' },
                            { value: 'CHEATMODE', label: 'Cheat Mode' },
                            { value: 'NARRATOR', label: 'Narrator' },
                        ],
                        mood: 'neutral',
                        model: 'default',
                        models: [{ value: 'default', label: 'Default LLM' }],
                        vanillaDialogue: false,
                    });
                }
                // Restore vanilla visible for screenshot
                document.getElementById('lines').classList.remove('hide-vanilla');

                const livePlayerLine = Array.from(document.querySelectorAll('#lines p')).find(p => p.textContent.includes('Stay sharp'));

                return {
                    chatHidden: document.getElementById('focus-chatbox-modal').hidden,
                    sceneHidden: document.getElementById('chat-scene-drawer').hidden,
                    advHidden: document.getElementById('chat-advanced-drawer').hidden,
                    npcRows: document.querySelectorAll('#chat-target-list .scene-row').length,
                    hasToolbarVisionDup: Boolean(document.getElementById('chat-vision-wrap')),
                    advVisionBtns: Array.from(document.querySelectorAll('#advanced-vision-details button')).map(e => e.textContent.trim()),
                    hasChatBgl: Boolean(document.getElementById('chat-bgl')),
                    hasSceneNoteBtn: Boolean(document.getElementById('description')),
                    captionLines: document.querySelectorAll('#lines p').length,
                    liveLineHasDelete: Boolean(livePlayerLine && livePlayerLine.querySelector('.line-delete')),
                    vanillaVisibleBefore,
                    vanillaHiddenAfter,
                    hypSentFirstPress,
                    hypSentSecondPress,
                    hypConfirmMsg,
                    placeholders,
                    itemAfterHyp,
                };
            })()`);

            assert(!info.chatHidden, 'Chatbox should be visible');
            assert(!info.sceneHidden && !info.advHidden, 'Scene and Advanced drawers should open cleanly at 1080p');
            assert(info.npcRows === 2, `Expected 2 NPC rows in Scene drawer, got ${info.npcRows}`);
            assert(!info.hasToolbarVisionDup, 'Duplicated toolbar #chat-vision-wrap must not exist');
            assert(info.advVisionBtns.includes('Describe Scene'), `Advanced PipVision missing Describe Scene: ${info.advVisionBtns.join(', ')}`);
            assert(!info.advVisionBtns.some((s) => /portrait/i.test(s)), `Advanced PipVision still has portrait item: ${info.advVisionBtns.join(', ')}`);
            assert(!info.hasChatBgl, 'Unfed #chat-bgl control must be absent until native supplies BGL state');
            assert(info.captionLines >= 3, 'Chatbox captions did not render');
            assert(info.liveLineHasDelete, 'Live chatAddLine entry missing per-line delete button');
            assert(info.vanillaVisibleBefore && info.vanillaHiddenAfter, 'Vanilla Dialogue toggle did not immediately hide live .vanilla line');
            assert(!info.hypSentFirstPress && info.hypConfirmMsg === 'Press Enter again to hypnotise Piper Wright.', `Hypnosis double-Enter guard failed (${info.hypConfirmMsg})`);
            assert(info.hypSentSecondPress, 'Hypnosis did not dispatch on second Enter/Send press');
            assert(info.placeholders.defaultTarget === 'Say something to Piper Wright...', `Default placeholder mismatch: ${info.placeholders.defaultTarget}`);
            assert(info.placeholders.nickTarget === 'Say something to Nick Valentine...', `chatMembership target placeholder mismatch: ${info.placeholders.nickTarget}`);
            assert(info.placeholders.autoTarget === 'Say something...', `Auto placeholder mismatch: ${info.placeholders.autoTarget}`);
            assert(info.placeholders.whisper === 'Whisper something to Piper Wright...', `Whisper placeholder mismatch: ${info.placeholders.whisper}`);
            assert(info.placeholders.close === 'Say something close to Piper Wright...', `Close placeholder mismatch: ${info.placeholders.close}`);
            assert(info.placeholders.shout === 'Shout something to Piper Wright...', `Shout placeholder mismatch: ${info.placeholders.shout}`);
            assert(info.placeholders.afterSpeechReset === 'Say something to Piper Wright...', `Placeholder did not reset after one-shot speech: ${info.placeholders.afterSpeechReset}`);
            assert(info.placeholders.itemNpc === 'Say something to Desk Fan...', `Item NPC placeholder mismatch: ${info.placeholders.itemNpc}`);
            assert(info.placeholders.smartWait === 'Describe what you do while waiting...', `Smart Wait placeholder mismatch: ${info.placeholders.smartWait}`);
            assert(info.placeholders.smartWaitStatus === 'Smart Wait: describe what you do while waiting, then wait in game.', `Smart Wait status mismatch: ${info.placeholders.smartWaitStatus}`);
            assert(info.placeholders.cheatMode === 'Cheat Mode: say what Piper Wright feels, says or does. Enter sends.', `Cheat Mode placeholder mismatch: ${info.placeholders.cheatMode}`);
            assert(info.placeholders.hypnosis === 'Describe who Piper Wright becomes.', `Hypnosis placeholder mismatch: ${info.placeholders.hypnosis}`);
            assert(
                info.itemAfterHyp.armedStatusBefore === 'Press Enter again to hypnotise Piper Wright.',
                `Expected armed Hypnosis prompt before Item NPC selection, got '${info.itemAfterHyp.armedStatusBefore}'`
            );
            assert(
                info.itemAfterHyp.statusAfter === '' && info.itemAfterHyp.modeAfter !== 'hypnosis',
                `Selecting Item NPC did not disarm Hypnosis (status='${info.itemAfterHyp.statusAfter}', mode='${info.itemAfterHyp.modeAfter}')`
            );
            assert(
                info.itemAfterHyp.recipientAfter === 'Desk Fan' && info.itemAfterHyp.placeholderAfter === 'Say something to Desk Fan...',
                `Item NPC recipient/placeholder mismatch after disarming Hypnosis (${info.itemAfterHyp.recipientAfter} / ${info.itemAfterHyp.placeholderAfter})`
            );
            assert(
                info.itemAfterHyp.sentObjectSend && !info.itemAfterHyp.sentHypnosis,
                `Item NPC send dispatched wrong action after Hypnosis (objectSend=${info.itemAfterHyp.sentObjectSend}, hypnosis=${info.itemAfterHyp.sentHypnosis})`
            );
            await snap('04-chatbox.png');

            // Verify nobody-listening placeholder takes precedence over Speech mode when no NPC can hear
            const nobodyPlaceholder = await cdp.evalJs(`(() => {
                const op = String(++window.__openSeq);
                window.__sendToPage({
                    type: 'masterMenuSetState', opening: op, generation: '1', token: 'tok-nobody',
                    modVersion: '0.9.0-rig', server: true, openMaster: true, npc: null,
                    capabilities: ['settings']
                });
                document.getElementById('synth-chat-button').click();
                return document.getElementById('chat-input').placeholder;
            })()`);
            assert(
                nobodyPlaceholder === 'Nobody nearby can hear you. Look at an NPC and open the chat again.',
                `Nobody-listening placeholder mismatch: ${nobodyPlaceholder}`
            );
        });

        // ---- 5. Utilities (6 Fallout cards including Build Map Tiles) ----
        await runCheck('5. Utilities (6 Fallout cards including Build Map Tiles)', async () => {
            const info = await cdp.evalJs(`(() => {
                const opening = String(++window.__openSeq);
                window.__masterOpening = opening;
                window.__sendToPage({
                    type: 'masterMenuSetState',
                    opening,
                    generation: '1',
                    token: 'tok-util-1',
                    modVersion: '0.9.0-rig',
                    server: true,
                    capabilities: [
                        'voiceUtilities', 'initializeUtilities', 'locationUtilities', 'mapTiles',
                        'questStopUtilities', 'placeUtilities', 'characterCreator', 'backgroundLife',
                        'lifeDashboard', 'diary.player', 'diary.narrator', 'diary.npc', 'settings',
                        'browserHome', 'serverPlayer', 'plugins'
                    ]
                });
                document.getElementById('utilities-button').click();
                // Show all 6 cards via native progress/state messages (matching menu_bridge_codec.hpp fields)
                window.__sendToPage({
                    type: 'mapTilesState', opening, generation: '1', token: 'tok-util-1',
                    running: false, done: 64, total: 128, ready: 60, uploaded: 4, message: '64 of 128 tiles built.'
                });
                window.__sendToPage({ type: 'voiceProgress', opening, generation: '1', token: 'tok-util-1', revision: 1, phase: 1, bulk: false, bulkPending: false, ready: 42, failed: 0, total: 42 });
                window.__beforeMapCmds = window.__commands.length;
                const visibleCards = Array.from(document.querySelectorAll('#tools-list .layout-card'))
                    .filter(c => !c.hidden)
                    .map(c => c.id);
                return {
                    utilitiesHidden: document.getElementById('utilities').hidden,
                    visibleCards,
                    mapCounts: document.getElementById('map-tiles-counts').textContent.trim(),
                    mapStatus: document.getElementById('map-tiles-status').textContent.trim(),
                    mapBarWidth: document.getElementById('map-tiles-bar').style.width,
                };
            })()`);

            await cdp.clickElement('#map-tiles-start');
            const mapTilesCmdFired = await cdp.evalJs(
                `Boolean(window.__commands.slice(window.__beforeMapCmds).find(c => c.action === 'mapTilesStart'))`
            );
            const mapTilesStillOpen = await cdp.evalJs(`!document.getElementById('utilities').hidden`);

            assert(!info.utilitiesHidden, 'Utilities panel should be visible');
            for (const card of ['init-card', 'locations-card', 'map-tiles-card', 'voice-card', 'quests-card', 'place-card']) {
                assert(info.visibleCards.includes(card), `Utilities missing expected card: ${card} (saw: ${info.visibleCards.join(', ')})`);
            }
            assert(info.mapCounts === '64 of 128 tiles · 60 ready · 4 uploaded', `mapTilesState counts mismatch: ${info.mapCounts}`);
            assert(info.mapStatus === '64 of 128 tiles built.', `mapTilesState status mismatch: ${info.mapStatus}`);
            assert(info.mapBarWidth === '50%', `mapTilesState bar width mismatch: ${info.mapBarWidth}`);
            assert(mapTilesCmdFired && mapTilesStillOpen, 'Build Map Tiles Start button did not fire mapTilesStart while staying open');
            await snap('05-utilities.png');
        });

        // ---- 6. Create Character ----
        await runCheck('6. Create Character (form fields, Generate, Save, Spawn)', async () => {
            const info = await cdp.evalJs(`(() => {
                document.getElementById('utilities-back').click();
                const beforeCmds = window.__commands.length;
                document.getElementById('open-creator').click();
                const cmds = window.__commands.slice(beforeCmds).filter(c => c.action === 'creator');
                const opening = window.__masterOpening;
                for (const c of cmds) {
                    if (c.operation === 'list') {
                        window.__sendToPage({
                            type: 'creatorReply', opening, generation: '1', token: 'tok-util-1',
                            request: c.request, status: 200, body: { profiles: [] }
                        });
                    } else if (c.operation === 'catalog') {
                        window.__sendToPage({
                            type: 'creatorReply', opening, generation: '1', token: 'tok-util-1',
                            request: c.request, status: 200,
                            body: {
                                races: [{ id: 'human', label: 'Human' }, { id: 'ghoul', label: 'Ghoul' }],
                                voices: [{ id: 'maleeventoned', label: 'Male Even-Toned' }],
                                outfits: [{ id: '0DC93A', label: 'Scavenger Outfit' }],
                                locations: { sanctuary_hills: 'Sanctuary Hills', diamond_city: 'Diamond City Market' },
                            }
                        });
                    }
                }
                const panel = document.getElementById('creator-panel');
                const btnTexts = Array.from(panel.querySelectorAll('button')).map(b => b.textContent.trim());
                const inputs = panel.querySelectorAll('input, textarea, select').length;
                return { hidden: panel.hidden, btnTexts, inputs };
            })()`);

            assert(!info.hidden, 'Create Character panel should be visible');
            assert(info.inputs >= 5, `Expected Create Character form fields, found ${info.inputs}`);
            assert(info.btnTexts.some((t) => /generate/i.test(t)), `Missing Generate button (${info.btnTexts.join(', ')})`);
            assert(info.btnTexts.some((t) => /save/i.test(t)), `Missing Save button (${info.btnTexts.join(', ')})`);
            assert(info.btnTexts.some((t) => /spawn/i.test(t)), `Missing Spawn button (${info.btnTexts.join(', ')})`);
            await snap('06-create-character.png');
        });

        // ---- 7. Background Life + Terrain Map ----
        await runCheck('7. Background Life + Terrain Map (life_map.js canvas + CSP img-src)', async () => {
            const info = await cdp.evalJs(`(() => {
                document.getElementById('creator-back').click();
                const beforeCmds = window.__commands.length;
                document.getElementById('open-life').click();
                const opening = window.__masterOpening;
                const readCmd = window.__commands.slice(beforeCmds).find(c => c.action === 'bglRead');
                if (readCmd) {
                    window.__sendToPage({
                        type: 'bglPage',
                        opening,
                        generation: '1',
                        token: 'tok-util-1',
                        request: readCmd.request,
                        ok: true,
                        slot: 0,
                        pageIndex: 0,
                        more: false,
                        roster: opening + '/' + readCmd.request,
                        rows: [{
                            form: '0x00002F1F',
                            name: 'Piper Wright',
                            membership: 'enrolled',
                            enrollmentReason: 'companion',
                            routine: 'Publick Occurrences',
                            state: 'stay',
                            doing: 'Writing an editorial',
                            place: 'Diamond City Market',
                            seen: { date: 'Just now', near: true },
                            lastRun: { status: 'done', manual: false, date: '2m ago' },
                            runPending: false,
                        }]
                    });
                }
                const beforeMap = window.__commands.length;
                document.getElementById('life-map-tab').click();
                const mapCmd = window.__commands.slice(beforeMap).find(c => c.action === 'bglMap');
                if (mapCmd) {
                    window.__sendToPage({
                        type: 'bglMap',
                        opening,
                        generation: '1',
                        token: 'tok-util-1',
                        request: mapCmd.request,
                        ok: true,
                        maps: [{
                            id: 'commonwealth',
                            name: 'Commonwealth',
                            xMin: -262144, xMax: 262144, yMin: -262144, yMax: 262144,
                            width: 1950, height: 1950,
                        }],
                        places: [
                            { id: 'dc', map: 'commonwealth', name: 'Diamond City', kind: 'city', x: -16000, y: -32000, found: true },
                            { id: 'sh', map: 'commonwealth', name: 'Sanctuary Hills', kind: 'settlement', x: -85000, y: 78000, found: true },
                        ],
                        npcs: [
                            { id: '0x00002F1F', map: 'commonwealth', x: -16000, y: -32000, place: 'Diamond City' },
                        ]
                    });
                }
                const canvas = document.querySelector('#life-map-view canvas');
                const rect = canvas ? canvas.getBoundingClientRect() : null;
                return {
                    panelHidden: document.getElementById('life-panel').hidden,
                    mapHidden: document.getElementById('life-map').hidden,
                    hasCanvas: Boolean(canvas),
                    canvasW: rect ? rect.width : 0,
                    canvasH: rect ? rect.height : 0,
                };
            })()`);

            assert(!info.panelHidden && !info.mapHidden, 'Background Life Map view should be visible');
            assert(info.hasCanvas && info.canvasW > 100 && info.canvasH > 100, `BGL map canvas invalid (${info.canvasW}x${info.canvasH})`);
            await snap('07-bgl-map.png');
        });

        // ---- 8. Diaries ----
        await runCheck('8. Diaries (deduplicated Narrator Diary handoff, NPC Play button, roster + entries)', async () => {
            const info = await cdp.evalJs(`(() => {
                document.getElementById('life-back').click();
                const beforeCmds = window.__commands.length;
                document.getElementById('open-diaries').click();
                const opening = window.__masterOpening;
                const dCmd = window.__commands.slice(beforeCmds).find(c => c.action === 'diaryRead');
                if (dCmd) {
                    window.__sendToPage({
                        type: 'diaryPage',
                        opening,
                        generation: '1',
                        token: 'tok-util-1',
                        contract: window.synthDiariesVersion,
                        request: dCmd.request,
                        role: 'diarists',
                        diarist: 0,
                        offset: 0,
                        status: 'ready',
                        diarists: [{ row: 1, name: 'Piper Wright', entries: 2, latest: 'Oct 23, 2287' }],
                        keep: 0,
                    });
                }
                const npcCmd = [...window.__commands].reverse().find(c => c.action === 'diaryRead' && c.role === 'npc');
                if (npcCmd) {
                    window.__sendToPage({
                        type: 'diaryPage',
                        opening,
                        generation: '1',
                        token: 'tok-util-1',
                        contract: window.synthDiariesVersion,
                        request: npcCmd.request,
                        role: 'npc',
                        diarist: 1,
                        offset: 0,
                        status: 'ready',
                        entries: [{
                            id: 1,
                            date: 'Oct 23, 2287',
                            time: '09:15',
                            reason: 'background_life',
                            topic: 'Diamond City Market',
                            content: 'Met Blue by the front gate. Mayor McDonough looked nervous.',
                        }],
                        more: false,
                    });
                }
                const narratorSidebarCount = document.querySelectorAll('#diaries-authors [data-role="narrator"]').length;
                const narratorHeaderPresent = Boolean(document.getElementById('narrator-diary') && !document.getElementById('narrator-diary').hidden);
                const npcHasPlayBtn = Array.from(document.querySelectorAll('#diaries-list button')).some(b => b.textContent.trim() === 'Play');
                // Switch to My Diary and verify Play button is NOT shown on player diary entries (unsupported by DiaryAudioPlayer)
                document.getElementById('player-diary').click();
                const playerCmd = [...window.__commands].reverse().find(c => c.action === 'diaryRead' && c.role === 'player');
                if (playerCmd) {
                    window.__sendToPage({
                        type: 'diaryPage',
                        opening,
                        generation: '1',
                        token: 'tok-util-1',
                        contract: window.synthDiariesVersion,
                        request: playerCmd.request,
                        role: 'player',
                        diarist: 0,
                        offset: 0,
                        status: 'ready',
                        entries: [{
                            id: 7,
                            date: 'Oct 23, 2287',
                            time: '10:00',
                            reason: 'manual',
                            topic: 'Sanctuary Hills',
                            content: 'Checked on Preston and Marcy before heading south.',
                        }],
                        more: false,
                    });
                }
                const playerHasPlayBtn = Array.from(document.querySelectorAll('#diaries-list button')).some(b => b.textContent.trim() === 'Play');
                const entriesRendered = document.getElementById('diaries-list').textContent.includes('Preston');
                const hiddenBeforeNarrator = document.getElementById('synth-diaries-panel').hidden;
                const authorsCount = document.querySelectorAll('#diaries-authors li').length;
                // Click Narrator Diary header button and verify serverNarratorDiary handoff fires
                const beforeNarrator = window.__commands.length;
                document.getElementById('narrator-diary').click();
                const narratorHandoffFired = window.__commands.slice(beforeNarrator).some(c => c.action === 'serverNarratorDiary');
                return {
                    hidden: hiddenBeforeNarrator,
                    authors: authorsCount,
                    narratorSidebarCount,
                    narratorHeaderPresent,
                    npcHasPlayBtn,
                    playerHasPlayBtn,
                    narratorHandoffFired,
                    entries: entriesRendered,
                };
            })()`);

            assert(!info.hidden, 'Diaries panel should be visible');
            assert(info.authors === 1, `Expected 1 NPC author in Diaries sidebar (no duplicate narrator), got ${info.authors}`);
            assert(info.narratorSidebarCount === 0 && info.narratorHeaderPresent, 'Narrator Diary should live once in header, not duplicated in sidebar');
            assert(info.npcHasPlayBtn && !info.playerHasPlayBtn, 'Play audio button must appear for NPC entries and NOT player entries');
            assert(info.narratorHandoffFired, 'Narrator Diary header button did not fire serverNarratorDiary handoff');
            assert(info.entries, 'Diary entry text did not render');
            await snap('08-diaries.png');
        });

        // ---- 9. Settings, Profiles, NPC Editor (config_manager.html) ----
        await runCheck('9. Settings, Profiles & NPC Editor (Global Settings default, 5-col NPC tabs, theme.js zero CSP)', async () => {
            await cdp.navigate(viewUrl('config_manager.html'));
            const info = await cdp.evalJs(`(() => {
                window.__mcmCmds = [];
                window.__cfgCsp = [];
                window.addEventListener('securitypolicyviolation', e => {
                    window.__cfgCsp.push({ effective: e.effectiveDirective, violated: e.violatedDirective, blocked: e.blockedURI });
                });
                window.synthMcmCommand = (raw) => {
                    window.__mcmCmds.push(JSON.parse(raw));
                    return true;
                };
                const themeApplied = window.synthTheme('255, 176, 0');
                const themeStyle = document.getElementById('synth-theme-game');
                window.synthMcmReceive(JSON.stringify({ type: 'mcmProbe', opening: '1', generation: '1', revision: '0', nonce: '42' }));
                const echoed = window.__mcmCmds.find(m => m.type === 'mcmProbe');
                const cspMeta = document.querySelector('meta[http-equiv="Content-Security-Policy"]')?.content || '';
                const globalsTab = document.getElementById('tab-globals');
                const globalsPage = document.getElementById('globals-page');
                const mcmPage = document.getElementById('mcm-page');
                // Open NPC editor to verify 5-column tab grid and zero overflow across viewports
                const npcEditor = document.getElementById('npc-editor');
                npcEditor.showModal();
                return {
                    echoed: Boolean(echoed),
                    cspMeta,
                    themeApplied,
                    themeStylePresent: Boolean(themeStyle && themeStyle.textContent.includes('255, 176, 0')),
                    cspViolations: window.__cfgCsp.slice(),
                    globalsDefaultActive: globalsTab.classList.contains('active') && globalsTab.getAttribute('aria-selected') === 'true' && !globalsPage.hidden && mcmPage.hidden,
                    tabs: Array.from(document.querySelectorAll('.top-tab')).map(b => b.textContent.trim()),
                    hasNpcEditorDialog: Boolean(npcEditor),
                    hasProfilesPage: Boolean(document.getElementById('profiles-page')),
                    hasGlobalsPage: Boolean(globalsPage),
                };
            })()`);

            assert(info.echoed, 'config_manager.html failed to echo mcmProbe');
            assert(info.cspMeta.includes("style-src 'self' 'unsafe-inline'"), `config_manager.html CSP missing style-src 'unsafe-inline': ${info.cspMeta}`);
            assert(info.cspMeta.includes("img-src 'self' data: http: https:"), `config_manager.html CSP missing img-src http/https: ${info.cspMeta}`);
            assert(info.themeApplied && info.themeStylePresent, 'theme.js failed to inject <style id="synth-theme-game"> in config_manager.html');
            assert(info.cspViolations.length === 0, `CSP violations on config_manager.html: ${JSON.stringify(info.cspViolations)}`);
            assert(info.globalsDefaultActive, 'config_manager.html must default to Global Settings tab');
            assert(info.tabs.includes('Global Settings') && info.tabs.includes('Profiles') && info.tabs.includes('SYNTH NPCs'), 'Settings tabs missing');
            assert(info.hasNpcEditorDialog && info.hasProfilesPage && info.hasGlobalsPage, 'Settings subviews missing');

            // Verify .npc-editor-tabs uses 5 columns at 1080p & 720p and has zero overlap/overflow at 1080p, 720p, and 360p
            for (const vp of [
                { label: '1920x1080', w: 1920, h: 1080, expectCols: 5 },
                { label: '1280x720', w: 1280, h: 720, expectCols: 5 },
                { label: '640x360', w: 640, h: 360, expectCols: 3 },
            ]) {
                await cdp.setViewport(vp.w, vp.h);
                await new Promise((r) => setTimeout(r, 60));
                const tabMetrics = await cdp.evalJs(`(() => {
                    const bar = document.querySelector('.npc-editor-tabs');
                    const cols = getComputedStyle(bar).gridTemplateColumns.trim().split(/\\s+/).filter(Boolean).length;
                    const barRect = bar.getBoundingClientRect();
                    const rects = Array.from(bar.querySelectorAll('.npc-editor-tab')).map(t => {
                        const r = t.getBoundingClientRect();
                        return { left: r.left, top: r.top, right: r.right, bottom: r.bottom };
                    });
                    return { cols, barRight: barRect.right, scrollOverflow: bar.scrollWidth > bar.clientWidth + 1, rects };
                })()`);
                assert(tabMetrics.cols === vp.expectCols, `${vp.label}: expected ${vp.expectCols} columns in .npc-editor-tabs, got ${tabMetrics.cols}`);
                assert(!tabMetrics.scrollOverflow, `${vp.label}: .npc-editor-tabs overflowed horizontally`);
                for (let i = 0; i < tabMetrics.rects.length; i += 1) {
                    for (let j = i + 1; j < tabMetrics.rects.length; j += 1) {
                        assert(!boxesOverlap(tabMetrics.rects[i], tabMetrics.rects[j]), `${vp.label}: .npc-editor-tab[${i}] overlaps [${j}]`);
                    }
                }
            }
            await cdp.setViewport(1920, 1080);
            await cdp.evalJs(`document.getElementById('npc-editor').close(); window.synthTheme('26, 255, 128');`);
            await snap('09-settings.png');

            // Verify safe Discard And Go To NPC lifecycle:
            // (a) pending npc.detail read and active voice-filter saves disable Go To NPC,
            // (b) real silent native refusal (10s timeout, matching flat_menu.cpp) preserves unsaved edits,
            // (c) defensive protocol reply handling (ok:false / ok:true).
            const cfgSource = fs.readFileSync(path.join(VIEWS_DIR, 'config_manager.js'), 'utf8');
            const mcmRowRegex = /^\s*\["([A-Za-z0-9_.]+)",\s*"[^"]*",\s*"(keybind|toggle|integer|decimal|microphone|action|choice)",(.*)$/gm;
            const mcmDefaults = {};
            for (const m of cfgSource.matchAll(mcmRowRegex)) {
                const [, key, kind, tail] = m;
                if (/,\s*true\s*\],?\s*$/.test(tail)) continue; // skip extended rows
                mcmDefaults[key] = kind === 'microphone' ? '' : (kind === 'toggle' || kind === 'action') ? false : 0;
            }
            const openForVisit = await cdp.evalJs(`(() => {
                window.__mcmCmds = [];
                window.__refuseSync = false;
                window.__capturedTimers = [];
                const origSetTimeout = window.setTimeout.bind(window);
                window.setTimeout = (fn, ms, ...args) => {
                    const id = origSetTimeout(fn, ms, ...args);
                    if (ms === 10000) window.__capturedTimers.push({ id, fn: () => fn(...args) });
                    return id;
                };
                window.synthMcmCommand = (raw) => {
                    const msg = JSON.parse(raw);
                    window.__mcmCmds.push(msg);
                    if (window.__refuseSync && msg.type === 'settings.npc.v1' && msg.editor === 'move') return false;
                    return true;
                };
                // Complete native handshake with npcEditor + openNpc enabled
                window.synthMcmReceive(JSON.stringify({
                    schema: 1, outcome: 'ok', opening: '1', generation: '1', revision: '1', request: 0,
                    connected: true, npcEditor: true, openNpc: true, web: false, knownNpcs: false,
                    values: ${JSON.stringify(mcmDefaults)}, devices: []
                }));
                const listCmd = [...window.__mcmCmds].reverse().find(c => c.type === 'settings.npcs.v1');
                if (listCmd) {
                    window.synthMcmReceive(JSON.stringify({
                        type: 'settings.npcs.v1', opening: '1', generation: '1', request: listCmd.request,
                        ok: true, names: ['Piper Wright']
                    }));
                }
                const readCmd = [...window.__mcmCmds].reverse().find(c => c.type === 'settings.npc.v1' && c.editor === 'read');
                if (readCmd) {
                    window.synthMcmReceive(JSON.stringify({
                        type: 'settings.npc.v1', opening: '1', generation: '1', request: readCmd.request,
                        editor: 'read', ok: true, outcome: 'read',
                        values: {
                            npc: {
                                id: 7, revision: 'a'.repeat(64), name: 'Piper Wright',
                                gender: 'Female', race: 'Human', base: '00002F1E', refid: '00002F1F',
                                profile: 'Companion', goals: 'Expose the truth.',
                                texts: {
                                    core: 'Reporter at Publick Occurrences.',
                                    npc_static_bio: 'Runs Diamond City newspaper.',
                                    appearance: 'Red trench coat and press cap.',
                                    personality: 'Sharp, curious, fearless.',
                                    occupation: 'Investigative journalist.',
                                    speechstyle: 'Quick-witted.',
                                    voiceid: 'femaleboston',
                                    tags: 'companion',
                                    worldknowledge_tags: 'diamond_city',
                                    emote_moods: 'curious'
                                }
                            }
                        }
                    }));
                }
                // While automatic npc.detail is still pending, Go To NPC must be disabled.
                document.querySelector('.npc-editor-tab[data-tab="actions"]').click();
                const visitDisabledDuringDetail = document.getElementById('npc-visit').disabled;
                // Resolve npc.detail extended read.
                const extCmd = [...window.__mcmCmds].reverse().find(c => c.op === 'server');
                if (extCmd) {
                    window.synthMcmReceive(JSON.stringify({
                        schema: 1, outcome: 'ok', opening: '1', generation: '1', revision: '2',
                        request: extCmd.request, op: 'server',
                        serverData: { ok: true, travel: { present: true, canReturn: false }, voiceFilter: { value: '', editable: true } }
                    }));
                }
                return {
                    editorOpen: document.getElementById('npc-editor').open,
                    visitDisabledDuringDetail,
                };
            })()`);

            assert(openForVisit.editorOpen, 'NPC Editor failed to open via native handshake');
            assert(openForVisit.visitDisabledDuringDetail, 'Go To NPC must be disabled while initial npc.detail read is pending');

            // Verify Go To NPC is disabled while a standalone voice-filter save is running.
            const voiceSaveGuard = await cdp.evalJs(`(async () => {
                await Promise.resolve();
                document.querySelector('.npc-editor-tab[data-tab="info"]').click();
                const vf = document.getElementById('npc-voicefilter');
                vf.value = 'radio';
                vf.dispatchEvent(new Event('change', { bubbles: true }));
                const beforeSave = window.__mcmCmds.length;
                document.getElementById('npc-editor-save').click();
                const vfCmd = window.__mcmCmds.slice(beforeSave).find(c => c.op === 'server');
                document.querySelector('.npc-editor-tab[data-tab="actions"]').click();
                const visitDisabledDuringVfSave = document.getElementById('npc-visit').disabled;
                if (vfCmd) {
                    window.synthMcmReceive(JSON.stringify({
                        schema: 1, outcome: 'ok', opening: '1', generation: '1', revision: '3',
                        request: vfCmd.request, op: 'server',
                        serverData: { ok: true }
                    }));
                }
                await new Promise(r => setTimeout(r, 10));
                const visitEnabledAfterVfSave = !document.getElementById('npc-visit').disabled;
                // Now edit a text field and trigger Discard And Go To NPC confirmation
                document.querySelector('.npc-editor-tab[data-tab="roleplay"]').click();
                const personalityInput = document.querySelector('#npc-roleplay-fields [data-column="personality"], #npc-roleplay-fields textarea');
                personalityInput.value = 'Unsaved personality draft that must survive refusal.';
                personalityInput.dispatchEvent(new Event('input', { bubbles: true }));
                document.querySelector('.npc-editor-tab[data-tab="actions"]').click();
                const visitBtn = document.getElementById('npc-visit');
                const visitEnabledWithDraft = !visitBtn.disabled;
                visitBtn.click();
                const review = document.getElementById('global-review');
                return {
                    sentVfSave: Boolean(vfCmd),
                    visitDisabledDuringVfSave,
                    visitEnabledAfterVfSave,
                    visitEnabledWithDraft,
                    reviewOpen: review.open,
                    reviewTitle: document.getElementById('review-title').textContent,
                    reviewDiscardText: document.getElementById('review-discard').textContent,
                    reviewKeepFocused: document.activeElement?.id === 'review-keep',
                    reviewSummary: document.getElementById('review-summary').textContent,
                };
            })()`);

            assert(voiceSaveGuard.sentVfSave, 'Voice-filter save did not dispatch server op');
            assert(voiceSaveGuard.visitDisabledDuringVfSave, 'Go To NPC must stay disabled while a voice-filter save is running');
            assert(voiceSaveGuard.visitEnabledAfterVfSave, 'Go To NPC did not re-enable after voice-filter save completed');
            assert(voiceSaveGuard.visitEnabledWithDraft, 'Go To NPC button must stay enabled when NPC has unsaved edits');
            assert(voiceSaveGuard.reviewOpen, 'Clicking Go To NPC with unsaved edits did not open confirmation dialog');
            assert(voiceSaveGuard.reviewTitle === 'Discard Unsaved Changes?', `Unexpected review title: ${voiceSaveGuard.reviewTitle}`);
            assert(voiceSaveGuard.reviewDiscardText === 'Discard And Go To NPC', `Expected 'Discard And Go To NPC', got '${voiceSaveGuard.reviewDiscardText}'`);
            assert(voiceSaveGuard.reviewKeepFocused, 'Safe Keep Editing button should be focused when confirmation opens');
            assert(voiceSaveGuard.reviewSummary.includes('1 unsaved change'), `Unexpected review summary: ${voiceSaveGuard.reviewSummary}`);
            await snap('09b-discard-go-to-npc.png');

            // Keep discardFlow running directly on the openForVisit editor first,
            // then test follow-up voice-filter save & close/reopen race cleanly.
            const discardFlow = await cdp.evalJs(`(() => {
                const editedValue = 'Unsaved personality draft that must survive refusal.';
                const getRoleplayText = () => {
                    const el = document.querySelector('#npc-roleplay-fields [data-column="personality"], #npc-roleplay-fields textarea');
                    return el ? el.value : '';
                };
                // (1) Real native refusal path (flat_menu.cpp returns silently -> 10s page timeout fires)
                const beforeSilent = window.__mcmCmds.length;
                const timersBefore = window.__capturedTimers.length;
                document.getElementById('review-discard').click();
                const silentMoveCmd = window.__mcmCmds.slice(beforeSilent).find(c => c.type === 'settings.npc.v1' && c.editor === 'move' && c.op === 'visit');
                const textWhilePending = getRoleplayText();
                const visitDisabledWhilePending = document.getElementById('npc-visit').disabled;
                const timerEntry = window.__capturedTimers.slice(timersBefore).pop();
                if (timerEntry) timerEntry.fn();
                const afterSilentTimeout = {
                    sentMove: Boolean(silentMoveCmd),
                    textWhilePending,
                    visitDisabledWhilePending,
                    editorStillOpen: document.getElementById('npc-editor').open,
                    textPreserved: getRoleplayText() === editedValue,
                    saveStillEnabled: !document.getElementById('npc-editor-save').disabled,
                    moveStatus: document.getElementById('npc-move-status').textContent,
                    visitStillEnabled: !document.getElementById('npc-visit').disabled,
                };

                // (2) Defensive check: async ok:false protocol refusal
                const beforeAsync = window.__mcmCmds.length;
                document.getElementById('npc-visit').click();
                const reviewReopened = document.getElementById('global-review').open;
                document.getElementById('review-discard').click();
                const asyncMoveCmd = window.__mcmCmds.slice(beforeAsync).find(c => c.type === 'settings.npc.v1' && c.editor === 'move' && c.op === 'visit');
                if (asyncMoveCmd) {
                    window.synthMcmReceive(JSON.stringify({
                        type: 'settings.npc.v1', opening: '1', generation: '1', request: asyncMoveCmd.request,
                        editor: 'move', ok: false, outcome: 'blocked'
                    }));
                }
                const afterAsyncRefusal = {
                    reviewReopened,
                    sentMove: Boolean(asyncMoveCmd),
                    editorStillOpen: document.getElementById('npc-editor').open,
                    textPreserved: getRoleplayText() === editedValue,
                    saveStillEnabled: !document.getElementById('npc-editor-save').disabled,
                    moveStatus: document.getElementById('npc-move-status').textContent,
                    visitStillEnabled: !document.getElementById('npc-visit').disabled,
                };

                // (3) Defensive check: sync false return from bridge
                window.__refuseSync = true;
                document.getElementById('npc-visit').click();
                document.getElementById('review-discard').click();
                window.__refuseSync = false;
                const afterSyncRefusal = {
                    editorStillOpen: document.getElementById('npc-editor').open,
                    textPreserved: getRoleplayText() === editedValue,
                    saveStillEnabled: !document.getElementById('npc-editor-save').disabled,
                    moveStatus: document.getElementById('npc-move-status').textContent,
                };

                // (4) Defensive check: ok:true reply clears edits and closes editor
                const beforeConfirm = window.__mcmCmds.length;
                document.getElementById('npc-visit').click();
                document.getElementById('review-discard').click();
                const confirmMoveCmd = window.__mcmCmds.slice(beforeConfirm).find(c => c.type === 'settings.npc.v1' && c.editor === 'move' && c.op === 'visit');
                const textBeforeConfirmReply = getRoleplayText();
                if (confirmMoveCmd) {
                    window.synthMcmReceive(JSON.stringify({
                        type: 'settings.npc.v1', opening: '1', generation: '1', request: confirmMoveCmd.request,
                        editor: 'move', ok: true, outcome: 'done'
                    }));
                }
                const afterConfirm = {
                    sentMove: Boolean(confirmMoveCmd),
                    textBeforeConfirmReply,
                    editorClosed: !document.getElementById('npc-editor').open,
                    closeSent: window.__mcmCmds.slice(beforeConfirm).some(c => c.op === 'close'),
                    reviewDiscardRestored: document.getElementById('review-discard').textContent === 'Discard And Close',
                };
                return { afterSilentTimeout, afterAsyncRefusal, afterSyncRefusal, afterConfirm };
            })()`);

            assert(discardFlow.afterSilentTimeout.sentMove, 'Clicking Discard And Go To NPC did not dispatch settings.npc.v1 move visit');
            assert(discardFlow.afterSilentTimeout.textWhilePending === 'Unsaved personality draft that must survive refusal.', 'Edits were cleared prematurely while move was pending!');
            assert(discardFlow.afterSilentTimeout.visitDisabledWhilePending, 'Go To NPC should disable while move is in flight');
            assert(discardFlow.afterSilentTimeout.editorStillOpen && discardFlow.afterSilentTimeout.textPreserved && discardFlow.afterSilentTimeout.saveStillEnabled,
                `Silent native timeout refusal lost edits or locked editor: ${JSON.stringify(discardFlow.afterSilentTimeout)}`);
            assert(discardFlow.afterSilentTimeout.moveStatus === 'Not moved. Press Refresh and try again.',
                `Unexpected silent-timeout status: '${discardFlow.afterSilentTimeout.moveStatus}'`);
            assert(discardFlow.afterSilentTimeout.visitStillEnabled, 'Go To NPC should re-enable after silent timeout refusal');

            assert(discardFlow.afterAsyncRefusal.reviewReopened && discardFlow.afterAsyncRefusal.sentMove && discardFlow.afterAsyncRefusal.textPreserved && discardFlow.afterAsyncRefusal.saveStillEnabled,
                `Defensive async refusal failed: ${JSON.stringify(discardFlow.afterAsyncRefusal)}`);
            assert(discardFlow.afterSyncRefusal.editorStillOpen && discardFlow.afterSyncRefusal.textPreserved && discardFlow.afterSyncRefusal.saveStillEnabled,
                `Defensive sync refusal failed: ${JSON.stringify(discardFlow.afterSyncRefusal)}`);
            assert(discardFlow.afterConfirm.sentMove && discardFlow.afterConfirm.textBeforeConfirmReply === 'Unsaved personality draft that must survive refusal.' && discardFlow.afterConfirm.editorClosed && discardFlow.afterConfirm.closeSent && discardFlow.afterConfirm.reviewDiscardRestored,
                `Defensive ok:true confirm failed: ${JSON.stringify(discardFlow.afterConfirm)}`);

            // Fresh page load with openNpc:false -> open NPC from #npc-grid to test follow-up voice-filter save
            // and close/reopen stale-callback isolation without openNpc's close-on-dismiss side effect.
            await cdp.navigate(viewUrl('config_manager.html'));
            const raceChecks = await cdp.evalJs(`(async () => {
                window.__mcmCmds = [];
                window.synthMcmCommand = (raw) => { window.__mcmCmds.push(JSON.parse(raw)); return true; };
                window.synthMcmReceive(JSON.stringify({ type: 'mcmProbe', opening: '1', generation: '1', revision: '0', nonce: '42' }));
                window.synthMcmReceive(JSON.stringify({
                    schema: 1, outcome: 'ok', opening: '1', generation: '1', revision: '1', request: 0,
                    connected: true, npcs: true, npcEditor: true, openNpc: false, web: false, knownNpcs: false,
                    values: ${JSON.stringify(mcmDefaults)}, devices: []
                }));
                // Answer the initial globals.catalog request sent by Global Settings default tab so #tab-npcs enables
                const catCmd = [...window.__mcmCmds].reverse().find(c => c.op === 'server');
                if (catCmd) {
                    window.synthMcmReceive(JSON.stringify({
                        schema: 1, outcome: 'ok', opening: '1', generation: '1', revision: '2',
                        request: catCmd.request, op: 'server',
                        serverData: { ok: true, categories: [], settings: [] }
                    }));
                }
                await new Promise(r => setTimeout(r, 10));
                const tabNpcs = document.getElementById('tab-npcs');
                if (!tabNpcs || tabNpcs.disabled) throw new Error('tab-npcs missing or disabled: ' + JSON.stringify({ disabled: tabNpcs?.disabled, cmds: window.__mcmCmds.map(c => c.op || c.type) }));
                tabNpcs.click();
                const listCmd = [...window.__mcmCmds].reverse().find(c => c.type === 'settings.npcs.v1');
                if (listCmd) {
                    window.synthMcmReceive(JSON.stringify({
                        type: 'settings.npcs.v1', opening: '1', generation: '1', request: listCmd.request,
                        ok: true, names: ['Piper Wright']
                    }));
                }
                const npcCard = document.querySelector('#npc-grid button');
                if (!npcCard) throw new Error('npcCard missing: ' + JSON.stringify({ listCmd, gridHtml: document.getElementById('npc-grid')?.innerHTML, cmds: window.__mcmCmds.map(c => c.op || c.type) }));
                npcCard.click();
                const readCmd1 = [...window.__mcmCmds].reverse().find(c => c.type === 'settings.npc.v1' && c.editor === 'read');
                if (!readCmd1) throw new Error('readCmd1 missing: ' + JSON.stringify(window.__mcmCmds.map(c => c.editor || c.op || c.type)));
                const makeNpc = (rev, pers) => ({
                    id: 7, revision: rev.repeat(64), name: 'Piper Wright',
                    gender: 'Female', race: 'Human', base: '00002F1E', refid: '00002F1F',
                    profile: 'Companion', goals: 'Expose the truth.',
                    texts: {
                        core: 'Reporter at Publick Occurrences.',
                        npc_static_bio: 'Runs Diamond City newspaper.',
                        appearance: 'Red trench coat and press cap.',
                        personality: pers,
                        occupation: 'Investigative journalist.',
                        speechstyle: 'Quick-witted.',
                        voiceid: 'femaleboston',
                        tags: 'companion',
                        worldknowledge_tags: 'diamond_city',
                        emote_moods: 'curious'
                    }
                });
                const beforeDetail1 = window.__mcmCmds.length;
                window.synthMcmReceive(JSON.stringify({
                    type: 'settings.npc.v1', opening: '1', generation: '1', request: readCmd1.request,
                    editor: 'read', ok: true, outcome: 'read', values: { npc: makeNpc('a', 'Initial personality.') }
                }));
                const detailCmd1 = window.__mcmCmds.slice(beforeDetail1).find(c => c.op === 'server');
                if (!detailCmd1) throw new Error('detailCmd1 missing: ' + JSON.stringify(window.__mcmCmds.slice(beforeDetail1)));
                const refreshDisabledDuringDetail1 = document.getElementById('npc-editor-refresh').disabled;
                window.synthMcmReceive(JSON.stringify({
                    schema: 1, outcome: 'ok', opening: '1', generation: '1', revision: '3',
                    request: detailCmd1.request, op: 'server',
                    serverData: { ok: true, travel: { present: true, canReturn: false }, voiceFilter: { value: '', editable: true } }
                }));
                await new Promise(r => setTimeout(r, 10));

                // Edit BOTH text and voice filter -> triggers text save followed by follow-up voice-filter save
                document.querySelector('.npc-editor-tab[data-tab="roleplay"]').click();
                const pEl = document.querySelector('#npc-roleplay-fields [data-column="personality"], #npc-roleplay-fields textarea');
                pEl.value = 'Updated personality with voice filter.';
                pEl.dispatchEvent(new Event('input', { bubbles: true }));
                document.querySelector('.npc-editor-tab[data-tab="info"]').click();
                const vfEl = document.getElementById('npc-voicefilter');
                vfEl.value = 'stealth';
                vfEl.dispatchEvent(new Event('change', { bubbles: true }));
                const beforeSave = window.__mcmCmds.length;
                document.getElementById('npc-editor-save').click();
                const saveCmd = window.__mcmCmds.slice(beforeSave).find(c => c.type === 'settings.npc.v1' && c.editor === 'save');
                if (!saveCmd) throw new Error('saveCmd missing: ' + JSON.stringify({ saveDisabled: document.getElementById('npc-editor-save').disabled, cmds: window.__mcmCmds.slice(beforeSave) }));
                window.synthMcmReceive(JSON.stringify({
                    type: 'settings.npc.v1', opening: '1', generation: '1', request: saveCmd.request,
                    editor: 'save', ok: true, outcome: 'saved', values: { npc: makeNpc('b', 'Updated personality with voice filter.') }
                }));
                const followVfCmd = window.__mcmCmds.slice(beforeSave).find(c => c.op === 'server');
                document.querySelector('.npc-editor-tab[data-tab="actions"]').click();
                const visitDisabledDuringFollowUp = document.getElementById('npc-visit').disabled;
                document.querySelector('.npc-editor-tab[data-tab="info"]').click();
                const selectDisabledDuringFollowUp = document.getElementById('npc-voicefilter').disabled;
                const refreshDisabledDuringFollowUp = document.getElementById('npc-editor-refresh').disabled;

                // Close editor mid-flight while followVfCmd is unanswered
                document.getElementById('npc-editor-close').click();
                if (document.getElementById('global-review').open) document.getElementById('review-discard').click();
                // Deliver stale follow-up voice-filter reply from prior session after close -> sessionEpoch ignores it & clears pending
                if (followVfCmd) {
                    window.synthMcmReceive(JSON.stringify({
                        schema: 1, outcome: 'ok', opening: '1', generation: '1', revision: '4',
                        request: followVfCmd.request, op: 'server', serverData: { ok: true }
                    }));
                }
                await new Promise(r => setTimeout(r, 10));
                const statusAfterStaleReply = document.getElementById('npc-editor-status').textContent;
                // Reopen same NPC cleanly from #npc-grid -> verify detailCmd2 disables Go To NPC until resolved
                const beforeReopen = window.__mcmCmds.length;
                npcCard.click();
                const editorReopened = document.getElementById('npc-editor').open;
                const readCmd2 = window.__mcmCmds.slice(beforeReopen).find(c => c.type === 'settings.npc.v1' && c.editor === 'read');
                if (readCmd2) {
                    window.synthMcmReceive(JSON.stringify({
                        type: 'settings.npc.v1', opening: '1', generation: '1', request: readCmd2.request,
                        editor: 'read', ok: true, outcome: 'read', values: { npc: makeNpc('c', 'Reopened personality.') }
                    }));
                }
                document.querySelector('.npc-editor-tab[data-tab="actions"]').click();
                const visitStillDisabledAfterStaleReply = document.getElementById('npc-visit').disabled;
                const detailCmd2 = window.__mcmCmds.slice(beforeReopen).find(c => c.op === 'server');
                if (detailCmd2) {
                    window.synthMcmReceive(JSON.stringify({
                        schema: 1, outcome: 'ok', opening: '1', generation: '1', revision: '5',
                        request: detailCmd2.request, op: 'server',
                        serverData: {
                            ok: true,
                            travel: { present: true, canReturn: false },
                            voiceFilter: { value: 'stealth', editable: true },
                            history: {
                                available: true, total: 60, offset: 0,
                                events: [{ id: 1, type: 'dialogue', text: 'Test line', time: '09:00' }]
                            }
                        }
                    }));
                }
                await new Promise(r => setTimeout(r, 10));
                const visitEnabledAfterDetail2 = !document.getElementById('npc-visit').disabled;
                document.querySelector('.npc-editor-tab[data-tab="history"]').click();
                const historyAddEnabledAfterDetail2 = !document.getElementById('history-add')?.disabled;
                const historyOlderEnabledAfterDetail2 = !document.getElementById('history-older')?.disabled;
                return {
                    refreshDisabledDuringDetail1,
                    sentFollowVf: Boolean(followVfCmd),
                    visitDisabledDuringFollowUp,
                    selectDisabledDuringFollowUp,
                    refreshDisabledDuringFollowUp,
                    editorReopened,
                    detailCmd2Found: Boolean(detailCmd2),
                    visitStillDisabledAfterStaleReply,
                    statusAfterStaleReply,
                    visitEnabledAfterDetail2,
                    historyAddEnabledAfterDetail2,
                    historyOlderEnabledAfterDetail2,
                };
            })()`);
            assert(raceChecks.refreshDisabledDuringDetail1, 'Refresh must be disabled while npc.detail is pending');
            assert(raceChecks.sentFollowVf, 'Follow-up voice-filter save did not dispatch after text save');
            assert(raceChecks.visitDisabledDuringFollowUp, 'Go To NPC must stay disabled during follow-up voice-filter save');
            assert(raceChecks.selectDisabledDuringFollowUp, 'Voice-filter select must stay disabled during follow-up voice-filter save');
            assert(raceChecks.refreshDisabledDuringFollowUp, 'Refresh must stay disabled during follow-up voice-filter save');
            assert(raceChecks.editorReopened && raceChecks.detailCmd2Found, `Close/reopen did not open NPC editor cleanly: ${JSON.stringify(raceChecks)}`);
            assert(raceChecks.visitStillDisabledAfterStaleReply, 'Stale voice-filter reply from prior session must not unlock Go To NPC');
            assert(!raceChecks.statusAfterStaleReply.includes('Saved'), `Stale voice-filter reply overwrote reopened status: '${raceChecks.statusAfterStaleReply}'`);
            assert(raceChecks.visitEnabledAfterDetail2, 'Go To NPC did not re-enable after reopened npc.detail resolved');
            assert(raceChecks.historyAddEnabledAfterDetail2 && raceChecks.historyOlderEnabledAfterDetail2,
                `History Add Event / Older stayed disabled after npc.detail resolved: ${JSON.stringify(raceChecks)}`);
        });

        // ---- 10. Standalone PrismaUI Views (plugins, recent, status_hud, confirmation, startup) ----
        await runCheck('10. Standalone Views (plugins, recent, status_hud, confirmation, startup + theme.js zero CSP)', async () => {
            const checkThemeZeroCsp = async (label) => {
                const res = await cdp.evalJs(`(() => {
                    window.__viewCsp = [];
                    window.addEventListener('securitypolicyviolation', e => {
                        window.__viewCsp.push({ effective: e.effectiveDirective, blocked: e.blockedURI });
                    });
                    const ok = typeof window.synthTheme === 'function' && window.synthTheme('255, 176, 0');
                    const style = document.getElementById('synth-theme-game');
                    const hue = getComputedStyle(document.documentElement).getPropertyValue('--synth-hue').trim();
                    window.synthTheme('26, 255, 128');
                    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', bubbles: true }));
                    const kbAdded = document.body.classList.contains('synth-keyboard');
                    document.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
                    const kbCleared = !document.body.classList.contains('synth-keyboard');
                    return { ok, hasStyle: Boolean(style && style.textContent), hue, csp: window.__viewCsp, kbAdded, kbCleared };
                })()`);
                assert(res.ok && res.hasStyle && res.hue.includes('255'), `${label}: theme.js failed to inject/apply style (hue=${res.hue})`);
                assert(res.csp.length === 0, `${label}: CSP violations after theme.js: ${JSON.stringify(res.csp)}`);
                assert(res.kbAdded && res.kbCleared, `${label}: body.synth-keyboard focus-ring class did not toggle on Tab/mousedown`);
            };

            // Plugins
            await cdp.navigate(viewUrl('plugins.html'));
            await checkThemeZeroCsp('plugins.html');
            const pluginsOk = await cdp.evalJs(`(() => {
                window.__pCmds = [];
                window.synthPluginsCommand = (raw) => { window.__pCmds.push(JSON.parse(raw)); };
                window.synthPluginsSetState(JSON.stringify({
                    opening: '1', request: '1', write: '0', kind: 'list', status: 'loading', fenced: false, data: {}
                }));
                window.synthPluginsSetState(JSON.stringify({
                    opening: '1', request: '1', write: '0', kind: 'list', status: 'ready', fenced: false,
                    data: {
                        plugins: [{
                            id: 'synth-weather', name: 'Commonwealth Weather', version: '1.0.0',
                            author: 'Dwemer Dynamics', description: 'Dynamic wasteland weather hooks.',
                            state: 'enabled', enabled: true, has_settings: true, has_page: false
                        }]
                    }
                }));
                return !document.getElementById('plugins-shell').hidden &&
                    document.getElementById('plugin-list').textContent.includes('Commonwealth Weather');
            })()`);
            assert(pluginsOk, 'plugins.html failed to render plugin list');
            await snap('10-plugins.png');

            // Recent Context
            await cdp.navigate(viewUrl('recent.html'));
            await checkThemeZeroCsp('recent.html');
            const recentOk = await cdp.evalJs(`(() => {
                window.synthRecentSet(JSON.stringify({
                    version: 1, type: 'recentSet', corner: 1, appear: true,
                    lines: [
                        { speaker: 'Piper Wright', text: 'Hold still, Blue.', vanilla: false },
                        { speaker: 'Guard', text: 'Keep moving.', vanilla: true },
                    ]
                }));
                return !document.getElementById('recent-viewer').hidden &&
                    document.querySelectorAll('#recent-log p').length === 2;
            })()`);
            assert(recentOk, 'recent.html failed to render lines');
            await snap('11-recent.png');

            // Status HUD (no legacy #profile-row, uses --synth-hud-width CSS var)
            await cdp.navigate(viewUrl('status_hud.html'));
            await checkThemeZeroCsp('status_hud.html');
            const hudInfo = await cdp.evalJs(`(() => {
                document.documentElement.style.setProperty('--synth-hud-width', '240px');
                window.synthStatusHudSetState(JSON.stringify({
                    opening: '1', status: 'shown',
                    facts: {
                        speaking: true, mode: 'Standard', profile: 'Companion', corner: 1, stacked: false,
                        target: { name: 'Piper Wright', registration: 'active' }
                    }
                }));
                const hud = document.getElementById('synth-status-hud');
                return {
                    visible: !hud.hidden,
                    name: document.getElementById('target-name').textContent,
                    voice: document.getElementById('voice-badge').textContent,
                    hasProfileRow: Boolean(document.getElementById('profile-row')),
                    widthPx: Math.round(hud.getBoundingClientRect().width),
                };
            })()`);
            assert(hudInfo.visible && hudInfo.name === 'Piper Wright' && hudInfo.voice === 'Speaking', 'status_hud.html failed to render active speaking state');
            assert(!hudInfo.hasProfileRow, 'status_hud.html must not contain legacy #profile-row');
            assert(hudInfo.widthPx === 240, `status_hud.html ignored --synth-hud-width CSS variable (got ${hudInfo.widthPx}px)`);
            await snap('12-status-hud.png');

            // Confirmation (native kinds: trade, payment, action)
            await cdp.navigate(viewUrl('confirmation.html'));
            await checkThemeZeroCsp('confirmation.html');
            const confirmOk = await cdp.evalJs(`(() => {
                window.synthConfirmationSetState(JSON.stringify({
                    opening: '1', status: 'open', kind: 'trade',
                    title: 'Confirm Purchase', message: 'Buy 1x Fusion Core from Arturo for 180 caps?'
                }));
                const tradeOk = !document.getElementById('synth-confirmation').hidden &&
                    document.getElementById('confirmation-message').textContent.includes('Fusion Core');
                window.synthConfirmationSetState(JSON.stringify({
                    opening: '2', status: 'open', kind: 'payment',
                    message: 'Give 100 caps to Piper?'
                }));
                const paymentOk = !document.getElementById('synth-confirmation').hidden &&
                    !document.getElementById('confirmation-give').hidden;
                window.synthConfirmationSetState(JSON.stringify({
                    opening: '3', status: 'open', kind: 'action',
                    message: 'Allow this action?'
                }));
                const actionOk = !document.getElementById('synth-confirmation').hidden &&
                    !document.getElementById('confirmation-allow').hidden;
                return tradeOk && paymentOk && actionOk;
            })()`);
            assert(confirmOk, 'confirmation.html failed for trade/payment/action kinds');
            await snap('13-confirmation.png');

            // Startup view (theme.js zero CSP; no Startup Default button)
            await cdp.navigate(viewUrl('startup.html'));
            await checkThemeZeroCsp('startup.html');
            const startupDefaultAbsent = await cdp.evalJs(`!document.getElementById('startup-default-api')`);
            assert(startupDefaultAbsent, 'startup.html should not have a Default button');
        });

        // ---- 11. In-Game Server Browser (browser.html CSP + .player-browser CSS + Player & Server Home framing) ----
        await runCheck('11. Browser Shell (browser.html LAN CSP, .player-browser CSS, theme.js zero CSP, Player & Home)', async () => {
            await cdp.navigate(viewUrl('browser.html'));
            const playerUrl = `${mockServer.baseUrl}/ui/configuration?tab=player&ingame=1&playthrough=00000000-0000-4000-8000-000000000001`;
            const homeUrl = `${mockServer.baseUrl}/ui/`;

            const cspCheck = await cdp.evalJs(`(() => {
                const meta = document.querySelector('meta[http-equiv="Content-Security-Policy"]');
                window.__browserCmds = [];
                window.__browserCsp = [];
                window.addEventListener('securitypolicyviolation', e => {
                    window.__browserCsp.push({ effective: e.effectiveDirective, violated: e.violatedDirective, blocked: e.blockedURI });
                });
                window.synthBrowserCommand = (raw) => { window.__browserCmds.push(JSON.parse(raw)); };
                window.synthTheme('255, 176, 0');
                const themeHasStyle = Boolean(document.getElementById('synth-theme-game')?.textContent.includes('255, 176, 0'));
                window.synthTheme('26, 255, 128');
                return { csp: meta ? meta.content : '', themeHasStyle, cspViolations: window.__browserCsp.slice() };
            })()`);

            assert(cspCheck.csp.includes("frame-src 'self' http://127.0.0.1:* http://localhost:* http: https:"), `browser.html CSP missing LAN frame-src allowlist: ${cspCheck.csp}`);
            assert(cspCheck.csp.includes("child-src 'self' http://127.0.0.1:* http://localhost:* http: https:"), `browser.html CSP missing LAN child-src allowlist: ${cspCheck.csp}`);
            assert(cspCheck.themeHasStyle && cspCheck.cspViolations.length === 0, 'theme.js failed or caused CSP violation on browser.html');

            const waitForBrowserTitle = async (expected) => {
                const deadline = Date.now() + 4000;
                while (Date.now() < deadline) {
                    const ready = await cdp.evalJs(`(() => {
                        const s = document.getElementById('browser-status');
                        return Boolean(s && s.classList.contains('is-title') && s.textContent === ${JSON.stringify(expected)});
                    })()`);
                    if (ready) return;
                    await new Promise((r) => setTimeout(r, 50));
                }
            };

            // Frame Player page
            await cdp.evalJs(`window.synthBrowserSetState(${JSON.stringify({ opening: '1', status: 'open', url: playerUrl })});`);
            await waitForBrowserTitle('Player');
            const playerState = await cdp.evalJs(`(() => {
                const container = document.getElementById('browser-container');
                const status = document.getElementById('browser-status');
                const frame = document.querySelector('#frame-slot iframe');
                const rect = frame ? frame.getBoundingClientRect() : null;
                const frameTransform = frame ? getComputedStyle(frame).transform : '';
                const realCspViolations = window.__browserCsp.slice();
                // Dispatch synthetic harmless frame-ancestors CSP warning and ensure NO fallback fires!
                const fakeEvt = new Event('securitypolicyviolation');
                Object.defineProperty(fakeEvt, 'effectiveDirective', { value: 'frame-ancestors' });
                Object.defineProperty(fakeEvt, 'violatedDirective', { value: 'frame-ancestors' });
                window.dispatchEvent(fakeEvt);
                return {
                    rootHidden: container.hidden,
                    hasPlayerBrowserClass: container.classList.contains('player-browser'),
                    frameTransform,
                    statusText: status.textContent,
                    isTitle: status.classList.contains('is-title'),
                    frameW: rect ? rect.width : 0,
                    frameH: rect ? rect.height : 0,
                    cspViolations: realCspViolations,
                    cmds: window.__browserCmds,
                };
            })()`);

            assert(!playerState.rootHidden, 'Browser shell should be visible');
            assert(playerState.hasPlayerBrowserClass, 'browser.html missing .player-browser class on Player page');
            assert(playerState.frameTransform === 'none', `.player-browser CSS failed: iframe transform should be none, got '${playerState.frameTransform}'`);
            assert(playerState.statusText === 'Player' && playerState.isTitle, `Expected Player iframe load title, got '${playerState.statusText}'`);
            assert(playerState.frameW > 200 && playerState.frameH > 200, `Player iframe box collapsed (${playerState.frameW}x${playerState.frameH})`);
            assert(playerState.cspViolations.length === 0, `Unexpected CSP violations: ${JSON.stringify(playerState.cspViolations)}`);
            assert(playerState.cmds.length === 0, `Unexpected fallback/close commands fired: ${JSON.stringify(playerState.cmds)}`);
            await snap('14-browser-player.png');

            // Frame Server Home
            await cdp.evalJs(`window.__browserCsp = []; window.synthBrowserSetState(${JSON.stringify({ opening: '2', status: 'open', url: homeUrl })});`);
            await waitForBrowserTitle('Server Home');
            const homeState = await cdp.evalJs(`(() => ({
                statusText: document.getElementById('browser-status').textContent,
                isTitle: document.getElementById('browser-status').classList.contains('is-title'),
                cspViolations: window.__browserCsp,
                cmds: window.__browserCmds,
            }))()`);

            assert(homeState.statusText === 'Server Home' && homeState.isTitle, `Expected Server Home load title, got '${homeState.statusText}'`);
            assert(homeState.cspViolations.length === 0, `Unexpected CSP violations on Server Home: ${JSON.stringify(homeState.cspViolations)}`);
            assert(homeState.cmds.length === 0, `Unexpected fallback fired on Server Home: ${JSON.stringify(homeState.cmds)}`);
        });
    } finally {
        await closeBrowser();
        await mockServer.close();
    }

    const failed = results.filter((r) => !r.ok);
    console.log('');
    console.log(`[synth-rig-verify] Summary: ${results.length - failed.length}/${results.length} checks passed.`);
    if (opts.screenshots) {
        console.log(`[synth-rig-verify] Screenshots saved to: ${opts.outDir}`);
    }
    if (failed.length > 0) {
        for (const f of failed) {
            console.error(`  - ${f.name}: ${f.error}`);
        }
        process.exit(1);
    }
}

runSuite().catch((err) => {
    console.error(`[synth-rig-verify] Fatal error: ${err?.stack || err}`);
    process.exit(1);
});
