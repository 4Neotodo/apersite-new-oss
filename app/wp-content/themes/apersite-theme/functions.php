<?php
/**
 * Apersite Theme bootstrap and presentation helpers.
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

function apersite_theme_setup(): void
{
    add_theme_support('title-tag');
    add_theme_support('post-thumbnails');
    add_theme_support(
        'html5',
        array('search-form', 'comment-form', 'comment-list', 'gallery', 'caption', 'style', 'script')
    );

    register_nav_menus(
        array(
            'primary' => __('Primary navigation', 'apersite-theme'),
        )
    );
}

add_action('after_setup_theme', 'apersite_theme_setup');

function apersite_theme_register_comment_route(): void
{
    add_rewrite_rule('^comments/?$', 'index.php?apersite_comments=1', 'top');
}

add_action('init', 'apersite_theme_register_comment_route');

function apersite_theme_comment_query_vars(array $vars): array
{
    $vars[] = 'apersite_comments';
    return $vars;
}

add_filter('query_vars', 'apersite_theme_comment_query_vars');

function apersite_theme_is_comments_route(): bool
{
    if ((string) get_query_var('apersite_comments') === '1') {
        return true;
    }
    $requestUri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
    $requestPath = trim((string) wp_parse_url($requestUri, PHP_URL_PATH), '/');
    $homePath = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
    $expected = trim($homePath . '/comments', '/');

    return $requestPath === $expected;
}

function apersite_theme_comments_template(string $template): string
{
    if (! apersite_theme_is_comments_route()) {
        return $template;
    }
    global $wp_query;
    if ($wp_query instanceof WP_Query) {
        $wp_query->is_404 = false;
        $wp_query->is_page = true;
    }
    status_header(200);
    $commentsTemplate = get_template_directory() . '/page-comments.php';

    return is_readable($commentsTemplate) ? $commentsTemplate : $template;
}

add_filter('template_include', 'apersite_theme_comments_template', 99);

/* About: a theme route like /comments/, so it needs no database page. The path
   check keeps it working before rewrite rules are flushed. */
function apersite_theme_register_about_route(): void
{
    add_rewrite_rule('^about/?$', 'index.php?apersite_about=1', 'top');
}

add_action('init', 'apersite_theme_register_about_route');

function apersite_theme_about_query_vars(array $vars): array
{
    $vars[] = 'apersite_about';
    return $vars;
}

add_filter('query_vars', 'apersite_theme_about_query_vars');

function apersite_theme_is_about_route(): bool
{
    if ((string) get_query_var('apersite_about') === '1') {
        return true;
    }
    $requestUri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
    $requestPath = trim((string) wp_parse_url($requestUri, PHP_URL_PATH), '/');
    $homePath = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');

    return $requestPath === trim($homePath . '/about', '/');
}

function apersite_theme_about_template(string $template): string
{
    if (! apersite_theme_is_about_route()) {
        return $template;
    }
    global $wp_query;
    if ($wp_query instanceof WP_Query) {
        $wp_query->is_404 = false;
        $wp_query->is_page = true;
    }
    status_header(200);
    $aboutTemplate = get_template_directory() . '/page-about.php';

    return is_readable($aboutTemplate) ? $aboutTemplate : $template;
}

add_filter('template_include', 'apersite_theme_about_template', 99);

function apersite_theme_about_page_title(string $title): string
{
    return apersite_theme_is_about_route() ? __('关于本站', 'apersite-theme') : $title;
}

add_filter('pre_get_document_title', 'apersite_theme_about_page_title');

function apersite_theme_comment_page_title(string $title): string
{
    return apersite_theme_is_comments_route() ? __('说两句', 'apersite-theme') : $title;
}

add_filter('pre_get_document_title', 'apersite_theme_comment_page_title');

/**
 * The font stylesheet is large (one @font-face per slice), so it must not block the
 * first paint: text renders in the system font and swaps once a slice arrives.
 */
function apersite_theme_async_font_css(string $tag, string $handle): string
{
    if ($handle !== 'apersite-fanthink') {
        return $tag;
    }
    $async = str_replace("media='all'", "media='print' onload=\"this.media='all'\"", $tag);
    return $async . '<noscript>' . $tag . '</noscript>';
}
add_filter('style_loader_tag', 'apersite_theme_async_font_css', 10, 2);

