window.aperPage.register('comments', (lifecycle) => {
    'use strict';

    const config = window.apersiteComments || {};
    if (!config.restRoot) {
        return;
    }

    const aggregatePage = document.querySelector('[data-comments-page]');
    const panel = document.querySelector('[data-comment-panel]');
    const endpointForAsset = (assetId) => `${config.restRoot}media/${encodeURIComponent(assetId)}/comments`;
    const aggregateEndpoint = `${config.restRoot}comments`;
    const pendingReads = new WeakMap();

    const text = (value) => (typeof value === 'string' ? value : '');
    const formatDate = (value) => {
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? text(value) : new Intl.DateTimeFormat(document.documentElement.lang || 'zh-CN', {
            dateStyle: 'medium',
            timeStyle: 'short',
        }).format(date);
    };

    const formStarted = (form) => {
        const input = form.querySelector('[name="form_started_at"]');
        if (input) {
            input.value = String(Date.now() / 1000);
        }
    };

    const setStatus = (scope, message, error = false) => {
        if (!lifecycle.active) return;
        const status = scope.querySelector('[data-comment-status]');
        if (status) {
            status.textContent = message;
            status.classList.toggle('is-error', error);
        }
    };

    const clearReply = (form) => {
        const input = form.querySelector('[name="reply_to_comment_id"]');
        const label = form.querySelector('[data-comment-reply]');
        if (input) input.value = '';
        if (label) {
            label.textContent = '';
            label.hidden = true;
        }
    };

    const setReply = (form, item) => {
        const input = form.querySelector('[name="reply_to_comment_id"]');
        const label = form.querySelector('[data-comment-reply]');
        if (!input || !label) return;
        input.value = String(item.comment_id);
        label.replaceChildren(document.createTextNode(`Replying to ${text(item.name)} · `));
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.textContent = 'Cancel';
        cancel.addEventListener('click', () => clearReply(form));
        label.append(cancel);
        label.hidden = false;
        form.querySelector('textarea')?.focus();
    };

    const renderComments = (list, comments, form) => {
        list.replaceChildren();
        if (!Array.isArray(comments) || comments.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'comment-list__empty';
            empty.textContent = '还没有留言。';
            list.append(empty);
            return;
        }

        comments.forEach((item) => {
            const row = document.createElement('li');
            row.className = 'comment-item';
            row.dataset.commentId = String(item.comment_id);
            if (item.reply_to_comment_id) row.classList.add('is-reply');

            const meta = document.createElement('p');
            meta.className = 'comment-item__meta';
            const author = document.createElement('strong');
            author.textContent = text(item.name);
            const date = document.createElement('time');
            date.dateTime = text(item.created_at);
            date.textContent = formatDate(item.created_at);
            meta.append(author, document.createTextNode(' · '), date);

            const body = document.createElement('p');
            body.className = 'comment-item__body';
            body.textContent = text(item.comment);
            row.append(meta, body);

            if (item.scope === 'media' && item.image_title) {
                const media = document.createElement('p');
                media.className = 'comment-item__media';
                media.append(document.createTextNode('图片：'));
                if (item.image_jump_link) {
                    const link = document.createElement('a');
                    link.href = item.image_jump_link;
                    link.textContent = text(item.image_title);
                    media.append(link);
                } else {
                    media.append(document.createTextNode(text(item.image_title)));
                }
                row.append(media);
            }

            if (form) {
                const reply = document.createElement('button');
                reply.type = 'button';
                reply.className = 'comment-item__reply';
                reply.textContent = '引用回复';
                reply.addEventListener('click', () => setReply(form, item));
                row.append(reply);
            }
            list.append(row);
        });
    };

    const fetchComments = async (endpoint, scope) => {
        if (!lifecycle.active) return;
        const request = {};
        pendingReads.set(scope, request);
        setStatus(scope, 'Loading comments…');
        try {
            const url = new URL(endpoint, window.location.href);
            url.searchParams.set('per_page', '100');
            const response = await fetch(url, { credentials: 'same-origin', signal: lifecycle.signal });
            const payload = await response.json();
            if (!lifecycle.active || pendingReads.get(scope) !== request) return;
            if (!response.ok) {
                throw new Error(payload.message || 'Unable to load comments.');
            }
            const form = scope.querySelector('[data-comment-form]');
            const list = scope.querySelector('[data-comment-list]');
            if (list) renderComments(list, payload.comments, form);
            setStatus(scope, '');
        } catch (error) {
            if (!lifecycle.active || pendingReads.get(scope) !== request || error?.name === 'AbortError') return;
            setStatus(scope, error instanceof Error ? error.message : 'Unable to load comments.', true);
        }
    };

    const bindForm = (form, endpointProvider, scope) => {
        formStarted(form);
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (!lifecycle.active) return;
            const button = form.querySelector('[type="submit"]');
            const data = new FormData(form);
            const payload = Object.fromEntries(data.entries());
            payload.reply_to_comment_id = payload.reply_to_comment_id ? Number.parseInt(payload.reply_to_comment_id, 10) : 0;
            payload.form_started_at = Number.parseFloat(payload.form_started_at);
            button?.setAttribute('disabled', 'disabled');
            setStatus(scope, 'Saving…');
            try {
                const response = await fetch(endpointProvider(), {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                });
                const result = await response.json();
                // A submitted POST is neither aborted nor replayed on navigation.
                // Its server result may complete, but an old page must stay detached.
                if (!lifecycle.active) return;
                if (!response.ok) {
                    throw new Error(result.message || 'Unable to save the comment.');
                }
                const savedName = form.querySelector('[name="name"]')?.value || '';
                form.reset();
                const name = form.querySelector('[name="name"]');
                if (name) name.value = savedName;
                clearReply(form);
                formStarted(form);
                setStatus(scope, result.status === 'visible' ? '已保存。' : '已保存，等待审核。');
                if (result.status === 'visible') await fetchComments(endpointProvider(), scope);
            } catch (error) {
                if (!lifecycle.active) return;
                setStatus(scope, error instanceof Error ? error.message : 'Unable to save the comment.', true);
            } finally {
                if (lifecycle.active) button?.removeAttribute('disabled');
            }
        });
    };

    if (aggregatePage) {
        const form = aggregatePage.querySelector('[data-comment-form]');
        if (form) bindForm(form, () => aggregateEndpoint, aggregatePage);
        fetchComments(aggregateEndpoint, aggregatePage);
    }

    if (panel) {
        const form = panel.querySelector('[data-comment-form]');
        let activeAssetId = '';
        let drag = null;
        let returnFocus = null;

        const closePanel = (restoreFocus = true) => {
            pendingReads.delete(panel);
            panel.hidden = true;
            panel.setAttribute('aria-hidden', 'true');
            panel.classList.remove('is-collapsed');
            activeAssetId = '';
            clearReply(form);
            if (restoreFocus && returnFocus instanceof HTMLElement && returnFocus.getClientRects().length > 0) {
                returnFocus.focus();
            }
            returnFocus = null;
        };
        const openPanel = (button) => {
            activeAssetId = button.dataset.assetId || '';
            if (!activeAssetId) return;
            returnFocus = button;
            const title = panel.querySelector('[data-comment-panel-title]');
            if (title) title.textContent = button.dataset.imageTitle || '说两句';
            panel.hidden = false;
            panel.setAttribute('aria-hidden', 'false');
            panel.classList.remove('is-collapsed');
            formStarted(form);
            fetchComments(endpointForAsset(activeAssetId), panel);
            panel.querySelector('[data-comment-close]')?.focus();
            panel.closest('[data-album-viewer]')?.dispatchEvent(new CustomEvent('apersite:commentpanelopen'));
        };

        document.querySelectorAll('[data-comments-open]').forEach((button) => {
            button.addEventListener('click', (event) => {
                event.stopPropagation();
                openPanel(button);
            });
        });
        ['pointerdown', 'pointermove', 'pointerup'].forEach((type) => {
            panel.addEventListener(type, (event) => event.stopPropagation());
        });
        panel.querySelector('[data-comment-close]')?.addEventListener('click', closePanel);
        panel.querySelector('[data-comment-collapse]')?.addEventListener('click', (event) => {
            const collapsed = panel.classList.toggle('is-collapsed');
            event.currentTarget.setAttribute('aria-expanded', String(!collapsed));
            event.currentTarget.textContent = collapsed ? '+' : '−';
        });
        if (form) bindForm(form, () => endpointForAsset(activeAssetId), panel);

        const handle = panel.querySelector('[data-comment-drag-handle]');
        handle?.addEventListener('pointerdown', (event) => {
            event.stopPropagation();
            if (window.matchMedia('(max-width: 768px)').matches || event.target.closest('button')) return;
            const box = panel.getBoundingClientRect();
            drag = { x: event.clientX - box.left, y: event.clientY - box.top, pointerId: event.pointerId };
            handle.setPointerCapture(event.pointerId);
        });
        handle?.addEventListener('pointermove', (event) => {
            event.stopPropagation();
            if (!drag) return;
            const left = Math.max(0, Math.min(window.innerWidth - panel.offsetWidth, event.clientX - drag.x));
            const top = Math.max(0, Math.min(window.innerHeight - panel.offsetHeight, event.clientY - drag.y));
            panel.style.inset = `${top}px auto auto ${left}px`;
        });
        handle?.addEventListener('pointerup', (event) => {
            event.stopPropagation();
            drag = null;
            if (handle.hasPointerCapture(event.pointerId)) handle.releasePointerCapture(event.pointerId);
        });
        lifecycle.on(window, 'resize', () => {
            if (window.matchMedia('(max-width: 768px)').matches) {
                panel.removeAttribute('style');
                return;
            }
            if (!panel.hidden) {
                const box = panel.getBoundingClientRect();
                panel.style.inset = `${Math.max(0, Math.min(window.innerHeight - box.height, box.top))}px auto auto ${Math.max(0, Math.min(window.innerWidth - box.width, box.left))}px`;
            }
        });
        lifecycle.on(document, 'keydown', (event) => {
            if (event.key === 'Escape' && !panel.hidden) {
                event.preventDefault();
                event.stopPropagation();
                closePanel();
            }
        }, true);
        document.querySelector('[data-album-viewer]')?.addEventListener('apersite:slidechange', () => closePanel(false));
        lifecycle.cleanup(() => {
            if (drag && handle?.hasPointerCapture(drag.pointerId)) handle.releasePointerCapture(drag.pointerId);
            drag = null;
            closePanel(false);
        });
    }
});
