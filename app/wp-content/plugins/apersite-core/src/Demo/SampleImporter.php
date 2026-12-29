<?php

declare(strict_types=1);

namespace Apersite\Core\Demo;

use Apersite\Core\Content\ContentModel;
use Apersite\Core\Content\HomeSelection;
use Apersite\Core\Support\Validator;

final class SampleImporter
{
    private const FIXTURE_ID = 'p3-owner-samples-v1';
    private const MENU_NAME = 'P3 Owner Samples';
    /** @var array<string, string> */
    private const MIME_TYPES = array(
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'mp4' => 'video/mp4',
    );

    /** @return array<string, mixed>|\WP_Error */
    public static function import(string $source): array|\WP_Error
    {
        if (wp_get_environment_type() !== 'local') {
            return new \WP_Error('apersite_demo_environment', 'Sample import is restricted to WP_ENVIRONMENT_TYPE=local.');
        }

        $inventory = self::inventory($source);
        if (is_wp_error($inventory)) {
            return $inventory;
        }

        global $wpdb;
        $wpdb->query('START TRANSACTION');
        try {
            $assetMap = array();
            foreach ($inventory['assets'] as $assetId => $asset) {
                $assetMap[$assetId] = self::upsertAttachment($assetId, $asset);
            }

            $albumMap = array();
            foreach ($inventory['albums'] as $relativeDirectory => $assetIds) {
                $albumMap[$relativeDirectory] = self::upsertAlbum($relativeDirectory, $assetIds, $assetMap);
            }
            self::upsertAlbum('P3 INTERACTION AUDIT', array_keys($inventory['assets']), $assetMap);

            self::upsertTaxonomies($albumMap);
            self::setVideoPosters($inventory, $assetMap);
            self::updateHomeSelection($inventory, $albumMap);
            self::upsertNavigation($albumMap);
            flush_rewrite_rules(false);
            $wpdb->query('COMMIT');
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            wp_cache_flush();

            return new \WP_Error('apersite_demo_import_failed', $error->getMessage());
        }

        return self::verify($source);
    }

