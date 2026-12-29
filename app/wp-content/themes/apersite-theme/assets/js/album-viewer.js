window.aperPage.register('album', (lifecycle) => {
    'use strict';
    const page = document.querySelector('[data-album-page]');
    const viewer = document.querySelector('[data-album-viewer]');
    if (!page || !viewer) return;
    const cards = Array.from(page.querySelectorAll('[data-album-card]'));
    const slides = Array.from(viewer.querySelectorAll('[data-viewer-slide]'));
    if (!slides.length) return;
    const heading = page.querySelector('.album-heading');
    const measureHeading = () => {
        if (heading) page.style.setProperty('--album-heading-height', `${heading.getBoundingClientRect().height}px`);
    };
    measureHeading();
    if (heading && 'ResizeObserver' in window) {
        lifecycle.resize(measureHeading).observe(heading);
    } else {
        lifecycle.on(window, 'resize', measureHeading, { passive: true });
    }
    document.fonts?.ready.then(() => { if (lifecycle.active) measureHeading(); });
    // R12 W3-1: L1 thumbnails fade in after decode; cached ones are marked first.
    page.querySelectorAll('[data-card-image]').forEach((image) => {
        const reveal = () => image.classList.add('is-loaded');
        if (image.complete) { reveal(); return; }
        lifecycle.on(image, 'load', () => { (image.decode ? image.decode() : Promise.resolve()).catch(() => undefined).then(reveal); }, { once: true });
        lifecycle.on(image, 'error', reveal, { once: true });
    });
    page.dataset.cardFade = 'true';
    const closeButton = viewer.querySelector('[data-viewer-close]');
    const previousButton = viewer.querySelector('[data-viewer-previous]');
    const nextButton = viewer.querySelector('[data-viewer-next]');
    const autoplayButton = viewer.querySelector('[data-viewer-autoplay]');
    const fullscreenButton = viewer.querySelector('[data-viewer-fullscreen]');
    const panel = viewer.querySelector('[data-comment-panel]');
    const panelBody = panel?.querySelector('[data-comment-panel-body]');
    const scrollHint = panel?.querySelector('[data-comment-scroll-hint]');
    const status = viewer.querySelector('[data-viewer-status]');
    const backdrop = viewer.querySelector('[data-viewer-backdrop]');
    const resolutionNote = viewer.querySelector('[data-viewer-resolution]');
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const delay = Number.parseInt(viewer.dataset.autoplayDelay || '3000', 10);
    const idleDelay = 2000;
    const albumId = page.dataset.albumId || '';
    const albumPageKey = location.pathname + location.search;
    const backgroundInert = new Map();
    const commentInert = new Map();
    let activeIndex = 0, timer = 0, idleTimer = 0, idleDeadline = 0, layoutFrame = 0, autoplayToken = 0;
    let open = false, ownsHistoryEntry = false, userPaused = reducedMotion.matches;
    let lastPointer = null, gesture = null, suppressClickUntil = 0, returnFocus = null, commentSnapshot = null;
    let restoringCommentFocus = false;
    viewer.classList.toggle('is-single', slides.length <= 1);
    const activeSlide = () => slides[activeIndex];
    const activeType = () => activeSlide()?.dataset.mediaType || '';
    const isFullscreen = () => viewer.classList.contains('is-fullscreen');
    const commentsOpen = () => Boolean(panel && !panel.hidden);
    const updateScrollHint = () => {
        if (!panelBody || !scrollHint) return;
        scrollHint.hidden = !commentsOpen() || panel.classList.contains('is-collapsed')
            || panelBody.scrollHeight <= panelBody.clientHeight + 2
            || panelBody.scrollTop + panelBody.clientHeight >= panelBody.scrollHeight - 3;
    };
    const mediaOf = (slide) => slide?.querySelector('.album-viewer__media img, .album-viewer__media video');
    const mediaElement = () => mediaOf(activeSlide());
    const activeCaption = () => activeSlide()?.querySelector('[data-viewer-caption]');
    const captionExpanded = () => Boolean(activeCaption()?.classList.contains('is-expanded'));
    // R12 W3-13: an image counts as ready only after decode (or a final error).
    const readyMedia = new WeakSet(), decoding = new Map();
    const mediaReady = (media) => !(media instanceof HTMLImageElement) || readyMedia.has(media);
    const syncPending = () => { viewer.classList.toggle('is-media-pending', open && !mediaReady(mediaElement())); };
    const prepareMedia = (media) => {
        if (mediaReady(media)) return Promise.resolve();
        if (decoding.has(media)) return decoding.get(media);
        if (media.loading !== 'eager') media.loading = 'eager';
        const pending = (media.decode ? media.decode() : Promise.resolve()).catch(() => new Promise((resolve) => {
            // decode() can reject before a lazy fetch settles; wait for the real outcome.
            if (media.complete) { resolve(); return; }
            media.addEventListener('load', resolve, { once: true }); media.addEventListener('error', resolve, { once: true });
        })).then(() => {
            readyMedia.add(media); decoding.delete(media);
            media.closest('[data-viewer-slide]')?.classList.add('is-media-ready');
            if (lifecycle.active && media === mediaElement()) { syncPending(); requestLayout(); }
        });
        decoding.set(media, pending);
        return pending;
    };
    const prepareAround = () => {
        if (!open) return;
        [0, 1, -1].forEach((offset) => prepareMedia(mediaOf(slides[(activeIndex + offset + slides.length) % slides.length])));
        syncPending();
    };
    const realControl = (target) => target instanceof Element && Boolean(target.closest('button:not([data-viewer-advance]),video,a,input,textarea,select,label,[data-music-player],[data-comment-panel]'));
    const clearTimer = () => { lifecycle.clearTimeout(timer); timer = 0; autoplayToken += 1; };
    const clearIdleTimer = () => { lifecycle.clearTimeout(idleTimer); idleTimer = 0; };
    const announce = (message) => {
        if (lifecycle.active && status) status.textContent = message || 'Work ' + (activeIndex + 1) + ' of ' + slides.length + ': ' + (activeSlide()?.querySelector('h3')?.textContent.trim() || '');
    };
    const publish = () => {
        viewer.dataset.captionVisible = String(viewer.classList.contains('is-caption-visible'));
        viewer.dataset.controlsVisible = String(!viewer.classList.contains('is-idle'));
        viewer.dispatchEvent(new CustomEvent('apersite:viewerchange', {
            bubbles: true, detail: { open, fullscreen: isFullscreen(), controlsVisible: !viewer.classList.contains('is-idle') },
        }));
        // A fullscreen transition can remount music while comments still own focus.
        if (commentsOpen()) {
            setInert(Array.from(viewer.children).filter((child) => child !== panel),commentInert);
            commentInert.forEach((inert,element) => { element.inert = true; });
        }
    };
    const setInert = (elements, snapshot) => elements.forEach((element) => {
        if (!(element instanceof HTMLElement) || snapshot.has(element)) return;
        snapshot.set(element, element.inert);
        element.inert = true;
    });
    const restoreInert = (snapshot) => {
        snapshot.forEach((inert, element) => { element.inert = inert; });
        snapshot.clear();
    };
    const stopVideo = (video) => {
        if (!(video instanceof HTMLVideoElement)) return;
        video.pause();
        if (video.hasAttribute('src')) { video.removeAttribute('src'); video.load(); }
    };
    const stopAllVideos = () => viewer.querySelectorAll('[data-video]').forEach(stopVideo);
    const loadActiveVideo = () => {
        const video = activeSlide()?.querySelector('[data-video]');
        if (!(video instanceof HTMLVideoElement) || video.hasAttribute('src') || !video.dataset.src) return;
        video.src = video.dataset.src;
        video.load();
    };
    const syncAutoplayButton = () => {
        autoplayButton?.setAttribute('aria-pressed', String(userPaused));
        autoplayButton?.setAttribute('aria-label', userPaused ? 'Play slideshow' : 'Pause slideshow');
    };
    const viewerHistory = () => ({
        ...history.state, apersiteAlbumViewer: true, apersiteAlbumId: albumId,
        apersiteAlbumPage: albumPageKey, apersiteAlbumAsset: activeSlide()?.dataset.assetId || '',
        apersiteAlbumIndex: activeIndex, apersiteAlbumPaused: userPaused,
        apersiteAlbumTrigger: returnFocus?.dataset.assetId || activeSlide()?.dataset.assetId || '',
    });
    const saveViewerHistory = () => {
        if (open && ownsHistoryEntry && location.pathname + location.search === albumPageKey
            && history.state?.apersiteAlbumViewer === true) history.replaceState(viewerHistory(), '', location.href);
    };
    const indexFromHistory = (state) => {
        if (state?.apersiteAlbumViewer !== true || state.apersiteAlbumId !== albumId
            || state.apersiteAlbumPage !== albumPageKey) return -1;
        if (state.apersiteAlbumAsset) return slides.findIndex((slide) => slide.dataset.assetId === state.apersiteAlbumAsset);
        const index = state.apersiteAlbumIndex;
        return Number.isInteger(index) && index >= 0 && index < slides.length ? index : -1;
    };
    // R12 W3-13: at 3000ms wait at most 1500ms more for an undecoded next work.
    const autoAdvance = () => {
        timer = 0;
        const next = mediaOf(slides[(activeIndex + 1) % slides.length]);
        if (mediaReady(next)) { showSlide(activeIndex + 1, false); return; }
        const token = autoplayToken;
        const advance = () => {
            if (token !== autoplayToken || !open || !lifecycle.active) return;
            clearTimer(); showSlide(activeIndex + 1, false);
        };
        timer = lifecycle.timeout(advance, 1500);
        prepareMedia(next).then(advance);
    };
    const schedule = () => {
        clearTimer();
        if (!open || slides.length < 2 || userPaused || document.hidden || activeType() === 'video' || commentsOpen() || captionExpanded()) return;
        timer = lifecycle.timeout(autoAdvance, delay);
    };
    const setPaused = (paused) => { userPaused = paused; syncAutoplayButton(); schedule(); saveViewerHistory(); };
    // R12 W4: L3 band text is always light gray. The work under an inside band is
    // sampled; a mean sRGB luma >= 128 (0-255) selects the deep 88% band tier.
    const bandSamples = new WeakMap();
    const sampleBandTone = (media, caption) => {
        if (caption.dataset.mode !== 'inside' || !(media instanceof HTMLImageElement)) { delete caption.dataset.band; return; }
        if (!media.complete || !media.naturalWidth) return;
        const mr = media.getBoundingClientRect(), cr = caption.getBoundingClientRect();
        const top = Math.max(cr.top, mr.top), bottom = Math.min(cr.bottom, mr.bottom);
        const left = Math.max(cr.left, mr.left), right = Math.min(cr.right, mr.right);
        if (bottom - top < 1 || right - left < 1) { delete caption.dataset.band; return; }
        const key = [top - mr.top, bottom - top, left - mr.left, right - left, mr.width, mr.height].map(Math.round).join('|') + '|' + (media.currentSrc || media.src);
        const cached = bandSamples.get(media);
        let deep = cached?.key === key ? cached.deep : null;
        if (deep === null) {
            try {
                const canvas = document.createElement('canvas');
                canvas.width = 96; canvas.height = 32;
                const context = canvas.getContext('2d', { willReadFrequently: true });
                if (!context) throw new Error('Canvas unavailable');
                const sx = (left - mr.left) / mr.width * media.naturalWidth, sw = (right - left) / mr.width * media.naturalWidth;
                const sy = (top - mr.top) / mr.height * media.naturalHeight, sh = (bottom - top) / mr.height * media.naturalHeight;
                context.drawImage(media, sx, sy, Math.max(1, sw), Math.max(1, sh), 0, 0, canvas.width, canvas.height);
                const pixels = context.getImageData(0, 0, canvas.width, canvas.height).data;
                let sum = 0;
                for (let i = 0; i < pixels.length; i += 4) sum += .2126 * pixels[i] + .7152 * pixels[i + 1] + .0722 * pixels[i + 2];
                deep = sum / (pixels.length / 4) >= 128;
            } catch (error) {
                // Cross-origin media still displays; without pixels take the safer deep tier.
                deep = true;
            }
            bandSamples.set(media, { key, deep });
        }
        if (deep) caption.dataset.band = 'deep'; else delete caption.dataset.band;
    };
    const bandCopy = (caption) => caption?.querySelector('[data-viewer-copy]');
    let bandCaption = null;
    // Leaving L3 (or the work) returns the copy to its L2 state.
    const resetBand = (caption) => {
        if (!caption) return;
        delete caption.dataset.band; delete caption.dataset.mode;
        const copy = bandCopy(caption);
        if (copy && !caption.classList.contains('is-expanded')) { copy.scrollTop = 0; copy.removeAttribute('tabindex'); delete copy.dataset.scrollMore; }
    };
    // R12 W3-12: expand/collapse. Collapsing clears every inline value the expanded layout wrote.
    const setCaptionExpanded = (caption, expanded) => {
        const toggle = caption?.querySelector('[data-caption-toggle]'), copy = caption?.querySelector('[data-viewer-copy]');
        if (!caption || !toggle || !copy) return;
        caption.classList.toggle('is-expanded', expanded);
        toggle.setAttribute('aria-expanded', String(expanded));
        toggle.textContent = expanded ? '收起' : '展开';
        if (!expanded) {
            caption.style.removeProperty('margin-bottom'); caption.style.removeProperty('--aper-l2-expand-height');
            copy.removeAttribute('tabindex'); delete copy.dataset.scrollMore; copy.scrollTop = 0;
        }
    };
    const collapseCaptions = () => viewer.querySelectorAll('[data-viewer-caption].is-expanded').forEach((caption) => setCaptionExpanded(caption, false));
    const syncCopyScroll = (copy) => {
        const more = (copy.closest('.is-expanded') || isFullscreen()) && copy.scrollTop + copy.clientHeight < copy.scrollHeight - 2;
        if (more) copy.dataset.scrollMore = ''; else delete copy.dataset.scrollMore;
    };
    const boxScale = (element) => {
        // The L1 -> L2 arrival scales the media box for 240ms; widths must ignore it.
        try {
            const transform = getComputedStyle(element).transform;
            if (!transform || transform === 'none') return 1;
            const matrix = new DOMMatrixReadOnly(transform);
            return Math.hypot(matrix.a, matrix.b) || 1;
        } catch (error) { return 1; }
    };
    // R12 W3-11/12: L2 copy lines follow the free height between the copy top and
    // the bottom control band (the slide's padding band), less 24px for the toggle.
    // Centred slides grow both ways, so only half of a change moves the copy down.
    const layoutCopy = (slide, caption) => {
        const copy = caption.querySelector('[data-viewer-copy]'), toggle = caption.querySelector('[data-caption-toggle]');
        if (!copy) return;
        const slideRect = slide.getBoundingClientRect(), slideStyle = getComputedStyle(slide);
        const bandTop = slideRect.bottom - (parseFloat(slideStyle.paddingBottom) || 0);
        // A centred slide moves the copy top up by half of any copy growth.
        const lift = slideStyle.justifyContent === 'center' ? .5 : 0;
        const lineHeight = parseFloat(getComputedStyle(copy).lineHeight) || 22;
        // Inline values were just cleared, so the copy is at the 3-line fallback
        // (or unclamped while expanded); normalise its top to the 3-line state.
        const copyRect = copy.getBoundingClientRect(), current = copyRect.height, full = copy.scrollHeight;
        const baseTop = copyRect.top + lift * (current - Math.min(full, 3 * lineHeight));
        const lines = Math.max(3, Math.min(12, Math.floor((bandTop - baseTop - 24 + .5) / lineHeight)));
        caption.style.setProperty('--aper-l2-lines', String(lines));
        const clamped = Math.min(full, lines * lineHeight);
        const truncated = full > lines * lineHeight + 1;
        let expanded = caption.classList.contains('is-expanded');
        if (expanded && !truncated) { setCaptionExpanded(caption, false); expanded = false; }
        if (toggle) toggle.hidden = !truncated;
        if (!expanded) return;
        const copyTop = baseTop - lift * (clamped - Math.min(full, 3 * lineHeight));
        const height = Math.max(clamped, Math.min(full, bandTop - 24 - copyTop));
        caption.style.setProperty('--aper-l2-expand-height', height + 'px');
        caption.style.marginBottom = -(height - clamped) + 'px';
        if (full > height + 1) copy.tabIndex = 0; else copy.removeAttribute('tabindex');
        syncCopyScroll(copy);
    };
    const syncCaptionGeometry = () => {
        layoutFrame = 0;
        if (!open) return;
        const slide = activeSlide(), media = mediaElement();
        const box = slide?.querySelector('.album-viewer__media'), caption = slide?.querySelector('[data-viewer-caption]');
        if (!media || !box || !caption) return;
        const viewport = viewer.getBoundingClientRect();
        if (isFullscreen()) {
            const video = media instanceof HTMLVideoElement;
            const iw = video ? (media.videoWidth || Number(media.getAttribute('width')) || 16) : media.naturalWidth;
            const ih = video ? (media.videoHeight || Number(media.getAttribute('height')) || 9) : media.naturalHeight;
            if (!iw || !ih) return;
            const vw = viewer.clientWidth, vh = viewer.clientHeight;
            const phone = window.matchMedia('(max-width:700px)').matches, phonePortrait = phone && vh > vw, portrait = ih > iw;
            const preferredCaptionHeight = phone ? (portrait ? 202 : 117) : (portrait ? 281 : 162);
            // Video keeps its accepted reservation so the band never covers its controls.
            const capHeight = Math.min(preferredCaptionHeight, Math.max(72,vh * .48));
            // Low resolution files stay native-sized; regular files have a bounded 2x ceiling.
            const scaleLimit = video ? Infinity : (Math.max(iw,ih) < 1200 ? 1 : 2);
            const availableHeight = video ? Math.max(1,vh - capHeight - 32) : vh;
            const requested = Math.min(vw / iw, availableHeight / ih), scale = Math.min(requested,scaleLimit);
            const width = iw * scale, height = ih * scale, topSpace = vh * .21;
            const left = (vw - width) / 2;
            // R12 W4 band: measure its natural (uncapped) height at the work's width.
            if (caption !== bandCaption) { resetBand(bandCaption); bandCaption = caption; const fresh = bandCopy(caption); if (fresh) fresh.scrollTop = 0; }
            caption.style.removeProperty('top'); caption.style.removeProperty('left'); caption.style.removeProperty('width');
            caption.style.removeProperty('right'); caption.style.removeProperty('bottom');
            caption.style.setProperty('--cap-width',width+'px');
            caption.style.setProperty('--cap-max','none');
            caption.style.removeProperty('--cap-reserve');
            const natural = caption.getBoundingClientRect().height;
            // Phone portrait: a long caption goes below the work as soon as the band's
            // label plus two copy lines fit there; the rest scrolls inside the band.
            const naturalCopy = bandCopy(caption), copyHeight = naturalCopy ? naturalCopy.getBoundingClientRect().height : 0;
            const copyLine = naturalCopy ? (parseFloat(getComputedStyle(naturalCopy).lineHeight) || 28) : 0;
            const needed = phonePortrait ? natural - copyHeight + Math.min(copyHeight, 2 * copyLine) : natural;
            caption.style.removeProperty('--cap-max');
            // The fullscreen music player sits on the bottom edge. When it crosses the
            // band's text column the text must stay clear of it (it only fades on idle).
            const viewport0 = viewer.getBoundingClientRect(), capStyle = getComputedStyle(caption);
            const padLeft = parseFloat(capStyle.paddingLeft) || 0, textLeft = left + padLeft;
            const textRight = textLeft + width - padLeft - (parseFloat(capStyle.paddingRight) || 0);
            const player = viewer.querySelector('[data-music-player]')?.getBoundingClientRect();
            const playerTop = player && player.width && player.left - viewport0.left < textRight && player.right - viewport0.left > textLeft ? player.top - viewport0.top : Infinity;
            // Below only when the black area under the work holds the band (with the
            // 16px edge the below cap keeps) and is at least 96px tall. Elsewhere that is
            // the whole band; on phone portrait, its label and two lines (see needed).
            const freeBelow = (imageTop) => Math.min(vh - imageTop - height, playerTop - 8 + 16 - imageTop - height);
            const fits = (imageTop) => { const space = vh - imageTop - height; return space >= 96 && freeBelow(imageTop) - 16 >= needed; };
            let below = video, top = video ? Math.max(0,(vh-height-capHeight)/2) : (vh-height)/2;
            if (!video) {
                // Phone portrait keeps the accepted raised landscape stage when it is used.
                if (phonePortrait && !portrait && fits(topSpace)) { below = true; top = topSpace; }
                else if (fits(top)) below = true;
                else if (phonePortrait) {
                    // Owner 2026-11-16: on phone portrait the caption belongs under the
                    // work. Raise the work (never above 24px) until the band fits below.
                    // Aim for five readable lines; fits() still accepts two.
                    const comfort = natural - copyHeight + Math.min(copyHeight, 5 * copyLine);
                    const raised = Math.max(24, Math.min(top, Math.min(vh, playerTop + 8) - height - 16 - comfort));
                    if (fits(raised)) { below = true; top = raised; }
                }
            }
            Object.assign(box.style,{ width:width+'px', height:height+'px', left:left+'px', top:top+'px' });
            Object.assign(media.style,{ width:width+'px', height:height+'px', maxWidth:'100vw', maxHeight:'100dvh' });
            caption.dataset.mode = below ? 'below' : 'inside';
            const imageBottom = top + height;
            caption.style.setProperty('--cap-left',left+'px');
            caption.style.setProperty('--cap-bottom',(vh - imageBottom)+'px');
            caption.style.setProperty('--cap-top',imageBottom+'px');
            caption.style.setProperty('--cap-img-h',height+'px');
            caption.style.setProperty('--cap-space',Math.max(0,freeBelow(top))+'px');
            // Inside: lift the text above a player that overlaps the work's bottom edge.
            if (!below && playerTop < imageBottom + 8) caption.style.setProperty('--cap-reserve',Math.max(0,imageBottom - playerTop + 8)+'px');
            sampleBandTone(media, caption);
            const copy = bandCopy(caption);
            if (copy) {
                // The copy scrolls inside the band; a scrollable copy joins the tab order.
                if (copy.scrollHeight > copy.clientHeight + 1) copy.tabIndex = 0; else copy.removeAttribute('tabindex');
                syncCopyScroll(copy);
            }
            const limited = requested > scaleLimit + .001;
            if (resolutionNote) {
                resolutionNote.hidden = !limited;
                resolutionNote.textContent = limited ? '原图 '+iw+'×'+ih+' · 已限制放大' : '';
            }
            viewer.dataset.resolutionLimited = String(limited);
        } else {
            if (bandCaption) { resetBand(bandCaption); bandCaption = null; }
            box.removeAttribute('style'); media.removeAttribute('style'); caption.removeAttribute('style');
            delete caption.dataset.mode; delete caption.dataset.band;
            if (resolutionNote) resolutionNote.hidden = true;
            caption.style.width = (media.getBoundingClientRect().width / boxScale(box))+'px';
            layoutCopy(slide, caption);
        }
        const rect = media.getBoundingClientRect();
        viewer.style.setProperty('--aper-active-media-actions-top',(rect.top+8)+'px');
        viewer.style.setProperty('--aper-active-media-actions-right',(rect.right-8)+'px');
        viewer.style.setProperty('--aper-active-media-center',(rect.top-viewport.top+rect.height/2)+'px');
    };
    const requestLayout = () => { if (!layoutFrame) layoutFrame = lifecycle.frame(syncCaptionGeometry); };
    const layoutNow = () => { lifecycle.cancelFrame(layoutFrame); layoutFrame = 0; syncCaptionGeometry(); };
    const showSlide = (index, shouldAnnounce = true) => {
        if (commentsOpen()) return;
        stopAllVideos(); collapseCaptions();
        activeIndex = (index + slides.length) % slides.length;
        slides.forEach((slide, slideIndex) => {
            const active = slideIndex === activeIndex;
            slide.classList.toggle('is-active',active); slide.setAttribute('aria-hidden',String(!active)); slide.inert = !active;
        });
        viewer.querySelector('[data-viewer-current]')?.replaceChildren(String(activeIndex+1).padStart(2,'0'));
        if (open) loadActiveVideo();
        prepareAround();
        viewer.classList.toggle('is-video-active',activeType() === 'video');
        const media = mediaElement(), source = media instanceof HTMLVideoElement ? media.poster : media?.currentSrc || media?.src;
        if (backdrop) backdrop.style.backgroundImage = source ? 'url('+JSON.stringify(source)+')' : 'none';
        if (shouldAnnounce) announce();
        viewer.dispatchEvent(new CustomEvent('apersite:slidechange',{ detail:{ assetId:activeSlide().dataset.assetId || '', mediaType:activeType() } }));
        saveViewerHistory();
        requestLayout(); schedule();
    };
    const startIdleTimer = (remaining = idleDelay) => {
        clearIdleTimer();
        if (!open || commentsOpen()) return;
        idleDeadline = performance.now()+remaining;
        idleTimer = lifecycle.timeout(() => { viewer.classList.add('is-idle'); publish(); requestLayout(); },Math.max(0,remaining));
    };
    const showUi = () => {
        if (!open || commentsOpen()) return;
        viewer.classList.remove('is-idle'); publish(); requestLayout(); startIdleTimer();
    };
    const toggleCaption = () => {
        if (!isFullscreen() || commentsOpen()) return;
        viewer.classList.toggle('is-caption-visible'); publish(); requestLayout();
    };
    const setFullscreen = (enabled) => {
        const changed = enabled !== isFullscreen();
        viewer.classList.toggle('is-fullscreen',enabled);
        fullscreenButton?.setAttribute('aria-label',enabled ? 'Exit fullscreen' : 'Enter fullscreen');
        if (enabled) collapseCaptions();
        // R12 W4: entering L3 shows the band first; the pointer rules take over after.
        if (changed && enabled) { setPaused(true); viewer.classList.add('is-caption-visible'); }
        if (!enabled) viewer.classList.remove('is-caption-visible');
        lastPointer = null; showUi(); requestLayout(); publish();
    };
    const exitFullscreen = async () => {
        if (document.fullscreenElement === viewer) {
            try { await document.exitFullscreen(); } catch (error) { announce('Fullscreen could not be closed.'); return; }
        }
        if (lifecycle.active) setFullscreen(false);
    };
    const toggleFullscreen = async () => {
        if (commentsOpen()) return;
        if (isFullscreen()) { await exitFullscreen(); return; }
        // CSS fullscreen is the equivalent fallback for browsers without element Fullscreen.
        if (viewer.requestFullscreen) {
            try { await viewer.requestFullscreen(); } catch (error) { /* Keep this viewer in the browser viewport. */ }
        }
        if (!lifecycle.active) {
            if (document.fullscreenElement === viewer) document.exitFullscreen().catch(() => undefined);
            return;
        }
        setFullscreen(true);
    };
    const focusableElements = (scope = viewer) => Array.from(scope.querySelectorAll('button:not([disabled]),video[controls],a[href],input:not([type="hidden"]),textarea,select,[tabindex]:not([tabindex="-1"])'))
        .filter((element) => !element.matches(':disabled') && !element.closest('[inert],[aria-hidden="true"]')
            && element.getClientRects().length && getComputedStyle(element).display !== 'none'
            && getComputedStyle(element).visibility === 'visible');
    const closeViewer = () => {
        if (!open) return;
        clearTimer(); clearIdleTimer(); stopAllVideos(); collapseCaptions();
        if (panel && !panel.hidden) panel.querySelector('[data-comment-close]')?.click();
        restoreInert(commentInert); commentSnapshot = null;
        open = false; ownsHistoryEntry = false;
        viewer.hidden = true; viewer.setAttribute('aria-hidden','true');
        viewer.classList.remove('is-idle','is-caption-visible','is-fullscreen','is-video-active','is-media-pending');
        fullscreenButton?.setAttribute('aria-label', 'Enter fullscreen');
        document.body.classList.remove('album-viewer-open');
        restoreInert(backgroundInert); publish();
        if (document.fullscreenElement === viewer) document.exitFullscreen().catch(() => undefined);
        returnFocus?.focus();
    };
    const requestClose = () => {
        if (!open || commentsOpen()) return;
        if (isFullscreen()) { exitFullscreen(); return; }
        if (ownsHistoryEntry && history.state?.apersiteAlbumViewer === true) history.back(); else closeViewer();
    };
    const openViewer = (index,trigger,restoreHistory = false) => {
        if (!lifecycle.active || open || index < 0 || index >= slides.length) return;
        returnFocus = restoreHistory
            ? cards.find((card) => card.dataset.assetId === history.state?.apersiteAlbumTrigger) || cards[index]
            : trigger instanceof HTMLElement ? trigger : cards[index];
        if (restoreHistory && typeof history.state?.apersiteAlbumPaused === 'boolean') {
            userPaused = reducedMotion.matches || history.state.apersiteAlbumPaused;
            syncAutoplayButton();
        }
        open = true; viewer.hidden = false; viewer.setAttribute('aria-hidden','false');
        document.body.classList.add('album-viewer-open');
        setInert(Array.from(page.children).filter((child) => child !== viewer),backgroundInert);
        let branch = page;
        while (branch.parentElement && branch.parentElement !== document.documentElement) {
            setInert(Array.from(branch.parentElement.children).filter((child) => child !== branch && !child.matches('script,style,link')),backgroundInert);
            branch = branch.parentElement;
        }
        showSlide(index,false);
        if (!restoreHistory) history.pushState(viewerHistory(), '', location.href);
        ownsHistoryEntry = true;
        closeButton?.focus(); announce(); showUi(); schedule(); publish();
    };
    cards.forEach((card,index) => card.addEventListener('click',() => openViewer(index,card)));
    closeButton?.addEventListener('click',requestClose);
    previousButton?.addEventListener('click',() => showSlide(activeIndex-1));
    nextButton?.addEventListener('click',() => showSlide(activeIndex+1));
    autoplayButton?.addEventListener('click',() => setPaused(!userPaused));
    fullscreenButton?.addEventListener('click',toggleFullscreen);
    viewer.querySelectorAll('[data-caption-toggle]').forEach((toggle) => toggle.addEventListener('click',() => {
        const caption = toggle.closest('[data-viewer-caption]');
        if (!open || isFullscreen() || caption !== activeCaption()) return;
        setCaptionExpanded(caption, !caption.classList.contains('is-expanded'));
        layoutNow(); schedule();
    }));
    viewer.querySelectorAll('[data-viewer-copy]').forEach((copy) => copy.addEventListener('scroll',() => syncCopyScroll(copy),{ passive:true }));
    // The arrival scale ends after the first layout; re-measure the settled box.
    viewer.addEventListener('animationend',(event) => { if (event.target instanceof Element && event.target.matches('.album-viewer__media')) requestLayout(); });
    // Under reduced motion every property gets a .01ms transition (global reset), so the
    // L3 <-> L2 size change of the work settles one tick late; re-measure once it has.
    viewer.addEventListener('transitionend',(event) => { if (event.target instanceof Element && event.target.matches('.album-viewer__media img,.album-viewer__media video') && /width|height/.test(event.propertyName)) requestLayout(); });
    viewer.addEventListener('apersite:commentpanelopen',() => {
        lifecycle.frame(updateScrollHint);
        if (commentSnapshot) return;
        const video = mediaElement();
        commentSnapshot = { controlsHidden:viewer.classList.contains('is-idle'), captionVisible:viewer.classList.contains('is-caption-visible'), idleRemaining:Math.max(0,idleDeadline-performance.now()), videoPlaying:video instanceof HTMLVideoElement && !video.paused };
        clearTimer(); clearIdleTimer();
        if (video instanceof HTMLVideoElement) video.pause();
        setInert(Array.from(viewer.children).filter((child) => child !== panel),commentInert);
    });
    if (panel) lifecycle.mutation(() => {
        if (!panel.hidden || !commentSnapshot) return;
        const saved = commentSnapshot;
        commentSnapshot = null; restoreInert(commentInert);
        viewer.classList.toggle('is-idle',saved.controlsHidden); viewer.classList.toggle('is-caption-visible',saved.captionVisible);
        if (!saved.controlsHidden) startIdleTimer(saved.idleRemaining);
        const video = mediaElement();
        if (saved.videoPlaying && video instanceof HTMLVideoElement && open) video.play().catch(() => announce('Use the video play control to resume.'));
        restoringCommentFocus = true;
        activeSlide()?.querySelector('[data-comments-open]')?.focus({ preventScroll:true });
        restoringCommentFocus = false;
        publish(); requestLayout(); schedule();
    }).observe(panel,{ attributes:true,attributeFilter:['hidden'] });
    const hiddenControlZone = (x,y) => {
        const r = viewer.getBoundingClientRect(), px = x-r.left, py = y-r.top, edge = 84;
        if ((px<edge || px>r.width-edge) && (py<edge || py>r.height-edge)) return true;
        return Array.from(viewer.querySelectorAll('[data-viewer-chrome],.album-viewer__actions,[data-comments-open],[data-music-player]')).some((control) => {
            if (control.closest('[data-viewer-slide][aria-hidden="true"]')) return false;
            const box = control.getBoundingClientRect();
            return box.width && box.height && x>=box.left-16 && x<=box.right+16 && y>=box.top-16 && y<=box.bottom+16;
        });
    };
    viewer.addEventListener('pointerdown',(event) => {
        if (!open || commentsOpen() || event.pointerType !== 'touch' || !event.isPrimary) return;
        gesture = { x:event.clientX,y:event.clientY,id:event.pointerId,control:realControl(event.target),
            band:isFullscreen() && event.target instanceof Element && Boolean(event.target.closest('.album-viewer__caption')) };
    },{ passive:true });
    viewer.addEventListener('pointerup',(event) => {
        if (!gesture || event.pointerId !== gesture.id || commentsOpen()) return;
        const start = gesture; gesture = null;
        const dx = event.clientX-start.x, dy = event.clientY-start.y, distance = Math.hypot(dx,dy);
        if (start.control) { if (distance>8) suppressClickUntil=performance.now()+500; return; }
        suppressClickUntil = performance.now()+500;
        // Touch: a swipe turns the page; a tap anywhere is the touch equivalent of moving
        // the mouse and brings the controls back. L3 band: the copy pans vertically on
        // its own, so only a horizontal swipe pages and a tap never hides it.
        if (start.band) {
            if (distance>=40 && Math.abs(dx)>Math.abs(dy)) showSlide(activeIndex+(dx<0?1:-1));
            else if (distance<=8) showUi();
            return;
        }
        if (distance>=40) {
            if (isFullscreen() || Math.abs(dx)>Math.abs(dy)) showSlide(activeIndex+((Math.abs(dx)>=Math.abs(dy)?dx:dy)<0?1:-1));
            return;
        }
        if (distance>8) return;
        if (viewer.classList.contains('is-idle')) {
            if (isFullscreen()) { viewer.classList.add('is-caption-visible'); publish(); requestLayout(); }
            showUi(); return;
        }
        if (isFullscreen()) toggleCaption();
        showUi();
    },{ passive:true });
    viewer.addEventListener('pointercancel',() => { gesture = null; });
    viewer.addEventListener('click',(event) => {
        if (performance.now()<suppressClickUntil) { event.preventDefault(); event.stopImmediatePropagation(); }
    },true);
    viewer.addEventListener('click',(event) => {
        if (!open || commentsOpen() || realControl(event.target)) return;
        if (!(event.target instanceof Element) || !event.target.closest('.album-viewer__media,.album-viewer__caption') || event.pointerType==='touch') return;
        if (event.target.closest('.album-viewer__caption.is-expanded')) return;
        // L3 band: a click pages like a click on the work, unless it ends a text selection.
        if (isFullscreen() && event.target.closest('.album-viewer__caption') && !(window.getSelection()?.isCollapsed ?? true)) return;
        const rect = mediaElement()?.getBoundingClientRect();
        if (rect) showSlide(activeIndex+(isFullscreen() && event.clientX<rect.left+rect.width/2?-1:1));
    });
    viewer.addEventListener('pointermove',(event) => {
        if (event.pointerType==='touch' || commentsOpen()) return;
        if (lastPointer && Math.hypot(event.clientX-lastPointer.x,event.clientY-lastPointer.y)<=3) return;
        lastPointer = { x:event.clientX,y:event.clientY };
        if (isFullscreen()) {
            // Lower half, or on the band itself (a tall inside band can reach the upper half).
            const onBand = event.target instanceof Element && Boolean(event.target.closest('.album-viewer__slide.is-active .album-viewer__caption'));
            viewer.classList.toggle('is-caption-visible',onBand || event.clientY>=viewer.getBoundingClientRect().top+viewer.clientHeight/2);
        }
        showUi();
    },{ passive:true });
    viewer.addEventListener('mouseleave',() => {
        if (!open || !isFullscreen() || commentsOpen()) return;
        lastPointer = null;
        viewer.classList.remove('is-caption-visible'); publish();
    });
    // L3 band: the wheel over the band scrolls its copy and never reaches the page.
    viewer.addEventListener('wheel',(event) => {
        if (!open || !isFullscreen() || commentsOpen() || !(event.target instanceof Element)) return;
        const caption = event.target.closest('.album-viewer__slide.is-active .album-viewer__caption');
        if (!caption) return;
        event.preventDefault();
        const copy = bandCopy(caption);
        if (!copy) return;
        const unit = event.deltaMode === 1 ? (parseFloat(getComputedStyle(copy).lineHeight) || 24) : event.deltaMode === 2 ? copy.clientHeight : 1;
        copy.scrollTop += event.deltaY * unit;
    },{ passive:false });
    viewer.addEventListener('focusin',(event) => {
        if (event.target instanceof Element && event.target.matches(':focus-visible') && !commentsOpen() && !restoringCommentFocus) showUi();
    });
    lifecycle.on(document, 'keydown',(event) => {
        if (!open || event.defaultPrevented) return;
        if (event.key==='Tab') {
            if (!commentsOpen()) showUi();
            const focusable = focusableElements(commentsOpen()?panel:viewer), first=focusable[0],last=focusable[focusable.length-1];
            if (!first) { event.preventDefault(); return; }
            if (event.shiftKey && (document.activeElement===first || !focusable.includes(document.activeElement))) { event.preventDefault(); last.focus(); }
            else if (!event.shiftKey && (document.activeElement===last || !focusable.includes(document.activeElement))) { event.preventDefault(); first.focus(); }
            return;
        }
        if (commentsOpen()) return;
        if (event.key==='Escape') { event.preventDefault(); requestClose(); return; }
        if (event.target instanceof Element && event.target.closest('video,input,textarea,select,[data-music-player]')) return;
        if (event.key===' ' && event.target instanceof Element && event.target.closest('button,a')) return;
        // L3 band: ↑/↓/PageUp/PageDown only scroll the copy, never page; ←/→ still page.
        if (isFullscreen() && ['ArrowUp','ArrowDown','PageUp','PageDown'].includes(event.key)) {
            event.preventDefault();
            const caption = activeCaption(), copy = bandCopy(caption);
            const shown = viewer.classList.contains('is-caption-visible') || Boolean(caption?.matches(':focus-within'));
            if (shown && copy && copy.scrollHeight > copy.clientHeight + 1) {
                const line = parseFloat(getComputedStyle(copy).lineHeight) || 24;
                const step = event.key.startsWith('Page') ? Math.max(line, copy.clientHeight - line) : line;
                copy.scrollTop += (event.key==='ArrowUp' || event.key==='PageUp' ? -1 : 1) * step;
            }
            return;
        }
        if (event.key==='ArrowLeft' || event.key==='ArrowRight') { event.preventDefault(); showSlide(activeIndex+(event.key==='ArrowLeft'?-1:1)); }
        else if (event.key===' ') { event.preventDefault(); showUi(); setPaused(!userPaused); }
        else if (event.key.toLowerCase()==='c' && isFullscreen()) { event.preventDefault(); toggleCaption(); }
    });
    lifecycle.on(document, 'fullscreenchange',() => {
        if (document.fullscreenElement===viewer) setFullscreen(true); else if (isFullscreen()) setFullscreen(false);
    });
    lifecycle.on(window, 'popstate',(event) => {
        // The document router owns other path/search entries. This component
        // restores same-page viewer entries without adding another history item.
        if (location.pathname + location.search !== albumPageKey) return;
        const index = indexFromHistory(event.state);
        if (index < 0) { if (open) closeViewer(); return; }
        if (!open) openViewer(index, cards[index], true);
        else if (activeIndex !== index) showSlide(index, false);
    });
    viewer.querySelectorAll('[data-video]').forEach((video) => {
        video.addEventListener('play',clearTimer); video.addEventListener('ended',() => stopVideo(video));
        video.addEventListener('error',() => { if (video===mediaElement()) announce('This video cannot be played in the current browser.'); });
    });
    viewer.querySelectorAll('.album-viewer__media img,.album-viewer__media video').forEach((media) => {
        media.addEventListener(media instanceof HTMLVideoElement?'loadedmetadata':'load',requestLayout);
        media.addEventListener('error',requestLayout);
    });
    lifecycle.on(window, 'resize',requestLayout);
    if ('ResizeObserver' in window) lifecycle.resize(() => { if (isFullscreen()) requestLayout(); }).observe(viewer);
    lifecycle.on(window, 'resize',() => lifecycle.frame(updateScrollHint));
    panelBody?.addEventListener('scroll',updateScrollHint,{ passive:true });
    if (panelBody) {
        lifecycle.resize(updateScrollHint).observe(panelBody);
        lifecycle.mutation(updateScrollHint).observe(panelBody,{ childList:true,subtree:true,characterData:true,attributes:true,attributeFilter:['hidden','class','style'] });
    }
    if (panel) lifecycle.mutation(updateScrollHint).observe(panel,{ attributes:true,attributeFilter:['hidden','class'] });
    lifecycle.on(window.visualViewport, 'resize',requestLayout);
    lifecycle.on(document, 'visibilitychange',schedule);
    lifecycle.on(reducedMotion, 'change',(event) => setPaused(event.matches));
    document.fonts?.ready.then(() => { if (lifecycle.active) requestLayout(); });
    lifecycle.cleanup(() => {
        clearTimer(); clearIdleTimer(); stopAllVideos();
        lifecycle.cancelFrame(layoutFrame); layoutFrame = 0;
        if (panel) { panel.hidden = true; panel.setAttribute('aria-hidden', 'true'); }
        restoreInert(commentInert); restoreInert(backgroundInert);
        commentSnapshot = null; returnFocus = null; gesture = null; lastPointer = null;
        open = false; ownsHistoryEntry = false;
        viewer.hidden = true; viewer.setAttribute('aria-hidden', 'true');
        viewer.classList.remove('is-idle', 'is-caption-visible', 'is-fullscreen', 'is-video-active', 'is-media-pending');
        document.body.classList.remove('album-viewer-open');
        publish();
        if (document.fullscreenElement === viewer) document.exitFullscreen().catch(() => undefined);
    });
    syncAutoplayButton(); showSlide(0,false);
    const hashAssetId = window.location.hash.startsWith('#asset-')?window.location.hash.slice(7):'';
    const hashIndex = cards.findIndex((card) => card.dataset.assetId===hashAssetId);
    const historyIndex = indexFromHistory(history.state);
    if (historyIndex >= 0) lifecycle.timeout(() => openViewer(historyIndex, cards[historyIndex], true), 0);
    else if (hashIndex>=0) lifecycle.timeout(() => openViewer(hashIndex,cards[hashIndex]),0);
});
