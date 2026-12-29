'use strict';

// Narrow VM regression tests for the real router's link/event and pending-request
// branches. No browser, dependency, server, DOM swap, media or layout simulation.
// Existing browser journeys remain separate evidence.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const filename = path.resolve(__dirname, '../app/wp-content/themes/apersite-theme/assets/js/page-navigation.js');
const source = fs.readFileSync(filename, 'utf8');
const flush = () => new Promise((resolve) => setImmediate(resolve));

class Events {
    constructor() { this.listeners = new Map(); }
    addEventListener(type, callback, options = {}) {
        if (options.signal?.aborted) return;
        const list = this.listeners.get(type) || [];
        list.push(callback); this.listeners.set(type, list);
        options.signal?.addEventListener('abort', () => this.removeEventListener(type, callback), { once: true });
    }
    removeEventListener(type, callback) {
        this.listeners.set(type, (this.listeners.get(type) || []).filter((entry) => entry !== callback));
    }
    dispatchEvent(event) {
        for (const listener of [...(this.listeners.get(event.type) || [])]) listener(event);
        return !event.defaultPrevented;
    }
}

class Element extends Events {
    constructor(tag = 'div') {
        super(); this.tagName = tag.toUpperCase(); this.attributes = new Map();
        this.children = []; this.parentElement = null; this.ownText = ''; this.target = '';
        this.relList = { contains: (name) => (this.attributes.get('rel') || '').split(/\s+/).includes(name) };
    }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.get(name) ?? null; }
    hasAttribute(name) { return this.attributes.has(name); }
    removeAttribute(name) { this.attributes.delete(name); }
    append(...nodes) {
        for (const node of nodes) { node.parentElement = this; this.children.push(node); }
    }
    remove() {
        if (this.parentElement) this.parentElement.children = this.parentElement.children.filter((child) => child !== this);
        this.parentElement = null;
    }
    closest(selector) {
        assert.equal(selector, 'a[href]', 'Only real click-target ancestor lookup is modeled');
        let node = this;
        while (node) {
            if (node.tagName === 'A' && node.hasAttribute('href')) return node;
            node = node.parentElement;
        }
        return null;
    }
    querySelector(selector) {
        assert.equal(selector, 'button', 'Only pending/failure status controls are modeled');
        for (const child of this.children) {
            if (child.tagName === 'BUTTON') return child;
            if (child instanceof Element) { const found = child.querySelector(selector); if (found) return found; }
        }
        return null;
    }
    set textContent(text) { this.ownText = String(text); this.children = []; }
    get textContent() { return this.ownText + this.children.map((child) => child.textContent).join(''); }
}

class Clock {
    constructor() { this.now = 0; this.nextId = 1; this.timers = new Map(); }
    set(callback, delay = 0) {
        const id = this.nextId++;
        this.timers.set(id, { due: this.now + Number(delay), callback });
        return id;
    }
    clear(id) { this.timers.delete(id); }
    async advance(milliseconds) {
        const target = this.now + milliseconds;
        for (;;) {
            const next = [...this.timers].filter(([, timer]) => timer.due <= target)
                .sort((a, b) => a[1].due - b[1].due || a[0] - b[0])[0];
            if (!next) break;
            this.now = next[1].due; this.timers.delete(next[0]);
            next[1].callback(); await flush();
        }
        this.now = target; await flush();
    }
}

function harness({ entry = 'http://127.0.0.1:8080/', canonical = 'http://localhost:8080/', rejectOnAbort = true } = {}) {
    const location = new URL(entry), clock = new Clock(), requests = [], scrolls = [], historyCalls = [];
    const document = new Events(), window = new Events();
    document.documentElement = new Element('html'); document.body = new Element('body');
    document.createElement = (tag) => new Element(tag);
    document.createTextNode = (text) => ({ textContent: String(text), parentElement: null });
    document.querySelector = (selector) => {
        assert.equal(selector, 'meta[name="aper-site-root"]', 'Page replacement is outside this unit test');
        return { content: canonical };
    };
    const history = {
        state: { preserved: 'original entry' },
        replaceState(state, title, url) {
            this.state = state; historyCalls.push({ kind: 'replace', url }); location.href = new URL(url, location).href;
        },
        pushState(state, title, url) {
            this.state = state; historyCalls.push({ kind: 'push', url }); location.href = new URL(url, location).href;
        },
    };
    window.scrollTo = (...args) => scrolls.push(args);
    const fetch = (url, options) => new Promise((resolve, reject) => {
        const request = { url, options, resolve, reject }; requests.push(request);
        if (rejectOnAbort) options.signal.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')), { once: true });
    });
    const context = vm.createContext({
        window, document, location, history, Element, URL, AbortController, console, fetch,
        scrollX: 0, scrollY: 0,
        setTimeout: clock.set.bind(clock), clearTimeout: clock.clear.bind(clock),
        requestAnimationFrame: (callback) => clock.set(callback, 16), cancelAnimationFrame: clock.clear.bind(clock),
        DOMParser: class { constructor() { throw new Error('DOM swap is deliberately not simulated'); } },
    });
    vm.runInContext(source, context, { filename, timeout: 1000 });
    const click = (href, { attrs = {}, target = '', nested = false, ...eventOptions } = {}) => {
        const link = new Element('a'); link.href = new URL(href, location).href; link.setAttribute('href', link.href); link.target = target;
        for (const [name, value] of Object.entries(attrs)) link.setAttribute(name, value);
        const child = new Element('span'); if (nested) link.append(child);
        const event = { type: 'click', target: nested ? child : link, button: 0, defaultPrevented: false,
            preventDefault() { this.defaultPrevented = true; }, ...eventOptions };
        document.dispatchEvent(event); return event;
    };
    const pop = (href, state = {}) => {
        location.href = new URL(href, location).href; history.state = state;
        window.dispatchEvent({ type: 'popstate', state });
    };
    return { window, document, history, location, clock, requests, scrolls, historyCalls, click, pop,
        statuses: () => document.body.children.filter((node) => node.getAttribute?.('role') === 'status'),
        busy: () => document.documentElement.getAttribute('aria-busy'),
    };
}

