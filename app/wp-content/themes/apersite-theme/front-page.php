<?php
/**
 * Work-first homepage media stage.
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

$items = apersite_theme_home_items();
get_header();
?>
<main id="primary" class="home-main" data-apersite-home data-selection-mode="explicit-asset-references">
    <?php if ($items !== array()) : ?>
        <section class="home-gallery" aria-roledescription="carousel" aria-label="<?php esc_attr_e('Featured photography', 'apersite-theme'); ?>" tabindex="0" data-home-gallery data-autoplay-delay="5000">
            <div class="home-gallery__slides" aria-live="off">
                <?php foreach ($items as $index => $item) : ?>
                    <?php
                    $place = trim((string) ($item['location'] ?? ''));
                    if ($place === '') {
                        // Read-only compatibility for existing generated titles.
                        $placeParts = preg_split('/[.．]/u', (string) $item['title'], 2);
                        $place = is_array($placeParts) && count($placeParts) === 2 ? trim($placeParts[1]) : '';
                    }
                    $mediaUrl = (string) $item['url'];
                    // R12 W2: intrinsic ratio lets portrait stacking size the frame before decode.
                    $ratio = max(1, (int) $item['width']) / max(1, (int) $item['height']);
                    $assetId = strtolower(trim((string) ($item['asset_id'] ?? '')));
                    $moreUrl = (string) $item['permalink'];
                    if (preg_match('/^[a-f0-9]{64}$/', $assetId) && (int) ($item['album_id'] ?? 0) > 0) {
                        $moreUrl .= '#asset-' . $assetId;
                    }
                    if (($item['media_type'] ?? '') === 'video' && ! empty($item['poster_url'])) {
                        $mediaUrl = (string) $item['poster_url'];
                    }
                    ?>
                    <article class="home-slide<?php echo $index === 0 ? ' is-active' : ''; ?>" aria-hidden="<?php echo $index === 0 ? 'false' : 'true'; ?>" style="--aper-home-ar: <?php echo esc_attr(sprintf('%.6F', $ratio)); ?>" data-home-slide>
                        <figure class="home-slide__media">
                            <div class="home-slide__frame">
                            <img
                                src="<?php echo esc_url($mediaUrl); ?>"
                                width="<?php echo esc_attr((string) $item['width']); ?>"
                                height="<?php echo esc_attr((string) $item['height']); ?>"
                                alt="<?php echo esc_attr((string) $item['alt']); ?>"
                                loading="<?php echo $index === 0 ? 'eager' : 'lazy'; ?>"
                                decoding="async"
                            >
                            <a class="home-slide__target" href="<?php echo esc_url((string) $item['permalink']); ?>" aria-label="<?php echo esc_attr(sprintf(__('Open album: %s', 'apersite-theme'), (string) $item['title'])); ?>"></a>
                            </div>
                        </figure>
                        <div class="home-slide__caption">
                            <p class="home-slide__kicker"><?php echo esc_html(sprintf(__('Featured — No.%s', 'apersite-theme'), sprintf('%02d', $index + 1))); ?></p>
                            <h1><?php echo esc_html((string) $item['title']); ?></h1>
                            <?php if ($place !== '') : ?>
                                <p class="home-slide__place"><?php echo esc_html($place); ?></p>
                            <?php endif; ?>
                            <?php if ((string) $item['caption'] !== '') : ?>
                                <p class="home-slide__body"><?php echo esc_html((string) $item['caption']); ?></p>
                                <a class="home-slide__more" href="<?php echo esc_url($moreUrl); ?>" aria-label="<?php echo esc_attr(sprintf(__('Read full caption: %s', 'apersite-theme'), (string) $item['title'])); ?>" hidden><?php echo esc_html('全文 ›'); ?></a>
                            <?php endif; ?>
                            <?php if (! empty($item['caption_en'])) : ?>
                                <p class="home-slide__translation" lang="en"><?php echo esc_html((string) $item['caption_en']); ?></p>
                            <?php endif; ?>
                            <div class="home-slide__controls-slot" aria-hidden="true"></div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <div class="home-gallery__controls" aria-label="<?php esc_attr_e('Slideshow navigation', 'apersite-theme'); ?>">
            <button class="gallery-control gallery-control--previous" type="button" data-gallery-previous aria-label="<?php esc_attr_e('Previous work', 'apersite-theme'); ?>">
                <span class="aper-direction-glyph" aria-hidden="true">‹</span>
            </button>
            <button class="gallery-control gallery-control--next" type="button" data-gallery-next aria-label="<?php esc_attr_e('Next work', 'apersite-theme'); ?>">
                <span class="aper-direction-glyph" aria-hidden="true">›</span>
            </button>
            <span class="home-gallery__count" data-gallery-count aria-hidden="true">01 / <?php echo esc_html(sprintf('%02d', count($items))); ?></span>
            <span class="home-gallery__progress" data-gallery-progress aria-hidden="true"><span></span></span>
            </div>
            <div class="gallery-actions">
                <button class="gallery-action" type="button" data-gallery-autoplay aria-pressed="false" aria-label="<?php esc_attr_e('Pause slideshow', 'apersite-theme'); ?>">
                    <svg class="icon-pause" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M7 5h4v14H7zM14 5h4v14h-4z" fill="currentColor"/></svg>
                    <svg class="icon-play" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="m8 5 11 7-11 7z" fill="currentColor"/></svg>
                </button>
                <button class="gallery-action" type="button" data-gallery-fullscreen aria-label="<?php esc_attr_e('Enter fullscreen', 'apersite-theme'); ?>">
                    <svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M8 4H4v4M16 4h4v4M20 16v4h-4M4 16v4h4" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
                </button>
            </div>
            <p class="screen-reader-text" aria-live="polite" data-gallery-status></p>
        </section>
    <?php else : ?>
        <section class="home-empty" aria-labelledby="home-empty-title">
            <h1 id="home-empty-title"><?php esc_html_e('Featured work is being prepared.', 'apersite-theme'); ?></h1>
            <p><?php esc_html_e('The gallery will appear after a published album has a valid cover asset.', 'apersite-theme'); ?></p>
        </section>
    <?php endif; ?>
</main>
<?php get_footer(); ?>
