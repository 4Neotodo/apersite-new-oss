<?php
/**
 * About: what the site is, how it was built, and the font licence notice.
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

get_header();
?>
<main id="primary" class="about-page" data-about-page>
    <header class="about-page__heading">
        <p class="about-page__eyebrow">About</p>
        <h1><?php esc_html_e('关于本站', 'apersite-theme'); ?></h1>
    </header>

    <section class="about-page__section" aria-labelledby="about-photos">
        <h2 id="about-photos"><?php esc_html_e('照片', 'apersite-theme'); ?></h2>
        <p><?php esc_html_e('初始演示图像为合成占位内容；实际发布的照片及其说明应由站点维护者确认权利与授权。', 'apersite-theme'); ?></p>
    </section>

    <section class="about-page__section" aria-labelledby="about-features">
        <h2 id="about-features"><?php esc_html_e('功能', 'apersite-theme'); ?></h2>
        <ul>
            <li><?php esc_html_e('首页精选轮播，作品与配文成组呈现。', 'apersite-theme'); ?></li>
            <li><?php esc_html_e('按相册浏览：相片墙 → 相册轮播 → 全屏欣赏，可直接分享到某一张作品的链接。', 'apersite-theme'); ?></li>
            <li><?php esc_html_e('全屏时配文以灰带贴在作品下方，长文可在带内滚动。', 'apersite-theme'); ?></li>
            <li><?php esc_html_e('站内背景音乐在切换页面时不中断。', 'apersite-theme'); ?></li>
            <li><?php esc_html_e('每张作品都可以“说两句”，也可以在全站留言。', 'apersite-theme'); ?></li>
            <li><?php esc_html_e('手机、平板、桌面到 4K 屏幕自适应；触屏左右划动切换作品。', 'apersite-theme'); ?></li>
        </ul>
    </section>

    <section class="about-page__section" aria-labelledby="about-build">
        <h2 id="about-build"><?php esc_html_e('开发', 'apersite-theme'); ?></h2>
        <p><?php esc_html_e('本项目为摄影作品展示框架，by Aper。', 'apersite-theme'); ?></p>
    </section>

    <section class="about-page__section" aria-labelledby="about-font">
        <h2 id="about-font"><?php esc_html_e('字体', 'apersite-theme'); ?></h2>
        <p>
            <?php esc_html_e('本站正文字体为「繁Think黑 FanThinkGrotesk」，基于 IBM Plex Sans TC 制作，遵循', 'apersite-theme'); ?>
            <a href="<?php echo esc_url(get_template_directory_uri() . '/assets/fonts/fanthink/LICENSE.txt'); ?>">SIL Open Font License 1.1</a>
            <?php esc_html_e('授权。', 'apersite-theme'); ?>
        </p>
    </section>
</main>
<?php
get_footer();
