<?php

declare(strict_types=1);

namespace Apersite\Core\Admin;

use Apersite\Core\Content\ContentModel;
use Apersite\Core\Content\HomeSelection;
use Apersite\Core\Support\Validator;

final class EditorialControls
{
    public static function boot(): void
    {
        add_action('add_meta_boxes_' . ContentModel::POST_TYPE_ALBUM, array(self::class, 'addAlbumMetaBox'));
        add_action('save_post_' . ContentModel::POST_TYPE_ALBUM, array(self::class, 'saveAlbum'), 10, 2);
        add_action('admin_menu', array(self::class, 'addHomepagePage'));
        add_action('admin_post_apersite_save_home_selection', array(self::class, 'saveHomepage'));
        add_filter('attachment_fields_to_edit', array(self::class, 'attachmentFields'), 10, 2);
        add_filter('attachment_fields_to_save', array(self::class, 'saveAttachmentFields'), 10, 2);
    }

    public static function addAlbumMetaBox(): void
    {
        add_meta_box(
            'apersite-album-media',
            __('Apersite cover and ordered media', 'apersite-core'),
            array(self::class, 'renderAlbumMetaBox'),
            ContentModel::POST_TYPE_ALBUM,
            'normal',
            'high'
        );
    }

    public static function renderAlbumMetaBox(\WP_Post $post): void
    {
        wp_nonce_field('apersite_album_media_' . $post->ID, 'apersite_album_media_nonce');
        $ordered = self::decodeAssetList((string) get_post_meta($post->ID, '_aper_ordered_asset_ids', true));
        $cover = Validator::assetId(get_post_meta($post->ID, '_aper_cover_asset_id', true));
        self::renderMediaTable(self::orderedMedia($ordered), $ordered, $cover, array());
        echo '<p class="description">' . esc_html__('Select each media item once, set explicit numeric order, and choose one selected item as the cover. The saved relationship uses asset_id, not attachment ID or URL.', 'apersite-core') . '</p>';
    }

    public static function saveAlbum(int $postId, \WP_Post $post): void
    {
        if (
            $post->post_type !== ContentModel::POST_TYPE_ALBUM
            || wp_is_post_autosave($postId)
            || wp_is_post_revision($postId)
            || ! current_user_can('edit_post', $postId)
        ) {
            return;
        }
        $nonce = isset($_POST['apersite_album_media_nonce']) ? sanitize_text_field(wp_unslash($_POST['apersite_album_media_nonce'])) : '';
        if ($nonce === '' || ! wp_verify_nonce($nonce, 'apersite_album_media_' . $postId)) {
            return;
        }

        $selected = self::postedAssetOrder($_POST['apersite_media_selected'] ?? array(), $_POST['apersite_media_order'] ?? array());
        if ($selected === array()) {
            delete_post_meta($postId, '_aper_ordered_asset_ids');
            delete_post_meta($postId, '_aper_cover_asset_id');
            return;
        }

        $cover = Validator::assetId(isset($_POST['apersite_album_cover']) ? wp_unslash($_POST['apersite_album_cover']) : '');
        if ($cover === '' || ! in_array($cover, $selected, true)) {
            $cover = $selected[0];
        }
        update_post_meta($postId, '_aper_ordered_asset_ids', Validator::canonicalAssetList($selected));
        update_post_meta($postId, '_aper_cover_asset_id', $cover);
    }

    public static function addHomepagePage(): void
    {
        add_submenu_page(
            'edit.php?post_type=' . ContentModel::POST_TYPE_ALBUM,
            __('Homepage selection', 'apersite-core'),
            __('Homepage selection', 'apersite-core'),
            'edit_others_posts',
            'apersite-homepage-selection',
            array(self::class, 'renderHomepagePage')
        );
    }

