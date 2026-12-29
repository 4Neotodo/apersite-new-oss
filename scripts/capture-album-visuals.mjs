import { spawn } from 'node:child_process';
import { mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';

const args = process.argv.slice(2);
const option = (name, fallback) => {
    const index = args.indexOf(name);
    return index >= 0 && args[index + 1] ? args[index + 1] : fallback;
};

const chromePath = option('--chrome', 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe');
const targetUrl = option('--url', 'http://127.0.0.1:8080/?album=fixture-album');
const outputDir = path.resolve(option('--output', 'docs/development/evidence/P3-006C'));
const profileDir = path.resolve(option('--profile', 'C:\\tmp\\apersite-p3-006c-cdp-profile'));
const remoteDebuggingPort = Number.parseInt(option('--port', '9229'), 10);
const headed = args.includes('--headed');
const connectExisting = args.includes('--connect-existing');
const requireVideo = !args.includes('--allow-no-video');
const viewports = [
    { name: 'desktop-1440x1000', width: 1440, height: 1000, mobile: false, columns: 6 },
    { name: 'tablet-1024x1024', width: 1024, height: 1024, mobile: true, columns: 3 },
    { name: 'small-tablet-768x1024', width: 768, height: 1024, mobile: true, columns: 3 }, // Owner 2026-11-21: updated to the accepted 0.8.x layout (was: 2 columns)
    { name: 'mobile-390x844', width: 390, height: 844, mobile: true, columns: 2 }, // Owner 2026-11-21: updated to the accepted 0.8.x layout (was: 1 column)
];

await mkdir(outputDir, { recursive: true });
if (!connectExisting) {
    await mkdir(profileDir, { recursive: true });
}

let debuggingPortOccupied = false;
try {
    const response = await fetch(`http://127.0.0.1:${remoteDebuggingPort}/json/version`);
    debuggingPortOccupied = response.ok;
} catch {
    // Expected when the dedicated port is free.
}
if (debuggingPortOccupied && !connectExisting) {
    throw new Error(`Remote debugging port ${remoteDebuggingPort} is already in use.`);
}
if (!debuggingPortOccupied && connectExisting) {
    throw new Error(`No browser is listening on remote debugging port ${remoteDebuggingPort}.`);
}

const chrome = connectExisting ? null : spawn(chromePath, [
    ...(headed ? [] : ['--headless=new']),
    '--disable-gpu',
    '--disable-extensions',
    '--disable-component-extensions-with-background-pages',
    '--disable-background-networking',
    '--disable-default-apps',
    '--disable-sync',
    '--metrics-recording-only',
    '--mute-audio',
    '--no-first-run',
    '--no-default-browser-check',
    '--remote-debugging-address=127.0.0.1',
    `--remote-debugging-port=${remoteDebuggingPort}`,
    `--user-data-dir=${profileDir}`,
    'about:blank',
], { stdio: ['ignore', 'ignore', 'pipe'], windowsHide: true });

let stderr = '';
let launchError = null;
chrome?.once('error', (error) => { launchError = error; });
if (chrome?.stderr) {
    chrome.stderr.setEncoding('utf8');
    chrome.stderr.on('data', (chunk) => { stderr += chunk; });
}

let endpoint = '';
const endpointDeadline = Date.now() + 15000;
while (Date.now() < endpointDeadline && endpoint === '') {
    if (launchError) throw launchError;
    try {
        const response = await fetch(`http://127.0.0.1:${remoteDebuggingPort}/json/version`);
        if (response.ok) endpoint = (await response.json()).webSocketDebuggerUrl || '';
    } catch {
        // The dedicated browser process is still starting.
    }
    if (endpoint === '') await new Promise((resolve) => setTimeout(resolve, 200));
}
if (endpoint === '') {
    throw new Error(`Chrome DevTools endpoint timeout on port ${remoteDebuggingPort}. ${stderr}`);
}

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
        if (message.error) {
            request.reject(new Error(`${request.method}: ${message.error.message}`));
        } else {
            request.resolve(message.result);
        }
        return;
    }
    if (message.method === 'Runtime.exceptionThrown' ||
        (message.method === 'Log.entryAdded' && message.params?.entry?.level === 'error')) {
        runtimeErrors.push(message);
    }
});

const send = (method, params = {}, sessionId = undefined) => new Promise((resolve, reject) => {
    const id = ++messageId;
    pending.set(id, { resolve, reject, method });
    socket.send(JSON.stringify({ id, method, params, ...(sessionId ? { sessionId } : {}) }));
});
const sleep = (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds));

let targetId;
let sessionId;
const results = [];
let reducedMotion;

const evaluate = async (expression) => {
    const response = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true }, sessionId);
    return response.result?.value;
};

const evaluateWithUserGesture = async (expression) => {
    const response = await send('Runtime.evaluate', {
        expression,
        returnByValue: true,
        awaitPromise: true,
        userGesture: true,
    }, sessionId);
    return response.result?.value;
};

const navigate = async () => {
    await send('Page.navigate', { url: targetUrl }, sessionId);
    const deadline = Date.now() + 15000;
    while (Date.now() < deadline) {
        if (await evaluate('document.readyState') === 'complete') {
            break;
        }
        await sleep(200);
    }
    await evaluate('Promise.race([document.fonts.ready, new Promise((resolve) => setTimeout(resolve, 2000))]).then(() => new Promise((resolve) => setTimeout(resolve, 350)))');
    await evaluate(`Promise.race([
        Promise.all(Array.from(document.querySelectorAll('.album-card img')).map((image) => {
            if (image.complete && image.naturalWidth > 0) {
                return image.decode?.().catch(() => undefined);
            }
            return new Promise((resolve) => {
                image.addEventListener('load', resolve, { once: true });
                image.addEventListener('error', resolve, { once: true });
            });
        })),
        new Promise((resolve) => setTimeout(resolve, 10000)),
    ])`);
};

const screenshot = async (name) => {
    const result = await send('Page.captureScreenshot', { format: 'png', fromSurface: true, captureBeyondViewport: false }, sessionId);
    await writeFile(path.join(outputDir, name), Buffer.from(result.data, 'base64'));
};