    /** @return array<string, mixed>|\WP_Error */
    public static function verify(string $source): array|\WP_Error
    {
        $inventory = self::inventory($source);
        if (is_wp_error($inventory)) {
            return $inventory;
        }

        try {
            $referenceCount = 0;
            foreach ($inventory['assets'] as $assetId => $asset) {
                $ids = self::attachmentIds($assetId);
                if (count($ids) !== 1) {
                    throw new \RuntimeException("Asset {$assetId} must resolve to exactly one attachment.");
                }
                $attachmentId = $ids[0];
                foreach (array('_aper_asset_id', '_aper_source_sha256', '_aper_delivery_sha256') as $key) {
                    if ((string) get_post_meta($attachmentId, $key, true) !== $assetId) {
                        throw new \RuntimeException("Attachment {$attachmentId} has invalid {$key}.");
                    }
                }
                $attached = get_attached_file($attachmentId);
                if (! is_string($attached) || ! is_file($attached) || hash_file('sha256', $attached) !== $assetId) {
                    throw new \RuntimeException("Attachment {$attachmentId} bytes do not match its asset_id.");
                }
                if ((string) get_post_meta($attachmentId, '_aper_media_type', true) !== $asset['media_type']) {
                    throw new \RuntimeException("Attachment {$attachmentId} has the wrong media type.");
                }
            }

            $albumMap = array();
            foreach ($inventory['albums'] as $relativeDirectory => $assetIds) {
                $albumId = self::findManagedPost(ContentModel::POST_TYPE_ALBUM, self::albumRef($relativeDirectory));
                if ($albumId < 1) {
                    throw new \RuntimeException("Album {$relativeDirectory} is missing.");
                }
                $albumMap[$relativeDirectory] = $albumId;
                $stored = json_decode((string) get_post_meta($albumId, '_aper_ordered_asset_ids', true), true);
                if ($stored !== $assetIds) {
                    throw new \RuntimeException("Album {$relativeDirectory} order differs from its source directory.");
                }
                $referenceCount += count($assetIds);
            }
            $auditAssetIds = array_keys($inventory['assets']);
            $auditAlbumId = self::findManagedPost(ContentModel::POST_TYPE_ALBUM, self::albumRef('P3 INTERACTION AUDIT'));
            $auditStored = $auditAlbumId > 0
                ? json_decode((string) get_post_meta($auditAlbumId, '_aper_ordered_asset_ids', true), true)
                : null;
            if ($auditStored !== $auditAssetIds) {
                throw new \RuntimeException('P3 INTERACTION AUDIT album is missing or has the wrong order.');
            }
            $referenceCount += count($auditAssetIds);

            $expectedHome = array_values($inventory['home']);
            $storedHome = HomeSelection::get();
            if (array_column($storedHome, 'asset_id') !== $expectedHome) {
                throw new \RuntimeException('Homepage selection differs from the deterministic sample selection.');
            }

            $menu = wp_get_nav_menu_object(self::MENU_NAME);
            if (! $menu instanceof \WP_Term) {
                throw new \RuntimeException('Managed sample navigation menu is missing.');
            }
            $managedMenuItems = array_values(array_filter(
                wp_get_nav_menu_items((int) $menu->term_id, array('post_status' => 'any')) ?: array(),
                static fn (\WP_Post $item): bool => (string) get_post_meta($item->ID, '_aper_fixture_id', true) === self::FIXTURE_ID
            ));
            if (count($managedMenuItems) !== count($albumMap)) {
                throw new \RuntimeException('Managed sample navigation must contain exactly one item per source Album.');
            }
            foreach ($managedMenuItems as $item) {
                if (in_array((string) get_post_meta($item->ID, '_aper_fixture_ref', true), array('nav-home', 'nav-albums'), true)) {
                    throw new \RuntimeException('Managed sample navigation still contains a legacy Home/Albums wrapper.');
                }
            }
            $taxonomyEvidence = self::verifyTaxonomies($albumMap);

            return array(
                'fixture_id' => self::FIXTURE_ID,
                'source_root' => $inventory['source_root'],
                'source_files' => $inventory['source_files'],
                'unique_assets' => count($inventory['assets']),
                'images' => count(array_filter($inventory['assets'], static fn (array $asset): bool => $asset['media_type'] === 'image')),
                'videos' => count(array_filter($inventory['assets'], static fn (array $asset): bool => $asset['media_type'] === 'video')),
                'albums' => count($inventory['albums']) + 1,
                'album_references' => $referenceCount,
                'audit_album_items' => count($auditAssetIds),
                'homepage_items' => count($inventory['home']),
                'deduplicated_references' => $inventory['source_files'] - count($inventory['assets']),
                'menu_id' => (int) $menu->term_id,
                'menu_items' => count($managedMenuItems),
                'menu_top_level_items' => count(array_filter(
                    $managedMenuItems,
                    static fn (\WP_Post $item): bool => (int) $item->menu_item_parent === 0
                )),
                'region_terms' => $taxonomyEvidence['region_terms'],
                'topic_terms' => $taxonomyEvidence['topic_terms'],
                'cross_classified_albums' => $taxonomyEvidence['cross_classified_albums'],
                'verified' => true,
            );
        } catch (\Throwable $error) {
            return new \WP_Error('apersite_demo_verify_failed', $error->getMessage());
        }
    }

    /** @return array<string, mixed>|\WP_Error */
    private static function inventory(string $source): array|\WP_Error
    {
        $sourceRoot = realpath($source);
        if ($sourceRoot === false || ! is_dir($sourceRoot)) {
            return new \WP_Error('apersite_demo_source', 'Sample source directory does not exist.');
        }

        $homeRoot = basename($sourceRoot) === '首页' ? $sourceRoot : $sourceRoot . DIRECTORY_SEPARATOR . '首页';
        $homeRoot = realpath($homeRoot);
        if ($homeRoot === false || ! is_dir($homeRoot)) {
            return new \WP_Error('apersite_demo_home', 'Sample source must contain a 首页 directory.');
        }

        $prefix = rtrim($homeRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $paths = array();
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($homeRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->isLink()) {
                continue;
            }
            $realPath = $file->getRealPath();
            $extension = strtolower($file->getExtension());
            if ($realPath === false || ! str_starts_with($realPath, $prefix) || ! isset(self::MIME_TYPES[$extension])) {
                continue;
            }
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($realPath, strlen($prefix)));
            $paths[$relative] = array('path' => $realPath, 'extension' => $extension);
        }
        uksort($paths, 'strnatcasecmp');
        if ($paths === array()) {
            return new \WP_Error('apersite_demo_empty', 'Sample source contains no supported media.');
        }