function apersite_theme_assets(): void
{
    $version = (string) wp_get_theme()->get('Version');
    $themeUri = get_template_directory_uri();

    // 繁Think黑 (SIL OFL 1.1) as sliced WOFF2 with unicode-range; loaded without
    // blocking render (see apersite_theme_async_font_css). Built by scripts/build-webfont.py.
    wp_enqueue_style('apersite-fanthink', $themeUri . '/assets/fonts/fanthink/fanthink.css', array(), $version);
    wp_enqueue_style(
        'apersite-visual-tokens',
        $themeUri . '/assets/styles/visual-tokens.css',
        array(),
        $version
    );
    wp_enqueue_style(
        'apersite-theme',
        get_stylesheet_uri(),
        array('apersite-visual-tokens'),
        $version
    );
    foreach (array('home-ui' => true, 'album-ui' => true, 'music-player' => true) as $sheet => $needed) {
        if ($needed) {
            wp_enqueue_style('apersite-' . $sheet, $themeUri . '/assets/styles/' . $sheet . '.css', array('apersite-theme'), $version);
        }
    }
    wp_enqueue_script('apersite-page-navigation', $themeUri . '/assets/js/page-navigation.js', array(), $version, true);
    wp_enqueue_script('apersite-music-player', $themeUri . '/assets/js/music-player.js', array('apersite-page-navigation'), $version, true);
    wp_enqueue_script(
        'apersite-navigation',
        $themeUri . '/assets/js/navigation.js',
        array('apersite-page-navigation'),
        $version,
        true
    );

    // Public pages share these modules; lifecycle registration initializes only matching surfaces.
    {
        wp_enqueue_script(
            'apersite-homepage',
            $themeUri . '/assets/js/homepage.js',
            array('apersite-page-navigation'),
            $version,
            true
        );
    }

    {
        wp_enqueue_script(
            'apersite-album-viewer',
            $themeUri . '/assets/js/album-viewer.js',
            array('apersite-page-navigation'),
            $version,
            true
        );
    }

    {
        wp_enqueue_script(
            'apersite-comments',
            $themeUri . '/assets/js/comments.js',
            array('apersite-page-navigation'),
            $version,
            true
        );
        wp_localize_script(
            'apersite-comments',
            'apersiteComments',
            array(
                'restRoot' => esc_url_raw(rest_url('aper/v1/')),
            )
        );
    }
}

add_action('wp_enqueue_scripts', 'apersite_theme_assets');

/**
 * Render the fixed, source-controlled brand mark.
 */
function apersite_theme_logo(): void
{
    $logoPath = get_template_directory() . '/assets/brand/logo.svg';
    $logoSvg = is_readable($logoPath) ? file_get_contents($logoPath) : false;
    $allowedSvg = array(
        'svg' => array(
            'xmlns' => true,
            'version' => true,
            'width' => true,
            'height' => true,
            'viewbox' => true,
            'preserveaspectratio' => true,
            'aria-hidden' => true,
            'focusable' => true,
        ),
        'g' => array(
            'transform' => true,
            'fill' => true,
            'stroke' => true,
        ),
        'path' => array('d' => true),
    );
    ?>
    <a class="site-brand" href="<?php echo esc_url(home_url('/')); ?>" rel="home" aria-label="<?php echo esc_attr(get_bloginfo('name')); ?>">
        <?php if (is_string($logoSvg)) : ?>
            <?php echo wp_kses($logoSvg, $allowedSvg); ?>
        <?php else : ?>
            <span class="site-brand__text"><?php echo esc_html(get_bloginfo('name')); ?></span>
        <?php endif; ?>
    </a>
    <?php
}

/**
 * Resolve the canonical attachment for a G2 asset ID without owning the model.
 */
function apersite_theme_attachment_id_for_asset(string $assetId): int
{
    if (! preg_match('/^[a-f0-9]{64}$/', $assetId)) {
        return 0;
    }

    $ids = get_posts(
        array(
            'post_type' => 'attachment',
            'post_status' => 'any',
            'posts_per_page' => 2,
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_key' => '_aper_asset_id',
            'meta_value' => $assetId,
        )
    );

    return count($ids) === 1 ? (int) $ids[0] : 0;
}

/**
 * Resolve one canonical media asset into presentation data.
 *
 * @return array<string, int|string>|null
 */
