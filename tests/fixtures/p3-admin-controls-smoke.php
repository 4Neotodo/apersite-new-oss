<?php
/**
 * Read-only runtime rendering checks for P3 editorial controls.
 *
 * Run through WP-CLI after the Owner sample import.
 */

use Apersite\Core\Admin\EditorialControls;
use Apersite\Core\Content\ContentModel;

if (! defined('ABSPATH') || wp_get_environment_type() !== 'local') {
    fwrite(STDERR, "P3 admin controls smoke is restricted to WP_ENVIRONMENT_TYPE=local\n");
    exit(1);
}

$admins = get_users(array('role' => 'administrator', 'number' => 1, 'fields' => 'ID'));
if (! isset($admins[0])) {
    fwrite(STDERR, "local administrator is missing\n");
    exit(1);
}
wp_set_current_user((int) $admins[0]);

$auditAlbums = get_posts(array(
    'post_type' => ContentModel::POST_TYPE_ALBUM,
    'post_status' => 'any',
    'posts_per_page' => 2,
    'meta_key' => '_aper_fixture_ref',
    'meta_value' => 'album-' . substr(hash('sha256', 'P3 INTERACTION AUDIT'), 0, 20),
));
if (count($auditAlbums) !== 1) {
    fwrite(STDERR, "P3 interaction audit album is missing or ambiguous\n");
    exit(1);
}

ob_start();
EditorialControls::renderAlbumMetaBox($auditAlbums[0]);
$albumHtml = (string) ob_get_clean();
$albumRows = substr_count($albumHtml, 'name="apersite_media_selected[]"');
$albumSelected = preg_match_all('/<input[^>]+type="checkbox"[^>]+name="apersite_media_selected\[\]"[^>]+checked=[\'\"]checked[\'\"][^>]*>/', $albumHtml);
if ($albumRows < 15 || $albumSelected !== 15 || ! str_contains($albumHtml, 'name="apersite_album_cover"')) {
    fwrite(STDERR, 'album cover/order controls differ: rows=' . $albumRows . ', selected=' . $albumSelected . ', cover=' . (str_contains($albumHtml, 'name="apersite_album_cover"') ? 'yes' : 'no') . "\n");
    exit(1);
}

ob_start();
EditorialControls::renderHomepagePage();
$homeHtml = (string) ob_get_clean();
$homeRows = substr_count($homeHtml, 'name="apersite_media_selected[]"');
$homeSelected = preg_match_all('/<input[^>]+type="checkbox"[^>]+name="apersite_media_selected\[\]"[^>]+checked=[\'\"]checked[\'\"][^>]*>/', $homeHtml);
if ($homeRows < 15 || $homeSelected !== 6 || substr_count($homeHtml, 'name="apersite_home_album[') !== $homeRows) {
    fwrite(STDERR, "homepage selection controls did not render all canonical items\n");
    exit(1);
}

$videos = get_posts(array(
    'post_type' => 'attachment',
    'post_status' => 'any',
    'posts_per_page' => 2,
    'meta_query' => array(
        'relation' => 'AND',
        array('key' => '_aper_fixture_id', 'value' => 'p3-owner-samples-v1'),
        array('key' => '_aper_media_type', 'value' => 'video'),
    ),
));
if (count($videos) !== 1) {
    fwrite(STDERR, "canonical sample video is missing or ambiguous\n");
    exit(1);
}
$attachmentFields = EditorialControls::attachmentFields(array(), $videos[0]);
if (! isset($attachmentFields['apersite_asset_identity'], $attachmentFields['apersite_poster_asset_id'])
    || ! str_contains((string) $attachmentFields['apersite_poster_asset_id']['html'], '<select')) {
    fwrite(STDERR, "attachment identity/poster controls did not render\n");
    exit(1);
}

echo wp_json_encode(array(
    'environment' => wp_get_environment_type(),
    'album_media_rows' => $albumRows,
    'album_selected_rows' => $albumSelected,
    'homepage_media_rows' => $homeRows,
    'homepage_selected_rows' => $homeSelected,
    'video_poster_control' => true,
    'asset_identity_control' => true,
    'writes' => 0,
), JSON_UNESCAPED_SLASHES) . "\n";