const clickSelector = async (selector) => {
    const point = await evaluate(`(() => {
        const element = document.querySelector(${JSON.stringify(selector)});
        if (!element) return null;
        const rect = element.getBoundingClientRect();
        return { x: rect.left + rect.width / 2, y: rect.top + rect.height / 2 };
    })()`);
    if (!point) {
        throw new Error(`Cannot click missing selector: ${selector}`);
    }
    await send('Input.dispatchMouseEvent', { type: 'mousePressed', x: point.x, y: point.y, button: 'left', clickCount: 1 }, sessionId);
    await send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: point.x, y: point.y, button: 'left', clickCount: 1 }, sessionId);
};

const pressKey = async (key, code = key) => {
    await send('Input.dispatchKeyEvent', { type: 'keyDown', key, code }, sessionId);
    await send('Input.dispatchKeyEvent', { type: 'keyUp', key, code }, sessionId);
};

try {
    ({ targetId } = await send('Target.createTarget', { url: 'about:blank' }));
    ({ sessionId } = await send('Target.attachToTarget', { targetId, flatten: true }));
    await send('Page.enable', {}, sessionId);
    await send('Runtime.enable', {}, sessionId);
    await send('Log.enable', {}, sessionId);

    for (const viewport of viewports) {
        await send('Emulation.setDeviceMetricsOverride', {
            width: viewport.width,
            height: viewport.height,
            deviceScaleFactor: 1,
            mobile: viewport.mobile,
            screenWidth: viewport.width,
            screenHeight: viewport.height,
        }, sessionId);
        await navigate();

        const l1 = await evaluate(`(() => {
            const grid = document.querySelector('.album-grid');
            const card = document.querySelector('[data-album-card]');
            const cardMedia = card?.querySelector('.album-card__media');
            const image = card?.querySelector('img');
            const title = document.querySelector('.album-title');
            const cardRect = card?.getBoundingClientRect();
            const mediaRect = cardMedia?.getBoundingClientRect();
            return {
                readyState: document.readyState,
                overflowX: Math.max(0, document.documentElement.scrollWidth - innerWidth),
                cardImagesReady: Array.from(document.querySelectorAll('.album-card img')).every((item) => item.complete && item.naturalWidth > 0),
                gridColumns: grid ? getComputedStyle(grid).gridTemplateColumns.split(' ').filter(Boolean).length : 0,
                cardCount: document.querySelectorAll('[data-album-card]').length,
                slideCount: document.querySelectorAll('[data-viewer-slide]').length,
                videoIndex: Array.from(document.querySelectorAll('[data-viewer-slide]')).findIndex((slide) => slide.dataset.mediaType === 'video'),
                card: cardRect ? { width: cardRect.width, height: cardRect.height } : null,
                cardMedia: mediaRect ? { width: mediaRect.width, height: mediaRect.height } : null,
                imageFit: image ? getComputedStyle(image).objectFit : null,
                titleSize: title ? parseFloat(getComputedStyle(title).fontSize) : 0,
                titleAlign: title ? getComputedStyle(title).textAlign : null,
                titleLeft: title?.getBoundingClientRect().left ?? null,
                gridLeft: grid?.getBoundingClientRect().left ?? null,
                canvas: getComputedStyle(document.body).backgroundColor,
                scripts: Array.from(document.scripts).map((script) => script.src).filter((src) => src.includes('apersite-theme')),
            };
        })()`);
        const l1Screenshot = `album-l1-${viewport.name}.png`;
        await screenshot(l1Screenshot);

        const navigationBefore = await send('Page.getNavigationHistory', {}, sessionId);
        await clickSelector('[data-album-card]');
        await sleep(1100);
        const navigationOpen = await send('Page.getNavigationHistory', {}, sessionId);
        const l2 = await evaluate(`(() => {
            const viewer = document.querySelector('[data-album-viewer]');
            const slide = viewer.querySelector('[data-viewer-slide].is-active');
            const media = slide?.querySelector('img, video');
            const mediaRect = media?.getBoundingClientRect();
            const caption = slide?.querySelector('[data-viewer-caption]');
            const captionRect = caption?.getBoundingClientRect();
            const title = caption?.querySelector('h3');
            const body = caption?.querySelector('p');
            const titleStyle = title ? getComputedStyle(title) : null;
            const bodyStyle = body ? getComputedStyle(body) : null;
            const viewerRect = viewer.getBoundingClientRect();
            return {
                hidden: viewer.hidden,
                ariaHidden: viewer.getAttribute('aria-hidden'),
                bodyOpen: document.body.classList.contains('album-viewer-open'),
                activeIndex: Number(slide?.dataset.mediaIndex),
                activeAsset: slide?.dataset.assetId || null,
                activeType: slide?.dataset.mediaType || null,
                media: mediaRect ? { width: mediaRect.width, height: mediaRect.height } : null,
                mediaFit: media ? getComputedStyle(media).objectFit : null,
                caption: captionRect ? { width: captionRect.width, top: captionRect.top } : null,
                captionGap: mediaRect && captionRect ? captionRect.top - mediaRect.bottom : null,
                centeredGroupDelta: mediaRect && captionRect
                    ? Math.abs((mediaRect.top - viewerRect.top) - (viewerRect.bottom - captionRect.bottom))
                    : null,
                titleStyle: titleStyle ? {
                    fontFamily: titleStyle.fontFamily,
                    fontSize: parseFloat(titleStyle.fontSize),
                    fontWeight: titleStyle.fontWeight,
                    lineHeight: parseFloat(titleStyle.lineHeight),
                    letterSpacing: parseFloat(titleStyle.letterSpacing),
                    textAlign: titleStyle.textAlign,
                } : null,
                bodyStyle: bodyStyle ? {
                    display: bodyStyle.display,
                    textAlign: bodyStyle.textAlign,
                    right: body.getBoundingClientRect().right,
                    titleRight: title?.getBoundingClientRect().right ?? null,
                    left: body.getBoundingClientRect().left,
                    captionLeft: captionRect.left,
                    captionRight: captionRect.right,
                    titleLeft: title?.getBoundingClientRect().left ?? null,
                } : null,
                closeFocused: document.activeElement === viewer.querySelector('[data-viewer-close]'),
                controls: Array.from(viewer.querySelectorAll('.album-viewer__control')).map((control) => {
                    const rect = control.getBoundingClientRect();
                    return { label: control.getAttribute('aria-label'), width: rect.width, height: rect.height };
                }),
                autoplayDelay: viewer.dataset.autoplayDelay,
                autoplayPressed: viewer.querySelector('[data-viewer-autoplay]')?.getAttribute('aria-pressed'),
                videoEagerSource: viewer.querySelector('[data-video]')?.getAttribute('src') ?? null,
                viewer: (() => { const rect = viewer.getBoundingClientRect(); return { top: rect.top, bottom: rect.bottom }; })(),
                headerBottom: document.querySelector('.site-header')?.getBoundingClientRect().bottom ?? null,
                footerTop: document.querySelector('.site-footer')?.getBoundingClientRect().top ?? null,
                actionOpacity: parseFloat(getComputedStyle(viewer.querySelector('.album-viewer__actions')).opacity),
                arrowGlyphs: Array.from(viewer.querySelectorAll('.album-viewer__control--previous .aper-direction-glyph, .album-viewer__control--next .aper-direction-glyph')).map((icon) => ({
                    text: icon.textContent,
                    fontSize: parseFloat(getComputedStyle(icon).fontSize),
                })),
                fullscreenEnabled: document.fullscreenEnabled,
            };
        })()`);

        const activeMediaPoint = await evaluate(`(() => {
            const media = document.querySelector('[data-viewer-slide].is-active img, [data-viewer-slide].is-active video');
            const rect = media?.getBoundingClientRect();
            return rect ? { x: rect.right - 20, y: rect.top + 20 } : null;
        })()`);
        if (activeMediaPoint) {
            await evaluate(`(() => {
                const viewer = document.querySelector('[data-album-viewer]');
                viewer.dispatchEvent(new PointerEvent('pointermove', {
                    bubbles: true,
                    pointerType: 'mouse',
                    clientX: ${activeMediaPoint.x},
                    clientY: ${activeMediaPoint.y},
                }));
            })()`);
            await sleep(350);
        }
        l2.mediaHover = await evaluate(`(() => {
            const viewer = document.querySelector('[data-album-viewer]');
            const media = viewer.querySelector('[data-viewer-slide].is-active img, [data-viewer-slide].is-active video');
            const actions = viewer.querySelector('.album-viewer__actions');
            const mediaRect = media?.getBoundingClientRect();
            const actionRect = actions?.getBoundingClientRect();
            return {
                active: viewer.classList.contains('is-media-hovered'),
                opacity: actions ? parseFloat(getComputedStyle(actions).opacity) : 0,
                controlOpacity: actions ? parseFloat(getComputedStyle(actions.querySelector('.album-viewer__control')).opacity) : 0,
                insideMedia: Boolean(mediaRect && actionRect && actionRect.top >= mediaRect.top - 1 && actionRect.right <= mediaRect.right + 1),
            };
        })()`);
        const l2Screenshot = `album-l2-${viewport.name}.png`;
        await screenshot(l2Screenshot);

        l2.hoverAutoplayAdvanced = null;
        if (viewport.name === 'desktop-1440x1000') {
            const beforeHoverAutoplay = await evaluate("document.querySelector('[data-viewer-slide].is-active')?.dataset.assetId");
            await sleep(4500); // 3000ms rhythm + decode-managed cross-fade; 3200 was too tight
            const afterHoverAutoplay = await evaluate("document.querySelector('[data-viewer-slide].is-active')?.dataset.assetId");
            // The viewer deliberately does not autoplay while document.hidden or under
            // prefers-reduced-motion (Windows "animation effects" off makes Chrome report
            // reduce), so the check only runs where autoplay is expected.
            const pageHidden = await evaluate("document.hidden || matchMedia('(prefers-reduced-motion: reduce)').matches");
            l2.hoverAutoplayAdvanced = pageHidden ? null : Boolean(beforeHoverAutoplay && afterHoverAutoplay && beforeHoverAutoplay !== afterHoverAutoplay);
        }
        await evaluate("document.querySelector('[data-viewer-autoplay]')?.click()");
        let resetIndex = await evaluate("Number(document.querySelector('[data-viewer-slide].is-active')?.dataset.mediaIndex)");
        while (resetIndex > 0) {
            await evaluate("document.querySelector('[data-viewer-previous]')?.click()");
            await sleep(20);
            resetIndex -= 1;
        }
        for (let step = 0; step < l1.videoIndex; step += 1) {
            await evaluate("document.querySelector('[data-viewer-next]')?.click()");
            await sleep(20);
        }
        await sleep(250);
        const video = await evaluate(`(() => {
            const viewer = document.querySelector('[data-album-viewer]');
            const slide = viewer.querySelector('[data-viewer-slide].is-active');
            const video = slide?.querySelector('[data-video]');
            return {
                activeIndex: Number(slide?.dataset.mediaIndex),
                activeAsset: slide?.dataset.assetId || null,
                activeType: slide?.dataset.mediaType || null,
                sourceLoaded: video?.hasAttribute('src') || false,
                source: video?.getAttribute('src') || null,
                controls: video?.controls || false,
                preload: video?.preload || null,
                status: viewer.querySelector('[data-viewer-status]')?.textContent || '',
            };
        })()`);
        if (viewport.name === 'desktop-1440x1000' && l1.videoIndex >= 1) {
            await screenshot('album-l2-video-desktop-1440x1000.png');
        }
        const navigationAfterSlide = await send('Page.getNavigationHistory', {}, sessionId);

        for (let step = 0; step < l1.videoIndex; step += 1) {
            await evaluate("document.querySelector('[data-viewer-previous]')?.click()");
            await sleep(20);
        }
        await sleep(100);
        const videoReset = await evaluate(`(() => {
            const video = document.querySelector('[data-video]');
            return { source: video?.getAttribute('src') ?? null, activeIndex: Number(document.querySelector('[data-viewer-slide].is-active')?.dataset.mediaIndex) };
        })()`);

        let swipe = null; // Owner 2026-11-21: updated to the accepted 0.8.x layout (synthetic swipe now needs pointerType touch + isPrimary, as R12c paging only accepts touch gestures)
        if (viewport.name === 'mobile-390x844') {
            swipe = await evaluate(`(() => {
                const media = document.querySelector('[data-viewer-slide].is-active img');
                media.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, pointerId: 1, pointerType: 'touch', isPrimary: true, clientX: 310, clientY: 420 }));
                media.dispatchEvent(new PointerEvent('pointerup', { bubbles: true, pointerId: 1, pointerType: 'touch', isPrimary: true, clientX: 100, clientY: 420 }));
                const slide = document.querySelector('[data-viewer-slide].is-active');
                return { activeIndex: Number(slide?.dataset.mediaIndex), activeType: slide?.dataset.mediaType || null };
            })()`);
            await pressKey('ArrowLeft', 'ArrowLeft');
            await sleep(600) // Owner 2026-11-21: updated to the accepted 0.8.x layout (was 100ms: a touch gesture now suppresses clicks for 500ms);
        }
        if (viewport.name === 'desktop-1440x1000') {
            await evaluate("document.querySelector('[data-viewer-next]')?.click()");
            await evaluate("document.querySelector('[data-viewer-next]')?.click()");
            await sleep(100);
        }

        await evaluateWithUserGesture("document.querySelector('[data-viewer-fullscreen]')?.click()");
        const fullscreenDeadline = Date.now() + 2500;
        while (Date.now() < fullscreenDeadline && !(await evaluate("document.fullscreenElement === document.querySelector('[data-album-viewer]')"))) {
            await sleep(50);
        }
        await evaluate(`(() => {
            const viewer = document.querySelector('[data-album-viewer]');
            viewer.dispatchEvent(new PointerEvent('pointermove', {
                bubbles: true,
                pointerType: 'mouse',
                clientX: ${viewport.width / 2},
                clientY: ${viewport.height * 0.75},
            }));
        })()`);
        await sleep(100);
        const l3 = await evaluate(`(() => {
            const viewer = document.querySelector('[data-album-viewer]');
            const media = viewer.querySelector('[data-viewer-slide].is-active img, [data-viewer-slide].is-active video');
            const rect = media?.getBoundingClientRect();
            const caption = viewer.querySelector('[data-viewer-slide].is-active [data-viewer-caption]');
            const title = caption?.querySelector('h3');
            const body = caption?.querySelector('p');
            const commentButton = caption?.querySelector('.album-viewer__comments-open');
            const captionStyle = caption ? getComputedStyle(caption) : null;
            return {
                fullscreen: document.fullscreenElement === viewer,
                viewerFullscreenClass: viewer.classList.contains('is-fullscreen'),
                captionVisible: viewer.classList.contains('is-caption-visible'),
                autoplayPressed: viewer.querySelector('[data-viewer-autoplay]')?.getAttribute('aria-pressed'),
                fullscreenButtonVisible: getComputedStyle(viewer.querySelector('[data-viewer-fullscreen]')).display !== 'none',
                media: rect ? { width: rect.width, height: rect.height } : null,
                mediaFit: media ? getComputedStyle(media).objectFit : null,
                titleFontSize: title ? parseFloat(getComputedStyle(title).fontSize) : null,
                bodyFontSize: body ? parseFloat(getComputedStyle(body).fontSize) : null,
                titleAlign: title ? getComputedStyle(title).textAlign : null,
                bodyAlign: body ? getComputedStyle(body).textAlign : null,
                captionHeight: caption?.getBoundingClientRect().height ?? null,
                captionMinHeight: captionStyle ? parseFloat(captionStyle.minHeight) : null,
                commentBackground: commentButton ? getComputedStyle(commentButton).backgroundColor : null,
                status: viewer.querySelector('[data-viewer-status]')?.textContent || '',
            };
        })()`);
        const l3Screenshot = `album-l3-${viewport.name}.png`;
        await screenshot(l3Screenshot);

        let idleInteraction = null;
        if (viewport.name === 'desktop-1440x1000') {
            const clickFullscreenAt = async (x, y, snap = true) => {
                // Owner 2026-11-21: updated to the accepted 0.8.x layout (was: fixed points; a letterboxed work leaves the point outside the media, where a click does not page)
                if (snap) {
                    const box = await evaluate(`(() => { const m = document.querySelector('[data-viewer-slide].is-active img, [data-viewer-slide].is-active video'); const r = m?.getBoundingClientRect(); return r ? { left: r.left, width: r.width } : null; })()`);
                    if (box && (x < box.left || x > box.left + box.width)) x = box.left + box.width * (x < viewport.width / 2 ? 0.25 : 0.75);
                    // A point that lands on the caption label does not page; use the middle of the work instead.
                    const onLabel = await evaluate(`Boolean(document.elementFromPoint(${x}, ${y})?.closest('.album-viewer__label'))`);
                    if (onLabel) y = viewport.height * 0.4;
                }
                await send('Input.dispatchMouseEvent', { type: 'mousePressed', x, y, button: 'left', clickCount: 1 }, sessionId);
                await send('Input.dispatchMouseEvent', { type: 'mouseReleased', x, y, button: 'left', clickCount: 1 }, sessionId);
                await sleep(450); // Owner 2026-11-21: updated to the accepted 0.8.x layout (was 50ms: the slide cross-fade now swallows clicks that arrive sooner);
            };
            const leftClickX = viewport.width * 0.25;
            const rightClickX = viewport.width * 0.75;
            const clickY = viewport.height * 0.75;
            const visibleStart = await evaluate(`(() => ({
                index: Number(document.querySelector('[data-viewer-slide].is-active')?.dataset.mediaIndex),
                count: document.querySelectorAll('[data-viewer-slide]').length,
            }))()`);
            await clickFullscreenAt(leftClickX, clickY);
            const visibleAfterLeft = await evaluate("Number(document.querySelector('[data-viewer-slide].is-active')?.dataset.mediaIndex)");
            await clickFullscreenAt(rightClickX, clickY);
            const visibleAfterRight = await evaluate("Number(document.querySelector('[data-viewer-slide].is-active')?.dataset.mediaIndex)");
            for (let step = 0; step < visibleStart.index; step += 1) {
                await evaluate("document.querySelector('[data-viewer-previous]')?.click()");
                await sleep(20);
            }
            const cycleStart = await evaluate("Number(document.querySelector('[data-viewer-slide].is-active')?.dataset.mediaIndex)");
            await clickFullscreenAt(leftClickX, clickY);
            const cycleAfterLeft = await evaluate("Number(document.querySelector('[data-viewer-slide].is-active')?.dataset.mediaIndex)");
            // Owner 2026-11-21: updated to the accepted 0.8.x layout (was: fixed point at width-30 / height/2, which now misses the 40px next control and lands on the video)
            const nextCentre = await evaluate(`(() => { const r = document.querySelector('[data-viewer-next]').getBoundingClientRect(); return { x: r.left + r.width / 2, y: r.top + r.height / 2 }; })()`);
            await clickFullscreenAt(nextCentre.x, nextCentre.y, false);
            const cycleAfterRight = await evaluate("Number(document.querySelector('[data-viewer-slide].is-active')?.dataset.mediaIndex)");
            for (let step = 0; step < visibleStart.index; step += 1) {
                await evaluate("document.querySelector('[data-viewer-next]')?.click()");
                await sleep(20);
            }
            await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: leftClickX, y: clickY, button: 'none' }, sessionId);
            await sleep(2100);
            const idleLeft = await evaluate(`(() => {
                const viewer = document.querySelector('[data-album-viewer]');
                return {
                    idle: viewer.classList.contains('is-idle'),
                    captionVisible: viewer.classList.contains('is-caption-visible'),
                    cursor: getComputedStyle(viewer).cursor,
                    index: Number(viewer.querySelector('[data-viewer-slide].is-active')?.dataset.mediaIndex),
                };
            })()`);
            await clickFullscreenAt(leftClickX, clickY);
            const afterHiddenLeft = await evaluate(`(() => {
                const viewer = document.querySelector('[data-album-viewer]');
                return {
                    idle: viewer.classList.contains('is-idle'),
                    captionVisible: viewer.classList.contains('is-caption-visible'),
                    cursor: getComputedStyle(viewer).cursor,
                    index: Number(viewer.querySelector('[data-viewer-slide].is-active')?.dataset.mediaIndex),
                    sidePointerEvents: getComputedStyle(viewer.querySelector('[data-viewer-previous]')).pointerEvents,
                };
            })()`);
            await send('Input.dispatchMouseEvent', { type: 'mouseMoved', x: rightClickX, y: clickY, button: 'none' }, sessionId);
            await sleep(2100);
            const idleRight = await evaluate(`(() => {
                const viewer = document.querySelector('[data-album-viewer]');
                return {
                    idle: viewer.classList.contains('is-idle'),
                    captionVisible: viewer.classList.contains('is-caption-visible'),
                    cursor: getComputedStyle(viewer).cursor,
                    index: Number(viewer.querySelector('[data-viewer-slide].is-active')?.dataset.mediaIndex),
                };
            })()`);
            await clickFullscreenAt(rightClickX, clickY);
            const afterHiddenRight = await evaluate(`(() => {
                const viewer = document.querySelector('[data-album-viewer]');
                return {
                    idle: viewer.classList.contains('is-idle'),
                    captionVisible: viewer.classList.contains('is-caption-visible'),
                    cursor: getComputedStyle(viewer).cursor,
                    index: Number(viewer.querySelector('[data-viewer-slide].is-active')?.dataset.mediaIndex),
                };
            })()`);
            await evaluate(`(() => {
                const viewer = document.querySelector('[data-album-viewer]');
                viewer.dispatchEvent(new PointerEvent('pointermove', {
                    bubbles: true,
                    pointerType: 'mouse',
                    clientX: ${rightClickX + 2},
                    clientY: ${viewport.height * 0.75},
                }));
            })()`);
            await sleep(50);
            const microMove = await evaluate(`(() => {
                const viewer = document.querySelector('[data-album-viewer]');
                return { idle: viewer.classList.contains('is-idle'), captionVisible: viewer.classList.contains('is-caption-visible'), cursor: getComputedStyle(viewer).cursor };
            })()`);
            await evaluate(`(() => {
                const viewer = document.querySelector('[data-album-viewer]');
                viewer.dispatchEvent(new PointerEvent('pointermove', {
                    bubbles: true,
                    pointerType: 'mouse',
                    clientX: ${viewport.width / 2},
                    clientY: ${viewport.height * 0.25},
                }));
            })()`);
            await sleep(50);
            const movedUpper = await evaluate(`(() => {
                const viewer = document.querySelector('[data-album-viewer]');
                return { idle: viewer.classList.contains('is-idle'), captionVisible: viewer.classList.contains('is-caption-visible'), cursor: getComputedStyle(viewer).cursor };
            })()`);
            await sleep(2100);
            await pressKey('Tab', 'Tab');
            await sleep(50);
            const keyboardRestored = await evaluate(`(() => {
                const viewer = document.querySelector('[data-album-viewer]');
                return { idle: viewer.classList.contains('is-idle'), captionVisible: viewer.classList.contains('is-caption-visible'), cursor: getComputedStyle(viewer).cursor };
            })()`);
            idleInteraction = {
                visibleDirection: { start: visibleStart.index, count: visibleStart.count, afterLeft: visibleAfterLeft, afterRight: visibleAfterRight },
                cycle: { start: cycleStart, afterLeft: cycleAfterLeft, afterRight: cycleAfterRight },
                idleLeft,
                afterHiddenLeft,
                idleRight,
                afterHiddenRight,
                microMove,
                movedUpper,
                keyboardRestored,
            };
        }

        await pressKey('Escape', 'Escape');
        await sleep(250);
        const exitedFullscreen = await evaluate('document.fullscreenElement === null');

        let videoFullscreen = null;
        if (viewport.name === 'desktop-1440x1000' && l1.videoIndex >= 1) {
            let fullscreenExitIndex = await evaluate("Number(document.querySelector('[data-viewer-slide].is-active')?.dataset.mediaIndex)");
            while (fullscreenExitIndex > 0) {
                await evaluate("document.querySelector('[data-viewer-previous]')?.click()");
                await sleep(20);
                fullscreenExitIndex -= 1;
            }
            for (let step = 0; step < l1.videoIndex; step += 1) {
                await evaluate("document.querySelector('[data-viewer-next]')?.click()");
                await sleep(20);
            }
            await sleep(250);
            await evaluateWithUserGesture("document.querySelector('[data-viewer-fullscreen]')?.click()");
            const videoFullscreenDeadline = Date.now() + 2500;
            while (Date.now() < videoFullscreenDeadline && !(await evaluate("document.fullscreenElement === document.querySelector('[data-album-viewer]')"))) {
                await sleep(50);
            }
            await evaluate(`(() => {
                const viewer = document.querySelector('[data-album-viewer]');
                viewer.dispatchEvent(new PointerEvent('pointermove', {
                    bubbles: true,
                    pointerType: 'mouse',
                    clientX: ${viewport.width / 2},
                    clientY: ${viewport.height * 0.85},
                }));
            })()`);
            await sleep(500);
            videoFullscreen = await evaluate(`(() => {
                const viewer = document.querySelector('[data-album-viewer]');
                const slide = viewer.querySelector('[data-viewer-slide].is-active');
                const video = slide?.querySelector('video');
                const caption = slide?.querySelector('[data-viewer-caption]');
                const videoRect = video?.getBoundingClientRect();
                const captionRect = caption?.getBoundingClientRect();
                const controlTop = videoRect ? videoRect.bottom - Math.min(64, videoRect.height) : null;
                const navigationOverlapsControlStrip = videoRect ? Array.from(viewer.querySelectorAll('[data-viewer-previous], [data-viewer-next]')).some((control) => {
                    const rect = control.getBoundingClientRect();
                    return rect.right > videoRect.left && rect.left < videoRect.right && rect.bottom > controlTop && rect.top < videoRect.bottom;
                }) : null;
                return {
                    fullscreen: document.fullscreenElement === viewer,
                    videoActiveClass: viewer.classList.contains('is-video-active'),
                    activeType: slide?.dataset.mediaType || null,
                    controls: video?.controls || false,
                    video: videoRect ? { top: videoRect.top, right: videoRect.right, bottom: videoRect.bottom, left: videoRect.left, width: videoRect.width, height: videoRect.height } : null,
                    caption: captionRect ? { top: captionRect.top, bottom: captionRect.bottom, width: captionRect.width, height: captionRect.height } : null,
                    captionGap: videoRect && captionRect ? captionRect.top - videoRect.bottom : null,
                    navigationOverlapsControlStrip,
                };
            })()`);
            await screenshot('album-l3-video-desktop-1440x1000.png');
            await evaluateWithUserGesture('document.exitFullscreen()');
            await sleep(250);
            for (let step = 0; step < l1.videoIndex; step += 1) {
                await evaluate("document.querySelector('[data-viewer-previous]')?.click()");
                await sleep(20);
            }
        }

        await evaluate(`(() => {
            const viewer = document.querySelector('[data-album-viewer]');
            const last = viewer.querySelector('[data-viewer-fullscreen]');
            last.focus();
        })()`);
        await pressKey('Tab', 'Tab');
        const focusTrapped = await evaluate("document.querySelector('[data-album-viewer]').contains(document.activeElement)");

        await pressKey('Escape', 'Escape');
        await sleep(400);
        const closed = await evaluate(`(() => ({
            hidden: document.querySelector('[data-album-viewer]').hidden,
            ariaHidden: document.querySelector('[data-album-viewer]').getAttribute('aria-hidden'),
            bodyOpen: document.body.classList.contains('album-viewer-open'),
            focusReturned: document.activeElement === document.querySelector('[data-album-card]'),
            historyState: history.state,
        }))()`);
        const navigationClosed = await send('Page.getNavigationHistory', {}, sessionId);

        let directFullscreenClose = null;
        if (viewport.name === 'desktop-1440x1000') {
            await clickSelector('[data-album-card]');
            await sleep(100);
            await evaluate(`(() => {
                const viewer = document.querySelector('[data-album-viewer]');
                const media = viewer.querySelector('[data-viewer-slide].is-active img, [data-viewer-slide].is-active video');
                const rect = media?.getBoundingClientRect();
                if (rect) viewer.dispatchEvent(new PointerEvent('pointermove', {
                    bubbles: true,
                    pointerType: 'mouse',
                    clientX: rect.right - 20,
                    clientY: rect.top + 20,
                }));
            })()`);
            await sleep(50);
            await evaluateWithUserGesture("document.querySelector('[data-viewer-fullscreen]')?.click()");
            await sleep(250);
            // Owner 2026-11-21: updated to the accepted 0.8.x layout (was: click the close button; in fullscreen it is now hidden, Escape twice, leave fullscreen then close)
            await pressKey('Escape', 'Escape'); // first Escape leaves fullscreen
            await sleep(300);
            await pressKey('Escape', 'Escape'); // second Escape closes the viewer
            await sleep(450);
            const navigationDirectClose = await send('Page.getNavigationHistory', {}, sessionId);
            directFullscreenClose = await evaluate(`(() => ({
                fullscreenExited: document.fullscreenElement === null,
                hidden: document.querySelector('[data-album-viewer]').hidden,
                focusReturned: document.activeElement === document.querySelector('[data-album-card]'),
                historyState: history.state,
            }))()`);
            directFullscreenClose.navigationIndex = navigationDirectClose.currentIndex;
        }

        results.push({
            ...viewport,
            screenshots: { l1: l1Screenshot, l2: l2Screenshot, l3: l3Screenshot },
            l1,
            l2,
            video,
            videoReset,
            swipe,
            l3,
            idleInteraction,
            videoFullscreen,
            exitedFullscreen,
            focusTrapped,
            closed,
            directFullscreenClose,
            navigation: {
                before: navigationBefore.currentIndex,
                open: navigationOpen.currentIndex,
                afterSlide: navigationAfterSlide.currentIndex,
                closed: navigationClosed.currentIndex,
            },
        });
    }

    await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'reduce' }] }, sessionId);
    await send('Emulation.setDeviceMetricsOverride', {
        width: 390, height: 844, deviceScaleFactor: 1, mobile: true, screenWidth: 390, screenHeight: 844,
    }, sessionId);
    await navigate();
    await clickSelector('[data-album-card]');
    await sleep(100);
    reducedMotion = await evaluate(`(() => ({
        matches: matchMedia('(prefers-reduced-motion: reduce)').matches,
        autoplayPressed: document.querySelector('[data-viewer-autoplay]')?.getAttribute('aria-pressed'),
        autoplayLabel: document.querySelector('[data-viewer-autoplay]')?.getAttribute('aria-label'),
    }))()`);

    await writeFile(path.join(outputDir, 'album-browser-metrics.json'), `${JSON.stringify({ targetUrl, results, reducedMotion, runtimeErrorCount: runtimeErrors.length }, null, 2)}\n`, 'utf8');
} finally {
    if (targetId) {
        await send('Target.closeTarget', { targetId }).catch(() => undefined);
    }
    if (socket.readyState === WebSocket.OPEN) {
        socket.send(JSON.stringify({ id: ++messageId, method: 'Browser.close' }));
        await sleep(200);
    }
    socket.close();
    chrome?.kill();
}

