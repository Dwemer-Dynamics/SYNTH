#!/usr/bin/env node
/**
 * Browser check for the SYNTH dashboard: loads each given UI route in headless Chrome at 1920px and 390px wide and
 * fails when a page logs a console error or an uncaught exception, fails to load a resource, or scrolls sideways.
 * It also reports the page frame's gutters and whether the top menus are folded into "Pages" (they must be at
 * 1000px and below), and checks that the top bar's menus sit in the same place on every route (no layout shift from
 * the active menu). No dependencies: it drives Chrome over the DevTools protocol with Node's own WebSocket (Node 22+).
 *
 * Usage:
 *   node tools/ui-browser-check.mjs --base http://127.0.0.1:8085/Synthserver [--out shots/] [--chrome <path>]
 *       [--widths 1920,390] [--settle 1200] [--allow <text>]... /ui/?section=control&tab=health /ui/?section=home ...
 *
 * Routes are appended to --base. --out writes one PNG per route and width. Each --allow names text of a known,
 * pre-existing problem (a URL, a message) that is reported as "allowed" instead of failing the page; keep that list
 * short and name its follow-up. Menu positions are compared relative to the frame's gutter, so a page with or without
 * a vertical scrollbar compares the same. Run it against a local `php -S ...
 * router.php` dev server on a test database, never the live dashboard. Exit code 0 when every page passes, 1 otherwise.
 */
import {spawn} from 'node:child_process';
import {mkdtempSync, mkdirSync, rmSync, writeFileSync, existsSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';

const args = process.argv.slice(2);
const option = (name, fallback) => {
    const index = args.indexOf('--' + name);
    if (index === -1) return fallback;
    const [value] = args.splice(index, 2).slice(1);
    return value;
};
const base = option('base', 'http://127.0.0.1:8085').replace(/\/$/, '');
const out = option('out', '');
const widths = option('widths', '1920,390').split(',').map(Number).filter(Boolean);
const settle = Number(option('settle', '1200'));
const chromePath = option('chrome', [
    process.env.CHROME_PATH,
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    '/usr/bin/google-chrome', '/usr/bin/chromium', '/usr/bin/chromium-browser',
].find(path => path && existsSync(path)));
const allowed = [];
for (let index = args.indexOf('--allow'); index !== -1; index = args.indexOf('--allow')) allowed.push(args.splice(index, 2)[1]);
const routes = args.filter(arg => !arg.startsWith('--'));
if (!routes.length || !chromePath) {
    console.error('Usage: node tools/ui-browser-check.mjs --base <url> [--out dir] [--chrome path] <route>...');
    process.exit(2);
}
if (out) mkdirSync(out, {recursive: true});

const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const profile = mkdtempSync(join(tmpdir(), 'synth-ui-check-'));
const chrome = spawn(chromePath, ['--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
    '--remote-debugging-port=0', '--user-data-dir=' + profile, 'about:blank'], {stdio: ['ignore', 'ignore', 'pipe']});

// Chrome prints "DevTools listening on ws://..." on stderr.
const browserUrl = await new Promise((resolve, reject) => {
    let text = '';
    const timer = setTimeout(() => reject(new Error('Chrome did not start.')), 20000);
    chrome.stderr.on('data', chunk => {
        text += chunk;
        const match = text.match(/DevTools listening on (ws:\/\/\S+)/);
        if (match) { clearTimeout(timer); resolve(match[1]); }
    });
    chrome.on('exit', () => reject(new Error('Chrome exited early.')));
});

// One CDP connection; flattened sessions for each page.
const socket = new WebSocket(browserUrl);
await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
let nextId = 0;
const pending = new Map();
const listeners = new Set();
socket.onmessage = ({data}) => {
    const message = JSON.parse(data);
    if (message.id !== undefined && pending.has(message.id)) {
        const {resolve, reject} = pending.get(message.id);
        pending.delete(message.id);
        if (message.error) reject(new Error(message.error.message)); else resolve(message.result);
        return;
    }
    listeners.forEach(listener => listener(message));
};
const send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
    const id = ++nextId;
    pending.set(id, {resolve, reject});
    socket.send(JSON.stringify({id, method, params, ...(sessionId ? {sessionId} : {})}));
});

// Measured in the page after load.
const measure = () => {
    const doc = document.documentElement;
    const frame = document.querySelector('main.synth-page-frame') || document.querySelector('body.synth-shell');
    const style = frame ? getComputedStyle(frame) : null;
    const menus = document.querySelector('.synth-top-menus');
    const all = document.querySelector('.synth-top-all');
    const visible = node => Boolean(node) && getComputedStyle(node).display !== 'none' && node.getBoundingClientRect().width > 0;
    return {
        title: document.title,
        scrollWidth: doc.scrollWidth,
        clientWidth: doc.clientWidth,
        gutterLeft: style ? parseFloat(style.paddingLeft) : null,
        gutterRight: style ? parseFloat(style.paddingRight) : null,
        menusVisible: visible(menus),
        pagesMenuVisible: visible(all),
        activeMenu: document.querySelector('.synth-top-menu.is-current')?.dataset.menu ?? null,
        // Relative to the gutter, so a scrollbar (which narrows the viewport and so the % gutter) is not a shift.
        menuRects: [...document.querySelectorAll('.synth-top-menus > li > .synth-top-menu > summary')]
            .map(node => { const r = node.getBoundingClientRect(); const g = style ? parseFloat(style.paddingLeft) : 0; return [Math.round(r.left - g), Math.round(r.top), Math.round(r.width), Math.round(r.height)].join(','); }),
        pageHeads: document.querySelectorAll('.synth-page-head').length,
    };
};

