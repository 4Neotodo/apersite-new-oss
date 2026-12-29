'use strict';

// Execute the actual header component with deterministic event/clock stubs.
// These tests cover hover timing and cancellation, not browser hit-testing or CSS geometry.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const filename = path.resolve(__dirname, '../app/wp-content/themes/apersite-theme/assets/js/navigation.js');
const source = fs.readFileSync(filename, 'utf8');

class Events {
    constructor() { this.listeners = new Map(); }
    addEventListener(type, callback) {
        const callbacks = this.listeners.get(type) || [];
        callbacks.push(callback); this.listeners.set(type, callbacks);
    }
    emit(type, options = {}) {
        const event = { type, target: this, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...options };
        for (const callback of this.listeners.get(type) || []) callback(event);
        return event;
    }
}
class Element extends Events {
    constructor(tag = 'div', classes = []) {
        super(); this.tag = tag; this.children = []; this.attributes = new Map(); this.parentElement = null;
        this.classes = new Set(classes); this.style = { setProperty() {} };
        this.classList = {
            add: (...values) => values.forEach((value) => this.classes.add(value)),
            remove: (...values) => values.forEach((value) => this.classes.delete(value)),
            contains: (value) => this.classes.has(value),
            toggle: (value, force) => { const enabled = force ?? !this.classes.has(value); enabled ? this.classes.add(value) : this.classes.delete(value); return enabled; },
        };
    }
    append(...children) { for (const child of children) { child.parentElement = this; this.children.push(child); } }
    setAttribute(key, value) { this.attributes.set(key, String(value)); }
    getAttribute(key) { return this.attributes.get(key) ?? null; }
    matches(selector) {
        return selector.split(',').some((part) => {
            const tag = part.match(/^[a-z]+/);
            if (tag && tag[0] !== this.tag) return false;
            for (const [, name] of part.matchAll(/\.([\w-]+)/g)) if (!this.classes.has(name)) return false;
            for (const [, key, value] of part.matchAll(/\[([\w-]+)(?:="([^"]*)")?\]/g)) {
                if (!this.attributes.has(key) || (value !== undefined && this.attributes.get(key) !== value)) return false;
            }
            return true;
        });
    }
    descendants() { return this.children.flatMap((child) => [child, ...child.descendants()]); }
    querySelectorAll(selector) {
        const chain = selector.split(' > ');
        return this.descendants().filter((node) => node.matches(chain.at(-1)) && (chain.length === 1 || node.parentElement?.matches(chain[0])));
    }
    querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
    contains(node) { return node === this || this.children.some((child) => child.contains(node)); }
    closest(selector) { return this.matches(selector) ? this : this.parentElement?.closest(selector) || null; }
    focus() { this.document.activeElement = this; this.emit('focus'); }
    getBoundingClientRect() { return { height: 64, left: 0, right: 1200 }; }
    getClientRects() { return [{}]; }
    insertAdjacentElement(_position, node) { this.parentElement.append(node); }
    remove() { if (this.parentElement) this.parentElement.children = this.parentElement.children.filter((child) => child !== this); }
}
function harness(mobile = false, childCurrent = false, hover = true) {
    const document = new Events();
    document.body = new Element('body'); document.documentElement = new Element('html');
    document.activeElement = document.body;
    document.createElement = (tag) => new Element(tag);
    const header = new Element('header'), footer = new Element('footer'), nav = new Element('nav'), toggle = new Element('button');
    const label = new Element('span', ['nav-toggle__label']); label.textContent = 'Menu'; toggle.append(label);
    const list = new Element('ul', ['main-menu']); nav.append(list); header.append(toggle, nav); document.body.append(header, footer);
    const makeItem = (title) => {
        const item = new Element('li', ['menu-item', 'menu-item-has-children']);
        const link = new Element('a'), text = new Element('span', ['nav-link-label']), panel = new Element('ul', ['sub-menu']);
        text.textContent = title; link.append(text); link.setAttribute('href', `/?album=${title}`);
        const childItem = new Element('li', ['menu-item']), child = new Element('a'), childText = new Element('span', ['nav-link-label']);
        child.append(childText); child.setAttribute('href', `/?album=${title}-child`); childItem.append(child); panel.append(childItem);
        item.append(link, panel); list.append(item); return { item, link, panel, child };
    };
    const first = makeItem('world'), second = makeItem('china');
    (childCurrent ? first.child : first.link).setAttribute('aria-current', 'page');
    for (const node of [document.body, ...document.body.descendants()]) node.document = document;
    const selectors = { '[data-site-header]': header, '[data-site-footer]': footer, '[data-primary-nav]': nav, '[data-nav-toggle]': toggle };
    document.querySelector = (selector) => selectors[selector] || null;
    document.querySelectorAll = () => [];
    const query = new Events(); query.matches = mobile;
    const pointerQuery = new Events(); pointerQuery.matches = hover;
    const window = new Events(); window.matchMedia = (value) => value === '(hover: hover) and (pointer: fine)' ? pointerQuery : query;
    let now = 0, sequence = 0, active = true;
    const timers = new Map(), cleanups = [];
    const lifecycle = {
        get active() { return active; },
        on: (target, type, callback) => target.addEventListener(type, callback),
        timeout(callback, delay) { if (!active) return 0; const id = ++sequence; timers.set(id, { at: now + delay, callback }); return id; },
        clearTimeout: (id) => timers.delete(id),
        cleanup: (callback) => cleanups.push(callback),
    };
    window.aperPage = { register(name, boot) { assert.equal(name, 'navigation'); boot(lifecycle); } };
    vm.runInNewContext(source, { window, document, queueMicrotask, URL, getComputedStyle: () => ({ paddingRight: '20px' }) }, { filename });
    const tick = (duration) => {
        const end = now + duration;
        while (true) {
            const next = [...timers].filter(([, timer]) => timer.at <= end).sort((a, b) => a[1].at - b[1].at)[0];
            if (!next) break;
            now = next[1].at; timers.delete(next[0]); if (active) next[1].callback();
        }
        now = end;
    };
    return { document, first, second, timers, query, tick,
        enter: (node = first.item, pointerType = 'mouse') => node.emit('pointerenter', { pointerType }),
        leave: (node = first.item, pointerType = 'mouse') => node.emit('pointerleave', { pointerType }),
        open: (entry = first) => entry.link.getAttribute('aria-expanded') === 'true',
        destroy() { active = false; cleanups.reverse().forEach((cleanup) => cleanup()); },
    };
}

test('an unfocused hover remains open across the gap until 200ms', () => {
    const h = harness(); h.enter(); h.leave(); h.tick(199);
    assert.equal(h.open(), true); h.tick(1); assert.equal(h.open(), false);
});
for (const destination of ['item', 'panel']) test(`entering the ${destination} cancels pending hover close`, () => {
    const h = harness(); h.enter(); h.leave(); h.tick(120); h.enter(h.first[destination]); h.tick(500);
    assert.equal(h.open(), true); assert.equal(h.timers.size, 0);
});
test('a second leave starts a new grace interval after reentry', () => {
    const h = harness(); h.enter(); h.leave(); h.tick(120); h.enter(); h.leave(); h.tick(199);
    assert.equal(h.open(), true); h.tick(1); assert.equal(h.open(), false);
});
test('entering a sibling immediately closes the old branch and cancels its timer', () => {
    const h = harness(); h.enter(); h.leave(); h.tick(120); h.enter(h.second.item);
    assert.equal(h.open(), false); assert.equal(h.open(h.second), true); assert.equal(h.timers.size, 0);
    h.tick(500); assert.equal(h.open(h.second), true);
});
test('focus entering a child during the grace interval keeps the menu available', () => {
    const h = harness(); h.enter(); h.leave(); h.tick(120); h.document.emit('keydown', { key: 'Tab' }); h.first.child.focus(); h.tick(500);
    assert.equal(h.open(), true);
});

test('a mouse click leaving focus on a parent does not pin the dropdown open', () => {
    const h = harness(); h.enter(); h.document.emit('pointerdown'); h.first.link.focus(); h.leave(); h.tick(200);
    assert.equal(h.open(), false); assert.equal(h.document.activeElement, h.first.link);
});

test('only the hovered link is highlighted, then the current page is restored', () => {
    const h = harness();
    assert.equal(h.first.link.classList.contains('is-menu-highlight'), true);
    h.enter(h.second.link);
    assert.equal(h.first.link.classList.contains('is-menu-highlight'), false);
    assert.equal(h.second.link.classList.contains('is-menu-highlight'), true);
    h.leave(h.second.link); h.enter(h.second.child);
    assert.equal(h.second.link.classList.contains('is-menu-highlight'), false);
    assert.equal(h.second.child.classList.contains('is-menu-highlight'), true);
    h.leave(h.second.child);
    assert.equal(h.first.link.classList.contains('is-menu-highlight'), true);
});

test('a child page identifies its top-level branch without highlighting both levels', () => {
    const h = harness(false, true);
    assert.equal(h.first.link.classList.contains('is-menu-highlight'), true);
    assert.equal(h.first.child.classList.contains('is-menu-highlight'), false);
    h.document.emit('keydown', { key: 'Tab' }); h.second.child.focus();
    assert.equal(h.first.link.classList.contains('is-menu-highlight'), false);
    assert.equal(h.second.child.classList.contains('is-menu-highlight'), true);
});

test('switching from keyboard focus to a pointer outside restores the current page and closes menus', () => {
    const h = harness(); h.document.emit('keydown', { key: 'Tab' }); h.second.link.focus();
    assert.equal(h.open(h.second), true);
    h.document.emit('pointermove', { pointerType: 'mouse', target: h.document.body, clientX: 300, clientY: 200 });
    assert.equal(h.open(h.second), false);
    assert.equal(h.first.link.classList.contains('is-menu-highlight'), true);
    assert.equal(h.second.link.classList.contains('is-menu-highlight'), false);
});
test('Escape closes immediately and cancels a pending hover close', () => {
    const h = harness(); h.enter(); h.leave(); h.tick(100); h.first.child.focus();
    assert.equal(h.document.emit('keydown', { key: 'Escape' }).defaultPrevented, true);
    assert.equal(h.open(), false); assert.equal(h.document.activeElement, h.first.link);
    assert.equal(h.timers.size, 0); h.tick(500); assert.equal(h.open(), false);
});
test('outside click closes immediately while no item is focused', () => {
    const h = harness(); h.enter(); h.leave(); h.tick(100); h.document.emit('click', { target: h.document.body });
    assert.equal(h.open(), false); assert.equal(h.timers.size, 0);
});
test('lifecycle cleanup cancels all pending submenu timers', () => {
    const h = harness(); h.enter(); h.leave(); assert.equal(h.timers.size, 1); h.destroy();
    assert.equal(h.timers.size, 0); assert.equal(h.open(), false); h.tick(1000); assert.equal(h.open(), false);
});
test('switching to the mobile drawer cancels pending close and keeps nested links expanded', () => {
    const h = harness(); h.enter(); h.leave(); h.query.matches = true; h.query.emit('change'); h.tick(500);
    assert.equal(h.timers.size, 0); assert.equal(h.open(), true); assert.equal(h.open(h.second), true);
});
test('touch input does not create hover timers or intercept the first link click', () => {
    for (const mobile of [false, true]) {
        const h = harness(mobile); h.enter(h.first.item, 'touch'); h.leave(h.first.item, 'touch'); h.tick(500);
        assert.equal(h.timers.size, 0); assert.equal(h.first.link.emit('click').defaultPrevented, false);
        assert.equal(h.open(), mobile);
    }
});

test('wide touch navigation opens on first tap and follows the parent on second tap', () => {
    const h = harness(false, false, false);
    h.first.link.emit('pointerdown', { pointerType: 'touch' });
    assert.equal(h.first.link.emit('click', { detail: 1 }).defaultPrevented, true);
    assert.equal(h.open(), true);
    h.first.link.emit('pointerdown', { pointerType: 'touch' });
    assert.equal(h.first.link.emit('click', { detail: 1 }).defaultPrevented, false);
    assert.equal(h.first.child.emit('click', { detail: 1 }).defaultPrevented, false);
});

test('mobile touch drawer links and wide-menu keyboard Enter navigate immediately', () => {
    const h = harness(true, false, false);
    h.first.link.emit('pointerdown', { pointerType: 'touch' });
    assert.equal(h.first.link.emit('click', { detail: 1 }).defaultPrevented, false);
    const wide = harness(false, false, false);
    assert.equal(wide.first.link.emit('click', { detail: 0 }).defaultPrevented, false);
});

test('focusout between pointerdown and child focus cannot remove a Pad click target', async () => {
    const h = harness(false, false, false);
    h.first.link.emit('click', { detail: 1 }); h.first.link.focus();
    h.document.emit('pointerdown', { target: h.first.child });
    h.document.activeElement = h.document.body;
    h.first.item.emit('focusout', { relatedTarget: h.first.child });
    await Promise.resolve();
    assert.equal(h.open(), true);
    h.first.child.focus();
    assert.equal(h.first.child.emit('click', { detail: 1 }).defaultPrevented, false);
});
