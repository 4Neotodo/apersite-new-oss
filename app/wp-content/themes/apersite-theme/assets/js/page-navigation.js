(() => {
    'use strict';
    if (window.aperPage) return;
    const components = new Map();
    let renderedUrl = location.href;
    let request = null;
    let requestedHref = null;
    let requestedMode = null;
    let generation = 0;
    let notice = null;
    const pageKey = (url) => url.origin + url.pathname + url.search;
    const siteRoot = new URL(document.querySelector('meta[name="aper-site-root"]')?.content || '/', location.href);
    const pageUrl = (value) => {
        const url = new URL(value, location.href);
        // A served site alias (for example a loopback preview) must retain its
        // document even when WordPress emits links using its canonical origin.
        if (url.origin === siteRoot.origin && url.pathname.startsWith(siteRoot.pathname)) {
            url.protocol = location.protocol; url.host = location.host;
        }
        return url;
    };
    const eligible = (url) => url.origin === location.origin && url.pathname.startsWith(siteRoot.pathname)
        && !/\/(wp-admin|wp-json)(\/|$)|\/wp-login\.php$|\/wp-cron\.php$/i.test(url.pathname)
        && !url.searchParams.has('rest_route') && !url.searchParams.has('preview')
        && !/\.(?:pdf|zip|mp3|wav|mp4|webm|jpg|jpeg|png|webp|svg)$/i.test(url.pathname);
    const createScope = () => {
        const controller = new AbortController();
        const timers = new Set(), frames = new Set(), observers = new Set(), cleanups = [];
        const scope = {
            get active() { return !controller.signal.aborted; }, signal: controller.signal,
            on(target, type, callback, options = {}) {
                target?.addEventListener(type, callback, { ...(typeof options === 'boolean' ? { capture: options } : options), signal: controller.signal });
            },
            timeout(callback, delay) {
                if (!scope.active) return 0;
                const id = setTimeout(() => { timers.delete(id); if (scope.active) callback(); }, delay);
                timers.add(id); return id;
            },
            clearTimeout(id) { clearTimeout(id); timers.delete(id); },
            frame(callback) {
                if (!scope.active) return 0;
                const id = requestAnimationFrame((time) => { frames.delete(id); if (scope.active) callback(time); });
                frames.add(id); return id;
            },
            cancelFrame(id) { cancelAnimationFrame(id); frames.delete(id); },
            resize(callback) { const observer = new ResizeObserver(callback); observers.add(observer); return observer; },
            mutation(callback) { const observer = new MutationObserver(callback); observers.add(observer); return observer; },
            cleanup(callback) { cleanups.push(callback); },
            destroy() {
                if (!scope.active) return;
                controller.abort(); timers.forEach(clearTimeout); frames.forEach(cancelAnimationFrame);
                observers.forEach((observer) => observer.disconnect());
                cleanups.reverse().forEach((cleanup) => {
                    try { cleanup(); } catch (error) { console.error('Page cleanup failed', error); }
                });
                timers.clear(); frames.clear(); observers.clear(); cleanups.length = 0;
            },
        };
        return scope;
    };
    const start = (entry) => { entry.scope = createScope(); entry.boot(entry.scope); };
    const announceFailure = (url, mode, scroll) => {
        notice?.remove(); notice = document.createElement('div'); notice.className = 'page-navigation-status'; notice.setAttribute('role', 'status');
        notice.append(document.createTextNode('页面暂时无法加载，仍显示先前内容。'));
        const retry = document.createElement('button'); retry.type = 'button'; retry.textContent = '重试';
        retry.addEventListener('click', () => navigate(url, mode, scroll)); notice.append(retry); document.body.append(notice);
    };
    const saveScroll = () => {
        if (request || pageKey(new URL(location.href)) !== pageKey(new URL(renderedUrl))) return;
        history.replaceState({ ...history.state, aperPageScroll: [scrollX, scrollY] }, '', location.href);
    };
    const moveTo = (url, scroll) => {
        if (scroll) { window.scrollTo(...scroll); return; }
        const hash = url.hash.slice(1);
        let target = null;
        try { target = hash ? document.getElementById(decodeURIComponent(hash)) : null; } catch { /* Invalid fragment has no target. */ }
        if (target) target.scrollIntoView(); else window.scrollTo(0, 0);
    };
    const cancelNavigation = () => {
        generation += 1; request?.abort(); request = null;
        requestedHref = null; requestedMode = null;
        clearTimeout(scrollTimer);
        notice?.remove(); notice = null;
        document.documentElement.removeAttribute('aria-busy');
    };
    async function navigate(url, mode = 'push', scroll = null) {
        url = pageUrl(url);
        if (!eligible(url)) return false;
        // Repeated taps on a slow destination must not abort and restart its GET.
        // History traversals still run, since their entry/scroll may differ.
        if (request && mode === 'push' && requestedMode === mode && requestedHref === url.href) return true;
        clearTimeout(scrollTimer);
        if (mode === 'push') saveScroll();
        const ticket = ++generation;
        request?.abort(); const navigationRequest = new AbortController(); request = navigationRequest;
        requestedHref = url.href; requestedMode = mode;
        notice?.remove(); notice = null;
        document.documentElement.setAttribute('aria-busy', 'true');
        const pendingNotice = setTimeout(() => {
            if (ticket !== generation || request !== navigationRequest) return;
            notice = document.createElement('div'); notice.className = 'page-navigation-status';
            notice.setAttribute('role', 'status'); notice.textContent = '正在打开页面…'; document.body.append(notice);
        }, 500);
        const timeout = setTimeout(() => navigationRequest.abort(), 30000);
        try {
            const response = await fetch(url.href, { credentials: 'same-origin', signal: navigationRequest.signal, headers: { Accept: 'text/html' } });
            const destination = new URL(response.url);
            if (!response.ok || !eligible(destination) || !response.headers.get('content-type')?.includes('text/html')) throw new Error('Unsupported page');
            const source = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (!source.querySelector('meta[name="aper-page-navigation"][content="1"]')) throw new Error('Different document shell');
            const pairs = ['[data-site-header]', 'main#primary', '[data-site-footer]'].map((selector) => [document.querySelector(selector), source.querySelector(selector)]);
            if (pairs.some(([current, next]) => !current || !next)) throw new Error('Incomplete document shell');
            if (ticket !== generation) return false;
            if (document.fullscreenElement) await document.exitFullscreen();
            if (ticket !== generation) return false;
            document.querySelectorAll('main video').forEach((video) => video.pause());
            for (const entry of components.values()) entry.scope.destroy();
            window.aperMusicPlayer?.restore();
            // Retain the original music node and Audio; fetched page scripts never execute.
            for (const [current, next] of pairs) {
                next.querySelectorAll('script').forEach((script) => script.remove());
                current.replaceWith(document.importNode(next, true));
            }
            document.body.className = source.body.className;
            document.documentElement.lang = source.documentElement.lang;
            document.documentElement.dir = source.documentElement.dir;
            document.title = source.title;
            const canonical = document.querySelector('link[rel="canonical"]'), nextCanonical = source.querySelector('link[rel="canonical"]');
            if (canonical && nextCanonical) canonical.href = nextCanonical.href;
            else if (canonical) canonical.remove();
            else if (nextCanonical) document.head.append(document.importNode(nextCanonical, true));
            destination.hash = url.hash;
            if (mode === 'push') history.pushState({ aperPageScroll: [0, 0] }, '', destination.href);
            else if (mode === 'replace') history.replaceState({ ...history.state }, '', destination.href);
            renderedUrl = destination.href;
            for (const entry of components.values()) start(entry);
            window.aperMusicPlayer?.resetPosition();
            document.dispatchEvent(new CustomEvent('apersite:pageenter', { detail: { url: renderedUrl } }));
            if (!document.body.classList.contains('album-viewer-open')) {
                const main = document.querySelector('main#primary'); main.setAttribute('tabindex', '-1'); main.focus({ preventScroll: true });
            }
            requestAnimationFrame(() => moveTo(destination, scroll));
            return true;
        } catch (error) {
            if (ticket !== generation) return false;
            // Keep current content and playing audio even when navigation fails.
            // A failed Back/Forward must not overwrite its destination history entry.
            announceFailure(url.href, mode === 'pop' ? 'replace' : mode, scroll);
            return false;
        } finally {
            clearTimeout(timeout); clearTimeout(pendingNotice);
            if (ticket === generation) {
                request = null; document.documentElement.removeAttribute('aria-busy');
                requestedHref = null; requestedMode = null;
                if (notice && !notice.querySelector('button')) { notice.remove(); notice = null; }
            }
        }
    }
    window.aperPage = Object.freeze({
        register(name, boot) {
            if (components.has(name)) return;
            const entry = { boot, scope: null }; components.set(name, entry); start(entry);
        }, navigate,
    });
    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
        if (!link || link.hasAttribute('download') || (link.target && link.target !== '_self') || link.relList.contains('external') || link.hasAttribute('data-no-soft-navigation')) return;
        const url = pageUrl(link.href);
        if (!eligible(url)) return;
        if (pageKey(url) === pageKey(new URL(renderedUrl)) && pageKey(url) === pageKey(new URL(location.href))) {
            cancelNavigation();
            if (!url.hash) { event.preventDefault(); window.scrollTo(0, 0); }
            return;
        }
        event.preventDefault(); navigate(url);
    });
    window.addEventListener('popstate', (event) => {
        const url = new URL(location.href);
        if (pageKey(url) !== pageKey(new URL(renderedUrl))) navigate(url, 'pop', event.state?.aperPageScroll || [0, 0]);
        else cancelNavigation();
    });
    let scrollTimer;
    window.addEventListener('scroll', () => { clearTimeout(scrollTimer); scrollTimer = setTimeout(saveScroll, 100); }, { passive: true });
    history.scrollRestoration = 'manual';
})();
