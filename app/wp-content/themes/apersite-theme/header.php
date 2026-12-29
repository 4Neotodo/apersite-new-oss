<?php
/**
 * Site header and primary navigation.
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="aper-page-navigation" content="1">
    <meta name="aper-site-root" content="<?php echo esc_url(home_url('/')); ?>">
    <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<a class="skip-link" href="#primary"><?php esc_html_e('Skip to content', 'apersite-theme'); ?></a>
<header class="site-header" data-site-header>
    <?php apersite_theme_logo(); ?>
    <button class="nav-toggle" type="button" aria-expanded="false" aria-controls="primary-menu" data-nav-toggle>
        <span class="nav-toggle__label"><?php esc_html_e('Menu', 'apersite-theme'); ?></span>
        <span class="nav-toggle__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" width="24" height="24" focusable="false">
                <path d="M4 7h16M4 12h16M4 17h16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
            </svg>
        </span>
    </button>
    <nav class="main-nav" aria-label="<?php esc_attr_e('Primary navigation', 'apersite-theme'); ?>" data-primary-nav>
        <?php
        $homeUrl = home_url('/');
        $homeItem = '<li class="menu-item menu-item-home"><a class="menu-home-link" href="' . esc_url($homeUrl) . '"'
            . (is_front_page() ? ' aria-current="page"' : '') . '><span class="nav-link-label">THICK LIFE</span></a></li>';
        $hasHomeItem = false;
        // Keep the fixed home entry in the rendered header without editing the
        // saved WordPress menu. Reuse an existing home link when one is assigned.
        $prepareItems = static function (array $items, object $args) use ($homeUrl, &$hasHomeItem): array {
            if (empty($args->aper_header_navigation)) {
                return $items;
            }
            foreach ($items as $index => $item) {
                if ((int) $item->menu_item_parent !== 0 || untrailingslashit((string) $item->url) !== untrailingslashit($homeUrl)) {
                    continue;
                }
                $home = clone $item;
                $home->title = 'THICK LIFE';
                $home->classes[] = 'menu-item-home';
                unset($items[$index]);
                array_unshift($items, $home);
                $hasHomeItem = true;
                break;
            }
            return $items;
        };
        $prependHome = static function (string $items, object $args) use ($homeItem, &$hasHomeItem): string {
            return ! empty($args->aper_header_navigation) && ! $hasHomeItem ? $homeItem . $items : $items;
        };
        add_filter('wp_nav_menu_objects', $prepareItems, 10, 2);
        add_filter('wp_nav_menu_items', $prependHome, 10, 2);
        try {
        wp_nav_menu(
            array(
                'theme_location' => 'primary',
                'aper_header_navigation' => true,
                'container' => false,
                'menu_id' => 'primary-menu',
                'menu_class' => 'main-menu',
                'depth' => 3,
                'link_before' => '<span class="nav-link-label">',
                'link_after' => '</span>',
                'fallback_cb' => static function () use ($homeItem): void {
                    echo '<ul id="primary-menu" class="main-menu">' . $homeItem;
                    apersite_theme_fallback_taxonomy_branch('region', __('Regions', 'apersite-theme'));
                    apersite_theme_fallback_taxonomy_branch('album_category', __('Topics', 'apersite-theme'));
                    echo '<li class="menu-item"><a href="' . esc_url(get_post_type_archive_link('album') ?: home_url('/')) . '"'
                        . (is_post_type_archive('album') ? ' aria-current="page"' : '') . '><span class="nav-link-label">'
                        . esc_html__('Albums', 'apersite-theme') . '</span></a></li></ul>';
                },
            )
        );
        } finally {
            remove_filter('wp_nav_menu_objects', $prepareItems, 10);
            remove_filter('wp_nav_menu_items', $prependHome, 10);
        }
        ?>
    </nav>
</header>
<div class="header-separator" aria-hidden="true"></div>
