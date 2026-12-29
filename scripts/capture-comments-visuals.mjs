import { spawn } from 'node:child_process';
import { mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';

const args = process.argv.slice(2);
const option = (name, fallback) => {
    const index = args.indexOf(name);
    return index >= 0 && args[index + 1] ? args[index + 1] : fallback;
};
const chromePath = option('--chrome', 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe');
const baseUrl = option('--base-url', 'http://127.0.0.1:8080');
const outputDir = path.resolve(option('--output', 'docs/development/evidence/P3-006D'));
const profileDir = path.resolve(option('--profile', 'C:\\tmp\\apersite-p3-006d-cdp-profile'));
const viewports = [
    { name: 'desktop-1440x1000', width: 1440, height: 1000, mobile: false },
    { name: 'mobile-390x844', width: 390, height: 844, mobile: true },
];

await mkdir(outputDir, { recursive: true });
await mkdir(profileDir, { recursive: true });
const chrome = spawn(chromePath, [
    '--headless=new', '--disable-gpu', '--disable-extensions', '--disable-background-networking',
    '--disable-default-apps', '--disable-sync', '--metrics-recording-only', '--mute-audio',
    '--no-first-run', '--no-default-browser-check', '--remote-debugging-address=127.0.0.1',
    '--remote-debugging-port=0', `--user-data-dir=${profileDir}`, 'about:blank',
], { stdio: ['ignore', 'ignore', 'pipe'], windowsHide: true });

let stderr = '';
const endpoint = await new Promise((resolve, reject) => {
    const timeout = setTimeout(() => reject(new Error(`Chrome DevTools endpoint timeout. ${stderr}`)), 15000);
    chrome.once('error', reject);
    chrome.stderr.setEncoding('utf8');
    chrome.stderr.on('data', (chunk) => {
        stderr += chunk;
        const match = stderr.match(/DevTools listening on (ws:\/\/[^\s]+)/);
        if (match) { clearTimeout(timeout); resolve(match[1]); }
    });
});
const socket = new WebSocket(endpoint);
await new Promise((resolve, reject) => {
    socket.addEventListener('open', resolve, { once: true });
    socket.addEventListener('error', reject, { once: true });
});
let messageId = 0;
const pending = new Map();
const runtimeErrors = [];
socket.addEventListener('message', (event) => {
    const message = JSON.parse(event.data);
    if (message.id && pending.has(message.id)) {
        const request = pending.get(message.id);
        pending.delete(message.id);
        if (message.error) request.reject(new Error(`${request.method}: ${message.error.message}`));
        else request.resolve(message.result);
    } else if (message.method === 'Runtime.exceptionThrown' || (message.method === 'Log.entryAdded' && message.params?.entry?.level === 'error')) {
        runtimeErrors.push(message);
    }
});
const send = (method, params = {}, sessionId) => new Promise((resolve, reject) => {
    const id = ++messageId;
    pending.set(id, { resolve, reject, method });
    socket.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
});
const sleep = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

let targetId;
let sessionId;
const results = [];
let aggregate;
const evaluate = async (expression) => {
    const response = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true }, sessionId);
    if (response.exceptionDetails) throw new Error(response.exceptionDetails.text || 'Runtime evaluation failed.');
    return response.result?.value;
};
const navigate = async (url) => {
    await send('Page.navigate', { url }, sessionId);
    const deadline = Date.now() + 15000;
    while (Date.now() < deadline && await evaluate('document.readyState') !== 'complete') await sleep(150);
    await evaluate('Promise.race([document.fonts.ready, new Promise((resolve) => setTimeout(resolve, 1500))]).then(() => new Promise((resolve) => setTimeout(resolve, 250)))');
};
const click = async (selector) => {
    const point = await evaluate(`(() => { const e=document.querySelector(${JSON.stringify(selector)}); if(!e)return null; const r=e.getBoundingClientRect(); return {x:r.left+r.width/2,y:r.top+r.height/2}; })()`);
    if (!point) throw new Error(`Missing click target ${selector}`);
    await send('Input.dispatchMouseEvent', { type: 'mousePressed', x: point.x, y: point.y, button: 'left', clickCount: 1 }, sessionId);
    await send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: point.x, y: point.y, button: 'left', clickCount: 1 }, sessionId);
};
const screenshot = async (name) => {
    const shot = await send('Page.captureScreenshot', { format: 'png', fromSurface: true, captureBeyondViewport: false }, sessionId);
    await writeFile(path.join(outputDir, name), Buffer.from(shot.data, 'base64'));
};

