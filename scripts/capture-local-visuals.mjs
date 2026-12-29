import { spawn } from 'node:child_process';
import { mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';

const args = process.argv.slice(2);
const option = (name, fallback) => {
    const index = args.indexOf(name);
    return index >= 0 && args[index + 1] ? args[index + 1] : fallback;
};

const chromePath = option('--chrome', 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe');
const targetUrl = option('--url', 'http://127.0.0.1:8080/');
const outputDir = path.resolve(option('--output', 'docs/development/evidence/P3-006B'));
const profileDir = path.resolve(option('--profile', 'C:\\tmp\\apersite-p3-006b-cdp-profile'));
const remoteDebuggingPort = Number.parseInt(option('--port', '9228'), 10);
const referenceMode = args.includes('--reference');
const ownerAudit = args.includes('--p3-owner');
const connectExisting = args.includes('--connect-existing');
const viewports = [
    { name: 'desktop-1440x1000', width: 1440, height: 1000, mobile: false },
    { name: 'desktop-3840x2160', width: 3840, height: 2160, mobile: false },
    { name: 'tablet-834x1112', width: 834, height: 1112, mobile: true },
    { name: 'mobile-390x844', width: 390, height: 844, mobile: true },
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

const chromeArgs = [
    '--headless=new',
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
];

const chrome = connectExisting ? null : spawn(chromePath, chromeArgs, {
    stdio: ['ignore', 'ignore', 'pipe'],
    windowsHide: true,
});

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
const consoleErrors = [];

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
        consoleErrors.push(message);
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
let reducedMotionResult;
const results = [];

try {
    ({ targetId } = await send('Target.createTarget', { url: 'about:blank' }));
    ({ sessionId } = await send('Target.attachToTarget', { targetId, flatten: true }));
    await send('Page.enable', {}, sessionId);
    await send('Runtime.enable', {}, sessionId);
    await send('Log.enable', {}, sessionId);

    for (const viewport of viewports) {
        await send(
            'Emulation.setDeviceMetricsOverride',
            {
                width: viewport.width,
                height: viewport.height,
                deviceScaleFactor: 1,
                mobile: viewport.mobile,
                screenWidth: viewport.width,
                screenHeight: viewport.height,
            },
            sessionId,
        );
        await send('Page.navigate', { url: targetUrl }, sessionId);

        const deadline = Date.now() + 15000;
        while (Date.now() < deadline) {
            const ready = await send(
                'Runtime.evaluate',
                { expression: 'document.readyState', returnByValue: true },
                sessionId,
            );
            if (ready.result?.value === 'complete') {
                break;
            }
            await sleep(300);
        }

        await send(
            'Runtime.evaluate',
            {
                expression: 'Promise.race([document.fonts.ready, new Promise((resolve) => setTimeout(resolve, 2000))]).then(() => new Promise((resolve) => setTimeout(resolve, 350)))',
                awaitPromise: true,
                returnByValue: true,
            },
            sessionId,
        );

        const metricsResponse = await send(
            'Runtime.evaluate',
            {
                expression: `(() => {
                    const rect = (selector) => {
                        const element = document.querySelector(selector);
                        if (!element) return null;
                        const box = element.getBoundingClientRect();
                        return { x: box.x, y: box.y, width: box.width, height: box.height };
                    };
                    const image = document.querySelector('.home-slide.is-active img');
                    const style = getComputedStyle(document.documentElement);
                    return {
                        title: document.title,
                        readyState: document.readyState,
                        viewport: { width: innerWidth, height: innerHeight },
                        overflowX: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                        header: rect('.site-header'),
                        footer: rect('.site-footer'),
                        footerSeparator: rect('.footer-separator'),
                        gallery: rect('.home-gallery'),
                        activeSlide: rect('.home-slide.is-active'),
                        image: image ? {
                            ...rect('.home-slide.is-active img'),
                            naturalWidth: image.naturalWidth,
                            naturalHeight: image.naturalHeight,
                            objectFit: getComputedStyle(image).objectFit,
                        } : null,
                        caption: rect('.home-slide.is-active .home-slide__caption'),
                        nav: rect('.main-nav'),
                        mainMenu: rect('.main-menu'),
                        navJustify: getComputedStyle(document.querySelector('.main-menu')).justifyContent,
                        menuTitles: Array.from(document.querySelectorAll('.main-menu > .menu-item > a')).map((link) => link.textContent.trim()),
                        actionOpacity: parseFloat(getComputedStyle(document.querySelector('.gallery-actions')).opacity),
                        arrowGlyphs: Array.from(document.querySelectorAll('.gallery-control .aper-direction-glyph')).map((icon) => ({
                            text: icon.textContent,
                            fontSize: parseFloat(getComputedStyle(icon).fontSize),
                        })),
                        navToggleVisible: (() => {
                            const element = document.querySelector('[data-nav-toggle]');
                            return element ? getComputedStyle(element).display !== 'none' : false;
                        })(),
                        controls: Array.from(document.querySelectorAll('.gallery-control, .gallery-action')).map((element) => ({
                            label: element.getAttribute('aria-label'),
                            width: element.getBoundingClientRect().width,
                            height: element.getBoundingClientRect().height,
                        })),
                        canvas: style.getPropertyValue('--aper-color-canvas').trim(),
                        logoWidth: document.querySelector('.site-brand svg')?.getBoundingClientRect().width ?? null,
                        themeScripts: Array.from(document.scripts).map((script) => script.src).filter((src) => src.includes('apersite-theme')),
                    };
                })()`,
                returnByValue: true,
            },
            sessionId,
        );

        let screenshotName = null;
        if (viewport.width < 3000) {
            const screenshot = await send(
                'Page.captureScreenshot',
                { format: 'png', fromSurface: true, captureBeyondViewport: false },
                sessionId,
            );
            screenshotName = `${referenceMode ? 'legacy-' : ''}homepage-${viewport.name}.png`;
            await writeFile(path.join(outputDir, screenshotName), Buffer.from(screenshot.data, 'base64'));
        }
        const result = { ...viewport, screenshot: screenshotName, metrics: metricsResponse.result.value };

        if (ownerAudit && viewport.name === 'desktop-1440x1000') {
            const before = await send('Runtime.evaluate', {
                expression: `(() => {
                    const image = document.querySelector('.home-slide.is-active img');
                    const rect = image?.getBoundingClientRect();
                    return { src: image?.currentSrc || '', point: rect ? { x: rect.right - 20, y: rect.top + 20 } : null };
                })()`,
                returnByValue: true,
            }, sessionId);
            const beforeValue = before.result.value;
            if (beforeValue.point) {
                await send('Input.dispatchMouseEvent', { type: 'mouseMoved', ...beforeValue.point }, sessionId);
                await sleep(100);
            }
            const hovered = await send('Runtime.evaluate', {
                expression: `(() => {
                    const gallery = document.querySelector('[data-home-gallery]');
                    const image = document.querySelector('.home-slide.is-active img');
                    const actions = document.querySelector('.gallery-actions');
                    const imageRect = image?.getBoundingClientRect();
                    const actionRect = actions?.getBoundingClientRect();
                    return {
                        active: gallery?.classList.contains('is-media-hovered') || false,
                        opacity: actions ? parseFloat(getComputedStyle(actions).opacity) : 0,
                        insideMedia: Boolean(imageRect && actionRect && actionRect.top >= imageRect.top - 1 && actionRect.right <= imageRect.right + 1),
                    };
                })()`,
                returnByValue: true,
            }, sessionId);
            await sleep(5200);
            const after = await send('Runtime.evaluate', {
                expression: "document.querySelector('.home-slide.is-active img')?.currentSrc || ''",
                returnByValue: true,
            }, sessionId);
            result.ownerDesktop = {
                beforeSrc: beforeValue.src,
                afterSrc: after.result.value,
                hover: hovered.result.value,
            };

            const firstMenuPoint = await send('Runtime.evaluate', {
                expression: `(() => {
                    const link = document.querySelector('.main-menu > .menu-item-has-children > a');
                    const rect = link?.getBoundingClientRect();
                    return rect ? { x: rect.left + rect.width / 2, y: rect.top + rect.height / 2 } : null;
                })()`,
                returnByValue: true,
            }, sessionId);
            if (firstMenuPoint.result.value) {
                await send('Input.dispatchMouseEvent', { type: 'mouseMoved', ...firstMenuPoint.result.value }, sessionId);
                await sleep(250);
            }
            const menuReplica = await send('Runtime.evaluate', {
                expression: `(() => {
                    const header = document.querySelector('.site-header');
                    const menu = document.querySelector('.main-menu');
                    const submenu = document.querySelector('.main-menu > .menu-item-has-children > .sub-menu');
                    const submenuLink = submenu?.querySelector('a');
                    const marker = submenuLink ? getComputedStyle(submenuLink, '::before') : null;
                    const underline = submenuLink ? getComputedStyle(submenuLink, '::after') : null;
                    const rect = (element) => {
                        const box = element?.getBoundingClientRect();
                        return box ? { left: box.left, right: box.right, top: box.top, width: box.width, height: box.height } : null;
                    };
                    return {
                        header: rect(header),
                        menu: rect(menu),
                        submenu: rect(submenu),
                        submenuVisible: submenu ? getComputedStyle(submenu).visibility === 'visible' && parseFloat(getComputedStyle(submenu).opacity) === 1 : false,
                        submenuBackground: submenu ? getComputedStyle(submenu).backgroundColor : null,
                        markerBorderRadius: marker?.borderRadius ?? null,
                        markerBorderWidth: marker?.borderTopWidth ?? null,
                        underlineHeight: underline?.height ?? null,
                    };
                })()`,
                returnByValue: true,
            }, sessionId);
            result.ownerDesktop.menuReplica = menuReplica.result.value;
            const menuScreenshot = await send('Page.captureScreenshot', { format: 'png', fromSurface: true, captureBeyondViewport: false }, sessionId);
            const menuScreenshotName = 'homepage-desktop-submenu-open-1440x1000.png';
            await writeFile(path.join(outputDir, menuScreenshotName), Buffer.from(menuScreenshot.data, 'base64'));
            result.ownerDesktop.menuScreenshot = menuScreenshotName;
        }

        if (!referenceMode && viewport.name === 'mobile-390x844') {
            await send(
                'Runtime.evaluate',
                {
                    expression: `(() => {
                        const navToggle = document.querySelector('[data-nav-toggle]');
                        navToggle.click();
                        const submenuToggle = document.querySelector('.submenu-toggle');
                        submenuToggle?.click();
                    })()`,
                    returnByValue: true,
                },
                sessionId,
            );
            await sleep(300);
            const menuOpen = await send(
                'Runtime.evaluate',
                {
                    expression: `(() => {
                        const navToggle = document.querySelector('[data-nav-toggle]');
                        const submenuToggle = document.querySelector('.submenu-toggle');
                        const navRect = document.querySelector('[data-primary-nav]').getBoundingClientRect();
                        const headerRect = document.querySelector('[data-site-header]').getBoundingClientRect();
                        return {
                            navExpanded: navToggle.getAttribute('aria-expanded'),
                            navOpen: document.querySelector('[data-primary-nav]').classList.contains('is-open'),
                            submenuExpanded: submenuToggle?.getAttribute('aria-expanded') ?? null,
                            submenuOpen: submenuToggle?.closest('.menu-item-has-children')?.classList.contains('submenu-open') ?? false,
                            navRect: { x: navRect.x, y: navRect.y, width: navRect.width, height: navRect.height },
                            headerRect: { x: headerRect.x, y: headerRect.y, width: headerRect.width, height: headerRect.height },
                            headerClearance: getComputedStyle(document.documentElement).getPropertyValue('--aper-header-clearance').trim(),
                            scrollY,
                        };
                    })()`,
                    returnByValue: true,
                },
                sessionId,
            );
            const menuScreenshot = await send(
                'Page.captureScreenshot',
                { format: 'png', fromSurface: true, captureBeyondViewport: false },
                sessionId,
            );
            const menuScreenshotName = 'homepage-mobile-menu-open-390x844.png';
            await writeFile(path.join(outputDir, menuScreenshotName), Buffer.from(menuScreenshot.data, 'base64'));

            await send('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape' }, sessionId);
            await send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Escape', code: 'Escape' }, sessionId);
            await sleep(50);
            const menuClosed = await send(
                'Runtime.evaluate',
                {
                    expression: `(() => ({
                        navExpanded: document.querySelector('[data-nav-toggle]').getAttribute('aria-expanded'),
                        navOpen: document.querySelector('[data-primary-nav]').classList.contains('is-open'),
                        focusReturned: document.activeElement === document.querySelector('[data-nav-toggle]'),
                    }))()`,
                    returnByValue: true,
                },
                sessionId,
            );
            result.mobileMenu = {
                screenshot: menuScreenshotName,
                open: menuOpen.result.value,
                afterEscape: menuClosed.result.value,
            };
        }

        results.push(result);
    }

    if (!referenceMode) {
        await send(
            'Emulation.setEmulatedMedia',
            { features: [{ name: 'prefers-reduced-motion', value: 'reduce' }] },
            sessionId,
        );
        await send('Page.navigate', { url: targetUrl }, sessionId);
        await sleep(500);
        const reducedMotionResponse = await send(
            'Runtime.evaluate',
            {
                expression: `(() => ({
                    matches: matchMedia('(prefers-reduced-motion: reduce)').matches,
                    autoplayPressed: document.querySelector('[data-gallery-autoplay]')?.getAttribute('aria-pressed') ?? null,
                    autoplayLabel: document.querySelector('[data-gallery-autoplay]')?.getAttribute('aria-label') ?? null,
                }))()`,
                returnByValue: true,
            },
            sessionId,
        );
        reducedMotionResult = reducedMotionResponse.result.value;
    }

    await writeFile(
        path.join(outputDir, referenceMode ? 'legacy-browser-metrics.json' : 'browser-metrics.json'),
        `${JSON.stringify({ targetUrl, results, reducedMotion: reducedMotionResult, consoleErrorCount: consoleErrors.length }, null, 2)}\n`,
        'utf8',
    );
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

if (!referenceMode && consoleErrors.length > 0) {
    throw new Error(`Browser runtime reported ${consoleErrors.length} console errors.`);
}

for (const result of referenceMode ? [] : results) {
    const metrics = result.metrics;
    if (metrics.readyState !== 'complete' || metrics.overflowX !== 0 || !metrics.header || !metrics.footer) {
        throw new Error(`Layout contract failed for ${result.name}: ${JSON.stringify(metrics)}`);
    }
    if (metrics.logoWidth !== 55) {
        throw new Error(`Logo width mismatch for ${result.name}: ${metrics.logoWidth}`);
    }
    if (metrics.image && (metrics.image.naturalWidth < 1 || metrics.image.naturalHeight < 1)) {
        throw new Error(`Image did not load for ${result.name}: ${JSON.stringify(metrics.image)}`);
    }
    if (metrics.image?.objectFit !== 'contain') {
        throw new Error(`Image fit mismatch for ${result.name}: ${metrics.image?.objectFit}`);
    }
    if (metrics.caption && metrics.image && Math.abs(metrics.caption.y - (metrics.image.y + metrics.image.height)) > 1) {
        throw new Error(`Caption is not adjacent to media for ${result.name}: ${JSON.stringify({ image: metrics.image, caption: metrics.caption })}`);
    }
    if (metrics.footerSeparator && Math.abs(metrics.footerSeparator.y - metrics.footer.y) > 1) {
        throw new Error(`Footer separator geometry failed for ${result.name}: ${JSON.stringify({ separator: metrics.footerSeparator, footer: metrics.footer })}`);
    }
    if (metrics.arrowGlyphs.length !== 2 || metrics.arrowGlyphs[0].text !== '‹' || metrics.arrowGlyphs[1].text !== '›' || metrics.arrowGlyphs.some((glyph) => Math.abs(glyph.fontSize - 14.4) > 0.1)) {
        throw new Error(`Arrow glyph replica failed for ${result.name}: ${JSON.stringify(metrics.arrowGlyphs)}`);
    }
    for (const control of metrics.controls) {
        if (control.width !== 40 || control.height !== 40) {
            throw new Error(`Control hit area mismatch for ${result.name}: ${JSON.stringify(control)}`);
        }
    }
    if (result.mobileMenu &&
        (!result.mobileMenu.open.navOpen ||
            result.mobileMenu.open.navExpanded !== 'true' ||
            !result.mobileMenu.open.submenuOpen ||
            result.mobileMenu.open.submenuExpanded !== 'true' ||
            result.mobileMenu.open.navRect.y < result.mobileMenu.open.headerRect.height ||
            result.mobileMenu.afterEscape.navOpen ||
            result.mobileMenu.afterEscape.navExpanded !== 'false' ||
            !result.mobileMenu.afterEscape.focusReturned)) {
        throw new Error(`Mobile menu contract failed: ${JSON.stringify(result.mobileMenu)}`);
    }
}

if (ownerAudit) {
    const desktop = results.find((result) => result.name === 'desktop-1440x1000');
    const menuReplica = desktop?.ownerDesktop?.menuReplica;
    if (!desktop || desktop.metrics.menuTitles.join('|') !== 'INTO CHINA|INTO WOLRD|LIFE' ||
        desktop.metrics.navJustify !== 'flex-end' || !desktop.metrics.header || !desktop.metrics.mainMenu ||
        desktop.metrics.mainMenu.x < desktop.metrics.header.x + desktop.metrics.header.width / 2 ||
        desktop.metrics.actionOpacity !== 0 || !desktop.ownerDesktop?.hover.active ||
        desktop.ownerDesktop.hover.opacity <= 0 || !desktop.ownerDesktop.hover.insideMedia ||
        desktop.ownerDesktop.beforeSrc === desktop.ownerDesktop.afterSrc || !menuReplica?.submenuVisible ||
        menuReplica.submenuBackground !== 'rgba(0, 0, 0, 0)' || menuReplica.markerBorderRadius !== '50%' ||
        menuReplica.markerBorderWidth !== '1px' || menuReplica.underlineHeight !== '1px') {
        throw new Error(`Owner desktop replica contract failed: ${JSON.stringify(desktop)}`);
    }
}

if (!referenceMode && (!reducedMotionResult.matches ||
    reducedMotionResult.autoplayPressed !== 'true' ||
    reducedMotionResult.autoplayLabel !== 'Play slideshow')) {
    throw new Error(`Reduced-motion autoplay contract failed: ${JSON.stringify(reducedMotionResult)}`);
}

console.log(`${referenceMode ? 'REFERENCE' : 'VISUAL'} CAPTURE PASSED (${results.length} viewports)`);
console.log(`output=${outputDir}`);
console.log(`profile=${profileDir}`);
