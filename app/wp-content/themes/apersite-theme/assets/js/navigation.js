window.aperPage.register('navigation', (lifecycle) => {
    'use strict';

    const header = document.querySelector('[data-site-header]');
    const footer = document.querySelector('[data-site-footer]');
    const nav = document.querySelector('[data-primary-nav]');
    const navToggle = document.querySelector('[data-nav-toggle]');
    if (!header || !nav || !navToggle) {
        return;
    }

    const mobileQuery = window.matchMedia('(max-width:700px), (max-width:940px) and (orientation:landscape) and (max-height:520px)');
    const hoverQuery = window.matchMedia('(hover: hover) and (pointer: fine)');
    const navLabel = navToggle.querySelector('.nav-toggle__label');
    const menuLabel = navLabel?.textContent || 'Menu';
    const submenuParents = Array.from(nav.querySelectorAll('.menu-item-has-children'));

    const directChild = (parent, selector) => Array.from(parent.children).find((child) => child.matches(selector));
    // Fallback taxonomy links use the same text-sized selection line as WP links.
    nav.querySelectorAll('a').forEach((link) => {
        if (link.querySelector('.nav-link-label')) return;
        const label = document.createElement('span');
        label.className = 'nav-link-label';
        label.append(...link.childNodes);
        link.append(label);
    });
    nav.querySelectorAll('.menu-item-home > a').forEach((link) => link.classList.add('menu-home-link'));
    // WP supplies aria-current for assigned menus. The taxonomy fallback has no
    // walker state, so recognize one exact local destination first.
    if (!nav.querySelector('a[aria-current="page"]')) {
        const canonicalOrigin = new URL(document.querySelector('meta[name="aper-site-root"]')?.content || location.href).origin;
        const routeKey = (value) => {
            const url = new URL(value, location.href);
            if (url.origin !== location.origin && url.origin !== canonicalOrigin) return null;
            url.searchParams.sort();
            return (url.pathname.replace(/\/$/, '') || '/') + '?' + url.searchParams.toString();
        };
        const current = routeKey(location.href);
        const matches = [...nav.querySelectorAll('a[href]')].filter((link) => routeKey(link.href) === current);
        if (matches.length === 1) matches[0].setAttribute('aria-current', 'page');
    }

    const menuLinks = Array.from(nav.querySelectorAll('a'));
    let currentItem = (nav.querySelector('a[aria-current="page"]') || nav.querySelector('.current-menu-ancestor > a'))?.closest('.menu-item');
    while (currentItem?.parentElement.matches('.sub-menu')) currentItem = currentItem.parentElement.closest('.menu-item');
    const currentMenuLink = currentItem ? directChild(currentItem, 'a') : null;
    let keyboardNavigation = false;
    let hoveredLink = null;
    let touchedMenuLink = null;
    const updateHighlight = () => {
        const focused = keyboardNavigation && menuLinks.includes(document.activeElement) ? document.activeElement : null;
        const selected = hoveredLink || touchedMenuLink || focused || currentMenuLink;
        menuLinks.forEach((link) => link.classList.toggle('is-menu-highlight', link === selected));
    };
    lifecycle.on(document, 'keydown', (event) => {
        if (['Tab', 'ArrowDown', 'ArrowUp', 'ArrowLeft', 'ArrowRight', ' ', 'Enter', 'Escape'].includes(event.key)) {
            keyboardNavigation = true;
            hoveredLink = null;
            touchedMenuLink = null;
            updateHighlight();
        }
    }, true);
    lifecycle.on(document, 'pointerdown', (event) => {
        keyboardNavigation = false;
        if (event.pointerType === 'touch') hoveredLink = null;
        if (!nav.contains(event.target)) { hoveredLink = null; if (!mobileQuery.matches) closeSubmenus(); }
        updateHighlight();
    }, true);
    menuLinks.forEach((link) => {
        link.addEventListener('pointerenter', (event) => {
            if (event.pointerType === 'touch' || !hoverQuery.matches) return;
            keyboardNavigation = false;
            hoveredLink = link;
            updateHighlight();
        });
        link.addEventListener('pointerleave', () => {
            if (hoveredLink === link) hoveredLink = null;
            updateHighlight();
        });
        link.addEventListener('focus', updateHighlight);
        link.addEventListener('blur', () => queueMicrotask(updateHighlight));
    });
    updateHighlight();

    let returningMenuFocus = false;
    const submenuCloseTimers = new Map();
    const cancelSubmenuClose = (item) => {
        lifecycle.clearTimeout(submenuCloseTimers.get(item));
        submenuCloseTimers.delete(item);
    };
    const setSubmenuOpen = (item, open) => {
        cancelSubmenuClose(item);
        if (open) {
            Array.from(item.parentElement.children).filter((sibling) => sibling !== item && sibling.matches('.menu-item-has-children'))
                .forEach((sibling) => setSubmenuOpen(sibling, false));
        }
        const expanded = mobileQuery.matches || open;
        if (!expanded && touchedMenuLink && item.contains(touchedMenuLink)) {
            touchedMenuLink = null;
            updateHighlight();
        }
        item.classList.toggle('submenu-dismissed', !expanded);
        item.classList.toggle('submenu-open', expanded);
        directChild(item, 'a[aria-controls]')?.setAttribute('aria-expanded', String(expanded));
    };

    submenuParents.forEach((item, index) => {
        const link = directChild(item, 'a');
        const submenu = directChild(item, '.sub-menu');
        if (!link || !submenu) {
            return;
        }

        const submenuId = submenu.id || `apersite-submenu-${index + 1}`;
        submenu.id = submenuId;
        link.setAttribute('aria-expanded', String(mobileQuery.matches));
        link.setAttribute('aria-controls', submenuId);
        link.setAttribute('aria-keyshortcuts', mobileQuery.matches ? 'ArrowDown' : 'ArrowDown Space');
        let pointerType = '';
        link.addEventListener('pointerdown', (event) => { pointerType = event.pointerType; });
        link.addEventListener('click', (event) => {
            const touchActivation = event.detail !== 0 && (pointerType === 'touch' || !hoverQuery.matches);
            pointerType = '';
            // The wide Pad menu has no drawer: first tap exposes its branch,
            // second tap follows the parent. Drawer links always navigate first tap.
            if (!mobileQuery.matches && touchActivation && !item.classList.contains('submenu-open')) {
                event.preventDefault();
                setSubmenuOpen(item, true);
                touchedMenuLink = link;
                updateHighlight();
            }
        });
        link.addEventListener('focus', () => {
            if (!mobileQuery.matches && keyboardNavigation && !returningMenuFocus) setSubmenuOpen(item, true);
        });

        item.addEventListener('pointerleave', (event) => {
            if (mobileQuery.matches || event.pointerType === 'touch' || !hoverQuery.matches) return;
            item.classList.remove('submenu-dismissed');
            cancelSubmenuClose(item);
            if (!keyboardNavigation || !item.contains(document.activeElement)) {
                // Keep the dropdown reachable while the pointer crosses the
                // space between its parent label and the paper panel.
                submenuCloseTimers.set(item, lifecycle.timeout(() => {
                    submenuCloseTimers.delete(item);
                    if (!mobileQuery.matches && (!keyboardNavigation || !item.contains(document.activeElement))) setSubmenuOpen(item, false);
                }, 200));
            }
        });
        item.addEventListener('pointerenter', (event) => {
            cancelSubmenuClose(item);
            if (!mobileQuery.matches && event.pointerType !== 'touch' && hoverQuery.matches) {
                keyboardNavigation = false;
                touchedMenuLink = null;
                setSubmenuOpen(item, true);
                updateHighlight();
            }
        });
        submenu.addEventListener('pointerenter', () => cancelSubmenuClose(item));
        link.addEventListener('keydown', (event) => {
            if (event.key === ' ' && !mobileQuery.matches) {
                event.preventDefault();
                setSubmenuOpen(item, !item.classList.contains('submenu-open'));
                return;
            }
            if (event.key !== 'ArrowDown') {
                return;
            }
            const firstLink = submenu.querySelector('a');
            if (!firstLink) {
                return;
            }
            event.preventDefault();
            setSubmenuOpen(item, true);
            firstLink.focus();
        });
        item.addEventListener('focusout', (event) => {
            // Pointerdown temporarily makes body active before the child link
            // receives focus. Closing here removes the click target before up.
            // Pointer interaction already closes on leave or an outside click.
            if (!keyboardNavigation || item.contains(event.relatedTarget)) return;
            queueMicrotask(() => {
                if (!item.contains(document.activeElement)) setSubmenuOpen(item, false);
            });
        });
    });

    const closeSubmenus = () => {
        submenuParents.forEach((item) => {
            setSubmenuOpen(item, false);
        });
    };

    const isolated = new Map();
    const backdrop = document.createElement('div');
    backdrop.className = 'nav-backdrop';
    backdrop.hidden = true;
    backdrop.setAttribute('aria-hidden', 'true');
    header.insertAdjacentElement('afterend', backdrop);
    const setNavOpen = (open, returnFocus = false) => {
        nav.classList.toggle('is-open', open);
        navToggle.setAttribute('aria-expanded', String(open));
        navToggle.setAttribute('aria-label', open ? '关闭菜单' : menuLabel);
        if (navLabel) navLabel.textContent = open ? '×' : menuLabel;
        document.body.classList.toggle('nav-open', open && mobileQuery.matches);
        const isolate = open && mobileQuery.matches;
        backdrop.hidden = !isolate;
        if (isolate) {
            document.querySelectorAll('body > main, body > footer, body > [data-music-player]').forEach((node) => {
                if (!isolated.has(node)) isolated.set(node, node.inert);
                node.inert = true;
            });
        } else {
            isolated.forEach((wasInert, node) => { node.inert = wasInert; });
            isolated.clear();
        }
        if (!open) {
            closeSubmenus();
            if (returnFocus) {
                navToggle.focus();
            }
        }
    };

    navToggle.addEventListener('click', () => {
        setNavOpen(navToggle.getAttribute('aria-expanded') !== 'true');
    });

    lifecycle.on(document, 'keydown', (event) => {
        if (event.key === 'Tab' && mobileQuery.matches && nav.classList.contains('is-open')) {
            const focusable = [navToggle, ...nav.querySelectorAll('a,button')].filter((node) => node.getClientRects().length && !node.disabled);
            const first = focusable[0], last = focusable[focusable.length - 1];
            if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
        }
        if (event.key === 'Escape') {
            const activeMenu = document.activeElement?.closest('.menu-item-has-children');
            if (!mobileQuery.matches && activeMenu) {
                event.preventDefault();
                closeSubmenus();
                activeMenu.classList.add('submenu-dismissed');
                returningMenuFocus = true;
                directChild(activeMenu, 'a')?.focus();
                returningMenuFocus = false;
                return;
            }
            setNavOpen(false, mobileQuery.matches && nav.classList.contains('is-open'));
        }
    });

    lifecycle.on(document, 'click', (event) => {
        if (nav.contains(event.target) || navToggle.contains(event.target)) {
            return;
        }
        if (!mobileQuery.matches) {
            closeSubmenus();
            // A non-focusable outside target may leave focus in the menu.
            submenuParents.forEach((item) => item.classList.add('submenu-dismissed'));
        } else if (nav.classList.contains('is-open')) {
            setNavOpen(false);
        }
    });

    const handleViewportChange = () => {
        hoveredLink = null;
        touchedMenuLink = null;
        updateHighlight();
        setNavOpen(false);
        submenuParents.forEach((item) => directChild(item, 'a[aria-controls]')?.setAttribute('aria-keyshortcuts', mobileQuery.matches ? 'ArrowDown' : 'ArrowDown Space'));
    };
    lifecycle.on(mobileQuery, 'change', handleViewportChange);

    const measureChrome = () => {
        document.documentElement.style.setProperty('--aper-header-clearance', `${Math.ceil(header.getBoundingClientRect().height)}px`);
        if (!mobileQuery.matches) {
            const rightEdge = header.getBoundingClientRect().right - parseFloat(getComputedStyle(header).paddingRight || '0');
            submenuParents.filter((item) => !item.parentElement.matches('.sub-menu')).forEach((item) => {
                const left = directChild(item, 'a')?.getBoundingClientRect().left ?? 0;
                item.style.setProperty('--submenu-available', `${Math.max(1, rightEdge - left)}px`);
            });
        }
        if (footer) {
            document.documentElement.style.setProperty('--aper-footer-clearance', `${Math.ceil(footer.getBoundingClientRect().height)}px`);
        }
    };

    // Idle pointer hiding only on the approved Home/L1 surfaces and mouse input.
    let idleTimer;
    let lastPointer = null;
    const wakePointer = () => {
        lifecycle.clearTimeout(idleTimer);
        document.body.classList.remove('aper-pointer-idle');
        if ((document.body.classList.contains('home') || document.querySelector('[data-album-page]')) && !document.body.classList.contains('album-viewer-open') && !document.body.classList.contains('nav-open')) {
            idleTimer = lifecycle.timeout(() => document.body.classList.add('aper-pointer-idle'), 2000);
        }
    };
    lifecycle.on(document, 'pointermove', (event) => {
        if (event.pointerType !== 'mouse') return;
        if (keyboardNavigation) {
            keyboardNavigation = false;
            if (!nav.contains(event.target)) { hoveredLink = null; if (!mobileQuery.matches) closeSubmenus(); }
            updateHighlight();
        }
        if (lastPointer && Math.hypot(event.clientX - lastPointer.x, event.clientY - lastPointer.y) <= 3) return;
        lastPointer = { x: event.clientX, y: event.clientY };
        wakePointer();
    }, { passive:true });
    lifecycle.on(document, 'keydown', () => { lifecycle.clearTimeout(idleTimer); document.body.classList.remove('aper-pointer-idle'); });
    lifecycle.on(document, 'apersite:viewerchange', () => { lifecycle.clearTimeout(idleTimer); document.body.classList.remove('aper-pointer-idle'); });
    lifecycle.cleanup(() => {
        lifecycle.clearTimeout(idleTimer);
        submenuCloseTimers.forEach((timer) => lifecycle.clearTimeout(timer));
        submenuCloseTimers.clear();
        setNavOpen(false);
        backdrop.remove();
        lastPointer = null;
        document.body.classList.remove('aper-pointer-idle');
    });
    measureChrome();
    if ('ResizeObserver' in window) {
        const observer = lifecycle.resize(measureChrome);
        observer.observe(header);
        if (footer) {
            observer.observe(footer);
        }
    } else {
        lifecycle.on(window, 'resize', measureChrome, { passive: true });
    }
});