function apersite_theme_media_item(string $assetId): ?array
{
    $attachmentId = apersite_theme_attachment_id_for_asset($assetId);
    if ($attachmentId < 1) {
        return null;
    }

    $mediaType = (string) get_post_meta($attachmentId, '_aper_media_type', true);
    if (! in_array($mediaType, array('image', 'video'), true)) {
        return null;
    }

    $mediaUrl = wp_get_attachment_url($attachmentId);
    if (! is_string($mediaUrl) || $mediaUrl === '') {
        return null;
    }

    $posterUrl = '';
    if ($mediaType === 'video') {
        $posterAssetId = (string) get_post_meta($attachmentId, '_aper_poster_asset_id', true);
        $posterId = apersite_theme_attachment_id_for_asset($posterAssetId);
        if ($posterId > 0) {
            $resolvedPosterUrl = wp_get_attachment_url($posterId);
            if (is_string($resolvedPosterUrl)) {
                $posterUrl = $resolvedPosterUrl;
            }
        }
    }

    return array(
        'asset_id' => $assetId,
        'attachment_id' => $attachmentId,
        'media_type' => $mediaType,
        'mime_type' => (string) get_post_mime_type($attachmentId),
        'url' => $mediaUrl,
        'poster_url' => $posterUrl,
        'title' => get_the_title($attachmentId),
        'caption' => apersite_normalize_caption(wp_get_attachment_caption($attachmentId)),
        'location' => (string) get_post_meta($attachmentId, '_aper_location', true),
        'alt' => (string) get_post_meta($attachmentId, '_wp_attachment_image_alt', true),
        'width' => max(1, (int) get_post_meta($attachmentId, '_aper_width', true)),
        'height' => max(1, (int) get_post_meta($attachmentId, '_aper_height', true)),
    );
}

/**
 * Return an album's canonical media list in its explicit stored order.
 *
 * Invalid or unresolved entries fail closed and never fall back to filename,
 * GUID or attachment creation order.
 *
 * @return array<int, array<string, int|string>>
 */
function apersite_theme_album_items(int $albumId): array
{
    $encodedOrder = (string) get_post_meta($albumId, '_aper_ordered_asset_ids', true);
    if ($encodedOrder === '') {
        return array();
    }

    $assetIds = json_decode($encodedOrder, true);
    if (! is_array($assetIds)) {
        return array();
    }

    $items = array();
    $seen = array();
    foreach ($assetIds as $assetId) {
        if (! is_string($assetId) || isset($seen[$assetId])) {
            continue;
        }
        $seen[$assetId] = true;
        $item = apersite_theme_media_item($assetId);
        if ($item !== null) {
            $items[] = $item;
        }
    }

    return $items;
}

/**
 * Return the explicit homepage selection, with the historical album-cover
 * query retained only as a compatibility fallback for environments that have
 * not configured the canonical option yet.
 *
 * @return array<int, array<string, int|string>>
 */