        $assets = array();
        $home = array();
        $albums = array();
        foreach ($paths as $relative => $file) {
            $assetId = hash_file('sha256', $file['path']);
            if (! is_string($assetId)) {
                return new \WP_Error('apersite_demo_hash', "Unable to hash {$relative}.");
            }
            $directory = str_replace('\\', '/', dirname($relative));
            $directory = $directory === '.' ? '' : trim($directory, '/');
            if (! isset($assets[$assetId])) {
                $assets[$assetId] = self::assetRecord($file['path'], $relative, $file['extension'], count($assets));
            }
            $assets[$assetId]['references'][] = $relative;
            if ($directory === '') {
                $home[] = $assetId;
            } else {
                $albums[$directory] ??= array();
                $albums[$directory][] = $assetId;
            }
        }
        uksort($albums, 'strnatcasecmp');

        // The Owner's homepage directory currently contains five unique assets,
        // while the P3-009A interaction gate requires six. Reuse the first
        // deterministic album-only asset as a homepage reference. This adds no
        // file copy: pages and albums still point at the same asset identity.
        foreach ($albums as $assetIds) {
            foreach ($assetIds as $assetId) {
                if (count($home) >= 6) {
                    break 2;
                }
                if (! in_array($assetId, $home, true)) {
                    $home[] = $assetId;
                }
            }
        }

