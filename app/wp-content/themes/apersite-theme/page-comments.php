<?php
/**
 * Stable aggregate comments page.
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

get_header();
?>
<main id="primary" class="comments-page" data-comments-page>
    <header class="comments-page__heading">
        <p class="comments-page__eyebrow"><?php esc_html_e('Community notes', 'apersite-theme'); ?></p>
        <h1><?php esc_html_e('说两句', 'apersite-theme'); ?></h1>
        <p><?php esc_html_e('图片评论与全站留言按服务器时间从新到旧显示。', 'apersite-theme'); ?></p>
    </header>

    <section class="comments-page__composer" aria-labelledby="site-comment-title">
        <h2 id="site-comment-title"><?php esc_html_e('留下全站留言', 'apersite-theme'); ?></h2>
        <form class="comment-form" data-comment-form data-comment-scope="site" novalidate>
            <input type="hidden" name="reply_to_comment_id" value="">
            <input type="hidden" name="form_started_at" value="">
            <div class="comment-form__honeypot" aria-hidden="true">
                <label>Website <input name="website" type="text" tabindex="-1" autocomplete="off"></label>
            </div>
            <p class="comment-form__reply" data-comment-reply hidden></p>
            <label><?php esc_html_e('Name', 'apersite-theme'); ?><input name="name" maxlength="40" required autocomplete="name"></label>
            <label><?php esc_html_e('Comment', 'apersite-theme'); ?><textarea name="comment" maxlength="1000" rows="5" required></textarea></label>
            <p class="comment-form__warning"><?php esc_html_e('保存后不可自行删除。仅支持纯文字和 emoji，URL 不会自动变成链接。', 'apersite-theme'); ?></p>
            <button class="comment-form__submit" type="submit"><?php esc_html_e('Submit', 'apersite-theme'); ?></button>
            <p class="comment-status" data-comment-status role="status"></p>
        </form>
    </section>

    <section class="comments-page__stream" aria-labelledby="comment-stream-title">
        <h2 id="comment-stream-title"><?php esc_html_e('全部留言', 'apersite-theme'); ?></h2>
        <ol class="comment-list comment-list--aggregate" data-comment-list></ol>
        <button class="comments-page__more" type="button" data-comments-more hidden><?php esc_html_e('Load more', 'apersite-theme'); ?></button>
    </section>
</main>
<?php get_footer(); ?>