let failures = 0;
const menuLayouts = new Map();
for (const width of widths) {
    for (const route of routes) {
        const url = base + route;
        const {targetId} = await send('Target.createTarget', {url: 'about:blank'});
        const {sessionId} = await send('Target.attachToTarget', {targetId, flatten: true});
        const problems = [];
        let loaded = false;
        const listener = message => {
            if (message.sessionId !== sessionId) return;
            const {method, params} = message;
            if (method === 'Runtime.consoleAPICalled' && params.type === 'error') {
                problems.push('console.error: ' + params.args.map(arg => arg.value ?? arg.description ?? '').join(' '));
            } else if (method === 'Runtime.exceptionThrown') {
                problems.push('exception: ' + (params.exceptionDetails.exception?.description || params.exceptionDetails.text));
            } else if (method === 'Log.entryAdded' && params.entry.level === 'error') {
                problems.push('log: ' + params.entry.text + (params.entry.url ? ' (' + params.entry.url + ')' : ''));
            } else if (method === 'Page.loadEventFired') {
                loaded = true;
            }
        };
        listeners.add(listener);
        await send('Page.enable', {}, sessionId);
        await send('Runtime.enable', {}, sessionId);
        await send('Log.enable', {}, sessionId);
        await send('Emulation.setDeviceMetricsOverride', {width, height: width > 800 ? 1080 : 844, deviceScaleFactor: 1, mobile: width < 800}, sessionId);
        await send('Page.navigate', {url}, sessionId);
        for (let waited = 0; !loaded && waited < 20000; waited += 100) await sleep(100);
        await sleep(settle);
        const {result} = await send('Runtime.evaluate', {expression: '(' + measure + ')()', returnByValue: true}, sessionId);
        const facts = result.value || {};
        if (!loaded) problems.push('the page did not finish loading in 20s');
        if (facts.scrollWidth > facts.clientWidth) problems.push(`scrolls sideways: ${facts.scrollWidth}px content in ${facts.clientWidth}px`);
        if (width <= 1000 && facts.menusVisible) problems.push('the top menus are not folded into "Pages" at ' + width + 'px');
        if (width > 1000 && facts.menusVisible === false && facts.pagesMenuVisible) problems.push('the top menus are folded at ' + width + 'px');
        if (width > 1000 && facts.menuRects?.length) menuLayouts.set(route, facts.menuRects.join(' | '));
        if (out) {
            const shot = await send('Page.captureScreenshot', {format: 'png', captureBeyondViewport: false}, sessionId);
            const name = route.replace(/^\/+/, '').replace(/[^A-Za-z0-9]+/g, '_').replace(/_+$/, '') || 'root';
            writeFileSync(join(out, `${name}-${width}.png`), Buffer.from(shot.data, 'base64'));
        }
        listeners.delete(listener);
        await send('Target.closeTarget', {targetId});
        const gutters = facts.gutterLeft === null ? 'no frame' : `gutters ${facts.gutterLeft}px/${facts.gutterRight}px (${(100 * facts.gutterLeft / width).toFixed(1)}%)`;
        const failed = problems.some(problem => !allowed.some(text => problem.includes(text)));
        console.log(`${failed ? 'FAIL' : 'ok  '} ${width}px ${route} — ${gutters}, menu ${facts.activeMenu ?? '-'}, ` +
            `${facts.menusVisible ? 'menus shown' : 'menus folded'}, heads ${facts.pageHeads}`);
        problems.forEach(problem => console.log('       ' + (allowed.some(text => problem.includes(text)) ? '(allowed) ' : '') + problem));
        failures += problems.some(problem => !allowed.some(text => problem.includes(text))) ? 1 : 0;
    }
}

// The menus must not move whichever one is active.
const layouts = new Set(menuLayouts.values());
if (layouts.size > 1) {
    failures++;
    console.log('FAIL the top menus are not in the same place on every route:');
    menuLayouts.forEach((layout, route) => console.log(`       ${route}: ${layout}`));
} else if (layouts.size === 1) {
    console.log(`ok   the top menus sit in the same place on all ${menuLayouts.size} wide routes`);
}

socket.close();
chrome.kill();
await sleep(500);
try { rmSync(profile, {recursive: true, force: true}); } catch { /* Chrome may still hold the profile on Windows. */ }
console.log(failures ? `${failures} check(s) failed.` : 'All checks passed.');
process.exit(failures ? 1 : 0);