test('a canonical WordPress link from the actual 127 entry uses the current origin and preserves query/hash', async () => {
    const h = harness();
    const event = h.click('http://localhost:8080/?album=life#asset-123', { nested: true, target: '_self' });
    assert.equal(event.defaultPrevented, true);
    assert.equal(h.requests.length, 1);
    assert.equal(h.requests[0].url, 'http://127.0.0.1:8080/?album=life#asset-123');
    assert.equal(h.requests[0].options.credentials, 'same-origin');
    assert.equal(h.requests[0].options.headers.Accept, 'text/html');
    assert.equal(h.busy(), 'true');
    assert.equal(h.location.href, 'http://127.0.0.1:8080/');
    h.click('/'); await flush();
});

const excluded = [
    ['same-origin path outside a subdirectory install', 'http://127.0.0.1:8080/outside/'],
    ['canonical path outside a subdirectory install', 'http://localhost:8080/outside/'],
    ['lookalike path outside the install', 'http://localhost:8080/gallery-other/'],
    ['external site', 'https://example.org/gallery/album/'],
    ['different localhost port', 'http://localhost:9000/gallery/album/'],
    ['admin', 'http://localhost:8080/gallery/wp-admin/'],
    ['REST endpoint', 'http://localhost:8080/gallery/wp-json/wp/v2/posts'],
    ['login', 'http://localhost:8080/gallery/wp-login.php'],
    ['cron', 'http://localhost:8080/gallery/wp-cron.php'],
    ['query REST endpoint', 'http://localhost:8080/gallery/?rest_route=/wp/v2/posts'],
    ['preview', 'http://localhost:8080/gallery/?preview=true'],
    ['PDF download', 'http://localhost:8080/gallery/report.PDF'],
    ['audio URL', 'http://localhost:8080/gallery/music.mp3'],
    ['video URL', 'http://localhost:8080/gallery/movie.mp4'],
    ['image URL', 'http://localhost:8080/gallery/photo.webp'],
    ['download attribute', 'http://localhost:8080/gallery/?download=1', { attrs: { download: '' } }],
    ['new tab', 'http://localhost:8080/gallery/album/', { target: '_blank' }],
    ['explicit external relation', 'http://localhost:8080/gallery/album/', { attrs: { rel: 'external' } }],
    ['explicit opt-out', 'http://localhost:8080/gallery/album/', { attrs: { 'data-no-soft-navigation': '' } }],
    ['mailto', 'mailto:owner@example.org'],
    ...['ctrlKey', 'metaKey', 'shiftKey', 'altKey'].map((key) => [key, 'http://localhost:8080/gallery/album/', { [key]: true }]),
    ['middle click', 'http://localhost:8080/gallery/album/', { button: 1 }],
    ['previously prevented click', 'http://localhost:8080/gallery/album/', { defaultPrevented: true }],
];
for (const [name, href, options = {}] of excluded) {
    test(`does not intercept ${name}`, () => {
        const h = harness({ entry: 'http://127.0.0.1:8080/gallery/', canonical: 'http://localhost:8080/gallery/' });
        const event = h.click(href, options);
        assert.equal(event.defaultPrevented, options.defaultPrevented === true);
        assert.equal(h.requests.length, 0);
        assert.equal(h.historyCalls.length, 0);
        assert.equal(h.busy(), null);
        assert.equal(h.clock.timers.size, 0);
    });
}

test('a canonical link inside a subdirectory install remains eligible', async () => {
    const h = harness({ entry: 'http://127.0.0.1:8080/gallery/', canonical: 'http://localhost:8080/gallery/' });
    assert.equal(h.click('http://localhost:8080/gallery/?album=life').defaultPrevented, true);
    assert.equal(h.requests[0].url, 'http://127.0.0.1:8080/gallery/?album=life');
    h.click('/gallery/'); await flush();
});

