window.aperPage.register('homepage', (lifecycle) => {
    'use strict';

    const gallery = document.querySelector('[data-home-gallery]');
    if (!gallery) {
        return;
    }

    const slides = Array.from(gallery.querySelectorAll('[data-home-slide]'));
    const previous = gallery.querySelector('[data-gallery-previous]');
    const next = gallery.querySelector('[data-gallery-next]');
    const autoplay = gallery.querySelector('[data-gallery-autoplay]');
    const fullscreen = gallery.querySelector('[data-gallery-fullscreen]');
    const status = gallery.querySelector('[data-gallery-status]');
    const count = gallery.querySelector('[data-gallery-count]');
    const progress = gallery.querySelector('[data-gallery-progress]');
    const targets = Array.from(gallery.querySelectorAll('.home-slide__target'));
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const compactLandscape = window.matchMedia('(max-width: 940px) and (orientation: landscape) and (max-height: 520px)');
    // R12 W2-3: copy is a lead-in. Desktop 5 lines; Pad and phone 3 lines.
    const compactCopy = window.matchMedia('(max-width: 1200px)');
    const delay = Number.parseInt(gallery.dataset.autoplayDelay || '5000', 10);
    const fadeDuration = 900;
    const decodeGrace = 1500;
    const images = slides.map((slide) => slide.querySelector('.home-slide__media img'));
    const decoding = new Map();
    const idleDelay = 2000;
    const moveThreshold = 3;
    let activeIndex = 0;
    let timer = 0;
    let idleTimer = 0;
    let userPaused = reducedMotion.matches;
    let pointerStart = null;
    let lastPointer = null;
    let suppressClick = false;
    let geometryFrame = 0;
    let leaveTimer = 0;
    let waitTicket = 0;
    let started = false;

    // R12 W2-4: each work fades in (420ms, CSS) only after decode; the frame shows
    // the paper-deep placeholder until then. Settles on error so alt text is not hidden.
    const markLoaded = (image) => {
        if (lifecycle.active) image.classList.add('is-loaded');
    };
    const ensureDecoded = (image) => {
        if (!(image instanceof HTMLImageElement)) return Promise.resolve();
        if (decoding.has(image)) return decoding.get(image);
        if (image.loading === 'lazy') image.loading = 'eager';
        const loaded = image.complete && image.naturalWidth > 0
            ? Promise.resolve()
            : new Promise((resolve) => {
                image.addEventListener('load', resolve, { once: true });
                image.addEventListener('error', resolve, { once: true });
            });
        const promise = loaded
            .then(() => (image.decode ? image.decode() : undefined))
            .catch(() => undefined)
            .then(() => markLoaded(image));
        decoding.set(image, promise);
        return promise;
    };
    const isDecoded = (image) => !(image instanceof HTMLImageElement) || image.classList.contains('is-loaded');
    const prepareAround = () => {
        ensureDecoded(images[activeIndex]);
        if (slides.length > 1) ensureDecoded(images[(activeIndex + 1) % slides.length]);
    };

    const syncPortraitComposition = (slide, media) => {
        const slideStyle = window.getComputedStyle(slide);
        const naturalWidth = media.naturalWidth || Number(media.getAttribute('width'));
        const naturalHeight = media.naturalHeight || Number(media.getAttribute('height'));
        const portrait = naturalWidth > 0 && naturalHeight > naturalWidth;
        const eligibleLayout = naturalWidth > 0 && document.fullscreenElement !== gallery
            && slideStyle.display === 'grid' && !compactLandscape.matches;
        // R12b: --aper-k is the large-screen type factor (1 below 1800px).
        const scale = Number.parseFloat(window.getComputedStyle(document.documentElement).getPropertyValue('--aper-k')) || 1;
        if (!eligibleLayout) {
            slide.classList.remove('is-portrait-pair');
            slide.style.removeProperty('--aper-home-portrait-copy-width');
            slide.style.removeProperty('--aper-home-portrait-media-width');
            return;
        }

        const mediaStyle = window.getComputedStyle(media);
        const borderWidth = Number.parseFloat(mediaStyle.borderLeftWidth || '0')
            + Number.parseFloat(mediaStyle.borderRightWidth || '0');
        const borderHeight = Number.parseFloat(mediaStyle.borderTopWidth || '0')
            + Number.parseFloat(mediaStyle.borderBottomWidth || '0');
        const maximumHeight = Number.parseFloat(mediaStyle.maxHeight);
        const imageHeight = Math.min(naturalHeight + borderHeight,
            Number.isFinite(maximumHeight) ? maximumHeight : naturalHeight + borderHeight);
        const imageWidth = Math.max(1, imageHeight - borderHeight) * naturalWidth / naturalHeight + borderWidth;
        const availableWidth = slide.clientWidth - Number.parseFloat(slideStyle.paddingLeft || '0')
            - Number.parseFloat(slideStyle.paddingRight || '0');
        const gap = Math.min(56 * scale, Math.max(36, window.innerWidth * 0.034));
        // Big screens: the copy column is the body measure (30em of body text), so
        // nothing but the gap separates text and work.
        const bodyPx = Number.parseFloat(window.getComputedStyle(slide.querySelector('.home-slide__body') || slide).fontSize) || 13;
        const copyCap = scale > 1 ? 30 * bodyPx : 320;
        const copyWidth = Math.min(copyCap, Math.max(260, window.innerWidth * 0.25), Math.max(0, availableWidth - gap - 1));
        const photoWidth = Math.max(1, Math.min(imageWidth, availableWidth - copyWidth - gap));
        // Portraits always pair. On big screens (--aper-k > 1) every work pairs, and
        // otherwise a work pairs once its height-capped width leaves a wide hole in
        // the 2fr column: text and image stay one centred, compact group.
        const mediaColumn = (availableWidth - Math.min(120, Math.max(36, window.innerWidth * 0.034))) * 2 / 3;
        if (!portrait && scale <= 1 && mediaColumn - imageWidth <= 96) {
            slide.classList.remove('is-portrait-pair');
            slide.style.removeProperty('--aper-home-portrait-copy-width');
            slide.style.removeProperty('--aper-home-portrait-media-width');
            return;
        }
        // Width comes from intrinsic ratio and the CSS height cap, never from the
        // previously constrained frame. This stays stable across observer passes.
        for (const [property, value] of [
            ['--aper-home-portrait-copy-width', copyWidth],
            ['--aper-home-portrait-media-width', photoWidth],
        ]) {
            const pixels = `${Math.round(value * 1000) / 1000}px`;
            if (slide.style.getPropertyValue(property) !== pixels) slide.style.setProperty(property, pixels);
        }
        slide.classList.add('is-portrait-pair');
    };

    // The shared player owns its Audio instance and mount/restore lifecycle.
    // Publishing from this gallery keeps native Home fullscreen separate from album state.
    const publishFullscreen = () => {
        const isFullscreen = document.fullscreenElement === gallery;
        gallery.dispatchEvent(new CustomEvent('apersite:homefullscreenchange', {
            bubbles: true,
            detail: { fullscreen: isFullscreen, controlsVisible: !isFullscreen || !gallery.classList.contains('is-idle') },
        }));
    };

    // R12 W4: band text is always light gray. A mean sRGB luma >= 128 (0-255) of
    // the work under an inside band selects the deep 88% tier.
    const bandSamples = new WeakMap();
    let bandCaption = null;
    const sampleBandTone = (media, caption) => {
        if (caption.dataset.mode !== 'inside') {
            delete caption.dataset.band;
            return;
        }
        if (!media.complete || !media.naturalWidth) return;
        const mr = media.getBoundingClientRect();
        const cr = caption.getBoundingClientRect();
        const top = Math.max(cr.top, mr.top);
        const bottom = Math.min(cr.bottom, mr.bottom);
        const left = Math.max(cr.left, mr.left);
        const right = Math.min(cr.right, mr.right);
        if (bottom - top < 1 || right - left < 1) {
            delete caption.dataset.band;
            return;
        }
        const key = `${[top - mr.top, bottom - top, left - mr.left, right - left, mr.width, mr.height].map(Math.round).join('|')}|${media.currentSrc || media.src}`;
        const cached = bandSamples.get(media);
        let deep = cached?.key === key ? cached.deep : null;
        if (deep === null) {
            try {
                const canvas = document.createElement('canvas');
                canvas.width = 96;
                canvas.height = 32;
                const context = canvas.getContext('2d', { willReadFrequently: true });
                if (!context) throw new Error('Canvas unavailable');
                const sx = (left - mr.left) / mr.width * media.naturalWidth;
                const sw = (right - left) / mr.width * media.naturalWidth;
                const sy = (top - mr.top) / mr.height * media.naturalHeight;
                const sh = (bottom - top) / mr.height * media.naturalHeight;
                context.drawImage(media, sx, sy, Math.max(1, sw), Math.max(1, sh), 0, 0, canvas.width, canvas.height);
                const pixels = context.getImageData(0, 0, canvas.width, canvas.height).data;
                let sum = 0;
                for (let i = 0; i < pixels.length; i += 4) sum += 0.2126 * pixels[i] + 0.7152 * pixels[i + 1] + 0.0722 * pixels[i + 2];
                deep = sum / (pixels.length / 4) >= 128;
            } catch (error) {
                // Cross-origin media still displays; without pixels take the safer deep tier.
                deep = true;
            }
            bandSamples.set(media, { key, deep });
        }
        if (deep) caption.dataset.band = 'deep';
        else delete caption.dataset.band;
    };
    const syncBandScroll = (body) => {
        if (document.fullscreenElement === gallery && body.scrollTop + body.clientHeight < body.scrollHeight - 2) body.dataset.scrollMore = '';
        else delete body.dataset.scrollMore;
    };
    const resetBand = (caption) => {
        if (!caption) return;
        ['--cap-left', '--cap-width', '--cap-max', '--cap-body-max', '--cap-reserve', '--cap-bottom', '--cap-top', '--cap-img-h', '--cap-space']
            .forEach((property) => caption.style.removeProperty(property));
        delete caption.dataset.mode;
        delete caption.dataset.band;
        const body = caption.querySelector('.home-slide__body');
        if (body) {
            body.scrollTop = 0;
            body.removeAttribute('tabindex');
            delete body.dataset.scrollMore;
        }
    };
    const activeBandBody = () => {
        const caption = slides[activeIndex]?.querySelector('.home-slide__caption');
        const body = caption?.querySelector('.home-slide__body');
        const shown = gallery.classList.contains('is-caption-visible') || Boolean(caption?.matches(':focus-within'));
        return shown && body && body.scrollHeight > body.clientHeight + 1 ? body : null;
    };

    const syncCaptionGeometry = () => {
        const slide = slides[activeIndex];
        const media = slide?.querySelector('.home-slide__media img');
        const caption = slide?.querySelector('.home-slide__caption');
        if (!(media instanceof HTMLImageElement) || !(caption instanceof HTMLElement)) {
            return;
        }
        syncPortraitComposition(slide, media);
        const rect = media.getBoundingClientRect();
        if (rect.width <= 0) {
            return;
        }
        if (document.fullscreenElement === gallery) {
            // R12 W4: the same caption band as L3, hung on the work's rendered box.
            const viewportHeight = window.innerHeight;
            const body = caption.querySelector('.home-slide__body');
            if (bandCaption !== caption) {
                resetBand(bandCaption);
                bandCaption = caption;
                if (body) body.scrollTop = 0;
            }
            caption.style.removeProperty('--aper-home-media-height');
            caption.style.removeProperty('--aper-home-min-caption-height');
            delete caption.dataset.heightMode;
            caption.style.setProperty('--cap-left', `${rect.left}px`);
            caption.style.setProperty('--cap-width', `${rect.width}px`);
            caption.style.setProperty('--cap-max', 'none');
            caption.style.setProperty('--cap-body-max', 'none');
            const natural = caption.getBoundingClientRect().height;
            const bodyNatural = body ? body.getBoundingClientRect().height : 0;
            caption.style.removeProperty('--cap-max');
            caption.style.removeProperty('--cap-reserve');
            const space = viewportHeight - rect.bottom;
            // The fullscreen music player sits on the bottom edge. When it crosses the
            // band's text column the text must stay clear of it (it only fades on idle).
            const captionStyle = window.getComputedStyle(caption);
            const padLeft = Number.parseFloat(captionStyle.paddingLeft) || 0;
            const textLeft = rect.left + padLeft;
            const textRight = rect.right - (Number.parseFloat(captionStyle.paddingRight) || 0);
            const player = gallery.querySelector('[data-music-player]')?.getBoundingClientRect();
            const playerTop = player && player.width && player.left < textRight && player.right > textLeft ? player.top : Infinity;
            const freeBelow = Math.min(space, playerTop - 8 + 16 - rect.bottom);
            // Below only when the black area under the work holds the whole band
            // (with the 16px edge the below cap keeps) and is at least 96px tall.
            // Phone portrait: a long caption goes below once its label and two copy
            // lines fit; the rest scrolls inside the band.
            const phonePortrait = window.matchMedia('(max-width: 700px)').matches && viewportHeight > window.innerWidth;
            const bodyLine = body ? (Number.parseFloat(window.getComputedStyle(body).lineHeight) || 28) : 0;
            const needed = phonePortrait ? natural - bodyNatural + Math.min(bodyNatural, 2 * bodyLine) : natural;
            const below = space >= 96 && freeBelow - 16 >= needed;
            caption.dataset.mode = below ? 'below' : 'inside';
            caption.style.setProperty('--cap-bottom', `${space}px`);
            caption.style.setProperty('--cap-top', `${rect.bottom}px`);
            caption.style.setProperty('--cap-img-h', `${rect.height}px`);
            caption.style.setProperty('--cap-space', `${Math.max(0, freeBelow)}px`);
            // Inside: lift the text above a player that overlaps the work's bottom edge.
            if (!below && playerTop < rect.bottom + 8) caption.style.setProperty('--cap-reserve', `${Math.max(0, rect.bottom - playerTop + 8)}px`);
            // The band's cap is taken from the copy, which then scrolls inside the band.
            const cap = Number.parseFloat(window.getComputedStyle(caption).maxHeight);
            if (body && Number.isFinite(cap)) {
                const reserve = Number.parseFloat(caption.style.getPropertyValue('--cap-reserve')) || 0;
                let bodyMax = Math.max(0, cap - (natural - bodyNatural) - reserve);
                // Keep at least two whole lines of copy readable: when the player
                // reserve squeezes the body below that, the band grows upward instead
                // (never past the work's top edge).
                const lineHeight = Number.parseFloat(window.getComputedStyle(body).lineHeight) || 28;
                const minBody = Math.min(bodyNatural, Math.ceil(lineHeight * 2));
                if (bodyMax < minBody) {
                    const grown = Math.min(rect.height, (natural - bodyNatural) + reserve + minBody);
                    bodyMax = Math.max(0, grown - (natural - bodyNatural) - reserve);
                    caption.style.setProperty('--cap-max', `${grown}px`);
                }
                caption.style.setProperty('--cap-body-max', `${bodyMax}px`);
            }
            sampleBandTone(media, caption);
            if (body) {
                if (body.scrollHeight > body.clientHeight + 1) body.tabIndex = 0; else body.removeAttribute('tabindex');
                syncBandScroll(body);
            }
        } else {
            if (bandCaption) {
                resetBand(bandCaption);
                bandCaption = null;
            }
            caption.style.width = '';
            caption.style.left = '';
            caption.style.bottom = '';
            caption.style.transform = '';
            caption.style.setProperty('--aper-home-media-height', `${rect.height}px`);
            const body = caption.querySelector('.home-slide__body');
            const slot = caption.querySelector('.home-slide__controls-slot');
            const more = caption.querySelector('.home-slide__more');
            const maxLines = compactCopy.matches || compactLandscape.matches ? 3 : 5;
            // Portrait stacking sizes the caption by content; it is not bound to image height.
            const stacked = window.getComputedStyle(slide).display !== 'grid';
            if (more) more.hidden = true;
            let used = 0;
            Array.from(caption.children).forEach((part) => {
                const style = window.getComputedStyle(part);
                if (part === body || style.display === 'none') {
                    return;
                }
                // The slot's margin-top:auto resolves to the free space; it is not content.
                used += part.getBoundingClientRect().height
                    + (part === slot ? 0 : Number.parseFloat(style.marginTop || '0'))
                    + Number.parseFloat(style.marginBottom || '0');
            });
            const bodyStyle = body ? window.getComputedStyle(body) : null;
            const lineHeight = bodyStyle ? Number.parseFloat(bodyStyle.lineHeight) || 18 : 0;
            const bodyMargins = bodyStyle
                ? Number.parseFloat(bodyStyle.marginTop || '0') + Number.parseFloat(bodyStyle.marginBottom || '0')
                : 0;
            const minimumHeight = used + (body ? lineHeight + bodyMargins : 0);
            const needsMinimum = !stacked && rect.height < minimumHeight;
            // Only undersized panoramas exceed image height; ordinary images keep
            // strict equality and the existing typography/line-clamp behavior.
            caption.style.setProperty('--aper-home-min-caption-height', `${needsMinimum ? Math.ceil(minimumHeight) : 0}px`);
            caption.dataset.heightMode = stacked ? 'content' : (needsMinimum ? 'minimum-content' : 'media');
            if (body && slot) {
                const availableHeight = Math.max(rect.height, needsMinimum ? Math.ceil(minimumHeight) : 0);
                let lines = stacked ? maxLines
                    : Math.min(maxLines, Math.max(1, Math.floor((availableHeight - used - bodyMargins - 2) / lineHeight)));
                const setLines = () => caption.style.setProperty('--aper-home-copy-lines', String(lines));
                const overflowing = () => !stacked
                    && slot.getBoundingClientRect().bottom > caption.getBoundingClientRect().bottom + 0.5;
                const truncated = () => body.scrollHeight > body.clientHeight + 1;
                setLines();
                while (lines > 1 && overflowing()) {
                    lines -= 1;
                    setLines();
                }
                if (more && truncated()) {
                    // The exit link costs height; trade body lines for it, never the controls.
                    more.hidden = false;
                    while (lines > 1 && overflowing()) {
                        lines -= 1;
                        setLines();
                    }
                }
            }
            // Caption reflow can move the vertically centered group. Measure after it settles.
            const galleryRect = gallery.getBoundingClientRect();
            const currentMediaRect = media.getBoundingClientRect();
            gallery.style.setProperty('--aper-active-media-actions-top', `${Math.round(currentMediaRect.top - galleryRect.top + 8)}px`);
            gallery.style.setProperty('--aper-active-media-actions-right', `${Math.round(currentMediaRect.right - galleryRect.left - 8)}px`);
            if (slot) {
                const slotRect = slot.getBoundingClientRect();
                gallery.style.setProperty('--aper-home-controls-top', `${slotRect.top - galleryRect.top}px`);
                gallery.style.setProperty('--aper-home-controls-left', `${slotRect.left - galleryRect.left}px`);
            }
        }
    };

    const scheduleGeometry = () => {
        if (!lifecycle.active || geometryFrame) return;
        geometryFrame = lifecycle.frame(() => {
            geometryFrame = 0;
            if (lifecycle.active) syncCaptionGeometry();
        });
    };

    if (slides.length <= 1) {
        gallery.classList.add('is-single');
    }

    const announce = () => {
        if (!status || slides.length < 2) {
            return;
        }
        const title = slides[activeIndex].querySelector('h1')?.textContent.trim() || '';
        status.textContent = `Work ${activeIndex + 1} of ${slides.length}: ${title}`;
    };

    const showSlide = (index, shouldAnnounce = true) => {
        const previousIndex = activeIndex;
        activeIndex = (index + slides.length) % slides.length;
        // R12 W2-4: the outgoing work holds still beneath while the new one fades in
        // over 900ms, so the stage never shows through. Reduced motion swaps instantly.
        lifecycle.clearTimeout(leaveTimer);
        slides.forEach((slide) => slide.classList.remove('is-leaving'));
        if (started && previousIndex !== activeIndex && !reducedMotion.matches
            && document.fullscreenElement !== gallery) {
            slides[previousIndex].classList.add('is-leaving');
            leaveTimer = lifecycle.timeout(() => {
                slides.forEach((slide) => slide.classList.remove('is-leaving'));
            }, fadeDuration);
        }
        slides.forEach((slide, slideIndex) => {
            const isActive = slideIndex === activeIndex;
            slide.classList.toggle('is-active', isActive);
            slide.setAttribute('aria-hidden', String(!isActive));
            slide.inert = !isActive;
        });
        if (count) {
            count.textContent = `${String(activeIndex + 1).padStart(2, '0')} / ${String(slides.length).padStart(2, '0')}`;
        }
        if (shouldAnnounce) {
            announce();
        }
        gallery.classList.remove('is-media-hovered');
        progress?.classList.remove('is-running', 'is-paused');
        prepareAround();
        scheduleGeometry();
    };

    // R12 W2-7: the dwell line runs linearly with the autoplay delay and holds
    // where it is while paused. Hidden entirely under reduced motion (CSS).
    const runProgress = () => {
        if (!progress) return;
        progress.style.setProperty('--aper-home-dwell', `${delay}ms`);
        progress.classList.remove('is-running', 'is-paused');
        void progress.offsetWidth;
        progress.classList.add('is-running');
    };
    const holdProgress = () => {
        if (progress?.classList.contains('is-running')) progress.classList.add('is-paused');
    };

    const clearTimer = () => {
        lifecycle.clearTimeout(timer);
        timer = 0;
        waitTicket += 1;
    };

    const schedule = () => {
        clearTimer();
        if (slides.length < 2 || userPaused || document.hidden) {
            holdProgress();
            return;
        }
        runProgress();
        const advance = () => {
            showSlide(activeIndex + 1, false);
            schedule();
        };
        timer = lifecycle.timeout(() => {
            const upcoming = images[(activeIndex + 1) % slides.length];
            if (isDecoded(upcoming)) {
                advance();
                return;
            }
            // R12 W2-4: give an undecoded next work at most 1500ms more, then advance anyway.
            const ticket = waitTicket;
            timer = lifecycle.timeout(() => {
                if (ticket === waitTicket) advance();
            }, decodeGrace);
            ensureDecoded(upcoming).then(() => {
                if (lifecycle.active && ticket === waitTicket) advance();
            });
        }, delay);
    };

    const syncAutoplayButton = () => {
        if (!autoplay) {
            return;
        }
        autoplay.setAttribute('aria-pressed', String(userPaused));
        autoplay.setAttribute('aria-label', userPaused ? 'Play slideshow' : 'Pause slideshow');
    };

    const setUserPaused = (paused) => {
        userPaused = paused;
        syncAutoplayButton();
        schedule();
    };

    const showFullscreenUi = (event) => {
        if (document.fullscreenElement !== gallery) {
            return;
        }
        gallery.classList.remove('is-idle');
        if (event) {
            // Lower half, or on the band itself (a tall inside band can reach the upper half).
            const onBand = event.target instanceof Element
                && Boolean(event.target.closest('.home-slide.is-active .home-slide__caption'));
            gallery.classList.toggle('is-caption-visible', onBand || event.clientY >= window.innerHeight / 2);
        }
        publishFullscreen();
        lifecycle.clearTimeout(idleTimer);
        idleTimer = lifecycle.timeout(() => {
            gallery.classList.add('is-idle');
            publishFullscreen();
        }, idleDelay);
    };

    const updateMediaHover = (event) => {
        const media = slides[activeIndex]?.querySelector('.home-slide__media img');
        if (!(media instanceof HTMLImageElement)) {
            gallery.classList.remove('is-media-hovered');
            return;
        }
        const rect = media.getBoundingClientRect();
        gallery.classList.toggle(
            'is-media-hovered',
            event.clientX >= rect.left && event.clientX <= rect.right
                && event.clientY >= rect.top && event.clientY <= rect.bottom,
        );
    };

    previous?.addEventListener('click', () => {
        showSlide(activeIndex - 1);
        schedule();
    });
    next?.addEventListener('click', () => {
        showSlide(activeIndex + 1);
        schedule();
    });
    autoplay?.addEventListener('click', () => setUserPaused(!userPaused));

    fullscreen?.addEventListener('click', async () => {
        try {
            if (document.fullscreenElement === gallery) {
                await document.exitFullscreen();
            } else if (gallery.requestFullscreen) {
                await gallery.requestFullscreen();
            }
        } catch (error) {
            if (lifecycle.active && status) status.textContent = 'Fullscreen is unavailable in this browser.';
        }
        if (!lifecycle.active && document.fullscreenElement === gallery) document.exitFullscreen().catch(() => undefined);
    });

    lifecycle.on(document, 'fullscreenchange', () => {
        if (!fullscreen) {
            return;
        }
        const isFullscreen = document.fullscreenElement === gallery;
        fullscreen.setAttribute('aria-label', isFullscreen ? 'Exit fullscreen' : 'Enter fullscreen');
        if (isFullscreen) {
            setUserPaused(true);
            // R12 W4: entering fullscreen shows the band first; the pointer rules take over after.
            gallery.classList.remove('is-media-hovered');
            gallery.classList.add('is-caption-visible');
            lastPointer = null;
            showFullscreenUi();
        } else {
            lifecycle.clearTimeout(idleTimer);
            gallery.classList.remove('is-idle', 'is-caption-visible');
            lastPointer = null;
            publishFullscreen();
        }
        scheduleGeometry();
    });

    targets.forEach((target) => {
        target.addEventListener('click', (event) => {
            if (suppressClick) {
                event.preventDefault();
                suppressClick = false;
                return;
            }
            if (document.fullscreenElement !== gallery) {
                return;
            }
            event.preventDefault();
            showSlide(activeIndex + 1);
            setUserPaused(true);
        });
    });

    // A swipe that ends on the "全文" link must not also follow it.
    gallery.querySelectorAll('.home-slide__more').forEach((link) => {
        link.addEventListener('click', (event) => {
            if (!suppressClick) return;
            event.preventDefault();
            suppressClick = false;
        });
    });

    gallery.addEventListener('keydown', (event) => {
        // The shared player may be mounted here during native fullscreen.
        // Its range/drag keys and Space must never control the Home slideshow.
        // Returning leaves Tab/Escape free to reach the enclosing document/browser.
        if (event.target instanceof Element && event.target.closest('[data-music-player]')) {
            return;
        }
        if (event.target.closest('button, a') && event.key === ' ') {
            return;
        }
        if (document.fullscreenElement === gallery) {
            showFullscreenUi();
            // R12 W4: up/down/PageUp/PageDown only scroll the band copy; left/right still page.
            if (['ArrowUp', 'ArrowDown', 'PageUp', 'PageDown'].includes(event.key)) {
                event.preventDefault();
                const body = activeBandBody();
                if (body) {
                    const line = Number.parseFloat(window.getComputedStyle(body).lineHeight) || 24;
                    const step = event.key.startsWith('Page') ? Math.max(line, body.clientHeight - line) : line;
                    body.scrollTop += (event.key === 'ArrowUp' || event.key === 'PageUp' ? -1 : 1) * step;
                }
                return;
            }
        }
        if (event.key === 'ArrowLeft') {
            event.preventDefault();
            showSlide(activeIndex - 1);
            schedule();
        } else if (event.key === 'ArrowRight') {
            event.preventDefault();
            showSlide(activeIndex + 1);
            schedule();
        } else if (event.key === ' ') {
            event.preventDefault();
            setUserPaused(!userPaused);
        }
    });

    gallery.addEventListener('mouseleave', () => {
        gallery.classList.remove('is-media-hovered');
        if (document.fullscreenElement === gallery) {
            lastPointer = null;
            gallery.classList.remove('is-caption-visible');
        }
    });
    // R12 W4: the wheel over the band scrolls its copy and never reaches the page.
    gallery.addEventListener('wheel', (event) => {
        if (document.fullscreenElement !== gallery || !(event.target instanceof Element)) return;
        const caption = event.target.closest('.home-slide.is-active .home-slide__caption');
        if (!caption) return;
        event.preventDefault();
        const body = caption.querySelector('.home-slide__body');
        if (!body) return;
        const unit = event.deltaMode === 1 ? (Number.parseFloat(window.getComputedStyle(body).lineHeight) || 24)
            : event.deltaMode === 2 ? body.clientHeight : 1;
        body.scrollTop += event.deltaY * unit;
    }, { passive: false });
    gallery.querySelectorAll('.home-slide__body').forEach((body) => {
        body.addEventListener('scroll', () => syncBandScroll(body), { passive: true });
    });
    gallery.addEventListener('pointermove', (event) => {
        if (document.fullscreenElement === gallery) {
            if (!lastPointer || Math.hypot(event.clientX - lastPointer.x, event.clientY - lastPointer.y) > moveThreshold) {
                lastPointer = { x: event.clientX, y: event.clientY };
                showFullscreenUi(event);
            }
            return;
        }
        updateMediaHover(event);
    }, { passive: true });
    gallery.addEventListener('focusin', () => showFullscreenUi());

    // R12c: fullscreen band clicks page like the work (desktop). Touch taps never page:
    // they bring the controls back, like moving a mouse (handled in pointerup).
    gallery.addEventListener('click', (event) => {
        if (document.fullscreenElement !== gallery || suppressClick || !(event.target instanceof Element)) return;
        if (!event.target.closest('.home-slide.is-active .home-slide__caption') || event.target.closest('a, button, [data-music-player]')) return;
        if (!(window.getSelection()?.isCollapsed ?? true)) return;
        showSlide(activeIndex + 1);
        setUserPaused(true);
    });
    gallery.addEventListener('pointerdown', (event) => {
        suppressClick = false;
        if (event.target.closest('button')) {
            pointerStart = null;
            return;
        }
        pointerStart = { x: event.clientX, y: event.clientY };
    });
    gallery.addEventListener('pointerup', (event) => {
        if (!pointerStart) {
            return;
        }
        const deltaX = event.clientX - pointerStart.x;
        const deltaY = event.clientY - pointerStart.y;
        pointerStart = null;
        if (event.pointerType === 'touch' && document.fullscreenElement === gallery && Math.hypot(deltaX, deltaY) <= 8
            && !(event.target instanceof Element && event.target.closest('a, button, [data-music-player]'))) {
            if (gallery.classList.contains('is-idle')) gallery.classList.add('is-caption-visible');
            else if (!(event.target instanceof Element && event.target.closest('.home-slide__caption'))) gallery.classList.toggle('is-caption-visible');
            showFullscreenUi();
            suppressClick = true;
            return;
        }
        if (Math.abs(deltaX) < 40 || Math.abs(deltaX) <= Math.abs(deltaY)) {
            return;
        }
        showSlide(activeIndex + (deltaX < 0 ? 1 : -1));
        suppressClick = true;
        schedule();
    });
    gallery.addEventListener('pointercancel', () => { pointerStart = null; });

    lifecycle.on(document, 'visibilitychange', schedule);
    lifecycle.on(window, 'resize', scheduleGeometry);
    gallery.querySelectorAll('.home-slide__media img').forEach((image) => image.addEventListener('load', scheduleGeometry));
    if (window.ResizeObserver) {
        let galleryWidth = gallery.getBoundingClientRect().width;
        const observer = lifecycle.resize((entries) => {
            let changed = false;
            entries.forEach((entry) => {
                if (entry.target !== gallery) {
                    changed = true;
                } else if (Math.abs(entry.contentRect.width - galleryWidth) > 0.5) {
                    galleryWidth = entry.contentRect.width;
                    changed = true;
                }
            });
            if (changed) scheduleGeometry();
        });
        gallery.querySelectorAll('.home-slide__media img').forEach((image) => observer.observe(image));
        observer.observe(gallery);
    }
    document.fonts?.ready.then(scheduleGeometry);
    lifecycle.on(reducedMotion, 'change', (event) => setUserPaused(event.matches));

    lifecycle.cleanup(() => {
        clearTimer();
        lifecycle.clearTimeout(idleTimer);
        lifecycle.clearTimeout(leaveTimer);
        lifecycle.cancelFrame(geometryFrame);
        geometryFrame = 0;
        pointerStart = null;
        lastPointer = null;
        gallery.dispatchEvent(new CustomEvent('apersite:homefullscreenchange', {
            bubbles: true, detail: { fullscreen: false, controlsVisible: true },
        }));
        if (document.fullscreenElement === gallery) document.exitFullscreen().catch(() => undefined);
    });

    // Cached works are marked before the fade gate engages, so they never flash.
    images.forEach((image) => {
        if (image instanceof HTMLImageElement && image.complete && image.naturalWidth > 0) image.classList.add('is-loaded');
    });
    gallery.classList.add('is-decode-managed');
    syncAutoplayButton();
    showSlide(0, false);
    started = true;
    schedule();
});
