<?php
/**
 * Install synthetic media bytes for local G3 browser rendering only.
 *
 * Run through WP-CLI after the canonical G2 fixture has been loaded.
 */

if (! defined('ABSPATH') || wp_get_environment_type() !== 'local') {
    fwrite(STDERR, "homepage visual setup is restricted to WP_ENVIRONMENT_TYPE=local\n");
    exit(1);
}

$fixtureId = 'p3-g2-minimal-v1';
$mappings = array(
    'fixture-image' => 'media/image-placeholder.svg',
    'fixture-video-poster' => 'media/video-poster-placeholder.svg',
    'fixture-video' => 'media/video-placeholder.test',
);
$upload = wp_upload_dir();
if (! empty($upload['error'])) {
    fwrite(STDERR, (string) $upload['error'] . "\n");
    exit(1);
}

$relativeDirectory = 'apersite-fixtures/p3-g3b';
$targetDirectory = trailingslashit($upload['basedir']) . $relativeDirectory;
if (! wp_mkdir_p($targetDirectory)) {
    fwrite(STDERR, "failed to create local visual fixture directory\n");
    exit(1);
}

$installed = array();
foreach ($mappings as $fixtureRef => $sourceRelative) {
    $ids = get_posts(
        array(
            'post_type' => 'attachment',
            'post_status' => 'any',
            'posts_per_page' => 2,
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_query' => array(
                'relation' => 'AND',
                array('key' => '_aper_fixture_id', 'value' => $fixtureId),
                array('key' => '_aper_fixture_ref', 'value' => $fixtureRef),
            ),
        )
    );
    if (count($ids) !== 1) {
        fwrite(STDERR, "expected one fixture attachment for {$fixtureRef}\n");
        exit(1);
    }

    $sourcePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourceRelative);
    $fileName = basename($sourcePath);
    $targetPath = trailingslashit($targetDirectory) . $fileName;
    if (! is_file($sourcePath) || ! copy($sourcePath, $targetPath)) {
        fwrite(STDERR, "failed to copy {$fixtureRef}\n");
        exit(1);
    }

    $relativePath = $relativeDirectory . '/' . $fileName;
    update_post_meta((int) $ids[0], '_wp_attached_file', $relativePath);
    $installed[$fixtureRef] = array(
        'attachment_id' => (int) $ids[0],
        'relative_path' => $relativePath,
        'sha256' => hash_file('sha256', $targetPath),
    );
}

$coverIds = get_posts(
    array(
        'post_type' => 'attachment',
        'post_status' => 'any',
        'posts_per_page' => 1,
        'fields' => 'ids',
        'no_found_rows' => true,
        'meta_key' => '_aper_fixture_ref',
        'meta_value' => 'fixture-image',
    )
);
$coverAssetId = $coverIds === array() ? '' : (string) get_post_meta((int) $coverIds[0], '_aper_asset_id', true);
if ($coverAssetId === '') {
    fwrite(STDERR, "fixture cover asset is unavailable\n");
    exit(1);
}

$visualFixtureId = 'p3-g3b-home-visual-v1';
$visualAlbums = array(
    'fixture-home-two' => '示例相册二',
    'fixture-home-three' => '示例相册三',
);
$albumIds = array();
foreach ($visualAlbums as $fixtureRef => $title) {
    $existing = get_posts(
        array(
            'post_type' => 'album',
            'post_status' => 'any',
            'posts_per_page' => 2,
            'fields' => 'ids',
            'no_found_rows' => true,
            'meta_query' => array(
                'relation' => 'AND',
                array('key' => '_aper_fixture_id', 'value' => $visualFixtureId),
                array('key' => '_aper_fixture_ref', 'value' => $fixtureRef),
            ),
        )
    );
    if (count($existing) > 1) {
        fwrite(STDERR, "duplicate visual fixture album {$fixtureRef}\n");
        exit(1);
    }

    $post = array(
        'ID' => $existing === array() ? 0 : (int) $existing[0],
        'post_type' => 'album',
        'post_status' => 'publish',
        'post_name' => $fixtureRef,
        'post_title' => $title,
        'post_content' => '仅用于本地 G3B 轮播交互验收。',
    );
    $result = $post['ID'] > 0 ? wp_update_post($post, true) : wp_insert_post($post, true);
    if (is_wp_error($result)) {
        fwrite(STDERR, $result->get_error_message() . "\n");
        exit(1);
    }

    $albumId = (int) $result;
    update_post_meta($albumId, '_aper_fixture_id', $visualFixtureId);
    update_post_meta($albumId, '_aper_fixture_ref', $fixtureRef);
    update_post_meta($albumId, '_aper_cover_asset_id', $coverAssetId);
    update_post_meta($albumId, '_aper_ordered_asset_ids', wp_json_encode(array($coverAssetId)));
    wp_set_object_terms($albumId, array('fixture-region'), 'region', false);
    wp_set_object_terms($albumId, array('fixture-topic'), 'album_category', false);
    $albumIds[] = $albumId;
}

echo wp_json_encode(
    array(
        'fixture_id' => $fixtureId,
        'environment' => wp_get_environment_type(),
        'installed' => $installed,
        'visual_fixture_id' => $visualFixtureId,
        'album_ids' => $albumIds,
    ),
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
) . "\n";
