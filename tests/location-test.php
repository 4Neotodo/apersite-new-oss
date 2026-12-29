<?php

declare(strict_types=1);

/** Pure stubs: no WordPress bootstrap, database, HTTP requests or persistent writes.
 * php tests/location-test.php
 * Container stdin: APER_LOCATION_TEST_ROOT=/var/www/html php < tests/location-test.php
 */
define('ABSPATH', __DIR__ . '/');
final class WP_Post
{
    public function __construct(public int $ID, public string $post_title = '', public string $post_type = 'attachment') {}
}
$meta = array();
$registered = array();
$writes = array();
$editable = array(71 => true, 72 => true);
$homeItems = array();
$checks = array();
function current_user_can(string $capability, int $id = 0): bool { return $capability === 'edit_post' && ($GLOBALS['editable'][$id] ?? false); }
function register_post_type(...$args): void {}
function register_taxonomy(...$args): void {}
function register_post_meta(string $type, string $key, array $args): void { $GLOBALS['registered'][$type][$key] = $args; }
function get_post_meta(int $id, string $key, bool $single = true): mixed { return $GLOBALS['meta'][$id][$key] ?? ''; }
function update_post_meta(int $id, string $key, mixed $value): bool { $GLOBALS['writes'][] = array('update', $id, $key); $GLOBALS['meta'][$id][$key] = wp_unslash($value); return true; }
function delete_post_meta(int $id, string $key): bool { $GLOBALS['writes'][] = array('delete', $id, $key); unset($GLOBALS['meta'][$id][$key]); return true; }
function wp_create_nonce(string $action): string { return 'fixture-valid-' . $action; }
function wp_verify_nonce(string $nonce, string $action): bool { return hash_equals(wp_create_nonce($action), $nonce); }
function wp_unslash(mixed $value): mixed { return is_string($value) ? stripslashes($value) : $value; }
function wp_slash(string $value): string { return addslashes($value); }
function sanitize_text_field(mixed $value): string
{
    if (! is_string($value)) { return ''; }
    $value = preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $value) ?? '';
    return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags($value)) ?? '');
}
function __(string $value, string $domain = ''): string { return $value; }
function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function esc_html(string $value): string { return esc_attr($value); }
function esc_url(string $value): string { return esc_attr($value); }
function esc_attr_e(string $value, string $domain = ''): void { echo esc_attr($value); }
function esc_html_e(string $value, string $domain = ''): void { echo esc_html($value); }
function esc_html__(string $value, string $domain = ''): string { return esc_html($value); }
function get_header(): void {}
function get_footer(): void {}
function apersite_theme_home_items(): array { return $GLOBALS['homeItems']; }
function verify(string $name, bool $pass): void { $GLOBALS['checks'][] = array('name' => $name, 'pass' => $pass); }

$sourceRoot = getenv('APER_LOCATION_TEST_ROOT') ?: dirname(__DIR__) . '/app';
require $sourceRoot . '/wp-content/plugins/apersite-core/src/Support/Validator.php';
require $sourceRoot . '/wp-content/plugins/apersite-core/src/Content/ContentModel.php';
require $sourceRoot . '/wp-content/plugins/apersite-core/src/Admin/EditorialControls.php';
use Apersite\Core\Admin\EditorialControls;
use Apersite\Core\Content\ContentModel;