    public static function renderHomepagePage(): void
    {
        if (! current_user_can('edit_others_posts')) {
            wp_die(esc_html__('You are not allowed to edit the homepage selection.', 'apersite-core'));
        }
        $selection = HomeSelection::get();
        $ordered = array_column($selection, 'asset_id');
        $destinations = array();
        foreach ($selection as $item) {
            $destinations[$item['asset_id']] = $item['album_slug'];
        }
        $saved = isset($_GET['apersite_saved']) && sanitize_key(wp_unslash($_GET['apersite_saved'])) === '1';
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Homepage selection', 'apersite-core'); ?></h1>
            <?php if ($saved) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Homepage selection saved.', 'apersite-core'); ?></p></div>
            <?php endif; ?>
            <p><?php esc_html_e('The homepage references the same canonical attachments used by Albums. Selecting an item here never creates a duplicate media file.', 'apersite-core'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="apersite_save_home_selection">
                <?php wp_nonce_field('apersite_save_home_selection'); ?>
                <?php self::renderMediaTable(self::orderedMedia($ordered), $ordered, '', $destinations, true); ?>
                <?php submit_button(__('Save homepage selection', 'apersite-core')); ?>
            </form>
        </div>
        <?php
    }

    public static function saveHomepage(): void
    {
        if (! current_user_can('edit_others_posts')) {
            wp_die(esc_html__('You are not allowed to edit the homepage selection.', 'apersite-core'), '', array('response' => 403));
        }
        check_admin_referer('apersite_save_home_selection');
        $selected = self::postedAssetOrder($_POST['apersite_media_selected'] ?? array(), $_POST['apersite_media_order'] ?? array());
        $postedDestinations = isset($_POST['apersite_home_album']) && is_array($_POST['apersite_home_album'])
            ? wp_unslash($_POST['apersite_home_album'])
            : array();
        $items = array();
        foreach ($selected as $assetId) {
            $albumSlug = sanitize_title((string) ($postedDestinations[$assetId] ?? ''));
            if ($albumSlug !== '' && ! (get_page_by_path($albumSlug, OBJECT, ContentModel::POST_TYPE_ALBUM) instanceof \WP_Post)) {
                wp_die(esc_html__('A selected destination Album does not exist.', 'apersite-core'), '', array('response' => 400));
            }
            $items[] = array('asset_id' => $assetId, 'album_slug' => $albumSlug);
        }
        if (! HomeSelection::update($items) && HomeSelection::get() !== $items) {
            wp_die(esc_html__('Unable to save the homepage selection.', 'apersite-core'), '', array('response' => 500));
        }
        wp_safe_redirect(add_query_arg(array(
            'post_type' => ContentModel::POST_TYPE_ALBUM,
            'page' => 'apersite-homepage-selection',
            'apersite_saved' => '1',
        ), admin_url('edit.php')));
        exit;
    }

    /**
     * @param array<string, array<string, mixed>> $fields
     * @return array<string, array<string, mixed>>
     */
    public static function attachmentFields(array $fields, \WP_Post $attachment): array
    {
        if (current_user_can('edit_post', $attachment->ID)) {
            $location = (string) get_post_meta($attachment->ID, '_aper_location', true);
            $name = 'attachments[' . (int) $attachment->ID . ']';
            $fields['apersite_location'] = array(
                'label' => __('Location', 'apersite-core'),
                'input' => 'html',
                'html' => '<input type="text" name="' . $name . '[apersite_location]" value="' . esc_attr($location) . '">'
                    . '<input type="hidden" name="' . $name . '[apersite_location_nonce]" value="'
                    . esc_attr(wp_create_nonce('apersite_attachment_location_' . $attachment->ID)) . '">',
                'helps' => __('Optional place or landmark. Leave empty to use an existing title suffix on the homepage.', 'apersite-core'),
            );
        }
        $assetId = Validator::assetId(get_post_meta($attachment->ID, '_aper_asset_id', true));
        if ($assetId === '') {
            return $fields;
        }
        $source = (string) get_post_meta($attachment->ID, '_aper_source_filename', true);
        $storageKey = (string) get_post_meta($attachment->ID, '_aper_storage_key', true);
        $fields['apersite_asset_identity'] = array(
            'label' => __('Apersite identity', 'apersite-core'),
            'input' => 'html',
            'html' => '<code style="word-break:break-all">' . esc_html($assetId) . '</code><br><span>' . esc_html($source) . '</span><br><code>' . esc_html($storageKey) . '</code>',
            'helps' => __('Read-only cross-environment identity, source filename, and provider-neutral storage key.', 'apersite-core'),
        );
        if ((string) get_post_meta($attachment->ID, '_aper_media_type', true) === 'video') {
            $current = Validator::assetId(get_post_meta($attachment->ID, '_aper_poster_asset_id', true));
            $html = '<select name="attachments[' . (int) $attachment->ID . '][apersite_poster_asset_id]">';
            $html .= '<option value="">' . esc_html__('No poster', 'apersite-core') . '</option>';
            foreach (self::mediaAttachments('image') as $image) {
                $candidate = Validator::assetId(get_post_meta($image->ID, '_aper_asset_id', true));
                $html .= '<option value="' . esc_attr($candidate) . '"' . selected($current, $candidate, false) . '>' . esc_html($image->post_title . ' — ' . substr($candidate, 0, 12)) . '</option>';
            }
            $html .= '</select>';
            $fields['apersite_poster_asset_id'] = array(
                'label' => __('Video poster', 'apersite-core'),
                'input' => 'html',
                'html' => $html,
                'helps' => __('Choose a separate canonical image attachment. Automatic frame extraction is intentionally unsupported.', 'apersite-core'),
            );
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $attachment
     * @return array<string, mixed>
     */
    public static function saveAttachmentFields(array $post, array $attachment): array
    {
        $attachmentId = (int) ($post['ID'] ?? 0);
        if ($attachmentId < 1 || ! current_user_can('edit_post', $attachmentId)) {
            return $post;
        }
        // WordPress validates its attachment-save nonce before this filter. A
        // field-scoped nonce also protects direct calls and partial form saves.
        if (array_key_exists('apersite_location', $attachment)) {
            $nonce = $attachment['apersite_location_nonce'] ?? '';
            if (! is_string($nonce) || ! wp_verify_nonce(wp_unslash($nonce), 'apersite_attachment_location_' . $attachmentId)) {
                $post['errors']['apersite_location']['errors'][] = __('Location could not be saved. Reload the attachment and try again.', 'apersite-core');
                return $post;
            }
            if (! is_string($attachment['apersite_location'])) {
                $post['errors']['apersite_location']['errors'][] = __('Location must be plain text.', 'apersite-core');
                return $post;
            }
            $location = sanitize_text_field(wp_unslash($attachment['apersite_location']));
            if ($location === '') {
                delete_post_meta($attachmentId, '_aper_location');
            } else {
                update_post_meta($attachmentId, '_aper_location', wp_slash($location));
            }
        }
        if (! array_key_exists('apersite_poster_asset_id', $attachment)
            || (string) get_post_meta($attachmentId, '_aper_media_type', true) !== 'video') {
            return $post;
        }
        $poster = Validator::assetId($attachment['apersite_poster_asset_id'] ?? '');
        if ($poster === '') {
            delete_post_meta($attachmentId, '_aper_poster_asset_id');
            return $post;
        }
        $posterId = ContentModel::findAttachmentByAssetId($poster);
        if ($posterId < 1 || (string) get_post_meta($posterId, '_aper_media_type', true) !== 'image') {
            $post['errors']['apersite_poster_asset_id']['errors'][] = __('Poster must reference one canonical image attachment.', 'apersite-core');
            return $post;
        }
        update_post_meta($attachmentId, '_aper_poster_asset_id', $poster);

        return $post;
    }

    /**
     * @param array<int, \WP_Post> $media
     * @param array<int, string> $ordered
     * @param array<string, string> $destinations
     */
    private static function renderMediaTable(array $media, array $ordered, string $cover, array $destinations, bool $homepage = false): void
    {
        $albums = $homepage ? get_posts(array(
            'post_type' => ContentModel::POST_TYPE_ALBUM,
            'post_status' => array('publish', 'draft', 'private'),
            'posts_per_page' => -1,
            'orderby' => array('title' => 'ASC', 'ID' => 'ASC'),
        )) : array();
        $positions = array_flip($ordered);
        if ($media === array()) {
            echo '<p>' . esc_html__('No canonical media attachments are available.', 'apersite-core') . '</p>';
            return;
        }
        ?>
        <table class="widefat striped">
            <thead><tr>
                <th><?php esc_html_e('Use', 'apersite-core'); ?></th>
                <th><?php esc_html_e('Order', 'apersite-core'); ?></th>
                <?php if (! $homepage) : ?><th><?php esc_html_e('Cover', 'apersite-core'); ?></th><?php endif; ?>
                <th><?php esc_html_e('Media', 'apersite-core'); ?></th>
                <th><?php esc_html_e('Type / asset_id', 'apersite-core'); ?></th>
                <?php if ($homepage) : ?><th><?php esc_html_e('Open Album', 'apersite-core'); ?></th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($media as $attachment) : ?>
                <?php
                $assetId = Validator::assetId(get_post_meta($attachment->ID, '_aper_asset_id', true));
                $selected = isset($positions[$assetId]);
                $position = $selected ? ((int) $positions[$assetId] + 1) : 999;
                ?>
                <tr>
                    <td><input type="checkbox" name="apersite_media_selected[]" value="<?php echo esc_attr($assetId); ?>" <?php checked($selected); ?>></td>
                    <td><input type="number" min="1" max="1000" name="apersite_media_order[<?php echo esc_attr($assetId); ?>]" value="<?php echo esc_attr((string) $position); ?>" style="width:5.5rem"></td>
                    <?php if (! $homepage) : ?><td><input type="radio" name="apersite_album_cover" value="<?php echo esc_attr($assetId); ?>" <?php checked($cover, $assetId); ?>></td><?php endif; ?>
                    <td><strong><?php echo esc_html($attachment->post_title); ?></strong><br><span><?php echo esc_html(wp_get_attachment_caption($attachment->ID)); ?></span></td>
                    <td><?php echo esc_html((string) get_post_meta($attachment->ID, '_aper_media_type', true)); ?><br><code><?php echo esc_html(substr($assetId, 0, 16)); ?>…</code></td>
                    <?php if ($homepage) : ?>
                        <td><select name="apersite_home_album[<?php echo esc_attr($assetId); ?>]">
                            <option value=""><?php esc_html_e('Homepage only', 'apersite-core'); ?></option>
                            <?php foreach ($albums as $album) : ?>
                                <option value="<?php echo esc_attr($album->post_name); ?>" <?php selected($destinations[$assetId] ?? '', $album->post_name); ?>><?php echo esc_html($album->post_title); ?></option>
                            <?php endforeach; ?>
                        </select></td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /** @param array<int, string> $ordered @return array<int, \WP_Post> */
    private static function orderedMedia(array $ordered): array
    {
        $media = self::mediaAttachments();
        $positions = array_flip($ordered);
        usort($media, static function (\WP_Post $left, \WP_Post $right) use ($positions): int {
            $leftAsset = (string) get_post_meta($left->ID, '_aper_asset_id', true);
            $rightAsset = (string) get_post_meta($right->ID, '_aper_asset_id', true);
            $leftPosition = $positions[$leftAsset] ?? PHP_INT_MAX;
            $rightPosition = $positions[$rightAsset] ?? PHP_INT_MAX;
            return $leftPosition === $rightPosition
                ? strnatcasecmp($left->post_title, $right->post_title)
                : $leftPosition <=> $rightPosition;
        });

        return $media;
    }

    /** @return array<int, \WP_Post> */
    private static function mediaAttachments(string $mediaType = ''): array
    {
        $metaQuery = array(array('key' => '_aper_asset_id', 'compare' => 'EXISTS'));
        if ($mediaType !== '') {
            $metaQuery[] = array('key' => '_aper_media_type', 'value' => $mediaType);
        }
        return get_posts(array(
            'post_type' => 'attachment',
            'post_status' => 'any',
            'posts_per_page' => -1,
            'orderby' => array('title' => 'ASC', 'ID' => 'ASC'),
            'meta_query' => $metaQuery,
        ));
    }

    /** @return array<int, string> */
    private static function decodeAssetList(string $encoded): array
    {
        $decoded = json_decode($encoded, true);
        if (! is_array($decoded)) {
            return array();
        }
        return array_values(array_filter($decoded, static fn (mixed $value): bool => Validator::assetId($value) !== ''));
    }

    /** @return array<int, string> */
    private static function postedAssetOrder(mixed $selected, mixed $orders): array
    {
        $selected = is_array($selected) ? wp_unslash($selected) : array();
        $orders = is_array($orders) ? wp_unslash($orders) : array();
        $valid = array();
        foreach ($selected as $index => $candidate) {
            $assetId = Validator::assetId($candidate);
            if ($assetId === '' || isset($valid[$assetId]) || ContentModel::findAttachmentByAssetId($assetId) < 1) {
                continue;
            }
            $valid[$assetId] = array(
                'asset_id' => $assetId,
                'order' => max(1, min(1000, absint($orders[$assetId] ?? 999))),
                'index' => (int) $index,
            );
        }
        uasort($valid, static fn (array $left, array $right): int => $left['order'] === $right['order']
            ? $left['index'] <=> $right['index']
            : $left['order'] <=> $right['order']);

        return array_column(array_values($valid), 'asset_id');
    }
}
