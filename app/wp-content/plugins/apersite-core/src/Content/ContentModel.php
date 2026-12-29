<?php

declare(strict_types=1);

namespace Apersite\Core\Content;

use Apersite\Core\Support\Validator;

final class ContentModel
{
    public const POST_TYPE_ALBUM = 'album';
    public const TAXONOMY_REGION = 'region';
    public const TAXONOMY_TOPIC = 'album_category';

    public static function register(): void
    {
        register_post_type(
            self::POST_TYPE_ALBUM,
            array(
                'labels' => array(
                    'name' => __('Albums', 'apersite-core'),
                    'singular_name' => __('Album', 'apersite-core'),
                ),
                'public' => true,
                'show_in_rest' => true,
                'has_archive' => true,
                'rewrite' => array('slug' => 'album'),
                'supports' => array('title', 'editor', 'author', 'revisions'),
                'menu_icon' => 'dashicons-format-gallery',
            )
        );

        self::registerTaxonomy(self::TAXONOMY_REGION, 'Regions', 'Region', 'region');
        self::registerTaxonomy(self::TAXONOMY_TOPIC, 'Album Topics', 'Album Topic', 'album-category');
        self::registerAlbumMeta();
        self::registerMediaMeta();
    }

    public static function findAttachmentByAssetId(string $assetId): int
    {
        $assetId = Validator::assetId($assetId);
        if ($assetId === '') {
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

    public static function canEditPost(bool $allowed, string $metaKey, int $objectId): bool
    {
        unset($allowed, $metaKey);

        return current_user_can('edit_post', $objectId);
    }

    private static function registerTaxonomy(string $taxonomy, string $plural, string $singular, string $slug): void
    {
        register_taxonomy(
            $taxonomy,
            array(self::POST_TYPE_ALBUM),
            array(
                'labels' => array(
                    'name' => __($plural, 'apersite-core'),
                    'singular_name' => __($singular, 'apersite-core'),
                ),
                'public' => true,
                'hierarchical' => true,
                'show_in_rest' => true,
                'rewrite' => array('slug' => $slug),
            )
        );
    }

    private static function registerAlbumMeta(): void
    {
        self::registerPostMeta(self::POST_TYPE_ALBUM, '_aper_cover_asset_id', 'string', array(Validator::class, 'assetId'));
        self::registerPostMeta(self::POST_TYPE_ALBUM, '_aper_ordered_asset_ids', 'string', array(Validator::class, 'canonicalAssetList'));
        self::registerPostMeta(self::POST_TYPE_ALBUM, '_aper_fixture_id', 'string', 'sanitize_key');
        self::registerPostMeta(self::POST_TYPE_ALBUM, '_aper_fixture_ref', 'string', 'sanitize_key');
    }

    private static function registerMediaMeta(): void
    {
        self::registerPostMeta('attachment', '_aper_asset_id', 'string', array(Validator::class, 'assetId'));
        self::registerPostMeta('attachment', '_aper_source_filename', 'string', array(Validator::class, 'sourceFilename'));
        self::registerPostMeta('attachment', '_aper_source_sha256', 'string', array(Validator::class, 'assetId'));
        self::registerPostMeta('attachment', '_aper_delivery_sha256', 'string', array(Validator::class, 'assetId'));
        self::registerPostMeta('attachment', '_aper_media_type', 'string', array(Validator::class, 'mediaType'));
        self::registerPostMeta('attachment', '_aper_location', 'string', 'sanitize_text_field');
        self::registerPostMeta('attachment', '_aper_width', 'integer', array(Validator::class, 'positiveInteger'));
        self::registerPostMeta('attachment', '_aper_height', 'integer', array(Validator::class, 'positiveInteger'));
        self::registerPostMeta('attachment', '_aper_format', 'string', array(Validator::class, 'format'));
        self::registerPostMeta('attachment', '_aper_poster_asset_id', 'string', array(Validator::class, 'assetId'));
        self::registerPostMeta('attachment', '_aper_storage_key', 'string', array(Validator::class, 'storageKey'));
        self::registerPostMeta('attachment', '_aper_fixture_id', 'string', 'sanitize_key');
        self::registerPostMeta('attachment', '_aper_fixture_ref', 'string', 'sanitize_key');
    }

    private static function registerPostMeta(string $postType, string $key, string $type, callable|string $sanitize): void
    {
        register_post_meta(
            $postType,
            $key,
            array(
                'type' => $type,
                'single' => true,
                'default' => $type === 'integer' ? 0 : '',
                'sanitize_callback' => $sanitize,
                'auth_callback' => array(self::class, 'canEditPost'),
                'show_in_rest' => false,
            )
        );
    }
}