function apersite_theme_home_items(): array
{
    $configured = get_option('apersite_home_featured_items', array());
    if (is_array($configured) && $configured !== array()) {
        $items = array();
        $seen = array();
        foreach ($configured as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $assetId = strtolower(trim((string) ($entry['asset_id'] ?? '')));
            if (! preg_match('/^[a-f0-9]{64}$/', $assetId) || isset($seen[$assetId])) {
                continue;
            }
            $seen[$assetId] = true;
            $media = apersite_theme_media_item($assetId);
            if ($media === null) {
                continue;
            }
            $albumSlug = sanitize_title((string) ($entry['album_slug'] ?? ''));
            $album = $albumSlug !== '' ? get_page_by_path($albumSlug, OBJECT, 'album') : null;
            $media['album_id'] = $album instanceof WP_Post ? (int) $album->ID : 0;
            $media['permalink'] = $album instanceof WP_Post ? get_permalink($album) : home_url('/');
            $items[] = $media;
        }

        return apply_filters('apersite_home_featured_items', $items);
    }

    $queryArgs = array(
        'post_type' => 'album',
        'post_status' => 'publish',
        'posts_per_page' => 8,
        'orderby' => array('menu_order' => 'ASC', 'date' => 'DESC', 'ID' => 'ASC'),
        'no_found_rows' => true,
    );

    /**
     * Filters the compatibility homepage query used only when no explicit
     * selection has been configured.
     *
     * @param array<string, mixed> $queryArgs
     */
    $queryArgs = apply_filters('apersite_home_featured_query_args', $queryArgs);
    $query = new WP_Query($queryArgs);
    $items = array();

    foreach ($query->posts as $album) {
        $coverAssetId = (string) get_post_meta($album->ID, '_aper_cover_asset_id', true);
        $attachmentId = apersite_theme_attachment_id_for_asset($coverAssetId);
        if ($attachmentId < 1) {
            continue;
        }

        $mediaType = (string) get_post_meta($attachmentId, '_aper_media_type', true);
        if ($mediaType === 'video') {
            $posterAssetId = (string) get_post_meta($attachmentId, '_aper_poster_asset_id', true);
            $posterId = apersite_theme_attachment_id_for_asset($posterAssetId);
            if ($posterId > 0) {
                $attachmentId = $posterId;
            }
        }

        $mediaUrl = wp_get_attachment_url($attachmentId);
        if (! is_string($mediaUrl) || $mediaUrl === '') {
            continue;
        }

        $items[] = array(
            'album_id' => (int) $album->ID,
            // R12 W2: lets the homepage "全文" link open L2 on the cover asset.
            'asset_id' => strtolower(trim($coverAssetId)),
            'attachment_id' => $attachmentId,
            'url' => $mediaUrl,
            'permalink' => get_permalink($album),
            'title' => get_the_title($attachmentId) ?: get_the_title($album),
            'caption' => apersite_normalize_caption(wp_get_attachment_caption($attachmentId)),
            'location' => (string) get_post_meta($attachmentId, '_aper_location', true),
            'alt' => (string) get_post_meta($attachmentId, '_wp_attachment_image_alt', true),
            'width' => max(1, (int) get_post_meta($attachmentId, '_aper_width', true)),
            'height' => max(1, (int) get_post_meta($attachmentId, '_aper_height', true)),
        );
    }

    wp_reset_postdata();

    /**
     * Filters final homepage presentation items.
     *
     * @param array<int, array<string, int|string>> $items
     */
    return apply_filters('apersite_home_featured_items', $items);
}

/**
 * Render a taxonomy branch for the no-menu fallback.
 */
function apersite_theme_fallback_taxonomy_branch(string $taxonomy, string $label): void
{
    $terms = get_terms(
        array(
            'taxonomy' => $taxonomy,
            'hide_empty' => false,
            'parent' => 0,
            'number' => 8,
        )
    );
    if (is_wp_error($terms) || $terms === array()) {
        return;
    }
    ?>
    <li class="menu-item menu-item-has-children">
        <a href="<?php echo esc_url(get_post_type_archive_link('album') ?: home_url('/')); ?>">
            <?php echo esc_html($label); ?>
        </a>
        <ul class="sub-menu">
            <?php foreach ($terms as $term) : ?>
                <?php $termUrl = get_term_link($term); ?>
                <?php if (! is_wp_error($termUrl)) : ?>
                    <li class="menu-item"><a href="<?php echo esc_url($termUrl); ?>"><?php echo esc_html($term->name); ?></a></li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ul>
    </li>
    <?php
}

/**
 * Keep the local fixture navigable when no WordPress menu is assigned.
 *
 * @param array<string, mixed> $args WordPress fallback arguments.
 */
function apersite_theme_primary_menu_fallback(array $args = array()): void
{
    unset($args);
    ?>
    <ul id="primary-menu" class="main-menu">
        <li class="menu-item current-menu-item"><a href="<?php echo esc_url(home_url('/')); ?>"><?php esc_html_e('Home', 'apersite-theme'); ?></a></li>
        <?php apersite_theme_fallback_taxonomy_branch('region', __('Regions', 'apersite-theme')); ?>
        <?php apersite_theme_fallback_taxonomy_branch('album_category', __('Topics', 'apersite-theme')); ?>
        <li class="menu-item"><a href="<?php echo esc_url(get_post_type_archive_link('album') ?: home_url('/')); ?>"><?php esc_html_e('Albums', 'apersite-theme'); ?></a></li>
    </ul>
    <?php
}

/**
 * R12 W1: keep author paragraph breaks but collapse blank-line runs to a single newline.
 */
function apersite_normalize_caption($caption): string
{
    $caption = trim(str_replace(array("\r\n", "\r"), "\n", (string) $caption));
    return (string) preg_replace('/\n[ \t]*(?:\n[ \t]*)+/u', "\n", $caption);
}