for (const result of results) {
    if (result.l1.readyState !== 'complete' || result.l1.overflowX !== 0 || !result.l1.cardImagesReady || result.l1.gridColumns !== result.columns ||
        result.l1.cardCount < 2 || result.l1.slideCount !== result.l1.cardCount || (requireVideo && result.l1.videoIndex < 1) || result.l1.imageFit !== 'cover' || result.l1.titleSize > (result.name === 'mobile-390x844' ? 32 : 22.4) /* Owner 2026-11-21: updated to the accepted 0.8.x layout (was: 22.4 everywhere; the phone page title is 32px) */ ||
        result.l1.titleAlign !== 'left' || Math.abs(result.l1.titleLeft - result.l1.gridLeft) > 1 ||
        !result.l1.cardMedia || Math.abs((result.l1.cardMedia.width / result.l1.cardMedia.height) - (4 / 3)) > 0.02) {
        throw new Error(`L1 contract failed for ${result.name}: ${JSON.stringify(result.l1)}`);
    }
    if (!result.l1.scripts.some((src) => src.includes('/assets/js/album-viewer.js')) ||
        result.l2.hidden || result.l2.ariaHidden !== 'false' || !result.l2.bodyOpen || result.l2.activeIndex !== 0 ||
        result.l2.activeType !== 'image' || result.l2.mediaFit !== 'contain' || !result.l2.closeFocused ||
        result.l2.autoplayDelay !== '3000' || result.l2.videoEagerSource !== null ||
        result.l2.controls.length < 5 || result.l2.controls.some((control) => (result.name === 'mobile-390x844' && /^(Previous|Next) work$/.test(control.label) ? control.width !== 0 || control.height !== 0 : control.width < 30 || control.width > 40 || control.height < 30 || control.height > 40)) || // Owner 2026-11-21: updated to the accepted 0.8.x layout (was: every control 40x40; now close 34-38, arrows 40, play/fullscreen 30: each control 30-40px; on the phone the arrows are hidden, 0x0)
        !result.l2.caption || Math.abs(result.l2.caption.width - result.l2.media.width) > 1 || Math.abs(result.l2.captionGap - 12) > 1 || /* R12 W3-9: label row sits 12px below the work */
        (result.name === 'desktop-1440x1000' && (result.l2.centeredGroupDelta === null || result.l2.centeredGroupDelta > 6)) /* R12: 12px gap + two-line label row shifts the group by up to ~4px */ ||
        !result.l2.titleStyle || Math.abs(result.l2.titleStyle.fontSize - 16) > 0.1 || result.l2.titleStyle.fontWeight !== '300' ||
        Math.abs(result.l2.titleStyle.lineHeight - 24) > 0.1 || Math.abs(result.l2.titleStyle.letterSpacing - 0.64) > 0.1 || result.l2.titleStyle.textAlign !== 'left' || // Owner 2026-11-21: updated to the accepted 0.8.x layout (was: title right-aligned; now title/location stacked in the left third)
        (result.l2.bodyStyle && (result.l2.bodyStyle.display === 'none' || result.l2.bodyStyle.textAlign !== 'justify' /* R12 W3-10: block hangs from the right edge, justified inside */ || Math.abs(result.l2.bodyStyle.right - result.l2.bodyStyle.captionRight) > 1 || Math.abs(result.l2.bodyStyle.titleLeft - result.l2.bodyStyle.captionLeft) > 1 || (result.name === 'mobile-390x844' ? Math.abs(result.l2.bodyStyle.left - result.l2.bodyStyle.captionLeft) > 1 /* phone: long captions stack below, full width */ : (result.l2.bodyStyle.left < result.l2.bodyStyle.titleRight - 1 || result.l2.bodyStyle.left < result.l2.bodyStyle.captionLeft + (result.l2.bodyStyle.captionRight - result.l2.bodyStyle.captionLeft) * 0.3)))) || // Owner 2026-11-21: updated to the accepted 0.8.x layout (was: body right edge equals title right edge; now title in left third, body in right two thirds of the caption grid)
        result.l2.actionOpacity !== 1 || // Owner 2026-11-21: updated to the accepted 0.8.x layout (was: 0)
        !result.l2.mediaHover.insideMedia ||
        (result.name === 'desktop-1440x1000' && (result.l2.mediaHover.opacity !== 1 || result.l2.mediaHover.controlOpacity !== 1 || result.l2.hoverAutoplayAdvanced === false)) || // Owner 2026-11-21: updated to the accepted 0.8.x layout (was: hover reveals actions at opacity .7; now actions are always opacity 1 and the media-hover class is unused). Autoplay must still advance under hover.
        result.l2.arrowGlyphs.length !== 2 || result.l2.arrowGlyphs[0].text !== '‹' || result.l2.arrowGlyphs[1].text !== '›' || result.l2.arrowGlyphs.some((glyph) => Math.abs(glyph.fontSize - 14.4) > 0.1) ||
        Math.abs(result.l2.viewer.top) > 1 || Math.abs(result.l2.viewer.bottom - result.height) > 1) { // Owner 2026-11-21: updated to the accepted 0.8.x layout (was: viewer bounded by header bottom / footer top; now a full-viewport overlay)
        throw new Error(`L2 contract failed for ${result.name}: ${JSON.stringify(result.l2)}`);
    }
    if (result.navigation.open !== result.navigation.before + 1 || result.navigation.afterSlide !== result.navigation.open || result.navigation.closed !== result.navigation.before) {
        throw new Error(`History contract failed for ${result.name}: ${JSON.stringify(result.navigation)}`);
    }
    if (result.l1.videoIndex === 1 && (result.video.activeIndex !== result.l1.videoIndex || result.video.activeType !== 'video' || !result.video.sourceLoaded || !result.video.controls ||
        result.video.preload !== 'none' || result.videoReset.source !== null || result.videoReset.activeIndex !== 0)) {
        throw new Error(`Video contract failed for ${result.name}: ${JSON.stringify({ video: result.video, reset: result.videoReset })}`);
    }
    if (result.swipe && result.swipe.activeIndex !== 1) {
        throw new Error(`Swipe contract failed: ${JSON.stringify(result.swipe)}`);
    }
    if (!result.l3.fullscreen || !result.l3.viewerFullscreenClass || !result.l3.captionVisible || result.l3.autoplayPressed !== 'true' ||
        !result.l3.fullscreenButtonVisible /* Owner 2026-11-21: updated to the accepted 0.8.x layout (was: button hidden in fullscreen; now it stays visible as the Exit fullscreen toggle) */ || result.l3.mediaFit !== 'contain' || result.l3.commentBackground !== 'rgba(0, 0, 0, 0)' || !result.exitedFullscreen || !result.focusTrapped) {
        throw new Error(`L3/focus contract failed for ${result.name}: ${JSON.stringify({ l3: result.l3, exited: result.exitedFullscreen, focus: result.focusTrapped })}`);
    }
    // R12 W4: band title clamp(17px, .55vw + 11px, 30px), body clamp(15px, .42vw + 10px, 24px); at 1440 wide = 18.92px / 16.05px.
    const l3TitleExpected = Math.min(30, Math.max(17, 0.0055 * result.width + 11));
    const l3BodyExpected = Math.min(24, Math.max(15, 0.0042 * result.width + 10));
    if (result.name === 'desktop-1440x1000' && (Math.abs(result.l3.titleFontSize - l3TitleExpected) > 0.1 || result.l3.titleAlign !== 'left' ||
        (result.l3.bodyFontSize !== null && (Math.abs(result.l3.bodyFontSize - l3BodyExpected) > 0.1 || result.l3.bodyAlign !== 'justify' /* Owner 2026-11-21: updated to the accepted 0.8.x layout (was: left; L3 body is justified like L2) */)))) {
        throw new Error(`L3 typography contract failed: ${JSON.stringify(result.l3)}`);
    }
    // R12 W4: band height follows its content (no 140.396px floor); it must still be a real band that stays under half the viewport.
    if (result.name === 'desktop-1440x1000' && (!(result.l3.captionMinHeight <= 1 || Number.isNaN(result.l3.captionMinHeight)) || !(result.l3.captionHeight > 0) || result.l3.captionHeight > result.height * 0.5)) {
        throw new Error(`L3 caption geometry failed: ${JSON.stringify(result.l3)}`);
    }
    if (result.idleInteraction && (result.idleInteraction.visibleDirection.afterLeft !== (result.idleInteraction.visibleDirection.start - 1 + result.idleInteraction.visibleDirection.count) % result.idleInteraction.visibleDirection.count ||
        result.idleInteraction.visibleDirection.afterRight !== result.idleInteraction.visibleDirection.start ||
        result.idleInteraction.cycle.start !== 0 || result.idleInteraction.cycle.afterLeft !== result.idleInteraction.visibleDirection.count - 1 || result.idleInteraction.cycle.afterRight !== 0 ||
        !result.idleInteraction.idleLeft.idle || !result.idleInteraction.idleLeft.captionVisible || result.idleInteraction.idleLeft.cursor !== 'none' ||
        !result.idleInteraction.afterHiddenLeft.idle || !result.idleInteraction.afterHiddenLeft.captionVisible || result.idleInteraction.afterHiddenLeft.index !== (result.idleInteraction.idleLeft.index - 1 + result.idleInteraction.visibleDirection.count) % result.idleInteraction.visibleDirection.count || result.idleInteraction.afterHiddenLeft.cursor !== 'none' ||
        result.idleInteraction.afterHiddenLeft.sidePointerEvents !== 'auto' ||
        !result.idleInteraction.idleRight.idle || !result.idleInteraction.idleRight.captionVisible || result.idleInteraction.idleRight.cursor !== 'none' ||
        !result.idleInteraction.afterHiddenRight.idle || !result.idleInteraction.afterHiddenRight.captionVisible || result.idleInteraction.afterHiddenRight.index !== (result.idleInteraction.idleRight.index + 1) % result.idleInteraction.visibleDirection.count || result.idleInteraction.afterHiddenRight.cursor !== 'none' ||
        !result.idleInteraction.microMove.idle || !result.idleInteraction.microMove.captionVisible || result.idleInteraction.microMove.cursor !== 'none' ||
        result.idleInteraction.movedUpper.idle || result.idleInteraction.movedUpper.captionVisible || result.idleInteraction.movedUpper.cursor === 'none' ||
        result.idleInteraction.keyboardRestored.idle || result.idleInteraction.keyboardRestored.captionVisible || result.idleInteraction.keyboardRestored.cursor === 'none')) {
        throw new Error(`L3 idle interaction failed: ${JSON.stringify(result.idleInteraction)}`);
    }
    if (result.videoFullscreen && (!result.videoFullscreen.fullscreen || !result.videoFullscreen.videoActiveClass || result.videoFullscreen.activeType !== 'video' || !result.videoFullscreen.controls ||
        !result.videoFullscreen.video || !result.videoFullscreen.caption || result.videoFullscreen.captionGap < 0 || result.videoFullscreen.caption.bottom > result.height + 1 ||
        Math.abs(result.videoFullscreen.caption.width - result.videoFullscreen.video.width) > 1 || result.videoFullscreen.navigationOverlapsControlStrip)) {
        throw new Error(`L3 video controls/caption contract failed: ${JSON.stringify(result.videoFullscreen)}`);
    }
    if (!result.closed.hidden || result.closed.ariaHidden !== 'true' || result.closed.bodyOpen || !result.closed.focusReturned || result.closed.historyState !== null) {
        throw new Error(`Close/focus contract failed for ${result.name}: ${JSON.stringify(result.closed)}`);
    }
    if (result.directFullscreenClose && (!result.directFullscreenClose.fullscreenExited || !result.directFullscreenClose.hidden ||
        !result.directFullscreenClose.focusReturned || result.directFullscreenClose.historyState !== null ||
        result.directFullscreenClose.navigationIndex !== result.navigation.before)) {
        throw new Error(`Direct fullscreen close failed: ${JSON.stringify(result.directFullscreenClose)}`);
    }
}

if (!reducedMotion?.matches || reducedMotion.autoplayPressed !== 'true' || reducedMotion.autoplayLabel !== 'Play slideshow') {
    throw new Error(`Reduced-motion contract failed: ${JSON.stringify(reducedMotion)}`);
}
if (runtimeErrors.length > 0) {
    throw new Error(`Browser runtime reported ${runtimeErrors.length} errors.`);
}

console.log(`ALBUM VISUAL CAPTURE PASSED (${results.length} viewports)`);
console.log(`output=${outputDir}`);
console.log(`profile=${profileDir}`);