try {
    ({ targetId } = await send('Target.createTarget', { url: 'about:blank' }));
    ({ sessionId } = await send('Target.attachToTarget', { targetId, flatten: true }));
    await send('Page.enable', {}, sessionId);
    await send('Runtime.enable', {}, sessionId);
    await send('Log.enable', {}, sessionId);

    for (const viewport of viewports) {
        await send('Emulation.setDeviceMetricsOverride', {
            width: viewport.width, height: viewport.height, deviceScaleFactor: 1, mobile: viewport.mobile,
            screenWidth: viewport.width, screenHeight: viewport.height,
        }, sessionId);
        await navigate(`${baseUrl}/?album=fixture-album`);
        await click('[data-album-card]');
        await sleep(150);
        await click('[data-viewer-fullscreen]');
        await sleep(250);
        await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: viewport.width / 2, y: viewport.height * 0.8 }, sessionId);
        await sleep(100);
        await click('[data-comments-open]');
        const deadline = Date.now() + 8000;
        while (Date.now() < deadline && await evaluate("document.querySelectorAll('[data-comment-list] .comment-item').length") < 2) await sleep(150);

        const beforeDrag = await evaluate(`(() => {
            const panel=document.querySelector('[data-comment-panel]'); const body=panel.querySelector('[data-comment-panel-body]'); const r=panel.getBoundingClientRect();
            return { hidden:panel.hidden, ariaHidden:panel.getAttribute('aria-hidden'), width:r.width, height:r.height, left:r.left, top:r.top, right:r.right, bottom:r.bottom,
                viewportWidth:innerWidth, viewportHeight:innerHeight, comments:panel.querySelectorAll('.comment-item').length,
                bodyOverflow:getComputedStyle(body).overflowY, background:getComputedStyle(panel).backgroundColor,
                mobile:matchMedia('(max-width: 768px)').matches };
        })()`);
        let afterDrag = null;
        if (!viewport.mobile) {
            const start = await evaluate(`(() => { const r=document.querySelector('[data-comment-drag-handle]').getBoundingClientRect(); return {x:r.left+20,y:r.top+20}; })()`);
            await send('Input.dispatchMouseEvent', { type: 'mousePressed', x: start.x, y: start.y, button: 'left', clickCount: 1 }, sessionId);
            await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: 80, y: 120, button: 'left', buttons: 1 }, sessionId);
            await send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: 80, y: 120, button: 'left', clickCount: 1 }, sessionId);
            afterDrag = await evaluate(`(() => { const p=document.querySelector('[data-comment-panel]').getBoundingClientRect(); return {left:p.left,top:p.top,right:p.right,bottom:p.bottom}; })()`);
        }
        await click('[data-comment-list] .comment-item__reply');
        const reply = await evaluate(`(() => { const form=document.querySelector('[data-comment-panel] [data-comment-form]'); return {id:form.querySelector('[name="reply_to_comment_id"]').value,label:form.querySelector('[data-comment-reply]').textContent,visible:!form.querySelector('[data-comment-reply]').hidden}; })()`);
        await click('[data-comment-collapse]');
        const collapsed = await evaluate("document.querySelector('[data-comment-panel]').classList.contains('is-collapsed')");
        await click('[data-comment-collapse]');
        await screenshot(`comments-panel-${viewport.name}.png`);
        await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape' }, sessionId);
        await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Escape', code: 'Escape' }, sessionId);
        await sleep(50);
        const escapeClose = await evaluate(`(() => ({
            panelHidden:document.querySelector('[data-comment-panel]').hidden,
            fullscreen:document.fullscreenElement===document.querySelector('[data-album-viewer]')
        }))()`);
        results.push({ ...viewport, beforeDrag, afterDrag, reply, collapsed, escapeClose });
    }

    await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 1000, deviceScaleFactor: 1, mobile: false, screenWidth: 1440, screenHeight: 1000 }, sessionId);
    await navigate(`${baseUrl}/comments/`);
    const deadline = Date.now() + 8000;
    while (Date.now() < deadline && await evaluate("document.querySelectorAll('[data-comment-list] .comment-item').length") < 3) await sleep(150);
    aggregate = await evaluate(`(() => ({
        status:document.querySelector('[data-comment-status]')?.textContent || '', comments:document.querySelectorAll('[data-comment-list] .comment-item').length,
        mediaLinks:document.querySelectorAll('.comment-item__media a').length, replyButtons:document.querySelectorAll('.comment-item__reply').length,
        nameMax:document.querySelector('[name="name"]')?.maxLength, commentMax:document.querySelector('[name="comment"]')?.maxLength,
        warning:document.querySelector('.comment-form__warning')?.textContent || '', overflowX:Math.max(0,document.documentElement.scrollWidth-innerWidth),
        scripts:Array.from(document.scripts).map((s)=>s.src).filter((src)=>src.includes('comments.js'))
    }))()`);
    await screenshot('comments-aggregate-desktop-1440x1000.png');
    await writeFile(path.join(outputDir, 'comments-browser-metrics.json'), `${JSON.stringify({ baseUrl, results, aggregate, runtimeErrorCount: runtimeErrors.length, runtimeErrors }, null, 2)}\n`, 'utf8');
} finally {
    if (targetId) await send('Target.closeTarget', { targetId }).catch(() => undefined);
    socket.close();
    chrome.kill();
}