ContentModel::register();
$field = $registered['attachment']['_aper_location'] ?? array();
verify('location registers a single private plain-text string', ($field['type'] ?? '') === 'string' && ($field['single'] ?? false) && ($field['show_in_rest'] ?? true) === false && ($field['sanitize_callback'] ?? '') === 'sanitize_text_field');
verify('meta authorization is attachment-specific edit_post', call_user_func($field['auth_callback'], false, '_aper_location', 71) && ! call_user_func($field['auth_callback'], true, '_aper_location', 73));
$meta[71] = array('_aper_location' => 'Existing "place" <b>tag</b>', '_aper_media_type' => 'video', '_aper_poster_asset_id' => str_repeat('a', 64));
$fields = EditorialControls::attachmentFields(array(), new WP_Post(71));
$html = $fields['apersite_location']['html'] ?? '';
verify('attachment editor displays escaped value', str_contains($html, '&quot;place&quot; &lt;b&gt;tag&lt;/b&gt;') && ! str_contains($html, '<b>tag</b>'));
verify('attachment editor carries correctly scoped nonce', str_contains($html, 'attachments[71][apersite_location_nonce]') && str_contains($html, wp_create_nonce('apersite_attachment_location_71')));
verify('uneditable attachment has no location edit field', ! isset(EditorialControls::attachmentFields(array(), new WP_Post(73))['apersite_location']));
$save = static function (array $values, int $id = 71): array { return EditorialControls::saveAttachmentFields(array('ID' => $id), $values); };
$nonce = wp_create_nonce('apersite_attachment_location_71');
$before = $meta;
$save(array());
verify('omitted location and poster leave existing metadata untouched', $meta === $before && $writes === array());
$bad = $save(array('apersite_location' => 'untrusted'));
verify('missing nonce rejects location without write', $meta === $before && isset($bad['errors']['apersite_location']) && $writes === array());
$bad = $save(array('apersite_location' => 'untrusted', 'apersite_location_nonce' => 'invalid'));
verify('invalid nonce rejects without write', $meta === $before && isset($bad['errors']['apersite_location']) && $writes === array());
$bad = $save(array('apersite_location' => 'untrusted', 'apersite_location_nonce' => wp_create_nonce('apersite_attachment_location_72')));
verify('another attachment nonce cannot authorize this field', $meta === $before && isset($bad['errors']['apersite_location']));
$editable[71] = false;
$save(array('apersite_location' => 'untrusted', 'apersite_location_nonce' => $nonce));
verify('valid nonce does not bypass edit_post permission', $meta === $before && $writes === array());
$editable[71] = true;
$bad = $save(array('apersite_location' => array('not-text'), 'apersite_location_nonce' => $nonce));
verify('non-text value is rejected rather than clearing metadata', $meta === $before && isset($bad['errors']['apersite_location']));
$save(array('apersite_location' => wp_slash("  <b>杭州</b>\n 西湖 <script>alert(1)</script> "), 'apersite_location_nonce' => $nonce));
verify('saved location is sanitized plain text', $meta[71]['_aper_location'] === '杭州 西湖');
verify('location-only partial save preserves existing video poster', $meta[71]['_aper_poster_asset_id'] === str_repeat('a', 64));
$quoted = 'O\'Brien "Bridge" \\ riverside';
$save(array('apersite_location' => wp_slash($quoted), 'apersite_location_nonce' => $nonce));
verify('quotes and backslash survive the WordPress meta slash boundary', $meta[71]['_aper_location'] === $quoted);
$save(array('apersite_location' => '  ', 'apersite_location_nonce' => $nonce));
verify('explicit empty input clears location metadata', ! array_key_exists('_aper_location', $meta[71]));
verify('location writes never mutate another attachment or metadata key', count(array_filter($writes, static fn (array $w): bool => $w[1] !== 71 || $w[2] !== '_aper_location')) === 0);

$template = $sourceRoot . '/wp-content/themes/apersite-theme/front-page.php';
$render = static function (array $extra) use ($template): string {
    $GLOBALS['homeItems'] = array(array_merge(array('title' => 'Old title.旧地点', 'location' => '', 'caption' => 'Existing caption', 'url' => 'https://example.test/image.jpg', 'permalink' => 'https://example.test/album', 'width' => 1200, 'height' => 800, 'alt' => ''), $extra));
    ob_start(); require $template; return (string) ob_get_clean();
};
$before = $meta;
$html = $render(array('location' => '新地点 <safe>'));
verify('independent location wins and is HTML escaped', preg_match('/class="home-slide__place">新地点 &lt;safe&gt;<\/p>/', $html) === 1);
$html = $render(array());
verify('empty location falls back to the existing ASCII title suffix', str_contains($html, 'class="home-slide__place">旧地点</p>'));
$html = $render(array('title' => '旧标题．全角地点'));
verify('legacy full-width delimiter still works', str_contains($html, 'class="home-slide__place">全角地点</p>'));
$html = $render(array('title' => 'No reliable location'));
verify('no field or title suffix emits no invented place', ! str_contains($html, 'class="home-slide__place"'));
verify('all homepage display fallbacks are read-only', $meta === $before);

$failures = array_values(array_filter($checks, static fn (array $c): bool => ! $c['pass']));
echo json_encode(array('scope' => 'Pure PHP stubs and real template; no WP bootstrap, DB or HTTP', 'assertions' => count($checks), 'failures' => $failures, 'checks' => $checks), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit($failures === array() ? 0 : 1);