test('same-page click aborts pending fetch and a late rejection cannot show a stale error', async () => {
    const h = harness({ rejectOnAbort: false });
    h.click('http://localhost:8080/?album=life');
    await h.clock.advance(500);
    assert.equal(h.statuses().length, 1);
    const event = h.click('http://localhost:8080/');
    assert.equal(event.defaultPrevented, true);
    assert.equal(h.requests.length, 1);
    assert.equal(h.requests[0].options.signal.aborted, true);
    assert.equal(h.busy(), null);
    assert.equal(h.statuses().length, 0);
    assert.deepEqual(h.scrolls, [[0, 0]]);
    h.requests[0].reject(new Error('Late failure after cancellation')); await flush();
    assert.equal(h.statuses().length, 0);
    assert.equal(h.clock.timers.size, 0);
});

test('repeated clicks on the pending destination share its request and original timeout', async () => {
    const h = harness(); h.click('?album=life');
    await h.clock.advance(10000);
    const firstStatus = h.statuses()[0];
    assert.equal(h.click('http://localhost:8080/?album=life').defaultPrevented, true);
    assert.equal(h.requests.length, 1);
    assert.equal(h.requests[0].options.signal.aborted, false);
    assert.equal(h.statuses()[0], firstStatus);
    await h.clock.advance(19999);
    assert.equal(h.requests[0].options.signal.aborted, false);
    await h.clock.advance(1);
    assert.equal(h.requests[0].options.signal.aborted, true);
    assert.equal(h.statuses()[0].querySelector('button').textContent, '重试');
    h.statuses()[0].querySelector('button').dispatchEvent({ type: 'click' });
    assert.equal(h.requests.length, 2, 'Retry after failure starts a new request');
    h.click('/'); await flush();
});

test('a click still replaces a pending pop even when both target the same URL', async () => {
    const h = harness(); h.pop('?album=life', { aperPageScroll: [0, 300] });
    h.click('?album=life');
    assert.equal(h.requests.length, 2);
    assert.equal(h.requests[0].options.signal.aborted, true);
    assert.equal(h.requests[1].options.signal.aborted, false);
    h.click('/'); await flush();
});

test('same-page fragment click cancels pending work while preserving native anchor handling', async () => {
    const h = harness(); h.click('?album=life');
    const event = h.click('http://localhost:8080/#about');
    assert.equal(event.defaultPrevented, false);
    assert.equal(h.requests[0].options.signal.aborted, true);
    await flush();
    assert.equal(h.busy(), null);
    assert.equal(h.statuses().length, 0);
});

test('Back then Forward to the rendered page cancels the pending popstate fetch', async () => {
    const h = harness({ rejectOnAbort: false });
    h.pop('?album=life', { aperPageScroll: [0, 250] });
    assert.equal(h.requests.length, 1);
    await h.clock.advance(500);
    h.pop('/', { originalEntry: true });
    assert.equal(h.requests[0].options.signal.aborted, true);
    assert.equal(h.requests.length, 1);
    assert.equal(h.location.href, 'http://127.0.0.1:8080/');
    assert.equal(h.history.state.originalEntry, true);
    assert.equal(h.historyCalls.length, 0);
    assert.equal(h.busy(), null);
    h.requests[0].reject(new Error('Late pop failure')); await flush();
    assert.equal(h.statuses().length, 0);
    assert.equal(h.clock.timers.size, 0);
});

test('a newer click owns the pending state even when an aborted old fetch settles later', async () => {
    const h = harness({ rejectOnAbort: false });
    h.click('?album=life'); await h.clock.advance(500);
    h.click('?album=travel');
    assert.equal(h.requests.length, 2);
    assert.equal(h.requests[0].options.signal.aborted, true);
    assert.equal(h.requests[1].options.signal.aborted, false);
    assert.equal(h.statuses().length, 0);
    h.requests[0].reject(new Error('Stale request')); await flush();
    assert.equal(h.busy(), 'true');
    await h.clock.advance(499); assert.equal(h.statuses().length, 0);
    await h.clock.advance(1); assert.equal(h.statuses()[0].textContent, '正在打开页面…');
    h.click('/'); h.requests[1].reject(new Error('Cancelled newest request')); await flush();
    assert.equal(h.statuses().length, 0);
    assert.equal(h.clock.timers.size, 0);
});

test('loading status starts at 500ms and a pending request receives a full 30-second budget', async () => {
    const h = harness(); h.click('?album=life');
    await h.clock.advance(499);
    assert.equal(h.statuses().length, 0);
    assert.equal(h.requests[0].options.signal.aborted, false);
    await h.clock.advance(1);
    assert.equal(h.statuses().length, 1);
    assert.equal(h.statuses()[0].textContent, '正在打开页面…');
    await h.clock.advance(29499);
    assert.equal(h.requests[0].options.signal.aborted, false);
    assert.equal(h.busy(), 'true');
    await h.clock.advance(1);
    assert.equal(h.requests[0].options.signal.aborted, true);
    assert.equal(h.busy(), null);
    assert.equal(h.statuses().length, 1);
    assert.equal(h.statuses()[0].textContent, '页面暂时无法加载，仍显示先前内容。重试');
    assert.equal(h.statuses()[0].querySelector('button').textContent, '重试');
    assert.equal(h.location.href, 'http://127.0.0.1:8080/');
    assert.equal(h.clock.timers.size, 0);
});
