<?php
/**
 * Album L1 thumbnail wall and L2/L3 viewer.
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

the_post();
$albumId = get_the_ID();
$items = apersite_theme_album_items($albumId);
$albumTitleId = 'album-title-' . $albumId;
$viewerTitleId = 'album-viewer-title-' . $albumId;
get_header();
?>
<main id="primary" class="album-main" data-album-page data-album-id="<?php echo esc_attr((string) $albumId); ?>">
    <header class="album-heading">
        <h1 id="<?php echo esc_attr($albumTitleId); ?>" class="album-title"><?php the_title(); ?></h1>
        <?php if (trim((string) get_the_content()) !== '') : ?>
            <div class="album-description"><?php echo wp_kses_post(wpautop(get_the_content())); ?></div>
        <?php endif; ?>
    </header>

    <?php if ($items !== array()) : ?>
        <div class="album-grid" role="list" aria-labelledby="<?php echo esc_attr($albumTitleId); ?>">
            <?php foreach ($items as $index => $item) : ?>
                <?php $thumbnailUrl = $item['media_type'] === 'video' ? $item['poster_url'] : $item['url']; ?>
                <button
                    id="asset-<?php echo esc_attr((string) $item['asset_id']); ?>"
                    class="album-card"
                    type="button"
                    role="listitem"
                    data-album-card
                    data-media-index="<?php echo esc_attr((string) $index); ?>"
                    data-asset-id="<?php echo esc_attr((string) $item['asset_id']); ?>"
                    aria-label="<?php echo esc_attr(sprintf(__('Open %1$s: %2$s', 'apersite-theme'), (string) $item['media_type'], (string) $item['title'])); ?>"
                >
                    <span class="album-card__media">
                        <?php if ((string) $thumbnailUrl !== '') : ?>
                            <img
                                src="<?php echo esc_url((string) $thumbnailUrl); ?>"
                                alt="<?php echo esc_attr((string) $item['alt']); ?>"
                                loading="<?php echo $index < 6 ? 'eager' : 'lazy'; ?>"
                                <?php if ($index < 2) : ?>fetchpriority="high"<?php endif; ?>
                                decoding="async"
                                data-card-image
                            >
                        <?php else : ?>
                            <span class="album-card__placeholder" aria-hidden="true"></span>
                        <?php endif; ?>
                        <?php if ($item['media_type'] === 'video') : ?>
                            <span class="album-card__video-mark" aria-hidden="true">
                                <svg viewBox="0 0 24 24" width="24" height="24" focusable="false"><path d="m8 5 11 7-11 7z" fill="currentColor"/></svg>
                            </span>
                        <?php endif; ?>
                    </span>
                    <span class="album-card__info">
                        <span class="album-card__title"><?php echo esc_html((string) $item['title']); ?></span>
                        <?php if (trim((string) ($item['location'] ?? '')) !== '') : ?>
                            <span class="album-card__caption album-card__caption--place"><?php echo esc_html(trim((string) $item['location'])); ?></span>
                        <?php elseif ((string) $item['caption'] !== '') : ?>
                            <span class="album-card__caption"><?php echo esc_html((string) $item['caption']); ?></span>
                        <?php endif; ?>
                    </span>
                </button>
            <?php endforeach; ?>
        </div>

        <section
            class="album-viewer"
            role="dialog"
            aria-modal="true"
            aria-labelledby="<?php echo esc_attr($viewerTitleId); ?>"
            aria-hidden="true"
            data-album-viewer
            data-autoplay-delay="3000"
            hidden
        >
            <h2 id="<?php echo esc_attr($viewerTitleId); ?>" class="screen-reader-text">
                <?php echo esc_html(sprintf(__('Viewing album: %s', 'apersite-theme'), get_the_title())); ?>
            </h2>
            <div class="album-viewer__backdrop" data-viewer-backdrop aria-hidden="true"></div>
            <div class="album-viewer__vignette" aria-hidden="true"></div>
            <p class="album-viewer__meta" data-viewer-chrome>
                <strong><?php the_title(); ?></strong> · <span data-viewer-current>01</span> / <?php echo esc_html(str_pad((string) count($items), 2, '0', STR_PAD_LEFT)); ?>
            </p>
            <p class="album-viewer__resolution" data-viewer-resolution hidden></p>
            <div class="album-viewer__slides">
                <?php foreach ($items as $index => $item) : ?>
                    <?php
                    $mediaWidth = (int) $item['width'];
                    $mediaHeight = (int) $item['height'];
                    $captionId = 'album-viewer-copy-' . $albumId . '-' . $index;
                    $location = trim((string) ($item['location'] ?? ''));
                    ?>
                    <article
                        class="album-viewer__slide<?php echo $index === 0 ? ' is-active' : ''; ?>"
                        <?php if ($mediaWidth > 0 && $mediaHeight > 0) : ?>style="<?php echo esc_attr(sprintf('--media-ratio:%.6F;--media-natural-w:%dpx', $mediaWidth / $mediaHeight, $mediaWidth)); ?>"<?php endif; ?>
                        aria-hidden="<?php echo $index === 0 ? 'false' : 'true'; ?>"
                        data-viewer-slide
                        data-media-index="<?php echo esc_attr((string) $index); ?>"
                        data-asset-id="<?php echo esc_attr((string) $item['asset_id']); ?>"
                        data-media-type="<?php echo esc_attr((string) $item['media_type']); ?>"
                    >
                        <div class="album-viewer__media">
                            <?php if ($item['media_type'] === 'video') : ?>
                                <video
                                    controls
                                    width="<?php echo esc_attr((string) $item['width']); ?>"
                                    height="<?php echo esc_attr((string) $item['height']); ?>"
                                    playsinline
                                    preload="none"
                                    poster="<?php echo esc_url((string) $item['poster_url']); ?>"
                                    data-video
                                    data-src="<?php echo esc_url((string) $item['url']); ?>"
                                    data-mime-type="<?php echo esc_attr((string) $item['mime_type']); ?>"
                                    aria-label="<?php echo esc_attr((string) $item['title']); ?>"
                                ></video>
                            <?php else : ?>
                                <img
                                    src="<?php echo esc_url((string) $item['url']); ?>"
                                    width="<?php echo esc_attr((string) $item['width']); ?>"
                                    height="<?php echo esc_attr((string) $item['height']); ?>"
                                    alt="<?php echo esc_attr((string) $item['alt']); ?>"
                                    loading="lazy"
                                    decoding="async"
                                >
                                <button class="album-viewer__advance" type="button" data-viewer-advance aria-label="<?php esc_attr_e('Previous or next work by click position', 'apersite-theme'); ?>"></button>
                            <?php endif; ?>
                        </div>
                        <div class="album-viewer__caption" data-viewer-caption>
                            <div class="album-viewer__label">
                                <?php if ($location !== '') : ?>
                                    <span class="album-viewer__place"><?php echo esc_html($location); ?></span>
                                <?php endif; ?>
                                <h3><?php echo esc_html((string) $item['title']); ?></h3>
                                <?php // R12 W4: L3 puts 说两句 at the right end of the band's title row; L2 keeps it fixed at the lower left. ?>
                                <?php if ($item['media_type'] === 'image') : ?>
                                    <button
                                        class="album-viewer__comments-open"
                                        type="button"
                                        data-comments-open
                                        data-asset-id="<?php echo esc_attr((string) $item['asset_id']); ?>"
                                        data-image-title="<?php echo esc_attr((string) $item['title']); ?>"
                                    ><?php esc_html_e('说两句', 'apersite-theme'); ?></button>
                                <?php endif; ?>
                            </div>
                            <?php if ((string) $item['caption'] !== '') : ?>
                                <p id="<?php echo esc_attr($captionId); ?>" data-viewer-copy><?php
                                    // Only wrap a terminal CJK mark; the content is escaped before adding markup.
                                    echo preg_replace('/([。，、])(\s*)$/u', '<span class="album-viewer__terminal-punctuation">$1</span>$2', esc_html((string) $item['caption']));
                                ?></p>
                                <button class="album-viewer__more" type="button" data-caption-toggle aria-expanded="false" aria-controls="<?php echo esc_attr($captionId); ?>" hidden><?php esc_html_e('展开', 'apersite-theme'); ?></button>
                            <?php endif; ?>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <aside class="comment-panel" data-comment-panel aria-hidden="true" hidden>
                <header class="comment-panel__header" data-comment-drag-handle>
                    <div>
                        <p class="comment-panel__eyebrow"><?php esc_html_e('Image comments', 'apersite-theme'); ?></p>
                        <h3 data-comment-panel-title><?php esc_html_e('说两句', 'apersite-theme'); ?></h3>
                    </div>
                    <div class="comment-panel__controls">
                        <button type="button" data-comment-collapse aria-expanded="true" aria-label="<?php esc_attr_e('Collapse comments', 'apersite-theme'); ?>">−</button>
                        <button type="button" data-comment-close aria-label="<?php esc_attr_e('Close comments', 'apersite-theme'); ?>">×</button>
                    </div>
                </header>
                <div class="comment-panel__body" data-comment-panel-body>
                    <p class="comment-status" data-comment-status role="status"></p>
                    <ol class="comment-list" data-comment-list></ol>
                    <form class="comment-form" data-comment-form novalidate>
                        <input type="hidden" name="reply_to_comment_id" value="">
                        <input type="hidden" name="form_started_at" value="">
                        <div class="comment-form__honeypot" aria-hidden="true">
                            <label>Website <input name="website" type="text" tabindex="-1" autocomplete="off"></label>
                        </div>
                        <p class="comment-form__reply" data-comment-reply hidden></p>
                        <label><?php esc_html_e('Name', 'apersite-theme'); ?><input name="name" maxlength="40" required autocomplete="name"></label>
                        <label><?php esc_html_e('Comment', 'apersite-theme'); ?><textarea name="comment" maxlength="1000" rows="4" required></textarea></label>
                        <p class="comment-form__warning"><?php esc_html_e('保存后不可自行删除。仅支持纯文字和 emoji。', 'apersite-theme'); ?></p>
                        <button class="comment-form__submit" type="submit"><?php esc_html_e('Submit', 'apersite-theme'); ?></button>
                    </form>
                </div>
                <p class="comment-scroll-hint" data-comment-scroll-hint aria-hidden="true" hidden><?php esc_html_e('向下滚动，查看评论与留言表单 ↓', 'apersite-theme'); ?></p>
            </aside>

            <button class="album-viewer__control album-viewer__control--close" type="button" data-viewer-close aria-label="<?php esc_attr_e('Close album viewer', 'apersite-theme'); ?>">
                <svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M5 5l14 14M19 5 5 19" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
            </button>
            <button class="album-viewer__control album-viewer__control--previous" type="button" data-viewer-previous aria-label="<?php esc_attr_e('Previous work', 'apersite-theme'); ?>">
                <span class="aper-direction-glyph" aria-hidden="true">‹</span>
            </button>
            <button class="album-viewer__control album-viewer__control--next" type="button" data-viewer-next aria-label="<?php esc_attr_e('Next work', 'apersite-theme'); ?>">
                <span class="aper-direction-glyph" aria-hidden="true">›</span>
            </button>
            <div class="album-viewer__actions">
                <button class="album-viewer__control" type="button" data-viewer-autoplay aria-pressed="false" aria-label="<?php esc_attr_e('Pause slideshow', 'apersite-theme'); ?>">
                    <svg class="icon-pause" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M7 5h4v14H7zM14 5h4v14h-4z" fill="currentColor"/></svg>
                    <svg class="icon-play" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="m8 5 11 7-11 7z" fill="currentColor"/></svg>
                </button>
                <button class="album-viewer__control" type="button" data-viewer-fullscreen aria-label="<?php esc_attr_e('Enter fullscreen', 'apersite-theme'); ?>">
                    <svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M8 4H4v4M16 4h4v4M20 16v4h-4M4 16v4h4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
                </button>
            </div>
            <p class="screen-reader-text" aria-live="polite" data-viewer-status></p>
        </section>
    <?php else : ?>
        <section class="album-empty" aria-labelledby="album-empty-title">
            <h2 id="album-empty-title"><?php esc_html_e('This album has no available media.', 'apersite-theme'); ?></h2>
            <p><?php esc_html_e('Media appears here after its canonical asset relationships are valid.', 'apersite-theme'); ?></p>
        </section>
    <?php endif; ?>
</main>
<?php get_footer(); ?>