for (const result of results) {
    const panel = result.beforeDrag;
    if (panel.hidden || panel.ariaHidden !== 'false' || panel.comments !== 2 || panel.bodyOverflow !== 'auto' ||
        panel.left < 0 || panel.top < 0 || panel.right > panel.viewportWidth + 1 || panel.bottom > panel.viewportHeight + 1 ||
        !result.reply.visible || !result.reply.id || !result.collapsed || !result.escapeClose.panelHidden || !result.escapeClose.fullscreen) {
        throw new Error(`Panel contract failed for ${result.name}: ${JSON.stringify(result)}`);
    }
    if (result.mobile && panel.width < panel.viewportWidth * 0.95) throw new Error(`Mobile drawer is not near-full width: ${JSON.stringify(panel)}`);
    if (!result.mobile && (panel.width < panel.viewportWidth * 0.28 || panel.width > panel.viewportWidth * 0.40 || !result.afterDrag ||
        result.afterDrag.left < 0 || result.afterDrag.top < 0 || result.afterDrag.right > panel.viewportWidth + 1 || result.afterDrag.bottom > panel.viewportHeight + 1)) {
        throw new Error(`Desktop panel/drag contract failed: ${JSON.stringify(result)}`);
    }
}
if (aggregate.comments !== 3 || aggregate.mediaLinks !== 2 || aggregate.replyButtons !== 3 || aggregate.nameMax !== 40 || aggregate.commentMax !== 1000 ||
    !aggregate.warning.includes('不可自行删除') || aggregate.overflowX !== 0 || aggregate.scripts.length !== 1) {
    throw new Error(`Aggregate page contract failed: ${JSON.stringify(aggregate)}`);
}
if (runtimeErrors.length > 0) throw new Error(`Browser runtime reported ${runtimeErrors.length} errors.`);
console.log(`COMMENTS VISUAL CAPTURE PASSED (${results.length} panel viewports + aggregate)`);
console.log(`output=${outputDir}`);
console.log(`profile=${profileDir}`);
