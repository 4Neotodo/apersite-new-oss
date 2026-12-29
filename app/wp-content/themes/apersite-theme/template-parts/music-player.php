<?php
/**
 * One persistent site player, moved into the viewer for native fullscreen.
 * The separate playlist endpoint resolves media after the page has rendered.
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

$musicId = wp_unique_id('aper-music-');
?>
<aside class="music-player" data-music-player data-player data-context="paper"
    data-music-endpoint="<?php echo esc_url(rest_url('aper/v1/music/playlist')); ?>"
    aria-label="<?php esc_attr_e('背景音乐', 'apersite-theme'); ?>">
    <button type="button" data-music-previous disabled aria-label="<?php esc_attr_e('上一首', 'apersite-theme'); ?>"><span aria-hidden="true"><svg class="music-player__icon" width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M6 6v12 M18 6l-8 6 8 6z"/></svg></span></button>
    <button type="button" data-music-play disabled aria-label="<?php esc_attr_e('播放音乐', 'apersite-theme'); ?>" aria-pressed="false"><span data-music-play-icon data-state="play" aria-hidden="true"><svg class="music-player__icon" width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path class="music-player__i-play" d="M8 5.5v13l11-6.5z"/><path class="music-player__i-pause" d="M9 6v12 M15 6v12"/><path class="music-player__i-wait" d="M6 12h.01 M12 12h.01 M18 12h.01"/></svg></span></button>
    <button type="button" data-music-next disabled aria-label="<?php esc_attr_e('下一首', 'apersite-theme'); ?>"><span aria-hidden="true"><svg class="music-player__icon" width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6v12 M6 6l8 6-8 6z"/></svg></span></button>
    <button type="button" data-music-shuffle disabled aria-label="<?php esc_attr_e('随机换一首', 'apersite-theme'); ?>" title="<?php esc_attr_e('随机换一首', 'apersite-theme'); ?>"><span aria-hidden="true"><svg class="music-player__icon" width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7h4l10 10h4 M3 17h4l3-3 M14 10l3-3h4 M18 4l3 3-3 3 M18 14l3 3-3 3"/></svg></span></button>
    <span class="music-player__metadata">
        <span class="music-player__title" data-music-drag-handle tabindex="-1"><?php esc_html_e('正在加载音乐', 'apersite-theme'); ?></span>
        <input class="music-player__progress" data-music-progress type="range" min="0" max="1000" value="0" step="1" disabled aria-label="<?php esc_attr_e('音乐播放进度', 'apersite-theme'); ?>" aria-valuetext="0:00 / 0:00">
    </span>
    <span class="music-player__time" data-music-time aria-hidden="true">0:00</span>
    <button class="music-player__volume-toggle" type="button" data-music-volume-toggle disabled aria-label="<?php esc_attr_e('音量设置', 'apersite-theme'); ?>" aria-expanded="false" aria-controls="<?php echo esc_attr($musicId); ?>-volume">
        <svg width="13" height="13" viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M4 9h4l5-4v14l-5-4H4z"/><path class="music-player__sound-waves" d="M17 8c2 2 2 6 0 8 M20 5c4 4 4 10 0 14"/><path class="music-player__sound-off" d="m17 9 5 6 m0-6-5 6"/></svg>
    </button>
    <div class="music-player__volume-panel" id="<?php echo esc_attr($musicId); ?>-volume" data-music-volume-panel hidden>
        <button type="button" data-music-mute disabled aria-pressed="false"><?php esc_html_e('静音', 'apersite-theme'); ?></button>
        <input data-music-volume type="range" min="0" max="100" value="70" step="1" disabled aria-label="<?php esc_attr_e('音乐音量', 'apersite-theme'); ?>">
    </div>
    <span class="music-player__status" data-music-status role="status" aria-live="polite"><?php esc_html_e('正在加载音乐', 'apersite-theme'); ?></span>
</aside>