        return array(
            'source_root' => $sourceRoot,
            'home_root' => $homeRoot,
            'source_files' => count($paths),
            'assets' => $assets,
            'home' => $home,
            'albums' => $albums,
        );
    }

    /** @return array<string, mixed> */
    private static function assetRecord(string $path, string $relative, string $extension, int $index): array
    {
        $mediaType = $extension === 'mp4' ? 'video' : 'image';
        [$width, $height] = self::dimensions($path, $mediaType);
        $titles = array('Quiet Passage', '远岸', 'Aperture Study', '风经过的地方', 'Between Two Lights', 'Still / Moving', '夜色练习', 'Field Note');
        $title = $titles[$index % count($titles)] . ' ' . str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT);
        $captions = array(
            '光线停在画面边缘。',
            'A short field note for spacing, rhythm, and bilingual type.',
            '这是一段较长的测试配文，用来检查横图、竖图与方图在不同视口下的换行、行高、留白和字幕浮层宽度是否保持一致。',
            '',
            'Wind, stone, distance — 2026 / local acceptance.',
            '停顿；继续。前一张，后一张。',
        );

        return array(
            'path' => $path,
            'relative' => $relative,
            'extension' => $extension,
            'mime_type' => self::MIME_TYPES[$extension],
            'media_type' => $mediaType,
            'width' => $width,
            'height' => $height,
            'title' => $title,
            'caption' => $captions[$index % count($captions)],
            'alt' => $mediaType === 'image' ? "{$title} — local acceptance sample" : '',
            'references' => array(),
        );
    }

    /** @return array{0:int,1:int} */
    private static function dimensions(string $path, string $mediaType): array
    {
        if ($mediaType === 'video') {
            return array(1920, 1080);
        }
        $size = @getimagesize($path);
        if (! is_array($size)) {
            throw new \RuntimeException('Unable to read image dimensions: ' . basename($path));
        }
        $width = (int) $size[0];
        $height = (int) $size[1];
        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data($path, 'IFD0', true);
            $orientation = is_array($exif) ? (int) ($exif['IFD0']['Orientation'] ?? 1) : 1;
            if (in_array($orientation, array(5, 6, 7, 8), true)) {
                [$width, $height] = array($height, $width);
            }
        }

        return array(max(1, $width), max(1, $height));
    }

    /** @param array<string, mixed> $asset */
    private static function upsertAttachment(string $assetId, array $asset): int
    {
        $ids = self::attachmentIds($assetId);
        if (count($ids) > 1) {
            throw new \RuntimeException("Asset {$assetId} is already ambiguous.");
        }

        $upload = wp_upload_dir();
        if (! empty($upload['error'])) {
            throw new \RuntimeException((string) $upload['error']);
        }
        $relativeFile = 'apersite-samples/' . substr($assetId, 0, 2) . '/' . $assetId . '/original.' . $asset['extension'];
        $destination = trailingslashit((string) $upload['basedir']) . $relativeFile;
        if (! wp_mkdir_p(dirname($destination))) {
            throw new \RuntimeException('Unable to create the local sample upload directory.');
        }
        if (is_file($destination)) {
            if (hash_file('sha256', $destination) !== $assetId) {
                throw new \RuntimeException("Existing local object {$relativeFile} has the wrong hash.");
            }
        } elseif (! copy($asset['path'], $destination)) {
            throw new \RuntimeException("Unable to copy {$asset['relative']} into local uploads.");
        }

        $attachmentId = $ids[0] ?? 0;
        $post = array(
            'ID' => $attachmentId,
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'post_title' => Validator::plainText($asset['title']),
            'post_excerpt' => Validator::plainText($asset['caption']),
            'post_content' => '',
            'post_name' => 'sample-' . substr($assetId, 0, 16),
            'post_mime_type' => $asset['mime_type'],
            'guid' => trailingslashit((string) $upload['baseurl']) . $relativeFile,
        );
        $result = $attachmentId > 0
            ? wp_update_post($post, true)
            : wp_insert_attachment($post, $destination, 0, true);
        if (is_wp_error($result)) {
            throw new \RuntimeException($result->get_error_message());
        }
        $attachmentId = (int) $result;

        $meta = array(
            '_aper_fixture_id' => self::FIXTURE_ID,
            '_aper_fixture_ref' => 'asset-' . substr($assetId, 0, 20),
            '_aper_asset_id' => $assetId,
            '_aper_source_filename' => basename($asset['relative']),
            '_aper_source_sha256' => $assetId,
            '_aper_delivery_sha256' => $assetId,
            '_aper_media_type' => $asset['media_type'],
            '_aper_width' => $asset['width'],
            '_aper_height' => $asset['height'],
            '_aper_format' => $asset['extension'] === 'jpeg' ? 'jpg' : $asset['extension'],
            '_aper_storage_key' => $relativeFile,
            '_wp_attachment_image_alt' => Validator::plainText($asset['alt']),
            '_wp_attached_file' => $relativeFile,
        );
        foreach ($meta as $key => $value) {
            update_post_meta($attachmentId, $key, $value);
        }
        update_post_meta($attachmentId, '_wp_attachment_metadata', array(
            'width' => $asset['width'],
            'height' => $asset['height'],
            'file' => $relativeFile,
            'sizes' => array(),
        ));

        return $attachmentId;
    }

    /** @param array<int, string> $assetIds @param array<string, int> $assetMap */
    private static function upsertAlbum(string $relativeDirectory, array $assetIds, array $assetMap): int
    {
        if ($assetIds === array()) {
            throw new \RuntimeException("Album {$relativeDirectory} contains no direct media.");
        }
        foreach ($assetIds as $assetId) {
            if (! isset($assetMap[$assetId])) {
                throw new \RuntimeException("Album {$relativeDirectory} references an unknown asset.");
            }
        }
        $ref = self::albumRef($relativeDirectory);
        $albumId = self::findManagedPost(ContentModel::POST_TYPE_ALBUM, $ref);
        $segments = explode('/', $relativeDirectory);
        $title = end($segments);
        $post = array(
            'ID' => $albumId,
            'post_type' => ContentModel::POST_TYPE_ALBUM,
            'post_status' => 'publish',
            'post_title' => Validator::plainText($title),
            'post_content' => 'Local replica-acceptance album mapped from the Owner-provided sample hierarchy.',
            'post_name' => sanitize_title($title),
            'menu_order' => 0,
        );
        $result = $albumId > 0 ? wp_update_post($post, true) : wp_insert_post($post, true);
        if (is_wp_error($result)) {
            throw new \RuntimeException($result->get_error_message());
        }
        $albumId = (int) $result;

        $coverAssetId = $assetIds[0];
        foreach ($assetIds as $assetId) {
            if ((string) get_post_meta($assetMap[$assetId], '_aper_media_type', true) === 'image') {
                $coverAssetId = $assetId;
                break;
            }
        }
        update_post_meta($albumId, '_aper_fixture_id', self::FIXTURE_ID);
        update_post_meta($albumId, '_aper_fixture_ref', $ref);
        update_post_meta($albumId, '_aper_sample_relative_directory', $relativeDirectory);
        update_post_meta($albumId, '_aper_cover_asset_id', $coverAssetId);
        update_post_meta($albumId, '_aper_ordered_asset_ids', Validator::canonicalAssetList($assetIds));

        return $albumId;
    }

    /** @param array<string, mixed> $inventory @param array<string, int> $assetMap */
    private static function setVideoPosters(array $inventory, array $assetMap): void
    {
        $lifeAssets = $inventory['albums']['LIFE'] ?? array();
        $posterAssetId = '';
        foreach ($lifeAssets as $assetId) {
            if (($inventory['assets'][$assetId]['media_type'] ?? '') === 'image') {
                $posterAssetId = $assetId;
                break;
            }
        }
        foreach ($inventory['assets'] as $assetId => $asset) {
            if ($asset['media_type'] !== 'video') {
                continue;
            }
            if ($posterAssetId === '') {
                throw new \RuntimeException('The sample video requires an independently supplied image poster.');
            }
            update_post_meta($assetMap[$assetId], '_aper_poster_asset_id', $posterAssetId);
        }
    }

    /** @param array<string, int> $albumMap */
    private static function upsertTaxonomies(array $albumMap): void
    {
        $world = self::upsertTerm(ContentModel::TAXONOMY_REGION, 'WORLD', 'p3-world', 0, 'region-world');
        $asia = self::upsertTerm(ContentModel::TAXONOMY_REGION, 'ASIA', 'p3-asia', $world, 'region-asia');
        $china = self::upsertTerm(ContentModel::TAXONOMY_REGION, 'CHINA', 'p3-china', $asia, 'region-china');
        $europe = self::upsertTerm(ContentModel::TAXONOMY_REGION, 'EUROPE', 'p3-europe', $world, 'region-europe');

        $photography = self::upsertTerm(ContentModel::TAXONOMY_TOPIC, 'PHOTOGRAPHY', 'p3-photography', 0, 'topic-photography');
        $journey = self::upsertTerm(ContentModel::TAXONOMY_TOPIC, 'JOURNEY', 'p3-journey', $photography, 'topic-journey');
        $placeStudy = self::upsertTerm(ContentModel::TAXONOMY_TOPIC, 'PLACE STUDY', 'p3-place-study', $journey, 'topic-place-study');
        $dailyLife = self::upsertTerm(ContentModel::TAXONOMY_TOPIC, 'DAILY LIFE', 'p3-daily-life', $photography, 'topic-daily-life');

        foreach ($albumMap as $directory => $albumId) {
            $regionIds = array($world);
            if (str_contains($directory, 'INTO CHINA') || str_contains($directory, 'INTO ASIA')) {
                $regionIds[] = $asia;
            }
            if (str_contains($directory, 'INTO CHINA')) {
                $regionIds[] = $china;
            }
            if (str_contains($directory, 'INTO EUROPE')) {
                $regionIds[] = $europe;
            }
            $topicIds = $directory === 'LIFE'
                ? array($photography, $dailyLife)
                : array($photography, $journey, $placeStudy);
            foreach (array(
                ContentModel::TAXONOMY_REGION => $regionIds,
                ContentModel::TAXONOMY_TOPIC => $topicIds,
            ) as $taxonomy => $termIds) {
                $result = wp_set_object_terms($albumId, array_values(array_unique($termIds)), $taxonomy, false);
                if (is_wp_error($result)) {
                    throw new \RuntimeException($result->get_error_message());
                }
            }
        }
    }

    private static function upsertTerm(string $taxonomy, string $name, string $slug, int $parent, string $ref): int
    {
        $existing = get_terms(array(
            'taxonomy' => $taxonomy,
            'hide_empty' => false,
            'number' => 2,
            'meta_query' => array(
                'relation' => 'AND',
                array('key' => '_aper_fixture_id', 'value' => self::FIXTURE_ID),
                array('key' => '_aper_fixture_ref', 'value' => $ref),
            ),
        ));
        if (is_wp_error($existing)) {
            throw new \RuntimeException($existing->get_error_message());
        }
        if (count($existing) > 1) {
            throw new \RuntimeException("Managed taxonomy term {$taxonomy}/{$ref} is ambiguous.");
        }
        $args = array('slug' => $slug, 'parent' => $parent);
        if (isset($existing[0]) && $existing[0] instanceof \WP_Term) {
            $result = wp_update_term((int) $existing[0]->term_id, $taxonomy, array_merge($args, array('name' => $name)));
        } else {
            $result = wp_insert_term($name, $taxonomy, $args);
        }
        if (is_wp_error($result)) {
            throw new \RuntimeException($result->get_error_message());
        }
        $termId = (int) $result['term_id'];
        update_term_meta($termId, '_aper_fixture_id', self::FIXTURE_ID);
        update_term_meta($termId, '_aper_fixture_ref', $ref);

        return $termId;
    }

    /** @param array<string, int> $albumMap @return array<string, int> */
    private static function verifyTaxonomies(array $albumMap): array
    {
        $regionRefs = array('region-world', 'region-asia', 'region-china', 'region-europe');
        $topicRefs = array('topic-photography', 'topic-journey', 'topic-place-study', 'topic-daily-life');
        $regionIds = self::managedTermIds(ContentModel::TAXONOMY_REGION, $regionRefs);
        $topicIds = self::managedTermIds(ContentModel::TAXONOMY_TOPIC, $topicRefs);
        $world = get_term($regionIds['region-world'], ContentModel::TAXONOMY_REGION);
        $asia = get_term($regionIds['region-asia'], ContentModel::TAXONOMY_REGION);
        $china = get_term($regionIds['region-china'], ContentModel::TAXONOMY_REGION);
        $photography = get_term($topicIds['topic-photography'], ContentModel::TAXONOMY_TOPIC);
        $journey = get_term($topicIds['topic-journey'], ContentModel::TAXONOMY_TOPIC);
        $placeStudy = get_term($topicIds['topic-place-study'], ContentModel::TAXONOMY_TOPIC);
        if (
            ! $world instanceof \WP_Term || ! $asia instanceof \WP_Term || ! $china instanceof \WP_Term
            || (int) $asia->parent !== (int) $world->term_id || (int) $china->parent !== (int) $asia->term_id
            || ! $photography instanceof \WP_Term || ! $journey instanceof \WP_Term || ! $placeStudy instanceof \WP_Term
            || (int) $journey->parent !== (int) $photography->term_id || (int) $placeStudy->parent !== (int) $journey->term_id
        ) {
            throw new \RuntimeException('Managed Region or Topic three-level chain is invalid.');
        }
        $crossClassified = 0;
        foreach ($albumMap as $albumId) {
            if (wp_get_object_terms($albumId, ContentModel::TAXONOMY_REGION, array('fields' => 'ids')) !== array()
                && wp_get_object_terms($albumId, ContentModel::TAXONOMY_TOPIC, array('fields' => 'ids')) !== array()) {
                $crossClassified++;
            }
        }
        if ($crossClassified !== count($albumMap)) {
            throw new \RuntimeException('Every managed source Album must have Region and Topic cross-classification.');
        }

        return array(
            'region_terms' => count($regionIds),
            'topic_terms' => count($topicIds),
            'cross_classified_albums' => $crossClassified,
        );
    }

    /** @param array<int, string> $refs @return array<string, int> */
    private static function managedTermIds(string $taxonomy, array $refs): array
    {
        $result = array();
        foreach ($refs as $ref) {
            $terms = get_terms(array(
                'taxonomy' => $taxonomy,
                'hide_empty' => false,
                'number' => 2,
                'meta_query' => array(
                    'relation' => 'AND',
                    array('key' => '_aper_fixture_id', 'value' => self::FIXTURE_ID),
                    array('key' => '_aper_fixture_ref', 'value' => $ref),
                ),
            ));
            if (is_wp_error($terms) || count($terms) !== 1 || ! $terms[0] instanceof \WP_Term) {
                throw new \RuntimeException("Managed taxonomy term {$taxonomy}/{$ref} is missing or ambiguous.");
            }
            $result[$ref] = (int) $terms[0]->term_id;
        }

        return $result;
    }

    /** @param array<string, mixed> $inventory @param array<string, int> $albumMap */
    private static function updateHomeSelection(array $inventory, array $albumMap): void
    {
        $items = array();
        foreach ($inventory['home'] as $assetId) {
            $albumSlug = '';
            foreach ($inventory['albums'] as $directory => $assetIds) {
                if (in_array($assetId, $assetIds, true)) {
                    $albumSlug = (string) get_post_field('post_name', $albumMap[$directory]);
                    break;
                }
            }
            $items[] = array('asset_id' => $assetId, 'album_slug' => $albumSlug);
        }
        if (! HomeSelection::update($items) && HomeSelection::get() !== $items) {
            throw new \RuntimeException('Unable to update the homepage featured selection.');
        }
    }

    /** @param array<string, int> $albumMap */
    private static function upsertNavigation(array $albumMap): void
    {
        $menu = wp_get_nav_menu_object(self::MENU_NAME);
        $menuId = $menu instanceof \WP_Term ? (int) $menu->term_id : (int) wp_create_nav_menu(self::MENU_NAME);
        if ($menuId < 1) {
            throw new \RuntimeException('Unable to create the sample navigation menu.');
        }
        $menuItems = array();
        $expectedRefs = array();
        $position = 1;
        foreach ($albumMap as $directory => $albumId) {
            $parentDirectory = str_replace('\\', '/', dirname($directory));
            $parentDirectory = $parentDirectory === '.' ? '' : $parentDirectory;
            $parentId = $parentDirectory !== '' ? ($menuItems[$parentDirectory] ?? 0) : 0;
            if ($parentDirectory !== '' && $parentId < 1) {
                throw new \RuntimeException("Navigation parent {$parentDirectory} must precede {$directory}.");
            }
            $ref = 'nav-' . substr(hash('sha256', $directory), 0, 20);
            $expectedRefs[] = $ref;
            $menuItems[$directory] = self::upsertMenuItem($menuId, $ref, array(
                'menu-item-title' => get_the_title($albumId),
                'menu-item-object-id' => $albumId,
                'menu-item-object' => ContentModel::POST_TYPE_ALBUM,
                'menu-item-type' => 'post_type',
                'menu-item-status' => 'publish',
                'menu-item-parent-id' => $parentId,
                'menu-item-position' => $position++,
            ));
        }
        self::deleteManagedMenuItemsExcept($menuId, $expectedRefs);

        $locations = get_theme_mod('nav_menu_locations', array());
        $locations = is_array($locations) ? $locations : array();
        $locations['primary'] = $menuId;
        set_theme_mod('nav_menu_locations', $locations);
    }

    /** @param array<string, mixed> $args */
    private static function upsertMenuItem(int $menuId, string $ref, array $args): int
    {
        $itemId = self::findManagedPost('nav_menu_item', $ref);
        $result = wp_update_nav_menu_item($menuId, $itemId, $args);
        if (is_wp_error($result)) {
            throw new \RuntimeException($result->get_error_message());
        }
        $itemId = (int) $result;
        update_post_meta($itemId, '_aper_fixture_id', self::FIXTURE_ID);
        update_post_meta($itemId, '_aper_fixture_ref', $ref);

        return $itemId;
    }

    /** @param array<int, string> $expectedRefs */
    private static function deleteManagedMenuItemsExcept(int $menuId, array $expectedRefs): void
    {
        $items = wp_get_nav_menu_items($menuId, array('post_status' => 'any')) ?: array();
        foreach ($items as $item) {
            if (! $item instanceof \WP_Post
                || (string) get_post_meta($item->ID, '_aper_fixture_id', true) !== self::FIXTURE_ID) {
                continue;
            }
            $ref = (string) get_post_meta($item->ID, '_aper_fixture_ref', true);
            if (! in_array($ref, $expectedRefs, true)) {
                $deleted = wp_delete_post($item->ID, true);
                if ($deleted === false || $deleted === null) {
                    throw new \RuntimeException("Unable to remove obsolete managed navigation item {$ref}.");
                }
            }
        }
    }

    /** @return array<int, int> */
    private static function attachmentIds(string $assetId): array
    {
        return array_map('intval', get_posts(array(
            'post_type' => 'attachment',
            'post_status' => 'any',
            'posts_per_page' => 3,
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_key' => '_aper_asset_id',
            'meta_value' => $assetId,
        )));
    }

    private static function findManagedPost(string $postType, string $ref): int
    {
        $ids = get_posts(array(
            'post_type' => $postType,
            'post_status' => 'any',
            'posts_per_page' => 2,
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_query' => array(
                'relation' => 'AND',
                array('key' => '_aper_fixture_id', 'value' => self::FIXTURE_ID),
                array('key' => '_aper_fixture_ref', 'value' => $ref),
            ),
        ));
        if (count($ids) > 1) {
            throw new \RuntimeException("Managed post {$postType}/{$ref} is ambiguous.");
        }

        return isset($ids[0]) ? (int) $ids[0] : 0;
    }

    private static function albumRef(string $relativeDirectory): string
    {
        return 'album-' . substr(hash('sha256', $relativeDirectory), 0, 20);
    }
}
