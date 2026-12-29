<?php
/**
 * Site footer.
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}
?>
<div class="footer-separator" aria-hidden="true"></div>
<footer class="site-footer" data-site-footer>
    <nav class="social-links" aria-label="<?php esc_attr_e('Social and community links', 'apersite-theme'); ?>">
        <a href="<?php echo esc_url(home_url('/about/')); ?>"><?php esc_html_e('About', 'apersite-theme'); ?></a>
        <a href="<?php echo esc_url(home_url('/comments/')); ?>"><?php esc_html_e('说两句', 'apersite-theme'); ?></a>
    </nav>
    <p class="copyright">&copy; <?php echo esc_html(wp_date('Y')); ?> <?php echo esc_html(get_bloginfo('name')); ?><br><span class="aper-project-credit"><?php esc_html_e('by Aper', 'apersite-theme'); ?></span></p>
</footer>
<?php get_template_part('template-parts/music-player'); ?>
<?php wp_footer(); ?>
</body>
</html>
