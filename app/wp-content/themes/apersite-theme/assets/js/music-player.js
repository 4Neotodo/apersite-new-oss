(() => {
    'use strict';

    const player = document.querySelector('[data-music-player]');
    if (!player || window.aperMusicPlayer) return;

    const find = (name) => player.querySelector(`[data-music-${name}]`);
    const play = find('play');
    const playIcon = find('play-icon');
    const previous = find('previous');
    const next = find('next');
    const shuffle = find('shuffle');
    const progress = find('progress');
    const time = find('time');
    const title = find('drag-handle');
    const volumeToggle = find('volume-toggle');
    const volumePanel = find('volume-panel');
    const volume = find('volume');
    const mute = find('mute');
    const status = find('status');
    const marker = document.createComment('aper-music-home');
    player.before(marker);
    const storageKey = 'apersite:music:v1';
    const dragQuery = window.matchMedia('(min-width: 1201px) and (pointer: fine) and (hover: hover)');
    const volumeHoverQuery = window.matchMedia('(hover: hover) and (pointer: fine)');
    let tracks = [];
    let saved = {};
    try { saved = JSON.parse(sessionStorage.getItem(storageKey) || '{}') || {}; } catch { /* Storage can be unavailable. */ }
    let lastAudibleVolume = Number.isFinite(saved.audibleVolume) && saved.audibleVolume > 0
        ? Math.min(1, saved.audibleVolume) : Number.isFinite(saved.volume) && saved.volume > 0 ? Math.min(1, saved.volume) : .7;
    let volumeCloseTimer;
    let volumePointerType = '';
    let returningVolumeFocus = false;
    let index = 0;
    const shuffled = true;
    let pendingSeek = 0;
    let playlistState = 'loading';
    let playlistRequest = null;
    let wantsPlayback = true;
    let autoplayBlocked = false;
    let playbackRequest = 0;
    let pendingPlay = false;
    let resumeAfterVideo = false;
    let dragged = false;
    let videoNotice = false;
    let drag = null;
    let lastPersisted = 0;
    const audio = new Audio();
    const formatTime = (value) => {
        const seconds = Number.isFinite(value) ? Math.max(0, Math.floor(value)) : 0;
        return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
    };
    const announce = (message) => { status.textContent = message; };
    const isPlaying = () => Boolean(audio && !audio.paused && !audio.ended);
    const persist = () => {
        if (!tracks[index]) return;
        try {
            sessionStorage.setItem(storageKey, JSON.stringify({
                id: tracks[index].id, time: audio.currentTime || pendingSeek,
                volume: audio.volume, audibleVolume: lastAudibleVolume, muted: audio.muted, shuffled, wasPlaying: isPlaying(),
            }));
        } catch { /* Playback remains usable without browser storage. */ }
    };
    const update = () => {
        const playing = isPlaying();
        const duration = audio && Number.isFinite(audio.duration) ? audio.duration : 0;
        const elapsed = audio ? (audio.currentTime || pendingSeek) : 0;
        player.dataset.playing = String(playing);
        player.dataset.empty = String(!tracks.length);
        player.dataset.loading = String(playlistState === 'loading');
        play.setAttribute('aria-pressed', String(playing));
        play.disabled = playlistState === 'empty';
        [previous, next].forEach((control) => { control.disabled = !tracks.length; });
        shuffle.disabled = tracks.length < 2;
        play.setAttribute('aria-label', playlistState === 'error' ? '重新载入音乐' : playlistState === 'loading' && wantsPlayback ? '取消音乐自动播放' : resumeAfterVideo ? '音乐随视频暂停，点击取消自动恢复' : playing || pendingPlay ? '暂停音乐' : '播放音乐');
        play.title = play.getAttribute('aria-label');
        playIcon.dataset.state = playing ? 'pause' : pendingPlay || (playlistState === 'loading' && wantsPlayback) ? 'wait' : 'play';
        const videoPaused = resumeAfterVideo && !playing && tracks.length > 0;
        if (videoPaused) { title.textContent = '视频播放中 · 音乐已暂停'; videoNotice = true; }
        else if (videoNotice) { videoNotice = false; if (tracks[index]) title.textContent = tracks[index].title; }
        progress.disabled = !duration;
        progress.value = String(duration ? Math.round(Math.min(1, elapsed / duration) * 1000) : 0);
        progress.style.setProperty('--music-progress', `${Number(progress.value) / 10}%`);
        progress.setAttribute('aria-valuetext', `${formatTime(elapsed)} / ${formatTime(duration)}`);
        time.textContent = formatTime(elapsed);
        if (audio) {
            volume.value = String(Math.round(audio.volume * 100));
            volume.style.setProperty('--music-progress', `${volume.value}%`);
            const quiet = audio.muted || audio.volume === 0;
            player.dataset.muted = String(quiet);
            mute.setAttribute('aria-pressed', String(quiet));
            mute.textContent = quiet ? '取消静音' : '静音';
            volumeToggle.setAttribute('aria-label', volumeHoverQuery.matches
                ? quiet ? '取消静音' : `静音，当前音量 ${volume.value}%`
                : quiet ? '音量设置，已静音' : `音量设置，${volume.value}%`);
            volumeToggle.title = volumeHoverQuery.matches ? '点击静音或恢复，悬停调节音量' : '音量与静音设置';
            if (volumeHoverQuery.matches) volumeToggle.setAttribute('aria-pressed', String(quiet));
            else volumeToggle.removeAttribute('aria-pressed');
        }
    };
    const audibleVideoPlaying = () => Array.from(document.querySelectorAll('main video'))
        .some((video) => !video.paused && !video.ended && !video.muted && video.volume > 0);
    const pause = (manual = true) => {
        if (manual) { resumeAfterVideo = false; wantsPlayback = false; autoplayBlocked = false; }
        playbackRequest += 1;
        pendingPlay = false;
        audio?.pause();
        update();
        persist();
    };
    const start = async () => {
        if (!tracks.length) return;
        wantsPlayback = true;
        if (audibleVideoPlaying()) {
            resumeAfterVideo = true;
            pause(false);
            announce('视频播放中，音乐已暂停；视频停止后恢复');
            return;
        }
        resumeAfterVideo = false;
        autoplayBlocked = false;
        const request = ++playbackRequest;
        pendingPlay = true;
        announce('正在载入音乐');
        update();
        try {
            await audio.play();
            if (request !== playbackRequest) return;
            pendingPlay = false;
            announce(`正在播放：${tracks[index].title}`);
        } catch (error) {
            if (request !== playbackRequest) return;
            pendingPlay = false;
            audio.pause();
            autoplayBlocked = error?.name === 'NotAllowedError';
            announce(autoplayBlocked ? '已随机选曲，点击页面即可播放' : '音乐暂时无法播放，请点按重试');
        }
        update();
        persist();
    };
    const loadTrack = (trackIndex, continuePlaying = false, restoreTime = 0) => {
        if (!audio || !tracks.length) return;
        playbackRequest += 1;
        pendingPlay = false;
        audio.pause();
        index = (trackIndex + tracks.length) % tracks.length;
        pendingSeek = restoreTime;
        title.textContent = tracks[index].title;
        title.title = [tracks[index].title, tracks[index].artist].filter(Boolean).join(' · ');
        if (player.dataset.draggable === 'true') {
            title.setAttribute('aria-label', `${title.textContent}，拖动播放器；方向键移动，Home 键复位`);
        }
        audio.src = tracks[index].src;
        audio.load();
        update();
        if (continuePlaying) void start();
        else announce(`已选择：${tracks[index].title}`);
        persist();
    };
    const nextIndex = () => shuffled && tracks.length > 1
        ? (index + 1 + Math.floor(Math.random() * (tracks.length - 1))) % tracks.length
        : (index + 1) % tracks.length;
    const setVolumeOpen = (open, focusToggle = false) => {
        clearTimeout(volumeCloseTimer);
        volumePanel.hidden = !open;
        volumeToggle.setAttribute('aria-expanded', String(open));
        if (open) {
            player.dataset.volumeBelow = String(player.getBoundingClientRect().top < volumePanel.offsetHeight + 15);
        }
        if (focusToggle) {
            returningVolumeFocus = true;
            volumeToggle.focus();
            returningVolumeFocus = false;
        }
    };

    {
        audio.preload = 'none';
        audio.volume = Number.isFinite(saved.volume) ? Math.max(0, Math.min(1, saved.volume)) : .7;
        audio.muted = saved.muted === true;
        [volumeToggle, volume, mute].forEach((control) => { control.disabled = false; });
        audio.addEventListener('loadedmetadata', () => {
            if (pendingSeek && Number.isFinite(audio.duration)) {
                audio.currentTime = Math.min(pendingSeek, Math.max(0, audio.duration - .1));
                pendingSeek = 0;
            }
            update();
        });
        ['playing', 'pause', 'durationchange', 'volumechange'].forEach((event) => audio.addEventListener(event, update));
        audio.addEventListener('timeupdate', () => {
            update();
            if (Date.now() - lastPersisted > 2000) { persist(); lastPersisted = Date.now(); }
        });
        audio.addEventListener('ended', () => { loadTrack(nextIndex(), true); });
        audio.addEventListener('error', () => {
            pause();
            announce('音乐暂时无法播放，请选择其他曲目或重试');
        });
    }
    const validTracks = (items) => Array.isArray(items) ? items.filter((track) => {
        if (!track || typeof track.id !== 'string' || typeof track.title !== 'string' || !track.title.trim() || typeof track.src !== 'string') return false;
        try { return ['https:', 'http:'].includes(new URL(track.src, location.href).protocol); } catch { return false; }
    }) : [];
    const loadPlaylist = async () => {
        if (playlistRequest) return;
        playlistState = 'loading'; title.textContent = '音乐'; title.title = '正在载入音乐'; update();
        const controller = new AbortController(); playlistRequest = controller;
        const timeout = setTimeout(() => controller.abort(), 30000);
        try {
            const endpoint = new URL(player.dataset.musicEndpoint, location.href);
            const canonical = new URL(document.querySelector('meta[name="aper-site-root"]')?.content || '/', location.href);
            if (endpoint.origin === canonical.origin) { endpoint.protocol = location.protocol; endpoint.host = location.host; }
            if (!player.dataset.musicEndpoint || endpoint.origin !== location.origin) throw new Error('Invalid music endpoint');
            const response = await fetch(endpoint.href, { credentials: 'same-origin', signal: controller.signal, headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('Music request failed');
            const payload = await response.json();
            tracks = validTracks(payload.tracks);
            playlistState = tracks.length ? 'ready' : 'empty';
            if (tracks.length) {
                // Opening a document starts a random selection. Soft page changes
                // retain this player and never fetch, reselect or restart music.
                index = Math.floor(Math.random() * tracks.length);
                loadTrack(index, wantsPlayback);
            } else {
                title.textContent = '暂无曲目'; title.title = '暂无可播放的音乐';
                announce('暂无可播放的音乐'); update();
            }
        } catch {
            playlistState = 'error'; title.textContent = '音乐'; title.title = '音乐暂时无法载入';
            announce('音乐暂时无法载入，点按播放按钮重试'); update();
        } finally { clearTimeout(timeout); playlistRequest = null; }
    };
    play.addEventListener('click', () => {
        if (playlistState === 'error') { wantsPlayback = true; void loadPlaylist(); }
        else if (playlistState === 'loading') { if (wantsPlayback) pause(); else { wantsPlayback = true; update(); } }
        else if (isPlaying() || pendingPlay || resumeAfterVideo) pause(); else void start();
    });
    previous.addEventListener('click', () => { loadTrack(index - 1, isPlaying() || pendingPlay || resumeAfterVideo || autoplayBlocked); });
    next.addEventListener('click', () => { loadTrack(nextIndex(), isPlaying() || pendingPlay || resumeAfterVideo || autoplayBlocked); });
    const unlockAutoplay = (event) => {
        if (!event.isTrusted || !wantsPlayback || !autoplayBlocked || pendingPlay || !tracks.length) return;
        if (event.target instanceof Element && event.target.closest('[data-music-player],video,input,textarea,select')) return;
        if (event.type === 'keydown' && (event.ctrlKey || event.metaKey || event.altKey || ['Tab', 'Escape'].includes(event.key))) return;
        void start();
    };
    document.addEventListener('click', unlockAutoplay, true);
    document.addEventListener('keydown', unlockAutoplay, true);
    shuffle.addEventListener('click', () => {
        if (tracks.length > 1) loadTrack(nextIndex(), isPlaying() || pendingPlay || resumeAfterVideo || autoplayBlocked);
    });
    progress.addEventListener('input', () => {
        if (!audio || !Number.isFinite(audio.duration) || audio.duration <= 0) return;
        pendingSeek = 0;
        audio.currentTime = Number(progress.value) / 1000 * audio.duration;
        update(); persist();
    });
    volume.addEventListener('input', () => {
        if (!audio) return;
        audio.volume = Math.max(0, Math.min(1, Number(volume.value) / 100));
        if (audio.volume > 0) { audio.muted = false; lastAudibleVolume = audio.volume; }
        update(); persist();
    });
    const toggleMute = () => {
        if (audio.muted || audio.volume === 0) {
            if (audio.volume === 0) audio.volume = lastAudibleVolume;
            audio.muted = false;
        } else {
            lastAudibleVolume = audio.volume;
            audio.muted = true;
        }
        update(); persist();
    };
    mute.addEventListener('click', toggleMute);
    volumeToggle.addEventListener('pointerdown', (event) => { volumePointerType = event.pointerType; });
    volumeToggle.addEventListener('click', (event) => {
        if (event.pointerType === 'touch' || volumePointerType === 'touch' || !volumeHoverQuery.matches) setVolumeOpen(volumePanel.hidden);
        else toggleMute();
        volumePointerType = '';
    });
    [volumeToggle, volumePanel].forEach((control) => {
        control.addEventListener('pointerenter', (event) => {
            if (event.pointerType !== 'touch' && volumeHoverQuery.matches) setVolumeOpen(true);
        });
        control.addEventListener('pointerleave', (event) => {
            if (event.pointerType === 'touch' || !volumeHoverQuery.matches) return;
            clearTimeout(volumeCloseTimer);
            volumeCloseTimer = setTimeout(() => {
                if (!volumePanel.contains(document.activeElement) && !volumeToggle.matches(':focus-visible')) setVolumeOpen(false);
            }, 200);
        });
    });
    volumeToggle.addEventListener('focus', () => {
        if (!returningVolumeFocus && volumePointerType !== 'touch' && volumeToggle.matches(':focus-visible')) setVolumeOpen(true);
    });
    volumeToggle.addEventListener('keydown', (event) => {
        volumePointerType = '';
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault(); event.stopPropagation();
            setVolumeOpen(true); volume.focus();
        }
    });
    player.addEventListener('focusout', (event) => {
        if (!volumePanel.contains(event.relatedTarget) && event.relatedTarget !== volumeToggle) setVolumeOpen(false);
    });
    volumeHoverQuery.addEventListener('change', () => { setVolumeOpen(false); update(); });
    document.addEventListener('pointerdown', (event) => { if (!player.contains(event.target)) setVolumeOpen(false); });
    player.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !volumePanel.hidden) {
            event.preventDefault();
            event.stopPropagation();
            setVolumeOpen(false, true);
            return;
        }
        // Tab and an unconsumed Escape belong to the surrounding viewer's
        // focus trap and return chain. Only isolate keys this control handles.
        const rangeKey = event.target.matches?.('input[type="range"]')
            && ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End', 'PageUp', 'PageDown'].includes(event.key);
        const buttonKey = event.target.closest?.('button') && [' ', 'Spacebar', 'Enter'].includes(event.key);
        const dragKey = event.target === title && canDrag()
            && ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home'].includes(event.key);
        if (rangeKey || buttonKey || dragKey) event.stopPropagation();
    });
    ['click', 'pointerdown', 'pointerup'].forEach((event) => player.addEventListener(event, (input) => input.stopPropagation()));

    // A touchscreen laptop can still use a fine mouse/trackpad. Reject actual
    // touch dragging in pointerdown rather than disabling its desktop controls.
    const canDrag = () => player.dataset.context === 'paper' && dragQuery.matches;
    const syncDrag = () => {
        const enabled = canDrag();
        player.dataset.draggable = String(enabled);
        title.tabIndex = enabled ? 0 : -1;
        if (enabled) title.setAttribute('aria-label', `${title.textContent}，拖动播放器；方向键移动，Home 键复位`);
        else title.removeAttribute('aria-label');
    };
    const resetPosition = () => {
        dragged = false;
        drag = null;
        player.classList.remove('is-dragging');
        ['left', 'top', 'right', 'bottom', 'transform'].forEach((name) => player.style.removeProperty(name));
        syncDrag();
    };
    const position = (left, top) => {
        const rect = player.getBoundingClientRect();
        const width = document.documentElement.clientWidth;
        const height = window.innerHeight;
        Object.assign(player.style, {
            left: `${Math.max(8, Math.min(width - rect.width - 8, left))}px`,
            top: `${Math.max(8, Math.min(height - rect.height - 8, top))}px`,
            right: 'auto', bottom: 'auto', transform: 'none',
        });
        dragged = true;
    };
    title.addEventListener('pointerdown', (event) => {
        if (!canDrag() || event.button !== 0 || event.pointerType === 'touch') return;
        const rect = player.getBoundingClientRect();
        drag = { id: event.pointerId, x: event.clientX - rect.left, y: event.clientY - rect.top };
        title.setPointerCapture(event.pointerId);
        player.classList.add('is-dragging');
        event.preventDefault();
    });
    title.addEventListener('pointermove', (event) => {
        if (drag && drag.id === event.pointerId) position(event.clientX - drag.x, event.clientY - drag.y);
    });
    const stopDrag = (event) => {
        if (!drag || drag.id !== event.pointerId) return;
        if (title.hasPointerCapture(event.pointerId)) title.releasePointerCapture(event.pointerId);
        drag = null;
        player.classList.remove('is-dragging');
    };
    title.addEventListener('pointerup', stopDrag);
    title.addEventListener('pointercancel', stopDrag);
    title.addEventListener('lostpointercapture', () => { drag = null; player.classList.remove('is-dragging'); });
    title.addEventListener('keydown', (event) => {
        if (!canDrag()) return;
        if (event.key === 'Home') { event.preventDefault(); resetPosition(); return; }
        const offsets = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };
        if (!offsets[event.key]) return;
        event.preventDefault();
        const rect = player.getBoundingClientRect();
        const step = event.shiftKey ? 1 : 10;
        position(rect.left + offsets[event.key][0] * step, rect.top + offsets[event.key][1] * step);
    });
    window.addEventListener('resize', () => {
        if (!canDrag()) resetPosition();
        else if (dragged) { const rect = player.getBoundingClientRect(); position(rect.left, rect.top); }
        syncDrag();
    });
    dragQuery.addEventListener('change', resetPosition);
    window.addEventListener('pageshow', resetPosition);
    window.addEventListener('pagehide', () => { persist(); audio?.pause(); });

    const mount = (container, { context = 'paper', controlsVisible = true } = {}) => {
        if (container && player.parentElement !== container) container.append(player);
        const changed = player.dataset.context !== context;
        player.dataset.context = ['paper', 'viewer', 'fullscreen'].includes(context) ? context : 'paper';
        player.dataset.controlsVisible = String(controlsVisible);
        player.inert = !controlsVisible;
        if (controlsVisible) player.removeAttribute('aria-hidden');
        else player.setAttribute('aria-hidden', 'true');
        if (changed) { setVolumeOpen(false); resetPosition(); }
        else syncDrag();
    };
    document.addEventListener('apersite:viewerchange', (event) => {
        const detail = event.detail || {};
        if (detail.open) {
            const viewer = event.target.closest?.('[data-album-viewer]') || document.querySelector('[data-album-viewer]');
            if (viewer) mount(viewer, {
                context: detail.fullscreen ? 'fullscreen' : 'viewer',
                controlsVisible: !detail.fullscreen || detail.controlsVisible !== false,
            });
        } else {
            marker.after(player);
            mount(null, { context: 'paper' });
        }
    });
    let homeFullscreenContainer = null;
    document.addEventListener('apersite:homefullscreenchange', (event) => {
        const detail = event.detail || {};
        if (detail.fullscreen === true) {
            const gallery = detail.container?.matches?.('[data-home-gallery]')
                ? detail.container : event.target.closest?.('[data-home-gallery]');
            if (!gallery) return;
            homeFullscreenContainer = gallery;
            mount(gallery, { context: 'fullscreen', controlsVisible: detail.controlsVisible !== false });
        } else if (homeFullscreenContainer) {
            // Do not let an unrelated fullscreen exit move an album's player.
            if (player.parentElement === homeFullscreenContainer) {
                marker.after(player);
                mount(null, { context: 'paper' });
            }
            homeFullscreenContainer = null;
        }
    });
    const reconcileVideos = () => {
        if (!audio) return;
        if (audibleVideoPlaying()) {
            if (isPlaying() || pendingPlay) {
                resumeAfterVideo = true;
                pause(false);
                announce('视频播放中，音乐已暂停；视频停止后恢复');
            }
        } else if (resumeAfterVideo) {
            resumeAfterVideo = false;
            void start();
        }
    };
    ['play', 'pause', 'ended', 'volumechange', 'emptied', 'error'].forEach((type) => {
        document.addEventListener(type, (event) => {
            if (event.target instanceof HTMLVideoElement) reconcileVideos();
        }, true);
    });
    const restore = () => {
        marker.after(player);
        homeFullscreenContainer = null;
        mount(null, { context: 'paper' });
        reconcileVideos();
    };
    document.addEventListener('apersite:pageenter', reconcileVideos);
    window.aperMusicPlayer = Object.freeze({
        mount, pause, resetPosition, restore,
        getState: () => ({
            available: Boolean(tracks.length), count: tracks.length,
            trackId: tracks[index]?.id || null, playing: isPlaying(),
            time: audio?.currentTime || pendingSeek, muted: audio?.muted || false,
            volume: audio?.volume ?? .7, shuffled, context: player.dataset.context, resumeAfterVideo,
            playlistState, autoplayBlocked,
        }),
    });
    resetPosition();
    update();
    // Start independently of page navigation and image loading; no page code
    // awaits this request or this Audio's readiness/playback promise.
    setTimeout(() => { void loadPlaylist(); }, 0);
})();
